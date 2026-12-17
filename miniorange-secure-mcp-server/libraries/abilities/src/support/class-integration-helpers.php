<?php
/**
 * Permission and confirmation helpers shared by the third-party integration packs.
 *
 * @package Mosmcp_Abilities_Library
 */

namespace MoSMCP\Abilities\Support;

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
 * Class Integration_Helpers
 */
class Integration_Helpers {

	/**
	 * The extra permission gate ANDed after manage_options for network-wide plugins.
	 *
	 * Security and backup plugins act on the whole network on multisite, so only
	 * a network administrator may drive them there.
	 *
	 * @return callable
	 */
	public static function network_gate() {
		return static function ( $input ) {
			unset( $input );

			return ! is_multisite() || current_user_can( 'manage_network' );
		};
	}

	/**
	 * Refuses a reversible change that was not explicitly confirmed.
	 *
	 * Site_Support::require_confirm() words its refusal as "cannot be undone",
	 * which is untrue for a scan, a backup or a schedule change; this variant
	 * states the effect without overstating it.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @param string               $what  What the change does.
	 * @param string               $code  Error code.
	 * @return WP_Error|null
	 */
	public static function require_confirm( array $input, $what, $code = 'mosmcp_confirmation_required' ) {
		if ( isset( $input['confirm'] ) && true === $input['confirm'] ) {
			return null;
		}

		return Site_Support::error(
			$code,
			sprintf(
				/* translators: %s: description of the change. */
				__( 'This changes the site: %s. Tell the person what will happen, and call again with confirm set to true only once they have agreed.', 'mosmcp-abilities' ),
				$what
			),
			Site_Support::CAUSE_CONFIRMATION_REQUIRED,
			true
		);
	}
}
