<?php
namespace Nostalgie;

/**
 * Imported media is denied on disk (MediaGuard), so every stock admin
 * surface that renders a raw uploads URL shows broken. These filters route
 * each through the gated endpoint instead, and add the Library's
 * Nostalgie-only/Exclude filter.
 *
 * PRE: admin-only — the front end and REST already mint signed URLs.
 *
 * PRE: display fields only. Never rewrite a URL that "Insert into post"
 * bakes into content, since a time-limited URL frozen there later 403s.
 */
class MediaLibrary {

	/** admin-ajax action: copy an imported item into the standard media library. */
	const COPY_ACTION = 'nostalgie_copy_to_library';

	/**
	 * Imported media is denied on disk, so WordPress's raw src 403s;
	 * substitutes the gated URL.
	 *
	 * PRE: display use only. Never touches wp_prepare_attachment_for_js's
	 * insert URLs — those get baked into post content, where a frozen
	 * time-limited URL later 403s.
	 */
	public static function filter_image_src( $image, $attachment_id, $size ) {
		$aid = (int) $attachment_id;
		if ( ! self::is_nostalgie_media( $aid ) || ! MediaVisibility::may_view_attachment( $aid ) ) {
			return $image;
		}
		// WP hands us false or an icon for video. Synthesize from the poster.
		if ( VideoThumb::is_video( $aid ) ) {
			if ( ! VideoThumb::has_poster( $aid ) ) {
				return $image;
			}
			$url = Shortcode::media_url( $aid, VideoThumb::SIZE );
			if ( $url === '' ) {
				return $image;
			}
			$meta = wp_get_attachment_metadata( $aid );
			$p    = $meta['sizes'][ VideoThumb::SIZE ] ?? [];
			return [ $url, (int) ( $p['width'] ?? 0 ), (int) ( $p['height'] ?? 0 ), true ];
		}
		if ( ! is_array( $image ) ) {
			return $image;
		}
		// Only a named size maps to a variant.
		$url = Shortcode::media_url( $aid, is_string( $size ) ? $size : null );
		if ( $url !== '' ) {
			$image[0] = $url;
		}
		return $image;
	}

	/**
	 * PRE: core's own player can't be reused — it MIME-sniffs the URL's
	 * trailing extension, which a signed `?t=<token>` URL never carries, so
	 * the type is read from the attachment instead.
	 */
	public static function filter_video_shortcode( $override, $attr, $content, $instance ) {
		if ( $override !== '' ) {
			return $override;
		}
		$aid = (int) get_the_ID();
		if ( ! self::is_nostalgie_media( $aid ) || ! VideoThumb::is_video( $aid )
			|| ! MediaVisibility::may_view_attachment( $aid ) ) {
			return $override;
		}
		$gated = Shortcode::media_url( $aid );
		if ( $gated === '' ) {
			return $override;
		}

		// Core's shrink-to-640 rule for is_admin().
		$width  = ! empty( $attr['width'] ) ? absint( $attr['width'] ) : 640;
		$height = ! empty( $attr['height'] ) ? absint( $attr['height'] ) : 360;
		if ( $width > 640 ) {
			$height = $height ? (int) round( ( $height * 640 ) / $width ) : 0;
			$width  = 640;
		}

		$html_attr = [
			'class'    => 'wp-video-shortcode',
			'id'       => sprintf( 'video-%d-%d', $aid, $instance ),
			'width'    => $width,
			'height'   => $height,
			'poster'   => ! empty( $attr['poster'] ) ? esc_url( $attr['poster'] ) : '',
			'preload'  => 'metadata',
			'controls' => 'controls',
		];
		$attr_strings = [];
		foreach ( $html_attr as $name => $value ) {
			if ( $value === '' || $value === 0 ) {
				continue;
			}
			$attr_strings[] = sprintf( '%s="%s"', esc_attr( $name ), esc_attr( $value ) );
		}

		$type = (string) get_post_mime_type( $aid );
		$html = sprintf( '<video %s>', implode( ' ', $attr_strings ) );
		$html .= sprintf( '<source type="%s" src="%s" />', esc_attr( $type ), esc_url( $gated ) );
		$html .= wp_mediaelement_fallback( $gated );
		$html .= '</video>';

		if ( did_action( 'init' ) ) {
			wp_enqueue_style( 'wp-mediaelement' );
			wp_enqueue_script( 'wp-mediaelement' );
		}

		return sprintf( '<div style="width: %dpx;" class="wp-video">%s</div>', $width, $html );
	}

	/**
	 * PRE: rewrite DISPLAY fields only (image, thumb, sizes, icon). Leave
	 * $response['url'] alone: it is the "Insert into post" value, and a signed
	 * URL frozen into content later 403s.
	 */
	public static function filter_prepare_for_js( $response, $attachment, $meta ) {
		$aid = (int) ( is_object( $attachment ) ? ( $attachment->ID ?? 0 ) : 0 );
		if ( ! is_array( $response ) || ! self::is_nostalgie_media( $aid ) ) {
			return $response;
		}

		// The attachment page 404s and the file URL 403s, so blank data.link and
		// let the template's `if ( data.link )` guard drop it.
		$response['link'] = '';

		// Marks the model for media-modal.js, which suppresses the "File URL"
		// row: data.url is the denied raw uploads path, so offering it to be
		// copied hands out a link that 403s.
		$response['nostalgieMedia'] = true;

		// Mint nothing for an account this user may not browse: a direct fetch
		// by id (get-attachment, Replace, an existing featured image) reaches
		// this hook without going through the query filters. Core's raw URL is
		// left in place and 403s, the correct failure here.
		if ( ! MediaVisibility::may_view_attachment( $aid ) ) {
			return $response;
		}

		// Viewable imported media can be copied into the standard library
		// (media-modal.js's Copy to Media Library button). Set only past the
		// may-view gate, so an item this user cannot see offers no copy.
		$response['nostalgieCopyable'] = true;

		$type = $response['type'] ?? '';

		// Carry gated display URLs in custom fields rather than gating
		// data.sizes[].url, which is the value "Insert into post" bakes into
		// content. media-modal.js swaps the
		// rendered <img> to them, leaving the (raw) insert URLs untouched.
		if ( $type === 'image' ) {
			$thumb = Shortcode::media_url( $aid, 'medium' );
			$large = Shortcode::media_url( $aid, 'large' );
			$full  = Shortcode::media_url( $aid );
			if ( $thumb !== '' ) {
				$response['nostalgieThumb'] = $thumb;
			}
			if ( $large !== '' ) {
				$response['nostalgieLarge'] = $large;
			}
			// The original file (no size), for the Media Library Download link.
			// Named separately from the rendered <img>'s `large`: the link hands
			// back the archive's copy of record, not the on-screen rendition.
			if ( $full !== '' ) {
				$response['nostalgieFull'] = $full;
			}
			return $response;
		}

		if ( $type !== 'video' ) {
			return $response;
		}

		// The modal renders <source src="{{ data.url }}">, which is the denied raw
		// .mp4. data.url must stay raw (it is the insert value), so the playable
		// URL rides a custom field and admin.js swaps the player to it.
		$player = Shortcode::media_url( $aid );
		if ( $player !== '' ) {
			$response['nostalgiePlayer'] = $player;
		}

		if ( ! VideoThumb::has_poster( $aid ) ) {
			return $response;
		}
		$url = Shortcode::media_url( $aid, VideoThumb::SIZE );
		if ( $url === '' ) {
			return $response;
		}
		$p           = wp_get_attachment_metadata( $aid )['sizes'][ VideoThumb::SIZE ] ?? [];
		$w           = (int) ( $p['width'] ?? 0 );
		$h           = (int) ( $p['height'] ?? 0 );
		$img         = [ 'src' => $url, 'width' => $w, 'height' => $h, 'orientation' => $h > $w ? 'portrait' : 'landscape' ];

		// The grid renders data.image.src only when it differs from data.icon, so
		// icon must stay the generic video SVG.
		$response['image'] = $img;
		$response['thumb'] = $img;

		// Drop data.sizes: core copies in $meta['sizes']['full'] (raw, 403s),
		// and the two-column template would render it as a standalone <img>
		// beside the player, showing the poster twice. The grid already uses
		// data.image.src and the player its poster attr, so no entry is needed.
		unset( $response['sizes'] );
		return $response;
	}

	/**
	 * Enqueues only where imports could still be shown; withholding them from
	 * a picker is filter_grid_query's job, not a missing script here.
	 *
	 * PRE: both depend on `media-views`, so they load after the views they
	 * patch.
	 */
	public static function enqueue_media_assets( string $hook ): void {
		// An editor still renders imported media the query filter cannot reach: an
		// already-attached one arrives through get-attachment (a direct fetch by
		// id), not query-attachments, so a "Replace" flow or an existing featured
		// image still shows it in the details sidebar.
		if ( ! in_array( $hook, [ 'upload.php', 'post.php', 'post-new.php' ], true ) ) {
			return;
		}

		// List view does not load media-views, so the modal script below never
		// runs here. This small script makes an imported row's thumbnail and
		// title open the details modal, which core leaves unlinked because
		// edit_post is denied. Default mode is grid, so only an explicit list.
		if ( $hook === 'upload.php' ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display mode only, changes no state
			$requested_mode = isset( $_GET['mode'] ) ? sanitize_key( wp_unslash( $_GET['mode'] ) ) : '';
			$mode           = $requested_mode !== '' ? $requested_mode : (string) get_user_option( 'media_library_mode' );
			if ( $mode === 'list' ) {
				wp_enqueue_script(
					'nostalgie-media-list',
					NOSTALGIE_URL . 'assets/media-list.js',
					[ 'jquery' ],
					NOSTALGIE_VERSION,
					true
				);
			}
		}

		if ( ! wp_script_is( 'media-views', 'registered' ) && ! wp_script_is( 'media-views', 'enqueued' ) ) {
			return;
		}

		$deps = [ 'media-views', 'jquery' ];
		// The Copy to Media Library button opens core's bundled jQuery UI dialog
		// to ask for a name. Loaded in the Media Library only, where the button
		// shows, and named as a dependency so it is present before the click.
		if ( $hook === 'upload.php' ) {
			$deps[] = 'jquery-ui-dialog';
			wp_enqueue_style( 'wp-jquery-ui-dialog' );
		}
		wp_enqueue_script(
			'nostalgie-media-modal',
			NOSTALGIE_URL . 'assets/media-modal.js',
			$deps,
			NOSTALGIE_VERSION,
			true
		);
		// The image Download link's label, and the flag scoping it to the Media
		// Library. `allowDownload` is false in the post editors, so the link is
		// absent from the block editor's media modal. The swap and URL-suppression
		// behavior still runs there. The link serves the original file, so its
		// label mirrors core's own "Download file". `copied` is the Copy block
		// button's confirmation. Its resting label is server-rendered with the
		// field, so the JS only needs the one it swaps in.
		//
		// The Copy to Media Library button (`allowLibraryCopy`, Media Library
		// only) posts to COPY_ACTION with `copyNonce`. It asks for a name in a
		// jQuery UI dialog (`copyPrompt` prompt, `copyAction` button, `copy`
		// title) before the copy. The server keeps the extension, so the dialog
		// governs the base name only.
		wp_localize_script( 'nostalgie-media-modal', 'nostalgieMediaModal', [
			'download'         => __( 'Download file', 'nostalgie' ),
			'copied'           => __( 'Copied!', 'nostalgie' ),
			'allowDownload'    => $hook === 'upload.php',
			'allowLibraryCopy' => $hook === 'upload.php',
			'ajaxUrl'          => admin_url( 'admin-ajax.php' ),
			'copyNonce'        => wp_create_nonce( self::COPY_ACTION ),
			'copy'             => __( 'Copy to Media Library', 'nostalgie' ),
			'copyPrompt'       => __( 'Name for the copy', 'nostalgie' ),
			/* translators: %s is the original file's base name (no extension). */
			'copyNameFormat'   => __( '%s - Copy', 'nostalgie' ),
			'copyAction'       => __( 'Copy', 'nostalgie' ),
			'copying'          => __( 'Copying…', 'nostalgie' ),
			'copyFailed'       => __( 'Could not copy to the media library.', 'nostalgie' ),
		] );

		// Grid view only. The list view's dropdown is pure PHP.
		if ( $hook !== 'upload.php' ) {
			return;
		}
		wp_enqueue_script(
			'nostalgie-media-filter',
			NOSTALGIE_URL . 'assets/media-filter.js',
			[ 'media-views' ],
			NOSTALGIE_VERSION,
			true
		);
		// Folded into core's own flat <select>: one entry per browsable
		// account (labelled @handle), kinds indented under it by the JS since
		// core's entries leave no optgroup to join. The account entry is
		// itself selectable (all of that account's media), so unlike the list
		// view's <optgroup> it needs no separate "All media" row.
		wp_localize_script( 'nostalgie-media-filter', 'nostalgieMediaFilter', [
			'kinds'    => self::kinds(),
			'accounts' => MediaVisibility::browsable_account_names(),
		] );
	}

	/**
	 * In menu order. `image`/`video` ask about the FILE; `carousel`/`story`
	 * ask about the POST (`_nostalgie_format`) and deliberately overlap the
	 * file kinds rather than partition them. `archived` is the only way to
	 * reach archived media at all.
	 *
	 * Adding a POST-shaped kind: extend this array plus a matching
	 * `nostalgie_posts.format` value. A FILE-shaped kind also needs a
	 * `mime_type_for` case.
	 *
	 * @return array<string,string> filter value => menu label
	 */
	public static function kinds(): array {
		return [
			'image'    => __( 'Images', 'nostalgie' ),
			'video'    => __( 'Videos', 'nostalgie' ),
			'carousel' => __( 'Carousels', 'nostalgie' ),
			'story'    => __( 'Stories', 'nostalgie' ),
			'archived' => __( 'Archived posts', 'nostalgie' ),
		];
	}

	/**
	 * POST: '' when the mode doesn't narrow by file type. Kept out of the meta
	 * query deliberately: core already indexes `post_mime_type`. Pure, so
	 * tests drive it.
	 */
	public static function mime_type_for( string $mode ): string {
		return in_array( $mode, [ 'image', 'video' ], true ) ? $mode : '';
	}

	/**
	 * Keyed on the `_nostalgie` marker plus `_nostalgie_format` /
	 * `_nostalgie_archived` attachment meta, since no attachment query can
	 * reach the post row those live on. No state but `archived` includes
	 * archived media. DM photos carry the marker but no format, so they
	 * answer to `only` and the file-shaped kinds, never `carousel`/`story`.
	 *
	 * @return array<int,array<string,string>> meta_query clauses (mergeable)
	 */
	private static function media_meta_query( string $mode ): array {
		if ( $mode === 'exclude' ) {
			return [ [ 'key' => '_nostalgie', 'compare' => 'NOT EXISTS' ] ];
		}

		$clauses = [ [ 'key' => '_nostalgie', 'compare' => 'EXISTS' ] ];

		if ( $mode === 'archived' ) {
			$clauses[] = [ 'key' => '_nostalgie_archived', 'compare' => 'EXISTS' ];
			return $clauses;
		}

		$clauses[] = [ 'key' => '_nostalgie_archived', 'compare' => 'NOT EXISTS' ];
		if ( $mode !== 'only' && self::mime_type_for( $mode ) === '' ) {
			$clauses[] = [ 'key' => '_nostalgie_format', 'value' => $mode, 'compare' => '=' ];
		}
		return $clauses;
	}

	/**
	 * What the current user's media tier (`MediaVisibility`) adds on top of
	 * the mode's own scoping. `exclude` is left alone: it asks for everything
	 * that is NOT imported media.
	 *
	 * Deny is `post__in => [0]`, not an empty `IN` (a meta_query syntax
	 * error) and not a fallback to `exclude` (which would answer a request
	 * for imported media with the whole rest of the library).
	 *
	 * PRE: `$account` narrows, never authorizes — intersected with the
	 * tier's set, so naming an account the user may not browse denies rather
	 * than reaching it.
	 *
	 * @return array{0:array<int,array<string,mixed>>,1:bool} [meta clauses, deny]
	 */
	private static function account_scope( string $mode, string $account = '' ): array {
		if ( $mode === 'exclude' ) {
			return [ [], false ];
		}

		$scope = MediaVisibility::browsable_accounts();

		if ( $account !== '' ) {
			if ( $scope !== null && ! in_array( $account, $scope, true ) ) {
				return [ [], true ];
			}
			$scope = [ $account ];
		}

		if ( $scope === null ) {
			return [ [], false ];
		}
		if ( $scope === [] ) {
			return [ [], true ];
		}

		return [
			[ [ 'key' => MediaVisibility::META_ACCOUNT, 'value' => $scope, 'compare' => 'IN' ] ],
			false,
		];
	}

	/**
	 * POST: 'exclude' for anything unrecognized, otherwise 'only' or one of
	 * kinds() — withholding imports is the default, since a picker offering
	 * them freezes a raw uploads URL that MediaGuard denies. Pure, so the
	 * default is testable without WordPress.
	 */
	public static function filter_mode( $raw ): string {
		if ( ! is_string( $raw ) ) {
			return 'exclude';
		}
		$value = strtolower( trim( self::split_value( $raw )[0] ) );
		if ( $value === 'only' || isset( self::kinds()[ $value ] ) ) {
			return $value;
		}
		return 'exclude';
	}

	/**
	 * POST: '' when the value names no account. `:` is the separator (an
	 * Instagram username is letters/digits/periods/underscores, never `:`),
	 * splitting only on the first occurrence. Returns the raw name
	 * unvalidated — whether the user may browse it is account_scope()'s
	 * question.
	 *
	 * Pure, so tests drive it without WordPress.
	 */
	public static function filter_account( $raw ): string {
		if ( ! is_string( $raw ) ) {
			return '';
		}
		// An unrecognized mode carries no account: it resolves to `exclude`,
		// which is a request for everything that is NOT imported media, and an
		// account would silently narrow that.
		if ( self::filter_mode( $raw ) === 'exclude' ) {
			return '';
		}
		return trim( self::split_value( $raw )[1] );
	}

	/** The request value naming one mode, optionally for one account. Pure. */
	public static function filter_value( string $mode, string $account = '' ): string {
		return $account === '' ? $mode : $mode . ':' . $account;
	}

	/**
	 * Split a request value into [ mode, account ], account '' when absent.
	 *
	 * @return array{0:string,1:string}
	 */
	private static function split_value( string $raw ): array {
		$at = strpos( $raw, ':' );
		return $at === false
			? [ $raw, '' ]
			: [ substr( $raw, 0, $at ), substr( $raw, $at + 1 ) ];
	}

	/**
	 * PRE: called only in a nostalgie Library mode with a non-empty term. POST:
	 * attachment ids of the posts the shared PostSearch engine ranks for the
	 * term, in that order (then carousel order within a post), so the Library
	 * search matches caption/hashtag/place/description like the block picker
	 * rather than core's title/caption LIKE. `[ 0 ]` (no match), never `[]`,
	 * which WordPress would read as "no `post__in` filter". Same admin posture as
	 * the picker: place legs on, no location suppressor.
	 *
	 * @return array<int,int>
	 */
	private static function search_attachment_ids( string $account, string $term ): array {
		$post_ids = PostSearch::ranked_ids(
			$term,
			$account,
			current_user_can( 'edit_others_posts' ),
			MediaVisibility::browsable_accounts(),
			true,
			false
		);
		$ids = self::attachment_ids_for_posts( $post_ids );
		return $ids === [] ? [ 0 ] : $ids;
	}

	/**
	 * POST: attachment ids for the given posts, ordered by the posts' order then
	 * carousel `sort_order`. DM photos carry no `post_media` row, so a term never
	 * reaches them (they have no caption/hashtag/place to match anyway).
	 *
	 * @param  array<int,int> $post_ids ranked; order is preserved
	 * @return array<int,int>
	 */
	private static function attachment_ids_for_posts( array $post_ids ): array {
		$post_ids = array_values( array_filter( array_map( 'intval', $post_ids ) ) );
		if ( ! $post_ids ) {
			return [];
		}
		global $wpdb;
		$post_media = $wpdb->prefix . 'nostalgie_post_media';
		$in         = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached. the IN() list is array_fill()'d %d placeholders bound by prepare() (never raw values), which the sniff can neither prepare nor count
			"SELECT attachment_id FROM %i WHERE post_id IN ($in) AND attachment_id > 0 ORDER BY FIELD( post_id, $in ), sort_order, id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is array_fill()'d '%d' tokens only, never raw values
			$post_media, ...$post_ids, ...$post_ids
		) );
		return array_map( static fn( $r ) => (int) $r->attachment_id, (array) $rows );
	}

	/**
	 * List view only — the grid folds the same choice into core's own type
	 * dropdown (media-filter.js) instead, which the list can't reach (core
	 * loads no media-views there).
	 *
	 * One `<optgroup>` per browsable account (@handle), each holding "All
	 * media" plus the kinds. Account and kind ride in one value (see
	 * filter_account).
	 *
	 * POST: renders nothing when this user may browse no account.
	 */
	public static function media_filter_dropdown( $post_type ): void {
		if ( $post_type !== 'attachment' ) {
			return;
		}

		$accounts = MediaVisibility::browsable_account_names();
		if ( $accounts === [] ) {
			return;
		}

		// filter_mode() below whitelists against kinds()/'only', failing closed to
		// 'exclude' for anything else; filter_account() is validated by
		// account_scope() before it reaches a query. Neither ever echoes $raw.
		// A bookmarkable Media Library filter: changes no state, so it cannot carry a nonce.
		$raw     = isset( $_GET['nostalgie_media'] ) ? sanitize_text_field( wp_unslash( $_GET['nostalgie_media'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only media-grid filter marker; changes no state and cannot carry a nonce
		$current = self::filter_value( self::filter_mode( $raw ), self::filter_account( $raw ) );

		echo '<label class="screen-reader-text" for="nostalgie_media">'
			. esc_html__( 'Filter by Nostalgie', 'nostalgie' ) . '</label>';
		echo '<select name="nostalgie_media" id="nostalgie_media">';

		printf(
			'<option value="exclude"%s>%s</option>',
			selected( $current, 'exclude', false ),
			esc_html__( 'Exclude Nostalgie', 'nostalgie' )
		);

		$entries = [ 'only' => __( 'All media', 'nostalgie' ) ] + self::kinds();
		foreach ( $accounts as $account ) {
			printf( '<optgroup label="%s">', esc_attr( '@' . $account ) );
			foreach ( $entries as $mode => $label ) {
				$value = self::filter_value( $mode, $account );
				printf(
					'<option value="%s"%s>%s</option>',
					esc_attr( $value ),
					selected( $current, $value, false ),
					esc_html( $label )
				);
			}
			echo '</optgroup>';
		}

		echo '</select>';
	}

	/**
	 * PRE: hooked on pre_get_posts, scoped to the admin upload.php main
	 * query — never touches the front end or other admin queries.
	 */
	public static function filter_list_query( $query ): void {
		if ( ! is_admin() || ! $query->is_main_query() ) {
			return;
		}
		global $pagenow;
		if ( $pagenow !== 'upload.php' ) {
			return;
		}
		// filter_mode()/filter_account() below validate this the same way as
		// media_filter_dropdown() above; see its comment.
		// A bookmarkable Media Library filter: changes no state, so it cannot carry a nonce.
		$raw = isset( $_GET['nostalgie_media'] ) ? sanitize_text_field( wp_unslash( $_GET['nostalgie_media'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only media-grid filter marker; changes no state and cannot carry a nonce

		$mode             = self::filter_mode( $raw );
		[ $scope, $deny ] = self::account_scope( $mode, self::filter_account( $raw ) );

		$existing = (array) $query->get( 'meta_query' );
		$query->set( 'meta_query', array_merge( $existing, self::media_meta_query( $mode ), $scope ) );
		if ( $deny ) {
			$query->set( 'post__in', [ 0 ] );
		}

		// A search term routes through PostSearch (see filter_grid_query).
		$term = trim( (string) $query->get( 's' ) );
		if ( $mode !== 'exclude' && $term !== '' && ! $deny ) {
			$query->set( 'post__in', self::search_attachment_ids( self::filter_account( $raw ), $term ) );
			$query->set( 'orderby', 'post__in' );
			$query->set( 's', '' );
		}

		// Overrides whatever core read out of $_GET['post_mime_type'], which is
		// what core's own Images / Video links set: one control, one answer.
		$mime = self::mime_type_for( $mode );
		if ( $mime !== '' ) {
			$query->set( 'post_mime_type', $mime );
		}

		// Imports are stored private, which core's own status list admits only
		// for read_private_posts.
		$widened = MediaGuard::with_private_imports( [ 'post_status' => $query->get( 'post_status' ) ] );
		$query->set( 'post_status', $widened['post_status'] );
		$query->set( MediaGuard::QUERY_FLAG, true );
	}

	/**
	 * PRE: hooked on ajax_query_attachments_args, which serves the Library
	 * grid AND every media frame in wp-admin — this is what withholds
	 * imported media from an editor's picker everywhere but the Library's own
	 * dropdown, so it never asks which screen is calling.
	 *
	 * The dropdown's value rides in the raw request under
	 * query[nostalgie_media] (core intersects $args against a key allowlist
	 * in wp_ajax_query_attachments, so it's read from $_REQUEST directly).
	 */
	public static function filter_grid_query( $args ) {
		// Same validation as the two call sites above: filter_mode()/filter_account().
		// The media grid's own filter value, read from core's already-nonced query request; changes no state.
		$raw = isset( $_REQUEST['query']['nostalgie_media'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['query']['nostalgie_media'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only scope marker from the wp_ajax_query_attachments query; changes no state

		$mode             = self::filter_mode( $raw );
		[ $scope, $deny ] = self::account_scope( $mode, self::filter_account( $raw ) );

		$existing = isset( $args['meta_query'] ) && is_array( $args['meta_query'] ) ? $args['meta_query'] : [];
		$args['meta_query'] = array_merge( $existing, self::media_meta_query( $mode ), $scope ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- wp-admin media grid only, and this IS the account/type scoping this filter exists to apply; no non-meta query can express it.
		if ( $deny ) {
			$args['post__in'] = [ 0 ];
		}

		// A search term routes through PostSearch (caption/hashtag/place/
		// description, ranked) instead of core's title/caption LIKE, restricting
		// the query to the matching posts' attachments in rank order.
		$term = isset( $args['s'] ) ? trim( (string) $args['s'] ) : '';
		if ( $mode !== 'exclude' && $term !== '' && ! $deny ) {
			$args['post__in'] = self::search_attachment_ids( self::filter_account( $raw ), $term );
			$args['orderby']  = 'post__in';
			unset( $args['s'] );
		}

		// Set here rather than in the filter's client-side props (which null
		// `type` like every other prop): the server is what enforces this, and a
		// prop would only be a suggestion the request could drop.
		$mime = self::mime_type_for( $mode );
		if ( $mime !== '' ) {
			$args['post_mime_type'] = $mime;
		}
		// Imports are stored private, which core's own status list admits only
		// for read_private_posts.
		return MediaGuard::with_private_imports( $args );
	}

	/**
	 * PRE: hooked on get_sample_permalink_html (post id is the 2nd param).
	 *
	 * The attachment page 404s site-wide and the file URL 403s on disk, so
	 * the row and its View button are dead — drop the markup.
	 */
	public static function filter_sample_permalink_html( $html, $post_id = 0 ) {
		return self::is_nostalgie_media( (int) $post_id ) ? '' : $html;
	}

	/**
	 * PRE: hooked on media_row_actions (WP_Post is the 2nd param).
	 *
	 * Drops or rewrites every row action pointing at a raw, denied uploads
	 * path ("View", "Copy URL", "Download"), and adds pasteable block/
	 * shortcode copy actions.
	 */
	public static function filter_media_row_actions( $actions, $post = null ) {
		$aid = (int) ( is_object( $post ) ? ( $post->ID ?? 0 ) : 0 );
		if ( ! self::is_nostalgie_media( $aid ) ) {
			return $actions;
		}

		unset( $actions['view'] );

		// List view links the title to the Edit Media screen, gated on edit_post,
		// which MediaGuard denies for imported media, so the title is not a link
		// and there is no way in from this view. The read-only details modal is a
		// grid-view feature, so offer a View details action that deep-links to it
		// (upload.php?item=<id>, the grid router's showItem route). `mode=grid`
		// forces the grid so the route fires even for a user whose stored mode is
		// list.
		$actions = [
			'nostalgie_details' => sprintf(
				'<a href="%s">%s</a>',
				esc_url( admin_url( 'upload.php?item=' . $aid . '&mode=grid' ) ),
				esc_html__( 'View details', 'nostalgie' )
			),
		] + $actions;

		// Core's "Copy URL to clipboard" carries the raw uploads path in
		// data-clipboard-text, which 403s. Repoint it at the published post, or
		// drop it when there is nothing a visitor could open.
		if ( isset( $actions['copy'] ) ) {
			$post_url = self::public_post_url( $aid );
			$rewritten = $post_url === '' ? null : preg_replace(
				'#(data-clipboard-text=")[^"]*(")#',
				'$1' . esc_url( $post_url ) . '$2',
				(string) $actions['copy'],
				1
			);
			if ( $rewritten === null || $rewritten === $actions['copy'] ) {
				unset( $actions['copy'] );
			} else {
				$actions['copy'] = $rewritten;
			}
		}

		// Core's "Download file" points at the same raw path, which 403s.
		// Repointing the href is the whole fix for images (same-origin). A
		// stream-port video is cross-origin, where `download` is ignored and
		// the browser opens the clip instead of saving it.
		if ( isset( $actions['download'] ) ) {
			// No gated URL for an account this user may not browse. '' then drops
			// the action below, the same as for media that resolves to none.
			$url       = MediaVisibility::may_view_attachment( $aid ) ? Shortcode::media_url( $aid ) : '';
			$rewritten = $url === '' ? null : preg_replace(
				'#(href=")[^"]*(")#',
				'$1' . esc_url( $url ) . '$2',
				(string) $actions['download'],
				1
			);
			if ( $rewritten === null || $rewritten === $actions['download'] ) {
				unset( $actions['download'] );
			} else {
				// Core writes a bare `download`, and the gated URL carries no
				// filename in its path, so the browser would name the saved file
				// after the token. Give `download` the real file basename, matching
				// the attachment-details link.
				$fname = wp_basename( (string) get_attached_file( $aid ) );
				if ( $fname !== '' ) {
					$named = preg_replace(
						'#\sdownload(?=[\s>])#',
						' download="' . esc_attr( $fname ) . '"',
						$rewritten,
						1
					);
					if ( is_string( $named ) ) {
						$rewritten = $named;
					}
				}
				$actions['download'] = $rewritten;
			}
		}

		// Mirrors core's Copy URL markup so its own ClipboardJS handler
		// (bound to `.copy-attachment-url`) reuses itself — no script of ours
		// runs in list view.
		$block = self::block_markup( $aid );
		if ( $block !== '' ) {
			$actions['nostalgie_block'] = sprintf(
				'<span class="copy-to-clipboard-container">'
				. '<button type="button" class="button-link copy-attachment-url" data-clipboard-text="%s" aria-label="%s">%s</button>'
				. '<span class="success hidden" aria-hidden="true">%s</span>'
				. '</span>',
				esc_attr( $block ),
				esc_attr__( 'Copy block markup for this media to the clipboard', 'nostalgie' ),
				esc_html__( 'Copy block', 'nostalgie' ),
				esc_html__( 'Copied!', 'nostalgie' )
			);
		}

		$shortcode = self::shortcode_markup( $aid );
		if ( $shortcode !== '' ) {
			$actions['nostalgie_shortcode'] = sprintf(
				'<span class="copy-to-clipboard-container">'
				. '<button type="button" class="button-link copy-attachment-url" data-clipboard-text="%s" aria-label="%s">%s</button>'
				. '<span class="success hidden" aria-hidden="true">%s</span>'
				. '</span>',
				esc_attr( $shortcode ),
				esc_attr__( 'Copy shortcode for this media to the clipboard', 'nostalgie' ),
				esc_html__( 'Copy shortcode', 'nostalgie' ),
				esc_html__( 'Copied!', 'nostalgie' )
			);
		}

		return $actions;
	}

	/**
	 * Renders into `.attachment-compat` (two-column details view only — the
	 * picker sidebar shows neither field). Either field can be absent
	 * independently: Post URL needs a publicly reachable post, block markup
	 * needs a resolvable media row and an author.
	 *
	 * PRE: survives our own capability denial — get_compat_media_markup()
	 * computes $user_can_edit but still runs this filter, so a read-only
	 * field renders even though MediaGuard denies edit_post here.
	 */
	public static function filter_attachment_fields( $fields, $post = null ) {
		$aid = (int) ( is_object( $post ) ? ( $post->ID ?? 0 ) : 0 );
		if ( ! is_array( $fields ) || ! self::is_nostalgie_media( $aid ) ) {
			return $fields;
		}

		$added = [];

		$url = self::public_post_url( $aid );
		if ( $url !== '' ) {
			$added['nostalgie_post_url'] = [
				'label' => __( 'Post URL', 'nostalgie' ),
				'input' => 'html',
				'html'  => sprintf(
					'<input type="text" class="widefat" readonly value="%s" />',
					esc_attr( $url )
				),
				'helps' => __( 'The public page for this post. The media file itself is not reachable on its own.', 'nostalgie' ),
			];
		}

		// The input holds the value; the button copies what the input shows, so
		// the markup exists once in the DOM and still works with no JS (select,
		// copy) or in an insecure context where navigator.clipboard is absent.
		$block = self::block_markup( $aid );
		if ( $block !== '' ) {
			$added['nostalgie_block'] = [
				'label' => __( 'Block markup', 'nostalgie' ),
				'input' => 'html',
				'html'  => sprintf(
					// Inline flex rather than a stylesheet: one row on two admin
					// screens does not earn an enqueue of its own.
					'<span class="nostalgie-copy-row" style="display:flex;gap:6px;align-items:center;">'
					. '<input type="text" class="widefat code" readonly value="%s" />'
					. '<button type="button" class="button nostalgie-copy-field">%s</button>'
					. '</span>',
					esc_attr( $block ),
					esc_html_x( 'Copy', 'copy the block markup to the clipboard', 'nostalgie' )
				),
			];
		}

		// Same reference, classic-editor/shortcode form — a distinct field
		// rather than a toggle, since an author reaches for whichever syntax
		// their editor takes.
		$shortcode = self::shortcode_markup( $aid );
		if ( $shortcode !== '' ) {
			$added['nostalgie_shortcode'] = [
				'label' => __( 'Shortcode', 'nostalgie' ),
				'input' => 'html',
				'html'  => sprintf(
					'<span class="nostalgie-copy-row" style="display:flex;gap:6px;align-items:center;">'
					. '<input type="text" class="widefat code" readonly value="%s" />'
					. '<button type="button" class="button nostalgie-copy-field">%s</button>'
					. '</span>',
					esc_attr( $shortcode ),
					esc_html_x( 'Copy', 'copy the shortcode to the clipboard', 'nostalgie' )
				),
			];
		}

		if ( $added === [] ) {
			return $fields;
		}

		// Core stamps "Required fields are marked *" above the compat table
		// whenever ANY field exists, without checking whether one is required.
		// Ours never is, so suppress it unless something else on this attachment
		// genuinely is.
		$has_required = false;
		foreach ( $fields as $field ) {
			if ( is_array( $field ) && ! empty( $field['required'] ) ) {
				$has_required = true;
				break;
			}
		}
		if ( ! $has_required ) {
			add_filter( 'wp_required_field_message', [ self::class, 'suppress_required_message' ] );
		}

		return array_merge( $fields, $added );
	}

	/**
	 * PRE: removes itself on first call, so it can only affect the single
	 * get_compat_media_markup() render that armed it. Never register this
	 * permanently — the message is correct everywhere a field really is
	 * required.
	 */
	public static function suppress_required_message( $message ) {
		remove_filter( 'wp_required_field_message', [ self::class, 'suppress_required_message' ] );
		return '';
	}

	/**
	 * POST: '' unless a visitor could actually open the post — a public
	 * account, neither hidden nor archived. Handing back a link that 404s for
	 * its recipient is exactly the problem this replaces.
	 *
	 * This is the URL oEmbed discovery advertises, so pasting it into
	 * another WordPress site embeds the post.
	 */
	private static function public_post_url( int $aid ): string {
		return '';
	}

	/**
	 * Gating and attribute build are shared with shortcode_markup() via
	 * media_reference_attrs(). Serialization is core's `serialize_block()`,
	 * not a hand-built delimiter: the block is dynamic, so it has no saved
	 * markup to validate pasted content against.
	 *
	 * POST: '' when the attachment resolves to no media row or the user may
	 * not author.
	 */
	private static function block_markup( int $aid ): string {
		$attrs = self::media_reference_attrs( $aid );
		if ( $attrs === [] ) {
			return '';
		}
		return serialize_block( [
			'blockName'    => 'nostalgie/media',
			'attrs'        => $attrs,
			'innerBlocks'  => [],
			'innerHTML'    => '',
			'innerContent' => [],
		] );
	}

	/** Same gating/attrs as block_markup(); only the serialization differs. */
	private static function shortcode_markup( int $aid ): string {
		$attrs = self::media_reference_attrs( $aid );
		return $attrs === [] ? '' : self::shortcode_string( $attrs );
	}

	/**
	 * Shared gate + attribute build behind block_markup() and
	 * shortcode_markup(). Deliberately UNGATED on account visibility and post
	 * hiding: placing the reference in content is itself the decision to
	 * expose that media (implicit allow).
	 *
	 * PRE: authors only — reuses BlockPicker::can_pick().
	 *
	 * PRE: this account's media only — may_view_attachment() gates on the
	 * media TIER, not the account's publishing decisions.
	 *
	 * @return array<string,string>
	 */
	private static function media_reference_attrs( int $aid ): array {
		if ( ! BlockPicker::can_pick() || ! MediaVisibility::may_view_attachment( $aid ) ) {
			return [];
		}
		return self::block_attrs( self::media_ref_row( $aid ) );
	}

	/**
	 * Same key order block_attrs() returns (id, then account when present).
	 * Pure, so tests drive it without WordPress.
	 *
	 * PRE: `id`/`account` never carry `"` or `[`/`]` — `id` is an IG fbid,
	 * `account` an Instagram username; neither alphabet admits those
	 * characters, so no escaping is applied.
	 */
	public static function shortcode_string( array $attrs ): string {
		if ( ! isset( $attrs['id'] ) || $attrs['id'] === '' ) {
			return '';
		}
		$parts = [ sprintf( 'id="%s"', $attrs['id'] ) ];
		if ( isset( $attrs['account'] ) && $attrs['account'] !== '' ) {
			$parts[] = sprintf( 'account="%s"', $attrs['account'] );
		}
		return '[nostalgie ' . implode( ' ', $parts ) . ']';
	}

	/**
	 * `id` (this one item), never `post` (its whole carousel) — reaching for
	 * a carousel is what the block's own picker is for.
	 *
	 * The value is the STABLE media id (the uri basename), never the local
	 * attachment id, which is reassigned on every clear + reimport. `account`
	 * is an optional extra constraint, carried when known.
	 *
	 * Pure, so tests drive it without WordPress.
	 *
	 * @param array{uri?:string,account?:string} $row
	 * @return array<string,string> block attributes, empty when nothing resolves
	 */
	public static function block_attrs( array $row ): array {
		$id = (string) pathinfo( (string) ( $row['uri'] ?? '' ), PATHINFO_FILENAME );
		if ( $id === '' ) {
			return [];
		}

		$attrs   = [ 'id' => $id ];
		$account = trim( (string) ( $row['account'] ?? '' ) );
		if ( $account !== '' ) {
			$attrs['account'] = $account;
		}
		return $attrs;
	}

	/**
	 * Its own uri (carries the stable id) and the account owning the post it
	 * belongs to.
	 *
	 * @return array<string,string> empty when the attachment is in no post
	 */
	private static function media_ref_row( int $aid ): array {
		global $wpdb;
		$post_media_table = $wpdb->prefix . 'nostalgie_post_media';
		$posts_table      = $wpdb->prefix . 'nostalgie_posts';
		$row              = $wpdb->get_row( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			'SELECT m.uri, p.account
			   FROM %i m
			   JOIN %i p ON p.id = m.post_id
			  WHERE m.attachment_id = %d
			  LIMIT 1',
			$post_media_table,
			$posts_table,
			$aid
		), ARRAY_A );

		return is_array( $row ) ? $row : [];
	}

	/**
	 * admin-ajax handler behind the Copy to Media Library button: duplicate an
	 * imported item into the standard uploads tree as a fresh attachment with NO
	 * `_nostalgie` marker, so it escapes every gate (MediaGuard's edit_post deny,
	 * the display-URL rewrites, the uploads/nostalgie/ .htaccess) and behaves as
	 * ordinary library media. The imported original is left untouched, so the
	 * feed, shortcode and block that render it through its gated URL keep working.
	 *
	 * PRE: mutating and privileged, so nonce AND `upload_files` are checked before
	 * anything is written. `filename` names the base only. The extension is taken
	 * from the source so the copy's type cannot be changed from the dialog.
	 */
	public static function ajax_copy_to_library(): void {
		if ( ! check_ajax_referer( self::COPY_ACTION, 'nonce', false ) ) {
			wp_send_json_error( [ 'message' => __( 'Your session expired. Reload the page and try again.', 'nostalgie' ) ], 403 );
		}
		if ( ! current_user_can( 'upload_files' ) ) {
			wp_send_json_error( [ 'message' => __( 'You are not allowed to add files to the media library.', 'nostalgie' ) ], 403 );
		}

		$aid = isset( $_POST['attachment_id'] ) ? absint( wp_unslash( $_POST['attachment_id'] ) ) : 0;
		if ( $aid <= 0 || ! self::is_nostalgie_media( $aid ) ) {
			wp_send_json_error( [ 'message' => __( 'That item is not imported media.', 'nostalgie' ) ], 400 );
		}
		if ( ! MediaVisibility::may_view_attachment( $aid ) ) {
			wp_send_json_error( [ 'message' => __( 'You are not allowed to access that item.', 'nostalgie' ) ], 403 );
		}

		$requested = isset( $_POST['filename'] ) ? sanitize_file_name( wp_unslash( $_POST['filename'] ) ) : '';
		$new_id    = self::copy_to_library( $aid, $requested );
		if ( is_wp_error( $new_id ) ) {
			$data = $new_id->get_error_data();
			wp_send_json_error(
				[ 'message' => $new_id->get_error_message() ],
				is_int( $data ) && $data >= 400 ? $data : 500
			);
		}

		wp_send_json_success( [
			'id'       => $new_id,
			'editLink' => get_edit_post_link( $new_id, 'raw' ),
			'filename' => wp_basename( (string) get_attached_file( $new_id ) ),
		] );
	}

	/**
	 * Copy an imported attachment into the standard uploads tree as a fresh,
	 * ungated attachment. Caller checks capability and visibility. Returns the new
	 * attachment id, or a WP_Error whose data is the HTTP status to answer with.
	 *
	 * POST: a new attachment exists with no `_nostalgie` marker, its file under
	 * uploads/YYYY/MM/, the imported caption (post_excerpt) copied across, and the
	 * extension taken from the source so `$requested` sets the base name only.
	 *
	 * @param string $requested Desired base name (no extension), or '' to keep the source's.
	 * @return int|\WP_Error
	 */
	public static function copy_to_library( int $aid, string $requested = '' ) {
		$src = get_attached_file( $aid );
		if ( ! $src || ! file_exists( $src ) ) {
			return new \WP_Error( 'nostalgie_no_source', __( 'The original file is missing.', 'nostalgie' ), 404 );
		}

		$ext  = strtolower( pathinfo( $src, PATHINFO_EXTENSION ) );
		$base = $requested !== '' ? $requested : pathinfo( $src, PATHINFO_FILENAME );
		if ( $ext !== '' ) {
			// Drop a trailing .<ext> the caller may have typed, so it is not doubled.
			$base = (string) preg_replace( '/\.' . preg_quote( $ext, '/' ) . '$/i', '', $base );
		}
		$base = sanitize_file_name( $base );
		if ( $base === '' ) {
			$base = pathinfo( $src, PATHINFO_FILENAME ) ?: 'file';
		}
		$filename = $ext !== '' ? $base . '.' . $ext : $base;

		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) ) {
			return new \WP_Error( 'nostalgie_uploads', $uploads['error'], 500 );
		}
		$filename = wp_unique_filename( $uploads['path'], $filename );
		$dest     = trailingslashit( $uploads['path'] ) . $filename;
		if ( ! @copy( $src, $dest ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- uploads-owned path, WP_Filesystem not loaded in this admin-ajax path
			return new \WP_Error( 'nostalgie_copy', __( 'Could not copy the file.', 'nostalgie' ), 500 );
		}

		$filetype = wp_check_filetype( $dest );
		$new_id   = wp_insert_attachment( [
			'post_mime_type' => $filetype['type'] ?: ( get_post_mime_type( $aid ) ?: 'application/octet-stream' ),
			'post_title'     => sanitize_text_field( $base ),
			// Carry the imported caption. On an imported attachment the Instagram
			// caption is its post_excerpt (Importer::sideload_from_zip), which is
			// WordPress's Caption field, so the copy shows the same caption.
			'post_excerpt'   => get_post_field( 'post_excerpt', $aid ),
			'post_status'    => 'inherit',
			'post_parent'    => 0,
		], $dest, 0, true );
		if ( is_wp_error( $new_id ) || ! $new_id ) {
			// Roll back the copy we just wrote.
			wp_delete_file( $dest );
			return new \WP_Error( 'nostalgie_insert', __( 'Could not create the attachment.', 'nostalgie' ), 500 );
		}

		require_once ABSPATH . 'wp-admin/includes/image.php';
		wp_update_attachment_metadata( $new_id, wp_generate_attachment_metadata( $new_id, $dest ) );

		return (int) $new_id;
	}

	/** True for an attachment carrying the _nostalgie import marker. */
	private static function is_nostalgie_media( int $aid ): bool {
		return $aid > 0
			&& get_post_type( $aid ) === 'attachment'
			&& (bool) get_post_meta( $aid, '_nostalgie', true );
	}
}
