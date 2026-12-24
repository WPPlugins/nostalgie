<?php
namespace Nostalgie;

/**
 * Which of this site's users may reach an account's imported media in wp-admin.
 *
 * A SEPARATE AXIS FROM `is_public`, and the two are never substitutes.
 * `is_public` decides whether an account appears on the site's FRONT END, to
 * visitors. This decides which logged-in users may browse the imported FILES
 * through wp-admin: the Media Library, the block's media picker, and the
 * find-post ability. A public account can be browsable by its importer alone; a
 * private one can be browsable by every author. Reading either column as the
 * other's answer silently exposes or hides media.
 *
 * THREE TIERS, widening from the account's importer outward. Each includes the
 * one above it, so the owner is never locked out of their own import by a
 * widening:
 *
 *   owner    the WP user who imported the account
 *   editors  + anyone with `edit_others_posts`
 *   authors  + anyone who may author at all (`edit_posts`)
 *
 * `owner` is the default, in the column and in normalize(), because the failure
 * directions are not symmetric: a tier read too narrowly empties a Library
 * view, while one read too widely puts another person's private archive on an
 * author's menu. Same reasoning as MediaLibrary::filter_mode() defaulting to
 * `exclude`.
 *
 * ADMINISTRATORS ARE OUTSIDE THE LADDER and browse every account. They set the
 * tier in the first place, they can read the files off disk regardless, and
 * media whose account records no importer (`imported_by = 0`, every WP-CLI run
 * without `--user=`) must still be reachable by someone.
 *
 * NEVER GATE PUBLISHED CONTENT ON THIS. The `[nostalgie]` shortcode and block,
 * the gated media endpoints, and the REST API serve what an author
 * already placed in content or an account already published; this governs
 * DISCOVERY, i.e. what a user is reaching for now. Gating serving on it would
 * break a live page whenever an admin narrowed a tier, and would contradict the
 * implicit-allow model the shortcode and block are built on, where placing the
 * block IS the decision to expose that media. The one caller on a render path
 * is Shortcode::may_mint(), and only for a render no one who may publish
 * placed (a contributor's draft, a comment), which is discovery by another
 * route.
 *
 * The rule, normalize() and in_clause() are pure and WordPress-free, so
 * tests/MediaVisibilityTest.php drives the whole matrix (same pattern as
 * Abilities / StreamLite / the geocoder); everything below them is a thin
 * lookup.
 */
class MediaVisibility {

	/** Tiers, in widening order. Stored in `nostalgie_accounts.media_visibility`. */
	public const OWNER   = 'owner';
	public const EDITORS = 'editors';
	public const AUTHORS = 'authors';

	/** What an unset, unknown or malformed tier resolves to. */
	public const DEFAULT_TIER = self::OWNER;

	/** The account column holding the tier. */
	public const COLUMN = 'media_visibility';

	/**
	 * Attachment meta naming the account an imported file came from. No
	 * attachment query can reach the post row, so the account is copied here,
	 * exactly like `_nostalgie_format` / `_nostalgie_archived`.
	 */
	public const META_ACCOUNT = '_nostalgie_account';

	/* ---------------------------------------------------------------------
	 * Pure logic, no WordPress. Exercised by tests/MediaVisibilityTest.php.
	 * ------------------------------------------------------------------ */

	/**
	 * Tier => label, for the account row's select.
	 *
	 * Order IS the widening order, so the control reads as a ladder. Adding a
	 * tier means this array, a case in may_browse(), and nothing else:
	 * normalize() validates against these keys.
	 *
	 * @return array<string,string>
	 */
	public static function tiers(): array {
		return [
			self::OWNER   => __( 'Owner only', 'nostalgie' ),
			self::EDITORS => __( 'Editors', 'nostalgie' ),
			self::AUTHORS => __( 'All authors', 'nostalgie' ),
		];
	}

	/**
	 * Which tier a stored or posted value asks for.
	 *
	 * POST: DEFAULT_TIER (the narrowest) for anything unrecognized, so a typo in
	 * the column, a value from a newer build, or a crafted request all fail
	 * closed rather than widening access.
	 */
	public static function normalize( $raw ): string {
		if ( ! is_string( $raw ) ) {
			return self::DEFAULT_TIER;
		}
		$value = strtolower( trim( $raw ) );
		return in_array( $value, [ self::OWNER, self::EDITORS, self::AUTHORS ], true )
			? $value
			: self::DEFAULT_TIER;
	}

	/**
	 * The rule itself.
	 *
	 * The floor is `edit_posts`: someone who cannot author cannot be reaching
	 * for media to author with. It matches BlockPicker::can_pick() and
	 * Abilities::can_find_post(), so the surfaces that hand out a media
	 * reference cannot disagree about who may ask. `$is_admin` is checked before
	 * it, because browsable_accounts() short-circuits on that flag and never
	 * reaches this rule; refusing here would disagree with its only caller.
	 *
	 * The owner passes at EVERY tier, checked before the tier itself: the tiers
	 * widen outward from them, so no setting can shut an importer out of their
	 * own import. `$owner_id = 0` is "no one", never a viewer to match, so a
	 * logged-out viewer (also 0) cannot meet an unowned account in the middle.
	 */
	public static function may_browse(
		string $tier,
		int $owner_id,
		int $viewer_id,
		bool $can_edit_posts,
		bool $can_edit_others,
		bool $is_admin
	): bool {
		if ( $is_admin ) {
			return true;
		}
		if ( ! $can_edit_posts ) {
			return false;
		}
		if ( $owner_id > 0 && $owner_id === $viewer_id ) {
			return true;
		}

		switch ( self::normalize( $tier ) ) {
			case self::AUTHORS:
				return true;
			case self::EDITORS:
				return $can_edit_others;
			default:
				return false;
		}
	}

	/**
	 * An account-scoping SQL fragment and its prepare() parameters.
	 *
	 * THE THREE STATES ARE DELIBERATELY DISTINCT, and `null` vs `[]` is the
	 * whole point: `null` means "no scoping applies" (an administrator), while
	 * `[]` means "this viewer may browse nothing" and must match no row. An
	 * empty list rendered as `IN ()` is a SQL syntax error, and rendered as no
	 * clause at all would hand over the entire archive, so it becomes `0 = 1`
	 * (the same impossible-clause idiom the REST layer uses to suppress the
	 * has_location filter).
	 *
	 * @param  string             $column  qualified column, e.g. `p.account`
	 * @param  array<int,string>|null $accounts
	 * @return array{0:string,1:array<int,string>} [ sql fragment, params ]
	 */
	public static function in_clause( string $column, ?array $accounts ): array {
		if ( $accounts === null ) {
			return [ '', [] ];
		}
		if ( $accounts === [] ) {
			return [ '0 = 1', [] ];
		}

		$placeholders = implode( ', ', array_fill( 0, count( $accounts ), '%s' ) );
		return [ $column . ' IN (' . $placeholders . ')', array_values( $accounts ) ];
	}

	/* ---------------------------------------------------------------------
	 * WordPress-bound lookups.
	 * ------------------------------------------------------------------ */

	/**
	 * Every account the current user may browse media for.
	 *
	 * POST: `null` when they may browse ALL of them, which is what keeps an
	 * administrator's Library query free of any clause: an imported attachment
	 * that carries no account meta is then still reachable by someone, instead
	 * of falling out of every query on the site. `[]` means none. Callers must
	 * treat the three returns distinctly, see in_clause().
	 *
	 * Memoized per request: the Library's list and grid filters, the picker and
	 * the per-attachment check all ask, several times per screen.
	 *
	 * @return array<int,string>|null
	 */
	public static function browsable_accounts(): ?array {
		static $computed = false;
		static $value    = null;

		if ( $computed ) {
			return $value;
		}
		$computed = true;

		if ( static::browses_everything() ) {
			$value = null;
			return $value;
		}

		global $wpdb;
		$accounts_table = $wpdb->prefix . 'nostalgie_accounts';
		$rows           = (array) $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			'SELECT username, imported_by, %i FROM %i',
			self::COLUMN,
			$accounts_table
		) );

		$viewer          = get_current_user_id();
		$can_edit_posts  = current_user_can( 'edit_posts' );
		$can_edit_others = current_user_can( 'edit_others_posts' );

		$value = [];
		foreach ( $rows as $row ) {
			$allowed = self::may_browse(
				(string) ( $row->{self::COLUMN} ?? '' ),
				(int) ( $row->imported_by ?? 0 ),
				$viewer,
				$can_edit_posts,
				$can_edit_others,
				false
			);
			if ( $allowed ) {
				$value[] = (string) $row->username;
			}
		}

		return $value;
	}

	/**
	 * The accounts to OFFER this user, i.e. browsable_accounts() resolved to
	 * actual usernames: every imported account for someone who browses them all,
	 * the permitted subset otherwise.
	 *
	 * Distinct from browsable_accounts(), whose `null` means "add no clause" and
	 * cannot be listed. Any control naming accounts (the Library filter, the
	 * block picker's dropdown) wants this one, so that a name a user cannot
	 * browse is never offered as a choice that returns nothing.
	 *
	 * Alphabetical, and memoized per request.
	 *
	 * @return array<int,string>
	 */
	public static function browsable_account_names(): array {
		static $names = null;
		if ( $names !== null ) {
			return $names;
		}

		global $wpdb;
		$accounts_table = $wpdb->prefix . 'nostalgie_accounts';
		$all            = array_map(
			'strval',
			(array) $wpdb->get_col( $wpdb->prepare( 'SELECT username FROM %i ORDER BY username', $accounts_table ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
		);

		$scope = self::browsable_accounts();
		$names = $scope === null ? $all : array_values( array_intersect( $all, $scope ) );
		return $names;
	}

	/**
	 * Whether the current user may be shown one imported attachment.
	 *
	 * POST: false for imported media carrying no account meta, unless the viewer
	 * browses everything. That mirrors the Library query exactly, where the
	 * `IN` clause on the same meta cannot match a row that lacks it, so the two
	 * paths can never disagree about a given file.
	 */
	public static function may_view_attachment( int $aid ): bool {
		$scope = self::browsable_accounts();
		if ( $scope === null ) {
			return true;
		}
		if ( $scope === [] || $aid <= 0 ) {
			return false;
		}
		return in_array( (string) get_post_meta( $aid, self::META_ACCOUNT, true ), $scope, true );
	}

	/**
	 * Persist a tier.
	 *
	 * POST: false when no such account exists, so the caller reports a failure
	 * rather than a silent success. An unchanged value updates 0 rows, which is
	 * not a failure, hence the existence check rather than a row count.
	 */
	public static function set_tier( string $username, string $tier ): bool {
		global $wpdb;
		$table = $wpdb->prefix . 'nostalgie_accounts';

		$exists = (string) $wpdb->get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			'SELECT username FROM %i WHERE username = %s',
			$table,
			$username
		) );
		if ( $exists === '' ) {
			return false;
		}

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			$table,
			[ self::COLUMN => self::normalize( $tier ) ],
			[ 'username' => $username ]
		);
		return true;
	}

	/** Wrapped so tests can drive the ladder without WordPress. */
	protected static function browses_everything(): bool {
		return function_exists( 'current_user_can' ) && current_user_can( 'manage_options' );
	}
}
