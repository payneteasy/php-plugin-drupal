<?php

namespace Drupal\commerce_payneteasypayment\Plugin\Commerce\PaymentGateway;

require __DIR__ . '/../../../../vendor/autoload.php';

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_payment\CreditCard;
use Drupal\commerce_payment\Entity\PaymentInterface;
use Drupal\commerce_payment\Entity\PaymentMethodInterface;
use Drupal\commerce_payment\Exception\HardDeclineException;
use Drupal\commerce_payment\Exception\PaymentGatewayException;
use Drupal\commerce_payment\PaymentMethodTypeManager;
use Drupal\commerce_payment\PaymentTypeManager;
use Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\OnsitePaymentGatewayBase;
use Drupal\commerce_price\MinorUnitsConverterInterface;
use Drupal\commerce_price\Price;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\commerce\Response\NeedsRedirectException;
use Drupal\commerce_payneteasypayment\Classes\Api\PaynetApi;
use Drupal\commerce_payneteasypayment\Classes\Common\GatewayRequestLimit;
use Drupal\commerce_payneteasypayment\Classes\Common\PaynetEasyLogger;
use Drupal\commerce_payneteasypayment\Classes\Exception\PaynetEasyException;
use Symfony\Component\HttpFoundation\Request;

/**
 * Provides the On-site Paynet payment gateway.
 *
 * @CommercePaymentGateway(
 *   id = "commerce_payneteasypayment_onsite",
 *   label = "PaynetEasy (On-site - Direct method)",
 *   display_label = "PaynetEasy",
 *   forms = {
 *     "add-payment-method" = "Drupal\commerce_payneteasypayment\PluginForm\Onsite\PaymentMethodAddForm",
 *     "edit-payment-method" = "Drupal\commerce_payment\PluginForm\PaymentMethodEditForm",
 *   },
 *   payment_method_types = {"credit_card"},
 *   credit_card_types = {
 *     "amex", "dinersclub", "discover", "jcb", "maestro", "mastercard", "visa"
 *   },
 *   requires_billing_information = FALSE
 * )
 */
class Onsite extends OnsitePaymentGatewayBase implements OnsiteInterface
{
    /**
     * Status of a sale without an answer from the gateway: it may have been made.
     */
    const STATUS_UNKNOWN = 'unknown';

    /**
     * Remote state prefix of a payment whose refund the gateway has accepted
     * but not confirmed yet; the amount and currency follow it.
     */
    const REFUND_PENDING = 'refund_pending:';

    /**
     * How long a sale or a refund without an answer keeps a new one from being sent.
     */
    const UNKNOWN_SECONDS = 1800;

    /**
     * Age of an attempt without a gateway id before its sale is looked up by the order
     * number: longer than a sale request may last (35 seconds), with a margin, so a sale
     * still waiting for its answer is not taken by another request.
     */
    const LOOKUP_DELAY_SECONDS = 90;

    /**
     * The earlier attempts of the order could not be checked now.
     */
    const STATUS_UNCHECKED = 'unchecked';

    /**
     * Life time of the order lock held while a sale is sent: longer than the
     * sale request and the status requests made before it.
     */
    const SALE_LOCK_SECONDS = 300.0;

    /**
     * Life time of the refund lock of a payment: longer than the longest refund,
     * up to seven gateway requests of at most 35 seconds each with pauses between them.
     */
    const REFUND_LOCK_SECONDS = 300.0;
    /** How long the notification leaves the placing of the order to the customer's request that has just recorded the payment */
    const PLACING_SECONDS = 5.0;
    const PLACING_STORE = 'commerce_payneteasypayment.placing';

    /**
     * Gateway operations that follow a sale: their approval is not a payment.
     */
    const NOT_A_PAYMENT = ['reversal', 'chargeback'];

    /**
     * Answers of the gateway to a status request by the order number, per order, for one request
     *
     * @var array
     */
    private $lostSaleAnswers = [];

    /**
     * The payment form gateways of the module by stored gateway key, once loaded.
     *
     * @var \Drupal\commerce_payneteasypayment\Plugin\Commerce\PaymentGateway\PaynetPaymentOffsite[]|null
     */
    private $formGateways = NULL;

    /**
     * Key-value collection with the creation time of the attempts without an answer.
     */
    const UNKNOWN_STORE = 'commerce_payneteasypayment.unknown';

    /**
     * Key-value collection with the payments the store has been told about (see
     * notePayment()), by order, gateway, payment id, operation and status.
     */
    const NOTE_STORE = 'commerce_payneteasypayment.notes';

    /**
     * Exception code of a signed notification about an approved sale that is no
     * attempt of its order: it is answered 400, the gateway need not send it again.
     */
    const NOT_AN_ATTEMPT = 400;

    // Defaults: a gateway saved with an incomplete configuration still works
    private string $login = '';
    private string $control_key = '';
    private string $endpoint_id = '';
    private bool $logging = false;
    private bool $three_d_secure = false;
    private string $live_url = '';
    private string $sandbox_url = '';
    private object $logger;

    public function __construct(array $configuration, $plugin_id, $plugin_definition, EntityTypeManagerInterface $entity_type_manager, PaymentTypeManager $payment_type_manager, PaymentMethodTypeManager $payment_method_type_manager, TimeInterface $time, MinorUnitsConverterInterface $minor_units_converter)
    {
        parent::__construct($configuration, $plugin_id, $plugin_definition, $entity_type_manager, $payment_type_manager, $payment_method_type_manager, $time, $minor_units_converter);

        $this->setPayneteasyLogger();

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

        if (isset($configuration['three_d_secure']))
            $this->three_d_secure = $configuration['three_d_secure'];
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
                'three_d_secure' => false,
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

        $form['three_d_secure'] = [
            '#title' => $this->t('3D Secure'),
            '#description' => $this->t('3D Secure or Non 3D Secure (WORK ONLY WITH DIRECT INTEGRATION METHOD)'),
            '#default_value' => $this->configuration['three_d_secure'] ?: false,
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
            $this->configuration['three_d_secure'] = $values['three_d_secure'];
            $this->configuration['mode'] = ($values['mode'] ?? 'test') === 'live' ? 'live' : 'test';
            $this->configuration['live_url'] = trim((string) $values['live_url']);
            $this->configuration['sandbox_url'] = trim((string) $values['sandbox_url']);
        }
    }


    /**
     * Gets the payment data.
     * @param $payment - payment object
     * @return array
     */
    private function getPaynetPayment($order,$address,$payment_details): array
    {
        $orderId = $order->id();
        $email = $this->getCustomerEmail($order);
        // Charge what is still due: after a partial payment the balance, not the total.
        $due = $order->getBalance() ?: $order->getTotalPrice();
        $amount = $due ? number_format((float) $due->getNumber(), 2, '.', '') : 0;

        // After 3-D Secure the customer and the server callback come to the route
        // of the module: the checkout return route serves only off-site gateways.
        // The customer address carries the return token of the order; the server
        // callback is signed by the gateway and needs none.
        $return_url = GatewayRequestLimit::customerUrl('commerce_payneteasypayment.return', (string) $orderId, (string) ($this->configuration['control_key'] ?? ''));
        $callback_url = GatewayRequestLimit::moduleUrl('commerce_payneteasypayment.return', (string) $orderId, ['callback' => 1]);

        // Logging input
        $this->logger->debug(
            __FUNCTION__ . ' > saleDirect - INPUT: ', [
            'arguments' => [
                'order_id' => $orderId,
                'amount' => floatval($amount)
            ]
        ]);

        $payneteasy_card_number       = $payment_details['number']??'';
        $payneteasy_card_expiry_month = $payment_details['expiration']['month']??'';
        $payneteasy_card_expiry_year  = $payment_details['expiration']['year']??'';
        $payneteasy_card_cvv          = $payment_details['security_code']??'';

        $card_data = [
            'credit_card_number' => $payneteasy_card_number??'',
            'expire_month' => $payneteasy_card_expiry_month??'',
            'expire_year' => $payneteasy_card_expiry_year??'',
            'cvv2' => $payneteasy_card_cvv??'',
        ];

        $data = [
            'client_orderid' => (string)$orderId,
            'order_desc' => 'Order # ' . $orderId,
            'amount' => $amount,
            'currency' => $due->getCurrencyCode(),
            'address1' => $address['address_line1'],
            'city' => $address['locality'],
            'zip_code' => $address['postal_code'],
            'country' => $address['country_code'],
            'phone'      => '',
            'email'      => $email,
            'ipaddress' => $order->getIpAddress()??$_SERVER['REMOTE_ADDR'],
            'cvv2' => $card_data['cvv2'],
            'credit_card_number' => $card_data['credit_card_number'],
            'card_printed_name' => trim($address['given_name'] . ' ' . $address['family_name']),
            'expire_month' => $card_data['expire_month'],
            'expire_year' => $card_data['expire_year'],
            'first_name' => $address['given_name'],
            'last_name'  => $address['family_name'],
            'redirect_success_url' => $return_url,
            'redirect_fail_url' => $return_url,
            'redirect_url' => $return_url,
            // The server callback has no checkout session: it is answered at once
            'server_callback_url' => $callback_url,
        ];
        $data['control'] = $this->signPaymentRequest($data, $this->configuration['endpoint_id'], $this->configuration['control_key']);

        $action_url = $this->gatewayUrl();

        $paynetApi = new PaynetApi();

        // The attempt is kept, with its time, before the request leaves: if no answer is
        // ever handled (the answer is lost or this request stops while it waits), the
        // order keeps an attempt without a gateway id and no new sale is sent for a while
        $marker = $this->insertSaleMark($orderId);

        try {
            $response = $paynetApi->saleDirect(
                $data,
                $action_url,
                $this->configuration['endpoint_id']
            );
        } catch (PaynetEasyException $e) {
            if (!$e->isRequestLeft()) {
                // The request did not leave or the gateway refused it: no sale was made
                $this->removeSaleMark($marker);
            }
            throw $e;
        }

        // Logging output
        $this->logger->debug(
            __FUNCTION__ . ' > saleDirect - OUTPUT: ', [
            'order_id' => $orderId, 'status' => trim((string) ($response['status'] ?? ''))
        ]);

        $paynetOrderId = trim((string) ($response['paynet-order-id'] ?? ''));
        if (preg_match('/^[1-9][0-9]{0,18}$/', $paynetOrderId)) {
            // Every attempt is kept: the customer may pay in an older tab. The attempt
            // written before the request takes the gateway id.
            try {
                \Drupal::database()->update('payneteasy_payments')
                    ->fields(['paynet_order_id' => $paynetOrderId])
                    ->condition('id', $marker)
                    ->execute();
                \Drupal::keyValue(self::UNKNOWN_STORE)->delete((string) $marker);
            } catch (\Throwable $e) {
                // The sale exists but is not kept: the attempt stays without the id and the
                // caller marks the result as unknown
                $this->logger->error('Order ' . $orderId . ': the sale ' . $paynetOrderId . ' was made but could not be stored: ' . $e->getMessage());
                \Drupal::logger('commerce_payneteasypayment')->error('Order @order: PaynetEasy sale @id was made but could not be stored. Check it in the PaynetEasy account.', ['@order' => $orderId, '@id' => $paynetOrderId]);
                throw new PaynetEasyException('The sale could not be stored', [], 0, $e);
            }
        }
        elseif (!PaynetApi::isErrorAnswer($response)) {
            // Neither a sale id nor a refusal: the sale may have been made
            throw new PaynetEasyException('The answer to the sale request cannot be read');
        }
        else {
            // The gateway refused the request without a sale id: no sale was made
            $this->removeSaleMark($marker);
        }

        return $response;
    }

    /**
     * Writes an attempt without a gateway id for the sale about to be sent, with
     * its time: until the answer brings the id it stops a new sale of the order.
     * Returns the id of the attempt.
     */
    private function insertSaleMark(string $orderId): string
    {
        $marker = (string) \Drupal::database()->insert('payneteasy_payments')
            ->fields(['merchant_order_id' => (int) $orderId, 'paynet_order_id' => 0]
                + (PaynetPaymentOffsite::hasGatewayColumn() ? ['gateway_id' => PaynetPaymentOffsite::gatewayKey((string) $this->parentEntity->id())] : []))
            ->execute();
        try {
            \Drupal::keyValue(self::UNKNOWN_STORE)->set($marker, ['created' => time(), 'noted' => FALSE]);
        } catch (\Throwable $e) {
            // No sale is sent without the time of its attempt
            $this->removeSaleMark($marker);
            throw $e;
        }
        return $marker;
    }

    /**
     * Removes the attempt written before a sale request that certainly made no sale.
     */
    private function removeSaleMark(string $marker): void
    {
        try {
            \Drupal::database()->delete('payneteasy_payments')
                ->condition('id', $marker)
                ->condition('paynet_order_id', 0)
                ->execute();
            \Drupal::keyValue(self::UNKNOWN_STORE)->delete($marker);
        } catch (\Throwable $e) {
            // The attempt stays: the order waits for the end of its time, as for a lost answer
            $this->logger->error('Order attempt ' . $marker . ' could not be removed: ' . $e->getMessage());
        }
    }


    /**
     * {@inheritdoc}
     */
    public function createPayment(PaymentInterface $payment, $capture = TRUE)
    {
        try {
            $this->recordPayment($payment);
        }
        catch (PaymentGatewayException | NeedsRedirectException $e) {
            throw $e;
        }
        catch (\Throwable $e) {
            // Nothing technical is shown to the customer
            $this->setPayneteasyLogger();
            $this->logger->error('Payment step failed for order ' . $payment->getOrderId() . ': ' . $e->getMessage());
            throw new PaymentGatewayException('The payment could not be processed. Please try again or use another payment method.');
        }
    }

    /**
     * Records the result of the sale of the order at the payment step.
     */
    private function recordPayment(PaymentInterface $payment): void
    {
        $this->assertPaymentState($payment, ['new']);
        $payment_method = $payment->getPaymentMethod();
        $this->assertPaymentMethod($payment_method);

        $order = $payment->getOrder();
        $orderId = $order->id();

        try {
            $status = $this->getPaymentStatus($orderId);
        } catch (PaynetEasyException $e) {
            throw new PaymentGatewayException('The payment could not be processed. Please try again or use another payment method.');
        }
        $remoteStatus = trim($status['status'] ?? '');

        if ($remoteStatus == 'processing') {
            // "processing" is not a final PaynetEasy status: never let checkout
            // place the order on it. The customer may resubmit once the gateway
            // reports a final status.
            if (!empty($status['html'])) {
                // The bank asks for 3-D Secure: its page is shown by the module,
                // the customer comes back to this step when it is passed.
                throw new NeedsRedirectException(GatewayRequestLimit::customerUrl('commerce_payneteasypayment.three_d_secure', (string) $orderId, (string) ($this->configuration['control_key'] ?? '')));
            }
            \Drupal::messenger()->addWarning($this->t('Your payment is still being processed. Please wait a moment and submit your order again without re-entering your card details.'));
            throw new PaymentGatewayException('PaynetEasy payment for order ' . $orderId . ' is still processing.');
        } elseif ($remoteStatus == self::STATUS_UNKNOWN) {
            \Drupal::messenger()->addWarning($this->unknownResultMessage());
            throw new PaymentGatewayException('The result of the PaynetEasy payment for order ' . $orderId . ' is not known.');
        } elseif ($remoteStatus == 'approved') {
            // The card is charged when it is entered, so the order may have been
            // changed after the sale was sent: the money taken is recorded as it is,
            // and the customer pays the rest if the order costs more now.
            $paid = $this->approvedPrice($status, $order);
            if (!$paid) {
                $this->logger->error('Order ' . $orderId . ': the gateway answer does not match the order');
                \Drupal::logger('commerce_payneteasypayment')->warning('Order @order: an approved PaynetEasy payment does not match the order (amount or currency changed after the charge). The payment is not recorded: check it in the PaynetEasy account.', ['@order' => $orderId]);
                throw new PaymentGatewayException('The paid amount does not match the order. Please contact the store.');
            }
            // The server callback may record this transaction at the same time:
            // the check and the save run under the lock it uses.
            $lock = \Drupal::lock();
            $lockName = 'commerce_payneteasypayment:order:' . $orderId;
            if (!$lock->acquire($lockName, 30.0)) {
                $lock->wait($lockName, 30);
                // Still locked: another request is recording this sale. Stop here and
                // leave the payment and the order unchanged; the customer retries.
                if (!$lock->acquire($lockName, 30.0)) {
                    throw new PaymentGatewayException('The payment is being recorded. Please try again in a moment.');
                }
            }
            $remoteId = trim((string) ($status['paynet-order-id'] ?? ''));
            try {
                // The server callback may have recorded this sale and placed the order
                // while this request waited: checkout holds an older copy of the order
                // and would place it a second time, so the customer goes to the end
                $fresh = $this->entityTypeManager->getStorage('commerce_order')->loadUnchanged($orderId);
                if ($fresh && $fresh->getState()->getId() !== 'draft'
                    && self::isRecordedPayment((string) $orderId, $remoteId, (string) $this->parentEntity->id())) {
                    throw new NeedsRedirectException(Url::fromRoute('commerce_checkout.form', ['commerce_order' => $orderId, 'step' => 'complete'], ['absolute' => TRUE])->toString());
                }
                // The server callback may have recorded this sale already
                if (!self::isRecordedPayment((string) $orderId, $remoteId, (string) $this->parentEntity->id())) {
                    $payment->setAmount($paid);
                    $payment->setState('completed');
                    $payment->setRemoteId($remoteId);
                    $payment->save();
                }
                // The checkout places the order right after this request: the server
                // callback must not place it as well from the copy it reads now
                \Drupal::keyValueExpirable(self::PLACING_STORE)->setWithExpire((string) $orderId, microtime(TRUE), 60);
                $due = $this->amountDue($order);
            } finally {
                $lock->release($lockName);
            }
            if ($due->isPositive()) {
                $this->logger->error('Order ' . $orderId . ': the order total changed after the card was charged, ' . $due->getNumber() . ' ' . $due->getCurrencyCode() . ' is still due');
                \Drupal::messenger()->addWarning($this->t('The order total changed after your card was charged. The payment of @paid is recorded; please pay the remaining @due.', [
                    '@paid' => $paid->getNumber() . ' ' . $paid->getCurrencyCode(),
                    '@due' => $due->getNumber() . ' ' . $due->getCurrencyCode(),
                ]));
                throw new PaymentGatewayException('Order ' . $orderId . ' is paid in part.');
            }
            if ($due->isNegative()) {
                $this->logger->error('Order ' . $orderId . ': paid more than the order total, the difference is ' . $due->multiply('-1')->getNumber() . ' ' . $due->getCurrencyCode());
                self::noteExtraPayment((string) $orderId, (string) $this->parentEntity->id(), $remoteId);
            }
            return;
        } elseif (in_array($remoteStatus, ['declined', 'filtered'], true)) {
            throw new HardDeclineException('The payment was declined. Please use another payment method.');
        } else {
            throw new PaymentGatewayException('The payment could not be processed. Please try again or use another payment method.');
        }
    }


    /**
     * {@inheritdoc}
     */
    public function refundPayment(PaymentInterface $payment, ?Price $amount = NULL)
    {
        $this->setPayneteasyLogger();
        $this->logger->setOption('additionalCommonText', 'refundPayment-' . rand(1111, 9999));
        $this->assertPaymentState($payment, ['completed', 'partially_refunded']);

        // A double submit of the refund form must not send two refunds
        $lock = \Drupal::lock();
        $lockName = 'commerce_payneteasypayment:refund:' . $payment->id();
        if (!$lock->acquire($lockName, self::REFUND_LOCK_SECONDS)) {
            throw new PaymentGatewayException('A refund of this payment is being sent. Please wait and check the payment.');
        }
        try {
            // The payment is read again under the lock: another refund may have changed it
            $payment = $this->entityTypeManager->getStorage('commerce_payment')->loadUnchanged($payment->id());
            $this->assertPaymentState($payment, ['completed', 'partially_refunded']);
            $this->sendRefund($payment, $amount);
        }
        catch (PaymentGatewayException | \InvalidArgumentException $e) {
            throw $e;
        }
        catch (\Throwable $e) {
            $this->logger->error('Refund failed for order ' . $payment->getOrderId() . ': ' . $e->getMessage());
            throw new PaymentGatewayException('The refund could not be made. Check the payment in the PaynetEasy account before refunding again.');
        }
        finally {
            $lock->release($lockName);
        }
    }

    /**
     * Sends a refund under the refund lock of the payment.
     *
     * Only an approved reversal is a completed refund. A refund the gateway has
     * accepted but not confirmed yet is kept as pending on the payment: it is
     * not recorded, and no new refund is sent until its result is known.
     */
    private function sendRefund(PaymentInterface $payment, ?Price $amount): void
    {
        $orderId = (string) $payment->getOrderId();
        $remoteId = (string) $payment->getRemoteId();

        $pending = $this->pendingRefund($payment);
        if ($pending) {
            // With earlier refunds of the payment only the refunded total of the
            // gateway tells this refund from them
            $result = $this->refundResult($orderId, $remoteId, 1, NULL, $this->refundedCents($payment, $pending), $payment->getRefundedAmount()->isPositive());
            if ($result === 'approved') {
                $this->recordRefund($payment, $pending);
                \Drupal::messenger()->addWarning($this->t('The earlier refund of @amount is confirmed by PaynetEasy and recorded now. Check the payment before refunding again.', [
                    '@amount' => $pending->getNumber() . ' ' . $pending->getCurrencyCode(),
                ]));
                return;
            }
            // The gateway answers and does not show the earlier refund long after
            // it was sent (or it was left by an earlier version of the module,
            // without the time): it was not made, a new one may be sent.
            $since = $this->pendingRefundTime($payment);
            $notMade = $result === 'absent' && time() - $since > self::UNKNOWN_SECONDS;
            if ($result !== 'declined' && !$notMade) {
                throw new PaymentGatewayException('The earlier refund of ' . $pending->getNumber() . ' ' . $pending->getCurrencyCode() . ' is not confirmed by PaynetEasy yet. Check the PaynetEasy account or try again later.');
            }
            $this->logger->error('Order ' . $orderId . ': the earlier refund of ' . $pending->getNumber() . ' ' . $pending->getCurrencyCode()
                . ($notMade ? ' is not shown by the gateway' : ' was declined') . ', a new refund may be sent');
            $payment->setRemoteState('approved');
            $payment->save();
        }

        // If not specified, refund the entire amount.
        $amount = $amount ?: $payment->getBalance();
        $this->assertRefundAmount($payment, $amount);
        $value = number_format((float) $amount->getNumber(), 2, '.', '');
        $currency = $amount->getCurrencyCode();

        $data = [
            'login' => $this->configuration['login'],
            'client_orderid' => $orderId,
            'orderid' => $remoteId,
            'amount' => $value,
            'currency' => $currency,
            'comment' => 'Refund',
        ];
        $data['control'] = $this->signString(
            $data['login'] . $orderId . $remoteId . (int) round($value * 100) . $currency,
            $this->configuration['control_key']
        );

        $action_url = $this->gatewayUrl();

        $paynetApi = new PaynetApi();

        // What the gateway has refunded for this sale once the new refund is made
        $expected = $this->refundedCents($payment, $amount);

        try {
            $response = $paynetApi->return($data, $action_url, $this->configuration['endpoint_id']);
        } catch (PaynetEasyException $e) {
            $this->logger->error('Refund request failed for order ' . $orderId . ': ' . $e->getMessage());
            if (!$e->isRequestLeft()) {
                throw new PaymentGatewayException('The refund could not be sent to PaynetEasy. Please try again later.');
            }
            // The request was sent and got no answer: the gateway may have made the
            // refund. Its status is asked again: done, or not known.
            if ($this->refundResult($orderId, $remoteId, 5, NULL, $expected, $payment->getRefundedAmount()->isPositive()) === 'approved') {
                $this->recordRefund($payment, $amount);
                return;
            }
            $payment->setRemoteState(self::REFUND_PENDING . $value . ' ' . $currency . '@' . time());
            $payment->save();
            throw new PaymentGatewayException('The result of the refund is not known: PaynetEasy did not answer. Check the PaynetEasy account; use Refund on this payment again later to check it.');
        }

        if (PaynetApi::isErrorAnswer($response) || trim($response['status'] ?? '') === 'error') {
            $this->logger->error('Refund refused for order ' . $orderId . ': ' . trim($response['error-message'] ?? ''));
            throw new PaymentGatewayException('PaynetEasy refused the refund: ' . trim($response['error-message'] ?? 'unknown error'));
        }

        // The refund is processed asynchronously: wait briefly for the final answer
        // about this refund (by the serial number of its request).
        $serial = trim((string) ($response['serial-number'] ?? ''));
        $result = $this->refundResult($orderId, $remoteId, 5, $serial !== '' ? $serial : NULL, $expected, $payment->getRefundedAmount()->isPositive());
        if ($result === 'declined') {
            $this->logger->error('Refund declined for order ' . $orderId);
            throw new PaymentGatewayException('PaynetEasy declined the refund.');
        }
        if ($result !== 'approved') {
            // The gateway accepted the request: the refund is kept as pending, not
            // recorded. A second refund is not sent while its result is not known.
            $this->logger->error('Refund for order ' . $orderId . ' is not confirmed yet');
            $payment->setRemoteState(self::REFUND_PENDING . $value . ' ' . $currency . '@' . time());
            $payment->save();
            // An exception: the refund form of Commerce must not report a done refund
            throw new PaymentGatewayException('PaynetEasy accepted the refund but has not confirmed it yet. It is recorded when confirmed: use Refund on this payment again later to check it; no second refund is sent before that.');
        }

        $this->recordRefund($payment, $amount);
    }

    /**
     * The refunded total of the payment with one more refund, in minor units of 1/100.
     */
    private function refundedCents(PaymentInterface $payment, Price $more): int
    {
        return (int) round(((float) $payment->getRefundedAmount()->getNumber() + (float) $more->getNumber()) * 100);
    }

    /**
     * Records a confirmed refund on the payment and clears a pending one.
     */
    private function recordRefund(PaymentInterface $payment, Price $amount): void
    {
        $new_refunded_amount = $payment->getRefundedAmount()->add($amount);
        if ($new_refunded_amount->lessThan($payment->getAmount())) {
            $payment->setState('partially_refunded');
        } else {
            $payment->setState('refunded');
        }
        $payment->setRefundedAmount($new_refunded_amount);
        $payment->setRemoteState('approved');
        $payment->save();
    }

    /**
     * The refund of the payment the gateway has accepted but not confirmed yet.
     */
    private function pendingRefund(PaymentInterface $payment): ?Price
    {
        $state = (string) $payment->getRemoteState();
        if (strpos($state, self::REFUND_PENDING) !== 0
            || !preg_match('/^(\d+(?:\.\d{1,3})?) ([A-Z]{3})(?:@\d{1,12})?$/', substr($state, strlen(self::REFUND_PENDING)), $m)) {
            return NULL;
        }
        return new Price($m[1], $m[2]);
    }

    /**
     * When the pending refund of the payment was sent, or 0 if it is not known.
     */
    private function pendingRefundTime(PaymentInterface $payment): int
    {
        return preg_match('/@(\d{1,12})$/', (string) $payment->getRemoteState(), $m) ? (int) $m[1] : 0;
    }

    /**
     * Result of a refund of a sale: "approved" (an approved reversal), "declined",
     * "processing", "absent" (the gateway answers and does not show the refund),
     * or an empty string when the gateway could not be asked.
     *
     * With $serial the answer about that refund request is asked. Without it, or
     * when the gateway does not answer by the serial number, an approved reversal
     * counts when the refunded total of the gateway has reached $expectedCents;
     * an answer without the total counts too unless $needTotal is set.
     */
    private function refundResult(string $orderId, string $remoteId, int $tries, ?string $serial, int $expectedCents, bool $needTotal = FALSE): string
    {
        $result = '';
        for ($i = 0; $i < $tries; $i++) {
            if ($i > 0) {
                sleep(1);
            }
            try {
                $status = $this->getPaymentStatus($orderId, $remoteId, $serial);
            } catch (PaynetEasyException $e) {
                return '';
            }
            if (PaynetApi::isErrorAnswer($status)
                || trim((string) ($status['merchant-order-id'] ?? '')) !== $orderId
                || ($serial === NULL && trim((string) ($status['paynet-order-id'] ?? '')) !== $remoteId)) {
                return '';
            }
            $final = trim((string) ($status['status'] ?? ''));
            $type = strtolower(trim((string) ($status['transaction-type'] ?? '')));
            if ($final === 'processing') {
                $result = 'processing';
                continue;
            }
            if ($serial !== NULL && trim((string) ($status['by-request-sn'] ?? '')) === $serial && $type === 'reversal') {
                // The answer about this very refund
                if ($final === 'approved') {
                    return 'approved';
                }
                return in_array($final, ['declined', 'error', 'filtered'], TRUE) ? 'declined' : '';
            }
            if (trim((string) ($status['paynet-order-id'] ?? '')) !== $remoteId) {
                return '';
            }
            // The status of the sale itself (approved sale) does not confirm a refund
            if ($final === 'approved' && $type === 'reversal') {
                $total = trim((string) ($status['total-reversal-amount'] ?? ''));
                $hasTotal = (bool) preg_match('/^\d+(\.\d+)?$/', $total);
                if ($hasTotal ? (int) round((float) $total * 100) >= $expectedCents : !$needTotal) {
                    return 'approved';
                }
                if (!$hasTotal) {
                    // Without the refunded total this refund cannot be told from an earlier one
                    return '';
                }
                // An earlier refund is shown, not this one
                $result = 'absent';
                continue;
            }
            // A decline without the serial number may be the answer about an earlier
            // refund: it is not taken for the result of this one
            $result = 'absent';
        }
        return $result;
    }

    /**
     * {@inheritdoc}
     */
    public function createPaymentMethod(PaymentMethodInterface $payment_method, array $payment_details)
    {
        $this->setPayneteasyLogger();
        $this->logger->setOption('additionalCommonText', 'createPaymentMethod -' . rand(1111, 9999));
        try {
            $this->sendSale($payment_method, $payment_details);
        }
        catch (PaymentGatewayException $e) {
            throw $e;
        }
        catch (\Throwable $e) {
            // Nothing technical is shown to the customer
            $this->logger->error('Card step failed: ' . $e->getMessage());
            throw new PaymentGatewayException('The payment could not be started. Please try again later or choose another payment method.');
        }
    }

    /**
     * Sends the sale of the order in checkout with the card entered.
     */
    private function sendSale(PaymentMethodInterface $payment_method, array $payment_details): void
    {
        $required_keys = [
            'type', 'number', 'expiration',
        ];
        foreach ($required_keys as $required_key) {
            if (empty($payment_details[$required_key])) {
                throw new \InvalidArgumentException(sprintf('$payment_details must contain the %s key.', $required_key));
            }
        }

        // A card is charged only for an order in checkout: a card added from the
        // customer account has no order to pay.
        $order = \Drupal::routeMatch()->getParameter('commerce_order');
        if (!$order instanceof OrderInterface) {
            throw new PaymentGatewayException('A card can be added only during checkout.');
        }

        // The card is not stored at the gateway: it cannot be offered again as a saved card
        $payment_method->setReusable(FALSE);

        // Billing information is optional: the address may be missing
        $address = [];
        $billing_profile = $payment_method->getBillingProfile();
        if ($billing_profile && !$billing_profile->get('address')->isEmpty()) {
            $address = $billing_profile->get('address')->first()->getValue();
        }
        foreach (['address_line1', 'locality', 'postal_code', 'country_code', 'given_name', 'family_name'] as $key) {
            $address[$key] = (string) ($address[$key] ?? '');
        }

        // Two card submits at the same time must not send two sales: the check of
        // the previous attempt and the new sale run under the order lock, which
        // the payment step and the server callback use too.
        $lock = \Drupal::lock();
        $lockName = 'commerce_payneteasypayment:order:' . $order->id();
        if (!$lock->acquire($lockName, self::SALE_LOCK_SECONDS)) {
            \Drupal::messenger()->addWarning($this->t('Your payment is still being processed. Please wait a moment and submit your order again without re-entering your card details.'));
            throw new PaymentGatewayException('PaynetEasy payment for order ' . $order->id() . ' is being sent by another request.');
        }

        try {
            // A card submitted again must not send a second sale while the previous
            // one is in progress or approved and not recorded yet.
            $previous = $this->getUnfinishedAttemptStatus($order);
            if ($previous === 'approved') {
                return;
            }
            if ($previous === 'processing') {
                \Drupal::messenger()->addWarning($this->t('Your payment is still being processed. Please wait a moment and submit your order again without re-entering your card details.'));
                throw new PaymentGatewayException('PaynetEasy payment for order ' . $order->id() . ' is still processing.');
            }
            if ($previous === self::STATUS_UNKNOWN) {
                \Drupal::messenger()->addWarning($this->unknownResultMessage());
                throw new PaymentGatewayException('The result of the PaynetEasy payment for order ' . $order->id() . ' is not known.');
            }
            if ($previous === '' && $order->getTotalPrice() && $this->recordedRemoteIds((string) $order->id())
                && !$this->amountDue($order)->isPositive()) {
                // The recorded payments cover the order (a gateway notification has
                // recorded the sale): the payment step finishes the checkout
                return;
            }
            if ($previous === self::STATUS_UNCHECKED) {
                \Drupal::messenger()->addWarning($this->t('The payment status could not be checked now. Please try again in a minute.'));
                throw new PaymentGatewayException('The earlier PaynetEasy payments of order ' . $order->id() . ' could not be checked.');
            }

            // The checks above may have taken long: the lock must outlive the sale request
            if (!$lock->acquire($lockName, self::SALE_LOCK_SECONDS)) {
                // The lock was lost and taken by another request: no sale from here
                throw new PaymentGatewayException('The order lock of order ' . $order->id() . ' was lost before the sale.');
            }

            try {
                $response = $this->getPaynetPayment($order, $address, $payment_details);
            } catch (PaynetEasyException $e) {
                if (!$e->isRequestLeft()) {
                    // The request did not leave or the gateway refused it: no sale was made
                    $this->logger->error('Sale request failed for order ' . $order->id() . ', no sale was made: ' . $e->getMessage());
                    throw new PaymentGatewayException('The payment could not be started. Please try again later or choose another payment method.');
                }
                // The request was sent and got no answer: the sale may have been made.
                // The attempt written before the request stays without a gateway id, so
                // for a while no new sale is sent for the order; a signed gateway
                // notification or the lookup by the order number can bring the id.
                $this->logger->error('Sale request failed for order ' . $order->id() . ', the result is not known: ' . $e->getMessage());
                \Drupal::logger('commerce_payneteasypayment')->warning('Order @order: the PaynetEasy sale request got no answer, the result of the card payment is not known. Check the payment in the PaynetEasy account.', ['@order' => $order->id()]);
                \Drupal::messenger()->addWarning($this->unknownResultMessage());
                throw new PaymentGatewayException('The result of the PaynetEasy payment for order ' . $order->id() . ' is not known.');
            }
        } finally {
            $lock->release($lockName);
        }

        // The gateway did not accept the sale: stop here, not at the payment step
        if (empty($response['paynet-order-id'])) {
            $this->logger->error('Sale refused for order ' . $order->id() . ': '
                . trim((string) ($response['error-message'] ?? $response['type'] ?? 'no response')));
            throw new PaymentGatewayException('The payment could not be processed. Please try again or use another payment method.');
        }
    }

    /**
     * Status of the sales of the order that blocks a new sale: "approved" (not
     * recorded as a payment yet), "processing", "unknown" (no answer to a sale
     * sent a short time ago) or "unchecked" (the gateway could not be asked); an
     * empty string otherwise.
     */
    private function getUnfinishedAttemptStatus(OrderInterface $order): string
    {
        try {
            $status = $this->getOrderStatus((string) $order->id());
        } catch (\Throwable $e) {
            // The previous attempts could not be checked: no new sale now
            $this->logger->error('Status request failed for order ' . $order->id() . ': ' . $e->getMessage());
            return self::STATUS_UNCHECKED;
        }
        $state = trim((string) ($status['status'] ?? ''));
        if (in_array($state, ['processing', self::STATUS_UNKNOWN], TRUE)) {
            return $state;
        }
        if ($state === 'approved' && !self::isRecordedPayment((string) $order->id(), trim((string) ($status['paynet-order-id'] ?? '')), (string) $this->parentEntity->id())) {
            return $state;
        }
        return '';
    }

    /**
     * Status of the order from all its sale attempts, newest first: an approved
     * sale not recorded as a payment yet wins, then a sale in progress, then an
     * attempt without an answer to the sale ("unknown"), then the latest answer.
     *
     * @throws \Drupal\commerce_payneteasypayment\Classes\Exception\PaynetEasyException
     *   when an attempt could not be checked and no unrecorded approved sale was found
     */
    private function getOrderStatus(string $orderId): array
    {
        $attempts = \Drupal::database()->select('payneteasy_payments', 'pp')
            ->fields('pp', ['id', 'paynet_order_id'])
            ->condition('pp.merchant_order_id', $orderId)
            ->orderBy('pp.id', 'DESC')
            ->range(0, 20)
            ->execute()->fetchAllKeyed();
        // Attempts the gateway has already declined do not change any more: their stored
        // status is used and the gateway is not asked again
        $final = [];
        if ($attempts && \Drupal::database()->schema()->fieldExists('payneteasy_payments', 'final_status')) {
            $final = \Drupal::database()->select('payneteasy_payments', 'pp')
                ->fields('pp', ['id', 'final_status'])
                ->condition('pp.id', array_keys($attempts), 'IN')
                ->condition('pp.final_status', PaynetPaymentOffsite::FINAL_DECLINED, 'IN')
                ->execute()->fetchAllKeyed();
        }
        // Recorded as a payment of this gateway (an attempt without a stored gateway: of any)
        $recorded = function (string $id) use ($orderId): bool {
            return self::isRecordedPayment($orderId, $id, (string) $this->parentEntity->id());
        };
        // Attempts known to be made by this gateway: only an error answer about one of
        // them blocks a new sale (an older row without the gateway may be a foreign one)
        $mine = [];
        if (PaynetPaymentOffsite::hasGatewayColumn() && $attempts) {
            $mine = array_map('strval', \Drupal::database()->select('payneteasy_payments', 'pp')
                ->fields('pp', ['id'])
                ->condition('pp.id', array_keys($attempts), 'IN')
                ->condition('pp.gateway_id', PaynetPaymentOffsite::gatewayKey((string) $this->parentEntity->id()))
                ->execute()->fetchCol());
        }
        // Attempts of the other gateways of the module are asked with their own settings
        $foreign = [];
        if (PaynetPaymentOffsite::hasGatewayColumn()) {
            $foreign = \Drupal::database()->select('payneteasy_payments', 'pp')
                ->fields('pp', ['id', 'gateway_id'])
                ->condition('pp.merchant_order_id', $orderId)
                ->isNotNull('pp.gateway_id')
                ->condition('pp.gateway_id', ['', PaynetPaymentOffsite::gatewayKey((string) $this->parentEntity->id())], 'NOT IN')
                ->execute()->fetchAllKeyed();
        }

        $processing = $latest = $failed = NULL;
        $unknown = FALSE;
        foreach ($attempts as $attemptId => $id) {
            $id = (string) $id;
            if (isset($foreign[$attemptId])) {
                // A payment form of the module: while it may be paid (approved and not recorded,
                // in progress, not readable) no card sale is sent
                if ($id !== '0' && $this->formAttemptBlocks($orderId, $id, (string) $foreign[$attemptId])) {
                    $unknown = TRUE;
                }
                continue;
            }
            if ($id !== '0' && isset($final[$attemptId])) {
                $latest = $latest ?? [
                    'type' => 'status-response',
                    'status' => (string) $final[$attemptId],
                    'paynet-order-id' => $id,
                    'merchant-order-id' => $orderId,
                ];
                continue;
            }
            if ($id === '0') {
                // A sale without an answer: the gateway is asked for it by the order number; a
                // sale found there takes the mark and is checked below like any other attempt
                $found = $this->lookupLostSale($orderId, (string) $attemptId);
                if ($found === NULL) {
                    // Another request may have attached a sale to this attempt meanwhile
                    $current = (string) \Drupal::database()->select('payneteasy_payments', 'pp')
                        ->fields('pp', ['paynet_order_id'])
                        ->condition('pp.id', $attemptId)
                        ->execute()->fetchField();
                    if ($current === '' || $current === '0') {
                        $unknown = $this->isUnknownSaleOpen($orderId, (string) $attemptId) || $unknown;
                        continue;
                    }
                    $found = $current;
                }
                $id = $found;
                $mine[] = (string) $attemptId;
            }
            try {
                $status = $this->getPaymentStatus($orderId, $id);
            } catch (PaynetEasyException $e) {
                if (!$recorded($id)) {
                    $failed = $failed ?? $e;
                }
                continue;
            }
            // An error answer says nothing about the sale: it may be paid, so the
            // attempt counts as not checked, like a failed request
            if (PaynetApi::isErrorAnswer($status)) {
                if ($recorded($id) || !in_array((string) $attemptId, $mine, TRUE)) {
                    // Already recorded as a payment, or not known to be a sale of this gateway
                    continue;
                }
                $failed = $failed ?? new PaynetEasyException('The gateway answered the status request of the sale ' . $id . ' with an error');
                continue;
            }
            // The gateway answers for any id: only an answer about this sale of this order counts
            if (trim((string) ($status['merchant-order-id'] ?? '')) !== $orderId
                || trim((string) ($status['paynet-order-id'] ?? '')) !== $id) {
                continue;
            }
            $state = trim((string) ($status['status'] ?? ''));
            $type = strtolower(trim((string) ($status['transaction-type'] ?? '')));
            if (!in_array($type, ['', 'sale'], TRUE) && !$recorded($id)
                && !($state === 'approved' && in_array($type, self::NOT_A_PAYMENT, TRUE) && self::relevantAttempts($orderId, (string) $this->parentEntity->id()) === 1)) {
                // Any operation but a sale (a refund, chargeback, cancel) of a sale not recorded
                // here, next to other attempts or not an approved refund: never a payment, left
                // to the store, the order is not changed and not paid again
                self::notePayment($orderId, (string) $this->parentEntity->id(), $id, $type, $state);
                $unknown = TRUE;
                continue;
            }
            if ($state === 'approved' && !in_array($type, ['', 'sale'], TRUE)) {
                // Only a sale is a payment: an approved refund or chargeback (the money has
                // gone back, e.g. a refund made in the gateway account) never is
                $this->logger->error('Order ' . $orderId . ': sale ' . $id . ' has a later ' . $type . ' at the gateway, it is not taken as a payment');
                $status['status'] = $state = 'reversed';
            }
            if ($state === 'approved' && !$recorded($id)) {
                return $status;
            }
            // A decline of the sale itself is final: not asked about again (a sale recorded as a
            // payment is left as it is)
            if (!$recorded($id)) {
                $this->keepCardDecline($orderId, $id, $status);
            }
            if ($state === 'processing' && $processing === NULL) {
                $processing = $status;
            }
            $latest = $latest ?? $status;
        }

        if ($processing) {
            return $processing;
        }
        if ($failed) {
            throw $failed;
        }
        if ($unknown) {
            return ['status' => self::STATUS_UNKNOWN];
        }
        return $latest ?? [];
    }

    /**
     * TRUE while a sale without an answer keeps a new sale from being sent.
     *
     * The wait ends UNKNOWN_SECONDS after the sale was sent: the order can be
     * paid again then, and the store is told once to check the gateway account.
     * An attempt without a stored time was made by an earlier version of the
     * module and is over. The attempt itself is kept: a late gateway
     * notification can still bring its id.
     */
    private function isUnknownSaleOpen(string $orderId, string $attemptId): bool
    {
        $store = \Drupal::keyValue(self::UNKNOWN_STORE);
        $info = $store->get($attemptId);
        $created = is_array($info) ? (int) ($info['created'] ?? 0) : 0;
        if ($created > 0 && time() - $created < self::UNKNOWN_SECONDS) {
            return TRUE;
        }
        if (!is_array($info) || empty($info['noted'])) {
            $store->set($attemptId, ['created' => $created, 'noted' => TRUE] + (is_array($info) ? $info : []));
            \Drupal::logger('commerce_payneteasypayment')->warning('Order @order: the result of an earlier PaynetEasy card payment attempt was not received. The order can be paid again: check the PaynetEasy account for a payment of this order.', ['@order' => $orderId]);
        }
        return FALSE;
    }

    /**
     * For the payment form gateway of the module, under the order lock it holds: whether a
     * card attempt of this gateway without an answer still stops a new payment of the order. The sale of the attempt is
     * looked up by the order number first (see lookupLostSale()).
     *
     * Returns "approved" or "processing" for a sale of the attempt found at the gateway,
     * "open" while the attempt waits for its result, "failed" when the gateway could not be
     * asked, and an empty string when the attempt no longer stops a payment.
     */
    public function lostSaleGate(OrderInterface $order, string $attemptId): string
    {
        $this->setPayneteasyLogger();
        $orderId = (string) $order->id();
        // The caller holds the order lock, like the card step
        try {
            $found = $this->lookupLostSale($orderId, $attemptId);
            if ($found === NULL) {
                // Another request may have attached a sale to this attempt meanwhile
                $current = (string) \Drupal::database()->select('payneteasy_payments', 'pp')
                    ->fields('pp', ['paynet_order_id'])
                    ->condition('pp.id', $attemptId)
                    ->execute()->fetchField();
                if ($current === '' || $current === '0') {
                    // After its wait the attempt no longer stops a payment, as at the card step,
                    // also when the lookup keeps failing (the store is told once)
                    if (!$this->isUnknownSaleOpen($orderId, $attemptId)) {
                        return '';
                    }
                    // The lookup could not be finished when the gateway gave no answer
                    return array_key_exists($orderId, $this->lostSaleAnswers) && $this->lostSaleAnswers[$orderId] === [] ? 'failed' : 'open';
                }
                $found = $current;
            }
            return $this->cardAttemptGate($order, $found);
        } catch (\Throwable $e) {
            $this->logger->error('Order ' . $orderId . ': the card attempt without an answer could not be checked: ' . $e->getMessage());
            return 'failed';
        }
    }

    /**
     * For the payment form gateway of the module: whether the card sale $paynetOrderId of
     * this gateway stops a new payment of the order. "approved" (paid and not recorded, or
     * a refund or chargeback of it that is left to the store), "processing", "failed" (its
     * status could not be read or is not final), or an empty string (recorded, or a declined
     * sale, which is kept as final: the gateway is not asked about it again).
     */
    public function cardAttemptGate(OrderInterface $order, string $paynetOrderId): string
    {
        $this->setPayneteasyLogger();
        $orderId = (string) $order->id();
        // Recorded as a payment of this gateway (gateway and id together)
        if (self::isRecordedPayment((string) $orderId, (string) $paynetOrderId, (string) $this->parentEntity->id())) {
            return '';
        }
        try {
            $status = $this->saleStatus($orderId, $paynetOrderId);
        } catch (\Throwable $e) {
            $this->logger->error('Order ' . $orderId . ': the card sale ' . $paynetOrderId . ' could not be checked: ' . $e->getMessage());
            return 'failed';
        }
        $state = trim((string) ($status['status'] ?? ''));
        $type = strtolower(trim((string) ($status['transaction-type'] ?? '')));
        if (!in_array($type, ['', 'sale'], TRUE)) {
            // A refund or chargeback of a sale not recorded here: left to the store, and no
            // new payment while it is not settled
            self::notePayment($orderId, (string) $this->parentEntity->id(), $paynetOrderId, $type, $state);
            return 'approved';
        }
        if ($state === 'approved') {
            // Paid and not recorded: the store is told, no new payment
            self::notePayment($orderId, (string) $this->parentEntity->id(), $paynetOrderId, $type, $state, 'a card payment not recorded on the order');
        }
        if (in_array($state, ['approved', 'processing'], TRUE)) {
            return $state;
        }
        if (!in_array($state, ['declined', 'filtered', 'error'], TRUE)) {
            return 'failed';
        }
        $this->keepCardDecline($orderId, $paynetOrderId, $status);
        return '';
    }

    /**
     * Keeps a declined card sale of this gateway as final: the gateway is not asked
     * about it again. Only a decline of the sale itself, in a status answer (a declined
     * refund leaves the sale paid).
     */
    private function keepCardDecline(string $orderId, string $paynetOrderId, array $status): void
    {
        $state = trim((string) ($status['status'] ?? ''));
        if (trim((string) ($status['type'] ?? '')) !== 'status-response'
            || !in_array(strtolower(trim((string) ($status['transaction-type'] ?? ''))), ['', 'sale'], TRUE)
            || !in_array($state, PaynetPaymentOffsite::FINAL_DECLINED, TRUE)
            || !\Drupal::database()->schema()->fieldExists('payneteasy_payments', 'final_status')) {
            return;
        }
        // Only the attempt of this gateway
        $query = \Drupal::database()->update('payneteasy_payments')
            ->fields(['final_status' => $state])
            ->condition('merchant_order_id', (int) $orderId)
            ->condition('paynet_order_id', $paynetOrderId);
        if (PaynetPaymentOffsite::hasGatewayColumn()) {
            $query->condition($query->orConditionGroup()
                ->isNull('gateway_id')
                ->condition('gateway_id', ['', PaynetPaymentOffsite::gatewayKey((string) $this->parentEntity->id())], 'IN'));
        }
        $query->execute();
    }

    /**
     * TRUE when the endpoint of this gateway confirms $paynetOrderId as a sale of
     * the order (it answers about that sale of that order).
     */
    public function confirmsSale(OrderInterface $order, string $paynetOrderId): bool
    {
        $this->setPayneteasyLogger();
        try {
            $this->saleStatus((string) $order->id(), $paynetOrderId);
            return TRUE;
        } catch (\Throwable $e) {
            return FALSE;
        }
    }

    /**
     * The status answer of the gateway about the sale $paynetOrderId of the order.
     *
     * @throws \Drupal\commerce_payneteasypayment\Classes\Exception\PaynetEasyException
     *   when the gateway could not be asked or did not answer about this sale
     */
    private function saleStatus(string $orderId, string $paynetOrderId): array
    {
        $status = $this->getPaymentStatus($orderId, $paynetOrderId);
        if (PaynetApi::isErrorAnswer($status)
            || trim((string) ($status['merchant-order-id'] ?? '')) !== $orderId
            || trim((string) ($status['paynet-order-id'] ?? '')) !== $paynetOrderId) {
            throw new PaynetEasyException('The gateway did not answer about the sale ' . $paynetOrderId);
        }
        return $status;
    }

    /**
     * A card sale of the order without an answer (an attempt without a gateway id): the gateway
     * is asked for the sale by the order number (a status request without the gateway id).
     * Returns the gateway id of a sale of this order that the order does not know yet, of the
     * order total and currency, a sale operation created around the time of the attempt: the
     * attempt takes it and the store gets a log note. Any other answer returns NULL: the attempt
     * stays as before (it stops a new sale for UNKNOWN_SECONDS). An attempt of an earlier version
     * without a stored time never takes a sale.
     */
    private function lookupLostSale(string $orderId, string $attemptId): ?string
    {
        $store = \Drupal::keyValue(self::UNKNOWN_STORE);
        $info = $store->get($attemptId);
        $since = is_array($info) ? (int) ($info['created'] ?? 0) : 0;
        // Without its time no answer can be the sale of the attempt; an attempt already looked up
        // after its wait is not asked again, a younger one may still wait for its answer
        // The answer is of the gateway of this payment method: another method of the module asks its own
        $looked = 'looked:' . PaynetPaymentOffsite::gatewayKey((string) $this->parentEntity->id());
        if ($since <= 0 || !empty($info[$looked])) {
            return NULL;
        }
        if (time() - $since < self::LOOKUP_DELAY_SECONDS) {
            return NULL;
        }

        $found = $this->findLostSale($orderId, $attemptId, $since);

        // After the time window of the attempt the answer about it does not change any more: one
        // conclusive answer then is enough, later checks of the order do not ask the gateway for
        // this attempt again
        $answer = $this->lostSaleAnswers[$orderId] ?? [];
        $code = isset($answer['error-message']) && is_scalar($answer['error-message']) ? trim((string) $answer['error-message']) : '';
        // Only an answer that settles the order number: no sale, several sales, or a complete answer
        // about a sale of this order
        $complete = TRUE;
        foreach (['merchant-order-id', 'paynet-order-id', 'transaction-type', 'transaction-date', 'amount', 'currency'] as $name) {
            $complete = $complete && isset($answer[$name]) && is_scalar($answer[$name]) && trim((string) $answer[$name]) !== '';
        }
        $conclusive = in_array($code, ['ORDER_NOT_FOUND', 'AMBIGUOUS_CLIENT_ORDER_ID'], TRUE)
            || ($complete && trim((string) $answer['merchant-order-id']) === $orderId
                && preg_match('/^[1-9][0-9]{0,18}$/', trim((string) $answer['paynet-order-id'])));
        if ($found === NULL && $conclusive && time() > $since + 3600 + 600) {
            $current = $store->get($attemptId);
            if (is_array($current)) {
                $store->set($attemptId, [$looked => TRUE] + $current);
            }
        }

        return $found;
    }

    /**
     * @see lookupLostSale()
     */
    private function findLostSale(string $orderId, string $attemptId, int $since): ?string
    {
        // One request per order and check: the answer does not depend on the attempt
        if (!array_key_exists($orderId, $this->lostSaleAnswers)) {
            $data = ['login' => $this->login, 'client_orderid' => $orderId];
            $data['control'] = $this->signString($this->configuration['login'] . $orderId, $this->configuration['control_key']);
            try {
                $this->lostSaleAnswers[$orderId] = (array) (new PaynetApi())->status($data, $this->gatewayUrl(), $this->configuration['endpoint_id']);
            } catch (\Throwable $e) {
                $this->logger->error('Order ' . $orderId . ': the sale was not looked up by the order number (' . get_class($e) . ')');
                $this->lostSaleAnswers[$orderId] = [];
            }
        }
        $answer = $this->lostSaleAnswers[$orderId];

        $field = function (string $name) use ($answer): string {
            return isset($answer[$name]) && is_scalar($answer[$name]) ? trim((string) $answer[$name]) : '';
        };
        $paynetOrderId = $field('paynet-order-id');
        if ($field('merchant-order-id') !== $orderId || !preg_match('/^[1-9][0-9]{0,18}$/', $paynetOrderId)) {
            if ($field('merchant-order-id') === $orderId && !($field('status') === 'error' && $field('error-message') === 'ORDER_NOT_FOUND')) {
                // Only the code of the answer goes to the log
                $this->logger->error('Order ' . $orderId . ': the sale was not found by the order number: '
                    . (preg_match('/^[a-z-]{1,20}$/', $field('status')) ? $field('status') : '?') . ' '
                    . (preg_match('/^[A-Z_]{1,64}$/', $field('error-message')) ? $field('error-message') : ''));
            }
            return NULL;
        }

        $db = \Drupal::database();
        $known = $db->select('payneteasy_payments', 'pp')
            ->fields('pp', ['id'])
            ->condition('pp.merchant_order_id', $orderId)
            ->condition('pp.paynet_order_id', $paynetOrderId)
            ->range(0, 1)
            ->execute()->fetchField();
        if ($known) {
            return NULL;
        }

        // The same order number may belong to another shop on the endpoint, to an old database or
        // to the other gateway of the module: only the sale of the amount the sale sent (what was
        // due) and its currency, created around the time of the attempt, is taken (the gateway
        // gives the time with its zone)
        $order = $this->entityTypeManager->getStorage('commerce_order')->load($orderId);
        $total = $order ? ($order->getBalance() ?: $order->getTotalPrice()) : NULL;
        $created = strtotime($field('transaction-date'));
        if (!$total || strtolower($field('transaction-type')) !== 'sale'
            || !is_numeric($field('amount')) || (int) round((float) $field('amount') * 100) !== (int) round((float) $total->getNumber() * 100)
            || strtoupper($field('currency')) !== strtoupper($total->getCurrencyCode())
            || !$created || $created < $since - 600 || $created > $since + 3600) {
            $this->logger->error('Order ' . $orderId . ': the payment ' . $paynetOrderId . ' found by the order number is not the sale of this order (operation, amount, currency or time), not attached');
            // The store is told once per found payment; the attempt keeps its usual wait
            self::notePayment($orderId, (string) $this->parentEntity->id(), $paynetOrderId, strtolower($field('transaction-type')), $field('status'),
                'found by the order number for a card payment request without an answer; its operation, amount, currency or time do not match that request, so it is not attached');
            return NULL;
        }

        $updated = $db->update('payneteasy_payments')
            ->fields(['paynet_order_id' => $paynetOrderId]
                + (PaynetPaymentOffsite::hasGatewayColumn() ? ['gateway_id' => PaynetPaymentOffsite::gatewayKey((string) $this->parentEntity->id())] : []))
            ->condition('id', $attemptId)
            ->condition('paynet_order_id', 0)
            ->execute();
        if (!$updated) {
            return NULL;
        }
        \Drupal::keyValue(self::UNKNOWN_STORE)->delete($attemptId);
        \Drupal::logger('commerce_payneteasypayment')->warning('Order @order: the PaynetEasy card payment @id, whose request got no answer, was found in the gateway and attached to the order.', ['@order' => $orderId, '@id' => $paynetOrderId]);

        return $paynetOrderId;
    }

    /**
     * TRUE if $paynetOrderId is a card attempt of this gateway for the order (an
     * attempt stored before the gateway of attempts was kept counts too).
     */
    private function isOwnAttempt(string $orderId, string $paynetOrderId): bool
    {
        if (!preg_match('/^[1-9][0-9]{0,18}$/', $paynetOrderId)) {
            return FALSE;
        }
        $query = \Drupal::database()->select('payneteasy_payments', 'pp');
        $query->addField('pp', 'id');
        $query->condition('pp.merchant_order_id', (int) $orderId);
        $query->condition('pp.paynet_order_id', $paynetOrderId);
        if (PaynetPaymentOffsite::hasGatewayColumn()) {
            $query->condition($query->orConditionGroup()
                ->isNull('pp.gateway_id')
                ->condition('pp.gateway_id', ['', PaynetPaymentOffsite::gatewayKey((string) $this->parentEntity->id())], 'IN'));
        }
        return (bool) $query->range(0, 1)->execute()->fetchField();
    }

    /**
     * TRUE when the payment form $paynetOrderId of the form gateway with the stored key
     * $key may be paid (see PaynetPaymentOffsite::formAttemptGate()).
     */
    private function formAttemptBlocks(string $orderId, string $paynetOrderId, string $key): bool
    {
        if ($this->formGateways === NULL) {
            $this->formGateways = [];
            foreach ($this->entityTypeManager->getStorage('commerce_payment_gateway')->loadMultiple() as $gateway) {
                try {
                    $plugin = $gateway->getPlugin();
                } catch (\Throwable $e) {
                    continue;
                }
                if ($plugin instanceof PaynetPaymentOffsite) {
                    $this->formGateways[PaynetPaymentOffsite::gatewayKey((string) $gateway->id())] = $plugin;
                }
            }
        }
        $form = $this->formGateways[$key] ?? NULL;
        $order = $form ? $this->entityTypeManager->getStorage('commerce_order')->load($orderId) : NULL;
        return $order && $form->formAttemptGate($order, $paynetOrderId) !== '';
    }

    /**
     * TRUE when the refund the gateway shows for the sale $paynetOrderId ($status) is
     * covered by the refunds this module has recorded (or sent) for its payment.
     */
    private function isOwnRefund(string $orderId, string $paynetOrderId, array $status): bool
    {
        if (strtolower(trim((string) ($status['transaction-type'] ?? ''))) !== 'reversal') {
            return FALSE;
        }
        $local = 0.0;
        foreach ($this->entityTypeManager->getStorage('commerce_payment')->loadByProperties(['order_id' => $orderId, 'remote_id' => $paynetOrderId, 'payment_gateway' => $this->parentEntity->id()]) as $payment) {
            $pending = $this->pendingRefund($payment);
            $local += (float) $payment->getRefundedAmount()->getNumber() + ($pending ? (float) $pending->getNumber() : 0.0);
        }
        $total = trim((string) ($status['total-reversal-amount'] ?? ''));
        return $local > 0 && (!preg_match('/^\d+(\.\d+)?$/', $total) || (int) round((float) $total * 1000) <= (int) round($local * 1000));
    }

    /**
     * The number of attempts of the order that count for the gateway $gatewayId (the
     * gateway entity id): its own and those stored without a gateway, with a gateway id,
     * not kept as declined.
     */
    public static function relevantAttempts(string $orderId, string $gatewayId): int
    {
        $query = \Drupal::database()->select('payneteasy_payments', 'pp');
        $query->condition('pp.merchant_order_id', (int) $orderId);
        $query->condition('pp.paynet_order_id', 0, '<>');
        if (PaynetPaymentOffsite::hasGatewayColumn()) {
            $query->condition($query->orConditionGroup()
                ->isNull('pp.gateway_id')
                ->condition('pp.gateway_id', ['', PaynetPaymentOffsite::gatewayKey($gatewayId)], 'IN'));
        }
        if (\Drupal::database()->schema()->fieldExists('payneteasy_payments', 'final_status')) {
            $query->condition($query->orConditionGroup()
                ->isNull('pp.final_status')
                ->condition('pp.final_status', ['declined', 'filtered', 'error'], 'NOT IN'));
        }
        return (int) $query->countQuery()->execute()->fetchField();
    }

    /**
     * Gateway ids of the payments recorded for the order.
     */
    private function recordedRemoteIds(string $orderId): array
    {
        $ids = [];
        foreach ($this->entityTypeManager->getStorage('commerce_payment')->loadByProperties(['order_id' => $orderId]) as $payment) {
            $ids[] = (string) $payment->getRemoteId();
        }
        return $ids;
    }

    /**
     * Takes the gateway id from a signed gateway notification for a sale whose
     * answer was lost, after the gateway confirms the id belongs to this order.
     *
     * FALSE when the order has an attempt without a gateway id and the gateway did
     * not confirm the id of the notification for it: the notification is not done.
     */
    private function adoptCallbackAttempt(string $orderId, string $paynetOrderId): bool
    {
        if (!preg_match('/^[1-9][0-9]{0,18}$/', $paynetOrderId)) {
            return TRUE;
        }
        $db = \Drupal::database();
        // Only an attempt of this gateway (or one stored without its gateway): an attempt
        // of another gateway never changes its gateway
        $query = $db->select('payneteasy_payments', 'pp')
            ->fields('pp', ['id'])
            ->condition('pp.merchant_order_id', $orderId)
            ->condition('pp.paynet_order_id', 0);
        if (PaynetPaymentOffsite::hasGatewayColumn()) {
            $query->condition($query->orConditionGroup()
                ->isNull('pp.gateway_id')
                ->condition('pp.gateway_id', ['', PaynetPaymentOffsite::gatewayKey((string) $this->parentEntity->id())], 'IN'));
        }
        $marker = $query->orderBy('pp.id', 'DESC')->range(0, 1)->execute()->fetchField();
        $known = $db->select('payneteasy_payments', 'pp')
            ->fields('pp', ['id'])
            ->condition('pp.merchant_order_id', $orderId)
            ->condition('pp.paynet_order_id', $paynetOrderId)
            ->range(0, 1)
            ->execute()->fetchField();
        if (!$marker || $known) {
            return TRUE;
        }
        $status = $this->getPaymentStatus($orderId, $paynetOrderId);
        if (!PaynetApi::isErrorAnswer($status)
            && trim((string) ($status['merchant-order-id'] ?? '')) === $orderId
            && trim((string) ($status['paynet-order-id'] ?? '')) === $paynetOrderId) {
            $db->update('payneteasy_payments')
                ->fields(['paynet_order_id' => $paynetOrderId]
                    + (PaynetPaymentOffsite::hasGatewayColumn() ? ['gateway_id' => PaynetPaymentOffsite::gatewayKey((string) $this->parentEntity->id())] : []))
                ->condition('id', $marker)
                ->execute();
            \Drupal::keyValue(self::UNKNOWN_STORE)->delete((string) $marker);
            $this->logger->debug('Order ' . $orderId . ': the gateway id of the sale without an answer is taken from the notification');
            return TRUE;
        }
        // An error answer or an answer about another sale: the id is not taken now
        $this->logger->error('Order ' . $orderId . ': the gateway did not confirm the sale of the notification for the attempt without an answer');
        return FALSE;
    }

    /**
     * Tells the store about a payment of the order that the module leaves to it: the
     * order is not changed by it. One site-log warning per order, payment gateway
     * ($gatewayId, the gateway entity id), payment id, operation and status; it names
     * the payment ids of the order. $what says why (optional).
     */
    public static function notePayment(string $orderId, string $gatewayId, string $paynetOrderId, string $operation, string $status, string $what = ''): void
    {
        $store = \Drupal::keyValue(self::NOTE_STORE);
        $key = $orderId . ':' . PaynetPaymentOffsite::gatewayKey($gatewayId) . ':' . $paynetOrderId . ':' . $operation . ':' . $status;
        if (!$store->setIfNotExists($key, time())) {
            return;
        }
        try {
            $ids = \Drupal::database()->select('payneteasy_payments', 'pp')
                ->fields('pp', ['paynet_order_id'])
                ->condition('pp.merchant_order_id', (int) $orderId)
                ->condition('pp.paynet_order_id', 0, '<>')
                ->orderBy('pp.id')
                ->execute()->fetchCol();
            \Drupal::logger('commerce_payneteasypayment')->warning('Order @order: PaynetEasy shows @operation @status for payment @id@what. The order is not changed by it: check the payments of the order in the PaynetEasy account (payment ids of the order: @ids).', [
            '@order' => $orderId,
            '@id' => $paynetOrderId,
            '@operation' => $operation !== '' ? $operation : 'sale',
            '@status' => $status !== '' ? $status : 'no status',
            '@what' => $what !== '' ? ' (' . $what . ')' : '',
            '@ids' => $ids ? implode(', ', $ids) : 'none',
            ]);
        } catch (\Throwable $e) {
            // Not written: the next check or notification writes it
            $store->delete($key);
            throw $e;
        }
    }

    /**
     * Tells the store once about an approved payment recorded on an order that was
     * paid already, or that takes the saved payments above the order total.
     */
    public static function noteExtraPayment(string $orderId, string $gatewayId, string $paynetOrderId): void
    {
        self::notePayment($orderId, $gatewayId, $paynetOrderId, 'sale', 'approved', 'one more payment of an order that is paid already, or above the order total; it is recorded on the order, refund it if the order was paid twice');
    }

    /**
     * TRUE if the payment $paynetOrderId of the order is recorded. For an attempt whose
     * gateway is stored only a payment of the gateway $gatewayId (the gateway entity id)
     * counts; for an attempt stored without its gateway (an earlier version) any payment
     * of the order with this id counts.
     */
    public static function isRecordedPayment(string $orderId, string $paynetOrderId, string $gatewayId): bool
    {
        $properties = ['order_id' => $orderId, 'remote_id' => $paynetOrderId];
        if (PaynetPaymentOffsite::hasGatewayColumn() && (string) \Drupal::database()->select('payneteasy_payments', 'pp')
                ->fields('pp', ['gateway_id'])
                ->condition('pp.merchant_order_id', (int) $orderId)
                ->condition('pp.paynet_order_id', $paynetOrderId)
                ->range(0, 1)
                ->execute()->fetchField() !== '') {
            $properties['payment_gateway'] = $gatewayId;
        }
        return (bool) \Drupal::entityTypeManager()->getStorage('commerce_payment')->loadByProperties($properties);
    }

    /**
     * The customer message for a sale whose result is not known.
     */
    private function unknownResultMessage()
    {
        return $this->t('The result of the payment is not known yet. Please do not pay again: the store will check the payment and contact you.');
    }

    /**
     * The 3-D Secure page of the bank for the sale in progress, or an empty string.
     */
    public function getThreeDSecureHtml(OrderInterface $order): string
    {
        $this->setPayneteasyLogger();
        try {
            $status = $this->getPaymentStatus((string) $order->id());
        } catch (\Throwable $e) {
            return '';
        }
        return trim((string) ($status['status'] ?? '')) === 'processing' ? (string) ($status['html'] ?? '') : '';
    }

    /**
     * TRUE if the server callback is signed by the gateway for this order number
     * (checked before the order is read).
     */
    public function isSignedCallback(Request $request, string $orderId): bool
    {
        return GatewayRequestLimit::isSignedByGateway($request, $orderId, (string) ($this->configuration['control_key'] ?? ''));
    }

    /**
     * Records an approved sale and places the order without the checkout session:
     * for the server callback and for a customer who came back in another browser.
     *
     * Nothing from the request is used: the status is asked from the gateway.
     * Only the gateway id of a signed notification ($callbackId) is taken for a
     * sale whose answer was lost, after the gateway confirms it.
     *
     * A signed notification that reports a final status ($callbackStatus) is
     * answered by its own sale: it is done when the gateway shows that sale final
     * and an approved sale is recorded. While the sale is not final, its status
     * cannot be read, an approved sale is not recorded, or its id could not be
     * given to the attempt without an answer, an exception is thrown and the
     * gateway sends the notification again.
     */
    public function completeFromGateway(OrderInterface $order, ?string $callbackId = NULL, ?string $callbackStatus = NULL): void
    {
        $this->setPayneteasyLogger();
        $this->logger->setOption('additionalCommonText', 'completeFromGateway-' . rand(1111, 9999));
        $orderId = (string) $order->id();
        $lock = \Drupal::lock();
        $lockName = 'commerce_payneteasypayment:order:' . $orderId;
        // Only a notification that itself reports "processing" may be answered
        // before the payment is final
        $finalNotice = $callbackId !== NULL && $callbackStatus !== 'processing';

        if ($callbackId !== NULL) {
            // The sale request of this order may still be waiting for its answer:
            // the notification waits for it, then gives the id to the attempt left
            // without an answer. Still locked: the gateway sends the notification again.
            if (!$lock->acquire($lockName, 30.0)) {
                $lock->wait($lockName, 30);
                if (!$lock->acquire($lockName, 30.0)) {
                    throw new PaynetEasyException('Order ' . $orderId . ' is being paid by another request');
                }
            }
            try {
                $adopted = $this->adoptCallbackAttempt($orderId, $callbackId);
            } finally {
                $lock->release($lockName);
            }
            if (!$adopted) {
                // The attempt without an answer keeps waiting for this id: the gateway
                // sends the notification again
                throw new PaynetEasyException('Order ' . $orderId . ': the sale of the notification is not confirmed for the attempt without an answer');
            }
            $order = $this->entityTypeManager->getStorage('commerce_order')->loadUnchanged($orderId);
        }

        if ($callbackId !== NULL && preg_match('/^[1-9][0-9]{0,18}$/', $callbackId) && !$this->isOwnAttempt($orderId, $callbackId)) {
            // Not a card attempt of this gateway for the order (a payment form, say), and no
            // attempt without an answer took it: the notification is refused
            $this->logger->error('Order ' . $orderId . ': the notification names a payment ' . $callbackId . ' that is not a card attempt of this order');
            if ($callbackStatus === 'approved') {
                // Money may have been taken (the status of the notification is signed too):
                // the store is told once
                self::notePayment($orderId, (string) $this->parentEntity->id(), $callbackId, 'sale', 'approved', 'not a card payment attempt of this order, it is not recorded');
            }
            throw new PaynetEasyException('Order ' . $orderId . ': the sale ' . $callbackId . ' of the notification is not an attempt of the order', [], self::NOT_AN_ATTEMPT);
        }

        $notified = NULL;
        if ($finalNotice && preg_match('/^[1-9][0-9]{0,18}$/', (string) $callbackId)) {
            // The notification is answered by its own sale: another sale of the order
            // neither holds it back nor stands for it
            $notified = $this->saleStatus($orderId, (string) $callbackId);
            $state = trim((string) ($notified['status'] ?? ''));
            $type = strtolower(trim((string) ($notified['transaction-type'] ?? '')));
            if (!in_array($state, ['approved', 'declined', 'filtered', 'error'], TRUE)) {
                throw new PaynetEasyException('Order ' . $orderId . ': the sale ' . $callbackId . ' of the notification is not final yet');
            }
            if (!in_array($type, ['', 'sale'], TRUE)) {
                // A refund or chargeback: a refund this module has made of the recorded payment
                // needs nothing; any other is left to the store, the order is not changed
                if (!$this->isOwnRefund($orderId, (string) $callbackId, $notified)) {
                    self::notePayment($orderId, (string) $this->parentEntity->id(), (string) $callbackId, $type, $state);
                }
                return;
            }
            if ($state !== 'approved') {
                // A declined sale: nothing to record
                return;
            }
        }

        if ($callbackId !== NULL && $notified === NULL) {
            // A notification that reports "processing" (or names no valid id): nothing
            // final to record; other attempts of the order do not hold it back
            return;
        }
        // The approved sale of the notification is recorded with the answer just checked
        $this->completeOrder($order, $callbackId, $notified);

        if ($notified !== NULL
            && !self::isRecordedPayment($orderId, (string) $callbackId, (string) $this->parentEntity->id())) {
            if ($this->approvedPrice($notified, $order)) {
                throw new PaynetEasyException('Order ' . $orderId . ': the approved sale ' . $callbackId . ' of the notification is not recorded yet');
            }
            // Another currency or no amount: it cannot be recorded, the store checks it
            self::notePayment($orderId, (string) $this->parentEntity->id(), (string) $callbackId, 'sale', 'approved', 'it does not match the order amount or currency, it is not recorded');
        }
    }

    /**
     * Records the approved sale the gateway shows for the order and places the
     * order (see completeFromGateway()). With $notified (the checked approved
     * answer about the sale $callbackId) that sale is recorded.
     */
    private function completeOrder(OrderInterface $order, ?string $callbackId, ?array $notified = NULL): void
    {
        $orderId = (string) $order->id();
        $lock = \Drupal::lock();
        $lockName = 'commerce_payneteasypayment:order:' . $orderId;

        // The gateway of the order is saved after the card step: an order whose
        // card sale got no answer has none, or the one chosen before. Only a
        // signed notification (signed with the key of this gateway) is taken for
        // such an order: the payment is recorded, the order is not placed.
        $own = (string) $order->get('payment_gateway')->target_id === (string) $this->parentEntity->id();
        if (!$own && $callbackId !== NULL) {
            // The checkout request that has just got the sale answer saves the
            // gateway of the order right after it: give it time to finish
            sleep(2);
            $order = $this->entityTypeManager->getStorage('commerce_order')->loadUnchanged($orderId);
            $own = (string) $order->get('payment_gateway')->target_id === (string) $this->parentEntity->id();
        }
        if (!$own && $callbackId === NULL) {
            return;
        }
        if ($order->getState()->getId() !== 'draft') {
            if ($callbackId !== NULL) {
                $this->recordLatePayment($order, $callbackId, $notified);
            }
            return;
        }
        // A failed status request is passed on: the server callback is then
        // answered with an error, so the gateway may send it again.
        $status = $notified ?? $this->getPaymentStatus($orderId);
        if (trim((string) ($status['status'] ?? '')) !== 'approved') {
            return;
        }
        // The money taken is recorded even if the order was changed after the
        // card was charged; the order is placed only when it is paid in full.
        $paid = $this->approvedPrice($status, $order);
        if (!$paid) {
            $this->logger->error('Order ' . $orderId . ': the gateway answer does not match the order');
            self::notePayment($orderId, (string) $this->parentEntity->id(), trim((string) ($status['paynet-order-id'] ?? '')), 'sale', 'approved', 'it does not match the order amount or currency, it is not recorded');
            return;
        }
        $remoteId = trim((string) $status['paynet-order-id']);

        if ($callbackId !== NULL && $callbackId !== $remoteId) {
            // Two approved sales of the order: the one the notification names is
            // recorded as well, the other one follows below
            $this->recordLatePayment($order, $callbackId);
        }

        // The customer return and the server callback may come together
        if (!$lock->acquire($lockName, 30.0)) {
            $lock->wait($lockName, 30);
            if (!$lock->acquire($lockName, 30.0)) {
                if ($callbackId !== NULL) {
                    throw new PaynetEasyException('Order ' . $orderId . ' is being paid by another request');
                }
                return;
            }
        }
        try {
            $storage = $this->entityTypeManager->getStorage('commerce_payment');
            if (!self::isRecordedPayment((string) $orderId, (string) $remoteId, (string) $this->parentEntity->id())) {
                $storage->create([
                    'state' => 'completed',
                    'amount' => $paid,
                    'payment_gateway' => $this->parentEntity->id(),
                    'payment_method' => $own ? $order->get('payment_method')->target_id : NULL,
                    'order_id' => $orderId,
                    'remote_id' => $remoteId,
                    'remote_state' => 'approved',
                ])->save();
            }

            $order = $this->entityTypeManager->getStorage('commerce_order')->loadUnchanged($orderId);
            $due = $this->amountDue($order);
            if ($due->isPositive()) {
                // The customer pays the rest in checkout
                $this->logger->error('Order ' . $orderId . ': the order total changed after the card was charged, ' . $due->getNumber() . ' ' . $due->getCurrencyCode() . ' is still due');
                return;
            }
            if ($due->isNegative()) {
                $this->logger->error('Order ' . $orderId . ': paid more than the order total, the difference is ' . $due->multiply('-1')->getNumber() . ' ' . $due->getCurrencyCode());
                self::noteExtraPayment((string) $orderId, (string) $this->parentEntity->id(), $remoteId);
            }
            if (!$own) {
                // The checkout of the order has not passed the card step: the payment
                // is recorded, the customer finishes the checkout without a new sale
                \Drupal::logger('commerce_payneteasypayment')->warning('Order @order: PaynetEasy reports an approved card payment (@id) for an order still in checkout. The payment is recorded on the order.', ['@order' => $orderId, '@id' => $remoteId]);
                return;
            }
            // The customer's request has just recorded a payment and places the
            // order now: wait for it, then place only an order still in checkout
            $placing = \Drupal::keyValueExpirable(self::PLACING_STORE)->get((string) $orderId);
            if ($placing !== NULL) {
                $until = microtime(TRUE) + min(self::PLACING_SECONDS, max(0.0, self::PLACING_SECONDS - (microtime(TRUE) - (float) $placing)));
                do {
                    $order = $this->entityTypeManager->getStorage('commerce_order')->loadUnchanged($orderId);
                    if ($order->getState()->getId() !== 'draft' || microtime(TRUE) >= $until) {
                        break;
                    }
                    usleep(200000);
                } while (TRUE);
            }
            $state = $order->getState();
            if ($state->getId() === 'draft' && in_array('place', array_keys($state->getTransitions()), TRUE)) {
                $state->applyTransitionById('place');
                $order->unlock();
                $order->set('checkout_step', 'complete');
                $order->save();
            }
            $this->logger->debug('Order ' . $orderId . ' paid without the checkout session');
        } finally {
            $lock->release($lockName);
        }
    }

    /**
     * Records an approved sale the gateway reports for an order that is placed
     * already: the order was paid by another attempt, so this is one more
     * payment of it. The payment is recorded, the store can refund it.
     *
     * Only for a sale the module has sent for this order, with the id of a
     * signed notification; the status is asked from the gateway unless the
     * checked answer about the sale is given ($status).
     */
    private function recordLatePayment(OrderInterface $order, string $paynetOrderId, ?array $status = NULL): void
    {
        $orderId = (string) $order->id();
        if (!$this->isOwnAttempt($orderId, $paynetOrderId)) {
            return;
        }
        $status = $status ?? $this->getPaymentStatus($orderId, $paynetOrderId);
        if (trim((string) ($status['status'] ?? '')) !== 'approved'
            || trim((string) ($status['paynet-order-id'] ?? '')) !== $paynetOrderId
            || in_array(strtolower(trim((string) ($status['transaction-type'] ?? ''))), self::NOT_A_PAYMENT, TRUE)
            || !($paid = $this->approvedPrice($status, $order))) {
            return;
        }

        $lock = \Drupal::lock();
        $lockName = 'commerce_payneteasypayment:order:' . $orderId;
        if (!$lock->acquire($lockName, 30.0)) {
            $lock->wait($lockName, 30);
            if (!$lock->acquire($lockName, 30.0)) {
                throw new PaynetEasyException('Order ' . $orderId . ' is being paid by another request');
            }
        }
        try {
            $storage = $this->entityTypeManager->getStorage('commerce_payment');
            if (self::isRecordedPayment((string) $orderId, (string) $paynetOrderId, (string) $this->parentEntity->id())) {
                return;
            }
            $storage->create([
                'state' => 'completed',
                'amount' => $paid,
                'payment_gateway' => $this->parentEntity->id(),
                'order_id' => $orderId,
                'remote_id' => $paynetOrderId,
                'remote_state' => 'approved',
            ])->save();
            $this->logger->error('Order ' . $orderId . ': one more approved sale ' . $paynetOrderId . ' is recorded');
            self::noteExtraPayment($orderId, (string) $this->parentEntity->id(), $paynetOrderId);
        } finally {
            $lock->release($lockName);
        }
    }

    /**
     * The amount of an approved status answer, or NULL if the answer is not
     * for this order: another order id, no gateway id, a bad amount or another
     * currency than the order.
     */
    private function approvedPrice(array $status, OrderInterface $order): ?Price
    {
        $amount   = trim((string) ($status['amount'] ?? ''));
        $currency = strtoupper(trim((string) ($status['currency'] ?? '')));
        $total    = $order->getTotalPrice();
        if (trim((string) ($status['merchant-order-id'] ?? '')) !== (string) $order->id()
            || trim((string) ($status['paynet-order-id'] ?? '')) === ''
            || !$total || $currency !== $total->getCurrencyCode()
            || !preg_match('/^\d+(\.\d{1,3})?$/', $amount) || (float) $amount <= 0) {
            return NULL;
        }
        return new Price($amount, $currency);
    }

    /**
     * What is still due for the order, counted from the saved payments: the
     * order field with the paid total is updated only at the end of a request.
     */
    private function amountDue(OrderInterface $order): Price
    {
        $due = $order->getTotalPrice();
        $payments = $this->entityTypeManager->getStorage('commerce_payment')->loadByProperties(['order_id' => $order->id()]);
        foreach ($payments as $payment) {
            if (in_array($payment->getState()->getId(), ['completed', 'partially_refunded', 'refunded'], TRUE) && $payment->getBalance()) {
                $due = $due->subtract($payment->getBalance());
            }
        }
        return $due;
    }

    /**
     * Customer email for the sale request.
     *
     * In checkout the payment method is created before the contact information
     * pane copies the guest email to the order, so the submitted value is used.
     */
    private function getCustomerEmail($order): string
    {
        $email = (string) $order->getEmail();
        if ($email === '') {
            $contact = \Drupal::request()->request->all()['contact_information'] ?? [];
            $posted = is_array($contact) ? trim((string) ($contact['email'] ?? '')) : '';
            if (filter_var($posted, FILTER_VALIDATE_EMAIL)) {
                $email = $posted;
            }
        }
        if ($email === '' && $order->getCustomer() && !$order->getCustomer()->isAnonymous()) {
            $email = (string) $order->getCustomer()->getEmail();
        }
        return $email;
    }

    /**
     * {@inheritdoc}
     */
    public function deletePaymentMethod(PaymentMethodInterface $payment_method)
    {
        $payment_method->delete();
    }

    /**
     * {@inheritdoc}
     */
    public function updatePaymentMethod(PaymentMethodInterface $payment_method)
    {
        // Note: Since requires_billing_information is FALSE, the payment method
        // is not guaranteed to have a billing profile. Confirm that
        // $payment_method->getBillingProfile() is not NULL before trying to use it.
        //
        // Perform the update request here, throw an exception if it fails.
        // See \Drupal\commerce_payment\Exception for the available exceptions.
    }

    /**
     * {@inheritdoc}
     */
    public function buildAvsResponseCodeLabel($avs_response_code, $card_type)
    {
        return parent::buildAvsResponseCodeLabel($avs_response_code, $card_type);
    }


    /**
     * Gets the order status from the Paynet API.
     * @param string $orderId - order ID
     * @return array
     */
    private function getPaymentStatus(string $orderId, ?string $paynetOrderId = NULL, ?string $serial = NULL): array
    {
        if ($paynetOrderId === NULL) {
            // The order as a whole: all its attempts are checked
            return $this->getOrderStatus($orderId);
        }

        $data = [
            'login' => $this->login,
            'client_orderid' => $orderId,
            'orderid' => $paynetOrderId,
        ];
        if ($serial !== NULL) {
            // The answer about one request of the sale (a refund)
            $data['by-request-sn'] = $serial;
        }
        $data['control'] = $this->signStatusRequest($data, $this->configuration['login'], $this->configuration['control_key']);

        $action_url = $this->gatewayUrl();

        // Logging input
        $this->logger->debug(
            __FUNCTION__ . ' > status - INPUT: ', [
            'arguments' => [
                'client_orderid' => $orderId,
                'paynetOrderId' => $paynetOrderId
            ]
        ]);

        $paynetApi = new PaynetApi();

        $response = $paynetApi->status(
            $data,
            $action_url,
            $this->configuration['endpoint_id']
        );

        // Logging output
        $this->logger->debug(
            __FUNCTION__ . ' > status - OUTPUT: ', [
            'order_id' => $orderId, 'status' => trim((string) ($response['status'] ?? ''))
        ]);

        return $response;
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
                if ($this->configuration['logging'] == '1')
                    $logger->writeToFile($message);
            }, PaynetEasyLogger::LOG_LEVEL_DEBUG);
    }
}
