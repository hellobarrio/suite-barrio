<?php

namespace BarrioSuite\Columns;

use BarrioSuite\Admin;
use WP_List_Table;
use WP_Post;
use WP_Query;

/**
 * Le colonne nella lista dei contenuti di un tipo: la configurazione salvata, le celle con un formato, l'ordinamento, i
 * filtri (Filters) e, a chi può cambiarle, il pulsante Columns con la modale (build/barrio-columns.js). Gli hook si
 * aggiungono solo nella lista e nella risposta di Modifica rapida, che ne ridisegna una riga.
 *
 * @phpstan-import-type Column from ColumnRepository
 * @phpstan-import-type Source from Sources
 */
final class ListScreen {

	private const CSS = '.barrio-column-image{width:40px;height:40px;object-fit:cover;vertical-align:middle}'
		. '.barrio-column-color{display:inline-block;width:16px;height:16px;border-radius:50%;box-shadow:inset 0 0 0 1px rgba(0,0,0,.2);vertical-align:middle}';

	private static string $list = '';

	/** @var array{shown: list<Column>, removed: list<string>} */
	private static array $config = [
		'shown'   => [],
		'removed' => [],
	];

	/** @var array<string, Source> */
	private static array $sources = [];

	/** @var array<string, string> Le colonne di WordPress e dei plugin, prima della configurazione. */
	private static array $original = [];

	/** @var array<string, array<int, mixed>> */
	private static array $values = [];

	/** @var array{string, string}|null Il meta e l'espressione di ListRepository::sort_value(). */
	private static ?array $sort = null;

	/** @var array<string, string|array{from: string, to: string}> I filtri dell'indirizzo, validi. */
	private static array $filters = [];

	public static function posts(): void {
		self::load( (string) get_current_screen()?->post_type, true );
	}

	public static function quick_edit(): void {
		// Il nonce della modifica rapida, che wp_ajax_inline_save() controlla di nuovo, solo per lei: non a ogni heartbeat.
		if ( wp_doing_ajax() && 'inline-save' === sanitize_key( wp_unslash( $_POST['action'] ?? '' ) ) && check_ajax_referer( 'inlineeditnonce', '_inline_edit', false ) ) {
			self::load( (string) get_post_type( absint( $_POST['post_ID'] ?? 0 ) ), false );
		}
	}

	/**
	 * Le colonne della configurazione, in ordine e con i loro nomi, dopo quelle di tutti gli altri plugin. Una colonna la
	 * cui sorgente non c'è più si salta; una della lista che non ha righe (di un plugin arrivato dopo) va in fondo.
	 *
	 * @param mixed $columns array<string, string>
	 * @return mixed array<string, string>
	 */
	public static function columns( mixed $columns ): mixed {
		if ( ! is_array( $columns ) ) {
			return $columns;
		}
		self::$original = $columns;
		if ( ! self::$config['shown'] ) {
			return $columns;
		}
		$taxonomies = Sources::taxonomies( self::$list );
		$shown      = array_intersect_key( $columns, [ 'cb' => true ] );
		foreach ( self::$config['shown'] as $column ) {
			$key  = $column['key'];
			$name = $columns[ $key ] ?? esc_html( self::$sources[ $key ]['label'] ?? $taxonomies[ $key ] ?? '' );
			if ( 'cb' !== $key && '' !== $name ) {
				$shown[ $key ] = null === $column['label'] ? $name : esc_html( $column['label'] );
			}
		}
		return $shown + array_diff_key( $columns, array_flip( self::$config['removed'] ) );
	}

	public static function cell( string $column, int $post_id ): void {
		if ( isset( self::$sources[ $column ] ) ) {
			echo Cells::html( self::$sources[ $column ], self::value( $column, $post_id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- l'HTML di Cells è già escapato.
		}
	}

	/**
	 * Le nostre colonne che la query di WordPress sa ordinare, e i meta di un formato che si ordina. Le colonne della
	 * lista tengono il loro ordinamento. Le date partono dalla più recente.
	 *
	 * @param mixed $sortable array<string, mixed>
	 * @return mixed array<string, mixed>
	 */
	public static function sortable( mixed $sortable ): mixed {
		if ( ! is_array( $sortable ) ) {
			return $sortable;
		}
		foreach ( self::$sources as $key => $source ) {
			$orderby = $source['orderby'] ?? ( ListRepository::sort_value( $source ) ? $key : null );
			if ( $orderby ) {
				$sortable[ $key ] = [ $orderby, Format::Date === $source['format'] ];
			}
		}
		return $sortable;
	}

	public static function filter( WP_Query $query ): void {
		if ( $query->is_main_query() && self::$filters ) {
			Filters::query( $query, self::$filters );
			add_filter( 'posts_where', [ self::class, 'where' ], 10, 2 );
		}
	}

	public static function where( mixed $where, WP_Query $query ): mixed {
		return is_string( $where ) && $query->is_main_query() ? $where . ListRepository::where( self::$sources, self::$filters ) : $where;
	}

	// Ordinare per un meta: lo fa clauses(), perché la meta_query di WordPress con le righe senza valore costa secondi.
	public static function sort( WP_Query $query ): void {
		if ( ! $query->is_main_query() ) {
			return;
		}
		$key        = $query->get( 'orderby' );
		$source     = is_string( $key ) ? self::$sources[ $key ] ?? null : null;
		$value      = $source ? ListRepository::sort_value( $source ) : null;
		self::$sort = $source && $value ? [ (string) ( $source['meta'] ?? '' ), $value ] : null;
		if ( self::$sort ) {
			add_filter( 'posts_clauses', [ self::class, 'clauses' ], 10, 2 );
		}
	}

	/**
	 * @param mixed $clauses array<string, string>
	 * @return mixed array<string, string>
	 */
	public static function clauses( mixed $clauses, WP_Query $query ): mixed {
		return is_array( $clauses ) && self::$sort && $query->is_main_query() ? ListRepository::sort( $clauses, self::$sort[0], self::$sort[1], (string) $query->get( 'order' ) ) : $clauses;
	}

	// Gli stili delle celle e il pannello Filters a tutti; il pulsante Columns a chi può cambiarle, con le colonne da
	// scegliere.
	public static function enqueue(): void {
		// Nella tabella fissa di WordPress le colonne senza larghezza si dividono lo spazio che resta: dopo quelle di
		// WooCommerce, niente. Automatica, ognuna è larga almeno quanto la sua parola più lunga.
		wp_add_inline_style( 'list-tables', self::CSS . ( self::$config['shown'] ? '.wp-list-table.fixed{table-layout:auto}' : '' ) );
		$dir    = dirname( __DIR__, 3 );
		$screen = get_current_screen();
		if ( ! $screen || ! is_file( "{$dir}/build/barrio-columns.asset.php" ) ) {
			return;
		}
		// Dopo columns(), che tiene anche quelle di prima in $original.
		$headers = array_diff_key( get_column_headers( $screen ), [ 'cb' => true ] );
		$keys    = array_map( 'strval', array_keys( $headers ) );
		$data    = [
			'list'    => self::$list,
			'filters' => Filters::sections( self::$list, self::$sources, array_combine( $keys, array_map( [ self::class, 'name' ], $keys, $headers ) ), self::$filters ),
			'values'  => (object) self::$filters,
		];
		if ( Module::can( self::$list ) ) {
			$saved = array_column( self::$config['shown'], null, 'key' );
			$table = $GLOBALS['wp_list_table'] ?? null;
			$data += [
				/* translators: %s: name of the content type, such as Pages. */
				'title'   => sprintf( __( 'Columns of %s', 'barrio-suite' ), get_post_type_object( (string) $screen->post_type )->labels->name ?? '' ),
				// Quella che WordPress, o un plugin, sceglie per le azioni di riga: i prodotti di WooCommerce hanno name.
				'main'    => $table instanceof WP_List_Table ? $table->get_primary_column() : 'title',
				'saved'   => (bool) self::$config['shown'],
				'shown'   => array_map(
					static fn( string $key ): array => [
						'key'   => $key,
						'label' => $saved[ $key ]['label'] ?? null,
					] + ( isset( $saved[ $key ]['meta'] ) ? [
						'meta'   => $saved[ $key ]['meta'],
						'format' => $saved[ $key ]['format']?->value,
					] : [] ),
					$keys
				),
				'groups'  => self::groups(),
				'formats' => Format::custom(),
			];
		} elseif ( ! $data['filters'] ) {
			return;
		}
		/** @var array{dependencies: list<non-empty-string>, version: string} $asset */
		$asset = require "{$dir}/build/barrio-columns.asset.php";
		wp_enqueue_script( 'barrio-columns', plugins_url( 'build/barrio-columns.js', "{$dir}/barrio-suite.php" ), $asset['dependencies'], $asset['version'], true );
		wp_add_inline_script( 'barrio-columns', 'window.barrioColumns = ' . wp_json_encode( $data ) . ';', 'before' );
		wp_set_script_translations( 'barrio-columns', 'barrio-suite', "{$dir}/languages" );
		Admin::style();
	}

	private static function load( string $type, bool $page ): void {
		if ( ! in_array( $type, array_column( Admin::content_types()['post_types'], 'name' ), true ) ) {
			return;
		}
		self::$list    = "post/{$type}";
		self::$config  = ColumnRepository::get( self::$list );
		self::$sources = Sources::get( self::$list ) + CustomFields::sources( self::$config['shown'] );
		self::$values  = [];
		// Chi non può cambiare le colonne non filtra né ordina, dall'indirizzo, per quelle che la lista non mostra.
		if ( ! Module::can( self::$list ) ) {
			self::$sources = array_intersect_key( self::$sources, array_column( self::$config['shown'], null, 'key' ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- una vista, come i filtri di WordPress.
		self::$filters = $page ? Filters::values( self::$list, self::$sources, map_deep( wp_unslash( $_GET[ Filters::PARAM ] ?? [] ), 'sanitize_text_field' ) ) : [];
		add_filter( "manage_edit-{$type}_columns", [ self::class, 'columns' ], PHP_INT_MAX );
		add_action( "manage_{$type}_posts_custom_column", [ self::class, 'cell' ], 10, 2 );
		add_filter( "manage_edit-{$type}_sortable_columns", [ self::class, 'sortable' ] );
		if ( $page ) {
			add_action( 'pre_get_posts', [ self::class, 'sort' ] );
			add_action( 'pre_get_posts', [ self::class, 'filter' ] );
			add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue' ] );
		}
	}

	// Alla prima cella di una colonna, i valori di tutte le righe della pagina e le cache di ciò che mostrano.
	private static function value( string $key, int $id ): mixed {
		if ( ! array_key_exists( $id, self::$values[ $key ] ?? [] ) ) {
			// ponytail: nelle liste ad albero (le pagine senza un ordinamento) la query ha tutti i contenuti, solo con ID
			// e genitore, e WordPress non dice quali righe mostra: lì una query per cella con relazioni. Con un filtro
			// sulle righe visibili, se una lista ad albero lunga lo chiede.
			$posts  = $GLOBALS['wp_query']->posts ?? [];
			$ids    = $posts && $posts[0] instanceof WP_Post ? array_map( 'intval', wp_list_pluck( $posts, 'ID' ) ) : [];
			$values = [];
			foreach ( in_array( $id, $ids, true ) ? $ids : [ $id ] as $row ) {
				$values[ $row ] = ( self::$sources[ $key ]['value'] )( $row );
			}
			Cells::prime( self::$sources[ $key ]['format'], $values );
			self::$values[ $key ] = $values + ( self::$values[ $key ] ?? [] );
		}
		return self::$values[ $key ][ $id ];
	}

	/**
	 * Le colonne da aggiungere nella modale, a gruppi: quelle della lista (sempre il primo gruppo, anche quelle tolte),
	 * le tassonomie senza colonna, le nostre e quelle di ogni sorgente delle estensioni.
	 *
	 * @return list<array{label: string, columns: list<array{key: string, name: string}>}>
	 */
	private static function groups(): array {
		$listed = array_diff_key( self::$original, [ 'cb' => true ] );
		$groups = [
			__( 'In the list', 'barrio-suite' ) => array_combine( array_keys( $listed ), array_map( [ self::class, 'name' ], array_keys( $listed ), $listed ) ),
			// Senza quelle già nella lista anche con un'altra chiave: WooCommerce usa il nome (product_cat).
			__( 'Taxonomies', 'barrio-suite' )  => array_filter(
				Sources::taxonomies( self::$list ),
				static fn( string $key ): bool => ! isset( $listed[ $key ] ) && ! isset( $listed[ str_replace( 'taxonomy-', '', $key ) ] ),
				ARRAY_FILTER_USE_KEY
			),
		];
		foreach ( self::$sources as $key => $source ) {
			// Un campo personalizzato tolto si aggiunge di nuovo da Custom field, con il suo meta.
			if ( ! str_starts_with( $key, 'barrio_meta_' ) ) {
				$groups[ $source['group'] ][ $key ] = $source['label'];
			}
		}
		$json = [];
		foreach ( array_filter( $groups ) as $label => $columns ) {
			$json[] = [
				'label'   => (string) $label,
				'columns' => array_map(
					static fn( string $key, string $name ): array => [
						'key'  => $key,
						'name' => $name,
					],
					array_map( 'strval', array_keys( $columns ) ),
					$columns
				),
			];
		}
		return $json;
	}

	// Il nome di una colonna della lista, che può essere HTML: il testo, o di un'icona l'alt o il title (le bandiere di
	// WPML), o la chiave.
	private static function name( string $key, string $html ): string {
		$text = trim( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) );
		if ( '' === $text && preg_match( '/\b(?:alt|title|aria-label)="([^"]+)"/', $html, $match ) ) {
			$text = trim( html_entity_decode( $match[1], ENT_QUOTES, 'UTF-8' ) );
		}
		return '' === $text ? $key : $text;
	}
}
