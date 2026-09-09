<?php
namespace Nostalgie;

/**
 * Progressive JPEG for imported media, decided by the host rather than by a flag.
 *
 * Instagram's exported originals are already 9-scan progressive, so they are
 * copied in untouched and nothing here has to reach them. What this governs is
 * the renditions WORDPRESS generates from them: without it every sub-size comes
 * out baseline, and the app's progressive image loader has no intermediate scan
 * to paint, so a photo goes from nothing to whole image in one step.
 *
 * There is deliberately NO option and NO CLI flag. Progressive output costs
 * nothing an admin would trade away (a few percent of file size against a first
 * scan that paints in a fraction of the bytes), so the only real question is
 * whether the host can do it, which is a question about the environment and is
 * answered here.
 *
 * Two mechanisms, in preference order:
 *
 *  - MODE_FILTER — `image_save_progressive`, which WordPress applies in BOTH
 *    editors while saving (`WP_Image_Editor_GD::_save()` calls `imageinterlace()`,
 *    `WP_Image_Editor_Imagick::_save()` sets `INTERLACE_PLANE`). Every generated
 *    rendition is written progressive the first time, with no re-encode. GD is
 *    fully capable here: Imagick is NOT a requirement for generating progressive
 *    sub-sizes, only for converting files after the fact. The filter exists from
 *    WP 6.5; on 6.3/6.4 there is no call site, so setting it does nothing.
 *  - MODE_CONVERT — the WP < 6.5 fallback: re-encode the file and its sizes with
 *    Imagick afterwards. Only ever chosen when the filter is unavailable, since
 *    rewriting what core could have written correctly is pure waste.
 *
 * The outcome is recorded per attachment in the META below, because nothing else
 * records it: a WordPress `sizes` entry carries `file`, `width`, `height`,
 * `mime-type` and `filesize` and no encoding at all, so without this the only way
 * to answer "are this photo's renditions progressive" is to open the bytes.
 *
 * Base core, both editions: sub-sizes are generated in both, and the meta is a
 * fact about the import, not about the app.
 */
class ProgressiveJpeg {

	/**
	 * Whether an image attachment's generated renditions were written
	 * progressive. '1' or '0', and written for every imported IMAGE attachment,
	 * so absence is its own answer: a video (whose only rendition is the ffmpeg
	 * poster), or an image whose import did not record it.
	 */
	const META = '_nostalgie_progressive';

	/** Nothing this host can do: no filter call site and no Imagick. */
	const MODE_NONE = '';
	/** Core writes every rendition progressive as it generates it. */
	const MODE_FILTER = 'filter';
	/** No filter call site (WP < 6.5): re-encode with Imagick afterwards. */
	const MODE_CONVERT = 'convert';

	/** The WordPress release that added the `image_save_progressive` call sites. */
	const FILTER_SINCE = '6.5';

	/** Resolved once per request; the host does not change mid-run. */
	private static ?string $mode = null;

	/**
	 * Turn on progressive output for the renditions generated from here on.
	 * Paired with end(); call apply() per attachment in between.
	 */
	public static function begin(): void {
		if ( self::mode() === self::MODE_FILTER ) {
			add_filter( 'image_save_progressive', '__return_true' );
		}
	}

	public static function end(): void {
		if ( self::mode() === self::MODE_FILTER ) {
			remove_filter( 'image_save_progressive', '__return_true' );
		}
	}

	/**
	 * Settle one attachment: run the fallback conversion if that is this host's
	 * only route, then record what actually happened.
	 *
	 * Called after the attachment's metadata exists, so under MODE_FILTER the
	 * sizes have already been written progressive and there is nothing to do but
	 * say so. Videos are skipped: their one rendition is the ffmpeg poster, which
	 * this has no hand in.
	 */
	public static function apply( int $attachment_id ): void {
		if ( $attachment_id <= 0 || ! wp_attachment_is_image( $attachment_id ) ) {
			return;
		}
		$mode = self::mode();
		$done = $mode === self::MODE_FILTER
			|| ( $mode === self::MODE_CONVERT && self::convert( $attachment_id ) );

		update_post_meta( $attachment_id, self::META, $done ? '1' : '0' );
	}

	/** Whether this host writes progressive renditions at all. */
	public static function is_available(): bool {
		return self::mode() !== self::MODE_NONE;
	}

	/** What this host will do, resolved from the environment and memoized. */
	public static function mode(): string {
		if ( self::$mode === null ) {
			self::$mode = self::mode_for(
				self::filter_available(),
				self::editor_supports_interlace(),
				self::imagick_interlace_available()
			);
		}
		return self::$mode;
	}

	/**
	 * Which mechanism applies. Pure, so the matrix is testable without WordPress.
	 *
	 * The filter wins whenever it can run: it writes each rendition correctly the
	 * first time, while the fallback re-reads and re-encodes files core just
	 * wrote. Imagick alone is enough for the fallback, since that path never goes
	 * through an image editor.
	 */
	public static function mode_for( bool $filter_available, bool $editor_supports, bool $imagick ): string {
		if ( $filter_available && $editor_supports ) {
			return self::MODE_FILTER;
		}
		if ( $imagick ) {
			return self::MODE_CONVERT;
		}
		return self::MODE_NONE;
	}

	/**
	 * Whether the editor family WordPress will choose honours the filter. Pure.
	 *
	 * These mirror the conditions core itself guards its call sites with, so a
	 * "yes" here means the save path really will interlace. An editor family this
	 * does not recognise (a plugin's own WP_Image_Editor) answers false: the
	 * filter would be harmless there, but the META must not claim an encoding
	 * nobody verified.
	 *
	 * @param string $family 'imagick', 'gd', or '' for anything else.
	 */
	public static function editor_supports( string $family, bool $gd_interlace, bool $imagick_interlace ): bool {
		if ( $family === 'imagick' ) {
			return $imagick_interlace;
		}
		if ( $family === 'gd' ) {
			return $gd_interlace;
		}
		return false;
	}

	/**
	 * Whether a JPEG with this interlace scheme still needs a re-encode.
	 *
	 * Two traps, both of which make a naive check rewrite every file. The scheme
	 * must come from `getImageInterlaceScheme()`, not `getInterlaceScheme()`,
	 * which reports the Imagick OBJECT's default and not the loaded image. And a
	 * progressive JPEG reads back as INTERLACE_JPEG (6), not INTERLACE_PLANE (3):
	 * PLANE is the value written to REQUEST progressive output, and ImageMagick
	 * reports the result under the format-specific scheme. Both are accepted, so
	 * the check holds if a future ImageMagick reports PLANE. Pure.
	 */
	public static function needs_conversion( int $scheme ): bool {
		return ! in_array( $scheme, [ self::INTERLACE_PLANE, self::INTERLACE_JPEG ], true );
	}

	/** Imagick::INTERLACE_PLANE, spelled out so this loads without the extension. */
	private const INTERLACE_PLANE = 3;
	/** Imagick::INTERLACE_JPEG, what a progressive JPEG reports on read. */
	private const INTERLACE_JPEG = 6;

	/**
	 * Re-encode an attachment's JPEGs as progressive, the original and every
	 * generated size. Only ever reached under MODE_CONVERT.
	 *
	 * ENSURES progressive rather than re-encoding unconditionally, so a file that
	 * is already progressive (Instagram's originals, always) is left
	 * byte-identical.
	 *
	 * @return bool Whether every JPEG involved is progressive afterwards.
	 */
	private static function convert( int $attachment_id ): bool {
		// `new \Imagick` on a host without the extension throws a plain \Error,
		// which the \ImagickException catch below would NOT trap.
		if ( ! class_exists( '\Imagick' ) ) {
			return false;
		}
		$file = get_attached_file( $attachment_id );
		if ( ! $file || ! preg_match( '/\.jpe?g$/i', $file ) ) {
			return false;
		}

		$meta  = wp_get_attachment_metadata( $attachment_id );
		$dir   = trailingslashit( dirname( $file ) );
		$files = [ $file ];

		foreach ( $meta['sizes'] ?? [] as $size ) {
			if ( isset( $size['file'] ) && preg_match( '/\.jpe?g$/i', $size['file'] ) ) {
				$files[] = $dir . $size['file'];
			}
		}

		$ok = true;
		foreach ( $files as $path ) {
			if ( ! file_exists( $path ) ) {
				continue;
			}
			try {
				$img = new \Imagick( $path );
				if ( self::needs_conversion( $img->getImageInterlaceScheme() ) ) {
					$img->setInterlaceScheme( \Imagick::INTERLACE_PLANE );
					$img->writeImage( $path );
				}
				$img->destroy();
			} catch ( \ImagickException $e ) {
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					error_log( 'nostalgie progressive conversion failed [' . $path . ']: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- gated on WP_DEBUG, never runs in production
				}
				$ok = false;
			}
		}
		return $ok;
	}

	/** Whether this WordPress has the filter's call sites at all. */
	private static function filter_available(): bool {
		return version_compare( (string) ( $GLOBALS['wp_version'] ?? '0' ), self::FILTER_SINCE, '>=' );
	}

	/** Whether the editor WordPress picks for a JPEG will honour the filter. */
	private static function editor_supports_interlace(): bool {
		return self::editor_supports(
			self::editor_family(),
			function_exists( 'imageinterlace' ),
			self::imagick_interlace_available()
		);
	}

	/**
	 * Which editor family WordPress will choose for a JPEG. Resolved through
	 * `is_a()` rather than a name match, so a plugin subclassing an editor is
	 * still recognised as that family.
	 */
	private static function editor_family(): string {
		if ( ! function_exists( '_wp_image_editor_choose' ) ) {
			return '';
		}
		$class = _wp_image_editor_choose( [ 'mime_type' => 'image/jpeg' ] );
		if ( ! is_string( $class ) || $class === '' ) {
			return '';
		}
		if ( is_a( $class, 'WP_Image_Editor_Imagick', true ) ) {
			return 'imagick';
		}
		if ( is_a( $class, 'WP_Image_Editor_GD', true ) ) {
			return 'gd';
		}
		return '';
	}

	/** The same three conditions WP_Image_Editor_Imagick::_save() guards on. */
	private static function imagick_interlace_available(): bool {
		return class_exists( '\Imagick' )
			&& method_exists( '\Imagick', 'setInterlaceScheme' )
			&& method_exists( '\Imagick', 'getInterlaceScheme' )
			&& defined( 'Imagick::INTERLACE_PLANE' );
	}
}
