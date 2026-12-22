<?php

namespace WHMCS\Module\Registrar\Arabyhost;

/**
 * Buys a name, a transfer or a renewal once, whatever happens to the call.
 *
 * Each purchase carries a request_id. The API answers the same id with the same order, so a call that timed out
 * can be run again from WHMCS without buying or charging twice. An order that failed (its charge was given back)
 * is tried again under the next id.
 */
class Order
{
    const ATTEMPTS = 9;

    /** @param  callable  $current  told an order that was placed before this call: true when it is the one being asked for */
    public static function place(ApiClient $api, $path, array $body, $seed, $current)
    {
        for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
            $body['request_id'] = 'whmcs-'.substr(sha1($seed), 0, 32).'-'.$attempt;
            try {
                $placed = $api->post($path, $body);
            } catch (ApiException $e) {
                if ($e->reason === 'order_failed') {
                    continue;
                }
                throw $e;
            }
            $order = $placed['order'];
            if (self::isOld($order) && ! call_user_func($current, $placed)) {
                continue;
            }
            if ($order['status'] === 'pending') {
                throw new ApiException('pending', 'The registry has not answered yet. The order is checked by itself within about 20 minutes: run this again then. The name is never bought or charged twice.');
            }

            return $placed;
        }

        throw new ApiException('order_failed', 'This order failed several times and every charge was given back. Look at the last error in the module log, or ask ArabyHost support.');
    }

    /** Placed by an earlier call, not this one. */
    private static function isOld(array $order)
    {
        $at = isset($order['created_at']) ? strtotime($order['created_at']) : false;

        return $at !== false && $at < time() - 300;
    }
}
