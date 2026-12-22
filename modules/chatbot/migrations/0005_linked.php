<?php

use BarrioSuite\Database\Db;

defined( 'ABSPATH' ) || exit;

// I documenti collegati (type link): i file della Libreria media linkati nei contenuti che sono fonti. Di una link
// post_id è l'allegato, il testo si estrae dal file dove sta, in uploads, e checksum è l'MD5 del file letto. MySQL non
// ha ADD COLUMN IF NOT EXISTS, e il Migrator ripete le migrazioni fatte quando un'importazione ha saltato una tabella.
return static function ( wpdb $wpdb ): void {
	$p       = $wpdb->prefix;
	$t       = "{$p}barrio_";
	$charset = $wpdb->get_charset_collate();
	$bin     = 'CHARACTER SET utf8mb4 COLLATE utf8mb4_bin';
	$exists  = Db::var( (string) $wpdb->prepare( "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'checksum'", "{$t}chatbot_sources" ) );
	if ( '1' !== $exists ) {
		Db::query(
			"ALTER TABLE {$t}chatbot_sources
				ADD COLUMN checksum CHAR(32) {$bin} NULL AFTER page,
				ADD CONSTRAINT {$p}bcs_page_type_chk CHECK (type IN ('file', 'link') OR page IS NULL),
				ADD CONSTRAINT {$p}bcs_checksum_chk CHECK (REGEXP_INSTR(checksum, '^[0-9a-f]{32}$') > 0),
				ADD CONSTRAINT {$p}bcs_checksum_type_chk CHECK (type = 'link' OR checksum IS NULL)"
		);
	}
	Db::recheck(
		'chatbot_sources',
		[
			'bcs_type_chk'   => "type IN ('post', 'file', 'text', 'link')",
			'bcs_post_chk'   => "(type IN ('post', 'link')) = (post_id IS NOT NULL)",
			'bcs_titled_chk' => "(type IN ('post', 'link')) = (title IS NULL)",
			'bcs_page_chk'   => "type <> 'file' OR (file IS NULL) = (page IS NULL)",
		],
		[ 'bcs_page_chk' => '(file IS NULL) = (page IS NULL)' ]
	);

	// Quali contenuti linkano ogni file. Che source_id sia un post e link_id un link lo garantisce SourceRepository: un
	// CHECK non vede l'altra riga.
	Db::query(
		"CREATE TABLE IF NOT EXISTS {$t}chatbot_links (
			source_id  BIGINT UNSIGNED NOT NULL,
			link_id    BIGINT UNSIGNED NOT NULL,
			PRIMARY KEY (source_id, link_id),
			KEY link (link_id),
			CONSTRAINT {$p}bcl_source_fk FOREIGN KEY (source_id)
				REFERENCES {$t}chatbot_sources (id) ON DELETE CASCADE,
			CONSTRAINT {$p}bcl_link_fk FOREIGN KEY (link_id)
				REFERENCES {$t}chatbot_sources (id) ON DELETE CASCADE
		) ENGINE=InnoDB {$charset}"
	);

	// Su un sito già configurato i documenti collegati sono spenti: accenderli è una scelta, perché vanno a Google e si
	// pagano. Accesi già da chi ripete questa migrazione, i contenuti indicizzati si confrontano di nuovo, per trovare i
	// loro link (SourceRepository::RELINK).
	$settings = (array) get_option( 'barrio_chatbot', [] );
	if ( $settings && ! isset( $settings['linked'] ) ) {
		update_option( 'barrio_chatbot', $settings + [ 'linked' => false ] );
	} else {
		update_option( 'barrio_chatbot_relink', gmdate( 'Y-m-d H:i:s' ), false );
	}
};
