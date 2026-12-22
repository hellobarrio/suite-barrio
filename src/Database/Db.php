<?php

namespace BarrioSuite\Database;

use mysqli;
use RuntimeException;
use Throwable;

// Le query dei Repository passano da qui: un errore del database diventa un'eccezione,
// così una scrittura fallita non passa inosservata come un `false` ignorato.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- le query arrivano già preparate dai Repository.
final class Db {

	public const NO_SUCH_TABLE = 1146;

	private static int $depth = 0;

	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'barrio_' . $name;
	}

	public static function query( string $sql ): int {
		global $wpdb;
		return (int) self::checked( $wpdb->query( $sql ) );
	}

	/** @param array<string, scalar|null> $row */
	public static function insert( string $table, array $row ): int {
		global $wpdb;
		self::checked( $wpdb->insert( $table, $row ) );
		return (int) $wpdb->insert_id;
	}

	/**
	 * @param array<string, scalar|null> $row
	 * @param array<string, scalar>      $where
	 */
	public static function update( string $table, array $row, array $where ): int {
		global $wpdb;
		return (int) self::checked( $wpdb->update( $table, $row, $where ) );
	}

	/**
	 * Rifà dei CHECK di una tabella, in un'istruzione sola. MariaDB non ha DROP CHECK, MySQL prima della 8.0.19 non ha
	 * DROP CONSTRAINT. Il vincolo di prima si cerca nel database: può avere il prefisso con cui la tabella è nata (RENAME
	 * TABLE non lo cambia) o, in una copia fatta da MySQL con CREATE TABLE … LIKE, il nome {tabella}_chk_N; lì si
	 * riconosce dalle colonne che usa. Se non c'è si aggiunge e basta.
	 *
	 * @param array<string, string> $checks Nome del vincolo senza il prefisso => espressione.
	 * @param array<string, string> $before Nome => espressione di prima, dove usava altre colonne.
	 */
	public static function recheck( string $table, array $checks, array $before = [] ): void {
		global $wpdb;
		$full    = self::table( $table );
		$mariadb = str_contains( strtolower( (string) self::var( 'SELECT VERSION()' ) ), 'mariadb' );
		$drop    = $mariadb ? 'DROP CONSTRAINT' : 'DROP CHECK';
		$columns = self::col( (string) $wpdb->prepare( 'SHOW COLUMNS FROM %i', $full ) );
		// Il database scrive i nomi delle colonne tra `, le migrazioni no: lì si tolgono prima le stringhe.
		$uses = static fn( string $sql, string $quote = '\b' ): array => array_values( array_filter( $columns, static fn( string $column ): bool => (bool) preg_match( "/{$quote}{$column}{$quote}/", $sql ) ) );
		// In MariaDB il nome di un CHECK è unico per tabella; in MySQL per database, e la vista non ha la tabella.
		$same  = $mariadb ? ' AND c.TABLE_NAME = t.TABLE_NAME' : '';
		$rows  = self::rows( (string) $wpdb->prepare( "SELECT t.CONSTRAINT_NAME AS name, c.CHECK_CLAUSE AS clause FROM information_schema.TABLE_CONSTRAINTS t JOIN information_schema.CHECK_CONSTRAINTS c ON c.CONSTRAINT_SCHEMA = t.CONSTRAINT_SCHEMA AND c.CONSTRAINT_NAME = t.CONSTRAINT_NAME{$same} WHERE t.TABLE_SCHEMA = DATABASE() AND t.TABLE_NAME = %s AND t.CONSTRAINT_TYPE = 'CHECK'", $full ) );
		$parts = [];
		foreach ( $checks as $name => $check ) {
			$used = $uses( (string) preg_replace( "/'[^']*'/", '', $before[ $name ] ?? $check ) );
			foreach ( $rows as $row ) {
				if ( str_ends_with( (string) $row['name'], $name ) || ( preg_match( '/_chk_\d+$/', (string) $row['name'] ) && $uses( (string) $row['clause'], '`' ) === $used ) ) {
					$parts[] = "{$drop} `{$row['name']}`";
				}
			}
			$parts[] = "ADD CONSTRAINT {$wpdb->prefix}{$name} CHECK ({$check})";
		}
		self::query( "ALTER TABLE {$full} " . implode( ', ', $parts ) );
	}

	public static function var( string $sql ): ?string {
		global $wpdb;
		$value = self::checked( $wpdb->get_var( $sql ) );
		return null === $value ? null : (string) $value;
	}

	/** @return list<string> */
	public static function col( string $sql ): array {
		global $wpdb;
		return array_values( array_map( 'strval', self::checked( $wpdb->get_col( $sql ) ) ) );
	}

	/** @return list<array<string, string|null>> */
	public static function rows( string $sql ): array {
		global $wpdb;
		/** @var list<array<string, string|null>>|null $rows */
		$rows = self::checked( $wpdb->get_results( $sql, ARRAY_A ) );
		return $rows ?? [];
	}

	/**
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 */
	public static function transaction( callable $callback ): mixed {
		global $wpdb;
		// START TRANSACTION conferma la transazione già aperta: dentro una nostra transazione,
		// o con autocommit spento (lo fanno i test di WordPress), si usa un savepoint.
		$savepoint = self::$depth > 0 || '0' === $wpdb->get_var( 'SELECT @@autocommit' ) ? 'barrio_' . self::$depth : null;
		self::query( $savepoint ? "SAVEPOINT {$savepoint}" : 'START TRANSACTION' );
		++self::$depth;
		try {
			$result = $callback();
			self::query( $savepoint ? "RELEASE SAVEPOINT {$savepoint}" : 'COMMIT' );
			return $result;
		} catch ( Throwable $e ) {
			$wpdb->query( $savepoint ? "ROLLBACK TO SAVEPOINT {$savepoint}" : 'ROLLBACK' );
			throw $e;
		} finally {
			--self::$depth;
		}
	}

	/**
	 * @template T
	 * @param T $result
	 * @return T
	 */
	private static function checked( mixed $result ): mixed {
		global $wpdb;
		if ( false === $result || '' !== $wpdb->last_error ) {
			// Il codice è quello di MySQL, e si riconosce anche con i messaggi tradotti.
			$code = (int) ( $wpdb->dbh instanceof mysqli ? $wpdb->dbh->errno : 0 );
			// Un plugin che scrive in un altro sito della rete, dove Barrio Suite non è attivo o non è mai partito: lì non
			// c'è niente da aggiornare.
			if ( self::NO_SUCH_TABLE === $code && is_multisite() && ms_is_switched() ) {
				return $result;
			}
			throw new RuntimeException( esc_html( $wpdb->last_error ?: 'Unknown database error.' ), $code ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- un numero.
		}
		return $result;
	}
}
