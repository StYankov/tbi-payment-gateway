<?php

namespace Skills\TbiPaymentGateway;

use Exception;
use Throwable;
use WC_Order;

class BNPLClient {
    private const PLANS_CACHE   = 'tbi_bnpl_installments';
    private const FAILURE_CACHE = 'tbi_bnpl_installments_failed';

    public string $resellerCode;
    public string $resellerKey;
    public string $encryptionKey;

    public function __construct( public array $settings ) {
        $this->resellerCode  = isset( $settings['reseller_code'] ) ? $settings['reseller_code'] : '';
        $this->resellerKey   = isset( $settings['reseller_key'] ) ? $settings['reseller_key'] : '';
        $this->encryptionKey = isset( $settings['encryption_key'] ) ? $settings['encryption_key'] : '';
    }

    /**
     * The instalment plans, or an empty list when TBI is down or sends something unusable.
     * Product pages and checkout call this, so a problem at TBI must never throw here.
     */
    public function get_installments( ?float $amount = null ): array {
        if( empty( $this->resellerCode ) || empty( $this->resellerKey ) ) {
            return [];
        }

        try {
            $plans = get_transient( self::PLANS_CACHE );

            if( ! is_array( $plans ) || empty( $plans ) ) {
                // TBI failed recently: don't make every visitor wait for another attempt.
                if( get_transient( self::FAILURE_CACHE ) ) {
                    return [];
                }

                $plans = $this->fetch_installments();

                set_transient( self::PLANS_CACHE, $plans, 4 * HOUR_IN_SECONDS );
            }

            if( ! $amount ) {
                return $plans;
            }

            return array_values( array_filter( $plans, fn( $item ) => $amount >= $item['amount_min'] ) );
        } catch( Throwable $e ) {
            set_transient( self::FAILURE_CACHE, 1, 5 * MINUTE_IN_SECONDS );

            wc_get_logger()->warning(
                'Instalment plans unavailable: ' . $e->getMessage(),
                [ 'source' => 'tbi-installments' ]
            );

            return [];
        }
    }

    /**
     * @throws Exception When TBI can't be reached or doesn't return a list of plans.
     */
    private function fetch_installments(): array {
        $response = wp_remote_get( $this->get_api_url() . sprintf( '/api/GetCalculations?reseller_code=%1$s&reseller_key=%2$s', $this->resellerCode, $this->resellerKey ) );

        if( is_wp_error( $response ) ) {
            throw new Exception( $response->get_error_message() );
        }

        $status = wp_remote_retrieve_response_code( $response );

        if( $status !== 200 ) {
            throw new Exception( sprintf( 'HTTP status %s', $status ) );
        }

        // A suspended or broken TBI host can answer 200 with an HTML page.
        $data = json_decode( wp_remote_retrieve_body( $response ), true );

        if( ! is_array( $data ) ) {
            throw new Exception( 'the response is not valid JSON' );
        }

        if( ! empty( $data['error'] ) ) {
            throw new Exception( 'TBI returned an error' );
        }

        $plans = array_values( array_filter( $data, [ self::class, 'is_valid_plan' ] ) );

        if( empty( $plans ) ) {
            throw new Exception( 'the response contains no plans' );
        }

        return $plans;
    }

    /**
     * Product pages and checkout calculate with these fields, so a plan without them can't be shown.
     */
    private static function is_valid_plan( mixed $plan ): bool {
        if( ! is_array( $plan ) ) {
            return false;
        }

        foreach( [ 'id', 'amount_min', 'period', 'installment_factor', 'total_due_factor' ] as $field ) {
            if( ! is_numeric( $plan[ $field ] ?? null ) ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{'order_id': int, 'token': string, 'url': string}
     */
    public function create_application( WC_Order $order, ?int $installment_id  = null ) {
        $order_items  = [];

        foreach( $order->get_items() as $order_item ) {
            /** @var \WC_Product $product */
            $product = $order_item->get_product();

            $order_items[] = [
                'name'  => $order_item->get_name(),
                'qty'   => absint( $order_item->get_quantity() ),
                'price' => round( floatval( $order_item->get_total() ) / $order_item->get_quantity(), 2 ),
                'sku'   => $product->get_id(),
                'category'  => 255,
                'imagelink' => get_the_post_thumbnail_url( $product->get_id() ),
            ];
        }

        if( floatval( $order->get_total_fees() ) !== 0 ) {
            $order_items[0]['price'] += $order->get_total_fees();
        }

        $order_data = [
            'orderid'            => $order->get_id(),
            'firstname'          => $order->get_billing_first_name(),
            'lastname'           => $order->get_billing_last_name(),
            'email'              => $order->get_billing_email(),
            'phone'              => $order->get_billing_phone(),
            'items'              => $order_items,
            'failRedirectURL'    => wc_get_checkout_url(),
            'successRedirectURL' => $order->get_checkout_order_received_url(),
            'statusURL'          => CallbackToken::status_url( $order->get_id() ),
            'currency'           => $order->get_currency()
        ];

        if( $installment_id !== null ) {
            $installment  = $this->get_installment( $installment_id );

            if( empty( $installment ) ) {
                throw new Exception( __( 'Installment plan not found', 'tbi-payment-gateway' ), 400 );
            }

            $order_data['period'] = $installment['period'];
            $order_data['promo']  = $installment['total_due_factor'] === 1;
        } else {
            $order_data['bnpl'] = 1;
        }

        $body = [
            'reseller_code' => $this->resellerCode,
            'reseller_key'  => $this->resellerKey,
            'data'          => Cryptor::Encrypt( json_encode( $order_data, JSON_UNESCAPED_UNICODE, JSON_UNESCAPED_SLASHES ), $this->encryptionKey )
        ];

        $response = wp_remote_post( $this->get_api_url() . '/api/RegisterApplication', [
            'body'        => json_encode( $body ),
            'headers'     => [
                'Content-Type' => 'application/json'
            ],
            'data_format' => 'body'
        ] );

        if( wp_remote_retrieve_response_code( $response ) !== 200 ) {
            throw new Exception( __( 'Loan application request failed', 'tbi-payment-gateway' ) );
        }

        $data = json_decode( wp_remote_retrieve_body( $response ), true );

        if( ! is_array( $data ) || ! isset( $data['error'] ) || $data['error'] !== 0 || empty( $data['token'] ) || empty( $data['url'] ) ) {
            throw new Exception( __( 'Loan application request failed', 'tbi-payment-gateway' ), 400 );
        }

        return $data;
    }

    public function get_installment( int $id ): ?array {
        foreach( $this->get_installments() as $installment ) {
            if( $installment['id'] === $id ) {
                return $installment;
            }
        }

        return null;
    }

    public function get_api_url() {
        return 'https://beta.tbibank.support';
    }

    public static function get_client( $type = 'bnpl' ) {
        $settings = get_option( sprintf( 'woocommerce_tbi-%s_settings', $type ), [] );

        return new self( $settings );
    }

    public function is_empty(): bool {
        return empty( $this->resellerCode ) || empty( $this->resellerKey ) || empty( $this->encryptionKey );
    }
}