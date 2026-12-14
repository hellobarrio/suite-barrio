<?php

namespace BarrioSuite\Database;

use RuntimeException;
use Throwable;
use WP_Error;

/**
 * Aggiorna lo schema di un modulo eseguendo in ordine i file NNNN_nome.php della sua cartella.
 * Ogni file restituisce `static function ( \wpdb $wpdb ): void` e lancia un'eccezione se fallisce.
 * Il DDL di MySQL non si annulla con un rollback: le migrazioni devono essere idempotenti.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- il lock di MySQL e la versione letta senza cache sono il punto.
final class Migrator {

	private const NO_SUCH_TABLE = 1146;

	// Dal database, sotto il lock: la cache delle opzioni può essere vecchia.
	private ?int $current = null;

	// $wait: i secondi di attesa del lock; i test non aspettano.
	public function __construct(
		private readonly string $module,
		private readonly string $dir,
		private readonly int $wait = 5,
	) {}

	public function version(): int {
		return $this->current ?? (int) get_option( $this->option(), 0 );
	}

	// Un modulo senza migrazioni non ha una versione da leggere.
	public function is_current(): bool {
		$files = $this->files();
		return ! $files || $this->version() >= array_key_last( $files );
	}

	public function run(): ?WP_Error {
		if ( $this->is_current() ) {
			return null;
		}
		// Una migrazione appena fallita non si ritenta a ogni richiesta, in fila dietro il lock.
		$failed = get_transient( $this->option() . '_failed' );
		if ( is_string( $failed ) ) {
			return new WP_Error( 'barrio_migration_failed', $failed );
		}

		global $wpdb;
		// I nomi dei lock valgono per tutto il server MySQL, quindi includono il database;
		// md5 li tiene entro i 64 caratteri ammessi.
		$lock = 'barrio_migrate_' . md5( DB_NAME . '.' . $wpdb->prefix . $this->module ); // @phpstan-ignore constant.notFound (definita in wp-config.php)
		// Si aspetta chi sta migrando: senza modulo uno shortcode finirebbe come testo nella cache di pagina.
		if ( '1' !== $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, $this->wait ) ) ) {
			return null;
		}

		try {
			// Dal database e non dalla cache delle opzioni: un'altra richiesta può aver appena migrato.
			$this->current = (int) $wpdb->get_var(
				$wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $this->option() )
			);
			foreach ( $this->files() as $version => $file ) {
				if ( $version <= $this->current ) {
					continue;
				}
				try {
					$this->migrate( $file );
				} catch ( Throwable $e ) {
					$message = basename( $file ) . ': ' . $e->getMessage();
					set_transient( $this->option() . '_failed', $message, MINUTE_IN_SECONDS );
					return new WP_Error( 'barrio_migration_failed', $message );
				}
				update_option( $this->option(), $version, true );
				$this->current = $version;
			}
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}

		return null;
	}

	// Una tabella che manca (1146) con la versione che dice che c'è: il database arriva da un'importazione che non
	// l'ha creata, come il dump di MySQL con un CHECK che MariaDB rifiuta. Le migrazioni già fatte la ricreano, vuota,
	// senza ridare ai ruoli le capability che il sito ha tolto dopo.
	private function migrate( string $file ): void {
		global $wpdb;
		try {
			( require $file )( $wpdb );
		} catch ( RuntimeException $e ) {
			if ( self::NO_SUCH_TABLE !== $e->getCode() ) {
				throw $e;
			}
			$roles = get_option( wp_roles()->role_key );
			foreach ( $this->files() as $version => $done ) {
				if ( $version <= $this->current ) {
					( require $done )( $wpdb );
				}
			}
			update_option( wp_roles()->role_key, $roles );
			wp_roles()->for_site();
			( require $file )( $wpdb );
		}
	}

	private function option(): string {
		return "barrio_{$this->module}_db_version";
	}

	/** @return array<int, string> */
	private function files(): array {
		$files = [];
		foreach ( glob( $this->dir . '/[0-9][0-9][0-9][0-9]_*.php' ) ?: [] as $path ) {
			$files[ (int) basename( $path ) ] = $path;
		}
		return $files;
	}
}
