<?php

use BarrioSuite\Database\Db;

defined( 'ABSPATH' ) || exit;

// Le richieste a Google AI e i loro token, per giorno nel fuso del sito e funzione (src/AiUsage.php), scritti con
// INSERT … ON DUPLICATE KEY UPDATE. automatic: ciò che parte da solo, fuori dai limiti.
return static function ( wpdb $wpdb ): void {
	$p       = $wpdb->prefix;
	$charset = $wpdb->get_charset_collate();

	Db::query(
		"CREATE TABLE IF NOT EXISTS {$p}barrio_ai_usage (
			day            DATE            NOT NULL,
			feature        VARCHAR(16)     CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
			requests       INT UNSIGNED    NOT NULL DEFAULT 0,
			automatic      INT UNSIGNED    NOT NULL DEFAULT 0,
			unanswered     INT UNSIGNED    NOT NULL DEFAULT 0,
			input_tokens   BIGINT UNSIGNED NOT NULL DEFAULT 0,
			output_tokens  BIGINT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY (day, feature),
			CONSTRAINT {$p}bau_feature_chk CHECK (feature IN ('chatbot', 'chat', 'alt', 'seo')),
			CONSTRAINT {$p}bau_unanswered_chk CHECK (unanswered <= requests),
			CONSTRAINT {$p}bau_chatbot_chk CHECK (unanswered = 0 OR feature = 'chatbot')
		) ENGINE=InnoDB {$charset}"
	);
};
