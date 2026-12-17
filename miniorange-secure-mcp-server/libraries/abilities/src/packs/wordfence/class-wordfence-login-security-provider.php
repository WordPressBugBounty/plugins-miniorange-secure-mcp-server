<?php
/**
 * Execute callback for the Wordfence two-factor coverage ability.
 *
 * Reads Wordfence Login Security's own enrollment records through its public
 * controller; it never reads or returns 2FA secrets, recovery codes or emails.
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
 * Class Wordfence_Login_Security_Provider
 */
class Wordfence_Login_Security_Provider {

	/**
	 * Most users examined per call, to bound the work on large sites.
	 */
	const MAX_USERS = 500;

	/**
	 * Pseudo-role Wordfence Login Security uses for network super admins.
	 */
	const SUPER_ADMIN = 'super-admin';

	/**
	 * Roles checked when none are given.
	 *
	 * @return string[]
	 */
	private static function default_roles() {
		$roles = array( 'administrator', 'editor' );
		if ( is_multisite() ) {
			array_unshift( $roles, self::SUPER_ADMIN );
		}

		return $roles;
	}

	/**
	 * Privileged users without two-factor authentication.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function get_2fa_coverage( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		$roles = isset( $input['roles'] ) && is_array( $input['roles'] ) ? array_values( array_filter( array_map( 'sanitize_key', $input['roles'] ) ) ) : array();
		$roles = empty( $roles ) ? self::default_roles() : array_slice( array_unique( $roles ), 0, 10 );

		// Super admin is not a role, so Wordfence Login Security treats it as a
		// pseudo-role on multisite; do the same so network admins are counted.
		$known = array_keys( wp_roles()->get_names() );
		if ( is_multisite() ) {
			$known[] = self::SUPER_ADMIN;
		}
		$roles = array_values( array_intersect( $roles, $known ) );
		if ( empty( $roles ) ) {
			return Wordfence_Support::error(
				'invalid_roles',
				sprintf(
					/* translators: %s: comma-separated role slugs. */
					__( 'None of those roles exist on this site. Available roles: %s.', 'mosmcp-abilities' ),
					implode( ', ', $known )
				),
				Site_Support::CAUSE_INVALID_INPUT
			);
		}

		if ( ! class_exists( '\WordfenceLS\Controller_Users' ) || ! class_exists( '\WordfenceLS\Controller_Settings' ) ) {
			return Wordfence_Support::error(
				'login_security_unavailable',
				__( 'Wordfence Login Security, which provides two-factor authentication, is not loaded on this site, so 2FA coverage cannot be checked.', 'mosmcp-abilities' ),
				Site_Support::CAUSE_HOST_ENVIRONMENT
			);
		}

		return Wordfence_Support::guarded(
			static function () use ( $roles ) {
				$controller = \WordfenceLS\Controller_Users::shared();
				$enabled    = (bool) \WordfenceLS\Controller_Settings::shared()->is_2fa_enabled();
				$site_roles = array_values( array_diff( $roles, array( self::SUPER_ADMIN ) ) );
				$users      = array();

				if ( in_array( self::SUPER_ADMIN, $roles, true ) ) {
					foreach ( get_super_admins() as $login ) {
						$user = get_user_by( 'login', $login );
						if ( $user instanceof \WP_User ) {
							$users[ $user->ID ] = $user;
						}
					}
				}
				if ( ! empty( $site_roles ) ) {
					$found = get_users(
						array(
							'role__in' => $site_roles,
							'number'   => self::MAX_USERS + 1,
							'orderby'  => 'ID',
							'fields'   => 'all',
						)
					);
					foreach ( $found as $user ) {
						$users[ $user->ID ] = $user;
					}
				}
				ksort( $users );
				$users = array_values( $users );

				$truncated = count( $users ) > self::MAX_USERS;
				$users     = array_slice( $users, 0, self::MAX_USERS );
				$without   = array();
				$covered   = 0;

				foreach ( $users as $user ) {
					$has_2fa = $enabled && (bool) $controller->has_2fa_active( $user );
					$passkey = method_exists( $controller, 'has_passkey_active' ) && (bool) $controller->has_passkey_active( $user );

					if ( $has_2fa || $passkey ) {
						++$covered;
						continue;
					}

					$user_roles = array_values( array_map( 'sanitize_key', (array) $user->roles ) );
					if ( is_multisite() && is_super_admin( $user->ID ) ) {
						$user_roles[] = self::SUPER_ADMIN;
					}

					$without[] = array(
						'user_id'      => (int) $user->ID,
						'login'        => sanitize_user( $user->user_login ),
						'display_name' => sanitize_text_field( $user->display_name ),
						'roles'        => $user_roles,
						'required'     => $enabled && (bool) $controller->requires_2fa( $user ),
						'can_enroll'   => (bool) $controller->can_activate_2fa( $user ),
					);
				}

				$checked = count( $users );
				$notes   = array();

				if ( ! $enabled ) {
					$notes[] = __( 'Two-factor authentication is switched off in Wordfence Login Security, so no account is protected by it.', 'mosmcp-abilities' );
				}
				if ( ! empty( $without ) ) {
					$notes[] = __( 'Each listed user turns on 2FA from their own profile under Wordfence > Login Security. Requiring 2FA for a role is set under Login Security > Settings.', 'mosmcp-abilities' );
				}
				if ( $truncated ) {
					$notes[] = sprintf(
						/* translators: %d: maximum users checked. */
						__( 'Only the first %d matching users were checked. Narrow the roles to see the rest.', 'mosmcp-abilities' ),
						self::MAX_USERS
					);
				}

				return array(
					'two_factor_enabled' => $enabled,
					'roles_checked'      => $roles,
					'users_checked'      => $checked,
					'users_with_2fa'     => $covered,
					'coverage_percent'   => $checked > 0 ? (int) round( $covered / $checked * 100 ) : 100,
					'users_without_2fa'  => $without,
					'notes'              => $notes,
				);
			}
		);
	}
}
