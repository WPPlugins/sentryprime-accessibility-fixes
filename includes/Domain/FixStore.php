<?php

namespace SentryPrime\Fixes\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Per-page canonical store of typed fix operations.
 */
class FixStore {

	const META_KEY     = '_sentryprime_fix_store';
	const META_VERSION = '_sentryprime_fix_store_version';
	const META_ENABLED = '_sentryprime_runtime_enabled';

	/**
	 * @param int $page_id
	 * @return array{version:int,ops:array}
	 */
	public function get( $page_id ) {
		$page_id = (int) $page_id;
		$ops     = get_post_meta( $page_id, self::META_KEY, true );
		$version = (int) get_post_meta( $page_id, self::META_VERSION, true );
		if ( ! is_array( $ops ) ) {
			foreach ( $this->legacy_meta() as $legacy ) {
				$old = get_post_meta( $page_id, $legacy['ops'], true );
				if ( ! is_array( $old ) ) {
					continue;
				}
				$ops     = $old;
				$version = (int) get_post_meta( $page_id, $legacy['version'], true );
				update_post_meta( $page_id, self::META_KEY, $ops );
				update_post_meta( $page_id, self::META_VERSION, $version );
				$enabled = get_post_meta( $page_id, $legacy['enabled'], true );
				if ( $enabled ) {
					update_post_meta( $page_id, self::META_ENABLED, $enabled );
				}
				$this->forget_legacy( $page_id );
				break;
			}
			if ( ! is_array( $ops ) ) {
				$ops = array();
			}
		}
		return array(
			'version' => $version,
			'ops'     => array_values( $ops ),
		);
	}

	/**
	 * Front-end delivery flag, including a one-time copy from the previous meta key.
	 *
	 * @param int $page_id
	 * @return bool
	 */
	public function is_runtime_enabled( $page_id ) {
		$page_id = (int) $page_id;
		$enabled = get_post_meta( $page_id, self::META_ENABLED, true );
		if ( $enabled ) {
			return true;
		}
		foreach ( array( '_spafd_runtime_enabled', '_afe_runtime_enabled' ) as $legacy_key ) {
			$legacy = get_post_meta( $page_id, $legacy_key, true );
			if ( $legacy ) {
				update_post_meta( $page_id, self::META_ENABLED, $legacy );
				$this->get( $page_id );
				return true;
			}
		}
		return false;
	}

	/**
	 * @return array<int,array{ops:string,version:string,enabled:string}>
	 */
	private function legacy_meta() {
		return array(
			array(
				'ops'     => '_spafd_fix_store',
				'version' => '_spafd_fix_store_version',
				'enabled' => '_spafd_runtime_enabled',
			),
			array(
				'ops'     => '_afe_fix_store',
				'version' => '_afe_fix_store_version',
				'enabled' => '_afe_runtime_enabled',
			),
		);
	}

	/**
	 * @param int $page_id
	 */
	private function forget_legacy( $page_id ) {
		foreach ( $this->legacy_meta() as $legacy ) {
			delete_post_meta( $page_id, $legacy['ops'] );
			delete_post_meta( $page_id, $legacy['version'] );
			delete_post_meta( $page_id, $legacy['enabled'] );
		}
	}

	/**
	 * Upsert ops by stable key (op + selector + attr/name).
	 *
	 * @param int   $page_id
	 * @param array $ops
	 * @return array{version:int,ops:array}
	 */
	public function merge_ops( $page_id, array $ops ) {
		$page_id  = (int) $page_id;
		$current  = $this->get( $page_id );
		$by_key   = array();
		foreach ( $current['ops'] as $op ) {
			$by_key[ $this->op_key( $op ) ] = $op;
		}
		foreach ( $ops as $op ) {
			$by_key[ $this->op_key( $op ) ] = $op;
		}
		$merged  = array_values( $by_key );
		$version = $current['version'] + 1;
		update_post_meta( $page_id, self::META_KEY, $merged );
		update_post_meta( $page_id, self::META_VERSION, $version );
		update_post_meta( $page_id, self::META_ENABLED, empty( $merged ) ? false : true );
		if ( empty( $merged ) ) {
			delete_post_meta( $page_id, self::META_ENABLED );
		}
		$this->forget_legacy( $page_id );
		return array(
			'version' => $version,
			'ops'     => $merged,
		);
	}

	/**
	 * Remove ops matching keys; used by rollback.
	 *
	 * @param int   $page_id
	 * @param array $keys
	 * @return array{version:int,ops:array}
	 */
	public function remove_keys( $page_id, array $keys ) {
		$page_id = (int) $page_id;
		$current = $this->get( $page_id );
		$key_set = array_fill_keys( $keys, true );
		$kept    = array();
		foreach ( $current['ops'] as $op ) {
			if ( ! isset( $key_set[ $this->op_key( $op ) ] ) ) {
				$kept[] = $op;
			}
		}
		$version = $current['version'] + 1;
		update_post_meta( $page_id, self::META_KEY, $kept );
		update_post_meta( $page_id, self::META_VERSION, $version );
		if ( empty( $kept ) ) {
			delete_post_meta( $page_id, self::META_ENABLED );
		} else {
			update_post_meta( $page_id, self::META_ENABLED, true );
		}
		$this->forget_legacy( $page_id );
		return array(
			'version' => $version,
			'ops'     => $kept,
		);
	}

	/**
	 * Clear all ops for a page.
	 *
	 * @param int $page_id
	 * @return void
	 */
	public function clear( $page_id ) {
		$page_id = (int) $page_id;
		delete_post_meta( $page_id, self::META_KEY );
		delete_post_meta( $page_id, self::META_ENABLED );
		$version = (int) get_post_meta( $page_id, self::META_VERSION, true );
		update_post_meta( $page_id, self::META_VERSION, $version + 1 );
		$this->forget_legacy( $page_id );
	}

	/**
	 * Remove mistaken aria-hidden ops on page chrome / landmarks (from earlier id-extraction bugs).
	 *
	 * @param int $page_id
	 * @return array{version:int,ops:array}
	 */
	public function purge_unsafe_hidden_ops( $page_id ) {
		$page_id = (int) $page_id;
		$current = $this->get( $page_id );
		$blocked = array(
			'wp--skip-link--target',
			'wp-skip-link',
			'content',
			'page',
			'main',
		);
		$kept    = array();
		$changed = false;
		foreach ( $current['ops'] as $op ) {
			$op_type = isset( $op['op'] ) ? $op['op'] : '';
			$attr    = isset( $op['payload']['attr'] ) ? strtolower( (string) $op['payload']['attr'] ) : '';
			$id      = isset( $op['payload']['id'] ) ? (string) $op['payload']['id'] : '';
			if ( $id === '' && ! empty( $op['selector'] ) && preg_match( '/^#([A-Za-z][\w-]*)$/', (string) $op['selector'], $m ) ) {
				$id = $m[1];
			}
			if ( $op_type === 'setAttr' && $attr === 'aria-hidden' && in_array( $id, $blocked, true ) ) {
				$changed = true;
				continue;
			}
			$kept[] = $op;
		}
		if ( ! $changed ) {
			return $current;
		}
		$version = $current['version'] + 1;
		update_post_meta( $page_id, self::META_KEY, $kept );
		update_post_meta( $page_id, self::META_VERSION, $version );
		if ( empty( $kept ) ) {
			delete_post_meta( $page_id, self::META_ENABLED );
		} else {
			update_post_meta( $page_id, self::META_ENABLED, true );
		}
		$this->forget_legacy( $page_id );
		return array(
			'version' => $version,
			'ops'     => $kept,
		);
	}

	/**
	 * @param array $op
	 * @return string
	 */
	public function op_key( array $op ) {
		$type = isset( $op['op'] ) ? (string) $op['op'] : '';
		$sel  = isset( $op['selector'] ) ? (string) $op['selector'] : '';
		$attr = isset( $op['payload']['attr'] ) ? (string) $op['payload']['attr'] : '';
		$extra = '';
		if ( ! empty( $op['payload']['parent_hint'] ) ) {
			$extra = '|' . $op['payload']['parent_hint'];
		}
		if ( ! empty( $op['payload']['text'] ) ) {
			$extra .= '|' . $op['payload']['text'];
		}
		if ( $type === 'setCss' && ! empty( $op['payload']['selector'] ) ) {
			$extra .= '|css:' . $op['payload']['selector'];
		}
		// Per-rule focus-visible packs share the same selector + empty <style>
		// originalHtml; key must include CSS body or merge keeps only the last rule.
		if ( $type === 'injectCssBlock' && ! empty( $op['payload']['css'] ) ) {
			$extra .= '|css:' . md5( trim( (string) $op['payload']['css'] ) );
		}
		if ( $type === 'patchTextSpacingCss' && ! empty( $op['payload']['selector'] ) ) {
			$extra .= '|ts:' . (string) $op['payload']['selector'];
		}
		if ( $type === 'setInlineStyleBySelector' ) {
			$isel = isset( $op['payload']['selector'] ) ? (string) $op['payload']['selector'] : '';
			$ist  = isset( $op['payload']['style'] ) ? trim( (string) $op['payload']['style'] ) : '';
			$extra .= '|inline:' . $isel . ':' . md5( $ist );
		}
		if ( $type === 'setStyleByText' && ! empty( $op['payload']['style'] ) ) {
			$extra .= '|style';
		}
		if ( ! empty( $op['payload']['nth'] ) ) {
			$extra .= '|nth:' . (int) $op['payload']['nth'];
		}
		if ( ! empty( $op['payload']['match_href'] ) ) {
			$extra .= '|href:' . $op['payload']['match_href'];
		}
		if ( ! empty( $op['payload']['match_data_id'] ) ) {
			$extra .= '|data:' . $op['payload']['match_data_id'];
		}
		if ( ! empty( $op['payload']['match_mfp_src'] ) ) {
			$extra .= '|mfp:' . $op['payload']['match_mfp_src'];
		}
		if ( ! empty( $op['payload']['value'] ) && ( $type === 'setAttrInParent' || $type === 'setAttr' ) ) {
			$extra .= '|v:' . $op['payload']['value'];
		}
		return $type . '|' . $sel . '|' . $attr . $extra;
	}
}
