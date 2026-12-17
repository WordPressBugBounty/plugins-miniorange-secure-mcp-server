<?php
/**
 * Shared helpers for the Wordfence ability pack.
 *
 * Everything here exists so that the providers never hand a caller something it
 * should not see (absolute server paths, raw serialized data, query strings that
 * may carry tokens) and never act on an address that would lock out the person
 * driving the conversation or the server itself.
 *
 * @package Mosmcp_Abilities_Library
 */

namespace MoSMCP\Abilities\Packs\Wordfence;

use MoSMCP\Abilities\Config;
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
 * Class Wordfence_Support
 */
class Wordfence_Support {

	/**
	 * Longest free-text value (user agent, message, username) returned per field.
	 */
	const MAX_TEXT = 300;

	/**
	 * Whether every Wordfence class this pack calls is loaded.
	 *
	 * @return bool
	 */
	public static function core_loaded() {
		foreach ( array( 'wordfence', 'wfConfig', 'wfBlock', 'wfIssues', 'wfScanner', 'wfScanEngine', 'wfUtils', 'wfDB' ) as $class ) {
			if ( ! class_exists( $class ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The extra permission gate ANDed after manage_options.
	 *
	 * On multisite Wordfence is a network-level plugin, its blocks and scans cover
	 * every site, so only a network administrator may drive it.
	 *
	 * @return callable
	 */
	public static function network_gate() {
		return Integration_Helpers::network_gate();
	}

	/**
	 * Builds the model-facing error shape shared by the library.
	 *
	 * @param string               $code      Machine-readable code (without prefix).
	 * @param string               $message   Human-readable message.
	 * @param string               $cause     One of Site_Support::CAUSE_*.
	 * @param bool                 $retryable Whether the same call could later succeed.
	 * @param array<string, mixed> $extra     Additional payload.
	 * @return WP_Error
	 */
	public static function error( $code, $message, $cause, $retryable = false, array $extra = array() ) {
		return Site_Support::error( 'mosmcp_wordfence_' . $code, $message, $cause, $retryable, $extra );
	}

	/**
	 * Refuses a reversible change that was not explicitly confirmed.
	 *
	 * Site_Support::require_confirm() words its refusal as "cannot be undone",
	 * which is untrue for a scan, an ignore or a temporary block; this variant
	 * states the effect without overstating it.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @param string               $what  What the change does.
	 * @return WP_Error|null
	 */
	public static function require_confirm( array $input, $what ) {
		return Integration_Helpers::require_confirm( $input, $what, 'mosmcp_wordfence_confirmation_required' );
	}

	/**
	 * Refuses a call when Wordfence's classes are not loaded in this request.
	 *
	 * @return WP_Error|null
	 */
	public static function unavailable() {
		if ( self::core_loaded() ) {
			return null;
		}

		return self::error(
			'unavailable',
			__( 'Wordfence is active but its components did not load in this request, so nothing could be read or changed. Check Wordfence from its own dashboard in wp-admin.', 'mosmcp-abilities' ),
			Site_Support::CAUSE_HOST_ENVIRONMENT
		);
	}

	/**
	 * Wraps a Wordfence call so a thrown exception becomes a structured error.
	 *
	 * @param callable $callback Work to run.
	 * @return mixed|WP_Error
	 */
	public static function guarded( callable $callback ) {
		$unavailable = self::unavailable();
		if ( $unavailable instanceof WP_Error ) {
			return $unavailable;
		}

		try {
			return call_user_func( $callback );
		} catch ( \Throwable $e ) {
			return self::error(
				'internal',
				sprintf(
					/* translators: %s: the error Wordfence reported. */
					__( 'Wordfence reported an error: %s', 'mosmcp-abilities' ),
					self::clean_text( $e->getMessage() )
				),
				Site_Support::CAUSE_HOST_ENVIRONMENT,
				true
			);
		}
	}

	/**
	 * Logs a Wordfence exception that was handled without failing the
	 * request. Only writes when WP_DEBUG is on, so production logs stay quiet.
	 *
	 * @param string     $context What was being read.
	 * @param \Throwable $e       The caught exception.
	 * @return void
	 */
	public static function log_exception( $context, \Throwable $e ) {
		if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
			return;
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug-only diagnostics.
		error_log( sprintf( 'Wordfence %s error: %s', $context, $e->getMessage() ) );
	}

	/**
	 * Normalizes and validates a single IP address.
	 *
	 * IPv4-mapped IPv6 (::ffff:a.b.c.d) becomes plain IPv4: Wordfence stores both
	 * forms as the same address, so the self-protection checks must compare them
	 * as one, and people recognise the IPv4 form as their own.
	 *
	 * @param mixed $raw Candidate address.
	 * @return string Canonical address, or empty when invalid.
	 */
	public static function normalize_ip( $raw ) {
		$raw = is_string( $raw ) ? trim( $raw ) : '';
		if ( '' === $raw || false === filter_var( $raw, FILTER_VALIDATE_IP ) ) {
			return '';
		}

		$packed = inet_pton( $raw );
		if ( false === $packed ) {
			return '';
		}

		if ( 16 === strlen( $packed ) && 0 === strpos( $packed, str_repeat( "\x00", 10 ) . "\xff\xff" ) ) {
			$packed = substr( $packed, 12 );
		}

		return (string) inet_ntop( $packed );
	}

	/**
	 * Extra addresses that must never be blocked, such as the outgoing IPs of
	 * an MCP gateway or AI connector, which never log in through wp-login.
	 * Empty unless the host plugin or the site adds addresses to the filter.
	 *
	 * @return string[] Normalized addresses.
	 */
	public static function protected_ips() {
		/**
		 * Filters extra IP addresses the Wordfence abilities refuse to block.
		 *
		 * @param string[] $ips Single IPv4 or IPv6 addresses.
		 */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Prefixed via Config::prefix(); the library's prefix is host-configurable and cannot be a literal.
		$ips = apply_filters( Config::prefix() . '_wordfence_protected_ips', array() );

		return array_values( array_filter( array_map( array( __CLASS__, 'normalize_ip' ), (array) $ips ) ) );
	}

	/**
	 * A login-form username, with email addresses masked: people who sign in
	 * with their email would otherwise have it returned.
	 *
	 * @param mixed $username Username as typed.
	 * @return string
	 */
	public static function clean_username( $username ) {
		// Mask before the cut, so a long address is never cut before its domain and left unmasked.
		return self::clean_text( Output_Sanitizer::mask_emails( is_scalar( $username ) ? (string) $username : '' ), 100, false );
	}

	/**
	 * The error returned for an IP address that cannot be used.
	 *
	 * @return WP_Error
	 */
	public static function invalid_ip_error() {
		return self::error(
			'invalid_ip',
			__( 'That is not a valid IPv4 or IPv6 address. Send a single address such as 203.0.113.7; ranges are not accepted here.', 'mosmcp-abilities' ),
			Site_Support::CAUSE_INVALID_INPUT
		);
	}

	/**
	 * Reads and validates the required "ip" input.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return string|WP_Error
	 */
	public static function require_ip( array $input ) {
		$ip = self::normalize_ip( isset( $input['ip'] ) ? $input['ip'] : '' );

		if ( '' === $ip ) {
			return self::invalid_ip_error();
		}

		return $ip;
	}

	/**
	 * Converts a binary IP column value to text.
	 *
	 * @param mixed $binary Packed address from a Wordfence table.
	 * @return string
	 */
	public static function ip_from_binary( $binary ) {
		if ( ! is_string( $binary ) || '' === $binary ) {
			return '';
		}

		return (string) \wfUtils::inet_ntop( $binary );
	}

	/**
	 * Hex digits of an address in Wordfence's binary IP column format, for use
	 * as a prepared placeholder: `IP = UNHEX(%s)`. The column is binary, so the
	 * value is passed as hex (raw bytes would be rejected by wpdb's charset
	 * check). Returns an empty string when the address cannot be packed, so
	 * callers must check for '' before querying.
	 *
	 * @param string $ip Validated address.
	 * @return string Lowercase hex digits, or empty.
	 */
	public static function ip_hex( $ip ) {
		$packed = \wfUtils::inet_pton( (string) $ip );
		if ( ! is_string( $packed ) || '' === $packed ) {
			return '';
		}

		return bin2hex( $packed );
	}

	/**
	 * Formats a Unix timestamp as ISO 8601 in the site's timezone.
	 *
	 * @param mixed $timestamp Unix timestamp (int or float).
	 * @return string Empty for 0 / unset.
	 */
	public static function time_iso( $timestamp ) {
		return Output_Sanitizer::time_iso( $timestamp );
	}

	/**
	 * Strips server filesystem paths from a string.
	 *
	 * @param string $text Text that may contain paths.
	 * @return string
	 */
	public static function strip_paths( $text ) {
		return Output_Sanitizer::strip_paths( $text );
	}

	/**
	 * Plain, path-free, length-capped text.
	 *
	 * @param mixed $text        Raw text (may contain HTML).
	 * @param int   $limit       Maximum characters.
	 * @param bool  $strip_paths Whether to remove server paths (off for URL paths, which are public).
	 * @return string
	 */
	public static function clean_text( $text, $limit = self::MAX_TEXT, $strip_paths = true ) {
		return Output_Sanitizer::clean_text( $text, $limit, $strip_paths );
	}

	/**
	 * Path portion of a request URL, without query string or fragment (which
	 * routinely carry nonces, reset keys and session tokens).
	 *
	 * @param mixed $url Raw URL.
	 * @return string
	 */
	public static function url_path( $url ) {
		$url = is_string( $url ) ? $url : '';
		if ( '' === $url ) {
			return '';
		}

		$path = wp_parse_url( $url, PHP_URL_PATH );

		return self::clean_text( is_string( $path ) && '' !== $path ? $path : '/', 500, false );
	}

	/**
	 * Host of a URL only.
	 *
	 * @param mixed $url Raw URL.
	 * @return string
	 */
	public static function url_host( $url ) {
		$host = is_string( $url ) && '' !== $url ? wp_parse_url( $url, PHP_URL_HOST ) : '';

		return is_string( $host ) ? strtolower( sanitize_text_field( $host ) ) : '';
	}

	/**
	 * Wordfence severity number to a word.
	 *
	 * @param int $severity Severity 0-100.
	 * @return string
	 */
	public static function severity_label( $severity ) {
		$severity = (int) $severity;

		if ( $severity >= 100 ) {
			return 'critical';
		}
		if ( $severity >= 75 ) {
			return 'high';
		}
		if ( $severity >= 50 ) {
			return 'medium';
		}
		if ( $severity >= 25 ) {
			return 'low';
		}

		return 'info';
	}

	/**
	 * Issue status code to a word.
	 *
	 * @param string $status Wordfence status (new, ignoreP, ignoreC).
	 * @return string
	 */
	public static function status_label( $status ) {
		switch ( (string) $status ) {
			case 'ignoreP':
				return 'ignored_permanently';
			case 'ignoreC':
				return 'ignored_until_changed';
			default:
				return 'open';
		}
	}

	/**
	 * Safely decodes Wordfence's serialized issue payload.
	 *
	 * Objects are never instantiated: allowed_classes false turns any object in
	 * the payload into an inert __PHP_Incomplete_Class.
	 *
	 * @param mixed $raw Serialized string.
	 * @return array<string, mixed>
	 */
	public static function decode_issue_data( $raw ) {
		if ( ! is_string( $raw ) || '' === $raw ) {
			return array();
		}

		$data = @unserialize( $raw, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize,WordPress.PHP.NoSilencedErrors.Discouraged -- Wordfence stores issue data serialized; objects are disabled.

		return is_array( $data ) ? $data : array();
	}

	/**
	 * Fetches issue rows from Wordfence's issues table.
	 *
	 * Read directly rather than through wfIssues::getIssues(): that hydrator
	 * mints download tokens for file issues and stats files on disk, none of
	 * which a caller needs and some of which must not leave the server.
	 *
	 * @param string[] $statuses Statuses to include.
	 * @param int      $limit    Maximum rows.
	 * @param int      $offset   Offset.
	 * @param string   $type     Optional issue type filter.
	 * @param int      $min_sev  Minimum severity.
	 * @return array<int, array<string, mixed>>
	 */
	public static function fetch_issue_rows( array $statuses, $limit, $offset = 0, $type = '', $min_sev = 0 ) {
		global $wpdb;

		if ( empty( $statuses ) ) {
			return array();
		}

		$table        = \wfDB::networkTable( 'wfIssues' );
		$placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		$args         = $statuses;
		$where        = "status IN ({$placeholders}) AND severity >= %d";
		$args[]       = (int) $min_sev;

		if ( '' !== $type ) {
			$where .= ' AND type = %s';
			$args[] = $type;
		}

		$args[] = (int) $limit;
		$args[] = (int) $offset;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Wordfence-owned table; name from wfDB, placeholders are in $where, values prepared.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, time, lastUpdated, status, type, severity, shortMsg, longMsg, data FROM `{$table}` WHERE {$where} ORDER BY severity DESC, time DESC, id DESC LIMIT %d OFFSET %d", $args ), ARRAY_A );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Counts issues by status, optionally filtered.
	 *
	 * @param string[] $statuses Statuses to include.
	 * @param string   $type     Optional type filter.
	 * @param int      $min_sev  Minimum severity.
	 * @return int
	 */
	public static function count_issues( array $statuses, $type = '', $min_sev = 0 ) {
		global $wpdb;

		if ( empty( $statuses ) ) {
			return 0;
		}

		$table        = \wfDB::networkTable( 'wfIssues' );
		$placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		$args         = $statuses;
		$where        = "status IN ({$placeholders}) AND severity >= %d";
		$args[]       = (int) $min_sev;

		if ( '' !== $type ) {
			$where .= ' AND type = %s';
			$args[] = $type;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Wordfence-owned table; name from wfDB, values prepared.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE {$where}", $args ) );
	}

	/**
	 * Fetches one issue row by ID.
	 *
	 * @param int $id Issue ID.
	 * @return array<string, mixed>|null
	 */
	public static function fetch_issue( $id ) {
		global $wpdb;

		$table = \wfDB::networkTable( 'wfIssues' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Wordfence-owned table; name from wfDB.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, time, lastUpdated, status, type, severity, shortMsg, longMsg, data FROM `{$table}` WHERE id = %d", (int) $id ), ARRAY_A );

		return is_array( $row ) ? $row : null;
	}

	/**
	 * The compact, safe shape of one issue for list output.
	 *
	 * @param array<string, mixed> $row Raw row.
	 * @return array<string, mixed>
	 */
	public static function describe_issue( array $row ) {
		$data = self::decode_issue_data( isset( $row['data'] ) ? $row['data'] : '' );

		return array(
			'id'           => (int) $row['id'],
			'type'         => (string) $row['type'],
			'severity'     => self::severity_label( $row['severity'] ),
			'status'       => self::status_label( $row['status'] ),
			'summary'      => self::clean_text( $row['shortMsg'] ),
			'file'         => isset( $data['file'] ) && is_string( $data['file'] ) ? self::clean_text( $data['file'], 500 ) : '',
			'detected_at'  => self::time_iso( $row['time'] ),
			'last_updated' => self::time_iso( $row['lastUpdated'] ),
		);
	}
}
