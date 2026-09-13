<?php
namespace Nostalgie;

/**
 * Per-account app feature flags (feed, map, search + comments/search_messages,
 * messages, taggings, altcha, default_filter, grid_columns, and the
 * min_date/max_date feed window), stored in one option
 * (`nostalgie_account_features`, autoload off) keyed by username. An account
 * with no stored row resolves every key to DEFAULTS.
 *
 * `altcha`, when on, puts the account's public gallery reads behind a
 * proof-of-work challenge; off (the default) is unchanged behavior.
 *
 * `date_range` is the master switch for the feed window; `min_date`/`max_date`
 * hold its two sides as a year (`YYYY`) or a month within one (`YYYY-MM`). With
 * `date_range` off the window is unbounded whatever the dates hold. Either side
 * may be empty: an empty `min_date` is no lower bound, an empty `max_date` no
 * upper bound (a value in neither form → '').
 *
 * `grid_columns` is one control doing two jobs: `0` is the grid OPTION OFF (the
 * feed is list-only and the app hides its list/grid switch); `2`–`6` turns it on
 * at that column count. With it on, WHICH of list/grid the viewer reads is their
 * own client-side choice (FeedLayoutService).
 *
 * Every reader requires a username; there is deliberately no zero-argument
 * variant, since a site-wide answer would leak one account's configuration onto
 * another's posts. Enforced by
 * RestApiInvariantsTest::test_feature_gates_are_always_asked_about_an_account.
 *
 * `messages`/`search_messages` gate visibility only; who may actually read an
 * account's DMs is decided elsewhere (its importer, and nobody else) and no
 * flag here widens or narrows that.
 */
class Features {
	const OPTION = 'nostalgie_account_features';

	/** Value an unconfigured account resolves to, per key. `taggings` defaults off. */
	const DEFAULTS = [
		'feed'            => true,
		'map'             => true,
		'search'          => true,
		'comments'        => true,
		'search_messages' => true,
		'messages'        => true,
		'taggings'        => false,
		'altcha'          => false,
		'default_filter'  => '',
		'grid_columns'    => 3,
		'date_range'      => false,
		'min_date'        => '',
		'max_date'        => '',
	];

	/**
	 * Valid `default_filter` values, mirroring the feed type menu (app.ts
	 * `typeOptions`). Keep in sync: a value outside this list normalizes to `''`.
	 */
	const DEFAULT_FILTER_OPTIONS = [ '', '!story', 'photo', 'video', 'carousel', 'story', 'reel' ];

	/**
	 * `grid_columns` is either `0` (grid off) or a count in this inclusive range
	 * (same count on mobile and desktop). A stored value below the min means off.
	 */
	const GRID_COLUMNS_MIN = 2;
	const GRID_COLUMNS_MAX = 6;

	/** Stored form of a feed-window bound: a year `YYYY`, a month `YYYY-MM`, or '' for unbounded. */
	const DATE_BOUND_PATTERN = '/^\d{4}(-(0[1-9]|1[0-2]))?$/';

	/** Keys whose value is not a plain on/off bool; normalized individually. */
	const VALUED_KEYS = [ 'default_filter', 'grid_columns', 'min_date', 'max_date' ];


	/**
	 * Normalize one VALUED_KEYS value to its stored form.
	 *
	 * @param mixed $value
	 * @return string|int
	 */
	private static function normalize_valued( string $key, $value ) {
		switch ( $key ) {
			case 'grid_columns':
				// 0 (and any value below the min) is the grid OFF; otherwise a
				// column count capped at the max.
				$n = is_numeric( $value ) ? (int) $value : 0;
				return $n < self::GRID_COLUMNS_MIN ? 0 : min( self::GRID_COLUMNS_MAX, $n );
			case 'min_date':
			case 'max_date':
				// A year `YYYY` or month `YYYY-MM`, or '' for an unbounded side.
				return is_string( $value ) && preg_match( self::DATE_BOUND_PATTERN, $value ) ? $value : '';
			default: // default_filter
				return is_string( $value ) && in_array( $value, self::DEFAULT_FILTER_OPTIONS, true ) ? $value : '';
		}
	}

	/** Drop one account's flags, for the cascade delete in Schema::clear_account(). */
	public static function forget_account( string $username ): void {
		$store = self::store();
		if ( ! array_key_exists( $username, $store ) ) {
			return;
		}
		unset( $store[ $username ] );
		self::save( $store );
	}

	/** Drop every account's flags, for Schema::clear(). */
	public static function forget_all(): void {
		self::save( [] );
	}

	/** Site-wide options migrate_site_defaults() reads once, then deletes. */
	private const LEGACY_OPTIONS = [
		'features'   => 'nostalgie_features',
		'visibility' => 'nostalgie_dm_visibility',
		'stories'    => 'nostalgie_exclude_stories_default',
	];

	/**
	 * Precondition: $usernames is every account on the site. Postcondition: each
	 * one with no flags of its own gets the legacy site-wide values as its
	 * explicit row; the legacy options are deleted. Idempotent — no-ops once
	 * they're already gone.
	 *
	 * @param string[] $usernames
	 */
	public static function migrate_site_defaults( array $usernames ): void {
		$legacy = [];
		foreach ( self::LEGACY_OPTIONS as $name ) {
			$value = get_option( $name, null );
			if ( $value !== null ) {
				$legacy[ $name ] = $value;
			}
		}
		if ( ! $legacy ) {
			return;
		}

		$store = self::migrated_store(
			self::store(),
			$usernames,
			is_array( $legacy[ self::LEGACY_OPTIONS['features'] ] ?? null ) ? $legacy[ self::LEGACY_OPTIONS['features'] ] : [],
			is_array( $legacy[ self::LEGACY_OPTIONS['visibility'] ] ?? null ) ? $legacy[ self::LEGACY_OPTIONS['visibility'] ] : [],
			// The legacy option was a bool ("hide stories or not"); the string it
			// becomes is the one DEFAULT_FILTER_OPTIONS value that meant the same
			// thing.
			! empty( $legacy[ self::LEGACY_OPTIONS['stories'] ] ) ? '!story' : ''
		);
		self::save( $store );

		foreach ( array_keys( $legacy ) as $name ) {
			delete_option( $name );
		}
	}

	/**
	 * Pure merge migrate_site_defaults() writes; testable without WordPress.
	 *
	 * @param array<string,array<string,bool|string>> $store
	 * @param string[]                                $usernames
	 * @param array<string,mixed>                     $features   Legacy nostalgie_features.
	 * @param array<string,mixed>                     $visibility Legacy nostalgie_dm_visibility.
	 * @return array<string,array<string,bool|string>>
	 */
	public static function migrated_store( array $store, array $usernames, array $features, array $visibility, string $default_filter ): array {
		// The legacy route flags defaulted ON when a key was absent and the tag
		// toggle OFF, exactly as DEFAULTS does, so an absent key carries over as
		// its default rather than as false.
		$row = self::resolve( [
			'feed'            => $features['feed'] ?? null,
			'map'             => $features['map'] ?? null,
			'search'          => $features['search'] ?? null,
			'comments'        => $features['comments'] ?? null,
			// One site-wide Messages value covers both surfaces it named.
			'search_messages' => $features['messages'] ?? null,
			'messages'        => $features['messages'] ?? null,
			'taggings'        => $visibility['taggings'] ?? null,
			'default_filter'  => $default_filter,
		] );

		foreach ( $usernames as $username ) {
			if ( ! array_key_exists( $username, $store ) ) {
				$store[ $username ] = $row;
			}
		}
		return $store;
	}

	/**
	 * Pure; testable without WordPress. Drops any key in $stored that isn't a flag.
	 *
	 * @param array<string,mixed> $stored
	 * @return array<string,bool|string|int>
	 */
	public static function resolve( array $stored ): array {
		$out = [];
		foreach ( self::DEFAULTS as $key => $default ) {
			if ( in_array( $key, self::VALUED_KEYS, true ) ) {
				$out[ $key ] = isset( $stored[ $key ] ) ? self::normalize_valued( $key, $stored[ $key ] ) : $default;
				continue;
			}
			$out[ $key ] = isset( $stored[ $key ] ) ? (bool) $stored[ $key ] : $default;
		}
		// `search_messages` falls back to a stored `messages`, so an account
		// holding a single Messages answer applies it to both the tab and the
		// Search section rather than having the section switch itself back on.
		if ( ! isset( $stored['search_messages'] ) && isset( $stored['messages'] ) ) {
			$out['search_messages'] = (bool) $stored['messages'];
		}
		return $out;
	}

	/**
	 * Not memoized: a static copy could answer from before a save another code
	 * path made this request; WordPress's own option cache already covers reads.
	 *
	 * @return array<string,array<string,bool>>
	 */
	private static function store(): array {
		$saved = get_option( self::OPTION, [] );
		return is_array( $saved ) ? $saved : [];
	}

	/** @param array<string,array<string,bool>> $store */
	private static function save( array $store ): void {
		update_option( self::OPTION, $store, false );
		// Cached REST responses embed flag-gated fields (related_posts carries
		// location, suppressed by the Map flag), so a change must invalidate them.
		Cache::flush();
	}
}
