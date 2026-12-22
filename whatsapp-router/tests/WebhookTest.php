<?php

namespace BarrioWhatsappRouter\Tests;

use BarrioWhatsappRouter\Meta;
use BarrioWhatsappRouter\Queue;
use BarrioWhatsappRouter\Schema;
use BarrioWhatsappRouter\Webhook;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

// Il webhook di Meta: la verifica dell'indirizzo, la firma con il segreto dell'app e la coda senza duplicati.
final class WebhookTest extends WP_UnitTestCase {

	private const SECRET = 'app-secret';

	/** @var list<array<string, mixed>> Le richieste alla coda. */
	private array $kicks = [];

	public function set_up(): void {
		parent::set_up();
		add_filter(
			'pre_http_request',
			function ( mixed $pre, array $args, string $url ): array {
				$this->assertSame( rest_url( Queue::ROUTE ), $url );
				$this->kicks[] = $args;
				return [
					'headers'  => [],
					'body'     => '',
					'response' => [ 'code' => 204 ],
					'cookies'  => [],
				];
			},
			10,
			3
		);
		Meta::save(
			[
				'phone_id' => '1065',
				'secret'   => self::SECRET,
				'verify'   => 'verify-token',
			] + Meta::settings()
		);
	}

	public function test_the_address_is_verified_only_with_the_verify_token(): void {
		$this->assertSame( '1158201444', $this->verify( 'verify-token' )->get_data() );
		$this->assertSame( 403, $this->verify( 'wrong' )->get_status() );
		$this->assertSame( 403, $this->verify( '' )->get_status() );
		$this->assertSame( 403, $this->verify( 'verify-token', 'unsubscribe' )->get_status() );
	}

	public function test_the_challenge_goes_out_as_plain_text(): void {
		$request = new WP_REST_Request( 'GET', Webhook::ROUTE );
		ob_start();
		$served = Webhook::challenge( false, new WP_REST_Response( '1158201444' ), $request, rest_get_server() );
		$this->assertSame( [ true, '1158201444' ], [ $served, ob_get_clean() ] );

		$this->assertFalse( Webhook::challenge( false, new WP_REST_Response( 'x', 403 ), $request, rest_get_server() ) );
		$this->assertNull( Webhook::challenge( null, new WP_REST_Response( 'x', 403 ), $request, rest_get_server() ), 'After a filter that forgot to return.' );
		$this->assertFalse( Webhook::challenge( false, new WP_REST_Response( 'x' ), new WP_REST_Request( 'GET', '/barrio-whatsapp/v1/links' ), rest_get_server() ) );
	}

	public function test_a_post_is_taken_only_signed_with_the_app_secret(): void {
		$body = $this->body( [ $this->text( 'wamid.1', 'Ciao' ) ] );

		$this->assertSame( 401, $this->post( $body, 'sha256=' . hash_hmac( 'sha256', $body, 'other' ) )->get_status() );
		$this->assertSame( 401, $this->post( $body, '' )->get_status() );
		$this->assertSame( 401, $this->post( $body . ' ', $this->sign( $body ) )->get_status() );
		$this->assertSame( 0, $this->queued() );

		Meta::save( [ 'secret' => '' ] + Meta::settings() );
		$this->assertSame( 401, $this->post( $body, 'sha256=' . hash_hmac( 'sha256', $body, '' ) )->get_status(), 'Without a secret nothing is signed.' );
	}

	public function test_messages_are_queued_once_without_who_sent_them(): void {
		$message = $this->text( 'wamid.1', 'Crea una bozza' ) + [ 'context' => [ 'id' => 'wamid.0' ] ];
		$body    = $this->body( [ $message, $this->text( 'wamid.2', 'Grazie' ) ] );

		$this->assertSame( 200, $this->post( $body )->get_status() );
		$this->assertSame( 200, $this->post( $body )->get_status(), 'Meta sends it again until it gets 200.' );

		$old = [ 'timestamp' => (string) ( time() - 2 * DAY_IN_SECONDS ) ] + $this->text( 'wamid.3', 'Di ieri' );
		$this->assertSame( 200, $this->post( $this->body( [ $old ] ) )->get_status() );

		$this->assertSame( 2, $this->queued(), 'Twice the same is one, and one sent more than a day ago is none: its duplicate is no longer known.' );
		$this->assertSame(
			[
				'wamid'   => 'wamid.1',
				'phone'   => '+393331234567',
				'payload' => '{"timestamp":"' . $message['timestamp'] . '","type":"text","text":{"body":"Crea una bozza"}}',
				'status'  => 'queued',
			],
			$GLOBALS['wpdb']->get_row( $GLOBALS['wpdb']->prepare( "SELECT wamid, phone, payload, status FROM %i WHERE wamid = 'wamid.1'", Schema::table( 'messages' ) ), ARRAY_A )
		);
	}

	public function test_the_queue_of_each_new_number_is_kicked_once_without_waiting_with_cron_as_a_fallback(): void {
		$other         = $this->text( 'wamid.3', 'Ciao' );
		$other['from'] = '393330000000';
		$body          = $this->body( [ $this->text( 'wamid.1', 'Crea una bozza' ), $this->text( 'wamid.2', 'Grazie' ), $other ] );

		$this->post( $body );
		$this->post( $body );

		$this->assertSame( [ '{"phone":"+393331234567"}', '{"phone":"+393330000000"}' ], array_column( $this->kicks, 'body' ), 'Once per number, and not again for a duplicate.' );
		$this->assertFalse( $this->kicks[0]['blocking'] );
		$this->assertSame( $this->sign( $this->kicks[0]['body'] ), $this->kicks[0]['headers']['X-Hub-Signature-256'] );
		$this->assertNotFalse( wp_next_scheduled( Queue::CRON, [ '+393331234567' ] ) );
		$this->assertNotFalse( wp_next_scheduled( Queue::CRON, [ '+393330000000' ] ) );

		$queue = new WP_REST_Request( 'POST', Queue::ROUTE );
		$queue->set_header( 'Content-Type', 'application/json' );
		$queue->set_body( $this->kicks[0]['body'] );
		$this->assertSame( 401, rest_do_request( $queue )->get_status() );
		$queue->set_header( 'X-Hub-Signature-256', $this->kicks[0]['headers']['X-Hub-Signature-256'] );
		$this->assertSame( 204, rest_do_request( $queue )->get_status() );
		$this->assertSame( 1, $this->queued( 'queued' ), 'The queue of that number only: it is not linked, and its messages are done.' );
	}

	public function test_statuses_other_numbers_and_bad_senders_are_ignored(): void {
		$other = json_decode( $this->body( [ $this->text( 'wamid.1', 'Ciao' ) ] ), true );
		$other['entry'][0]['changes'][0]['value']['metadata']['phone_number_id'] = '9999';
		$statuses = json_decode( $this->body( [] ), true );
		$statuses['entry'][0]['changes'][0]['value']['statuses'] = [
			[
				'id'     => 'wamid.out',
				'status' => 'read',
			],
			[
				'id'           => 'wamid.out2',
				'status'       => 'failed',
				'recipient_id' => '393331234567',
				'errors'       => [
					[
						'code'  => 131026,
						'title' => 'Message undeliverable',
					],
				],
			],
		];
		$bad = $this->body(
			[
				[
					'from' => '+39333',
					'id'   => 'wamid.3',
					'type' => 'text',
				],
				[
					'from' => '393331234567',
					'type' => 'text',
				],
			]
		);

		$lines = $this->log(
			function () use ( $other, $statuses, $bad ): void {
				foreach ( [ (string) wp_json_encode( $other ), (string) wp_json_encode( $statuses ), $bad ] as $body ) {
					$this->assertSame( 200, $this->post( $body )->get_status() );
				}
			}
		);
		$this->assertSame( 0, $this->queued() );
		$this->assertStringContainsString( 'Barrio WhatsApp Router: WhatsApp could not deliver a message (error 131026).', $lines, 'A failure that Meta tells later, without number or text.' );
		$this->assertStringNotContainsString( '3933312', $lines );
	}

	// Meta ripete ciò che non riceve 200: un messaggio che il database non ha preso deve tornare.
	public function test_a_message_the_database_does_not_take_is_asked_again(): void {
		global $wpdb;
		$body     = $this->body( [ $this->text( 'wamid.1', 'Ciao' ), $this->text( 'wamid.2', 'Grazie' ) ] );
		$fail     = static fn( string $query ): string => str_contains( $query, "'wamid.2'" ) ? 'SELECT * FROM no_such_table' : $query;
		add_filter( 'query', $fail );
		$suppress = $wpdb->suppress_errors();
		$status   = $this->post( $body )->get_status();
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $fail );

		$this->assertSame( 500, $status );
		$this->assertSame( [ '{"phone":"+393331234567"}' ], array_column( $this->kicks, 'body' ), 'What was saved is worked.' );
		$this->assertSame( 200, $this->post( $body )->get_status(), 'The one already saved is a duplicate.' );
		$this->assertSame( 2, $this->queued() );
	}

	// Chi ha uno username e non scrive da 30 giorni arriva senza numero, solo con il suo id di WhatsApp.
	public function test_a_message_without_a_number_from_who_is_not_linked_is_only_logged(): void {
		$message = array_diff_key( $this->text( 'wamid.1', 'Ciao' ), [ 'from' => 0 ] ) + [ 'from_user_id' => 'IT.13491208655302741918' ];

		$log = $this->log( fn() => $this->assertSame( 200, $this->post( $this->body( [ $message ] ) )->get_status() ) );

		$this->assertSame( 0, $this->queued() );
		$this->assertStringContainsString( 'Barrio WhatsApp Router: a message of type text came without a phone number, from a WhatsApp user no link knows.', $log );
		$this->assertStringNotContainsString( '1349120', $log );
	}

	// phpcs:disable WordPress.PHP.IniSet.Risky, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- il log di PHP di un test.
	private function log( callable $run ): string {
		$log = (string) wp_tempnam( 'php-errors' );
		$was = ini_set( 'error_log', $log );
		try {
			$run();
			return (string) file_get_contents( $log );
		} finally {
			ini_set( 'error_log', (string) $was );
			wp_delete_file( $log );
		}
	}
	// phpcs:enable

	private function verify( string $token, string $mode = 'subscribe' ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', Webhook::ROUTE );
		$request->set_query_params(
			[
				'hub_mode'         => $mode,
				'hub_verify_token' => $token,
				'hub_challenge'    => '1158201444',
			]
		);
		return rest_do_request( $request );
	}

	private function post( string $body, ?string $signature = null ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', Webhook::ROUTE );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'X-Hub-Signature-256', $signature ?? $this->sign( $body ) );
		$request->set_body( $body );
		return rest_do_request( $request );
	}

	private function sign( string $body ): string {
		return 'sha256=' . hash_hmac( 'sha256', $body, self::SECRET );
	}

	/** @param list<array<string, mixed>> $messages */
	private function body( array $messages ): string {
		return (string) wp_json_encode(
			[
				'object' => 'whatsapp_business_account',
				'entry'  => [
					[
						'id'      => '102290129340398',
						'changes' => [
							[
								'field' => 'messages',
								'value' => [
									'messaging_product' => 'whatsapp',
									'metadata'          => [
										'display_phone_number' => '390212345678',
										'phone_number_id' => '1065',
									],
									'contacts'          => [
										[
											'profile' => [ 'name' => 'Mario Rossi' ],
											'wa_id'   => '393331234567',
										],
									],
									'messages'          => $messages,
								],
							],
						],
					],
				],
			]
		);
	}

	/** @return array<string, mixed> */
	private function text( string $wamid, string $text ): array {
		return [
			'from'      => '393331234567',
			'id'        => $wamid,
			'timestamp' => (string) time(),
			'type'      => 'text',
			'text'      => [ 'body' => $text ],
		];
	}

	private function queued( ?string $status = null ): int {
		global $wpdb;
		return (int) ( $status
			? $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s', Schema::table( 'messages' ), $status ) )
			: $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Schema::table( 'messages' ) ) ) );
	}
}
