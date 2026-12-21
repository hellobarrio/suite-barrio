<?php

namespace BarrioSuite\Alt;

use Closure;

/**
 * L'unico punto del modulo che usa $wpdb: l'ordinamento della tabella di Barrio → AI → Testi alternativi per le
 * colonne che WP_Query non sa ordinare, come clausole di posts_clauses.
 */
final class AltRepository {

	// L'alt, il nome del file senza la cartella dell'anno e del mese, il titolo del contenuto a cui è allegata. In ordine
	// crescente i vuoti vengono prima. Null per gli ordini che WP_Query conosce.
	public static function sort( string $sort, string $order ): ?Closure {
		global $wpdb;
		$by = [
			'alt'    => [ $wpdb->prepare( ' LEFT JOIN %i AS barrio_sort ON barrio_sort.post_id = %i.ID AND barrio_sort.meta_key = %s', $wpdb->postmeta, $wpdb->posts, Module::META ), 'barrio_sort.meta_value' ],
			'file'   => [ $wpdb->prepare( ' LEFT JOIN %i AS barrio_sort ON barrio_sort.post_id = %i.ID AND barrio_sort.meta_key = %s', $wpdb->postmeta, $wpdb->posts, '_wp_attached_file' ), "SUBSTRING_INDEX(barrio_sort.meta_value, '/', -1)" ],
			'parent' => [ $wpdb->prepare( ' LEFT JOIN %i AS barrio_sort ON barrio_sort.ID = %i.post_parent', $wpdb->posts, $wpdb->posts ), 'barrio_sort.post_title' ],
		][ $sort ] ?? null;
		if ( null === $by ) {
			return null;
		}
		$order = 'ASC' === $order ? 'ASC' : 'DESC';
		return static function ( array $clauses ) use ( $by, $order, $wpdb ): array {
			$clauses['join']   .= $by[0];
			$clauses['orderby'] = "{$by[1]} {$order}, {$wpdb->posts}.ID {$order}";
			return $clauses;
		};
	}
}
