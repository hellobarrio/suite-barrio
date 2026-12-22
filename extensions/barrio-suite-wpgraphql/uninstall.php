<?php
// Eliminando l'estensione da Plugin: le sue opzioni e i suoi eventi in ogni sito.

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/barrio-suite-wpgraphql.php';
barrio_wpgraphql_uninstall();
