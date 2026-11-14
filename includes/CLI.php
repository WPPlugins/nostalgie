<?php
namespace Nostalgie;

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

class CLI extends \WP_CLI_Command {


	/**
	 * PRE: notices come only from ImportDisclosure, so this matches the admin
	 * dialog word for word — never phrase warnings here directly.
	 */
	private static function print_disclosure( array $opts, array $assoc_args ): void {
		$ctx     = Admin::disclosure_context();
		$notices = ImportDisclosure::notices( array_merge( $ctx, $opts ), $ctx );
		if ( ! $notices ) {
			return;
		}

		\WP_CLI::log( '' );
		\WP_CLI::log( \WP_CLI::colorize( '%B' . __( 'Before this import runs:', 'nostalgie' ) . '%n' ) );
		foreach ( $notices as $notice ) {
			\WP_CLI::log( '' );
			// Marked like a WP-CLI warning but kept on STDOUT: this is one
			// document to read, not events interleaved with the run.
			$marker = $notice['warning'] ? '%Y! ' : '%B  ';
			\WP_CLI::log( \WP_CLI::colorize( $marker . $notice['title'] . '%n' ) );
			foreach ( explode( "\n", wordwrap( $notice['body'], 76 ) ) as $line ) {
				\WP_CLI::log( '  ' . $line );
			}
		}
		\WP_CLI::log( '' );

		\WP_CLI::confirm( __( 'Import with these options?', 'nostalgie' ), $assoc_args );
	}

	/**
	 * Create or update the nostalgie database tables.
	 *
	 * ## EXAMPLES
	 *
	 *   wp nostalgie schema
	 *
	 * @when after_wp_load
	 */
	public function schema( array $args, array $assoc_args ): void {
		Schema::create();
		\WP_CLI::success( __( 'Schema created.', 'nostalgie' ) );
	}

	/**
	 * Delete all imported Instagram content and tagged media attachments.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Skip the confirmation prompt.
	 *
	 * ## EXAMPLES
	 *
	 *   wp nostalgie clear
	 *   wp nostalgie clear --yes
	 *
	 * @when after_wp_load
	 */
	public function clear( array $args, array $assoc_args ): void {
		\WP_CLI::confirm( __( 'This will delete all nostalgie posts, media, and attachments. Are you sure?', 'nostalgie' ), $assoc_args );

		$ids = get_posts( [
			'post_type'      => 'attachment',
			'post_status'    => 'any',
			'meta_key'       => '_nostalgie', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- admin-invoked one-off teardown, not a hot path; there is no non-meta way to select "everything this plugin imported".
			'posts_per_page' => -1,
			'fields'         => 'ids',
		] );

		foreach ( $ids as $id ) {
			wp_delete_attachment( $id, true );
		}

		/* translators: %d: number of media attachments deleted */
		\WP_CLI::log( sprintf( __( 'Deleted %d attachment(s).', 'nostalgie' ), count( $ids ) ) );

		Schema::clear();

		\WP_CLI::success( __( 'Cleared all nostalgie data.', 'nostalgie' ) );
	}

	/**
	 * Delete all imported content for a single account.
	 *
	 * ## OPTIONS
	 *
	 * <username>
	 * : The Instagram username, as it appears in the Accounts list.
	 *
	 * [--yes]
	 * : Skip the confirmation prompt.
	 *
	 * ## EXAMPLES
	 *
	 *   wp nostalgie clear-account yourhandle
	 *   wp nostalgie clear-account yourhandle --yes
	 *
	 * @subcommand clear-account
	 * @when after_wp_load
	 */
	public function clear_account( array $args, array $assoc_args ): void {
		$username = sanitize_user( (string) ( $args[0] ?? '' ) );
		if ( ! $username ) {
			\WP_CLI::error( __( 'Please provide the account username.', 'nostalgie' ) );
		}

		\WP_CLI::confirm(
			sprintf(
				/* translators: %s: account username */
				__( 'This will delete all nostalgie posts, media, threads, comments, and attachments for @%s. Are you sure?', 'nostalgie' ),
				$username
			),
			$assoc_args
		);

		$result = Schema::clear_account( $username );
		if ( empty( $result['exists'] ) ) {
			/* translators: %s: account username */
			\WP_CLI::error( sprintf( __( 'No nostalgie account found for @%s.', 'nostalgie' ), $username ) );
		}

		\WP_CLI::success( sprintf(
			/* translators: 1: account username, 2: post count, 3: thread count, 4: comment count, 5: attachment count */
			__( 'Cleared @%1$s: %2$d post(s), %3$d thread(s), %4$d comment(s), %5$d attachment(s).', 'nostalgie' ),
			$username,
			$result['posts'],
			$result['threads'],
			$result['comments'],
			$result['attachments']
		) );
	}

	/**
	 * Set which WP user owns an imported account.
	 *
	 * The owner may read the account's direct-message threads and owns it under
	 * the `owner` media-access tier. An import records the owner from the WP user
	 * running it, which is no one (0) on a WP-CLI import without the global
	 * `--user=` flag — leaving DM threads unreadable by anyone. Run this
	 * afterward to assign the owner without re-importing.
	 *
	 * ## OPTIONS
	 *
	 * <username>
	 * : The Instagram username, as it appears in the Accounts list.
	 *
	 * <owner>
	 * : The WP user to own the account: a user ID, login, or email address.
	 *
	 * ## EXAMPLES
	 *
	 *   wp nostalgie set-owner yourhandle 1
	 *   wp nostalgie set-owner yourhandle admin
	 *   wp nostalgie set-owner yourhandle you@example.com
	 *
	 * @subcommand set-owner
	 * @when after_wp_load
	 */
	public function set_owner( array $args, array $assoc_args ): void {
		// sanitize_user strips control characters/markup while keeping the
		// handle chars an account row can hold, so this stays an exact match;
		// sanitize_text_field trims the owner token for get_user_by.
		$username = sanitize_user( (string) ( $args[0] ?? '' ) );
		$owner    = sanitize_text_field( (string) ( $args[1] ?? '' ) );
		if ( ! $username || ! $owner ) {
			\WP_CLI::error( __( 'Provide the account username and the owner (WP user ID, login, or email).', 'nostalgie' ) );
		}

		$user = self::resolve_user( $owner );
		if ( ! $user ) {
			/* translators: %s: the WP user ID, login, or email the operator passed */
			\WP_CLI::error( sprintf( __( 'No WP user matches "%s". Pass a user ID, login, or email.', 'nostalgie' ), $owner ) );
		}

		$result = Schema::set_account_owner( $username, $user->ID );
		if ( empty( $result['exists'] ) ) {
			/* translators: %s: account username */
			\WP_CLI::error( sprintf( __( 'No nostalgie account found for @%s.', 'nostalgie' ), $username ) );
		}

		\WP_CLI::success( sprintf(
			/* translators: 1: account username, 2: WP user login, 3: WP user ID */
			__( 'Owner of @%1$s is now %2$s (ID %3$d).', 'nostalgie' ),
			$username,
			$user->user_login,
			$user->ID
		) );
	}

	/**
	 * Resolve a CLI-supplied owner token to a WP user.
	 *
	 * Tries ID, then login, then email — the same forms WP-CLI's global
	 * `--user=` accepts — so an operator need not know which one they have.
	 * A purely numeric token is treated as an ID first.
	 */
	private static function resolve_user( string $token ): ?\WP_User {
		if ( ctype_digit( $token ) ) {
			$user = get_user_by( 'id', (int) $token );
			if ( $user ) {
				return $user;
			}
		}
		$user = get_user_by( 'login', $token );
		if ( ! $user && is_email( $token ) ) {
			$user = get_user_by( 'email', $token );
		}
		return $user ?: null;
	}

	/**
	 * Import an Instagram export ZIP.
	 *
	 * ## OPTIONS
	 *
	 * <zip>
	 * : Path to the Instagram export ZIP file.
	 *
	 * [--since=<date>]
	 * : Only import posts and stories taken on or after this date. Read as UTC,
	 *   as YYYY, YYYY-MM or YYYY-MM-DD; a partial date starts at its first
	 *   instant, so 2021 means 2021-01-01 00:00:00.
	 *
	 * [--until=<date>]
	 * : Only import posts and stories taken on or before this date. Read as UTC,
	 *   in the same formats as --since, but a partial date runs to its last
	 *   instant: 2021 means 2021-12-31 23:59:59 and 2021-05 means 2021-05-31
	 *   23:59:59, so either bound includes everything it names.
	 *
	 * [--media-type=<type>]
	 * : Only import posts and stories of this media type. A post counts as video
	 *   if it holds any video at all, including a single video slide in a
	 *   carousel, so "image" means no video anywhere in it. A mixed carousel is
	 *   skipped whole rather than imported in part.
	 * ---
	 * options:
	 *   - image
	 *   - video
	 * ---
	 *
	 * [--types=<formats>]
	 * : Only import posts of these formats, a comma-separated subset of
	 *   photo, video, carousel, story, reel (default: all). A post's format is
	 *   its cardinality (more than one item is a carousel) then its media type.
	 *   Comments and message threads have no format and are unaffected. Distinct
	 *   from --media-type, which selects by image/video: --types=photo,carousel
	 *   imports single photos and carousels but not stories or reels.
	 *
	 * [--yes]
	 * : Skip the confirmation prompt.
	 *
	 * ## DISCLOSURE
	 *
	 * Before anything is written, this prints what the chosen options will store
	 * on this server and who will be able to see it, then asks to proceed. Pass
	 * `--yes` to skip the prompt for a scripted import.
	 *
	 * ## EXAMPLES
	 *
	 *   wp nostalgie import ~/export.zip
	 *   wp nostalgie import ~/export.zip --since=2021-01-01 --until=2023-08-03
	 *   wp nostalgie import ~/export.zip --media-type=video
	 *   wp nostalgie import ~/export.zip --types=photo,carousel
	 *
	 * @when after_wp_load
	 */
	public function import( array $args, array $assoc_args ): void {
		$zip_path      = $args[0] ?? '';
		$media_type    = isset( $assoc_args['media-type'] ) ? $assoc_args['media-type'] : null;

		if ( $media_type !== null && $media_type !== 'image' && $media_type !== 'video' ) {
			/* translators: %s: the invalid --media-type value the user passed */
			\WP_CLI::error( sprintf( __( 'Invalid --media-type: %s. Must be "image" or "video".', 'nostalgie' ), $media_type ) );
		}

		$types = [];
		if ( isset( $assoc_args['types'] ) ) {
			$types   = array_values( array_filter( array_map( 'trim', explode( ',', (string) $assoc_args['types'] ) ) ) );
			$invalid = array_diff( $types, Importer::IMPORT_FORMATS );
			if ( $invalid ) {
				\WP_CLI::error( sprintf(
					/* translators: 1: the invalid --types value(s), 2: the list of accepted formats */
					__( 'Invalid --types value(s): %1$s. Choose from: %2$s.', 'nostalgie' ),
					implode( ', ', $invalid ),
					implode( ', ', Importer::IMPORT_FORMATS )
				) );
			}
		}


		// PRE: each bound is inclusive at whatever precision was written (see
		// Importer::parse_date_bound()). `--since=` with no value arrives as ''
		// and is rejected as unreadable — it can't mean "no bound", since
		// omitting the flag already means that.
		$since = null;
		if ( isset( $assoc_args['since'] ) ) {
			$since = Importer::parse_date_bound( (string) $assoc_args['since'] );
			if ( $since === null ) {
				/* translators: %s: the invalid date string the user passed */
				\WP_CLI::error( sprintf( __( 'Invalid --since date: %s. Use YYYY, YYYY-MM or YYYY-MM-DD.', 'nostalgie' ), $assoc_args['since'] ) );
			}
		}
		$until = null;
		if ( isset( $assoc_args['until'] ) ) {
			$until = Importer::parse_date_bound( (string) $assoc_args['until'], true );
			if ( $until === null ) {
				/* translators: %s: the invalid date string the user passed */
				\WP_CLI::error( sprintf( __( 'Invalid --until date: %s. Use YYYY, YYYY-MM or YYYY-MM-DD.', 'nostalgie' ), $assoc_args['until'] ) );
			}
		}

		if ( $since !== null && $until !== null && $since > $until ) {
			\WP_CLI::error( __( '--since is after --until, so no post can match.', 'nostalgie' ) );
		}

		if ( ! $zip_path ) {
			\WP_CLI::error( __( 'Please provide the path to the ZIP file.', 'nostalgie' ) );
		}

		if ( ! file_exists( $zip_path ) || ! is_readable( $zip_path ) ) {
			/* translators: %s: path to the ZIP file */
			\WP_CLI::error( sprintf( __( 'File not found or not readable: %s', 'nostalgie' ), $zip_path ) );
		}

		if ( strtolower( pathinfo( $zip_path, PATHINFO_EXTENSION ) ) !== 'zip' ) {
			\WP_CLI::error( __( 'File must be a .zip archive.', 'nostalgie' ) );
		}

		// Last point before anything is written. The nginx notice is unreachable
		// here: SERVER_SOFTWARE is empty under WP-CLI.
		self::print_disclosure( [], $assoc_args );

		\WP_CLI::log( __( 'Opening ZIP…', 'nostalgie' ) );

		$progress = null;

		$on_progress = function ( int $processed, int $total ) use ( &$progress ) {
			if ( $progress === null ) {
				$progress = \WP_CLI\Utils\make_progress_bar( __( 'Importing', 'nostalgie' ), $total );
			}
			$progress->tick();
		};

		try {
			$result = Importer::run( $zip_path, $on_progress, $since, $until, $media_type, $types );
		} catch ( \RuntimeException $e ) {
			\WP_CLI::error( $e->getMessage() );
		}

		if ( $progress ) {
			$progress->finish();
		}

		if ( ! empty( $result['schema_migrated'] ) ) {
			\WP_CLI::log( __( 'Schema was behind the plugin code, so dbDelta ran to update it before importing.', 'nostalgie' ) );
		}

		\WP_CLI::success( sprintf(
			/* translators: %d: number of items imported */
			__( 'Import complete. %d item(s) imported.', 'nostalgie' ),
			$result['processed']
		) );

		// Teaser shown when the archive holds content this import skipped.
		$skipped = $result['skipped'] ?? [];
		if ( array_sum( $skipped ) > 0 ) {
			$closing = __( 'Nostalgie Pro imports those too, and turns your archive into a private gallery you can search, map and browse: https://nostalgie.io/pro', 'nostalgie' );

			\WP_CLI::log( sprintf(
				/* translators: 1: story count, 2: message thread count, 3: comment count, 4: how to import them */
				__( 'Your archive also contains %1$d stories, %2$d message threads, and %3$d comments. %4$s', 'nostalgie' ),
				$skipped['stories'] ?? 0,
				$skipped['threads'] ?? 0,
				$skipped['comments'] ?? 0,
				$closing
			) );
		}
	}

	/**
	 * Generate ffmpeg poster thumbnails for imported videos that lack one.
	 *
	 * New imports get a poster automatically, so this is for videos imported
	 * before ffmpeg was available on this server.
	 *
	 * ## OPTIONS
	 *
	 * [<username>]
	 * : Limit to one account. Omit to process every account.
	 *
	 * [--force]
	 * : Regenerate even when a poster already exists.
	 *
	 * ## EXAMPLES
	 *
	 *   wp nostalgie thumbnails
	 *   wp nostalgie thumbnails yourhandle
	 *   wp nostalgie thumbnails yourhandle --force
	 *
	 * @when after_wp_load
	 */
	public function thumbnails( array $args, array $assoc_args ): void {
		if ( ! VideoThumb::is_available() ) {
			\WP_CLI::error( __( 'ffmpeg was not found. Install it or set NOSTALGIE_FFMPEG in wp-config.php.', 'nostalgie' ) );
		}
		$force = isset( $assoc_args['force'] );

		global $wpdb;
		$accounts_table = $wpdb->prefix . 'nostalgie_accounts';
		$accounts       = isset( $args[0] ) && $args[0] !== ''
			? [ sanitize_user( (string) $args[0] ) ]
			: $wpdb->get_col( $wpdb->prepare( 'SELECT username FROM %i', $accounts_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached

		$targets = [];
		foreach ( $accounts as $account ) {
			$targets = array_merge(
				$targets,
				$force ? VideoThumb::videos_for_account( $account ) : VideoThumb::missing_for_account( $account )
			);
		}

		if ( ! $targets ) {
			\WP_CLI::success( __( 'No videos need a thumbnail.', 'nostalgie' ) );
			return;
		}

		$progress = \WP_CLI\Utils\make_progress_bar(
			/* translators: %d: number of videos */
			sprintf( __( 'Generating %d thumbnail(s)', 'nostalgie' ), count( $targets ) ),
			count( $targets )
		);
		$created = 0;
		foreach ( $targets as $aid ) {
			if ( VideoThumb::generate( (int) $aid, $force ) ) {
				$created++;
			}
			$progress->tick();
		}
		$progress->finish();

		\WP_CLI::success( sprintf(
			/* translators: %1$d: thumbnails created, %2$d: videos attempted */
			__( 'Created %1$d thumbnail(s) of %2$d video(s).', 'nostalgie' ),
			$created,
			count( $targets )
		) );
	}


}
