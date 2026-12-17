<?php
/**
 * REST route registration for the connection endpoints.
 *
 * @package Miniorange_Secure_MCP_Server
 */

namespace MoSMCP\Common\Apis\Connections;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use MoSMCP\Common\Controllers\Connections\Connections_Controller;

/**
 * Class Connections_Routes
 *
 * Registers admin-only endpoints under /mosmcp/v1/connections:
 *   GET  /connections/users  — people with a live AI connection
 *   POST /connections/revoke — sign the chosen people's AI apps out, or everyone's
 *                              with `all` (irreversible)
 */
class Connections_Routes {

	/**
	 * Registers the connection routes.
	 *
	 * @return void
	 */
	public static function register() {
		register_rest_route(
			MOSMCP_REST_NAMESPACE,
			'/connections/users',
			array(
				'methods'             => 'GET',
				'callback'            => array( Connections_Controller::class, 'list_users' ),
				'permission_callback' => array( Connections_Controller::class, 'check_permission' ),
			)
		);

		register_rest_route(
			MOSMCP_REST_NAMESPACE,
			'/connections/revoke',
			array(
				'methods'             => 'POST',
				'callback'            => array( Connections_Controller::class, 'revoke' ),
				'permission_callback' => array( Connections_Controller::class, 'check_permission' ),
				'args'                => array(
					'user_ids' => array(
						'type'     => 'array',
						'minItems' => 1,
						'maxItems' => Connections_Controller::MAX_USERS_PER_CALL,
						'items'    => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
					'all'      => array(
						'type' => 'boolean',
					),
				),
			)
		);
	}
}
