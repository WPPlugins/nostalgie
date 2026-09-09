<?php
namespace Nostalgie;

/**
 * Pure request logic for the base media endpoint (Nostalgie\MediaEndpoint):
 * MIME mapping, variant-path resolution, ETag derivation, conditional-GET, and
 * HTTP Range parsing.
 *
 * PRE: must stay loadable with no WordPress, so tests can drive it with bare
 * PHPUnit. Nothing here may call a WP function or reference a WP constant.
 */
class StreamLite {

	public const EXT_MAP = [
		'mp4'  => 'video/mp4',
		'webm' => 'video/webm',
		'ogg'  => 'video/ogg',
		'mov'  => 'video/quicktime',
		'jpg'  => 'image/jpeg',
		'jpeg' => 'image/jpeg',
		'png'  => 'image/png',
		'gif'  => 'image/gif',
		'webp' => 'image/webp',
		'heic' => 'image/heic',
	];

	/** MIME for a filename, or null if the extension isn't a served media type. */
	public static function mime_for( string $filename ): ?string {
		$ext = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
		return self::EXT_MAP[ $ext ] ?? null;
	}

	/**
	 * PRE:  $meta is wp_get_attachment_metadata(); $size is a size name, '',
	 *       null or 'full'. The recorded 'file' is untrusted.
	 * POST: returns a path in $full's own directory, always. Never walks out of
	 *       it, and falls back to $full for an absent or unknown size.
	 */
	public static function sized_path( string $full, array $meta, ?string $size ): string {
		if ( $size === null || $size === '' || $size === 'full' ) {
			return $full;
		}
		$file = $meta['sizes'][ $size ]['file'] ?? '';
		if ( is_string( $file ) && $file !== '' ) {
			return rtrim( dirname( $full ), '/\\' ) . '/' . basename( $file );
		}
		return $full;
	}

	/** PRE: the file is immutable, or mtime+size do not identify the bytes. */
	public static function etag( int $mtime, int $size ): string {
		return '"' . dechex( $mtime ) . '-' . dechex( $size ) . '"';
	}

	/**
	 * PRE:  caller has established this is a non-Range request.
	 * POST: true when If-None-Match matches (exact or `*`), else when
	 *       If-Modified-Since is not older than mtime.
	 *
	 * @param int|false|null $if_modified_since Parsed timestamp, or false/null if absent/unparseable.
	 */
	public static function not_modified( string $etag, int $mtime, string $if_none_match, $if_modified_since ): bool {
		$if_none_match = trim( $if_none_match );
		if ( $if_none_match !== '' ) {
			return $if_none_match === '*' || $if_none_match === $etag;
		}
		return $if_modified_since !== false && $if_modified_since !== null && (int) $if_modified_since >= $mtime;
	}

	/**
	 * PRE:  $range is the raw header, untrusted. $size is the real file size.
	 * POST: [ 'status' => 416 ], or [ 'status' => 206, start, end, length ].
	 *       The first range wins; multipart is never emitted. A suffix longer
	 *       than the file is 416, not a clamp.
	 */
	public static function parse_range( string $range, int $size ): array {
		$first = preg_replace( '/,.*$/', '', $range );
		if ( ! preg_match( '/^bytes=(\d*)-(\d*)$/', trim( (string) $first ), $m ) ) {
			return [ 'status' => 416 ];
		}

		$start = $m[1] === '' ? null : (int) $m[1];
		$end   = $m[2] === '' ? null : (int) $m[2];

		if ( $start === null && $end !== null ) {
			$start = $size - $end;
			$end   = $size - 1;
		} elseif ( $end === null || $end >= $size ) {
			$end = $size - 1;
		}

		if ( $start === null || $start < 0 || $start > $end || $start >= $size ) {
			return [ 'status' => 416 ];
		}

		return [
			'status' => 206,
			'start'  => $start,
			'end'    => $end,
			'length' => $end - $start + 1,
		];
	}
}
