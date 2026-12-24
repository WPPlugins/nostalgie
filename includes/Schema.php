<?php
namespace Nostalgie;

class Schema {

	/** Bump whenever create()'s definitions change. */
	public const SCHEMA_VERSION = 11;

	/** Option key holding the schema version create() last ran for. */
	private const VERSION_OPTION = 'nostalgie_schema_version';

	/** Tables in dependency order (children first for drop/clear). */
	private const TABLES = [
		'nostalgie_message_reactions',
		'nostalgie_message_photos',
		'nostalgie_messages',
		'nostalgie_participants',
		'nostalgie_threads',
		'nostalgie_post_hashtags',
		'nostalgie_hashtags',
		'nostalgie_post_media',
		'nostalgie_posts',
		'nostalgie_place_aliases',
		'nostalgie_place_names',
		'nostalgie_comments',
		'nostalgie_accounts',
	];

	/** Reference data, not user content, kept out of TABLES so clear() spares it. */
	private const REFERENCE_TABLES = [
		'nostalgie_geonames',
	];

	/**
	 * Create/update the tables.
	 *
	 * Never annotate inside the SQL string, dbDelta() regex-parses it and
	 * re-issues ALTERs on every run when it finds `--` comments there.
	 */
	public static function create(): void {
		global $wpdb;
		$c = $wpdb->get_charset_collate();
		$p = $wpdb->prefix;

		$sql = "
CREATE TABLE {$p}nostalgie_posts (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  account varchar(191) NOT NULL DEFAULT '',
  caption text NOT NULL,
  taken_at int(10) unsigned NOT NULL DEFAULT 0,
  archived tinyint(1) NOT NULL DEFAULT 0,
  hidden tinyint(1) NOT NULL DEFAULT 0,
  format varchar(10) NOT NULL DEFAULT 'photo',
  source_app varchar(64) NOT NULL DEFAULT '',
  source_uri varchar(500) NOT NULL DEFAULT '',
  location_lat decimal(10,7) DEFAULT NULL,
  location_lng decimal(10,7) DEFAULT NULL,
  location_name_id bigint(20) unsigned NOT NULL DEFAULT 0,
  location_hidden tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY taken_at (taken_at),
  KEY account_taken_at (account, taken_at),
  UNIQUE KEY source (account, source_uri(191), format),
  KEY location_name_id (location_name_id)
) $c;
CREATE TABLE {$p}nostalgie_place_names (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  value varchar(255) NOT NULL DEFAULT '',
  inferred tinyint(1) NOT NULL DEFAULT 0,
  description text NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY value (value(191))
) $c;
CREATE TABLE {$p}nostalgie_place_aliases (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  cluster_id bigint(20) unsigned NOT NULL,
  name_id bigint(20) unsigned NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY pair (cluster_id, name_id),
  KEY name_id (name_id)
) $c;
CREATE TABLE {$p}nostalgie_post_media (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  post_id bigint(20) unsigned NOT NULL,
  attachment_id bigint(20) unsigned NOT NULL DEFAULT 0,
  uri varchar(500) NOT NULL DEFAULT '',
  basename varchar(191) NOT NULL DEFAULT '',
  type varchar(10) NOT NULL DEFAULT 'photo',
  sort_order smallint(5) unsigned NOT NULL DEFAULT 0,
  width smallint(5) unsigned DEFAULT NULL,
  height smallint(5) unsigned DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY post_id (post_id),
  KEY basename (basename)
) $c;
CREATE TABLE {$p}nostalgie_hashtags (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(125) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  UNIQUE KEY name (name)
) $c;
CREATE TABLE {$p}nostalgie_post_hashtags (
  post_id bigint(20) unsigned NOT NULL,
  hashtag_id bigint(20) unsigned NOT NULL,
  PRIMARY KEY  (post_id,hashtag_id),
  KEY hashtag_id (hashtag_id)
) $c;
CREATE TABLE {$p}nostalgie_threads (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  account varchar(191) NOT NULL DEFAULT '',
  title varchar(500) NOT NULL DEFAULT '',
  thread_path varchar(500) NOT NULL DEFAULT '',
  thread_key varchar(64) NOT NULL DEFAULT '',
  is_request tinyint(1) NOT NULL DEFAULT 0,
  is_still_participant tinyint(1) NOT NULL DEFAULT 1,
  hidden tinyint(1) NOT NULL DEFAULT 0,
  last_message_at int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY last_message_at (last_message_at),
  KEY thread_key (account, thread_key),
  UNIQUE KEY thread_path (account, thread_path(191))
) $c;
CREATE TABLE {$p}nostalgie_participants (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  thread_id bigint(20) unsigned NOT NULL,
  name varchar(255) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY thread_id (thread_id)
) $c;
CREATE TABLE {$p}nostalgie_messages (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  thread_id bigint(20) unsigned NOT NULL,
  sender varchar(255) NOT NULL DEFAULT '',
  sent_at int(10) unsigned NOT NULL DEFAULT 0,
  content text NOT NULL,
  share_link varchar(2000) NOT NULL DEFAULT '',
  share_target_uri varchar(191) NOT NULL DEFAULT '',
  share_is_tag tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY thread_id (thread_id),
  KEY sent_at (sent_at),
  KEY thread_sent_at (thread_id, sent_at),
  KEY share_target (share_target_uri)
) $c;
CREATE TABLE {$p}nostalgie_message_photos (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  message_id bigint(20) unsigned NOT NULL,
  uri varchar(500) NOT NULL DEFAULT '',
  attachment_id bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY message_id (message_id)
) $c;
CREATE TABLE {$p}nostalgie_message_reactions (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  message_id bigint(20) unsigned NOT NULL,
  reaction varchar(50) NOT NULL DEFAULT '',
  actor varchar(255) NOT NULL DEFAULT '',
  reacted_at int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY message_id (message_id)
) $c;
CREATE TABLE {$p}nostalgie_comments (
  id       bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  account  varchar(191) NOT NULL DEFAULT '',
  body     text NOT NULL,
  owner    varchar(255) NOT NULL DEFAULT '',
  taken_at int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY taken_at (taken_at),
  UNIQUE KEY source (account, taken_at, owner(191))
) $c;
CREATE TABLE {$p}nostalgie_accounts (
  username varchar(191) NOT NULL DEFAULT '',
  display_name varchar(255) NOT NULL DEFAULT '',
  private tinyint(1) NOT NULL DEFAULT 0,
  fbid varchar(64) NOT NULL DEFAULT '',
  is_public tinyint(1) NOT NULL DEFAULT 1,
  media_visibility varchar(20) NOT NULL DEFAULT 'owner',
  avatar_url varchar(2000) NOT NULL DEFAULT '',
  imported_by bigint(20) unsigned NOT NULL DEFAULT 0,
  imported_at int(10) unsigned NOT NULL DEFAULT 0,
  export_format smallint(5) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (username)
) $c;
CREATE TABLE {$p}nostalgie_geonames (
  id bigint(20) unsigned NOT NULL,
  name varchar(200) NOT NULL DEFAULT '',
  admin1 varchar(100) NOT NULL DEFAULT '',
  country varchar(2) NOT NULL DEFAULT '',
  lat decimal(10,7) NOT NULL DEFAULT 0,
  lng decimal(10,7) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY lat (lat),
  KEY lng (lng)
) $c;
";
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
		self::ensure_unique_keys();
		self::backfill_thread_keys();
		self::backfill_media_basenames();
		self::backfill_media_meta();
		self::backfill_media_account();
		self::seal_imported_media();
		// Migration: stories moved into nostalgie_posts as format='story'.
		$stories_table = $p . 'nostalgie_stories';
		$wpdb->query( $wpdb->prepare( "DROP TABLE IF EXISTS %i", $stories_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
		update_option( self::VERSION_OPTION, self::SCHEMA_VERSION, false );
	}

	/**
	 * Populate thread_key for threads imported before the column existed.
	 * Idempotent (only touches empty keys), so it can ride every dbDelta run.
	 * SUBSTRING_INDEX gives the trailing segment of the folder name, matching
	 * the archive importer's thread_key_from_path, kept numeric-only so an unexpected
	 * folder shape stays empty and falls back to the legacy path match.
	 */
	private static function backfill_thread_keys(): void {
		global $wpdb;
		$threads_table = $wpdb->prefix . 'nostalgie_threads';
		$wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			"UPDATE %i
			 SET thread_key = SUBSTRING_INDEX(thread_path, '_', -1)
			 WHERE thread_key = '' AND SUBSTRING_INDEX(thread_path, '_', -1) REGEXP '^[0-9]+$'",
			$threads_table
		) );
	}

	/**
	 * POST: every media row with a uri carries its basename. Idempotent (only
	 * touches empty ones), so it rides every dbDelta run.
	 */
	private static function backfill_media_basenames(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			"UPDATE %i SET basename = SUBSTRING_INDEX(uri, '/', -1) WHERE basename = '' AND uri <> ''",
			$wpdb->prefix . 'nostalgie_post_media'
		) );
	}

	/**
	 * Copy each post's format and archived flag onto its attachments, which is
	 * where the Media Library filters read them: an attachment query cannot
	 * reach the post row, and a post__in list of a whole library would not be a
	 * query at all. Importer::tag_media writes both going forward; this catches
	 * everything imported before it did.
	 *
	 * Rebuilt rather than filled in: it clears both keys for imported media and
	 * re-derives them, so it is idempotent and so a stale flag (a post that
	 * stopped being archived while this install was on an older build) is
	 * corrected rather than preserved. Only these two keys are ever deleted, and
	 * only on rows the media table names, so nothing else on an attachment is at
	 * risk.
	 *
	 * Set-based rather than a loop over update_post_meta: an archive runs to
	 * tens of thousands of attachments, and this rides every dbDelta.
	 */
	private static function backfill_media_meta(): void {
		global $wpdb;
		$post_media_table = $wpdb->prefix . 'nostalgie_post_media';
		$posts_table       = $wpdb->prefix . 'nostalgie_posts';
		$meta_table        = $wpdb->postmeta;

		$wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			"DELETE FROM %i
			  WHERE meta_key IN ( '_nostalgie_format', '_nostalgie_archived' )
			    AND post_id IN (
			        SELECT attachment_id FROM %i WHERE attachment_id > 0
			    )",
			$meta_table,
			$post_media_table
		) );

		$wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			"INSERT INTO %i (post_id, meta_key, meta_value)
			 SELECT m.attachment_id, '_nostalgie_format', p.format
			   FROM %i m
			   JOIN %i p ON p.id = m.post_id
			  WHERE m.attachment_id > 0",
			$meta_table,
			$post_media_table,
			$posts_table
		) );

		// Stored only when true, so the filter reads it as EXISTS / NOT EXISTS.
		$wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			"INSERT INTO %i (post_id, meta_key, meta_value)
			 SELECT m.attachment_id, '_nostalgie_archived', '1'
			   FROM %i m
			   JOIN %i p ON p.id = m.post_id
			  WHERE m.attachment_id > 0 AND p.archived = 1",
			$meta_table,
			$post_media_table,
			$posts_table
		) );

		// Written past the meta API, so a persistent object cache would go on
		// serving the pre-migration values for these attachments.
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( 'post_meta' );
		}
	}

	/**
	 * POST: every attachment carrying the `_nostalgie` marker has post_status
	 * MediaGuard::STATUS, so core keeps it from a logged-out caller even while
	 * this plugin is off. Set-based and idempotent, like the backfills around
	 * it. Importer::mark_imported() seals each file going forward.
	 */
	private static function seal_imported_media(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one set-based status update over core tables; the posts cache group is flushed below
			"UPDATE %i p JOIN %i m ON m.post_id = p.ID AND m.meta_key = %s
			    SET p.post_status = %s
			  WHERE p.post_type = 'attachment' AND p.post_status = 'inherit'",
			$wpdb->posts,
			$wpdb->postmeta,
			'_nostalgie',
			MediaGuard::STATUS
		) );
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( 'posts' );
		}
	}

	/**
	 * Copy the owning account onto every imported attachment, which is where
	 * MediaVisibility reads it: the Media Library scopes an attachment query by
	 * this meta, and a file that carries none matches no scoped query at all.
	 * Importer::mark_imported writes it going forward; this catches everything
	 * imported before it did.
	 *
	 * BOTH media tables, because both produce attachments under the deny:
	 * `post_media` covers posts, carousels and stories, `message_photos` covers
	 * DM photos, whose account is two joins away on the thread. Missing the
	 * second would drop every DM photo out of the Library for anyone but an
	 * administrator.
	 *
	 * Rebuilt rather than filled in, and set-based rather than a loop over
	 * update_post_meta, for the same reasons as backfill_media_meta(): it is
	 * idempotent, it corrects a stale value, and it rides every dbDelta over an
	 * archive of tens of thousands of attachments.
	 */
	private static function backfill_media_account(): void {
		global $wpdb;
		$post_media_table     = $wpdb->prefix . 'nostalgie_post_media';
		$posts_table          = $wpdb->prefix . 'nostalgie_posts';
		$message_photos_table = $wpdb->prefix . 'nostalgie_message_photos';
		$messages_table       = $wpdb->prefix . 'nostalgie_messages';
		$threads_table        = $wpdb->prefix . 'nostalgie_threads';
		$meta_table           = $wpdb->postmeta;
		$key                  = MediaVisibility::META_ACCOUNT;

		$wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			"DELETE FROM %i
			  WHERE meta_key = %s
			    AND post_id IN (
			        SELECT attachment_id FROM %i WHERE attachment_id > 0
			        UNION
			        SELECT attachment_id FROM %i WHERE attachment_id > 0
			    )",
			$meta_table,
			$key,
			$post_media_table,
			$message_photos_table
		) );

		$wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			"INSERT INTO %i (post_id, meta_key, meta_value)
			 SELECT m.attachment_id, %s, p.account
			   FROM %i m
			   JOIN %i p ON p.id = m.post_id
			  WHERE m.attachment_id > 0 AND p.account <> ''",
			$meta_table,
			$key,
			$post_media_table,
			$posts_table
		) );

		$wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			"INSERT INTO %i (post_id, meta_key, meta_value)
			 SELECT ph.attachment_id, %s, t.account
			   FROM %i ph
			   JOIN %i ms ON ms.id = ph.message_id
			   JOIN %i t ON t.id = ms.thread_id
			  WHERE ph.attachment_id > 0 AND t.account <> ''",
			$meta_table,
			$key,
			$message_photos_table,
			$messages_table,
			$threads_table
		) );

		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( 'post_meta' );
		}
	}

	/**
	 * Guard run before an import: bring the database schema up to the deployed
	 * code if it is behind. Cheap on the hot path (one option read); when the
	 * stored version trails SCHEMA_VERSION it runs the additive create()
	 * migration (safe on existing data) and re-syncs the option. Returns true
	 * iff a migration was performed, so callers can surface it.
	 *
	 * This is what stops a stale-schema site from silently half-importing:
	 * dbDelta only runs at activation or an explicit `wp nostalgie schema`,
	 * and neither the admin UI import nor the CLI import checks schema
	 * currency on its own.
	 */
	public static function ensure_current(): bool {
		if ( (int) get_option( self::VERSION_OPTION, 0 ) === self::SCHEMA_VERSION ) {
			return false;
		}
		self::create();
		return true;
	}

	/**
	 * Migrate unique keys on posts/stories/threads to include the account column.
	 * dbDelta may not reliably rewrite key column lists, so we do it explicitly.
	 */
	private static function ensure_unique_keys(): void {
		global $wpdb;
		$posts_table    = $wpdb->prefix . 'nostalgie_posts';
		$threads_table  = $wpdb->prefix . 'nostalgie_threads';
		$comments_table = $wpdb->prefix . 'nostalgie_comments';

		$migrations = [
			[
				'table'   => $posts_table,
				'key'     => 'source',
				'new_def' => 'account, source_uri(191), format',
				'check'   => static fn( array $cols ) => in_array( 'format', $cols, true ),
			],
			[
				'table'   => $threads_table,
				'key'     => 'thread_path',
				'new_def' => 'account, thread_path(191)',
				'check'   => static fn( array $cols ) => in_array( 'account', $cols, true ) && ! in_array( 'taken_at', $cols, true ),
			],
			[
				'table'   => $comments_table,
				'key'     => 'source',
				'new_def' => 'account, taken_at, owner(191)',
				'check'   => static fn( array $cols ) => in_array( 'account', $cols, true ) && ! in_array( 'taken_at', $cols, true ),
			],
		];

		foreach ( $migrations as $m ) {
			$columns = $wpdb->get_col( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
				"SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.STATISTICS
				 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND INDEX_NAME = %s
				 ORDER BY SEQ_IN_INDEX",
				$m['table'],
				$m['key']
			) );

			if ( ( $m['check'] )( $columns ) ) {
				continue;
			}

			if ( $columns ) {
				$wpdb->query( $wpdb->prepare( "ALTER TABLE %i DROP INDEX %i", $m['table'], $m['key'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			}
			// new_def is a hardcoded column list from $migrations above, not
			// identifier-placeholder-eligible (%i takes one bare identifier; this
			// is a comma-separated list with (191)-style length modifiers).
			$wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD UNIQUE KEY %i ({$m['new_def']})", $m['table'], $m['key'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached. the IN() list is array_fill()'d %d placeholders bound by prepare() (never raw values), which the sniff can neither prepare nor count
		}
	}

	public static function clear(): void {
		global $wpdb;
		foreach ( self::TABLES as $table ) {
			$table_name = $wpdb->prefix . $table;
			$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $table_name ) );
		}
		// Per-account app-feature flags live in an option, so truncating the
		// accounts table would otherwise leave them behind to be inherited by
		// whoever imports that username next.
		Features::forget_all();
		Cache::flush();
	}

	/**
	 * Every account on the site, alphabetical.
	 *
	 * @return string[]
	 */
	public static function account_usernames(): array {
		global $wpdb;
		$accounts_table = $wpdb->prefix . 'nostalgie_accounts';
		return array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			'SELECT username FROM %i ORDER BY username',
			$accounts_table
		) ) );
	}

	/**
	 * Point an account's `imported_by` at a WP user.
	 *
	 * `imported_by` records who owns the account under the `owner`
	 * media-visibility tier, and the importer only ever sets it from the WP user
	 * running the import — 0 on any WP-CLI run without `--user=`. This is how that
	 * 0 (or a wrong owner) is corrected without re-importing.
	 *
	 * POST: false when no such account exists (caller reports a failure);
	 * `previous` carries the prior owner id so the caller can show the change.
	 * An unchanged value updates 0 rows, which is not a failure, hence the
	 * existence check rather than a row count.
	 *
	 * @return array{exists:bool,previous?:int}
	 */
	public static function set_account_owner( string $username, int $user_id ): array {
		global $wpdb;
		$accounts_table = $wpdb->prefix . 'nostalgie_accounts';

		$previous = $wpdb->get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			'SELECT imported_by FROM %i WHERE username = %s',
			$accounts_table,
			$username
		) );
		if ( $previous === null ) {
			return [ 'exists' => false ];
		}

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			$accounts_table,
			[ 'imported_by' => $user_id ],
			[ 'username' => $username ]
		);

		return [ 'exists' => true, 'previous' => (int) $previous ];
	}

	/**
	 * Per-account cascade delete: removes all content tied to one account
	 * (posts, threads, comments, hashtag pivots, sideloaded attachments,
	 * the accounts row itself) and garbage-collects orphan hashtags.
	 *
	 * Returns counts for the caller (REST handler / CLI) to surface.
	 * `exists` is false if no row exists for $username, caller can 404.
	 */
	public static function clear_account( string $username ): array {
		global $wpdb;
		$accounts_table          = $wpdb->prefix . 'nostalgie_accounts';
		$posts_table             = $wpdb->prefix . 'nostalgie_posts';
		$threads_table           = $wpdb->prefix . 'nostalgie_threads';
		$messages_table          = $wpdb->prefix . 'nostalgie_messages';
		$post_media_table        = $wpdb->prefix . 'nostalgie_post_media';
		$message_photos_table    = $wpdb->prefix . 'nostalgie_message_photos';
		$post_hashtags_table     = $wpdb->prefix . 'nostalgie_post_hashtags';
		$message_reactions_table = $wpdb->prefix . 'nostalgie_message_reactions';
		$participants_table      = $wpdb->prefix . 'nostalgie_participants';
		$comments_table          = $wpdb->prefix . 'nostalgie_comments';
		$hashtags_table          = $wpdb->prefix . 'nostalgie_hashtags';
		$place_aliases_table     = $wpdb->prefix . 'nostalgie_place_aliases';
		$place_names_table       = $wpdb->prefix . 'nostalgie_place_names';

		$exists = (bool) $wpdb->get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			'SELECT 1 FROM %i WHERE username = %s',
			$accounts_table,
			$username
		) );
		if ( ! $exists ) {
			return [ 'exists' => false ];
		}

		$post_ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			'SELECT id FROM %i WHERE account = %s',
			$posts_table,
			$username
		) ) );

		$thread_ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			'SELECT id FROM %i WHERE account = %s',
			$threads_table,
			$username
		) ) );

		$message_ids = [];
		if ( $thread_ids ) {
			$ph = implode( ',', array_fill( 0, count( $thread_ids ), '%d' ) );
			$message_ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached. the IN() list is array_fill()'d %d placeholders bound by prepare() (never raw values), which the sniff can neither prepare nor count
				"SELECT id FROM %i WHERE thread_id IN ($ph)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $ph is built above from array_fill()'d '%d' tokens only, never raw values
				$messages_table,
				...$thread_ids
			) ) );
		}

		$attachment_ids = [];
		if ( $post_ids ) {
			$ph = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );
			$attachment_ids = array_merge( $attachment_ids, $wpdb->get_col( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached. the IN() list is array_fill()'d %d placeholders bound by prepare() (never raw values), which the sniff can neither prepare nor count
				"SELECT attachment_id FROM %i WHERE post_id IN ($ph) AND attachment_id > 0", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $ph is array_fill()'d '%d' tokens only
				$post_media_table,
				...$post_ids
			) ) );
		}
		if ( $message_ids ) {
			$ph = implode( ',', array_fill( 0, count( $message_ids ), '%d' ) );
			$attachment_ids = array_merge( $attachment_ids, $wpdb->get_col( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached. the IN() list is array_fill()'d %d placeholders bound by prepare() (never raw values), which the sniff can neither prepare nor count
				"SELECT attachment_id FROM %i WHERE message_id IN ($ph) AND attachment_id > 0", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $ph is array_fill()'d '%d' tokens only
				$message_photos_table,
				...$message_ids
			) ) );
		}

		$attachments_deleted = 0;
		foreach ( array_unique( array_map( 'intval', $attachment_ids ) ) as $aid ) {
			if ( $aid > 0 && wp_delete_attachment( $aid, true ) ) {
				$attachments_deleted++;
			}
		}

		if ( $post_ids ) {
			$ph = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE post_id IN ($ph)", $post_media_table, ...$post_ids ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached. the IN() list is array_fill()'d %d placeholders bound by prepare() (never raw values), which the sniff can neither prepare nor count
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE post_id IN ($ph)", $post_hashtags_table, ...$post_ids ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached. the IN() list is array_fill()'d %d placeholders bound by prepare() (never raw values), which the sniff can neither prepare nor count
		}
		if ( $message_ids ) {
			$ph = implode( ',', array_fill( 0, count( $message_ids ), '%d' ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE message_id IN ($ph)", $message_photos_table, ...$message_ids ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached. the IN() list is array_fill()'d %d placeholders bound by prepare() (never raw values), which the sniff can neither prepare nor count
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE message_id IN ($ph)", $message_reactions_table, ...$message_ids ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached. the IN() list is array_fill()'d %d placeholders bound by prepare() (never raw values), which the sniff can neither prepare nor count
		}
		if ( $thread_ids ) {
			$ph = implode( ',', array_fill( 0, count( $thread_ids ), '%d' ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE thread_id IN ($ph)", $messages_table, ...$thread_ids ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached. the IN() list is array_fill()'d %d placeholders bound by prepare() (never raw values), which the sniff can neither prepare nor count
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE thread_id IN ($ph)", $participants_table, ...$thread_ids ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached. the IN() list is array_fill()'d %d placeholders bound by prepare() (never raw values), which the sniff can neither prepare nor count
		}

		$posts_deleted    = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE account = %s', $posts_table, $username ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
		$threads_deleted  = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE account = %s', $threads_table, $username ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
		$comments_deleted = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE account = %s', $comments_table, $username ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE username = %s', $accounts_table, $username ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
		// The account's app-feature flags live in an option rather than on the row
		// just deleted, so they need dropping explicitly or a later import of the
		// same username would silently inherit them.
		Features::forget_account( $username );

		// Garbage-collect hashtags no longer referenced by any post.
		$wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			'DELETE h FROM %i h
			 LEFT JOIN %i ph ON ph.hashtag_id = h.id
			 WHERE ph.hashtag_id IS NULL',
			$hashtags_table,
			$post_hashtags_table
		) );

		// Garbage-collect place clusters whose canonical name is no longer
		// referenced by any post, then place names that aren't referenced by
		// any post AND aren't a member of any remaining cluster.
		$wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			'DELETE pa FROM %i pa
			 LEFT JOIN %i p ON p.location_name_id = pa.cluster_id
			 WHERE p.id IS NULL',
			$place_aliases_table,
			$posts_table
		) );
		$wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			'DELETE pn FROM %i pn
			 LEFT JOIN %i p           ON p.location_name_id = pn.id
			 LEFT JOIN %i pa  ON pa.name_id        = pn.id
			 WHERE p.id IS NULL AND pa.id IS NULL',
			$place_names_table,
			$posts_table,
			$place_aliases_table
		) );

		Cache::flush();

		return [
			'exists'      => true,
			'username'    => $username,
			'posts'       => $posts_deleted,
			'threads'     => $threads_deleted,
			'comments'    => $comments_deleted,
			'attachments' => $attachments_deleted,
		];
	}

	/**
	 * Delete every message thread (and its messages, participants, DM photos,
	 * reactions) for one account, leaving its posts/stories/comments and the
	 * account row itself untouched. The messages-only counterpart to
	 * `clear_account()`.
	 *
	 * `exists` is false if no row exists for $username, caller can 404.
	 */
	public static function clear_account_messages( string $username ): array {
		global $wpdb;
		$accounts_table          = $wpdb->prefix . 'nostalgie_accounts';
		$threads_table           = $wpdb->prefix . 'nostalgie_threads';
		$messages_table          = $wpdb->prefix . 'nostalgie_messages';
		$message_photos_table    = $wpdb->prefix . 'nostalgie_message_photos';
		$message_reactions_table = $wpdb->prefix . 'nostalgie_message_reactions';
		$participants_table      = $wpdb->prefix . 'nostalgie_participants';

		$exists = (bool) $wpdb->get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			'SELECT 1 FROM %i WHERE username = %s',
			$accounts_table,
			$username
		) );
		if ( ! $exists ) {
			return [ 'exists' => false ];
		}

		$thread_ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			'SELECT id FROM %i WHERE account = %s',
			$threads_table,
			$username
		) ) );

		$message_ids = [];
		if ( $thread_ids ) {
			$ph = implode( ',', array_fill( 0, count( $thread_ids ), '%d' ) );
			$message_ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached. the IN() list is array_fill()'d %d placeholders bound by prepare() (never raw values), which the sniff can neither prepare nor count
				"SELECT id FROM %i WHERE thread_id IN ($ph)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $ph is array_fill()'d '%d' tokens only
				$messages_table,
				...$thread_ids
			) ) );
		}

		$attachment_ids = [];
		if ( $message_ids ) {
			$ph = implode( ',', array_fill( 0, count( $message_ids ), '%d' ) );
			$attachment_ids = $wpdb->get_col( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached. the IN() list is array_fill()'d %d placeholders bound by prepare() (never raw values), which the sniff can neither prepare nor count
				"SELECT attachment_id FROM %i WHERE message_id IN ($ph) AND attachment_id > 0", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $ph is array_fill()'d '%d' tokens only
				$message_photos_table,
				...$message_ids
			) );
		}

		$attachments_deleted = 0;
		foreach ( array_unique( array_map( 'intval', $attachment_ids ) ) as $aid ) {
			if ( $aid > 0 && wp_delete_attachment( $aid, true ) ) {
				$attachments_deleted++;
			}
		}

		if ( $message_ids ) {
			$ph = implode( ',', array_fill( 0, count( $message_ids ), '%d' ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE message_id IN ($ph)", $message_photos_table, ...$message_ids ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached. the IN() list is array_fill()'d %d placeholders bound by prepare() (never raw values), which the sniff can neither prepare nor count
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE message_id IN ($ph)", $message_reactions_table, ...$message_ids ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached. the IN() list is array_fill()'d %d placeholders bound by prepare() (never raw values), which the sniff can neither prepare nor count
		}
		if ( $thread_ids ) {
			$ph = implode( ',', array_fill( 0, count( $thread_ids ), '%d' ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE thread_id IN ($ph)", $messages_table, ...$thread_ids ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached. the IN() list is array_fill()'d %d placeholders bound by prepare() (never raw values), which the sniff can neither prepare nor count
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE thread_id IN ($ph)", $participants_table, ...$thread_ids ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached. the IN() list is array_fill()'d %d placeholders bound by prepare() (never raw values), which the sniff can neither prepare nor count
		}

		$threads_deleted = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE account = %s', $threads_table, $username ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached

		Cache::flush();

		return [
			'exists'      => true,
			'username'    => $username,
			'threads'     => $threads_deleted,
			'attachments' => $attachments_deleted,
		];
	}

	/**
	 * `delete_attachment` handler: self-heal the dangling reference left when an
	 * nostalgie attachment is removed directly from the WP Media Library.
	 *
	 * WordPress deletes the attachment post + its files (incl. the registered
	 * ffmpeg `nostalgie_poster` size), but nothing else prunes the
	 * `nostalgie_post_media` / `nostalgie_message_photos` rows that point at it,
	 * they would survive as orphans resolving to null media. Remove them here.
	 *
	 * Fires for EVERY attachment deletion site-wide, so bail fast on non-nostalgie
	 * attachments via the `_nostalgie` meta the importer stamps on its sideloads.
	 * Active in both editions (the wp-admin Media Library exists in both).
	 *
	 * An account's profile picture is the one reference that must be checked
	 * BEFORE that tag, because it is deliberately NOT tagged: it is an ordinary
	 * library image an admin picked as a profile picture, so the tag, which means
	 * "`clear` may delete this", would be wrong on it. Untagged also means it
	 * would slip past the bail below and leave `avatar_url` naming an id that no
	 * longer exists. The accounts table holds a handful of rows, so the extra
	 * UPDATE is cheap even on a site-wide hook.
	 */
	public static function on_attachment_deleted( int $attachment_id ): void {
		if ( $attachment_id <= 0 ) {
			return;
		}
		global $wpdb;
		$accounts_table       = $wpdb->prefix . 'nostalgie_accounts';
		$post_media_table     = $wpdb->prefix . 'nostalgie_post_media';
		$message_photos_table = $wpdb->prefix . 'nostalgie_message_photos';

		$removed = (int) $wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			"UPDATE %i SET avatar_url = '' WHERE avatar_url = %s",
			$accounts_table,
			(string) $attachment_id
		) );

		if ( get_post_meta( $attachment_id, '_nostalgie', true ) ) {
			$removed += (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE attachment_id = %d', $post_media_table, $attachment_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			$removed += (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE attachment_id = %d', $message_photos_table, $attachment_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
		}

		if ( $removed > 0 ) {
			Cache::flush();
		}
	}

	public static function drop(): void {
		global $wpdb;
		// Drop the legacy stories table if it still exists from an older install.
		$stories_table = $wpdb->prefix . 'nostalgie_stories';
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $stories_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
		foreach ( array_merge( self::TABLES, self::REFERENCE_TABLES ) as $table ) {
			$table_name = $wpdb->prefix . $table;
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
		}
	}
}
