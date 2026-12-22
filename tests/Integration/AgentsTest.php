<?php

namespace BarrioSuite\Tests\Integration;

use BarrioSuite\Admin;
use BarrioSuite\Agents\Abilities;
use BarrioSuite\Agents\Channel;
use BarrioSuite\Agents\Library;
use BarrioSuite\Agents\Log;
use BarrioSuite\Agents\LogStatus;
use BarrioSuite\Agents\Module;
use BarrioSuite\Agents\ObjectType;
use BarrioSuite\Crypto;
use BarrioSuite\Database\Db;
use BarrioSuite\Forms\Model\Field;
use BarrioSuite\Forms\Model\FormVersion;
use BarrioSuite\Forms\Model\Notification;
use BarrioSuite\Forms\Repository\FormRepository;
use BarrioSuite\I18n;
use BarrioSuite\Modules;
use BarrioSuite\Plugin;
use BarrioSuite\Seo\Module as Seo;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

// Agenti AI: i dati del modulo e le abilità. I vincoli del registro sono in SchemaTest.
final class AgentsTest extends WP_UnitTestCase {

	/** @var list<string> Le copie dei media che c'erano già: uploads è la stessa cartella del sito di prova. */
	private array $kept = [];

	// I meta li toglie WordPress dopo ogni test, e lo schema di un'abilità si legge una volta sola. Senza i gruppi delle
	// estensioni, come quello di barrio-suite-acf con ACF: WordPress rimette gli hook dopo ogni test.
	public function set_up(): void {
		parent::set_up();
		Seo::register_meta();
		remove_all_filters( 'barrio_agents_groups' );
		$this->kept = glob( Library::dir() . '/*', GLOB_ONLYDIR ) ?: [];
	}

	// I ruoli cambiati dai test restano in memoria: si rileggono dal database, tornato com'era.
	public function tear_down(): void {
		unregister_taxonomy( 'genre' );
		unregister_post_type( 'book' );
		parent::tear_down();
		self::flush_cache();
		wp_roles()->for_site();
	}

	public function test_only_administrators_manage_and_use_agents_at_the_start(): void {
		foreach ( [ Module::CAP, Module::CHAT_CAP ] as $cap ) {
			$this->assertTrue( get_role( 'administrator' )->has_cap( $cap ) );
			$this->assertFalse( get_role( 'editor' )->has_cap( $cap ) );
		}
	}

	public function test_the_capability_to_connect_of_the_first_release_leaves_every_role(): void {
		get_role( 'administrator' )->add_cap( 'barrio_use_agents' );
		get_role( 'editor' )->add_cap( 'barrio_use_agents' );

		( require dirname( __DIR__, 2 ) . '/modules/agents/migrations/0008_drop_use_agents.php' )();

		$this->assertFalse( get_role( 'administrator' )->has_cap( 'barrio_use_agents' ) );
		$this->assertFalse( get_role( 'editor' )->has_cap( 'barrio_use_agents' ) );
	}

	public function test_every_switch_is_off_until_chosen_but_web_one_set_for_each_channel(): void {
		$this->assertFalse( get_option( 'barrio_agents' ) );
		$off = [
			'content'    => [
				'read'    => false,
				'write'   => false,
				'publish' => false,
			],
			'media'      => [
				'read'  => false,
				'write' => false,
			],
			'menus'      => [
				'read'  => false,
				'write' => false,
			],
			'appearance' => [
				'read'  => false,
				'write' => false,
			],
			'code'       => [
				'read'  => false,
				'write' => false,
			],
			'seo'        => [
				'read'  => false,
				'write' => false,
			],
			'forms'      => [
				'read'  => false,
				'write' => false,
			],
			'popups'     => [
				'read'  => false,
				'write' => false,
			],
			'banners'    => [
				'read'  => false,
				'write' => false,
			],
			'hours'      => [
				'read'  => false,
				'write' => false,
			],
			'company'    => [
				'read'  => false,
				'write' => false,
			],
			'chatbot'    => [
				'read'  => false,
				'write' => false,
			],
			'analytics'  => [ 'read' => false ],
			'site'       => [ 'read' => false ],
		];
		$this->assertSame(
			[
				'mcp'  => $off,
				'chat' => $off + [ 'web' => [ 'search' => true ] ],
			],
			Module::settings(),
			'Web, the searches of the chat, is on until turned off.'
		);

		update_option(
			'barrio_agents',
			[
				'chat' => [
					'content' => [
						'read'  => true,
						'write' => true,
					],
				],
			]
		);
		$this->assertSame(
			[
				'read'    => true,
				'write'   => true,
				'publish' => false,
			],
			Module::settings()['chat']['content']
		);
		$this->assertFalse( Module::settings()['chat']['media']['read'] );
		$this->assertFalse( Module::settings()['mcp']['content']['read'], 'Each channel has its own switches.' );
		$this->assertTrue( Module::settings()['chat']['web']['search'], 'On also where the switches were saved before it.' );

		update_option( 'barrio_agents', [ 'chat' => [ 'web' => [ 'search' => false ] ] ] );
		$this->assertFalse( Module::settings()['chat']['web']['search'] );
		$this->assertTrue( rest_validate_value_from_schema( Module::settings(), Module::schema() ), 'What the page reads, it saves.' );
	}

	/** @return array<string, array{array<string, mixed>}> */
	public static function invalid_settings(): array {
		return [
			'unknown channel'         => [ [ 'claude' => [ 'site' => [ 'read' => true ] ] ] ],
			'groups without channel'  => [ [ 'site' => [ 'read' => true ] ] ],
			'unknown group'           => [ [ 'mcp' => [ 'users' => [ 'read' => true ] ] ] ],
			'publish outside content' => [ [ 'chat' => [ 'media' => [ 'publish' => true ] ] ] ],
			'writing the site'        => [ [ 'mcp' => [ 'site' => [ 'write' => true ] ] ] ],
			'switch not a boolean'    => [ [ 'chat' => [ 'seo' => [ 'read' => 'maybe' ] ] ] ],
			'group not an object'     => [ [ 'mcp' => [ 'forms' => true ] ] ],
			'channel not an object'   => [ [ 'chat' => true ] ],
			'web for mcp'             => [ [ 'mcp' => [ 'web' => [ 'search' => true ] ] ] ],
			'reading the web'         => [ [ 'chat' => [ 'web' => [ 'read' => true ] ] ] ],
		];
	}

	/**
	 * @dataProvider invalid_settings
	 * @param array<string, mixed> $settings
	 */
	public function test_the_schema_refuses_unknown_groups_and_switches( array $settings ): void {
		$this->assertWPError( rest_validate_value_from_schema( $settings, Module::schema() ) );
	}

	public function test_the_schema_accepts_every_switch_and_any_subset(): void {
		$this->assertTrue( rest_validate_value_from_schema( self::all(), Module::schema() ) );
		$this->assertTrue( rest_validate_value_from_schema( [ 'chat' => [ 'content' => [ 'publish' => false ] ] ], Module::schema() ) );
		$this->assertTrue( rest_validate_value_from_schema( [ 'chat' => [ 'web' => [ 'search' => false ] ] ], Module::schema() ) );
		$this->assertTrue( rest_validate_value_from_schema( [ 'mcp' => [] ], Module::schema() ) );
		$this->assertTrue( rest_validate_value_from_schema( [], Module::schema() ) );
	}

	public function test_every_ability_calls_a_route_that_exists_with_its_args(): void {
		$this->admin();
		$routes = rest_get_server()->get_routes();
		foreach ( Abilities::rows() as $name => $row ) {
			$this->assertLessThanOrEqual( 64, strlen( Abilities::CATEGORY . "-{$name}" ), "{$name}: MCP tool names stop at 64 characters." );
			$this->assertArrayHasKey( $row['group'], Module::groups(), $name );
			$input = Abilities::input( $row );
			if ( isset( $row['route'] ) ) {
				$this->assertArrayHasKey( $row['route'], $routes, $name );
				$this->assertArrayHasKey( $row['method'] ?? 'GET', array_merge( ...array_column( $routes[ $row['route'] ], 'methods' ) ), $name );
				foreach ( $row['args'] ?? [] as $arg ) {
					$this->assertArrayHasKey( $arg, $input['properties'], "{$name}: {$arg}" );
				}
			}
			$this->assertArrayNotHasKey( 'roles', $input['properties'] ?? [], "{$name}: the permissions stay in the admin." );
			$this->assertDoesNotMatchRegularExpression( '/"required":(true|false)|"properties":\[\]/', (string) wp_json_encode( $input ), "{$name}: JSON Schema wants required as a list and properties as an object." );
			$ability = wp_get_ability( Abilities::CATEGORY . "/{$name}" );
			$this->assertNotNull( $ability, $name );
			$this->assertSame( 'GET' === ( $row['method'] ?? 'GET' ) || 'read' === ( $row['toggle'] ?? null ), $ability->get_meta_item( 'annotations' )['readonly'], $name );
			$this->assertFalse( $ability->get_meta_item( 'show_in_rest' ), "{$name}: only our MCP server shows it." );
		}
	}

	public function test_a_module_turned_off_takes_its_abilities_with_it(): void {
		$this->assertArrayHasKey( 'seo-list-redirects', Abilities::rows() );
		update_option( Modules::OPTION, [ 'seo', 'popups' ] );

		$names = array_keys( Abilities::rows() );
		$this->assertEmpty( preg_grep( '/^(seo|popups)-/', $names ) );
		$this->assertContains( 'banners-list', $names, 'Banners are a group of their own.' );
		$this->assertContains( 'content-list', $names );
	}

	public function test_an_ability_needs_a_user_and_its_group_turned_on(): void {
		wp_set_current_user( 0 );
		$this->switch( 'site' );
		$this->assertSame( 'ability_invalid_permissions', $this->run_ability( 'site-get' )->get_error_code(), 'Without a user.' );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$this->assertSame( 'ability_invalid_permissions', $this->run_ability( 'content-list', [ 'type' => 'page' ] )->get_error_code(), 'With the group off.' );
		$site = $this->run_ability( 'site-get' );
		$this->assertContains( 'agents', $site['modules'] );
		$this->assertSame( wp_timezone_string(), $site['timezone'] );
		$this->assertSame( [ wp_get_current_user()->roles, false ], [ $site['roles'], $site['publish'] ], 'Who the AI acts as, and whether Publish is on.' );
		$this->assertSame( [ [ 'barrio-suite/site-get', 'ok', 'Get the site' ] ], $this->log( 'ability', 'status', 'summary' ), 'Calls stopped before running leave no row.' );

		$home = self::factory()->post->create(
			[
				'post_type'  => 'page',
				'post_title' => 'Benvenuti',
			]
		);
		update_option( 'page_on_front', $home );
		$this->assertSame( [ 'posts', null, null ], array_values( array_intersect_key( $this->run_ability( 'site-get' ), array_flip( [ 'show_on_front', 'page_on_front', 'page_for_posts' ] ) ) ), 'With the latest posts the pages do not count.' );
		update_option( 'show_on_front', 'page' );
		$site = $this->run_ability( 'site-get' );
		$this->assertSame(
			[
				'page',
				[
					'id'    => $home,
					'title' => 'Benvenuti',
				],
				null,
			],
			[ $site['show_on_front'], $site['page_on_front'], $site['page_for_posts'] ],
			'The home page as in the Reading settings.'
		);
	}

	public function test_each_channel_takes_its_capability_and_its_switches(): void {
		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor );
		update_option( 'barrio_agents', [ 'chat' => [ 'site' => [ 'read' => true ] ] ] );
		$chat = fn( string $name, array $input = [] ): mixed => Abilities::through( Channel::Chat, fn(): mixed => $this->run_ability( $name, $input ) );

		$this->assertSame( 'ability_invalid_permissions', $this->run_ability( 'site-get' )->get_error_code(), 'On for the chat only.' );
		$this->assertSame( 'ability_invalid_permissions', $chat( 'site-get' )->get_error_code(), 'Without barrio_use_chat.' );
		$this->assertSame( [], Abilities::enabled( Channel::Mcp ) );
		$this->assertSame( [ 'barrio-suite/site-get' ], Abilities::enabled( Channel::Chat ) );

		wp_get_current_user()->add_cap( Module::CHAT_CAP );
		$this->assertIsArray( $chat( 'site-get' ) );
		$this->assertSame( Channel::Mcp, Abilities::channel(), 'Back to MCP after the chat.' );

		$page = self::factory()->post->create( [ 'post_type' => 'page' ] );
		update_option(
			'barrio_agents',
			[
				'mcp'  => [
					'site'    => [ 'read' => true ],
					'content' => [
						'read'  => true,
						'write' => true,
					],
				],
				'chat' => [
					'content' => [
						'read'    => true,
						'write'   => true,
						'publish' => true,
					],
				],
			]
		);
		$this->assertIsArray( $this->run_ability( 'site-get' ) );
		$update = $this->page( $page ) + [ 'title' => [ 'raw' => 'Chi siamo' ] ];
		$this->assertSame( 'barrio_agents_published', $this->run_ability( 'content-update', $update )->get_error_code(), 'Publish is on for the chat only.' );
		$this->assertSame( 'Chi siamo', $chat( 'content-update', $update )['title']['raw'] );
		$this->assertSame(
			[
				[ 'chat', 'barrio-suite/site-get', 'ok' ],
				[ 'mcp', 'barrio-suite/site-get', 'ok' ],
				[ 'mcp', 'barrio-suite/content-update', 'denied' ],
				[ 'chat', 'barrio-suite/content-update', 'ok' ],
			],
			$this->log( 'channel', 'ability', 'status' )
		);
	}

	public function test_the_route_of_the_module_decides_and_a_refusal_is_logged(): void {
		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor );
		$this->switch( 'seo' );

		$error = $this->run_ability( 'seo-list-redirects' );
		$this->assertSame( 403, $error->get_error_data()['status'] ?? null, 'Without barrio_manage_seo.' );
		$this->assertStringContainsString( 'an administrator can give it', $error->get_error_message(), 'What to tell the user.' );

		wp_get_current_user()->add_cap( 'barrio_manage_seo' );
		$this->assertSame( 0, $this->run_ability( 'seo-list-redirects' )['total'] );
		$this->assertSame( 403, $this->run_ability( 'seo-get-settings' )->get_error_data()['status'] ?? null, 'The settings stay for administrators.' );
		$this->assertSame(
			[
				[ (string) $editor, 'barrio-suite/seo-list-redirects', 'denied' ],
				[ (string) $editor, 'barrio-suite/seo-list-redirects', 'ok' ],
				[ (string) $editor, 'barrio-suite/seo-get-settings', 'denied' ],
			],
			$this->log( 'user_id', 'ability', 'status' )
		);
	}

	/** @return array<string, array{string, array<string, mixed>}> */
	public static function invalid_inputs(): array {
		return [
			'content without its type'  => [ 'content-get', [ 'id' => 1 ] ],
			'media as a content'        => [
				'content-get',
				[
					'type' => 'attachment',
					'id'   => 1,
				],
			],
			'id 0'                      => [
				'content-get',
				[
					'type' => 'page',
					'id'   => 0,
				],
			],
			'a field of the route kept' => [
				'content-list',
				[
					'type'     => 'page',
					'per_page' => 100,
				],
			],
			'an unknown field'          => [ 'site-get', [ 'secret' => true ] ],
			'redirect code outside'     => [ 'seo-list-redirects', [ 'code' => 999 ] ],
			'terms without taxonomy'    => [ 'content-terms', [] ],
			'a taxonomy not in REST'    => [ 'content-terms', [ 'taxonomy' => 'post_format' ] ],
			'popup without its id'      => [ 'popups-get', [] ],
		];
	}

	/**
	 * @dataProvider invalid_inputs
	 * @param array<string, mixed> $input
	 */
	public function test_the_input_follows_the_schema_of_the_route( string $name, array $input ): void {
		$this->admin();
		$this->assertSame( 'ability_invalid_input', $this->run_ability( $name, $input )->get_error_code() );
	}

	public function test_lists_come_20_at_a_time_without_the_rendered_copies(): void {
		$this->admin();
		self::factory()->post->create_many( 25, [ 'post_type' => 'page' ] );
		$id = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_status'  => 'draft',
				'post_content' => '<!-- wp:paragraph --><p>Chi siamo</p><!-- /wp:paragraph -->',
			]
		);

		$page = $this->run_ability(
			'content-list',
			[
				'type' => 'page',
				'page' => 2,
			]
		);
		$this->assertSame( [ 5, 25, 2 ], [ count( $page['items'] ), $page['total'], $page['pages'] ] );
		$this->assertSame(
			1,
			$this->run_ability(
				'content-list',
				[
					'type'   => 'page',
					'status' => [ 'draft' ],
				]
			)['total']
		);

		$content = $this->run_ability(
			'content-get',
			[
				'type' => 'page',
				'id'   => $id,
			]
		);
		$this->assertSame( '<!-- wp:paragraph --><p>Chi siamo</p><!-- /wp:paragraph -->', $content['content']['raw'] );
		$this->assertArrayNotHasKey( 'rendered', $content['content'] );
		$this->assertArrayNotHasKey( '_links', $content );
		$this->assertSame( [ 'post', (string) $id ], array_slice( $this->log( 'object_type', 'object_id' ), -1 )[0] );
	}

	// Con context=edit il core toglie da un elenco ciò che l'utente non può modificare, ma lo contava nel totale.
	public function test_an_author_lists_only_their_contents_and_media_with_their_total(): void {
		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		$author = self::factory()->user->create( [ 'role' => 'author' ] );
		foreach ( [ 'publish', 'draft' ] as $status ) {
			self::factory()->post->create_many(
				2,
				[
					'post_author' => $editor,
					'post_status' => $status,
				]
			);
		}
		$draft = self::factory()->post->create(
			[
				'post_author' => $author,
				'post_status' => 'draft',
			]
		);
		self::factory()->attachment->create(
			[
				'post_author' => $editor,
				'file'        => 'altro.jpg',
			]
		);
		$file = self::factory()->attachment->create(
			[
				'post_author' => $author,
				'file'        => 'mio.jpg',
			]
		);
		update_option( 'barrio_agents', [ 'mcp' => array_fill_keys( [ 'content', 'media' ], [ 'read' => true ] ) ] );
		$drafts = [
			'type'   => 'post',
			'status' => [ 'draft' ],
		];
		wp_set_current_user( $author );

		$list = $this->run_ability( 'content-list', $drafts );
		$this->assertSame( [ [ $draft ], 1, 1 ], [ array_column( $list['items'], 'id' ), $list['total'], $list['pages'] ], 'Not the drafts of others.' );
		$this->assertSame( 0, $this->run_ability( 'content-list', [ 'type' => 'post' ] )['total'], 'Nor what others published.' );
		$media = $this->run_ability( 'media-list' );
		$this->assertSame( [ [ $file ], 1 ], [ array_column( $media['items'], 'id' ), $media['total'] ] );

		wp_set_current_user( $editor );
		$this->assertSame( 3, $this->run_ability( 'content-list', $drafts )['total'], 'Who edits the contents of others lists them all.' );
	}

	public function test_title_content_and_excerpt_go_as_text_too_as_in_the_rest_api(): void {
		$this->admin();
		$text = '<!-- wp:paragraph --><p>Chi siamo</p><!-- /wp:paragraph -->';
		$page = $this->run_ability(
			'content-create',
			[
				'type'    => 'page',
				'title'   => 'Chi siamo',
				'content' => $text,
				'excerpt' => 'Una libreria',
			]
		);
		$this->assertSame( [ 'Chi siamo', $text, 'Una libreria' ], [ $page['title']['raw'], $page['content']['raw'], $page['excerpt']['raw'] ] );

		$this->assertSame( 'Noi', $this->run_ability( 'content-update', $this->page( $page['id'] ) + [ 'title' => 'Noi' ] )['title']['raw'] );
		$this->undo_last( 'content-update' );
		$this->assertSame( 'Chi siamo', get_post_field( 'post_title', $page['id'] ) );
		$this->assertSame( 'Noi', $this->run_ability( 'content-update', $this->page( $page['id'] ) + [ 'title' => [ 'raw' => 'Noi' ] ] )['title']['raw'], 'Still as raw.' );
		$this->assertSame( 'ability_invalid_input', $this->run_ability( 'content-update', $this->page( $page['id'] ) + [ 'title' => 5 ] )->get_error_code() );
	}

	// Su WhatsApp la chat passa alla lingua dell'utente: la lingua principale, in cui si salvano popup e banner, resta del sito.
	public function test_the_language_of_the_site_stays_when_the_chat_takes_the_user_language(): void {
		$site              = $GLOBALS['locale'];
		$GLOBALS['locale'] = 'it_IT'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- il sito in italiano.
		switch_to_locale( 'en_US' );

		$this->assertSame( 'en_US', get_locale() );
		$this->assertSame( [ 'it' ], I18n::languages() );
		$this->assertSame( 'it_IT', I18n::locale( 'it' ) );

		restore_previous_locale();
		$GLOBALS['locale'] = $site; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- il locale di prima.
	}

	public function test_with_more_languages_contents_and_menus_take_one(): void {
		$rows = Abilities::rows();
		$this->assertArrayNotHasKey( 'lang', Abilities::input( $rows['content-list'] )['properties'] );
		add_filter( 'barrio_languages', static fn(): array => [ 'it', 'en' ] );

		$this->assertSame( [ 'it', 'en' ], Abilities::input( $rows['content-list'] )['properties']['lang']['enum'] );
		$this->assertSame( [ 'it', 'en' ], Abilities::input( $rows['menus-list'] )['properties']['lang']['enum'] );
		$this->assertArrayHasKey( 'lang', Abilities::input( $rows['content-terms'] )['properties'] );
		$this->assertArrayNotHasKey( 'lang', Abilities::input( $rows['content-get'] )['properties'], 'An id is already of one language.' );
	}

	public function test_a_result_too_long_for_the_client_is_an_error_but_not_a_write(): void {
		$this->admin();
		$id   = self::factory()->post->create( [ 'post_content' => str_repeat( 'a', Abilities::MAX_CHARS ) ] );
		$post = [
			'type' => 'post',
			'id'   => $id,
		];

		$this->assertSame( 'barrio_agents_too_long', $this->run_ability( 'content-get', $post )->get_error_code() );
		$this->assertSame( [ 'error', 'post', (string) $id ], $this->log( 'status', 'object_type', 'object_id' )[0] );

		$saved = $this->run_ability( 'content-update', $post + [ 'excerpt' => [ 'raw' => 'Breve' ] ] );
		$this->assertSame( [ $id, 'Breve' ], [ $saved['id'], get_post_field( 'post_excerpt', $id ) ] );
		$this->assertArrayNotHasKey( 'content', $saved );
		$this->assertSame( 'ok', $this->log( 'status' )[1][0] );

		$accents = self::factory()->post->create( [ 'post_content' => str_repeat( 'è', (int) ( Abilities::MAX_CHARS / 2 ) ) ] );
		$this->assertIsArray(
			$this->run_ability(
				'content-get',
				[
					'type' => 'post',
					'id'   => $accents,
				]
			),
			'The limit counts characters, not the escapes of JSON.'
		);
	}

	public function test_the_blocks_are_the_ones_the_role_can_use(): void {
		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor );
		$this->switch( 'content' );
		$names = static fn( array $blocks ): array => array_column( $blocks, 'name' );

		$this->assertContains( 'core/quote', $names( $this->run_ability( 'content-blocks' ) ) );
		update_option( 'barrio_blocks', [ 'roles' => [ 'editor' => [ 'disabled' => [ 'core/quote' ] ] ] ] );
		$blocks = $this->run_ability( 'content-blocks' );
		$this->assertNotContains( 'core/quote', $names( $blocks ) );
		$this->assertContains( 'core/paragraph', $names( $blocks ) );
		$this->assertSame( [ 'name', 'title', 'description', 'parent' ], array_keys( $blocks[0] ) );
	}

	public function test_the_log_keeps_90_days_until_the_plugin_is_deactivated(): void {
		Log::add( 'barrio-suite/site-get', LogStatus::Ok, 'Get the site' );
		Db::query( 'UPDATE ' . Db::table( 'agents_log' ) . " SET created_at = '2000-01-01'" );
		Log::add( 'barrio-suite/site-get', LogStatus::Ok, 'Get the site' );
		wp_clear_scheduled_hook( Log::CRON );
		Log::schedule();
		$this->assertSame( 'daily', wp_get_scheduled_event( Log::CRON )->schedule ?? null );

		do_action( 'barrio_agents_purge' );
		$this->assertCount( 1, $this->log( 'id' ) );
		Plugin::deactivate();
		$this->assertFalse( wp_next_scheduled( Log::CRON ) );
	}

	public function test_contents_are_born_drafts_and_only_publish_touches_what_is_online(): void {
		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor );
		$this->switch( 'content' );
		$text = [ 'raw' => '<!-- wp:paragraph --><p>Chi siamo</p><!-- /wp:paragraph -->' ];
		$this->assertSame( 'ability_invalid_permissions', $this->run_ability( 'content-create', [ 'type' => 'page' ] )->get_error_code(), 'Reading only.' );

		$this->switch( 'content', 'write' );
		$page = $this->run_ability(
			'content-create',
			[
				'type'    => 'page',
				'title'   => [ 'raw' => 'Chi siamo' ],
				'content' => $text,
			]
		);
		$this->assertSame( [ 'draft', $text['raw'] ], [ $page['status'], $page['content']['raw'] ] );
		$this->assertSame(
			'ability_invalid_input',
			$this->run_ability(
				'content-create',
				[
					'type'   => 'page',
					'status' => 'publish',
				]
			)->get_error_code()
		);
		$this->assertSame( 'ability_invalid_permissions', $this->run_ability( 'content-publish', $this->page( $page['id'] ) )->get_error_code() );
		$this->assertSame( 'Chi siamo noi', $this->run_ability( 'content-update', $this->page( $page['id'] ) + [ 'title' => [ 'raw' => 'Chi siamo noi' ] ] )['title']['raw'], 'A draft changes with write.' );

		$online = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_content' => 'Prima',
			]
		);
		$this->assertSame( 403, $this->run_ability( 'content-update', $this->page( $online ) + [ 'content' => [ 'raw' => 'Dopo' ] ] )->get_error_data()['status'] ?? null );
		$this->assertSame( 403, $this->run_ability( 'content-trash', $this->page( $online ) )->get_error_data()['status'] ?? null );
		$this->assertSame( [ 'publish', 'Prima' ], [ get_post_status( $online ), get_post_field( 'post_content', $online ) ] );

		$this->switch( 'content', 'write', 'publish' );
		$this->run_ability( 'content-update', $this->page( $online ) + [ 'content' => [ 'raw' => 'Dopo' ] ] );
		$this->assertSame( 'Dopo', get_post_field( 'post_content', $online ) );
		$this->assertContains( 'Prima', wp_list_pluck( wp_get_post_revisions( $online ), 'post_content' ), 'The revisions undo it.' );
		$this->assertSame( 'publish', $this->run_ability( 'content-publish', $this->page( $page['id'] ) )['status'] );
		$this->run_ability( 'content-trash', $this->page( $online ) );
		$this->assertSame( 'trash', get_post_status( $online ), 'In the trash, not deleted.' );

		$this->assertSame(
			[
				[ 'barrio-suite/content-create', 'ok', (string) $page['id'] ],
				[ 'barrio-suite/content-update', 'ok', (string) $page['id'] ],
				[ 'barrio-suite/content-update', 'denied', (string) $online ],
				[ 'barrio-suite/content-trash', 'denied', (string) $online ],
				[ 'barrio-suite/content-update', 'ok', (string) $online ],
				[ 'barrio-suite/content-publish', 'ok', (string) $page['id'] ],
				[ 'barrio-suite/content-trash', 'ok', (string) $online ],
			],
			$this->log( 'ability', 'status', 'object_id' )
		);
	}

	public function test_every_change_to_a_content_is_undone(): void {
		$this->admin();
		$page = $this->run_ability(
			'content-create',
			[
				'type'    => 'page',
				'title'   => [ 'raw' => 'Chi siamo' ],
				'content' => [ 'raw' => 'Prima' ],
			]
		)['id'];
		$this->run_ability(
			'content-update',
			$this->page( $page ) + [
				'title'      => [ 'raw' => 'Chi siamo noi' ],
				'menu_order' => 3,
			]
		);
		$this->assertSame( 'Chi siamo noi', get_the_title( $page ) );
		$content = get_post_field( 'post_content', $page );

		$this->undo_last();
		$this->assertSame( [ 'Chi siamo', 0 ], [ get_the_title( $page ), get_post_field( 'menu_order', $page ) ] );
		$this->assertSame( $content, get_post_field( 'post_content', $page ), 'Only the fields written go back.' );
		$this->run_ability( 'content-publish', $this->page( $page ) );
		$this->undo_last();
		$this->assertSame( 'draft', get_post_status( $page ) );

		$this->run_ability( 'content-publish', $this->page( $page ) );
		$this->run_ability( 'content-trash', $this->page( $page ) );
		$this->assertSame( 'trash', get_post_status( $page ) );
		$this->undo_last();
		$this->assertSame( [ 'publish', 'chi-siamo' ], [ get_post_status( $page ), get_post_field( 'post_name', $page ) ], 'Back online, with its address.' );

		$this->run_ability( 'seo-update-meta', $this->page( $page ) + [ 'meta' => [ '_barrio_seo_description' => 'Chi siamo, in breve' ] ] );
		$this->undo_last();
		$this->assertSame( '', get_post_meta( $page, '_barrio_seo_description', true ) );
		$this->undo_last( 'content-create' );
		$this->assertSame( 'trash', get_post_status( $page ), 'What the AI created goes to the trash.' );

		$draft = self::factory()->post->create(
			[
				'post_type'     => 'page',
				'post_status'   => 'draft',
				'post_password' => 'segreta',
			]
		);
		$this->assertSame( '', get_post_field( 'post_name', $draft ) );
		$this->assertArrayNotHasKey( 'password', $this->run_ability( 'content-get', $this->page( $draft ) ), 'A secret, like the others.' );
		$this->run_ability( 'content-trash', $this->page( $draft ) );
		$this->undo_last();
		$this->assertSame( [ 'draft', '' ], [ get_post_status( $draft ), get_post_field( 'post_name', $draft ) ], 'Not the address of the trash.' );

		$error = $this->run_ability( 'content-update', $this->page( $draft ) + [ 'tags' => [ 1 ] ] );
		$this->assertSame( 'barrio_agents_fields', $error->get_error_code(), 'The route would drop it without a word.' );
		$this->assertStringContainsString( 'tags', $error->get_error_message() );
	}

	public function test_undoing_the_trash_puts_the_comments_back_in_their_state(): void {
		$this->admin();
		$page     = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$approved = self::factory()->comment->create( [ 'comment_post_ID' => $page ] );
		$pending  = self::factory()->comment->create(
			[
				'comment_post_ID'  => $page,
				'comment_approved' => '0',
			]
		);
		$this->run_ability( 'content-trash', $this->page( $page ) );
		$this->assertSame( 'post-trashed', get_comment( $approved )->comment_approved );
		$this->undo_last();
		$this->assertSame( [ 'publish', 'approved', 'unapproved' ], [ get_post_status( $page ), wp_get_comment_status( $approved ), wp_get_comment_status( $pending ) ] );
		$this->assertSame( [], array_values( preg_grep( '/^_wp_trash_meta/', array_keys( get_post_meta( $page ) ) ) ) );
	}

	public function test_an_undo_that_wordpress_strips_of_its_code_says_so(): void {
		$this->admin();
		if ( is_multisite() ) {
			// Lì solo un super admin ha unfiltered_html.
			grant_super_admin( get_current_user_id() );
			kses_init();
		}
		$admin  = get_current_user_id();
		$author = self::factory()->user->create( [ 'role' => 'author' ] );
		$map    = '<!-- wp:html --><iframe src="https://maps.example/"></iframe><!-- /wp:html -->';
		$id     = self::factory()->post->create(
			[
				'post_status'  => 'draft',
				'post_author'  => $author,
				'post_content' => $map,
			]
		);
		$undo   = function ( int $user ) use ( $id ): array {
			$this->assertIsArray(
				$this->run_ability(
					'content-update',
					[
						'type'    => 'post',
						'id'      => $id,
						'content' => '<!-- wp:paragraph --><p>Dove siamo</p><!-- /wp:paragraph -->',
					]
				)
			);
			wp_set_current_user( $user );
			return $this->undo( $this->log_id( 'content-update' ) )->get_data();
		};

		$this->assertArrayNotHasKey( 'notice', $undo( $admin ) );
		$this->assertSame( $map, get_post_field( 'post_content', $id ) );
		wp_set_current_user( $author );
		$this->assertStringContainsString( 'iframe', $undo( $author )['notice'] ?? '' );
		$this->assertSame( '<!-- wp:html --><!-- /wp:html -->', get_post_field( 'post_content', $id ) );
	}

	public function test_a_scheduled_content_goes_online_now_and_undo_schedules_it_again(): void {
		$this->admin();
		$date = '2099-05-04 09:30:00';
		$page = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'future',
				'post_date'   => $date,
			]
		);
		$this->assertSame( 'publish', $this->run_ability( 'content-publish', $this->page( $page ) )['status'] );
		$this->assertSame( 'publish', get_post_status( $page ) );
		$this->undo_last();
		$this->assertSame( [ 'future', $date ], [ get_post_status( $page ), get_post_field( 'post_date', $page ) ] );
	}

	// WordPress 6.9 non ferma le eccezioni di un'abilità, e in ogni versione salterebbe la riga del registro.
	public function test_an_exception_during_a_write_is_an_error_in_the_log(): void {
		$this->admin();
		$page   = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$fail   = static fn(): never => throw new \RuntimeException( 'Altro plugin rotto' );
		add_action( 'save_post_page', $fail );
		$result = Abilities::execute( 'content-update', Abilities::rows()['content-update'], $this->page( $page ) + [ 'title' => [ 'raw' => 'Chi siamo' ] ] );
		$this->assertSame( 'barrio_agents_exception', is_wp_error( $result ) ? $result->get_error_code() : null );
		$this->assertStringContainsString( 'Altro plugin rotto', $result->get_error_message() );
		$this->assertSame( 'Chi siamo', get_the_title( $page ), 'Written all the same.' );
		[ $status, $summary, $object ] = $this->log( 'status', 'summary', 'object_id' )[0];
		$this->assertSame( [ 'error', (string) $page ], [ $status, $object ] );
		$this->assertStringContainsString( 'Altro plugin rotto', $summary );
	}

	public function test_the_chat_offers_a_write_only_to_who_could_do_it(): void {
		$rows   = Abilities::rows();
		$usable = static fn( string ...$names ): array => array_map( static fn( string $name ): bool => Abilities::usable( $rows[ $name ] ), $names );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertSame( [ false, false, true ], $usable( 'menus-move-item', 'menus-remove-item', 'media-update' ), 'Menus are for who edits the theme options.' );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'author' ] ) );
		$this->assertSame( [ true, true ], $usable( 'content-create-term', 'media-delete' ), 'Tags, even without the categories.' );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'contributor' ] ) );
		$this->assertSame( [ false, false, false, true, true ], $usable( 'media-update', 'media-replace', 'media-delete', 'content-update', 'content-get' ), 'Their drafts, not the media.' );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$this->assertSame( [ false, false, false ], $usable( 'content-update', 'content-trash', 'content-create-term' ) );
	}

	public function test_a_small_change_replaces_only_its_pieces_and_undo_puts_back_the_whole_text(): void {
		$this->admin();
		$text    = '<!-- wp:paragraph --><p>Aperti dal lunedì al venerdì.</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>Il sabato siamo chiusi.</p><!-- /wp:paragraph -->';
		$page    = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_status'  => 'draft',
				'post_content' => $text,
			]
		);
		$replace = fn( array $input ): mixed => $this->run_ability( 'content-update', $this->page( $page ) + $input );
		$pairs   = static fn( string ...$pieces ): array => [
			'replace' => array_map(
				static fn( array $pair ): array => array_combine( [ 'old', 'new' ], $pair ),
				array_chunk( $pieces, 2 )
			),
		];

		$once = str_replace( 'venerdì', 'sabato', $text );
		$this->assertSame( $once, $replace( $pairs( 'venerdì', 'sabato' ) )['content']['raw'] );
		$twice = str_replace( 'Il sabato siamo chiusi.', 'La domenica e i festivi siamo chiusi.', $once );
		$this->assertSame( $twice, $replace( $pairs( 'Il sabato siamo chiusi.', 'La domenica siamo chiusi.', 'domenica', 'domenica e i festivi' ) )['content']['raw'], 'In order: the second pair reads the text left by the first.' );

		$this->assertStringStartsWith( 'Replacement 2: its old text appears 0 times', $replace( $pairs( 'Aperti', 'Chiusi', 'giovedì', 'sabato' ) )->get_error_message() );
		$this->assertStringStartsWith( 'Replacement 1: its old text appears 4 times', $replace( $pairs( 'wp:paragraph', 'wp:heading' ) )->get_error_message() );
		$this->assertSame( 'barrio_agents_replace', $replace( $pairs( 'Aperti', 'Chiusi' ) + [ 'content' => [ 'raw' => 'Chiusi' ] ] )->get_error_code() );
		$this->assertSame( 'ability_invalid_input', $replace( $pairs( '', 'Chiusi' ) )->get_error_code() );
		$this->assertSame( $twice, get_post_field( 'post_content', $page ), 'Nothing written.' );

		$this->assertSame(
			[ 'ok', 'ok', 'error', 'error', 'error' ],
			array_column( $this->log( 'status' ), 0 ),
			'The schema refuses an empty old before the log.'
		);
		[ $first, $second ] = array_map( 'intval', array_column( $this->log( 'id' ), 0 ) );
		$this->assertSame( 200, $this->undo( $second )->get_status() );
		$this->assertSame( $once, get_post_field( 'post_content', $page ) );
		$this->assertSame( 200, $this->undo( $first )->get_status() );
		$this->assertSame( $text, get_post_field( 'post_content', $page ) );
	}

	public function test_contents_take_the_terms_of_every_taxonomy_of_their_type(): void {
		$this->admin();
		$news  = self::factory()->category->create( [ 'name' => 'Notizie' ] );
		$found = $this->run_ability(
			'content-terms',
			[
				'taxonomy' => 'categories',
				'search'   => 'Notiz',
			]
		);
		$this->assertSame( [ $news, 'Notizie' ], [ $found['items'][0]['id'], $found['items'][0]['name'] ] );
		$this->assertSame( 1, $found['total'] );
		$tag = $this->run_ability(
			'content-create-term',
			[
				'taxonomy' => 'tags',
				'name'     => 'Pizza',
			]
		)['id'];
		$this->assertSame( 'post_tag', get_term( $tag )->taxonomy );

		$post = $this->run_ability(
			'content-create',
			[
				'type'       => 'post',
				'title'      => [ 'raw' => 'Aperti a Natale' ],
				'categories' => [ $news ],
				'tags'       => [ $tag ],
			]
		)['id'];
		$this->assertSame( [ [ $news ], [ $tag ] ], [ wp_get_post_categories( $post ), wp_get_post_tags( $post, [ 'fields' => 'ids' ] ) ] );
		$this->run_ability(
			'content-update',
			[
				'type'       => 'post',
				'id'         => $post,
				'categories' => [ (int) get_option( 'default_category' ) ],
			]
		);
		$this->undo_last();
		$this->assertSame( [ $news ], wp_get_post_categories( $post ) );
		$this->undo_last( 'content-create-term' );
		$this->assertNull( get_term( $tag ), 'Terms have no trash.' );

		register_post_type(
			'book',
			[
				'public'       => true,
				'show_in_rest' => true,
			]
		);
		register_taxonomy(
			'genre',
			'book',
			[
				'show_in_rest' => true,
				'rest_base'    => 'genres',
				'hierarchical' => true,
			]
		);
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- il server REST di WordPress.
		// Lo schema delle abilità registrate si legge una volta sola: le righe di adesso.
		$rows = Abilities::rows();
		$this->assertSame( [ 'categories', 'tags', 'genres' ], array_values( array_diff( Abilities::input( $rows['content-terms'] )['properties']['taxonomy']['enum'], [ 'product_brand', 'product_cat', 'product_tag' ] ) ), 'By the name of their field in contents.' );
		$this->assertArrayHasKey( 'genres', Abilities::input( $rows['content-create'] )['properties'] );
		$crime = Abilities::execute(
			'content-create-term',
			$rows['content-create-term'],
			[
				'taxonomy' => 'genres',
				'name'     => 'Giallo',
			]
		)['id'];
		$book  = Abilities::execute(
			'content-create',
			$rows['content-create'],
			[
				'type'   => 'book',
				'genres' => [ $crime ],
			]
		)['id'];
		$this->assertSame( [ $crime ], wp_get_object_terms( $book, 'genre', [ 'fields' => 'ids' ] ) );
		$this->undo_last( 'content-create-term' );
		$this->assertNull( get_term( $crime ) );
	}

	public function test_extensions_add_their_groups_and_tools(): void {
		add_filter(
			'barrio_agents_groups',
			static fn( array $groups ): array => $groups + [
				'shop'    => [
					'label'    => 'Shop',
					'switches' => [ 'read', 'write' ],
					'help'     => [ 'read' => 'Reads the orders.' ],
				],
				'content' => [
					'label'    => 'Altro',
					'switches' => [ 'read' ],
				],
			]
		);
		add_filter(
			'barrio_agents_rows',
			static fn( array $rows ): array => $rows + [
				'shop-list-orders' => [
					'group'       => 'shop',
					'label'       => 'List orders',
					'description' => 'Lists the orders.',
					'execute'     => static fn(): array => [],
				],
				'users-list'       => [
					'group'       => 'users',
					'label'       => 'List users',
					'description' => 'Lists the users.',
					'route'       => '/wp/v2/users',
				],
			]
		);

		$this->assertSame( [ 'read', 'write', 'publish' ], Module::groups()['content'], 'The groups of the module stay as they are.' );
		$this->assertSame(
			[
				'read'  => false,
				'write' => false,
			],
			Module::settings()['chat']['shop']
		);
		$this->assertTrue( rest_validate_value_from_schema( [ 'mcp' => [ 'shop' => [ 'write' => true ] ] ], Module::schema() ) );
		$this->assertSame( [ 'List orders' ], Abilities::tools()['shop']['read'] );
		$this->assertArrayNotHasKey( 'users-list', Abilities::rows(), 'A tool of a group that is not there is left out.' );
		update_option( 'barrio_agents', [ 'mcp' => [ 'shop' => [ 'read' => true ] ] ] );
		$this->assertSame( [ 'barrio-suite/shop-list-orders' ], Abilities::enabled( Channel::Mcp ) );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$data = $this->rest( 'GET', '/barrio/v1/agents' )->get_data();
		$this->assertSame( 'Shop', $data['labels']['shop'] );
		$this->assertSame( [ 'read' => 'Reads the orders.' ], $data['help']['shop'], 'What its switches allow, under them.' );
		$this->assertSame( [ 'search' => [] ], $data['tools']['web'], 'Web of the chat has its functions, not tools.' );
	}

	public function test_media_come_from_a_public_address_and_only_with_the_types_of_wordpress(): void {
		$this->admin();
		$safe = [];
		$tmp  = [];
		add_filter(
			'pre_http_request',
			static function ( mixed $pre, array $args, string $url ) use ( &$safe, &$tmp ): array {
				$safe[] = $args['reject_unsafe_urls'];
				$tmp[]  = $args['filename'];
				$php    = str_ends_with( $url, '/shell' );
				file_put_contents( (string) $args['filename'], $php ? '<?php echo 1;' : (string) base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- un PNG di un pixel, nel file come con stream.
				return [
					'headers'  => [ 'content-type' => $php ? 'application/x-php' : 'image/png; charset=binary' ],
					'body'     => '',
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
					'cookies'  => [],
					'filename' => null,
				];
			},
			10,
			3
		);

		$media = $this->run_ability(
			'media-upload',
			[
				'url'      => 'https://example.org/photos/shop?w=800',
				'alt_text' => 'Il negozio',
			]
		);
		$this->assertSame( [ 'image/png', 'Il negozio' ], [ $media['mime_type'], $media['alt_text'] ] );
		$this->assertStringEndsWith( '/shop.png', (string) get_attached_file( $media['id'] ), 'The extension from the Content-Type.' );
		$this->assertSame( [ true ], $safe, 'No addresses of the internal network.' );
		$this->assertSame(
			'Il negozio sotto casa',
			$this->run_ability(
				'media-update',
				[
					'id'       => $media['id'],
					'alt_text' => 'Il negozio sotto casa',
				]
			)['alt_text']
		);
		$this->undo_last();
		$this->assertSame( 'Il negozio', get_post_meta( $media['id'], '_wp_attachment_image_alt', true ) );
		$this->assertWPError( $this->run_ability( 'media-upload', [ 'url' => 'https://example.org/shell' ] ) );
		$this->assertSame( 'ability_invalid_input', $this->run_ability( 'media-upload', [ 'url' => 'file:///etc/passwd' ] )->get_error_code() );
		$this->assertSame( [ 'ok', 'post', (string) $media['id'] ], $this->log( 'status', 'object_type', 'object_id' )[0] );
		$downloads = count( $safe );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$this->assertSame( 'rest_cannot_create', $this->run_ability( 'media-upload', [ 'url' => 'https://example.org/photos/shop' ] )->get_error_code() );
		$this->assertCount( $downloads, $safe, 'Who cannot upload makes the site download nothing.' );
		$this->admin();

		add_filter( 'upload_size_limit', static fn(): int => 10 );
		$this->assertSame( 'barrio_agents_too_big', $this->run_ability( 'media-upload', [ 'url' => 'https://example.org/photos/shop' ] )->get_error_code() );
		remove_all_filters( 'upload_size_limit' );
		$this->assertCount( 3, $tmp );
		$this->assertSame( [], array_filter( $tmp, 'file_exists' ), 'The downloads leave no file behind.' );
		remove_all_filters( 'pre_http_request' );
		add_filter( 'pre_http_request', static fn(): WP_Error => new WP_Error( 'http_request_failed', 'cURL error 6' ) );
		$this->assertSame( 'barrio_agents_download', $this->run_ability( 'media-upload', [ 'url' => 'https://example.org/photos/shop' ] )->get_error_code() );
		remove_all_filters( 'pre_http_request' );
		add_filter(
			'pre_http_request',
			static fn(): array => [
				'headers'  => [],
				'body'     => 'Not found',
				'response' => [ 'code' => 404 ],
				'cookies'  => [],
			]
		);
		$this->assertSame( 'barrio_agents_download', $this->run_ability( 'media-upload', [ 'url' => 'https://example.org/photos/shop' ] )->get_error_code() );

		$file = (string) get_attached_file( $media['id'] );
		$this->undo_last( 'media-upload' );
		$this->assertNull( get_post( $media['id'] ) );
		$this->assertFileDoesNotExist( $file, 'Undoing an upload deletes the file.' );
	}

	public function test_media_are_replaced_and_deleted_after_a_copy_that_undo_puts_back(): void {
		$this->admin();
		$page  = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$image = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg', $page );
		$png   = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/test-image.png' );
		$photo = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/2004-07-22-DSC_0008.jpg' );
		$file  = (string) get_attached_file( $image );
		$md5   = md5_file( $file );
		$sizes = wp_get_attachment_metadata( $image )['sizes'];
		update_post_meta( $image, '_wp_attachment_image_alt', 'Colza' );
		set_post_thumbnail( $page, $image );
		update_post_meta( $page, 'copertina', (string) $image );
		update_post_meta( $page, 'galleria', [ (string) $png, (string) $image ] );
		$post = self::factory()->post->create( [ 'post_content' => '<!-- wp:image {"id":' . $image . ',"sizeSlug":"medium"} --><figure class="wp-block-image size-medium"><img src="' . wp_get_attachment_image_url( $image, 'medium' ) . '" class="wp-image-' . $image . '"/></figure><!-- /wp:image -->' ] );
		update_post_meta( $post, '_barrio_seo_image', $image );
		$link = self::factory()->post->create( [ 'post_content' => '<a href="' . wp_get_attachment_url( $image ) . '">Foto</a>' ] );
		self::factory()->post->create( [ 'post_content' => 'wp-image-' . $image . '0 ' . str_replace( '.jpg', '-2.jpg', (string) wp_get_attachment_url( $image ) ) ] );
		self::factory()->post->create(
			[
				'post_content' => '<a href="' . wp_get_attachment_url( $image ) . '">Foto</a>',
				'post_status'  => 'trash',
			]
		);

		$this->assertSame(
			[
				[ $page, [ 'featured_media', 'copertina', 'galleria' ] ],
				[ $post, [ 'content', '_barrio_seo_image' ] ],
				[ $link, [ 'content' ] ],
			],
			array_map( static fn( array $item ): array => [ $item['id'], $item['where'] ], $this->run_ability( 'media-usage', [ 'id' => $image ] ) ),
			'Not another id or file with the same start, nor the trash.'
		);

		// Con un media della libreria, come un allegato della chat: si copia senza scaricarlo.
		add_filter( 'pre_http_request', static fn(): never => throw new \LogicException( 'No download.' ) );
		$replaced = $this->run_ability(
			'media-replace',
			[
				'id'  => $image,
				'url' => wp_get_attachment_url( $photo ),
			]
		);
		$this->assertSame( [ $image, 'Colza' ], [ $replaced['id'], $replaced['alt_text'] ] );
		$this->assertSame( $file, get_attached_file( $image ), 'With the same type, the same address.' );
		$this->assertSame( md5_file( (string) get_attached_file( $photo ) ), md5_file( $file ) );
		$this->assertFileDoesNotExist( dirname( $file ) . '/' . $sizes['medium']['file'] );
		$this->assertStringEndsWith( '-200x300.jpg', wp_get_attachment_metadata( $image )['sizes']['medium']['file'], 'The sizes are made again.' );
		$this->assertCount( 1, $this->copies() );
		$this->undo_last( 'media-replace' );
		$this->assertSame( [ $file, $md5, $sizes ], [ get_attached_file( $image ), md5_file( $file ), wp_get_attachment_metadata( $image )['sizes'] ] );
		$this->assertFileExists( dirname( $file ) . '/' . $sizes['medium']['file'] );
		$this->assertSame( [], $this->copies(), 'The copy goes after Undo.' );

		$this->run_ability(
			'media-replace',
			[
				'id'  => $image,
				'url' => wp_get_attachment_url( $png ),
			]
		);
		$this->assertSame( [ substr( $file, 0, -3 ) . 'png', 'image/png' ], [ get_attached_file( $image ), get_post_mime_type( $image ) ], 'Another type, the same name.' );
		$this->assertFileDoesNotExist( $file );
		$this->undo_last( 'media-replace' );
		$this->assertSame( [ $file, 'image/jpeg' ], [ get_attached_file( $image ), get_post_mime_type( $image ) ] );
		$this->assertFileDoesNotExist( substr( $file, 0, -3 ) . 'png' );

		$title = get_the_title( $image );
		$this->assertTrue( $this->run_ability( 'media-delete', [ 'id' => $image ] )['deleted'] );
		$this->assertNull( get_post( $image ) );
		$this->assertFileDoesNotExist( $file );
		$this->assertSame( '', get_post_meta( $page, '_thumbnail_id', true ) );
		$this->undo_last( 'media-delete' );
		$this->assertSame( [ $title, $page, 'Colza' ], [ get_the_title( $image ), wp_get_post_parent_id( $image ), get_post_meta( $image, '_wp_attachment_image_alt', true ) ], 'The same id.' );
		$this->assertSame( [ $md5, $sizes ], [ md5_file( $file ), wp_get_attachment_metadata( $image )['sizes'] ] );
		$this->assertSame( (string) $image, get_post_meta( $page, '_thumbnail_id', true ) );
		$this->assertSame( 404, $this->rest( 'POST', '/barrio/v1/agents/copies/' . str_repeat( 'a', 32 ) )->get_status() );

		// Una scrittura che non riesce non lascia la copia, e non tocca il file.
		remove_all_filters( 'pre_http_request' );
		add_filter(
			'pre_http_request',
			static function ( mixed $pre, array $args ): array {
				file_put_contents( $args['filename'], '<?php echo 1;' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				return [
					'headers'  => [ 'content-type' => 'application/x-php' ],
					'body'     => '',
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
					'cookies'  => [],
					'filename' => $args['filename'],
				];
			},
			10,
			2
		);
		$this->assertSame(
			'barrio_agents_replace',
			$this->run_ability(
				'media-replace',
				[
					'id'  => $image,
					'url' => 'https://example.org/shell',
				]
			)->get_error_code()
		);
		$author = self::factory()->user->create( [ 'role' => 'author' ] );
		wp_set_current_user( $author );
		$this->assertSame( 403, $this->run_ability( 'media-delete', [ 'id' => $image ] )->get_error_data()['status'] );
		remove_all_filters( 'pre_http_request' );
		add_filter( 'pre_http_request', fn() => $this->fail( 'A media file of others is not downloaded.' ) );
		$this->assertSame(
			403,
			$this->run_ability(
				'media-replace',
				[
					'id'  => $image,
					'url' => 'https://example.org/altra.jpg',
				]
			)->get_error_data()['status']
		);
		$this->assertSame( [ [ 'error' ], [ 'denied' ], [ 'denied' ] ], array_slice( $this->log( 'status' ), -3 ) );
		$this->assertSame( [ $md5, [] ], [ md5_file( $file ), $this->copies() ] );

		// Chi non ha caricato il media e non modifica quelli degli altri non lo rimette dalla copia, che il server non serve.
		$this->admin();
		$this->run_ability( 'media-delete', [ 'id' => $png ] );
		$copy = '/barrio/v1/agents/copies/' . wp_basename( $this->copies()[0] );
		$this->assertFileExists( Library::dir() . '/.htaccess' );
		wp_set_current_user( $author );
		$this->assertSame( 403, $this->rest( 'POST', $copy )->get_status() );

		// Un altro media ha preso il nome rimasto libero: Annulla non lo sovrascrive, e resta da fare.
		$this->admin();
		$twin = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/test-image.png' );
		$this->assertSame( 409, $this->undo( $this->log_id( 'media-delete' ) )->get_status() );
		$this->assertNull( get_post( $png ) );
		wp_delete_attachment( $twin, true );
		$this->undo_last( 'media-delete' );
		$this->assertSame( 'attachment', get_post_type( $png ) );

		// Senza nessun file da copiare non si elimina.
		$empty = self::factory()->attachment->create( [ 'file' => 'non-sul-disco.jpg' ] );
		$this->assertSame( 'barrio_agents_copy', $this->run_ability( 'media-delete', [ 'id' => $empty ] )->get_error_code() );
		$this->assertSame( [ 'attachment', [] ], [ get_post_type( $empty ), $this->copies() ] );

		// Le copie restano quanto il registro.
		$this->run_ability( 'media-delete', [ 'id' => $image ] );
		touch( $this->copies()[0], time() - 91 * DAY_IN_SECONDS ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch
		do_action( 'barrio_agents_purge' );
		$this->assertSame( [], $this->copies() );
		wp_delete_attachment( $png, true );
		wp_delete_attachment( $photo, true );
	}

	public function test_a_deleted_media_file_comes_back_with_its_terms(): void {
		$this->admin();
		register_taxonomy( 'genre', 'attachment' );
		$image = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/test-image.png' );
		wp_set_object_terms( $image, 'Vetrina', 'genre' );
		$this->run_ability( 'media-delete', [ 'id' => $image ] );
		$this->undo_last();
		$this->assertSame( [ 'Vetrina' ], wp_get_object_terms( $image, 'genre', [ 'fields' => 'names' ] ) );
		wp_delete_attachment( $image, true );
	}

	public function test_a_document_is_replaced_and_put_back_without_warnings(): void {
		$this->admin();
		$pdf  = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/wordpress-gsoc-flyer.pdf' );
		$new  = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/test-alpha.pdf' );
		$file = (string) get_attached_file( $pdf );
		$md5  = md5_file( $file );

		$this->assertIsArray(
			$this->run_ability(
				'media-replace',
				[
					'id'  => $pdf,
					'url' => wp_get_attachment_url( $new ),
				]
			)
		);
		$this->assertSame( md5_file( (string) get_attached_file( $new ) ), md5_file( $file ) );
		$this->undo_last( 'media-replace' );
		$this->assertSame( $md5, md5_file( $file ) );
		wp_delete_attachment( $pdf, true );
		wp_delete_attachment( $new, true );
	}

	public function test_images_without_alternative_text_are_listed_and_generated_with_the_permissions_of_alt_text(): void {
		$this->google();
		update_option( 'barrio_ai', [ 'model' => 'publishers/google/models/gemini-test' ] );
		add_filter(
			'pre_http_request',
			static fn( mixed $pre, array $args, string $url ): array => [
				'headers'  => [],
				'body'     => (string) wp_json_encode( str_contains( $url, 'oauth2' ) ? [ 'access_token' => 'ya29.test' ] : [ 'candidates' => [ [ 'content' => [ 'parts' => [ [ 'text' => '{"alt":"Un campo di colza"}' ] ] ] ] ] ] ),
				'response' => [ 'code' => 200 ],
				'cookies'  => [],
			],
			10,
			3
		);
		[ $editor, $author, $contributor ] = array_map( fn( string $role ): int => self::factory()->user->create( [ 'role' => $role ] ), [ 'editor', 'author', 'contributor' ] );
		wp_set_current_user( $editor );
		$missing = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$written = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		update_post_meta( $written, '_wp_attachment_image_alt', 'Colza' );
		$this->switch( 'media' );
		$this->assertSame( [ 'List images without alternative text', 'Generate alternative text' ], array_slice( Abilities::tools()['media']['read'], -2 ), 'Generating saves nothing: Update a media file does.' );
		$this->assertTrue( wp_get_ability( Abilities::CATEGORY . '/media-generate-alt' )->get_meta_item( 'annotations' )['readonly'] );

		$this->assertSame( [ $missing ], array_column( $this->run_ability( 'media-missing-alt' )['rows'], 'id' ) );
		$this->assertSame(
			[
				'alt'   => 'Un campo di colza',
				'title' => '',
			],
			$this->run_ability( 'media-generate-alt', [ 'id' => $missing ] )
		);
		$this->assertSame( '', get_post_meta( $missing, '_wp_attachment_image_alt', true ) );
		$this->assertSame(
			[
				[ 'barrio-suite/media-missing-alt', 'ok', null ],
				[ 'barrio-suite/media-generate-alt', 'ok', null ],
			],
			$this->log( 'ability', 'status', 'revert' ),
			'Nothing to undo.'
		);

		wp_set_current_user( $author );
		$this->assertTrue( Abilities::usable( Abilities::rows()['media-generate-alt'] ), 'The chat offers it: the image decides at the call.' );
		$this->assertSame( 'rest_forbidden', $this->run_ability( 'media-generate-alt', [ 'id' => $missing ] )->get_error_code(), 'Only the images they can edit.' );
		$this->assertSame( 'barrio_alt_not_image', $this->run_ability( 'media-generate-alt', [ 'id' => $written + 1000 ] )->get_error_code() );

		wp_set_current_user( $contributor );
		foreach ( [ 'media-missing-alt', 'media-generate-alt' ] as $name ) {
			$this->assertFalse( Abilities::usable( Abilities::rows()[ $name ] ), "{$name}: only who uploads files." );
		}

		update_option( Modules::OPTION, [ 'alt' ] );
		$this->assertEmpty( preg_grep( '/-alt$/', array_keys( Abilities::rows() ) ) );
		$this->assertArrayHasKey( 'media-list', Abilities::rows() );
		wp_delete_attachment( $missing, true );
		wp_delete_attachment( $written, true );
	}

	public function test_menu_items_are_added_moved_and_removed(): void {
		$this->admin();
		$menu  = wp_create_nav_menu( 'Principale' );
		$page  = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$about = $this->run_ability(
			'menus-add-item',
			[
				'menus'     => $menu,
				'type'      => 'post_type',
				'object'    => 'page',
				'object_id' => $page,
			]
		);
		$added = $this->log_id();
		$link  = $this->run_ability(
			'menus-add-item',
			[
				'menus' => $menu,
				'type'  => 'custom',
				'title' => 'Prenota',
				'url'   => 'https://example.org/prenota',
			]
		);
		$this->run_ability(
			'menus-move-item',
			[
				'id'     => $link['id'],
				'parent' => $about['id'],
			]
		);
		$items = wp_get_nav_menu_items( $menu );
		$this->assertSame( [ 'post_type', 'custom' ], array_column( $items, 'type' ) );
		$this->assertSame( [ (string) $page, 'Prenota' ], [ (string) $items[0]->object_id, $items[1]->title ] );
		$this->assertSame( (string) $about['id'], (string) $items[1]->menu_item_parent );

		$this->undo_last();
		$this->assertSame( '0', (string) wp_get_nav_menu_items( $menu )[1]->menu_item_parent );

		$this->run_ability( 'menus-remove-item', [ 'id' => $link['id'] ] );
		$this->assertCount( 1, wp_get_nav_menu_items( $menu ) );
		$this->assertSame( 'page', get_post_type( $page ), 'The content stays.' );
		$this->undo_last();
		$items = wp_get_nav_menu_items( $menu );
		$this->assertSame( [ $link['id'], 'Prenota', 'https://example.org/prenota' ], [ $items[1]->ID, $items[1]->title, $items[1]->url ], 'Back, with its id.' );

		$this->assertSame( 200, $this->undo( $added )->get_status() );
		$this->assertSame( [ 'custom' ], array_column( wp_get_nav_menu_items( $menu ), 'type' ) );
	}

	public function test_undoing_a_change_to_a_menu_keeps_its_levels_and_the_order_of_items_made_by_code(): void {
		global $wpdb;
		$this->admin();
		$menu  = wp_create_nav_menu( 'Principale' );
		$add   = static fn( string $title, int $parent_id = 0 ): int => wp_update_nav_menu_item(
			$menu,
			0,
			[
				'menu-item-title'     => $title,
				'menu-item-url'       => 'https://example.org/',
				'menu-item-status'    => 'publish',
				'menu-item-parent-id' => $parent_id,
			]
		);
		$about = $add( 'Chi siamo' );
		$team  = $add( 'Squadra', $about );
		$wpdb->update( $wpdb->posts, [ 'menu_order' => 0 ], [ 'ID' => $about ] );
		clean_post_cache( $about );
		$tree = static fn(): array => array_map( static fn( object $item ): array => [ (int) $item->ID, $item->title, (int) $item->menu_item_parent, (int) get_post_field( 'menu_order', $item->ID ) ], wp_get_nav_menu_items( $menu ) );
		$was  = $tree();
		$this->assertSame( [ [ $about, 'Chi siamo', 0, 0 ], [ $team, 'Squadra', $about, 2 ] ], $was );

		$this->run_ability( 'menus-remove-item', [ 'id' => $about ] );
		$this->undo_last();
		$this->assertSame( $was, $tree() );

		$this->run_ability(
			'menus-move-item',
			[
				'id'         => $about,
				'menu_order' => 5,
			]
		);
		$this->undo_last();
		$this->assertSame( $was, $tree() );
	}

	/** @return array<string, array{string, string, array<string, mixed>}> */
	public static function settings_changes(): array {
		return [
			'SEO'     => [
				'seo-update-settings',
				'/barrio/v1/seo/settings',
				[
					'title' => [
						'separator' => '|',
						'order'     => 'site_page',
					],
				],
			],
			'hours'   => [
				'hours-update',
				'/barrio/v1/hours',
				[
					'week' => array_replace(
						array_fill( 1, 7, [] ),
						[
							1 => [
								[
									'open'  => '09:00',
									'close' => '13:00',
								],
							],
						]
					),
				],
			],
			'company' => [ 'company-update', '/barrio/v1/company', [ 'name' => 'Pizzeria da Mario' ] ],
		];
	}

	/**
	 * @dataProvider settings_changes
	 * @param array<string, mixed> $change
	 */
	public function test_settings_changes_are_undone( string $name, string $route, array $change ): void {
		$this->admin();
		$get    = static fn(): array => rest_do_request( new WP_REST_Request( 'GET', $route ) )->get_data();
		$before = $get();
		$this->assertSame( 'ability_invalid_input', $this->run_ability( $name, $change + [ 'roles' => [ 'editor' => [] ] ] )->get_error_code(), 'The permissions stay in the admin.' );
		$this->assertIsArray( $this->run_ability( $name, $change ) );
		$this->assertNotSame( $before, $get() );

		$revert = json_decode( (string) Db::var( 'SELECT revert FROM ' . Db::table( 'agents_log' ) . ' ORDER BY id DESC LIMIT 1' ), true );
		$this->assertSame( [ 'PUT', $route ], array_slice( $revert[0], 0, 2 ) );
		$this->assertEqualsCanonicalizing( array_keys( Abilities::input( Abilities::rows()[ $name ] )['properties'] ), array_keys( $revert[0][2] ), 'Only what the AI writes.' );
		$this->undo_last();
		$this->assertEquals( $before, $get() );
	}

	public function test_who_edits_the_opening_hours_undoes_their_change_without_being_an_administrator(): void {
		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor );
		$this->switch( 'hours', 'write' );
		$week = static fn(): array => rest_do_request( new WP_REST_Request( 'GET', '/barrio/v1/hours' ) )->get_data()['week'];
		$was  = $week();

		$this->assertIsArray( $this->run_ability( 'hours-update', self::settings_changes()['hours'][2] ) );
		$this->assertNotSame( $was, $week() );
		$this->undo_last();
		$this->assertSame( $was, $week(), 'The source goes back as it was: not a change for administrators.' );
	}

	public function test_the_texts_of_the_chatbot_are_added_and_changed_with_undo_and_documents_stay_as_they_are(): void {
		$this->admin();
		$sources = Db::table( 'chatbot_sources' );
		$page    = self::factory()->post->create( [ 'post_type' => 'page' ] );
		Db::query( "INSERT INTO {$sources} (type, post_id, lang, created_at, updated_at) VALUES ('post', {$page}, 'it', NOW(), NOW())" );
		Db::query( "INSERT INTO {$sources} (type, title, content, file, page, created_at, updated_at) VALUES ('file', 'Listino', 'Pizza 8 euro', '" . md5( 'listino' ) . ".pdf', 1, NOW(), NOW())" );
		$document = (int) Db::var( "SELECT MAX(id) FROM {$sources}" );
		$this->assertSame( [ $document ], array_column( $this->run_ability( 'chatbot-list' ), 'id' ), 'The contents of the site have the tools of the contents.' );

		$text = $this->run_ability(
			'chatbot-create',
			[
				'title'   => 'Consegne',
				'content' => 'Consegniamo a domicilio a Torino dalle 19 alle 22.',
			]
		);
		$this->assertSame( [ 'text', null, true ], [ $text['type'], $text['lang'], $text['is_enabled'] ], 'For all the languages, on at once.' );
		$this->assertSame( 'ability_invalid_input', $this->run_ability( 'chatbot-create', [ 'title' => 'Vuoto' ] )->get_error_code() );

		$this->run_ability(
			'chatbot-update',
			[
				'id'      => $text['id'],
				'content' => 'Consegniamo a domicilio a Torino dalle 19 alle 23.',
			]
		);
		$this->assertSame( 'Consegniamo a domicilio a Torino dalle 19 alle 23.', $this->run_ability( 'chatbot-get', [ 'id' => $text['id'] ] )['content'] );
		$this->undo_last( 'chatbot-update' );
		$this->assertSame( 'Consegniamo a domicilio a Torino dalle 19 alle 22.', $this->run_ability( 'chatbot-get', [ 'id' => $text['id'] ] )['content'] );

		$this->assertSame(
			'barrio_agents_not_text',
			$this->run_ability(
				'chatbot-update',
				[
					'id'      => $document,
					'content' => 'Pizza 9 euro',
				]
			)->get_error_code()
		);
		$this->assertSame( 'Pizza 8 euro', $this->run_ability( 'chatbot-get', [ 'id' => $document ] )['content'] );
		$this->assertSame(
			'barrio_agents_not_text',
			$this->run_ability(
				'chatbot-update',
				[
					'id'      => (int) Db::var( "SELECT id FROM {$sources} WHERE post_id = {$page}" ),
					'content' => 'Pizza 9 euro',
				]
			)->get_error_code(),
			'Nor a content of the site.'
		);

		$this->undo_last( 'chatbot-create' );
		$this->assertSame( 404, $this->rest( 'GET', "/barrio/v1/chatbot/sources/{$text['id']}" )->get_status() );
	}

	public function test_of_a_linked_document_the_agents_change_only_the_context_and_turn_it_on_and_off(): void {
		$this->admin();
		$sources = Db::table( 'chatbot_sources' );
		$page    = self::factory()->post->create(
			[
				'post_type'  => 'page',
				'post_title' => 'Ristorante',
			]
		);
		$menu    = self::factory()->attachment->create_object(
			[
				'file'           => 'menu.pdf',
				'post_mime_type' => 'application/pdf',
				'post_title'     => 'Menu',
			]
		);
		Db::query( "INSERT INTO {$sources} (type, post_id, lang, created_at, updated_at) VALUES ('post', {$page}, 'it', NOW(), NOW())" );
		$source = (int) Db::var( "SELECT MAX(id) FROM {$sources}" );
		Db::query( "INSERT INTO {$sources} (type, post_id, lang, content, context, created_at, updated_at) VALUES ('link', {$menu}, 'it', 'Pizza 8 euro', 'Il menu.', NOW(), NOW())" );
		$link = (int) Db::var( "SELECT MAX(id) FROM {$sources}" );
		Db::query( 'INSERT INTO ' . Db::table( 'chatbot_links' ) . " (source_id, link_id) VALUES ({$source}, {$link})" );

		$this->assertSame( [ [ $link, 'link', 'Menu' ] ], array_map( static fn( array $row ): array => [ $row['id'], $row['type'], $row['title'] ], $this->run_ability( 'chatbot-list' ) ) );
		$got = $this->run_ability( 'chatbot-get', [ 'id' => $link ] );
		$this->assertSame(
			[
				wp_get_attachment_url( $menu ),
				[
					[
						'id'    => $page,
						'title' => 'Ristorante',
					],
				],
			],
			[ $got['url'], $got['linked_from'] ]
		);

		$this->run_ability(
			'chatbot-update',
			[
				'id'         => $link,
				'context'    => 'Il menu della sera.',
				'is_enabled' => false,
			]
		);
		$this->assertSame( [ 'Il menu della sera.', '0' ], array_values( Db::rows( "SELECT context, is_enabled FROM {$sources} WHERE id = {$link}" )[0] ) );
		$this->undo_last( 'chatbot-update' );
		$this->assertSame( [ 'Il menu.', '1', 'Pizza 8 euro', null ], array_values( Db::rows( "SELECT context, is_enabled, content, title FROM {$sources} WHERE id = {$link}" )[0] ), 'Undo sends the whole record: title and text stay those of the file.' );

		foreach ( [ [ 'content' => 'Pizza 9 euro' ], [ 'title' => 'Listino' ] ] as $change ) {
			$this->assertSame( 'barrio_agents_link', $this->run_ability( 'chatbot-update', [ 'id' => $link ] + $change )->get_error_code() );
		}
		Db::query( "UPDATE {$sources} SET page = 2 WHERE id = {$link}" );
		$this->assertSame(
			'barrio_agents_link',
			$this->run_ability(
				'chatbot-update',
				[
					'id'      => $link,
					'context' => 'Il menu della sera.',
				]
			)->get_error_code(),
			'Not while Google reads it.'
		);
		$this->assertSame( 'Il menu.', Db::var( "SELECT context FROM {$sources} WHERE id = {$link}" ) );
	}

	public function test_the_seo_of_a_content_takes_only_the_seo_fields(): void {
		$this->admin();
		$id   = self::factory()->post->create();
		$post = [
			'type' => 'post',
			'id'   => $id,
		];

		$this->run_ability( 'seo-update-meta', $post + [ 'meta' => [ '_barrio_seo_description' => 'Pizza al taglio a Torino' ] ] );
		$this->assertSame( 'Pizza al taglio a Torino', get_post_meta( $id, '_barrio_seo_description', true ) );
		$this->assertSame( 'ability_invalid_input', $this->run_ability( 'seo-update-meta', $post + [ 'meta' => [ 'footnotes' => '' ] ] )->get_error_code() );
		$this->assertSame( 'ability_invalid_input', $this->run_ability( 'seo-update-meta', $post + [ 'title' => [ 'raw' => 'Altro' ] ] )->get_error_code() );
	}

	public function test_the_schema_of_the_seo_is_an_object_for_who_edits_no_type_too(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$this->assertSame( 'object', Abilities::input( Abilities::rows()['seo-update-meta'] )['properties']['meta']['type'] ?? null );
	}

	// Da WP-CLI il server MCP nasce su init, prima dei meta del SEO: un server REST nato lì li perderebbe.
	public function test_the_rest_server_is_not_born_on_init(): void {
		$server                         = $GLOBALS['wp_rest_server'] ?? null;
		$GLOBALS['wp_rest_server']      = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- il server REST di WordPress.
		$GLOBALS['wp_current_filter'][] = 'init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- simula init.

		$this->assertSame( [], Abilities::route_args( '/wp/v2/posts/(?P<id>[\d]+)', 'POST' ) );
		$this->assertNull( $GLOBALS['wp_rest_server'] );

		array_pop( $GLOBALS['wp_current_filter'] );
		$GLOBALS['wp_rest_server'] = $server; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- il server REST di WordPress.
	}

	public function test_redirects_are_created_changed_and_deleted(): void {
		$this->admin();
		$redirect = [
			'source' => '/vecchia',
			'target' => '/nuova',
			'code'   => 301,
		];
		$id       = $this->run_ability( 'seo-create-redirect', $redirect )['id'];
		$this->assertSame( '/altra', $this->run_ability( 'seo-update-redirect', [ 'id' => $id ] + array_replace( $redirect + [ 'note' => 'Campagna' ], [ 'target' => '/altra' ] ) )['target'] );
		$this->run_ability( 'seo-delete-redirects', [ 'ids' => [ $id, 999999 ] ] );

		$this->assertSame( 0, $this->run_ability( 'seo-list-redirects' )['total'] );
		$this->assertSame(
			[
				[ 'redirect', (string) $id ],
				[ 'redirect', (string) $id ],
				[ null, null ],
				[ null, null ],
			],
			$this->log( 'object_type', 'object_id' )
		);

		$this->undo_last( 'seo-delete-redirects' );
		$back = $this->run_ability( 'seo-list-redirects' )['rows'];
		$this->assertSame( [ [ '/vecchia', '/altra', 'Campagna' ] ], array_map( static fn( array $row ): array => [ $row['source'], $row['target'], $row['note'] ], $back ), 'Back with a new id; the id that was not there stays out.' );
		$this->run_ability( 'seo-update-redirect', [ 'id' => $back[0]['id'] ] + $redirect );
		$this->assertNull( $this->run_ability( 'seo-list-redirects' )['rows'][0]['note'] );
		$this->undo_last();
		$this->assertSame( 'Campagna', $this->run_ability( 'seo-list-redirects' )['rows'][0]['note'], 'The note too, which the AI did not send.' );
		$created = $this->log_id( 'seo-create-redirect' );
		$this->assertSame( 410, $this->undo( $created )->get_status(), 'The redirect it created is gone: it came back with another id.' );
		$this->assertNull( Db::var( 'SELECT undone_at FROM ' . Db::table( 'agents_log' ) . " WHERE id = {$created}" ), 'Nothing undone: the row can be tried again.' );
	}

	public function test_a_form_changes_texts_and_fields_but_not_where_its_entries_go(): void {
		$this->admin();
		$form = FormRepository::create(
			'Contatti',
			[ 'it' => [ 'submit_label' => 'Invia' ] ],
			[
				new Notification(
					'Admin',
					'team@example.org',
					[
						'it' => [
							'subject' => 'Nuova richiesta',
							'body'    => '{{all_fields}}',
						],
					]
				),
			],
			new FormVersion( [ new Field( 'email', 'email', [ 'it' => [ 'label' => 'Email' ] ], true ) ] )
		);
		$view = $this->run_ability( 'forms-get', [ 'id' => $form->id ] );
		$edit = [
			'id'           => $form->id,
			'base_version' => $view['version'],
			'title'        => 'Contatti',
			'i18n'         => [ 'it' => [ 'submit_label' => 'Scrivici' ] ],
			'fields'       => [
				...$view['fields'],
				[
					'key'  => 'message',
					'type' => 'textarea',
					'i18n' => [ 'it' => [ 'label' => 'Messaggio' ] ],
				],
			],
		];
		$this->assertSame( 'ability_invalid_input', $this->run_ability( 'forms-update', $edit + [ 'notifications' => [] ] )->get_error_code() );

		$saved = $this->run_ability( 'forms-update', $edit );
		$this->assertSame( [ 'Scrivici', [ 'email', 'message' ] ], [ $saved['i18n']['it']['submit_label'], array_column( $saved['fields'], 'key' ) ] );
		$this->assertSame( [ 'team@example.org' ], array_column( $saved['notifications'], 'recipients' ) );
		$this->assertSame( 409, $this->run_ability( 'forms-update', $edit )->get_error_data()['status'] ?? null, 'Saved meanwhile: the version is old.' );
		$this->assertSame( 'closed', $this->run_ability( 'forms-close', [ 'id' => $form->id ] )['status'] );
		$this->assertSame( 'active', $this->run_ability( 'forms-open', [ 'id' => $form->id ] )['status'] );

		$this->undo_last();
		$this->assertSame( 'closed', $this->run_ability( 'forms-get', [ 'id' => $form->id ] )['status'] );
		$this->undo_last( 'forms-close' );
		$this->undo_last( 'forms-update' );
		$back = $this->run_ability( 'forms-get', [ 'id' => $form->id ] );
		$this->assertSame( [ 'active', 'Invia', [ 'email' ] ], [ $back['status'], $back['i18n']['it']['submit_label'], array_column( $back['fields'], 'key' ) ] );
		$this->assertSame( [ 'team@example.org' ], array_column( $back['notifications'], 'recipients' ) );
	}

	public function test_popups_take_the_dates_of_the_admin_and_turn_on_and_off(): void {
		$this->admin();
		$popup = [
			'is_enabled' => false,
			'starts_at'  => '2030-12-24T09:00',
			'ends_at'    => null,
			'image_id'   => null,
			'settings'   => [
				'new_tab' => false,
				'days'    => 7,
			],
			'i18n'       => [
				I18n::languages()[0] => [
					'title'        => 'Aperti a Natale',
					'content'      => null,
					'button_label' => null,
					'link_url'     => null,
				],
			],
		];
		$this->assertSame( 'ability_invalid_input', $this->run_ability( 'popups-create', array_replace( $popup, [ 'starts_at' => '2030-12-24 08:00:00' ] ) )->get_error_code(), 'Not in UTC.' );

		$created = $this->run_ability( 'popups-create', $popup );
		$this->assertSame( [ '2030-12-24T09:00', 'off' ], [ $created['starts_at'], $created['status'] ] );
		$this->run_ability( 'popups-turn-on', [ 'ids' => [ $created['id'] ] ] );
		$this->assertSame( 'scheduled', $this->run_ability( 'popups-get', [ 'id' => $created['id'] ] )['status'] );
		$this->run_ability( 'popups-turn-off', [ 'ids' => [ $created['id'] ] ] );
		$this->assertSame( 'off', $this->run_ability( 'popups-get', [ 'id' => $created['id'] ] )['status'] );
		$this->assertSame( [ 'popup', (string) $created['id'] ], $this->log( 'object_type', 'object_id' )[0] );
		$this->assertStringEndsWith( "admin.php?page=barrio-popups&popup={$created['id']}", (string) $this->rest( 'GET', '/barrio/v1/agents/log' )->get_data()['rows'][0]['edit'], 'The name opens the popup.' );
		$this->assertNotWPError( $this->run_ability( 'popups-turn-on', [ 'ids' => [ $created['id'] + 1000 ] ] ), 'A popup that is not there has nothing to undo.' );

		$enabled = fn( int $id ): bool => $this->rest( 'GET', "/barrio/v1/popups/{$id}" )->get_data()['is_enabled'];
		$this->undo_last();
		$this->assertTrue( $enabled( $created['id'] ) );
		$other = $this->run_ability( 'popups-create', $popup )['id'];
		$this->run_ability( 'popups-turn-on', [ 'ids' => [ $created['id'], $other ] ] );
		$this->undo_last();
		$this->assertSame( [ true, false ], [ $enabled( $created['id'] ), $enabled( $other ) ], 'Only the popup that changed goes back.' );

		$this->run_ability( 'popups-update', [ 'id' => $other ] + array_replace_recursive( $popup, [ 'i18n' => [ I18n::languages()[0] => [ 'title' => 'Aperti a Capodanno' ] ] ] ) );
		$this->undo_last();
		$this->assertSame( 'Aperti a Natale', ( (array) $this->run_ability( 'popups-get', [ 'id' => $other ] )['i18n'] )[ I18n::languages()[0] ]['title'] );
		$this->undo_last( 'popups-create' );
		$this->assertSame( 404, $this->rest( 'GET', "/barrio/v1/popups/{$other}" )->get_status() );
		$this->assertNull( $this->rest( 'GET', '/barrio/v1/agents/log' )->get_data()['rows'][0]['edit'], 'Not a popup that is gone.' );
	}

	public function test_banners_are_undone_like_popups(): void {
		$this->admin();
		$banner = [
			'is_enabled' => false,
			'new_tab'    => false,
			'starts_at'  => null,
			'ends_at'    => null,
			'i18n'       => [
				I18n::languages()[0] => [
					'text'     => 'Saldi',
					'link_url' => null,
				],
			],
		];
		$id     = $this->run_ability( 'banners-create', $banner )['id'];
		$get    = fn(): array => $this->rest( 'GET', "/barrio/v1/banners/{$id}" )->get_data();
		$before = $get();
		$on     = [ 'ids' => [ $id ] ];
		$this->run_ability( 'banners-update', [ 'id' => $id ] + array_replace( $banner, [ 'new_tab' => true ] ) );
		$this->undo_last();
		$this->run_ability( 'banners-turn-on', $on );
		$this->undo_last();
		$this->assertEquals( $before, $get() );

		$this->run_ability( 'banners-turn-on', $on );
		$this->run_ability( 'banners-turn-off', $on );
		$this->undo_last();
		$this->assertTrue( $get()['is_enabled'] );
		$this->run_ability( 'banners-turn-on', $on );
		$this->assertNull( Db::var( 'SELECT revert FROM ' . Db::table( 'agents_log' ) . ' ORDER BY id DESC LIMIT 1' ), 'On already: nothing to undo.' );
		$this->undo_last( 'banners-create' );
		$this->assertSame( 404, $this->rest( 'GET', "/barrio/v1/banners/{$id}" )->get_status() );
	}

	public function test_undoing_a_change_to_what_is_no_longer_there_says_so_in_plain_words(): void {
		$this->admin();
		$page = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$this->run_ability( 'content-update', $this->page( $page ) + [ 'title' => [ 'raw' => 'Chi siamo' ] ] );
		$title = $this->log_id();
		wp_delete_post( $page, true );
		$banner = [
			'is_enabled' => false,
			'new_tab'    => false,
			'starts_at'  => null,
			'ends_at'    => null,
			'i18n'       => [
				I18n::languages()[0] => [
					'text'     => 'Saldi',
					'link_url' => null,
				],
			],
		];
		$id     = $this->run_ability( 'banners-create', $banner )['id'];
		$this->run_ability( 'banners-update', [ 'id' => $id ] + array_replace( $banner, [ 'new_tab' => true ] ) );
		$update = $this->log_id();
		$this->undo_last( 'banners-create' );

		foreach ( [ $title, $update ] as $row ) {
			$error = $this->undo( $row )->as_error();
			$this->assertSame( [ 410, 'What this change touched is no longer there: there is nothing to undo.' ], [ $error?->get_error_data()['status'] ?? null, $error?->get_error_message() ], 'Not "Invalid post ID.", also for what is not a post.' );
		}
	}

	public function test_the_analytics_are_read_with_the_permission_of_their_module(): void {
		$this->google();
		$asked = [];
		add_filter(
			'pre_http_request',
			static function ( mixed $pre, array $args, string $url ) use ( &$asked ): array {
				$body = [ 'access_token' => 'ya29.test' ];
				if ( str_contains( $url, 'batchRunReports' ) ) {
					$asked[] = json_decode( (string) $args['body'], true )['requests'][0]['dateRanges'][0];
					$body    = [
						'reports' => [
							[
								'dimensionHeaders' => [ [ 'name' => 'dateRange' ] ],
								'rows'             => [
									[
										'dimensionValues' => [ [ 'value' => 'current' ] ],
										'metricValues'    => array_map( static fn( string $value ): array => [ 'value' => $value ], [ '120', '300', '150', '95.5', '0.42' ] ),
									],
								],
							],
						],
					];
				}
				return [
					'headers'  => [],
					'body'     => (string) wp_json_encode( $body ),
					'response' => [ 'code' => 200 ],
					'cookies'  => [],
				];
			},
			10,
			3
		);
		$author = self::factory()->user->create( [ 'role' => 'author' ] );
		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		$this->switch( 'analytics' );
		$this->assertArrayNotHasKey( 'write', Abilities::tools()['analytics'], 'Only reading.' );

		wp_set_current_user( $author );
		$this->assertFalse( Abilities::usable( Abilities::rows()['analytics-get'] ), 'Without barrio_view_analytics the chat does not offer it.' );
		$this->assertSame( 'rest_forbidden', $this->run_ability( 'analytics-get', [ 'part' => 'numbers' ] )->get_error_code() );

		wp_set_current_user( $editor );
		$this->assertSame( 'barrio_analytics_setup', $this->run_ability( 'analytics-get', [ 'part' => 'numbers' ] )->get_error_code(), 'Without the property.' );
		update_option( 'barrio_analytics', [ 'property' => 'properties/123456' ] );
		$this->assertSame( 'ability_invalid_input', $this->run_ability( 'analytics-get', [ 'part' => 'visits' ] )->get_error_code() );
		$custom = [
			'part'   => 'numbers',
			'period' => 'custom',
		];
		$this->assertSame( 'rest_invalid_param', $this->run_ability( 'analytics-get', $custom )->get_error_code(), 'Custom wants from and to.' );
		$custom += [
			'from' => '2026-01-01',
			'to'   => '2026-01-31',
		];
		$this->assertEquals(
			[
				'value'    => 120,
				'previous' => 0,
			],
			$this->run_ability( 'analytics-get', $custom )['numbers']['users']
		);
		$this->assertArrayHasKey( 'numbers', $this->run_ability( 'analytics-get', [ 'part' => 'numbers' ] ) );
		$this->assertSame(
			[
				[
					'startDate' => '2026-01-01',
					'endDate'   => '2026-01-31',
					'name'      => 'current',
				],
				[
					'startDate' => '28daysAgo',
					'endDate'   => 'yesterday',
					'name'      => 'current',
				],
			],
			$asked,
			'The period of the AI, the last 28 days without one.'
		);
		$this->assertSame( [ 'denied', 'error', 'error', 'ok', 'ok' ], array_column( $this->log( 'status' ), 0 ), 'Without the invalid input, stopped before running.' );

		update_option( Modules::OPTION, [ 'analytics' ] );
		$this->assertArrayNotHasKey( 'analytics', Abilities::tools() );
	}

	public function test_the_page_needs_its_capability(): void {
		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor );
		$this->assertSame( 403, $this->rest( 'GET', '/barrio/v1/agents' )->get_status() );

		wp_get_current_user()->add_cap( Module::CAP );
		$data = $this->rest( 'GET', '/barrio/v1/agents' )->get_data();
		$this->assertArrayNotHasKey( 'roles', $data );
		$this->assertSame( [ 'read', 'write', 'publish' ], array_keys( $data['tools']['content'] ) );
		$this->assertContains( 'Get the site', $data['tools']['site']['read'] );
		$this->assertSame( 400, $this->rest( 'PUT', '/barrio/v1/agents', [ 'settings' => [ 'mcp' => [ 'site' => [ 'write' => true ] ] ] ] )->get_status() );

		$saved = $this->rest( 'PUT', '/barrio/v1/agents', [ 'settings' => [ 'chat' => [ 'seo' => [ 'read' => true ] ] ] ] )->get_data();
		$this->assertTrue( $saved['settings']['chat']['seo']['read'] );
		$this->assertFalse( $saved['settings']['chat']['seo']['write'] );
		$this->assertFalse( $saved['settings']['mcp']['seo']['read'] );
		$saved = $this->rest( 'PUT', '/barrio/v1/agents', [ 'settings' => [ 'mcp' => [ 'forms' => [ 'read' => true ] ] ] ] )->get_data();
		$this->assertTrue( $saved['settings']['mcp']['forms']['read'] );
		$this->assertTrue( $saved['settings']['chat']['seo']['read'], 'A switch that is not sent stays, such as one changed in another tab.' );
		$this->assertSame( 'off', $GLOBALS['wpdb']->get_var( "SELECT autoload FROM {$GLOBALS['wpdb']->options} WHERE option_name = 'barrio_agents'" ), 'Only the admin and the MCP server read it.' );

		$this->admin();
		$this->assertArrayNotHasKey( 'roles', $this->rest( 'GET', '/barrio/v1/agents' )->get_data(), 'In Settings → Roles.' );

		update_option( Modules::OPTION, [ 'seo', 'forms' ] );
		$this->assertSame( [ 'content', 'media', 'menus', 'appearance', 'code', 'popups', 'banners', 'hours', 'company', 'chatbot', 'analytics', 'site' ], array_keys( Abilities::tools() ), 'A group of a module turned off is not there.' );
	}

	public function test_the_log_is_searched_filtered_and_sorted_on_the_server(): void {
		$this->admin();
		$anna  = self::factory()->user->create( [ 'display_name' => 'Anna' ] );
		$bruno = self::factory()->user->create( [ 'display_name' => 'Bruno' ] );
		$page  = self::factory()->post->create(
			[
				'post_type'  => 'page',
				'post_title' => 'Chi siamo',
			]
		);
		wp_set_current_user( $bruno );
		Log::add( 'barrio-suite/content-update', LogStatus::Ok, 'Update a content', ObjectType::Post, $page );
		Log::add( 'barrio-suite/seo-list-redirects', LogStatus::Denied, 'List redirects: forbidden' );
		wp_set_current_user( $anna );
		Abilities::through( Channel::Chat, static fn() => Log::add( 'barrio-suite/forms-get', LogStatus::Error, 'Get a form: not found', ObjectType::Form, 7 ) );
		$this->admin();

		$all = $this->rest( 'GET', '/barrio/v1/agents/log' )->get_data();
		$this->assertSame( 3, $all['total'] );
		$this->assertSame( [ 'Get a form: not found', 'List redirects: forbidden', 'Update a content' ], array_column( $all['rows'], 'summary' ), 'Newest first.' );
		$this->assertSame( [ 'Form #7', '', 'Chi siamo' ], array_column( $all['rows'], 'object' ) );
		$this->assertSame( [ 'chat', 'mcp', 'mcp' ], array_column( $all['rows'], 'channel' ) );
		$this->assertSame(
			[
				'ok'     => 1,
				'error'  => 1,
				'denied' => 1,
			],
			$all['counts']
		);
		$this->assertSame( [ 'Anna', 'Bruno' ], array_column( $all['users'], 'label' ) );
		$this->assertContains(
			[
				'value' => 'barrio-suite/content-update',
				'label' => 'Update a content',
			],
			$all['abilities']
		);

		$bruno_rows = $this->rest( 'GET', '/barrio/v1/agents/log', [ 'user' => $bruno ] )->get_data();
		$this->assertSame( 2, $bruno_rows['total'] );
		$this->assertSame( 1, $bruno_rows['counts']['denied'], 'The counts follow the other filters.' );
		$this->assertSame( [ 'Update a content' ], array_column( $this->rest( 'GET', '/barrio/v1/agents/log', [ 'status' => 'ok' ] )->get_data()['rows'], 'summary' ) );
		$this->assertSame( [ 'Get a form: not found' ], array_column( $this->rest( 'GET', '/barrio/v1/agents/log', [ 'channel' => 'chat' ] )->get_data()['rows'], 'summary' ) );
		$this->assertSame( 400, $this->rest( 'GET', '/barrio/v1/agents/log', [ 'channel' => 'claude' ] )->get_status() );
		$this->assertSame( [ 'Update a content' ], array_column( $this->rest( 'GET', '/barrio/v1/agents/log', [ 'search' => 'Chi siamo' ] )->get_data()['rows'], 'summary' ), 'The search reads the title of the content too.' );
		$this->assertSame(
			[ 'Anna', 'Bruno', 'Bruno' ],
			array_column(
				$this->rest(
					'GET',
					'/barrio/v1/agents/log',
					[
						'sort'  => 'user',
						'order' => 'asc',
					]
				)->get_data()['rows'],
				'user'
			)
		);
	}

	// Se barrio_manage_agents va a un ruolo che non legge i contenuti privati o le bozze degli altri.
	public function test_the_log_shows_and_searches_only_the_titles_its_reader_may_read(): void {
		$this->admin();
		$private = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'private',
				'post_title'  => 'Listino riservato',
			]
		);
		$item    = wp_update_nav_menu_item(
			wp_create_nav_menu( 'Menu' ),
			0,
			[
				'menu-item-object-id' => $private,
				'menu-item-object'    => 'page',
				'menu-item-type'      => 'post_type',
				'menu-item-status'    => 'publish',
			]
		);
		Log::add( 'barrio-suite/content-update', LogStatus::Ok, 'Update a content', ObjectType::Post, $private );
		Log::add( 'barrio-suite/menus-move-item', LogStatus::Ok, 'Move a menu item', ObjectType::Post, $item );
		$read = fn( array $params = [] ): array => $this->rest( 'GET', '/barrio/v1/agents/log', $params )->get_data();
		$this->assertSame( [ 'Listino riservato', 'Listino riservato' ], array_column( $read()['rows'], 'object' ) );
		$this->assertSame( 1, $read( [ 'search' => 'riservato' ] )['total'] );

		$author = self::factory()->user->create( [ 'role' => 'author' ] );
		get_userdata( $author )->add_cap( Module::CAP );
		wp_set_current_user( $author );
		$this->assertSame( [ "Content #{$item}", "Content #{$private}" ], array_column( $read()['rows'], 'object' ), 'Also the menu item that takes the title of the page.' );
		$found = $read( [ 'search' => 'riservato' ] );
		$this->assertSame( [ 0, [], 0 ], [ $found['total'], $found['rows'], $found['counts']['ok'] ], 'The counts too.' );
		$this->assertSame( 2, $read( [ 'search' => 'Update a content' ] )['total'] + $read( [ 'search' => 'Move' ] )['total'], 'The summary is searched as before.' );
	}

	public function test_who_manages_the_agents_or_made_the_change_undoes_it_once_with_their_permissions(): void {
		$this->admin();
		$page = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_content' => 'Prima',
			]
		);
		$this->run_ability( 'content-update', $this->page( $page ) + [ 'content' => [ 'raw' => 'Dopo' ] ] );
		$row = $this->rest( 'GET', '/barrio/v1/agents/log' )->get_data()['rows'][0];
		$this->assertStringContainsString( 'revision.php?revision=', (string) $row['revisions'] );
		$this->assertStringContainsString( "post={$page}", (string) $row['edit'] );
		$this->assertSame( [ true, false ], [ $row['undo'], $row['undone'] ] );
		$this->run_ability( 'content-get', $this->page( $page ) );
		$this->assertSame( 400, $this->undo( (int) Db::var( 'SELECT MAX(id) FROM ' . Db::table( 'agents_log' ) ) )->get_status(), 'A read changed nothing.' );

		$settings = static fn(): array => rest_do_request( new WP_REST_Request( 'GET', '/barrio/v1/seo/settings' ) )->get_data();
		$before   = $settings();
		$this->run_ability( 'seo-update-settings', [ 'title' => [ 'separator' => '|' ] + $before['title'] ] );
		$this->assertNotEquals( $before, $settings() );
		$seo = $this->log_id();

		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		get_userdata( $editor )->add_cap( Module::CAP );
		wp_set_current_user( $editor );
		$this->assertSame( 403, $this->undo( $seo )->get_status(), 'Undoing takes the permissions of the module.' );
		$this->assertTrue( $this->rest( 'GET', '/barrio/v1/agents/log' )->get_data()['rows'][0]['undo'], 'Still to undo.' );

		$author = self::factory()->user->create( [ 'role' => 'editor' ] );
		get_userdata( $author )->add_cap( Module::CHAT_CAP );
		wp_set_current_user( $author );
		$draft = self::factory()->post->create( [ 'post_status' => 'draft' ] );
		Abilities::through(
			Channel::Chat,
			fn(): mixed => $this->run_ability(
				'content-update',
				[
					'type'  => 'post',
					'id'    => $draft,
					'title' => [ 'raw' => 'Bozza' ],
				]
			)
		);
		$mine = $this->log_id();
		$this->assertSame( 403, $this->undo( $seo )->get_status(), 'Only the changes of the author.' );
		$this->assertSame( 403, $this->rest( 'GET', '/barrio/v1/agents/log' )->get_status() );
		$this->assertSame( 200, $this->undo( $mine )->get_status(), 'The author undoes without managing the agents, as in the chat.' );
		$this->assertSame( 409, $this->undo( $mine )->get_status(), 'Once only.' );

		$this->admin();
		$this->assertSame( 200, $this->undo( $seo )->get_status() );
		$this->assertEquals( $before, $settings() );
		$this->assertSame( 409, $this->undo( $seo )->get_status() );
		$row = $this->rest( 'GET', '/barrio/v1/agents/log', [ 'ability' => 'barrio-suite/seo-update-settings' ] )->get_data()['rows'][0];
		$this->assertSame( [ false, true ], [ $row['undo'], $row['undone'] ] );

		// Un'eccezione di un altro plugin dentro Annulla non lascia la riga annullata.
		$this->run_ability( 'content-update', $this->page( $page ) + [ 'content' => [ 'raw' => 'Ancora' ] ] );
		$last  = $this->log_id();
		$throw = static fn(): never => throw new \RuntimeException( 'Another plugin.' );
		add_filter( 'rest_pre_dispatch', $throw );
		try {
			$this->undo( $last );
			$this->fail( 'The exception goes on.' );
		} catch ( \RuntimeException ) {
			remove_filter( 'rest_pre_dispatch', $throw );
		}
		$this->assertSame( 200, $this->undo( $last )->get_status() );

		self::delete_user( $author );
		$this->assertContains( "#{$author}", array_column( $this->rest( 'GET', '/barrio/v1/agents/log' )->get_data()['rows'], 'user' ), 'Who is no longer there, as in the filter.' );
	}

	public function test_the_admin_data_gives_the_groups_of_the_chat_only_in_its_page(): void {
		$this->assertArrayNotHasKey( 'agents', Module::admin_data( [] ), 'Only for who manages the agents or uses the chat.' );
		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $admin );
		update_option(
			'barrio_agents',
			[
				'chat' => [
					'seo'   => [ 'read' => true ],
					'media' => [ 'read' => true ],
				],
			]
		);
		$this->assertSame(
			[
				'manage' => true,
				'chat'   => [
					'ai'     => false,
					'files'  => 0,
					'groups' => [],
				],
			],
			Module::admin_data( [] )['agents']
		);
		$_GET['page'] = 'barrio-ai';
		$this->assertSame( [ 'media', 'seo' ], Module::admin_data( [] )['agents']['chat']['groups'], 'In the page of the chat, the groups it can use.' );
		unset( $_GET['page'] );
	}

	public function test_the_chat_alone_opens_the_page_without_the_rest(): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$names = [ 'menu', 'submenu', '_registered_pages', '_parent_pages', 'admin_page_hooks', '_wp_submenu_nopriv' ];
		$saved = array_map( static fn( string $name ): mixed => $GLOBALS[ $name ] ?? null, $names );
		$pages = static function (): array {
			$GLOBALS['submenu'] = []; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- il menu di WordPress.
			Admin::menu();
			Module::menu();
			Admin::menu_end();
			return array_column( $GLOBALS['submenu']['barrio'] ?? [], 2 );
		};
		$user  = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $user );

		$this->assertNotContains( 'barrio-ai', $pages() );
		$this->assertArrayNotHasKey( 'agents', Module::admin_data( [] ) );

		wp_get_current_user()->add_cap( Module::CHAT_CAP );
		$this->assertContains( 'barrio-ai', $pages() );
		$data = Module::admin_data( [] )['agents'];
		$this->assertSame(
			[
				false,
				[
					'ai'     => false,
					'files'  => 0,
					'groups' => [],
				],
			],
			[ $data['manage'], $data['chat'] ]
		);
		$this->assertSame( 403, $this->rest( 'GET', '/barrio/v1/agents' )->get_status(), 'Tools, connection and permissions stay to who manages the agents.' );
		$this->assertSame( 403, $this->rest( 'GET', '/barrio/v1/agents/log' )->get_status() );

		foreach ( $names as $index => $name ) {
			$GLOBALS[ $name ] = $saved[ $index ]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- i menu di WordPress.
		}
	}

	private function undo( int $id ): WP_REST_Response {
		return $this->rest( 'POST', "/barrio/v1/agents/log/{$id}/undo" );
	}

	// Annulla l'ultima chiamata, o l'ultima di un'abilità, e deve riuscire.
	private function undo_last( string $name = '' ): void {
		$this->assertSame( 200, $this->undo( $this->log_id( $name ) )->get_status() );
	}

	// L'ultima riga annullabile, o l'ultima di un'abilità.
	private function log_id( string $name = '' ): int {
		global $wpdb;
		return (int) Db::var( $wpdb->prepare( 'SELECT MAX(id) FROM %i WHERE revert IS NOT NULL AND ability LIKE %s', Db::table( 'agents_log' ), '' === $name ? '%' : Abilities::CATEGORY . "/{$name}" ) );
	}

	/** @param array<string, mixed> $params */
	private function rest( string $method, string $route, array $params = [] ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		'GET' === $method ? $request->set_query_params( $params ) : $request->set_body_params( $params );
		return rest_do_request( $request );
	}

	private function admin(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		update_option( 'barrio_agents', self::all() );
	}

	private function google(): void {
		openssl_pkey_export( openssl_pkey_new( [ 'private_key_bits' => 2048 ] ), $key );
		$account = [
			'project_id'   => 'hotel-lago',
			'client_email' => 'barrio@hotel-lago.iam.gserviceaccount.com',
			'private_key'  => $key,
		];
		update_option( 'barrio_google', Crypto::encrypt( (string) wp_json_encode( $account ) ) );
	}

	/** @return array<string, array<string, array<string, bool>>> Tutti gli interruttori accesi, per i due canali. */
	private static function all(): array {
		return array_fill_keys( [ 'mcp', 'chat' ], array_map( static fn( array $switches ): array => array_fill_keys( $switches, true ), Module::groups() ) );
	}

	// Per i client MCP: le abilità chiamate senza through() sono loro.
	private function switch( string $group, string ...$toggles ): void {
		update_option( 'barrio_agents', [ 'mcp' => [ $group => array_fill_keys( [ 'read', ...$toggles ], true ) ] ] );
	}

	/** @return array{type: string, id: int} */
	private function page( int $id ): array {
		return [
			'type' => 'page',
			'id'   => $id,
		];
	}

	/** @param array<string, mixed> $input */
	private function run_ability( string $name, ?array $input = null ): mixed {
		return wp_get_ability( Abilities::CATEGORY . "/{$name}" )->execute( $input );
	}

	/** @return list<string> Le cartelle delle copie dei media fatte dal test. */
	private function copies(): array {
		return array_values( array_diff( glob( Library::dir() . '/*', GLOB_ONLYDIR ) ?: [], $this->kept ) );
	}

	/** @return list<list<string|null>> Le colonne scelte del registro, in ordine. */
	private function log( string ...$columns ): array {
		return array_map( 'array_values', Db::rows( 'SELECT ' . implode( ', ', $columns ) . ' FROM ' . Db::table( 'agents_log' ) . ' ORDER BY id' ) );
	}
}
