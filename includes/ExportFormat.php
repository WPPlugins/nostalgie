<?php
/**
 * Fingerprints the Instagram export ZIP, which carries no version marker of its
 * own. detect() probes for individual capability signals; classify() folds them
 * into one generation number for storage and display. Detection is
 * feature-based, so an unrecognized export stays GEN_LEGACY and still imports.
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
	 * @return array{ generation: int, posts_json_geo: bool } capability signals
	 *         the mapper reads per-axis, plus the classified generation.
	 */
	public static function detect( \ZipArchive $zip ): array {
		$posts_json = Importer::json_entry( $zip, self::POSTS_JSON );

		$signals = [
			// A substring test, not a parse: this runs before the queue is built
			// and the file is multi-megabyte. A false positive would need the
			// literal label in a caption, and at worst credits an older export
			// with a feature whose absence is then a no-op.
			'posts_json_geo' => is_string( $posts_json ) && str_contains( $posts_json, '"Latitude"' ),
		];

		return [ 'generation' => self::classify( $signals ) ] + $signals;
	}

	/**
	 * Pure decision table, ordered newest-first: a generation is the newest
	 * whose signal is present.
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
	 * Whether a recorded generation is newer than anything this build
	 * understands, i.e. the export may carry data we are not reading. Fires only
	 * after a downgrade, and is worth flagging rather than under-importing.
	 */
	public static function is_newer_than_known( int $generation ): bool {
		return $generation > self::CURRENT;
	}
}
