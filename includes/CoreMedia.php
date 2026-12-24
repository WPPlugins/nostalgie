<?php
namespace Nostalgie;

/**
 * Re-gate imported media that reached a CORE block instead of [nostalgie].
 *
 * Nothing stops an author picking an imported photo out of the Media Library in
 * a core Image or Gallery block, and the result is broken, because the value
 * "Insert into post" freezes into post_content is a RAW uploads URL, which
 * MediaGuard denies on disk. (MediaLibrary::filter_prepare_for_js leaves that URL raw
 * on purpose: a signed, time-limited URL frozen into content would 403 the
 * moment its window lapsed, which is worse, it would break content that had
 * been working.)
 *
 * Two answers, and this class is the second one:
 *
 *  1. PREVENT, MediaLibrary's ajax_query_attachments_args filter withholds
 *     imported media from every media modal in wp-admin, so a new page can't be
 *     authored this way. That is the supported path: nostalgie media goes into
 *     content through the [nostalgie] block/shortcode, which previews correctly
 *     in the editor and handles video too.
 *  2. REPAIR, this class, for content that already did it. `render_block`
 *     rewrites the stored markup at RENDER time, so what is frozen in
 *     post_content is only ever an identifier, and the URL the browser gets is
 *     minted fresh per request. That is precisely what the block/shortcode do,
 *     and it is why the frozen-URL objection above does not apply here.
 *
 * Both editions, under the shortcode's mint rule (Shortcode::may_mint()): a
 * published page is an already-made decision and mints for every visitor, a
 * draft mints for a viewer who could publish it, and anything else mints only
 * for a viewer who may browse the file's account. Otherwise a contributor
 * could mint a URL to any import by typing `wp-image-<id>` into a draft.
 *
 * Two rewrites, because core content carries the reference in two shapes:
 *
 *   - `<img class="… wp-image-<id> …">`, core's convention for an attachment
 *     it rendered (Image, Gallery, Media & Text, Cover, and any third-party
 *     block that followed it). The id is right there in the class, and
 *     `size-<slug>` beside it names which variant was chosen, so this path knows
 *     exactly which file to mint. srcset/sizes are dropped rather than rewritten
 *     candidate by candidate: every candidate is a raw uploads URL the browser
 *     might pick, and a signed URL per width would be bloat for no gain.
 *   - any surviving raw `uploads/nostalgie/…` URL, the "Link to: Media file"
 *     anchor around an image, and the core Video/Audio blocks, whose markup
 *     carries no attachment id at all. Resolved back to an id by URL, which is
 *     the only handle those have.
 *
 * Cost is two strpos() per rendered block; everything else is behind them.
 */
class CoreMedia {

	/** Core's class convention for "this img is attachment N". */
	private const ID_CLASS = 'wp-image-';

	/** Resolved raw URL → [ attachment id, gated URL ], per request (a gallery repeats). */
	private static array $by_url = [];

	/**
	 * Hook the render-time rewrite. Registered unconditionally (both editions,
	 * front end and REST block rendering) from nostalgie.php.
	 */
	public static function register(): void {
		add_filter( 'render_block', [ __CLASS__, 'filter_block' ], 10, 2 );
	}

	/**
	 * render_block: rewrite a core block's stored markup. Both guards are plain
	 * substring tests so a page of ordinary blocks pays almost nothing, the
	 * first catches core's `wp-image-<id>` convention, the second any raw URL
	 * into the imported-media directory.
	 *
	 * PRE: only a reference in the block's OWN saved markup (`innerHTML`) is
	 * rewritten. A wrapper such as core/post-content or core/comment-content
	 * renders text from elsewhere into its output, and that text was already
	 * judged where it was written (a draft's content inside its own
	 * `the_content`) or was never placed by an entitled user at all (a raw
	 * uploads URL typed into a comment). Rewriting it again here, outside
	 * `the_content`, would mint as if a template had placed it.
	 */
	public static function filter_block( $content, $block = [] ) {
		if ( ! is_string( $content ) || $content === '' ) {
			return $content;
		}
		$own = is_array( $block ) ? (string) ( $block['innerHTML'] ?? '' ) : '';

		$has_class = strpos( $own, self::ID_CLASS ) !== false && strpos( $content, self::ID_CLASS ) !== false;
		$base      = self::uploads_base();
		$has_url   = $base !== '' && strpos( $own, $base ) !== false && strpos( $content, $base ) !== false;
		if ( ! $has_class && ! $has_url ) {
			return $content;
		}

		if ( $has_class ) {
			$content = self::regate_images( $content, $own );
		}
		// Re-test: the image pass replaces raw URLs with gated ones, so what is
		// left here is what it did not reach (anchors, <video>, <audio>).
		return ( $has_url && strpos( $content, $base ) !== false )
			? self::regate_urls( $content, $base, $own )
			: $content;
	}

	/**
	 * Rewrite every `<img>` core tagged with `wp-image-<id>` that resolves to
	 * imported media. Non-nostalgie images are left exactly as they were, so
	 * this is invisible on a page that mixes ordinary and imported media.
	 */
	private static function regate_images( string $html, string $own ): string {
		if ( ! class_exists( '\WP_HTML_Tag_Processor' ) ) {
			return $html; // Never at the WP floor; defensive only.
		}

		$tags    = new \WP_HTML_Tag_Processor( $html );
		$touched = false;

		while ( $tags->next_tag( 'IMG' ) ) {
			$class = (string) $tags->get_attribute( 'class' );
			$aid   = self::attachment_id_from_class( $class );
			if ( $aid === 0
				|| ! preg_match( '/\\b' . self::ID_CLASS . $aid . '\\b/', $own )
				|| ! self::is_nostalgie_media( $aid )
				|| ! Shortcode::may_mint( $aid, true ) ) {
				continue;
			}
			$url = Shortcode::media_url( $aid, self::size_from_class( $class ) );
			if ( $url === '' ) {
				continue;
			}
			$tags->set_attribute( 'src', $url );
			// Every srcset candidate is a raw uploads URL, and the browser is
			// free to prefer one over src, so the whole set has to go, not just
			// the src. `sizes` describes a srcset that no longer exists.
			$tags->remove_attribute( 'srcset' );
			$tags->remove_attribute( 'sizes' );
			$touched = true;
		}

		return $touched ? $tags->get_updated_html() : $html;
	}

	/**
	 * Replace any remaining raw imported-media URL with its gated equivalent:
	 * the anchor a "Link to: Media file" image sits in, the core Video/Audio
	 * blocks, and a Cover block's inline `background-image:url(…)` — none of which
	 * carry an attachment id in their markup, so each is resolved back to an id by
	 * URL (its only handle).
	 *
	 * Written through WP_HTML_Tag_Processor: set_attribute() escapes each value as
	 * it writes it, so the returned markup is safe by construction without running
	 * esc_html over valid HTML. Never rebuild the markup by substituting raw URLs
	 * into the string — the write, not a concatenation, is what makes the output
	 * escaped.
	 *
	 * Unresolvable URLs (a sub-size, which attachment_url_to_postid() does not
	 * map, or a file no longer in the library) are left alone: they 403 exactly
	 * as they do today, which is the status quo rather than a new failure.
	 */
	private static function regate_urls( string $html, string $base, string $own ): string {
		if ( ! class_exists( '\WP_HTML_Tag_Processor' ) ) {
			return $html; // Never at the WP floor; defensive only.
		}

		$tags    = new \WP_HTML_Tag_Processor( $html );
		$touched = false;

		while ( $tags->next_tag() ) {
			// src (Video/Audio + their <source>), href (link-to-media anchor),
			// poster (a Video block's chosen poster frame) — every attribute that
			// can carry a raw uploads URL a browser would fetch directly.
			foreach ( [ 'src', 'href', 'poster' ] as $attr ) {
				$val = $tags->get_attribute( $attr );
				if ( ! is_string( $val ) || strpos( $val, $base ) === false || strpos( $own, $val ) === false ) {
					continue;
				}
				$gated = self::gated_url_for_raw( $val );
				if ( $gated === '' ) {
					continue;
				}
				$tags->set_attribute( $attr, $gated );
				$touched = true;
				if ( $tags->get_tag() === 'IMG' ) {
					// As in regate_images: every srcset candidate is a raw uploads
					// URL the browser may prefer over src, so the whole set goes.
					$tags->remove_attribute( 'srcset' );
					$tags->remove_attribute( 'sizes' );
				}
			}

			// A Cover block rides its image on an inline `background-image:url(…)`
			// rather than an <img>, so its URL lives in the style attribute.
			$style = $tags->get_attribute( 'style' );
			if ( is_string( $style ) && strpos( $style, $base ) !== false ) {
				$new = self::regate_css_urls( $style, $base, $own );
				if ( $new !== $style ) {
					$tags->set_attribute( 'style', $new );
					$touched = true;
				}
			}
		}

		return $touched ? $tags->get_updated_html() : $html;
	}

	/**
	 * Swap every imported-media URL inside a CSS value (a `url(…)`) for its gated
	 * equivalent, returning the rewritten value. The caller writes it back with
	 * set_attribute(), which escapes it for the attribute, so this only resolves
	 * the URLs. The delimiter set stops at anything that ends a URL in CSS; `)`
	 * is in it so a `url(…)` match does not swallow the closing paren.
	 */
	private static function regate_css_urls( string $css, string $base, string $own ): string {
		return (string) preg_replace_callback(
			'#' . preg_quote( $base, '#' ) . '[^"\'\s<>()\\\\]+#',
			static function ( $m ) use ( $own ) {
				$gated = strpos( $own, $m[0] ) !== false ? self::gated_url_for_raw( $m[0] ) : '';
				return $gated !== '' ? $gated : $m[0];
			},
			$css
		);
	}

	/**
	 * The gated URL for a raw uploads URL, or '' when it does not resolve to
	 * imported media. Memoized per request: one gallery repeats the same handful
	 * of URLs across its items, and attachment_url_to_postid() is a query.
	 */
	private static function gated_url_for_raw( string $raw ): string {
		if ( ! isset( self::$by_url[ $raw ] ) ) {
			$aid                  = (int) attachment_url_to_postid( $raw );
			self::$by_url[ $raw ] = [ $aid, ( $aid > 0 && self::is_nostalgie_media( $aid ) ) ? Shortcode::media_url( $aid ) : '' ];
		}
		[ $aid, $gated ] = self::$by_url[ $raw ];
		// Asked per call, never cached: one request can render a published page
		// and a draft, and only the first is placed.
		return ( $gated !== '' && Shortcode::may_mint( $aid, true ) ) ? $gated : '';
	}

	/**
	 * The attachment id core encoded in an image's class list (`wp-image-123`),
	 * or 0 when there is none. Pure, no WordPress, so the parsing is testable.
	 *
	 * Matched on whole class tokens so a theme's own `is-wp-image-2` cannot be
	 * mistaken for it.
	 */
	public static function attachment_id_from_class( string $class ): int {
		foreach ( preg_split( '/\s+/', trim( $class ) ) as $token ) {
			if ( $token !== '' && preg_match( '/^' . self::ID_CLASS . '(\d+)$/', $token, $m ) ) {
				return (int) $m[1];
			}
		}
		return 0;
	}

	/**
	 * The registered size core recorded alongside the id (`size-large`), or null
	 * for the original file, which is what `size-full`, an absent class, and an
	 * unrecognized token all mean. Pure, like the id parser above.
	 *
	 * Returning the slug rather than resolving it keeps this honest about the
	 * one case it cannot know: a variant that was never generated. media_url()
	 * already falls back to the full file for a size that is missing on disk.
	 */
	public static function size_from_class( string $class ): ?string {
		foreach ( preg_split( '/\s+/', trim( $class ) ) as $token ) {
			if ( $token !== '' && preg_match( '/^size-([a-z0-9_-]+)$/i', $token, $m ) ) {
				return strtolower( $m[1] ) === 'full' ? null : $m[1];
			}
		}
		return null;
	}

	/** The uploads URL prefix imported media lives under, or '' if unavailable. */
	private static function uploads_base(): string {
		$dir = wp_upload_dir();
		return empty( $dir['baseurl'] ) ? '' : $dir['baseurl'] . '/nostalgie/';
	}

	/** True for an attachment carrying the _nostalgie import marker. */
	private static function is_nostalgie_media( int $aid ): bool {
		return $aid > 0
			&& get_post_type( $aid ) === 'attachment'
			&& (bool) get_post_meta( $aid, '_nostalgie', true );
	}
}
