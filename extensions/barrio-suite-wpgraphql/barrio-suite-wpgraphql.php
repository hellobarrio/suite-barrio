<?php
/**
 * Plugin Name:       Barrio Suite WPGraphQL
 * Description:       The Barrio Suite forms, SEO, popups, banners, opening hours, company details and chatbot in WPGraphQL, for headless frontends. Needs the WPGraphQL plugin.
 * Version:           1.0.0
 * Requires at least: 6.9
 * Requires PHP:      8.2
 * Author:            Hellobarrio
 * License:           GPL-2.0-or-later
 * Update URI:        https://github.com/hellobarrio/suite-barrio
 * Text Domain:       barrio-suite-wpgraphql
 * Domain Path:       /languages
 * Requires Plugins:  barrio-suite
 */

// L'unico codice che conosce WPGraphQL: lo schema hb* (docs/hooks.md), fotografato in
// tests/fixtures/wpgraphql-*.txt. Un file per modulo, con la sua funzione _boot(): si collega solo se il modulo è
// acceso (barrio_<modulo>_loaded) e se c'è WPGraphQL, che si carica dopo questo plugin e quindi si controlla qui, su
// init. Le descrizioni dello schema non si traducono: lo schema deve essere lo stesso in ogni lingua. frontend.php
// (impostazioni del frontend e revalidation) si collega sempre.

defined( 'ABSPATH' ) || exit;

load_plugin_textdomain( 'barrio-suite-wpgraphql', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );

// Con un Barrio Suite più vecchio di così l'estensione non si collega. Si guarda agli agganci e non quando si carica il
// file: Barrio Suite si carica dopo (ordine alfabetico).
const BARRIO_WPGRAPHQL_CORE = '1.0.0';

function barrio_wpgraphql_core(): bool {
	if ( defined( 'BARRIO_SUITE_VERSION' ) && version_compare( BARRIO_SUITE_VERSION, BARRIO_WPGRAPHQL_CORE, '>=' ) ) {
		return true;
	}
	add_action( 'admin_notices', 'barrio_wpgraphql_core_notice' );
	return false;
}

function barrio_wpgraphql_core_notice(): void {
	if ( current_user_can( 'manage_options' ) ) {
		/* translators: 1: name of the extension, 2: version number. */
		wp_admin_notice( esc_html( sprintf( __( '%1$s does nothing until Barrio Suite is updated: it needs version %2$s or later.', 'barrio-suite-wpgraphql' ), 'Barrio Suite WPGraphQL', BARRIO_WPGRAPHQL_CORE ) ), [ 'type' => 'error' ] );
	}
}

// Un campo dello schema: una stringa che può mancare, un tipo che c'è sempre, una lista che c'è sempre.

/** @return array{type: string, description: string} */
function barrio_wpgraphql_string( string $description = '' ): array {
	return [
		'type'        => 'String',
		'description' => $description,
	];
}

/** @return array{type: array<string, mixed>, description: string} */
function barrio_wpgraphql_required( mixed $type, string $description = '' ): array {
	return [
		'type'        => [ 'non_null' => $type ],
		'description' => $description,
	];
}

/** @return array{type: array<string, mixed>, description: string} */
function barrio_wpgraphql_list( string $type, string $description = '' ): array {
	return barrio_wpgraphql_required( [ 'list_of' => [ 'non_null' => $type ] ], $description );
}

require __DIR__ . '/frontend.php';
add_action(
	'plugins_loaded',
	static function (): void {
		if ( barrio_wpgraphql_core() ) {
			barrio_wpgraphql_frontend_boot();
		}
	},
	9
);

foreach ( [ 'forms', 'seo', 'popups', 'banners', 'hours', 'company', 'chatbot' ] as $barrio_module ) {
	require __DIR__ . "/{$barrio_module}.php";
	add_action(
		"barrio_{$barrio_module}_loaded",
		static function () use ( $barrio_module ): void {
			if ( barrio_wpgraphql_core() && function_exists( 'register_graphql_field' ) ) {
				( "barrio_wpgraphql_{$barrio_module}_boot" )();
			}
		}
	);
}
