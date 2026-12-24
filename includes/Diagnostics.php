<?php
namespace Nostalgie;

class Diagnostics {

	public static function render(): void {
		$sections = [ __( 'Nostalgie', 'nostalgie' ) => self::nostalgie_status() ];


		$sections += [
			// Base core, both editions.
			__( 'Media placement', 'nostalgie' )  => self::placement_status(),
			__( 'AI abilities', 'nostalgie' )     => self::abilities_status(),
			__( 'Server', 'nostalgie' )           => self::server_info(),
			__( 'PHP', 'nostalgie' )              => self::php_info(),
			__( 'PHP limits', 'nostalgie' )       => self::php_limits(),
			__( 'Video thumbnails', 'nostalgie' ) => self::video_thumbnails_status(),
			__( 'Storage', 'nostalgie' )          => self::storage_info(),
			__( 'Content', 'nostalgie' )          => self::content_stats(),
		];

		echo '<div class="nostalgie-diagnostics">';
		foreach ( $sections as $title => $rows ) {
			self::render_section( $title, $rows );
		}
		echo '</div>';
	}

	private static function render_section( string $title, array $rows ): void {
		echo '<h3>' . esc_html( $title ) . '</h3>';
		echo '<table class="widefat striped nostalgie-diag-table"><tbody>';
		foreach ( $rows as $label => $row ) {
			$value = is_array( $row ) ? ( $row['value'] ?? '' ) : (string) $row;
			$sev   = is_array( $row ) ? ( $row['sev'] ?? '' ) : '';
			$note  = is_array( $row ) ? ( $row['note'] ?? '' ) : '';
			// Optional [ 'slug', 'short', 'long' ]; renders an (i) icon via
			// Admin::info_note() when a row needs more context than its value gives.
			$help = is_array( $row ) ? ( $row['help'] ?? null ) : null;
			echo '<tr>';
			echo '<th scope="row">' . esc_html( $label );
			if ( $help ) {
				echo ' ' . wp_kses_post( Admin::info_note( $help['slug'], $help['long'], $help['short'] ?? '' ) );
			}
			echo '</th>';
			echo '<td class="nostalgie-diag-value' . ( $sev ? ' is-' . esc_attr( $sev ) : '' ) . '">';
			echo esc_html( $value );
			if ( $note !== '' ) {
				echo ' <span class="nostalgie-diag-note">' . esc_html( $note ) . '</span>';
			}
			// Optional text to copy verbatim, such as a server config block.
			$code = is_array( $row ) ? ( $row['code'] ?? '' ) : '';
			if ( $code !== '' ) {
				echo '<pre class="nostalgie-diag-code"><code>' . esc_html( $code ) . '</code></pre>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	// -------------------------------------------------------------------------
	// Sections
	// -------------------------------------------------------------------------

	private static function nostalgie_status(): array {
		global $wpdb;
		$schema_ok = (bool) $wpdb->get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			'SHOW TABLES LIKE %s',
			$wpdb->prefix . 'nostalgie_accounts'
		) );

		$rows = [
			__( 'Plugin version', 'nostalgie' ) => NOSTALGIE_VERSION,
			// The only row here with no duplicate among the sections below.
			__( 'Edition', 'nostalgie' )        =>
				__( 'base', 'nostalgie' ),
			__( 'Schema applied', 'nostalgie' ) => $schema_ok
				? [ 'value' => __( 'yes', 'nostalgie' ), 'sev' => 'ok' ]
				: [ 'value' => __( 'no', 'nostalgie' ), 'sev' => 'error', 'note' => __( '(run `wp nostalgie schema`)', 'nostalgie' ) ],
		];


		return $rows;
	}



	private static function server_info(): array {
		global $wpdb;

		// render_section() escapes every 'value' with esc_html() at output, the
		// standard escape-late pattern for a read-only display value.
		$sw       = isset( $_SERVER['SERVER_SOFTWARE'] )
			? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) )
			: 'unknown';
		$proto    = isset( $_SERVER['SERVER_PROTOCOL'] )
			? sanitize_text_field( wp_unslash( $_SERVER['SERVER_PROTOCOL'] ) )
			: 'unknown';
		$db_ver   = method_exists( $wpdb, 'db_server_info' ) ? $wpdb->db_server_info() : 'unknown';
		$ext_cache = wp_using_ext_object_cache();

		return [
			__( 'Server software', 'nostalgie' ) => $sw,
			'HTTPS'                                => is_ssl()
				? [ 'value' => __( 'on', 'nostalgie' ), 'sev' => 'ok' ]
				: [ 'value' => __( 'off', 'nostalgie' ), 'sev' => 'warn' ],
			__( 'HTTP protocol', 'nostalgie' )      => $proto,
			__( 'WordPress version', 'nostalgie' )  => get_bloginfo( 'version' ),
			__( 'Database version', 'nostalgie' )   => $db_ver,
			__( 'External object cache', 'nostalgie' ) => $ext_cache
				? [ 'value' => __( 'in use', 'nostalgie' ), 'sev' => 'ok' ]
				: [ 'value' => __( 'not configured', 'nostalgie' ), 'sev' => 'info' ],
		];
	}

	private static function php_info(): array {
		$rows = [
			__( 'PHP version', 'nostalgie' ) => PHP_VERSION,
			'SAPI'                            => php_sapi_name(),
		];

		if ( function_exists( 'opcache_get_status' ) ) {
			$status = @opcache_get_status( false );
			if ( is_array( $status ) && ! empty( $status['opcache_enabled'] ) ) {
				$jit = ! empty( $status['jit']['enabled'] );
				$rows['OPcache'] = [
					'value' => $jit ? __( 'enabled (JIT on)', 'nostalgie' ) : __( 'enabled', 'nostalgie' ),
					'sev'   => 'ok',
				];
			} else {
				$rows['OPcache'] = [ 'value' => __( 'disabled', 'nostalgie' ), 'sev' => 'warn' ];
			}
		} else {
			$rows['OPcache'] = [ 'value' => __( 'unavailable', 'nostalgie' ), 'sev' => 'info' ];
		}

		$relevant = [ 'gd', 'imagick', 'zip', 'exif', 'curl', 'fileinfo', 'mysqli', 'mbstring' ];
		$present  = array_filter( $relevant, 'extension_loaded' );
		$missing  = array_values( array_diff( $relevant, $present ) );

		$rows[ __( 'Extensions', 'nostalgie' ) ] = $missing
			? [
				'value' => implode( ', ', $present ),
				'sev'   => 'warn',
				/* translators: %s: comma-separated list of missing PHP extensions */
				'note'  => sprintf( __( 'missing: %s', 'nostalgie' ), implode( ', ', $missing ) ),
			]
			: [ 'value' => implode( ', ', $present ), 'sev' => 'ok' ];

		$rows[ __( 'Image editor', 'nostalgie' ) ]      = self::image_editor_row();
		$rows[ __( 'Progressive JPEG', 'nostalgie' ) ] = self::progressive_row();

		return $rows;
	}

	/** Reports ProgressiveJpeg::mode(); nothing here is configurable. */
	private static function progressive_row(): array {
		switch ( ProgressiveJpeg::mode() ) {
			case ProgressiveJpeg::MODE_FILTER:
				return [ 'value' => __( 'yes, written on generation', 'nostalgie' ), 'sev' => 'ok' ];
			case ProgressiveJpeg::MODE_CONVERT:
				return [
					'value' => __( 'yes, converted after generation', 'nostalgie' ),
					'sev'   => 'ok',
					'note'  => sprintf(
						/* translators: %s: WordPress version number */
						__( 'WordPress %s writes them directly, without the extra re-encode this host needs', 'nostalgie' ),
						ProgressiveJpeg::FILTER_SINCE
					),
				];
			default:
				return [
					'value' => __( 'no', 'nostalgie' ),
					'sev'   => 'info',
					'note'  => sprintf(
						/* translators: %s: WordPress version number */
						__( 'needs WordPress %s or the Imagick extension. Photos still import, but the app loads each one in a single step instead of sharpening as it arrives', 'nostalgie' ),
						ProgressiveJpeg::FILTER_SINCE
					),
				];
		}
	}

	/**
	 * Only Imagick can rebuild thumbnails via "Regenerate all thumbnails"; GD
	 * writes progressive JPEGs too, so that is not one of the differences.
	 */
	private static function image_editor_row(): array {
		if ( extension_loaded( 'imagick' ) && class_exists( '\Imagick' ) ) {
			$ver = '';
			if ( method_exists( '\Imagick', 'getVersion' ) ) {
				$v = \Imagick::getVersion();
				if ( ! empty( $v['versionString'] ) && preg_match( '/ImageMagick [\d.\-]+/', $v['versionString'], $m ) ) {
					$ver = ' (' . $m[0] . ')';
				}
			}
			return [ 'value' => 'Imagick' . $ver, 'sev' => 'ok' ];
		}
		if ( extension_loaded( 'gd' ) ) {
			return [
				'value' => 'GD',
				'sev'   => 'info',
				'note'  => __( 'install Imagick for better quality, more formats, and "Regenerate all thumbnails"', 'nostalgie' ),
			];
		}
		return [
			'value' => __( 'none', 'nostalgie' ),
			'sev'   => 'warn',
			'note'  => __( 'no GD or Imagick, so image thumbnails cannot be generated', 'nostalgie' ),
		];
	}


	/**
	 * A registration failure here is silent (wp_register_ability() just returns
	 * null), so this asks the registry directly rather than trusting the call.
	 */
	/** POST: one warning row per page in Shortcode's placement log, or one ok row when it is empty. */
	private static function placement_status(): array {
		$help = [
			'slug'  => 'media-placement',
			'short' => __( 'Where does the shortcode work?', 'nostalgie' ),
			'long'  => __( 'Visitors see Nostalgie media placed in a published post or page, a template, or a widget. A shortcode that another plugin or a theme prints elsewhere, such as a product short description, a page-builder header or a custom field, shows only to people who may browse the account. Pages where that happened are listed here. Use the Nostalgie block, or move the shortcode into the page content.', 'nostalgie' ),
		];
		$log  = Shortcode::unplaced_renders();
		if ( ! $log ) {
			return [
				__( 'Shortcodes outside content', 'nostalgie' ) => [
					'value' => __( 'none seen', 'nostalgie' ),
					'sev'   => 'ok',
					'help'  => $help,
				],
			];
		}

		$rows = [];
		foreach ( $log as $i => $entry ) {
			$label          = isset( $rows[ $entry['path'] ] ) ? $entry['path'] . ' (' . $entry['where'] . ')' : $entry['path'];
			$rows[ $label ] = [
				'value' => $entry['where'] === 'template'
					? __( 'hidden from visitors (printed by a template or theme code)', 'nostalgie' )
					/* translators: %s: the WordPress filter the shortcode ran under, such as woocommerce_short_description */
					: sprintf( __( 'hidden from visitors (printed through %s)', 'nostalgie' ), $entry['where'] ),
				'sev'   => 'warn',
				/* translators: %s: date and time */
				'note'  => sprintf( __( 'last seen %s', 'nostalgie' ), wp_date( 'Y-m-d H:i', $entry['seen'] ) ),
			];
			if ( $i === 0 ) {
				$rows[ $label ]['help'] = $help;
			}
		}
		return $rows;
	}

	private static function abilities_status(): array {
		global $wp_version;

		// WP 6.9+. Absent is not an error, Abilities::register() no-ops and the
		// rest of the plugin is unaffected.
		if ( ! function_exists( 'wp_register_ability' ) || ! function_exists( 'wp_has_ability' ) ) {
			return [
				__( 'Abilities API', 'nostalgie' ) => [
					'value' => __( 'not available', 'nostalgie' ),
					'sev'   => 'info',
					'note'  => sprintf(
						/* translators: %s: the WordPress version running on this site */
						__( 'requires WordPress 6.9 or newer (running %s), everything else works normally', 'nostalgie' ),
						(string) $wp_version
					),
				],
			];
		}

		$rows = [
			__( 'Abilities API', 'nostalgie' ) => [
				/* translators: %s: the WordPress version running on this site */
				'value' => sprintf( __( 'available (WordPress %s)', 'nostalgie' ), (string) $wp_version ),
				'sev'   => 'ok',
			],
		];

		// Probe with wp_has_ability(), NOT wp_get_ability(): the getter calls
		// _doing_it_wrong() on a miss, so a diagnostics page reporting "not
		// registered" would itself emit a scary WordPress notice above the very
		// row explaining the problem. has_ability() answers the same question
		// silently.
		if ( ! wp_has_ability( Abilities::ABILITY_FIND_POST ) ) {
			$rows[ Abilities::ABILITY_FIND_POST ] = [
				'value' => __( 'not registered', 'nostalgie' ),
				'sev'   => 'warn',
				'note'  => __( 'the ability failed to register, so AI assistants and the MCP Adapter cannot look up posts', 'nostalgie' ),
			];
			return $rows;
		}

		$rows[ Abilities::ABILITY_FIND_POST ] = [
			'value' => __( 'registered', 'nostalgie' ),
			'sev'   => 'ok',
			'note'  => __( 'read-only, callers need the edit_posts capability', 'nostalgie' ),
		];

		// Safe to fetch now that has_ability() confirmed it exists, no notice.
		// show_in_rest is what makes it reachable over HTTP at all, and so what
		// the MCP Adapter and any external agent depend on.
		$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( Abilities::ABILITY_FIND_POST ) : null;
		$in_rest = (bool) ( $ability?->get_meta()['show_in_rest'] ?? false );

		$rows[ __( 'REST endpoint', 'nostalgie' ) ] = $in_rest
			? [
				'value' => '/wp-json/wp-abilities/v1/abilities/' . Abilities::ABILITY_FIND_POST . '/run',
				'sev'   => 'ok',
				'note'  => __( 'GET only (the ability is annotated read-only)', 'nostalgie' ),
			]
			: [
				'value' => __( 'not exposed', 'nostalgie' ),
				'sev'   => 'info',
				'note'  => __( 'the ability is registered but not published over REST, so external agents cannot reach it', 'nostalgie' ),
			];

		return $rows;
	}

	private static function video_thumbnails_status(): array {
		if ( ! VideoThumb::is_available() ) {
			$note = VideoThumb::exec_available()
				? __( 'not found, so video posters are disabled (optional: install ffmpeg or set NOSTALGIE_FFMPEG)', 'nostalgie' )
				: __( 'PHP exec() is disabled, so video posters are unavailable', 'nostalgie' );
			return [
				'ffmpeg' => [ 'value' => __( 'not available', 'nostalgie' ), 'sev' => 'info', 'note' => $note ],
			];
		}

		$version = VideoThumb::version();
		$rows    = [
			'ffmpeg' => [
				'value' => $version ? 'ffmpeg ' . $version : __( 'available', 'nostalgie' ),
				'sev'   => 'ok',
				'note'  => (string) VideoThumb::ffmpeg_bin(),
			],
		];

		// The codecs Instagram exports use; flag any the build can't decode.
		$relevant = [ 'h264', 'hevc', 'av1', 'vp9', 'vp8', 'mpeg4' ];
		$have     = VideoThumb::decoders();
		$present  = array_values( array_intersect( $relevant, $have ) );
		$missing  = array_values( array_diff( $relevant, $present ) );

		$rows[ __( 'Decoders', 'nostalgie' ) ] = $missing
			? [
				'value' => implode( ', ', $present ),
				'sev'   => 'warn',
				/* translators: %s: comma-separated list of missing ffmpeg decoders */
				'note'  => sprintf( __( 'missing: %s', 'nostalgie' ), implode( ', ', $missing ) ),
			]
			: [ 'value' => implode( ', ', $present ), 'sev' => 'ok' ];

		return $rows;
	}

	private static function php_limits(): array {
		$mem        = wp_convert_hr_to_bytes( ini_get( 'memory_limit' ) ?: '0' );
		$upload     = wp_convert_hr_to_bytes( ini_get( 'upload_max_filesize' ) ?: '0' );
		$post_max   = wp_convert_hr_to_bytes( ini_get( 'post_max_size' ) ?: '0' );
		$max_exec   = (int) ini_get( 'max_execution_time' );

		return [
			'memory_limit'        => self::limit_row( ini_get( 'memory_limit' ), $mem, 256 * MB_IN_BYTES ),
			'upload_max_filesize' => self::limit_row( ini_get( 'upload_max_filesize' ), $upload, 100 * MB_IN_BYTES ),
			'post_max_size'       => self::limit_row( ini_get( 'post_max_size' ), $post_max, 100 * MB_IN_BYTES ),
			'max_execution_time'  => $max_exec === 0
				? [ 'value' => __( 'unlimited', 'nostalgie' ), 'sev' => 'ok' ]
				/* translators: %d: max_execution_time in seconds */
				: [ 'value' => sprintf( __( '%ds', 'nostalgie' ), $max_exec ), 'sev' => $max_exec >= 300 ? 'ok' : 'warn' ],
		];
	}

	private static function limit_row( $raw, int $bytes, int $recommended ): array {
		return $bytes >= $recommended
			? [ 'value' => $raw, 'sev' => 'ok' ]
			/* translators: %s: recommended minimum size (e.g. "256 MB") */
			: [ 'value' => $raw, 'sev' => 'warn', 'note' => sprintf( __( 'recommended ≥ %s', 'nostalgie' ), size_format( $recommended ) ) ];
	}

	/** Reads deny-rule state off disk only; never issues an HTTP request. */
	private static function media_protection_row(): array {
		$status = MediaGuard::deny_rule_status();

		$help = [
			'slug'  => 'media-protection',
			'short' => __( 'What does this check?', 'nostalgie' ),
			'long'  => __( 'Imported media lives in uploads/nostalgie/, which a web server would otherwise hand to anyone with the URL. Nostalgie writes an .htaccess deny rule there, and this row reports whether that file is in place and still denying. It is read from disk only. Apache and LiteSpeed honour the file, but nginx does not read .htaccess at all and needs a location block added to the server config by hand, which cannot be verified from here. On nginx this row shows the block to paste.', 'nostalgie' ),
		];

		switch ( $status['state'] ) {
			case 'present':
				$row = [
					'value' => __( 'deny rule in place', 'nostalgie' ),
					'sev'   => 'ok',
					'note'  => __( '(uploads/nostalgie/.htaccess)', 'nostalgie' ),
				];
				break;
			case 'missing':
				$row = [
					'value' => __( 'deny rule missing', 'nostalgie' ),
					'sev'   => 'error',
					'note'  => __( 'imported media may be downloadable by anyone with the URL. It is rewritten on the next import, or reactivate the plugin to restore it now', 'nostalgie' ),
				];
				break;
			case 'modified':
				$row = [
					'value' => __( 'deny rule edited', 'nostalgie' ),
					'sev'   => 'warn',
					'note'  => __( 'uploads/nostalgie/.htaccess exists but no longer refuses access. Nostalgie never overwrites an edited file, so restore the deny by hand or delete the file and reimport', 'nostalgie' ),
				];
				break;
			default:
				// nginx. The replacement location block lives in server config,
				// which PHP cannot read, so this is the end of what is knowable.
				// The block itself is printed, built from this site's own uploads
				// path, because nothing else in the package hands it to the admin.
				$block = MediaGuard::nginx_deny_block( (string) ( wp_upload_dir()['baseurl'] ?? '' ) );
				$row   = [
					'value' => __( 'not enforceable by Nostalgie', 'nostalgie' ),
					'sev'   => 'warn',
					'note'  => '' !== $block
						? __( 'nginx does not read .htaccess, so imported media is public until this block is in the server config and nginx is reloaded. Whether it is in place cannot be checked from PHP', 'nostalgie' )
						: __( 'nginx does not read .htaccess, so imported media is public until a location block denying uploads/nostalgie/ is added to the server config. This cannot be checked from PHP', 'nostalgie' ),
					'code'  => $block,
				];
		}

		$row['help'] = $help;
		return $row;
	}

	private static function storage_info(): array {
		$uploads  = wp_upload_dir();
		$base     = $uploads['basedir'];
		$free     = @disk_free_space( $base );
		// wp_is_writable(): core's thin wrapper over is_writable() (with a Windows
		// fix). It does not initialize WP_Filesystem, so a passive page view never
		// triggers an FTP-credentials prompt.
		$writable = wp_is_writable( $base );

		return [
			__( 'Uploads directory', 'nostalgie' ) => $base,
			__( 'Media protection', 'nostalgie' )  => self::media_protection_row(),
			__( 'Writable', 'nostalgie' )          => $writable
				? [ 'value' => __( 'yes', 'nostalgie' ), 'sev' => 'ok' ]
				: [ 'value' => __( 'no', 'nostalgie' ), 'sev' => 'error', 'note' => __( '(imports will fail)', 'nostalgie' ) ],
			__( 'Free disk space', 'nostalgie' )   => is_numeric( $free )
				? [
					'value' => size_format( (int) $free ),
					'sev'   => $free > 5 * GB_IN_BYTES ? 'ok' : 'warn',
				]
				: __( 'unavailable', 'nostalgie' ),
		];
	}

	private static function content_stats(): array {
		global $wpdb;
		$p              = $wpdb->prefix;
		$accounts_table = $p . 'nostalgie_accounts';

		$count = static function ( string $table ) use ( $wpdb, $p ) {
			$table_name = $p . $table;
			$exists     = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			if ( ! $exists ) {
				return null;
			}
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
		};

		// The only record of which export generation each account came from;
		// the ZIP itself carries no version marker (see ExportFormat).
		$formats = [];
		if ( $count( 'nostalgie_accounts' ) ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT username, export_format FROM %i ORDER BY username', $accounts_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			foreach ( $rows as $a ) {
				$formats[ $a->username ] = (int) $a->export_format;
			}
		}

		$last_import_ts = $count( 'nostalgie_accounts' )
			? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(imported_at) FROM %i', $accounts_table ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom nostalgie table with no core API; values are bound via prepare(), and this admin/CLI/import query is intentionally uncached
			: 0;

		$rows = [];
		foreach ( $formats as $username => $generation ) {
			$rows[ sprintf( /* translators: %s: account username */ __( 'Archive format (@%s)', 'nostalgie' ), $username ) ] = [
				'value' => $generation ? ExportFormat::describe( $generation ) : __( 'unrecorded (imported before formats were tracked)', 'nostalgie' ),
				'sev'   => ExportFormat::is_newer_than_known( $generation ) ? 'error' : 'info',
				'note'  => ExportFormat::is_newer_than_known( $generation )
					? __( 'newer than this plugin build understands, so it may carry data that is not being imported', 'nostalgie' )
					: '',
			];
		}

		return $rows + [
			__( 'Accounts', 'nostalgie' )    => $count( 'nostalgie_accounts' ) ?? __( 'n/a', 'nostalgie' ),
			__( 'Posts', 'nostalgie' )       => $count( 'nostalgie_posts' ) ?? __( 'n/a', 'nostalgie' ),
			__( 'Post media', 'nostalgie' )  => $count( 'nostalgie_post_media' ) ?? __( 'n/a', 'nostalgie' ),
			__( 'Threads', 'nostalgie' )     => $count( 'nostalgie_threads' ) ?? __( 'n/a', 'nostalgie' ),
			__( 'Messages', 'nostalgie' )    => $count( 'nostalgie_messages' ) ?? __( 'n/a', 'nostalgie' ),
			__( 'Comments', 'nostalgie' )    => $count( 'nostalgie_comments' ) ?? __( 'n/a', 'nostalgie' ),
			__( 'Last import', 'nostalgie' ) => $last_import_ts
				? wp_date( 'Y-m-d H:i', $last_import_ts )
				: __( 'never', 'nostalgie' ),
		];
	}
}
