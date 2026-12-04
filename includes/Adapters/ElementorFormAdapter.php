<?php

namespace SentryPrime\Fixes\Adapters;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

	/**
	 * Durable Elementor writes: form custom_id + widget CSS ID (_element_id).
	 */
	class ElementorFormAdapter {

		/**
		 * @param int   $page_id
		 * @param array $op
		 * @param bool  $is_rollback
		 * @return array{hit:bool,detail:string}
		 */
		public function apply( $page_id, array $op, $is_rollback = false ) {
			$type    = isset( $op['op'] ) ? $op['op'] : '';
			$payload = isset( $op['payload'] ) && is_array( $op['payload'] ) ? $op['payload'] : array();

			if ( $type === 'setElementorCssId' ) {
				return $this->apply_css_id( $page_id, $payload, $is_rollback );
			}

			if ( $type !== 'setElementorFormCustomId' ) {
				return array( 'hit' => false, 'detail' => 'Unknown Elementor form op: ' . $type );
			}

			$widget_id   = isset( $payload['widget_id'] ) ? (string) $payload['widget_id'] : '';
			$placeholder = isset( $payload['placeholder'] ) ? (string) $payload['placeholder'] : '';
			$custom_id   = isset( $payload['custom_id'] ) ? (string) $payload['custom_id'] : '';

			if ( $widget_id === '' || $placeholder === '' || $custom_id === '' ) {
				return array( 'hit' => false, 'detail' => 'Missing widget_id, placeholder, or custom_id' );
			}

			$raw = get_post_meta( (int) $page_id, '_elementor_data', true );
			if ( ! is_string( $raw ) || $raw === '' ) {
				return array( 'hit' => false, 'detail' => 'No _elementor_data on page' );
			}

			$data = json_decode( $raw, true );
			if ( ! is_array( $data ) ) {
				return array( 'hit' => false, 'detail' => 'Invalid _elementor_data JSON' );
			}

			if ( $is_rollback ) {
				$hit = $this->set_custom_id( $data, $widget_id, $placeholder, '' );
			} else {
				$hit = $this->set_custom_id( $data, $widget_id, $placeholder, $custom_id );
			}

			if ( ! $hit ) {
				return array( 'hit' => false, 'detail' => 'Form field not found for widget ' . $widget_id );
			}

			$encoded = wp_json_encode( $data );
			if ( ! is_string( $encoded ) ) {
				return array( 'hit' => false, 'detail' => 'Failed to encode _elementor_data' );
			}
			update_post_meta( (int) $page_id, '_elementor_data', wp_slash( $encoded ) );

			return array(
				'hit'    => true,
				'detail' => 'Elementor form custom_id=' . $custom_id . ' widget=' . $widget_id,
			);
		}

		/**
		 * @param int   $page_id
		 * @param array $payload
		 * @param bool  $is_rollback
		 * @return array{hit:bool,detail:string}
		 */
		private function apply_css_id( $page_id, array $payload, $is_rollback ) {
			$widget_id = isset( $payload['widget_id'] ) ? (string) $payload['widget_id'] : '';
			$css_id    = isset( $payload['css_id'] ) ? (string) $payload['css_id'] : '';
			if ( $widget_id === '' ) {
				return array( 'hit' => false, 'detail' => 'Missing widget_id' );
			}
			if ( ! $is_rollback && $css_id === '' ) {
				return array( 'hit' => false, 'detail' => 'Missing css_id' );
			}

			$raw = get_post_meta( (int) $page_id, '_elementor_data', true );
			if ( ! is_string( $raw ) || $raw === '' ) {
				return array( 'hit' => false, 'detail' => 'No _elementor_data on page' );
			}
			$data = json_decode( $raw, true );
			if ( ! is_array( $data ) ) {
				return array( 'hit' => false, 'detail' => 'Invalid _elementor_data JSON' );
			}

			$value = $is_rollback ? '' : $css_id;
			$hit   = $this->set_element_css_id( $data, $widget_id, $value );
			if ( ! $hit ) {
				return array( 'hit' => false, 'detail' => 'Widget not found for CSS ID: ' . $widget_id );
			}

			$encoded = wp_json_encode( $data );
			if ( ! is_string( $encoded ) ) {
				return array( 'hit' => false, 'detail' => 'Failed to encode _elementor_data' );
			}
			update_post_meta( (int) $page_id, '_elementor_data', wp_slash( $encoded ) );

			return array(
				'hit'    => true,
				'detail' => 'Elementor _element_id=' . $value . ' widget=' . $widget_id,
			);
		}

		/**
		 * @param array  $elements
		 * @param string $widget_id
		 * @param string $css_id
		 * @return bool
		 */
		private function set_element_css_id( array &$elements, $widget_id, $css_id ) {
			foreach ( $elements as &$element ) {
				if ( isset( $element['id'] ) && (string) $element['id'] === $widget_id ) {
					if ( ! isset( $element['settings'] ) || ! is_array( $element['settings'] ) ) {
						$element['settings'] = array();
					}
					$element['settings']['_element_id'] = $css_id;
					return true;
				}
				if ( ! empty( $element['elements'] ) && is_array( $element['elements'] ) ) {
					if ( $this->set_element_css_id( $element['elements'], $widget_id, $css_id ) ) {
						return true;
					}
				}
			}
			return false;
		}

		/**
		 * @param array  $elements
		 * @param string $widget_id
		 * @param string $placeholder
		 * @param string $custom_id
		 * @return bool
		 */
		private function set_custom_id( array &$elements, $widget_id, $placeholder, $custom_id ) {
			$ph_norm = html_entity_decode( $placeholder, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			foreach ( $elements as &$element ) {
				if ( isset( $element['id'] ) && (string) $element['id'] === $widget_id ) {
					if ( empty( $element['settings']['form_fields'] ) || ! is_array( $element['settings']['form_fields'] ) ) {
						return false;
					}
					foreach ( $element['settings']['form_fields'] as &$field ) {
						if ( ! is_array( $field ) ) {
							continue;
						}
						$field_ph = isset( $field['placeholder'] ) ? (string) $field['placeholder'] : '';
						$field_ph = html_entity_decode( $field_ph, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
						if ( $field_ph === $ph_norm ) {
							$field['custom_id'] = $custom_id;
							return true;
						}
					}
					return false;
				}
				if ( ! empty( $element['elements'] ) && is_array( $element['elements'] ) ) {
					if ( $this->set_custom_id( $element['elements'], $widget_id, $placeholder, $custom_id ) ) {
						return true;
					}
				}
			}
			return false;
		}
	}
