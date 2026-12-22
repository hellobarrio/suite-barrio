<?php

namespace BarrioWhatsappRouter\Tests;

use BarrioWhatsappRouter\Links;
use BarrioWhatsappRouter\Meta;
use BarrioWhatsappRouter\Queue;
use BarrioWhatsappRouter\Schema;
use BarrioWhatsappRouter\Signature;
use BarrioWhatsappRouter\Sites;
use BarrioWhatsappRouter\Webhook;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

// Collegare e scollegare un numero, con Meta e i siti simulati su pre_http_request e i tocchi dal webhook.
final class LinksTest extends WP_UnitTestCase {

	private const PHONE = '+393331234567';

	/** @var list<array{string, array<string, mixed>}> */
	private array $sent = [];

	/** @var array{int, array<string, mixed>} Codice e corpo della risposta di Meta. */
	private array $meta = [ 200, [ 'messages' => [ [ 'id' => 'wamid.out' ] ] ] ];

	/** @var array{int, array<string, mixed>} Codice e corpo della risposta dei siti. */
	private array $answer = [ 200, [ 'linked' => true ] ];

	/** @var array{id: int, secret: string} */
	private array $site;

	private int $wamid = 0;

	public function set_up(): void {
		parent::set_up();
		$_SERVER['HTTPS'] = 'on';
		Meta::save(
			[
				'phone_id' => '1065',
				'phone'    => '+39 02 1234 5678',
				'token'    => 'meta-token',
				'secret'   => 'app-secret',
				'template' => 'collega_whatsapp',
			] + Meta::settings()
		);
		$this->site = $this->add( 'Libreria', 'https://libreria.example.com' );
		add_filter(
			'pre_http_request',
			function ( mixed $pre, array $args, string $url ): array {
				if ( rest_url( Queue::ROUTE ) === $url ) {
					return [
						'headers'  => [],
						'body'     => '',
						'response' => [ 'code' => 204 ],
						'cookies'  => [],
					];
				}
				$this->sent[]    = [ $url, $args ];
				[ $code, $body ] = str_starts_with( $url, 'https://graph.facebook.com/' ) ? $this->meta : $this->answer;
				return [
					'headers'  => [],
					'body'     => (string) wp_json_encode( $body ),
					'response' => [ 'code' => $code ],
					'cookies'  => [],
				];
			},
			10,
			3
		);
	}

	public function tear_down(): void {
		unset( $_SERVER['HTTPS'] );
		parent::tear_down();
	}

	public function test_a_site_asks_and_the_template_goes_with_two_buttons_bound_to_the_user(): void {
		$response = $this->ask( 7, " Mario\n\tRossi " );

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( [ self::PHONE, '+39 02 1234 5678' ], [ $response->get_data()['phone'], $response->get_data()['number'] ] );
		$this->assertEqualsWithDelta( time() + DAY_IN_SECONDS, $response->get_data()['expires'], 5 );
		[ $url, $args ] = $this->sent[0];
		$this->assertSame( [ 'https://graph.facebook.com/' . Meta::VERSION . '/1065/messages', 'Bearer meta-token' ], [ $url, $args['headers']['Authorization'] ] );
		$template = json_decode( $args['body'], true );
		$this->assertSame( [ 'whatsapp', '393331234567', 'template' ], [ $template['messaging_product'], $template['to'], $template['type'] ] );
		$this->assertSame( [ 'collega_whatsapp', [ 'code' => 'it' ] ], [ $template['template']['name'], $template['template']['language'] ] );
		[ $body, $collega, $nonio ] = $template['template']['components'];
		$this->assertSame( [ 'Mario Rossi', 'Libreria' ], array_column( $body['parameters'], 'text' ) );
		$this->assertSame( [ 'quick_reply', '0', 'quick_reply', '1' ], [ $collega['sub_type'], $collega['index'], $nonio['sub_type'], $nonio['index'] ] );
		$this->assertSame( 1, preg_match( '/^link:7:([0-9a-f]{32})$/', $collega['parameters'][0]['payload'], $token ) );
		$this->assertSame( "deny:7:{$token[1]}", $nonio['parameters'][0]['payload'] );
		$this->assertSame(
			[
				'user_id'    => '7',
				'user_name'  => 'Mario Rossi',
				'token_hash' => hash( 'sha256', "7:{$token[1]}" ),
				'linked_at'  => null,
			],
			array_intersect_key( $this->row(), array_flip( [ 'user_id', 'user_name', 'token_hash', 'linked_at' ] ) )
		);

		$this->assertSame( 'rest_invalid_param', $this->ask( 7, 'Mario', '393331234567' )->as_error()->get_error_code() );
		$this->assertSame( 'hb_whatsapp_name', $this->ask( 7, " \n " )->as_error()->get_error_code() );
		$unsigned = new WP_REST_Request( 'POST', '/barrio-whatsapp/v1/links' );
		$unsigned->set_body_params(
			[
				'phone' => self::PHONE,
				'user'  => 7,
				'name'  => 'Mario',
			]
		);
		$this->assertSame( 401, rest_do_request( $unsigned )->get_status() );
	}

	public function test_a_request_sends_the_template_and_replaces_the_waiting_one(): void {
		// Il limite al giorno ha il suo test.
		foreach ( [ "site_{$this->site['id']}", md5( self::PHONE ) ] as $limit ) {
			add_filter( "pre_transient_hb_whatsapp_limit_{$limit}", static fn(): array => [ 0, time() + DAY_IN_SECONDS ] );
		}
		$this->meta = [ 400, [ 'error' => [ 'message' => 'Template name does not exist in the translation' ] ] ];
		$error      = $this->ask( 7 )->as_error();
		$this->assertSame( [ 'hb_whatsapp_meta', 'Template name does not exist in the translation', 502 ], [ $error->get_error_code(), $error->get_error_message(), $error->get_error_data()['status'] ] );
		$this->assertNull( $this->row(), 'A template that did not go does not count.' );
		$this->meta = [ 200, [] ];

		$this->assertSame( 201, $this->ask( 7 )->get_status() );
		$this->assertSame( 201, $this->ask( 7, 'Mario Bianchi' )->get_status() );
		$this->assertSame( [ '7', 'Mario Bianchi' ], [ $this->row()['user_id'], $this->row()['user_name'] ], 'Send again saves the name again.' );
		$this->assertSame( 201, $this->ask( 8, str_repeat( 'è', 70 ) )->get_status() );
		$this->assertSame( [ '8', str_repeat( 'è', 60 ) ], [ $this->row()['user_id'], $this->row()['user_name'] ], 'A new request replaces the waiting one.' );

		Meta::save( [ 'token' => '' ] + Meta::settings() );
		$this->assertSame( [ 'hb_whatsapp_meta', 503 ], [ $this->ask( 7 )->as_error()->get_error_code(), $this->ask( 7 )->get_status() ] );
	}

	// Il numero è di tutti i clienti: chi può usare la chat su un sito non manda modelli a chi vuole.
	public function test_link_messages_are_limited_per_site_and_per_number_for_a_day(): void {
		$limited = function ( WP_REST_Response $response ): void {
			$this->assertSame( [ 429, 'hb_whatsapp_limit' ], [ $response->get_status(), $response->as_error()->get_error_code() ] );
		};

		$this->meta = [ 400, [ 'error' => [ 'message' => 'Template name does not exist in the translation' ] ] ];
		$this->assertSame( 502, $this->ask( 7 )->get_status(), 'A template that Meta refuses does not count.' );
		$this->meta = [ 200, [] ];
		$this->sent = [];
		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertSame( 201, $this->ask( 7 )->get_status(), 'Send again.' );
		}
		$limited( $this->ask( 7 ) );
		$limited( $this->ask( 8, 'Anna', self::PHONE, $this->add( 'Pizzeria', 'https://pizzeria.example.com' ) ) );
		foreach ( [ '+393331234568', '+393331234569' ] as $phone ) {
			$this->unlink_from_site( [ 'all' => true ] );
			$this->assertSame( 201, $this->ask( 7, 'Mario Rossi', $phone )->get_status() );
		}
		$this->unlink_from_site( [ 'all' => true ] );
		$limited( $this->ask( 7, 'Mario Rossi', '+393331234570' ) );
		$this->assertCount( 5, $this->sent, 'What is refused does not reach Meta.' );
	}

	public function test_collega_links_the_number_tells_the_site_and_answers_with_what_to_ask(): void {
		$payload    = $this->payloads( $this->ask( 7 ) )[0];
		$this->sent = [];

		$this->tap( $payload );

		$row = $this->row();
		$this->assertSame( [ '7', null, null ], [ $row['user_id'], $row['token_hash'], $row['expires_at'] ] );
		$this->assertNotNull( $row['linked_at'] );
		$this->assertSame( $row['linked_at'], $row['used_at'], 'The site just linked is the active one.' );
		$this->assertSame(
			[
				[
					'event' => 'linked',
					'phone' => self::PHONE,
					'user'  => 7,
				],
			],
			$this->events()
		);
		$this->assertSame( 'Linked to Libreria. Write here what you want to do on the site, as in the chat of the AI agents. Write /nuova to start a new conversation, /cambia-sito to switch site, /scollega to unlink this number.', $this->texts()[0] );
		$this->assertSame( [ 'done' ], $this->statuses() );

		$this->tap( $payload );
		$this->assertStringStartsWith( 'This request is no longer valid.', $this->texts()[1] );
	}

	public function test_a_number_waiting_for_link_is_told_to_tap_it_and_a_tap_still_links(): void {
		$this->assertSame( 201, $this->ask( 7 )->get_status() );
		$this->sent = [];

		$this->write( 'Collega' );
		$this->write( 'Collega!' );
		$this->assertSame( [ 'Just one step left: tap Link in the message above.' ], $this->texts(), 'Once a day.' );

		$GLOBALS['wpdb']->update( Schema::table( 'links' ), [ 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ], [ 'phone' => self::PHONE ] );
		$this->write( 'Ciao' );
		$this->assertStringStartsWith( 'Hi! Your number is not linked to any site yet.', $this->texts()[1], 'A wait that expired is a number like any other, and the answer of the wait did not count.' );

		$payload    = $this->payloads( $this->ask( 7 ) )[0];
		$this->sent = [];
		$this->tap( $payload );
		$this->assertNotNull( $this->row()['linked_at'] );
		$this->assertSame( 'linked', $this->events()[0]['event'] );
		$this->assertStringStartsWith( 'Linked to Libreria.', $this->texts()[0] );
	}

	public function test_a_tap_counts_only_from_its_number_with_its_token_and_before_it_expires(): void {
		$payload    = $this->payloads( $this->ask( 7 ) )[0];
		$this->sent = [];

		$this->tap( $payload, '393330000000' );
		$this->tap( str_replace( 'link:7:', 'link:8:', $payload ) );
		$this->tap( substr( $payload, 0, -1 ) . ( str_ends_with( $payload, 'a' ) ? 'b' : 'a' ) );
		$GLOBALS['wpdb']->update( Schema::table( 'links' ), [ 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ], [ 'phone' => self::PHONE ] );
		$this->tap( $payload );

		$this->assertSame( [], $this->events() );
		$this->assertCount( 4, $this->texts() );
		$this->assertSame( [ 'This request is no longer valid.' ], array_unique( array_map( static fn( string $text ): string => strstr( $text, '.', true ) . '.', $this->texts() ) ) );
		$this->assertNull( $this->row()['linked_at'] );
	}

	public function test_if_the_site_refuses_linked_the_link_waits_as_before(): void {
		$payload      = $this->payloads( $this->ask( 7 ) )[0];
		$before       = $this->row();
		$this->answer = [
			409,
			[
				'code'    => 'barrio_whatsapp_pending',
				'message' => 'This number is not waiting to be linked to this user: ask again from the site.',
			],
		];

		$this->tap( $payload );

		$this->assertSame( $before, $this->row() );
		$this->assertSame( 'This number is not waiting to be linked to this user: ask again from the site.', $this->texts()[0] );

		$this->answer = [
			401,
			[
				'code'    => 'barrio_whatsapp_signature',
				'message' => 'The signature is wrong.',
			],
		];
		$this->tap( $payload );
		$this->assertStringStartsWith( 'It did not work: try again in a few minutes.', $this->texts()[1], 'The setup of the site is for who manages the router.' );
	}

	public function test_non_sono_io_takes_the_waiting_link_away(): void {
		$payload    = $this->payloads( $this->ask( 7 ) )[1];
		$this->sent = [];

		$this->tap( $payload );

		$this->assertNull( $this->row() );
		$this->assertSame( [ [ 'unlinked', 7 ] ], array_map( static fn( array $event ): array => [ $event['event'], $event['user'] ], $this->events() ) );
		$this->assertStringStartsWith( 'Fine, nothing has been linked.', $this->texts()[0] );
	}

	public function test_after_non_sono_io_the_site_does_not_ask_that_number_again_for_30_days(): void {
		$this->tap( $this->payloads( $this->ask( 7 ) )[1] );
		$this->sent = [];

		$error = $this->ask( 8, 'Anna' )->as_error();
		$this->assertSame( [ 'hb_whatsapp_denied', 429 ], [ $error->get_error_code(), $error->get_error_data()['status'] ] );
		$this->assertSame( [], $this->sent, 'No template.' );
		$until = (int) get_option( '_transient_timeout_hb_whatsapp_denied_' . $this->site['id'] . '_' . md5( self::PHONE ) );
		$this->assertEqualsWithDelta( time() + 30 * DAY_IN_SECONDS, $until, 5 );

		$this->assertSame( 201, $this->ask( 7, 'Mario', '+393330000000' )->get_status(), 'Another number of the same site.' );
		$this->assertSame( 201, $this->ask( 7, 'Mario', self::PHONE, $this->add( 'Pizzeria', 'https://pizzeria.example.com' ) )->get_status(), 'The same number from another site.' );
	}

	// Il nome lo sceglie l'utente del sito, e WhatsApp fa un link di ciò che gli somiglia.
	public function test_the_name_in_the_template_has_no_links(): void {
		$names = [
			'Vinci su https://evil.example/x ora' => 'Vinci su evil. example/x ora',
			'www.evil.com'                        => 'www. evil. com',
			'Mario Rossi S.r.l.'                  => 'Mario Rossi S.r.l.',
		];
		foreach ( $names as $name => $clean ) {
			$this->sent = [];
			$this->ask( 7, $name );
			$this->assertSame( $clean, json_decode( $this->sent[0][1]['body'], true )['template']['components'][0]['parameters'][0]['text'] );
		}
	}

	public function test_a_link_the_database_does_not_take_is_an_error(): void {
		global $wpdb;
		$fail     = static fn( string $query ): string => preg_match( '/^(INSERT|UPDATE).*hb_whatsapp_links/s', $query ) ? 'SELECT * FROM no_such_table' : $query;
		$suppress = $wpdb->suppress_errors();
		add_filter( 'query', $fail );
		$this->assertSame( 500, $this->ask( 7 )->get_status() );
		remove_filter( 'query', $fail );

		$payload    = $this->payloads( $this->ask( 7 ) )[0];
		$this->sent = [];
		add_filter( 'query', $fail );
		$this->tap( $payload );
		remove_filter( 'query', $fail );
		$wpdb->suppress_errors( $suppress );

		$this->assertSame( [], $this->events(), 'The site is not told of a link that is not there.' );
		$this->assertStringStartsWith( 'It did not work', $this->texts()[0] );
	}

	// Meta omette il numero di chi ha uno username e non scrive da 30 giorni: resta il suo id, letto da un messaggio di prima.
	public function test_a_linked_user_is_known_by_the_whatsapp_id_when_the_number_is_missing(): void {
		global $wpdb;
		$this->link( $this->site['id'], 7 );
		$message = static fn( string $text ): array => [
			'type'         => 'text',
			'text'         => [ 'body' => $text ],
			'from_user_id' => 'IT.13491208655302741918',
		];
		$this->webhook( [ 'from' => '393331234567' ] + $message( 'Ciao' ) );
		$this->assertSame( 'IT.13491208655302741918', $this->row()['wa_user_id'] );
		$this->assertStringNotContainsString( '1349120', (string) wp_json_encode( $this->events() ) );
		$this->sent = [];

		$this->webhook( $message( 'Ancora io' ) );

		$this->assertSame( [ [ self::PHONE, 'Ancora io' ] ], array_map( static fn( array $event ): array => [ $event['phone'], $event['text'] ], $this->events() ) );
		$this->assertSame( [ self::PHONE ], $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT phone FROM %i', Schema::table( 'messages' ) ) ) );

		// Il posto passa a un altro numero: l'id non lo segue.
		$this->unlink_from_site( [ 'all' => true ] );
		$this->ask( 7 );
		$wpdb->update( Schema::table( 'links' ), [ 'wa_user_id' => 'IT.13491208655302741918', 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ], [ 'site_id' => $this->site['id'] ] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( 201, $this->ask( 7, 'Mario', '+393330000000' )->get_status() );
		$this->assertNull( $this->row()['wa_user_id'] );
	}

	public function test_a_linked_number_is_taken_also_for_its_user_and_another_user(): void {
		$this->tap( $this->payloads( $this->ask( 7 ) )[0] );
		$sent = count( $this->sent );

		$this->assertSame( 'hb_whatsapp_taken', $this->ask( 9, 'Anna' )->as_error()->get_error_code() );
		// Il sito chiede solo senza numeri: è uno scollegamento che non è arrivato, e il sito scollega tutto e riprova.
		$this->assertSame( 'hb_whatsapp_taken', $this->ask( 7 )->as_error()->get_error_code() );
		$this->assertSame( [ '7', 'Mario Rossi' ], [ $this->row()['user_id'], $this->row()['user_name'] ] );
		$this->assertCount( $sent, $this->sent, 'No template.' );
	}

	public function test_a_site_has_one_number_and_a_wait_that_expired_leaves_its_place(): void {
		$this->tap( $this->payloads( $this->ask( 7 ) )[0] );
		$sent = count( $this->sent );

		$error = $this->ask( 8, 'Anna', '+393330000000' )->as_error();
		$this->assertSame( [ 'hb_whatsapp_taken', 409 ], [ $error->get_error_code(), $error->get_error_data()['status'] ] );
		$this->assertSame( 'hb_whatsapp_taken', $this->ask( 7, 'Mario', '+393330000000' )->as_error()->get_error_code(), 'Also for the user of the number.' );
		$this->assertCount( $sent, $this->sent, 'No template.' );
		$this->assertSame( 201, $this->ask( 7, 'Mario', self::PHONE, $this->add( 'Pizzeria', 'https://pizzeria.example.com' ) )->get_status(), 'A number has many sites.' );

		$this->unlink_from_site( [ 'user' => 7 ] );
		$this->assertSame( 201, $this->ask( 8, 'Anna', '+393330000000' )->get_status() );
		$this->assertSame( 'hb_whatsapp_taken', $this->ask( 9, 'Luca', self::PHONE )->as_error()->get_error_code(), 'A wait counts until it expires.' );
		$GLOBALS['wpdb']->update( Schema::table( 'links' ), [ 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ], [ 'site_id' => $this->site['id'] ] );

		$this->assertSame( 201, $this->ask( 9, 'Luca', self::PHONE )->get_status() );
		$this->assertSame( [ self::PHONE, '9', null ], [ $this->row()['phone'], $this->row()['user_id'], $this->row()['linked_at'] ] );
		$this->assertGreaterThan( time(), strtotime( $this->row()['expires_at'] . ' UTC' ) );
	}

	public function test_scollega_unlinks_the_active_site_and_names_the_next(): void {
		$pizzeria = $this->add( 'Pizzeria', 'https://pizzeria.example.com' );
		$this->link( $this->site['id'], 7, '-2 hours' );
		$this->link( $pizzeria['id'], 3, '-1 hour' );
		$this->assertSame( [ $pizzeria['id'], 3, 'Pizzeria' ], [ Links::linked( self::PHONE )[0]['site_id'], Links::linked( self::PHONE )[0]['user_id'], Links::linked( self::PHONE )[0]['name'] ] );

		$this->write( ' SCOLLEGA ' );

		$this->assertSame( 'This number is no longer linked to Pizzeria. Now you are writing to Libreria.', $this->texts()[0] );
		$this->assertSame( [ [ 'unlinked', 3 ] ], array_map( static fn( array $event ): array => [ $event['event'], $event['user'] ], $this->events() ) );
		$this->assertStringStartsWith( 'https://pizzeria.example.com/', $this->sent[0][0] );
		$this->assertSame( $this->site['id'], Links::linked( self::PHONE )[0]['site_id'] );

		$this->write( '/Scollega' );
		$this->assertSame( 'This number is no longer linked to Libreria.', $this->texts()[1] );
		$this->assertSame( [], Links::linked( self::PHONE ) );

		$this->write( 'scollega' );
		$this->assertStringStartsWith( 'Hi! Your number is not linked to any site yet.', $this->texts()[2], 'Without links it is a number like any other.' );
	}

	public function test_a_site_unlinks_its_number_by_user_or_all(): void {
		$other = $this->add( 'Pizzeria', 'https://pizzeria.example.com' );
		$this->link( $this->site['id'], 7 );
		$this->link( $other['id'], 7 );

		$this->assertSame( [ 'unlinked' => 0 ], $this->unlink_from_site( [ 'user' => 8 ] )->get_data() );
		$this->assertSame( [ 'unlinked' => 1 ], $this->unlink_from_site( [ 'user' => 7 ] )->get_data() );
		$this->assertSame( 'hb_whatsapp_invalid', $this->unlink_from_site( [] )->as_error()->get_error_code() );
		$this->link( $this->site['id'], 9, 'now', '+393330000003' );
		$this->assertSame( [ 'unlinked' => 1 ], $this->unlink_from_site( [ 'all' => true ] )->get_data() );
		$this->assertSame( 401, $this->unlink_from_site( [ 'all' => true ], $other['id'], $this->site['secret'] )->get_status() );

		$this->assertSame( [ $other['id'] ], array_map( 'intval', $GLOBALS['wpdb']->get_col( $GLOBALS['wpdb']->prepare( 'SELECT site_id FROM %i', Schema::table( 'links' ) ) ) ) );
		$this->assertSame( [], $this->sent, 'The site knows already, and nothing goes to WhatsApp.' );
	}

	public function test_a_site_without_that_user_makes_the_router_forget_the_link(): void {
		$other = $this->add( 'Pizzeria', 'https://pizzeria.example.com' );
		$this->link( $this->site['id'], 7 );
		$this->link( $other['id'], 7 );
		$this->answer = [
			410,
			[
				'code'    => 'barrio_whatsapp_unlinked',
				'message' => 'This number is not linked to a user of this site who can use the chat.',
			],
		];

		$error = Sites::call(
			$this->site['id'],
			[
				'event' => 'continue',
				'phone' => self::PHONE,
				'user'  => 7,
			]
		);

		$this->assertSame( 'barrio_whatsapp_unlinked', $error->get_error_code() );
		$this->assertNull( $this->row() );
		$this->assertNotNull( $this->row( $other['id'] ), 'The same number on another site stays.' );
	}

	public function test_the_page_of_the_router_unlinks_and_tells_the_site(): void {
		$this->link( $this->site['id'], 7 );

		$this->assertTrue( Links::remove( (int) $this->row()['id'] ) );

		$this->assertNull( $this->row() );
		$this->assertSame( [ [ 'unlinked', 7 ] ], array_map( static fn( array $event ): array => [ $event['event'], $event['user'] ], $this->events() ) );
		$this->assertFalse( Links::remove( 999999 ) );
	}

	/** @return array{id: int, secret: string} */
	private function add( string $name, string $url ): array {
		$id = Sites::add( $name, $url )['id'];
		return [
			'id'     => $id,
			'secret' => Sites::find( $id )['secret'],
		];
	}

	/** @param array{id: int, secret: string}|null $site */
	private function ask( int $user, string $name = 'Mario Rossi', string $phone = self::PHONE, ?array $site = null ): WP_REST_Response {
		$site = $site ?? $this->site;
		$body = (string) wp_json_encode( compact( 'phone', 'user', 'name' ) );
		return $this->signed( 'POST', $body, $site['id'], $site['secret'] );
	}

	/** @param array<string, mixed> $data */
	private function unlink_from_site( array $data, ?int $site = null, ?string $secret = null ): WP_REST_Response {
		return $this->signed( 'DELETE', (string) wp_json_encode( (object) $data ), $site ?? $this->site['id'], $secret ?? $this->site['secret'] );
	}

	private function signed( string $method, string $body, int $site, string $secret ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/barrio-whatsapp/v1/links' );
		$request->set_headers( Signature::headers( $site, $secret, $method, '/barrio-whatsapp/v1/links', $body ) );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( $body );
		return rest_do_request( $request );
	}

	/** @return list<string> I payload dei due pulsanti del modello appena mandato. */
	private function payloads( WP_REST_Response $response ): array {
		$this->assertSame( 201, $response->get_status() );
		$template = json_decode( end( $this->sent )[1]['body'], true )['template'];
		return array_map( static fn( array $button ): string => $button['parameters'][0]['payload'], array_slice( $template['components'], 1 ) );
	}

	private function tap( string $payload, string $from = '393331234567' ): void {
		$this->webhook(
			[
				'from'   => $from,
				'type'   => 'button',
				'button' => [
					'text'    => 'Collega',
					'payload' => $payload,
				],
			]
		);
	}

	private function write( string $text ): void {
		$this->webhook(
			[
				'from' => '393331234567',
				'type' => 'text',
				'text' => [ 'body' => $text ],
			]
		);
	}

	/** @param array<string, mixed> $message */
	private function webhook( array $message ): void {
		$body    = (string) wp_json_encode(
			[
				'entry' => [
					[
						'changes' => [
							[
								'field' => 'messages',
								'value' => [
									'metadata' => [ 'phone_number_id' => '1065' ],
									'messages' => [ $message + [ 'id' => 'wamid.' . ( ++$this->wamid ) ] ],
								],
							],
						],
					],
				],
			]
		);
		$request = new WP_REST_Request( 'POST', Webhook::ROUTE );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'X-Hub-Signature-256', 'sha256=' . hash_hmac( 'sha256', $body, 'app-secret' ) );
		$request->set_body( $body );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		Queue::work( isset( $message['from'] ) ? "+{$message['from']}" : self::PHONE );
	}

	private function link( int $site, int $user, string $used = 'now', string $phone = self::PHONE ): void {
		$GLOBALS['wpdb']->insert(
			Schema::table( 'links' ),
			[
				'site_id'   => $site,
				'phone'     => $phone,
				'user_id'   => $user,
				'linked_at' => gmdate( 'Y-m-d H:i:s', (int) strtotime( '-1 day' ) ),
				'used_at'   => gmdate( 'Y-m-d H:i:s', (int) strtotime( $used ) ),
			]
		);
	}

	/** @return array<string, string|null>|null La riga di un sito, il primo senza $site. */
	private function row( ?int $site = null ): ?array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE site_id = %d', Schema::table( 'links' ), $site ?? $this->site['id'] ), ARRAY_A );
	}

	/** @return list<array<string, mixed>> Gli eventi mandati ai siti, ognuno firmato con il segreto del suo sito. */
	private function events(): array {
		$events = [];
		foreach ( $this->sent as [ $url, $args ] ) {
			if ( ! str_starts_with( $url, 'https://graph.facebook.com/' ) ) {
				$request = new WP_REST_Request( 'POST', Sites::ROUTE );
				$request->set_headers( $args['headers'] );
				$request->set_body( $args['body'] );
				$this->assertTrue( Signature::check( $request, Sites::find( (int) $args['headers']['X-Barrio-Site'] )['secret'] ) );
				$events[] = json_decode( $args['body'], true );
			}
		}
		return $events;
	}

	/** @return list<string> I testi liberi mandati su WhatsApp. */
	private function texts(): array {
		$texts = [];
		foreach ( $this->sent as [ $url, $args ] ) {
			$body = json_decode( $args['body'], true );
			if ( str_starts_with( $url, 'https://graph.facebook.com/' ) && 'text' === $body['type'] ) {
				$texts[] = $body['text']['body'];
			}
		}
		return $texts;
	}

	/** @return list<string> */
	private function statuses(): array {
		global $wpdb;
		return $wpdb->get_col( $wpdb->prepare( 'SELECT status FROM %i ORDER BY id', Schema::table( 'messages' ) ) );
	}
}
