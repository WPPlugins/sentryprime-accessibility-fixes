<?php

namespace SentryPrime\Fixes\Domain;

use SentryPrime\Fixes\Support\TextSpacingFix;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turn SentryPrime fix payloads into typed operations.
 */
class FixNormalizer {

	/**
	 * @param array $fix Single SP fix.
	 * @return array{ops:array,status:string,reason?:string}
	 */
	public function normalize( array $fix ) {
		$violation = isset( $fix['violationId'] ) ? (string) $fix['violationId'] : '';
		$orig      = isset( $fix['currentHtml'] ) ? (string) $fix['currentHtml'] : ( isset( $fix['originalHtml'] ) ? (string) $fix['originalHtml'] : '' );
		$fixed     = isset( $fix['fixedHtml'] ) ? (string) $fix['fixedHtml'] : '';
		$selector  = '';
		if ( isset( $fix['nestedSelector'] ) && is_string( $fix['nestedSelector'] ) && $fix['nestedSelector'] !== '' ) {
			$selector = $fix['nestedSelector'];
		} elseif ( isset( $fix['target'] ) ) {
			$selector = is_array( $fix['target'] ) ? (string) $fix['target'][0] : (string) $fix['target'];
		}

		if ( $violation === '' || ( $orig === '' && $fixed === '' && $selector === '' ) ) {
			return array(
				'ops'    => array(),
				'status' => 'failed',
				'reason' => 'Missing violationId or HTML/selector',
			);
		}

		// Policy: never invent markup. Identical payload → nothing to change; noop only.
		if ( $orig !== '' && $fixed !== '' && $orig === $fixed ) {
			return array(
				'ops'    => array(),
				'status' => 'noop',
				'reason' => 'No-op: originalHtml and fixedHtml are identical; no change to apply',
			);
		}

		if ( $violation === 'hidden-content' ) {
			return $this->normalize_hidden_content( $orig, $fixed, $selector, $violation, $fix );
		}

		if ( $violation === 'image-alt' || $violation === 'image-alt-text' ) {
			return $this->normalize_image_alt( $orig, $fixed, $selector, $violation );
		}

		if ( $violation === 'document-title' ) {
			return $this->normalize_document_title( $fixed, $violation );
		}

		if ( $violation === 'html-has-lang' ) {
			return $this->normalize_html_lang( $fixed, $violation );
		}

		if ( in_array( $violation, array( 'color-contrast-insufficient', 'color-contrast' ), true ) ) {
			return $this->normalize_color_contrast( $orig, $fixed, $selector, $violation, $fix );
		}

		if ( in_array( $violation, array( 'label', 'form-label-association-missing' ), true ) ) {
			return $this->normalize_form_label( $orig, $fixed, $selector, $violation );
		}

		if ( $violation === 'duplicate-id' ) {
			return $this->normalize_duplicate_id( $orig, $fixed, $selector, $violation );
		}

		if ( in_array( $violation, array( 'button-name', 'aria-valid-attr-value' ), true ) ) {
			$ff = $this->normalize_fluent_button( $orig, $fixed, $selector, $violation );
			if ( $ff['status'] === 'ok' ) {
				return $ff;
			}
			return $this->normalize_button_or_aria( $orig, $fixed, $selector, $violation );
		}

		if ( $violation === 'landmark-unique' ) {
			return $this->normalize_landmark_unique( $orig, $fixed, $selector, $violation );
		}

		if ( $violation === 'link-name' ) {
			return $this->normalize_link_name( $orig, $fixed, $selector, $violation );
		}

		if ( in_array( $violation, array( 'bypass', 'skip-navigation' ), true ) ) {
			return $this->normalize_bypass( $orig, $fixed, $selector, $violation );
		}

		if ( $violation === 'focus-visible' ) {
			return $this->normalize_focus_visible( $orig, $fixed, $selector, $violation, $fix );
		}

		if ( $violation === 'frame-title' ) {
			return $this->normalize_frame_title( $orig, $fixed, $selector, $violation );
		}

		if ( in_array( $violation, array( 'page-has-heading-one', 'landmark-one-main', 'region' ), true ) ) {
			return $this->normalize_page_heading_or_main( $orig, $fixed, $selector, $violation );
		}

		if ( $violation === 'list' ) {
			return $this->normalize_list( $orig, $fixed, $selector, $violation );
		}

		if ( $violation === 'listitem' ) {
			return $this->normalize_listitem( $orig, $fixed, $selector, $violation );
		}

		if ( $violation === 'definition-list' ) {
			return $this->normalize_definition_list( $orig, $fixed, $selector, $violation );
		}

		if ( $violation === 'text-spacing' ) {
			return $this->normalize_text_spacing( $orig, $fixed, $selector, $violation, $fix );
		}

		if ( $violation === 'target-size' ) {
			return $this->normalize_target_size( $orig, $fixed, $selector, $violation, $fix );
		}

		if ( $violation === 'required-field-indicator' ) {
			return $this->normalize_required_field( $orig, $fixed, $selector, $violation );
		}

		if ( $violation === 'button-type' ) {
			return $this->normalize_button_type( $orig, $fixed, $selector, $violation );
		}

		if ( $violation === 'table-headers' ) {
			return $this->normalize_table_headers( $orig, $fixed, $selector, $violation );
		}

		if ( $violation === 'heading-hierarchy-violation' ) {
			return $this->outer_html_op( $orig, $fixed, $selector, $violation );
		}

		// Generic: prefer setAttr diffs on opening tag with id; else setOuterHtml.
		$attr_ops = $this->diff_opening_attrs( $orig, $fixed, $selector, $violation );
		if ( ! empty( $attr_ops ) ) {
			return array(
				'ops'    => $attr_ops,
				'status' => 'ok',
			);
		}

		$remove_ops = $this->diff_removed_attrs( $orig, $fixed, $selector, $violation );
		if ( ! empty( $remove_ops ) ) {
			return array(
				'ops'    => $remove_ops,
				'status' => 'ok',
			);
		}

		if ( $fixed === '' ) {
			return array(
				'ops'    => array(),
				'status' => 'noop',
				'reason' => 'Empty fixedHtml',
			);
		}

		return $this->outer_html_op( $orig, $fixed, $selector, $violation );
	}

	/**
	 * table-headers: convert first-row td↔th (+ scope) without requiring exact table markup
	 * (tbody may be present in SP snapshot but missing on live HTML, and vice versa).
	 *
	 * @return array{ops:array,status:string,reason?:string}
	 */
	private function normalize_table_headers( $orig, $fixed, $selector, $violation ) {
		if ( $fixed === '' || $fixed === $orig ) {
			return array(
				'ops'    => array(),
				'status' => 'noop',
				'reason' => 'No-op: originalHtml and fixedHtml are identical; no change to apply',
			);
		}

		$orig_cells  = $this->extract_table_header_row_cells( $orig );
		$fixed_cells = $this->extract_table_header_row_cells( $fixed );
		if ( empty( $fixed_cells ) ) {
			return array(
				'ops'    => array(),
				'status' => 'noop',
				'reason' => 'No-op: fixedHtml has no header-row cells to apply',
			);
		}

		$changes = array();
		$count   = max( count( $orig_cells ), count( $fixed_cells ) );
		for ( $i = 0; $i < $count; $i++ ) {
			$o = isset( $orig_cells[ $i ] ) ? $orig_cells[ $i ] : null;
			$f = isset( $fixed_cells[ $i ] ) ? $fixed_cells[ $i ] : null;
			if ( null === $f ) {
				continue;
			}
			$text = $f['text'];
			if ( $text === '' && $o ) {
				$text = $o['text'];
			}
			$from_tag = $o ? $o['tag'] : ( $f['tag'] === 'th' ? 'td' : 'th' );
			$to_tag   = $f['tag'];
			$attrs    = $f['attrs'];
			if ( $o && $o['tag'] === $f['tag'] && $o['attrs'] === $f['attrs'] && $o['text'] === $f['text'] ) {
				continue;
			}
			$changes[] = array(
				'text'     => $text,
				'from_tag' => $from_tag,
				'to_tag'   => $to_tag,
				'attrs'    => $attrs,
				'index'    => $i,
			);
		}

		if ( empty( $changes ) ) {
			return array(
				'ops'    => array(),
				'status' => 'noop',
				'reason' => 'No-op: header-row cells already match fixedHtml',
			);
		}

		$anchor_texts = array();
		foreach ( $fixed_cells as $c ) {
			if ( $c['text'] !== '' ) {
				$anchor_texts[] = $c['text'];
			}
		}

		return array(
			'ops' => array(
				array(
					'id'          => wp_generate_uuid4(),
					'violationId' => $violation,
					'selector'    => $selector,
					'op'          => 'patchTableHeaders',
					'payload'     => array(
						'changes'      => $changes,
						'anchor_texts' => $anchor_texts,
						'nth'          => $this->nth_of_type_from_selector( $selector ),
					),
					'status'      => 'pending',
					'appliedAt'   => current_time( 'mysql' ),
					'sourceHash'  => md5( 'table-headers|' . $orig . '|' . $fixed ),
				),
			),
			'status' => 'ok',
			'reason' => 'Patch table header row cells (td↔th) from fixedHtml',
		);
	}

	/**
	 * First row cells inside a table snippet (works with or without <tbody>).
	 *
	 * @param string $html
	 * @return array<int,array{tag:string,text:string,attrs:array}>
	 */
	private function extract_table_header_row_cells( $html ) {
		$html = (string) $html;
		if ( ! preg_match( '/<tr\b[^>]*>([\s\S]*?)<\/tr>/i', $html, $rm ) ) {
			return array();
		}
		$row = $rm[1];
		if ( ! preg_match_all( '/<(td|th)\b([^>]*)>([\s\S]*?)<\/\1>/i', $row, $cells, PREG_SET_ORDER ) ) {
			return array();
		}
		$out = array();
		foreach ( $cells as $c ) {
			$out[] = array(
				'tag'   => strtolower( $c[1] ),
				'attrs' => $this->parse_attrs( $c[2] ),
				'text'  => trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $c[3] ) ) ),
			);
		}
		return $out;
	}

	/**
	 * @return array{ops:array,status:string,reason?:string}
	 */
	private function outer_html_op( $orig, $fixed, $selector, $violation ) {
		if ( $fixed === '' ) {
			return array( 'ops' => array(), 'status' => 'noop', 'reason' => 'Empty fixedHtml' );
		}
		// Never replace an entire <body> via setOuterHtml — too destructive.
		if ( preg_match( '/^<\s*body\b/i', ltrim( $fixed ) ) || preg_match( '/^<\s*style\b/i', ltrim( $fixed ) ) ) {
			return array(
				'ops'    => array(),
				'status' => 'failed',
				'reason' => 'Refusing full body/style outerHTML swap; use dedicated normalizer',
			);
		}
		return array(
			'ops' => array(
				array(
					'id'          => wp_generate_uuid4(),
					'violationId' => $violation,
					'selector'    => $selector,
					'op'          => 'setOuterHtml',
					'payload'     => array(
						'originalHtml'    => $orig,
						'fixedHtml'       => $fixed,
						'parent_hint'     => $this->extract_parent_hint( $selector ),
						'text'            => $this->inner_text( $fixed !== '' ? $fixed : $orig ),
						'nth'             => $this->nth_of_type_from_selector( $selector ),
						'nested_selector' => $selector,
						'match_href'      => $this->extract_attr( $orig !== '' ? $orig : $fixed, 'href' ),
					),
					'status'      => 'pending',
					'appliedAt'   => current_time( 'mysql' ),
					'sourceHash'  => md5( $orig . '|' . $fixed ),
				),
			),
			'status' => 'ok',
		);
	}

	/**
	 * @return array{ops:array,status:string,reason?:string}
	 */
	private function normalize_hidden_content( $orig, $fixed, $selector, $violation, array $fix ) {
		$attr_val = 'true';
		if ( preg_match( '/\baria-hidden=["\']([^"\']*)["\']/i', $fixed, $m ) ) {
			$attr_val = $m[1];
		}

		// Only use an id that belongs to the TARGET node — never ancestor ids from
		// nestedSelector paths like main#wp--skip-link--target > ... > span.elementor-screen-only
		$elem_id = $this->extract_target_element_id( $orig, $fixed, $selector );
		$parent  = $this->extract_parent_hint( $selector );
		$text    = $this->inner_text( $orig !== '' ? $orig : $fixed );

		// Prefer id-based setAttr only when the id is on the violated element itself (e.g. #modal-1).
		if ( $elem_id !== '' ) {
			return array(
				'ops' => array(
					array(
						'id'          => wp_generate_uuid4(),
						'violationId' => $violation,
						'selector'    => '#' . $elem_id,
						'op'          => 'setAttr',
						'payload'     => array(
							'tag'   => $this->extract_tag( $orig !== '' ? $orig : $fixed, 'div' ),
							'id'    => $elem_id,
							'attr'  => 'aria-hidden',
							'value' => $attr_val,
						),
						'status'      => 'pending',
						'appliedAt'   => current_time( 'mysql' ),
						'sourceHash'  => md5( $elem_id . '|aria-hidden|' . $attr_val ),
					),
				),
				'status' => 'ok',
			);
		}

		$fixed_out = $fixed;
		if ( ! preg_match( '/\baria-hidden\s*=/i', $fixed ) && $orig !== '' ) {
			$fixed_out = preg_replace(
				'/^(<\s*[a-z][a-z0-9]*\b)([^>]*?)(\/?)>/is',
				'$1$2 aria-hidden="' . esc_attr( $attr_val ) . '"$3>',
				ltrim( $orig ),
				1
			);
			if ( ! is_string( $fixed_out ) ) {
				$fixed_out = $fixed;
			}
		}

		return array(
			'ops' => array(
				array(
					'id'          => wp_generate_uuid4(),
					'violationId' => $violation,
					'selector'    => $selector,
					'op'          => 'setOuterHtml',
					'payload'     => array(
						'originalHtml' => $orig,
						'fixedHtml'    => $fixed_out,
						'parent_hint'  => $parent,
						'text'         => $text,
						'attr'         => 'aria-hidden',
						'value'        => $attr_val,
					),
					'status'      => 'pending',
					'appliedAt'   => current_time( 'mysql' ),
					'sourceHash'  => md5( $orig . '|' . $fixed_out . '|' . $parent . '|' . $text ),
				),
			),
			'status' => 'ok',
		);
	}

	/**
	 * @return array{ops:array,status:string,reason?:string}
	 */
	private function normalize_image_alt( $orig, $fixed, $selector, $violation ) {
		$alt = '';
		if ( preg_match( '/\balt=["\']([^"\']*)["\']/i', $fixed, $m ) ) {
			$alt = $m[1];
		}
		$src = '';
		if ( preg_match( '/\bsrc=["\']([^"\']+)["\']/i', $orig, $m ) ) {
			$src = $m[1];
		} elseif ( preg_match( '/\bsrc=["\']([^"\']+)["\']/i', $fixed, $m ) ) {
			$src = $m[1];
		}
		$attachment_id = 0;
		if ( preg_match( '/\bwp-image-(\d+)\b/', $orig . ' ' . $fixed, $m ) ) {
			$attachment_id = (int) $m[1];
		}

		return array(
			'ops' => array(
				array(
					'id'          => wp_generate_uuid4(),
					'violationId' => $violation,
					'selector'    => $selector,
					'op'          => 'setImageAlt',
					'payload'     => array(
						'alt'           => $alt,
						'src'           => $src,
						'attachment_id' => $attachment_id,
						'originalHtml'  => $orig,
						'fixedHtml'     => $fixed,
					),
					'status'      => 'pending',
					'appliedAt'   => current_time( 'mysql' ),
					'sourceHash'  => md5( $src . '|' . $alt ),
				),
			),
			'status' => 'ok',
		);
	}

	/**
	 * @return array{ops:array,status:string,reason?:string}
	 */
	private function normalize_document_title( $fixed, $violation ) {
		$title = '';
		if ( preg_match( '/<title[^>]*>(.*?)<\/title>/is', $fixed, $m ) ) {
			$title = html_entity_decode( wp_strip_all_tags( $m[1] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		if ( $title === '' ) {
			return array(
				'ops'    => array(),
				'status' => 'failed',
				'reason' => 'Could not extract title from fixedHtml',
			);
		}
		return array(
			'ops' => array(
				array(
					'id'          => wp_generate_uuid4(),
					'violationId' => $violation,
					'selector'    => 'title',
					'op'          => 'setDocumentTitle',
					'payload'     => array( 'title' => $title ),
					'status'      => 'pending',
					'appliedAt'   => current_time( 'mysql' ),
					'sourceHash'  => md5( $title ),
				),
			),
			'status' => 'ok',
		);
	}

	/**
	 * @return array{ops:array,status:string,reason?:string}
	 */
	private function normalize_html_lang( $fixed, $violation ) {
		$lang = 'en';
		if ( preg_match( '/\blang=["\']([^"\']+)["\']/i', $fixed, $m ) ) {
			$lang = $m[1];
		}
		return array(
			'ops' => array(
				array(
					'id'          => wp_generate_uuid4(),
					'violationId' => $violation,
					'selector'    => 'html',
					'op'          => 'setHtmlLang',
					'payload'     => array( 'lang' => $lang ),
					'status'      => 'pending',
					'appliedAt'   => current_time( 'mysql' ),
					'sourceHash'  => md5( $lang ),
				),
			),
			'status' => 'ok',
		);
	}

	/**
	 * Color contrast: CSS !important + optional dark chip on covers; style-by-text backup.
	 *
	 * @return array{ops:array,status:string,reason?:string}
	 */
	private function normalize_color_contrast( $orig, $fixed, $selector, $violation, array $fix ) {
		$hay = $orig . ' ' . $fixed . ' ' . $selector;
		$is_cover = (bool) preg_match( '/wp-block-cover|has-white-color|elementor-background-overlay/i', $hay );

		$styles = $this->extract_inline_styles( $fixed !== '' ? $fixed : $orig );
		$color  = isset( $styles['color'] ) ? $styles['color'] : '';
		if ( $color === '' && preg_match( '/(?<![\w-])color\s*:\s*([^;]+)/i', $fixed . $orig, $cm ) ) {
			$color = preg_replace( '/\s*!important\s*$/i', '', trim( $cm[1] ) );
			if ( $color !== '' ) {
				$styles['color'] = $color;
			}
		}

		// Upgrade weak mid-grays / cover white presets.
		if ( $is_cover || preg_match( '/^#(6|7|8|9)[0-9a-f]{5}$/i', $color ) || $color === '' ) {
			if ( $is_cover || preg_match( '/has-white-color/i', $hay ) ) {
				$styles['color']            = '#ffffff';
				$styles['background-color'] = 'rgba(0,0,0,0.78)';
				$styles['padding']          = isset( $styles['padding'] ) ? $styles['padding'] : '0.2em 0.45em';
				$styles['border-radius']    = isset( $styles['border-radius'] ) ? $styles['border-radius'] : '4px';
				$styles['display']          = isset( $styles['display'] ) ? $styles['display'] : 'inline-block';
				$styles['text-shadow']      = 'none';
			} elseif ( $color === '' || preg_match( '/^#(6|7|8|9)[0-9a-f]{5}$/i', $color ) ) {
				$styles['color'] = '#111111';
			}
		}

		$css = $this->styles_to_string( $styles );

		$css_selector = $this->contrast_css_selector( $selector, $orig );
		$text         = $this->inner_text( $orig !== '' ? $orig : $fixed );
		$tag          = $this->extract_tag( $orig !== '' ? $orig : $fixed, 'p' );
		$class_hint   = $this->prefer_class( $orig !== '' ? $orig : $fixed );
		$parent       = $this->extract_parent_hint( $selector );
		if ( $parent === '' && preg_match( '/\bclass=["\'][^"\']*\b(elementor-element-[a-z0-9]+)\b/i', $orig . $fixed, $pm ) ) {
			$parent = $pm[1];
		}

		$ops = array();
		if ( $css !== '' && $css_selector !== '' ) {
			$ops[] = array(
				'id'          => wp_generate_uuid4(),
				'violationId' => $violation,
				'selector'    => $css_selector,
				'op'          => 'setCss',
				'payload'     => array(
					'selector' => $css_selector,
					'style'    => $css,
					'strip_preset_colors' => $is_cover || (bool) preg_match( '/has-white-color/i', $hay ),
				),
				'status'      => 'pending',
				'appliedAt'   => current_time( 'mysql' ),
				'sourceHash'  => md5( $css_selector . '|' . $css ),
			);
		}

		if ( $css !== '' && $text !== '' ) {
			$ops[] = array(
				'id'          => wp_generate_uuid4(),
				'violationId' => $violation,
				'selector'    => $selector,
				'op'          => 'setStyleByText',
				'payload'     => array(
					'tag'          => $tag,
					'class_hint'   => $class_hint,
					'text'         => $text,
					'style'        => $css,
					'strip_colors' => true,
					'parent_hint'  => $parent,
				),
				'status'      => 'pending',
				'appliedAt'   => current_time( 'mysql' ),
				'sourceHash'  => md5( $tag . '|' . $text . '|' . $css . '|' . $parent ),
			);
		}

		// Also keep outer HTML replace when SP sent a real HTML delta.
		if ( $fixed !== '' && $orig !== $fixed ) {
			$ops[] = array(
				'id'          => wp_generate_uuid4(),
				'violationId' => $violation,
				'selector'    => $selector,
				'op'          => 'setOuterHtml',
				'payload'     => array(
					'originalHtml' => $orig,
					'fixedHtml'    => $fixed,
					'parent_hint'  => $parent,
					'text'         => $text,
				),
				'status'      => 'pending',
				'appliedAt'   => current_time( 'mysql' ),
				'sourceHash'  => md5( $orig . '|' . $fixed . '|' . $parent ),
			);
		}

		if ( empty( $ops ) ) {
			return array(
				'ops'    => array(),
				'status' => 'failed',
				'reason' => 'No contrast ops could be built',
			);
		}

		return array(
			'ops'    => $ops,
			'status' => 'ok',
		);
	}

	/**
	 * Form label / aria-label — FluentForms durable + runtime replace.
	 *
	 * @return array{ops:array,status:string,reason?:string}
	 */
	private function normalize_form_label( $orig, $fixed, $selector, $violation ) {
		$ops = array();

		$aria = '';
		if ( preg_match( '/\baria-label=["\']([^"\']*)["\']/i', $fixed, $m ) ) {
			$aria = $m[1];
		}

		$form_id = 0;
		$field   = '';
		if ( preg_match( '/form#fluentform_(\d+)/i', $selector, $fm ) ) {
			$form_id = (int) $fm[1];
		}
		if ( preg_match( '/\bname=["\']([^"\']+)["\']/i', $orig . $fixed, $nm ) ) {
			$field = $nm[1];
		} elseif ( preg_match( '/\bid=["\']ff_\d+_([^"\']+)["\']/i', $orig . $fixed, $im ) ) {
			$field = $im[1];
		}

		if ( $form_id > 0 && $field !== '' && $aria !== '' ) {
			$ops[] = array(
				'id'          => wp_generate_uuid4(),
				'violationId' => $violation,
				'selector'    => $selector,
				'op'          => 'setFormFieldAttr',
				'payload'     => array(
					'form_id'    => $form_id,
					'field_name' => $field,
					'attr'       => 'aria-label',
					'value'      => $aria,
				),
				'status'      => 'pending',
				'appliedAt'   => current_time( 'mysql' ),
				'sourceHash'  => md5( $form_id . '|' . $field . '|' . $aria ),
			);
		}

		// Elementor form custom_id when SP renames id=form-field-X.
		$widget_id = '';
		if ( preg_match( '/\.elementor-element-([a-z0-9]+)/i', $selector, $wm ) ) {
			$widget_id = $wm[1];
		}
		$ph = '';
		if ( preg_match( '/\bplaceholder=["\']([^"\']*)["\']/i', $orig . $fixed, $pm ) ) {
			$ph = $pm[1];
		}
		$custom = '';
		if ( preg_match( '/\bid=["\']form-field-([^"\']+)["\']/i', $fixed, $cm ) ) {
			$custom = $cm[1];
		}
		if ( $widget_id !== '' && $ph !== '' && $custom !== '' ) {
			$ops[] = array(
				'id'          => wp_generate_uuid4(),
				'violationId' => $violation,
				'selector'    => $selector,
				'op'          => 'setElementorFormCustomId',
				'payload'     => array(
					'widget_id'   => $widget_id,
					'placeholder' => $ph,
					'custom_id'   => $custom,
				),
				'status'      => 'pending',
				'appliedAt'   => current_time( 'mysql' ),
				'sourceHash'  => md5( $widget_id . '|' . $ph . '|' . $custom ),
			);
		}

		if ( $fixed !== '' ) {
			$ops[] = array(
				'id'          => wp_generate_uuid4(),
				'violationId' => $violation,
				'selector'    => $selector,
				'op'          => 'setOuterHtml',
				'payload'     => array(
					'originalHtml'    => $orig,
					'fixedHtml'       => $fixed,
					'parent_hint'     => $this->extract_parent_hint( $selector ),
					'text'            => $this->inner_text( $fixed ),
					'nested_selector' => $selector,
					'nth'             => $this->nth_of_type_from_selector( $selector ),
				),
				'status'      => 'pending',
				'appliedAt'   => current_time( 'mysql' ),
				'sourceHash'  => md5( $orig . '|' . $fixed ),
			);
		}

		if ( empty( $ops ) ) {
			return array(
				'ops'    => array(),
				'status' => 'failed',
				'reason' => 'No label ops could be built',
			);
		}

		return array( 'ops' => $ops, 'status' => 'ok' );
	}

	/**
	 * landmark-unique: add aria-label on header/footer/nav (attr-only — never huge outerHTML).
	 *
	 * @return array{ops:array,status:string,reason?:string}
	 */
	private function normalize_landmark_unique( $orig, $fixed, $selector, $violation ) {
		// Only the landmark's own opening tag. A WordPress nav contains
		// aria-label="Open menu" on the toggle and aria-label on the overlay div.
		$fixed_open = $this->root_opening_tag( $fixed );
		$orig_open  = $this->root_opening_tag( $orig );
		$label      = $this->read_html_attr( $fixed_open, 'aria-label' );
		if ( $label === '' ) {
			return array(
				'ops'    => array(),
				'status' => 'failed',
				'reason' => 'No aria-label in fixedHtml for landmark-unique',
			);
		}

		// Already labeled correctly → smart noop.
		$orig_label = $this->read_html_attr( $orig_open, 'aria-label' );
		if ( $orig_label !== '' && $orig_label === $label ) {
			return array(
				'ops'    => array(),
				'status' => 'noop',
				'reason' => 'landmark already has aria-label=' . $label,
			);
		}

		$parent  = $this->extract_parent_hint( $selector );
		$tag     = $this->extract_tag( $orig !== '' ? $orig : $fixed, 'nav' );
		$nth     = $this->nth_of_type_from_selector( $selector );
		$root_open = $orig_open !== '' ? $orig_open : $fixed_open;
		// Inner ids (modal-1) are not the landmark. setAttr would relabel the dialog.
		$elem_id = $this->read_html_attr( $root_open, 'id' );
		if ( $elem_id === '' && preg_match( '/#(site-header|site-footer)\b/', $selector, $sm ) ) {
			$elem_id = $sm[1];
		}
		$data_id = $this->read_html_attr( $root_open, 'data-id' );

		$class_hint = '';
		$root_class = $this->read_html_attr( $root_open, 'class' );
		if ( $tag === 'nav' && preg_match( '/\bwp-block-navigation\b/', $root_class ) ) {
			// Layout hashes in the selector (wp-container-core-*-is-layout-*) change per save.
			$class_hint = 'wp-block-navigation';
		} elseif ( $tag === 'nav' && preg_match( '/site-navigation/i', $orig_open . ' ' . $selector ) ) {
			$class_hint = 'site-navigation';
		}

		// Prefer container id from selector path (e.g. div#content-2-2-2).
		if ( $parent === '' && preg_match( '/#([a-zA-Z][\w-]*)/', (string) $selector, $cm ) ) {
			$parent = $cm[1];
		}

		$ops = array();

		if ( $elem_id !== '' ) {
			$ops[] = array(
				'id'          => wp_generate_uuid4(),
				'violationId' => $violation,
				'selector'    => '#' . $elem_id,
				'op'          => 'setAttr',
				'payload'     => array(
					'tag'   => $tag,
					'id'    => $elem_id,
					'attr'  => 'aria-label',
					'value' => $label,
				),
				'status'      => 'pending',
				'appliedAt'   => current_time( 'mysql' ),
				'sourceHash'  => md5( $elem_id . '|aria-label|' . $label ),
			);
		}

		$ops[] = array(
			'id'          => wp_generate_uuid4(),
			'violationId' => $violation,
			'selector'    => $selector,
			'op'          => 'setAttrInParent',
			'payload'     => array(
				'tag'              => $tag,
				'attr'             => 'aria-label',
				'value'            => $label,
				'parent_hint'      => $parent !== '' ? $parent : ( $data_id !== '' ? 'elementor-element-' . $data_id : '' ),
				'class_hint'       => $class_hint,
				'match_data_id'    => $data_id,
				'nth'              => $nth,
				'match_attr'       => $orig_label !== '' ? 'aria-label' : '',
				'match_attr_value' => $orig_label,
				'nested_selector'  => $selector,
			),
			'status'      => 'pending',
			'appliedAt'   => current_time( 'mysql' ),
			'sourceHash'  => md5( $parent . '|' . $tag . '|aria-label|' . $label . '|' . $data_id . '|nth:' . $nth . '|' . $orig_label ),
		);

		// Attr-only opening-tag swap is handled by setAttrInParent + nested_selector.
		// Emitting setOuterHtml here duplicates work and can hit the wrong duplicate landmark.

		return array( 'ops' => $ops, 'status' => 'ok' );
	}

	/**
	 * @return array{ops:array,status:string,reason?:string}
	 */
	private function normalize_duplicate_id( $orig, $fixed, $selector, $violation ) {
		$ops    = array();
		$parent = $this->extract_parent_hint( $selector );
		if ( $parent === '' && preg_match( '/\bclass=["\'][^"\']*\b(elementor-element-[a-z0-9]+)\b/i', $selector . ' ' . $orig, $pm ) ) {
			$parent = $pm[1];
		}
		// data-id is not the HTML id. \bid= matches inside data-id and would treat a rename as a no-op.
		$old_id = $this->read_html_attr( $orig, 'id' );
		$new_id = $this->read_html_attr( $fixed, 'id' );

		$nth       = $this->nth_of_type_from_selector( $selector );
		$text      = $this->inner_text( $orig );
		$tag       = $this->extract_tag( $orig, 'span' );
		$widget_id = '';
		if ( preg_match_all( '/\.elementor-element-([a-z0-9]+)/i', $selector, $all ) ) {
			$widget_id = (string) end( $all[1] );
		}

		$is_keep   = ( $orig === $fixed || ( $old_id !== '' && $old_id === $new_id ) );
		$is_el_btn = ( $parent !== '' && (bool) preg_match( '/elementor-button|elementor-widget-button/i', $selector . $orig . $fixed ) );

		// Policy: apply SP ids as-is. Keep / identical → noop (never invent afe-* ids).
		if ( $is_keep ) {
			return array(
				'ops'    => array(),
				'status' => 'noop',
				'reason' => 'No-op: duplicate-id keep (original id === fixed id); no change to apply',
			);
		}

		// Never rename skip targets — report only.
		$protected_ids = array( 'main-content', 'wp--skip-link--target', 'wp-skip-link' );
		if ( $old_id !== '' && in_array( strtolower( $old_id ), $protected_ids, true ) ) {
			return array(
				'ops'    => array(),
				'status' => 'noop',
				'reason' => 'Refusing to rename protected id #' . $old_id . '; rename the other duplicate instead',
			);
		}

		/*
		 * Elementor button widgets often render TWO <a> tags with the same CSS ID.
		 * When SP renames, also strip id from the empty twin so the loop stops.
		 */
		if ( $is_el_btn ) {
			$ops[] = array(
				'id'          => wp_generate_uuid4(),
				'violationId' => $violation,
				'selector'    => $selector,
				'op'          => 'dedupeElementorButtonIds',
				'payload'     => array(
					'parent_hint' => $parent,
					'keep_id'     => $new_id !== '' ? $new_id : $old_id,
					'old_id'      => $old_id,
					'class_hint'  => 'elementor-button',
				),
				'status'      => 'pending',
				'appliedAt'   => current_time( 'mysql' ),
				'sourceHash'  => md5( 'dedupe|' . $parent . '|' . $old_id ),
			);
		}

		// Empty-twin loop is only the extra <a> Elementor prints beside a button.
		// A widget <div id="book-consult-2"> with :nth-of-type(3) is a real rename
		// (book-consult-2 → book-consult-2-2). Treating that as a twin drops the
		// rename and the API still reports applied.
		$root_is_anchor = (bool) preg_match( '/^<\s*a\b/i', ltrim( $orig ) );
		$twin_loop      = $is_el_btn && $root_is_anchor && (
			$text === ''
			|| ( (int) $nth >= 2 && (bool) preg_match( '/-\d+$/', $old_id ) )
		);
		if ( $twin_loop ) {
			return array(
				'ops'    => $ops,
				'status' => empty( $ops ) ? 'noop' : 'ok',
				'reason' => 'Elementor empty-twin duplicate-id: strip empty id only',
			);
		}

		if ( $old_id === '' || $new_id === '' || $old_id === $new_id ) {
			return array(
				'ops'    => array(),
				'status' => 'noop',
				'reason' => 'No-op: no id rename in fixedHtml',
			);
		}

		$class_hint = '';
		$root_tag   = '';
		if ( preg_match( '/^<\s*[a-z][a-z0-9]*\b[^>]*>/is', ltrim( $orig ), $rm ) ) {
			$root_tag = $rm[0];
		}
		if ( $is_el_btn && preg_match( '/(?<![\w-])class\s*=\s*["\'][^"\']*\belementor-button\b/i', $root_tag ) ) {
			$class_hint = 'elementor-button';
		}
		$match_data_id = $this->read_html_attr( $root_tag, 'data-id' );
		$ops[]      = array(
			'id'          => wp_generate_uuid4(),
			'violationId' => $violation,
			'selector'    => $selector,
			'op'          => 'setAttrInParent',
				'payload'     => array(
					'tag'           => $tag,
					'attr'          => 'id',
					'value'         => $new_id,
					'parent_hint'   => $parent,
					'match_id'      => $old_id,
					'match_data_id' => $match_data_id,
					'class_hint'    => $class_hint,
					'nth'           => $nth,
					'match_text'    => $text,
				),
			'status'      => 'pending',
			'appliedAt'   => current_time( 'mysql' ),
			'sourceHash'  => md5( $parent . '|' . $old_id . '|' . $new_id . '|' . $nth . '|' . $text ),
		);

		if ( $widget_id !== '' && $is_el_btn ) {
			$ops[] = array(
				'id'          => wp_generate_uuid4(),
				'violationId' => $violation,
				'selector'    => $selector,
				'op'          => 'setElementorCssId',
				'payload'     => array(
					'widget_id' => $widget_id,
					'css_id'    => $new_id,
				),
				'status'      => 'pending',
				'appliedAt'   => current_time( 'mysql' ),
				'sourceHash'  => md5( 'cssid|' . $widget_id . '|' . $new_id ),
			);
		}

		$ph = '';
		if ( preg_match( '/\bplaceholder=["\']([^"\']*)["\']/i', $orig . $fixed, $pm ) ) {
			$ph = $pm[1];
		}
		$custom = '';
		if ( preg_match( '/\bid=["\']form-field-([^"\']+)["\']/i', $fixed, $cm ) ) {
			$custom = $cm[1];
		}
		if ( $widget_id !== '' && $ph !== '' && $custom !== '' ) {
			$ops[] = array(
				'id'          => wp_generate_uuid4(),
				'violationId' => $violation,
				'selector'    => $selector,
				'op'          => 'setElementorFormCustomId',
				'payload'     => array(
					'widget_id'   => $widget_id,
					'placeholder' => $ph,
					'custom_id'   => $custom,
				),
				'status'      => 'pending',
				'appliedAt'   => current_time( 'mysql' ),
				'sourceHash'  => md5( $widget_id . '|' . $ph . '|' . $custom ),
			);
		}

		if ( $fixed !== '' && $orig !== $fixed && strtolower( $tag ) !== 'svg' ) {
			$ops[] = array(
				'id'          => wp_generate_uuid4(),
				'violationId' => $violation,
				'selector'    => $selector,
				'op'          => 'setOuterHtml',
				'payload'     => array(
					'originalHtml' => $orig,
					'fixedHtml'    => $fixed,
					'parent_hint'  => $parent,
					'text'         => $this->inner_text( $fixed ),
					'nth'           => $nth,
					'match_id'      => $old_id,
					'match_data_id' => $match_data_id,
				),
				'status'      => 'pending',
				'appliedAt'   => current_time( 'mysql' ),
				'sourceHash'  => md5( $orig . '|' . $fixed . '|' . $parent . '|' . $nth ),
			);
		}

		if ( empty( $ops ) ) {
			return array(
				'ops'    => array(),
				'status' => 'failed',
				'reason' => 'No duplicate-id ops could be built',
			);
		}
		return array( 'ops' => $ops, 'status' => 'ok' );
	}

	/**
	 * link-name: aria-label on <a>, alt on nested <img>, or any other fixedHtml delta (data-a11y-skip).
	 *
	 * @return array{ops:array,status:string,reason?:string}
	 */
	private function normalize_link_name( $orig, $fixed, $selector, $violation ) {
		$ops = array();

		// Image-only link: alt on nested img.
		if ( preg_match( '/<img\b[^>]*>/i', $fixed )
			&& preg_match( '/\balt=["\']([^"\']+)["\']/i', $fixed, $am )
			&& trim( $am[1] ) !== ''
		) {
			$src = '';
			if ( preg_match( '/\bsrc=["\']([^"\']+)["\']/i', $orig . $fixed, $sm ) ) {
				$src = $sm[1];
			}
			$ops[] = array(
				'id'          => wp_generate_uuid4(),
				'violationId' => $violation,
				'selector'    => $selector,
				'op'          => 'setImageAlt',
				'payload'     => array(
					'src' => $src,
					'alt' => $am[1],
				),
				'status'      => 'pending',
				'appliedAt'   => current_time( 'mysql' ),
				'sourceHash'  => md5( $src . '|alt|' . $am[1] ),
			);
		}

		$label = '';
		if ( preg_match( '/\baria-label=["\']([^"\']+)["\']/i', $fixed, $lm ) && trim( $lm[1] ) !== '' ) {
			$label = trim( $lm[1] );
		}
		if ( $label === '' && empty( $ops ) ) {
			if ( $orig !== '' && $fixed !== '' && $orig !== $fixed
				&& preg_match( '/^<\s*a\b/i', ltrim( $orig ) )
				&& preg_match( '/^<\s*a\b/i', ltrim( $fixed ) )
			) {
				return $this->outer_html_op( $orig, $fixed, $selector, $violation );
			}
			return array(
				'ops'    => array(),
				'status' => 'noop',
				'reason' => 'No-op: fixedHtml has no aria-label/alt change to apply',
			);
		}
		if ( $label === '' ) {
			return array( 'ops' => $ops, 'status' => 'ok' );
		}

		// Prefer exact <a> outerHTML swap from SP (reliable for icon/social links).
		if ( $orig !== '' && $fixed !== '' && $orig !== $fixed
			&& preg_match( '/^<\s*a\b/i', ltrim( $orig ) )
			&& preg_match( '/^<\s*a\b/i', ltrim( $fixed ) )
		) {
			$outer = $this->outer_html_op( $orig, $fixed, $selector, $violation );
			if ( $outer['status'] === 'ok' && ! empty( $outer['ops'] ) ) {
				$ops = array_merge( $ops, $outer['ops'] );
				return array( 'ops' => $ops, 'status' => 'ok' );
			}
		}

		// Fallback: set aria-label by href (no invented labels).
		$parent     = $this->extract_parent_hint( $selector );
		$href       = $this->extract_attr( $orig !== '' ? $orig : $fixed, 'href' );
		$match_text = $this->inner_text( $orig );
		$ops[]      = array(
			'id'          => wp_generate_uuid4(),
			'violationId' => $violation,
			'selector'    => $selector,
			'op'          => 'setAttrInParent',
			'payload'     => array(
				'tag'         => 'a',
				'attr'        => 'aria-label',
				'value'       => $label,
				'parent_hint' => $parent,
				'match_href'  => $href,
				// Empty text must not match every icon link — only pass when non-empty.
				'match_text'  => $match_text !== '' ? $match_text : null,
				'nth'         => $this->nth_of_type_from_selector( $selector ),
				'class_hint'  => $this->prefer_class( $orig ),
				'nested_selector' => $selector,
			),
			'status'      => 'pending',
			'appliedAt'   => current_time( 'mysql' ),
			'sourceHash'  => md5( $selector . '|aria-label|' . $label . '|' . $href ),
		);

		// Drop broken empty aria-labelledby when replacing with aria-label.
		if ( preg_match( '/\baria-labelledby=/i', $orig ) && preg_match( '/\baria-label=/i', $fixed ) ) {
			$ops[] = array(
				'id'          => wp_generate_uuid4(),
				'violationId' => $violation,
				'selector'    => $selector,
				'op'          => 'removeAttr',
				'payload'     => array(
					'tag'         => 'a',
					'attr'        => 'aria-labelledby',
					'parent_hint' => $parent,
					'match_href'  => $this->extract_attr( $orig, 'href' ),
					'nth'         => $this->nth_of_type_from_selector( $selector ),
				),
				'status'      => 'pending',
				'appliedAt'   => current_time( 'mysql' ),
				'sourceHash'  => md5( $selector . '|rm-labelledby' ),
			);
		}

		return array( 'ops' => $ops, 'status' => 'ok' );
	}

	/**
	 * bypass / skip-navigation: only apply skip-link markup present in fixedHtml (never invent).
	 *
	 * @return array{ops:array,status:string,reason?:string}
	 */
	private function normalize_bypass( $orig, $fixed, $selector, $violation ) {
		// SP sometimes only marks a landmark (Elementor section) with role=main + tabindex
		// and sends no skip-link markup — apply those attrs instead of no-op.
		$landmark = $this->normalize_bypass_landmark_attrs( $orig, $fixed, $selector, $violation );
		if ( $landmark['status'] === 'ok' ) {
			return $landmark;
		}

		$src = $fixed !== '' ? $fixed : $orig;
		if ( ! preg_match( '/<a\b[^>]*(?:class=["\'][^"\']*\bskip-link\b|href=["\']#[^"\']+["\'])[^>]*>.*?<\/a>/is', $src, $am )
			&& ! preg_match( '/<a\b[^>]*href=["\']#([^"\']+)["\'][^>]*class=["\'][^"\']*\bskip-link\b/is', $src )
		) {
			return array(
				'ops'    => array(),
				'status' => 'noop',
				'reason' => 'No-op: fixedHtml has no skip-link markup to apply',
			);
		}

		$href_src  = $src;
		$href      = $this->extract_attr( $href_src, 'href' );
		$target_id = '';
		if ( $href !== '' && isset( $href[0] ) && $href[0] === '#' ) {
			$target_id = substr( $href, 1 );
		}
		if ( $target_id === '' && preg_match( '/href=["\']#([^"\']+)["\']/i', $src, $hm ) ) {
			$target_id = $hm[1];
		}
		if ( $target_id === '' ) {
			return array(
				'ops'    => array(),
				'status' => 'noop',
				'reason' => 'No-op: skip-link has no hash target id',
			);
		}

		$label = 'Skip to content';
		if ( preg_match( '/<a\b[^>]*>(.*?)<\/a>/is', $src, $lm ) ) {
			$text = trim( wp_strip_all_tags( $lm[1] ) );
			if ( $text !== '' ) {
				$label = $text;
			}
		}

		$ops = array(
			array(
				'id'          => wp_generate_uuid4(),
				'violationId' => $violation,
				'selector'    => $selector,
				'op'          => 'injectSkipLink',
				'payload'     => array(
					'target_id' => $target_id,
					'label'     => $label,
				),
				'status'      => 'pending',
				'appliedAt'   => current_time( 'mysql' ),
				'sourceHash'  => md5( 'skip-link|' . $target_id . '|' . $label ),
			),
			array(
				'id'          => wp_generate_uuid4(),
				'violationId' => $violation,
				'selector'    => $selector,
				'op'          => 'ensureSkipTarget',
				'payload'     => array(
					'target_id' => $target_id,
					'role_main' => true,
				),
				'status'      => 'pending',
				'appliedAt'   => current_time( 'mysql' ),
				'sourceHash'  => md5( 'skip|' . $target_id ),
			),
			array(
				'id'          => wp_generate_uuid4(),
				'violationId' => $violation,
				'selector'    => $selector,
				'op'          => 'injectCssBlock',
				'payload'     => array(
					'css' => '.skip-link{position:absolute;left:-9999px;top:auto;width:1px;height:1px;overflow:hidden;}.skip-link:focus,.screen-reader-text:focus{position:static!important;left:auto!important;clip:auto!important;clip-path:none!important;width:auto!important;height:auto!important;overflow:visible!important;z-index:100000;}',
				),
				'status'      => 'pending',
				'appliedAt'   => current_time( 'mysql' ),
				'sourceHash'  => md5( 'skip-focus-css' ),
			),
		);

		return array( 'ops' => $ops, 'status' => 'ok', 'reason' => 'Apply skip link from fixedHtml + ensure #' . $target_id );
	}

	/**
	 * focus-visible:
	 * - css-append (fix.css + :focus/:focus-visible) → append to the runtime stylesheet
	 * - element rows (fixedHtml style attr) → opening-tag / attr patches
	 *
	 * @param array $fix Full SP fix (css, fixType).
	 * @return array{ops:array,status:string,reason?:string}
	 */
	private function normalize_focus_visible( $orig, $fixed, $selector, $violation, array $fix = array() ) {
		// Bare CSS rules (SP sometimes sends rule text without <style> wrapper).
		$orig_trim  = trim( $orig );
		$fixed_trim = trim( $fixed );
		if ( $fixed_trim !== '' && $fixed_trim === $orig_trim ) {
			return array(
				'ops'    => array(),
				'status' => 'noop',
				'reason' => 'No-op: originalHtml and fixedHtml are identical; no change to apply',
			);
		}

		$sp_css = $this->extract_fix_css( $fix );
		if ( $sp_css !== '' ) {
			$fix_type = isset( $fix['fixType'] ) ? strtolower( trim( (string) $fix['fixType'] ) ) : '';
			// Pseudo-state rules (:focus-visible etc.) cannot be applied via style= inline.
			if ( $fix_type === 'css-append' || $this->css_has_state_pseudos( $sp_css ) ) {
				return $this->inject_css_append_op(
					$sp_css,
					$violation,
					'Append CSS field to the runtime stylesheet (css-append)',
					'focus-sp-css|'
				);
			}
			return $this->focus_visible_inline_ops_from_css(
				$sp_css,
				$violation,
				'Inline focus styles from SP css field',
				'focus-sp-css-inline|'
			);
		}

		$css = '';
		if ( preg_match( '/<style\b[^>]*>([\s\S]*?)<\/style>/i', $fixed, $sm ) ) {
			$css = trim( $sm[1] );
		} elseif ( $this->is_bare_css_snippet( $fixed_trim ) ) {
			$css = $fixed_trim;
		}

		$is_style_payload = $css !== '' && (
			preg_match( '/\b(style|link)\b/i', $selector )
			|| preg_match( '/^<\s*style\b/i', $orig_trim . $fixed_trim )
			|| $this->is_bare_css_snippet( $fixed_trim )
		);

		if ( $is_style_payload ) {
			$orig_css = '';
			if ( preg_match( '/<style\b[^>]*>([\s\S]*?)<\/style>/i', $orig, $om ) ) {
				$orig_css = trim( $om[1] );
			} elseif ( $this->is_bare_css_snippet( $orig_trim ) ) {
				$orig_css = $orig_trim;
			}
			if ( $css === $orig_css ) {
				return array(
					'ops'    => array(),
					'status' => 'noop',
					'reason' => 'No-op: no distinct focus CSS in fixedHtml',
				);
			}

			return $this->focus_visible_inline_ops_from_css(
				$css,
				$violation,
				'Inline focus styles from CSS selectors in fixedHtml',
				'focus-inline|'
			);
		}

		if ( $fixed !== '' && $fixed !== $orig && ! preg_match( '/^<\s*body\b/i', ltrim( $fixed ) ) ) {
			$remove_ops = $this->diff_removed_attrs( $orig, $fixed, $selector, $violation );
			$href       = $this->extract_attr( $orig !== '' ? $orig : $fixed, 'href' );
			if ( ! empty( $remove_ops ) ) {
				foreach ( $remove_ops as $i => $op ) {
					if ( $href !== '' ) {
						$remove_ops[ $i ]['payload']['match_href'] = $href;
					}
				}
				return array(
					'ops'    => $remove_ops,
					'status' => 'ok',
					'reason' => 'Remove attrs from focus-visible element (e.g. tabindex)',
				);
			}
			$style_patch = $this->focus_visible_element_opening_style_patch( $orig, $fixed, $selector, $violation );
			if ( $style_patch !== null ) {
				return $style_patch;
			}
			return $this->outer_html_op( $orig, $fixed, $selector, $violation );
		}

		if ( $fixed_trim === '' && $this->is_bare_css_snippet( $orig_trim ) ) {
			return array(
				'ops'    => array(),
				'status' => 'noop',
				'reason' => 'No-op: external CSS row needs non-empty fix.css from SentryPrime (css-append)',
			);
		}

		return array(
			'ops'    => array(),
			'status' => 'noop',
			'reason' => 'No-op: originalHtml and fixedHtml are identical or unusable for focus-visible',
		);
	}

	/**
	 * SP css-append payload: override rules live in fix.css (not originalHtml).
	 *
	 * @param array $fix
	 * @return string
	 */
	private function extract_fix_css( array $fix ) {
		if ( ! isset( $fix['css'] ) || ! is_string( $fix['css'] ) ) {
			return '';
		}
		return trim( $fix['css'] );
	}

	/**
	 * @param string $css
	 * @return bool
	 */
	private function css_has_state_pseudos( $css ) {
		return (bool) preg_match(
			'/:(?:focus-visible|focus|hover|active|visited|focus-within)\b/i',
			(string) $css
		);
	}

	/**
	 * @param string $css
	 * @param string $violation
	 * @param string $reason
	 * @param string $hash_prefix
	 * @return array{ops:array,status:string,reason?:string}
	 */
	private function inject_css_append_op( $css, $violation, $reason, $hash_prefix ) {
		$css = trim( (string) $css );
		if ( $css === '' ) {
			return array(
				'ops'    => array(),
				'status' => 'failed',
				'reason' => 'Empty css for injectCssBlock',
			);
		}
		$ops = array(
			array(
				'id'          => wp_generate_uuid4(),
				'violationId' => $violation,
				'selector'    => '',
				'op'          => 'injectCssBlock',
				'payload'     => array(
					'css' => $css,
				),
				'status'      => 'pending',
				'appliedAt'   => current_time( 'mysql' ),
				'sourceHash'  => md5( $hash_prefix . $css ),
			),
		);
		foreach ( $this->inline_ops_for_non_state_css( $css, $violation, $hash_prefix ) as $inline_op ) {
			$ops[] = $inline_op;
		}
		return array(
			'ops'    => $ops,
			'status' => 'ok',
			'reason' => $reason,
		);
	}

	/**
	 * Declarations that do not depend on :focus / :hover can also live on style="".
	 * State rules stay in the runtime stylesheet; a style attribute would apply all the time.
	 *
	 * @param string $css
	 * @param string $violation
	 * @param string $hash_prefix
	 * @return array<int,array<string,mixed>>
	 */
	private function inline_ops_for_non_state_css( $css, $violation, $hash_prefix ) {
		$ops  = array();
		$seen = array();
		if ( ! preg_match_all( '/([^{}@]+)\{([^{}]+)\}/', (string) $css, $matches, PREG_SET_ORDER ) ) {
			return $ops;
		}
		foreach ( $matches as $m ) {
			$style = $this->normalize_css_decls_string( trim( $m[2] ) );
			if ( $style === '' ) {
				continue;
			}
			foreach ( array_map( 'trim', explode( ',', $m[1] ) ) as $sel ) {
				if ( $sel === '' || strpos( $sel, '@' ) === 0 ) {
					continue;
				}
				if ( preg_match( '/:(?:focus-visible|focus|hover|active|visited|focus-within)\b/i', $sel ) ) {
					continue;
				}
				$base = $this->strip_css_pseudos( $sel );
				if ( $base === '' ) {
					continue;
				}
				$key = $base . '|' . $style;
				if ( isset( $seen[ $key ] ) ) {
					continue;
				}
				$seen[ $key ] = true;
				$ops[]        = array(
					'id'          => wp_generate_uuid4(),
					'violationId' => $violation,
					'selector'    => $base,
					'op'          => 'setInlineStyleBySelector',
					'payload'     => array(
						'selector' => $base,
						'style'    => $style,
					),
					'status'      => 'pending',
					'appliedAt'   => current_time( 'mysql' ),
					'sourceHash'  => md5( $hash_prefix . 'inline|' . $base . '|' . $style ),
				);
			}
		}
		return $ops;
	}

	/**
	 * SP css-append: non-empty fix.css → injectCssBlock (shared by focus-visible, target-size, text-spacing).
	 *
	 * @param array  $fix
	 * @param string $violation
	 * @param string $hash_prefix
	 * @return array{ops:array,status:string,reason?:string}|null
	 */
	private function normalize_css_append_from_fix( array $fix, $violation, $hash_prefix ) {
		$sp_css = $this->extract_fix_css( $fix );
		if ( $sp_css === '' ) {
			return null;
		}
		return $this->inject_css_append_op(
			$sp_css,
			$violation,
			'Append CSS field to the runtime stylesheet (css-append)',
			$hash_prefix
		);
	}

	/**
	 * bypass landmark-only: add role / tabindex / id from fixedHtml onto Elementor section.
	 *
	 * @return array{ops:array,status:string,reason?:string}
	 */
	private function normalize_bypass_landmark_attrs( $orig, $fixed, $selector, $violation ) {
		$orig_t  = ltrim( (string) $orig );
		$fixed_t = ltrim( (string) $fixed );
		if ( $orig_t === '' || $fixed_t === '' || $orig_t === $fixed_t ) {
			return array( 'ops' => array(), 'status' => 'noop' );
		}
		// Skip-link payloads are handled by the main bypass path.
		if ( preg_match( '/<a\b[^>]*\bskip-link\b/i', $fixed_t ) ) {
			return array( 'ops' => array(), 'status' => 'noop' );
		}
		if ( ! preg_match( '/^<\s*([a-z][a-z0-9]*)\b/i', $orig_t, $tm )
			|| ! preg_match( '/^<\s*[a-z][a-z0-9]*\b/i', $fixed_t )
		) {
			return array( 'ops' => array(), 'status' => 'noop' );
		}
		$tag = strtolower( $tm[1] );
		if ( $tag === 'a' ) {
			return array( 'ops' => array(), 'status' => 'noop' );
		}

		$orig_attrs  = array();
		$fixed_attrs = array();
		if ( preg_match( '/^<\s*[a-z][a-z0-9]*\b([^>]*)>/is', $orig_t, $om ) ) {
			$orig_attrs = $this->parse_attrs( $om[1] );
		}
		if ( preg_match( '/^<\s*[a-z][a-z0-9]*\b([^>]*)>/is', $fixed_t, $fm ) ) {
			$fixed_attrs = $this->parse_attrs( $fm[1] );
		}

		$data_id = '';
		if ( isset( $orig_attrs['data-id'] ) && $orig_attrs['data-id'] !== '' ) {
			$data_id = (string) $orig_attrs['data-id'];
		} elseif ( isset( $fixed_attrs['data-id'] ) && $fixed_attrs['data-id'] !== '' ) {
			$data_id = (string) $fixed_attrs['data-id'];
		} elseif ( preg_match( '/elementor-element-([a-z0-9]+)/i', $orig_t . ' ' . $fixed_t, $em ) ) {
			$data_id = $em[1];
		} elseif ( preg_match( '/#([a-f0-9]{6,10})\b/i', (string) $selector, $sm ) ) {
			$data_id = $sm[1];
		}

		$parent = $this->extract_parent_hint( $selector );
		if ( $data_id !== '' ) {
			$parent = 'elementor-element-' . $data_id;
		} elseif ( $parent === '' && preg_match( '/\bclass=["\'][^"\']*\b(elementor-element-[a-z0-9]+)\b/i', $orig_t, $cm ) ) {
			$parent = $cm[1];
		}

		$ops = array();
		foreach ( array( 'role', 'tabindex', 'id' ) as $attr ) {
			$new_val = isset( $fixed_attrs[ $attr ] ) ? (string) $fixed_attrs[ $attr ] : '';
			$old_val = isset( $orig_attrs[ $attr ] ) ? (string) $orig_attrs[ $attr ] : '';
			if ( $new_val === '' || $new_val === $old_val ) {
				continue;
			}
			// Only accept landmark-ish attrs from this path.
			if ( $attr === 'role' && strtolower( $new_val ) !== 'main' ) {
				continue;
			}
			$elem_id = isset( $orig_attrs['id'] ) ? (string) $orig_attrs['id'] : '';
			if ( $elem_id !== '' ) {
				$ops[] = array(
					'id'          => wp_generate_uuid4(),
					'violationId' => $violation,
					'selector'    => '#' . $elem_id,
					'op'          => 'setAttr',
					'payload'     => array(
						'tag'   => $tag,
						'id'    => $elem_id,
						'attr'  => $attr,
						'value' => $new_val,
					),
					'status'      => 'pending',
					'appliedAt'   => current_time( 'mysql' ),
					'sourceHash'  => md5( 'bypass-id|' . $elem_id . '|' . $attr . '|' . $new_val ),
				);
			}
			$ops[] = array(
				'id'          => wp_generate_uuid4(),
				'violationId' => $violation,
				'selector'    => $selector,
				'op'          => 'setAttrInParent',
				'payload'     => array(
					'tag'             => $tag,
					'attr'            => $attr,
					'value'           => $new_val,
					'parent_hint'     => $parent,
					'match_data_id'   => $data_id,
					'match_id'        => $elem_id,
					'class_hint'      => $parent,
					'nested_selector' => $selector,
				),
				'status'      => 'pending',
				'appliedAt'   => current_time( 'mysql' ),
				'sourceHash'  => md5( 'bypass-landmark|' . $data_id . '|' . $attr . '|' . $new_val ),
			);
		}

		if ( empty( $ops ) ) {
			return array( 'ops' => array(), 'status' => 'noop' );
		}
		return array(
			'ops'    => $ops,
			'status' => 'ok',
			'reason' => 'Apply bypass landmark attrs (role/tabindex) on Elementor section',
		);
	}

	/**
	 * @param string $snippet
	 * @return bool
	 */
	private function is_bare_css_snippet( $snippet ) {
		$snippet = trim( (string) $snippet );
		return $snippet !== ''
			&& ! preg_match( '/^<\s*[a-z]/i', $snippet )
			&& preg_match( '/[{;]/', $snippet );
	}

	/**
	 * @param string $decls
	 * @return bool
	 */
	private function css_declarations_remove_outline( $decls ) {
		$decls = strtolower( (string) $decls );
		return (bool) preg_match( '/(?:^|[;{]\s*)-moz-outline\s*:\s*none|(?:^|[;{]\s*)outline\s*:\s*(?:none|0(?:px)?)\b/', $decls );
	}

	/**
	 * Element fix where only inline style loses outline — patch opening tag only (not full outerHTML).
	 *
	 * @param string $orig
	 * @param string $fixed
	 * @param string $selector
	 * @param string $violation
	 * @return array{ops:array,status:string,reason?:string}|null
	 */
	private function focus_visible_element_opening_style_patch( $orig, $fixed, $selector, $violation ) {
		if ( ! preg_match( '/^<\s*a\b/is', ltrim( $orig ) ) || ! preg_match( '/^<\s*a\b/is', ltrim( $fixed ) ) ) {
			return null;
		}
		if ( ! preg_match( '/^<\s*a\b[^>]*>/is', ltrim( $orig ), $oo ) || ! preg_match( '/^<\s*a\b[^>]*>/is', ltrim( $fixed ), $fo ) ) {
			return null;
		}
		if ( $oo[0] === $fo[0] ) {
			return null;
		}
		$orig_style  = $this->extract_attr( $oo[0], 'style' );
		$fixed_style = $this->extract_attr( $fo[0], 'style' );
		if ( ! $this->css_declarations_remove_outline( $orig_style ) || $this->css_declarations_remove_outline( $fixed_style ) ) {
			return null;
		}
		$result = $this->outer_html_op( $oo[0], $fo[0], $selector, $violation );
		if ( empty( $result['ops'] ) ) {
			return null;
		}
		$mfp = $this->extract_attr( $oo[0], 'data-mfp-src' );
		if ( $mfp !== '' ) {
			$result['ops'][0]['payload']['match_mfp_src'] = $mfp;
		}
		$result['reason'] = 'Remove outline from inline style on focus-visible element (opening tag patch)';
		return $result;
	}

	/**
	 * Build setInlineStyleBySelector ops from a CSS rules string.
	 *
	 * @param string $css
	 * @param string $violation
	 * @param string $reason
	 * @param string $hash_prefix
	 * @return array{ops:array,status:string,reason?:string}
	 */
	private function focus_visible_inline_ops_from_css( $css, $violation, $reason, $hash_prefix ) {
		$rules = $this->parse_css_rules_for_inline( $css );
		if ( empty( $rules ) ) {
			return array(
				'ops'    => array(),
				'status' => 'failed',
				'reason' => 'Could not parse selectors from focus-visible CSS',
			);
		}

		$ops = array();
		foreach ( $rules as $rule ) {
			$ops[] = array(
				'id'          => wp_generate_uuid4(),
				'violationId' => $violation,
				'selector'    => $rule['selector'],
				'op'          => 'setInlineStyleBySelector',
				'payload'     => array(
					'selector' => $rule['selector'],
					'style'    => $rule['style'],
				),
				'status'      => 'pending',
				'appliedAt'   => current_time( 'mysql' ),
				'sourceHash'  => md5( $hash_prefix . $rule['selector'] . '|' . $rule['style'] ),
			);
		}

		return array(
			'ops'    => $ops,
			'status' => 'ok',
			'reason' => $reason,
		);
	}

	/**
	 * Parse CSS rules into base selectors (pseudos stripped) + declaration strings.
	 *
	 * @param string $css
	 * @return array<int,array{selector:string,style:string}>
	 */
	private function parse_css_rules_for_inline( $css ) {
		$css   = (string) $css;
		$out   = array();
		$seen  = array();
		if ( ! preg_match_all( '/([^{}@]+)\{([^{}]+)\}/', $css, $matches, PREG_SET_ORDER ) ) {
			return $out;
		}
		foreach ( $matches as $m ) {
			$sel_list = $m[1];
			$decls    = trim( $m[2] );
			$style    = $this->normalize_css_decls_string( $decls );
			if ( $style === '' ) {
				continue;
			}
			foreach ( array_map( 'trim', explode( ',', $sel_list ) ) as $sel ) {
				if ( $sel === '' || strpos( $sel, '@' ) === 0 ) {
					continue;
				}
				$base = $this->strip_css_pseudos( $sel );
				if ( $base === '' ) {
					continue;
				}
				$key = $base . '|' . $style;
				if ( isset( $seen[ $key ] ) ) {
					continue;
				}
				$seen[ $key ] = true;
				$out[]        = array(
					'selector' => $base,
					'style'    => $style,
				);
			}
		}
		return $out;
	}

	/**
	 * Remove :hover/:focus/::before etc. so we can match the element itself.
	 *
	 * @param string $selector
	 * @return string
	 */
	private function strip_css_pseudos( $selector ) {
		$sel = trim( (string) $selector );
		$sel = preg_replace( '/::[a-z0-9_-]+(\([^)]*\))?/i', '', $sel );
		$sel = preg_replace( '/:not\s*\([^)]*\)/i', '', $sel );
		$sel = preg_replace( '/:[a-z0-9_-]+(\([^)]*\))?/i', '', $sel );
		$sel = trim( preg_replace( '/\s+/', ' ', (string) $sel ) );
		return $sel;
	}

	/**
	 * @param array<string,string> $updates
	 * @return string
	 */
	private function updates_to_style_string( array $updates ) {
		$parts = array();
		foreach ( $updates as $prop => $val ) {
			$prop = strtolower( trim( (string) $prop ) );
			$val  = trim( (string) $val );
			if ( $prop === '' || $val === '' ) {
				continue;
			}
			$parts[] = $prop . ': ' . $val;
		}
		return implode( '; ', $parts );
	}

	/**
	 * @param string $decls
	 * @return string
	 */
	private function normalize_css_decls_string( $decls ) {
		$parts = array();
		foreach ( array_map( 'trim', explode( ';', (string) $decls ) ) as $part ) {
			if ( strpos( $part, ':' ) === false ) {
				continue;
			}
			list( $name, $val ) = array_map( 'trim', explode( ':', $part, 2 ) );
			$name = strtolower( preg_replace( '/^-moz-/', '', $name ) );
			if ( $name === '' || $val === '' ) {
				continue;
			}
			$parts[] = $name . ': ' . $val;
		}
		return implode( '; ', $parts );
	}

	/**
	 * frame-title: set title on iframe matched by src.
	 *
	 * @return array{ops:array,status:string,reason?:string}
	 */
	private function normalize_frame_title( $orig, $fixed, $selector, $violation ) {
		$title = $this->extract_attr( $fixed, 'title' );
		$src   = $this->extract_attr( $orig !== '' ? $orig : $fixed, 'src' );
		if ( $title === '' ) {
			return array(
				'ops'    => array(),
				'status' => 'noop',
				'reason' => 'No-op: fixedHtml has no title attribute to apply',
			);
		}

		return array(
			'ops' => array(
				array(
					'id'          => wp_generate_uuid4(),
					'violationId' => $violation,
					'selector'    => $selector,
					'op'          => 'setFrameTitle',
					'payload'     => array(
						'src'   => $src,
						'title' => $title,
						'nth'   => $this->nth_of_type_from_selector( $selector ),
					),
					'status'      => 'pending',
					'appliedAt'   => current_time( 'mysql' ),
					'sourceHash'  => md5( $src . '|title|' . $title ),
				),
			),
			'status' => 'ok',
		);
	}

	/**
	 * page-has-heading-one / landmark-one-main / region.
	 *
	 * @return array{ops:array,status:string,reason?:string}
	 */
	private function normalize_page_heading_or_main( $orig, $fixed, $selector, $violation ) {
		$ops = array();

		$h1_html = '';
		if ( preg_match( '/<h1\b[^>]*>.*?<\/h1>/is', $fixed, $hm ) ) {
			$h1_html = $hm[0];
		}

		if ( $h1_html !== '' && $violation === 'page-has-heading-one' ) {
			$ops[] = array(
				'id'          => wp_generate_uuid4(),
				'violationId' => $violation,
				'selector'    => $selector,
				'op'          => 'ensurePageH1',
				'payload'     => array( 'html' => $h1_html ),
				'status'      => 'pending',
				'appliedAt'   => current_time( 'mysql' ),
				'sourceHash'  => md5( 'h1|' . $h1_html ),
			);
		} elseif ( $violation === 'page-has-heading-one' ) {
			return array(
				'ops'    => array(),
				'status' => 'noop',
				'reason' => 'No-op: fixedHtml has no <h1> to apply',
			);
		}

		// landmark-one-main / region: only ensure target if the landmark tag itself has an id.
		// \bid= matches data-elementor-id and would treat 1289 as an HTML id.
		$fixed_open = $this->root_opening_tag( $fixed );
		$target_id  = '';
		if ( strtolower( $this->read_html_attr( $fixed_open, 'role' ) ) === 'main' ) {
			$target_id = $this->read_html_attr( $fixed_open, 'id' );
		}

		if ( $target_id === '' ) {
			$role_op = $this->main_role_without_id_op( $orig, $fixed, $selector, $violation );
			if ( $role_op !== null ) {
				$ops[] = $role_op;
			}
			if ( empty( $ops ) ) {
				return array(
					'ops'    => array(),
					'status' => 'noop',
					'reason' => 'No-op: fixedHtml has no main landmark id to apply',
				);
			}
			return array( 'ops' => $ops, 'status' => 'ok' );
		}

		$ops[] = array(
			'id'          => wp_generate_uuid4(),
			'violationId' => $violation,
			'selector'    => $selector,
			'op'          => 'ensureSkipTarget',
			'payload'     => array(
				'target_id' => $target_id,
				'role_main' => true,
			),
			'status'      => 'pending',
			'appliedAt'   => current_time( 'mysql' ),
			'sourceHash'  => md5( 'main|' . $target_id ),
		);

		return array( 'ops' => $ops, 'status' => 'ok' );
	}

	/**
	 * landmark-one-main when SP adds role="main" on an Elementor wrapper that has
	 * class elementor-{postId} and no HTML id (selector div#1289 does not match id="1289").
	 *
	 * @return array<string,mixed>|null
	 */
	private function main_role_without_id_op( $orig, $fixed, $selector, $violation ) {
		if ( $violation !== 'landmark-one-main' ) {
			return null;
		}
		$fixed_open = $this->root_opening_tag( $fixed );
		$orig_open  = $this->root_opening_tag( $orig );
		$role       = strtolower( $this->read_html_attr( $fixed_open, 'role' ) );
		$orig_role  = strtolower( $this->read_html_attr( $orig_open, 'role' ) );
		if ( $role !== 'main' || $orig_role === 'main' ) {
			return null;
		}
		$class = $this->read_html_attr( $orig_open !== '' ? $orig_open : $fixed_open, 'class' );
		if ( ! preg_match( '/\b(elementor-\d+)\b/', $class, $cm ) ) {
			return null;
		}
		$tag = $this->extract_tag( $orig !== '' ? $orig : $fixed, 'div' );
		return array(
			'id'          => wp_generate_uuid4(),
			'violationId' => $violation,
			'selector'    => $selector,
			'op'          => 'setAttrInParent',
			'payload'     => array(
				'tag'             => $tag,
				'attr'            => 'role',
				'value'           => 'main',
				'parent_hint'     => '',
				'class_hint'      => $cm[1],
				'nested_selector' => '',
			),
			'status'      => 'pending',
			'appliedAt'   => current_time( 'mysql' ),
			'sourceHash'  => md5( 'main-role|' . $cm[1] ),
		);
	}

	/**
	 * list: convert wrapper <div> children inside <ul>/<ol> into <li>.
	 *
	 * @return array{ops:array,status:string,reason?:string}
	 */
	private function normalize_list( $orig, $fixed, $selector, $violation ) {
		if ( $fixed === '' || $fixed === $orig ) {
			return array(
				'ops'    => array(),
				'status' => 'noop',
				'reason' => 'No-op: fixedHtml has no list markup change to apply',
			);
		}
		return $this->outer_html_op( $orig, $fixed, $selector, $violation );
	}

	/**
	 * listitem: apply SP fixedHtml only.
	 *
	 * @return array{ops:array,status:string,reason?:string}
	 */
	private function normalize_listitem( $orig, $fixed, $selector, $violation ) {
		if ( $fixed === '' || $fixed === $orig ) {
			return array(
				'ops'    => array(),
				'status' => 'noop',
				'reason' => 'No-op: fixedHtml has no listitem markup change to apply',
			);
		}
		return $this->outer_html_op( $orig, $fixed, $selector, $violation );
	}

	/**
	 * definition-list: apply SP fixedHtml only.
	 *
	 * @return array{ops:array,status:string,reason?:string}
	 */
	private function normalize_definition_list( $orig, $fixed, $selector, $violation ) {
		if ( $fixed === '' || $fixed === $orig ) {
			return array(
				'ops'    => array(),
				'status' => 'noop',
				'reason' => 'No-op: fixedHtml has no definition-list markup change to apply',
			);
		}
		return $this->outer_html_op( $orig, $fixed, $selector, $violation );
	}

	/**
	 * text-spacing: patch existing CSS rules (remove !important). Never inject competing overrides.
	 *
	 * @param array $fix
	 * @return array{ops:array,status:string,reason?:string}
	 */
	private function normalize_text_spacing( $orig, $fixed, $selector, $violation, array $fix = array() ) {
		$selector_hint = $selector;
		if ( isset( $fix['selector'] ) && is_string( $fix['selector'] ) && $fix['selector'] !== '' ) {
			$selector_hint = $fix['selector'];
		}
		$ts_selector = TextSpacingFix::extract_selector( $fix, $selector_hint );
		if ( $ts_selector !== '' && preg_match( '/^[.#]/', $ts_selector ) ) {
			$updates = TextSpacingFix::parse_updates( $fix, $orig, $fixed );
			$ops     = array(
				array(
					'id'          => wp_generate_uuid4(),
					'violationId' => $violation,
					'selector'    => $ts_selector,
					'op'          => 'patchTextSpacingCss',
					'payload'     => array(
						'selector' => $ts_selector,
						'updates'  => $updates,
					),
					'status'      => 'pending',
					'appliedAt'   => current_time( 'mysql' ),
					'sourceHash'  => md5( 'text-spacing-patch|' . $ts_selector . '|' . json_encode( $updates ) ),
				),
			);
			$inline_style = $this->updates_to_style_string( $updates );
			if ( $inline_style !== '' ) {
				$ops[] = array(
					'id'          => wp_generate_uuid4(),
					'violationId' => $violation,
					'selector'    => $ts_selector,
					'op'          => 'setInlineStyleBySelector',
					'payload'     => array(
						'selector' => $ts_selector,
						'style'    => $inline_style,
					),
					'status'      => 'pending',
					'appliedAt'   => current_time( 'mysql' ),
					'sourceHash'  => md5( 'text-spacing-inline|' . $ts_selector . '|' . $inline_style ),
				);
			}
			return array(
				'ops'    => $ops,
				'status' => 'ok',
			);
		}

		if ( $fixed !== '' && $fixed !== $orig && preg_match( '/^<\w/i', ltrim( $fixed ) ) ) {
			return $this->outer_html_op( $orig, $fixed, $selector, $violation );
		}

		return array(
			'ops'    => array(),
			'status' => 'noop',
			'reason' => 'No-op: no CSS selector or element fix for text-spacing',
		);
	}

	/**
	 * target-size: css-append via fix.css, or fixedHtml inline min sizes (never invent).
	 *
	 * @param array $fix
	 * @return array{ops:array,status:string,reason?:string}
	 */
	private function normalize_target_size( $orig, $fixed, $selector, $violation, array $fix = array() ) {
		$css_append = $this->normalize_css_append_from_fix( $fix, $violation, 'target-size-css|' );
		if ( $css_append !== null ) {
			return $css_append;
		}
		if ( $fixed === '' || $fixed === $orig ) {
			return array(
				'ops'    => array(),
				'status' => 'noop',
				'reason' => 'No-op: fixedHtml has no target-size change to apply',
			);
		}
		return $this->outer_html_op( $orig, $fixed, $selector, $violation );
	}

	/**
	 * required-field-indicator: apply SP fixedHtml only.
	 *
	 * @return array{ops:array,status:string,reason?:string}
	 */
	private function normalize_required_field( $orig, $fixed, $selector, $violation ) {
		if ( $fixed === '' || $fixed === $orig ) {
			return array(
				'ops'    => array(),
				'status' => 'noop',
				'reason' => 'No-op: fixedHtml has no required-field change to apply',
			);
		}
		return $this->outer_html_op( $orig, $fixed, $selector, $violation );
	}

	/**
	 * button-type: apply SP fixedHtml only.
	 *
	 * @return array{ops:array,status:string,reason?:string}
	 */
	private function normalize_button_type( $orig, $fixed, $selector, $violation ) {
		if ( $fixed === '' || $fixed === $orig ) {
			return array(
				'ops'    => array(),
				'status' => 'noop',
				'reason' => 'No-op: fixedHtml has no button-type change to apply',
			);
		}
		return $this->outer_html_op( $orig, $fixed, $selector, $violation );
	}

	/**
	 * button-name / aria-valid-attr-value (non-Fluent): apply SP fixedHtml only.
	 *
	 * @return array{ops:array,status:string,reason?:string}
	 */
	private function normalize_button_or_aria( $orig, $fixed, $selector, $violation ) {
		if ( $fixed === '' || $fixed === $orig ) {
			return array(
				'ops'    => array(),
				'status' => 'noop',
				'reason' => 'No-op: originalHtml and fixedHtml are identical; no change to apply',
			);
		}

		$removed = $this->diff_removed_attrs( $orig, $fixed, $selector, $violation );
		if ( ! empty( $removed ) && strlen( $fixed ) < strlen( $orig ) + 20 ) {
			$outer = $this->outer_html_op( $orig, $fixed, $selector, $violation );
			return array(
				'ops'    => array_merge( $removed, $outer['ops'] ),
				'status' => 'ok',
			);
		}

		return $this->outer_html_op( $orig, $fixed, $selector, $violation );
	}

	/**
	 * Attrs present on orig but missing on fixed → removeAttr ops.
	 *
	 * @return array
	 */
	private function diff_removed_attrs( $orig, $fixed, $selector, $violation ) {
		if ( $orig === '' || $fixed === '' || $orig === $fixed ) {
			return array();
		}
		if ( ! preg_match( '/^<\s*([a-z][a-z0-9]*)\b([^>]*)>/is', ltrim( $orig ), $om ) ) {
			return array();
		}
		if ( ! preg_match( '/^<\s*[a-z][a-z0-9]*\b([^>]*)>/is', ltrim( $fixed ), $fm ) ) {
			return array();
		}
		$orig_attrs  = $this->parse_attrs( $om[2] );
		$fixed_attrs = $this->parse_attrs( $fm[1] );
		$ops         = array();
		$parent      = $this->extract_parent_hint( $selector );
		$text        = $this->inner_text( $orig );
		$href        = $this->extract_attr( $orig, 'href' );
		foreach ( $orig_attrs as $name => $val ) {
			if ( in_array( $name, array( 'id', 'class', 'href', 'src', 'type', 'name' ), true ) ) {
				continue;
			}
			if ( ! array_key_exists( $name, $fixed_attrs ) ) {
				$payload = array(
					'tag'         => strtolower( $om[1] ),
					'attr'        => $name,
					'parent_hint' => $parent,
					'match_text'  => $text,
					'match_id'    => isset( $orig_attrs['id'] ) ? $orig_attrs['id'] : '',
					'nth'         => $this->nth_of_type_from_selector( $selector ),
				);
				if ( $href !== '' ) {
					$payload['match_href'] = $href;
				}
				$ops[] = array(
					'id'          => wp_generate_uuid4(),
					'violationId' => $violation,
					'selector'    => $selector,
					'op'          => 'removeAttr',
					'payload'     => $payload,
					'status'      => 'pending',
					'appliedAt'   => current_time( 'mysql' ),
					'sourceHash'  => md5( $selector . '|rm|' . $name . '|' . $href ),
				);
			}
		}
		return $ops;
	}

	/**
	 * @param string $html
	 * @param string $attr
	 * @return string
	 */
	private function extract_attr( $html, $attr ) {
		if ( preg_match( '/\b' . preg_quote( $attr, '/' ) . '=["\']([^"\']*)["\']/i', (string) $html, $m ) ) {
			return html_entity_decode( $m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		return '';
	}

	/**
	 * Parse :nth-of-type(N) or :nth-child(N) from the last selector segment.
	 *
	 * @param string $selector
	 * @return int 1-based or 0
	 */
	private function nth_of_type_from_selector( $selector ) {
		$parts = preg_split( '/\s*[>+~\s]\s*/', (string) $selector );
		$last  = is_array( $parts ) ? trim( (string) end( $parts ) ) : '';
		if ( $last !== '' && preg_match( '/:nth-(?:of-type|child)\((\d+)\)/i', $last, $m ) ) {
			return (int) $m[1];
		}
		return 0;
	}

	/**
	 * @param string $nested_selector
	 * @param string $orig_html
	 * @return string
	 */
	private function contrast_css_selector( $nested_selector, $orig_html ) {
		$hay = (string) $nested_selector . ' ' . (string) $orig_html;

		// Prefer the LAST Elementor widget id in the path (not the parent section).
		$widget = '';
		if ( preg_match_all( '/\.elementor-element-([a-z0-9]+)/i', (string) $nested_selector, $all ) ) {
			$widget = (string) end( $all[1] );
		}
		if ( $widget === '' && preg_match( '/\bclass=["\'][^"\']*\belementor-element-([a-z0-9]+)\b/i', (string) $orig_html, $wm ) ) {
			$widget = $wm[1];
		}
		if ( $widget !== '' ) {
			if ( preg_match( '/elementor-button-text/i', $hay ) ) {
				return '.elementor-element-' . $widget . ' .elementor-button-text';
			}
			if ( preg_match( '/elementor-button\b/i', (string) $orig_html ) ) {
				return '.elementor-element-' . $widget . ' .elementor-button, .elementor-element-' . $widget . ' .elementor-button-text';
			}
			if ( preg_match( '/^<\s*([a-z][a-z0-9]*)/i', ltrim( (string) $orig_html ), $tm ) ) {
				return '.elementor-element-' . $widget . ' ' . strtolower( $tm[1] );
			}
		}

		if ( preg_match( '/wp-block-cover/i', $hay ) ) {
			if ( preg_match( '/<h1\b/i', $orig_html ) ) {
				return '.wp-block-cover h1.wp-block-heading, .wp-block-cover h1';
			}
			if ( preg_match( '/<p\b/i', $orig_html ) ) {
				return '.wp-block-cover p.has-text-align-center, .wp-block-cover p';
			}
			if ( preg_match( '/wp-block-button__link|<a\b/i', $orig_html ) ) {
				return '.wp-block-cover a.wp-block-button__link';
			}
		}
		if ( preg_match( '/^<\s*([a-z][a-z0-9]*)/i', ltrim( $orig_html ), $tm ) ) {
			$tag = strtolower( $tm[1] );
			$cls = $this->prefer_class( $orig_html );
			if ( $cls !== '' ) {
				return $tag . '.' . $cls;
			}
			return $tag;
		}
		return '';
	}

	/**
	 * @param string $selector
	 * @return string
	 */
	private function extract_parent_hint( $selector ) {
		$selector = (string) $selector;
		if ( preg_match( '/elementor-repeater-item-([a-z0-9]+)/i', $selector, $m ) ) {
			return 'elementor-repeater-item-' . $m[1];
		}
		if ( preg_match( '/elementor-social-icon-([a-z0-9-]+)/i', $selector, $m ) ) {
			return 'elementor-social-icon-' . $m[1];
		}
		// Last Elementor widget in the path (unique per button/widget).
		if ( preg_match_all( '/\.elementor-element-([a-z0-9]+)/i', $selector, $all ) ) {
			return 'elementor-element-' . end( $all[1] );
		}
		if ( preg_match( '/#site-header|header#site-header|\.site-header\b/i', $selector ) ) {
			return 'site-header';
		}
		if ( preg_match( '/#site-footer|footer#site-footer|\.site-footer\b|footer-inner/i', $selector ) ) {
			return 'site-footer';
		}
		if ( preg_match( '/#primary-menu\b/i', $selector ) ) {
			return 'primary-menu';
		}
		if ( preg_match( '/#footer-nav-menu\b/i', $selector ) ) {
			return 'footer-nav-menu';
		}
		// Axe-style #widgetId path (Elementor often exposes the same token as id or data-id).
		if ( preg_match_all( '/#([a-zA-Z0-9_-]{6,})/', $selector, $ids ) ) {
			$skip = array( 'content', 'main', 'primary', 'page', 'wrapper', 'masthead', 'colophon' );
			for ( $i = count( $ids[1] ) - 1; $i >= 0; $i-- ) {
				$cand = $ids[1][ $i ];
				if ( in_array( strtolower( $cand ), $skip, true ) ) {
					continue;
				}
				if ( preg_match( '/^\d+$/', $cand ) ) {
					continue; // bare page ids like #1073
				}
				return $cand;
			}
		}
		return '';
	}

	/**
	 * FluentForm submit button text / aria-label.
	 *
	 * @return array{ops:array,status:string,reason?:string}
	 */
	private function normalize_fluent_button( $orig, $fixed, $selector, $violation ) {
		if ( ! preg_match( '/ff-btn-submit|fluentform_/i', $orig . $fixed . $selector ) ) {
			return array( 'ops' => array(), 'status' => 'noop', 'reason' => 'Not a FluentForm button' );
		}
		$form_id = 0;
		if ( preg_match( '/form#fluentform_(\d+)/i', $selector, $fm ) ) {
			$form_id = (int) $fm[1];
		}
		$text = '';
		if ( preg_match( '/\baria-label=["\']([^"\']*)["\']/i', $fixed, $m ) ) {
			$text = $m[1];
		} else {
			$text = $this->inner_text( $fixed );
		}
		if ( $form_id <= 0 || $text === '' ) {
			return array( 'ops' => array(), 'status' => 'noop', 'reason' => 'Missing FluentForm id or button text' );
		}
		$ops = array(
			array(
				'id'          => wp_generate_uuid4(),
				'violationId' => $violation,
				'selector'    => $selector,
				'op'          => 'setFluentSubmitText',
				'payload'     => array(
					'form_id' => $form_id,
					'text'    => $text,
				),
				'status'      => 'pending',
				'appliedAt'   => current_time( 'mysql' ),
				'sourceHash'  => md5( $form_id . '|' . $text ),
			),
			array(
				'id'          => wp_generate_uuid4(),
				'violationId' => $violation,
				'selector'    => $selector,
				'op'          => 'setOuterHtml',
				'payload'     => array(
					'originalHtml' => $orig,
					'fixedHtml'    => $fixed,
					'text'         => $text,
				),
				'status'      => 'pending',
				'appliedAt'   => current_time( 'mysql' ),
				'sourceHash'  => md5( $orig . '|' . $fixed ),
			),
		);
		return array( 'ops' => $ops, 'status' => 'ok' );
	}

	/**
	 * @param string $html
	 * @return array<string,string>
	 */
	private function extract_inline_styles( $html ) {
		$styles = array();
		// Match the attribute's own quotes so font-family:'Poppins' does not end the value early.
		if ( ! preg_match( '/(?<![\w-])style\s*=\s*(["\'])(.*?)\1/is', (string) $html, $m ) ) {
			return $styles;
		}
		foreach ( array_filter( array_map( 'trim', explode( ';', $m[2] ) ) ) as $part ) {
			if ( strpos( $part, ':' ) === false ) {
				continue;
			}
			list( $n, $v ) = array_map( 'trim', explode( ':', $part, 2 ) );
			$n = strtolower( $n );
			$v = preg_replace( '/\s*!important\s*$/i', '', $v );
			if ( $n !== '' && $v !== '' ) {
				$styles[ $n ] = $v;
			}
		}
		return $styles;
	}

	/**
	 * @param array<string,string> $styles
	 * @return string
	 */
	private function styles_to_string( array $styles ) {
		$parts = array();
		foreach ( $styles as $name => $val ) {
			$parts[] = $name . ':' . $val;
		}
		return implode( ';', $parts );
	}

	/**
	 * Read one HTML attribute. Does not match data-id when the name is id.
	 *
	 * @param string $html
	 * @param string $name
	 * @return string
	 */
	private function read_html_attr( $html, $name ) {
		$name = preg_quote( (string) $name, '/' );
		if ( preg_match( '/(?<![\w-])' . $name . '\s*=\s*["\']([^"\']*)["\']/i', (string) $html, $m ) ) {
			return $m[1];
		}
		return '';
	}

	/**
	 * Opening tag of the root element. Inner attributes must not be treated as the landmark's.
	 *
	 * @param string $html
	 * @return string
	 */
	private function root_opening_tag( $html ) {
		$html = ltrim( (string) $html );
		if ( preg_match( '/^<[a-z][a-z0-9]*\b[^>]*>/i', $html, $m ) ) {
			return $m[0];
		}
		return '';
	}

	/**
	 * @param string $html
	 * @return string
	 */
	private function prefer_class( $html ) {
		if ( ! preg_match( '/\bclass=["\']([^"\']*)["\']/i', (string) $html, $m ) ) {
			return '';
		}
		$parts = preg_split( '/\s+/', trim( $m[1] ) );
		foreach ( array( 'wp-block-heading', 'wp-block-button__link', 'has-text-align-center', 'elementor-screen-only' ) as $prefer ) {
			if ( in_array( $prefer, $parts, true ) ) {
				return $prefer;
			}
		}
		foreach ( $parts as $p ) {
			if ( $p !== '' && ! preg_match( '/^has-.+-color$/i', $p ) ) {
				return $p;
			}
		}
		return '';
	}

	/**
	 * @return array
	 */
	private function diff_opening_attrs( $orig, $fixed, $selector, $violation ) {
		if ( $orig === '' || $fixed === '' || $orig === $fixed ) {
			return array();
		}
		if ( ! preg_match( '/^<\s*([a-z][a-z0-9]*)\b([^>]*)>/is', ltrim( $fixed ), $fm ) ) {
			return array();
		}
		if ( ! preg_match( '/^<\s*[a-z][a-z0-9]*\b([^>]*)>/is', ltrim( $orig ), $om ) ) {
			$om = array( 1 => '' );
		}
		$fixed_attrs = $this->parse_attrs( $fm[2] );
		$orig_attrs  = $this->parse_attrs( $om[1] );
		$id          = isset( $fixed_attrs['id'] ) ? $fixed_attrs['id'] : $this->extract_id( $orig, $selector );
		if ( $id === '' ) {
			return array();
		}

		$ops = array();
		foreach ( $fixed_attrs as $name => $val ) {
			if ( $name === 'id' || $name === 'class' || strpos( $name, 'data-wp-' ) === 0 ) {
				continue;
			}
			if ( ! array_key_exists( $name, $orig_attrs ) || (string) $orig_attrs[ $name ] !== (string) $val ) {
				$ops[] = array(
					'id'          => wp_generate_uuid4(),
					'violationId' => $violation,
					'selector'    => '#' . $id,
					'op'          => 'setAttr',
					'payload'     => array(
						'tag'   => strtolower( $fm[1] ),
						'id'    => $id,
						'attr'  => $name,
						'value' => $val,
					),
					'status'      => 'pending',
					'appliedAt'   => current_time( 'mysql' ),
					'sourceHash'  => md5( $id . '|' . $name . '|' . $val ),
				);
			}
		}
		return $ops;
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
	 * Id of the violated element only — not ancestor ids from nestedSelector paths.
	 *
	 * @param string $orig
	 * @param string $fixed
	 * @param string $selector
	 * @return string
	 */
	private function extract_target_element_id( $orig, $fixed, $selector ) {
		$html = ltrim( (string) ( $orig !== '' ? $orig : $fixed ) );
		// Id on the ROOT opening tag of the snapshot HTML.
		if ( $html !== '' && preg_match( '/^<\s*[a-z][a-z0-9]*\b([^>]*)>/is', $html, $om ) ) {
			$id = $this->read_html_attr( $om[1], 'id' );
			if ( $id !== '' ) {
				return $id;
			}
		}

		$selector = trim( (string) $selector );
		if ( $selector === '' ) {
			return '';
		}

		// Bare "#modal-1" or "div#modal-1" (no descendant combinator) — safe.
		if ( preg_match( '/^([a-z][a-z0-9]*)?#([A-Za-z][\w-]*)$/i', $selector, $m ) ) {
			return $m[2];
		}

		// Long nestedSelector: only use id on the FINAL segment (the target), never ancestors.
		$parts = preg_split( '/\s*[>+~\s]\s*/', $selector );
		if ( ! is_array( $parts ) || empty( $parts ) ) {
			return '';
		}
		$last = trim( (string) end( $parts ) );
		if ( $last !== '' && preg_match( '/#([A-Za-z][\w-]*)/', $last, $m ) ) {
			return $m[1];
		}

		return '';
	}

	/**
	 * @param string $html
	 * @param string $selector
	 * @return string
	 */
	private function extract_id( $html, $selector ) {
		return $this->extract_target_element_id( $html, '', $selector );
	}

	/**
	 * @param string $html
	 * @param string $default
	 * @return string
	 */
	private function extract_tag( $html, $default = 'div' ) {
		if ( preg_match( '/^<\s*([a-z][a-z0-9]*)/i', ltrim( (string) $html ), $m ) ) {
			return strtolower( $m[1] );
		}
		return $default;
	}

	/**
	 * @param string $html
	 * @return string
	 */
	private function inner_text( $html ) {
		return trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $html ) ) );
	}
}
