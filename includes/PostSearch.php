<?php
namespace Nostalgie;

/**
 * Shared post-search engine behind the find-post ability, the REST search, and
 * the block media picker. Both editions. `ranked_rows()` returns raw `p.*` rows
 * ordered by relevance; callers shape them and apply their own cap.
 *
 * Two policy flags, never decided here: `$search_places` (run the place legs at
 * all) and `$gate_location_hidden` (a per-post hidden location also suppresses
 * its place). `candidate_sql()` is pure and testable; `ranked_rows()` is the
 * WP-bound fetch → gather → score. The place policy and ranking are specified in
 * the internal search reference.
 */
class PostSearch {

	/** Ceiling on candidate rows fetched for ranking, before a caller's own limit. */
	public const CANDIDATE_CAP = 500;

	/**
	 * Normalize a query into the hashtag form matched against
	 * nostalgie_hashtags.name: leading '#' stripped and lowercased (hashtags are
	 * stored lowercase).
	 */
	public static function hashtag_term( string $query ): string {
		return strtolower( ltrim( trim( $query ), '#' ) );
	}

	/**
	 * Escape a string for a LIKE pattern. Mirrors wpdb::esc_like() exactly, so
	 * this class stays loadable and testable without WordPress.
	 */
	public static function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}

	/**
	 * Ranked candidate rows, most relevant first. Raw `p.*` (plus `place_value`,
	 * `place_desc`, `media_count`, `_score`), capped at CANDIDATE_CAP; the caller
	 * slices to its own limit and shapes.
	 *
	 * @param  array<int,string>|null $scope
	 * @return array<int,object>
	 */
	public static function ranked_rows(
		string $query,
		string $account,
		bool $include_hidden,
		?array $scope,
		bool $search_places,
		bool $gate_location_hidden
	): array {
		global $wpdb;
		[ $sql, $params ] = self::candidate_sql(
			$wpdb->prefix,
			$query,
			$account,
			$include_hidden,
			$scope,
			$search_places,
			$gate_location_hidden
		);
		$rows = (array) $wpdb->get_results( $wpdb->prepare( $sql, ...$params ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- candidate_sql() assembles literal SQL + %i/%s/%d placeholders only; values ride in $params and are bound by prepare()

		return self::rank( $query, $rows );
	}

	/**
	 * Matching post ids in relevance order, for a caller that constrains another
	 * query (e.g. the Media Library attachment query) to these posts rather than
	 * shaping the rows itself.
	 *
	 * @param  array<int,string>|null $scope
	 * @return array<int,int>
	 */
	public static function ranked_ids(
		string $query,
		string $account,
		bool $include_hidden,
		?array $scope,
		bool $search_places,
		bool $gate_location_hidden
	): array {
		$rows = self::ranked_rows( $query, $account, $include_hidden, $scope, $search_places, $gate_location_hidden );
		return array_map( static fn( $row ) => (int) $row->id, $rows );
	}

	/**
	 * The RECALL query and its prepare() params. Selects `p.*` (caller shapes it)
	 * plus ranker-only `place_value`/`place_desc` and a `media_count`; capped at
	 * CANDIDATE_CAP, `taken_at DESC`. Place legs (name/alias/description, the
	 * two-hop alias walk, `inferred = 0`) run only when `$search_places`;
	 * `$gate_location_hidden` then adds `AND p.location_hidden = 0` to them.
	 * `$account` narrows to one account; `$scope` is the media-tier set
	 * (null = unscoped, [] = nothing).
	 *
	 * @param  array<int,string>|null $scope
	 * @return array{0:string,1:array} [ sql, params ]
	 */
	public static function candidate_sql(
		string $prefix,
		string $query,
		string $account,
		bool $include_hidden,
		?array $scope,
		bool $search_places,
		bool $gate_location_hidden
	): array {
		$post_media_table    = $prefix . 'nostalgie_post_media';
		$posts_table         = $prefix . 'nostalgie_posts';
		$post_hashtags_table = $prefix . 'nostalgie_post_hashtags';
		$hashtags_table      = $prefix . 'nostalgie_hashtags';
		$place_names_table   = $prefix . 'nostalgie_place_names';
		$place_aliases_table = $prefix . 'nostalgie_place_aliases';

		$caption_like = '%' . self::esc_like( trim( $query ) ) . '%';
		$hashtag_like = '%' . self::esc_like( self::hashtag_term( $query ) ) . '%';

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

		// Legs, columns, joins and %i params emit together, so identifier order
		// stays aligned whether or not places run.
		$place_cols   = 'NULL AS place_value, NULL AS place_desc';
		$place_join   = '';
		$place_expr   = '';
		$place_tables = [];
		if ( $search_places ) {
			$hidden_gate  = $gate_location_hidden ? ' AND p.location_hidden = 0' : '';
			$place_cols   = 'pn.value AS place_value, pn.description AS place_desc';
			$place_join   = "LEFT JOIN %i pn
			                        ON pn.id = p.location_name_id AND pn.inferred = 0$hidden_gate
			                 LEFT JOIN %i ps
			                        ON ps.name_id = p.location_name_id$hidden_gate
			                 LEFT JOIN %i pb ON pb.cluster_id = ps.cluster_id
			                 LEFT JOIN %i an
			                        ON an.id = pb.name_id AND an.inferred = 0";
			$place_expr   = ' OR pn.value LIKE %s OR an.value LIKE %s OR pn.description LIKE %s';
			$place_tables = [ $place_names_table, $place_aliases_table, $place_aliases_table, $place_names_table ];
		}

		$where[]  = "( p.caption LIKE %s OR h.name LIKE %s$place_expr )";
		$params[] = $caption_like; // p.caption
		$params[] = $hashtag_like; // h.name
		if ( $search_places ) {
			$params[] = $caption_like; // pn.value
			$params[] = $caption_like; // an.value
			$params[] = $caption_like; // pn.description
		}

		$params[] = self::CANDIDATE_CAP;

		$sql = "SELECT DISTINCT p.*, $place_cols,
		               ( SELECT COUNT(*) FROM %i m WHERE m.post_id = p.id ) AS media_count
		        FROM %i p
		        LEFT JOIN %i ph ON ph.post_id = p.id
		        LEFT JOIN %i h ON h.id = ph.hashtag_id
		        $place_join
		        WHERE " . implode( ' AND ', $where ) . '
		        ORDER BY p.taken_at DESC
		        LIMIT %d';

		// %i params in the exact order the placeholders appear: media (subquery),
		// posts, post_hashtags, hashtags, then the four place tables when present.
		$table_params = array_merge(
			[ $post_media_table, $posts_table, $post_hashtags_table, $hashtags_table ],
			$place_tables
		);

		return [ $sql, array_merge( $table_params, $params ) ];
	}

	/**
	 * Score rows and sort by relevance, ties broken by recency. The place field
	 * scores only where `place_value` survived suppression (null → no place or
	 * description score, aliases not fetched), so a gated-off place stays unscored.
	 *
	 * @param  array<int,object> $rows
	 * @return array<int,object>
	 */
	public static function rank( string $query, array $rows ): array {
		if ( ! $rows ) {
			return [];
		}
		$hashtag_map = self::hashtags_by_post( wp_list_pluck( $rows, 'id' ) );

		$name_ids = [];
		foreach ( $rows as $row ) {
			if ( ! empty( $row->place_value ) ) {
				$name_ids[] = (int) $row->location_name_id;
			}
		}
		$alias_map = self::aliases_by_name_id( $name_ids );
		$terms     = SearchRanker::tokenize( $query );

		foreach ( $rows as $row ) {
			$place       = [];
			$description = '';
			if ( ! empty( $row->place_value ) ) {
				$place       = array_merge(
					[ (string) $row->place_value ],
					$alias_map[ (int) $row->location_name_id ] ?? []
				);
				$description = (string) ( $row->place_desc ?? '' );
			}

			$row->_score = SearchRanker::score( $terms, [
				SearchRanker::FIELD_HASHTAG     => $hashtag_map[ (int) $row->id ] ?? [],
				SearchRanker::FIELD_PLACE       => $place,
				SearchRanker::FIELD_CAPTION     => (string) $row->caption,
				SearchRanker::FIELD_DESCRIPTION => $description,
			] );
		}

		usort(
			$rows,
			static fn( $a, $b ) => ( $b->_score <=> $a->_score ) ?: ( (int) $b->taken_at <=> (int) $a->taken_at )
		);
		return $rows;
	}

	/**
	 * A post's FULL hashtag set (the candidate join is WHERE-filtered, so it can't
	 * supply this), for the ranker.
	 *
	 * @param  array<int,int> $post_ids
	 * @return array<int,array<int,string>> post_id => [ name, … ]
	 */
	public static function hashtags_by_post( array $post_ids ): array {
		$post_ids = array_values( array_unique( array_map( 'intval', $post_ids ) ) );
		if ( ! $post_ids ) {
			return [];
		}
		global $wpdb;
		$post_hashtags = $wpdb->prefix . 'nostalgie_post_hashtags';
		$hashtags      = $wpdb->prefix . 'nostalgie_hashtags';
		$in            = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached. the IN() list is array_fill()'d %d placeholders bound by prepare() (never raw values), which the sniff can neither prepare nor count
			"SELECT ph.post_id, h.name FROM %i ph JOIN %i h ON h.id = ph.hashtag_id WHERE ph.post_id IN ($in)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is array_fill()'d '%d' tokens only, never raw values
			$post_hashtags, $hashtags, ...$post_ids
		) );
		$map = [];
		foreach ( (array) $rows as $row ) {
			$map[ (int) $row->post_id ][] = (string) $row->name;
		}
		return $map;
	}

	/**
	 * Clustered alias names per place-name id (the two-hop walk), so an
	 * alias-spelled match scores on the place field.
	 *
	 * @param  array<int,int> $name_ids
	 * @return array<int,array<int,string>> location_name_id => [ alias value, … ]
	 */
	public static function aliases_by_name_id( array $name_ids ): array {
		$name_ids = array_values( array_unique( array_filter( array_map( 'intval', $name_ids ) ) ) );
		if ( ! $name_ids ) {
			return [];
		}
		global $wpdb;
		$aliases = $wpdb->prefix . 'nostalgie_place_aliases';
		$names   = $wpdb->prefix . 'nostalgie_place_names';
		$in      = implode( ',', array_fill( 0, count( $name_ids ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached. the IN() list is array_fill()'d %d placeholders bound by prepare() (never raw values), which the sniff can neither prepare nor count
			"SELECT ps.name_id, an.value FROM %i ps JOIN %i pb ON pb.cluster_id = ps.cluster_id JOIN %i an ON an.id = pb.name_id AND an.inferred = 0 WHERE ps.name_id IN ($in)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is array_fill()'d '%d' tokens only, never raw values
			$aliases, $aliases, $names, ...$name_ids
		) );
		$map = [];
		foreach ( (array) $rows as $row ) {
			$map[ (int) $row->name_id ][] = (string) $row->value;
		}
		return $map;
	}
}
