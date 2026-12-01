<?php

namespace Drupal\commerce_payneteasypayment\Classes\Common;

use Symfony\Component\HttpFoundation\Request;

/**
 * Limits the gateway status requests that anyone can cause through the public
 * return and callback addresses.
 *
 * A notification signed by the gateway is not limited: the gateway may send
 * many of them from one address. Its fields are still not used, the status is
 * asked from the gateway.
 */
class GatewayRequestLimit
{
    const FLOOD_EVENT  = 'commerce_payneteasypayment.status';
    const FLOOD_LIMIT  = 60;
    const FLOOD_WINDOW = 600;

    /**
     * TRUE if the request carries a valid gateway signature for this order:
     * control = sha1(status + orderid + client_orderid + control key).
     */
    public static function isSignedByGateway(Request $request, string $orderId, string $controlKey): bool
    {
        $field = function (string $name) use ($request): string {
            $value = $request->get($name);
            return is_scalar($value) ? trim((string) $value) : '';
        };

        $clientOrderId = $field('client_orderid') !== '' ? $field('client_orderid') : $field('merchant_order');
        $control = $field('control');
        if ($controlKey === '' || $control === '' || $field('status') === '' || $field('orderid') === ''
            || $clientOrderId !== $orderId) {
            return FALSE;
        }

        return hash_equals(sha1($field('status') . $field('orderid') . $clientOrderId . $controlKey), strtolower($control));
    }

    /**
     * Counts a gateway request caused by the client address; FALSE when the
     * address has used up its limit.
     *
     * There is deliberately no per-order limit: an order number is easy to
     * guess, and an outsider who used up a per-order counter would stop the
     * real customer's return from reaching the gateway.
     */
    public static function mayAskGateway(Request $request): bool
    {
        $flood = \Drupal::flood();
        $byClient = 'ip:' . $request->getClientIp();
        if (!$flood->isAllowed(self::FLOOD_EVENT, self::FLOOD_LIMIT, self::FLOOD_WINDOW, $byClient)) {
            return FALSE;
        }
        $flood->register(self::FLOOD_EVENT, self::FLOOD_WINDOW, $byClient);
        return TRUE;
    }
}
