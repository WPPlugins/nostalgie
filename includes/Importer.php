<?php
namespace Nostalgie;

class Importer {

	const BATCH_SIZE = 5;
	const JOB_TTL    = 3600;

	/** The post `format` values a `--types`/import type filter may name; '' set = "every format". */
	const IMPORT_FORMATS = [ 'photo', 'video', 'carousel', 'story', 'reel' ];

	/** Wall clock one batch aims to spend; a fixed item COUNT alone would walk a slow host into max_execution_time. */
	const BATCH_BUDGET = 20.0;

	/** Keep BELOW the read timeout of whatever proxies PHP (60s nginx default), or a given-up proxy races the next retry against this request's own checkpoint. */
	const ITEM_TIME_LIMIT = 45;

	// Inside uploads/nostalgie/ so MediaGuard's deny already covers a part-uploaded export.
	const TMP_SUBDIR = '/nostalgie/_import_tmp';

	/** Seconds a temp upload may sit unused before sweep_temp_uploads() removes it. */
	const TMP_MAX_AGE = 604800;

	/** Largest export the browser upload takes when NOSTALGIE_UPLOAD_MAX_SIZE is not set: 2 GB. */
	const UPLOAD_MAX_SIZE_DEFAULT = 2147483648;

	/** A media entry may expand to this many times its size in the ZIP. */
	const ZIP_EXPAND_RATIO = 10;

	/** Below this expanded size (10 MB) the ratio is not applied. */
	const ZIP_EXPAND_FLOOR = 10485760;

	/** Largest JSON entry json_entry() reads into memory: 64 MB. */
	const JSON_ENTRY_MAX = 67108864;

	/**
	 * Default max chars kept from a tagged place's Description (search-only
	 * field, never rendered). Aggressive by design: these are Wikipedia-style
	 * summaries, so the search-relevant terms are in the lead sentence(s), not
	 * the walk-on prose. NOSTALGIE_PLACE_DESCRIPTION_LIMIT overrides it.
	 */
	const PLACE_DESCRIPTION_LIMIT_DEFAULT = 300;

	protected static string $account          = '';
	/** @var array{ generation: int, posts_json_geo: bool }|array{} ExportFormat::detect() struct; the mapper reads its per-axis capabilities. */
	protected static array  $export_format    = [];

	// -------------------------------------------------------------------------
	// CLI entry point
	// -------------------------------------------------------------------------

	/**
	 * @param callable|null $on_progress  fn( int $processed, int $total )
	 * @return array{ processed: int, total: int }
	 */
	public static function run( string $zip_path, ?callable $on_progress = null, ?int $since = null, ?int $until = null, ?string $media_type = null, array $types = [] ): array {
		$schema_migrated = Schema::ensure_current();


		// Progressive renditions whenever the host can write them. No option and
		// no flag: it is the environment's answer, not the admin's.
		ProgressiveJpeg::begin();

		// Precondition: run() is the WP-CLI entry point only; its exceptions are
		// caught by \WP_CLI::error() and printed to a terminal, so escaping here
		// would corrupt that output. handle_init() below never reaches this.
		$zip = new \ZipArchive();
		if ( $zip->open( $zip_path ) !== true ) {
			/* translators: %s: path to the ZIP file */
			throw new \RuntimeException( sprintf( __( 'Could not open ZIP file: %s', 'nostalgie' ), $zip_path ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI-only, see run()'s note above
		}

		$account_data          = self::parse_account( $zip );
		static::$account       = $account_data['username'];
		static::$export_format = ExportFormat::detect( $zip );
		static::upsert_account( $account_data );

		$build   = self::build_queue( $zip, $since, $until, $media_type, $types );
		$queue   = $build['queue'];
		$skipped = $build['skipped'];
		$zip->close();

		$total     = count( $queue );
		$processed = 0;

		$zip = new \ZipArchive();
		if ( $zip->open( $zip_path ) !== true ) {
			/* translators: %s: path to the ZIP file */
			throw new \RuntimeException( sprintf( __( 'Could not reopen ZIP file: %s', 'nostalgie' ), $zip_path ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI-only, see run()'s note above
		}

		foreach ( $queue as $item ) {
			self::process_item( $zip, $item );
			$processed++;
			if ( $on_progress ) {
				( $on_progress )( $processed, $total );
			}
		}

		$zip->close();

		ProgressiveJpeg::end();

		Cache::flush();

		return [ 'processed' => $processed, 'total' => $total, 'schema_migrated' => $schema_migrated, 'skipped' => $skipped ];
	}

	// -------------------------------------------------------------------------
	// AJAX dispatcher
	// -------------------------------------------------------------------------

	public static function handle_ajax(): void {
		check_ajax_referer( 'nostalgie_import' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'Unauthorized.', 'nostalgie' ) ], 403 );
		}

		$phase = isset( $_POST['phase'] ) ? sanitize_key( wp_unslash( $_POST['phase'] ) ) : 'init';

		if ( $phase === 'init' ) {
			self::handle_init();
		} elseif ( $phase === 'cancel' ) {
			self::handle_cancel();
		} else {
			self::handle_batch();
		}
	}

	// -------------------------------------------------------------------------
	// Phase: init, validate ZIP, build queue, save to transient
	// -------------------------------------------------------------------------

	// Precondition: private, reachable only via handle_ajax(); the nonce is
	// re-asserted here anyway so a $_POST read always sits behind a
	// verification in the same function that makes it.
	private static function handle_init(): void {
		check_ajax_referer( 'nostalgie_import' );

		$zip_path         = isset( $_POST['zip_path'] ) ? sanitize_text_field( wp_unslash( $_POST['zip_path'] ) ) : '';

		// Same parser as `wp nostalgie import --since/--until`. An invalid
		// string here means a hand-crafted request (the date input already
		// constrains the format), still validated rather than ignored.
		$since = null;
		if ( ! empty( $_POST['since'] ) ) {
			$since = self::parse_date_bound( sanitize_text_field( wp_unslash( $_POST['since'] ) ) );
			if ( $since === null ) {
				wp_send_json_error( [ 'message' => __( 'Invalid start date.', 'nostalgie' ) ] );
			}
		}
		$until = null;
		if ( ! empty( $_POST['until'] ) ) {
			$until = self::parse_date_bound( sanitize_text_field( wp_unslash( $_POST['until'] ) ), true );
			if ( $until === null ) {
				wp_send_json_error( [ 'message' => __( 'Invalid end date.', 'nostalgie' ) ] );
			}
		}
		// 'image'/'video' or no filter; validated rather than silently ignored.
		$media_type = isset( $_POST['media_type'] ) ? sanitize_key( wp_unslash( $_POST['media_type'] ) ) : '';
		if ( $media_type !== '' && $media_type !== 'image' && $media_type !== 'video' ) {
			wp_send_json_error( [ 'message' => __( 'Invalid media type filter.', 'nostalgie' ) ] );
		}
		$media_type = $media_type !== '' ? $media_type : null;

		// Postcondition: the ONLY writer of what this import ran with, so the
		// reload after it shows the same choices.
		$remember = [
			'media_type'          => (string) $media_type,
			'generate_thumbnails' => ! empty( $_POST['generate_thumbnails'] ),
		];
		ImportOptions::update( $remember );

		// Precondition: trust is_temp only when the path actually sits in the
		// chunked-upload temp dir, whatever the client claims.
		$is_temp          = ! empty( $_POST['is_temp'] )
			&& self::temp_upload_path( $zip_path, self::temp_dir() ) !== '';

		if ( ! $zip_path ) {
			wp_send_json_error( [ 'message' => __( 'No path provided.', 'nostalgie' ) ] );
		}

		// $is_temp is already the server's own verdict that the path sits in
		// this site's temp-upload dir.
		if ( ! $is_temp && ! self::may_use_server_paths() ) {
			wp_send_json_error( [ 'message' => __( 'Only a network administrator can import a file from a server path. Upload the export from this computer instead.', 'nostalgie' ) ], 403 );
		}

		$resolved = self::local_zip_path( $zip_path );
		if ( $resolved === '' ) {
			// esc_html: $zip_path is the admin's own $_POST value, and admin.js
			// renders this message via .html(), not .text().
			/* translators: %s: path to the ZIP file */
			wp_send_json_error( [ 'message' => sprintf( __( 'File not found or not readable: %s', 'nostalgie' ), esc_html( $zip_path ) ) ] );
		}

		if ( strtolower( pathinfo( $zip_path, PATHINFO_EXTENSION ) ) !== 'zip' ) {
			wp_send_json_error( [ 'message' => __( 'File must be a .zip archive.', 'nostalgie' ) ] );
		}
		$zip_path = $resolved;

		$zip = new \ZipArchive();
		if ( $zip->open( $zip_path ) !== true ) {
			wp_send_json_error( [ 'message' => __( 'Could not open ZIP file.', 'nostalgie' ) ] );
		}

		// Bring the schema up to the deployed code before the first write, so a
		// site whose tables lag the plugin files can't silently half-import.
		$schema_migrated = Schema::ensure_current();

		$account_data          = self::parse_account( $zip );
		static::$account       = $account_data['username'];
		static::$export_format = ExportFormat::detect( $zip );
		try {
			static::upsert_account( $account_data );
		} catch ( \RuntimeException $e ) {
			// esc_html: this exception's message is developer-authored today, but
			// escape at this output boundary anyway, admin.js renders it via
			// .html(), not .text().
			wp_send_json_error( [ 'message' => esc_html( $e->getMessage() ) ] );
		}

		$build = self::build_queue( $zip, $since, $until, $media_type );
		$queue = $build['queue'];
		$zip->close();

		// Clear out any cancel row whose job never lived to read it (see
		// sweep_cancels), before this run adds a job of its own.
		self::sweep_cancels();

		// The sweep ages a temp upload from its last use, so this import's own
		// ZIP is stamped first.
		if ( $is_temp ) {
			touch( $zip_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- restamps our own temp upload; WP_Filesystem risks an FTP-credential prompt on a background AJAX call
		}
		self::sweep_temp_uploads( self::temp_dir(), time() );

		$job_id = sanitize_key( uniqid( 'nostalgie_', true ) );
		set_transient( $job_id, [
			'zip_path'      => $zip_path,
			'is_temp'       => $is_temp,
			'account'       => $account_data,
			'queue'         => $queue,
			'total'         => count( $queue ),
			'total_weight'  => $build['total_weight'],
			'processed'     => 0,
			'processed_weight' => 0.0,
			'skipped'       => $build['skipped'],
			'failed'        => [],
			'in_flight'     => null,
		], self::JOB_TTL );

		wp_send_json_success( [
			'job_id'          => $job_id,
			'total'           => count( $queue ),
			// Weighted total for the progress bar's fill % (assign_progress_weights).
			'total_weight'    => $build['total_weight'],
			'schema_migrated' => $schema_migrated,
		] );
	}

	// -------------------------------------------------------------------------
	// Phase: batch, process next chunk from the queue
	// -------------------------------------------------------------------------

	// private, reachable only via handle_ajax()'s already-verified request.
	private static function handle_batch(): void {
		check_ajax_referer( 'nostalgie_import' );
		$job_id = isset( $_POST['job_id'] ) ? sanitize_key( wp_unslash( $_POST['job_id'] ) ) : '';
		$job    = get_transient( $job_id );

		if ( ! $job ) {
			wp_send_json_error( [ 'message' => __( 'Job not found or expired.', 'nostalgie' ) ] );
		}

		$zip    = new \ZipArchive();
		$opened = $zip->open( $job['zip_path'] );
		if ( $opened !== true ) {
			delete_transient( $job_id );
			wp_send_json_error( [ 'message' => __( 'Could not reopen ZIP file.', 'nostalgie' ) ] );
		}

		static::$account        = $job['account']['username'] ?? '';

		$job['failed'] = $job['failed'] ?? [];

		// A still-in-flight item means the previous request was killed mid-item.
		// Recorded as failed, never replayed, so it can't kill every retry too.
		if ( ! empty( $job['in_flight'] ) ) {
			$lost             = (string) $job['in_flight'];
			$job['failed'][]  = $lost;
			$job['in_flight'] = null;
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'nostalgie import: skipping an item that killed the previous request [' . $lost . ']' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- gated on WP_DEBUG, never runs in production
			}
		}

		ProgressiveJpeg::begin();

		$budget  = self::budget_from_max_exec( (int) ini_get( 'max_execution_time' ) );
		$started = microtime( true );

		// Asked before the item is shifted off the queue, so a batch that
		// starts already-cancelled does no work at all.
		$cancelled = false;

		for ( $i = 0; $i < self::BATCH_SIZE && $job['queue']; $i++ ) {
			if ( self::cancel_requested( $job_id ) ) {
				$cancelled = true;
				break;
			}

			$item = array_shift( $job['queue'] );

			// Checkpoint BEFORE the work, item already off the queue and named.
			$job['in_flight'] = self::item_label( $item );
			set_transient( $job_id, $job, self::JOB_TTL );

			self::rearm_time_limit();

			$item_started = microtime( true );
			self::process_item( $zip, $item );
			$item_cost = microtime( true ) - $item_started;

			$job['processed']++;
			$job['processed_weight'] = ( $job['processed_weight'] ?? 0.0 ) + ( $item['weight'] ?? 1.0 );
			$job['in_flight'] = null;
			set_transient( $job_id, $job, self::JOB_TTL );

			if ( self::stop_after_item( microtime( true ) - $started, $item_cost, $budget ) ) {
				break;
			}
		}

		ProgressiveJpeg::end();

		$zip->close();

		$done = empty( $job['queue'] );

		// Finished and cancelled both tear the job down; only the client message differs.
		$stopped = $done || $cancelled;

		// Left in place, not auto-deleted: the browser asks before removing it.
		$temp_zip = null;
		if ( $stopped ) {
			delete_transient( $job_id );
			self::clear_cancel( $job_id );
			if ( ! empty( $job['is_temp'] ) && file_exists( $job['zip_path'] ) ) {
				$temp_zip = [
					'path'          => $job['zip_path'],
					'relative_path' => self::temp_relative( $job['zip_path'] ),
				];
			}
			Cache::flush();
		}

		wp_send_json_success( [
			'processed'         => $job['processed'],
			'total'             => $job['total'],
			'processed_weight'  => $job['processed_weight'] ?? $job['processed'],
			'total_weight'      => $job['total_weight'] ?? $job['total'],
			'done'              => $done,
			'cancelled'         => $cancelled,
			// For the client's offer to generate video thumbnails once the job finishes.
			'account'           => $job['account']['username'] ?? '',
			'skipped'           => $stopped ? ( $job['skipped'] ?? [] ) : [],
			'temp_zip'          => $temp_zip,
			'failed'            => count( $job['failed'] ),
		] );
	}

	// -------------------------------------------------------------------------
	// Phase: cancel, ask a running job to stop at its next work unit
	// -------------------------------------------------------------------------

	// private, reachable only via handle_ajax()'s already-verified request.
	private static function handle_cancel(): void {
		check_ajax_referer( 'nostalgie_import' );
		$job_id = isset( $_POST['job_id'] ) ? sanitize_key( wp_unslash( $_POST['job_id'] ) ) : '';

		// A job that has already finished or expired has nothing left to stop,
		// and a flag written for it is a row nothing will ever read or clear.
		if ( ! $job_id || ! get_transient( $job_id ) ) {
			wp_send_json_success( [ 'pending' => false ] );
		}

		self::request_cancel( $job_id );

		wp_send_json_success( [ 'pending' => true ] );
	}

	/** Postcondition: returns $job_id's cancel-flag option name. */
	private static function cancel_option( string $job_id ): string {
		return 'nostalgie_cancel_' . $job_id;
	}

	/** Postcondition: writes $job_id's cancel flag straight through $wpdb, bypassing the options cache. */
	private static function request_cancel( string $job_id ): void {
		global $wpdb;

		// Deliberate options API bypass: get_option()/update_option() cache
		// per-request, which a running batch would never see refreshed.
		$wpdb->replace( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			$wpdb->options,
			[
				'option_name'  => self::cancel_option( $job_id ),
				'option_value' => (string) time(),
				'autoload'     => 'no',
			],
			[ '%s', '%s', '%s' ]
		);
	}

	/**
	 * Postcondition: returns whether $job_id has a pending cancel, uncached
	 * (one indexed lookup per work unit).
	 */
	private static function cancel_requested( string $job_id ): bool {
		global $wpdb;

		// Deliberate options API bypass (see request_cancel()): caching this
		// read is precisely the staleness this design avoids.
		return (bool) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			$wpdb->prepare(
				"SELECT option_id FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
				self::cancel_option( $job_id )
			)
		);
	}

	private static function clear_cancel( string $job_id ): void {
		global $wpdb;

		$wpdb->delete( $wpdb->options, [ 'option_name' => self::cancel_option( $job_id ) ], [ '%s' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
	}

	/** Postcondition: ages out cancel rows whose job died before reading them; never clears live ones. */
	private static function sweep_cancels(): void {
		global $wpdb;

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value < %d",
				$wpdb->esc_like( 'nostalgie_cancel_' ) . '%',
				time() - self::JOB_TTL
			)
		);
	}

	/**
	 * Precondition: $max_exec is the host's max_execution_time (0 = unlimited).
	 * Postcondition: returns a fraction of it, since the budget is checked only
	 * BETWEEN items and must leave room for the one already under way.
	 */
	public static function budget_from_max_exec( int $max_exec ): float {
		return $max_exec > 0
			? min( self::BATCH_BUDGET, $max_exec * 0.5 )
			: self::BATCH_BUDGET;
	}

	/**
	 * Precondition: $item_cost is the actual cost of the last item, priced as
	 * the estimate for the next one (a queue holds one kind of work throughout).
	 */
	public static function stop_after_item( float $elapsed, float $item_cost, float $budget ): bool {
		return $elapsed + $item_cost >= $budget;
	}

	/**
	 * Postcondition: returns "type: filename" when the item names one file (a
	 * post's `media[0]`, a story's flat `uri`), else just the type (threads,
	 * comments).
	 */
	public static function item_label( array $item ): string {
		$type = (string) ( $item['type'] ?? 'item' );
		$uri  = $item['data']['media'][0]['uri'] ?? $item['data']['uri'] ?? '';

		return is_string( $uri ) && $uri !== ''
			? $type . ': ' . basename( $uri )
			: $type;
	}

	/**
	 * Give the item about to run a full execution allowance. A host that has
	 * disabled set_time_limit keeps counting from the top of the request, which
	 * is the other reason a batch is bounded by BATCH_BUDGET and not by
	 * BATCH_SIZE alone.
	 */
	private static function rearm_time_limit(): void {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( self::ITEM_TIME_LIMIT ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- rearms the host's own execution limit for an import batch that can legitimately run long; there is no WP API for this.
		}
	}

	// -------------------------------------------------------------------------
	// Chunked upload: receives an export from the browser one slice at a time.
	// -------------------------------------------------------------------------

	public static function handle_upload_chunk(): void {
		check_ajax_referer( 'nostalgie_import' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'Unauthorized.', 'nostalgie' ) ], 403 );
		}

		// upload_id ties a session's chunks together. It never becomes a file
		// name: upload_file_id() derives that.
		$upload_id    = isset( $_POST['upload_id'] ) ? sanitize_key( wp_unslash( $_POST['upload_id'] ) ) : '';
		$index        = isset( $_POST['chunk_index'] ) ? (int) $_POST['chunk_index'] : -1;
		$total_chunks = isset( $_POST['total_chunks'] ) ? (int) $_POST['total_chunks'] : 0;
		$name         = isset( $_POST['name'] ) ? sanitize_file_name( wp_unslash( $_POST['name'] ) ) : '';

		if ( ! $upload_id || $index < 0 || $total_chunks < 1 ) {
			wp_send_json_error( [ 'message' => __( 'Malformed upload request.', 'nostalgie' ) ] );
		}

		if ( strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) !== 'zip' ) {
			wp_send_json_error( [ 'message' => __( 'File must be a .zip archive.', 'nostalgie' ) ] );
		}

		// A chunk larger than upload_max_filesize arrives with an error code and no
		// tmp file; surface that explicitly so it's not mistaken for a generic miss.
		$chunk_error = isset( $_FILES['chunk']['error'] ) ? (int) $_FILES['chunk']['error'] : UPLOAD_ERR_OK;
		if ( UPLOAD_ERR_INI_SIZE === $chunk_error ) {
			self::log_upload_failure( 'chunk ' . $index . ' exceeded upload_max_filesize (' . ini_get( 'upload_max_filesize' ) . ') [' . $upload_id . ']' );
			wp_send_json_error( [ 'message' => sprintf(
				/* translators: %s: the server's upload_max_filesize value */
				__( 'A chunk exceeded the server upload limit (upload_max_filesize = %s). Reload the page and try again.', 'nostalgie' ),
				ini_get( 'upload_max_filesize' )
			) ] );
		}

		// is_uploaded_file() is the real validation for tmp_name: it confirms the
		// path was assigned by PHP itself to a file uploaded via POST in this exact
		// request, not text a client could ever set. Sanitized first regardless, so
		// no raw superglobal reaches fopen() below.
		$tmp_name = isset( $_FILES['chunk']['tmp_name'] )
			? sanitize_text_field( wp_unslash( $_FILES['chunk']['tmp_name'] ) )
			: '';
		if ( '' === $tmp_name || ! is_uploaded_file( $tmp_name ) ) {
			self::log_upload_failure( 'no chunk received for index ' . $index . ' [' . $upload_id . ']' );
			wp_send_json_error( [ 'message' => __( 'No chunk received.', 'nostalgie' ) ] );
		}

		$dir = self::temp_dir();
		wp_mkdir_p( $dir );
		// Protect the temp dir on disk (self-heals if a deploy wiped uploads).
		MediaGuard::write_uploads_htaccess();

		$file_id = self::upload_file_id( $upload_id, get_current_user_id(), wp_salt() );
		$part    = $dir . '/' . $file_id . '.part';

		// A new upload is the moment to clear out abandoned ones.
		if ( 0 === $index ) {
			self::sweep_temp_uploads( $dir, time() );
		}

		// Absolute offset, not append: makes a re-sent chunk idempotent. Absent
		// chunk_offset (an older client) falls back to a plain append.
		$current = file_exists( $part ) ? (int) filesize( $part ) : 0;
		$offset  = isset( $_POST['chunk_offset'] ) ? (int) $_POST['chunk_offset'] : $current; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified via check_ajax_referer at top
		$offset  = self::chunk_write_offset( $offset, $current );
		if ( $offset >= 0 && ! self::upload_within_limit( $offset + (int) filesize( $tmp_name ), self::upload_max_size() ) ) {
			wp_send_json_error( [ 'message' => sprintf(
				/* translators: 1: a size such as "2 GB", 2: the wp-config constant's name */
				__( 'This file is larger than the %1$s allowed for a browser upload. Copy it to the server with SFTP and choose it there, or raise %2$s in wp-config.php.', 'nostalgie' ),
				esc_html( size_format( self::upload_max_size() ) ),
				'<code>NOSTALGIE_UPLOAD_MAX_SIZE</code>'
			) ] );
		}
		if ( $offset < 0 ) {
			self::log_upload_failure( 'chunk ' . $index . ' offset past assembled bytes (' . $current . ') [' . $upload_id . ']' );
			wp_send_json_error( [ 'message' => __( 'Upload out of sync. Reload the page and try again.', 'nostalgie' ) ] );
		}

		// Raw streams, not WP_Filesystem: avoids re-reading/rewriting the whole
		// accumulated file every request and an FTP-credential prompt on a
		// background call. 'c+b' opens read/write without truncating, so
		// ftruncate() below trims a partial retry (and, at offset 0, any stale
		// partial from an abandoned upload).
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$src = fopen( $tmp_name, 'rb' );
		$dst = fopen( $part, 'c+b' );
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $src || ! $dst ) {
			self::log_upload_failure( 'could not open chunk ' . $index . ' for writing at ' . $part . ' (disk full or permissions?) [' . $upload_id . ']' );
			wp_send_json_error( [ 'message' => __( 'Could not write the upload to disk.', 'nostalgie' ) ] );
		}
		ftruncate( $dst, $offset );
		fseek( $dst, $offset );
		stream_copy_to_stream( $src, $dst );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- raw stream handle for chunked/seeking reads; WP_Filesystem has no streaming API
		fclose( $src );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- raw stream handle for chunked/seeking reads; WP_Filesystem has no streaming API
		fclose( $dst );

		// Final chunk: promote the assembled file to its .zip path.
		if ( $index + 1 >= $total_chunks ) {
			$final = $dir . '/' . $file_id . '.zip';
			wp_delete_file( $final );
			rename( $part, $final ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- promotes the assembled temp file within our own uploads-owned dir; forcing WP_Filesystem init here risks an FTP-credential prompt breaking a background AJAX call
			wp_send_json_success( [
				'done' => true,
				'path' => $final,
				// uploads-relative: for display only, meaningless as a full disk path.
				'relative_path' => self::temp_relative( $final ),
			] );
		}

		wp_send_json_success( [ 'done' => false, 'received' => $index + 1 ] );
	}

	/**
	 * Precondition: $current is the byte length already on disk.
	 * Postcondition: returns $requested if within [0, $current], else -1 (a
	 * lost earlier chunk) for the caller to refuse.
	 */
	public static function chunk_write_offset( int $requested, int $current ): int {
		if ( $requested < 0 || $requested > $current ) {
			return -1;
		}
		return $requested;
	}

	/**
	 * POST: the largest export, in bytes, the browser upload accepts. 0 means
	 *       no limit. Read from the NOSTALGIE_UPLOAD_MAX_SIZE wp-config
	 *       constant, a byte count or a shorthand such as '8G'. It bounds only
	 *       the browser upload: a ZIP already on the server is never measured.
	 */
	public static function upload_max_size(): int {
		if ( ! defined( 'NOSTALGIE_UPLOAD_MAX_SIZE' ) ) {
			return self::UPLOAD_MAX_SIZE_DEFAULT;
		}
		$raw = NOSTALGIE_UPLOAD_MAX_SIZE;
		return max( 0, is_int( $raw ) ? $raw : (int) wp_convert_hr_to_bytes( (string) $raw ) );
	}

	/** PRE: $limit is upload_max_size(), 0 for no limit. */
	public static function upload_within_limit( int $bytes, int $limit ): bool {
		return $limit <= 0 || $bytes <= $limit;
	}

	/**
	 * PRE:  $size and $comp_size are a ZIP entry's expanded and stored sizes.
	 * POST: false for an entry that expands far beyond what it occupies in the
	 *       ZIP. Photos and video are already compressed, so a real media
	 *       entry is about as large stored as expanded. One that claims
	 *       otherwise is a decompression bomb. ZIP_EXPAND_FLOOR exempts small
	 *       files, since a flat-colour image does compress many times over.
	 */
	public static function entry_expansion_ok( int $size, int $comp_size ): bool {
		return $size <= max( self::ZIP_EXPAND_FLOOR, $comp_size * self::ZIP_EXPAND_RATIO );
	}

	/**
	 * PRE:  $entry is an entry name or index in $zip.
	 * POST: the entry's bytes, or false when it is absent, declares more than
	 *       $max bytes, or holds more than it declares. Every JSON read from an
	 *       export goes through here, never getFromName()/getFromIndex(), which
	 *       expand an entry whole into memory whatever its size.
	 */
	public static function json_entry( \ZipArchive $zip, string|int $entry, int $max = self::JSON_ENTRY_MAX ): string|false {
		$stat = is_int( $entry ) ? $zip->statIndex( $entry ) : $zip->statName( $entry );
		if ( ! is_array( $stat ) ) {
			return false;
		}
		$size = (int) $stat['size'];
		if ( $size > $max ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'nostalgie import refused, JSON entry declares ' . $size . ' bytes [' . $stat['name'] . ']' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- gated on WP_DEBUG, never runs in production
			}
			return false;
		}
		if ( $size === 0 ) {
			return '';
		}
		// One byte past the declared size, so an entry that understates it is
		// caught instead of read in full.
		$bytes = is_int( $entry ) ? $zip->getFromIndex( $entry, $size + 1 ) : $zip->getFromName( $entry, $size + 1 );
		return ( is_string( $bytes ) && strlen( $bytes ) <= $size ) ? $bytes : false;
	}

	/**
	 * PRE:  $upload_id is the browser's id for one file (its size and
	 *       modification time), $salt a secret that never leaves the server.
	 * POST: the temp upload's file name, 32 hex characters. The same file from
	 *       the same user always maps to the same name, which is what lets
	 *       handle_upload_probe() find a partial upload to resume. Without
	 *       $salt the name cannot be derived, so knowing a file's size and
	 *       date does not locate it on disk. Never add a time or random input:
	 *       the name would change between attempts and resume would break.
	 */
	public static function upload_file_id( string $upload_id, int $user_id, string $salt ): string {
		return substr( hash_hmac( 'sha256', 'nostalgie_upload|' . $user_id . '|' . $upload_id, $salt ), 0, 32 );
	}

	/**
	 * PRE:  $dir is the chunked-upload temp dir, $now Unix seconds.
	 * POST: every `.part` and `.zip` sitting directly in $dir and unmodified for
	 *       longer than TMP_MAX_AGE is deleted, and the count returned. Nothing
	 *       else in $dir is touched. An abandoned upload is a whole export, so
	 *       it must not outlive its use indefinitely.
	 */
	public static function sweep_temp_uploads( string $dir, int $now ): int {
		$removed = 0;
		foreach ( @scandir( $dir ) ?: [] as $entry ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the dir is absent until the first upload
			$ext = strtolower( pathinfo( $entry, PATHINFO_EXTENSION ) );
			if ( $ext !== 'part' && $ext !== 'zip' ) {
				continue;
			}
			$full  = $dir . '/' . $entry;
			$mtime = is_file( $full ) ? (int) filemtime( $full ) : 0;
			if ( $mtime > 0 && $now - $mtime > self::TMP_MAX_AGE ) {
				wp_delete_file( $full );
				$removed++;
			}
		}
		return $removed;
	}

	/** Precondition: called only from an error branch, never on a normal chunk (would flood the log). */
	private static function log_upload_failure( string $detail ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( 'nostalgie upload: ' . $detail ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- gated on WP_DEBUG, never runs in production
		}
	}

	/** Postcondition: reports bytes already assembled for a chunked upload (0 when nothing is on disk, read by the client as "start from the beginning"). */
	public static function handle_upload_probe(): void {
		check_ajax_referer( 'nostalgie_import' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'Unauthorized.', 'nostalgie' ) ], 403 );
		}

		$upload_id = isset( $_POST['upload_id'] ) ? sanitize_key( wp_unslash( $_POST['upload_id'] ) ) : '';
		if ( ! $upload_id ) {
			wp_send_json_error( [ 'message' => __( 'Malformed upload request.', 'nostalgie' ) ] );
		}

		$file_id  = self::upload_file_id( $upload_id, get_current_user_id(), wp_salt() );
		$part     = self::temp_dir() . '/' . $file_id . '.part';
		$received = file_exists( $part ) ? (int) filesize( $part ) : 0;

		wp_send_json_success( [ 'received_bytes' => $received ] );
	}

	/**
	 * PRE:  $path is untrusted.
	 * POST: the resolved path of a readable local file, else ''. A path carrying
	 *       a scheme is refused before any filesystem call: file_exists() and
	 *       realpath() hand `http://` or `phar://` to a stream wrapper.
	 */
	public static function local_zip_path( string $path ): string {
		if ( $path === '' || str_contains( $path, '://' ) ) {
			return '';
		}
		$real = realpath( $path );
		return ( $real !== false && is_file( $real ) && is_readable( $real ) ) ? $real : '';
	}

	/** POST: the chunked-upload temp dir, absolute, no trailing slash. */
	private static function temp_dir(): string {
		return wp_upload_dir()['basedir'] . self::TMP_SUBDIR;
	}

	/** POST: $path's uploads-relative form, for display only. */
	private static function temp_relative( string $path ): string {
		return 'uploads' . self::TMP_SUBDIR . '/' . basename( $path );
	}

	/**
	 * PRE:  $path is untrusted. $dir is the chunked-upload temp dir.
	 * POST: the resolved path of an entry sitting directly in $dir, else ''.
	 *       The parent is compared after realpath(), so `..` segments and a
	 *       symlinked parent resolve before the comparison. A string prefix
	 *       test passes `<dir>/../../wp-config.php`.
	 */
	public static function temp_upload_path( string $path, string $dir ): string {
		$real_dir = realpath( $dir );
		$name     = basename( $path );
		if ( $path === '' || $name === '' || $real_dir === false || realpath( dirname( $path ) ) !== $real_dir ) {
			return '';
		}
		return $real_dir . DIRECTORY_SEPARATOR . $name;
	}

	/** PRE: only temp_upload_path() decides what may be deleted, or a POST body could name any path on the server. */
	public static function handle_delete_upload(): void {
		check_ajax_referer( 'nostalgie_import' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'Unauthorized.', 'nostalgie' ) ], 403 );
		}

		$path = isset( $_POST['path'] ) ? sanitize_text_field( wp_unslash( $_POST['path'] ) ) : '';
		$path = self::temp_upload_path( $path, self::temp_dir() );

		if ( $path === '' ) {
			wp_send_json_error( [ 'message' => __( 'That file is not a temporary upload.', 'nostalgie' ) ] );
		}

		if ( file_exists( $path ) ) {
			wp_delete_file( $path );
		}

		wp_send_json_success();
	}

	// -------------------------------------------------------------------------
	// Server file browser: lists directories + .zip files so the admin can pick
	// an export already on the server instead of re-uploading it. manage_options
	// plus may_use_server_paths(); grants no new reach beyond what the import
	// field already allows.
	// -------------------------------------------------------------------------

	/**
	 * PRE:  $multisite is is_multisite(), $super_admin is is_super_admin().
	 * POST: true when the caller may name a path anywhere on the server. On a
	 *       network, `manage_options` belongs to each site's administrator, who
	 *       does not own the server: a server path there reaches other sites'
	 *       uploads, pending exports included. Only a super admin passes. On a
	 *       single site every `manage_options` holder passes.
	 */
	public static function server_paths_allowed( bool $multisite, bool $super_admin ): bool {
		return ! $multisite || $super_admin;
	}

	/** PRE: the caller already holds `manage_options`. This narrows it, never replaces it. */
	public static function may_use_server_paths(): bool {
		return self::server_paths_allowed( is_multisite(), is_super_admin() );
	}

	public static function handle_browse(): void {
		check_ajax_referer( 'nostalgie_import' );

		if ( ! current_user_can( 'manage_options' ) || ! self::may_use_server_paths() ) {
			wp_send_json_error( [ 'message' => __( 'Unauthorized.', 'nostalgie' ) ], 403 );
		}

		$path = isset( $_POST['path'] ) ? sanitize_text_field( wp_unslash( $_POST['path'] ) ) : '';
		if ( $path === '' ) {
			// Default starting point: the uploads dir, the one place an admin can
			// put an export without shell access (and where a browser upload's
			// temp zip already lands). Falls back to the server account's home
			// dir, then the WordPress root.
			$uploads = wp_upload_dir();
			$path    = ( empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) && is_dir( $uploads['basedir'] ) )
				? $uploads['basedir']
				: ( getenv( 'HOME' ) ?: ABSPATH );
		}

		$real = realpath( $path );
		if ( $real === false || ! is_dir( $real ) || ! is_readable( $real ) ) {
			wp_send_json_error( [ 'message' => __( 'Folder not found or not readable.', 'nostalgie' ) ] );
		}

		$dirs  = [];
		$files = [];
		foreach ( scandir( $real ) ?: [] as $entry ) {
			if ( $entry === '.' || $entry === '..' ) {
				continue;
			}
			$full = $real . DIRECTORY_SEPARATOR . $entry;
			if ( is_dir( $full ) ) {
				$dirs[] = [ 'name' => $entry, 'path' => $full ];
			} elseif ( strtolower( pathinfo( $entry, PATHINFO_EXTENSION ) ) === 'zip' ) {
				$files[] = [ 'name' => $entry, 'path' => $full, 'size' => @filesize( $full ) ?: 0 ];
			}
			if ( count( $dirs ) + count( $files ) >= 2000 ) {
				break; // guard against pathological directories
			}
		}

		$cmp = static fn( $a, $b ) => strnatcasecmp( $a['name'], $b['name'] );
		usort( $dirs, $cmp );
		usort( $files, $cmp );

		$parent = dirname( $real );

		wp_send_json_success( [
			'path'   => $real,
			'parent' => ( $parent !== $real ) ? $parent : null, // null at filesystem root
			'dirs'   => $dirs,
			'files'  => $files,
		] );
	}

	// -------------------------------------------------------------------------
	// Queue builder, reads JSON manifests from ZIP
	// -------------------------------------------------------------------------

	/** Precondition: $ts is Unix seconds; a null $since/$until is open-ended. */
	public static function in_date_range( int $ts, ?int $since, ?int $until ): bool {
		if ( $since !== null && $ts < $since ) {
			return false;
		}
		if ( $until !== null && $ts > $until ) {
			return false;
		}
		return true;
	}

	/**
	 * Precondition: $value is `YYYY`, `YYYY-MM` or `YYYY-MM-DD`; anything else
	 * (including an impossible calendar date) returns null.
	 * Postcondition: returns UTC seconds at the FIRST instant the value names,
	 * or, when $end, the LAST — never strtotime(), which reads a lone `2021`
	 * as a time of day and snaps every partial value to its first instant.
	 */
	public static function parse_date_bound( string $value, bool $end = false ): ?int {
		if ( ! preg_match( '/^(\d{4})(?:-(\d{1,2})(?:-(\d{1,2}))?)?$/', trim( $value ), $m ) ) {
			return null;
		}

		$year  = (int) $m[1];
		$month = isset( $m[2] ) ? (int) $m[2] : null;
		$day   = isset( $m[3] ) ? (int) $m[3] : null;

		// Fill the unwritten parts: a start bound takes the earliest instant the
		// value covers, an end bound the latest.
		$month ??= $end ? 12 : 1;
		$day   ??= $end ? (int) gmdate( 't', gmmktime( 0, 0, 0, $month, 1, $year ) ) : 1;

		if ( ! checkdate( $month, $day, $year ) ) {
			return null;
		}

		return $end
			? gmmktime( 23, 59, 59, $month, $day, $year )
			: gmmktime( 0, 0, 0, $month, $day, $year );
	}

	/** The single video signal, the export JSON has no is_video field. */
	public static function is_video_uri( string $uri ): bool {
		return str_ends_with( $uri, '.mp4' );
	}

	/** True when ANY item is a video. */
	protected static function post_has_video( array $media_items ): bool {
		foreach ( $media_items as $m ) {
			if ( self::is_video_uri( $m['uri'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/** Pure media-type filter predicate. Queue items are atomic. */
	public static function media_type_matches( bool $has_video, ?string $media_type ): bool {
		return match ( $media_type ) {
			'video' => $has_video,
			'image' => ! $has_video,
			default => true,
		};
	}

	/** The post-level `format` of a media array: CARDINALITY first (>1 → carousel), then extension. The single writer of this rule; import_post and the type filter both read it so they cannot disagree. */
	public static function post_format( array $media_items ): string {
		return count( $media_items ) > 1
			? 'carousel'
			: ( self::is_video_uri( $media_items[0]['uri'] ?? '' ) ? 'video' : 'photo' );
	}

	/**
	 * PRE: $types is a subset of IMPORT_FORMATS, or [] for "every format".
	 * POST: true when the queue item's post-format is wanted. Comments and
	 * threads have no format and always pass: they are governed by the
	 * archive-depth boundary and --include-messages, not by this filter.
	 */
	public static function type_wanted( array $item, array $types ): bool {
		if ( ! $types ) {
			return true;
		}
		$format = match ( $item['type'] ) {
			'reel'  => 'reel',
			'story' => 'story',
			'post'  => self::post_format( $item['data']['media'] ?? [] ),
			default => null,
		};
		return $format === null || in_array( $format, $types, true );
	}

	/**
	 * @return array{ queue: array, skipped: array{ stories: int, threads: int, comments: int } }
	 */
	private static function build_queue( \ZipArchive $zip, ?int $since = null, ?int $until = null, ?string $media_type = null, array $types = [] ): array {
		$queue    = [];
		$filtered = ( $since !== null || $until !== null );

		// posts.json overlays hashtags/place/geo onto matching posts_1.json items
		// by media basename; not imported directly (different schema).
		$extra_hashtags = self::parse_extra_hashtags( $zip );
		$extra_places   = self::parse_extra_places( $zip );
		$extra_geo      = [];

		// posts.json uses a different label_values schema, not the flat array we parse.
		// Only posts_1.json / posts_2.json … carry the parseable format.
		for ( $n = 1; ; $n++ ) {
			$posts_json = self::json_entry( $zip, "your_instagram_activity/media/posts_{$n}.json" );
			if ( $posts_json === false ) {
				break;
			}
			foreach ( self::normalize_post_list( json_decode( $posts_json, true ) ) as $post ) {
				$ts = (int) ( $post['creation_timestamp'] ?? ( $post['media'][0]['creation_timestamp'] ?? 0 ) );
				if ( $filtered && $ts > 0 && ! self::in_date_range( $ts, $since, $until ) ) {
					continue;
				}
				if ( ! self::media_type_matches( self::post_has_video( $post['media'] ?? [] ), $media_type ) ) {
					continue;
				}
				$fbid    = pathinfo( basename( $post['media'][0]['uri'] ?? '' ), PATHINFO_FILENAME );
				$queue[] = [
					'type'           => 'post',
					'data'           => $post,
					'archived'       => false,
					'extra_hashtags' => $extra_hashtags[ $fbid ] ?? [],
					'extra_place'    => $extra_places[ $fbid ] ?? null,
					'extra_geo'      => $extra_geo[ $fbid ] ?? null,
				];
			}
		}

		$archived_json = self::json_entry( $zip, 'your_instagram_activity/media/archived_posts.json' );
		if ( $archived_json ) {
			$archived = json_decode( $archived_json, true ) ?? [];
			foreach ( self::normalize_post_list( $archived['ig_archived_post_media'] ?? [] ) as $post ) {
				$ts = (int) ( $post['creation_timestamp'] ?? ( $post['media'][0]['creation_timestamp'] ?? 0 ) );
				if ( $filtered && $ts > 0 && ! self::in_date_range( $ts, $since, $until ) ) {
					continue;
				}
				if ( ! self::media_type_matches( self::post_has_video( $post['media'] ?? [] ), $media_type ) ) {
					continue;
				}
				$fbid    = pathinfo( basename( $post['media'][0]['uri'] ?? '' ), PATHINFO_FILENAME );
				$queue[] = [
					'type'           => 'post',
					'data'           => $post,
					'archived'       => true,
					'extra_hashtags' => $extra_hashtags[ $fbid ] ?? [],
					'extra_place'    => $extra_places[ $fbid ] ?? null,
					'extra_geo'      => $extra_geo[ $fbid ] ?? null,
				];
			}
		}

		// Reels are published media like posts, not archive extras: both editions.
		$queue = array_merge( $queue, self::queue_reels( $zip, $since, $until, $media_type ) );

		$skipped = self::count_archive_extras( $zip );

		// Post-format filter (--types): drop post/story/reel items of an unwanted
		// format, once every source has contributed. Comments and threads have no
		// format and pass through. Before weighting, so progress reflects only
		// what will import.
		if ( $types ) {
			$queue = array_values( array_filter( $queue, static fn( $i ) => self::type_wanted( $i, $types ) ) );
		}

		self::assign_progress_weights( $queue );

		return [ 'queue' => $queue, 'skipped' => $skipped, 'total_weight' => array_sum( array_column( $queue, 'weight' ) ) ];
	}

	/**
	 * PRE: $decoded is json_decode of posts_1.json or of an `ig_archived_post_media`
	 * value. A single-post account exports either as the bare post OBJECT
	 * `{ media: [...] }`, not a one-element array.
	 * POST: a list of post objects. A post object has a top-level `media` key and
	 * a list does not, so that key tells them apart: the lone object is wrapped.
	 */
	private static function normalize_post_list( mixed $decoded ): array {
		if ( ! is_array( $decoded ) ) {
			return [];
		}
		return isset( $decoded['media'] ) ? [ $decoded ] : $decoded;
	}

	/**
	 * PRE: reels.json is `{ ig_reels_media: [ { media: [ <reel> ] } ] }`.
	 * POST: one queue item per reel, under the same date/media-type filters as the posts loop.
	 */
	private static function queue_reels( \ZipArchive $zip, ?int $since, ?int $until, ?string $media_type ): array {
		$json = self::json_entry( $zip, 'your_instagram_activity/media/reels.json' );
		if ( ! $json ) {
			return [];
		}

		$filtered = ( $since !== null || $until !== null );
		$queue    = [];
		foreach ( ( json_decode( $json, true ) ?? [] )['ig_reels_media'] ?? [] as $group ) {
			foreach ( $group['media'] ?? [] as $reel ) {
				$ts = (int) ( $reel['creation_timestamp'] ?? 0 );
				if ( $filtered && $ts > 0 && ! self::in_date_range( $ts, $since, $until ) ) {
					continue;
				}
				if ( ! self::media_type_matches( self::is_video_uri( $reel['uri'] ?? '' ), $media_type ) ) {
					continue;
				}
				$queue[] = [ 'type' => 'reel', 'data' => $reel ];
			}
		}
		return $queue;
	}

	/**
	 * Postcondition: sets $item['weight'] by media/message count, then rescales
	 * comments+threads down to ~1/5 of the total — a comment or thread costs a
	 * fraction of a post/story sideload, so counting every item as one unit
	 * would make the progress bar leap through comments and crawl through media.
	 */
	private static function assign_progress_weights( array &$queue ): void {
		$media_weight = 0.0;
		$text_weight  = 0.0;

		foreach ( $queue as &$item ) {
			switch ( $item['type'] ) {
				case 'post':
					$item['weight'] = (float) max( 1, count( $item['data']['media'] ?? [] ) );
					break;
				case 'thread':
					$item['weight'] = (float) max( 1, count( $item['data']['messages'] ?? [] ) );
					break;
				case 'story':
				case 'comment':
				default:
					$item['weight'] = 1.0;
					break;
			}
			if ( $item['type'] === 'comment' || $item['type'] === 'thread' ) {
				$text_weight += $item['weight'];
			} else {
				$media_weight += $item['weight'];
			}
		}
		unset( $item );

		// text / ( media + text ) = 0.2  =>  text = media / 4. Only meaningful
		// against actual media weight; an all-comments/thread queue (a date
		// filter that excluded every post/story) has nothing to be 20% of, so
		// it falls back to an honest 1:1 count instead.
		if ( $text_weight > 0 && $media_weight > 0 ) {
			$scale = ( $media_weight / 4 ) / $text_weight;
			foreach ( $queue as &$item ) {
				if ( $item['type'] === 'comment' || $item['type'] === 'thread' ) {
					$item['weight'] *= $scale;
				}
			}
			unset( $item );
		}
	}

	/** Postcondition: returns story/thread/comment counts, for the post-import upsell notice. */
	private static function count_archive_extras( \ZipArchive $zip ): array {
		$stories_json = self::json_entry( $zip, 'your_instagram_activity/media/stories.json' );
		$stories      = $stories_json
			? count( ( json_decode( $stories_json, true ) ?? [] )['ig_stories'] ?? [] )
			: 0;

		$comments    = 0;
		$thread_dirs = [];
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$name = $zip->getNameIndex( $i );
			if ( preg_match( '#^your_instagram_activity/comments/post_comments_\d+\.json$#', $name ) ) {
				$comments += count( json_decode( self::json_entry( $zip, $i ), true ) ?? [] );
			} elseif ( preg_match(
				'#^(your_instagram_activity/messages/(inbox|message_requests)/[^/]+)/message_\d+\.json$#',
				$name,
				$m
			) ) {
				$thread_dirs[ $m[1] ] = true;
			}
		}

		return [ 'stories' => $stories, 'threads' => count( $thread_dirs ), 'comments' => $comments ];
	}

	// -------------------------------------------------------------------------
	// Item processors
	// -------------------------------------------------------------------------

	private static function process_item( \ZipArchive $zip, array $item ): void {
		if ( $item['type'] === 'post' ) {
			self::import_post( $zip, $item );
			return;
		}
		if ( $item['type'] === 'reel' ) {
			self::import_reel( $zip, $item );
			return;
		}
	}

	protected static function import_post( \ZipArchive $zip, array $item ): void {
		global $wpdb;

		$data        = $item['data'];
		$archived    = $item['archived'] ?? false;
		$media_items = $data['media'] ?? [];

		// Precondition: identity and shape below are read from the FULL media
		// array — source_uri, format and carousel position all silently break
		// if a caller ever narrows it to a filtered subset first.
		$caption    = self::decode( $data['title'] ?? ( $media_items[0]['title'] ?? '' ) );
		$timestamp  = (int) ( $data['creation_timestamp'] ?? ( $media_items[0]['creation_timestamp'] ?? time() ) );
		$first_uri  = $media_items[0]['uri'] ?? '';
		$source_uri = basename( $first_uri );
		$count      = count( $media_items );
		$format     = self::post_format( $media_items );

		if ( static::post_exists( static::$account, $source_uri ) ) {
			// Enrich-by-reimport. Place before location: the tagged place name
			// this writes must be in place before the location step that reads it.
			static::backfill_place( $source_uri, $item['extra_place'] ?? null );
			static::sync_archived( $source_uri, $archived );
			return;
		}

		$place            = $item['extra_place'] ?? null;
		$location_name_id = 0;
		if ( $place && ! empty( $place['name'] ) ) {
			$location_name_id = self::sync_place_cluster( $place['name'], $place['aliases'] ?? [], $place['description'] ?? '' );
		}

		// Precondition: `hidden` is deliberately absent — the app's own
		// public/private decision, never written by an import.
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table, no core API
			$wpdb->prefix . 'nostalgie_posts',
			[
				'account'          => static::$account,
				'caption'          => $caption,
				'taken_at'         => $timestamp,
				'archived'         => $archived ? 1 : 0,
				'format'           => $format,
				'source_app'       => $media_items[0]['cross_post_source']['source_app'] ?? '',
				'source_uri'       => $source_uri,
				'location_name_id' => $location_name_id,
			],
			[ '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%d' ]
		);

		$post_id = (int) $wpdb->insert_id;
		if ( ! $post_id ) {
			return;
		}

		$hashtags = array_values( array_unique( array_merge(
			self::extract_hashtags( $caption ),
			$item['extra_hashtags'] ?? []
		) ) );
		foreach ( $hashtags as $tag ) {
			$hashtag_id = self::get_or_create_hashtag( $tag );
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table, no core API
				$wpdb->prefix . 'nostalgie_post_hashtags',
				[ 'post_id' => $post_id, 'hashtag_id' => $hashtag_id ],
				[ '%d', '%d' ]
			);
		}

		// First EXIF fix found across the post's media; resolved into a single
		// write after the loop (see the note where it is read).
		$location = null;

		foreach ( $media_items as $i => $m ) {
			$uri = $m['uri'] ?? '';
			if ( ! $uri ) {
				continue;
			}

			// Carousel slide position ("n of N") becomes the attachment Description.
			$description = '';
			if ( $count > 1 ) {
				$description = sprintf(
					/* translators: 1: position of this media within the carousel, 2: total media count */
					__( '%1$d of %2$d', 'nostalgie' ),
					$i + 1,
					$count
				);
			}

			$attachment_id = static::sideload_from_zip( $zip, $uri, $caption, $timestamp, $description );
			$dims          = $attachment_id ? wp_get_attachment_metadata( $attachment_id ) : [];
			static::tag_media( $attachment_id, $format, $archived );

			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table, no core API
				$wpdb->prefix . 'nostalgie_post_media',
				[
					'post_id'       => $post_id,
					'attachment_id' => $attachment_id,
					'uri'           => $uri,
					'basename'      => basename( $uri ),
					'type'          => self::is_video_uri( $uri ) ? 'video' : 'photo',
					'sort_order'    => $i,
					'width'         => $dims['width'] ?? null,
					'height'        => $dims['height'] ?? null,
				],
				[ '%d', '%d', '%s', '%s', '%s', '%d', '%d', '%d' ]
			);

			// Never `break` here: the posts.json overlay below covers carousels,
			// so bailing on the first EXIF hit would truncate one to its first photo.
		}

		// EXIF first, then the posts.json overlay.
		static::apply_location( $post_id, $location ?: ( $item['extra_geo'] ?? null ) );
	}

	/**
	 * PRE: $item['data'] is one reels.json `ig_reels_media[].media[]` element.
	 * POST: one nostalgie_posts row (format='reel') and its single video media
	 * row. A reel has no posts.json entry, so no hashtag/place/geo overlay applies.
	 */
	protected static function import_reel( \ZipArchive $zip, array $item ): void {
		global $wpdb;

		$data       = $item['data'];
		$uri        = $data['uri'] ?? '';
		$source_uri = basename( $uri );
		$timestamp  = (int) ( $data['creation_timestamp'] ?? time() );
		$caption    = self::decode( $data['title'] ?? '' ) ?: gmdate( 'Y-m-d', $timestamp );

		if ( static::reel_exists( static::$account, $source_uri ) ) {
			return;
		}

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table, no core API
			$wpdb->prefix . 'nostalgie_posts',
			[
				'account'    => static::$account,
				'caption'    => $caption,
				'taken_at'   => $timestamp,
				'archived'   => 0,
				'format'     => 'reel',
				'source_app' => $data['cross_post_source']['source_app'] ?? '',
				'source_uri' => $source_uri,
			],
			[ '%s', '%s', '%d', '%d', '%s', '%s', '%s' ]
		);

		$post_id = (int) $wpdb->insert_id;
		if ( ! $post_id ) {
			return;
		}

		foreach ( self::extract_hashtags( $caption ) as $tag ) {
			$hashtag_id = self::get_or_create_hashtag( $tag );
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table, no core API
				$wpdb->prefix . 'nostalgie_post_hashtags',
				[ 'post_id' => $post_id, 'hashtag_id' => $hashtag_id ],
				[ '%d', '%d' ]
			);
		}

		$attachment_id = static::sideload_from_zip( $zip, $uri, $caption, $timestamp );
		$dims          = $attachment_id ? wp_get_attachment_metadata( $attachment_id ) : [];
		static::tag_media( $attachment_id, 'reel', false );

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table, no core API
			$wpdb->prefix . 'nostalgie_post_media',
			[
				'post_id'       => $post_id,
				'attachment_id' => $attachment_id,
				'uri'           => $uri,
				'basename'      => basename( $uri ),
				'type'          => self::is_video_uri( $uri ) ? 'video' : 'photo',
				'sort_order'    => 0,
				'width'         => $dims['width'] ?? null,
				'height'        => $dims['height'] ?? null,
			],
			[ '%d', '%d', '%s', '%s', '%s', '%d', '%d', '%d' ]
		);

		$location = null;
		static::apply_location( $post_id, $location );
	}

	/** Invariant: the single writer for location_lat/location_lng — do not add a second one. */
	protected static function apply_location( int $post_id, ?array $location ): void {
	}

	// -------------------------------------------------------------------------
	// Duplicate detection (protected so test subclasses can override)
	// -------------------------------------------------------------------------

	protected static function post_exists( string $account, string $source_uri ): bool {
		global $wpdb;
		$posts_table = $wpdb->prefix . 'nostalgie_posts';
		return (bool) $wpdb->get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			'SELECT id FROM %i WHERE account = %s AND source_uri = %s',
			$posts_table,
			$account,
			$source_uri
		) );
	}

	/** Format-scoped like story_exists: a reel dedups on (account, source_uri, format='reel'), the table's UNIQUE KEY. */
	protected static function reel_exists( string $account, string $source_uri ): bool {
		global $wpdb;
		$posts_table = $wpdb->prefix . 'nostalgie_posts';
		return (bool) $wpdb->get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			"SELECT id FROM %i WHERE account = %s AND source_uri = %s AND format = 'reel'",
			$posts_table,
			$account,
			$source_uri
		) );
	}

	// -------------------------------------------------------------------------
	// posts.json hashtag + place overlay
	// -------------------------------------------------------------------------

	/** Postcondition: returns slug => [name, aliases] from posts.json, keyed by every URI in the entry (a carousel's fbid never appears in posts_1.json). */
	public static function parse_extra_places( \ZipArchive $zip ): array {
		$json = self::json_entry( $zip, 'your_instagram_activity/media/posts.json' );
		if ( ! $json ) {
			return [];
		}

		$map = [];
		foreach ( json_decode( $json, true ) ?? [] as $post ) {
			$place = self::find_place( $post );
			if ( ! $place ) {
				continue;
			}

			$uris = [];
			self::collect_uris( $post, $uris );
			foreach ( $uris as $uri ) {
				$slug = pathinfo( basename( $uri ), PATHINFO_FILENAME );
				if ( $slug !== '' ) {
					$map[ $slug ] = $place;
				}
			}
		}

		return $map;
	}

	/** Postcondition: returns [name, aliases, description] for the first non-empty Place subtree in $node, or null. */
	private static function find_place( mixed $node ): ?array {
		if ( ! is_array( $node ) ) {
			return null;
		}
		if ( ( $node['title'] ?? '' ) === 'Place' ) {
			foreach ( $node['dict'] ?? [] as $entry ) {
				$name        = '';
				$aliases     = [];
				$description = '';
				foreach ( $entry['dict'] ?? [] as $field ) {
					$label = $field['label'] ?? '';
					if ( $label === 'Name' && ! empty( $field['value'] ) ) {
						$name = self::decode( $field['value'] );
					} elseif ( $label === 'Alternative names' && ! empty( $field['vec'] ) ) {
						foreach ( $field['vec'] as $v ) {
							if ( ! empty( $v['value'] ) ) {
								$aliases[] = self::decode( $v['value'] );
							}
						}
					} elseif ( $label === 'Description' && ! empty( $field['value'] ) ) {
						$description = self::sanitize_place_description( self::decode( $field['value'] ) );
					}
				}
				if ( $name !== '' ) {
					return [
						'name'        => $name,
						'aliases'     => array_values( array_unique( $aliases ) ),
						'description' => $description,
					];
				}
			}
		}
		foreach ( $node as $child ) {
			$found = self::find_place( $child );
			if ( $found !== null ) {
				return $found;
			}
		}
		return null;
	}

	/**
	 * PRE: $html is a Facebook/Instagram place-page Description, which can carry
	 * markup (`<p>`, `<h2>`, `<a href="/pages/w/...">`) despite the export's own
	 * schema never declaring a type for it.
	 * POST: plain text via WordPress's own `wp_strip_all_tags( $text, true )` —
	 * never a hand-rolled tag stripper or a bespoke whitespace regex, that one
	 * call already owns `<script>`/`<style>` content removal, tag stripping,
	 * AND (via `$remove_breaks = true`) collapsing runs of space/tab/newline
	 * down to one space, and is the wordpress.org-reviewed way to do all of it.
	 * Then entity-decoded (`html_entity_decode()`, PHP core) and truncated
	 * (`mb_substr()`, PHP core) to `place_description_limit()`. The only literal
	 * transform here is a plain `str_replace( '>', '> ' )` before stripping: the
	 * export's block-level markup (`</p><h2>…`) carries no whitespace of its
	 * own, so stripping tags with nothing between them fuses adjacent words
	 * ("...California" + "Geography..." -> "CaliforniaGeography"), which is
	 * exactly wrong for a field whose only purpose is token search — spacing
	 * insurance around the tag boundary, not a substitute for what
	 * `wp_strip_all_tags()` does. Never rendered, never returned by any API
	 * response — matched against in SQL only.
	 */
	private static function sanitize_place_description( string $html ): string {
		$text = str_replace( '>', '> ', $html );
		$text = wp_strip_all_tags( $text, true );
		$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
		return mb_substr( $text, 0, static::place_description_limit(), 'UTF-8' );
	}

	/** POST: wp-config NOSTALGIE_PLACE_DESCRIPTION_LIMIT overrides PLACE_DESCRIPTION_LIMIT_DEFAULT (0 stores nothing). */
	protected static function place_description_limit(): int {
		if ( defined( 'NOSTALGIE_PLACE_DESCRIPTION_LIMIT' ) ) {
			return max( 0, (int) NOSTALGIE_PLACE_DESCRIPTION_LIMIT );
		}
		return self::PLACE_DESCRIPTION_LIMIT_DEFAULT;
	}



	private static function parse_extra_hashtags( \ZipArchive $zip ): array {
		$json = self::json_entry( $zip, 'your_instagram_activity/media/posts.json' );
		if ( ! $json ) {
			return [];
		}

		$map = [];
		foreach ( json_decode( $json, true ) ?? [] as $post ) {
			$tags = [];
			foreach ( $post['label_values'] ?? [] as $lv ) {
				if ( ( $lv['title'] ?? '' ) !== 'Hashtags' ) {
					continue;
				}
				foreach ( $lv['dict'] ?? [] as $tag_dict ) {
					foreach ( $tag_dict['dict'] ?? [] as $field ) {
						if ( ( $field['label'] ?? '' ) === 'Name' && ! empty( $field['value'] ) ) {
							$tags[] = strtolower( $field['value'] );
						}
					}
				}
			}

			if ( ! $tags ) {
				continue;
			}

			$tags = array_values( array_unique( $tags ) );
			$uris = [];
			self::collect_uris( $post, $uris );
			foreach ( $uris as $uri ) {
				$slug = pathinfo( basename( $uri ), PATHINFO_FILENAME );
				if ( $slug !== '' ) {
					$map[ $slug ] = $tags;
				}
			}
		}

		return $map;
	}

	protected static function collect_uris( mixed $node, array &$out ): void {
		if ( ! is_array( $node ) ) {
			return;
		}
		foreach ( $node as $key => $value ) {
			if ( $key === 'uri' && is_string( $value ) && $value !== '' ) {
				$out[] = $value;
			} else {
				self::collect_uris( $value, $out );
			}
		}
	}

	// -------------------------------------------------------------------------
	// Account
	// -------------------------------------------------------------------------

	private static function parse_account( \ZipArchive $zip ): array {
		$json    = self::json_entry( $zip, 'personal_information/personal_information/personal_information.json' );
		$smd     = $json ? ( json_decode( $json, true )['profile_user'][0]['string_map_data'] ?? [] ) : [];

		$profile_json = self::json_entry( $zip, 'personal_information/personal_information/instagram_profile_information.json' );
		$profile      = $profile_json ? json_decode( $profile_json, true ) : [];

		$is_private = ( ( $smd['Private Account']['value'] ?? '' ) === 'True' );
		return [
			'username'     => self::decode( $smd['Username']['value'] ?? '' ),
			'display_name' => self::decode( $smd['Name']['value'] ?? '' ),
			'private'      => $is_private ? 1 : 0,
			'fbid'         => $profile['fbid'] ?? '',
			'is_public'    => $is_private ? 0 : 1,
			'imported_at'  => time(),
		];
	}


	/** Postcondition: returns the WP user running this import, 0 when there is none (every WP-CLI run without --user=). */
	protected static function current_user_id(): int {
		return function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
	}

	/**
	 * Precondition: must run for EVERY attachment the importer registers or
	 * adopts — one left untagged matches no MediaVisibility-scoped query.
	 * Postcondition: sets the `_nostalgie` marker and the owning account, and
	 * stores the attachment as `private` (MediaGuard::seal()).
	 */
	protected static function mark_imported( int $attachment_id ): void {
		if ( $attachment_id <= 0 ) {
			return;
		}
		update_post_meta( $attachment_id, '_nostalgie', '1' );
		if ( static::$account !== '' ) {
			update_post_meta( $attachment_id, MediaVisibility::META_ACCOUNT, static::$account );
		}
		MediaGuard::seal( $attachment_id );
	}

	/**
	 * Postcondition: stamps the Media Library filter facts the post row itself
	 * can't answer. An empty $format leaves the stored format untouched, and
	 * $archived is stored only when true.
	 */
	protected static function tag_media( int $attachment_id, string $format, bool $archived ): void {
		if ( $attachment_id <= 0 ) {
			return;
		}
		if ( $format !== '' ) {
			update_post_meta( $attachment_id, '_nostalgie_format', $format );
		}
		if ( $archived ) {
			update_post_meta( $attachment_id, '_nostalgie_archived', '1' );
		} else {
			delete_post_meta( $attachment_id, '_nostalgie_archived' );
		}
	}

	protected static function upsert_account( array $account ): void {
		global $wpdb;
		$accounts_table = $wpdb->prefix . 'nostalgie_accounts';

		// Invariant: do NOT reintroduce a per-edition account cap — a usage
		// quota, forbidden by the wordpress.org guidelines. Editions differ by
		// which features are present, never by how many times one may be used.

		// imported_by is excluded from the UPDATE list: it records who FIRST
		// brought this account onto the site, so a re-run never silently
		// transfers ownership. 0 (no WP user, e.g. WP-CLI without --user=)
		// reads as "no one on this site", not as user 0.
		$wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table, no core API
			'INSERT INTO %i
			 (username, display_name, private, fbid, is_public, imported_by, imported_at, export_format)
			 VALUES (%s, %s, %d, %s, %d, %d, %d, %d)
			 ON DUPLICATE KEY UPDATE
			   display_name  = VALUES(display_name),
			   private       = VALUES(private),
			   fbid          = VALUES(fbid),
			   imported_at   = VALUES(imported_at),
			   export_format = VALUES(export_format)',
			$accounts_table,
			$account['username'],
			$account['display_name'],
			$account['private'],
			$account['fbid'],
			$account['is_public'],
			static::current_user_id(),
			$account['imported_at'],
			static::$export_format['generation'] ?? 0
		) );
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	private static function get_or_create_hashtag( string $name ): int {
		global $wpdb;
		$table = $wpdb->prefix . 'nostalgie_hashtags';
		$id    = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE name = %s', $table, $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
		if ( $id ) {
			return (int) $id;
		}
		$wpdb->insert( $table, [ 'name' => $name ], [ '%s' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table, no core API
		return (int) $wpdb->insert_id;
	}

	/**
	 * Rows are keyed by their string, so an inferred and a tagged name of the
	 * same spelling share one row. The flag only ever moves inferred -> tagged:
	 * the first authoritative use clears it for good. `description` follows the
	 * same one-way rule for the same reason: it belongs to the canonical Name,
	 * not every post that tags it, and once a non-empty one is stored a later
	 * empty/absent value (a different post tagging the same place with no
	 * Description in its export) must never blank it.
	 */
	private static function get_or_create_place_name( string $value, bool $inferred = false, string $description = '' ): int {
		global $wpdb;
		$table = $wpdb->prefix . 'nostalgie_place_names';
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT id, inferred, description FROM %i WHERE value = %s', $table, $value ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
		if ( $row ) {
			// ?? 0 / ?? '': the columns arrived in different SCHEMA_VERSIONs, and an
			// install whose dbDelta hasn't run yet (or a test stub row) simply has
			// no opinion.
			if ( ! $inferred && (int) ( $row->inferred ?? 0 ) === 1 ) {
				$wpdb->update( $table, [ 'inferred' => 0 ], [ 'id' => (int) $row->id ], [ '%d' ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			}
			if ( $description !== '' && ( $row->description ?? '' ) === '' ) {
				$wpdb->update( $table, [ 'description' => $description ], [ 'id' => (int) $row->id ], [ '%s' ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			}
			return (int) $row->id;
		}
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table, no core API
			$table,
			[ 'value' => $value, 'inferred' => $inferred ? 1 : 0, 'description' => $description ],
			[ '%s', '%d', '%s' ]
		);
		return (int) $wpdb->insert_id;
	}



	/** Postcondition: a duplicate whose place is unset gets the posts.json place overlay. An existing place is never overwritten. */
	protected static function backfill_place( string $source_uri, ?array $place ): void {
		if ( ! $place || empty( $place['name'] ) ) {
			return;
		}
		global $wpdb;
		$posts_table = $wpdb->prefix . 'nostalgie_posts';
		$row         = $wpdb->get_row( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			'SELECT id, location_name_id FROM %i WHERE account = %s AND source_uri = %s',
			$posts_table,
			static::$account,
			$source_uri
		) );
		if ( ! $row || (int) $row->location_name_id !== 0 ) {
			return;
		}
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table, no core API
			$posts_table,
			[ 'location_name_id' => self::sync_place_cluster( $place['name'], $place['aliases'] ?? [], $place['description'] ?? '' ) ],
			[ 'id' => (int) $row->id ],
			[ '%d' ],
			[ '%d' ]
		);
	}


	/**
	 * Postcondition: overwrites `archived` to match this export (authoritative
	 * in both editions) and never touches `hidden`, the app's own public/private
	 * choice. A no-op write costs one indexed read.
	 */
	protected static function sync_archived( string $source_uri, bool $archived ): void {
		global $wpdb;
		$posts_table      = $wpdb->prefix . 'nostalgie_posts';
		$post_media_table = $wpdb->prefix . 'nostalgie_post_media';
		$want             = $archived ? 1 : 0;

		$post_id = (int) $wpdb->get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			'SELECT id FROM %i
			 WHERE account = %s AND source_uri = %s AND archived <> %d
			 LIMIT 1',
			$posts_table,
			static::$account,
			$source_uri,
			$want
		) );
		if ( ! $post_id ) {
			return;
		}

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table, no core API
			$posts_table,
			[ 'archived' => $want ],
			[ 'id' => $post_id ],
			[ '%d' ],
			[ '%d' ]
		);

		// The Media Library filters on the attachment copy of this flag, so it
		// moves with the post or the two disagree.
		$attachment_ids = $wpdb->get_col( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			'SELECT attachment_id FROM %i
			 WHERE post_id = %d AND attachment_id > 0',
			$post_media_table,
			$post_id
		) );
		foreach ( $attachment_ids as $aid ) {
			static::tag_media( (int) $aid, '', $archived );
		}
	}

	/** Aliases never carry their own description — the export attaches it to the tagged Name only. */
	private static function sync_place_cluster( string $name, array $aliases, string $description = '' ): int {
		global $wpdb;
		$canonical_id = self::get_or_create_place_name( $name, false, $description );

		$table = $wpdb->prefix . 'nostalgie_place_aliases';
		$wpdb->delete( $table, [ 'cluster_id' => $canonical_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table, no core API

		$members = [ $canonical_id ];
		foreach ( $aliases as $alias ) {
			if ( $alias === '' ) {
				continue;
			}
			$members[] = self::get_or_create_place_name( $alias );
		}
		foreach ( array_values( array_unique( $members ) ) as $member_id ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table, no core API
				$table,
				[ 'cluster_id' => $canonical_id, 'name_id' => $member_id ],
				[ '%d', '%d' ]
			);
		}

		return $canonical_id;
	}

	/**
	 * Precondition: $uri is the EXPORT's uri, never the on-disk filename (which
	 * wp_unique_filename may have suffixed).
	 * Postcondition: returns "@account - <fbid>", untranslated, so it is
	 * locale-independent and a reimport reproduces it exactly.
	 */
	protected static function attachment_title( string $account, string $uri ): string {
		$fbid = pathinfo( basename( $uri ), PATHINFO_FILENAME );

		return $account === '' ? $fbid : '@' . $account . ' - ' . $fbid;
	}

	protected static function sideload_from_zip( \ZipArchive $zip, string $uri, string $caption, int $timestamp, string $description = '' ): int {
		$basename = basename( $uri );
		$title    = static::attachment_title( static::$account, $uri );
		// sanitize_file_name(), not raw: $account is export-controlled text, and
		// this is about to become a path segment, not a display string.
		$account_dir = sanitize_file_name( static::$account );
		$subdir      = '/nostalgie/' . ( $account_dir !== '' ? $account_dir : '_' ) . '/' . gmdate( 'Y', $timestamp ) . '/' . gmdate( 'm', $timestamp );
		$upload      = wp_upload_dir();
		$dest        = $upload['basedir'] . $subdir . '/' . $basename;
		$relative    = ltrim( $subdir, '/' ) . '/' . $basename;

		// Reuse, don't duplicate: account + filename is the uniqueness key.
		if ( file_exists( $dest ) ) {
			$reused = static::adopt_existing_file( $dest, $relative, $caption, $timestamp, $description );
			if ( $reused ) {
				return $reused;
			}
		}

		if ( ! function_exists( 'media_handle_sideload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		// Streamed, not getFromName()'s whole-file-in-memory read: an
		// uncompressed video would spike PHP's memory to its full size, the
		// exact out-of-memory a shared host's memory_limit turns fatal.
		$stat = $zip->statName( $uri );
		if ( ! is_array( $stat ) || ! self::entry_expansion_ok( (int) $stat['size'], (int) $stat['comp_size'] ) ) {
			if ( is_array( $stat ) && defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'nostalgie sideload refused, entry expands ' . (int) $stat['comp_size'] . ' -> ' . (int) $stat['size'] . ' bytes [' . $uri . ']' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- gated on WP_DEBUG, never runs in production
			}
			return 0;
		}
		$src = $zip->getStream( $uri );
		if ( ! $src ) {
			return 0;
		}
		$tmp = wp_tempnam( $basename );
		// Direct write, not WP_Filesystem: would ask for credentials to write
		// into a directory core already proved it can write.
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$dst = fopen( $tmp, 'wb' );
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $dst ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- raw stream handle for chunked/seeking reads; WP_Filesystem has no streaming API
			fclose( $src );
			return 0;
		}
		// One byte past the declared size, so an entry that understates it is
		// caught here instead of written out in full.
		$copied = stream_copy_to_stream( $src, $dst, (int) $stat['size'] + 1 );
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $src );
		fclose( $dst );
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( $copied === false || $copied > (int) $stat['size'] ) {
			wp_delete_file( $tmp );
			return 0;
		}

		$redirect = static function ( array $dirs ) use ( $subdir ): array {
			$dirs['path']   = $dirs['basedir'] . $subdir;
			$dirs['url']    = $dirs['baseurl'] . $subdir;
			$dirs['subdir'] = $subdir;
			return $dirs;
		};

		wp_mkdir_p( wp_upload_dir()['basedir'] . $subdir );
		// Self-heal the webserver-level deny rule if a deploy wiped the dir.
		MediaGuard::write_uploads_htaccess();
		add_filter( 'upload_dir', $redirect );

		$attachment_id = media_handle_sideload(
			[ 'name' => basename( $uri ), 'tmp_name' => $tmp ],
			0,
			$title,
			[ 'post_excerpt' => $caption, 'post_content' => $description ]
		);

		remove_filter( 'upload_dir', $redirect );

		wp_delete_file( $tmp );

		if ( is_wp_error( $attachment_id ) ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'nostalgie sideload failed [' . $uri . ']: ' . $attachment_id->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- gated on WP_DEBUG, never runs in production
			}
			return 0;
		}

		wp_update_post( [
			'ID'            => $attachment_id,
			'post_date'     => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $timestamp ) ),
			'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $timestamp ),
		] );

		static::mark_imported( $attachment_id );

		ProgressiveJpeg::apply( $attachment_id );

		return $attachment_id;
	}

	/** Postcondition: returns an attachment id for the on-disk file at $path, without writing another copy, or 0 on failure. */
	private static function adopt_existing_file( string $path, string $relative, string $caption, int $timestamp, string $description = '' ): int {
		global $wpdb;

		// Reverse meta lookup (file path -> post id): get_post_meta() only looks
		// up by post id, not by value, and there is no core API for this direction.
		$existing = (int) $wpdb->get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			"SELECT post_id FROM `{$wpdb->postmeta}` WHERE meta_key = '_wp_attached_file' AND meta_value = %s LIMIT 1",
			$relative
		) );
		if ( $existing ) {
			static::mark_imported( $existing );
			return $existing;
		}

		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		$filetype      = wp_check_filetype( $path );
		$attachment_id = wp_insert_attachment(
			[
				'post_mime_type' => $filetype['type'] ?: '',
				// IG caption → Caption (post_excerpt); carousel position ("n of N")
				// → Description (post_content).
				'post_title'     => static::attachment_title( static::$account, $path ),
				'post_excerpt'   => $caption,
				'post_content'   => $description,
				'post_status'    => 'inherit',
				'post_date'      => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $timestamp ) ),
				'post_date_gmt'  => gmdate( 'Y-m-d H:i:s', $timestamp ),
			],
			$path
		);

		if ( is_wp_error( $attachment_id ) || ! $attachment_id ) {
			return 0;
		}

		$meta = wp_generate_attachment_metadata( $attachment_id, $path );
		if ( $meta ) {
			wp_update_attachment_metadata( $attachment_id, $meta );
		}

		static::mark_imported( $attachment_id );

		ProgressiveJpeg::apply( $attachment_id );

		// Video carries no poster in the export; extract one with ffmpeg when
		// available (no-op for images / hosts without ffmpeg). Stored as the
		// nostalgie_poster intermediate size on this attachment.
		if ( VideoThumb::is_video( $attachment_id ) ) {
			VideoThumb::generate( $attachment_id );
		}

		return $attachment_id;
	}

	protected static function decode( string $s ): string {
		// Reverses Instagram's Latin-1-masquerading-as-UTF-8 text encoding.
		return mb_convert_encoding( $s, 'ISO-8859-1', 'UTF-8' );
	}

	private static function extract_hashtags( string $text ): array {
		preg_match_all( '/#([a-zA-Z0-9_]+)/', $text, $matches );
		return array_unique( array_map( 'strtolower', $matches[1] ?? [] ) );
	}

}
