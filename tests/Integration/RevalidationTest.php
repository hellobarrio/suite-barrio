<?php

namespace BarrioSuite\Tests\Integration;

use BarrioSuite\Banners\BannerRepository;
use BarrioSuite\Forms\Model\Field;
use BarrioSuite\Forms\Model\FormStatus;
use BarrioSuite\Forms\Model\FormVersion;
use BarrioSuite\Forms\Repository\FormRepository;
use BarrioSuite\Launch;
use BarrioSuite\Popups\PopupRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

// La revalidation di Next.js in barrio-suite-wpgraphql, con un frontend simulato da
// pre_http_request. Gira solo con WPGraphQL, come WpGraphqlTest: i contenuti del frontend sono quelli show_in_graphql.
final class RevalidationTest extends WP_UnitTestCase {

	/** @var list<array{url: string, headers: array<string, string>, safe: bool, timeout: float}> */
	private array $requests = [];

	// Il codice HTTP della risposta del frontend; 0 se non risponde. $codes, se c'è, vale per le prime chiamate.
	private int $code = 200;

	/** @var list<int> */
	private array $codes = [];

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( 'WPGraphQL' ) ) {
			$this->markTestSkipped( 'Needs WPGraphQL (WP_GRAPHQL=1).' );
		}
		$this->set_permalink_structure( '/%postname%/' );
		update_option(
			'barrio_frontend',
			[
				'url'   => 'https://www.pizzeria.it',
				'token' => 's3greto',
			]
		);
		$GLOBALS['barrio_wpgraphql_tags'] = [];
		add_filter( 'barrio_languages', static fn(): array => [ 'it', 'en' ] );
		add_filter(
			'pre_http_request',
			function ( mixed $pre, array $args, string $url ): array|WP_Error {
				$this->requests[] = [
					'url'     => $url,
					'headers' => $args['headers'],
					'safe'    => $args['reject_unsafe_urls'],
					'timeout' => (float) $args['timeout'],
				];

				$code = $this->codes ? array_shift( $this->codes ) : $this->code;
				if ( 0 === $code ) {
					return new WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host' );
				}
				return [
					'headers'  => [],
					'body'     => '{"revalidated":true}',
					'response' => [
						'code'    => $code,
						'message' => '',
					],
					'cookies'  => [],
					'filename' => null,
				];
			},
			10,
			3
		);
	}

	public function test_a_content_sends_the_tags_of_the_prototype_once_with_the_token(): void {
		$parent = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'servizi',
			]
		);
		$this->sent();
		$page = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_name'   => 'web-design',
				'post_parent' => $parent,
			]
		);
		wp_update_post(
			[
				'ID'         => $page,
				'post_title' => 'Web design',
			]
		);

		$this->assertSame( [ 'wp:uri:servizi_web-design', 'wp:type:page', "page_{$page}" ], $this->sent() );
		$this->assertSame( "https://www.pizzeria.it/api/revalidate/?tag=wp%3Auri%3Aservizi_web-design%2Cwp%3Atype%3Apage%2Cpage_{$page}", $this->requests[0]['url'] );
		$this->assertSame( [ 'Authorization' => 'Bearer s3greto' ], $this->requests[0]['headers'] );

		// La home, come la cerca il frontend (getUriCacheTag( "/" )).
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $parent );
		wp_update_post(
			[
				'ID'         => $parent,
				'post_title' => 'Home',
			]
		);
		$this->assertSame( [ 'wp:uri:', 'wp:type:page', "page_{$parent}" ], $this->sent() );

		// Con WordPress in una sottocartella l'URI di WPGraphQL non ha il percorso della home.
		update_option( 'home', 'http://example.org/cms' );
		wp_update_post(
			[
				'ID'         => $page,
				'post_title' => 'Web',
			]
		);
		$this->assertSame( [ 'wp:uri:servizi_web-design', 'wp:type:page', "page_{$page}" ], $this->sent() );
	}

	public function test_a_new_address_of_a_parent_sends_also_its_descendants(): void {
		$page   = static fn( string $slug, int $above = 0 ): int => self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_name'   => $slug,
				'post_parent' => $above,
			]
		);
		$parent = $page( 'servizi' );
		$child  = $page( 'web', $parent );
		$nephew = $page( 'seo', $child );
		$this->sent();

		wp_update_post(
			[
				'ID'        => $parent,
				'post_name' => 'cosa-facciamo',
			]
		);
		$tags = [ 'wp:uri:servizi', 'wp:uri:cosa-facciamo', 'wp:type:page', "page_{$parent}", 'wp:uri:servizi_web', 'wp:uri:cosa-facciamo_web', "page_{$child}", 'wp:uri:servizi_web_seo', 'wp:uri:cosa-facciamo_web_seo', "page_{$nephew}" ];
		$this->assertSame( $tags, array_values( array_diff( $this->sent(), [ 'wp:redirects' ] ) ) );

		wp_update_post(
			[
				'ID'         => $parent,
				'post_title' => 'Cosa facciamo',
			]
		);
		$this->assertSame( [ 'wp:uri:cosa-facciamo', 'wp:type:page', "page_{$parent}" ], $this->sent(), 'The same address: only its own.' );
	}

	public function test_a_new_slug_the_bin_and_a_deletion_send_the_old_address(): void {
		$post = self::factory()->post->create( [ 'post_name' => 'pizza-margherita' ] );
		$this->sent();

		wp_update_post(
			[
				'ID'        => $post,
				'post_name' => 'margherita',
			]
		);
		// Il redirect automatico dal vecchio indirizzo, del SEO.
		$this->assertSame( [ 'wp:redirects', 'wp:uri:pizza-margherita', 'wp:uri:margherita', 'wp:type:post', "page_{$post}" ], $this->sent() );

		wp_trash_post( $post );
		$this->assertSame( [ 'wp:uri:margherita', 'wp:type:post', "page_{$post}" ], $this->sent() );

		$other = self::factory()->post->create( [ 'post_name' => 'diavola' ] );
		$this->sent();
		wp_delete_post( $other, true );
		$this->assertSame( [ 'wp:uri:diavola', 'wp:type:post', "page_{$other}" ], $this->sent() );

		$third = self::factory()->post->create( [ 'post_name' => 'capricciosa' ] );
		$this->sent();
		wp_update_post(
			[
				'ID'          => $third,
				'post_status' => 'draft',
			]
		);
		$this->assertSame( [ 'wp:uri:capricciosa', 'wp:type:post', "page_{$third}" ], $this->sent() );
	}

	public function test_drafts_revisions_autosaves_and_images_send_nothing(): void {
		$post = self::factory()->post->create();
		$this->sent();

		$draft = self::factory()->post->create( [ 'post_status' => 'draft' ] );
		wp_update_post(
			[
				'ID'         => $draft,
				'post_title' => 'Ancora una bozza',
			]
		);
		// Nemmeno wp:sitemap: una bozza non c'è mai stata.
		update_post_meta( $draft, '_barrio_seo_index', 'noindex' );
		_wp_put_post_revision( get_post( $post ) );
		_wp_put_post_revision( get_post( $post ), true );
		self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg', $post );

		$this->requests = [];
		$this->assertNull( barrio_wpgraphql_revalidate_send() );
		$this->assertSame( [], $this->requests );
	}

	public function test_an_alt_text_sends_the_tags_of_the_content_the_image_is_attached_to(): void {
		$post  = self::factory()->post->create( [ 'post_name' => 'margherita' ] );
		$image = self::factory()->attachment->create_object(
			[
				'file'           => 'margherita.jpg',
				'post_parent'    => $post,
				'post_mime_type' => 'image/jpeg',
			]
		);
		$loose = self::factory()->attachment->create_object(
			[
				'file'           => 'sciolta.jpg',
				'post_mime_type' => 'image/jpeg',
			]
		);
		$this->sent();

		update_post_meta( $loose, '_wp_attachment_image_alt', 'Di nessun contenuto' );
		$this->assertSame( [], $this->sent() );
		update_post_meta( $image, '_wp_attachment_image_alt', 'Una pizza' );
		$this->assertSame( [ 'wp:uri:margherita', 'wp:type:post', "page_{$post}" ], $this->sent() );
		update_post_meta( $image, '_wp_attachment_image_alt', 'Una pizza margherita' );
		$this->assertSame( [ 'wp:uri:margherita', 'wp:type:post', "page_{$post}" ], $this->sent() );
	}

	// Chi salva non aspetta un frontend spento una volta per blocco, e l'errore resta visibile finché non risponde.
	public function test_a_frontend_that_does_not_answer_is_called_once_and_the_error_stays_until_it_answers(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$error      = fn(): string => $this->request( 'GET', '/barrio/v1/frontend' )->get_data()['error'];
		$this->code = 0;

		barrio_wpgraphql_revalidate( ...array_map( static fn( int $id ): string => "page_{$id}", range( 1, 150 ) ) );
		barrio_wpgraphql_revalidate_shutdown();
		$this->assertCount( 1, $this->requests );
		$this->assertStringContainsString( 'Could not resolve host', $error() );
		$this->assertSame( 150, $this->request( 'GET', '/barrio/v1/frontend' )->get_data()['pending'] );

		$refused = $this->request( 'POST', '/barrio/v1/frontend/clear', [ 'tags' => 'wp:menu' ] );
		$this->assertSame( 502, $refused->get_status() );
		$this->assertStringContainsString( 'Could not resolve host', $refused->as_error()->get_error_message() );

		$this->code = 401;
		do_action( 'barrio_hours_changed' );
		barrio_wpgraphql_revalidate_shutdown();
		$this->assertStringContainsString( '401', $error() );

		$this->code = 200;
		do_action( 'barrio_hours_changed' );
		barrio_wpgraphql_revalidate_shutdown();
		$this->assertSame( '', $error() );
	}

	// Il gruppo rifiutato resta in sospeso con il primo errore e parte con la chiamata successiva. Un solo tentativo
	// automatico, 5 minuti dopo; poi Riprova.
	public function test_the_tags_that_did_not_arrive_go_with_the_next_call(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$frontend    = fn(): array => $this->request( 'GET', '/barrio/v1/frontend' )->get_data();
		$pages       = static fn( int $last ): array => array_map( static fn( int $id ): string => "page_{$id}", range( 1, $last ) );
		$nothing     = [
			'error'   => '',
			'pending' => 0,
			'failed'  => 0,
		];
		$this->codes = [ 503, 200 ];

		barrio_wpgraphql_revalidate( ...$pages( 150 ) );
		$this->assertStringContainsString( '503', barrio_wpgraphql_frontend_error( barrio_wpgraphql_revalidate_send() ) );
		$this->assertCount( 2, $this->requests );
		$data = $frontend();
		$this->assertSame( 100, $data['pending'] );
		$this->assertStringContainsString( '503', $data['error'] );
		$this->assertEqualsWithDelta( time(), $data['failed'], 5 );
		$this->assertEqualsWithDelta( time() + 5 * MINUTE_IN_SECONDS, wp_next_scheduled( 'barrio_wpgraphql_revalidate_retry' ), 5 );

		do_action( 'barrio_hours_changed' );
		barrio_wpgraphql_revalidate_send();
		$this->assertSame( [ ...$pages( 100 ), 'wp:orari' ], array_merge( ...array_map( fn( array $request ): array => $this->tags( $request['url'] ), $this->requests ) ) );
		$this->assertSame( $nothing, array_diff_key( $frontend(), array_flip( [ 'url', 'token' ] ) ) );

		// Come wp-cron, che toglie l'evento prima di eseguirlo: se fallisce anche il tentativo, non ne parte un altro.
		$this->code = 500;
		do_action( 'barrio_hours_changed' );
		barrio_wpgraphql_revalidate_send();
		wp_clear_scheduled_hook( 'barrio_wpgraphql_revalidate_retry' );
		do_action( 'barrio_wpgraphql_revalidate_retry' );
		$this->assertSame( [ 'wp:orari' ], $this->tags( $this->requests[1]['url'] ) );
		$this->assertFalse( wp_next_scheduled( 'barrio_wpgraphql_revalidate_retry' ) );
		$this->assertSame( 1, $frontend()['pending'] );

		$this->code = 200;
		$retried    = $this->request( 'POST', '/barrio/v1/frontend/clear' );
		$this->assertSame( 200, $retried->get_status() );
		$this->assertSame( [ 'wp:orari' ], $this->tags( $this->requests[0]['url'] ) );
		$this->assertSame( 0, $frontend()['pending'] );
		$this->assertSame( 400, $this->request( 'POST', '/barrio/v1/frontend/clear' )->get_status() );

		// Senza indirizzo non partirebbero più: l'errore non resta.
		$this->code = 401;
		do_action( 'barrio_hours_changed' );
		barrio_wpgraphql_revalidate_send();
		$this->request(
			'PUT',
			'/barrio/v1/frontend',
			[
				'url'   => '',
				'token' => '',
			]
		);
		$this->assertSame( $nothing, array_diff_key( $frontend(), array_flip( [ 'url', 'token' ] ) ) );
	}

	// Due salvataggi insieme: ciò che l'altro mette in sospeso durante la chiamata non si perde.
	public function test_the_tags_another_request_leaves_during_the_call_stay(): void {
		// Nel database e non nella cache di questa richiesta, come un altro processo.
		$write  = static function ( string ...$tags ): void {
			global $wpdb;
			$value = maybe_serialize(
				[
					'tags'  => $tags,
					'error' => 'Altro errore',
					'time'  => time() - 1,
				]
			);
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)', $wpdb->options, 'barrio_frontend_pending', $value, 'off' ) );
		};
		$during = static function ( mixed $pre ) use ( $write, &$tags ): mixed {
			if ( $tags ) {
				$write( ...$tags );
			}
			return $pre;
		};
		add_filter( 'pre_http_request', $during );
		$left = static function (): array {
			wp_cache_flush();
			return barrio_wpgraphql_pending();
		};

		$this->code = 503;
		$tags       = [ 'page_9' ];
		barrio_wpgraphql_revalidate( 'wp:menu' );
		barrio_wpgraphql_revalidate_send();
		$this->assertSame( [ 'page_9', 'wp:menu' ], $left()['tags'], 'A failure adds to them.' );

		$this->code = 200;
		$tags       = [ 'page_9', 'wp:menu', 'wp:orari' ];
		barrio_wpgraphql_revalidate_send( true );
		$this->assertSame( [ 'page_9', 'wp:menu', 'wp:orari' ], $left()['tags'], 'A success does not delete what it did not send.' );
		$this->assertSame( 'Altro errore', $left()['error'] );

		$tags = [];
		barrio_wpgraphql_revalidate_send( true );
		$this->assertSame( [], $left()['tags'] );
	}

	// Senza PHP-FPM né LiteSpeed chi salva aspetta la chiamata.
	public function test_who_saves_waits_the_frontend_two_seconds_at_most(): void {
		barrio_wpgraphql_revalidate( 'wp:menu' );
		barrio_wpgraphql_revalidate_shutdown();
		barrio_wpgraphql_revalidate( 'wp:menu' );
		barrio_wpgraphql_revalidate_send();
		$this->assertSame( [ 2.0, 5.0 ], array_column( $this->requests, 'timeout' ) );
	}

	public function test_the_token_is_encrypted_also_the_one_saved_before(): void {
		barrio_wpgraphql_frontend_boot();
		$this->assertStringNotContainsString( 's3greto', (string) wp_json_encode( get_option( 'barrio_frontend' ) ) );
		$this->assertSame(
			[
				'url'   => 'https://www.pizzeria.it',
				'token' => 's3greto',
			],
			barrio_wpgraphql_frontend()
		);

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->request(
			'PUT',
			'/barrio/v1/frontend',
			[
				'url'   => 'https://www.pizzeria.it',
				'token' => 'Nu0vo',
			]
		);
		$this->assertStringNotContainsString( 'Nu0vo', (string) wp_json_encode( get_option( 'barrio_frontend' ) ) );
		do_action( 'barrio_hours_changed' );
		$this->sent();
		$this->assertSame( [ 'Authorization' => 'Bearer Nu0vo' ], $this->requests[0]['headers'] );
	}

	// Il redirect con lo slash finale di Next.js si segue, quello verso un altro host porterebbe là il token.
	public function test_only_the_redirects_of_the_same_host_are_followed(): void {
		$follow  = static function ( string $location ): string {
			$from      = new \WpOrg\Requests\Response();
			$from->url = 'https://www.pizzeria.it/api/revalidate/?tag=wp:menu';
			try {
				$none = [];
				do_action_ref_array( 'requests-requests.before_redirect', [ &$location, &$none, &$none, &$none, $from ] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.ValidHookName.UseUnderscores -- l'azione di WordPress.
				return 'followed';
			} catch ( \WpOrg\Requests\Exception $e ) {
				return $e->getMessage();
			}
		};
		$answers = [];
		add_filter(
			'pre_http_request',
			static function ( mixed $pre ) use ( $follow, &$answers ): mixed {
				$answers = array_map( $follow, [ 'https://www.pizzeria.it/api/revalidate?tag=wp:menu', 'https://pizzeria.it/api/revalidate', 'https://evil.example/api/revalidate' ] );
				return $pre;
			}
		);
		add_filter( 'gettext_barrio-suite-wpgraphql', static fn(): string => "L'indirizzo rimanda a %s." ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtro di WordPress.
		do_action( 'barrio_hours_changed' );
		$this->sent();

		$this->assertSame( [ 'followed', 'followed', "L'indirizzo rimanda a evil.example." ], $answers );
		$this->assertSame( 'followed', $follow( 'https://evil.example/' ), 'The other requests of the site are not touched.' );
	}

	public function test_without_the_frontend_address_nothing_is_sent_and_without_the_token_no_header(): void {
		update_option( 'barrio_frontend', [ 'token' => 's3greto' ] );
		self::factory()->post->create();
		$this->assertNull( barrio_wpgraphql_revalidate_send() );
		$this->assertSame( [], $this->requests );

		update_option( 'barrio_frontend', [ 'url' => 'https://www.pizzeria.it' ] );
		do_action( 'barrio_hours_changed' );
		$this->sent();
		$this->assertSame( [], $this->requests[0]['headers'] );
	}

	public function test_only_on_a_network_the_call_refuses_private_hosts(): void {
		do_action( 'barrio_hours_changed' );
		$this->sent();
		$this->assertSame( is_multisite(), $this->requests[0]['safe'] );
	}

	// Un token sbagliato o una rotta che non c'è valgono per ogni gruppo: un salvataggio non fa una chiamata per gruppo.
	public function test_a_refused_token_or_a_missing_route_stops_at_the_first_call(): void {
		foreach ( [ 401, 404 ] as $code ) {
			$this->requests = [];
			$this->code     = $code;
			barrio_wpgraphql_revalidate( ...array_map( static fn( int $id ): string => "page_{$id}", range( 1, 150 ) ) );
			barrio_wpgraphql_revalidate_send();
			$this->assertCount( 1, $this->requests, (string) $code );
			$this->assertCount( 150, barrio_wpgraphql_pending()['tags'] );
		}
	}

	public function test_many_tags_go_in_calls_of_100(): void {
		barrio_wpgraphql_revalidate( ...array_map( static fn( int $id ): string => "page_{$id}", range( 1, 150 ) ) );
		barrio_wpgraphql_revalidate_send();
		$this->assertSame( [ 100, 50 ], array_map( fn( array $request ): int => count( $this->tags( $request['url'] ) ), $this->requests ) );
	}

	public function test_a_menu_sends_wp_menu(): void {
		$menu = wp_create_nav_menu( 'Principale' );
		wp_update_nav_menu_item(
			$menu,
			0,
			[
				'menu-item-title'  => 'Chi siamo',
				'menu-item-url'    => 'https://www.pizzeria.it/chi-siamo/',
				'menu-item-status' => 'publish',
			]
		);
		wp_update_nav_menu_object( $menu, [ 'menu-name' => 'Principale' ] );
		$this->assertSame( [ 'wp:menu' ], $this->sent() );

		wp_delete_nav_menu( $menu );
		$this->assertSame( [ 'wp:menu' ], $this->sent() );
	}

	public function test_each_change_of_barrio_suite_sends_the_tags_of_the_prototype(): void {
		$post = self::factory()->post->create( [ 'post_name' => 'margherita' ] );
		$form = FormRepository::create( 'Contatti', [], [], new FormVersion( [ new Field( 'email', 'email', [ 'it' => [ 'label' => 'Email' ] ] ) ] ) );
		$this->sent();

		update_post_meta( $post, '_barrio_seo_index', 'noindex' );
		do_action( 'barrio_seo_changed', 'settings' );
		do_action( 'barrio_seo_changed', 'redirects' );
		do_action( 'barrio_seo_changed', 'term', 3 );
		do_action( 'barrio_hours_changed' );
		do_action( 'barrio_company_changed' );
		do_action( 'barrio_ordering_changed', 'term', 'category' );
		$this->assertIsInt( PopupRepository::save( null, $this->popup() ) );
		$this->assertIsInt( BannerRepository::save( null, $this->banner() ) );
		FormRepository::set_status( $form->id, FormStatus::Closed );

		$this->assertSame(
			[ 'wp:uri:margherita', 'wp:type:post', "page_{$post}", 'wp:sitemap', 'wp:seo', 'wp:schema', 'wp:llms', 'wp:redirects', 'wp:orari', 'wp:option', 'wp:type:category', 'wp:popup', 'wp:banner', "form_{$form->id}" ],
			$this->sent()
		);

		FormRepository::delete( $form->id );
		$this->assertSame( [ "form_{$form->id}" ], $this->sent() );
	}

	public function test_the_chatbot_sends_wp_chatbot_also_when_the_ai_of_the_site_changes(): void {
		update_option( 'barrio_chatbot', [ 'enabled' => true ] );
		$this->assertSame( [ 'wp:chatbot' ], $this->sent() );
		update_option( 'barrio_google', 'cifrato', false );
		update_option( 'barrio_ai', [ 'model' => 'publishers/google/models/gemini-2.5-flash' ], false );
		$this->assertSame( [ 'wp:chatbot' ], $this->sent(), 'hbChatbot is null until the AI is ready.' );
		delete_option( 'barrio_google' );
		$this->assertSame( [ 'wp:chatbot' ], $this->sent() );
	}

	public function test_a_term_sends_its_address_before_and_after_and_its_taxonomy(): void {
		// Le tassonomie prendono la struttura dei permalink di set_up() solo registrate dopo.
		create_initial_taxonomies();
		$term = self::factory()->category->create( [ 'slug' => 'pizze' ] );
		$this->sent();

		wp_update_term( $term, 'category', [ 'slug' => 'pizze-rosse' ] );
		$this->assertSame( [ 'wp:uri:category_pizze', 'wp:type:category', 'wp:uri:category_pizze-rosse', 'wp:redirects' ], $this->sent(), 'The new slug makes a redirect too.' );
		do_action( 'barrio_seo_changed', 'term', $term );
		$this->assertSame( [ 'wp:uri:category_pizze-rosse', 'wp:type:category', 'wp:seo', 'wp:schema', 'wp:sitemap', 'wp:llms' ], $this->sent() );
		wp_delete_term( $term, 'category' );
		$this->assertSame( [ 'wp:uri:category_pizze-rosse', 'wp:type:category' ], $this->sent() );

		// Una tassonomia che il frontend non legge.
		register_taxonomy( 'barrio_interna', 'post', [ 'public' => false ] );
		wp_update_term( self::factory()->term->create( [ 'taxonomy' => 'barrio_interna' ] ), 'barrio_interna', [ 'name' => 'Altro' ] );
		$this->assertSame( [], $this->sent() );
		unregister_taxonomy( 'barrio_interna' );
	}

	public function test_popups_and_banners_revalidate_when_their_period_starts_and_ends(): void {
		$start = time() + DAY_IN_SECONDS;
		$end   = $start + DAY_IN_SECONDS;
		$dates = [
			'starts_at' => gmdate( 'Y-m-d H:i:s', $start ),
			'ends_at'   => gmdate( 'Y-m-d H:i:s', $end ),
		];
		PopupRepository::save( null, $dates + $this->popup() );
		BannerRepository::save( null, $dates + $this->banner() );
		// Spento: niente eventi.
		PopupRepository::save( null, [ 'is_enabled' => false ] + $dates + $this->popup() );

		foreach ( [ 'popups', 'banners' ] as $module ) {
			$events = array_filter( _get_cron_array(), static fn( array $hooks ): bool => isset( $hooks[ "barrio_wpgraphql_{$module}_period" ] ) );
			$this->assertSame( [ $start, $end ], array_keys( $events ), $module );
		}
		$this->sent();

		do_action( 'barrio_wpgraphql_popups_period', $start );
		do_action( 'barrio_wpgraphql_banners_period', $end );
		$this->assertSame( [ 'wp:popup', 'wp:banner' ], $this->sent() );
	}

	public function test_the_settings_page_saves_a_clean_address_and_only_for_administrators(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->assertTrue( apply_filters( 'barrio_admin_data', [] )['frontend'] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtro del core.

		$saved = $this->request(
			'PUT',
			'/barrio/v1/frontend',
			[
				'url'   => ' https://www.trattoria.it/ ',
				'token' => ' Nu0vo%2F.+/=_~- ',
			]
		);
		// Il token resta com'è: ripulito non sarebbe più quello del frontend.
		$this->assertSame( 400, $saved->get_status() );
		$saved = $this->request(
			'PUT',
			'/barrio/v1/frontend',
			[
				'url'   => ' www.trattoria.it/ ',
				'token' => ' Nu0vo.+/=_~- ',
			]
		);
		$this->assertSame(
			[
				'url'     => 'https://www.trattoria.it',
				'token'   => 'Nu0vo.+/=_~-',
				'error'   => '',
				'pending' => 0,
				'failed'  => 0,
			],
			$saved->get_data()
		);
		$this->assertSame( $saved->get_data(), $this->request( 'GET', '/barrio/v1/frontend' )->get_data() );
		// Con una query /api/revalidate/ finirebbe dentro di lei, e risponderebbe la home.
		foreach ( [ 'javascript:alert(1)', '/foo', 'https://x.it/?a=', 'https://x.it/#a', 'https://io@x.it' ] as $url ) {
			$refused = $this->request(
				'PUT',
				'/barrio/v1/frontend',
				[
					'url'   => $url,
					'token' => '',
				]
			);
			$this->assertSame( 400, $refused->get_status(), $url );
		}
		$this->assertSame(
			400,
			$this->request(
				'PUT',
				'/barrio/v1/frontend',
				[
					'url'   => '',
					'token' => 'due parole',
				]
			)->get_status()
		);
		$this->assertSame( 'https://www.trattoria.it', barrio_wpgraphql_frontend()['url'] );
		// Il basePath di Next.js, e un frontend di sviluppo.
		$this->assertSame(
			'http://localhost:3000/it',
			$this->request(
				'PUT',
				'/barrio/v1/frontend',
				[
					'url'   => 'http://localhost:3000/it/',
					'token' => '',
				]
			)->get_data()['url']
		);

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertFalse( apply_filters( 'barrio_admin_data', [] )['frontend'] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtro del core.
		$this->assertSame( 403, $this->request( 'GET', '/barrio/v1/frontend' )->get_status() );
		$this->assertSame( 403, $this->request( 'POST', '/barrio/v1/frontend/clear', [ 'tags' => 'wp:menu' ] )->get_status() );
	}

	public function test_the_launch_step_is_done_with_the_address_and_nothing_pending(): void {
		$done = static fn(): bool => Launch::steps()['frontend'];
		$this->assertTrue( $done() );

		$this->code = 503;
		barrio_wpgraphql_revalidate( 'wp:menu' );
		barrio_wpgraphql_revalidate_send();
		$this->assertFalse( $done() );

		$this->code = 200;
		barrio_wpgraphql_revalidate_send( true );
		$this->assertTrue( $done() );

		update_option( 'barrio_frontend', [ 'token' => 's3greto' ] );
		$this->assertFalse( $done() );
	}

	public function test_the_cache_of_some_tags_is_cleared_by_hand(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$cleared = $this->request( 'POST', '/barrio/v1/frontend/clear', [ 'tags' => ' wp:menu, form_3 ,, ' ] );
		$this->assertSame( 200, $cleared->get_status() );
		$this->assertSame( [ 'wp:menu', 'form_3' ], $this->tags( $this->requests[0]['url'] ) );
		$this->assertSame( [ 'Authorization' => 'Bearer s3greto' ], $this->requests[0]['headers'] );

		$this->assertSame( 400, $this->request( 'POST', '/barrio/v1/frontend/clear', [ 'tags' => ' , ' ] )->get_status() );

		$this->code = 401;
		$refused    = $this->request( 'POST', '/barrio/v1/frontend/clear', [ 'tags' => 'wp:menu' ] );
		$this->assertSame( 502, $refused->get_status() );
		$this->assertStringContainsString( '401', $refused->as_error()->get_error_message() );
	}

	// L'opzione nasce dal primo salvataggio: letta a ogni richiesta, finché non c'è costerebbe una query.
	public function test_without_tags_the_option_is_not_read(): void {
		global $wpdb;
		delete_option( 'barrio_frontend' );
		wp_cache_delete( 'notoptions', 'options' );
		$queries = $wpdb->num_queries;

		barrio_wpgraphql_revalidate_shutdown();
		$this->assertSame( 'https://example.org/a/', barrio_wpgraphql_frontend_url( 'https://example.org/a/' ) );

		$this->assertSame( $queries, $wpdb->num_queries );
	}

	public function test_uninstalling_the_extension_leaves_nothing(): void {
		global $wpdb;
		$this->code = 503;
		barrio_wpgraphql_revalidate( 'wp:menu' );
		barrio_wpgraphql_revalidate_send();
		PopupRepository::save( null, [ 'ends_at' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ] + $this->popup() );
		barrio_wpgraphql_sitemap();
		$left = static fn(): int => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '%barrio\\_frontend%' OR option_name LIKE '%barrio\\_wpgraphql%'" ) + substr_count( (string) wp_json_encode( _get_cron_array() ), 'barrio_wpgraphql' );
		$this->assertGreaterThanOrEqual( 5, $left() );

		barrio_wpgraphql_uninstall();
		$this->assertSame( 0, $left() );
	}

	// La chiamata della richiesta, una sola, e i suoi tag; poi la coda è vuota.
	/** @return list<string> */
	private function sent(): array {
		$this->requests = [];
		barrio_wpgraphql_revalidate_send();
		$this->assertLessThanOrEqual( 1, count( $this->requests ) );
		return $this->requests ? $this->tags( $this->requests[0]['url'] ) : [];
	}

	/** @return list<string> */
	private function tags( string $url ): array {
		$this->assertStringStartsWith( 'https://www.pizzeria.it/api/revalidate/?tag=', $url );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		return explode( ',', (string) $query['tag'] );
	}

	/** @param array<string, mixed> $body */
	private function request( string $method, string $path, array $body = [] ): WP_REST_Response {
		$this->requests = [];
		$request        = new WP_REST_Request( $method, $path );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
		return rest_do_request( $request );
	}

	/** @return array<string, mixed> */
	private function popup(): array {
		return [
			'is_enabled' => true,
			'starts_at'  => null,
			'ends_at'    => null,
			'image_id'   => null,
			'settings'   => [
				'new_tab' => false,
				'days'    => 7,
			],
			'i18n'       => [ 'it' => [ 'title' => 'Natale' ] ],
		];
	}

	/** @return array<string, mixed> */
	private function banner(): array {
		return [
			'is_enabled' => true,
			'new_tab'    => false,
			'starts_at'  => null,
			'ends_at'    => null,
			'i18n'       => [
				'it' => [
					'text'     => 'Saldi',
					'link_url' => null,
				],
			],
		];
	}
}
