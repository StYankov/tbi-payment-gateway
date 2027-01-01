<?php

namespace Skills\TbiPaymentGateway;

/**
 * The order number TBI sees for card payments. TBI refuses a number it has already
 * seen, so every attempt after the first gets a suffix: 12345, 12345-2, 12345-3.
 */
class TBIOrderNumber {
    public static function for_attempt( int $order_id, int $attempt ): string {
        return $attempt > 1 ? sprintf( '%d-%d', $order_id, $attempt ) : (string) $order_id;
    }

    /**
     * @return int The WooCommerce order ID, or 0 when the number isn't one of ours.
     */
    public static function order_id( string $order_number ): int {
        return preg_match( '/^(\d+)(-\d+)?$/D', $order_number, $matches ) ? (int) $matches[1] : 0;
    }
}
