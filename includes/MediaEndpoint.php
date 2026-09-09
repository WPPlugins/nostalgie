<?php
namespace Nostalgie;

/**
 * Nonce-gated media over a wp-json route, with HTTP Range support:
 *
 *   GET /wp-json/nostalgie/v1/media/<id>?size=<name>&nm=<nonce>
 *
 * The gate is a per-id WP nonce (`nostalgie_media_<id>`), so a leaked URL reaches
 * only its own attachment. Two constraints a maintainer must not undo:
 *   - The nonce rides in `nm`, NOT `_wpnonce`: core reads a `_wpnonce` on a
 *     wp-json request as the `wp_rest` auth nonce and 403s a bad one before the
 *     permission callback runs. `nm` is opaque to that machinery.
 *   - Minted AND verified under uid 0 (`as_logged_out`): core forces a request
 *     carrying no `wp_rest` nonce to logged-out before the permission callback, so
 *     a user-bound nonce would never verify, wp-admin previews included. The
 *     session token still binds it to the viewer's own session.
 */
class MediaEndpoint {

	const REST_NS     = 'nostalgie/v1';
	const NONCE_PARAM = 'nm';

	// A short nonce window for THIS route only, applied symmetrically to the mint
	// and the verify via `nonce_life`. Shorter than the site default so a copied or
	// hotlinked URL stops working sooner. A nonce is valid for one to two ticks
	// (NONCE_LIFE/2 .. NONCE_LIFE) — 3–6h here. Keep it comfortably above any
	// page/CDN cache lifetime, or an embedded URL goes stale mid-cache.
	const NONCE_LIFE = 6 * HOUR_IN_SECONDS;

	public static function register(): void {
		register_rest_route( self::REST_NS, '/media/(?P<id>\d+)', [
			'methods'             => 'GET',
			'callback'            => [ __CLASS__, 'serve' ],
			'permission_callback' => [ __CLASS__, 'authorize' ],
			'args'                => [
				'size' => [ 'sanitize_callback' => 'sanitize_text_field' ],
			],
		] );
	}

	/** POST: '' when unresolvable. The single minter of this endpoint's URLs. */
	public static function url( int $aid, ?string $size = null ): string {
		if ( $aid <= 0 ) {
			return '';
		}
		// rest_url() carries the ?rest_route= form when permalinks are off, so
		// add_query_arg appends to whatever query it already holds. The nonce is
		// scoped per id, not per size, so it covers every variant of the same image.
		$query = [];
		if ( $size !== null && $size !== '' && $size !== 'full' ) {
			$query['size'] = $size;
		}
		$query[ self::NONCE_PARAM ] = self::with_nonce_life(
			static fn() => self::as_logged_out(
				static fn() => wp_create_nonce( 'nostalgie_media_' . $aid )
			)
		);

		return add_query_arg( $query, rest_url( self::REST_NS . '/media/' . $aid ) );
	}

	/** The gate. PRE: the id is not a secret; the nonce is, scoped to THIS id. */
	public static function authorize( \WP_REST_Request $request ): bool {
		$id    = (int) $request['id'];
		$nonce = (string) $request->get_param( self::NONCE_PARAM );
		if ( $id <= 0 || $nonce === '' ) {
			return false;
		}
		return (bool) self::with_nonce_life(
			static fn() => self::as_logged_out(
				static fn() => wp_verify_nonce( $nonce, 'nostalgie_media_' . $id )
			)
		);
	}

	/**
	 * Run $fn with this route's short nonce lifetime in force, restoring the site
	 * default after. Must wrap BOTH the mint and the verify, or the verify computes
	 * a different tick and never matches.
	 */
	private static function with_nonce_life( callable $fn ) {
		$life = static fn(): int => self::NONCE_LIFE;
		add_filter( 'nonce_life', $life );
		try {
			return $fn();
		} finally {
			remove_filter( 'nonce_life', $life );
		}
	}

	/**
	 * Run $fn with the current user forced to 0, restoring it after. The session
	 * token (from the logged-in cookie, if any) is untouched, so the media nonce
	 * binds to uid 0 + the viewer's own session on both the mint and verify sides.
	 */
	private static function as_logged_out( callable $fn ) {
		$current = get_current_user_id();
		if ( $current ) {
			wp_set_current_user( 0 );
		}
		try {
			return $fn();
		} finally {
			if ( $current ) {
				wp_set_current_user( $current );
			}
		}
	}

	/**
	 * PRE:  authorize() has passed. All request params are untrusted.
	 * POST: resolves the attachment to a file confined under the uploads basedir
	 *       and hands it to stream_file(), which emits bytes and EXITS. Returns a
	 *       404 WP_Error only when nothing serveable resolves.
	 */
	public static function serve( \WP_REST_Request $request ) {
		$id = (int) $request['id'];

		$size = (string) $request->get_param( 'size' );
		if ( $size !== '' && ! preg_match( '/^[A-Za-z0-9_-]+$/', $size ) ) {
			$size = '';
		}

		// Must never serve a non-nostalgie attachment, or this is a generic
		// attachment proxy.
		if ( get_post_type( $id ) !== 'attachment' || ! get_post_meta( $id, '_nostalgie', true ) ) {
			return self::not_found();
		}

		$full = get_attached_file( $id );
		if ( ! $full ) {
			return self::not_found();
		}

		// The named variant, or the full file. Both sit in the same directory, so
		// the confinement below covers either.
		$variant = StreamLite::sized_path( $full, (array) wp_get_attachment_metadata( $id ), $size );
		$path    = is_file( $variant ) ? $variant : $full;
		if ( ! is_file( $path ) ) {
			return self::not_found();
		}

		// POST: $path is a realpath inside the uploads basedir. Runs regardless of
		// how trusted the id looks.
		$upload   = wp_upload_dir();
		$basedir  = isset( $upload['basedir'] ) ? realpath( $upload['basedir'] ) : false;
		$resolved = realpath( $path );
		if ( ! $basedir || ! $resolved || strpos( $resolved, $basedir . DIRECTORY_SEPARATOR ) !== 0 ) {
			return self::not_found();
		}

		$mime = StreamLite::mime_for( $resolved );
		if ( ! $mime ) {
			return self::not_found();
		}

		self::stream_file( $resolved, $mime );
	}

	private static function not_found(): \WP_Error {
		return new \WP_Error( 'nostalgie_media_not_found', 'Not found', [ 'status' => 404 ] );
	}

	/**
	 * The delivery core, authorization-agnostic.
	 *
	 * PRE:  $path is a confirmed file the caller has already authorized; $mime is
	 *       its served type. Imported media is immutable, which is what makes the
	 *       ETag and held ranges valid.
	 * POST: emits a 200/206 body, or a bodyless 304/416/404, for images and video
	 *       alike, and EXITS.
	 */
	public static function stream_file( string $path, string $mime ): void {
		// Opened, and the stat read, before any header: a file that vanished
		// between the caller's is_file() and here is a bare status, not a truncated
		// 200.
		$bytes = filesize( $path );
		$mtime = filemtime( $path );
		$fp    = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- WP_Filesystem's read-whole-file API cannot seek for a Range request.
		if ( $bytes === false || $mtime === false || ! $fp ) {
			status_header( 404 );
			exit;
		}

		$etag = StreamLite::etag( $mtime, $bytes );
		// `private` keeps the bytes out of shared caches; within the nonce tick
		// (NONCE_LIFE/2) the same URL recurs, so the browser serves it from disk.
		$cache_control = 'private, no-transform, max-age=' . ( DAY_IN_SECONDS / 2 );

		// Drop the JSON content type and no-cache headers the REST server queued,
		// and any buffered output (a warning printed during load would otherwise
		// precede the status line and land in the body). Everything after this
		// writes straight to the client; exiting below stops REST appending JSON.
		self::reset_output();

		set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- a large video range transfer can outrun the host's default execution limit; there is no WP API for this.

		// Non-Range only. Range revalidates via If-Range, and an immutable file's
		// held range is always still valid.
		if ( ! isset( $_SERVER['HTTP_RANGE'] ) ) {
			$inm = isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_IF_NONE_MATCH'] ) ) : '';
			$ims = isset( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) ? strtotime( sanitize_text_field( wp_unslash( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) ) ) : false;
			if ( StreamLite::not_modified( $etag, $mtime, $inm, $ims ) ) {
				status_header( 304 );
				header( 'ETag: ' . $etag );
				header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s', $mtime ) . ' GMT' );
				header( 'Cache-Control: ' . $cache_control );
				exit;
			}
		}

		$out = fopen( 'php://output', 'wb' );
		if ( ! $out ) {
			status_header( 500 );
			exit;
		}

		if ( isset( $_SERVER['HTTP_RANGE'] ) ) {
			$header_range = sanitize_text_field( wp_unslash( $_SERVER['HTTP_RANGE'] ) );
			$range        = StreamLite::parse_range( $header_range, $bytes );
			if ( $range['status'] === 416 ) {
				status_header( 416 );
				header( 'Content-Range: bytes */' . $bytes );
				exit;
			}

			status_header( 206 );
			header( 'Content-Type: ' . $mime );
			header( 'Accept-Ranges: bytes' );
			header( 'Cache-Control: ' . $cache_control );
			header( 'ETag: ' . $etag );
			header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s', $mtime ) . ' GMT' );
			header( 'Content-Range: bytes ' . $range['start'] . '-' . $range['end'] . '/' . $bytes );
			header( 'Content-Length: ' . $range['length'] );
			header( 'X-Accel-Buffering: no' );

			fseek( $fp, $range['start'] );
			stream_copy_to_stream( $fp, $out, $range['length'] );
		} else {
			status_header( 200 );
			header( 'Content-Type: ' . $mime );
			header( 'Accept-Ranges: bytes' );
			header( 'Cache-Control: ' . $cache_control );
			header( 'ETag: ' . $etag );
			header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s', $mtime ) . ' GMT' );
			header( 'Content-Length: ' . $bytes );
			header( 'X-Accel-Buffering: no' );

			stream_copy_to_stream( $fp, $out, $bytes );
		}
		fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the raw handle opened above.
		exit;
	}

	/**
	 * POST: no output buffer is open and the REST server's queued headers that
	 * would fight the byte stream are cleared. Headers are still settable (nothing
	 * has flushed yet), so the caller sets its own next.
	 */
	private static function reset_output(): void {
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		if ( ! headers_sent() ) {
			header_remove( 'Content-Type' );
			header_remove( 'Cache-Control' );
			header_remove( 'Expires' );
			header_remove( 'X-Robots-Tag' );
		}
	}
}
