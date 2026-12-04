<?php

namespace SentryPrime\Fixes\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PageBuilder {

	/**
	 * Detect which builder a post/page uses (SentryPrime expects this field).
	 *
	 * @param \WP_Post|int $page Post object or ID.
	 * @return string elementor|gutenberg|wpbakery|divi|beaver-builder|classic
	 */
	public static function detect( $page ) {
		if ( is_numeric( $page ) ) {
			$page = get_post( (int) $page );
		}
		if ( ! $page instanceof \WP_Post ) {
			return 'classic';
		}

		$elementor_data = get_post_meta( $page->ID, '_elementor_data', true );
		if ( ! empty( $elementor_data ) ) {
			return 'elementor';
		}

		$content = (string) $page->post_content;
		if ( $content !== '' && strpos( $content, '<!-- wp:' ) !== false ) {
			return 'gutenberg';
		}
		if ( $content !== '' && preg_match( '/\[vc_row/', $content ) ) {
			return 'wpbakery';
		}
		if ( $content !== '' && preg_match( '/\[et_pb_/', $content ) ) {
			return 'divi';
		}

		$bb_data = get_post_meta( $page->ID, '_fl_builder_data', true );
		if ( ! empty( $bb_data ) ) {
			return 'beaver-builder';
		}

		return 'classic';
	}
}
