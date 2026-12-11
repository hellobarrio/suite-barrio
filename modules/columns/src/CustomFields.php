<?php

namespace BarrioSuite\Columns;

use DateTimeImmutable;
use WP_Error;

/**
 * Il campo personalizzato: una colonna per un meta a scelta, con un formato e, per le date, il formato in cui il meta
 * le salva.
 *
 * @phpstan-import-type Column from ColumnRepository
 * @phpstan-import-type Source from Sources
 */
final class CustomFields {

	/**
	 * I campi personalizzati della configurazione come sorgenti: con il meta si ordinano secondo il formato.
	 *
	 * @param list<Column> $shown
	 * @return array<string, Source>
	 */
	public static function sources( array $shown ): array {
		$sources = [];
		foreach ( $shown as $column ) {
			$meta = $column['meta'];
			if ( null === $meta || null === $column['format'] || is_protected_meta( $meta, 'post' ) ) {
				continue;
			}
			$sources[ $column['key'] ] = [
				'label'  => $meta,
				'group'  => __( 'Custom field', 'barrio-suite' ),
				'format' => $column['format'],
				'value'  => static fn( int $id ): mixed => get_post_meta( $id, $meta, true ),
				'meta'   => $meta,
			] + ( $column['storage'] ? [ 'storage' => $column['storage'] ] : [] );
		}
		return $sources;
	}

	/** Il formato delle date di un meta, da un suo valore nella lista. Senza valori, Y-m-d. */
	public static function storage( string $list_key, string $meta ): DateStorage|WP_Error {
		$value = ListRepository::meta_value( explode( '/', $list_key, 2 )[1] ?? '', $meta );
		if ( null === $value ) {
			return DateStorage::Date;
		}
		foreach ( DateStorage::cases() as $storage ) {
			$date = DateTimeImmutable::createFromFormat( '!' . $storage->value, $value );
			// Un numero corto è un numero, non un istante del 1970.
			if ( $date && $date->format( $storage->value ) === $value && ( DateStorage::Timestamp !== $storage || strlen( $value ) > 8 ) ) {
				return $storage;
			}
		}
		return new WP_Error(
			'barrio_columns_not_dates',
			/* translators: %s: the key of a custom field. */
			sprintf( __( 'The custom field %s does not hold dates.', 'barrio-suite' ), $meta ),
			[ 'status' => 400 ]
		);
	}
}
