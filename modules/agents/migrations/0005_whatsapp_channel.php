<?php

use BarrioSuite\Database\Db;

defined( 'ABSPATH' ) || exit;

// Il canale whatsapp, la chat da WhatsApp: il CHECK si rifà e la colonna si allarga. Ripeterla non cambia niente.
return static function ( wpdb $wpdb ): void {
	Db::recheck( 'agents_log', [ 'bal_channel_chk' => "channel IN ('mcp', 'chat', 'whatsapp')" ] );
	Db::query( "ALTER TABLE {$wpdb->prefix}barrio_agents_log MODIFY channel VARCHAR(8) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL" );
};
