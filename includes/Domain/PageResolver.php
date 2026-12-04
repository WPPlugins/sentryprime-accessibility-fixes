<?php

namespace SentryPrime\Fixes\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolve a public URL to a WordPress post/page ID (Posts page slug-agnostic).
 */
class PageResolver {

	/**
	 * @param string $page_url
	 * @return int
	 */
	public function resolve( $page_url ) {
		$page_url = trim( (string) $page_url );
		if ( $page_url === '' ) {
			return 0;
		}

		$page_id = (int) url_to_postid( $page_url );
		if ( $page_id > 0 ) {
			return $page_id;
		}

		$clean = preg_replace( '/[?#].*$/', '', $page_url );
		if ( is_string( $clean ) && $clean !== $page_url ) {
			$page_id = (int) url_to_postid( $clean );
			if ( $page_id > 0 ) {
				return $page_id;
			}
			$page_url = $clean;
		}

		$url_path = $this->normalize_path( $page_url );

		$posts_page_id = (int) get_option( 'page_for_posts' );
		if ( $posts_page_id > 0 && $this->url_matches_page( $page_url, $posts_page_id ) ) {
			return $posts_page_id;
		}

		if ( 'page' === get_option( 'show_on_front' ) ) {
			$front_id = (int) get_option( 'page_on_front' );
			if ( $front_id > 0 ) {
				$home_path = $this->normalize_path( home_url( '/' ) );
				if ( $this->url_matches_page( $page_url, $front_id )
					|| $url_path === $home_path
					|| $url_path === ''
				) {
					return $front_id;
				}
			}
		}

		$slug = trim( $url_path, '/' );
		if ( $slug !== '' ) {
			$page = get_page_by_path( $slug );
			if ( $page && isset( $page->ID ) ) {
				return (int) $page->ID;
			}
		}

		return 0;
	}

	/**
	 * @param string $url
	 * @param int    $page_id
	 * @return bool
	 */
	private function url_matches_page( $url, $page_id ) {
		$page_id = (int) $page_id;
		if ( $page_id <= 0 ) {
			return false;
		}
		$permalink = get_permalink( $page_id );
		if ( ! $permalink ) {
			return false;
		}

		$url_path  = $this->normalize_path( $url );
		$page_path = $this->normalize_path( $permalink );

		if ( $page_path !== '' && $url_path === $page_path ) {
			return true;
		}
		if ( $page_path !== '' && strpos( $url_path, $page_path . '/page/' ) === 0 ) {
			return true;
		}

		$uri = get_page_uri( $page_id );
		if ( is_string( $uri ) && $uri !== '' ) {
			$uri_path = untrailingslashit( '/' . trim( $uri, '/' ) );
			if ( $url_path === $uri_path || strpos( $url_path, $uri_path . '/page/' ) === 0 ) {
				return true;
			}
		}

		return $this->normalize_full_url( $url ) === $this->normalize_full_url( $permalink );
	}

	/**
	 * @param string $url
	 * @return string
	 */
	private function normalize_path( $url ) {
		$path = wp_parse_url( (string) $url, PHP_URL_PATH );
		if ( ! is_string( $path ) || $path === '' ) {
			return '';
		}
		return untrailingslashit( $path );
	}

	/**
	 * @param string $url
	 * @return string
	 */
	private function normalize_full_url( $url ) {
		$parts = wp_parse_url( (string) $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return untrailingslashit( strtolower( (string) $url ) );
		}
		$scheme = isset( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : 'https';
		$host   = strtolower( $parts['host'] );
		$path   = isset( $parts['path'] ) ? untrailingslashit( $parts['path'] ) : '';
		return $scheme . '://' . $host . $path;
	}
}
