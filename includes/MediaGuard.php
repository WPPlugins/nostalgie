<?php
namespace Nostalgie;

/**
 * Protection for imported media, on disk and against editing. Two guards over
 * one idea: an imported file is an ARCHIVE artifact, so nothing should read it
 * around the gate, and nothing should rewrite it at all.
 *
 * READING, the webserver deny. Private-account media lands in uploads/nostalgie/
 * with no serving layer, so this deny rule is the only thing between it and a
 * direct public HTTP request. Called from the importer (media construction) and
 * the activation hook, it blocks direct file access at the Apache layer.
 *
 * WRITING, the capability deny (filter_meta_caps). wp-admin offers to crop,
 * rotate and scale any attachment, and the image editor rewrites the file in
 * place; the fields beside it rewrite the title/caption/alt/description. For
 * imported media both are wrong: the file came out of the export ZIP and is the
 * copy of record, and the text is re-derived from the export on every import.
 * Denying `edit_post` on those attachments is what turns all of it off, see the
 * method for why a capability, and not hidden buttons, is the mechanism.
 */
class MediaGuard {

	/**
	 * Path to the Apache deny rule shipped into uploads/nostalgie/.
	 * Returns null when wp_upload_dir() isn't resolvable (e.g. tests with
	 * no WP loaded) so callers can short-circuit cleanly.
	 */
	public static function uploads_htaccess_path(): ?string {
		if ( ! function_exists( 'wp_upload_dir' ) ) {
			return null;
		}
		$upload = wp_upload_dir();
		if ( empty( $upload['basedir'] ) ) {
			return null;
		}
		return $upload['basedir'] . '/nostalgie/.htaccess';
	}

	/**
	 * Content written to uploads/nostalgie/.htaccess. Carries both Apache
	 * 2.4+ (Require all denied) and 2.2 (Order/Deny) syntaxes so the deny
	 * holds across either runtime. nginx ignores .htaccess and needs an
	 * equivalent `location` block installed by hand.
	 */
	public static function uploads_htaccess_content(): string {
		return implode( "\n", [
			'# Nostalgie: deny direct HTTP access to imported media. Files are',
			'# served only via signed or nonce-gated, time-limited tokens through a',
			'# gated PHP endpoint (PHP filesystem reads + mod_xsendfile internal',
			'# redirects bypass this rule).',
			'<IfModule mod_authz_core.c>',
			'    Require all denied',
			'</IfModule>',
			'<IfModule !mod_authz_core.c>',
			'    Order allow,deny',
			'    Deny from all',
			'</IfModule>',
			'',
		] );
	}

	/**
	 * Write the deny .htaccess if missing. Idempotent: file_exists short-circuits
	 * so an admin-edited file is never overwritten. Called from the activation
	 * hook and again from Importer::sideload_from_zip so a deploy that wipes
	 * the uploads dir self-heals on the next import.
	 *
	 * Accepts an optional $path for tests; production callers pass nothing.
	 */
	public static function write_uploads_htaccess( ?string $path = null ): bool {
		if ( $path === null ) {
			$path = self::uploads_htaccess_path();
			if ( $path === null ) {
				return false;
			}
		}
		$dir = dirname( $path );
		if ( ! is_dir( $dir ) ) {
			// wp_mkdir_p() is a permissioned wrapper over mkdir() that does not
			// initialize WP_Filesystem, so it creates our uploads-owned dir without
			// risking an FTP-credentials prompt. Always loaded by the time this runs.
			wp_mkdir_p( $dir );
		}
		if ( file_exists( $path ) ) {
			return true;
		}
		// Direct write, not WP_Filesystem. This runs from the activation hook and
		// again mid-import, neither of which can put up a credentials form, and
		// WP_Filesystem() on an FTP-configured site returns false rather than
		// falling back to the direct write that would have succeeded. The file it
		// writes is a security control, so failing to write it because a
		// filesystem abstraction wanted credentials is the wrong outcome.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- operates on our own uploads-owned path; forcing WP_Filesystem risks an FTP-credential prompt on a background request
		return false !== @file_put_contents( $path, self::uploads_htaccess_content() );
	}

	/**
	 * Whether this server ignores the deny rule above, i.e. whether imported
	 * media is protected on disk by anything at all.
	 *
	 * nginx reads no .htaccess, so on nginx the file written above is inert and
	 * the equivalent `location` block has to be pasted into the server config by
	 * hand. Nothing in the plugin can do that or verify it did happen, so the
	 * honest thing is to say so where it matters: the import disclosure, at the
	 * moment media is about to be written.
	 *
	 * Deliberately conservative in BOTH directions of doubt. An unreadable or
	 * absent SERVER_SOFTWARE answers false rather than true: this drives a
	 * warning, and one shown to every Apache admin whose SAPI happens to be
	 * quiet is a warning people learn to skip past. Conversely a match is
	 * reported even when NOSTALGIE_XSEND_MODE is 'nginx' (i.e. someone has
	 * clearly configured nginx for this plugin already), because xsend mode
	 * proves an `internal` location exists for the stream endpoint, not that the
	 * uploads path is denied.
	 */
	public static function server_ignores_htaccess(): bool {
		// Read only for the stripos() below, never output/stored/queried.
		$software = isset( $_SERVER['SERVER_SOFTWARE'] )
			? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) )
			: '';
		return $software !== '' && stripos( $software, 'nginx' ) !== false;
	}

	/**
	 * PRE:  $present  - the deny file exists and was readable.
	 *       $denies   - its content actually refuses access.
	 *       $ignored  - this server does not read .htaccess at all (nginx).
	 * POST: 'unenforceable', 'missing', 'modified' or 'present'.
	 *
	 * Answered ENTIRELY from the filesystem and SERVER_SOFTWARE. This must never
	 * become a request: it runs on an admin page render, on customer servers whose
	 * loopback may be blocked, whose logs, WAF and fail2ban would record whatever
	 * we send, and whose admin did not ask this plugin to generate traffic. What
	 * cannot be determined locally is REPORTED as undetermined, never gone and
	 * fetched.
	 *
	 * The nginx answer therefore comes first and is not a failure state: the deny
	 * file is genuinely inert there, the `location` block that replaces it lives in
	 * server config PHP cannot read, and no amount of local inspection will settle
	 * it. Saying so is the whole truth available.
	 */
	public static function deny_rule_state( bool $present, bool $denies, bool $ignored ): string {
		if ( $ignored ) {
			return 'unenforceable';
		}
		if ( ! $present ) {
			return 'missing';
		}
		return $denies ? 'present' : 'modified';
	}

	/** POST: true when $content actually refuses access, in either Apache syntax. */
	public static function content_denies( string $content ): bool {
		return (bool) preg_match( '/^\s*(Require\s+all\s+denied|Deny\s+from\s+all)\s*$/mi', $content );
	}

	/**
	 * POST: [ 'state' => <deny_rule_state>, 'path' => ?string ] for the live install.
	 * The one WordPress-bound part; the decision above stays pure.
	 */
	public static function deny_rule_status(): array {
		$path = self::uploads_htaccess_path();
		if ( $path === null ) {
			return [ 'state' => 'missing', 'path' => null ];
		}

		$present  = is_readable( $path );
		// A local file this plugin wrote, read to report its state on an admin
		// screen. The sniff's remedy (wp_remote_get) is for URLs, and nothing
		// here may issue an HTTP request; see the class docblock.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- operates on our own uploads-owned path; forcing WP_Filesystem risks an FTP-credential prompt on a background request
		$content  = $present ? (string) @file_get_contents( $path ) : '';

		return [
			'state' => self::deny_rule_state( $present, self::content_denies( $content ), self::server_ignores_htaccess() ),
			'path'  => $path,
		];
	}

	/**
	 * Make imported attachments read-only: deny `edit_post` on anything carrying
	 * the `_nostalgie` marker. Hooked on map_meta_cap, registered unconditionally
	 * (the REST write routes are not an admin request).
	 *
	 * WHY A CAPABILITY, not hidden buttons. Everything wp-admin offers for an
	 * attachment hangs off this one check, UI and handler alike, so declining it
	 * closes both at once, core has the read-only rendering already written and
	 * simply waits to be told:
	 *   - wp_prepare_attachment_for_js() withholds nonces.update / nonces.edit /
	 *     editLink, so media-views.js computes `can.save = false`, and
	 *     media-template.php stamps `readonly` on the title/caption/alt/
	 *     description inputs and drops the Edit Image button and details link.
	 *   - wp_ajax_image_editor(), wp_ajax_save_attachment() and the
	 *     wp/v2/media write routes all re-check it server-side, so going around
	 *     the UI gets the same answer.
	 * Hiding the controls in CSS would do neither.
	 *
	 * SCOPE, editing only. `delete_post` is deliberately untouched: removing a
	 * stray from the library stays possible, and it is recoverable by re-importing
	 * the ZIP, whereas a crop is not. Nor does this touch `read_post`, or the
	 * library would stop listing the media it is protecting.
	 *
	 * The plugin's own deletion path is unaffected either way, wp_delete_attachment()
	 * performs no capability check (the caps live in the admin/AJAX handlers around
	 * it), so `wp nostalgie clear`, clear-account and the Delete-account button
	 * keep working regardless of what is denied here.
	 *
	 * Known consequence: the Edit Media screen (post.php?post=N&action=edit) is
	 * gated on the same cap, so it becomes unreachable for imported media and the
	 * details are read in the Media Library modal instead. MediaLibrary::filter_video_shortcode
	 * and MediaLibrary::filter_sample_permalink_html exist for that screen and are kept:
	 * they cost nothing and are what a future relaxation of this rule would need.
	 *
	 * `is_nostalgie_media()` is `protected static` (the overridable-wrapper
	 * pattern) so tests can drive the mapping without WordPress.
	 *
	 * @param string[] $caps    primitive caps the meta cap maps to
	 * @param string   $cap     the meta cap being mapped
	 * @param int      $user_id user the check is for (unused, this is about the object)
	 * @param array    $args    $args[0] is the object (post ID or WP_Post) for an object-level cap
	 * @return string[]
	 */
	public static function filter_meta_caps( $caps, $cap, $user_id = 0, $args = [] ): array {
		$caps = (array) $caps;
		if ( $cap !== 'edit_post' ) {
			return $caps;
		}
		// $args[0] is the post for an object-level cap, and core passes it as
		// either an ID or a WP_Post depending on the caller. Read ->ID off an
		// object rather than casting it: an object-to-int cast warns and yields
		// a meaningless int. Kept WordPress-free so the mapping stays testable.
		$obj = $args[0] ?? 0;
		$aid = is_object( $obj ) ? (int) ( $obj->ID ?? 0 ) : (int) $obj;
		if ( $aid <= 0 || ! static::is_nostalgie_media( $aid ) ) {
			return $caps;
		}
		// The canonical deny token: core honors it even for a super admin
		// (WP_User::has_cap short-circuits on it before granting everything).
		return [ 'do_not_allow' ];
	}

	/**
	 * READING THROUGH CORE. An imported file is an unattached attachment, and
	 * WordPress treats an unattached attachment as published: wp/v2/media lists
	 * it to a logged-out caller, with its caption, its title and its file URL,
	 * and the attachment page and core oEmbed answer for it too. The four
	 * methods below close those surfaces to anyone MediaVisibility does not let
	 * browse the account. Registered unconditionally, since none of them is an
	 * admin request.
	 */

	/**
	 * Hooked on rest_attachment_query.
	 *
	 * POST: the wp/v2/media collection holds no imported attachment the caller
	 * may not browse. Unchanged for a viewer who browses every account.
	 *
	 * @param array $args WP_Query arguments for the collection.
	 * @return array
	 */
	public static function filter_rest_query( $args ): array {
		$args   = (array) $args;
		$clause = self::rest_scope_clause( MediaVisibility::browsable_accounts() );
		if ( $clause ) {
			$args['meta_query'] = array_merge( (array) ( $args['meta_query'] ?? [] ), [ $clause ] ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the marker lives in post meta and no other query expresses "not imported, or imported for an account this viewer may browse".
		}
		return $args;
	}

	/**
	 * PRE:  $scope is MediaVisibility::browsable_accounts(): null for every
	 *       account, [] for none, else the permitted usernames.
	 * POST: one meta_query clause matching every attachment that is not
	 *       imported, plus the imported ones in $scope. [] when $scope is null.
	 *
	 * @param array<int,string>|null $scope
	 * @return array<int|string,mixed>
	 */
	public static function rest_scope_clause( ?array $scope ): array {
		if ( $scope === null ) {
			return [];
		}
		$not_imported = [ 'key' => '_nostalgie', 'compare' => 'NOT EXISTS' ];
		if ( $scope === [] ) {
			return $not_imported;
		}
		return [
			'relation' => 'OR',
			$not_imported,
			[ 'key' => MediaVisibility::META_ACCOUNT, 'value' => array_values( $scope ), 'compare' => 'IN' ],
		];
	}

	/**
	 * Hooked on rest_request_before_callbacks, which also runs for the internal
	 * requests behind `_embed`.
	 *
	 * POST: a wp/v2/media request addressing one imported attachment the caller
	 * may not browse answers the 404 core gives an id that does not exist, so
	 * the two cannot be told apart. Every other request passes through.
	 *
	 * @param mixed            $response Result so far, passed through untouched.
	 * @param array            $handler  Unused.
	 * @param \WP_REST_Request $request
	 * @return mixed
	 */
	public static function filter_rest_item( $response, $handler, $request ) {
		$aid = self::rest_media_id( (string) $request->get_route() );
		if ( $aid > 0 && static::withheld( $aid ) ) {
			// phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- core's own string in core's domain, so the refusal reads the same as core's in every locale.
			return new \WP_Error( 'rest_post_invalid_id', __( 'Invalid post ID.' ), [ 'status' => 404 ] );
		}
		return $response;
	}

	/** POST: the attachment id a wp/v2/media item route (or a sub-route of one) addresses, else 0. */
	public static function rest_media_id( string $route ): int {
		return preg_match( '#^/wp/v2/media/(\d+)(?:/|$)#', $route, $m ) ? (int) $m[1] : 0;
	}

	/**
	 * Hooked on template_redirect ahead of redirect_canonical, which would
	 * otherwise answer a disabled attachment page by redirecting to the raw
	 * file URL.
	 *
	 * POST: the attachment page of an imported file the visitor may not browse
	 * is a plain 404, with no redirect. redirect_canonical is unhooked for this
	 * request: it answers a 404 on `?attachment_id=N` by redirecting to the
	 * attachment's permalink, whose slug spells the account and the fbid.
	 */
	public static function guard_attachment_page(): void {
		if ( ! is_attachment() || ! static::withheld( (int) get_queried_object_id() ) ) {
			return;
		}
		global $wp_query;
		$wp_query->set_404();
		status_header( 404 );
		nocache_headers();
		remove_action( 'template_redirect', 'redirect_canonical' );
	}

	/**
	 * Hooked on oembed_response_data.
	 *
	 * POST: false, which core turns into a 404, for an imported attachment the
	 * caller may not browse.
	 *
	 * @param mixed    $data
	 * @param \WP_Post $post
	 * @return mixed
	 */
	public static function filter_oembed( $data, $post ) {
		return static::withheld( (int) ( $post->ID ?? 0 ) ) ? false : $data;
	}

	/** POST: true for imported media the current viewer may not browse. */
	protected static function withheld( int $aid ): bool {
		return $aid > 0 && static::is_nostalgie_media( $aid ) && ! MediaVisibility::may_view_attachment( $aid );
	}

	/** True for an attachment carrying the _nostalgie import marker. */
	protected static function is_nostalgie_media( int $aid ): bool {
		return get_post_type( $aid ) === 'attachment'
			&& (bool) get_post_meta( $aid, '_nostalgie', true );
	}
}
