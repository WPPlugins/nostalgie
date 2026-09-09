/**
 * Casual-save friction for imported media, the part CSS and markup attributes
 * cannot reach: the browser's right-click menu.
 *
 * `controlsList="nodownload"` removes the download item from the player's own
 * controls overlay and nothing else; "Save Video As…" / "Save Image As…" live in
 * the page context menu, which only a cancelled `contextmenu` event suppresses.
 *
 * This is a DETERRENT, not a security control. The media URL is in the element's
 * src, so View Source still reaches the file; the real protection is the
 * server-side gate (signed/nonce tokens plus the uploads deny rule). Treat it as
 * the difference between two clicks and a deliberate act, nothing more.
 *
 * ONE delegated listener on the document, rather than one per element: a post
 * can render a whole carousel, media arrives inside markup this file never sees
 * rendered, and a listener per element would have to be re-bound on every
 * change. Delegation also means the handler costs nothing until someone
 * right-clicks.
 *
 * Scoped to imported media only. Cancelling `contextmenu` document-wide would
 * take the menu away from the surrounding page, which is not this plugin's to
 * decide.
 */
( function () {
	'use strict';

	document.addEventListener( 'contextmenu', function ( event ) {
		var target = event.target;

		if ( ! target || typeof target.closest !== 'function' ) {
			return;
		}

		// The wrapper, not the media element, so the padding and any layout
		// chrome around a carousel slide are covered too.
		if ( target.closest( '.nostalgie-media' ) ) {
			event.preventDefault();
		}
	} );
} )();

/**
 * Prev/next navigation for the CSS scroll-strip carousel
 * (.nostalgie-media--scroll). CSS cannot scroll a container on click, so this
 * injects two real <button> elements — first and last children of the strip,
 * styled by frontend.scss — and scrolls on click:
 *
 *   - clicking (or activating by keyboard, or tapping) a button advances the strip
 *     by one view in that direction; smoothly, or instantly under
 *     prefers-reduced-motion;
 *   - a button gets the [hidden] attribute when the strip is at that end, so the
 *     control only shows a direction there is room to go.
 *
 * The buttons are real, focusable, and class-hooked (.nostalgie-nav +
 * --prev/--next) so a theme can restyle them or replace their contents.
 */
( function () {
	'use strict';

	var reduceMotion =
		window.matchMedia &&
		window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;

	// Chevron built as a real SVG node (not innerHTML) so it is inert markup and
	// inherits `color` via currentColor.
	function chevron( dir ) {
		var svg = document.createElementNS( 'http://www.w3.org/2000/svg', 'svg' );
		svg.setAttribute( 'viewBox', '0 0 24 24' );
		svg.setAttribute( 'fill', 'none' );
		svg.setAttribute( 'stroke', 'currentColor' );
		svg.setAttribute( 'stroke-width', '2.5' );
		svg.setAttribute( 'stroke-linecap', 'round' );
		svg.setAttribute( 'stroke-linejoin', 'round' );
		svg.setAttribute( 'aria-hidden', 'true' );
		var line = document.createElementNS( 'http://www.w3.org/2000/svg', 'polyline' );
		line.setAttribute( 'points', dir < 0 ? '15 18 9 12 15 6' : '9 18 15 12 9 6' );
		svg.appendChild( line );
		return svg;
	}

	function makeButton( dir ) {
		var btn = document.createElement( 'button' );
		btn.type = 'button';
		btn.className = 'nostalgie-nav ' + ( dir < 0 ? 'nostalgie-nav--prev' : 'nostalgie-nav--next' );
		btn.setAttribute( 'aria-label', dir < 0 ? 'Previous' : 'Next' );
		btn.appendChild( chevron( dir ) );
		return btn;
	}

	function bindStrip( strip ) {
		var prev = makeButton( -1 );
		var next = makeButton( 1 );
		strip.insertBefore( prev, strip.firstChild );
		strip.appendChild( next );

		// Advance one view per click / tap / keypress. Scroll to an ABSOLUTE slide
		// offset (never a relative scrollBy, which accumulates rounding drift over
		// repeated presses) and drop scroll-snap for the length of the scroll:
		// `scroll-snap-type: mandatory` can cancel or reverse a programmatic smooth
		// scroll mid-flight (WebKit, older Blink), which is what makes a nav button
		// look dead. The target is itself a snap point, so restoring snap once the
		// scroll settles moves nothing; a manual flick keeps snapping throughout.
		var snapTimer = null;
		function step( dir ) {
			var view = strip.clientWidth;
			var max  = strip.scrollWidth - view;
			var i    = Math.round( strip.scrollLeft / view ) + dir;
			var left = Math.max( 0, Math.min( max, i * view ) );
			strip.style.scrollSnapType = 'none';
			strip.scrollTo( { left: left, behavior: reduceMotion ? 'auto' : 'smooth' } );
			if ( snapTimer ) {
				clearTimeout( snapTimer );
			}
			snapTimer = window.setTimeout( function () {
				strip.style.scrollSnapType = '';
			}, 600 );
		}
		prev.addEventListener( 'click', function () { step( -1 ); } );
		next.addEventListener( 'click', function () { step( 1 ); } );

		function update() {
			var max = strip.scrollWidth - strip.clientWidth;
			prev.hidden = strip.scrollLeft <= 1;
			next.hidden = strip.scrollLeft >= max - 1;
		}
		strip.addEventListener( 'scroll', update, { passive: true } );
		window.addEventListener( 'resize', update );

		// A slide's media can widen the strip after this runs, so re-check which
		// ends are reachable as each image/video lays out — otherwise `next` can
		// latch hidden on a strip that only became scrollable once its media
		// settled, leaving a live carousel with a dead control.
		var media = strip.querySelectorAll( 'img, video' );
		for ( var m = 0; m < media.length; m++ ) {
			media[ m ].addEventListener( 'load', update );
			media[ m ].addEventListener( 'loadedmetadata', update );
		}
		update();
	}

	function init() {
		var strips = document.querySelectorAll( '.nostalgie-media--scroll' );
		for ( var i = 0; i < strips.length; i++ ) {
			bindStrip( strips[ i ] );
		}
	}

	if ( document.readyState !== 'loading' ) {
		init();
	} else {
		document.addEventListener( 'DOMContentLoaded', init );
	}
} )();
