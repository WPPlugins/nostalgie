/**
 * Media Library list view. Core links an item's title and thumbnail to the Edit
 * Media screen only when the user can edit_post it, which MediaGuard denies for
 * imported media, so those rows render with no link and no way in from this view.
 * The row's "View details" action deep-links to the grid details modal instead.
 * This makes the thumbnail and title open that same link, so an imported row is
 * as clickable as any other.
 *
 * List view does not load media-views, so this is standalone (jQuery only) and
 * separate from media-modal.js.
 */
( function ( $ ) {
	$( function () {
		$( '#the-list > tr' ).each( function () {
			var row = this;

			// The presence of the View details action both identifies an imported
			// row and carries the exact grid deep-link to reuse.
			var action = row.querySelector( '.row-actions .nostalgie_details a' );
			if ( ! action ) {
				return;
			}
			var href = action.getAttribute( 'href' );
			if ( ! href ) {
				return;
			}

			// The primary column is a <th scope="row"> in the list table, not a
			// <td>, so match on the class alone.
			var strong = row.querySelector( '.column-title .has-media-icon' )
				|| row.querySelector( '.column-title strong' );
			if ( ! strong || strong.querySelector( 'a' ) ) {
				return;
			}

			// Wrap the media icon and title text in one link, the way core's own
			// editable-title markup does. Stop at a media-state span so a state
			// label ("Header Image") stays outside the link.
			var link = document.createElement( 'a' );
			link.href = href;
			var node = strong.firstChild;
			while ( node && ! ( node.nodeType === 1 && node.classList && node.classList.contains( 'post-state' ) ) ) {
				var next = node.nextSibling;
				link.appendChild( node );
				node = next;
			}
			strong.insertBefore( link, strong.firstChild );
		} );
	} );
}( jQuery ) );
