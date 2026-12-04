<?php

use BarrioSuite\Database\Db;

defined( 'ABSPATH' ) || exit;

// Le conversazioni della chat, ognuna di chi l'ha scritta (docs/database.md). contents: la conversazione per Gemini;
// messages: ciò che la pagina mostra. Senza FK verso gli utenti, come il registro: deleted_user le elimina.
return static function ( wpdb $wpdb ): void {
	$p       = $wpdb->prefix;
	$charset = $wpdb->get_charset_collate();

	Db::query(
		"CREATE TABLE IF NOT EXISTS {$p}barrio_agents_chats (
			id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id       BIGINT UNSIGNED NOT NULL,
			title         VARCHAR(100)    NOT NULL,
			contents      JSON            NOT NULL,
			messages      JSON            NOT NULL,
			created_at    DATETIME        NOT NULL,
			updated_at    DATETIME        NOT NULL,
			PRIMARY KEY (id),
			KEY user_updated (user_id, updated_at),
			CONSTRAINT {$p}bac_user_chk CHECK (user_id > 0),
			CONSTRAINT {$p}bac_title_chk CHECK (CHAR_LENGTH(TRIM(title)) > 0),
			CONSTRAINT {$p}bac_contents_chk CHECK (JSON_TYPE(contents) = 'ARRAY' AND JSON_LENGTH(contents) > 0),
			CONSTRAINT {$p}bac_messages_chk CHECK (JSON_TYPE(messages) = 'ARRAY' AND JSON_LENGTH(messages) > 0),
			CONSTRAINT {$p}bac_updated_chk CHECK (updated_at >= created_at)
		) ENGINE=InnoDB {$charset}"
	);
};
