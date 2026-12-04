<?php

namespace SentryPrime\Fixes\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Structured per-API-request audit: payload + per-fix results, for admin UI.
 */
class RequestAudit {

	const OPTION_KEY = 'sentryprime_request_audits';
	const LEGACY_OPTION_KEY = 'afe_request_audits';
	const MAX_ENTRIES = 150;
	const MAX_HTML_CHARS = 4000;

	/**
	 * @return string Absolute path to requests log dir (trailing slash).
	 */
	public static function dir() {
		return Logger::requests_dir();
	}

	/**
	 * Start a request audit entry.
	 *
	 * @param string $endpoint Route path e.g. apply-fixes
	 * @param array  $payload  Raw inbound params (will be size-capped for HTML fields)
	 * @return string request_id
	 */
	public static function start( $endpoint, array $payload = array() ) {
		if ( ! Logger::enabled() ) {
			return '';
		}
		$request_id = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : uniqid( 'sentryprime_', true );
		$entry      = array(
			'request_id' => $request_id,
			'timestamp'  => current_time( 'mysql' ),
			'endpoint'   => (string) $endpoint,
			'method'     => isset( $_SERVER['REQUEST_METHOD'] )
				? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) )
				: '',
			'payload'    => self::cap_payload( $payload ),
			'page_url'   => isset( $payload['page_url'] ) ? (string) $payload['page_url'] : '',
			'page_id'    => 0,
			'success'    => null,
			'error'      => '',
			'summary'    => array(
				'total'   => 0,
				'applied' => 0,
				'partial' => 0,
				'failed'  => 0,
				'noop'    => 0,
			),
			'fixes'      => array(),
			'response'   => array(),
		);
		self::write_pending( $entry );
		Logger::info( 'audit', 'start', array(
			'request_id' => $request_id,
			'endpoint'   => $endpoint,
			'page_url'   => $entry['page_url'],
		) );
		return $request_id;
	}

	/**
	 * Finalize audit with engine response or error.
	 *
	 * @param string          $request_id
	 * @param array|\WP_Error $result
	 */
	public static function finish( $request_id, $result ) {
		if ( ! Logger::enabled() || ! is_string( $request_id ) || $request_id === '' ) {
			return;
		}
		$entry = self::read_pending( $request_id );
		if ( ! is_array( $entry ) ) {
			$entry = array(
				'request_id' => $request_id,
				'timestamp'  => current_time( 'mysql' ),
				'endpoint'   => '',
				'payload'    => array(),
				'fixes'      => array(),
				'summary'    => array(
					'total'   => 0,
					'applied' => 0,
					'partial' => 0,
					'failed'  => 0,
					'noop'    => 0,
				),
			);
		}

		if ( is_wp_error( $result ) ) {
			$entry['success'] = false;
			$entry['error']   = $result->get_error_message();
			$entry['response'] = array(
				'code'    => $result->get_error_code(),
				'message' => $result->get_error_message(),
				'data'    => $result->get_error_data(),
			);
		} else {
			$entry['success']  = ! empty( $result['success'] );
			$entry['page_id']  = isset( $result['page_id'] ) ? (int) $result['page_id'] : 0;
			$entry['page_url'] = isset( $result['page_url'] ) ? (string) $result['page_url'] : $entry['page_url'];
			$fixes             = isset( $result['fixes'] ) && is_array( $result['fixes'] ) ? $result['fixes'] : array();
			$entry['fixes']    = $fixes;
			$entry['summary']  = self::summarize( $fixes );
			$entry['response'] = array(
				'message'       => isset( $result['message'] ) ? $result['message'] : '',
				'ops_count'     => isset( $result['ops_count'] ) ? $result['ops_count'] : 0,
				'store_version' => isset( $result['store_version'] ) ? $result['store_version'] : 0,
				'page_builder'  => isset( $result['page_builder'] ) ? $result['page_builder'] : '',
			);
		}

		self::persist( $entry );
		self::clear_pending( $request_id );

		Logger::info( 'audit', 'finish', array(
			'request_id' => $request_id,
			'success'    => $entry['success'],
			'summary'    => $entry['summary'],
			'error'      => isset( $entry['error'] ) ? $entry['error'] : '',
		) );
	}

	/**
	 * Log a simple GET endpoint hit (no fixes).
	 *
	 * @param string $endpoint
	 * @param array  $payload
	 * @param array  $response_summary
	 * @param bool   $success
	 * @param string $error
	 */
	public static function log_simple( $endpoint, array $payload, array $response_summary, $success = true, $error = '' ) {
		if ( ! Logger::enabled() ) {
			return;
		}
		$request_id = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : uniqid( 'sentryprime_', true );
		$entry      = array(
			'request_id' => $request_id,
			'timestamp'  => current_time( 'mysql' ),
			'endpoint'   => (string) $endpoint,
			'method'     => isset( $_SERVER['REQUEST_METHOD'] )
				? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) )
				: 'GET',
			'payload'    => self::cap_payload( $payload ),
			'page_url'   => isset( $payload['page_url'] ) ? (string) $payload['page_url'] : '',
			'page_id'    => isset( $response_summary['page_id'] ) ? (int) $response_summary['page_id'] : 0,
			'success'    => (bool) $success,
			'error'      => (string) $error,
			'summary'    => array(
				'total'   => 0,
				'applied' => 0,
				'partial' => 0,
				'failed'  => 0,
				'noop'    => 0,
			),
			'fixes'      => array(),
			'response'   => $response_summary,
		);
		self::persist( $entry );
		Logger::info( 'audit', 'simple', array(
			'request_id' => $request_id,
			'endpoint'   => $endpoint,
			'success'    => $success,
		) );
	}

	/**
	 * @return array<int,array>
	 */
	public static function list_entries( $limit = 50 ) {
		$all = self::entries();
		if ( ! is_array( $all ) ) {
			return array();
		}
		$all = array_values( $all );
		usort(
			$all,
			static function ( $a, $b ) {
				$ta = isset( $a['timestamp'] ) ? strtotime( $a['timestamp'] ) : 0;
				$tb = isset( $b['timestamp'] ) ? strtotime( $b['timestamp'] ) : 0;
				return $tb <=> $ta;
			}
		);
		return array_slice( $all, 0, max( 1, (int) $limit ) );
	}

	/**
	 * @param string $request_id
	 * @return array|null
	 */
	public static function get( $request_id ) {
		$request_id = (string) $request_id;
		$all        = self::entries();
		if ( ! is_array( $all ) ) {
			return null;
		}
		foreach ( $all as $entry ) {
			if ( is_array( $entry ) && isset( $entry['request_id'] ) && $entry['request_id'] === $request_id ) {
				return $entry;
			}
		}
		$dir = self::dir();
		if ( $dir === '' ) {
			return null;
		}
		$path = $dir . sanitize_file_name( $request_id ) . '.json';
		if ( is_readable( $path ) ) {
			$raw = file_get_contents( $path );
			$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
			return is_array( $data ) ? $data : null;
		}
		return null;
	}

	/**
	 * @param string $request_id
	 * @return bool
	 */
	public static function delete( $request_id ) {
		$request_id = (string) $request_id;
		$all        = self::entries();
		if ( ! is_array( $all ) ) {
			$all = array();
		}
		$kept = array();
		foreach ( $all as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['request_id'] ) || $entry['request_id'] !== $request_id ) {
				$kept[] = $entry;
			}
		}
		Options::update( self::OPTION_KEY, $kept );
		$dir = self::dir();
		if ( $dir === '' ) {
			return true;
		}
		$path = $dir . sanitize_file_name( $request_id ) . '.json';
		if ( file_exists( $path ) ) {
			wp_delete_file( $path );
		}
		return true;
	}

	/**
	 * @return bool
	 */
	public static function clear_all() {
		Options::update( self::OPTION_KEY, array() );
		$dir = self::dir();
		if ( is_dir( $dir ) ) {
			foreach ( glob( $dir . '*.json' ) as $path ) {
				if ( is_string( $path ) && file_exists( $path ) ) {
					wp_delete_file( $path );
				}
			}
		}
		return true;
	}

	/**
	 * @param array $fixes
	 * @return array{total:int,applied:int,partial:int,failed:int,noop:int}
	 */
	private static function summarize( array $fixes ) {
		$sum = array(
			'total'   => count( $fixes ),
			'applied' => 0,
			'partial' => 0,
			'failed'  => 0,
			'noop'    => 0,
		);
		foreach ( $fixes as $fix ) {
			$status = isset( $fix['status'] ) ? (string) $fix['status'] : '';
			if ( $status === 'applied' || $status === 'rollback_queued' ) {
				$sum['applied']++;
			} elseif ( $status === 'partial' ) {
				$sum['partial']++;
			} elseif ( $status === 'noop' || $status === 'skipped' ) {
				$sum['noop']++;
			} else {
				$sum['failed']++;
			}
		}
		return $sum;
	}

	/**
	 * Cap large HTML strings in payload for storage.
	 *
	 * @param array $payload
	 * @return array
	 */
	private static function cap_payload( array $payload ) {
		$out = array();
		foreach ( $payload as $key => $val ) {
			if ( $key === 'fixes' && is_array( $val ) ) {
				$out['fixes'] = array();
				foreach ( $val as $fix ) {
					if ( ! is_array( $fix ) ) {
						$out['fixes'][] = $fix;
						continue;
					}
					$row = $fix;
					foreach ( array( 'originalHtml', 'currentHtml', 'fixedHtml', 'css' ) as $html_key ) {
						if ( isset( $row[ $html_key ] ) && is_string( $row[ $html_key ] ) ) {
							$row[ $html_key ] = self::cap_string( $row[ $html_key ] );
						}
					}
					$out['fixes'][] = $row;
				}
				continue;
			}
			if ( is_string( $val ) && strlen( $val ) > self::MAX_HTML_CHARS ) {
				$out[ $key ] = self::cap_string( $val );
			} else {
				$out[ $key ] = $val;
			}
		}
		return $out;
	}

	/**
	 * @param string $s
	 * @return string
	 */
	private static function cap_string( $s ) {
		$s = (string) $s;
		if ( strlen( $s ) <= self::MAX_HTML_CHARS ) {
			return $s;
		}
		return substr( $s, 0, self::MAX_HTML_CHARS ) . '… [truncated, hash=' . md5( $s ) . ', len=' . strlen( $s ) . ']';
	}

	/**
	 * @param array $entry
	 */
	private static function entries() {
		$all = Options::get( self::OPTION_KEY, self::LEGACY_OPTION_KEY, array() );
		return is_array( $all ) ? $all : array();
	}

	/**
	 * @param array $entry
	 */
	private static function persist( array $entry ) {
		$dir = self::dir();
		if ( $dir !== '' ) {
			if ( ! is_dir( $dir ) ) {
				wp_mkdir_p( $dir );
			}
			$id   = isset( $entry['request_id'] ) ? sanitize_file_name( $entry['request_id'] ) : uniqid( 'sentryprime_', true );
			$path = $dir . $id . '.json';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $path, wp_json_encode( $entry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
		}

		$all = self::entries();
		$all[] = $entry;
		if ( count( $all ) > self::MAX_ENTRIES ) {
			$all = array_slice( $all, -self::MAX_ENTRIES );
		}
		Options::update( self::OPTION_KEY, $all );
	}

	/**
	 * @param array $entry
	 */
	private static function write_pending( array $entry ) {
		$id = isset( $entry['request_id'] ) ? $entry['request_id'] : '';
		if ( $id === '' ) {
			return;
		}
		set_transient( 'sentryprime_audit_pending_' . $id, $entry, 10 * MINUTE_IN_SECONDS );
	}

	/**
	 * @param string $request_id
	 * @return array|null
	 */
	private static function read_pending( $request_id ) {
		$data = get_transient( 'sentryprime_audit_pending_' . $request_id );
		if ( ! is_array( $data ) ) {
			$data = get_transient( 'spafd_audit_pending_' . $request_id );
		}
		if ( ! is_array( $data ) ) {
			$data = get_transient( 'afe_audit_pending_' . $request_id );
		}
		return is_array( $data ) ? $data : null;
	}

	/**
	 * @param string $request_id
	 */
	private static function clear_pending( $request_id ) {
		delete_transient( 'sentryprime_audit_pending_' . $request_id );
		delete_transient( 'spafd_audit_pending_' . $request_id );
		delete_transient( 'afe_audit_pending_' . $request_id );
	}
}
