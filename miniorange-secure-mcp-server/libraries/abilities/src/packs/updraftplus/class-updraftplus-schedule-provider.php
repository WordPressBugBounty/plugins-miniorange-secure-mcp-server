<?php
/**
 * Execute callbacks for the UpdraftPlus schedule abilities.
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
 * Class Updraftplus_Schedule_Provider
 */
class Updraftplus_Schedule_Provider {

	// ---------------------------------------------------------------------
	// Schedule.
	// ---------------------------------------------------------------------

	/**
	 * Current schedule, retention and next runs.
	 *
	 * @param array<string, mixed> $input Ability input (unused).
	 * @return array<string, mixed>|WP_Error
	 */
	public static function get_schedule( $input = array() ) {
		unset( $input );

		return Updraftplus_Support::guarded(
			static function () {
				$state = Updraftplus_Support::schedule_state();

				return array_merge(
					$state,
					array(
						'available_files_intervals'    => array_keys( Updraftplus_Support::intervals( 'files' ) ),
						'available_database_intervals' => array_keys( Updraftplus_Support::intervals( 'db' ) ),
						'extra_retention_rules'        => count( (array) Updraftplus_Support::option( 'updraft_retain_extrarules', array() ) ),
						'notes'                        => self::schedule_notes( $state ),
					)
				);
			}
		);
	}

	/**
	 * Changes intervals and/or retention.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function update_schedule( $input = array() ) {
		$input = is_array( $input ) ? $input : array();

		return Updraftplus_Support::guarded(
			static function () use ( $input ) {
				$changes = array();
				$files   = Updraftplus_Support::intervals( 'files' );
				$dbs     = Updraftplus_Support::intervals( 'db' );

				if ( isset( $input['files_interval'] ) ) {
					if ( ! isset( $files[ $input['files_interval'] ] ) ) {
						return self::invalid_interval( 'files_interval', array_keys( $files ) );
					}
					$changes['updraft_interval'] = (string) $input['files_interval'];
				}
				if ( isset( $input['database_interval'] ) ) {
					if ( ! isset( $dbs[ $input['database_interval'] ] ) ) {
						return self::invalid_interval( 'database_interval', array_keys( $dbs ) );
					}
					$changes['updraft_interval_database'] = (string) $input['database_interval'];
				}
				foreach ( array(
					'retain_files'    => 'updraft_retain',
					'retain_database' => 'updraft_retain_db',
				) as $key => $option ) {
					if ( isset( $input[ $key ] ) ) {
						$value = (int) $input[ $key ];
						if ( $value < 1 || $value > 9999 ) {
							return Updraftplus_Support::error(
								'invalid_retention',
								sprintf(
									/* translators: %s: field name. */
									__( '%s must be between 1 and 9999 backups.', 'mosmcp-abilities' ),
									$key
								),
								Site_Support::CAUSE_INVALID_INPUT
							);
						}
						$changes[ $option ] = $value;
					}
				}

				if ( empty( $changes ) ) {
					return Updraftplus_Support::error(
						'nothing_to_change',
						__( 'Send at least one of files_interval, database_interval, retain_files or retain_database.', 'mosmcp-abilities' ),
						Site_Support::CAUSE_INVALID_INPUT
					);
				}

				$before = Updraftplus_Support::schedule_state();
				$parts  = array();
				$labels = array(
					'updraft_interval'          => __( 'files backups', 'mosmcp-abilities' ),
					'updraft_interval_database' => __( 'database backups', 'mosmcp-abilities' ),
					'updraft_retain'            => __( 'file backups kept', 'mosmcp-abilities' ),
					'updraft_retain_db'         => __( 'database backups kept', 'mosmcp-abilities' ),
				);
				foreach ( $changes as $option => $value ) {
					$parts[] = $labels[ $option ] . ': ' . $value;
				}

				$what     = implode( '; ', $parts );
				$counts   = self::prunable_counts(
					isset( $changes['updraft_retain'] ) ? (int) $changes['updraft_retain'] : (int) $before['retain_files'],
					isset( $changes['updraft_retain_db'] ) ? (int) $changes['updraft_retain_db'] : (int) $before['retain_database']
				);
				$warnings = array();
				foreach ( array(
					'updraft_retain'    => array( 'retain_files', 'files' ),
					'updraft_retain_db' => array( 'retain_database', 'database' ),
				) as $option => $keys ) {
					if ( ! isset( $changes[ $option ] ) || $changes[ $option ] >= $before[ $keys[0] ] ) {
						continue;
					}
					$over = $counts[ $keys[1] ];
					if ( 'files' === $keys[1] ) {
						$warnings[] = sprintf(
							/* translators: 1: number of backups, 2: new limit. */
							_n( 'with the new limit of %2$d, the next full backup leads to files being deleted from %1$d existing backup', 'with the new limit of %2$d, the next full backup leads to files being deleted from %1$d existing backups', $over, 'mosmcp-abilities' ),
							$over,
							$changes[ $option ]
						);
					} else {
						$warnings[] = sprintf(
							/* translators: 1: number of backups, 2: new limit. */
							_n( 'with the new limit of %2$d, the next full backup leads to the database being deleted from %1$d existing backup', 'with the new limit of %2$d, the next full backup leads to the database being deleted from %1$d existing backups', $over, 'mosmcp-abilities' ),
							$over,
							$changes[ $option ]
						);
					}
				}
				if ( ! empty( $warnings ) ) {
					// UpdraftPlus's prune also deletes remote copies, unlike mosmcp/updraftplus-delete-backup.
					$what .= '. ' . implode( '; ', $warnings ) . '. ' . __( 'When the next backup finishes, UpdraftPlus deletes the oldest backups past the limit, from this server and from remote storage too. Backups marked "Always keep" are never deleted, but they count toward the limit', 'mosmcp-abilities' );
				}
				foreach ( array(
					'updraft_interval'          => array( 'files_interval', __( 'Automatic file backups stop; files are then backed up only when someone starts a backup', 'mosmcp-abilities' ) ),
					'updraft_interval_database' => array( 'database_interval', __( 'Automatic database backups stop; the database is then backed up only when someone starts a backup', 'mosmcp-abilities' ) ),
				) as $option => $info ) {
					if ( isset( $changes[ $option ] ) && 'manual' === $changes[ $option ] && 'manual' !== $before[ $info[0] ] ) {
						$what .= '. ' . $info[1];
					}
				}

				$unconfirmed = Updraftplus_Support::require_confirm( $input, $what );
				if ( $unconfirmed instanceof WP_Error ) {
					return $unconfirmed;
				}

				$core = Updraftplus_Support::core();
				foreach ( $changes as $option => $value ) {
					if ( 'updraft_interval' === $option && ! has_filter( 'sanitize_option_updraft_interval' ) ) {
						// Outside wp-admin the option's registered sanitize callback (which reschedules) is not attached.
						$value = $core->schedule_backup( $value );
					} elseif ( 'updraft_interval_database' === $option && ! has_filter( 'sanitize_option_updraft_interval_database' ) ) {
						$value = $core->schedule_backup_database( $value );
					} elseif ( in_array( $option, array( 'updraft_retain', 'updraft_retain_db' ), true ) && class_exists( 'UpdraftPlus_Manipulation_Functions' ) ) {
						$value = \UpdraftPlus_Manipulation_Functions::retain_range( $value );
					}
					\UpdraftPlus_Options::update_updraft_option( $option, $value );
				}

				$after = Updraftplus_Support::schedule_state();

				return array(
					'before' => $before,
					'after'  => $after,
					'notes'  => self::schedule_notes( $after ),
				);
			}
		);
	}

	// ---------------------------------------------------------------------
	// Internals.
	// ---------------------------------------------------------------------

	/**
	 * How many existing backup sets the prune after the next full backup would
	 * delete files or a database from, walking sets newest first the way
	 * UpdraftPlus's prune does (UpdraftPlus_Backup::prune_retained_backups()):
	 *
	 * - the new backup counts first, so each count starts at 1;
	 * - imported (non-native) sets are neither counted nor deleted;
	 * - an "Always keep" set is never deleted, but counts while the count is
	 *   below the limit (for databases, below the files limit, as UpdraftPlus does);
	 * - an automatic pre-update backup is skipped until the limit is reached,
	 *   then deleted without being counted;
	 * - any other set is deleted once the count has reached the limit, and
	 *   counted otherwise.
	 *
	 * Each file component (plugins, themes, uploads...) and each database is
	 * counted separately, as UpdraftPlus does.
	 *
	 * @param int $retain_files    File backups to keep.
	 * @param int $retain_database Database backups to keep.
	 * @return array{files:int, database:int}
	 */
	private static function prunable_counts( $retain_files, $retain_database ) {
		$counts   = array(
			'files'    => 0,
			'database' => 0,
		);
		$entities = array_keys( (array) Updraftplus_Support::core()->get_backupable_file_entities( true ) );
		$found    = array();

		foreach ( Updraftplus_Support::history() as $set ) {
			if ( ! is_array( $set ) || ( isset( $set['native'] ) && false == $set['native'] ) ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- Mirrors UpdraftPlus's own check.
				continue;
			}
			$always_keep = ! empty( $set['always_keep'] );
			$autobackup  = ! empty( $set['autobackup'] );
			$pruned      = array(
				'files'    => false,
				'database' => false,
			);

			foreach ( array_keys( $set ) as $key ) {
				$key = (string) $key;
				if ( 0 === strpos( $key, 'db' ) && '-size' !== substr( $key, -5 ) ) {
					$kind  = 'database';
					$limit = (int) $retain_database;
				} elseif ( in_array( $key, $entities, true ) && ! empty( $set[ $key ] ) ) {
					$kind  = 'files';
					$limit = (int) $retain_files;
				} else {
					continue;
				}
				$slot = $kind . ':' . $key;
				if ( ! isset( $found[ $slot ] ) ) {
					$found[ $slot ] = 1;
				}

				if ( $always_keep ) {
					if ( $found[ $slot ] < (int) $retain_files ) {
						++$found[ $slot ];
					}
					continue;
				}
				if ( $found[ $slot ] >= $limit ) {
					$pruned[ $kind ] = true;
				} elseif ( ! $autobackup ) {
					++$found[ $slot ];
				}
			}

			$counts['files']    += $pruned['files'] ? 1 : 0;
			$counts['database'] += $pruned['database'] ? 1 : 0;
		}

		return $counts;
	}

	/**
	 * Advice on a schedule.
	 *
	 * @param array<string, mixed> $state schedule_state().
	 * @return string[]
	 */
	private static function schedule_notes( array $state ) {
		$notes = array();

		if ( 'manual' === $state['files_interval'] ) {
			$notes[] = __( 'Files are backed up manually only.', 'mosmcp-abilities' );
		}
		if ( 'manual' === $state['database_interval'] ) {
			$notes[] = __( 'The database is backed up manually only. For most sites a daily database backup is the sensible minimum.', 'mosmcp-abilities' );
		} elseif ( Updraftplus_Support::interval_seconds( $state['database_interval'] ) > WEEK_IN_SECONDS ) {
			$notes[] = __( 'The database is backed up less than weekly; any content changed in between could be lost.', 'mosmcp-abilities' );
		}
		if ( $state['retain_files'] < 2 || $state['retain_database'] < 2 ) {
			$notes[] = __( 'Keeping only one backup means a problem that goes unnoticed for a day replaces the last good copy.', 'mosmcp-abilities' );
		}
		if ( ( 'manual' !== $state['files_interval'] && '' === $state['next_files_backup'] ) || ( 'manual' !== $state['database_interval'] && '' === $state['next_database_backup'] ) ) {
			$notes[] = __( 'A schedule is set but no run is queued in WP-Cron. Saving the schedule again (mosmcp/updraftplus-update-schedule) re-queues it.', 'mosmcp-abilities' );
		}

		return $notes;
	}

	/**
	 * Error for an invalid interval.
	 *
	 * @param string   $field Field.
	 * @param string[] $valid Valid values.
	 * @return WP_Error
	 */
	private static function invalid_interval( $field, array $valid ) {
		return Updraftplus_Support::error(
			'invalid_interval',
			sprintf(
				/* translators: 1: field, 2: allowed values. */
				__( '%1$s must be one of: %2$s.', 'mosmcp-abilities' ),
				$field,
				implode( ', ', $valid )
			),
			Site_Support::CAUSE_INVALID_INPUT
		);
	}
}
