<?php

namespace SentryPrime\Fixes\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Drop cached copies of a page after apply, then request the public URL once
 * so the next anonymous view is rebuilt with the output-buffer fixes in it.
 */
class CachePurger {

	/**
	 * @param int $page_id
	 */
	public function purge_page( $page_id ) {
		$page_id = (int) $page_id;
		if ( $page_id <= 0 ) {
			return;
		}

		$this->safely(
			static function () use ( $page_id ) {
				clean_post_cache( $page_id );
				wp_cache_delete( $page_id, 'posts' );
				wp_cache_delete( $page_id, 'post_meta' );
				delete_post_meta( $page_id, '_elementor_css' );
			}
		);

		$url = get_permalink( $page_id );
		$url = is_string( $url ) ? $url : '';

		$this->purge_elementor();
		$this->safely(
			function () use ( $page_id ) {
				$this->purge_divi( $page_id );
			}
		);
		$this->safely(
			function () use ( $page_id, $url ) {
				$this->purge_known_plugins( $page_id, $url );
			}
		);
		$this->safely(
			function () {
				$this->purge_cache_dirs();
			}
		);

		if ( $url !== '' ) {
			$this->safely(
				function () use ( $url ) {
					$this->warm_public_url( $url );
				}
			);
		}
	}

	/**
	 * A cache plugin must not turn apply-fixes into a WordPress critical error.
	 *
	 * @param callable $fn
	 */
	private function safely( $fn ) {
		try {
			$fn();
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
		}
	}

	private function purge_elementor() {
		if ( ! class_exists( '\\Elementor\\Plugin' ) ) {
			return;
		}
		$this->safely(
			static function () {
				$instance = \Elementor\Plugin::$instance;
				if ( ! is_object( $instance ) || empty( $instance->files_manager ) || ! is_object( $instance->files_manager ) ) {
					return;
				}
				if ( method_exists( $instance->files_manager, 'clear_cache' ) ) {
					$instance->files_manager->clear_cache();
				}
			}
		);
	}

	/**
	 * Divi static CSS lives in wp-content/et-cache. The HTML fixes still need a
	 * full-page cache purge; this only stops Divi from serving stale CSS.
	 *
	 * @param int $page_id
	 */
	private function purge_divi( $page_id ) {
		if ( class_exists( 'ET_Core_PageResource' ) && method_exists( 'ET_Core_PageResource', 'remove_static_resources' ) ) {
			ET_Core_PageResource::remove_static_resources( $page_id, 'all' );
			ET_Core_PageResource::remove_static_resources( 'all', 'all' );
		}
		if ( function_exists( 'et_core_clear_wp_cache' ) ) {
			et_core_clear_wp_cache( $page_id );
		}
		$this->delete_cache_dir( WP_CONTENT_DIR . '/et-cache' );
	}

	/**
	 * @param int    $page_id
	 * @param string $url
	 */
	private function purge_known_plugins( $page_id, $url ) {
		do_action( 'litespeed_purge_post', $page_id );
		if ( $url !== '' ) {
			do_action( 'litespeed_purge_url', $url );
		}
		if ( class_exists( '\LiteSpeed\Purge' ) && method_exists( '\LiteSpeed\Purge', 'purge_post' ) ) {
			\LiteSpeed\Purge::purge_post( $page_id );
		}

		if ( function_exists( 'rocket_clean_post' ) ) {
			rocket_clean_post( $page_id );
		}
		if ( function_exists( 'rocket_clean_minify' ) ) {
			rocket_clean_minify();
		}

		if ( function_exists( 'w3tc_flush_post' ) ) {
			w3tc_flush_post( $page_id );
		} elseif ( function_exists( 'w3tc_pgcache_flush_post' ) ) {
			w3tc_pgcache_flush_post( $page_id );
		}

		if ( function_exists( 'wp_cache_post_change' ) ) {
			wp_cache_post_change( $page_id );
		}
		if ( function_exists( 'wpfc_clear_post_cache_by_id' ) ) {
			wpfc_clear_post_cache_by_id( $page_id );
		}

		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache( $url !== '' ? $url : $page_id );
		}

		if ( class_exists( 'WPO_Page_Cache' ) && method_exists( 'WPO_Page_Cache', 'delete_single_post_cache' ) ) {
			WPO_Page_Cache::delete_single_post_cache( $page_id );
		}

		do_action( 'cache_enabler_clear_page_cache_by_post', $page_id );
		do_action( 'breeze_clear_all_cache' );
		if ( $url !== '' ) {
			do_action( 'breeze_clear_url_cache', $url );
		}
		do_action( 'nitropack_invalidate_post', $page_id );
		do_action( 'swift_performance_purge_post_cache', $page_id );
		do_action( 'wpo_cache_flush' );

		if ( class_exists( '\FlyingPress\Purge' ) && method_exists( '\FlyingPress\Purge', 'purge_urls' ) && $url !== '' ) {
			\FlyingPress\Purge::purge_urls( array( $url ) );
		}

		if ( class_exists( 'autoptimizeCache' ) && method_exists( 'autoptimizeCache', 'clearall' ) ) {
			autoptimizeCache::clearall();
		}
	}

	/**
	 * Full-page caches that have no purge API. These directories are not the
	 * post content; they are generated copies of the public HTML.
	 */
	private function purge_cache_dirs() {
		$this->delete_cache_dir( WP_CONTENT_DIR . '/boost-cache/cache' );
		$this->delete_cache_dir( WP_CONTENT_DIR . '/cache/wp-rocket' );
		$this->delete_cache_dir( WP_CONTENT_DIR . '/cache/nitropack' );
	}

	/**
	 * Fetch the public URL with no login cookie so a page-cache plugin stores
	 * the anonymous HTML after the output buffer has applied the fixes.
	 *
	 * @param string $url
	 */
	private function warm_public_url( $url ) {
		wp_remote_get(
			$url,
			array(
				'timeout'  => 20,
				'blocking' => true,
				'cookies'  => array(),
				'headers'   => array(
					'Cache-Control' => 'no-cache',
				),
			)
		);
	}

	/**
	 * @param string $dir
	 */
	private function delete_cache_dir( $dir ) {
		if ( ! is_string( $dir ) || ! is_dir( $dir ) ) {
			return;
		}
		$root = wp_normalize_path( WP_CONTENT_DIR );
		$path = wp_normalize_path( $dir );
		if ( $root === '' || strpos( $path, $root . '/' ) !== 0 ) {
			return;
		}
		$this->remove_dir( $path );
	}

	/**
	 * @param string $dir
	 */
	private function remove_dir( $dir ) {
		$items = scandir( $dir );
		if ( ! is_array( $items ) ) {
			return;
		}
		foreach ( $items as $item ) {
			if ( $item === '.' || $item === '..' ) {
				continue;
			}
			$target = $dir . '/' . $item;
			if ( is_dir( $target ) && ! is_link( $target ) ) {
				$this->remove_dir( $target );
				continue;
			}
			if ( is_file( $target ) || is_link( $target ) ) {
				wp_delete_file( $target );
			}
		}
		if ( $dir !== wp_normalize_path( WP_CONTENT_DIR ) ) {
			@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
	}
}
