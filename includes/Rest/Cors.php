<?php

namespace SentryPrime\Fixes\Rest;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * CORS for SentryPrime browser / backend calls (mirrors legacy plugin behavior).
 */
class Cors {

	public function register() {
		add_action( 'init', array( $this, 'handle_preflight' ), 1 );
		add_action( 'rest_api_init', array( $this, 'add_cors_headers' ) );
	}

	public function handle_preflight() {
		$method = isset( $_SERVER['REQUEST_METHOD'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) )
			: '';
		if ( $method !== 'OPTIONS' ) {
			return;
		}
		$uri = isset( $_SERVER['REQUEST_URI'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) )
			: '';
		if ( strpos( $uri, '/wp-json/' ) === false && strpos( $uri, 'rest_route=' ) === false ) {
			return;
		}
		$route = isset( $_GET['rest_route'] ) ? sanitize_text_field( wp_unslash( $_GET['rest_route'] ) ) : '';
		$hay   = $uri . ' ' . $route;
		if ( strpos( $hay, 'ada-scanner' ) === false && strpos( $hay, 'sentryprime-accessibility-fixes' ) === false ) {
			return;
		}
		$this->send_headers();
		header( 'Access-Control-Max-Age: 86400' );
		status_header( 200 );
		exit;
	}

	public function add_cors_headers() {
		remove_filter( 'rest_pre_serve_request', 'rest_send_cors_headers' );

		add_filter(
			'rest_pre_serve_request',
			function ( $value ) {
				$this->send_headers();
				header( 'Access-Control-Max-Age: 86400' );
				return $value;
			}
		);
	}

	private function send_headers() {
		$origin          = get_http_origin();
		$allowed_origins = $this->allowed_origins();
		$allow_origin    = '*';

		if ( ! empty( $origin ) && in_array( $origin, $allowed_origins, true ) ) {
			$allow_origin = $origin;
		} elseif ( in_array( '*', $allowed_origins, true ) ) {
			$allow_origin = '*';
		}

		header( 'Access-Control-Allow-Origin: ' . $allow_origin );
		header( 'Access-Control-Allow-Methods: GET, POST, OPTIONS, DELETE, PUT, PATCH' );
		header( 'Access-Control-Allow-Headers: Authorization, Content-Type, X-Requested-With, X-WP-Nonce' );
		if ( $allow_origin !== '*' ) {
			header( 'Access-Control-Allow-Credentials: true' );
		}
	}

	/**
	 * @return string[]
	 */
	private function allowed_origins() {
		$defaults = array( '*' );
		$saved    = \SentryPrime\Fixes\Support\Options::get( 'sentryprime_allowed_origins', 'afe_allowed_origins', array() );
		if ( ! is_array( $saved ) || empty( $saved ) ) {
			return $defaults;
		}
		return array_values( array_unique( array_merge( $defaults, $saved ) ) );
	}
}
