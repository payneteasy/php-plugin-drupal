<?php

namespace Drupal\commerce_payneteasypayment\Controller;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_payneteasypayment\Classes\Common\GatewayRequestLimit;
use Drupal\commerce_payneteasypayment\Classes\Exception\PaynetEasyException;
use Drupal\commerce_payneteasypayment\Plugin\Commerce\PaymentGateway\PaynetPaymentOffsite;
use Drupal\commerce_payneteasypayment\Plugin\Commerce\PaymentGateway\Onsite;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Brings the customer back from the gateway.
 *
 * Browsers do not send the Drupal session cookie (SameSite=Lax) with a POST
 * from another site, so the POST is first turned into a same-site GET with a
 * 303 redirect. On the GET the customer goes on to the checkout return route,
 * where onReturn() asks the gateway for the payment status.
 *
 * Without access to the checkout (session expired, payment finished in another
 * browser) the customer gets a neutral page instead of "Access denied": the
 * payment status is taken from the gateway in the same way as for the server
 * callback, and nothing about the order is shown. Nothing from the request is
 * trusted.
 */
class ReturnController {

    use StringTranslationTrait;

    /**
     * @return \Symfony\Component\HttpFoundation\RedirectResponse|array
     */
    public function handle(OrderInterface $commerce_order, Request $request) {
        try {
            return $this->route($commerce_order, $request);
        }
        catch (\Throwable $e) {
            // Nothing technical is shown; the gateway sends its notification again
            \Drupal::logger('commerce_payneteasypayment')->error('Return address failed for order @order: @message', ['@order' => $commerce_order->id(), '@message' => $e->getMessage()]);
            return $request->query->get('callback') ? new Response('error', 503, ['Retry-After' => '60']) : $this->neutralPage();
        }
    }

    /**
     * @return \Symfony\Component\HttpFoundation\Response|array
     */
    private function route(OrderInterface $commerce_order, Request $request) {
        $gateway = $commerce_order->get('payment_gateway')->entity;
        $onsite = $gateway && $gateway->getPlugin() instanceof Onsite ? $gateway->getPlugin() : NULL;

        // The gateway of an order is saved after the card step: when a card sale
        // of the order got no answer the order has none, or still has the one
        // chosen before. The notification then belongs to a card gateway whose
        // key has signed it: the one whose attempt it names first, then the one of
        // the order, then any.
        $signedBy = [];
        $onsiteKey = '';
        $counted = FALSE;
        if ($request->query->get('callback')) {
            foreach ($this->gatewayPlugins() as $key => $plugin) {
                if ($plugin instanceof Onsite && $plugin->isSignedCallback($request, $commerce_order)) {
                    $signedBy[$key] = $plugin;
                }
            }
            if ($signedBy) {
                $owner = $this->attemptGatewayKey($commerce_order, $request->get('orderid'));
                if ($owner === '') {
                    // A sale whose answer was lost: a gateway with an attempt still without
                    // its id for this order takes the notification. With several, the one
                    // whose endpoint confirms the notified sale; none confirms: it comes again.
                    $keys = $this->markerGatewayKeys($commerce_order, array_keys($signedBy));
                    $orderid = $request->get('orderid');
                    if (count($keys) > 1) {
                        // The probes below ask the gateway: the notification is counted first
                        if (!GatewayRequestLimit::mayAskGateway($request, TRUE, (string) $commerce_order->id())) {
                            return new Response('error', 503, ['Retry-After' => '60']);
                        }
                        $counted = TRUE;
                    }
                    foreach (count($keys) > 1 ? $keys : [] as $key) {
                        if ($signedBy[$key]->confirmsSale($commerce_order, is_scalar($orderid) ? trim((string) $orderid) : '')) {
                            $owner = $key;
                            break;
                        }
                    }
                    if (count($keys) === 1) {
                        $owner = $keys[0];
                    }
                    elseif ($keys && $owner === '') {
                        return new Response('error', 503, ['Retry-After' => '60']);
                    }
                }
                $current = PaynetPaymentOffsite::gatewayKey((string) $commerce_order->get('payment_gateway')->target_id);
                $onsite = $signedBy[$owner] ?? $signedBy[$current] ?? reset($signedBy);
                $onsiteKey = (string) array_search($onsite, $signedBy, TRUE);
            }
        }

        // Card payment: the server callback has its own address and no session.
        // It is answered at once, because the gateway may not follow a redirect.
        // A notification signed by the gateway is not limited per address.
        if ($onsite && $request->query->get('callback')) {
            $signed = $onsite->isSignedCallback($request, $commerce_order);
            if (!$counted && !GatewayRequestLimit::mayAskGateway($request, $signed, (string) $commerce_order->id())) {
                return new Response('Too many requests', 429);
            }
            try {
                // Only a signed notification may bring the gateway id of a sale whose answer
                // was lost; its status is signed too and tells whether it reports a final one
                $orderid = $request->get('orderid');
                $status = $request->get('status');
                $onsite->completeFromGateway($commerce_order,
                    $signed && is_scalar($orderid) ? trim((string) $orderid) : NULL,
                    $signed && is_scalar($status) ? trim((string) $status) : NULL);
            }
            catch (\Throwable $e) {
                if ($e instanceof PaynetEasyException && $e->getCode() === Onsite::NOT_AN_ATTEMPT) {
                    // The owner of the attempt may be known only now (its sale answer has come
                    // meanwhile): when it is another card gateway that accepts the signature,
                    // the notification comes again and goes to it
                    $owner = $this->attemptGatewayKey($commerce_order, $request->get('orderid'));
                    if ($owner !== '' && $owner !== $onsiteKey && isset($signedBy[$owner])) {
                        return new Response('error', 503, ['Retry-After' => '60']);
                    }
                    // A payment that is no attempt of the order: a new notification does not change it
                    return new Response('Unknown payment', 400);
                }
                \Drupal::logger('commerce_payneteasypayment')->error('Gateway notification failed for order @order: @message', ['@order' => $commerce_order->id(), '@message' => $e->getMessage()]);
                return new Response('error', 503, ['Retry-After' => '60']);
            }
            return new Response('OK');
        }

        // The return from a payment form of an order switched to another payment method
        // since: the store is told after the answer is sent, and the answer is the usual
        // one. The gateway sends the id of the form with the return, before the redirect.
        $this->noteSwitchedForm($commerce_order, $request);

        if ($request->isMethod('POST')) {
            $url = Url::fromRoute('commerce_payneteasypayment.return', [
                'commerce_order' => $commerce_order->id(),
            ], ['absolute' => TRUE])->toString();
            return new RedirectResponse($url, 303);
        }

        if ($onsite) {
            // The payment step asks the gateway for the status and finishes the checkout
            $payment_step = Url::fromRoute('commerce_checkout.form', [
                'commerce_order' => $commerce_order->id(),
                'step' => 'payment',
            ], ['absolute' => TRUE]);
            if ($payment_step->access()) {
                return new RedirectResponse($payment_step->toString(), 303);
            }
            if (!$this->mayAskGateway($request)) {
                return $this->neutralPage();
            }
            try {
                $onsite->completeFromGateway($commerce_order);
            }
            catch (\Throwable $e) {
                // Nothing is shown about the order.
            }
            return $this->neutralPage();
        }

        $checkout = Url::fromRoute('commerce_payment.checkout.return', [
            'commerce_order' => $commerce_order->id(),
            'step' => 'payment',
        ], ['absolute' => TRUE]);
        if ($checkout->access()) {
            return new RedirectResponse($checkout->toString(), 303);
        }

        if ($gateway && $gateway->getPlugin() instanceof PaynetPaymentOffsite && $this->mayAskGateway($request)) {
            try {
                $gateway->getPlugin()->updateFromGateway($commerce_order);
            }
            catch (\Throwable $e) {
                // The server callback will update the order.
            }
        }

        return $this->neutralPage();
    }

    /**
     * Shows the 3-D Secure page of the bank for a card payment in progress.
     *
     * Only for the customer of the order, in the checkout session. The page comes
     * from the gateway status answer; when 3-D Secure is passed the bank sends
     * the customer to handle().
     */
    public function threeDSecure(OrderInterface $commerce_order) {
        $gateway = $commerce_order->get('payment_gateway')->entity;
        if (!$gateway || !$gateway->getPlugin() instanceof Onsite) {
            throw new NotFoundHttpException();
        }
        $payment_step = Url::fromRoute('commerce_checkout.form', [
            'commerce_order' => $commerce_order->id(),
            'step' => 'payment',
        ], ['absolute' => TRUE]);
        if (!$payment_step->access()) {
            throw new AccessDeniedHttpException();
        }

        $html = $gateway->getPlugin()->getThreeDSecureHtml($commerce_order);
        if ($html === '') {
            // Nothing to confirm any more: the payment step shows the result
            return new RedirectResponse($payment_step->toString(), 303);
        }

        return new Response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /**
     * A return about a payment form of a form gateway of the module other than the
     * one the order uses now (the id of the form in the request), paid or not: that
     * gateway tells the store about the form (see
     * PaynetPaymentOffsite::noteSwitchedPayment()) after the answer is sent.
     */
    private function noteSwitchedForm(OrderInterface $order, Request $request): void {
        $id = $request->get('orderid');
        $key = $this->attemptGatewayKey($order, $id);
        if ($key === '' || $key === PaynetPaymentOffsite::gatewayKey((string) $order->get('payment_gateway')->target_id)) {
            return;
        }
        $plugin = $this->gatewayPlugins()[$key] ?? NULL;
        if (!$plugin instanceof PaynetPaymentOffsite || !$this->mayAskGateway($request)) {
            return;
        }
        $id = trim((string) $id);
        // PHP runs it after the answer has been sent
        register_shutdown_function(function () use ($plugin, $order, $id) {
            try {
                $plugin->noteSwitchedPayment($order, $id);
            }
            catch (\Throwable $e) {
                // Not final yet or not readable: its notification or a later return tells it
                \Drupal::logger('commerce_payneteasypayment')->error('Return address: the payment form of order @order could not be checked: @message', ['@order' => $order->id(), '@message' => $e->getMessage()]);
            }
        });
    }

    /**
     * The stored gateway key of the attempt $id of the order, or an empty string.
     */
    private function attemptGatewayKey(OrderInterface $order, $id): string {
        $id = is_scalar($id) ? trim((string) $id) : '';
        if (!preg_match('/^[1-9][0-9]{0,18}$/', $id) || !PaynetPaymentOffsite::hasGatewayColumn()) {
            return '';
        }
        return (string) \Drupal::database()->select('payneteasy_payments', 'pp')
            ->fields('pp', ['gateway_id'])
            ->condition('pp.merchant_order_id', (int) $order->id())
            ->condition('pp.paynet_order_id', $id)
            ->range(0, 1)
            ->execute()->fetchField();
    }

    /**
     * The gateway keys (of $keys) that have an attempt of the order still without
     * its gateway id.
     */
    private function markerGatewayKeys(OrderInterface $order, array $keys): array {
        if (!$keys || !PaynetPaymentOffsite::hasGatewayColumn()) {
            return [];
        }
        return array_values(array_unique(array_map('strval', \Drupal::database()->select('payneteasy_payments', 'pp')
            ->fields('pp', ['gateway_id'])
            ->condition('pp.merchant_order_id', (int) $order->id())
            ->condition('pp.paynet_order_id', 0)
            ->condition('pp.gateway_id', array_map('strval', $keys), 'IN')
            ->execute()->fetchCol())));
    }

    /**
     * The payment gateway plugins of the site by the stored gateway key of their attempts.
     */
    private function gatewayPlugins(): array {
        $plugins = [];
        foreach (\Drupal::entityTypeManager()->getStorage('commerce_payment_gateway')->loadMultiple() as $candidate) {
            try {
                $plugins[PaynetPaymentOffsite::gatewayKey((string) $candidate->id())] = $candidate->getPlugin();
            }
            catch (\Throwable $e) {
                continue;
            }
        }
        return $plugins;
    }

    /**
     * Limits the gateway requests that anyone can cause without a checkout
     * session, per client address. Called only right before a gateway request,
     * so only gateway requests are counted.
     */
    private function mayAskGateway(Request $request): bool {
        return GatewayRequestLimit::mayAskGateway($request);
    }

    /**
     * A page that tells nothing about the order.
     */
    private function neutralPage(): array {
        return [
            '#title' => $this->t('Thank you'),
            '#markup' => '<p>' . $this->t('Your payment has been sent for processing. You will receive a confirmation by email once the store receives it.') . '</p>',
            '#cache' => ['max-age' => 0],
        ];
    }

}
