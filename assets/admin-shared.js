/**
 * Shared admin helpers, jQuery-free. Loaded before admin.js and before a
 * companion admin module that is present only where the extra account controls
 * render; both read this API off window.nostalgieAdmin so neither reaches into
 * the other's closure. Native DOM only, so it carries no jQuery dependency, and
 * the notices it renders are made dismissible by its own delegated click handler
 * rather than WordPress core's jQuery pass.
 */
( function () {
	var api = window.nostalgieAdmin = window.nostalgieAdmin || {};

	// Import-flow extension points: the companion admin module fills these and
	// admin.js's import flow invokes them. Created here so one registry is shared,
	// and left untouched if a companion already created them.
	api.importPayload   = api.importPayload   || [];
	api.disclosureRules = api.disclosureRules || {};
	api.onImportLock    = api.onImportLock    || [];

	// A `"`-carrying username would break an unescaped [data-username="…"]
	// selector; escape it for the one place a username reaches a selector.
	function attrValue( username ) {
		return String( username ).replace( /"/g, '\\"' );
	}

	// Resolve a notice target given as a CSS selector, a native Element, or a
	// jQuery object (admin.js still hands jQuery objects to a few page-level slots).
	function resolveSlot( target ) {
		if ( ! target ) {
			return null;
		}
		if ( typeof target === 'string' ) {
			return document.querySelector( target );
		}
		if ( target.jquery ) {
			return target[ 0 ] || null;
		}
		if ( target.nodeType ) {
			return target;
		}
		return null;
	}

	// A WP admin notice carrying its own dismiss button (below). `inline` opts out
	// of core's hoist pass in common.js (which relocates a bare .notice to just
	// below the page heading); every control here reports into its own slot.
	function noticeMarkup( type, msg, inline ) {
		return '<div class="notice notice-' + type + ( inline ? ' inline' : '' ) +
			' is-dismissible"><p>' + msg + '</p>' +
			'<button type="button" class="notice-dismiss">' +
			'<span class="screen-reader-text">Dismiss this notice.</span></button></div>';
	}
	api.noticeMarkup = noticeMarkup;

	// Render an inline notice into its section slot. A missing slot is a no-op,
	// matching the jQuery version that bailed on an empty set.
	api.showInlineNotice = function ( target, type, msg ) {
		var slot = resolveSlot( target );
		if ( ! slot ) {
			return;
		}
		slot.innerHTML = noticeMarkup( type, msg, true );
	};

	// One account's result slot: its card's, or the page-level accounts slot when
	// no card is on the page (a delete of an account already gone, the empty state).
	api.accountResult = function ( username ) {
		var card = document.querySelector(
			'.nostalgie-account-card[data-username="' + attrValue( username ) + '"]' );
		return card
			? card.querySelector( '.nostalgie-account-result' )
			: document.getElementById( 'nostalgie-accounts-result' );
	};

	// Close every row "…" menu, except one being toggled open, and reset the
	// aria-expanded on that menu's sibling button.
	api.closeAllRowMenus = function ( except ) {
		var menus = document.querySelectorAll( '.nostalgie-row-menu' );
		for ( var i = 0; i < menus.length; i++ ) {
			var menu = menus[ i ];
			if ( menu === except ) {
				continue;
			}
			menu.setAttribute( 'hidden', 'hidden' );
			var siblings = menu.parentNode ? menu.parentNode.children : [];
			for ( var j = 0; j < siblings.length; j++ ) {
				if ( siblings[ j ] !== menu && siblings[ j ].classList &&
					siblings[ j ].classList.contains( 'nostalgie-row-menu-btn' ) ) {
					siblings[ j ].setAttribute( 'aria-expanded', 'false' );
				}
			}
		}
	};

	// What actually went wrong, in a sentence someone can act on. A request that
	// dies inside PHP reaches the browser as a bare status code with no usable
	// body, so the code is most of what there is to go on, and naming it beats
	// "request failed" because it separates "your session went stale" from "the
	// server fell over" from "the network dropped" — three different next steps.
	// `xhr` is anything carrying a numeric `.status`: a jQuery jqXHR, or a small
	// object the fetch callers synthesize from a Response.
	api.ajaxErrorMessage = function ( xhr, textStatus ) {
		var status = ( xhr && xhr.status ) || 0;
		if ( textStatus === 'timeout' ) {
			return 'The server did not answer in time.';
		}
		// A request that never got a response at all reports status 0.
		if ( ! status ) {
			return 'Could not reach the server: the connection dropped, or something in front of it blocked the request.';
		}
		if ( status === 403 ) {
			return 'The server rejected the request (HTTP 403). Your session has probably expired: reload this page and try again.';
		}
		if ( status === 413 ) {
			return 'The server refused the request as too large (HTTP 413).';
		}
		if ( status >= 500 ) {
			return 'The server hit an error (HTTP ' + status + '), which usually means PHP ran out of time or memory, or a proxy in front of it cut the request off. Your server error log may have more detail.';
		}
		return 'The server answered HTTP ' + status + ( xhr.statusText ? ' (' + xhr.statusText + ')' : '' ) + '.';
	};

	// One delegated dismiss handler for every notice this API renders, in place of
	// core's jQuery makeNoticesDismissible pass. Core skips a notice that already
	// carries a .notice-dismiss, so the button in noticeMarkup never doubles up.
	document.addEventListener( 'click', function ( e ) {
		var target = e.target;
		var btn = target && target.closest ? target.closest( '.notice-dismiss' ) : null;
		if ( ! btn ) {
			return;
		}
		var notice = btn.closest( '.notice' );
		if ( notice && notice.parentNode ) {
			notice.parentNode.removeChild( notice );
		}
	} );
}() );
