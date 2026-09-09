<?php
namespace Nostalgie;

/**
 * The import screen's remembered options, and their first-run defaults.
 *
 * One option (`nostalgie_import_options`, autoload off) holding an explicit
 * value per key, merged over DEFAULTS on read. That merge is the whole
 * mechanism: DEFAULTS is the single place a first-run default is written, and a
 * fresh install, a partially-populated option and a key added in a later
 * release all resolve the same way.
 *
 * Server-side state, not a browser preference: a default has to be true of the
 * INSTALL, so it cannot live in localStorage, where it would be true only of a
 * browser profile that had never opened the page and the same site would answer
 * differently for a second admin or after clearing site data. Defaults are
 * declared once here, `Admin` renders them, and the client reconciles nothing.
 *
 * Mirrors `Features` deliberately (plain option wrapper), with one difference:
 * `Features` treats a missing key as ON, while this carries a per-key default
 * because these do not agree on a direction.
 */
class ImportOptions {

	const OPTION = 'nostalgie_import_options';

	/**
	 * First-run values. THIS is where a default is changed; nothing else needs
	 * touching, because Admin renders from all() and the client sends back what
	 * it was rendered with.
	 */
	const DEFAULTS = [
		'media_type'          => '',
		'generate_thumbnails' => false,
	];

	/** The three values `media_type` may hold; '' means "all media". */
	const MEDIA_TYPES = [ '', 'image', 'video' ];

	/**
	 * Resolved options, every key present, defaults filled in.
	 *
	 * @return array<string,bool|string>
	 */
	public static function all(): array {
		$saved = get_option( self::OPTION, [] );
		if ( ! is_array( $saved ) ) {
			$saved = [];
		}
		return array_merge( self::DEFAULTS, self::sanitize( $saved ) );
	}

	/**
	 * Merge a partial set of options over what is stored, rather than replace, so
	 * a writer never clears a key it does not render.
	 */
	public static function update( array $values ): void {
		update_option( self::OPTION, array_merge( self::all(), self::sanitize( $values ) ), false );
	}

	/**
	 * Drop unknown keys and coerce each known one to its declared type, so the
	 * option can never hold a shape that Admin would render as something other
	 * than a checkbox state.
	 */
	private static function sanitize( array $values ): array {
		$out = [];
		foreach ( $values as $key => $value ) {
			if ( ! array_key_exists( $key, self::DEFAULTS ) ) {
				continue;
			}
			if ( 'media_type' === $key ) {
				$value = is_string( $value ) ? $value : '';
				$out[ $key ] = in_array( $value, self::MEDIA_TYPES, true ) ? $value : '';
				continue;
			}
			$out[ $key ] = (bool) $value;
		}
		return $out;
	}
}
