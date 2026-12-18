<?php

use BarrioSuite\Database\Db;

defined( 'ABSPATH' ) || exit;

// La conoscenza del chatbot, i suoi consumi e le conversazioni salvate. Stesse regole dello schema dei form
// (docs/database.md). Nei CHECK un NULL non fa fallire il vincolo: ciò che un tipo di fonte deve avere è IS NOT NULL.
return static function ( wpdb $wpdb ): void {
	$p       = $wpdb->prefix;
	$t       = "{$p}barrio_";
	$charset = $wpdb->get_charset_collate();
	$bin     = 'CHARACTER SET utf8mb4 COLLATE utf8mb4_bin';
	$lang    = "'^[a-z]{2,3}(-[a-z0-9]{2,8})*$'";

	// Contenuti del sito, documenti caricati e testi scritti a mano. Di un contenuto titolo e testo li dà WordPress, e
	// post_id è senza FK: deleted_post elimina la riga. lang NULL: tutte le lingue. hash NULL: da indicizzare. file e
	// page: il documento in attesa di estrazione nella cartella protetta e la prossima pagina.
	Db::query(
		"CREATE TABLE IF NOT EXISTS {$t}chatbot_sources (
			id          BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
			type        VARCHAR(4)        {$bin} NOT NULL,
			post_id     BIGINT UNSIGNED   NULL,
			lang        VARCHAR(16)       {$bin} NULL,
			title       VARCHAR(255)      NULL,
			content     MEDIUMTEXT        NULL,
			context     VARCHAR(500)      NULL,
			is_enabled  TINYINT(1)        NOT NULL DEFAULT 1,
			hash        CHAR(32)          {$bin} NULL,
			file        VARCHAR(64)       {$bin} NULL,
			page        SMALLINT UNSIGNED NULL,
			error       VARCHAR(255)      NULL,
			created_at  DATETIME          NOT NULL,
			updated_at  DATETIME          NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY post (post_id),
			CONSTRAINT {$p}bcs_type_chk CHECK (type IN ('post', 'file', 'text')),
			CONSTRAINT {$p}bcs_post_chk CHECK ((type = 'post') = (post_id IS NOT NULL)),
			CONSTRAINT {$p}bcs_post_id_chk CHECK (post_id > 0),
			CONSTRAINT {$p}bcs_post_data_chk CHECK (type <> 'post' OR (lang IS NOT NULL AND content IS NULL AND context IS NULL)),
			CONSTRAINT {$p}bcs_lang_chk CHECK (REGEXP_INSTR(lang, {$lang}) > 0),
			CONSTRAINT {$p}bcs_titled_chk CHECK ((type = 'post') = (title IS NULL)),
			CONSTRAINT {$p}bcs_title_chk CHECK (CHAR_LENGTH(TRIM(title)) > 0),
			CONSTRAINT {$p}bcs_text_chk CHECK (type <> 'text' OR content IS NOT NULL),
			CONSTRAINT {$p}bcs_content_chk CHECK (CHAR_LENGTH(TRIM(content)) > 0),
			CONSTRAINT {$p}bcs_context_chk CHECK (CHAR_LENGTH(TRIM(context)) > 0),
			CONSTRAINT {$p}bcs_enabled_chk CHECK (is_enabled IN (0, 1)),
			CONSTRAINT {$p}bcs_hash_chk CHECK (REGEXP_INSTR(hash, '^[0-9a-f]{32}$') > 0),
			CONSTRAINT {$p}bcs_file_chk CHECK (REGEXP_INSTR(file, '^[0-9a-f]{32}[.][a-z0-9]+$') > 0),
			CONSTRAINT {$p}bcs_file_type_chk CHECK (type = 'file' OR file IS NULL),
			CONSTRAINT {$p}bcs_page_chk CHECK ((file IS NULL) = (page IS NULL)),
			CONSTRAINT {$p}bcs_error_chk CHECK (CHAR_LENGTH(TRIM(error)) > 0),
			CONSTRAINT {$p}bcs_updated_chk CHECK (updated_at >= created_at)
		) ENGINE=InnoDB {$charset}"
	);

	// I pezzi di una fonte, con il testo copiato (quello di un contenuto esce da the_content) e il vettore come in
	// agents_embeddings: int8, model ed embedding tutti e due o nessuno.
	Db::query(
		"CREATE TABLE IF NOT EXISTS {$t}chatbot_chunks (
			id          BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
			source_id   BIGINT UNSIGNED   NOT NULL,
			position    SMALLINT UNSIGNED NOT NULL,
			text        TEXT              NOT NULL,
			model       VARCHAR(64)       {$bin} NULL,
			embedding   BLOB              NULL,
			PRIMARY KEY (id),
			UNIQUE KEY chunk (source_id, position),
			KEY model (model),
			CONSTRAINT {$p}bcc_source_fk FOREIGN KEY (source_id)
				REFERENCES {$t}chatbot_sources (id) ON DELETE CASCADE,
			CONSTRAINT {$p}bcc_text_chk CHECK (CHAR_LENGTH(TRIM(text)) > 0),
			CONSTRAINT {$p}bcc_model_chk CHECK (REGEXP_INSTR(model, '^[a-z0-9][a-z0-9.-]*$') > 0),
			CONSTRAINT {$p}bcc_bytes_chk CHECK (LENGTH(embedding) > 0 AND LENGTH(embedding) % 4 = 0),
			CONSTRAINT {$p}bcc_embedded_chk CHECK ((model IS NULL) = (embedding IS NULL))
		) ENGINE=InnoDB {$charset}"
	);

	// I contatori di un giorno nel fuso del sito, scritti con INSERT … ON DUPLICATE KEY UPDATE.
	Db::query(
		"CREATE TABLE IF NOT EXISTS {$t}chatbot_usage (
			day            DATE            NOT NULL,
			messages       INT UNSIGNED    NOT NULL DEFAULT 0,
			unanswered     INT UNSIGNED    NOT NULL DEFAULT 0,
			input_tokens   BIGINT UNSIGNED NOT NULL DEFAULT 0,
			output_tokens  BIGINT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY (day),
			CONSTRAINT {$p}bcu_unanswered_chk CHECK (unanswered <= messages)
		) ENGINE=InnoDB {$charset}"
	);

	// Solo con Salva le conversazioni: niente IP, user agent o pagina. token lo dà il server alla prima domanda.
	Db::query(
		"CREATE TABLE IF NOT EXISTS {$t}chatbot_conversations (
			id          BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
			token       CHAR(32)          {$bin} NOT NULL,
			lang        VARCHAR(16)       {$bin} NOT NULL,
			messages    JSON              NOT NULL,
			unanswered  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			created_at  DATETIME          NOT NULL,
			updated_at  DATETIME          NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY token (token),
			KEY updated (updated_at),
			CONSTRAINT {$p}bcv_token_chk CHECK (REGEXP_INSTR(token, '^[0-9a-f]{32}$') > 0),
			CONSTRAINT {$p}bcv_lang_chk CHECK (REGEXP_INSTR(lang, {$lang}) > 0),
			CONSTRAINT {$p}bcv_messages_chk CHECK (JSON_TYPE(messages) = 'ARRAY' AND JSON_LENGTH(messages) > 0),
			CONSTRAINT {$p}bcv_updated_chk CHECK (updated_at >= created_at)
		) ENGINE=InnoDB {$charset}"
	);
};
