<?php

namespace BarrioSuite\Agents;

use WP_REST_Request;
use WP_REST_Response;

/**
 * Annulla su tutto: prima di una scrittura si legge ciò che serve, e dopo il registro tiene le
 * richieste REST che la disfano, che Log::undo() ripete con i permessi di chi annulla. Per tipo (undo nella riga di
 * Abilities::rows()):
 *
 * - write, ogni scrittura senza un tipo suo: i campi scritti tornano come prima, con la stessa rotta;
 * - trash e delete, una creazione: ciò che è nato va nel cestino (un contenuto, un tipo di ACF) o si elimina;
 * - restore, il cestino: il contenuto torna nel suo stato;
 * - add, un'eliminazione per sempre: i record tornano, con un id nuovo, tranne le voci dei menu, che le figlie citano;
 * - toggle, accendere o spegnere: tornano come prima quelli che sono cambiati;
 * - copy, sostituire o eliminare un media: torna dalla sua copia (Library), con lo stesso id;
 * - template, un template o una parte: uno nuovo si elimina, uno che c'era torna come prima e, alla prima modifica di
 *   uno che veniva da un file del tema, si toglie la modifica, come Ripristina dell'Editor del sito;
 * - file, un file del tema: uno nuovo si elimina, uno modificato o eliminato torna com'era, con gli stessi controlli.
 *
 * Ogni richiesta è metodo, percorso e parametri.
 *
 * @phpstan-import-type Row from Abilities
 * @phpstan-type Revert non-empty-list<array{string, string, array<string, mixed>}>
 */
final class Undo {

	private const MENU_ITEMS = '/wp/v2/menu-items';

	/**
	 * Lo stato prima della scrittura che serve per annullarla. Un errore nel leggerlo ferma la scrittura.
	 *
	 * @param Row                  $row
	 * @param array<string, mixed> $input
	 */
	public static function before( array $row, string $path, array $input ): mixed {
		$collection = dirname( $row['route'] ?? '' );
		return match ( self::kind( $row ) ) {
			'write'    => self::fields( $row, $path, $input ),
			// Con lo slug: a una bozza senza indirizzo WordPress lascia quello del cestino (__trashed).
			'restore'  => self::pick(
				Abilities::current( $path ),
				[
					'status' => true,
					'slug'   => true,
				]
			),
			'copy'     => Library::copy( (int) $input['id'], $row['method'] ?? '' ),
			// Quelli che non ci sono non si eliminano: non tornano.
			'add'      => array_values(
				array_filter(
					array_map( static fn( int $id ): mixed => Abilities::current( "{$collection}/{$id}" ), (array) ( $input['ids'] ?? [ $input['id'] ] ) ),
					'is_array'
				)
			),
			'toggle'   => array_values(
				array_filter(
					(array) $input['ids'],
					static function ( int $id ) use ( $collection, $row ): bool {
						$current = Abilities::current( "{$collection}/{$id}" );
						return is_array( $current ) && ( $current['is_enabled'] ?? null ) === ( 'disable' === ( $row['query']['action'] ?? '' ) );
					}
				)
			),
			// true: c'era solo il file del tema. Niente per un template nuovo.
			'template' => isset( $input['id'] ) ? self::template( $path, $input ) : null,
			// Il file intero, anche oltre il pezzo che l'AI legge. Niente per un file nuovo.
			'file'     => 'POST' === ( $row['method'] ?? '' ) ? null : Abilities::current( $path ),
			default    => null,
		};
	}

	/**
	 * Le richieste che annullano una scrittura riuscita, o null se non c'è niente da annullare.
	 *
	 * @param Row $row
	 * @return Revert|null
	 */
	public static function revert( array $row, string $path, mixed $before, mixed $result ): ?array {
		if ( is_wp_error( $result ) ) {
			// La copia di una scrittura non riuscita non serve.
			if ( 'copy' === self::kind( $row ) && is_string( $before ) ) {
				Library::forget( $before );
			}
			return null;
		}
		$id         = (int) ( is_array( $result ) ? $result['id'] ?? 0 : 0 );
		$route      = $row['route'] ?? '';
		$collection = dirname( $route );
		// Un form si riscrive dalla versione salvata ora: se qualcuno lo salva dopo, la rotta rifiuta (409).
		$version = in_array( 'base_version', $row['args'] ?? [], true ) ? [ 'base_version' => $result['version'] ?? 0 ] : [];
		$revert  = match ( self::kind( $row ) ) {
			'write'    => $before ? [ [ (string) ( $row['method'] ?? '' ), $path, $version + (array) $before ] ] : [],
			'restore'  => [ [ 'POST', $path, (array) $before ] ],
			// Un post fuori dalla REST di WordPress (un tipo di ACF) con la rotta della riga.
			'trash'    => [ [ 'DELETE', rest_get_route_for_post( $id ) ?: "{$path}/{$id}", [] ] ],
			// Media, voci dei menu e termini non hanno il cestino.
			'delete'   => [ ObjectType::Post === ( $row['object'] ?? null ) ? [ 'DELETE', rest_get_route_for_post( $id ), [ 'force' => true ] ] : [ 'DELETE', "{$path}/{$id}", 'taxonomy' === ( $row['typed'] ?? null ) ? [ 'force' => true ] : [] ] ],
			'add'      => array_values(
				array_map(
					static fn( array $record ): array => [ 'POST', $collection, array_intersect_key( $record, Abilities::route_args( $collection, 'POST' ) + ( self::MENU_ITEMS === $collection ? [ 'id' => true ] : [] ) ) ],
					(array) $before
				)
			),
			'toggle'   => $before ? [
				[
					'POST',
					$route,
					[
						'action' => 'enable' === ( $row['query']['action'] ?? '' ) ? 'disable' : 'enable',
						'ids'    => $before,
					],
				],
			] : [],
			'copy'     => [ [ 'POST', '/barrio/v1/agents/copies/' . (string) $before, [] ] ],
			'template' => match ( true ) {
				null === $before => [ [ 'DELETE', "{$path}/{$result['id']}", [ 'force' => true ] ] ],
				true === $before => [ [ 'DELETE', $path, [ 'force' => true ] ] ],
				default          => $before ? [ [ 'POST', $path, (array) $before ] ] : [],
			},
			'file'     => match ( $row['method'] ?? '' ) {
				'POST'  => [ [ 'DELETE', $path, [] ] ],
				'PUT'   => [ [ 'PUT', $path, [ 'content' => $before['content'] ] ] ],
				default => [ [ 'POST', $path, [ 'content' => $before['content'] ] ] ],
			},
			default    => [],
		};
		return $revert ?: null;
	}

	/**
	 * Ripete una richiesta di un annullamento. Di una voce di menu la rotta rifiuta l'id, per una che torna, e l'ordine 0,
	 * che hanno quelle create da codice: si rimettono mentre WordPress la salva.
	 *
	 * @param array<string, mixed> $params
	 */
	public static function replay( string $method, string $path, array $params ): WP_REST_Response {
		$exact = [];
		if ( str_starts_with( $path, self::MENU_ITEMS ) ) {
			$exact  = ( isset( $params['id'] ) && ! get_post( $params['id'] ) ? [ 'ID' => (int) $params['id'] ] : [] )
				+ ( 0 === ( $params['menu_order'] ?? null ) ? [ 'menu_order' => 0 ] : [] );
			$params = array_diff_key( $params, [ 'id' => true ] + $exact );
		}
		$restore = static fn( mixed $data ): mixed => is_array( $data ) && 'nav_menu_item' === ( $data['post_type'] ?? '' ) ? $exact + $data : $data;
		$request = new WP_REST_Request( $method, $path );
		$request->set_body_params( $params );
		add_filter( 'wp_insert_post_data', $restore );
		try {
			return rest_do_request( $request );
		} finally {
			remove_filter( 'wp_insert_post_data', $restore );
		}
	}

	/**
	 * Le scritture si annullano tutte: senza un tipo suo, riscrivendo i campi come prima.
	 *
	 * @param Row $row
	 */
	private static function kind( array $row ): ?string {
		return $row['undo'] ?? ( 'read' === Abilities::toggle( $row ) ? null : 'write' );
	}

	/**
	 * I campi che la chiamata scrive, come sono adesso. PUT riscrive tutto il record, e si tiene tutto ciò che la rotta
	 * prende (anche ciò che resta com'è, keep); POST e PATCH cambiano solo i campi dati, e si tengono quelli.
	 *
	 * @param Row                  $row
	 * @param array<string, mixed> $input
	 */
	private static function fields( array $row, string $path, array $input ): mixed {
		$current = Abilities::current( $path );
		// Non i parametri del percorso.
		$path_params = array_flip( [ 'id', 'type', 'lang' ] );
		if ( 'PUT' === ( $row['method'] ?? '' ) && is_array( $current ) ) {
			return array_diff_key( array_intersect_key( $current, ( Abilities::input( $row )['properties'] ?? [] ) + array_flip( $row['keep'] ?? [] ) ), $path_params );
		}
		return self::pick( $current, array_diff_key( $input + ( $row['query'] ?? [] ), $path_params ) );
	}

	/**
	 * Un template prima di una modifica: true se c'è solo il file del tema (wp_id 0, nessun post), o i campi scritti.
	 *
	 * @param array<string, mixed> $input
	 */
	private static function template( string $path, array $input ): mixed {
		$current = Abilities::current( $path );
		return is_array( $current ) && empty( $current['wp_id'] ) ? true : self::pick( $current, array_diff_key( $input, [ 'id' => true ] ) );
	}

	/**
	 * I valori di adesso con la forma di ciò che si scrive: negli oggetti solo le chiavi scritte (i meta del SEO, il
	 * raw di un titolo), le liste intere.
	 *
	 * @param array<string, mixed> $shape
	 */
	private static function pick( mixed $current, array $shape ): mixed {
		$current = is_object( $current ) && ! is_wp_error( $current ) ? (array) $current : $current;
		if ( ! is_array( $current ) ) {
			return $current;
		}
		$picked = [];
		foreach ( array_intersect_key( $shape, $current ) as $key => $value ) {
			$picked[ $key ] = is_array( $value ) && $value && ! array_is_list( $value ) ? self::pick( $current[ $key ], $value ) : $current[ $key ];
		}
		return $picked;
	}
}
