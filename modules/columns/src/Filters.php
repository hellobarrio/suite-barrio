<?php

namespace BarrioSuite\Columns;

use DateTimeImmutable;
use WP_Query;

/**
 * I filtri per colonna della lista, nell'indirizzo (barrio_filter[chiave], con [from] e [to] per gli intervalli): un link
 * filtrato si salva o si manda. Si filtrano le colonne con un formato, secondo il formato, e tra quelle di WordPress
 * l'autore e le tassonomie. Non dove WordPress ha già il suo filtro (mese, categorie, stato), per ID e slug (c'è la
 * ricerca) né per le colonne degli altri plugin, di cui non si conoscono i dati. Un valore che non è del formato si
 * ignora. Le condizioni sui meta sono di ListRepository::where().
 *
 * @phpstan-import-type Source from Sources
 * @phpstan-type Value string|array{from: string, to: string}
 * @phpstan-type Section array{key: string, label: string, type: string, options?: list<array{value: string, label: string}>}
 */
final class Filters {

	public const PARAM = 'barrio_filter';

	// Oltre questi termini una tassonomia non ha la sua sezione: 20.000 tag sono 750 KB di pagina a ogni apertura.
	private const MAX_TERMS = 500;

	/**
	 * Le colonne filtrabili della lista, con il tipo di filtro: text, number e date (da, a) o choice. Anche quelle che la
	 * lista non mostra: un filtro nell'indirizzo vale lo stesso, e il pannello lo mostra per toglierlo.
	 *
	 * @param array<string, Source> $sources
	 * @return array<string, string>
	 */
	public static function types( string $list_key, array $sources ): array {
		$types = [];
		foreach ( $sources as $key => $source ) {
			if ( isset( $source['meta'] ) || isset( $source['column'] ) ) {
				$types[ $key ] = match ( $source['format'] ) {
					Format::Text, Format::Link => 'text',
					Format::Number             => 'number',
					Format::Date               => 'date',
					default                    => 'choice',
				};
			}
		}
		if ( post_type_supports( explode( '/', $list_key, 2 )[1] ?? '', 'author' ) ) {
			$types['author'] = 'choice';
		}
		// Le categorie hanno la tendina di WordPress.
		foreach ( array_keys( Sources::taxonomies( $list_key ) ) as $key ) {
			if ( 'categories' !== $key ) {
				$types[ $key ] = 'choice';
			}
		}
		return $types;
	}

	/**
	 * I filtri validi dell'indirizzo.
	 *
	 * @param array<string, Source> $sources
	 * @return array<string, Value>
	 */
	public static function values( string $list_key, array $sources, mixed $input ): array {
		$values = [];
		foreach ( self::types( $list_key, $sources ) as $key => $type ) {
			$value = is_array( $input ) ? $input[ $key ] ?? null : null;
			if ( 'number' === $type || 'date' === $type ) {
				$bound = static function ( string $end ) use ( $value, $type ): string {
					$item = is_array( $value ) && is_string( $value[ $end ] ?? null ) ? trim( $value[ $end ] ) : '';
					return ( 'number' === $type ? is_numeric( $item ) : self::is_date( $item ) ) ? $item : '';
				};
				$range = [
					'from' => $bound( 'from' ),
					'to'   => $bound( 'to' ),
				];
				if ( '' !== $range['from'] . $range['to'] ) {
					$values[ $key ] = $range;
				}
				continue;
			}
			$value = is_string( $value ) ? trim( $value ) : '';
			if ( '' !== $value && ( 'text' === $type || self::is_choice( $value, $sources[ $key ] ?? null ) ) ) {
				$values[ $key ] = $value;
			}
		}
		return $values;
	}

	/**
	 * L'autore e i termini con le variabili della query di WordPress, in AND con i filtri già attivi.
	 *
	 * @param array<string, Value> $values
	 */
	public static function query( WP_Query $query, array $values ): void {
		foreach ( $values as $key => $value ) {
			if ( 'author' === $key ) {
				$query->set( 'author', (int) $value );
			} elseif ( 'tags' === $key || str_starts_with( $key, 'taxonomy-' ) ) {
				$query->set(
					'tax_query',
					[
						...(array) $query->get( 'tax_query' ),
						[
							'taxonomy' => 'tags' === $key ? 'post_tag' : substr( $key, 9 ),
							'terms'    => [ (int) $value ],
						],
					]
				);
			}
		}
	}

	/**
	 * Le sezioni del pannello Filters: le colonne filtrabili della lista nel suo ordine, poi quelle filtrate che non sono
	 * più nella lista (una colonna tolta dopo averla filtrata), con le scelte. Una tassonomia con troppi termini c'è solo
	 * se è filtrata, con il termine scelto, per toglierla.
	 *
	 * @param array<string, Source> $sources
	 * @param array<string, string> $labels Il nome delle colonne della lista, in ordine.
	 * @param array<string, Value>  $values
	 * @return list<Section>
	 */
	public static function sections( string $list_key, array $sources, array $labels, array $values ): array {
		$types    = self::types( $list_key, $sources );
		$names    = Sources::taxonomies( $list_key ) + array_map( static fn( array $source ): string => $source['label'], $sources ) + [ 'author' => __( 'Author', 'barrio-suite' ) ];
		$sections = [];
		foreach ( array_keys( array_intersect_key( $labels + $values, $types ) ) as $key ) {
			$key     = (string) $key;
			$options = 'choice' === $types[ $key ] ? self::options( $list_key, $key, $sources[ $key ] ?? null, (int) ( is_string( $values[ $key ] ?? null ) ? $values[ $key ] : 0 ) ) : [];
			if ( null === $options ) {
				continue;
			}
			$sections[] = [
				'key'   => $key,
				'label' => $labels[ $key ] ?? $names[ $key ] ?? $key,
				'type'  => $types[ $key ],
			] + ( 'choice' === $types[ $key ] ? [ 'options' => $options ] : [] );
		}
		return $sections;
	}

	/** @param Source|null $source Null per l'autore e le tassonomie. */
	private static function is_choice( string $value, ?array $source ): bool {
		if ( null === $source || isset( $source['taxonomy'] ) ) {
			return ctype_digit( $value ) && (int) $value > 0;
		}
		return Format::Choices === $source['format'] ? isset( $source['choices'][ $value ] ) : in_array( $value, [ '0', '1' ], true );
	}

	// Una data di <input type="date">.
	private static function is_date( string $value ): bool {
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $value );
		return $date && $date->format( 'Y-m-d' ) === $value;
	}

	/**
	 * Le scelte di un filtro: gli autori del tipo, i termini della tassonomia (della colonna o della sorgente), sì e no, le
	 * scelte della sorgente, o con un valore e vuoto. Null se i termini sono troppi e nessuno è scelto ($chosen, l'ID).
	 *
	 * @param Source|null $source
	 * @return list<array{value: string, label: string}>|null
	 */
	private static function options( string $list_key, string $key, ?array $source, int $chosen ): ?array {
		if ( 'author' === $key ) {
			$ids     = ListRepository::authors( explode( '/', $list_key, 2 )[1] ?? '' );
			$choices = $ids ? wp_list_pluck(
				get_users(
					[
						'include' => $ids,
						'orderby' => 'display_name',
						'fields'  => [ 'ID', 'display_name' ],
					]
				),
				'display_name',
				'ID'
			) : [];
		} elseif ( null === $source || isset( $source['taxonomy'] ) ) {
			// ponytail: nessuna scelta oltre MAX_TERMS; una ricerca dalla REST se un sito la chiede.
			$args = [
				'taxonomy'   => $source['taxonomy'] ?? ( 'tags' === $key ? 'post_tag' : substr( $key, 9 ) ),
				'hide_empty' => false,
			];
			$many = wp_count_terms( $args );
			if ( is_numeric( $many ) && $many > self::MAX_TERMS ) {
				if ( ! $chosen ) {
					return null;
				}
				$args['include'] = [ $chosen ];
			}
			$choices = get_terms( $args + [ 'fields' => 'id=>name' ] );
		} else {
			$choices = match ( $source['format'] ) {
				Format::Boolean => [
					'1' => __( 'Yes', 'barrio-suite' ),
					'0' => __( 'No', 'barrio-suite' ),
				],
				Format::Choices => $source['choices'] ?? [],
				default         => [
					'1' => __( 'With a value', 'barrio-suite' ),
					'0' => __( 'Empty', 'barrio-suite' ),
				],
			};
		}
		// WordPress salva i nomi di utenti e termini con le entità: qui sono testo.
		$stored = 'author' === $key || null === $source || isset( $source['taxonomy'] );
		return array_map(
			static fn( int|string $value, string $label ): array => [
				'value' => (string) $value,
				'label' => $stored ? html_entity_decode( $label, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : $label,
			],
			array_keys( is_array( $choices ) ? $choices : [] ),
			is_array( $choices ) ? array_map( 'strval', $choices ) : []
		);
	}
}
