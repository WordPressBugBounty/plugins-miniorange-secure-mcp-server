<?php
/**
 * Walks the media library a batch at a time, by ID, for abilities that work
 * through every item: size checks and regeneration, usage scans, bulk edits.
 *
 * @package Mosmcp_Abilities_Library
 */

namespace MoSMCP\Abilities\Packs\Core\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * This library authors every translatable string under its own fixed text domain
 * ('mosmcp-abilities'). The host plugin remaps them to its own text domain at
 * runtime via Abilities_Library::init(). The domain therefore intentionally will
 * not match any host plugin's slug, so the text-domain-mismatch check is disabled
 * for this file (the library's phpcs.xml.dist allows the domain on the CLI; this
 * directive covers IDE and Plugin Check runs that don't load that ruleset).
 */
// phpcs:disable WordPress.WP.I18n.TextDomainMismatch

/**
 * Class Media_Batch
 *
 * Keyset paging by ID: the cursor is the last ID handed out, so items added or
 * deleted between calls never shift the next page the way an offset would.
 */
class Media_Batch {

	/**
	 * Image types WordPress makes sizes for.
	 */
	const IMAGE_TYPES = array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif', 'image/heic' );

	/**
	 * Reads ids, cursor and batch from ability input.
	 *
	 * @param array<string, mixed> $input         Input.
	 * @param int                  $default_batch Batch size when none is given.
	 * @param int                  $max           Largest batch allowed.
	 * @return array{only:int[], cursor:int, batch:int}
	 */
	public static function read( array $input, $default_batch, $max ) {
		return array(
			'only'   => isset( $input['ids'] ) && is_array( $input['ids'] ) ? array_values( array_unique( array_filter( array_map( 'absint', $input['ids'] ) ) ) ) : array(),
			'cursor' => isset( $input['cursor'] ) ? max( 0, (int) $input['cursor'] ) : 0,
			'batch'  => isset( $input['batch'] ) ? max( 1, min( (int) $max, (int) $input['batch'] ) ) : (int) $default_batch,
		);
	}

	/**
	 * The next batch of media IDs after the cursor, and how many are left after it.
	 *
	 * @param string[] $types  MIME types to include, or groups ending in a slash
	 *                         such as "image/"; empty for every type.
	 * @param int[]    $only   Only these IDs; empty for the whole library.
	 * @param int      $cursor Last ID already handled.
	 * @param int      $batch  Batch size.
	 * @return array{ids:int[], left:int, next_cursor:int, done:bool}
	 */
	public static function next( array $types, array $only, $cursor, $batch ) {
		global $wpdb;

		if ( ! empty( $only ) ) {
			// A short list given by ID is filtered here rather than in SQL.
			sort( $only );
			$todo = array();
			foreach ( $only as $id ) {
				$post = $id > $cursor ? get_post( $id ) : null;
				if ( $post && 'attachment' === $post->post_type && 'trash' !== $post->post_status && self::type_matches( (string) $post->post_mime_type, $types ) ) {
					$todo[] = (int) $id;
				}
			}
			$ids   = array_slice( $todo, 0, $batch );
			$total = count( $todo );
		} else {
			$where = "post_type = 'attachment' AND post_status <> 'trash' AND ID > %d";
			$args  = array( $cursor );
			if ( ! empty( $types ) ) {
				$match = array();
				foreach ( $types as $type ) {
					if ( '/' === substr( $type, -1 ) ) {
						$match[] = 'post_mime_type LIKE %s';
						$args[]  = $wpdb->esc_like( $type ) . '%';
					} else {
						$match[] = 'post_mime_type = %s';
						$args[]  = $type;
					}
				}
				$where .= ' AND (' . implode( ' OR ', $match ) . ')';
			}
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Keyset paging by ID over attachments, which WP_Query cannot express; $where holds only placeholders.
			$ids   = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE {$where} ORDER BY ID ASC LIMIT %d", array_merge( $args, array( $batch ) ) ) ) );
			$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE {$where}", $args ) );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		}

		$left = max( 0, $total - count( $ids ) );

		return array(
			'ids'         => $ids,
			'left'        => $left,
			'next_cursor' => $left > 0 && ! empty( $ids ) ? (int) end( $ids ) : 0,
			'done'        => 0 === $left,
		);
	}

	/**
	 * A batch cut short after its first $handled items, as when a call stops to
	 * stay within the time limit: the rest count as left, and next_cursor resumes
	 * at the first one not handled.
	 *
	 * @param array{ids:int[], left:int, next_cursor:int, done:bool} $page    From next().
	 * @param int                                                    $handled Items handled, in order.
	 * @return array{ids:int[], left:int, next_cursor:int, done:bool}
	 */
	public static function stop_after( array $page, $handled ) {
		$handled = max( 0, (int) $handled );
		$total   = count( $page['ids'] );
		if ( $handled >= $total ) {
			return $page;
		}

		$ids = array_values( $page['ids'] );
		return array(
			'ids'         => array_slice( $ids, 0, $handled ),
			'left'        => (int) $page['left'] + ( $total - $handled ),
			// IDs run in ascending order, so one below the first unhandled ID resumes there.
			'next_cursor' => $handled > 0 ? (int) $ids[ $handled - 1 ] : max( 0, (int) $ids[0] - 1 ),
			'done'        => false,
		);
	}

	/**
	 * A time limit for one call: 15 seconds, or half of PHP's max_execution_time
	 * when that is shorter, leaving room for the rest of the request.
	 *
	 * @return float Deadline as a microtime(true) value.
	 */
	public static function deadline() {
		$limit  = (int) ini_get( 'max_execution_time' );
		$budget = $limit > 0 ? min( 15, max( 2, (int) floor( $limit / 2 ) ) ) : 15;
		return microtime( true ) + $budget;
	}

	/**
	 * Whether a call should stop before its next item. The first item always runs,
	 * so every call makes progress.
	 *
	 * @param float $deadline From deadline().
	 * @param int   $handled  Items handled so far.
	 * @return bool
	 */
	public static function out_of_time( $deadline, $handled ) {
		return $handled > 0 && microtime( true ) >= $deadline;
	}

	/**
	 * Whether a MIME type is one of the given types or groups.
	 *
	 * @param string   $mime  MIME type.
	 * @param string[] $types Types, or groups ending in a slash; empty matches all.
	 * @return bool
	 */
	private static function type_matches( $mime, array $types ) {
		if ( empty( $types ) ) {
			return true;
		}
		foreach ( $types as $type ) {
			if ( '/' === substr( $type, -1 ) ? 0 === strpos( $mime, $type ) : $mime === $type ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The note telling the agent whether to call again.
	 *
	 * @param int $left Items left after this batch.
	 * @return string
	 */
	public static function progress_note( $left ) {
		if ( $left > 0 ) {
			/* translators: %d: number of media items left. */
			return sprintf( _n( '%d more item to go: call again with cursor set to next_cursor.', '%d more items to go: call again with cursor set to next_cursor.', $left, 'mosmcp-abilities' ), $left );
		}
		return __( 'Every item has been checked.', 'mosmcp-abilities' );
	}
}
