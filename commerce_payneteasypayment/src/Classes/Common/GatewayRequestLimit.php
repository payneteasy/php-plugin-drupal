<?php

namespace Drupal\commerce_payneteasypayment\Classes\Common;

use Symfony\Component\HttpFoundation\Request;

/**
 * Limits the gateway status requests that anyone can cause through the public
 * return and callback addresses.
 *
 * A notification signed by the gateway is counted separately, per address and
 * order, with a limit of its own: the gateway may send several of them for one
 * order, and the customer holds a valid signature for his own order. Its fields
 * are never used, the status is asked from the gateway.
 */
class GatewayRequestLimit
{
    const FLOOD_EVENT  = 'commerce_payneteasypayment.status';
    const FLOOD_LIMIT  = 60;
    const SIGNED_EVENT = 'commerce_payneteasypayment.signed';
    const SIGNED_LIMIT = 30;
    const FORM_EVENT   = 'commerce_payneteasypayment.form';
    const FORM_LIMIT   = 30;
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
     * There is deliberately no per-order limit for unsigned requests: an order
     * number is easy to guess, and an outsider who used up a per-order counter
     * would stop the real customer's return from reaching the gateway. A signed
     * request cannot be made by an outsider, so it is counted per order.
     */
    public static function mayAskGateway(Request $request, bool $signed = FALSE, string $orderId = ''): bool
    {
        // A signed notification has a counter of its own
        $event = $signed ? self::SIGNED_EVENT : self::FLOOD_EVENT;
        $limit = $signed ? self::SIGNED_LIMIT : self::FLOOD_LIMIT;
        $flood = \Drupal::flood();
        // A signed notification is counted per address and order: the customer holds a
        // valid signature for his own order, and a shop is not limited as a whole
        $byClient = 'ip:' . $request->getClientIp() . ($signed && $orderId !== '' ? ':order:' . $orderId : '');
        if (!$flood->isAllowed($event, $limit, self::FLOOD_WINDOW, $byClient)) {
            return FALSE;
        }
        $flood->register($event, self::FLOOD_WINDOW, $byClient);
        return TRUE;
    }

    /**
     * Counts a payment form built for the client address: every form is a new
     * sale in the gateway account. FALSE when the address has used up its limit.
     */
    public static function mayBuildForm(Request $request, string $orderId): bool
    {
        $flood = \Drupal::flood();
        // Per address and order: a shop behind one address is not limited as a whole
        $byClient = 'ip:' . $request->getClientIp() . ':order:' . $orderId;
        if (!$flood->isAllowed(self::FORM_EVENT, self::FORM_LIMIT, self::FLOOD_WINDOW, $byClient)) {
            return FALSE;
        }
        $flood->register(self::FORM_EVENT, self::FLOOD_WINDOW, $byClient);
        return TRUE;
    }
}
