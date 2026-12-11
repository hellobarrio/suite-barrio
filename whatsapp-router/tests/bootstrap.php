<?php

// Solo l'instradatore, senza Barrio Suite. Del repository usa gli strumenti di test e la configurazione del database.

require dirname( __DIR__, 2 ) . '/vendor/autoload.php';
define( 'WP_TESTS_CONFIG_FILE_PATH', dirname( __DIR__, 2 ) . '/tests/wp-tests-config.php' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- letta da wp-phpunit.

$hb_whatsapp_tests_dir = (string) getenv( 'WP_PHPUNIT__DIR' );
require $hb_whatsapp_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function (): void {
		require dirname( __DIR__ ) . '/barrio-whatsapp-router.php';
	}
);

require $hb_whatsapp_tests_dir . '/includes/bootstrap.php';
