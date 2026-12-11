<?php

namespace BarrioSuite\Columns;

use BarrioSuite\Admin;
use BarrioSuite\Roles;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Colonne: scegliere, ordinare e filtrare le colonne delle liste dei contenuti. Una configurazione per lista, uguale per
 * tutti, in barrio_columns (ColumnRepository); una lista mai salvata è quella di WordPress. Si sceglie nella lista, con
 * il pulsante Columns (ListScreen).
 */
final class Module {

	// Chi cambia le colonne di una lista (Permessi). Dalla migrazione 0002.
	public const CAP = 'barrio_manage_columns';

	// Le chiavi della lista con lettere, cifre e _.:- (bcol_key_chk).
	public const KEY = '^[A-Za-z0-9_.:-]{1,100}$';

	public static function boot(): void {
		add_action( 'init', static fn() => do_action( 'barrio_columns_loaded' ), 5 );
		add_action( 'rest_api_init', [ self::class, 'register' ] );
		add_action( 'admin_menu', [ self::class, 'menu' ] );
		add_filter( 'barrio_admin_data', [ self::class, 'admin_data' ] );
		add_action( 'load-edit.php', [ ListScreen::class, 'posts' ] );
		add_action( 'admin_init', [ ListScreen::class, 'quick_edit' ] );
	}

	public static function deactivate(): void {}

	// La tabella la elimina il core (src/Uninstall.php).
	public static function uninstall(): void {
		Roles::remove( [ self::CAP ] );
	}

	public static function menu(): void {
		Admin::contents_tab();
	}

	/**
	 * In window.barrioAdmin.columns, per la scheda di Barrio → Funzionalità e la card della Bacheca: le colonne mostrate di
	 * ogni lista salvata. Senza, il JavaScript sa che il modulo è spento.
	 *
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	public static function admin_data( array $data ): array {
		return $data + [ 'columns' => [ 'counts' => (object) ColumnRepository::counts() ] ];
	}

	public static function register(): void {
		register_rest_route(
			'barrio/v1',
			'/columns/settings',
			[
				[
					'methods'             => 'GET',
					'callback'            => [ self::class, 'get_settings' ],
					'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
				],
				[
					'methods'             => 'PUT',
					'callback'            => [ self::class, 'put_settings' ],
					'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
					'args'                => [ 'roles' => Roles::schema( [ self::CAP ] ) ],
				],
			]
		);
		$key  = [
			'type'    => 'string',
			'pattern' => self::KEY,
		];
		$list = '/columns/(?P<list>post/[a-z0-9_-]{1,20})';
		register_rest_route(
			'barrio/v1',
			$list,
			[
				[
					'methods'             => 'PUT',
					'callback'            => [ self::class, 'put' ],
					'permission_callback' => static fn( WP_REST_Request $request ): bool => self::can( (string) $request['list'] ),
					'args'                => [
						// In ordine. Il limite lo garantisce anche il database (bcol_position_chk). Un campo personalizzato
						// ha meta e formato al posto della chiave, che viene dal meta.
						'columns' => [
							'type'     => 'array',
							'required' => true,
							'maxItems' => 30,
							'items'    => [
								'type'                 => 'object',
								'properties'           => [
									'key'    => $key,
									'label'  => [
										'type'      => [ 'string', 'null' ],
										'maxLength' => 60,
									],
									'meta'   => [
										'type'      => 'string',
										'maxLength' => 255,
										'pattern'   => '\\S',
									],
									'format' => [
										'type' => 'string',
										'enum' => array_keys( Format::custom() ),
									],
								],
								'additionalProperties' => false,
							],
						],
						// La colonna con le azioni di riga, quella della lista (ListScreen::enqueue()).
						'main'    => $key + [ 'default' => 'title' ],
						// Le colonne della lista tolte.
						'removed' => [
							'type'        => 'array',
							'items'       => $key,
							'maxItems'    => 100,
							'uniqueItems' => true,
							'default'     => [],
						],
					],
				],
				[
					'methods'             => 'DELETE',
					'callback'            => [ self::class, 'delete' ],
					'permission_callback' => static fn( WP_REST_Request $request ): bool => self::can( (string) $request['list'] ),
				],
			]
		);
		register_rest_route(
			'barrio/v1',
			"{$list}/meta-keys",
			[
				'methods'             => 'GET',
				'callback'            => static fn( WP_REST_Request $request ): WP_REST_Response => new WP_REST_Response( ListRepository::meta_keys( explode( '/', (string) $request['list'], 2 )[1] ) ),
				'permission_callback' => static fn( WP_REST_Request $request ): bool => self::can( (string) $request['list'] ),
			]
		);
	}

	public static function get_settings(): WP_REST_Response {
		return new WP_REST_Response( Roles::get( [ self::CAP ] ) );
	}

	public static function put_settings( WP_REST_Request $request ): WP_REST_Response {
		if ( is_array( $request['roles'] ) ) {
			Roles::save( [ self::CAP ], $request['roles'] );
		}
		return self::get_settings();
	}

	/**
	 * Salva la lista intera. Le nostre colonne (barrio_*) devono esistere per la lista; quelle della lista e delle
	 * estensioni no: la REST non le vede, e una che manca si salta nella lista. Di un campo personalizzato con il formato
	 * data si legge, salvando, come il meta salva le date.
	 */
	public static function put( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$list_key = (string) $request['list'];
		$columns  = [];
		/** @var array{key?: string, label?: string|null, meta?: string, format?: string} $column */
		foreach ( $request['columns'] as $column ) {
			if ( isset( $column['meta'] ) !== isset( $column['format'] ) || ( ! isset( $column['meta'] ) && ! isset( $column['key'] ) ) ) {
				return new WP_Error( 'barrio_columns_invalid', __( 'Every column needs its key, and a custom field its meta key and format.', 'barrio-suite' ), [ 'status' => 400 ] );
			}
			if ( ! isset( $column['meta'], $column['format'] ) ) {
				$columns[] = [
					'key'   => $column['key'] ?? '',
					'label' => $column['label'] ?? null,
				];
				continue;
			}
			if ( is_protected_meta( $column['meta'], 'post' ) ) {
				return new WP_Error(
					'barrio_columns_protected',
					/* translators: %s: the key of a custom field. */
					sprintf( __( 'The custom field %s is protected and cannot be shown in a column.', 'barrio-suite' ), $column['meta'] ),
					[ 'status' => 400 ]
				);
			}
			$format  = Format::from( $column['format'] );
			$storage = Format::Date === $format ? CustomFields::storage( $list_key, $column['meta'] ) : null;
			if ( $storage instanceof WP_Error ) {
				return $storage;
			}
			$columns[] = [
				'key'     => ColumnRepository::key( $column['meta'] ),
				'label'   => $column['label'] ?? null,
				'meta'    => $column['meta'],
				'format'  => $format,
				'storage' => $storage,
			];
		}
		/** @var list<string> $removed */
		$removed = $request['removed'];
		$keys    = array_column( $columns, 'key' );
		if ( count( array_unique( [ ...$keys, ...$removed ] ) ) < count( $keys ) + count( $removed ) ) {
			return new WP_Error( 'barrio_columns_duplicate', __( 'A column appears more than once.', 'barrio-suite' ), [ 'status' => 400 ] );
		}
		$sources = Sources::get( $list_key );
		$named   = array_column( array_filter( $columns, static fn( array $column ): bool => ! isset( $column['meta'] ) ), 'key' );
		$unknown = [
			...array_filter( $named, static fn( string $key ): bool => str_starts_with( $key, 'barrio_' ) && ! isset( $sources[ $key ] ) ),
			...array_filter( [ $request['main'], ...$removed ], static fn( string $key ): bool => str_starts_with( $key, 'barrio_' ) ),
		];
		if ( $unknown ) {
			return new WP_Error(
				'barrio_columns_unknown',
				/* translators: %s: the key of a column. */
				sprintf( __( 'The column %s cannot be added to this list.', 'barrio-suite' ), reset( $unknown ) ),
				[ 'status' => 400 ]
			);
		}
		// Mostrate prima: quelle salvate, o di una lista mai salvata quelle di WordPress, cioè tutte tranne le nostre.
		$before = array_column( ColumnRepository::get( $list_key )['shown'], 'key' ) ?: array_diff( $named, array_keys( $sources ) );
		$saved  = ColumnRepository::save( $list_key, $columns, $removed, (string) $request['main'] );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		self::show( $list_key, array_values( array_diff( $keys, $before ) ) );
		return new WP_REST_Response( self::json( $list_key ) );
	}

	// "Restore WordPress columns".
	public static function delete( WP_REST_Request $request ): WP_REST_Response {
		ColumnRepository::delete( (string) $request['list'] );
		return new WP_REST_Response( self::json( (string) $request['list'] ) );
	}

	// Chi cambia le colonne, oltre a CAP, deve poter aprire la lista: modificare i contenuti del tipo.
	public static function can( string $list_key ): bool {
		[ $kind, $name ] = explode( '/', $list_key, 2 ) + [ '', '' ];
		$type            = 'post' === $kind && in_array( $name, array_column( Admin::content_types()['post_types'], 'name' ), true ) ? get_post_type_object( $name ) : null;
		return $type && current_user_can( $type->cap->edit_posts ) && current_user_can( self::CAP );
	}

	/**
	 * Le colonne appena aggiunte si tolgono dalle nascoste di Impostazioni schermata di chi salva (l'opzione utente di
	 * WordPress), così le vede subito; gli altri tengono le loro scelte.
	 *
	 * @param list<string> $added
	 */
	private static function show( string $list_key, array $added ): void {
		$option = 'manageedit-' . explode( '/', $list_key, 2 )[1] . 'columnshidden';
		$hidden = get_user_option( $option );
		if ( is_array( $hidden ) && array_intersect( $hidden, $added ) ) {
			update_user_option( get_current_user_id(), $option, array_values( array_diff( $hidden, $added ) ), true );
		}
	}

	/** @return array{columns: list<array{key: string, label: string|null}>, removed: list<string>} */
	private static function json( string $list_key ): array {
		$config = ColumnRepository::get( $list_key );
		return [
			'columns' => array_map(
				static fn( array $column ): array => [
					'key'   => $column['key'],
					'label' => $column['label'],
				],
				$config['shown']
			),
			'removed' => $config['removed'],
		];
	}
}
