<?php

namespace BarrioSuite\Columns;

/**
 * Le colonne che si aggiungono a una lista oltre a quelle di WordPress e dei plugin: le nostre (Contenuto) e quelle
 * delle estensioni (barrio_columns_sources), ognuna con il formato che ne decide cella, ordinamento e filtro (Cells), e
 * le tassonomie senza colonna, che disegna WordPress. Solo nostre: column, il campo della tabella della lista con il
 * valore, per filtrare senza un meta, e default, la scelta di un oggetto senza il meta (il modello predefinito).
 *
 * @phpstan-type Source array{label: string, group: string, format: Format, value: callable(int): mixed, meta?: string, column?: string, orderby?: string, choices?: array<string, string>, default?: string, multiple?: bool, storage?: DateStorage, taxonomy?: string}
 */
final class Sources {

	/** @return array<string, Source> Per chiave della colonna. */
	public static function get( string $list_key ): array {
		[ $kind, $name ] = explode( '/', $list_key, 2 ) + [ '', '' ];
		$sources         = (array) apply_filters( 'barrio_columns_sources', 'post' === $kind ? self::post( $name ) : [], $list_key );
		/** @var array<string, Source> */
		return array_filter(
			$sources,
			static fn( mixed $source, int|string $key ): bool => is_string( $key ) && 1 === preg_match( '/' . Module::KEY . '/', $key ) && ! str_starts_with( $key, 'barrio_meta_' )
				&& is_array( $source ) && is_string( $source['label'] ?? null ) && is_string( $source['group'] ?? null )
				&& ( $source['format'] ?? null ) instanceof Format && is_callable( $source['value'] ?? null ),
			ARRAY_FILTER_USE_BOTH
		);
	}

	/**
	 * Le tassonomie della lista con la chiave che WordPress dà alla loro colonna (WP_Posts_List_Table::get_columns()):
	 * quelle senza show_admin_column le disegna lo stesso, se la colonna c'è.
	 *
	 * @return array<string, string> Il nome per chiave.
	 */
	public static function taxonomies( string $list_key ): array {
		[ $kind, $name ] = explode( '/', $list_key, 2 ) + [ '', '' ];
		$taxonomies      = [];
		foreach ( 'post' === $kind ? get_object_taxonomies( $name, 'objects' ) : [] as $taxonomy ) {
			if ( $taxonomy->show_ui ) {
				$key                = [
					'category' => 'categories',
					'post_tag' => 'tags',
				][ $taxonomy->name ] ?? "taxonomy-{$taxonomy->name}";
				$taxonomies[ $key ] = $taxonomy->labels->name;
			}
		}
		return $taxonomies;
	}

	/** @return array<string, Source> */
	private static function post( string $type ): array {
		$sources = [
			'barrio_id' => [
				'label'   => __( 'ID', 'barrio-suite' ),
				'format'  => Format::Number,
				'value'   => static fn( int $id ): int => $id,
				'orderby' => 'ID',
			],
		];
		if ( post_type_supports( $type, 'thumbnail' ) ) {
			$sources['barrio_image'] = [
				'label'  => __( 'Featured image', 'barrio-suite' ),
				'format' => Format::Image,
				'value'  => static fn( int $id ): int => (int) get_post_thumbnail_id( $id ),
				'meta'   => '_thumbnail_id',
			];
		}
		$sources['barrio_slug']        = [
			'label'   => __( 'Slug', 'barrio-suite' ),
			'format'  => Format::Text,
			'value'   => static fn( int $id ): ?string => get_post( $id )?->post_name,
			'orderby' => 'name',
		];
		$sources['barrio_status']      = [
			'label'   => __( 'Status', 'barrio-suite' ),
			'format'  => Format::Choices,
			'value'   => static fn( int $id ): string => (string) get_post_status( $id ),
			'choices' => array_map( static fn( object $status ): string => (string) $status->label, get_post_stati( [], 'objects' ) ),
		];
		$sources['barrio_modified']    = [
			'label'   => __( 'Last modified', 'barrio-suite' ),
			'format'  => Format::Date,
			'value'   => static fn( int $id ): ?string => get_post( $id )?->post_modified,
			'storage' => DateStorage::DateTime,
			'orderby' => 'modified',
			'column'  => 'post_modified',
		];
		$sources['barrio_modified_by'] = [
			'label'  => __( 'Modified by', 'barrio-suite' ),
			'format' => Format::Users,
			'value'  => static fn( int $id ): mixed => get_post_meta( $id, '_edit_last', true ),
			'meta'   => '_edit_last',
		];
		if ( post_type_supports( $type, 'excerpt' ) ) {
			$sources['barrio_excerpt'] = [
				'label'  => __( 'Excerpt', 'barrio-suite' ),
				'format' => Format::Text,
				'value'  => static fn( int $id ): ?string => get_post( $id )?->post_excerpt,
				'column' => 'post_excerpt',
			];
		}
		if ( is_post_type_hierarchical( $type ) ) {
			$sources['barrio_parent'] = [
				'label'   => __( 'Parent', 'barrio-suite' ),
				'format'  => Format::Posts,
				'value'   => static fn( int $id ): ?int => get_post( $id )?->post_parent,
				'orderby' => 'parent',
				'column'  => 'post_parent',
			];
		}
		// I modelli del tema classico e quelli personalizzati del tema a blocchi.
		$templates = wp_get_theme()->get_page_templates( null, $type );
		if ( $templates ) {
			$sources['barrio_template'] = [
				'label'   => __( 'Template', 'barrio-suite' ),
				'format'  => Format::Choices,
				'value'   => static fn( int $id ): string => get_page_template_slug( $id ) ?: 'default',
				'choices' => [ 'default' => __( 'Default template', 'barrio-suite' ) ] + $templates,
				'default' => 'default',
				'meta'    => '_wp_page_template',
			];
		}
		// Anche dove il tipo non ha attributi di pagina: l'ordine manuale di Ordinamento.
		$sources['barrio_order'] = [
			'label'   => __( 'Order', 'barrio-suite' ),
			'format'  => Format::Number,
			'value'   => static fn( int $id ): ?int => get_post( $id )?->menu_order,
			'orderby' => 'menu_order',
			'column'  => 'menu_order',
		];
		$group                   = __( 'Content', 'barrio-suite' );
		return array_map( static fn( array $source ): array => $source + [ 'group' => $group ], $sources );
	}
}
