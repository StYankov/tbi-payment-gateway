<?php

namespace Skills\TbiPaymentGateway;

use WC_Order;
use WP_Error;

class TBIClient {
    public const ERROR_NOT_FOUND = '6';
    public const STATUS_PAID     = 2;

    /** Registered, authorised, in 3-D Secure, or waiting for the payment to finish. */
    public const STATUSES_OPEN = [ 0, 1, 5, 7 ];

    public function __construct( protected string $api_user, protected string $api_password ) { }

    /**
     * @return array{'orderId': string, 'formUrl': string}|null
     */
    public function create_order( WC_Order $order, string $order_number ): ?array {
        $api_url = $this->get_api_url();

        $data = [
            'userName'           => $this->api_user,
            'password'           => $this->api_password,
            'currency'           => $order->get_currency() === 'BGN' ? '975' : '978',
            'language'           => 'en',
            'amount'             => $this->get_amount( $order ),
            'orderNumber'        => $order_number,
            'email'              => $order->get_billing_email(),
            'returnUrl'          => $order->get_checkout_order_received_url(),
            'failUrl'            => wc_get_checkout_url(),
            'dynamicCallbackUrl' => rest_url( 'tbi/v1/callback' ),
        ];

        $response = wp_remote_post( $api_url . 'rest/register.do', [
            'body'    => http_build_query( $data ),
            'headers' => [
                'Content-Type' => 'application/x-www-form-urlencoded',
            ]
        ] );

        if ( is_wp_error( $response ) ) {
            return null;
        }

        $data = json_decode( wp_remote_retrieve_body( $response ), true );

        return is_array( $data ) ? $data : null;
    }

    /**
     * The order total in cents. Rounded, because 64.35 * 100 is 6434.99... and would lose a cent.
     */
    public function get_amount( WC_Order $order ): int {
        return (int) round( $order->get_total() * 100 );
    }

    /**
     * @param array $status A reply from get_order_status().
     * @return string TBI's own ID for the payment, or an empty string.
     */
    public function get_md_order( array $status ): string {
        foreach( $status['attributes'] ?? [] as $attribute ) {
            if( ( $attribute['name'] ?? '' ) === 'mdOrder' ) {
                return (string) ( $attribute['value'] ?? '' );
            }
        }

        return '';
    }

    public function get_order_status( $order_number ): array|WP_Error {
        $api_url = $this->get_api_url();

        $data = [
            'userName'    => $this->api_user,
            'password'    => $this->api_password,
            'orderNumber' => $order_number,
        ];

        $response = wp_remote_post( $api_url . 'rest/getOrderStatusExtended.do', [
            'body' => http_build_query( $data ),
            'headers' => [
                'Content-Type' => 'application/x-www-form-urlencoded',
            ]
        ] );

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        $data = json_decode( wp_remote_retrieve_body( $response ), true );

        return is_array( $data ) ? $data : new WP_Error( 'tbi_invalid_response', 'TBI did not return valid JSON' );
    }

    public function get_api_url() {
        $test_mode = TBISettings::get_option( 'test_mode', 'yes' );

        return $test_mode === 'yes' ? ' https://ecomadmuat.tbibank.bg/payment/' : 'https://ecomadm.tbibank.bg/payment/';
    }

    public static function get_client() {
        $settings = get_option( 'woocommerce_tbi_settings', [] );

        $api_user = $settings['api_user'] ?? '';
        $api_password = $settings['api_password'] ?? '';

        return new self( $api_user, $api_password );
    }
}