<?php

defined( 'ABSPATH' ) || exit;

// Scritto a mano: lo script del blocco non passa da una build.
return [
	'dependencies' => [ 'wp-block-editor', 'wp-blocks', 'wp-components', 'wp-element', 'wp-i18n' ],
	'version'      => BARRIO_SUITE_VERSION,
];
