<?php
/**
 * Plugin Name: SentryPrime Accessibility Fixes
 * Plugin URI: https://wordpress.org/plugins/sentryprime-accessibility-fixes/
 * Description: Stores SentryPrime accessibility fixes per page and delivers them on the front end.
 * Version: 1.0.44
 * Requires at least: 6.9
 * Requires PHP: 7.4
 * Author: SentryPrime
 * Author URI: https://sentryprime.com/
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: sentryprime-accessibility-fixes
 * Domain Path: /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SENTRYPRIME_VERSION', '1.0.44' );
define( 'SENTRYPRIME_PLUGIN_FILE', __FILE__ );
define( 'SENTRYPRIME_PLUGIN_PATH', plugin_dir_path( __FILE__ ) );
define( 'SENTRYPRIME_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'SENTRYPRIME_TEXT_DOMAIN', 'sentryprime-accessibility-fixes' );
// Existing SentryPrime connections keep calling ada-scanner/v1.
define( 'SENTRYPRIME_REST_NAMESPACE', 'ada-scanner/v1' );
define( 'SENTRYPRIME_REST_NAMESPACE_CURRENT', 'sentryprime-accessibility-fixes/v1' );

require_once SENTRYPRIME_PLUGIN_PATH . 'includes/autoload.php';

add_action(
	'plugins_loaded',
	static function () {
		\SentryPrime\Fixes\Plugin::instance()->init();
	}
);

register_activation_hook(
	__FILE__,
	static function () {
		$sentryprime_missing = "\0sentryprime_missing";
		$sentryprime_keys    = get_option( 'sentryprime_api_keys', $sentryprime_missing );
		$sentryprime_mid     = get_option( 'spafd_api_keys', $sentryprime_missing );
		$sentryprime_legacy  = get_option( 'afe_api_keys', $sentryprime_missing );
		if ( $sentryprime_missing === $sentryprime_keys && $sentryprime_missing === $sentryprime_mid && $sentryprime_missing === $sentryprime_legacy ) {
			add_option( 'sentryprime_api_keys', array(), '', false );
		}
	}
);
