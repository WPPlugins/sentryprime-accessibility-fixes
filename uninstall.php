<?php
/**
 * Fired when the plugin is uninstalled.
 *
 * @package SentryPrime\Fixes
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$sentryprime_options = array(
	'sentryprime_api_keys',
	'sentryprime_logging',
	'sentryprime_license_key',
	'sentryprime_license_status',
	'sentryprime_license_api_base',
	'sentryprime_allowed_origins',
	'sentryprime_request_audits',
	'sentryprime_test_fixture_page_id',
	'spafd_api_keys',
	'spafd_license_key',
	'spafd_license_status',
	'spafd_license_api_base',
	'spafd_allowed_origins',
	'spafd_request_audits',
	'spafd_test_fixture_page_id',
	'afe_api_keys',
	'afe_license_key',
	'afe_license_status',
	'afe_license_api_base',
	'afe_allowed_origins',
	'afe_request_audits',
	'afe_test_fixture_page_id',
);
foreach ( $sentryprime_options as $sentryprime_option ) {
	delete_option( $sentryprime_option );
}

wp_clear_scheduled_hook( 'sentryprime_license_recheck' );
wp_clear_scheduled_hook( 'spafd_license_recheck' );
wp_clear_scheduled_hook( 'afe_license_recheck' );

/**
 * @param string $sentryprime_path Absolute file path.
 */
function sentryprime_uninstall_delete_file( $sentryprime_path ) {
	if ( is_string( $sentryprime_path ) && is_file( $sentryprime_path ) ) {
		wp_delete_file( $sentryprime_path );
	}
}

/**
 * @param string $sentryprime_dir Directory path.
 */
function sentryprime_uninstall_clean_dir( $sentryprime_dir ) {
	if ( ! is_string( $sentryprime_dir ) || ! is_dir( $sentryprime_dir ) ) {
		return;
	}
	$sentryprime_files = glob( trailingslashit( $sentryprime_dir ) . '*' );
	if ( ! is_array( $sentryprime_files ) ) {
		return;
	}
	foreach ( $sentryprime_files as $sentryprime_file ) {
		if ( is_dir( $sentryprime_file ) ) {
			sentryprime_uninstall_clean_dir( $sentryprime_file );
			continue;
		}
		sentryprime_uninstall_delete_file( $sentryprime_file );
	}
}

sentryprime_uninstall_clean_dir( plugin_dir_path( __FILE__ ) . 'logs' );

$sentryprime_uploads = wp_upload_dir( null, false );
if ( ! empty( $sentryprime_uploads['basedir'] ) && is_string( $sentryprime_uploads['basedir'] ) ) {
	$sentryprime_base = trailingslashit( $sentryprime_uploads['basedir'] );
	sentryprime_uninstall_clean_dir( $sentryprime_base . 'sentryprime-accessibility-fixes' );
	sentryprime_uninstall_clean_dir( $sentryprime_base . 'sentryprime-accessibility-fix-delivery' );
}
