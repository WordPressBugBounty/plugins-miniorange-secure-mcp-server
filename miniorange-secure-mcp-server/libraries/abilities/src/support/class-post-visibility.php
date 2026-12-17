<?php
/**
 * Keeps post queries to what the current user may read.
 *
 * @package Mosmcp_Abilities_Library
 */

namespace MoSMCP\Abilities\Support;

use WP_Post;
use WP_Query;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Post_Visibility
 *
 * WordPress shows a private post only to its author and to users who hold the
 * post type's read_private capability, and any other unpublished post only to
 * users who may edit it. WP_Query enforces none of that when it is handed an
 * explicit post_status, so list and search abilities pass their queries through
 * here, the way wp-admin's lists and the REST API do.
 */
class Post_Visibility {

	/**
	 * WP_Query variable that carries exclude_unreadable_others() into the SQL.
	 */
	const QUERY_VAR = 'mosmcp_readable_others';

	/**
	 * Most posts exact_page() checks one by one. Each check costs time, so a
	 * longer list keeps the page the SQL returned.
	 */
	const EXACT_MAX = 2000;

	/**
	 * Keeps other users' posts that the current user may not read out of a
	 * query: their drafts, pending and scheduled posts unless the user may edit
	 * them, and their private posts unless the user may read them, judged per
	 * post type. The user's own posts and published posts are untouched. The
	 * rule is added to the SQL, so totals and pages stay exact.
	 *
	 * @param array<string, mixed> $args      WP_Query arguments.
	 * @param string|string[]      $post_type The queried post type, types, or "any".
	 * @return array<string, mixed>
	 */
	public static function exclude_unreadable_others( array $args, $post_type ) {
		$types = 'any' === $post_type
			? array_values( get_post_types( array( 'exclude_from_search' => false ) ) )
			: array_values( array_unique( array_map( 'strval', (array) $post_type ) ) );
		$types = empty( $types ) ? array( 'post' ) : $types;
		$all   = array_values( get_post_stati() );

		// Types that allow the same statuses share one condition.
		$groups = array();
		$open   = true;
		foreach ( $types as $type ) {
			$others = self::others_readable_statuses( $all, $type );
			$open   = $open && count( $others ) === count( $all );
			$key    = implode( ',', $others );
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'types'    => array(),
					'statuses' => $others,
				);
			}
			$groups[ $key ]['types'][] = $type;
		}
		if ( $open ) {
			return $args;
		}
		// With one type the query already names it, and WooCommerce may query its
		// variation type in its place, so the condition covers statuses only.
		if ( 1 === count( $types ) ) {
			$groups = array(
				array(
					'types'    => array(),
					'statuses' => reset( $groups )['statuses'],
				),
			);
		}

		$args[ self::QUERY_VAR ]  = array(
			'user'   => get_current_user_id(),
			'groups' => array_values( $groups ),
		);
		$args['suppress_filters'] = false;
		if ( false === has_filter( 'posts_where', array( __CLASS__, 'filter_where' ) ) ) {
			add_filter( 'posts_where', array( __CLASS__, 'filter_where' ), 10, 2 );
		}

		return $args;
	}

	/**
	 * Adds the exclude_unreadable_others() rule to a query that carries it.
	 *
	 * @param string   $where WHERE clause.
	 * @param WP_Query $query Query.
	 * @return string
	 */
	public static function filter_where( $where, $query ) {
		$rule = $query instanceof WP_Query ? $query->get( self::QUERY_VAR ) : null;
		if ( ! is_array( $rule ) || ! isset( $rule['user'], $rule['groups'] ) ) {
			return $where;
		}

		global $wpdb;
		$parts  = array();
		$values = array();
		foreach ( (array) $rule['groups'] as $group ) {
			$statuses = array_values( array_map( 'strval', (array) $group['statuses'] ) );
			$types    = array_values( array_map( 'strval', (array) $group['types'] ) );
			if ( empty( $statuses ) ) {
				continue;
			}
			$part = "{$wpdb->posts}.post_status IN (" . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ')';
			if ( ! empty( $types ) ) {
				$part   = "{$wpdb->posts}.post_type IN (" . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ") AND {$part}";
				$values = array_merge( $values, $types );
			}
			$values  = array_merge( $values, $statuses );
			$parts[] = "( {$part} )";
		}
		$user = (int) $rule['user'];
		if ( $user > 0 ) {
			$parts[]  = "{$wpdb->posts}.post_author = %d";
			$values[] = $user;
		}
		if ( empty( $parts ) ) {
			return $where . ' AND 1 = 0';
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The clause is built from placeholders only; every value is bound by prepare().
		return $where . $wpdb->prepare( ' AND ( ' . implode( ' OR ', $parts ) . ' )', $values );
	}

	/**
	 * The posts that pass $keep, in order. Posts are loaded in batches and the
	 * ones loaded here leave the cache again, so a long list does not fill memory.
	 *
	 * @param int[]    $ids  Post IDs.
	 * @param callable $keep Receives a post ID; true keeps it.
	 * @return int[]
	 */
	public static function readable_ids( array $ids, $keep ) {
		$out = array();
		foreach ( array_chunk( array_map( 'intval', $ids ), 200 ) as $chunk ) {
			$fresh = _get_non_cached_ids( $chunk, 'posts' );
			if ( $fresh ) {
				_prime_post_caches( $fresh, false, false );
			}
			foreach ( $chunk as $id ) {
				if ( call_user_func( $keep, $id ) ) {
					$out[] = $id;
				}
			}
			foreach ( $fresh as $id ) {
				wp_cache_delete( $id, 'posts' );
			}
		}
		return $out;
	}

	/**
	 * Keeps a page of a list, and its total, to readable posts when a per-post
	 * check, such as one another plugin adds, rejects a post the SQL matched.
	 * The total always leaves such posts out; the page is rebuilt only when one
	 * sits on it or before it, so pages stay full and nothing repeats.
	 *
	 * Past EXACT_MAX posts to check, the page stands as the SQL returned it. The
	 * caller's own per-row check still hides what it must, so a page may then
	 * come back short, and the total may count posts that only a per-post rule
	 * hides. Pages still neither repeat nor skip a post.
	 *
	 * @param callable      $ids        Receives a count (-1 for all) and returns that many matching post IDs, in order.
	 * @param callable      $keep       Receives a post ID; true keeps it.
	 * @param int           $offset     Rows before this page.
	 * @param int           $limit      Page size.
	 * @param int           $total      The SQL's total.
	 * @param callable|null $candidates Receives a count and returns up to that many of the matching post IDs $keep could reject, when that is fewer than all; null for all.
	 * @return array{ids:int[]|null, total:int} ids is null when the page stands as the SQL returned it.
	 */
	public static function exact_page( $ids, $keep, $offset, $limit, $total, $candidates = null ) {
		$offset = (int) $offset;
		$limit  = (int) $limit;
		$stands = array(
			'ids'   => null,
			'total' => (int) $total,
		);
		if ( null === $candidates && (int) $total > self::EXACT_MAX ) {
			return $stands;
		}
		// WP_Query reports a total of 0 for a page past the end, so the list is
		// counted here as well; one ID over the limit is enough to know.
		$pool = array_map( 'intval', (array) call_user_func( null === $candidates ? $ids : $candidates, self::EXACT_MAX + 1 ) );
		if ( count( $pool ) > self::EXACT_MAX ) {
			return $stands;
		}
		$kept   = self::readable_ids( $pool, $keep );
		$hidden = array_diff( $pool, $kept );
		if ( empty( $hidden ) ) {
			return $stands;
		}

		// With every match checked the count is exact, past the last page too.
		$total = null === $candidates ? count( $kept ) : max( 0, (int) $total - count( $hidden ) );
		$upto  = null === $candidates ? array_slice( $pool, 0, $offset + $limit ) : array_map( 'intval', (array) call_user_func( $ids, $offset + $limit ) );
		if ( ! array_intersect( $upto, $hidden ) ) {
			return array(
				'ids'   => null,
				'total' => $total,
			);
		}

		// Only the posts checked above can be rejected, so the rest need no second look.
		$all = null === $candidates ? $kept : array_values( array_diff( array_map( 'intval', (array) call_user_func( $ids, -1 ) ), $hidden ) );
		return array(
			'ids'   => array_slice( $all, $offset, $limit ),
			'total' => $total,
		);
	}

	/**
	 * Resolves a requested status (one status, a comma-separated list, an array
	 * or "any") to the registered statuses it names.
	 *
	 * WP_Query reads "any" as every status not excluded from search, private
	 * included, and drops the status filter entirely when it knows none of the
	 * statuses it is given, so both are resolved here before a query runs.
	 *
	 * @param string|string[] $requested Requested status or statuses.
	 * @return string[] Registered statuses; empty when none is registered.
	 */
	public static function statuses( $requested ) {
		$requested = is_array( $requested ) ? $requested : explode( ',', (string) $requested );
		$known     = get_post_stati();
		$out       = array();

		foreach ( $requested as $status ) {
			$status = trim( (string) $status );
			if ( ! isset( $known[ $status ] ) ) {
				$status = sanitize_key( $status );
			}

			if ( 'any' === $status ) {
				$out = array_merge( $out, array_values( get_post_stati( array( 'exclude_from_search' => false ) ) ) );
			} elseif ( isset( $known[ $status ] ) ) {
				$out[] = $status;
			}
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * Limits WP_Query arguments to posts the current user may read.
	 *
	 * Someone who may read private posts of every queried type gets the query
	 * unchanged. Anyone else gets 'perm' => 'readable', which makes WP_Query
	 * return private posts only to their author. Over several types, or "any",
	 * WP_Query cannot apply each type's own capability and checks one no role
	 * has, so a caller that checks every row itself can pass $checks_each: the
	 * query is then left open to a user who may read private posts of some of
	 * the types, and the row check hides the rest. Other statuses are returned
	 * as asked, so callers keep their own author scoping.
	 *
	 * @param array<string, mixed> $args        WP_Query arguments.
	 * @param bool                 $checks_each True when the caller drops every returned row the user may not read.
	 * @return array<string, mixed>
	 */
	public static function readable_args( array $args, $checks_each = false ) {
		$post_type = isset( $args['post_type'] ) && '' !== $args['post_type'] && array() !== $args['post_type'] ? $args['post_type'] : 'post';
		$limit     = ! self::can_read_private( $post_type, true )
			&& ! ( $checks_each && self::can_read_private( $post_type, false ) );

		if ( isset( $args['post_status'] ) && '' !== $args['post_status'] && array() !== $args['post_status'] ) {
			$statuses = self::statuses( $args['post_status'] );
			if ( $limit ) {
				// 'perm' covers only the core "private" status; drop any other private one.
				$statuses = array_values( array_diff( $statuses, array_diff( array_values( get_post_stati( array( 'private' => true ) ) ), array( 'private' ) ) ) );
			}

			if ( empty( $statuses ) ) {
				// With no registered status left, WP_Query would return every status.
				$args['post__in'] = array( 0 );
			} else {
				$args['post_status'] = $statuses;
			}
		}

		if ( $limit ) {
			$args['perm'] = 'readable';
		}

		return $args;
	}

	/**
	 * Whether the current user may see published items of a post type.
	 *
	 * The read_post check lets anyone logged in read a published post of any
	 * type, but WordPress itself shows such posts only on the front end of a
	 * viewable type, through the REST API of a type exposed there, or in wp-admin
	 * to someone who may open the type's list. A type kept out of all three, as
	 * plugins do for private records, stays out of sight for everyone else here too.
	 *
	 * @param string $post_type Post type.
	 * @return bool
	 */
	public static function can_see_type( $post_type ) {
		$type = get_post_type_object( (string) $post_type );
		if ( ! $type ) {
			// A type whose plugin is off is judged as can_read() judges its posts.
			return current_user_can( 'edit_others_posts' );
		}

		return is_post_type_viewable( $type ) || ! empty( $type->show_in_rest ) || current_user_can( $type->cap->edit_posts );
	}

	/**
	 * The statuses in which the current user may read posts of a type that
	 * someone else wrote, by the rule map_meta_cap() applies to read_post, plus
	 * can_see_type() for published ones.
	 *
	 * @param string[] $statuses  Registered statuses.
	 * @param string   $post_type Post type; an unknown one is judged as a post, as WP_Query does.
	 * @param bool     $type_rule False to leave out can_see_type(), as wp-admin's comment screen does.
	 * @return string[]
	 */
	public static function others_readable_statuses( array $statuses, $post_type, $type_rule = true ) {
		$type = get_post_type_object( (string) $post_type );
		$type = $type ? $type : get_post_type_object( 'post' );
		$cap  = $type->cap;
		$out  = array();
		// WordPress defines these two only for a type with map_meta_cap on.
		$read           = isset( $cap->read ) ? $cap->read : 'read';
		$edit_published = isset( $cap->edit_published_posts ) ? $cap->edit_published_posts : '';

		foreach ( $statuses as $status ) {
			$object = get_post_status_object( $status );
			if ( ! $object ) {
				continue;
			}

			if ( $object->public ) {
				$allowed = current_user_can( $read ) && ( ! $type_rule || self::can_see_type( $type->name ) );
			} elseif ( $object->private ) {
				$allowed = current_user_can( $cap->read_private_posts );
			} else {
				// Reading someone else's unpublished post needs edit_post on it.
				$allowed = current_user_can( $cap->edit_others_posts )
					&& ( 'future' !== $status || '' === $edit_published || current_user_can( $edit_published ) );
			}

			if ( $allowed ) {
				$out[] = $status;
			}
		}

		return $out;
	}

	/**
	 * Whether the current user may read a post: read_post, and for someone
	 * else's published post also can_see_type().
	 *
	 * @param WP_Post|int $post      Post or post ID.
	 * @param bool        $type_rule False to leave out can_see_type(), as wp-admin's comment screen does.
	 * @return bool
	 */
	public static function can_read( $post, $type_rule = true ) {
		$post = get_post( $post );
		if ( ! $post instanceof WP_Post ) {
			return false;
		}

		// For a type or status whose plugin is off, map_meta_cap() raises a notice
		// and then requires edit_others_posts; require it without the notice.
		$status = (string) get_post_status( $post );
		if ( ! post_type_exists( $post->post_type ) || ! get_post_status_object( $status ) ) {
			return current_user_can( 'edit_others_posts' );
		}

		$user_id = get_current_user_id();
		$own     = $user_id > 0 && (int) $post->post_author === $user_id;

		if ( current_user_can( 'read_post', $post->ID ) ) {
			// Unpublished posts were judged on the type's own capabilities already.
			return ! $type_rule || $own || ! get_post_status_object( $status )->public || self::can_see_type( $post->post_type );
		}

		// A type registered with its own capabilities and map_meta_cap off makes
		// read_post a capability no role holds, an administrator's included, so
		// such a type gets the rule map_meta_cap() applies to every other type,
		// using its own capabilities, as its lists and the REST API already do.
		$type = get_post_type_object( $post->post_type );
		if ( $type->map_meta_cap ) {
			return false;
		}
		if ( $own ) {
			return current_user_can( 'read' );
		}

		return array() !== self::others_readable_statuses( array( $status ), $post->post_type, $type_rule );
	}

	/**
	 * Whether the current user may edit a post: edit_post, or, for a type with
	 * map_meta_cap off, the type's own edit capabilities. There edit_post is a
	 * capability no role holds, an administrator's included, so it gets the
	 * rule map_meta_cap() applies to every other type, as can_read() does.
	 *
	 * @param WP_Post|int $post Post or post ID.
	 * @return bool
	 */
	public static function can_edit( $post ) {
		$post = get_post( $post );
		if ( ! $post instanceof WP_Post ) {
			return false;
		}
		if ( current_user_can( 'edit_post', $post->ID ) ) {
			return true;
		}

		$type = get_post_type_object( $post->post_type );
		if ( ! $type || $type->map_meta_cap ) {
			return false;
		}
		$user_id = get_current_user_id();
		$own     = $user_id > 0 && (int) $post->post_author === $user_id;

		return current_user_can( $own ? $type->cap->edit_posts : $type->cap->edit_others_posts );
	}

	/**
	 * Whether a post is private and the current user may not read it.
	 *
	 * A backstop for queries over several post types, where WP_Query cannot
	 * apply each type's own read_private capability.
	 *
	 * @param WP_Post|int $post Post or post ID.
	 * @return bool
	 */
	public static function is_hidden_private( $post ) {
		$post = get_post( $post );
		if ( ! $post instanceof WP_Post ) {
			return true;
		}

		$status = get_post_status_object( $post->post_status );

		return $status && $status->private && ! self::can_read( $post );
	}

	/**
	 * Whether the current user may read other users' private posts of every
	 * queried type, or of at least one of them.
	 *
	 * @param string|string[] $post_type Queried post type, types, or "any".
	 * @param bool            $every     True to require every type, false for any one.
	 * @return bool
	 */
	private static function can_read_private( $post_type, $every ) {
		$types = 'any' === $post_type
			? array_values( get_post_types( array( 'exclude_from_search' => false ) ) )
			: (array) $post_type;

		$held = 0;
		foreach ( $types as $type ) {
			$object = get_post_type_object( (string) $type );
			// An unknown type is judged as a post, as WP_Query does.
			$cap = $object ? $object->cap->read_private_posts : 'read_private_posts';
			if ( current_user_can( $cap ) ) {
				++$held;
			}
		}

		return $every ? ( $held > 0 && count( $types ) === $held ) : $held > 0;
	}
}
