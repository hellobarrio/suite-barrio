<?php
// Eliminando l'instradatore da Plugin: tabelle, opzioni, transient e cron di ogni sito.

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/barrio-whatsapp-router.php';
BarrioWhatsappRouter\Schema::uninstall();
