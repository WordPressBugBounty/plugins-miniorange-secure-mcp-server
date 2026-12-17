<?php
/**
 * Export and import of portable Secure MCP configuration (no secrets).
 *
 * @package Miniorange_Secure_MCP_Server
 */

namespace MoSMCP\Common\Services\Import_Export;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use MoSMCP\Common\Repositories\NHI_Store;
use MoSMCP\Common\Services\Rest\Rest_Bridge;
use MoSMCP\Common\Services\Rest\Route_Registry;
use WP_Error;

/**
 * Builds and applies config JSON. Plans add sections through generic filters so
 * common never names a plan.
 *
 * Filters:
 * - `mosmcp_config_export_catalog` — list of section descriptors for the UI.
 * - `mosmcp_config_export_data`    — merge extra section data into an export.
 * - `mosmcp_config_import_preview` — merge extra preview rows.
 * - `mosmcp_config_import_apply`   — apply extra sections; return summary deltas.
 */
class Config_Migrator {

	const FORMAT         = 'mosmcp-config';
	const FORMAT_VERSION = 1;

	const HISTORY_OPTION       = 'mosmcp_ie_history';
	const BACKUP_OPTION        = 'mosmcp_ie_last_backup';
	const IMPORT_FAILED_OPTION = 'mosmcp_ie_import_failed';
	const HISTORY_MAX          = 20;

	const SECTION_AGENTS        = 'agents';
	const SECTION_ABILITIES     = 'abilities';
	const SECTION_REST_ROUTES   = 'rest_routes';
	const SECTION_KILL_SWITCHES = 'kill_switches';

	/**
	 * Exact option/field names that must never appear in an export payload.
	 * Matched exactly (after normalize) so JWT fields like token_route stay.
	 *
	 * @var string[]
	 */
	const FORBIDDEN_KEYS = array(
		'password',
		'passwd',
		'client_secret',
		'clientsecret',
		'api_key',
		'apikey',
		'secret',
		'token',
		'access_token',
		'refresh_token',
		'id_token',
		'private_key',
		'privatekey',
		'authorization',
		'session',
		'license_key',
		'license',
		'api_key_hash',
	);

	/**
	 * Section catalog for the export checkboxes (common sections + plan filters).
	 *
	 * @return list<array{id:string,label:string,description:string,count:string,available:bool}>
	 */
	public static function catalog() {
		$nhis          = NHI_Store::list_all();
		$agent_count   = count( $nhis );
		$role_count    = self::count_roles_with_abilities( $nhis );
		$route_roles   = self::count_roles_with_routes( $nhis );
		$kill          = Rest_Bridge::settings();
		$kill_disabled = ( ! $kill['enable_create'] ? 1 : 0 ) + ( ! $kill['enable_update'] ? 1 : 0 ) + ( ! $kill['enable_delete'] ? 1 : 0 );

		$sections = array(
			array(
				'id'          => self::SECTION_AGENTS,
				'label'       => __( 'AI Agents', 'miniorange-secure-mcp-server' ),
				'description' => __( 'Agent names, enabled state, and stable ids.', 'miniorange-secure-mcp-server' ),
				'count'       => sprintf(
					/* translators: %d: number of AI agents. */
					_n( '%d agent', '%d agents', $agent_count, 'miniorange-secure-mcp-server' ),
					$agent_count
				),
				'available'   => true,
				'has_content' => count( $nhis ) > 0,
			),
			array(
				'id'          => self::SECTION_ABILITIES,
				'label'       => __( 'Role abilities', 'miniorange-secure-mcp-server' ),
				'description' => __( 'Which abilities each WordPress role may use, per agent.', 'miniorange-secure-mcp-server' ),
				'count'       => sprintf(
					/* translators: %d: number of roles with ability grants. */
					_n( '%d role', '%d roles', $role_count, 'miniorange-secure-mcp-server' ),
					$role_count
				),
				'available'   => true,
				'has_content' => $role_count > 0,
			),
			array(
				'id'          => self::SECTION_REST_ROUTES,
				'label'       => __( 'REST route grants', 'miniorange-secure-mcp-server' ),
				'description' => __( 'Which REST routes each role may call through the bridge, per agent.', 'miniorange-secure-mcp-server' ),
				'count'       => sprintf(
					/* translators: %d: number of roles with REST route grants. */
					_n( '%d role', '%d roles', $route_roles, 'miniorange-secure-mcp-server' ),
					$route_roles
				),
				'available'   => true,
				'has_content' => $route_roles > 0,
			),
			array(
				'id'          => self::SECTION_KILL_SWITCHES,
				'label'       => __( 'REST write kill switches', 'miniorange-secure-mcp-server' ),
				'description' => __( 'Site-wide pause for create, update and delete via the REST bridge.', 'miniorange-secure-mcp-server' ),
				'count'       => sprintf(
					/* translators: %d: number of write verbs currently paused. */
					_n( '%d paused', '%d paused', $kill_disabled, 'miniorange-secure-mcp-server' ),
					$kill_disabled
				),
				'available'   => true,
				'has_content' => $kill_disabled > 0,
			),
		);

		/**
		 * Lets plans append exportable sections (REST Auth definitions, data rules, …).
		 *
		 * @param list<array{id:string,label:string,description:string,count:string,available:bool}> $sections Catalog.
		 */
		$filtered = apply_filters( 'mosmcp_config_export_catalog', $sections );

		return is_array( $filtered ) ? array_values( $filtered ) : $sections;
	}

	/**
	 * Builds an export payload for the requested section ids.
	 *
	 * @param string[] $section_ids    Section ids to include.
	 * @param bool     $record_history Whether to append an export history row.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function export( array $section_ids, $record_history = true ) {
		$section_ids = self::sanitize_section_ids( $section_ids );
		if ( empty( $section_ids ) ) {
			return new WP_Error( 'mosmcp_ie_empty', __( 'Select at least one section to export.', 'miniorange-secure-mcp-server' ), array( 'status' => 400 ) );
		}

		if ( ! self::export_selection_has_content( $section_ids ) ) {
			return new WP_Error(
				'mosmcp_ie_export_empty_config',
				__( 'There is nothing to export for the sections you selected. Add an agent or configure settings on this site first.', 'miniorange-secure-mcp-server' ),
				array( 'status' => 400 )
			);
		}

		$payload = self::build_export_payload(
			$section_ids,
			array(
				'block_duplicate_agent_names' => true,
				'include_agent_uuid'          => false,
			)
		);
		if ( is_wp_error( $payload ) ) {
			return $payload;
		}

		if ( $record_history ) {
			self::push_history(
				array(
					'type'     => 'export',
					'at'       => time(),
					'sections' => count( $section_ids ),
					'user'     => self::current_user_login(),
				)
			);
		}

		return $payload;
	}

	/**
	 * Assembles export JSON. Skips user-facing guards when building a pre-import backup.
	 *
	 * @param string[]            $section_ids Sanitized section ids.
	 * @param array<string, bool> $options     block_duplicate_agent_names, include_agent_uuid.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function build_export_payload( array $section_ids, array $options = array() ) {
		$block_dup    = ! isset( $options['block_duplicate_agent_names'] ) || $options['block_duplicate_agent_names'];
		$include_uuid = ! empty( $options['include_agent_uuid'] );

		$want_agents = in_array( self::SECTION_AGENTS, $section_ids, true );
		$want_abil   = in_array( self::SECTION_ABILITIES, $section_ids, true );
		$want_routes = in_array( self::SECTION_REST_ROUTES, $section_ids, true );
		$want_kills  = in_array( self::SECTION_KILL_SWITCHES, $section_ids, true );
		$want_rules  = in_array( 'rules', $section_ids, true );

		$need_nhis = $want_agents || $want_abil || $want_routes || $want_rules;

		$data = array();
		if ( $need_nhis ) {
			if ( $block_dup ) {
				$dup_names = NHI_Store::duplicate_display_names_on_site();
				if ( ! empty( $dup_names ) ) {
					return new WP_Error(
						'mosmcp_ie_export_duplicate_agent_names',
						sprintf(
							/* translators: %s: comma-separated agent display names. */
							__( 'Export blocked: more than one agent uses the same name (%s). Rename or delete the duplicate in AI Agents, then export again.', 'miniorange-secure-mcp-server' ),
							implode( ', ', $dup_names )
						),
						array( 'status' => 400 )
					);
				}
			}
			$data['agents'] = self::export_agents( $want_agents, $want_abil, $want_routes, $include_uuid );
		}
		if ( $want_kills ) {
			$data['kill_switches'] = Rest_Bridge::settings();
		}

		$payload = array(
			'format'      => self::FORMAT,
			'version'     => self::FORMAT_VERSION,
			'exported_at' => gmdate( 'c' ),
			'source'      => array(
				'site_url'       => home_url( '/' ),
				'plugin_version' => defined( 'MOSMCP_VERSION' ) ? MOSMCP_VERSION : '',
				'exported_by'    => self::current_user_login(),
			),
			'sections'    => $section_ids,
			'data'        => $data,
		);

		$filtered = apply_filters( 'mosmcp_config_export_data', $payload, $section_ids );
		if ( ! is_array( $filtered ) ) {
			return new WP_Error( 'mosmcp_ie_export_failed', __( 'Export failed.', 'miniorange-secure-mcp-server' ), array( 'status' => 500 ) );
		}

		return self::scrub_secrets( $filtered );
	}

	/**
	 * Whether any selected catalog section has data worth exporting.
	 *
	 * @param string[] $section_ids Sanitized section ids.
	 * @return bool
	 */
	public static function export_selection_has_content( array $section_ids ) {
		$section_ids = self::sanitize_section_ids( $section_ids );
		if ( empty( $section_ids ) ) {
			return false;
		}
		$by_id = array();
		foreach ( self::catalog() as $section ) {
			if ( empty( $section['id'] ) ) {
				continue;
			}
			$id = (string) $section['id'];
			if ( ! array_key_exists( 'has_content', $section ) ) {
				$by_id[ $id ] = true;
			} else {
				$by_id[ $id ] = ! empty( $section['has_content'] );
			}
		}
		foreach ( $section_ids as $id ) {
			if ( ! empty( $by_id[ $id ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Suggested download filename for an export.
	 *
	 * @return string
	 */
	public static function suggest_filename() {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$host = is_string( $host ) && '' !== $host ? preg_replace( '/[^a-z0-9.-]+/i', '-', $host ) : 'site';

		return 'secure-mcp-' . $host . '-' . gmdate( 'Y-m-d' ) . '.json';
	}

	/**
	 * Validates a decoded JSON document and returns a preview of changes.
	 *
	 * @param array<string, mixed> $payload Imported document.
	 * @param string[]|null        $only    Optional subset of sections to preview.
	 * @param string               $mode    merge|replace.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function preview( array $payload, $only = null, $mode = 'merge' ) {
		$mode  = 'replace' === $mode ? 'replace' : 'merge';
		$check = self::validate_payload( $payload );
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		$data  = isset( $payload['data'] ) && is_array( $payload['data'] ) ? $payload['data'] : array();
		$agent = self::validate_agents_document( $data );
		if ( is_wp_error( $agent ) ) {
			return $agent;
		}

		$resolved = self::resolve_sections( $payload, $only );
		$sections = $resolved['apply'];

		$file_sections = isset( $payload['sections'] ) && is_array( $payload['sections'] ) ? array_values( $payload['sections'] ) : $sections;

		$preview = array(
			'compatible'       => true,
			'source'           => isset( $payload['source'] ) && is_array( $payload['source'] ) ? $payload['source'] : array(),
			'exported_at'      => isset( $payload['exported_at'] ) ? (string) $payload['exported_at'] : '',
			'sections'         => $file_sections,
			'sections_skipped' => $resolved['skipped_plan'],
			'changes'          => array(),
			'skipped'          => array(
				'abilities'         => array(),
				'rest_routes'       => array(),
				'roles'             => array(),
				'agents'            => array(),
				'ability_conflicts' => array(),
			),
			'summary'          => array(
				'agents_added'        => 0,
				'agents_updated'      => 0,
				'agents_removed'      => 0,
				'agents_skipped'      => 0,
				'roles_updated'       => 0,
				'rules_added'         => 0,
				'abilities_skipped'   => 0,
				'rest_routes_skipped' => 0,
				'removed'             => 0,
			),
			'needs_secrets'    => false,
			'profiles_removed' => array(),
		);

		if ( self::wants_any( $sections, array( self::SECTION_AGENTS, self::SECTION_ABILITIES, self::SECTION_REST_ROUTES ) )
			|| in_array( 'rules', $sections, true ) ) {
			// Always list potential removals so the UI can show them when Replace is chosen.
			$agent_preview                             = self::preview_agents( $data, $sections, $mode );
			$preview['changes']['agents']              = $agent_preview['agents'];
			$preview['changes']['agents_removed']      = $agent_preview['agents_removed'];
			$preview['changes']['abilities']           = $agent_preview['abilities'];
			$preview['changes']['rest_routes']         = $agent_preview['rest_routes'];
			$preview['skipped']['abilities']           = $agent_preview['skipped_abilities'];
			$preview['skipped']['rest_routes']         = $agent_preview['skipped_routes'];
			$preview['skipped']['roles']               = $agent_preview['skipped_roles'];
			$preview['skipped']['agents']              = $agent_preview['skipped_agents'];
			$preview['skipped']['ability_conflicts']   = isset( $agent_preview['ability_conflicts'] ) ? $agent_preview['ability_conflicts'] : array();
			$preview['summary']['agents_added']        = $agent_preview['summary']['added'];
			$preview['summary']['agents_updated']      = $agent_preview['summary']['updated'];
			$preview['summary']['agents_removed']      = $agent_preview['summary']['removed'];
			$preview['summary']['agents_skipped']      = $agent_preview['summary']['skipped'];
			$preview['summary']['roles_updated']       = $agent_preview['summary']['roles_updated'];
			$preview['summary']['abilities_skipped']   = count( $agent_preview['skipped_abilities'] );
			$preview['summary']['rest_routes_skipped'] = count( $agent_preview['skipped_routes'] );
			$preview['summary']['removed']             = $agent_preview['summary']['removed'];
		}

		if ( in_array( self::SECTION_KILL_SWITCHES, $sections, true ) ) {
			$preview['changes']['kill_switches'] = self::preview_kill_switches( $data );
		}

		/**
		 * Lets plans extend the preview.
		 *
		 * @param array<string, mixed> $preview  Preview document.
		 * @param array<string, mixed> $payload  Validated import.
		 * @param string[]             $sections Sections to apply.
		 */
		$preview = apply_filters( 'mosmcp_config_import_preview', $preview, $payload, $sections );

		return is_array( $preview ) ? $preview : new WP_Error( 'mosmcp_ie_preview_failed', __( 'Could not preview this file.', 'miniorange-secure-mcp-server' ), array( 'status' => 500 ) );
	}

	/**
	 * Applies an import after preview.
	 *
	 * @param array<string, mixed> $payload           Validated document.
	 * @param array<string, mixed> $options           mode, sections, disable_new_agents, backup.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function import( array $payload, array $options ) {
		$check = self::validate_payload( $payload );
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		$mode        = isset( $options['mode'] ) && 'replace' === $options['mode'] ? 'replace' : 'merge';
		$disable_new = array_key_exists( 'disable_new_agents', $options ) ? rest_sanitize_boolean( $options['disable_new_agents'] ) : true;
		$make_backup = array_key_exists( 'backup', $options ) ? rest_sanitize_boolean( $options['backup'] ) : true;
		$resolved    = self::resolve_sections( $payload, isset( $options['sections'] ) ? $options['sections'] : null );
		$sections    = $resolved['apply'];
		$data        = isset( $payload['data'] ) && is_array( $payload['data'] ) ? $payload['data'] : array();
		$allow_empty = ! empty( $options['allow_empty_replace'] );

		$agent_doc = self::validate_agents_document( $data );
		if ( is_wp_error( $agent_doc ) ) {
			return $agent_doc;
		}

		if ( 'replace' === $mode && in_array( self::SECTION_AGENTS, $sections, true ) ) {
			$incoming_agents = isset( $data['agents'] ) && is_array( $data['agents'] ) ? $data['agents'] : array();
			$valid_count     = 0;
			foreach ( $incoming_agents as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				if ( '' !== NHI_Store::normalize_agent_name_for_match( isset( $row['name'] ) ? (string) $row['name'] : '' ) ) {
					++$valid_count;
				} elseif ( isset( $row['uuid'] ) && is_string( $row['uuid'] ) && wp_is_uuid( $row['uuid'] ) ) {
					++$valid_count;
				}
			}
			if ( 0 === $valid_count && ! $allow_empty ) {
				return new WP_Error(
					'mosmcp_ie_replace_empty',
					__( 'Replace was refused because this file has no agents. Export again or use Merge.', 'miniorange-secure-mcp-server' ),
					array( 'status' => 400 )
				);
			}
		}

		$backup_payload  = null;
		$backup_for_undo = false;
		if ( $make_backup ) {
			$fresh = self::build_export_payload(
				self::all_available_section_ids(),
				array(
					'block_duplicate_agent_names' => false,
					'include_agent_uuid'          => true,
				)
			);
			if ( is_wp_error( $fresh ) ) {
				return $fresh;
			}
			$keep_prior = get_option( self::IMPORT_FAILED_OPTION, false ) && null !== self::last_backup();
			if ( $keep_prior ) {
				$backup_payload = self::last_backup();
			} else {
				$backup_payload = $fresh;
				if ( ! update_option( self::BACKUP_OPTION, $backup_payload, false ) && self::last_backup() !== $backup_payload ) {
					return new WP_Error( 'mosmcp_ie_backup_failed', __( 'Could not save a backup before importing. Import was not started.', 'miniorange-secure-mcp-server' ), array( 'status' => 500 ) );
				}
			}
			$backup_for_undo = true;
		}

		$result = array(
			'mode'             => $mode,
			'summary'          => array(
				'agents_added'        => 0,
				'agents_updated'      => 0,
				'agents_removed'      => 0,
				'roles_updated'       => 0,
				'rules_added'         => 0,
				'abilities_skipped'   => 0,
				'rest_routes_skipped' => 0,
				'kill_switches'       => 'unchanged',
			),
			'new_agent_names'  => array(),
			'needs_secrets'    => false,
			'finish_steps'     => array(),
			'backup_filename'  => null,
			'sections_skipped' => $resolved['skipped_plan'],
			'profiles_removed' => array(),
			'skipped'          => array(
				'abilities'         => array(),
				'rest_routes'       => array(),
				'roles'             => array(),
				'agents'            => array(),
				'ability_conflicts' => array(),
				'rest_auth'         => array(),
				'rules'             => array(),
				'approval_policies' => array(),
			),
		);

		if ( self::wants_any( $sections, array( self::SECTION_AGENTS, self::SECTION_ABILITIES, self::SECTION_REST_ROUTES ) )
			|| in_array( 'rules', $sections, true ) ) {
			$apply_opts = array(
				'trust_file_grants' => ! empty( $options['trust_file_grants'] ),
			);
			$applied    = self::apply_agents( $data, $sections, $mode, $disable_new, $apply_opts );
			if ( is_wp_error( $applied ) ) {
				if ( $backup_for_undo ) {
					update_option( self::IMPORT_FAILED_OPTION, 1, false );
				}
				$applied->add_data( array( 'undo_available' => $backup_for_undo ) );
				return $applied;
			}
			$result['summary']['agents_added']        = $applied['added'];
			$result['summary']['agents_updated']      = $applied['updated'];
			$result['summary']['agents_removed']      = $applied['removed'];
			$result['summary']['roles_updated']       = $applied['roles_updated'];
			$result['summary']['abilities_skipped']   = count( $applied['skipped_abilities'] );
			$result['summary']['rest_routes_skipped'] = count( $applied['skipped_routes'] );
			$result['skipped']['abilities']           = $applied['skipped_abilities'];
			$result['skipped']['rest_routes']         = $applied['skipped_routes'];
			$result['skipped']['roles']               = $applied['skipped_roles'];
			$result['skipped']['ability_conflicts']   = $applied['ability_conflicts'];
			$result['skipped']['agents']              = $applied['skipped_agents'];
			$result['summary']['agents_skipped']      = count( $applied['skipped_agents'] );
			$result['new_agent_names']                = $applied['new_names'];
		}

		if ( in_array( self::SECTION_KILL_SWITCHES, $sections, true ) && isset( $data['kill_switches'] ) && is_array( $data['kill_switches'] ) ) {
			$before = Rest_Bridge::settings();
			$after  = array(
				'enable_create' => array_key_exists( 'enable_create', $data['kill_switches'] ) ? rest_sanitize_boolean( $data['kill_switches']['enable_create'] ) : $before['enable_create'],
				'enable_update' => array_key_exists( 'enable_update', $data['kill_switches'] ) ? rest_sanitize_boolean( $data['kill_switches']['enable_update'] ) : $before['enable_update'],
				'enable_delete' => array_key_exists( 'enable_delete', $data['kill_switches'] ) ? rest_sanitize_boolean( $data['kill_switches']['enable_delete'] ) : $before['enable_delete'],
			);
			update_option( Rest_Bridge::SETTINGS_OPTION, $after, false );
			$result['summary']['kill_switches'] = ( $before === $after ) ? 'unchanged' : 'updated';
		}

		/**
		 * Lets plans apply their sections.
		 *
		 * @param array<string, mixed> $result   Running result.
		 * @param array<string, mixed> $payload  Import document.
		 * @param string[]             $sections Sections being applied.
		 * @param string               $mode     merge|replace.
		 */
		$result = apply_filters( 'mosmcp_config_import_apply', $result, $payload, $sections, $mode );
		if ( ! is_array( $result ) ) {
			if ( $backup_for_undo ) {
				update_option( self::IMPORT_FAILED_OPTION, 1, false );
			}
			return new WP_Error( 'mosmcp_ie_import_failed', __( 'Import failed.', 'miniorange-secure-mcp-server' ), array( 'status' => 500 ) );
		}

		delete_option( self::IMPORT_FAILED_OPTION );

		$result = self::append_finish_steps( $result, $disable_new, $payload );

		if ( $backup_payload ) {
			$result['backup_filename'] = 'secure-mcp-backup-' . gmdate( 'Y-m-d' ) . '.json';
			$result['backup']          = $backup_payload;
		}

		$source_host = '';
		if ( isset( $payload['source']['site_url'] ) ) {
			$parsed      = wp_parse_url( (string) $payload['source']['site_url'], PHP_URL_HOST );
			$source_host = is_string( $parsed ) ? $parsed : '';
		}

		self::push_history(
			array(
				'type'   => 'import',
				'at'     => time(),
				'source' => $source_host,
				'user'   => self::current_user_login(),
				'mode'   => $mode,
			)
		);

		return $result;
	}

	/**
	 * Returns recent import/export history for the sidebar.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function history() {
		$raw = get_option( self::HISTORY_OPTION, array() );
		return is_array( $raw ) ? array_values( $raw ) : array();
	}

	/**
	 * Returns the last pre-import backup, if any.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function last_backup() {
		$raw = get_option( self::BACKUP_OPTION, null );
		return is_array( $raw ) ? $raw : null;
	}

	/**
	 * Restores the last backup (replace of every section in that backup).
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function undo() {
		$backup = self::last_backup();
		if ( ! $backup ) {
			return new WP_Error( 'mosmcp_ie_no_backup', __( 'No backup is available to undo.', 'miniorange-secure-mcp-server' ), array( 'status' => 404 ) );
		}

		$result = self::import(
			$backup,
			array(
				'mode'                => 'replace',
				'disable_new_agents'  => false,
				'backup'              => false,
				'allow_empty_replace' => true,
				'trust_file_grants'   => true,
				'sections'            => isset( $backup['sections'] ) && is_array( $backup['sections'] ) ? $backup['sections'] : array(),
			)
		);

		if ( ! is_wp_error( $result ) ) {
			delete_option( self::BACKUP_OPTION );
			delete_option( self::IMPORT_FAILED_OPTION );
		}

		return $result;
	}

	// -------------------------------------------------------------------------
	// Internals
	// -------------------------------------------------------------------------

	/**
	 * Counts the distinct roles granted at least one ability.
	 *
	 * @param list<array<string, mixed>> $nhis NHI rows.
	 * @return int
	 */
	private static function count_roles_with_abilities( array $nhis ) {
		$roles = array();
		foreach ( $nhis as $nhi ) {
			$map = isset( $nhi['role_ability_map'] ) && is_array( $nhi['role_ability_map'] ) ? $nhi['role_ability_map'] : array();
			foreach ( $map as $role => $abilities ) {
				if ( '*' === $role || empty( $abilities ) ) {
					continue;
				}
				$roles[ $role ] = true;
			}
		}
		return count( $roles );
	}

	/**
	 * Counts the distinct roles granted at least one REST route.
	 *
	 * @param list<array<string, mixed>> $nhis NHI rows.
	 * @return int
	 */
	private static function count_roles_with_routes( array $nhis ) {
		$roles = array();
		foreach ( $nhis as $nhi ) {
			$map = isset( $nhi['role_route_map'] ) && is_array( $nhi['role_route_map'] ) ? $nhi['role_route_map'] : array();
			foreach ( $map as $role => $routes ) {
				if ( '*' === $role || empty( $routes ) ) {
					continue;
				}
				$roles[ $role ] = true;
			}
		}
		return count( $roles );
	}

	/**
	 * Merges fields into the export agent row that matches $name (case-insensitive).
	 *
	 * @param array<string, mixed> $data  Export data section (mutated).
	 * @param string               $name  Display name.
	 * @param array<string, mixed> $merge Fields to merge onto the row.
	 * @return void
	 */
	public static function upsert_export_agent_row( array &$data, $name, array $merge ) {
		if ( ! isset( $data['agents'] ) || ! is_array( $data['agents'] ) ) {
			$data['agents'] = array();
		}
		$key = NHI_Store::normalize_agent_name_for_match( $name );
		if ( '' === $key ) {
			return;
		}
		foreach ( $data['agents'] as $idx => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$row_name = isset( $row['name'] ) ? (string) $row['name'] : '';
			if ( NHI_Store::normalize_agent_name_for_match( $row_name ) !== $key ) {
				continue;
			}
			$data['agents'][ $idx ] = array_merge( $row, $merge );
			return;
		}
		$data['agents'][] = array_merge(
			array( 'name' => sanitize_text_field( (string) $name ) ),
			$merge
		);
	}

	/**
	 * Builds the export rows for every agent.
	 *
	 * @param bool $include_meta   Include name/enabled.
	 * @param bool $include_abil   Include ability grants.
	 * @param bool $include_routes Include REST route grants.
	 * @param bool $include_uuid   Include each agent's UUID.
	 * @return list<array<string, mixed>>
	 */
	private static function export_agents( $include_meta, $include_abil, $include_routes, $include_uuid = false ) {
		$out = array();
		foreach ( NHI_Store::list_all() as $nhi ) {
			$row = array(
				'name' => (string) $nhi['name'],
			);
			if ( $include_uuid && ! empty( $nhi['uuid'] ) && is_string( $nhi['uuid'] ) && wp_is_uuid( $nhi['uuid'] ) ) {
				$row['uuid'] = $nhi['uuid'];
			}
			if ( $include_meta ) {
				$row['is_enabled'] = (bool) $nhi['is_enabled'];
			}
			if ( $include_abil ) {
				$row['role_ability_map'] = isset( $nhi['role_ability_map'] ) && is_array( $nhi['role_ability_map'] ) ? $nhi['role_ability_map'] : array();
			}
			if ( $include_routes ) {
				$row['role_route_map'] = isset( $nhi['role_route_map'] ) && is_array( $nhi['role_route_map'] ) ? $nhi['role_route_map'] : array();
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * Checks the document is a Secure MCP export this version can read.
	 *
	 * @param array<string, mixed> $payload Raw payload.
	 * @return true|WP_Error
	 */
	private static function validate_payload( array $payload ) {
		if ( ! isset( $payload['format'] ) || self::FORMAT !== $payload['format'] ) {
			return new WP_Error( 'mosmcp_ie_bad_format', __( 'This file is not a Secure MCP Server export.', 'miniorange-secure-mcp-server' ), array( 'status' => 400 ) );
		}
		$version = isset( $payload['version'] ) ? (int) $payload['version'] : 0;
		if ( $version < 1 || $version > self::FORMAT_VERSION ) {
			return new WP_Error( 'mosmcp_ie_bad_version', __( 'This export is from an unsupported plugin version.', 'miniorange-secure-mcp-server' ), array( 'status' => 400 ) );
		}
		if ( ! isset( $payload['data'] ) || ! is_array( $payload['data'] ) ) {
			return new WP_Error( 'mosmcp_ie_bad_data', __( 'This export file is incomplete.', 'miniorange-secure-mcp-server' ), array( 'status' => 400 ) );
		}
		return true;
	}

	/**
	 * Rejects duplicate agent names in the file (case-insensitive).
	 *
	 * @param array<string, mixed> $data Export data section.
	 * @return true|WP_Error
	 */
	private static function validate_agents_document( array $data ) {
		if ( ! isset( $data['agents'] ) || ! is_array( $data['agents'] ) ) {
			return true;
		}
		$seen = array();
		foreach ( $data['agents'] as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$key = NHI_Store::normalize_agent_name_for_match( isset( $row['name'] ) ? (string) $row['name'] : '' );
			if ( '' === $key ) {
				continue;
			}
			if ( isset( $seen[ $key ] ) ) {
				return new WP_Error(
					'mosmcp_ie_duplicate_agent_name',
					__( 'This file lists the same agent name more than once (names are matched without letter case). Fix the export and try again.', 'miniorange-secure-mcp-server' ),
					array( 'status' => 400 )
				);
			}
			$seen[ $key ] = true;
		}
		return true;
	}

	/**
	 * How one file agent row maps onto this site (by normalized name; legacy uuid-only rows still update when named uuid matches site).
	 *
	 * @param array<string, mixed> $row File agent row.
	 * @return array{action:string,target_id?:int,display_name:string,legacy_uuid?:string,skip_reason?:string}
	 */
	private static function resolve_import_agent_row( array $row ) {
		$display = isset( $row['name'] ) ? sanitize_text_field( (string) $row['name'] ) : '';
		$norm    = NHI_Store::normalize_agent_name_for_match( $display );

		if ( '' !== $norm ) {
			$matches = NHI_Store::find_agents_by_normalized_name( $display );
			if ( count( $matches ) > 1 ) {
				return array(
					'action'       => 'skip',
					'display_name' => $display,
					'skip_reason'  => __( 'This site has more than one agent with this name. Rename or delete the duplicate, then import again.', 'miniorange-secure-mcp-server' ),
				);
			}
			if ( 1 === count( $matches ) ) {
				return array(
					'action'       => 'update',
					'target_id'    => (int) $matches[0]['id'],
					'display_name' => $display,
				);
			}

			return array(
				'action'       => 'create',
				'display_name' => $display,
			);
		}

		// Legacy dev files: uuid without name — match site by uuid only.
		if ( isset( $row['uuid'] ) && is_string( $row['uuid'] ) && wp_is_uuid( $row['uuid'] ) ) {
			$file_uuid = $row['uuid'];
			$id        = NHI_Store::find_id_by_uuid( $file_uuid );
			if ( null !== $id ) {
				return array(
					'action'       => 'update',
					'target_id'    => (int) $id,
					'display_name' => $display,
				);
			}
			return array(
				'action'       => 'create',
				'display_name' => $file_uuid,
				'legacy_uuid'  => $file_uuid,
			);
		}

		return array(
			'action'       => 'ignore',
			'display_name' => '',
		);
	}

	/**
	 * Import row resolution for plan sections (e.g. nested data rules on agents).
	 *
	 * @param array<string, mixed> $row File agent row.
	 * @return array{action:string,target_id?:int,display_name:string,legacy_uuid?:string,skip_reason?:string}
	 */
	public static function import_agent_resolution( array $row ) {
		return self::resolve_import_agent_row( $row );
	}

	/**
	 * Whether a file agent row carries data for any of the selected sections.
	 *
	 * @param array<string, mixed> $row         File agent row.
	 * @param bool                 $want_meta   Agents section.
	 * @param bool                 $want_abil   Abilities section.
	 * @param bool                 $want_routes REST routes section.
	 * @param bool                 $want_rules  Rules section.
	 * @return bool
	 */
	private static function agent_row_has_agent_sections( array $row, $want_meta, $want_abil, $want_routes, $want_rules = false ) {
		if ( $want_meta && ( array_key_exists( 'is_enabled', $row ) || isset( $row['name'] ) ) ) {
			return true;
		}
		if ( $want_abil && isset( $row['role_ability_map'] ) && is_array( $row['role_ability_map'] ) && ! empty( $row['role_ability_map'] ) ) {
			return true;
		}
		if ( $want_routes && isset( $row['role_route_map'] ) && is_array( $row['role_route_map'] ) && ! empty( $row['role_route_map'] ) ) {
			return true;
		}
		if ( $want_rules && ( ( isset( $row['data_rules'] ) && is_array( $row['data_rules'] ) ) || isset( $row['approval_policy'] ) ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Whether the import file grants an ability to a role for a normalized agent name.
	 *
	 * @param array<string, array<string, string[]>> $file_by_norm Norm => role => abilities.
	 * @param string                                 $norm         Normalized name.
	 * @param string                                 $ability      Ability id.
	 * @param string                                 $role         Role slug.
	 * @param array<string, true>                    $rejected_norms Names whose file grants were rejected.
	 * @return bool
	 */
	private static function file_grants_exclusive_ability( array $file_by_norm, $norm, $ability, $role, array $rejected_norms = array() ) {
		if ( '' === $norm ) {
			return false;
		}
		if ( ! empty( $rejected_norms[ $norm ] ) ) {
			return true;
		}
		if ( ! array_key_exists( $norm, $file_by_norm ) ) {
			return true;
		}
		$map = $file_by_norm[ $norm ];
		if ( ! is_array( $map ) || empty( $map ) ) {
			return false;
		}
		if ( ! isset( $map[ $role ] ) || ! is_array( $map[ $role ] ) ) {
			return false;
		}
		return in_array( $ability, $map[ $role ], true ) || in_array( '*', $map[ $role ], true );
	}

	/**
	 * Parses role_ability_map from one file row (valid abilities only).
	 *
	 * @param array<string, mixed> $row        Agent row.
	 * @param array<string, true>  $known      Site abilities.
	 * @param array<string, true>  $site_roles Site roles.
	 * @param array<string, true>  $skipped_abilities Out: invalid ability ids.
	 * @param array<string, true>  $skipped_roles     Out: unknown roles.
	 * @param bool                 $trust_unregistered Accept ability ids not registered right now (undo backup).
	 * @return array<string, string[]>|null Map, null when nothing applicable, empty array when file map is empty.
	 */
	private static function parse_row_ability_map( array $row, array $known, array $site_roles, array &$skipped_abilities, array &$skipped_roles, $trust_unregistered = false ) {
		if ( ! isset( $row['role_ability_map'] ) || ! is_array( $row['role_ability_map'] ) ) {
			return null;
		}
		$map             = array();
		$file_grant_rows = 0;
		foreach ( $row['role_ability_map'] as $role => $abilities ) {
			$role_key = self::sanitize_role_key( $role );
			if ( '' === $role_key || ! is_array( $abilities ) ) {
				continue;
			}
			if ( '*' !== $role_key && ! isset( $site_roles[ $role_key ] ) ) {
				$skipped_roles[ $role_key ] = true;
				foreach ( $abilities as $ability ) {
					$ability = sanitize_text_field( (string) $ability );
					if ( '' !== $ability ) {
						++$file_grant_rows;
					}
				}
				continue;
			}
			$kept = array();
			foreach ( $abilities as $ability ) {
				$ability = sanitize_text_field( (string) $ability );
				if ( '' === $ability ) {
					continue;
				}
				++$file_grant_rows;
				if ( '*' === $ability || isset( $known[ $ability ] ) || $trust_unregistered ) {
					$kept[] = $ability;
				} else {
					$skipped_abilities[ $ability ] = true;
				}
			}
			if ( ! empty( $kept ) ) {
				$map[ $role_key ] = array_values( array_unique( $kept ) );
			}
		}
		if ( 0 === $file_grant_rows ) {
			return array();
		}
		if ( empty( $map ) ) {
			return null;
		}
		return $map;
	}

	/**
	 * Parses role_route_map from one file row.
	 *
	 * @param array<string, mixed> $row           Agent row.
	 * @param array<string, true>  $site_roles    Site roles.
	 * @param array<string, true>  $skipped_routes Out: invalid routes.
	 * @param array<string, true>  $skipped_roles  Out: unknown roles.
	 * @return array<string, string[]>|null|false Map, null when nothing applicable, empty array to clear, false to skip update.
	 */
	private static function parse_row_route_map( array $row, array $site_roles, array &$skipped_routes, array &$skipped_roles ) {
		if ( ! isset( $row['role_route_map'] ) || ! is_array( $row['role_route_map'] ) ) {
			return false;
		}
		$map             = array();
		$file_route_rows = 0;
		$incoming_routes = 0;
		foreach ( $row['role_route_map'] as $role => $routes ) {
			$role_key = self::sanitize_role_key( $role );
			if ( '' === $role_key || ! is_array( $routes ) ) {
				continue;
			}
			if ( '*' !== $role_key && ! isset( $site_roles[ $role_key ] ) ) {
				$skipped_roles[ $role_key ] = true;
				foreach ( $routes as $route ) {
					if ( '' !== (string) $route ) {
						++$file_route_rows;
					}
				}
				continue;
			}
			$kept = array();
			foreach ( $routes as $route ) {
				++$file_route_rows;
				++$incoming_routes;
				$normalized = self::filter_route_grant( (string) $route );
				if ( null === $normalized ) {
					$skipped_routes[ (string) $route ] = true;
				} else {
					$kept[] = $normalized;
				}
			}
			if ( ! empty( $kept ) ) {
				$map[ $role_key ] = array_values( array_unique( $kept ) );
			}
		}
		if ( 0 === $file_route_rows ) {
			return array();
		}
		if ( empty( $map ) ) {
			return null;
		}
		return $map;
	}

	/**
	 * Keeps stored grants for abilities not registered at import time (inactive / plugin off).
	 *
	 * @param int                     $nhi_id    Agent id.
	 * @param array<string, string[]> $from_file Parsed file map.
	 * @param array<string, true>     $known     Registered abilities now.
	 * @return array<string, string[]>
	 */
	private static function merge_dormant_ability_grants( $nhi_id, array $from_file, array $known ) {
		$nhi = NHI_Store::get( (int) $nhi_id );
		if ( ! is_array( $nhi ) ) {
			return $from_file;
		}
		$current = isset( $nhi['role_ability_map'] ) && is_array( $nhi['role_ability_map'] ) ? $nhi['role_ability_map'] : array();
		foreach ( $current as $role => $abilities ) {
			if ( ! is_array( $abilities ) ) {
				continue;
			}
			foreach ( $abilities as $ability ) {
				$ability = (string) $ability;
				if ( '' === $ability || '*' === $ability || isset( $known[ $ability ] ) ) {
					continue;
				}
				if ( ! isset( $from_file[ $role ] ) || ! is_array( $from_file[ $role ] ) ) {
					$from_file[ $role ] = array();
				}
				if ( ! in_array( $ability, $from_file[ $role ], true ) ) {
					$from_file[ $role ][] = $ability;
				}
			}
		}
		foreach ( $from_file as $role => $abilities ) {
			if ( is_array( $abilities ) ) {
				$from_file[ $role ] = array_values( array_unique( $abilities ) );
			}
		}
		return $from_file;
	}

	/**
	 * Keeps stored REST route grants for templates not registered now (inactive plugin),
	 * matching dormant ability merge behavior.
	 *
	 * @param int                     $nhi_id    Agent id.
	 * @param array<string, string[]> $from_file Parsed file map.
	 * @return array<string, string[]>
	 */
	private static function merge_dormant_route_grants( $nhi_id, array $from_file ) {
		$nhi = NHI_Store::get( (int) $nhi_id );
		if ( ! is_array( $nhi ) ) {
			return $from_file;
		}
		$current = isset( $nhi['role_route_map'] ) && is_array( $nhi['role_route_map'] ) ? $nhi['role_route_map'] : array();
		foreach ( $current as $role => $routes ) {
			if ( ! is_array( $routes ) ) {
				continue;
			}
			foreach ( $routes as $route ) {
				$route = (string) $route;
				if ( '' === $route ) {
					continue;
				}
				$normalized = self::filter_route_grant( $route );
				if ( null === $normalized || ! self::route_grant_is_dormant( $normalized ) ) {
					continue;
				}
				if ( ! isset( $from_file[ $role ] ) || ! is_array( $from_file[ $role ] ) ) {
					$from_file[ $role ] = array();
				}
				if ( ! in_array( $normalized, $from_file[ $role ], true ) ) {
					$from_file[ $role ][] = $normalized;
				}
			}
		}
		foreach ( $from_file as $role => $routes ) {
			if ( is_array( $routes ) ) {
				$from_file[ $role ] = array_values( array_unique( $routes ) );
			}
		}
		return $from_file;
	}

	/**
	 * Drops in-file duplicate grants (claims must be registered only after site exclusivity).
	 *
	 * @param array<string, string[]> $ability_map Map by reference.
	 * @param string                  $agent_name  Display name.
	 * @param array<string, string>   $claimed     ability::role => first agent display name.
	 * @param string[]                $log         Conflict lines.
	 * @return void
	 */
	private static function strip_infile_duplicate_grants( array &$ability_map, $agent_name, array &$claimed, array &$log ) {
		$agent_norm = NHI_Store::normalize_agent_name_for_match( $agent_name );
		$removed    = 0;
		$winner     = '';
		foreach ( $ability_map as $role => $abilities ) {
			if ( ! is_array( $abilities ) ) {
				continue;
			}
			$kept = array();
			foreach ( $abilities as $ability ) {
				if ( '*' === $ability ) {
					$kept[] = $ability;
					continue;
				}
				$key     = $ability . '::' . $role;
				$claimer = isset( $claimed[ $key ] ) ? (string) $claimed[ $key ] : '';
				if ( '' !== $claimer ) {
					$claimer_norm = NHI_Store::normalize_agent_name_for_match( $claimer );
					if ( '' !== $claimer_norm && $claimer_norm !== $agent_norm ) {
						++$removed;
						$winner = $claimer;
						continue;
					}
				}
				$kept[] = $ability;
			}
			if ( ! empty( $kept ) ) {
				$ability_map[ $role ] = array_values( array_unique( $kept ) );
			} else {
				unset( $ability_map[ $role ] );
			}
		}
		if ( $removed > 0 && '' !== $winner ) {
			$log[] = sprintf(
				/* translators: 1: agent name, 2: number of abilities, 3: other agent name that keeps them. */
				_n( '%1$s: %2$d ability is also given to %3$s in this file and will be skipped.', '%1$s: %2$d abilities are also given to %3$s in this file and will be skipped.', $removed, 'miniorange-secure-mcp-server' ),
				$agent_name,
				$removed,
				$winner
			);
		}
	}

	/**
	 * Registers surviving in-file ability claims for later agent rows (after exclusivity).
	 *
	 * @param array<string, string[]> $ability_map Map.
	 * @param string                  $agent_name  Display name.
	 * @param array<string, string>   $claimed     ability::role => first agent display name.
	 * @return void
	 */
	private static function register_infile_ability_claims( array $ability_map, $agent_name, array &$claimed ) {
		foreach ( $ability_map as $role => $abilities ) {
			if ( ! is_array( $abilities ) ) {
				continue;
			}
			foreach ( $abilities as $ability ) {
				if ( '*' === $ability ) {
					continue;
				}
				$claimed[ $ability . '::' . $role ] = $agent_name;
			}
		}
	}

	/**
	 * Final ability grants per normalized agent name as described by the file.
	 *
	 * @param array<int, array<string, mixed>> $incoming Incoming rows.
	 * @param array<string, true>              $known    Site abilities.
	 * @param array<string, true>              $site_roles Site roles.
	 * @param bool                             $trust_unregistered Accept ability ids not registered right now (undo backup).
	 * @return array{maps: array<string, array<string, string[]>>, rejected: array<string, true>}
	 */
	private static function file_ability_maps_by_norm( array $incoming, array $known, array $site_roles, $trust_unregistered = false ) {
		$maps     = array();
		$rejected = array();
		foreach ( $incoming as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$name = isset( $row['name'] ) ? (string) $row['name'] : '';
			$norm = NHI_Store::normalize_agent_name_for_match( $name );
			if ( '' === $norm ) {
				continue;
			}
			$skip_abil = array();
			$skip_role = array();
			$parsed    = self::parse_row_ability_map( $row, $known, $site_roles, $skip_abil, $skip_role, $trust_unregistered );
			if ( null === $parsed ) {
				$rejected[ $norm ] = true;
			} elseif ( is_array( $parsed ) ) {
				$maps[ $norm ] = $parsed;
			}
		}
		return array(
			'maps'     => $maps,
			'rejected' => $rejected,
		);
	}

	/**
	 * Drops (ability, role) pairs already owned by another agent; appends human rows to $log.
	 *
	 * @param int                                                                                     $nhi_id          Agent being updated or 0 for create.
	 * @param array<string, string[]>                                                                 $ability_map     Map by reference.
	 * @param string[]                                                                                $log             Conflict lines for the result UI.
	 * @param array{maps: array<string, array<string, string[]>>, rejected: array<string, true>}|null $file_ability_ctx Replace: file ability state.
	 * @return void
	 */
	private static function strip_exclusive_conflicts( $nhi_id, array &$ability_map, array &$log, $file_ability_ctx = null ) {
		$conflicts = NHI_Store::abilities_owned_by_others( (int) $nhi_id, $ability_map );
		if ( empty( $conflicts ) ) {
			return;
		}
		$file_by_norm   = null;
		$rejected_norms = array();
		if ( is_array( $file_ability_ctx ) && isset( $file_ability_ctx['maps'] ) && is_array( $file_ability_ctx['maps'] ) ) {
			$file_by_norm = $file_ability_ctx['maps'];
			if ( isset( $file_ability_ctx['rejected'] ) && is_array( $file_ability_ctx['rejected'] ) ) {
				$rejected_norms = $file_ability_ctx['rejected'];
			}
		}
		foreach ( $conflicts as $key => $owner ) {
			$parts = explode( '::', (string) $key, 2 );
			if ( 2 !== count( $parts ) ) {
				continue;
			}
			$ability = $parts[0];
			$role    = $parts[1];
			if ( is_array( $file_by_norm ) ) {
				$owner_norm = isset( $owner['name'] ) ? NHI_Store::normalize_agent_name_for_match( (string) $owner['name'] ) : '';
				if ( '' !== $owner_norm && ! self::file_grants_exclusive_ability( $file_by_norm, $owner_norm, $ability, $role, $rejected_norms ) ) {
					continue;
				}
			}
			if ( ! isset( $ability_map[ $role ] ) || ! is_array( $ability_map[ $role ] ) ) {
				continue;
			}
			$ability_map[ $role ] = array_values(
				array_filter(
					$ability_map[ $role ],
					static function ( $name ) use ( $ability ) {
						return (string) $name !== $ability;
					}
				)
			);
			if ( empty( $ability_map[ $role ] ) ) {
				unset( $ability_map[ $role ] );
			}
			$log[] = sprintf(
				/* translators: 1: ability name, 2: role slug, 3: other agent name. */
				__( '%1$s for %2$s is already assigned to %3$s.', 'miniorange-secure-mcp-server' ),
				$ability,
				$role,
				isset( $owner['name'] ) ? (string) $owner['name'] : ''
			);
		}
	}

	/**
	 * Counts the roles an import changed, ignoring the wildcard.
	 *
	 * @param array<string, true> $roles_touched Role keys touched during import.
	 * @return int
	 */
	private static function count_roles_touched( array $roles_touched ) {
		unset( $roles_touched['*'] );
		return count( $roles_touched );
	}

	/**
	 * Splits requested sections into ones this build can apply and ones it must skip.
	 *
	 * @param array<string, mixed> $payload Import document.
	 * @param string[]|null        $only    Optional subset.
	 * @return array{apply: string[], skipped_plan: list<array{id:string,reason:string}>}
	 */
	private static function resolve_sections( array $payload, $only ) {
		$raw = isset( $payload['sections'] ) && is_array( $payload['sections'] ) ? $payload['sections'] : array();
		if ( null !== $only && is_array( $only ) ) {
			$want = array();
			foreach ( $only as $id ) {
				$want[ sanitize_key( (string) $id ) ] = true;
			}
			$filtered = array();
			foreach ( $raw as $id ) {
				$id = sanitize_key( (string) $id );
				if ( isset( $want[ $id ] ) ) {
					$filtered[] = $id;
				}
			}
			$raw = $filtered;
		}

		$allowed = array();
		foreach ( self::catalog() as $section ) {
			if ( ! empty( $section['available'] ) ) {
				$allowed[ $section['id'] ] = true;
			}
		}

		$apply   = array();
		$skipped = array();
		$labels  = array(
			'rest_auth' => __( 'REST Auth is not available on this site.', 'miniorange-secure-mcp-server' ),
			'rules'     => __( 'Data rules and approvals are not available on this site.', 'miniorange-secure-mcp-server' ),
		);
		foreach ( $raw as $id ) {
			$id = sanitize_key( (string) $id );
			if ( '' === $id ) {
				continue;
			}
			if ( isset( $allowed[ $id ] ) ) {
				$apply[] = $id;
			} else {
				$skipped[] = array(
					'id'     => $id,
					'reason' => isset( $labels[ $id ] ) ? $labels[ $id ] : sprintf(
						/* translators: %s: section id. */
						__( 'Section "%s" is not available on this plan.', 'miniorange-secure-mcp-server' ),
						$id
					),
				);
			}
		}

		return array(
			'apply'        => array_values( array_unique( $apply ) ),
			'skipped_plan' => $skipped,
		);
	}

	/**
	 * Keeps the requested section ids this build can apply.
	 *
	 * @param string[] $ids Raw ids.
	 * @return string[]
	 */
	private static function sanitize_section_ids( array $ids ) {
		$resolved = self::resolve_sections( array( 'sections' => $ids ), null );
		return $resolved['apply'];
	}

	/**
	 * Section ids available on this site.
	 *
	 * @return string[]
	 */
	private static function all_available_section_ids() {
		$ids = array();
		foreach ( self::catalog() as $section ) {
			if ( ! empty( $section['available'] ) ) {
				$ids[] = $section['id'];
			}
		}
		return $ids;
	}

	/**
	 * Whether any of the needles is among the sections.
	 *
	 * @param string[] $haystack Section ids.
	 * @param string[] $needles  Any of these.
	 * @return bool
	 */
	private static function wants_any( array $haystack, array $needles ) {
		foreach ( $needles as $n ) {
			if ( in_array( $n, $haystack, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Previews the agents, abilities, REST routes and rules sections.
	 *
	 * @param array<string, mixed> $data     Payload data.
	 * @param string[]             $sections Sections.
	 * @param string               $mode     merge|replace (replace lists removals).
	 * @return array<string, mixed>
	 */
	private static function preview_agents( array $data, array $sections, $mode = 'merge' ) {
		$incoming = isset( $data['agents'] ) && is_array( $data['agents'] ) ? $data['agents'] : array();

		$site_roles        = self::known_role_keys();
		$known_abilities   = self::known_ability_names();
		$skipped_abil      = array();
		$skipped_routes    = array();
		$skipped_roles     = array();
		$skipped_agents    = array();
		$agents_change     = array();
		$abil_change       = array();
		$route_change      = array();
		$ability_conflicts = array();
		$seen_norms        = array();
		$added             = 0;
		$updated           = 0;
		$skipped           = 0;

		$want_meta   = in_array( self::SECTION_AGENTS, $sections, true );
		$want_abil   = in_array( self::SECTION_ABILITIES, $sections, true );
		$want_routes = in_array( self::SECTION_REST_ROUTES, $sections, true );
		$want_rules  = in_array( 'rules', $sections, true );

		$file_ability_ctx = ( 'replace' === $mode && $want_abil ) ? self::file_ability_maps_by_norm( $incoming, $known_abilities, $site_roles ) : null;
		$infile_claimed   = array();

		foreach ( $incoming as $row ) {
			if ( ! is_array( $row ) || ! self::agent_row_has_agent_sections( $row, $want_meta, $want_abil, $want_routes, $want_rules ) ) {
				continue;
			}
			$resolved = self::resolve_import_agent_row( $row );
			if ( 'ignore' === $resolved['action'] ) {
				continue;
			}
			$name = $resolved['display_name'];
			$norm = NHI_Store::normalize_agent_name_for_match( $name );
			if ( '' !== $norm ) {
				$seen_norms[ $norm ] = true;
			}

			if ( 'skip' === $resolved['action'] ) {
				++$skipped;
				$skipped_agents[] = array(
					'name'   => $name,
					'reason' => isset( $resolved['skip_reason'] ) ? (string) $resolved['skip_reason'] : '',
				);
				continue;
			}

			if ( 'create' === $resolved['action'] && ! $want_meta ) {
				++$skipped;
				$skipped_agents[] = array(
					'name'   => $name,
					'reason' => __( 'No matching agent on this site. Include AI Agents to create new agents.', 'miniorange-secure-mcp-server' ),
				);
				continue;
			}

			$is_new = 'create' === $resolved['action'];

			if ( $want_meta || $want_abil || $want_routes || $want_rules ) {
				$agents_change[] = array(
					'name'   => $name,
					'status' => $is_new ? 'new' : 'updated',
				);
				if ( $is_new ) {
					++$added;
				} else {
					++$updated;
				}
			}

			if ( $want_abil && isset( $row['role_ability_map'] ) && is_array( $row['role_ability_map'] ) ) {
				$sim_skipped_abil = array();
				$sim_skipped_role = array();
				$sim_map          = self::parse_row_ability_map( $row, $known_abilities, $site_roles, $sim_skipped_abil, $sim_skipped_role );
				if ( is_array( $sim_map ) ) {
					$target_id = ( 'update' === $resolved['action'] && isset( $resolved['target_id'] ) ) ? (int) $resolved['target_id'] : 0;
					self::strip_infile_duplicate_grants( $sim_map, $name, $infile_claimed, $ability_conflicts );
					self::strip_exclusive_conflicts( $target_id, $sim_map, $ability_conflicts, $file_ability_ctx );
					self::register_infile_ability_claims( $sim_map, $name, $infile_claimed );
				}
			}

			if ( $want_abil && isset( $row['role_ability_map'] ) && is_array( $row['role_ability_map'] ) ) {
				foreach ( $row['role_ability_map'] as $role => $abilities ) {
					$role_key = self::sanitize_role_key( $role );
					if ( '' === $role_key || ! is_array( $abilities ) ) {
						continue;
					}
					if ( '*' !== $role_key && ! isset( $site_roles[ $role_key ] ) ) {
						$skipped_roles[ $role_key ] = true;
						continue;
					}
					$kept = false;
					foreach ( $abilities as $ability ) {
						$ability = (string) $ability;
						if ( '*' === $ability || isset( $known_abilities[ $ability ] ) ) {
							$kept = true;
						} else {
							$skipped_abil[ $ability ] = true;
						}
					}
					if ( $kept && '*' !== $role_key ) {
						$abil_change[ $role_key ] = true;
					}
				}
			}

			if ( $want_routes && isset( $row['role_route_map'] ) && is_array( $row['role_route_map'] ) ) {
				foreach ( $row['role_route_map'] as $role => $routes ) {
					$role_key = self::sanitize_role_key( $role );
					if ( '' === $role_key || ! is_array( $routes ) ) {
						continue;
					}
					if ( '*' !== $role_key && ! isset( $site_roles[ $role_key ] ) ) {
						$skipped_roles[ $role_key ] = true;
						continue;
					}
					$kept = false;
					foreach ( $routes as $route ) {
						$normalized = self::filter_route_grant( (string) $route );
						if ( null === $normalized ) {
							$skipped_routes[ (string) $route ] = true;
						} else {
							$kept = true;
						}
					}
					if ( $kept && '*' !== $role_key ) {
						$route_change[ $role_key ] = true;
					}
				}
			}
		}

		$removed_list = array();
		if ( 'replace' === $mode && $want_meta ) {
			foreach ( NHI_Store::list_all() as $nhi ) {
				if ( ! is_array( $nhi ) ) {
					continue;
				}
				$site_norm = NHI_Store::normalize_agent_name_for_match( isset( $nhi['name'] ) ? (string) $nhi['name'] : '' );
				if ( '' === $site_norm || isset( $seen_norms[ $site_norm ] ) ) {
					continue;
				}
				$removed_list[] = array(
					'name' => (string) $nhi['name'],
				);
			}
		}

		return array(
			'agents'            => $agents_change,
			'agents_removed'    => $removed_list,
			'abilities'         => array_keys( $abil_change ),
			'rest_routes'       => array_keys( $route_change ),
			'skipped_abilities' => array_keys( $skipped_abil ),
			'skipped_routes'    => array_keys( $skipped_routes ),
			'skipped_roles'     => array_keys( $skipped_roles ),
			'skipped_agents'    => $skipped_agents,
			'ability_conflicts' => array_values( $ability_conflicts ),
			'summary'           => array(
				'added'         => $added,
				'updated'       => $updated,
				'removed'       => count( $removed_list ),
				'skipped'       => $skipped,
				// Union by key — same role in abilities + routes counts once (matches apply).
				'roles_updated' => self::count_roles_touched( $abil_change + $route_change ),
			),
		);
	}

	/**
	 * Previews the kill switches section.
	 *
	 * @param array<string, mixed> $data Payload data.
	 * @return array{status:string,detail:string,verbs?:array<string,string>}
	 */
	private static function preview_kill_switches( array $data ) {
		if ( ! isset( $data['kill_switches'] ) || ! is_array( $data['kill_switches'] ) ) {
			return array(
				'status' => 'none',
				'detail' => __( 'No changes', 'miniorange-secure-mcp-server' ),
			);
		}
		$before = Rest_Bridge::settings();
		$after  = array(
			'enable_create' => array_key_exists( 'enable_create', $data['kill_switches'] ) ? rest_sanitize_boolean( $data['kill_switches']['enable_create'] ) : $before['enable_create'],
			'enable_update' => array_key_exists( 'enable_update', $data['kill_switches'] ) ? rest_sanitize_boolean( $data['kill_switches']['enable_update'] ) : $before['enable_update'],
			'enable_delete' => array_key_exists( 'enable_delete', $data['kill_switches'] ) ? rest_sanitize_boolean( $data['kill_switches']['enable_delete'] ) : $before['enable_delete'],
		);
		if ( $before === $after ) {
			return array(
				'status' => 'none',
				'detail' => __( 'No changes', 'miniorange-secure-mcp-server' ),
			);
		}
		$parts  = array();
		$labels = array(
			'enable_create' => 'create',
			'enable_update' => 'update',
			'enable_delete' => 'delete',
		);
		foreach ( $labels as $key => $verb ) {
			if ( $before[ $key ] !== $after[ $key ] ) {
				$parts[] = $after[ $key ]
					? sprintf(
						/* translators: %s: create|update|delete. */
						__( '%s on', 'miniorange-secure-mcp-server' ),
						$verb
					)
					: sprintf(
						/* translators: %s: create|update|delete. */
						__( '%s off', 'miniorange-secure-mcp-server' ),
						$verb
					);
			}
		}
		return array(
			'status' => 'changed',
			'detail' => implode( ', ', $parts ),
			'verbs'  => $after,
		);
	}

	/**
	 * Applies the agents, abilities, REST routes and rules sections.
	 *
	 * @param array<string, mixed> $data        Payload data.
	 * @param string[]             $sections    Sections.
	 * @param string               $mode        merge|replace.
	 * @param bool                 $disable_new Force new agents off.
	 * @param array<string, mixed> $apply_opts  trust_file_grants: keep file grants as-is (undo backup).
	 * @return array<string, mixed>|WP_Error
	 */
	private static function apply_agents( array $data, array $sections, $mode, $disable_new, array $apply_opts = array() ) {
		$incoming = isset( $data['agents'] ) && is_array( $data['agents'] ) ? $data['agents'] : array();

		$want_meta   = in_array( self::SECTION_AGENTS, $sections, true );
		$want_abil   = in_array( self::SECTION_ABILITIES, $sections, true );
		$want_routes = in_array( self::SECTION_REST_ROUTES, $sections, true );
		$want_rules  = in_array( 'rules', $sections, true );
		$known       = self::known_ability_names();
		$site_roles  = self::known_role_keys();
		$trust_file  = ! empty( $apply_opts['trust_file_grants'] );

		$added             = 0;
		$updated           = 0;
		$removed           = 0;
		$roles_touched     = array();
		$skipped_abilities = array();
		$skipped_routes    = array();
		$skipped_roles     = array();
		$skipped_agents    = array();
		$ability_conflicts = array();
		$new_names         = array();
		$seen_norms        = array();
		$pending           = array();

		$file_ability_ctx = ( 'replace' === $mode && $want_abil ) ? self::file_ability_maps_by_norm( $incoming, $known, $site_roles, $trust_file ) : null;

		$infile_claimed = array();

		foreach ( $incoming as $row ) {
			if ( ! is_array( $row ) || ! self::agent_row_has_agent_sections( $row, $want_meta, $want_abil, $want_routes, $want_rules ) ) {
				continue;
			}

			$resolved = self::resolve_import_agent_row( $row );
			if ( 'ignore' === $resolved['action'] ) {
				continue;
			}

			$norm = NHI_Store::normalize_agent_name_for_match( $resolved['display_name'] );
			if ( '' !== $norm ) {
				$seen_norms[ $norm ] = true;
			}

			if ( 'skip' === $resolved['action'] ) {
				$skipped_agents[] = array(
					'name'   => $resolved['display_name'],
					'reason' => isset( $resolved['skip_reason'] ) ? (string) $resolved['skip_reason'] : '',
				);
				continue;
			}

			if ( 'create' === $resolved['action'] && ! $want_meta ) {
				$skipped_agents[] = array(
					'name'   => $resolved['display_name'],
					'reason' => __( 'No matching agent on this site. Include AI Agents to create new agents.', 'miniorange-secure-mcp-server' ),
				);
				continue;
			}

			$pending[] = array(
				'row'      => $row,
				'resolved' => $resolved,
			);
		}

		if ( 'replace' === $mode && $want_meta ) {
			foreach ( NHI_Store::list_all() as $nhi ) {
				if ( ! is_array( $nhi ) ) {
					continue;
				}
				$site_norm = NHI_Store::normalize_agent_name_for_match( isset( $nhi['name'] ) ? (string) $nhi['name'] : '' );
				if ( '' === $site_norm || isset( $seen_norms[ $site_norm ] ) ) {
					continue;
				}
				$uuid = isset( $nhi['uuid'] ) ? (string) $nhi['uuid'] : '';
				$id   = '' !== $uuid ? NHI_Store::find_id_by_uuid( $uuid ) : null;
				if ( null !== $id ) {
					NHI_Store::delete( (int) $id );
					++$removed;
				}
			}
		}

		foreach ( $pending as $item ) {
			$row      = $item['row'];
			$resolved = $item['resolved'];

			$ability_map = false;
			$target_id   = ( 'update' === $resolved['action'] && isset( $resolved['target_id'] ) ) ? (int) $resolved['target_id'] : 0;
			if ( $want_abil && array_key_exists( 'role_ability_map', $row ) && is_array( $row['role_ability_map'] ) ) {
				$parsed = self::parse_row_ability_map( $row, $known, $site_roles, $skipped_abilities, $skipped_roles, $trust_file );
				if ( null === $parsed ) {
					$ability_map = false;
				} elseif ( 'replace' === $mode ) {
					$ability_map = $parsed;
					self::strip_infile_duplicate_grants( $ability_map, $resolved['display_name'], $infile_claimed, $ability_conflicts );
					self::strip_exclusive_conflicts( $target_id, $ability_map, $ability_conflicts, $file_ability_ctx );
					if ( $target_id > 0 && ! $trust_file ) {
						$ability_map = self::merge_dormant_ability_grants( $target_id, $ability_map, $known );
					}
					self::register_infile_ability_claims( $ability_map, $resolved['display_name'], $infile_claimed );
				} elseif ( ! empty( $parsed ) ) {
					$ability_map = $parsed;
					self::strip_infile_duplicate_grants( $ability_map, $resolved['display_name'], $infile_claimed, $ability_conflicts );
					self::strip_exclusive_conflicts( $target_id, $ability_map, $ability_conflicts );
					self::register_infile_ability_claims( $ability_map, $resolved['display_name'], $infile_claimed );
					if ( empty( $ability_map ) ) {
						$ability_map = false;
					}
				}
				if ( is_array( $ability_map ) ) {
					foreach ( array_keys( $ability_map ) as $role_key ) {
						if ( '*' !== $role_key ) {
							$roles_touched[ $role_key ] = true;
						}
					}
				}
			}

			$route_map = false;
			if ( $want_routes && array_key_exists( 'role_route_map', $row ) && is_array( $row['role_route_map'] ) ) {
				$parsed_routes = self::parse_row_route_map( $row, $site_roles, $skipped_routes, $skipped_roles );
				if ( false === $parsed_routes || null === $parsed_routes ) {
					$route_map = false;
				} elseif ( 'merge' === $mode && empty( $parsed_routes ) ) {
					$route_map = false;
				} else {
					$route_map = $parsed_routes;
					if ( 'replace' === $mode && $target_id > 0 && ! $trust_file ) {
						$route_map = self::merge_dormant_route_grants( $target_id, $route_map );
					}
				}
				if ( is_array( $route_map ) ) {
					foreach ( array_keys( $route_map ) as $role_key ) {
						if ( '*' !== $role_key ) {
							$roles_touched[ $role_key ] = true;
						}
					}
				}
			}

			if ( 'update' === $resolved['action'] ) {
				$id = isset( $resolved['target_id'] ) ? (int) $resolved['target_id'] : 0;
				if ( $id <= 0 ) {
					return new WP_Error( 'mosmcp_ie_agent_missing', __( 'Could not update an imported agent.', 'miniorange-secure-mcp-server' ), array( 'status' => 500 ) );
				}
				$updates = array();
				if ( $want_meta && array_key_exists( 'is_enabled', $row ) ) {
					$enabled_from_file = rest_sanitize_boolean( $row['is_enabled'] );
					// "Keep new agents off" must not flip agents on during a retry update.
					if ( ! $disable_new || ! $enabled_from_file ) {
						$updates['is_enabled'] = $enabled_from_file;
					}
				}
				if ( false !== $ability_map ) {
					$updates['role_ability_map'] = $ability_map;
				}
				if ( false !== $route_map ) {
					$updates['role_route_map'] = $route_map;
				}
				if ( ! empty( $updates ) ) {
					$grant_mode = 'merge' === $mode ? 'merge' : 'replace';
					if ( ! NHI_Store::update( $id, $updates, $grant_mode ) ) {
						return new WP_Error( 'mosmcp_ie_agent_update', __( 'Could not update an imported agent.', 'miniorange-secure-mcp-server' ), array( 'status' => 500 ) );
					}
					++$updated;
				}
			} else {
				$create = array(
					'name' => $resolved['display_name'],
				);
				if ( isset( $resolved['legacy_uuid'] ) && is_string( $resolved['legacy_uuid'] ) && wp_is_uuid( $resolved['legacy_uuid'] ) ) {
					$create['uuid'] = $resolved['legacy_uuid'];
				} elseif ( isset( $row['uuid'] ) && is_string( $row['uuid'] ) && wp_is_uuid( $row['uuid'] ) && null === NHI_Store::find_id_by_uuid( $row['uuid'] ) ) {
					$create['uuid'] = $row['uuid'];
				}
				if ( $disable_new ) {
					$create['is_enabled'] = false;
				} elseif ( $want_meta && array_key_exists( 'is_enabled', $row ) ) {
					$create['is_enabled'] = rest_sanitize_boolean( $row['is_enabled'] );
				}
				if ( false !== $ability_map && ! empty( $ability_map ) ) {
					$create['role_ability_map'] = $ability_map;
				}
				if ( false !== $route_map && ! empty( $route_map ) ) {
					$create['role_route_map'] = $route_map;
				}
				$created = NHI_Store::create( $create );
				if ( ! $created ) {
					return new WP_Error( 'mosmcp_ie_agent_create', __( 'Could not create an imported agent.', 'miniorange-secure-mcp-server' ), array( 'status' => 500 ) );
				}
				++$added;
				$new_names[] = $resolved['display_name'];
			}
		}

		return array(
			'added'             => $added,
			'updated'           => $updated,
			'removed'           => $removed,
			'roles_updated'     => self::count_roles_touched( $roles_touched ),
			'skipped_abilities' => array_keys( $skipped_abilities ),
			'skipped_routes'    => array_keys( $skipped_routes ),
			'skipped_roles'     => array_keys( $skipped_roles ),
			'skipped_agents'    => $skipped_agents,
			'ability_conflicts' => array_values( $ability_conflicts ),
			'new_names'         => $new_names,
		);
	}

	/**
	 * Ability names registered on this site.
	 *
	 * @return array<string, true>
	 */
	private static function known_ability_names() {
		$out = array();
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return $out;
		}
		foreach ( wp_get_abilities() as $ability ) {
			if ( is_object( $ability ) && method_exists( $ability, 'get_name' ) ) {
				$out[ (string) $ability->get_name() ] = true;
			}
		}
		return $out;
	}

	/**
	 * Recursively drops forbidden secret keys from a payload (exact key match only).
	 *
	 * @param mixed $value Any value.
	 * @return mixed
	 */
	public static function scrub_secrets( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$out = array();
		foreach ( $value as $key => $child ) {
			$key_l = is_string( $key ) ? strtolower( str_replace( array( '-', ' ' ), '_', $key ) ) : '';
			// Exact only — prefix matching would strip JWT fields like token_route / password_field.
			if ( '' !== $key_l && in_array( $key_l, self::FORBIDDEN_KEYS, true ) ) {
				continue;
			}
			$out[ $key ] = self::scrub_secrets( $child );
		}
		return $out;
	}

	/**
	 * Normalizes a route grant; drops only invalid/blocked ones (same rules as the agent UI).
	 *
	 * @param string $route Grant as stored in the file.
	 * @return string|null Normalized grant, or null when skipped.
	 */
	private static function filter_route_grant( $route ) {
		$normalized = Rest_Bridge::normalize_grant( (string) $route );
		return '' === $normalized ? null : $normalized;
	}

	/**
	 * Path template from a normalized "METHOD /path" grant.
	 *
	 * @param string $normalized_grant Grant after {@see filter_route_grant()}.
	 * @return string
	 */
	private static function route_template_from_grant( $normalized_grant ) {
		$parts = preg_split( '/\s+/', trim( (string) $normalized_grant ), 2 );
		if ( ! is_array( $parts ) || 2 !== count( $parts ) ) {
			return '';
		}
		return Route_Registry::normalize_path( $parts[1] );
	}

	/**
	 * Whether a stored grant is for routes not live now (inactive plugin), not a broad wildcard.
	 *
	 * Wildcard grants (e.g. `* /wp/v2/*`) must not be kept on replace when registered
	 * templates still match; find_by_template() never matches a trailing `/*` path.
	 *
	 * @param string $normalized_grant Normalized "METHOD /path" grant.
	 * @return bool
	 */
	private static function route_grant_is_dormant( $normalized_grant ) {
		$template = self::route_template_from_grant( $normalized_grant );
		if ( '' === $template ) {
			return false;
		}
		if ( null !== Route_Registry::find_by_template( $template ) ) {
			return false;
		}
		foreach ( Route_Registry::routes() as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['template'] ) ) {
				continue;
			}
			$tpl     = (string) $entry['template'];
			$methods = array( 'GET', 'POST', 'PUT', 'PATCH', 'DELETE' );
			if ( isset( $entry['accepts'] ) && is_array( $entry['accepts'] ) ) {
				$methods = array_values( array_unique( array_merge( $methods, array_keys( $entry['accepts'] ) ) ) );
			}
			foreach ( $methods as $method ) {
				$method = strtoupper( (string) $method );
				if ( Rest_Bridge::grant_matches( $normalized_grant, $tpl, $method ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Keeps the wildcard role; sanitizes normal role slugs.
	 *
	 * @param mixed $role Role key.
	 * @return string
	 */
	private static function sanitize_role_key( $role ) {
		$role = (string) $role;
		if ( '*' === $role ) {
			return '*';
		}
		return sanitize_key( $role );
	}

	/**
	 * Role keys defined on this site.
	 *
	 * @return array<string, true>
	 */
	private static function known_role_keys() {
		$out      = array();
		$wp_roles = wp_roles();
		if ( $wp_roles && is_array( $wp_roles->roles ) ) {
			foreach ( array_keys( $wp_roles->roles ) as $role ) {
				$out[ (string) $role ] = true;
			}
		}
		return $out;
	}

	/**
	 * Builds the post-import checklist (ticket finish steps).
	 *
	 * @param array<string, mixed> $result      Import result.
	 * @param bool                 $disable_new New agents left off.
	 * @param array<string, mixed> $payload     Import document.
	 * @return array<string, mixed>
	 */
	private static function append_finish_steps( array $result, $disable_new, array $payload ) {
		if ( ! isset( $result['finish_steps'] ) || ! is_array( $result['finish_steps'] ) ) {
			$result['finish_steps'] = array();
		}

		if ( ! empty( $result['new_agent_names'] ) && $disable_new ) {
			$names = $result['new_agent_names'];
			$count = count( $names );
			if ( 1 === $count ) {
				$desc = sprintf(
					/* translators: %s: agent name. */
					__( '%s is off until you turn it on.', 'miniorange-secure-mcp-server' ),
					(string) $names[0]
				);
			} else {
				$desc = sprintf(
					/* translators: %s: comma-separated agent names. */
					__( '%s are off until you turn them on.', 'miniorange-secure-mcp-server' ),
					implode( ', ', $names )
				);
			}
			$result['finish_steps'][] = array(
				'id'          => 'enable_agents',
				'title'       => _n(
					'Review and switch on the new agent.',
					'Review and switch on the new agents.',
					$count,
					'miniorange-secure-mcp-server'
				),
				'description' => $desc,
				'href'        => '/nhi',
				'label'       => __( 'Open AI Agents', 'miniorange-secure-mcp-server' ),
			);
		}

		$skipped_roles      = isset( $result['skipped']['roles'] ) && is_array( $result['skipped']['roles'] ) ? $result['skipped']['roles'] : array();
		$skipped_rest_auth  = isset( $result['skipped']['rest_auth'] ) && is_array( $result['skipped']['rest_auth'] ) ? $result['skipped']['rest_auth'] : array();
		$skipped_rules      = isset( $result['skipped']['rules'] ) && is_array( $result['skipped']['rules'] ) ? $result['skipped']['rules'] : array();
		$skipped_approvals  = isset( $result['skipped']['approval_policies'] ) && is_array( $result['skipped']['approval_policies'] ) ? $result['skipped']['approval_policies'] : array();
		$skipped_agents_fin = isset( $result['skipped']['agents'] ) && is_array( $result['skipped']['agents'] ) ? $result['skipped']['agents'] : array();
		$ability_conflicts  = isset( $result['skipped']['ability_conflicts'] ) && is_array( $result['skipped']['ability_conflicts'] )
			? $result['skipped']['ability_conflicts']
			: array();
		$has_skips          = ! empty( $result['skipped']['abilities'] )
			|| ! empty( $result['skipped']['rest_routes'] )
			|| ! empty( $skipped_roles )
			|| ! empty( $skipped_rest_auth )
			|| ! empty( $skipped_rules )
			|| ! empty( $skipped_approvals )
			|| ! empty( $skipped_agents_fin )
			|| ! empty( $ability_conflicts );

		if ( $has_skips ) {
			$bits = array();
			if ( ! empty( $result['skipped']['abilities'] ) ) {
				$bits[] = sprintf(
					/* translators: %d: count. */
					_n( '%d ability', '%d abilities', count( $result['skipped']['abilities'] ), 'miniorange-secure-mcp-server' ),
					count( $result['skipped']['abilities'] )
				);
			}
			if ( ! empty( $result['skipped']['rest_routes'] ) ) {
				$bits[] = sprintf(
					/* translators: %d: count. */
					_n( '%d route', '%d routes', count( $result['skipped']['rest_routes'] ), 'miniorange-secure-mcp-server' ),
					count( $result['skipped']['rest_routes'] )
				);
			}
			if ( ! empty( $skipped_roles ) ) {
				$bits[] = sprintf(
					/* translators: %d: count. */
					_n( '%d role', '%d roles', count( $skipped_roles ), 'miniorange-secure-mcp-server' ),
					count( $skipped_roles )
				);
			}
			if ( ! empty( $skipped_rest_auth ) ) {
				$bits[] = sprintf(
					/* translators: %d: count. */
					_n( '%d REST Auth profile', '%d REST Auth profiles', count( $skipped_rest_auth ), 'miniorange-secure-mcp-server' ),
					count( $skipped_rest_auth )
				);
			}
			if ( ! empty( $skipped_agents_fin ) ) {
				$bits[] = sprintf(
					/* translators: %d: count. */
					_n( '%d agent skipped', '%d agents skipped', count( $skipped_agents_fin ), 'miniorange-secure-mcp-server' ),
					count( $skipped_agents_fin )
				);
			}
			if ( ! empty( $skipped_rules ) ) {
				$bits[] = sprintf(
					/* translators: %d: count. */
					_n( '%d data rule', '%d data rules', count( $skipped_rules ), 'miniorange-secure-mcp-server' ),
					count( $skipped_rules )
				);
			}
			if ( ! empty( $skipped_approvals ) ) {
				$bits[] = sprintf(
					/* translators: %d: count. */
					_n( '%d approval policy', '%d approval policies', count( $skipped_approvals ), 'miniorange-secure-mcp-server' ),
					count( $skipped_approvals )
				);
			}
			if ( ! empty( $ability_conflicts ) ) {
				$bits[] = sprintf(
					/* translators: %d: count. */
					_n( '%d ability already owned by another agent', '%d abilities already owned by another agent', count( $ability_conflicts ), 'miniorange-secure-mcp-server' ),
					count( $ability_conflicts )
				);
			}
			$detail_lines = array();
			foreach ( $ability_conflicts as $line ) {
				if ( is_string( $line ) && '' !== $line ) {
					$detail_lines[] = $line;
				}
			}
			foreach ( $skipped_rest_auth as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$label  = isset( $row['label'] ) ? (string) $row['label'] : ( isset( $row['id'] ) ? (string) $row['id'] : '' );
				$reason = isset( $row['reason'] ) ? (string) $row['reason'] : '';
				if ( '' !== $label || '' !== $reason ) {
					$detail_lines[] = trim( $label . ( '' !== $reason ? ': ' . $reason : '' ) );
				}
			}
			foreach ( $skipped_rules as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$name   = isset( $row['name'] ) ? (string) $row['name'] : '';
				$reason = isset( $row['reason'] ) ? (string) $row['reason'] : '';
				if ( '' !== $name || '' !== $reason ) {
					$detail_lines[] = trim( $name . ( '' !== $reason ? ': ' . $reason : '' ) );
				}
			}
			foreach ( $skipped_approvals as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$name   = isset( $row['name'] ) ? (string) $row['name'] : '';
				$reason = isset( $row['reason'] ) ? (string) $row['reason'] : '';
				if ( '' !== $name || '' !== $reason ) {
					$detail_lines[] = trim( $name . ( '' !== $reason ? ': ' . $reason : '' ) );
				}
			}
			$description = sprintf(
				/* translators: %s: list of skipped kinds. */
				__( 'Skipped: %s. Install the missing plugins or create those roles, then re-import if you need them.', 'miniorange-secure-mcp-server' ),
				implode( ', ', $bits )
			);
			if ( ! empty( $detail_lines ) ) {
				$description .= ' ' . implode( ' · ', array_slice( $detail_lines, 0, 8 ) );
				if ( count( $detail_lines ) > 8 ) {
					$description .= ' …';
				}
			}
			$result['finish_steps'][] = array(
				'id'          => 'match_plugins_roles',
				'title'       => __( 'Match plugins and roles on this site.', 'miniorange-secure-mcp-server' ),
				'description' => $description,
				'href'        => '/nhi',
				'label'       => __( 'Open AI Agents', 'miniorange-secure-mcp-server' ),
			);
		}

		$result['finish_steps'][] = array(
			'id'          => 'reconnect_ai',
			'title'       => __( 'Reconnect AI clients to this site.', 'miniorange-secure-mcp-server' ),
			'description' => __( 'Each person still signs in and allows access on this WordPress site. Import does not move OAuth client sessions.', 'miniorange-secure-mcp-server' ),
			'href'        => '/dashboard',
			'label'       => __( 'Open Dashboard', 'miniorange-secure-mcp-server' ),
		);

		if ( ! empty( $result['needs_secrets'] ) ) {
			$has_rest_step = false;
			foreach ( $result['finish_steps'] as $step ) {
				if ( isset( $step['id'] ) && 'rest_auth_secrets' === $step['id'] ) {
					$has_rest_step = true;
					break;
				}
			}
			if ( ! $has_rest_step ) {
				$result['finish_steps'][] = array(
					'id'          => 'rest_auth_secrets',
					'title'       => __( 'Re-enter REST Auth secrets and reconnect OAuth.', 'miniorange-secure-mcp-server' ),
					'description' => __( 'Secrets are never in the export file. For OAuth auth-code profiles, also register this site\'s redirect URI on the identity provider.', 'miniorange-secure-mcp-server' ),
					'href'        => '/rest-auth',
					'label'       => __( 'Open API Credentials', 'miniorange-secure-mcp-server' ),
				);
			}
		}

		if ( ! empty( $result['profiles_removed'] ) ) {
			$result['finish_steps'][] = array(
				'id'          => 'undo_secrets_warn',
				'title'       => __( 'Undo cannot restore deleted secrets.', 'miniorange-secure-mcp-server' ),
				'description' => __( 'Replace removed some REST Auth profiles. A later Undo restores the profile shape from the backup file, but sealed secrets stay gone — re-enter them if you undo.', 'miniorange-secure-mcp-server' ),
				'href'        => '/rest-auth',
				'label'       => __( 'Open API Credentials', 'miniorange-secure-mcp-server' ),
			);
		}

		unset( $payload );

		return $result;
	}

	/**
	 * Adds an entry to the import history, keeping the newest HISTORY_MAX.
	 *
	 * @param array<string, mixed> $entry History row.
	 * @return void
	 */
	private static function push_history( array $entry ) {
		$history = self::history();
		array_unshift( $history, $entry );
		$history = array_slice( $history, 0, self::HISTORY_MAX );
		update_option( self::HISTORY_OPTION, $history, false );
	}

	/**
	 * The current user's login, or '' when logged out.
	 *
	 * @return string
	 */
	private static function current_user_login() {
		$user = wp_get_current_user();
		return ( $user && $user->exists() ) ? (string) $user->user_login : '';
	}
}
