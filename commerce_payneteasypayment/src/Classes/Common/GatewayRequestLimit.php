<?php

namespace Drupal\commerce_payneteasypayment\Classes\Common;

use Symfony\Component\HttpFoundation\Request;

/**
 * Signature check and request windows of the public result addresses.
 *
 * Requests that are neither signed by the gateway nor made by the customer of
 * the order are answered before anything is read or written, so they are not
 * counted at all. Two short windows remain:
 *  - a signed notification (the same control value) is processed at most once
 *    in NOTICE_WINDOW seconds; a repeat inside the window is answered 503;
 *  - the requests of the customer of the order ask the gateway for the status
 *    at most once per order in OWNER_WINDOW seconds.
 * The start of a payment form keeps its own limit per address and order.
 */
class GatewayRequestLimit
{
    const NOTICE_EVENT  = 'commerce_payneteasypayment.notice';
    const NOTICE_WINDOW = 3;
    const OWNER_EVENT   = 'commerce_payneteasypayment.owner';
    const OWNER_WINDOW  = 3;
    const FORM_EVENT    = 'commerce_payneteasypayment.form';
    const FORM_LIMIT    = 30;
    const FLOOD_WINDOW  = 600;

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
     * For a signed notification: FALSE when the same notification (the same
     * control value) has been taken within the last NOTICE_WINDOW seconds.
     * The gateway then sends it again later.
     */
    public static function isFirstNotice(Request $request): bool
    {
        $control = $request->get('control');
        $control = is_scalar($control) ? strtolower(trim((string) $control)) : '';
        $flood = \Drupal::flood();
        $id = 'control:' . $control;
        if (!$flood->isAllowed(self::NOTICE_EVENT, 1, self::NOTICE_WINDOW, $id)) {
            return FALSE;
        }
        $flood->register(self::NOTICE_EVENT, self::NOTICE_WINDOW, $id);
        return TRUE;
    }

    /**
     * For a request of the customer of the order: FALSE when the gateway has been
     * asked about the order for the customer within the last OWNER_WINDOW
     * seconds. Called only right before a gateway request.
     */
    public static function mayOwnerAsk(string $orderId): bool
    {
        $flood = \Drupal::flood();
        $id = 'order:' . $orderId;
        if (!$flood->isAllowed(self::OWNER_EVENT, 1, self::OWNER_WINDOW, $id)) {
            return FALSE;
        }
        $flood->register(self::OWNER_EVENT, self::OWNER_WINDOW, $id);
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

    /**
     * The return token of the order: the first 32 hex characters of
     * HMAC-SHA256("return:" + order number) with the control key of the gateway.
     * Nothing is stored. An empty string without a control key.
     */
    public static function returnToken(string $orderId, string $controlKey): string
    {
        if ($controlKey === '' || $orderId === '') {
            return '';
        }
        return substr(hash_hmac('sha256', 'return:' . $orderId, $controlKey), 0, 32);
    }

    /**
     * TRUE if $token is the return token of the order for one of the control keys.
     */
    public static function isReturnToken($token, string $orderId, array $controlKeys): bool
    {
        $token = is_scalar($token) ? strtolower(trim((string) $token)) : '';
        if (strlen($token) !== 32) {
            return FALSE;
        }
        foreach ($controlKeys as $controlKey) {
            $expected = self::returnToken($orderId, (string) $controlKey);
            if ($expected !== '' && hash_equals($expected, $token)) {
                return TRUE;
            }
        }
        return FALSE;
    }

    /**
     * An absolute address of a customer route of the module for the order, with
     * the return token of the gateway whose control key is given.
     */
    public static function customerUrl(string $route, string $orderId, string $controlKey, array $query = []): string
    {
        $token = self::returnToken($orderId, $controlKey);
        if ($token !== '') {
            $query['rt'] = $token;
        }
        return self::moduleUrl($route, $orderId, $query);
    }

    /**
     * The paths of the routes of the module that take an order number.
     */
    const ROUTE_PATHS = [
        'commerce_payneteasypayment.return' => '/payneteasy/return/',
        'commerce_payneteasypayment.three_d_secure' => '/payneteasy/3ds/',
    ];

    /**
     * An absolute address of a route of the module for the order, with $query.
     *
     * Built from the path, not from the route parameters: until the routes are
     * rebuilt after an update, the stored router still names the order parameter
     * "commerce_order" (now "order_id"), and the address must work with both.
     * The path is still matched to its route, so the language prefix and the
     * other outbound processing stay as for a route address.
     */
    public static function moduleUrl(string $route, string $orderId, array $query = []): string
    {
        if (!isset(self::ROUTE_PATHS[$route])) {
            throw new \InvalidArgumentException('Unknown route ' . $route);
        }
        return \Drupal\Core\Url::fromUri('internal:' . self::ROUTE_PATHS[$route] . $orderId, ['absolute' => TRUE, 'query' => $query])->toString();
    }
}
