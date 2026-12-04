<?php

namespace SentryPrime\Fixes;

use SentryPrime\Fixes\Admin\SettingsPage;
use SentryPrime\Fixes\Rest\RestRegistrar;
use SentryPrime\Fixes\Runtime\HtmlRenderer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Plugin {

	/** @var self|null */
	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function init() {
		add_action( 'init', array( $this, 'load_textdomain' ) );
		( new \SentryPrime\Fixes\Rest\Cors() )->register();
		( new RestRegistrar() )->register();
		( new HtmlRenderer() )->register();

		if ( is_admin() ) {
			( new SettingsPage() )->register();
		}
	}

	public function load_textdomain() {
		load_plugin_textdomain(
			SENTRYPRIME_TEXT_DOMAIN,
			false,
			dirname( plugin_basename( SENTRYPRIME_PLUGIN_FILE ) ) . '/languages'
		);
	}
}
