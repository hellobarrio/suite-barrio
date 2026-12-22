<?php

namespace BarrioWhatsappRouter;

// Le tabelle non hanno il prefisso barrio_: la disinstallazione di Barrio Suite elimina tutte le tabelle e le opzioni
// che lo hanno, e l'instradatore può stare sullo stesso sito.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- lo schema, con i nomi delle tabelle.
final class Schema {

	public const VERSION = 3;
	public const PURGE   = 'hb_whatsapp_purge';
	public const OPTION  = 'hb_whatsapp_db_version';

	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'hb_whatsapp_' . $name;
	}

	public static function boot(): void {
		if ( (int) get_option( self::OPTION ) < self::VERSION ) {
			self::install();
		}
		if ( ! wp_next_scheduled( self::PURGE ) ) {
			wp_schedule_event( time(), 'daily', self::PURGE );
		}
	}

	// Gli identificatori in utf8mb4_bin: un wamid è in base64, e con la collation di WordPress due id diversi solo
	// nelle maiuscole sarebbero un duplicato. 191 caratteri stanno in un indice anche nelle tabelle InnoDB vecchie.
	public static function install(): void {
		global $wpdb;
		$p       = $wpdb->prefix;
		$charset = $wpdb->get_charset_collate();
		$bin     = 'CHARACTER SET utf8mb4 COLLATE utf8mb4_bin';
		$sites   = self::table( 'sites' );
		$links   = self::table( 'links' );
		$queue   = self::table( 'messages' );

		$queries = [
			"CREATE TABLE IF NOT EXISTS {$sites} (
				id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				name       VARCHAR(100)    NOT NULL,
				url        VARCHAR(191)    {$bin} NOT NULL,
				secret     VARCHAR(255)    {$bin} NOT NULL,
				created_at DATETIME        NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY url (url)
			) ENGINE=InnoDB {$charset}",
			"CREATE TABLE IF NOT EXISTS {$links} (
				id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				site_id    BIGINT UNSIGNED NOT NULL,
				phone      VARCHAR(16)     {$bin} NOT NULL,
				user_id    BIGINT UNSIGNED NOT NULL,
				user_name  VARCHAR(60)     NULL,
				wa_user_id VARCHAR(131)    {$bin} NULL,
				token_hash CHAR(64)        {$bin} NULL,
				expires_at DATETIME        NULL,
				linked_at  DATETIME        NULL,
				used_at    DATETIME        NULL,
				PRIMARY KEY (id),
				UNIQUE KEY site_id (site_id),
				CONSTRAINT {$p}hbwl_site_fk FOREIGN KEY (site_id) REFERENCES {$sites} (id) ON DELETE CASCADE
			) ENGINE=InnoDB {$charset}",
			"CREATE TABLE IF NOT EXISTS {$queue} (
				id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				wamid      VARCHAR(191)    {$bin} NOT NULL,
				phone      VARCHAR(16)     {$bin} NOT NULL,
				payload    LONGTEXT        NULL,
				status     VARCHAR(10)     {$bin} NOT NULL,
				created_at DATETIME        NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY wamid (wamid)
			) ENGINE=InnoDB {$charset}",
			// Versione 2, segreti cifrati: CREATE TABLE IF NOT EXISTS non allarga la colonna di una tabella che c'è.
			"ALTER TABLE {$sites} MODIFY secret VARCHAR(255) {$bin} NOT NULL",
		];
		foreach ( $queries as $sql ) {
			// Senza la versione nuova si riprova alla richiesta dopo.
			if ( false === $wpdb->query( $sql ) ) {
				return;
			}
		}
		// Versione 3, l'id di WhatsApp di chi scrive. MySQL non ha ADD COLUMN IF NOT EXISTS.
		if ( ! $wpdb->get_var( "SHOW COLUMNS FROM {$links} LIKE 'wa_user_id'" ) && false === $wpdb->query( "ALTER TABLE {$links} ADD COLUMN wa_user_id VARCHAR(131) {$bin} NULL AFTER user_name" ) ) {
			return;
		}
		// Solo i segreti in chiaro della versione 1: un'installazione interrotta non li cifra due volte.
		foreach ( $wpdb->get_results( "SELECT id, secret FROM {$sites} WHERE CHAR_LENGTH(secret) = 64", ARRAY_A ) as $row ) {
			$wpdb->update( $sites, [ 'secret' => Crypto::encrypt( $row['secret'] ) ], [ 'id' => $row['id'] ] );
		}
		$settings = get_option( Meta::OPTION );
		if ( is_array( $settings ) ) {
			foreach ( Meta::SECRETS as $name ) {
				$value = (string) ( $settings[ $name ] ?? '' );
				if ( '' !== $value && null === Crypto::decrypt( $value ) ) {
					$settings[ $name ] = Crypto::encrypt( $value );
				}
			}
			update_option( Meta::OPTION, $settings, false );
		}
		update_option( self::OPTION, self::VERSION, true );
	}

	// Anche le attese di Collega scadute: tengono numero e nome di chi non ha mai collegato.
	public static function purge(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', self::table( 'messages' ), gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE linked_at IS NULL AND expires_at < %s', self::table( 'links' ), gmdate( 'Y-m-d H:i:s' ) ) );
	}

	public static function uninstall(): void {
		$sites = is_multisite() ? get_sites(
			[
				'fields' => 'ids',
				'number' => 0,
			]
		) : [ 0 ];
		foreach ( $sites as $site ) {
			if ( $site ) {
				switch_to_blog( (int) $site );
			}
			self::delete();
			if ( $site ) {
				restore_current_blog();
			}
		}
	}

	private static function delete(): void {
		global $wpdb;
		// links prima di sites, che la sua FK non lascerebbe eliminare.
		foreach ( [ 'messages', 'links', 'sites' ] as $name ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table( $name ) ) );
		}
		$options = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT option_name FROM %i WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s',
				$wpdb->options,
				$wpdb->esc_like( 'hb_whatsapp' ) . '%',
				$wpdb->esc_like( '_transient_hb_whatsapp_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_hb_whatsapp_' ) . '%'
			)
		);
		foreach ( $options as $name ) {
			delete_option( $name );
		}
		wp_clear_scheduled_hook( self::PURGE );
		wp_unschedule_hook( Queue::CRON );
	}
}
