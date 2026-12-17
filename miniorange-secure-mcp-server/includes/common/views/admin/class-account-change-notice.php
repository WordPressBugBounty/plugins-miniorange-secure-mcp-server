<?php
/**
 * Asks whether a new password should sign the user's AI apps out, and notes what
 * a new role does to them.
 *
 * @package Miniorange_Secure_MCP_Server
 */

namespace MoSMCP\Common\Views\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use MoSMCP\Common\Services\OAuth\Account_Revocation;

/**
 * Class Account_Change_Notice
 *
 * A password change signs the user's AI apps out (Account_Revocation). Where the
 * password is set on a screen, the person chooses: the profile and Edit User
 * screens ask in a popup when the form is saved with a new password, and the
 * reset-password form has a checkbox. Signing out is the default on both, and
 * also when the choice was never sent (no script, another form, WP-CLI, code).
 *
 * A role change keeps the apps connected with the new role's abilities, which
 * Edit User notes under Role.
 *
 * Only users with a connected app are asked: on any of their sites for the
 * password, since it signs them out on every site, on this site for the role.
 */
class Account_Change_Notice {

	/**
	 * Form field carrying the choice: "1" signs the AI apps out, "0" keeps them.
	 */
	const FIELD = 'mosmcp_ai_signout';

	/**
	 * Script and stylesheet handle for the profile screens' popup.
	 */
	const HANDLE = 'mosmcp-password-change-prompt';

	/**
	 * Hooks the profile screens and the reset-password form.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_profile_assets' ) );
		// Both are the last checks before the password is saved, so the choice is
		// known when it changes, and is not recorded for a save that fails.
		add_action( 'user_profile_update_errors', array( __CLASS__, 'read_profile_choice' ), PHP_INT_MAX, 3 );
		add_action( 'login_enqueue_scripts', array( __CLASS__, 'enqueue_reset_style' ) );
		add_action( 'resetpass_form', array( __CLASS__, 'render_reset_choice' ) );
		add_action( 'validate_password_reset', array( __CLASS__, 'read_reset_choice' ), PHP_INT_MAX, 2 );
	}

	/**
	 * Adds space below the sign-out checkbox on the reset-password form.
	 *
	 * Added to WordPress's own login stylesheet, on the reset screen only.
	 *
	 * @return void
	 */
	public static function enqueue_reset_style() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks the screen to style.
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		if ( 'rp' !== $action && 'resetpass' !== $action ) {
			return;
		}

		// WordPress removes the bottom margin of the form's paragraphs.
		wp_add_inline_style( 'login', '#login form p.mosmcp-ai-signout{margin-bottom:16px}' );
	}

	/**
	 * Adds the password popup and the Role note to the profile and Edit User screens.
	 *
	 * @param string $hook_suffix Current admin page.
	 * @return void
	 */
	public static function enqueue_profile_assets( $hook_suffix ) {
		if ( 'profile.php' !== $hook_suffix && 'user-edit.php' !== $hook_suffix ) {
			return;
		}

		// Set by wp-admin/user-edit.php, which profile.php and the Network Admin screens include.
		global $user_id;
		$profile_user_id = (int) $user_id;
		if ( $profile_user_id <= 0 || ! current_user_can( 'edit_user', $profile_user_id ) ) {
			return;
		}

		if ( self::has_apps_on_any_site( $profile_user_id ) ) {
			self::enqueue_password_prompt();
		}

		// A role belongs to one site, so only this site's clients are affected. The Role
		// row is shown when editing someone else on a site, not on your own profile or
		// in the Network Admin.
		$role_row = ! ( defined( 'IS_PROFILE_PAGE' ) && IS_PROFILE_PAGE ) && ! is_network_admin();
		if ( $role_row && Account_Revocation::has_working_apps( $profile_user_id ) ) {
			$note = sprintf(
				/* translators: %s: plugin name. */
				__( 'Changing the role also changes what this user\'s connected AI clients can do: they get the abilities the new role has in %s.', 'miniorange-secure-mcp-server' ),
				__( 'miniOrange Secure MCP Server', 'miniorange-secure-mcp-server' )
			);

			// The Role row has no hook of its own, so a line of script places the note
			// and ties it to the field for screen readers.
			wp_add_inline_script(
				'user-profile',
				sprintf(
					'document.addEventListener("DOMContentLoaded",function(){var c=document.querySelector(".user-role-wrap td");if(!c){return;}var p=document.createElement("p");p.className="description";p.id="mosmcp-role-note";p.textContent=%s;c.appendChild(p);var r=document.getElementById("role");if(r){r.setAttribute("aria-describedby",((r.getAttribute("aria-describedby")||"")+" mosmcp-role-note").trim());}});',
					wp_json_encode( $note )
				)
			);
		}
	}

	/**
	 * Saving the profile or Edit User form: keep the AI apps connected if the popup
	 * was answered that way. Without an answer the password change signs them out.
	 *
	 * Runs last of the form's checks: a save with an error changes nothing, so no
	 * choice is recorded for it.
	 *
	 * @param \WP_Error $errors Errors found in the form.
	 * @param bool      $update Whether an existing user is being saved.
	 * @param \stdClass $user   User data being saved.
	 * @return void
	 */
	public static function read_profile_choice( $errors, $update, $user ) {
		if ( ! $update || ! is_object( $user ) || empty( $user->ID ) || ( $errors instanceof \WP_Error && $errors->has_errors() ) ) {
			return;
		}
		$profile_user_id = (int) $user->ID;

		// WordPress has checked this nonce already, before saving the form.
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'update-user_' . $profile_user_id ) ) {
			return;
		}

		if ( self::chose_to_keep() ) {
			Account_Revocation::keep_connected_on_password_change( $profile_user_id );
		}
	}

	/**
	 * Prints the sign-out checkbox on the reset-password form, ticked.
	 *
	 * @param \WP_User $user User whose password is being reset.
	 * @return void
	 */
	public static function render_reset_choice( $user ) {
		if ( ! $user instanceof \WP_User || ! self::has_apps_on_any_site( $user->ID ) ) {
			return;
		}

		// The hidden "0" is sent when the box is unticked; a ticked box comes later and wins.
		$label = sprintf(
			/* translators: %s: plugin name, shown in bold. */
			esc_html__( 'Also sign out my AI clients connected through %s', 'miniorange-secure-mcp-server' ),
			'<strong>' . esc_html__( 'miniOrange Secure MCP Server', 'miniorange-secure-mcp-server' ) . '</strong>'
		);

		// Ticked, unless the form is shown again (after an error) with the box unticked.
		printf(
			'<p class="mosmcp-ai-signout"><input type="hidden" name="%1$s" value="0" /><label><input type="checkbox" name="%1$s" value="1"%2$s /> %3$s</label></p>',
			esc_attr( self::FIELD ),
			checked( ! self::chose_to_keep(), true, false ),
			wp_kses( $label, array( 'strong' => array() ) )
		);
	}

	/**
	 * Submitting the reset-password form: keep the AI apps connected if the box was unticked.
	 *
	 * Fires once WordPress has checked the reset key, before it sets the new password.
	 * Runs last, so a reset that another check stops records no choice.
	 *
	 * @param \WP_Error $errors Reset errors.
	 * @param \WP_User  $user   User whose password is being reset.
	 * @return void
	 */
	public static function read_reset_choice( $errors, $user ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The reset key, checked by WordPress, protects this form.
		if ( ! $user instanceof \WP_User || empty( $_POST['pass1'] ) || ( $errors instanceof \WP_Error && $errors->has_errors() ) ) {
			return;
		}

		if ( self::chose_to_keep() ) {
			Account_Revocation::keep_connected_on_password_change( $user->ID );
		}
	}

	/**
	 * Queues the popup that asks, on saving a new password, whether to sign out the AI apps.
	 *
	 * @return void
	 */
	private static function enqueue_password_prompt() {
		$version = static function ( $path ) {
			$file = MOSMCP_PLUGIN_DIR . $path;
			return file_exists( $file ) ? (string) filemtime( $file ) : MOSMCP_VERSION;
		};

		wp_enqueue_style(
			self::HANDLE,
			plugins_url( 'views/public/css/password-change-prompt.css', MOSMCP_PLUGIN_FILE ),
			array( 'dashicons' ),
			$version( 'views/public/css/password-change-prompt.css' )
		);
		wp_enqueue_script(
			self::HANDLE,
			plugins_url( 'views/public/js/password-change-prompt.js', MOSMCP_PLUGIN_FILE ),
			array( 'user-profile' ),
			$version( 'views/public/js/password-change-prompt.js' ),
			true
		);

		wp_localize_script(
			self::HANDLE,
			'mosmcpPasswordPrompt',
			array(
				'field'   => self::FIELD,
				'title'   => __( 'Also sign out AI clients?', 'miniorange-secure-mcp-server' ),
				/* translators: %s: plugin name, shown in bold. */
				'message' => __( 'AI clients connected through %s for this user will need to be reconnected.', 'miniorange-secure-mcp-server' ),
				'plugin'  => __( 'miniOrange Secure MCP Server', 'miniorange-secure-mcp-server' ),
				'signOut' => __( 'Sign out AI clients', 'miniorange-secure-mcp-server' ),
				'keep'    => __( 'Keep connected', 'miniorange-secure-mcp-server' ),
				'close'   => __( 'Close and go back to the form', 'miniorange-secure-mcp-server' ),
			)
		);
	}

	/**
	 * Whether the submitted form chose to keep the AI apps connected.
	 *
	 * @return bool
	 */
	private static function chose_to_keep() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked by each caller.
		return isset( $_POST[ self::FIELD ] ) && '0' === sanitize_text_field( wp_unslash( $_POST[ self::FIELD ] ) );
	}

	/**
	 * Whether the user has a connected AI client on any of their sites. A password
	 * change signs them out on every site of a network, and each site keeps its own.
	 *
	 * Only sites the user belongs to are looked at, so a super admin's client on a
	 * site they are not a member of is missed: no question is asked, and the
	 * password change signs it out, the default.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private static function has_apps_on_any_site( $user_id ) {
		if ( Account_Revocation::has_working_apps( $user_id ) ) {
			return true;
		}
		if ( ! is_multisite() ) {
			return false;
		}

		$current = get_current_blog_id();
		foreach ( array_keys( get_blogs_of_user( $user_id ) ) as $site_id ) {
			if ( (int) $site_id === $current ) {
				continue;
			}

			switch_to_blog( (int) $site_id );
			$found = Account_Revocation::has_working_apps( $user_id );
			restore_current_blog();

			if ( $found ) {
				return true;
			}
		}

		return false;
	}
}
