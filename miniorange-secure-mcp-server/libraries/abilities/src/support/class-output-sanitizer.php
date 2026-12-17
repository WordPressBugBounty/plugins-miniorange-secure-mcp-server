<?php
/**
 * Shared sanitizing for text that integration packs return to a caller.
 *
 * Plugin logs, scan messages and stored records routinely carry absolute server
 * paths, credentials and HTML. What an ability returns goes to a language model
 * and from there into a transcript, so it is cleaned here, in one place, rather
 * than being left to each caller.
 *
 * @package Mosmcp_Abilities_Library
 */

namespace MoSMCP\Abilities\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Output_Sanitizer
 */
class Output_Sanitizer {

	/**
	 * Default longest value returned per field.
	 */
	const MAX_TEXT = 300;

	/**
	 * Patterns whose values are masked. Each captures three groups (name,
	 * separator, value); the replacement keeps only the first two and masks the
	 * value, so one replacement string serves all of them.
	 *
	 * Names may carry a prefix or suffix (secret_key, secretkey, AWSAccessKeyId,
	 * updraft_encryptionphrase), but the keyword must end the word, so "passed"
	 * or "tokens" are left alone. Nonces are not masked: they are not secrets,
	 * and masking them hides job IDs. A name ending in "auth" (auth, basic_auth,
	 * x-auth, WP_AUTH) is masked only when a ':' or '=' follows it directly, so
	 * ordinary log words such as "auth failed" are left alone.
	 * "Bearer"/"Basic" after a separator stays with the separator so the token
	 * itself is what gets masked.
	 *
	 * @var string[]
	 */
	const SECRET_PATTERNS = array(
		'/\b([a-z0-9_\-]*?(?:password|passwd|passphrase|encryptionphrase|pass|pwd))(?![a-z0-9])([\'"\s:=>\]]+)([^\s,;\'")]{3,})/i',
		'/\b([a-z0-9_\-]*?(?:secret|api[_\-]?key|token|private[_\-]?key|access[_\-]?key|auth[_\-]?key|auth[_\-]?token|authorization|bearer|salt)(?:[_\-]?(?:key|id|token|value))?)(?![a-z0-9])([\'"\s:=>\]]+(?:(?:bearer|basic)\s+)?)([^\s,;\'")]{6,})/i',
		'/\b([a-z0-9_\-]*?auth)(?=[\'"]?\s*[:=])([\'"\s:=>\]]+(?:(?:bearer|basic)\s+)?)([^\s,;\'")]{3,})/i',
		'/(DB_PASSWORD|AUTH_KEY|SECURE_AUTH_KEY|LOGGED_IN_KEY|NONCE_KEY|AUTH_SALT|SECURE_AUTH_SALT|LOGGED_IN_SALT|NONCE_SALT)([\'"\s:=>,\]]+)([^\s,;\'")]+)/i',
	);

	/**
	 * Formats a Unix timestamp as ISO 8601 in the site's timezone.
	 *
	 * @param mixed $timestamp Unix timestamp (int or float).
	 * @return string Empty for 0 / unset.
	 */
	public static function time_iso( $timestamp ) {
		$timestamp = (int) $timestamp;
		if ( $timestamp <= 0 ) {
			return '';
		}

		return (string) wp_date( 'c', $timestamp );
	}

	/**
	 * Strips server filesystem paths from a string.
	 *
	 * Paths under the site root become site-relative; any other absolute path is
	 * reduced to its last segment. URLs are left alone (the leading slashes of a
	 * URL path are preceded by a host or a colon, which the pattern excludes).
	 *
	 * @param string $text Text that may contain paths.
	 * @return string
	 */
	public static function strip_paths( $text ) {
		$text  = (string) $text;
		$roots = array();

		foreach ( array( ABSPATH, realpath( ABSPATH ) ) as $root ) {
			if ( ! is_string( $root ) || '' === $root ) {
				continue;
			}
			$roots[] = trailingslashit( wp_normalize_path( $root ) );
			$roots[] = trailingslashit( $root );
		}

		$roots = array_unique( $roots );
		usort(
			$roots,
			static function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);

		$text = str_replace( $roots, '', $text );

		// Anything still absolute: keep only the file name.
		$text = (string) preg_replace( '#(?<![\w:/.])/(?:[\w.\-@~]+/)+#', '', $text );
		$text = (string) preg_replace( '#\b[A-Za-z]:\\\\(?:[^\\\\\s]+\\\\)+#', '', $text );

		return $text;
	}

	/**
	 * Masks values that look like passwords, keys or tokens.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function mask_secrets( $text ) {
		return (string) preg_replace( self::SECRET_PATTERNS, '$1$2[masked]', (string) $text );
	}

	/**
	 * Masks email addresses, keeping only the domain.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function mask_emails( $text ) {
		return (string) preg_replace( '/[A-Za-z0-9._%+\-]+@([A-Za-z0-9.\-]+\.[A-Za-z]{2,})/', '[email]@$1', (string) $text );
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
		$text = is_scalar( $text ) ? (string) $text : '';
		$text = wp_check_invalid_utf8( $text, true );
		$text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES, 'UTF-8' );
		if ( $strip_paths ) {
			$text = self::strip_paths( $text );
		}
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );

		return self::truncate( $text, $limit );
	}

	/**
	 * Cleans one line of a plugin log: paths stripped, secrets and emails masked.
	 *
	 * @param string $line  Raw log line.
	 * @param int    $limit Maximum characters.
	 * @return string
	 */
	public static function clean_log_line( $line, $limit = 1000 ) {
		$line = wp_check_invalid_utf8( (string) $line, true );
		$line = self::strip_paths( $line );
		$line = self::mask_secrets( $line );
		$line = self::mask_emails( $line );
		$line = rtrim( (string) preg_replace( '/[\x00-\x08\x0B-\x1F\x7F]/', '', $line ) );

		return self::truncate( $line, $limit );
	}

	/**
	 * Truncates to a character limit.
	 *
	 * @param string $text  Text.
	 * @param int    $limit Maximum characters.
	 * @return string
	 */
	private static function truncate( $text, $limit ) {
		$limit = max( 1, (int) $limit );

		if ( function_exists( 'mb_substr' ) ) {
			return mb_strlen( $text ) > $limit ? mb_substr( $text, 0, $limit - 1 ) . '…' : $text;
		}

		return strlen( $text ) > $limit ? substr( $text, 0, $limit - 1 ) . '…' : $text;
	}
}
