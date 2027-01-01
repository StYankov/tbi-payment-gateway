<?php

namespace Skills\TbiPaymentGateway\Gateways;

use Exception;
use Skills\TbiPaymentGateway\TBIClient;
use Skills\TbiPaymentGateway\TBIOrderNumber;
use Throwable;
use WC_Order;
use WC_Payment_Gateway;

class TBIPaymentGateway extends WC_Payment_Gateway {
    use HandlesPaymentFailure;

    public function __construct() {
        $this->id                 = 'tbi';
        $this->method_title       = __( 'TBI Payment', 'tbi-payment-gateway' );
        $this->method_description = __('Accept payments through TBI Bank.', 'tbi-payment-gateway');   
        $this->has_fields         = true;

        $this->init_form_fields();
        $this->init_settings();

        $this->title       = $this->get_option( 'title' );
        $this->description = $this->get_option( 'description' );
        $this->enabled     = $this->get_option( 'enabled' );

        add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, [ $this, 'process_admin_options' ] );
    }

    public function init_form_fields() {
        $this->form_fields = [
            'enabled' => [
                'title'       => __( 'Enable/Disable', 'tbi-payment-gateway' ),
                'type'        => 'checkbox',
                'label'       => __( 'Enable TBI Payment Gateway', 'tbi-payment-gateway' ),
                'default'     => 'no',
            ],
            'title' => [
                'title'       => __('Title', 'tbi-payment-gateway'),
                'type'        => 'text',
                'description' => __( 'This controls the title shown during checkout.', 'tbi-payment-gateway' ),
                'default'     => __( 'TBI Payment', 'tbi-payment-gateway' ),
                'desc_tip'    => true,
            ],
            'description' => [
                'title'       => __( 'Description', 'tbi-payment-gateway'),
                'type'        => 'textarea',
                'description' => __( 'This controls the description shown during checkout.', 'tbi-payment-gateway' ),
                'default'     => __( 'Pay securely through TBI Bank.', 'tbi-payment-gateway' ),
            ],
            'test_mode'  => [
                'title'       => __( 'Test Mode', 'tbi-payment-gateway' ),
                'type'        => 'checkbox',
                'label'       => __( 'Enable Test Mode', 'tbi-payment-gateway' ),
                'default'     => 'yes',
            ],
            'api_user'   => [
                'title'       => __( 'API User', 'tbi-payment-gateway' ),
                'type'        => 'text',
                'description' => __( 'This is the API user provided by TBI Bank.', 'tbi-payment-gateway' ),
                'default'     => '',
                'desc_tip'    => true,
            ],
            'api_password' => [
                'title'       => __( 'API Password', 'tbi-payment-gateway' ),
                'type'        => 'password',
                'description' => __( 'This is the API password provided by TBI Bank.', 'tbi-payment-gateway' ),
                'default'     => '',
                'desc_tip'    => true,
            ],
            'sign_key' => [
                'title'       => __( 'Sign Key', 'tbi-payment-gateway' ),
                'type'        => 'password',
                'description' => __( 'This is the sign key from TBI Bank merchant settings.', 'tbi-payment-gateway' ),
                'default'     => '',
                'desc_tip'    => true,
            ],
            'callback_url' => [
                'title'       => __( 'Callback URL', 'tbi-payment-gateway' ),
                'type'        => 'text',
                'description' => __( 'This is the URL where TBI Bank will send the payment status.', 'tbi-payment-gateway' ),
                'default'     => rest_url( 'tbi/v1/callback' ),
                'desc_tip'    => true,
                'custom_attributes' => [
                    'readonly' => 'readonly',
                ],
            ],
        ];
    }

    public function process_payment( $order_id ) {
        $order  = wc_get_order( $order_id );
        $client = new TBIClient( $this->get_option( 'api_user' ), $this->get_option( 'api_password' ) );

        try {
            return $this->resume_last_attempt( $order, $client ) ?? $this->start_attempt( $order, $client );
        } catch( Throwable $e ) {
            return $this->payment_failed( $order_id, $e->getMessage() );
        }
    }

    /**
     * Asks TBI what happened to the previous attempt, so the customer can't be charged twice.
     *
     * @return array|null Null when a new attempt is needed.
     */
    private function resume_last_attempt( WC_Order $order, TBIClient $client ): ?array {
        $attempt = $this->get_last_attempt( $order );

        if( $attempt === 0 ) {
            return null;
        }

        $status = $client->get_order_status( TBIOrderNumber::for_attempt( $order->get_id(), $attempt ) );

        if( is_wp_error( $status ) ) {
            throw new Exception( 'could not check the previous attempt: ' . $status->get_error_message() );
        }

        $error = (string) ( $status['errorCode'] ?? '' );

        if( $error !== '0' && $error !== TBIClient::ERROR_NOT_FOUND ) {
            throw new Exception( sprintf( 'could not check the previous attempt, error %1$s: %2$s', $error, $status['errorMessage'] ?? '-' ) );
        }

        $state = isset( $status['orderStatus'] ) ? (int) $status['orderStatus'] : null;

        if( $state === TBIClient::STATUS_PAID ) {
            $order->payment_complete( $client->get_md_order( $status ) );

            return [
                'result'   => 'success',
                'redirect' => $order->get_checkout_order_received_url()
            ];
        }

        $form_url = $order->get_meta( '_tbi_form_url' );
        $is_open  = in_array( $state, TBIClient::STATUSES_OPEN, true );

        // The last payment page still works: send the customer back to it instead of opening a second one.
        if( $is_open && $form_url && (int) ( $status['amount'] ?? 0 ) === $client->get_amount( $order ) ) {
            return [
                'result'   => 'success',
                'redirect' => $form_url
            ];
        }

        return null;
    }

    private function start_attempt( WC_Order $order, TBIClient $client ): array {
        $attempt = $this->get_last_attempt( $order ) + 1;

        // Saved before the request: if TBI's reply gets lost, this number is still used up.
        $order->update_meta_data( '_tbi_attempt', $attempt );
        $order->delete_meta_data( '_tbi_form_url' );
        $order->save_meta_data();

        $response = $client->create_order( $order, TBIOrderNumber::for_attempt( $order->get_id(), $attempt ) );

        if( empty( $response ) ) {
            throw new Exception( 'no usable response from TBI' );
        }

        error_log( json_encode( $response, JSON_PRETTY_PRINT ) );

        // Without a payment page there is nowhere to send the customer, so this is not a success.
        if( empty( $response['formUrl'] ) ) {
            throw new Exception( sprintf(
                'no payment page, error %1$s: %2$s',
                $response['errorCode'] ?? '-',
                $response['errorMessage'] ?? '-'
            ) );
        }

        $order->update_meta_data( '_tbi_form_url', $response['formUrl'] );

        if( ! empty( $response['orderId'] ) ) {
            $order->update_meta_data( '_tbi_order_id', $response['orderId'] );
        }

        $order->save_meta_data();

        return [
            'result'   => 'success',
            'redirect' => $response['formUrl']
        ];
    }

    private function get_last_attempt( WC_Order $order ): int {
        $attempt = absint( $order->get_meta( '_tbi_attempt' ) );

        // Orders from before attempts were counted have a TBI order ID only.
        return $attempt === 0 && $order->get_meta( '_tbi_order_id' ) ? 1 : $attempt;
    }
}
