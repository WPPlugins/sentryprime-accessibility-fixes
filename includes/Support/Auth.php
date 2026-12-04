<?php

namespace SentryPrime\Fixes\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Auth {

	/**
	 * @param \WP_REST_Request $request
	 * @return bool|\WP_Error
	 */
	public static function verify( $request ) {
		$header = $request->get_header( 'authorization' );
		if ( ! $header ) {
			$header = $request->get_header( 'Authorization' );
		}

		if ( $header && preg_match( '/Bearer\s+(\S+)/i', $header, $m ) ) {
			$key  = $m[1];
			$keys = Options::get( 'sentryprime_api_keys', 'afe_api_keys', array() );
			if ( is_array( $keys ) ) {
				foreach ( $keys as $row ) {
					if ( ! empty( $row['key'] ) && hash_equals( (string) $row['key'], $key ) ) {
						return true;
					}
				}
			}
		}

		if ( $header && preg_match( '/Basic\s+(\S+)/i', $header, $m ) ) {
			$decoded = base64_decode( $m[1] );
			if ( is_string( $decoded ) && strpos( $decoded, ':' ) !== false ) {
				list( $user, $pass ) = explode( ':', $decoded, 2 );
				$wp_user = wp_authenticate_application_password( null, $user, $pass );
				if ( $wp_user instanceof \WP_User && user_can( $wp_user, 'manage_options' ) ) {
					return true;
				}
			}
		}

		if ( is_user_logged_in() && current_user_can( 'manage_options' ) ) {
			return true;
		}

		return new \WP_Error( 'rest_forbidden', 'Invalid API credentials', array( 'status' => 401 ) );
	}
}
