<?php

namespace Skills\TbiPaymentGateway\Gateways;

trait HandlesPaymentFailure {
    /**
     * Logs why TBI couldn't start the payment and tells the customer to pick another method.
     */
    private function payment_failed( int $order_id, string $reason ): array {
        wc_get_logger()->error(
            sprintf( 'Order %1$d (%2$s): %3$s', $order_id, $this->id, $reason ),
            [ 'source' => 'tbi-payments' ]
        );

        wc_add_notice( 'Плащането през TBI не можа да бъде започнато. Моля, изберете друг начин на плащане.', 'error' );

        return [
            'result'   => 'failure',
            'redirect' => wc_get_checkout_url()
        ];
    }
}
