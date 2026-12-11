<?php
// Eliminando l'estensione da Plugin: opzione e meta degli utenti di ogni sito, e i numeri scollegati nell'instradatore.

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/barrio-suite-whatsapp.php';
barrio_whatsapp_uninstall();
