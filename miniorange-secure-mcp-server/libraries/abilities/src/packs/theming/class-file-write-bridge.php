<?php
/**
 * Finishes a theme file operation in a signed-in request to this site's own
 * wp-admin, on hosts that do not let API requests write PHP files.
 *
 * @package Mosmcp_Abilities_Library
 */

namespace MoSMCP\Abilities\Packs\Theming;

use MoSMCP\Abilities\Config;
use MoSMCP\Abilities\Packs\Theming\Draft\Theme_Draft;
use MoSMCP\Abilities\Packs\Theming\Draft\Theme_Publisher;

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
 * Class File_Write_Bridge
 *
 * Some managed hosts choose, before WordPress loads, a PHP process that may not
 * write PHP files for every request without a WordPress sign-in cookie. An API
 * request signed in with a token is one of those, so writing a theme's files
 * fails there whatever the person's rights; a signed-in browser request gets a
 * process that may write.
 *
 * So when a write has already failed and a test shows this request cannot write
 * PHP files at all, the same operation runs once more in a loopback to
 * admin-ajax.php, signed in as the same person through Loopback_Session, the way
 * the theme checks and the Customizer bridge already reach wp-admin. The loopback
 * receives only a one-time job ID and a nonce tied to that session: the operation,
 * its paths and any content were stored server-side for that person a moment
 * before, and the paths are checked again before anything is written. It is
 * answered before the theme loads, so a theme that has just been broken cannot
 * stop the rollback that would repair it.
 *
 * Wherever a direct write works, none of this runs. Where the loopback cannot
 * write either (a host that is read-only for everyone), the original refusal is
 * returned unchanged and the bridge stays off for a while.
 */
class File_Write_Bridge {

	/**
	 * Seconds the loopback may take; copying a whole theme is the slowest job.
	 */
	const TIMEOUT = 60;

	/**
	 * Seconds a stored job stays valid.
	 */
	const JOB_TTL = 120;

	/**
	 * Seconds the bridge stays off after the loopback could not write either.
	 */
	const OFF_TTL = 900;

	/**
	 * Seconds a completed job is remembered, for the status report.
	 */
	const OK_TTL = DAY_IN_SECONDS;

	/**
	 * Marker around the answer, so output a plugin prints does not corrupt it.
	 */
	const MARK = '<<<MOSMCP_FILE_WRITE>>>';

	/**
	 * Answers that mean "the loopback may not write here either".
	 */
	const HOST_READ_ONLY = 'host_read_only';

	/**
	 * Whether this request is the loopback, which must never loop back again.
	 *
	 * @var bool
	 */
	private static $serving = false;

	/**
	 * Whether this request cannot write PHP files; null until tested.
	 *
	 * @var bool|null
	 */
	private static $blocked = null;

	/**
	 * Whether the loopback could not be reached, so it is not tried again this request.
	 *
	 * @var bool
	 */
	private static $unreachable = false;

	/**
	 * Why the loopback could not be reached, for the refusal.
	 *
	 * @var string
	 */
	private static $failure = '';

	/**
	 * Whether expired jobs were already swept this request.
	 *
	 * @var bool
	 */
	private static $swept = false;

	/**
	 * Listens for the loopback, before the theme loads; the AJAX hook is a fallback
	 * for a host plugin that starts the library later. The handler only acts for a
	 * signed-in person holding a job this library stored for them moments earlier.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'setup_theme', array( __CLASS__, 'early' ), 0 );
		add_action( 'wp_ajax_' . self::action(), array( __CLASS__, 'handle' ) );
	}

	/**
	 * The AJAX action name.
	 *
	 * @return string
	 */
	private static function action() {
		return Config::prefix() . '_theme_write';
	}

	/*
	 * API side
	 */

	/**
	 * Runs a file operation in the loopback, when this request may not write PHP files.
	 *
	 * A loopback that could not be reached is tried once more: every operation can
	 * safely run twice (a write writes the same content, a copy starts afresh). A
	 * timeout is not retried, because that loopback may still be working.
	 *
	 * @param array<string, mixed> $job The operation: "op" plus its arguments.
	 * @return bool True when the loopback completed it.
	 */
	public static function run( array $job ) {
		if ( ! self::available() ) {
			return false;
		}
		self::sweep();

		for ( $attempt = 1; $attempt <= 2; $attempt++ ) {
			$outcome = self::attempt( $job );
			if ( 'done' === $outcome ) {
				self::$failure = '';
				set_transient( self::ok_key(), 1, self::OK_TTL );
				return true;
			}
			if ( 'transport' !== $outcome ) {
				// The loopback answered and could not do it, or the job could not be stored.
				if ( self::HOST_READ_ONLY === $outcome ) {
					set_transient( self::off_key(), 1, self::OFF_TTL );
				}
				return false;
			}
			if ( false !== stripos( self::$failure, 'timed out' ) ) {
				break;
			}
		}

		self::$unreachable = true;
		return false;
	}

	/**
	 * Whether WordPress may write every path, asked of the loopback, which is the
	 * request that would do the writing where this one may not. Writes nothing.
	 *
	 * @param string[] $paths Absolute paths, existing files or folders.
	 * @return bool False when the bridge does not apply here, or any path is not writable there.
	 */
	public static function writable( array $paths ) {
		$paths = array_values( array_map( 'strval', $paths ) );
		if ( empty( $paths ) ) {
			return false;
		}

		return self::run(
			array(
				'op'    => 'writable',
				'paths' => $paths,
			)
		);
	}

	/**
	 * Gives the loopback a fresh chance after it failed to answer, for a rollback,
	 * which must try to undo what was already written however the last call went.
	 *
	 * @return void
	 */
	public static function retry_after_failure() {
		self::$unreachable = false;
	}

	/**
	 * Whether this request cannot write PHP files and the loopback that would have
	 * finished the write could not be reached.
	 *
	 * @return bool
	 */
	public static function unreachable() {
		return true === self::$blocked && self::$unreachable;
	}

	/**
	 * Why the loopback could not be reached, or ''.
	 *
	 * @return string
	 */
	public static function failure() {
		return self::$failure;
	}

	/**
	 * Whether a loopback write recently completed on this site. Asks nothing and
	 * writes nothing, so read-only reports can use it.
	 *
	 * @return bool
	 */
	public static function known_to_work() {
		return false !== get_transient( self::ok_key() ) && false === get_transient( self::off_key() );
	}

	/**
	 * Whether a failed write should be retried in the loopback.
	 *
	 * @return bool
	 */
	private static function available() {
		if ( self::$serving || self::$unreachable || get_current_user_id() < 1 ) {
			return false;
		}

		/**
		 * Filters whether a theme file write this request may not make is retried
		 * in a signed-in request to the site's own wp-admin. Return false to keep
		 * the original refusal instead.
		 *
		 * @param bool $enabled Default true.
		 */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Prefixed via Config::prefix(); the library's prefix is host-configurable and cannot be a literal.
		if ( ! apply_filters( Config::prefix() . '_theme_write_bridge', true ) ) {
			return false;
		}

		// The loopback recently found it could not write either: no use asking again yet.
		if ( false !== get_transient( self::off_key() ) ) {
			return false;
		}

		return self::php_writes_blocked();
	}

	/**
	 * One loopback for a job.
	 *
	 * @param array<string, mixed> $job The operation.
	 * @return string "done", "transport" (no answer), or the loopback's refusal code.
	 */
	private static function attempt( array $job ) {
		$id     = strtolower( wp_generate_password( 24, false, false ) );
		$key    = self::job_key( $id );
		$record = array(
			'user'    => get_current_user_id(),
			'expires' => time() + self::JOB_TTL,
			'job'     => $job,
		);

		// Read back, so a database that refuses the job (too large, say) is caught here.
		if ( ! add_option( $key, $record, '', false ) || ! self::stored( $key, $record ) ) {
			delete_option( $key );
			return 'not_stored';
		}

		$session = Loopback_Session::start( 2 * MINUTE_IN_SECONDS );
		if ( null === $session ) {
			delete_option( $key );
			return 'signed_out';
		}

		$url = admin_url( 'admin-ajax.php' );
		try {
			$response = wp_remote_post(
				$url,
				array(
					'timeout'     => self::TIMEOUT,
					'redirection' => 0,
					'cookies'     => $session->cookies( $url ),
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter.
					'sslverify'   => apply_filters( 'https_local_ssl_verify', false ),
					'headers'     => array( 'Cache-Control' => 'no-cache' ),
					'body'        => array(
						'action' => self::action(),
						'job'    => $id,
						'nonce'  => $session->nonce( self::action() . '_' . $id ),
					),
				)
			);
		} finally {
			$session->end();
			delete_option( $key );
			// Another process changed the files, so this one's cached file facts are stale.
			clearstatcache( true );
		}

		if ( is_wp_error( $response ) ) {
			self::$failure = $response->get_error_message();
			return 'transport';
		}

		$parts  = explode( self::MARK, (string) wp_remote_retrieve_body( $response ) );
		$answer = count( $parts ) >= 3 ? json_decode( $parts[1], true ) : null;
		if ( ! is_array( $answer ) ) {
			self::$failure = sprintf(
				/* translators: %d: HTTP status code. */
				__( 'wp-admin answered with HTTP %d instead of a result', 'mosmcp-abilities' ),
				(int) wp_remote_retrieve_response_code( $response )
			);
			return 'transport';
		}

		if ( ! empty( $answer['done'] ) ) {
			return 'done';
		}
		return isset( $answer['code'] ) && '' !== (string) $answer['code'] ? (string) $answer['code'] : 'failed';
	}

	/**
	 * Deletes jobs left behind by a request that died before it could.
	 *
	 * @return void
	 */
	private static function sweep() {
		if ( self::$swept ) {
			return;
		}
		self::$swept = true;

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Finding leftover rows by name; there is no API for that.
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 50", $wpdb->esc_like( Config::prefix() . '_theme_write_' ) . '%' ) );
		foreach ( (array) $names as $name ) {
			$record = get_option( $name, null );
			if ( ! is_array( $record ) || ! isset( $record['expires'] ) || (int) $record['expires'] < time() ) {
				delete_option( $name );
			}
		}
	}

	/**
	 * Whether this request cannot write a PHP file into the library's own draft
	 * folder. A failure anywhere else (one folder's permissions, say) is a
	 * different problem, which a loopback as the same server user would not fix.
	 *
	 * @return bool
	 */
	private static function php_writes_blocked() {
		if ( null !== self::$blocked ) {
			return self::$blocked;
		}

		$base    = Theme_Draft::workspace_base();
		$created = false;
		if ( ! is_dir( $base ) ) {
			if ( ! wp_mkdir_p( $base ) ) {
				self::$blocked = true;
				return true;
			}
			$created = true;
		}

		$probe = $base . '/.write-test-' . strtolower( wp_generate_password( 12, false, false ) ) . '.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- A deliberate test write into the library's own folder; a refusal is the answer, not an error to print.
		$written = false !== @file_put_contents( $probe, "<?php\n// Write test, deleted at once.\n" );
		if ( $written ) {
			wp_delete_file( $probe );
		}
		if ( $created ) {
			// The test leaves no folder behind that was not there before.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- Removes the empty folder this test just made; failing to is harmless.
			@rmdir( $base );
		}

		self::$blocked = ! $written;
		return self::$blocked;
	}

	/**
	 * Whether the stored job reads back exactly as written.
	 *
	 * @param string               $key    Option name.
	 * @param array<string, mixed> $record Job record.
	 * @return bool
	 */
	private static function stored( $key, array $record ) {
		wp_cache_delete( $key, 'options' );
		return get_option( $key, null ) === $record;
	}

	/**
	 * Option holding a job.
	 *
	 * @param string $id Job ID.
	 * @return string
	 */
	private static function job_key( $id ) {
		return Config::prefix() . '_theme_write_' . $id;
	}

	/**
	 * Transient set while the bridge is off on this site.
	 *
	 * @return string
	 */
	private static function off_key() {
		return Config::prefix() . '_theme_bridge_off';
	}

	/**
	 * Transient set after a loopback write completed on this site.
	 *
	 * @return string
	 */
	private static function ok_key() {
		return Config::prefix() . '_theme_bridge_ok';
	}

	/*
	 * Loopback side
	 */

	/**
	 * Answers the loopback on setup_theme, before the theme's files load.
	 *
	 * @return void
	 */
	public static function early() {
		if ( ! wp_doing_ajax() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only routes the request; handle() verifies the nonce.
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		if ( self::action() === $action ) {
			self::handle();
		}
	}

	/**
	 * Runs a stored job for the signed-in person who stored it.
	 *
	 * Answers in codes, never in words: the asking request words its own refusal,
	 * so nothing here depends on translations or the person's language.
	 *
	 * @return void
	 */
	public static function handle() {
		self::$serving = true;

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- The nonce is verified on the next lines, together with the one-time job.
		$id    = isset( $_POST['job'] ) ? sanitize_key( wp_unslash( $_POST['job'] ) ) : '';
		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( 'POST' !== $method || '' === $id || ! wp_verify_nonce( $nonce, self::action() . '_' . $id ) ) {
			self::answer( false, 'not_from_site' );
		}

		// One use only: the job is gone before anything else happens.
		$key = self::job_key( $id );
		wp_cache_delete( $key, 'options' );
		$record = get_option( $key, null );
		delete_option( $key );

		if ( ! is_array( $record ) || ! isset( $record['user'], $record['expires'], $record['job'] ) || ! is_array( $record['job'] )
			|| get_current_user_id() !== (int) $record['user'] || time() > (int) $record['expires'] ) {
			self::answer( false, 'expired' );
		}

		$refusal = self::refusal( $record['job'] );
		if ( '' !== $refusal ) {
			self::answer( false, $refusal );
		}

		$failure = self::perform( $record['job'] );
		if ( '' === $failure ) {
			self::answer( true, '' );
		}

		// Only a loopback that cannot write in the library's own folder either says the host is read-only.
		self::answer( false, self::php_writes_blocked() ? self::HOST_READ_ONLY : $failure );
	}

	/**
	 * Why a job may not run here, as a code, or '' when it may.
	 *
	 * Checked again on this side, against this request's own sign-in: writes need
	 * the right to edit theme files, deletes inside the library's own folders need
	 * the right to change the theme, and every path must resolve inside the theme
	 * folders or the library's draft and backup folders.
	 *
	 * @param array<string, mixed> $job Job.
	 * @return string
	 */
	private static function refusal( array $job ) {
		if ( ! current_user_can( 'edit_theme_options' ) ) {
			return 'no_theme_rights';
		}

		$op     = isset( $job['op'] ) ? (string) $job['op'] : '';
		$drafts = Theme_Draft::workspace_base();
		$ours   = array( $drafts, self::backup_base() );
		$themes = self::theme_roots();
		$denied = null !== Theme_Support::file_editing_blocked();

		switch ( $op ) {
			case 'write':
				if ( $denied ) {
					return 'no_file_rights';
				}
				$path = isset( $job['path'] ) ? (string) $job['path'] : '';
				return self::inside( $path, $ours, 1 ) || self::inside( $path, $themes, 2 ) ? '' : 'outside';

			case 'protect_dir':
				if ( $denied ) {
					return 'no_file_rights';
				}
				// The draft and backup folders themselves are protected too, not only what is inside them.
				return self::inside( isset( $job['dir'] ) ? (string) $job['dir'] : '', $ours, 0 ) ? '' : 'outside';

			case 'copy_tree':
				if ( $denied ) {
					return 'no_file_rights';
				}
				$source      = isset( $job['source'] ) ? (string) $job['source'] : '';
				$destination = isset( $job['destination'] ) ? (string) $job['destination'] : '';
				// Only ever a fresh draft copy: <drafts>/<random>/<theme>, which the copy may replace.
				$draft_copy = self::inside( $destination, array( $drafts ), 2 ) && ! self::inside( $destination, array( $drafts ), 3 );
				return self::inside( $source, $themes, 1 ) && $draft_copy ? '' : 'outside';

			case 'delete':
				$path = isset( $job['path'] ) ? (string) $job['path'] : '';
				if ( self::inside( $path, $ours, 1 ) ) {
					return '';
				}
				if ( self::inside( $path, $themes, 2 ) ) {
					return $denied ? 'no_file_rights' : '';
				}
				return 'outside';

			case 'writable':
				if ( $denied ) {
					return 'no_file_rights';
				}
				$paths = isset( $job['paths'] ) && is_array( $job['paths'] ) ? $job['paths'] : array();
				foreach ( $paths as $path ) {
					if ( ! self::inside( (string) $path, $themes, 1 ) && ! self::inside( (string) $path, $ours, 1 ) ) {
						return 'outside';
					}
				}
				return empty( $paths ) ? 'outside' : '';
		}

		return 'unknown_op';
	}

	/**
	 * Runs a job with the ordinary file functions, which may write here.
	 *
	 * @param array<string, mixed> $job Job, already checked.
	 * @return string '' when done, otherwise a code saying what failed.
	 */
	private static function perform( array $job ) {
		switch ( (string) $job['op'] ) {
			case 'write':
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- The content travels base64-encoded so the database stores binary files byte for byte; it is file content, not code to run.
				$content = base64_decode( (string) $job['content'], true );
				if ( false === $content ) {
					return 'content_unreadable';
				}
				return true === Theme_Support::write_file( (string) $job['path'], $content ) ? '' : 'write_failed';

			case 'delete':
				return Theme_Support::delete_path( (string) $job['path'] ) ? '' : 'delete_failed';

			case 'copy_tree':
				$destination = (string) $job['destination'];
				// The asking request may have copied part of the theme before it was refused; start that copy afresh.
				if ( file_exists( $destination ) && ! Theme_Support::delete_path( $destination ) ) {
					return 'copy_reset_failed';
				}
				return true === Theme_Support::copy_tree( (string) $job['source'], $destination ) ? '' : 'copy_failed';

			case 'protect_dir':
				$dir = (string) $job['dir'];
				Theme_Support::protect_dir( $dir );
				return is_file( $dir . '/.htaccess' ) && is_file( $dir . '/index.php' ) ? '' : 'protect_failed';

			case 'writable':
				foreach ( (array) $job['paths'] as $path ) {
					if ( ! wp_is_writable( (string) $path ) ) {
						return 'not_writable';
					}
				}
				return '';
		}

		return 'unknown_op';
	}

	/**
	 * Whether a path, followed through any symlinks, lies inside one of the roots,
	 * at least $min_depth folders down.
	 *
	 * @param string   $path      Absolute path; it need not exist yet.
	 * @param string[] $roots     Absolute root folders.
	 * @param int      $min_depth Folders below the root the path must reach.
	 * @return bool
	 */
	private static function inside( $path, array $roots, $min_depth ) {
		$path = wp_normalize_path( (string) $path );
		if ( '' === $path || false !== strpos( $path, "\0" ) || preg_match( '#(^|/)\.\.(/|$)#', $path ) ) {
			return false;
		}

		$existing = wp_normalize_path( Theme_Support::nearest_existing( $path ) );
		$real     = realpath( $existing );
		if ( false === $real ) {
			return false;
		}
		// The part that does not exist yet has no symlink to follow.
		$real = untrailingslashit( wp_normalize_path( $real ) ) . substr( $path, strlen( untrailingslashit( $existing ) ) );

		foreach ( $roots as $root ) {
			$root_real = self::root_real( (string) $root );
			if ( '' === $root_real ) {
				continue;
			}
			if ( $real === $root_real ) {
				if ( 0 === $min_depth ) {
					return true;
				}
				continue;
			}
			if ( 0 !== strpos( $real, $root_real . '/' ) ) {
				continue;
			}
			$below = array_filter( explode( '/', substr( $real, strlen( $root_real ) + 1 ) ), 'strlen' );
			if ( count( $below ) >= $min_depth ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A root folder's real path, also for one of the library's folders that does
	 * not exist yet (its parent's real path plus its name), or '' when unknown.
	 *
	 * @param string $root Absolute root folder.
	 * @return string
	 */
	private static function root_real( $root ) {
		$real = realpath( $root );
		if ( false === $real ) {
			$parent = realpath( dirname( $root ) );
			if ( false === $parent ) {
				return '';
			}
			$real = $parent . '/' . basename( $root );
		}
		return untrailingslashit( wp_normalize_path( $real ) );
	}

	/**
	 * Every folder WordPress loads themes from.
	 *
	 * @return string[]
	 */
	private static function theme_roots() {
		global $wp_theme_directories;

		$roots = is_array( $wp_theme_directories ) && ! empty( $wp_theme_directories ) ? $wp_theme_directories : array( get_theme_root() );
		return array_values( array_filter( array_map( 'strval', $roots ) ) );
	}

	/**
	 * The folder holding theme backups.
	 *
	 * @return string
	 */
	private static function backup_base() {
		return untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) ) . '/' . Theme_Publisher::BACKUP_DIR;
	}

	/**
	 * Prints the answer between markers and ends the request.
	 *
	 * @param bool   $done Whether the job completed.
	 * @param string $code Why not, as a code, when it did not.
	 * @return void
	 */
	private static function answer( $done, $code ) {
		$json = wp_json_encode(
			array(
				'done' => (bool) $done,
				'code' => (string) $code,
			)
		);
		echo self::MARK . $json . self::MARK; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON for the loopback client, never shown in a browser.
		wp_die();
	}
}
