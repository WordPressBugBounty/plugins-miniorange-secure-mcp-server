<?php
/**
 * Execute callbacks for the UpdraftPlus status, backup-set, job and log abilities.
 *
 * @package Mosmcp_Abilities_Library
 */

namespace MoSMCP\Abilities\Packs\Updraftplus;

use MoSMCP\Abilities\Packs\Site\Site_Support;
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
 * Class Updraftplus_Backup_Provider
 */
class Updraftplus_Backup_Provider {

	/**
	 * Largest slice of a log file read from disk.
	 */
	const LOG_READ_BYTES = 524288;

	/**
	 * Maximum backup label length. Our own cap to keep labels readable in the
	 * UpdraftPlus backup list; UpdraftPlus itself documents no limit.
	 *
	 * @var int
	 */
	const MAX_LABEL_LENGTH = 80;

	/**
	 * Overall backup state and configuration.
	 *
	 * @param array<string, mixed> $input Ability input (unused).
	 * @return array<string, mixed>|WP_Error
	 */
	public static function get_status( $input = array() ) {
		unset( $input );

		return Updraftplus_Support::guarded(
			static function () {
				$core     = Updraftplus_Support::core();
				$history  = Updraftplus_Support::history();
				$history  = is_array( $history ) ? $history : array();
				$services = $core->get_canonical_service_list();
				$schedule = Updraftplus_Support::schedule_state();
				$jobs     = Updraftplus_Support::active_jobs();
				$last     = Updraftplus_Support::option( 'updraft_last_backup', array() );
				$last     = is_array( $last ) ? $last : array();
				$dir      = Updraftplus_Support::backup_dir();

				$latest = null;
				foreach ( $history as $timestamp => $set ) {
					if ( is_array( $set ) && Updraftplus_Support::is_complete_set( $set ) ) {
						$latest = Updraftplus_Support::describe_set( $timestamp, $set );
						break;
					}
				}

				// UpdraftPlus keeps warnings in the same list as errors.
				$error_count   = 0;
				$warning_count = 0;
				foreach ( isset( $last['errors'] ) ? (array) $last['errors'] : array() as $recorded ) {
					$level = is_array( $recorded ) && isset( $recorded['level'] ) ? (string) $recorded['level'] : 'error';
					if ( 'warning' === $level ) {
						++$warning_count;
					} elseif ( 'error' === $level ) {
						++$error_count;
					}
				}

				$notes = array();
				if ( 'manual' === $schedule['files_interval'] && 'manual' === $schedule['database_interval'] ) {
					$notes[] = __( 'No automatic backups are scheduled; backups only happen when someone starts one.', 'mosmcp-abilities' );
				}
				if ( empty( $services ) ) {
					$notes[] = __( 'No remote storage is set up, so every backup stays on this server and would be lost with it.', 'mosmcp-abilities' );
				}
				if ( null === $latest ) {
					$notes[] = __( 'There are no backups yet.', 'mosmcp-abilities' );
				}

				$result = array(
					'updraftplus_version'       => isset( $core->version ) ? (string) $core->version : '',
					'configured'                => null !== $latest || ! empty( $services ) || 'manual' !== $schedule['files_interval'],
					'schedule'                  => array(
						'files'    => $schedule['files_interval'],
						'database' => $schedule['database_interval'],
					),
					'remote_storage'            => array_values( array_map( array( Updraftplus_Support::class, 'service_name' ), $services ) ),
					'backup_count'              => count( $history ),
					'last_job'                  => array(
						'job_id'        => isset( $last['backup_nonce'] ) && Updraftplus_Support::is_job_id( $last['backup_nonce'] ) ? (string) $last['backup_nonce'] : '',
						'started_at'    => isset( $last['backup_time'] ) ? Output_Sanitizer::time_iso( $last['backup_time'] ) : '',
						'succeeded'     => ! empty( $last['success'] ),
						'error_count'   => $error_count,
						'warning_count' => $warning_count,
					),
					'running_jobs'              => Updraftplus_Support::job_ids( $jobs ),
					'backup_dir_writable'       => '' !== $dir && is_dir( $dir ) && wp_is_writable( $dir ),
					'delete_local_after_upload' => Updraftplus_Support::delete_local(),
					'last_log_message'          => Updraftplus_Support::clean_log_line( \UpdraftPlus_Options::get_updraft_lastmessage(), 300 ),
					'notes'                     => $notes,
				);

				if ( null !== $latest ) {
					$result['latest_backup'] = $latest;
				}

				return $result;
			}
		);
	}

	/**
	 * Backup history, newest first.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function list_backups( $input = array() ) {
		$input    = is_array( $input ) ? $input : array();
		$per_page = max( 1, min( 100, isset( $input['per_page'] ) ? (int) $input['per_page'] : 20 ) );
		$offset   = max( 0, isset( $input['offset'] ) ? (int) $input['offset'] : 0 );

		return Updraftplus_Support::guarded(
			static function () use ( $per_page, $offset ) {
				$history = Updraftplus_Support::history();
				$history = is_array( $history ) ? $history : array();
				$rows    = array();

				foreach ( array_slice( $history, $offset, $per_page, true ) as $timestamp => $set ) {
					if ( is_array( $set ) ) {
						$rows[] = Updraftplus_Support::describe_set( $timestamp, $set );
					}
				}

				$notes = array();
				if ( $offset + count( $rows ) < count( $history ) ) {
					$notes[] = sprintf(
						/* translators: %d: next offset. */
						__( 'More backups exist. Call again with offset %d.', 'mosmcp-abilities' ),
						$offset + count( $rows )
					);
				}

				return array(
					'total'   => count( $history ),
					'showing' => count( $rows ),
					'offset'  => $offset,
					'backups' => $rows,
					'notes'   => $notes,
				);
			}
		);
	}

	/**
	 * Details of one backup set.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function get_backup( $input = array() ) {
		$input = is_array( $input ) ? $input : array();

		return Updraftplus_Support::guarded(
			static function () use ( $input ) {
				$found = Updraftplus_Support::find_set( $input );
				if ( $found instanceof WP_Error ) {
					return $found;
				}
				list( $timestamp, $set ) = $found;

				// Archive names are not returned: they embed the job ID and can be downloaded directly where .htaccess is ignored (nginx).
				$files = array();
				foreach ( Updraftplus_Support::set_files( $set ) as $file ) {
					$path    = Updraftplus_Support::local_path( $file['file'] );
					$files[] = array(
						'component'      => $file['entity'],
						'part'           => $file['part'],
						'size_bytes'     => $file['size'],
						'stored_locally' => '' !== $path && is_file( $path ),
						'has_checksum'   => '' !== $file['sha1'],
						'encrypted'      => (bool) preg_match( '/\.crypt$/', $file['file'] ),
					);
				}

				$nonce    = isset( $set['nonce'] ) ? (string) $set['nonce'] : '';
				$log      = Updraftplus_Support::is_job_id( $nonce ) ? Updraftplus_Support::core()->get_logfile_name( $nonce ) : '';
				$describe = Updraftplus_Support::describe_set( $timestamp, $set );
				$notes    = array();
				if ( $describe['upload_unconfirmed'] ) {
					$notes[] = self::unconfirmed_note();
				}

				return array_merge(
					$describe,
					array(
						'files'              => $files,
						'created_by_version' => isset( $set['created_by_version'] ) ? sanitize_text_field( (string) $set['created_by_version'] ) : '',
						'multisite'          => ! empty( $set['is_multisite'] ),
						'log_available'      => '' !== $log && is_file( $log ),
						'notes'              => $notes,
					)
				);
			}
		);
	}

	/**
	 * Progress of a running job, or of every active job.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function get_backup_progress( $input = array() ) {
		$input  = is_array( $input ) ? $input : array();
		$job_id = isset( $input['job_id'] ) ? strtolower( trim( (string) $input['job_id'] ) ) : '';

		if ( '' !== $job_id && ! Updraftplus_Support::is_job_id( $job_id ) ) {
			return self::invalid_job_id();
		}

		return Updraftplus_Support::guarded(
			static function () use ( $job_id ) {
				$active = Updraftplus_Support::active_jobs();
				$jobs   = array();

				if ( '' !== $job_id ) {
					$job = Updraftplus_Support::describe_job( $job_id, isset( $active[ $job_id ] ) ? $active[ $job_id ] : null );
					if ( 'unknown' === $job['state'] ) {
						return Updraftplus_Support::error(
							'job_not_found',
							__( 'No backup job with that ID is running, queued or recorded. It may never have started; check mosmcp/updraftplus-list-backups.', 'mosmcp-abilities' ),
							Site_Support::CAUSE_NOT_FOUND
						);
					}
					$jobs[] = $job;
				} else {
					foreach ( $active as $id => $entry ) {
						$jobs[] = Updraftplus_Support::describe_job( (string) $id, $entry );
					}
				}

				$notes = array();
				foreach ( $jobs as $job ) {
					if ( $job['possibly_stalled'] ) {
						$notes[] = sprintf(
							/* translators: %s: job ID. */
							__( 'Job %s has reported no activity for over 15 minutes. It may be waiting for WP-Cron, or stuck; mosmcp/updraftplus-get-backup-log shows why, and mosmcp/updraftplus-cancel-backup stops it.', 'mosmcp-abilities' ),
							$job['job_id']
						);
					}
					if ( 'queued' === $job['state'] ) {
						$notes[] = __( 'A queued job starts when WP-Cron next runs, normally on the next visit to the site.', 'mosmcp-abilities' );
					}
					if ( 'finished' === $job['state'] && 'no' === $job['succeeded'] ) {
						$notes[] = __( 'The backup finished with errors. mosmcp/updraftplus-get-backup-log explains them.', 'mosmcp-abilities' );
					}
				}
				if ( '' === $job_id && empty( $jobs ) ) {
					$notes[] = __( 'No backup is running.', 'mosmcp-abilities' );
				}

				return array(
					'running' => count(
						array_filter(
							$jobs,
							static function ( $job ) {
								return in_array( $job['state'], array( 'running', 'queued' ), true );
							}
						)
					),
					'jobs'    => $jobs,
					'notes'   => array_values( array_unique( $notes ) ),
				);
			}
		);
	}

	/**
	 * Starts a manual backup.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function start_backup( $input = array() ) {
		$input       = is_array( $input ) ? $input : array();
		$what        = isset( $input['what'] ) ? (string) $input['what'] : 'all';
		$skip_remote = Site_Support::bool_input( $input, 'skip_remote', false );

		if ( ! isset( Updraftplus_Support::BACKUPNOW_HOOKS[ $what ] ) ) {
			return self::invalid_what();
		}

		return Updraftplus_Support::guarded(
			static function () use ( $what, $skip_remote, $input ) {
				$unconfirmed = Updraftplus_Support::require_confirm(
					$input,
					static function () use ( $skip_remote ) {
						return __( 'a backup runs in the background for several minutes and uses server resources', 'mosmcp-abilities' ) . '. ' . Updraftplus_Support::retention_text( $skip_remote );
					}
				);
				if ( $unconfirmed instanceof WP_Error ) {
					return $unconfirmed;
				}

				return Updraftplus_Support::queue_backup(
					array(
						'what'        => $what,
						'skip_remote' => $skip_remote,
						'always_keep' => Site_Support::bool_input( $input, 'always_keep', false ),
					)
				);
			}
		);
	}

	/**
	 * Starts a labelled backup as a rollback point before a risky change.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function backup_before_change( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		$what  = isset( $input['what'] ) ? (string) $input['what'] : 'all';

		// UpdraftPlus stores the label as given but prints it unescaped in wp-admin, so markup characters are removed.
		// Removed before sanitize_text_field(), which would otherwise store a lone "<" as "&lt;".
		$raw       = isset( $input['change'] ) && is_scalar( $input['change'] ) ? str_replace( array( '<', '>' ), '', (string) $input['change'] ) : '';
		$label     = trim( (string) preg_replace( '/\s+/', ' ', sanitize_text_field( $raw ) ) );
		$shortened = self::text_length( $label ) > self::MAX_LABEL_LENGTH;
		if ( $shortened ) {
			$label = rtrim( function_exists( 'mb_substr' ) ? mb_substr( $label, 0, self::MAX_LABEL_LENGTH ) : substr( $label, 0, self::MAX_LABEL_LENGTH ) );
		}

		if ( '' === $label ) {
			return Updraftplus_Support::error(
				'label_required',
				__( 'Describe the change in "change" (for example "Before updating WooCommerce to 8.5.1"). It becomes the backup\'s label, so the right rollback point can be found later.', 'mosmcp-abilities' ),
				Site_Support::CAUSE_INVALID_INPUT
			);
		}
		if ( ! isset( Updraftplus_Support::BACKUPNOW_HOOKS[ $what ] ) ) {
			return self::invalid_what();
		}

		return Updraftplus_Support::guarded(
			static function () use ( $what, $label, $shortened, $input ) {
				$unconfirmed = Updraftplus_Support::require_confirm(
					$input,
					static function () use ( $label ) {
						return sprintf(
							/* translators: %s: label. */
							__( 'a backup labelled "%s" runs in the background for several minutes before the change is made', 'mosmcp-abilities' ),
							$label
						) . '. ' . Updraftplus_Support::retention_text();
					}
				);
				if ( $unconfirmed instanceof WP_Error ) {
					return $unconfirmed;
				}

				$queued = Updraftplus_Support::queue_backup(
					array(
						'what'        => $what,
						'label'       => $label,
						'skip_remote' => false,
						'always_keep' => Site_Support::bool_input( $input, 'always_keep', false ),
					)
				);

				if ( is_array( $queued ) ) {
					array_unshift(
						$queued['notes'],
						__( 'Do not make the change yet. Poll mosmcp/updraftplus-get-backup-progress with this job_id until state is finished and succeeded is yes, then go ahead.', 'mosmcp-abilities' )
					);
					if ( $shortened ) {
						$queued['notes'][] = sprintf(
							/* translators: %d: maximum label length. */
							__( 'The label was shortened to %d characters.', 'mosmcp-abilities' ),
							self::MAX_LABEL_LENGTH
						);
					}
				}

				return $queued;
			}
		);
	}

	/**
	 * Deletes a backup set from this server with UpdraftPlus's own deletion, leaving remote copies alone.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function delete_backup( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		$id    = isset( $input['backup_id'] ) ? trim( (string) $input['backup_id'] ) : '';

		if ( '' === $id || 'latest' === $id ) {
			return Updraftplus_Support::error(
				'backup_id_required',
				__( 'Name the exact backup_id to delete, as listed by mosmcp/updraftplus-list-backups. "latest" is not accepted for deletion.', 'mosmcp-abilities' ),
				Site_Support::CAUSE_INVALID_INPUT
			);
		}

		return Updraftplus_Support::guarded(
			static function () use ( $input ) {
				$found = Updraftplus_Support::find_set( $input );
				if ( $found instanceof WP_Error ) {
					return $found;
				}
				list( $timestamp, $set ) = $found;

				$nonce = isset( $set['nonce'] ) ? (string) $set['nonce'] : '';
				if ( '' !== $nonce && isset( Updraftplus_Support::active_jobs()[ $nonce ] ) ) {
					return Updraftplus_Support::error(
						'backup_in_progress',
						__( 'That backup is still being created. Wait for it to finish or cancel it first.', 'mosmcp-abilities' ),
						Site_Support::CAUSE_CONFLICT,
						true
					);
				}
				if ( ! empty( $set['always_keep'] ) ) {
					return Updraftplus_Support::error(
						'always_keep',
						__( 'That backup is marked "Always keep" in UpdraftPlus. Unmark it under Settings > UpdraftPlus Backups > Existing backups first if it really should go.', 'mosmcp-abilities' ),
						Site_Support::CAUSE_CONFLICT
					);
				}

				$local  = array();
				$labels = array();
				$bytes  = 0;
				foreach ( Updraftplus_Support::set_files( $set ) as $file ) {
					$path = Updraftplus_Support::local_path( $file['file'] );
					if ( '' !== $path && is_file( $path ) ) {
						$local[ $file['file'] ]  = $path;
						$labels[ $file['file'] ] = $file['entity'] . ' part ' . $file['part'];
						$bytes                  += (int) filesize( $path );
					}
				}

				if ( empty( $local ) ) {
					return Updraftplus_Support::error(
						'no_local_files',
						__( 'That backup has no files stored on this server, so there is nothing to free. Its remote copies are managed from UpdraftPlus in wp-admin.', 'mosmcp-abilities' ),
						Site_Support::CAUSE_NOT_FOUND
					);
				}

				$services   = Updraftplus_Support::set_services( $set );
				$names      = array_map( array( Updraftplus_Support::class, 'service_name' ), $services );
				$size       = size_format( $bytes );
				$created    = Output_Sanitizer::time_iso( $timestamp );
				$unverified = Updraftplus_Support::upload_unconfirmed( $set, count( $local ) );

				if ( empty( $services ) ) {
					$what = sprintf(
						/* translators: 1: date, 2: size. */
						__( 'the backup from %1$s (%2$s) exists only on this server, so deleting it removes the restore point completely', 'mosmcp-abilities' ),
						$created,
						$size
					);
				} elseif ( $unverified ) {
					// The recorded destinations are only the plan; an upload that failed leaves this as the only copy.
					$what = sprintf(
						/* translators: 1: date, 2: size, 3: storage names. */
						__( 'the backup from %1$s (%2$s) was set to be sent to %3$s, but there is no sign the upload finished, so this server may hold the only copy and deleting it may remove the restore point completely', 'mosmcp-abilities' ),
						$created,
						$size,
						implode( ', ', $names )
					);
				} else {
					$what = sprintf(
						/* translators: 1: date, 2: size, 3: storage names. */
						__( 'the backup from %1$s (%2$s) is deleted from this server and removed from UpdraftPlus\'s list of backups. Its copy in %3$s is not deleted, but it no longer appears in UpdraftPlus until someone runs "Rescan remote storage" in wp-admin', 'mosmcp-abilities' ),
						$created,
						$size,
						implode( ', ', $names )
					);
				}

				$unconfirmed = Site_Support::require_confirm( $input, $what );
				if ( $unconfirmed instanceof WP_Error ) {
					return $unconfirmed;
				}

				// UpdraftPlus's own deletion, local only: removes the local archives, the log and the history entry.
				$result = self::delete_set_with_updraftplus( $timestamp );
				if ( $result instanceof WP_Error ) {
					return $result;
				}

				$left = array();
				foreach ( array_keys( $local ) as $file ) {
					if ( is_file( Updraftplus_Support::local_path( $file ) ) ) {
						$left[] = $labels[ $file ];
					}
				}

				$notes = array();
				if ( ! empty( $services ) ) {
					$notes[] = __( 'Remote copies were left untouched. To list them in UpdraftPlus again, use "Rescan remote storage" under Settings > UpdraftPlus Backups.', 'mosmcp-abilities' );
				}
				if ( ! empty( $left ) ) {
					$notes[] = __( 'Some files could not be deleted; check the backup folder permissions.', 'mosmcp-abilities' );
				}

				return array(
					'backup_id'          => (string) $timestamp,
					'deleted_files'      => count( $local ) - count( $left ),
					'freed_bytes'        => $bytes,
					'files_not_deleted'  => $left,
					'remote_copies_kept' => $names,
					'notes'              => $notes,
				);
			}
		);
	}

	/**
	 * Stops a running or queued backup.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function cancel_backup( $input = array() ) {
		$input  = is_array( $input ) ? $input : array();
		$job_id = isset( $input['job_id'] ) ? strtolower( trim( (string) $input['job_id'] ) ) : '';

		if ( ! Updraftplus_Support::is_job_id( $job_id ) ) {
			return self::invalid_job_id();
		}

		return Updraftplus_Support::guarded(
			static function () use ( $job_id, $input ) {
				$active = Updraftplus_Support::active_jobs();
				if ( ! isset( $active[ $job_id ] ) ) {
					return Updraftplus_Support::error(
						'job_not_active',
						__( 'That backup is not running or queued; it may already have finished. Check with mosmcp/updraftplus-get-backup-progress.', 'mosmcp-abilities' ),
						Site_Support::CAUSE_NOT_FOUND,
						false,
						array( 'use_instead' => 'mosmcp/updraftplus-get-backup-progress' )
					);
				}

				$unconfirmed = Updraftplus_Support::require_confirm(
					$input,
					sprintf(
						/* translators: %s: job ID. */
						__( 'backup job %s is stopped and the partial backup it was making will not be usable', 'mosmcp-abilities' ),
						$job_id
					)
				);
				if ( $unconfirmed instanceof WP_Error ) {
					return $unconfirmed;
				}

				if ( 'queued' === $active[ $job_id ]['state'] ) {
					foreach ( Updraftplus_Support::BACKUPNOW_HOOKS as $hook ) {
						$event_args = self::queued_args( $hook, $job_id );
						if ( null !== $event_args ) {
							wp_clear_scheduled_hook( $hook, $event_args );
						}
					}
				} else {
					if ( ! class_exists( 'UpdraftPlus_Commands' ) && function_exists( 'updraft_try_include_file' ) ) {
						updraft_try_include_file( 'includes/class-commands.php', 'include_once' );
					}
					$commands = new \UpdraftPlus_Commands( null );
					$response = $commands->activejobs_delete( $job_id );
					if ( is_wp_error( $response ) ) {
						return Updraftplus_Support::error( 'cancel_failed', self::command_error_message( $response ), Site_Support::CAUSE_HOST_ENVIRONMENT, true );
					}
				}

				$still = isset( Updraftplus_Support::active_jobs()[ $job_id ] );

				return array(
					'job_id'    => $job_id,
					'cancelled' => ! $still,
					'was'       => $active[ $job_id ]['state'],
					'notes'     => $still
						? array( __( 'UpdraftPlus did not confirm the cancellation. Try again, or stop it from Settings > UpdraftPlus Backups.', 'mosmcp-abilities' ) )
						: array( __( 'A backup process that is mid-step stops at its next checkpoint, normally within a minute.', 'mosmcp-abilities' ) ),
				);
			}
		);
	}

	/**
	 * Tail of a job's log, sanitized, with errors and warnings picked out.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function get_backup_log( $input = array() ) {
		$input       = is_array( $input ) ? $input : array();
		$job_id      = isset( $input['job_id'] ) ? strtolower( trim( (string) $input['job_id'] ) ) : '';
		$lines       = max( 1, min( 500, isset( $input['lines'] ) ? (int) $input['lines'] : 100 ) );
		$errors_only = Site_Support::bool_input( $input, 'errors_only', false );

		if ( '' !== $job_id && ! Updraftplus_Support::is_job_id( $job_id ) ) {
			return self::invalid_job_id();
		}

		return Updraftplus_Support::guarded(
			static function () use ( $job_id, $lines, $errors_only ) {
				$core = Updraftplus_Support::core();

				if ( '' === $job_id ) {
					$latest = $core->last_modified_log();
					$job_id = is_array( $latest ) && isset( $latest[2] ) && Updraftplus_Support::is_job_id( (string) $latest[2] ) ? (string) $latest[2] : '';
					if ( '' === $job_id ) {
						return Updraftplus_Support::error( 'no_logs', __( 'UpdraftPlus has no backup logs yet.', 'mosmcp-abilities' ), Site_Support::CAUSE_NOT_FOUND );
					}
				}

				$file = $core->get_logfile_name( $job_id );
				if ( ! is_file( $file ) || ! is_readable( $file ) ) {
					return Updraftplus_Support::error(
						'log_not_found',
						__( 'There is no log for that job on this server. Logs are removed when their backup set is deleted.', 'mosmcp-abilities' ),
						Site_Support::CAUSE_NOT_FOUND
					);
				}

				$size  = (int) filesize( $file );
				$start = max( 0, $size - self::LOG_READ_BYTES );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file inside the UpdraftPlus backup folder, path built from a validated job ID.
				$raw = (string) file_get_contents( $file, false, null, $start );
				$all = preg_split( '/\r\n|\r|\n/', $raw );
				if ( $start > 0 ) {
					array_shift( $all ); // Partial first line.
				}
				$all = array_values( array_filter( (array) $all, 'strlen' ) );

				/*
				 * UpdraftPlus writes warnings with a "[Warning]" marker, but keeps
				 * error-level messages out of the log (only an English notice line
				 * appears) and records them on the last-backup record instead. That
				 * record is authoritative for the most recent job; for older jobs a
				 * strict, case-sensitive scan is used so phrases such as "Will not
				 * raise an error" or "zip warning" are not reported as problems.
				 */
				$errors   = array();
				$warnings = array();
				$source   = 'log_scan';
				foreach ( $all as $line ) {
					if ( preg_match( '/^\S+ \(\d+\) \[Warning\] /', $line ) ) {
						$warnings[] = Updraftplus_Support::clean_log_line( $line );
					} elseif ( preg_match( '/(?:^\S+ \(\d+\) (?:ERROR|Error:|FATAL))|PHP (?:Fatal|Parse) error|Uncaught \w*Exception/', $line ) ) {
						$errors[] = Updraftplus_Support::clean_log_line( $line );
					}
				}

				$last_backup = Updraftplus_Support::option( 'updraft_last_backup', array() );
				if ( is_array( $last_backup ) && isset( $last_backup['backup_nonce'] ) && $last_backup['backup_nonce'] === $job_id && isset( $last_backup['errors'] ) ) {
					$source = 'recorded';
					$errors = array();
					foreach ( (array) $last_backup['errors'] as $recorded ) {
						$level   = is_array( $recorded ) && isset( $recorded['level'] ) ? (string) $recorded['level'] : 'error';
						$message = is_array( $recorded ) && isset( $recorded['message'] ) ? $recorded['message'] : ( is_string( $recorded ) ? $recorded : '' );
						if ( 'error' === $level && is_scalar( $message ) && '' !== (string) $message ) {
							$errors[] = Updraftplus_Support::clean_log_line( Output_Sanitizer::clean_text( $message, 1000 ) );
						}
					}
				}

				$picked = $errors_only ? array_merge( $errors, $warnings ) : $all;
				$tail   = array_slice( $picked, -$lines );
				if ( ! $errors_only ) {
					$tail = array_map( array( Updraftplus_Support::class, 'clean_log_line' ), $tail );
				}

				$complete = Updraftplus_Support::backup_complete_in_log( $job_id );

				return array(
					'job_id'        => $job_id,
					'size_bytes'    => $size,
					'truncated'     => $start > 0 || count( $picked ) > $lines,
					'completed_ok'  => $complete,
					'errors_source' => $source,
					'error_count'   => count( $errors ),
					'warning_count' => count( $warnings ),
					'errors'        => array_slice( array_values( array_unique( $errors ) ), -50 ),
					'lines'         => array_values( $tail ),
					'notes'         => array( __( 'Server paths are removed, and anything that looks like a password, key, token or email address is masked.', 'mosmcp-abilities' ) ),
				);
			}
		);
	}

	/**
	 * Where each recent backup was sent, from UpdraftPlus's backup history.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function list_remote_copies( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		$limit = max( 1, min( 50, isset( $input['per_page'] ) ? (int) $input['per_page'] : 10 ) );

		return Updraftplus_Support::guarded(
			static function () use ( $limit ) {
				$core       = Updraftplus_Support::core();
				$rows       = array();
				$local      = 0;
				$unverified = 0;
				$history    = Updraftplus_Support::history();
				$history    = is_array( $history ) ? $history : array();

				foreach ( array_slice( $history, 0, $limit, true ) as $timestamp => $set ) {
					if ( ! is_array( $set ) ) {
						continue;
					}
					$describe    = Updraftplus_Support::describe_set( $timestamp, $set );
					$local      += $describe['local_only'] ? 1 : 0;
					$unverified += $describe['upload_unconfirmed'] ? 1 : 0;

					$rows[] = array(
						'backup_id'          => $describe['backup_id'],
						'created_at'         => $describe['created_at'],
						'label'              => $describe['label'],
						'destinations'       => $describe['remote_storage'],
						'upload_unconfirmed' => $describe['upload_unconfirmed'],
						'file_count'         => $describe['file_count'],
						'local_files'        => $describe['local_files'],
					);
				}

				$notes = array( __( 'Destinations are the remote storage each backup was set to be sent to, as recorded in UpdraftPlus\'s backup history; UpdraftPlus does not update them when an upload fails. Storage settings and credentials are never returned.', 'mosmcp-abilities' ) );
				if ( $local > 0 ) {
					$notes[] = sprintf(
						/* translators: %d: number of backups. */
						_n( '%d backup exists only on this server and would be lost with it.', '%d backups exist only on this server and would be lost with it.', $local, 'mosmcp-abilities' ),
						$local
					);
				}
				if ( $unverified > 0 ) {
					$notes[] = sprintf(
						/* translators: %d: number of backups. */
						_n( '%d backup was set to be sent to remote storage but shows no sign the upload finished (upload_unconfirmed); it may exist only on this server. mosmcp/updraftplus-get-backup-log explains why.', '%d backups were set to be sent to remote storage but show no sign the upload finished (upload_unconfirmed); they may exist only on this server. mosmcp/updraftplus-get-backup-log explains why.', $unverified, 'mosmcp-abilities' ),
						$unverified
					);
				}

				return array(
					'configured_storage'       => array_values( array_map( array( Updraftplus_Support::class, 'service_name' ), $core->get_canonical_service_list() ) ),
					'showing'                  => count( $rows ),
					'local_only_count'         => $local,
					'upload_unconfirmed_count' => $unverified,
					'backups'                  => $rows,
					'notes'                    => $notes,
				);
			}
		);
	}

	// ---------------------------------------------------------------------
	// Internals.
	// ---------------------------------------------------------------------

	/**
	 * Deletes a whole local-only set through UpdraftPlus's command layer.
	 *
	 * @param int $timestamp Set timestamp.
	 * @return true|WP_Error
	 */
	private static function delete_set_with_updraftplus( $timestamp ) {
		if ( ! class_exists( 'UpdraftPlus_Commands' ) && function_exists( 'updraft_try_include_file' ) ) {
			updraft_try_include_file( 'includes/class-commands.php', 'include_once' );
		}

		$commands = new \UpdraftPlus_Commands( null );
		$result   = $commands->deleteset(
			array(
				'backup_timestamp' => (string) $timestamp,
				'delete_remote'    => false,
				'is_continuation'  => false,
			)
		);

		if ( is_wp_error( $result ) ) {
			return Updraftplus_Support::error( 'delete_failed', self::command_error_message( $result ), Site_Support::CAUSE_HOST_ENVIRONMENT, true );
		}
		if ( is_array( $result ) && isset( $result['result'] ) && 'error' === $result['result'] ) {
			return Updraftplus_Support::error(
				'delete_failed',
				isset( $result['message'] ) ? Output_Sanitizer::clean_text( $result['message'] ) : __( 'UpdraftPlus could not delete the backup.', 'mosmcp-abilities' ),
				Site_Support::CAUSE_HOST_ENVIRONMENT,
				true
			);
		}

		return true;
	}

	/**
	 * The exact event args of a queued backup-now job, for unscheduling.
	 *
	 * @param string $hook   Hook name.
	 * @param string $job_id Job ID.
	 * @return array<int, mixed>|null
	 */
	private static function queued_args( $hook, $job_id ) {
		foreach ( (array) _get_cron_array() as $hooks ) {
			if ( empty( $hooks[ $hook ] ) ) {
				continue;
			}
			foreach ( (array) $hooks[ $hook ] as $event ) {
				if ( isset( $event['args'][0]['use_nonce'] ) && $event['args'][0]['use_nonce'] === $job_id ) {
					return $event['args'];
				}
			}
		}

		return null;
	}

	/**
	 * Note for a set whose upload is not confirmed.
	 *
	 * @return string
	 */
	private static function unconfirmed_note() {
		return __( 'This backup was set to be sent to remote storage, but there is no sign the upload finished, so it may exist only on this server. mosmcp/updraftplus-get-backup-log explains why.', 'mosmcp-abilities' );
	}

	/**
	 * Message of an UpdraftPlus command error. UpdraftPlus_Commands returns a
	 * WP_Error with no message when its own permission check fails.
	 *
	 * @param WP_Error $error Error.
	 * @return string
	 */
	private static function command_error_message( WP_Error $error ) {
		$message = Output_Sanitizer::clean_text( $error->get_error_message() );
		if ( '' !== $message ) {
			return $message;
		}

		$code = (string) $error->get_error_code();
		if ( 'updraftplus_permission_denied' === $code ) {
			return __( 'UpdraftPlus refused the request: this account is not allowed to manage UpdraftPlus on this site.', 'mosmcp-abilities' );
		}
		if ( 'no_updraftplus' === $code ) {
			return __( 'UpdraftPlus could not load its admin components in this request. Try again, or use Settings > UpdraftPlus Backups in wp-admin.', 'mosmcp-abilities' );
		}

		return sprintf(
			/* translators: %s: error code. */
			__( 'UpdraftPlus refused the request (%s).', 'mosmcp-abilities' ),
			sanitize_key( $code )
		);
	}

	/**
	 * Character length, multibyte-aware where available.
	 *
	 * @param string $text Text.
	 * @return int
	 */
	private static function text_length( $text ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );
	}

	/**
	 * Error for a malformed job ID.
	 *
	 * @return WP_Error
	 */
	private static function invalid_job_id() {
		return Updraftplus_Support::error(
			'invalid_job_id',
			__( 'A job ID is the 12-character code UpdraftPlus assigns to a backup, as returned by mosmcp/updraftplus-start-backup or listed by mosmcp/updraftplus-get-backup-progress.', 'mosmcp-abilities' ),
			Site_Support::CAUSE_INVALID_INPUT
		);
	}

	/**
	 * Error for an unknown "what" value.
	 *
	 * @return WP_Error
	 */
	private static function invalid_what() {
		return Updraftplus_Support::error(
			'invalid_what',
			__( 'what must be all, files or database.', 'mosmcp-abilities' ),
			Site_Support::CAUSE_INVALID_INPUT
		);
	}
}
