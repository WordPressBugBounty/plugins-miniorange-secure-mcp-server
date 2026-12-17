<?php
/**
 * Handles the /connections REST endpoints.
 *
 * @package Miniorange_Secure_MCP_Server
 */

namespace MoSMCP\Common\Controllers\Connections;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use MoSMCP\Common\Controllers\Abstract_Admin_Controller;
use MoSMCP\Common\Repositories\Store;
use MoSMCP\Common\Services\Diagnostics\Test_Token;
use MoSMCP\Common\Services\Logging\Debug_Logger;
use MoSMCP\Common\Services\OAuth\Account_Revocation;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Class Connections_Controller
 *
 * Lets an administrator see who has an AI app connected and sign chosen people's
 * AI apps out, without deleting the plugin (which would also remove the
 * settings, AI Agents and the Activity Log).
 */
class Connections_Controller extends Abstract_Admin_Controller {

	/**
	 * Most people one revoke call takes; the admin app sends larger selections in batches.
	 */
	const MAX_USERS_PER_CALL = 200;

	/**
	 * Lists the people who have a live AI connection, by name.
	 *
	 * @return WP_REST_Response
	 */
	public static function list_users() {
		$rows = Store::connected_users( Test_Token::CLIENT_PREFIX );
		cache_users( wp_list_pluck( $rows, 'user_id' ) );
		$role_names = wp_roles()->get_names();

		$users = array();
		foreach ( $rows as $row ) {
			$user = get_userdata( $row['user_id'] );
			if ( ! $user ) {
				continue;
			}
			// Signed out after their newest token was issued (on any site of the network):
			// what is left here is refused on use, so it is no longer a connection.
			if ( Account_Revocation::is_signed_out( $row['user_id'], $row['last_active'] ) ) {
				continue;
			}
			$roles = array();
			foreach ( (array) $user->roles as $slug ) {
				$roles[] = isset( $role_names[ $slug ] ) ? translate_user_role( $role_names[ $slug ] ) : (string) $slug;
			}
			$users[] = array(
				'user_id'     => $row['user_id'],
				'name'        => '' !== (string) $user->display_name ? (string) $user->display_name : (string) $user->user_login,
				'login'       => (string) $user->user_login,
				'email'       => (string) $user->user_email,
				'roles'       => $roles,
				'connections' => $row['connections'],
				'last_active' => $row['last_active'],
			);
		}

		usort(
			$users,
			static function ( $a, $b ) {
				return strcasecmp( $a['name'], $b['name'] );
			}
		);

		return new WP_REST_Response( $users, 200 );
	}

	/**
	 * Revokes either every connection (`all`) or the chosen people's tokens,
	 * authorization codes and the client registrations only they were using.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function revoke( WP_REST_Request $request ) {
		$all      = true === $request->get_param( 'all' );
		$user_ids = array_values( array_unique( array_map( 'intval', (array) $request->get_param( 'user_ids' ) ) ) );

		// Both at once is a caller bug; guessing would risk revoking everyone.
		if ( $all && null !== $request->get_param( 'user_ids' ) ) {
			return new WP_Error( 'rest_invalid_param', __( 'Choose either everyone or specific people, not both.', 'miniorange-secure-mcp-server' ), array( 'status' => 400 ) );
		}

		if ( ! $all && empty( $user_ids ) ) {
			return new WP_Error( 'rest_missing_callback_param', __( 'Choose who to revoke.', 'miniorange-secure-mcp-server' ), array( 'status' => 400 ) );
		}

		$removed = $all ? Store::revoke_all() : Store::revoke_users( $user_ids );

		if ( false === $removed ) {
			Debug_Logger::error( Debug_Logger::CHANNEL_OAUTH, 'Could not revoke connections. The database delete failed.', array( 'target_user_ids' => $all ? 'all' : $user_ids ) );
			return new WP_Error( 'mosmcp_revoke_failed', __( 'Could not revoke the connections.', 'miniorange-secure-mcp-server' ), array( 'status' => 500 ) );
		}

		// Counts only. Context keys avoid "token", which the Debug Log would mask.
		Debug_Logger::info(
			Debug_Logger::CHANNEL_OAUTH,
			$all ? 'An administrator revoked all connections.' : 'An administrator revoked connections.',
			array(
				'admin_user_id'   => get_current_user_id(),
				'target_user_ids' => $all ? 'all' : $user_ids,
				'clients_count'   => $removed['clients'],
				'codes_count'     => $removed['codes'],
				'access_refresh'  => $removed['tokens'],
			)
		);

		return new WP_REST_Response( array( 'revoked' => $all ? 'all' : count( $user_ids ) ), 200 );
	}
}
