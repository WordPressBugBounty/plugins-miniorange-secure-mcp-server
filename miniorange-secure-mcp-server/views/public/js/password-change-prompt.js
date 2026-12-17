/**
 * Profile and Edit User screens: when the form is saved with a new password, asks
 * whether to sign out the AI apps connected through miniOrange Secure MCP Server.
 *
 * The answer goes in a hidden field ("1" sign out, "0" keep). Without this script
 * the field is not sent, and the password change signs the apps out.
 */
( function () {
	'use strict';

	var data = window.mosmcpPasswordPrompt;
	var form = document.getElementById( 'your-profile' );
	if ( ! data || ! form || 'function' !== typeof window.HTMLDialogElement ) {
		return;
	}

	var field = document.createElement( 'input' );
	field.type = 'hidden';
	field.name = data.field;
	field.value = '1';
	form.appendChild( field );

	var decided = false;
	var submitter = null;
	var dialog = buildDialog();

	// A page restored by Back keeps its script state: ask again on the next save.
	window.addEventListener( 'pageshow', function ( event ) {
		if ( event.persisted ) {
			reset();
		}
	} );

	// Asks on the save button's click (Enter in a field clicks it too), caught on the
	// way down, before WordPress's own click handlers on the button. Closing the popup
	// then leaves the form as it was, with its "unsaved changes" warnings.
	form.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( 'button, input' );
		var pass = document.getElementById( 'pass1' );
		// WordPress trims the password, so one of only spaces changes nothing: no need to ask.
		if ( decided || ! button || 'submit' !== button.type || button.form !== form || ! pass || pass.disabled || '' === pass.value.trim() ) {
			return;
		}

		event.preventDefault();
		event.stopPropagation();
		submitter = button;
		dialog.showModal();
	}, true );

	// Another script stopped the save that followed the choice: the next click on the
	// button asks again. The answer stays in the field for a script that sends the
	// form itself once its own check is done.
	var submitted = false;
	form.addEventListener( 'submit', function ( event ) {
		submitted = true;
		if ( ! decided ) {
			return;
		}
		window.setTimeout( function () {
			if ( event.defaultPrevented ) {
				decided = false;
			}
		}, 0 );
	} );

	function reset() {
		decided = false;
		field.value = '1';
	}

	function buildDialog() {
		var el = element( 'dialog', 'mosmcp-password-prompt' );
		el.setAttribute( 'aria-labelledby', 'mosmcp-password-prompt-title' );
		el.setAttribute( 'aria-describedby', 'mosmcp-password-prompt-message' );

		var main = element( 'div', 'mosmcp-password-prompt-main' );
		var logo = element( 'span', 'mosmcp-password-prompt-logo' );
		logo.setAttribute( 'aria-hidden', 'true' );

		var content = element( 'div', 'mosmcp-password-prompt-content' );
		var title = element( 'h2', '', data.title );
		title.id = 'mosmcp-password-prompt-title';
		var message = element( 'p' );
		message.id = 'mosmcp-password-prompt-message';
		appendMessage( message, data.message, data.plugin );
		content.appendChild( title );
		content.appendChild( message );

		// Closing (this button or Escape) saves nothing and goes back to the form.
		var close = element( 'button', 'mosmcp-password-prompt-close' );
		close.type = 'button';
		close.setAttribute( 'aria-label', data.close );
		var icon = element( 'span', 'dashicons dashicons-no-alt' );
		icon.setAttribute( 'aria-hidden', 'true' );
		close.appendChild( icon );
		close.addEventListener( 'click', function () {
			el.close();
		} );

		main.appendChild( logo );
		main.appendChild( content );
		main.appendChild( close );

		var actions = element( 'div', 'mosmcp-password-prompt-actions' );
		actions.appendChild( choice( data.keep, 'button', false ) );
		var signOut = choice( data.signOut, 'button button-primary', true );
		signOut.autofocus = true;
		actions.appendChild( signOut );

		el.appendChild( main );
		el.appendChild( actions );
		document.body.appendChild( el );

		return el;
	}

	// The message with the plugin name, in bold, where the translation puts %s (or %1$s).
	function appendMessage( parent, text, name ) {
		var match = /%(?:1\$)?s/.exec( text );
		if ( ! match ) {
			parent.textContent = text;
			return;
		}
		parent.appendChild( document.createTextNode( text.slice( 0, match.index ) ) );
		parent.appendChild( element( 'strong', '', name ) );
		parent.appendChild( document.createTextNode( text.slice( match.index + match[ 0 ].length ) ) );
	}

	function element( tag, className, text ) {
		var el = document.createElement( tag );
		if ( className ) {
			el.className = className;
		}
		if ( text ) {
			el.textContent = text;
		}
		return el;
	}

	function choice( label, className, signOut ) {
		var el = element( 'button', className, label );
		el.type = 'button';
		el.addEventListener( 'click', function () {
			choose( signOut );
		} );
		return el;
	}

	function choose( signOut ) {
		field.value = signOut ? '1' : '0';
		decided = true;
		dialog.close();

		// The same click as before, now with WordPress's handlers: it saves the form.
		// If a click handler stopped it (an "Are you sure?" answered Cancel), no submit
		// followed, and the next click asks again.
		submitted = false;
		submitter.click();
		if ( ! submitted ) {
			decided = false;
		}
	}
} )();
