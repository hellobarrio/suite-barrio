<?php

use BarrioSuite\Database\Db;

defined( 'ABSPATH' ) || exit;

// Il registro delle chiamate degli agenti AI. Stesse regole dello schema dei form (docs/database.md). Mai l'input
// della chiamata, che può avere dati personali: il riassunto lo scrive il modulo. revert, solo per una scrittura
// riuscita: le richieste REST che la annullano (Undo.php), ripetute una volta sola (undone_at). ability al più 64
// caratteri, come i nomi degli strumenti MCP.
return static function ( wpdb $wpdb ): void {
	$p       = $wpdb->prefix;
	$charset = $wpdb->get_charset_collate();
	$bin     = 'CHARACTER SET utf8mb4 COLLATE utf8mb4_bin';

	Db::query(
		"CREATE TABLE IF NOT EXISTS {$p}barrio_agents_log (
			id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id       BIGINT UNSIGNED NULL,
			ability       VARCHAR(64)     {$bin} NOT NULL,
			status        VARCHAR(6)      {$bin} NOT NULL,
			object_type   VARCHAR(8)      {$bin} NULL,
			object_id     BIGINT UNSIGNED NULL,
			summary       VARCHAR(255)    NOT NULL,
			revert        JSON            NULL,
			created_at    DATETIME        NOT NULL,
			undone_at     DATETIME        NULL,
			PRIMARY KEY (id),
			KEY created (created_at),
			KEY user_created (user_id, created_at),
			CONSTRAINT {$p}bal_ability_chk CHECK (ability REGEXP '^[a-z0-9-]+/[a-z0-9-]+$'),
			CONSTRAINT {$p}bal_status_chk CHECK (status IN ('ok', 'error', 'denied')),
			CONSTRAINT {$p}bal_type_chk CHECK (object_type IN ('post', 'redirect', 'form', 'popup', 'banner')),
			CONSTRAINT {$p}bal_object_chk CHECK ((object_type IS NULL) = (object_id IS NULL)),
			CONSTRAINT {$p}bal_object_id_chk CHECK (object_id > 0),
			CONSTRAINT {$p}bal_summary_chk CHECK (CHAR_LENGTH(TRIM(summary)) > 0),
			CONSTRAINT {$p}bal_revert_chk CHECK (JSON_TYPE(revert) = 'ARRAY' AND JSON_LENGTH(revert) > 0),
			CONSTRAINT {$p}bal_revert_ok_chk CHECK (revert IS NULL OR status = 'ok'),
			CONSTRAINT {$p}bal_undone_chk CHECK (undone_at IS NULL OR (revert IS NOT NULL AND undone_at >= created_at))
		) ENGINE=InnoDB {$charset}"
	);
};
