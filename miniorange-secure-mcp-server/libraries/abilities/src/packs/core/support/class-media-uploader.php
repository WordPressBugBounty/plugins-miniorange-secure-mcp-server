<?php
/**
 * Adding files to the media library, from a URL or from supplied bytes.
 *
 * Uploading is the one place in this library where a caller can make the server
 * reach out to an address of their choosing, and where a file of their choosing
 * lands on disk. Both are worth treating carefully, so three things are enforced
 * rather than assumed.
 *
 * 1. Where the server may connect. WordPress's own wp_http_validate_url() already
 *    refuses non-http schemes, credentials in the URL, odd ports and the private
 *    IPv4 and IPv6 ranges. It does not refuse 169.254.0.0/16 — which is where
 *    every major cloud serves instance metadata, including IAM credentials — nor
 *    the metadata hostnames, nor a hex-encoded address such as 0x7f000001. Those
 *    gaps are closed here, verified against the running WordPress rather than
 *    assumed.
 *
 * 2. What the file actually is. The declared type and the extension are both
 *    caller-controlled, so neither decides anything: wp_check_filetype_and_ext()
 *    inspects the contents, and the result must be a type the site permits. A PHP
 *    script named innocent.jpg fails this, which is the point.
 *
 * 3. How much of it there is. The response is capped while downloading rather than
 *    after, so an endpoint that streams indefinitely cannot fill the disk.
 *
 * @package Mosmcp_Abilities_Library
 */

namespace MoSMCP\Abilities\Packs\Core\Support;

use MoSMCP\Abilities\Support\Html_Policy;
use WP_Error;
use WP_Http;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * This library authors every translatable string under its own fixed text domain
 * ('mosmcp-abilities'). The host plugin remaps them to its own text domain at
 * runtime via Abilities_Library::init(). The domain therefore intentionally will
 * not match any host plugin's slug, so the text-domain-mismatch check is disabled
 * for this file (the library's phpcs.xml.dist allows the domain on the CLI; this
 * directive covers IDE and Plugin Check runs that don't load that ruleset).
 */
// phpcs:disable WordPress.WP.I18n.TextDomainMismatch

/**
 * Class Media_Uploader
 */
class Media_Uploader {

	/**
	 * Seconds to wait for the remote file.
	 *
	 * @var int
	 */
	const FETCH_TIMEOUT = 20;

	/**
	 * Redirects followed before giving up.
	 *
	 * Kept low: a legitimate image URL redirects once or twice, and every hop is
	 * another address the caller did not necessarily name.
	 *
	 * @var int
	 */
	const MAX_REDIRECTS = 3;

	/**
	 * Ports a fetch may use.
	 *
	 * WordPress also permits 8080, which is a common place for internal services to
	 * listen. A public image served on 8080 is rare enough that refusing it costs
	 * little next to what it protects.
	 *
	 * @var int[]
	 */
	const ALLOWED_PORTS = array( 80, 443 );

	/**
	 * Hostnames that serve cloud instance metadata.
	 *
	 * Blocked by name as well as by resolved address, because the address check
	 * depends on resolution succeeding the same way twice.
	 *
	 * @var string[]
	 */
	const BLOCKED_HOSTS = array(
		'metadata.google.internal',
		'metadata.goog',
		'metadata',
		'instance-data',
		'169.254.169.254',
	);

	/**
	 * IPv4 ranges the server may not be pointed at, as [network, prefix length].
	 *
	 * WordPress covers most of these already; 169.254.0.0/16 and the carrier and
	 * benchmarking ranges are the additions that matter.
	 *
	 * @var array<int, array{0:string,1:int}>
	 */
	const BLOCKED_V4 = array(
		array( '0.0.0.0', 8 ),        // "this host".
		array( '10.0.0.0', 8 ),       // Private.
		array( '100.64.0.0', 10 ),    // Carrier-grade NAT.
		array( '127.0.0.0', 8 ),      // Loopback.
		array( '169.254.0.0', 16 ),   // Link-local: cloud instance metadata.
		array( '172.16.0.0', 12 ),    // Private.
		array( '192.0.0.0', 24 ),     // IETF protocol assignments.
		array( '192.168.0.0', 16 ),   // Private.
		array( '198.18.0.0', 15 ),    // Benchmarking.
		array( '224.0.0.0', 4 ),      // Multicast.
		array( '240.0.0.0', 4 ),      // Reserved.
	);

	/**
	 * Loads the upload helpers WordPress only includes for admin requests.
	 *
	 * WordPress's wp_tempnam(), wp_handle_sideload() and wp_generate_attachment_metadata()
	 * live under wp-admin/includes and are absent during a REST request, which is
	 * how every call here arrives. Loading them first is what makes these abilities
	 * work over the API rather than only under WP-CLI, where they happen to already
	 * be present.
	 *
	 * @return void
	 */
	private static function load_upload_helpers() {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
	}

	/**
	 * Adds a file to the media library from a URL.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @param string[]|null        $types MIME types taken in place of every type the site accepts, from a
	 *                                    caller that has itself decided this account may add them (as a
	 *                                    theme's own form does for its members), so upload_files is not
	 *                                    required. Null to require upload_files.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function from_url( array $input, $types = null ) {
		self::load_upload_helpers();

		if ( null === $types ) {
			$gate = self::check_upload_permission();
			if ( $gate instanceof WP_Error ) {
				return $gate;
			}
		}

		// Before anything is fetched, so a refused description never leaves a download behind.
		$described = self::apply_description_rule( $input );
		if ( $described instanceof WP_Error ) {
			return $described;
		}
		$input = $described['input'];

		$url = isset( $input['url'] ) ? trim( (string) $input['url'] ) : '';
		if ( '' === $url ) {
			return new WP_Error( 'missing_url', __( 'Provide the URL of the file to add.', 'mosmcp-abilities' ) );
		}

		$pin_ip = self::validate_fetch_url( $url );
		if ( $pin_ip instanceof WP_Error ) {
			return $pin_ip;
		}

		$fetched = self::fetch_to_temp( $url, $pin_ip );
		if ( $fetched instanceof WP_Error ) {
			return $fetched;
		}

		$filename = isset( $input['filename'] ) && '' !== trim( (string) $input['filename'] )
			? (string) $input['filename']
			: self::filename_from_url( $url );

		return self::sideload( $fetched['path'], $filename, $input, array_merge( $described['warnings'], $fetched['warnings'] ), $types );
	}

	/**
	 * Adds a file to the media library from base64 content.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @param string[]|null        $types As for from_url().
	 * @return array<string, mixed>|WP_Error
	 */
	public static function from_content( array $input, $types = null ) {
		self::load_upload_helpers();

		if ( null === $types ) {
			$gate = self::check_upload_permission();
			if ( $gate instanceof WP_Error ) {
				return $gate;
			}
		}

		// Before the file is decoded and written, so a refused description leaves nothing behind.
		$described = self::apply_description_rule( $input );
		if ( $described instanceof WP_Error ) {
			return $described;
		}
		$input = $described['input'];

		$filename = isset( $input['filename'] ) ? trim( (string) $input['filename'] ) : '';
		if ( '' === $filename ) {
			return new WP_Error(
				'missing_filename',
				__( 'Provide a filename, including its extension, so the file type can be checked.', 'mosmcp-abilities' )
			);
		}

		$encoded = isset( $input['content_base64'] ) ? (string) $input['content_base64'] : '';
		if ( '' === $encoded ) {
			return new WP_Error( 'missing_content', __( 'Provide the file contents as base64.', 'mosmcp-abilities' ) );
		}

		// Strip a data: prefix if one was passed, since callers often include it.
		$encoded = (string) preg_replace( '#^data:[^;]+;base64,#i', '', $encoded );

		$max = self::max_bytes();

		/*
		 * Base64 inflates by roughly a third, so the encoded length gives a cheap
		 * upper bound before allocating the decoded string.
		 */
		if ( strlen( $encoded ) > (int) ceil( $max * 1.4 ) ) {
			return self::too_large_error( (int) ( strlen( $encoded ) * 0.75 ), $max );
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Base64 is the transport encoding for the caller's file; strict mode rejects anything that is not valid base64.
		$bytes = base64_decode( $encoded, true );
		if ( false === $bytes || '' === $bytes ) {
			return new WP_Error(
				'invalid_base64',
				__( 'The content could not be decoded as base64.', 'mosmcp-abilities' )
			);
		}

		if ( strlen( $bytes ) > $max ) {
			return self::too_large_error( strlen( $bytes ), $max );
		}

		$tmp = wp_tempnam( sanitize_file_name( $filename ) );
		if ( ! $tmp ) {
			return new WP_Error( 'temp_file_failed', __( 'A temporary file could not be created for the upload.', 'mosmcp-abilities' ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Writing to a private temp file before wp_handle_sideload() takes over; WP_Filesystem has no temp-file equivalent.
		if ( false === file_put_contents( $tmp, $bytes ) ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'temp_write_failed', __( 'The upload could not be written to a temporary file.', 'mosmcp-abilities' ) );
		}

		return self::sideload( $tmp, $filename, $input, $described['warnings'], $types );
	}

	/**
	 * Checks an upload whose bytes arrive later (mosmcp/media-upload-direct-create), so
	 * whatever can be refused is refused before anything is sent: the account may add
	 * files, the filename's extension is a type this site accepts, a declared size fits,
	 * and the description follows the markup rule. The contents are checked again, as for
	 * every upload, when the file arrives (from_file()).
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array{input: array<string, mixed>, warnings: array<int, array<string, string>>, max_bytes: int}|WP_Error
	 */
	public static function prepare_upload( array $input ) {
		$gate = self::check_upload_permission();
		if ( $gate instanceof WP_Error ) {
			return $gate;
		}

		$filename = isset( $input['filename'] ) ? sanitize_file_name( trim( (string) $input['filename'] ) ) : '';
		if ( '' === $filename ) {
			return new WP_Error(
				'missing_filename',
				__( 'Provide a filename, including its extension, so the file type can be checked.', 'mosmcp-abilities' )
			);
		}

		// By extension only, against the types this site accepts; the bytes decide when they arrive.
		$type = wp_check_filetype( $filename );
		if ( empty( $type['type'] ) ) {
			return new WP_Error(
				'mime_type_not_allowed',
				sprintf(
					/* translators: %s: filename */
					__( 'This site does not accept files like "%s". Give the extension of a type it accepts.', 'mosmcp-abilities' ),
					$filename
				)
			);
		}

		$size = isset( $input['size'] ) ? (int) $input['size'] : 0;
		$fits = self::check_size( $size, self::direct_max_bytes() );
		if ( $fits instanceof WP_Error ) {
			return $fits;
		}

		$described = self::apply_description_rule( $input );
		if ( $described instanceof WP_Error ) {
			return $described;
		}
		$described['input']['filename'] = $filename;

		return array(
			'input'     => $described['input'],
			'warnings'  => $described['warnings'],
			'max_bytes' => self::direct_max_bytes(),
		);
	}

	/**
	 * The largest file a direct upload takes. Below the site's upload limit, also under
	 * half of PHP's memory limit: post_max_size doesn't apply to a PUT body, and the REST
	 * server reads the whole body into memory, so a file the limit allows could otherwise
	 * end in a fatal error instead of a refusal.
	 *
	 * @return int
	 */
	public static function direct_max_bytes() {
		$max    = self::max_bytes();
		$memory = (int) wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		// -1 is no memory limit.
		return $memory > 0 ? min( $max, (int) floor( $memory / 2 ) ) : $max;
	}

	/**
	 * Adds a file already written to a temp file (a direct upload's body) to the media
	 * library, through the same checks as every other upload. Takes over $tmp: it is
	 * stored or deleted whatever happens.
	 *
	 * @param string               $tmp   Temp file holding the bytes, from temp_file().
	 * @param array<string, mixed> $input The fields prepare_upload() returned; filename required.
	 * @return array<string, mixed>|WP_Error As from_url().
	 */
	public static function from_file( $tmp, array $input ) {
		self::load_upload_helpers();

		$gate = self::check_upload_permission();
		if ( $gate instanceof WP_Error ) {
			wp_delete_file( $tmp );
			return $gate;
		}

		$fits = self::check_size( (int) filesize( $tmp ) );
		if ( $fits instanceof WP_Error ) {
			wp_delete_file( $tmp );
			return $fits;
		}

		// Checked when the upload was opened too; again here, as the rule may have changed since.
		$described = self::apply_description_rule( $input );
		if ( $described instanceof WP_Error ) {
			wp_delete_file( $tmp );
			return $described;
		}

		return self::sideload( $tmp, (string) $input['filename'], $described['input'], $described['warnings'] );
	}

	/**
	 * A private temp file to write an upload's bytes into, named after the file.
	 *
	 * @param string $filename The file's name.
	 * @return string|WP_Error Path.
	 */
	public static function temp_file( $filename ) {
		self::load_upload_helpers();
		$tmp = wp_tempnam( sanitize_file_name( (string) $filename ) );
		if ( ! $tmp ) {
			return new WP_Error( 'temp_file_failed', __( 'A temporary file could not be created for the upload.', 'mosmcp-abilities' ) );
		}
		return $tmp;
	}

	/**
	 * Whether a file of this size is within a limit, the site's upload limit by default.
	 *
	 * @param int      $bytes Size in bytes.
	 * @param int|null $max   The limit; null for max_bytes().
	 * @return true|WP_Error
	 */
	public static function check_size( $bytes, $max = null ) {
		$max = null === $max ? self::max_bytes() : (int) $max;
		return (int) $bytes > $max ? self::too_large_error( (int) $bytes, $max ) : true;
	}

	/**
	 * Applies the markup rule to an upload's description before anything is stored.
	 *
	 * The description is the attachment's post content, so it follows the same rule
	 * as any other post content; see Html_Policy.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array{input: array<string, mixed>, warnings: array<int, array<string, string>>}|WP_Error
	 */
	private static function apply_description_rule( array $input ) {
		$warnings = array();

		if ( isset( $input['description'] ) ) {
			$description = Html_Policy::apply( (string) $input['description'], Html_Policy::restriction(), __( 'the description of this media item', 'mosmcp-abilities' ), $warnings );
			if ( is_wp_error( $description ) ) {
				return $description;
			}
			$input['description'] = $description;
		}

		return array(
			'input'    => $input,
			'warnings' => $warnings,
		);
	}

	/* --------------------------------------------------------------- guards */

	/**
	 * Confirms the account may add files at all.
	 *
	 * @return true|WP_Error
	 */
	private static function check_upload_permission() {
		if ( ! current_user_can( 'upload_files' ) ) {
			return new WP_Error(
				'cannot_upload',
				__( 'The connected account is not permitted to add files to the media library. This requires the "upload_files" capability, which Authors and above have by default.', 'mosmcp-abilities' )
			);
		}
		return true;
	}

	/**
	 * Decides whether the server may fetch a URL.
	 *
	 * @param string $url Candidate URL.
	 * @return string|WP_Error Comma-separated validated addresses to pin the connection to
	 *                         (for the own host, its addresses; '' when the host does not
	 *                         resolve), or an error.
	 */
	public static function validate_fetch_url( $url ) {
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) ) {
			return new WP_Error( 'invalid_url', __( 'That is not a complete URL.', 'mosmcp-abilities' ) );
		}

		/*
		 * The scheme is checked before the host, so that file:///etc/passwd — which
		 * has no host at all — is refused for the reason that actually matters
		 * rather than as a malformed URL.
		 */
		if ( ! empty( $parts['scheme'] ) && ! in_array( strtolower( (string) $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
			return new WP_Error(
				'unsupported_scheme',
				sprintf(
					/* translators: %s: the scheme that was supplied */
					__( 'Files can only be fetched over http or https, not "%s".', 'mosmcp-abilities' ),
					(string) $parts['scheme']
				)
			);
		}

		if ( empty( $parts['host'] ) || empty( $parts['scheme'] ) ) {
			return new WP_Error( 'invalid_url', __( 'That is not a complete URL.', 'mosmcp-abilities' ) );
		}

		if ( isset( $parts['port'] ) && ! in_array( (int) $parts['port'], self::ALLOWED_PORTS, true ) ) {
			return new WP_Error(
				'unsupported_port',
				sprintf(
					/* translators: %d: the port that was supplied */
					__( 'Files can only be fetched from the standard web ports, not port %d.', 'mosmcp-abilities' ),
					(int) $parts['port']
				)
			);
		}

		$host = strtolower( trim( (string) $parts['host'], '.[]' ) );

		if ( in_array( $host, self::BLOCKED_HOSTS, true ) ) {
			return self::internal_address_error( $host );
		}

		/*
		 * Anything that is neither a valid address literal nor a plausible public
		 * hostname is refused outright. This is what catches 0x7f000001 and its
		 * relatives: they are not valid IPs as far as filter_var is concerned, so
		 * without this they would fall through to name resolution — and a resolver
		 * that answers NXDOMAIN with a parking address (many ISP and captive-portal
		 * resolvers do) would report them as public. Deciding on the syntax does not
		 * depend on trusting the resolver.
		 */
		if ( ! filter_var( $host, FILTER_VALIDATE_IP ) && ! self::is_plausible_public_hostname( $host ) ) {
			return self::internal_address_error( $host );
		}

		/*
		 * Core's check comes first so its protections apply, then the ranges it does
		 * not cover are checked here. The site's own host is exempt from core's
		 * private-address rule, which is deliberate on its part and reasonable: a
		 * site re-adding a file from its own media URL is a normal thing to do.
		 */
		$home_host = strtolower( (string) wp_parse_url( get_option( 'home' ), PHP_URL_HOST ) );
		$is_own    = ( '' !== $home_host && $host === $home_host );

		if ( ! $is_own && false === wp_http_validate_url( $url ) ) {
			return self::internal_address_error( $host );
		}

		$ips = self::resolve( $host );

		if ( $is_own ) {
			return implode( ',', $ips );
		}

		if ( empty( $ips ) ) {
			return self::internal_address_error( $host );
		}

		foreach ( $ips as $ip ) {
			if ( self::is_blocked_ip( $ip ) ) {
				return self::internal_address_error( $host, $ip );
			}
		}

		// Every resolved address is pinned, so an IPv6-only server still reaches an
		// AAAA record and no address outside this validated set can be connected to.
		return implode( ',', $ips );
	}

	/**
	 * Whether a host could be a public DNS name.
	 *
	 * Two requirements, both of which every real public hostname meets:
	 *
	 * - It contains a dot. A single-label name such as "intranet", "gitlab" or
	 *   "metadata" only means something on the local network, so nothing legitimate
	 *   is lost by refusing it.
	 * - Its last label is a real top-level domain: alphabetic, or an internationalised
	 *   one in its xn-- form. That is what rules out 0x7f000001, 2130706433 and
	 *   0177.0.0.1, none of which are valid IPs to filter_var but all of which many
	 *   resolvers and HTTP clients will happily read as 127.0.0.1.
	 *
	 * @param string $host Lowercased host.
	 * @return bool
	 */
	public static function is_plausible_public_hostname( $host ) {
		$host = (string) $host;

		if ( '' === $host || false === strpos( $host, '.' ) ) {
			return false;
		}

		$labels = explode( '.', $host );
		$tld    = (string) end( $labels );

		foreach ( $labels as $label ) {
			if ( '' === $label || ! preg_match( '/^[a-z0-9_-]+$/', $label ) ) {
				return false;
			}
		}

		if ( 0 === strpos( $tld, 'xn--' ) ) {
			return true;
		}

		return (bool) preg_match( '/^[a-z]{2,}$/', $tld );
	}

	/**
	 * Every address a host is known to resolve to.
	 *
	 * Both resolvers are consulted and the results combined, because they do not
	 * always agree: on a machine whose DNS answers unknown names with a parking
	 * address, dns_get_record() reports that address for "0177.0.0.1" while
	 * gethostbyname() reads the same string as 127.0.0.1. Whichever one an HTTP
	 * client would end up using, taking the union means an internal address in
	 * either answer is enough to refuse the fetch.
	 *
	 * @param string $host Hostname or address literal.
	 * @return string[]
	 */
	private static function resolve( $host ) {
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return array( $host );
		}

		$found = array();

		/*
		 * Silenced deliberately: a host that does not resolve makes dns_get_record()
		 * emit a warning, and that is an ordinary outcome here rather than a fault.
		 * The false return is handled below.
		 */
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A non-resolving host is an expected input, not an error worth surfacing.
		$records = @dns_get_record( $host, DNS_A | DNS_AAAA );
		if ( is_array( $records ) ) {
			foreach ( $records as $record ) {
				if ( ! empty( $record['ip'] ) ) {
					$found[] = (string) $record['ip'];
				}
				if ( ! empty( $record['ipv6'] ) ) {
					$found[] = (string) $record['ipv6'];
				}
			}
		}

		$ip = gethostbyname( $host );
		if ( $ip && $ip !== $host ) {
			$found[] = $ip;
		}

		return array_unique( $found );
	}

	/**
	 * Whether an address is one the server must not be pointed at.
	 *
	 * @param string $ip Address.
	 * @return bool
	 */
	public static function is_blocked_ip( $ip ) {
		$ip = (string) $ip;

		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return self::is_blocked_ipv4( $ip );
		}

		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			// Packed bytes, so every spelling of an address compares the same.
			$packed = inet_pton( $ip );
			if ( false === $packed || 16 !== strlen( $packed ) ) {
				return true;
			}

			if ( self::is_unsupported_transition( $packed ) ) {
				return true;
			}

			// ff00::/8 multicast.
			if ( "\xff" === $packed[0] ) {
				return true;
			}

			/*
			 * An IPv6 address that carries an IPv4 one (::ffff:127.0.0.1 and similar)
			 * connects to that IPv4 address, but on some PHP versions the range flags
			 * below treat it as public, so the IPv4 rules must also pass. Checking here
			 * keeps the result the same on every PHP version.
			 */
			$embedded = self::embedded_ipv4( $packed );
			if ( null !== $embedded && self::is_blocked_ipv4( $embedded ) ) {
				return true;
			}

			/*
			 * Anything not in the global unicast range is either loopback, link-local,
			 * unique-local or otherwise not a public destination. FILTER_FLAG_NO_PRIV_RANGE
			 * and NO_RES_RANGE cover those, so an address that fails them is refused.
			 */
			$public = filter_var(
				$ip,
				FILTER_VALIDATE_IP,
				FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
			);
			return false === $public;
		}

		// Not a recognisable address at all.
		return true;
	}

	/**
	 * Whether an IPv4 address falls in one of the blocked ranges.
	 *
	 * @param string $ip IPv4 address.
	 * @return bool
	 */
	private static function is_blocked_ipv4( $ip ) {
		$long = ip2long( (string) $ip );
		if ( false === $long ) {
			return true;
		}
		foreach ( self::BLOCKED_V4 as $range ) {
			$mask = -1 << ( 32 - $range[1] );
			if ( ( $long & $mask ) === ( ip2long( $range[0] ) & $mask ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a packed IPv6 address is in a transition range refused outright:
	 * ::/96 IPv4-compatible, 2002::/16 6to4, 2001::/32 Teredo, 64:ff9b:1::/48 NAT64.
	 * Deprecated or IPv4-hiding, so safer refused than mapped.
	 *
	 * @param string $packed 16-byte packed IPv6 address.
	 * @return bool
	 */
	private static function is_unsupported_transition( $packed ) {
		return str_repeat( "\0", 12 ) === substr( $packed, 0, 12 )
			|| "\x20\x02" === substr( $packed, 0, 2 )
			|| "\x20\x01\0\0" === substr( $packed, 0, 4 )
			|| "\0\x64\xff\x9b\0\x01" === substr( $packed, 0, 6 );
	}

	/**
	 * The IPv4 address a packed IPv6 address carries in its last 32 bits, if any
	 * (IPv4-mapped ::ffff:0:0/96, SIIT, or well-known NAT64 64:ff9b::/96).
	 *
	 * @param string $packed 16-byte packed IPv6 address.
	 * @return string|null Dotted IPv4 address, or null when none is embedded.
	 */
	private static function embedded_ipv4( $packed ) {
		$prefix = substr( $packed, 0, 12 );
		if ( str_repeat( "\0", 10 ) . "\xff\xff" !== $prefix
			&& str_repeat( "\0", 8 ) . "\xff\xff\0\0" !== $prefix
			&& "\0\x64\xff\x9b" . str_repeat( "\0", 8 ) !== $prefix
		) {
			return null;
		}

		$dotted = inet_ntop( substr( $packed, 12, 4 ) );
		return false === $dotted ? null : $dotted;
	}

	/**
	 * The refusal used for every internal-address case, worded the same way.
	 *
	 * Deliberately does not confirm whether anything is listening there: the caller
	 * learns that the address is off limits, not what the network looks like.
	 *
	 * @param string $host Hostname as supplied.
	 * @param string $ip   Resolved address, when known.
	 * @return WP_Error
	 */
	private static function internal_address_error( $host, $ip = '' ) {
		return new WP_Error(
			'address_not_permitted',
			sprintf(
				/* translators: %s: the host that was supplied */
				__( 'Files cannot be fetched from "%s". Only public web addresses are allowed, so that this site cannot be used to reach services on its own network.', 'mosmcp-abilities' ),
				$host
			),
			'' !== $ip ? array( 'resolved_to' => $ip ) : array()
		);
	}

	/**
	 * The largest upload permitted, respecting the server's own limits.
	 *
	 * @return int
	 */
	public static function max_bytes() {
		$server = (int) wp_max_upload_size();
		return $server > 0 ? $server : 2097152;
	}

	/**
	 * The refusal used when something is over the size limit.
	 *
	 * @param int $actual Size in bytes.
	 * @param int $max    Limit in bytes.
	 * @return WP_Error
	 */
	private static function too_large_error( $actual, $max ) {
		// One decimal for the file, so a file just over the limit never reads "2 MB, above 2 MB".
		return new WP_Error(
			'file_too_large',
			sprintf(
				/* translators: 1: actual size, 2: maximum size */
				__( 'That file is %1$s, above this site\'s %2$s upload limit.', 'mosmcp-abilities' ),
				size_format( max( 0, $actual ), 1 ),
				size_format( $max )
			)
		);
	}

	/* --------------------------------------------------------------- fetch */

	/**
	 * Downloads a URL to a temporary file, bounded by size and time.
	 *
	 * @param string $url    Validated URL.
	 * @param string $pin_ip Comma-separated addresses validate_fetch_url() approved; '' to not pin.
	 * @return array{path:string,warnings:array}|WP_Error
	 */
	private static function fetch_to_temp( $url, $pin_ip = '' ) {
		$max      = self::max_bytes();
		$warnings = array();

		/*
		 * Redirects are followed here, not by the HTTP layer. WordPress validates a
		 * redirect hop only against core's partial IPv4 list (which misses 169.254/16
		 * and 100.64/10 before WP 7.1) and then reconnects by name, so an auto-followed
		 * hop is neither pinned nor fully blocked. Each hop is instead re-run through
		 * validate_fetch_url(), getting the same blocklist and its own pin as the first.
		 */
		$current_url = $url;
		$current_pin = $pin_ip;
		$redirects   = 0;

		while ( true ) {
			/*
			 * HEAD detects a redirect and pre-checks size before any body is transferred.
			 * Not every server answers it, so GET below also follows a redirect.
			 */
			$head = self::request_hop( 'HEAD', $current_url, $current_pin );
			if ( ! is_wp_error( $head ) ) {
				$next = self::redirect_target( $head, $current_url );
				if ( $next instanceof WP_Error ) {
					return $next;
				}
				if ( '' !== $next ) {
					if ( $redirects >= self::MAX_REDIRECTS ) {
						return self::too_many_redirects_error();
					}
					$pin = self::validate_fetch_url( $next );
					if ( $pin instanceof WP_Error ) {
						return $pin;
					}
					$current_url = $next;
					$current_pin = (string) $pin;
					++$redirects;
					continue;
				}

				$declared = (int) wp_remote_retrieve_header( $head, 'content-length' );
				if ( $declared > $max ) {
					return self::too_large_error( $declared, $max );
				}
			}

			$response = self::request_hop( 'GET', $current_url, $current_pin );
			if ( is_wp_error( $response ) ) {
				return new WP_Error(
					'fetch_failed',
					sprintf(
						/* translators: %s: the underlying error */
						__( 'The file could not be downloaded: %s', 'mosmcp-abilities' ),
						$response->get_error_message()
					)
				);
			}

			$next = self::redirect_target( $response, $current_url );
			if ( $next instanceof WP_Error ) {
				return $next;
			}
			if ( '' !== $next ) {
				if ( $redirects >= self::MAX_REDIRECTS ) {
					return self::too_many_redirects_error();
				}
				$pin = self::validate_fetch_url( $next );
				if ( $pin instanceof WP_Error ) {
					return $pin;
				}
				$current_url = $next;
				$current_pin = (string) $pin;
				++$redirects;
				continue;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code < 200 || $code > 299 ) {
				return new WP_Error(
					'fetch_failed',
					sprintf(
						/* translators: %d: HTTP status code */
						__( 'The address returned HTTP %d rather than a file.', 'mosmcp-abilities' ),
						$code
					)
				);
			}

			$body = wp_remote_retrieve_body( $response );
			if ( '' === $body ) {
				return new WP_Error( 'fetch_empty', __( 'The address returned no content.', 'mosmcp-abilities' ) );
			}

			if ( strlen( $body ) > $max ) {
				return self::too_large_error( strlen( $body ), $max );
			}

			$tmp = wp_tempnam( self::filename_from_url( $current_url ) );
			if ( ! $tmp ) {
				return new WP_Error( 'temp_file_failed', __( 'A temporary file could not be created for the download.', 'mosmcp-abilities' ) );
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Writing to a private temp file before wp_handle_sideload() takes over; WP_Filesystem has no temp-file equivalent.
			if ( false === file_put_contents( $tmp, $body ) ) {
				wp_delete_file( $tmp );
				return new WP_Error( 'temp_write_failed', __( 'The download could not be written to a temporary file.', 'mosmcp-abilities' ) );
			}

			return array(
				'path'     => $tmp,
				'warnings' => $warnings,
			);
		}
	}

	/**
	 * One HTTP request with redirects off and the validated addresses pinned.
	 *
	 * The pin hooks http_api_curl, so it only applies on the cURL transport. A host
	 * without the cURL extension (fsockopen) or an outbound proxy (WP_PROXY_HOST, which
	 * resolves the name itself) is not pinned; the per-hop validate_fetch_url() check
	 * still runs, but the rebinding window stays open there. Both are rare.
	 *
	 * @param string $method  HEAD or GET.
	 * @param string $url     URL to request.
	 * @param string $pin_ips Comma-separated addresses validate_fetch_url() approved; '' to not pin.
	 * @return array|WP_Error The wp_remote response.
	 */
	private static function request_hop( $method, $url, $pin_ips ) {
		$pin_hook  = null;
		$addresses = array_filter(
			array_map( 'trim', explode( ',', (string) $pin_ips ) ),
			static function ( $ip ) {
				return (bool) filter_var( $ip, FILTER_VALIDATE_IP );
			}
		);

		if ( ! empty( $addresses ) ) {
			$pin_host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			$list     = implode( ',', $addresses );
			$pin_hook = static function ( $handle ) use ( $pin_host, $list ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Pins the addresses validate_fetch_url() approved; WordPress offers no other way to set CURLOPT_RESOLVE.
				curl_setopt(
					$handle,
					CURLOPT_RESOLVE,
					array(
						$pin_host . ':80:' . $list,
						$pin_host . ':443:' . $list,
					)
				);
			};
			add_action( 'http_api_curl', $pin_hook );
		}

		$args = array(
			'timeout'     => self::FETCH_TIMEOUT,
			'redirection' => 0,
		);

		try {
			return ( 'HEAD' === $method )
				? wp_safe_remote_head( $url, $args )
				: wp_safe_remote_get( $url, $args );
		} finally {
			if ( null !== $pin_hook ) {
				remove_action( 'http_api_curl', $pin_hook );
			}
		}
	}

	/**
	 * The absolute URL a response redirects to, '' when it is not a redirect.
	 *
	 * @param array  $response wp_remote response.
	 * @param string $base     URL the response came from, for relative targets.
	 * @return string|WP_Error
	 */
	private static function redirect_target( $response, $base ) {
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 300 || $code > 399 ) {
			return '';
		}

		$location = trim( (string) wp_remote_retrieve_header( $response, 'location' ) );
		if ( '' === $location ) {
			return new WP_Error( 'fetch_failed', __( 'The address redirected without a destination.', 'mosmcp-abilities' ) );
		}

		$absolute = (string) WP_Http::make_absolute_url( $location, $base );
		if ( '' === $absolute ) {
			return new WP_Error( 'fetch_failed', __( 'The address redirected to a location that could not be resolved.', 'mosmcp-abilities' ) );
		}

		return $absolute;
	}

	/**
	 * The error returned when a fetch exceeds the redirect limit.
	 *
	 * @return WP_Error
	 */
	private static function too_many_redirects_error() {
		return new WP_Error( 'fetch_failed', __( 'The address redirected too many times.', 'mosmcp-abilities' ) );
	}

	/**
	 * A filename derived from a URL path.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function filename_from_url( $url ) {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$name = sanitize_file_name( basename( $path ) );

		return '' !== $name ? $name : 'upload';
	}

	/* ------------------------------------------------------------ sideload */

	/**
	 * Validates a temporary file's real type and moves it into the media library.
	 *
	 * @param string               $tmp      Temporary file path.
	 * @param string               $filename Intended filename.
	 * @param array<string, mixed> $input    Ability input.
	 * @param array<int, mixed>    $warnings Warnings accumulated so far.
	 * @param string[]|null        $types    MIME types the caller takes, or null for every type the site accepts.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function sideload( $tmp, $filename, array $input, array $warnings, $types = null ) {
		self::load_upload_helpers();

		$filename = sanitize_file_name( $filename );

		/*
		 * The decisive check. Neither the extension nor any declared type is trusted:
		 * the file's own contents decide, and the result must be a type this site
		 * permits. A script renamed to .jpg fails here.
		 */
		$checked = wp_check_filetype_and_ext( $tmp, $filename );

		if ( empty( $checked['type'] ) || empty( $checked['ext'] ) ) {
			wp_delete_file( $tmp );
			return new WP_Error(
				'file_type_not_recognised',
				sprintf(
					/* translators: %s: filename */
					__( 'The contents of "%s" are not a file type this site accepts. The real contents are checked rather than the extension, so renaming a file does not help.', 'mosmcp-abilities' ),
					$filename
				)
			);
		}

		if ( ! empty( $checked['proper_filename'] ) ) {
			$warnings[] = array(
				'code'    => 'filename_corrected',
				'message' => sprintf(
					/* translators: 1: supplied filename, 2: corrected filename */
					__( 'The extension of "%1$s" did not match the file\'s contents, so it was saved as "%2$s".', 'mosmcp-abilities' ),
					$filename,
					(string) $checked['proper_filename']
				),
				'context' => 'detected=' . (string) $checked['type'],
			);
			$filename   = (string) $checked['proper_filename'];
		}

		$allowed = get_allowed_mime_types();
		if ( null !== $types ) {
			$allowed = array_intersect( $allowed, (array) $types );
		}

		if ( ! in_array( (string) $checked['type'], array_values( $allowed ), true ) ) {
			wp_delete_file( $tmp );
			return new WP_Error(
				'mime_type_not_allowed',
				null === $types
					? sprintf(
						/* translators: %s: detected MIME type */
						__( 'This site does not accept "%s" files.', 'mosmcp-abilities' ),
						(string) $checked['type']
					)
					: sprintf(
						/* translators: 1: detected MIME type, 2: file extensions taken. */
						__( '"%1$s" files cannot be added this way, which takes only %2$s files.', 'mosmcp-abilities' ),
						(string) $checked['type'],
						str_replace( '|', ', ', implode( ', ', array_keys( $allowed ) ) )
					)
			);
		}

		// Only reachable where a plugin lets the site accept SVG; cleaned here whatever that plugin does.
		if ( 'image/svg+xml' === (string) $checked['type'] ) {
			$cleaned = Svg_Sanitizer::clean_file( $tmp );
			if ( is_wp_error( $cleaned ) ) {
				wp_delete_file( $tmp );
				return $cleaned;
			}
			if ( ! empty( $cleaned['removed'] ) ) {
				$warnings[] = array(
					'code'    => 'svg_cleaned',
					'message' => __( 'Parts of the SVG that could run code or load outside content were removed; the drawing itself is kept.', 'mosmcp-abilities' ),
					'context' => 'removed=' . implode( ',', array_slice( $cleaned['removed'], 0, 20 ) ),
				);
			}
		}

		// wp_handle_sideload() takes its first argument by reference, so it needs a variable.
		$file = array(
			'name'     => $filename,
			'type'     => (string) $checked['type'],
			'tmp_name' => $tmp,
			'error'    => 0,
			'size'     => (int) filesize( $tmp ),
		);

		$sideloaded = wp_handle_sideload(
			$file,
			array(
				'test_form' => false,
				'mimes'     => $allowed,
			)
		);

		if ( ! empty( $sideloaded['error'] ) ) {
			// wp_handle_sideload removes the temp file itself on failure.
			return new WP_Error( 'sideload_failed', (string) $sideloaded['error'] );
		}

		/*
		 * The description was already put through the markup rule by
		 * apply_description_rule(). wp_slash() because wp_insert_attachment() hands
		 * this to wp_insert_post(), which unslashes it and would drop backslashes.
		 */
		$attachment_id = wp_insert_attachment(
			wp_slash(
				array(
					'post_mime_type' => (string) $sideloaded['type'],
					'post_title'     => isset( $input['title'] ) && '' !== trim( (string) $input['title'] )
						? sanitize_text_field( (string) $input['title'] )
						: preg_replace( '/\.[^.]+$/', '', $filename ),
					'post_content'   => isset( $input['description'] ) ? (string) $input['description'] : '',
					'post_excerpt'   => isset( $input['caption'] ) ? sanitize_textarea_field( (string) $input['caption'] ) : '',
					'post_status'    => 'inherit',
				)
			),
			$sideloaded['file'],
			self::resolve_parent( $input, $warnings )
		);

		if ( is_wp_error( $attachment_id ) ) {
			wp_delete_file( $sideloaded['file'] );
			return $attachment_id;
		}

		$attachment_id = (int) $attachment_id;

		wp_update_attachment_metadata(
			$attachment_id,
			wp_generate_attachment_metadata( $attachment_id, $sideloaded['file'] )
		);

		if ( isset( $input['alt_text'] ) ) {
			// wp_slash because the metadata API unslashes on the way in.
			update_post_meta( $attachment_id, '_wp_attachment_image_alt', wp_slash( sanitize_text_field( (string) $input['alt_text'] ) ) );
		} elseif ( 0 === strpos( (string) $sideloaded['type'], 'image/' ) ) {
			$warnings[] = array(
				'code'    => 'no_alt_text',
				'message' => __( 'No alt text was given. Screen readers will announce nothing for this image, and it is worth setting.', 'mosmcp-abilities' ),
				'context' => 'attachment_id=' . $attachment_id,
			);
		}

		$meta = (array) wp_get_attachment_metadata( $attachment_id );

		return array(
			'attachment_id' => $attachment_id,
			'url'           => (string) wp_get_attachment_url( $attachment_id ),
			'filename'      => (string) basename( (string) $sideloaded['file'] ),
			'mime_type'     => (string) $sideloaded['type'],
			'filesize'      => (int) ( $meta['filesize'] ?? filesize( $sideloaded['file'] ) ),
			'width'         => (int) ( $meta['width'] ?? 0 ),
			'height'        => (int) ( $meta['height'] ?? 0 ),
			'title'         => (string) get_the_title( $attachment_id ),
			'alt_text'      => (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
			'attached_to'   => (int) get_post_field( 'post_parent', $attachment_id ),
			'edit_url'      => (string) get_edit_post_link( $attachment_id, 'raw' ),
			'warnings'      => $warnings,
		);
	}

	/**
	 * The post an upload should be attached to, if the caller may edit it.
	 *
	 * @param array<string, mixed> $input    Ability input.
	 * @param array<int, mixed>    $warnings Warnings, modified in place.
	 * @return int
	 */
	private static function resolve_parent( array $input, array &$warnings ) {
		$parent = isset( $input['attach_to_post_id'] ) ? absint( $input['attach_to_post_id'] ) : 0;

		if ( $parent <= 0 ) {
			return 0;
		}

		if ( ! get_post( $parent ) ) {
			$warnings[] = array(
				'code'    => 'attach_target_missing',
				'message' => __( 'The post to attach this file to does not exist, so it was added to the library unattached.', 'mosmcp-abilities' ),
				'context' => 'attach_to_post_id=' . $parent,
			);
			return 0;
		}

		if ( ! current_user_can( 'edit_post', $parent ) ) {
			$warnings[] = array(
				'code'    => 'attach_target_forbidden',
				'message' => __( 'The file was added to the library, but not attached to that post, because the connected account cannot edit it.', 'mosmcp-abilities' ),
				'context' => 'attach_to_post_id=' . $parent,
			);
			return 0;
		}

		return $parent;
	}
}
