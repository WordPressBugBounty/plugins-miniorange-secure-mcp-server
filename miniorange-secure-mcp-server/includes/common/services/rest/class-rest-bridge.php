<?php
/**
 * Grant checking, dispatch and response shaping for the REST bridge abilities.
 *
 * @package Miniorange_Secure_MCP_Server
 */

namespace MoSMCP\Common\Services\Rest;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use MoSMCP\Common\Repositories\NHI_Store;
use MoSMCP\Common\Services\Logging\Audit_Logger;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Class Rest_Bridge
 *
 * Backs the REST bridge abilities. Every path in here is gated twice: by the
 * route grants resolved for this request's NHI, and by the endpoint's own
 * permission_callback, which rest_do_request() runs against the token's WordPress user.
 */
class Rest_Bridge {

	/**
	 * Largest JSON response handed back before list results are trimmed.
	 */
	const MAX_RESPONSE_BYTES = 60000;

	/**
	 * Value for per_page injected into collection reads when the caller does not set one.
	 */
	const DEFAULT_PER_PAGE = 10;

	/**
	 * Option holding the site-wide write kill switches, keyed 'enable_create',
	 * 'enable_update', 'enable_delete'. All default true: the real gate is the
	 * per-route NHI grant, and this is an emergency, site-wide override on top of it.
	 */
	const SETTINGS_OPTION = 'mosmcp_rest_bridge_settings';

	/**
	 * Replaces a secret value masked out of a response.
	 */
	const MASK = '[redacted]';

	/**
	 * Route grant a new agent starts with: read-only access to core content.
	 */
	const DEFAULT_GRANT = 'GET /wp/v2/*';

	/**
	 * Default route grants for a new agent: DEFAULT_GRANT on every role that exists now.
	 *
	 * Per role rather than under the '*' role, so each cell shows in the route matrix and
	 * an admin can untick it. A role created later starts with nothing.
	 *
	 * @return array<string, string[]> Role slug => grants.
	 */
	public static function default_route_map() {
		$map = array();

		foreach ( array_keys( wp_roles()->get_names() ) as $role ) {
			$map[ (string) $role ] = array( self::DEFAULT_GRANT );
		}

		return $map;
	}

	/**
	 * Route grants for this request; defaults to an empty list (deny all), null means unrestricted.
	 * Per-request static state: reassigned by the MCP controller before every dispatch.
	 *
	 * @var string[]|null
	 */
	private static $allowed_routes = array();

	/**
	 * Sets the route allow-list for this request.
	 *
	 * @param string[]|null $grants Grant strings, or null for unrestricted.
	 * @return void
	 */
	public static function set_allowed_routes( $grants ) {
		if ( null === $grants ) {
			self::$allowed_routes = null;

			return;
		}

		self::$allowed_routes = is_array( $grants ) ? array_values( $grants ) : array();
	}

	/**
	 * Returns every enabled NHI whose REST route grants let these roles make a call.
	 *
	 * A REST bridge call is allowed by the union of every NHI's route grants, so
	 * policy that NHIs attach to calls must consult each NHI granting the route, not
	 * only those granting the rest-call or rest-read ability itself. The route is
	 * resolved the way the call itself resolves it.
	 *
	 * @param string   $route  Route template or concrete path, as the call names it.
	 * @param string   $method HTTP method.
	 * @param string[] $roles  The caller's role slugs.
	 * @return list<array{id:int,uuid:string,name:string}>|null Oldest NHI first, or
	 *                                                          null when the lookup failed.
	 */
	public static function agents_for_call( $route, $method, array $roles ) {
		$entry  = self::find( (string) $route );
		$method = strtoupper( (string) $method );

		// A call that reaches no route is refused without touching one.
		if ( null === $entry || ! isset( $entry['accepts'][ $method ] ) ) {
			return array();
		}

		$grants = NHI_Store::route_grants_for_roles( $roles );
		if ( null === $grants ) {
			return null;
		}

		$agents = array();
		foreach ( $grants as $grant ) {
			if ( '*' === $grant['grant'] || self::grant_covers( $grant['grant'], $entry['template'], $entry['accepts'][ $method ] ) ) {
				$agents[ $grant['nhi']['id'] ] = $grant['nhi'];
			}
		}

		return array_values( $agents );
	}

	/**
	 * Lists the routes this request may reach.
	 *
	 * @param array<string, mixed> $input Tool input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function list_routes( $input = array() ) {
		$input = is_array( $input ) ? $input : array();

		$namespace = isset( $input['namespace'] ) ? (string) $input['namespace'] : '';
		$search    = isset( $input['search'] ) ? strtolower( (string) $input['search'] ) : '';
		$method    = isset( $input['method'] ) ? strtoupper( (string) $input['method'] ) : '';
		$page      = isset( $input['page'] ) ? max( 1, absint( $input['page'] ) ) : 1;
		$per_page  = isset( $input['per_page'] ) ? min( 200, max( 1, absint( $input['per_page'] ) ) ) : 50;

		$matches = array();

		foreach ( self::visible_routes() as $entry ) {
			if ( '' !== $namespace && $entry['namespace'] !== $namespace ) {
				continue;
			}

			if ( '' !== $search && false === strpos( strtolower( $entry['template'] ), $search ) ) {
				continue;
			}

			if ( '' !== $method && ! in_array( $method, $entry['methods'], true ) ) {
				continue;
			}

			$matches[] = array(
				'route'   => $entry['template'],
				'methods' => $entry['methods'],
			);
		}

		$total = count( $matches );

		return array(
			'routes'      => array_slice( $matches, ( $page - 1 ) * $per_page, $per_page ),
			'total'       => $total,
			'page'        => $page,
			'per_page'    => $per_page,
			'total_pages' => (int) ceil( $total / $per_page ),
		);
	}

	/**
	 * Describes the parameters one route and method accepts.
	 *
	 * @param array<string, mixed> $input Tool input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function describe_route( $input = array() ) {
		$input  = is_array( $input ) ? $input : array();
		$method = isset( $input['method'] ) ? strtoupper( (string) $input['method'] ) : 'GET';
		$route  = isset( $input['route'] ) ? (string) $input['route'] : '';

		$resolved = self::authorize( $route, $method );

		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}

		$handler = Route_Registry::handler( $resolved['entry']['pattern'], $method );

		if ( null === $handler ) {
			return new WP_Error(
				'mosmcp_rest_route_unknown',
				__( 'That route is no longer registered on this site.', 'miniorange-secure-mcp-server' )
			);
		}

		$description = array(
			'route'       => $resolved['entry']['template'],
			'method'      => $method,
			'path_params' => self::path_params( $resolved['entry']['template'] ),
			'params'      => self::describe_args( isset( $handler['args'] ) ? (array) $handler['args'] : array() ),
			'notes'       => __( 'Pass "_fields" to limit which fields come back; large list responses are trimmed otherwise.', 'miniorange-secure-mcp-server' ),
		);

		/**
		 * Filters what describe-route tells an agent about one route and method.
		 *
		 * @param array<string, mixed> $description Route description.
		 * @param array<string, mixed> $entry       Route_Registry entry.
		 * @param string               $canonical   Canonical method.
		 */
		$filtered = apply_filters( 'mosmcp_rest_bridge_route_description', $description, $resolved['entry'], $resolved['canonical'] );

		return is_array( $filtered ) ? $filtered : $description;
	}

	/**
	 * Executes a GET-only REST call on behalf of the agent.
	 *
	 * The method is forced to GET before the shared call path runs, so a write
	 * cannot be requested through this entry point even if the input names one.
	 *
	 * @param array<string, mixed> $input Tool input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function read( $input = array() ) {
		$input           = is_array( $input ) ? $input : array();
		$input['method'] = 'GET';

		return self::call( $input );
	}

	/**
	 * Executes a REST call on behalf of the agent.
	 *
	 * @param array<string, mixed> $input Tool input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function call( $input = array() ) {
		$input  = is_array( $input ) ? $input : array();
		$method = isset( $input['method'] ) ? strtoupper( (string) $input['method'] ) : 'GET';
		$route  = isset( $input['route'] ) ? (string) $input['route'] : '';
		$params = ( isset( $input['params'] ) && is_array( $input['params'] ) ) ? $input['params'] : array();
		$fields = isset( $input['_fields'] ) ? (string) $input['_fields'] : '';

		$path     = Route_Registry::normalize_path( $route );
		$resolved = self::authorize( $route, $method );

		// Record what was attempted even when it is refused, so the audit trail shows the target.
		Audit_Logger::set_meta(
			array(
				'route'  => '' !== $path ? $path : $route,
				'method' => $method,
			)
		);

		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}

		// Query params an agent appended directly to the route string (e.g. '?per_page=5'),
		// merged the same way the original single-method implementation did: only for
		// GET/DELETE, since a route-string query on a write has nowhere sensible to go.
		if ( 'GET' === $method || 'DELETE' === $method ) {
			$params = array_merge( self::query_from_route( $route ), $params );
		}

		return self::dispatch( $resolved['entry'], $resolved['canonical'], $method, $path, $params, $fields );
	}

	/**
	 * Runs an already-authorized REST call: kill switches, the pre-dispatch filter,
	 * request assembly, dispatch, and response shaping/trimming.
	 *
	 * Shared by the generic rest-call and rest-read abilities (after their route-grant
	 * check) and by a promoted route's own ability (which is governed by its own
	 * ability grant instead of a route grant, but must still honor the same site-wide
	 * switches and filter).
	 *
	 * @param array<string, mixed> $entry     Route_Registry entry for the matched route.
	 * @param string               $canonical Canonical grant method for this route.
	 * @param string               $method    Wire HTTP method to send.
	 * @param string               $path      Concrete request path, placeholders filled in.
	 * @param array<string, mixed> $params    Query parameters (GET/DELETE) or body (otherwise).
	 * @param string               $fields    Optional "_fields" projection.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function dispatch( array $entry, $canonical, $method, $path, array $params, $fields = '' ) {
		// Checked only for execution, not for describe_route(): the kill switches pause
		// writes from taking effect, they don't need to stop an agent from learning a
		// write route's shape while that pause is in effect.
		$disabled = self::verb_disabled( $canonical );

		if ( '' !== $disabled ) {
			return new WP_Error( 'mosmcp_rest_verb_disabled', $disabled );
		}

		/**
		 * Fires after the bridge has authorized a call but before it dispatches it.
		 *
		 * The rest_do_request() function dispatches directly rather than through serve_request(), so
		 * the core 'rest_authentication_errors' filter never runs for bridge calls — a
		 * security plugin that uses it for rate limiting, IP blocking or step-up auth
		 * gets no say over an otherwise-authorized bridge call. Hook here instead to get
		 * one: returning a WP_Error short-circuits the call before rest_do_request() runs.
		 *
		 * @param null|WP_Error $pre    Null to proceed.
		 * @param string         $route  Route template, e.g. '/wp/v2/posts/{id}'.
		 * @param string         $method HTTP method as requested.
		 * @param array          $params Parameters the bridge is about to send.
		 */
		$pre = apply_filters( 'mosmcp_rest_bridge_pre_dispatch', null, $entry['template'], $method, $params );

		if ( is_wp_error( $pre ) ) {
			return $pre;
		}

		// A route some plugins only register for certain users or contexts is missing here even though it is listed elsewhere.
		if ( null === Route_Registry::handler( $entry['pattern'], $method ) ) {
			return new WP_Error(
				'mosmcp_rest_route_unavailable',
				sprintf(
					/* translators: 1: HTTP method, 2: route template. */
					__( '%1$s %2$s is not registered for this connection. The plugin that owns it may only expose it to certain users or contexts.', 'miniorange-secure-mcp-server' ),
					$method,
					$entry['template']
				),
				array( 'status' => 404 )
			);
		}

		$request = new WP_REST_Request( $method, $path );
		$query   = array();

		if ( '' !== $fields ) {
			$query['_fields'] = $fields;
		}

		if ( 'GET' === $method || 'DELETE' === $method ) {
			$query = array_merge( $query, $params );
		} else {
			$request->set_body_params( $params );

			// Also set a real JSON body: WP_REST_Request::get_json_params() ignores body
			// params entirely and only decodes this, gated on this content-type. A
			// handler that reads $request->get_param() (the merged resolution, covering
			// body params already) is unaffected either way; one that reads
			// get_json_params() directly — common in endpoints built for a JS admin UI,
			// which always posts JSON — got null for every write through this bridge
			// without this, regardless of what the agent sent.
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}

		if ( 'GET' === $method && ! isset( $query['per_page'] ) ) {
			$handler = Route_Registry::handler( $entry['pattern'], $method );

			// Collections default to everything the site has; cap them so one call can't flood the context.
			if ( $handler && isset( $handler['args']['per_page'] ) ) {
				$query['per_page'] = self::DEFAULT_PER_PAGE;
			}
		}

		if ( ! empty( $query ) ) {
			$request->set_query_params( $query );
		}

		$response = self::without_caller_credentials(
			static function () use ( $request, $entry, $canonical ) {
				/**
				 * Filters how an authorized bridge request is executed.
				 *
				 * Return a WP_REST_Response or WP_Error to run the request some other way than
				 * the default in-process rest_do_request(); null keeps the default. Whatever comes
				 * back goes through the same redaction, audit and trimming as a default dispatch.
				 * The caller's own Authorization header is hidden while it runs.
				 *
				 * @param null|WP_REST_Response|WP_Error $response  Null to dispatch in-process.
				 * @param WP_REST_Request                 $request   The assembled request.
				 * @param array<string, mixed>            $entry     Route_Registry entry.
				 * @param string                          $canonical Canonical method.
				 */
				$response = apply_filters( 'mosmcp_rest_bridge_dispatch', null, $request, $entry, $canonical );

				return ( $response instanceof WP_REST_Response || is_wp_error( $response ) ) ? $response : rest_do_request( $request );
			}
		);

		/**
		 * Filters exact values that must never reach the agent from this call.
		 *
		 * Read after dispatch, so values minted while dispatching are included. Each
		 * value of 8 or more characters is masked wherever it appears in the response.
		 *
		 * @param string[]             $secrets   Values to mask.
		 * @param array<string, mixed> $entry     Route_Registry entry.
		 * @param string               $canonical Canonical method.
		 */
		$secrets = (array) apply_filters( 'mosmcp_rest_bridge_secrets', array(), $entry, $canonical );

		if ( is_wp_error( $response ) ) {
			Audit_Logger::set_meta(
				array(
					'route'  => $entry['template'],
					'method' => $method,
				)
			);

			return new WP_Error( $response->get_error_code(), self::scrub( $response->get_error_message(), $secrets ), self::scrub( $response->get_error_data(), $secrets ) );
		}

		$status  = $response->get_status();
		$headers = $response->get_headers();
		$data    = self::scrub( $response->get_data(), $secrets );

		Audit_Logger::set_meta(
			array(
				'route'  => $entry['template'],
				'method' => $method,
				'status' => $status,
			)
		);

		if ( $response->is_error() ) {
			return new WP_Error(
				isset( $data['code'] ) ? (string) $data['code'] : 'mosmcp_rest_request_failed',
				isset( $data['message'] ) ? (string) $data['message'] : __( 'The REST request failed.', 'miniorange-secure-mcp-server' ),
				array( 'status' => $status )
			);
		}

		$trimmed = self::trim_response( $data );

		if ( is_wp_error( $trimmed ) ) {
			return $trimmed;
		}

		$result = array(
			'route'  => $entry['template'],
			'method' => $method,
			'status' => $status,
			'data'   => $trimmed['data'],
		);

		if ( isset( $headers['X-WP-Total'] ) ) {
			$result['total'] = (int) $headers['X-WP-Total'];
		}

		if ( isset( $headers['X-WP-TotalPages'] ) ) {
			$result['total_pages'] = (int) $headers['X-WP-TotalPages'];
		}

		if ( '' !== $trimmed['notice'] ) {
			$result['notice'] = $trimmed['notice'];
		}

		return $result;
	}

	/**
	 * Resolves a route and confirms this request may call it with this method.
	 *
	 * @param string $route  Route template or concrete path.
	 * @param string $method HTTP method.
	 * @return array<string, mixed>|WP_Error Entry plus canonical method, or an error.
	 */
	private static function authorize( $route, $method ) {
		$entry = self::find( $route );

		if ( null === $entry ) {
			return new WP_Error(
				'mosmcp_rest_route_unknown',
				__( 'No REST route on this site matches that path. Use the route listing tool to find one.', 'miniorange-secure-mcp-server' )
			);
		}

		$blocked = Route_Registry::blocked( $entry['pattern'], $method );

		if ( '' !== $blocked ) {
			return new WP_Error( 'mosmcp_rest_route_blocked', $blocked );
		}

		if ( ! isset( $entry['accepts'][ $method ] ) ) {
			return new WP_Error(
				'mosmcp_rest_method_unsupported',
				sprintf(
					/* translators: 1: HTTP method, 2: route template. */
					__( '%1$s is not supported on %2$s.', 'miniorange-secure-mcp-server' ),
					$method,
					$entry['template']
				)
			);
		}

		$canonical = $entry['accepts'][ $method ];

		if ( ! self::granted( $entry['template'], $canonical ) ) {
			return new WP_Error(
				'mosmcp_rest_route_denied',
				sprintf(
					/* translators: 1: HTTP method, 2: route template. */
					__( 'This connection is not granted %1$s on %2$s.', 'miniorange-secure-mcp-server' ),
					$canonical,
					$entry['template']
				)
			);
		}

		return array(
			'entry'     => $entry,
			'canonical' => $canonical,
		);
	}

	/**
	 * Finds a route entry by template or by concrete path.
	 *
	 * @param string $route Route template or concrete path.
	 * @return array<string, mixed>|null
	 */
	private static function find( $route ) {
		$path = Route_Registry::normalize_path( $route );

		if ( '' === $path ) {
			return null;
		}

		$by_template = Route_Registry::find_by_template( $path );

		return $by_template ?? Route_Registry::resolve( $path );
	}

	/**
	 * Returns the gated route table narrowed to what this request may reach.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function visible_routes() {
		$visible = array();

		foreach ( Route_Registry::routes() as $entry ) {
			$methods = array();

			foreach ( $entry['methods'] as $method ) {
				if ( self::granted( $entry['template'], $method ) ) {
					$methods[] = $method;
				}
			}

			if ( empty( $methods ) ) {
				continue;
			}

			$entry['methods'] = $methods;
			$visible[]        = $entry;
		}

		return $visible;
	}

	/**
	 * Returns the site-wide write kill switches, merged over their enabled defaults.
	 *
	 * @return array{enable_create: bool, enable_update: bool, enable_delete: bool}
	 */
	public static function settings() {
		$defaults = array(
			'enable_create' => true,
			'enable_update' => true,
			'enable_delete' => true,
		);

		$stored = get_option( self::SETTINGS_OPTION, array() );

		return array_merge( $defaults, is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Classifies a canonical grant method as the write operation it represents.
	 *
	 * Keyed off the canonical method Route_Registry already resolved per handler, so a
	 * collection's lone 'POST' (create) and an item's EDITABLE handler collapsed to
	 * 'PATCH' (update) are told apart the same way grants already are.
	 *
	 * @param string $canonical Canonical HTTP method.
	 * @return string One of 'create', 'update', 'delete', or '' for reads.
	 */
	private static function verb_category( $canonical ) {
		switch ( $canonical ) {
			case 'POST':
				return 'create';
			case 'PUT':
			case 'PATCH':
				return 'update';
			case 'DELETE':
				return 'delete';
			default:
				return '';
		}
	}

	/**
	 * `mosmcp_pre_rest_write`: holds an ability's in-process REST write to the same kill switches.
	 *
	 * Those abilities call rest_do_request() themselves, so dispatch() never sees them.
	 *
	 * @param null|WP_Error $refusal Refusal from an earlier callback, or null.
	 * @param string        $method  HTTP method.
	 * @param string        $route   REST route the write goes to.
	 * @return null|WP_Error
	 */
	public static function refuse_ability_write( $refusal, $method, $route ) {
		if ( is_wp_error( $refusal ) ) {
			return $refusal;
		}

		$settings = self::settings();
		// All on is the default; skip the route table lookup.
		if ( ! empty( $settings['enable_create'] ) && ! empty( $settings['enable_update'] ) && ! empty( $settings['enable_delete'] ) ) {
			return null;
		}

		$method = strtoupper( (string) $method );
		$entry  = self::find( (string) $route );
		// Same canonical verb as a bridge call, so a POST to an item route counts as an update.
		$canonical = ( null !== $entry && isset( $entry['accepts'][ $method ] ) ) ? $entry['accepts'][ $method ] : $method;
		$category  = self::verb_category( $canonical );

		if ( '' === $category || ! empty( $settings[ 'enable_' . $category ] ) ) {
			return null;
		}

		// Its own wording: the agent never called the bridge, so route grants are no help here.
		switch ( $category ) {
			case 'create':
				$message = __( 'This ability saves through the site\'s REST API, and create operations are turned off site-wide in the REST bridge write switches.', 'miniorange-secure-mcp-server' );
				break;
			case 'update':
				$message = __( 'This ability saves through the site\'s REST API, and update operations are turned off site-wide in the REST bridge write switches.', 'miniorange-secure-mcp-server' );
				break;
			default:
				$message = __( 'This ability saves through the site\'s REST API, and delete operations are turned off site-wide in the REST bridge write switches.', 'miniorange-secure-mcp-server' );
		}

		return new WP_Error( 'mosmcp_rest_verb_disabled', $message );
	}

	/**
	 * Checks a canonical method against the site-wide write kill switches.
	 *
	 * This is a coarse, emergency override on top of the per-route NHI grant, not a
	 * replacement for it: flipping all three switches back on restores exactly the
	 * grants already configured, nothing more.
	 *
	 * @param string $canonical Canonical HTTP method.
	 * @return string Empty string when allowed, otherwise the reason it is disabled.
	 */
	private static function verb_disabled( $canonical ) {
		$category = self::verb_category( $canonical );

		if ( '' === $category ) {
			return '';
		}

		$settings = self::settings();

		if ( ! empty( $settings[ 'enable_' . $category ] ) ) {
			return '';
		}

		switch ( $category ) {
			case 'create':
				return __( 'Create operations are disabled site-wide for the REST bridge.', 'miniorange-secure-mcp-server' );
			case 'update':
				return __( 'Update operations are disabled site-wide for the REST bridge.', 'miniorange-secure-mcp-server' );
			default:
				return __( 'Delete operations are disabled site-wide for the REST bridge.', 'miniorange-secure-mcp-server' );
		}
	}

	/**
	 * Checks a route template and canonical method against this request's grants.
	 *
	 * @param string $template Route template.
	 * @param string $method   Canonical HTTP method.
	 * @return bool
	 */
	private static function granted( $template, $method ) {
		if ( null === self::$allowed_routes ) {
			return true;
		}

		foreach ( self::$allowed_routes as $grant ) {
			if ( self::grant_covers( (string) $grant, $template, $method ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether one route grant lets a call through: grant_matches(), except that a wildcard
	 * ("GET /wp/v2/*") never reaches a sensitive route (users, settings, plugins, themes).
	 * Those need a grant naming the route, so the read-everything default stays off them.
	 *
	 * @param string $grant    Grant string.
	 * @param string $template Route template.
	 * @param string $method   Canonical HTTP method.
	 * @return bool
	 */
	public static function grant_covers( $grant, $template, $method ) {
		if ( ! self::grant_matches( $grant, $template, $method ) ) {
			return false;
		}

		$parts = preg_split( '/\s+/', trim( $grant ), 2 );

		if ( is_array( $parts ) && 2 === count( $parts ) && $parts[1] === $template ) {
			return true;
		}

		return '' === Route_Registry::sensitive( $template );
	}

	/**
	 * Matches one grant string ("METHOD /template", with an optional trailing '/*').
	 *
	 * @param string $grant    Grant string.
	 * @param string $template Route template.
	 * @param string $method   Canonical HTTP method.
	 * @return bool
	 */
	public static function grant_matches( $grant, $template, $method ) {
		$parts = preg_split( '/\s+/', trim( $grant ), 2 );

		if ( ! is_array( $parts ) || 2 !== count( $parts ) ) {
			return false;
		}

		list( $grant_method, $grant_path ) = $parts;
		$grant_method                      = strtoupper( $grant_method );

		if ( '*' !== $grant_method && $grant_method !== $method ) {
			return false;
		}

		if ( $grant_path === $template ) {
			return true;
		}

		if ( '/*' === substr( $grant_path, -2 ) ) {
			return 0 === strpos( $template, substr( $grant_path, 0, -1 ) );
		}

		return false;
	}

	/**
	 * Validates and normalizes one grant string ("METHOD /path", '/*' allowed at the end).
	 *
	 * Grants the hard blocklist would refuse are rejected here rather than stored, so a
	 * saved policy never contains a rule that could not take effect.
	 *
	 * @param string $grant Raw grant string.
	 * @return string Normalized grant, or an empty string when invalid.
	 */
	public static function normalize_grant( $grant ) {
		$parts = preg_split( '/\s+/', trim( (string) $grant ), 2 );

		if ( ! is_array( $parts ) || 2 !== count( $parts ) ) {
			return '';
		}

		$method = strtoupper( $parts[0] );
		$path   = $parts[1];

		if ( ! in_array( $method, array( 'GET', 'POST', 'PUT', 'PATCH', 'DELETE', '*' ), true ) ) {
			return '';
		}

		if ( 0 !== strpos( $path, '/' ) ) {
			return '';
		}

		$target = ( '/*' === substr( $path, -2 ) ) ? substr( $path, 0, -1 ) : $path;

		// For an exact grant (not a wildcard) on a route that currently exists, store
		// its real canonical method rather than whatever wire verb was typed. Without
		// this, a grant for PUT or POST on an item route whose canonical is PATCH (an
		// EDITABLE handler collapses all three) would save cleanly but could never
		// match anything at authorization time — a silently dead grant.
		if ( '*' !== $method && $path === $target ) {
			$entry = Route_Registry::find_by_template( $path );

			if ( null !== $entry ) {
				if ( ! isset( $entry['accepts'][ $method ] ) ) {
					return '';
				}

				$method = $entry['accepts'][ $method ];
			}
		}

		// A '*' method grant covers writes, so judge it by the strictest verb it implies.
		if ( '' !== Route_Registry::blocked( $target, '*' === $method ? 'POST' : $method ) ) {
			return '';
		}

		return $method . ' ' . $path;
	}

	/**
	 * Extracts the query parameters an agent appended to the route string.
	 *
	 * @param string $route Route as supplied by the caller.
	 * @return array<string, mixed>
	 */
	private static function query_from_route( $route ) {
		$position = strpos( (string) $route, '?' );

		if ( false === $position ) {
			return array();
		}

		$query = array();
		parse_str( substr( (string) $route, $position + 1 ), $query );

		return is_array( $query ) ? $query : array();
	}

	/**
	 * Lists the placeholders a route template carries.
	 *
	 * @param string $template Route template.
	 * @return list<string>
	 */
	private static function path_params( $template ) {
		$matches = array();
		preg_match_all( '/\{(\w+)\}/', $template, $matches );

		return isset( $matches[1] ) ? array_values( $matches[1] ) : array();
	}

	/**
	 * Flattens an endpoint's registered args into a compact parameter description.
	 *
	 * @param array<string, mixed> $args Endpoint args.
	 * @return array<string, array<string, mixed>>
	 */
	public static function describe_args( array $args ) {
		$described = array();

		foreach ( $args as $name => $arg ) {
			if ( ! is_array( $arg ) ) {
				continue;
			}

			$type = isset( $arg['type'] ) ? $arg['type'] : 'string';

			// WP core's "rendered content" fields (title, content, excerpt, and any
			// custom field following the same convention) declare type strictly as
			// 'object' with a 'raw' sub-property, but their own prepare_item_for_database()
			// also accepts a plain string as shorthand for {raw: <string>} — confirmed by
			// core setting 'validate_callback' => null on exactly these args, deliberately
			// opting out of standard schema validation so this dual handling can happen in
			// code instead (class-wp-rest-posts-controller.php). The declared schema alone
			// doesn't say any of this, so detect the convention (object + a 'raw' property)
			// and widen accordingly, rather than only trusting what WP advertises — a
			// promoted ability enforces its schema for real and would otherwise reject a
			// plain string the live endpoint has always accepted.
			if ( 'object' === $type && isset( $arg['properties']['raw'] ) ) {
				$type = array( 'string', 'object' );
			}

			// A small number of args are declared as an honest JSON Schema union, e.g.
			// array('string', 'object'); keep the full set rather than collapsing to
			// whichever WP happened to list first.
			$described[ $name ] = array(
				'type'        => is_array( $type ) ? array_values( $type ) : (string) $type,
				'required'    => ! empty( $arg['required'] ),
				'description' => isset( $arg['description'] ) ? (string) $arg['description'] : '',
			);

			foreach ( array( 'enum', 'default', 'format', 'minimum', 'maximum', 'items' ) as $key ) {
				if ( isset( $arg[ $key ] ) ) {
					$described[ $name ][ $key ] = $arg[ $key ];
				}
			}
		}

		return $described;
	}

	/**
	 * Runs a dispatch with the MCP request's own credentials hidden from the route.
	 *
	 * The route runs inside the MCP request, whose Authorization header is still in
	 * $_SERVER. A plugin that reads it there rather than from the WP_REST_Request
	 * takes the MCP token for one of its own and refuses even public calls, and no
	 * route should see that token anyway. Emptied rather than unset, so code that
	 * merges $_SERVER over apache_request_headers() finds no header either.
	 *
	 * @param callable $dispatch Runs the dispatch.
	 * @return mixed What $dispatch returns.
	 */
	private static function without_caller_credentials( callable $dispatch ) {
		$saved = array();

		foreach ( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'HTTP_X_MO_AUTHORIZATION' ) as $key ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Saved verbatim to be put back.
			$saved[ $key ]   = array_key_exists( $key, $_SERVER ) ? $_SERVER[ $key ] : null;
			$_SERVER[ $key ] = '';
		}

		try {
			return $dispatch();
		} finally {
			foreach ( $saved as $key => $value ) {
				if ( null === $value ) {
					unset( $_SERVER[ $key ] );
				} else {
					$_SERVER[ $key ] = $value;
				}
			}
		}
	}

	/**
	 * Masks exact secret values wherever they appear in response data.
	 *
	 * Works on the JSON encoding so values nested in objects are caught too, and
	 * decodes only when something was masked.
	 *
	 * @param mixed    $data    Response data or a message.
	 * @param string[] $secrets Values to mask; ones under 8 characters are ignored.
	 * @return mixed
	 */
	public static function scrub( $data, array $secrets ) {
		$secrets = array_values(
			array_filter(
				array_unique( array_map( 'strval', array_filter( $secrets, 'is_scalar' ) ) ),
				static function ( $secret ) {
					return strlen( $secret ) >= 8;
				}
			)
		);

		if ( empty( $secrets ) ) {
			return $data;
		}

		// Longest first, so a value containing another is masked whole.
		usort(
			$secrets,
			static function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);

		if ( is_string( $data ) ) {
			return str_replace( $secrets, self::MASK, $data );
		}

		$json = wp_json_encode( $data );

		if ( ! is_string( $json ) ) {
			return $data;
		}

		$masked = $json;

		foreach ( $secrets as $secret ) {
			$encoded = wp_json_encode( $secret );

			if ( is_string( $encoded ) ) {
				$masked = str_replace( substr( $encoded, 1, -1 ), self::MASK, $masked );
			}
		}

		if ( $masked === $json ) {
			return $data;
		}

		$decoded = json_decode( $masked, true );

		// A secret matching a bare number breaks the JSON; withhold the whole response rather than leak it.
		return ( null === $decoded ) ? self::MASK : $decoded;
	}

	/**
	 * Whether an array is a list; the plugin still supports PHP 7.4, so array_is_list() is out.
	 *
	 * @param array<mixed> $value Array to test.
	 * @return bool
	 */
	private static function is_list( array $value ) {
		if ( array() === $value ) {
			return true;
		}

		return array_keys( $value ) === range( 0, count( $value ) - 1 );
	}

	/**
	 * Keeps a response within the size budget, trimming list results rather than failing.
	 *
	 * @param mixed $data Response data.
	 * @return array{data: mixed, notice: string}|WP_Error
	 */
	private static function trim_response( $data ) {
		$encoded = wp_json_encode( $data );

		if ( ! is_string( $encoded ) || strlen( $encoded ) <= self::MAX_RESPONSE_BYTES ) {
			return array(
				'data'   => $data,
				'notice' => '',
			);
		}

		if ( ! is_array( $data ) || ! self::is_list( $data ) ) {
			return new WP_Error(
				'mosmcp_rest_response_too_large',
				__( 'The response is too large to return. Retry with "_fields" set to just the fields you need.', 'miniorange-secure-mcp-server' )
			);
		}

		$total = count( $data );

		while ( count( $data ) > 1 ) { // phpcs:ignore Squiz.PHP.DisallowSizeFunctionsInLoops.Found -- The body halves $data, so its size must be re-read each pass.
			$data    = array_slice( $data, 0, (int) floor( count( $data ) / 2 ) );
			$encoded = wp_json_encode( $data );

			if ( is_string( $encoded ) && strlen( $encoded ) <= self::MAX_RESPONSE_BYTES ) {
				break;
			}
		}

		// Halving stops at one item whether or not that item fits — a single oversized
		// item (e.g. one post with a huge body) would otherwise ship over budget anyway,
		// quietly breaking the ceiling this function exists to enforce.
		if ( 1 === count( $data ) && is_string( $encoded ) && strlen( $encoded ) > self::MAX_RESPONSE_BYTES ) {
			return new WP_Error(
				'mosmcp_rest_response_too_large',
				__( 'The response is too large to return, and it contains only one item, so there is nothing left to trim. Retry with "_fields" set to just the fields you need.', 'miniorange-secure-mcp-server' )
			);
		}

		return array(
			'data'   => $data,
			'notice' => sprintf(
				/* translators: 1: number of items returned, 2: number of items on this page. */
				__( 'Response was too large, so only %1$d of %2$d items are shown. Retry with "_fields", or a smaller "per_page".', 'miniorange-secure-mcp-server' ),
				count( $data ),
				$total
			),
		);
	}
}
