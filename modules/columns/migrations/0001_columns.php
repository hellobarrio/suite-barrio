<?php

use BarrioSuite\Database\Db;

defined( 'ABSPATH' ) || exit;

// Le colonne delle liste dei contenuti, una riga per colonna di una lista. Stesse regole dello schema dei form
// (docs/database.md). position NULL: una colonna della lista tolta, così una colonna senza righe (di un plugin nuovo)
// compare in fondo. Le posizioni da 0 a 29 e la UNIQUE limitano una lista a 30 colonne.
return static function ( wpdb $wpdb ): void {
	$p       = $wpdb->prefix;
	$charset = $wpdb->get_charset_collate();
	$bin     = 'CHARACTER SET utf8mb4 COLLATE utf8mb4_bin';

	// MySQL vuole CHECK booleani (niente IF()) e rifiuta CONCAT() con MD5() per le collation: la chiave di un campo
	// personalizzato si confronta a pezzi.
	Db::query(
		"CREATE TABLE IF NOT EXISTS {$p}barrio_columns (
			list_key      VARCHAR(25)      {$bin} NOT NULL,
			column_key    VARCHAR(100)     {$bin} NOT NULL,
			position      TINYINT UNSIGNED NULL,
			label         VARCHAR(60)      NULL,
			meta_key      VARCHAR(255)     {$bin} NULL,
			format        VARCHAR(8)       {$bin} NULL,
			date_storage  VARCHAR(11)      {$bin} NULL,
			PRIMARY KEY (list_key, column_key),
			UNIQUE KEY list_position (list_key, position),
			CONSTRAINT {$p}bcol_list_chk CHECK (list_key REGEXP '^post/[a-z0-9_-]{1,20}$'),
			CONSTRAINT {$p}bcol_key_chk CHECK (column_key REGEXP '^[A-Za-z0-9_.:-]+$'),
			CONSTRAINT {$p}bcol_position_chk CHECK (position <= 29),
			CONSTRAINT {$p}bcol_label_chk CHECK (CHAR_LENGTH(TRIM(label)) > 0),
			CONSTRAINT {$p}bcol_label_shown_chk CHECK (label IS NULL OR position IS NOT NULL),
			CONSTRAINT {$p}bcol_meta_chk CHECK (
				meta_key IS NULL AND format IS NULL AND LEFT(column_key, 12) <> 'barrio_meta_'
				OR meta_key IS NOT NULL AND format IS NOT NULL AND position IS NOT NULL
					AND LEFT(column_key, 12) = 'barrio_meta_' AND SUBSTRING(column_key, 13) = MD5(meta_key)
			),
			CONSTRAINT {$p}bcol_format_chk CHECK (format IN ('text', 'number', 'date', 'boolean', 'link', 'color', 'image', 'file', 'posts', 'terms', 'users', 'count')),
			CONSTRAINT {$p}bcol_storage_chk CHECK (date_storage IN ('Ymd', 'Y-m-d', 'Y-m-d H:i:s', 'U')),
			CONSTRAINT {$p}bcol_date_chk CHECK ((format <=> 'date') = (date_storage IS NOT NULL))
		) ENGINE=InnoDB {$charset}"
	);
};
