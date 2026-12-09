<?php

namespace Skills\TbiPaymentGateway;

/**
 * TBI's credit callbacks carry no signature, so each application's statusURL
 * holds a per-order HMAC token instead. Only TBI (which receives the URL when
 * the application is registered) and this site know it.
 */
class CallbackToken {
    private const OPTION = 'tbi_callback_secret';

    public static function status_url( int $order_id ): string {
        return rest_url( sprintf( 'tbi/v1/bnpl/callback/%s', self::for_order( $order_id ) ) );
    }

    public static function for_order( int $order_id ): string {
        return hash_hmac( 'sha256', 'tbi-bnpl-callback|' . $order_id, self::secret() );
    }

    public static function verify( int $order_id, string $token ): bool {
        if( $order_id <= 0 || $token === '' ) {
            return false;
        }

        return hash_equals( self::for_order( $order_id ), $token );
    }

    private static function secret(): string {
        $secret = get_option( self::OPTION );

        if( is_string( $secret ) && strlen( $secret ) >= 64 ) {
            return $secret;
        }

        $secret = bin2hex( random_bytes( 32 ) );

        // add_option() does nothing if another request created the secret first.
        add_option( self::OPTION, $secret, '', false );

        return (string) get_option( self::OPTION );
    }
}
