<?php
namespace Nostalgie;

/**
 * Video poster (thumbnail) generation.
 *
 * The Instagram export ships no poster frames and WordPress generates none for
 * video, so an imported clip shows the generic film icon everywhere (the
 * wp-admin Media Library grid, the search grid). A poster is obtained one of
 * two ways: `generate()` extracts a representative frame with `ffmpeg` when the
 * host has it, and `store_poster_image()` adopts a frame captured elsewhere (the
 * admin dialog captures one in the browser for hosts without ffmpeg). Either way
 * the frame is stored as an `nostalgie_poster` *intermediate size* on the video
 * attachment, a plain JPEG
 * on disk under uploads/nostalgie/, recorded in the attachment metadata's
 * `sizes` map. That keeps the poster inside the existing gated-media machinery
 * (it is served only through a signed or nonce'd, time-limited token, like
 * every other nostalgie file) and out of the Media Library as a
 * separate item, and `wp_delete_attachment` cleans it up on `clear`/reimport
 * because it is a registered intermediate size.
 *
 * ffmpeg is optional: a host without it (the typical shared / managed prod box,
 * and the wordpress.org base package can't assume one) simply keeps today's
 * behavior, no poster, generic icon. Detection degrades gracefully and every
 * caller treats "no poster" as the normal case.
 *
 * Lives on the Base side (includes/, both editions): the wp-admin grid that
 * needs the poster exists in both editions. The pure helpers (`build_command`,
 * `poster_size_meta`) are WordPress-free for tests.
 */
class VideoThumb {

	/** Named intermediate size under which the poster is stored. */
	const SIZE = 'nostalgie_poster';

	/** Longest edge of the generated poster (px); never upscales past source. */
	const MAX_EDGE = 640;

	/** Cached ffmpeg binary path: null = unresolved, '' = looked up and absent. */
	private static ?string $bin = null;

	/** Cached decoder-name list from `ffmpeg -decoders` (null = not yet probed). */
	private static ?array $decoders = null;

	/**
	 * Resolve the ffmpeg binary path, or null when unavailable.
	 *
	 * Order: NOSTALGIE_FFMPEG constant (wp-config override) → common install
	 * paths → `command -v ffmpeg` on PATH. Returns null when exec is disabled or
	 * nothing is found. Result is cached for the request.
	 */
	public static function ffmpeg_bin(): ?string {
		if ( self::$bin !== null ) {
			return self::$bin === '' ? null : self::$bin;
		}
		self::$bin = '';

		if ( defined( 'NOSTALGIE_FFMPEG' ) && NOSTALGIE_FFMPEG && @is_executable( NOSTALGIE_FFMPEG ) ) {
			self::$bin = NOSTALGIE_FFMPEG;
			return self::$bin;
		}
		if ( ! self::exec_available() ) {
			return null;
		}
		foreach ( [ '/opt/homebrew/bin/ffmpeg', '/usr/local/bin/ffmpeg', '/usr/bin/ffmpeg', '/bin/ffmpeg' ] as $path ) {
			if ( @is_executable( $path ) ) {
				self::$bin = $path;
				return self::$bin;
			}
		}
		$found = @exec( 'command -v ffmpeg 2>/dev/null' );
		if ( is_string( $found ) && $found !== '' && @is_executable( $found ) ) {
			self::$bin = $found;
		}
		return self::$bin === '' ? null : self::$bin;
	}

	/** True when a usable ffmpeg binary is present and exec() is permitted. */
	public static function is_available(): bool {
		return self::ffmpeg_bin() !== null;
	}

	/** ffmpeg version string (e.g. "8.1.2"), or null when unavailable. */
	public static function version(): ?string {
		$bin = self::ffmpeg_bin();
		if ( ! $bin ) {
			return null;
		}
		// exec() returns the LAST output line; the version is on the first, so
		// capture all lines and read line 0 ("ffmpeg version 8.1.2 …").
		$lines = [];
		@exec( escapeshellarg( $bin ) . ' -hide_banner -version 2>/dev/null', $lines );
		if ( isset( $lines[0] ) && preg_match( '/ffmpeg version (\S+)/', $lines[0], $m ) ) {
			return $m[1];
		}
		return null;
	}

	/**
	 * Decoder names the ffmpeg build ships (`ffmpeg -decoders`), e.g.
	 * ['h264','hevc','av1',…]. ffmpeg is self-contained, this reflects what the
	 * binary was compiled with, not OS codecs. Cached for the request; empty when
	 * ffmpeg is unavailable.
	 */
	public static function decoders(): array {
		if ( self::$decoders !== null ) {
			return self::$decoders;
		}
		self::$decoders = [];
		$bin = self::ffmpeg_bin();
		if ( ! $bin ) {
			return self::$decoders;
		}
		$lines = [];
		@exec( escapeshellarg( $bin ) . ' -hide_banner -decoders 2>/dev/null', $lines );
		foreach ( $lines as $line ) {
			// Decoder rows are "<6 flag chars> <name> <description>"; the legend /
			// header lines don't match a lowercase-leading codec token after the flags.
			if ( preg_match( '/^\s*[A-Z.]{6}\s+([a-z0-9][\w-]*)\s/', $line, $m ) ) {
				self::$decoders[] = $m[1];
			}
		}
		return self::$decoders;
	}

	/** True when PHP exec() is callable (not on disable_functions, not safe-mode). */
	public static function exec_available(): bool {
		if ( ! function_exists( 'exec' ) ) {
			return false;
		}
		$disabled = explode( ',', (string) ini_get( 'disable_functions' ) );
		$disabled = array_map( 'trim', $disabled );
		return ! in_array( 'exec', $disabled, true );
	}

	/**
	 * Build the ffmpeg command line (pure; testable). Seeks `$seek` seconds in
	 * and uses the `thumbnail` filter to pick a representative, non-uniform frame
	 * (skips the black frames common at the head of a fade-in), scaled so its
	 * longest edge is at most MAX_EDGE without upscaling. All paths are escaped.
	 */
	public static function build_command( string $bin, string $in, string $out, int $seek ): string {
		// scale: cap the larger edge at MAX_EDGE, keep aspect, force even dims.
		// The comma in min(...) is backslash-escaped so ffmpeg reads it as a
		// literal argument separator inside the scale expression, not a new
		// filter; the whole filtergraph is passed as one shell-escaped arg.
		$filter = "thumbnail,scale='if(gt(iw,ih)," . self::MAX_EDGE . ",-2)':'if(gt(iw,ih),-2," . self::MAX_EDGE . ")'";
		return escapeshellarg( $bin )
			. ' -nostdin -y -ss ' . max( 0, $seek )
			. ' -i ' . escapeshellarg( $in )
			. ' -frames:v 1 -vf ' . escapeshellarg( $filter )
			. ' -q:v 3 ' . escapeshellarg( $out )
			. ' 2>/dev/null';
	}

	/** Attachment-metadata `sizes` entry shape for a generated poster (pure). */
	public static function poster_size_meta( string $file, int $width, int $height ): array {
		return [
			'file'      => $file,
			'width'     => $width,
			'height'    => $height,
			'mime-type' => 'image/jpeg',
		];
	}

	/** True when $aid is a video attachment. */
	public static function is_video( int $aid ): bool {
		return strpos( (string) get_post_mime_type( $aid ), 'video/' ) === 0;
	}

	/**
	 * True when the video attachment already has a poster file on disk recorded
	 * in its metadata. A metadata entry whose file has gone missing counts as
	 * "no poster" so a backfill regenerates it.
	 */
	public static function has_poster( int $aid ): bool {
		$meta = wp_get_attachment_metadata( $aid );
		if ( empty( $meta['sizes'][ self::SIZE ]['file'] ) ) {
			return false;
		}
		$file = get_attached_file( $aid );
		if ( ! $file ) {
			return false;
		}
		return file_exists( dirname( $file ) . '/' . $meta['sizes'][ self::SIZE ]['file'] );
	}

	/**
	 * Generate (or regenerate with $force) a poster for one video attachment.
	 * Returns true on success, false when skipped (not a video, no engine and no
	 * poster to adopt, already has one) or on extraction failure. Records the
	 * poster as the SIZE intermediate size in the attachment metadata.
	 */
	public static function generate( int $aid, bool $force = false ): bool {
		if ( ! self::is_video( $aid ) ) {
			return false;
		}
		if ( ! $force && self::has_poster( $aid ) ) {
			return false;
		}
		$src = get_attached_file( $aid );
		if ( ! $src || ! file_exists( $src ) ) {
			return false;
		}
		$out = dirname( $src ) . '/' . pathinfo( $src, PATHINFO_FILENAME ) . '-poster.jpg';

		// The poster file may already be on disk while THIS attachment's metadata
		// does not reference it: a reimport reuses the on-disk media
		// (adopt_existing_file) and rebuilds metadata with wp_generate_attachment_metadata,
		// which knows nothing of the SIZE entry. has_poster() reads that metadata,
		// so it reports "missing" and we reach here with the poster already sitting
		// beside the clip. Adopt it instead of paying ffmpeg to reproduce a frame
		// that already exists; this also lets a host without ffmpeg inherit a poster
		// an earlier run left behind. $force always re-extracts.
		if ( ! $force && file_exists( $out ) && filesize( $out ) > 0 ) {
			return self::record_poster( $aid, $out );
		}

		if ( ! self::is_available() ) {
			return false;
		}
		$bin = self::ffmpeg_bin();

		// Seek ~1s in first (skips a black opening frame); fall back to the very
		// start for clips shorter than the seek point, which yield no frame.
		foreach ( [ 1, 0 ] as $seek ) {
			@exec( self::build_command( $bin, $src, $out, $seek ), $ignore, $code );
			if ( $code === 0 && file_exists( $out ) && filesize( $out ) > 0 ) {
				break;
			}
		}
		if ( ! file_exists( $out ) || filesize( $out ) === 0 ) {
			return false;
		}

		return self::record_poster( $aid, $out );
	}

	/**
	 * Record an on-disk poster file as this video's SIZE intermediate size.
	 * Reads the dimensions off the file, so it works whether ffmpeg wrote it now
	 * or a prior import left it behind.
	 */
	private static function record_poster( int $aid, string $out ): bool {
		$dims = @getimagesize( $out );
		$w    = $dims[0] ?? 0;
		$h    = $dims[1] ?? 0;

		$meta = wp_get_attachment_metadata( $aid );
		if ( ! is_array( $meta ) ) {
			$meta = [];
		}
		$entry                       = self::poster_size_meta( basename( $out ), (int) $w, (int) $h );
		$meta['sizes'][ self::SIZE ] = $entry;
		// Mirror under 'full' too: WordPress core's wp_prepare_attachment_for_js
		// reads $meta['sizes']['full']['file'] for non-image attachments WITHOUT an
		// isset() guard (wp-includes/media.php), so a video whose sizes map lacks
		// 'full' emits an "Undefined array key" warning. Giving it the poster keeps
		// core quiet; our own resolvers use the SIZE key, and the admin grid filter
		// overwrites this output, so the mirror is never user-visible.
		$meta['sizes']['full']       = $entry;
		wp_update_attachment_metadata( $aid, $meta );
		return true;
	}

	/**
	 * Adopt a browser-captured JPEG frame as this video's poster, the ffmpeg-free
	 * path behind the admin dialog.
	 *
	 * PRE:  $tmp is a path PHP itself assigned to a file uploaded in THIS request
	 *       (the caller has already run is_uploaded_file()); its bytes are
	 *       untrusted, so the type is re-checked here.
	 * POST: on true, the frame is written beside the clip as its SIZE poster and
	 *       recorded in the attachment metadata, exactly as an ffmpeg run leaves
	 *       it. False for a non-video, a missing source clip, bytes that are not a
	 *       JPEG image, or a failed write.
	 */
	public static function store_poster_image( int $aid, string $tmp ): bool {
		if ( ! self::is_video( $aid ) ) {
			return false;
		}
		$dims = @getimagesize( $tmp );
		if ( ! $dims || ( $dims[2] ?? 0 ) !== IMAGETYPE_JPEG ) {
			return false;
		}
		$src = get_attached_file( $aid );
		if ( ! $src || ! file_exists( $src ) ) {
			return false;
		}
		$out = dirname( $src ) . '/' . pathinfo( $src, PATHINFO_FILENAME ) . '-poster.jpg';

		// Raw stream copy, not WP_Filesystem: writes one small file into our own
		// uploads-owned directory and must not risk an FTP-credential prompt on a
		// background AJAX call.
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$in_fp  = fopen( $tmp, 'rb' );
		$out_fp = $in_fp ? fopen( $out, 'wb' ) : false;
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $in_fp || ! $out_fp ) {
			if ( $in_fp ) {
				fclose( $in_fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- raw stream handle for chunked/seeking reads; WP_Filesystem has no streaming API
			}
			return false;
		}
		stream_copy_to_stream( $in_fp, $out_fp );
		fclose( $in_fp );  // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- raw stream handle for chunked/seeking reads; WP_Filesystem has no streaming API
		fclose( $out_fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- raw stream handle for chunked/seeking reads; WP_Filesystem has no streaming API

		if ( ! file_exists( $out ) || filesize( $out ) === 0 ) {
			return false;
		}
		return self::record_poster( $aid, $out );
	}

	/** All video attachment ids for one account (regardless of poster state). */
	public static function videos_for_account( string $username ): array {
		global $wpdb;
		$post_media_table = $wpdb->prefix . 'nostalgie_post_media';
		$posts_table      = $wpdb->prefix . 'nostalgie_posts';
		$aids             = $wpdb->get_col( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			"SELECT DISTINCT m.attachment_id
			 FROM %i m
			 JOIN %i p ON p.id = m.post_id
			 WHERE p.account = %s AND m.type = 'video' AND m.attachment_id IS NOT NULL",
			$post_media_table,
			$posts_table,
			$username
		) );
		return array_values( array_filter( array_map( 'intval', $aids ) ) );
	}

	/**
	 * Video attachment ids for one account that lack a poster. Drives the
	 * "Create missing thumbnails" backfill (admin More-menu / CLI).
	 */
	public static function missing_for_account( string $username ): array {
		$missing = [];
		foreach ( self::videos_for_account( $username ) as $aid ) {
			if ( ! self::has_poster( $aid ) ) {
				$missing[] = $aid;
			}
		}
		return $missing;
	}
}
