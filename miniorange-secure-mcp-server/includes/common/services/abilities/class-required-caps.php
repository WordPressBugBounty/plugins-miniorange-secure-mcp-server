<?php
/**
 * Works out the role capability an ability needs when it does not say.
 *
 * The role-ability matrix compares each ability's required_cap with a role's
 * capabilities to decide whether the role can use it. Abilities from WordPress
 * core and from other plugins usually publish no required_cap, so they looked
 * grantable to every role even when their permission check refuses most roles
 * (core/get-site-info needs manage_options). This fills the gap without a list
 * of abilities, by asking each ability's own permission check:
 *
 *   - it runs once as a user with no capabilities and once per role, recording
 *     every capability WordPress is asked for;
 *   - a capability is used only when every run asked for that one capability
 *     and nothing else, and the roles that pass are exactly the roles that have
 *     it. A check that needs input, combines a capability with other conditions
 *     or cannot be run safely is left ungated, as before: a wrong gate (blocking
 *     a role that can use the ability) is worse than none.
 *
 * The capture sees only what reaches has_cap. A check that combines one
 * capability with a condition that never asks for one (user meta, request
 * context) can still be gated on that capability; such checks are rare.
 *
 * Only someone who can manage the site triggers checks; everyone else reads the
 * cache. A check that dies (exit, wp_die) is recorded and not run again until
 * WordPress or the active plugins change. Results are cached for an hour and
 * dropped when plugins, the theme, WordPress, the roles or the registered
 * abilities change.
 *
 * @package miniOrange_Secure_MCP_Server
 */

namespace MoSMCP\Common\Services\Abilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Required_Caps
 */
class Required_Caps {

	/**
	 * Transient holding the results.
	 */
	const CACHE_KEY = 'mosmcp_ability_required_caps';

	/**
	 * Option keeping abilities whose check died, outside the expiring cache:
	 * ability name => hash of WordPress and the active plugins at the time.
	 */
	const CRASHED_KEY = 'mosmcp_ability_probe_crashed';

	/**
	 * ID of the stand-in user the checks run as without a role; each role's
	 * stand-in counts down from it ({@see probe_id()}). No real user has these.
	 */
	const PROBE_USER_ID = PHP_INT_MAX;

	/**
	 * Results for this request: ability name => array{cap: string, how: string}.
	 *
	 * @var array<string, array<string, string>>|null
	 */
	private static $results = null;

	/**
	 * Whether results changed in this request and need saving.
	 *
	 * @var bool
	 */
	private static $dirty = false;

	/**
	 * State of a check in progress, so shutdown can recover from one that dies.
	 *
	 * @var array{name: string, user: mixed, post: mixed}|null
	 */
	private static $running = null;

	/**
	 * Hooks: drop the cache when what the checks depend on changes.
	 *
	 * @return void
	 */
	public static function register() {
		add_filter( 'mosmcp_ability_required_cap', array( __CLASS__, 'resolve' ), 20, 2 );
		foreach ( array( 'activated_plugin', 'deactivated_plugin', 'switch_theme', 'upgrader_process_complete' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'flush' ) );
		}
	}

	/**
	 * Drops the cached results, and the crash records so those checks are
	 * tried again after a plugin, theme or update change.
	 *
	 * @return void
	 */
	public static function flush() {
		delete_transient( self::CACHE_KEY );
		delete_option( self::CRASHED_KEY );
		self::$results = null;
		self::$dirty   = false;
	}

	/**
	 * Fills in required_cap for an ability that publishes none
	 * (filter: mosmcp_ability_required_cap, after the packs' own).
	 *
	 * @param string $cap  Capability found so far.
	 * @param string $name Ability name.
	 * @return string
	 */
	public static function resolve( $cap, $name ) {
		if ( is_string( $cap ) && '' !== $cap ) {
			return $cap;
		}

		$found = self::lookup( (string) $name );
		return $found['cap'];
	}

	/**
	 * The primitive capability a role stores for a published meta capability
	 * (edit_css becomes unfiltered_html on a single site), by WordPress's own
	 * mapping and without running any ability's code.
	 *
	 * @param string $cap Published capability.
	 * @return string Empty when it does not map to one capability a role stores.
	 */
	public static function primitive_for( $cap ) {
		// An object capability (edit_post) mapped without its object only says
		// do_not_allow; the notice WordPress raises for that isn't useful here.
		add_filter( 'doing_it_wrong_trigger_error', '__return_false', PHP_INT_MAX );
		$mapped = array_values( array_diff( (array) map_meta_cap( $cap, self::PROBE_USER_ID ), array( 'exist' ) ) );
		remove_filter( 'doing_it_wrong_trigger_error', '__return_false', PHP_INT_MAX );

		return 1 === count( $mapped ) && self::stored_by_a_role( $mapped[0] ) ? $mapped[0] : '';
	}

	/**
	 * The roles WordPress lets use a capability, asked the way current_user_can()
	 * asks it: through map_meta_cap() and the user_has_cap filters, for a stand-in
	 * user holding only that role. A role can pass without storing the capability:
	 * WordPress grants view_site_health_checks to whoever can install_plugins, and
	 * WooCommerce grants edit_users to shop managers, both through a filter.
	 *
	 * @param string $cap Capability.
	 * @return string[]|null Role slugs; null when no role passes, such as a
	 *                       per-object capability asked without its object.
	 */
	public static function roles_with( $cap ) {
		static $memo = array();
		if ( array_key_exists( $cap, $memo ) ) {
			return $memo[ $cap ];
		}

		// An object capability asked without its object only says do_not_allow.
		add_filter( 'doing_it_wrong_trigger_error', '__return_false', PHP_INT_MAX );
		$passing = array();
		foreach ( wp_roles()->roles as $slug => $role ) {
			$caps          = isset( $role['capabilities'] ) && is_array( $role['capabilities'] ) ? array_filter( $role['capabilities'] ) : array();
			$user          = new \WP_User();
			$user->ID      = self::probe_id( (string) $slug );
			$user->roles   = array( (string) $slug );
			$user->caps    = array( (string) $slug => true );
			$user->allcaps = array_merge( $caps, array( (string) $slug => true ) );
			if ( $user->has_cap( $cap ) ) {
				$passing[] = (string) $slug;
			}
		}
		remove_filter( 'doing_it_wrong_trigger_error', '__return_false', PHP_INT_MAX );

		$memo[ $cap ] = empty( $passing ) ? null : $passing;
		return $memo[ $cap ];
	}

	/**
	 * The stand-in user's ID for a role. Each role has its own, so an answer a
	 * plugin caches by user ID for one role is never read back for another.
	 *
	 * @param string $role Role slug; empty for no role.
	 * @return int
	 */
	private static function probe_id( $role ) {
		$index = '' === $role ? false : array_search( $role, array_map( 'strval', array_keys( wp_roles()->roles ) ), true );

		return false === $index ? self::PROBE_USER_ID : self::PROBE_USER_ID - 1 - (int) $index;
	}

	/**
	 * Whether any role on the site stores a capability, so the matrix can
	 * compare a role with it.
	 *
	 * @param string $cap Capability.
	 * @return bool
	 */
	public static function stored_by_a_role( $cap ) {
		foreach ( wp_roles()->roles as $role ) {
			if ( ! empty( $role['capabilities'][ $cap ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * How one ability's capability is decided: the capability and how it was
	 * found (probe, open, needs_input, unresolved, object_level, crashed,
	 * unavailable, not_checked).
	 *
	 * @param string $name Ability name.
	 * @return array{cap: string, how: string}
	 */
	public static function lookup( $name ) {
		self::load();
		if ( isset( self::$results[ $name ] ) ) {
			return self::$results[ $name ];
		}

		// Only someone who can manage the site pays for a check; members read the cache.
		if ( ! current_user_can( 'manage_options' ) ) {
			return self::result( '', 'not_checked' );
		}

		$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( $name ) : null;
		if ( ! $ability ) {
			return self::result( '', 'unavailable' );
		}

		$crashed = get_option( self::CRASHED_KEY, array() );

		// Abilities decided per object publish '' on purpose; nothing to find.
		if ( method_exists( $ability, 'get_meta_item' ) && $ability->get_meta_item( 'object_level' ) ) {
			$found = self::result( '', 'object_level' );
		} elseif ( is_array( $crashed ) && isset( $crashed[ $name ] ) && self::environment() === $crashed[ $name ] ) {
			$found = self::result( '', 'crashed' );
		} else {
			$found = self::probe( $ability, $name );
		}

		self::$results[ $name ] = $found;
		self::$dirty            = true;
		if ( ! has_action( 'shutdown', array( __CLASS__, 'save' ) ) ) {
			add_action( 'shutdown', array( __CLASS__, 'save' ) );
		}

		return $found;
	}

	/**
	 * Runs an ability's permission check to find the capability it needs.
	 *
	 * @param object $ability The ability.
	 * @param string $name    Ability name.
	 * @return array{cap: string, how: string}
	 */
	private static function probe( $ability, $name ) {
		$check = self::checker( $ability );
		if ( ! $check ) {
			return self::result( '', 'unavailable' );
		}

		$runs = array( 'nobody' => self::run_as( $check, '', array(), $name ) );
		if ( $runs['nobody']['crashed'] ) {
			return self::crashed( $name );
		}
		$roles = wp_roles()->roles;
		foreach ( $roles as $slug => $role ) {
			$caps           = isset( $role['capabilities'] ) && is_array( $role['capabilities'] ) ? array_filter( $role['capabilities'] ) : array();
			$runs[ $slug ]  = self::run_as( $check, (string) $slug, $caps, $name );
			$runs[ $slug ] += array( 'caps' => $caps );
			if ( $runs[ $slug ]['crashed'] ) {
				return self::crashed( $name );
			}
		}

		$passing = array();
		$asked   = array();
		foreach ( $runs as $slug => $run ) {
			if ( 'nobody' !== $slug && $run['ok'] ) {
				$passing[] = $slug;
			}
			$asked = array_merge( $asked, $run['asked'] );
		}
		$asked = array_values( array_unique( $asked ) );

		if ( empty( $passing ) ) {
			// Not even an administrator passes without input: decided per object.
			return self::result( '', 'needs_input' );
		}
		if ( count( $passing ) === count( $roles ) ) {
			return self::result( '', 'open' );
		}

		// Only a plain single-capability check is trusted: every run asked for
		// the same one capability and nothing else, and the roles split on it.
		if ( 1 !== count( $asked ) ) {
			return self::result( '', 'unresolved' );
		}
		$cap = $asked[0];
		foreach ( $runs as $slug => $run ) {
			if ( 'nobody' === $slug ) {
				continue;
			}
			if ( ! empty( $run['caps'][ $cap ] ) !== $run['ok'] ) {
				return self::result( '', 'unresolved' );
			}
		}

		return self::result( $cap, 'probe' );
	}

	/**
	 * A callable that runs the ability's permission check the way WordPress
	 * does when the ability is called: through check_permissions(), with
	 * input when the ability takes some, so filters on the result count too.
	 *
	 * @param object $ability The ability.
	 * @return callable|null
	 */
	private static function checker( $ability ) {
		if ( ! method_exists( $ability, 'check_permissions' ) ) {
			return null;
		}

		$schema = method_exists( $ability, 'get_input_schema' ) ? $ability->get_input_schema() : array();
		$input  = empty( $schema ) ? null : array();

		return static function () use ( $ability, $input ) {
			return $ability->check_permissions( $input );
		};
	}

	/**
	 * Runs a permission check as a stand-in user with the given capabilities,
	 * recording every capability WordPress is asked for, and puts the real user,
	 * the global post and the output buffers back afterwards.
	 *
	 * @param callable            $check Permission check.
	 * @param string              $role  Role of the stand-in user; empty for none.
	 * @param array<string, bool> $caps  Capabilities of the stand-in user; empty for none.
	 * @param string              $name  Ability name, kept in case the check dies.
	 * @return array{ok: bool, asked: string[], crashed: bool}
	 */
	private static function run_as( $check, $role, array $caps, $name ) {
		global $current_user, $post;

		self::$running  = array(
			'name' => $name,
			'user' => $current_user,
			'post' => $post,
		);
		static $guarded = false;
		if ( ! $guarded ) {
			// Before any other shutdown callback, so none runs as the stand-in
			// user; the shutdown function covers an exit after those hooks ran.
			add_action( 'shutdown', array( __CLASS__, 'recover' ), PHP_INT_MIN );
			register_shutdown_function( array( __CLASS__, 'recover' ) );
			$guarded = true;
		}

		// The role name is set too: checks and user_has_cap filters that look at
		// it must see the role, or they would refuse it and gate it wrongly.
		$user          = new \WP_User();
		$user->ID      = self::probe_id( $role );
		$user->roles   = '' === $role ? array() : array( $role );
		$user->caps    = '' === $role ? array() : array( $role => true );
		$user->allcaps = '' === $role ? $caps : array_merge( $caps, array( $role => true ) );
		$current_user  = $user; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a stand-in user for the check, restored below.
		$post          = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no post may decide a site-wide check; restored below.

		$asked   = array();
		$capture = static function ( $allcaps, $wanted ) use ( &$asked ) {
			foreach ( (array) $wanted as $one ) {
				if ( is_string( $one ) && '' !== $one && 'do_not_allow' !== $one && 'exist' !== $one ) {
					$asked[ $one ] = true;
				}
			}
			return $allcaps;
		};
		// WordPress catches what a permission callback throws, so the flag, not
		// the exception, records that the check tried to end the request.
		$died     = false;
		$die      = static function () use ( &$died ) {
			return static function () use ( &$died ) {
				$died = true;
				throw new \RuntimeException( 'wp_die during an ability permission check' );
			};
		};
		$handlers = array( 'wp_die_handler', 'wp_die_ajax_handler', 'wp_die_json_handler', 'wp_die_jsonp_handler', 'wp_die_xml_handler', 'wp_die_xmlrpc_handler' );

		add_filter( 'user_has_cap', $capture, PHP_INT_MAX, 2 );
		foreach ( $handlers as $handler ) {
			add_filter( $handler, $die, PHP_INT_MAX );
		}

		$level   = ob_get_level();
		$ok      = false;
		$crashed = false;
		// Discards even what PHP flushes when the check exits.
		ob_start( '__return_empty_string' );
		try {
			$ok = true === call_user_func( $check );
		} catch ( \Throwable $e ) {
			$ok = false;
		}
		$crashed = $died;
		while ( ob_get_level() > $level ) {
			ob_end_clean();
		}

		remove_filter( 'user_has_cap', $capture, PHP_INT_MAX );
		foreach ( $handlers as $handler ) {
			remove_filter( $handler, $die, PHP_INT_MAX );
		}
		$current_user  = self::$running['user']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restores the real user.
		$post          = self::$running['post']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restores the global post.
		self::$running = null;

		return array(
			'ok'      => $ok,
			'asked'   => array_keys( $asked ),
			'crashed' => $crashed,
		);
	}

	/**
	 * After a check that ended the request (exit): puts the real user back for
	 * the rest of shutdown and records the ability so it is not run again.
	 *
	 * @return void
	 */
	public static function recover() {
		if ( null === self::$running ) {
			return;
		}

		global $current_user, $post;
		$current_user = self::$running['user']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restores the real user.
		$post         = self::$running['post']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restores the global post.
		$name         = self::$running['name'];

		self::$running = null;
		self::load();
		self::$results[ $name ] = self::crashed( $name );
		self::$dirty            = true;
		self::save();
	}

	/**
	 * Records an ability whose check died, so it is not run again until
	 * WordPress or the active plugins change.
	 *
	 * @param string $name Ability name.
	 * @return array{cap: string, how: string}
	 */
	private static function crashed( $name ) {
		$crashed = get_option( self::CRASHED_KEY, array() );
		$crashed = is_array( $crashed ) ? $crashed : array();

		$crashed[ $name ] = self::environment();
		update_option( self::CRASHED_KEY, $crashed, false );

		return self::result( '', 'crashed' );
	}

	/**
	 * WordPress and the active plugins: a crash is retried once they change.
	 *
	 * @return string
	 */
	private static function environment() {
		global $wp_version;

		return md5(
			(string) wp_json_encode(
				array(
					$wp_version,
					get_option( 'active_plugins', array() ),
					is_multisite() ? get_site_option( 'active_sitewide_plugins', array() ) : array(),
				)
			)
		);
	}

	/**
	 * A result row.
	 *
	 * @param string $cap Capability, or empty.
	 * @param string $how How it was decided.
	 * @return array{cap: string, how: string}
	 */
	private static function result( $cap, $how ) {
		return array(
			'cap' => $cap,
			'how' => $how,
		);
	}

	/**
	 * Loads cached results, dropped when what they depend on has changed.
	 *
	 * @return void
	 */
	private static function load() {
		if ( null !== self::$results ) {
			return;
		}

		$cached        = get_transient( self::CACHE_KEY );
		self::$results = is_array( $cached ) && isset( $cached['sig'], $cached['results'] ) && self::signature() === $cached['sig'] && is_array( $cached['results'] )
			? $cached['results']
			: array();
	}

	/**
	 * Saves new results at the end of the request.
	 *
	 * @return void
	 */
	public static function save() {
		if ( ! self::$dirty || null === self::$results ) {
			return;
		}

		set_transient(
			self::CACHE_KEY,
			array(
				'sig'     => self::signature(),
				'results' => self::$results,
			),
			HOUR_IN_SECONDS
		);
		self::$dirty = false;
	}

	/**
	 * What the results depend on: WordPress, the active plugins and theme, the
	 * roles and the registered abilities.
	 *
	 * @return string
	 */
	private static function signature() {
		global $wp_version;

		$names = array();
		foreach ( function_exists( 'wp_get_abilities' ) ? wp_get_abilities() : array() as $ability ) {
			$names[] = (string) $ability->get_name();
		}
		sort( $names );

		return md5(
			(string) wp_json_encode(
				array(
					$wp_version,
					get_option( 'active_plugins', array() ),
					is_multisite() ? get_site_option( 'active_sitewide_plugins', array() ) : array(),
					get_stylesheet(),
					wp_roles()->roles,
					$names,
				)
			)
		);
	}
}
