<?php

namespace SentryPrime\Fixes\Runtime;

use SentryPrime\Fixes\Domain\FixStore;
use SentryPrime\Fixes\Support\TextSpacingFix;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Primary delivery: apply FixStore ops to the front-end document.
 */
class HtmlRenderer {

	/** @var array */
	private $pending_ops = array();

	public function register() {
		add_action( 'template_redirect', array( $this, 'prepare_delivery' ), 0 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_runtime_css' ) );
	}

	/**
	 * Print known runtime CSS through the WordPress style queue.
	 */
	public function enqueue_runtime_css() {
		if ( is_admin() ) {
			return;
		}
		$page_id = (int) get_queried_object_id();
		if ( ! $page_id ) {
			return;
		}
		$store = new FixStore();
		if ( ! $store->is_runtime_enabled( $page_id ) ) {
			return;
		}
		$data = $store->get( $page_id );
		$ops  = isset( $data['ops'] ) && is_array( $data['ops'] ) ? $data['ops'] : array();
		if ( empty( $ops ) ) {
			return;
		}
		$css  = $this->sanitize_runtime_css( $this->css_from_ops( $ops ) );
		$safe = wp_kses( $css, array() );
		// Keep a real inline style handle in the queue so later merges target WordPress output.
		if ( $safe === '' ) {
			$safe = '/* sentryprime-runtime */';
		}
		$this->register_runtime_handle( 'sentryprime-runtime' );
		wp_enqueue_style( 'sentryprime-runtime' );
		wp_add_inline_style( 'sentryprime-runtime', $safe );
	}

	/**
	 * Let WordPress capture the template. This plugin only filters that buffer.
	 */
	public function prepare_delivery() {
		if ( is_admin() || is_feed() || wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}
		if ( ! function_exists( 'wp_start_template_enhancement_output_buffer' ) ) {
			return;
		}
		$page_id = (int) get_queried_object_id();
		if ( ! $page_id ) {
			return;
		}
		$store = new FixStore();
		if ( ! $store->is_runtime_enabled( $page_id ) ) {
			return;
		}
		$data = $store->get( $page_id );
		if ( empty( $data['ops'] ) || ! is_array( $data['ops'] ) ) {
			return;
		}
		$this->pending_ops = $data['ops'];
		add_filter( 'wp_template_enhancement_output_buffer', array( $this, 'filter_template_output' ) );
	}

	/**
	 * @param string $html
	 * @return string
	 */
	public function filter_template_output( $html ) {
		if ( ! is_string( $html ) ) {
			$html = '';
		}
		$ops = is_array( $this->pending_ops ) ? $this->pending_ops : array();
		return $this->apply_ops( $html, $ops );
	}

	/**
	 * @param string $html
	 * @param array  $ops
	 * @return string
	 */
	public function apply_ops( $html, array $ops ) {
		if ( $html === '' || empty( $ops ) ) {
			return $html;
		}
		foreach ( $ops as $op ) {
			$type    = isset( $op['op'] ) ? $op['op'] : '';
			$payload = isset( $op['payload'] ) && is_array( $op['payload'] ) ? $op['payload'] : array();
			$selector = isset( $op['selector'] ) ? (string) $op['selector'] : '';

			if ( $type === 'setAttr' ) {
				$html = $this->apply_set_attr( $html, $payload );
			} elseif ( $type === 'setOuterHtml' ) {
				$html = $this->apply_set_outer_html( $html, $payload, $selector );
			} elseif ( $type === 'setHtmlLang' ) {
				$html = $this->apply_html_lang( $html, $payload );
			} elseif ( $type === 'setImageAlt' ) {
				$html = $this->apply_image_alt( $html, $payload, $selector );
			} elseif ( $type === 'setDocumentTitle' ) {
				$html = $this->apply_document_title( $html, $payload );
			} elseif ( $type === 'setCss' ) {
				$html = $this->apply_set_css( $html, $payload );
			} elseif ( $type === 'setStyleByText' ) {
				$html = $this->apply_set_style_by_text( $html, $payload );
			} elseif ( $type === 'setAttrInParent' ) {
				$html = $this->apply_set_attr_in_parent( $html, $payload );
			} elseif ( $type === 'dedupeElementorButtonIds' ) {
				$html = $this->apply_dedupe_elementor_button_ids( $html, $payload );
			} elseif ( $type === 'injectCssBlock' ) {
				$html = $this->apply_inject_css_block( $html, $payload );
			} elseif ( $type === 'patchTextSpacingCss' ) {
				$html = $this->apply_patch_text_spacing_css( $html, $payload );
			} elseif ( $type === 'setInlineStyleBySelector' ) {
				$html = $this->apply_set_inline_style_by_selector( $html, $payload );
			} elseif ( $type === 'ensureSkipTarget' ) {
				$html = $this->apply_ensure_skip_target( $html, $payload );
			} elseif ( $type === 'injectSkipLink' ) {
				$html = $this->apply_inject_skip_link( $html, $payload );
			} elseif ( $type === 'ensurePageH1' ) {
				$html = $this->apply_ensure_page_h1( $html, $payload );
			} elseif ( $type === 'setFrameTitle' ) {
				$html = $this->apply_set_frame_title( $html, $payload );
			} elseif ( $type === 'removeAttr' ) {
				$html = $this->apply_remove_attr( $html, $payload );
			} elseif ( $type === 'patchTableHeaders' ) {
				$html = $this->apply_patch_table_headers( $html, $payload );
			}
		}
		return $html;
	}

	/**
	 * @param string $html
	 * @param array  $payload
	 * @return string
	 */
	private function apply_set_attr( $html, array $payload ) {
		$id    = isset( $payload['id'] ) ? (string) $payload['id'] : '';
		$attr  = isset( $payload['attr'] ) ? (string) $payload['attr'] : '';
		$value = isset( $payload['value'] ) ? (string) $payload['value'] : '';
		$tag   = isset( $payload['tag'] ) ? (string) $payload['tag'] : 'div';
		if ( $id === '' || $attr === '' ) {
			return $html;
		}

		$tag_q   = preg_quote( preg_replace( '/[^a-z0-9]/i', '', $tag ), '/' );
		$id_q    = preg_quote( $id, '/' );
		$pattern = '/(<' . $tag_q . '\b[^>]*?(?<![\w-])id=["\']' . $id_q . '["\'][^>]*>)/is';
		if ( ! preg_match( $pattern, $html, $tm, PREG_OFFSET_CAPTURE ) ) {
			$pattern = '/(<([a-z][a-z0-9]*)\b[^>]*?(?<![\w-])id=["\']' . $id_q . '["\'][^>]*>)/is';
			if ( ! preg_match( $pattern, $html, $tm, PREG_OFFSET_CAPTURE ) ) {
				return $html;
			}
		}

		$full = $tm[1][0];
		$pos  = $tm[1][1];
		$re   = '/(?<![\w-])' . preg_quote( $attr, '/' ) . '\s*=\s*["\'][^"\']*["\']/i';
		if ( preg_match( $re, $full ) ) {
			$new = preg_replace( $re, $attr . '="' . esc_attr( $value ) . '"', $full, 1 );
		} else {
			$new = substr( $full, 0, -1 ) . ' ' . $attr . '="' . esc_attr( $value ) . '">';
		}
		if ( ! is_string( $new ) ) {
			return $html;
		}
		return substr_replace( $html, $new, $pos, strlen( $full ) );
	}

	/**
	 * @param string $html
	 * @param array  $payload
	 * @param string $selector
	 * @return string
	 */
	private function apply_set_outer_html( $html, array $payload, $selector ) {
		$orig   = isset( $payload['originalHtml'] ) ? (string) $payload['originalHtml'] : '';
		$fixed  = isset( $payload['fixedHtml'] ) ? (string) $payload['fixedHtml'] : '';
		$parent = isset( $payload['parent_hint'] ) ? (string) $payload['parent_hint'] : '';
		$text   = isset( $payload['text'] ) ? (string) $payload['text'] : '';

		if ( $fixed === '' || ( $orig !== '' && $orig === $fixed ) ) {
			return $html;
		}

		// Node rule: <style></style> → <style>rules</style> means APPEND, never replace the sheet.
		$style_patched = $this->apply_style_append_from_pair( $html, $orig, $fixed );
		if ( $style_patched !== null ) {
			return $style_patched;
		}

		// Node rule: <body> → <body><h1>…</h1> means prepend into body.
		$body_patched = $this->apply_container_prepend_from_pair( $html, $orig, $fixed );
		if ( $body_patched !== null ) {
			return $body_patched;
		}

		// Prefer identity attr/tag patch BEFORE wholesale replace (nested fixes must survive).
		$patched = $this->patch_live_element_from_pair( $html, $orig, $fixed, $selector, $payload );
		if ( $patched !== null ) {
			return $patched;
		}

		$nested_selector = isset( $payload['nested_selector'] ) ? (string) $payload['nested_selector'] : '';
		if ( $nested_selector !== '' ) {
			// Snapshot still on the page — exact replace is safe for any tag
			// (lists/dl, not only anchors). Nested path may have drifted.
			if ( $orig !== '' && strpos( $html, $orig ) !== false ) {
				return str_replace( $orig, $fixed, $html );
			}
			return $html;
		}

		// Heading hierarchy: rename tag by class + normalized text (handles &#039; vs ').
		$renamed = $this->rename_heading_in_html( $html, $orig, $fixed );
		if ( is_string( $renamed ) && $renamed !== $html ) {
			return $renamed;
		}

		/*
		 * Exact snapshot replace — only when the live HTML still contains originalHtml.
		 * If a nested fix already changed a child, orig won't match and we won't wipe it
		 * (Node apply-fixes rule: never replace stale snapshots over live nested fixes).
		 */
		if ( $orig !== '' && strpos( $html, $orig ) !== false ) {
			if ( $parent !== '' ) {
				$in_parent = $this->replace_in_parent( $html, $orig, $fixed, $parent, $text );
				if ( $in_parent !== null ) {
					return $in_parent;
				}
			}
			return str_replace( $orig, $fixed, $html );
		}

		// Leaf-only / variant exact replace.
		if ( $this->is_leaf_html_snippet( $orig ) && $this->is_leaf_html_snippet( $fixed ) ) {
			if ( $parent !== '' ) {
				$scoped = $this->extract_parent_chunk( $html, $parent );
				if ( $scoped !== null && strpos( $scoped, $fixed ) !== false ) {
					return $html;
				}
				$in_parent = $this->replace_in_parent( $html, $orig, $fixed, $parent, $text );
				if ( $in_parent !== null ) {
					return $in_parent;
				}
			} elseif ( strpos( $html, $fixed ) !== false ) {
				return $html;
			}

			foreach ( $this->html_variants( $orig, $fixed ) as $pair ) {
				if ( $pair[0] !== '' && strpos( $html, $pair[0] ) !== false ) {
					return str_replace( $pair[0], $pair[1], $html );
				}
			}
		}

		// Screen-only by text.
		if ( $text === '' ) {
			$text = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $orig !== '' ? $orig : $fixed ) ) );
		}
		if ( $text !== '' && preg_match( '/elementor-screen-only/i', $fixed ) ) {
			$re  = '/<span\b[^>]*elementor-screen-only[^>]*>\s*' . preg_quote( $text, '/' ) . '\s*<\/span>/i';
			$out = preg_replace( $re, $fixed, $html, 1, $count );
			if ( is_string( $out ) && $count > 0 ) {
				return $out;
			}
		}

		return $html;
	}

	/**
	 * True when snippet has no nested element children (safe for exact replace).
	 *
	 * @param string $snippet
	 * @return bool
	 */
	private function is_leaf_html_snippet( $snippet ) {
		$snippet = trim( (string) $snippet );
		if ( $snippet === '' ) {
			return false;
		}
		// Void / self-closing.
		if ( preg_match( '/^<\s*(img|input|br|hr|meta|link|source|area|col|embed|wbr)\b[^>]*\/?>$/is', $snippet ) ) {
			return true;
		}
		// Opening tag only.
		if ( preg_match( '/^<\s*[a-z][a-z0-9]*\b[^>]*>\s*$/is', $snippet ) ) {
			return true;
		}
		// Element with text-only (or empty) inner — no nested tags.
		if ( preg_match( '/^<\s*([a-z][a-z0-9]*)\b[^>]*>([^<]*)<\/\1\s*>$/is', $snippet ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Node stylesheet-append: empty <style> → rules means add rules to the runtime stylesheet.
	 *
	 * @return string|null
	 */
	private function apply_style_append_from_pair( $html, $orig, $fixed ) {
		$fixed_css = $this->css_delta_from_style_pair( $orig, $fixed );
		if ( $fixed_css === '' ) {
			return null;
		}
		return $this->apply_inject_css_block( $html, array( 'css' => $fixed_css ) );
	}

	/**
	 * CSS that should be appended when a fix swaps an empty/partial style sheet for rules.
	 *
	 * @param string $orig
	 * @param string $fixed
	 * @return string
	 */
	private function css_delta_from_style_pair( $orig, $fixed ) {
		$orig_t  = trim( (string) $orig );
		$fixed_t = trim( (string) $fixed );
		if ( $fixed_t === '' ) {
			return '';
		}
		$orig_css  = '';
		$fixed_css = '';
		if ( preg_match( '/^<\s*style\b/i', $fixed_t ) && preg_match( '/<style\b[^>]*>([\s\S]*?)<\/style>/i', $fixed_t, $fm ) ) {
			$fixed_css = trim( $fm[1] );
		} elseif ( ! preg_match( '/^<\s*style\b/i', $fixed_t ) && preg_match( '/[{;]/', $fixed_t ) ) {
			$fixed_css = $fixed_t;
		} else {
			return '';
		}
		if ( preg_match( '/<style\b[^>]*>([\s\S]*?)<\/style>/i', $orig_t, $om ) ) {
			$orig_css = trim( $om[1] );
		} elseif ( preg_match( '/[{;]/', $orig_t ) ) {
			$orig_css = $orig_t;
		}
		if ( $fixed_css === '' || $fixed_css === $orig_css ) {
			return '';
		}
		if ( $orig_css !== '' && strpos( $fixed_css, $orig_css ) === false && $orig_t !== '' && ! preg_match( '/^<\s*style\b[^>]*>\s*<\/style>$/is', $orig_t ) ) {
			if ( strlen( $fixed_css ) <= strlen( $orig_css ) ) {
				return '';
			}
		}
		return $fixed_css;
	}

	/**
	 * Node container-prepend: <body> → <body><h1>…</h1>.
	 *
	 * @return string|null
	 */
	private function apply_container_prepend_from_pair( $html, $orig, $fixed ) {
		if ( ! preg_match( '/^<\s*(body|main|div|header|footer|section|article)\b([^>]*)>\s*$/is', trim( $orig ), $om ) ) {
			return null;
		}
		if ( ! preg_match( '/^<\s*' . preg_quote( $om[1], '/' ) . '\b([^>]*)>([\s\S]+)$/is', trim( $fixed ), $fm ) ) {
			return null;
		}
		$inner = trim( $fm[2] );
		// Strip trailing close tag if present in rest.
		$tag_l = strtolower( $om[1] );
		$inner = preg_replace( '/<\/' . preg_quote( $tag_l, '/' ) . '\s*>\s*$/i', '', $inner );
		$inner = trim( $inner );
		if ( $inner === '' ) {
			return null;
		}
		if ( strpos( $html, $inner ) !== false ) {
			return $html; // already prepended
		}
		$open_re = '/<' . preg_quote( $tag_l, '/' ) . '\b[^>]*>/i';
		if ( ! preg_match( $open_re, $html, $m, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		$insert_at = $m[0][1] + strlen( $m[0][0] );
		return substr_replace( $html, "\n" . $inner . "\n", $insert_at, 0 );
	}

	/**
	 * Find the live element matching orig identity and replace opening tag attrs or whole element with fixed.
	 *
	 * @return string|null
	 */
	private function patch_live_element_from_pair( $html, $orig, $fixed, $selector, array $payload = array() ) {
		if ( $fixed === '' ) {
			return null;
		}

		$skip_nested = ! empty( $payload['_skip_nested'] );
		$nested      = $skip_nested ? '' : ( isset( $payload['nested_selector'] ) ? (string) $payload['nested_selector'] : (string) $selector );
		$target_tag  = '';
		if ( preg_match( '/^<\s*([a-z][a-z0-9]*)\b/is', ltrim( $orig !== '' ? $orig : $fixed ), $tm ) ) {
			$target_tag = strtolower( $tm[1] );
		}
		$identity_pre = $this->identity_hints( $orig, $fixed, $selector );
		if ( ! $skip_nested && $nested !== '' && $target_tag !== '' ) {
			$located = $this->locate_by_nested_selector( $html, $nested, $target_tag );
			if ( $located !== null && ! empty( $identity_pre ) ) {
				$ident_html = $located['opening'] . ( isset( $located['inner'] ) ? (string) $located['inner'] : '' );
				if ( ! $this->element_matches_identity( $ident_html, $identity_pre ) ) {
					$located = null;
				}
			}
			if ( $located !== null ) {
				$patched = $this->patch_element_at_opening( $html, $located, $orig, $fixed );
				if ( $patched !== null ) {
					return $patched;
				}
			}
		}

		if ( ! preg_match( '/^<\s*([a-z][a-z0-9]*)\b([^>]*)>/is', ltrim( $fixed ), $fm ) ) {
			return null;
		}
		$fixed_tag   = strtolower( $fm[1] );
		$fixed_attrs = $this->parse_attrs( $fm[2] );
		$orig_attrs  = array();
		$search_tag  = $fixed_tag;
		if ( preg_match( '/^<\s*([a-z][a-z0-9]*)\b([^>]*)>/is', ltrim( $orig ), $om ) ) {
			$search_tag = strtolower( $om[1] );
			$orig_attrs = $this->parse_attrs( $om[2] );
		}

		$identity = $this->identity_hints( $orig, $fixed, $selector );
		$nth      = isset( $payload['nth'] ) ? (int) $payload['nth'] : $this->nth_from_selector( $selector );
		if ( $nth <= 0 && $nested !== '' ) {
			$nth = $this->nth_from_selector( $nested );
		}

		$scope_html = $html;
		$scope_off  = 0;
		if ( ! $skip_nested && $nested !== '' ) {
			$scope = $this->resolve_search_scope_from_selector( $html, $nested );
			$scope_html = $scope['html'];
			$scope_off  = $scope['offset'];
		}
		// A long Elementor path often misses (nth-of-type drift). The widget class
		// is still a unique parent — search there instead of the first page-wide twin.
		$parent_hint = isset( $payload['parent_hint'] ) ? (string) $payload['parent_hint'] : '';
		if ( $parent_hint !== '' && $scope_html === $html ) {
			$chunk = $this->find_parent_chunk( $html, $parent_hint );
			if ( $chunk !== null ) {
				$scope_html = $chunk[0];
				$scope_off  = $chunk[1];
			}
		}

		$void    = array( 'img', 'input', 'br', 'hr', 'meta', 'link', 'source', 'area', 'col', 'embed', 'wbr' );
		$is_void = in_array( $search_tag, $void, true );
		$pattern = $is_void
			? '/<' . preg_quote( $search_tag, '/' ) . '\b[^>]*>/i'
			: '/<' . preg_quote( $search_tag, '/' ) . '\b[^>]*>.*?<\/' . preg_quote( $search_tag, '/' ) . '>/is';

		if ( ! preg_match_all( $pattern, $scope_html, $matches, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}

		$candidates = array();
		foreach ( $matches[0] as $i => $match ) {
			$candidate = $match[0];
			$pos       = $scope_off + $match[1];
			if ( $this->element_matches_identity( $candidate, $identity ) ) {
				$candidates[] = array( $candidate, $pos );
			}
		}

		if ( empty( $candidates ) ) {
			// Only fall back to positional match when there is exactly one tag of this type,
			// or when identity is empty and nth is set (last resort).
			if ( count( $matches[0] ) === 1 && empty( $identity ) ) {
				$candidates[] = array( $matches[0][0][0], $scope_off + $matches[0][0][1] );
			} elseif ( $nth > 0 && empty( $identity ) && isset( $matches[0][ $nth - 1 ] ) ) {
				$candidates[] = array( $matches[0][ $nth - 1 ][0], $scope_off + $matches[0][ $nth - 1 ][1] );
			} elseif ( ! $skip_nested && $nested !== '' && ! empty( $identity ) ) {
				// nth in nestedSelector can drift vs live HTML — retry by name/id on full document.
				return $this->patch_live_element_from_pair(
					$html,
					$orig,
					$fixed,
					$selector,
					array_merge( $payload, array( '_skip_nested' => true, 'nested_selector' => '' ) )
				);
			} else {
				return null;
			}
		}

		$idx = 0;
		if ( count( $candidates ) > 1 ) {
			if ( $nth > 0 && $nth <= count( $candidates ) ) {
				$idx = $nth - 1;
			} else {
				// nth-of-type from a deep selector is not an index into id twins.
				// Picking [0] renames the node SP marked keep. The later twin is the rename.
				$idx = count( $candidates ) - 1;
			}
		}
		$candidate = $candidates[ $idx ][0];
		$pos       = $candidates[ $idx ][1];

		// Tag rename (e.g. h4→h2) always needs a full element swap.
		$fixed_trim = trim( $fixed );
		$orig_trim  = trim( $orig );
		$only_attrs = false;
		if ( $search_tag === $fixed_tag
			&& $orig_trim !== ''
			&& preg_match( '/^<\s*' . preg_quote( $search_tag, '/' ) . '\b[^>]*>/is', $orig_trim, $o_open )
			&& preg_match( '/^<\s*' . preg_quote( $fixed_tag, '/' ) . '\b[^>]*>/is', $fixed_trim, $f_open )
		) {
			$o_rest = substr( $orig_trim, strlen( $o_open[0] ) );
			$f_rest = substr( $fixed_trim, strlen( $f_open[0] ) );
			// Same inner content (ignore whitespace) → attr-only patch on live opening tag.
			if ( preg_replace( '/\s+/', '', $o_rest ) === preg_replace( '/\s+/', '', $f_rest ) ) {
				$only_attrs = true;
			}
		}

		if ( $only_attrs || ( $is_void && $this->is_attr_only_change( $orig_attrs, $fixed_attrs ) ) ) {
			$targets = array( array( $candidate, $pos ) );
			if ( $only_attrs && ! empty( $identity['mfp_src'] ) && count( $candidates ) > 1 ) {
				$targets = $candidates;
			}
			usort(
				$targets,
				static function ( $a, $b ) {
					return $b[1] - $a[1];
				}
			);
			$result = $html;
			foreach ( $targets as $target ) {
				$target_html = $target[0];
				$target_pos  = $target[1];
				if ( ! preg_match( '/^<[^>]+>/is', $target_html, $live_open, PREG_OFFSET_CAPTURE ) ) {
					continue;
				}
				$live_tag = $live_open[0][0];
				$new_tag  = $this->apply_attr_diff_to_opening_tag( $live_tag, $orig_attrs, $fixed_attrs );
				if ( ! is_string( $new_tag ) || $new_tag === $live_tag ) {
					continue;
				}
				$result = substr_replace( $result, $new_tag, $target_pos, strlen( $live_tag ) );
			}
			return $result !== $html ? $result : null;
		}

		// Wrap (li → <ul><li>…</li></ul>): use SP fixedHtml, do not rename the tag.
		if ( $search_tag !== $fixed_tag && ! $is_void
			&& $this->is_wrap_fixed_html( $orig, $fixed, $search_tag )
		) {
			return substr_replace( $html, $fixed_trim, $pos, strlen( $candidate ) );
		}

		// Tag rename: rebuild wrappers, keep LIVE inner HTML (Node rule — do not wipe nested fixes).
		if ( $search_tag !== $fixed_tag && ! $is_void ) {
			if ( ! preg_match( '/^<[^>]+>([\s\S]*)<\/' . preg_quote( $search_tag, '/' ) . '\s*>$/is', $candidate, $parts ) ) {
				return null;
			}
			$live_inner = $parts[1];
			$open       = '<' . $fixed_tag;
			foreach ( $fixed_attrs as $name => $val ) {
				$open .= ' ' . $name . '="' . esc_attr( $val ) . '"';
			}
			// Carry live attrs that the fix did not mention.
			if ( preg_match( '/^<[^>]+>/', $candidate, $lo ) ) {
				$live_attrs = $this->parse_attrs( substr( $lo[0], strlen( '<' . $search_tag ), -1 ) );
				foreach ( $live_attrs as $name => $val ) {
					if ( ! array_key_exists( $name, $fixed_attrs ) && ! array_key_exists( $name, $orig_attrs ) ) {
						$open .= ' ' . $name . '="' . esc_attr( $val ) . '"';
					} elseif ( ! array_key_exists( $name, $fixed_attrs ) && array_key_exists( $name, $orig_attrs )
						&& (string) $orig_attrs[ $name ] === (string) $val ) {
						$open .= ' ' . $name . '="' . esc_attr( $val ) . '"';
					}
				}
			}
			$open   .= '>';
			$rebuilt = $open . $live_inner . '</' . $fixed_tag . '>';
			return substr_replace( $html, $rebuilt, $pos, strlen( $candidate ) );
		}

		// Nested live children: attr-diff opening tag, except list/dl structural rewrites
		// (div→li, p→dt/dd) where inner text still matches the snapshot.
		if ( preg_match( '/<[a-z][a-z0-9]*\b/i', preg_replace( '/^<[^>]+>/', '', $candidate ) ) ) {
			if ( $this->can_swap_structural_container( $search_tag, $orig, $candidate ) ) {
				return substr_replace( $html, $fixed_trim, $pos, strlen( $candidate ) );
			}
			if ( ! preg_match( '/^<[^>]+>/is', $candidate, $live_open ) ) {
				return null;
			}
			$new_tag = $this->apply_attr_diff_to_opening_tag( $live_open[0], $orig_attrs, $fixed_attrs );
			if ( ! is_string( $new_tag ) || $new_tag === $live_open[0] ) {
				return null;
			}
			return substr_replace( $html, $new_tag, $pos, strlen( $live_open[0] ) );
		}

		// Leaf full swap (text-only / void) — safe.
		return substr_replace( $html, $fixed_trim, $pos, strlen( $candidate ) );
	}

	/**
	 * Apply orig→fixed attribute delta onto a live opening tag (later fix wins on conflict).
	 *
	 * @param string $live_tag
	 * @param array  $orig_attrs
	 * @param array  $fixed_attrs
	 * @return string
	 */
	private function apply_attr_diff_to_opening_tag( $live_tag, array $orig_attrs, array $fixed_attrs ) {
		$new_tag = $live_tag;
		$names   = array_unique( array_merge( array_keys( $orig_attrs ), array_keys( $fixed_attrs ) ) );
		foreach ( $names as $name ) {
			$orig_val  = array_key_exists( $name, $orig_attrs ) ? (string) $orig_attrs[ $name ] : null;
			$fixed_val = array_key_exists( $name, $fixed_attrs ) ? (string) $fixed_attrs[ $name ] : null;
			if ( $orig_val === $fixed_val ) {
				continue;
			}
			$re = '/(?<![\w-])' . preg_quote( $name, '/' ) . '\s*=\s*["\'][^"\']*["\']/i';
			if ( $fixed_val === null ) {
				$new_tag = preg_replace( $re, '', $new_tag, 1 );
				continue;
			}
			if ( preg_match( $re, $new_tag ) ) {
				$new_tag = preg_replace( $re, $name . '="' . esc_attr( $fixed_val ) . '"', $new_tag, 1 );
			} else {
				$new_tag = substr( $new_tag, 0, -1 ) . ' ' . $name . '="' . esc_attr( $fixed_val ) . '">';
			}
		}
		return is_string( $new_tag ) ? $new_tag : $live_tag;
	}

	/**
	 * SP wrapped the node (e.g. orphan <li> → <ul><li>…</li></ul>).
	 *
	 * @param string $orig
	 * @param string $fixed
	 * @param string $inner_tag
	 * @return bool
	 */
	private function is_wrap_fixed_html( $orig, $fixed, $inner_tag ) {
		$inner_tag = strtolower( (string) $inner_tag );
		if ( $inner_tag === '' || ! preg_match( '/<' . preg_quote( $inner_tag, '/' ) . '\b/i', (string) $fixed ) ) {
			return false;
		}
		$orig_text  = $this->norm_text( $orig );
		$fixed_text = $this->norm_text( $fixed );
		return $orig_text !== '' && $orig_text === $fixed_text;
	}

	/**
	 * Allow wholesale inner rewrite for list/dl containers when live text still matches snapshot.
	 *
	 * @param string $tag
	 * @param string $orig
	 * @param string $candidate
	 * @return bool
	 */
	private function can_swap_structural_container( $tag, $orig, $candidate ) {
		$tag = strtolower( (string) $tag );
		if ( ! in_array( $tag, array( 'ul', 'ol', 'dl', 'li' ), true ) ) {
			return false;
		}
		$orig_text = $this->norm_text( $orig );
		$live_text = $this->norm_text( $candidate );
		return $orig_text !== '' && $orig_text === $live_text;
	}

	/**
	 * @param array $orig_attrs
	 * @param array $fixed_attrs
	 * @return bool
	 */
	private function is_attr_only_change( array $orig_attrs, array $fixed_attrs ) {
		$keys = array_unique( array_merge( array_keys( $orig_attrs ), array_keys( $fixed_attrs ) ) );
		foreach ( $keys as $k ) {
			if ( $k === 'class' ) {
				continue;
			}
			$o = isset( $orig_attrs[ $k ] ) ? (string) $orig_attrs[ $k ] : null;
			$f = isset( $fixed_attrs[ $k ] ) ? (string) $fixed_attrs[ $k ] : null;
			if ( $o !== $f ) {
				// any attr change counts; void elements have no inner HTML
				return true;
			}
		}
		return ! empty( $fixed_attrs );
	}

	/**
	 * @param string $candidate
	 * @param array  $identity
	 * @return bool
	 */
	private function element_matches_identity( $candidate, array $identity ) {
		if ( empty( $identity ) ) {
			return false;
		}
		$required = 0;
		if ( ! empty( $identity['id'] ) ) {
			$required++;
			if ( ! preg_match( '/(?<![\w-])id\s*=\s*["\']' . preg_quote( $identity['id'], '/' ) . '["\']/i', $candidate ) ) {
				return false;
			}
		}
		if ( ! empty( $identity['name'] ) ) {
			$required++;
			if ( ! preg_match( '/\bname=["\']' . preg_quote( $identity['name'], '/' ) . '["\']/i', $candidate ) ) {
				return false;
			}
		}
		if ( ! empty( $identity['type'] ) ) {
			$required++;
			if ( ! preg_match( '/\btype=["\']' . preg_quote( $identity['type'], '/' ) . '["\']/i', $candidate ) ) {
				return false;
			}
		}
		if ( ! empty( $identity['data_id'] ) ) {
			$required++;
			if ( ! preg_match( '/(?<![\w-])data-id\s*=\s*["\']' . preg_quote( $identity['data_id'], '/' ) . '["\']/i', $candidate ) ) {
				return false;
			}
		}
		if ( ! empty( $identity['placeholder'] ) ) {
			$required++;
			if ( ! preg_match( '/\bplaceholder=["\']' . preg_quote( $identity['placeholder'], '/' ) . '["\']/i', $candidate ) ) {
				return false;
			}
		}
		if ( ! empty( $identity['href'] ) ) {
			$required++;
			if ( ! preg_match( '/\bhref=["\']([^"\']*)["\']/i', $candidate, $hm ) ) {
				return false;
			}
			$href = html_entity_decode( $hm[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			if ( $href !== $identity['href'] ) {
				return false;
			}
		}
		if ( ! empty( $identity['mfp_src'] ) ) {
			$required++;
			if ( ! preg_match( '/\bdata-mfp-src=["\']' . preg_quote( $identity['mfp_src'], '/' ) . '["\']/i', $candidate ) ) {
				return false;
			}
		}
		if ( ! empty( $identity['text'] ) && strlen( $identity['text'] ) >= 2 ) {
			$required++;
			$cand_text = $this->norm_text( $candidate );
			$want      = $this->norm_text( $identity['text'] );
			if ( $cand_text !== $want && ( $want === '' || strpos( $cand_text, $want ) === false ) ) {
				return false;
			}
		}
		if ( ! empty( $identity['src_base'] ) ) {
			$required++;
			if ( strpos( $candidate, $identity['src_base'] ) === false ) {
				return false;
			}
		}
		if ( ! empty( $identity['stable_class'] ) ) {
			$required++;
			if ( ! preg_match( '/\bclass=["\'][^"\']*\b' . preg_quote( $identity['stable_class'], '/' ) . '\b/i', $candidate ) ) {
				return false;
			}
		}
		return $required > 0;
	}

	/**
	 * Normalize text for identity compare (entities + whitespace).
	 *
	 * @param string $html_or_text
	 * @return string
	 */
	private function norm_text( $html_or_text ) {
		$t = preg_replace( '/<[^>]+>/', ' ', (string) $html_or_text );
		$t = html_entity_decode( wp_strip_all_tags( (string) $t ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( preg_replace( '/\s+/u', ' ', $t ) );
	}

	/**
	 * Parse one nestedSelector segment (e.g. div.section:nth-of-type(11)).
	 *
	 * @param string $segment
	 * @return array{tag:string,id:string,classes:string[],nth:int}
	 */
	private function parse_selector_segment( $segment ) {
		$segment = trim( (string) $segment );
		$tag     = '';
		$id      = '';
		$classes = array();
		$nth     = 0;
		if ( preg_match( '/^([a-z][a-z0-9]*)/i', $segment, $tm ) ) {
			$tag = strtolower( $tm[1] );
		}
		if ( preg_match( '/#([a-zA-Z][\w-]*)/', $segment, $im ) ) {
			$id = $im[1];
		}
		if ( preg_match_all( '/\.([a-zA-Z0-9_-]+)/', $segment, $cm ) ) {
			$classes = $cm[1];
		}
		if ( preg_match( '/:nth-(?:of-type|child)\((\d+)\)/i', $segment, $nm ) ) {
			$nth = (int) $nm[1];
		}
		return array(
			'tag'     => $tag,
			'id'      => $id,
			'classes' => $classes,
			'nth'     => $nth,
		);
	}

	/**
	 * @param string $opening
	 * @param array  $spec
	 * @return bool
	 */
	private function segment_matches_opening_tag( $opening, array $spec ) {
		if ( $spec['tag'] !== '' && ! preg_match( '/^<\s*' . preg_quote( $spec['tag'], '/' ) . '\b/i', $opening ) ) {
			return false;
		}
		if ( $spec['id'] !== '' && ! preg_match( '/\bid=["\']' . preg_quote( $spec['id'], '/' ) . '["\']/i', $opening ) ) {
			return false;
		}
		foreach ( $spec['classes'] as $cls ) {
			if ( ! preg_match( '/\bclass=["\'][^"\']*\b' . preg_quote( $cls, '/' ) . '\b/i', $opening ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Direct child elements inside a parent's inner HTML.
	 *
	 * @param string $inner_html
	 * @param int    $base_offset absolute offset where inner_html starts in full doc
	 * @return array<int,array{opening:string,pos:int,inner:string,inner_pos:int,tag:string}>
	 */
	private function get_direct_child_elements( $inner_html, $base_offset ) {
		$children = array();
		$len      = strlen( $inner_html );
		$pos      = 0;
		$void     = array( 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr' );
		while ( $pos < $len ) {
			if ( $inner_html[ $pos ] !== '<' ) {
				$pos++;
				continue;
			}
			if ( isset( $inner_html[ $pos + 1 ] ) && $inner_html[ $pos + 1 ] === '/' ) {
				break;
			}
			if ( ! preg_match( '/^<\s*([a-zA-Z][a-zA-Z0-9]*)\b([^>]*)>/', substr( $inner_html, $pos ), $m ) ) {
				$pos++;
				continue;
			}
			$opening = $m[0];
			$tag     = strtolower( $m[1] );
			$abs_pos = $base_offset + $pos;
			$pos    += strlen( $opening );
			if ( preg_match( '/\/\s*>$/', $opening ) || in_array( $tag, $void, true ) ) {
				$children[] = array(
					'opening'   => $opening,
					'pos'       => $abs_pos,
					'inner'     => '',
					'inner_pos' => $pos + $base_offset,
					'tag'       => $tag,
				);
				continue;
			}
			$end = $this->find_closing_tag_end( $inner_html, $abs_pos - $base_offset, $tag );
			if ( $end === null ) {
				break;
			}
			$close_len   = strlen( '</' . $tag . '>' );
			$inner_start = $pos;
			$inner_end   = $end - $close_len;
			$children[]  = array(
				'opening'   => $opening,
				'pos'       => $abs_pos,
				'inner'     => substr( $inner_html, $inner_start, max( 0, $inner_end - $inner_start ) ),
				'inner_pos' => $base_offset + $inner_start,
				'tag'       => $tag,
			);
			$pos = $end;
		}
		return $children;
	}

	/**
	 * Find one direct child matching a selector segment (nth-of-type by tag).
	 *
	 * @param string $inner_html
	 * @param int    $base_offset
	 * @param string $segment
	 * @return array{opening:string,pos:int,inner:string,inner_pos:int,tag:string}|null
	 */
	private function find_direct_child_for_segment( $inner_html, $base_offset, $segment ) {
		$hits = $this->find_all_direct_children_for_segment( $inner_html, $base_offset, $segment );
		return empty( $hits ) ? null : $hits[0];
	}

	/**
	 * All direct children matching a selector segment.
	 * nth-of-type limits to that sibling; otherwise every match (for backtracking).
	 *
	 * @return array<int,array{opening:string,pos:int,inner:string,inner_pos:int,tag:string}>
	 */
	private function find_all_direct_children_for_segment( $inner_html, $base_offset, $segment ) {
		$spec     = $this->parse_selector_segment( $segment );
		$children = $this->get_direct_child_elements( $inner_html, $base_offset );
		$hits     = array();
		$type_n   = 0;
		foreach ( $children as $child ) {
			if ( $spec['tag'] !== '' && $child['tag'] !== $spec['tag'] ) {
				continue;
			}
			if ( ! $this->segment_matches_opening_tag( $child['opening'], $spec ) ) {
				continue;
			}
			if ( $spec['tag'] !== '' ) {
				$type_n++;
				if ( $spec['nth'] > 0 && $type_n !== $spec['nth'] ) {
					continue;
				}
			}
			$hits[] = $child;
			if ( $spec['nth'] > 0 ) {
				break;
			}
		}
		return $hits;
	}

	/**
	 * Find first descendant matching segment (for document-root segments not direct under html).
	 *
	 * @param string $html
	 * @param int    $base_offset
	 * @param string $segment
	 * @return array{opening:string,pos:int,inner:string,inner_pos:int,tag:string}|null
	 */
	private function find_descendant_for_segment( $html, $base_offset, $segment ) {
		$hits = $this->find_all_descendants_for_segment( $html, $base_offset, $segment );
		return empty( $hits ) ? null : $hits[0];
	}

	/**
	 * All descendants matching a selector segment (document order).
	 *
	 * @return array<int,array{opening:string,pos:int,inner:string,inner_pos:int,tag:string}>
	 */
	private function find_all_descendants_for_segment( $html, $base_offset, $segment ) {
		$spec = $this->parse_selector_segment( $segment );
		$re   = $spec['tag'] !== ''
			? '/<\s*' . preg_quote( $spec['tag'], '/' ) . '\b[^>]*>/i'
			: '/<\s*([a-z][a-z0-9]*)\b[^>]*>/i';
		if ( ! preg_match_all( $re, $html, $all, PREG_OFFSET_CAPTURE ) ) {
			return array();
		}
		$hits   = array();
		$type_n = 0;
		$void   = array( 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr' );
		foreach ( $all[0] as $m ) {
			$opening = $m[0];
			if ( ! $this->segment_matches_opening_tag( $opening, $spec ) ) {
				continue;
			}
			if ( $spec['tag'] !== '' ) {
				$type_n++;
				if ( $spec['nth'] > 0 && $type_n !== $spec['nth'] ) {
					continue;
				}
			}
			$pos      = $m[1];
			$abs      = $base_offset + $pos;
			$tag_name = $spec['tag'];
			if ( $tag_name === '' && preg_match( '/^<\s*([a-z][a-z0-9]*)/i', $opening, $tm ) ) {
				$tag_name = strtolower( $tm[1] );
			}
			if ( preg_match( '/\/\s*>$/', $opening ) || in_array( $tag_name, $void, true ) ) {
				$hits[] = array(
					'opening'   => $opening,
					'pos'       => $abs,
					'inner'     => '',
					'inner_pos' => $abs + strlen( $opening ),
					'tag'       => $tag_name,
				);
			} else {
				$end = $this->find_closing_tag_end( $html, $pos, $tag_name );
				if ( $end === null ) {
					continue;
				}
				$inner_start = $pos + strlen( $opening );
				$inner_end   = $end - strlen( '</' . $tag_name . '>' );
				$hits[]      = array(
					'opening'   => $opening,
					'pos'       => $abs,
					'inner'     => substr( $html, $inner_start, max( 0, $inner_end - $inner_start ) ),
					'inner_pos' => $base_offset + $inner_start,
					'tag'       => $tag_name,
				);
			}
			if ( $spec['nth'] > 0 ) {
				break;
			}
		}
		return $hits;
	}

	/**
	 * Locate target element opening tag via nestedSelector path (Node Phase 1).
	 *
	 * @param string $html
	 * @param string $nested_selector
	 * @param string $expected_tag
	 * @return array{opening:string,pos:int,inner:string,inner_pos:int}|null
	 */
	private function locate_by_nested_selector( $html, $nested_selector, $expected_tag = '' ) {
		$parts = array_values( array_filter( array_map( 'trim', preg_split( '/\s*>\s*/', (string) $nested_selector ) ) ) );
		if ( empty( $parts ) ) {
			return null;
		}
		return $this->walk_nested_selector_parts( $html, 0, $parts, 0, $expected_tag );
	}

	/**
	 * Walk a > combinator path, backtracking when an intermediate segment
	 * (e.g. div.section) matches more than once.
	 *
	 * @param string   $inner_html
	 * @param int      $inner_base
	 * @param string[] $parts
	 * @param int      $index
	 * @param string   $expected_tag
	 * @return array{opening:string,pos:int,inner:string,inner_pos:int,tag:string}|null
	 */
	private function walk_nested_selector_parts( $inner_html, $inner_base, array $parts, $index, $expected_tag ) {
		$last_idx = count( $parts ) - 1;
		$segment  = $parts[ $index ];
		if ( $index === 0 ) {
			$hits = $this->find_all_descendants_for_segment( $inner_html, $inner_base, $segment );
			if ( empty( $hits ) ) {
				$hits = $this->find_all_direct_children_for_segment( $inner_html, $inner_base, $segment );
			}
		} else {
			$hits = $this->find_all_direct_children_for_segment( $inner_html, $inner_base, $segment );
		}
		if ( empty( $hits ) ) {
			return null;
		}
		if ( $index === $last_idx ) {
			$matched = array();
			foreach ( $hits as $target ) {
				if ( $expected_tag !== '' && $target['tag'] !== strtolower( $expected_tag ) ) {
					continue;
				}
				$matched[] = $target;
			}
			if ( empty( $matched ) ) {
				return null;
			}
			$spec = $this->parse_selector_segment( $segment );
			// Class-only / tag-only without nth is ambiguous when several match
			// (e.g. two a.ekit-team-popup). Let identity matching handle twins.
			if ( count( $matched ) > 1 && $spec['nth'] <= 0 && $spec['id'] === '' ) {
				return null;
			}
			return $matched[0];
		}
		foreach ( $hits as $hit ) {
			$found = $this->walk_nested_selector_parts( $hit['inner'], $hit['inner_pos'], $parts, $index + 1, $expected_tag );
			if ( $found !== null ) {
				return $found;
			}
		}
		return null;
	}

	/**
	 * Inner HTML scope for searching the target (all but last nestedSelector segment).
	 *
	 * @param string $html
	 * @param string $nested_selector
	 * @return array{html:string,offset:int}
	 */
	private function resolve_search_scope_from_selector( $html, $nested_selector ) {
		$parts = array_values( array_filter( array_map( 'trim', preg_split( '/\s*>\s*/', (string) $nested_selector ) ) ) );
		if ( count( $parts ) <= 1 ) {
			return array( 'html' => $html, 'offset' => 0 );
		}
		$parent_parts = array_slice( $parts, 0, -1 );
		$last         = $parts[ count( $parts ) - 1 ];
		$parent_hits  = $this->collect_selector_terminals( $html, 0, $parent_parts, 0 );
		foreach ( $parent_hits as $parent ) {
			$child = $this->find_direct_child_for_segment( $parent['inner'], $parent['inner_pos'], $last );
			if ( $child !== null ) {
				return array(
					'html'   => $parent['inner'],
					'offset' => $parent['inner_pos'],
				);
			}
		}
		return array( 'html' => $html, 'offset' => 0 );
	}

	/**
	 * All nodes matching a full > path (backtracking).
	 *
	 * @param string   $inner_html
	 * @param int      $inner_base
	 * @param string[] $parts
	 * @param int      $index
	 * @return array<int,array{opening:string,pos:int,inner:string,inner_pos:int,tag:string}>
	 */
	private function collect_selector_terminals( $inner_html, $inner_base, array $parts, $index ) {
		if ( empty( $parts ) ) {
			return array();
		}
		$last_idx = count( $parts ) - 1;
		$segment  = $parts[ $index ];
		if ( $index === 0 ) {
			$hits = $this->find_all_descendants_for_segment( $inner_html, $inner_base, $segment );
			if ( empty( $hits ) ) {
				$hits = $this->find_all_direct_children_for_segment( $inner_html, $inner_base, $segment );
			}
		} else {
			$hits = $this->find_all_direct_children_for_segment( $inner_html, $inner_base, $segment );
		}
		if ( $index === $last_idx ) {
			return $hits;
		}
		$out = array();
		foreach ( $hits as $hit ) {
			$out = array_merge(
				$out,
				$this->collect_selector_terminals( $hit['inner'], $hit['inner_pos'], $parts, $index + 1 )
			);
		}
		return $out;
	}

	/**
	 * Patch a located element using orig→fixed diff (attr-only or leaf swap).
	 *
	 * @param string $html
	 * @param array  $located
	 * @param string $orig
	 * @param string $fixed
	 * @return string|null
	 */
	private function patch_element_at_opening( $html, array $located, $orig, $fixed ) {
		$pos       = $located['pos'];
		$opening   = $located['opening'];
		$orig_trim = trim( $orig );
		$fixed_trim = trim( $fixed );
		if ( ! preg_match( '/^<\s*([a-z][a-z0-9]*)\b([^>]*)>/is', $orig_trim, $om ) ) {
			return null;
		}
		if ( ! preg_match( '/^<\s*([a-z][a-z0-9]*)\b([^>]*)>/is', $fixed_trim, $fm ) ) {
			return null;
		}
		$orig_attrs  = $this->parse_attrs( $om[2] );
		$fixed_attrs = $this->parse_attrs( $fm[2] );
		$o_rest      = substr( $orig_trim, strlen( $om[0] ) );
		$f_rest      = substr( $fixed_trim, strlen( $fm[0] ) );
		$orig_tag    = strtolower( $om[1] );
		$fixed_tag   = strtolower( $fm[1] );
		// div→ul (orphan listitem): same text, different wrapper. A non-greedy
		// match stops at the first inner </div> and then skips the rename.
		if ( $orig_tag !== $fixed_tag && isset( $located['inner'], $located['tag'] )
			&& strtolower( (string) $located['tag'] ) === $orig_tag
		) {
			$orig_body  = preg_replace( '/<\/' . preg_quote( $orig_tag, '/' ) . '\s*>\s*$/i', '', $o_rest );
			$fixed_body = preg_replace( '/<\/' . preg_quote( $fixed_tag, '/' ) . '\s*>\s*$/i', '', $f_rest );
			if ( $this->norm_text( (string) $orig_body ) !== ''
				&& $this->norm_text( (string) $orig_body ) === $this->norm_text( (string) $fixed_body )
			) {
				$live_inner = (string) $located['inner'];
				$new_open   = preg_replace( '/^<\s*' . preg_quote( $orig_tag, '/' ) . '\b/i', '<' . $fixed_tag, $opening, 1 );
				$new_open   = $this->apply_attr_diff_to_opening_tag( $new_open, $orig_attrs, $fixed_attrs );
				$close_at   = $pos + strlen( $opening ) + strlen( $live_inner );
				if ( is_string( $new_open ) && preg_match( '/^<\/' . preg_quote( $orig_tag, '/' ) . '\s*>/i', substr( $html, $close_at ), $cm ) ) {
					$rebuilt = $new_open . $live_inner . '</' . $fixed_tag . '>';
					return substr_replace( $html, $rebuilt, $pos, strlen( $opening ) + strlen( $live_inner ) + strlen( $cm[0] ) );
				}
			}
		}
		if ( preg_replace( '/\s+/', '', $o_rest ) === preg_replace( '/\s+/', '', $f_rest ) ) {
			$new_open = $this->apply_attr_diff_to_opening_tag( $opening, $orig_attrs, $fixed_attrs );
			if ( ! is_string( $new_open ) || $new_open === $opening ) {
				return null;
			}
			return substr_replace( $html, $new_open, $pos, strlen( $opening ) );
		}
		// ul/ol/dl/li inner rewrite (div.section-title → li wrapping the nested list).
		// Match on text, using the real element end. A non-greedy </ul> stops at the
		// inner list and leaves the title div in place when whitespace drifted.
		if ( $orig_tag === $fixed_tag
			&& in_array( $orig_tag, array( 'ul', 'ol', 'dl', 'li' ), true )
			&& isset( $located['inner'] )
			&& $this->norm_text( $orig_trim ) !== ''
			&& $this->norm_text( $orig_trim ) === $this->norm_text( $fixed_trim )
			&& $this->norm_text( $orig_trim ) === $this->norm_text( $opening . (string) $located['inner'] )
		) {
			$live_inner = (string) $located['inner'];
			$close_at   = $pos + strlen( $opening ) + strlen( $live_inner );
			if ( preg_match( '/^<\/' . preg_quote( $orig_tag, '/' ) . '\s*>/i', substr( $html, $close_at ), $cm ) ) {
				return substr_replace( $html, $fixed_trim, $pos, strlen( $opening ) + strlen( $live_inner ) + strlen( $cm[0] ) );
			}
		}
		// Leaf element — replace full element if live still matches orig snapshot closely.
		if ( preg_match( '/^<\s*' . preg_quote( strtolower( $om[1] ), '/' ) . '\b[^>]*>[\s\S]*<\/' . preg_quote( strtolower( $om[1] ), '/' ) . '\s*>$/is', $orig_trim ) ) {
			$void = array( 'img', 'input', 'br', 'hr', 'meta', 'link', 'source', 'area', 'col', 'embed', 'wbr' );
			if ( ! in_array( strtolower( $om[1] ), $void, true ) ) {
				$tag_re = preg_quote( strtolower( $om[1] ), '/' );
				if ( preg_match( '/^<' . $tag_re . '\b[^>]*>([\s\S]*?)<\/' . $tag_re . '\s*>$/is', $orig_trim, $parts ) ) {
					$live_after = substr( $html, $pos, min( 4000, strlen( $html ) - $pos ) );
					if ( preg_match( '/^<' . $tag_re . '\b[^>]*>([\s\S]*?)<\/' . $tag_re . '\s*>/is', $live_after, $live_m ) ) {
						$full_live = $live_m[0];
						if ( $this->norm_text( $live_m[1] ) === $this->norm_text( $parts[1] ) || strpos( $html, $orig_trim ) !== false ) {
							return substr_replace( $html, $fixed_trim, $pos, strlen( $full_live ) );
						}
					}
				}
			}
		}
		$new_open = $this->apply_attr_diff_to_opening_tag( $opening, $orig_attrs, $fixed_attrs );
		if ( is_string( $new_open ) && $new_open !== $opening ) {
			return substr_replace( $html, $new_open, $pos, strlen( $opening ) );
		}
		return null;
	}

	/**
	 * @return array{id?:string,name?:string,type?:string,placeholder?:string,text?:string,src_base?:string,href?:string}
	 */
	private function identity_hints( $orig, $fixed, $selector ) {
		$src_html = $orig !== '' ? $orig : $fixed;
		$hints    = array();
		$root_attrs = '';
		if ( preg_match( '/^<\s*[a-z][a-z0-9]*\b([^>]*)>/is', ltrim( (string) $src_html ), $om ) ) {
			$root_attrs = $om[1];
		}
		if ( $root_attrs !== '' && preg_match( '/(?<![\w-])id\s*=\s*["\']([^"\']+)["\']/i', $root_attrs, $m ) ) {
			$hints['id'] = $m[1];
		} elseif ( preg_match( '/#([A-Za-z][\w-]*)/', (string) $selector, $m ) ) {
			// Only if last segment.
			$parts = preg_split( '/\s*[>+~\s]\s*/', (string) $selector );
			$last  = is_array( $parts ) ? trim( (string) end( $parts ) ) : '';
			if ( $last !== '' && preg_match( '/#([A-Za-z][\w-]*)/', $last, $lm ) ) {
				$hints['id'] = $lm[1];
			}
		}
		if ( $root_attrs !== '' && preg_match( '/(?<![\w-])data-id\s*=\s*["\']([^"\']+)["\']/i', $root_attrs, $dm ) ) {
			$hints['data_id'] = $dm[1];
		}
		if ( preg_match( '/\bname=["\']([^"\']+)["\']/i', $src_html, $m ) ) {
			$hints['name'] = $m[1];
		}
		if ( $root_attrs !== '' && preg_match( '/(?<![\w-])type\s*=\s*["\']([^"\']+)["\']/i', $root_attrs, $m ) ) {
			$hints['type'] = $m[1];
		}
		if ( preg_match( '/\bplaceholder=["\']([^"\']+)["\']/i', $src_html, $m ) ) {
			$hints['placeholder'] = $m[1];
		}
		if ( preg_match( '/\bsrc=["\']([^"\']+)["\']/i', $src_html, $m ) ) {
			$base = basename( (string) wp_parse_url( $m[1], PHP_URL_PATH ) );
			if ( $base !== '' ) {
				$hints['src_base'] = $base;
			}
		}
		if ( preg_match( '/\bhref=["\']([^"\']+)["\']/i', $src_html, $hm ) ) {
			$hints['href'] = html_entity_decode( $hm[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		if ( preg_match( '/\bdata-mfp-src=["\']([^"\']+)["\']/i', $src_html, $mm ) ) {
			$hints['mfp_src'] = html_entity_decode( $mm[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		$text = $this->norm_text( $src_html );
		if ( strlen( $text ) >= 2 && strlen( $text ) <= 160 ) {
			$hints['text'] = $text;
		}
		if ( preg_match( '/\bclass=["\']([^"\']+)["\']/i', $src_html, $cm ) ) {
			foreach ( preg_split( '/\s+/', $cm[1] ) as $cls ) {
				$cls = trim( $cls );
				if ( $cls === '' || preg_match( '/^wp-container-/i', $cls ) || preg_match( '/-is-layout-[a-f0-9]+$/i', $cls ) ) {
					continue;
				}
				if ( preg_match( '/^(btn|button|wp-block-navigation|hidden-div)$/i', $cls )
					|| preg_match( '/^elementor-/i', $cls )
					|| preg_match( '/^elementskit-/i', $cls )
					|| preg_match( '/^ekit-/i', $cls )
					|| preg_match( '/^wp-image-\d+$/i', $cls )
				) {
					$hints['stable_class'] = $cls;
					break;
				}
			}
		}
		return $hints;
	}

	/**
	 * @param string $selector
	 * @return int 1-based nth-child or 0
	 */
	private function nth_from_selector( $selector ) {
		$parts = preg_split( '/\s*[>+~\s]\s*/', (string) $selector );
		$last  = is_array( $parts ) ? trim( (string) end( $parts ) ) : '';
		if ( $last !== '' && preg_match( '/:nth-(?:of-type|child)\((\d+)\)/i', $last, $m ) ) {
			return (int) $m[1];
		}
		return 0;
	}

	/**
	 * @param string $attr_string
	 * @return array<string,string>
	 */
	private function parse_attrs( $attr_string ) {
		$out = array();
		if ( preg_match_all( '/([a-zA-Z_:][-a-zA-Z0-9_:.]*)\s*=\s*"([^"]*)"/', (string) $attr_string, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $row ) {
				$out[ strtolower( $row[1] ) ] = $row[2];
			}
		}
		if ( preg_match_all( "/([a-zA-Z_:][-a-zA-Z0-9_:.]*)\s*=\s*'([^']*)'/", (string) $attr_string, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $row ) {
				$out[ strtolower( $row[1] ) ] = $row[2];
			}
		}
		if ( preg_match_all( '/\b(required|disabled|checked|readonly|multiple|selected|autofocus|novalidate)\b/i', (string) $attr_string, $bm ) ) {
			foreach ( $bm[1] as $bool ) {
				$out[ strtolower( $bool ) ] = '';
			}
		}
		return $out;
	}

	/**
	 * @return array<int,array{0:string,1:string}>
	 */
	private function html_variants( $orig, $fixed ) {
		$pairs = array( array( $orig, $fixed ) );
		if ( $orig === '' ) {
			return $pairs;
		}
		$od = html_entity_decode( $orig, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$fd = html_entity_decode( $fixed, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$pairs[] = array( $od, $fd );
		$pairs[] = array( str_replace( '"', "'", $od ), str_replace( '"', "'", $fd ) );
		// Live WP often stores apostrophes as &#039;
		$pairs[] = array(
			str_replace( array( "'", '’' ), '&#039;', $od ),
			str_replace( array( "'", '’' ), '&#039;', $fd ),
		);
		$pairs[] = array(
			htmlspecialchars( $od, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			htmlspecialchars( $fd, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
		);
		$out  = array();
		$seen = array();
		foreach ( $pairs as $p ) {
			$key = $p[0] . "\0" . $p[1];
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$out[]        = $p;
		}
		return $out;
	}

	/**
	 * @return string|null
	 */
	private function replace_in_parent( $html, $orig, $fixed, $parent_hint, $text ) {
		$chunk = $this->find_parent_chunk( $html, $parent_hint );
		if ( $chunk === null ) {
			// Fallback: older shallow match for anchors/spans.
			$hint_q = preg_quote( $parent_hint, '/' );
			foreach ( array( 'a', 'span', 'div', 'li', 'button' ) as $ptag ) {
				$pattern = '/<' . $ptag . '\b[^>]*\b' . $hint_q . '\b[^>]*>.*?<\/' . $ptag . '>/is';
				if ( ! preg_match_all( $pattern, $html, $ms, PREG_OFFSET_CAPTURE ) ) {
					continue;
				}
				foreach ( $ms[0] as $m ) {
					$piece = $m[0];
					$pos   = $m[1];
					$new   = $piece;
					if ( $orig !== '' && strpos( $piece, $orig ) !== false ) {
						$new = str_replace( $orig, $fixed, $piece );
					} elseif ( $text !== '' ) {
						$child_re = '/<(span|a)\b[^>]*>\s*' . preg_quote( $text, '/' ) . '\s*<\/\1>/i';
						$patched  = preg_replace( $child_re, $fixed, $piece, 1, $c );
						if ( is_string( $patched ) && $c > 0 ) {
							$new = $patched;
						}
					}
					if ( $new !== $piece ) {
						return substr_replace( $html, $new, $pos, strlen( $piece ) );
					}
				}
			}
			return null;
		}

		$piece = $chunk[0];
		$pos   = $chunk[1];
		$new   = $piece;
		if ( $orig !== '' && strpos( $piece, $orig ) !== false ) {
			$new = str_replace( $orig, $fixed, $piece );
		} else {
			foreach ( $this->html_variants( $orig, $fixed ) as $pair ) {
				if ( $pair[0] !== '' && strpos( $piece, $pair[0] ) !== false ) {
					$new = str_replace( $pair[0], $pair[1], $piece );
					break;
				}
			}
		}
		if ( $new === $piece && $text !== '' ) {
			$child_re = '/<(span|a|nav|h[1-6])\b([^>]*)>\s*' . preg_quote( $text, '/' ) . '\s*<\/\1>/i';
			$patched  = preg_replace( $child_re, $fixed, $piece, 1, $c );
			if ( is_string( $patched ) && $c > 0 ) {
				$new = $patched;
			} else {
				// Entity-tolerant heading rename inside parent (h3→h2 etc.).
				$renamed = $this->rename_heading_in_html( $piece, $orig, $fixed );
				if ( is_string( $renamed ) && $renamed !== $piece ) {
					$new = $renamed;
				}
			}
		}
		if ( $new !== $piece ) {
			return substr_replace( $html, $new, $pos, strlen( $piece ) );
		}
		return null;
	}

	/**
	 * Rename a heading tag (h3→h2) by matching class + normalized text.
	 * Tolerates &#039; vs ' and whitespace differences from SP snapshots.
	 *
	 * @param string $html
	 * @param string $orig
	 * @param string $fixed
	 * @return string
	 */
	private function rename_heading_in_html( $html, $orig, $fixed ) {
		if ( ! preg_match( '/^<\s*(h[1-6])\b/i', ltrim( $orig ), $om ) ) {
			return $html;
		}
		if ( ! preg_match( '/^<\s*(h[1-6])\b([^>]*)>/is', ltrim( $fixed ), $fm ) ) {
			return $html;
		}
		$from = strtolower( $om[1] );
		$to   = strtolower( $fm[1] );
		if ( $from === $to ) {
			return $html;
		}

		$want_text = $this->norm_text( $orig );
		$class     = '';
		if ( preg_match( '/\bclass=["\']([^"\']+)["\']/i', $orig, $cm ) ) {
			foreach ( preg_split( '/\s+/', trim( $cm[1] ) ) as $cls ) {
				if ( $cls !== '' && ! preg_match( '/^(elementor-size-|ekit_heading_)/i', $cls ) ) {
					$class = $cls;
					break;
				}
			}
		}

		$tag_re = preg_quote( $from, '/' );
		if ( ! preg_match_all( '/<' . $tag_re . '\b[^>]*>.*?<\/' . $tag_re . '>/is', $html, $all, PREG_OFFSET_CAPTURE ) ) {
			return $html;
		}

		foreach ( $all[0] as $m ) {
			$full = $m[0];
			$pos  = $m[1];
			if ( $class !== '' && ! preg_match( '/\bclass=["\'][^"\']*\b' . preg_quote( $class, '/' ) . '\b/i', $full ) ) {
				continue;
			}
			if ( $want_text !== '' && $this->norm_text( $full ) !== $want_text ) {
				// Allow contains for minor suffix differences.
				if ( strpos( $this->norm_text( $full ), $want_text ) === false ) {
					continue;
				}
			}
			$replaced = preg_replace( '/^<' . $tag_re . '\b/i', '<' . $to, $full, 1 );
			$replaced = preg_replace( '/<\/' . $tag_re . '\s*>$/i', '</' . $to . '>', $replaced, 1 );
			if ( ! is_string( $replaced ) || $replaced === $full ) {
				continue;
			}
			return substr_replace( $html, $replaced, $pos, strlen( $full ) );
		}
		return $html;
	}

	/**
	 * @param string $html
	 * @param array  $payload
	 * @return string
	 */
	private function apply_html_lang( $html, array $payload ) {
		$lang = isset( $payload['lang'] ) ? (string) $payload['lang'] : '';
		if ( $lang === '' ) {
			return $html;
		}
		if ( preg_match( '/<html\b[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE ) ) {
			$tag = $m[0][0];
			$pos = $m[0][1];
			if ( preg_match( '/\blang=["\'][^"\']*["\']/i', $tag ) ) {
				$new = preg_replace( '/\blang=["\'][^"\']*["\']/i', 'lang="' . esc_attr( $lang ) . '"', $tag, 1 );
			} else {
				$new = substr( $tag, 0, -1 ) . ' lang="' . esc_attr( $lang ) . '">';
			}
			if ( is_string( $new ) ) {
				return substr_replace( $html, $new, $pos, strlen( $tag ) );
			}
		}
		return $html;
	}

	/**
	 * @param string $html
	 * @param array  $payload
	 * @param string $selector
	 * @return string
	 */
	private function apply_image_alt( $html, array $payload, $selector = '' ) {
		$alt   = isset( $payload['alt'] ) ? (string) $payload['alt'] : '';
		$src   = isset( $payload['src'] ) ? (string) $payload['src'] : '';
		$fixed = isset( $payload['fixedHtml'] ) ? (string) $payload['fixedHtml'] : '';
		$orig  = isset( $payload['originalHtml'] ) ? (string) $payload['originalHtml'] : '';

		if ( $alt === '' && preg_match( '/\balt=["\']([^"\']*)["\']/i', $fixed, $m ) ) {
			$alt = $m[1];
		}
		if ( $src === '' && preg_match( '/\bsrc=["\']([^"\']+)["\']/i', $orig . $fixed, $m ) ) {
			$src = $m[1];
		}

		foreach ( $this->html_variants( $orig, $fixed ) as $pair ) {
			if ( $pair[0] !== '' && strpos( $html, $pair[0] ) !== false ) {
				return str_replace( $pair[0], $pair[1], $html );
			}
		}

		if ( $alt === '' ) {
			return $html;
		}

		$base = $src !== '' ? basename( (string) wp_parse_url( $src, PHP_URL_PATH ) ) : '';
		$wp_image = '';
		if ( preg_match( '/\b(wp-image-\d+)\b/', $orig . ' ' . $fixed, $wm ) ) {
			$wp_image = $wm[1];
		}

		// Prefer exact src / basename / wp-image-N. Do not use nth-child as a global
		// img index — it is sibling-relative and breaks after prior alts are applied.
		$result = preg_replace_callback(
			'/<img\b[^>]*>/i',
			static function ( $m ) use ( $src, $base, $alt, $wp_image ) {
				$tag = $m[0];
				$match = ( $src !== '' && strpos( $tag, $src ) !== false )
					|| ( $base !== '' && strpos( $tag, $base ) !== false )
					|| ( $wp_image !== '' && strpos( $tag, $wp_image ) !== false );

				if ( ! $match ) {
					return $tag;
				}
				if ( preg_match( '/\balt=["\'][^"\']*["\']/i', $tag ) ) {
					return preg_replace( '/\balt=["\'][^"\']*["\']/i', 'alt="' . esc_attr( $alt ) . '"', $tag, 1 );
				}
				return substr( $tag, 0, -1 ) . ' alt="' . esc_attr( $alt ) . '">';
			},
			$html
		);

		return is_string( $result ) ? $result : $html;
	}

	/**
	 * @param string $html
	 * @param array  $payload
	 * @return string
	 */
	private function apply_document_title( $html, array $payload ) {
		$title = isset( $payload['title'] ) ? (string) $payload['title'] : '';
		if ( $title === '' ) {
			return $html;
		}
		if ( preg_match( '/<title\b[^>]*>.*?<\/title>/is', $html ) ) {
			return preg_replace( '/<title\b[^>]*>.*?<\/title>/is', '<title>' . esc_html( $title ) . '</title>', $html, 1 );
		}
		return $html;
	}

	/**
	 * Inject CSS rule with !important on every declaration (beats theme presets).
	 *
	 * @param string $html
	 * @param array  $payload
	 * @return string
	 */
	private function apply_set_css( $html, array $payload ) {
		$rule = $this->important_rule_from_payload( $payload );
		if ( $rule === '' ) {
			return $html;
		}
		return $this->upsert_runtime_css( $html, $rule );
	}

	/**
	 * @param array $payload
	 * @return string
	 */
	private function important_rule_from_payload( array $payload ) {
		$sel   = isset( $payload['selector'] ) ? trim( (string) $payload['selector'] ) : '';
		$style = isset( $payload['style'] ) ? trim( (string) $payload['style'] ) : '';
		if ( $sel === '' || $style === '' ) {
			return '';
		}
		$props     = array_filter( array_map( 'trim', explode( ';', $style ) ) );
		$important = array();
		foreach ( $props as $p ) {
			if ( $p === '' ) {
				continue;
			}
			if ( stripos( $p, '!important' ) === false ) {
				$p .= ' !important';
			}
			$important[] = $p;
		}
		if ( empty( $important ) ) {
			return '';
		}
		return $sel . ' { ' . implode( '; ', $important ) . '; }';
	}

	/**
	 * @param array $ops
	 * @return string
	 */
	private function css_from_ops( array $ops ) {
		$chunks = array();
		foreach ( $ops as $op ) {
			if ( ! is_array( $op ) ) {
				continue;
			}
			$type    = isset( $op['op'] ) ? $op['op'] : '';
			$payload = isset( $op['payload'] ) && is_array( $op['payload'] ) ? $op['payload'] : array();
			if ( $type === 'setCss' ) {
				$rule = $this->important_rule_from_payload( $payload );
				if ( $rule !== '' ) {
					$chunks[] = $rule;
				}
			} elseif ( $type === 'injectCssBlock' ) {
				$css = isset( $payload['css'] ) ? trim( (string) $payload['css'] ) : '';
				if ( $css !== '' ) {
					$chunks[] = $css;
				}
			} elseif ( $type === 'setOuterHtml' ) {
				$delta = $this->css_delta_from_style_pair(
					isset( $payload['originalHtml'] ) ? (string) $payload['originalHtml'] : '',
					isset( $payload['fixedHtml'] ) ? (string) $payload['fixedHtml'] : ''
				);
				if ( $delta !== '' ) {
					$chunks[] = $delta;
				}
			}
		}
		return implode( "\n", $chunks );
	}

	/**
	 * @param string $handle
	 */
	private function register_runtime_handle( $handle ) {
		if ( wp_style_is( $handle, 'registered' ) ) {
			return;
		}
		wp_register_style(
			$handle,
			SENTRYPRIME_PLUGIN_URL . 'assets/runtime.css',
			array(),
			SENTRYPRIME_VERSION
		);
	}

	/**
	 * Merge CSS into the WordPress-printed runtime inline style.
	 * New CSS is always registered with wp_enqueue_style / wp_add_inline_style first.
	 *
	 * @param string $html
	 * @param string $css
	 * @return string
	 */
	private function upsert_runtime_css( $html, $css ) {
		$css = wp_kses( $this->sanitize_runtime_css( $css ), array() );
		if ( $css === '' ) {
			return $html;
		}
		$this->register_runtime_handle( 'sentryprime-runtime' );
		wp_enqueue_style( 'sentryprime-runtime' );
		wp_add_inline_style( 'sentryprime-runtime', $css );

		$pattern = '/<style\b[^>]*\bid=(["\'])(?:sentryprime-runtime-inline-css|sentryprime-runtime-late-inline-css|spafd-runtime-inline-css|spafd-runtime-late-inline-css|afe-runtime-css)\1[^>]*>(.*?)<\/style>/is';
		if ( preg_match( $pattern, $html, $m, PREG_OFFSET_CAPTURE ) ) {
			$existing = $m[2][0];
			if ( strpos( $existing, $css ) !== false ) {
				return $html;
			}
			$full   = $m[0][0];
			$pos    = $m[0][1];
			$merged = preg_replace( '/<\/style>/i', "\n" . $css . "\n</style>", $full, 1 );
			return substr_replace( $html, $merged, $pos, strlen( $full ) );
		}

		/*
		 * Head had no WordPress inline style yet. Use WP_Styles to emit the same
		 * markup core would print — never hand-build a style tag in this plugin.
		 */
		$styles = wp_styles();
		if ( ! ( $styles instanceof \WP_Styles ) ) {
			return $html;
		}
		$block = $styles->print_inline_style( 'sentryprime-runtime', false );
		if ( ! is_string( $block ) || $block === '' ) {
			return $html;
		}
		if ( preg_match( '/<\/head>/i', $html ) ) {
			return preg_replace( '/<\/head>/i', $block . '</head>', $html, 1 );
		}
		return $block . $html;
	}

	/**
	 * Strip markup and scriptable CSS so a stored rule cannot break out of a style tag.
	 *
	 * @param string $css
	 * @return string
	 */
	private function sanitize_runtime_css( $css ) {
		$css = is_string( $css ) ? $css : '';
		$css = wp_check_invalid_utf8( $css );
		$css = str_replace( "\0", '', $css );
		$css = preg_replace( '/<\/\s*style/i', '', $css );
		$css = preg_replace( '/<\s*\/?\s*script/i', '', $css );
		$css = preg_replace( '/expression\s*\(/i', '', $css );
		$css = preg_replace( '/(?:javascript|vbscript)\s*:/i', '', $css );
		$css = preg_replace( '/@import\b/i', '', $css );
		$css = preg_replace( '/-moz-binding\s*:/i', '', $css );
		$css = preg_replace( '/behavior\s*:/i', '', $css );
		$css = preg_replace( '/url\s*\(\s*([\'"]?)\s*data\s*:\s*text\/html/i', 'url($1', $css );
		$css = wp_strip_all_tags( is_string( $css ) ? $css : '' );
		return trim( $css );
	}

	/**
	 * Merge inline style (+ strip preset color classes) on tag matched by class + text.
	 *
	 * @param string $html
	 * @param array  $payload
	 * @return string
	 */
	private function apply_set_style_by_text( $html, array $payload ) {
		$tag          = isset( $payload['tag'] ) ? strtolower( (string) $payload['tag'] ) : 'span';
		$class_hint   = isset( $payload['class_hint'] ) ? (string) $payload['class_hint'] : '';
		$text         = isset( $payload['text'] ) ? (string) $payload['text'] : '';
		$style        = isset( $payload['style'] ) ? trim( (string) $payload['style'] ) : '';
		$strip_colors = ! empty( $payload['strip_colors'] );
		$parent       = isset( $payload['parent_hint'] ) ? (string) $payload['parent_hint'] : '';
		if ( $style === '' || ( $class_hint === '' && $text === '' ) ) {
			return $html;
		}

		$search_html = $html;
		$parent_pos  = 0;
		$parent_len  = 0;
		if ( $parent !== '' ) {
			$chunk = $this->find_parent_chunk( $html, $parent );
			if ( $chunk !== null ) {
				$search_html = $chunk[0];
				$parent_pos  = $chunk[1];
				$parent_len  = strlen( $chunk[0] );
			}
			// Parent miss → search full page (better than silent no-op).
		}

		$tag_re = preg_quote( $tag, '/' );
		if ( ! preg_match_all( '/<' . $tag_re . '\b[^>]*>/i', $search_html, $all_tm, PREG_OFFSET_CAPTURE ) ) {
			return $html;
		}

		foreach ( $all_tm[0] as $tm ) {
			$full_tag = $tm[0];
			$tag_pos  = $tm[1];
			if ( $class_hint !== ''
				&& ! preg_match( '/\bclass=["\'][^"\']*\b' . preg_quote( $class_hint, '/' ) . '\b[^"\']*["\']/i', $full_tag )
			) {
				continue;
			}
			if ( $text !== '' ) {
				$after = substr( $search_html, $tag_pos, 800 );
				$inner = '';
				if ( preg_match( '/^<' . $tag_re . '\b[^>]*>([\s\S]*?)<\/' . $tag_re . '>/i', $after, $im ) ) {
					$inner = trim( preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( $im[1] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
				}
				if ( strcasecmp( $inner, $text ) !== 0 ) {
					continue;
				}
			}

			$new_tag = $full_tag;
			if ( $strip_colors ) {
				$new_tag = $this->strip_preset_color_classes( $new_tag );
			}
			$style_re = '/\bstyle=["\']([^"\']*)["\']/i';
			if ( preg_match( $style_re, $new_tag, $sm ) ) {
				$merged  = rtrim( $sm[1], "; \t" ) . ';' . $style;
				$new_tag = preg_replace( $style_re, 'style="' . esc_attr( $merged ) . '"', $new_tag, 1 );
			} else {
				$new_tag = substr( $new_tag, 0, -1 ) . ' style="' . esc_attr( $style ) . '">';
			}
			if ( ! is_string( $new_tag ) || $new_tag === $full_tag ) {
				continue;
			}
			$abs_pos = $parent_pos + $tag_pos;
			return substr_replace( $html, $new_tag, $abs_pos, strlen( $full_tag ) );
		}
		return $html;
	}

	/**
	 * Set attr on a tag found inside a parent region (header/footer/elementor widget).
	 *
	 * @param string $html
	 * @param array  $payload
	 * @return string
	 */
	private function apply_set_attr_in_parent( $html, array $payload ) {
		$tag         = isset( $payload['tag'] ) ? strtolower( (string) $payload['tag'] ) : 'nav';
		$attr        = isset( $payload['attr'] ) ? (string) $payload['attr'] : '';
		$value       = isset( $payload['value'] ) ? (string) $payload['value'] : '';
		$parent      = isset( $payload['parent_hint'] ) ? (string) $payload['parent_hint'] : '';
		$class_hint  = isset( $payload['class_hint'] ) ? (string) $payload['class_hint'] : '';
		$match_id    = isset( $payload['match_id'] ) ? (string) $payload['match_id'] : '';
		$nth         = isset( $payload['nth'] ) ? (int) $payload['nth'] : 0;
		$match_text  = array_key_exists( 'match_text', $payload ) ? (string) $payload['match_text'] : null;
		$match_href  = isset( $payload['match_href'] ) ? (string) $payload['match_href'] : '';
		$match_data  = isset( $payload['match_data_id'] ) ? (string) $payload['match_data_id'] : '';
		$nested      = isset( $payload['nested_selector'] ) ? (string) $payload['nested_selector'] : '';
		$match_attr  = isset( $payload['match_attr'] ) ? (string) $payload['match_attr'] : '';
		$match_attr_value = isset( $payload['match_attr_value'] ) ? (string) $payload['match_attr_value'] : '';
		if ( $attr === '' || $value === '' ) {
			return $html;
		}

		// Node-style: resolve full nestedSelector path before mutating.
		if ( $nested !== '' ) {
			$located = $this->locate_by_nested_selector( $html, $nested, $tag );
			if ( $located !== null ) {
				if ( $match_attr !== '' && $match_attr_value !== '' ) {
					$re = '/\b' . preg_quote( $match_attr, '/' ) . '=["\']' . preg_quote( $match_attr_value, '/' ) . '["\']/i';
					if ( ! preg_match( $re, $located['opening'] ) ) {
						$located = null;
					}
				}
			}
			if ( $located !== null ) {
				$full = $located['opening'];
				$pos  = $located['pos'];
				$re   = '/(?<![\w-])' . preg_quote( $attr, '/' ) . '\s*=\s*["\'][^"\']*["\']/i';
				if ( preg_match( $re, $full ) ) {
					$new = preg_replace( $re, $attr . '="' . esc_attr( $value ) . '"', $full, 1 );
				} else {
					$new = substr( $full, 0, -1 ) . ' ' . $attr . '="' . esc_attr( $value ) . '">';
				}
				if ( is_string( $new ) && $new !== $full ) {
					return substr_replace( $html, $new, $pos, strlen( $full ) );
				}
			}
		}

		$search_html = $html;
		$parent_pos  = 0;
		if ( $parent !== '' ) {
			$chunk = $this->find_parent_chunk( $html, $parent );
			if ( $chunk !== null ) {
				$search_html = $chunk[0];
				$parent_pos  = $chunk[1];
			}
			// Parent miss → fall back to full document.
		}

		$tag_re = preg_quote( $tag, '/' );
		if ( ! preg_match_all( '/<' . $tag_re . '\b[^>]*>/i', $search_html, $all, PREG_OFFSET_CAPTURE ) ) {
			return $html;
		}

		$candidates = array();
		foreach ( $all[0] as $tm ) {
			$full = $tm[0];
			$pos  = $tm[1];
			if ( $match_attr !== '' && $match_attr_value !== '' ) {
				$re = '/\b' . preg_quote( $match_attr, '/' ) . '=["\']' . preg_quote( $match_attr_value, '/' ) . '["\']/i';
				if ( ! preg_match( $re, $full ) ) {
					continue;
				}
			}
			if ( $class_hint !== ''
				&& ! preg_match( '/\bclass=["\'][^"\']*\b' . preg_quote( $class_hint, '/' ) . '\b/i', $full )
			) {
				continue;
			}
			if ( $match_data !== ''
				&& ! preg_match( '/\bdata-id=["\']' . preg_quote( $match_data, '/' ) . '["\']/i', $full )
			) {
				continue;
			}

			// Resolve inner text for this element (opening tag → closing).
			$inner = '';
			$after = substr( $search_html, $pos, 1200 );
			if ( preg_match( '/^<' . $tag_re . '\b[^>]*>([\s\S]*?)<\/' . $tag_re . '>/i', $after, $im ) ) {
				$inner = trim( preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( $im[1] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
			}

			$candidates[] = array(
				'full'  => $full,
				'pos'   => $pos,
				'inner' => $inner,
				'id'    => preg_match( '/(?<![\w-])id\s*=\s*["\']([^"\']*)["\']/i', $full, $im2 ) ? $im2[1] : '',
				'href'  => preg_match( '/\bhref=["\']([^"\']*)["\']/i', $full, $hm ) ? html_entity_decode( $hm[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '',
			);
		}

		if ( empty( $candidates ) ) {
			return $html;
		}

		$picked = null;

		// 0) Prefer href match (link-name). If several share href, prefer text then nth.
		if ( $match_href !== '' ) {
			$href_hits = array();
			foreach ( $candidates as $c ) {
				if ( $c['href'] === $match_href ) {
					$href_hits[] = $c;
				}
			}
			if ( count( $href_hits ) === 1 ) {
				$picked = $href_hits[0];
			} elseif ( count( $href_hits ) > 1 ) {
				if ( null !== $match_text && $match_text !== '' ) {
					foreach ( $href_hits as $c ) {
						if ( strcasecmp( $c['inner'], $match_text ) === 0 ) {
							$picked = $c;
							break;
						}
					}
				}
				if ( null === $picked && $nth > 0 && isset( $href_hits[ $nth - 1 ] ) ) {
					$picked = $href_hits[ $nth - 1 ];
				}
				if ( null === $picked ) {
					$picked = $href_hits[0];
				}
			}
		}

		// 1) Prefer match_id BEFORE bare nth (Node-style: identity over positional).
		//    duplicate-id: keep first, rename LAST twin — never pick page-wide nth-of-type.
		if ( null === $picked && $match_id !== '' ) {
			$with_id = array();
			foreach ( $candidates as $c ) {
				if ( $c['id'] === $match_id ) {
					$with_id[] = $c;
				}
			}
			if ( count( $with_id ) === 1 ) {
				$picked = $with_id[0];
			} elseif ( count( $with_id ) > 1 ) {
				if ( null !== $match_text && $match_text !== '' ) {
					foreach ( $with_id as $c ) {
						if ( strcasecmp( $c['inner'], $match_text ) === 0 ) {
							$picked = $c;
							break;
						}
					}
				}
				if ( null === $picked ) {
					// Later twin wins the rename; first keep stays (SP deliberate no-op).
					$picked = $with_id[ count( $with_id ) - 1 ];
				}
			}
		}

		// 2) Prefer non-empty text match (never match on "" — that hits every icon link).
		if ( null === $picked && null !== $match_text && $match_text !== '' ) {
			foreach ( $candidates as $c ) {
				if ( strcasecmp( $c['inner'], $match_text ) === 0 ) {
					$picked = $c;
					break;
				}
			}
		}

		// 3) nth-of-type only when identity did not resolve.
		if ( null === $picked && $nth > 0 && isset( $candidates[ $nth - 1 ] ) ) {
			$picked = $candidates[ $nth - 1 ];
		}

		// 4) Fallback: first candidate.
		if ( null === $picked ) {
			$picked = $candidates[0];
		}

		$full = $picked['full'];
		$pos  = $picked['pos'];
		$re   = '/(?<![\w-])' . preg_quote( $attr, '/' ) . '\s*=\s*["\'][^"\']*["\']/i';
		if ( preg_match( $re, $full ) ) {
			$new = preg_replace( $re, $attr . '="' . esc_attr( $value ) . '"', $full, 1 );
		} else {
			$new = substr( $full, 0, -1 ) . ' ' . $attr . '="' . esc_attr( $value ) . '">';
		}
		if ( ! is_string( $new ) ) {
			return $html;
		}
		return substr_replace( $html, $new, $parent_pos + $pos, strlen( $full ) );
	}

	/**
	 * Inside one Elementor button widget, keep id on the real (text) link and
	 * strip id from empty twin <a> tags so SP stops finding infinite 1→1-2→1-2-2 duplicates.
	 *
	 * @param string $html
	 * @param array  $payload
	 * @return string
	 */
	private function apply_dedupe_elementor_button_ids( $html, array $payload ) {
		$parent     = isset( $payload['parent_hint'] ) ? (string) $payload['parent_hint'] : '';
		$keep_id    = isset( $payload['keep_id'] ) ? (string) $payload['keep_id'] : '';
		$old_id     = isset( $payload['old_id'] ) ? (string) $payload['old_id'] : '';
		$class_hint = isset( $payload['class_hint'] ) ? (string) $payload['class_hint'] : 'elementor-button';
		if ( $parent === '' ) {
			return $html;
		}

		$chunk = $this->find_parent_chunk( $html, $parent );
		if ( $chunk === null ) {
			return $html;
		}
		$search_html = $chunk[0];
		$parent_pos  = $chunk[1];

		if ( ! preg_match_all( '/<a\b[^>]*>/i', $search_html, $all, PREG_OFFSET_CAPTURE ) ) {
			return $html;
		}

		$watch_ids = array_values( array_unique( array_filter( array( $keep_id, $old_id ) ) ) );
		$anchors   = array();
		foreach ( $all[0] as $tm ) {
			$full = $tm[0];
			$pos  = $tm[1];
			if ( $class_hint !== ''
				&& ! preg_match( '/\bclass=["\'][^"\']*\b' . preg_quote( $class_hint, '/' ) . '\b/i', $full )
			) {
				continue;
			}
			$id = preg_match( '/\bid=["\']([^"\']*)["\']/i', $full, $im ) ? $im[1] : '';
			if ( $id === '' ) {
				continue;
			}
			if ( ! empty( $watch_ids ) && ! in_array( $id, $watch_ids, true ) ) {
				continue;
			}
			$inner = '';
			$after = substr( $search_html, $pos, 1200 );
			if ( preg_match( '/^<a\b[^>]*>([\s\S]*?)<\/a>/i', $after, $im2 ) ) {
				$inner = trim( preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( $im2[1] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
			}
			$anchors[] = array(
				'full'  => $full,
				'pos'   => $pos,
				'id'    => $id,
				'inner' => $inner,
				'empty' => ( $inner === '' ),
			);
		}

		if ( count( $anchors ) < 2 ) {
			return $html;
		}

		// Document order: keep first non-empty per id; strip id from empties / extra non-empties.
		$by_id = array();
		foreach ( $anchors as $i => $a ) {
			$by_id[ $a['id'] ][] = $i;
		}

		$mutations = array(); // list of [pos, old_len, new_html]
		foreach ( $by_id as $id => $indices ) {
			$keeper = null;
			foreach ( $indices as $i ) {
				if ( ! $anchors[ $i ]['empty'] ) {
					$keeper = $i;
					break;
				}
			}
			if ( $keeper === null ) {
				$keeper = $indices[0];
			}
			foreach ( $indices as $i ) {
				if ( $i === $keeper ) {
					continue;
				}
				$full = $anchors[ $i ]['full'];
				if ( $anchors[ $i ]['empty'] ) {
					$new = preg_replace( '/\s*\bid=["\'][^"\']*["\']/i', '', $full, 1 );
				} else {
					$unique = $id . '-x' . substr( md5( $parent . '|' . $anchors[ $i ]['pos'] ), 0, 4 );
					$new    = preg_replace( '/\bid=["\'][^"\']*["\']/i', 'id="' . esc_attr( $unique ) . '"', $full, 1 );
				}
				if ( is_string( $new ) && $new !== $full ) {
					$mutations[] = array( $anchors[ $i ]['pos'], strlen( $full ), $new );
				}
			}
		}

		usort(
			$mutations,
			static function ( $a, $b ) {
				return $b[0] - $a[0];
			}
		);
		foreach ( $mutations as $mut ) {
			$html = substr_replace( $html, $mut[2], $parent_pos + $mut[0], $mut[1] );
		}

		return $html;
	}

	/**
	 * @param string $html
	 * @param string $parent_hint
	 * @return string|null
	 */
	private function extract_parent_chunk( $html, $parent_hint ) {
		$chunk = $this->find_parent_chunk( $html, $parent_hint );
		return $chunk ? $chunk[0] : null;
	}

	/**
	 * @param string $html
	 * @param string $parent_hint
	 * @return array{0:string,1:int}|null [chunk, offset]
	 */
	private function find_parent_chunk( $html, $parent_hint ) {
		$hint_q = preg_quote( $parent_hint, '/' );
		// id= match
		if ( preg_match( '/<(header|footer|div|nav|section|a|ul)\b[^>]*\bid=["\']' . $hint_q . '["\'][^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE ) ) {
			$start = $m[0][1];
			$tag   = strtolower( $m[1][0] );
			$end   = $this->find_closing_tag_end( $html, $start, $tag );
			if ( $end !== null ) {
				return array( substr( $html, $start, $end - $start ), $start );
			}
		}
		// data-id= (Elementor) — hint may be bare token or elementor-element-TOKEN
		$data_token = $parent_hint;
		if ( preg_match( '/^elementor-element-(.+)$/i', $parent_hint, $dm ) ) {
			$data_token = $dm[1];
		}
		$data_q = preg_quote( $data_token, '/' );
		if ( preg_match( '/<(header|footer|div|nav|section)\b[^>]*\bdata-id=["\']' . $data_q . '["\'][^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE ) ) {
			$start = $m[0][1];
			$tag   = strtolower( $m[1][0] );
			$end   = $this->find_closing_tag_end( $html, $start, $tag );
			if ( $end !== null ) {
				return array( substr( $html, $start, $end - $start ), $start );
			}
		}
		// class= match (elementor-element-XXX, site-header, etc.)
		foreach ( array( 'div', 'header', 'footer', 'nav', 'section', 'a', 'ul' ) as $ptag ) {
			$pattern = '/<' . $ptag . '\b[^>]*\bclass=["\'][^"\']*\b' . $hint_q . '\b[^"\']*["\'][^>]*>/i';
			if ( ! preg_match( $pattern, $html, $m, PREG_OFFSET_CAPTURE ) ) {
				continue;
			}
			$start = $m[0][1];
			$end   = $this->find_closing_tag_end( $html, $start, $ptag );
			if ( $end !== null ) {
				return array( substr( $html, $start, $end - $start ), $start );
			}
		}
		return null;
	}

	/**
	 * @param string $html
	 * @param int    $open_pos
	 * @param string $tag
	 * @return int|null end offset after closing tag
	 */
	private function find_closing_tag_end( $html, $open_pos, $tag ) {
		$tag_re = preg_quote( $tag, '/' );
		$pos    = $open_pos;
		$depth  = 0;
		$len    = strlen( $html );
		while ( $pos < $len ) {
			if ( ! preg_match( '/<\/?' . $tag_re . '\b[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE, $pos ) ) {
				return null;
			}
			$match = $m[0][0];
			$mpos  = $m[0][1];
			if ( $match[1] === '/' ) {
				$depth--;
				$pos = $mpos + strlen( $match );
				if ( $depth === 0 ) {
					return $pos;
				}
			} else {
				if ( preg_match( '/\/>\s*$/', $match ) ) {
					$pos = $mpos + strlen( $match );
					if ( $depth === 0 ) {
						return $pos;
					}
				} else {
					$depth++;
					$pos = $mpos + strlen( $match );
				}
			}
			if ( $depth < 0 ) {
				return null;
			}
		}
		return null;
	}

	/**
	 * @param string $tag_html
	 * @return string
	 */
	private function strip_preset_color_classes( $tag_html ) {
		if ( ! preg_match( '/\bclass=(["\'])([^"\']*)\1/i', (string) $tag_html, $m ) ) {
			return $tag_html;
		}
		$classes = preg_split( '/\s+/', trim( $m[2] ) );
		$kept    = array();
		foreach ( $classes as $c ) {
			if ( $c === '' ) {
				continue;
			}
			if ( preg_match( '/^has-.+-color$/i', $c ) ) {
				continue;
			}
			if ( in_array( $c, array( 'has-text-color', 'has-background' ), true ) ) {
				continue;
			}
			$kept[] = $c;
		}
		$new_class = implode( ' ', $kept );
		if ( $new_class === '' ) {
			return preg_replace( '/\s*class=(["\'])[^"\']*\1/i', '', $tag_html, 1 );
		}
		return preg_replace( '/\bclass=(["\'])[^"\']*\1/i', 'class="' . esc_attr( $new_class ) . '"', $tag_html, 1 );
	}

	/**
	 * Append raw CSS into the runtime inline style.
	 *
	 * @param string $html
	 * @param array  $payload
	 * @return string
	 */
	private function apply_inject_css_block( $html, array $payload ) {
		$css = isset( $payload['css'] ) ? trim( (string) $payload['css'] ) : '';
		if ( $css === '' ) {
			return $html;
		}
		return $this->upsert_runtime_css( $html, $css );
	}

	/**
	 * Patch spacing declarations inside existing &lt;style&gt; blocks (WCAG 1.4.12).
	 *
	 * @param string $html
	 * @param array  $payload selector, updates
	 * @return string
	 */
	private function apply_patch_text_spacing_css( $html, array $payload ) {
		$sel     = isset( $payload['selector'] ) ? trim( (string) $payload['selector'] ) : '';
		$updates = isset( $payload['updates'] ) && is_array( $payload['updates'] ) ? $payload['updates'] : array();
		if ( $sel === '' ) {
			return $html;
		}
		$patched = TextSpacingFix::patch_styles( $html, $sel, $updates );
		return is_string( $patched ) ? $patched : $html;
	}

	/**
	 * Apply CSS declarations as inline style= on elements matching a (pseudo-stripped) selector.
	 *
	 * @param string $html
	 * @param array  $payload selector, style
	 * @return string
	 */
	private function apply_set_inline_style_by_selector( $html, array $payload ) {
		$sel   = isset( $payload['selector'] ) ? trim( (string) $payload['selector'] ) : '';
		$style = isset( $payload['style'] ) ? trim( (string) $payload['style'] ) : '';
		if ( $sel === '' || $style === '' ) {
			return $html;
		}

		// Universal → common focusable controls only (never every node).
		if ( $sel === '*' ) {
			foreach ( array( 'a', 'button', 'input', 'select', 'textarea', 'summary' ) as $tag ) {
				$html = $this->apply_set_inline_style_by_selector(
					$html,
					array(
						'selector' => $tag,
						'style'    => $style,
					)
				);
			}
			return $html;
		}

		$parts = preg_split( '/\s+/', $sel );
		$parts = array_values( array_filter( $parts, static function ( $p ) {
			return $p !== '';
		} ) );
		if ( empty( $parts ) ) {
			return $html;
		}

		$void  = array(
			'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input',
			'link', 'meta', 'param', 'source', 'track', 'wbr',
		);
		$stack = array();

		return (string) preg_replace_callback(
			'/<\/?([a-zA-Z][a-zA-Z0-9]*)\b[^>]*>/',
			function ( $m ) use ( &$stack, $parts, $style, $void ) {
				$full = $m[0];
				$name = strtolower( $m[1] );

				if ( isset( $full[1] ) && $full[1] === '/' ) {
					for ( $i = count( $stack ) - 1; $i >= 0; $i-- ) {
						if ( $stack[ $i ]['tag'] === $name ) {
							$stack = array_slice( $stack, 0, $i );
							break;
						}
					}
					return $full;
				}

				$info = array(
					'tag'     => $name,
					'classes' => $this->parse_class_list_from_tag( $full ),
					'id'      => $this->parse_id_from_tag( $full ),
				);

				$leaf      = $parts[ count( $parts ) - 1 ];
				$ancestors = array_slice( $parts, 0, -1 );
				$leaf_ok   = $this->simple_selector_matches_info( $info, $leaf );
				$anc_ok    = empty( $ancestors ) || $this->ancestors_match_simple( $stack, $ancestors );

				if ( $leaf_ok && $anc_ok ) {
					$full = $this->merge_inline_style_on_tag( $full, $style );
				}

				$is_void = in_array( $name, $void, true ) || (bool) preg_match( '/\/\s*>$/', $full );
				if ( ! $is_void ) {
					$stack[] = $info;
				}
				return $full;
			},
			$html
		);
	}

	/**
	 * @param string $tag_html
	 * @return string[]
	 */
	private function parse_class_list_from_tag( $tag_html ) {
		if ( ! preg_match( '/\bclass\s*=\s*(["\'])([^"\']*)\1/i', $tag_html, $m ) ) {
			return array();
		}
		return preg_split( '/\s+/', trim( $m[2] ), -1, PREG_SPLIT_NO_EMPTY ) ?: array();
	}

	/**
	 * @param string $tag_html
	 * @return string
	 */
	private function parse_id_from_tag( $tag_html ) {
		if ( preg_match( '/\bid\s*=\s*(["\'])([^"\']*)\1/i', $tag_html, $m ) ) {
			return (string) $m[2];
		}
		return '';
	}

	/**
	 * @param array{tag:string,classes:string[],id:string} $info
	 * @param string                                       $simple
	 * @return bool
	 */
	private function simple_selector_matches_info( array $info, $simple ) {
		$simple = trim( (string) $simple );
		if ( $simple === '' || $simple === '*' ) {
			return true;
		}
		$tag     = '';
		$id      = '';
		$classes = array();
		$rest    = $simple;
		if ( preg_match( '/^([a-z][a-z0-9]*)/i', $rest, $tm ) ) {
			$tag  = strtolower( $tm[1] );
			$rest = substr( $rest, strlen( $tm[1] ) );
		}
		if ( preg_match( '/^#([a-zA-Z0-9_-]+)/', $rest, $im ) ) {
			$id   = $im[1];
			$rest = substr( $rest, strlen( $im[0] ) );
		}
		if ( preg_match_all( '/\.([a-zA-Z0-9_-]+)/', $rest, $cm ) ) {
			$classes = $cm[1];
			$rest    = preg_replace( '/\.([a-zA-Z0-9_-]+)/', '', $rest );
		}
		$rest = trim( (string) $rest );
		if ( $rest !== '' ) {
			return false;
		}
		if ( $tag !== '' && $info['tag'] !== $tag ) {
			return false;
		}
		if ( $id !== '' && $info['id'] !== $id ) {
			return false;
		}
		foreach ( $classes as $c ) {
			if ( ! in_array( $c, $info['classes'], true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @param array<int,array{tag:string,classes:string[],id:string}> $stack
	 * @param string[]                                                $ancestors
	 * @return bool
	 */
	private function ancestors_match_simple( array $stack, array $ancestors ) {
		$idx = 0;
		foreach ( $stack as $info ) {
			if ( $idx >= count( $ancestors ) ) {
				break;
			}
			if ( $this->simple_selector_matches_info( $info, $ancestors[ $idx ] ) ) {
				$idx++;
			}
		}
		return $idx >= count( $ancestors );
	}

	/**
	 * @param string $tag_html
	 * @param string $style
	 * @return string
	 */
	private function merge_inline_style_on_tag( $tag_html, $style ) {
		$style = trim( (string) $style );
		if ( $style === '' ) {
			return $tag_html;
		}
		$incoming = $this->parse_style_decls( $style );
		if ( empty( $incoming ) ) {
			return $tag_html;
		}
		$existing = array();
		if ( preg_match( '/\bstyle\s*=\s*(["\'])([^"\']*)\1/i', $tag_html, $m ) ) {
			$existing = $this->parse_style_decls( $m[2] );
		}
		$merged = array_merge( $existing, $incoming );
		$str    = $this->style_decls_to_string( $merged );
		if ( preg_match( '/\bstyle\s*=\s*(["\'])([^"\']*)\1/i', $tag_html ) ) {
			return preg_replace(
				'/\bstyle\s*=\s*(["\'])([^"\']*)\1/i',
				'style="' . esc_attr( $str ) . '"',
				$tag_html,
				1
			);
		}
		if ( preg_match( '/\/\s*>$/', $tag_html ) ) {
			return preg_replace( '/\/\s*>$/', ' style="' . esc_attr( $str ) . '" />', $tag_html, 1 );
		}
		return preg_replace( '/>$/', ' style="' . esc_attr( $str ) . '">', $tag_html, 1 );
	}

	/**
	 * @param string $style
	 * @return array<string,string>
	 */
	private function parse_style_decls( $style ) {
		$out = array();
		foreach ( array_filter( array_map( 'trim', explode( ';', (string) $style ) ) ) as $part ) {
			if ( strpos( $part, ':' ) === false ) {
				continue;
			}
			list( $n, $v ) = array_map( 'trim', explode( ':', $part, 2 ) );
			$n = strtolower( $n );
			if ( $n !== '' && $v !== '' ) {
				$out[ $n ] = $v;
			}
		}
		return $out;
	}

	/**
	 * @param array<string,string> $decls
	 * @return string
	 */
	private function style_decls_to_string( array $decls ) {
		$parts = array();
		foreach ( $decls as $n => $v ) {
			$parts[] = $n . ': ' . $v;
		}
		return implode( '; ', $parts );
	}

	/**
	 * Inject a skip-to-content link after <body> when none exists.
	 *
	 * @param string $html
	 * @param array  $payload target_id, label (optional)
	 * @return string
	 */
	private function apply_inject_skip_link( $html, array $payload ) {
		$target_id = isset( $payload['target_id'] ) ? (string) $payload['target_id'] : 'main-content';
		$label     = isset( $payload['label'] ) ? trim( (string) $payload['label'] ) : '';
		if ( $target_id === '' ) {
			$target_id = 'main-content';
		}
		if ( $label === '' ) {
			$label = 'Skip to content';
		}

		// Already has a skip link (class or href to our target).
		if ( preg_match( '/<a\b[^>]*\bclass=["\'][^"\']*\bskip-link\b/i', $html ) ) {
			return $html;
		}
		if ( preg_match( '/<a\b[^>]*\bhref=["\']#' . preg_quote( $target_id, '/' ) . '["\']/i', $html ) ) {
			return $html;
		}
		// Common WP core pattern: .skip-link.screen-reader-text or wp-block skip.
		if ( preg_match( '/<a\b[^>]*\bclass=["\'][^"\']*\bscreen-reader-text\b[^"\']*["\'][^>]*\bhref=["\']#/i', $html )
			|| preg_match( '/<a\b[^>]*\bhref=["\']#[^"\']+["\'][^>]*\bclass=["\'][^"\']*\bscreen-reader-text\b/i', $html ) ) {
			return $html;
		}

		$link = '<a class="skip-link screen-reader-text" href="#' . esc_attr( $target_id ) . '" data-afe="skip-link">'
			. esc_html( $label )
			. '</a>';

		if ( preg_match( '/<body\b[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE ) ) {
			$insert_at = $m[0][1] + strlen( $m[0][0] );
			return substr_replace( $html, "\n" . $link . "\n", $insert_at, 0 );
		}
		return $link . $html;
	}

	/**
	 * Ensure #target_id exists on main / container / first content landmark.
	 *
	 * @param string $html
	 * @param array  $payload
	 * @return string
	 */
	private function apply_ensure_skip_target( $html, array $payload ) {
		$target_id = isset( $payload['target_id'] ) ? (string) $payload['target_id'] : 'main-content';
		$role_main = ! empty( $payload['role_main'] );
		if ( $target_id === '' ) {
			return $html;
		}
		if ( preg_match( '/<(main|div|section|article)\b[^>]*\bid=["\']' . preg_quote( $target_id, '/' ) . '["\'][^>]*>/i', $html, $em, PREG_OFFSET_CAPTURE ) ) {
			$open = $em[0][0];
			$pos  = $em[0][1];
			$new  = $open;
			if ( $role_main && ! preg_match( '/\brole=/i', $new ) ) {
				$new = substr( $new, 0, -1 ) . ' role="main">';
			}
			if ( ! preg_match( '/\btabindex=/i', $new ) ) {
				$new = substr( $new, 0, -1 ) . ' tabindex="-1">';
			}
			if ( $new !== $open ) {
				return substr_replace( $html, $new, $pos, strlen( $open ) );
			}
			return $html;
		}

		// Prefer <main>, then .entry-content / .container / #content / first <article>.
		$patterns = array(
			'/<main\b[^>]*>/i',
			'/<div\b[^>]*\bclass=["\'][^"\']*\bentry-content\b[^"\']*["\'][^>]*>/i',
			'/<div\b[^>]*\bclass=["\'][^"\']*\bcontainer\b[^"\']*["\'][^>]*>/i',
			'/<div\b[^>]*\bid=["\']content["\'][^>]*>/i',
			'/<article\b[^>]*>/i',
			'/<div\b[^>]*\bclass=["\'][^"\']*\bsite-main\b[^"\']*["\'][^>]*>/i',
		);
		foreach ( $patterns as $re ) {
			if ( ! preg_match( $re, $html, $m, PREG_OFFSET_CAPTURE ) ) {
				continue;
			}
			$open = $m[0][0];
			$pos  = $m[0][1];
			$new  = $open;
			if ( ! preg_match( '/\bid=/i', $new ) ) {
				$new = substr( $new, 0, -1 ) . ' id="' . esc_attr( $target_id ) . '">';
			}
			if ( $role_main && ! preg_match( '/\brole=/i', $new ) ) {
				$new = substr( $new, 0, -1 ) . ' role="main">';
			}
			if ( ! preg_match( '/\btabindex=/i', $new ) ) {
				$new = substr( $new, 0, -1 ) . ' tabindex="-1">';
			}
			return substr_replace( $html, $new, $pos, strlen( $open ) );
		}
		return $html;
	}

	/**
	 * Patch first header row cells: td↔th and scope attrs.
	 * Matches tables by cell text so <tbody> presence/absence does not matter.
	 *
	 * @param string $html
	 * @param array  $payload changes[], anchor_texts[], nth?
	 * @return string
	 */
	private function apply_patch_table_headers( $html, array $payload ) {
		$changes = isset( $payload['changes'] ) && is_array( $payload['changes'] ) ? $payload['changes'] : array();
		$anchors = isset( $payload['anchor_texts'] ) && is_array( $payload['anchor_texts'] ) ? $payload['anchor_texts'] : array();
		$nth     = isset( $payload['nth'] ) ? (int) $payload['nth'] : 0;
		if ( empty( $changes ) ) {
			return $html;
		}

		if ( ! preg_match_all( '/<table\b[^>]*>[\s\S]*?<\/table>/i', $html, $tables, PREG_OFFSET_CAPTURE ) ) {
			return $html;
		}

		$candidates = array();
		foreach ( $tables[0] as $tm ) {
			$table_html = $tm[0];
			$pos        = $tm[1];
			$score      = 0;
			foreach ( $anchors as $t ) {
				$t = (string) $t;
				if ( $t !== '' && false !== stripos( $table_html, $t ) ) {
					$score++;
				}
			}
			// Also score by change texts.
			foreach ( $changes as $ch ) {
				$t = isset( $ch['text'] ) ? (string) $ch['text'] : '';
				if ( $t !== '' && false !== stripos( $table_html, $t ) ) {
					$score++;
				}
			}
			$candidates[] = array(
				'html'  => $table_html,
				'pos'   => $pos,
				'score' => $score,
			);
		}

		usort(
			$candidates,
			static function ( $a, $b ) {
				return $b['score'] - $a['score'];
			}
		);

		$pick = null;
		if ( $nth > 0 && isset( $tables[0][ $nth - 1 ] ) ) {
			// Prefer nth table only if it also scores > 0, else best score.
			$nth_html = $tables[0][ $nth - 1 ][0];
			$nth_pos  = $tables[0][ $nth - 1 ][1];
			$nth_score = 0;
			foreach ( $anchors as $t ) {
				if ( $t !== '' && false !== stripos( $nth_html, (string) $t ) ) {
					$nth_score++;
				}
			}
			if ( $nth_score > 0 ) {
				$pick = array( 'html' => $nth_html, 'pos' => $nth_pos, 'score' => $nth_score );
			}
		}
		if ( null === $pick ) {
			foreach ( $candidates as $c ) {
				if ( $c['score'] > 0 ) {
					$pick = $c;
					break;
				}
			}
		}
		if ( null === $pick ) {
			$pick = $candidates[0];
		}

		$table = $pick['html'];
		if ( ! preg_match( '/<tr\b[^>]*>([\s\S]*?)<\/tr>/i', $table, $rm, PREG_OFFSET_CAPTURE ) ) {
			return $html;
		}
		$row_inner = $rm[1][0];
		$row_pos   = $rm[1][1]; // relative to table string

		if ( ! preg_match_all( '/<(td|th)\b([^>]*)>([\s\S]*?)<\/\1>/i', $row_inner, $cells, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return $html;
		}

		// Rebuild first row from the end so offsets stay valid.
		$new_inner = $row_inner;
		for ( $i = count( $cells ) - 1; $i >= 0; $i-- ) {
			$cell     = $cells[ $i ];
			$full     = $cell[0][0];
			$cpos     = $cell[0][1];
			$tag      = strtolower( $cell[1][0] );
			$attr_str = $cell[2][0];
			$inner    = $cell[3][0];
			$text     = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $inner ) ) );

			$change = null;
			foreach ( $changes as $ch ) {
				$want_text = isset( $ch['text'] ) ? (string) $ch['text'] : '';
				$idx       = isset( $ch['index'] ) ? (int) $ch['index'] : -1;
				if ( $want_text !== '' && strcasecmp( $text, $want_text ) === 0 ) {
					$change = $ch;
					break;
				}
				if ( $want_text === '' && $idx === $i ) {
					$change = $ch;
					break;
				}
			}
			if ( null === $change && isset( $changes[ $i ] ) ) {
				$change = $changes[ $i ];
			}
			if ( null === $change ) {
				continue;
			}

			$to_tag = isset( $change['to_tag'] ) ? strtolower( (string) $change['to_tag'] ) : $tag;
			if ( $to_tag !== 'td' && $to_tag !== 'th' ) {
				$to_tag = $tag;
			}
			$attrs = isset( $change['attrs'] ) && is_array( $change['attrs'] ) ? $change['attrs'] : array();

			// Start from live attrs, then apply fixed attrs (and drop ones fixed removed vs typical scope).
			$live_attrs = $this->parse_attrs( $attr_str );
			foreach ( $attrs as $name => $val ) {
				$live_attrs[ $name ] = $val;
			}
			// If converting to th and scope missing in live but present in change, already set.
			// If converting to td, drop scope unless fixed kept it.
			if ( $to_tag === 'td' && ! array_key_exists( 'scope', $attrs ) ) {
				unset( $live_attrs['scope'] );
			}

			$open = '<' . $to_tag;
			foreach ( $live_attrs as $name => $val ) {
				$open .= ' ' . $name . '="' . esc_attr( (string) $val ) . '"';
			}
			$open   .= '>';
			$rebuilt = $open . $inner . '</' . $to_tag . '>';
			$new_inner = substr_replace( $new_inner, $rebuilt, $cpos, strlen( $full ) );
		}

		if ( $new_inner === $row_inner ) {
			return $html;
		}

		$new_table = substr_replace( $table, $new_inner, $row_pos, strlen( $row_inner ) );
		return substr_replace( $html, $new_table, $pick['pos'], strlen( $table ) );
	}

	/**
	 * Inject an <h1> after <body> if the page has none.
	 *
	 * @param string $html
	 * @param array  $payload
	 * @return string
	 */
	private function apply_ensure_page_h1( $html, array $payload ) {
		if ( preg_match( '/<h1\b/i', $html ) ) {
			return $html;
		}
		$h1 = isset( $payload['html'] ) ? (string) $payload['html'] : '<h1>Page Heading</h1>';
		if ( preg_match( '/<body\b[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE ) ) {
			$insert_at = $m[0][1] + strlen( $m[0][0] );
			return substr_replace( $html, "\n" . $h1 . "\n", $insert_at, 0 );
		}
		return $h1 . $html;
	}

	/**
	 * Set title on iframe matched by src (and optional nth).
	 *
	 * @param string $html
	 * @param array  $payload
	 * @return string
	 */
	private function apply_set_frame_title( $html, array $payload ) {
		$src   = isset( $payload['src'] ) ? (string) $payload['src'] : '';
		$title = isset( $payload['title'] ) ? (string) $payload['title'] : '';
		$nth   = isset( $payload['nth'] ) ? (int) $payload['nth'] : 0;
		if ( $title === '' ) {
			return $html;
		}
		if ( ! preg_match_all( '/<iframe\b[^>]*>/i', $html, $all, PREG_OFFSET_CAPTURE ) ) {
			return $html;
		}
		$matches = array();
		foreach ( $all[0] as $tm ) {
			$full = $tm[0];
			if ( $src !== '' ) {
				$frame_src = preg_match( '/\bsrc=["\']([^"\']*)["\']/i', $full, $sm ) ? html_entity_decode( $sm[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '';
				$want      = html_entity_decode( $src, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				if ( $frame_src !== $want && strpos( $frame_src, $want ) === false && strpos( $want, $frame_src ) === false ) {
					continue;
				}
			}
			$matches[] = $tm;
		}
		if ( empty( $matches ) ) {
			$matches = $all[0];
		}
		$idx = 0;
		if ( $nth > 0 && isset( $matches[ $nth - 1 ] ) ) {
			$idx = $nth - 1;
		}
		$full = $matches[ $idx ][0];
		$pos  = $matches[ $idx ][1];
		if ( preg_match( '/\btitle=/i', $full ) ) {
			$new = preg_replace( '/\btitle=["\'][^"\']*["\']/i', 'title="' . esc_attr( $title ) . '"', $full, 1 );
		} else {
			$new = substr( $full, 0, -1 ) . ' title="' . esc_attr( $title ) . '">';
		}
		if ( ! is_string( $new ) ) {
			return $html;
		}
		return substr_replace( $html, $new, $pos, strlen( $full ) );
	}

	/**
	 * Remove an attribute from a matched opening tag.
	 *
	 * @param string $html
	 * @param array  $payload
	 * @return string
	 */
	private function apply_remove_attr( $html, array $payload ) {
		$tag        = isset( $payload['tag'] ) ? strtolower( (string) $payload['tag'] ) : '';
		$attr       = isset( $payload['attr'] ) ? (string) $payload['attr'] : '';
		$parent     = isset( $payload['parent_hint'] ) ? (string) $payload['parent_hint'] : '';
		$match_id   = isset( $payload['match_id'] ) ? (string) $payload['match_id'] : '';
		$match_text = isset( $payload['match_text'] ) ? (string) $payload['match_text'] : '';
		$match_href = isset( $payload['match_href'] ) ? (string) $payload['match_href'] : '';
		$nth        = isset( $payload['nth'] ) ? (int) $payload['nth'] : 0;
		if ( $attr === '' || $tag === '' ) {
			return $html;
		}

		$search_html = $html;
		$parent_pos  = 0;
		if ( $parent !== '' ) {
			$chunk = $this->find_parent_chunk( $html, $parent );
			if ( $chunk !== null ) {
				$search_html = $chunk[0];
				$parent_pos  = $chunk[1];
			}
		}

		$tag_re = preg_quote( $tag, '/' );
		$attr_re = preg_quote( $attr, '/' );
		if ( ! preg_match_all( '/<' . $tag_re . '\b[^>]*>/i', $search_html, $all, PREG_OFFSET_CAPTURE ) ) {
			return $html;
		}

		$candidates = array();
		foreach ( $all[0] as $tm ) {
			$full = $tm[0];
			$pos  = $tm[1];
			if ( ! preg_match( '/\b' . $attr_re . '\s*=/i', $full ) ) {
				continue;
			}
			if ( $match_id !== '' && ! preg_match( '/\bid=["\']' . preg_quote( $match_id, '/' ) . '["\']/i', $full ) ) {
				continue;
			}
			if ( $match_href !== '' ) {
				$href = preg_match( '/\bhref=["\']([^"\']*)["\']/i', $full, $hm ) ? html_entity_decode( $hm[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '';
				if ( $href !== $match_href ) {
					continue;
				}
			}
			$inner = '';
			$after = substr( $search_html, $pos, 1200 );
			if ( preg_match( '/^<' . $tag_re . '\b[^>]*>([\s\S]*?)<\/' . $tag_re . '>/i', $after, $im ) ) {
				$inner = trim( preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( $im[1] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
			}
			if ( $match_text !== '' && strcasecmp( $inner, $match_text ) !== 0 ) {
				continue;
			}
			$candidates[] = array( 'full' => $full, 'pos' => $pos );
		}
		if ( empty( $candidates ) ) {
			return $html;
		}
		$idx = ( $nth > 0 && isset( $candidates[ $nth - 1 ] ) ) ? $nth - 1 : 0;
		$c   = $candidates[ $idx ];
		$new = preg_replace( '/\s*\b' . $attr_re . '=["\'][^"\']*["\']/i', '', $c['full'], 1 );
		if ( ! is_string( $new ) || $new === $c['full'] ) {
			return $html;
		}
		return substr_replace( $html, $new, $parent_pos + $c['pos'], strlen( $c['full'] ) );
	}
}
