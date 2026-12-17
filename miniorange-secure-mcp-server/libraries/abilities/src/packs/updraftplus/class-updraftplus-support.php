<?php
/**
 * Shared helpers for the UpdraftPlus ability pack.
 *
 * Reads UpdraftPlus's own records (backup history, job data, WP-Cron entries,
 * options) and shapes them into safe output: components and part numbers, never
 * archive file names (they contain the job ID and can be fetched directly where
 * the backup folder's .htaccess is not honoured), server paths, storage
 * credentials, remote folder names or encryption phrases.
 *
 * @package Mosmcp_Abilities_Library
 */

namespace MoSMCP\Abilities\Packs\Updraftplus;

use MoSMCP\Abilities\Packs\Site\Site_Support;
use MoSMCP\Abilities\Support\Integration_Helpers;
use MoSMCP\Abilities\Support\Output_Sanitizer;
use WP_Error;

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
 * Class Updraftplus_Support
 */
class Updraftplus_Support {

	/**
	 * Hooks UpdraftPlus registers for an immediate ("Backup Now") job.
	 *
	 * @var array<string, string>
	 */
	const BACKUPNOW_HOOKS = array(
		'all'      => 'updraft_backupnow_backup_all',
		'files'    => 'updraft_backupnow_backup',
		'database' => 'updraft_backupnow_backup_database',
	);

	/**
	 * Job IDs (UpdraftPlus nonces) are 12 lowercase hex characters.
	 */
	const JOB_ID_PATTERN = '/^[0-9a-f]{12}$/';

	/**
	 * Seconds of silence after which a running job is reported as possibly stalled.
	 */
	const STALL_SECONDS = 900;

	/**
	 * Seconds a job with no cron entry may leave its log untouched before
	 * UpdraftPlus counts it as finished.
	 */
	const LOG_QUIET_SECONDS = 120;

	/**
	 * Bytes read from the end of a log when looking for the completion line.
	 */
	const LOG_TAIL_BYTES = 16384;

	/**
	 * An UpdraftPlus archive file name (backup_{date}_{site}_{job ID}-{component}.{ext}),
	 * with any folder path in front of it.
	 */
	const ARCHIVE_NAME_PATTERN = '#(?:[\w.\-]+/)*backup_\d{4}-\d{2}-\d{2}-\d{4}_\S*?_[0-9a-f]{12}-[a-z0-9]+\.[a-z0-9.]+#i';

	/**
	 * The UpdraftPlus core instance.
	 *
	 * @return \UpdraftPlus|null
	 */
	public static function core() {
		global $updraftplus;

		return ( is_object( $updraftplus ) && is_a( $updraftplus, 'UpdraftPlus' ) ) ? $updraftplus : null;
	}

	/**
	 * Whether every UpdraftPlus class this pack calls is loaded.
	 *
	 * @return bool
	 */
	public static function core_loaded() {
		return defined( 'UPDRAFTPLUS_DIR' )
			&& class_exists( 'UpdraftPlus_Options' )
			&& class_exists( 'UpdraftPlus_Backup_History' )
			&& null !== self::core();
	}

	/**
	 * Permission gate shared by every ability in the pack, ANDed after manage_options.
	 *
	 * Sites narrow UpdraftPlus to particular admins with the updraft_user_can_manage
	 * filter; UpdraftPlus_Options::user_can_manage() applies it, so it is honoured here too.
	 *
	 * @return callable
	 */
	public static function permission_gate() {
		$network = Integration_Helpers::network_gate();

		return static function ( $input ) use ( $network ) {
			if ( ! $network( $input ) ) {
				return false;
			}

			return class_exists( 'UpdraftPlus_Options' ) && \UpdraftPlus_Options::user_can_manage();
		};
	}

	/**
	 * Whether UpdraftPlus deletes local archives once they are uploaded.
	 * UpdraftPlus treats a never-saved option as on.
	 *
	 * @return bool
	 */
	public static function delete_local() {
		return (bool) self::option( 'updraft_delete_local', 1 );
	}

	/**
	 * The current retention, for confirmation texts on actions that end in a prune.
	 *
	 * @param bool $skip_remote Whether the backup skips remote storage. Its prune
	 *                          then runs locally only, so remote copies stay.
	 * @return string
	 */
	public static function retention_text( $skip_remote = false ) {
		$state    = self::schedule_state();
		$files    = (int) $state['retain_files'];
		$database = (int) $state['retain_database'];
		$kept     = sprintf(
			/* translators: 1: number of file backups kept, 2: number of database backups kept, both already worded. */
			__( '%1$s and %2$s', 'mosmcp-abilities' ),
			/* translators: %d: number of file backups kept. */
			sprintf( _n( '%d file backup', '%d file backups', $files, 'mosmcp-abilities' ), $files ),
			/* translators: %d: number of database backups kept. */
			sprintf( _n( '%d database backup', '%d database backups', $database, 'mosmcp-abilities' ), $database )
		);

		return sprintf(
			$skip_remote
				/* translators: %s: "N file backups and N database backups". */
				? __( 'UpdraftPlus keeps %s, so when this backup finishes the oldest ones past that limit are deleted from this server. Their remote copies are left alone because this backup skips remote storage. Backups marked "Always keep" are never deleted', 'mosmcp-abilities' )
				/* translators: %s: "N file backups and N database backups". */
				: __( 'UpdraftPlus keeps %s, so when this backup finishes the oldest ones past that limit are deleted, from this server and from remote storage too. Backups marked "Always keep" are never deleted', 'mosmcp-abilities' ),
			$kept
		);
	}

	/**
	 * Error in the library's model-facing shape.
	 *
	 * @param string               $code      Code (without prefix).
	 * @param string               $message   Message.
	 * @param string               $cause     One of Site_Support::CAUSE_*.
	 * @param bool                 $retryable Whether the same call could later succeed.
	 * @param array<string, mixed> $extra     Extra payload.
	 * @return WP_Error
	 */
	public static function error( $code, $message, $cause, $retryable = false, array $extra = array() ) {
		return Site_Support::error( 'mosmcp_updraftplus_' . $code, $message, $cause, $retryable, $extra );
	}

	/**
	 * Refuses an unconfirmed change.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @param string|\Closure      $what  What the change does, or a closure that returns it.
	 * @return WP_Error|null
	 */
	public static function require_confirm( array $input, $what ) {
		// A closure is only built into text when the confirmation is actually missing.
		if ( $what instanceof \Closure && ! ( isset( $input['confirm'] ) && true === $input['confirm'] ) ) {
			$what = (string) $what();
		}

		return Integration_Helpers::require_confirm( $input, $what, 'mosmcp_updraftplus_confirmation_required' );
	}

	/**
	 * Runs work with UpdraftPlus loaded, turning exceptions into errors.
	 *
	 * @param callable $callback Work to run.
	 * @return mixed|WP_Error
	 */
	public static function guarded( callable $callback ) {
		if ( ! self::core_loaded() ) {
			return self::error(
				'unavailable',
				__( 'UpdraftPlus is active but did not load in this request, so nothing could be read or changed. Check UpdraftPlus from Settings > UpdraftPlus Backups in wp-admin.', 'mosmcp-abilities' ),
				Site_Support::CAUSE_HOST_ENVIRONMENT
			);
		}

		try {
			return call_user_func( $callback );
		} catch ( \Throwable $e ) {
			return self::error(
				'internal',
				sprintf(
					/* translators: %s: the error UpdraftPlus reported. */
					__( 'UpdraftPlus reported an error: %s', 'mosmcp-abilities' ),
					Output_Sanitizer::clean_text( $e->getMessage() )
				),
				Site_Support::CAUSE_HOST_ENVIRONMENT,
				true
			);
		}
	}

	/**
	 * Reads an UpdraftPlus option.
	 *
	 * @param string $name     Option name.
	 * @param mixed  $fallback Default.
	 * @return mixed
	 */
	public static function option( $name, $fallback = null ) {
		return \UpdraftPlus_Options::get_updraft_option( $name, $fallback );
	}

	/**
	 * The backup directory on disk. Never returned to callers.
	 *
	 * @return string
	 */
	public static function backup_dir() {
		return untrailingslashit( (string) self::core()->backups_dir_location() );
	}

	// ---------------------------------------------------------------------
	// Backup history.
	// ---------------------------------------------------------------------

	/**
	 * Backup history, newest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function history() {
		$history = \UpdraftPlus_Backup_History::get_history();
		$history = is_array( $history ) ? $history : array();
		krsort( $history, SORT_NUMERIC );

		return $history;
	}

	/**
	 * One backup set by timestamp, or by job ID (nonce).
	 *
	 * @param array<string, mixed> $input Ability input with backup_id.
	 * @return array{0:int, 1:array<string, mixed>}|WP_Error
	 */
	public static function find_set( array $input ) {
		$id      = isset( $input['backup_id'] ) ? trim( (string) $input['backup_id'] ) : '';
		$history = self::history();

		if ( '' === $id || 'latest' === $id ) {
			foreach ( $history as $timestamp => $set ) {
				if ( is_array( $set ) && self::is_complete_set( $set ) ) {
					return array( (int) $timestamp, $set );
				}
			}

			return self::error(
				'no_backups',
				__( 'There are no complete backups on record. Start one with mosmcp/updraftplus-start-backup.', 'mosmcp-abilities' ),
				Site_Support::CAUSE_NOT_FOUND,
				false,
				array( 'use_instead' => 'mosmcp/updraftplus-start-backup' )
			);
		}

		foreach ( $history as $timestamp => $set ) {
			if ( ! is_array( $set ) ) {
				continue;
			}
			if ( (string) $timestamp === $id || ( isset( $set['nonce'] ) && $set['nonce'] === $id ) ) {
				return array( (int) $timestamp, $set );
			}
		}

		return self::error(
			'backup_not_found',
			__( 'No backup with that ID exists. Use the backup_id values from mosmcp/updraftplus-list-backups.', 'mosmcp-abilities' ),
			Site_Support::CAUSE_NOT_FOUND,
			false,
			array( 'use_instead' => 'mosmcp/updraftplus-list-backups' )
		);
	}

	/**
	 * File entity keys UpdraftPlus knows about (plugins, themes, uploads, ...).
	 *
	 * @return array<string, string> key => description
	 */
	public static function file_entities() {
		static $entities = null;

		if ( null === $entities ) {
			$entities = array();
			foreach ( (array) self::core()->get_backupable_file_entities( true, true ) as $key => $info ) {
				$entities[ (string) $key ] = is_array( $info ) && isset( $info['description'] ) ? Output_Sanitizer::clean_text( $info['description'], 80 ) : (string) $key;
			}
		}

		return $entities;
	}

	/**
	 * Every archive file a set records, with size and checksum. The file name is
	 * for internal checks only; callers must not return it.
	 *
	 * @param array<string, mixed> $set Backup set.
	 * @return array<int, array{entity:string, part:int, file:string, size:int, sha1:string}>
	 */
	public static function set_files( array $set ) {
		$files    = array();
		$entities = array_keys( self::file_entities() );

		foreach ( $set as $key => $value ) {
			$key   = (string) $key;
			$is_db = (bool) preg_match( '/^db\d*$/', $key );
			if ( ! $is_db && ! in_array( $key, $entities, true ) ) {
				continue;
			}

			foreach ( array_values( (array) $value ) as $index => $file ) {
				if ( ! is_string( $file ) || '' === $file ) {
					continue;
				}
				$size_key = 0 === $index ? $key . '-size' : $key . $index . '-size';
				$sum_key  = $key . $index;
				$sha1     = '';
				if ( isset( $set['checksums']['sha1'][ $sum_key ] ) ) {
					$sha1 = (string) $set['checksums']['sha1'][ $sum_key ];
				} elseif ( isset( $set['checksums']['sha1'][ $sum_key . '.crypt' ] ) ) {
					$sha1 = (string) $set['checksums']['sha1'][ $sum_key . '.crypt' ];
				}

				$files[] = array(
					'entity' => $is_db ? ( 'db' === $key ? 'database' : 'database_' . substr( $key, 2 ) ) : $key,
					'part'   => $index + 1,
					'file'   => sanitize_file_name( wp_basename( $file ) ),
					'size'   => isset( $set[ $size_key ] ) ? (int) $set[ $size_key ] : 0,
					'sha1'   => preg_match( '/^[0-9a-f]{40}$/', $sha1 ) ? $sha1 : '',
				);
			}
		}

		return $files;
	}

	/**
	 * Full local path of an archive. Only for internal checks; never returned.
	 *
	 * @param string $file Archive base name from history.
	 * @return string Empty when the name is unsafe.
	 */
	public static function local_path( $file ) {
		$file = wp_basename( (string) $file );
		if ( '' === $file || false !== strpos( $file, '..' ) || ! preg_match( '/^[\w.\-]+$/', $file ) ) {
			return '';
		}

		return self::backup_dir() . '/' . $file;
	}

	/**
	 * Remote destinations a set was set to be sent to.
	 *
	 * UpdraftPlus records the job's planned destinations before uploading and
	 * never corrects them when an upload fails, so this is not proof of an
	 * upload; see upload_unconfirmed().
	 *
	 * @param array<string, mixed> $set Backup set.
	 * @return string[] Storage method IDs (dropbox, s3, ...).
	 */
	public static function set_services( array $set ) {
		$services = isset( $set['service'] ) ? self::core()->get_canonical_service_list( $set['service'] ) : array();

		return array_values( array_unique( array_map( 'sanitize_key', (array) $services ) ) );
	}

	/**
	 * Whether a set meant for remote storage may never have got there.
	 *
	 * With delete-local on, UpdraftPlus removes local archives once uploaded, so
	 * archives still here mean the upload did not finish. A job log that lacks
	 * UpdraftPlus's completion line says the same.
	 *
	 * @param array<string, mixed> $set         Backup set.
	 * @param int                  $local_files Archives of the set still on this server.
	 * @return bool
	 */
	public static function upload_unconfirmed( array $set, $local_files ) {
		if ( empty( self::set_services( $set ) ) ) {
			return false;
		}
		if ( $local_files > 0 && self::delete_local() ) {
			return true;
		}

		$nonce = isset( $set['nonce'] ) ? (string) $set['nonce'] : '';
		if ( ! self::is_job_id( $nonce ) ) {
			return false;
		}
		// UpdraftPlus deletes logs older than 40 days. Without the log, and with local
		// copies kept, nothing shows whether the upload finished.
		if ( ! is_file( self::core()->get_logfile_name( $nonce ) ) ) {
			return ! self::delete_local();
		}

		return ! self::backup_complete_in_log( $nonce );
	}

	/**
	 * One UpdraftPlus log line, cleaned like any plugin log line and with
	 * archive file names masked: with the backup folder's path they form the
	 * archive's download URL.
	 *
	 * @param mixed $line  Raw log line.
	 * @param int   $limit Maximum characters.
	 * @return string
	 */
	public static function clean_log_line( $line, $limit = 1000 ) {
		$line = Output_Sanitizer::clean_log_line( is_scalar( $line ) ? (string) $line : '', $limit );

		return (string) preg_replace( self::ARCHIVE_NAME_PATTERN, '[backup archive]', $line );
	}

	/**
	 * Whether a job's log ends with UpdraftPlus's completion line. Like
	 * UpdraftPlus's found_backup_complete_in_logfile(), but it reads further
	 * back: on non-English sites the translated report lines logged after the
	 * completion line can push it out of the 340 bytes UpdraftPlus reads.
	 *
	 * @param string $job_id Job ID.
	 * @return bool
	 */
	public static function backup_complete_in_log( $job_id ) {
		$log = self::core()->get_logfile_name( (string) $job_id );
		if ( ! is_file( $log ) || ! is_readable( $log ) ) {
			return false;
		}

		$size = (int) filesize( $log );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local log file; only its tail is read.
		$tail = (string) file_get_contents( $log, false, null, max( 0, $size - self::LOG_TAIL_BYTES ) );

		return ( false !== strpos( $tail, ') The backup apparently succeeded' ) || false !== strpos( $tail, ') The backup succeeded' ) )
			&& false !== strpos( $tail, 'and is now complete' );
	}

	/**
	 * Whether a job with no cron entry may still be running, by UpdraftPlus's own
	 * rule (UpdraftPlus_Admin::print_active_jobs()).
	 *
	 * @param string               $job_id  Job ID.
	 * @param array<string, mixed> $jobdata Job data.
	 * @param string               $log     Log file path.
	 * @return bool
	 */
	private static function job_may_be_live( $job_id, array $jobdata, $log ) {
		if ( is_file( self::backup_dir() . '/deleteflag-' . $job_id . '.txt' ) ) {
			return false;
		}

		$last_backup = self::option( 'updraft_last_backup', array() );
		if ( is_array( $last_backup ) && isset( $last_backup['backup_nonce'] ) && (string) $last_backup['backup_nonce'] === $job_id ) {
			return false;
		}

		if ( is_file( $log ) ) {
			return ! self::backup_complete_in_log( $job_id ) && time() - (int) filemtime( $log ) <= self::LOG_QUIET_SECONDS;
		}

		// No log yet: only a job that has just started.
		$started = isset( $jobdata['backup_time'] ) ? time() - (int) $jobdata['backup_time'] : -1;

		return $started >= 0 && $started <= self::LOG_QUIET_SECONDS;
	}

	/**
	 * Human name of a storage method ID.
	 *
	 * @param string $service Method ID.
	 * @return string
	 */
	public static function service_name( $service ) {
		$methods = (array) self::core()->backup_methods;

		return isset( $methods[ $service ] ) ? (string) $methods[ $service ] : (string) $service;
	}

	/**
	 * Whether a set contains at least one archive (a database or file component).
	 *
	 * @param array<string, mixed> $set Backup set.
	 * @return bool
	 */
	public static function is_complete_set( array $set ) {
		return ! empty( self::set_files( $set ) );
	}

	/**
	 * Compact description of one set.
	 *
	 * @param int                  $timestamp Set timestamp.
	 * @param array<string, mixed> $set       Set.
	 * @return array<string, mixed>
	 */
	public static function describe_set( $timestamp, array $set ) {
		$files      = self::set_files( $set );
		$components = array();
		$local      = 0;
		$total      = 0;

		foreach ( $files as $file ) {
			$components[ $file['entity'] ] = true;
			$total                        += $file['size'];
			$path                          = self::local_path( $file['file'] );
			if ( '' !== $path && is_file( $path ) ) {
				++$local;
			}
		}

		$services = self::set_services( $set );

		return array(
			'backup_id'          => (string) $timestamp,
			'job_id'             => isset( $set['nonce'] ) ? (string) sanitize_key( (string) $set['nonce'] ) : '',
			'created_at'         => Output_Sanitizer::time_iso( $timestamp ),
			'label'              => isset( $set['label'] ) ? Output_Sanitizer::clean_text( $set['label'], 100 ) : '',
			'components'         => array_keys( $components ),
			'includes_database'  => isset( $components['database'] ),
			'total_size_bytes'   => $total,
			'file_count'         => count( $files ),
			'local_files'        => $local,
			'remote_storage'     => array_map( array( __CLASS__, 'service_name' ), $services ),
			'local_only'         => empty( $services ),
			'upload_unconfirmed' => self::upload_unconfirmed( $set, $local ),
			'always_keep'        => ! empty( $set['always_keep'] ),
			'automatic'          => ! empty( $set['autobackup'] ),
			'incremental'        => ! empty( $set['incremental_sets'] ) && count( (array) $set['incremental_sets'] ) > 1,
		);
	}

	// ---------------------------------------------------------------------
	// Jobs.
	// ---------------------------------------------------------------------

	/**
	 * Whether a string is a well-formed job ID.
	 *
	 * @param mixed $job_id Candidate.
	 * @return bool
	 */
	public static function is_job_id( $job_id ) {
		return is_string( $job_id ) && 1 === preg_match( self::JOB_ID_PATTERN, $job_id );
	}

	/**
	 * Jobs UpdraftPlus is running or has queued.
	 *
	 * Running jobs carry an updraft_backup_resume event; jobs started by this
	 * pack are queued as a one-off backup-now event until WP-Cron picks them up.
	 *
	 * Keyed by job ID. PHP turns an all-digit key into an int, so read keys
	 * through job_ids() or cast them before returning them.
	 *
	 * @return array<string|int, array{state:string, next_event_at:int, resumption:int}>
	 */
	public static function active_jobs() {
		$jobs = array();
		$cron = _get_cron_array();

		foreach ( (array) $cron as $time => $hooks ) {
			if ( ! is_array( $hooks ) ) {
				continue;
			}

			if ( isset( $hooks['updraft_backup_resume'] ) ) {
				foreach ( (array) $hooks['updraft_backup_resume'] as $event ) {
					if ( ! is_array( $event ) ) {
						continue;
					}
					$job_id = isset( $event['args'][1] ) ? (string) $event['args'][1] : '';
					if ( self::is_job_id( $job_id ) ) {
						$jobs[ $job_id ] = array(
							'state'         => 'running',
							'next_event_at' => (int) $time,
							'resumption'    => isset( $event['args'][0] ) ? (int) $event['args'][0] : 0,
						);
					}
				}
			}

			foreach ( self::BACKUPNOW_HOOKS as $hook ) {
				if ( ! isset( $hooks[ $hook ] ) ) {
					continue;
				}
				foreach ( (array) $hooks[ $hook ] as $event ) {
					if ( ! is_array( $event ) ) {
						continue;
					}
					$job_id = isset( $event['args'][0]['use_nonce'] ) ? (string) $event['args'][0]['use_nonce'] : '';
					if ( self::is_job_id( $job_id ) && ! isset( $jobs[ $job_id ] ) ) {
						$jobs[ $job_id ] = array(
							'state'         => 'queued',
							'next_event_at' => (int) $time,
							'resumption'    => 0,
						);
					}
				}
			}
		}

		return $jobs;
	}

	/**
	 * Job IDs of an active_jobs() result, as strings.
	 *
	 * @param array<string|int, mixed> $jobs active_jobs() result.
	 * @return string[]
	 */
	public static function job_ids( array $jobs ) {
		return array_map( 'strval', array_keys( $jobs ) );
	}

	/**
	 * Progress of one job, from its job data. Safe fields only.
	 *
	 * @param string                                                      $job_id Job ID.
	 * @param array{state:string, next_event_at:int, resumption:int}|null $active Entry from active_jobs(), if any.
	 * @return array<string, mixed>
	 */
	public static function describe_job( $job_id, $active = null ) {
		$job_id  = (string) $job_id;
		$core    = self::core();
		$jobdata = (array) $core->jobdata_getarray( $job_id );
		$status  = isset( $jobdata['jobstatus'] ) ? (string) $jobdata['jobstatus'] : '';
		$stage   = self::stage_of( $status, $jobdata );
		$state   = is_array( $active ) ? $active['state'] : 'finished';
		$last    = self::last_activity( $jobdata );
		$log     = $core->get_logfile_name( $job_id );
		$success = null;

		/*
		 * A job in no cron list may still be live: between WP-Cron unscheduling the
		 * Backup Now event and UpdraftPlus scheduling the first resume, it has no
		 * event. Job data alone does not tell (a job that ends with errors, or is
		 * cancelled, keeps it), so follow UpdraftPlus's own rule: a job without a
		 * cron entry has finished once it is cancelled, recorded as the last backup,
		 * its log has the completion line, or its log has been quiet for 120 seconds.
		 */
		if ( 'finished' === $state && '' !== $status && 'finished' !== $status && self::job_may_be_live( $job_id, $jobdata, $log ) ) {
			$state = 'running';
		}

		if ( 'finished' === $state ) {
			if ( ! is_file( $log ) && empty( $jobdata ) ) {
				$state = 'unknown';
			} else {
				$last_backup = self::option( 'updraft_last_backup', array() );
				if ( is_array( $last_backup ) && isset( $last_backup['backup_nonce'] ) && $last_backup['backup_nonce'] === $job_id ) {
					$success = ! empty( $last_backup['success'] );
				} elseif ( is_file( $log ) ) {
					$success = self::backup_complete_in_log( $job_id );
				}
				$stage = array(
					'stage'   => 'finished',
					'label'   => __( 'Backup finished', 'mosmcp-abilities' ),
					'percent' => 100,
					'detail'  => '',
				);
			}
		}

		// UpdraftPlus can wait well over 15 minutes between resumptions on purpose, so quiet alone is not a stall.
		$overdue = ! is_array( $active ) || (int) $active['next_event_at'] <= time();
		$stalled = 'running' === $state && $last >= 0 && $last > self::STALL_SECONDS && $overdue;

		// UpdraftPlus deletes job data once a job ends; the history entry then carries its time and label.
		$backup_id = '';
		$label     = isset( $jobdata['label'] ) ? (string) $jobdata['label'] : '';
		$started   = isset( $jobdata['backup_time'] ) ? (int) $jobdata['backup_time'] : 0;
		foreach ( self::history() as $timestamp => $set ) {
			if ( is_array( $set ) && isset( $set['nonce'] ) && $set['nonce'] === $job_id ) {
				$backup_id = (string) $timestamp;
				$started   = $started > 0 ? $started : (int) $timestamp;
				$label     = '' !== $label ? $label : ( isset( $set['label'] ) ? (string) $set['label'] : '' );
				break;
			}
		}

		return array(
			'job_id'                 => $job_id,
			'backup_id'              => $backup_id,
			'state'                  => $state,
			'label'                  => Output_Sanitizer::clean_text( $label, 100 ),
			'started_at'             => Output_Sanitizer::time_iso( $started ),
			'stage'                  => $stage['stage'],
			'stage_label'            => $stage['label'],
			'percent'                => $stage['percent'],
			'detail'                 => $stage['detail'],
			'seconds_since_activity' => $last,
			'resumption'             => is_array( $active ) ? (int) $active['resumption'] : 0,
			'next_event_in_seconds'  => is_array( $active ) ? max( 0, (int) $active['next_event_at'] - time() ) : 0,
			'possibly_stalled'       => $stalled,
			'succeeded'              => null === $success ? 'unknown' : ( $success ? 'yes' : 'no' ),
		);
	}

	/**
	 * Translates UpdraftPlus's jobstatus into a stage and rough percentage
	 * (the same 0-6 stage scale its admin progress bar uses).
	 *
	 * @param string               $status  jobstatus.
	 * @param array<string, mixed> $jobdata Job data.
	 * @return array{stage:string, label:string, percent:int, detail:string}
	 */
	private static function stage_of( $status, array $jobdata ) {
		$stage  = 'starting';
		$label  = __( 'Starting', 'mosmcp-abilities' );
		$step   = 0.0;
		$detail = '';

		if ( 'begun' === $status ) {
			$stage = 'begun';
			$label = __( 'Backup begun', 'mosmcp-abilities' );
		} elseif ( 'filescreating' === $status ) {
			$stage = 'creating_file_archives';
			$label = __( 'Creating file archives', 'mosmcp-abilities' );
			$step  = 1.0;
			$sub   = isset( $jobdata['filecreating_substatus'] ) ? (array) $jobdata['filecreating_substatus'] : array();
			if ( isset( $sub['e'] ) && is_string( $sub['e'] ) ) {
				$detail = sanitize_key( $sub['e'] );
			}
			if ( isset( $sub['i'], $sub['t'] ) ) {
				$step = min( 2.0, 1 + (float) $sub['i'] / max( (float) $sub['t'], 1 ) );
			}
		} elseif ( 'filescreated' === $status ) {
			$stage = 'file_archives_created';
			$label = __( 'File archives created', 'mosmcp-abilities' );
			$step  = 2.0;
		} elseif ( 0 === strpos( $status, 'dbcreating' ) ) {
			$stage = 'creating_database_backup';
			$label = __( 'Backing up the database', 'mosmcp-abilities' );
			$step  = 2.5;
			if ( ! empty( $jobdata['dbcreating_substatus']['t'] ) && is_string( $jobdata['dbcreating_substatus']['t'] ) ) {
				$detail = sprintf(
					/* translators: %s: database table name. */
					__( 'table %s', 'mosmcp-abilities' ),
					sanitize_text_field( $jobdata['dbcreating_substatus']['t'] )
				);
			}
		} elseif ( 0 === strpos( $status, 'dbcreated' ) || 0 === strpos( $status, 'dbencrypted' ) ) {
			// Tested before "dbencrypting": both start with "dbencrypt".
			$stage = 'database_backup_created';
			$label = __( 'Database backup created', 'mosmcp-abilities' );
			$step  = 4.0;
		} elseif ( 0 === strpos( $status, 'dbencrypting' ) ) {
			$stage = 'encrypting_database';
			$label = __( 'Encrypting the database backup', 'mosmcp-abilities' );
			$step  = 3.5;
		} elseif ( 'partialclouduploading' === $status ) {
			// An upload between archives; UpdraftPlus's progress bar keeps it at the archiving stage.
			$stage = 'uploading';
			$label = __( 'Uploading finished archives while the rest are created', 'mosmcp-abilities' );
			$step  = 2.0;
		} elseif ( 'clouduploading' === $status ) {
			$stage = 'uploading';
			$label = __( 'Uploading to remote storage', 'mosmcp-abilities' );
			$step  = 4.0;
			$sub   = isset( $jobdata['uploading_substatus'] ) ? (array) $jobdata['uploading_substatus'] : array();
			if ( isset( $sub['i'], $sub['t'] ) ) {
				$t      = max( (int) $sub['t'], 1 );
				$done   = min( (float) $sub['i'] / $t + ( isset( $sub['p'] ) ? min( (float) $sub['p'], 1 ) / $t : 0 ), 1 );
				$step   = 4.0 + $done;
				$detail = sprintf(
					/* translators: 1: file number, 2: total files. */
					__( 'file %1$d of %2$d', 'mosmcp-abilities' ),
					min( (int) $sub['i'] + 1, $t ),
					$t
				);
			}
		} elseif ( 'pruning' === $status ) {
			$stage = 'pruning_old_backups';
			$label = __( 'Removing old backups past the retention limit', 'mosmcp-abilities' );
			$step  = 5.0;
		} elseif ( 'resumingforerrors' === $status ) {
			$stage = 'waiting_to_retry';
			$label = __( 'Waiting to retry after errors', 'mosmcp-abilities' );
			$step  = 0.0;
		} elseif ( 'finished' === $status ) {
			$stage = 'finished';
			$label = __( 'Backup finished', 'mosmcp-abilities' );
			$step  = 6.0;
		}

		return array(
			'stage'   => $stage,
			'label'   => $label,
			'percent' => (int) min( 100, round( $step / 6 * 100 ) ),
			'detail'  => $detail,
		);
	}

	/**
	 * Seconds since the job last reported activity, or -1 when unknown.
	 *
	 * @param array<string, mixed> $jobdata Job data.
	 * @return int
	 */
	private static function last_activity( array $jobdata ) {
		$started = isset( $jobdata['runs_started'] ) && is_array( $jobdata['runs_started'] ) ? $jobdata['runs_started'] : array();
		$passed  = isset( $jobdata['run_times'] ) && is_array( $jobdata['run_times'] ) ? $jobdata['run_times'] : array();
		$best    = -1;

		foreach ( $passed as $run => $seconds ) {
			if ( isset( $started[ $run ] ) ) {
				$ago = (int) floor( microtime( true ) - ( (float) $started[ $run ] + (float) $seconds ) );
				if ( -1 === $best || $ago < $best ) {
					$best = max( 0, $ago );
				}
			}
		}

		return $best;
	}

	/**
	 * Queues a "Backup Now" job on WP-Cron with a known job ID and nudges cron.
	 *
	 * UpdraftPlus's own Backup Now runs the job inside the request that asked for
	 * it, after closing the browser connection; an ability cannot close its
	 * connection early, so the same UpdraftPlus action is run from WP-Cron
	 * instead. The job ID is fixed in advance through UpdraftPlus's use_nonce
	 * option, so the caller can track it immediately.
	 *
	 * @param array<string, mixed> $args {
	 *     Backup options.
	 *
	 *     @type string $what        all, files or database.
	 *     @type bool   $skip_remote Keep the backup on this server only.
	 *     @type string $label       Optional label.
	 *     @type bool   $always_keep Exempt from retention pruning.
	 * }
	 * @return array<string, mixed>|WP_Error
	 */
	public static function queue_backup( array $args ) {
		$running = self::active_jobs();
		if ( ! empty( $running ) ) {
			return self::error(
				'backup_running',
				__( 'A backup is already running or queued. Wait for it to finish (mosmcp/updraftplus-get-backup-progress) or cancel it (mosmcp/updraftplus-cancel-backup) first.', 'mosmcp-abilities' ),
				Site_Support::CAUSE_CONFLICT,
				true,
				array(
					'use_instead' => 'mosmcp/updraftplus-get-backup-progress',
					'job_ids'     => self::job_ids( $running ),
				)
			);
		}

		$core = self::core();
		if ( method_exists( $core, 'is_hosting_backup_limit_reached' ) && in_array( 'only_one_backup_per_month', (array) $core->is_hosting_backup_limit_reached(), true ) ) {
			return self::error(
				'hosting_limit',
				__( 'The hosting provider\'s limit of one backup per month has been reached, so UpdraftPlus will not start another one.', 'mosmcp-abilities' ),
				Site_Support::CAUSE_HOST_ENVIRONMENT
			);
		}

		$dir = self::backup_dir();
		if ( '' === $dir || ! is_dir( $dir ) || ! wp_is_writable( $dir ) ) {
			return self::error(
				'dir_not_writable',
				__( 'The UpdraftPlus backup folder does not exist or is not writable, so a backup would fail immediately. Fix the folder permissions or the backup directory under UpdraftPlus > Settings > Expert settings.', 'mosmcp-abilities' ),
				Site_Support::CAUSE_HOST_ENVIRONMENT
			);
		}

		$what    = isset( $args['what'] ) && isset( self::BACKUPNOW_HOOKS[ $args['what'] ] ) ? $args['what'] : 'all';
		$job_id  = substr( md5( time() . wp_rand() . wp_generate_password( 12, false ) ), 20 );
		$options = array(
			'nocloud'     => ! empty( $args['skip_remote'] ),
			'use_nonce'   => $job_id,
			'always_keep' => ! empty( $args['always_keep'] ),
		);
		if ( ! empty( $args['label'] ) ) {
			$options['label'] = (string) $args['label'];
		}

		$scheduled = wp_schedule_single_event( time(), self::BACKUPNOW_HOOKS[ $what ], array( $options ), true );
		if ( is_wp_error( $scheduled ) || false === $scheduled ) {
			return self::error(
				'not_queued',
				__( 'WordPress refused to queue the backup job. Try again in a minute.', 'mosmcp-abilities' ),
				Site_Support::CAUSE_WP_CORE,
				true
			);
		}

		$notes = array(
			__( 'The backup runs in the background and usually takes a few minutes. Track it with mosmcp/updraftplus-get-backup-progress using this job_id.', 'mosmcp-abilities' ),
		);
		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			$notes[] = __( 'WP-Cron is switched off on this site (DISABLE_WP_CRON), so the backup starts when the server\'s scheduled task next calls wp-cron.php.', 'mosmcp-abilities' );
		} else {
			spawn_cron();
		}

		$services = $core->get_canonical_service_list();
		if ( empty( $options['nocloud'] ) && empty( $services ) ) {
			$notes[] = __( 'No remote storage is configured, so this backup will stay on this server only.', 'mosmcp-abilities' );
		}

		return array(
			'job_id'         => $job_id,
			'queued'         => true,
			'what'           => $what,
			'label'          => isset( $options['label'] ) ? $options['label'] : '',
			'send_to_remote' => empty( $options['nocloud'] ) && ! empty( $services ),
			'notes'          => $notes,
		);
	}

	// ---------------------------------------------------------------------
	// Scheduling.
	// ---------------------------------------------------------------------

	/**
	 * Valid schedule IDs for files or database, as UpdraftPlus's settings page offers them.
	 *
	 * @param string $what_for files or db.
	 * @return array<string, string> id => label
	 */
	public static function intervals( $what_for ) {
		$core      = self::core();
		$schedules = wp_get_schedules();

		if ( method_exists( $core, 'is_restricted_hosting' ) && $core->is_restricted_hosting( 'only_one_backup_per_month' ) ) {
			$schedules = array_intersect_key( $schedules, array( 'monthly' => true ) );
		} elseif ( 'db' !== $what_for ) {
			unset( $schedules['everyhour'] );
		}

		if ( function_exists( 'updraftplus_list_cron_schedules' ) ) {
			$schedules = array_intersect_key( (array) updraftplus_list_cron_schedules(), $schedules );
		}

		$out = array( 'manual' => __( 'Manual', 'mosmcp-abilities' ) );
		foreach ( $schedules as $id => $data ) {
			$out[ (string) $id ] = isset( $data['display'] ) ? Output_Sanitizer::clean_text( $data['display'], 60 ) : (string) $id;
		}

		return $out;
	}

	/**
	 * Seconds between runs for a schedule ID (0 for manual / unknown).
	 *
	 * @param string $interval Schedule ID.
	 * @return int
	 */
	public static function interval_seconds( $interval ) {
		$schedules = wp_get_schedules();

		return isset( $schedules[ $interval ]['interval'] ) ? (int) $schedules[ $interval ]['interval'] : 0;
	}

	/**
	 * The current schedule and retention.
	 *
	 * @return array<string, mixed>
	 */
	public static function schedule_state() {
		$files    = (string) self::option( 'updraft_interval', 'manual' );
		$database = (string) self::option( 'updraft_interval_database', $files );
		$retain   = (int) self::option( 'updraft_retain', 2 );
		$retain_d = (int) self::option( 'updraft_retain_db', $retain );

		return array(
			'files_interval'       => '' !== $files ? $files : 'manual',
			'database_interval'    => '' !== $database ? $database : 'manual',
			'retain_files'         => max( 1, $retain ),
			'retain_database'      => max( 1, $retain_d ),
			'next_files_backup'    => Output_Sanitizer::time_iso( wp_next_scheduled( 'updraft_backup' ) ),
			'next_database_backup' => Output_Sanitizer::time_iso( wp_next_scheduled( 'updraft_backup_database' ) ),
		);
	}
}
