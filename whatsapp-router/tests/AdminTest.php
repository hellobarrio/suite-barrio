<?php

namespace BarrioWhatsappRouter\Tests;

use BarrioWhatsappRouter\Admin;
use BarrioWhatsappRouter\Meta;
use BarrioWhatsappRouter\Schema;
use BarrioWhatsappRouter\Sites;
use WP_UnitTestCase;

// Impostazioni → WhatsApp: le azioni, con Meta e i siti simulati su pre_http_request, e la pagina.
final class AdminTest extends WP_UnitTestCase {

	/** @var list<array{string, array<string, mixed>}> */
	private array $sent = [];

	public function set_up(): void {
		parent::set_up();
		$_SERVER['HTTPS'] = 'on';
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		Meta::save(
			[
				'phone_id' => '1065',
				'token'    => 'meta-token',
				'secret'   => 'app-secret',
			] + Meta::settings()
		);
		add_filter(
			'pre_http_request',
			function ( mixed $pre, array $args, string $url ): array {
				$this->sent[] = [ $url, $args ];
				return [
					'headers'  => [],
					'body'     => '{}',
					'response' => [ 'code' => 200 ],
					'cookies'  => [],
				];
			},
			10,
			3
		);
	}

	public function tear_down(): void {
		unset( $_SERVER['HTTPS'] );
		$_GET = [];
		parent::tear_down();
	}

	public function test_the_secrets_are_kept_when_left_empty_and_never_shown(): void {
		Admin::handle(
			'meta',
			[
				'phone_id' => '2077',
				'phone'    => '+39 02 1234 5678',
				'token'    => '',
				'secret'   => 'new-secret',
				'template' => 'collega_whatsapp',
				'language' => 'it',
			]
		);

		$settings = Meta::settings();
		$this->assertSame( [ '2077', 'meta-token', 'new-secret', 'collega_whatsapp' ], [ $settings['phone_id'], $settings['token'], $settings['secret'], $settings['template'] ] );
		$this->assertStringNotContainsString( 'new-secret', (string) wp_json_encode( get_option( Meta::OPTION ) ), 'Encrypted in the database.' );
		$this->assertSame( 'success', $this->last()['type'] );
		$page = $this->page( [ 'tab' => 'settings' ] );
		$this->assertStringNotContainsString( 'meta-token', $page );
		$this->assertStringNotContainsString( 'new-secret', $page );
		$this->assertStringContainsString( $settings['verify'], $page );
		$this->assertStringContainsString( rest_url( 'barrio-whatsapp/v1/webhook' ), $page );

		Admin::handle( 'meta', [ 'template' => 'Collega WhatsApp' ] + $settings );
		$this->assertSame( 'error', $this->last()['type'] );
		$this->assertSame( 'collega_whatsapp', Meta::settings()['template'], 'Nothing saved.' );
	}

	public function test_the_support_contact_is_an_email_or_a_link(): void {
		foreach ( [ 'assistenza@example.com', 'https://example.com/aiuto?da=whatsapp', '' ] as $support ) {
			Admin::handle( 'meta', [ 'support' => $support ] + Meta::settings() );
			$this->assertSame( [ 'success', $support ], [ $this->last()['type'], Meta::settings()['support'] ] );
		}
		$this->assertStringContainsString( 'id="hb-whatsapp-support"', $this->page( [ 'tab' => 'settings' ] ) );

		foreach ( [ 'chiamaci', 'javascript:alert(1)', 'mailto:assistenza@example.com' ] as $support ) {
			Admin::handle( 'meta', [ 'support' => $support ] + Meta::settings() );
			$this->assertSame( [ 'error', '' ], [ $this->last()['type'], Meta::settings()['support'] ], $support );
		}
	}

	public function test_the_key_of_a_new_site_is_shown_once_to_who_added_it(): void {
		Admin::handle(
			'add',
			[
				'name' => 'Libreria',
				'url'  => 'https://libreria.example.com',
			]
		);

		$this->assertStringNotContainsString( '"site"', (string) base64_decode( strtr( (string) get_transient( 'hb_whatsapp_key_' . get_current_user_id() ), '-_', '+/' ) ), 'Encrypted until it is shown.' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- la chiave.
		$page = $this->page();
		$this->assertMatchesRegularExpression( '/value="([A-Za-z0-9_-]{40,})"/', $page );
		preg_match( '/value="([A-Za-z0-9_-]{40,})"/', $page, $key );
		$this->assertTrue( 1 === preg_match( '/"site":(\d+)/', (string) base64_decode( strtr( $key[1], '-_', '+/' ) ), $site ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- la chiave.
		$this->assertNotNull( Sites::find( (int) $site[1] ) );
		$this->assertDoesNotMatchRegularExpression( '/value="[A-Za-z0-9_-]{40,}"/', $this->page(), 'Only once.' );

		Admin::handle(
			'add',
			[
				'name' => 'Libreria',
				'url'  => 'http://libreria.example.com',
			]
		);
		$this->assertSame( [ 'hb_whatsapp_site_url', 'error' ], [ $this->last()['code'], $this->last()['type'] ] );
	}

	public function test_deleting_a_site_unlinks_its_number_and_tells_the_site(): void {
		global $wpdb;
		$site = Sites::add( 'Libreria', 'https://libreria.example.com' )['id'];
		$wpdb->insert(
			Schema::table( 'links' ),
			[
				'site_id'   => $site,
				'phone'     => '+393331234567',
				'user_id'   => 7,
				'linked_at' => gmdate( 'Y-m-d H:i:s' ),
			]
		);

		Admin::handle( 'delete', [ 'site' => $site ] );

		$this->assertNull( Sites::find( $site ) );
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Schema::table( 'links' ) ) ) );
		$this->assertSame( [ 7 ], array_map( static fn( array $sent ): int => json_decode( $sent[1]['body'], true )['user'], $this->sent ) );
	}

	public function test_the_test_message_is_the_hello_world_template_of_meta(): void {
		Admin::handle( 'test', [ 'to' => '+39 333 123 4567' ] );

		$body = json_decode( $this->sent[0][1]['body'], true );
		$this->assertSame( [ '393331234567', 'hello_world' ], [ $body['to'], $body['template']['name'] ] );
		$this->assertSame( 'success', $this->last()['type'] );

		Admin::handle( 'test', [ 'to' => '333' ] );
		$this->assertCount( 1, $this->sent );
	}

	public function test_the_sites_are_searched_sorted_and_paged_on_the_server(): void {
		foreach ( range( 1, 25 ) as $n ) {
			Sites::add( sprintf( 'Sito %02d', $n ), "https://sito{$n}.example.com" );
		}
		Sites::add( 'Libreria', 'https://libreria.example.com' );

		$page = $this->page();
		$this->assertStringContainsString( '1–20 of 26', $page );
		$this->assertStringContainsString( 'Page 1 of 2', $page );
		$this->assertStringContainsString( 'Libreria', $page );
		$this->assertStringNotContainsString( 'Sito 20', $page, 'By name: Libreria, then Sito 01 to Sito 19.' );
		$this->assertStringContainsString( 'aria-sort="ascending"', $page );
		$this->assertStringContainsString( 'orderby=name&#038;order=desc', $page, 'Name goes to descending.' );
		$this->assertStringContainsString( 'orderby=created_at&#038;order=asc', $page );
		$this->assertStringContainsString( 'paged=2', $page );

		$page = $this->page( [ 'paged' => '2' ] );
		$this->assertStringContainsString( '21–26 of 26', $page );
		$this->assertStringContainsString( 'Sito 25', $page );
		$this->assertSame( $page, $this->page( [ 'paged' => '9' ] ), 'Not past the last page.' );

		$page = $this->page( [ 's' => 'libreria' ] );
		$this->assertStringContainsString( '1–1 of 1', $page );
		$this->assertStringNotContainsString( 'Sito 01', $page );
		$this->assertStringContainsString( 'value="libreria"', $page );
		$this->assertStringContainsString( 'No results.', $this->page( [ 's' => 'edicola' ] ) );
		$this->assertStringContainsString( 'Sito 07', $this->page( [ 's' => 'sito7.example' ] ), 'The address too.' );

		$page = $this->page(
			[
				'orderby' => 'name',
				'order'   => 'desc',
			]
		);
		$this->assertLessThan( strpos( $page, 'Sito 24' ), strpos( $page, 'Sito 25' ) );
		$this->assertStringNotContainsString( 'Libreria', $page );
		$this->assertStringContainsString( 'aria-sort="descending"><a href="' . esc_url( admin_url( 'options-general.php?page=' . Admin::PAGE ) ) . '">', $page, 'Then back to the default.' );

		$page = $this->page(
			[
				'orderby' => 'url',
				'order'   => 'desc',
			]
		);
		$this->assertStringContainsString( 'orderby=url&#038;order=desc&#038;paged=2', $page, 'The pages keep the sort.' );
		$this->assertStringNotContainsString( 'orderby=url&#038;order=', str_replace( 'orderby=url&#038;order=desc', '', $page ), 'URL goes back to the default.' );

		$this->assertStringContainsString( 'aria-sort="ascending"', $this->page( [ 'orderby' => 'secret' ] ), 'Only the columns of the table.' );
	}

	public function test_the_numbers_are_searched_by_digits_site_or_user(): void {
		global $wpdb;
		$phones = [
			'Libreria' => [ '+393331234567', 'Mario Rossi' ],
			'Edicola'  => [ '+393479876543', 'Anna Verdi' ],
		];
		foreach ( $phones as $name => [ $phone, $user ] ) {
			$wpdb->insert(
				Schema::table( 'links' ),
				[
					'site_id'   => Sites::add( $name, 'https://' . strtolower( $name ) . '.example.com' )['id'],
					'phone'     => $phone,
					'user_id'   => 7,
					'user_name' => $user,
					'linked_at' => gmdate( 'Y-m-d H:i:s' ),
				]
			);
		}

		$page = $this->page( [ 'tab' => 'numbers' ] );
		$this->assertStringContainsString( '1–2 of 2', $page );
		$this->assertStringContainsString( 'aria-sort="descending"', $page, 'Last used first.' );

		foreach ( [ '333 123', 'Libreria', 'rossi' ] as $search ) {
			$page = $this->page(
				[
					'tab' => 'numbers',
					's'   => $search,
				]
			);
			$this->assertStringContainsString( '+393331234567', $page, $search );
			$this->assertStringNotContainsString( '+393479876543', $page, $search );
		}
		$this->assertStringContainsString(
			'No results.',
			$this->page(
				[
					'tab' => 'numbers',
					's'   => 'Bar',
				]
			),
			'Without digits the phones do not match.'
		);
		$this->assertStringContainsString(
			'No results.',
			$this->page(
				[
					'tab' => 'numbers',
					's'   => 'Bar 3',
				]
			),
			'Nor with digits in a text that is not a number.'
		);
	}

	public function test_the_sites_show_their_linked_number_and_sort_by_it(): void {
		$this->links(
			[
				'Libreria' => [ '+393331234567', 7, 'Mario Rossi', 'linked' ],
				'Edicola'  => [ '+393479876543', 8, 'Anna Neri', '+20 hours' ],
				'Bar'      => null,
			]
		);

		$page = $this->page();
		$this->assertStringContainsString( '+393331234567', $page );
		$this->assertStringNotContainsString( '+393479876543', $page, 'Only a linked number.' );
		$this->assertStringContainsString( '—', $this->between( $page, 'Edicola', '</tr>' ) );
		$this->assertStringContainsString( 'orderby=phone&#038;order=asc', $page );
		$this->assertSame(
			[ 'Edicola', 'Bar', 'Libreria' ],
			$this->firsts(
				$this->page(
					[
						'orderby' => 'phone',
						'order'   => 'asc',
					]
				)
			),
			'Without a number first, like an empty text.'
		);
		$this->assertSame(
			[ 'Libreria', 'Bar', 'Edicola' ],
			$this->firsts(
				$this->page(
					[
						'orderby' => 'phone',
						'order'   => 'desc',
					]
				)
			)
		);
	}

	public function test_the_numbers_show_the_name_of_the_user_and_sort_by_it_and_by_status(): void {
		$this->links(
			[
				'Libreria' => [ '+393331111111', 7, 'Mario Rossi', 'linked' ],
				'Edicola'  => [ '+393332222222', 8, 'Anna Neri', '+20 hours' ],
				'Bar'      => [ '+393333333333', 9, 'Carla Bianchi', '+2 hours' ],
				'Pizzeria' => [ '+393334444444', 3, 'Ugo Verdi', 'linked' ],
			]
		);
		$sorted = function ( string $orderby, string $order ): array {
			return $this->firsts(
				$this->page(
					[
						'tab'     => 'numbers',
						'orderby' => $orderby,
						'order'   => $order,
					]
				)
			);
		};

		$page = $this->page( [ 'tab' => 'numbers' ] );
		foreach ( [ 'Mario Rossi', 'Anna Neri', 'Carla Bianchi', 'Ugo Verdi' ] as $user ) {
			$this->assertStringContainsString( $user, $page );
		}
		$this->assertStringContainsString( 'orderby=user_name&#038;order=asc', $page );
		$this->assertStringContainsString( 'orderby=status&#038;order=asc', $page );
		$this->assertSame( [ '+393332222222', '+393333333333', '+393331111111', '+393334444444' ], $sorted( 'user_name', 'asc' ) );
		$this->assertSame( [ '+393334444444', '+393331111111', '+393333333333', '+393332222222' ], $sorted( 'user_name', 'desc' ) );
		$this->assertSame( [ '+393331111111', '+393334444444', '+393333333333', '+393332222222' ], $sorted( 'status', 'asc' ), 'Linked, then waiting by expiry.' );
		$this->assertSame( [ '+393332222222', '+393333333333', '+393334444444', '+393331111111' ], $sorted( 'status', 'desc' ) );
	}

	public function test_a_notice_stays_until_whatsapp_is_set_up(): void {
		$this->assertStringContainsString( 'WhatsApp is not set up yet', $this->page( [] ) );

		Meta::save( [ 'template' => 'collega_whatsapp' ] + Meta::settings() );

		$this->assertStringNotContainsString( 'WhatsApp is not set up yet', $this->page( [] ) );
	}

	public function test_a_notice_says_when_php_does_not_know_the_site_is_in_https(): void {
		$notice = 'PHP does not know that this site is in https';
		update_option( 'home', 'https://router.example.com' );
		$this->assertStringNotContainsString( $notice, $this->page( [] ) );
		unset( $_SERVER['HTTPS'] );
		$this->assertStringContainsString( $notice, $this->page( [] ) );
		update_option( 'home', 'http://router.example.com' );
		$this->assertStringNotContainsString( $notice, $this->page( [] ), 'Not in https: the address of the site already says it.' );
	}

	public function test_the_settings_say_when_the_last_message_came(): void {
		global $wpdb;
		$this->assertStringContainsString( 'No message received in the last 24 hours.', $this->page( [ 'tab' => 'settings' ] ) );

		$wpdb->insert(
			Schema::table( 'messages' ),
			[
				'wamid'      => 'wamid.last',
				'phone'      => '+393331234567',
				'status'     => 'done',
				'created_at' => '2026-12-11 09:30:00',
			]
		);
		$this->assertStringContainsString( 'Last message received: ' . wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( '2026-12-11 09:30:00 UTC' ) ) . '.', $this->page( [ 'tab' => 'settings' ] ) );
	}

	public function test_only_administrators_post_the_actions(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->expectException( \WPDieException::class );
		Admin::post();
	}

	/**
	 * Un sito per nome, con il suo collegamento: numero, utente, nome e 'linked' o la scadenza dell'attesa.
	 *
	 * @param array<string, array{string, int, string|null, string}|null> $sites
	 */
	private function links( array $sites ): void {
		global $wpdb;
		foreach ( $sites as $name => $link ) {
			$site = Sites::add( $name, 'https://' . strtolower( $name ) . '.example.com' )['id'];
			if ( $link ) {
				[ $phone, $user, $user_name, $state ] = $link;
				$wpdb->insert(
					Schema::table( 'links' ),
					[
						'site_id'    => $site,
						'phone'      => $phone,
						'user_id'    => $user,
						'user_name'  => $user_name,
						'linked_at'  => 'linked' === $state ? gmdate( 'Y-m-d H:i:s' ) : null,
						'token_hash' => 'linked' === $state ? null : hash( 'sha256', $phone ),
						'expires_at' => 'linked' === $state ? null : gmdate( 'Y-m-d H:i:s', (int) strtotime( $state ) ),
					]
				);
			}
		}
	}

	/** @return list<string> La prima colonna di ogni riga della tabella. */
	private function firsts( string $page ): array {
		preg_match_all( '/<td class="hb-table__title">([^<]*)<\/td>/', $page, $cells );
		return $cells[1];
	}

	private function between( string $page, string $from, string $to ): string {
		$start = (int) strpos( $page, $from );
		return substr( $page, $start, (int) strpos( $page, $to, $start ) - $start );
	}

	/** @return array{code: string, type: string} L'ultimo avviso della pagina. */
	private function last(): array {
		$errors = get_settings_errors( Admin::PAGE );
		return end( $errors );
	}

	/** @param array<string, string> $get */
	private function page( array $get = [] ): string {
		$_GET = $get;
		ob_start();
		Admin::render();
		return (string) ob_get_clean();
	}
}
