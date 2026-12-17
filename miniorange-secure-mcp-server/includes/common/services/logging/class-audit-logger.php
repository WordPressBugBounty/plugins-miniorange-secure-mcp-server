<?php
/**
 * Logging service: records MCP tool-call events to the audit log table.
 *
 * @package Miniorange_Secure_MCP_Server
 */

namespace MoSMCP\Common\Services\Logging;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use MoSMCP\Common\Repositories\Audit_Store;
use MoSMCP\Common\Repositories\NHI_Store;

/**
 * Class Audit_Logger
 *
 * Called once per request from {@see \MoSMCP\Common\Controllers\MCP\REST_Controller::authenticate()}
 * to set the request context (user, client, IP), and then from
 * {@see \MoSMCP\Common\Services\MCP\MCP_Server::call_tool()} for each tools/call.
 */
class Audit_Logger {

	/**
	 * Per-request context set during bearer-token authentication.
	 *
	 * @var array{user_id: int, client_id: string, client_name: string, ip: string, nhi_id: int|null, nhi_uuid: string, nhi_name: string}
	 */
	private static $context = array(
		'user_id'     => 0,
		'client_id'   => '',
		'client_name' => '',
		'ip'          => '',
		'nhi_id'      => null,
		'nhi_uuid'    => '',
		'nhi_name'    => '',
	);

	/**
	 * Extra detail about the resource the current tool call touched.
	 *
	 * Generic tools resolve their real target at call time, so tool_name alone does not
	 * say what happened; the REST bridge records the route and method here.
	 *
	 * @var array<string, mixed>
	 */
	private static $meta = array();

	/**
	 * Records extra detail for the tool call currently being dispatched.
	 *
	 * Merges into whatever is already set, and is cleared by record_tool_call() so it
	 * can never leak onto the next call in the same request.
	 *
	 * @param array<string, mixed> $meta Detail to record.
	 * @return void
	 */
	public static function set_meta( array $meta ) {
		self::$meta = array_merge( self::$meta, $meta );
	}

	/**
	 * Stores the authenticated request context so record_tool_call() can use it.
	 *
	 * Accepted keys: user_id (int), client_id (string), client_name (string), ip (string).
	 *
	 * @param array<string, mixed> $ctx Context values.
	 * @return void
	 */
	public static function set_context( array $ctx ) {
		foreach ( array_keys( self::$context ) as $key ) {
			if ( array_key_exists( $key, $ctx ) ) {
				self::$context[ $key ] = $ctx[ $key ];
			}
		}
	}

	/**
	 * Writes a tools/call audit entry.
	 *
	 * Called after every tools/call dispatch, whether the call succeeded, failed,
	 * or was denied (unknown tool / not in allowed-ability list).
	 *
	 * @param string      $ability_name  Ability name with `/` separator (e.g. mosmcp/post-create-draft).
	 *                                   For unknown tools, the best-effort decoded tool name.
	 * @param string      $status        One of {@see Audit_Store::statuses()}.
	 * @param int|null    $latency_ms    Wall-clock execution time in milliseconds, or null.
	 * @param string|null $error_code   WP_Error code on failure, or null.
	 * @param string|null $error_message Human-readable error detail, or null.
	 * @param mixed       $request_id    The JSON-RPC id from the call, or null for notifications.
	 * @return void
	 */
	public static function record_tool_call( $ability_name, $status, $latency_ms, $error_code, $error_message, $request_id ) {
		// Resolve the NHI that owns this ability for the authenticated user's roles.
		// Role-scoped lookup is needed because the same ability may exist under different
		// roles in different NHIs; only the NHI that granted this user's role matters.
		$user_roles = array();
		$userdata   = self::$context['user_id'] ? get_userdata( (int) self::$context['user_id'] ) : false;
		if ( $userdata ) {
			$user_roles = (array) $userdata->roles;
		}
		$owner = NHI_Store::owner_for_ability( (string) $ability_name, $user_roles );

		// For unknown/denied tools that aren't in any NHI's grants, fall back to the
		// primary NHI resolved at auth time so the row is still attributed to an agent.
		if ( ! $owner && self::$context['nhi_id'] ) {
			$owner = array(
				'id'   => self::$context['nhi_id'],
				'uuid' => self::$context['nhi_uuid'],
				'name' => self::$context['nhi_name'],
			);
		}

		$row = array(
			'user_id'       => (int) self::$context['user_id'],
			'user_login'    => $userdata ? (string) $userdata->user_login : '',
			'nhi_id'        => $owner ? (int) $owner['id'] : null,
			'nhi_uuid'      => $owner ? (string) $owner['uuid'] : '',
			'nhi_name'      => $owner ? (string) $owner['name'] : '',
			'client_id'     => (string) self::$context['client_id'],
			'client_name'   => (string) self::$context['client_name'],
			'tool_name'     => (string) $ability_name,
			'status'        => (string) $status,
			'error_code'    => $error_code ? (string) $error_code : null,
			'error_message' => $error_message ? (string) $error_message : null,
			'latency_ms'    => null !== $latency_ms ? (int) $latency_ms : null,
			'ip_address'    => '' !== self::$context['ip'] ? (string) self::$context['ip'] : null,
			'request_id'    => null !== $request_id ? (string) $request_id : null,
		);

		if ( ! empty( self::$meta ) ) {
			$row['meta'] = wp_json_encode( self::$meta );
		}

		self::$meta = array();

		Audit_Store::insert( $row );
	}

	/**
	 * `mosmcp_direct_upload_context`: the AI app opening a direct upload, kept with the
	 * upload so the file's arrival, which comes outside any tool call, is logged against it.
	 *
	 * @param mixed $context What other callbacks keep.
	 * @return array<string, mixed>
	 */
	public static function upload_context( $context ) {
		return array_merge(
			is_array( $context ) ? $context : array(),
			array(
				'client_id'   => (string) self::$context['client_id'],
				'client_name' => (string) self::$context['client_name'],
			)
		);
	}

	/**
	 * `mosmcp_direct_upload_received`: logs a file sent to a direct upload as a row of the
	 * ability that opened it, marked `stage: file_received`. The upload request carries no
	 * bearer token, so the context is the account that opened the upload and the AI app
	 * upload_context() kept, with this request's IP.
	 *
	 * @param mixed $outcome What the library reports (Direct_Uploads::report()).
	 * @return void
	 */
	public static function record_direct_upload( $outcome ) {
		if ( ! is_array( $outcome ) || empty( $outcome['ability'] ) ) {
			return;
		}
		$kept = isset( $outcome['context'] ) && is_array( $outcome['context'] ) ? $outcome['context'] : array();
		$ip   = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		self::set_context(
			array(
				'user_id'     => isset( $outcome['user_id'] ) ? (int) $outcome['user_id'] : 0,
				'client_id'   => isset( $kept['client_id'] ) ? (string) $kept['client_id'] : '',
				'client_name' => isset( $kept['client_name'] ) ? (string) $kept['client_name'] : '',
				'ip'          => filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '',
			)
		);
		self::set_meta(
			array(
				'stage'         => 'file_received',
				'upload_id'     => isset( $outcome['request_id'] ) ? (string) $outcome['request_id'] : '',
				'attachment_id' => isset( $outcome['attachment_id'] ) ? (int) $outcome['attachment_id'] : 0,
				'bytes'         => isset( $outcome['bytes'] ) ? (int) $outcome['bytes'] : 0,
			)
		);
		self::record_tool_call(
			(string) $outcome['ability'],
			isset( $outcome['status'] ) && 'success' === $outcome['status'] ? 'success' : 'failed',
			isset( $outcome['latency_ms'] ) ? (int) $outcome['latency_ms'] : null,
			isset( $outcome['error_code'] ) ? (string) $outcome['error_code'] : null,
			isset( $outcome['error_message'] ) ? (string) $outcome['error_message'] : null,
			null
		);
	}
}
