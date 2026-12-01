<?php

namespace Drupal\commerce_payneteasypayment\Plugin\Commerce\PaymentGateway;

use Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\OnsitePaymentGatewayInterface;
use Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\SupportsRefundsInterface;

/**
 * Provides the interface for the commerce_payneteasypayment payment gateway.
 *
 * The OnsitePaymentGatewayInterface is the base interface which all on-site
 * gateways implement. The other interfaces signal which additional capabilities
 * the gateway has. The gateway plugin is free to expose additional methods,
 * which would be defined below.
 *
 * The gateway sends a sale (the card is charged at once), so it has no
 * authorizations: there is nothing to capture or void.
 */
interface OnsiteInterface extends OnsitePaymentGatewayInterface, SupportsRefundsInterface
{

}
