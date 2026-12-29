<?php

namespace Drupal\commerce_payneteasypayment\Plugin\Commerce\PaymentGateway;

require __DIR__ . '/../../../../vendor/autoload.php';

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_payment\Exception\PaymentGatewayException;
use Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\OffsitePaymentGatewayBase;
use Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\SupportsNotificationsInterface;
use Drupal\commerce_payment\PaymentMethodTypeManager;
use Drupal\commerce_payment\PaymentTypeManager;
use Drupal\commerce_price\Price;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\commerce\Response\NeedsRedirectException;
use Drupal\Core\Url;
use Drupal\commerce_payneteasypayment\Classes\Api\PaynetApi;
use Drupal\commerce_payneteasypayment\Classes\Common\GatewayRequestLimit;
use Drupal\commerce_payneteasypayment\Classes\Common\PaynetEasyLogger;
use Drupal\commerce_payneteasypayment\Classes\Exception\PaynetEasyException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Provides the Off-site Paynet payment gateway.
 *
 * @CommercePaymentGateway(
 *   id = "commerce_payneteasypayment_offsite",
 *   label = "PaynetEasy (Off-site - Form method)",
 *   display_label = "PaynetEasy",
 *   forms = {
 *     "offsite-payment" = "Drupal\commerce_payneteasypayment\PluginForm\OffsiteRedirect\PaynetPaymentOffsiteForm",
 *   },
 *   payment_method_types = {"credit_card"},
 *   credit_card_types = {
 *     "amex", "dinersclub", "discover", "jcb", "maestro", "mastercard", "visa"
 *   },
 *   requires_billing_information = FALSE,
 * )
 */
class PaynetpaymentOffsite extends OffsitePaymentGatewayBase
{

    /**
     * Final statuses of a payment attempt that is not paid
     */
    const FINAL_DECLINED = ['declined', 'filtered', 'error'];

    /**
     * Gateway operations that follow a sale: their approval is not a payment.
     */
    const NOT_A_PAYMENT = ['reversal', 'chargeback'];

    /**
     * Key-value collection with the payment forms checked for a second payment of a
     * paid order (see noteUnrecordedPayment()), by attempt: the time and whether the
     * answer was final.
     */
    const SCAN_STORE = 'commerce_payneteasypayment.scan';

    /**
     * Store of the payment form last made for an order (its gateway id, address, amount and
     * currency), kept OPEN_FORM_SECONDS: while the gateway reports that form as processing,
     * the customer is sent to it again instead of a new form.
     */
    const FORM_STORE = 'commerce_payneteasypayment.form';

    /**
     * Seconds a payment form is opened again
     */
    const OPEN_FORM_SECONDS = 900;

    /**
     * How long one check for a second payment may ask about payment forms, seconds.
     */
    const SCAN_SECONDS = 120;

    // Defaults: a gateway saved with an incomplete configuration still works
    private string $login = '';
    private string $control_key = '';
    private string $endpoint_id = '';
    private bool $logging = false;
    private string $live_url = '';
    private string $sandbox_url = '';
    private object $logger;
    
    public function __construct(array $configuration, $plugin_id, $plugin_definition, EntityTypeManagerInterface $entity_type_manager, PaymentTypeManager $payment_type_manager, PaymentMethodTypeManager $payment_method_type_manager, TimeInterface $time)
    {
        parent::__construct($configuration, $plugin_id, $plugin_definition, $entity_type_manager, $payment_type_manager, $payment_method_type_manager, $time);

        if (isset($configuration['logging']))
        $this->logging = $configuration['logging'] == '1' ? true : false;

        if (isset($configuration['login']))
        $this->login = $configuration['login'];

        if (isset($configuration['control_key']))
        $this->control_key = $configuration['control_key'];

        if (isset($configuration['endpoint_id']))
        $this->endpoint_id = $configuration['endpoint_id'];

        if (isset($configuration['live_url']))
            $this->live_url = $configuration['live_url'];

        if (isset($configuration['sandbox_url']))
            $this->sandbox_url = $configuration['sandbox_url'];

    }


    /**
     * Default values of the module settings form.
     * @return array - the default values
     */
    public function defaultConfiguration()
    {
        return [
                'login' => '',
                'control_key' => '',
                'endpoint_id' => '',
                'logging' => false,
                'mode' => 'test',
                'live_url' => '',
                'sandbox_url' => '',
            ] + parent::defaultConfiguration();
    }


    /**
     * Builds the module settings form.
     * @param array $form - settings form array
     * @param object $form_state - settings form state
     * @return void
     */
    public function buildConfigurationForm(array $form, FormStateInterface $form_state)
    {
        $form = parent::buildConfigurationForm($form, $form_state);

        $form['login'] = [
            '#title' => $this->t('Login'),
            '#description' => $this->t('Merchant Login is required to call the API.'),
            '#default_value' => $this->configuration['login'],
            '#type' => 'textfield',
            '#required' => true,
        ];

        // The saved key is never sent to the page: an empty field keeps it
        $keySaved = (string) ($this->configuration['control_key'] ?? '') !== '';
        $form['control_key'] = [
            '#title' => $this->t('Control Key'),
            '#description' => $keySaved
                ? $this->t('Merchant Control key is required to call the API. A key is saved: leave the field empty to keep it.')
                : $this->t('Merchant Control key is required to call the API.'),
            '#type' => 'password',
            '#required' => !$keySaved,
            '#attributes' => ['autocomplete' => 'new-password'],
        ];

        $form['endpoint_id'] = [
            '#title' => $this->t('Endpoint ID'),
            '#description' => $this->t('Merchant Endpoint ID is required to call the API.'),
            '#default_value' => $this->configuration['endpoint_id'],
            '#type' => 'textfield',
            '#required' => true,
        ];

        $form['logging'] = [
            '#title' => $this->t('Logging'),
            '#description' => $this->t('Logging is used to debug plugin performance by storing API request data.'),
            '#default_value' => $this->configuration['logging'] ? 1 : 0,
            '#type' => 'radios',
            '#options' =>  [
                true => 'Enable',
                false => 'Disable'
            ]
        ];

        // Commerce has its own mode switch: it is kept, only explained
        if (isset($form['mode'])) {
            $form['mode']['#description'] = $this->t('Test sends requests to the SANDBOX gateway url, Live to the LIVE gateway url.');
        } else {
            $form['mode'] = [
                '#title' => $this->t('Mode'),
                '#description' => $this->t('Test sends requests to the SANDBOX gateway url, Live to the LIVE gateway url.'),
                '#default_value' => $this->configuration['mode'] ?? 'test',
                '#type' => 'select',
                '#options' => [
                    'test' => $this->t('Test (sandbox)'),
                    'live' => $this->t('Live'),
                ],
            ];
        }

        $form['live_url'] = [
            '#title' => $this->t('Gateway url (LIVE)'),
            '#description' => $this->t('https://gate.payneteasy.com/ etc.'),
            '#default_value' => $this->configuration['live_url'],
            '#type' => 'textfield',
        ];

        $form['sandbox_url'] = [
            '#title' => $this->t('Gateway url (SANDBOX)'),
            '#description' => $this->t('https://sandbox.payneteasy.com/ etc.'),
            '#default_value' => $this->configuration['sandbox_url'],
            '#type' => 'textfield',
        ];

        return $form;
    }


    /**
     * Gateway url for the configured mode.
     * A missing mode (sites configured before the setting existed) means test.
     * @return string - the live url for live mode, the sandbox url otherwise
     */
    private function gatewayUrl(): string
    {
        return ($this->configuration['mode'] ?? 'test') === 'live'
            ? (string) ($this->configuration['live_url'] ?? '')
            : (string) ($this->configuration['sandbox_url'] ?? '');
    }


    /**
     * Checks the gateway urls: the url of the selected mode is required, and
     * every url that is given must be an https address with a host name.
     * @param array $form - settings form array
     * @param object $form_state - settings form state
     * @return void
     */
    public function validateConfigurationForm(array &$form, FormStateInterface $form_state)
    {
        parent::validateConfigurationForm($form, $form_state);

        $values = $form_state->getValue($form['#parents']) ?? [];
        $live_mode = ($values['mode'] ?? 'test') === 'live';
        foreach (['live_url', 'sandbox_url'] as $field) {
            $selected = $field === 'live_url' ? $live_mode : !$live_mode;
            $url = trim((string) ($values[$field] ?? ''));
            if ($url === '') {
                if ($selected) {
                    $form_state->setError($form[$field], $this->t('The gateway url of the selected mode is required.'));
                }
                continue;
            }
            if (!$this->isHttpsUrl($url)) {
                $form_state->setError($form[$field], $this->t('The gateway url must be an https:// address with a host name.'));
            }
        }
    }


    /**
     * TRUE if the url uses https and has a valid host name.
     * @param string $url - gateway url
     * @return bool
     */
    private function isHttpsUrl(string $url): bool
    {
        $parts = parse_url($url);
        return is_array($parts)
            && strtolower($parts['scheme'] ?? '') === 'https'
            && !empty($parts['host'])
            && filter_var($parts['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== FALSE;
    }


    /**
     * Saves the module settings.
     * @param array $form - settings form array
     * @param object $form_state - settings form state
     * @return void
     */
    public function submitConfigurationForm(array &$form, FormStateInterface $form_state)
    {
        parent::submitConfigurationForm($form, $form_state);

        if (!$form_state->getErrors()) {
            $values = $form_state->getValue($form['#parents']);
            $this->configuration['login'] = trim((string) $values['login']);
            // An empty field keeps the saved key
            if (trim((string) $values['control_key']) !== '') {
                $this->configuration['control_key'] = trim((string) $values['control_key']);
            }
            $this->configuration['endpoint_id'] = trim((string) $values['endpoint_id']);
            $this->configuration['logging'] = $values['logging'];
            $this->configuration['mode'] = ($values['mode'] ?? 'test') === 'live' ? 'live' : 'test';
            $this->configuration['live_url'] = trim((string) $values['live_url']);
            $this->configuration['sandbox_url'] = trim((string) $values['sandbox_url']);
        }
    }


    /**
     * Handler for cancel_url, called after a payment attempt.
     * Shows a message that the payment was declined
     * @param object $order - order object
     * @param object $request - request to the return page
     * @return void
     */
    public function onCancel(OrderInterface $order, Request $request) {
        \Drupal::messenger()->addMessage($this->t('You have canceled checkout at @gateway but may resume the checkout process here when you are ready.', [
            '@gateway' => $this->getDisplayLabel(),
        ]));
    }


    /**
     * Handler for return_url, called after a payment attempt.
     * Adds the payment data to the order
     * @param object $order - order object
     * @param object $request - request to the return page
     * @return void
     */
    public function onReturn(OrderInterface $order, Request $request) {
        $this->setPayneteasyLogger();
        $this->logger->setOption('additionalCommonText', 'onReturn-' . rand(1111, 9999));
        try {
            $this->recordReturn($order);
        }
        catch (PaymentGatewayException | NeedsRedirectException $e) {
            throw $e;
        }
        catch (\Throwable $e) {
            // Nothing technical is shown to the customer
            $this->logger->error('Return failed for order ' . $order->id() . ': ' . $e->getMessage());
            throw new PaymentGatewayException('PaynetEasy return failed for order ' . $order->id() . '.');
        }
    }

    /**
     * Records the result of the payment form when the customer comes back.
     */
    private function recordReturn(OrderInterface $order): void {

        // Only handle orders paid through this gateway, and never touch an
        // order that is already paid (no duplicate or downgrading payments).
        if ($order->get('payment_gateway')->target_id != $this->parentEntity->id()) {
            throw new PaymentGatewayException('Order ' . $order->id() . ' does not use this PaynetEasy gateway.');
        }
        // Covered by the saved payments too: the paid total of the order is updated
        // only at the end of the request that saved a payment
        if ($order->isPaid()) {
            $this->redirectIfPlaced($order);
            return;
        }
        if ($this->isPaidByPayments($order)) {
            // Checkout places the order after this request: under the order lock the
            // notification is told to leave the placing to it, as recordApprovedPayment()
            // does for the customer
            $lock = \Drupal::lock();
            $lockName = 'commerce_payneteasypayment:order:' . $order->id();
            if (!$lock->acquire($lockName, 30.0)) {
                $lock->wait($lockName, 30);
                if (!$lock->acquire($lockName, 30.0)) {
                    throw new PaynetEasyException('Order ' . $order->id() . ': the payment is being recorded by another request');
                }
            }
            try {
                // Read again under the lock: the saved payments must still cover the order
                $fresh = $this->entityTypeManager->getStorage('commerce_order')->loadUnchanged($order->id());
                $covered = $fresh && $this->isPaidByPayments($fresh);
                if ($covered) {
                    $this->redirectIfPlaced($fresh);
                    \Drupal::keyValueExpirable(Onsite::PLACING_STORE)->setWithExpire((string) $order->id(), microtime(TRUE), 60);
                }
            }
            finally {
                $lock->release($lockName);
            }
            if ($covered) {
                return;
            }
        }

        try {
            $remote_state = $this->getPaymentStatus($order->id());
        } catch (PaynetEasyException $e) {
            throw new PaymentGatewayException('PaynetEasy status request failed for order ' . $order->id() . '.');
        }
        if ($remote_state && trim((string) ($remote_state['merchant-order-id'] ?? '')) !== (string) $order->id()) {
            throw new PaymentGatewayException('PaynetEasy status does not match order ' . $order->id() . '.');
        }
        $requestTime = $this->time->getRequestTime();

        $remote_status = trim((string) ($remote_state['status'] ?? ''));
        if ($remote_status == 'approved') {
            $paid = $this->recordApprovedPayment($order, $remote_state, TRUE);
            if ($paid) {
                \Drupal::messenger()->addMessage($this->t('Your payment was successful with Order id : @orderid has been received at : @date', ['@orderid' => $order->id(), '@date' => date("d-m-Y H:i:s", $requestTime)]));
                // The server callback may have placed the order meanwhile: checkout holds
                // an older copy of it and would place it a second time
                $this->redirectIfPlaced($order);
                return;
            }
            // The order was changed after the payment was started
            \Drupal::messenger()->addError($this->t('The paid amount does not match the order total. Please contact the store.'));
            throw new PaymentGatewayException('PaynetEasy paid amount does not match order ' . $order->id() . '.');
        } elseif ($remote_status == 'processing') {
            // "processing" is not a final PaynetEasy status: do not record a
            // payment and do not let checkout place the order on it.
            \Drupal::messenger()->addWarning($this->t('Your payment with Order id : @orderid is still being processed. Please wait a few minutes before trying again to avoid a duplicate charge.', ['@orderid' => $order->id()]));
            throw new PaymentGatewayException('PaynetEasy payment for order ' . $order->id() . ' is still processing.');
        } elseif ($remote_status === Onsite::STATUS_UNKNOWN) {
            // A payment of the order is left to the store: no new payment
            \Drupal::messenger()->addWarning($this->t('The result of the payment is not known yet. Please do not pay again: the store will check the payment and contact you.'));
            throw new PaymentGatewayException('The result of the PaynetEasy payment for order ' . $order->id() . ' is not known.');
        } else {
            throw new PaymentGatewayException('PaynetEasy payment for order ' . $order->id() . ' is not approved: ' . ($remote_status !== '' ? $remote_status : 'no status') . '.');
        }
    }

    /**
     * Handler for notify, called as a webhook after a payment attempt.
     * Can be used for a refund
     * @param object $request - webhook request
     * @return string response status
     */
    public function onNotify(Request $request)
    {
        $this->setPayneteasyLogger();
        $this->logger->setOption('additionalCommonText', 'onNotify-' . rand(1111, 9999));

        $orderId = $request->get('client_orderid') ?? $request->get('merchant_order') ?? '';
        $orderId = is_scalar($orderId) ? (string) $orderId : '';
        // Who sends it is decided before the order is read: a notification that is not
        // signed by this gateway gets the same answer for any order number, and
        // nothing is read, written or asked from the gateway for it
        if (!ctype_digit($orderId)
            || !GatewayRequestLimit::isSignedByGateway($request, $orderId, (string) ($this->configuration['control_key'] ?? ''))) {
            return new Response('Bad request', 400);
        }
        // The same notification is taken at most once in a short window
        if (!GatewayRequestLimit::isFirstNotice($request)) {
            return new Response('error', 503, ['Retry-After' => (string) GatewayRequestLimit::NOTICE_WINDOW]);
        }
        /** @var \Drupal\commerce_order\Entity\OrderInterface|null $order */
        $order = $this->entityTypeManager->getStorage('commerce_order')->load($orderId);
        if (!$order || $order->get('payment_gateway')->target_id != $this->parentEntity->id()) {
            if ($order) {
                // A payment form of this gateway may have been paid after the order was
                // switched to another payment method: the store is told about it
                $notified = $request->get('orderid');
                try {
                    if ($this->noteSwitchedPayment($order, is_scalar($notified) ? trim((string) $notified) : '') !== '') {
                        return new Response('OK');
                    }
                }
                catch (\Throwable $e) {
                    // Not final yet or not readable: the gateway sends it again
                    $this->logger->error('Notification failed for order ' . $orderId . ': ' . $e->getMessage());
                    return new Response('error', 503, ['Retry-After' => '60']);
                }
            }
            $this->logger->error('Notification for order ' . $orderId . ' is not for this gateway: ' . ($order ? 'the order uses another payment method' : 'no such order'));
            return new Response('Unknown order', 404);
        }

        // The status and the payment id of a signed notification are signed too
        $status = $request->get('status');
        $notified = $request->get('orderid');
        return $this->updateFromGateway($order, TRUE,
            is_scalar($status) ? trim((string) $status) : '',
            is_scalar($notified) ? trim((string) $notified) : '');
    }

    /**
     * Asks the gateway for the status of the order and records an approved payment.
     * Nothing from the request is used.
     *
     * A signed notification ($signed) that reports a final status ($noticeStatus)
     * is answered by its own payment form ($noticeId): it is done when the gateway
     * shows that form final and an approved one is recorded (or the store is told
     * about it). While the form is not final, its status cannot be read, or an
     * approved form is not recorded, the answer is an error and the gateway sends
     * the notification again. So is a failed check for a second payment of a paid
     * order.
     *
     * @param \Drupal\commerce_order\Entity\OrderInterface $order
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function updateFromGateway(OrderInterface $order, bool $signed = FALSE, string $noticeStatus = '', string $noticeId = '')
    {
        $this->setPayneteasyLogger();
        try {
            return $this->recordFromGateway($order, $signed, $noticeStatus, $noticeId);
        }
        catch (\Throwable $e) {
            // The gateway sends the notification again
            $this->logger->error('Notification failed for order ' . $order->id() . ': ' . $e->getMessage());
            return new Response('error', 503, ['Retry-After' => '60']);
        }
    }

    private function recordFromGateway(OrderInterface $order, bool $signed, string $noticeStatus, string $noticeId): Response
    {
        if (!$signed) {
            // Not a gateway notification: the order is checked as a whole
            return $this->recordOrderFromGateway($order);
        }
        if (!$this->isOwnAttempt($order, $noticeId)) {
            $this->logger->error('Order ' . $order->id() . ': the notification names a payment ' . $noticeId . ' that is not a payment form of this order');
            return new Response('Unknown payment', 400);
        }
        if ($noticeStatus === 'processing') {
            // Nothing final to record; other forms of the order do not hold it back
            return new Response('OK');
        }

        if ($order->isPaid()) {
            // A paid order is placed first, whatever the answer about the form below
            $this->placePaidOrder($order);
        }
        // The notification is answered by its own payment form: another form of the
        // order neither holds it back nor stands for it
        $notified = $this->attemptStatus((string) $order->id(), $noticeId);
        $state = trim((string) ($notified['status'] ?? ''));
        $type = strtolower(trim((string) ($notified['transaction-type'] ?? '')));
        if (!in_array($state, array_merge(['approved'], self::FINAL_DECLINED), TRUE)) {
            $this->logger->error('Order ' . $order->id() . ': the payment form ' . $noticeId . ' of the notification is not final yet');
            return new Response('Payment not final yet', 503, ['Retry-After' => '60']);
        }
        $payment_storage = $this->entityTypeManager->getStorage('commerce_payment');
        $scan = $order->isPaid();
        if ($scan) {
            // Another charged form whose notification was lost is looked for too, after
            // the answer: the look never holds this notification back
            $this->noteUnrecordedPaymentLater($order);
        }
        if (!in_array($type, ['', 'sale'], TRUE)) {
            // A refund or chargeback: the module makes no refunds of payment forms, so it is
            // left to the store (recorded or not), the order is not changed
            Onsite::notePayment((string) $order->id(), (string) $this->parentEntity->id(), $noticeId, $type, $state);
            return new Response('OK');
        }
        if ($state !== 'approved') {
            $this->keepDecline($order, $noticeId, $notified);
            return new Response('OK');
        }

        // The first approval that covers the order pays it; a later one is told to the store
        if (!$order->isPaid()) {
            // The checked answer about this form is recorded
            $this->recordApprovedPayment($order, $notified);
        }
        if (!Onsite::isRecordedPayment((string) $order->id(), (string) $noticeId, (string) $this->parentEntity->id())) {
            $fresh = $this->entityTypeManager->getStorage('commerce_order')->loadUnchanged($order->id());
            if ($fresh && (string) $fresh->get('payment_gateway')->target_id !== (string) $this->parentEntity->id()) {
                // The order uses another payment method now: the store has been told
                return new Response('OK');
            }
            if (!$fresh || !$this->isPaidByPayments($fresh)) {
                // No amount, or another currency than the order
                Onsite::notePayment((string) $order->id(), (string) $this->parentEntity->id(), $noticeId, 'sale', 'approved', 'it does not match the order amount or currency, it is not recorded');
                return new Response('OK');
            }
            $this->noteSecondPayment($order, $noticeId);
        }
        // The customer may never come back to the site: place the order here.
        $this->placePaidOrder($order);
        if (!$scan) {
            // This approval has paid the order: another charged form is looked for too
            $fresh = $this->entityTypeManager->getStorage('commerce_order')->loadUnchanged($order->id());
            if ($fresh && $this->isPaidByPayments($fresh)) {
                $this->noteUnrecordedPaymentLater($order);
            }
        }
        return new Response('OK');
    }

    /**
     * For the card gateway of the module: whether the payment form $paynetOrderId of this
     * gateway stops a card sale of the order. "approved" (paid and not recorded, or a
     * refund or chargeback of it left to the store), "processing", "failed" (not readable
     * or not final), or an empty string (recorded, or a declined form, kept as final).
     */
    public function formAttemptGate(OrderInterface $order, string $paynetOrderId): string
    {
        $this->setPayneteasyLogger();
        $orderId = (string) $order->id();
        if (Onsite::isRecordedPayment($orderId, $paynetOrderId, (string) $this->parentEntity->id())) {
            return '';
        }
        if ($this->hasFinalStatusColumn() && \Drupal::database()->select('payneteasy_payments', 'pp')
                ->fields('pp', ['id'])
                ->condition('pp.merchant_order_id', (int) $orderId)
                ->condition('pp.paynet_order_id', $paynetOrderId)
                ->condition('pp.final_status', self::FINAL_DECLINED, 'IN')
                ->range(0, 1)
                ->execute()->fetchField()) {
            return '';
        }
        try {
            $status = $this->attemptStatus($orderId, $paynetOrderId);
        } catch (\Throwable $e) {
            $this->logger->error('Order ' . $orderId . ': the payment form ' . $paynetOrderId . ' could not be checked: ' . $e->getMessage());
            return 'failed';
        }
        $state = trim((string) ($status['status'] ?? ''));
        $type = strtolower(trim((string) ($status['transaction-type'] ?? '')));
        if (!in_array($type, ['', 'sale'], TRUE)) {
            // A refund or chargeback of a form not recorded here: left to the store
            Onsite::notePayment($orderId, (string) $this->parentEntity->id(), $paynetOrderId, $type, $state);
            return 'approved';
        }
        if (in_array($state, ['approved', 'processing'], TRUE)) {
            return $state;
        }
        if (!in_array($state, self::FINAL_DECLINED, TRUE)) {
            return 'failed';
        }
        $this->keepDecline($order, $paynetOrderId, $status);
        return '';
    }

    /**
     * Keeps a declined payment form of this gateway as final: the gateway is not
     * asked about it again. Only a decline of the sale itself (a declined refund
     * leaves the sale paid).
     */
    private function keepDecline(OrderInterface $order, string $paynetOrderId, array $status): void
    {
        if (!$this->hasFinalStatusColumn() || trim((string) ($status['type'] ?? '')) !== 'status-response'
            || !in_array(strtolower(trim((string) ($status['transaction-type'] ?? ''))), ['', 'sale'], TRUE)
            || !in_array(trim((string) ($status['status'] ?? '')), self::FINAL_DECLINED, TRUE)) {
            return;
        }
        $query = \Drupal::database()->update('payneteasy_payments')
            ->fields(['final_status' => trim((string) $status['status'])])
            ->condition('merchant_order_id', (int) $order->id())
            ->condition('paynet_order_id', $paynetOrderId);
        if (self::hasGatewayColumn()) {
            $query->condition($query->orConditionGroup()
                ->isNull('gateway_id')
                ->condition('gateway_id', ['', self::gatewayKey((string) $this->parentEntity->id())], 'IN'));
        }
        $query->execute();
    }

    /**
     * Records the approved payment form the gateway shows for the order (asked now)
     * and places the order: for a request that is not a signed notification.
     */
    private function recordOrderFromGateway(OrderInterface $order): Response
    {

        if ($order->isPaid()) {
            // Paid in full (e.g. by an earlier partial payment and this one):
            // make sure the order is placed even if the customer never returns.
            $this->placePaidOrder($order);
            $this->noteUnrecordedPaymentLater($order);
            return new Response('OK');
        }

        // Never trust the callback parameters: ask the gateway for the status.
        try {
            $remote_state = $this->getPaymentStatus($order->id());
        } catch (\Throwable $e) {
            $this->logger->error('Status request failed for order ' . $order->id() . ': ' . $e->getMessage());
            return new Response('Status request failed', 503, ['Retry-After' => '60']);
        }
        if ($remote_state && trim((string) ($remote_state['merchant-order-id'] ?? '')) !== (string) $order->id()) {
            return new Response('Order mismatch', 409);
        }

        if (($remote_state['status'] ?? '') === 'approved') {
            if (!$this->recordApprovedPayment($order, $remote_state)) {
                $this->logger->error('Order ' . $order->id() . ': paid amount does not match the order total');
                return new Response('OK');
            }

            // The customer may never come back to the site: place the order here.
            $this->placePaidOrder($order);
            $this->logger->debug('Order ' . $order->id() . ' paid via server callback');
        }

        return new Response('OK');
    }

    /**
     * TRUE if $paynetOrderId is a payment form of this gateway for the order (a
     * form stored before the gateway of attempts was kept counts too).
     */
    private function isOwnAttempt(OrderInterface $order, string $paynetOrderId): bool
    {
        if (!preg_match('/^[1-9][0-9]{0,18}$/', $paynetOrderId)) {
            return FALSE;
        }
        $query = \Drupal::database()->select('payneteasy_payments', 'pp');
        $query->addField('pp', 'id');
        $query->condition('pp.merchant_order_id', (int) $order->id());
        $query->condition('pp.paynet_order_id', $paynetOrderId);
        if (self::hasGatewayColumn()) {
            $query->condition($query->orConditionGroup()
                ->isNull('pp.gateway_id')
                ->condition('pp.gateway_id', ['', self::gatewayKey((string) $this->parentEntity->id())], 'IN'));
        }
        return (bool) $query->range(0, 1)->execute()->fetchField();
    }

    /**
     * The status answer of the gateway about the payment form $paynetOrderId of the order.
     *
     * @throws \Drupal\commerce_payneteasypayment\Classes\Exception\PaynetEasyException
     *   when the gateway could not be asked or did not answer about this form
     */
    private function attemptStatus(string $orderId, string $paynetOrderId): array
    {
        $data = [
            'login' => $this->login,
            'client_orderid' => $orderId,
            'orderid' => $paynetOrderId,
        ];
        $data['control'] = $this->signStatusRequest($data, $this->login, $this->control_key);
        $status = (new PaynetApi())->status($data, $this->gatewayUrl(), $this->endpoint_id);
        if (PaynetApi::isErrorAnswer($status)
            || trim((string) ($status['merchant-order-id'] ?? '')) !== $orderId
            || trim((string) ($status['paynet-order-id'] ?? '')) !== $paynetOrderId) {
            throw new PaynetEasyException('The gateway did not answer about the payment form ' . $paynetOrderId);
        }
        return $status;
    }


    /**
     * An approved payment form of an order that is already paid is not recorded
     * as a second payment: the store gets a warning to refund it, once per form.
     *
     * Every form of this gateway for the order that is neither recorded nor known
     * as final is asked about, the ones checked longest ago first, for at most
     * SCAN_SECONDS per run; a form with a final answer is not asked again. While a
     * form remains unchecked (not reached, not readable, in progress) the check
     * goes on at the next notification or return, a few minutes later; a done
     * check is not repeated for an hour. It never fails the request that runs it.
     */
    private function noteUnrecordedPaymentLater(OrderInterface $order): void {
        // PHP runs it after the answer has been sent
        register_shutdown_function(function () use ($order) {
            try {
                $this->noteUnrecordedPayment($order);
            }
            catch (\Throwable $e) {
                $this->logger->error('Order ' . $order->id() . ': check for an unrecorded payment failed: ' . $e->getMessage());
            }
        });
    }

    /**
     * @see noteUnrecordedPaymentLater()
     */
    private function noteUnrecordedPayment(OrderInterface $order): void {
        $orderId = (string) $order->id();
        $store = \Drupal::keyValueExpirable('commerce_payneteasypayment.noted');
        if ($store->get($orderId) !== NULL || $store->get($orderId . ':wait') !== NULL) {
            return;
        }
        // One check per order at a time
        $lock = \Drupal::lock();
        $lockName = 'commerce_payneteasypayment:noted:' . $orderId;
        // Longer than the longest check: SCAN_SECONDS and one more request of at most 35 seconds
        if (!$lock->acquire($lockName, self::SCAN_SECONDS + 35.0 + 60.0)) {
            return;
        }
        $done = TRUE;
        try {
            $scan = \Drupal::keyValue(self::SCAN_STORE);
            $query = \Drupal::database()->select('payneteasy_payments', 'pp');
            $query->addField('pp', 'id');
            $query->addField('pp', 'paynet_order_id');
            $query->condition('pp.merchant_order_id', (int) $orderId);
            $query->condition('pp.paynet_order_id', 0, '<>');
            if (self::hasGatewayColumn()) {
                $query->condition($query->orConditionGroup()
                    ->isNull('pp.gateway_id')
                    ->condition('pp.gateway_id', ['', self::gatewayKey((string) $this->parentEntity->id())], 'IN'));
            }
            if ($this->hasFinalStatusColumn()) {
                $query->condition($query->orConditionGroup()
                    ->isNull('pp.final_status')
                    ->condition('pp.final_status', self::FINAL_DECLINED, 'NOT IN'));
            }
            $todo = [];
            foreach ($query->execute()->fetchAllKeyed() as $attemptId => $paynetOrderId) {
                $info = $scan->get((string) $attemptId);
                if (empty($info['final']) && !Onsite::isRecordedPayment($orderId, (string) $paynetOrderId, (string) $this->parentEntity->id())) {
                    $todo[(string) $attemptId] = ['id' => (string) $paynetOrderId, 'checked' => (int) ($info['checked'] ?? 0)];
                }
            }
            // The forms checked longest ago (or never) first
            uasort($todo, function (array $a, array $b) {
                return $a['checked'] <=> $b['checked'];
            });
            // All the forms in one run, as long as SCAN_SECONDS allows
            $until = time() + self::SCAN_SECONDS;
            foreach ($todo as $attemptId => $attempt) {
                if (time() >= $until) {
                    $done = FALSE;
                    break;
                }
                $final = FALSE;
                try {
                    $status = $this->attemptStatus($orderId, $attempt['id']);
                    $state = trim((string) ($status['status'] ?? ''));
                    $type = strtolower(trim((string) ($status['transaction-type'] ?? '')));
                    if (in_array($state, array_merge(['approved'], self::FINAL_DECLINED), TRUE)) {
                        if (!in_array($type, ['', 'sale'], TRUE)) {
                            // A refund or chargeback of a form not recorded here: left to the store
                            Onsite::notePayment($orderId, (string) $this->parentEntity->id(), $attempt['id'], $type, $state);
                        }
                        elseif ($state === 'approved') {
                            $this->noteSecondPayment($order, $attempt['id']);
                        }
                        else {
                            $this->keepDecline($order, $attempt['id'], $status);
                        }
                        // Final only once its warning or its decline is stored
                        $final = TRUE;
                    }
                }
                catch (\Throwable $e) {
                    $this->logger->error('Order ' . $orderId . ': check of the payment form ' . $attempt['id'] . ' failed: ' . $e->getMessage());
                }
                $scan->set($attemptId, ['checked' => time(), 'final' => $final]);
                $done = $done && $final;
            }
        }
        catch (\Throwable $e) {
            $this->logger->error('Order ' . $orderId . ': check for an unrecorded payment failed: ' . $e->getMessage());
            $done = FALSE;
        }
        finally {
            $lock->release($lockName);
        }
        if (!$done) {
            // It goes on a few minutes later
            $store->setWithExpire($orderId . ':wait', time(), 300);
            return;
        }
        $store->setWithExpire($orderId, time(), 3600);
    }

    /**
     * The payment form $paynetOrderId of this gateway for an order that uses
     * another payment method now (it was changed after the form was made). The
     * order is not changed by it; the store is told about a paid form or a refund
     * of it (see Onsite::notePayment()), a declined form is kept as final.
     *
     * Returns "approved" for an approved sale, "final" for any other final answer,
     * and an empty string when $paynetOrderId is not such a form.
     *
     * @throws \Drupal\commerce_payneteasypayment\Classes\Exception\PaynetEasyException
     *   when the gateway could not be asked, or the form is not final yet
     */
    public function noteSwitchedPayment(OrderInterface $order, string $paynetOrderId): string
    {
        $this->setPayneteasyLogger();
        $orderId = (string) $order->id();
        if (!self::hasGatewayColumn() || (string) $order->get('payment_gateway')->target_id === (string) $this->parentEntity->id()
            || !$this->isOwnAttempt($order, $paynetOrderId)) {
            return '';
        }
        $status = $this->attemptStatus($orderId, $paynetOrderId);
        $state = trim((string) ($status['status'] ?? ''));
        $type = strtolower(trim((string) ($status['transaction-type'] ?? '')));
        if (!in_array($state, array_merge(['approved'], self::FINAL_DECLINED), TRUE)) {
            throw new PaynetEasyException('The payment form ' . $paynetOrderId . ' is not final yet');
        }
        if ($state !== 'approved' && in_array($type, ['', 'sale'], TRUE)) {
            $this->keepDecline($order, $paynetOrderId, $status);
            return 'final';
        }
        // Recorded as a payment of this gateway (gateway and id together)
        if (!Onsite::isRecordedPayment($orderId, $paynetOrderId, (string) $this->parentEntity->id())) {
            Onsite::notePayment($orderId, (string) $this->parentEntity->id(), $paynetOrderId, $type, $state, 'a payment form of the order, which uses another payment method now; it is not recorded');
        }
        return $state === 'approved' && in_array($type, ['', 'sale'], TRUE) ? 'approved' : 'final';
    }

    /**
     * Sends the customer to the last checkout step when the order has been placed
     * already (by the server callback): checkout must not place it again.
     */
    private function redirectIfPlaced(OrderInterface $order): void {
        $fresh = $this->entityTypeManager->getStorage('commerce_order')->loadUnchanged($order->id());
        if ($fresh && $fresh->getState()->getId() !== 'draft') {
            throw new NeedsRedirectException(Url::fromRoute('commerce_checkout.form', ['commerce_order' => $order->id(), 'step' => 'complete'], ['absolute' => TRUE])->toString());
        }
    }

    /**
     * Records the approved gateway payment with the amount actually paid.
     *
     * @param \Drupal\commerce_order\Entity\OrderInterface $order
     * @param array $remote_state Gateway status response.
     * @return bool TRUE if the order balance is paid in full.
     */
    private function recordApprovedPayment(OrderInterface $order, array $remote_state, bool $byCustomer = FALSE): bool {
        $amount   = trim((string) ($remote_state['amount'] ?? ''));
        $currency = strtoupper(trim((string) ($remote_state['currency'] ?? '')));
        $remoteId = (string) ($remote_state['paynet-order-id'] ?? '');

        if (!preg_match('/^\d+(\.\d{1,3})?$/', $amount) || !preg_match('/^[A-Z]{3}$/', $currency)) {
            $this->logger->error('Order ' . $order->id() . ': no amount in the gateway status');
            return FALSE;
        }

        // The customer return and the server callback may arrive at the same
        // time: the check and the save of the payment run under a lock, so
        // that only one of them records the gateway transaction.
        $lock = \Drupal::lock();
        $lockName = 'commerce_payneteasypayment:order:' . $order->id();
        if (!$lock->acquire($lockName, 30.0)) {
            $lock->wait($lockName, 30);
            if (!$lock->acquire($lockName, 30.0)) {
                // The notification is answered with an error so that the gateway sends it again
                throw new PaynetEasyException('Order ' . $order->id() . ': the payment is being recorded by another request');
            }
        }

        try {
            // The customer may have switched the order to another payment method meanwhile:
            // the form is not recorded then, the store is told
            $fresh = $this->entityTypeManager->getStorage('commerce_order')->loadUnchanged($order->id());
            if ($fresh && (string) $fresh->get('payment_gateway')->target_id !== (string) $this->parentEntity->id()) {
                Onsite::notePayment((string) $order->id(), (string) $this->parentEntity->id(), $remoteId, 'sale', 'approved', 'a payment form of the order, which uses another payment method now; it is not recorded');
                return FALSE;
            }
            if ($byCustomer) {
                // Checkout places the order right after this request: the server
                // callback leaves the placing to it (see placePaidOrder)
                \Drupal::keyValueExpirable(Onsite::PLACING_STORE)->setWithExpire((string) $order->id(), microtime(TRUE), 60);
            }
            $payment_storage = $this->entityTypeManager->getStorage('commerce_payment');

            // One payment per gateway transaction: a repeated return or callback only
            // reports whether the order is paid in full, it adds no payment.
            if ($remoteId !== '' && Onsite::isRecordedPayment((string) $order->id(), (string) $remoteId, (string) $this->parentEntity->id())) {
                return $this->isPaidByPayments($order);
            }

            // Without a gateway transaction id this approval cannot be told apart
            // from an earlier one. Not a duplicate-safe case: when the order already
            // has a payment that counts (or one in progress), no second payment is added.
            if ($remoteId === '' && $this->hasCountingPayment($order)) {
                return $this->isPaidByPayments($order);
            }

            // Another request may have paid the order meanwhile: the saved payments are
            // read under the lock, and an approval beyond them is not a second payment
            // The order is read again under the lock, as placePaidOrder() does
            $fresh = $this->entityTypeManager->getStorage('commerce_order')->loadUnchanged($order->id());
            if ($remoteId !== '' && $fresh && $this->isPaidByPayments($fresh)) {
                $this->noteSecondPayment($fresh, $remoteId);
                return TRUE;
            }

            $paid    = new Price($amount, $currency);
            $balance = $order->getBalance();

            // A payment in another currency cannot be added to the order.
            if (!$balance || $balance->getCurrencyCode() !== $currency) {
                $this->logger->error('Order ' . $order->id() . ': paid currency ' . $currency . ' does not match the order');
                return FALSE;
            }

            $payment_storage->create([
                'state' => 'completed',
                'amount' => $paid,
                'payment_gateway' => $this->parentEntity->id(),
                'order_id' => $order->id(),
                'remote_id' => $remoteId,
                'remote_state' => 'approved',
            ])->save();

            // Paid in full when the saved payments, read again, cover the order; above its
            // total the store is told once
            $fresh = $this->entityTypeManager->getStorage('commerce_order')->loadUnchanged($order->id());
            $due = $fresh ? $this->dueByPayments($fresh) : NULL;
            if ($due && $due->isNegative()) {
                Onsite::noteExtraPayment((string) $order->id(), (string) $this->parentEntity->id(), $remoteId);
            }
            return $due !== NULL && !$due->isPositive();
        }
        finally {
            $lock->release($lockName);
        }
    }

    /**
     * Tells the store once about an approved payment of an order that its saved
     * payments cover already: it is not recorded as a second payment.
     */
    private function noteSecondPayment(OrderInterface $order, string $remoteId): void {
        Onsite::notePayment((string) $order->id(), (string) $this->parentEntity->id(), $remoteId, 'sale', 'approved', 'one more payment of an order that is paid already; it is not recorded, refund it if needed');
    }

    /**
     * TRUE if the order has a payment that is in progress or counts towards its total.
     */
    private function hasCountingPayment(OrderInterface $order): bool {
        $payments = $this->entityTypeManager->getStorage('commerce_payment')->loadMultipleByOrder($order);
        foreach ($payments as $payment) {
            if (in_array($payment->getState()->getId(), ['authorization', 'completed', 'partially_refunded'], TRUE)) {
                return TRUE;
            }
        }

        return FALSE;
    }

    /**
     * TRUE if the saved payments of the order cover its total.
     *
     * The paid total of the order entity is updated only at the end of the
     * request that saved a payment, so a concurrent request reads the payments.
     */
    private function isPaidByPayments(OrderInterface $order): bool {
        $due = $this->dueByPayments($order);
        return $due !== NULL && !$due->isPositive();
    }

    /**
     * What is still owed for the order after its saved payments, or NULL for an
     * order without a total.
     */
    private function dueByPayments(OrderInterface $order): ?Price {
        $total = $order->getTotalPrice();
        if (!$total) {
            return NULL;
        }

        $due = $total;
        $payments = $this->entityTypeManager->getStorage('commerce_payment')->loadMultipleByOrder($order);
        foreach ($payments as $payment) {
            if (!in_array($payment->getState()->getId(), ['completed', 'partially_refunded'], TRUE)
                || $payment->getAmount()->getCurrencyCode() !== $total->getCurrencyCode()) {
                continue;
            }
            $due = $due->subtract($payment->getAmount())->add($payment->getRefundedAmount() ?: new Price('0', $total->getCurrencyCode()));
        }

        return $due;
    }

    /**
     * Places a draft order that is paid in full, as checkout would.
     */
    private function placePaidOrder(OrderInterface $order): void {
        // Two notifications may come together, and the order was loaded before
        // the wait for the lock: it is read again under the lock.
        $lock = \Drupal::lock();
        $lockName = 'commerce_payneteasypayment:order:' . $order->id();
        if (!$lock->acquire($lockName, 30.0)) {
            $lock->wait($lockName, 30);
            if (!$lock->acquire($lockName, 30.0)) {
                throw new PaynetEasyException('Order ' . $order->id() . ' is being changed by another request');
            }
        }
        try {
            $placing = \Drupal::keyValueExpirable(Onsite::PLACING_STORE)->get((string) $order->id());
            $until = $placing !== NULL ? microtime(TRUE) + max(0.0, Onsite::PLACING_SECONDS - (microtime(TRUE) - (float) $placing)) : 0.0;
            do {
                $order = $this->entityTypeManager->getStorage('commerce_order')->loadUnchanged($order->id());
                if (!$order || $order->getState()->getId() !== 'draft' || microtime(TRUE) >= $until) {
                    break;
                }
                // The customer's request has just recorded a payment and places the order
                usleep(200000);
            } while (TRUE);
            $state = $order ? $order->getState() : NULL;
            // The order may have been changed since it was found paid: only an order
            // its saved payments still cover is placed
            if ($state && $state->getId() === 'draft' && $this->isPaidByPayments($order)
                && in_array('place', array_keys($state->getTransitions()), TRUE)) {
                $state->applyTransitionById('place');
                $order->unlock();
                $order->set('checkout_step', 'complete');
                $order->save();
            }
        }
        finally {
            $lock->release($lockName);
        }
    }

    /**
     * The value stored in the gateway_id column for a payment gateway id (the
     * column is 64 characters long, a longer id is stored as its hash).
     */
    public static function gatewayKey(string $gatewayId): string
    {
        return strlen($gatewayId) <= 64 ? $gatewayId : sha1($gatewayId);
    }

    /**
     * TRUE once the update that stores the gateway of attempts has run.
     */
    public static function hasGatewayColumn(): bool
    {
        static $exists = NULL;
        if ($exists === NULL) {
            $exists = \Drupal::database()->schema()->fieldExists('payneteasy_payments', 'gateway_id');
        }
        return $exists;
    }

    /**
     * TRUE once the update that stores the final status of attempts has run.
     */
    private function hasFinalStatusColumn(): bool
    {
        static $exists = NULL;
        if ($exists === NULL) {
            $exists = \Drupal::database()->schema()->fieldExists('payneteasy_payments', 'final_status');
        }
        return $exists;
    }

    /**
     * Address of the open payment form that earlierAttemptStatus() found ("reuse")
     */
    private string $openFormUrl = '';

    /**
     * Status of the earlier payments of the order that blocks a new form:
     * "approved" (a form paid, not recorded yet), "unknown" (the gateway could not
     * be asked), "card" (a payment of the order may have been made: a card sale
     * without an answer or not recorded, or a payment left to the store),
     * "processing" (a card sale in progress, or the last payment form in progress
     * for another amount), "reuse" (the last payment form, made less than
     * OPEN_FORM_SECONDS ago for the same amount, is in progress: the customer is sent
     * to it again, see openFormUrl()) or "paid" (the saved payments cover the order);
     * an empty string otherwise.
     */
    public function earlierAttemptStatus(OrderInterface $order): string
    {
        $this->setPayneteasyLogger();
        // The checks run under the order lock, which the card step holds while it sends a
        // sale: a card sale sent meanwhile is seen here
        $lock = \Drupal::lock();
        $lockName = 'commerce_payneteasypayment:order:' . $order->id();
        if (!$lock->acquire($lockName, Onsite::SALE_LOCK_SECONDS)) {
            return 'unknown';
        }
        $keep = FALSE;
        try {
            // An order the saved payments cover already needs no gateway request
            $fresh = $this->entityTypeManager->getStorage('commerce_order')->loadUnchanged($order->id());
            if ($fresh && $fresh->getTotalPrice() && $fresh->getTotalPrice()->isPositive() && $this->isPaidByPayments($fresh)) {
                return 'paid';
            }
            $cards = $this->cardGateways();
            // A card sale of this order got no answer: it may have been made, so no payment
            // form is made until its result comes or the wait is over. The card gateway the
            // attempt belongs to looks the sale up by the order number first.
            $query = \Drupal::database()->select('payneteasy_payments', 'pp')
                ->fields('pp', ['id'])
                ->condition('pp.merchant_order_id', (int) $order->id())
                ->condition('pp.paynet_order_id', 0);
            if (self::hasGatewayColumn()) {
                $query->addField('pp', 'gateway_id');
            }
            foreach ($query->execute()->fetchAll() as $marker) {
                $card = $cards[(string) ($marker->gateway_id ?? '')] ?? NULL;
                if ($card) {
                    $found = $card->lostSaleGate($order, (string) $marker->id);
                    if ($found === 'failed') {
                        return 'unknown';
                    }
                    if ($found !== '') {
                        return $found === 'processing' ? 'processing' : 'card';
                    }
                    continue;
                }
                // The card gateway of the attempt is not known: only its wait counts
                $info = \Drupal::keyValue(Onsite::UNKNOWN_STORE)->get((string) $marker->id);
                if (is_array($info) && (int) ($info['created'] ?? 0) > 0 && time() - (int) $info['created'] < Onsite::UNKNOWN_SECONDS) {
                    return 'card';
                }
            }
            // A card sale of the order with its gateway id and not recorded as a payment of its
            // gateway: while it may be paid no payment form is made. Every such sale is checked
            // (the rows are filtered here, not cut by a limit); a declined sale is kept as final.
            if ($cards && self::hasGatewayColumn()) {
                $recorded = [];
                foreach ($this->entityTypeManager->getStorage('commerce_payment')->loadByProperties(['order_id' => $order->id()]) as $payment) {
                    $recorded[self::gatewayKey((string) $payment->getPaymentGatewayId()) . ':' . $payment->getRemoteId()] = TRUE;
                }
                $query = \Drupal::database()->select('payneteasy_payments', 'pp');
                $query->addField('pp', 'paynet_order_id');
                $query->addField('pp', 'gateway_id');
                $query->condition('pp.merchant_order_id', (int) $order->id());
                $query->condition('pp.paynet_order_id', 0, '<>');
                $query->condition('pp.gateway_id', array_map('strval', array_keys($cards)), 'IN');
                if ($this->hasFinalStatusColumn()) {
                    $query->condition($query->orConditionGroup()
                        ->isNull('pp.final_status')
                        ->condition('pp.final_status', self::FINAL_DECLINED, 'NOT IN'));
                }
                $query->orderBy('pp.id', 'DESC');
                foreach ($query->execute()->fetchAll() as $attempt) {
                    if (isset($recorded[(string) $attempt->gateway_id . ':' . $attempt->paynet_order_id])) {
                        continue;
                    }
                    $state = $cards[(string) $attempt->gateway_id]->cardAttemptGate($order, (string) $attempt->paynet_order_id);
                    if ($state === 'failed') {
                        return 'unknown';
                    }
                    if ($state !== '') {
                        return $state === 'processing' ? 'processing' : 'card';
                    }
                }
            }
            try {
                $status = $this->getPaymentStatus((string) $order->id());
            } catch (\Throwable $e) {
                $this->logger->error('Status request failed for order ' . $order->id() . ': ' . $e->getMessage());
                return 'unknown';
            }
            $state = trim((string) ($status['status'] ?? ''));
            if ($state === 'approved'
                && !Onsite::isRecordedPayment((string) $order->id(), trim((string) ($status['paynet-order-id'] ?? '')), (string) $this->parentEntity->id())) {
                return 'approved';
            }
            // The last payment form of the order is in progress (the customer may be paying it
            // in another tab): the customer goes to the same form while it is less than
            // OPEN_FORM_SECONDS old and for the same amount; for another amount no new form is
            // made meanwhile. An older form, or one this version did not keep, does not block.
            if ($state === 'processing') {
                $open = \Drupal::keyValueExpirable(self::FORM_STORE)->get(self::gatewayKey((string) $this->parentEntity->id()) . ':' . $order->id());
                if (is_array($open) && (string) ($open['paynet_order_id'] ?? '') !== ''
                    && (string) ($open['paynet_order_id'] ?? '') === trim((string) ($status['paynet-order-id'] ?? ''))
                    && in_array(strtolower(trim((string) ($status['transaction-type'] ?? ''))), ['', 'sale'], TRUE)) {
                    $fresh = $this->entityTypeManager->getStorage('commerce_order')->loadUnchanged($order->id());
                    $due = $fresh ? $this->dueByPayments($fresh) : NULL;
                    $url = (string) ($open['url'] ?? '');
                    if ($due && $url !== '' && strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https'
                        && number_format((float) $due->getNumber(), 2, '.', '') === (string) ($open['amount'] ?? '')
                        && $due->getCurrencyCode() === (string) ($open['currency'] ?? '')) {
                        $this->openFormUrl = $url;
                        return 'reuse';
                    }
                    return 'processing';
                }
            }
            if ($state === Onsite::STATUS_UNKNOWN) {
                // A payment of the order is left to the store
                return 'card';
            }

            // A payment recorded meanwhile (by a notification, say) is looked for right before
            // a new form is allowed
            $fresh = $this->entityTypeManager->getStorage('commerce_order')->loadUnchanged($order->id());
            $due = $fresh ? $this->dueByPayments($fresh) : NULL;
            if ($due && $fresh->getTotalPrice()->isPositive() && !$due->isPositive()) {
                return 'paid';
            }
            // A new form is allowed: the lock is kept until the form is made (see
            // releaseFormLock()), so no card sale starts in between. The checks may have
            // taken long: the lock is renewed, and a lock lost meanwhile allows no form.
            if (!$lock->acquire($lockName, Onsite::SALE_LOCK_SECONDS)) {
                return 'unknown';
            }
            $keep = TRUE;
            return '';
        }
        finally {
            if (!$keep) {
                $lock->release($lockName);
            }
        }
    }

    /**
     * Address of the open payment form found by earlierAttemptStatus() ("reuse")
     */
    public function openFormUrl(): string
    {
        return $this->openFormUrl;
    }

    /**
     * Keeps the payment form just made for the order (see FORM_STORE)
     */
    public function keepOpenForm(OrderInterface $order, string $paynetOrderId, string $url, string $amount, string $currency): void
    {
        \Drupal::keyValueExpirable(self::FORM_STORE)->setWithExpire(
            self::gatewayKey((string) $this->parentEntity->id()) . ':' . $order->id(),
            ['paynet_order_id' => $paynetOrderId, 'url' => $url, 'amount' => $amount, 'currency' => $currency],
            self::OPEN_FORM_SECONDS
        );
    }

    /**
     * Releases the order lock that earlierAttemptStatus() keeps when it allows a form.
     */
    public function releaseFormLock(OrderInterface $order): void
    {
        \Drupal::lock()->release('commerce_payneteasypayment:order:' . $order->id());
    }

    /**
     * What the saved payments leave owed for the order read again now (the amount of
     * a new form), or NULL for an order without a total.
     */
    public function amountOwed(OrderInterface $order): ?Price
    {
        $fresh = $this->entityTypeManager->getStorage('commerce_order')->loadUnchanged($order->id());
        return $fresh ? $this->dueByPayments($fresh) : NULL;
    }

    /**
     * Finishes an order whose saved payments cover it (a payment recorded by a
     * notification may have left it in checkout): the order is placed, as
     * checkout would place it.
     */
    public function completePaidOrder(OrderInterface $order): void
    {
        $this->setPayneteasyLogger();
        $this->placePaidOrder($order);
    }

    /**
     * The card gateways of the module by the stored gateway key of their attempts.
     *
     * @return \Drupal\commerce_payneteasypayment\Plugin\Commerce\PaymentGateway\Onsite[]
     */
    private function cardGateways(): array
    {
        $cards = [];
        foreach ($this->entityTypeManager->getStorage('commerce_payment_gateway')->loadMultiple() as $gateway) {
            try {
                $plugin = $gateway->getPlugin();
            } catch (\Throwable $e) {
                continue;
            }
            if ($plugin instanceof Onsite) {
                $cards[self::gatewayKey((string) $gateway->id())] = $plugin;
            }
        }
        return $cards;
    }

    private function getPaymentStatus(string $orderId): array
    {
        // All attempts of the order, newest first (the customer may pay in an older tab).
        // Preferred: an approved attempt not recorded yet, then a processing one,
        // then an approved one already recorded, otherwise the latest attempt.
        // An attempt the gateway has already declined does not change any more:
        // its stored status is used and the gateway is not asked again.
        $hasFinalStatus = $this->hasFinalStatusColumn();
        $query = \Drupal::database()->select('payneteasy_payments', 'pp');
        $query->addField('pp', 'id');
        $query->addField('pp', 'paynet_order_id');
        if ($hasFinalStatus) {
            $query->addField('pp', 'final_status');
        }
        $hasGateway = self::hasGatewayColumn();
        if ($hasGateway) {
            $query->addField('pp', 'gateway_id');
        }
        $query->condition('pp.merchant_order_id', $orderId);
        $query->orderBy('pp.id', 'DESC');
        $query->range(0, 20);
        // Without an attempt there is nothing to ask: a status request without the
        // gateway id is answered by the merchant order number, which may belong to
        // a transaction of another shop or of an earlier database
        $attempts = $query->execute()->fetchAll();

        $action_url = $this->gatewayUrl();

        $payment_storage = $this->entityTypeManager->getStorage('commerce_payment');
        $paynetApi = new PaynetApi();
        $latest = $processing = $recorded = $failed = NULL;
        $unsettled = FALSE;

        foreach ($attempts as $attempt) {
            $paynetOrderId = (string) $attempt->paynet_order_id;
            // An attempt of the other gateway of the module is asked with its own settings
            if ($hasGateway && (string) ($attempt->gateway_id ?? '') !== '' && (string) $attempt->gateway_id !== self::gatewayKey((string) $this->parentEntity->id())) {
                continue;
            }
            if ($paynetOrderId === '0') {
                // A card sale without an answer (the card gateway of the module): nothing to ask
                continue;
            }
            $finalStatus = trim((string) ($attempt->final_status ?? ''));
            if (in_array($finalStatus, self::FINAL_DECLINED, TRUE)) {
                $latest = $latest ?? [
                    'type' => 'status-response',
                    'status' => $finalStatus,
                    'paynet-order-id' => $paynetOrderId,
                    'merchant-order-id' => (string) $orderId,
                ];
                continue;
            }

            $data = [
                'login' => $this->login,
                'client_orderid' => $orderId,
                'orderid' => $paynetOrderId,
            ];
            $data['control'] = $this->signStatusRequest($data, $this->login, $this->control_key);

            // Logging input
            $this->logger->debug(
                __FUNCTION__ . ' > status - INPUT: ', [
                'arguments' => [
                    'client_orderid' => $orderId,
                    'paynetOrderId' => $paynetOrderId
                ]
            ]);

            try {
                $response = $paynetApi->status(
                    $data,
                    $action_url,
                    $this->endpoint_id
                );
            } catch (PaynetEasyException $e) {
                // An attempt already recorded as a payment needs no answer
                if (!$payment_storage->loadByProperties(['order_id' => $orderId, 'remote_id' => $paynetOrderId])) {
                    $failed = $failed ?? $e;
                }
                continue;
            }

            // Logging output
            $this->logger->debug(
                __FUNCTION__ . ' > status - OUTPUT: ', [
                'order_id' => $orderId, 'status' => trim((string) ($response['status'] ?? ''))
            ]);

            // An error answer about an attempt of this gateway says nothing about the
            // sale: it may be paid, so the attempt counts as not checked
            if (PaynetApi::isErrorAnswer($response)) {
                if ($hasGateway && (string) ($attempt->gateway_id ?? '') === self::gatewayKey((string) $this->parentEntity->id())
                    && !$payment_storage->loadByProperties(['order_id' => $orderId, 'remote_id' => $paynetOrderId])) {
                    $failed = $failed ?? new PaynetEasyException('The gateway answered the status request of the attempt ' . $paynetOrderId . ' with an error');
                }
                continue;
            }
            // The gateway answers for any transaction id: use only answers about this
            // attempt of this order
            if (trim((string) ($response['merchant-order-id'] ?? '')) !== (string) $orderId
                || trim((string) ($response['paynet-order-id'] ?? '')) !== $paynetOrderId) {
                continue;
            }

            $status = trim((string) ($response['status'] ?? ''));

            // Only a declined sale of this order: a declined refund leaves the sale paid
            if ($hasFinalStatus && (int) $attempt->id > 0 && in_array($status, self::FINAL_DECLINED, TRUE)
                && trim((string) ($response['type'] ?? '')) === 'status-response'
                && trim((string) ($response['merchant-order-id'] ?? '')) === (string) $orderId
                && trim((string) ($response['paynet-order-id'] ?? '')) === $paynetOrderId
                && in_array(strtolower(trim((string) ($response['transaction-type'] ?? ''))), ['', 'sale'], TRUE)) {
                \Drupal::database()->update('payneteasy_payments')
                    ->fields(['final_status' => $status])
                    ->condition('id', (int) $attempt->id)
                    ->execute();
            }

            // Any operation but a sale (a refund, chargeback, cancel) of a sale not recorded
            // here is never taken as a payment: with a single attempt an approved refund or
            // chargeback means the money has gone back (below); anything else is left to the
            // store and the order is not changed
            $type = strtolower(trim((string) ($response['transaction-type'] ?? '')));
            if (!in_array($type, ['', 'sale'], TRUE)
                && !($status === 'approved' && in_array($type, self::NOT_A_PAYMENT, TRUE) && Onsite::relevantAttempts((string) $orderId, (string) $this->parentEntity->id()) === 1)
                && !Onsite::isRecordedPayment((string) $orderId, (string) $paynetOrderId, (string) $this->parentEntity->id())) {
                Onsite::notePayment((string) $orderId, (string) $this->parentEntity->id(), $paynetOrderId, $type, $status);
                $unsettled = TRUE;
                continue;
            }

            if ($status === 'approved') {
                $isRecorded = Onsite::isRecordedPayment((string) $orderId, $paynetOrderId, (string) $this->parentEntity->id());
                // Only a sale is a payment: an approved refund or chargeback never is
                if (!in_array(strtolower(trim((string) ($response['transaction-type'] ?? ''))), ['', 'sale'], TRUE)) {
                    $this->logger->error('Order ' . $orderId . ': sale ' . $paynetOrderId . ' has a later ' . trim((string) $response['transaction-type']) . ' at the gateway, it is not taken as a payment');
                    $response['status'] = $status = 'reversed';
                }
                elseif (!$isRecorded) {
                    return $response;
                }
                else {
                    $recorded = $recorded ?? $response;
                }
            }
            if ($status === 'processing' && $processing === NULL) {
                $processing = $response;
            }
            if ($latest === NULL) {
                $latest = $response;
            }
        }

        if ($unsettled) {
            // The result of the order is not known: no new payment (also while another form is
            // in progress), the order is not changed
            return ['status' => Onsite::STATUS_UNKNOWN, 'merchant-order-id' => (string) $orderId];
        }
        if ($failed) {
            // An attempt that could not be read may be paid: no new payment, whatever the others show
            throw $failed;
        }
        return $processing ?? $recorded ?? $latest ?? [];
    }


    private function signStatusRequest($requestFields, $login, $merchantControl)
    {
        $base = '';
        $base .= $login;
        $base .= $requestFields['client_orderid'];
        $base .= $requestFields['orderid'];

        return $this->signString($base, $merchantControl);
    }


    private function signPaymentRequest($data, $endpointId, $merchantControl)
    {
        $base = '';
        $base .= $endpointId;
        $base .= $data['client_orderid'];
        $base .= (int) round($data['amount'] * 100);
        $base .= $data['email'];

        return $this->signString($base, $merchantControl);
    }


    private function signString($s, $merchantControl)
    {
        return sha1($s . $merchantControl);
    }


    /**
     * Creates and configures the PaynetEasyLogger object.
     * This function sets up the logger the PaynetEasy plugin writes its log with.
     * @return void
     */
    private function setPayneteasyLogger(): void
    {
        $logger = PaynetEasyLogger::getInstance();
        $this->logger = $logger
            ->setOption('showBacktrace', true)
            ->setOption('maskSensitiveData', true)
            ->setLogFilePath(PaynetEasyLogger::getLogFile())
            ->setCustomRecording(function($message) use ($logger) {
                if ($this->logging)
                    $logger->writeToFile($message);
            }, PaynetEasyLogger::LOG_LEVEL_DEBUG);
    }
}
