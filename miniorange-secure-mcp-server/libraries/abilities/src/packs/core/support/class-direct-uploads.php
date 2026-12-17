<?php
/**
 * Direct uploads: the REST endpoint where an AI app that can send HTTP requests
 * itself puts a file's bytes into the media library.
 *
 * @package Mosmcp_Abilities_Library
 */

namespace MoSMCP\Abilities\Packs\Core\Support;

use MoSMCP\Abilities\Config;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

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
 * Class Direct_Uploads
 *
 * A model can't type a file's bytes into a tool call without corrupting them, and a
 * file on the person's computer has no address the site could download. An agent
 * that can run HTTP requests (a terminal, its own code) opens an upload with
 * mosmcp/media-upload-direct-create, then PUTs the bytes here.
 *
 * The token in TOKEN_HEADER is the only credential: it works for one request, for
 * Upload_Requests::DIRECT_MINUTES, on this route only, and acts as the account that
 * opened the upload for that request alone. No session or cookie is made, and the host
 * can refuse an upload its account or AI app has lost the right to since it opened
 * (`{prefix}_direct_upload_allowed`). The bytes
 * go through Media_Uploader's checks like every other upload: the real type from the
 * contents, the site's accepted types and size limit, SVG cleaning.
 */
class Direct_Uploads {

	/**
	 * The header carrying the upload token. Not Authorization: JWT and other auth
	 * plugins take that header over, and a URL would leave the token in server logs.
	 */
	const TOKEN_HEADER = 'X-MO-Upload-Token';

	/**
	 * Registers the route.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_route' ) );
	}

	/**
	 * The REST namespace: the host's prefix.
	 *
	 * @return string
	 */
	public static function rest_namespace() {
		return Config::prefix() . '/v1';
	}

	/**
	 * Registers PUT (and POST, for hosts whose firewall refuses PUT) /uploads/<id>.
	 *
	 * @return void
	 */
	public static function register_route() {
		register_rest_route(
			self::rest_namespace(),
			'/uploads/(?P<id>[a-z0-9]{12})',
			array(
				'methods'             => array( 'PUT', 'POST' ),
				'callback'            => array( __CLASS__, 'receive' ),
				// The upload token is the credential; receive() checks it before anything else.
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Where a direct upload is sent.
	 *
	 * @param string $id Request ID.
	 * @return string
	 */
	public static function url( $id ) {
		return rest_url( self::rest_namespace() . '/uploads/' . $id );
	}

	/**
	 * A ready command that sends the file.
	 *
	 * @param string $url      Upload address.
	 * @param string $token    Upload token.
	 * @param string $filename The file's name, standing in for its path.
	 * @return string
	 */
	public static function curl( $url, $token, $filename ) {
		// Every part is quoted: the filename is sanitized and the token alphanumeric, but the
		// address carries "?" and "&" on plain permalinks.
		return sprintf(
			"curl -sS -X PUT --data-binary @'%s' -H 'Content-Type: application/octet-stream' -H '%s: %s' '%s'",
			str_replace( "'", '', (string) $filename ),
			self::TOKEN_HEADER,
			$token,
			str_replace( "'", '%27', $url )
		);
	}

	/**
	 * Receives a direct upload.
	 *
	 * @param WP_REST_Request $request The upload.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function receive( WP_REST_Request $request ) {
		$started = microtime( true );
		$token   = (string) $request->get_header( 'x_mo_upload_token' );
		$upload  = Upload_Requests::find_direct( (string) $request['id'] );

		// One answer for an unknown upload and a wrong token, so neither can be probed for.
		$not_found = self::refusal(
			'upload_not_found',
			__( 'No upload is open at this address with that token. Open one with mosmcp/media-upload-direct-create.', 'mosmcp-abilities' ),
			404
		);
		if ( null === $upload || '' === $token || ! hash_equals( (string) $upload['token'], wp_hash( $token ) ) ) {
			return $not_found;
		}
		if ( time() > (int) $upload['expires'] ) {
			return self::refusal(
				'upload_expired',
				__( 'This upload has expired. Open a new one with mosmcp/media-upload-direct-create.', 'mosmcp-abilities' ),
				410
			);
		}

		/**
		 * Whether a direct upload may still be used. Return false to refuse it with the
		 * same answer as an unknown upload, for example when its account has been signed
		 * out, its AI app's connection revoked, or the ability turned off for it since it
		 * was opened. Runs before the upload is claimed.
		 *
		 * @param bool                 $allowed Whether it may be used.
		 * @param array<string, mixed> $upload  The upload: user, created, expires, ability, context.
		 */
		if ( true !== apply_filters( Config::prefix() . '_direct_upload_allowed', true, $upload ) ) {
			// The caller gets the plain 404; the host's log says why, since a revoked upload's
			// token being used is what an admin most wants to see.
			self::report(
				$upload,
				new WP_Error( 'upload_revoked', __( 'The upload was refused: since it was opened, its account was signed out, its AI app\'s connection was revoked, or the ability was turned off.', 'mosmcp-abilities' ) ),
				$started
			);
			return $not_found;
		}
		if ( ! Upload_Requests::claim( (string) $upload['id'] ) ) {
			return self::refusal(
				'upload_used',
				__( 'This upload has already been used. Open a new one with mosmcp/media-upload-direct-create.', 'mosmcp-abilities' ),
				409
			);
		}

		// From here the upload is spent, whatever happens, and its outcome is reported.
		$result = self::store( $upload, $request );
		self::report( $upload, $result, $started );

		if ( is_wp_error( $result ) ) {
			return self::refusal( (string) $result->get_error_code(), $result->get_error_message(), self::status_for( $result ) );
		}
		$response = new WP_REST_Response( $result, 201 );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * Adds the request's body to the media library as the account that opened the upload.
	 *
	 * @param array<string, mixed> $upload  The direct upload.
	 * @param WP_REST_Request      $request The upload request.
	 * @return array<string, mixed>|WP_Error As Media_Uploader::from_url().
	 */
	private static function store( array $upload, WP_REST_Request $request ) {
		$user = get_userdata( (int) $upload['user'] );
		if ( ! $user ) {
			return new WP_Error( 'cannot_upload', __( 'The account that opened this upload no longer exists.', 'mosmcp-abilities' ) );
		}
		// Only after the token checked out, and no session or cookie is made. The account stays
		// current for the rest of this request, so later hooks in it (other plugins'
		// rest_post_dispatch and shutdown callbacks) see it too, as they would any signed-in
		// request.
		wp_set_current_user( $user->ID );

		// The REST server has already read the body.
		$body = (string) $request->get_body();
		if ( '' === $body ) {
			return new WP_Error( 'empty_upload', __( 'The request had no file in it. Send the file\'s bytes as the whole request body.', 'mosmcp-abilities' ) );
		}
		$fits = Media_Uploader::check_size( strlen( $body ), Media_Uploader::direct_max_bytes() );
		if ( is_wp_error( $fits ) ) {
			return $fits;
		}

		$fields = isset( $upload['fields'] ) && is_array( $upload['fields'] ) ? $upload['fields'] : array();
		$tmp    = Media_Uploader::temp_file( isset( $fields['filename'] ) ? (string) $fields['filename'] : '' );
		if ( is_wp_error( $tmp ) ) {
			return $tmp;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Writing to a private temp file before wp_handle_sideload() takes over; WP_Filesystem has no temp-file equivalent.
		if ( false === file_put_contents( $tmp, $body ) ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'temp_write_failed', __( 'The upload could not be written to a temporary file.', 'mosmcp-abilities' ) );
		}
		unset( $body );

		$result = Media_Uploader::from_file( $tmp, $fields );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		Upload_Requests::record_direct( (string) $upload['id'], (int) $result['attachment_id'] );
		return $result;
	}

	/**
	 * Tells the host what became of a direct upload: its file arrives outside any tool
	 * call, so the host logs it here (`{prefix}_direct_upload_received`).
	 *
	 * @param array<string, mixed>          $upload  The direct upload.
	 * @param array<string, mixed>|WP_Error $result  What store() returned.
	 * @param float                         $started When the request began.
	 * @return void
	 */
	private static function report( array $upload, $result, $started ) {
		$failed = is_wp_error( $result );
		do_action(
			Config::prefix() . '_direct_upload_received',
			array(
				'ability'       => isset( $upload['ability'] ) ? (string) $upload['ability'] : Config::prefix() . '/media-upload-direct-create',
				'request_id'    => (string) $upload['id'],
				'user_id'       => (int) $upload['user'],
				'status'        => $failed ? 'failed' : 'success',
				'attachment_id' => $failed ? 0 : (int) $result['attachment_id'],
				'bytes'         => $failed ? 0 : (int) $result['filesize'],
				'error_code'    => $failed ? (string) $result->get_error_code() : null,
				'error_message' => $failed ? $result->get_error_message() : null,
				'latency_ms'    => (int) round( ( microtime( true ) - $started ) * 1000 ),
				'context'       => isset( $upload['context'] ) && is_array( $upload['context'] ) ? $upload['context'] : array(),
			)
		);
	}

	/**
	 * The HTTP status for an upload Media_Uploader refused.
	 *
	 * @param WP_Error $error The refusal.
	 * @return int
	 */
	private static function status_for( WP_Error $error ) {
		switch ( $error->get_error_code() ) {
			case 'file_too_large':
				return 413;
			case 'file_type_not_recognised':
			case 'mime_type_not_allowed':
				return 415;
			case 'cannot_upload':
				return 403;
			case 'temp_file_failed':
			case 'temp_write_failed':
			case 'sideload_failed':
				return 500;
			default:
				return 400;
		}
	}

	/**
	 * A JSON refusal: {code, message, data: {status}}.
	 *
	 * @param string $code    Error code.
	 * @param string $message What went wrong and what to do.
	 * @param int    $status  HTTP status.
	 * @return WP_Error
	 */
	private static function refusal( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
