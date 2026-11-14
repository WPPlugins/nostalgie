/**
 * Nostalgie Media block, editor script.
 *
 * Hand-written, NON-MINIFIED ES5 against the `window.wp.*` globals (no build
 * step / bundler), to keep the wordpress.org-distributed Base package free of
 * minified code without published source. Dependencies are declared in
 * index.asset.php; keep the two in sync.
 *
 * This is a DYNAMIC block: `save` returns null and the markup is produced
 * server-side by Shortcode::render() (registered as the block's render_callback
 * in PHP). That is deliberate, each page load must mint a fresh per-id
 * media nonce, so nothing is frozen into post_content. The editor preview
 * uses ServerSideRender, which round-trips through that same PHP renderer.
 *
 * WHAT THE AUTHOR PICKS vs WHAT THE BLOCK STORES. The block stores stable
 * Instagram ids, because local attachment ids are reassigned on every clear +
 * reimport (the REST "id ⇒ filename ⇒ match" invariant). There are TWO of them
 * and they address different things:
 *
 *   post="<id>", a POST. Renders every item of that post/carousel, in order.
 *   id="<id>,…", one or more individual MEDIA ITEMS, in the order given.
 *   (`id` wins when both are set, see Shortcode::build.)
 *
 * Both are opaque 17-digit numbers, undiscoverable from the editor, so the
 * picker below makes the choice itself the visible act: click a post to use
 * the whole post, or open it and click items to use those, and it writes
 * whichever field that implies, keeping the two mutually exclusive. The raw
 * fields survive under "Advanced", for pasting a reference from elsewhere (the
 * find-post ability emits one) and for seeing what got stored.
 */
( function ( wp ) {
	'use strict';

	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var useRef = wp.element.useRef;
	var cloneElement = wp.element.cloneElement;
	var registerBlockType = wp.blocks.registerBlockType;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var BlockControls = wp.blockEditor.BlockControls;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var PanelBody = wp.components.PanelBody;
	var TextControl = wp.components.TextControl;
	var SelectControl = wp.components.SelectControl;
	var ToggleControl = wp.components.ToggleControl;
	var Placeholder = wp.components.Placeholder;
	var Button = wp.components.Button;
	var Modal = wp.components.Modal;
	var Spinner = wp.components.Spinner;
	var Notice = wp.components.Notice;
	var ToolbarGroup = wp.components.ToolbarGroup;
	var ToolbarButton = wp.components.ToolbarButton;
	var ResizableBox = wp.components.ResizableBox;
	var ServerSideRender = wp.serverSideRender;
	// Still underscore-prefixed, and what core's own blocks use to fill the
	// editor's grouped panels: the Styles tab's Dimensions section is a ToolsPanel
	// core owns, and a block contributes ToolsPanelItems to it. Absent on an older
	// build ⇒ every setting falls back to a plain PanelBody under Settings.
	var ToolsPanel = wp.components.__experimentalToolsPanel || null;
	var ToolsPanelItem = wp.components.__experimentalToolsPanelItem || null;
	var hasToolsPanel = !! ( ToolsPanel && ToolsPanelItem );
	// Still underscore-prefixed in wp.components, and the only stable way to get
	// core's number-plus-unit field without a build step. Absent on an older
	// build ⇒ LengthControl falls back to a plain text field, which the PHP side
	// parses identically (a bare number means px).
	var UnitControl = wp.components.__experimentalUnitControl || null;
	var __ = wp.i18n.__;
	var _n = wp.i18n._n;
	var sprintf = wp.i18n.sprintf;
	var isRTL = wp.i18n.isRTL;

	// Localized by BlockPicker::localize(), on enqueue_block_editor_assets and
	// only for a user with edit_posts. Absent for an author who may not browse,
	// in which case the picker is not offered and the manual reference fields
	// render (opened) as the only way in.
	var cfg = window.nostalgieBlock || null;

	/* ------------------------------------------------------------------
	 * Data
	 * --------------------------------------------------------------- */

	/**
	 * POST to the picker's admin-ajax handler. Resolves with the payload, or
	 * rejects with an Error carrying a message fit to show the author.
	 */
	function pick( params ) {
		if ( ! cfg ) {
			return Promise.reject( new Error( __( 'The media picker is unavailable.', 'nostalgie' ) ) );
		}

		var body = new window.FormData();
		body.append( 'action', 'nostalgie_pick' );
		body.append( '_ajax_nonce', cfg.nonce );
		Object.keys( params ).forEach( function ( key ) {
			if ( params[ key ] !== undefined && params[ key ] !== null ) {
				body.append( key, params[ key ] );
			}
		} );

		return window.fetch( cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: body
		} ).then( function ( response ) {
			return response.json().catch( function () {
				throw new Error( __( 'The server returned an unreadable response.', 'nostalgie' ) );
			} );
		} ).then( function ( json ) {
			if ( ! json || ! json.success ) {
				var message = json && json.data && json.data.message
					? json.data.message
					: __( 'Could not load imported media.', 'nostalgie' );
				throw new Error( message );
			}
			return json.data;
		} );
	}

	/* ------------------------------------------------------------------
	 * Presentation helpers
	 * --------------------------------------------------------------- */

	/** Comma-separated `id=` attribute → array of media ids. */
	function idList( value ) {
		return String( value || '' ).split( ',' ).map( function ( part ) {
			return part.trim();
		} ).filter( function ( part ) {
			return part !== '';
		} );
	}

	/**
	 * One sentence describing what the block will render, in the author's terms
	 * rather than the stored attribute's: it names the CHOICE, not the id(s) it
	 * resolves to, which only appear under Advanced.
	 */
	function describeSelection( attributes ) {
		var ids = idList( attributes.id );
		if ( ids.length ) {
			return sprintf(
				/* translators: %d: number of individually selected media items. */
				_n( '%d selected media item', '%d selected media items', ids.length, 'nostalgie' ),
				ids.length
			);
		}
		if ( attributes.post ) {
			return __( 'A whole post, with every item in order', 'nostalgie' );
		}
		return __( 'Nothing chosen yet', 'nostalgie' );
	}

	/** Badge text for a post card: item count for a carousel, kind otherwise. */
	function postBadge( post ) {
		if ( post.media_count > 1 ) {
			return sprintf(
				/* translators: %d: number of media items in a carousel post. */
				_n( '%d item', '%d items', post.media_count, 'nostalgie' ),
				post.media_count
			);
		}
		if ( post.format === 'video' ) {
			return __( 'Video', 'nostalgie' );
		}
		if ( post.format === 'story' ) {
			return __( 'Story', 'nostalgie' );
		}
		return '';
	}

	// Inline styles rather than a stylesheet: the block ships no build step and
	// this is the only markup in the plugin that needs them.
	var styles = {
		grid: {
			display: 'grid',
			gridTemplateColumns: 'repeat(auto-fill, minmax(140px, 1fr))',
			gap: '12px',
			marginTop: '12px'
		},
		card: {
			display: 'block',
			width: '100%',
			padding: 0,
			border: '1px solid #ddd',
			borderRadius: '4px',
			overflow: 'hidden',
			background: '#fff',
			cursor: 'pointer',
			textAlign: 'left',
			height: 'auto'
		},
		cardSelected: {
			borderColor: 'var(--wp-admin-theme-color, #3858e9)',
			boxShadow: '0 0 0 2px var(--wp-admin-theme-color, #3858e9)'
		},
		tile: {
			position: 'relative',
			width: '100%',
			aspectRatio: '1 / 1',
			background: '#f0f0f0',
			display: 'flex',
			alignItems: 'center',
			justifyContent: 'center',
			overflow: 'hidden'
		},
		thumb: { width: '100%', height: '100%', objectFit: 'cover', display: 'block' },
		badge: {
			position: 'absolute',
			top: '6px',
			right: '6px',
			padding: '1px 6px',
			borderRadius: '10px',
			background: 'rgba(0,0,0,0.65)',
			color: '#fff',
			fontSize: '11px',
			lineHeight: '18px'
		},
		meta: { padding: '6px 8px', fontSize: '12px', lineHeight: 1.4 },
		caption: {
			display: 'block',
			overflow: 'hidden',
			textOverflow: 'ellipsis',
			whiteSpace: 'nowrap',
			color: '#1e1e1e'
		},
		date: { display: 'block', color: '#757575' },
		footer: {
			display: 'flex',
			gap: '8px',
			alignItems: 'center',
			marginTop: '16px',
			paddingTop: '12px',
			borderTop: '1px solid #e0e0e0'
		},
		summary: {
			padding: '8px 12px',
			background: '#f0f0f0',
			borderRadius: '2px',
			marginBottom: '8px',
			fontSize: '12px'
		},
		// Tinted and rule-marked so it reads as an offer rather than as more of
		// the neutral summary box it sits under.
		offer: {
			padding: '8px 12px',
			background: '#f0f6fc',
			borderLeft: '3px solid var(--wp-admin-theme-color, #3858e9)',
			marginBottom: '16px',
			fontSize: '12px'
		}
	};

	function mergeStyle( base, extra ) {
		var out = {};
		Object.keys( base ).forEach( function ( key ) {
			out[ key ] = base[ key ];
		} );
		if ( extra ) {
			Object.keys( extra ).forEach( function ( key ) {
				out[ key ] = extra[ key ];
			} );
		}
		return out;
	}

	/** A square thumbnail tile, falling back to a dashicon when there is none. */
	function Tile( props ) {
		var badge = props.badge
			? el( 'span', { style: styles.badge }, props.badge )
			: null;

		var inner = props.thumbnail
			? el( 'img', { src: props.thumbnail, alt: '', style: styles.thumb } )
			: el( 'span', {
				className: 'dashicons dashicons-' + ( props.icon || 'format-image' ),
				style: { fontSize: '32px', width: '32px', height: '32px', color: '#949494' }
			} );

		return el( 'span', { style: styles.tile }, inner, badge );
	}

	/* ------------------------------------------------------------------
	 * Sizing controls (the core Image block's set)
	 * --------------------------------------------------------------- */

	// The units core offers on an image's width/height. `default` is what the
	// field pre-fills when the author switches to that unit with no value yet.
	var SIZE_UNITS = [
		{ value: 'px', label: 'px', default: 0 },
		{ value: '%', label: '%', default: 100 },
		{ value: 'em', label: 'em', default: 0 },
		{ value: 'rem', label: 'rem', default: 0 },
		{ value: 'vw', label: 'vw', default: 100 },
		{ value: 'vh', label: 'vh', default: 100 }
	];

	/**
	 * One length field. Stores the raw CSS string ("50%", "300px") exactly as the
	 * core Image block does, so what the author sees is what the shortcode's
	 * width=/height= takes and what lands in the wrapper's inline style.
	 */
	function LengthControl( props ) {
		if ( UnitControl ) {
			return el( UnitControl, {
				label: props.label,
				value: props.value || '',
				units: SIZE_UNITS,
				min: 0,
				onChange: function ( next ) {
					setAttributeString( props.onChange, next );
				},
				__next40pxDefaultSize: true
			} );
		}
		return el( TextControl, {
			label: props.label,
			value: props.value || '',
			placeholder: props.placeholder,
			onChange: props.onChange,
			__nextHasNoMarginBottom: true
		} );
	}

	/** UnitControl hands back undefined when cleared; the attribute wants ''. */
	function setAttributeString( onChange, next ) {
		onChange( next === undefined || next === null ? '' : String( next ) );
	}

	// Core's aspect-ratio list, same values and the same wording, so an author
	// who knows the Image block recognizes this one.
	//
	// `custom` is the editor's own entry and is NEVER an attribute value: it is
	// how the control reports a shape this list has no name for. Disabled and
	// hidden (core's AspectRatioTool entry, verbatim), so it can be displayed
	// without being offered.
	var ASPECT_OPTIONS = [
		{ label: __( 'Original', 'nostalgie' ), value: '' },
		{ label: __( 'Square - 1:1', 'nostalgie' ), value: '1' },
		{ label: __( 'Standard - 4:3', 'nostalgie' ), value: '4/3' },
		{ label: __( 'Portrait - 3:4', 'nostalgie' ), value: '3/4' },
		{ label: __( 'Classic - 3:2', 'nostalgie' ), value: '3/2' },
		{ label: __( 'Classic Portrait - 2:3', 'nostalgie' ), value: '2/3' },
		{ label: __( 'Wide - 16:9', 'nostalgie' ), value: '16/9' },
		{ label: __( 'Tall - 9:16', 'nostalgie' ), value: '9/16' },
		{ label: __( 'Custom', 'nostalgie' ), value: 'custom', disabled: true, hidden: true }
	];

	/* ------------------------------------------------------------------
	 * Drag-to-resize
	 * --------------------------------------------------------------- */

	// Smallest box a drag may leave behind. Below this the handles overlap each
	// other and the preview has nothing left to show.
	var MIN_RESIZE = 60;

	/**
	 * The `aspect` attribute as a number (width ÷ height), or null when the media
	 * keeps its own ratio, which is what an empty value means. Mirrors
	 * Shortcode::css_aspect, so the drag is locked to exactly the ratio the
	 * server will emit; a value that PHP would drop reads as "original" here too,
	 * and the drag stays free rather than locking to a ratio nothing renders.
	 */
	function aspectRatio( value ) {
		var v = String( value || '' ).toLowerCase().trim();
		if ( v === '' || v === 'auto' || v === 'original' ) {
			return null;
		}
		var pair = v.match( /^(\d+(?:\.\d+)?)\s*\/\s*(\d+(?:\.\d+)?)$/ );
		if ( pair ) {
			return parseFloat( pair[ 1 ] ) > 0 && parseFloat( pair[ 2 ] ) > 0
				? parseFloat( pair[ 1 ] ) / parseFloat( pair[ 2 ] )
				: null;
		}
		if ( /^\d+(?:\.\d+)?$/.test( v ) && parseFloat( v ) > 0 ) {
			return parseFloat( v );
		}
		return null;
	}

	/**
	 * What the Aspect ratio select must show for these attributes, which is NOT
	 * simply the `aspect` value. It reports the shape the block will really
	 * render, so the control can never read "Original" over a box the author has
	 * already given a fixed shape:
	 *
	 * - An explicit height beats `aspect-ratio` in CSS, so a height is the shape,
	 *   whatever `aspect` holds. Dragging the bottom edge (and then a side) is
	 *   how an author reaches any ratio at all without touching this control.
	 * - A ratio outside the list, a hand-written `aspect="16/10"`, has no entry
	 *   to select.
	 *
	 * Both answer `custom`. Width alone is absent from all this on purpose: it
	 * scales the media without reshaping it, which IS the original ratio.
	 */
	function aspectSelectValue( attributes ) {
		if ( attributes.height ) {
			return 'custom';
		}
		var value = String( attributes.aspect || '' );
		var named = ASPECT_OPTIONS.some( function ( option ) {
			return ! option.hidden && option.value === value;
		} );
		if ( named ) {
			return value;
		}
		// A value PHP would drop renders nothing, so it reads as Original here
		// too, exactly as aspectRatio() leaves the drag free for one.
		return aspectRatio( value ) === null ? '' : 'custom';
	}

	/**
	 * A dragged pixel width, in the unit the attribute already used. Only `%` is
	 * worth carrying over: it is the one unit whose point is to track the
	 * container, so rewriting it to px would silently freeze a responsive embed
	 * at whatever the editor column happened to be. Every other unit commits px,
	 * as the core Image block does.
	 */
	function commitWidth( pixels, previous, containerPixels ) {
		if ( /%$/.test( String( previous || '' ).trim() ) && containerPixels > 0 ) {
			return Math.round( pixels / containerPixels * 100 ) + '%';
		}
		return Math.round( pixels ) + 'px';
	}

	/**
	 * A measured box as an `aspect` value. Four decimals: the attribute reaches
	 * the style attribute verbatim, and a raw float carries fifteen digits of
	 * noise for a difference no screen can show. Returns '' for an unmeasurable
	 * box, which reads as "original" everywhere, the only safe answer when the
	 * shape is unknown.
	 */
	function boxAspect( elt ) {
		var width = elt ? elt.offsetWidth : 0;
		var height = elt ? elt.offsetHeight : 0;
		if ( ! ( width > 0 ) || ! ( height > 0 ) ) {
			return '';
		}
		return String( Math.round( width / height * 10000 ) / 10000 );
	}

	/**
	 * Which side handles to offer, matching the core Image block: a handle sits
	 * on the edge the block can actually grow towards, so a right-aligned block
	 * grows leftwards and a centred one both ways.
	 */
	function sideHandles( align ) {
		if ( align === 'center' ) {
			return { left: true, right: true };
		}
		var rtl = typeof isRTL === 'function' && isRTL();
		if ( rtl ) {
			return align === 'left' ? { left: false, right: true } : { left: true, right: false };
		}
		return align === 'right' ? { left: true, right: false } : { left: false, right: true };
	}

	// The preview is server-rendered HTML carrying width/height as INLINE style
	// on its own wrapper, so only `!important` can stand it down. While a drag is
	// in flight the ResizableBox is the size and the preview has to follow it
	// rather than sit at the last committed dimensions. Media inside is left
	// alone: it is capped at the wrapper but never stretched to it, which is what
	// the front end does too, so the drag shows what will actually render.
	var RESIZE_FILL_CSS = '.nostalgie-resizing .nostalgie-media' +
		'{width:100%!important;height:100%!important;max-width:none!important;}';

	/* ------------------------------------------------------------------
	 * The picker modal
	 * --------------------------------------------------------------- */

	/**
	 * Two views in one modal:
	 *   posts, search/browse; clicking a card chooses the WHOLE POST.
	 *   items, one post's media; clicking tiles chooses INDIVIDUAL ITEMS.
	 * Which view the author acted in is what decides whether `post` or `id` is
	 * written, so the distinction is made by pointing at things rather than by
	 * reading a field label.
	 */
	function PickerModal( props ) {
		var accounts = ( cfg && cfg.accounts ) || [];
		var perPage = ( cfg && cfg.perPage ) || 24;

		var queryState = useState( '' );
		var query = queryState[ 0 ];
		var setQuery = queryState[ 1 ];

		// Pre-filter to the account already on the block, when it names one that
		// still exists; otherwise browse everything.
		var accountState = useState(
			props.account && accounts.indexOf( props.account ) !== -1 ? props.account : ''
		);
		var account = accountState[ 0 ];
		var setAccount = accountState[ 1 ];

		var postsState = useState( [] );
		var posts = postsState[ 0 ];
		var setPosts = postsState[ 1 ];

		var loadingState = useState( true );
		var loading = loadingState[ 0 ];
		var setLoading = loadingState[ 1 ];

		var errorState = useState( '' );
		var error = errorState[ 0 ];
		var setError = errorState[ 1 ];

		var moreState = useState( false );
		var hasMore = moreState[ 0 ];
		var setHasMore = moreState[ 1 ];

		var detailState = useState( null );
		var detail = detailState[ 0 ];
		var setDetail = detailState[ 1 ];

		var selectionState = useState( [] );
		var selection = selectionState[ 0 ];
		var setSelection = selectionState[ 1 ];

		// Search/browse. Debounced so typing doesn't fire a query per keystroke;
		// the effect re-runs on query/account change and cancels its in-flight
		// result if either changed again first.
		useEffect( function () {
			var cancelled = false;
			setLoading( true );
			setError( '' );

			var timer = window.setTimeout( function () {
				pick( { mode: 'posts', q: query, account: account, limit: perPage, offset: 0 } )
					.then( function ( data ) {
						if ( cancelled ) {
							return;
						}
						setPosts( data.posts || [] );
						setHasMore( !! data.hasMore );
						setLoading( false );
					} )
					.catch( function ( err ) {
						if ( cancelled ) {
							return;
						}
						setError( err.message );
						setLoading( false );
					} );
			}, query ? 350 : 0 );

			return function () {
				cancelled = true;
				window.clearTimeout( timer );
			};
		}, [ query, account ] );

		function loadMore() {
			setLoading( true );
			pick( { mode: 'posts', q: query, account: account, limit: perPage, offset: posts.length } )
				.then( function ( data ) {
					setPosts( posts.concat( data.posts || [] ) );
					setHasMore( !! data.hasMore );
					setLoading( false );
				} )
				.catch( function ( err ) {
					setError( err.message );
					setLoading( false );
				} );
		}

		function openPost( post ) {
			setError( '' );
			setDetail( { post: post, items: null } );
			setSelection( [] );
			pick( { mode: 'media', post: post.media_id, account: post.account } )
				.then( function ( data ) {
					setDetail( { post: data.post || post, items: data.items || [] } );
				} )
				.catch( function ( err ) {
					setError( err.message );
					setDetail( null );
				} );
		}

		function toggleItem( mediaId ) {
			var next = selection.slice();
			var at = next.indexOf( mediaId );
			if ( at === -1 ) {
				next.push( mediaId );
			} else {
				next.splice( at, 1 );
			}
			setSelection( next );
		}

		/** Whole post → `post=`, and `id=` cleared so the two never both apply. */
		function chooseWholePost( post ) {
			props.onChoose( { post: post.media_id, id: '', account: post.account } );
		}

		/** Individual items → `id=`, in click order, and `post=` cleared. */
		function chooseItems() {
			if ( ! selection.length || ! detail ) {
				return;
			}
			props.onChoose( {
				id: selection.join( ',' ),
				post: '',
				account: detail.post.account
			} );
		}

		var accountFilter = accounts.length > 1
			? el( SelectControl, {
				label: __( 'Account', 'nostalgie' ),
				value: account,
				options: [ { label: __( 'All accounts', 'nostalgie' ), value: '' } ].concat(
					accounts.map( function ( name ) {
						return { label: name, value: name };
					} )
				),
				onChange: setAccount,
				__nextHasNoMarginBottom: true
			} )
			: null;

		var errorNotice = error
			? el( Notice, { status: 'error', isDismissible: false }, error )
			: null;

		/* ---- items view ---- */
		if ( detail ) {
			var items = detail.items;

			var itemGrid = items === null
				? el( 'p', null, el( Spinner ), ' ', __( 'Loading items…', 'nostalgie' ) )
				: el(
					'div',
					{ style: styles.grid },
					items.map( function ( item, index ) {
						var chosen = selection.indexOf( item.media_id ) !== -1;
						var order = selection.indexOf( item.media_id ) + 1;
						return el(
							'button',
							{
								key: item.media_id || index,
								type: 'button',
								style: mergeStyle( styles.card, chosen ? styles.cardSelected : null ),
								'aria-pressed': chosen,
								onClick: function () {
									toggleItem( item.media_id );
								}
							},
							el( Tile, {
								thumbnail: item.thumbnail,
								icon: item.type === 'video' ? 'format-video' : 'format-image',
								badge: chosen ? String( order ) : ''
							} ),
							el(
								'span',
								{ style: styles.meta },
								el( 'span', { style: styles.date }, sprintf(
									/* translators: %d: position of a media item within its post. */
									__( 'Item %d', 'nostalgie' ),
									index + 1
								) )
							)
						);
					} )
				);

			return el(
				Modal,
				{
					title: __( 'Choose media items', 'nostalgie' ),
					onRequestClose: props.onClose,
					// `size` is Modal's documented sizing API (WP 6.3+, which the
					// plugin header already requires), a style override would
					// depend on where Modal happens to spread unknown props.
					size: 'large'
				},
				errorNotice,
				el(
					'p',
					{ style: styles.summary },
					detail.post.caption
						? detail.post.caption
						: __( '(no caption)', 'nostalgie' )
				),
				el( 'p', null, __( 'Click items to render just those, in the order you click them. To render every item in its original order, use the whole post.', 'nostalgie' ) ),
				itemGrid,
				el(
					'div',
					{ style: styles.footer },
					el( Button, {
						variant: 'tertiary',
						onClick: function () {
							setDetail( null );
							setSelection( [] );
						}
					}, __( '← Back to posts', 'nostalgie' ) ),
					el( 'span', { style: { flex: 1 } } ),
					el( Button, {
						variant: 'secondary',
						onClick: function () {
							chooseWholePost( detail.post );
						}
					}, __( 'Use whole post', 'nostalgie' ) ),
					el( Button, {
						variant: 'primary',
						disabled: ! selection.length,
						onClick: chooseItems
					}, selection.length
						? sprintf(
							/* translators: %d: number of chosen media items. */
							_n( 'Use %d item', 'Use %d items', selection.length, 'nostalgie' ),
							selection.length
						)
						: __( 'Use selected items', 'nostalgie' )
					)
				)
			);
		}

		/* ---- posts view ---- */
		var results;
		if ( loading && ! posts.length ) {
			results = el( 'p', null, el( Spinner ), ' ', __( 'Loading…', 'nostalgie' ) );
		} else if ( ! posts.length ) {
			results = el( 'p', null, query
				? __( 'No imported posts match that search.', 'nostalgie' )
				: __( 'No imported posts yet. Import an Instagram archive first (Nostalgie → Accounts).', 'nostalgie' )
			);
		} else {
			results = el(
				'div',
				{ style: styles.grid },
				posts.map( function ( post ) {
					return el(
						'div',
						{ key: post.media_id },
						el(
							'button',
							{
								type: 'button',
								style: styles.card,
								onClick: function () {
									chooseWholePost( post );
								}
							},
							el( Tile, {
								thumbnail: post.thumbnail,
								icon: post.format === 'video' ? 'format-video' : 'format-image',
								badge: postBadge( post )
							} ),
							el(
								'span',
								{ style: styles.meta },
								el( 'span', { style: styles.caption }, post.caption || __( '(no caption)', 'nostalgie' ) ),
								el( 'span', { style: styles.date }, post.date )
							)
						),
						post.media_count > 1
							? el( Button, {
								variant: 'link',
								style: { fontSize: '12px', marginTop: '2px' },
								onClick: function () {
									openPost( post );
								}
							}, __( 'Choose items…', 'nostalgie' ) )
							: null
					);
				} )
			);
		}

		return el(
			Modal,
			{
				title: __( 'Choose Nostalgie media', 'nostalgie' ),
				onRequestClose: props.onClose,
				size: 'large'
			},
			errorNotice,
			el( TextControl, {
				label: __( 'Search', 'nostalgie' ),
				placeholder: __( 'Caption text, #hashtag, or a tagged place', 'nostalgie' ),
				value: query,
				onChange: setQuery,
				__nextHasNoMarginBottom: true
			} ),
			accountFilter,
			el( 'p', { style: { color: '#757575', fontSize: '12px' } },
				__( 'Click a post to render all of its media. For a carousel, “Choose items…” lets you render only some of them.', 'nostalgie' )
			),
			results,
			hasMore
				? el(
					'div',
					{ style: styles.footer },
					el( Button, { variant: 'secondary', disabled: loading, onClick: loadMore },
						loading ? __( 'Loading…', 'nostalgie' ) : __( 'Load more', 'nostalgie' )
					)
				)
				: null
		);
	}

	/* ------------------------------------------------------------------
	 * Block
	 * --------------------------------------------------------------- */

	registerBlockType( 'nostalgie/media', {
		edit: function ( props ) {
			var attributes = props.attributes;
			var setAttributes = props.setAttributes;
			var hasTarget = !! ( attributes.id || attributes.post );
			var canPick = !! cfg;

			var pickerState = useState( false );
			var pickerOpen = pickerState[ 0 ];
			var setPickerOpen = pickerState[ 1 ];

			var draggingState = useState( false );
			var dragging = draggingState[ 0 ];
			var setDragging = draggingState[ 1 ];

			// Measured off the block wrapper when a drag starts, and used as the
			// drag's maxWidth so the box cannot be pulled past the content column.
			// re-resizable's own `bounds: 'parent'` would do the width, but it caps
			// the HEIGHT at the parent's, and the parent is this auto-height wrapper,
			// so the bottom handle could never grow at all.
			var wrapperRef = useRef( null );
			var maxWidthState = useState( 0 );
			var maxWidth = maxWidthState[ 0 ];
			var setMaxWidth = maxWidthState[ 1 ];

			// Seeded on mount as well as at drag start, so the cap is already a
			// prop when the first drag's pointer moves rather than depending on a
			// state update landing between mousedown and mousemove.
			useEffect( function () {
				if ( wrapperRef.current ) {
					setMaxWidth( wrapperRef.current.offsetWidth );
				}
			}, [] );

			// The post an `id=` selection came out of, when all of it came from one
			// post AND that post holds items the selection leaves out. Null the rest
			// of the time, which is most of the time, and nothing renders.
			var siblingsState = useState( null );
			var siblings = siblingsState[ 0 ];
			var setSiblings = siblingsState[ 1 ];

			useEffect( function () {
				// Only a partial `id=` list can be widened: `post=` already renders
				// every item, and without the picker there is no lookup to ask.
				if ( ! canPick || ! attributes.id || attributes.post ) {
					setSiblings( null );
					return undefined;
				}

				var cancelled = false;
				pick( { mode: 'owner', ids: attributes.id, account: attributes.account } )
					.then( function ( data ) {
						if ( cancelled ) {
							return;
						}
						var post = data && data.post;
						setSiblings(
							post && post.media_count > data.matched
								? { post: post, matched: data.matched }
								: null
						);
					} )
					.catch( function () {
						// A failed lookup withdraws the offer and says nothing else.
						// This is an optional shortcut, and the selection it would
						// have widened is perfectly valid on its own, so an error
						// notice here would be alarming about nothing.
						if ( ! cancelled ) {
							setSiblings( null );
						}
					} );

				return function () {
					cancelled = true;
				};
			}, [ attributes.id, attributes.post, attributes.account ] );

			function applyChoice( choice ) {
				setAttributes( choice );
				setPickerOpen( false );
			}

			var picker = pickerOpen
				? el( PickerModal, {
					account: attributes.account,
					onClose: function () {
						setPickerOpen( false );
					},
					onChoose: applyChoice
				} )
				: null;

			var chooseButton = canPick
				? el( Button, {
					variant: hasTarget ? 'secondary' : 'primary',
					onClick: function () {
						setPickerOpen( true );
					}
				}, hasTarget ? __( 'Change media', 'nostalgie' ) : __( 'Choose media', 'nostalgie' ) )
				: null;

			// What the block stores but will not render. Each says so here rather
			// than letting the preview quietly disagree with the controls.
			var conflicts = [];

			// Both attributes set at once: `id` wins in Shortcode::build. Only
			// reachable via the Advanced fields or older content.
			if ( attributes.id && attributes.post ) {
				conflicts.push( el( Notice, { key: 'reference', status: 'warning', isDismissible: false },
					__( 'Both a post reference and media item ids are set. Only the media items will render, and the post reference is ignored.', 'nostalgie' )
				) );
			}

			/**
			 * One entry in a core ToolsPanel: the ⋮ menu offers it, "Reset all"
			 * clears it, and `hasValue` is what decides whether it reads as set.
			 * Returns the control bare when ToolsPanelItem is missing, so the
			 * fallback PanelBody sections below still render every setting.
			 */
			function panelItem( key, label, hasValue, onDeselect, control, shownByDefault ) {
				if ( ! control ) {
					return null;
				}
				// Both branches are rendered from an array, so both need the key.
				if ( ! ToolsPanelItem ) {
					return cloneElement( control, { key: key } );
				}
				return el( ToolsPanelItem, {
					key: key,
					label: label,
					hasValue: hasValue,
					onDeselect: onDeselect,
					isShownByDefault: shownByDefault !== false,
					panelId: props.clientId
				}, control );
			}

			var mediaPanel = el(
				PanelBody,
				{ title: __( 'Media', 'nostalgie' ), initialOpen: true },
				conflicts,
				el( 'p', { style: styles.summary }, describeSelection( attributes ) ),
				siblings
					? el(
						'div',
						{ style: styles.offer },
						el( 'p', { style: { margin: '0 0 8px' } }, sprintf(
							/* translators: 1: number of media items the block shows now. 2: total number of items in the post they came from. */
							_n(
								'Showing %1$d of the %2$d item in this post.',
								'Showing %1$d of the %2$d items in this post.',
								siblings.post.media_count,
								'nostalgie'
							),
							siblings.matched,
							siblings.post.media_count
						) ),
						el( Button, {
							variant: 'secondary',
							onClick: function () {
								// Same swap the picker's footer button makes:
								// `post=` in, `id=` out, since the two are
								// mutually exclusive.
								setAttributes( {
									post: siblings.post.media_id,
									id: '',
									account: siblings.post.account
								} );
							}
						}, __( 'Use whole post', 'nostalgie' ) )
					)
					: null,
				el(
					'div',
					{ style: { display: 'flex', gap: '8px', marginBottom: '16px' } },
					chooseButton,
					hasTarget
						? el( Button, {
							variant: 'tertiary',
							isDestructive: true,
							onClick: function () {
								setAttributes( { id: '', post: '', account: '' } );
							}
						}, __( 'Clear', 'nostalgie' ) )
						: null
				)
			);

			/* ---- Settings: what to serve and how to lay it out ---- */

			var settingsItems = [
				panelItem(
					'layout',
					__( 'Layout', 'nostalgie' ),
					function () {
						return !! attributes.layout && attributes.layout !== 'carousel';
					},
					function () {
						setAttributes( { layout: 'carousel' } );
					},
					el( SelectControl, {
						label: __( 'Layout (multi-item)', 'nostalgie' ),
						help: __( 'How a post/multi-item stack is laid out. A single image or video always renders plain.', 'nostalgie' ),
						value: attributes.layout || 'carousel',
						options: [
							{ label: __( 'Carousel (scroll)', 'nostalgie' ), value: 'carousel' },
							{ label: __( 'Grid', 'nostalgie' ), value: 'grid' },
							{ label: __( 'None (stacked)', 'nostalgie' ), value: 'none' }
						],
						onChange: function ( value ) {
							setAttributes( { layout: value } );
						},
						__nextHasNoMarginBottom: true
					} )
				),
				panelItem(
					'size',
					__( 'Resolution', 'nostalgie' ),
					function () {
						return !! attributes.size;
					},
					function () {
						setAttributes( { size: '' } );
					},
					el( SelectControl, {
						label: __( 'Resolution', 'nostalgie' ),
						help: __( 'Which generated variant to serve. Videos always serve the original. Use Dimensions to set how large the block appears.', 'nostalgie' ),
						value: attributes.size || 'full',
						options: [
							{ label: __( 'Full', 'nostalgie' ), value: 'full' },
							{ label: __( 'Large', 'nostalgie' ), value: 'large' },
							{ label: __( 'Medium', 'nostalgie' ), value: 'medium' },
							{ label: __( 'Thumbnail', 'nostalgie' ), value: 'thumbnail' }
						],
						onChange: function ( value ) {
							// Store '' for the default so saved attrs match block.json.
							setAttributes( { size: value === 'full' ? '' : value } );
						},
						__nextHasNoMarginBottom: true
					} )
				),
				panelItem(
					'alt',
					__( 'Alt text', 'nostalgie' ),
					function () {
						return !! attributes.alt;
					},
					function () {
						setAttributes( { alt: '' } );
					},
					el( TextControl, {
						label: __( 'Alt text', 'nostalgie' ),
						help: __( 'Accessibility text for images. Leave blank to use the post caption.', 'nostalgie' ),
						value: attributes.alt,
						onChange: function ( value ) {
							setAttributes( { alt: value } );
						},
						__nextHasNoMarginBottom: true
					} )
				)
			];

			var settingsSection = hasToolsPanel
				? el( ToolsPanel, {
					label: __( 'Settings', 'nostalgie' ),
					resetAll: function () {
						setAttributes( { layout: 'carousel', size: '', alt: '' } );
					}
				}, settingsItems )
				: el(
					PanelBody,
					{ title: __( 'Layout & image options', 'nostalgie' ), initialOpen: false },
					settingsItems
				);

			/* ---- Dimensions: the core Image block's own set ---- */

			var dimensionItems = [
				panelItem(
					'aspect',
					__( 'Aspect ratio', 'nostalgie' ),
					function () {
						// A dragged-out height is a shape this control owns as much
						// as a chosen ratio is, so resetting the item has to be
						// offered for it too, and has to clear it.
						return aspectSelectValue( attributes ) !== '';
					},
					function () {
						setAttributes( { aspect: '', height: '' } );
					},
					el( SelectControl, {
						label: __( 'Aspect ratio', 'nostalgie' ),
						help: __( 'Applies to the whole block, so a multi-item post is laid out inside this ratio.', 'nostalgie' ),
						value: aspectSelectValue( attributes ),
						options: ASPECT_OPTIONS,
						onChange: function ( value ) {
							// `custom` is a report, never a choice. The option is
							// disabled, so this only catches a browser that submits
							// it anyway.
							if ( value === 'custom' ) {
								return;
							}
							// The selected entry owns the height, "Original"
							// included: an explicit height beats `aspect-ratio` in
							// CSS and fixes the shape on its own, so leaving one
							// would make this control describe a box it does not
							// produce. Same rule commitResize applies under a lock.
							setAttributes( { aspect: value, height: '' } );
						},
						__nextHasNoMarginBottom: true
					} )
				),
				panelItem(
					'width',
					__( 'Width', 'nostalgie' ),
					function () {
						return !! attributes.width;
					},
					function () {
						setAttributes( { width: '' } );
					},
					el( LengthControl, {
						label: __( 'Width', 'nostalgie' ),
						value: attributes.width,
						placeholder: __( 'Auto', 'nostalgie' ),
						onChange: function ( value ) {
							setAttributes( { width: value } );
						}
					} )
				),
				panelItem(
					'height',
					__( 'Height', 'nostalgie' ),
					function () {
						return !! attributes.height;
					},
					function () {
						setAttributes( { height: '' } );
					},
					el( LengthControl, {
						label: __( 'Height', 'nostalgie' ),
						value: attributes.height,
						placeholder: __( 'Auto', 'nostalgie' ),
						onChange: function ( value ) {
							setAttributes( { height: value } );
						}
					} )
				),
				// Scale only means anything once a height or an aspect ratio has given
				// the media a box to fill, so it is hidden behind the panel's ⋮ menu
				// until then. NEVER make this a conditional render: a ToolsPanelItem
				// that mounts and unmounts churns the panel's shared menu state, which
				// re-renders every sibling item and can fire their onDeselect, wiping
				// the very attribute the condition reads. Core's DimensionsTool always
				// renders its full set for the same reason.
				panelItem(
					'scale',
					__( 'Scale', 'nostalgie' ),
					function () {
						return !! attributes.scale;
					},
					function () {
						setAttributes( { scale: '' } );
					},
					el( SelectControl, {
						label: __( 'Scale', 'nostalgie' ),
						help: __( 'How each item fills the box set above. Cover crops to fill it; Contain fits the whole item inside, letterboxed; Fill stretches it. None and Scale down leave the item at its own size, the latter shrinking it if it overflows.', 'nostalgie' ),
						value: attributes.scale || 'cover',
						options: [
							{ label: __( 'Cover', 'nostalgie' ), value: 'cover' },
							{ label: __( 'Contain', 'nostalgie' ), value: 'contain' },
							{ label: __( 'Fill', 'nostalgie' ), value: 'fill' },
							{ label: __( 'None', 'nostalgie' ), value: 'none' },
							{ label: __( 'Scale down', 'nostalgie' ), value: 'scale-down' }
						],
						onChange: function ( value ) {
							// Store '' for the default so saved attrs match block.json.
							setAttributes( { scale: value === 'cover' ? '' : value } );
						},
						__nextHasNoMarginBottom: true
					} ),
					!! ( attributes.height || attributes.aspect )
				)
			];

			var videoPanel = el(
				PanelBody,
				{ title: __( 'Video playback', 'nostalgie' ), initialOpen: false },
				el( ToggleControl, {
					label: __( 'Autoplay (muted)', 'nostalgie' ),
					help: __( 'Start playing on load. Browsers only allow this while muted, so it forces muted on. Applies to videos only.', 'nostalgie' ),
					checked: !! attributes.autoplay,
					onChange: function ( value ) {
						setAttributes( { autoplay: value } );
					}
				} ),
				el( ToggleControl, {
					label: __( 'Muted', 'nostalgie' ),
					help: __( 'Start with sound off. Always on when autoplay is enabled.', 'nostalgie' ),
					checked: !! attributes.muted || !! attributes.autoplay,
					disabled: !! attributes.autoplay,
					onChange: function ( value ) {
						setAttributes( { muted: value } );
					}
				} ),
				el( ToggleControl, {
					label: __( 'Loop', 'nostalgie' ),
					help: __( 'Restart the video when it ends.', 'nostalgie' ),
					checked: !! attributes.loop,
					onChange: function ( value ) {
						setAttributes( { loop: value } );
					}
				} ),
				el( ToggleControl, {
					label: __( 'Show controls', 'nostalgie' ),
					help: __( 'Show the native playback controls. Turn off only with autoplay, or there is no way to start the video.', 'nostalgie' ),
					checked: attributes.controls !== false,
					onChange: function ( value ) {
						setAttributes( { controls: value } );
					}
				} )
			);

			/* ---- Advanced: the raw ids ---- */

			var referenceFields = [
				el( 'p', { key: 'note', style: { fontSize: '12px', color: '#757575' } },
					__( 'These are the stable Instagram ids the block stores, normally filled in for you by “Choose media”. Set one or the other: media item ids take precedence over a post reference.', 'nostalgie' )
				),
				el( TextControl, {
					key: 'post',
					label: __( 'Whole post', 'nostalgie' ),
					help: __( 'One post id. Renders every media item of that post/carousel, in its original order. This is the post= attribute.', 'nostalgie' ),
					value: attributes.post,
					onChange: function ( value ) {
						setAttributes( { post: value } );
					}
				} ),
				el( TextControl, {
					key: 'id',
					label: __( 'Individual media items', 'nostalgie' ),
					help: __( 'One or more media item ids, comma separated, rendered in the order given. This is the id= attribute, and it overrides the post above.', 'nostalgie' ),
					value: attributes.id,
					onChange: function ( value ) {
						setAttributes( { id: value } );
					}
				} ),
				el( TextControl, {
					key: 'account',
					label: __( 'Account', 'nostalgie' ),
					help: __( 'Optional. Only needed to disambiguate a reference when several accounts are imported.', 'nostalgie' ),
					value: attributes.account,
					onChange: function ( value ) {
						setAttributes( { account: value } );
					}
				} )
			];

			// The raw ids belong in the editor's Advanced accordion, beside HTML
			// anchor and CSS classes, EXCEPT when the picker is unavailable: they
			// are then the only way to address media at all, and Advanced is the
			// one place an author would not think to look for the primary control.
			var advancedSection = canPick
				? el( InspectorControls, { group: 'advanced' }, referenceFields )
				: el(
					PanelBody,
					{ title: __( 'Manual references', 'nostalgie' ), initialOpen: true },
					referenceFields
				);

			var controls = el(
				Fragment,
				null,
				el(
					InspectorControls,
					null,
					mediaPanel,
					settingsSection,
					// Without ToolsPanel there is no grouped Dimensions panel to
					// fill, so the same controls ride along here instead.
					hasToolsPanel
						? null
						: el(
							PanelBody,
							{ title: __( 'Dimensions', 'nostalgie' ), initialOpen: false },
							dimensionItems
						),
					videoPanel,
					canPick ? null : advancedSection
				),
				hasToolsPanel
					? el(
						InspectorControls,
						{
							group: 'dimensions',
							// "Reset all" on core's Dimensions panel clears every
							// value this block put there, including a Scale whose
							// control is not currently rendered.
							resetAllFilter: function ( attrs ) {
								return Object.assign( {}, attrs, {
									aspect: '',
									width: '',
									height: '',
									scale: ''
								} );
							}
						},
						dimensionItems
					)
					: null,
				canPick ? advancedSection : null
			);

			var toolbar = canPick
				? el(
					BlockControls,
					null,
					el(
						ToolbarGroup,
						null,
						el( ToolbarButton, {
							icon: 'format-gallery',
							label: hasTarget ? __( 'Change media', 'nostalgie' ) : __( 'Choose media', 'nostalgie' ),
							onClick: function () {
								setPickerOpen( true );
							}
						} )
					)
				)
				: null;

			var preview = hasTarget
				? el( ServerSideRender, {
					block: 'nostalgie/media',
					attributes: attributes
				} )
				: el(
					Placeholder,
					{
						icon: 'format-gallery',
						label: __( 'Nostalgie Media', 'nostalgie' ),
						instructions: canPick
							? __( 'Show a post from your imported Instagram archive: the whole post, or just some of its media.', 'nostalgie' )
							: __( 'Enter a post reference or media item ids in the block settings.', 'nostalgie' )
					},
					chooseButton
				);

			// A drag SCALES the block; it never reshapes it. The lock is therefore
			// always on, exactly as the core Image block passes it: a chosen
			// `aspect` supplies the number outright, and `true` makes re-resizable
			// take the ratio from the box it measures at drag start, which is the
			// media's own ratio or whatever an explicit height has made of it.
			// Unlocking it would let the two axes wander apart into a shape no
			// control here could name.
			var ratio = aspectRatio( attributes.aspect );
			var sides = sideHandles( attributes.align );
			var resizable = hasTarget && props.isSelected && !! ResizableBox;

			/**
			 * Turn a finished drag into attributes: a width, and never a height.
			 * Both handles move both axes under the lock, so both commit the same
			 * thing, and a width alone is what keeps the shape responsive.
			 */
			function commitResize( elt ) {
				var next = {
					width: commitWidth(
						elt.offsetWidth,
						attributes.width,
						wrapperRef.current ? wrapperRef.current.offsetWidth : 0
					)
				};

				if ( attributes.height ) {
					// A height cannot survive the drag: paired with the dragged
					// width it pins the box to two lengths that track nothing, and
					// it beats `aspect-ratio` in CSS, so it would also override any
					// ratio. The shape the author just dragged is kept by storing it
					// as the ratio it is, which is how the core Image block ends a
					// drag too: width plus aspect-ratio, height auto.
					next.height = '';
					if ( ! ratio ) {
						next.aspect = boxAspect( elt );
					}
				}

				setAttributes( next );
			}

			if ( resizable ) {
				preview = el(
					ResizableBox,
					{
						size: {
							width: attributes.width || 'auto',
							// Never seeded from `height`: the preview inside already
							// carries it, and re-resizable reads the box's real
							// offsetHeight at drag start anyway, which is what the
							// lock is taken from.
							height: 'auto'
						},
						minWidth: MIN_RESIZE,
						minHeight: MIN_RESIZE,
						// maxWidth bounds the height too under a lock: re-resizable
						// derives each axis from the other, so a bottom-handle drag
						// stops where the width would have.
						maxWidth: maxWidth || undefined,
						lockAspectRatio: ratio || true,
						// A centred block grows from both edges at once, so the
						// pointer covers half the distance the box does. Core's
						// Image block makes the same correction.
						resizeRatio: sides.left && sides.right ? 2 : 1,
						enable: {
							top: false,
							right: sides.right,
							bottom: true,
							left: sides.left,
							topRight: false,
							bottomRight: false,
							bottomLeft: false,
							topLeft: false
						},
						showHandle: true,
						__experimentalShowTooltip: true,
						onResizeStart: function () {
							setMaxWidth( wrapperRef.current ? wrapperRef.current.offsetWidth : 0 );
							setDragging( true );
							// Without this the drag reads as a block/text selection
							// gesture and the editor fights the pointer.
							if ( typeof props.toggleSelection === 'function' ) {
								props.toggleSelection( false );
							}
						},
						onResizeStop: function ( event, direction, elt ) {
							setDragging( false );
							if ( typeof props.toggleSelection === 'function' ) {
								props.toggleSelection( true );
							}
							commitResize( elt );
						}
					},
					preview
				);
			}

			var blockProps = useBlockProps( {
				ref: wrapperRef,
				className: dragging ? 'nostalgie-resizing' : undefined
			} );

			return el(
				Fragment,
				null,
				toolbar,
				controls,
				picker,
				resizable ? el( 'style', null, RESIZE_FILL_CSS ) : null,
				el( 'div', blockProps, preview )
			);
		},

		// Dynamic block: rendered server-side (see file header). Save no markup.
		save: function () {
			return null;
		}
	} );
} )( window.wp );
