<?php

namespace BarrioSuite;

// PHP e WordPress li controlla WordPress dall'header del plugin.
// MySQL 8.0.16 è la prima versione che applica i vincoli CHECK.
final class Requirements {

	/**
	 * La versione del server e il supporto di InnoDB, con 2 query; su SQLite (WordPress Playground, SQLite Database
	 * Integration) nessuna, perché lì non ci sono.
	 *
	 * @return array{string, string|null}
	 */
	public static function server(): array {
		global $wpdb;
		if ( defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE ) {
			return [ 'SQLite', null ];
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- la versione del server, solo prima di una migrazione.
		return [
			(string) $wpdb->get_var( 'SELECT VERSION()' ),
			$wpdb->get_var( "SELECT SUPPORT FROM information_schema.ENGINES WHERE ENGINE = 'InnoDB'" ),
		];
		// phpcs:enable
	}

	// Senza testi: Plugin::boot() decide prima di after_setup_theme, quando le traduzioni non si caricano ancora.
	public static function met( string $version, ?string $innodb ): bool {
		return ! in_array( true, self::missing( $version, $innodb ), true );
	}

	/**
	 * @param string $version Da SELECT VERSION(): "8.0.36", "8.0.36-28" (Percona), "10.5.23-MariaDB-log"…
	 * @return list<string>
	 */
	public static function database_errors( string $version, ?string $innodb ): array {
		$missing = self::missing( $version, $innodb );
		$errors  = [];
		if ( $missing['version'] ) {
			$errors[] = sprintf(
				/* translators: %s: database server version, for example "5.7.44". */
				__( 'Barrio Suite requires MySQL 8.0.16 or later, or MariaDB 10.5 or later. This site uses %s.', 'barrio-suite' ),
				$version
			);
		}
		if ( $missing['innodb'] ) {
			$errors[] = __( 'Barrio Suite requires the InnoDB storage engine, which is not available on this database server.', 'barrio-suite' );
		}
		return $errors;
	}

	/** @return array{version: bool, innodb: bool} */
	private static function missing( string $version, ?string $innodb ): array {
		$minimum = str_contains( strtolower( $version ), 'mariadb' ) ? '10.5' : '8.0.16';
		return [
			'version' => version_compare( (string) strtok( $version, '-' ), $minimum, '<' ),
			'innodb'  => ! in_array( $innodb, [ 'YES', 'DEFAULT' ], true ),
		];
	}
}
