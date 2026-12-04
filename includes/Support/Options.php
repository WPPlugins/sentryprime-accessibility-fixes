<?php

namespace SentryPrime\Fixes\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads the current option key, and copies an older key forward once.
 */
class Options {

	/**
	 * @param string $key
	 * @param string $legacy_key
	 * @param mixed  $default
	 * @return mixed
	 */
	public static function get( $key, $legacy_key = '', $default = false ) {
		$candidates = array( $key );
		if ( is_string( $key ) && strpos( $key, 'sentryprime_' ) === 0 ) {
			$suffix       = substr( $key, strlen( 'sentryprime_' ) );
			$candidates[] = 'spafd_' . $suffix;
			$candidates[] = 'afe_' . $suffix;
		}
		if ( is_string( $legacy_key ) && $legacy_key !== '' ) {
			$candidates[] = $legacy_key;
		}
		$candidates = array_values( array_unique( $candidates ) );
		$missing    = "\0sentryprime_missing";
		foreach ( $candidates as $candidate ) {
			$value = get_option( $candidate, $missing );
			if ( $missing === $value ) {
				continue;
			}
			if ( $candidate !== $key ) {
				update_option( $key, $value, false );
			}
			return $value;
		}
		return $default;
	}

	/**
	 * @param string $key
	 * @param mixed  $value
	 */
	public static function update( $key, $value ) {
		update_option( $key, $value, false );
	}
}
