<?php

namespace BarrioSuite\Tests\Integration;

use BarrioSuite\Agents\Abilities;
use BarrioSuite\Agents\Channel;
use BarrioSuite\Agents\Conversations;
use BarrioSuite\Agents\Module;
use BarrioSuite\Ai;
use BarrioSuite\Database\Db;
use BarrioWhatsappRouter\Reply;
use BarrioWhatsappRouter\Signature;
use BarrioWhatsappRouter\Sites;
use WP_Error;
use WP_Locale_Switcher;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

require_once dirname( __DIR__, 2 ) . '/whatsapp-router/src/Reply.php';
require_once dirname( __DIR__, 2 ) . '/whatsapp-router/src/Signature.php';
require_once dirname( __DIR__, 2 ) . '/whatsapp-router/src/Sites.php';

// barrio-suite-whatsapp, con le richieste firmate dal codice dell'instradatore e Vertex AI simulato su pre_http_request.
final class WhatsappTest extends WP_UnitTestCase {

	private const SITE  = 7;
	private const PHONE = '+393331234567';

	private static string $key = '';

	private string $secret = '';

	private int $user = 0;

	/** @var list<string> I corpi delle richieste a generateContent. */
	private array $requests = [];

	/** @var list<array<string, mixed>> I turni del modello, in ordine. */
	private array $turns = [];

	/** @var list<string> I testi mandati a embedContent. */
	private array $embedded = [];

	/** @var list<array{string, array<string, mixed>}> Le richieste all'instradatore: indirizzo e argomenti. */
	private array $routed = [];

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
		$_SERVER['HTTPS']              = 'on';
		$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true );
		add_filter( 'pre_http_request', [ $this, 'vertex' ], 10, 3 );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$google = new WP_REST_Request( 'PUT', '/barrio/v1/google' );
		$google->set_body_params(
			[
				'service_account' => (string) wp_json_encode(
					[
						'type'         => 'service_account',
						'project_id'   => 'hotel-lago',
						'client_email' => 'barrio@hotel-lago.iam.gserviceaccount.com',
						'private_key'  => self::$key,
					]
				),
			]
		);
		rest_do_request( $google );
		Ai::save( [ 'model' => 'publishers/google/models/gemini-test' ] );
		update_option( 'barrio_agents', [ 'chat' => [ 'content' => array_fill_keys( [ 'read', 'write' ], true ) ] ] );
		$this->secret = str_repeat( 'ab', 32 );
		$this->assertTrue( barrio_whatsapp_connect( Sites::key( self::SITE, $this->secret ) ) );
		$this->user = self::factory()->user->create( [ 'role' => 'editor' ] );
		get_userdata( $this->user )->add_cap( Module::CHAT_CAP );
		update_user_option( $this->user, 'barrio_whatsapp_phone', self::PHONE );
		wp_set_current_user( 0 );
	}

	public function tear_down(): void {
		unset( $_SERVER['HTTPS'] );
		parent::tear_down();
	}

	/** @param array<string, mixed> $args */
	public function vertex( mixed $pre, array $args, string $url ): mixed {
		if ( ! str_contains( $url, 'googleapis.com' ) ) {
			return $pre;
		}
		$body = [
			'access_token' => 'ya29.test',
			'expires_in'   => 3599,
		];
		if ( str_ends_with( $url, ':generateContent' ) ) {
			$this->requests[] = $args['body'];
			$turn             = array_shift( $this->turns );
			// Un candidato intero, con groundingMetadata, o il solo turno del modello.
			$body = [ 'candidates' => [ isset( $turn['content'] ) ? $turn : [ 'content' => $turn ] ] ];
		}
		// Lo stesso vettore per ogni testo: tutto è vicino a tutto.
		if ( str_ends_with( $url, ':embedContent' ) ) {
			$this->embedded[] = json_decode( $args['body'], true )['content']['parts'][0]['text'];
			$body             = [ 'embedding' => [ 'values' => array_fill( 0, 768, 1 ) ] ];
		}
		return [
			'headers'  => [],
			'body'     => (string) wp_json_encode( $body ),
			'response' => [ 'code' => 200 ],
			'cookies'  => [],
		];
	}

	public function test_the_key_of_the_router_sets_up_the_site(): void {
		$this->assertSame(
			[
				'router' => rest_url(),
				'site'   => self::SITE,
				'secret' => $this->secret,
				'number' => '',
			],
			barrio_whatsapp_settings()
		);
		$this->assertNotSame( $this->secret, get_option( 'barrio_whatsapp' )['secret'], 'The secret is saved encrypted.' );
		$this->assertSame( 'barrio_whatsapp_key', barrio_whatsapp_connect( 'abc' )->get_error_code() );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$http = base64_encode( (string) wp_json_encode( [ 'router' => 'http://router.example/wp-json/' ] + get_option( 'barrio_whatsapp' ) ) );
		$this->assertSame( 'barrio_whatsapp_key', barrio_whatsapp_connect( $http )->get_error_code(), 'Only https.' );
		$this->assertSame( self::SITE, get_option( 'barrio_whatsapp' )['site'] );
	}

	public function test_the_site_takes_only_what_the_router_signs_once_in_https(): void {
		$json    = $this->json( 'new' );
		$headers = Signature::headers( self::SITE, $this->secret, 'POST', Sites::ROUTE, $json );

		$this->assertSame( 200, $this->request( $json, $headers )->get_status() );
		$this->assertSame( 'The request has already been received.', $this->refused( $json, $headers ) );

		$this->assertSame( 'The signature is wrong.', $this->refused( $this->json( 'new', [ 'user' => 1 ] ), $this->sign( $json ) ) );
		$this->assertSame( 'The signature is wrong.', $this->refused( $json, Signature::headers( self::SITE, str_repeat( 'cd', 32 ), 'POST', Sites::ROUTE, $json ) ) );
		$this->assertSame( 'The request is for another site.', $this->refused( $json, Signature::headers( 8, $this->secret, 'POST', Sites::ROUTE, $json ) ) );
		$this->assertSame( 'The request is too old, or a clock is wrong.', $this->refused( $json, [ 'X-Barrio-Time' => (string) ( time() - 301 ) ] + $this->sign( $json ) ) );
		$this->assertSame( 'The signature is wrong.', $this->refused( $json, [ 'X-Barrio-Time' => (string) ( time() - 299 ) ] + $this->sign( $json ) ) );

		unset( $_SERVER['HTTPS'] );
		$this->assertSame( 'The request is not in https.', $this->refused( $json, $this->sign( $json ) ) );
		$_SERVER['HTTPS'] = 'on';

		delete_option( 'barrio_whatsapp' );
		$this->assertSame( 'WhatsApp is not set up on this site.', $this->refused( $json, $this->sign( $json ) ) );
	}

	public function test_the_router_takes_what_the_site_signs(): void {
		$sent = [];
		add_filter(
			'pre_http_request',
			static function ( mixed $pre, array $args, string $url ) use ( &$sent ): array {
				$sent = [ $url, $args ];
				return [
					'headers'  => [],
					'body'     => (string) wp_json_encode(
						[
							'code'    => 'hb_whatsapp_meta',
							'message' => 'Meta is not set up.',
						]
					),
					'response' => [ 'code' => 503 ],
					'cookies'  => [],
				];
			},
			5,
			3
		);

		$error = barrio_whatsapp_send( 'DELETE', '/barrio-whatsapp/v1/links', [ 'phone' => self::PHONE ] );

		$this->assertSame( [ 'hb_whatsapp_meta', 'Meta is not set up.', [ 'status' => 503 ] ], [ $error->get_error_code(), $error->get_error_message(), $error->get_error_data() ] );
		[ $url, $args ] = $sent;
		$this->assertSame( [ rest_url( 'barrio-whatsapp/v1/links' ), 'DELETE' ], [ $url, $args['method'] ] );
		$this->assertTrue( $args['reject_unsafe_urls'], 'No private hosts, also on a single site.' );
		$request = new WP_REST_Request( 'DELETE', '/barrio-whatsapp/v1/links' );
		$request->set_headers( $args['headers'] );
		$request->set_body( $args['body'] );
		$this->assertTrue( Signature::check( $request, $this->secret ) );
		$this->assertSame( 'hb_whatsapp_signature', Signature::check( $request, $this->secret )->get_error_code(), 'Only once.' );
	}

	// Con barrio_whatsapp_unlinked l'instradatore toglie il collegamento.
	public function test_only_the_linked_number_of_a_user_who_uses_the_chat_is_served(): void {
		$this->assertSame( [ 'barrio_whatsapp_unlinked', 410 ], $this->code( $this->event( 'new', [ 'phone' => '+393330000000' ] ) ) );
		$this->assertSame( self::PHONE, get_user_option( 'barrio_whatsapp_phone', $this->user ), 'The user keeps the number linked.' );
		$this->assertSame( [ 'barrio_whatsapp_unlinked', 410 ], $this->code( $this->event( 'new', [ 'user' => self::factory()->user->create() ] ) ) );
		$this->assertSame( [ 'barrio_whatsapp_unlinked', 410 ], $this->code( $this->event( 'new', [ 'user' => 999999 ] ) ) );
		$this->assertSame( [ 'barrio_whatsapp_invalid', 400 ], $this->code( $this->event( 'new', [ 'phone' => '3331234567' ] ) ) );
		$this->assertSame( [ 'barrio_whatsapp_invalid', 400 ], $this->code( $this->event( 'linked', [ 'user' => 0 ] ) ) );

		update_user_option( $this->user, 'barrio_whatsapp_chat', 12 );
		get_userdata( $this->user )->remove_cap( Module::CHAT_CAP );
		$this->assertSame( [ 'barrio_whatsapp_unlinked', 410 ], $this->code( $this->event( 'new' ) ) );
		$this->assertFalse( get_user_option( 'barrio_whatsapp_phone', $this->user ), 'Who cannot use the chat any more loses the link.' );
		$this->assertFalse( get_user_option( 'barrio_whatsapp_chat', $this->user ) );
	}

	public function test_linked_takes_only_the_number_the_user_waits_for_before_it_expires(): void {
		delete_user_option( $this->user, 'barrio_whatsapp_phone' );
		update_user_option( $this->user, 'barrio_whatsapp_chat', 12 );
		$this->pending( self::PHONE, time() - 1 );
		$this->assertSame( [ 'barrio_whatsapp_pending', 409 ], $this->code( $this->event( 'linked' ) ) );
		$this->pending( '+393330000000' );
		$this->assertSame( [ 'barrio_whatsapp_pending', 409 ], $this->code( $this->event( 'linked' ) ) );
		$this->assertSame( [ 'barrio_whatsapp_pending', 409 ], $this->code( $this->event( 'linked', [ 'phone' => '+393330000000' ] + [ 'user' => self::factory()->user->create() ] ) ) );

		$this->pending( self::PHONE );
		$this->assertSame( [ 'linked' => true ], $this->event( 'linked' )->get_data() );

		$this->assertSame( self::PHONE, get_user_option( 'barrio_whatsapp_phone', $this->user ) );
		$this->assertFalse( get_user_option( 'barrio_whatsapp_pending', $this->user ) );
		$this->assertFalse( get_user_option( 'barrio_whatsapp_chat', $this->user ), 'A new number starts a new conversation.' );

		$this->pending( '+393330000000' );
		get_userdata( $this->user )->remove_cap( Module::CHAT_CAP );
		$this->assertSame( [ 'barrio_whatsapp_pending', 409 ], $this->code( $this->event( 'linked', [ 'phone' => '+393330000000' ] ) ) );
	}

	public function test_the_user_gets_an_email_in_their_language_when_a_number_is_linked(): void {
		reset_phpmailer_instance();
		$this->pending( '+393330000000' );
		$this->event( 'linked' );
		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_sent(), 'A refused tap links nothing.' );

		update_user_meta( $this->user, 'locale', 'de_DE' );
		$locale = '';
		add_filter(
			'wp_mail',
			static function ( array $mail ) use ( &$locale ): array {
				$locale = determine_locale();
				return $mail;
			}
		);
		$this->event( 'linked', [ 'phone' => '+393330000000' ] );

		$mail = tests_retrieve_phpmailer_instance()->get_sent();
		$this->assertSame( get_userdata( $this->user )->user_email, $mail->to[0][0] );
		$this->assertStringContainsString( '+393330000000', $mail->body );
		$this->assertStringContainsString( admin_url( 'admin.php?page=barrio-ai&tab=chat' ), $mail->body, 'Where it is unlinked.' );
		$this->assertSame( 'de_DE', $locale );
		$this->assertNotSame( 'de_DE', determine_locale() );
	}

	public function test_the_personal_data_have_the_number_and_erasing_them_unlinks_it(): void {
		$email = get_userdata( $this->user )->user_email;
		$other = self::factory()->user->create_and_get()->user_email;
		$this->pending( '+393330000000' );
		$export = static fn( string $of ): array => apply_filters( 'wp_privacy_personal_data_exporters', [] )['barrio-whatsapp']['callback']( $of, 1 );
		$erase  = static fn( string $of ): array => apply_filters( 'wp_privacy_personal_data_erasers', [] )['barrio-whatsapp']['callback']( $of, 1 );

		$this->assertSame( [ self::PHONE, '+393330000000' ], array_column( $export( $email )['data'][0]['data'], 'value' ) );
		$this->assertTrue( $export( $email )['done'] );
		$this->assertSame( [], $export( $other )['data'] );
		$this->assertSame( [], $export( 'nessuno@example.org' )['data'] );

		$this->router( 200, [ 'unlinked' => 1 ] );
		$this->assertFalse( $erase( $other )['items_removed'] );
		$this->assertSame( [], $this->routed );
		$this->assertTrue( $erase( $email )['items_removed'] );
		$this->assertSame( [ 'user' => $this->user ], json_decode( $this->routed[0][1]['body'], true ) );
		$this->assertSame( [], $export( $email )['data'] );
	}

	public function test_who_said_it_is_not_them_is_not_asked_again_and_the_page_says_why(): void {
		$this->router(
			429,
			[
				'code'    => 'hb_whatsapp_denied',
				'message' => 'Router text.',
			]
		);
		delete_user_option( $this->user, 'barrio_whatsapp_phone' );
		wp_set_current_user( $this->user );

		$answer = $this->page( 'POST', [ 'phone' => self::PHONE ] );

		$this->assertSame( [ 'hb_whatsapp_denied', 429 ], $this->code( $answer ) );
		$this->assertStringStartsWith( 'Who has this number tapped Not me', $answer->get_data()['message'] );
		$this->assertFalse( get_user_option( 'barrio_whatsapp_pending', $this->user ) );
	}

	public function test_unlinked_forgets_only_that_number(): void {
		update_user_option( $this->user, 'barrio_whatsapp_chat', 12 );
		$this->pending( '+393330000000' );

		$this->assertSame( [ 'unlinked' => true ], $this->event( 'unlinked', [ 'phone' => '+393339999999' ] )->get_data() );
		$this->assertSame( [ self::PHONE, '12' ], [ get_user_option( 'barrio_whatsapp_phone', $this->user ), get_user_option( 'barrio_whatsapp_chat', $this->user ) ] );

		$this->event( 'unlinked' );
		$this->assertFalse( get_user_option( 'barrio_whatsapp_phone', $this->user ) );
		$this->assertFalse( get_user_option( 'barrio_whatsapp_chat', $this->user ) );
		$this->assertSame( '+393330000000', get_user_option( 'barrio_whatsapp_pending', $this->user )['phone'] );

		get_userdata( $this->user )->remove_cap( Module::CHAT_CAP );
		$this->assertSame( 200, $this->event( 'unlinked', [ 'phone' => '+393330000000' ] )->get_status(), 'Non sono io, also from who cannot chat.' );
		$this->assertFalse( get_user_option( 'barrio_whatsapp_pending', $this->user ) );
	}

	public function test_the_page_asks_the_router_for_the_template_and_waits_for_collega(): void {
		$expires = time() + DAY_IN_SECONDS;
		$this->router(
			201,
			[
				'phone'   => self::PHONE,
				'expires' => $expires,
				'number'  => '+39 02 1234 5678',
			]
		);
		delete_user_option( $this->user, 'barrio_whatsapp_phone' );
		wp_update_user(
			[
				'ID'           => $this->user,
				'display_name' => 'Mario Rossi',
			]
		);
		wp_set_current_user( $this->user );

		$this->assertSame( [ 'barrio_whatsapp_phone', 400 ], $this->code( $this->page( 'POST', [ 'phone' => '333 1234567' ] ) ) );
		$status = $this->page( 'POST', [ 'phone' => '0039 (333) 123-4567' ] )->get_data();

		[ $url, $args ] = $this->routed[0];
		$this->assertSame( [ rest_url( 'barrio-whatsapp/v1/links' ), 'POST' ], [ $url, $args['method'] ] );
		$this->assertSame(
			[
				'phone' => self::PHONE,
				'user'  => $this->user,
				'name'  => 'Mario Rossi',
			],
			json_decode( $args['body'], true )
		);
		$this->assertSame(
			[
				'phone'   => null,
				'pending' => [
					'phone'   => self::PHONE,
					'expires' => $expires,
				],
				'number'  => '+39 02 1234 5678',
				'holder'  => null,
			],
			$status
		);
		$this->assertSame( $status, $this->page( 'GET' )->get_data() );
		$this->assertSame( '+39 02 1234 5678', get_option( 'barrio_whatsapp' )['number'] );

		$this->router(
			502,
			[
				'code'    => 'hb_whatsapp_meta',
				'message' => 'Template name does not exist in the translation',
			]
		);
		$this->assertSame( [ 'hb_whatsapp_meta', 502 ], $this->code( $this->page( 'POST', [ 'phone' => self::PHONE ] ) ) );
		$this->assertSame( self::PHONE, get_user_option( 'barrio_whatsapp_pending', $this->user )['phone'], 'Manda di nuovo that did not go keeps the waiting number.' );
	}

	public function test_a_site_with_a_number_links_no_other_until_it_is_unlinked(): void {
		$this->router( 201, [ 'expires' => time() + 60 ] );
		$other = self::factory()->user->create( [ 'role' => 'editor' ] );
		get_userdata( $other )->add_cap( Module::CHAT_CAP );
		$taken = [ 'barrio_whatsapp_taken', 409 ];
		wp_set_current_user( $this->user );

		$this->assertSame( $taken, $this->code( $this->page( 'POST', [ 'phone' => '+393330000000' ] ) ), 'My number, linked.' );
		$this->assertSame( $taken, $this->code( $this->page( 'POST', [ 'phone' => self::PHONE ] ) ), 'Also the same.' );
		delete_user_option( $this->user, 'barrio_whatsapp_phone' );
		$this->pending( self::PHONE );
		$this->assertSame( $taken, $this->code( $this->page( 'POST', [ 'phone' => '+393330000000' ] ) ), 'My number waiting for Link, with another.' );

		wp_set_current_user( $other );
		$this->assertSame( $taken, $this->code( $this->page( 'POST', [ 'phone' => self::PHONE ] ) ), 'The number of another user waiting for Link, also the same.' );
		delete_user_option( $this->user, 'barrio_whatsapp_pending' );
		update_user_option( $this->user, 'barrio_whatsapp_phone', self::PHONE );
		$this->assertSame( $taken, $this->code( $this->page( 'POST', [ 'phone' => '+393330000000' ] ) ), 'The number of another user, linked.' );
		$this->assertSame( [], $this->routed, 'The router hears nothing.' );
		$this->assertSame( self::PHONE, get_user_option( 'barrio_whatsapp_phone', $this->user ) );

		$this->page( 'DELETE' );
		$status = $this->page( 'POST', [ 'phone' => '+393330000000' ] )->get_data();
		$this->assertSame( [ '+393330000000', null ], [ $status['pending']['phone'], $status['holder'] ], 'Free after Unlink.' );
		$this->assertSame( [ 'DELETE', 'POST' ], array_column( array_column( $this->routed, 1 ), 'method' ) );
		$this->assertSame( $other, json_decode( $this->routed[1][1]['body'], true )['user'] );
	}

	public function test_send_again_and_a_wait_that_expired_need_no_unlink(): void {
		$this->router( 201, [ 'expires' => time() + 60 ] );
		delete_user_option( $this->user, 'barrio_whatsapp_phone' );
		$this->pending( self::PHONE );
		wp_set_current_user( $this->user );

		$this->assertSame( self::PHONE, $this->page( 'POST', [ 'phone' => self::PHONE ] )->get_data()['pending']['phone'], 'Send again.' );
		$this->assertSame( [ 'POST' ], array_column( array_column( $this->routed, 1 ), 'method' ) );

		$this->pending( self::PHONE, time() - 1 );
		$this->assertSame( '+393330000000', $this->page( 'POST', [ 'phone' => '+393330000000' ] )->get_data()['pending']['phone'], 'My wait that expired.' );
		$other = self::factory()->user->create( [ 'role' => 'editor' ] );
		get_userdata( $other )->add_cap( Module::CHAT_CAP );
		wp_set_current_user( $other );
		$this->pending( '+393330000000', time() - 1 );
		$this->assertSame( self::PHONE, $this->page( 'POST', [ 'phone' => self::PHONE ] )->get_data()['pending']['phone'], 'The wait of another user that expired.' );
		$this->assertSame( [ 'POST', 'POST', 'POST' ], array_column( array_column( $this->routed, 1 ), 'method' ) );

		// Il limite al giorno del numero condiviso, nella lingua dell'utente.
		$this->router(
			429,
			[
				'code'    => 'hb_whatsapp_limit',
				'message' => 'Too many link messages for today.',
			]
		);
		$this->assertSame( 'Too many messages to link a number today: try again tomorrow.', $this->page( 'POST', [ 'phone' => self::PHONE ] )->as_error()->get_error_message() );
	}

	public function test_the_chat_shows_the_number_of_the_site_and_who_linked_it(): void {
		wp_update_user(
			[
				'ID'           => $this->user,
				'display_name' => 'Mario Rossi',
			]
		);
		$other = self::factory()->user->create( [ 'role' => 'editor' ] );
		get_userdata( $other )->add_cap( Module::CHAT_CAP );
		wp_set_current_user( $other );

		$this->assertSame(
			[
				'phone'   => null,
				'pending' => null,
				'number'  => '',
				'holder'  => [
					'name'    => 'Mario Rossi',
					'phone'   => self::PHONE,
					'pending' => null,
				],
			],
			$this->page( 'GET' )->get_data()
		);
		delete_user_option( $this->user, 'barrio_whatsapp_phone' );
		$this->pending( self::PHONE );
		$this->assertSame( self::PHONE, $this->page( 'GET' )->get_data()['holder']['pending']['phone'], 'Also while it waits for Link.' );
		$this->pending( self::PHONE, time() - 1 );
		$this->assertNull( $this->page( 'GET' )->get_data()['holder'], 'Free once the wait expired.' );
	}

	public function test_a_number_the_router_still_has_and_the_site_does_not_is_unlinked_first(): void {
		delete_user_option( $this->user, 'barrio_whatsapp_phone' );
		$answers = [
			[
				409,
				[
					'code'    => 'hb_whatsapp_taken',
					'message' => 'This site already has a number: linked, or another one waiting for Link.',
				],
			],
			[ 200, [ 'unlinked' => 1 ] ],
			[ 201, [ 'expires' => time() + 60 ] ],
		];
		$routed  = [];
		add_filter(
			'pre_http_request',
			static function ( mixed $pre, array $args ) use ( &$answers, &$routed ): array {
				$routed[]          = [ $args['method'], json_decode( $args['body'], true ) ];
				[ $code, $answer ] = array_shift( $answers );
				return [
					'headers'  => [],
					'body'     => (string) wp_json_encode( $answer ),
					'response' => [ 'code' => $code ],
					'cookies'  => [],
				];
			},
			5,
			2
		);
		wp_set_current_user( $this->user );

		$this->assertSame( self::PHONE, $this->page( 'POST', [ 'phone' => self::PHONE ] )->get_data()['pending']['phone'] );

		$this->assertSame( [ 'POST', 'DELETE', 'POST' ], array_column( $routed, 0 ) );
		$this->assertSame( [ 'all' => true ], $routed[1][1] );
	}

	public function test_every_user_of_the_chat_unlinks_the_number_of_the_site_and_nobody_else(): void {
		$this->router( 200, [ 'unlinked' => 1 ] );
		$manager = self::factory()->user->create( [ 'role' => 'editor' ] );
		get_userdata( $manager )->add_cap( Module::CAP );
		foreach ( [ self::factory()->user->create(), $manager ] as $user ) {
			wp_set_current_user( $user );
			foreach ( [ 'GET', 'POST', 'DELETE' ] as $method ) {
				$this->assertSame( 403, $this->page( $method, [ 'phone' => '+393330000000' ] )->get_status(), "{$method} without the chat." );
			}
		}
		$this->assertSame( [], $this->routed );

		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		get_userdata( $editor )->add_cap( Module::CHAT_CAP );
		wp_set_current_user( $editor );
		$this->assertSame( [ null, null ], array_values( array_intersect_key( $this->page( 'DELETE' )->get_data(), array_flip( [ 'phone', 'holder' ] ) ) ) );
		$this->assertSame( [ 'user' => $this->user ], json_decode( $this->routed[0][1]['body'], true ) );
		$this->assertFalse( get_user_option( 'barrio_whatsapp_phone', $this->user ) );
	}

	public function test_unlinking_from_the_page_tells_the_router_and_does_not_wait_for_it(): void {
		$this->router( 200, [ 'unlinked' => 1 ] );
		update_user_option( $this->user, 'barrio_whatsapp_chat', 12 );
		wp_set_current_user( $this->user );

		$this->assertSame( [ null, null ], array_values( array_intersect_key( $this->page( 'DELETE' )->get_data(), array_flip( [ 'phone', 'pending' ] ) ) ) );

		[ $url, $args ] = $this->routed[0];
		$this->assertSame( [ rest_url( 'barrio-whatsapp/v1/links' ), 'DELETE', [ 'user' => $this->user ] ], [ $url, $args['method'], json_decode( $args['body'], true ) ] );
		$this->assertFalse( get_user_option( 'barrio_whatsapp_chat', $this->user ) );

		$this->pending( self::PHONE );
		$this->router( 0, new WP_Error( 'http_request_failed', 'cURL error 7' ) );
		$this->assertNull( $this->page( 'DELETE' )->get_data()['pending'] );
		$error = $this->page( 'POST', [ 'phone' => self::PHONE ] )->as_error();
		$this->assertSame( [ 'barrio_whatsapp_router', 'The WhatsApp router does not answer.', 502 ], [ $error->get_error_code(), $error->get_error_message(), $error->get_error_data()['status'] ], 'Not the text of cURL.' );
		array_pop( $this->routed );
		$this->assertCount( 2, $this->routed );
		$this->page( 'DELETE' );
		$this->assertCount( 2, $this->routed, 'Nothing to unlink.' );
	}

	public function test_a_user_deleted_or_removed_from_the_site_is_unlinked_in_the_router(): void {
		$this->router( 200, [ 'unlinked' => 1 ] );
		$other = self::factory()->user->create();

		self::delete_user( $other );
		$this->assertSame( [], $this->routed );
		self::delete_user( $this->user );

		$this->assertCount( 1, $this->routed, 'Once, also on a network.' );
		$this->assertSame( [ 'user' => $this->user ], json_decode( $this->routed[0][1]['body'], true ) );
	}

	public function test_uninstalling_the_extension_unlinks_every_number_of_the_site(): void {
		$this->router( 200, [ 'unlinked' => 3 ] );
		update_user_option( $this->user, 'barrio_whatsapp_chat', 12 );
		$this->pending( '+393330000000' );

		barrio_whatsapp_uninstall();

		$this->assertSame( [ 'DELETE', [ 'all' => true ] ], [ $this->routed[0][1]['method'], json_decode( $this->routed[0][1]['body'], true ) ] );
		$this->assertFalse( get_option( 'barrio_whatsapp' ) );
		foreach ( [ 'barrio_whatsapp_phone', 'barrio_whatsapp_pending', 'barrio_whatsapp_chat' ] as $key ) {
			$this->assertFalse( get_user_option( $key, $this->user ), $key );
		}
	}

	public function test_a_page_from_the_router_instead_of_json_is_an_error(): void {
		add_filter(
			'pre_http_request',
			static fn(): array => [
				'headers'  => [],
				'body'     => '<html>Log in</html>',
				'response' => [ 'code' => 200 ],
				'cookies'  => [],
			],
			5
		);
		delete_user_option( $this->user, 'barrio_whatsapp_phone' );
		wp_set_current_user( $this->user );

		$this->assertSame( [ 'barrio_whatsapp_router', 502 ], $this->code( $this->page( 'POST', [ 'phone' => '+393330000000' ] ) ) );
		$this->assertFalse( get_user_option( 'barrio_whatsapp_pending', $this->user ), 'No wait that the page does not show.' );
	}

	public function test_a_test_copy_neither_links_nor_unlinks_the_numbers_of_the_site(): void {
		$this->router( 200, [ 'unlinked' => 1 ] );
		add_filter( 'barrio_outbound', '__return_false' );
		delete_user_option( $this->user, 'barrio_whatsapp_phone' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$this->assertSame( [ 'barrio_whatsapp_outbound', 409 ], $this->code( $this->page( 'POST', [ 'phone' => '+393330000000' ] ) ) );
		$request = new WP_REST_Request( 'DELETE', '/barrio/v1/whatsapp/settings' );
		$this->assertNull( rest_do_request( $request )->get_data()['router'], 'The copy forgets the key.' );
		$this->assertSame( [], $this->routed, 'The router keeps the numbers of the site.' );
	}

	public function test_who_manages_the_agents_pastes_and_removes_the_key(): void {
		$this->router( 200, [ 'unlinked' => 1 ] );
		$settings = static function ( string $method, array $params = [] ): WP_REST_Response {
			$request = new WP_REST_Request( $method, '/barrio/v1/whatsapp/settings' );
			$request->set_body_params( $params );
			return rest_do_request( $request );
		};
		wp_set_current_user( $this->user );
		$this->assertSame( 403, $settings( 'GET' )->get_status() );
		$this->assertArrayHasKey( 'whatsapp', apply_filters( 'barrio_admin_data', [] ), 'Who uses the chat sees the WhatsApp card.' );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->assertSame(
			[
				'router' => rest_url(),
				'number' => '',
				'proxy'  => false,
			],
			$settings( 'GET' )->get_data()
		);
		add_filter( 'home_url', static fn( string $url ): string => set_url_scheme( $url, 'https' ) );
		$this->assertFalse( $settings( 'GET' )->get_data()['proxy'] );
		unset( $_SERVER['HTTPS'] );
		$this->assertTrue( $settings( 'GET' )->get_data()['proxy'], 'The site is in https and PHP does not know.' );
		$_SERVER['HTTPS'] = 'on';
		remove_all_filters( 'home_url' );
		$this->assertSame( [ 'connected' => true ], apply_filters( 'barrio_admin_data', [] )['whatsapp'] );

		$this->assertSame( [ 'barrio_whatsapp_key', 400 ], $this->code( $settings( 'PUT', [ 'key' => 'abc' ] ) ) );
		$this->assertSame(
			[
				'router' => null,
				'number' => '',
				'proxy'  => false,
			],
			$settings( 'DELETE' )->get_data()
		);
		$this->assertSame( [ 'DELETE', [ 'all' => true ] ], [ $this->routed[0][1]['method'], json_decode( $this->routed[0][1]['body'], true ) ] );
		$this->assertFalse( get_user_option( 'barrio_whatsapp_phone', $this->user ) );
		$this->assertSame( [ 'connected' => false ], apply_filters( 'barrio_admin_data', [] )['whatsapp'] );

		$this->assertSame( rest_url(), $settings( 'PUT', [ 'key' => Sites::key( self::SITE, $this->secret ) ] )->get_data()['router'] );
	}

	public function test_a_message_goes_to_the_chat_of_the_user_with_the_instructions_for_whatsapp(): void {
		$this->turns[] = [
			'role'  => 'model',
			'parts' => [ [ 'text' => '*Buongiorno!*' ] ],
		];

		$sent   = $this->event( 'message', [ 'text' => 'Ciao' ] )->get_data();
		$answer = $this->event( 'continue' )->get_data();

		$this->assertSame( [ 'model', 'user' ], [ $sent['next'], $answer['next'] ] );
		$this->assertSame( $sent['id'], $answer['id'] );
		$this->assertSame( $sent['id'], (int) get_user_option( 'barrio_whatsapp_chat', $this->user ) );
		$this->assertSame( [ [ (string) $this->user, 'whatsapp' ] ], array_map( 'array_values', Db::rows( 'SELECT user_id, channel FROM ' . Db::table( 'agents_chats' ) ) ) );
		$this->assertSame(
			[
				'role' => 'model',
				'text' => '*Buongiorno!*',
			],
			$answer['messages'][0]
		);
		$instructions = json_decode( $this->requests[0], true )['systemInstruction']['parts'][0]['text'];
		$this->assertStringContainsString( 'This chat is WhatsApp: write like a person in a chat, briefly and conversationally, and ask one question at a time.', $instructions );
		$this->assertStringContainsString( 'no bulleted lists unless the user asks for a list or it really helps', $instructions );
		$this->assertStringContainsString( 'do not repeat links or list the sources again. The user can write /nuova', $instructions );
		$this->assertStringContainsString( 'or by asking you: then find it with list-changes', $instructions, 'Undo from the chat, as in the page.' );
		$this->assertStringContainsString( '/cambia-sito to write to another site linked to the same number', $instructions );
		$this->assertStringContainsString( 'After 24 hours without messages a new conversation starts by itself: if the user refers to something you cannot see, it was in an earlier one, so look for it with search-chats.', $instructions );
		$this->assertStringNotContainsString( 'without Markdown: the chat shows it as it is', $instructions );
		$this->assertSame( 'The page.', apply_filters( 'barrio_agents_chat_instructions', 'The page.' ), 'Only in the requests of WhatsApp.' );

		$this->assertSame( 'barrio_agents_chat_answered', $this->event( 'continue' )->as_error()->get_error_code(), 'An error of the chat comes back as it is.' );
	}

	public function test_the_memory_goes_to_the_model_as_in_the_page_but_shows_nothing_on_whatsapp(): void {
		wp_set_current_user( $this->user );
		$before = Conversations::save(
			0,
			[
				[
					'role'  => 'user',
					'parts' => [ [ 'text' => 'Il banner di Natale è rosso' ] ],
				],
			],
			[],
			[
				[
					'role' => 'user',
					'text' => 'Il banner di Natale è rosso',
				],
			]
		);
		do_action( 'barrio_agents_embed' );
		wp_set_current_user( 0 );
		$this->embedded = [];
		$this->turns    = [
			[
				'role'  => 'model',
				'parts' => [
					[
						'functionCall' => [
							'name' => 'search-chats',
							'args' => [ 'query' => 'banner di Natale' ],
						],
					],
				],
			],
			[
				'role'  => 'model',
				'parts' => [ [ 'text' => 'Era rosso.' ] ],
			],
		];

		$steps   = [ $this->event( 'message', [ 'text' => "Com'era il banner di Natale?" ] )->get_data() ];
		$steps[] = $this->event( 'continue' )->get_data();
		$steps[] = $this->event( 'continue' )->get_data();

		$this->assertSame( [ "task: search result | query: Com'era il banner di Natale?", 'task: search result | query: banner di Natale' ], $this->embedded );
		$this->assertStringStartsWith( 'Pieces of earlier conversations, found for this message: ', json_decode( $this->requests[0], true )['contents'][0]['parts'][1]['text'] );
		$found = json_decode( $this->requests[1], true )['contents'][2]['parts'][0]['functionResponse']['response']['output'][0];
		$this->assertSame( [ $before, 'chat' ], [ $found['chat'], $found['channel'] ], 'Also the conversations of the page.' );
		$this->assertSame( [], array_column( array_merge( ...array_column( $steps, 'messages' ) ), 'chats' ), 'No line for the page, nor titles for the router.' );
		$this->assertSame(
			[
				[
					'type' => 'text',
					'text' => [ 'body' => 'Era rosso.' ],
				],
			],
			array_merge( ...array_map( static fn( array $step ): array => Reply::messages( $step, self::SITE ), $steps ) ),
			'On WhatsApp only the answer.'
		);
	}

	public function test_the_sources_of_a_web_search_are_their_domains_without_the_links_of_google(): void {
		update_option( 'barrio_agents', [ 'chat' => [ 'web' => [ 'search' => true ] ] ] );
		$redirect    = 'https://vertexaisearch.cloud.google.com/grounding-api-redirect/';
		$this->turns = [
			[
				'role'  => 'model',
				'parts' => [
					[
						'functionCall' => [
							'name' => 'search-web',
							'args' => [ 'query' => 'Quando apre il mercatino di Natale di Como?' ],
						],
					],
				],
			],
			[
				'content'           => [
					'role'  => 'model',
					'parts' => [ [ 'text' => 'Dal 22 novembre.' ] ],
				],
				'groundingMetadata' => [
					'groundingChunks' => [
						[
							'web' => [
								'uri'    => "{$redirect}AUZIYQ",
								'title'  => 'Mercatino di Natale - Comune di Como',
								'domain' => 'comune.como.it',
							],
						],
						[
							'web' => [
								'uri'   => "{$redirect}AUZIYR",
								'title' => 'comune.como.it',
							],
						],
					],
				],
			],
			[
				'role'  => 'model',
				'parts' => [ [ 'text' => 'Apre il 22 novembre.' ] ],
			],
		];

		$steps    = [ $this->event( 'message', [ 'text' => 'Quando apre il mercatino?' ] )->get_data() ];
		$steps[]  = $this->event( 'continue' )->get_data();
		$steps[]  = $this->event( 'continue' )->get_data();
		$sources  = [];
		$messages = [];
		foreach ( $steps as $step ) {
			$messages = [ ...$messages, ...Reply::messages( $step, self::SITE, $sources ) ];
		}

		$this->assertSame(
			[
				[
					'type' => 'text',
					'text' => [ 'body' => "Apre il 22 novembre.\n\nSources: comune.como.it" ],
				],
			],
			$messages,
			'The domain once, without the links of Google.'
		);
	}

	public function test_the_site_answers_in_the_language_of_the_user(): void {
		// WordPress passa solo ai locale installati: qui si finge che ci sia l'italiano.
		$switcher = $GLOBALS['wp_locale_switcher'];
		add_filter( 'get_available_languages', static fn(): array => [ 'it_IT' ] );
		$GLOBALS['wp_locale_switcher'] = new WP_Locale_Switcher(); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- globale di WordPress.
		$GLOBALS['wp_locale_switcher']->init();
		update_user_meta( $this->user, 'locale', 'it_IT' );
		// Ogni stringa del plugin dice in quale locale è nata.
		add_filter( 'gettext_barrio-suite', static fn( string $translation, string $text ): string => get_locale() . ":{$text}", 10, 2 );
		$id = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_title'  => 'Saldi',
			]
		);
		wp_set_current_user( $this->user );
		Abilities::execute(
			'content-trash',
			Abilities::rows()['content-trash'],
			[
				'type' => 'page',
				'id'   => $id,
			]
		);
		wp_set_current_user( 0 );
		try {
			$this->event( 'continue' );
			$this->assertSame( 'it_IT', get_locale() );
			$this->assertSame( 'it_IT:Move a content to the trash: Saldi', $this->event( 'undo', [ 'log' => (int) Db::var( 'SELECT MAX(id) FROM ' . Db::table( 'agents_log' ) ) ] )->get_data()['change'], 'What the log says, in the language of the user.' );
		} finally {
			restore_current_locale();
			$GLOBALS['wp_locale_switcher'] = $switcher; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- globale di WordPress.
		}
	}

	public function test_a_confirmation_names_its_wait_and_undo_takes_a_change_back(): void {
		$id            = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'draft',
			]
		);
		$this->turns[] = [
			'role'  => 'model',
			'parts' => [
				[
					'functionCall' => [
						'name' => 'content-trash',
						'args' => [
							'type' => 'page',
							'id'   => $id,
						],
					],
				],
			],
		];
		$this->event( 'message', [ 'text' => 'Cestina la bozza' ] );
		$waiting = $this->event( 'continue' )->get_data();
		$wait    = $waiting['id'] * 100000 + 2;

		$this->assertSame( [ 'confirm', $wait ], [ $waiting['next'], $waiting['wait'] ], 'The conversation is in the wait.' );
		foreach ( [ $wait - 1, $wait + 100000 ] as $past ) {
			$this->assertSame(
				'barrio_agents_chat_expired',
				$this->event(
					'confirm',
					[
						'confirm' => true,
						'wait'    => $past,
					]
				)->as_error()->get_error_code(),
				'A past wait, also of another conversation with the same turns.'
			);
		}

		$done = $this->event(
			'confirm',
			[
				'confirm' => true,
				'wait'    => $wait,
			]
		)->get_data();
		$log  = $done['messages'][0]['calls'][0]['undo'];

		$this->assertSame( 'trash', get_post_status( $id ) );
		$this->assertSame( [ [ (string) $this->user, 'whatsapp' ] ], array_map( 'array_values', Db::rows( 'SELECT user_id, channel FROM ' . Db::table( 'agents_log' ) ) ), 'With the switches of the chat.' );
		$this->assertSame( 'chat', apply_filters( 'barrio_agents_chat_channel', 'chat' ), 'Only in the requests of WhatsApp.' );
		$this->assertSame(
			[
				'undone' => true,
				'change' => 'Move a content to the trash: ' . get_the_title( $id ),
			],
			$this->event( 'undo', [ 'log' => $log ] )->get_data(),
			'With what it undid, for the answer on WhatsApp.'
		);
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertSame( 'barrio_agents_undone', $this->event( 'undo', [ 'log' => $log ] )->as_error()->get_error_code() );
	}

	public function test_a_short_yes_written_on_whatsapp_confirms_as_the_button(): void {
		$id            = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'draft',
			]
		);
		$this->turns[] = [
			'role'  => 'model',
			'parts' => [
				[
					'functionCall' => [
						'name' => 'content-trash',
						'args' => [
							'type' => 'page',
							'id'   => $id,
						],
					],
				],
			],
		];
		$this->event( 'message', [ 'text' => 'Cestina la bozza' ] );
		$this->assertSame( 'confirm', $this->event( 'continue' )->get_data()['next'] );

		$done = $this->event( 'message', [ 'text' => 'ok 👍' ] )->get_data();

		$this->assertSame( [ 'model', 'ok', 'trash' ], [ $done['next'], $done['messages'][1]['calls'][0]['status'], get_post_status( $id ) ] );
		$this->assertSame( [ [ (string) $this->user, 'whatsapp' ] ], array_map( 'array_values', Db::rows( 'SELECT user_id, channel FROM ' . Db::table( 'agents_log' ) ) ) );
		$shown = Reply::messages( $done, self::SITE );
		$this->assertSame( Reply::messages( [ 'messages' => [ $done['messages'][1] ] ] + $done, self::SITE ), $shown, 'WhatsApp shows what follows a tap.' );
		$this->assertStringContainsString( '✓ Move a content to the trash', (string) wp_json_encode( $shown, JSON_UNESCAPED_UNICODE ) );
	}

	public function test_the_user_undoes_from_whatsapp_a_change_made_in_the_page(): void {
		$id = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_title'  => 'Saldi',
			]
		);
		wp_set_current_user( $this->user );
		$page = [
			'type' => 'page',
			'id'   => $id,
		];
		Abilities::through( Channel::Chat, static fn() => Abilities::execute( 'content-trash', Abilities::rows()['content-trash'], $page ) );
		$log = (int) Db::var( 'SELECT id FROM ' . Db::table( 'agents_log' ) );
		wp_set_current_user( 0 );
		$call        = static fn( string $name, array $args ): array => [
			'role'  => 'model',
			'parts' => [
				[
					'functionCall' => [
						'name' => $name,
						'args' => $args,
					],
				],
			],
		];
		$this->turns = [ $call( 'list-changes', [] ), $call( 'undo-change', [ 'ids' => [ $log ] ] ) ];

		$this->event( 'message', [ 'text' => 'Annulla l\'ultima modifica che ho fatto nella pagina' ] );
		$listed  = $this->event( 'continue' )->get_data();
		$waiting = $this->event( 'continue' )->get_data();

		$this->assertSame( [ 'List your changes', 'ok' ], [ $listed['messages'][0]['calls'][0]['label'], $listed['messages'][0]['calls'][0]['status'] ] );
		$this->assertSame( [ 'list-changes', 'undo-change' ], array_values( array_intersect( array_column( json_decode( $this->requests[0], true )['tools'][0]['functionDeclarations'], 'name' ), [ 'list-changes', 'undo-change' ] ) ), 'The functions of the chat, also on WhatsApp.' );
		$this->assertSame( 'chat', Conversations::find( $listed['id'], Channel::Whatsapp )['contents'][2]['parts'][0]['functionResponse']['response']['output'][0]['channel'] ?? null );
		$this->assertSame( [ 'confirm', 'Move a content to the trash: Saldi', 'trash' ], [ $waiting['next'], $waiting['confirm'][0]['lines'][0]['value'], get_post_status( $id ) ] );

		$done = $this->event(
			'confirm',
			[
				'confirm' => true,
				'wait'    => $waiting['wait'],
			]
		)->get_data();

		$this->assertSame( [ 'Undo: Move a content to the trash: Saldi', 'ok' ], [ $done['messages'][0]['calls'][0]['label'], $done['messages'][0]['calls'][0]['status'] ] );
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertSame( 'barrio_agents_undone', $this->event( 'undo', [ 'log' => $log ] )->as_error()->get_error_code(), 'Undone once, also for the button.' );
	}

	public function test_undo_asks_first_when_later_changes_to_the_same_object_are_lost_too(): void {
		wp_set_current_user( $this->user );
		$run  = static function ( string $name, array $input ): int {
			Abilities::through( Channel::Whatsapp, static fn() => Abilities::execute( $name, Abilities::rows()[ $name ], $input ) );
			return (int) Db::var( 'SELECT MAX(id) FROM ' . Db::table( 'agents_log' ) );
		};
		$page = static fn( int $log ): int => (int) Db::var( 'SELECT object_id FROM ' . Db::table( 'agents_log' ) . " WHERE id = {$log}" );
		$at   = static fn( int $log ): string => (string) wp_date( (string) get_option( 'time_format' ), (int) strtotime( Db::var( 'SELECT created_at FROM ' . Db::table( 'agents_log' ) . " WHERE id = {$log}" ) . ' UTC' ) );
		// Una pagina creata, poi il titolo cambiato dopo: annullare la prima perde anche il titolo.
		$shelf                = static function () use ( $run, $page ): array {
			$created = $run(
				'content-create',
				[
					'type'  => 'page',
					'title' => 'Scaffale',
				]
			);
			$titled  = $run(
				'content-update',
				[
					'type'  => 'page',
					'id'    => $page( $created ),
					'title' => 'Scaffale WA 1',
				]
			);
			return [ $created, $titled ];
		};
		[ $created, $titled ] = $shelf();
		$alone                = $run(
			'content-create',
			[
				'type'  => 'page',
				'title' => 'Vetrina',
			]
		);
		wp_set_current_user( 0 );

		$this->assertSame( [ true, 'trash' ], [ $this->event( 'undo', [ 'log' => $alone ] )->get_data()['undone'], get_post_status( $page( $alone ) ) ], 'Without later changes, at once as before.' );

		$asked = $this->event( 'undo', [ 'log' => $created ] )->get_data();

		$this->assertSame( [ 'confirm', 'undo-change', 'draft' ], [ $asked['next'], $asked['confirm'][0]['name'], get_post_status( $page( $created ) ) ], 'Nothing undone before the confirmation.' );
		$this->assertSame( [ 'Removed', 'Scaffale WA 1' ], array_values( $asked['confirm'][0]['lines'][1] ) );
		$this->assertSame( [ 'Also lost', 'Update a content: Scaffale WA 1, ' . $at( $titled ) ], array_values( $asked['confirm'][0]['lines'][2] ) );
		$this->assertSame( $asked['id'], (int) get_user_option( 'barrio_whatsapp_chat', $this->user ), 'A conversation for it, which goes on.' );
		$contents = Conversations::find( $asked['id'], Channel::Whatsapp )['contents'];
		$this->assertSame( [ 'user', 'model' ], array_column( $contents, 'role' ) );
		// MySQL riordina le chiavi delle colonne JSON.
		$this->assertEquals(
			[
				'functionCall'     => [
					'name' => 'undo-change',
					'args' => [ 'ids' => [ $created ] ],
				],
				'thoughtSignature' => 'skip_thought_signature_validator',
			],
			$contents[1]['parts'][0]
		);
		$this->assertStringContainsString( 'confirm:' . self::SITE . ":{$asked['wait']}", (string) wp_json_encode( Reply::messages( $asked, self::SITE ) ), 'WhatsApp shows it like any Confirm.' );
		$this->assertSame( 'barrio_agents_chat_waiting', $this->event( 'undo', [ 'log' => $created ] )->as_error()->get_error_code() );

		$done = $this->event(
			'confirm',
			[
				'confirm' => true,
				'wait'    => $asked['wait'],
			]
		)->get_data();

		$this->assertSame( [ 'Undo: Create a content: Scaffale WA 1', 'ok', 'trash' ], [ $done['messages'][0]['calls'][0]['label'], $done['messages'][0]['calls'][0]['status'], get_post_status( $page( $created ) ) ] );

		wp_set_current_user( $this->user );
		[ $again ] = $shelf();
		wp_set_current_user( 0 );
		$this->assertSame( 'confirm', $this->event( 'undo', [ 'log' => $again ] )->get_data()['next'] );
		$this->event( 'message', [ 'text' => 'sì' ] );
		$this->assertSame( 'trash', get_post_status( $page( $again ) ), 'A written yes confirms too.' );
	}

	public function test_new_and_a_conversation_that_is_gone_start_another(): void {
		$this->turns[] = [
			'role'  => 'model',
			'parts' => [ [ 'text' => 'Ciao' ] ],
		];
		$first         = $this->event( 'message', [ 'text' => 'Uno' ] )->get_data()['id'];

		$this->assertSame( [], $this->event( 'new' )->get_data() );
		$this->assertFalse( get_user_option( 'barrio_whatsapp_chat', $this->user ) );
		$this->assertSame( 'barrio_agents_chat_not_found', $this->event( 'continue' )->as_error()->get_error_code() );

		$second = $this->event( 'message', [ 'text' => 'Due' ] )->get_data()['id'];
		$this->assertNotSame( $first, $second );

		Db::query( 'DELETE FROM ' . Db::table( 'agents_chats' ) );
		$third = $this->event( 'message', [ 'text' => 'Tre' ] )->get_data()['id'];
		$this->assertNotSame( $second, $third );
		$this->assertSame( $third, (int) get_user_option( 'barrio_whatsapp_chat', $this->user ) );

		wp_set_current_user( $this->user );
		$page = Conversations::save(
			0,
			[
				[
					'role'  => 'user',
					'parts' => [ [ 'text' => 'Dalla pagina' ] ],
				],
			],
			[],
			[
				[
					'role' => 'user',
					'text' => 'Dalla pagina',
				],
			]
		);
		wp_set_current_user( 0 );
		update_user_option( $this->user, 'barrio_whatsapp_chat', $page );
		$this->assertSame( 'barrio_agents_chat_not_found', $this->event( 'continue' )->as_error()->get_error_code(), 'One of the page goes on only there.' );
		$fourth = $this->event( 'message', [ 'text' => 'Quattro' ] )->get_data()['id'];
		$this->assertNotSame( $page, $fourth );
		$this->assertSame( 'whatsapp', Db::var( 'SELECT channel FROM ' . Db::table( 'agents_chats' ) . " WHERE id = {$fourth}" ) );
	}

	public function test_a_message_after_24_hours_without_messages_starts_a_new_conversation(): void {
		$page        = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'draft',
			]
		);
		$this->turns = [
			[
				'role'  => 'model',
				'parts' => [ [ 'text' => 'Ciao' ] ],
			],
			[
				'role'  => 'model',
				'parts' => [
					[
						'functionCall' => [
							'name' => 'content-trash',
							'args' => [
								'type' => 'page',
								'id'   => $page,
							],
						],
					],
				],
			],
			[
				'role'  => 'model',
				'parts' => [ [ 'text' => 'Buongiorno' ] ],
			],
		];
		$first       = $this->event( 'message', [ 'text' => 'Uno' ] )->get_data()['id'];
		$this->event( 'continue' );
		$this->idle( $first, 23 );
		$this->assertSame( $first, $this->event( 'message', [ 'text' => 'Cestina la bozza' ] )->get_data()['id'], 'Within 24 hours, the same conversation.' );
		$this->assertSame( $first * 100000 + 4, $this->event( 'continue' )->get_data()['wait'] );

		$this->idle( $first, 25 );
		$second = $this->event( 'message', [ 'text' => 'Buongiorno' ] )->get_data()['id'];
		$this->assertNotSame( $first, $second );
		$this->assertSame( $second, (int) get_user_option( 'barrio_whatsapp_chat', $this->user ) );
		$this->assertSame( 'user', $this->event( 'continue' )->get_data()['next'] );
		$this->assertCount( 1, json_decode( $this->requests[2], true )['contents'], 'Without the old messages.' );

		$this->assertSame(
			'barrio_agents_chat_expired',
			$this->event(
				'confirm',
				[
					'confirm' => true,
					'wait'    => $first * 100000 + 4,
				]
			)->as_error()->get_error_code(),
			'Confirm of the conversation before fails as a past wait.'
		);
		$this->assertSame( 'draft', get_post_status( $page ) );
	}

	public function test_files_come_with_their_sha256_and_without_a_caption_get_a_text(): void {
		update_option( 'barrio_agents', [ 'chat' => [ 'media' => array_fill_keys( [ 'read', 'write' ], true ) ] ] );
		$photo = $this->file();
		$video = [
			'name' => 'whatsapp.mp4',
			'type' => 'video/mp4',
		] + $this->file( (string) file_get_contents( DIR_TESTDATA . '/uploads/small-video.mp4' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- un video di prova.
		$json  = $this->json(
			'message',
			[
				'files' => [
					'file0' => hash_file( 'sha256', $photo['tmp_name'] ),
					'file1' => hash_file( 'sha256', $video['tmp_name'] ),
				],
			]
		);

		$this->assertSame( 'The files do not match the signature.', $this->refused( $json, $this->sign( $json ), [ 'file0' => $photo ] ) );
		foreach ( [ [], [ 'file0' => [ 'error' => UPLOAD_ERR_INI_SIZE ] + $photo ] ] as $dropped ) {
			$error = $this->request( $json, $this->sign( $json ), $dropped )->as_error();
			$this->assertSame( [ 'barrio_whatsapp_size', 413 ], [ $error->get_error_code(), $error->get_error_data()['status'] ], 'What PHP drops beyond its limits is not a wrong signature: trying again would not help.' );
		}

		$sent = $this->request(
			$json,
			$this->sign( $json ),
			[
				'file0' => $photo,
				'file1' => $video,
			]
		)->get_data();

		$this->assertSame( [ 'Attached files', [ 'ok', 'ok' ] ], [ $sent['messages'][0]['text'], array_column( $sent['messages'][1]['calls'], 'status' ) ] );
		$this->assertSame( [], $this->embedded, 'Without a caption, no memory.' );
		[ $image, $movie ] = array_map( 'intval', Db::col( 'SELECT object_id FROM ' . Db::table( 'agents_log' ) . ' ORDER BY id' ) );
		$this->assertSame( [ 'attachment', (string) $this->user, 'video/mp4' ], [ get_post_type( $image ), get_post_field( 'post_author', $image ), get_post_mime_type( $movie ) ] );
		$this->assertSame( [ 'whatsapp', 'whatsapp' ], Db::col( 'SELECT channel FROM ' . Db::table( 'agents_log' ) ) );

		$this->turns[] = [
			'role'  => 'model',
			'parts' => [ [ 'text' => 'Belle.' ] ],
		];
		$this->event( 'continue' );
		$parts = json_decode( $this->requests[0], true )['contents'][0]['parts'];
		$this->assertSame( [ 'text', 'text', 'inlineData', 'text', 'text', 'text' ], array_map( 'array_key_first', $parts ), 'The last is the time.' );
		$this->assertSame( 'You cannot see the content of this file, only what the text before says about it.', $parts[4]['text'], 'Of a video the model has only the text.' );
		wp_delete_attachment( $image, true );
		wp_delete_attachment( $movie, true );
	}

	public function test_on_a_network_a_number_is_linked_on_one_site(): void {
		$this->skipWithoutMultisite();
		$this->router( 200, [ 'unlinked' => 1 ] );
		$blog = self::factory()->blog->create();
		switch_to_blog( $blog );
		$this->assertFalse( get_user_option( 'barrio_whatsapp_phone', $this->user ) );
		update_user_option(
			$this->user,
			'barrio_whatsapp_pending',
			[
				'phone'   => '+393330000000',
				'expires' => time() + 60,
			]
		);
		$this->assertSame( [ $this->user ], wp_list_pluck( barrio_whatsapp_users(), 'ID' ), 'Also who is not a member of this site, like a super admin.' );
		restore_current_blog();

		barrio_whatsapp_uninstall();

		$this->assertCount( 1, $this->routed, 'Only the site with a router.' );
		$this->assertFalse( get_user_option( 'barrio_whatsapp_phone', $this->user ) );
		switch_to_blog( $blog );
		$this->assertFalse( get_user_option( 'barrio_whatsapp_pending', $this->user ) );
		restore_current_blog();
	}

	/**
	 * Le richieste all'instradatore con la sua risposta, o il suo errore di rete.
	 *
	 * @param array<string, mixed>|WP_Error $answer
	 */
	private function router( int $code, array|WP_Error $answer ): void {
		remove_all_filters( 'pre_http_request', 5 );
		add_filter(
			'pre_http_request',
			function ( mixed $pre, array $args, string $url ) use ( $code, $answer ): mixed {
				if ( ! str_starts_with( $url, rest_url( 'barrio-whatsapp/v1/' ) ) ) {
					return $pre;
				}
				$this->routed[] = [ $url, $args ];
				return is_wp_error( $answer ) ? $answer : [
					'headers'  => [],
					'body'     => (string) wp_json_encode( $answer ),
					'response' => [ 'code' => $code ],
					'cookies'  => [],
				];
			},
			5,
			3
		);
	}

	// L'ultimo passo della conversazione $hours ore fa.
	private function idle( int $chat, int $hours ): void {
		Db::query( 'UPDATE ' . Db::table( 'agents_chats' ) . " SET created_at = '2000-01-01', updated_at = '" . gmdate( 'Y-m-d H:i:s', time() - $hours * HOUR_IN_SECONDS ) . "' WHERE id = {$chat}" );
	}

	private function pending( string $phone, ?int $expires = null ): void {
		update_user_option(
			$this->user,
			'barrio_whatsapp_pending',
			[
				'phone'   => $phone,
				'expires' => $expires ?? time() + HOUR_IN_SECONDS,
			]
		);
	}

	/**
	 * Le rotte del collegamento per la pagina.
	 *
	 * @param array<string, mixed> $params
	 */
	private function page( string $method, array $params = [] ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/barrio/v1/whatsapp/link' );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_do_request( $request );
	}

	/** @return array{string, int} */
	private function code( WP_REST_Response $response ): array {
		return [ (string) $response->as_error()->get_error_code(), $response->get_status() ];
	}

	/**
	 * Un evento firmato dall'instradatore.
	 *
	 * @param array<string, mixed> $data
	 */
	private function event( string $event, array $data = [] ): WP_REST_Response {
		$json = $this->json( $event, $data );
		return $this->request( $json, $this->sign( $json ) );
	}

	/** @param array<string, mixed> $data */
	private function json( string $event, array $data = [] ): string {
		return (string) wp_json_encode(
			$data + [
				'event' => $event,
				'phone' => self::PHONE,
				'user'  => $this->user,
			]
		);
	}

	/** @return array<string, string> */
	private function sign( string $json ): array {
		return Signature::headers( self::SITE, $this->secret, 'POST', Sites::ROUTE, $json );
	}

	/**
	 * Il JSON nel corpo o, con dei file, in multipart.
	 *
	 * @param array<string, string>                    $headers
	 * @param array<string, array<string, mixed>>|null $files
	 */
	private function request( string $json, array $headers, ?array $files = null ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', Sites::ROUTE );
		$request->set_headers( $headers );
		if ( null === $files ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( $json );
		} else {
			$request->set_header( 'Content-Type', 'multipart/form-data; boundary=x' );
			$request->set_body_params( [ 'json' => $json ] );
			$request->set_file_params( $files );
		}
		return rest_do_request( $request );
	}

	/**
	 * Il messaggio del rifiuto della firma.
	 *
	 * @param array<string, string>                    $headers
	 * @param array<string, array<string, mixed>>|null $files
	 */
	private function refused( string $json, array $headers, ?array $files = null ): string {
		$error = $this->request( $json, $headers, $files )->as_error();
		$this->assertSame( [ 'barrio_whatsapp_signature', 401 ], [ $error->get_error_code(), $error->get_error_data()['status'] ] );
		return $error->get_error_message();
	}

	/** @return array<string, mixed> Una foto come in $_FILES, o un file con $content. */
	private function file( ?string $content = null ): array {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$temp = wp_tempnam( 'canola.jpg' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- un file di prova.
		file_put_contents( $temp, $content ?? file_get_contents( DIR_TESTDATA . '/images/canola.jpg' ) );
		return [
			'name'     => 'canola.jpg',
			'type'     => 'image/jpeg',
			'tmp_name' => $temp,
			'error'    => 0,
			'size'     => filesize( $temp ),
		];
	}
}
