<?php

use BarrioSuite\Database\Db;

defined( 'ABSPATH' ) || exit;

// Il canale whatsapp, la chat da WhatsApp: la colonna si allarga e il CHECK si rifà, in un'istruzione sola. MariaDB non
// ha DROP CHECK, MySQL prima della 8.0.19 non ha DROP CONSTRAINT.
return static function ( wpdb $wpdb ): void {
	$p     = $wpdb->prefix;
	$bin   = 'CHARACTER SET utf8mb4 COLLATE utf8mb4_bin';
	$width = Db::var( (string) $wpdb->prepare( "SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'channel'", "{$p}barrio_agents_log" ) );
	if ( '8' === $width ) {
		return;
	}
	$drop = str_contains( strtolower( (string) Db::var( 'SELECT VERSION()' ) ), 'mariadb' ) ? 'DROP CONSTRAINT' : 'DROP CHECK';

	Db::query(
		"ALTER TABLE {$p}barrio_agents_log
			{$drop} {$p}bal_channel_chk,
			MODIFY channel VARCHAR(8) {$bin} NOT NULL,
			ADD CONSTRAINT {$p}bal_channel_chk CHECK (channel IN ('mcp', 'chat', 'whatsapp'))"
	);
};
