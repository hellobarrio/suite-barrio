<?php

// Carica WordPress con Barrio Suite e le sue estensioni (e WPGraphQL se WP_GRAPHQL è impostata, MCP Adapter se lo è
// WP_MCP, ACF se WP_ACF ne dà il file, come advanced-custom-fields/acf.php, Gutenberg e WooCommerce con WP_WOOCOMMERCE).

require dirname( __DIR__ ) . '/vendor/autoload.php'; // wp-phpunit imposta qui WP_PHPUNIT__DIR.

$barrio_tests_dir = (string) getenv( 'WP_PHPUNIT__DIR' );
require $barrio_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function (): void {
		if ( getenv( 'WP_GRAPHQL' ) ) {
			require WP_PLUGIN_DIR . '/wp-graphql/wp-graphql.php';
		}
		if ( getenv( 'WP_MCP' ) ) {
			require WP_PLUGIN_DIR . '/mcp-adapter/mcp-adapter.php';
		}
		if ( getenv( 'WP_ACF' ) ) {
			require WP_PLUGIN_DIR . '/' . getenv( 'WP_ACF' );
		}
		if ( getenv( 'WP_WOOCOMMERCE' ) ) {
			require WP_PLUGIN_DIR . '/gutenberg/gutenberg.php';
			require WP_PLUGIN_DIR . '/woocommerce/woocommerce.php';
			tests_add_filter( 'setup_theme', [ 'WC_Install', 'install' ] );
		}
		require dirname( __DIR__ ) . '/barrio-suite.php';
		// Inerti finché un test non simula i filtri di WPML (WpmlTest) o non le configura.
		require dirname( __DIR__ ) . '/extensions/barrio-suite-wpml/barrio-suite-wpml.php';
		require dirname( __DIR__ ) . '/extensions/barrio-suite-mailchimp/barrio-suite-mailchimp.php';
		require dirname( __DIR__ ) . '/extensions/barrio-suite-hubspot/barrio-suite-hubspot.php';
		require dirname( __DIR__ ) . '/extensions/barrio-suite-recaptcha/barrio-suite-recaptcha.php';
		require dirname( __DIR__ ) . '/extensions/barrio-suite-wpgraphql/barrio-suite-wpgraphql.php';
		require dirname( __DIR__ ) . '/extensions/barrio-suite-migration/barrio-suite-migration.php';
		require dirname( __DIR__ ) . '/extensions/barrio-suite-acf/barrio-suite-acf.php';
		require dirname( __DIR__ ) . '/extensions/barrio-suite-mcp/barrio-suite-mcp.php';
		require dirname( __DIR__ ) . '/extensions/barrio-suite-whatsapp/barrio-suite-whatsapp.php';
	}
);

require $barrio_tests_dir . '/includes/bootstrap.php';
