<?php
/**
 * Hand-maintained asset manifest for the (non-built, non-minified) editor script.
 *
 * `register_block_type()` reads this alongside `block.json`'s `editorScript`
 * file:./index.js to learn the script's dependencies and cache-bust version,
 * the same way @wordpress/scripts would generate it, but we ship readable
 * source (no build step), so wordpress.org's "minified code must publish its
 * source" rule never applies. Keep `dependencies` in sync with the `window.wp.*`
 * namespaces index.js actually touches.
 */
return array(
	'dependencies' => array(
		'wp-blocks',
		'wp-element',
		'wp-block-editor',
		'wp-components',
		'wp-server-side-render',
		'wp-i18n',
	),
	'version'      => '1.1.0-1',
);
