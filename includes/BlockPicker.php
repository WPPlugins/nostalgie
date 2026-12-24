<?php
namespace Nostalgie;

/**
 * Browse/search backend for the [nostalgie] block's media picker, over admin-ajax.
 *
 * POST: every returned thumbnail is a gated URL via Shortcode::media_url(), never a raw
 * uploads path.
 */
class BlockPicker {

	/** AJAX action + nonce action for the picker. */
	public const ACTION = 'nostalgie_pick';

	/** Page size: default, and the ceiling a caller may request. */
	public const DEFAULT_LIMIT = 24;
	public const MAX_LIMIT     = 60;

	/** POST: caps owner_lookup_sql's OR chain — parse_refs() truncates any longer `id=` list. */
	public const MAX_REFS = 50;

	/** `edit_posts`, matching Abilities::can_find_post() so the two surfaces never disagree on who may ask. */
	public static function can_pick(): bool {
		return current_user_can( 'edit_posts' );
	}

	/**
	 * PRE: called on `enqueue_block_editor_assets` (fires only where the block editor loads,
	 * unlike `init`). POST: no-op when `can_pick()` is false — the editor script then finds no
	 * `window.nostalgieBlock` and falls back to its manual reference fields.
	 */
	public static function localize(): void {
		if ( ! self::can_pick() ) {
			return;
		}
		wp_localize_script( 'nostalgie-media-editor-script', 'nostalgieBlock', self::editor_config() );
	}

	public static function editor_config(): array {
		return [
			'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
			'nonce'    => wp_create_nonce( self::ACTION ),
			'accounts' => self::accounts(),
			'perPage'  => self::DEFAULT_LIMIT,
		];
	}

	/** Account names for the picker's dropdown, scoped to MediaVisibility so no offered account returns empty. */
	public static function accounts(): array {
		return MediaVisibility::browsable_account_names();
	}

	/* ---------------------------------------------------------------------
	 * AJAX
	 * ------------------------------------------------------------------ */

	/**
	 * `wp_ajax_nostalgie_pick`. PRE: `mode` is `posts` (browse/search, default), `media` (one
	 * post's items, carousel order) or `owner` (the post an `id=` list came from).
	 */
	public static function handle_ajax(): void {
		if ( ! check_ajax_referer( self::ACTION, false, false ) ) {
			wp_send_json_error( [ 'message' => __( 'Your session expired. Reload the editor and try again.', 'nostalgie' ) ], 403 );
		}
		if ( ! self::can_pick() ) {
			wp_send_json_error( [ 'message' => __( 'You are not allowed to browse imported media.', 'nostalgie' ) ], 403 );
		}

		$account = isset( $_POST['account'] ) ? sanitize_text_field( wp_unslash( $_POST['account'] ) ) : '';
		$mode    = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'posts';

		// POST: $scope threaded into every query below; a requested `account` outside it
		// returns empty rather than serving as its own authorization.
		$scope = MediaVisibility::browsable_accounts();

		if ( $mode === 'media' ) {
			$ref = isset( $_POST['post'] ) ? sanitize_text_field( wp_unslash( $_POST['post'] ) ) : '';
			wp_send_json_success( self::media_payload( $ref, $account, $scope ) );
		}

		if ( $mode === 'owner' ) {
			$raw = isset( $_POST['ids'] ) ? sanitize_text_field( wp_unslash( $_POST['ids'] ) ) : '';
			wp_send_json_success( self::owner_payload( self::parse_refs( $raw ), $account, $scope ) );
		}

		$query  = isset( $_POST['q'] ) ? sanitize_text_field( wp_unslash( $_POST['q'] ) ) : '';
		// PRE: null, not 0, means "absent" — clamp_limit()/clamp_offset() treat null as
		// default; absint() would turn a missing param into 0 instead.
		$limit  = self::clamp_limit(
			isset( $_POST['limit'] ) ? sanitize_text_field( wp_unslash( $_POST['limit'] ) ) : null
		);
		$offset = self::clamp_offset(
			isset( $_POST['offset'] ) ? sanitize_text_field( wp_unslash( $_POST['offset'] ) ) : null
		);

		wp_send_json_success( self::posts_payload( $query, $account, $limit, $offset, $scope ) );
	}

	/* ---------------------------------------------------------------------
	 * Payloads
	 * ------------------------------------------------------------------ */

	/**
	 * PRE: empty `$query` browses (newest first, paged); non-empty searches
	 * captions/hashtags/places via PostSearch, the shared engine behind the
	 * find-post ability and the REST search (no offset — search doesn't page).
	 */
	private static function posts_payload( string $query, string $account, int $limit, int $offset, ?array $scope = null ): array {
		global $wpdb;

		// Same convention as REST list/search and Abilities::find_post: hidden posts
		// visible only to edit_others_posts.
		$include_hidden = current_user_can( 'edit_others_posts' );
		$search         = trim( $query ) !== '';

		// POST: one extra row kept to learn whether another page exists, avoiding a
		// second COUNT query.
		if ( $search ) {
			// Base admin tool, same posture as the find-post ability: place names
			// always searchable, no location suppressor. Relevance-ranked rows.
			$rows = PostSearch::ranked_rows( trim( $query ), $account, $include_hidden, $scope, true, false );
		} else {
			[ $sql, $params ] = self::browse_sql( $wpdb->prefix, $account, $limit + 1, $offset, $include_hidden, $scope );
			$rows = (array) $wpdb->get_results( $wpdb->prepare( $sql, ...$params ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql comes from self::browse_sql(), which assembles it from literal SQL fragments + %i/%s/%d placeholders only; values ride in $params and are bound by prepare()
		}

		$has_more = count( $rows ) > $limit;
		if ( $has_more ) {
			array_splice( $rows, $limit );
		}

		$thumbs = self::first_media_thumbs( array_map( static fn( $r ) => (int) $r->id, $rows ) );

		$posts = [];
		foreach ( $rows as $row ) {
			$posts[] = self::shape_post_row(
				$row,
				$thumbs[ (int) $row->id ] ?? null,
				self::format_date( (int) $row->taken_at )
			);
		}

		return [
			'posts'    => $posts,
			'hasMore'  => $has_more && ! $search,
			'searched' => $search,
		];
	}

	/** One post's media items, in carousel order, each with a gated thumbnail. */
	private static function media_payload( string $ref, string $account, ?array $scope = null ): array {
		global $wpdb;
		$p = $wpdb->prefix;
		$post_media_table = $p . 'nostalgie_post_media';

		[ $sql, $params ] = self::post_lookup_sql( $p, $ref, $account, $scope );

		$post = $wpdb->get_row( $wpdb->prepare( $sql, ...$params ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql comes from self::post_lookup_sql(), which assembles it from literal SQL fragments + %i/%s placeholders only; values ride in $params and are bound by prepare()
		if ( ! $post ) {
			return [ 'post' => null, 'items' => [] ];
		}

		$rows = (array) $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			'SELECT uri, type, attachment_id, width, height
			 FROM %i
			 WHERE post_id = %d ORDER BY sort_order, id',
			$post_media_table,
			(int) $post->id
		) );

		$items = [];
		foreach ( $rows as $row ) {
			$items[] = self::shape_media_row( $row, self::thumb_url( (int) $row->attachment_id ) );
		}

		return [
			'post'  => self::shape_post_row(
				$post,
				// Post's tile reuses its first item's thumbnail (already resolved above) — no extra query.
				$items[0]['thumbnail'] ?? null,
				self::format_date( (int) $post->taken_at )
			),
			'items' => $items,
		];
	}

	/**
	 * POST: `post` is null whenever `$refs` spans more than one post — `id=` is an ordered list
	 * with no guaranteed shared parent, so "no single owner" is a valid answer, not an error.
	 * `matched` is how many of `$refs` the returned post actually owns (vs. its `media_count`).
	 *
	 * @param string[] $refs
	 */
	private static function owner_payload( array $refs, string $account, ?array $scope = null ): array {
		global $wpdb;

		if ( empty( $refs ) ) {
			return [ 'post' => null, 'matched' => 0 ];
		}

		[ $sql, $params ] = self::owner_lookup_sql( $wpdb->prefix, $refs, $account, $scope );

		$rows = (array) $wpdb->get_results( $wpdb->prepare( $sql, ...$params ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql comes from self::owner_lookup_sql(), which assembles it from literal SQL fragments + %i/%s placeholders only; values ride in $params and are bound by prepare()

		// POST: >1 row means refs straddle posts — the query caps at 2, enough to tell
		// "one" from "more than one".
		if ( count( $rows ) !== 1 ) {
			return [ 'post' => null, 'matched' => 0 ];
		}

		$row = $rows[0];

		return [
			// No thumbnail: a yes/no answer in a settings panel, not a browsing surface —
			// skips the extra query and gated-URL minting.
			'post'    => self::shape_post_row( $row, null, self::format_date( (int) $row->taken_at ) ),
			'matched' => (int) $row->matched,
		];
	}

	/**
	 * POST: trimmed, de-duped (a repeated ref must count once, or a partial selection could
	 * read as complete), capped at MAX_REFS.
	 *
	 * @return string[]
	 */
	public static function parse_refs( string $raw ): array {
		$refs = [];
		foreach ( explode( ',', $raw ) as $part ) {
			$ref = trim( $part );
			if ( $ref !== '' && ! in_array( $ref, $refs, true ) ) {
				$refs[] = $ref;
			}
		}
		return array_slice( $refs, 0, self::MAX_REFS );
	}

	/**
	 * PRE: matches `basename LIKE '<ref>.%'`, exactly Shortcode::media_ids_from_refs, so the
	 * picker and renderer never disagree on which item a ref names. `LIMIT 2` — the caller
	 * only needs "one owner vs. several", not every post behind a 50-item list.
	 *
	 * @param string[] $refs
	 * @return array{0:string,1:array} [ sql, params ]
	 */
	public static function owner_lookup_sql( string $prefix, array $refs, string $account, ?array $scope = null ): array {
		$post_media_table = $prefix . 'nostalgie_post_media';
		$posts_table      = $prefix . 'nostalgie_posts';

		$likes  = [];
		$params = [];
		foreach ( $refs as $ref ) {
			$likes[]  = 'm.basename LIKE %s';
			$params[] = PostSearch::esc_like( $ref ) . '.%';
		}

		$where = '( ' . implode( ' OR ', $likes ) . ' )';
		if ( $account !== '' ) {
			$where   .= ' AND p.account = %s';
			$params[] = $account;
		}

		[ $scope_sql, $scope_params ] = MediaVisibility::in_clause( 'p.account', $scope );
		if ( $scope_sql !== '' ) {
			$where .= ' AND ' . $scope_sql;
			array_push( $params, ...$scope_params );
		}

		$sql = "SELECT p.id, p.account, p.source_uri, p.caption, p.taken_at, p.format,
		               ( SELECT COUNT(*) FROM %i m2 WHERE m2.post_id = p.id ) AS media_count,
		               COUNT(DISTINCT m.id) AS matched
		        FROM %i m
		        JOIN %i p ON p.id = m.post_id
		        WHERE $where
		        GROUP BY p.id
		        ORDER BY p.id
		        LIMIT 2";

		return [ $sql, array_merge( [ $post_media_table, $post_media_table, $posts_table ], $params ) ];
	}

	/**
	 * POST: post id → gated thumbnail URL for its first media item; one query for the whole
	 * page, not one per row.
	 *
	 * @param int[] $post_ids
	 * @return array<int,string>
	 */
	private static function first_media_thumbs( array $post_ids ): array {
		if ( empty( $post_ids ) ) {
			return [];
		}

		global $wpdb;
		$post_media_table = $wpdb->prefix . 'nostalgie_post_media';
		$placeholders     = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $placeholders is array_fill()'d '%d' tokens only; the values themselves are bound below via prepare()'s variadic args
		$rows             = (array) $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached. the IN() list is array_fill()'d %d placeholders bound by prepare() (never raw values), which the sniff can neither prepare nor count
			"SELECT post_id, attachment_id FROM %i
			 WHERE post_id IN ($placeholders) AND attachment_id > 0
			 ORDER BY post_id, sort_order, id",
			$post_media_table,
			...array_map( 'intval', $post_ids )
		) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$out = [];
		foreach ( $rows as $row ) {
			$pid = (int) $row->post_id;
			if ( isset( $out[ $pid ] ) ) {
				continue; // first item per post wins (ORDER BY above)
			}
			$url = self::thumb_url( (int) $row->attachment_id );
			if ( $url !== null ) {
				$out[ $pid ] = $url;
			}
		}
		return $out;
	}

	/**
	 * POST: gated thumbnail URL, or null when none can be built. Images resolve `thumbnail`;
	 * videos resolve the ffmpeg poster (VideoThumb::SIZE) when one exists, else null (the
	 * editor draws a placeholder tile).
	 */
	private static function thumb_url( int $aid ): ?string {
		if ( $aid <= 0 ) {
			return null;
		}

		if ( wp_attachment_is_image( $aid ) ) {
			$url = Shortcode::media_url( $aid, 'thumbnail' );
			return $url !== '' ? $url : null;
		}

		$meta = wp_get_attachment_metadata( $aid );
		if ( empty( $meta['sizes'][ VideoThumb::SIZE ] ) ) {
			return null;
		}
		$url = Shortcode::media_url( $aid, VideoThumb::SIZE );
		return $url !== '' ? $url : null;
	}

	/** Localized date for a post card, in the site's own date format. */
	private static function format_date( int $taken_at ): string {
		if ( $taken_at <= 0 ) {
			return '';
		}
		return (string) wp_date( (string) get_option( 'date_format' ), $taken_at );
	}

	/* ---------------------------------------------------------------------
	 * Pure logic, no WordPress. Exercised by tests/BlockPickerTest.php.
	 * ------------------------------------------------------------------ */

	/** Clamp a caller-supplied page size into [1, MAX_LIMIT]. */
	public static function clamp_limit( $limit ): int {
		if ( $limit === null || $limit === '' ) {
			return self::DEFAULT_LIMIT;
		}
		return max( 1, min( self::MAX_LIMIT, (int) $limit ) );
	}

	/** Clamp a caller-supplied offset to a non-negative integer. */
	public static function clamp_offset( $offset ): int {
		return max( 0, (int) $offset );
	}

	/**
	 * PRE: selects the columns shape_post_row() reads, so posts_payload() shapes
	 * a browse row and a PostSearch row alike. `$scope` (tier-permitted accounts,
	 * null = unscoped, [] = none) is separate from `$account` (the caller
	 * narrowing to one of them).
	 *
	 * @param  array<int,string>|null $scope
	 * @return array{0:string,1:array} [ sql, params ]
	 */
	public static function browse_sql(
		string $prefix,
		string $account,
		int $limit,
		int $offset,
		bool $include_hidden,
		?array $scope = null
	): array {
		$post_media_table = $prefix . 'nostalgie_post_media';
		$posts_table      = $prefix . 'nostalgie_posts';

		$where  = [ 'p.archived = 0' ];
		$params = [];

		if ( ! $include_hidden ) {
			$where[] = 'p.hidden = 0';
		}
		if ( $account !== '' ) {
			$where[]  = 'p.account = %s';
			$params[] = $account;
		}

		[ $scope_sql, $scope_params ] = MediaVisibility::in_clause( 'p.account', $scope );
		if ( $scope_sql !== '' ) {
			$where[] = $scope_sql;
			array_push( $params, ...$scope_params );
		}

		$params[] = $limit;
		$params[] = $offset;

		$sql = "SELECT p.id, p.account, p.source_uri, p.caption, p.taken_at, p.format,
		               ( SELECT COUNT(*) FROM %i m WHERE m.post_id = p.id ) AS media_count
		        FROM %i p
		        WHERE " . implode( ' AND ', $where ) . '
		        ORDER BY p.taken_at DESC, p.id DESC
		        LIMIT %d OFFSET %d';

		return [ $sql, array_merge( [ $post_media_table, $posts_table ], $params ) ];
	}

	/**
	 * PRE: `$ref` matches `source_uri` (the stable fbid, never the local id) exactly or with
	 * an extension, mirroring Shortcode::post_media_ids so the picker and renderer never
	 * disagree.
	 *
	 * @return array{0:string,1:array} [ sql, params ]
	 */
	public static function post_lookup_sql( string $prefix, string $ref, string $account, ?array $scope = null ): array {
		$post_media_table = $prefix . 'nostalgie_post_media';
		$posts_table      = $prefix . 'nostalgie_posts';

		$where  = '( p.source_uri = %s OR p.source_uri LIKE %s )';
		$params = [ $ref, PostSearch::esc_like( $ref ) . '.%' ];

		if ( $account !== '' ) {
			$where   .= ' AND p.account = %s';
			$params[] = $account;
		}

		[ $scope_sql, $scope_params ] = MediaVisibility::in_clause( 'p.account', $scope );
		if ( $scope_sql !== '' ) {
			$where .= ' AND ' . $scope_sql;
			array_push( $params, ...$scope_params );
		}

		$sql = "SELECT p.id, p.account, p.source_uri, p.caption, p.taken_at, p.format,
		               ( SELECT COUNT(*) FROM %i m WHERE m.post_id = p.id ) AS media_count
		        FROM %i p
		        WHERE $where
		        ORDER BY p.id LIMIT 1";

		return [ $sql, array_merge( [ $post_media_table, $posts_table ], $params ) ];
	}

	/**
	 * POST: `media_id` is the stable fbid (pathinfo(source_uri, FILENAME)), the exact value
	 * the block writes into `post=`. Wider than Abilities' shape by exactly one field,
	 * `thumbnail` (gated, see thumb_url) — no coordinates, place name, comment, or DM content.
	 */
	public static function shape_post_row( object $row, ?string $thumb, string $date = '' ): array {
		$media_id = pathinfo( (string) $row->source_uri, PATHINFO_FILENAME );

		return [
			'media_id'    => $media_id,
			'account'     => (string) $row->account,
			'caption'     => Abilities::excerpt( (string) ( $row->caption ?? '' ), 120 ),
			'taken_at'    => (int) ( $row->taken_at ?? 0 ),
			'date'        => $date,
			'format'      => (string) ( $row->format ?? '' ),
			'media_count' => (int) ( $row->media_count ?? 0 ),
			'thumbnail'   => $thumb,
		];
	}

	/** POST: `media_id` addresses the ITEM (uri basename, the `id=` value) — shape_post_row's addresses the POST. */
	public static function shape_media_row( object $row, ?string $thumb ): array {
		return [
			'media_id'  => pathinfo( (string) $row->uri, PATHINFO_FILENAME ),
			'type'      => (string) ( $row->type ?? 'photo' ),
			'width'     => (int) ( $row->width ?? 0 ),
			'height'    => (int) ( $row->height ?? 0 ),
			'thumbnail' => $thumb,
		];
	}
}
