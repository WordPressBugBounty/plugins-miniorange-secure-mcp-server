<?php
/**
 * Admin REST handlers for config import / export.
 *
 * @package Miniorange_Secure_MCP_Server
 */

namespace MoSMCP\Common\Controllers\Import_Export;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use MoSMCP\Common\Controllers\Abstract_Admin_Controller;
use MoSMCP\Common\Services\Import_Export\Config_Migrator;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Class Import_Export_Controller
 */
class Import_Export_Controller extends Abstract_Admin_Controller {

	/**
	 * Catalog + history for the landing page.
	 *
	 * @return WP_REST_Response
	 */
	public static function overview() {
		return new WP_REST_Response(
			array(
				'sections'   => Config_Migrator::catalog(),
				'filename'   => Config_Migrator::suggest_filename(),
				'history'    => Config_Migrator::history(),
				'has_backup' => null !== Config_Migrator::last_backup(),
			),
			200
		);
	}

	/**
	 * Builds an export document.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function export( WP_REST_Request $request ) {
		$body     = $request->get_json_params();
		$sections = ( is_array( $body ) && isset( $body['sections'] ) && is_array( $body['sections'] ) ) ? $body['sections'] : array();

		$payload = Config_Migrator::export( $sections );
		if ( is_wp_error( $payload ) ) {
			return $payload;
		}

		return new WP_REST_Response(
			array(
				'filename' => Config_Migrator::suggest_filename(),
				'payload'  => $payload,
			),
			200
		);
	}

	/**
	 * Previews an uploaded export without applying it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function preview( WP_REST_Request $request ) {
		$body    = $request->get_json_params();
		$payload = self::payload_from_body( $body );
		if ( is_wp_error( $payload ) ) {
			return $payload;
		}

		$only = ( is_array( $body ) && isset( $body['sections'] ) && is_array( $body['sections'] ) ) ? $body['sections'] : null;
		$mode = self::parse_import_mode( $body );
		if ( is_wp_error( $mode ) ) {
			return $mode;
		}
		$preview = Config_Migrator::preview( $payload, $only, $mode );
		if ( is_wp_error( $preview ) ) {
			return $preview;
		}

		return new WP_REST_Response( $preview, 200 );
	}

	/**
	 * Applies an import.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function import( WP_REST_Request $request ) {
		$body    = $request->get_json_params();
		$payload = self::payload_from_body( $body );
		if ( is_wp_error( $payload ) ) {
			return $payload;
		}

		$mode = self::parse_import_mode( $body );
		if ( is_wp_error( $mode ) ) {
			return $mode;
		}

		$options = array(
			'mode'               => $mode,
			'disable_new_agents' => ( is_array( $body ) && array_key_exists( 'disable_new_agents', $body ) )
				? rest_sanitize_boolean( $body['disable_new_agents'] )
				: true,
			'backup'             => ( is_array( $body ) && array_key_exists( 'backup', $body ) )
				? rest_sanitize_boolean( $body['backup'] )
				: true,
			'sections'           => ( is_array( $body ) && isset( $body['sections'] ) && is_array( $body['sections'] ) ) ? $body['sections'] : null,
		);

		$result = Config_Migrator::import( $payload, $options );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response( $result, 200 );
	}

	/**
	 * Restores the last pre-import backup.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function undo() {
		$result = Config_Migrator::undo();
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return new WP_REST_Response( $result, 200 );
	}

	/**
	 * Downloads the stored backup payload.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function backup() {
		$backup = Config_Migrator::last_backup();
		if ( ! $backup ) {
			return new WP_Error( 'mosmcp_ie_no_backup', __( 'No backup is available.', 'miniorange-secure-mcp-server' ), array( 'status' => 404 ) );
		}
		return new WP_REST_Response(
			array(
				'filename' => 'secure-mcp-backup-' . gmdate( 'Y-m-d' ) . '.json',
				'payload'  => $backup,
			),
			200
		);
	}

	/**
	 * Reads the import mode from the request body.
	 *
	 * @param mixed $body Request JSON.
	 * @return 'merge'|'replace'|WP_Error
	 */
	private static function parse_import_mode( $body ) {
		if ( ! is_array( $body ) || ! isset( $body['mode'] ) ) {
			return 'merge';
		}
		if ( ! is_string( $body['mode'] ) ) {
			return new WP_Error(
				'mosmcp_ie_bad_mode',
				__( 'Import mode must be merge or replace.', 'miniorange-secure-mcp-server' ),
				array( 'status' => 400 )
			);
		}
		$mode = $body['mode'];
		if ( 'merge' === $mode || 'replace' === $mode ) {
			return $mode;
		}
		return new WP_Error(
			'mosmcp_ie_bad_mode',
			__( 'Import mode must be merge or replace.', 'miniorange-secure-mcp-server' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Pulls the import document out of the request body.
	 *
	 * @param mixed $body Request JSON.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function payload_from_body( $body ) {
		if ( ! is_array( $body ) || ! isset( $body['payload'] ) || ! is_array( $body['payload'] ) ) {
			return new WP_Error( 'mosmcp_ie_missing_payload', __( 'Upload a Secure MCP Server export file.', 'miniorange-secure-mcp-server' ), array( 'status' => 400 ) );
		}
		return Config_Migrator::scrub_secrets( $body['payload'] );
	}
}
