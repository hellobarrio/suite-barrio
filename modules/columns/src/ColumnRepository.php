<?php

namespace BarrioSuite\Columns;

use BarrioSuite\Database\Db;
use WP_Error;

/**
 * L'unico punto che legge e scrive barrio_columns. Una lista si salva intera, DELETE delle sue righe e INSERT di tutte
 * in una transazione: due salvataggi della stessa lista nello stesso momento danno l'ultimo intero, mai un misto.
 * Garantisce ciò che il database non sa dire: la colonna principale c'è sempre.
 *
 * @phpstan-type Column array{key: string, label: string|null, meta: string|null, format: Format|null, storage: DateStorage|null}
 * @phpstan-type NewColumn array{key?: string, label?: string|null, meta?: string|null, format?: Format|null, storage?: DateStorage|null}
 */
final class ColumnRepository {

	/** @return array{shown: list<Column>, removed: list<string>} Vuoti per una lista mai salvata: quella di WordPress. */
	public static function get( string $list_key ): array {
		global $wpdb;
		$columns = [
			'shown'   => [],
			'removed' => [],
		];
		foreach ( Db::rows( $wpdb->prepare( 'SELECT column_key, position, label, meta_key, format, date_storage FROM %i WHERE list_key = %s ORDER BY position, column_key', Db::table( 'columns' ), $list_key ) ) as $row ) {
			if ( null === $row['position'] ) {
				$columns['removed'][] = (string) $row['column_key'];
				continue;
			}
			$columns['shown'][] = [
				'key'     => (string) $row['column_key'],
				'label'   => $row['label'],
				'meta'    => $row['meta_key'],
				'format'  => null === $row['format'] ? null : Format::from( $row['format'] ),
				'storage' => null === $row['date_storage'] ? null : DateStorage::from( $row['date_storage'] ),
			];
		}
		return $columns;
	}

	/**
	 * La chiave di un campo personalizzato viene dal suo meta: una colonna per meta.
	 *
	 * @param list<NewColumn> $shown   In ordine: le posizioni partono da 0.
	 * @param list<string>    $removed Le colonne della lista tolte.
	 * @param string          $main    La colonna con le azioni di riga: si sposta e si rinomina, non si toglie. Un plugin
	 *                                 può cambiarla (i prodotti di WooCommerce hanno name): la dice la lista.
	 */
	public static function save( string $list_key, array $shown, array $removed, string $main = 'title' ): true|WP_Error {
		$rows = [];
		foreach ( $shown as $position => $column ) {
			$meta   = $column['meta'] ?? null;
			$label  = sanitize_text_field( $column['label'] ?? '' );
			$rows[] = [
				'list_key'     => $list_key,
				'column_key'   => null === $meta ? ( $column['key'] ?? '' ) : self::key( $meta ),
				'position'     => $position,
				'label'        => '' === $label ? null : $label,
				'meta_key'     => $meta, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- una colonna della tabella di Colonne, non una query di WordPress.
				'format'       => ( $column['format'] ?? null )?->value,
				'date_storage' => ( $column['storage'] ?? null )?->value,
			];
		}
		if ( ! in_array( $main, array_column( $rows, 'column_key' ), true ) ) {
			return new WP_Error( 'barrio_columns_main', __( 'The main column of the list cannot be removed.', 'barrio-suite' ), [ 'status' => 400 ] );
		}
		foreach ( $removed as $key ) {
			$rows[] = [
				'list_key'   => $list_key,
				'column_key' => $key,
			];
		}
		Db::transaction(
			static function () use ( $list_key, $rows ): void {
				self::delete( $list_key );
				foreach ( $rows as $row ) {
					Db::insert( Db::table( 'columns' ), $row );
				}
			}
		);
		return true;
	}

	// "Restore WordPress columns".
	public static function delete( string $list_key ): void {
		global $wpdb;
		Db::query( $wpdb->prepare( 'DELETE FROM %i WHERE list_key = %s', Db::table( 'columns' ), $list_key ) );
	}

	/** @return array<string, int> Le colonne mostrate di ogni lista salvata. */
	public static function counts(): array {
		global $wpdb;
		$counts = [];
		foreach ( Db::rows( $wpdb->prepare( 'SELECT list_key, COUNT(position) AS shown FROM %i GROUP BY list_key ORDER BY list_key', Db::table( 'columns' ) ) ) as $row ) {
			$counts[ (string) $row['list_key'] ] = (int) $row['shown'];
		}
		return $counts;
	}

	// La chiave della colonna di un campo personalizzato: una colonna per meta (bcol_meta_chk).
	public static function key( string $meta ): string {
		return 'barrio_meta_' . md5( $meta );
	}
}
