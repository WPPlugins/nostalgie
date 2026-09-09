<?php
namespace Nostalgie;

/**
 * WordPress Abilities API integration, expose imported posts to AI agents and
 * the MCP Adapter as a discoverable, machine-readable capability.
 *
 * Scope is deliberately narrow: ONE read-only lookup, `nostalgie/find-post`,
 * which answers "which imported post is this, and what do I paste into a
 * shortcode?". That is the concrete gap the Abilities API closes for us, the
 * [nostalgie] shortcode/block key on the STABLE Instagram fbid (see
 * Shortcode::media_ids_from_refs), which nobody has memorized and which today
 * requires digging through wp-admin or the database to find.
 *
 * Matching and ranking live in `PostSearch`, the one engine behind both this
 * ability and the REST search, so a term finds the same posts in the same order
 * on both. This ability narrows to the account the caller named, searches
 * tagged place names unconditionally (never gated on the Map feature), and
 * shapes the ranked rows into the URL-free, location-free payload below.
 *
 * PRIVACY. This ability emits NO media URL, NO coordinates, NO place name, NO
 * comment or DM content, only what an author needs to reference a post in
 * content. Combined with the `edit_posts` permission_callback it is never
 * reachable by a public visitor, so none of the REST layer's public-exposure
 * invariants come into play. Keep it that way: widening the output shape means
 * re-auditing against those invariants.
 *
 * Availability: the Abilities API ships in WordPress 6.9+. Registration is
 * guarded on function_exists() so older installs simply carry no ability and
 * everything else in the plugin is unaffected.
 */
class Abilities {

	/** Ability + category slugs. The `nostalgie/` namespace matches the plugin slug. */
	public const CATEGORY = 'nostalgie';
	public const ABILITY_FIND_POST = 'nostalgie/find-post';

	/** Result cap: default, and the ceiling a caller may request. */
	public const DEFAULT_LIMIT = 20;
	public const MAX_LIMIT     = 50;

	/** Caption excerpt length, in characters, for the result shape. */
	public const EXCERPT_CHARS = 160;

	/**
	 * Register the ability category, on `wp_abilities_api_categories_init`.
	 *
	 * Categories and abilities have SEPARATE init hooks, and each function
	 * rejects registration from the wrong one, calling
	 * wp_register_ability_category() on `wp_abilities_api_init` (the abilities
	 * hook) triggers _doing_it_wrong() and returns null, which then cascades:
	 * the ability claiming the missing category is itself refused
	 * ("Ability category X is not registered"). Both failures are silent unless
	 * you are watching `doing_it_wrong_run`, so keep these two methods on their
	 * own hooks.
	 */
	public static function register_categories(): void {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return; // WP < 6.9, or the Abilities API otherwise unavailable.
		}

		wp_register_ability_category(
			self::CATEGORY,
			[
				'label'       => __( 'Nostalgie', 'nostalgie' ),
				'description' => __( 'Imported Instagram archive content.', 'nostalgie' ),
			]
		);
	}

	/**
	 * Register the abilities, on `wp_abilities_api_init`. Runs after
	 * register_categories() above, which must already have registered
	 * self::CATEGORY, an ability naming an unregistered category is refused.
	 */
	public static function register(): void {
		// WP < 6.9, or the Abilities API otherwise unavailable: no-op.
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		wp_register_ability(
			self::ABILITY_FIND_POST,
			[
				'label'       => __( 'Find imported post', 'nostalgie' ),
				'description' => __(
					'Search imported Instagram posts by caption text or hashtag and return their stable media ids, so a post can be embedded with the [nostalgie] shortcode or block. Read-only.',
					'nostalgie'
				),
				'category'            => self::CATEGORY,
				'input_schema'        => self::input_schema(),
				'output_schema'       => self::output_schema(),
				'execute_callback'    => [ __CLASS__, 'find_post' ],
				'permission_callback' => [ __CLASS__, 'can_find_post' ],
				'meta'                => [
					// Reachable over the REST-exposed abilities endpoint (and so the
					// MCP Adapter). Safe because permission_callback gates it to
					// content authors and the payload carries no protected data.
					'show_in_rest' => true,
					// Canonical annotation keys are LOWERCASE (`readonly`, not
					// `readOnly`), core normalizes these three and passes any other
					// key through untouched, so a camelCase spelling is silently
					// ignored rather than rejected. Matches core/get-site-info.
					'annotations'  => [
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					],
				],
			]
		);
	}

	/**
	 * Who may run the lookup. `edit_posts` is the capability of the actual user
	 * this exists for, someone authoring a page who needs the fbid for a
	 * shortcode. It also keeps the ability off every public surface.
	 */
	public static function can_find_post(): bool {
		return current_user_can( 'edit_posts' );
	}

	/* ---------------------------------------------------------------------
	 * Schemas
	 * ------------------------------------------------------------------ */

	public static function input_schema(): array {
		return [
			'type'                 => 'object',
			'properties'           => [
				'query'   => [
					'type'        => 'string',
					'description' => __( 'Text to look for in post captions, or a hashtag (with or without the leading #).', 'nostalgie' ),
					'minLength'   => 1,
				],
				'account' => [
					'type'        => 'string',
					'description' => __( 'Optional Instagram username to restrict the search to.', 'nostalgie' ),
				],
				'limit'   => [
					'type'        => 'integer',
					'description' => __( 'Maximum number of posts to return.', 'nostalgie' ),
					'minimum'     => 1,
					'maximum'     => self::MAX_LIMIT,
					'default'     => self::DEFAULT_LIMIT,
				],
			],
			'required'             => [ 'query' ],
			'additionalProperties' => false,
		];
	}

	public static function output_schema(): array {
		return [
			'type'       => 'object',
			'properties' => [
				'query'   => [ 'type' => 'string' ],
				'count'   => [ 'type' => 'integer' ],
				'results' => [
					'type'  => 'array',
					'items' => [
						'type'       => 'object',
						'properties' => [
							'media_id'    => [
								'type'        => 'string',
								'description' => __( 'Stable Instagram post id. Use as post="…" in the shortcode.', 'nostalgie' ),
							],
							'account'     => [ 'type' => 'string' ],
							'caption'     => [
								'type'        => 'string',
								'description' => __( 'Caption excerpt.', 'nostalgie' ),
							],
							'taken_at'    => [
								'type'        => 'integer',
								'description' => __( 'Unix timestamp (seconds) the post was taken.', 'nostalgie' ),
							],
							'format'      => [
								'type' => 'string',
								'enum' => [ 'photo', 'video', 'carousel', 'story' ],
							],
							'media_count' => [ 'type' => 'integer' ],
							'shortcode'   => [
								'type'        => 'string',
								'description' => __( 'Ready-to-paste [nostalgie] shortcode for this post.', 'nostalgie' ),
							],
						],
					],
				],
			],
		];
	}

	/* ---------------------------------------------------------------------
	 * Execution
	 * ------------------------------------------------------------------ */

	/**
	 * Run the lookup. Returns the shaped payload, or a WP_Error the Abilities
	 * API surfaces to the caller.
	 *
	 * @param array $input Validated against input_schema().
	 */
	public static function find_post( $input = [] ) {
		$input = is_array( $input ) ? $input : [];
		$query = trim( (string) ( $input['query'] ?? '' ) );

		if ( $query === '' ) {
			return new \WP_Error(
				'nostalgie_empty_query',
				__( 'A search query is required.', 'nostalgie' ),
				[ 'status' => 400 ]
			);
		}

		$account = trim( (string) ( $input['account'] ?? '' ) );
		$limit   = self::clamp_limit( $input['limit'] ?? null );

		// Hidden posts are app-managed state meaning "kept out of the feed". An
		// author with edit_others_posts already sees them everywhere else in the
		// plugin (the REST list/search use this exact clause), so match
		// that rather than inventing a stricter or looser rule here.
		$include_hidden = current_user_can( 'edit_others_posts' );

		// The ability hands out a pasteable shortcode, so it is one of the
		// surfaces the per-account media tier governs, and it must answer the
		// same set the block picker offers: the two exist for one person doing
		// one job, and disagreeing would let an agent name media its user cannot
		// see in the Library.
		// Shared engine. search_places = true, gate_location_hidden = false: this
		// ability searches tagged place names unconditionally and emits no
		// location, so the REST location suppressor doesn't apply.
		$rows    = PostSearch::ranked_rows(
			$query,
			$account,
			$include_hidden,
			MediaVisibility::browsable_accounts(),
			true,
			false
		);
		$rows    = array_slice( $rows, 0, $limit );
		$results = array_map( [ __CLASS__, 'shape_row' ], $rows );

		return [
			'query'   => $query,
			'count'   => count( $results ),
			'results' => $results,
		];
	}

	/* ---------------------------------------------------------------------
	 * Pure logic, no WordPress. Exercised by tests/AbilitiesTest.php.
	 * ------------------------------------------------------------------ */

	/**
	 * Clamp a caller-supplied limit into [1, MAX_LIMIT], defaulting when absent
	 * or unparseable. input_schema() already constrains this for schema-aware
	 * callers; this makes the handler safe when called directly.
	 */
	public static function clamp_limit( $limit ): int {
		if ( $limit === null || $limit === '' ) {
			return self::DEFAULT_LIMIT;
		}
		return max( 1, min( self::MAX_LIMIT, (int) $limit ) );
	}

	/**
	 * Shape one DB row into a result entry.
	 *
	 * `media_id` is the STABLE Instagram id, pathinfo(source_uri, FILENAME), 
	 * per the REST "id ⇒ filename ⇒ match" invariant, never the local
	 * auto-increment id (reassigned on every clear + reimport, which would make
	 * a pasted shortcode rot).
	 */
	public static function shape_row( object $row ): array {
		$media_id = pathinfo( (string) $row->source_uri, PATHINFO_FILENAME );

		return [
			'media_id'    => $media_id,
			'account'     => (string) $row->account,
			'caption'     => self::excerpt( (string) $row->caption ),
			'taken_at'    => (int) $row->taken_at,
			'format'      => (string) $row->format,
			'media_count' => (int) ( $row->media_count ?? 0 ),
			'shortcode'   => self::shortcode_for( $media_id ),
		];
	}

	/**
	 * Collapse a caption to a single-line excerpt. Captions are stored already
	 * decoded to UTF-8 (Importer::decode), so this is mb-aware, truncating a
	 * multibyte caption bytewise would emit a broken character.
	 */
	public static function excerpt( string $caption, int $max = self::EXCERPT_CHARS ): string {
		$flat = trim( preg_replace( '/\s+/u', ' ', $caption ) );
		if ( $flat === '' || mb_strlen( $flat, 'UTF-8' ) <= $max ) {
			return $flat;
		}
		return rtrim( mb_substr( $flat, 0, $max, 'UTF-8' ) ) . '…';
	}

	/**
	 * The ready-to-paste shortcode for a post. `post=` (not `id=`) because the
	 * media id resolved here addresses the POST, Shortcode expands it to every
	 * carousel item in order.
	 */
	public static function shortcode_for( string $media_id ): string {
		return '[nostalgie post="' . $media_id . '"]';
	}
}
