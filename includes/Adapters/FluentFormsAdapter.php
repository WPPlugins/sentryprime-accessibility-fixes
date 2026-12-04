<?php

namespace SentryPrime\Fixes\Adapters;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Durable FluentForms field attrs + submit button text.
 */
class FluentFormsAdapter {

	/**
	 * @param int   $page_id
	 * @param array $op
	 * @param bool  $is_rollback
	 * @return array{hit:bool,detail:string}
	 */
	public function apply( $page_id, array $op, $is_rollback = false ) {
		$type    = isset( $op['op'] ) ? $op['op'] : '';
		$payload = isset( $op['payload'] ) && is_array( $op['payload'] ) ? $op['payload'] : array();

		if ( $type === 'setFluentSubmitText' ) {
			return $this->set_submit_text( $payload, $is_rollback );
		}
		if ( $type === 'setFormFieldAttr' ) {
			return $this->set_field_attr( $payload, $is_rollback );
		}

		return array(
			'hit'    => false,
			'detail' => 'Unknown FluentForms op: ' . $type,
		);
	}

	/**
	 * @param array $payload
	 * @param bool  $is_rollback
	 * @return array{hit:bool,detail:string}
	 */
	private function set_field_attr( array $payload, $is_rollback ) {
		global $wpdb;
		$form_id    = isset( $payload['form_id'] ) ? (int) $payload['form_id'] : 0;
		$field_name = isset( $payload['field_name'] ) ? (string) $payload['field_name'] : '';
		$attr_key   = isset( $payload['attr'] ) ? (string) $payload['attr'] : 'aria-label';
		$attr_value = isset( $payload['value'] ) ? (string) $payload['value'] : '';

		if ( $form_id <= 0 || $field_name === '' ) {
			return array( 'hit' => false, 'detail' => 'Missing form_id or field_name' );
		}
		if ( $is_rollback ) {
			// Best-effort: clear attr when value matches.
			$attr_value = '';
		}

		$table = $wpdb->prefix . 'fluentform_forms';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed Fluent Forms table suffix.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT form_fields FROM {$table} WHERE id = %d", $form_id ) );
		if ( ! $row || empty( $row->form_fields ) ) {
			return array( 'hit' => false, 'detail' => 'FluentForm ' . $form_id . ' not found' );
		}

		$data = json_decode( $row->form_fields, true );
		if ( ! is_array( $data ) ) {
			return array( 'hit' => false, 'detail' => 'Invalid form_fields JSON' );
		}

		$modified = false;
		if ( isset( $data['fields'] ) && is_array( $data['fields'] ) ) {
			$modified = $this->search_and_set_field( $data['fields'], $field_name, $attr_key, $attr_value );
		}
		if ( ! $modified ) {
			return array( 'hit' => false, 'detail' => 'Field "' . $field_name . '" not found in form ' . $form_id );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$table,
			array( 'form_fields' => wp_json_encode( $data ) ),
			array( 'id' => $form_id ),
			array( '%s' ),
			array( '%d' )
		);

		return array(
			'hit'    => true,
			'detail' => 'FluentForm ' . $form_id . ' field ' . $field_name . ' ' . $attr_key,
		);
	}

	/**
	 * @param array  $fields
	 * @param string $field_name
	 * @param string $attr_key
	 * @param string $attr_value
	 * @return bool
	 */
	private function search_and_set_field( array &$fields, $field_name, $attr_key, $attr_value ) {
		foreach ( $fields as &$field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$name = '';
			if ( isset( $field['attributes']['name'] ) ) {
				$name = (string) $field['attributes']['name'];
			} elseif ( isset( $field['name'] ) ) {
				$name = (string) $field['name'];
			}
			if ( $name === $field_name ) {
				if ( ! isset( $field['attributes'] ) || ! is_array( $field['attributes'] ) ) {
					$field['attributes'] = array();
				}
				if ( $attr_value === '' ) {
					unset( $field['attributes'][ $attr_key ] );
				} else {
					$field['attributes'][ $attr_key ] = $attr_value;
				}
				return true;
			}
			if ( ! empty( $field['columns'] ) && is_array( $field['columns'] ) ) {
				foreach ( $field['columns'] as &$col ) {
					if ( ! empty( $col['fields'] ) && is_array( $col['fields'] ) ) {
						if ( $this->search_and_set_field( $col['fields'], $field_name, $attr_key, $attr_value ) ) {
							return true;
						}
					}
				}
			}
			if ( ! empty( $field['fields'] ) && is_array( $field['fields'] ) ) {
				if ( $this->search_and_set_field( $field['fields'], $field_name, $attr_key, $attr_value ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * @param array $payload
	 * @param bool  $is_rollback
	 * @return array{hit:bool,detail:string}
	 */
	private function set_submit_text( array $payload, $is_rollback ) {
		global $wpdb;
		$form_id = isset( $payload['form_id'] ) ? (int) $payload['form_id'] : 0;
		$text    = isset( $payload['text'] ) ? (string) $payload['text'] : '';
		if ( $form_id <= 0 || ( $text === '' && ! $is_rollback ) ) {
			return array( 'hit' => false, 'detail' => 'Missing form_id or text' );
		}

		$table = $wpdb->prefix . 'fluentform_forms';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed Fluent Forms table suffix.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT form_fields FROM {$table} WHERE id = %d", $form_id ) );
		if ( ! $row || empty( $row->form_fields ) ) {
			return array( 'hit' => false, 'detail' => 'FluentForm ' . $form_id . ' not found' );
		}
		$data = json_decode( $row->form_fields, true );
		if ( ! is_array( $data ) ) {
			return array( 'hit' => false, 'detail' => 'Invalid form_fields JSON' );
		}

		$modified = false;
		if ( isset( $data['submitButton'] ) && is_array( $data['submitButton'] ) ) {
			if ( ! isset( $data['submitButton']['settings'] ) || ! is_array( $data['submitButton']['settings'] ) ) {
				$data['submitButton']['settings'] = array();
			}
			if ( ! isset( $data['submitButton']['settings']['button_ui'] ) || ! is_array( $data['submitButton']['settings']['button_ui'] ) ) {
				$data['submitButton']['settings']['button_ui'] = array();
			}
			if ( $is_rollback ) {
				// Cannot reliably restore prior text without snapshot — leave runtime OB to handle.
				return array( 'hit' => false, 'detail' => 'Submit text rollback via runtime only' );
			}
			$data['submitButton']['settings']['button_ui']['text'] = $text;
			$modified = true;
		}

		if ( ! $modified ) {
			return array( 'hit' => false, 'detail' => 'submitButton block missing in form ' . $form_id );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$table,
			array( 'form_fields' => wp_json_encode( $data ) ),
			array( 'id' => $form_id ),
			array( '%s' ),
			array( '%d' )
		);

		return array( 'hit' => true, 'detail' => 'FluentForm ' . $form_id . ' submit text' );
	}
}
