<?php

namespace SentryPrime\Fixes\Rest;

use SentryPrime\Fixes\Domain\ApplyEngine;
use SentryPrime\Fixes\Domain\FixStore;
use SentryPrime\Fixes\Domain\PageResolver;
use SentryPrime\Fixes\Support\Auth;
use SentryPrime\Fixes\Support\RequestAudit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RestRegistrar {

	public function register() {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	public function routes() {
		// ada-scanner/v1 first — same paths SentryPrime already calls.
		$namespaces = array(
			SENTRYPRIME_REST_NAMESPACE,
			SENTRYPRIME_REST_NAMESPACE_CURRENT,
		);
		foreach ( $namespaces as $ns ) {
			$this->register_namespace( $ns );
		}
	}

	/**
	 * @param string $ns
	 */
	private function register_namespace( $ns ) {
		register_rest_route(
			$ns,
			'/test-connection',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'test_connection' ),
				'permission_callback' => array( Auth::class, 'verify' ),
			)
		);

		register_rest_route(
			$ns,
			'/resolve-page',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'resolve_page' ),
				'permission_callback' => array( Auth::class, 'verify' ),
				'args'                => array(
					'page_url' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/pages',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'pages' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			$ns,
			'/site-info',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'site_info' ),
				'permission_callback' => array( Auth::class, 'verify' ),
			)
		);

		register_rest_route(
			$ns,
			'/applied-fixes/(?P<page_id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'applied_fixes' ),
				'permission_callback' => array( Auth::class, 'verify' ),
			)
		);

		register_rest_route(
			$ns,
			'/apply-fixes',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'apply_fixes' ),
				'permission_callback' => array( Auth::class, 'verify' ),
			)
		);

		register_rest_route(
			$ns,
			'/rollback-fixes',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'rollback_fixes' ),
				'permission_callback' => array( Auth::class, 'verify' ),
			)
		);

		// Legacy SP parity stubs (scan runs on SP side; these avoid 404s).
		register_rest_route(
			$ns,
			'/scan',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'scan_stub' ),
				'permission_callback' => array( Auth::class, 'verify' ),
			)
		);
		register_rest_route(
			$ns,
			'/scan-history',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'scan_history_stub' ),
				'permission_callback' => array( Auth::class, 'verify' ),
			)
		);
		register_rest_route(
			$ns,
			'/register-violations',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'register_violations' ),
				'permission_callback' => array( Auth::class, 'verify' ),
			)
		);
		register_rest_route(
			$ns,
			'/violations',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_violations' ),
				'permission_callback' => array( Auth::class, 'verify' ),
			)
		);
	}

	public function test_connection( \WP_REST_Request $request ) {
		$body = array(
			'success'        => true,
			'message'        => 'Connection successful',
			'plugin'         => 'sentryprime-accessibility-fixes',
			'plugin_slug'    => 'sentryprime-accessibility-fixes',
			'plugin_version' => SENTRYPRIME_VERSION,
			'site_url'       => get_site_url(),
			'timestamp'      => current_time( 'mysql' ),
			'rest_aliases'   => array(
				SENTRYPRIME_REST_NAMESPACE,
				SENTRYPRIME_REST_NAMESPACE_CURRENT,
			),
		);
		RequestAudit::log_simple( 'test-connection', array(), $body, true );
		return rest_ensure_response( $body );
	}

	public function resolve_page( \WP_REST_Request $request ) {
		$page_url = $request->get_param( 'page_url' );
		$page_id  = ( new PageResolver() )->resolve( $page_url );
		$payload  = array( 'page_url' => $page_url );
		if ( ! $page_id ) {
			$err = new \WP_Error( 'invalid_page_url', 'Could not find page with URL: ' . $page_url, array( 'status' => 404 ) );
			RequestAudit::log_simple( 'resolve-page', $payload, array(), false, $err->get_error_message() );
			return $err;
		}
		$posts_page_id = (int) get_option( 'page_for_posts' );
		$front_page_id = (int) get_option( 'page_on_front' );
		$body          = array(
			'success'       => true,
			'page_id'       => $page_id,
			'page_url'      => $page_url,
			'permalink'     => get_permalink( $page_id ),
			'title'         => get_the_title( $page_id ),
			'post_type'     => get_post_type( $page_id ),
			'page_builder'  => \SentryPrime\Fixes\Support\PageBuilder::detect( $page_id ),
			'is_posts_page' => ( $page_id === $posts_page_id ),
			'is_front_page' => ( $page_id === $front_page_id ),
		);
		RequestAudit::log_simple( 'resolve-page', $payload, $body, true );
		return rest_ensure_response( $body );
	}

	public function pages() {
		$query = new \WP_Query(
			array(
				'post_type'              => array( 'page', 'post' ),
				'post_status'            => 'publish',
				'posts_per_page'         => 500,
				'orderby'                => 'title',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		$out = array();
		foreach ( $query->posts as $page ) {
			$out[] = array(
				'id'           => $page->ID,
				'title'        => $page->post_title,
				'url'          => get_permalink( $page->ID ),
				'modified'     => $page->post_modified,
				'has_fixes'    => (bool) get_post_meta( $page->ID, FixStore::META_KEY, true ),
				'page_builder' => \SentryPrime\Fixes\Support\PageBuilder::detect( $page ),
			);
		}
		$body = array(
			'success' => true,
			'pages'   => $out,
			'total'   => count( $out ),
		);
		RequestAudit::log_simple( 'pages', array(), array( 'total' => count( $out ) ), true );
		$response = rest_ensure_response( $body );
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		$response->header( 'Pragma', 'no-cache' );
		return $response;
	}

	public function site_info() {
		$body = array(
			'success'        => true,
			'site_url'       => get_site_url(),
			'home_url'       => home_url(),
			'plugin'         => 'sentryprime-accessibility-fixes',
			'plugin_slug'    => 'sentryprime-accessibility-fixes',
			'plugin_version' => SENTRYPRIME_VERSION,
			'wordpress'      => get_bloginfo( 'version' ),
			'php'            => PHP_VERSION,
			'timestamp'      => current_time( 'mysql' ),
		);
		RequestAudit::log_simple( 'site-info', array(), $body, true );
		return rest_ensure_response( $body );
	}

	public function applied_fixes( \WP_REST_Request $request ) {
		$page_id = (int) $request->get_param( 'page_id' );
		$store   = ( new FixStore() )->get( $page_id );
		$body    = array(
			'success'       => true,
			'page_id'       => $page_id,
			'store_version' => $store['version'],
			'ops_count'     => count( $store['ops'] ),
			'ops'           => $store['ops'],
			'runtime'       => ( new FixStore() )->is_runtime_enabled( $page_id ),
		);
		RequestAudit::log_simple( 'applied-fixes', array( 'page_id' => $page_id ), $body, true );
		return rest_ensure_response( $body );
	}

	public function apply_fixes( \WP_REST_Request $request ) {
		$page_url   = $request->get_param( 'page_url' );
		$fixes      = $request->get_param( 'fixes' );
		$unresolved = $request->get_param( 'unresolved' );
		if ( ! is_array( $unresolved ) ) {
			$unresolved = array();
		}
		$payload = array(
			'page_url'          => $page_url,
			'fixes'             => is_array( $fixes ) ? $fixes : array(),
			'unresolved_count'  => count( $unresolved ),
		);
		$request_id = RequestAudit::start( 'apply-fixes', $payload );

		if ( ! is_string( $page_url ) || $page_url === '' ) {
			$err = new \WP_Error( 'invalid_page_url', 'page_url is required', array( 'status' => 400 ) );
			RequestAudit::finish( $request_id, $err );
			return $err;
		}
		if ( ! is_array( $fixes ) || empty( $fixes ) ) {
			$err = new \WP_Error( 'invalid_fixes', 'fixes must be a non-empty array', array( 'status' => 400 ) );
			RequestAudit::finish( $request_id, $err );
			return $err;
		}

		$result = ( new ApplyEngine() )->run( $page_url, $fixes, false, $unresolved );
		RequestAudit::finish( $request_id, $result );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$result['request_id'] = $request_id;
		return rest_ensure_response( $result );
	}

	public function rollback_fixes( \WP_REST_Request $request ) {
		$page_url = $request->get_param( 'page_url' );
		$fixes    = $request->get_param( 'fixes' );
		$payload  = array(
			'page_url' => $page_url,
			'fixes'    => is_array( $fixes ) ? $fixes : array(),
		);
		$request_id = RequestAudit::start( 'rollback-fixes', $payload );

		if ( ! is_string( $page_url ) || $page_url === '' ) {
			$err = new \WP_Error( 'invalid_page_url', 'page_url is required', array( 'status' => 400 ) );
			RequestAudit::finish( $request_id, $err );
			return $err;
		}
		if ( ! is_array( $fixes ) || empty( $fixes ) ) {
			$err = new \WP_Error( 'invalid_fixes', 'fixes must be a non-empty array', array( 'status' => 400 ) );
			RequestAudit::finish( $request_id, $err );
			return $err;
		}

		$result = ( new ApplyEngine() )->run( $page_url, $fixes, true );
		RequestAudit::finish( $request_id, $result );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$result['request_id'] = $request_id;
		return rest_ensure_response( $result );
	}

	/**
	 * SP scans remotely — acknowledge without running axe on the server.
	 */
	public function scan_stub( \WP_REST_Request $request ) {
		$body = array(
			'success' => true,
			'message' => 'Scan endpoint acknowledged. Scanning is performed by SentryPrime; use apply-fixes to remediate.',
			'page_id' => (int) $request->get_param( 'page_id' ),
		);
		RequestAudit::log_simple( 'scan', array( 'page_id' => $body['page_id'] ), $body, true );
		return rest_ensure_response( $body );
	}

	public function scan_history_stub( \WP_REST_Request $request ) {
		$body = array(
			'success' => true,
			'history' => array(),
			'total'   => 0,
			'message' => 'Scan history is tracked in SentryPrime; local history is empty in Fix Engine.',
		);
		RequestAudit::log_simple( 'scan-history', array(), $body, true );
		return rest_ensure_response( $body );
	}

	public function register_violations( \WP_REST_Request $request ) {
		$page_url   = $request->get_param( 'page_url' );
		$violations = $request->get_param( 'violations' );
		$count      = is_array( $violations ) ? count( $violations ) : 0;
		$body       = array(
			'success'  => true,
			'message'  => 'Violations registered (acknowledged)',
			'page_url' => $page_url,
			'count'    => $count,
		);
		RequestAudit::log_simple(
			'register-violations',
			array(
				'page_url' => $page_url,
				'count'    => $count,
			),
			$body,
			true
		);
		return rest_ensure_response( $body );
	}

	public function get_violations( \WP_REST_Request $request ) {
		$body = array(
			'success'    => true,
			'violations' => array(),
			'total'      => 0,
			'message'    => 'Violations are stored in SentryPrime; use applied-fixes for local FixStore ops.',
		);
		RequestAudit::log_simple( 'violations', array(
			'page_url' => $request->get_param( 'page_url' ),
			'page_id'  => $request->get_param( 'page_id' ),
		), $body, true );
		return rest_ensure_response( $body );
	}
}
