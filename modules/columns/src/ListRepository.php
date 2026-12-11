<?php

namespace BarrioSuite\Columns;

use BarrioSuite\Database\Db;
use DateTimeImmutable;

/**
 * L'SQL del modulo sulle tabelle di WordPress, che legge e non scrive mai: le clausole che ordinano e filtrano la lista
 * per un meta (docs/database.md), i meta da proporre per un campo personalizzato e gli autori di un tipo.
 *
 * @phpstan-import-type Source from Sources
 * @phpstan-import-type Value from Filters
 */
final class ListRepository {

	// Un DISTINCT su tutto il tipo costa secondi su un postmeta grande: i meta degli ultimi contenuti del tipo, e un meta
	// che non compare si scrive a mano.
	private const RECENT = 1000;
	private const KEYS   = 500;

	// Hanno un valore solo se c'è: un riferimento (immagini, contenuti, utenti), un colore, delle righe. Si filtrano per
	// "con un valore" e "vuoto".
	private const PRESENCE = [ Format::Color, Format::Image, Format::File, Format::Posts, Format::Terms, Format::Users, Format::Count ];

	/**
	 * L'espressione su cui si ordina un meta nella tabella derivata: i numeri convertiti, il resto come testo, i primi
	 * 100 caratteri (con il LONGTEXT intero la tabella temporanea va su disco). Null se il formato non si ordina.
	 *
	 * @param Source $source
	 */
	public static function sort_value( array $source ): ?string {
		$format = $source['format'];
		if ( ! isset( $source['meta'] ) ) {
			return null;
		}
		if ( in_array( $format, [ Format::Number, Format::Boolean ], true ) || ( Format::Date === $format && DateStorage::Timestamp === ( $source['storage'] ?? null ) ) ) {
			return 'CAST(meta_value AS DECIMAL(40,10))';
		}
		if ( in_array( $format, [ Format::Text, Format::Date, Format::Link ], true ) || ( Format::Choices === $format && empty( $source['multiple'] ) ) ) {
			return 'LEFT(meta_value, 100)';
		}
		return null;
	}

	/**
	 * Un LEFT JOIN su una tabella derivata con un valore per contenuto, già convertito: le righe senza valore (o con un
	 * meta svuotato) restano nella lista, in fondo in tutti e due i versi.
	 *
	 * @param array<string, string> $clauses Di posts_clauses.
	 * @param string                $value   Un'espressione di sort_value().
	 * @return array<string, string>
	 */
	public static function sort( array $clauses, string $meta, string $value, string $order ): array {
		global $wpdb;
		$order = 'ASC' === strtoupper( $order ) ? 'ASC' : 'DESC';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $value è una delle espressioni di sort_value().
		$clauses['join']   .= $wpdb->prepare( " LEFT JOIN (SELECT post_id, MIN({$value}) AS v FROM %i WHERE meta_key = %s AND meta_value <> '' GROUP BY post_id) AS barrio_sort ON barrio_sort.post_id = {$wpdb->posts}.ID", $wpdb->postmeta, $meta );
		$clauses['orderby'] = "barrio_sort.v IS NULL, barrio_sort.v {$order}, {$wpdb->posts}.ID {$order}";
		return $clauses;
	}

	/**
	 * Le condizioni sulle colonne con un formato, da aggiungere al WHERE della lista: un meta in una sottoquery IN (NOT IN
	 * per "vuoto" e "No", che valgono anche per i contenuti senza il meta), un campo della tabella direttamente.
	 *
	 * @param array<string, Source> $sources
	 * @param array<string, Value>  $values
	 */
	public static function where( array $sources, array $values ): string {
		global $wpdb;
		$where = '';
		foreach ( array_intersect_key( $values, $sources ) as $key => $value ) {
			$source              = $sources[ $key ];
			$meta                = $source['meta'] ?? null;
			$expr                = null === $meta ? $wpdb->prepare( '%i.%i', $wpdb->posts, $source['column'] ?? '' ) : 'meta_value';
			[ $condition, $not ] = self::condition( $source, $value, $expr, null !== $meta );
			$in                  = $not ? 'NOT IN' : 'IN';
			$where              .= null === $meta
				? ( $not ? " AND NOT ({$condition})" : " AND {$condition}" )
				// Concatenata e non nel prepare: la condizione è già pronta, e i % dei LIKE sono suoi.
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in è IN o NOT IN.
				: $wpdb->prepare( " AND %i.ID {$in} (SELECT post_id FROM %i WHERE meta_key = %s AND meta_value <> '' AND ", $wpdb->posts, $wpdb->postmeta, $meta ) . "{$condition})";
		}
		return $where;
	}

	/** @return list<string> I meta degli ultimi contenuti del tipo, in ordine, senza quelli protetti (is_protected_meta()). */
	public static function meta_keys( string $type ): array {
		global $wpdb;
		$keys = Db::col( $wpdb->prepare( 'SELECT DISTINCT m.meta_key FROM %i AS m JOIN (SELECT ID AS id FROM %i WHERE post_type = %s ORDER BY id DESC LIMIT %d) AS o ON o.id = m.post_id ORDER BY m.meta_key LIMIT %d', $wpdb->postmeta, $wpdb->posts, $type, self::RECENT, self::KEYS ) );
		return array_values( array_filter( $keys, static fn( string $key ): bool => ! is_protected_meta( $key, 'post' ) ) );
	}

	// Un valore del meta nei contenuti del tipo, o null se non ne ha.
	public static function meta_value( string $type, string $meta ): ?string {
		global $wpdb;
		return Db::var( $wpdb->prepare( "SELECT m.meta_value FROM %i AS m JOIN (SELECT ID AS id FROM %i WHERE post_type = %s) AS o ON o.id = m.post_id WHERE m.meta_key = %s AND m.meta_value <> '' LIMIT 1", $wpdb->postmeta, $wpdb->posts, $type, $meta ) );
	}

	/** @return list<int> Chi ha contenuti del tipo. */
	public static function authors( string $type ): array {
		global $wpdb;
		return array_map( 'intval', Db::col( $wpdb->prepare( 'SELECT DISTINCT post_author FROM %i WHERE post_type = %s', $wpdb->posts, $type ) ) );
	}

	/**
	 * Il filtro di una colonna e se va negato. $meta: dentro la sottoquery di un meta, che esclude già i valori vuoti.
	 *
	 * @param Source $source
	 * @param Value  $value
	 * @return array{string, bool}
	 */
	private static function condition( array $source, string|array $value, string $expr, bool $meta ): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $expr è meta_value o un campo preparato con %i.
		$format = $source['format'];
		if ( is_array( $value ) ) {
			return [ self::range( $format, $source['storage'] ?? DateStorage::DateTime, $value, $expr ), false ];
		}
		$like = static fn( string $text ): string => $wpdb->prepare( "{$expr} LIKE %s", '%' . $wpdb->esc_like( $text ) . '%' );
		// Dei termini di una tassonomia nota si sceglie il termine, come una scelta.
		$presence = in_array( $format, self::PRESENCE, true ) && ! isset( $source['taxonomy'] );
		return match ( true ) {
			Format::Text === $format, Format::Link === $format => [ $like( $value ), false ],
			// No sono anche gli oggetti senza il meta: ogni riga è in uno dei due.
			Format::Boolean === $format                        => [ "{$expr} <> '0'", '0' === $value ],
			// Vuoto come nelle celle: anche 0 (nessuna immagine, nessuna riga) e l'elenco vuoto. Un campo della tabella è un ID.
			$presence                                          => [ $meta ? "{$expr} NOT IN ('0', 'a:0:{}')" : "{$expr} <> 0", '0' === $value ],
			// Le scelte multiple nel valore serializzato: "valore", tra virgolette.
			! empty( $source['multiple'] )                     => [ $like( '"' . $value . '"' ), false ],
			// La scelta di un oggetto senza il meta: tutti tranne quelli con un'altra scelta.
			( $source['default'] ?? null ) === $value          => [ $wpdb->prepare( "{$expr} <> %s", $value ), true ],
			default                                            => [ $wpdb->prepare( "{$expr} = %s", $value ), false ],
		};
		// phpcs:enable
	}

	/**
	 * Da / a, compresi. Le date nel formato salvato, dall'inizio del giorno di "da" alla fine di quello di "a" nel fuso del
	 * sito: Ymd, Y-m-d e Y-m-d H:i:s si confrontano come testo, il timestamp come numero.
	 *
	 * @param array{from: string, to: string} $range
	 */
	private static function range( Format $format, DateStorage $storage, array $range, string $expr ): string {
		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $expr come in condition(), $operator >= o <=.
		$conditions = [];
		foreach ( [ [ 'from', '>=' ], [ 'to', '<=' ] ] as [ $end, $operator ] ) {
			if ( '' === $range[ $end ] ) {
				continue;
			}
			if ( Format::Number === $format ) {
				$conditions[] = $wpdb->prepare( "CAST({$expr} AS DECIMAL(40,10)) {$operator} CAST(%s AS DECIMAL(40,10))", $range[ $end ] );
				continue;
			}
			$date         = ( new DateTimeImmutable( $range[ $end ], wp_timezone() ) )->setTime( ...( 'from' === $end ? [ 0, 0, 0 ] : [ 23, 59, 59 ] ) );
			$conditions[] = DateStorage::Timestamp === $storage
				? $wpdb->prepare( "CAST({$expr} AS DECIMAL(40,10)) {$operator} %d", $date->getTimestamp() )
				: $wpdb->prepare( "{$expr} {$operator} %s", $date->format( $storage->value ) );
		}
		// phpcs:enable
		return implode( ' AND ', $conditions );
	}
}
