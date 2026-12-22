<?php

use BarrioSuite\Database\Db;

defined( 'ABSPATH' ) || exit;

// Il canale di ogni chiamata (Channel): un client MCP, come Claude Code, o la chat. Il default serve solo alle righe
// che ci sono già, che prendono mcp: poi lo scrive sempre il registro. MySQL non ha ADD COLUMN IF NOT EXISTS.
return static function ( wpdb $wpdb ): void {
	$p      = $wpdb->prefix;
	$bin    = 'CHARACTER SET utf8mb4 COLLATE utf8mb4_bin';
	$exists = Db::var( (string) $wpdb->prepare( "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'channel'", "{$p}barrio_agents_log" ) );
	if ( '1' !== $exists ) {
		Db::query(
			"ALTER TABLE {$p}barrio_agents_log
				ADD COLUMN channel VARCHAR(4) {$bin} NOT NULL DEFAULT 'mcp' AFTER user_id,
				ADD CONSTRAINT {$p}bal_channel_chk CHECK (channel IN ('mcp', 'chat'))"
		);
	}
	// Anche se la colonna c'è già: un'interruzione tra le due istruzioni lascerebbe il default.
	Db::query( "ALTER TABLE {$p}barrio_agents_log ALTER COLUMN channel DROP DEFAULT" );
};
