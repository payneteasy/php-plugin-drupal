<?php

namespace Drupal\commerce_payneteasypayment\PluginForm\OffsiteRedirect;

require __DIR__ . '/../../../vendor/autoload.php';

use Drupal\commerce_payment\PluginForm\PaymentOffsiteForm as BasePaymentOffsiteForm;
use Drupal\Core\Form\FormStateInterface;
use Drupal\commerce_payneteasypayment\Classes\Api\PaynetApi;
use Drupal\commerce_payneteasypayment\Classes\Common\GatewayRequestLimit;
use Drupal\commerce_payneteasypayment\Classes\Common\PaynetEasyLogger;
use Drupal\commerce_payneteasypayment\Classes\Exception\PaynetEasyException;

class PaynetPaymentOffsiteForm extends BasePaymentOffsiteForm
{
    private string $login;
    private string $control_key;
    private string $endpoint_id;
    private bool $test_mode;
    private bool $logging;
    private bool $three_d_secure;
    private string $payment_method;
    private string $live_url;
    private string $sandbox_url;
    private object $logger;


    /**
     * Builds the request and the redirect to the payment page.
     * @param array $form - payment form array
     * @param object $form_state - payment form state
     * @return array|null Array with the result and the redirect URL, or null on an error.
     */
    public function buildConfigurationForm(array $form, FormStateInterface $form_state) {
        $form = parent::buildConfigurationForm($form, $form_state);
        $payment = $this->entity;
        $order = $payment->getOrder();
        $orderId = $order->id();
        $this->setPayneteasyLogger();
        $this->logger->setOption('additionalCommonText', 'payment-' . rand(1111, 9999));

        try {
            $plugin = $payment->getPaymentGateway()->getPlugin();
            $configuration = $plugin->getConfiguration();
            $this->logging = $configuration['logging'] == '1' ? true : false;
            $this->login = $configuration['login'];
            $this->control_key = $configuration['control_key'];
            $this->endpoint_id = $configuration['endpoint_id'];

            $this->test_mode = true;
            if (isset($configuration['mode']) && $configuration['mode'] == 'live')
                $this->test_mode = false;

            // An earlier form may be paid already, with the result not recorded
            // yet: the customer goes to the return address, which records it.
            // While the earlier forms cannot be checked, no new form is made.
            // Every form is a request to the gateway: an address that asks too often waits
            if (!GatewayRequestLimit::mayBuildForm(\Drupal::request(), (string) $orderId)) {
                \Drupal::messenger()->addError(t('Too many payment attempts. Please try again later.'));
                return $form;
            }
            $prior = $plugin->earlierAttemptStatus($order);
            if ($prior === 'unknown') {
                \Drupal::messenger()->addError(t('The payment cannot be checked now. Please try again later.'));
                return $form;
            }
            // The saved payments cover the order: nothing is owed, no new payment. The order
            // is finished and the customer goes the way of a paid form (the return address).
            if ($prior === 'paid') {
                $plugin->completePaidOrder($order);
            }
            // A card payment of the order may have been made: no new payment
            if ($prior === 'card') {
                \Drupal::messenger()->addWarning(t('The result of the payment is not known yet. Please do not pay again: the store will check the payment and contact you.'));
                return $form;
            }
            if ($prior === 'processing') {
                \Drupal::messenger()->addWarning(t('Your payment is being processed. Please do not pay the order again.'));
                return $form;
            }
            $due = NULL;
            if ($prior === '') {
                // Charge what the saved payments leave owed, counted from the order read again
                // now; when nothing is owed the order is finished instead of making a form
                $due = $plugin->amountOwed($order);
                if (!$due) {
                    \Drupal::messenger()->addError(t('The payment cannot be checked now. Please try again later.'));
                    return $form;
                }
                if (!$due->isPositive()) {
                    $plugin->completePaidOrder($order);
                    $due = NULL;
                }
            }
            if ($prior === 'reuse') {
                // The last payment form, still in progress, is opened again
                $redirectUrl = ['redirect-url' => $plugin->openFormUrl()];
            }
            else {
                $redirectUrl = !$due
                    ? ['redirect-url' => GatewayRequestLimit::customerUrl('commerce_payneteasypayment.return', (string) $orderId, (string) $this->control_key)]
                    : $this->getPaymentUrl($form, $due);
            }
        } catch (\Throwable $e) {
            // Handle exception and log error
            $context = [
                'file_exception' => $e->getFile(),
                'line_exception' => $e->getLine(),
            ];
            if (method_exists($e, 'getContext')) $context = array_merge($e->getContext(), $context);

            $this->logger->error(sprintf(
                __FUNCTION__ . ' > PaynetEasy exception : %s; Order id: %s;',
                $e->getMessage(),
                $orderId ?: ''
            ), $context);
            // The details (e.g. a connection error with the gateway host) are in the log only
            \Drupal::messenger()->addError(t('The payment could not be started. Please try again later or choose another payment method.'));
            return $form;
        }
        finally {
            // The form is made (or not): the order lock kept by the check is released
            if (isset($plugin, $prior) && $prior === '') {
                $plugin->releaseFormLock($order);
            }
        }

        if (empty($redirectUrl['redirect-url'])) {
            // The answer of the gateway is in the log only
            $this->logger->error(sprintf('Payment form refused for order %s: %s', $orderId,
                trim((string) ($redirectUrl['error-message'] ?? $redirectUrl['type'] ?? 'no redirect url'))));
            \Drupal::messenger()->addError(t('The payment could not be started. Please try again later or choose another payment method.'));
            return $form;
        }

        // Outside the try block: the redirect is done by an exception of Commerce
        return $this->buildRedirectForm($form, $form_state, $redirectUrl['redirect-url'], [], self::REDIRECT_GET);
  }


    /**
     * Gets the payment URL for the redirect.
     * @param array $form - payment form array, used to get the return URL
     * @return array
     */
    private function getPaymentUrl(array $form, \Drupal\commerce_price\Price $due): array
    {
        $payment = $this->entity;
        $order = $payment->getOrder();
        $orderId = $order->id();
        $plugin = $payment->getPaymentGateway()->getPlugin();
        $configuration = $plugin->getConfiguration();
        $email = $order->getEmail();
        // What the saved payments leave owed (see buildConfigurationForm())
        $amount = number_format((float) $due->getNumber(), 2, '.', '');
//        $return_url = $form['#return_url'];
//        $cancel_url = $form['#cancel_url'];
        // The customer comes back through a public route that re-issues the
        // request as GET, so the guest session cookie is sent (see ReturnController).
        // The address carries the return token of the order.
        $return_url = GatewayRequestLimit::customerUrl('commerce_payneteasypayment.return', (string) $orderId, (string) ($configuration['control_key'] ?? ''));
        // The gateway's server-to-server callback has no session: send it to the notify route.
        $notify_url = $plugin->getNotifyUrl()->toString();

        $test_mode = true;
        if (isset($configuration['mode']) && $configuration['mode'] == 'live')
            $test_mode = false;

        // The shipping address if the order has one, else the billing address.
        // An order may have neither (billing information is optional).
        $address = [];
        if ($order->hasField('shipments') && !$order->get('shipments')->isEmpty() ) {
            $order_shipments = $order->get('shipments')->referencedEntities();
            $order_shipment = reset($order_shipments);
            $shipment_profile = $order_shipment ? $order_shipment->getShippingProfile() : NULL;
            if ($shipment_profile && !$shipment_profile->get('address')->isEmpty()) {
                $address = $shipment_profile->get('address')->getValue();
            }
        }
        if (!$address && ($billing_profile = $order->getBillingProfile()) && !$billing_profile->get('address')->isEmpty()) {
            $address = $billing_profile->get('address')->getValue();
        }
        $address = [0 => $address[0] ?? []];
        foreach (['address_line1', 'locality', 'postal_code', 'country_code', 'given_name', 'family_name'] as $key) {
            $address[0][$key] = (string) ($address[0][$key] ?? '');
        }

        // Logging input
        $this->logger->debug(
            __FUNCTION__ . ' > saleForm - INPUT: ', [
            'arguments' => [
                'order_id' => $orderId,
                'amount' => floatval($amount)
            ]
        ]);

        $data = [
            'client_orderid' => (string)$orderId,
            'order_desc' => 'Order # ' . $orderId,
            'amount' => $amount,
            'currency' => $due->getCurrencyCode(),
            'address1' => $address[0]['address_line1'],
            'city' => $address[0]['locality'],
            'zip_code' => $address[0]['postal_code'],
            'country' => $address[0]['country_code'],
            'phone'      => '',
            'email'      => $order->getEmail(),
            'ipaddress' => $order->getIpAddress()??$_SERVER['REMOTE_ADDR'],
            'cvv2' => '',
            'credit_card_number' => '',
            'card_printed_name' => '',
            'expire_month' => '',
            'expire_year' => '',
            'first_name' => $address[0]['given_name'],
            'last_name'  => $address[0]['family_name'],
//            'redirect_success_url' => $success_url,
            'redirect_success_url' => $return_url,
            'redirect_fail_url' => $return_url,
            'redirect_url' => $return_url,
            'server_callback_url' => $notify_url,
        ];
        $data['control'] = $this->signPaymentRequest($data, $configuration['endpoint_id'], $configuration['control_key']);

        $action_url = $configuration['live_url'];
        if ($test_mode)
            $action_url = $configuration['sandbox_url'];

        $paynetApi = new PaynetApi();

        $response = $paynetApi->saleForm(
            $data,
            $action_url,
            $configuration['endpoint_id']
        );

        // Logging output
        $this->logger->debug(
            __FUNCTION__ . ' > saleForm - OUTPUT: ', [
            'order_id' => $orderId, 'status' => trim((string) ($response['status'] ?? ''))
        ]);

        // The customer is sent only to a https page with a host name
        $formUrl = (string) ($response['redirect-url'] ?? '');
        if ($formUrl !== '' && (strtolower((string) parse_url($formUrl, PHP_URL_SCHEME)) !== 'https'
            || (string) parse_url($formUrl, PHP_URL_HOST) === '')) {
            $this->logger->error('Order ' . $orderId . ': the payment form address of the gateway answer is not a https address');
            unset($response['redirect-url']);
        }

        $paynetOrderId = trim((string) ($response['paynet-order-id'] ?? ''));
        if (preg_match('/^[1-9][0-9]{0,18}$/', $paynetOrderId)) {
            // Every attempt is kept: the customer may pay in an older tab
            \Drupal::database()->insert('payneteasy_payments')
                ->fields(['merchant_order_id' => (int) $orderId, 'paynet_order_id' => $paynetOrderId]
                    + (\Drupal\commerce_payneteasypayment\Plugin\Commerce\PaymentGateway\PaynetPaymentOffsite::hasGatewayColumn() ? ['gateway_id' => \Drupal\commerce_payneteasypayment\Plugin\Commerce\PaymentGateway\PaynetPaymentOffsite::gatewayKey((string) $payment->getPaymentGatewayId())] : []))
                ->execute();
            // The form is opened again while it is in progress (see earlierAttemptStatus())
            if (!empty($response['redirect-url'])) {
                try {
                    $plugin->keepOpenForm($order, $paynetOrderId, (string) $response['redirect-url'], $amount, $due->getCurrencyCode());
                }
                catch (\Throwable $e) {
                    // The form is made: only its next opening makes a new one
                    $this->logger->error('Order ' . $orderId . ': the payment form was not kept for opening again: ' . $e->getMessage());
                }
            }
        }
        else {
            // Without the id of the form the payment could not be found later
            unset($response['redirect-url']);
        }

        return $response;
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