<?php

namespace BarrioSuite\Tests\Integration;

use BarrioSuite\Agents\Abilities;
use BarrioSuite\Blocks\Module as Blocks;
use BarrioSuite\Columns\Module as Columns;
use BarrioSuite\Duplicate\Module as Duplicate;
use BarrioSuite\Roles;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;
use WP_User;
use WP_User_Query;

// Barrio → Impostazioni → Ruoli (src/Roles.php): i permessi propri di un tipo che usa quelli degli articoli, i livelli,
// l'elenco chiuso delle capability, i ruoli nuovi, rinominati ed eliminati, e un ruolo che scrive solo il suo tipo.
final class RolesTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->register();
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- il server REST di WordPress.
		unregister_taxonomy( 'cantina' );
		unregister_post_type( 'vino' );
		parent::tear_down();
		self::flush_cache();
		wp_roles()->for_site();
	}

	public function test_own_permissions_start_from_what_each_role_has_on_posts_and_go_away_when_off(): void {
		$this->assertSame( 'edit_posts', get_post_type_object( 'vino' )->cap->edit_posts );
		$this->assertContains( 'vino', array_column( $this->data()['switchable'], 'name' ) );
		$this->assertArrayNotHasKey( 'vino', $this->types(), 'It follows Posts.' );

		$this->assertSame( 200, $this->own( 'vino', true )->get_status() );

		$this->assertSame( [ 'vino' ], get_option( Roles::OPTION ) );
		$keys = [ 'edit_posts', 'delete_posts', 'publish_posts', 'edit_published_posts', 'delete_published_posts', 'edit_others_posts', 'delete_others_posts', 'read_private_posts', 'edit_private_posts', 'delete_private_posts' ];
		foreach ( [ 'administrator', 'editor', 'author', 'contributor', 'subscriber' ] as $slug ) {
			$role = get_role( $slug );
			foreach ( $keys as $key ) {
				$this->assertSame( $role->has_cap( $key ), $role->has_cap( str_replace( 'posts', 'vinos', $key ) ), "{$slug}: {$key}" );
			}
		}
		$this->assertArrayHasKey( 'vino', $this->types(), 'Its levels in the same request.' );
		$this->next_request();
		$type = get_post_type_object( 'vino' );
		$this->assertSame( [ 'edit_vinos', 'edit_others_vinos', true ], [ $type->cap->edit_posts, $type->cap->edit_others_posts, $type->map_meta_cap ] );
		$this->assertSame( 'edit_vinos', get_taxonomy( 'cantina' )->cap->assign_terms, 'Its only taxonomy follows it.' );
		$this->assertSame( 'manage_categories', get_taxonomy( 'cantina' )->cap->manage_terms );

		$this->assertSame( 200, $this->own( 'vino', false )->get_status() );

		$this->assertSame( [], get_option( Roles::OPTION ) );
		$this->assertFalse( get_role( 'editor' )->has_cap( 'edit_vinos' ) );
		$this->assertFalse( get_role( 'administrator' )->has_cap( 'publish_vinos' ) );
		$this->next_request();
		$this->assertSame( 'edit_posts', get_post_type_object( 'vino' )->cap->edit_posts );
		$this->assertSame( 'edit_posts', get_taxonomy( 'cantina' )->cap->assign_terms );
	}

	public function test_a_type_with_its_own_capabilities_is_respected(): void {
		register_post_type(
			'evento',
			[
				'public'          => true,
				'label'           => 'Eventi',
				'capability_type' => 'evento',
				'map_meta_cap'    => true,
			]
		);
		register_post_type(
			'annata',
			[
				'public'       => true,
				'label'        => 'Annate',
				'capabilities' => [ 'create_posts' => 'do_not_allow' ],
			]
		);
		register_post_type(
			'scaffale',
			[
				'public'       => true,
				'label'        => 'Scaffali',
				'capabilities' => [
					'edit_posts'   => 'manage_shop',
					'delete_posts' => 'manage_shop',
				],
			]
		);
		register_post_type(
			'degustazione',
			[
				'public'          => true,
				'label'           => 'Degustazioni',
				'capability_type' => 'vino',
			]
		);

		// Come gli articoli, ma i suoi permessi propri sarebbero edit_plugins e delete_plugins.
		register_post_type(
			'plugin',
			[
				'public' => true,
				'label'  => 'Plugin',
			]
		);

		foreach ( [ 'page', 'evento', 'annata', 'nessuno', 'plugin' ] as $type ) {
			$this->assertSame( 400, $this->own( $type, true )->get_status(), $type );
		}
		$this->assertFalse( get_role( 'contributor' )->has_cap( 'edit_plugins' ) );
		$this->assertSame( 409, $this->own( 'vino', true )->get_status(), 'Its capabilities are those of another type.' );
		$this->assertSame( [], get_option( Roles::OPTION ) );
		$this->assertSame( 'edit_eventos', $this->types()['evento']['caps']['edit_posts'] );
		$this->assertArrayNotHasKey( 'scaffale', $this->types(), 'Its levels would change Posts too.' );
		$this->assertSame( [ 'vino' ], array_values( array_intersect( [ 'vino', 'evento', 'annata', 'page', 'plugin' ], array_column( $this->data()['switchable'], 'name' ) ) ) );
		array_map( 'unregister_post_type', [ 'evento', 'annata', 'scaffale', 'degustazione', 'plugin' ] );
	}

	public function test_the_levels_are_those_of_contributors_authors_and_editors_with_the_caps_of_the_type(): void {
		$types = $this->types();
		$this->assertSame( [ 'edit_pages', 'delete_pages' ], $types['page']['levels']['write'] );
		$this->assertEqualsCanonicalizing( [ 'edit_pages', 'delete_pages', 'publish_pages', 'edit_published_pages', 'delete_published_pages' ], $types['page']['levels']['own'] );
		$this->assertCount( 10, $types['page']['levels']['all'] );
		$this->assertArrayNotHasKey( 'wp_navigation', $types, 'One capability only: no levels.' );
		$this->assertArrayNotHasKey( 'wp_block', $types, 'Synced patterns have the permissions of Posts.' );
		$levels = $types['post']['levels'];
		foreach ( [
			'editor'      => 'all',
			'author'      => 'own',
			'contributor' => 'write',
		] as $slug => $level ) {
			$has = array_keys( array_filter( get_role( $slug )->capabilities ) );
			$this->assertEqualsCanonicalizing( $levels[ $level ], array_intersect( $levels['all'], $has ), $slug );
		}
	}

	public function test_a_role_changes_only_the_caps_of_the_tab_and_keeps_a_custom_set(): void {
		add_role(
			'redattore',
			'Redattore',
			[
				'read'              => true,
				'edit_posts'        => true,
				'edit_others_posts' => true,
				'unfiltered_html'   => true,
				'manage_shop'       => true,
			]
		);
		$this->next_request();
		foreach ( [ 'manage_options', 'install_plugins', 'unfiltered_html', 'edit_users', 'promote_users', 'edit_files', 'read' ] as $cap ) {
			$this->assertSame( 400, $this->request( 'PUT', '/barrio/v1/roles/redattore', [ 'caps' => [ $cap ] ] )->get_status(), $cap );
		}
		$this->assertFalse( get_role( 'redattore' )->has_cap( 'manage_options' ) );
		$caps = $this->role( 'redattore' )['caps'];
		$this->assertEqualsCanonicalizing( [ 'edit_posts', 'edit_others_posts' ], $caps, 'Custom: no level has these two.' );
		$this->assertSame( [ 'unfiltered_html', 'manage_shop' ], $this->role( 'redattore' )['other'], 'Shown, never changed: without read.' );

		$this->request( 'PUT', '/barrio/v1/roles/redattore', [ 'caps' => [ ...$caps, 'upload_files', 'barrio_manage_hours' ] ] );
		$role = get_role( 'redattore' );
		foreach ( [ 'read', 'edit_posts', 'edit_others_posts', 'unfiltered_html', 'manage_shop', 'upload_files', 'barrio_manage_hours' ] as $cap ) {
			$this->assertTrue( $role->has_cap( $cap ), $cap );
		}

		$this->request( 'PUT', '/barrio/v1/roles/redattore', [ 'caps' => [ 'edit_pages' ] ] );
		$this->assertSame( [ 'edit_pages' ], $this->role( 'redattore' )['caps'] );
		$this->assertTrue( get_role( 'redattore' )->has_cap( 'unfiltered_html' ), 'Outside the tab: as it was.' );
		$this->assertTrue( get_role( 'redattore' )->has_cap( 'manage_shop' ) );
	}

	public function test_only_administrators_open_the_tab_and_their_role_never_changes(): void {
		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		get_role( 'editor' )->add_cap( 'barrio_manage_hours' );
		wp_set_current_user( $editor );
		foreach ( [
			[ 'GET', '/barrio/v1/roles', [] ],
			[ 'POST', '/barrio/v1/roles', [ 'name' => 'Capo' ] ],
			[ 'DELETE', '/barrio/v1/roles', [ 'roles' => [ 'author' ] ] ],
			[ 'PUT', '/barrio/v1/roles/editor', [ 'caps' => [ 'list_users' ] ] ],
			[ 'PUT', '/barrio/v1/roles/types/vino', [ 'own' => true ] ],
		] as [ $method, $path, $params ] ) {
			$this->assertSame( 403, $this->request( $method, $path, $params )->get_status(), "{$method} {$path}" );
		}
		$this->assertFalse( get_role( 'editor' )->has_cap( 'list_users' ) );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->assertSame( 403, $this->request( 'PUT', '/barrio/v1/roles/administrator', [ 'caps' => [] ] )->get_status() );
		$this->assertSame( 403, $this->request( 'PUT', '/barrio/v1/roles/administrator', [ 'name' => 'Capo' ] )->get_status() );
		$this->assertTrue( get_role( 'administrator' )->has_cap( 'edit_posts' ) );
		$this->assertSame( 'Administrator', wp_roles()->roles['administrator']['name'] );
		$this->assertSame( 404, $this->request( 'PUT', '/barrio/v1/roles/nessuno', [ 'caps' => [] ] )->get_status() );
	}

	public function test_a_new_role_copies_another_or_only_reads(): void {
		$blocks = [
			'disabled' => [ 'core/html' ],
			'code'     => true,
		];
		update_option( 'barrio_blocks', [ 'roles' => [ 'editor' => $blocks ] ] );
		$created = $this->request(
			'POST',
			'/barrio/v1/roles',
			[
				'name' => 'Redattore libri',
				'copy' => 'editor',
			]
		);
		$this->assertSame( [ 201, [ 'id' => 'redattore_libri' ] ], [ $created->get_status(), $created->get_data() ] );
		$this->assertSame( get_role( 'editor' )->capabilities, get_role( 'redattore_libri' )->capabilities );
		$this->assertSame( 'Redattore libri', wp_roles()->roles['redattore_libri']['name'] );
		$this->assertSame( $blocks, Blocks::settings()['roles']['redattore_libri'], 'With the restrictions of the blocks.' );

		$this->assertSame( 201, $this->request( 'POST', '/barrio/v1/roles', [ 'name' => 'Ospite' ] )->get_status() );
		$this->assertSame( [ 'read' => true ], get_role( 'ospite' )->capabilities );
		$this->assertArrayNotHasKey( 'ospite', Blocks::settings()['roles'] );

		$this->assertSame( 409, $this->request( 'POST', '/barrio/v1/roles', [ 'name' => 'Redattore-libri!' ] )->get_status() );
		$this->assertSame( 400, $this->request( 'POST', '/barrio/v1/roles', [ 'name' => '!?' ] )->get_status() );
		$copy = $this->request(
			'POST',
			'/barrio/v1/roles',
			[
				'name' => 'Capo',
				'copy' => 'administrator',
			]
		);
		$this->assertSame( 400, $copy->get_status(), 'A copy of administrators would look limited here and could do everything.' );
		$this->assertNull( get_role( 'capo' ) );
	}

	public function test_renaming_changes_only_the_name(): void {
		$this->request( 'PUT', '/barrio/v1/roles/editor', [ 'name' => ' Caporedattore ' ] );
		wp_roles()->for_site();
		$this->assertSame( 'Caporedattore', wp_roles()->roles['editor']['name'] );
		$this->assertSame( 'Caporedattore', $this->role( 'editor' )['name'] );
		$this->assertTrue( get_role( 'editor' )->has_cap( 'edit_others_posts' ) );
		$this->assertSame( 400, $this->request( 'PUT', '/barrio/v1/roles/editor', [ 'name' => '   ' ] )->get_status() );
	}

	public function test_a_role_with_users_or_for_new_users_stays(): void {
		add_role( 'vuoto', 'Vuoto', [ 'read' => true ] );
		add_role( 'pieno', 'Pieno', [ 'read' => true ] );
		update_option( 'barrio_blocks', [ 'roles' => array_fill_keys( [ 'vuoto', 'pieno' ], [ 'code' => true ] ) ] );
		self::factory()->user->create( [ 'role' => 'pieno' ] );

		$response = $this->request( 'DELETE', '/barrio/v1/roles', [ 'roles' => [ 'vuoto', 'pieno', 'subscriber', 'administrator' ] ] );

		$this->assertSame( 409, $response->get_status() );
		$message = $response->as_error()->get_error_message();
		foreach ( [ 'Pieno still has 1 user', 'Subscriber is the role of new users', 'Administrator can always do everything' ] as $reason ) {
			$this->assertStringContainsString( $reason, $message );
		}
		$this->assertNotNull( get_role( 'vuoto' ), 'All or nothing.' );
		$this->assertArrayHasKey( 'vuoto', Blocks::settings()['roles'] );

		$this->assertSame( 200, $this->request( 'DELETE', '/barrio/v1/roles', [ 'roles' => [ 'vuoto' ] ] )->get_status() );
		$this->assertNull( get_role( 'vuoto' ) );
		$this->assertNotContains( 'vuoto', array_column( $this->data()['roles'], 'id' ) );
		$this->assertSame( [ 'pieno' ], array_keys( Blocks::settings()['roles'] ), 'Its block restrictions go with it.' );
	}

	// Un ruolo che vede solo i Vini: niente articoli, i vini al suo livello, ovunque.
	public function test_a_role_with_only_its_type_writes_that_type_and_nothing_else(): void {
		$this->own( 'vino', true );
		$this->next_request();
		$this->request( 'POST', '/barrio/v1/roles', [ 'name' => 'Sommelier' ] );
		$caps = [ ...$this->types()['vino']['levels']['own'], 'upload_files', Duplicate::CAP, Columns::CAP ];
		$this->assertSame( 200, $this->request( 'PUT', '/barrio/v1/roles/sommelier', [ 'caps' => $caps ] )->get_status() );
		$term   = self::factory()->term->create( [ 'taxonomy' => 'cantina' ] );
		$others = self::factory()->post->create( [ 'post_type' => 'vino' ] );
		$post   = self::factory()->post->create();
		$media  = self::factory()->attachment->create( [ 'post_author' => get_current_user_id() ] );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'sommelier' ] ) );

		$this->assertFalse( current_user_can( 'edit_posts' ) );
		$this->assertSame( 403, $this->request( 'GET', '/wp/v2/posts', [ 'context' => 'edit' ] )->get_status() );
		$this->assertSame( 403, $this->request( 'POST', '/wp/v2/posts', [ 'title' => 'No' ] )->get_status() );
		$created = $this->request(
			'POST',
			'/wp/v2/vino',
			[
				'title'   => 'Barolo',
				'status'  => 'publish',
				'cantina' => [ $term ],
			]
		);
		$this->assertSame( 201, $created->get_status() );
		$id = $created->get_data()['id'];
		$this->assertSame( [ 'publish', [ $term ] ], [ get_post_status( $id ), wp_get_post_terms( $id, 'cantina', [ 'fields' => 'ids' ] ) ] );
		$this->assertSame( 403, $this->request( 'POST', "/wp/v2/vino/{$others}", [ 'title' => 'Mio' ] )->get_status(), 'Not those of others.' );

		$mine = self::factory()->attachment->create( [ 'post_author' => get_current_user_id() ] );
		$this->assertSame( [ true, true ], [ current_user_can( 'edit_post', $mine ), current_user_can( 'delete_post', $mine ) ], 'The media it uploads, without the permissions of Posts.' );
		$this->assertSame( [ false, false ], [ current_user_can( 'edit_post', $media ), current_user_can( 'delete_post', $media ) ], 'Not the media of others.' );

		$this->assertTrue( Roles::writes() );
		$this->assertSame( 200, $this->request( 'GET', '/barrio/v1/forms' )->get_status(), 'The forms of the block, in the editor of the wines.' );
		$this->assertSame( [ 'vino' ], Abilities::types( true ), 'The AI agents offer only the wines.' );
		$this->assertIsInt( Duplicate::post( $id ) );
		$this->assertInstanceOf( WP_Error::class, Duplicate::post( $post ) );
		$this->assertTrue( Columns::can( 'post/vino' ) );
		$this->assertFalse( Columns::can( 'post/post' ) );
		if ( function_exists( 'graphql' ) ) {
			$this->assertArrayNotHasKey( 'errors', graphql( [ 'query' => '{ hbForms { databaseId title } }' ] ) );
			$this->assertNotEmpty( graphql( [ 'query' => 'mutation { createPost( input: { title: "No" } ) { post { databaseId } } }' ] )['errors'] ?? [] );
		}

		$subscriber = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		( new WP_User( $subscriber ) )->add_cap( 'upload_files' );
		wp_set_current_user( $subscriber );
		$this->assertFalse( Roles::writes() );
		$this->assertSame( 403, $this->request( 'GET', '/barrio/v1/forms' )->get_status() );
		$this->assertFalse( current_user_can( 'edit_post', self::factory()->attachment->create( [ 'post_author' => $subscriber ] ) ), 'Uploading is not enough without a type to write.' );
	}

	// L'editor elenca come autori gli utenti con user_level (who=authors, deprecato ma ancora suo).
	public function test_a_role_that_writes_a_type_is_among_the_authors_of_the_editor(): void {
		$this->setExpectedDeprecated( 'WP_User_Query' );
		$this->own( 'vino', true );
		$this->next_request();
		$this->request( 'POST', '/barrio/v1/roles', [ 'name' => 'Sommelier' ] );
		$user    = self::factory()->user->create( [ 'role' => 'sommelier' ] );
		$authors = fn(): array => array_column(
			$this->request(
				'GET',
				'/wp/v2/users',
				[
					'who'      => 'authors',
					'per_page' => 100,
				]
			)->get_data(),
			'id'
		);
		$level   = static fn(): string => get_user_meta( $user, $GLOBALS['wpdb']->get_blog_prefix() . 'user_level', true );
		$this->assertNotContains( $user, $authors() );

		$this->request( 'PUT', '/barrio/v1/roles/sommelier', [ 'caps' => $this->types()['vino']['levels']['own'] ] );
		$this->assertTrue( get_role( 'sommelier' )->has_cap( 'level_1' ) );
		$this->assertSame( '1', $level(), 'Also for the users the role already has.' );
		$this->assertContains( $user, $authors() );
		$this->assertNotContains( 'level_1', $this->role( 'sommelier' )['caps'], 'Not a permission of the tab.' );

		$this->own( 'vino', false );
		$this->assertFalse( get_role( 'sommelier' )->has_cap( 'level_1' ), 'Without its own permissions the wines are not its own any more.' );
		$this->assertSame( '0', $level() );
		$this->assertNotContains( $user, $authors() );

		// Una copia dell'Editore ha i suoi livelli: senza scrivere perde solo level_1.
		$this->request(
			'POST',
			'/barrio/v1/roles',
			[
				'name' => 'Capo',
				'copy' => 'editor',
			]
		);
		$this->request( 'PUT', '/barrio/v1/roles/capo', [ 'caps' => [] ] );
		$this->assertSame( [ false, true ], [ get_role( 'capo' )->has_cap( 'level_1' ), get_role( 'capo' )->has_cap( 'level_7' ) ] );
	}

	// Il level_1 di un ruolo che un altro plugin ha creato senza permessi di scrittura.
	public function test_a_role_that_the_tab_does_not_change_keeps_its_level(): void {
		$cashier = [
			'read'    => true,
			'level_1' => true,
		];
		add_role( 'cassa', 'Cassa', $cashier );

		$this->own( 'vino', true );
		$this->assertSame( $cashier, get_role( 'cassa' )->capabilities );
		$this->own( 'vino', false );
		$this->assertSame( $cashier, get_role( 'cassa' )->capabilities );
		$this->own( 'vino', true );
		Roles::uninstall();
		$this->assertSame( $cashier, get_role( 'cassa' )->capabilities );
	}

	public function test_the_users_of_a_role_are_read_a_few_at_a_time(): void {
		add_role( 'sommelier', 'Sommelier', [ 'read' => true ] );
		$users   = self::factory()->user->create_many( 3, [ 'role' => 'sommelier' ] );
		$numbers = [];
		add_action(
			'pre_get_users',
			static function ( WP_User_Query $query ) use ( &$numbers ): void {
				$numbers[] = $query->get( 'number' );
				$query->set( 'number', 1 );
			}
		);

		$this->request( 'PUT', '/barrio/v1/roles/sommelier', [ 'caps' => [ 'edit_posts' ] ] );

		$this->assertSame( [ 500 ], array_values( array_unique( $numbers ) ) );
		foreach ( $users as $user ) {
			$this->assertSame( '1', get_user_meta( $user, $GLOBALS['wpdb']->get_blog_prefix() . 'user_level', true ) );
		}
	}

	public function test_a_taxonomy_registered_with_named_keys_follows_its_type(): void {
		$this->own( 'vino', true );
		$this->next_request();
		register_taxonomy( 'vitigno', [ 'type' => 'vino' ] );

		$this->assertSame( 'edit_vinos', get_taxonomy( 'vitigno' )->cap->assign_terms );
		unregister_taxonomy( 'vitigno' );
	}

	public function test_uninstalling_removes_the_caps_of_own_types_and_keeps_the_roles(): void {
		$this->own( 'vino', true );
		add_role(
			'sommelier',
			'Sommelier',
			[
				'read'                 => true,
				'edit_vinos'           => true,
				'barrio_manage_popups' => true,
				'level_1'              => true,
			]
		);
		add_role(
			'copista',
			'Copista',
			[
				'edit_posts' => true,
				'level_1'    => true,
			]
		);
		add_role( 'scrivano', 'Scrivano', [ 'edit_posts' => true ] );
		$user = self::factory()->user->create( [ 'role' => 'sommelier' ] );
		$this->assertSame( '1', get_user_meta( $user, $GLOBALS['wpdb']->get_blog_prefix() . 'user_level', true ) );

		Roles::uninstall();

		$this->assertSame(
			[
				'read'                 => true,
				'barrio_manage_popups' => true,
			],
			get_role( 'sommelier' )->capabilities,
			'Without a type to write, level_1 goes too. Each module removes its own.'
		);
		$this->assertSame( '0', get_user_meta( $user, $GLOBALS['wpdb']->get_blog_prefix() . 'user_level', true ) );
		$this->assertTrue( get_role( 'copista' )->has_cap( 'level_1' ), 'It still writes posts.' );
		$this->assertFalse( get_role( 'scrivano' )->has_cap( 'level_1' ), 'Uninstalling gives level_1 to no one.' );
		$this->assertTrue( get_role( 'editor' )->has_cap( 'level_7' ) );
		$this->assertFalse( get_role( 'administrator' )->has_cap( 'edit_others_vinos' ) );
		$this->assertTrue( get_role( 'administrator' )->has_cap( 'edit_others_posts' ) );
	}

	private function register(): void {
		register_post_type(
			'vino',
			[
				'public'       => true,
				'label'        => 'Vini',
				'show_in_rest' => true,
				'supports'     => [ 'title', 'editor', 'author' ],
			]
		);
		register_taxonomy(
			'cantina',
			'vino',
			[
				'label'        => 'Cantine',
				'show_in_rest' => true,
			]
		);
	}

	// Come alla richiesta dopo: il tipo si registra di nuovo, e le rotte con lui.
	private function next_request(): void {
		unregister_taxonomy( 'cantina' );
		unregister_post_type( 'vino' );
		$this->register();
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- il server REST di WordPress.
	}

	private function own( string $type, bool $own ): WP_REST_Response {
		return $this->request( 'PUT', "/barrio/v1/roles/types/{$type}", [ 'own' => $own ] );
	}

	/** @return array<string, mixed> */
	private function data(): array {
		return $this->request( 'GET', '/barrio/v1/roles' )->get_data();
	}

	/** @return array<string, array<string, mixed>> */
	private function types(): array {
		return (array) $this->data()['types'];
	}

	/** @return array<string, mixed> */
	private function role( string $slug ): array {
		return array_column( $this->data()['roles'], null, 'id' )[ $slug ];
	}

	/** @param array<string, mixed> $params */
	private function request( string $method, string $path, array $params = [] ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $path );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_body_params( $params );
		}
		return rest_do_request( $request );
	}
}
