<?php
/**
 * Persistence layer for NHIs (Non-Human Identities) and their role-based grants.
 *
 * @package Miniorange_Secure_MCP_Server
 */

namespace MoSMCP\Common\Repositories;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use MoSMCP\Common\Services\Logging\Debug_Logger;

/**
 * NHIs + their normalized role→ability grants (wp_mosmcp_nhis, wp_mosmcp_nhi_grants).
 *
 * A request's abilities = union, across enabled NHIs, of grants matching the
 * connecting user's role(s); see resolve_for_roles(). Reserved sentinels (written
 * only by migration): role '*' = any role, resource '*' = all.
 */
class NHI_Store {

	/**
	 * Grant resource_type value for an ability grant (the only kind written today;
	 * see the class docblock for the reserved-sentinel scheme other types would use).
	 */
	const RESOURCE_TYPE_ABILITY = 'ability';

	/**
	 * Grant resource_type value for a REST route grant, stored as "METHOD /template"
	 * (for example "GET /wp/v2/posts") with '/*' accepted as a trailing path wildcard.
	 */
	const RESOURCE_TYPE_REST_ROUTE = 'rest_route';

	/**
	 * Returns the prefixed NHI table name.
	 *
	 * @return string Fully prefixed table name.
	 */
	public static function table() {
		global $wpdb;

		return $wpdb->prefix . 'mosmcp_nhis';
	}

	/**
	 * Returns the prefixed NHI grants (junction) table name.
	 *
	 * @return string Fully prefixed table name.
	 */
	public static function grants_table() {
		global $wpdb;

		return $wpdb->prefix . 'mosmcp_nhi_grants';
	}

	/**
	 * Returns all NHIs, newest first, each with its role => abilities map.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function list_all() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT id, uuid, name, is_enabled, created FROM %i ORDER BY created DESC, id DESC', self::table() ),
			ARRAY_A
		);

		if ( ! is_array( $rows ) || empty( $rows ) ) {
			return array();
		}

		$ids           = wp_list_pluck( $rows, 'id' );
		$grants_by_nhi = self::grants_map_for( $ids );
		$routes_by_nhi = self::grants_map_for( $ids, self::RESOURCE_TYPE_REST_ROUTE );

		$out = array();
		foreach ( $rows as $row ) {
			$id    = (int) $row['id'];
			$out[] = self::shape(
				$row,
				isset( $grants_by_nhi[ $id ] ) ? $grants_by_nhi[ $id ] : array(),
				isset( $routes_by_nhi[ $id ] ) ? $routes_by_nhi[ $id ] : array()
			);
		}

		return $out;
	}

	/**
	 * Fetches a single NHI by its numeric id, with its role => abilities map.
	 *
	 * @param int $id The NHI id.
	 * @return array<string, mixed>|null Shaped NHI row, or null when missing.
	 */
	public static function get( $id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT id, uuid, name, is_enabled, created FROM %i WHERE id = %d', self::table(), $id ),
			ARRAY_A
		);

		if ( ! $row ) {
			return null;
		}

		$id            = (int) $row['id'];
		$grants_by_nhi = self::grants_map_for( array( $id ) );
		$routes_by_nhi = self::grants_map_for( array( $id ), self::RESOURCE_TYPE_REST_ROUTE );

		return self::shape(
			$row,
			isset( $grants_by_nhi[ $id ] ) ? $grants_by_nhi[ $id ] : array(),
			isset( $routes_by_nhi[ $id ] ) ? $routes_by_nhi[ $id ] : array()
		);
	}

	/**
	 * Inserts a new NHI and its per-role grants.
	 *
	 * @param array{name:string, uuid?:string, is_enabled?:bool, role_ability_map?:array<string,string[]>, role_route_map?:array<string,string[]>} $data NHI fields.
	 * @return array{id:int,uuid:string}|false Inserted id + uuid, or false on failure.
	 */
	public static function create( array $data ) {
		global $wpdb;

		// Import may preserve the source uuid so merge can match agents across sites.
		$uuid = isset( $data['uuid'] ) ? sanitize_text_field( (string) $data['uuid'] ) : '';
		if ( '' === $uuid || ! wp_is_uuid( $uuid ) ) {
			$uuid = wp_generate_uuid4();
		}

		$enabled = array_key_exists( 'is_enabled', $data ) ? ( $data['is_enabled'] ? 1 : 0 ) : 1;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ok = $wpdb->insert(
			self::table(),
			array(
				'uuid'       => $uuid,
				'name'       => isset( $data['name'] ) ? (string) $data['name'] : '',
				'is_enabled' => $enabled,
				'created'    => time(),
			)
		);

		if ( ! $ok ) {
			Debug_Logger::error(
				Debug_Logger::CHANNEL_NHI,
				'Failed to insert NHI row.',
				array(
					'table' => self::table(),
					'error' => $wpdb->last_error,
				)
			);

			return false;
		}

		$id = (int) $wpdb->insert_id;

		if ( isset( $data['role_ability_map'] ) && is_array( $data['role_ability_map'] ) ) {
			if ( ! self::replace_grants( $id, $data['role_ability_map'] ) ) {
				// The grants are the point of an NHI. Keeping a row whose abilities failed to
				// write would report success and grant nothing, so roll it back and let the
				// caller surface the failure and retry.
				self::delete( $id );

				Debug_Logger::error(
					Debug_Logger::CHANNEL_NHI,
					'Rolled back new NHI because its grants could not be written.',
					array(
						'nhi_id' => $id,
						'uuid'   => $uuid,
					)
				);

				return false;
			}
		}

		if ( isset( $data['role_route_map'] ) && is_array( $data['role_route_map'] ) ) {
			if ( ! self::replace_grants( $id, $data['role_route_map'], self::RESOURCE_TYPE_REST_ROUTE ) ) {
				// Same reasoning as the ability grants above: a half-written policy is worse
				// than no NHI at all, so roll back and let the caller retry.
				self::delete( $id );

				Debug_Logger::error(
					Debug_Logger::CHANNEL_NHI,
					'Rolled back new NHI because its REST route grants could not be written.',
					array(
						'nhi_id' => $id,
						'uuid'   => $uuid,
					)
				);

				return false;
			}
		}

		return array(
			'id'   => $id,
			'uuid' => $uuid,
		);
	}

	/**
	 * Updates an NHI. Recognized keys: name, is_enabled (entity columns) and
	 * role_ability_map / role_route_map. Replace mode clears all grants of that type
	 * then writes the map; merge mode only rewrites roles present in the map.
	 *
	 * @param int                  $id         The NHI id.
	 * @param array<string, mixed> $data       Fields to update.
	 * @param string               $grant_mode `replace` or `merge` for grant maps.
	 * @return bool True on success.
	 */
	public static function update( $id, array $data, $grant_mode = 'replace' ) {
		global $wpdb;

		$columns = array();
		if ( array_key_exists( 'name', $data ) ) {
			$columns['name'] = (string) $data['name'];
		}
		if ( array_key_exists( 'is_enabled', $data ) ) {
			$columns['is_enabled'] = $data['is_enabled'] ? 1 : 0;
		}

		$ok = true;
		if ( ! empty( $columns ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$result = $wpdb->update( self::table(), $columns, array( 'id' => $id ) );
			$ok     = false !== $result;

			if ( ! $ok ) {
				Debug_Logger::error(
					Debug_Logger::CHANNEL_NHI,
					'Failed to update NHI columns.',
					array(
						'nhi_id'  => (int) $id,
						'columns' => array_keys( $columns ),
						'error'   => $wpdb->last_error,
					)
				);
			}
		}

		$merge_grants = 'merge' === $grant_mode;

		if ( array_key_exists( 'role_ability_map', $data ) && is_array( $data['role_ability_map'] ) ) {
			// Evaluated first so the grants are always written, whatever the column update did.
			if ( $merge_grants ) {
				$ok = self::merge_grants( (int) $id, $data['role_ability_map'] ) && $ok;
			} else {
				$ok = self::replace_grants( (int) $id, $data['role_ability_map'] ) && $ok;
			}
		}

		if ( array_key_exists( 'role_route_map', $data ) && is_array( $data['role_route_map'] ) ) {
			if ( $merge_grants ) {
				$ok = self::merge_grants( (int) $id, $data['role_route_map'], self::RESOURCE_TYPE_REST_ROUTE ) && $ok;
			} else {
				$ok = self::replace_grants( (int) $id, $data['role_route_map'], self::RESOURCE_TYPE_REST_ROUTE ) && $ok;
			}
		}

		return $ok;
	}

	/**
	 * Deletes an NHI and all of its grants.
	 *
	 * @param int $id The NHI id.
	 * @return bool True when both deletes succeeded.
	 */
	public static function delete( $id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$grants_deleted = $wpdb->delete( self::grants_table(), array( 'nhi_id' => $id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$nhi_deleted = $wpdb->delete( self::table(), array( 'id' => $id ) );

		// Zero rows affected is a legitimate outcome — an NHI with no grants deletes cleanly.
		// Only an explicit false means the query itself failed.
		$ok = false !== $grants_deleted && false !== $nhi_deleted;

		if ( ! $ok ) {
			Debug_Logger::error(
				Debug_Logger::CHANNEL_NHI,
				'Failed to delete NHI.',
				array(
					'nhi_id'         => (int) $id,
					'grants_deleted' => false !== $grants_deleted,
					'nhi_deleted'    => false !== $nhi_deleted,
					'error'          => $wpdb->last_error,
				)
			);

			return false;
		}

		/**
		 * Fires after an NHI and its grants have been deleted, so data kept per NHI
		 * elsewhere can go with it.
		 *
		 * @param int $id The deleted NHI's id.
		 */
		do_action( 'mosmcp_nhi_deleted', (int) $id );

		return true;
	}

	/**
	 * Deletes every grant for one ability, across every NHI and role.
	 *
	 * Used when an ability itself stops existing (a promoted route is revoked), so a
	 * grant naming it can't survive and silently reactivate if the same name is ever
	 * registered again — e.g. a different route promoted under the same slug.
	 *
	 * @param string $ability_name Full ability name, e.g. "mosmcp/rest-reader".
	 * @return bool True when the delete query itself succeeded (zero rows is normal).
	 */
	public static function delete_ability_grants( $ability_name ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->delete(
			self::grants_table(),
			array(
				'resource_type' => self::RESOURCE_TYPE_ABILITY,
				'resource'      => (string) $ability_name,
			)
		);

		if ( false === $result ) {
			Debug_Logger::error(
				Debug_Logger::CHANNEL_NHI,
				'Failed to delete grants for a retired ability.',
				array(
					'ability' => (string) $ability_name,
					'error'   => $wpdb->last_error,
				)
			);
		}

		return false !== $result;
	}

	/**
	 * Returns the total number of NHIs.
	 *
	 * @return int NHI count.
	 */
	public static function count_all() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::table() ) );
	}

	/**
	 * Returns the number of enabled NHIs.
	 *
	 * @return int Enabled NHI count.
	 */
	public static function count_enabled() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE is_enabled = 1', self::table() )
		);
	}

	/**
	 * Returns the number of ability grants held by enabled NHIs.
	 *
	 * @return int Grant row count.
	 */
	public static function count_ability_grants() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i g INNER JOIN %i n ON n.id = g.nhi_id WHERE n.is_enabled = 1 AND g.resource_type = %s',
				self::grants_table(),
				self::table(),
				self::RESOURCE_TYPE_ABILITY
			)
		);
	}

	/**
	 * Ability allow-list for a request: the union, across enabled NHIs, of abilities
	 * granted to the user's role(s) or to '*'. Returns null (unrestricted) if a
	 * migrated '*' ability grant applies.
	 *
	 * @param string[] $roles The user's role slugs.
	 * @return string[]|null Ability names, or null for unrestricted.
	 */
	public static function resolve_for_roles( array $roles ) {
		return self::resolve_resources( self::RESOURCE_TYPE_ABILITY, $roles );
	}

	/**
	 * REST route allow-list for a request, in the same shape as resolve_for_roles().
	 *
	 * Deny by default: a new NHI holds no route grants, so an empty array is the
	 * normal state and means the REST bridge exposes nothing to this user's role(s).
	 *
	 * @param string[] $roles The user's role slugs.
	 * @return string[]|null Grant strings ("METHOD /template"), or null for unrestricted.
	 */
	public static function resolve_routes_for_roles( array $roles ) {
		return self::resolve_resources( self::RESOURCE_TYPE_REST_ROUTE, $roles );
	}

	/**
	 * Shared grant lookup behind resolve_for_roles() and resolve_routes_for_roles().
	 *
	 * @param string   $type  A RESOURCE_TYPE_* constant.
	 * @param string[] $roles The user's role slugs.
	 * @return string[]|null Resource identifiers, or null for unrestricted.
	 */
	private static function resolve_resources( $type, array $roles ) {
		global $wpdb;

		list( $role_args, $role_ph ) = self::role_args_and_placeholders( $roles );

		$sql = "SELECT DISTINCT g.resource
			FROM %i g
			INNER JOIN %i n ON n.id = g.nhi_id
			WHERE n.is_enabled = 1 AND g.resource_type = %s AND g.role IN ( {$role_ph} )";

		$args = array_merge( array( self::grants_table(), self::table(), $type ), $role_args );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$resources = $wpdb->get_col( $wpdb->prepare( $sql, $args ) );

		if ( ! is_array( $resources ) ) {
			return array();
		}

		// '*' resource (an "all of this type" grant) = unrestricted.
		if ( in_array( '*', $resources, true ) ) {
			return null;
		}

		return array_values( $resources );
	}

	/**
	 * Returns the first enabled NHI (lowest id) that has at least one ability grant
	 * for the given role(s) or the '*' sentinel. Used to attribute denied/unknown-tool
	 * events to the NHI context the user is operating in.
	 *
	 * @param string[] $roles The user's role slugs.
	 * @return array{id:int,uuid:string,name:string}|null
	 */
	public static function primary_for_roles( array $roles ) {
		global $wpdb;

		list( $role_args, $role_ph ) = self::role_args_and_placeholders( $roles );

		$sql  = "SELECT n.id, n.uuid, n.name
				 FROM %i g
				 INNER JOIN %i n ON n.id = g.nhi_id
				 WHERE n.is_enabled = 1 AND g.resource_type = %s AND g.role IN ( {$role_ph} )
				 ORDER BY n.id ASC
				 LIMIT 1";
		$args = array_merge( array( self::grants_table(), self::table(), self::RESOURCE_TYPE_ABILITY ), $role_args );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$row = $wpdb->get_row( $wpdb->prepare( $sql, $args ), ARRAY_A );

		if ( ! is_array( $row ) ) {
			return null;
		}

		return self::shape_nhi_ref( $row );
	}

	/**
	 * Returns, for the given role(s), the enabled NHIs that grant abilities to those
	 * role(s), grouped per NHI. Powers the member "tools available to you" view.
	 *
	 * @param string[] $roles The user's role slugs.
	 * @return list<array{uuid:string,name:string,abilities:string[]}>
	 */
	public static function access_for_roles( array $roles ) {
		global $wpdb;

		list( $role_args, $role_ph ) = self::role_args_and_placeholders( $roles );

		$sql = "SELECT n.uuid, n.name, g.resource
			FROM %i g
			INNER JOIN %i n ON n.id = g.nhi_id
			WHERE n.is_enabled = 1 AND g.resource_type = %s AND g.role IN ( {$role_ph} )
			ORDER BY n.created DESC, n.id DESC, g.resource ASC";

		$args = array_merge( array( self::grants_table(), self::table(), self::RESOURCE_TYPE_ABILITY ), $role_args );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );

		$by_uuid = array();
		foreach ( (array) $rows as $row ) {
			$uuid = (string) $row['uuid'];
			if ( ! isset( $by_uuid[ $uuid ] ) ) {
				$by_uuid[ $uuid ] = array(
					'uuid'      => $uuid,
					'name'      => (string) $row['name'],
					'abilities' => array(),
				);
			}
			$by_uuid[ $uuid ]['abilities'][] = (string) $row['resource'];
		}

		return array_values( $by_uuid );
	}

	/**
	 * Connected users this NHI reaches: users with an active token whose role(s)
	 * the NHI grants abilities to.
	 *
	 * @param int $nhi_id The NHI id.
	 * @return list<array{user_id:int,display_name:string,email:string,roles:string[],clients:string[]}>
	 */
	public static function members_for_nhi( $nhi_id ) {
		global $wpdb;

		// Roles this NHI grants to ('*' role = every user).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$grants = $wpdb->get_results(
			$wpdb->prepare( 'SELECT role, resource FROM %i WHERE nhi_id = %d AND resource_type = %s', self::grants_table(), (int) $nhi_id, self::RESOURCE_TYPE_ABILITY ),
			ARRAY_A
		);

		$reached   = array();
		$reach_all = false;
		foreach ( (array) $grants as $g ) {
			if ( '' === (string) $g['resource'] ) {
				continue;
			}
			if ( '*' === (string) $g['role'] ) {
				$reach_all = true;
				continue;
			}
			$reached[ (string) $g['role'] ] = true;
		}

		if ( empty( $reached ) && ! $reach_all ) {
			return array();
		}

		// Users with a live token = connected.
		$tokens = Store::table( 'tokens' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT DISTINCT user_id, client_id FROM %i WHERE expires >= %d', $tokens, time() ),
			ARRAY_A
		);

		if ( empty( $rows ) ) {
			return array();
		}

		$clients_table = Store::table( 'clients' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$client_rows = $wpdb->get_results( $wpdb->prepare( 'SELECT client_id, client_name FROM %i', $clients_table ), ARRAY_A );
		$client_name = array();
		foreach ( (array) $client_rows as $c ) {
			$client_name[ (string) $c['client_id'] ] = '' !== (string) $c['client_name'] ? (string) $c['client_name'] : (string) $c['client_id'];
		}

		// Prime the user cache for every distinct user in one batched query, so the
		// per-row get_userdata() below hits cache instead of issuing its own query —
		// otherwise this is an N+1 (one query per distinct connected user).
		cache_users( array_values( array_unique( array_map( 'absint', wp_list_pluck( $rows, 'user_id' ) ) ) ) );

		$by_user = array();
		foreach ( (array) $rows as $row ) {
			$uid  = (int) $row['user_id'];
			$user = get_userdata( $uid );
			if ( ! $user ) {
				continue;
			}

			$roles      = is_array( $user->roles ) ? array_values( $user->roles ) : array();
			$is_reached = $reach_all;
			if ( ! $is_reached ) {
				foreach ( $roles as $r ) {
					if ( isset( $reached[ $r ] ) ) {
						$is_reached = true;
						break;
					}
				}
			}
			if ( ! $is_reached ) {
				continue;
			}

			if ( ! isset( $by_user[ $uid ] ) ) {
				$by_user[ $uid ] = array(
					'user_id'      => $uid,
					'display_name' => '' !== $user->display_name ? $user->display_name : $user->user_login,
					'email'        => (string) $user->user_email,
					'roles'        => $roles,
					'clients'      => array(),
				);
			}

			$cn = isset( $client_name[ (string) $row['client_id'] ] ) ? $client_name[ (string) $row['client_id'] ] : (string) $row['client_id'];
			if ( '' !== $cn && ! in_array( $cn, $by_user[ $uid ]['clients'], true ) ) {
				$by_user[ $uid ]['clients'][] = $cn;
			}
		}

		return array_values( $by_user );
	}

	/**
	 * Returns every enabled NHI through which the given role(s) hold an ability.
	 *
	 * Unlike {@see owner_for_ability()}, which picks one NHI to attribute a call
	 * to, this is the full set that grants the call: grants to the role(s) or to
	 * any role ('*'), of the ability itself or of all abilities ('*'). Policy that
	 * an NHI attaches to the calls it grants must consult all of them.
	 *
	 * @param string   $ability Ability name (e.g. 'mosmcp/post-create-draft').
	 * @param string[] $roles   The user's role slugs.
	 * @return list<array{id:int,uuid:string,name:string}>|null Oldest NHI first, or
	 *                                                          null when the lookup failed.
	 */
	public static function agents_for_ability( $ability, array $roles ) {
		global $wpdb;

		list( $role_args, $role_ph ) = self::role_args_and_placeholders( $roles );

		$sql  = "SELECT DISTINCT n.id, n.uuid, n.name
				 FROM %i g
				 INNER JOIN %i n ON n.id = g.nhi_id
				 WHERE n.is_enabled    = 1
				   AND g.resource_type = %s
				   AND g.resource IN ( %s, '*' )
				   AND g.role IN ( {$role_ph} )
				 ORDER BY n.id ASC";
		$args = array_merge( array( self::grants_table(), self::table(), self::RESOURCE_TYPE_ABILITY, (string) $ability ), $role_args );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );

		// A failed query reads as "no rows"; only last_error tells the two apart.
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			return null;
		}

		return array_map( array( __CLASS__, 'shape_nhi_ref' ), $rows );
	}

	/**
	 * Returns the REST route grants of every enabled NHI for the given role(s) or
	 * any role ('*'), each with the NHI holding it.
	 *
	 * @param string[] $roles The user's role slugs.
	 * @return list<array{grant:string, nhi:array{id:int,uuid:string,name:string}}>|null
	 *         Oldest NHI first, or null when the lookup failed.
	 */
	public static function route_grants_for_roles( array $roles ) {
		global $wpdb;

		list( $role_args, $role_ph ) = self::role_args_and_placeholders( $roles );

		$sql  = "SELECT n.id, n.uuid, n.name, g.resource
				 FROM %i g
				 INNER JOIN %i n ON n.id = g.nhi_id
				 WHERE n.is_enabled = 1 AND g.resource_type = %s AND g.role IN ( {$role_ph} )
				 ORDER BY n.id ASC";
		$args = array_merge( array( self::grants_table(), self::table(), self::RESOURCE_TYPE_REST_ROUTE ), $role_args );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );

		// A failed query reads as "no rows"; only last_error tells the two apart.
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			return null;
		}

		$out = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'grant' => (string) $row['resource'],
				'nhi'   => self::shape_nhi_ref( $row ),
			);
		}

		return $out;
	}

	/**
	 * Returns the NHI that owns the given ability for the specified user roles.
	 *
	 * When $user_roles is provided the lookup is narrowed to NHIs that grant the
	 * ability to at least one of those roles, ensuring the correct NHI is attributed
	 * in the audit log when the same ability exists under different roles in multiple
	 * NHIs. Falls back to any matching NHI when $user_roles is empty.
	 *
	 * @param string   $ability    Ability name (e.g. 'mosmcp/post-create-draft').
	 * @param string[] $user_roles WordPress role slugs for the authenticated user.
	 * @return array{id:int,uuid:string,name:string}|null
	 */
	public static function owner_for_ability( $ability, array $user_roles = array() ) {
		global $wpdb;

		$user_roles = array_values( array_filter( array_map( 'strval', $user_roles ), 'strlen' ) );

		if ( ! empty( $user_roles ) ) {
			$ph   = self::placeholders( count( $user_roles ) );
			$args = array_merge(
				array( self::grants_table(), self::table(), self::RESOURCE_TYPE_ABILITY, (string) $ability ),
				$user_roles
			);
			$sql  = "SELECT n.id, n.uuid, n.name
					 FROM %i g
					 INNER JOIN %i n ON n.id = g.nhi_id
					 WHERE g.resource_type = %s
					   AND g.resource      = %s
					   AND g.role          IN ( {$ph} )
					   AND n.is_enabled    = 1
					 ORDER BY n.id ASC
					 LIMIT 1";
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$row = $wpdb->get_row( $wpdb->prepare( $sql, $args ), ARRAY_A );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$row = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT n.id, n.uuid, n.name
					 FROM %i g
					 INNER JOIN %i n ON n.id = g.nhi_id
					 WHERE g.resource_type = %s
					   AND g.resource      = %s
					   AND n.is_enabled    = 1
					 ORDER BY n.id ASC
					 LIMIT 1',
					self::grants_table(),
					self::table(),
					self::RESOURCE_TYPE_ABILITY,
					(string) $ability
				),
				ARRAY_A
			);
		}

		if ( ! $row ) {
			return null;
		}

		return self::shape_nhi_ref( $row );
	}

	/**
	 * Returns the subset of role/ability pairs in $role_ability_map that are already
	 * owned by an NHI other than $nhi_id, keyed as "ability::role".
	 *
	 * Exclusivity is enforced at the (ability, role) level: the same ability may be
	 * assigned to the same role by at most one NHI, but it may exist under a different
	 * role in another NHI simultaneously. A disabled NHI keeps what it owns, so
	 * enabling it again can never give a pair a second owner.
	 *
	 * Pass $nhi_id = 0 when checking for a new NHI that has no id yet.
	 *
	 * @param int                     $nhi_id           ID of the NHI being created/updated (0 for new).
	 * @param array<string, string[]> $role_ability_map Role slug => ability names.
	 * @return array<string, array{uuid:string,name:string}> Conflicting pairs keyed "ability::role".
	 */
	public static function abilities_owned_by_others( $nhi_id, array $role_ability_map ) {
		global $wpdb;

		// Build the flat set of (role, ability) pairs and collect unique ability names.
		$pairs         = array();
		$all_abilities = array();
		foreach ( $role_ability_map as $role => $abilities ) {
			foreach ( (array) $abilities as $ab ) {
				$ab = (string) $ab;
				if ( '' !== $ab ) {
					$pairs[]         = array(
						'role'    => (string) $role,
						'ability' => $ab,
					);
					$all_abilities[] = $ab;
				}
			}
		}

		if ( empty( $pairs ) ) {
			return array();
		}

		$nhi_id        = (int) $nhi_id;
		$all_abilities = array_values( array_unique( $all_abilities ) );
		$ph            = self::placeholders( count( $all_abilities ) );

		// Fetch all grants from other NHIs, enabled or not, for abilities appearing in our map.
		// Role-level filtering is done in PHP to avoid dynamic tuple IN clauses.
		$args = array_merge( array( self::grants_table(), self::table(), self::RESOURCE_TYPE_ABILITY ), $all_abilities, array( $nhi_id ) );
		$sql  = "SELECT g.role, g.resource AS ability, n.uuid, n.name
				 FROM %i g
				 INNER JOIN %i n ON n.id = g.nhi_id
				 WHERE g.resource_type = %s
				   AND g.resource     != '*'
				   AND g.resource      IN ( {$ph} )
				   AND g.nhi_id        != %d
				 ORDER BY n.id ASC";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );

		// Index the pairs we are checking as "role::ability" for O(1) lookup.
		$pair_index = array();
		foreach ( $pairs as $p ) {
			$pair_index[ $p['role'] . '::' . $p['ability'] ] = true;
		}

		// Collect conflicts: only (role, ability) pairs that appear in our new map.
		$map = array();
		foreach ( (array) $rows as $row ) {
			$index_key = (string) $row['role'] . '::' . (string) $row['ability'];
			$out_key   = (string) $row['ability'] . '::' . (string) $row['role'];
			if ( isset( $pair_index[ $index_key ] ) && ! isset( $map[ $out_key ] ) ) {
				$map[ $out_key ] = self::shape_owner( $row );
			}
		}

		return $map;
	}

	/**
	 * Returns a map of every explicitly-granted, non-wildcard (ability, role) pair to
	 * the NHI that owns it, enabled or not, keyed as "ability::role".
	 *
	 * Exclusivity is per (ability, role): the same ability may appear under a different
	 * role in another NHI without conflict. The frontend uses this map to lock
	 * already-assigned entries in the ability picker for the role currently being edited.
	 *
	 * @return array<string, array{uuid:string,name:string}>
	 */
	public static function all_ability_owners() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT g.resource AS ability, g.role, n.uuid, n.name
				 FROM %i g
				 INNER JOIN %i n ON n.id = g.nhi_id
				 WHERE g.resource_type = %s
				   AND g.resource     != '*'
				 GROUP BY g.resource, g.role
				 ORDER BY n.id ASC",
				self::grants_table(),
				self::table(),
				self::RESOURCE_TYPE_ABILITY
			),
			ARRAY_A
		);

		$map = array();
		foreach ( (array) $rows as $row ) {
			$key = (string) $row['ability'] . '::' . (string) $row['role'];
			if ( ! isset( $map[ $key ] ) ) {
				$map[ $key ] = self::shape_owner( $row );
			}
		}

		return $map;
	}

	/**
	 * Inserts a grant; INSERT IGNORE makes repeated/concurrent calls safe.
	 *
	 * @param int    $nhi_id        The NHI id.
	 * @param string $role          Role slug, or '*'.
	 * @param string $ability       Ability name (resource identifier), or '*'.
	 * @param string $resource_type Grant type (default RESOURCE_TYPE_ABILITY).
	 * @param int    $created       When the grant was first made; 0 for now.
	 * @return bool True when the row was written or already present.
	 */
	public static function add_grant( $nhi_id, $role, $ability, $resource_type = self::RESOURCE_TYPE_ABILITY, $created = 0 ) {
		global $wpdb;

		$ability = (string) $ability;
		if ( '' === $ability ) {
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (nhi_id, role, resource_type, resource, created) VALUES (%d, %s, %s, %s, %d)',
				self::grants_table(),
				(int) $nhi_id,
				(string) $role,
				(string) $resource_type,
				$ability,
				$created > 0 ? (int) $created : time()
			)
		);

		// INSERT IGNORE reports 0 affected rows when the grant already exists, which is the
		// intended no-op. Only an explicit false means the query failed.
		return false !== $result;
	}

	/**
	 * Lowercase trim of a display name for import/export matching.
	 *
	 * @param string $name Agent display name.
	 * @return string Empty when the name is blank after trim.
	 */
	public static function normalize_agent_name_for_match( $name ) {
		$name = trim( sanitize_text_field( (string) $name ) );
		if ( '' === $name ) {
			return '';
		}

		return strtolower( $name );
	}

	/**
	 * Agents on this site whose display name normalizes to the same key.
	 *
	 * @param string $name Display name from file or UI.
	 * @return list<array{id:int,uuid:string,name:string}>
	 */
	public static function find_agents_by_normalized_name( $name ) {
		$key = self::normalize_agent_name_for_match( $name );
		if ( '' === $key ) {
			return array();
		}

		$out = array();
		foreach ( self::list_all() as $nhi ) {
			if ( ! is_array( $nhi ) ) {
				continue;
			}
			$display = isset( $nhi['name'] ) ? (string) $nhi['name'] : '';
			if ( self::normalize_agent_name_for_match( $display ) !== $key ) {
				continue;
			}
			$uuid = isset( $nhi['uuid'] ) ? (string) $nhi['uuid'] : '';
			$id   = '' !== $uuid ? self::find_id_by_uuid( $uuid ) : null;
			if ( null === $id ) {
				continue;
			}
			$out[] = array(
				'id'   => (int) $id,
				'uuid' => $uuid,
				'name' => $display,
			);
		}

		return $out;
	}

	/**
	 * Normalized names that appear on more than one agent (case-insensitive).
	 *
	 * @return list<string> Display name from the first agent in each duplicate group.
	 */
	public static function duplicate_display_names_on_site() {
		$by_key = array();
		foreach ( self::list_all() as $nhi ) {
			if ( ! is_array( $nhi ) ) {
				continue;
			}
			$display = isset( $nhi['name'] ) ? (string) $nhi['name'] : '';
			$key     = self::normalize_agent_name_for_match( $display );
			if ( '' === $key ) {
				continue;
			}
			if ( ! isset( $by_key[ $key ] ) ) {
				$by_key[ $key ] = array();
			}
			$by_key[ $key ][] = $display;
		}

		$dups = array();
		foreach ( $by_key as $rows ) {
			if ( count( $rows ) < 2 ) {
				continue;
			}
			$dups[] = (string) $rows[0];
		}

		return $dups;
	}

	/**
	 * Internal id for a public UUID (server-side only — never expose the id), or null.
	 *
	 * @param string $uuid The public UUID.
	 * @return int|null
	 */
	public static function find_id_by_uuid( $uuid ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$id = $wpdb->get_var(
			$wpdb->prepare( 'SELECT id FROM %i WHERE uuid = %s', self::table(), $uuid )
		);

		return null !== $id ? (int) $id : null;
	}

	/**
	 * Replaces all grants for one NHI with the given role => abilities map.
	 *
	 * @param int                     $nhi_id        The NHI id.
	 * @param array<string, string[]> $map           Role slug => list of resource identifiers.
	 * @param string                  $resource_type A RESOURCE_TYPE_* constant.
	 * @return bool True when the old grants were cleared and every new grant written.
	 */
	private static function replace_grants( $nhi_id, array $map, $resource_type = self::RESOURCE_TYPE_ABILITY ) {
		global $wpdb;

		// Grants kept across a save keep their age, so a re-saved policy doesn't make old access look new.
		$created = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$existing = $wpdb->get_results( $wpdb->prepare( 'SELECT role, resource, created FROM %i WHERE nhi_id = %d AND resource_type = %s', self::grants_table(), (int) $nhi_id, (string) $resource_type ), ARRAY_A );
		foreach ( (array) $existing as $row ) {
			$created[ $row['role'] . "\n" . $row['resource'] ] = (int) $row['created'];
		}

		// Scoped to one resource type so saving an ability policy leaves the NHI's REST
		// route grants (and any future grant type) untouched.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own grants table; no WordPress API writes it.
		$cleared = $wpdb->delete(
			self::grants_table(),
			array(
				'nhi_id'        => (int) $nhi_id,
				'resource_type' => (string) $resource_type,
			)
		);

		// Zero rows deleted is normal for an NHI that had no grants yet; only false is a
		// failure. Bail early — writing new grants on top of a failed clear would leave a
		// mix of old and new.
		if ( false === $cleared ) {
			Debug_Logger::error(
				Debug_Logger::CHANNEL_NHI,
				'Failed to clear existing grants; policy not written.',
				array(
					'nhi_id' => (int) $nhi_id,
					'table'  => self::grants_table(),
					'error'  => $wpdb->last_error,
				)
			);

			return false;
		}

		$attempted = 0;
		$failed    = 0;
		foreach ( $map as $role => $abilities ) {
			if ( ! is_array( $abilities ) ) {
				continue;
			}
			foreach ( $abilities as $ability ) {
				++$attempted;
				// Written first so one failure does not abandon the remaining grants.
				$key = $role . "\n" . $ability;
				if ( ! self::add_grant( (int) $nhi_id, (string) $role, (string) $ability, $resource_type, isset( $created[ $key ] ) ? $created[ $key ] : 0 ) ) {
					++$failed;
				}
			}
		}

		// Summarised rather than logged per ability — a policy can carry hundreds of grants
		// and a missing table fails every one of them.
		if ( $failed > 0 ) {
			Debug_Logger::error(
				Debug_Logger::CHANNEL_NHI,
				'One or more grants could not be written.',
				array(
					'nhi_id'    => (int) $nhi_id,
					'attempted' => $attempted,
					'failed'    => $failed,
					'table'     => self::grants_table(),
					'error'     => $wpdb->last_error,
				)
			);

			return false;
		}

		Debug_Logger::debug(
			Debug_Logger::CHANNEL_NHI,
			'Policy written.',
			array(
				'nhi_id' => (int) $nhi_id,
				'grants' => $attempted,
				'roles'  => array_keys( $map ),
			)
		);

		return true;
	}

	/**
	 * Adds grants from $map without removing existing ones (union merge per role).
	 *
	 * @param int                     $nhi_id        The NHI id.
	 * @param array<string, string[]> $map           Role slug => list of resource identifiers.
	 * @param string                  $resource_type A RESOURCE_TYPE_* constant.
	 * @return bool True when each incoming grant was written or already present.
	 */
	private static function merge_grants( $nhi_id, array $map, $resource_type = self::RESOURCE_TYPE_ABILITY ) {
		global $wpdb;

		if ( empty( $map ) ) {
			return true;
		}

		$attempted = 0;
		$failed    = 0;
		foreach ( $map as $role => $abilities ) {
			if ( ! is_array( $abilities ) ) {
				continue;
			}

			foreach ( $abilities as $ability ) {
				++$attempted;
				if ( ! self::add_grant( (int) $nhi_id, (string) $role, (string) $ability, $resource_type ) ) {
					++$failed;
				}
			}
		}

		if ( $failed > 0 ) {
			Debug_Logger::error(
				Debug_Logger::CHANNEL_NHI,
				'One or more grants could not be written during merge.',
				array(
					'nhi_id'    => (int) $nhi_id,
					'attempted' => $attempted,
					'failed'    => $failed,
					'error'     => $wpdb->last_error,
				)
			);

			return false;
		}

		return true;
	}

	/**
	 * Loads grants for the given NHI ids, grouped as [ nhi_id => [ role => [abilities] ] ].
	 *
	 * @param array<int|string> $ids           NHI ids.
	 * @param string            $resource_type A RESOURCE_TYPE_* constant.
	 * @return array<int, array<string, string[]>>
	 */
	private static function grants_map_for( array $ids, $resource_type = self::RESOURCE_TYPE_ABILITY ) {
		global $wpdb;

		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( empty( $ids ) ) {
			return array();
		}

		$id_ph = self::placeholders( count( $ids ), '%d' );
		$sql   = "SELECT nhi_id, role, resource FROM %i WHERE resource_type = %s AND nhi_id IN ( {$id_ph} )";
		$args  = array_merge( array( self::grants_table(), (string) $resource_type ), $ids );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );

		$map = array();
		foreach ( (array) $rows as $row ) {
			$nid  = (int) $row['nhi_id'];
			$role = (string) $row['role'];
			if ( ! isset( $map[ $nid ] ) ) {
				$map[ $nid ] = array();
			}
			if ( ! isset( $map[ $nid ][ $role ] ) ) {
				$map[ $nid ][ $role ] = array();
			}
			$map[ $nid ][ $role ][] = (string) $row['resource'];
		}

		return $map;
	}

	/**
	 * Shapes a row for the API: drops the internal `id`, adds the grant maps.
	 *
	 * @param array<string, mixed>    $row              Raw DB row.
	 * @param array<string, string[]> $role_ability_map Role => ability names.
	 * @param array<string, string[]> $role_route_map   Role => REST route grants.
	 * @return array<string, mixed> Shaped row.
	 */
	private static function shape( array $row, array $role_ability_map = array(), array $role_route_map = array() ) {
		return array(
			'uuid'             => (string) $row['uuid'],
			'name'             => (string) $row['name'],
			'is_enabled'       => (int) $row['is_enabled'],
			'created'          => (int) $row['created'],
			'role_ability_map' => $role_ability_map,
			'role_route_map'   => $role_route_map,
		);
	}

	/**
	 * Shapes a joined nhis row to its id/uuid/name reference form.
	 *
	 * @param array<string, mixed> $row Raw row with at least id, uuid, name.
	 * @return array{id:int,uuid:string,name:string}
	 */
	private static function shape_nhi_ref( array $row ) {
		return array(
			'id'   => (int) $row['id'],
			'uuid' => (string) $row['uuid'],
			'name' => (string) $row['name'],
		);
	}

	/**
	 * Shapes a joined nhis row to its uuid/name owner form.
	 *
	 * @param array<string, mixed> $row Raw row with at least uuid, name.
	 * @return array{uuid:string,name:string}
	 */
	private static function shape_owner( array $row ) {
		return array(
			'uuid' => (string) $row['uuid'],
			'name' => (string) $row['name'],
		);
	}

	/**
	 * Normalizes role slugs, prepends the '*' (any-role) sentinel, and builds the
	 * matching SQL IN(...) placeholder list.
	 *
	 * @param string[] $roles Raw role slugs.
	 * @return array{0: string[], 1: string} [bind args, placeholder SQL fragment].
	 */
	private static function role_args_and_placeholders( array $roles ) {
		$roles     = array_values( array_unique( array_filter( array_map( 'strval', $roles ), 'strlen' ) ) );
		$role_args = array_merge( array( '*' ), $roles );

		return array( $role_args, self::placeholders( count( $role_args ) ) );
	}

	/**
	 * Builds a comma-separated SQL placeholder list, e.g. placeholders( 3 ) => '%s, %s, %s'.
	 *
	 * @param int    $count Number of placeholders.
	 * @param string $type  Placeholder token ('%s', '%d', ...).
	 * @return string
	 */
	private static function placeholders( $count, $type = '%s' ) {
		return implode( ', ', array_fill( 0, $count, $type ) );
	}
}
