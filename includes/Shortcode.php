<?php
namespace Nostalgie;

/**
 * [nostalgie] shortcode + Gutenberg block, embed imported Instagram media in
 * ordinary WordPress content. Available in both editions.
 *
 * USAGE
 *   [nostalgie id="<media-id>"]                 one media item (img or video)
 *   [nostalgie id="<id1>,<id2>,<id3>"]          several items, in that order
 *   [nostalgie post="<post-id>"]                a post/carousel, all its media
 *   [nostalgie post="<post-id>" account="user"] disambiguate across accounts
 *
 * `id` and `post` are STABLE Instagram ids, never WordPress attachment ids, so
 * a shortcode keeps working after a re-import:
 *   id, an individual item's id: the basename, without extension, of its
 *          export uri (e.g. "18094400437317968").
 *   post, a post/carousel id: the basename of its source_uri.
 * `id` wins if both are given. Find either with the block's media picker, or
 * with the nostalgie/find-post ability.
 *
 * LAYOUT (a stack of 2 or more items; a lone item always renders plain)
 *   layout="carousel"  default. A horizontal swipeable CSS strip, no JS.
 *   layout="grid"      uniform square thumbnail grid.
 *   layout="none"      plain stacked elements.
 *   align="wide"       left|center|right|wide|full, as the block's toolbar.
 *   class="…"          extra CSS class(es) on the wrapper div.
 * Styles live in assets/frontend.css; override them in your theme.
 *
 * IMAGES (ignored for video)
 *   size="large"       which generated variant to serve: thumbnail|medium|
 *                      large|full. Default full. Video always serves the
 *                      original.
 *   alt="…"            alt text. Defaults to the owning post's caption.
 *
 * SIZING (either media kind; mirrors the core Image block)
 *   width="50%"        a bare number means px; %/em/rem/vw/vh also accepted.
 *   height="300px"     unparseable values are dropped, not emitted.
 *   aspect="16/9"      "" or "auto" uses the media's own ratio.
 *   scale="cover"      cover|contain|fill|none|scale-down. Needs a height or
 *                      an aspect ratio to do anything, as in the core block.
 *
 * VIDEO (ignored for images)
 *   autoplay="1"       browsers require muted, so this forces muted on.
 *   muted="1"          implied by autoplay.
 *   loop="1"           restart on end.
 *   controls="0"       hide native controls. Default on. Pair with autoplay,
 *                      or there is no way to start playback.
 *
 * SAVING: imported media always carries casual-save friction, and there is no
 * attribute to opt out. It is a DETERRENT, not a security control, the media URL
 * is in the element's src and the real protection is the server-side gate.
 *
 * CACHING CAVEAT: the media URL is time-limited, so a full-page cache that
 * stores rendered HTML serves a stale URL until it refreshes (the URL's
 * lifetime is on the order of hours). Exclude pages using this shortcode from
 * full-page caching, or accept that window.
 */
class Shortcode {

	/** Front-end asset handles (assets/frontend.*), enqueued per render. */
	private const STYLE_HANDLE  = 'nostalgie-media';
	private const SCRIPT_HANDLE = 'nostalgie-media';

	public static function register(): void {
		add_shortcode( 'nostalgie', [ __CLASS__, 'render' ] );

		// POST: assets registered, not enqueued — build() enqueues per render so
		// a page with no rendered media pays nothing.
		if ( function_exists( 'wp_register_style' ) ) {
			wp_register_style(
				self::STYLE_HANDLE,
				NOSTALGIE_URL . 'assets/frontend.css',
				[],
				NOSTALGIE_VERSION
			);
		}
		if ( function_exists( 'wp_register_script' ) ) {
			// Footer, dependency-free: binds one delegated listener, nothing to
			// say about markup that hasn't rendered yet.
			wp_register_script(
				self::SCRIPT_HANDLE,
				NOSTALGIE_URL . 'assets/frontend.js',
				[],
				NOSTALGIE_VERSION,
				true
			);
		}
	}

	/**
	 * PRE: must stay dynamic — block.json omits `render` so this callback takes
	 * precedence; a static block would freeze a time-limited URL into
	 * post_content and 403 once the window lapsed.
	 */
	public static function register_block(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return; // Pre-5.8 / block editor unavailable, the shortcode still works.
		}

		register_block_type( NOSTALGIE_DIR . 'blocks/media', [
			'render_callback' => [ __CLASS__, 'render_block' ],
			// PRE: style_handles must be declared here, not left to build()'s
			// wp_enqueue_style() — the editor preview is a ServerSideRender REST
			// response with no <head> for that call to enqueue into, so the
			// canvas would render media unsized without this.
			'style_handles'        => [ self::STYLE_HANDLE ],
			'editor_style_handles' => [ self::STYLE_HANDLE ],
		] );

		// Handle is register_block_type()'s auto-generated
		// "<namespace>-<name>-editor-script".
		if ( function_exists( 'wp_set_script_translations' ) ) {
			wp_set_script_translations(
				'nostalgie-media-editor-script',
				'nostalgie',
				NOSTALGIE_DIR . 'languages'
			);
		}

		// Picker config is localized separately, by BlockPicker::localize() on
		// enqueue_block_editor_assets — not here, since init runs per front-end
		// request too and that config costs a nonce plus an accounts query.
	}

	/**
	 * PRE: align= is read here, not in build() — the block sources its align
	 * class from get_block_wrapper_attributes(), so reading it in the shared
	 * path would emit it twice on a block.
	 */
	public static function render( $atts ): string {
		$atts  = is_array( $atts ) ? $atts : [];
		$built = self::build( $atts, false );
		if ( $built === null ) {
			return '';
		}
		if ( $built['html'] === '' ) {
			return $built['notice'];
		}

		$classes = $built['classes'];
		$align   = self::align_class( $atts['align'] ?? '' );
		if ( $align !== '' ) {
			$classes[] = $align;
		}

		return $built['notice'] . '<div class="' . esc_attr( implode( ' ', $classes ) ) . '"'
			. ( $built['style'] !== '' ? ' style="' . esc_attr( $built['style'] ) . '"' : '' )
			. '>' . $built['html'] . '</div>';
	}

	/**
	 * PRE: needs get_block_wrapper_attributes() for the wrapper — without it,
	 * align/className silently do nothing on the front end.
	 */
	public static function render_block( $attributes = [], $content = '', $block = null ): string {
		$built = self::build( is_array( $attributes ) ? $attributes : [], true );
		if ( $built === null ) {
			return '';
		}
		if ( $built['html'] === '' ) {
			return $built['notice'];
		}
		$class = implode( ' ', $built['classes'] );

		if ( function_exists( 'get_block_wrapper_attributes' ) ) {
			$extra = [ 'class' => $class ];
			if ( $built['style'] !== '' ) {
				$extra['style'] = $built['style'];
			}
			return $built['notice'] . '<div ' . get_block_wrapper_attributes( $extra ) . '>'
				. $built['html'] . '</div>';
		}
		return $built['notice'] . '<div class="' . esc_attr( $class ) . '"'
			. ( $built['style'] !== '' ? ' style="' . esc_attr( $built['style'] ) . '"' : '' )
			. '>' . $built['html'] . '</div>';
	}

	/**
	 * POST: null when nothing resolves and there is no notice. Otherwise `html`
	 * is the media ('' when every file was held back), `notice` the editor-only
	 * notice that goes BEFORE the wrapper (inside it, a carousel would make it
	 * a slide), and `style` ends with a semicolon, since
	 * get_block_wrapper_attributes() concatenates it with the supports layer's.
	 *
	 * @return array{html:string,classes:string[],style:string,notice:string}|null
	 */
	private static function build( array $atts, bool $as_block ): ?array {
		$atts = shortcode_atts(
			[
				'id'       => '',
				'post'     => '',
				'account'  => '',
				'layout'   => 'carousel',
				'size'     => '',
				'width'    => '',
				'height'   => '',
				'aspect'   => '',
				'scale'    => '',
				'alt'      => '',
				'class'    => '',
				'autoplay' => '',
				'muted'    => '',
				'loop'     => '',
				'controls' => '1',
			],
			$atts,
			'nostalgie'
		);

		// autoplay forces muted (audible autoplay is blocked); size/alt apply to
		// images only (see media_element).
		$autoplay = self::is_truthy( $atts['autoplay'] );
		$opts     = [
			'size'     => trim( (string) $atts['size'] ),
			'alt'      => (string) $atts['alt'],
			'autoplay' => $autoplay,
			'muted'    => $autoplay || self::is_truthy( $atts['muted'] ),
			'loop'     => self::is_truthy( $atts['loop'] ),
			'controls' => self::is_truthy( $atts['controls'] ),
		];

		// class= is the shortcode's counterpart to the block's "Additional CSS
		// class(es)"; appended here so every output path carries it.
		$base_classes = [ 'nostalgie-media' ];
		foreach ( preg_split( '/\s+/', trim( (string) $atts['class'] ) ) as $cls ) {
			if ( $cls !== '' ) {
				$base_classes[] = sanitize_html_class( $cls );
			}
		}

		// Sizing lands on the WRAPPER, not each element, so one style string
		// governs every output path. Unparseable values yield '' and emit
		// nothing, rather than injecting a typo into the style attribute.
		$style  = '';
		$width  = self::css_length( $atts['width'] );
		$height = self::css_length( $atts['height'] );
		$aspect = self::css_aspect( $atts['aspect'] );
		if ( $width !== '' ) {
			$style .= 'width:' . $width . ';';
		}
		if ( $height !== '' ) {
			$style .= 'height:' . $height . ';';
		}
		if ( $aspect !== '' ) {
			$style .= 'aspect-ratio:' . $aspect . ';';
		}
		// scale only means something once height/aspect gives the wrapper a box
		// to fill. The modifier class turns on the stylesheet's fill rules; the
		// custom property carries object-fit, which doesn't inherit and the
		// wrapper isn't the fitted element.
		if ( $height !== '' || $aspect !== '' ) {
			$base_classes[] = 'nostalgie-media--sized';
			$style         .= '--nostalgie-scale:' . self::css_scale( $atts['scale'] ) . ';';
		}

		// Only pages that render media pay for the front-end assets.
		if ( function_exists( 'wp_enqueue_style' ) ) {
			wp_enqueue_style( self::STYLE_HANDLE );
		}
		if ( function_exists( 'wp_enqueue_script' ) ) {
			wp_enqueue_script( self::SCRIPT_HANDLE );
		}

		$ids = [];
		if ( $atts['id'] !== '' ) {
			// id: one or more stable IG/FB media ids (uri basenames), not local
			// attachment ids; resolved below preserving the given order.
			$refs = [];
			foreach ( explode( ',', $atts['id'] ) as $raw ) {
				$ref = trim( $raw );
				if ( $ref !== '' ) {
					$refs[] = $ref;
				}
			}
			$ids = self::media_ids_from_refs( $refs, $atts['account'] );
		} elseif ( $atts['post'] !== '' ) {
			$ids = self::post_media_ids( $atts['post'], $atts['account'] );
		}

		$resolved = count( $ids );
		$ids      = array_values( array_filter( $ids, static fn( int $aid ): bool => self::may_mint( $aid, $as_block ) ) );
		$notice   = self::notice( self::placed( $as_block ), $resolved - count( $ids ), $ids );

		$out   = '';
		$count = 0;
		foreach ( $ids as $aid ) {
			$el = self::media_element( $aid, $opts );
			if ( $el !== '' ) {
				$out .= $el;
				$count++;
			}
		}
		if ( $out === '' ) {
			return $notice === '' ? null : [ 'html' => '', 'classes' => [], 'style' => '', 'notice' => $notice ];
		}

		$classes = $base_classes;
		$layout  = self::layout_class( $atts['layout'], $count );
		if ( $layout !== '' ) {
			$classes[] = $layout;
		}

		return [ 'html' => $out, 'classes' => $classes, 'style' => $style, 'notice' => $notice ];
	}

	/**
	 * The one place a render asks whether it may mint a URL for an imported
	 * file. CoreMedia's render-time repair asks here too.
	 *
	 * POST: true when this render is one an entitled user placed (placed()),
	 * which is implicit allow, or when the current viewer may browse the file's
	 * account anyway. Published content, and anything its viewer could publish,
	 * is therefore never gated on the tier.
	 */
	public static function may_mint( int $aid, bool $as_block ): bool {
		return self::placed( $as_block ) || MediaVisibility::may_view_attachment( $aid );
	}

	/**
	 * Whether this render is one an entitled user placed, so implicit allow
	 * applies and every resolved file is minted. The entitled user is whoever
	 * may publish: placing the shortcode on a published page is the decision
	 * to expose that media, whatever the account's is_public flag or media
	 * tier say, so a viewer who could publish the content may also see it
	 * before it is published.
	 *
	 * POST: true for
	 *   - a published, unprotected post's `the_content`;
	 *   - any other post's `the_content` (draft, pending, future, private,
	 *     a preview) when the current viewer may edit that post and publish
	 *     its type;
	 *   - a REST render outside `the_content` (the editor's block renderer)
	 *     when the current viewer may publish posts;
	 *   - the block outside any `the_content` and outside REST, which is a
	 *     template, template part or block widget, all of which only a user
	 *     with edit_theme_options writes;
	 *   - the shortcode inside a widget's text, outside REST.
	 * False everywhere else, a contributor's draft and any text another plugin
	 * runs shortcodes over (a comment above all) included. Never widen the
	 * shortcode's list to "any filter": whoever wrote that text is unknown, and
	 * a comment would mint as freely as a page.
	 */
	protected static function placed( bool $as_block ): bool {
		if ( doing_filter( 'the_content' ) ) {
			$post = get_post();
			if ( ! $post instanceof \WP_Post || post_password_required( $post ) ) {
				return false;
			}
			return $post->post_status === 'publish' || self::viewer_may_publish( $post );
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return current_user_can( 'publish_posts' );
		}
		return $as_block
			|| doing_filter( 'widget_text' )
			|| doing_filter( 'widget_text_content' )
			|| doing_filter( 'widget_block_content' );
	}

	/** POST: true when the current viewer may edit $post and publish its post type. */
	private static function viewer_may_publish( \WP_Post $post ): bool {
		$type = get_post_type_object( $post->post_type );
		return $type !== null
			&& current_user_can( 'edit_post', $post->ID )
			&& current_user_can( $type->cap->publish_posts );
	}

	/** Option holding the placement log Diagnostics shows. Never autoloaded. */
	public const UNPLACED_OPTION = 'nostalgie_unplaced_renders';

	/** Most entries the placement log keeps, newest first. */
	private const UNPLACED_MAX = 10;

	/**
	 * Where this render sits, for the notices and the placement log.
	 *
	 * POST: 'content' inside `the_content` or a REST render, 'comment' inside
	 * comment text, 'elsewhere' for anything else (a plugin's own field, a
	 * theme template, a builder template).
	 */
	private static function context(): string {
		if ( doing_filter( 'the_content' ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return 'content';
		}
		if ( doing_filter( 'comment_text' ) || doing_filter( 'get_comment_text' ) ) {
			return 'comment';
		}
		return 'elsewhere';
	}

	/**
	 * The notice printed before the media, for logged-in users with edit_posts
	 * only. It says why, never what: no file, account or count.
	 *
	 * PRE:  $placed is placed() for this render, $held the number of resolved
	 *       files may_mint() refused, $shown the attachment ids it kept.
	 * POST: escaped markup, or '' for every other viewer and every render that
	 *       needs no explanation. An 'elsewhere' render is also recorded in
	 *       the placement log, whoever is viewing, since its visitors see
	 *       nothing and the site owner may never look at it logged in.
	 *
	 * @param int[] $shown
	 */
	private static function notice( bool $placed, int $held, array $shown ): string {
		$context = $placed ? 'placed' : self::context();
		if ( $context === 'elsewhere' && ( $held > 0 || $shown ) ) {
			self::record_unplaced();
		}
		if ( ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() || ! current_user_can( 'edit_posts' ) ) {
			return '';
		}

		$message = '';
		if ( $context === 'placed' ) {
			if ( $shown && self::before_publication() && self::from_private_account( $shown ) ) {
				$message = __( 'This account is marked private. Publishing this page shows these photos and videos to everyone who can see it.', 'nostalgie' );
			}
		} elseif ( $context === 'content' ) {
			if ( $held > 0 ) {
				$message = __( 'Nostalgie media stays hidden here until someone who can publish this page publishes it.', 'nostalgie' );
			}
		} elseif ( $held > 0 || $shown ) {
			$message = __( 'Visitors do not see this Nostalgie media. In this spot it is shown only to people who may browse its account. Use the Nostalgie block, or put the shortcode in a post or page.', 'nostalgie' );
		}

		return $message === '' ? '' : '<p class="nostalgie-notice" role="note">' . esc_html( $message ) . '</p>';
	}

	/** POST: true while the viewer is looking at content not yet published: the editor, or a preview. */
	private static function before_publication(): bool {
		if ( doing_filter( 'the_content' ) ) {
			$post = get_post();
			return $post instanceof \WP_Post && $post->post_status !== 'publish';
		}
		return defined( 'REST_REQUEST' ) && REST_REQUEST;
	}

	/**
	 * POST: true when any of $aids came from an account whose `is_public` is
	 * off.
	 *
	 * @param int[] $aids
	 */
	private static function from_private_account( array $aids ): bool {
		global $wpdb;
		$accounts = [];
		foreach ( $aids as $aid ) {
			$account = (string) get_post_meta( $aid, MediaVisibility::META_ACCOUNT, true );
			if ( $account !== '' ) {
				$accounts[ $account ] = true;
			}
		}
		$table = $wpdb->prefix . 'nostalgie_accounts';
		foreach ( array_keys( $accounts ) as $account ) {
			// One query per account: a shortcode almost always resolves a single one.
			$public = $wpdb->get_var( $wpdb->prepare( 'SELECT is_public FROM %i WHERE username = %s', $table, $account ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare()
			if ( $public !== null && (int) $public === 0 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * POST: the placement log holds this request's path and the filter the
	 * shortcode ran under ('template' when none), stamped now. Written only for
	 * a new entry or one last seen over a day ago, so a busy page costs one
	 * write a day. Keeps the newest UNPLACED_MAX entries, never autoloaded.
	 */
	private static function record_unplaced(): void {
		if ( is_admin() || ! isset( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}
		$path = (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH );
		if ( $path === '' ) {
			return;
		}
		$filter = current_filter();
		$where  = is_string( $filter ) && $filter !== '' ? sanitize_key( $filter ) : 'template';
		$key    = md5( $path . '|' . $where );
		$log    = get_option( self::UNPLACED_OPTION, [] );
		$log    = is_array( $log ) ? $log : [];
		$now    = time();
		if ( isset( $log[ $key ]['seen'] ) && $now - (int) $log[ $key ]['seen'] < DAY_IN_SECONDS ) {
			return;
		}
		$log[ $key ] = [ 'path' => $path, 'where' => $where, 'seen' => $now ];
		uasort( $log, static fn( $a, $b ) => (int) ( $b['seen'] ?? 0 ) <=> (int) ( $a['seen'] ?? 0 ) );
		update_option( self::UNPLACED_OPTION, array_slice( $log, 0, self::UNPLACED_MAX, true ), false );
	}

	/**
	 * POST: the placement log, newest first, each entry
	 * [ 'path' => string, 'where' => string, 'seen' => int ].
	 *
	 * @return array<int,array{path:string,where:string,seen:int}>
	 */
	public static function unplaced_renders(): array {
		$log = get_option( self::UNPLACED_OPTION, [] );
		$out = [];
		foreach ( is_array( $log ) ? $log : [] as $entry ) {
			if ( is_array( $entry ) && isset( $entry['path'], $entry['where'], $entry['seen'] ) ) {
				$out[] = [ 'path' => (string) $entry['path'], 'where' => (string) $entry['where'], 'seen' => (int) $entry['seen'] ];
			}
		}
		return $out;
	}

	/**
	 * A CSS length, or '' for anything unrecognized so the caller emits no
	 * declaration. calc()/var() are rejected: an author-controlled expression
	 * must never reach the style attribute.
	 */
	protected static function css_length( $value ): string {
		$v = strtolower( trim( (string) $value ) );
		if ( $v === '' ) {
			return '';
		}
		if ( preg_match( '/^(\d+(?:\.\d+)?)(px|%|em|rem|vw|vh|svw|svh|ch)?$/', $v, $m ) ) {
			return $m[1] . ( isset( $m[2] ) && $m[2] !== '' ? $m[2] : 'px' );
		}
		return '';
	}

	/**
	 * A CSS `aspect-ratio` value ("16/9", or a bare ratio like "1.5"), or '' for
	 * the media's own ratio, which is what "auto"/"original"/an empty value
	 * mean, and what an unrecognized value degrades to. A zero on either side is
	 * refused rather than emitted as a collapsed box.
	 */
	protected static function css_aspect( $value ): string {
		$v = strtolower( trim( (string) $value ) );
		if ( $v === '' || $v === 'auto' || $v === 'original' ) {
			return '';
		}
		if ( preg_match( '#^(\d+(?:\.\d+)?)\s*/\s*(\d+(?:\.\d+)?)$#', $v, $m ) ) {
			return ( (float) $m[1] > 0 && (float) $m[2] > 0 ) ? $m[1] . ' / ' . $m[2] : '';
		}
		if ( preg_match( '/^\d+(?:\.\d+)?$/', $v ) ) {
			return (float) $v > 0 ? $v : '';
		}
		return '';
	}

	/**
	 * An `object-fit` keyword for media filling a sized wrapper. Defaults to
	 * `cover`, the core Image block's default scale, for an empty or
	 * unrecognized value, so this always returns something safe to emit.
	 */
	protected static function css_scale( $value ): string {
		$v = strtolower( trim( (string) $value ) );
		return in_array( $v, [ 'contain', 'fill', 'none', 'scale-down' ], true ) ? $v : 'cover';
	}

	/**
	 * The wrapper's layout modifier class, or '' for a plain stack, which is what
	 * layout="none" and any unrecognized value mean.
	 *
	 * A layout box applies only to a stack of 2+ items: a scroll strip or a grid
	 * around a lone image reads as a mistake, so a single item always renders
	 * plain whatever `layout` says.
	 */
	protected static function layout_class( $value, int $count ): string {
		if ( $count < 2 ) {
			return '';
		}
		switch ( strtolower( trim( (string) $value ) ) ) {
			case 'carousel':
			case 'scroll':
				return 'nostalgie-media--scroll';
			case 'grid':
				return 'nostalgie-media--grid';
		}
		return '';
	}

	/**
	 * The `align*` class for a shortcode `align=` value, or '' when it names no
	 * supported alignment. The keywords are exactly block.json's `supports.align`
	 * list, so the shortcode and the block produce the same markup for the same
	 * intent, and the same theme CSS styles both.
	 */
	protected static function align_class( $value ): string {
		$v = strtolower( trim( (string) $value ) );
		return in_array( $v, [ 'left', 'center', 'right', 'wide', 'full' ], true )
			? 'align' . $v
			: '';
	}

	/**
	 * POST: order preserved. Matching is a prefix of the indexed basename, so a
	 * short ref cannot match the tail of a longer id. Never match on `uri`: a
	 * leading wildcard scans the whole media table.
	 *
	 * @param string[] $refs
	 * @return int[] current attachment ids
	 */
	protected static function media_ids_from_refs( array $refs, string $account = '' ): array {
		if ( empty( $refs ) ) {
			return [];
		}

		global $wpdb;
		$post_media_table = $wpdb->prefix . 'nostalgie_post_media';
		$posts_table      = $wpdb->prefix . 'nostalgie_posts';

		$likes  = [];
		$params = [];
		foreach ( $refs as $ref ) {
			$likes[]  = 'm.basename LIKE %s';
			$params[] = $wpdb->esc_like( $ref ) . '.%';
		}
		$where = '( ' . implode( ' OR ', $likes ) . ' )';

		$sql          = 'SELECT m.uri, m.attachment_id FROM %i m';
		$table_params = [ $post_media_table ];
		if ( $account !== '' ) {
			$sql           .= ' JOIN %i po ON po.id = m.post_id';
			$table_params[] = $posts_table;
			$where         .= ' AND po.account = %s';
			$params[]       = $account;
		}
		$sql .= " WHERE $where AND m.attachment_id > 0";

		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...array_merge( $table_params, $params ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is built above from literal SQL fragments + %i/%s placeholders only; values ride in $params/$table_params and are bound by prepare()

		// Map media id (uri basename) → attachment id, then emit in the caller's
		// requested order, an id= list is explicitly ordered, unlike a carousel.
		$by_ref = [];
		foreach ( (array) $rows as $row ) {
			$by_ref[ pathinfo( $row->uri, PATHINFO_FILENAME ) ] = (int) $row->attachment_id;
		}

		$ids = [];
		foreach ( $refs as $ref ) {
			if ( isset( $by_ref[ $ref ] ) ) {
				$ids[] = $by_ref[ $ref ];
			}
		}
		return $ids;
	}

	/** A post reference to its media attachment ids, in carousel order. */
	private static function post_media_ids( string $ref, string $account = '' ): array {
		global $wpdb;
		$posts_table      = $wpdb->prefix . 'nostalgie_posts';
		$post_media_table = $wpdb->prefix . 'nostalgie_post_media';

		$where  = '( source_uri = %s OR source_uri LIKE %s )';
		$params = [ $ref, $wpdb->esc_like( $ref ) . '.%' ];
		if ( $account !== '' ) {
			$where   .= ' AND account = %s';
			$params[] = $account;
		}

		$post_id = (int) $wpdb->get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where is built above from literal SQL fragments + %s placeholders only; values ride in $params and are bound by prepare()
			"SELECT id FROM %i WHERE $where ORDER BY id LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where is built above from literal SQL fragments + %s placeholders only; values ride in $params
			$posts_table,
			...$params
		) );
		if ( ! $post_id ) {
			return [];
		}

		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			'SELECT attachment_id FROM %i
			 WHERE post_id = %d AND attachment_id > 0
			 ORDER BY sort_order, id',
			$post_media_table,
			$post_id
		) ) );
	}

	/**
	 * Owning post's caption (already UTF-8 decoded, shared by every carousel
	 * item), collapsed to one line for use as alt text. '' when the attachment
	 * maps to no post.
	 */
	private static function media_caption( int $aid ): string {
		global $wpdb;
		$post_media_table = $wpdb->prefix . 'nostalgie_post_media';
		$posts_table      = $wpdb->prefix . 'nostalgie_posts';

		$caption = (string) $wpdb->get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			'SELECT p.caption FROM %i m
			 JOIN %i p ON p.id = m.post_id
			 WHERE m.attachment_id = %d ORDER BY m.id LIMIT 1',
			$post_media_table,
			$posts_table,
			$aid
		) );

		return trim( preg_replace( '/\s+/u', ' ', $caption ) );
	}

	/**
	 * Shortcode atts arrive as strings; treats the usual on-tokens
	 * (1/true/yes/on) as true, plus a bare valueless attribute
	 * (`[nostalgie autoplay]`, which WP passes as a numeric-keyed token).
	 */
	private static function is_truthy( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		return in_array(
			strtolower( trim( (string) $value ) ),
			[ '1', 'true', 'yes', 'on' ],
			true
		);
	}

	/**
	 * POST: '' for ids that aren't nostalgie media — a stray id can't mint a
	 * URL for an unrelated attachment. $opts' video playback flags are ignored
	 * for images.
	 */
	private static function media_element( int $aid, array $opts = [] ): string {
		if ( get_post_type( $aid ) !== 'attachment' || ! get_post_meta( $aid, '_nostalgie', true ) ) {
			return '';
		}

		$is_image = wp_attachment_is_image( $aid );

		// size applies to images only: signed_media_url returns null for a sized
		// video (no thumbnail exists), which would silently drop the element. full
		// / '' resolve to the original in both editions, so normalize them away.
		$size = null;
		if ( $is_image && ! empty( $opts['size'] ) && $opts['size'] !== 'full' ) {
			$size = $opts['size'];
		}

		$url = self::media_url( $aid, $size );
		if ( $url === '' ) {
			return '';
		}

		$src = esc_url( $url );

		if ( $is_image ) {
			// Explicit alt wins; otherwise fall back to the owning post's caption
			// (decoded UTF-8 in the DB) so screen readers get real content instead
			// of an empty string.
			$alt = isset( $opts['alt'] ) && $opts['alt'] !== ''
				? $opts['alt']
				: self::media_caption( $aid );

			$attrs = [
				// The developer loading hook: the gated URL is mirrored here so a
				// theme's own lazy-loader or IntersectionObserver can defer and
				// restore it, and the kind lets one selector target every element.
				'data-nostalgie-src'  => $src,
				'data-nostalgie-type' => 'image',
				// `draggable="false"` is what CSS can't do: Firefox has no
				// -webkit-user-drag, so the stylesheet alone leaves drag-to-desktop
				// open there.
				'draggable'           => 'false',
				'loading'             => 'lazy',
				'decoding'            => 'async',
				'alt'                 => $alt,
			];

			return sprintf(
				'<img src="%s"%s%s />',
				$src,
				self::dimension_attrs( $aid, $size ),
				self::render_attrs( self::filter_attrs( $attrs, $aid, $is_image, $url, $opts ) )
			);
		}

		$autoplay = ! empty( $opts['autoplay'] );
		$muted    = ! empty( $opts['muted'] );
		$loop     = ! empty( $opts['loop'] );
		$controls = ! array_key_exists( 'controls', $opts ) || ! empty( $opts['controls'] );

		$attrs = [
			// `#t=0.1` rides the mirror too so a restored src behaves identically.
			'data-nostalgie-src'      => $src . '#t=0.1',
			'data-nostalgie-type'     => 'video',
			'playsinline'             => true,
			'controls'                => $controls,
			// `muted` as an HTML attribute only sets the *initial* state; some
			// browsers ignore it for autoplay gating unless the property is also
			// set, but WP's `controls`-free markup here is parsed at insertion so
			// the attribute suffices for the autoplay-must-be-muted rule.
			'muted'                   => $muted,
			'loop'                    => $loop,
			// Strips the controls' own save paths (download button, PiP, remote
			// cast). Chromium honors all three; Firefox/Safari ignore controlsList
			// harmlessly. Doesn't reach the right-click menu — assets/frontend.js
			// handles that.
			'controlsList'            => 'nodownload noremoteplayback',
			'disablePictureInPicture' => true,
			'disableRemotePlayback'   => true,
		];
		// autoplay wants the bytes ready, so preload fully; otherwise metadata is
		// enough to decode the poster frame (see `#t=0.1` below).
		if ( $autoplay ) {
			$attrs['autoplay'] = true;
			$attrs['preload']  = 'auto';
		} else {
			$attrs['preload'] = 'metadata';
		}

		// `#t=0.1` nudges a seek to 0.1s so metadata-only preload still Range-
		// fetches enough to decode a first frame as a still poster — without it
		// WebKit paints the video layer green until play, and no ffmpeg poster
		// is available here. `background:#000` covers states that still won't
		// decode pre-play (e.g. iOS Low Power Mode).
		return sprintf(
			'<video src="%s#t=0.1"%s%s style="background:#000"></video>',
			$src,
			self::dimension_attrs( $aid, null ),
			self::render_attrs( self::filter_attrs( $attrs, $aid, $is_image, $url, $opts ) )
		);
	}

	/**
	 * The `nostalgie_media_attributes` filter: a theme or plugin reshapes the
	 * loading strategy (`loading`, `preload`, `fetchpriority`) or adds its own
	 * hooks (a lazy library's `data-*` and class) without forking the renderer.
	 * Runs for both `<img>` and `<video>`. `src` and the dimension attributes
	 * stay outside it, so a filter can never break the element or its CLS box.
	 *
	 * POST: an array; a non-array return is discarded and the defaults stand.
	 *
	 * @param array $attrs    render_attrs() map.
	 * @param bool  $is_image the element kind, so one filter can branch.
	 * @param array $opts     the resolved shortcode/block options.
	 */
	private static function filter_attrs( array $attrs, int $aid, bool $is_image, string $url, array $opts ): array {
		$filtered = apply_filters( 'nostalgie_media_attributes', $attrs, $aid, [
			'is_image' => $is_image,
			'url'      => $url,
			'opts'     => $opts,
		] );
		return is_array( $filtered ) ? $filtered : $attrs;
	}

	/**
	 * Serialize a name => value map to an attribute string, leading space, none
	 * trailing. Every name and value is escaped HERE: values reaching this point
	 * through nostalgie_media_attributes are third-party input.
	 *
	 * `true` renders a bare boolean attribute; `false`/`null` drops it, which is
	 * how a filter removes one. Any other value renders name="value", `''`
	 * included, since `alt=""` is a valid decorative image.
	 */
	private static function render_attrs( array $attrs ): string {
		$out = '';
		foreach ( $attrs as $name => $value ) {
			if ( $value === false || $value === null ) {
				continue;
			}
			if ( $value === true ) {
				$out .= ' ' . esc_attr( $name );
				continue;
			}
			$out .= ' ' . esc_attr( $name ) . '="' . esc_attr( (string) $value ) . '"';
		}
		return $out;
	}

	/**
	 * width/height attributes so the browser reserves the right box (CLS).
	 * Sourced from the file actually SERVED, since `thumbnail` is a square crop
	 * whose ratio differs from the original. '' when nothing is known.
	 */
	private static function dimension_attrs( int $aid, ?string $size ): string {
		$w = 0;
		$h = 0;

		$meta = wp_get_attachment_metadata( $aid );
		if ( is_array( $meta ) ) {
			if ( $size && ! empty( $meta['sizes'][ $size ]['width'] ) && ! empty( $meta['sizes'][ $size ]['height'] ) ) {
				$w = (int) $meta['sizes'][ $size ]['width'];
				$h = (int) $meta['sizes'][ $size ]['height'];
			} elseif ( ! empty( $meta['width'] ) && ! empty( $meta['height'] ) ) {
				$w = (int) $meta['width'];
				$h = (int) $meta['height'];
			}
		}

		// Fallback: the imported dims. Only the original ratio is stored, so this
		// is skipped when a named $size resolved above (its ratio may differ).
		if ( ( $w <= 0 || $h <= 0 ) && ! $size ) {
			global $wpdb;
			$post_media_table = $wpdb->prefix . 'nostalgie_post_media';
			$row              = $wpdb->get_row( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
				'SELECT width, height FROM %i
				 WHERE attachment_id = %d AND width > 0 AND height > 0 LIMIT 1',
				$post_media_table,
				$aid
			) );
			if ( $row ) {
				$w = (int) $row->width;
				$h = (int) $row->height;
			}
		}

		return ( $w > 0 && $h > 0 ) ? sprintf( ' width="%d" height="%d"', $w, $h ) : '';
	}

	/**
	 * POST: '' when unresolvable. Public: wp-admin attachment previews route
	 * through this too.
	 */
	public static function media_url( int $aid, ?string $size = null ): string {
		// base: the wp-json media route resolves a named size to its generated
		// variant (falls back to full for an unknown/missing size). The nonce is
		// scoped per id, not per size, so it covers every variant of the same image.
		return MediaEndpoint::url( $aid, $size );
	}
}
