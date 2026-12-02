<?php
// Il passaggio delle colonne del prototipo: la configurazione di ogni tipo diventa le righe della sua lista, post/{tipo}.
// Il prototipo salvava una copia della definizione di ogni colonna; qui conta solo l'id, che dà la chiave della colonna.

use BarrioSuite\Columns\ColumnRepository;
use BarrioSuite\Database\Db;

defined( 'ABSPATH' ) || exit;

// Le colonne di Contenuto del prototipo con la chiave di Barrio Suite: quelle di WordPress e le nostre barrio_*.
const BARRIO_MIGRATION_COLUMNS_CORE = [
	'core:title'    => 'title',
	'core:author'   => 'author',
	'core:date'     => 'date',
	'core:comments' => 'comments',
	'core:id'       => 'barrio_id',
	'core:image'    => 'barrio_image',
	'core:status'   => 'barrio_status',
	'core:slug'     => 'barrio_slug',
	'core:modified' => 'barrio_modified',
];

/** @param BarrioMigrationReport $report */
function barrio_migration_columns_run( bool $dry_run, array &$report ): ?WP_Error {
	$saved = get_option( 'suite_barrio_columns_settings' );
	if ( false === $saved && ! barrio_migration_prototype( 'columns' ) ) {
		return new WP_Error( 'barrio_migration_no_prototype', 'There are no column settings of Suite Barrio in this database.' );
	}
	barrio_migration_unknown_options( 'Columns', [ 'suite_barrio_columns_' ], [ 'suite_barrio_columns_settings' ], $report['warnings'] );
	$error = $dry_run ? null : barrio_migration_tables( 'columns' );
	if ( $error ) {
		return $error;
	}
	$table   = barrio_migration_table_exists( Db::table( 'columns' ) );
	$lists   = [
		'data'     => 'lists',
		'found'    => 0,
		'migrated' => 0,
		'skipped'  => 0,
	];
	$columns = [ 'data' => 'columns' ] + array_slice( $lists, 1 );
	$done    = [];
	$kept    = [];
	$acf     = false;
	// La chiave della colonna di una tassonomia, come in WP_Posts_List_Table::get_columns().
	$tax_key = static fn( string $taxonomy ): string => [
		'category' => 'categories',
		'post_tag' => 'tags',
	][ $taxonomy ] ?? "taxonomy-{$taxonomy}";
	foreach ( (array) $saved as $type => $list ) {
		$entries = array_values( array_filter( (array) ( ( (array) $list )['columns'] ?? [] ), 'is_array' ) );
		if ( ! $entries ) {
			continue;
		}
		++$lists['found'];
		$columns['found'] += count( $entries );
		$where             = "Columns, {$type}";
		barrio_migration_unknown( $where, (array) $list, [ 'columns' ], $report['warnings'] );
		barrio_migration_unknown( $where, array_merge( ...$entries ), [ 'id', 'type', 'key', 'label', 'default_label', 'taxonomy', 'field_key', 'name', 'field_type' ], $report['warnings'] );
		$list_key = "post/{$type}";
		if ( ! preg_match( '/^[a-z0-9_-]{1,20}$/', (string) $type ) ) {
			$report['warnings'][] = "{$where}: \"{$type}\" is not a content type name, the list was not migrated.";
			++$lists['skipped'];
			$columns['skipped'] += count( $entries );
			continue;
		}
		if ( $table && array_filter( ColumnRepository::get( $list_key ) ) ) {
			$kept[] = $type;
			++$lists['skipped'];
			$columns['skipped'] += count( $entries );
			continue;
		}

		$shown     = [];
		$unknown   = [];
		$passwords = [];
		foreach ( $entries as $entry ) {
			$id  = (string) ( $entry['id'] ?? '' );
			$key = BARRIO_MIGRATION_COLUMNS_CORE[ $id ] ?? match ( true ) {
				1 === preg_match( '/^tax:([a-z0-9_-]{1,32})$/', $id, $match ) => $tax_key( $match[1] ),
				1 === preg_match( '/^acf:([A-Za-z0-9_.:-]{1,96})$/', $id, $match ) => "acf_{$match[1]}",
				default => null,
			};
			if ( null === $key ) {
				$unknown[ $id ] = true;
			} elseif ( 'password' === ( $entry['field_type'] ?? '' ) ) {
				// Il prototipo mostrava in chiaro i campi password di ACF; barrio-suite-acf non li offre.
				$passwords[] = (string) ( $entry['default_label'] ?? $id );
			} elseif ( ! isset( $shown[ $key ] ) ) {
				$acf           = $acf || str_starts_with( $key, 'acf_' );
				$shown[ $key ] = mb_substr( trim( (string) ( $entry['label'] ?? '' ) ), 0, 60 );
			}
		}
		barrio_migration_unknown( $where, $unknown, [], $report['warnings'] );
		if ( $passwords ) {
			$report['notes'][] = "{$where}: the password fields are not columns anymore, Suite Barrio showed them in clear (" . implode( ', ', $passwords ) . ').';
		}
		// Il prototipo aggiungeva il titolo in testa, se mancava.
		$added = ! isset( $shown['title'] );
		$shown = $added ? [ 'title' => '' ] + $shown : $shown;
		if ( count( $shown ) > 30 ) {
			$report['warnings'][] = "{$where}: more than 30 columns, the last ones were not migrated.";
			// Il titolo resta: senza, la lista non si salva.
			$shown = array_slice( [ 'title' => $shown['title'] ] + $shown, 0, 30, true );
		}

		// Le colonne di WordPress che il prototipo gestiva e che la configurazione non ha erano tolte. Quelle degli altri
		// plugin le accodava sempre: senza righe, restano in fondo.
		$managed = [ 'author', 'date', 'comments', ...array_map( $tax_key, get_object_taxonomies( (string) $type ) ) ];
		$removed = array_values( array_diff( $managed, array_keys( $shown ) ) );

		$migrated             = count( $shown ) - (int) $added;
		$columns['migrated'] += $migrated;
		$columns['skipped']  += count( $entries ) - $migrated;
		++$lists['migrated'];
		$done[] = $type;
		if ( ! $dry_run ) {
			$rows = [];
			foreach ( $shown as $key => $label ) {
				$rows[] = [
					'key'   => (string) $key,
					'label' => $label,
				];
			}
			ColumnRepository::save( $list_key, $rows, $removed );
		}
	}
	$report['counts'][] = $lists;
	$report['counts'][] = $columns;
	if ( $done ) {
		$report['notes'][] = 'Columns: the lists of ' . implode( ', ', $done ) . '. Each person can still hide columns from Screen Options, which Suite Barrio ignored.';
	}
	if ( $kept ) {
		$report['notes'][] = 'Columns: Barrio Suite already has the columns of ' . implode( ', ', $kept ) . ', they stay as they are.';
	}
	if ( $acf && ! function_exists( 'barrio_acf_columns_boot' ) ) {
		$report['notes'][] = 'Columns: the ACF fields show with the Barrio Suite ACF extension, from Barrio → Extensions.';
	}
	return null;
}
