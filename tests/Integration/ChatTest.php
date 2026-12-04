<?php

namespace BarrioSuite\Tests\Integration;

use BarrioSuite\Agents\Abilities;
use BarrioSuite\Agents\Conversations;
use BarrioSuite\Agents\Module;
use BarrioSuite\Ai;
use BarrioSuite\Database\Db;
use BarrioSuite\I18n;
use BarrioSuite\Seo\Module as Seo;
use stdClass;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

// La chat degli Agenti AI, con Vertex AI simulato su pre_http_request.
final class ChatTest extends WP_UnitTestCase {

	private static string $key = '';

	/** @var list<string> I corpi delle richieste a generateContent, com'erano. */
	private array $requests = [];

	/** @var list<array<string, mixed>> I turni del modello, in ordine. */
	private array $turns = [];

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		openssl_pkey_export(
			openssl_pkey_new(
				[
					'private_key_bits' => 2048,
					'private_key_type' => OPENSSL_KEYTYPE_RSA,
				]
			),
			self::$key
		);
	}

	public function set_up(): void {
		parent::set_up();
		// Il passo conta il tempo dall'inizio della richiesta: qui, del test.
		$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true );
		Seo::register_meta();
		add_filter( 'pre_http_request', [ $this, 'vertex' ], 10, 3 );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->rest(
			'/barrio/v1/google',
			[
				'service_account' => (string) wp_json_encode(
					[
						'type'         => 'service_account',
						'project_id'   => 'hotel-lago',
						'client_email' => 'barrio@hotel-lago.iam.gserviceaccount.com',
						'private_key'  => self::$key,
					]
				),
			],
			'PUT'
		);
		Ai::save(
			[
				'model'        => 'publishers/google/models/gemini-test',
				'instructions' => 'Family hotel.',
			]
		);
	}

	public function tear_down(): void {
		parent::tear_down();
		self::flush_cache();
		wp_roles()->for_site();
	}

	/** @param array<string, mixed> $args */
	public function vertex( mixed $pre, array $args, string $url ): array {
		$body = [
			'access_token' => 'ya29.test',
			'expires_in'   => 3599,
		];
		if ( str_ends_with( $url, ':generateContent' ) ) {
			$this->requests[] = $args['body'];
			$body             = [ 'candidates' => [ [ 'content' => array_shift( $this->turns ) ] ] ];
		}
		return [
			'headers'  => [],
			'body'     => (string) wp_json_encode( $body ),
			'response' => [ 'code' => 200 ],
			'cookies'  => [],
		];
	}

	public function test_only_who_may_use_the_chat_uses_it(): void {
		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor );
		$this->assertSame( 403, $this->post( 0, [ 'message' => 'Ciao' ] )->get_status() );
		$this->assertSame( 403, $this->rest( '/barrio/v1/agents/chats', [], 'GET' )->get_status() );

		wp_get_current_user()->add_cap( Module::CHAT_CAP );
		$this->switch( 'site' );
		$this->turns[] = $this->call( 'site-get' );

		$response = $this->ask( 'Come si chiama il sito?' )->get_data();

		$this->assertSame( [ 'ok', null ], [ $response['messages'][0]['calls'][0]['status'], $response['messages'][0]['calls'][0]['undo'] ], 'The chat runs the abilities without barrio_use_agents; a read has nothing to undo.' );
		$this->assertSame( [ [ (string) $editor, 'chat', 'barrio-suite/site-get' ] ], $this->log( 'user_id', 'channel', 'ability' ) );
	}

	public function test_a_message_is_saved_and_a_text_answer_waits_for_the_user(): void {
		$this->turns[] = $this->model( [ 'text' => 'Buongiorno!' ] );

		$sent = $this->post( 0, [ 'message' => "  Ciao\n" ] )->get_data();

		$this->assertSame(
			[
				'id'       => $sent['id'],
				'messages' => [
					[
						'role' => 'user',
						'text' => 'Ciao',
					],
				],
				'confirm'  => [],
				'next'     => 'model',
			],
			$sent
		);
		$this->assertSame( [], $this->requests, 'The message alone does not ask the model.' );

		$answer = $this->post( $sent['id'], [] )->get_data();

		$this->assertSame(
			[
				'id'       => $sent['id'],
				'messages' => [
					[
						'role' => 'model',
						'text' => 'Buongiorno!',
					],
				],
				'confirm'  => [],
				'next'     => 'user',
			],
			$answer
		);
		$request = json_decode( $this->requests[0], true );
		$this->assertSame( [ $this->user( 'Ciao' ) ], $request['contents'] );
		$this->assertArrayNotHasKey( 'tools', $request, 'No tools turned on: none are sent.' );
		$instructions = array_column( $request['systemInstruction']['parts'], 'text' );
		$this->assertStringStartsWith( Abilities::instructions() . "\n\nNow it is ", $instructions[0] );
		$this->assertStringContainsString( 'an Undo button', $instructions[0], 'Not the log, which the chat alone does not show.' );
		$this->assertStringContainsString( 'The Publish switch is off for this chat', $instructions[0] );
		$this->assertSame( "About the site, from its owner:\nFamily hotel.", $instructions[1] );

		$this->assertSame( [ ...$sent['messages'], ...$answer['messages'] ], $this->open( $sent['id'] )['messages'] );
		$this->assertSame( 'user', $this->open( $sent['id'] )['next'] );
		$this->assertSame( 'barrio_agents_chat_answered', $this->post( $sent['id'], [] )->as_error()->get_error_code(), 'Nothing to answer.' );
		$this->assertSame( 'rest_invalid_param', $this->post( $sent['id'], [ 'message' => " \n " ] )->as_error()->get_error_code() );
		$this->assertSame( 'rest_missing_callback_param', $this->post( 0, [] )->as_error()->get_error_code(), 'A new conversation starts with a message.' );
	}

	public function test_only_the_tools_turned_on_that_the_user_can_use_go_to_gemini(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		wp_get_current_user()->add_cap( Module::CHAT_CAP );
		update_option(
			'barrio_agents',
			[
				'chat' => [
					'content' => [
						'read'  => true,
						'write' => true,
					],
					'menus'   => [ 'read' => true ],
					'seo'     => [ 'read' => true ],
				],
				'mcp'  => [ 'media' => [ 'read' => true ] ],
			]
		);
		$this->turns[] = $this->model( [ 'text' => 'Ok' ] );

		$this->ask( 'Ciao' );

		$request = json_decode( $this->requests[0], true );
		$tools   = array_column( $request['tools'][0]['functionDeclarations'], null, 'name' );
		$this->assertArrayHasKey( 'content-create', $tools );
		$this->assertArrayHasKey( 'seo-get-meta', $tools, 'An editor reads the SEO of a content.' );
		$this->assertArrayNotHasKey( 'content-publish', $tools, 'Its switch is off.' );
		$this->assertArrayNotHasKey( 'media-list', $tools, 'Its group is on for Claude Code only.' );
		$this->assertArrayNotHasKey( 'menus-list', $tools, 'An editor cannot manage menus.' );
		$this->assertArrayNotHasKey( 'seo-list-redirects', $tools, 'Without barrio_manage_seo.' );
		$this->assertSame( Abilities::rows()['content-get']['description'], $tools['content-get']['description'] );
		$this->assertSame( Abilities::input( Abilities::rows()['content-get'] ), $tools['content-get']['parametersJsonSchema'] );
		$this->assertSame( 'AUTO', $request['toolConfig']['functionCallingConfig']['mode'] );
		$this->assertStringContainsString(
			'not among your tools: List menus, List menu items, Get the SEO settings, Get the SEO numbers, List redirects. If asked',
			$request['systemInstruction']['parts'][0]['text'],
			'The model knows what the user is not allowed to do, but not what is turned off.'
		);
	}

	public function test_calls_run_at_once_and_their_answers_go_back_with_the_signatures(): void {
		$this->switch( 'content' );
		$id            = self::factory()->post->create(
			[
				'post_type'  => 'page',
				'post_title' => 'Camere',
			]
		);
		$this->turns[] = $this->model(
			[ 'text' => 'Leggo la pagina.' ],
			[
				'thought' => true,
				'text'    => 'Serve content-get.',
			],
			[
				'functionCall'     => [
					'name' => 'content-get',
					'args' => $this->page( $id ),
				],
				'thoughtSignature' => 'sig',
			]
		);

		$response = $this->ask( 'Leggi la pagina Camere' )->get_data();

		$this->assertSame( 'model', $response['next'] );
		$this->assertSame(
			[
				[
					'role' => 'model',
					'text' => 'Leggo la pagina.',
				],
				[
					'calls' => [
						[
							'name'    => 'content-get',
							'label'   => 'Get a content: Camere',
							'status'  => 'ok',
							'message' => '',
							'link'    => get_edit_post_link( $id, 'raw' ),
							'undo'    => null,
						],
					],
				],
			],
			$response['messages'],
			'The text of the model without its thoughts, then the calls.'
		);

		$this->turns[] = $this->model( [ 'text' => 'Ecco la pagina.' ] );
		$this->post( $response['id'], [] );

		$sent = json_decode( $this->requests[1], true )['contents'];
		$this->assertSame( 'sig', $sent[1]['parts'][2]['thoughtSignature'], 'The turn of the model goes back as it was.' );
		$this->assertSame( 'content-get', $sent[2]['parts'][0]['functionResponse']['name'] );
		$this->assertSame( 'Camere', $sent[2]['parts'][0]['functionResponse']['response']['output']['title']['raw'] );
	}

	public function test_calls_past_the_time_of_a_request_run_in_the_next_step(): void {
		$this->switch( 'site' );
		// Una richiesta cominciata da un minuto: dopo la prima funzione le altre vanno al passo dopo.
		$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true ) - 60;
		$this->turns[]                 = $this->model(
			[ 'functionCall' => [ 'name' => 'site-get' ] ],
			[ 'functionCall' => [ 'name' => 'site-get' ] ]
		);

		$first = $this->ask( 'Leggi il sito due volte' )->get_data();

		$this->assertSame( [ 1, 'model' ], [ count( $first['messages'][0]['calls'] ), $first['next'] ] );
		$this->assertSame( 409, $this->post( $first['id'], [ 'message' => 'Allora?' ] )->get_status(), 'No message while the turn still has calls to run.' );

		$second = $this->post( $first['id'], [] )->get_data();

		$this->assertSame( [ 1, 'model' ], [ count( $second['messages'][0]['calls'] ), $second['next'] ] );
		$this->assertCount( 1, $this->requests, 'The model waits for all the answers of its turn.' );

		$this->turns[] = $this->model( [ 'text' => 'Fatto.' ] );
		$this->post( $first['id'], [] );

		$sent = json_decode( $this->requests[1], true )['contents'];
		$this->assertCount( 3, $sent );
		$this->assertSame( [ 'site-get', 'site-get' ], array_column( array_column( $sent[2]['parts'], 'functionResponse' ), 'name' ) );
	}

	public function test_destructive_calls_wait_for_a_confirmation_and_are_undone_from_the_conversation(): void {
		$this->switch( 'content', 'write' );
		$id            = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'draft',
			]
		);
		$trash         = $this->call( 'content-trash', $this->page( $id ) );
		$this->turns[] = $trash;

		$cancelled = $this->ask( 'Cestina la bozza' )->get_data();

		$this->assertSame( 'confirm', $cancelled['next'] );
		$this->assertEquals(
			[
				[
					'name'  => 'content-trash',
					'label' => 'Move a content to the trash: ' . get_the_title( $id ),
					'args'  => (object) $this->page( $id ),
				],
			],
			$cancelled['confirm']
		);
		$this->assertSame( [], $cancelled['messages'] );
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertEquals( $cancelled['confirm'], $this->open( $cancelled['id'] )['confirm'], 'It still waits when reopened.' );
		$this->assertSame( 409, $this->post( $cancelled['id'], [ 'message' => 'Altro' ] )->get_status(), 'First confirm or cancel.' );
		$this->assertSame( 'barrio_agents_chat_waiting', $this->post( $cancelled['id'], [] )->as_error()->get_error_code(), 'A step without an answer, like a retry, cancels nothing.' );
		$this->assertSame( 'confirm', $this->open( $cancelled['id'] )['next'] );

		$response = $this->post( $cancelled['id'], [ 'confirm' => false ] )->get_data();

		$this->assertSame( [ 'model', [] ], [ $response['next'], $response['confirm'] ] );
		$this->assertSame( 'cancelled', $response['messages'][0]['calls'][0]['status'] );
		$this->assertCount( 1, $this->requests, 'Cancelling does not ask the model.' );
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertSame( [], $this->log( 'ability' ) );

		$this->turns[] = $trash;
		$confirmed     = $this->ask( 'Cestina la bozza' );
		$confirmed     = $this->post( $confirmed->get_data()['id'], [ 'confirm' => true ] )->get_data();

		$call = $confirmed['messages'][0]['calls'][0];
		$this->assertSame( [ 'ok', 'Move a content to the trash: ' . get_the_title( $id ) ], [ $call['status'], $call['label'] ] );
		$this->assertNull( $call['link'], 'The editor refuses a content in the trash.' );
		$this->assertSame( 'trash', get_post_status( $id ) );
		$this->assertSame( [ [ 'barrio-suite/content-trash', 'ok' ] ], $this->log( 'ability', 'status' ) );
		$this->assertSame( (int) Db::var( 'SELECT id FROM ' . Db::table( 'agents_log' ) ), $call['undo'], 'The row of the log to undo it.' );
		$this->assertSame( [ $call['undo'], false ], $this->undo( $confirmed['id'] ) );

		$this->assertSame( 200, $this->rest( "/barrio/v1/agents/log/{$call['undo']}/undo", [] )->get_status() );
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertSame( [ $call['undo'], true ], $this->undo( $confirmed['id'] ), 'Reopened, it shows the call undone, also from the log.' );

		$this->turns[] = $this->model( [ 'text' => 'Cestinata.' ] );
		$this->post( $confirmed['id'], [] );
		$this->assertSame(
			'Later the user undid this change: it is no longer on the site.',
			json_decode( end( $this->requests ), true )['contents'][2]['parts'][0]['functionResponse']['response']['undone'],
			'The model knows the change is undone.'
		);

		Db::query( 'DELETE FROM ' . Db::table( 'agents_log' ) );
		$this->assertSame( [ null, false ], $this->undo( $confirmed['id'] ), 'Without its row of the log, gone after 90 days, no Undo.' );
	}

	public function test_a_turn_with_a_destructive_call_waits_whole_unless_publish_off_refuses_it_anyway(): void {
		$this->switch( 'content', 'write' );
		$draft         = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'draft',
			]
		);
		$online        = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$get           = [
			'functionCall' => [
				'name' => 'content-get',
				'args' => $this->page( $draft ),
			],
		];
		$trash         = static fn( array $page ): array => [
			'functionCall' => [
				'name' => 'content-trash',
				'args' => $page,
			],
		];
		$this->turns[] = $this->model( $get, $trash( $this->page( $draft ) ) );

		$waiting = $this->ask( 'Leggi la bozza e cestinala' )->get_data();

		$this->assertSame( [ 'confirm', [], 2 ], [ $waiting['next'], $waiting['messages'], count( $waiting['confirm'] ) ], 'The reading waits with the trash.' );
		$this->assertSame( [], $this->log( 'ability' ) );

		$this->turns[] = $this->model( $trash( $this->page( $online ) ) );

		$refused = $this->ask( 'Cestina la pagina online' )->get_data();

		$this->assertSame( [ 'model', [] ], [ $refused['next'], $refused['confirm'] ], 'No confirmation for what Publish off refuses.' );
		$this->assertSame( 'denied', $refused['messages'][0]['calls'][0]['status'] );
		$this->assertSame( 'publish', get_post_status( $online ) );
	}

	public function test_what_goes_online_at_once_waits_for_a_confirmation(): void {
		$this->switch( 'banners', 'write' );
		$banner        = static fn( bool $on ): array => [
			'is_enabled' => $on,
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
		$this->turns[] = $this->call( 'banners-create', $banner( false ) );

		$off = $this->ask( 'Prepara un banner spento' )->get_data();

		$this->assertSame( [ 'model', 'ok' ], [ $off['next'], $off['messages'][0]['calls'][0]['status'] ], 'Created off, it is not online.' );
		$id = (int) Db::var( 'SELECT id FROM ' . Db::table( 'banners' ) );

		$this->turns[] = $this->call( 'banners-create', $banner( true ) );
		$created       = $this->ask( 'Metti un banner' )->get_data();
		$this->turns[] = $this->call( 'banners-turn-on', [ 'ids' => [ $id ] ] );
		$turned_on     = $this->ask( 'Accendi il primo' )->get_data();

		$this->assertSame( [ 'confirm', 'confirm' ], [ $created['next'], $turned_on['next'] ] );
		$this->assertSame( [ '0' ], array_column( Db::rows( 'SELECT is_enabled FROM ' . Db::table( 'banners' ) ), 'is_enabled' ), 'Nothing is online before the confirmation.' );

		$this->post( $turned_on['id'], [ 'confirm' => true ] );

		$this->assertSame( '1', Db::var( 'SELECT is_enabled FROM ' . Db::table( 'banners' ) ) );
	}

	public function test_two_steps_of_a_conversation_do_not_run_together(): void {
		global $wpdb;
		$this->turns[] = $this->model( [ 'text' => 'Buongiorno!' ] );
		$id            = $this->post( 0, [ 'message' => 'Ciao' ] )->get_data()['id'];

		$other = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$lock  = 'barrio_agents_chat_' . md5( DB_NAME . '.' . $wpdb->prefix . $id );
		$other->query( "SELECT GET_LOCK('{$lock}', 0)" );
		$this->assertSame( 'barrio_agents_chat_running', $this->post( $id, [] )->as_error()->get_error_code() );
		$this->assertSame( [], $this->requests, 'The model is asked once.' );
		// Chiudere la connessione non basta: il server libera il lock un attimo dopo.
		$other->query( "SELECT RELEASE_LOCK('{$lock}')" );
		$other->close();

		$this->assertSame( 'user', $this->post( $id, [] )->get_data()['next'] );
	}

	public function test_an_unknown_tool_gets_an_error_and_empty_arguments_stay_an_object(): void {
		$this->switch( 'site' );
		$this->turns[] = $this->model(
			[ 'functionCall' => [ 'name' => 'users-list' ] ],
			[
				'functionCall' => [
					'name' => 'site-get',
					'args' => (object) [],
				],
			]
		);

		$response = $this->ask( 'Chi sono gli utenti?' )->get_data();

		$calls = $response['messages'][0]['calls'];
		$this->assertSame( [ 'error', 'ok' ], array_column( $calls, 'status' ) );
		$this->assertSame( 'This tool does not exist or is turned off.', $calls[0]['message'] );

		$this->turns[] = $this->model( [ 'text' => 'Non posso.' ] );
		$this->post( $response['id'], [] );
		// Oggetti e non liste. MySQL riordina le chiavi della conversazione salvata: niente confronti sul testo.
		$sent = json_decode( $this->requests[1] )->contents[1]->parts;
		$this->assertEquals( [ new stdClass(), new stdClass() ], [ $sent[0]->functionCall->args, $sent[1]->functionCall->args ] );
	}

	public function test_after_nine_rounds_the_model_must_answer_with_text(): void {
		$this->switch( 'site' );
		$this->turns = [ $this->model( [ 'text' => 'a' ] ), $this->model( [ 'text' => 'b' ] ) ];

		$this->post( $this->seed( [ $this->user( 'Vecchio' ), ...$this->rounds( 20 ), $this->user( 'Nuovo' ), ...$this->rounds( 8 ) ] ), [] );
		$this->post( $this->seed( [ $this->user( 'Nuovo' ), ...$this->rounds( 9 ) ] ), [] );

		$this->assertSame( 'AUTO', json_decode( $this->requests[0], true )['toolConfig']['functionCallingConfig']['mode'] );
		$this->assertSame( 'NONE', json_decode( $this->requests[1], true )['toolConfig']['functionCallingConfig']['mode'] );
	}

	public function test_only_text_and_functions_of_the_model_are_kept(): void {
		$this->turns = [
			$this->model(
				[
					'inlineData' => [
						'mimeType' => 'image/png',
						'data'     => 'iVBO',
					],
				],
				[ 'text' => 'Ecco.' ]
			),
			$this->model(
				[
					'inlineData' => [
						'mimeType' => 'image/png',
						'data'     => 'iVBO',
					],
				]
			),
		];
		$id          = $this->ask( 'Disegna' )->get_data()['id'];
		$this->assertSame( [ $this->user( 'Disegna' ), $this->model( [ 'text' => 'Ecco.' ] ) ], Conversations::find( $id )['contents'] );

		$again = $this->ask( 'Disegna', $id );
		$this->assertSame( 'barrio_ai_empty', $again->as_error()->get_error_code() );
		$this->assertSame( 'model', $this->open( $id )['next'], 'The message stays, waiting for an answer.' );
	}

	public function test_without_google_ai_the_chat_says_what_is_missing(): void {
		delete_option( 'barrio_google' );

		$this->assertSame( 'barrio_ai_setup', $this->ask( 'Ciao' )->as_error()->get_error_code() );
	}

	public function test_conversations_are_seen_reopened_and_deleted_only_by_who_wrote_them(): void {
		$this->turns = [ $this->model( [ 'text' => 'Ciao!' ] ), $this->model( [ 'text' => 'Eccomi.' ] ) ];
		$mine        = $this->ask( 'Prima' )->get_data()['id'];
		$later       = $this->ask( str_repeat( 'Una domanda molto lunga. ', 10 ) )->get_data()['id'];
		Db::query( 'UPDATE ' . Db::table( 'agents_chats' ) . " SET created_at = '2026-01-01 10:00:00', updated_at = '2026-01-01 10:00:00' WHERE id = {$mine}" );

		$list = $this->rest( '/barrio/v1/agents/chats', [], 'GET' )->get_data();
		$this->assertSame( [ $later, $mine ], array_column( $list, 'id' ), 'The last written first.' );
		$this->assertSame( mb_substr( str_repeat( 'Una domanda molto lunga. ', 10 ), 0, 100 ), $list[0]['title'], 'The first message, shortened.' );
		$this->assertSame( [ 'id', 'title', 'day' ], array_keys( $list[1] ) );
		$this->assertSame( 'Prima', $list[1]['title'] );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->assertSame( [], $this->rest( '/barrio/v1/agents/chats', [], 'GET' )->get_data(), 'Not even administrators see the conversations of others.' );
		$this->assertSame( 404, $this->rest( "/barrio/v1/agents/chats/{$mine}", [], 'GET' )->get_status() );
		$this->assertSame( 404, $this->post( $mine, [ 'message' => 'Mia' ] )->get_status() );
		$this->assertSame( 404, $this->rest( "/barrio/v1/agents/chats/{$mine}", [], 'DELETE' )->get_status() );
		$this->assertNotSame(
			$mine,
			$this->rest(
				'/barrio/v1/agents/chats',
				[
					'id'      => $mine,
					'message' => 'Mia',
				]
			)->get_data()['id'],
			'An id in the body starts a new conversation.'
		);
		$this->assertCount( 2, $this->open( $mine, true )['messages'] );

		$this->assertSame( 200, $this->rest( "/barrio/v1/agents/chats/{$mine}", [], 'DELETE' )->get_status() );
		$this->assertSame( 404, $this->rest( "/barrio/v1/agents/chats/{$mine}", [], 'GET' )->get_status() );
	}

	public function test_conversations_go_90_days_after_the_last_message_and_with_their_user(): void {
		$old    = $this->seed( [ $this->user( 'Vecchia' ) ] );
		$recent = $this->seed( [ $this->user( 'Recente' ) ] );
		Db::query( 'UPDATE ' . Db::table( 'agents_chats' ) . " SET created_at = '2000-01-01', updated_at = '" . gmdate( 'Y-m-d H:i:s', time() - 91 * DAY_IN_SECONDS ) . "' WHERE id = {$old}" );
		Db::query( 'UPDATE ' . Db::table( 'agents_chats' ) . " SET created_at = '2000-01-01', updated_at = '" . gmdate( 'Y-m-d H:i:s', time() - 89 * DAY_IN_SECONDS ) . "' WHERE id = {$recent}" );

		do_action( 'barrio_agents_purge' );
		$this->assertSame( [ (string) $recent ], Db::col( 'SELECT id FROM ' . Db::table( 'agents_chats' ) ) );

		require_once ABSPATH . 'wp-admin/includes/user.php';
		$other = self::factory()->user->create();
		wp_set_current_user( $other );
		$this->seed( [ $this->user( 'Altra' ) ] );
		wp_delete_user( $other );
		$this->assertSame( [ (string) $recent ], Db::col( 'SELECT id FROM ' . Db::table( 'agents_chats' ) ) );
	}

	public function test_attached_files_go_to_the_library_and_the_model_sees_images_and_pdfs(): void {
		$this->switch( 'media', 'write' );
		$pdf = DIR_TESTDATA . '/images/wordpress-gsoc-flyer.pdf';

		$sent = $this->attach(
			'Metti l\'alt alla foto e leggi il volantino',
			[
				'file0' => $this->file( 'canola.jpg' ),
				'file1' => $this->file( 'volantino.pdf', (string) file_get_contents( $pdf ) ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- un file di prova.
				'file2' => $this->file( 'note.txt', 'Colza in fiore' ),
				'file3' => $this->file( 'virus.exe', 'MZ' ),
			]
		)->get_data();

		[ $image, $flyer, $notes ] = array_map( 'intval', Db::col( 'SELECT object_id FROM ' . Db::table( 'agents_log' ) . " WHERE status = 'ok' ORDER BY id" ) );
		$calls                     = $sent['messages'][1]['calls'];
		$this->assertSame( [ 'Metti l\'alt alla foto e leggi il volantino', true ], [ $sent['messages'][0]['text'], $sent['messages'][1]['attached'] ] );
		$this->assertSame(
			[ 'Upload a media file: canola.jpg', 'Upload a media file: volantino.pdf', 'Upload a media file: note.txt', 'Upload a media file: virus.exe' ],
			array_column( $calls, 'label' )
		);
		$this->assertSame( [ 'ok', 'ok', 'ok', 'error' ], array_column( $calls, 'status' ) );
		$this->assertSame( get_edit_post_link( $image, 'raw' ), $calls[0]['link'] );
		$this->assertNull( $calls[3]['undo'] );
		$this->assertSame( [ 'attachment', 'image/jpeg' ], [ get_post_type( $image ), get_post_mime_type( $image ) ] );
		$this->assertSame( array_fill( 0, 4, [ 'chat', 'barrio-suite/media-upload' ] ), $this->log( 'channel', 'ability' ) );
		$this->assertSame( [ [], 'model' ], [ $this->requests, $sent['next'] ], 'The message alone does not ask the model.' );

		$this->turns[] = $this->call(
			'media-update',
			[
				'id'       => $image,
				'alt_text' => 'Colza in fiore',
			]
		);
		$this->post( $sent['id'], [] );
		$parts = json_decode( $this->requests[0], true )['contents'][0]['parts'];

		$this->assertSame( [ 'text', 'text', 'inlineData', 'text', 'inlineData', 'text', 'text', 'text' ], array_map( 'array_key_first', $parts ) );
		$this->assertSame(
			'Attached file, now in the media library: ' . wp_json_encode(
				[
					'file'       => 'canola.jpg',
					'id'         => $image,
					'mime_type'  => 'image/jpeg',
					'source_url' => wp_get_attachment_url( $image ),
				]
			),
			$parts[1]['text']
		);
		$this->assertSame( 'image/jpeg', $parts[2]['inlineData']['mimeType'] );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame( [ 'application/pdf', base64_encode( (string) file_get_contents( $pdf ) ) ], array_values( $parts[4]['inlineData'] ) );
		$this->assertStringContainsString( "\"id\":{$notes}", $parts[5]['text'] );
		$this->assertSame( 'You cannot see the content of this file, only what the text before says about it.', $parts[6]['text'] );
		$this->assertStringStartsWith( 'The file virus.exe could not be uploaded: ', $parts[7]['text'] );

		$confirmed = $this->post( $sent['id'], [ 'confirm' => true ] )->get_data();
		$this->assertSame( 'Colza in fiore', get_post_meta( $image, '_wp_attachment_image_alt', true ) );
		$this->assertSame( 200, $this->rest( "/barrio/v1/agents/log/{$confirmed['messages'][0]['calls'][0]['undo']}/undo", [] )->get_status() );
		$this->assertSame( 200, $this->rest( "/barrio/v1/agents/log/{$calls[1]['undo']}/undo", [] )->get_status() );
		$this->assertNull( get_post( $flyer ), 'Undo deletes the uploaded file.' );

		$this->turns[] = $this->model( [ 'text' => 'Fatto.' ] );
		$this->post( $sent['id'], [] );
		$contents = json_decode( $this->requests[1], true )['contents'];

		$this->assertSame( 'Later this file was deleted: it is no longer in the media library.', $contents[0]['parts'][4]['text'] );
		$this->assertSame( 'image/jpeg', $contents[0]['parts'][2]['inlineData']['mimeType'] );
		$this->assertSame(
			'Later the user undid this change: it is no longer on the site.',
			$contents[2]['parts'][0]['functionResponse']['response']['undone'] ?? null,
			'The uploads are not the answers to the functions of the model.'
		);
		$reopened = $this->open( $sent['id'] )['messages'][1];
		$this->assertSame( [ true, [ false, true, false, false ] ], [ $reopened['attached'], array_column( $reopened['calls'], 'undone' ) ] );
		wp_delete_attachment( $image, true );
		wp_delete_attachment( $notes, true );
	}

	public function test_only_who_can_upload_with_media_write_on_for_the_chat_attaches(): void {
		$this->switch( 'media' );
		$file = $this->file( 'note.txt', 'Colza' );

		$this->assertSame( 0, Module::admin_data( [] )['agents']['chat']['files'] );
		$this->assertSame( 'barrio_agents_chat_files', $this->attach( 'Ciao', [ 'file0' => $file ] )->as_error()?->get_error_code() );

		$this->switch( 'media', 'write' );
		$this->assertSame( wp_max_upload_size(), Module::admin_data( [] )['agents']['chat']['files'] );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'contributor' ] ) );
		wp_get_current_user()->add_cap( Module::CHAT_CAP );
		$this->assertSame( 0, Module::admin_data( [] )['agents']['chat']['files'], 'Without upload_files.' );
		$this->assertSame( 403, $this->attach( 'Ciao', [ 'file0' => $file ] )->get_status() );

		$this->assertSame( [], $this->log( 'id' ) );
		$this->assertSame( '0', Db::var( 'SELECT COUNT(*) FROM ' . Db::table( 'agents_chats' ) ) );
		$this->assertSame(
			[],
			get_posts(
				[
					'post_type'   => 'attachment',
					'post_status' => 'any',
				]
			)
		);
	}

	public function test_the_model_sees_the_newest_files_up_to_20_mb(): void {
		$old           = $this->pdf( 'vecchio.pdf', 12 );
		$new           = $this->pdf( 'nuovo.pdf', 12 );
		$id            = $this->seed(
			[
				[
					'role'  => 'user',
					'parts' => [ [ 'text' => 'Leggi questo' ], [ 'attachment' => $old ] ],
				],
				$this->model( [ 'text' => 'Letto.' ] ),
				[
					'role'  => 'user',
					'parts' => [ [ 'text' => 'E questo' ], [ 'attachment' => $new ] ],
				],
			]
		);
		$this->turns[] = $this->model( [ 'text' => 'Letto.' ] );

		$this->post( $id, [] );
		$contents = json_decode( $this->requests[0], true )['contents'];
		wp_delete_file( (string) get_attached_file( $old ) );
		wp_delete_file( (string) get_attached_file( $new ) );

		$this->assertSame( 'application/pdf', $contents[2]['parts'][1]['inlineData']['mimeType'] );
		$this->assertSame( 'You cannot see the content of this file, only what the text before says about it.', $contents[0]['parts'][1]['text'], 'The older one does not fit any more.' );
	}

	/** @param array<string, array<string, mixed>> $files Il messaggio con dei file, come li manda la pagina. */
	private function attach( string $text, array $files, int $id = 0 ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', $id ? "/barrio/v1/agents/chats/{$id}" : '/barrio/v1/agents/chats' );
		$request->set_body_params( [ 'message' => $text ] );
		$request->set_file_params( $files );
		return rest_do_request( $request );
	}

	/** @return array<string, mixed> Un file come in $_FILES: un'immagine di prova di WordPress o $content. */
	private function file( string $name, ?string $content = null ): array {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$temp = wp_tempnam( $name );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- un file di prova.
		file_put_contents( $temp, $content ?? file_get_contents( DIR_TESTDATA . "/images/{$name}" ) );
		return [
			'name'     => $name,
			'type'     => (string) wp_check_filetype( $name )['type'],
			'tmp_name' => $temp,
			'error'    => 0,
			'size'     => filesize( $temp ),
		];
	}

	// Un PDF nei media che pesa $mb MB.
	private function pdf( string $name, int $mb ): int {
		$id   = self::factory()->attachment->create_object( $name, 0, [ 'post_mime_type' => 'application/pdf' ] );
		$file = (string) get_attached_file( $id );
		wp_mkdir_p( dirname( $file ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- un file di prova.
		file_put_contents( $file, str_repeat( 'a', $mb * MB_IN_BYTES ) );
		return $id;
	}

	/** @return list<array<string, mixed>> $count turni del modello con una funzione, ognuno con la sua risposta. */
	private function rounds( int $count ): array {
		$contents = [];
		for ( $i = 0; $i < $count; $i++ ) {
			$contents[] = [
				'role'  => 'model',
				'parts' => [ [ 'functionCall' => [ 'name' => 'site-get' ] ] ],
			];
			$contents[] = [
				'role'  => 'user',
				'parts' => [
					[
						'functionResponse' => [
							'name'     => 'site-get',
							'response' => [ 'output' => [] ],
						],
					],
				],
			];
		}
		return $contents;
	}

	/** @param array<string, mixed> $body Il passo di una conversazione, o con id 0 il primo messaggio di una nuova. */
	private function post( int $id, array $body ): WP_REST_Response {
		return $this->rest( $id ? "/barrio/v1/agents/chats/{$id}" : '/barrio/v1/agents/chats', $body );
	}

	// Un messaggio e il turno del modello che segue, come fa la pagina.
	private function ask( string $text, int $id = 0 ): WP_REST_Response {
		$sent = $this->post( $id, [ 'message' => $text ] );
		$this->assertSame( 200, $sent->get_status() );
		return $this->post( $sent->get_data()['id'], [] );
	}

	/** @return array<string, mixed> */
	private function open( int $id, bool $as_author = false ): array {
		if ( $as_author ) {
			wp_set_current_user( (int) Db::var( 'SELECT user_id FROM ' . Db::table( 'agents_chats' ) . " WHERE id = {$id}" ) );
		}
		$response = $this->rest( "/barrio/v1/agents/chats/{$id}", [], 'GET' );
		$this->assertSame( 200, $response->get_status() );
		return $response->get_data();
	}

	/** @return array{int|null, bool} Annulla e Annullata della prima funzione della conversazione, riaperta. */
	private function undo( int $id ): array {
		$calls = array_merge( ...array_column( $this->open( $id )['messages'], 'calls' ) );
		return [ $calls[0]['undo'], $calls[0]['undone'] ];
	}

	/** @param list<array<string, mixed>> $contents Una conversazione dell'utente scritta così. */
	private function seed( array $contents ): int {
		return Conversations::save(
			0,
			$contents,
			[
				[
					'role' => 'user',
					'text' => $contents[0]['parts'][0]['text'],
				],
			]
		);
	}

	/** @param array<string, mixed> $body */
	private function rest( string $route, array $body, string $method = 'POST' ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		$request->set_body_params( $body );
		return rest_do_request( $request );
	}

	/** @return array{role: 'user', parts: list<array{text: string}>} */
	private function user( string $text ): array {
		return [
			'role'  => 'user',
			'parts' => [ [ 'text' => $text ] ],
		];
	}

	/** @return array{role: 'model', parts: list<array<string, mixed>>} */
	private function model( array ...$parts ): array {
		return [
			'role'  => 'model',
			'parts' => $parts,
		];
	}

	/**
	 * @param array<string, mixed> $args
	 * @param array<string, mixed> $part
	 * @return array{role: 'model', parts: list<array<string, mixed>>}
	 */
	private function call( string $name, array $args = [], array $part = [] ): array {
		return $this->model(
			[
				'functionCall' => [
					'name' => $name,
					'args' => $args,
				],
			] + $part
		);
	}

	/** @return array{type: string, id: int} */
	private function page( int $id ): array {
		return [
			'type' => 'page',
			'id'   => $id,
		];
	}

	private function switch( string $group, string ...$toggles ): void {
		update_option( 'barrio_agents', [ 'chat' => [ $group => array_fill_keys( [ 'read', ...$toggles ], true ) ] ] );
	}

	/** @return list<list<string|null>> */
	private function log( string ...$columns ): array {
		return array_map( 'array_values', Db::rows( 'SELECT ' . implode( ', ', $columns ) . ' FROM ' . Db::table( 'agents_log' ) . ' ORDER BY id' ) );
	}
}
