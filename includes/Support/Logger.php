<?php

namespace SentryPrime\Fixes\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Logger {

	/**
	 * Uploads folder for this plugin. Empty when uploads are unavailable.
	 *
	 * @return string
	 */
	public static function root() {
		$uploads = wp_upload_dir( null, false );
		$basedir = isset( $uploads['basedir'] ) && is_string( $uploads['basedir'] ) ? $uploads['basedir'] : '';
		if ( $basedir === '' ) {
			return '';
		}
		return trailingslashit( $basedir ) . 'sentryprime-accessibility-fixes/';
	}

	/**
	 * @return string Absolute path to logs directory (trailing slash), or empty.
	 */
	public static function dir() {
		$root = self::root();
		if ( $root === '' ) {
			return '';
		}
		$dir = $root . 'logs/';
		self::ensure( $dir );
		self::migrate_files( SENTRYPRIME_PLUGIN_PATH . 'logs', $dir, '*.log' );
		$previous = self::previous_root();
		if ( $previous !== '' ) {
			self::migrate_files( $previous . 'logs', $dir, '*.log' );
		}
		return trailingslashit( $dir );
	}

	/**
	 * @return string
	 */
	public static function requests_dir() {
		$dir = self::dir();
		if ( $dir === '' ) {
			return '';
		}
		$requests = $dir . 'requests/';
		self::ensure( $requests );
		self::migrate_files( SENTRYPRIME_PLUGIN_PATH . 'logs/requests', $requests, '*.json' );
		$previous = self::previous_root();
		if ( $previous !== '' ) {
			self::migrate_files( $previous . 'logs/requests', $requests, '*.json' );
		}
		return trailingslashit( $requests );
	}

	/**
	 * @param string $dir
	 */
	private static function ensure( $dir ) {
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$dir = trailingslashit( $dir );
		$index = $dir . 'index.php';
		if ( ! is_file( $index ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $index, "<?php\n// Silence is golden.\n" );
		}
		$htaccess = $dir . '.htaccess';
		if ( ! is_file( $htaccess ) ) {
			$rules = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n";
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $htaccess, $rules );
		}
	}

	/**
	 * Copy older plugin-directory logs into uploads once.
	 *
	 * @param string $legacy_dir
	 * @param string $dest_dir
	 * @param string $pattern
	 */
	private static function migrate_files( $legacy_dir, $dest_dir, $pattern ) {
		if ( ! is_dir( $legacy_dir ) || ! is_dir( $dest_dir ) ) {
			return;
		}
		$files = glob( trailingslashit( $legacy_dir ) . $pattern );
		if ( ! is_array( $files ) ) {
			return;
		}
		foreach ( $files as $file ) {
			if ( ! is_file( $file ) ) {
				continue;
			}
			$target = trailingslashit( $dest_dir ) . basename( $file );
			if ( ! file_exists( $target ) ) {
				copy( $file, $target );
			}
		}
	}

	/**
	 * Logging stays off until an administrator enables it.
	 *
	 * @return bool
	 */
	public static function enabled() {
		$value = get_option( 'sentryprime_logging', '0' );
		return $value === '1' || $value === 1 || $value === true;
	}

	/**
	 * Uploads folder used by the previous directory submission.
	 *
	 * @return string
	 */
	private static function previous_root() {
		$uploads = wp_upload_dir( null, false );
		$basedir = isset( $uploads['basedir'] ) && is_string( $uploads['basedir'] ) ? $uploads['basedir'] : '';
		if ( $basedir === '' ) {
			return '';
		}
		return trailingslashit( $basedir ) . 'sentryprime-accessibility-fix-delivery/';
	}

	/**
	 * @param string $channel
	 * @param string $event
	 * @param array  $context
	 */
	public static function info( $channel, $event, array $context = array() ) {
		if ( ! self::enabled() ) {
			return;
		}
		$dir = self::dir();
		if ( $dir === '' ) {
			return;
		}
		$line = sprintf(
			"[%s] %s/%s %s\n",
			gmdate( 'c' ),
			$channel,
			$event,
			wp_json_encode( $context )
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $dir . 'sentryprime-' . gmdate( 'Y-m-d' ) . '.log', $line, FILE_APPEND );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- mirrors file log when WP debug logging is enabled.
		error_log( '[SentryPrime] ' . $channel . '/' . $event . ' ' . wp_json_encode( $context ) );
	}

	/**
	 * List log files, newest first.
	 *
	 * @return array<int,array{name:string,path:string,size:int,mtime:int}>
	 */
	public static function list_files() {
		$dir = self::dir();
		if ( $dir === '' || ! is_dir( $dir ) ) {
			return array();
		}
		$files = glob( $dir . '*.log' );
		if ( ! is_array( $files ) ) {
			return array();
		}
		$out = array();
		foreach ( $files as $path ) {
			$base = basename( $path );
			if ( ! preg_match( '/^(?:sentryprime|spafd|afe)-\d{4}-\d{2}-\d{2}\.log$/', $base ) ) {
				continue;
			}
			$out[] = array(
				'name'  => $base,
				'path'  => $path,
				'size'  => (int) filesize( $path ),
				'mtime' => (int) filemtime( $path ),
			);
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return $b['mtime'] <=> $a['mtime'];
			}
		);
		return $out;
	}

	/**
	 * Read a log file by basename only (path traversal safe).
	 *
	 * @param string $basename
	 * @param int    $max_bytes Cap read size from end of file.
	 * @return string|null
	 */
	public static function read_file( $basename, $max_bytes = 200000 ) {
		$basename = basename( (string) $basename );
		if ( ! preg_match( '/^(?:sentryprime|spafd|afe)-\d{4}-\d{2}-\d{2}\.log$/', $basename ) ) {
			return null;
		}
		$dir = self::dir();
		if ( $dir === '' ) {
			return null;
		}
		$path = $dir . $basename;
		if ( ! is_readable( $path ) ) {
			return null;
		}
		$size = (int) filesize( $path );
		if ( $size <= 0 ) {
			return '';
		}
		$max_bytes = max( 1000, (int) $max_bytes );
		if ( $size <= $max_bytes ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$contents = file_get_contents( $path );
			return is_string( $contents ) ? $contents : '';
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$fp = fopen( $path, 'rb' );
		if ( ! $fp ) {
			return null;
		}
		fseek( $fp, -$max_bytes, SEEK_END );
		$chunk = fread( $fp, $max_bytes );
		fclose( $fp );
		// phpcs:enable
		if ( ! is_string( $chunk ) ) {
			return '';
		}
		$nl = strpos( $chunk, "\n" );
		if ( false !== $nl && $nl < strlen( $chunk ) - 1 ) {
			$chunk = substr( $chunk, $nl + 1 );
		}
		return "… (showing last ~" . size_format( $max_bytes ) . " of " . size_format( $size ) . ")\n\n" . $chunk;
	}

	/**
	 * Delete a log file by basename.
	 *
	 * @param string $basename
	 * @return bool
	 */
	public static function delete_file( $basename ) {
		$basename = basename( (string) $basename );
		if ( ! preg_match( '/^(?:sentryprime|spafd|afe)-\d{4}-\d{2}-\d{2}\.log$/', $basename ) ) {
			return false;
		}
		$dir = self::dir();
		if ( $dir === '' ) {
			return false;
		}
		$path = $dir . $basename;
		if ( ! file_exists( $path ) ) {
			return false;
		}
		wp_delete_file( $path );
		return ! file_exists( $path );
	}
}
