<?php
// I campi di ACF nelle liste del modulo Colonne (barrio_columns_sources): quelli dei gruppi legati alla lista, con il
// formato del loro tipo, che ne decide cella, ordinamento e filtro. La chiave è acf_{chiave del campo}, che resta uguale
// se il campo cambia nome.

use BarrioSuite\Columns\DateStorage;
use BarrioSuite\Columns\Format;

defined( 'ABSPATH' ) || exit;

function barrio_acf_columns_boot(): void {
	add_filter( 'barrio_columns_sources', 'barrio_acf_columns_sources', 10, 2 );
}

/**
 * @param array<string, mixed> $sources
 * @return array<string, mixed>
 */
function barrio_acf_columns_sources( array $sources, string $list_key ): array {
	[ $kind, $type ] = explode( '/', $list_key, 2 ) + [ '', '' ];
	if ( 'post' !== $kind ) {
		return $sources;
	}
	foreach ( acf_get_field_groups() as $group ) {
		if ( ! $group['active'] || ! barrio_acf_in_list( $group, $type ) ) {
			continue;
		}
		/* translators: %s: name of an ACF field group. */
		$label = sprintf( __( 'ACF — %s', 'barrio-suite-acf' ), $group['title'] );
		foreach ( acf_get_fields( $group ) as $field ) {
			$key    = $field['key'];
			$value  = static fn( int $id ): mixed => get_field( $key, $id, false );
			$source = '' === $field['name'] ? null : barrio_acf_column( $field, $value );
			if ( $source ) {
				$sources[ "acf_{$key}" ] = $source + [
					'label' => '' !== $field['label'] ? $field['label'] : $field['name'],
					'group' => $label,
					'value' => $value,
				];
			}
		}
	}
	return $sources;
}

/**
 * Se un gruppo di campi compare nei contenuti della lista, come lo dice la colonna Posizioni della lista dei gruppi di
 * ACF: un insieme di regole vale per il tipo di oggetto della prima che ne ha uno (qui i contenuti, non termini,
 * utenti o allegati) e per i tipi di contenuto che hanno in comune. Le regole su un oggetto solo (un modello, una
 * categoria, un genitore) valgono per tutta la lista.
 *
 * @param array{location: list<list<array{param: string, operator: string, value: string}>>} $group
 */
function barrio_acf_in_list( array $group, string $type ): bool {
	foreach ( $group['location'] as $rules ) {
		$types    = [];
		$subtypes = [];
		foreach ( $rules as $rule ) {
			$location = acf_get_location_type( $rule['param'] );
			if ( $location ) {
				$types[]    = $location->get_object_type( $rule );
				$subtypes[] = (array) $location->get_object_subtype( $rule );
			}
		}
		$subtypes = array_filter( $subtypes, static fn( array $subtype ): bool => [] !== array_filter( $subtype ) );
		$shared   = $subtypes ? array_intersect( ...array_values( $subtypes ) ) : [ $type ];
		if ( 'post' === ( array_values( array_filter( $types ) )[0] ?? '' ) && array_intersect( [ $type, 'all' ], $shared ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Il formato di un campo, con le sue opzioni e il meta (per ordinare e filtrare), o null per i campi che non sono una
 * colonna: quelli di layout (scheda, messaggio, fisarmonica, gruppo, clone), le password e i tipi che non conosciamo.
 *
 * @param array<string, mixed> $field
 * @param callable(int): mixed $value Il valore grezzo.
 * @return array<string, mixed>|null
 */
function barrio_acf_column( array $field, callable $value ): ?array {
	$meta = [ 'meta' => $field['name'] ];
	return match ( $field['type'] ) {
		'text', 'textarea', 'wysiwyg', 'oembed', 'time_picker' => [ 'format' => Format::Text ] + $meta,
		// Un elenco serializzato: non si ordina né si filtra.
		'google_map'                                           => [
			'format' => Format::Text,
			'value'  => static fn( int $id ): mixed => ( (array) $value( $id ) )['address'] ?? null,
		],
		'link'                                                 => [ 'format' => Format::Link ],
		'url', 'email'                                         => [ 'format' => Format::Link ] + $meta,
		'number', 'range'                                      => [ 'format' => Format::Number ] + $meta,
		'date_picker'                                          => [
			'format'  => Format::Date,
			'storage' => DateStorage::Compact,
		] + $meta,
		'date_time_picker'                                     => [
			'format'  => Format::Date,
			'storage' => DateStorage::DateTime,
		] + $meta,
		'true_false'                                           => [ 'format' => Format::Boolean ] + $meta,
		'select', 'radio', 'button_group', 'checkbox'          => [
			'format'   => Format::Choices,
			'choices'  => array_map( 'strval', (array) $field['choices'] ),
			'multiple' => 'checkbox' === $field['type'] || ! empty( $field['multiple'] ),
		] + $meta,
		'color_picker'                                         => [ 'format' => Format::Color ] + $meta,
		'image', 'gallery'                                     => [ 'format' => Format::Image ] + $meta,
		'file'                                                 => [ 'format' => Format::File ] + $meta,
		'post_object', 'relationship', 'page_link'             => [ 'format' => Format::Posts ] + $meta,
		'taxonomy'                                             => [
			'format'   => Format::Terms,
			'taxonomy' => $field['taxonomy'],
			'multiple' => in_array( $field['field_type'], [ 'checkbox', 'multi_select' ], true ),
		] + $meta,
		'user'                                                 => [ 'format' => Format::Users ] + $meta,
		'repeater', 'flexible_content'                         => [ 'format' => Format::Count ] + $meta,
		default                                                => null,
	};
}
