<?php

namespace BarrioSuite\Tests\Integration;

use BarrioSuite\Launch;
use BarrioSuite\Modules;
use BarrioSuite\Seo\Admin;
use BarrioSuite\Seo\Head;
use BarrioSuite\Seo\Llms;
use BarrioSuite\Seo\Module;
use BarrioSuite\Seo\RedirectCode;
use BarrioSuite\Seo\Redirects;
use BarrioSuite\Seo\Repository\RedirectRepository;
use BarrioSuite\Seo\Settings;
use BarrioSuite\Seo\Sitemaps;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

// Le pagine SEO: Contenuti, Redirect, la sitemap, l'anteprima dello schema, la card della Bacheca e la messa online.
final class SeoAdminTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Module::register_meta();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	public function test_contents_have_what_the_panel_and_the_score_need(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$page  = self::factory()->post->create(
			[
				'post_type'  => 'page',
				'post_title' => 'Chi siamo',
			]
		);
		$draft = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_title'  => 'Nuova pagina',
				'post_status' => 'draft',
			]
		);
		self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'trash',
			]
		);
		update_post_meta( $page, '_barrio_seo_index', 'noindex' );

		$response = $this->rest( 'GET', '/barrio/v1/seo/contents/post_types/page' );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$rows = array_column( $data['rows'], null, 'id' );
		$this->assertEqualsCanonicalizing( [ $page, $draft ], array_keys( $rows ), 'Without the trash.' );
		$this->assertSame( [ 'Chi siamo', 'noindex', '' ], [ $rows[ $page ]['page']['title'], $rows[ $page ]['meta']['_barrio_seo_index'], $rows[ $page ]['meta']['_barrio_seo_title'] ] );
		$this->assertStringContainsString( 'nuova-pagina', $rows[ $draft ]['page']['url'], 'A draft has the address it will have, for the score.' );
		$this->assertSame( 'draft', $rows[ $draft ]['status'] );
		$this->assertSame( [ 'en', 'en' ], array_column( $rows, 'lang' ), 'Without a multilingual plugin, the language of the site.' );
		$this->assertSame( [ 'en' ], array_keys( $data['contexts'] ) );
		$this->assertTrue( $data['contexts']['en']['robots']['index'] );
		$this->assertContains( 'post', array_column( $data['contexts']['en']['collections'], 'value' ), 'Pages can be the archive of a type.' );

		$term = self::factory()->category->create( [ 'name' => 'Pizze' ] );
		$rows = $this->rest( 'GET', '/barrio/v1/seo/contents/taxonomies/category' )->get_data()['rows'];
		$this->assertContains( $term, array_column( $rows, 'id' ) );
		$this->assertNull( $rows[0]['page']['content'], 'Terms have no content checks.' );

		$third = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$paged = fn( int $page ): array => $this->rest(
			'GET',
			'/barrio/v1/seo/contents/post_types/page',
			[
				'page'     => $page,
				'per_page' => 2,
			]
		)->get_data();
		$this->assertSame( [ 2, 2 ], [ $paged( 1 )['pages'], count( $paged( 1 )['rows'] ) ], 'The trash does not count.' );
		$this->assertEqualsCanonicalizing( [ $page, $draft, $third ], array_column( array_merge( $paged( 1 )['rows'], $paged( 2 )['rows'] ), 'id' ), 'Every content once, across the pages.' );
		$this->assertSame( [ 'en' ], array_keys( $paged( 2 )['contexts'] ) );
		$this->assertSame( 1, $data['pages'] );
		$this->assertSame( 400, $this->rest( 'GET', '/barrio/v1/seo/contents/post_types/page', [ 'per_page' => 201 ] )->get_status() );
		$tags = self::factory()->tag->create_many( 3 );
		$this->assertSame( 2, $this->rest( 'GET', '/barrio/v1/seo/contents/taxonomies/post_tag', [ 'per_page' => 2 ] )->get_data()['pages'] );
		$this->assertSame(
			[ $tags[2] ],
			array_column(
				$this->rest(
					'GET',
					'/barrio/v1/seo/contents/taxonomies/post_tag',
					[
						'page'     => 2,
						'per_page' => 2,
					]
				)->get_data()['rows'],
				'id'
			)
		);

		$this->assertSame( 404, $this->rest( 'GET', '/barrio/v1/seo/contents/post_types/attachment' )->get_status() );
		$this->assertSame( 404, $this->rest( 'GET', '/barrio/v1/seo/contents/taxonomies/nav_menu' )->get_status() );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertSame( 403, $this->rest( 'GET', '/barrio/v1/seo/contents/post_types/page' )->get_status(), 'Editors only have the panel.' );
	}

	public function test_redirects_are_added_edited_searched_and_deleted(): void {
		$changed = 0;
		add_action(
			'barrio_seo_changed',
			static function ( string $what ) use ( &$changed ): void {
				$changed += (int) ( 'redirects' === $what );
			}
		);

		$created = $this->redirect( 'POST', '/barrio/v1/seo/redirects', home_url( '/Vecchia-Pagina/?ref=1' ), '/nuova-pagina/', 301, 'Dal vecchio sito' );
		$this->assertSame( 201, $created->get_status(), (string) wp_json_encode( $created->get_data() ) );
		$data = $created->get_data();
		$this->assertSame( [ '/Vecchia-Pagina?ref=1', '/nuova-pagina/', 301, false ], [ $data['source'], $data['target'], $data['code'], $data['is_auto'] ], 'The source is a path, as the site reads it.' );
		$id = $data['id'];

		$gone = $this->redirect( 'POST', '/barrio/v1/seo/redirects', '/chiuso', '/ignorato', 410 );
		$this->assertSame( [ 201, null ], [ $gone->get_status(), $gone->get_data()['target'] ], 'A 410 has no destination.' );

		foreach (
			[
				'already used'         => [ '/Vecchia-Pagina/?ref=1', '/altro', 301 ],
				'without destination'  => [ '/senza', '', 301 ],
				'relative without /'   => [ '/senza', 'nuova', 302 ],
				'another site'         => [ '/senza', '//altro-sito.example/x', 302 ],
				'loop'                 => [ '/giro', home_url( '/giro/' ), 301 ],
				'loop, other capitals' => [ '/giro', 'http://EXAMPLE.org/giro/', 301 ],
				'unknown code'         => [ '/codice', '/x', 303 ],
			] as $case => [ $source, $target, $code ]
		) {
			$this->assertSame( 400, $this->redirect( 'POST', '/barrio/v1/seo/redirects', $source, $target, $code )->get_status(), $case );
		}

		$updated = $this->redirect( 'PUT', "/barrio/v1/seo/redirects/{$id}", '/vecchia-pagina', 'https://example.org/', 308 );
		$this->assertSame( [ 200, '/vecchia-pagina', 308, null ], [ $updated->get_status(), $updated->get_data()['source'], $updated->get_data()['code'], $updated->get_data()['note'] ] );
		$this->assertSame( 404, $this->redirect( 'PUT', '/barrio/v1/seo/redirects/999999', '/a', '/b', 301 )->get_status() );
		$this->assertSame( 'https://example.org/', $this->rest( 'GET', "/barrio/v1/seo/redirects/{$id}" )->get_data()['target'] );
		$this->assertSame( 404, $this->rest( 'GET', '/barrio/v1/seo/redirects/999999' )->get_status() );

		$list = $this->rest( 'GET', '/barrio/v1/seo/redirects', [ 'search' => 'VECCHIA' ] )->get_data();
		$this->assertSame( [ 1, [ $id ] ], [ $list['total'], array_column( $list['rows'], 'id' ) ], 'The search ignores capitals, also on the source.' );
		$list = $this->rest(
			'GET',
			'/barrio/v1/seo/redirects',
			[
				'code' => 410,
				'auto' => false,
			]
		)->get_data();
		$this->assertSame( [ '/chiuso' ], array_column( $list['rows'], 'source' ) );
		$list = $this->rest(
			'GET',
			'/barrio/v1/seo/redirects',
			[
				'sort'  => 'source',
				'order' => 'asc',
			]
		)->get_data();
		$this->assertSame( [ '/chiuso', '/vecchia-pagina' ], array_column( $list['rows'], 'source' ) );
		$this->redirect( 'PUT', "/barrio/v1/seo/redirects/{$id}", '/vecchia-pagina', 'https://example.org/', 308, 'Campagna 2025' );
		$list = $this->rest(
			'GET',
			'/barrio/v1/seo/redirects',
			[
				'sort'  => 'note',
				'order' => 'desc',
			]
		)->get_data();
		$this->assertSame( [ '/vecchia-pagina', '/chiuso' ], array_column( $list['rows'], 'source' ), 'Every column sorts, the note too.' );

		$deleted = $this->rest(
			'POST',
			'/barrio/v1/seo/redirects/bulk',
			[
				'action' => 'delete',
				'ids'    => [ $id, $gone->get_data()['id'] ],
			]
		);
		$this->assertSame( 2, $deleted->get_data()['deleted'] );
		$this->assertSame( 0, RedirectRepository::count() );
		$this->assertSame( 5, $changed, 'Two added, two edited, one bulk delete.' );
		$one = $this->redirect( 'POST', '/barrio/v1/seo/redirects', '/una', '/altra', 301 )->get_data()['id'];
		$this->assertTrue( $this->rest( 'DELETE', "/barrio/v1/seo/redirects/{$one}" )->get_data()['deleted'] );
		$this->assertSame( 404, $this->rest( 'DELETE', "/barrio/v1/seo/redirects/{$one}" )->get_status() );
		$this->assertSame( [ 0, 7 ], [ RedirectRepository::count(), $changed ] );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertSame( 403, $this->rest( 'GET', '/barrio/v1/seo/redirects' )->get_status() );
	}

	public function test_a_redirect_that_leads_back_to_its_source_is_rejected(): void {
		$first = $this->redirect( 'POST', '/barrio/v1/seo/redirects', '/giro-a', '/giro-b/', 301 );
		$this->redirect( 'POST', '/barrio/v1/seo/redirects', '/giro-b', '/giro-c', 302 );
		$this->assertSame( 400, $this->redirect( 'POST', '/barrio/v1/seo/redirects', '/giro-c', home_url( '/giro-a' ), 301 )->get_status(), 'Through other redirects too.' );
		$this->assertSame( 201, $this->redirect( 'POST', '/barrio/v1/seo/redirects', '/giro-c', 'https://example.net/giro-a', 301 )->get_status(), 'Another site ends the chain.' );

		$this->assertSame( 201, $first->get_status() );
		$this->assertSame( 400, $this->redirect( 'POST', '/barrio/v1/seo/redirects', '/caf%E9', '/caffe/', 301 )->get_status(), 'Bytes that are not UTF-8 are refused, not a database error.' );
		$this->assertSame( 400, $this->redirect( 'POST', '/barrio/v1/seo/redirects', '/promo', '/promo?utm_source=sito', 301 )->get_status(), 'A request with a query string falls back on the redirect of its path.' );
		$this->redirect( 'POST', '/barrio/v1/seo/redirects', '/query-b', '/query-a', 301 );
		$this->assertSame( 400, $this->redirect( 'POST', '/barrio/v1/seo/redirects', '/query-a', '/query-b?x=1', 301 )->get_status(), 'Through other redirects too.' );

		$swap = $this->redirect( 'POST', '/barrio/v1/seo/redirects', '/solo-x', '/solo-y', 301 );
		$this->assertSame( 200, $this->redirect( 'PUT', "/barrio/v1/seo/redirects/{$swap->get_data()['id']}", '/solo-y', '/solo-x', 301 )->get_status(), 'The saved version of the same redirect does not count.' );
	}

	public function test_redirects_go_out_and_come_back_in_csv(): void {
		$changed = 0;
		add_action(
			'barrio_seo_changed',
			static function () use ( &$changed ): void {
				++$changed;
			}
		);
		$this->redirect( 'POST', '/barrio/v1/seo/redirects', '/vecchio', '/nuovo', 301, '=SUM(A1)' );

		$export = $this->rest( 'GET', '/barrio/v1/seo/redirects/export' )->get_data();
		$this->assertSame( 'redirects-' . wp_date( 'Y-m-d' ) . '.csv', $export['name'] );
		$this->assertSame( "\u{FEFF}From,To,Type,Note\n/vecchio,/nuovo,301,'=SUM(A1)\n", $export['csv'], 'With the BOM for Excel, and no formula.' );

		// Da Excel in italiano: punto e virgola, un URL intero, celle tra virgolette, una nota su due righe.
		$csv      = "\u{FEFF}Da;A;Tipo;Nota\r\n"
			. "/vecchio;/nuovissimo;;\r\n"
			. "https://vecchio-sito.example/chi-siamo/;/about/;308;\"Dal vecchio sito; pagina 2\"\r\n"
			. ";;;\r\n"
			. "/chiuso;;410;'=1+1\r\n"
			. "/chi-siamo;/altro;301;\r\n"
			. "/a;/b;303;\r\n"
			. "/giro-a;/giro-b;301;\"riga 1\r\nriga 2\"\r\n"
			. "/giro-b;/giro-a;301;\r\n"
			. "/senza;nuova;301;\r\n";
		$expected = [
			'created' => 3,
			'updated' => 1,
			'errors'  => [
				[ 6, '/chi-siamo', 'Same source as row 3.' ],
				[ 7, '/a', 'Type is not one of 301, 302, 307, 308, and 410.' ],
				[ 9, '/giro-b', 'The destination leads back to the source through other redirects.' ],
				[ 10, '/senza', 'The destination must start with / or with http:// or https://.' ],
			],
		];
		$report   = static fn( array $data ): array => [
			'created' => $data['created'],
			'updated' => $data['updated'],
			'errors'  => array_map( static fn( array $error ): array => array_values( $error ), $data['errors'] ),
		];

		$preview = $this->rest( 'POST', '/barrio/v1/seo/redirects/import', [ 'csv' => $csv ] );
		$this->assertSame( $expected, $report( $preview->get_data() ), 'Rows count as in the spreadsheet, the empty one too.' );
		$this->assertSame( [ 1, '/nuovo', 1 ], [ RedirectRepository::count(), RedirectRepository::find( '/vecchio' )['target'] ?? null, $changed ], 'The preview writes nothing.' );

		$import = $this->rest(
			'POST',
			'/barrio/v1/seo/redirects/import',
			[
				'csv'   => $csv,
				'apply' => true,
			]
		);
		$this->assertSame( $expected, $report( $import->get_data() ) );
		$this->assertSame( 2, $changed, 'Once for the whole file.' );
		$saved = static function ( string $source ): array {
			$redirect = RedirectRepository::find( $source );
			return [ $redirect['target'], $redirect['code']->value, $redirect['note'] ];
		};
		$this->assertSame( [ '/nuovissimo', 301, null ], $saved( '/vecchio' ), 'The row replaces the whole redirect; without a type, a 301.' );
		$this->assertSame( [ '/about/', 308, 'Dal vecchio sito; pagina 2' ], $saved( '/chi-siamo' ) );
		$this->assertSame( [ null, 410, '=1+1' ], $saved( '/chiuso' ) );
		$this->assertSame( [ '/giro-b', 301, "riga 1\r\nriga 2" ], $saved( '/giro-a' ) );
		$this->assertSame( 4, RedirectRepository::count() );

		// Un'esportazione si reimporta uguale.
		$again = $this->rest(
			'POST',
			'/barrio/v1/seo/redirects/import',
			[
				'csv'   => $this->rest( 'GET', '/barrio/v1/seo/redirects/export' )->get_data()['csv'],
				'apply' => true,
			]
		)->get_data();
		$this->assertSame( [ 0, 4, [] ], [ $again['created'], $again['updated'], $again['errors'] ] );
		$this->assertSame( [ '/giro-b', 301, "riga 1\r\nriga 2" ], $saved( '/giro-a' ) );
		$this->assertSame( [ null, 410, '=1+1' ], $saved( '/chiuso' ) );
		// Senza i nomi delle colonne la prima riga è già un redirect.
		$bare = $this->rest( 'POST', '/barrio/v1/seo/redirects/import', [ 'csv' => "/senza-testata,/arrivo\nhttps://example.org/altro,/arrivo" ] )->get_data();
		$this->assertSame( [ 2, [] ], [ $bare['created'], $bare['errors'] ] );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertSame( 403, $this->rest( 'GET', '/barrio/v1/seo/redirects/export' )->get_status() );
		$this->assertSame( 403, $this->rest( 'POST', '/barrio/v1/seo/redirects/import', [ 'csv' => $csv ] )->get_status() );
	}

	// Ogni riga sono alcune query, due volte con l'anteprima: un file più lungo si divide.
	public function test_a_csv_of_more_than_5000_redirects_is_refused_before_reading_them(): void {
		$csv = static fn( int $rows ): string => "Source,Destination,Type,Note\n" . str_repeat( "/a,/b,999,\n", $rows );
		// Al tetto si legge: righe non valide, che non cercano niente nel database.
		$this->assertCount( 5000, $this->rest( 'POST', '/barrio/v1/seo/redirects/import', [ 'csv' => $csv( 5000 ) ] )->get_data()['errors'] );
		$over = $this->rest(
			'POST',
			'/barrio/v1/seo/redirects/import',
			[
				'csv'   => $csv( 5001 ),
				'apply' => true,
			]
		);
		$this->assertSame( [ 400, 'barrio_redirects_too_many' ], [ $over->get_status(), $over->as_error()->get_error_code() ] );
		$this->assertSame( 0, RedirectRepository::count() );
	}

	public function test_the_sitemap_counts_are_those_of_the_sitemap_of_wordpress(): void {
		// Un sito che chiede di non essere indicizzato: il core non registra i provider della sitemap.
		update_option( 'blog_public', '0' );
		Settings::save( [ 'index' => [ 'archives' => [ 'author' => [ 'index' => false ] ] ] ] );
		$GLOBALS['wp_sitemaps'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- la sitemap del core, da ricreare.

		$before = array_map( 'get_object_vars', $this->rest( 'GET', '/barrio/v1/seo/settings/sitemap' )->get_data()['counts'] );

		self::factory()->post->create();
		update_post_meta( self::factory()->post->create(), '_barrio_seo_index', 'noindex' );
		self::factory()->post->create( [ 'post_password' => 'segreto' ] );
		$after  = $this->rest( 'GET', '/barrio/v1/seo/settings/sitemap' )->get_data();
		$counts = array_map( 'get_object_vars', $after['counts'] );

		$this->assertSame( ( $before['post_types']['post'] ?? 0 ) + 1, $counts['post_types']['post'], 'Neither noindex nor protected contents.' );
		$this->assertArrayNotHasKey( 'author', $counts['archives'], 'Authors only with their archives indexed.' );
		$this->assertSame( array_sum( array_map( 'array_sum', $counts ) ), $after['total'] );

		require_once ABSPATH . 'wp-admin/includes/file.php';
		$data = Admin::data( [] )['seo'];
		$this->assertFalse( $data['sitemap']['enabled'], 'WordPress does not publish it, but the counts are what it will contain.' );
		$this->assertFalse( $data['robots']['file'] );
	}

	public function test_generate_with_ai_refuses_an_address_that_is_not_an_address(): void {
		$this->assertSame( 400, $this->rest( 'POST', '/barrio/v1/seo/generate', [ 'url' => str_repeat( 'a', 2049 ) ] )->get_status() );
	}

	public function test_the_dashboard_counts_indexed_contents_without_description_and_redirects(): void {
		$with = self::factory()->post->create();
		update_post_meta( $with, '_barrio_seo_description', 'Una descrizione.' );
		self::factory()->post->create();
		update_post_meta( self::factory()->post->create(), '_barrio_seo_index', 'noindex' );
		self::factory()->post->create( [ 'post_status' => 'draft' ] );
		self::factory()->post->create( [ 'post_type' => 'page' ] );
		RedirectRepository::create( '/a', '/b', RedirectCode::MovedPermanently );

		$stats = fn(): array => $this->rest( 'GET', '/barrio/v1/seo/stats' )->get_data();
		$this->assertSame(
			[
				'indexed'             => 3,
				'without_description' => 2,
				'redirects'           => 1,
			],
			$stats()
		);
		update_post_meta( self::factory()->post->create(), '_barrio_seo_description', 'Un’altra.' );
		RedirectRepository::create( '/c', '/d', RedirectCode::MovedPermanently );
		$this->assertSame( [ 4, 2, 2 ], array_values( $stats() ), 'Up to date after a change.' );

		$index = Settings::get()['index'];
		Settings::save( [ 'index' => [ 'post_types' => [ 'post' => $index['archives']['date'] ] + $index['post_types'] ] + $index ] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		update_post_meta( $with, '_barrio_seo_index', 'index' );
		$this->assertSame( [ 2, 1, 2 ], array_values( $stats() ), 'In a noindex type only what is indexed by hand.' );
	}

	public function test_a_source_that_would_become_the_home_page_is_rejected(): void {
		$save = fn( string $source ): array => array_intersect_key( $this->redirect( 'POST', '/barrio/v1/seo/redirects', $source, '/nuova/', 301 )->get_data(), array_flip( [ 'source', 'message' ] ) );

		$this->assertSame( [ 'source' => '/a' ], $save( '//a' ) );
		$this->assertSame( [ 'source' => '/a/b' ], $save( '//a/b' ) );
		foreach ( [ 'https://altro.example', 'https://altro.example/', '//', '#sezione' ] as $source ) {
			$this->assertSame( [ 'message' ], array_keys( $save( $source ) ), $source );
		}
		$this->assertSame( [ 'source' => '/' ], $save( '/' ) );
		RedirectRepository::delete( (int) RedirectRepository::find( '/' )['id'] );
		$this->assertSame( [ 'source' => '/' ], $save( 'HTTP://Example.org' ), 'The home page of this site.' );
	}

	public function test_in_a_subfolder_the_source_has_the_folder(): void {
		$home   = static fn(): string => 'http://example.org/blog';
		add_filter( 'pre_option_home', $home );
		$status = fn( string $source ): int => $this->redirect( 'POST', '/barrio/v1/seo/redirects', $source, '/blog/nuova/', 301 )->get_status();
		foreach ( [ '/old-page', '/', '/blogger/a', 'http://example.org/' ] as $source ) {
			$this->assertSame( 400, $status( $source ), $source );
		}
		foreach ( [ '/blog/old-page', '/blog?p=9', 'http://example.org/blog/' ] as $source ) {
			$this->assertSame( 201, $status( $source ), $source );
		}
		$this->assertSame( '/blog', Admin::data( [] )['seo']['base'] );
	}

	public function test_the_schema_preview_uses_the_organization_being_written_and_the_company_details(): void {
		update_option(
			'barrio_company',
			[
				'name'    => 'Pizzeria da Mario',
				'phone'   => '+39 011 123456',
				'address' => [ 'street' => 'Via Roma 1' ],
			]
		);
		$organization = [ 'type' => 'Restaurant' ] + Settings::get()['organization'];

		$node = $this->rest(
			'POST',
			'/barrio/v1/seo/settings/schema',
			[
				'organization' => $organization,
				'description'  => 'Pizza a Torino.',
			]
		)->get_data();

		$this->assertSame( [ 'Restaurant', 'Pizzeria da Mario', '+39 011 123456', 'Pizza a Torino.' ], [ $node['@type'], $node['name'], $node['telephone'], $node['description'] ] );
		$this->assertSame( [], get_option( 'barrio_seo' ), 'Nothing is saved.' );
		$this->assertSame( 400, $this->rest( 'POST', '/barrio/v1/seo/settings/schema', [ 'organization' => [ 'type' => 'Pizzeria' ] + $organization ] )->get_status() );
	}

	public function test_with_another_seo_plugin_only_redirects_and_data_are_left(): void {
		$post = self::factory()->post->create( [ 'post_title' => 'Interna' ] );
		update_post_meta( $post, '_barrio_seo_index', 'noindex' );
		$count = fn(): int => ( (array) $this->rest( 'GET', '/barrio/v1/seo/settings/sitemap' )->get_data()['counts']['post_types'] )['post'] ?? 0;
		$this->assertSame( 0, $count() );
		$this->assertNull( Admin::data( [] )['seo']['rival'] );

		$output = [
			'pre_get_document_title'            => [ Head::class, 'title' ],
			'wp_robots'                         => [ Head::class, 'robots' ],
			'wp_head'                           => [ Head::class, 'print' ],
			'wp_sitemaps_posts_query_args'      => [ Sitemaps::class, 'posts' ],
			'wp_sitemaps_taxonomies_query_args' => [ Sitemaps::class, 'terms' ],
			'wp_sitemaps_add_provider'          => [ Sitemaps::class, 'provider' ],
			'parse_request'                     => [ Llms::class, 'serve' ],
		];
		foreach ( $output as $hook => $callback ) {
			$this->assertNotFalse( has_filter( $hook, $callback ), $hook );
			remove_all_filters( $hook );
		}
		remove_all_actions( 'barrio_seo_loaded' );
		// Come con un altro plugin, che si riconosce da una costante: in un test resterebbe definita.
		add_filter( 'barrio_seo_output', '__return_false' );
		Module::start();
		foreach ( $output as $hook => $callback ) {
			$this->assertFalse( has_filter( $hook, $callback ), $hook );
		}
		$this->assertNotFalse( has_action( 'template_redirect', [ Redirects::class, 'run' ] ) );
		$this->assertArrayNotHasKey( 'seo', Launch::steps() );
		$this->assertSame( [], Admin::data( [] )['seo']['llms'] );

		$this->assertSame( 0, $count(), 'The counts and hbSitemap are still those of the module.' );
		$this->assertFalse( has_filter( 'wp_sitemaps_posts_query_args', [ Sitemaps::class, 'posts' ] ), 'Only for the time of the count.' );

		add_filter( 'barrio_seo_output', '__return_true', 11 );
		Module::start();
		$this->assertNotFalse( has_action( 'wp_head', [ Head::class, 'print' ] ), 'The filter has the last word.' );
	}

	public function test_the_launch_step_needs_default_texts_and_the_organization(): void {
		$this->assertFalse( Launch::steps()['seo'] );

		$image = self::factory()->attachment->create();
		update_option( 'barrio_company', [ 'name' => 'Pizzeria da Mario' ] );
		Settings::save(
			[
				'default_image' => $image,
				'organization'  => [ 'logo' => $image ] + Settings::get()['organization'],
			]
		);
		$this->assertFalse( Launch::steps()['seo'], 'The default description is missing.' );

		Settings::save(
			[
				'texts' => [
					'en' => [
						'default_description'      => 'Pizza in Turin.',
						'organization_description' => '',
						'llms_intro'               => '',
					],
				],
			]
		);
		$this->assertTrue( Launch::steps()['seo'] );

		update_option( 'barrio_company', [] );
		$this->assertFalse( Launch::steps()['seo'], 'The name is missing.' );
		Modules::set( 'company', false );
		$this->assertTrue( Launch::steps()['seo'], 'Without Company details there is nowhere to write the name.' );
	}

	public function test_the_admin_data_lists_pages_first_then_the_other_types_and_the_taxonomies(): void {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$types = Admin::data( [] )['seo']['types'];

		$this->assertSame( [ 'page', 'post' ], array_slice( array_column( $types, 'name' ), 0, 2 ) );
		$this->assertNotContains( 'attachment', array_column( $types, 'name' ) );
		$this->assertSame( 'wp/v2/categories', array_column( $types, 'rest', 'name' )['category'] );
		$this->assertSame( 'taxonomies', end( $types )['group'] );
	}

	/** @param array<string, mixed> $params */
	private function rest( string $method, string $route, array $params = [] ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_body_params( $params );
		}
		return rest_do_request( $request );
	}

	private function redirect( string $method, string $route, string $source, string $target, int $code, string $note = '' ): WP_REST_Response {
		return $this->rest(
			$method,
			$route,
			[
				'source' => $source,
				'target' => $target,
				'code'   => $code,
				'note'   => $note,
			]
		);
	}
}
