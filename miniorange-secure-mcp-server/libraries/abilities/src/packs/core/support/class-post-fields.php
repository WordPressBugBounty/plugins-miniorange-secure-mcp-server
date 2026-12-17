<?php
/**
 * The shared title/content/excerpt update used by posts, pages and custom types.
 *
 * Kept in one place so those abilities cannot drift apart in what they accept, what
 * they sanitize, or what they report back.
 *
 * @package Mosmcp_Abilities_Library
 */

namespace MoSMCP\Abilities\Packs\Core\Support;

use MoSMCP\Abilities\Support\Html_Policy;
use WP_Error;
use WP_Post;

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
 * Class Post_Fields
 */
class Post_Fields {

	/**
	 * Which post type feature backs each editable field.
	 *
	 * A post type that does not declare the feature still *stores* a value written
	 * to it — WordPress does not refuse — but nothing ever renders it and the editor
	 * never shows it. Writing content to a title-only type therefore looks like a
	 * success and changes nothing a visitor sees, so the callers use this map to
	 * refuse instead.
	 *
	 * @var array<string, string>
	 */
	const FIELD_SUPPORTS = array(
		'content' => 'editor',
		'excerpt' => 'excerpt',
		'author'  => 'author',
	);

	/**
	 * Word cap applied to a manual excerpt before it is returned.
	 *
	 * The post_excerpt field has no length ceiling of its own — a site can hold a
	 * multi-paragraph value there — and callers include list abilities that
	 * return many rows in one response to an AI client with finite context.
	 * Generous enough that a real manual excerpt is never visibly cut, but
	 * bounded so one oversized row cannot balloon a list response.
	 *
	 * @var int
	 */
	const MANUAL_EXCERPT_CAP_WORDS = 100;

	/**
	 * Word cap for the excerpt on a single-item get (page-get, post-get).
	 *
	 * @var int
	 */
	const EXCERPT_LENGTH_FULL = 40;

	/**
	 * Word cap for the excerpt in list abilities, which return many rows at once.
	 *
	 * @var int
	 */
	const EXCERPT_LENGTH_PREVIEW = 20;

	/**
	 * Applies a title/content/excerpt update and reports what changed.
	 *
	 * @param WP_Post              $post           Target post.
	 * @param array<string, mixed> $input          Ability input.
	 * @param bool                 $check_supports Whether to refuse fields the post type does not support.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function apply_update( WP_Post $post, array $input, $check_supports = false ) {
		$update  = array( 'ID' => $post->ID );
		$changed = array();

		if ( $check_supports ) {
			$unsupported = self::unsupported_error( $post->post_type, $input );
			if ( $unsupported instanceof WP_Error ) {
				return $unsupported;
			}
		}

		$requested_slug = null;

		if ( isset( $input['slug'] ) ) {
			$requested_slug = self::prepare_slug( $post->post_type, (string) $input['slug'] );
			if ( $requested_slug instanceof WP_Error ) {
				return $requested_slug;
			}
			$update['post_name'] = $requested_slug;
			$changed[]           = 'slug';
		}

		if ( isset( $input['author'] ) ) {
			$author = self::resolve_author( $input, $post->post_type );
			if ( is_wp_error( $author ) ) {
				return $author;
			}
			if ( (int) $post->post_author !== $author ) {
				$update['post_author'] = $author;
				$changed[]             = 'author';
			}
		}

		if ( isset( $input['title'] ) && '' !== trim( (string) $input['title'] ) ) {
			$update['post_title'] = sanitize_text_field( $input['title'] );
			$changed[]            = 'title';
		}

		$html_warnings = array();

		if ( isset( $input['content'] ) ) {
			// The same markup rule the WordPress editor applies to this user; see Html_Policy.
			$content = Html_Policy::apply(
				(string) $input['content'],
				Html_Policy::restriction(),
				Html_Policy::field_label( 'content', $post->post_type ),
				$html_warnings
			);
			if ( is_wp_error( $content ) ) {
				return $content;
			}
			$update['post_content'] = $content;
			$changed[]              = 'content';
		}

		/*
		 * Excerpt is settable to an empty string on purpose: clearing it is a
		 * legitimate edit, so presence of the key — not truthiness — decides.
		 */
		if ( isset( $input['excerpt'] ) ) {
			$update['post_excerpt'] = sanitize_textarea_field( (string) $input['excerpt'] );
			$changed[]              = 'excerpt';
		}

		if ( ! $changed ) {
			return new WP_Error(
				'nothing_to_update',
				__( 'Provide a new title, content, excerpt and/or a different author to update.', 'mosmcp-abilities' )
			);
		}

		/*
		 * wp_slash() because wp_update_post() unslashes what it is given (it is
		 * written for $_POST data). Unslashed input loses every backslash, which
		 * breaks regular expressions and file paths in code, and the JSON unicode
		 * escapes WordPress keeps inside block markup for &, <, > and quotes.
		 */
		$result = wp_update_post( wp_slash( $update ), true );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$updated = get_post( $post->ID );

		$warnings = array_merge(
			Post_Display::content_visibility_warnings( (int) $updated->ID, $changed ),
			$html_warnings,
			self::stored_warnings( (int) $updated->ID, $update )
		);

		if ( null !== $requested_slug ) {
			$warnings = array_merge(
				$warnings,
				self::slug_warnings( $post, $updated, $requested_slug )
			);
		}

		return array(
			'id'        => (int) $updated->ID,
			'post_type' => (string) $updated->post_type,
			'title'     => (string) get_the_title( $updated ),
			'slug'      => (string) $updated->post_name,
			'status'    => (string) $updated->post_status,
			'modified'  => (string) $updated->post_modified,
			'updated'   => $changed,
			'edit_url'  => (string) get_edit_post_link( $updated->ID, 'raw' ),
			'view_url'  => (string) get_permalink( $updated->ID ),
			'warnings'  => $warnings,
		);
	}

	/**
	 * Warnings for any title, content or excerpt that WordPress did not store as sent.
	 *
	 * Read back after the save rather than assumed: WordPress unslashes post fields,
	 * and a plugin can rewrite them on the way in, so a value that lost markup or
	 * backslashes is reported instead of presented as a clean success.
	 *
	 * @param int                  $post_id Post ID.
	 * @param array<string, mixed> $sent    The post array that was handed to WordPress, unslashed.
	 * @return array<int, array<string, string>>
	 */
	public static function stored_warnings( $post_id, array $sent ) {
		$post = get_post( (int) $post_id );
		if ( ! $post instanceof WP_Post ) {
			return array();
		}

		$warnings = array();
		$fields   = array(
			'post_content' => 'content',
			'post_title'   => 'title',
			'post_excerpt' => 'excerpt',
		);

		foreach ( $fields as $column => $field ) {
			if ( ! array_key_exists( $column, $sent ) ) {
				continue;
			}

			$warnings = array_merge(
				$warnings,
				Html_Policy::save_warnings(
					(string) $sent[ $column ],
					(string) $post->$column,
					Html_Policy::field_label( $field, $post->post_type )
				)
			);
		}

		if ( array_key_exists( 'post_content', $sent ) ) {
			$classic = self::classic_content_warning( $post, (string) $post->post_content );
			if ( null !== $classic ) {
				$warnings[] = $classic;
			}
		}

		return $warnings;
	}

	/**
	 * Warns when content was saved without blocks on a site that edits this type
	 * with the block editor.
	 *
	 * Plain HTML is stored as one "Classic" block: it displays fine, but the
	 * person can no longer edit a single heading or button in the editor, and
	 * the block abilities cannot change one part of it either. Telling the AI
	 * right away lets it rewrite the content as blocks before anyone builds on it.
	 * Sites that use the classic editor for this type on purpose are left alone.
	 *
	 * @param WP_Post $post    Post as stored.
	 * @param string  $content Stored content.
	 * @return array<string, string>|null
	 */
	public static function classic_content_warning( WP_Post $post, $content ) {
		if ( '' === trim( (string) $content ) || false !== strpos( (string) $content, '<!-- wp:' ) ) {
			return null;
		}

		if ( ! function_exists( 'use_block_editor_for_post' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}

		if ( ! use_block_editor_for_post( $post ) ) {
			return null;
		}

		return array(
			'code'    => 'saved_as_classic_block',
			'message' => __( 'The content was saved without block markup, so the block editor shows it as one "Classic" block: each heading, paragraph or button can no longer be edited on its own, in the editor or with the mosmcp/block-* abilities. To fix it, save the content again as block markup (for example <!-- wp:paragraph --><p>Text</p><!-- /wp:paragraph -->), or clear it and add the parts with mosmcp/block-insert, which builds the blocks for you.', 'mosmcp-abilities' ),
			'context' => 'post_id=' . (int) $post->ID,
		);
	}

	/**
	 * The excerpt as WordPress itself would display it.
	 *
	 * A manual excerpt (post_excerpt) is preferred over an auto-generated one —
	 * that is what get_the_excerpt() does — but unlike get_the_excerpt() it is
	 * still capped at MANUAL_EXCERPT_CAP_WORDS, since post_excerpt has no length
	 * ceiling of its own and this is read by list abilities returning many rows
	 * to an AI client at once. Only when no manual excerpt is stored does this
	 * fall back to an auto-generated one from post_content. Reading post_content
	 * unconditionally, as list views did before, hid a manual excerpt entirely:
	 * it reported the post as unchanged right after a caller successfully wrote one.
	 *
	 * @param WP_Post $post      Target post.
	 * @param int     $num_words Word count for the auto-generated fallback.
	 * @return string
	 */
	public static function display_excerpt( WP_Post $post, $num_words = self::EXCERPT_LENGTH_FULL ) {
		if ( ! self::can_view_protected( $post ) ) {
			return '';
		}

		$manual = (string) $post->post_excerpt;
		if ( '' !== trim( $manual ) ) {
			return (string) wp_trim_words( $manual, self::MANUAL_EXCERPT_CAP_WORDS );
		}

		return (string) wp_trim_words( $post->post_content, $num_words );
	}

	/**
	 * Whether the current user may see a post's content and excerpt.
	 *
	 * The REST API withholds a password-protected post's content from anyone who
	 * cannot edit it unless the password is supplied. Abilities take no password,
	 * so only edit rights open it, as in mosmcp/seo-get-post.
	 *
	 * @param WP_Post $post Post or page.
	 * @return bool
	 */
	public static function can_view_protected( WP_Post $post ) {
		return '' === (string) $post->post_password || current_user_can( 'edit_post', $post->ID );
	}

	/**
	 * Validates and normalises a requested slug.
	 *
	 * The value is only sanitised here, not made unique: wp_update_post() and
	 * wp_insert_post() both run wp_unique_post_slug() themselves, so letting
	 * WordPress resolve collisions keeps one source of truth for the rules. The
	 * caller reports the slug that was actually stored afterwards, which may differ.
	 *
	 * @param string $post_type Post type slug.
	 * @param string $raw       Requested slug.
	 * @return string|WP_Error
	 */
	public static function prepare_slug( $post_type, $raw ) {
		$slug = sanitize_title( $raw );

		if ( '' === $slug ) {
			return new WP_Error(
				'invalid_slug',
				sprintf(
					/* translators: %s: the rejected slug */
					__( '"%s" does not leave anything usable once reduced to a URL-safe form. A slug needs at least one letter or number.', 'mosmcp-abilities' ),
					$raw
				)
			);
		}

		/*
		 * A slug is the address a visitor uses. On a post type that is never served
		 * on the front end there is no address, so setting one would be storing a
		 * value with no effect.
		 */
		if ( ! is_post_type_viewable( $post_type ) ) {
			$type_object = get_post_type_object( $post_type );
			$label       = ( $type_object && isset( $type_object->labels->singular_name ) )
				? strtolower( (string) $type_object->labels->singular_name )
				: (string) $post_type;

			return new WP_Error(
				'slug_not_applicable',
				sprintf(
					/* translators: %s: post type label */
					__( 'A %s is not shown on the site as its own page, so it has no address and setting a slug would have no effect.', 'mosmcp-abilities' ),
					$label
				)
			);
		}

		return $slug;
	}

	/**
	 * Warnings that follow from changing a slug.
	 *
	 * @param WP_Post $before    The post as it was.
	 * @param WP_Post $after     The post as stored.
	 * @param string  $requested The slug that was asked for.
	 * @return array<int, array<string, string>>
	 */
	public static function slug_warnings( WP_Post $before, WP_Post $after, $requested ) {
		$warnings = array();
		$stored   = (string) $after->post_name;

		/*
		 * WordPress appends a suffix when the slug is already taken. Reporting the
		 * requested value as though it were stored would be a quiet lie, so the
		 * difference is called out explicitly.
		 */
		if ( $stored !== $requested ) {
			$warnings[] = array(
				'code'    => 'slug_adjusted_for_uniqueness',
				'message' => sprintf(
					/* translators: 1: requested slug, 2: stored slug */
					__( 'The address "%1$s" was already in use, so WordPress stored "%2$s" instead. Use the stored value when linking to this item.', 'mosmcp-abilities' ),
					$requested,
					$stored
				),
				'context' => 'requested=' . $requested . ' stored=' . $stored,
			);
		}

		/*
		 * Renaming a draft costs nothing. Renaming something already published moves a
		 * live URL, and what happens to the old one is not the same everywhere:
		 * wp_check_for_changed_slugs() records the previous slug, and
		 * wp_old_slug_redirect() sends visitors on to the new address — but both of
		 * them return early for hierarchical post types. So a post keeps a working
		 * redirect while a page, or a hierarchical custom type such as a Services
		 * type, simply starts returning 404 with nothing recorded. Saying "WordPress
		 * redirects it" for all of them would be reassuring and wrong, so the two
		 * cases are reported separately.
		 */
		$was_public = in_array( (string) $before->post_status, array( 'publish', 'private' ), true );
		$slug_moved = (string) $before->post_name !== $stored && '' !== (string) $before->post_name;

		if ( $was_public && $slug_moved ) {
			$hierarchical = is_post_type_hierarchical( (string) $after->post_type );

			$warnings[] = array(
				'code'    => $hierarchical ? 'published_url_changed_no_redirect' : 'published_url_changed',
				'message' => $hierarchical
					? sprintf(
						/* translators: 1: previous slug, 2: new slug, 3: post type name */
						__( 'This was already published, so its address changed from "%1$s" to "%2$s" — and the old address now returns "not found". WordPress only keeps old-address redirects for non-hierarchical content, and %3$s is hierarchical, so nothing forwards the previous URL. Add a redirect yourself if the old address is in use anywhere: a menu, an advert, a search result, or a link on another site.', 'mosmcp-abilities' ),
						(string) $before->post_name,
						$stored,
						(string) $after->post_type
					)
					: sprintf(
						/* translators: 1: previous slug, 2: new slug */
						__( 'This was already published, so its address changed from "%1$s" to "%2$s". WordPress recorded the previous address and will forward visitors from it, but any link written by hand elsewhere — in a menu, an advert, another site — is worth updating anyway.', 'mosmcp-abilities' ),
						(string) $before->post_name,
						$stored
					),
				'context' => 'previous=' . $before->post_name . ' current=' . $stored
					. ' redirect=' . ( $hierarchical ? 'none' : 'kept' ),
			);
		}

		return $warnings;
	}

	/**
	 * Resolves the author for a save: the requested one if the caller may assign it, else the caller.
	 *
	 * Same rules as the editor's author picker: crediting someone else needs the
	 * type's edit_others cap, and the user must be able to write that type.
	 *
	 * @param array<string, mixed> $input     Ability input.
	 * @param string               $post_type Post type slug.
	 * @return int|WP_Error
	 */
	public static function resolve_author( array $input, $post_type ) {
		if ( ! isset( $input['author'] ) ) {
			return get_current_user_id();
		}

		$raw  = $input['author'];
		$type = get_post_type_object( (string) $post_type );
		$user = false;

		// A number is a user ID and anything else a login name, so a login made only of digits needs its ID.
		if ( is_int( $raw ) || ( is_string( $raw ) && ctype_digit( $raw ) ) ) {
			$user = (int) $raw > 0 ? get_userdata( (int) $raw ) : false;
		} elseif ( is_string( $raw ) && '' !== trim( $raw ) ) {
			$user = get_user_by( 'login', trim( $raw ) );
		}

		if ( ! $type ) {
			return new WP_Error( 'invalid_author', __( 'The content type is not registered.', 'mosmcp-abilities' ) );
		}

		// Checked before saying whether the user exists, so a caller who may not assign authors cannot tell which usernames exist.
		$is_self = $user && get_current_user_id() === (int) $user->ID;
		if ( ! $is_self && ! current_user_can( $type->cap->edit_others_posts ) ) {
			return new WP_Error(
				'cannot_assign_author',
				__( 'You do not have permission to credit another user as the author of this content.', 'mosmcp-abilities' )
			);
		}

		if ( ! $user ) {
			return new WP_Error(
				'invalid_author',
				__( 'No user was found with that ID or username. Check the user ID or the exact username.', 'mosmcp-abilities' )
			);
		}

		if ( ! user_can( $user, $type->cap->edit_posts ) ) {
			return new WP_Error(
				'author_cannot_write_type',
				__( 'That user cannot write this type of content, so they cannot be its author. Choose a user whose role can write this type of content.', 'mosmcp-abilities' )
			);
		}

		return (int) $user->ID;
	}

	/**
	 * Refuses fields the post type does not declare support for.
	 *
	 * @param string               $post_type Post type slug.
	 * @param array<string, mixed> $input     Ability input.
	 * @return true|WP_Error
	 */
	public static function unsupported_error( $post_type, array $input ) {
		foreach ( self::FIELD_SUPPORTS as $field => $feature ) {
			if ( ! array_key_exists( $field, $input ) ) {
				continue;
			}
			if ( post_type_supports( $post_type, $feature ) ) {
				continue;
			}

			$type_object = get_post_type_object( $post_type );
			$label       = ( $type_object && isset( $type_object->labels->singular_name ) )
				? (string) $type_object->labels->singular_name
				: (string) $post_type;

			return new WP_Error(
				'field_not_supported',
				sprintf(
					/* translators: 1: field name, 2: post type label, 3: post type feature name */
					__( 'The %2$s type does not support %1$s, so a value written there would be stored but never displayed anywhere. It would need "%3$s" added to the type\'s supported features first.', 'mosmcp-abilities' ),
					$field,
					$label,
					$feature
				)
			);
		}

		return true;
	}
}
