<?php

namespace Skills\TbiPaymentGateway\REST;

use Skills\TbiPaymentGateway\CallbackToken;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Status updates for TBI credit applications (tbi-bnpl, tbi-loan, tbi-loan-fixed).
 *
 * The payload is unsigned, so trust comes from the per-order token in the
 * statusURL (see CallbackToken). Only that route may complete a payment.
 *
 * The token-less route stays for applications registered before tokens were
 * added: it records the status as an unverified order note and changes nothing
 * else. Remove it once those applications have run out (TBI orders are held
 * for at most 15 days, see Orders).
 */
class BNPLCallback {
    /** Messages that mean the credit is approved and the contract signed. */
    private const PAID_MESSAGES = [ 'approved & signed', 'paid' ];

    public function __construct() {
        register_rest_route( 'tbi/v1', '/bnpl/callback/(?P<token>[a-f0-9]{64})', [
            'methods'             => [ 'GET', 'POST' ],
            'callback'            => [ $this, 'handle' ],
            'permission_callback' => [ $this, 'verify_token' ],
        ] );

        register_rest_route( 'tbi/v1', '/bnpl/callback', [
            'methods'             => [ 'GET', 'POST' ],
            'callback'            => [ $this, 'handle_unverified' ],
            'permission_callback' => '__return_true',
        ] );
    }

    public function verify_token( WP_REST_Request $request ): bool|WP_Error {
        $order_id = absint( $request->get_param( 'OrderId' ) );
        $token    = (string) $request->get_param( 'token' );

        if( CallbackToken::verify( $order_id, $token ) ) {
            return true;
        }

        $this->log( 'warning', 'Rejected callback with an invalid token', $request );

        return new WP_Error( 'tbi_invalid_token', 'Invalid token', [ 'status' => 403 ] );
    }

    public function handle( WP_REST_Request $request ) {
        $this->log( 'info', 'Callback', $request );

        $order   = wc_get_order( absint( $request->get_param( 'OrderId' ) ) );
        $message = $this->get_message( $request );

        if( empty( $order ) || $message === '' ) {
            return new WP_REST_Response( null, 400 );
        }

        $order->add_order_note(
            sprintf( 'Статус на кредитно известие: %s', $message )
        );

        if( in_array( $message, self::PAID_MESSAGES, true ) ) {
            $order->payment_complete();
        }

        return new WP_REST_Response( null, 204 );
    }

    public function handle_unverified( WP_REST_Request $request ) {
        $this->log( 'warning', 'Unverified callback (no token)', $request );

        $order   = wc_get_order( absint( $request->get_param( 'OrderId' ) ) );
        $message = $this->get_message( $request );

        if( empty( $order ) || $message === '' ) {
            return new WP_REST_Response( null, 400 );
        }

        // Only orders that went through a TBI credit application get a note,
        // so this route can't be used to write notes on arbitrary orders.
        if( ! $order->get_meta( '_tbi_bnpl_token' ) && ! $order->get_meta( '_tbi_loan_token' ) ) {
            return new WP_REST_Response( null, 204 );
        }

        $note = sprintf( 'Непотвърден статус на кредитно известие: %s', $message );

        if( in_array( $message, self::PAID_MESSAGES, true ) && $order->needs_payment() ) {
            $note .= ' — поръчката НЕ е маркирана като платена автоматично. Проверете статуса в портала на TBI.';
        }

        $order->add_order_note( $note );

        return new WP_REST_Response( null, 204 );
    }

    private function get_message( WP_REST_Request $request ): string {
        $message = $request->get_param( 'Message' );

        return is_string( $message ) ? sanitize_text_field( $message ) : '';
    }

    private function log( string $level, string $message, WP_REST_Request $request ): void {
        $params = $request->get_params();
        unset( $params['token'] );

        wc_get_logger()->log(
            $level,
            $message . ': ' . wp_json_encode( $params ),
            [ 'source' => 'tbi-bnpl-callback' ]
        );
    }
}
