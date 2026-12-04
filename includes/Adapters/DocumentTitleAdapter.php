<?php

namespace SentryPrime\Fixes\Adapters;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DocumentTitleAdapter {

	/**
	 * @param int   $page_id
	 * @param array $op
	 * @param bool  $is_rollback
	 * @return array{hit:bool,detail:string}
	 */
	public function apply( $page_id, array $op, $is_rollback = false ) {
		$title = isset( $op['payload']['title'] ) ? (string) $op['payload']['title'] : '';
		if ( $title === '' || $is_rollback ) {
			return array( 'hit' => false, 'detail' => $is_rollback ? 'title rollback via runtime only' : 'empty title' );
		}
		$result = wp_update_post(
			array(
				'ID'         => (int) $page_id,
				'post_title' => $title,
			),
			true
		);
		if ( is_wp_error( $result ) ) {
			return array( 'hit' => false, 'detail' => $result->get_error_message() );
		}
		return array( 'hit' => true, 'detail' => 'post_title updated' );
	}
}
