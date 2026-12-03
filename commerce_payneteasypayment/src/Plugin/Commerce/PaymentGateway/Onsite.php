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
 *     "amex", "dinersclub", "discover", "jcb", "maestro", "mastercard", "visa", "MIR"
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
            $this->configuration['login'] = $values['login'];
            // An empty field keeps the saved key
            if (trim((string) $values['control_key']) !== '') {
                $this->configuration['control_key'] = trim((string) $values['control_key']);
            }
            $this->configuration['endpoint_id'] = $values['endpoint_id'];
            $this->configuration['logging'] = $values['logging'];
            $this->configuration['three_d_secure'] = $values['three_d_secure'];
            $this->configuration['mode'] = ($values['mode'] ?? 'test') === 'live' ? 'live' : 'test';
            $this->configuration['live_url'] = $values['live_url'];
            $this->configuration['sandbox_url'] = $values['sandbox_url'];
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
        $return_url = Url::fromRoute('commerce_payneteasypayment.return', ['commerce_order' => $orderId], ['absolute' => TRUE])->toString();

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
            'server_callback_url' => $return_url . '?callback=1',
        ];
        $data['control'] = $this->signPaymentRequest($data, $this->configuration['endpoint_id'], $this->configuration['control_key']);

        $action_url = $this->gatewayUrl();

        $paynetApi = new PaynetApi();

        $response = $paynetApi->saleDirect(
            $data,
            $action_url,
            $this->configuration['endpoint_id']
        );

        // Logging output
        $this->logger->debug(
            __FUNCTION__ . ' > saleDirect - OUTPUT: ', [
            'order_id' => $orderId, 'status' => trim((string) ($response['status'] ?? ''))
        ]);

        if (isset($response['paynet-order-id'])) {
            // Every attempt is kept: the customer may pay in an older tab
            \Drupal::database()->insert('payneteasy_payments')
                ->fields(['merchant_order_id' => (int) $response['merchant-order-id'], 'paynet_order_id' => trim((string) $response['paynet-order-id'])])
                ->execute();
        }

        return $response;
    }


    /**
     * {@inheritdoc}
     */
    public function createPayment(PaymentInterface $payment, $capture = TRUE)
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
                throw new NeedsRedirectException(Url::fromRoute('commerce_payneteasypayment.three_d_secure', ['commerce_order' => $orderId], ['absolute' => TRUE])->toString());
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
                // The server callback may have recorded this sale already
                if (!$this->entityTypeManager->getStorage('commerce_payment')->loadByProperties([
                    'order_id' => $orderId,
                    'remote_id' => $remoteId,
                ])) {
                    $payment->setAmount($paid);
                    $payment->setState('completed');
                    $payment->setRemoteId($remoteId);
                    $payment->setAvsResponseCode('A');
                    $payment->save();
                }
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
        if (!$lock->acquire($lockName, 60.0)) {
            throw new PaymentGatewayException('A refund of this payment is being sent. Please wait and check the payment.');
        }
        try {
            $this->sendRefund($payment, $amount);
        } finally {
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
            $result = $this->refundResult($orderId, $remoteId, 1);
            if ($result === 'approved') {
                $this->recordRefund($payment, $pending);
                \Drupal::messenger()->addWarning($this->t('The earlier refund of @amount is confirmed by PaynetEasy and recorded now. Check the payment before refunding again.', [
                    '@amount' => $pending->getNumber() . ' ' . $pending->getCurrencyCode(),
                ]));
                return;
            }
            if ($result === '') {
                throw new PaymentGatewayException('The earlier refund of ' . $pending->getNumber() . ' ' . $pending->getCurrencyCode() . ' is not confirmed by PaynetEasy yet. Please try again later.');
            }
            // The earlier refund was declined: a new one may be sent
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

        try {
            $response = $paynetApi->return($data, $action_url, $this->configuration['endpoint_id']);
        } catch (PaynetEasyException $e) {
            $this->logger->error('Refund request failed for order ' . $orderId . ': ' . $e->getMessage());
            throw new PaymentGatewayException('The refund could not be sent to PaynetEasy. Please try again later.');
        }

        if (in_array(trim($response['type'] ?? ''), ['error', 'validation-error'], TRUE) || trim($response['status'] ?? '') === 'error') {
            $this->logger->error('Refund refused for order ' . $orderId . ': ' . trim($response['error-message'] ?? ''));
            throw new PaymentGatewayException('PaynetEasy refused the refund: ' . trim($response['error-message'] ?? 'unknown error'));
        }

        // The refund is processed asynchronously: wait briefly for the final answer.
        $result = $this->refundResult($orderId, $remoteId, 5);
        if ($result === 'declined') {
            $this->logger->error('Refund declined for order ' . $orderId);
            throw new PaymentGatewayException('PaynetEasy declined the refund.');
        }
        if ($result !== 'approved') {
            // The gateway accepted the request: the refund is kept as pending, not
            // recorded. A second refund is not sent while its result is not known.
            $this->logger->error('Refund for order ' . $orderId . ' is not confirmed yet');
            $payment->setRemoteState(self::REFUND_PENDING . $value . ' ' . $currency);
            $payment->save();
            \Drupal::messenger()->addWarning($this->t('PaynetEasy accepted the refund but has not confirmed it yet. It is recorded when confirmed: use Refund on this payment again later to check it; no second refund is sent before that.'));
            return;
        }

        $this->recordRefund($payment, $amount);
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
            || !preg_match('/^(\d+(?:\.\d{1,3})?) ([A-Z]{3})$/', substr($state, strlen(self::REFUND_PENDING)), $m)) {
            return NULL;
        }
        return new Price($m[1], $m[2]);
    }

    /**
     * Result of the last refund of a sale: "approved" (an approved reversal),
     * "declined", or an empty string while it is not known.
     */
    private function refundResult(string $orderId, string $remoteId, int $tries): string
    {
        for ($i = 0; $i < $tries; $i++) {
            if ($i > 0) {
                sleep(1);
            }
            try {
                $status = $this->getPaymentStatus($orderId, $remoteId);
            } catch (PaynetEasyException $e) {
                return '';
            }
            $final = trim((string) ($status['status'] ?? ''));
            $type = strtolower(trim((string) ($status['transaction-type'] ?? '')));
            if ($final === 'processing') {
                continue;
            }
            // The status of the sale itself (approved sale) does not confirm a refund
            if ($final === 'approved' && $type === 'reversal') {
                return 'approved';
            }
            if (in_array($final, ['declined', 'error', 'filtered'], TRUE) && in_array($type, ['reversal', ''], TRUE)) {
                return 'declined';
            }
            return '';
        }
        return '';
    }

    /**
     * {@inheritdoc}
     */
    public function createPaymentMethod(PaymentMethodInterface $payment_method, array $payment_details)
    {
        $this->setPayneteasyLogger();
        $this->logger->setOption('additionalCommonText', 'createPaymentMethod -' . rand(1111, 9999));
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
        if (!$lock->acquire($lockName, 30.0)) {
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

            try {
                $response = $this->getPaynetPayment($order, $address, $payment_details);
            } catch (PaynetEasyException $e) {
                // No answer from the gateway: the sale may have been made. The attempt
                // is kept without a gateway id, so no new sale is sent for the order;
                // a signed gateway notification can still bring the id.
                \Drupal::database()->insert('payneteasy_payments')
                    ->fields(['merchant_order_id' => (int) $order->id(), 'paynet_order_id' => 0])
                    ->execute();
                $this->logger->error('Sale request failed for order ' . $order->id() . ', the result is not known: ' . $e->getMessage());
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
     * recorded as a payment yet), "processing", or "unknown" (no answer to a
     * sale, or the gateway could not be asked); an empty string otherwise.
     */
    private function getUnfinishedAttemptStatus(OrderInterface $order): string
    {
        try {
            $status = $this->getOrderStatus((string) $order->id());
        } catch (\Throwable $e) {
            // The previous attempts could not be checked: no new sale now
            return self::STATUS_UNKNOWN;
        }
        $state = trim((string) ($status['status'] ?? ''));
        if (in_array($state, ['processing', self::STATUS_UNKNOWN], TRUE)) {
            return $state;
        }
        if ($state === 'approved' && !in_array(trim((string) ($status['paynet-order-id'] ?? '')), $this->recordedRemoteIds((string) $order->id()), TRUE)) {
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
        $ids = \Drupal::database()->select('payneteasy_payments', 'pp')
            ->fields('pp', ['paynet_order_id'])
            ->condition('pp.merchant_order_id', $orderId)
            ->orderBy('pp.id', 'DESC')
            ->range(0, 20)
            ->execute()->fetchCol();
        $recorded = $this->recordedRemoteIds($orderId);

        $processing = $latest = $failed = NULL;
        $unknown = FALSE;
        foreach ($ids as $id) {
            $id = (string) $id;
            if ($id === '0') {
                $unknown = TRUE;
                continue;
            }
            try {
                $status = $this->getPaymentStatus($orderId, $id);
            } catch (PaynetEasyException $e) {
                $failed = $failed ?? $e;
                continue;
            }
            // The gateway answers for any id: only an answer about this sale of this order counts
            if (trim((string) ($status['merchant-order-id'] ?? '')) !== $orderId
                || trim((string) ($status['paynet-order-id'] ?? '')) !== $id) {
                continue;
            }
            $state = trim((string) ($status['status'] ?? ''));
            if ($state === 'approved' && !in_array($id, $recorded, TRUE)) {
                return $status;
            }
            if ($state === 'processing' && $processing === NULL) {
                $processing = $status;
            }
            $latest = $latest ?? $status;
        }

        if ($failed) {
            throw $failed;
        }
        if ($processing) {
            return $processing;
        }
        if ($unknown) {
            return ['status' => self::STATUS_UNKNOWN];
        }
        return $latest ?? [];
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
     */
    private function adoptCallbackAttempt(string $orderId, string $paynetOrderId): void
    {
        if (!preg_match('/^[1-9][0-9]{0,18}$/', $paynetOrderId)) {
            return;
        }
        $db = \Drupal::database();
        $marker = $db->select('payneteasy_payments', 'pp')
            ->fields('pp', ['id'])
            ->condition('pp.merchant_order_id', $orderId)
            ->condition('pp.paynet_order_id', 0)
            ->orderBy('pp.id', 'DESC')
            ->range(0, 1)
            ->execute()->fetchField();
        $known = $db->select('payneteasy_payments', 'pp')
            ->fields('pp', ['id'])
            ->condition('pp.merchant_order_id', $orderId)
            ->condition('pp.paynet_order_id', $paynetOrderId)
            ->range(0, 1)
            ->execute()->fetchField();
        if (!$marker || $known) {
            return;
        }
        $status = $this->getPaymentStatus($orderId, $paynetOrderId);
        if (trim((string) ($status['merchant-order-id'] ?? '')) === $orderId
            && trim((string) ($status['paynet-order-id'] ?? '')) === $paynetOrderId) {
            $db->update('payneteasy_payments')
                ->fields(['paynet_order_id' => $paynetOrderId])
                ->condition('id', $marker)
                ->execute();
            $this->logger->debug('Order ' . $orderId . ': the gateway id of the sale without an answer is taken from the notification');
        }
    }

    /**
     * The customer message for a sale whose result is not known.
     */
    private function unknownResultMessage()
    {
        return $this->t('The result of your payment is not known yet. Please do not pay again: contact the store, which will check the payment.');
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
     * TRUE if the server callback is signed by the gateway for this order.
     */
    public function isSignedCallback(Request $request, OrderInterface $order): bool
    {
        return GatewayRequestLimit::isSignedByGateway($request, (string) $order->id(), (string) ($this->configuration['control_key'] ?? ''));
    }

    /**
     * Records an approved sale and places the order without the checkout session:
     * for the server callback and for a customer who came back in another browser.
     *
     * Nothing from the request is used: the status is asked from the gateway.
     * Only the gateway id of a signed notification ($callbackId) is taken for a
     * sale whose answer was lost, after the gateway confirms it.
     */
    public function completeFromGateway(OrderInterface $order, ?string $callbackId = NULL): void
    {
        $this->setPayneteasyLogger();
        $this->logger->setOption('additionalCommonText', 'completeFromGateway-' . rand(1111, 9999));
        $orderId = (string) $order->id();

        if ($order->getState()->getId() !== 'draft' || $order->get('payment_gateway')->target_id != $this->parentEntity->id()) {
            return;
        }
        if ($callbackId !== NULL) {
            $this->adoptCallbackAttempt($orderId, $callbackId);
        }
        // A failed status request is passed on: the server callback is then
        // answered with an error, so the gateway may send it again.
        $status = $this->getPaymentStatus($orderId);
        if (trim((string) ($status['status'] ?? '')) !== 'approved') {
            return;
        }
        // The money taken is recorded even if the order was changed after the
        // card was charged; the order is placed only when it is paid in full.
        $paid = $this->approvedPrice($status, $order);
        if (!$paid) {
            $this->logger->error('Order ' . $orderId . ': the gateway answer does not match the order');
            return;
        }
        $remoteId = trim((string) $status['paynet-order-id']);

        // The customer return and the server callback may come together
        $lock = \Drupal::lock();
        $lockName = 'commerce_payneteasypayment:order:' . $orderId;
        if (!$lock->acquire($lockName, 30.0)) {
            $lock->wait($lockName, 30);
            if (!$lock->acquire($lockName, 30.0)) {
                return;
            }
        }
        try {
            $storage = $this->entityTypeManager->getStorage('commerce_payment');
            if (!$storage->loadByProperties(['order_id' => $orderId, 'remote_id' => $remoteId])) {
                $storage->create([
                    'state' => 'completed',
                    'amount' => $paid,
                    'payment_gateway' => $this->parentEntity->id(),
                    'payment_method' => $order->get('payment_method')->target_id,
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
    private function getPaymentStatus(string $orderId, ?string $paynetOrderId = NULL): array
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
