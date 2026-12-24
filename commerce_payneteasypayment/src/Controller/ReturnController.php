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

/**
 * The result addresses of the module: the customer return, the card
 * notification (?callback=1) and the 3-D Secure page.
 *
 * Who is asking is decided before the order is read:
 *  - a notification signed by the gateway for the order number is processed;
 *  - the customer of the order (a valid return token "rt" in the address, a
 *    signed return of the gateway, or the checkout session of the order) gets
 *    the checkout, the 3-D Secure page or a neutral page;
 *  - anyone else gets the same answer for any order number, whether the order
 *    exists or not: a notification gets 400, a browser goes to the front page.
 *    Nothing is locked, written or asked from the gateway for them.
 *
 * Browsers do not send the Drupal session cookie (SameSite=Lax) with a POST
 * from another site, so the POST is first turned into a same-site GET with a
 * 303 redirect.
 */
class ReturnController {

    use StringTranslationTrait;

    /**
     * Whether this request may ask the gateway for the customer (see
     * GatewayRequestLimit::mayOwnerAsk()), once decided.
     *
     * @var bool|null
     */
    private $ownerMayAsk = NULL;

    /**
     * @return \Symfony\Component\HttpFoundation\Response|array
     */
    public function handle(Request $request) {
        $orderId = $this->orderIdOf($request);
        $callback = (bool) $request->query->get('callback');
        if ($orderId === '') {
            // Not an order number of the shop: the usual answer to an outsider, nothing logged
            return $callback ? $this->badRequest() : $this->frontPage();
        }
        try {
            return $callback ? $this->notification($orderId, $request) : $this->customerReturn($orderId, $request);
        }
        catch (\Throwable $e) {
            // Nothing technical is shown; the gateway sends its notification again
            \Drupal::logger('commerce_payneteasypayment')->error('Return address failed for order @order: @message', ['@order' => $orderId, '@message' => $e->getMessage()]);
            return $callback ? new Response('error', 503, ['Retry-After' => '60']) : $this->neutralPage();
        }
    }

    /**
     * The card notification of the gateway (?callback=1). It has no session and
     * is answered at once, because the gateway may not follow a redirect.
     */
    private function notification(string $orderId, Request $request): Response {
        // The gateway of an order is saved after the card step: when a card sale
        // of the order got no answer the order has none, or still has the one
        // chosen before. The notification then belongs to a card gateway whose
        // key has signed it: the one whose attempt it names first, then the one of
        // the order, then any.
        $signedBy = [];
        foreach ($this->gatewayPlugins() as $key => $plugin) {
            if ($plugin instanceof Onsite && $plugin->isSignedCallback($request, $orderId)) {
                $signedBy[$key] = $plugin;
            }
        }
        if (!$signedBy) {
            // Not from the gateway: the same answer for any order number, the order is not read
            return $this->badRequest();
        }
        // The same notification is taken at most once in a short window
        if (!GatewayRequestLimit::isFirstNotice($request)) {
            return new Response('error', 503, ['Retry-After' => (string) GatewayRequestLimit::NOTICE_WINDOW]);
        }
        $commerce_order = $this->loadOrder($orderId);
        if (!$commerce_order) {
            \Drupal::logger('commerce_payneteasypayment')->error('Gateway notification for order @order: no such order', ['@order' => $orderId]);
            return new Response('Unknown order', 400);
        }

        $owner = $this->attemptGatewayKey($commerce_order, $request->get('orderid'));
        if ($owner === '') {
            // A sale whose answer was lost: a gateway with an attempt still without
            // its id for this order takes the notification. With several, the one
            // whose endpoint confirms the notified sale; none confirms: it comes again.
            $keys = $this->markerGatewayKeys($commerce_order, array_keys($signedBy));
            $orderid = $request->get('orderid');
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

        try {
            // Only a signed notification may bring the gateway id of a sale whose answer
            // was lost; its status is signed too and tells whether it reports a final one
            $orderid = $request->get('orderid');
            $status = $request->get('status');
            $onsite->completeFromGateway($commerce_order,
                is_scalar($orderid) ? trim((string) $orderid) : NULL,
                is_scalar($status) ? trim((string) $status) : NULL);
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

    /**
     * The customer comes back from the gateway (or from the bank after 3-D Secure).
     *
     * @return \Symfony\Component\HttpFoundation\Response|array
     */
    private function customerReturn(string $orderId, Request $request) {
        // The return token the customer goes on with: the one of the address, or a
        // new one when the gateway has signed the return
        $token = $this->ownerToken($orderId, $request, TRUE);

        if ($request->isMethod('POST')) {
            if ($token !== '' && ($order = $this->loadOrder($orderId))) {
                // The return from a payment form of an order switched to another payment
                // method since: the store is told after the answer is sent. The gateway
                // sends the id of the form with the return, before the redirect.
                $this->noteSwitchedForm($order, $request);
            }
            // The same address by GET, with the session cookie of the customer. Without a
            // token the answer is the same for any order number: nothing has been read.
            return new RedirectResponse($this->routeUrl('commerce_payneteasypayment.return', $orderId, $token), 303);
        }

        // The checkout session of the order (as before the token): the customer
        // finishes the checkout. Checked before the order is read here.
        $payment_step = Url::fromRoute('commerce_checkout.form', [
            'commerce_order' => $orderId,
            'step' => 'payment',
        ], ['absolute' => TRUE]);
        $checkout = Url::fromRoute('commerce_payment.checkout.return', [
            'commerce_order' => $orderId,
            'step' => 'payment',
        ], ['absolute' => TRUE]);
        // An anonymous visitor whose cart session does not hold the order is an
        // outsider: the order is not loaded for the access check
        $session = $token !== '' || $this->sessionMayHoldOrder($orderId);
        $payment_step_access = $session && $this->canOpen($payment_step);
        $checkout_access = $session && $this->canOpen($checkout);

        if ($token === '' && !$payment_step_access && !$checkout_access) {
            // Not the customer of the order: the same answer for any order number
            return $this->frontPage();
        }

        $commerce_order = $this->loadOrder($orderId);
        if (!$commerce_order) {
            return $this->neutralPage();
        }
        $gateway = $commerce_order->get('payment_gateway')->entity;
        $plugin = $gateway ? $gateway->getPlugin() : NULL;

        $this->noteSwitchedForm($commerce_order, $request);

        if ($plugin instanceof Onsite) {
            // The payment step asks the gateway for the status and finishes the checkout
            if ($payment_step_access) {
                return new RedirectResponse($payment_step->toString(), 303);
            }
            // Another browser: the status is asked from the gateway in the same way as for
            // the notification, at most once in a short window, and nothing is shown
            if ($token !== '' && $this->ownerMayAsk($orderId)) {
                try {
                    $plugin->completeFromGateway($commerce_order);
                }
                catch (\Throwable $e) {
                    // Nothing is shown about the order.
                }
            }
            return $this->neutralPage();
        }

        if ($checkout_access) {
            return new RedirectResponse($checkout->toString(), 303);
        }

        if ($token !== '' && $plugin instanceof PaynetPaymentOffsite && $this->ownerMayAsk($orderId)) {
            try {
                $plugin->updateFromGateway($commerce_order);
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
     * Only for the customer of the order: a valid return token or the checkout
     * session. The page comes from the gateway status answer, asked at most once
     * in a short window; when 3-D Secure is passed the bank sends the customer to
     * handle().
     *
     * @return \Symfony\Component\HttpFoundation\Response|array
     */
    public function threeDSecure(Request $request) {
        $orderId = $this->orderIdOf($request);
        if ($orderId === '') {
            // Not an order number of the shop: the usual answer to an outsider, nothing logged
            return $this->frontPage();
        }
        try {
            $token = $this->ownerToken($orderId, $request, FALSE);
            $payment_step = Url::fromRoute('commerce_checkout.form', [
                'commerce_order' => $orderId,
                'step' => 'payment',
            ], ['absolute' => TRUE]);
            $access = ($token !== '' || $this->sessionMayHoldOrder($orderId)) && $this->canOpen($payment_step);
            if ($token === '' && !$access) {
                // Not the customer of the order: the same answer for any order number
                return $this->frontPage();
            }

            $commerce_order = $this->loadOrder($orderId);
            $gateway = $commerce_order ? $commerce_order->get('payment_gateway')->entity : NULL;
            $plugin = $gateway ? $gateway->getPlugin() : NULL;
            if (!$plugin instanceof Onsite) {
                return $access ? new RedirectResponse($payment_step->toString(), 303) : $this->neutralPage();
            }
            if (!$this->ownerMayAsk($orderId)) {
                // The gateway has just been asked: the page comes again in a moment
                return $this->waitPage();
            }

            $html = $plugin->getThreeDSecureHtml($commerce_order);
            if ($html === '') {
                // Nothing to confirm any more: the payment step shows the result
                return $access ? new RedirectResponse($payment_step->toString(), 303) : $this->neutralPage();
            }

            return new Response($html, 200, [
                'Content-Type' => 'text/html; charset=UTF-8',
                'Cache-Control' => 'no-store, private',
            ]);
        }
        catch (\Throwable $e) {
            \Drupal::logger('commerce_payneteasypayment')->error('3-D Secure page failed for order @order: @message', ['@order' => $orderId, '@message' => $e->getMessage()]);
            return $this->neutralPage();
        }
    }

    /**
     * A return about a payment form of a form gateway of the module other than the
     * one the order uses now (the id of the form in the request), paid or not: that
     * gateway tells the store about the form (see
     * PaynetPaymentOffsite::noteSwitchedPayment()) after the answer is sent.
     * Only for the customer of the order.
     */
    private function noteSwitchedForm(OrderInterface $order, Request $request): void {
        $id = $request->get('orderid');
        $key = $this->attemptGatewayKey($order, $id);
        if ($key === '' || $key === PaynetPaymentOffsite::gatewayKey((string) $order->get('payment_gateway')->target_id)) {
            return;
        }
        $plugin = $this->gatewayPlugins()[$key] ?? NULL;
        if (!$plugin instanceof PaynetPaymentOffsite || !$this->ownerMayAsk((string) $order->id())) {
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
     * The control keys of the payment gateways of the module.
     */
    private function controlKeys(): array {
        $keys = [];
        foreach ($this->gatewayPlugins() as $plugin) {
            if ($plugin instanceof Onsite || $plugin instanceof PaynetPaymentOffsite) {
                $key = (string) ($plugin->getConfiguration()['control_key'] ?? '');
                if ($key !== '') {
                    $keys[] = $key;
                }
            }
        }
        return array_values(array_unique($keys));
    }

    /**
     * The return token that shows the customer of the order: the valid token of
     * the address, or (with $signedReturn) a new one when a gateway of the module
     * has signed the return for the order. An empty string otherwise.
     */
    private function ownerToken(string $orderId, Request $request, bool $signedReturn): string {
        $keys = $this->controlKeys();
        $token = $request->query->get('rt');
        if (GatewayRequestLimit::isReturnToken($token, $orderId, $keys)) {
            return strtolower(trim((string) $token));
        }
        if ($signedReturn) {
            foreach ($keys as $key) {
                if (GatewayRequestLimit::isSignedByGateway($request, $orderId, $key)) {
                    return GatewayRequestLimit::returnToken($orderId, $key);
                }
            }
        }
        return '';
    }

    /**
     * For the customer of the order: whether this request may ask the gateway
     * (at most once per order in a short window, decided once per request).
     */
    private function ownerMayAsk(string $orderId): bool {
        if ($this->ownerMayAsk === NULL) {
            $this->ownerMayAsk = GatewayRequestLimit::mayOwnerAsk($orderId);
        }
        return $this->ownerMayAsk;
    }

    /**
     * The order number of the route. A router built before the update names the
     * parameter "commerce_order"; its raw value is taken then.
     */
    private function orderIdOf(Request $request): string {
        $raw = $request->attributes->get('_raw_variables');
        $id = $request->attributes->get('order_id');
        if ($id === NULL && $raw && method_exists($raw, 'get')) {
            $id = $raw->get('commerce_order');
        }
        $id = is_scalar($id) ? (string) $id : '';
        return preg_match('/^[1-9][0-9]{0,18}$/', $id) ? $id : '';
    }

    /**
     * The order, or NULL when there is none.
     */
    private function loadOrder(string $orderId): ?OrderInterface {
        if ($orderId === '') {
            return NULL;
        }
        $order = \Drupal::entityTypeManager()->getStorage('commerce_order')->load($orderId);
        return $order instanceof OrderInterface ? $order : NULL;
    }

    /**
     * Whether the checkout access of the session is worth checking (that check
     * loads the order). A logged-in user: yes, as before. An anonymous visitor:
     * only when the Commerce cart session holds the order, as a cart or as a
     * completed order (the orders started before the return token included).
     */
    private function sessionMayHoldOrder(string $orderId): bool {
        if (!\Drupal::currentUser()->isAnonymous()) {
            return TRUE;
        }
        if (!\Drupal::hasService('commerce_cart.cart_session')) {
            // Without the cart session an anonymous visitor has no checkout access
            return FALSE;
        }
        try {
            $cartSession = \Drupal::service('commerce_cart.cart_session');
            if ($cartSession->hasCartId((int) $orderId)) {
                return TRUE;
            }
            $completed = 'Drupal\\commerce_cart\\CartSessionInterface::COMPLETED';
            return defined($completed) && $cartSession->hasCartId((int) $orderId, constant($completed));
        }
        catch (\Throwable $e) {
            return FALSE;
        }
    }

    /**
     * TRUE if the session of the request may open the address.
     */
    private function canOpen(Url $url): bool {
        try {
            return $url->access();
        }
        catch (\Throwable $e) {
            return FALSE;
        }
    }

    /**
     * An absolute address of a route of the module for the order, with the return
     * token (built from the path, see GatewayRequestLimit::moduleUrl()).
     */
    private function routeUrl(string $route, string $orderId, string $token): string {
        return GatewayRequestLimit::moduleUrl($route, $orderId, $token !== '' ? ['rt' => $token] : []);
    }

    /**
     * The answer to a notification that is not signed by the gateway: the same for
     * any order number.
     */
    private function badRequest(): Response {
        return new Response('Bad request', 400);
    }

    /**
     * The answer to a browser that is not the customer of the order: the front page,
     * the same for any order number.
     */
    private function frontPage(): RedirectResponse {
        return new RedirectResponse(Url::fromRoute('<front>', [], ['absolute' => TRUE])->toString(), 303);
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

    /**
     * A page that comes again by itself in a few seconds and tells nothing about
     * the order.
     */
    private function waitPage(): array {
        return [
            '#title' => $this->t('Thank you'),
            '#markup' => '<p>' . $this->t('Your payment is being processed. Please do not pay the order again.') . '</p>',
            '#attached' => [
                'html_head' => [[[
                    '#tag' => 'meta',
                    '#attributes' => ['http-equiv' => 'refresh', 'content' => (string) GatewayRequestLimit::OWNER_WINDOW],
                ], 'commerce_payneteasypayment_refresh']],
            ],
            '#cache' => ['max-age' => 0],
        ];
    }

}
