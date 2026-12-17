<?php
/**
 * Wordfence ability pack: protection status, scans and findings, traffic and
 * logins, IP blocking, firewall state, attack statistics, 2FA coverage and the
 * allowlist.
 *
 * Every ability is administrator-only (manage_options, plus manage_network on
 * multisite, where Wordfence settings apply to the whole network). Every change
 * needs confirm set to true. Firewall rules, Wordfence settings and the
 * allowlist itself are deliberately not writable from here.
 *
 * @package Mosmcp_Abilities_Library
 */

namespace MoSMCP\Abilities\Packs\Wordfence;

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
 * Class Wordfence_Pack
 */
class Wordfence_Pack extends Ability_Pack {

	/**
	 * Ability category slug.
	 */
	const CATEGORY = 'mosmcp-wordfence';

	/**
	 * Ability category for Wordfence abilities.
	 *
	 * @return array Category definition.
	 */
	public function category() {
		return array(
			'slug'        => self::CATEGORY,
			'label'       => __( 'Wordfence Security', 'mosmcp-abilities' ),
			'description' => __( 'Check Wordfence protection, run scans and resolve findings, review attacks, traffic and failed logins, block or unblock IPs, and audit 2FA and the allowlist.', 'mosmcp-abilities' ),
		);
	}

	/**
	 * Wordfence defines WORDFENCE_VERSION as its main file loads.
	 *
	 * @return string
	 */
	public function dependency() {
		return 'WORDFENCE_VERSION';
	}

	/**
	 * Requires the constant and the Wordfence classes the providers call.
	 *
	 * @return bool
	 */
	public function is_available() {
		return parent::is_available() && Wordfence_Support::core_loaded();
	}

	/**
	 * The Wordfence abilities.
	 *
	 * @return Ability[]
	 */
	public function abilities() {
		return array(
			$this->get_status(),
			$this->get_scan_status(),
			$this->start_scan(),
			$this->list_scan_issues(),
			$this->list_live_traffic(),
			$this->list_login_failures(),
			$this->list_blocks(),
			$this->block_ip(),
			$this->unblock_ip(),
			$this->list_lockouts(),
			$this->unlock_ip(),
			$this->resolve_issue(),
			$this->get_last_scan_result(),
			$this->get_firewall_summary(),
			$this->get_attack_stats(),
			$this->get_2fa_coverage(),
			$this->list_allowlist(),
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
					'permission_extra' => Wordfence_Support::network_gate(),
				),
				$args
			)
		);
	}

	/**
	 * The shared optional "ip" filter input.
	 *
	 * @param string $description Description.
	 * @return array<string, mixed>
	 */
	private static function ip_prop( $description ) {
		return Schema::str( $description, array( 'maxLength' => 45 ) );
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
	 * The shared per_page input.
	 *
	 * @param int $default_rows Default.
	 * @param int $max          Maximum.
	 * @return array<string, mixed>
	 */
	private static function per_page_prop( $default_rows, $max ) {
		return Schema::int(
			__( 'Maximum rows to return.', 'mosmcp-abilities' ),
			array(
				'default' => $default_rows,
				'minimum' => 1,
				'maximum' => $max,
			)
		);
	}

	/**
	 * The shared offset input.
	 *
	 * @return array<string, mixed>
	 */
	private static function offset_prop() {
		return Schema::int(
			__( 'Rows to skip, for paging.', 'mosmcp-abilities' ),
			array(
				'default' => 0,
				'minimum' => 0,
			)
		);
	}

	/**
	 * Output schema of one block or lockout.
	 *
	 * @return array<string, mixed>
	 */
	private static function block_schema() {
		return Schema::object(
			array(
				'id'           => Schema::int(),
				'type'         => Schema::str( __( 'manual, automatic_temporary, automatic_permanent, wordfence_network_temporary, rate_limit_block, rate_limit_throttle, lockout, pattern or country.', 'mosmcp-abilities' ) ),
				'target'       => Schema::str( __( 'The IP, or a description of the range/pattern or countries.', 'mosmcp-abilities' ) ),
				'reason'       => Schema::str(),
				'blocked_at'   => Schema::str(),
				'permanent'    => Schema::boolean(),
				'expires_at'   => Schema::str( __( 'Empty when permanent.', 'mosmcp-abilities' ) ),
				'hits'         => Schema::int( __( 'Requests refused by this block.', 'mosmcp-abilities' ) ),
				'last_attempt' => Schema::str(),
			)
		);
	}

	/**
	 * Output schema of one issue in a list.
	 *
	 * @return array<string, mixed>
	 */
	private static function issue_props() {
		return array(
			'id'           => Schema::int(),
			'type'         => Schema::str(),
			'severity'     => Schema::str( __( 'critical, high, medium, low or info.', 'mosmcp-abilities' ) ),
			'status'       => Schema::str( __( 'open, ignored_permanently or ignored_until_changed.', 'mosmcp-abilities' ) ),
			'summary'      => Schema::str(),
			'file'         => Schema::str( __( 'Site-relative path of the affected file, when the finding is about a file.', 'mosmcp-abilities' ) ),
			'detected_at'  => Schema::str(),
			'last_updated' => Schema::str(),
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

	// ---------------------------------------------------------------------
	// Planned abilities.
	// ---------------------------------------------------------------------

	/**
	 * Defines mosmcp/wordfence-get-status.
	 *
	 * @return Ability
	 */
	private function get_status() {
		return self::make(
			'mosmcp/wordfence-get-status',
			array(
				'label'         => __( 'Get Wordfence Protection Status', 'mosmcp-abilities' ),
				'description'   => __( 'Wordfence\'s current protection state in one call: scanner state and last scan, open and high-severity findings, firewall mode and protection level, brute force protection, and counts of active blocks and lockouts. Read-only. Start here for any Wordfence question. Also known as: security status, am I protected, Wordfence dashboard, security overview.', 'mosmcp-abilities' ),
				'annotations'   => Site_Support::annotations( true, false, true, false ),
				'execute'       => array( Wordfence_Scan_Provider::class, 'get_status' ),
				'input_schema'  => Schema::object( array() ),
				'output_schema' => Schema::object(
					array(
						'wordfence_version' => Schema::str(),
						'premium'           => Schema::boolean(),
						'scanner'           => Schema::object(
							array(
								'running'          => Schema::boolean(),
								'scheduled'        => Schema::boolean(),
								'last_scan_at'     => Schema::str(),
								'last_scan_failed' => Schema::boolean(),
								'open_issues'      => Schema::int(),
								'open_high_issues' => Schema::int(),
								'ignored_issues'   => Schema::int(),
							)
						),
						'firewall'          => Schema::object(
							array(
								'mode'                   => Schema::str( __( 'enabled, learning-mode or disabled.', 'mosmcp-abilities' ) ),
								'protection'             => Schema::str( __( 'extended or basic.', 'mosmcp-abilities' ) ),
								'brute_force_protection' => Schema::boolean(),
							)
						),
						'blocks'            => Schema::object(
							array(
								'ip'       => Schema::int(),
								'pattern'  => Schema::int(),
								'country'  => Schema::int(),
								'lockouts' => Schema::int(),
							)
						),
					),
					array( 'scanner', 'firewall', 'blocks' )
				),
			)
		);
	}

	/**
	 * Defines mosmcp/wordfence-get-scan-status.
	 *
	 * @return Ability
	 */
	private function get_scan_status() {
		return self::make(
			'mosmcp/wordfence-get-scan-status',
			array(
				'label'         => __( 'Get Wordfence Scan Status', 'mosmcp-abilities' ),
				'description'   => __( 'Whether a Wordfence scan is running, starting or idle, the latest progress message and the status of each scan stage. Read-only. Poll this after mosmcp/wordfence-start-scan until the state is idle. Also known as: is the scan running, scan progress, scan finished.', 'mosmcp-abilities' ),
				'annotations'   => Site_Support::annotations( true, false, true, false ),
				'execute'       => array( Wordfence_Scan_Provider::class, 'get_scan_status' ),
				'input_schema'  => Schema::object( array() ),
				'output_schema' => Schema::object(
					array(
						'state'              => Schema::str( __( 'running, starting or idle.', 'mosmcp-abilities' ) ),
						'running'            => Schema::boolean(),
						'scan_type'          => Schema::str(),
						'last_status_update' => Schema::str(),
						'latest_message'     => Schema::str(),
						'latest_message_at'  => Schema::str(),
						'failure'            => Schema::str( __( 'Wordfence failure code when the scan failed or stalled, otherwise empty.', 'mosmcp-abilities' ) ),
						'stages'             => Schema::arr(
							Schema::object(
								array(
									'stage'  => Schema::str(),
									'status' => Schema::str(),
								)
							)
						),
						'notes'              => self::notes(),
					),
					array( 'state', 'running', 'stages' )
				),
			)
		);
	}

	/**
	 * Defines mosmcp/wordfence-start-scan.
	 *
	 * @return Ability
	 */
	private function start_scan() {
		return self::make(
			'mosmcp/wordfence-start-scan',
			array(
				'label'         => __( 'Start Wordfence Scan', 'mosmcp-abilities' ),
				'description'   => __( 'Starts a Wordfence scan in the background using the site\'s configured scan type, or a quick scan. It refuses, and says why, when a scan is already running or the server cannot start one. Needs confirm set to true because a full scan uses server resources for several minutes. Follow progress with mosmcp/wordfence-get-scan-status. Also known as: run a scan, scan the site, malware scan, security scan.', 'mosmcp-abilities' ),
				'annotations'   => Site_Support::annotations( false, false, false, true ),
				'execute'       => array( Wordfence_Scan_Provider::class, 'start_scan' ),
				'input_schema'  => Schema::object(
					array(
						'quick'   => Schema::boolean( __( 'Run a quick scan instead of the configured full scan. A quick scan only checks for outdated or vulnerable WordPress core, plugins and themes and the firewall status; it does not look at files or malware.', 'mosmcp-abilities' ), array( 'default' => false ) ),
						// Optional in the schema so the provider's explanatory refusal reaches the caller.
						'confirm' => self::confirm_prop( __( 'Must be true. Confirms the person agreed to start a scan.', 'mosmcp-abilities' ) ),
					)
				),
				'output_schema' => Schema::object(
					array(
						'started'   => Schema::boolean( __( 'False when the start could not be confirmed because an earlier self-call failure is still reported; see notes.', 'mosmcp-abilities' ) ),
						'scan_type' => Schema::str(),
						'notes'     => self::notes(),
					),
					array( 'started' )
				),
			)
		);
	}

	/**
	 * Defines mosmcp/wordfence-list-scan-issues.
	 *
	 * @return Ability
	 */
	private function list_scan_issues() {
		return self::make(
			'mosmcp/wordfence-list-scan-issues',
			array(
				'label'         => __( 'List Wordfence Scan Issues', 'mosmcp-abilities' ),
				'description'   => __( 'Lists Wordfence scan findings (malware, modified files, vulnerable or outdated plugins, weak passwords and more), most severe first, with counts of open and ignored findings. File paths are site-relative; server paths are never returned. Read-only. Each finding\'s id can be passed to mosmcp/wordfence-resolve-issue. Also known as: scan results, security issues, vulnerabilities, malware found, Wordfence findings.', 'mosmcp-abilities' ),
				'annotations'   => Site_Support::annotations( true, false, true, false ),
				'execute'       => array( Wordfence_Scan_Provider::class, 'list_scan_issues' ),
				'input_schema'  => Schema::object(
					array(
						'status'       => Schema::str(
							__( 'open (default), ignored or all.', 'mosmcp-abilities' ),
							array(
								'enum'    => array( 'open', 'ignored', 'all' ),
								'default' => 'open',
							)
						),
						'min_severity' => Schema::str(
							__( 'Only findings at or above this severity.', 'mosmcp-abilities' ),
							array(
								'enum'    => array( 'info', 'low', 'medium', 'high', 'critical' ),
								'default' => 'info',
							)
						),
						'type'         => Schema::str( __( 'Optional Wordfence issue type, for example file, knownfile, wfPluginVulnerable or wfPluginUpgrade. An unknown type is refused with the list of valid ones.', 'mosmcp-abilities' ), array( 'maxLength' => 40 ) ),
						'per_page'     => self::per_page_prop( 25, 100 ),
						'offset'       => self::offset_prop(),
					)
				),
				'output_schema' => Schema::object(
					array(
						'total'        => Schema::int(),
						'showing'      => Schema::int(),
						'offset'       => Schema::int(),
						'counts'       => Schema::object(
							array(
								'open'                  => Schema::int(),
								'ignored_permanently'   => Schema::int(),
								'ignored_until_changed' => Schema::int(),
							)
						),
						'last_scan_at' => Schema::str(),
						'issues'       => Schema::arr( Schema::object( self::issue_props() ) ),
						'notes'        => self::notes(),
					),
					array( 'total', 'showing', 'issues' )
				),
			)
		);
	}

	/**
	 * Defines mosmcp/wordfence-list-live-traffic.
	 *
	 * @return Ability
	 */
	private function list_live_traffic() {
		return self::make(
			'mosmcp/wordfence-list-live-traffic',
			array(
				'label'         => __( 'List Wordfence Live Traffic', 'mosmcp-abilities' ),
				'description'   => __( 'Recent requests recorded by Wordfence Live Traffic, newest first: time, IP, path, status code, whether a human or crawler, and whether Wordfence blocked it and why. Query strings are stripped and only the referrer host is kept, because those can carry tokens. Filter by IP or by kind (blocked, human, crawler, not_found, logged_in). Read-only. Also known as: live traffic, recent visitors, suspicious requests, who is hitting my site, bot traffic.', 'mosmcp-abilities' ),
				'annotations'   => Site_Support::annotations( true, false, true, false ),
				'execute'       => array( Wordfence_Firewall_Provider::class, 'list_live_traffic' ),
				'input_schema'  => Schema::object(
					array(
						'type'     => Schema::str(
							__( 'Which requests to return.', 'mosmcp-abilities' ),
							array(
								'enum'    => array( 'all', 'blocked', 'human', 'crawler', 'not_found', 'logged_in' ),
								'default' => 'all',
							)
						),
						'ip'       => self::ip_prop( __( 'Optional. Only requests from this IP address.', 'mosmcp-abilities' ) ),
						'hours'    => Schema::int(
							__( 'How far back to look, in hours.', 'mosmcp-abilities' ),
							array(
								'default' => 24,
								'minimum' => 1,
								'maximum' => 168,
							)
						),
						'per_page' => self::per_page_prop( 50, 100 ),
					)
				),
				'output_schema' => Schema::object(
					array(
						'hours'   => Schema::int(),
						'showing' => Schema::int(),
						'hits'    => Schema::arr(
							Schema::object(
								array(
									'id'              => Schema::int(),
									'time'            => Schema::str(),
									'ip'              => Schema::str(),
									'path'            => Schema::str( __( 'Requested path without query string.', 'mosmcp-abilities' ) ),
									'status_code'     => Schema::int(),
									'visitor'         => Schema::str( __( 'human or crawler_or_unknown.', 'mosmcp-abilities' ) ),
									'verified_google' => Schema::boolean(),
									'user_id'         => Schema::int( __( 'Logged-in user ID; 0 for visitors and for failed login attempts.', 'mosmcp-abilities' ) ),
									'referrer_host'   => Schema::str(),
									'user_agent'      => Schema::str(),
									'blocked'         => Schema::boolean(),
									'action'          => Schema::str( __( 'Wordfence action code, for example blocked:waf, lockedOut or loginOK.', 'mosmcp-abilities' ) ),
									'action_detail'   => Schema::str(),
								)
							)
						),
						'notes'   => self::notes(),
					),
					array( 'showing', 'hits' )
				),
			)
		);
	}

	/**
	 * Defines mosmcp/wordfence-list-login-failures.
	 *
	 * @return Ability
	 */
	private function list_login_failures() {
		return self::make(
			'mosmcp/wordfence-list-login-failures',
			array(
				'label'         => __( 'List Failed Logins', 'mosmcp-abilities' ),
				'description'   => __( 'Recent failed login attempts recorded by Wordfence: username tried, IP, time and whether that username is a real account, plus the most targeted usernames and the busiest attacking IPs with whether each is already blocked. Read-only. Use it to spot brute-force attacks and accounts being targeted. Also known as: failed logins, brute force, login attempts, someone trying to log in, password guessing.', 'mosmcp-abilities' ),
				'annotations'   => Site_Support::annotations( true, false, true, false ),
				'execute'       => array( Wordfence_Firewall_Provider::class, 'list_login_failures' ),
				'input_schema'  => Schema::object(
					array(
						'hours'    => Schema::int(
							__( 'How far back to look, in hours (up to 30 days).', 'mosmcp-abilities' ),
							array(
								'default' => 24,
								'minimum' => 1,
								'maximum' => 720,
							)
						),
						'username' => Schema::str( __( 'Optional. Only attempts on this username.', 'mosmcp-abilities' ), array( 'maxLength' => 100 ) ),
						'ip'       => self::ip_prop( __( 'Optional. Only attempts from this IP address.', 'mosmcp-abilities' ) ),
						'per_page' => self::per_page_prop( 50, 100 ),
					)
				),
				'output_schema' => Schema::object(
					array(
						'hours'         => Schema::int(),
						'total'         => Schema::int(),
						'showing'       => Schema::int(),
						'failures'      => Schema::arr(
							Schema::object(
								array(
									'time'        => Schema::str(),
									'username'    => Schema::str(),
									'ip'          => Schema::str(),
									'user_exists' => Schema::boolean(),
								)
							)
						),
						'top_usernames' => Schema::arr(
							Schema::object(
								array(
									'username'    => Schema::str(),
									'user_exists' => Schema::boolean(),
									'failures'    => Schema::int(),
								)
							)
						),
						'top_ips'       => Schema::arr(
							Schema::object(
								array(
									'ip'       => Schema::str(),
									'failures' => Schema::int(),
									'blocked'  => Schema::boolean(),
								)
							)
						),
						'notes'         => self::notes(),
					),
					array( 'total', 'failures' )
				),
			)
		);
	}

	/**
	 * Defines mosmcp/wordfence-list-blocks.
	 *
	 * @return Ability
	 */
	private function list_blocks() {
		return self::make(
			'mosmcp/wordfence-list-blocks',
			array(
				'label'         => __( 'List Wordfence Blocks', 'mosmcp-abilities' ),
				'description'   => __( 'Lists active Wordfence blocks: single-IP blocks (manual, automatic, temporary and rate-limit), range/pattern blocks and country blocks, with the reason, when each expires and how many requests it stopped. Pass an IP to see every block affecting that address, including range blocks it falls into and country blocks covering its country. Blocks are only enforced while Wordfence\'s "Enable Rate Limiting and Advanced Blocking" option is on; the notes say when it is off. Login lockouts are listed by mosmcp/wordfence-list-lockouts. Read-only. Also known as: blocked IPs, block list, who is blocked, banned IPs.', 'mosmcp-abilities' ),
				'annotations'   => Site_Support::annotations( true, false, true, false ),
				'execute'       => array( Wordfence_Firewall_Provider::class, 'list_blocks' ),
				'input_schema'  => Schema::object(
					array(
						'kind'     => Schema::str(
							__( 'Which blocks to return.', 'mosmcp-abilities' ),
							array(
								'enum'    => array( 'all', 'ip', 'pattern', 'country' ),
								'default' => 'all',
							)
						),
						'ip'       => self::ip_prop( __( 'Optional. Only blocks on this exact IP, plus range blocks that contain it and country blocks covering its country.', 'mosmcp-abilities' ) ),
						'per_page' => self::per_page_prop( 50, 200 ),
						'offset'   => self::offset_prop(),
					)
				),
				'output_schema' => Schema::object(
					array(
						'total'                   => Schema::int(),
						'showing'                 => Schema::int(),
						'offset'                  => Schema::int(),
						'blocks'                  => Schema::arr( self::block_schema() ),
						'matching_range_blocks'   => Schema::arr( self::block_schema(), __( 'Only present when filtering by IP.', 'mosmcp-abilities' ) ),
						'matching_country_blocks' => Schema::arr( self::block_schema(), __( 'Country blocks covering the IP\'s country. Only present when filtering by IP.', 'mosmcp-abilities' ) ),
						'notes'                   => self::notes(),
					),
					array( 'total', 'showing', 'blocks' )
				),
			)
		);
	}

	/**
	 * Defines mosmcp/wordfence-block-ip.
	 *
	 * @return Ability
	 */
	private function block_ip() {
		return self::make(
			'mosmcp/wordfence-block-ip',
			array(
				'label'         => __( 'Block IP Address', 'mosmcp-abilities' ),
				'description'   => __( 'Blocks one IP address in Wordfence, for the site\'s default block duration, a number of hours, or permanently. It refuses to block the address this request comes from, any address your own account logged in from in the last 30 days, the server\'s own addresses, addresses on the site\'s protected list (the MCP gateway\'s outgoing addresses once the plugin\'s connectivity check has run, plus any added by the site), private or reserved addresses, allowlisted addresses and Google crawlers. Other addresses an AI connector uses are not known to it, so check that an address is not one of those before blocking it. It also refuses when the address already has a block that lasts at least as long as the one requested, and an existing manual block on the address is replaced, including its reason. Needs confirm set to true. Undo with mosmcp/wordfence-unblock-ip. Also known as: block an attacker, ban an IP, blacklist an IP.', 'mosmcp-abilities' ),
				'annotations'   => Site_Support::annotations( false, true, true, false ),
				'execute'       => array( Wordfence_Firewall_Provider::class, 'block_ip' ),
				'input_schema'  => Schema::object(
					array(
						'ip'             => self::ip_prop( __( 'The single IPv4 or IPv6 address to block.', 'mosmcp-abilities' ) ),
						'reason'         => Schema::str( __( 'Why it is blocked, shown in Wordfence. Defaults to a note naming you.', 'mosmcp-abilities' ), array( 'maxLength' => 250 ) ),
						'duration_hours' => Schema::int(
							__( 'Block length in hours. Omit to use the default block duration from Wordfence settings.', 'mosmcp-abilities' ),
							array(
								'minimum' => 1,
								'maximum' => 8760,
							)
						),
						'permanent'      => Schema::boolean( __( 'Block until removed by hand. Overrides duration_hours.', 'mosmcp-abilities' ), array( 'default' => false ) ),
						'confirm'        => self::confirm_prop( __( 'Must be true. Every request from the address is refused, including real visitors sharing it.', 'mosmcp-abilities' ) ),
					),
					array( 'ip' )
				),
				'output_schema' => Schema::object(
					array(
						'ip'                  => Schema::str(),
						'blocked'             => Schema::boolean(),
						'enforced'            => Schema::boolean( __( 'False when Wordfence\'s "Enable Rate Limiting and Advanced Blocking" option is off: the block is recorded but requests are not refused.', 'mosmcp-abilities' ) ),
						'was_already_blocked' => Schema::boolean( __( 'True when the IP already had an active block before this call.', 'mosmcp-abilities' ) ),
						'block'               => self::block_schema(),
						'existing_blocks'     => Schema::arr( self::block_schema(), __( 'Blocks the address had before this call. A manual one is replaced; other, shorter ones stay until they expire.', 'mosmcp-abilities' ) ),
						'notes'               => self::notes(),
					),
					array( 'ip', 'blocked' )
				),
			)
		);
	}

	/**
	 * Defines mosmcp/wordfence-unblock-ip.
	 *
	 * @return Ability
	 */
	private function unblock_ip() {
		return self::make(
			'mosmcp/wordfence-unblock-ip',
			array(
				'label'         => __( 'Unblock IP Address', 'mosmcp-abilities' ),
				'description'   => __( 'Removes every Wordfence block and lockout recorded for one IP (manual, automatic, rate-limit and login lockouts) and resets its failed-login counters, so a wrongly blocked customer or partner can reach the site again. Range blocks containing the address and country blocks covering its country are reported but not removed. Needs confirm set to true. Also known as: unblock an IP, unban, remove a block, let someone back in.', 'mosmcp-abilities' ),
				'annotations'   => Site_Support::annotations( false, true, true, false ),
				'execute'       => array( Wordfence_Firewall_Provider::class, 'unblock_ip' ),
				'input_schema'  => Schema::object(
					array(
						'ip'      => self::ip_prop( __( 'The IPv4 or IPv6 address to unblock.', 'mosmcp-abilities' ) ),
						'confirm' => self::confirm_prop( __( 'Must be true. The address loses its protection-driven blocks immediately.', 'mosmcp-abilities' ) ),
					),
					array( 'ip' )
				),
				'output_schema' => Schema::object(
					array(
						'ip'                      => Schema::str(),
						'removed'                 => Schema::arr( self::block_schema(), __( 'The blocks that were removed, so they can be recreated if needed.', 'mosmcp-abilities' ) ),
						'removed_count'           => Schema::int(),
						'still_blocked'           => Schema::boolean( __( 'True when a range block, a country block or a block that could not be removed still covers the address.', 'mosmcp-abilities' ) ),
						'matching_range_blocks'   => Schema::arr( self::block_schema(), __( 'Range blocks that still contain the address.', 'mosmcp-abilities' ) ),
						'matching_country_blocks' => Schema::arr( self::block_schema(), __( 'Country blocks that still cover the address\'s country.', 'mosmcp-abilities' ) ),
						'notes'                   => self::notes(),
					),
					array( 'ip', 'removed_count', 'still_blocked' )
				),
			)
		);
	}

	/**
	 * Defines mosmcp/wordfence-list-lockouts.
	 *
	 * @return Ability
	 */
	private function list_lockouts() {
		return self::make(
			'mosmcp/wordfence-list-lockouts',
			array(
				'label'         => __( 'List Login Lockouts', 'mosmcp-abilities' ),
				'description'   => __( 'Lists IPs Wordfence has temporarily locked out of logging in after too many failed attempts or password resets, with the reason and when each lockout ends. Pass an IP to check one address. Read-only. This answers "why can\'t my editor log in?". Also known as: locked out, lockouts, can\'t log in, login blocked.', 'mosmcp-abilities' ),
				'annotations'   => Site_Support::annotations( true, false, true, false ),
				'execute'       => array( Wordfence_Firewall_Provider::class, 'list_lockouts' ),
				'input_schema'  => Schema::object(
					array(
						'ip'       => self::ip_prop( __( 'Optional. Only the lockout for this IP.', 'mosmcp-abilities' ) ),
						'per_page' => self::per_page_prop( 50, 200 ),
						'offset'   => self::offset_prop(),
					)
				),
				'output_schema' => Schema::object(
					array(
						'total'    => Schema::int(),
						'showing'  => Schema::int(),
						'offset'   => Schema::int(),
						'lockouts' => Schema::arr( self::block_schema() ),
						'notes'    => self::notes(),
					),
					array( 'total', 'lockouts' )
				),
			)
		);
	}

	/**
	 * Defines mosmcp/wordfence-unlock-ip.
	 *
	 * @return Ability
	 */
	private function unlock_ip() {
		return self::make(
			'mosmcp/wordfence-unlock-ip',
			array(
				'label'         => __( 'Clear Login Lockout', 'mosmcp-abilities' ),
				'description'   => __( 'Clears the Wordfence login lockout on one IP and resets its failed-login counters so the person can log in again. Only lockouts are cleared; if the address is fully blocked it says so and points to mosmcp/wordfence-unblock-ip. Needs confirm set to true. Also known as: unlock a user, clear lockout, let my editor log in.', 'mosmcp-abilities' ),
				'annotations'   => Site_Support::annotations( false, true, true, false ),
				'execute'       => array( Wordfence_Firewall_Provider::class, 'unlock_ip' ),
				'input_schema'  => Schema::object(
					array(
						'ip'      => self::ip_prop( __( 'The locked-out IPv4 or IPv6 address.', 'mosmcp-abilities' ) ),
						'confirm' => self::confirm_prop( __( 'Must be true. The address may attempt logins again.', 'mosmcp-abilities' ) ),
					),
					array( 'ip' )
				),
				'output_schema' => Schema::object(
					array(
						'ip'              => Schema::str(),
						'unlocked'        => Schema::boolean(),
						'cleared_lockout' => self::block_schema(),
						'still_blocked'   => Schema::boolean( __( 'True when the address also has a full block.', 'mosmcp-abilities' ) ),
						'notes'           => self::notes(),
					),
					array( 'ip', 'unlocked' )
				),
			)
		);
	}

	// ---------------------------------------------------------------------
	// Proposed additions.
	// ---------------------------------------------------------------------

	/**
	 * Defines mosmcp/wordfence-resolve-issue.
	 *
	 * @return Ability
	 */
	private function resolve_issue() {
		return self::make(
			'mosmcp/wordfence-resolve-issue',
			array(
				'label'         => __( 'Resolve Wordfence Issue', 'mosmcp-abilities' ),
				'description'   => __( 'Changes one scan finding\'s status: ignore it until the affected item changes, ignore it permanently, mark it fixed (removes it; a new scan reports it again if it is not really fixed), or reopen an ignored one. It does not repair or delete files. Needs confirm set to true. Also known as: ignore issue, dismiss warning, mark as fixed, clean up scan results.', 'mosmcp-abilities' ),
				'annotations'   => Site_Support::annotations( false, true, true, false ),
				'execute'       => array( Wordfence_Scan_Provider::class, 'resolve_issue' ),
				'input_schema'  => Schema::object(
					array(
						'issue_id' => Schema::int( __( 'The issue id from mosmcp/wordfence-list-scan-issues.', 'mosmcp-abilities' ), array( 'minimum' => 1 ) ),
						'action'   => Schema::str(
							__( 'ignore_until_changed, ignore_always, mark_fixed or reopen.', 'mosmcp-abilities' ),
							array( 'enum' => array_keys( Wordfence_Scan_Provider::RESOLUTIONS ) )
						),
						'confirm'  => self::confirm_prop( __( 'Must be true. Ignored findings stop appearing as open.', 'mosmcp-abilities' ) ),
					),
					array( 'issue_id', 'action' )
				),
				'output_schema' => Schema::object(
					array(
						'issue_id'        => Schema::int(),
						'action'          => Schema::str(),
						'previous_status' => Schema::str(),
						'new_status'      => Schema::str( __( 'open, ignored_permanently, ignored_until_changed or removed.', 'mosmcp-abilities' ) ),
						'open_issues'     => Schema::int(),
						'notes'           => self::notes(),
					),
					array( 'issue_id', 'action', 'new_status' )
				),
			)
		);
	}

	/**
	 * Defines mosmcp/wordfence-get-last-scan-result.
	 *
	 * @return Ability
	 */
	private function get_last_scan_result() {
		return self::make(
			'mosmcp/wordfence-get-last-scan-result',
			array(
				'label'         => __( 'Get Last Wordfence Scan Result', 'mosmcp-abilities' ),
				'description'   => __( 'When the last scan finished and whether it succeeded, the failure reason when it did not, whether scheduled scans are on, when the next one is queued and how many scans have run. Flags scans that silently stopped running or keep failing, with the usual fix. Read-only. Also known as: last scan, did the scan work, scan failed, scan schedule, next scan.', 'mosmcp-abilities' ),
				'annotations'   => Site_Support::annotations( true, false, true, false ),
				'execute'       => array( Wordfence_Scan_Provider::class, 'get_last_scan_result' ),
				'input_schema'  => Schema::object( array() ),
				'output_schema' => Schema::object(
					array(
						'outcome'              => Schema::str( __( 'success, failed, running, never_run or unknown.', 'mosmcp-abilities' ) ),
						'last_completed_at'    => Schema::str(),
						'days_since_last_scan' => Schema::int( __( '-1 when no scan has completed.', 'mosmcp-abilities' ) ),
						'failure_type'         => Schema::str(),
						'failure_message'      => Schema::str(),
						'scheduled_scans'      => Schema::boolean(),
						'scheduling_mode'      => Schema::str(),
						'next_scheduled_scan'  => Schema::str(),
						'scan_type'            => Schema::str(),
						'total_scans_run'      => Schema::int(),
						'notes'                => self::notes(),
					),
					array( 'outcome', 'scheduled_scans' )
				),
			)
		);
	}

	/**
	 * Defines mosmcp/wordfence-get-firewall-summary.
	 *
	 * @return Ability
	 */
	private function get_firewall_summary() {
		return self::make(
			'mosmcp/wordfence-get-firewall-summary',
			array(
				'label'         => __( 'Get Wordfence Firewall Summary', 'mosmcp-abilities' ),
				'description'   => __( 'The Wordfence web application firewall\'s state: enabled, learning mode or disabled, basic or extended protection, free or premium rules and when they last updated, the IP blocklist, rate limiting and brute force protection. Flags a firewall left in learning mode, basic protection, stale rules, and IP, range and country blocks not being enforced because "Enable Rate Limiting and Advanced Blocking" is off. Read-only; firewall settings are not changed from here. Also known as: firewall status, WAF, learning mode, firewall rules.', 'mosmcp-abilities' ),
				'annotations'   => Site_Support::annotations( true, false, true, false ),
				'execute'       => array( Wordfence_Firewall_Provider::class, 'get_firewall_summary' ),
				'input_schema'  => Schema::object( array() ),
				'output_schema' => Schema::object(
					array(
						'mode'                   => Schema::str( __( 'enabled, learning-mode or disabled.', 'mosmcp-abilities' ) ),
						'protection'             => Schema::str( __( 'extended or basic.', 'mosmcp-abilities' ) ),
						'learning_mode_until'    => Schema::str( __( 'When learning mode switches itself off, if scheduled.', 'mosmcp-abilities' ) ),
						'rule_set'               => Schema::str( __( 'community (free) or premium.', 'mosmcp-abilities' ) ),
						'rules_last_updated'     => Schema::str(),
						'rules_age_days'         => Schema::int( __( '-1 when unknown.', 'mosmcp-abilities' ) ),
						'disabled_rules'         => Schema::int(),
						'ip_blocklist'           => Schema::str( __( 'enabled or disabled.', 'mosmcp-abilities' ) ),
						'rate_limiting_enabled'  => Schema::boolean( __( 'Wordfence\'s "Enable Rate Limiting and Advanced Blocking" option. While it is off, no IP, range or country block is enforced.', 'mosmcp-abilities' ) ),
						'brute_force_protection' => Schema::boolean(),
						'waf_score_percent'      => Schema::int( __( 'Wordfence\'s own firewall protection score.', 'mosmcp-abilities' ) ),
						'notes'                  => self::notes(),
					),
					array( 'mode', 'protection' )
				),
			)
		);
	}

	/**
	 * Defines mosmcp/wordfence-get-attack-stats.
	 *
	 * @return Ability
	 */
	private function get_attack_stats() {
		return self::make(
			'mosmcp/wordfence-get-attack-stats',
			array(
				'label'         => __( 'Get Wordfence Attack Statistics', 'mosmcp-abilities' ),
				'description'   => __( 'How many attacks Wordfence blocked over the last days, split into firewall, brute force, and blocklist and manual blocks, plus failed logins and the top attacking IPs (with whether each is currently blocked) and countries. Read-only. Good for client reports and for deciding what to block. Also known as: attacks blocked, attack report, security report, top attackers, where attacks come from.', 'mosmcp-abilities' ),
				'annotations'   => Site_Support::annotations( true, false, true, false ),
				'execute'       => array( Wordfence_Firewall_Provider::class, 'get_attack_stats' ),
				'input_schema'  => Schema::object(
					array(
						'days' => Schema::int(
							__( 'Period in days.', 'mosmcp-abilities' ),
							array(
								'default' => 7,
								'minimum' => 1,
								'maximum' => 30,
							)
						),
						'top'  => Schema::int(
							__( 'How many top IPs and countries to return.', 'mosmcp-abilities' ),
							array(
								'default' => 10,
								'minimum' => 1,
								'maximum' => 25,
							)
						),
					)
				),
				'output_schema' => Schema::object(
					array(
						'days'                => Schema::int(),
						'blocked_total'       => Schema::int(),
						'blocked_by_category' => Schema::object(
							array(
								'firewall'    => Schema::int(),
								'brute_force' => Schema::int(),
								'blocklist'   => Schema::int( __( 'Requests refused by the real-time IP blocklist or by manual IP blocks, plus one event per manual block created.', 'mosmcp-abilities' ) ),
							)
						),
						'failed_logins'       => Schema::int(),
						'top_ips'             => Schema::arr(
							Schema::object(
								array(
									'ip'                => Schema::str(),
									'country'           => Schema::str(),
									'country_code'      => Schema::str(),
									'blocked_requests'  => Schema::int(),
									'currently_blocked' => Schema::boolean(),
								)
							)
						),
						'top_countries'       => Schema::arr(
							Schema::object(
								array(
									'country'          => Schema::str(),
									'country_code'     => Schema::str(),
									'ips'              => Schema::int(),
									'blocked_requests' => Schema::int(),
								)
							)
						),
						'notes'               => self::notes(),
					),
					array( 'days', 'blocked_total', 'top_ips', 'top_countries' )
				),
			)
		);
	}

	/**
	 * Defines mosmcp/wordfence-get-2fa-coverage.
	 *
	 * @return Ability
	 */
	private function get_2fa_coverage() {
		return self::make(
			'mosmcp/wordfence-get-2fa-coverage',
			array(
				'label'         => __( 'Get Two-Factor Coverage', 'mosmcp-abilities' ),
				'description'   => __( 'Lists administrators and editors, and network super admins on multisite (or the roles you name), who have not turned on Wordfence two-factor authentication or a passkey, with whether 2FA is required for them, and the overall coverage percentage. Returns logins and display names only, never email addresses or 2FA secrets. Read-only. Also known as: 2FA, two-factor, MFA, who has no 2FA, account takeover risk.', 'mosmcp-abilities' ),
				'annotations'   => Site_Support::annotations( true, false, true, false ),
				'execute'       => array( Wordfence_Login_Security_Provider::class, 'get_2fa_coverage' ),
				'input_schema'  => Schema::object(
					array(
						'roles' => Schema::arr( Schema::str(), __( 'Role slugs to check. Defaults to administrator and editor, plus super-admin (network super admins) on multisite.', 'mosmcp-abilities' ) ),
					)
				),
				'output_schema' => Schema::object(
					array(
						'two_factor_enabled' => Schema::boolean( __( 'Whether 2FA is switched on in Wordfence Login Security at all.', 'mosmcp-abilities' ) ),
						'roles_checked'      => Schema::arr( Schema::str() ),
						'users_checked'      => Schema::int(),
						'users_with_2fa'     => Schema::int(),
						'coverage_percent'   => Schema::int(),
						'users_without_2fa'  => Schema::arr(
							Schema::object(
								array(
									'user_id'      => Schema::int(),
									'login'        => Schema::str(),
									'display_name' => Schema::str(),
									'roles'        => Schema::arr( Schema::str() ),
									'required'     => Schema::boolean( __( 'Whether Wordfence requires 2FA for this user.', 'mosmcp-abilities' ) ),
									'can_enroll'   => Schema::boolean(),
								)
							)
						),
						'notes'              => self::notes(),
					),
					array( 'two_factor_enabled', 'users_checked', 'users_without_2fa' )
				),
			)
		);
	}

	/**
	 * Defines mosmcp/wordfence-list-allowlist.
	 *
	 * @return Ability
	 */
	private function list_allowlist() {
		return self::make(
			'mosmcp/wordfence-list-allowlist',
			array(
				'label'         => __( 'List Wordfence Allowlist', 'mosmcp-abilities' ),
				'description'   => __( 'Lists IPs and ranges on the Wordfence allowlist and where each came from: entries added by people, and built-in service lists (Wordfence servers, private networks, optional services such as uptime monitors) with whether each is on. Flags overly broad user entries, since allowlisted addresses bypass the firewall, blocks and brute force protection. Read-only. Also known as: allowlist, whitelist, trusted IPs, bypass list.', 'mosmcp-abilities' ),
				'annotations'   => Site_Support::annotations( true, false, true, false ),
				'execute'       => array( Wordfence_Firewall_Provider::class, 'list_allowlist' ),
				'input_schema'  => Schema::object( array() ),
				'output_schema' => Schema::object(
					array(
						'user_entries'           => Schema::arr(
							Schema::object(
								array(
									'value' => Schema::str(),
									'kind'  => Schema::str( __( 'single_ip or range.', 'mosmcp-abilities' ) ),
									'broad' => Schema::boolean( __( 'True for unusually wide ranges.', 'mosmcp-abilities' ) ),
								)
							)
						),
						'user_entry_count'       => Schema::int(),
						'services'               => Schema::arr(
							Schema::object(
								array(
									'source'  => Schema::str(),
									'name'    => Schema::str(),
									'enabled' => Schema::boolean(),
									'forced'  => Schema::boolean( __( 'Built in and cannot be turned off.', 'mosmcp-abilities' ) ),
									'ranges'  => Schema::int(),
								)
							)
						),
						'request_ip_allowlisted' => Schema::boolean(),
						'notes'                  => self::notes(),
					),
					array( 'user_entries', 'services' )
				),
			)
		);
	}
}
