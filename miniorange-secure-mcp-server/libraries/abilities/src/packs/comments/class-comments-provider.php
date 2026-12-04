<?php
/**
 * Execute callbacks for the Comments ability pack.
 *
 * Business logic is preserved from the reviewed source collection; only naming,
 * text domain, and error-code prefixes were adapted. Authorization is enforced by
 * the Ability_Registrar wrapper (moderate_comments).
 *
 * @package Mosmcp_Abilities_Library
 */

namespace MoSMCP\Abilities\Packs\Comments;

use MoSMCP\Abilities\Support\Pagination;
use MoSMCP\Abilities\Support\Post_Visibility;
use WP_Error;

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

/*
 * These abilities intentionally query by post/user/comment meta or taxonomy
 * (and exclude specific IDs) — that is the tool surface the library exposes.
 * The queries are bounded and parameterized, so this performance advisory is
 * accepted here (the sniff is not part of the library's own phpcs.xml.dist; this
 * directive covers Plugin Check, which enforces its own broader standard).
 */
// phpcs:disable WordPress.DB.SlowDBQuery

/**
 * Class Comments_Provider
 *
 * Static execute callbacks for comment abilities.
 */
class Comments_Provider {

	/**
	 * Most comment IDs read per query while a page is filled; batches double up to it.
	 */
	const SCAN_BATCH_MAX = 1000;

	/**
	 * Seconds one call may spend filling a page before it gives up with an
	 * error. It is kept well under the time MCP clients and relays wait for an
	 * answer, so the error reaches the agent.
	 */
	const SCAN_SECONDS = 8;

	/**
	 * Per-post answers while a page is being filled, or null outside that.
	 *
	 * @var array<int, bool>|null
	 */
	private static $post_memo = null;

	/**
	 * Lists comments awaiting moderation.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function list_pending( $input = array() ) {
		return self::list_by_status( $input, 'hold' );
	}

	/**
	 * Lists approved comments.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function list_approved( $input = array() ) {
		return self::list_by_status( $input, 'approve' );
	}

	/**
	 * Lists spam comments.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function list_spam( $input = array() ) {
		return self::list_by_status( $input, 'spam' );
	}

	/**
	 * Lists trashed comments.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function list_trashed( $input = array() ) {
		return self::list_by_status( $input, 'trash' );
	}

	/**
	 * Gets a single comment by ID.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function get_comment_by_id( $input = array() ) {
		$input   = is_array( $input ) ? $input : array();
		$id      = isset( $input['id'] ) ? absint( $input['id'] ) : 0;
		$comment = $id > 0 ? get_comment( $id ) : null;

		if ( ! $comment ) {
			return new WP_Error( 'mosmcp_comment_not_found', __( 'No comment was found with that ID.', 'mosmcp-abilities' ) );
		}
		if ( ! self::can_read_comment( $comment ) ) {
			return self::comment_forbidden();
		}

		return self::comment_summary( $comment );
	}

	/**
	 * Searches comments by keyword.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function search_comments( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		$term  = isset( $input['query'] ) ? trim( (string) $input['query'] ) : '';

		if ( '' === $term ) {
			return new WP_Error( 'mosmcp_missing_query', __( 'A search query is required.', 'mosmcp-abilities' ) );
		}

		$paginate = self::paginate_args( $input );

		$comments = self::readable_page( array( 'search' => $term ), $paginate );
		if ( is_wp_error( $comments ) ) {
			return $comments;
		}

		return array(
			'comments' => array_values( array_map( array( __CLASS__, 'comment_summary' ), $comments ) ),
			'page'     => $paginate['page'],
			'per_page' => $paginate['per_page'],
		);
	}

	/**
	 * Lists comments on a specific post.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function get_comments_for_post( $input = array() ) {
		$input   = is_array( $input ) ? $input : array();
		$post_id = isset( $input['post_id'] ) ? absint( $input['post_id'] ) : 0;

		if ( $post_id <= 0 || ! get_post( $post_id ) ) {
			return new WP_Error( 'mosmcp_post_not_found', __( 'No post was found with that ID.', 'mosmcp-abilities' ) );
		}
		if ( ! Post_Visibility::can_read( $post_id, false ) ) {
			return self::post_forbidden();
		}
		if ( ! self::can_read_protected( $post_id ) ) {
			return new WP_Error( 'mosmcp_post_protected', __( 'That post is password-protected, so only an account that can edit it can see its comments.', 'mosmcp-abilities' ) );
		}

		$paginate = self::paginate_args( $input );

		$comments = get_comments(
			array(
				'post_id' => $post_id,
				'number'  => $paginate['number'],
				'offset'  => $paginate['offset'],
			)
		);

		return array(
			'comments' => array_values( array_map( array( __CLASS__, 'comment_summary' ), $comments ) ),
			'page'     => $paginate['page'],
			'per_page' => $paginate['per_page'],
		);
	}

	/**
	 * Returns comment counts by status.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>
	 */
	public static function count_comments( $input = array() ) {
		unset( $input );
		$counts = wp_count_comments();

		return array(
			'total'    => (int) $counts->total_comments,
			'approved' => (int) $counts->approved,
			'pending'  => (int) $counts->moderated,
			'spam'     => (int) $counts->spam,
			'trash'    => (int) $counts->trash,
		);
	}

	/**
	 * Approves a comment.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function approve_comment( $input = array() ) {
		$id = self::require_comment( $input );
		if ( $id instanceof WP_Error ) {
			return $id;
		}

		$result = wp_set_comment_status( $id, 'approve', true );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return array(
			'id'      => $id,
			'success' => true,
		);
	}

	/**
	 * Reverts an approved comment to pending.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function unapprove_comment( $input = array() ) {
		$id = self::require_comment( $input );
		if ( $id instanceof WP_Error ) {
			return $id;
		}

		$result = wp_set_comment_status( $id, 'hold', true );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return array(
			'id'      => $id,
			'success' => true,
		);
	}

	/**
	 * Marks a comment as spam.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function mark_comment_spam( $input = array() ) {
		$id = self::require_comment( $input );
		if ( $id instanceof WP_Error ) {
			return $id;
		}

		if ( ! wp_spam_comment( $id ) ) {
			return new WP_Error( 'mosmcp_spam_failed', __( 'Failed to mark the comment as spam.', 'mosmcp-abilities' ) );
		}

		return array(
			'id'      => $id,
			'success' => true,
		);
	}

	/**
	 * Restores a comment from spam.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function unmark_comment_spam( $input = array() ) {
		$id = self::require_comment( $input );
		if ( $id instanceof WP_Error ) {
			return $id;
		}

		if ( ! wp_unspam_comment( $id ) ) {
			return new WP_Error( 'mosmcp_unspam_failed', __( 'Failed to restore the comment from spam.', 'mosmcp-abilities' ) );
		}

		return array(
			'id'      => $id,
			'success' => true,
		);
	}

	/**
	 * Moves a comment to the trash.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function trash_comment( $input = array() ) {
		$id = self::require_comment( $input );
		if ( $id instanceof WP_Error ) {
			return $id;
		}

		if ( ! wp_trash_comment( $id ) ) {
			return new WP_Error( 'mosmcp_trash_failed', __( 'Failed to trash the comment.', 'mosmcp-abilities' ) );
		}

		return array(
			'id'      => $id,
			'success' => true,
		);
	}

	/**
	 * Permanently deletes a comment.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function permanently_delete_comment( $input = array() ) {
		$id = self::require_comment( $input );
		if ( $id instanceof WP_Error ) {
			return $id;
		}

		if ( ! wp_delete_comment( $id, true ) ) {
			return new WP_Error( 'mosmcp_delete_failed', __( 'Failed to delete the comment.', 'mosmcp-abilities' ) );
		}

		return array(
			'id'      => $id,
			'success' => true,
		);
	}

	/**
	 * Posts an admin reply to a comment.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function reply_to_comment( $input = array() ) {
		$id = self::require_comment( $input );
		if ( $id instanceof WP_Error ) {
			return $id;
		}

		$input   = is_array( $input ) ? $input : array();
		$content = isset( $input['content'] ) ? trim( (string) $input['content'] ) : '';
		if ( '' === $content ) {
			return new WP_Error( 'mosmcp_missing_content', __( 'Reply content is required.', 'mosmcp-abilities' ) );
		}

		$parent       = get_comment( $id );
		$current_user = wp_get_current_user();

		/*
		 * The same rule as WordPress's own comment screens and REST API: a user with
		 * unfiltered_html posts the reply as written; anyone else's is filtered here,
		 * and WordPress filters it again on save, as it always has.
		 *
		 * wp_slash() because wp_new_comment() unslashes what it is given (it is
		 * written for $_POST data), which would drop every backslash in the reply.
		 */
		$reply = current_user_can( 'unfiltered_html' ) ? $content : wp_kses_post( $content );

		$new_id = wp_new_comment(
			wp_slash(
				array(
					'comment_post_ID'      => $parent->comment_post_ID,
					'comment_parent'       => $id,
					'comment_content'      => $reply,
					'comment_author'       => $current_user->display_name,
					'comment_author_email' => $current_user->user_email,
					'comment_author_url'   => $current_user->user_url,
					'user_id'              => $current_user->ID,
					'comment_approved'     => 1,
					'comment_type'         => '',
				)
			),
			true
		);

		if ( is_wp_error( $new_id ) ) {
			return $new_id;
		}

		return self::comment_summary( get_comment( $new_id ) );
	}

	/**
	 * Returns metadata stored on a comment.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function get_comment_meta( $input = array() ) {
		$id = self::require_comment( $input );
		if ( $id instanceof WP_Error ) {
			return $id;
		}
		if ( ! self::can_read_comment( get_comment( $id ) ) ) {
			return self::comment_forbidden();
		}

		$input    = is_array( $input ) ? $input : array();
		$meta_key = isset( $input['meta_key'] ) ? sanitize_key( (string) $input['meta_key'] ) : '';

		if ( '' !== $meta_key ) {
			return array(
				'id'   => $id,
				'meta' => (object) array( $meta_key => get_comment_meta( $id, $meta_key, false ) ),
			);
		}

		return array(
			'id'   => $id,
			'meta' => (object) get_comment_meta( $id ),
		);
	}

	/**
	 * Sets a metadata key/value pair on a comment.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function update_comment_meta( $input = array() ) {
		$id = self::require_comment( $input );
		if ( $id instanceof WP_Error ) {
			return $id;
		}

		$input    = is_array( $input ) ? $input : array();
		$meta_key = isset( $input['meta_key'] ) ? sanitize_key( (string) $input['meta_key'] ) : '';
		if ( '' === $meta_key ) {
			return new WP_Error( 'mosmcp_missing_meta_key', __( 'A meta_key is required.', 'mosmcp-abilities' ) );
		}

		// wp_slash because the metadata API unslashes on the way in; a caller's value
		// would otherwise lose a level of backslashes before it is stored.
		update_comment_meta( $id, $meta_key, wp_slash( $input['meta_value'] ) );

		return array(
			'id'       => $id,
			'meta_key' => $meta_key,
			'updated'  => true,
		);
	}

	/**
	 * Returns the comment counts for a post.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function get_comment_count_by_post( $input = array() ) {
		$input   = is_array( $input ) ? $input : array();
		$post_id = isset( $input['post_id'] ) ? absint( $input['post_id'] ) : 0;

		if ( $post_id <= 0 || ! get_post( $post_id ) ) {
			return new WP_Error( 'mosmcp_post_not_found', __( 'No post was found with that ID.', 'mosmcp-abilities' ) );
		}
		if ( ! Post_Visibility::can_read( $post_id, false ) ) {
			return self::post_forbidden();
		}

		$counts = wp_count_comments( $post_id );

		return array(
			'post_id'  => $post_id,
			'total'    => (int) $counts->total_comments,
			'approved' => (int) $counts->approved,
			'pending'  => (int) $counts->moderated,
			'spam'     => (int) $counts->spam,
			'trash'    => (int) $counts->trash,
		);
	}

	/**
	 * Returns the comment count for a single status.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function get_comment_count_by_status( $input = array() ) {
		$input  = is_array( $input ) ? $input : array();
		$status = isset( $input['status'] ) ? sanitize_key( (string) $input['status'] ) : '';

		if ( ! in_array( $status, array( 'hold', 'approve', 'spam', 'trash' ), true ) ) {
			return new WP_Error( 'mosmcp_invalid_status', __( 'Status must be one of hold, approve, spam, or trash.', 'mosmcp-abilities' ) );
		}

		$count = get_comments(
			array(
				'status' => $status,
				'count'  => true,
			)
		);

		return array(
			'status' => $status,
			'count'  => (int) $count,
		);
	}

	/**
	 * Returns how many comments a user has authored.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function get_comment_count_by_user( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		$id    = isset( $input['id'] ) ? absint( $input['id'] ) : 0;

		if ( $id <= 0 || ! get_userdata( $id ) ) {
			return new WP_Error( 'mosmcp_user_not_found', __( 'No user was found with that ID.', 'mosmcp-abilities' ) );
		}

		$count = get_comments(
			array(
				'user_id' => $id,
				'count'   => true,
			)
		);

		return array(
			'id'    => $id,
			'count' => (int) $count,
		);
	}

	/**
	 * Lists comments authored by a user.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function list_user_authored_comments( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		$id    = isset( $input['id'] ) ? absint( $input['id'] ) : 0;

		if ( $id <= 0 || ! get_userdata( $id ) ) {
			return new WP_Error( 'mosmcp_user_not_found', __( 'No user was found with that ID.', 'mosmcp-abilities' ) );
		}

		$paginate = self::paginate_args( $input );

		$comments = self::readable_page( array( 'user_id' => $id ), $paginate );
		if ( is_wp_error( $comments ) ) {
			return $comments;
		}

		return array(
			'comments' => array_values( array_map( array( __CLASS__, 'comment_summary' ), $comments ) ),
			'page'     => $paginate['page'],
			'per_page' => $paginate['per_page'],
		);
	}

	/**
	 * Lists comments in a given status.
	 *
	 * @param array<string, mixed> $input  Ability input.
	 * @param string               $status Comment status.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function list_by_status( $input, $status ) {
		$input    = is_array( $input ) ? $input : array();
		$paginate = self::paginate_args( $input );

		$comments = self::readable_page( array( 'status' => $status ), $paginate );
		if ( is_wp_error( $comments ) ) {
			return $comments;
		}

		return array(
			'comments' => array_values( array_map( array( __CLASS__, 'comment_summary' ), $comments ) ),
			'page'     => $paginate['page'],
			'per_page' => $paginate['per_page'],
		);
	}

	/**
	 * Resolves and validates the target comment ID.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return int|WP_Error
	 */
	private static function require_comment( $input ) {
		$input = is_array( $input ) ? $input : array();
		$id    = isset( $input['id'] ) ? absint( $input['id'] ) : 0;
		if ( $id <= 0 || ! get_comment( $id ) ) {
			return new WP_Error( 'mosmcp_comment_not_found', __( 'No comment was found with that ID.', 'mosmcp-abilities' ) );
		}
		return $id;
	}

	/**
	 * Whether the current user may read a comment, by the REST API's rules: a
	 * comment belongs to its post, so a post this account cannot read hides its
	 * comments too; comments on a password-protected post, and editorial notes,
	 * are for those who may edit the post. Everyone may read their own.
	 *
	 * @param \WP_Comment|null $comment Comment.
	 * @return bool
	 */
	private static function can_read_comment( $comment ) {
		if ( ! $comment instanceof \WP_Comment ) {
			return false;
		}

		return self::can_read_comment_fields( (int) $comment->comment_ID, (int) $comment->comment_post_ID, (int) $comment->user_id, (string) $comment->comment_type );
	}

	/**
	 * The same check as can_read_comment(), from the four fields it needs, so a
	 * long list can be checked without loading whole comments.
	 *
	 * @param int    $comment_id Comment ID.
	 * @param int    $post_id    Post it was left on.
	 * @param int    $user_id    Its author's user ID, 0 for a visitor.
	 * @param string $type       Comment type.
	 * @return bool
	 */
	private static function can_read_comment_fields( $comment_id, $post_id, $user_id, $type ) {
		$current = get_current_user_id();
		if ( $current > 0 && $user_id === $current ) {
			return true;
		}
		if ( 'note' === $type ) {
			return current_user_can( 'edit_comment', $comment_id );
		}
		if ( null === self::$post_memo ) {
			return self::post_comments_readable( $post_id );
		}
		if ( ! isset( self::$post_memo[ $post_id ] ) ) {
			self::$post_memo[ $post_id ] = self::post_comments_readable( $post_id );
		}
		return self::$post_memo[ $post_id ];
	}

	/**
	 * Whether the current user may read the comments left on a post, other than
	 * their own and editorial notes.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private static function post_comments_readable( $post_id ) {
		// A comment with no post, or whose post is gone, has no post content to protect.
		// Without the type rule: wp-admin's comment screen shows comments wherever
		// read_post passes, so moderators keep what they see there.
		return 0 === $post_id || ! get_post( $post_id )
			|| ( Post_Visibility::can_read( $post_id, false ) && self::can_read_protected( $post_id ) );
	}

	/**
	 * Whether the current user may read the comments of a post that may be
	 * password-protected: WordPress hides them until the password is given, and
	 * the REST API shows them only to someone who may edit the post.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private static function can_read_protected( $post_id ) {
		return ! post_password_required( $post_id ) || current_user_can( 'edit_post', $post_id );
	}

	/**
	 * One page of the comments the current user may read, in a fixed order, so
	 * nothing repeats or goes missing between pages.
	 *
	 * Someone who may read every comment gets the plain query. Should a per-post
	 * rule another plugin adds still hide one from them, that page comes back
	 * short. Everyone else gets comments walked in order, with hidden ones passed
	 * over before the page is cut. A page is then full while more remain, and an
	 * empty page means the end. Only IDs and four columns are read for the
	 * comments passed over. A page that cannot be filled within SCAN_SECONDS is
	 * an error, never a short page that would look like the end of the list.
	 *
	 * @param array<string, mixed> $query    get_comments() arguments, without paging.
	 * @param array<string, int>   $paginate From paginate_args().
	 * @return array<int, \WP_Comment>|WP_Error
	 */
	private static function readable_page( array $query, array $paginate ) {
		$query += array(
			// WordPress orders by date alone by default, so comments with the same
			// date can swap places between queries; the ID settles it.
			'orderby' => array(
				'comment_date_gmt' => 'DESC',
				'comment_ID'       => 'DESC',
			),
		);

		if ( self::reads_every_comment() ) {
			return array_values(
				array_filter(
					(array) get_comments(
						$query + array(
							'number' => $paginate['number'],
							'offset' => $paginate['offset'],
						)
					),
					array( __CLASS__, 'can_read_comment' )
				)
			);
		}

		$skip      = (int) $paginate['offset'];
		$want      = (int) $paginate['number'];
		$batch     = max( 2 * $want, 50 );
		$ids       = array();
		$started   = microtime( true );
		$timed_out = false;

		self::$post_memo = array();
		try {
			for ( $read = 0; ; $read += $batch, $batch = min( 2 * $batch, self::SCAN_BATCH_MAX ) ) {
				$chunk = array_map(
					'intval',
					(array) get_comments(
						$query + array(
							'fields' => 'ids',
							'number' => $batch,
							'offset' => $read,
						)
					)
				);
				$rows  = self::light_rows( $chunk );
				// Load this batch's posts in one query, and let them go afterwards.
				$fresh = _get_non_cached_ids( array_values( array_unique( array_filter( array_map( 'intval', wp_list_pluck( $rows, 'comment_post_ID' ) ) ) ) ), 'posts' );
				if ( $fresh ) {
					_prime_post_caches( $fresh, false, false );
				}

				$full = false;
				foreach ( $rows as $row ) {
					if ( ! self::can_read_comment_fields( (int) $row->comment_ID, (int) $row->comment_post_ID, (int) $row->user_id, (string) $row->comment_type ) ) {
						continue;
					}
					if ( $skip > 0 ) {
						--$skip;
						continue;
					}
					$ids[] = (int) $row->comment_ID;
					$full  = count( $ids ) >= $want;
					if ( $full ) {
						break;
					}
				}

				foreach ( $fresh as $post_id ) {
					wp_cache_delete( $post_id, 'posts' );
				}
				// Done when the page is full or the list has ended.
				if ( $full || count( $chunk ) < $batch ) {
					break;
				}
				// A safety net for very deep pages on very large sites.
				if ( microtime( true ) - $started > self::SCAN_SECONDS ) {
					$timed_out = true;
					break;
				}
			}
		} finally {
			self::$post_memo = null;
		}

		if ( $timed_out ) {
			return new WP_Error( 'mosmcp_comments_page_too_deep', __( 'This page is too deep in the list to fill in one call: checking the comments before it took too long. Narrow the list instead, for example by searching for a word in the comments or by listing one post\'s comments.', 'mosmcp-abilities' ) );
		}
		if ( empty( $ids ) ) {
			return array();
		}
		_prime_comment_caches( $ids, false );

		return array_values( array_filter( array_map( 'get_comment', $ids ) ) );
	}

	/**
	 * Whether the current user may read every comment: read others' private
	 * posts and edit everyone's posts of every type that takes comments.
	 *
	 * @return bool
	 */
	private static function reads_every_comment() {
		foreach ( get_post_types_by_support( 'comments' ) as $type ) {
			$object = get_post_type_object( $type );
			if ( ! $object ) {
				return false;
			}
			foreach ( array( 'read_private_posts', 'edit_others_posts', 'edit_published_posts', 'edit_private_posts' ) as $cap ) {
				if ( empty( $object->cap->$cap ) || ! current_user_can( $object->cap->$cap ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * The four columns readable_page() needs for these comments, in the same order.
	 *
	 * @param int[] $ids Comment IDs.
	 * @return array<int, object>
	 */
	private static function light_rows( array $ids ) {
		if ( empty( $ids ) ) {
			return array();
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Comments WP_Comment_Query already chose; four columns instead of whole comments keeps a long list light. Every ID is bound by prepare().
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT comment_ID, comment_post_ID, user_id, comment_type FROM {$wpdb->comments} WHERE comment_ID IN (" . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', $ids ) );

		$by_id = array();
		foreach ( (array) $rows as $row ) {
			$by_id[ (int) $row->comment_ID ] = $row;
		}
		$out = array();
		foreach ( $ids as $id ) {
			if ( isset( $by_id[ $id ] ) ) {
				$out[] = $by_id[ $id ];
			}
		}
		return $out;
	}

	/**
	 * The error for a comment on a post the current user cannot read.
	 *
	 * @return WP_Error
	 */
	private static function comment_forbidden() {
		return new WP_Error( 'mosmcp_comment_forbidden', __( 'This account cannot read that comment. Comments are hidden on posts it cannot read, and on password-protected posts and editorial notes it cannot edit.', 'mosmcp-abilities' ) );
	}

	/**
	 * The error for the comments of a post the current user cannot read.
	 *
	 * @return WP_Error
	 */
	private static function post_forbidden() {
		return new WP_Error( 'mosmcp_post_forbidden', __( 'This account cannot read that post, so it cannot see its comments.', 'mosmcp-abilities' ) );
	}

	/**
	 * Standard pagination args (page, per_page clamped to 1..100, number, offset).
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, int>
	 */
	private static function paginate_args( $input ) {
		return Pagination::args( $input );
	}

	/**
	 * Slim comment representation.
	 *
	 * @param \WP_Comment $comment Comment object.
	 * @return array<string, mixed>
	 */
	private static function comment_summary( $comment ) {
		if ( ! $comment instanceof \WP_Comment ) {
			return array();
		}
		return array(
			'id'           => (int) $comment->comment_ID,
			'post_id'      => (int) $comment->comment_post_ID,
			'parent_id'    => (int) $comment->comment_parent,
			'author_name'  => (string) $comment->comment_author,
			'author_email' => (string) $comment->comment_author_email,
			'author_url'   => (string) $comment->comment_author_url,
			'content'      => (string) $comment->comment_content,
			'status'       => (string) wp_get_comment_status( $comment ),
			'date'         => (string) $comment->comment_date,
		);
	}
}
