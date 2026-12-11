<?php

use BarrioSuite\Database\Db;

defined( 'ABSPATH' ) || exit;

// Il canale di ogni conversazione, la pagina (chat) o WhatsApp: ognuno elenca e apre solo le sue. Quelle che ci sono
// già restano della pagina. L'indice dell'elenco sostituisce user_updated. MySQL non ha ADD COLUMN IF NOT EXISTS.
return static function ( wpdb $wpdb ): void {
	$p      = $wpdb->prefix;
	$bin    = 'CHARACTER SET utf8mb4 COLLATE utf8mb4_bin';
	$exists = Db::var( (string) $wpdb->prepare( "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'channel'", "{$p}barrio_agents_chats" ) );
	if ( '1' === $exists ) {
		return;
	}

	Db::query(
		"ALTER TABLE {$p}barrio_agents_chats
			ADD COLUMN channel VARCHAR(8) {$bin} NOT NULL DEFAULT 'chat' AFTER user_id,
			DROP KEY user_updated,
			ADD KEY user_channel_updated (user_id, channel, updated_at),
			ADD CONSTRAINT {$p}bac_channel_chk CHECK (channel IN ('chat', 'whatsapp'))"
	);
};
