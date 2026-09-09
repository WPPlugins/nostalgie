/**
 * Add the imported-media entries to the Media Library *grid* view's type
 * dropdown (upload.php, the default mode), the one already offering All media
 * items / Images / … / Unattached / Mine.
 *
 * ONE ENTRY PER ACCOUNT, labelled with its @handle, and under each the imported
 * media kinds (Images / Videos / Carousels / Stories / Archived). Selecting the
 * account lists all of its imported media; selecting a kind narrows to that
 * kind of it. Every other entry, and every media modal elsewhere in wp-admin,
 * lists everything BUT imported media. That default is enforced server-side in
 * MediaLibrary::filter_grid_query, so this file only has to make the dropdown
 * say what the server is already doing.
 *
 * The accounts come from the server (nostalgieMediaFilter.accounts) already
 * narrowed to the ones this user's media tier permits, so an account they may
 * not browse is never offered. An empty list adds no entries at all.
 *
 * The account and the kind ride in ONE value, `<kind>:<account>`, because core
 * merges a filter's `props` into the Attachments collection as a flat map where
 * two keys could disagree, and because the server reads one parameter with one
 * answer (MediaLibrary::filter_account).
 *
 * The kinds are INDENTED rather than wrapped in an <optgroup>: core builds this
 * select from a flat map of filters and offers no grouping, and overriding its
 * render() to add one would pin us to core's option markup. The list view,
 * which renders its own select server-side, does use real optgroups.
 *
 * The list view gets a select of its own server-side
 * (MediaLibrary::media_filter_dropdown via restrict_manage_posts): core builds
 * the list view's equivalent dropdown from an unfiltered get_views() and loads
 * no media-views in list mode, so there is nothing to extend there.
 *
 * Mechanism: subclass wp.media.view.AttachmentFilters.All, which
 * AttachmentsBrowser.createToolbar instantiates by reference, so reassigning it
 * is enough and the toolbar itself is left alone. The entry's `props` are merged
 * into the Attachments collection props on change, riding the AJAX query as
 * query[nostalgie_media].
 *
 * Hand-written, non-minified, against window.wp globals (no build step), same
 * convention as media-modal.js. Labels come from wp_localize_script
 * (nostalgieMediaFilter). Guards on wp.media so it is inert if the views are
 * absent on a given screen.
 *
 * DEEP LINKING: wp_enqueue_media() never puts $_GET into
 * wp.media.view.settings, and AttachmentFilters.select() only ever matches
 * against whatever is already in the shared query-props model (this.model,
 * which createToolbar() sets to this.collection.props, the exact model the
 * Attachments collection queries with) — so core reads no query string on
 * page load, deep-linked or not. A link built with `?nostalgie_media=…`
 * (Admin::render_accounts_tab's per-account "Open library" button) would
 * otherwise land on the grid with "All media items" selected and nothing
 * filtered. Reading
 * the param ourselves and pushing it into that same model, below, is what
 * makes both the dropdown's initial selection and its first query agree with
 * the URL that opened the page.
 */
( function ( wp ) {
	'use strict';

	if ( ! wp || ! wp.media || ! wp.media.view ||
		! wp.media.view.AttachmentFilters || ! wp.media.view.AttachmentFilters.All ) {
		return;
	}

	var l10n = window.nostalgieMediaFilter || { kinds: {}, accounts: [] };
	var All  = wp.media.view.AttachmentFilters.All;

	// Every entry we add sends the same shape; only nostalgie_media differs.
	function props( value ) {
		return {
			status:           null,
			type:             null,
			uploadedTo:       null,
			orderby:          'date',
			order:            'DESC',
			author:           null,
			nostalgie_media: value
		};
	}

	// Mirrors MediaLibrary::filter_value()/split_value() on the PHP side: the
	// mode and account ride in one `<mode>:<account>` (or bare `<mode>`) value
	// under the same query var the list view's server-rendered <select> reads.
	function currentValue() {
		return new URLSearchParams( window.location.search ).get( 'nostalgie_media' ) || '';
	}

	wp.media.view.AttachmentFilters.All = All.extend( {
		createFilters: function () {
			All.prototype.createFilters.apply( this, arguments );

			// Every core entry has to clear our prop, the same way core's own
			// entries clear uploadedTo and author. Without this, switching from
			// an account back to Images would keep the prop set and go on
			// listing that account's images.
			//
			// null, not '': AttachmentFilters.select() coerces an absent prop to
			// null when matching the model against each filter, so null is what
			// makes core's entries selectable on a first load, where the prop has
			// never been set.
			Object.keys( this.filters ).forEach( function ( key ) {
				this.filters[ key ].props.nostalgie_media = null;
			}, this );

			// Last. Core's own entries top out at 50, and Trash (the only other
			// one that can sort alongside) is absent unless MEDIA_TRASH is on.
			var priority = 60;
			var kinds    = Object.keys( l10n.kinds || {} );
			var current  = currentValue();
			var matched  = null; // this.filters key naming the page's own URL, if any

			// Filter keys are numbered rather than built from the account and
			// kind: a handle may contain an underscore, so `<account>_<kind>`
			// could collide with another account's entry and silently drop it.
			// The number only has to be unique, core matches a selected filter
			// by its props, not by its key.
			( l10n.accounts || [] ).forEach( function ( account ) {
				// The account entry is itself the "all of this account" choice,
				// so it carries the `only` kind.
				var accountKey = 'nostalgie_' + priority;
				this.filters[ accountKey ] = {
					text: '@' + account,
					props: props( 'only:' + account ),
					priority: priority++
				};
				if ( current === 'only:' + account ) {
					matched = accountKey;
				}

				kinds.forEach( function ( kind ) {
					var kindKey = 'nostalgie_' + priority;
					this.filters[ kindKey ] = {
						// Non-breaking, so the indent survives the whitespace
						// collapsing an <option> would otherwise apply to it.
						text: '\u00a0\u00a0' + l10n.kinds[ kind ],
						props: props( kind + ':' + account ),
						priority: priority++
					};
					if ( current === kind + ':' + account ) {
						matched = kindKey;
					}
				}, this );
			}, this );

			// See the file-level DEEP LINKING note: push the URL's value into the
			// shared query-props model ourselves, since nothing else will. Only
			// when it names a filter this user's accounts actually offer, an
			// unmatched or stale value is left to fall through to core's own
			// "All media items" default rather than silently dropping the prop
			// mid-air.
			if ( matched ) {
				this.model.set( this.filters[ matched ].props );
			}
		}
	} );
} )( window.wp );
