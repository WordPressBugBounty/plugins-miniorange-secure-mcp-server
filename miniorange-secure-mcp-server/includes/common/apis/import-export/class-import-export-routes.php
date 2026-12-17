<?php
/**
 * REST routes for config import / export.
 *
 * @package Miniorange_Secure_MCP_Server
 */

namespace MoSMCP\Common\Apis\Import_Export;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use MoSMCP\Common\Controllers\Import_Export\Import_Export_Controller;

/**
 * Class Import_Export_Routes
 *
 * Admin-only endpoints under /mosmcp/v1/import-export.
 */
class Import_Export_Routes {

	/**
	 * Registers routes.
	 *
	 * @return void
	 */
	public static function register() {
		register_rest_route(
			MOSMCP_REST_NAMESPACE,
			'/import-export',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( Import_Export_Controller::class, 'overview' ),
					'permission_callback' => array( Import_Export_Controller::class, 'check_permission' ),
				),
			)
		);

		register_rest_route(
			MOSMCP_REST_NAMESPACE,
			'/import-export/export',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( Import_Export_Controller::class, 'export' ),
					'permission_callback' => array( Import_Export_Controller::class, 'check_permission' ),
				),
			)
		);

		register_rest_route(
			MOSMCP_REST_NAMESPACE,
			'/import-export/preview',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( Import_Export_Controller::class, 'preview' ),
					'permission_callback' => array( Import_Export_Controller::class, 'check_permission' ),
				),
			)
		);

		register_rest_route(
			MOSMCP_REST_NAMESPACE,
			'/import-export/import',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( Import_Export_Controller::class, 'import' ),
					'permission_callback' => array( Import_Export_Controller::class, 'check_permission' ),
				),
			)
		);

		register_rest_route(
			MOSMCP_REST_NAMESPACE,
			'/import-export/undo',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( Import_Export_Controller::class, 'undo' ),
					'permission_callback' => array( Import_Export_Controller::class, 'check_permission' ),
				),
			)
		);

		register_rest_route(
			MOSMCP_REST_NAMESPACE,
			'/import-export/backup',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( Import_Export_Controller::class, 'backup' ),
					'permission_callback' => array( Import_Export_Controller::class, 'check_permission' ),
				),
			)
		);
	}
}
