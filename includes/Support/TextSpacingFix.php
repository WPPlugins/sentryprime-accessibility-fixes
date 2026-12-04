<?php

namespace SentryPrime\Fixes\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WCAG 1.4.12 text-spacing: patch existing CSS rules in-place (remove !important).
 */
class TextSpacingFix {

	/**
	 * @return string[]
	 */
	public static function property_names() {
		return array( 'line-height', 'letter-spacing', 'word-spacing', 'margin-bottom', 'margin-top' );
	}

	/**
	 * @param array<string,mixed> $fix
	 */
	public static function extract_selector( $fix, $selector_hint = '' ) {
		$hint = trim( (string) $selector_hint );
		if ( $hint !== '' && preg_match( '/^[.#][\w-]+$/', $hint ) ) {
			return $hint;
		}

		if ( isset( $fix['target'] ) && is_array( $fix['target'] ) ) {
			foreach ( $fix['target'] as $t ) {
				$t = trim( (string) $t );
				if ( $t !== '' && preg_match( '/^[.#][\w-]+$/', $t ) ) {
					return $t;
				}
			}
		}

		foreach ( array( 'css', 'fixedHtml', 'originalHtml' ) as $key ) {
			if ( empty( $fix[ $key ] ) || ! is_string( $fix[ $key ] ) ) {
				continue;
			}
			if ( preg_match( '/([.#][\w-]+)\s*\{/', $fix[ $key ], $m ) ) {
				return $m[1];
			}
		}

		$summary = '';
		if ( ! empty( $fix['failureSummary'] ) && is_string( $fix['failureSummary'] ) ) {
			$summary = $fix['failureSummary'];
		} elseif ( ! empty( $fix['noChangeReason'] ) && is_string( $fix['noChangeReason'] ) ) {
			$summary = $fix['noChangeReason'];
		}
		if ( $summary !== '' && preg_match( '/Selector\s+"([.#][^"]+)"/i', $summary, $sm ) ) {
			return $sm[1];
		}

		return '';
	}

	/**
	 * @param array<string,mixed> $fix
	 * @return array<string,string>
	 */
	public static function parse_updates( $fix, $orig_html, $fixed_html ) {
		$updates = array();
		$chunks  = array();

		if ( ! empty( $fix['css'] ) && is_string( $fix['css'] ) ) {
			$chunks[] = $fix['css'];
		}
		if ( is_string( $fixed_html ) && $fixed_html !== '' ) {
			$chunks[] = $fixed_html;
		}
		if ( is_string( $orig_html ) && preg_match( '/\{/', $orig_html ) ) {
			$chunks[] = $orig_html;
		}

		foreach ( $chunks as $chunk ) {
			self::merge_declarations_from_css( $updates, $chunk );
		}

		return $updates;
	}

	/**
	 * @param array<string,string> $updates
	 */
	public static function merge_declarations_from_css( array &$updates, $css ) {
		if ( ! is_string( $css ) || $css === '' ) {
			return;
		}

		$css = preg_replace( '/<\/?style[^>]*>/i', '', $css );
		foreach ( self::property_names() as $prop ) {
			if ( preg_match( '/\b' . preg_quote( $prop, '/' ) . '\s*:\s*([^;{}]+)/i', $css, $m ) ) {
				$val = preg_replace( '/\s*!important\s*$/i', '', trim( $m[1] ) );
				if ( $val !== '' ) {
					$updates[ $prop ] = $val;
				}
			}
		}
	}

	/**
	 * @param array<string,string> $updates
	 * @return string|null
	 */
	public static function patch_styles( $html, $selector, $updates = array() ) {
		if ( ! is_string( $html ) || $html === '' ) {
			return null;
		}
		$selector = trim( (string) $selector );
		if ( $selector === '' ) {
			return null;
		}

		$changed = false;
		$sel_q   = preg_quote( $selector, '/' );
		$props   = self::property_names();
		$updates = is_array( $updates ) ? $updates : array();

		$patch_block = function ( $css ) use ( $sel_q, $updates, $props, &$changed ) {
			$out = preg_replace_callback(
				'/(' . $sel_q . '\s*\{)([\s\S]*?)(\})/i',
				function ( $m ) use ( $updates, $props, &$changed ) {
					$new_decls = self::patch_declarations( $m[2], $updates, $props, $changed );
					return $m[1] . $new_decls . $m[3];
				},
				(string) $css
			);
			return is_string( $out ) ? $out : $css;
		};

		$new_html = preg_replace_callback(
			'/(<style\b[^>]*>)([\s\S]*?)(<\/style>)/i',
			function ( $m ) use ( $patch_block ) {
				$patched = $patch_block( $m[2] );
				return $m[1] . $patched . $m[3];
			},
			$html
		);

		if ( ! is_string( $new_html ) || ! $changed ) {
			return null;
		}

		return $new_html;
	}

	/**
	 * @param array<string,string> $updates
	 */
	public static function patch_declarations( $declarations, $updates, $props, &$changed ) {
		foreach ( $props as $prop ) {
			$prop_re = '/(\b' . preg_quote( $prop, '/' ) . '\s*:\s*)([^;]+)/i';
			if ( preg_match( $prop_re, $declarations, $dm ) ) {
				$raw_val = trim( $dm[2] );
				$val     = preg_replace( '/\s*!important\s*$/i', '', $raw_val );
				if ( isset( $updates[ $prop ] ) && $updates[ $prop ] !== '' ) {
					$val = preg_replace( '/\s*!important\s*$/i', '', trim( $updates[ $prop ] ) );
				}
				if ( $raw_val !== $val || preg_match( '/!important/i', $raw_val ) ) {
					$declarations = preg_replace( $prop_re, '${1}' . $val, $declarations, 1 );
					$changed      = true;
				}
			} elseif ( ! empty( $updates[ $prop ] ) ) {
				$val          = preg_replace( '/\s*!important\s*$/i', '', trim( $updates[ $prop ] ) );
				$declarations = rtrim( $declarations ) . ' ' . $prop . ': ' . $val . ';';
				$changed      = true;
			}
		}

		return $declarations;
	}
}
