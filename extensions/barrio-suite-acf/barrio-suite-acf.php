<?php
/**
 * Plugin Name:       Barrio Suite ACF
 * Description:       The fields of Advanced Custom Fields in the columns of the admin lists of Barrio Suite, to sort and filter, in its AI agents, to read and fill in, with the content types, taxonomies and field groups of ACF, and in the knowledge of its chatbot.
 * Version:           1.0.0
 * Requires at least: 6.9
 * Requires PHP:      8.2
 * Author:            Hellobarrio
 * License:           GPL-2.0-or-later
 * Update URI:        https://github.com/hellobarrio/suite-barrio
 * Text Domain:       barrio-suite-acf
 * Domain Path:       /languages
 * Requires Plugins:  barrio-suite
 */

// I campi di ACF nei moduli di Barrio Suite, un file per modulo. ACF si controlla quando il modulo parte, perché
// Requires Plugins non sa dire "ACF o ACF PRO", che hanno slug diversi.

defined( 'ABSPATH' ) || exit;

load_plugin_textdomain( 'barrio-suite-acf', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );

// Con un Barrio Suite più vecchio di così l'estensione non si collega. Si guarda agli agganci e non quando si carica il
// file: Barrio Suite si carica dopo (ordine alfabetico).
const BARRIO_ACF_CORE = '1.0.0';

function barrio_acf_core(): bool {
	if ( defined( 'BARRIO_SUITE_VERSION' ) && version_compare( BARRIO_SUITE_VERSION, BARRIO_ACF_CORE, '>=' ) ) {
		return true;
	}
	add_action( 'admin_notices', 'barrio_acf_core_notice' );
	return false;
}

function barrio_acf_core_notice(): void {
	if ( current_user_can( 'manage_options' ) ) {
		/* translators: 1: name of the extension, 2: version number. */
		wp_admin_notice( esc_html( sprintf( __( '%1$s does nothing until Barrio Suite is updated: it needs version %2$s or later.', 'barrio-suite-acf' ), 'Barrio Suite ACF', BARRIO_ACF_CORE ) ), [ 'type' => 'error' ] );
	}
}

require __DIR__ . '/columns.php';
require __DIR__ . '/agents.php';
require __DIR__ . '/chatbot.php';
add_action(
	'barrio_columns_loaded',
	static function (): void {
		if ( barrio_acf_core() && function_exists( 'acf_get_field_groups' ) ) {
			barrio_acf_columns_boot();
		}
	}
);
add_action(
	'barrio_agents_loaded',
	static function (): void {
		// ACF 5.11, da cui i campi hanno uno schema per la REST.
		if ( barrio_acf_core() && function_exists( 'acf_get_field_rest_schema' ) ) {
			barrio_acf_agents_boot();
		}
	}
);
add_action(
	'barrio_chatbot_loaded',
	static function (): void {
		if ( barrio_acf_core() && function_exists( 'acf_get_field_groups' ) ) {
			barrio_acf_chatbot_boot();
		}
	}
);
