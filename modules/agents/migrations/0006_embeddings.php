<?php

use BarrioSuite\Agents\Embeddings;
use BarrioSuite\Database\Db;

defined( 'ABSPATH' ) || exit;

// I pezzi dei messaggi delle conversazioni con il loro embedding, per Cerca nelle conversazioni (docs/database.md):
// vanno via con la conversazione. Senza model ed embedding finché non si calcolano. Le conversazioni che ci sono già
// hanno i loro pezzi, con la data dell'ultimo messaggio: quella dei messaggi non c'è. Una volta sola, anche se si ripete.
return static function ( wpdb $wpdb ): void {
	$p       = $wpdb->prefix;
	$charset = $wpdb->get_charset_collate();
	$bin     = 'CHARACTER SET utf8mb4 COLLATE utf8mb4_bin';

	Db::query(
		"CREATE TABLE IF NOT EXISTS {$p}barrio_agents_embeddings (
			id            BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
			chat_id       BIGINT UNSIGNED   NOT NULL,
			message       INT UNSIGNED      NOT NULL,
			start         INT UNSIGNED      NOT NULL,
			length        SMALLINT UNSIGNED NOT NULL,
			model         VARCHAR(64)       {$bin} NULL,
			embedding     BLOB              NULL,
			created_at    DATETIME          NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY chunk (chat_id, message, start),
			KEY model (model),
			CONSTRAINT {$p}bae_chat_fk FOREIGN KEY (chat_id)
				REFERENCES {$p}barrio_agents_chats (id) ON DELETE CASCADE,
			CONSTRAINT {$p}bae_length_chk CHECK (length > 0),
			CONSTRAINT {$p}bae_model_chk CHECK (model REGEXP '^[a-z0-9][a-z0-9.-]*$'),
			CONSTRAINT {$p}bae_bytes_chk CHECK (LENGTH(embedding) > 0 AND LENGTH(embedding) % 4 = 0),
			CONSTRAINT {$p}bae_embedded_chk CHECK ((model IS NULL) = (embedding IS NULL))
		) ENGINE=InnoDB {$charset}"
	);

	Db::transaction(
		static function () use ( $p ): void {
			foreach ( Db::rows( "SELECT id, messages, updated_at FROM {$p}barrio_agents_chats c WHERE NOT EXISTS (SELECT 1 FROM {$p}barrio_agents_embeddings e WHERE e.chat_id = c.id)" ) as $chat ) {
				Embeddings::add( (int) $chat['id'], (array) json_decode( (string) $chat['messages'], true ), 0, (string) $chat['updated_at'] );
			}
		}
	);
};
