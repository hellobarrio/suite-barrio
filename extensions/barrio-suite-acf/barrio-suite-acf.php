<?php
/**
 * Plugin Name:       Barrio Suite ACF
 * Description:       The fields of Advanced Custom Fields in the columns of the admin lists of Barrio Suite, to sort and filter, in its AI agents, to read and fill in, with the content types, taxonomies and field groups of ACF, and in the knowledge of its chatbot.
 * Version:           0.1.6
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

require __DIR__ . '/columns.php';
require __DIR__ . '/agents.php';
require __DIR__ . '/chatbot.php';
add_action(
	'barrio_columns_loaded',
	static function (): void {
		if ( function_exists( 'acf_get_field_groups' ) ) {
			barrio_acf_columns_boot();
		}
	}
);
add_action(
	'barrio_agents_loaded',
	static function (): void {
		if ( function_exists( 'acf_get_field_groups' ) ) {
			barrio_acf_agents_boot();
		}
	}
);
add_action(
	'barrio_chatbot_loaded',
	static function (): void {
		if ( function_exists( 'acf_get_field_groups' ) ) {
			barrio_acf_chatbot_boot();
		}
	}
);
