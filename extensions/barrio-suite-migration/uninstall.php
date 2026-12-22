<?php
// Eliminando l'estensione da Plugin: i moduli che teneva spenti si riaccendono, in ogni sito.

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/barrio-suite-migration.php';
barrio_migration_uninstall();
