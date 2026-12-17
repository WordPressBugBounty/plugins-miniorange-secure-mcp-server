<?php
/**
 * Signs a user's AI apps out when their account changes.
 *
 * @package Miniorange_Secure_MCP_Server
 */

namespace MoSMCP\Common\Services\OAuth;

use MoSMCP\Common\Migration\Migration;
use MoSMCP\Common\Repositories\NHI_Store;
use MoSMCP\Common\Repositories\Store;
use MoSMCP\Common\Services\Diagnostics\Test_Token;
use MoSMCP\Common\Services\Logging\Debug_Logger;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Account_Revocation
 *
 * WordPress logs a user's browser sessions out when their password changes;
 * agent tokens live in the plugin's own tables, so they are revoked here.
 *
 * - A password change applies to the whole network, while each site keeps its
 *   own tokens. It deletes this site's tokens and pending codes and records the
 *   time in user meta, which every site checks when a token or code is used:
 *   anything issued at or before it is refused (is_signed_out()).
 * - Removal from a site applies to that site: its rows are deleted and the time
 *   is recorded for that site only, so a token or code being issued at that
 *   moment is refused too.
 * - A deleted user's tokens are refused everywhere, since the user is gone.
 *
 * The owner then has to reconnect the AI client.
 *
 * An email or role change, or being made or no longer a super admin, keeps the
 * AI clients connected, as it does Application Passwords: abilities follow the
 * user's current roles and capabilities on every request, and each ability still
 * checks them, so a user left with no role can use none that needs one.
 */
class Account_Revocation {

	/**
	 * User meta holding when the user was last signed out everywhere.
	 */
	const SIGNED_OUT_META = 'mosmcp_signed_out_at';

	/**
	 * User meta, prefixed per site, holding when the user was last signed out of that site.
	 */
	const SITE_SIGNED_OUT_META = 'mosmcp_site_signed_out_at';

	/**
	 * Debug-log reason for a sign-out: password changed.
	 */
	const REASON_PASSWORD_CHANGED = 'password_changed';

	/**
	 * Debug-log reason for a sign-out: user deleted.
	 */
	const REASON_USER_DELETED = 'user_deleted';

	/**
	 * Users being deleted in this request. Deletion removes their meta row by row, and
	 * a time recorded in between would be left behind once the user is gone.
	 *
	 * @var array<int, bool>
	 */
	private static $deleting = array();

	/**
	 * Users whose AI clients stay connected through the password change being saved,
	 * because the person changing it chose so (Account_Change_Notice). The value is
	 * true, or 'logged' once the kept connections were logged.
	 *
	 * @var array<int, bool|string>
	 */
	private static $keep_connected = array();

	/**
	 * Keeps the user's AI clients connected through the password change being saved.
	 *
	 * The choice covers that one save, which fires both wp_set_password and
	 * profile_update (or after_password_reset), and is cleared once it is done.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public static function keep_connected_on_password_change( $user_id ) {
		self::$keep_connected[ (int) $user_id ] = true;
	}

	/**
	 * The save the choice was for is done: a later password change signs out again.
	 *
	 * @param int|\WP_User $user User ID, or the user after a reset.
	 * @return void
	 */
	public static function forget_keep_choice( $user ) {
		$user_id = $user instanceof \WP_User ? $user->ID : (int) $user;
		unset( self::$keep_connected[ (int) $user_id ] );
	}

	/**
	 * Hooks the account events.
	 *
	 * @return void
	 */
	public static function register() {
		// Every password change: profile screen, wp_update_user() (WP-CLI), reset, wp_set_password().
		add_action( 'wp_set_password', array( __CLASS__, 'on_password_set' ), 10, 3 );
		add_action( 'profile_update', array( __CLASS__, 'on_profile_update' ), 10, 2 );
		// Last thing a profile save or a reset fires: the keep choice ends with it. A
		// plugin saving the user earlier in the same request ends it sooner, so the
		// password change then signs out, the safe way to fail.
		add_action( 'profile_update', array( __CLASS__, 'forget_keep_choice' ), PHP_INT_MAX );
		add_action( 'after_password_reset', array( __CLASS__, 'forget_keep_choice' ), PHP_INT_MAX );
		add_action( 'delete_user', array( __CLASS__, 'on_delete' ) );
		add_action( 'wpmu_delete_user', array( __CLASS__, 'on_delete' ) );
		// Fires on the site the user leaves, also for each of their sites when deleted from the network.
		add_action( 'remove_user_from_blog', array( __CLASS__, 'on_remove_from_site' ) );
		// A direct upload's file comes without a bearer token: hold it to the same rules.
		add_filter( 'mosmcp_direct_upload_allowed', array( __CLASS__, 'direct_upload_allowed' ), 10, 2 );
	}

	/**
	 * `mosmcp_direct_upload_allowed`: refuses a direct upload whose right to be used ended
	 * after it was opened, as a bearer token would be refused. That is when its account
	 * has been signed out (a password change the person didn't keep AI apps connected
	 * through, removal from the site, deletion), when the AI app that opened it no longer
	 * holds a token for that account (its connection revoked), or when the ability is no
	 * longer allowed for the account's roles (which also covers a role change, now that
	 * one keeps AI apps connected).
	 *
	 * @param mixed $allowed Whether it may be used so far.
	 * @param mixed $upload  The upload (the abilities library's Upload_Requests::create_direct()).
	 * @return bool
	 */
	public static function direct_upload_allowed( $allowed, $upload ) {
		if ( true !== $allowed || ! is_array( $upload ) ) {
			return false;
		}
		$user_id = isset( $upload['user'] ) ? (int) $upload['user'] : 0;

		if ( self::is_signed_out( $user_id, isset( $upload['created'] ) ? (int) $upload['created'] : 0, true ) ) {
			return false;
		}

		// Opened through an AI app's connection (not, say, WP-CLI): that connection must still stand.
		$client_id = isset( $upload['context']['client_id'] ) ? (string) $upload['context']['client_id'] : '';
		if ( '' !== $client_id && ! Store::client_has_token( $client_id, $user_id ) ) {
			return false;
		}

		$user      = get_userdata( $user_id );
		$abilities = NHI_Store::resolve_for_roles( $user ? (array) $user->roles : array() );
		$ability   = isset( $upload['ability'] ) ? (string) $upload['ability'] : '';
		return null === $abilities || in_array( $ability, $abilities, true );
	}

	/**
	 * A password was set.
	 *
	 * @param string             $password New password.
	 * @param int                $user_id  User ID.
	 * @param \WP_User|null|bool $old_user User before the change (WordPress 6.7+).
	 * @return void
	 */
	public static function on_password_set( $password, $user_id, $old_user = null ) {
		// WordPress rehashes an unchanged password on login when the hashing settings
		// change; that is not a new password and must not sign anyone out.
		if ( $old_user instanceof \WP_User && is_string( $password ) && wp_check_password( $password, $old_user->user_pass, $user_id ) ) {
			return;
		}

		self::on_password_change( $user_id );
	}

	/**
	 * A profile was saved: sign out when the password changed.
	 *
	 * @param int           $user_id  User ID.
	 * @param \WP_User|null $old_user User before the update.
	 * @return void
	 */
	public static function on_profile_update( $user_id, $old_user = null ) {
		$new = get_userdata( $user_id );
		if ( ! $new || ! $old_user instanceof \WP_User ) {
			return;
		}

		if ( $new->user_pass !== $old_user->user_pass ) {
			self::on_password_change( $user_id );
		}
	}

	/**
	 * The password changed: sign the user out, unless the person changing it chose
	 * to keep the AI apps connected.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	private static function on_password_change( $user_id ) {
		$user_id = (int) $user_id;

		if ( empty( self::$keep_connected[ $user_id ] ) ) {
			self::sign_out_everywhere( $user_id, self::REASON_PASSWORD_CHANGED );
			return;
		}

		// One save fires both wp_set_password and profile_update: log it once.
		if ( 'logged' === self::$keep_connected[ $user_id ] ) {
			return;
		}
		self::$keep_connected[ $user_id ] = 'logged';

		Debug_Logger::info(
			Debug_Logger::CHANNEL_OAUTH,
			'Password changed. Connections kept, as chosen when it was changed.',
			array( 'target_user_id' => $user_id )
		);
	}

	/**
	 * The user is being deleted.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public static function on_delete( $user_id ) {
		// Nothing needs recording: once the user is gone their tokens are refused everywhere.
		self::$deleting[ (int) $user_id ] = true;
		self::revoke_here( $user_id, self::REASON_USER_DELETED );
	}

	/**
	 * The user is being removed from this site.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public static function on_remove_from_site( $user_id ) {
		self::sign_out_here( $user_id, 'removed_from_site' );
	}

	/**
	 * Whether a token or code issued at a given time may no longer be used: its user
	 * is gone, or was signed out everywhere, or of this site, at or after that time.
	 *
	 * @param int  $user_id   User ID.
	 * @param int  $issued_at When the token or code was issued (Unix time).
	 * @param bool $fresh     Read past this request's cache, to see a sign-out another
	 *                        request made since the user was first loaded.
	 * @return bool
	 */
	public static function is_signed_out( $user_id, $issued_at, $fresh = false ) {
		$user_id = (int) $user_id;
		if ( $fresh && $user_id > 0 ) {
			wp_cache_delete( $user_id, 'user_meta' );
			wp_cache_delete( $user_id, 'users' );
		}
		if ( $user_id <= 0 || ! get_userdata( $user_id ) ) {
			return true;
		}

		$signed_out = max(
			(int) get_user_meta( $user_id, self::SIGNED_OUT_META, true ),
			(int) get_user_meta( $user_id, self::site_meta_key(), true )
		);

		return $signed_out > 0 && (int) $issued_at <= $signed_out;
	}

	/**
	 * The per-site sign-out meta key for the current site.
	 *
	 * @return string
	 */
	public static function site_meta_key() {
		global $wpdb;

		return $wpdb->get_blog_prefix() . self::SITE_SIGNED_OUT_META;
	}

	/**
	 * Whether the user has a connected AI app, or one being approved, on this site.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function has_connected_apps( $user_id ) {
		$user_id = (int) $user_id;

		// A site the plugin has never set up has no tables to look in.
		if ( $user_id <= 0 || false === get_option( Migration::DB_VERSION_OPTION ) ) {
			return false;
		}

		return Store::user_has_connection( $user_id );
	}

	/**
	 * Whether the user has an AI client on this site that still works, as the
	 * Connections screen counts them: a live token, not the connection test's, and
	 * not signed out since it was issued.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function has_working_apps( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || false === get_option( Migration::DB_VERSION_OPTION ) ) {
			return false;
		}

		$issued = Store::user_last_token_issued( $user_id, Test_Token::CLIENT_PREFIX );

		return $issued > 0 && ! self::is_signed_out( $user_id, $issued );
	}

	/**
	 * Signs the user out on every site: this site's rows now, the others when used.
	 *
	 * @param int    $user_id User ID.
	 * @param string $reason  What changed, for the debug log.
	 * @return void
	 */
	private static function sign_out_everywhere( $user_id, $reason ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return;
		}

		update_user_meta( $user_id, self::SIGNED_OUT_META, (int) time() );
		self::revoke_here( $user_id, $reason );
	}

	/**
	 * Signs the user out of the current site only.
	 *
	 * @param int    $user_id User ID.
	 * @param string $reason  What changed, for the debug log.
	 * @return void
	 */
	private static function sign_out_here( $user_id, $reason ) {
		$user_id = (int) $user_id;

		// Recorded before the delete, so an exchange racing it is refused by its re-check.
		if ( $user_id > 0 && empty( self::$deleting[ $user_id ] ) && false !== get_option( Migration::DB_VERSION_OPTION ) ) {
			update_user_meta( $user_id, self::site_meta_key(), (int) time() );
		}

		self::revoke_here( $user_id, $reason );
	}

	/**
	 * Revokes one user's connections on the current site, when they have any.
	 *
	 * @param int    $user_id User ID.
	 * @param string $reason  What changed, for the debug log.
	 * @return void
	 */
	private static function revoke_here( $user_id, $reason ) {
		$user_id = (int) $user_id;

		// New users, bulk imports and people who never connected an app cost one indexed lookup.
		if ( ! self::has_connected_apps( $user_id ) ) {
			return;
		}

		$removed = Store::revoke_users( array( $user_id ) );

		if ( false === $removed ) {
			Debug_Logger::error(
				Debug_Logger::CHANNEL_OAUTH,
				'Could not revoke connections after an account change. The database delete failed.',
				array(
					'target_user_id' => $user_id,
					'reason'         => $reason,
				)
			);
			return;
		}

		// Counts only. Context keys avoid "token", which the Debug Log would mask.
		Debug_Logger::info(
			Debug_Logger::CHANNEL_OAUTH,
			'Connections revoked after an account change.',
			array(
				'target_user_id' => $user_id,
				'reason'         => $reason,
				'clients_count'  => $removed['clients'],
				'codes_count'    => $removed['codes'],
				'access_refresh' => $removed['tokens'],
			)
		);
	}
}
