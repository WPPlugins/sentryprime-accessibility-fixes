<?php

namespace SentryPrime\Fixes\Domain;

use SentryPrime\Fixes\Adapters\DocumentTitleAdapter;
use SentryPrime\Fixes\Adapters\ElementorFormAdapter;
use SentryPrime\Fixes\Adapters\FluentFormsAdapter;
use SentryPrime\Fixes\Adapters\HtmlLangAdapter;
use SentryPrime\Fixes\Adapters\MediaAltAdapter;
use SentryPrime\Fixes\Support\CachePurger;
use SentryPrime\Fixes\Support\Logger;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ApplyEngine {

	/** @var FixStore */
	private $store;

	/** @var FixNormalizer */
	private $normalizer;

	/** @var PageResolver */
	private $resolver;

	public function __construct() {
		$this->store      = new FixStore();
		$this->normalizer = new FixNormalizer();
		$this->resolver   = new PageResolver();
	}

	/**
	 * @param string $page_url
	 * @param array  $fixes
	 * @param bool   $is_rollback When true, fixedHtml is restore target; remove matching ops after durable restore.
	 * @param array  $unresolved  Top-level SP unresolved nodes (fix was not generated).
	 * @return array|\WP_Error
	 */
	public function run( $page_url, array $fixes, $is_rollback = false, array $unresolved = array() ) {
		$page_id = $this->resolver->resolve( $page_url );
		if ( ! $page_id ) {
			return new \WP_Error(
				'invalid_page_url',
				'Could not find page with URL: ' . $page_url,
				array( 'status' => 404 )
			);
		}

		$post = get_post( $page_id );
		if ( ! $post ) {
			return new \WP_Error( 'invalid_page', 'Page not found', array( 'status' => 404 ) );
		}

		$fixes = ViolationIds::expand_fixes( $fixes );

		Logger::info(
			$is_rollback ? 'rollback' : 'apply',
			'start',
			array(
				'page_url'          => $page_url,
				'page_id'           => $page_id,
				'count'             => count( $fixes ),
				'unresolved_count'  => count( $unresolved ),
			)
		);

		$results        = array();
		$ops_to_merge   = array();
		$keys_to_remove = array();

		$media     = new MediaAltAdapter();
		$title     = new DocumentTitleAdapter();
		$lang      = new HtmlLangAdapter();
		$fluent    = new FluentFormsAdapter();
		$elementor = new ElementorFormAdapter();

		foreach ( $fixes as $idx => $fix ) {
			$fix_num = $idx + 1;
			if ( ! is_array( $fix ) ) {
				$results[] = array(
					'fix_num' => $fix_num,
					'status'  => 'failed',
					'reason'  => 'Fix is not an object',
					'target'  => '',
					'ops'     => array(),
				);
				continue;
			}

			$violation = isset( $fix['violationId'] ) ? (string) $fix['violationId'] : '';
			$target    = isset( $fix['target'] )
				? ( is_array( $fix['target'] ) ? implode( ', ', $fix['target'] ) : (string) $fix['target'] )
				: ( isset( $fix['nestedSelector'] ) ? (string) $fix['nestedSelector'] : '' );

			$orig  = isset( $fix['currentHtml'] ) ? (string) $fix['currentHtml'] : ( isset( $fix['originalHtml'] ) ? (string) $fix['originalHtml'] : '' );
			$fixed = isset( $fix['fixedHtml'] ) ? (string) $fix['fixedHtml'] : '';
			$in_unresolved = $this->fix_matches_unresolved( $fix, $unresolved );

			// noChangeNeeded is SentryPrime's own flag. Apply fixedHtml when it differs.

			// Identical HTML = nothing to change. Never apply / never report applied.
			if ( $orig !== '' && $fixed !== '' && $orig === $fixed ) {
				$reason = 'No-op: originalHtml and fixedHtml are identical; no change to apply';
				if ( $in_unresolved ) {
					$reason = 'No-op: originalHtml and fixedHtml are identical and node is in unresolved (fix was not generated)';
				}
				$results[] = array(
					'fix_num'       => $fix_num,
					'violationId'   => $violation,
					'target'        => $target,
					'status'        => 'noop',
					'reason'        => $reason,
					'compound_from' => isset( $fix['_compound_from'] ) ? $fix['_compound_from'] : '',
					'ops'           => array(),
				);
				continue;
			}

			// Listed as unresolved = SP could not generate a fix — do not apply or report applied.
			if ( $in_unresolved && ! $is_rollback ) {
				$results[] = array(
					'fix_num'       => $fix_num,
					'violationId'   => $violation,
					'target'        => $target,
					'status'        => 'noop',
					'reason'        => 'No-op: node is in unresolved (fix was not generated); not applied',
					'compound_from' => isset( $fix['_compound_from'] ) ? $fix['_compound_from'] : '',
					'ops'           => array(),
				);
				continue;
			}

			$normalized = $this->normalizer->normalize( $fix );
			if ( $normalized['status'] === 'failed' || $normalized['status'] === 'noop' ) {
				$results[] = array(
					'fix_num'       => $fix_num,
					'violationId'   => $violation,
					'target'        => $target,
					'status'        => $normalized['status'],
					'reason'        => isset( $normalized['reason'] ) ? $normalized['reason'] : '',
					'compound_from' => isset( $fix['_compound_from'] ) ? $fix['_compound_from'] : '',
					'ops'           => array(),
				);
				continue;
			}

			$fix_results = array();

			foreach ( $normalized['ops'] as $op ) {
				$durable = array( 'hit' => false, 'detail' => '' );

				if ( $op['op'] === 'setImageAlt' ) {
					$durable = $media->apply( $page_id, $op, $is_rollback );
				} elseif ( $op['op'] === 'setDocumentTitle' ) {
					$durable = $title->apply( $page_id, $op, $is_rollback );
				} elseif ( $op['op'] === 'setHtmlLang' ) {
					$durable = $lang->apply( $page_id, $op, $is_rollback );
				} elseif ( $op['op'] === 'setFormFieldAttr' || $op['op'] === 'setFluentSubmitText' ) {
					$durable = $fluent->apply( $page_id, $op, $is_rollback );
				} elseif ( $op['op'] === 'setElementorFormCustomId' || $op['op'] === 'setElementorCssId' ) {
					$durable = $elementor->apply( $page_id, $op, $is_rollback );
				}

				$op['status']         = 'stored';
				$op['durable_hit']    = ! empty( $durable['hit'] );
				$op['durable_detail'] = isset( $durable['detail'] ) ? $durable['detail'] : '';

				if ( $is_rollback ) {
					$keys_to_remove[] = $this->store->op_key( $op );
				} else {
					$ops_to_merge[] = $op;
				}

				$fix_results[] = array(
					'op'             => $op['op'],
					'selector'       => isset( $op['selector'] ) ? $op['selector'] : '',
					'durable_hit'    => $op['durable_hit'],
					'durable_detail' => $op['durable_detail'],
					'runtime'        => 'queued',
					'status'         => $is_rollback ? 'rollback_queued' : 'applied',
				);
			}

			$status = 'applied';
			$reason = '';
			if ( empty( $fix_results ) ) {
				$status = 'failed';
				$reason = 'Normalizer returned ok but no ops';
			}
			// Runtime queued = frontend HTML will change. Report applied to SP;
			// do not surface durable-adapter internals as partial/failure.

			$results[] = array(
				'fix_num'       => $fix_num,
				'violationId'   => $violation,
				'target'        => $target,
				'status'        => $status,
				'reason'        => $reason,
				'compound_from' => isset( $fix['_compound_from'] ) ? $fix['_compound_from'] : '',
				'ops'           => $fix_results,
			);
		}

		if ( $is_rollback ) {
			$store_state = $this->store->remove_keys( $page_id, $keys_to_remove );
		} else {
			$store_state = $this->store->merge_ops( $page_id, $ops_to_merge );
		}

		$store_state = $this->store->purge_unsafe_hidden_ops( $page_id );

		( new CachePurger() )->purge_page( $page_id );

		$response = array(
			'success'       => true,
			'message'       => $is_rollback ? 'Fixes rolled back' : 'Fixes applied',
			'page_id'       => $page_id,
			'page_url'      => $page_url,
			'permalink'     => get_permalink( $page_id ),
			'page_builder'  => \SentryPrime\Fixes\Support\PageBuilder::detect( $page_id ),
			'store_version' => $store_state['version'],
			'ops_count'     => count( $store_state['ops'] ),
			'fixes'         => $results,
			'runtime'       => true,
		);

		Logger::info( $is_rollback ? 'rollback' : 'apply', 'done', array(
			'page_id'   => $page_id,
			'ops_count' => $response['ops_count'],
			'summary'   => $this->summarize_results( $results ),
		) );

		return $response;
	}

	/**
	 * Match a fix record against SP's top-level unresolved list.
	 *
	 * @param array $fix
	 * @param array $unresolved
	 * @return bool
	 */
	private function fix_matches_unresolved( array $fix, array $unresolved ) {
		if ( empty( $unresolved ) ) {
			return false;
		}
		$v = isset( $fix['violationId'] ) ? (string) $fix['violationId'] : '';
		$s = isset( $fix['nestedSelector'] ) ? (string) $fix['nestedSelector'] : '';
		$o = isset( $fix['originalHtml'] ) ? (string) $fix['originalHtml'] : ( isset( $fix['currentHtml'] ) ? (string) $fix['currentHtml'] : '' );
		$t = '';
		if ( isset( $fix['target'] ) ) {
			$t = is_array( $fix['target'] ) ? implode( "\0", $fix['target'] ) : (string) $fix['target'];
		}

		foreach ( $unresolved as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$uv = isset( $row['violationId'] ) ? (string) $row['violationId'] : '';
			$us = isset( $row['nestedSelector'] ) ? (string) $row['nestedSelector'] : '';
			$uo = isset( $row['originalHtml'] ) ? (string) $row['originalHtml'] : ( isset( $row['currentHtml'] ) ? (string) $row['currentHtml'] : '' );
			$ut = '';
			if ( isset( $row['target'] ) ) {
				$ut = is_array( $row['target'] ) ? implode( "\0", $row['target'] ) : (string) $row['target'];
			}

			if ( $v !== '' && $uv !== '' && $v !== $uv ) {
				continue;
			}
			if ( $s !== '' && $us !== '' && $s === $us ) {
				return true;
			}
			if ( $o !== '' && $uo !== '' && $o === $uo ) {
				return true;
			}
			if ( $t !== '' && $ut !== '' && $t === $ut && ( $v === '' || $v === $uv ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array $results
	 * @return array
	 */
	private function summarize_results( array $results ) {
		$sum = array(
			'total'   => count( $results ),
			'applied' => 0,
			'partial' => 0,
			'failed'  => 0,
			'noop'    => 0,
		);
		foreach ( $results as $row ) {
			$status = isset( $row['status'] ) ? $row['status'] : '';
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
}
