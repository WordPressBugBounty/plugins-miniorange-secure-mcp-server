<?php
/**
 * Execute callbacks for the Wordfence overall-status, scan and scan-issue abilities.
 *
 * @package Mosmcp_Abilities_Library
 */

namespace MoSMCP\Abilities\Packs\Wordfence;

use MoSMCP\Abilities\Packs\Site\Site_Support;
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
 * Class Wordfence_Scan_Provider
 */
class Wordfence_Scan_Provider {

	/**
	 * Days after which a missing scan is reported as stale.
	 */
	const STALE_SCAN_DAYS = 3;

	/**
	 * Resolution actions mapped to Wordfence's issue status values.
	 *
	 * Wordfence has no "fixed" status: marking an issue fixed deletes its row,
	 * which is what its own "Mark as Fixed" button does.
	 *
	 * @var array<string, string>
	 */
	const RESOLUTIONS = array(
		'ignore_until_changed' => 'ignoreC',
		'ignore_always'        => 'ignoreP',
		'mark_fixed'           => 'delete',
		'reopen'               => 'new',
	);

	/**
	 * Overall protection status: scanner, firewall, blocks, lockouts.
	 *
	 * @param array<string, mixed> $input Ability input (unused).
	 * @return array<string, mixed>|WP_Error
	 */
	public static function get_status( $input = array() ) {
		unset( $input );

		return Wordfence_Support::guarded(
			static function () {
				$scanner  = \wfScanner::shared();
				$counts   = array_merge(
					array(
						'new'     => 0,
						'ignoreP' => 0,
						'ignoreC' => 0,
					),
					\wfIssues::shared()->getIssueCounts()
				);
				$critical = Wordfence_Support::count_issues( array( 'new' ), '', 75 );
				$last     = (int) $scanner->lastScanTime();
				$failure  = \wfIssues::hasScanFailed();
				$firewall = Wordfence_Firewall_Provider::firewall_state();
				$blocks   = Wordfence_Firewall_Provider::active_block_counts();

				return array(
					'wordfence_version' => defined( 'WORDFENCE_VERSION' ) ? (string) WORDFENCE_VERSION : '',
					'premium'           => (bool) \wfConfig::get( 'isPaid' ),
					'scanner'           => array(
						'running'          => (bool) $scanner->isRunning(),
						'scheduled'        => (bool) $scanner->isEnabled(),
						'last_scan_at'     => Wordfence_Support::time_iso( $last ),
						'last_scan_failed' => false !== $failure,
						'open_issues'      => (int) $counts['new'],
						'open_high_issues' => $critical,
						'ignored_issues'   => (int) $counts['ignoreP'] + (int) $counts['ignoreC'],
					),
					'firewall'          => array(
						'mode'                   => $firewall['mode'],
						'protection'             => $firewall['protection'],
						'brute_force_protection' => (bool) \wfConfig::get( 'loginSecurityEnabled' ),
					),
					'blocks'            => $blocks,
				);
			}
		);
	}

	/**
	 * Whether a scan is running, and how far it has got.
	 *
	 * @param array<string, mixed> $input Ability input (unused).
	 * @return array<string, mixed>|WP_Error
	 */
	public static function get_scan_status( $input = array() ) {
		unset( $input );

		return Wordfence_Support::guarded(
			static function () {
				global $wpdb;

				$scanner = \wfScanner::shared();
				$running = (bool) $scanner->isRunning();
				$notes   = array();

				// wfScanner::shared() reflects the configured scan type; the running scan's mode
				// is what wfScanMonitor recorded when it started.
				$scan_type = (string) $scanner->scanType();
				if ( $running ) {
					$mode = \wfConfig::get( 'scanMonitorLastAttemptMode', '' );
					if ( is_string( $mode ) && \wfScanner::isValidScanType( $mode ) ) {
						$scan_type = $mode;
					}
				}

				$stages = array();
				if ( $running && \wfScanner::SCAN_TYPE_QUICK === $scan_type ) {
					$notes[] = __( 'Quick scans do not report stages; the stage list from the last full scan is not shown because it does not describe this scan.', 'mosmcp-abilities' );
				} else {
					foreach ( (array) $scanner->stageStatus() as $stage => $status ) {
						$stages[] = array(
							'stage'  => (string) $stage,
							'status' => (string) $status,
						);
					}
				}

				$table = \wfDB::networkTable( 'wfStatus' );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Wordfence-owned table; name from wfDB; mirrors Wordfence's own activity ticker query.
				$row = $wpdb->get_row( "SELECT ctime, msg FROM `{$table}` WHERE level < 3 AND ctime > (UNIX_TIMESTAMP() - 3600) ORDER BY ctime DESC LIMIT 1", ARRAY_A );

				$start_attempt = (int) \wfConfig::get( 'scanStartAttempt', 0 );
				$failure       = \wfIssues::hasScanFailed();

				// hasScanFailed() keeps returning the previous scan's failure until a scan
				// completes, so only the failure that belongs to the current state counts.
				if ( $running ) {
					$state   = 'running';
					$failure = \wfIssues::SCAN_FAILED_TIMEOUT === $failure ? $failure : false;
				} elseif ( $start_attempt > 0 && \wfIssues::SCAN_FAILED_START_TIMEOUT !== $failure ) {
					$state   = 'starting';
					$failure = false;
				} else {
					$state = 'idle';
				}

				if ( 'starting' === $state ) {
					$notes[] = __( 'A scan was requested and is waiting for its background process to start. Check again in a minute.', 'mosmcp-abilities' );
				} elseif ( 'running' === $state && false !== $failure ) {
					$notes[] = __( 'The running scan has not reported progress for a while and may have stalled. mosmcp/wordfence-get-last-scan-result explains more once it ends.', 'mosmcp-abilities' );
				} elseif ( false !== $failure ) {
					$notes[] = __( 'The last scan failed or did not start. mosmcp/wordfence-get-last-scan-result explains why.', 'mosmcp-abilities' );
				}

				return array(
					'state'              => $state,
					'running'            => $running,
					'scan_type'          => $scan_type,
					'last_status_update' => Wordfence_Support::time_iso( \wfIssues::lastScanStatusUpdate() ),
					'latest_message'     => is_array( $row ) ? Wordfence_Support::clean_text( $row['msg'] ) : '',
					'latest_message_at'  => is_array( $row ) ? Wordfence_Support::time_iso( $row['ctime'] ) : '',
					'failure'            => false === $failure ? '' : (string) $failure,
					'stages'             => $stages,
					'notes'              => $notes,
				);
			}
		);
	}

	/**
	 * Starts a Wordfence scan.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function start_scan( $input = array() ) {
		$input = is_array( $input ) ? $input : array();

		$unconfirmed = Wordfence_Support::require_confirm(
			$input,
			__( 'a full Wordfence scan runs in the background for several minutes and uses noticeable server resources while it runs', 'mosmcp-abilities' )
		);
		if ( $unconfirmed instanceof WP_Error ) {
			return $unconfirmed;
		}

		$quick = Site_Support::bool_input( $input, 'quick', false );

		return Wordfence_Support::guarded(
			static function () use ( $quick ) {
				$scanner = \wfScanner::shared();

				if ( $scanner->isRunning() ) {
					return Wordfence_Support::error(
						'scan_running',
						__( 'A scan is already running. Use mosmcp/wordfence-get-scan-status to follow it; a second one cannot start until it finishes.', 'mosmcp-abilities' ),
						Site_Support::CAUSE_CONFLICT,
						true,
						array( 'use_instead' => 'mosmcp/wordfence-get-scan-status' )
					);
				}

				$mode = $quick ? \wfScanner::SCAN_TYPE_QUICK : false;

				// Wordfence does not clear an earlier start failure when a new start is
				// attempted, so a failure only counts if this call recorded it.
				$failure_before = \wfConfig::get( 'lastScanFailureType' );
				$message_before = \wfConfig::get( 'lastScanCompleted', '' );

				\wordfence::status( 1, 'info', __( 'Scan requested through the MCP server.', 'mosmcp-abilities' ) );
				$error = \wfScanEngine::startScan( false, $mode );

				if ( is_string( $error ) && '' !== $error ) {
					return Wordfence_Support::error(
						'scan_not_started',
						Wordfence_Support::clean_text( $error ),
						Site_Support::CAUSE_CONFLICT,
						true
					);
				}

				$failure  = \wfConfig::get( 'lastScanFailureType' );
				$recorded = $failure !== $failure_before || \wfConfig::get( 'lastScanCompleted', '' ) !== $message_before;
				if ( \wfIssues::SCAN_FAILED_CALLBACK_TEST_FAILED === $failure && $recorded ) {
					return Wordfence_Support::error(
						'scan_start_failed',
						sprintf(
							/* translators: %s: Wordfence's message. */
							__( 'Wordfence could not start the scan: %s The server could not call itself over HTTP. Turning on "Start all scans remotely" under Wordfence > All Options > Scan Options usually fixes this.', 'mosmcp-abilities' ),
							Wordfence_Support::clean_text( \wfConfig::get( 'lastScanCompleted', '' ) )
						),
						Site_Support::CAUSE_HOST_ENVIRONMENT,
						false
					);
				}

				// The same self-call failure as before, with the same message: this call may
				// have failed the same way, so the start cannot be confirmed.
				$unconfirmed = \wfIssues::SCAN_FAILED_CALLBACK_TEST_FAILED === $failure && ! $scanner->isRunning();

				$notes = array(
					__( 'The scan runs in the background. Poll mosmcp/wordfence-get-scan-status; when it is idle again, mosmcp/wordfence-list-scan-issues shows the results.', 'mosmcp-abilities' ),
				);
				if ( $unconfirmed ) {
					$notes[] = sprintf(
						/* translators: %s: Wordfence's message. */
						__( 'The start could not be confirmed: Wordfence still reports the earlier failure "%s", because the server could not call itself. If mosmcp/wordfence-get-scan-status does not show the scan running within a minute, turn on "Start all scans remotely" under Wordfence > All Options > Scan Options.', 'mosmcp-abilities' ),
						Wordfence_Support::clean_text( \wfConfig::get( 'lastScanCompleted', '' ) )
					);
				}
				if ( $quick ) {
					$notes[] = __( 'A quick scan only checks for outdated or vulnerable WordPress core, plugins and themes and the firewall status. It does not look at files or malware.', 'mosmcp-abilities' );
				}

				return array(
					'started'   => ! $unconfirmed,
					'scan_type' => $quick ? \wfScanner::SCAN_TYPE_QUICK : (string) $scanner->scanType(),
					'notes'     => $notes,
				);
			}
		);
	}

	/**
	 * Lists scan issues.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function list_scan_issues( $input = array() ) {
		$input    = is_array( $input ) ? $input : array();
		$status   = isset( $input['status'] ) && in_array( $input['status'], array( 'open', 'ignored', 'all' ), true ) ? $input['status'] : 'open';
		$severity = isset( $input['min_severity'] ) ? (string) $input['min_severity'] : 'info';
		$type     = isset( $input['type'] ) ? sanitize_key( (string) $input['type'] ) : '';
		$per_page = max( 1, min( 100, isset( $input['per_page'] ) ? (int) $input['per_page'] : 25 ) );
		$offset   = max( 0, isset( $input['offset'] ) ? (int) $input['offset'] : 0 );

		// Issue types are camelCase; sanitize_key lowercases, so match against the canonical list.
		if ( '' !== $type ) {
			$valid     = array_merge( \wfIssues::validIssueTypes(), array( 'checkGSB' ) );
			$canonical = '';
			foreach ( $valid as $known ) {
				if ( strtolower( $known ) === $type ) {
					$canonical = $known;
					break;
				}
			}
			if ( '' === $canonical ) {
				return Wordfence_Support::error(
					'invalid_type',
					sprintf(
						/* translators: %s: comma-separated issue types. */
						__( 'Unknown issue type. Use one of: %s. Malware shows up as file (changed or infected files) and checkGSB (site on a blocklist).', 'mosmcp-abilities' ),
						implode( ', ', $valid )
					),
					Site_Support::CAUSE_INVALID_INPUT
				);
			}
			$type = $canonical;
		}

		$min_sev = array(
			'info'     => 0,
			'low'      => 25,
			'medium'   => 50,
			'high'     => 75,
			'critical' => 100,
		);
		$min_sev = isset( $min_sev[ $severity ] ) ? $min_sev[ $severity ] : 0;

		$statuses = array( 'new' );
		if ( 'ignored' === $status ) {
			$statuses = array( 'ignoreP', 'ignoreC' );
		} elseif ( 'all' === $status ) {
			$statuses = array( 'new', 'ignoreP', 'ignoreC' );
		}

		return Wordfence_Support::guarded(
			static function () use ( $statuses, $per_page, $offset, $type, $min_sev ) {
				$rows   = Wordfence_Support::fetch_issue_rows( $statuses, $per_page, $offset, $type, $min_sev );
				$total  = Wordfence_Support::count_issues( $statuses, $type, $min_sev );
				$issues = array();

				foreach ( $rows as $row ) {
					$issues[] = Wordfence_Support::describe_issue( $row );
				}

				$counts = array_merge(
					array(
						'new'     => 0,
						'ignoreP' => 0,
						'ignoreC' => 0,
					),
					\wfIssues::shared()->getIssueCounts()
				);
				$notes  = array();
				if ( $offset + count( $issues ) < $total ) {
					$notes[] = sprintf(
						/* translators: %d: next offset. */
						__( 'More issues match. Call again with offset %d.', 'mosmcp-abilities' ),
						$offset + count( $issues )
					);
				}

				return array(
					'total'        => $total,
					'showing'      => count( $issues ),
					'offset'       => $offset,
					'counts'       => array(
						'open'                  => (int) $counts['new'],
						'ignored_permanently'   => (int) $counts['ignoreP'],
						'ignored_until_changed' => (int) $counts['ignoreC'],
					),
					'last_scan_at' => Wordfence_Support::time_iso( \wfScanner::shared()->lastScanTime() ),
					'issues'       => $issues,
					'notes'        => $notes,
				);
			}
		);
	}

	/**
	 * Ignores, re-opens or marks an issue fixed.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function resolve_issue( $input = array() ) {
		$input  = is_array( $input ) ? $input : array();
		$id     = isset( $input['issue_id'] ) ? absint( $input['issue_id'] ) : 0;
		$action = isset( $input['action'] ) ? (string) $input['action'] : '';

		if ( ! isset( self::RESOLUTIONS[ $action ] ) ) {
			return Wordfence_Support::error(
				'invalid_action',
				__( 'action must be one of ignore_until_changed, ignore_always, mark_fixed or reopen.', 'mosmcp-abilities' ),
				Site_Support::CAUSE_INVALID_INPUT
			);
		}

		return Wordfence_Support::guarded(
			static function () use ( $id, $action, $input ) {
				$row = $id > 0 ? Wordfence_Support::fetch_issue( $id ) : null;
				if ( null === $row ) {
					return self::issue_not_found( $id );
				}

				$issue = Wordfence_Support::describe_issue( $row );

				$what = array(
					'ignore_until_changed' => __( 'it is hidden from the open list until the affected item changes again', 'mosmcp-abilities' ),
					'ignore_always'        => __( 'it is hidden from the open list permanently, and future scans will not raise it again', 'mosmcp-abilities' ),
					'mark_fixed'           => __( 'it is removed from the list; if the problem is not really fixed, the next scan will report it again', 'mosmcp-abilities' ),
					'reopen'               => __( 'it returns to the open list', 'mosmcp-abilities' ),
				);

				$unconfirmed = Wordfence_Support::require_confirm(
					$input,
					sprintf(
						/* translators: 1: issue summary, 2: consequence. */
						__( 'for the finding "%1$s", %2$s', 'mosmcp-abilities' ),
						$issue['summary'],
						$what[ $action ]
					)
				);
				if ( $unconfirmed instanceof WP_Error ) {
					return $unconfirmed;
				}

				$target = self::RESOLUTIONS[ $action ];
				if ( 'new' === $target && 'new' === $row['status'] ) {
					return Wordfence_Support::error(
						'already_open',
						__( 'That issue is already open.', 'mosmcp-abilities' ),
						Site_Support::CAUSE_CONFLICT
					);
				}

				$issues = \wfIssues::shared();
				$issues->updateIssue( $id, $target );
				\wfScanEngine::refreshScanNotification( $issues );

				$after = Wordfence_Support::fetch_issue( $id );
				$ok    = 'delete' === $target ? null === $after : ( is_array( $after ) && $after['status'] === $target );

				if ( ! $ok ) {
					return Wordfence_Support::error(
						'not_updated',
						__( 'Wordfence did not record the change. Try again, or update the issue from the Wordfence Scan page.', 'mosmcp-abilities' ),
						Site_Support::CAUSE_HOST_ENVIRONMENT,
						true
					);
				}

				$counts = array_merge( array( 'new' => 0 ), $issues->getIssueCounts() );

				return array(
					'issue_id'        => $id,
					'action'          => $action,
					'previous_status' => Wordfence_Support::status_label( $row['status'] ),
					'new_status'      => 'delete' === $target ? 'removed' : Wordfence_Support::status_label( $target ),
					'open_issues'     => (int) $counts['new'],
					'notes'           => 'mark_fixed' === $action
						? array( __( 'Run mosmcp/wordfence-start-scan to confirm the problem is really gone.', 'mosmcp-abilities' ) )
						: array(),
				);
			}
		);
	}

	/**
	 * Last scan outcome, failure reason and schedule.
	 *
	 * @param array<string, mixed> $input Ability input (unused).
	 * @return array<string, mixed>|WP_Error
	 */
	public static function get_last_scan_result( $input = array() ) {
		unset( $input );

		return Wordfence_Support::guarded(
			static function () {
				$scanner   = \wfScanner::shared();
				$last      = (int) $scanner->lastScanTime();
				$completed = \wfConfig::get( 'lastScanCompleted', false );
				$failure   = \wfIssues::hasScanFailed();
				$next      = (int) $scanner->nextScheduledScanTime();

				if ( $scanner->isRunning() ) {
					$outcome = 'running';
				} elseif ( false !== $failure ) {
					$outcome = 'failed';
				} elseif ( 'ok' === $completed ) {
					$outcome = 'success';
				} elseif ( 0 === $last && empty( $completed ) ) {
					$outcome = 'never_run';
				} else {
					$outcome = empty( $completed ) ? 'unknown' : 'failed';
				}

				$notes = array();
				$age   = $last > 0 ? (int) floor( ( time() - $last ) / DAY_IN_SECONDS ) : -1;

				if ( ! $scanner->isEnabled() ) {
					$notes[] = __( 'Scheduled scans are switched off, so scans only run when started by hand. Turn them on under Wordfence > Scan > Scan Options and Scheduling.', 'mosmcp-abilities' );
				} elseif ( 0 === $next ) {
					$notes[] = __( 'Scheduled scans are on, but no scan is queued in WP-Cron. If WP-Cron is not running on this site, scans will silently stop; check with mosmcp/cron-test.', 'mosmcp-abilities' );
				}
				if ( $age > self::STALE_SCAN_DAYS ) {
					$notes[] = sprintf(
						/* translators: %d: days. */
						_n( 'The last successful scan finished %d day ago.', 'The last successful scan finished %d days ago.', $age, 'mosmcp-abilities' ),
						$age
					);
				}
				if ( \wfIssues::SCAN_FAILED_CALLBACK_TEST_FAILED === $failure || \wfIssues::SCAN_FAILED_START_TIMEOUT === $failure ) {
					$notes[] = __( 'The scan could not start because the server failed to call itself. Turning on "Start all scans remotely" in Wordfence scan options usually fixes this.', 'mosmcp-abilities' );
				} elseif ( \wfIssues::SCAN_FAILED_DURATION_REACHED === $failure || \wfIssues::SCAN_FAILED_TIMEOUT === $failure ) {
					$notes[] = __( 'The scan ran out of time. Enabling low-resource scanning or raising the maximum scan duration in Wordfence scan options usually helps.', 'mosmcp-abilities' );
				}

				return array(
					'outcome'              => $outcome,
					'last_completed_at'    => Wordfence_Support::time_iso( $last ),
					'days_since_last_scan' => $age,
					'failure_type'         => false === $failure ? '' : (string) $failure,
					'failure_message'      => ( 'failed' === $outcome && is_string( $completed ) && 'ok' !== $completed ) ? Wordfence_Support::clean_text( $completed ) : '',
					'scheduled_scans'      => (bool) $scanner->isEnabled(),
					'scheduling_mode'      => (string) $scanner->schedulingMode(),
					'next_scheduled_scan'  => Wordfence_Support::time_iso( $next ),
					'scan_type'            => (string) $scanner->scanType(),
					'total_scans_run'      => (int) \wfConfig::get( 'totalScansRun', 0 ),
					'notes'                => $notes,
				);
			}
		);
	}

	/**
	 * Error for an unknown issue ID.
	 *
	 * @param int $id Issue ID.
	 * @return WP_Error
	 */
	private static function issue_not_found( $id ) {
		return Wordfence_Support::error(
			'issue_not_found',
			sprintf(
				/* translators: %d: issue ID. */
				__( 'No scan issue with ID %d exists. It may have been resolved by a newer scan; list current issues with mosmcp/wordfence-list-scan-issues.', 'mosmcp-abilities' ),
				(int) $id
			),
			Site_Support::CAUSE_NOT_FOUND,
			false,
			array( 'use_instead' => 'mosmcp/wordfence-list-scan-issues' )
		);
	}
}
