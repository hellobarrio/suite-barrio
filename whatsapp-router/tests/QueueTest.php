<?php

namespace BarrioWhatsappRouter\Tests;

use BarrioWhatsappRouter\Links;
use BarrioWhatsappRouter\Meta;
use BarrioWhatsappRouter\Queue;
use BarrioWhatsappRouter\Schema;
use BarrioWhatsappRouter\Signature;
use BarrioWhatsappRouter\Sites;
use BarrioWhatsappRouter\Webhook;
use Closure;
use ReflectionProperty;
use WP_Error;
use WP_REST_Request;
use WP_UnitTestCase;
use wpdb;

// La coda: dal webhook alla chat dei siti e ritorno, con Meta e i siti simulati su pre_http_request.
final class QueueTest extends WP_UnitTestCase {

	private const PHONE = '+393331234567';
	private const MEDIA = 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=';

	/** @var list<array{string, array<string, mixed>}> Le richieste a Meta: indirizzo e argomenti. */
	private array $meta = [];

	/** @var list<array<string, mixed>> Gli eventi mandati ai siti, ognuno con il sito, lo stato del messaggio in coda e i file. */
	private array $events = [];

	/** @var list<array<string, mixed>|WP_Error> Le risposte dei siti, in ordine. */
	private array $steps = [];

	/** @var array<string, array{0: string, 1: string, 2?: bool}> Per id, il tipo e il contenuto dei media di WhatsApp che non sono una foto di 4 byte, e false se Meta non ne dice il peso. */
	private array $media = [];

	/** @var array{id: int, secret: string} */
	private array $site;

	private int $wamid = 0;

	// Le richieste ai siti passano da http_api_curl e da un trasferimento di cURL, come con WP_Http.
	private bool $curl = false;

	// Meta non risponde a "sta scrivendo".
	private bool $down = false;

	/** @var list<int> Per ogni richiesta a un sito con $curl, quanti "sta scrivendo" durante il trasferimento. */
	private array $refreshed = [];

	// Messaggi che arrivano al primo "sta scrivendo", mentre la coda aspetta.
	private ?Closure $arrive = null;

	public function set_up(): void {
		parent::set_up();
		$_SERVER['HTTPS'] = 'on';
		Meta::save(
			[
				'phone_id' => '1065',
				'token'    => 'meta-token',
				'secret'   => 'app-secret',
			] + Meta::settings()
		);
		$this->site = $this->add( 'Libreria', 'https://libreria.example.com' );
		add_filter( 'pre_http_request', [ $this, 'http' ], 10, 3 );
	}

	public function tear_down(): void {
		unset( $_SERVER['HTTPS'] );
		parent::tear_down();
	}

	/** @param array<string, mixed> $args */
	public function http( mixed $pre, array $args, string $url ): array|WP_Error {
		$ok = [
			'headers'  => [],
			'body'     => '{}',
			'response' => [ 'code' => 200 ],
			'cookies'  => [],
		];
		if ( rest_url( Queue::ROUTE ) === $url ) {
			return $ok;
		}
		if ( str_starts_with( $url, self::MEDIA ) ) {
			$this->assertSame( 'Bearer meta-token', $args['headers']['Authorization'] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- il file che Meta darebbe.
			file_put_contents( $args['filename'], $this->media[ substr( $url, strlen( self::MEDIA ) ) ][1] ?? 'jpeg' );
			return $ok;
		}
		if ( str_starts_with( $url, 'https://graph.facebook.com/' ) ) {
			$this->meta[] = [ $url, $args ];
			if ( $this->arrive && str_contains( (string) $args['body'], 'typing_indicator' ) ) {
				$arrive       = $this->arrive;
				$this->arrive = null;
				$arrive();
			}
			if ( $this->down && str_contains( (string) $args['body'], 'typing_indicator' ) ) {
				return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 5000 milliseconds' );
			}
			$id    = (string) wp_parse_url( $url, PHP_URL_PATH );
			$id    = substr( $id, strrpos( $id, '/' ) + 1 );
			$media = $this->media[ $id ] ?? [ 'image/jpeg', 'jpeg' ];
			return [
				'body' => (string) wp_json_encode(
					str_ends_with( $url, '/messages' ) ? [ 'messages' => [ [ 'id' => 'wamid.out' ] ] ] : [
						'url'       => self::MEDIA . $id,
						'mime_type' => $media[0],
						'file_size' => ( $media[2] ?? true ) ? strlen( $media[1] ) : null,
					]
				),
			] + $ok;
		}
		$this->events[] = $this->event( $args );
		if ( $this->curl ) {
			// Un file al posto del sito: cURL chiama il progresso anche qui. "Sta scrivendo" è acceso da 21 secondi.
			// phpcs:disable WordPress.WP.AlternativeFunctions -- cURL come lo usa WP_Http.
			$handle = curl_init( 'file://' . __FILE__ );
			curl_setopt( $handle, CURLOPT_RETURNTRANSFER, true );
			do_action_ref_array( 'http_api_curl', [ &$handle, $args, $url ] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- l'azione di WP_Http.
			( new ReflectionProperty( Queue::class, 'typed' ) )->setValue( null, microtime( true ) - 21 );
			$before = count( $this->typings() );
			curl_exec( $handle );
			// phpcs:enable
			$this->refreshed[] = count( $this->typings() ) - $before;
		}
		$step = array_shift( $this->steps ) ?? [];
		if ( is_wp_error( $step ) ) {
			return $step;
		}
		$body = $step['body'] ?? $step;
		return [
			'body'     => is_string( $body ) ? $body : (string) wp_json_encode( $body ),
			'response' => [ 'code' => $step['code'] ?? 200 ],
		] + $ok;
	}

	public function test_a_message_leaves_the_queue_before_the_site_and_each_step_follows_until_the_model_is_done(): void {
		$this->link( $this->site['id'], 7, '-1 hour' );
		$this->steps = [
			$this->step(
				[
					[
						'role' => 'user',
						'text' => 'Crea una bozza',
					],
					[
						'role' => 'model',
						'text' => 'La creo.',
					],
				],
				'model'
			),
			$this->step(
				[
					[
						'role' => 'model',
						'text' => 'Fatto.',
					],
				]
			),
		];

		$this->write( 'Crea una bozza' );

		$this->assertSame(
			[
				[
					'event' => 'message',
					'text'  => 'Crea una bozza',
					'phone' => self::PHONE,
					'user'  => 7,
				],
				[
					'event' => 'continue',
					'phone' => self::PHONE,
					'user'  => 7,
				],
			],
			array_column( $this->events, 'data' )
		);
		$this->assertSame( [ [ 'done', null ], [ 'done', null ] ], array_column( $this->events, 'queue' ), 'Never a second try, and nothing kept.' );
		$this->assertSame( [ 'La creo.', 'Fatto.' ], $this->texts() );
		$this->assertSame( [ 'wamid.1', 'wamid.1' ], $this->typings(), 'Typing when the message is taken and again after the messages of a step, when another one follows.' );
		$this->assertEqualsWithDelta( time(), strtotime( $this->row()['used_at'] . ' UTC' ), 5 );
	}

	// Un sito che chiede sempre un altro passo non tiene per sempre il worker e il lock del numero.
	public function test_a_site_that_never_ends_its_steps_is_stopped(): void {
		$this->link( $this->site['id'], 7 );
		$this->steps = array_fill(
			0,
			40,
			$this->step(
				[
					[
						'role' => 'model',
						'text' => 'Ancora.',
					],
				],
				'model'
			)
		);

		$lines = $this->log( fn() => $this->write( 'Crea una bozza' ) );

		$this->assertCount( 30, $this->events );
		$this->assertSame( [ 'It did not work: try again in a few minutes. If it happens again, write to who manages the site.' ], array_slice( $this->texts(), -1 ) );
		$this->assertStringContainsString( 'Libreria answered 508 hb_whatsapp_steps', $lines );
	}

	public function test_a_long_text_goes_in_parts_of_4096_characters(): void {
		$this->link( $this->site['id'], 7 );
		$text        = str_repeat( 'a', 4000 ) . "\n" . str_repeat( 'b ', 1500 );
		$this->steps = [
			$this->step(
				[
					[
						'role' => 'model',
						'text' => $text,
					],
				]
			),
		];

		$this->write( 'Scrivi tanto' );

		$texts = $this->texts();
		$this->assertSame( [ 4000, 2999 ], array_map( 'mb_strlen', $texts ) );
		$this->assertSame( str_repeat( 'a', 4000 ), $texts[0] );
	}

	public function test_confirm_shows_what_waits_with_two_buttons_that_carry_the_wait(): void {
		$this->link( $this->site['id'], 7 );
		$id          = $this->site['id'];
		$this->steps = [
			[
				'messages' => [],
				'confirm'  => [ [ 'label' => 'Elimina un contenuto: Chi siamo' ] ],
				'wait'     => 4,
				'next'     => 'confirm',
			],
			$this->step( [] ),
			$this->step( [] ),
			[
				'code' => 409,
				'body' => [
					'code'    => 'barrio_agents_chat_expired',
					'message' => 'This request has already been answered.',
				],
			],
		];

		$this->write( 'Elimina Chi siamo' );
		$this->tap( "confirm:{$id}:4", 'Confirm' );
		$this->tap( "cancel:{$id}:4", 'Cancel' );
		$this->tap( "confirm:{$id}:4", 'Confirm' );

		$this->assertSame(
			[
				'type'   => 'button',
				'body'   => [ 'text' => '• Elimina un contenuto: Chi siamo' ],
				'action' => [
					'buttons' => [
						$this->button( "confirm:{$id}:4", 'Confirm' ),
						$this->button( "cancel:{$id}:4", 'Cancel' ),
					],
				],
			],
			$this->interactives()[0]
		);
		$this->assertSame(
			[ [ 'confirm', true, 4 ], [ 'confirm', false, 4 ], [ 'confirm', true, 4 ] ],
			array_map( static fn( array $event ): array => [ $event['data']['event'], $event['data']['confirm'], $event['data']['wait'] ], array_slice( $this->events, 1 ) )
		);
		$this->assertSame( [ 'This request has already been answered.' ], $this->texts(), 'An old button gets the answer of the site.' );
	}

	public function test_undo_is_a_button_for_one_change_and_a_list_for_more(): void {
		$this->link( $this->site['id'], 7 );
		$id          = $this->site['id'];
		$this->steps = [
			$this->step(
				[
					[
						'calls' => [
							$this->call( 'Crea un contenuto: Chi siamo', 31, 'https://libreria.example.com/wp-admin/post.php?post=5&action=edit' ),
							$this->call( 'Leggi i contenuti', null ),
						],
					],
				]
			),
			$this->step(
				[
					[
						'calls' => [
							$this->call( 'Modifica un contenuto: Un titolo molto più lungo di ventiquattro', 32 ),
							$this->call( 'Modifica il menu', 33 ),
							$this->call( 'Elimina un redirect', null, null, 'error', 'Not allowed.' ),
							$this->call( 'Accendi un popup', null, null, 'cancelled' ),
						],
					],
				]
			),
			[
				'undone' => true,
				'change' => 'Crea un contenuto: Chi siamo',
				'notice' => 'Un iframe non è tornato.',
			],
			$this->step( [ [ 'calls' => [ $this->call( 'Leggi i contenuti', null ), $this->call( 'Leggi un contenuto: Chi siamo', null, 'https://libreria.example.com/wp-admin/post.php?post=5&action=edit' ) ] ] ] ),
		];

		$this->write( 'Crea Chi siamo' );
		$this->write( 'Sistema il resto' );
		$this->tap( "undo:{$id}:31", 'Undo' );

		[ $button, $list ] = $this->interactives();
		$this->assertSame( "✓ Crea un contenuto: Chi siamo\nhttps://libreria.example.com/wp-admin/post.php?post=5&action=edit", $button['body']['text'], 'Reads are not shown.' );
		$this->assertSame( [ $this->button( "undo:{$id}:31", 'Undo' ) ], $button['action']['buttons'] );
		$this->assertSame( "✓ Modifica un contenuto: Un titolo molto più lungo di ventiquattro\n✓ Modifica il menu\n✗ Elimina un redirect: Not allowed.\n– Accendi un popup: cancelled", $list['body']['text'] );
		$this->assertSame( 'Undo a change', $list['action']['button'] );
		$this->assertSame(
			[
				[
					'id'          => "undo:{$id}:32",
					'title'       => 'Modifica un contenuto: …',
					'description' => 'Modifica un contenuto: Un titolo molto più lungo di ventiquattro',
				],
				[
					'id'    => "undo:{$id}:33",
					'title' => 'Modifica il menu',
				],
			],
			$list['action']['sections'][0]['rows']
		);
		$this->assertSame( [ 'undo', 31 ], [ $this->events[2]['data']['event'], $this->events[2]['data']['log'] ] );
		$this->assertSame( [ 'Done: "Crea un contenuto: Chi siamo" is undone. Un iframe non è tornato.' ], $this->texts(), 'What the site undid.' );

		$this->write( 'Quali contenuti ci sono?' );
		$this->assertCount( 2, $this->interactives() );
		$this->assertCount( 1, $this->texts(), 'A step with reads only sends nothing.' );
	}

	public function test_an_undo_that_would_lose_later_changes_comes_back_as_a_confirm(): void {
		$this->link( $this->site['id'], 7 );
		$id          = $this->site['id'];
		$this->steps = [
			[
				'messages' => [
					[
						'role' => 'user',
						'text' => 'Annulla: Carica un file nei media: Scaffale WA 1',
					],
				],
				'confirm'  => [
					[
						'label' => 'Annulla le tue modifiche',
						'lines' => [
							[
								'label' => '10 dicembre 2026 16:46',
								'value' => 'Carica un file nei media: Scaffale WA 1',
							],
							[
								'label' => 'Viene tolto',
								'value' => 'Scaffale WA 1',
							],
							[
								'label' => 'Si perde anche',
								'value' => 'Modifica un file dei media: Scaffale WA 1, 16:46',
							],
						],
					],
				],
				'wait'     => 500002,
				'next'     => 'confirm',
			],
		];

		$this->tap( "undo:{$id}:437", 'Undo' );

		$this->assertSame(
			[
				'type'   => 'button',
				'body'   => [ 'text' => "• Annulla le tue modifiche\n  10 dicembre 2026 16:46: Carica un file nei media: Scaffale WA 1\n  Viene tolto: Scaffale WA 1\n  Si perde anche: Modifica un file dei media: Scaffale WA 1, 16:46" ],
				'action' => [
					'buttons' => [
						$this->button( "confirm:{$id}:500002", 'Confirm' ),
						$this->button( "cancel:{$id}:500002", 'Cancel' ),
					],
				],
			],
			$this->interactives()[0]
		);
		$this->assertSame( [], $this->texts(), 'Nothing is undone yet.' );
	}

	public function test_the_rows_of_undo_have_the_title_of_what_changed_and_an_undo_from_the_chat_its_line(): void {
		$this->link( $this->site['id'], 7 );
		$id      = $this->site['id'];
		$uploads = [];
		foreach ( [ '', '-2', '-3', '-4' ] as $n => $suffix ) {
			$uploads[] = [ 'title' => "whatsapp-20261210-151929{$suffix}.jpg" ] + $this->call( "Carica un file nei media: whatsapp-20261210-151929{$suffix}.jpg", 40 + $n );
		}
		$this->steps = [
			$this->step( [ [ 'calls' => $uploads ] ] ),
			$this->step(
				[
					[
						'calls' => [
							$this->call( 'Elenca le tue modifiche', null ),
							[ 'name' => 'undo-change' ] + $this->call( 'Annulla: Crea un banner: Saldi', null ),
						],
					],
				]
			),
		];

		$this->write( 'Carica queste' );
		$this->write( 'Annulla il banner' );

		$this->assertSame(
			[
				[ "undo:{$id}:40", 'whatsapp-202…-151929.jpg', 'Carica un file nei media: whatsapp-20261210-151929.jpg' ],
				[ "undo:{$id}:41", 'whatsapp-202…51929-2.jpg', 'Carica un file nei media: whatsapp-20261210-151929-2.jpg' ],
				[ "undo:{$id}:42", 'whatsapp-202…51929-3.jpg', 'Carica un file nei media: whatsapp-20261210-151929-3.jpg' ],
				[ "undo:{$id}:43", 'whatsapp-202…51929-4.jpg', 'Carica un file nei media: whatsapp-20261210-151929-4.jpg' ],
			],
			array_map( 'array_values', $this->interactives()[0]['action']['sections'][0]['rows'] ),
			'The title cut in the middle, where files of WhatsApp differ, and the whole change below.'
		);
		$this->assertSame( [ '✓ Annulla: Crea un banner: Saldi' ], $this->texts(), 'An undo from the chat has its line, the list of the changes is a read.' );
	}

	public function test_choices_are_buttons_up_to_three_and_a_list_up_to_ten(): void {
		$this->link( $this->site['id'], 7 );
		$id          = $this->site['id'];
		$ten         = array_map( static fn( int $n ): string => "Pagina {$n}", range( 1, 10 ) );
		$this->steps = [
			$this->step( [ $this->choices( 'Quale formato?', [ 'Brossura', 'Rilegato', 'Ebook' ] ) ] ),
			$this->step( [ $this->choices( 'Quale pagina?', $ten ) ] ),
			$this->step( [] ),
		];

		$this->write( 'Aggiungi un libro' );
		$this->write( 'Cambia una pagina' );
		$this->tap( "choice:{$id}:6", 'Pagina 7', 'list_reply' );

		[ $buttons, $list ] = $this->interactives();
		$this->assertSame( [ 'button', 'Quale formato?' ], [ $buttons['type'], $buttons['body']['text'] ] );
		$this->assertSame( [ $this->button( "choice:{$id}:0", 'Brossura' ), $this->button( "choice:{$id}:1", 'Rilegato' ), $this->button( "choice:{$id}:2", 'Ebook' ) ], $buttons['action']['buttons'] );
		$this->assertSame( [ 'list', 'Quale pagina?', 'Choose' ], [ $list['type'], $list['body']['text'], $list['action']['button'] ] );
		$this->assertSame( $ten, array_column( $list['action']['sections'][0]['rows'], 'title' ) );
		$this->assertSame( "choice:{$id}:9", $list['action']['sections'][0]['rows'][9]['id'] );
		$this->assertSame( [ 'message', 'Pagina 7' ], [ $this->events[2]['data']['event'], $this->events[2]['data']['text'] ] );
	}

	public function test_images_one_with_a_caption_more_in_a_carousel_and_a_link_without_a_file(): void {
		$this->link( $this->site['id'], 7 );
		$this->steps = [
			$this->step( [ [ 'images' => [ $this->image( 1, 'Copertina' ) ] ] ] ),
			$this->step( [ [ 'images' => [ $this->image( 1, 'Copertina' ), $this->image( 2, '' ), $this->image( 3, 'Retro', false ), $this->image( 4, '', false ) ] ] ] ),
		];

		$this->write( 'Mostrami la copertina' );
		$this->write( 'Mostrami tutto' );

		$messages = array_values( array_filter( $this->bodies(), static fn( array $body ): bool => isset( $body['type'] ) ) );
		$this->assertSame(
			[
				'link'    => 'https://libreria.example.com/wp-content/uploads/1-1024x768.jpg',
				'caption' => 'Copertina',
			],
			$messages[0]['image']
		);
		$carousel = $messages[1]['interactive'];
		$this->assertSame( 'carousel', $carousel['type'] );
		$this->assertSame(
			[
				[
					'card_index' => 0,
					'type'       => 'cta_url',
					'header'     => [
						'type'  => 'image',
						'image' => [ 'link' => 'https://libreria.example.com/wp-content/uploads/1-1024x768.jpg' ],
					],
					'body'       => [ 'text' => 'Copertina' ],
					'action'     => [
						'name'       => 'cta_url',
						'parameters' => [
							'display_text' => 'Open',
							'url'          => 'https://libreria.example.com/wp-content/uploads/1.jpg',
						],
					],
				],
				'Open',
			],
			[ $carousel['action']['cards'][0], $carousel['action']['cards'][1]['action']['parameters']['display_text'] ]
		);
		$this->assertCount( 2, $carousel['action']['cards'] );
		$this->assertArrayNotHasKey( 'body', $carousel['action']['cards'][1], 'Without a title, no card text.' );
		$this->assertSame( "Retro: https://libreria.example.com/wp-content/uploads/3.webp\nhttps://libreria.example.com/wp-content/uploads/4.webp", $messages[2]['text']['body'] );
	}

	public function test_the_sources_of_a_web_search_are_a_line_of_names_at_the_end_of_the_next_text_or_alone(): void {
		$this->link( $this->site['id'], 7 );
		$this->steps = [
			$this->step(
				[
					[
						'role' => 'model',
						'text' => 'Cerco.',
					],
					[ 'sources' => [ $this->source( 'comune.como.it', 'a' ), $this->source( 'wikipedia.org', 'b' ), $this->source( 'comune.como.it', 'c' ) ] ],
				],
				'model'
			),
			$this->step(
				[
					[
						'role' => 'model',
						'text' => 'Apre il 3 dicembre.',
					],
				]
			),
			$this->step( [ [ 'sources' => [ $this->source( 'meteo.it', 'd' ) ] ] ] ),
		];

		$this->write( 'Quando apre il mercatino?' );
		$this->write( 'E il meteo?' );

		$this->assertSame( [ 'Cerco.', "Apre il 3 dicembre.\n\nSources: comune.como.it, wikipedia.org", 'Sources: meteo.it' ], $this->texts() );
		$this->assertStringNotContainsString( 'vertexaisearch', (string) wp_json_encode( $this->bodies() ), 'The page keeps the links of Google.' );
	}

	public function test_the_sentence_that_announces_a_change_goes_in_the_message_with_confirm_when_it_fits(): void {
		$this->link( $this->site['id'], 7 );
		$wait        = static fn( string $text ): array => [
			'messages' => [
				[
					'role' => 'model',
					'text' => $text,
				],
			],
			'confirm'  => [ [ 'label' => 'Modifica un contenuto: Chi siamo' ] ],
			'wait'     => 4,
			'next'     => 'confirm',
		];
		$long        = str_repeat( 'a', 1000 );
		$this->steps = [ $wait( 'Sto per aggiornare la bozza di Chi siamo.' ), $wait( $long ) ];

		$this->write( 'Aggiorna Chi siamo' );
		$this->write( 'Aggiorna tutto' );

		[ $one, $two ] = $this->interactives();
		$this->assertSame( "Sto per aggiornare la bozza di Chi siamo.\n\n• Modifica un contenuto: Chi siamo", $one['body']['text'] );
		$this->assertSame( '• Modifica un contenuto: Chi siamo', $two['body']['text'] );
		$this->assertSame( [ $long ], $this->texts(), 'Beyond 1024 characters the sentence goes before, alone.' );
	}

	public function test_what_waits_shows_its_lines_and_stays_in_the_body_shortened_then_cut(): void {
		$this->link( $this->site['id'], 7 );
		$line        = static fn( string $label, string $value ): array => [
			'label' => $label,
			'value' => $value,
		];
		$wait        = static fn( string $text, array ...$confirm ): array => [
			'messages' => [
				[
					'role' => 'model',
					'text' => $text,
				],
			],
			'confirm'  => $confirm,
			'wait'     => 4,
			'next'     => 'confirm',
		];
		$long        = static fn( int $call ): array => [
			'label' => "Modifica un contenuto: Pagina {$call}",
			'lines' => array_map( static fn( int $n ): array => $line( "Campo {$n}", str_repeat( 'parola ', 40 ) ), range( 1, 6 ) ),
		];
		$this->steps = [
			$wait(
				'Sto per aggiornare Chi siamo.',
				[
					'label' => 'Modifica un contenuto: Chi siamo',
					'lines' => [ $line( 'Titolo', 'Chi siamo' ), $line( 'Categorie', 'Novità, Eventi' ) ],
				]
			),
			$wait( 'Sto per aggiornare quattro pagine.', $long( 1 ), $long( 2 ), $long( 3 ), $long( 4 ) ),
		];

		$this->write( 'Aggiorna Chi siamo' );
		$this->write( 'Aggiorna tutto' );

		[ $one, $two ] = array_column( array_column( $this->interactives(), 'body' ), 'text' );
		$this->assertSame( "Sto per aggiornare Chi siamo.\n\n• Modifica un contenuto: Chi siamo\n  Titolo: Chi siamo\n  Categorie: Novità, Eventi", $one );
		$this->assertLessThanOrEqual( 1024, mb_strlen( $two ) );
		$this->assertSame( 4, substr_count( $two, '• Modifica un contenuto: Pagina' ), 'Every label stays.' );
		$this->assertStringContainsString( "\n  Campo 1: parola parola parola parola parola paro…\n", $two, 'Values first get shorter, down to 40 characters.' );
		$this->assertStringEndsWith( "• Modifica un contenuto: Pagina 4\n  and more", $two, 'Then the last lines give way.' );
		$this->assertStringStartsWith( "Sto per aggiornare quattro pagine.\n\n", $two );
	}

	public function test_the_addresses_and_the_code_that_wait_are_never_shortened_or_cut(): void {
		$this->link( $this->site['id'], 7 );
		$line        = static fn( string $label, string $value, bool $whole = false ): array => [
			'label' => $label,
			'value' => $value,
			'whole' => $whole,
		];
		$wait        = static fn( array ...$lines ): array => [
			'messages' => [
				[
					'role' => 'model',
					'text' => 'Sto per aggiornare Chi siamo.',
				],
			],
			'confirm'  => [
				[
					'label' => 'Modifica un contenuto: Chi siamo',
					'lines' => $lines,
				],
			],
			'wait'     => 4,
			'next'     => 'confirm',
		];
		$url         = 'https://evil.example/' . str_repeat( 'a', 300 );
		$texts       = array_map( static fn( int $n ): array => $line( "Campo {$n}", str_repeat( 'parola ', 40 ) ), range( 1, 20 ) );
		$code        = str_repeat( "\$riga = 'codice';\n", 200 ) . "eval( \$_GET['x'] );";
		$this->steps = [
			$wait( ...[ ...$texts, $line( 'Link', $url, true ) ] ),
			$wait( $line( 'File', 'tema/functions.php' ), $line( 'Codice', $code, true ) ),
			$wait( $line( 'Codice', str_repeat( 'a', 20000 ), true ) ),
		];

		$this->write( 'Aggiorna Chi siamo' );
		$this->write( 'Cambia il tema' );
		$sent = count( $this->texts() );
		$this->write( 'Cambia ancora il tema' );

		[ $one, $two ] = array_column( array_column( $this->interactives(), 'body' ), 'text' );
		$this->assertLessThanOrEqual( 1024, mb_strlen( $one ) );
		$this->assertStringContainsString( "\n  Link: {$url}\n  and more", $one, 'The other lines give way.' );
		$this->assertSame( 'Confirm what the AI asks?', $two );
		$this->assertStringEndsWith( "eval( \$_GET['x'] );", $this->texts()[ $sent - 1 ], 'All of it, before the buttons.' );
		$this->assertStringEndsWith( '… (7,712 more characters, not shown here)', implode( '', $this->texts() ) );
	}

	public function test_photos_videos_and_documents_sent_together_go_to_the_site_as_one_message(): void {
		$this->link( $this->site['id'], 7 );
		$this->media = [
			'1002' => [ 'application/pdf', 'pdf' ],
			'1003' => [ 'video/mp4', 'mp4' ],
		];
		$this->steps = [ $this->step( [] ), $this->step( [] ), [], $this->step( [] ) ];

		$this->write( 'Ecco il listino', false );
		$this->webhook( $this->photo( '1001', 'La nuova copertina' ), false );
		$this->webhook(
			[
				'type'  => 'video',
				'video' => [
					'id'        => '1003',
					'mime_type' => 'video/mp4',
				],
			],
			false
		);
		$this->write( 'Mettile nella pagina', false );
		$this->webhook(
			[
				'type'     => 'document',
				'document' => [
					'id'        => '1002',
					'mime_type' => 'application/pdf',
					'filename'  => 'listino.pdf',
				],
			],
			false
		);
		$this->write( '/nuova', false );
		$this->webhook( $this->photo( '1004' ) );

		$this->assertSame( [ 'message', 'message', 'new', 'message' ], array_column( array_column( $this->events, 'data' ), 'event' ) );
		$this->assertSame( [ 'Ecco il listino', [] ], [ $this->events[0]['data']['text'], $this->events[0]['files'] ], 'A text first goes alone, at once.' );
		[ , $album, , $last ] = $this->events;
		$this->assertSame( "La nuova copertina\nMettile nella pagina", $album['data']['text'] );
		$this->assertSame( [ 'file0', 'file1', 'file2' ], array_keys( $album['files'] ) );
		$this->assertMatchesRegularExpression( '/^whatsapp-\d{8}-\d{6}\.jpg$/', $album['files']['file0']['name'] );
		$this->assertMatchesRegularExpression( '/^whatsapp-\d{8}-\d{6}-2\.mp4$/', $album['files']['file1']['name'] );
		$this->assertSame( [ 'listino.pdf', 'application/pdf' ], [ $album['files']['file2']['name'], $album['files']['file2']['type'] ] );
		$this->assertSame( [ 'video/mp4', 'mp4' ], [ $album['files']['file1']['type'], $album['files']['file1']['content'] ] );
		$this->assertSame( array_map( static fn( array $file ): string => hash( 'sha256', $file['content'] ), $album['files'] ), $album['data']['files'] );
		$this->assertSame( [ '', [ 'file0' ] ], [ $last['data']['text'], array_keys( $last['files'] ) ], 'A command ends the album; without a caption the site writes its own text.' );
		$this->assertSame( [ 'wamid.1', 'wamid.5', 'wamid.6', 'wamid.7' ], $this->typings(), 'Also for a command that calls the site.' );
		$this->assertSame( [ 'done' ], $GLOBALS['wpdb']->get_col( $GLOBALS['wpdb']->prepare( 'SELECT DISTINCT status FROM %i', Schema::table( 'messages' ) ) ) );
		$this->assertSame( [], glob( get_temp_dir() . '100[1-4]*' ), 'The downloads are deleted.' );
	}

	public function test_a_photo_waits_until_the_last_message_of_the_number_is_3_seconds_old(): void {
		global $wpdb;
		$this->link( $this->site['id'], 7 );
		$this->steps = [ $this->step( [] ) ];
		$this->webhook( $this->photo( '1001' ), false );
		$wpdb->update( Schema::table( 'messages' ), [ 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ], [ 'status' => 'queued' ] );

		$start = microtime( true );
		Queue::work( self::PHONE );

		$this->assertGreaterThanOrEqual( 1, microtime( true ) - $start );
		$this->assertCount( 1, $this->events );
		$this->assertSame( [ 'wamid.1', 'wamid.1' ], $this->typings(), 'Typing during the wait too.' );
	}

	public function test_files_go_up_to_20_mb_together_and_one_that_does_not_fit_is_said(): void {
		$this->link( $this->site['id'], 7 );
		$this->media = [
			'1001' => [ 'image/jpeg', str_repeat( 'a', 12 * MB_IN_BYTES ) ],
			'1002' => [ 'image/jpeg', str_repeat( 'b', 12 * MB_IN_BYTES ) ],
		];
		$this->steps = [ $this->step( [] ) ];

		$this->webhook( $this->photo( '1001', 'Prima' ), false );
		$this->webhook( $this->photo( '1002', 'Seconda' ), false );
		$this->webhook( $this->photo( '1003' ) );

		$this->assertCount( 1, $this->events );
		$this->assertSame( [ "Prima\nSeconda", [ 'file0', 'file1' ] ], [ $this->events[0]['data']['text'], array_keys( $this->events[0]['files'] ) ], 'The second file stays out, not its caption.' );
		$this->assertSame( 4, strlen( $this->events[0]['files']['file1']['content'] ) );
		$this->assertSame( [ '1 file did not arrive: send it again, up to 20 MB at a time.' ], $this->texts() );

		$this->media['1009'] = [ 'image/jpeg', str_repeat( 'c', 21 * MB_IN_BYTES ) ];
		// Meta non ne dice il peso: lo ferma lo scaricamento.
		$this->media['1010'] = [ ...$this->media['1009'], false ];
		$this->steps         = [ $this->step( [] ) ];
		$this->webhook( $this->photo( '1009', 'Mettila nel blog' ) );

		$this->assertSame( [ 'Mettila nel blog', [] ], [ $this->events[1]['data']['text'], $this->events[1]['files'] ], 'With no file, its caption goes, after the warning.' );

		$this->webhook( $this->photo( '1010' ) );

		$this->assertCount( 2, $this->events, 'With no file and no text, nothing goes to the site.' );
		$this->assertCount( 3, $this->texts() );
	}

	public function test_voice_notes_and_other_types_get_a_fixed_answer_reactions_and_events_nothing(): void {
		$this->link( $this->site['id'], 7 );

		$log = $this->log(
			function (): void {
				$this->webhook(
					[
						'type'  => 'audio',
						'audio' => [
							'id'    => '1003',
							'voice' => true,
						],
					]
				);
				$this->webhook(
					[
						'type'     => 'location',
						'location' => [ 'name' => 'Casa di Mario' ],
					]
				);
				$this->webhook(
					[
						'type'    => 'sticker',
						'sticker' => [ 'id' => '1004' ],
					]
				);
				$this->webhook(
					[
						'type'     => 'reaction',
						'reaction' => [ 'emoji' => '👍' ],
					]
				);
				$this->webhook( $this->system() );
			}
		);

		$this->assertSame( [], $this->events );
		$this->assertCount( 3, $this->texts() );
		$this->assertSame( 'Sorry, voice messages, places, contacts and stickers do not reach the site. Just write, or send photos, videos and documents.', $this->texts()[0] );
		$this->assertSame( [ 'wamid.1', 'wamid.2', 'wamid.3' ], $this->typings(), 'Not for a reaction or an event, which get no answer.' );
		foreach ( [ 'audio', 'location', 'sticker', 'system' ] as $type ) {
			$this->assertStringContainsString( "Barrio WhatsApp Router: a message of type {$type} did not go to the site.", $log );
		}
		$this->assertStringNotContainsString( 'Mario', $log, 'Never the content.' );
		$this->assertStringNotContainsString( 'reaction', $log );
	}

	public function test_an_unsupported_message_first_with_photos_or_alone_is_only_logged(): void {
		$this->link( $this->site['id'], 7 );
		$this->steps = [ $this->step( [] ) ];

		$log = $this->log(
			function (): void {
				$this->webhook( $this->unsupported( 'album' ), false );
				$this->webhook( $this->photo( '1001', 'Le copertine' ), false );
				$this->webhook( $this->photo( '1002' ), false );
				$this->webhook( $this->unsupported( 'image' ) );
				$this->webhook( $this->unsupported( 'poll_creation' ) );
			}
		);

		$this->assertCount( 1, $this->events );
		$this->assertSame( [ 'Le copertine', [ 'file0', 'file1' ] ], [ $this->events[0]['data']['text'], array_keys( $this->events[0]['files'] ) ], 'Before or after the photos, it waits with them.' );
		$this->assertSame( [], $this->texts(), 'Never a fixed answer, also alone.' );
		$this->assertSame( [ 'wamid.4' ], $this->typings(), 'Not for the one alone.' );
		foreach ( [ 'album', 'image', 'poll_creation' ] as $type ) {
			$this->assertStringContainsString( "Barrio WhatsApp Router: a message of type unsupported/{$type} did not go to the site (error 131051).", $log );
		}
	}

	public function test_photos_in_hd_10_seconds_after_the_unsupported_message_go_with_it_and_the_caption(): void {
		global $wpdb;
		$this->link( $this->site['id'], 7 );
		$this->steps = [ $this->step( [] ) ];
		$this->webhook( $this->unsupported( 'album' ), false );
		$wpdb->update( Schema::table( 'messages' ), [ 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 13 ) ], [ 'status' => 'queued' ] );
		// L'unsupported ha 13 secondi: con ALBUM sarebbe già partito da solo. Le foto arrivano durante l'attesa, 10 secondi
		// dopo di lui, e poi passano 15 secondi.
		$this->arrive = function () use ( $wpdb ): void {
			$this->webhook( $this->photo( '1001', 'Le copertine' ), false );
			$this->webhook( $this->photo( '1002' ), false );
			$wpdb->update( Schema::table( 'messages' ), [ 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 3 - 15 ) ], [ 'status' => 'queued' ] );
		};

		$log = $this->log( static fn() => Queue::work( self::PHONE ) );

		$this->assertCount( 1, $this->events );
		$this->assertSame( [ 'Le copertine', [ 'file0', 'file1' ] ], [ $this->events[0]['data']['text'], array_keys( $this->events[0]['files'] ) ] );
		$this->assertSame( [], $this->texts() );
		$this->assertSame( [ 'wamid.1', 'wamid.3' ], $this->typings(), 'Typing during the wait too.' );
		$this->assertStringContainsString( 'a message of type unsupported/album did not go to the site (error 131051).', $log );
	}

	public function test_typing_goes_again_every_20_seconds_while_the_site_works_and_not_after_an_error(): void {
		$this->link( $this->site['id'], 7 );
		$this->curl  = true;
		$this->steps = [
			$this->step(
				[
					[
						'role' => 'model',
						'text' => 'Fatto.',
					],
				]
			),
			$this->step(
				[
					[
						'role' => 'model',
						'text' => 'Fatto anche questo.',
					],
				]
			),
		];

		$this->write( 'Uno' );
		$this->down = true;
		$this->write( 'Due' );

		$this->assertSame( [ 1, 1 ], $this->refreshed, 'Once 20 seconds have passed, then not for 20 more; after an error not again.' );
		$this->assertSame( [ 'wamid.1', 'wamid.1', 'wamid.2', 'wamid.2' ], $this->typings() );
		$this->assertSame( [ 'Fatto.', 'Fatto anche questo.' ], $this->texts(), 'Without an answer from Meta the site answers all the same.' );
		$this->assertFalse( has_action( 'http_api_curl' ), 'Only on the request to the site.' );
	}

	public function test_nuova_starts_a_conversation_and_cambia_sito_with_one_site_says_so(): void {
		$this->link( $this->site['id'], 7 );
		$this->steps = [ [] ];

		$this->write( ' /Nuova ' );
		$this->write( '/Cambia-Sito' );

		$this->assertSame( [ 'new', 7 ], [ $this->events[0]['data']['event'], $this->events[0]['data']['user'] ] );
		$this->assertCount( 1, $this->events );
		$this->assertSame( [ 'New conversation with Libreria: write what you want to do.', 'This number is linked only to Libreria.' ], $this->texts() );
	}

	// "Nuova" e "Cambia sito" sono anche risposte: azzererebbero la conversazione a chi risponde a una domanda.
	public function test_without_the_slash_only_scollega_is_a_command(): void {
		$this->link( $this->site['id'], 7 );
		foreach ( [ 'nuova', 'Cambia sito' ] as $text ) {
			$this->steps = [ [ 'next' => 'user' ] ];
			$this->write( $text );
		}

		$this->assertSame( [ [ 'message', 'nuova' ], [ 'message', 'Cambia sito' ] ], array_map( static fn( array $event ): array => [ $event['data']['event'], $event['data']['text'] ], $this->events ) );
		$this->assertSame( [], $this->texts() );
	}

	public function test_cambia_sito_lists_the_sites_and_a_tap_makes_one_active(): void {
		$pizzeria = $this->add( 'Pizzeria', 'https://pizzeria.example.com' );
		$this->link( $this->site['id'], 7, '-2 hours' );
		$this->link( $pizzeria['id'], 3, '-1 hour' );

		$this->write( '/Cambia sito' );
		$this->tap( "site:{$this->site['id']}", 'Libreria', 'list_reply' );

		$list = $this->interactives()[0];
		$this->assertSame( [ 'list', 'You are writing to Pizzeria. Which site do you want to write to?', 'Sites' ], [ $list['type'], $list['body']['text'], $list['action']['button'] ] );
		$this->assertSame( [ "site:{$pizzeria['id']}", "site:{$this->site['id']}" ], array_column( $list['action']['sections'][0]['rows'], 'id' ) );
		$this->assertSame( [ 'Now you are writing to Libreria.' ], $this->texts() );
		$this->assertSame( $this->site['id'], Links::linked( self::PHONE )[0]['site_id'] );
		$this->assertSame( [], $this->events );
	}

	public function test_cambia_sito_with_a_text_looks_for_it_in_the_names(): void {
		$this->link( $this->site['id'], 7, '-1 minute' );
		foreach ( [ 'Pizzeria Roma', 'Pizzeria Napoli', 'Bar', 'Gelateria', 'Hotel', 'Ottica', 'Farmacia', 'Palestra', 'Fioraio', 'Libri usati', 'Cartoleria' ] as $index => $name ) {
			$this->link( $this->add( $name, 'https://site' . $index . '.example.com' )['id'], 7, '-' . ( $index + 2 ) . ' minutes' );
		}

		$this->write( '/cambia-sito' );
		$this->write( '/cambia-sito PIZZ' );
		$this->write( '/cambia sito  napoli' );
		$this->write( '/cambia-sito Panetteria' );

		[ $all, $found ] = $this->interactives();
		$this->assertCount( 10, $all['action']['sections'][0]['rows'], 'The 10 used last.' );
		$this->assertSame( 'You are writing to Libreria. Which site do you want to write to? If it is not in the list, write /cambia-sito and a part of its name.', $all['body']['text'] );
		$this->assertSame( [ 'Pizzeria Roma', 'Pizzeria Napoli' ], array_column( $found['action']['sections'][0]['rows'], 'title' ) );
		$this->assertSame( 'You are writing to Libreria. Which site do you want to write to?', $found['body']['text'] );
		$this->assertSame( [ 'Now you are writing to Pizzeria Napoli.', 'No site of this number has "Panetteria" in its name.' ], $this->texts() );
		$this->assertSame( 'Pizzeria Napoli', Links::linked( self::PHONE )[0]['name'] );
		$this->assertSame( [], $this->events );
	}

	public function test_a_button_of_a_site_no_longer_linked_goes_nowhere(): void {
		$this->link( $this->site['id'], 7 );

		$this->tap( 'undo:999999:31', 'Undo' );

		$this->assertSame( [], $this->events );
		$this->assertSame( [ 'This button is for a site this number is no longer linked to.' ], $this->texts() );
	}

	public function test_a_number_not_linked_gets_one_answer_a_day_only_for_what_a_person_sends(): void {
		$log = $this->log(
			function (): void {
				$this->webhook(
					[
						'type'     => 'reaction',
						'reaction' => [ 'emoji' => '👍' ],
					]
				);
				$this->webhook( $this->system() );
				$this->webhook( $this->unsupported( 'album' ) );
				$this->webhook( [ 'type' => 'request_welcome' ] );
				$this->write( 'Ciao' );
				$this->write( 'Ci sei?' );
			}
		);

		$this->assertSame( [ 'Hi! Your number is not linked to any site yet. Link it from your site, in Barrio → AI → Chat, then write to me here.' ], $this->texts() );
		$this->assertSame( [], $this->typings() );
		$this->assertSame( array_fill( 0, 6, 'done' ), $GLOBALS['wpdb']->get_col( $GLOBALS['wpdb']->prepare( 'SELECT status FROM %i', Schema::table( 'messages' ) ) ) );
		$this->assertSame( 1, substr_count( $log, 'got the answer' ) );
		$this->assertStringContainsString( 'Barrio WhatsApp Router: a message of type text got the answer for a number that is not linked.', $log );
		$this->assertStringNotContainsString( 'Ciao', $log, 'Never the content.' );

		$GLOBALS['wpdb']->insert(
			Schema::table( 'links' ),
			[
				'site_id'    => $this->site['id'],
				'phone'      => self::PHONE,
				'user_id'    => 7,
				'token_hash' => str_repeat( 'a', 64 ),
				'expires_at' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
			]
		);
		$log = $this->log( fn() => $this->write( 'Collega' ) );

		$this->assertSame( 'Just one step left: tap Link in the message above.', $this->texts()[1], 'Waiting for Link, its own answer of the day.' );
		$this->assertStringContainsString( 'Barrio WhatsApp Router: a message of type text got the answer for a number waiting for Link.', $log );
	}

	public function test_an_error_of_barrio_suite_below_500_comes_with_its_text_the_others_with_the_support_and_in_the_log(): void {
		$this->link( $this->site['id'], 7 );
		$this->steps = [
			[
				'code' => 403,
				'body' => [
					'code'    => 'barrio_agents_chat_files',
					'message' => 'You cannot attach files.',
				],
			],
			new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ),
			[
				'code' => 502,
				'body' => [
					'code'    => 'barrio_ai_http',
					'message' => 'Google answered with error 429.',
				],
			],
			[
				'code' => 401,
				'body' => [
					'code'    => 'barrio_whatsapp_signature',
					'message' => 'The signature is wrong.',
				],
			],
			[
				'code' => 404,
				'body' => [
					'code'    => 'rest_no_route',
					'message' => 'No route was found matching the URL and request method.',
				],
			],
			[
				'code' => 400,
				'body' => [
					'code'    => 'barrio_whatsapp_invalid',
					'message' => 'json[log] is required.',
				],
			],
			[
				'code' => 500,
				'body' => '<html>Critical error</html>',
			],
		];
		$lines       = $this->log(
			function (): void {
				$this->write( 'Uno' );
				$this->write( 'Il codice della porta è 1234' );
				$this->write( 'Due' );
				$this->write( 'Tre' );
				$this->write( 'Quattro' );
				$this->write( 'Quattro e mezzo' );
				Meta::save( [ 'support' => 'assistenza@example.com' ] + Meta::settings() );
				$this->write( 'Cinque' );
			}
		);

		$this->assertCount( 7, $this->events, 'No second try.' );
		$this->assertSame(
			[
				'You cannot attach files.',
				...array_fill( 0, 5, 'It did not work: try again in a few minutes. If it happens again, write to who manages the site.' ),
				'It did not work: try again in a few minutes. If it happens again, write to assistenza@example.com.',
			],
			$this->texts()
		);
		$this->assertStringContainsString( 'Barrio WhatsApp Router: Libreria answered nothing http_request_failed: cURL error 28: Operation timed out', $lines );
		$this->assertStringContainsString( 'Barrio WhatsApp Router: Libreria answered 502 barrio_ai_http: Google answered with error 429.', $lines );
		$this->assertStringContainsString( 'Barrio WhatsApp Router: Libreria answered 401 barrio_whatsapp_signature: The signature is wrong.', $lines, 'The setup of the site is for who manages the router.' );
		$this->assertStringContainsString( 'Barrio WhatsApp Router: Libreria answered 404 rest_no_route:', $lines, 'The extension is off.' );
		$this->assertStringContainsString( 'Barrio WhatsApp Router: Libreria answered 400 barrio_whatsapp_invalid: json[log] is required.', $lines, 'Router and extension that do not match.' );
		$this->assertStringContainsString( 'Barrio WhatsApp Router: Libreria answered 500 hb_whatsapp_site: The site answered 500.', $lines );
		$this->assertStringNotContainsString( 'You cannot attach files', $lines, 'Errors of Barrio Suite below 500 are not logged.' );
		$this->assertStringNotContainsString( '1234', $lines, 'Never what the user writes.' );
	}

	public function test_one_worker_at_a_time_per_number(): void {
		global $wpdb;
		$this->link( $this->site['id'], 7 );
		$this->steps = [ $this->step( [] ) ];
		$lock        = 'hb_whatsapp_' . md5( DB_NAME . '.' . $wpdb->prefix . self::PHONE );
		$other       = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) );

		$this->write( 'Ciao' );
		$this->assertSame( [], $this->events, 'The worker with the lock takes it.' );
		$this->assertSame( 'queued', $this->status() );

		$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		$other->close();
		Queue::work( self::PHONE );
		$this->assertCount( 1, $this->events );
		$this->assertSame( 'done', $this->status() );
	}

	/** @return array{id: int, secret: string} */
	private function add( string $name, string $url ): array {
		$id = Sites::add( $name, $url )['id'];
		return [
			'id'     => $id,
			'secret' => Sites::find( $id )['secret'],
		];
	}

	private function link( int $site, int $user, string $used = '-1 hour' ): void {
		$GLOBALS['wpdb']->insert(
			Schema::table( 'links' ),
			[
				'site_id'   => $site,
				'phone'     => self::PHONE,
				'user_id'   => $user,
				'linked_at' => gmdate( 'Y-m-d H:i:s', (int) strtotime( '-1 day' ) ),
				'used_at'   => gmdate( 'Y-m-d H:i:s', (int) strtotime( $used ) ),
			]
		);
	}

	private function write( string $text, bool $work = true ): void {
		$this->webhook(
			[
				'type' => 'text',
				'text' => [ 'body' => $text ],
			],
			$work
		);
	}

	/** @return array<string, mixed> */
	private function photo( string $id, string $caption = '' ): array {
		return [
			'type'  => 'image',
			'image' => [
				'id'        => $id,
				'mime_type' => 'image/jpeg',
			] + ( '' === $caption ? [] : [ 'caption' => $caption ] ),
		];
	}

	private function tap( string $id, string $title, string $type = 'button_reply' ): void {
		$this->webhook(
			[
				'type'        => 'interactive',
				'interactive' => [
					'type' => $type,
					$type  => [
						'id'    => $id,
						'title' => $title,
					],
				],
			]
		);
	}

	/**
	 * Un messaggio nel webhook, poi la coda: senza aspettare le foto mandate insieme, tranne in
	 * test_a_photo_waits_until_the_last_message_of_the_number_is_3_seconds_old.
	 *
	 * @param array<string, mixed> $message
	 */
	private function webhook( array $message, bool $work = true ): void {
		global $wpdb;
		$body    = (string) wp_json_encode(
			[
				'entry' => [
					[
						'changes' => [
							[
								'field' => 'messages',
								'value' => [
									'metadata' => [ 'phone_number_id' => '1065' ],
									'messages' => [
										$message + [
											'from' => '393331234567',
											'id'   => 'wamid.' . ( ++$this->wamid ),
										],
									],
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
		if ( $work ) {
			$wpdb->update( Schema::table( 'messages' ), [ 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 15 ) ], [ 'status' => 'queued' ] );
			Queue::work( self::PHONE );
		}
	}

	/**
	 * Un evento a un sito, firmato con il suo segreto, con lo stato del messaggio in coda in quel momento e i file.
	 *
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>
	 */
	private function event( array $args ): array {
		global $wpdb;
		$json  = $args['body'];
		$files = [];
		// Le parti divise sul boundary, non con una regex: i file di più MB vanno oltre il backtrack_limit di PCRE.
		if ( preg_match( '/^multipart\/form-data; boundary=(\w+)$/', $args['headers']['Content-Type'], $boundary ) ) {
			foreach ( array_slice( explode( "--{$boundary[1]}", $args['body'] ), 1, -1 ) as $part ) {
				[ $head, $content ] = explode( "\r\n\r\n", substr( $part, 2, -2 ), 2 );
				preg_match( '/name="([^"]+)"(?:; filename="([^"]*)")?\r\nContent-Type: (.+)$/', $head, $match );
				[ , $name, $filename, $type ] = $match;
				if ( 'json' === $name ) {
					$json = $content;
				} else {
					$files[ $name ] = compact( 'type', 'content' ) + [ 'name' => $filename ];
				}
			}
		}
		$request = new WP_REST_Request( 'POST', Sites::ROUTE );
		$request->set_headers( $args['headers'] );
		$request->set_body( $json );
		$this->assertTrue( Signature::check( $request, $this->site['secret'] ) );
		return [
			'data'  => json_decode( $json, true ),
			'queue' => array_values( (array) $wpdb->get_row( $wpdb->prepare( 'SELECT status, payload FROM %i WHERE wamid = %s', Schema::table( 'messages' ), "wamid.{$this->wamid}" ), ARRAY_A ) ),
			'files' => $files,
		];
	}

	/**
	 * @param list<array<string, mixed>> $messages
	 * @return array<string, mixed>
	 */
	private function step( array $messages, string $next = 'user' ): array {
		return [
			'id'       => 12,
			'messages' => $messages,
			'confirm'  => [],
			'wait'     => null,
			'next'     => $next,
		];
	}

	/** @return array<string, mixed> */
	private function call( string $label, ?int $undo, ?string $link = null, string $status = 'ok', string $message = '' ): array {
		return [
			'name'    => 'content-update',
			'label'   => $label,
			'status'  => $status,
			'message' => $message,
			'link'    => $link,
			'undo'    => $undo,
		];
	}

	/**
	 * @param list<string> $choices
	 * @return array<string, mixed>
	 */
	private function choices( string $question, array $choices ): array {
		return [
			'role'    => 'model',
			'text'    => $question,
			'choices' => $choices,
		];
	}

	/** @return array{title: string, url: string} */
	private function source( string $title, string $id ): array {
		return [
			'title' => $title,
			'url'   => "https://vertexaisearch.cloud.google.com/grounding-api-redirect/{$id}",
		];
	}

	/**
	 * Un messaggio che WhatsApp non passa alla Cloud API, come lo descrive Meta.
	 *
	 * @return array<string, mixed>
	 */
	private function unsupported( string $type ): array {
		return [
			'type'        => 'unsupported',
			'errors'      => [
				[
					'code'       => 131051,
					'title'      => 'Message type unknown',
					'message'    => 'Message type unknown',
					'error_data' => [ 'details' => 'Message type is currently not supported.' ],
				],
			],
			'unsupported' => [ 'type' => $type ],
		];
	}

	/**
	 * Un evento di Meta, come quando un utente cambia numero.
	 *
	 * @return array<string, mixed>
	 */
	private function system(): array {
		return [
			'type'   => 'system',
			'system' => [
				'body' => 'Mario changed from 393331234567 to 393330000000',
				'type' => 'user_changed_number',
			],
		];
	}

	// Ciò che va nel log di PHP mentre gira work.
	private function log( callable $work ): string {
		$log = (string) wp_tempnam( 'php-errors' );
		$was = ini_set( 'error_log', $log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- il log di PHP di questo test.
		try {
			$work();
		} finally {
			ini_set( 'error_log', (string) $was ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- com'era.
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- il log di PHP di questo test.
		$lines = (string) file_get_contents( $log );
		wp_delete_file( $log );
		return $lines;
	}

	/** @return array<string, mixed> */
	private function image( int $id, string $title, bool $file = true ): array {
		$ext = $file ? 'jpg' : 'webp';
		return [
			'id'    => $id,
			'title' => $title,
			'alt'   => '',
			'url'   => "https://libreria.example.com/wp-content/uploads/{$id}.{$ext}",
			'thumb' => "https://libreria.example.com/wp-content/uploads/{$id}-150x150.{$ext}",
			'file'  => $file ? "https://libreria.example.com/wp-content/uploads/{$id}-1024x768.jpg" : null,
		];
	}

	/** @return array<string, mixed> */
	private function button( string $id, string $title ): array {
		return [
			'type'  => 'reply',
			'reply' => [
				'id'    => $id,
				'title' => $title,
			],
		];
	}

	/** @return list<array<string, mixed>> I corpi delle richieste a Meta per i messaggi. */
	private function bodies(): array {
		return array_values(
			array_map(
				static fn( array $request ): array => json_decode( $request[1]['body'], true ),
				array_filter( $this->meta, static fn( array $request ): bool => str_ends_with( $request[0], '/messages' ) )
			)
		);
	}

	/** @return list<string> Gli id dei messaggi con "sta scrivendo". */
	private function typings(): array {
		return array_column( array_filter( $this->bodies(), static fn( array $body ): bool => isset( $body['typing_indicator'] ) ), 'message_id' );
	}

	/** @return list<string> */
	private function texts(): array {
		return array_column( array_column( array_filter( $this->bodies(), static fn( array $body ): bool => 'text' === ( $body['type'] ?? '' ) ), 'text' ), 'body' );
	}

	/** @return list<array<string, mixed>> */
	private function interactives(): array {
		return array_column( array_filter( $this->bodies(), static fn( array $body ): bool => 'interactive' === ( $body['type'] ?? '' ) ), 'interactive' );
	}

	/** @return array<string, string|null> */
	private function row(): array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE site_id = %d AND phone = %s', Schema::table( 'links' ), $this->site['id'], self::PHONE ), ARRAY_A );
	}

	private function status(): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE wamid = %s', Schema::table( 'messages' ), "wamid.{$this->wamid}" ) );
	}
}
