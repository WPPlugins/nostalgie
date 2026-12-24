<?php
/**
 * Plugin Name: Nostalgie
 * Plugin URI: https://nostalgie.io
 * Description: Import your Instagram data export into WordPress with posts, captions, dates and emoji intact, and every media file kept private on your own site.
 * Version: 1.4.14
 * Requires at least: 6.3
 * Requires PHP: 8.0
 * Author: Derek Muico
 * Author URI: https://route395.us
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: nostalgie
 */

defined( 'ABSPATH' ) || exit;

// Precondition for loading past this point: no sibling edition already loaded.
// Both editions declare the same Nostalgie\ classes/constants/functions, so a
// second load would fatally redeclare them. Plugins load alphabetically by
// folder, so the first one wins; bail with an admin notice instead of fataling.
if ( defined( 'NOSTALGIE_VERSION' ) ) {
	add_action( 'admin_notices', function () {
		// Name each copy by its own plugin file: both can share one
		// wp-content/plugins/ tree, so "the other edition" isn't actionable.
		$loaded = defined( 'NOSTALGIE_LOADED_FROM' ) ? NOSTALGIE_LOADED_FROM : '';
		$notice = $loaded
			? sprintf(
				/* translators: 1: plugin file already active, 2: plugin file that could not load */
				__( 'Nostalgie is already active from %1$s, so this copy (%2$s) did not load. Deactivate one of them. Both use the same database, so switching keeps your imported data.', 'nostalgie' ),
				$loaded,
				plugin_basename( __FILE__ )
			)
			: __( 'Only one edition of Nostalgie can be active at a time. Deactivate the other edition before activating this one.', 'nostalgie' );

		echo '<div class="notice notice-error"><p>' . esc_html( $notice ) . '</p></div>';
	} );
	return;
}

// Whichever folder sorts first alphabetically; read by the notice above if a
// sibling loads second.
define( 'NOSTALGIE_LOADED_FROM', plugin_basename( __FILE__ ) );

define( 'NOSTALGIE_VERSION', '1.4.14' );
define( 'NOSTALGIE_DIR', plugin_dir_path( __FILE__ ) );
define( 'NOSTALGIE_URL', plugin_dir_url( __FILE__ ) );
// Override in wp-config.php before activation; change requires `wp rewrite flush`.
if ( ! defined( 'NOSTALGIE_FRONT_PATH' ) ) {
	define( 'NOSTALGIE_FRONT_PATH', 'nostalgie' );
}

// The build sets NOSTALGIE_EDITION; a wp-config.php override still wins.
if ( ! defined( 'NOSTALGIE_EDITION' ) ) {
	define( 'NOSTALGIE_EDITION', 'base' );
}


// Base core: admin UI, importer, DB/schema, on-disk media protection — the
// entire base product.
require_once NOSTALGIE_DIR . 'includes/Cache.php';
require_once NOSTALGIE_DIR . 'includes/Features.php';
require_once NOSTALGIE_DIR . 'includes/ExportFormat.php';
require_once NOSTALGIE_DIR . 'includes/Schema.php';
require_once NOSTALGIE_DIR . 'includes/MediaGuard.php';
require_once NOSTALGIE_DIR . 'includes/MediaVisibility.php';
require_once NOSTALGIE_DIR . 'includes/ImportOptions.php';
require_once NOSTALGIE_DIR . 'includes/ImportDisclosure.php';
require_once NOSTALGIE_DIR . 'includes/Importer.php';
require_once NOSTALGIE_DIR . 'includes/Admin.php';
require_once NOSTALGIE_DIR . 'includes/MediaLibrary.php';
require_once NOSTALGIE_DIR . 'includes/Diagnostics.php';
require_once NOSTALGIE_DIR . 'includes/Shortcode.php';
require_once NOSTALGIE_DIR . 'includes/BlockPicker.php';
require_once NOSTALGIE_DIR . 'includes/CoreMedia.php';
require_once NOSTALGIE_DIR . 'includes/VideoThumb.php';
require_once NOSTALGIE_DIR . 'includes/ProgressiveJpeg.php';
require_once NOSTALGIE_DIR . 'includes/SearchRanker.php';
require_once NOSTALGIE_DIR . 'includes/PostSearch.php';
require_once NOSTALGIE_DIR . 'includes/Abilities.php';

// The wp-json media route and its Range/streaming core.
require_once NOSTALGIE_DIR . 'includes/StreamLite.php';
require_once NOSTALGIE_DIR . 'includes/MediaEndpoint.php';

register_activation_hook( __FILE__, function () {
	Nostalgie\Schema::create();
	// Both editions: base also imports private media onto disk.
	Nostalgie\MediaGuard::write_uploads_htaccess();
	flush_rewrite_rules();
	// Same stamp nostalgie_maybe_upgrade() checks, so the next request doesn't
	// redo this bootstrap (and its flush) on a freshly activated install.
	update_option( 'nostalgie_installed', NOSTALGIE_VERSION . ':' . NOSTALGIE_EDITION );
} );

/**
 * Precondition: runs on every `init` (priority 99). Postcondition: if the
 * stored `nostalgie_installed` stamp (version:edition) doesn't match the
 * running build, re-runs the activation bootstrap (schema, uploads-deny rule,
 * rewrite flush) and updates the stamp — covers a file-swap upgrade,
 * which never fires register_activation_hook. Idempotent: the stamp is written
 * either way, so the flush can't repeat next request.
 */
function nostalgie_maybe_upgrade(): void {
	$stamp  = NOSTALGIE_VERSION . ':' . NOSTALGIE_EDITION;
	$option = 'nostalgie_installed';

	if ( get_option( $option ) === $stamp ) {
		return;
	}

	// No-op unless the stored schema version trails the code.
	Nostalgie\Schema::ensure_current();
	// No-op once the legacy site-wide options are gone.
	Nostalgie\Features::migrate_site_defaults( Nostalgie\Schema::account_usernames() );
	// Leaves an edited file alone, and self-heals a deploy that wiped the dir.
	Nostalgie\MediaGuard::write_uploads_htaccess();
	flush_rewrite_rules();

	update_option( $option, $stamp );
}
add_action( 'init', 'nostalgie_maybe_upgrade', 99 );


// Base admin + import wiring. Registered only in admin context: admin screens
// and admin-ajax are both is_admin(), and no front-end request dispatches a
// wp_ajax_ action or renders an admin screen, so a public pageview carries none
// of it. is_admin() decides only WHETHER TO REGISTER. Each handler still gates
// itself on a nonce plus a capability, which is the actual authorization.
if ( is_admin() ) {
	add_action( 'admin_menu', [ 'Nostalgie\Admin', 'add_menu' ] );
	// "Settings" link on the Plugins screen row; keyed on plugin_basename(__FILE__)
	// so it attaches under whichever folder this edition installs in.
	add_filter(
		'plugin_action_links_' . plugin_basename( __FILE__ ),
		[ 'Nostalgie\Admin', 'filter_action_links' ]
	);
	add_action( 'admin_enqueue_scripts', [ 'Nostalgie\Admin', 'enqueue_assets' ] );
	add_action( 'admin_enqueue_scripts', [ 'Nostalgie\MediaLibrary', 'enqueue_media_assets' ] );
	add_action( 'wp_ajax_nostalgie_import', [ 'Nostalgie\Importer', 'handle_ajax' ] );
	add_action( 'wp_ajax_nostalgie_upload_chunk', [ 'Nostalgie\Importer', 'handle_upload_chunk' ] );
	add_action( 'wp_ajax_nostalgie_upload_probe', [ 'Nostalgie\Importer', 'handle_upload_probe' ] );
	add_action( 'wp_ajax_nostalgie_delete_upload', [ 'Nostalgie\Importer', 'handle_delete_upload' ] );
	add_action( 'wp_ajax_nostalgie_browse', [ 'Nostalgie\Importer', 'handle_browse' ] );
	add_action( 'wp_ajax_nostalgie_generate_thumbnails', [ 'Nostalgie\Admin', 'generate_thumbnails' ] );
	// Every edition; over admin-ajax (Schema::clear_account) so it needs no REST route.
	add_action( 'wp_ajax_nostalgie_delete_account', [ 'Nostalgie\Admin', 'delete_account' ] );
	// Every edition (governs the Media Library + block picker); over admin-ajax.
	add_action( 'wp_ajax_nostalgie_save_media_visibility', [ 'Nostalgie\Admin', 'save_media_visibility' ] );

	// A raw uploads <img> 403s under MediaGuard's deny rule, so previews route
	// through the gated endpoint instead. Front-end/REST already use signed URLs
	// and must not be touched here.
	add_filter( 'wp_get_attachment_image_src', [ 'Nostalgie\MediaLibrary', 'filter_image_src' ], 10, 3 );
	// The Media Library grid + attachment modal render client-side from this JSON,
	// which the src filter above can't reach. Surface a video's ffmpeg poster there
	// (display fields only, never the .mp4 url that gets inserted into content).
	add_filter( 'wp_prepare_attachment_for_js', [ 'Nostalgie\MediaLibrary', 'filter_prepare_for_js' ], 10, 3 );
	// The classic Edit Media screen previews video via a raw wp_get_attachment_url()
	// src (edit-form-image-editor.php), a path neither filter above can reach.
	add_filter( 'wp_video_shortcode_override', [ 'Nostalgie\MediaLibrary', 'filter_video_shortcode' ], 10, 4 );

	// Imported media is withheld from every attachment query in wp-admin unless
	// it is asked for by name, keyed on the _nostalgie marker. Inserting it into
	// content freezes a raw uploads URL that MediaGuard denies, so a picker must
	// not offer it; the Media Library is where it IS asked for, through an
	// "Nostalgie" entry in the grid's type dropdown (assets/media-filter.js) and
	// a <select> of its own in the list view.
	add_action( 'restrict_manage_posts', [ 'Nostalgie\MediaLibrary', 'media_filter_dropdown' ] );
	add_action( 'pre_get_posts', [ 'Nostalgie\MediaLibrary', 'filter_list_query' ] );
	add_filter( 'ajax_query_attachments_args', [ 'Nostalgie\MediaLibrary', 'filter_grid_query' ] );

	// Hide the (dead) attachment permalink for nostalgie media: the Edit Media
	// "Permalink:" row and the list "View" action. The attachment-details modal's
	// link is dropped via the blanked data.link in filter_prepare_for_js above.
	add_filter( 'get_sample_permalink_html', [ 'Nostalgie\MediaLibrary', 'filter_sample_permalink_html' ], 10, 2 );
	add_filter( 'media_row_actions', [ 'Nostalgie\MediaLibrary', 'filter_media_row_actions' ], 10, 2 );

	// Offer the published post URL in the attachment details, replacing the raw
	// file URL that media-modal.js hides. attachment_fields_to_edit is the
	// documented way to add a field there, so this needs no JS.
	add_filter( 'attachment_fields_to_edit', [ 'Nostalgie\MediaLibrary', 'filter_attachment_fields' ], 10, 2 );

	// Copy to Media Library button: duplicate an imported item as ordinary,
	// ungated library media. Logged-in only (no nopriv), re-checks nonce + cap.
	add_action( 'wp_ajax_nostalgie_copy_to_library', [ 'Nostalgie\MediaLibrary', 'ajax_copy_to_library' ] );
}

// Both editions; the [nostalgie] shortcode/block emit an edition-aware media URL.
// Embedding the shortcode is the admin's implicit grant for that media.
add_action( 'init', [ 'Nostalgie\Shortcode', 'register' ] );
add_action( 'init', [ 'Nostalgie\Shortcode', 'register_block' ] );
// Block picker: admin/editor context only, so registered under is_admin() with
// the rest of the admin wiring. handle_ajax gates itself on a nonce + capability.
if ( is_admin() ) {
	add_action( 'wp_ajax_' . Nostalgie\BlockPicker::ACTION, [ 'Nostalgie\BlockPicker', 'handle_ajax' ] );
	add_action( 'enqueue_block_editor_assets', [ 'Nostalgie\BlockPicker', 'localize' ] );
}

// Re-gates raw uploads URLs frozen into a CORE block's content (media picked
// from the Media Library before MediaLibrary's query filter excluded it) at
// render time, so an already-published page keeps working instead of 403ing.
Nostalgie\CoreMedia::register();

// Denies edit_post on any attachment carrying the _nostalgie marker (the single
// check the image editor, attachment fields, and wp/v2/media write routes hang
// off). Not inside is_admin(): the REST routes aren't an admin request. Delete
// is deliberately left ungated.
add_filter( 'map_meta_cap', [ 'Nostalgie\MediaGuard', 'filter_meta_caps' ], 10, 4 );

// Imported attachments are stored private, so no logged-out core surface reads
// them even with this plugin off. While it runs, these two hand `read_post` and
// the attachment queries back to the media tier.
add_filter( 'map_meta_cap', [ 'Nostalgie\MediaGuard', 'filter_read_caps' ], 10, 4 );
add_filter( 'posts_where', [ 'Nostalgie\MediaGuard', 'filter_private_where' ], 10, 2 );

// Core treats an unattached attachment as published, so wp/v2/media, the
// attachment page and core oEmbed would each describe imported media to a
// logged-out visitor. These hold all three to MediaVisibility's browse rule.
// template_redirect runs at 1, ahead of redirect_canonical.
add_filter( 'rest_attachment_query', [ 'Nostalgie\MediaGuard', 'filter_rest_query' ] );
add_filter( 'rest_request_before_callbacks', [ 'Nostalgie\MediaGuard', 'filter_rest_item' ], 10, 3 );
add_action( 'template_redirect', [ 'Nostalgie\MediaGuard', 'guard_attachment_page' ], 1 );
add_filter( 'oembed_response_data', [ 'Nostalgie\MediaGuard', 'filter_oembed' ], 10, 2 );

// Abilities API (WP 6.9+): both methods no-op when it's absent, so these hooks
// are safe to add unconditionally on older WordPress. TWO hooks, not one: the
// API inits categories and abilities on separate hooks and rejects registration
// from the wrong one (a category on `wp_abilities_api_init` fails silently, and
// any ability naming it is then refused too).
add_action( 'wp_abilities_api_categories_init', [ 'Nostalgie\Abilities', 'register_categories' ] );
add_action( 'wp_abilities_api_init', [ 'Nostalgie\Abilities', 'register' ] );

// Prunes post_media / message_photos rows left behind when WP removes an
// attachment + files but not our pointer rows. Both editions.
add_action( 'delete_attachment', [ 'Nostalgie\Schema', 'on_attachment_deleted' ] );

// The wp-json media route: nonce-gated media serving with Range.
add_action( 'rest_api_init', [ 'Nostalgie\MediaEndpoint', 'register' ] );

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once NOSTALGIE_DIR . 'includes/CLI.php';
	// The only command namespace. Do NOT add an alias under the former product
	// name: a command an administrator types is a naming surface, and the name
	// it carried before the rename is a prohibited trademark derivative.
	\WP_CLI::add_command( 'nostalgie', 'Nostalgie\CLI' );
}
