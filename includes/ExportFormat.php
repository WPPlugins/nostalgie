<?php
/**
 * Versioning for the Instagram export ZIP's own structure.
 *
 * WHY. The export carries NO version marker of any kind, no manifest, no
 * README, no format field. Meta changes the structure silently, and two exports
 * of the same account months apart can differ substantially while looking
 * identical from the outside. The 2026-05 → 2026-07 pair that motivated this:
 * posts.json grew 16 new label fields (only Latitude/Longitude populated),
 * media files shuffled between flat `media/posts/` and dated
 * `media/posts/YYYYMM/` paths, and a DM folder was renamed when its contact
 * resolved from "Instagram User" to a real name.
 *
 * So we fingerprint the structure ourselves, record which generation each import
 * came from, and surface it. When an import produces less than expected, the
 * first question, "what shape was that ZIP?", has an answer instead of a
 * guess.
 *
 * ADDING A GENERATION. Detection is deliberately feature-based, not
 * date-based: it asks what the file actually contains. Add the new signal to
 * detect(), give it a GEN_* constant and a clause in classify() ordered newest
 * first, and describe it in describe(). An export that matches nothing known
 * stays GEN_LEGACY rather than erroring, an unrecognized future format still
 * imports, it just isn't credited with features we haven't taught it.
 */

namespace Nostalgie;

class ExportFormat {

	/** Coordinates only ever appeared as EXIF inside posts_1.json. */
	public const GEN_LEGACY = 1;

	/** posts.json carries per-media Latitude/Longitude labels (2026-07 onward). */
	public const GEN_POSTS_JSON_GEO = 2;

	/** Newest generation this code knows how to recognize. */
	public const CURRENT = self::GEN_POSTS_JSON_GEO;

	private const POSTS_JSON = 'your_instagram_activity/media/posts.json';

	/**
	 * Fingerprint an open export.
	 *
	 * Reads only what it must: posts.json is already parsed twice during an
	 * import (hashtags, coordinates), and the path check reads the central
	 * directory rather than any file body.
	 */
	public static function detect( \ZipArchive $zip ): int {
		$posts_json = $zip->getFromName( self::POSTS_JSON );

		return self::classify( [
			// A substring test, not a parse: this runs before the queue is built
			// and the file is multi-megabyte. The label is distinctive enough
			// that a false positive would need the literal string to appear in a
			// caption, which would at worst credit an older export with a
			// feature whose absence is then simply a no-op.
			'posts_json_geo' => is_string( $posts_json ) && str_contains( $posts_json, '"Latitude"' ),
		] );
	}

	/**
	 * Map detected signals to a generation. Pure, no ZIP, no WordPress, so the
	 * decision table is unit-testable (tests/ExportFormatTest.php).
	 *
	 * Ordered newest-first: a generation is "the newest whose signal is present".
	 */
	public static function classify( array $signals ): int {
		if ( ! empty( $signals['posts_json_geo'] ) ) {
			return self::GEN_POSTS_JSON_GEO;
		}

		return self::GEN_LEGACY;
	}

	/** Human-readable summary for Diagnostics / CLI output. */
	public static function describe( int $generation ): string {
		return match ( $generation ) {
			self::GEN_POSTS_JSON_GEO => __( 'gen 2, posts.json carries coordinates (2026-07 onward)', 'nostalgie' ),
			self::GEN_LEGACY         => __( 'gen 1, coordinates only from EXIF', 'nostalgie' ),
			default                  => sprintf(
				/* translators: %d: an export generation number this build does not know */
				__( 'gen %d, unrecognized by this version', 'nostalgie' ),
				$generation
			),
		};
	}

	/**
	 * Whether a generation is newer than anything this build understands, i.e.
	 * the export may carry data we are not reading. Recorded generations only
	 * ever come from classify(), so this can fire only after a downgrade, but
	 * it is exactly the case worth flagging out loud rather than silently
	 * under-importing.
	 */
	public static function is_newer_than_known( int $generation ): bool {
		return $generation > self::CURRENT;
	}
}
