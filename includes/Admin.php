<?php
namespace Nostalgie;

class Admin {

	/**
	 * An (i) icon expanding to a popover, for gotchas too long for a
	 * .description and too small for a modal.
	 *
	 * PRE: $slug must be unique on the page. It becomes the popover id that the
	 * trigger's aria-controls points at.
	 */
	public static function info_note( string $slug, string $long, string $short = '' ): string {
		$id   = 'nostalgie-info-' . $slug;
		$lead = '' !== $short ? esc_html( $short ) . ' ' : '';
		return '<span class="nostalgie-info-note">'
			. $lead
			. '<button type="button" class="nostalgie-info-trigger" aria-expanded="false" aria-controls="' . esc_attr( $id ) . '">'
			. '<span class="dashicons dashicons-info-outline" aria-hidden="true"></span>'
			. '<span class="screen-reader-text">' . esc_html__( 'More info', 'nostalgie' ) . '</span>'
			. '</button>'
			. '<span id="' . esc_attr( $id ) . '" class="nostalgie-info-popover" role="note" hidden>' . esc_html( $long ) . '</span>'
			. '</span>';
	}

	/**
	 * POST: '' for 0 (a WP-CLI import, which runs as no user unless --user= was
	 * passed) AND for a since-deleted user, so a caller can treat '' as "say
	 * nothing" rather than rendering a dangling id as if it were a person.
	 */
	private static function importer_name( int $user_id ): string {
		if ( $user_id <= 0 ) {
			return '';
		}
		$user = get_userdata( $user_id );
		return $user ? (string) $user->display_name : '';
	}

	/** Shared with the CLI so both disclosure surfaces read one context. */
	public static function disclosure_context(): array {
		$geocoder = '';

		return [
			'nginx'    => MediaGuard::server_ignores_htaccess(),
			'geocoder' => $geocoder,
			// 'none' is a configured refusal to geocode online at all, so it
			// belongs with 'geonames' on the "nothing leaves this server" side.
			'geocoder_offline' => in_array( $geocoder, [ 'geonames', 'none' ], true ),
		];
	}

	/**
	 * Every notice this install could show, rendered hidden, for admin.js to
	 * reveal per the live option state.
	 *
	 * Never add "don't show this again". What is disclosed changes with the
	 * checkboxes, so a remembered dismissal would silence a warning about an
	 * import the user was never shown.
	 */
	private static function render_import_confirm_modal(): void {
		$ctx      = self::disclosure_context();
		$notices  = ImportDisclosure::all_notices( $ctx );
		?>
		<div id="nostalgie-import-confirm" class="nostalgie-modal" hidden>
			<div class="nostalgie-modal-backdrop" data-action="import-cancel"></div>
			<div class="nostalgie-modal-panel nostalgie-modal-panel-wide" role="dialog" aria-modal="true"
			     aria-labelledby="nostalgie-import-confirm-title">
				<h2 id="nostalgie-import-confirm-title"><?php esc_html_e( 'Before this import runs', 'nostalgie' ); ?></h2>
				<p><?php esc_html_e( 'What this will store, who will see it, and what that leaves you responsible for.', 'nostalgie' ); ?></p>

				<div class="nostalgie-disclosure">
					<?php foreach ( $notices as $notice ) : ?>
						<div class="nostalgie-disclosure-item<?php echo $notice['warning'] ? ' is-warning' : ''; ?>"
						     data-when="<?php echo esc_attr( $notice['key'] ); ?>" hidden>
							<h3><?php echo esc_html( $notice['title'] ); ?></h3>
							<p><?php echo esc_html( $notice['body'] ); ?></p>
						</div>
					<?php endforeach; ?>
				</div>

				<p class="nostalgie-modal-actions">
					<button type="button" class="button" data-action="import-cancel"><?php esc_html_e( 'Cancel', 'nostalgie' ); ?></button>
					<button type="button" class="button button-primary nostalgie-import-go"><?php esc_html_e( 'I understand, start the import', 'nostalgie' ); ?></button>
				</p>
			</div>
		</div>
		<?php
	}

	/**
	 * Upgrade destination. Must stay a short, owned, never-renamed path, never a
	 * deep link into pricing or checkout. The free listing has no update nag, so
	 * this string is effectively permanent on every install still running that
	 * release, and the real destination has to stay changeable server-side.
	 */
	private const UPGRADE_URL = 'https://nostalgie.io';

	/** The marketing site's walkthrough for requesting and downloading an
	 *  Instagram data export, the ".zip" this plugin imports. Linked from the
	 *  import card on a fresh install, before there is anything to import yet. */
	private const HOW_IT_WORKS_URL = 'https://nostalgie.io/en/how-it-works';

	/**
	 * POST: the stable redirect above, unless `nostalgie_purchase_url` has
	 * filtered it to a live pricing screen tied to the install's own plans,
	 * currency and checkout. The filter is the only way to change this.
	 */
	public static function purchase_url(): string {
		return (string) apply_filters( 'nostalgie_purchase_url', self::UPGRADE_URL );
	}

	public static function purchase_link_html( string $label ): string {
		return ' <a href="' . esc_url( self::purchase_url() ) . '" target="_blank" rel="noopener noreferrer">'
			. esc_html( $label )
			. '</a>';
	}

	public static function add_menu(): void {
		add_menu_page(
			'Nostalgie',
			'Nostalgie',
			'manage_options',
			'nostalgie',
			[ self::class, 'render_main' ],
			NOSTALGIE_URL . 'assets/menu-icon.png',
			57
		);
		// Relabel the auto-created first submenu (same slug as the parent) from
		// "Nostalgie" to "Settings". Everything lives on this one screen now,
		// split into in-page tabs (Accounts / Premium / Diagnostics) by render_main.
		add_submenu_page(
			'nostalgie',
			__( 'Settings', 'nostalgie' ),
			__( 'Settings', 'nostalgie' ),
			'manage_options',
			'nostalgie',
			[ self::class, 'render_main' ]
		);
	}

	/**
	 * PRE: hook this against plugin_basename(), never a literal folder name.
	 * The two editions install into different folders.
	 *
	 * Capability-gated because `activate_plugins` does not imply
	 * `manage_options` on Multisite, and the link would land on a denial page.
	 */
	public static function filter_action_links( array $links ): array {
		if ( ! current_user_can( 'manage_options' ) ) {
			return $links;
		}
		array_unshift(
			$links,
			'<a href="' . esc_url( admin_url( 'admin.php?page=nostalgie' ) ) . '">'
				. esc_html__( 'Settings', 'nostalgie' )
				. '</a>'
		);
		return $links;
	}

	/**
	 * POST: min(upload_max_filesize, post_max_size) less 64KB headroom for the
	 * other POST fields, floored at 256KB. A 0/empty post_max_size means
	 * unlimited and is ignored in the min.
	 */
	private static function max_upload_bytes(): int {
		$upload = wp_convert_hr_to_bytes( (string) ini_get( 'upload_max_filesize' ) );
		$post   = wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) );
		$limits = array_filter( [ $upload, $post ] ); // drop 0/unlimited
		$cap    = $limits ? min( $limits ) : 8 * MB_IN_BYTES;
		return max( 256 * 1024, $cap - 64 * 1024 );
	}

	public static function enqueue_assets( string $hook ): void {
		// One screen now (the top-level page); every tab shares these assets.
		if ( $hook !== 'toplevel_page_nostalgie' ) {
			return;
		}
		wp_enqueue_style( 'nostalgie-admin', NOSTALGIE_URL . 'assets/admin.css', [ 'dashicons' ], NOSTALGIE_VERSION );
		// Shared, jQuery-free helpers both admin scripts read off window.nostalgieAdmin.
		wp_enqueue_script( 'nostalgie-admin-shared', NOSTALGIE_URL . 'assets/admin-shared.js', [], NOSTALGIE_VERSION, true );
		wp_enqueue_script( 'nostalgie-admin', NOSTALGIE_URL . 'assets/admin.js', [ 'jquery', 'nostalgie-admin-shared' ], NOSTALGIE_VERSION, true );
		$data = [
			'ajax_url'       => admin_url( 'admin-ajax.php' ),
			'nonce'          => wp_create_nonce( 'nostalgie_import' ),
			'account_features_nonce' => wp_create_nonce( 'nostalgie_account_features' ),
			'media_visibility_nonce' => wp_create_nonce( 'nostalgie_media_visibility' ),
			'stream_port_nonce' => wp_create_nonce( 'nostalgie_stream_port' ),
			'stream_saver_nonce' => wp_create_nonce( 'nostalgie_stream_saver' ),
			'image_quality_nonce' => wp_create_nonce( 'nostalgie_image_quality' ),
			'embeds_nonce'   => wp_create_nonce( 'nostalgie_embeds' ),
			'thumbs_nonce'   => wp_create_nonce( 'nostalgie_thumbs' ),
			'delete_nonce'   => wp_create_nonce( 'nostalgie_delete' ),
			// Thumbnail-engine capabilities for the Thumbnails dialog: ffmpeg drives
			// video posters, Imagick drives image-thumbnail regeneration. The dialog
			// disables the action whose engine is missing (server enforces too).
			'ffmpeg'         => VideoThumb::is_available(),
			'imagick'        => extension_loaded( 'imagick' ),
			'rest_url'       => get_rest_url( null, 'nostalgie/v1' ),
			'rest_nonce'     => wp_create_nonce( 'wp_rest' ),
			// Largest chunk a single POST can carry: the smaller of upload_max_filesize
			// and post_max_size, minus headroom for the other form fields. The chunked
			// uploader clamps its slice size to this so a chunk never exceeds the cap
			// (which PHP rejects by dropping $_FILES → "No chunk received.").
			'max_chunk'      => self::max_upload_bytes(),
			// Largest export the browser upload takes, 0 for no limit. The
			// server enforces the same figure on every chunk.
			'max_upload'     => Importer::upload_max_size(),
		];
		// No teaser_action here any more: the post-import teaser is rendered
		// server-side by import_result_notice() after the import redirect, so the
		// string never has to reach JS. See teaser_action().
		wp_localize_script( 'nostalgie-admin', 'nostalgie', $data );
	}

	/** POST: escaped HTML (carries a link) — the upsell shown after an import. */
	private static function teaser_action(): string {
		$text = esc_html__( 'Nostalgie Pro imports those too, and turns your archive into a private gallery you can search, map and browse.', 'nostalgie' )
			. self::purchase_link_html( __( 'See what Pro adds', 'nostalgie' ) );
		return $text;
	}


	/**
	 * The single resolver for both surfaces that render an avatar.
	 *
	 * POST: numeric ref returns a plain uploads URL (the picture is an admin's
	 * own library image, outside the deny, so it is deliberately NOT gated);
	 * any other non-empty string returns as-is; a deleted attachment returns
	 * null so the caller falls back to the initial.
	 */
	public static function avatar_url_from_ref( ?string $ref ): ?string {
		$ref = (string) $ref;
		if ( '' === $ref ) {
			return null;
		}
		if ( ! ctype_digit( $ref ) ) {
			return $ref;
		}
		return wp_get_attachment_image_url( (int) $ref, 'thumbnail' ) ?: null;
	}

	/**
	 * POST: true only for a site administrator or the WP user who imported
	 * $username — stricter than `edit_others_posts` elsewhere, since deleting
	 * is not "editing". An account with no importer (`imported_by = 0`) is
	 * reachable by an administrator only.
	 */
	private static function can_delete_account( string $username ): bool {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		$uid = get_current_user_id();
		if ( $uid <= 0 ) {
			return false;
		}
		global $wpdb;
		$accounts_table = $wpdb->prefix . 'nostalgie_accounts';
		$owner          = (int) $wpdb->get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			'SELECT imported_by FROM %i WHERE username = %s',
			$accounts_table,
			$username
		) );
		return $owner > 0 && $owner === $uid;
	}

	/**
	 * Permanently delete an account and its data, via Schema::clear_account.
	 *
	 * PRE: admin-ajax, not REST. Base ships the same row action and no REST API.
	 */
	public static function delete_account(): void {
		check_ajax_referer( 'nostalgie_delete' );
		$username = isset( $_POST['username'] ) ? sanitize_text_field( wp_unslash( $_POST['username'] ) ) : '';
		if ( $username === '' ) {
			wp_send_json_error( [ 'message' => __( 'No account specified.', 'nostalgie' ) ] );
		}
		if ( ! self::can_delete_account( $username ) ) {
			wp_send_json_error( [ 'message' => __( 'Insufficient permissions.', 'nostalgie' ) ], 403 );
		}
		$result = Schema::clear_account( $username );
		if ( empty( $result['exists'] ) ) {
			wp_send_json_error( [ 'message' => __( 'Account not found.', 'nostalgie' ) ], 404 );
		}
		unset( $result['exists'] );
		wp_send_json_success( $result );
	}


	/**
	 * PRE: manage_options + the `nostalgie_media_visibility` nonce. Registered
	 * in both editions — the Media Library and block picker this governs ship
	 * in base, which has no REST API.
	 *
	 * POST: an unrecognized tier normalizes to `owner` rather than erroring; the
	 * response carries back the tier actually stored, so the select can correct
	 * itself.
	 */
	public static function save_media_visibility(): void {
		check_ajax_referer( 'nostalgie_media_visibility' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'Insufficient permissions.', 'nostalgie' ) ], 403 );
		}

		$username = isset( $_POST['username'] ) ? sanitize_text_field( wp_unslash( $_POST['username'] ) ) : '';
		if ( $username === '' ) {
			wp_send_json_error( [ 'message' => __( 'No account specified.', 'nostalgie' ) ] );
		}

		// MediaVisibility::normalize() whitelists against the known tiers, failing
		// closed to 'owner' for anything else (see its docblock).
		$tier = MediaVisibility::normalize(
			isset( $_POST['tier'] ) ? sanitize_text_field( wp_unslash( $_POST['tier'] ) ) : ''
		);
		if ( ! MediaVisibility::set_tier( $username, $tier ) ) {
			wp_send_json_error( [ 'message' => __( 'That account no longer exists.', 'nostalgie' ) ] );
		}

		wp_send_json_success( [
			'tier'    => $tier,
			'message' => sprintf(
				/* translators: 1: account username, 2: media access level, e.g. "Editors" */
				__( 'Media Library access for @%1$s is now %2$s.', 'nostalgie' ),
				$username,
				MediaVisibility::tiers()[ $tier ]
			),
		] );
	}


	/**
	 * Thumbnail maintenance, batched per request so a media-heavy account cannot
	 * time out. `video` fills missing posters and recounts each call; `regenerate`
	 * rebuilds every thumbnail, offset-paged.
	 *
	 * PRE: each mode re-checks its engine (ffmpeg, Imagick) server-side, so a
	 * stale UI button cannot bypass it.
	 */
	public static function generate_thumbnails(): void {
		check_ajax_referer( 'nostalgie_thumbs' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'Insufficient permissions.', 'nostalgie' ) ], 403 );
		}
		$username = isset( $_POST['username'] ) ? sanitize_text_field( wp_unslash( $_POST['username'] ) ) : '';
		if ( $username === '' ) {
			wp_send_json_error( [ 'message' => __( 'No account specified.', 'nostalgie' ) ] );
		}
		$mode = isset( $_POST['mode'] ) ? sanitize_key( $_POST['mode'] ) : 'video';

		if ( $mode === 'regenerate' ) {
			self::regenerate_thumbnails( $username );
			return;
		}
		if ( $mode === 'canvas-list' ) {
			self::thumbs_canvas_list( $username );
			return;
		}
		if ( $mode === 'canvas-store' ) {
			self::thumbs_canvas_store( $username );
			return;
		}

		if ( ! VideoThumb::is_available() ) {
			wp_send_json_error( [ 'message' => __( 'ffmpeg is not available on this server.', 'nostalgie' ) ] );
		}
		$missing = VideoThumb::missing_for_account( $username );
		$created = 0;
		foreach ( array_slice( $missing, 0, 5 ) as $aid ) {
			if ( VideoThumb::generate( (int) $aid ) ) {
				$created++;
			}
		}
		// Recount after this batch so the client knows whether to keep looping.
		$remaining = count( VideoThumb::missing_for_account( $username ) );
		wp_send_json_success( [ 'mode' => 'video', 'created' => $created, 'remaining' => $remaining ] );
	}

	/**
	 * Regenerate every thumbnail for an account, one offset-paged batch per call.
	 * Images get their intermediate sizes rebuilt (current editor); videos get a
	 * forced poster (only when ffmpeg is present). Requires Imagick.
	 */
	// Private, reachable only via generate_thumbnails() above. The nonce is
	// re-asserted here rather than inherited: a $_POST read must sit behind a
	// verification in the same function that makes it. check_ajax_referer() is a
	// pure re-verification of the same field, so running it twice costs a hash
	// compare and changes nothing.
	private static function regenerate_thumbnails( string $username ): void {
		check_ajax_referer( 'nostalgie_thumbs' );

		if ( ! extension_loaded( 'imagick' ) ) {
			wp_send_json_error( [ 'message' => __( 'ImageMagick (the imagick PHP extension) is not installed.', 'nostalgie' ) ] );
		}
		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		$offset = isset( $_POST['offset'] ) ? max( 0, absint( wp_unslash( $_POST['offset'] ) ) ) : 0;
		$ids    = self::account_attachment_ids( $username );
		$total  = count( $ids );
		$slice  = array_slice( $ids, $offset, 8 );
		$ffmpeg = VideoThumb::is_available();

		// Rebuilt sizes take the same progressive treatment the import gave them,
		// and re-record it. Without this a regeneration silently returns an
		// account's renditions to baseline while its attachments still say
		// otherwise.
		ProgressiveJpeg::begin();

		$processed = 0;
		foreach ( $slice as $aid ) {
			$aid = (int) $aid;
			if ( VideoThumb::is_video( $aid ) ) {
				// Don't run wp_generate_attachment_metadata on a video, it would
				// wipe the nostalgie_poster size; re-extract the poster instead.
				if ( $ffmpeg && VideoThumb::generate( $aid, true ) ) {
					$processed++;
				}
				continue;
			}
			$file = get_attached_file( $aid );
			if ( $file && file_exists( $file ) ) {
				$meta = wp_generate_attachment_metadata( $aid, $file );
				if ( $meta ) {
					wp_update_attachment_metadata( $aid, $meta );
				}
				ProgressiveJpeg::apply( $aid );
				$processed++;
			}
		}

		ProgressiveJpeg::end();

		$next = $offset + count( $slice );
		wp_send_json_success( [
			'mode'      => 'regenerate',
			'processed' => $processed,
			'next'      => $next,
			'total'     => $total,
			'done'      => $next >= $total,
		] );
	}

	/**
	 * List the account's videos that lack a poster, each with a playable gated
	 * URL, so the browser can load the clip and capture a frame. The browser
	 * canvas path is the fallback for a host WITHOUT ffmpeg; when ffmpeg is
	 * present the server generator is used and this refuses.
	 */
	// Private, reachable only via generate_thumbnails(). The nonce is re-asserted
	// here because the $_POST reads below must sit behind a verification in the
	// same function that makes them.
	private static function thumbs_canvas_list( string $username ): void {
		check_ajax_referer( 'nostalgie_thumbs' );
		if ( VideoThumb::is_available() ) {
			wp_send_json_error( [ 'message' => __( 'ffmpeg is available on this server, so use the server generator.', 'nostalgie' ) ] );
		}
		$videos = [];
		foreach ( VideoThumb::missing_for_account( $username ) as $aid ) {
			$aid = (int) $aid;
			$url = Shortcode::media_url( $aid );
			if ( $url !== '' ) {
				$videos[] = [ 'id' => $aid, 'url' => $url ];
			}
		}
		wp_send_json_success( [ 'mode' => 'canvas-list', 'videos' => $videos ] );
	}

	/**
	 * Store one browser-captured frame (POSTed as $_FILES['poster']) as the given
	 * video's poster. Same ffmpeg-absent gate as thumbs_canvas_list().
	 *
	 * PRE: manage_options + the `nostalgie_thumbs` nonce (both asserted in
	 * generate_thumbnails, the nonce re-asserted here for the $_POST/$_FILES reads).
	 */
	private static function thumbs_canvas_store( string $username ): void {
		check_ajax_referer( 'nostalgie_thumbs' );
		if ( VideoThumb::is_available() ) {
			wp_send_json_error( [ 'message' => __( 'ffmpeg is available on this server, so use the server generator.', 'nostalgie' ) ] );
		}
		$aid = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		if ( ! $aid || ! VideoThumb::is_video( $aid ) ) {
			wp_send_json_error( [ 'message' => __( 'Not a video attachment.', 'nostalgie' ) ] );
		}
		// The attachment must belong to the named account, so a valid nonce cannot
		// be used to write a poster onto another account's media.
		if ( ! in_array( $aid, VideoThumb::videos_for_account( $username ), true ) ) {
			wp_send_json_error( [ 'message' => __( 'That attachment does not belong to this account.', 'nostalgie' ) ] );
		}
		// is_uploaded_file() confirms PHP itself assigned tmp_name to a file POSTed
		// in THIS request, never a path a client set. Sanitized first regardless.
		$tmp = isset( $_FILES['poster']['tmp_name'] )
			? sanitize_text_field( wp_unslash( $_FILES['poster']['tmp_name'] ) )
			: '';
		if ( $tmp === '' || ! is_uploaded_file( $tmp ) ) {
			wp_send_json_error( [ 'message' => __( 'No poster image received.', 'nostalgie' ) ] );
		}
		$bytes = isset( $_FILES['poster']['size'] ) ? (int) $_FILES['poster']['size'] : 0;
		if ( $bytes <= 0 || $bytes > 8 * MB_IN_BYTES ) {
			wp_send_json_error( [ 'message' => __( 'The captured frame is empty or too large.', 'nostalgie' ) ] );
		}
		if ( ! VideoThumb::store_poster_image( $aid, $tmp ) ) {
			wp_send_json_error( [ 'message' => __( 'Could not store the captured frame.', 'nostalgie' ) ] );
		}
		wp_send_json_success( [ 'mode' => 'canvas-store', 'id' => $aid ] );
	}

	/** All image+video attachment ids for an account, stable order for paging. */
	private static function account_attachment_ids( string $username ): array {
		global $wpdb;
		$post_media_table = $wpdb->prefix . 'nostalgie_post_media';
		$posts_table      = $wpdb->prefix . 'nostalgie_posts';
		$ids              = $wpdb->get_col( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			'SELECT DISTINCT m.attachment_id
			 FROM %i m
			 JOIN %i p ON p.id = m.post_id
			 WHERE p.account = %s AND m.attachment_id IS NOT NULL
			 ORDER BY m.attachment_id',
			$post_media_table,
			$posts_table,
			$username
		) );
		return array_values( array_filter( array_map( 'intval', $ids ) ) );
	}

	/**
	 * POST: keyed by username, every account present. Four grouped queries for
	 * the whole list rather than a handful per card, so a dozen accounts cost
	 * the same as one. Counts archived posts (still reachable in the Library
	 * and still renders in a block) but not message-request threads (imported,
	 * but never served anywhere, so counting them would describe an unreachable
	 * screen).
	 *
	 * @return array<string,array{posts:int,reels:int,stories:int,media:int,comments:int,threads:int,first:int,last:int}>
	 */
	private static function account_stats(): array {
		global $wpdb;
		$posts_table      = $wpdb->prefix . 'nostalgie_posts';
		$post_media_table = $wpdb->prefix . 'nostalgie_post_media';
		$comments_table   = $wpdb->prefix . 'nostalgie_comments';
		$threads_table    = $wpdb->prefix . 'nostalgie_threads';
		$stats            = [];

		$blank = [
			'posts'    => 0,
			'reels'    => 0,
			'stories'  => 0,
			'media'    => 0,
			'comments' => 0,
			'threads'  => 0,
			'first'    => 0,
			'last'     => 0,
		];

		// posts/reels/stories are disjoint (they partition `format`), so the card
		// shows three sibling counts rather than a total with two subsets of it.
		$rows = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			"SELECT account,
			        SUM(format NOT IN ('story', 'reel')) AS posts,
			        SUM(format = 'reel') AS reels,
			        SUM(format = 'story') AS stories,
			        MIN(NULLIF(taken_at, 0)) AS first_at,
			        MAX(taken_at) AS last_at
			 FROM %i GROUP BY account",
			$posts_table
		) );
		foreach ( $rows as $row ) {
			$stats[ $row->account ] = array_merge( $blank, [
				'posts'   => (int) $row->posts,
				'reels'   => (int) $row->reels,
				'stories' => (int) $row->stories,
				'first'   => (int) $row->first_at,
				'last'    => (int) $row->last_at,
			] );
		}

		$counts = [
			'media'    => $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
				'SELECT p.account AS account, COUNT(*) AS n
				 FROM %i m
				 JOIN %i p ON p.id = m.post_id
				 GROUP BY p.account',
				$post_media_table,
				$posts_table
			) ),
			'comments' => $wpdb->get_results( $wpdb->prepare(
				'SELECT account, COUNT(*) AS n FROM %i GROUP BY account',
				$comments_table
			) ),
			'threads'  => $wpdb->get_results( $wpdb->prepare(
				'SELECT account, COUNT(*) AS n FROM %i WHERE is_request = 0 GROUP BY account',
				$threads_table
			) ),
		];
		foreach ( $counts as $key => $rows ) {
			foreach ( $rows as $row ) {
				if ( ! isset( $stats[ $row->account ] ) ) {
					$stats[ $row->account ] = $blank;
				}
				$stats[ $row->account ][ $key ] = (int) $row->n;
			}
		}

		return $stats;
	}

	/**
	 * The span an account's posts cover, as "Mar 2011 – Aug 2024" (one month
	 * when they fall in the same one), or '' when nothing carries a date.
	 */
	private static function stats_date_range( int $first, int $last ): string {
		if ( $first <= 0 && $last <= 0 ) {
			return '';
		}
		$first = $first > 0 ? $first : $last;
		$last  = $last > 0 ? $last : $first;

		$format = _x( 'M Y', 'account card date range, month and year', 'nostalgie' );
		$from   = wp_date( $format, $first );
		$to     = wp_date( $format, $last );

		if ( $from === $to ) {
			return (string) $from;
		}
		return sprintf(
			/* translators: 1: earliest month, e.g. "Mar 2011", 2: latest month, e.g. "Aug 2024" */
			__( '%1$s – %2$s', 'nostalgie' ),
			$from,
			$to
		);
	}

	/**
	 * POST: ready-to-echo HTML — the resolved picture as an <img>, or a colored
	 * disk carrying $name's first character. The initial rides along in
	 * `data-initial` even when a picture is shown, so admin.js can swap the
	 * disk either way after the picker sets or clears one, with no reload.
	 */
	private static function avatar_disk_html( ?string $avatar_ref, string $name ): string {
		$url = (string) ( self::avatar_url_from_ref( $avatar_ref ) ?? '' );

		$initial = '';
		if ( '' !== $name ) {
			$initial = function_exists( 'mb_substr' )
				? mb_strtoupper( mb_substr( $name, 0, 1 ) )
				: strtoupper( substr( $name, 0, 1 ) );
		}
		$data = ' data-initial="' . esc_attr( $initial ) . '"';

		if ( '' !== $url ) {
			return '<span class="nostalgie-avatar-disk"' . $data . '><img src="' . esc_url( $url ) . '" alt="" loading="lazy" /></span>';
		}
		return '<span class="nostalgie-avatar-disk nostalgie-avatar-disk--initial"' . $data . '>' . esc_html( $initial ) . '</span>';
	}


	/** "Accounts" subsetting: one card per account (what it holds, who imported
	 *  it, and everything configurable about it), ending in the import card that
	 *  produces them. */
	private static function render_accounts_tab(): void {
		global $wpdb;
		$accounts_table = $wpdb->prefix . 'nostalgie_accounts';
		$accounts       = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			'SELECT username, display_name, avatar_url, is_public, imported_by, imported_at, media_visibility FROM %i ORDER BY username ASC',
			$accounts_table
		) );
		$ffmpeg  = VideoThumb::is_available();
		$imagick = extension_loaded( 'imagick' );
		$stats   = $accounts ? self::account_stats() : [];
		?>
			<?php
			// One card per account rather than one row: an account is not a list
			// of parallel values but a thing with contents, an owner, and its own
			// settings, and the app-feature flags in particular belong to it
			// individually. Cards keep each account's controls with the account
			// they configure, which a shared table header cannot.
			//
			// Always rendered, even with no accounts: the list ends in the import
			// card, which is what an empty install needs and the only thing on this
			// screen that produces an account.
			?>
			<?php if ( ! $accounts ) : ?>
				<div class="nostalgie-import-welcome">
					<p>
						<?php
						printf(
							/* translators: %s: link to the nostalgie.io walkthrough for requesting an Instagram data export */
							esc_html__( 'Thank you for installing Nostalgie! %s.', 'nostalgie' ),
							'<a href="' . esc_url( self::HOW_IT_WORKS_URL ) . '" target="_blank" rel="noopener noreferrer">'
								. esc_html__( 'Learn how to request your Instagram data and archive', 'nostalgie' ) . '</a>'
						);
						?>
					</p>
				</div>
			<?php endif; ?>
			<ul class="nostalgie-account-cards">
				<?php
				foreach ( $accounts as $account ) :
						$username = (string) $account->username;
						$stat     = $stats[ $username ] ?? [];
						$tier     = MediaVisibility::normalize( $account->media_visibility ?? '' );
						$range    = self::stats_date_range( (int) ( $stat['first'] ?? 0 ), (int) ( $stat['last'] ?? 0 ) );
						// Whoever FIRST imported the account: the only reader of its
						// DM messages, and the one user who passes at every Media
						// access tier. Absent for a WP-CLI import that had no user
						// (no --user=), so the line is dropped rather than claiming
						// someone.
						$importer = self::importer_name( (int) ( $account->imported_by ?? 0 ) );
						?>
						<li class="nostalgie-account-card" data-username="<?php echo esc_attr( $username ); ?>">
							<div class="nostalgie-account-card-head">
								<?php
								// The picture is its own control: clicking the avatar is
								// what sets it, so nothing in the menu names the same act.
								// Base has no profile pictures at all, so the disk there is
								// a plain image with nothing to click.
								$avatar = self::avatar_disk_html( $account->avatar_url, $account->display_name ?: $username );
									echo wp_kses_post( $avatar );
									?>
								<div class="nostalgie-account-identity">
									<div class="nostalgie-account-handle-row">
										<strong>@<?php echo esc_html( $username ); ?></strong>
									</div>
									<?php if ( $account->display_name ) : ?>
										<span class="nostalgie-display-name"><?php echo esc_html( $account->display_name ); ?></span>
									<?php endif; ?>
								</div>
								<?php
								// Icons via core's `dashicons-before`, which draws the glyph
								// from the button's own ::before, so the label stays the
								// accessible name with no decorative element to hide.
								?>
								<p class="nostalgie-account-open">
									<a class="button dashicons-before dashicons-admin-media"
									   href="<?php echo esc_url( add_query_arg(
										   [ 'nostalgie_media' => MediaLibrary::filter_value( 'only', $username ) ],
										   admin_url( 'upload.php' )
									   ) ); ?>">
										<?php esc_html_e( 'Open library', 'nostalgie' ); ?>
									</a>
								</p>
								<div class="nostalgie-row-menu-cell">
									<button type="button"
									        class="button nostalgie-row-menu-btn"
									        aria-label="<?php esc_attr_e( 'More actions', 'nostalgie' ); ?>"
									        aria-haspopup="true"
									        aria-expanded="false">&#8230;</button>
									<div class="nostalgie-row-menu" hidden>
											<button type="button"
											        class="nostalgie-row-menu-item nostalgie-thumbs-trigger"
											        data-username="<?php echo esc_attr( $username ); ?>">
												<?php esc_html_e( 'Thumbnails', 'nostalgie' ); ?>&hellip;
											</button>
										<button type="button"
										        class="nostalgie-row-menu-item nostalgie-delete-trigger"
										        data-username="<?php echo esc_attr( $username ); ?>">
											<?php esc_html_e( 'Delete account', 'nostalgie' ); ?>&hellip;
										</button>
									</div>
								</div>
							</div>

							<?php
							// Where this account's content is, one row of buttons: the
							// Media Library already filtered to its imported media
							// (`only:<account>`, the same request value the Library's own
							// filter sets), and the account's own page on the front end.
							// What each holds is described below them.
							?>
							<div class="nostalgie-account-stats">
								<?php
								// Counts of what the import stored. A kind that was not
								// imported is omitted here, not shown as a flat zero that
								// would read as "you have none".
								$figures = [
									/* translators: %s: number of imported posts */
									[ 'posts', _n( '%s post', '%s posts', (int) ( $stat['posts'] ?? 0 ), 'nostalgie' ) ],
									/* translators: %s: number of imported reels */
									[ 'reels', _n( '%s reel', '%s reels', (int) ( $stat['reels'] ?? 0 ), 'nostalgie' ) ],
									/* translators: %s: number of imported stories */
									[ 'stories', _n( '%s story', '%s stories', (int) ( $stat['stories'] ?? 0 ), 'nostalgie' ) ],
									/* translators: %s: number of imported media files */
									[ 'media', _n( '%s file', '%s files', (int) ( $stat['media'] ?? 0 ), 'nostalgie' ) ],
									/* translators: %s: number of imported comments */
									[ 'comments', _n( '%s comment', '%s comments', (int) ( $stat['comments'] ?? 0 ), 'nostalgie' ) ],
									/* translators: %s: number of imported DM conversations */
									[ 'threads', _n( '%s conversation', '%s conversations', (int) ( $stat['threads'] ?? 0 ), 'nostalgie' ) ],
								];
								foreach ( $figures as list( $key, $template ) ) :
									$value = (int) ( $stat[ $key ] ?? 0 );
									if ( in_array( $key, [ 'stories', 'comments', 'threads' ], true ) ) {
										continue;
									}
									// A kind with nothing imported is dropped, never shown
									// as a "0 posts" that reads as "you have none".
									if ( $value <= 0 ) {
										continue;
									}
									?>
									<span class="nostalgie-account-stat" data-stat="<?php echo esc_attr( $key ); ?>">
										<?php printf( esc_html( $template ), '<strong>' . esc_html( number_format_i18n( $value ) ) . '</strong>' ); ?>
									</span>
								<?php endforeach; ?>
							</div>

							<p class="nostalgie-account-provenance description">
								<?php if ( $range !== '' ) : ?>
									<span><?php echo esc_html( $range ); ?></span>
								<?php endif; ?>
								<?php
								// One sentence, not two adjacent spans: "Imported by X"
								// next to "Imported Y" with nothing between them read as
								// "Imported by Alex Imported August 16, 2026". Either half
								// can be absent on its own (a WP-CLI import with no --user=
								// records no importer; an account with no stored
								// imported_at has no date), so all three combinations are
								// handled rather than assuming both are always present.
								$imported_at = (int) ( $account->imported_at ?? 0 );
								$when        = $imported_at > 0 ? wp_date( (string) get_option( 'date_format' ), $imported_at ) : '';
								if ( $importer !== '' && $when !== '' ) :
									?>
									<span>
										<?php
										/* translators: 1: display name of the WordPress user who imported the account, 2: date it was imported */
										printf( esc_html__( 'Imported by %1$s on %2$s', 'nostalgie' ), esc_html( $importer ), esc_html( $when ) );
										?>
									</span>
								<?php elseif ( $importer !== '' ) : ?>
									<span>
										<?php
										/* translators: %s: display name of the WordPress user who imported the account */
										printf( esc_html__( 'Imported by %s', 'nostalgie' ), esc_html( $importer ) );
										?>
									</span>
								<?php elseif ( $when !== '' ) : ?>
									<span>
										<?php
										/* translators: %s: date the account was imported */
										printf( esc_html__( 'Imported %s', 'nostalgie' ), esc_html( $when ) );
										?>
									</span>
								<?php endif; ?>
							</p>

							<div class="nostalgie-account-options">
								<div class="nostalgie-account-option">
									<span class="nostalgie-account-option-label"><?php esc_html_e( 'Authorization', 'nostalgie' ); ?></span>
									<span class="nostalgie-account-option-control">
										<label for="nostalgie-media-vis-<?php echo esc_attr( $username ); ?>"><?php esc_html_e( 'Media Library access', 'nostalgie' ); ?></label>
										<select id="nostalgie-media-vis-<?php echo esc_attr( $username ); ?>"
										        class="nostalgie-media-visibility"
										        data-username="<?php echo esc_attr( $username ); ?>"
										        data-current="<?php echo esc_attr( $tier ); ?>">
											<?php foreach ( MediaVisibility::tiers() as $value => $label ) : ?>
												<option value="<?php echo esc_attr( $value ); ?>"<?php selected( $tier, $value ); ?>>
													<?php echo esc_html( $label ); ?>
												</option>
											<?php endforeach; ?>
										</select>
										<?php
										echo wp_kses_post( self::info_note(
											'media-access-' . $username,
											__( 'Decides which of this site’s users may browse this account’s imported media in the Media Library, the block picker, and the find-post ability. The owner is the user who imported the account and always keeps access, and administrators always have it too. It does not hide media already placed on a published post or page, which stays visible to that page’s visitors, or anything the app publishes.', 'nostalgie' )
										) );
										?>
									</span>
								</div>

							</div>

							<?php
							// Every control on this card reports here: a card is the
							// section its own controls belong to, and a notice drawn
							// anywhere else would confirm a change to an account the
							// reader may not even be looking at.
							?>
							<div class="nostalgie-account-result"></div>
						</li>
					<?php endforeach; ?>
					<?php
					// Expanded when there are no accounts (importing one is then the only
					// thing this screen can do, and a bare "+" would be a puzzle rather
					// than an invitation) or when there's a just-finished import to report:
					// #nostalgie-status only shows while the card is open, so a collapsed
					// card would otherwise swallow the result it just reloaded to display.
					// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence-only read of a redirect marker on a bookmarkable admin URL; changes no state and cannot carry a nonce.
					self::render_import_card( ! $accounts || isset( $_GET['imported'] ) );
					?>
				</ul>

			<?php
			// Fallback slot for a report that belongs to no card: a delete that
			// failed because the account is already gone. Everything else reports
			// into its own card's .nostalgie-account-result, and the import into
			// #nostalgie-status inside the import card.
			?>
			<div id="nostalgie-accounts-result"></div>

			<div id="nostalgie-delete-modal" class="nostalgie-modal" hidden>
				<div class="nostalgie-modal-backdrop" data-action="cancel"></div>
				<div class="nostalgie-modal-panel" role="dialog" aria-modal="true"
				     aria-labelledby="nostalgie-delete-title">
					<h2 id="nostalgie-delete-title">
						<?php
						/* translators: %s: account username (filled in by JS) */
						printf( esc_html__( 'Delete @%s?', 'nostalgie' ), '<span class="nostalgie-delete-username"></span>' );
						?>
					</h2>
					<div class="nostalgie-modal-warning">
						<p>
							<strong><?php esc_html_e( '⚠ This permanently deletes', 'nostalgie' ); ?></strong>
							<?php
							printf(
								/* translators: %s: account username, wrapped in markup */
								esc_html__( 'every post, story, carousel, video, message thread, comment, and uploaded media file for %s.', 'nostalgie' ),
								'<strong>@<span class="nostalgie-delete-username"></span></strong>'
							);
							?>
						</p>
						<p><strong><?php esc_html_e( 'This cannot be undone.', 'nostalgie' ); ?></strong></p>
					</div>
					<p>
						<label>
							<?php
							/* translators: %s: account username shown in a <code> tag */
							printf( esc_html__( 'Type %s to confirm', 'nostalgie' ), '<code class="nostalgie-delete-username"></code>' );
							?><br />
							<input type="text"
							       id="nostalgie-delete-confirm"
							       autocomplete="off"
							       spellcheck="false"
							       autocapitalize="off" />
						</label>
					</p>
					<p class="nostalgie-modal-actions">
						<button type="button"
						        class="button"
						        data-action="cancel"><?php esc_html_e( 'Cancel', 'nostalgie' ); ?></button>
						<button type="button"
						        class="button nostalgie-delete-go"
						        disabled><?php esc_html_e( 'Delete forever', 'nostalgie' ); ?></button>
					</p>
				</div>
			</div>


			<div id="nostalgie-thumbs-modal" class="nostalgie-modal" hidden>
				<div class="nostalgie-modal-backdrop" data-action="thumbs-cancel"></div>
				<div class="nostalgie-modal-panel" role="dialog" aria-modal="true"
				     aria-labelledby="nostalgie-thumbs-title">
					<h2 id="nostalgie-thumbs-title">
						<?php
						/* translators: %s: account username (filled in by JS) */
						printf( esc_html__( 'Thumbnails for @%s', 'nostalgie' ), '<span class="nostalgie-thumbs-username"></span>' );
						?>
					</h2>
					<div class="nostalgie-thumbs-options">
						<p>
							<?php if ( $ffmpeg ) : ?>
								<button type="button"
								        class="button nostalgie-thumbs-video"
								        data-engine="ffmpeg"><?php esc_html_e( 'Fill in missing video thumbnails', 'nostalgie' ); ?></button>
							<?php else : ?>
								<button type="button"
								        class="button nostalgie-thumbs-video"
								        data-engine="canvas"><?php esc_html_e( 'Fill in missing video thumbnails (in your browser)', 'nostalgie' ); ?></button>
							<?php endif; ?>
						</p>
						<?php if ( ! $ffmpeg ) : ?>
							<p class="description"><?php esc_html_e( 'ffmpeg is not installed, so each frame is captured in your browser. Keep this tab open until it finishes.', 'nostalgie' ); ?></p>
						<?php endif; ?>
						<p>
							<button type="button"
							        class="button nostalgie-thumbs-regen"
							        <?php disabled( ! $imagick ); ?>><?php esc_html_e( 'Regenerate all thumbnails', 'nostalgie' ); ?></button>
							<?php if ( ! $imagick ) : ?>
								<span class="description"><?php esc_html_e( 'Requires ImageMagick (not installed).', 'nostalgie' ); ?></span>
							<?php endif; ?>
						</p>
					</div>
					<?php if ( ! $ffmpeg ) : ?>
						<?php // Live preview of the frame captured in the browser, and the surface the capture draws onto. Rendered only when ffmpeg is absent (the server generator needs no preview). ?>
						<canvas class="nostalgie-thumbs-canvas"
						        aria-hidden="true"
						        style="display:none;width:320px;max-width:100%;height:auto;margin:0 0 12px;border:1px solid #dcdcde;border-radius:4px;background:#f6f7f7;"></canvas>
					<?php endif; ?>
					<div class="nostalgie-thumbs-status" role="status" aria-live="polite"></div>
					<progress class="nostalgie-thumbs-progress" max="100" value="0" hidden></progress>
					<p class="nostalgie-modal-actions">
						<button type="button"
						        class="button"
						        data-action="thumbs-cancel"><?php esc_html_e( 'Close', 'nostalgie' ); ?></button>
					</p>
				</div>
			</div>

		<?php
	}

	/**
	 * One Month + Year `<select>` pair for a date-range bound, shared by the
	 * import-options filter and the per-account feed window so both render the
	 * SAME markup and classes rather than two look-alikes. Month + year dropdowns,
	 * not `<input type="month">`: Safari and Firefox render `type=month` as a bare
	 * textbox with no picker, so a pair of `<select>`s is the one control every
	 * browser shows the same. `<select>` attributes differ per caller (the
	 * importer keys its two boxes by id and renders them disabled; the account
	 * card carries data-flag/data-part and a stored selection), so each is passed
	 * as a prebuilt attribute string whose values the caller has already escaped.
	 *
	 * @param string $label       Visible bound label ("From"/"To").
	 * @param string $month_attrs `<select>` attributes for the month box.
	 * @param string $year_attrs  `<select>` attributes for the year box.
	 * @param string $sel_month   Pre-selected month '01'..'12' ('' = none).
	 * @param string $sel_year    Pre-selected year ('' = none).
	 */
	private static function render_month_year_bound( string $label, string $month_attrs, string $year_attrs, string $sel_month = '', string $sel_year = '' ): void {
		global $wp_locale;
		$current_year = (int) gmdate( 'Y' );
		?>
		<label>
			<?php echo esc_html( $label ); ?>
			<select <?php echo $month_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- attribute NAMES are code literals; each value was esc_attr'd by the caller that built this string ?>>
				<option value=""><?php esc_html_e( 'Month', 'nostalgie' ); ?></option>
				<?php for ( $mo = 1; $mo <= 12; $mo++ ) : $mv = sprintf( '%02d', $mo ); ?>
					<option value="<?php echo esc_attr( $mv ); ?>" <?php selected( $sel_month, $mv ); ?>><?php echo esc_html( $wp_locale->get_month( $mo ) ); ?></option>
				<?php endfor; ?>
			</select>
			<select <?php echo $year_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- attribute NAMES are code literals; each value was esc_attr'd by the caller that built this string ?>>
				<option value=""><?php esc_html_e( 'Year', 'nostalgie' ); ?></option>
				<?php for ( $y = $current_year; $y >= 2010; $y-- ) : ?>
					<option value="<?php echo esc_attr( (string) $y ); ?>" <?php selected( $sel_year, (string) $y ); ?>><?php echo esc_html( (string) $y ); ?></option>
				<?php endfor; ?>
			</select>
		</label>
		<?php
	}

	/**
	 * Collapsed to a single "+" until clicked — the form behind it is read once
	 * per import and never again, so leaving it open would bury the accounts it
	 * produces. `#nostalgie-status` sits OUTSIDE the collapsible body: its own
	 * `hidden` only toggles on click, not on the reload that follows a finished
	 * import (see import_result_notice()), so the caller opens the card via
	 * $open whenever there's a result to show.
	 *
	 * @param bool $open Render expanded. True when the site has no accounts yet,
	 *                   or a just-finished import has a result to report.
	 */
	private static function render_import_card( bool $open ): void {
		?>
		<li class="nostalgie-account-card nostalgie-import-card<?php echo $open ? ' is-open' : ''; ?>">
			<button type="button"
			        class="nostalgie-import-toggle"
			        aria-expanded="<?php echo $open ? 'true' : 'false'; ?>"
			        aria-controls="nostalgie-import-body"
			        aria-label="<?php esc_attr_e( 'Import an Instagram archive', 'nostalgie' ); ?>">
				<?php // Drawn in CSS, not a dashicon: a glyph sits wherever its font's metrics put it, and this one has to be dead centre in its circle. ?>
				<span class="nostalgie-import-plus" aria-hidden="true"></span>
			</button>

			<div class="nostalgie-import-body" id="nostalgie-import-body"<?php echo $open ? '' : ' hidden'; ?>>
				<h3 class="nostalgie-import-heading">
					<span class="dashicons dashicons-archive" aria-hidden="true"></span>
					<?php
					/* translators: %s: the literal ".zip" shown in a <code> tag */
					printf( esc_html__( 'Import your Instagram archive %s', 'nostalgie' ), '<code>.zip</code>' );
					?>
				</h3>

				<div class="nostalgie-import-form">
					<?php
					// A site administrator on a network gets the upload source
					// alone, with no tabs to choose between. The server refuses a
					// server path from them regardless.
					$server_source = Importer::may_use_server_paths();
					?>
					<?php if ( $server_source ) : ?>
					<nav class="nav-tab-wrapper nostalgie-source-tabs">
						<a href="#" class="nav-tab nav-tab-active" data-source="upload"><?php esc_html_e( 'Upload from this computer', 'nostalgie' ); ?></a>
						<a href="#" class="nav-tab" data-source="server"><?php esc_html_e( 'Choose a file on the server', 'nostalgie' ); ?></a>
					</nav>
					<?php endif; ?>

					<!-- Upload source -->
					<div class="nostalgie-source-pane" data-pane="upload">
						<input type="file" id="nostalgie-file" accept=".zip,application/zip" />
						<div id="nostalgie-upload-progress" class="nostalgie-bar-wrap" style="display:none;">
							<div class="nostalgie-bar"><div id="nostalgie-upload-bar" class="nostalgie-bar-fill"></div></div>
							<p id="nostalgie-upload-label" class="nostalgie-bar-label"></p>
							<p><button type="button" id="nostalgie-upload-retry" class="button" style="display:none;"><?php esc_html_e( 'Resume upload', 'nostalgie' ); ?></button></p>
						</div>
					</div>

					<!-- Server-browse source -->
					<?php if ( $server_source ) : ?>
					<div class="nostalgie-source-pane" data-pane="server" style="display:none;">
						<div class="nostalgie-browser">
							<div class="nostalgie-browser-path">
								<input type="text" id="nostalgie-browser-current" size="50"
								       placeholder="<?php echo esc_attr( untrailingslashit( ABSPATH ) ); ?>" />
								<button type="button" id="nostalgie-browser-go" class="button"><?php esc_html_e( 'Go', 'nostalgie' ); ?></button>
							</div>
							<ul id="nostalgie-browser-list" class="nostalgie-browser-list"></ul>
							<p class="nostalgie-browser-selected">
								<?php esc_html_e( 'Selected', 'nostalgie' ); ?>
								<code id="nostalgie-server-selected"><?php esc_html_e( '(none)', 'nostalgie' ); ?></code>
							</p>
						</div>
					</div>
					<?php endif; ?>

				</div>

				<?php

				// Every checkbox below renders from this. Defaults live in
				// ImportOptions::DEFAULTS and nowhere else; the boxes are persisted
				// by the import that used them (Importer::handle_init), so the page
				// comes back showing what you last ran.
				$opts = ImportOptions::all();

				?>

				<h3 class="nostalgie-import-heading nostalgie-section-heading">
					<span class="dashicons dashicons-filter" aria-hidden="true"></span>
					<?php esc_html_e( 'Filter', 'nostalgie' ); ?>
				</h3>

				<?php
				// Core's settings layout (label column, control column), so these rows
				// inherit WordPress's own spacing instead of ours. role="presentation"
				// because it lays out a form rather than presenting tabular data, which
				// is what core's own form-tables do.
				?>
				<table class="form-table" role="presentation">
					<tbody>
					<tr>
						<th scope="row"><?php esc_html_e( 'Date range', 'nostalgie' ); ?></th>
						<td>
							<label>
								<?php
								// Never disabled: build_queue()'s date window bounds posts,
								// archived posts, and stories alike (the same filter as
								// `wp nostalgie import --since/--until`).
								?>
								<input type="checkbox" id="nostalgie-date-range" />
								<?php esc_html_e( 'Only import posts from a date range', 'nostalgie' ); ?>
							</label>
							<?php
							echo wp_kses_post( self::info_note(
								'date-range',
								__( 'Comments and direct messages have no reliable per-item date and always import in full, regardless of this range.', 'nostalgie' )
							) );
							?>
							<div id="nostalgie-date-range-fields" class="nostalgie-subfeatures">
								<?php
								// The two selects combine to the YYYY / YYYY-MM parse_date_bound()
								// reads; leaving the month unset (year only) is a valid whole-year
								// bound. Rendered disabled until the checkbox above enables them.
								$render_bound = static function ( string $label, string $prefix ): void {
									$id = 'nostalgie-date-' . $prefix;
									self::render_month_year_bound(
										$label,
										'id="' . esc_attr( $id . '-month' ) . '" disabled',
										'id="' . esc_attr( $id . '-year' ) . '" disabled'
									);
								};
								$render_bound( __( 'From', 'nostalgie' ), 'since' );
								$render_bound( __( 'To', 'nostalgie' ), 'until' );
								?>
							</div>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="nostalgie-media-type"><?php esc_html_e( 'Media type', 'nostalgie' ); ?></label>
						</th>
						<td>
							<?php
							// Never disabled, same as the date range above: build_queue()'s
							// media-type filter applies to posts, carousels, and stories alike.
							?>
							<select id="nostalgie-media-type">
								<option value="" <?php selected( $opts['media_type'], '' ); ?>><?php esc_html_e( 'All media', 'nostalgie' ); ?></option>
								<option value="image" <?php selected( $opts['media_type'], 'image' ); ?>><?php esc_html_e( 'Images only', 'nostalgie' ); ?></option>
								<option value="video" <?php selected( $opts['media_type'], 'video' ); ?>><?php esc_html_e( 'Video only', 'nostalgie' ); ?></option>
							</select>
							<?php
							echo wp_kses_post( self::info_note(
								'media-type',
								__( 'A post counts as video if it contains any video at all, whether a video post, a story shot as video, or a carousel with at least one video slide. A carousel mixing photos and video is skipped whole under either filter rather than importing part of it.', 'nostalgie' )
							) );
							?>
						</td>
					</tr>
					</tbody>
				</table>

				<h3 class="nostalgie-import-heading nostalgie-section-heading">
					<span class="dashicons dashicons-admin-generic" aria-hidden="true"></span>
					<?php esc_html_e( 'More options', 'nostalgie' ); ?>
				</h3>


				<?php
				// VideoThumb (ffmpeg poster generation) runs wherever the host has
				// ffmpeg; the checkbox is disabled instead when it does not.
				$ffmpeg_available = VideoThumb::is_available();
				?>

				<table class="form-table" role="presentation">
					<tbody>
					<tr>
						<th scope="row"><?php esc_html_e( 'Video thumbnails', 'nostalgie' ); ?></th>
						<td>
							<label>
								<input type="checkbox" id="nostalgie-generate-thumbnails" <?php checked( $opts['generate_thumbnails'] && $ffmpeg_available ); ?> <?php disabled( ! $ffmpeg_available ); ?> />
								<?php esc_html_e( 'Generate video thumbnails when the import finishes', 'nostalgie' ); ?>
							</label>
							<?php
							echo wp_kses_post( self::info_note(
								'generate-thumbnails-after-import',
								__( 'The Instagram archive carries no poster frame for video, so an imported clip shows a generic icon until one is generated. Opens the same Thumbnails dialog available from an account\'s menu and fills in missing video posters for this import automatically. Dismiss it once it finishes to continue.', 'nostalgie' )
							) );
							?>
							<?php if ( ! $ffmpeg_available ) : ?>
								<p class="description"><?php esc_html_e( 'Requires ffmpeg (not installed).', 'nostalgie' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					</tbody>
				</table>

				<?php
				// Rendered here, at the foot of the options it summarizes, rather
				// than with the account-row modals above: it belongs to the Import
				// button it gates, and the notices inside it are built from the very
				// controls immediately preceding it.
				self::render_import_confirm_modal();
				?>

				<p class="submit">
					<button id="nostalgie-import-btn" class="button button-primary" disabled><?php esc_html_e( 'Import', 'nostalgie' ); ?></button>
				</p>

				<div id="nostalgie-progress" style="display:none; margin-top:1.5em;">
					<div style="background:#ddd; border-radius:3px; height:20px; width:400px; overflow:hidden;">
						<div id="nostalgie-progress-bar"
						     style="background:#0073aa; height:20px; width:0; transition:width .3s ease;"></div>
					</div>
					<p id="nostalgie-progress-label" style="margin-top:.5em; color:#555;"></p>
					<?php
					// Sits with the bar it stops, and only while that bar is
					// showing. The run ends after the work unit already under way
					// (Importer::handle_batch), so this asks rather than aborts.
					?>
					<button type="button" id="nostalgie-import-cancel" class="button"><?php esc_html_e( 'Cancel import', 'nostalgie' ); ?></button>
				</div>

				<?php
				// Populated and revealed by admin.js only when a batch completes with a
				// chunked upload still sitting on disk (handle_batch's 'temp_zip'; a
				// server-browsed path never has one). An inline yes/no in place of
				// window.confirm(), so the answer sits right below the bar that just
				// filled in rather than in a native alert box.
				?>
				<div id="nostalgie-delete-upload-prompt" class="nostalgie-delete-upload-prompt" hidden>
					<p id="nostalgie-delete-upload-text"></p>
					<button type="button" class="button button-primary" data-answer="yes"><?php esc_html_e( 'Yes, delete it', 'nostalgie' ); ?></button>
					<button type="button" class="button" data-answer="no"><?php esc_html_e( 'No, keep it', 'nostalgie' ); ?></button>
				</div>

			</div>

			<div id="nostalgie-status">
				<?php echo wp_kses_post( self::import_result_notice() ); ?>
			</div>
		</li>
		<?php
	}

	/**
	 * Reads the query args admin.js redirects to after an import, since the
	 * reload that refreshes the account cards also wipes any notice JS had
	 * drawn (the same pattern as core's `?settings-updated=true`).
	 *
	 * POST: '' when the args are absent.
	 */
	private static function import_result_notice(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['imported'] ) ) {
			return '';
		}
		$imported = absint( $_GET['imported'] );
		$skipped  = [
			'stories'  => absint( $_GET['skipped_stories'] ?? 0 ),
			'threads'  => absint( $_GET['skipped_threads'] ?? 0 ),
			'comments' => absint( $_GET['skipped_comments'] ?? 0 ),
		];
		// Items the server could not get through at all, distinct from skipped.
		$failed = absint( $_GET['failed'] ?? 0 );
		// Stopped on request with items left over, as opposed to a run that
		// reached the end of its queue.
		$cancelled = ! empty( $_GET['cancelled'] );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$text = esc_html( sprintf(
			$cancelled
				/* translators: %s: number of imported items */
				? _n( 'Import cancelled. %s item imported.', 'Import cancelled. %s items imported.', $imported, 'nostalgie' )
				/* translators: %s: number of imported items */
				: _n( 'Import complete. %s item imported.', 'Import complete. %s items imported.', $imported, 'nostalgie' ),
			number_format_i18n( $imported )
		) );

		// The rest of the export is still in the queue's ZIP, and nothing that
		// landed was rolled back, so say what the next step is: re-running skips
		// what already imported by duplicate detection.
		if ( $cancelled ) {
			$text .= ' ' . esc_html__( 'Everything imported so far has been kept. Run the import again to carry on from where it stopped.', 'nostalgie' );
		}

		// Stories/threads/comments this import skipped; all zero when the archive
		// was imported in full, which is the case that gets no teaser at all.
		$extras = [];
		if ( $skipped['stories'] ) {
			/* translators: %s: number of stories */
			$extras[] = sprintf( _n( '%s story', '%s stories', $skipped['stories'], 'nostalgie' ), number_format_i18n( $skipped['stories'] ) );
		}
		if ( $skipped['threads'] ) {
			/* translators: %s: number of message threads */
			$extras[] = sprintf( _n( '%s message thread', '%s message threads', $skipped['threads'], 'nostalgie' ), number_format_i18n( $skipped['threads'] ) );
		}
		if ( $skipped['comments'] ) {
			/* translators: %s: number of comments */
			$extras[] = sprintf( _n( '%s comment', '%s comments', $skipped['comments'], 'nostalgie' ), number_format_i18n( $skipped['comments'] ) );
		}

		// teaser_action() carries a link, so it is appended as already-escaped
		// HTML after everything else has been escaped as text.
		if ( $extras ) {
			$text .= ' ' . esc_html( sprintf(
				/* translators: %s: a list like "12 stories, 3 message threads" */
				__( 'Your archive also contains %s.', 'nostalgie' ),
				implode( ', ', $extras )
			) ) . ' ' . self::teaser_action();
		}

		// Named in the server's error log rather than here: only counts cross the
		// wire, and the filenames are of no use without the error beside them.
		if ( $failed ) {
			$text .= ' ' . esc_html( sprintf(
				/* translators: %s: number of items that could not be imported */
				_n(
					'%s item could not be imported and was skipped; your server error log names it.',
					'%s items could not be imported and were skipped; your server error log names them.',
					$failed,
					'nostalgie'
				),
				number_format_i18n( $failed )
			) );
		}

		$class = ( $failed || $cancelled ) ? 'notice-warning' : 'notice-success';

		return '<div class="notice ' . $class . ' is-dismissible"><p>' . $text . '</p></div>';
	}

	/**
	 * The single Nostalgie admin screen (slug `nostalgie`). One page split into
	 * in-page tabs ("subsettings"): Accounts (list + import), Premium, and
	 * Environment (the full environment/capability report, Diagnostics::render).
	 */
	public static function render_main(): void {
		// The Environment tab keeps the slug `diagnostics`: it is what any bookmark
		// or existing link points at, and the class behind it is still Diagnostics.
		// Only the label changed.
		$tabs = [
			'accounts'    => __( 'Accounts', 'nostalgie' ),
			'premium'     => __( 'Premium', 'nostalgie' ),
			'diagnostics' => __( 'Environment', 'nostalgie' ),
		];

		// Read-only tab selection (GET navigation, no state change → no nonce).
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which settings tab to render, on a bookmarkable admin URL; changes no state and cannot carry a nonce.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'accounts';
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'accounts';
		}
		?>
		<div class="wrap" id="nostalgie-wrap">
			<h1 class="nostalgie-title">
				<img src="<?php echo esc_url( NOSTALGIE_URL . 'assets/title.png' ); ?>"
				     alt="<?php esc_attr_e( 'Nostalgie', 'nostalgie' ); ?>" draggable="false" />
			</h1>

			<nav class="nav-tab-wrapper nostalgie-settings-tabs">
				<?php foreach ( $tabs as $slug => $label ) : ?>
					<a href="<?php echo esc_url( add_query_arg( [ 'page' => 'nostalgie', 'tab' => $slug ], admin_url( 'admin.php' ) ) ); ?>"
					   class="nav-tab<?php echo $tab === $slug ? ' nav-tab-active' : ''; ?>">
						<?php echo esc_html( $label ); ?>
					</a>
				<?php endforeach; ?>
			</nav>

			<?php
			switch ( $tab ) {
				case 'premium':
					self::render_premium_tab();
					break;
				case 'diagnostics':
					Diagnostics::render();
					break;
				default:
					self::render_accounts_tab();
					break;
			}
			?>
		</div>
		<?php
	}

	/**
	 * Per-account settings live on each account's card under Accounts, since two
	 * accounts on one install can be configured differently.
	 */
	private static function render_premium_tab(): void {
		self::render_pro_pitch();
	}

	/**
	 * POST: a screenshot renders only when assets/pro/<name>.png is actually
	 * present, so an empty tree shows none rather than a broken image.
	 */
	private static function render_pro_pitch(): void {
		$points = [
			[
				'icon'  => 'dashicons-grid-view',
				'title' => __( 'A feed on your own site', 'nostalgie' ),
				'body'  => __( 'Your whole archive in one place, scrolling the way it used to (carousels and video included).', 'nostalgie' ),
			],
			[
				'icon'  => 'dashicons-archive',
				'title' => __( 'Stories and messages', 'nostalgie' ),
				'body'  => __( 'Your export already contains them. Pro imports them alongside your posts.', 'nostalgie' ),
			],
			[
				'icon'  => 'dashicons-search',
				'title' => __( 'Search your account', 'nostalgie' ),
				'body'  => __( 'One search box across captions, tagged places and your messages.', 'nostalgie' ),
			],
			[
				'icon'  => 'dashicons-location-alt',
				'title' => __( 'A map of your photos', 'nostalgie' ),
				'body'  => __( 'Pro keeps the coordinates behind your photos and locates the untagged ones, turning years of posting into pins you can explore.', 'nostalgie' ),
			],
			[
				'icon'  => 'dashicons-calendar-alt',
				'title' => __( 'Filters and On this day', 'nostalgie' ),
				'body'  => __( 'Browse by date, and rediscover what you posted on this day in years gone by.', 'nostalgie' ),
			],
			[
				'icon'  => 'dashicons-groups',
				'title' => __( 'A feed per account', 'nostalgie' ),
				'body'  => __( 'Every account you import gets its own feed, public or private as you choose.', 'nostalgie' ),
			],
		];
		?>
		<h2><?php esc_html_e( 'Nostalgie Pro', 'nostalgie' ); ?></h2>

		<?php
		// The reader's own numbers open the page, ahead of the lead, so the lead
		// has something concrete to hand off from and never has to work up to the
		// case on its own. On an install with nothing imported it simply doesn't
		// render and the lead opens instead.
		$holdings = self::pro_pitch_holdings();
		if ( $holdings !== '' ) :
			?>
			<p class="nostalgie-pro-holdings"><?php echo esc_html( $holdings ); ?></p>
		<?php endif; ?>

		<p class="nostalgie-pro-lead">
			<?php esc_html_e( 'Nostalgie imports your posts and lets you place them in a page. Everything below is what Nostalgie Pro adds.', 'nostalgie' ); ?>
		</p>

		<div class="nostalgie-pro-points">
			<?php foreach ( $points as $point ) : ?>
				<div class="nostalgie-pro-point">
					<h3>
						<span class="dashicons <?php echo esc_attr( $point['icon'] ); ?>" aria-hidden="true"></span>
						<?php echo esc_html( $point['title'] ); ?>
					</h3>
					<p><?php echo esc_html( $point['body'] ); ?></p>
				</div>
			<?php endforeach; ?>
		</div>

		<?php

		$shots = [
			'feed'   => __( 'The feed, showing an imported archive.', 'nostalgie' ),
			'map'    => __( 'The map, with each geotagged post pinned where it was taken.', 'nostalgie' ),
			'search' => __( 'Search results across captions, places and messages.', 'nostalgie' ),
		];
		$present = [];
		foreach ( $shots as $name => $caption ) {
			if ( file_exists( NOSTALGIE_DIR . 'assets/pro/' . $name . '.png' ) ) {
				$present[ $name ] = $caption;
			}
		}
		?>
		<?php if ( $present ) : ?>
			<div class="nostalgie-pro-shots">
				<?php foreach ( $present as $name => $caption ) : ?>
					<figure>
						<img src="<?php echo esc_url( NOSTALGIE_URL . 'assets/pro/' . $name . '.png' ); ?>"
						     alt="<?php echo esc_attr( $caption ); ?>" />
						<figcaption><?php echo esc_html( $caption ); ?></figcaption>
					</figure>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>

		<p class="nostalgie-pro-cta">
			<a class="button button-primary button-hero"
			   href="<?php echo esc_url( self::purchase_url() ); ?>"
			   target="_blank" rel="noopener noreferrer">
				<?php esc_html_e( 'See what Nostalgie Pro adds', 'nostalgie' ); ?>
			</a>
		</p>

		<?php
		// Says the re-run is what fills things in, not an automatic backfill:
		// promising a self-filling map would be an unkept promise on first load.
		?>
		<p class="nostalgie-pro-note">
			<?php esc_html_e( 'Upgrading keeps everything you have already imported. Run the import once more afterwards and the stories, messages and coordinates still in the ZIP fill in around it. Every account starts private, so nothing reaches a visitor until you say so.', 'nostalgie' ); ?>
		</p>
		<?php
	}

	/**
	 * POST: '' when nothing is imported yet. A count, and nothing else — never
	 * append a claim about what this edition cannot do with those posts: the
	 * Media Library lists every imported file and the block picker searches
	 * them, so "no way to see them" is false and disprovable in one click.
	 */
	private static function pro_pitch_holdings(): string {
		$stats = self::account_stats();
		// Every imported item, since posts/reels/stories are disjoint counts.
		$posts = (int) array_sum( array_merge(
			array_column( $stats, 'posts' ),
			array_column( $stats, 'reels' ),
			array_column( $stats, 'stories' )
		) );
		if ( $posts < 1 ) {
			return '';
		}

		$firsts = array_filter( array_column( $stats, 'first' ) );
		$range  = self::stats_date_range(
			$firsts ? (int) min( $firsts ) : 0,
			(int) max( array_column( $stats, 'last' ) )
		);

		if ( $range === '' ) {
			return sprintf(
				/* translators: %s: number of imported posts, already formatted */
				_n(
					'This site holds %s imported post.',
					'This site holds %s imported posts.',
					$posts,
					'nostalgie'
				),
				number_format_i18n( $posts )
			);
		}

		return sprintf(
			/* translators: 1: number of imported posts, already formatted, 2: the span they cover, e.g. "Mar 2011 – Aug 2024" */
			_n(
				'This site holds %1$s imported post, from %2$s.',
				'This site holds %1$s imported posts spanning %2$s.',
				$posts,
				'nostalgie'
			),
			number_format_i18n( $posts ),
			$range
		);
	}

}
