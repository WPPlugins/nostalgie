jQuery( function ( $ ) {
	// The shared helpers and import-flow extension points live in admin-shared.js
	// (jQuery-free, loaded first in both editions); a companion admin module
	// loaded only where the extra controls render fills the same extension points.
	// Alias the helpers into locals so the body below reads unchanged.
	var nostalgieAdmin   = window.nostalgieAdmin;
	var showInlineNotice = nostalgieAdmin.showInlineNotice;
	var accountResult    = nostalgieAdmin.accountResult;
	var closeAllRowMenus = nostalgieAdmin.closeAllRowMenus;
	var ajaxErrorMessage = nostalgieAdmin.ajaxErrorMessage;
	var noticeMarkup     = nostalgieAdmin.noticeMarkup;

	var $btn      = $( '#nostalgie-import-btn' );
	var $mediaType = $( '#nostalgie-media-type' );
	var $genThumbs = $( '#nostalgie-generate-thumbnails' );
	var $status   = $( '#nostalgie-status' );
	var $progress = $( '#nostalgie-progress' );
	var $bar      = $( '#nostalgie-progress-bar' );
	var $label    = $( '#nostalgie-progress-label' );
	var $cancel   = $( '#nostalgie-import-cancel' );

	// The job a cancel would address, and whether one has already been sent.
	// Both live for one run: startImport() resets them.
	var cancelJobId    = '';
	var cancelRequested = false;

	// Import source UI.
	var $file        = $( '#nostalgie-file' );
	var $upProgress  = $( '#nostalgie-upload-progress' );
	var $upBar       = $( '#nostalgie-upload-bar' );
	var $upLabel     = $( '#nostalgie-upload-label' );
	var $upRetry     = $( '#nostalgie-upload-retry' );
	var $browserPath = $( '#nostalgie-browser-current' );
	var $browserGo   = $( '#nostalgie-browser-go' );
	var $browserList = $( '#nostalgie-browser-list' );
	var $browserSel  = $( '#nostalgie-server-selected' );

	// Date range filter. Off by default and deliberately absent from
	// ImportOptions: unlike the other controls this scopes a
	// single run rather than expressing a standing preference, so remembering it
	// (or the dates typed into it) risks silently re-scoping a later, unrelated
	// import to a window the user has forgotten is still set.
	var $dateRange  = $( '#nostalgie-date-range' );
	var $sinceMonth = $( '#nostalgie-date-since-month' );
	var $sinceYear  = $( '#nostalgie-date-since-year' );
	var $untilMonth = $( '#nostalgie-date-until-month' );
	var $untilYear  = $( '#nostalgie-date-until-year' );
	var $dateFields = $sinceMonth.add( $sinceYear ).add( $untilMonth ).add( $untilYear );
	var $dateFieldsBox = $( '#nostalgie-date-range-fields' );

	// Combine a bound's two <select>s into what parse_date_bound() reads: '' when
	// no year, the bare year (a valid whole-year bound) when only the year is
	// set, YYYY-MM when both are. Month with no year is caught by
	// dateRangeProblem(), not here.
	function boundValue( $year, $month ) {
		var y = $year.val();
		if ( ! y ) {
			return '';
		}
		var m = $month.val();
		return m ? y + '-' + m : y;
	}

	// The child fields carry their own disabled state independent of the
	// import-in-progress lock below, so re-enabling after an import fails has
	// to recompute this rather than blindly clearing `disabled`.
	function syncDateRangeChild() {
		var off = ! $dateRange.is( ':checked' );
		$dateFields.prop( 'disabled', off );
		$dateFieldsBox.toggleClass( 'is-disabled', off );
	}
	$dateRange.on( 'change', syncDateRangeChild );
	syncDateRangeChild(); // dim the sub-group to match the PHP-disabled fields on load

	// Target 5MB slices, but never exceed what the server will accept in one POST
	// (min of upload_max_filesize / post_max_size). Without this a chunk bigger than
	// upload_max_filesize is dropped by PHP → "No chunk received."
	var CHUNK_SIZE   = Math.min( 5 * 1024 * 1024, nostalgie.max_chunk || 5 * 1024 * 1024 );
	var serverPath   = '';              // currently selected server-side .zip
	var browseInit   = false;           // lazily list the start dir on first open

	// --- Import options -------------------------------------------------------
	// There is nothing to restore here. Every control is rendered already set by
	// Admin (from ImportOptions, whose DEFAULTS are the first-run values), and
	// Importer::handle_init persists whatever an import actually ran with, so the
	// page reload that follows a successful import comes back showing it. The
	// client's only job is the parent/child dependency below.

	// Locked on ffmpeg's absence: the server renders this checkbox disabled when
	// there is no engine to run it, and an import-in-progress lock must not
	// un-disable a control the host itself can't fulfil.
	var genThumbsLocked = $genThumbs.is( ':disabled' );

	// Every control an admin could otherwise change mid-run, gone until the
	// import ends: switching filters or the source file while a job is
	// in-flight has nothing sane to do with the change, the job already has
	// its own copy of every option. Only reached on a failure path (the
	// success path navigates away instead), so this only ever runs disabled
	// -> false -> back to whatever the server/parent-checkbox state says.
	function setImportControlsDisabled( disabled ) {
		$mediaType.prop( 'disabled', disabled );
		$dateRange.prop( 'disabled', disabled );
		$genThumbs.prop( 'disabled', disabled || genThumbsLocked );
		$file.prop( 'disabled', disabled );
		$browserPath.prop( 'disabled', disabled );
		$browserGo.prop( 'disabled', disabled );
		$( '.nostalgie-import-form' ).toggleClass( 'nostalgie-locked', disabled );
		if ( disabled ) {
			$dateFields.prop( 'disabled', true );
		} else {
			syncDateRangeChild();
		}
		// The companion module's extra options lock and release with these.
		nostalgieAdmin.onImportLock.forEach( function ( fn ) { fn( disabled ); } );
	}

	// Hand the form back after a failed import: re-enable Import and unlock the
	// filter controls. Pass true to also drop Cancel, which exists only once a
	// run is under way.
	function releaseImport( hideCancel ) {
		$btn.prop( 'disabled', false ).text( 'Import' );
		setImportControlsDisabled( false );
		if ( hideCancel ) {
			$cancel.hide();
		}
	}

	function currentSource() {
		return $( '.nostalgie-source-tabs .nav-tab-active' ).data( 'source' ) || 'upload';
	}

	// Enable Import once the active source has a file to work with.
	function refreshImportButton() {
		var ready = currentSource() === 'upload'
			? !! ( $file[0] && $file[0].files && $file[0].files.length )
			: !! serverPath;
		$btn.prop( 'disabled', ! ready );
	}

	function humanSize( bytes ) {
		if ( ! bytes ) return '';
		var u = [ 'B', 'KB', 'MB', 'GB' ], i = 0;
		while ( bytes >= 1024 && i < u.length - 1 ) { bytes /= 1024; i++; }
		return bytes.toFixed( i ? 1 : 0 ) + ' ' + u[ i ];
	}

	// '' when the chosen file fits the browser-upload limit (or none is chosen),
	// else the sentence that sends the admin to SFTP or the wp-config constant.
	// Asked before anything is uploaded, so nobody watches a progress bar for a
	// file the server would refuse.
	function uploadSizeProblem() {
		var file  = $file.length && $file[0].files ? $file[0].files[0] : null;
		var limit = nostalgie.max_upload || 0;
		if ( ! file || ! limit || file.size <= limit ) {
			return '';
		}
		var hasServer = $( '.nostalgie-source-tabs [data-source="server"]' ).length > 0;
		return 'This file is ' + humanSize( file.size ) + '. A browser upload is limited to ' + humanSize( limit ) + '. ' +
			( hasServer
				? 'Copy it to the server with SFTP and pick it under “Choose a file on the server”, or raise '
				: 'Raise ' ) +
			'<code>NOSTALGIE_UPLOAD_MAX_SIZE</code> in wp-config.php.';
	}

	// The server's own error sentence, or `fallback` when it sent none.
	function serverMsg( res, fallback ) {
		return ( res && res.data && res.data.message ) || fallback;
	}

	// The page-level slot, which belongs to Import: the Accounts tab renders
	// #nostalgie-status right under the import progress bar, so an import result
	// lands beside the thing that produced it. Every other control reports through
	// showInlineNotice() into its own section slot instead. noticeMarkup and the
	// dismiss handling come from admin-shared.js.
	function showNotice( type, msg ) {
		if ( ! $status.length ) {
			$status = $( '<div id="nostalgie-status" style="margin-top:1.5em;"></div>' )
				.insertAfter( '#nostalgie-wrap .nostalgie-settings-tabs' );
		}
		$status.html( noticeMarkup( type, msg ) );
	}

	// processedWeight/totalWeight drive the bar's fill %; processed/total (raw
	// item counts) drive the label text. They diverge on purpose: a comment or
	// thread message is far cheaper to import than a post/story sideload (see
	// Importer::assign_progress_weights()), so weighting by item count alone
	// makes the bar leap through a pile of comments and then crawl through the
	// photos that are the actual work. Falls back to the raw count when a
	// weight isn't supplied (e.g. before the first init response lands).
	function updateProgress( processed, total, processedWeight, totalWeight ) {
		var haveWeight = typeof totalWeight === 'number' && totalWeight > 0;
		var pct = haveWeight
			? Math.round( ( processedWeight / totalWeight ) * 100 )
			: ( total > 0 ? Math.round( ( processed / total ) * 100 ) : 0 );
		$bar.css( 'width', pct + '%' );
		$label.text( processed + ' / ' + total + ' items processed (' + pct + '%)' );
	}

	// How many times one batch may be re-sent before the import gives up. Retrying
	// is safe and is the thing most likely to finish: the server checkpoints after
	// every item and records an item that killed a request instead of replaying
	// it, so the same job_id resumes past the problem rather than repeating work.
	// The allowance is per stall — any batch that comes back resets it — so an
	// import only stops once it can no longer make progress at all.
	var BATCH_RETRIES = 3;

	// How many times one chunk may be re-sent before the upload gives up. Higher
	// than a batch's allowance because a chunked upload is a long run of rapid
	// requests, exactly the load pattern a shared host throttles or a proxy answers
	// with a 520; the server writes each chunk at its own offset, so a re-sent chunk
	// overwrites its own bytes instead of doubling them. Per stall: any chunk that
	// lands resets it, so the upload only stops once one chunk can't get through.
	var UPLOAD_RETRIES = 5;

	// Whether sending the same request again could plausibly go differently. A
	// dropped connection or a server that fell over on one item is worth another
	// go; anything the server deliberately refused (an expired session, a stale
	// nonce) will be refused identically three more times, so it surfaces at once
	// instead of after a pause the user reads as progress.
	function worthRetrying( jqXHR, textStatus ) {
		var status = ( jqXHR && jqXHR.status ) || 0;
		return textStatus === 'timeout' || ! status || status >= 500;
	}

	function runBatch( jobId, total, totalWeight, attempt ) {
		attempt = attempt || 0;
		$.post( nostalgie.ajax_url, {
			action:      'nostalgie_import',
			_ajax_nonce: nostalgie.nonce,
			phase:       'batch',
			job_id:      jobId,
		} )
		.done( function ( res ) {
			if ( ! res.success ) {
				showNotice( 'error', serverMsg( res, 'Batch error.' ) );
				releaseImport( true );
				return;
			}
			updateProgress( res.data.processed, total, res.data.processed_weight, totalWeight );
			// Read BEFORE `done`: a cancelled batch stops with items still in the
			// queue, so `done` is false, but the run is over just the same.
			var cancelled = !! res.data.cancelled;
			if ( cancelled || res.data.done ) {
				// Stories/DMs/comments this import skipped; all zero when the archive
				// was imported in full, which shows no teaser.
				var skipped = res.data.skipped || {};
				$btn.text( cancelled ? 'Cancelled' : 'Done' );
				$cancel.hide();

				// Reload so the account cards reflect the new import, carrying the
				// result in the URL so the reload does not wipe it. Admin renders it
				// server-side from these args (import_result_notice), the way core
				// reports ?settings-updated=true, so nothing is timed and the wording
				// is translatable. Counts only: the sentences live in PHP. Form controls
				// are left disabled here (not re-enabled): the page is about to
				// navigate away, either immediately or after the delete-upload prompt
				// below is answered.
				function finishImport() {
					var url = new URL( window.location.href );
					url.searchParams.set( 'imported', res.data.processed );
					url.searchParams.set( 'skipped_stories', skipped.stories || 0 );
					url.searchParams.set( 'skipped_threads', skipped.threads || 0 );
					url.searchParams.set( 'skipped_comments', skipped.comments || 0 );
					url.searchParams.set( 'failed', res.data.failed || 0 );
					// Cleared rather than left off when false: the URL being built
					// is the CURRENT one, so a cancelled run's arg is still on it
					// and would report the next, finished run as cancelled too.
					if ( cancelled ) {
						url.searchParams.set( 'cancelled', 1 );
					} else {
						url.searchParams.delete( 'cancelled' );
					}
					window.location.assign( url.toString() );
				}

				// A chunked browser upload assembles its .zip under uploads/nostalgie;
				// handle_batch() leaves it there on completion rather than deleting it
				// silently, so this is the admin's one chance to clear it off disk
				// before the reload moves on.
				function proceedToUploadPrompt() {
					if ( res.data.temp_zip ) {
						promptDeleteUpload( res.data.temp_zip, finishImport );
					} else {
						finishImport();
					}
				}

				// Opt-in via the "Generate video thumbnails when the import finishes"
				// checkbox (disabled server-side when ffmpeg is absent, so a checked
				// box here always means the engine exists). Runs BEFORE the
				// delete-upload prompt: the export's .zip may still hold media the
				// admin wants to keep around while thumbnails generate, and asking to
				// delete it first would be asking before the last thing this run does.
				// Not on a cancelled run: the checkbox offers this "when the import
				// finishes", and a run stopped halfway hasn't. The account's
				// Thumbnails… dialog does the same job on demand.
				if ( ! cancelled && $genThumbs.is( ':checked' ) && res.data.account ) {
					runThumbsAfterImport( res.data.account, proceedToUploadPrompt );
				} else {
					proceedToUploadPrompt();
				}
			} else {
				// A batch came back, so the next stall starts from a full allowance.
				runBatch( jobId, total, totalWeight, 0 );
			}
		} )
		.fail( function ( jqXHR, textStatus ) {
			if ( attempt < BATCH_RETRIES && worthRetrying( jqXHR, textStatus ) ) {
				$label.text( 'The server dropped that batch. Retrying (' + ( attempt + 1 ) + ' of ' + BATCH_RETRIES + ')…' );
				// Back off a little further each time, in case what killed the
				// request was load rather than the item itself.
				window.setTimeout( function () {
					runBatch( jobId, total, totalWeight, attempt + 1 );
				}, 1000 * ( attempt + 1 ) );
				return;
			}
			showNotice( 'error', 'Import stopped. ' + ajaxErrorMessage( jqXHR, textStatus ) +
				' Everything imported so far has been kept. Click Import again to carry on from where it stopped.' );
			releaseImport( true );
		} );
	}

	// Inline stand-in for window.confirm(): a native browser alert box reads as
	// jarring next to the rest of this UI. Rendered below the progress bar (see
	// Admin::render_import_card), so the answer sits right where the admin was
	// already looking when the bar filled in.
	var $deletePrompt = $( '#nostalgie-delete-upload-prompt' );
	var $deleteText   = $( '#nostalgie-delete-upload-text' );
	function promptDeleteUpload( tempZip, done ) {
		$deleteText.text( 'Delete the uploaded export file (' + tempZip.relative_path + ') now that the import has finished?' );
		$deletePrompt.removeAttr( 'hidden' );
		// .one(): each button only ever answers the run it was shown for, the
		// page navigates away as soon as either is clicked.
		$deletePrompt.find( 'button' ).one( 'click', function () {
			$deletePrompt.attr( 'hidden', true );
			if ( $( this ).data( 'answer' ) === 'no' ) {
				done();
				return;
			}
			$.post( nostalgie.ajax_url, {
				action:      'nostalgie_delete_upload',
				_ajax_nonce: nostalgie.nonce,
				path:        tempZip.path,
			// .always(): a failed delete request must not strand the page here.
			} ).always( done );
		} );
	}

	var $modal           = $( '#nostalgie-delete-modal' );
	var $modalUsernames  = $modal.find( '.nostalgie-delete-username' );
	var $confirmInput    = $modal.find( '#nostalgie-delete-confirm' );
	var $confirmBtn      = $modal.find( '.nostalgie-delete-go' );
	var deletingUsername = null;

	$( document ).on( 'click', '.nostalgie-row-menu-btn', function ( e ) {
		e.stopImmediatePropagation();
		var $btn  = $( this );
		var $menu = $btn.siblings( '.nostalgie-row-menu' );
		var open  = $menu.is( ':visible' );
		closeAllRowMenus( open ? null : $menu[0] );
		if ( open ) {
			$menu.attr( 'hidden', true );
			$btn.attr( 'aria-expanded', 'false' );
		} else {
			$menu.removeAttr( 'hidden' );
			$btn.attr( 'aria-expanded', 'true' );
		}
	} );

	$( document ).on( 'click', function () {
		closeAllRowMenus();
	} );

	$( document ).on( 'click', '.nostalgie-row-menu', function ( e ) {
		e.stopImmediatePropagation();
	} );

	// ---- Info-icon popovers (admin-UI gotchas) -----------------------------
	// Same open/close-one-at-a-time pattern as the row "…" menu above: click the
	// trigger to toggle its popover, closing any other open one; click elsewhere
	// or press Escape to close; a click inside the popover itself doesn't count
	// as "elsewhere".
	function closeAllInfoPopovers( except ) {
		$( '.nostalgie-info-popover' ).each( function () {
			if ( this === except ) return;
			$( this ).attr( 'hidden', true );
			$( this ).siblings( '.nostalgie-info-trigger' ).attr( 'aria-expanded', 'false' );
		} );
	}

	$( document ).on( 'click', '.nostalgie-info-trigger', function ( e ) {
		e.stopPropagation();
		var $btn = $( this );
		var $pop = $btn.siblings( '.nostalgie-info-popover' );
		var open = ! $pop.is( '[hidden]' );
		closeAllInfoPopovers( open ? null : $pop[0] );
		if ( open ) {
			$pop.attr( 'hidden', true );
			$btn.attr( 'aria-expanded', 'false' );
		} else {
			$pop.removeAttr( 'hidden' );
			$btn.attr( 'aria-expanded', 'true' );
		}
	} );

	$( document ).on( 'click', '.nostalgie-info-popover', function ( e ) {
		e.stopPropagation();
	} );

	$( document ).on( 'click', function () {
		closeAllInfoPopovers();
	} );

	$( document ).on( 'keydown', function ( e ) {
		if ( e.key === 'Escape' ) {
			closeAllInfoPopovers();
		}
	} );

	function openDeleteModal( username ) {
		deletingUsername = username;
		$modalUsernames.text( username );
		$confirmInput.val( '' );
		$confirmBtn.prop( 'disabled', true ).text( 'Delete forever' );
		$modal.removeAttr( 'hidden' );
		setTimeout( function () { $confirmInput.trigger( 'focus' ); }, 0 );
	}

	function closeDeleteModal() {
		$modal.attr( 'hidden', true );
		deletingUsername = null;
	}

	$( document ).on( 'click', '.nostalgie-delete-trigger', function () {
		closeAllRowMenus();
		openDeleteModal( $( this ).data( 'username' ) );
	} );

	// ---- Thumbnails dialog --------------------------------------------------
	// Two batched, looped jobs scoped to one account: fill missing video posters
	// (ffmpeg) and regenerate every thumbnail (image sub-sizes via Imagick + force
	// video posters). Each request handles a small slice so a media-heavy account
	// can't time out. The server enforces each engine; the buttons are also
	// disabled here when the engine is absent.
	var $thumbsModal  = $( '#nostalgie-thumbs-modal' );
	var $thumbsUser   = $thumbsModal.find( '.nostalgie-thumbs-username' );
	var $thumbsStatus = $thumbsModal.find( '.nostalgie-thumbs-status' );
	var $thumbsVideo    = $thumbsModal.find( '.nostalgie-thumbs-video' );
	var $thumbsRegen    = $thumbsModal.find( '.nostalgie-thumbs-regen' );
	var $thumbsProgress = $thumbsModal.find( '.nostalgie-thumbs-progress' );
	// Present only on the ffmpeg-free (browser-canvas) path; empty otherwise.
	var $thumbsCanvas   = $thumbsModal.find( '.nostalgie-thumbs-canvas' );
	var thumbsCanvasEl  = $thumbsCanvas.get( 0 ) || null;
	// Longest edge of a captured poster (px). Mirrors VideoThumb::MAX_EDGE so the
	// browser fallback and ffmpeg produce the same size.
	var THUMBS_MAX_EDGE = 640;
	var thumbsUsername = null;
	var thumbsRunning  = false;
	// Remember which buttons the server disabled (no engine) so a job finishing
	// never re-enables an action the backend can't fulfil.
	var videoCapDisabled = $thumbsVideo.prop( 'disabled' );
	var regenCapDisabled = $thumbsRegen.prop( 'disabled' );
	// Set only by runThumbsAfterImport() below: fires once the dialog it opened
	// is actually dismissed, so the import that triggered it can carry on (the
	// upload-delete prompt, then the reload). Left null for every other way the
	// dialog opens (the account-row "Thumbnails…" trigger), which closes with
	// no further step to run.
	var thumbsAfterClose = null;

	function thumbsStatus( type, msg ) {
		$thumbsStatus.attr( 'class', 'nostalgie-thumbs-status notice notice-' + type ).html( '<p>' + msg + '</p>' );
	}

	// done / total → a percentage on the <progress> bar. total 0 hides it.
	function thumbsProgress( done, total ) {
		if ( ! total || total < 0 ) { hideThumbsProgress(); return; }
		var pct = Math.max( 0, Math.min( 100, Math.round( ( done / total ) * 100 ) ) );
		$thumbsProgress.attr( 'value', pct ).removeAttr( 'hidden' );
	}

	function hideThumbsProgress() {
		$thumbsProgress.attr( 'value', 0 ).attr( 'hidden', true );
	}

	function showThumbsCanvas() { if ( thumbsCanvasEl ) { $thumbsCanvas.css( 'display', 'block' ); } }
	function hideThumbsCanvas() { if ( thumbsCanvasEl ) { $thumbsCanvas.css( 'display', 'none' ); } }

	function setThumbsRunning( running ) {
		thumbsRunning = running;
		$thumbsVideo.prop( 'disabled', running || videoCapDisabled );
		$thumbsRegen.prop( 'disabled', running || regenCapDisabled );
	}

	// Report a thumbnails failure and hand the dialog back: message, hide the
	// bar, unlock the buttons.
	function thumbsFail( msg ) {
		thumbsStatus( 'error', msg );
		hideThumbsProgress();
		setThumbsRunning( false );
	}

	function openThumbsModal( username ) {
		thumbsUsername = username;
		$thumbsUser.text( username );
		$thumbsStatus.attr( 'class', 'nostalgie-thumbs-status' ).empty();
		hideThumbsProgress();
		hideThumbsCanvas();
		setThumbsRunning( false );
		$thumbsModal.removeAttr( 'hidden' );
	}

	function closeThumbsModal() {
		if ( thumbsRunning ) return; // don't abandon a running job
		$thumbsModal.attr( 'hidden', true );
		thumbsUsername = null;
		if ( thumbsAfterClose ) {
			var cb = thumbsAfterClose;
			thumbsAfterClose = null;
			cb();
		}
	}

	// Opens the same dialog the account-row "Thumbnails…" trigger does, and
	// immediately runs the "fill in missing video thumbnails" job for it, as if
	// the admin had clicked the button themselves. onClose runs once the admin
	// dismisses the dialog, not when the job finishes, so they get a chance to
	// read the result first (closeThumbsModal() already refuses to close a
	// still-running job).
	function runThumbsAfterImport( username, onClose ) {
		thumbsAfterClose = onClose;
		// thumbsUsername feeds runVideoFill's request; the dialog opens LAZILY, only
		// if the first batch finds work. A reimport adopts posters already on disk,
		// so an import can finish with nothing to generate — showing a dialog that
		// instantly reads "0 created" and waits for a click would just stall the
		// finish on an empty 0% bar. deferredOpen carries that decision.
		thumbsUsername = username;
		runVideoFill( 0, -1, true );
	}

	// grandTotal is the original missing count, captured on the first response
	// (created + remaining) since the server reports no upfront total; -1 until then.
	// deferredOpen (first call of the after-import auto-run only): the dialog is not
	// yet shown. Open it only once this batch proves there is work; if nothing is
	// missing, skip the phase entirely and run the after-import continuation.
	function runVideoFill( totalCreated, grandTotal, deferredOpen ) {
		$.post( nostalgie.ajax_url, {
			action: 'nostalgie_generate_thumbnails', _ajax_nonce: nostalgie.thumbs_nonce,
			username: thumbsUsername, mode: 'video',
		} )
		.done( function ( res ) {
			if ( deferredOpen ) {
				if ( res.success && res.data.created === 0 && res.data.remaining === 0 ) {
					// Nothing needed a poster: no phase to show. Carry the import on.
					var cb = thumbsAfterClose;
					thumbsAfterClose = null;
					if ( cb ) { cb(); }
					return;
				}
				// There is work (or an error worth showing): surface the dialog now.
				openThumbsModal( thumbsUsername );
				setThumbsRunning( true );
			}
			if ( ! res.success ) { thumbsFail( serverMsg( res, 'Failed.' ) ); return; }
			totalCreated += res.data.created;
			if ( grandTotal < 0 ) { grandTotal = res.data.created + res.data.remaining; }
			thumbsProgress( grandTotal - res.data.remaining, grandTotal );
			if ( res.data.remaining > 0 && res.data.created > 0 ) {
				thumbsStatus( 'info', 'Creating video thumbnails… ' + totalCreated + ' done, ' + res.data.remaining + ' to go.' );
				runVideoFill( totalCreated, grandTotal );
			} else if ( res.data.remaining > 0 ) {
				thumbsStatus( 'warning', 'Created ' + totalCreated + ' video thumbnail(s). ' + res.data.remaining + ' could not be generated.' );
				setThumbsRunning( false );
			} else {
				thumbsProgress( grandTotal, grandTotal );
				thumbsStatus( 'success', 'Created ' + totalCreated + ' video thumbnail(s).' );
				setThumbsRunning( false );
			}
		} )
		.fail( function () {
			// A deferred first batch keeps the dialog hidden; open it so the error is
			// visible and dismissable (dismissal is what resumes the import flow).
			if ( deferredOpen ) { openThumbsModal( thumbsUsername ); }
			thumbsFail( 'Request failed.' );
		} );
	}

	function runRegen( offset ) {
		$.post( nostalgie.ajax_url, {
			action: 'nostalgie_generate_thumbnails', _ajax_nonce: nostalgie.thumbs_nonce,
			username: thumbsUsername, mode: 'regenerate', offset: offset,
		} )
		.done( function ( res ) {
			if ( ! res.success ) { thumbsFail( serverMsg( res, 'Failed.' ) ); return; }
			thumbsProgress( res.data.next, res.data.total );
			if ( ! res.data.done ) {
				thumbsStatus( 'info', 'Regenerating thumbnails… ' + res.data.next + ' / ' + res.data.total + '.' );
				runRegen( res.data.next );
			} else {
				thumbsStatus( 'success', 'Regenerated thumbnails for ' + res.data.total + ' item(s).' );
				setThumbsRunning( false );
			}
		} )
		.fail( function () { thumbsFail( 'Request failed.' ); } );
	}

	// ---- Browser-canvas video posters (no ffmpeg on the host) ---------------
	// Only reached from the dialog's "(in your browser)" button, never the
	// after-import auto-run. Asks the server for the videos still missing a poster
	// (each with a gated stream URL), then for each clip loads it off-DOM, seeks a
	// frame into the preview canvas, and uploads that frame as the poster. The
	// server re-asserts the "no ffmpeg" gate on both requests.
	function runCanvasFill() {
		$.post( nostalgie.ajax_url, {
			action: 'nostalgie_generate_thumbnails', _ajax_nonce: nostalgie.thumbs_nonce,
			username: thumbsUsername, mode: 'canvas-list',
		} )
		.done( function ( res ) {
			if ( ! res.success ) { thumbsFail( serverMsg( res, 'Failed.' ) ); return; }
			var videos = ( res.data && res.data.videos ) || [];
			if ( ! videos.length ) {
				thumbsStatus( 'success', 'No video thumbnails needed.' );
				setThumbsRunning( false );
				return;
			}
			canvasProcess( videos, 0, 0, 0 );
		} )
		.fail( function () { thumbsFail( 'Request failed.' ); } );
	}

	// Walk the missing list one clip at a time: index into videos, and the running
	// created / failed tallies. A clip that fails to load, seek, or upload is
	// counted and skipped so one bad file never stalls the batch.
	function canvasProcess( videos, index, created, failed ) {
		if ( index >= videos.length ) {
			hideThumbsCanvas();
			if ( created && failed ) {
				thumbsStatus( 'warning', 'Created ' + created + ' video thumbnail(s). ' + failed + ' could not be captured.' );
			} else if ( failed ) {
				thumbsStatus( 'error', 'Could not capture any video thumbnails (' + failed + ' failed).' );
			} else {
				thumbsProgress( videos.length, videos.length );
				thumbsStatus( 'success', 'Created ' + created + ' video thumbnail(s).' );
			}
			setThumbsRunning( false );
			return;
		}
		thumbsProgress( index, videos.length );
		thumbsStatus( 'info', 'Capturing video thumbnails in your browser… ' + ( index + 1 ) + ' / ' + videos.length + '.' );
		captureVideoFrame( videos[ index ].url, function ( blob ) {
			if ( ! blob ) {
				canvasProcess( videos, index + 1, created, failed + 1 );
				return;
			}
			var fd = new FormData();
			fd.append( 'action', 'nostalgie_generate_thumbnails' );
			fd.append( '_ajax_nonce', nostalgie.thumbs_nonce );
			fd.append( 'username', thumbsUsername );
			fd.append( 'mode', 'canvas-store' );
			fd.append( 'id', videos[ index ].id );
			fd.append( 'poster', blob, 'poster.jpg' );
			$.ajax( {
				url: nostalgie.ajax_url, method: 'POST', data: fd,
				processData: false, contentType: false,
			} )
			.done( function ( res ) {
				var ok = !! ( res && res.success );
				canvasProcess( videos, index + 1, created + ( ok ? 1 : 0 ), failed + ( ok ? 0 : 1 ) );
			} )
			.fail( function () { canvasProcess( videos, index + 1, created, failed + 1 ); } );
		} );
	}

	// Loads one clip off-DOM, seeks ~1s in (skips a black fade-in head, matching
	// the ffmpeg path), draws the frame into the shared preview canvas, and hands
	// back a JPEG blob. cb receives null on any load/seek/encode failure or a
	// stall past the timeout, so the caller can count it and move on. The clip is
	// same-origin (MediaEndpoint), so the canvas is never tainted.
	function captureVideoFrame( url, cb ) {
		var video = document.createElement( 'video' );
		video.muted = true;
		video.preload = 'auto';
		video.setAttribute( 'playsinline', '' );
		var settled = false;
		var timer = window.setTimeout( function () { finish( null ); }, 30000 );

		function finish( blob ) {
			if ( settled ) { return; }
			settled = true;
			window.clearTimeout( timer );
			video.removeAttribute( 'src' );
			try { video.load(); } catch ( e ) {}
			cb( blob );
		}

		function draw() {
			var vw = video.videoWidth, vh = video.videoHeight;
			if ( ! vw || ! vh || ! thumbsCanvasEl ) { finish( null ); return; }
			var scale = Math.min( 1, THUMBS_MAX_EDGE / Math.max( vw, vh ) );
			var w = Math.max( 1, Math.round( vw * scale ) );
			var h = Math.max( 1, Math.round( vh * scale ) );
			thumbsCanvasEl.width = w;
			thumbsCanvasEl.height = h;
			try {
				thumbsCanvasEl.getContext( '2d' ).drawImage( video, 0, 0, w, h );
				showThumbsCanvas();
				thumbsCanvasEl.toBlob( function ( blob ) { finish( blob ); }, 'image/jpeg', 0.82 );
			} catch ( e ) { finish( null ); }
		}

		video.addEventListener( 'error', function () { finish( null ); } );
		video.addEventListener( 'seeked', draw );
		video.addEventListener( 'loadeddata', function () {
			var d = video.duration;
			// Clips shorter than the seek point yield no seeked frame, so take the
			// first frame that loadeddata already guarantees is decoded.
			if ( ! ( d && isFinite( d ) && d > 1 ) ) { draw(); return; }
			try { video.currentTime = 1; } catch ( e ) { draw(); }
		} );
		video.src = url;
		try { video.load(); } catch ( e ) {}
	}

	$( document ).on( 'click', '.nostalgie-thumbs-trigger', function () {
		closeAllRowMenus();
		openThumbsModal( $( this ).data( 'username' ) );
	} );
	$( document ).on( 'click', '#nostalgie-thumbs-modal [data-action="thumbs-cancel"]', function () {
		closeThumbsModal();
	} );
	$thumbsVideo.on( 'click', function () {
		if ( thumbsRunning || ! thumbsUsername ) return;
		setThumbsRunning( true );
		// The canvas engine is offered only when ffmpeg is absent; otherwise this
		// is the server (ffmpeg) generator.
		if ( $( this ).data( 'engine' ) === 'canvas' ) {
			thumbsStatus( 'info', 'Preparing to capture video thumbnails for @' + thumbsUsername + '…' );
			runCanvasFill();
		} else {
			thumbsStatus( 'info', 'Creating video thumbnails for @' + thumbsUsername + '…' );
			runVideoFill( 0, -1 );
		}
	} );
	$thumbsRegen.on( 'click', function () {
		if ( thumbsRunning || ! thumbsUsername ) return;
		setThumbsRunning( true );
		thumbsStatus( 'info', 'Regenerating all thumbnails for @' + thumbsUsername + '…' );
		runRegen( 0 );
	} );
	$( document ).on( 'keydown', function ( e ) {
		if ( e.key === 'Escape' && ! $thumbsModal.is( '[hidden]' ) ) {
			closeThumbsModal();
		}
	} );

	$( document ).on( 'click', '#nostalgie-delete-modal [data-action="cancel"]', function () {
		closeDeleteModal();
	} );

	$( document ).on( 'keydown', function ( e ) {
		if ( e.key === 'Escape' && ! $modal.is( '[hidden]' ) ) {
			closeDeleteModal();
		}
	} );

	$confirmInput.on( 'input', function () {
		$confirmBtn.prop( 'disabled', $( this ).val() !== deletingUsername );
	} );

	$confirmBtn.on( 'click', function () {
		if ( ! deletingUsername || $confirmInput.val() !== deletingUsername ) return;
		var username = deletingUsername;
		$confirmBtn.prop( 'disabled', true ).text( 'Deleting…' );

		// admin-ajax (not REST): deletion must work in the base edition too, which
		// ships no REST API. Server delegates to the same Schema::clear_account.
		$.post( nostalgie.ajax_url, {
			action:      'nostalgie_delete_account',
			_ajax_nonce: nostalgie.delete_nonce,
			username:    username,
		} )
		.done( function ( res ) {
			if ( ! res.success ) {
				$confirmBtn.prop( 'disabled', false ).text( 'Delete forever' );
				var emsg = 'Failed to delete @' + username + '.';
				if ( res.data && res.data.message ) { emsg += ' ' + res.data.message; }
				showInlineNotice( accountResult( username ), 'error', emsg );
				return;
			}
			var d = res.data;
			closeDeleteModal();
			$( '.nostalgie-account-card[data-username="' + username.replace( /"/g, '\\"' ) + '"]' ).remove();
			// The card that would have reported this no longer exists, so this one
			// goes to the page-level slot on purpose.
			showInlineNotice( $( '#nostalgie-accounts-result' ), 'success',
				'Deleted @' + username + ': ' +
				d.posts + ' post(s), ' +
				d.threads + ' thread(s), ' +
				d.comments + ' comment(s), ' +
				d.attachments + ' attachment(s).'
			);
			// Nothing left but the import card, which is now the only thing this
			// screen can do, so open it rather than leaving a lone "+".
			if ( ! $( '.nostalgie-account-card[data-username]' ).length ) {
				setImportOpen( true );
			}
		} )
		.fail( function ( xhr ) {
			$confirmBtn.prop( 'disabled', false ).text( 'Delete forever' );
			var msg = 'Failed to delete @' + username + '.';
			if ( xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message ) {
				msg += ' ' + xhr.responseJSON.data.message;
			}
			showInlineNotice( accountResult( username ), 'error', msg );
		} );
	} );

	// The import card, last in the account list, opens on its "+". Collapsed is
	// the resting state: the form behind it is read once per import, and left
	// open it would push the accounts it produces off the screen.
	function setImportOpen( open ) {
		var $card = $( '.nostalgie-import-card' );
		if ( ! $card.length ) return;
		$card.toggleClass( 'is-open', open );
		$card.find( '.nostalgie-import-toggle' ).attr( 'aria-expanded', open ? 'true' : 'false' );
		$card.find( '.nostalgie-import-body' ).prop( 'hidden', ! open );
	}

	$( document ).on( 'click', '.nostalgie-import-toggle', function () {
		setImportOpen( ! $( this ).closest( '.nostalgie-import-card' ).hasClass( 'is-open' ) );
	} );

	// Account card → Media Library access. Auto-saves on change like the feature flags,
	// and reports into its own card. The sentence comes back from PHP (it names
	// the level, which is translated there); only the failure fallback lives
	// here, where there is nothing to name.
	$( document ).on( 'change', '.nostalgie-media-visibility', function () {
		var $sel     = $( this );
		var username = $sel.data( 'username' );
		var previous = $sel.data( 'current' );
		var tier     = $sel.val();

		$sel.prop( 'disabled', true );
		$.post( nostalgie.ajax_url, {
			action:      'nostalgie_save_media_visibility',
			_ajax_nonce: nostalgie.media_visibility_nonce,
			username:    username,
			tier:        tier,
		} )
		.done( function ( res ) {
			$sel.prop( 'disabled', false );
			if ( ! res.success ) {
				$sel.val( previous );
				showInlineNotice( accountResult( username ), 'error',
					serverMsg( res, 'Failed to update Media Library access for @' + username + '.' ) );
				return;
			}
			// Correct the control to what was stored: an unknown value is
			// normalized server-side rather than rejected.
			$sel.val( res.data.tier ).data( 'current', res.data.tier );
			showInlineNotice( accountResult( username ), 'success', res.data.message );
		} )
		.fail( function () {
			$sel.val( previous ).prop( 'disabled', false );
			showInlineNotice( accountResult( username ), 'error', 'Failed to update Media Library access for @' + username + '.' );
		} );
	} );

	// Run the two-phase import against a server path (uploaded or browsed).
	function startImport( zipPath, isTemp ) {
		$progress.show();
		updateProgress( 0, 0 );
		$label.text( 'Initializing…' );

		// Nothing to cancel until init hands back a job id, so the button waits
		// for it. Reset here rather than at the end of a run: a failed run leaves
		// this state behind and the admin can start another without reloading.
		cancelJobId     = '';
		cancelRequested = false;
		$cancel.prop( 'disabled', true ).text( 'Cancel import' ).show();

		var payload = {
			action:           'nostalgie_import',
			_ajax_nonce:      nostalgie.nonce,
			phase:            'init',
			zip_path:         zipPath,
			is_temp:          isTemp ? 1 : 0,
			// Sent only when the guard is checked, so an empty since/until never
			// reaches the server as an accidental (and here meaningless) "".
			since:            $dateRange.is( ':checked' ) ? boundValue( $sinceYear, $sinceMonth ) : '',
			until:            $dateRange.is( ':checked' ) ? boundValue( $untilYear, $untilMonth ) : '',
			media_type:       $mediaType.length ? $mediaType.val() : '',
			generate_thumbnails: $genThumbs.is( ':checked' ) ? 1 : 0,
		};
		// The companion module contributes any extra init fields here.
		nostalgieAdmin.importPayload.forEach( function ( fn ) { fn( payload ); } );
		$.post( nostalgie.ajax_url, payload )
		.done( function ( res ) {
			if ( ! res.success ) {
				showNotice( 'error', serverMsg( res, 'Could not start import.' ) );
				releaseImport( true );
				return;
			}
			if ( res.data.schema_migrated ) {
				showNotice( 'success', 'Database schema was behind the plugin, so it was updated before importing.' );
			}
			cancelJobId = res.data.job_id;
			$cancel.prop( 'disabled', false );
			updateProgress( 0, res.data.total, 0, res.data.total_weight );
			runBatch( res.data.job_id, res.data.total, res.data.total_weight );
		} )
		.fail( function ( jqXHR, textStatus ) {
			showNotice( 'error', 'Could not start the import. ' + ajaxErrorMessage( jqXHR, textStatus ) );
			releaseImport( true );
		} );
	}

	// Ask the running job to stop, and leave the batch loop alone.
	//
	// The server ends the run at its next work-unit boundary and says so in the
	// batch response, which is what stops the loop. Stopping it here instead
	// would leave the browser walking away from a job the server still believes
	// is live, and would race a request already in flight. Because the flag is
	// read before each item, a cancel that lands in the gap between two batches
	// is caught by the next one before it claims anything.
	$cancel.on( 'click', function () {
		if ( cancelRequested || ! cancelJobId ) { return; }
		cancelRequested = true;
		$cancel.prop( 'disabled', true ).text( 'Cancelling…' );
		$label.text( 'Cancelling: finishing the item already under way…' );

		$.post( nostalgie.ajax_url, {
			action:      'nostalgie_import',
			_ajax_nonce: nostalgie.nonce,
			phase:       'cancel',
			job_id:      cancelJobId,
		} )
		.fail( function ( jqXHR, textStatus ) {
			// The job never heard, so it is still importing: hand the button back
			// rather than leave a dead control sitting over a live run.
			cancelRequested = false;
			$cancel.prop( 'disabled', false ).text( 'Cancel import' );
			showNotice( 'error', 'Could not cancel the import. It is still running. ' +
				ajaxErrorMessage( jqXHR, textStatus ) );
		} );
	} );

	// Slice the chosen File and POST it chunk-by-chunk; resolve with the assembled
	// server path. Each slice is its own small request, so PHP upload limits never
	// bite however large the export is.
	function uploadFile( file, onDone ) {
		var total = Math.max( 1, Math.ceil( file.size / CHUNK_SIZE ) );
		// Derived from the file (size + mtime), NOT random, so re-clicking Import
		// after a dropped upload reuses the SAME server-side .part and resumes it
		// instead of starting a fresh transfer. Only digits, so the server's
		// sanitize_key() leaves it intact.
		var uploadId = 'up_' + file.size + '_' + ( file.lastModified || 0 );
		$upProgress.show();
		$upRetry.hide(); // a prior failure may have left it showing

		function sendChunk( index, attempt ) {
			attempt = attempt || 0;
			var start = index * CHUNK_SIZE;
			var blob  = file.slice( start, start + CHUNK_SIZE );
			var fd    = new FormData();
			fd.append( 'action', 'nostalgie_upload_chunk' );
			fd.append( '_ajax_nonce', nostalgie.nonce );
			fd.append( 'upload_id', uploadId );
			fd.append( 'name', file.name );
			fd.append( 'chunk_index', index );
			// Byte start of this chunk. The server writes at this offset and trims
			// anything past it, so a re-sent chunk overwrites its own bytes rather
			// than appending a duplicate.
			fd.append( 'chunk_offset', start );
			fd.append( 'total_chunks', total );
			fd.append( 'chunk', blob );

			$.ajax( {
				url:         nostalgie.ajax_url,
				type:        'POST',
				data:        fd,
				processData: false,
				contentType: false,
			} )
			.done( function ( res ) {
				if ( ! res.success ) {
					showNotice( 'error', serverMsg( res, 'Upload failed.' ) );
					releaseImport();
					return;
				}
				if ( res.data.done ) {
					$upBar.css( 'width', '100%' );
					// Left showing (not hidden) once the import progress bar below
					// takes over: the path is where the upload can be found again,
					// whether the import that follows it dies mid-run or finishes and
					// the admin declines the delete-when-done prompt.
					$upLabel.text( 'Upload complete: ' + res.data.relative_path );
					onDone( res.data.path );
				} else {
					var pct = Math.round( ( ( index + 1 ) / total ) * 100 );
					$upBar.css( 'width', pct + '%' );
					$upLabel.text( 'Uploading… ' + humanSize( Math.min( file.size, ( index + 1 ) * CHUNK_SIZE ) ) +
						' / ' + humanSize( file.size ) + ' (' + pct + '%)' );
					// A chunk that landed restores a full retry allowance for the next.
					sendChunk( index + 1, 0 );
				}
			} )
			.fail( function ( jqXHR, textStatus ) {
				// A chunk POST killed in flight (a shared-host resource throttle, a
				// proxy 520 over a long run of rapid requests) is worth re-sending:
				// the server overwrites the SAME chunk in place, so a retry never
				// doubles or re-sends what already landed. Give up only once a chunk
				// cannot get through at all, and keep the assembled .part so a
				// re-clicked Import resumes from it.
				if ( attempt < UPLOAD_RETRIES && worthRetrying( jqXHR, textStatus ) ) {
					$upLabel.text( 'Upload paused at ' + ( humanSize( start ) || '0 B' ) + ' / ' +
						humanSize( file.size ) + '. Retrying (' + ( attempt + 1 ) + ' of ' + UPLOAD_RETRIES + ')…' );
					window.setTimeout( function () {
						sendChunk( index, attempt + 1 );
					}, 1000 * ( attempt + 1 ) );
					return;
				}
				// humanSize renders 0 as empty, and a first-chunk failure is exactly
				// when knowing nothing got through matters.
				showNotice( 'error', 'Upload stopped after ' + ( humanSize( start ) || '0 B' ) +
					' of ' + humanSize( file.size ) + '. ' + ajaxErrorMessage( jqXHR, textStatus ) +
					' What has uploaded is kept — Resume upload continues from here. If it keeps failing, copy the .zip to your server yourself (for example over SFTP) and import it from the "Choose a file on the server" tab.' );
				releaseImport();
				// The automatic retries are spent, so hand control back with an
				// explicit Resume: it re-probes what the server already holds and
				// continues from there, re-sending only the chunk that was in flight,
				// never the bytes already assembled. Namespaced + off() so repeated
				// failures never stack handlers onto the one button.
				$upRetry.show().off( 'click.nostalgieResume' ).on( 'click.nostalgieResume', function () {
					$upRetry.hide();
					$btn.prop( 'disabled', true ).text( 'Importing…' );
					setImportControlsDisabled( true );
					uploadFile( file, onDone );
				} );
			} );
		}

		// Ask what the server already holds for this file, so a re-clicked Import
		// resumes a partly-uploaded export instead of restarting it. A failed or
		// unanswered probe just starts from 0, it never blocks the upload.
		$.post( nostalgie.ajax_url, {
			action:      'nostalgie_upload_probe',
			_ajax_nonce: nostalgie.nonce,
			upload_id:   uploadId,
		} )
		.done( function ( res ) {
			var have = ( res && res.success && res.data && res.data.received_bytes ) || 0;
			// Resume at the chunk the existing bytes fall within: its offset is at or
			// before what is on disk, so the server trims a partial tail and rewrites
			// that one chunk cleanly. Capped at the last chunk so a fully-uploaded
			// file (whose final response was lost) re-sends its last chunk and
			// triggers the assemble-and-rename rather than running off the end.
			var startIndex = Math.min( total - 1, Math.floor( have / CHUNK_SIZE ) );
			if ( startIndex > 0 ) {
				var resumePct = Math.round( ( startIndex / total ) * 100 );
				$upBar.css( 'width', resumePct + '%' );
				$upLabel.text( 'Resuming upload at ' + humanSize( startIndex * CHUNK_SIZE ) +
					' / ' + humanSize( file.size ) + '…' );
			}
			sendChunk( startIndex, 0 );
		} )
		.fail( function () {
			sendChunk( 0, 0 );
		} );
	}

	// --- Source switching --------------------------------------------------
	$( document ).on( 'click', '.nostalgie-source-tabs .nav-tab', function ( e ) {
		e.preventDefault();
		$( '.nostalgie-source-tabs .nav-tab' ).removeClass( 'nav-tab-active' );
		$( this ).addClass( 'nav-tab-active' );
		var src = currentSource();
		$( '.nostalgie-source-pane' ).each( function () {
			$( this ).toggle( $( this ).data( 'pane' ) === src );
		} );
		if ( src === 'server' && ! browseInit ) {
			browseInit = true;
			browse( '' ); // server resolves '' to the default start dir
		}
		refreshImportButton();
	} );

	$file.on( 'change', function () {
		$upProgress.hide();
		$upBar.css( 'width', '0' );
		$upLabel.text( '' );
		refreshImportButton();
	} );

	// --- Server file browser -----------------------------------------------
	function browse( path ) {
		$browserList.html( '<li class="nostalgie-browser-loading">Loading…</li>' );
		$.post( nostalgie.ajax_url, {
			action:      'nostalgie_browse',
			_ajax_nonce: nostalgie.nonce,
			path:        path,
		} )
		.done( function ( res ) {
			if ( ! res.success ) {
				$browserList.html( '' );
				showNotice( 'error', serverMsg( res, 'Could not list folder.' ) );
				return;
			}
			renderBrowser( res.data );
		} )
		.fail( function ( jqXHR, textStatus ) {
			$browserList.html( '' );
			showNotice( 'error', 'Could not list that folder. ' + ajaxErrorMessage( jqXHR, textStatus ) );
		} );
	}

	function renderBrowser( data ) {
		$browserPath.val( data.path );
		var $ul = $( '<div/>' ); // build detached, swap once
		var rows = [];
		if ( data.parent ) {
			rows.push( '<li class="nostalgie-dir is-parent" data-path="' + escAttr( data.parent ) + '">⬑ ..</li>' );
		}
		data.dirs.forEach( function ( d ) {
			rows.push( '<li class="nostalgie-dir" data-path="' + escAttr( d.path ) + '">📁 ' + escHtml( d.name ) + '</li>' );
		} );
		data.files.forEach( function ( f ) {
			rows.push( '<li class="nostalgie-zip" data-path="' + escAttr( f.path ) + '">🗜 ' + escHtml( f.name ) +
				' <span class="nostalgie-zip-size">' + humanSize( f.size ) + '</span></li>' );
		} );
		if ( ! rows.length ) {
			rows.push( '<li class="nostalgie-browser-empty">No folders or .zip files here.</li>' );
		}
		$browserList.html( rows.join( '' ) );
	}

	function escHtml( s ) { return $( '<i/>' ).text( s ).html(); }
	function escAttr( s ) { return escHtml( s ).replace( /"/g, '&quot;' ); }

	$( document ).on( 'click', '#nostalgie-browser-list .nostalgie-dir', function () {
		browse( $( this ).data( 'path' ) );
	} );

	$( document ).on( 'click', '#nostalgie-browser-list .nostalgie-zip', function () {
		serverPath = String( $( this ).data( 'path' ) );
		$browserList.find( '.nostalgie-zip' ).removeClass( 'selected' );
		$( this ).addClass( 'selected' );
		$browserSel.text( serverPath );
		refreshImportButton();
	} );

	$( '#nostalgie-browser-go' ).on( 'click', function () {
		browse( $browserPath.val().trim() );
	} );
	$browserPath.on( 'keydown', function ( e ) {
		if ( e.key === 'Enter' ) { e.preventDefault(); browse( $browserPath.val().trim() ); }
	} );

	// --- Pre-import disclosure ---------------------------------------------
	// Everything the chosen options are about to store, stated once, at the last
	// moment changing your mind is still free. The notices are rendered by
	// Admin::render_import_confirm_modal() and revealed here, so the wording has
	// one home (ImportDisclosure) shared with `wp nostalgie import`.
	var $confirmModal = $( '#nostalgie-import-confirm' );

	// Client mirror of ImportDisclosure::applies(), covering ONLY the notices
	// whose answer is a checkbox. Those rules are contributed by whichever add-on
	// module renders the checkboxes, keyed by the row's data-when.
	// Every other key was already decided server-side (geocoder, whether this
	// server reads .htaccess) and its row exists in the DOM only when it applies,
	// so an unlisted row is simply shown. That split is deliberate: nothing a
	// browser can toggle should be able to surface a claim about a capability
	// this build does not have.
	var disclosureRules = nostalgieAdmin.disclosureRules;

	function openImportConfirm() {
		$confirmModal.find( '.nostalgie-disclosure-item' ).each( function () {
			var rule = disclosureRules[ $( this ).data( 'when' ) ];
			if ( rule && ! rule() ) {
				$( this ).attr( 'hidden', true );
			} else {
				$( this ).removeAttr( 'hidden' );
			}
		} );
		$confirmModal.removeAttr( 'hidden' );
		// Focus the confirm button, not the panel: it is the affirmative act,
		// and Escape/Cancel are both still one keystroke away from it.
		setTimeout( function () { $confirmModal.find( '.nostalgie-import-go' ).trigger( 'focus' ); }, 0 );
	}

	function closeImportConfirm() {
		$confirmModal.attr( 'hidden', true );
	}

	$( document ).on( 'click', '#nostalgie-import-confirm [data-action="import-cancel"]', function () {
		closeImportConfirm();
	} );

	$( document ).on( 'keydown', function ( e ) {
		if ( e.key === 'Escape' && $confirmModal.length && ! $confirmModal.is( '[hidden]' ) ) {
			closeImportConfirm();
		}
	} );

	$( document ).on( 'click', '#nostalgie-import-confirm .nostalgie-import-go', function () {
		closeImportConfirm();
		beginImport();
	} );

	// --- Date range validation ---------------------------------------------
	// An <input type="date"> reports value '' for a half-entered date (a year
	// with no month or day) exactly as it does for an untouched one, and the
	// server drops an empty bound as "no limit". So a mistyped date would
	// otherwise widen the import past the range this UI still shows, without
	// saying anything. `validity.badInput` is the only thing that separates the
	// two: true only while the control holds something it cannot read as a
	// date. Returns [ message, field-to-focus ], empty message when the options
	// are coherent.
	function dateRangeProblem() {
		if ( ! $dateRange.is( ':checked' ) ) {
			return [ '', null ];
		}
		if ( $sinceMonth.val() && ! $sinceYear.val() ) {
			return [ 'The start date has a month but no year. Pick a year, or clear the month.', $sinceYear ];
		}
		if ( $untilMonth.val() && ! $untilYear.val() ) {
			return [ 'The end date has a month but no year. Pick a year, or clear the month.', $untilYear ];
		}
		var since = boundValue( $sinceYear, $sinceMonth ), until = boundValue( $untilYear, $untilMonth );
		if ( ! since && ! until ) {
			return [ 'Limit to a date range is ticked but neither date is set. Set a start date, an end date, or both, or untick it to import the whole archive.', $sinceYear ];
		}
		// Normalize a year-only bound before comparing: a "from" year opens at
		// January, a "to" year closes at December (matching parse_date_bound), so
		// "from 2020-06" to "to 2020" is the valid Jun–Dec window, not a reversed
		// pair. A truly reversed pair is a window nothing can fall in: an import
		// that reports zero new items reads as "already imported", not a typo.
		if ( since && until ) {
			var s = /^\d{4}$/.test( since ) ? since + '-01' : since;
			var u = /^\d{4}$/.test( until ) ? until + '-12' : until;
			if ( s > u ) {
				return [ 'The start date is after the end date, so no post can match. Swap them.', $sinceYear ];
			}
		}
		return [ '', null ];
	}

	// --- Import button -----------------------------------------------------
	// The button opens the disclosure; the disclosure starts the import. Guarded
	// on the modal existing so a render that somehow omitted it can never leave
	// the admin with a dead Import button.
	$btn.on( 'click', function () {
		// Ahead of the disclosure: what it describes includes the date window,
		// and a bound that will not survive the trip must be fixed before the
		// admin is asked to confirm anything.
		var problem = dateRangeProblem();
		if ( problem[0] ) {
			showNotice( 'error', problem[0] );
			if ( problem[1] ) {
				problem[1].trigger( 'focus' );
			}
			return;
		}
		if ( currentSource() === 'upload' && uploadSizeProblem() ) {
			showNotice( 'error', uploadSizeProblem() );
			return;
		}
		if ( $confirmModal.length ) {
			openImportConfirm();
			return;
		}
		beginImport();
	} );

	// Said as soon as the file is picked, before the admin fills in the rest.
	$file.on( 'change', function () {
		var problem = uploadSizeProblem();
		if ( problem ) {
			showNotice( 'error', problem );
		} else {
			$status.html( '' );
		}
	} );

	function beginImport() {
		$btn.prop( 'disabled', true ).text( 'Importing…' );
		$status.html( '' );
		// Locked for the whole run: every filter/source control the job doesn't
		// already have its own copy of would otherwise look changeable mid-import.
		setImportControlsDisabled( true );

		if ( currentSource() === 'upload' ) {
			var file = $file[0].files[0];
			if ( ! file ) {
				showNotice( 'error', 'Please choose a .zip file.' );
				releaseImport();
				return;
			}
			uploadFile( file, function ( path ) {
				startImport( path, true );
			} );
		} else {
			if ( ! serverPath ) {
				showNotice( 'error', 'Please select a .zip file on the server.' );
				releaseImport();
				return;
			}
			startImport( serverPath, false );
		}
	}
} );
