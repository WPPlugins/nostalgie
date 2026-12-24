<?php
namespace Nostalgie;

/**
 * The single source of wording for both the admin Import dialog and the WP-CLI
 * confirmation, so the two can't drift. applies() is pure and WordPress-free;
 * describe() is the only WordPress-bound part (gettext).
 */
class ImportDisclosure {

	/** Display order: a server misconfiguration outranks anything the user chose. */
	public const KEYS = [
		'nginx',
		'messages',
		'visibility_base',
		'responsibility',
	];

	/** Notices rendered as a warning block rather than plain text. */
	public const WARNINGS = [
		'nginx',
		'messages',
		'responsibility',
	];

	/**
	 * $opts keys (all optional, default falsey):
	 *   archive          the full archive (stories, DMs, comments) will be imported
	 *   messages         include-messages checkbox / --include-messages
	 *   nginx            this server ignores the .htaccess deny rule
	 */
	public static function applies( string $key, array $opts ): bool {
		$archive = ! empty( $opts['archive'] );
		$stores  = $archive;

		switch ( $key ) {
			case 'nginx':
				return ! empty( $opts['nginx'] );
			case 'messages':
				return $stores && ! empty( $opts['messages'] );
			case 'visibility_base':
				return ! $archive;
			case 'responsibility':
				// Unconditional: every edition, every option set.
				return true;
		}

		return false;
	}

	/**
	 * $ctx supplies interpolated values (currently only `geocoder`). Every KEYS
	 * entry must have a case here — pinned by
	 * ImportDisclosureTest::test_every_key_has_a_description.
	 */
	public static function describe( string $key, array $ctx = [] ): array {
		switch ( $key ) {
			case 'nginx':
				return [
					'title' => __( 'nginx ignores the rule that keeps imported files private', 'nostalgie' ),
					'body'  => __( 'Nostalgie denies direct access to its uploads folder with an .htaccess file, which nginx does not read. Until the matching location block is in the nginx configuration, anyone who guesses a URL can read every file this import writes, private accounts included. The block to paste is on the Diagnostics tab, under Media protection.', 'nostalgie' ),
				];

			case 'messages':
				return [
					'title' => __( 'Direct messages are imported in full, including what others sent you', 'nostalgie' ),
					'body'  => __( 'Every message in the archived threads is stored: text, attached photos and videos, and everyone\'s names, much of it written by people who never agreed to it being copied. Threads are shown only to whichever logged-in user runs this import, never to other editors, administrators or visitors, and they sit in the database as plain text, reachable by anyone with direct database access. Leave this unticked to import everything else and store no messages.', 'nostalgie' ),
				];


			case 'visibility_base':
				return [
					'title' => __( 'Who can see this once it is imported', 'nostalgie' ),
					'body'  => __( 'Imported media is not published anywhere by itself. It becomes reachable only where you place the [nostalgie] shortcode or block, and placing it is what makes that media public.', 'nostalgie' ),
				];

			case 'responsibility':
				return [
					'title' => __( 'Securing this site, and everything imported into it, is your responsibility', 'nostalgie' ),
					'body'  => __( 'Keeping this server, its database, its backups and its administrator accounts secure is yours to do, as is deciding what you hold about the other people in this archive. Nostalgie is provided as is, with no warranty, and its authors are not liable for any loss, exposure or misuse of what it stores.', 'nostalgie' ),
				];
		}

		return [ 'title' => '', 'body' => '' ];
	}

	/** One import's notices, in KEYS order. Used by the CLI, which has the whole option set up front. */
	public static function notices( array $opts, array $ctx = [] ): array {
		$out = [];
		foreach ( self::KEYS as $key ) {
			if ( self::applies( $key, $opts ) ) {
				$out[] = self::notice( $key, $ctx );
			}
		}
		return $out;
	}

	/**
	 * Every notice the server-side context permits, in KEYS order (client-toggled
	 * keys forced true), so admin.js can reveal by checkbox state without ever
	 * surfacing a notice this build/config cannot produce.
	 */
	public static function all_notices( array $ctx = [] ): array {
		$opts = array_merge(
			$ctx,
			[ 'messages' => true ]
		);

		$out = [];
		foreach ( self::KEYS as $key ) {
			if ( self::applies( $key, $opts ) ) {
				$out[] = self::notice( $key, $ctx );
			}
		}
		return $out;
	}

	/** One described notice, with its display level resolved. */
	private static function notice( string $key, array $ctx ): array {
		return self::describe( $key, $ctx ) + [
			'key'     => $key,
			'warning' => in_array( $key, self::WARNINGS, true ),
		];
	}
}
