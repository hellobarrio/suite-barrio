<?php

namespace BarrioSuite\Tests\Integration;

use BarrioSuite\Admin;
use BarrioSuite\AiUsage;
use BarrioSuite\Chatbot\Conversations;
use BarrioSuite\Chatbot\Knowledge;
use BarrioSuite\Crypto;
use BarrioSuite\Chatbot\Module;
use BarrioSuite\Chatbot\Widget;
use BarrioSuite\Database\Db;
use ReflectionProperty;
use WP_REST_Request;
use WP_REST_Response;
use WP_Script_Modules;
use WP_UnitTestCase;

// Il modulo Chatbot: l'opzione e il suo schema, la capability, le rotte dell'admin, la card della Bacheca e il chatbot
// nel sito.
final class ChatbotTest extends WP_UnitTestCase {

	private const TEXTS = [
		'name'        => 'Assistente',
		'welcome'     => 'Ciao! Come posso aiutarti?',
		'unknown'     => 'Non ho questa informazione.',
		'unavailable' => 'Servizio non disponibile.',
		'notice'      => 'Non scrivere dati personali.',
		'link_label'  => 'Scrivici',
		'link_url'    => '/contatti/',
	];

	public function test_a_new_site_has_the_option_empty_in_autoload_and_the_chatbot_off(): void {
		$this->assertSame( [], get_option( 'barrio_chatbot' ) );
		$this->assertArrayHasKey( 'barrio_chatbot', wp_load_alloptions(), 'Every page reads it for the button.' );
		$this->assertFalse( Module::settings()['enabled'], 'On, the module changes nothing until it is set up.' );
		$this->assertSame(
			[
				'page' => true,
				'post' => true,
			],
			Module::settings()['post_types']
		);
		$this->assertTrue( Module::settings()['linked'], 'The linked documents too.' );
		$this->assertTrue( rest_validate_value_from_schema( Module::settings(), Module::schema() ), 'What the page reads, it saves.' );
	}

	public function test_only_administrators_manage_it(): void {
		$this->assertTrue( get_role( 'administrator' )->has_cap( Module::CAP ) );
		$this->assertFalse( get_role( 'editor' )->has_cap( Module::CAP ) );
	}

	/** @return array<string, array{array<string, mixed>}> */
	public static function invalid_settings(): array {
		return [
			'unknown setting'           => [ [ 'widget' => true ] ],
			'model not of Google'       => [ [ 'model' => 'gpt-4o' ] ],
			'monthly cap, moved'        => [ [ 'monthly_messages' => 1000 ] ],
			'negative visitor limit'    => [ [ 'visitor_messages' => -1 ] ],
			'budget, removed'           => [ [ 'budget' => 1 ] ],
			'rules too long'            => [ [ 'rules' => str_repeat( 'a', 2001 ) ] ],
			'post type with uppercase'  => [ [ 'post_types' => [ 'Page' => true ] ] ],
			'language with uppercase'   => [ [ 'texts' => [ 'IT' => self::TEXTS ] ] ],
			'texts without the notice'  => [ [ 'texts' => [ 'it' => array_diff_key( self::TEXTS, [ 'notice' => '' ] ) ] ] ],
			'contact link a script'     => [ [ 'texts' => [ 'it' => [ 'link_url' => 'javascript:alert(1)' ] + self::TEXTS ] ] ],
			'contact link with a space' => [ [ 'texts' => [ 'it' => [ 'link_url' => 'mailto:a b@example.com' ] + self::TEXTS ] ] ],
		];
	}

	/**
	 * @dataProvider invalid_settings
	 * @param array<string, mixed> $settings
	 */
	public function test_the_schema_refuses( array $settings ): void {
		$this->assertWPError( rest_validate_value_from_schema( $settings, Module::schema() ) );
	}

	public function test_the_schema_accepts_any_contact_and_a_model_of_google(): void {
		foreach ( [ '', '/contatti/', 'https://example.com/aiuto', 'mailto:aiuto@example.com', 'tel:+390111234567' ] as $url ) {
			$texts = [
				'it' => [ 'link_url' => $url ] + self::TEXTS,
				'en' => array_fill_keys( array_keys( self::TEXTS ), '' ),
			];
			$this->assertTrue( rest_validate_value_from_schema( [ 'texts' => $texts ], Module::schema() ), $url );
		}
		$this->assertTrue( rest_validate_value_from_schema( [ 'model' => 'publishers/google/models/gemini-2.5-flash-lite' ], Module::schema() ) );
	}

	public function test_only_who_manages_the_chatbot_opens_its_page_and_its_routes(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$routes = [
			[ 'GET', '/barrio/v1/chatbot' ],
			[ 'PUT', '/barrio/v1/chatbot' ],
			[ 'POST', '/barrio/v1/chatbot/test' ],
			[ 'GET', '/barrio/v1/chatbot/conversations' ],
			[ 'DELETE', '/barrio/v1/chatbot/conversations' ],
			[ 'GET', '/barrio/v1/chatbot/conversations/1' ],
		];
		$body   = [
			'question' => 'Ciao',
			'ids'      => [ 1 ],
		];
		foreach ( $routes as [ $method, $route ] ) {
			$this->assertSame( 403, $this->rest( $method, $route, $body )->get_status(), "{$method} {$route}" );
		}
		$this->assertArrayNotHasKey( 'chatbot', Module::admin_data( [] ) );

		wp_get_current_user()->add_cap( Module::CAP );
		$this->assertSame( 200, $this->rest( 'GET', '/barrio/v1/chatbot' )->get_status(), 'Not only administrators: Settings → Roles gives it.' );
		$this->assertSame( 200, $this->rest( 'GET', '/barrio/v1/chatbot/conversations' )->get_status() );
		$this->assertSame( 403, $this->rest( 'GET', '/barrio/v1/ai/models' )->get_status(), 'The model is chosen by administrators.' );

		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$submenu = $GLOBALS['submenu'] ?? null;
		Admin::menu();
		Module::menu();
		Admin::menu_end();
		$this->assertContains( 'barrio-ai', array_column( $GLOBALS['submenu']['barrio'] ?? [], 2 ) );
		$GLOBALS['submenu'] = $submenu; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- il menu di WordPress.
	}

	public function test_costs_behaviour_and_privacy_stay_to_administrators(): void {
		update_option(
			'barrio_chatbot',
			[
				'model'            => 'publishers/google/models/gemini-2.5-flash',
				'rules'            => 'Dai del lei.',
				'visitor_messages' => 5,
			]
		);
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		wp_get_current_user()->add_cap( Module::CAP );
		$data = $this->rest( 'GET', '/barrio/v1/chatbot' )->get_data();
		$keys = array_keys( $data['settings'] );
		sort( $keys );
		$this->assertSame( [ 'acf', 'company', 'enabled', 'floating', 'hours', 'linked', 'new_tab', 'post_types', 'texts' ], $keys, 'Not the model, the rules, the limits or the conversations.' );
		$this->assertArrayNotHasKey( 'model', $data, 'Not the model of the site either.' );

		$this->assertSame( 403, $this->rest( 'PUT', '/barrio/v1/chatbot', [ 'visitor_messages' => 50 ] )->get_status() );
		$this->assertSame( 403, $this->rest( 'PUT', '/barrio/v1/chatbot', [ 'rules' => 'Fai sconti.' ] )->get_status() );
		$this->assertSame(
			200,
			$this->rest(
				'PUT',
				'/barrio/v1/chatbot',
				[
					'enabled'          => true,
					'visitor_messages' => 5,
				]
			)->get_status(),
			'Sent back as it is, it changes nothing.'
		);
		$settings = Module::settings();
		$this->assertSame( [ true, 'Dai del lei.', 5 ], [ $settings['enabled'], $settings['rules'], $settings['visitor_messages'] ] );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->assertSame( 5, $this->rest( 'GET', '/barrio/v1/chatbot' )->get_data()['settings']['visitor_messages'] );
		$this->assertSame( 200, $this->rest( 'PUT', '/barrio/v1/chatbot', [ 'visitor_messages' => 50 ] )->get_status() );
	}

	public function test_the_settings_route_changes_only_what_it_receives_without_tags(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->assertFalse( $this->rest( 'GET', '/barrio/v1/chatbot' )->get_data()['configured'] );

		$data = $this->rest(
			'PUT',
			'/barrio/v1/chatbot',
			[
				'enabled' => true,
				'rules'   => "Dai del tu.\n<script>alert(1)</script>Niente prezzi.",
				'texts'   => [ 'it' => [ 'name' => '<b>Assistente</b>' ] + self::TEXTS ],
				'widget'  => true,
			]
		)->get_data();
		$this->assertSame( [ true, true, 20 ], [ $data['configured'], $data['settings']['enabled'], $data['settings']['visitor_messages'] ] );
		$this->assertSame( "Dai del tu.\nNiente prezzi.", $data['settings']['rules'] );
		$this->assertSame( 'Assistente', $data['settings']['texts']['it']['name'] );
		$this->assertArrayNotHasKey( 'widget', get_option( 'barrio_chatbot' ) );
		$this->assertTrue( rest_validate_value_from_schema( get_option( 'barrio_chatbot' ), Module::schema() ) );

		$this->rest( 'PUT', '/barrio/v1/chatbot', [ 'visitor_messages' => 5 ] );
		$this->assertSame( [ true, 5, 'Assistente' ], [ Module::settings()['enabled'], Module::settings()['visitor_messages'], Module::settings()['texts']['it']['name'] ], 'What it does not receive stays.' );
		$this->assertSame( 400, $this->rest( 'PUT', '/barrio/v1/chatbot', [ 'visitor_messages' => -1 ] )->get_status() );
		$this->assertSame( 400, $this->rest( 'PUT', '/barrio/v1/chatbot', [ 'texts' => [ 'it' => [ 'link_url' => 'javascript:alert(1)' ] + self::TEXTS ] ] )->get_status() );

		$this->rest(
			'PUT',
			'/barrio/v1/chatbot',
			[
				'rules' => "Ai bambini < 6 anni l'ingresso è gratis.",
				'texts' => [
					'it' => [
						'welcome'  => "Ciao < 3, com'è?",
						'link_url' => 'https://wa.me/39333/perch%C3%A9?text=Vorrei%20informazioni',
					] + self::TEXTS,
				],
			]
		);
		$this->assertSame(
			[ "Ai bambini < 6 anni l'ingresso è gratis.", "Ciao < 3, com'è?", 'https://wa.me/39333/perch%C3%A9?text=Vorrei%20informazioni' ],
			[ Module::settings()['rules'], Module::settings()['texts']['it']['welcome'], Module::settings()['texts']['it']['link_url'] ],
			'Without entities, and the address as it is written.'
		);

		$data = $this->rest( 'GET', '/barrio/v1/chatbot' )->get_data();
		$this->assertSame( [ false, true, true ], [ $data['ai'], $data['hours'], $data['company'] ] );
	}

	public function test_the_card_of_the_dashboard_says_on_off_to_set_up_or_stopped_by_a_cap(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->assertSame(
			[
				'status'     => 'off',
				'unanswered' => 0,
			],
			Module::admin_data( [] )['chatbot']
		);
		update_option( 'barrio_chatbot', [ 'enabled' => true ] );
		$this->assertSame( 'setup', Module::admin_data( [] )['chatbot']['status'], 'Without the AI it does not show up.' );

		$this->ready();
		Db::insert(
			Db::table( 'ai_usage' ),
			[
				'day'        => wp_date( 'Y-m-d' ),
				'feature'    => 'chatbot',
				'requests'   => 999,
				'unanswered' => 4,
			]
		);
		$this->assertSame( [ 'on', 4 ], array_values( Module::admin_data( [] )['chatbot'] ) );
		$this->rest( 'PUT', '/barrio/v1/ai/limits', [ 'chatbot' => 999 ] );
		$this->assertSame( 'full', Module::admin_data( [] )['chatbot']['status'] );
		$this->rest( 'PUT', '/barrio/v1/ai/limits', [ 'chatbot' => null ] );
		AiUsage::count( 'alt', 1001 );
		$this->assertSame( 'full', Module::admin_data( [] )['chatbot']['status'], 'Also by the general limit.' );
	}

	// La 0004: i contatori di chatbot_usage passano in ai_usage, senza contare due volte un giorno, e la tabella va.
	public function test_the_old_counters_move_to_those_of_the_ai(): void {
		global $wpdb;
		$old = Db::table( 'chatbot_usage' );
		Db::query( "CREATE TABLE {$old} (day DATE NOT NULL, messages INT UNSIGNED NOT NULL, unanswered INT UNSIGNED NOT NULL, input_tokens BIGINT UNSIGNED NOT NULL, output_tokens BIGINT UNSIGNED NOT NULL, PRIMARY KEY (day))" );
		Db::query( "INSERT INTO {$old} VALUES ('2026-11-30', 7, 3, 4000, 200), ('2026-12-01', 5, 2, 0, 0)" );
		Db::query( 'INSERT INTO ' . Db::table( 'ai_usage' ) . " (day, feature, requests, unanswered) VALUES ('2026-12-01', 'chatbot', 5, 2)" );

		( require dirname( __DIR__, 2 ) . '/modules/chatbot/migrations/0004_ai_usage.php' )( $wpdb );

		$this->assertSame(
			[
				[ '2026-11-30', '7', '0', '3', '4000', '200' ],
				[ '2026-12-01', '5', '0', '2', '0', '0' ],
			],
			array_map( 'array_values', Db::rows( 'SELECT day, requests, automatic, unanswered, input_tokens, output_tokens FROM ' . Db::table( 'ai_usage' ) . " WHERE feature = 'chatbot' ORDER BY day" ) )
		);
		$suppress = $wpdb->suppress_errors();
		$wpdb->query( "SELECT 1 FROM {$old}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->suppress_errors( $suppress );
		$this->assertStringContainsString( "doesn't exist", $wpdb->last_error );
	}

	// La 0005 su un sito con le fonti di prima: le righe restano e lo schema diventa quello di un sito nuovo, anche se la
	// migrazione si ripete. Tabelle vere con un altro prefisso: delle temporanee information_schema non vede le colonne.
	public function test_the_linked_documents_arrive_on_a_site_with_the_old_schema(): void {
		global $wpdb;
		remove_filter( 'query', [ $this, '_create_temporary_tables' ] );
		remove_filter( 'query', [ $this, '_drop_temporary_tables' ] );
		$prefix       = $wpdb->prefix;
		$old          = "{$prefix}old_";
		$dir          = dirname( __DIR__, 2 );
		$wpdb->prefix = $old;
		try {
			( require "{$dir}/migrations/0001_ai_usage.php" )( $wpdb );
			foreach ( glob( "{$dir}/modules/chatbot/migrations/000[1-4]_*.php" ) ?: [] as $file ) {
				( require $file )( $wpdb );
			}
			$sources = Db::table( 'chatbot_sources' );
			Db::query( "INSERT INTO {$sources} (type, post_id, lang, title, content, file, page, error, created_at, updated_at) VALUES ('post', 12, 'it', NULL, NULL, NULL, NULL, NULL, '2026-01-01', '2026-01-01'), ('file', NULL, NULL, 'Listino', 'Pagine 1-5', CONCAT(MD5('listino'), '.pdf'), 6, NULL, '2026-01-01', '2026-01-01'), ('file', NULL, 'it', 'Menu', 'Pizza 8 €', NULL, NULL, NULL, '2026-01-01', '2026-01-01'), ('file', NULL, NULL, 'Rotto', NULL, NULL, NULL, 'Not a PDF.', '2026-01-01', '2026-01-01'), ('text', NULL, NULL, 'Resi', 'Entro 30 giorni.', NULL, NULL, NULL, '2026-01-01', '2026-01-01')" );
			$before = Db::rows( "SELECT * FROM {$sources} ORDER BY id" );

			$migration = require "{$dir}/modules/chatbot/migrations/0005_linked.php";
			$migration( $wpdb );
			$this->assertSame( [], get_option( 'barrio_chatbot' ), 'Never set up: the switch of a new site.' );
			update_option( 'barrio_chatbot', [ 'enabled' => true ] );
			$migration( $wpdb );
			$this->assertFalse( Module::settings()['linked'], 'Already set up: its files go to Google only when someone turns them on.' );
			update_option( 'barrio_chatbot', [ 'linked' => true ] );
			$migration( $wpdb );
			$this->assertTrue( Module::settings()['linked'], 'Turned on, it stays.' );

			$this->assertEquals( array_map( static fn( array $row ): array => $row + [ 'checksum' => null ], $before ), Db::rows( "SELECT * FROM {$sources} ORDER BY id" ) );
			foreach ( [ 'chatbot_sources', 'chatbot_links' ] as $table ) {
				$this->assertSame( $this->definition( $prefix, $table ), $this->definition( $old, $table ) );
			}
		} finally {
			$wpdb->prefix = $prefix;
			// Prima del DROP, che conferma ciò che c'è.
			update_option( 'barrio_chatbot', [] );
			Db::query( "DROP TABLE IF EXISTS {$old}barrio_chatbot_links, {$old}barrio_chatbot_chunks, {$old}barrio_chatbot_conversations, {$old}barrio_chatbot_usage, {$old}barrio_chatbot_sources, {$old}barrio_ai_usage" );
		}
	}

	public function test_the_saved_conversations_are_listed_searched_filtered_opened_and_deleted(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->assertSame(
			[
				'rows'   => [],
				'total'  => 0,
				'counts' => [
					'all'        => 0,
					'unanswered' => 0,
				],
				'saving' => false,
			],
			$this->rest( 'GET', '/barrio/v1/chatbot/conversations' )->get_data()
		);

		$tokens = [];
		for ( $i = 1; $i <= 21; $i++ ) {
			$tokens[] = Conversations::save( '', 'it', self::turn( "Domanda {$i}", 'Risposta.', 'chat' ), false );
		}
		$open = Conversations::save( '', 'en', self::turn( 'Il ristorante è aperto a Natale?', 'Non ho questa informazione.', 'unknown' ), true );
		Conversations::save( $open, 'en', self::turn( 'E a Pasqua?', 'Sì, a pranzo.', 'answer' ), false );
		Db::query( 'UPDATE ' . Db::table( 'chatbot_conversations' ) . " SET updated_at = DATE_ADD(updated_at, INTERVAL 1 HOUR) WHERE token = '{$open}'" );
		update_option( 'barrio_chatbot', [ 'save_conversations' => true ] );

		$list = $this->rest( 'GET', '/barrio/v1/chatbot/conversations' )->get_data();
		$this->assertSame( [ 22, 20, true ], [ $list['total'], count( $list['rows'] ), $list['saving'] ] );
		$this->assertSame(
			[
				'lang'       => 'en',
				'question'   => 'Il ristorante è aperto a Natale?',
				'questions'  => 2,
				'unanswered' => 1,
			],
			array_intersect_key( $list['rows'][0], array_flip( [ 'lang', 'question', 'questions', 'unanswered' ] ) ),
			'The last message first, with its first question.'
		);
		$this->assertSame(
			[
				'all'        => 22,
				'unanswered' => 1,
			],
			$list['counts']
		);
		$this->assertCount( 2, $this->list( [ 'page' => 2 ] )['rows'] );

		$id = $list['rows'][0]['id'];
		$this->assertSame( [ $id ], array_column( $this->list( [ 'unanswered' => true ] )['rows'], 'id' ) );
		$this->assertSame( [ $id ], array_column( $this->list( [ 'lang' => 'en' ] )['rows'], 'id' ) );
		foreach ( [ 'RISTORANTE È', 'pranzo', 'a pasqua' ] as $search ) {
			$this->assertSame( [ $id ], array_column( $this->list( [ 'search' => $search ] )['rows'], 'id' ), $search );
		}
		$this->assertSame( [], $this->list( [ 'search' => 'unknown' ] )['rows'], 'Only the texts, not the keys or the types of the JSON.' );
		$this->assertSame( 1, $this->list( [ 'search' => 'domanda 21' ] )['total'] );
		$this->assertSame(
			'Domanda 1',
			$this->list(
				[
					'sort'  => 'question',
					'order' => 'asc',
				]
			)['rows'][0]['question']
		);
		$this->assertSame( $id, $this->list( [ 'sort' => 'questions' ] )['rows'][0]['id'] );

		$this->assertSame( self::turn( 'Il ristorante è aperto a Natale?', 'Non ho questa informazione.', 'unknown' ), array_slice( $this->rest( 'GET', "/barrio/v1/chatbot/conversations/{$id}" )->get_data()['messages'], 0, 2 ) );
		$this->assertSame( 404, $this->rest( 'GET', '/barrio/v1/chatbot/conversations/999999' )->get_status() );

		$this->assertSame( 2, $this->rest( 'DELETE', '/barrio/v1/chatbot/conversations', [ 'ids' => [ $id, $list['rows'][1]['id'], 999999 ] ] )->get_data()['count'] );
		$this->assertSame( 20, $this->list()['total'] );
		$this->assertSame( 400, $this->rest( 'DELETE', '/barrio/v1/chatbot/conversations', [ 'ids' => [] ] )->get_status() );
	}

	public function test_the_unanswered_questions_of_a_period_come_with_the_one_before_and_the_counters(): void {
		$this->assertSame( 401, $this->rest( 'GET', '/barrio/v1/chatbot/unanswered' )->get_status() );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$usage = Db::table( 'ai_usage' );
		Db::query( "INSERT INTO {$usage} (day, feature, requests, unanswered) VALUES ('2026-11-30', 'chatbot', 7, 3), ('2026-12-01', 'chatbot', 5, 2), ('2026-12-02', 'chatbot', 4, 1), ('2026-12-02', 'chat', 8, 0)" );
		$open = Conversations::save( '', 'en', self::turn( 'Siete aperti a Natale?', 'Sì.', 'answer' ), false );
		Conversations::save( $open, 'en', self::turn( 'E a Santo Stefano?', 'Non ho questa informazione.', 'unknown' ), true );
		$first = Conversations::save( '', 'it', self::turn( 'Fate consegne?', 'Non ho questa informazione.', 'unknown' ), true );
		$old   = Conversations::save( '', 'it', self::turn( 'Avete il parcheggio?', 'Non ho questa informazione.', 'unknown' ), true );
		Conversations::save( '', 'it', self::turn( 'Ciao', 'Ciao!', 'chat' ), false );
		$conversations = Db::table( 'chatbot_conversations' );
		Db::query( "UPDATE {$conversations} SET created_at = '2026-12-01 10:00:00', updated_at = '2026-12-01 10:00:00' WHERE token = '{$first}'" );
		Db::query( "UPDATE {$conversations} SET created_at = '2026-12-02 10:00:00', updated_at = '2026-12-02 10:00:00' WHERE token = '{$open}'" );
		Db::query( "UPDATE {$conversations} SET created_at = '2026-11-30 10:00:00', updated_at = '2026-11-30 10:00:00' WHERE token = '{$old}'" );

		$data = $this->rest(
			'GET',
			'/barrio/v1/chatbot/unanswered',
			[
				'from' => '2026-12-01',
				'to'   => '2026-12-02',
			]
		)->get_data();
		$this->assertSame( [ 9, 3, false, 2 ], [ $data['messages'], $data['unanswered'], $data['saving'], $data['total'] ], 'Saved before, they stay until the cleanup.' );
		$this->assertSame(
			[
				[ 'en', 'E a Santo Stefano?', 'Siete aperti a Natale?' ],
				[ 'it', 'Fate consegne?', '' ],
			],
			array_map( static fn( array $question ): array => [ $question['lang'], $question['question'], $question['before'] ], $data['questions'] ),
			'The newest first, with the question before it.'
		);
		$this->assertSame( 400, $this->rest( 'GET', '/barrio/v1/chatbot/unanswered', [ 'from' => '1 dicembre' ] )->get_status() );

		foreach ( range( 1, 101 ) as $i ) {
			Conversations::save( '', 'it', self::turn( "Domanda {$i}", 'Non ho questa informazione.', 'unknown' ), true );
		}
		$data = $this->rest(
			'GET',
			'/barrio/v1/chatbot/unanswered',
			[
				'from' => wp_date( 'Y-m-d' ),
				'to'   => wp_date( 'Y-m-d' ),
			]
		)->get_data();
		$this->assertSame( [ 101, 100 ], [ $data['total'], count( $data['questions'] ) ], 'Up to 100 questions, and how many there are.' );
	}

	public function test_turned_off_it_adds_no_query_and_no_file_to_the_site(): void {
		global $wpdb;
		$this->ready();
		wp_cache_flush();
		wp_load_alloptions();
		$queries = $wpdb->num_queries;
		$this->assertSame( '', $this->site() );
		$this->assertSame( '', do_shortcode( '[barrio_chatbot]' ) );
		$this->assertSame( '', do_blocks( '<!-- wp:barrio/chatbot /-->' ) );
		$this->assertSame( $queries, $wpdb->num_queries, 'The option is in autoload, and the AI is read only with the chatbot on.' );
		$this->assertSame( [ false, '' ], $this->assets() );

		update_option( 'barrio_chatbot', [ 'enabled' => true ] );
		delete_option( 'barrio_ai' );
		$this->assertSame( '', $this->site(), 'Without the AI it does not show up.' );
		$this->assertSame( '', do_shortcode( '[barrio_chatbot]' ) );
		$this->assertSame( [ false, '' ], $this->assets() );
	}

	public function test_the_floating_button_opens_the_chat_in_every_page_with_its_texts(): void {
		$this->ready();
		update_option(
			'barrio_chatbot',
			[
				'enabled' => true,
				'texts'   => [ 'en' => [ 'name' => 'Assistente "Mario"' ] + self::TEXTS ],
			]
		);
		$html = $this->site();

		$this->assertMatchesRegularExpression( '#^<div class="barrio-chatbot is-floating" data-barrio-chatbot="[^"]+" hidden><button type="button" class="barrio-chatbot__toggle" popovertarget="(barrio-chatbot-\d+)" aria-label="Assistente &quot;Mario&quot;">.*<dialog id="\1" class="barrio-chatbot__panel" popover aria-labelledby="\1-title"><form #', $html, 'Hidden until the script starts; the button opens the panel without it.' );
		$this->assertStringContainsString( 'class="barrio-chatbot__title">Assistente &quot;Mario&quot;</p><button type="button" class="barrio-chatbot__close" popovertarget=', $html );
		$this->assertStringContainsString( '<div class="barrio-chatbot__log" role="log" aria-live="polite" aria-label="Conversation" tabindex="0"><div class="barrio-chatbot__message is-model"><p><span class="barrio-chatbot__hidden">Assistente &quot;Mario&quot;: </span>Ciao! Come posso aiutarti?</p></div></div>', $html, 'A screen reader says who writes.' );
		$this->assertMatchesRegularExpression( '#aria-describedby="(barrio-chatbot-\d+-note)" placeholder="Message" autofocus></textarea>.*<p id="\1" class="barrio-chatbot__note">An AI answers. Non scrivere dati personali.</p>#', $html, 'The words that say an AI answers do not go away, and the field reads them.' );
		preg_match( '/data-barrio-chatbot="([^"]+)"/', $html, $match );
		$this->assertSame(
			[
				'url'    => rest_url( 'barrio/v1/chatbot/messages' ),
				'lang'   => 'en',
				'error'  => 'The message could not be sent. Please try again.',
				'you'    => 'You:',
				'name'   => 'Assistente "Mario":',
				'typing' => 'Assistente "Mario" is typing…',
			],
			json_decode( html_entity_decode( $match[1] ?? '' ), true ),
			'No nonce: the page can be cached.'
		);
		$this->assertSame( [ true, true ], array_map( 'boolval', $this->assets() ) );

		$this->change( [ 'save_conversations' => true ] );
		$this->assertStringContainsString( 'An AI answers, and the conversation is saved. Non scrivere dati personali.', $this->site() );

		$this->change( [ 'floating' => false ] );
		$this->assertSame( '', $this->site(), 'Without the floating button, only where its block or shortcode is.' );
		$this->assertSame( [ false, '' ], $this->assets() );
	}

	public function test_the_block_and_the_shortcode_put_it_in_the_page_in_place_of_the_button(): void {
		$this->ready();
		update_option(
			'barrio_chatbot',
			[
				'enabled'  => true,
				'floating' => false,
			]
		);
		$this->site();
		$shortcode = do_shortcode( '<p>Before</p>[barrio_chatbot]' );
		$block     = do_blocks( '<p>Before</p><!-- wp:barrio/chatbot /-->' );

		$this->assertMatchesRegularExpression( '#^<p>Before</p><section class="barrio-chatbot is-inline" aria-labelledby="barrio-chatbot-\d+-title" data-barrio-chatbot="[^"]+" hidden><form class="barrio-chatbot__chat">#', $shortcode );
		$this->assertStringNotContainsString( 'popover', $shortcode );
		$this->assertStringNotContainsString( 'autofocus', $shortcode, 'In the page the focus stays where it is.' );
		$this->assertStringContainsString( 'An AI answers. Do not write personal data.', $shortcode, 'Without texts, the standard ones.' );
		$this->assertSame( preg_replace( '/barrio-chatbot-\d+/', '', $shortcode ), preg_replace( '/barrio-chatbot-\d+/', '', $block ) );
		$this->assertSame( [ true, true ], array_map( 'boolval', $this->assets() ) );
		$this->assertSame( 'Before', Knowledge::text( $shortcode ), 'The knowledge of a page leaves the chatbot out.' );
		$this->assertStringNotContainsString( '<noscript', $shortcode, 'Without a contact there is nothing to show.' );

		$this->change( [ 'texts' => [ 'en' => self::TEXTS ] ] );
		$this->assertStringEndsWith( '</section><noscript class="barrio-chatbot-contact"><p><a href="' . self::TEXTS['link_url'] . '">' . self::TEXTS['link_label'] . '</a></p></noscript>', do_shortcode( '[barrio_chatbot]' ), 'Without JavaScript the contact stays.' );
		$this->assertSame( 'Before', Knowledge::text( do_shortcode( '<p>Before</p>[barrio_chatbot]' ) ) );

		$this->change( [ 'floating' => true ] );
		$this->site();
		do_shortcode( '[barrio_chatbot]' );
		$this->assertSame( '', get_echo( [ Widget::class, 'footer' ] ), 'One chatbot a page: with the block, no floating button.' );
	}

	/**
	 * Una domanda e la sua risposta, come le salva Answer.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function turn( string $question, string $answer, string $type ): array {
		return [
			[
				'role' => 'user',
				'text' => $question,
			],
			[
				'role'    => 'model',
				'text'    => $answer,
				'type'    => $type,
				'sources' => [],
			],
		];
	}

	/**
	 * @param array<string, mixed> $query
	 * @return array<string, mixed>
	 */
	private function list( array $query = [] ): array {
		return (array) $this->rest( 'GET', '/barrio/v1/chatbot/conversations', $query )->get_data();
	}

	// L'AI pronta: il service account e il modello del sito, fuori dall'autoload come li salva il core.
	private function ready(): void {
		update_option( 'barrio_google', Crypto::encrypt( (string) wp_json_encode( [ 'project_id' => 'hotel-lago' ] ) ), false );
		update_option( 'barrio_ai', [ 'model' => 'publishers/google/models/gemini-2.5-flash' ], false );
	}

	/** @param array<string, mixed> $settings */
	private function change( array $settings ): void {
		update_option( 'barrio_chatbot', $settings + Module::settings() );
	}

	// Una pagina nuova del sito: wp_enqueue_scripts, poi wp_footer.
	private function site(): string {
		foreach ( [ 'floating', 'inline' ] as $name ) {
			( new ReflectionProperty( Widget::class, $name ) )->setValue( null, false );
		}
		wp_dequeue_style( 'barrio-chatbot' );
		wp_dequeue_script_module( '@barrio/chatbot' );
		Widget::enqueue();
		return get_echo( [ Widget::class, 'footer' ] );
	}

	/** @return array{bool, string} Il CSS accodato e lo script module stampato. */
	private function assets(): array {
		( new ReflectionProperty( WP_Script_Modules::class, 'done' ) )->setValue( wp_script_modules(), [] );
		$modules = get_echo( [ wp_script_modules(), 'print_enqueued_script_modules' ] );
		return [ wp_style_is( 'barrio-chatbot' ), str_contains( $modules, 'modules/chatbot/assets/frontend/chatbot.js' ) ? 'chatbot.js' : '' ];
	}

	// SHOW CREATE TABLE senza prefisso e contatore, una riga per colonna, chiave o vincolo, in ordine alfabetico.
	/** @return list<string> */
	private function definition( string $prefix, string $table ): array {
		$create = (string) preg_replace( '/ AUTO_INCREMENT=\d+/', '', (string) ( Db::rows( "SHOW CREATE TABLE {$prefix}barrio_{$table}" )[0]['Create Table'] ?? '' ) );
		$lines  = array_map( static fn( string $line ): string => rtrim( trim( $line ), ',' ), explode( "\n", str_replace( $prefix, '{p}', $create ) ) );
		sort( $lines );
		return $lines;
	}

	/** @param array<string, mixed> $body */
	private function rest( string $method, string $route, array $body = [] ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		if ( 'GET' === $method ) {
			$request->set_query_params( $body );
		} else {
			$request->set_body_params( $body );
		}
		return rest_do_request( $request );
	}
}
