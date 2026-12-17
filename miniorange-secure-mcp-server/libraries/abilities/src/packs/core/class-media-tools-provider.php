<?php
/**
 * Execute logic for image editing, original restore, size regeneration and
 * upload links.
 *
 * @package Mosmcp_Abilities_Library
 */

namespace MoSMCP\Abilities\Packs\Core;

use MoSMCP\Abilities\Config;
use MoSMCP\Abilities\Packs\Core\Support\Direct_Uploads;
use MoSMCP\Abilities\Packs\Core\Support\Image_Edits;
use MoSMCP\Abilities\Packs\Core\Support\Media_Batch;
use MoSMCP\Abilities\Packs\Core\Support\Media_Uploader;
use MoSMCP\Abilities\Packs\Core\Support\Upload_Requests;
use MoSMCP\Abilities\Packs\Site\Site_Support;
use MoSMCP\Abilities\Support\Pagination;
use MoSMCP\Abilities\Support\Post_Visibility;
use WP_Error;
use WP_Query;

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
 * Class Media_Tools_Provider
 */
class Media_Tools_Provider {

	/**
	 * Crops, rotates, flips or resizes an image, into a copy by default.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function edit_image( $input = array() ) {
		$input  = is_array( $input ) ? $input : array();
		$source = Image_Edits::editable( isset( $input['id'] ) ? (int) $input['id'] : 0 );
		if ( is_wp_error( $source ) ) {
			return $source;
		}

		$meta = wp_get_attachment_metadata( $source->ID );
		$plan = Image_Edits::plan( $input, is_array( $meta ) && isset( $meta['width'] ) ? (int) $meta['width'] : 0, is_array( $meta ) && isset( $meta['height'] ) ? (int) $meta['height'] : 0 );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}

		$in_place = ! empty( $input['in_place'] );
		$notes    = array();

		if ( $in_place ) {
			// Undoable, so not core's "cannot be undone" wording.
			if ( ! isset( $input['confirm'] ) || true !== $input['confirm'] ) {
				return Site_Support::error(
					'mosmcp_confirmation_required',
					__( 'Editing in place changes the image itself everywhere WordPress builds it from the media library: featured images, logos, galleries. The original is kept, and mosmcp/media-restore-original puts it back. Tell the person, and call again with confirm set to true once they agree. To leave the original alone, leave out in_place: the edit is then saved as a new media item.', 'mosmcp-abilities' ),
					Site_Support::CAUSE_CONFIRMATION_REQUIRED,
					true
				);
			}
			$edited = Image_Edits::in_place( $source, $plan );
			if ( is_wp_error( $edited ) ) {
				return $edited;
			}
			$id      = (int) $source->ID;
			$notes[] = __( 'Pages that already show this image inside their content keep the version they had, because WordPress writes the image\'s address into the content; featured images, logos and galleries show the edited one. Put the original back with mosmcp/media-restore-original.', 'mosmcp-abilities' );
		} else {
			if ( ! current_user_can( 'upload_files' ) ) {
				return Site_Support::error( 'mosmcp_cannot_upload', __( 'Saving the edit as a new media item needs permission to upload files, which this account does not have.', 'mosmcp-abilities' ), Site_Support::CAUSE_CAPABILITY, false );
			}
			$id = Image_Edits::to_copy( $source, $plan, isset( $input['title'] ) ? (string) $input['title'] : '' );
			if ( is_wp_error( $id ) ) {
				return $id;
			}
			$notes[] = __( 'The edit is a new media item; the original is unchanged and everything that uses it still shows it. Use the new ID where the edited image should appear, for example as a featured image or logo.', 'mosmcp-abilities' );
		}

		$result          = self::describe( $id );
		$result['copy']  = ! $in_place;
		$result['from']  = (int) $source->ID;
		$result['steps'] = $plan['steps'];
		$result['notes'] = $notes;
		return $result;
	}

	/**
	 * Puts back the original of an image edited in place.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function restore_original( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		$id    = isset( $input['id'] ) ? (int) $input['id'] : 0;
		$post  = get_post( $id );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			return Site_Support::error( 'mosmcp_image_not_found', __( 'There is no media item with that ID.', 'mosmcp-abilities' ), Site_Support::CAUSE_NOT_FOUND, false );
		}
		if ( ! Image_Edits::has_original( $id ) ) {
			return Site_Support::error(
				'mosmcp_image_not_edited',
				__( 'This image has not been edited in place (or its original was already put back), so there is nothing to restore. An edited copy is a separate media item; the original was never changed.', 'mosmcp-abilities' ),
				Site_Support::CAUSE_INVALID_INPUT,
				false
			);
		}
		if ( ! isset( $input['confirm'] ) || true !== $input['confirm'] ) {
			return Site_Support::error(
				'mosmcp_confirmation_required',
				__( 'Restoring puts the original back everywhere WordPress builds this image from the media library, dropping the in-place edits made since. Tell the person, and call again with confirm set to true once they agree.', 'mosmcp-abilities' ),
				Site_Support::CAUSE_CONFIRMATION_REQUIRED,
				true
			);
		}

		Image_Edits::load();
		$result = wp_restore_image( $id );
		if ( ! empty( $result->error ) ) {
			return Site_Support::error(
				'mosmcp_image_restore_failed',
				/* translators: %s: WordPress's message. */
				sprintf( __( 'WordPress could not restore the original: %s', 'mosmcp-abilities' ), wp_strip_all_tags( (string) $result->error ) ),
				Site_Support::CAUSE_WP_CORE,
				false
			);
		}

		$out          = self::describe( $id );
		$out['notes'] = array( __( 'The original is back. The edited files stay in the uploads folder, as with WordPress\'s own "Restore original image".', 'mosmcp-abilities' ) );
		return $out;
	}

	/**
	 * Creates missing image sizes, a batch at a time.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function regenerate_sizes( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		if ( ! wp_image_editor_supports( array( 'mime_type' => 'image/jpeg' ) ) && ! wp_image_editor_supports( array( 'mime_type' => 'image/png' ) ) ) {
			return Site_Support::error(
				'mosmcp_no_image_library',
				__( 'This server has no image library (GD or Imagick), so WordPress cannot make image sizes here. The host can enable GD or Imagick, after which this can be run.', 'mosmcp-abilities' ),
				Site_Support::CAUSE_HOST_ENVIRONMENT,
				false
			);
		}

		Image_Edits::load();
		$force = ! empty( $input['force'] );
		$read  = Media_Batch::read( $input, 10, 50 );
		$page  = Media_Batch::next( Media_Batch::IMAGE_TYPES, $read['only'], $read['cursor'], $read['batch'] );

		$done = array();
		foreach ( $page['ids'] as $id ) {
			$id    = (int) $id;
			$entry = array(
				'id'      => $id,
				'title'   => (string) get_the_title( $id ),
				'created' => array(),
				'error'   => '',
			);
			if ( ! current_user_can( 'edit_post', $id ) ) {
				$entry['error'] = __( 'not allowed to edit this item', 'mosmcp-abilities' );
				$done[]         = $entry;
				continue;
			}
			$before = wp_get_attachment_metadata( $id );
			$before = is_array( $before ) && isset( $before['sizes'] ) ? (array) $before['sizes'] : array();

			if ( $force ) {
				$file = wp_get_original_image_path( $id );
				$meta = $file ? wp_generate_attachment_metadata( $id, $file ) : new WP_Error( 'missing', __( 'the file is missing', 'mosmcp-abilities' ) );
				if ( ! is_wp_error( $meta ) && ! empty( $meta ) ) {
					wp_update_attachment_metadata( $id, $meta );
				}
			} else {
				$meta = wp_update_image_subsizes( $id );
			}

			if ( is_wp_error( $meta ) ) {
				$entry['error'] = $meta->get_error_message();
			} else {
				$after_sizes      = is_array( $meta ) && isset( $meta['sizes'] ) ? (array) $meta['sizes'] : array();
				$entry['created'] = $force ? array_keys( $after_sizes ) : array_values( array_diff( array_keys( $after_sizes ), array_keys( $before ) ) );
			}
			$done[] = $entry;
		}

		$left  = $page['left'];
		$notes = array();
		if ( $left > 0 ) {
			/* translators: %d: number of images left. */
			$notes[] = sprintf( _n( '%d more image to go: call again with cursor set to next_cursor.', '%d more images to go: call again with cursor set to next_cursor.', $left, 'mosmcp-abilities' ), $left );
		} else {
			$notes[] = __( 'Every image has been checked.', 'mosmcp-abilities' );
		}
		if ( ! $force ) {
			$notes[] = __( 'Only missing sizes were made; existing ones were left alone. Pass force true to remake every size, for example after changing the size settings.', 'mosmcp-abilities' );
		}

		return array(
			'processed'   => $done,
			'next_cursor' => $page['next_cursor'],
			'remaining'   => $left,
			'done'        => $page['done'],
			'notes'       => $notes,
		);
	}

	/**
	 * Lists images with no alt text.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>
	 */
	public static function list_missing_alt( $input = array() ) {
		$input    = is_array( $input ) ? $input : array();
		$per_page = isset( $input['per_page'] ) ? max( 1, min( Pagination::MAX_PER_PAGE, absint( $input['per_page'] ) ) ) : 20;
		$offset   = isset( $input['offset'] ) ? absint( $input['offset'] ) : 0;

		$query = new WP_Query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => 'image',
				'posts_per_page' => $per_page,
				'offset'         => $offset,
				'orderby'        => 'date',
				'order'          => 'DESC',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Alt text lives only in post meta; paged.
				'meta_query'     => array(
					'relation' => 'OR',
					array(
						'key'     => '_wp_attachment_image_alt',
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'   => '_wp_attachment_image_alt',
						'value' => '',
					),
				),
			)
		);

		$items = array();
		foreach ( $query->posts as $att ) {
			// The parent's title only for someone who may read it.
			$parent  = $att->post_parent && Post_Visibility::can_read( (int) $att->post_parent ) ? get_post( $att->post_parent ) : null;
			$items[] = array(
				'id'                => (int) $att->ID,
				'title'             => (string) get_the_title( $att ),
				'filename'          => wp_basename( (string) get_attached_file( $att->ID ) ),
				'caption'           => (string) $att->post_excerpt,
				'url'               => (string) wp_get_attachment_url( $att->ID ),
				'attached_to_id'    => (int) $att->post_parent,
				'attached_to_title' => $parent ? (string) get_the_title( $parent ) : '',
				'edit_url'          => (string) get_edit_post_link( $att->ID, 'raw' ),
			);
		}

		$total = (int) $query->found_posts;
		$notes = array();
		if ( 0 === $total ) {
			$notes[] = __( 'Every image has alt text.', 'mosmcp-abilities' );
		} else {
			$notes[] = __( 'Write alt text that says what the image shows and why it is there, using its title, caption and the page it is attached to. Set it with mosmcp/media-update-alt-text, or for many images at once with mosmcp/media-bulk-update-alt-text where available. Purely decorative images can keep an empty alt text.', 'mosmcp-abilities' );
		}

		return array(
			'showing' => count( $items ),
			'total'   => $total,
			'items'   => $items,
			'notes'   => $notes,
		);
	}

	/**
	 * Reports which image sizes and files each image is missing, a batch at a time.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>
	 */
	public static function audit_sizes( $input = array() ) {
		$input    = is_array( $input ) ? $input : array();
		$read     = Media_Batch::read( $input, 50, 200 );
		$page     = Media_Batch::next( Media_Batch::IMAGE_TYPES, $read['only'], $read['cursor'], $read['batch'] );
		$sizes    = wp_get_registered_image_subsizes();
		$problems = array();

		// wp_get_missing_image_subsizes() is in wp-admin/includes/image.php, absent in API requests.
		Image_Edits::load();
		foreach ( $page['ids'] as $id ) {
			$file = (string) get_attached_file( $id );
			$meta = wp_get_attachment_metadata( $id );
			$meta = is_array( $meta ) ? $meta : array();
			$w    = isset( $meta['width'] ) ? (int) $meta['width'] : 0;
			$h    = isset( $meta['height'] ) ? (int) $meta['height'] : 0;
			$have = isset( $meta['sizes'] ) && is_array( $meta['sizes'] ) ? $meta['sizes'] : array();

			// Core's own test, the one media-regenerate-sizes acts on: it measures scaled
			// uploads against their original and honours the wp_get_missing_image_subsizes filter.
			$missing = $w > 0 && $h > 0 ? array_map( 'strval', array_keys( (array) wp_get_missing_image_subsizes( $id ) ) ) : array();

			$missing_files = array();
			$dir           = '' !== $file ? dirname( $file ) : '';
			foreach ( $have as $name => $size ) {
				if ( '' !== $dir && ! empty( $size['file'] ) && ! file_exists( $dir . '/' . $size['file'] ) ) {
					$missing_files[] = (string) $name;
				}
			}

			$file_missing = '' === $file || ! file_exists( $file );
			$no_meta      = 0 === $w || 0 === $h;
			if ( empty( $missing ) && empty( $missing_files ) && ! $file_missing && ! $no_meta ) {
				continue;
			}

			$problems[] = array(
				'id'            => (int) $id,
				'title'         => (string) get_the_title( $id ),
				'width'         => $w,
				'height'        => $h,
				'missing_sizes' => $missing,
				'missing_files' => $missing_files,
				'file_missing'  => $file_missing,
				'no_metadata'   => $no_meta,
			);
		}

		$notes = array( Media_Batch::progress_note( $page['left'] ) );
		if ( ! empty( $problems ) ) {
			$notes[] = __( 'Make missing sizes with mosmcp/media-regenerate-sizes, passing these IDs. For images with missing_files or no_metadata, pass force true so every size is made again. An image whose own file is missing cannot be repaired here: upload it again.', 'mosmcp-abilities' );
		}

		return array(
			'checked'     => count( $page['ids'] ),
			'images'      => $problems,
			'sizes'       => array_keys( $sizes ),
			'next_cursor' => $page['next_cursor'],
			'remaining'   => $page['left'],
			'done'        => $page['done'],
			'notes'       => $notes,
		);
	}

	/**
	 * Makes an upload link for the person.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>
	 */
	public static function upload_link_create( $input = array() ) {
		$input   = is_array( $input ) ? $input : array();
		$created = Upload_Requests::create(
			isset( $input['purpose'] ) ? (string) $input['purpose'] : '',
			isset( $input['accept'] ) ? (string) $input['accept'] : 'image',
			isset( $input['max_files'] ) ? (int) $input['max_files'] : 1,
			isset( $input['expires_in_hours'] ) ? (int) $input['expires_in_hours'] : 24
		);
		$request = $created['request'];

		return array(
			'request_id' => (string) $request['id'],
			'url'        => $created['url'],
			'expires'    => gmdate( 'Y-m-d H:i:s', (int) $request['expires'] ) . ' UTC',
			'accept'     => (string) $request['accept'],
			'max_files'  => (int) $request['max_files'],
			'notes'      => array(
				__( 'Give the person this link. They open it in a browser where they are signed in to this site (it asks them to sign in otherwise), choose the file and upload it. Only this account can use it.', 'mosmcp-abilities' ),
				__( 'When they say it is done, call mosmcp/media-upload-link-status with request_id to get the new media IDs.', 'mosmcp-abilities' ),
			),
		);
	}

	/**
	 * Reports what was uploaded through a link.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function upload_link_status( $input = array() ) {
		$input  = is_array( $input ) ? $input : array();
		$status = Upload_Requests::status( isset( $input['request_id'] ) ? (string) $input['request_id'] : '' );
		if ( is_wp_error( $status ) ) {
			return $status;
		}

		$notes = array();
		if ( 'waiting' === $status['status'] ) {
			$notes[] = __( 'Nothing has been uploaded yet. Ask the person whether they opened the link, and check again once they say it is done.', 'mosmcp-abilities' );
		} elseif ( 'expired' === $status['status'] ) {
			$notes[] = __( 'The link expired before anything was uploaded. Make a new one with mosmcp/media-upload-link-create.', 'mosmcp-abilities' );
		} elseif ( 'used' === $status['status'] ) {
			$notes[] = __( 'A file was sent to this direct upload but refused; the reply to that upload said why. Fix the cause and open a new one with mosmcp/media-upload-direct-create.', 'mosmcp-abilities' );
		} else {
			$notes[] = __( 'Use these media IDs with other abilities, for example mosmcp/site-set-logo or a featured image.', 'mosmcp-abilities' );
		}
		$status['notes'] = $notes;

		return $status;
	}

	/**
	 * Opens a direct upload: a one-time address the agent PUTs the file's bytes to
	 * (Direct_Uploads). Whatever can be refused before the bytes arrive is refused here.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function upload_direct_create( $input = array() ) {
		$input    = is_array( $input ) ? $input : array();
		$prepared = Media_Uploader::prepare_upload( $input );
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}

		if ( Upload_Requests::open_direct( get_current_user_id() ) >= Upload_Requests::DIRECT_OPEN ) {
			return Site_Support::error(
				'mosmcp_too_many_uploads_open',
				sprintf(
					/* translators: 1: number of uploads, 2: minutes an upload stays open. */
					__( 'This account already has %1$d direct uploads open. Send files to those, or let them expire (each lasts %2$d minutes), before opening more.', 'mosmcp-abilities' ),
					Upload_Requests::DIRECT_OPEN,
					Upload_Requests::DIRECT_MINUTES
				),
				Site_Support::CAUSE_CONFLICT,
				true
			);
		}

		$fields  = array_intersect_key(
			$prepared['input'],
			array_flip( array( 'filename', 'title', 'alt_text', 'caption', 'description', 'attach_to_post_id' ) )
		);
		$context = apply_filters( Config::prefix() . '_direct_upload_context', array() );
		$created = Upload_Requests::create_direct( $fields, is_array( $context ) ? $context : array() );
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		$request = $created['request'];
		$url     = Direct_Uploads::url( (string) $request['id'] );

		return array(
			'request_id' => (string) $request['id'],
			'upload_url' => $url,
			'method'     => 'PUT',
			'headers'    => array(
				'Content-Type'               => 'application/octet-stream',
				Direct_Uploads::TOKEN_HEADER => $created['token'],
			),
			'max_bytes'  => (int) $prepared['max_bytes'],
			'expires'    => gmdate( 'Y-m-d H:i:s', (int) $request['expires'] ) . ' UTC',
			'curl'       => Direct_Uploads::curl( $url, $created['token'], (string) $fields['filename'] ),
			'warnings'   => $prepared['warnings'],
			'notes'      => array(
				__( 'Send the file\'s bytes as the whole request body, with these headers, before it expires. The reply is the new media item: pass its attachment_id to other abilities, for example to set a featured image.', 'mosmcp-abilities' ),
				__( 'It takes one file, once. If the upload is refused, fix the cause and open a new one.', 'mosmcp-abilities' ),
				__( 'If you cannot send HTTP requests yourself, use mosmcp/media-upload-link-create instead, so the person uploads the file.', 'mosmcp-abilities' ),
			),
		);
	}

	/**
	 * An image for output.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string, mixed>
	 */
	private static function describe( $id ) {
		$meta = wp_get_attachment_metadata( $id );
		return array(
			'id'       => (int) $id,
			'title'    => (string) get_the_title( $id ),
			'url'      => (string) wp_get_attachment_url( $id ),
			'filename' => wp_basename( (string) get_attached_file( $id ) ),
			'width'    => is_array( $meta ) && isset( $meta['width'] ) ? (int) $meta['width'] : 0,
			'height'   => is_array( $meta ) && isset( $meta['height'] ) ? (int) $meta['height'] : 0,
			'edit_url' => (string) get_edit_post_link( $id, 'raw' ),
		);
	}
}
