<?php

namespace SentryPrime\Fixes\Adapters;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MediaAltAdapter {

	/**
	 * @param int   $page_id
	 * @param array $op
	 * @param bool  $is_rollback
	 * @return array{hit:bool,detail:string}
	 */
	public function apply( $page_id, array $op, $is_rollback = false ) {
		$payload = isset( $op['payload'] ) ? $op['payload'] : array();
		$alt     = isset( $payload['alt'] ) ? (string) $payload['alt'] : '';
		$attachment_id = isset( $payload['attachment_id'] ) ? (int) $payload['attachment_id'] : 0;
		$src = isset( $payload['src'] ) ? (string) $payload['src'] : '';

		if ( $attachment_id <= 0 && $src !== '' && function_exists( 'attachment_url_to_postid' ) ) {
			$attachment_id = (int) attachment_url_to_postid( $src );
		}
		if ( $attachment_id <= 0 ) {
			return array( 'hit' => false, 'detail' => 'No attachment id' );
		}

		if ( $is_rollback ) {
			// Best-effort: clear only if matching current alt.
			$current = get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );
			if ( (string) $current === $alt ) {
				delete_post_meta( $attachment_id, '_wp_attachment_image_alt' );
			}
			return array( 'hit' => true, 'detail' => 'attachment ' . $attachment_id );
		}

		update_post_meta( $attachment_id, '_wp_attachment_image_alt', $alt );
		return array( 'hit' => true, 'detail' => 'attachment ' . $attachment_id );
	}
}
