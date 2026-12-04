<?php

namespace SentryPrime\Fixes\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Known violation IDs and compound expansion (e.g. duplicate-id_image-alt).
 * Longer IDs must appear before shorter prefixes for greedy expand().
 */
class ViolationIds {

	/**
	 * @return string[]
	 */
	public static function known() {
		return array(
			'form-label-association-missing',
			'color-contrast-insufficient',
			'color-contrast',
			'heading-hierarchy-violation',
			'required-field-indicator',
			'page-has-heading-one',
			'landmark-one-main',
			'landmark-unique',
			'aria-valid-attr-value',
			'definition-list',
			'text-spacing',
			'target-size',
			'focus-visible',
			'frame-title',
			'skip-navigation',
			'document-title',
			'duplicate-id',
			'table-headers',
			'hidden-content',
			'image-alt-text',
			'button-name',
			'button-type',
			'html-has-lang',
			'link-name',
			'listitem',
			'image-alt',
			'bypass',
			'region',
			'label',
			'list',
		);
	}

	/**
	 * @return array<string,int>
	 */
	public static function priority() {
		return array(
			'image-alt'                      => 10,
			'image-alt-text'                 => 10,
			'frame-title'                    => 15,
			'link-name'                      => 18,
			'color-contrast-insufficient'    => 20,
			'color-contrast'                 => 20,
			'label'                          => 30,
			'form-label-association-missing' => 30,
			'required-field-indicator'       => 35,
			'button-name'                    => 40,
			'button-type'                    => 50,
			'aria-valid-attr-value'          => 60,
			'landmark-unique'                => 70,
			'landmark-one-main'              => 72,
			'region'                         => 73,
			'html-has-lang'                  => 80,
			'document-title'                 => 90,
			'page-has-heading-one'           => 100,
			'heading-hierarchy-violation'    => 110,
			'table-headers'                  => 120,
			'hidden-content'                 => 130,
			'duplicate-id'                   => 140,
			'bypass'                         => 150,
			'skip-navigation'                => 150,
			'focus-visible'                  => 160,
			'list'                           => 170,
			'listitem'                       => 171,
			'definition-list'                => 172,
			'text-spacing'                   => 180,
			'target-size'                    => 190,
		);
	}

	/**
	 * Expand a possibly compound violationId into ordered known parts.
	 *
	 * @param string $violation_id
	 * @return string[]
	 */
	public static function expand( $violation_id ) {
		$violation_id = trim( (string) $violation_id );
		if ( $violation_id === '' ) {
			return array();
		}

		$known = self::known();
		if ( in_array( $violation_id, $known, true ) ) {
			return array( $violation_id );
		}

		// Greedy split on known IDs joined by underscore.
		$parts   = array();
		$rest    = $violation_id;
		$changed = true;
		while ( $rest !== '' && $changed ) {
			$changed = false;
			foreach ( $known as $kid ) {
				if ( $rest === $kid ) {
					$parts[] = $kid;
					$rest    = '';
					$changed = true;
					break;
				}
				$prefix = $kid . '_';
				if ( strpos( $rest, $prefix ) === 0 ) {
					$parts[] = $kid;
					$rest    = substr( $rest, strlen( $prefix ) );
					$changed = true;
					break;
				}
			}
		}
		if ( $rest !== '' ) {
			if ( empty( $parts ) ) {
				return array( $violation_id );
			}
			$parts[] = $rest;
		}

		$parts = array_values( array_unique( array_filter( $parts ) ) );
		$prio  = self::priority();
		usort(
			$parts,
			static function ( $a, $b ) use ( $prio ) {
				$pa = isset( $prio[ $a ] ) ? $prio[ $a ] : 999;
				$pb = isset( $prio[ $b ] ) ? $prio[ $b ] : 999;
				if ( $pa === $pb ) {
					return 0;
				}
				return $pa < $pb ? -1 : 1;
			}
		);
		return $parts;
	}

	/**
	 * Expand a batch of SP fixes into one-fix-per-known-id rows.
	 *
	 * @param array $fixes
	 * @return array
	 */
	public static function expand_fixes( array $fixes ) {
		$out = array();
		foreach ( $fixes as $fix ) {
			if ( ! is_array( $fix ) ) {
				$out[] = $fix;
				continue;
			}
			$vid   = isset( $fix['violationId'] ) ? (string) $fix['violationId'] : '';
			$parts = self::expand( $vid );
			if ( count( $parts ) <= 1 ) {
				$out[] = $fix;
				continue;
			}
			$total = count( $parts );
			foreach ( $parts as $i => $part ) {
				$row                    = $fix;
				$row['violationId']     = $part;
				$row['_compound_from']  = $vid;
				$row['_compound_part']  = $i + 1;
				$row['_compound_total'] = $total;
				$out[]                  = $row;
			}
		}
		return $out;
	}
}
