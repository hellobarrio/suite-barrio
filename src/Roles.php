<?php

namespace BarrioSuite;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * I ruoli di WordPress e le loro capability, in Barrio → Impostazioni → Ruoli (solo con manage_options: chi assegna i
 * permessi potrebbe darsi tutto), anche quelle dei moduli. Le capability restano nei ruoli, come quelle di
 * WordPress, quindi le vedono anche gli altri plugin dei ruoli. Gli amministratori le hanno sempre, così nessuno si
 * chiude fuori.
 *
 * La scheda Ruoli cambia solo un elenco chiuso di capability (editable()): quelle dei tipi di contenuto, poche di
 * WordPress, quelle dei moduli accesi; mai una di FORBIDDEN. Un tipo che usa i permessi degli articoli può avere i suoi
 * (OPTION): da lì register_post_type_args gli dà un capability_type col suo nome.
 */
final class Roles {

	// I tipi di contenuto con i permessi propri, letti a ogni registrazione di un tipo.
	public const OPTION = 'barrio_own_caps';

	// Le capability di WordPress della scheda, oltre a quelle dei tipi.
	private const WP = [ 'upload_files', 'moderate_comments', 'manage_categories', 'edit_theme_options', 'list_users' ];

	// Mai dalla scheda, anche se un tipo le usa: danno il sito intero, gli utenti o il codice.
	private const FORBIDDEN = [ 'read', 'exist', 'do_not_allow', 'manage_options', 'unfiltered_html', 'unfiltered_upload', 'edit_users', 'create_users', 'delete_users', 'promote_users', 'remove_users', 'add_users', 'install_plugins', 'activate_plugins', 'update_plugins', 'edit_plugins', 'delete_plugins', 'resume_plugins', 'install_themes', 'switch_themes', 'update_themes', 'edit_themes', 'delete_themes', 'resume_themes', 'edit_files', 'update_core', 'install_languages', 'update_languages', 'import', 'export', 'edit_dashboard', 'customize', 'edit_css', 'view_site_health_checks', 'manage_network', 'manage_sites', 'manage_network_users', 'manage_network_plugins', 'manage_network_themes', 'manage_network_options', 'upgrade_network', 'setup_network', 'create_sites', 'delete_sites', 'delete_site' ];

	// Le capability di un tipo per livello, ognuno con quelle di prima: scrive (un collaboratore), pubblica i suoi (un
	// autore), tutto (un editor). Sono le chiavi di get_post_type_capabilities().
	private const LEVELS = [
		'write' => [ 'edit_posts', 'delete_posts' ],
		'own'   => [ 'publish_posts', 'edit_published_posts', 'delete_published_posts' ],
		'all'   => [ 'edit_others_posts', 'delete_others_posts', 'read_private_posts', 'edit_private_posts', 'delete_private_posts' ],
	];

	/** @var array<string, true> I tipi registrati con i permessi degli articoli, anche quelli che ora hanno i propri. */
	private static array $shared = [];

	public static function boot(): void {
		// Con l'opzione che esiste, anche vuota, own() non fa una query a ogni registrazione di un tipo.
		if ( false === get_option( self::OPTION ) ) {
			add_option( self::OPTION, [], '', true );
		}
		add_filter( 'register_post_type_args', [ self::class, 'post_type_args' ], 10, 2 );
		add_filter( 'register_taxonomy_args', [ self::class, 'taxonomy_args' ], 10, 3 );
		add_filter( 'map_meta_cap', [ self::class, 'media_caps' ], 10, 4 );
		add_action( 'rest_api_init', [ self::class, 'register' ] );
	}

	/**
	 * Un tipo che usa le capability degli articoli (capability_type post, nessuna capabilities sua) e ha i permessi
	 * propri riceve capability_type uguale al suo nome: edit_libros, publish_libros…
	 *
	 * @param mixed $args array<string, mixed>
	 * @return mixed array<string, mixed>
	 */
	public static function post_type_args( mixed $args, string $type ): mixed {
		if ( ! is_array( $args ) ) {
			return $args;
		}
		unset( self::$shared[ $type ] );
		if ( ! empty( $args['_builtin'] ) || ! in_array( $args['capability_type'] ?? 'post', [ 'post', [ 'post', 'posts' ] ], true ) || ! empty( $args['capabilities'] ) || false === ( $args['map_meta_cap'] ?? null ) ) {
			return $args;
		}
		self::$shared[ $type ] = true;
		return in_array( $type, self::own(), true ) ? array_replace(
			$args,
			[
				'capability_type' => $type,
				'map_meta_cap'    => true,
			]
		) : $args;
	}

	/**
	 * Assegnare i termini chiede edit_posts: per una tassonomia di un solo tipo, con i permessi propri, quella del tipo,
	 * così chi scrive solo quel tipo sceglie i suoi termini. Gestirli resta manage_categories.
	 *
	 * @param mixed                    $args array<string, mixed>
	 * @param array<array-key, string> $object_type
	 * @return mixed array<string, mixed>
	 */
	public static function taxonomy_args( mixed $args, string $taxonomy, array $object_type ): mixed {
		if ( ! is_array( $args ) ) {
			return $args;
		}
		$object_type  = array_values( $object_type );
		$capabilities = (array) ( $args['capabilities'] ?? [] );
		if ( empty( $args['_builtin'] ) && 1 === count( $object_type ) && in_array( $object_type[0], self::own(), true ) && 'edit_posts' === ( $capabilities['assign_terms'] ?? 'edit_posts' ) ) {
			$args['capabilities'] = [ 'assign_terms' => self::created( $object_type[0] )['edit_posts'] ] + $capabilities;
		}
		return $args;
	}

	/**
	 * Un allegato proprio chiede le capability degli articoli: a chi scrive solo un tipo con i permessi propri basta
	 * upload_files, o caricherebbe un'immagine senza poterne scrivere il testo alternativo né eliminarla.
	 *
	 * @param mixed $caps array<int, string>
	 * @param mixed $args array<int, mixed>
	 * @return mixed array<int, string>
	 */
	public static function media_caps( mixed $caps, mixed $cap, mixed $user_id, mixed $args ): mixed {
		if ( ! is_array( $caps ) || ! is_array( $args ) || ! is_numeric( $user_id ) || ! in_array( $cap, [ 'edit_post', 'delete_post' ], true ) || ! in_array( $caps, [ [ 'edit_posts' ], [ 'delete_posts' ] ], true ) || ! self::own() ) {
			return $caps;
		}
		$post = get_post( (int) ( $args[0] ?? 0 ) );
		if ( ! $post || 'attachment' !== $post->post_type || (int) $post->post_author !== (int) $user_id || user_can( (int) $user_id, $caps[0] ) ) {
			return $caps;
		}
		foreach ( self::own() as $type ) {
			if ( user_can( (int) $user_id, self::created( $type )['edit_posts'] ) ) {
				return [ 'upload_files' ];
			}
		}
		return $caps;
	}

	/** @return list<string> I tipi con i permessi propri. */
	public static function own(): array {
		return array_values( array_filter( (array) get_option( self::OPTION, [] ), 'is_string' ) );
	}

	/** @return array<string, string> Le capability che un tipo riceve con i permessi propri, anche prima che si registri di nuovo. */
	private static function created( string $type ): array {
		$caps = get_post_type_capabilities(
			(object) [
				'capability_type' => $type,
				'map_meta_cap'    => true,
				'capabilities'    => [],
			]
		);
		return array_map( 'strval', (array) $caps );
	}

	// Un tipo che si chiama plugin avrebbe edit_plugins: i suoi permessi propri sarebbero capability di WordPress.
	private static function reserved( string $type ): bool {
		return (bool) array_intersect( self::levels( self::created( $type ) )['all'], [ ...self::FORBIDDEN, ...self::WP ] );
	}

	/** @return array<string, string> Quelle che il tipo ha ora, anche se i permessi propri sono cambiati in questa richiesta. */
	private static function caps_of( string $type ): array {
		if ( isset( self::$shared[ $type ] ) && in_array( $type, self::own(), true ) ) {
			return self::created( $type );
		}
		$cap = get_post_type_object( isset( self::$shared[ $type ] ) ? 'post' : $type )?->cap;
		return array_map( 'strval', (array) $cap );
	}

	/**
	 * I tipi di contenuto della scheda, uno per insieme di capability: quelli che le condividono (un tipo con i permessi
	 * degli articoli) seguono il primo. Un tipo che chiede una capability di FORBIDDEN qui non si cambia e non c'è.
	 *
	 * @return array<string, array{label: string, caps: array<string, string>, levels: array<string, list<string>>}>
	 */
	private static function types(): array {
		$keys   = array_merge( ...array_values( self::LEVELS ) );
		$groups = [];
		$taken  = [];
		foreach ( Admin::content_types()['post_types'] as $type ) {
			$all  = self::caps_of( $type['name'] );
			$caps = [];
			// Nell'ordine dei livelli, come nei Permessi singoli.
			foreach ( $keys as $key ) {
				if ( isset( $all[ $key ] ) ) {
					$caps[ $key ] = $all[ $key ];
				}
			}
			// Un tipo con una capability sola per tutto non ha livelli.
			if ( ! isset( $caps['edit_posts'] ) || count( array_unique( $caps ) ) < 2 || array_intersect( $caps, self::FORBIDDEN ) ) {
				continue;
			}
			if ( in_array( $caps['edit_posts'], array_map( static fn( array $group ): string => $group['caps']['edit_posts'], $groups ), true ) ) {
				continue;
			}
			// Alcune capability sue e le altre di un altro tipo: i suoi livelli cambierebbero anche l'altro.
			if ( array_intersect( $caps, $taken ) ) {
				continue;
			}
			$taken                   = [ ...$taken, ...array_values( $caps ) ];
			$groups[ $type['name'] ] = [
				'label'  => $type['label'],
				'caps'   => $caps,
				'levels' => self::levels( $caps ),
			];
		}
		return $groups;
	}

	/**
	 * @param array<string, string> $caps Le capability di un tipo, per chiave.
	 * @return array<string, list<string>> Per livello le capability che dà, tutte quelle del tipo per l'ultimo.
	 */
	public static function levels( array $caps ): array {
		$levels = [];
		$set    = [];
		foreach ( self::LEVELS as $level => $keys ) {
			$set              = array_values( array_unique( [ ...$set, ...array_values( array_intersect_key( $caps, array_flip( $keys ) ) ) ] ) );
			$levels[ $level ] = $set;
		}
		return $levels;
	}

	/** @return array<string, list<string>> Per modulo acceso, o per tutti, le sue capability, nell'ordine del menu. */
	public static function modules( bool $all = false ): array {
		$caps = [
			'analytics'   => [ Analytics\Module::CAP ],
			'forms'       => Forms\Api\RestAdmin::CAPS,
			'seo'         => Seo\Module::CAPS,
			'alt'         => [ Alt\Module::CAP ],
			'popups'      => [ Popups\Module::CAP ],
			'banners'     => [ Banners\Module::CAP ],
			'hours'       => [ Hours\Module::CAP ],
			'company'     => [ Company\Module::CAP ],
			'ordering'    => [ Ordering\Module::CAP ],
			'duplicate'   => [ Duplicate\Module::CAP ],
			'columns'     => [ Columns\Module::CAP ],
			'performance' => [ Performance\Module::CAP ],
			'agents'      => [ Agents\Module::CAP, Agents\Module::CHAT_CAP ],
			'chatbot'     => [ Chatbot\Module::CAP ],
		];
		return $all ? $caps : array_filter( $caps, [ Modules::class, 'is_enabled' ], ARRAY_FILTER_USE_KEY );
	}

	/** @return list<string> Le sole capability che la scheda cambia. */
	public static function editable(): array {
		$caps = self::WP;
		foreach ( self::types() as $type ) {
			$caps = [ ...$caps, ...array_values( $type['caps'] ) ];
		}
		foreach ( self::modules() as $list ) {
			$caps = [ ...$caps, ...$list ];
		}
		return array_values( array_diff( array_unique( $caps ), self::FORBIDDEN ) );
	}

	// Chi scrive almeno un tipo di contenuto: con i permessi propri di un tipo, edit_posts è solo quello degli articoli.
	public static function writes(): bool {
		foreach ( get_post_types( [ 'show_ui' => true ], 'objects' ) as $type ) {
			if ( current_user_can( $type->cap->edit_posts ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- la capability del tipo.
				return true;
			}
		}
		return false;
	}

	public static function register(): void {
		register_rest_route(
			'barrio/v1',
			'/roles',
			[
				[
					'methods'             => 'GET',
					'callback'            => [ self::class, 'list' ],
					'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
				],
				[
					'methods'             => 'POST',
					'callback'            => [ self::class, 'create' ],
					'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
					'args'                => [
						'name' => [
							'type'      => 'string',
							'required'  => true,
							'maxLength' => 100,
						],
						// Non da un amministratore: un ruolo che può tutto, che qui sembrerebbe limitabile.
						'copy' => [
							'type' => 'string',
							'enum' => array_values( array_diff( array_keys( wp_roles()->roles ), [ 'administrator' ] ) ),
						],
					],
				],
				[
					'methods'             => 'DELETE',
					'callback'            => [ self::class, 'delete' ],
					'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
					'args'                => [
						'roles' => [
							'type'     => 'array',
							'items'    => [ 'type' => 'string' ],
							'minItems' => 1,
							'required' => true,
						],
					],
				],
			]
		);
		register_rest_route(
			'barrio/v1',
			'/roles/(?P<role>[^/]+)',
			[
				'methods'             => 'PUT',
				'callback'            => [ self::class, 'update' ],
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
				'args'                => [
					'name' => [
						'type'      => 'string',
						'maxLength' => 100,
					],
					// Tutte quelle di editable() che il ruolo deve avere: le altre si tolgono, le capability fuori
					// dall'elenco restano come sono.
					'caps' => [
						'type'        => 'array',
						'items'       => [
							'type' => 'string',
							'enum' => self::editable(),
						],
						'uniqueItems' => true,
					],
				],
			]
		);
		register_rest_route(
			'barrio/v1',
			'/roles/types/(?P<type>[^/]+)',
			[
				'methods'             => 'PUT',
				'callback'            => [ self::class, 'own_route' ],
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
				'args'                => [
					'own' => [
						'type'     => 'boolean',
						'required' => true,
					],
				],
			]
		);
	}

	// GET /roles: i ruoli con il nome tradotto, gli utenti e le capability della scheda che hanno, e ciò che la scheda
	// mostra.
	public static function list(): WP_REST_Response {
		$users    = count_users()['avail_roles'];
		$editable = self::editable();
		$roles    = [];
		foreach ( wp_roles()->roles as $slug => $role ) {
			$active  = array_map( 'strval', array_keys( array_filter( $role['capabilities'] ) ) );
			$roles[] = [
				'id'    => (string) $slug,
				'name'  => translate_user_role( $role['name'] ),
				'users' => (int) ( $users[ $slug ] ?? 0 ),
				'caps'  => array_values( array_intersect( $editable, $active ) ),
				// Quelle che la scheda non cambia, di WordPress o di altri plugin: si vedono e basta.
				'other' => array_values( array_filter( array_diff( $active, $editable, [ 'read' ] ), static fn( string $cap ): bool => ! str_starts_with( $cap, 'level_' ) ) ),
			];
		}
		$switchable = [];
		foreach ( Admin::content_types()['post_types'] as $type ) {
			if ( isset( self::$shared[ $type['name'] ] ) && ! self::reserved( $type['name'] ) ) {
				$switchable[] = [
					'name'  => $type['name'],
					'label' => $type['label'],
					'own'   => in_array( $type['name'], self::own(), true ),
				];
			}
		}
		return new WP_REST_Response(
			[
				'roles'      => $roles,
				// Un oggetto anche se vuoto: [] in JSON sarebbe una lista.
				'types'      => (object) self::types(),
				'switchable' => $switchable,
				'wordpress'  => self::WP,
				'modules'    => (object) self::modules(),
			]
		);
	}

	// Un ruolo nuovo, con le capability di un altro o solo con quella di leggere, come un sottoscrittore.
	public static function create( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$name = trim( sanitize_text_field( (string) $request['name'] ) );
		$slug = sanitize_key( str_replace( '-', '_', sanitize_title( $name ) ) );
		if ( '' === $slug ) {
			return new WP_Error( 'barrio_roles_name', __( 'Write a name with at least one letter or digit.', 'barrio-suite' ), [ 'status' => 400 ] );
		}
		if ( wp_roles()->is_role( $slug ) ) {
			/* translators: %s: identifier of a role, such as shop_editor. */
			return new WP_Error( 'barrio_roles_exists', sprintf( __( 'A role with the same identifier (%s) already exists: choose another name.', 'barrio-suite' ), $slug ), [ 'status' => 409 ] );
		}
		$copy = is_string( $request['copy'] ) ? get_role( $request['copy'] ) : null;
		add_role( $slug, $name, $copy ? $copy->capabilities : [ 'read' => true ] );
		if ( $copy ) {
			Blocks\Module::role( $slug, $copy->name );
		}
		self::author( $slug );
		return new WP_REST_Response( [ 'id' => $slug ], 201 );
	}

	public static function update( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$slug  = (string) $request['role'];
		$role  = get_role( $slug );
		$roles = wp_roles();
		if ( ! $role ) {
			return new WP_Error( 'barrio_roles_missing', __( 'This role no longer exists.', 'barrio-suite' ), [ 'status' => 404 ] );
		}
		if ( 'administrator' === $slug ) {
			return new WP_Error( 'barrio_roles_administrator', __( 'Administrators can always do everything: their role does not change.', 'barrio-suite' ), [ 'status' => 403 ] );
		}
		if ( $request->has_param( 'name' ) ) {
			$name = trim( sanitize_text_field( (string) $request['name'] ) );
			if ( '' === $name ) {
				return new WP_Error( 'barrio_roles_name', __( 'Write a name with at least one letter or digit.', 'barrio-suite' ), [ 'status' => 400 ] );
			}
			// WordPress non ha una funzione per rinominare un ruolo: il nome è nell'opzione dei ruoli.
			$roles->roles[ $slug ]['name'] = $name;
			$roles->role_names[ $slug ]    = $name;
			if ( $roles->use_db ) {
				update_option( $roles->role_key, $roles->roles );
			}
		}
		if ( is_array( $request['caps'] ) ) {
			foreach ( self::editable() as $cap ) {
				$want = in_array( $cap, $request['caps'], true );
				if ( $want !== $role->has_cap( $cap ) ) {
					$want ? $role->add_cap( $cap ) : $role->remove_cap( $cap );
				}
			}
			self::author( $slug );
		}
		return self::list();
	}

	// Tutti o nessuno: un ruolo che non si può eliminare ferma gli altri, con il motivo.
	public static function delete( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$users  = count_users()['avail_roles'];
		$slugs  = array_values( array_unique( array_map( 'strval', (array) $request['roles'] ) ) );
		$errors = [];
		foreach ( $slugs as $slug ) {
			$name  = translate_user_role( wp_roles()->role_names[ $slug ] ?? $slug );
			$count = (int) ( $users[ $slug ] ?? 0 );
			$error = match ( true ) {
				! wp_roles()->is_role( $slug ) => null,
				/* translators: %s: name of a role. */
				'administrator' === $slug => sprintf( __( '%s can always do everything and cannot be deleted.', 'barrio-suite' ), $name ),
				/* translators: %s: name of a role. */
				get_option( 'default_role' ) === $slug => sprintf( __( '%s is the role of new users: choose another one in Settings → General first.', 'barrio-suite' ), $name ),
				/* translators: 1: name of a role; 2: number of users. */
				$count > 0 => sprintf( _n( '%1$s still has %2$s user: give them another role first.', '%1$s still has %2$s users: give them another role first.', $count, 'barrio-suite' ), $name, number_format_i18n( $count ) ),
				default => null,
			};
			if ( $error ) {
				$errors[] = $error;
			}
		}
		if ( $errors ) {
			return new WP_Error( 'barrio_roles_in_use', implode( ' ', $errors ), [ 'status' => 409 ] );
		}
		array_map( 'remove_role', $slugs );
		array_map( [ Blocks\Module::class, 'role' ], $slugs );
		return self::list();
	}

	/**
	 * I permessi propri di un tipo. Accesi, ogni ruolo riceve per il tipo ciò che ha sugli articoli, così non cambia
	 * niente finché non si cambia un livello; spenti, il tipo torna agli articoli e le sue capability si tolgono.
	 */
	public static function own_route( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$type = (string) $request['type'];
		$own  = self::own();
		$on   = (bool) $request['own'];
		if ( $on && ( ! isset( self::$shared[ $type ] ) || self::reserved( $type ) || ! in_array( $type, array_column( Admin::content_types()['post_types'], 'name' ), true ) ) ) {
			return new WP_Error( 'barrio_roles_type', __( 'Only a content type that uses the permissions of Posts can have its own.', 'barrio-suite' ), [ 'status' => 400 ] );
		}
		if ( in_array( $type, $own, true ) === $on ) {
			return self::list();
		}
		$caps = self::created( $type );
		foreach ( get_post_types( [], 'objects' ) as $other ) {
			if ( $on && $other->name !== $type && $other->cap->edit_posts === $caps['edit_posts'] ) {
				/* translators: 1: name of a content type; 2: a capability, such as edit_books. */
				return new WP_Error( 'barrio_roles_taken', sprintf( __( '%1$s already uses the permission %2$s: this content type cannot have its own.', 'barrio-suite' ), $other->labels->name, $caps['edit_posts'] ), [ 'status' => 409 ] );
			}
		}
		$posts   = self::caps_of( 'post' );
		$changed = [];
		foreach ( wp_roles()->role_objects as $slug => $role ) {
			foreach ( array_merge( ...array_values( self::LEVELS ) ) as $key ) {
				if ( ! $on && isset( $role->capabilities[ $caps[ $key ] ] ) ) {
					$role->remove_cap( $caps[ $key ] );
					$changed[ $slug ] = true;
				} elseif ( $on && $role->has_cap( $posts[ $key ] ) ) {
					$role->add_cap( $caps[ $key ] );
					$changed[ $slug ] = true;
				}
			}
		}
		update_option( self::OPTION, $on ? [ ...$own, $type ] : array_values( array_diff( $own, [ $type ] ) ) );
		foreach ( array_keys( $changed ) as $slug ) {
			self::author( (string) $slug );
		}
		return self::list();
	}

	/**
	 * level_1 a un ruolo che scrive almeno un tipo, e a nessun altro: l'editor elenca come autori (who=authors) gli
	 * utenti con user_level, che un ruolo creato qui non avrebbe. WordPress ricalcola user_level quando cambiano il ruolo
	 * o le capability di un utente, non quelle del ruolo: lo si ricalcola per i suoi utenti, pochi alla volta. level_2…
	 * restano com'erano. Solo per un ruolo a cui la scheda ha cambiato qualcosa: gli altri sono di altri plugin.
	 */
	private static function author( string $slug ): void {
		$role = get_role( $slug );
		if ( ! $role || 'administrator' === $slug ) {
			return;
		}
		$writes = (bool) array_filter( self::types(), static fn( array $type ): bool => $role->has_cap( $type['caps']['edit_posts'] ) );
		if ( $writes === $role->has_cap( 'level_1' ) ) {
			return;
		}
		$writes ? $role->add_cap( 'level_1' ) : $role->remove_cap( 'level_1' );
		for ( $page = 1; ; $page++ ) {
			$users = get_users(
				[
					'role'    => $slug,
					'orderby' => 'ID',
					'number'  => 500,
					'paged'   => $page,
				]
			);
			if ( ! $users ) {
				return;
			}
			foreach ( $users as $user ) {
				$user->update_user_level_from_caps();
				// O resterebbero tutti in memoria.
				clean_user_cache( $user );
			}
		}
	}

	// Disinstallando con i dati: le capability dei tipi con i permessi propri (quelle dei moduli le toglie ogni modulo)
	// e level_1 a chi così non scrive più nessun tipo (author(), che qui non lo dà a nessuno). I ruoli creati qui
	// restano, come i contenuti.
	public static function uninstall(): void {
		$caps = [];
		foreach ( self::own() as $type ) {
			$caps = [ ...$caps, ...self::levels( self::created( $type ) )['all'] ];
		}
		foreach ( wp_roles()->role_objects as $slug => $role ) {
			$own = array_intersect( array_map( 'strval', array_keys( $role->capabilities ) ), $caps );
			array_map( [ $role, 'remove_cap' ], $own );
			if ( $own && $role->has_cap( 'level_1' ) ) {
				self::author( (string) $slug );
			}
		}
	}

	/**
	 * Da ogni ruolo, alla disinstallazione di un modulo.
	 *
	 * @param list<string> $caps
	 */
	public static function remove( array $caps ): void {
		foreach ( wp_roles()->role_objects as $role ) {
			array_map( [ $role, 'remove_cap' ], $caps );
		}
	}
}
