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
 *     "amex", "dinersclub", "discover", "jcb", "maestro", "mastercard", "visa", "MIR"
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
            $this->configuration['login'] = $values['login'];
            // An empty field keeps the saved key
            if (trim((string) $values['control_key']) !== '') {
                $this->configuration['control_key'] = trim((string) $values['control_key']);
            }
            $this->configuration['endpoint_id'] = $values['endpoint_id'];
            $this->configuration['logging'] = $values['logging'];
            $this->configuration['mode'] = ($values['mode'] ?? 'test') === 'live' ? 'live' : 'test';
            $this->configuration['live_url'] = $values['live_url'];
            $this->configuration['sandbox_url'] = $values['sandbox_url'];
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

        // Only handle orders paid through this gateway, and never touch an
        // order that is already paid (no duplicate or downgrading payments).
        if ($order->get('payment_gateway')->target_id != $this->parentEntity->id()) {
            throw new PaymentGatewayException('Order ' . $order->id() . ' does not use this PaynetEasy gateway.');
        }
        if ($order->isPaid()) {
            return;
        }

        try {
            $remote_state = $this->getPaymentStatus($order->id());
        } catch (PaynetEasyException $e) {
            throw new PaymentGatewayException('PaynetEasy status request failed for order ' . $order->id() . '.');
        }
        if ($remote_state && trim((string) ($remote_state['merchant-order-id'] ?? '')) !== (string) $order->id()) {
            throw new PaymentGatewayException('PaynetEasy status does not match order ' . $order->id() . '.');
        }
        $payment_storage = $this->entityTypeManager->getStorage('commerce_payment');
        $requestTime = $this->time->getRequestTime();
        $message = '';

        if (trim($remote_state['status']) == 'approved') {
            $paid = $this->recordApprovedPayment($order, $remote_state);
            if (!$paid) {
                // The order was changed after the payment was started
                \Drupal::messenger()->addError($this->t('The paid amount does not match the order total. Please contact the store.'));
                throw new PaymentGatewayException('PaynetEasy paid amount does not match order ' . $order->id() . '.');
            }
            \Drupal::messenger()->addMessage($this->t('Your payment was successful with Order id : @orderid has been received at : @date', ['@orderid' => $order->id(), '@date' => date("d-m-Y H:i:s", $requestTime)]));
            return;
        } elseif (trim($remote_state['status']) == 'processing') {
            // "processing" is not a final PaynetEasy status: do not record a
            // payment and do not let checkout place the order on it.
            \Drupal::messenger()->addWarning($this->t('Your payment with Order id : @orderid is still being processed. Please wait a few minutes before trying again to avoid a duplicate charge.', ['@orderid' => $order->id()]));
            throw new PaymentGatewayException('PaynetEasy payment for order ' . $order->id() . ' is still processing.');
        } else {
            $payment = $payment_storage->create([
                'state' => 'authorization',
                'amount' => $order->getBalance(),
                'payment_gateway' => $this->parentEntity->id(),
                'order_id' => $order->id(),
                'remote_id' => $remote_state['paynet-order-id'] ?? '',
                'remote_state' => trim($remote_state['status']),
            ]);
            $message = $this->t('Your payment with Order id : @orderid failed at : @date', ['@orderid' => $order->id(), '@date' => date("d-m-Y H:i:s", $requestTime)]);
            throw new PaymentGatewayException();
        }
        $payment->save();
        \Drupal::messenger()->addMessage($message);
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

        $orderId = (string) ($request->get('client_orderid') ?? $request->get('merchant_order') ?? '');
        if (!ctype_digit($orderId)) {
            return new Response('Bad request', 400);
        }
        /** @var \Drupal\commerce_order\Entity\OrderInterface|null $order */
        $order = $this->entityTypeManager->getStorage('commerce_order')->load($orderId);
        if (!$order || $order->get('payment_gateway')->target_id != $this->parentEntity->id()) {
            return new Response('Unknown order', 404);
        }

        // Anyone can call this address: only a notification signed by the gateway
        // is not limited per address.
        if (!GatewayRequestLimit::isSignedByGateway($request, $orderId, (string) ($this->configuration['control_key'] ?? ''))
            && !GatewayRequestLimit::mayAskGateway($request)) {
            return new Response('Too many requests', 429);
        }

        return $this->updateFromGateway($order);
    }

    /**
     * Asks the gateway for the status of the order and records an approved payment.
     * Nothing from the request is used.
     *
     * @param \Drupal\commerce_order\Entity\OrderInterface $order
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function updateFromGateway(OrderInterface $order)
    {
        $this->setPayneteasyLogger();

        if ($order->isPaid()) {
            // Paid in full (e.g. by an earlier partial payment and this one):
            // make sure the order is placed even if the customer never returns.
            $this->placePaidOrder($order);
            return new Response('OK');
        }

        // Never trust the callback parameters: ask the gateway for the status.
        try {
            $remote_state = $this->getPaymentStatus($order->id());
        } catch (\Throwable $e) {
            $this->logger->error('Status request failed for order ' . $order->id() . ': ' . $e->getMessage());
            return new Response('Status request failed', 503);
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
     * Records the approved gateway payment with the amount actually paid.
     *
     * @param \Drupal\commerce_order\Entity\OrderInterface $order
     * @param array $remote_state Gateway status response.
     * @return bool TRUE if the order balance is paid in full.
     */
    private function recordApprovedPayment(OrderInterface $order, array $remote_state): bool {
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
                $this->logger->error('Order ' . $order->id() . ': the payment is being recorded by another request');
                return FALSE;
            }
        }

        try {
            $payment_storage = $this->entityTypeManager->getStorage('commerce_payment');

            // One payment per gateway transaction: a repeated return or callback only
            // reports whether the order is paid in full, it adds no payment.
            if ($remoteId !== '' && $payment_storage->loadByProperties([
                'order_id' => $order->id(),
                'remote_id' => $remoteId,
            ])) {
                return $this->isPaidByPayments($order);
            }

            // Without a gateway transaction id this approval cannot be told apart
            // from an earlier one. Not a duplicate-safe case: when the order already
            // has a payment that counts (or one in progress), no second payment is added.
            if ($remoteId === '' && $this->hasCountingPayment($order)) {
                return $this->isPaidByPayments($order);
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

            // Paid in full when the payment covers what was due before it.
            return $paid->greaterThanOrEqual($balance);
        }
        finally {
            $lock->release($lockName);
        }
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
        $total = $order->getTotalPrice();
        if (!$total) {
            return FALSE;
        }

        $paid = new Price('0', $total->getCurrencyCode());
        $payments = $this->entityTypeManager->getStorage('commerce_payment')->loadMultipleByOrder($order);
        foreach ($payments as $payment) {
            if (!in_array($payment->getState()->getId(), ['completed', 'partially_refunded'], TRUE)
                || $payment->getAmount()->getCurrencyCode() !== $total->getCurrencyCode()) {
                continue;
            }
            $paid = $paid->add($payment->getAmount())->subtract($payment->getRefundedAmount() ?: new Price('0', $total->getCurrencyCode()));
        }

        return $paid->greaterThanOrEqual($total);
    }

    /**
     * Places a draft order that is paid in full, as checkout would.
     */
    private function placePaidOrder(OrderInterface $order): void {
        $state = $order->getState();
        if ($state->getId() === 'draft' && in_array('place', array_keys($state->getTransitions()), TRUE)) {
            $state->applyTransitionById('place');
            $order->unlock();
            $order->set('checkout_step', 'complete');
            $order->save();
        }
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
     * Gets the order status from the Paynet API.
     * @param string $orderId - order ID
     * @return array
     */
    /**
     * Status of the earlier payment forms of the order that blocks a new form:
     * "approved" (paid, not recorded yet) or "unknown" (the gateway could not be
     * asked); an empty string otherwise.
     */
    public function earlierAttemptStatus(OrderInterface $order): string
    {
        $this->setPayneteasyLogger();
        try {
            $status = $this->getPaymentStatus((string) $order->id());
        } catch (\Throwable $e) {
            $this->logger->error('Status request failed for order ' . $order->id() . ': ' . $e->getMessage());
            return 'unknown';
        }
        if (trim((string) ($status['status'] ?? '')) === 'approved'
            && !$this->entityTypeManager->getStorage('commerce_payment')->loadByProperties([
                'order_id' => $order->id(),
                'remote_id' => trim((string) ($status['paynet-order-id'] ?? '')),
            ])) {
            return 'approved';
        }
        return '';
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
        $latest = $processing = $recorded = NULL;

        foreach ($attempts as $attempt) {
            $paynetOrderId = (string) $attempt->paynet_order_id;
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

            $response = $paynetApi->status(
                $data,
                $action_url,
                $this->endpoint_id
            );

            // Logging output
            $this->logger->debug(
                __FUNCTION__ . ' > status - OUTPUT: ', [
                'order_id' => $orderId, 'status' => trim((string) ($response['status'] ?? ''))
            ]);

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

            if ($status === 'approved') {
                $isRecorded = $payment_storage->loadByProperties([
                    'order_id' => $orderId,
                    'remote_id' => trim((string) ($response['paynet-order-id'] ?? '')),
                ]);
                if (!$isRecorded) {
                    return $response;
                }
                $recorded = $recorded ?? $response;
            }
            if ($status === 'processing' && $processing === NULL) {
                $processing = $response;
            }
            if ($latest === NULL) {
                $latest = $response;
            }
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
