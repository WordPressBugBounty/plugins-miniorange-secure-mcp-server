<?php
/**
 * Execute callbacks for the Wordfence firewall, blocking, traffic and allowlist abilities.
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
 * Class Wordfence_Firewall_Provider
 */
class Wordfence_Firewall_Provider {

	/**
	 * Days of the caller's own successful logins whose IPs are protected from blocking.
	 */
	const OWN_LOGIN_LOOKBACK_DAYS = 30;

	/**
	 * Days after which the firewall rule set is reported as stale.
	 */
	const STALE_RULES_DAYS = 7;

	/**
	 * Wordfence block type IDs to stable slugs.
	 *
	 * @var array<int, string>
	 */
	const BLOCK_TYPES = array(
		1 => 'manual',
		2 => 'wordfence_network_temporary',
		3 => 'country',
		4 => 'pattern',
		5 => 'rate_limit_block',
		6 => 'rate_limit_throttle',
		7 => 'lockout',
		8 => 'automatic_temporary',
		9 => 'automatic_permanent',
	);

	/**
	 * Block type IDs that target a single IP (excluding lockouts).
	 *
	 * @var int[]
	 */
	const IP_BLOCK_TYPES = array( 1, 2, 5, 6, 8, 9 );

	/**
	 * Placeholder IPs Wordfence files every range (192.0.2.2) and country
	 * (192.0.2.1) block under; wfBlock::MARKER_PATTERN / MARKER_COUNTRY.
	 *
	 * @var string[]
	 */
	const MARKER_IPS = array( '192.0.2.1', '192.0.2.2' );

	// ---------------------------------------------------------------------
	// Shared state readers (also used by the status ability).
	// ---------------------------------------------------------------------

	/**
	 * Firewall mode and protection level.
	 *
	 * @return array{mode:string, protection:string}
	 */
	public static function firewall_state() {
		$mode       = \wfFirewall::FIREWALL_MODE_DISABLED;
		$protection = \wfFirewall::PROTECTION_MODE_BASIC;

		if ( class_exists( 'wfFirewall' ) ) {
			try {
				$firewall   = new \wfFirewall();
				$mode       = (string) $firewall->firewallMode();
				$protection = (string) $firewall->protectionMode();
			} catch ( \Throwable $e ) {
				Wordfence_Support::log_exception( 'firewall state', $e );
			}
		}

		return array(
			'mode'       => '' !== $mode ? $mode : \wfFirewall::FIREWALL_MODE_DISABLED,
			'protection' => $protection,
		);
	}

	/**
	 * Counts of currently active blocks by kind.
	 *
	 * @return array<string, int>
	 */
	public static function active_block_counts() {
		global $wpdb;

		$table = \wfBlock::blocksTable();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Wordfence-owned table; no user input.
		$rows = $wpdb->get_results( "SELECT type, COUNT(*) AS c FROM `{$table}` WHERE expiration = 0 OR expiration > UNIX_TIMESTAMP() GROUP BY type", ARRAY_A );

		$counts = array(
			'ip'       => 0,
			'pattern'  => 0,
			'country'  => 0,
			'lockouts' => 0,
		);

		foreach ( (array) $rows as $row ) {
			$type = (int) $row['type'];
			$n    = (int) $row['c'];

			if ( 7 === $type ) {
				$counts['lockouts'] += $n;
			} elseif ( 4 === $type ) {
				$counts['pattern'] += $n;
			} elseif ( 3 === $type ) {
				$counts['country'] += $n;
			} else {
				$counts['ip'] += $n;
			}
		}

		return $counts;
	}

	// ---------------------------------------------------------------------
	// Traffic and logins.
	// ---------------------------------------------------------------------

	/**
	 * Recent live traffic, query strings stripped.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function list_live_traffic( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		$hours = max( 1, min( 168, isset( $input['hours'] ) ? (int) $input['hours'] : 24 ) );
		$limit = max( 1, min( 100, isset( $input['per_page'] ) ? (int) $input['per_page'] : 50 ) );
		$kind  = isset( $input['type'] ) ? (string) $input['type'] : 'all';
		$ip    = '';

		if ( isset( $input['ip'] ) && '' !== $input['ip'] ) {
			$ip = Wordfence_Support::require_ip( $input );
			if ( $ip instanceof WP_Error ) {
				return $ip;
			}
		}

		return Wordfence_Support::guarded(
			static function () use ( $hours, $limit, $kind, $ip ) {
				global $wpdb;

				$table = \wfDB::networkTable( 'wfHits' );
				$where = array( 'ctime > %f' );
				$args  = array( (float) ( time() - $hours * HOUR_IN_SECONDS ) );

				switch ( $kind ) {
					case 'blocked':
						$where[] = "(action LIKE %s OR action IN ('lockedOut', 'throttled'))";
						$args[]  = 'blocked%';
						break;
					case 'human':
						$where[] = 'jsRun = 1';
						break;
					case 'crawler':
						$where[] = 'jsRun = 0';
						break;
					case 'not_found':
						$where[] = 'statusCode = 404';
						break;
					case 'logged_in':
						// Wordfence also stamps the account ID on failed logins for a real username.
						$where[] = "userID > 0 AND COALESCE(action, '') NOT LIKE %s";
						$args[]  = 'loginFail%';
						break;
				}

				if ( '' !== $ip ) {
					$ip_hex = Wordfence_Support::ip_hex( $ip );
					if ( '' === $ip_hex ) {
						return Wordfence_Support::invalid_ip_error();
					}
					$where[] = 'IP = UNHEX(%s)';
					$args[]  = $ip_hex;
				}

				$args[] = $limit;
				$sql    = "SELECT id, ctime, IP, jsRun, statusCode, isGoogle, userID, URL, referer, UA, action, actionDescription FROM `{$table}` WHERE " . implode( ' AND ', $where ) . ' ORDER BY ctime DESC LIMIT %d';

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Wordfence-owned table; all values prepared.
				$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
				$hits = array();

				foreach ( (array) $rows as $row ) {
					$action      = (string) $row['action'];
					$failed_auth = 0 === strpos( $action, 'loginFail' );
					$hits[]      = array(
						'id'              => (int) $row['id'],
						'time'            => Wordfence_Support::time_iso( $row['ctime'] ),
						'ip'              => Wordfence_Support::ip_from_binary( $row['IP'] ),
						'path'            => Wordfence_Support::url_path( $row['URL'] ),
						'status_code'     => (int) $row['statusCode'],
						'visitor'         => ! empty( $row['jsRun'] ) ? 'human' : 'crawler_or_unknown',
						'verified_google' => ! empty( $row['isGoogle'] ),
						'user_id'         => $failed_auth ? 0 : (int) $row['userID'],
						'referrer_host'   => Wordfence_Support::url_host( $row['referer'] ),
						'user_agent'      => Wordfence_Support::clean_text( $row['UA'], 200, false ),
						'blocked'         => 0 === strpos( $action, 'blocked' ) || in_array( $action, array( 'lockedOut', 'throttled' ), true ),
						'action'          => sanitize_text_field( $action ),
						'action_detail'   => Wordfence_Support::clean_text( $row['actionDescription'] ),
					);
				}

				$notes = array( __( 'Query strings are removed from addresses because they can carry login, reset and session tokens.', 'mosmcp-abilities' ) );
				if ( ! \wfConfig::liveTrafficEnabled() ) {
					$notes[] = __( 'Live Traffic is in "security only" mode, so only logins, blocks and other security events are recorded, not ordinary page views.', 'mosmcp-abilities' );
				}

				return array(
					'hours'   => $hours,
					'showing' => count( $hits ),
					'hits'    => $hits,
					'notes'   => $notes,
				);
			}
		);
	}

	/**
	 * Recent failed logins, with the most targeted usernames and busiest IPs.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function list_login_failures( $input = array() ) {
		$input    = is_array( $input ) ? $input : array();
		$hours    = max( 1, min( 720, isset( $input['hours'] ) ? (int) $input['hours'] : 24 ) );
		$limit    = max( 1, min( 100, isset( $input['per_page'] ) ? (int) $input['per_page'] : 50 ) );
		$username = isset( $input['username'] ) ? sanitize_user( (string) $input['username'] ) : '';
		$ip       = '';

		if ( isset( $input['ip'] ) && '' !== $input['ip'] ) {
			$ip = Wordfence_Support::require_ip( $input );
			if ( $ip instanceof WP_Error ) {
				return $ip;
			}
		}

		return Wordfence_Support::guarded(
			static function () use ( $hours, $limit, $username, $ip ) {
				global $wpdb;

				$table = \wfDB::networkTable( 'wfLogins' );
				$where = 'fail = 1 AND ctime > %f';
				$args  = array( (float) ( time() - $hours * HOUR_IN_SECONDS ) );

				if ( '' !== $username ) {
					$where .= ' AND username = %s';
					$args[] = $username;
				}
				if ( '' !== $ip ) {
					$ip_hex = Wordfence_Support::ip_hex( $ip );
					if ( '' === $ip_hex ) {
						return Wordfence_Support::invalid_ip_error();
					}
					$where .= ' AND IP = UNHEX(%s)';
					$args[] = $ip_hex;
				}

				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Wordfence-owned table; placeholders are in $where, all values prepared.
				$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE {$where}", $args ) );
				$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT ctime, username, IP, action, userID FROM `{$table}` WHERE {$where} ORDER BY ctime DESC LIMIT %d", array_merge( $args, array( $limit ) ) ), ARRAY_A );
				$users = $wpdb->get_results( $wpdb->prepare( "SELECT username, MAX(userID) AS uid, COUNT(*) AS c FROM `{$table}` WHERE {$where} GROUP BY username ORDER BY c DESC LIMIT 10", $args ), ARRAY_A );
				$ips   = $wpdb->get_results( $wpdb->prepare( "SELECT IP, COUNT(*) AS c FROM `{$table}` WHERE {$where} GROUP BY IP ORDER BY c DESC LIMIT 10", $args ), ARRAY_A );
				// phpcs:enable

				$failures = array();
				foreach ( (array) $rows as $row ) {
					$failures[] = array(
						'time'        => Wordfence_Support::time_iso( $row['ctime'] ),
						'username'    => Wordfence_Support::clean_username( $row['username'] ),
						'ip'          => Wordfence_Support::ip_from_binary( $row['IP'] ),
						'user_exists' => (int) $row['userID'] > 0 || 'loginFailValidUsername' === $row['action'],
					);
				}

				$top_users = array();
				foreach ( (array) $users as $row ) {
					$top_users[] = array(
						'username'    => Wordfence_Support::clean_username( $row['username'] ),
						'user_exists' => (int) $row['uid'] > 0,
						'failures'    => (int) $row['c'],
					);
				}

				$top_ips = array();
				foreach ( (array) $ips as $row ) {
					$addr      = Wordfence_Support::ip_from_binary( $row['IP'] );
					$top_ips[] = array(
						'ip'       => $addr,
						'failures' => (int) $row['c'],
						'blocked'  => '' !== $addr && false !== \wfBlock::findIPBlock( $addr ),
					);
				}

				$notes = array();
				foreach ( $top_users as $user ) {
					if ( $user['user_exists'] && $user['failures'] >= 10 ) {
						$notes[] = sprintf(
							/* translators: 1: username, 2: count. */
							__( 'The real account "%1$s" had %2$d failed logins. Make sure it has a strong password and two-factor authentication.', 'mosmcp-abilities' ),
							$user['username'],
							$user['failures']
						);
					}
				}
				if ( ! \wfConfig::get( 'loginSecurityEnabled' ) ) {
					$notes[] = __( 'Wordfence brute force protection is switched off, so repeated failures are not locked out.', 'mosmcp-abilities' );
				}

				return array(
					'hours'         => $hours,
					'total'         => $total,
					'showing'       => count( $failures ),
					'failures'      => $failures,
					'top_usernames' => $top_users,
					'top_ips'       => $top_ips,
					'notes'         => $notes,
				);
			}
		);
	}

	// ---------------------------------------------------------------------
	// Blocks and lockouts.
	// ---------------------------------------------------------------------

	/**
	 * Lists active IP, range (pattern) and country blocks.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function list_blocks( $input = array() ) {
		$input  = is_array( $input ) ? $input : array();
		$kind   = isset( $input['kind'] ) ? (string) $input['kind'] : 'all';
		$limit  = max( 1, min( 200, isset( $input['per_page'] ) ? (int) $input['per_page'] : 50 ) );
		$offset = max( 0, isset( $input['offset'] ) ? (int) $input['offset'] : 0 );
		$ip     = '';

		if ( isset( $input['ip'] ) && '' !== $input['ip'] ) {
			$ip = Wordfence_Support::require_ip( $input );
			if ( $ip instanceof WP_Error ) {
				return $ip;
			}
		}

		$types = array_merge( self::IP_BLOCK_TYPES, array( 3, 4 ) );
		if ( 'ip' === $kind ) {
			$types = self::IP_BLOCK_TYPES;
		} elseif ( 'pattern' === $kind ) {
			$types = array( 4 );
		} elseif ( 'country' === $kind ) {
			$types = array( 3 );
		}

		return Wordfence_Support::guarded(
			static function () use ( $types, $limit, $offset, $ip ) {
				$result = self::query_blocks( $types, $limit, $offset, $ip );
				$notes  = array();

				if ( '' !== $ip ) {
					$ranges = self::ranges_containing( $ip );
					if ( ! empty( $ranges ) ) {
						$notes[] = __( 'This IP also falls inside one or more range (pattern) blocks, listed under matching_range_blocks.', 'mosmcp-abilities' );
					}
					$result['matching_range_blocks'] = $ranges;

					$countries = self::country_blocks_covering( $ip );
					if ( ! empty( $countries ) ) {
						$notes[] = __( 'This IP is in a country covered by a country block, listed under matching_country_blocks.', 'mosmcp-abilities' );
					}
					$result['matching_country_blocks'] = $countries;
				}
				$country_note = self::country_enforcement_note();
				if ( null !== $country_note && ( '' !== $ip || in_array( 3, $types, true ) ) ) {
					$notes[] = $country_note;
				}
				$enforcement = self::enforcement_note();
				if ( null !== $enforcement ) {
					$notes[] = $enforcement;
				}
				if ( $offset + count( $result['blocks'] ) < $result['total'] ) {
					$notes[] = sprintf(
						/* translators: %d: next offset. */
						__( 'More blocks exist. Call again with offset %d.', 'mosmcp-abilities' ),
						$offset + count( $result['blocks'] )
					);
				}

				$result['offset'] = $offset;
				$result['notes']  = $notes;

				return $result;
			}
		);
	}

	/**
	 * Lists active login lockouts.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function list_lockouts( $input = array() ) {
		$input  = is_array( $input ) ? $input : array();
		$limit  = max( 1, min( 200, isset( $input['per_page'] ) ? (int) $input['per_page'] : 50 ) );
		$offset = max( 0, isset( $input['offset'] ) ? (int) $input['offset'] : 0 );
		$ip     = '';

		if ( isset( $input['ip'] ) && '' !== $input['ip'] ) {
			$ip = Wordfence_Support::require_ip( $input );
			if ( $ip instanceof WP_Error ) {
				return $ip;
			}
		}

		return Wordfence_Support::guarded(
			static function () use ( $limit, $offset, $ip ) {
				$result = self::query_blocks( array( 7 ), $limit, $offset, $ip );

				$result['lockouts'] = $result['blocks'];
				unset( $result['blocks'] );

				$result['offset'] = $offset;
				$result['notes']  = array(
					__( 'A lockout stops an IP from logging in or resetting passwords after too many failures; the rest of the site still loads for it. Clear one with mosmcp/wordfence-unlock-ip.', 'mosmcp-abilities' ),
				);
				if ( '' !== $ip && empty( $result['lockouts'] ) && false !== \wfBlock::findIPBlock( $ip ) ) {
					$result['notes'][] = __( 'This IP is not locked out but is fully blocked. See mosmcp/wordfence-list-blocks.', 'mosmcp-abilities' );
				}

				return $result;
			}
		);
	}

	/**
	 * Blocks one IP address.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function block_ip( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		$ip    = Wordfence_Support::require_ip( $input );
		if ( $ip instanceof WP_Error ) {
			return $ip;
		}

		$permanent = Site_Support::bool_input( $input, 'permanent', false );
		$hours     = isset( $input['duration_hours'] ) ? (int) $input['duration_hours'] : 0;
		$reason    = isset( $input['reason'] ) ? Wordfence_Support::clean_text( sanitize_text_field( (string) $input['reason'] ), 250, false ) : '';

		if ( $hours < 0 || $hours > 8760 ) {
			return Wordfence_Support::error(
				'invalid_duration',
				__( 'duration_hours must be between 1 and 8760 (one year). Use permanent for an indefinite block.', 'mosmcp-abilities' ),
				Site_Support::CAUSE_INVALID_INPUT
			);
		}

		return Wordfence_Support::guarded(
			static function () use ( $ip, $permanent, $hours, $reason, $input ) {
				$marker = self::marker_refusal( $ip );
				if ( null !== $marker ) {
					return $marker;
				}

				$protected = self::protected_reason( $ip );
				if ( null !== $protected ) {
					return Wordfence_Support::error( 'protected_ip', $protected, Site_Support::CAUSE_SELF_PROTECTED, false, array( 'ip' => $ip ) );
				}

				if ( $permanent ) {
					$duration = \wfBlock::DURATION_FOREVER;
				} elseif ( $hours > 0 ) {
					$duration = $hours * HOUR_IN_SECONDS;
				} else {
					$duration = (int) \wfBlock::blockDuration();
				}

				// Refuse when a block already on the address lasts at least as long as the one
				// requested: a second row would change nothing, and createIP() rewrites an
				// unexpired temporary manual block in place, so a shorter request would cut it short.
				$active  = self::active_ip_blocks( $ip );
				$outlast = self::outlasting_block( $active, $duration );
				if ( null !== $outlast ) {
					$until = 0 === (int) $outlast->expiration
						? __( 'permanently', 'mosmcp-abilities' )
						: sprintf(
							/* translators: %s: ISO 8601 expiry time. */
							__( 'until %s', 'mosmcp-abilities' ),
							Wordfence_Support::time_iso( $outlast->expiration )
						);

					return Wordfence_Support::error(
						'longer_block_exists',
						sprintf(
							/* translators: 1: IP address, 2: "permanently" or "until <time>". */
							__( '%1$s is already blocked %2$s, at least as long as the block requested, so nothing was changed. Ask for a longer duration or permanent if the block should be extended, or unblock the address first to shorten it.', 'mosmcp-abilities' ),
							$ip,
							$until
						),
						Site_Support::CAUSE_CONFLICT,
						false,
						array( 'existing_blocks' => array_map( array( __CLASS__, 'describe_block' ), $active ) )
					);
				}

				$replaces_manual = false;
				foreach ( $active as $block ) {
					if ( \wfBlock::TYPE_IP_MANUAL === (int) $block->type ) {
						$replaces_manual = true;
					}
				}

				$length = \wfBlock::DURATION_FOREVER === $duration
					? __( 'permanently', 'mosmcp-abilities' )
					: sprintf(
						/* translators: %s: human-readable duration. */
						__( 'for %s', 'mosmcp-abilities' ),
						human_time_diff( 0, $duration )
					);

				$enforced = self::blocks_enforced();
				if ( $enforced ) {
					$effect = $replaces_manual
						/* translators: 1: IP address, 2: duration phrase. */
						? __( 'every request from %1$s will be refused %2$s, including any real visitor or customer sharing that address, and the existing manual block on this address is replaced, including its reason', 'mosmcp-abilities' )
						/* translators: 1: IP address, 2: duration phrase. */
						: __( 'every request from %1$s will be refused %2$s, including any real visitor or customer sharing that address', 'mosmcp-abilities' );
				} else {
					$effect = $replaces_manual
						/* translators: 1: IP address, 2: duration phrase. */
						? __( 'a block on %1$s is recorded %2$s, replacing the existing manual block on this address and its reason, but it is not enforced while Wordfence\'s "Enable Rate Limiting and Advanced Blocking" option is off', 'mosmcp-abilities' )
						/* translators: 1: IP address, 2: duration phrase. */
						: __( 'a block on %1$s is recorded %2$s, but it is not enforced while Wordfence\'s "Enable Rate Limiting and Advanced Blocking" option is off', 'mosmcp-abilities' );
				}
				$effect = sprintf( $effect, $ip, $length );

				$unconfirmed = Wordfence_Support::require_confirm( $input, $effect );
				if ( $unconfirmed instanceof WP_Error ) {
					return $unconfirmed;
				}

				$previous = \wfBlock::findIPBlock( $ip );
				$user     = wp_get_current_user();
				if ( '' === $reason ) {
					$reason = sprintf(
						/* translators: %s: username. */
						__( 'Blocked through the MCP server by %s', 'mosmcp-abilities' ),
						$user->exists() ? $user->user_login : __( 'an administrator', 'mosmcp-abilities' )
					);
				}

				\wfBlock::createIP( $reason, $ip, $duration, time(), false, 0, \wfBlock::TYPE_IP_MANUAL );
				\wfActivityReport::logBlockedIP( $ip, null, 'manual' );

				$block = \wfBlock::findIPBlock( $ip );
				if ( false === $block ) {
					return Wordfence_Support::error(
						'block_not_created',
						__( 'Wordfence did not record the block. The address may be on an allowlist Wordfence enforces internally.', 'mosmcp-abilities' ),
						Site_Support::CAUSE_HOST_ENVIRONMENT
					);
				}

				$notes = array( __( 'Undo with mosmcp/wordfence-unblock-ip.', 'mosmcp-abilities' ) );
				foreach ( $active as $other ) {
					if ( \wfBlock::TYPE_IP_MANUAL !== (int) $other->type ) {
						$notes[] = __( 'The address also has other, shorter blocks (listed under existing_blocks). They stay in place until they expire.', 'mosmcp-abilities' );
						break;
					}
				}
				if ( ! $enforced ) {
					$notes[] = self::enforcement_note();
				}

				return array(
					'ip'                  => $ip,
					'blocked'             => true,
					'enforced'            => $enforced,
					'was_already_blocked' => false !== $previous,
					'block'               => self::describe_block( $block ),
					'existing_blocks'     => array_map( array( __CLASS__, 'describe_block' ), $active ),
					'notes'               => $notes,
				);
			}
		);
	}

	/**
	 * Removes every block and lockout recorded for one IP.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function unblock_ip( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		$ip    = Wordfence_Support::require_ip( $input );
		if ( $ip instanceof WP_Error ) {
			return $ip;
		}

		return Wordfence_Support::guarded(
			static function () use ( $ip, $input ) {
				$marker = self::marker_refusal( $ip );
				if ( null !== $marker ) {
					return $marker;
				}

				$existing  = self::query_blocks( array_merge( self::IP_BLOCK_TYPES, array( 7 ) ), 500, 0, $ip );
				$ranges    = self::ranges_containing( $ip );
				$countries = self::country_blocks_covering( $ip );

				if ( 0 === $existing['total'] ) {
					if ( ! empty( $ranges ) ) {
						$message = __( 'That IP has no block of its own, but it falls inside a range (pattern) block. Range blocks are managed from Wordfence > Firewall > Blocking in wp-admin.', 'mosmcp-abilities' );
					} elseif ( ! empty( $countries ) ) {
						$message = __( 'That IP has no block of its own, but its country is covered by a country block. Country blocking is managed from Wordfence > Firewall > Blocking in wp-admin.', 'mosmcp-abilities' );
					} else {
						$message = __( 'That IP has no active block, lockout, range block or country block.', 'mosmcp-abilities' );
					}

					return Wordfence_Support::error(
						'not_blocked',
						$message,
						Site_Support::CAUSE_NOT_FOUND,
						false,
						array(
							'matching_range_blocks'   => $ranges,
							'matching_country_blocks' => $countries,
						)
					);
				}

				$unconfirmed = Wordfence_Support::require_confirm(
					$input,
					sprintf(
						/* translators: 1: number of blocks, 2: IP address. */
						_n( '%1$d block on %2$s is deleted and that address can reach the site again', '%1$d blocks on %2$s are deleted and that address can reach the site again', $existing['total'], 'mosmcp-abilities' ),
						$existing['total'],
						$ip
					)
				);
				if ( $unconfirmed instanceof WP_Error ) {
					return $unconfirmed;
				}

				// Only the rows counted above: wfBlock::unblockIP() deletes every row with the
				// IP, whatever its type.
				\wfBlock::removeBlockIDs( wp_list_pluck( $existing['blocks'], 'id' ) );
				\wordfence::clearLockoutCounters( $ip );

				$remaining    = self::query_blocks( array_merge( self::IP_BLOCK_TYPES, array( 7 ) ), 1, 0, $ip );
				$notes        = array();
				$country_note = self::country_enforcement_note();
				if ( null !== $country_note ) {
					$notes[] = $country_note;
				}
				if ( ! empty( $ranges ) ) {
					$notes[] = __( 'The address is still covered by a range (pattern) block, which this ability does not remove.', 'mosmcp-abilities' );
				}
				if ( ! empty( $countries ) ) {
					$notes[] = __( 'The address is still covered by a country block, which this ability does not remove.', 'mosmcp-abilities' );
				}

				return array(
					'ip'                      => $ip,
					'removed'                 => $existing['blocks'],
					'removed_count'           => $existing['total'] - $remaining['total'],
					'still_blocked'           => $remaining['total'] > 0 || ! empty( $ranges ) || ! empty( $countries ),
					'matching_range_blocks'   => $ranges,
					'matching_country_blocks' => $countries,
					'notes'                   => $notes,
				);
			}
		);
	}

	/**
	 * Clears a login lockout for one IP.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function unlock_ip( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		$ip    = Wordfence_Support::require_ip( $input );
		if ( $ip instanceof WP_Error ) {
			return $ip;
		}

		return Wordfence_Support::guarded(
			static function () use ( $ip, $input ) {
				$lockout = \wfBlock::lockoutForIP( $ip );

				if ( false === $lockout ) {
					$blocked = false !== \wfBlock::findIPBlock( $ip );

					return Wordfence_Support::error(
						'not_locked_out',
						$blocked
							? __( 'That IP is not locked out; it is fully blocked. Use mosmcp/wordfence-unblock-ip instead.', 'mosmcp-abilities' )
							: __( 'That IP has no active lockout. If a user still cannot log in, check mosmcp/wordfence-list-login-failures for their address.', 'mosmcp-abilities' ),
						Site_Support::CAUSE_NOT_FOUND,
						false,
						$blocked ? array( 'use_instead' => 'mosmcp/wordfence-unblock-ip' ) : array()
					);
				}

				$unconfirmed = Wordfence_Support::require_confirm(
					$input,
					sprintf(
						/* translators: %s: IP address. */
						__( 'the login lockout on %s is cleared and its failed-login counters are reset, so it can try to log in again', 'mosmcp-abilities' ),
						$ip
					)
				);
				if ( $unconfirmed instanceof WP_Error ) {
					return $unconfirmed;
				}

				$before = self::describe_block( $lockout );
				\wfBlock::unlockOutIP( $ip );
				\wordfence::clearLockoutCounters( $ip );

				return array(
					'ip'              => $ip,
					'unlocked'        => false === \wfBlock::lockoutForIP( $ip ),
					'cleared_lockout' => $before,
					'still_blocked'   => false !== \wfBlock::findIPBlock( $ip ),
					'notes'           => array(),
				);
			}
		);
	}

	// ---------------------------------------------------------------------
	// Firewall, attack statistics, allowlist.
	// ---------------------------------------------------------------------

	/**
	 * WAF mode, protection level, rule set and blocklist state.
	 *
	 * @param array<string, mixed> $input Ability input (unused).
	 * @return array<string, mixed>|WP_Error
	 */
	public static function get_firewall_summary( $input = array() ) {
		unset( $input );

		return Wordfence_Support::guarded(
			static function () {
				$firewall   = new \wfFirewall();
				$state      = self::firewall_state();
				$learning   = $firewall->learningModeStatus();
				$updated    = 0;
				$disabled   = 0;
				$storage_ok = true;

				try {
					if ( class_exists( 'wfWAF' ) && \wfWAF::getInstance() ) {
						$storage  = \wfWAF::getInstance()->getStorageEngine();
						$updated  = (int) $storage->getConfig( 'rulesLastUpdated', null, 'transient' );
						$disabled = count( (array) $storage->getConfig( 'disabledRules' ) );
					}
				} catch ( \Throwable $e ) {
					$storage_ok = false;
					Wordfence_Support::log_exception( 'WAF rule storage', $e );
				}

				$age   = $updated > 0 ? (int) floor( ( time() - $updated ) / DAY_IN_SECONDS ) : -1;
				$notes = array();

				if ( \wfFirewall::FIREWALL_MODE_DISABLED === $state['mode'] ) {
					$notes[] = __( 'The firewall is disabled. Enable it under Wordfence > Firewall.', 'mosmcp-abilities' );
				} elseif ( \wfFirewall::FIREWALL_MODE_LEARNING === $state['mode'] ) {
					$notes[] = __( 'Learning mode records attacks but blocks nothing. It is meant for about a week after setup; switch to "Enabled and Protecting" under Wordfence > Firewall once the site has been used normally.', 'mosmcp-abilities' );
				}
				if ( \wfFirewall::PROTECTION_MODE_BASIC === $state['protection'] && ! $firewall->isSubDirectoryInstallation() ) {
					$notes[] = __( 'Basic protection only runs once WordPress has loaded, so attacks on other PHP files and plugins loaded earlier are not filtered. Optimizing the firewall (Extended Protection) from Wordfence > Firewall fixes this.', 'mosmcp-abilities' );
				}
				if ( ! $storage_ok ) {
					$notes[] = __( 'The firewall rule storage could not be read, so the rule update time and disabled-rule count below may be inaccurate.', 'mosmcp-abilities' );
				}
				if ( $age > self::STALE_RULES_DAYS ) {
					$notes[] = __( 'The firewall rules have not updated for over a week. Check that the server can reach Wordfence and that WP-Cron runs.', 'mosmcp-abilities' );
				}
				if ( \wfFirewall::RULE_MODE_COMMUNITY === $firewall->ruleMode() ) {
					$notes[] = __( 'Free (community) rules arrive 30 days after Premium, and the real-time IP blocklist needs Premium.', 'mosmcp-abilities' );
				}
				$enforcement = self::enforcement_note();
				if ( null !== $enforcement ) {
					$notes[] = $enforcement;
				}

				return array(
					'mode'                   => $state['mode'],
					'protection'             => $state['protection'],
					'learning_mode_until'    => is_int( $learning ) ? Wordfence_Support::time_iso( $learning ) : '',
					'rule_set'               => (string) $firewall->ruleMode(),
					'rules_last_updated'     => Wordfence_Support::time_iso( $updated ),
					'rules_age_days'         => $age,
					'disabled_rules'         => $disabled,
					'ip_blocklist'           => (string) $firewall->blacklistMode(),
					'rate_limiting_enabled'  => self::blocks_enforced(),
					'brute_force_protection' => (bool) \wfConfig::get( 'loginSecurityEnabled' ),
					'waf_score_percent'      => (int) round( (float) $firewall->wafStatus() * 100 ),
					'notes'                  => $notes,
				);
			}
		);
	}

	/**
	 * Blocked-attack counts, top attacking IPs and countries.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function get_attack_stats( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		$days  = max( 1, min( 30, isset( $input['days'] ) ? (int) $input['days'] : 7 ) );
		$limit = max( 1, min( 25, isset( $input['top'] ) ? (int) $input['top'] : 10 ) );

		return Wordfence_Support::guarded(
			static function () use ( $days, $limit ) {
				global $wpdb;

				$report = new \wfActivityReport( $limit );

				// Wordfence's report rows use camelCase properties.
				// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				$top_ips = array();
				foreach ( (array) $report->getTopIPsBlocked( $limit, $days ) as $row ) {
					$addr      = Wordfence_Support::ip_from_binary( $row->IP );
					$top_ips[] = array(
						'ip'                => $addr,
						'country'           => sanitize_text_field( (string) $row->countryName ),
						'country_code'      => sanitize_text_field( (string) $row->countryCode ),
						'blocked_requests'  => (int) $row->blockCount,
						'currently_blocked' => '' !== $addr && false !== \wfBlock::findIPBlock( $addr ),
					);
				}

				$top_countries = array();
				foreach ( (array) $report->getTopCountriesBlocked( $limit, $days ) as $row ) {
					$top_countries[] = array(
						'country'          => sanitize_text_field( (string) $row->countryName ),
						'country_code'     => sanitize_text_field( (string) $row->countryCode ),
						'ips'              => (int) $row->totalIPs,
						'blocked_requests' => (int) $row->totalBlockCount,
					);
				}
				// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

				$logins = \wfDB::networkTable( 'wfLogins' );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Wordfence-owned table; value prepared.
				$failed = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$logins}` WHERE fail = 1 AND ctime > %f", (float) ( time() - $days * DAY_IN_SECONDS ) ) );

				$notes = array();
				if ( ! \wfConfig::get( 'isPaid' ) ) {
					$notes[] = __( 'The blocklist category also counts requests refused by manual IP blocks, plus one event for each manual block created. On the free version, which has no real-time blocklist, it comes only from manual blocks.', 'mosmcp-abilities' );
				}

				return array(
					'days'                => $days,
					'blocked_total'       => (int) $report->getBlockedCount( $days ),
					'blocked_by_category' => array(
						'firewall'    => (int) $report->getBlockedCount( $days, \wfActivityReport::BLOCK_TYPE_COMPLEX ),
						'brute_force' => (int) $report->getBlockedCount( $days, \wfActivityReport::BLOCK_TYPE_BRUTE_FORCE ),
						'blocklist'   => (int) $report->getBlockedCount( $days, \wfActivityReport::BLOCK_TYPE_BLACKLIST ),
					),
					'failed_logins'       => $failed,
					'top_ips'             => $top_ips,
					'top_countries'       => $top_countries,
					'notes'               => $notes,
				);
			}
		);
	}

	/**
	 * Allowlisted IPs and ranges, with where each came from.
	 *
	 * @param array<string, mixed> $input Ability input (unused).
	 * @return array<string, mixed>|WP_Error
	 */
	public static function list_allowlist( $input = array() ) {
		unset( $input );

		return Wordfence_Support::guarded(
			static function () {
				$entries = array();
				$notes   = array();

				foreach ( array_filter( array_map( 'trim', explode( ',', (string) \wfConfig::get( 'whitelisted' ) ) ) ) as $value ) {
					$value     = sanitize_text_field( $value );
					$broad     = self::is_broad_range( $value );
					$entries[] = array(
						'value' => $value,
						'kind'  => '' !== Wordfence_Support::normalize_ip( $value ) ? 'single_ip' : 'range',
						'broad' => $broad,
					);
					if ( $broad ) {
						$notes[] = sprintf(
							/* translators: %s: range. */
							__( 'The allowlisted range %s is very wide. Every address in it bypasses the firewall, blocks and brute force protection; confirm it is still needed.', 'mosmcp-abilities' ),
							$value
						);
					}
				}

				$services = array();
				$enabled  = \wfUtils::whitelistedServiceIPs();
				foreach ( \wfUtils::whitelistPresets() as $tag => $preset ) {
					if ( ! is_array( $preset ) ) {
						continue;
					}
					$is_service = isset( $preset['n'] );
					$ranges     = $is_service ? ( isset( $preset['r'] ) ? (array) $preset['r'] : array() ) : $preset;
					$services[] = array(
						'source'  => sanitize_key( (string) $tag ),
						'name'    => $is_service ? sanitize_text_field( (string) $preset['n'] ) : sanitize_text_field( (string) $tag ),
						'enabled' => isset( $enabled[ $tag ] ),
						'forced'  => ! $is_service || ! empty( $preset['h'] ) || ! empty( $preset['f'] ),
						'ranges'  => count( $ranges ),
					);
				}

				$caller = Wordfence_Support::normalize_ip( \wfUtils::getIP() );

				return array(
					'user_entries'           => $entries,
					'user_entry_count'       => count( $entries ),
					'services'               => $services,
					'request_ip_allowlisted' => '' !== $caller && \wfBlock::isWhitelisted( $caller ),
					'notes'                  => array_merge(
						$notes,
						array( __( 'Forced entries (private networks, Wordfence servers) cannot be removed. User entries and optional services are edited under Wordfence > All Options > Allowlisted IP addresses.', 'mosmcp-abilities' ) )
					),
				);
			}
		);
	}

	// ---------------------------------------------------------------------
	// Internals.
	// ---------------------------------------------------------------------

	/**
	 * Reads unexpired blocks of the given types.
	 *
	 * @param int[]  $types  Block type IDs.
	 * @param int    $limit  Maximum rows.
	 * @param int    $offset Offset.
	 * @param string $ip     Optional validated IP filter.
	 * @return array{total:int, showing:int, blocks:array<int, array<string, mixed>>}
	 */
	private static function query_blocks( array $types, $limit, $offset, $ip = '' ) {
		global $wpdb;

		$empty = array(
			'total'   => 0,
			'showing' => 0,
			'blocks'  => array(),
		);
		if ( empty( $types ) ) {
			return $empty;
		}

		$table        = \wfBlock::blocksTable();
		$placeholders = implode( ', ', array_fill( 0, count( $types ), '%d' ) );
		$args         = array_map( 'intval', array_values( $types ) );
		$where        = "type IN ({$placeholders}) AND (expiration = 0 OR expiration > UNIX_TIMESTAMP())";

		if ( '' !== $ip ) {
			$ip_hex = Wordfence_Support::ip_hex( $ip );
			if ( '' === $ip_hex ) {
				return $empty;
			}
			$where .= ' AND IP = UNHEX(%s)';
			$args[] = $ip_hex;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Wordfence-owned table; placeholders are in $where, all values prepared.
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE {$where}", $args ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id FROM `{$table}` WHERE {$where} ORDER BY blockedTime DESC, id DESC LIMIT %d OFFSET %d", array_merge( $args, array( (int) $limit, (int) $offset ) ) ), ARRAY_A );
		// phpcs:enable

		$blocks = array();
		foreach ( (array) $rows as $row ) {
			$blocks[] = self::describe_block( new \wfBlock( (int) $row['id'] ) );
		}

		return array(
			'total'   => $total,
			'showing' => count( $blocks ),
			'blocks'  => $blocks,
		);
	}

	/**
	 * Safe shape of one block.
	 *
	 * @param \wfBlock $block Block.
	 * @return array<string, mixed>
	 */
	private static function describe_block( $block ) {
		$type       = (int) $block->type;
		$expiration = (int) $block->expiration;
		$target     = '';

		if ( 4 === $type ) {
			$params = (array) $block->parameters;
			$parts  = array();
			foreach ( array(
				'ipRange'   => 'ip range',
				'hostname'  => 'hostname',
				'userAgent' => 'user agent',
				'referrer'  => 'referrer',
			) as $key => $label ) {
				if ( ! empty( $params[ $key ] ) ) {
					$parts[] = $label . ': ' . sanitize_text_field( (string) $params[ $key ] );
				}
			}
			$target = implode( '; ', $parts );
		} elseif ( 3 === $type ) {
			$params    = (array) $block->parameters;
			$countries = isset( $params['countries'] ) ? array_map( 'sanitize_text_field', (array) $params['countries'] ) : array();
			$target    = sprintf(
				/* translators: %d: number of countries. */
				_n( '%d country', '%d countries', count( $countries ), 'mosmcp-abilities' ),
				count( $countries )
			) . ( empty( $countries ) ? '' : ': ' . implode( ', ', array_slice( $countries, 0, 30 ) ) );
			$login = ! empty( $params['blockLogin'] );
			$site  = ! empty( $params['blockSite'] );
			if ( $login && ! $site ) {
				$target .= ' ' . __( '(login page only)', 'mosmcp-abilities' );
			} elseif ( $site && ! $login ) {
				$target .= ' ' . __( '(site only, not the login page)', 'mosmcp-abilities' );
			}
		} else {
			$target = (string) $block->ip;
		}

		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- wfBlock's own camelCase properties.
		return array(
			'id'           => (int) $block->id,
			'type'         => isset( self::BLOCK_TYPES[ $type ] ) ? self::BLOCK_TYPES[ $type ] : 'unknown',
			'target'       => $target,
			'reason'       => Wordfence_Support::clean_text( $block->reason, 250, false ),
			'blocked_at'   => Wordfence_Support::time_iso( $block->blockedTime ),
			'permanent'    => 0 === $expiration,
			'expires_at'   => Wordfence_Support::time_iso( $expiration ),
			'hits'         => (int) $block->blockedHits,
			'last_attempt' => Wordfence_Support::time_iso( $block->lastAttempt ),
		);
		// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	}

	/**
	 * Range (pattern) blocks whose IP range contains the address.
	 *
	 * @param string $ip Validated IP.
	 * @return array<int, array<string, mixed>>
	 */
	private static function ranges_containing( $ip ) {
		$matches = array();

		if ( ! class_exists( 'wfUserIPRange' ) ) {
			return $matches;
		}

		foreach ( \wfBlock::patternBlocks( true ) as $block ) {
			$params = (array) $block->parameters;
			if ( empty( $params['ipRange'] ) ) {
				continue;
			}
			$range = new \wfUserIPRange( (string) $params['ipRange'] );
			if ( $range->isIPInRange( $ip ) ) {
				$matches[] = self::describe_block( $block );
			}
		}

		return $matches;
	}

	/**
	 * Why an address must not be blocked, or null when it may be.
	 *
	 * Protects the connection the caller is using, addresses added through the
	 * {prefix}_wordfence_protected_ips filter, the person's own browser (any IP
	 * their account logged in from recently), the server itself, private and
	 * reserved networks (blocking a proxy or load balancer blocks everyone),
	 * allowlisted addresses, and Google crawlers when Wordfence is set to never
	 * block them.
	 *
	 * @param string $ip Validated IP.
	 * @return string|null
	 */
	private static function protected_reason( $ip ) {
		$packed = inet_pton( $ip );

		$request_ips = array( \wfUtils::getIP() );
		if ( isset( $_SERVER['REMOTE_ADDR'] ) ) {
			$request_ips[] = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );
		}
		foreach ( $request_ips as $candidate ) {
			$candidate = Wordfence_Support::normalize_ip( $candidate );
			if ( '' !== $candidate && inet_pton( $candidate ) === $packed ) {
				return __( 'Refused: that is the address this request came from. Blocking it would cut off the connection you are using.', 'mosmcp-abilities' );
			}
		}

		foreach ( Wordfence_Support::protected_ips() as $extra ) {
			if ( inet_pton( $extra ) === $packed ) {
				return __( 'Refused: that address is on this site\'s list of protected addresses, for example an MCP gateway or AI connector the site relies on. Blocking it would cut off those connections.', 'mosmcp-abilities' );
			}
		}

		foreach ( (array) \wfUtils::serverIPs() as $server_ip ) {
			$server_ip = Wordfence_Support::normalize_ip( $server_ip );
			if ( '' !== $server_ip && inet_pton( $server_ip ) === $packed ) {
				return __( 'Refused: that is one of this server\'s own addresses. Blocking it would break scheduled tasks, scans and other requests the site makes to itself.', 'mosmcp-abilities' );
			}
		}

		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return __( 'Refused: that is a private, loopback or reserved address. Such addresses usually belong to a proxy, load balancer or the server itself, and blocking one can lock out every visitor. If Wordfence is recording private addresses for visitors, its "How does Wordfence get IPs" setting needs fixing instead.', 'mosmcp-abilities' );
		}

		$user_id = get_current_user_id();
		$ip_hex  = Wordfence_Support::ip_hex( $ip );
		if ( $user_id > 0 && '' !== $ip_hex ) {
			global $wpdb;
			$table = \wfDB::networkTable( 'wfLogins' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Wordfence-owned table; all values prepared.
			$own = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE fail = 0 AND userID = %d AND ctime > %f AND IP = UNHEX(%s)", $user_id, (float) ( time() - self::OWN_LOGIN_LOOKBACK_DAYS * DAY_IN_SECONDS ), $ip_hex ) );
			if ( $own > 0 ) {
				return __( 'Refused: your own account logged in successfully from that address recently, so blocking it would most likely lock you out of the site.', 'mosmcp-abilities' );
			}
		}

		$forced = false;
		if ( \wfBlock::isWhitelisted( $ip, $forced ) ) {
			return $forced
				? __( 'Refused: that address belongs to a range Wordfence never blocks, such as its own servers or a private network.', 'mosmcp-abilities' )
				: __( 'Refused: that address is on the Wordfence allowlist. Remove it from the allowlist under Wordfence > All Options first if it really should be blocked.', 'mosmcp-abilities' );
		}

		if ( 'treatAsOtherCrawlers' !== \wfConfig::get( 'neverBlockBG' ) && self::is_google_crawler( $ip ) ) {
			return __( 'Refused: that address is a verified Google crawler, and Wordfence is set never to block Google. Blocking it would remove the site from search results.', 'mosmcp-abilities' );
		}

		return null;
	}

	/**
	 * Whether an address is a Google crawler, by Wordfence's published Google
	 * ranges or a reverse-DNS check. Wordfence's own isVerifiedGoogleCrawler()
	 * also asks Wordfence's servers and treats an undetermined answer as
	 * verified, which would refuse every address; anything undetermined here
	 * counts as not a crawler.
	 *
	 * @param string $ip Validated IP.
	 * @return bool
	 */
	private static function is_google_crawler( $ip ) {
		try {
			$presets = (array) \wfUtils::whitelistPresets();
			if ( isset( $presets['google']['r'] ) ) {
				foreach ( (array) $presets['google']['r'] as $range ) {
					if ( \wfUtils::subnetContainsIP( $range, $ip ) ) {
						return true;
					}
				}
			}

			return class_exists( 'wfCrawl' ) && (bool) \wfCrawl::verifyCrawlerPTR( \wordfence::getLog()->getGooglePattern(), $ip );
		} catch ( \Throwable $e ) {
			Wordfence_Support::log_exception( 'Google crawler check', $e );
			return false;
		}
	}

	/**
	 * Country blocks covering the address's country. Empty without Wordfence
	 * Premium, which is the only edition that enforces them.
	 *
	 * @param string $ip Validated IP.
	 * @return array<int, array<string, mixed>>
	 */
	private static function country_blocks_covering( $ip ) {
		$matches = array();
		if ( ! self::country_blocks_enforced() ) {
			return $matches;
		}
		$blocks = \wfBlock::countryBlocks( true );
		if ( empty( $blocks ) ) {
			return $matches;
		}

		try {
			$country = strtoupper( (string) \wfUtils::IP2Country( $ip ) );
		} catch ( \Throwable $e ) {
			Wordfence_Support::log_exception( 'country lookup', $e );
			$country = '';
		}
		if ( '' === $country ) {
			return $matches;
		}

		foreach ( $blocks as $block ) {
			$params = (array) $block->parameters;
			if ( isset( $params['countries'] ) && in_array( $country, array_map( 'strtoupper', (array) $params['countries'] ), true ) ) {
				$matches[] = self::describe_block( $block );
			}
		}

		return $matches;
	}

	/**
	 * Every unexpired IP block on an address (manual, automatic, rate limit), as
	 * Wordfence would enforce them.
	 *
	 * @param string $ip Validated IP.
	 * @return \wfBlock[]
	 */
	private static function active_ip_blocks( $ip ) {
		global $wpdb;

		$ip_hex = Wordfence_Support::ip_hex( $ip );
		if ( '' === $ip_hex ) {
			return array();
		}

		$table        = \wfBlock::blocksTable();
		$types        = array_map( 'intval', self::IP_BLOCK_TYPES );
		$placeholders = implode( ', ', array_fill( 0, count( $types ), '%d' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Wordfence-owned table; all values prepared.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM `{$table}` WHERE type IN ({$placeholders}) AND (expiration = 0 OR expiration > UNIX_TIMESTAMP()) AND IP = UNHEX(%s) ORDER BY blockedTime DESC, id DESC LIMIT 50", array_merge( $types, array( $ip_hex ) ) ) );
		// phpcs:enable

		$blocks = array();
		foreach ( (array) $ids as $id ) {
			$blocks[] = new \wfBlock( (int) $id );
		}

		return $blocks;
	}

	/**
	 * The first block that lasts at least as long as a requested duration.
	 *
	 * @param \wfBlock[] $blocks   Active blocks on the address.
	 * @param int        $duration Requested duration in seconds; 0 means permanent.
	 * @return \wfBlock|null
	 */
	private static function outlasting_block( array $blocks, $duration ) {
		$requested_end = \wfBlock::DURATION_FOREVER === $duration ? 0 : time() + (int) $duration;

		foreach ( $blocks as $block ) {
			$end = (int) $block->expiration;
			if ( 0 === $end || ( 0 !== $requested_end && $end >= $requested_end ) ) {
				return $block;
			}
		}

		return null;
	}

	/**
	 * Refuses Wordfence's range/country placeholder addresses.
	 *
	 * @param string $ip Validated IP.
	 * @return WP_Error|null
	 */
	private static function marker_refusal( $ip ) {
		if ( ! in_array( $ip, self::MARKER_IPS, true ) ) {
			return null;
		}

		return Wordfence_Support::error(
			'reserved_marker_ip',
			__( 'Refused: Wordfence stores every range block under 192.0.2.2 and the country block under 192.0.2.1, so blocking or unblocking these addresses would change those blocks instead. They are documentation addresses that no real visitor uses. Manage range and country blocks under Wordfence > Firewall > Blocking.', 'mosmcp-abilities' ),
			Site_Support::CAUSE_INVALID_INPUT,
			false,
			array( 'ip' => $ip )
		);
	}

	/**
	 * Whether Wordfence enforces IP, range and country blocks at all. They are
	 * only checked while "Enable Rate Limiting and Advanced Blocking" is on.
	 *
	 * @return bool
	 */
	private static function blocks_enforced() {
		return (bool) \wfConfig::get( 'firewallEnabled', 1 );
	}

	/**
	 * Whether Wordfence enforces country blocks: only with Premium. After a
	 * Premium licence lapses the rows stay but are no longer checked.
	 *
	 * @return bool
	 */
	private static function country_blocks_enforced() {
		return (bool) \wfConfig::get( 'isPaid' );
	}

	/**
	 * Note for replies about an address when country blocks exist but are not
	 * enforced.
	 *
	 * @return string|null
	 */
	private static function country_enforcement_note() {
		if ( self::country_blocks_enforced() || ! \wfBlock::hasCountryBlock() ) {
			return null;
		}

		return __( 'The site has country blocks, but Wordfence only enforces them with a Premium licence, which this site does not have, so they are not checked here.', 'mosmcp-abilities' );
	}

	/**
	 * Note for replies that show or create blocks while they are not enforced.
	 *
	 * @return string|null
	 */
	private static function enforcement_note() {
		if ( self::blocks_enforced() ) {
			return null;
		}

		return __( 'Wordfence\'s "Enable Rate Limiting and Advanced Blocking" option is off, so no IP, range or country block is enforced: blocked addresses can still reach the site. Turn it on under Wordfence > Firewall > All Firewall Options > Rate Limiting.', 'mosmcp-abilities' );
	}

	/**
	 * Whether an allowlist entry covers an unusually large address space.
	 *
	 * @param string $value Entry as stored.
	 * @return bool
	 */
	private static function is_broad_range( $value ) {
		if ( preg_match( '#^([0-9a-fA-F:.]+)/(\d{1,3})$#', $value, $m ) ) {
			$bits = (int) $m[2];
			return false !== strpos( $m[1], ':' ) ? $bits < 48 : $bits < 24;
		}

		if ( preg_match( '#^(\d{1,3}(?:\.\d{1,3}){3})\s*-\s*(\d{1,3}(?:\.\d{1,3}){3})$#', $value, $m ) ) {
			$from = ip2long( $m[1] );
			$to   = ip2long( $m[2] );
			return false !== $from && false !== $to && abs( $to - $from ) > 255;
		}

		if ( preg_match( '#\[\d+-\d+\].*\[\d+-\d+\]#', $value ) ) {
			return true;
		}

		return false;
	}
}
