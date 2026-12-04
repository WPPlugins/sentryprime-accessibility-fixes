<?php

namespace SentryPrime\Fixes\Adapters;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class HtmlLangAdapter {

	/**
	 * Lang is primarily runtime; optionally update WPLANG-like blog setting is risky.
	 *
	 * @param int   $page_id
	 * @param array $op
	 * @param bool  $is_rollback
	 * @return array{hit:bool,detail:string}
	 */
	public function apply( $page_id, array $op, $is_rollback = false ) {
		return array(
			'hit'    => false,
			'detail' => 'html lang enforced at runtime',
		);
	}
}
