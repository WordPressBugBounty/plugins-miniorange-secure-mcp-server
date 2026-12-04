<?php
/**
 * UpdraftPlus ability pack: backup status and history, on-demand and
 * pre-change backups, progress, logs, schedule and remote copies. Every
 * ability is built only on UpdraftPlus's own records and functions.
 *
 * Every ability is administrator-only (manage_options, plus manage_network on
 * multisite, plus UpdraftPlus's own user_can_manage() check). Every change needs confirm set to true. Restores, remote storage
 * setup, encryption settings and licences are deliberately out of scope, and
 * no output ever contains credentials, remote storage details or server paths.
 *
 * @package Mosmcp_Abilities_Library
 */

namespace MoSMCP\Abilities\Packs\Updraftplus;

use MoSMCP\Abilities\Ability;
use MoSMCP\Abilities\Ability_Pack;
use MoSMCP\Abilities\Packs\Core\Support\Core_Schema as Schema;
use MoSMCP\Abilities\Packs\Site\Site_Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * This library authors every translatable string under its own fixed text domain
 * ('mosmcp-abilities'). The host plugin remaps them to its own text domain at
 * runtime via Abilities_Library::init(). The domain therefore intentionally will
 * not match any host plugin's slug, so the text-domain-mismatch check is disabled
 * for this file (the library's phpcs.xml.dist allows the domain on the CLI; this
 * directive covers IDE and Plugin Check runs that don't read that ruleset).
 */
// phpcs:disable WordPress.WP.I18n.TextDomainMismatch

/**
 * Class Updraftplus_Pack
 */
class Updraftplus_Pack extends Ability_Pack {

	/**
	 * Ability category slug.
	 */
	const CATEGORY = 'mosmcp-updraftplus';

	/**
	 * Ability category for UpdraftPlus abilities.
	 *
	 * @return array Category definition.
	 */
	public function category() {
		return array(
			'slug'        => self::CATEGORY,
			'label'       => __( 'UpdraftPlus Backups', 'mosmcp-abilities' ),
			'description' => __( 'See backup history and where backups were set to be sent, start or cancel backups (including a labelled backup before a risky change), follow progress and logs, and adjust the schedule.', 'mosmcp-abilities' ),
		);
	}

	/**
	 * UpdraftPlus defines UPDRAFTPLUS_DIR as its main file loads.
	 *
	 * @return string
	 */
	public function dependency() {
		return 'UPDRAFTPLUS_DIR';
	}

	/**
	 * Requires the constant and the UpdraftPlus objects the providers call.
	 *
	 * @return bool
	 */
	public function is_available() {
		return parent::is_available() && Updraftplus_Support::core_loaded();
	}

	/**
	 * The UpdraftPlus abilities.
	 *
	 * @return Ability[]
	 */
	public function abilities() {
		return array(
			$this->get_status(),
			$this->list_backups(),
			$this->get_backup(),
			$this->get_backup_progress(),
			$this->start_backup(),
			$this->delete_backup(),
			$this->get_schedule(),
			$this->update_schedule(),
			$this->get_backup_log(),
			$this->cancel_backup(),
			$this->list_remote_copies(),
			$this->backup_before_change(),
		);
	}

	/**
	 * Builds an ability with this pack's shared gate and category.
	 *
	 * @param string               $name Authored name.
	 * @param array<string, mixed> $args Definition.
	 * @return Ability
	 */
	private static function make( $name, array $args ) {
		return new Ability(
			$name,
			array_merge(
				array(
					'category'         => self::CATEGORY,
					'capability'       => 'manage_options',
					'permission_extra' => Updraftplus_Support::permission_gate(),
				),
				$args
			)
		);
	}

	/**
	 * Notes list schema.
	 *
	 * @return array<string, mixed>
	 */
	private static function notes() {
		return Schema::arr( Schema::str() );
	}

	/**
	 * The shared confirm input.
	 *
	 * @param string $description Description.
	 * @return array<string, mixed>
	 */
	private static function confirm_prop( $description ) {
		return Schema::boolean( $description, array( 'default' => false ) );
	}

	/**
	 * The shared backup_id input.
	 *
	 * @param string $description Description.
	 * @return array<string, mixed>
	 */
	private static function backup_id_prop( $description ) {
		return Schema::str( $description, array( 'maxLength' => 20 ) );
	}

	/**
	 * The shared job_id input.
	 *
	 * @param string $description Description.
	 * @return array<string, mixed>
	 */
	private static function job_id_prop( $description ) {
		return Schema::str(
			$description,
			array(
				'minLength' => 12,
				'maxLength' => 12,
			)
		);
	}

	/**
	 * The shared "what to back up" input.
	 *
	 * @return array<string, mixed>
	 */
	private static function what_prop() {
		return Schema::str(
			__( 'all (files and database, the default), files, or database.', 'mosmcp-abilities' ),
			array(
				'enum'    => array_keys( Updraftplus_Support::BACKUPNOW_HOOKS ),
				'default' => 'all',
			)
		);
	}

	/**
	 * Properties of a backup set summary.
	 *
	 * @return array<string, mixed>
	 */
	private static function set_props() {
		return array(
			'backup_id'          => Schema::str( __( 'The set\'s ID (its timestamp). Pass it to the other backup abilities.', 'mosmcp-abilities' ) ),
			'job_id'             => Schema::str( __( 'The job that created it; also its log ID.', 'mosmcp-abilities' ) ),
			'created_at'         => Schema::str(),
			'label'              => Schema::str(),
			'components'         => Schema::arr( Schema::str(), __( 'database, plugins, themes, uploads, others, ...', 'mosmcp-abilities' ) ),
			'includes_database'  => Schema::boolean(),
			'total_size_bytes'   => Schema::int(),
			'file_count'         => Schema::int(),
			'local_files'        => Schema::int( __( 'How many of its archives are still on this server.', 'mosmcp-abilities' ) ),
			'remote_storage'     => Schema::arr( Schema::str(), __( 'Remote destinations it was set to be sent to. UpdraftPlus records these before uploading and does not update them if the upload fails; see upload_unconfirmed.', 'mosmcp-abilities' ) ),
			'local_only'         => Schema::boolean( __( 'True when it was never set to be sent off this server.', 'mosmcp-abilities' ) ),
			'upload_unconfirmed' => Schema::boolean( __( 'True when it was set to be sent to remote storage but there is no sign the upload finished (its archives are still here although UpdraftPlus deletes them after uploading, or its log has no completion line). It may exist only on this server.', 'mosmcp-abilities' ) ),
			'always_keep'        => Schema::boolean( __( 'Exempt from retention pruning.', 'mosmcp-abilities' ) ),
			'automatic'          => Schema::boolean( __( 'Made automatically before an update.', 'mosmcp-abilities' ) ),
			'incremental'        => Schema::boolean(),
		);
	}

	/**
	 * Schema of one job's progress.
	 *
	 * @return array<string, mixed>
	 */
	private static function job_schema() {
		return Schema::object(
			array(
				'job_id'                 => Schema::str(),
				'backup_id'              => Schema::str( __( 'The finished backup\'s backup_id, once it is in the history; pass it to mosmcp/updraftplus-get-backup.', 'mosmcp-abilities' ) ),
				'state'                  => Schema::str( __( 'queued, running or finished.', 'mosmcp-abilities' ) ),
				'label'                  => Schema::str(),
				'started_at'             => Schema::str(),
				'stage'                  => Schema::str(),
				'stage_label'            => Schema::str(),
				'percent'                => Schema::int( __( 'Rough overall progress, 0-100.', 'mosmcp-abilities' ) ),
				'detail'                 => Schema::str( __( 'Current component, table or file being uploaded.', 'mosmcp-abilities' ) ),
				'seconds_since_activity' => Schema::int( __( '-1 when unknown.', 'mosmcp-abilities' ) ),
				'resumption'             => Schema::int( __( 'How many times UpdraftPlus has resumed the job; long backups run in several passes.', 'mosmcp-abilities' ) ),
				'next_event_in_seconds'  => Schema::int(),
				'possibly_stalled'       => Schema::boolean(),
				'succeeded'              => Schema::str( __( 'yes, no or unknown; meaningful once finished.', 'mosmcp-abilities' ) ),
			)
		);
	}

	/**
	 * Schema of a queued backup.
	 *
	 * @return array<string, mixed>
	 */
	private static function queued_schema() {
		return Schema::object(
			array(
				'job_id'         => Schema::str( __( 'Track the backup with this ID.', 'mosmcp-abilities' ) ),
				'queued'         => Schema::boolean(),
				'what'           => Schema::str(),
				'label'          => Schema::str(),
				'send_to_remote' => Schema::boolean(),
				'notes'          => self::notes(),
			),
			array( 'job_id', 'queued' )
		);
	}

	/**
	 * Schema of the schedule state.
	 *
	 * @return array<string, mixed>
	 */
	private static function schedule_props() {
		return array(
			'files_interval'       => Schema::str( __( 'manual, every4hours, every8hours, twicedaily, daily, weekly, fortnightly or monthly.', 'mosmcp-abilities' ) ),
			'database_interval'    => Schema::str(),
			'retain_files'         => Schema::int( __( 'File backups kept before the oldest is deleted.', 'mosmcp-abilities' ) ),
			'retain_database'      => Schema::int(),
			'next_files_backup'    => Schema::str( __( 'Empty when nothing is queued.', 'mosmcp-abilities' ) ),
			'next_database_backup' => Schema::str(),
		);
	}

	// ---------------------------------------------------------------------
	// Planned abilities.
	// ---------------------------------------------------------------------

	/**
	 * Defines mosmcp/updraftplus-get-status.
	 *
	 * @return Ability
	 */
	private function get_status() {
		return self::make(
			'mosmcp/updraftplus-get-status',
			array(
				'label'         => __( 'Get UpdraftPlus Backup Status', 'mosmcp-abilities' ),
				'description'   => __( 'Overall backup state: whether UpdraftPlus is set up, the files and database schedules, which remote storage is connected (names only, never credentials), how many backups exist, the newest backup, how the last job went, running jobs and the last log message. Read-only. Start here for any backup question. Also known as: backup status, are backups set up, UpdraftPlus overview.', 'mosmcp-abilities' ),
				'annotations'   => Site_Support::annotations( true, false, true, false ),
				'execute'       => array( Updraftplus_Backup_Provider::class, 'get_status' ),
				'input_schema'  => Schema::object( array() ),
				'output_schema' => Schema::object(
					array(
						'updraftplus_version'       => Schema::str(),
						'configured'                => Schema::boolean(),
						'schedule'                  => Schema::object(
							array(
								'files'    => Schema::str(),
								'database' => Schema::str(),
							)
						),
						'remote_storage'            => Schema::arr( Schema::str() ),
						'backup_count'              => Schema::int(),
						'latest_backup'             => Schema::object( self::set_props() ),
						'last_job'                  => Schema::object(
							array(
								'job_id'        => Schema::str(),
								'started_at'    => Schema::str( __( 'When the last job started.', 'mosmcp-abilities' ) ),
								'succeeded'     => Schema::boolean(),
								'error_count'   => Schema::int(),
								'warning_count' => Schema::int(),
							)
						),
						'running_jobs'              => Schema::arr( Schema::str() ),
						'backup_dir_writable'       => Schema::boolean(),
						'delete_local_after_upload' => Schema::boolean( __( 'When true, local copies are removed once uploaded, by design.', 'mosmcp-abilities' ) ),
						'last_log_message'          => Schema::str(),
						'notes'                     => self::notes(),
					),
					array( 'configured', 'schedule', 'remote_storage', 'backup_count' )
				),
			)
		);
	}

	/**
	 * Defines mosmcp/updraftplus-list-backups.
	 *
	 * @return Ability
	 */
	private function list_backups() {
		return self::make(
			'mosmcp/updraftplus-list-backups',
			array(
				'label'         => __( 'List UpdraftPlus Backups', 'mosmcp-abilities' ),
				'description'   => __( 'Lists every backup set (restore point), newest first: when it was made, its label, which parts it contains, size, whether it is still on this server and where else it was sent. Read-only. Also known as: backup history, restore points, existing backups, list backups.', 'mosmcp-abilities' ),
				'annotations'   => Site_Support::annotations( true, false, true, false ),
				'execute'       => array( Updraftplus_Backup_Provider::class, 'list_backups' ),
				'input_schema'  => Schema::object(
					array(
						'per_page' => Schema::int(
							__( 'Maximum backups to return.', 'mosmcp-abilities' ),
							array(
								'default' => 20,
								'minimum' => 1,
								'maximum' => 100,
							)
						),
						'offset'   => Schema::int(
							__( 'Backups to skip, for paging.', 'mosmcp-abilities' ),
							array(
								'default' => 0,
								'minimum' => 0,
							)
						),
					)
				),
				'output_schema' => Schema::object(
					array(
						'total'   => Schema::int(),
						'showing' => Schema::int(),
						'offset'  => Schema::int(),
						'backups' => Schema::arr( Schema::object( self::set_props() ) ),
						'notes'   => self::notes(),
					),
					array( 'total', 'backups' )
				),
			)
		);
	}

	/**
	 * Defines mosmcp/updraftplus-get-backup.
	 *
	 * @return Ability
	 */
	private function get_backup() {
		return self::make(
			'mosmcp/updraftplus-get-backup',
			array(
				'label'         => __( 'Get UpdraftPlus Backup Details', 'mosmcp-abilities' ),
				'description'   => __( 'Details of one backup set: every archive by component and part number with its size, whether it is still on this server, whether a checksum was recorded and whether it is encrypted, plus where it was set to be sent and whether that upload is confirmed. Never file names or server paths. Read-only. Also known as: what is in this backup, backup contents, backup details.', 'mosmcp-abilities' ),
				'annotations'   => Site_Support::annotations( true, false, true, false ),
				'execute'       => array( Updraftplus_Backup_Provider::class, 'get_backup' ),
				'input_schema'  => Schema::object(
					array(
						'backup_id' => self::backup_id_prop( __( 'backup_id from mosmcp/updraftplus-list-backups (or its job_id). Omit or send "latest" for the newest backup.', 'mosmcp-abilities' ) ),
					)
				),
				'output_schema' => Schema::object(
					array_merge(
						self::set_props(),
						array(
							'files'              => Schema::arr(
								Schema::object(
									array(
										'component'      => Schema::str(),
										'part'           => Schema::int( __( 'Archive number within the component, from 1; large components are split into several.', 'mosmcp-abilities' ) ),
										'size_bytes'     => Schema::int(),
										'stored_locally' => Schema::boolean(),
										'has_checksum'   => Schema::boolean(),
										'encrypted'      => Schema::boolean(),
									)
								)
							),
							'created_by_version' => Schema::str(),
							'multisite'          => Schema::boolean(),
							'log_available'      => Schema::boolean(),
							'notes'              => self::notes(),
						)
					),
					array( 'backup_id', 'files' )
				),
			)
		);
	}

	/**
	 * Defines mosmcp/updraftplus-get-backup-progress.
	 *
	 * @return Ability
	 */
	private function get_backup_progress() {
		return self::make(
			'mosmcp/updraftplus-get-backup-progress',
			array(
				'label'         => __( 'Get UpdraftPlus Backup Progress', 'mosmcp-abilities' ),
				'description'   => __( 'Progress of a backup job: queued, running or finished, the current stage (archiving files, database, uploading, pruning), a rough percentage, seconds since its last activity, whether it looks stalled, and once finished whether it succeeded. Omit job_id to see every running job. Read-only. Also known as: is the backup done, backup progress, backup running.', 'mosmcp-abilities' ),
				'annotations'   => Site_Support::annotations( true, false, true, false ),
				'execute'       => array( Updraftplus_Backup_Provider::class, 'get_backup_progress' ),
				'input_schema'  => Schema::object(
					array(
						'job_id' => self::job_id_prop( __( 'Optional. The job_id returned when the backup was started.', 'mosmcp-abilities' ) ),
					)
				),
				'output_schema' => Schema::object(
					array(
						'running' => Schema::int( __( 'Jobs still queued or running among those returned.', 'mosmcp-abilities' ) ),
						'jobs'    => Schema::arr( self::job_schema() ),
						'notes'   => self::notes(),
					),
					array( 'running', 'jobs' )
				),
			)
		);
	}

	/**
	 * Defines mosmcp/updraftplus-start-backup.
	 *
	 * @return Ability
	 */
	private function start_backup() {
		return self::make(
			'mosmcp/updraftplus-start-backup',
			array(
				'label'         => __( 'Start UpdraftPlus Backup', 'mosmcp-abilities' ),
				'description'   => __( 'Starts a manual backup now (works on the free edition): files and database, files only or database only, sent to the configured remote storage unless skip_remote is set. It runs in the background and returns a job_id to track with mosmcp/updraftplus-get-backup-progress. When it finishes, UpdraftPlus deletes the oldest backups past the retention limit, from this server and from remote storage (from this server only when skip_remote is set); the confirmation states the limit. Refuses while another backup runs. Needs confirm set to true. For a rollback point before an update or edit, prefer mosmcp/updraftplus-backup-before-change. Also known as: back up now, run a backup, take a backup.', 'mosmcp-abilities' ),
				'annotations'   => Site_Support::annotations( false, true, false, true ),
				'execute'       => array( Updraftplus_Backup_Provider::class, 'start_backup' ),
				'input_schema'  => Schema::object(
					array(
						'what'        => self::what_prop(),
						'skip_remote' => Schema::boolean( __( 'Keep this backup on this server only, even if remote storage is configured.', 'mosmcp-abilities' ), array( 'default' => false ) ),
						'always_keep' => Schema::boolean( __( 'Exempt this backup from automatic deletion by the retention setting.', 'mosmcp-abilities' ), array( 'default' => false ) ),
						'confirm'     => self::confirm_prop( __( 'Must be true. The backup uses server resources for several minutes, and the oldest backups past the retention limit are then deleted, including their remote copies.', 'mosmcp-abilities' ) ),
					)
				),
				'output_schema' => self::queued_schema(),
			)
		);
	}

	/**
	 * Defines mosmcp/updraftplus-delete-backup.
	 *
	 * @return Ability
	 */
	private function delete_backup() {
		return self::make(
			'mosmcp/updraftplus-delete-backup',
			array(
				'label'         => __( 'Delete Local Backup Files', 'mosmcp-abilities' ),
				'description'   => __( 'Frees disk space by deleting a backup set from this server using UpdraftPlus\'s own deletion: its local archives and log are deleted and it is removed from UpdraftPlus\'s list of backups. Copies in remote storage are never deleted; UpdraftPlus\'s "Rescan remote storage" lists them again. When the set exists only on this server, or its upload to remote storage is not confirmed, the confirmation says the restore point may be gone. Refuses backups marked "Always keep" and backups still being made. Needs confirm set to true. Also known as: delete a backup, free disk space, remove old backup.', 'mosmcp-abilities' ),
				'annotations'   => Site_Support::annotations( false, true, true, false ),
				'execute'       => array( Updraftplus_Backup_Provider::class, 'delete_backup' ),
				'input_schema'  => Schema::object(
					array(
						'backup_id' => self::backup_id_prop( __( 'The exact backup_id from mosmcp/updraftplus-list-backups.', 'mosmcp-abilities' ) ),
						'confirm'   => self::confirm_prop( __( 'Must be true. Local archives are deleted permanently.', 'mosmcp-abilities' ) ),
					),
					array( 'backup_id' )
				),
				'output_schema' => Schema::object(
					array(
						'backup_id'          => Schema::str(),
						'deleted_files'      => Schema::int(),
						'freed_bytes'        => Schema::int(),
						'files_not_deleted'  => Schema::arr( Schema::str(), __( 'Archives that could not be deleted, as "component part N".', 'mosmcp-abilities' ) ),
						'remote_copies_kept' => Schema::arr( Schema::str(), __( 'Remote storage holding a copy, which was not deleted.', 'mosmcp-abilities' ) ),
						'notes'              => self::notes(),
					),
					array( 'backup_id', 'deleted_files' )
				),
			)
		);
	}

	// ---------------------------------------------------------------------
	// Proposed additions.
	// ---------------------------------------------------------------------

	/**
	 * Defines mosmcp/updraftplus-get-schedule.
	 *
	 * @return Ability
	 */
	private function get_schedule() {
		return self::make(
			'mosmcp/updraftplus-get-schedule',
			array(
				'label'         => __( 'Get UpdraftPlus Schedule', 'mosmcp-abilities' ),
				'description'   => __( 'The files and database backup intervals, how many of each are kept, when the next ones run, and the intervals that can be chosen. Flags manual-only, infrequent and keep-only-one schedules, and schedules that are set but not queued. Read-only. Also known as: backup schedule, how often do backups run, retention, next backup.', 'mosmcp-abilities' ),
				'annotations'   => Site_Support::annotations( true, false, true, false ),
				'execute'       => array( Updraftplus_Schedule_Provider::class, 'get_schedule' ),
				'input_schema'  => Schema::object( array() ),
				'output_schema' => Schema::object(
					array_merge(
						self::schedule_props(),
						array(
							'available_files_intervals'    => Schema::arr( Schema::str() ),
							'available_database_intervals' => Schema::arr( Schema::str() ),
							'extra_retention_rules'        => Schema::int( __( 'Premium "keep older backups" rules in effect.', 'mosmcp-abilities' ) ),
							'notes'                        => self::notes(),
						)
					),
					array( 'files_interval', 'database_interval', 'retain_files', 'retain_database' )
				),
			)
		);
	}

	/**
	 * Defines mosmcp/updraftplus-update-schedule.
	 *
	 * @return Ability
	 */
	private function update_schedule() {
		return self::make(
			'mosmcp/updraftplus-update-schedule',
			array(
				'label'         => __( 'Update UpdraftPlus Schedule', 'mosmcp-abilities' ),
				'description'   => __( 'Changes how often files and/or the database are backed up and how many backups of each are kept, and re-queues the scheduled runs. Send only what should change. Lowering retention means the oldest backups past the new limit are deleted after the next backup, from this server and from remote storage; the confirmation says how many. Switching an interval to manual stops automatic backups. Returns the schedule before and after. Needs confirm set to true. Also known as: change backup schedule, back up daily, keep more backups.', 'mosmcp-abilities' ),
				'annotations'   => Site_Support::annotations( false, true, true, false ),
				'execute'       => array( Updraftplus_Schedule_Provider::class, 'update_schedule' ),
				'input_schema'  => Schema::object(
					array(
						'files_interval'    => Schema::str( __( 'manual, every4hours, every8hours, twicedaily, daily, weekly, fortnightly or monthly (see mosmcp/updraftplus-get-schedule for what this site allows).', 'mosmcp-abilities' ), array( 'maxLength' => 30 ) ),
						'database_interval' => Schema::str( __( 'As files_interval, and also everyhour.', 'mosmcp-abilities' ), array( 'maxLength' => 30 ) ),
						'retain_files'      => Schema::int(
							__( 'File backups to keep.', 'mosmcp-abilities' ),
							array(
								'minimum' => 1,
								'maximum' => 9999,
							)
						),
						'retain_database'   => Schema::int(
							__( 'Database backups to keep.', 'mosmcp-abilities' ),
							array(
								'minimum' => 1,
								'maximum' => 9999,
							)
						),
						'confirm'           => self::confirm_prop( __( 'Must be true. Confirms the person agreed to the new schedule.', 'mosmcp-abilities' ) ),
					)
				),
				'output_schema' => Schema::object(
					array(
						'before' => Schema::object( self::schedule_props() ),
						'after'  => Schema::object( self::schedule_props() ),
						'notes'  => self::notes(),
					),
					array( 'before', 'after' )
				),
			)
		);
	}

	/**
	 * Defines mosmcp/updraftplus-get-backup-log.
	 *
	 * @return Ability
	 */
	private function get_backup_log() {
		return self::make(
			'mosmcp/updraftplus-get-backup-log',
			array(
				'label'         => __( 'Get UpdraftPlus Backup Log', 'mosmcp-abilities' ),
				'description'   => __( 'The end of a backup job\'s log (the latest job when job_id is omitted), with error and warning lines picked out so a failed backup can be explained. Server paths are removed, and passwords, keys, tokens and email addresses are masked. Read-only. Also known as: backup log, why did my backup fail, backup errors.', 'mosmcp-abilities' ),
				'annotations'   => Site_Support::annotations( true, false, true, false ),
				'execute'       => array( Updraftplus_Backup_Provider::class, 'get_backup_log' ),
				'input_schema'  => Schema::object(
					array(
						'job_id'      => self::job_id_prop( __( 'Optional. The backup\'s job_id. Defaults to the most recent log.', 'mosmcp-abilities' ) ),
						'lines'       => Schema::int(
							__( 'How many lines from the end to return.', 'mosmcp-abilities' ),
							array(
								'default' => 100,
								'minimum' => 1,
								'maximum' => 500,
							)
						),
						'errors_only' => Schema::boolean( __( 'Return only error and warning lines.', 'mosmcp-abilities' ), array( 'default' => false ) ),
					)
				),
				'output_schema' => Schema::object(
					array(
						'job_id'        => Schema::str(),
						'size_bytes'    => Schema::int(),
						'truncated'     => Schema::boolean(),
						'completed_ok'  => Schema::boolean( __( 'Whether the log ends with UpdraftPlus\'s "backup succeeded and is now complete" line.', 'mosmcp-abilities' ) ),
						'errors_source' => Schema::str( __( 'recorded (UpdraftPlus\'s own error list for the latest job) or log_scan (lines matched in older logs).', 'mosmcp-abilities' ) ),
						'error_count'   => Schema::int(),
						'warning_count' => Schema::int(),
						'errors'        => Schema::arr( Schema::str() ),
						'lines'         => Schema::arr( Schema::str() ),
						'notes'         => self::notes(),
					),
					array( 'job_id', 'lines' )
				),
			)
		);
	}

	/**
	 * Defines mosmcp/updraftplus-cancel-backup.
	 *
	 * @return Ability
	 */
	private function cancel_backup() {
		return self::make(
			'mosmcp/updraftplus-cancel-backup',
			array(
				'label'         => __( 'Cancel UpdraftPlus Backup', 'mosmcp-abilities' ),
				'description'   => __( 'Stops a running or queued backup job, for example one that is stuck or was started by mistake, freeing the server without SSH. The partial backup is not usable. Needs confirm set to true. Also known as: stop backup, cancel backup, kill stuck backup.', 'mosmcp-abilities' ),
				'annotations'   => Site_Support::annotations( false, false, true, false ),
				'execute'       => array( Updraftplus_Backup_Provider::class, 'cancel_backup' ),
				'input_schema'  => Schema::object(
					array(
						'job_id'  => self::job_id_prop( __( 'The job_id to stop, from mosmcp/updraftplus-get-backup-progress.', 'mosmcp-abilities' ) ),
						'confirm' => self::confirm_prop( __( 'Must be true. The job stops and its partial backup is discarded.', 'mosmcp-abilities' ) ),
					),
					array( 'job_id' )
				),
				'output_schema' => Schema::object(
					array(
						'job_id'    => Schema::str(),
						'cancelled' => Schema::boolean(),
						'was'       => Schema::str( __( 'queued or running.', 'mosmcp-abilities' ) ),
						'notes'     => self::notes(),
					),
					array( 'job_id', 'cancelled' )
				),
			)
		);
	}

	/**
	 * Defines mosmcp/updraftplus-list-remote-copies.
	 *
	 * @return Ability
	 */
	private function list_remote_copies() {
		return self::make(
			'mosmcp/updraftplus-list-remote-copies',
			array(
				'label'         => __( 'List Remote Backup Copies', 'mosmcp-abilities' ),
				'description'   => __( 'For recent backups, the remote storage each was set to be sent to (Dropbox, Google Drive, S3, ...) as recorded in UpdraftPlus\'s backup history, whether that upload is confirmed, and how many of its files are still on this server, so backups that never left the server stand out. Storage names only, never credentials, folders or account details. Read-only. Also known as: off-site backups, remote backups, cloud backups, did my backup upload.', 'mosmcp-abilities' ),
				'annotations'   => Site_Support::annotations( true, false, true, false ),
				'execute'       => array( Updraftplus_Backup_Provider::class, 'list_remote_copies' ),
				'input_schema'  => Schema::object(
					array(
						'per_page' => Schema::int(
							__( 'How many recent backups to check.', 'mosmcp-abilities' ),
							array(
								'default' => 10,
								'minimum' => 1,
								'maximum' => 50,
							)
						),
					)
				),
				'output_schema' => Schema::object(
					array(
						'configured_storage'       => Schema::arr( Schema::str() ),
						'showing'                  => Schema::int(),
						'local_only_count'         => Schema::int(),
						'upload_unconfirmed_count' => Schema::int(),
						'backups'                  => Schema::arr(
							Schema::object(
								array(
									'backup_id'          => Schema::str(),
									'created_at'         => Schema::str(),
									'label'              => Schema::str(),
									'destinations'       => Schema::arr( Schema::str(), __( 'Remote storage it was set to be sent to.', 'mosmcp-abilities' ) ),
									'upload_unconfirmed' => Schema::boolean(),
									'file_count'         => Schema::int(),
									'local_files'        => Schema::int(),
								)
							)
						),
						'notes'                    => self::notes(),
					),
					array( 'configured_storage', 'backups' )
				),
			)
		);
	}

	/**
	 * Defines mosmcp/updraftplus-backup-before-change.
	 *
	 * @return Ability
	 */
	private function backup_before_change() {
		return self::make(
			'mosmcp/updraftplus-backup-before-change',
			array(
				'label'         => __( 'Back Up Before a Change', 'mosmcp-abilities' ),
				'description'   => __( 'Takes a safe rollback point before a risky change such as a plugin, theme or WordPress update or a bulk edit: starts a backup labelled with the change and returns a job_id. Do not make the change until mosmcp/updraftplus-get-backup-progress reports it finished and succeeded. Sent to remote storage when configured. When it finishes, UpdraftPlus deletes the oldest backups past the retention limit, from this server and from remote storage; the confirmation states the limit. Needs confirm set to true. Also known as: backup before update, rollback point, safety backup, pre-update backup.', 'mosmcp-abilities' ),
				'annotations'   => Site_Support::annotations( false, true, false, true ),
				'execute'       => array( Updraftplus_Backup_Provider::class, 'backup_before_change' ),
				'input_schema'  => Schema::object(
					array(
						'change'      => Schema::str( __( 'The change about to be made, for example "Before updating WooCommerce to 8.5.1". Used as the backup label; < and > are removed.', 'mosmcp-abilities' ), array( 'maxLength' => Updraftplus_Backup_Provider::MAX_LABEL_LENGTH ) ),
						'what'        => self::what_prop(),
						'always_keep' => Schema::boolean( __( 'Exempt this backup from retention pruning.', 'mosmcp-abilities' ), array( 'default' => false ) ),
						'confirm'     => self::confirm_prop( __( 'Must be true. Confirms the person agreed to take the backup.', 'mosmcp-abilities' ) ),
					),
					array( 'change' )
				),
				'output_schema' => self::queued_schema(),
			)
		);
	}
}
