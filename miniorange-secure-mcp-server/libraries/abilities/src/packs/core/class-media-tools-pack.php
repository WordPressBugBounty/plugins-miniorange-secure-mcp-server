<?php
/**
 * Media tools ability pack: edit images, put an original back, check and make
 * missing image sizes, find images without alt text, and let the person upload
 * a file their AI asked for.
 *
 * @package Mosmcp_Abilities_Library
 */

namespace MoSMCP\Abilities\Packs\Core;

use MoSMCP\Abilities\Ability;
use MoSMCP\Abilities\Ability_Pack;
use MoSMCP\Abilities\Packs\Core\Support\Core_Schema as Schema;
use MoSMCP\Abilities\Packs\Core\Support\Direct_Uploads;
use MoSMCP\Abilities\Packs\Site\Site_Support;
use MoSMCP\Abilities\Support\Image_Geometry;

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
 * Class Media_Tools_Pack
 *
 * Shares the Media category with Media_Pack.
 */
class Media_Tools_Pack extends Ability_Pack {

	/**
	 * Ability category: the media library's.
	 *
	 * @return array Category definition.
	 */
	public function category() {
		return ( new Media_Pack() )->category();
	}

	/**
	 * The abilities.
	 *
	 * @return Ability[]
	 */
	public function abilities() {
		return array(
			$this->edit_image(),
			$this->restore_original(),
			$this->regenerate_sizes(),
			$this->audit_sizes(),
			$this->list_missing_alt(),
			$this->upload_link_create(),
			$this->upload_link_status(),
			$this->upload_direct_create(),
		);
	}

	/**
	 * Defines mosmcp/media-audit-sizes.
	 *
	 * @return Ability
	 */
	private function audit_sizes() {
		return new Ability(
			'mosmcp/media-audit-sizes',
			array(
				'label'         => __( 'Check Image Sizes', 'mosmcp-abilities' ),
				'description'   => __( 'Checks which image sizes (thumbnail, medium, large and any the theme adds) each image is missing, and which size files are gone from the server, without changing anything. Lists only images with a problem. Works through the media library a batch at a time: call again with next_cursor until done is true. Fix what it finds with mosmcp/media-regenerate-sizes. Read-only. Also known as: missing thumbnails, broken thumbnails, thumbnail check.', 'mosmcp-abilities' ),
				'category'      => Media_Pack::CATEGORY,
				'capability'    => 'upload_files',
				'annotations'   => Site_Support::annotations( true, false, true, false ),
				'execute'       => array( Media_Tools_Provider::class, 'audit_sizes' ),
				'input_schema'  => Schema::object(
					array(
						'ids'    => Schema::arr( Schema::int(), __( 'Only these images; all images when left out.', 'mosmcp-abilities' ) ),
						'batch'  => Schema::int(
							__( 'Images per call.', 'mosmcp-abilities' ),
							array(
								'minimum' => 1,
								'maximum' => 200,
								'default' => 50,
							)
						),
						'cursor' => Schema::int( __( 'next_cursor from the previous call; 0 to start.', 'mosmcp-abilities' ), array( 'minimum' => 0 ) ),
					)
				),
				'output_schema' => Schema::object(
					array(
						'checked'     => Schema::int( __( 'Images checked in this call.', 'mosmcp-abilities' ) ),
						'images'      => Schema::arr(
							Schema::object(
								array(
									'id'            => Schema::int(),
									'title'         => Schema::str(),
									'width'         => Schema::int(),
									'height'        => Schema::int(),
									'missing_sizes' => Schema::arr( Schema::str(), __( 'Sizes WordPress would make for this image but has not.', 'mosmcp-abilities' ) ),
									'missing_files' => Schema::arr( Schema::str(), __( 'Sizes recorded for the image whose file is gone.', 'mosmcp-abilities' ) ),
									'file_missing'  => Schema::boolean( __( 'The image\'s own file is gone from the server.', 'mosmcp-abilities' ) ),
									'no_metadata'   => Schema::boolean( __( 'WordPress has no record of the image\'s dimensions.', 'mosmcp-abilities' ) ),
								)
							)
						),
						'sizes'       => Schema::arr( Schema::str(), __( 'The image sizes registered on this site.', 'mosmcp-abilities' ) ),
						'next_cursor' => Schema::int(),
						'remaining'   => Schema::int(),
						'done'        => Schema::boolean(),
						'notes'       => Schema::arr( Schema::str() ),
					),
					array( 'checked', 'images', 'done' )
				),
			)
		);
	}

	/**
	 * Defines mosmcp/media-list-missing-alt.
	 *
	 * @return Ability
	 */
	private function list_missing_alt() {
		return new Ability(
			'mosmcp/media-list-missing-alt',
			array(
				'label'         => __( 'List Images Missing Alt Text', 'mosmcp-abilities' ),
				'description'   => __( 'Lists images in the media library with no alt text, newest first, with the title, caption and page each is attached to so suitable alt text can be written. Returns at most per_page items (default 20) plus the total. Read-only. Also known as: accessibility check, images without alt, alt text audit.', 'mosmcp-abilities' ),
				'category'      => Media_Pack::CATEGORY,
				'capability'    => 'upload_files',
				'annotations'   => Site_Support::annotations( true, false, true, false ),
				'execute'       => array( Media_Tools_Provider::class, 'list_missing_alt' ),
				'input_schema'  => Schema::object( Schema::pagination_props( __( 'images', 'mosmcp-abilities' ) ) ),
				'output_schema' => Schema::object(
					array(
						'showing' => Schema::int(),
						'total'   => Schema::int(),
						'items'   => Schema::arr(
							Schema::object(
								array(
									'id'                => Schema::int(),
									'title'             => Schema::str(),
									'filename'          => Schema::str(),
									'caption'           => Schema::str(),
									'url'               => Schema::str(),
									'attached_to_id'    => Schema::int(),
									'attached_to_title' => Schema::str(),
									'edit_url'          => Schema::str(),
								),
								array( 'id', 'title', 'url' )
							)
						),
						'notes'   => Schema::arr( Schema::str() ),
					),
					array( 'showing', 'total', 'items' )
				),
			)
		);
	}

	/**
	 * Defines mosmcp/media-edit-image.
	 *
	 * @return Ability
	 */
	private function edit_image() {
		return new Ability(
			'mosmcp/media-edit-image',
			array(
				'label'         => __( 'Edit Image', 'mosmcp-abilities' ),
				'description'   => __( 'Crops, rotates, flips or resizes an image, the way Media > Edit Image does. Crop by shape — aspect_ratio such as "16:9" or "1:1" plus focus, the part to keep ("top", "left", "center" and so on), which needs no pixel coordinates — or by an exact crop_box in pixels. The result is saved as a new media item and the original is untouched, unless in_place is set: then the image itself changes, its original is kept, and mosmcp/media-restore-original puts it back. Order: rotate, flip, crop, then resize; images are never enlarged. Also known as: crop photo, rotate picture, resize image, make square, banner crop.', 'mosmcp-abilities' ),
				'category'      => Media_Pack::CATEGORY,
				'capability'    => 'edit_post',
				'cap_args'      => self::id_args(),
				'annotations'   => Site_Support::annotations( false, false, false, false ),
				'execute'       => array( Media_Tools_Provider::class, 'edit_image' ),
				'input_schema'  => Schema::object(
					array(
						'id'           => Schema::int( __( 'The image to edit.', 'mosmcp-abilities' ), array( 'minimum' => 1 ) ),
						'aspect_ratio' => Schema::str( __( 'Crop to this shape: "16:9", "4:3", "3:2", "1:1", "9:16" or "square". The largest such box is kept.', 'mosmcp-abilities' ) ),
						'focus'        => Schema::str(
							__( 'With aspect_ratio: which part of the image to keep.', 'mosmcp-abilities' ),
							array(
								'enum'    => array_keys( Image_Geometry::FOCUS ),
								'default' => 'center',
							)
						),
						'crop_box'     => Schema::object(
							array(
								'x'      => Schema::int( '', array( 'minimum' => 0 ) ),
								'y'      => Schema::int( '', array( 'minimum' => 0 ) ),
								'width'  => Schema::int( '', array( 'minimum' => 1 ) ),
								'height' => Schema::int( '', array( 'minimum' => 1 ) ),
							),
							array( 'x', 'y', 'width', 'height' )
						),
						'rotate'       => Schema::int(
							__( 'Degrees clockwise: 90, 180 or 270.', 'mosmcp-abilities' ),
							array( 'enum' => array( 90, 180, 270 ) )
						),
						'flip'         => Schema::str(
							__( '"horizontal" mirrors left to right, "vertical" turns upside down.', 'mosmcp-abilities' ),
							array( 'enum' => array( 'horizontal', 'vertical', 'both' ) )
						),
						'width'        => Schema::int( __( 'Resize to at most this width, keeping the proportions.', 'mosmcp-abilities' ), array( 'minimum' => 1 ) ),
						'height'       => Schema::int( __( 'Resize to at most this height, keeping the proportions.', 'mosmcp-abilities' ), array( 'minimum' => 1 ) ),
						'in_place'     => Schema::boolean( __( 'Change the image itself instead of saving a new media item. Needs confirm.', 'mosmcp-abilities' ) ),
						'confirm'      => Schema::boolean( __( 'With in_place: true once the person has agreed.', 'mosmcp-abilities' ) ),
						'title'        => Schema::str( __( 'Title for the new media item. Defaults to the original\'s, marked "(edited)".', 'mosmcp-abilities' ) ),
					),
					array( 'id' )
				),
				'output_schema' => Schema::object(
					array_merge(
						self::image_props(),
						array(
							'copy'  => Schema::boolean( __( 'True when the result is a new media item.', 'mosmcp-abilities' ) ),
							'from'  => Schema::int( __( 'The image it was made from.', 'mosmcp-abilities' ) ),
							'steps' => Schema::arr( Schema::str() ),
							'notes' => Schema::arr( Schema::str() ),
						)
					),
					array( 'id', 'url' )
				),
			)
		);
	}

	/**
	 * Defines mosmcp/media-restore-original.
	 *
	 * @return Ability
	 */
	private function restore_original() {
		return new Ability(
			'mosmcp/media-restore-original',
			array(
				'label'         => __( 'Restore Original Image', 'mosmcp-abilities' ),
				'description'   => __( 'Puts back the original of an image that was edited in place, by mosmcp/media-edit-image with in_place or in Media > Edit Image — the same as WordPress\'s "Restore original image". Needs confirm. Also known as: undo image edit, revert crop.', 'mosmcp-abilities' ),
				'category'      => Media_Pack::CATEGORY,
				'capability'    => 'edit_post',
				'cap_args'      => self::id_args(),
				'annotations'   => Site_Support::annotations( false, false, true, false ),
				'execute'       => array( Media_Tools_Provider::class, 'restore_original' ),
				'input_schema'  => Schema::object(
					array(
						'id'      => Schema::int( __( 'The image.', 'mosmcp-abilities' ), array( 'minimum' => 1 ) ),
						'confirm' => Schema::boolean( __( 'True once the person has agreed.', 'mosmcp-abilities' ) ),
					),
					array( 'id' )
				),
				'output_schema' => Schema::object(
					array_merge(
						self::image_props(),
						array( 'notes' => Schema::arr( Schema::str() ) )
					),
					array( 'id', 'url' )
				),
			)
		);
	}

	/**
	 * Defines mosmcp/media-regenerate-sizes.
	 *
	 * @return Ability
	 */
	private function regenerate_sizes() {
		return new Ability(
			'mosmcp/media-regenerate-sizes',
			array(
				'label'         => __( 'Regenerate Image Sizes', 'mosmcp-abilities' ),
				'description'   => __( 'Makes the image sizes WordPress and the theme use (thumbnails, medium, large and any the theme adds) for images that are missing them — after a theme change adds new sizes, for example. Works through the media library a batch at a time: call again with next_cursor until done is true. Only missing sizes are made unless force is set. Also known as: regenerate thumbnails, rebuild image sizes.', 'mosmcp-abilities' ),
				'category'      => Media_Pack::CATEGORY,
				'capability'    => 'upload_files',
				'annotations'   => Site_Support::annotations( false, false, true, false ),
				'execute'       => array( Media_Tools_Provider::class, 'regenerate_sizes' ),
				'input_schema'  => Schema::object(
					array(
						'ids'    => Schema::arr( Schema::int(), __( 'Only these images; all images when left out.', 'mosmcp-abilities' ) ),
						'force'  => Schema::boolean( __( 'Remake every size, not only missing ones.', 'mosmcp-abilities' ) ),
						'batch'  => Schema::int(
							__( 'Images per call.', 'mosmcp-abilities' ),
							array(
								'minimum' => 1,
								'maximum' => 50,
								'default' => 10,
							)
						),
						'cursor' => Schema::int( __( 'next_cursor from the previous call; 0 to start.', 'mosmcp-abilities' ), array( 'minimum' => 0 ) ),
					)
				),
				'output_schema' => Schema::object(
					array(
						'processed'   => Schema::arr(
							Schema::object(
								array(
									'id'      => Schema::int(),
									'title'   => Schema::str(),
									'created' => Schema::arr( Schema::str(), __( 'Sizes made.', 'mosmcp-abilities' ) ),
									'error'   => Schema::str(),
								)
							)
						),
						'next_cursor' => Schema::int(),
						'remaining'   => Schema::int(),
						'done'        => Schema::boolean(),
						'notes'       => Schema::arr( Schema::str() ),
					),
					array( 'processed', 'done' )
				),
			)
		);
	}

	/**
	 * Defines mosmcp/media-upload-link-create.
	 *
	 * @return Ability
	 */
	private function upload_link_create() {
		return new Ability(
			'mosmcp/media-upload-link-create',
			array(
				'label'         => __( 'Create Upload Link', 'mosmcp-abilities' ),
				'description'   => __( 'Makes a link the person opens to upload a file you need — a logo, a photo, a PDF — straight into this site\'s media library. A file attached to the chat cannot reach the site, so this is how to get one. The page is in wp-admin behind their normal sign-in, works only for this account, and takes only what you allow. Then call mosmcp/media-upload-link-status for the new media IDs. If you hold the file yourself and can send HTTP requests (from a terminal or your own code), mosmcp/media-upload-direct-create takes it without the person. Also known as: send me the file, upload from my computer, attach an image.', 'mosmcp-abilities' ),
				'category'      => Media_Pack::CATEGORY,
				'capability'    => 'upload_files',
				'annotations'   => Site_Support::annotations( false, false, false, false ),
				'execute'       => array( Media_Tools_Provider::class, 'upload_link_create' ),
				'input_schema'  => Schema::object(
					array(
						'purpose'          => Schema::str( __( 'What to upload, shown on the page, for example "Your logo (PNG or SVG)".', 'mosmcp-abilities' ) ),
						'accept'           => Schema::str(
							__( '"image" for images only, or "any" for any file this site accepts.', 'mosmcp-abilities' ),
							array(
								'enum'    => array( 'image', 'any' ),
								'default' => 'image',
							)
						),
						'max_files'        => Schema::int(
							'',
							array(
								'minimum' => 1,
								'maximum' => 20,
								'default' => 1,
							)
						),
						'expires_in_hours' => Schema::int(
							'',
							array(
								'minimum' => 1,
								'maximum' => 72,
								'default' => 24,
							)
						),
					)
				),
				'output_schema' => Schema::object(
					array(
						'request_id' => Schema::str( __( 'Pass to mosmcp/media-upload-link-status.', 'mosmcp-abilities' ) ),
						'url'        => Schema::str( __( 'The link to give the person.', 'mosmcp-abilities' ) ),
						'expires'    => Schema::str(),
						'accept'     => Schema::str(),
						'max_files'  => Schema::int(),
						'notes'      => Schema::arr( Schema::str() ),
					),
					array( 'request_id', 'url' )
				),
			)
		);
	}

	/**
	 * Defines mosmcp/media-upload-link-status.
	 *
	 * @return Ability
	 */
	private function upload_link_status() {
		return new Ability(
			'mosmcp/media-upload-link-status',
			array(
				'label'         => __( 'Check Upload Link', 'mosmcp-abilities' ),
				'description'   => __( 'Says whether the person has uploaded through a link from mosmcp/media-upload-link-create, or whether a file reached an upload opened with mosmcp/media-upload-direct-create, and returns each new media item\'s ID, address and size. Read-only.', 'mosmcp-abilities' ),
				'category'      => Media_Pack::CATEGORY,
				'capability'    => 'upload_files',
				'annotations'   => Site_Support::annotations( true, false, true, false ),
				'execute'       => array( Media_Tools_Provider::class, 'upload_link_status' ),
				'input_schema'  => Schema::object(
					array(
						'request_id' => Schema::str( __( 'From mosmcp/media-upload-link-create or mosmcp/media-upload-direct-create.', 'mosmcp-abilities' ) ),
					),
					array( 'request_id' )
				),
				'output_schema' => Schema::object(
					array(
						'request_id' => Schema::str(),
						'status'     => Schema::str( __( '"waiting", "uploaded" or "expired"; "used" for a direct upload that was sent but refused.', 'mosmcp-abilities' ) ),
						'purpose'    => Schema::str(),
						'expires'    => Schema::str(),
						'files'      => Schema::arr(
							Schema::object(
								array(
									'id'        => Schema::int(),
									'title'     => Schema::str(),
									'url'       => Schema::str(),
									'filename'  => Schema::str(),
									'mime_type' => Schema::str(),
									'width'     => Schema::int(),
									'height'    => Schema::int(),
								)
							)
						),
						'notes'      => Schema::arr( Schema::str() ),
					),
					array( 'request_id', 'status' )
				),
			)
		);
	}

	/**
	 * Defines mosmcp/media-upload-direct-create.
	 *
	 * @return Ability
	 */
	private function upload_direct_create() {
		return new Ability(
			'mosmcp/media-upload-direct-create',
			array(
				'label'         => __( 'Open a Direct Upload', 'mosmcp-abilities' ),
				'description'   => __( 'Opens a one-time address where you send a file you hold — one in your workspace, or one your code made — straight into this site\'s media library with an HTTP PUT. Use it only if you can send HTTP requests yourself, for example from a terminal; for a file already on the web use mosmcp/media-upload-from-url, and to have the person upload it use mosmcp/media-upload-link-create. Returns upload_url, the headers to send and a ready curl command; the reply to the upload is the new media item, as mosmcp/media-upload-from-url returns it. The address takes one file, for 30 minutes, for this account only, and only types this site accepts within its upload limit. Also known as: upload a local file, upload with curl, send the file\'s bytes.', 'mosmcp-abilities' ),
				'category'      => Media_Pack::CATEGORY,
				'capability'    => 'upload_files',
				// Opening it is what lets a file in, so it counts as a write (approvals hold it).
				'annotations'   => Site_Support::annotations( false, false, false, false ),
				'execute'       => array( Media_Tools_Provider::class, 'upload_direct_create' ),
				'input_schema'  => Schema::object(
					array_merge(
						array(
							'filename' => Schema::str( __( 'Name to save the file as, with its extension, e.g. "blue-lighthouse.png". The extension must be a type this site accepts; the contents are checked when the file arrives.', 'mosmcp-abilities' ) ),
							'size'     => Schema::int(
								__( 'The file\'s size in bytes, if you know it, so a file over the site\'s upload limit is refused now rather than after sending.', 'mosmcp-abilities' ),
								array( 'minimum' => 1 )
							),
						),
						Media_Pack::upload_common_props()
					),
					array( 'filename' )
				),
				'output_schema' => Schema::object(
					array(
						'request_id' => Schema::str( __( 'Pass to mosmcp/media-upload-link-status to check on it later.', 'mosmcp-abilities' ) ),
						'upload_url' => Schema::str( __( 'Where to send the file.', 'mosmcp-abilities' ) ),
						'method'     => Schema::str( __( '"PUT". POST works too, where a firewall refuses PUT.', 'mosmcp-abilities' ) ),
						'headers'    => Schema::object(
							array(
								'Content-Type' => Schema::str(),
								Direct_Uploads::TOKEN_HEADER => Schema::str(),
							)
						),
						'max_bytes'  => Schema::int( __( 'Largest file this site takes.', 'mosmcp-abilities' ) ),
						'expires'    => Schema::str(),
						'curl'       => Schema::str( __( 'A ready command; put the file\'s path after the @.', 'mosmcp-abilities' ) ),
						'warnings'   => Schema::warnings(),
						'notes'      => Schema::arr( Schema::str() ),
					),
					array( 'request_id', 'upload_url', 'method', 'headers' )
				),
			)
		);
	}

	/**
	 * Output properties describing an image.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function image_props() {
		return array(
			'id'       => Schema::int(),
			'title'    => Schema::str(),
			'url'      => Schema::str(),
			'filename' => Schema::str(),
			'width'    => Schema::int(),
			'height'   => Schema::int(),
			'edit_url' => Schema::str(),
		);
	}

	/**
	 * Resolves the media ID from input for object-level capability checks.
	 *
	 * @return callable
	 */
	private static function id_args() {
		return static function ( $input ) {
			return array( isset( $input['id'] ) ? absint( $input['id'] ) : 0 );
		};
	}
}
