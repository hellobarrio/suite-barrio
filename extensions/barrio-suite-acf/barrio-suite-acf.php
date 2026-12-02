<?php
/**
 * Plugin Name:       Barrio Suite ACF
 * Description:       The fields of Advanced Custom Fields in the columns of the admin lists of Barrio Suite, to sort and filter.
 * Version:           0.1.1
 * Requires at least: 6.9
 * Requires PHP:      8.2
 * Author:            Hellobarrio
 * License:           GPL-2.0-or-later
 * Text Domain:       barrio-suite-acf
 * Requires Plugins:  barrio-suite
 */

// I campi di ACF nei moduli di Barrio Suite, un file per modulo. ACF si controlla quando il modulo parte, perché
// Requires Plugins non sa dire "ACF o ACF PRO", che hanno slug diversi.

defined( 'ABSPATH' ) || exit;

require __DIR__ . '/columns.php';
add_action(
	'barrio_columns_loaded',
	static function (): void {
		if ( function_exists( 'acf_get_field_groups' ) ) {
			barrio_acf_columns_boot();
		}
	}
);
