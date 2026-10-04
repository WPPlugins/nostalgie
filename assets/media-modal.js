/**
 * Make the wp-admin Media Library grid + attachment-details modal display
 * nostalgie media, which is denied on disk (MediaGuard) so the raw uploads
 * URLs WordPress renders client-side (from wp_prepare_attachment_for_js) 403 →
 * blank tiles / broken players. The server can't gate those URLs in place, for
 * images data.sizes[].url and for video data.url are the values "Insert into
 * post" bakes into post content, where a time-limited signed URL would later
 * 403. So MediaLibrary::filter_prepare_for_js carries gated display URLs in CUSTOM
 * model fields (nostalgieThumb / nostalgieLarge / nostalgiePlayer) and this
 * script swaps the rendered <img>/<video> to them after each Backbone media
 * view renders, leaving the insert URLs untouched.
 *
 * It also restores a working image Download link, which core renders only when
 * data.can.save (the update nonce MediaGuard withholds) so it is otherwise
 * absent, and which core points at the denied raw path anyway. Ours points at
 * the gated original file and hands that URL to the browser and nothing else:
 * no endpoint of its own, no transfer of its own (see addDownload).
 *
 * The Copy button beside the Block markup and Shortcode fields is the one
 * thing here that patches no core view: both fields are server-rendered
 * through attachment_fields_to_edit, so this only carries whichever value to
 * the clipboard (see copyFieldValue).
 *
 * Enqueued only on screens that load the media library (upload.php, post
 * editors); guards on wp.media so it's inert if the views aren't present.
 */
( function ( $ ) {
	if ( ! window.wp || ! wp.media || ! wp.media.view || ! wp.media.view.Attachment ) {
		return;
	}

	// Every imported thumbnail is its own MediaEndpoint request (the file is
	// denied on disk, so the raw uploads URL 403s), and each one is a full
	// WordPress load. The grid renders a whole page of tiles at once, so setting
	// their gated src all at once fires a burst of PHP requests that shared hosts
	// (Bluehost among them) answer with 429 Too Many Requests, leaving the
	// overflow tiles broken. Cap how many are in flight so the grid paces itself
	// under the limit.
	var MAX_INFLIGHT = 4;
	var inflight     = 0;
	var pending      = [];

	// 1x1 transparent GIF. Parking a tile on it hides the broken raw-403 icon
	// while it waits its turn AND aborts the raw uploads request core just fired,
	// since assigning a new src cancels the pending load.
	var BLANK = 'data:image/gif;base64,R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==';

	function pump() {
		while ( inflight < MAX_INFLIGHT && pending.length ) {
			var img  = pending.shift();
			var want = img.getAttribute( 'data-nostalgie-src' );
			// No target, or already showing it: free the slot without spending a
			// request. Do NOT gate on img.isConnected here: Backbone renders a
			// tile's element detached and inserts it afterwards, so at swap time
			// every image looks disconnected, and skipping those would blank the
			// whole grid.
			if ( ! want || img.getAttribute( 'src' ) === want ) {
				img.removeAttribute( 'data-nostalgie-queued' );
				continue;
			}
			inflight++;
			loadOne( img, want );
		}
	}

	function loadOne( img, want ) {
		var settled = false;
		function done() {
			if ( settled ) {
				return;
			}
			settled = true;
			img.removeEventListener( 'load', done );
			img.removeEventListener( 'error', done );
			img.removeAttribute( 'data-nostalgie-queued' );
			inflight--;
			pump();
		}
		img.addEventListener( 'load', done );
		img.addEventListener( 'error', done );
		img.src = want;
	}

	// Take over one <img>: record the gated URL it wants and enqueue the load,
	// unless it already shows or is already waiting for that URL. The gated URL
	// for a given attachment is stable within its nonce/token window, so a
	// re-render of the same tile resolves to the same want and no-ops here.
	function queueImage( img, url ) {
		if ( ! url || img.getAttribute( 'src' ) === url ) {
			return;
		}
		img.setAttribute( 'data-nostalgie-src', url );
		if ( img.getAttribute( 'data-nostalgie-queued' ) ) {
			return;
		}
		img.setAttribute( 'data-nostalgie-queued', '1' );
		if ( img.getAttribute( 'src' ) !== BLANK ) {
			img.src = BLANK;
		}
		pending.push( img );
		pump();
	}

	// Video: replace the broken player (the raw .mp4 source is denied → "Format
	// not supported") with a native <video> on the gated URL, keeping the poster.
	function swapVideo( view ) {
		var model = view.model;
		if ( ! model || model.get( 'type' ) !== 'video' ) {
			return;
		}
		var src = model.get( 'nostalgiePlayer' );
		if ( ! src ) {
			return;
		}
		var $video = view.$el.find( 'video' ).first();
		if ( ! $video.length ) {
			return;
		}
		var $target = $video.closest( '.mejs-container' );
		if ( ! $target.length ) {
			$target = $video.closest( '.wp-video' );
		}
		if ( ! $target.length ) {
			$target = $video;
		}
		var img    = model.get( 'image' );
		var poster = img && img.src ? img.src : '';
		var $new   = $( '<video class="nostalgie-player" controls preload="metadata"></video>' )
			// Core's .details-image box: centered, and in the two-column frame
			// capped above the actions (the % resolves only where the parent has
			// a height, so the sidebar player is unaffected).
			.css( {
				display: 'block',
				margin: '0 auto 12px',
				maxWidth: '100%',
				maxHeight: 'calc(100% - 56px)',
				height: 'auto'
			} )
			.attr( 'src', src );
		if ( poster ) {
			$new.attr( 'poster', poster );
		}
		$target.replaceWith( $new );
	}

	// Image: point the rendered <img> at a gated URL. The two-column detail image
	// gets the larger variant; grid tiles / sidebar get the thumbnail. The load
	// goes through queueImage, which throttles the burst so a scrolled-in page of
	// tiles can't trip the host's request-rate limit; re-renders within a token
	// window resolve to the same URL and no-op.
	function swapImage( view ) {
		var model = view.model;
		if ( ! model || model.get( 'type' ) !== 'image' ) {
			return;
		}
		var large = model.get( 'nostalgieLarge' );
		var thumb = model.get( 'nostalgieThumb' );
		if ( ! large && ! thumb ) {
			return;
		}
		view.$el.find( 'img.details-image' ).each( function () {
			queueImage( this, large || thumb );
		} );
		view.$el.find( '.thumbnail img' ).not( '.details-image' ).each( function () {
			queueImage( this, thumb || large );
		} );
	}

	// Remove the "File URL" row. It offers data.url to be copied, which for
	// imported media is the raw uploads path MediaGuard denies, so it 403s
	// wherever it is pasted. The row holds the input AND the copy button, so
	// removing it removes both.
	//
	// Core hardcodes this row in its Underscore template with no filter and no
	// per-attachment class, so there is no documented way to do it. The
	// replacement Post URL is added server-side through attachment_fields_to_edit
	// (MediaLibrary::filter_attachment_fields), which is why nothing here builds
	// or rewrites a URL.
	function removeUrlField( view ) {
		var model = view.model;
		if ( ! model || ! model.get( 'nostalgieMedia' ) ) {
			return;
		}
		view.$el.find( '.setting[data-setting="url"]' ).remove();

		// MediaLibrary blanks core's "Required fields are marked *" via the
		// documented wp_required_field_message filter, but core wraps that call
		// in a <p> it emits regardless, so an empty paragraph is left behind
		// holding its own margins open. Drop the emptied wrapper.
		view.$el.find( '.media-types-required-info' ).filter( function () {
			return $.trim( $( this ).text() ) === '';
		} ).remove();
	}

	// Labels from MediaLibrary::enqueue_media_assets, with an English fallback so
	// a missing localize renders a working link rather than a blank one.
	function label( key, fallback ) {
		var l10n = window.nostalgieMediaModal;
		return ( l10n && l10n[ key ] ) || fallback;
	}

	// A Download link for images, in the Media Library only. `allowDownload` is
	// unset in the post editors, so this no-ops in the block editor's media
	// modal.
	//
	// The gated stream URL is on the SITE origin (the stream isolation port
	// applies to video only), so the `download` attribute is honored and the
	// browser runs the transfer itself: its own progress UI, its own cache, no
	// copy of the file held in memory, and "Save link as" works.
	//
	// PRE: images only. Video is served `no-store`, and with a stream port
	// configured it comes from another origin, where `download` is ignored and
	// the browser navigates instead of saving.
	//
	// The bytes are the original file (nostalgieFull, no size), not the on-screen
	// rendition.
	function addDownload( view ) {
		var l10n = window.nostalgieMediaModal;
		if ( ! l10n || ! l10n.allowDownload ) {
			return;
		}
		var model = view.model;
		if ( ! model || ! model.get( 'nostalgieMedia' ) || model.get( 'type' ) !== 'image' ) {
			return;
		}
		var url = model.get( 'nostalgieFull' );
		if ( ! url ) {
			return;
		}

		// .actions is core's link row in the two-column details view (the Media
		// Library modal), where its own "Download file" link sits between the
		// detail links and Delete permanently. Core renders that link only when
		// data.can.save (`!! nonces.update`, which MediaGuard's edit_post denial
		// withholds), so for imported media it is suppressed. We put ours in its
		// place. The one-column insert sidebar has no .actions row (and no core
		// download link of its own), so this no-ops there, matching core.
		var $host = view.$el.find( '.actions' ).first();
		if ( ! $host.length || $host.find( '.nostalgie-download' ).length ) {
			return;
		}

		var $link = $( '<a class="nostalgie-download"></a>' )
			.attr( {
				href: url,
				download: model.get( 'filename' ) || 'image'
			} )
			.text( label( 'download', 'Download file' ) );

		// Sit right before Delete permanently (or the trash variants), where
		// core's own Download file link would be, joined by its `|` separator.
		// `.links-separator` carries NO CSS: its spacing IS the whitespace between
		// elements in core's template, so insert explicit space text nodes or the
		// pipe renders jammed against the words. Browsers collapse runs of
		// whitespace, so the separator core already renders on our left needs no
		// accounting. With no delete link, append with a leading separator only if
		// the row already holds something.
		var $delete = $host.find( '.delete-attachment, .trash-attachment, .untrash-attachment' ).first();
		var $sep = $( '<span class="links-separator">|</span>' );
		var sp = function () { return document.createTextNode( ' ' ); };
		if ( $delete.length ) {
			$delete.before( sp(), $link, sp(), $sep, sp() );
		} else {
			if ( $host.children().length ) {
				$host.append( sp(), $sep );
			}
			$host.append( sp(), $link );
		}
	}

	// The Copy button beside the Block markup and Shortcode fields, which
	// MediaLibrary::filter_attachment_fields server-renders into the details
	// view. Delegated, so it needs no view patch and works for a field rendered
	// after this file runs; one handler serves both fields since they share the
	// same row markup.
	//
	// The value is read off the adjacent input rather than rebuilt here: the
	// server already serialized the block/shortcode, and a second copy in a data
	// attribute is one more thing that can drift. Selecting the input first
	// means a denied or missing clipboard API still leaves the value ready for a
	// manual copy, which is also the whole fallback path in an insecure context
	// (no HTTPS → no navigator.clipboard).
	function copyFieldValue( button ) {
		var $btn   = $( button );
		var $input = $btn.closest( '.nostalgie-copy-row' ).find( 'input' ).first();
		var text   = $input.val();
		if ( ! text ) {
			return;
		}

		$input.trigger( 'focus' ).each( function () {
			this.select();
		} );

		function done() {
			var original = $btn.data( 'nostalgieLabel' ) || $btn.text();
			$btn.data( 'nostalgieLabel', original );
			$btn.text( label( 'copied', 'Copied!' ) );
			window.setTimeout( function () {
				$btn.text( original );
			}, 2000 );
		}

		if ( window.navigator && navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText( text ).then( done, function () {} );
			return;
		}
		try {
			if ( document.execCommand( 'copy' ) ) {
				done();
			}
		} catch ( e ) {}
	}

	$( document ).on( 'click', '.nostalgie-copy-field', function ( event ) {
		event.preventDefault();
		copyFieldValue( this );
	} );

	// A "Copy to Media Library" button, styled like core's Edit Image button and
	// dropped in the same .attachment-actions container under the preview (empty
	// for imported media, since core gates Edit Image on the update nonce
	// MediaGuard withholds). It duplicates the imported item into the standard
	// uploads tree as ordinary, ungated library media. Media Library only, and
	// only for an item this user may view (`nostalgieCopyable`, server-set past
	// the visibility gate).
	function addLibraryCopy( view ) {
		var l10n = window.nostalgieMediaModal;
		if ( ! l10n || ! l10n.allowLibraryCopy || ! l10n.ajaxUrl || ! l10n.copyNonce ) {
			return;
		}
		var model = view.model;
		if ( ! model || ! model.get( 'nostalgieMedia' ) || ! model.get( 'nostalgieCopyable' ) ) {
			return;
		}
		var $host = view.$el.find( '.attachment-actions' ).first();
		if ( ! $host.length || $host.find( '.nostalgie-copy-to-library' ).length ) {
			return;
		}
		$( '<button type="button" class="button nostalgie-copy-to-library"></button>' )
			.attr( {
				'data-id': model.get( 'id' ) || 0,
				'data-filename': model.get( 'filename' ) || ''
			} )
			.text( label( 'copy', 'Copy to Media Library' ) )
			.appendTo( $host );
	}

	// Ask for a name in core's bundled jQuery UI dialog, then run the copy. The
	// server keeps the extension, so the default drops it and offers the base
	// name alone. Falls back to the native prompt if jQuery UI dialog is not
	// present (an admin that dequeued it), so the button still works.
	function promptForName( defaultName, onConfirm ) {
		if ( ! $.fn || ! $.fn.dialog ) {
			var typed = window.prompt( label( 'copyPrompt', 'Name for the copy' ), defaultName );
			if ( typed !== null ) {
				onConfirm( typed );
			}
			return;
		}

		var $field = $( '<input type="text" class="widefat" />' ).val( defaultName );
		var $body = $( '<div></div>' );
		$( '<p></p>' ).text( label( 'copyPrompt', 'Name for the copy' ) ).appendTo( $body );
		$body.append( $field );

		function confirmWith( $dialog ) {
			var value = $field.val();
			$dialog.dialog( 'close' );
			onConfirm( value );
		}

		$body.dialog( {
			title: label( 'copy', 'Copy to Media Library' ),
			dialogClass: 'wp-dialog nostalgie-copy-dialog',
			modal: true,
			draggable: false,
			resizable: false,
			width: 380,
			// Copy only. The titlebar close button and Escape both cancel, so a
			// second unstyled jQuery UI button is not needed.
			buttons: [
				{
					text: label( 'copyAction', 'Copy' ),
					class: 'button button-primary',
					click: function () { confirmWith( $( this ) ); }
				}
			],
			open: function () {
				var $dialog = $( this );
				// The media modal sits near z-index 160000, well above jQuery UI's
				// default, so lift the dialog and its overlay above it or they open
				// behind the modal and cannot be reached.
				$dialog.closest( '.ui-dialog' ).css( 'z-index', 200000 );
				$( '.ui-widget-overlay' ).css( 'z-index', 199990 );
				$field.trigger( 'focus' ).trigger( 'select' ).on( 'keydown', function ( e ) {
					if ( e.which === 13 ) {
						e.preventDefault();
						confirmWith( $dialog );
					}
				} );
			},
			// Destroy on close so a reopen builds a fresh dialog rather than
			// stacking detached nodes.
			close: function () { $( this ).dialog( 'destroy' ).remove(); }
		} );
	}

	// On success the browser navigates straight to the new library item's edit
	// screen, so the copy is the thing on screen with no extra step to find it.
	function performCopy( $btn, id, name ) {
		var l10n = window.nostalgieMediaModal || {};
		var resting = $btn.text();
		$btn.prop( 'disabled', true ).text( label( 'copying', 'Copying…' ) );

		$.post( l10n.ajaxUrl, {
			action: 'nostalgie_copy_to_library',
			nonce: l10n.copyNonce,
			attachment_id: id,
			filename: name
		} ).done( function ( res ) {
			if ( res && res.success && res.data && res.data.editLink ) {
				window.location.href = res.data.editLink;
			} else {
				window.alert( ( res && res.data && res.data.message ) || label( 'copyFailed', 'Could not copy to the media library.' ) );
				$btn.prop( 'disabled', false ).text( resting );
			}
		} ).fail( function () {
			window.alert( label( 'copyFailed', 'Could not copy to the media library.' ) );
			$btn.prop( 'disabled', false ).text( resting );
		} );
	}

	function onLibraryCopyClick() {
		var $btn = $( this );
		if ( $btn.prop( 'disabled' ) ) {
			return;
		}
		var id = parseInt( $btn.attr( 'data-id' ), 10 );
		if ( ! id ) {
			return;
		}
		var stem = ( $btn.attr( 'data-filename' ) || '' ).replace( /\.[^.\/\\]+$/, '' );
		var suggested = label( 'copyNameFormat', '%s - Copy' ).replace( '%s', stem );
		promptForName( suggested, function ( name ) {
			performCopy( $btn, id, name );
		} );
	}

	$( document ).on( 'click', 'button.nostalgie-copy-to-library', onLibraryCopyClick );

	function swap( view ) {
		try {
			swapVideo( view );
			swapImage( view );
			removeUrlField( view );
			addDownload( view );
			addLibraryCopy( view );
		} catch ( e ) {}
	}

	// Wrap a view's render so the swap runs after it. hasOwnProperty (not a
	// truthy check) so an inherited flag from a parent view doesn't make us skip
	// a subclass; the swap is idempotent, so a double-run via super is harmless.
	function patch( View ) {
		if ( ! View || ! View.prototype || View.prototype.hasOwnProperty( '__nostalgiePatched' ) ) {
			return;
		}
		var orig = View.prototype.render;
		View.prototype.render = function () {
			var ret = orig ? orig.apply( this, arguments ) : this;
			swap( this );
			return ret;
		};
		View.prototype.__nostalgiePatched = true;
	}

	// Closing the modal only HIDES it, so a player left inside keeps playing with
	// nothing on screen. Core stops MediaElement in Modal.close by clicking its
	// pause button ($('.mejs-pause button')), which the replacement <video> has
	// no equivalent of, so pause it here. Navigating between attachments needs no
	// such handling: that re-render detaches the element, and removing a media
	// element from the document pauses it.
	function patchModal() {
		var Modal = wp.media.view.Modal;
		if ( ! Modal || ! Modal.prototype || Modal.prototype.hasOwnProperty( '__nostalgiePatched' ) ) {
			return;
		}
		var orig = Modal.prototype.close;
		Modal.prototype.close = function () {
			$( 'video.nostalgie-player' ).each( function () {
				if ( ! this.paused ) {
					this.pause();
				}
			} );
			return orig ? orig.apply( this, arguments ) : this;
		};
		Modal.prototype.__nostalgiePatched = true;
	}

	// Grid tiles (Attachment + its Library/Selection subclasses inherit render),
	// the picker sidebar (Details), and the Media Library modal (TwoColumn).
	patch( wp.media.view.Attachment );
	if ( wp.media.view.Attachment.Details ) {
		patch( wp.media.view.Attachment.Details );
		patch( wp.media.view.Attachment.Details.TwoColumn );
	}
	patchModal();
} )( jQuery );
