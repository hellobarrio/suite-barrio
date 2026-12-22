<?php

namespace BarrioSuite\Tests\Integration;

use BarrioSuite\Database\Db;
use BarrioSuite\Seo\Llms;
use BarrioSuite\Seo\Meta;
use BarrioSuite\Seo\Module;
use BarrioSuite\Seo\RedirectCode;
use BarrioSuite\Seo\Redirects;
use BarrioSuite\Seo\Repository\RedirectRepository;
use BarrioSuite\Seo\Schema;
use BarrioSuite\Seo\Settings;
use DOMDocument;
use DOMXPath;
use WP_Sitemaps;
use WP_UnitTestCase;

// L'output del modulo SEO nel sito: head, JSON-LD, sitemap, redirect e llms.txt.
final class SeoOutputTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		// Le regole di tassonomie e post type si aggiungono solo con i permalink già attivi.
		$this->set_permalink_structure( '/%postname%/' );
		create_initial_taxonomies();
		register_post_type(
			'project',
			[
				'label'       => 'Projects',
				'public'      => true,
				'has_archive' => true,
			]
		);
		flush_rewrite_rules();
		Module::register_meta();
		// Come add_theme_support( 'title-tag' ), che dopo wp_loaded è troppo tardi.
		$GLOBALS['_wp_theme_features']['title-tag'] = true; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		update_option( 'blogname', 'Pizzeria & Forno' );
		update_option( 'blogdescription', 'Pizza a Torino' );
		Settings::save( [ 'texts' => [ 'en' => [ 'default_description' => 'Pizza napoletana a Torino.' ] ] ] );
	}

	public function tear_down(): void {
		unregister_post_type( 'project' );
		unset( $GLOBALS['_wp_theme_features']['title-tag'] );
		parent::tear_down();
	}

	public function test_every_kind_of_page_has_one_title_description_robots_and_canonical(): void {
		$author = self::factory()->user->create(
			[
				'role'          => 'author',
				'user_nicename' => 'mario',
			]
		);
		$news   = self::factory()->category->create( [ 'name' => 'News' ] );
		$tag    = self::factory()->tag->create( [ 'name' => 'Forno' ] );
		$post   = self::factory()->post->create(
			[
				'post_title'    => 'Ciao mondo',
				'post_author'   => $author,
				'post_category' => [ $news ],
				'tags_input'    => [ 'Forno' ],
				'post_date'     => '2026-03-10 10:00:00',
			]
		);
		self::factory()->post->create(
			[
				'post_category' => [ $news ],
				'post_date'     => '2026-03-11 10:00:00',
			]
		);
		update_post_meta( $post, '_barrio_seo_title', 'Ciao da Torino' );
		$page    = self::factory()->post->create(
			[
				'post_type'  => 'page',
				'post_title' => 'Chi siamo',
			]
		);
		$project = self::factory()->post->create(
			[
				'post_type'  => 'project',
				'post_title' => 'Forno a legna',
			]
		);
		update_option( 'posts_per_page', 1 );
		$category = (string) get_term_link( $news );
		$home     = home_url( '/' );
		// Senza un titolo SEO la home ha quello di WordPress: "Nome – Motto".
		$front = 'Pizzeria & Forno – Pizza a Torino';

		// URL => [ <title>, canonical (null = nessuna), og:type ].
		$pages = [
			$home                                   => [ $front, $home, 'website' ],
			get_permalink( $page )                  => [ 'Chi siamo — Pizzeria & Forno', get_permalink( $page ), 'website' ],
			get_permalink( $post )                  => [ 'Ciao da Torino — Pizzeria & Forno', get_permalink( $post ), 'article' ],
			get_permalink( $project )               => [ 'Forno a legna — Pizzeria & Forno', get_permalink( $project ), 'website' ],
			get_post_type_archive_link( 'project' ) => [ 'Projects — Pizzeria & Forno', get_post_type_archive_link( 'project' ), 'website' ],
			$category                               => [ 'News — Pizzeria & Forno', $category, 'website' ],
			"{$category}page/2/"                    => [ 'News — Page 2 — Pizzeria & Forno', "{$category}page/2/", 'website' ],
			get_term_link( $tag )                   => [ 'Forno — Pizzeria & Forno', get_term_link( $tag ), 'website' ],
			get_author_posts_url( $author )         => [ get_the_author_meta( 'display_name', $author ) . ' — Pizzeria & Forno', get_author_posts_url( $author ), 'website' ],
			get_year_link( 2026 )                   => [ '2026 — Pizzeria & Forno', get_year_link( 2026 ), 'website' ],
			home_url( '/?s=pizza' )                 => [ 'Search results for “pizza” — Pizzeria & Forno', null, null ],
			home_url( '/non-esiste/' )              => [ 'Page not found — Pizzeria & Forno', null, null ],
		];
		foreach ( $pages as $url => [ $title, $canonical, $type ] ) {
			$this->assert_head( (string) $url, $title, $canonical ? (string) $canonical : null, $type );
		}

		// Home e pagina degli articoli come pagine.
		$blog = self::factory()->post->create(
			[
				'post_type'  => 'page',
				'post_title' => 'Blog',
			]
		);
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $page );
		update_option( 'page_for_posts', $blog );
		$this->assert_head( $home, $front, $home, 'website' );
		$this->assertSame( $front, Meta::home_title(), 'The preview of the editor.' );
		update_post_meta( $page, '_barrio_seo_title', 'Pizza a legna' );
		$this->assert_head( $home, 'Pizza a legna — Pizzeria & Forno', $home, 'website' );
		$this->assert_head( (string) get_permalink( $blog ), 'Blog — Pizzeria & Forno', (string) get_permalink( $blog ), 'website' );
		// Uno script di WooCommerce che nei test non trova i suoi: il primo che lo stampa riceve l'avviso.
		unset( $this->caught_doing_it_wrong['WP_Scripts::add'] );
	}

	public function test_title_order_separator_and_meta_description(): void {
		$long = self::factory()->post->create(
			[
				'post_excerpt' => '',
				'post_content' => '<!-- wp:paragraph --><p>' . str_repeat( 'Forno a legna ', 20 ) . '[gallery]</p><!-- /wp:paragraph -->',
			]
		);
		$own  = self::factory()->post->create( [ 'post_excerpt' => 'Fish &amp; <b>chips</b>' ] );
		$safe = self::factory()->post->create(
			[
				'post_excerpt'  => 'Il segreto della casa.',
				'post_password' => 'pizza',
			]
		);

		$description = Meta::post( get_post( $long ) )['description'];
		$this->assertLessThanOrEqual( 160, mb_strlen( $description ) );
		$this->assertStringEndsWith( 'legna Forno…', $description, 'Cut without breaking a word.' );
		$this->assertSame( 'Fish & chips', Meta::post( get_post( $own ) )['description'] );
		$this->assertSame( 'Pizza napoletana a Torino.', Meta::post( get_post( $safe ) )['description'], 'Protected content never leaks.' );

		Settings::save(
			[
				'title' => [
					'separator' => '|',
					'order'     => 'site_page',
				],
			]
		);
		$this->assertSame( 'Pizzeria & Forno | Blog | Page 3', Meta::document_title( 'Blog', 3 ) );
		$this->assertSame( 'Pizzeria & Forno', Meta::document_title( 'Pizzeria & Forno' ), 'The site name only once.' );
	}

	public function test_robots_inherit_from_the_type_and_a_meta_overrides_them(): void {
		$page  = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$other = self::factory()->post->create( [ 'post_type' => 'page' ] );
		Settings::save(
			[
				'index' => [
					'post_types' => [
						'page' => [
							'index'  => false,
							'follow' => true,
						],
					],
					'taxonomies' => [],
					'archives'   => Settings::get()['index']['archives'],
				],
			]
		);
		update_post_meta( $other, '_barrio_seo_index', 'index' );
		update_post_meta( $other, '_barrio_seo_follow', 'nofollow' );

		$this->assertSame( 'max-image-preview:large, noindex', $this->robots( (string) get_permalink( $page ) ) );
		$this->assertSame( 'max-image-preview:large, nofollow', $this->robots( (string) get_permalink( $other ) ) );
		$this->assertSame( 0, $this->head( (string) get_permalink( $page ) )->query( '//script[@type="application/ld+json"]' )->length, 'No graph on noindex pages.' );

		// I siti nati prima di WordPress 6.4 hanno ancora le pagine degli allegati.
		$attachment = get_post( self::factory()->attachment->create() );
		$this->assertSame( [ false, true ], [ Meta::post( $attachment )['index'], Meta::post( $attachment )['follow'] ], 'Attachment pages are noindex unless chosen.' );
		Settings::save(
			[
				'index' => [
					'post_types' => [
						'attachment' => [
							'index'  => true,
							'follow' => true,
						],
					],
				] + Settings::get()['index'],
			]
		);
		$this->assertTrue( Meta::post( $attachment )['index'] );
	}

	public function test_the_json_ld_graph(): void {
		update_option(
			'barrio_company',
			[
				'name'  => 'Pizzeria da Mario',
				'phone' => '+39 011 123456',
			]
		);
		Settings::save(
			[
				'organization' => [
					'offers' => [
						'name'     => 'Menu',
						'currency' => 'EUR',
						'items'    => [
							[
								'type'         => 'Product',
								'name'         => 'Margherita',
								'description'  => '',
								'category'     => '',
								'url'          => '',
								'image'        => 0,
								'price'        => 0,
								'availability' => 'InStock',
							],
						],
					],
				] + Settings::get()['organization'],
			]
		);
		$parent  = self::factory()->post->create(
			[
				'post_type'  => 'page',
				'post_title' => 'Servizi',
			]
		);
		$child   = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_title'  => 'Progetti',
				'post_parent' => $parent,
			]
		);
		$visible = self::factory()->post->create(
			[
				'post_type'  => 'project',
				'post_title' => 'Forno',
			]
		);
		$hidden  = self::factory()->post->create( [ 'post_type' => 'project' ] );
		self::factory()->post->create(
			[
				'post_type'     => 'project',
				'post_password' => 'x',
			]
		);
		update_post_meta( $hidden, '_barrio_seo_index', 'noindex' );
		update_post_meta( $child, '_barrio_seo_collection', 'project' );
		update_post_meta( $child, '_barrio_seo_keywords', [ 'forni', 'torino' ] );

		$scripts = $this->head( (string) get_permalink( $child ) )->query( '//script[@type="application/ld+json"]' );
		$this->assertSame( 1, $scripts->length );
		$graph = json_decode( (string) $scripts->item( 0 )?->textContent, true )['@graph'];
		$this->assertSame( [ 'Organization', 'WebSite', 'CollectionPage', 'BreadcrumbList' ], array_column( $graph, '@type' ) );

		[ $business, , $page, $breadcrumb ] = $graph;
		$this->assertSame( [ 'Pizzeria da Mario', '+39 011 123456', 0, 'https://schema.org/InStock' ], [ $business['name'], $business['telephone'], $business['hasOfferCatalog']['itemListElement'][0]['price'], $business['hasOfferCatalog']['itemListElement'][0]['availability'] ] );
		$this->assertArrayNotHasKey( 'address', $business, 'Empty fields stay out.' );
		$this->assertSame( [ null, 'en-US' ], [ $page['keywords'] ?? null, $page['inLanguage'] ], 'The keywords are not printed.' );
		$this->assertSame( [ get_permalink( $visible ) ], array_column( $page['mainEntity']['itemListElement'], 'url' ), 'Only indexable, unprotected items.' );
		$this->assertSame( [ 'Pizzeria & Forno', 'Servizi', 'Progetti' ], array_column( $breadcrumb['itemListElement'], 'name' ) );
		$this->assertSame( $page['breadcrumb']['@id'], $breadcrumb['@id'] );
	}

	public function test_the_posts_page_is_a_collection_without_the_dates_of_the_page(): void {
		[ $blog, $about ] = array_map(
			static fn( string $title ): int => self::factory()->post->create(
				[
					'post_type'  => 'page',
					'post_title' => $title,
				]
			),
			[ 'Blog', 'Chi siamo' ]
		);
		$page             = function ( string $url ): array {
			$graph = json_decode( (string) $this->head( $url )->query( '//script[@type="application/ld+json"]' )->item( 0 )?->textContent, true )['@graph'];
			return [ $graph[2]['@type'] ?? null, isset( $graph[2]['datePublished'] ) ];
		};
		update_option( 'page_for_posts', $blog );

		$this->assertSame( [ 'WebPage', true ], $page( (string) get_permalink( $blog ) ), 'With the latest posts on the home page the option is left over: a page.' );
		$this->assertSame( [ 'CollectionPage', false ], $page( home_url( '/' ) ) );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $about );
		$this->assertSame( [ 'CollectionPage', false ], $page( (string) get_permalink( $blog ) ) );
		$this->assertSame( [ 'WebPage', true ], $page( home_url( '/' ) ) );
	}

	public function test_the_sitemap_has_only_indexable_unprotected_content(): void {
		$cat       = self::factory()->category->create();
		$public    = self::factory()->post->create( [ 'post_category' => [ $cat ] ] );
		$noindex   = self::factory()->post->create( [ 'post_category' => [ $cat ] ] );
		$protected = self::factory()->post->create( [ 'post_password' => 'x' ] );
		$hidden    = self::factory()->category->create();
		self::factory()->post->create( [ 'post_category' => [ $hidden ] ] );
		$page = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$kept = self::factory()->post->create( [ 'post_type' => 'page' ] );
		update_post_meta( $noindex, '_barrio_seo_index', 'noindex' );
		update_term_meta( $hidden, '_barrio_seo_index', 'noindex' );
		update_post_meta( $kept, '_barrio_seo_index', 'index' );
		set_post_format( $public, 'aside' );
		Settings::save(
			[
				'index' => [
					'post_types' => [
						'page' => [
							'index'  => false,
							'follow' => true,
						],
					],
					'taxonomies' => [],
					'archives'   => [
						'author' => [
							'index'  => false,
							'follow' => true,
						],
						'date'   => Settings::get()['index']['archives']['date'],
					],
				],
			]
		);

		$registry = wp_sitemaps_get_server()->registry;
		$posts    = array_column( $registry->get_provider( 'posts' )->get_url_list( 1, 'post' ), 'loc' );
		$this->assertContains( get_permalink( $public ), $posts );
		$this->assertNotContains( get_permalink( $noindex ), $posts );
		$this->assertNotContains( get_permalink( $protected ), $posts );
		$pages = array_column( $registry->get_provider( 'posts' )->get_url_list( 1, 'page' ), 'loc' );
		$this->assertSame( [ home_url( '/' ), get_permalink( $kept ) ], $pages, 'In a noindex type only what is indexed by hand.' );
		$this->assertNotContains( get_page_link( $page ), $pages );
		$terms = array_column( $registry->get_provider( 'taxonomies' )->get_url_list( 1, 'category' ), 'loc' );
		$this->assertContains( get_term_link( $cat ), $terms );
		$this->assertNotContains( get_term_link( $hidden ), $terms );
		$this->assertSame( [], $registry->get_provider( 'taxonomies' )->get_url_list( 1, 'post_format' ), 'The archives of the formats repeat the posts.' );

		$sitemaps = new WP_Sitemaps();
		$sitemaps->register_sitemaps();
		$this->assertNull( $sitemaps->registry->get_provider( 'users' ), 'No authors with noindex author archives.' );
	}

	public function test_redirects_run_on_the_frontend(): void {
		RedirectRepository::create( '/vecchia', '/nuova', RedirectCode::MovedPermanently );
		RedirectRepository::create( '/promo?id=1', 'https://example.org/', RedirectCode::Found );
		RedirectRepository::create( '/caffè', '/bar?menu=1', RedirectCode::TemporaryRedirect );
		RedirectRepository::create( '/chiuso', null, RedirectCode::Gone );
		RedirectRepository::create( '/contatti-old', '/contatti/#form', RedirectCode::MovedPermanently );

		$this->assertSame( [ '/nuova', 301 ], $this->redirect( '/vecchia/' ) );
		$this->assertSame( [ '/nuova?utm_source=x', 301 ], $this->redirect( '/vecchia?utm_source=x' ), 'The query goes to the target.' );
		$this->assertSame( [ 'https://example.org/', 302 ], $this->redirect( '/promo?id=1' ), 'An exact match with the query keeps the target.' );
		$this->assertSame( [ '/bar?menu=1&a=b', 307 ], $this->redirect( '/caff%C3%A8?a=b' ) );
		$this->assertNull( $this->redirect( '/Vecchia' ) );
		$this->assertSame( [ '/contatti/?fbclid=abc#form', 301 ], $this->redirect( '/contatti-old?fbclid=abc' ), 'The query goes before the fragment.' );
		$this->assertNull( $this->redirect( '/caf%E9' ), 'Bytes that are not UTF-8 are a 404, not an exception of the database.' );
		$this->assertNull( $this->redirect( '/%ff?a=b' ) );

		$status = 0;
		add_filter(
			'status_header',
			static function ( string $header, int $code ) use ( &$status ): string {
				$status = $code;
				return $header;
			},
			10,
			2
		);
		$page = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'chiuso',
			]
		);
		$this->go_to( (string) get_permalink( $page ) );
		$_SERVER['REQUEST_URI'] = '/chiuso/';
		Redirects::run();
		$this->assertSame( 410, $status );
		$this->assertTrue( is_404(), 'A 410 shows the 404 template, even for an existing page.' );
		$this->assertSame( [ false, false ], [ has_action( 'template_redirect', 'redirect_canonical' ), has_action( 'template_redirect', 'wp_old_slug_redirect' ) ], 'WordPress does not guess another content with a similar slug.' );
	}

	public function test_an_error_of_the_database_skips_the_redirects_and_the_site_stays_up(): void {
		global $wpdb;
		RedirectRepository::create( '/vecchia', '/nuova', RedirectCode::MovedPermanently );
		$suppress = $wpdb->suppress_errors();
		add_filter( 'query', static fn( string $query ): string => str_contains( $query, Db::table( 'redirects' ) ) ? 'SELECT broken' : $query );
		$this->assertNull( $this->redirect( '/vecchia' ) );
		$wpdb->suppress_errors( $suppress );
	}

	public function test_a_changed_url_gets_a_301_without_chains_or_loops(): void {
		$parent = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'chi-siamo',
			]
		);
		$child  = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_name'   => 'team',
				'post_parent' => $parent,
			]
		);
		$rename = static fn( string $slug ) => wp_update_post(
			[
				'ID'        => $parent,
				'post_name' => $slug,
			]
		);

		$rename( 'about' );
		$this->assertSame(
			[
				'/chi-siamo'      => '/about/',
				'/chi-siamo/team' => '/about/team/',
			],
			$this->redirects(),
			'To the real URL, without a second redirect for the slash.'
		);
		$this->assertTrue( RedirectRepository::find( '/chi-siamo' )['is_auto'] ?? false );

		$rename( 'storia' );
		$this->assertSame( '/storia/', $this->redirects()['/chi-siamo'], 'A→B→C becomes A→C.' );
		$this->assertSame( '/storia/', $this->redirects()['/about'] );

		$rename( 'chi-siamo' );
		$redirects = $this->redirects();
		$this->assertArrayNotHasKey( '/chi-siamo', $redirects, 'The page is back at its old URL.' );
		$this->assertSame( [ '/about', '/storia' ], array_keys( array_filter( $redirects, static fn( ?string $to ): bool => '/chi-siamo/' === $to ) ) );

		$moved = self::factory()->post->create( [ 'post_name' => 'bozza' ] );
		wp_update_post(
			[
				'ID'          => $moved,
				'post_status' => 'draft',
				'post_name'   => 'bozza-2',
			]
		);
		wp_trash_post( $child );
		$this->assertArrayNotHasKey( '/bozza', $this->redirects(), 'Unpublished content has no new URL.' );

		$term = self::factory()->category->create( [ 'slug' => 'news' ] );
		wp_update_term( $term, 'category', [ 'slug' => 'novita' ] );
		$this->assertSame( '/category/novita/', $this->redirects()['/category/news'] );

		Settings::save( [ 'auto_redirects' => false ] );
		$rename( 'altro' );
		$this->assertArrayNotHasKey( '/chi-siamo', $this->redirects() );
	}

	public function test_a_changed_url_also_moves_the_redirects_written_by_hand(): void {
		$page = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'promo',
			]
		);
		RedirectRepository::create( '/promo-1', '/promo', RedirectCode::MovedPermanently );
		RedirectRepository::create( '/promo-2', home_url( '/promo/' ), RedirectCode::Found );
		RedirectRepository::create( '/promo-3', 'https://example.net/promo/', RedirectCode::MovedPermanently );
		wp_update_post(
			[
				'ID'        => $page,
				'post_name' => 'offerte',
			]
		);
		$this->assertSame(
			[
				'/promo'   => '/offerte/',
				'/promo-1' => '/offerte/',
				'/promo-2' => '/offerte/',
				'/promo-3' => 'https://example.net/promo/',
			],
			$this->redirects(),
			'With or without the slash and as a full URL; another site stays.'
		);
	}

	public function test_a_page_published_on_a_freed_url_removes_the_automatic_redirect(): void {
		$old = self::factory()->post->create(
			[
				'post_type' => 'page',
				'post_name' => 'servizi',
			]
		);
		wp_update_post(
			[
				'ID'        => $old,
				'post_name' => 'servizi-2024',
			]
		);
		RedirectRepository::create( '/promo', '/servizi-2024/', RedirectCode::Found );
		$this->assertSame( '/servizi-2024/', $this->redirects()['/servizi'] );

		$changed = did_action( 'barrio_seo_changed' );
		foreach ( [ 'servizi', 'promo' ] as $slug ) {
			$draft = self::factory()->post->create(
				[
					'post_type'   => 'page',
					'post_name'   => $slug,
					'post_status' => 'draft',
				]
			);
			wp_update_post(
				[
					'ID'          => $draft,
					'post_status' => 'publish',
				]
			);
		}

		$this->assertSame( [ '/promo' => '/servizi-2024/' ], $this->redirects(), 'A redirect written by hand stays.' );
		$this->assertSame( $changed + 1, did_action( 'barrio_seo_changed' ) );
	}

	public function test_llms_txt_lists_only_the_menus_of_the_theme_and_indexed_pages(): void {
		$item = static fn( int $menu, int $page ) => wp_update_nav_menu_item(
			$menu,
			0,
			[
				'menu-item-object-id' => $page,
				'menu-item-object'    => 'page',
				'menu-item-type'      => 'post_type',
				'menu-item-status'    => 'publish',
			]
		);
		$page = static fn( string $title ): int => self::factory()->post->create(
			[
				'post_type'  => 'page',
				'post_title' => $title,
			]
		);
		$main = (int) wp_create_nav_menu( 'Principale' );
		$old  = (int) wp_create_nav_menu( 'Vecchio tema' );
		$item( $main, $page( 'Contatti' ) );
		$item( $old, $page( 'Offerte 2019' ) );
		$hidden = $page( 'Area riservata' );
		update_post_meta( $hidden, '_barrio_seo_index', 'noindex' );
		$item( $main, $hidden );
		// Il core lascia valide le voci verso pagine private o in bozza.
		foreach ( [ 'private', 'draft' ] as $status ) {
			$item(
				$main,
				self::factory()->post->create(
					[
						'post_type'   => 'page',
						'post_status' => $status,
						'post_title'  => "Pagina {$status}",
					]
				)
			);
		}
		$cat = self::factory()->category->create( [ 'name' => 'Categoria nascosta' ] );
		update_term_meta( $cat, '_barrio_seo_index', 'noindex' );
		wp_update_nav_menu_item(
			$main,
			0,
			[
				'menu-item-object-id' => $cat,
				'menu-item-object'    => 'category',
				'menu-item-type'      => 'taxonomy',
				'menu-item-status'    => 'publish',
			]
		);
		set_theme_mod( 'nav_menu_locations', [ 'primary' => $main ] );
		Settings::save(
			[
				'llms' => [
					'post_types' => [ 'page' => 'exclude' ],
					'taxonomies' => [],
				],
			]
		);

		$text = Llms::build( false );
		$this->assertStringContainsString( "## Navigation\n\n**Principale:** [Contatti](", $text );
		$this->assertStringNotContainsString( 'Vecchio tema', $text, 'A menu without a location is not in the site.' );
		$this->assertStringNotContainsString( 'Area riservata', $text );
		$this->assertStringNotContainsString( 'Pagina', $text, 'Neither private nor draft.' );
		$this->assertStringNotContainsString( 'Categoria nascosta', $text );
	}

	public function test_llms_txt_never_has_protected_or_noindex_content(): void {
		$cat = self::factory()->category->create(
			[
				'name'        => 'Pizze',
				'description' => 'Le nostre pizze.',
			]
		);
		self::factory()->post->create(
			[
				'post_title'    => 'Margherita',
				'post_content'  => 'Pomodoro e mozzarella.',
				'post_category' => [ $cat ],
			]
		);
		self::factory()->post->create(
			[
				'post_title'    => 'Segreta',
				'post_content'  => 'La ricetta segreta.',
				'post_password' => 'x',
			]
		);
		$noindex = self::factory()->post->create(
			[
				'post_title'   => 'Interna',
				'post_content' => 'Solo per lo staff.',
			]
		);
		update_post_meta( $noindex, '_barrio_seo_index', 'noindex' );
		self::factory()->post->create(
			[
				'post_type'  => 'page',
				'post_title' => 'Contatti',
			]
		);
		Settings::save(
			[
				'llms'  => [
					'post_types' => [
						'page'    => 'links',
						'project' => 'exclude',
					],
					'taxonomies' => [ 'post_tag' => 'exclude' ],
				],
				'texts' => [
					'en' => [
						'default_description' => '',
						'llms_intro'          => 'La pizzeria di Mario.',
					],
				],
			]
		);

		$full = Llms::build( true );
		$this->assertStringStartsWith( "# Pizzeria & Forno\n\n> " . home_url( '/' ) . "\n\nLa pizzeria di Mario.\n\n", $full );
		$this->assertStringContainsString( "Pomodoro e mozzarella.\n\n**Date:** ", $full );
		$this->assertStringContainsString( '**Categories:** Pizze', $full );
		$this->assertStringContainsString( '- [Contatti](' . get_permalink( get_page_by_path( 'contatti' ) ) . ")\n", $full );
		$this->assertStringContainsString( '- [Pizze](' . get_term_link( $cat ) . ') — Le nostre pizze.', $full );
		foreach ( [ 'segreta', 'Segreta', 'Interna', 'staff', '## Tags', '## Projects' ] as $hidden ) {
			$this->assertStringNotContainsString( $hidden, $full );
		}

		$this->assertSame( Llms::get( false ), Llms::get( false ) );
		$this->assertSame( [ home_url( '/' ) . ' ' . BARRIO_SUITE_VERSION ], array_keys( get_transient( 'barrio_seo_llms' ) ), 'One copy per site address and version.' );
		self::factory()->post->create();
		$this->assertFalse( get_transient( 'barrio_seo_llms' ), 'A changed content empties the cache.' );

		global $wpdb;
		Llms::flush();
		$queries = $wpdb->num_queries;
		Llms::flush();
		$this->assertSame( $queries, $wpdb->num_queries, 'An empty cache costs no query (clean_post_cache, clean_term_cache).' );
	}

	public function test_llms_txt_has_only_the_links_of_other_types_unless_chosen(): void {
		self::factory()->post->create(
			[
				'post_type'    => 'project',
				'post_title'   => 'Forno nuovo',
				'post_content' => 'Il testo riservato del progetto.',
			]
		);
		$full = Llms::build( true );
		$this->assertStringContainsString( "## Projects\n\n- [Forno nuovo](", $full );
		$this->assertStringNotContainsString( 'riservato', $full );

		Settings::save(
			[
				'llms' => [
					'post_types' => [ 'project' => 'include' ],
					'taxonomies' => [],
				],
			]
		);
		$this->assertStringContainsString( 'Il testo riservato del progetto.', Llms::build( true ) );
	}

	public function test_text_hidden_from_an_anonymous_visitor_is_not_published(): void {
		$paragraph = static fn( string $text, string $attributes = '' ): string => "<!-- wp:paragraph {$attributes}--><p>{$text}</p><!-- /wp:paragraph -->";
		$hidden    = self::factory()->post->create(
			[
				'post_content' => $paragraph( 'Il listino riservato.', '{"metadata":{"blockVisibility":false}} ' ) . $paragraph( 'La pizza "napoletana" -- da noi.' ),
				'post_excerpt' => '',
			]
		);
		$members   = self::factory()->post->create(
			[
				'post_content' => 'Il corso per gli iscritti.',
				'post_excerpt' => '',
			]
		);
		// Come i plugin per iscritti: chi non ha un account vede un invito.
		add_filter(
			'the_content',
			static fn( string $content ): string => get_the_ID() === $members && ! is_user_logged_in() ? '<p>Iscriviti per leggere.</p>' : $content
		);
		wp_set_current_user( self::factory()->user->create() );
		$user = get_current_user_id();

		$heads = '';
		foreach ( [ $hidden, $members ] as $id ) {
			$heads .= $this->head( (string) get_permalink( $id ) )->document->saveHTML();
		}
		$files = Llms::get( false )['text'] . Llms::get( true )['text'];
		foreach ( [ $heads, $files ] as $text ) {
			$this->assertStringNotContainsString( 'listino riservato', $text, 'Hidden in the editor.' );
			$this->assertStringNotContainsString( 'corso per gli iscritti', $text, 'Hidden by a plugin, also when a member asks first.' );
			$this->assertStringContainsString( 'Iscriviti per leggere.', $text );
			$this->assertStringContainsString( 'da noi.', $text );
		}
		$this->assertSame( $user, get_current_user_id() );
	}

	public function test_the_description_comes_from_the_text_as_written_without_running_forms_and_shortcodes(): void {
		$runs = 0;
		add_shortcode(
			'conta',
			static function () use ( &$runs ): string {
				++$runs;
				return 'Uscita dello shortcode.';
			}
		);
		register_block_type(
			'test/elenco',
			[
				'render_callback' => static function () use ( &$runs ): string {
					++$runs;
					return '<p>Uscita del blocco.</p>';
				},
			]
		);
		// Un pulsante di condivisione, e un filtro che gira una volta sola.
		add_filter( 'the_content', static fn( string $content ): string => "<p>Condividi</p>{$content}" );
		$once = static function ( string $content ) use ( &$once ): string {
			remove_filter( 'the_content', $once );
			return "{$content}<p>Una volta.</p>";
		};
		add_filter( 'the_content', $once );
		$post = self::factory()->post->create_and_get(
			[
				'post_content' => '<!-- wp:paragraph --><p>Pane "fresco"...</p><!-- /wp:paragraph --><!-- wp:test/elenco /-->[conta]',
				'post_excerpt' => '',
			]
		);
		$this->go_to( (string) get_permalink( $post ) );

		$this->assertSame( 'Pane "fresco"...', Meta::current()['description'], 'As written, like in the panel of the editor.' );
		$this->assertSame( 0, $runs );
		$this->assertSame( 10, has_filter( 'the_content', $once ), 'The page still has the filters that run once.' );

		// Un blocco che si rompe fuori dalla sua pagina non rompe il sito.
		add_filter( 'the_content', static fn() => throw new \Error( 'Fuori dalla pagina.' ) );
		ob_start();
		$this->assertSame( 'Pizza napoletana a Torino.', Meta::current()['description'] );
		$this->assertSame( '', ob_get_clean() );
		$this->assertFalse( doing_filter( 'the_content' ) );
		unregister_block_type( 'test/elenco' );
		remove_shortcode( 'conta' );
	}

	public function test_the_organization_is_a_local_business_only_with_an_address(): void {
		$type = static fn(): array => array_intersect_key( Schema::organization( [ 'geo' => [ 'latitude' => 45.07, 'longitude' => 7.68 ] ] + Settings::get()['organization'], home_url( '/' ), '' ), array_flip( [ '@type', 'geo' ] ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- leggibile in una riga.
		update_option( 'barrio_company', [ 'name' => 'Associazione' ] );
		$this->assertSame( [ '@type' => 'Organization' ], $type() );
		update_option(
			'barrio_company',
			[
				'address' => [
					'street'   => 'Via Roma 1',
					'locality' => 'Torino',
				],
			]
		);
		$this->assertSame( [ '@type', 'geo' ], array_keys( $type() ) );
		$this->assertSame( 'LocalBusiness', $type()['@type'] );
	}

	public function test_an_untitled_content_has_a_name_in_the_breadcrumb(): void {
		$post   = self::factory()->post->create( [ 'post_title' => '' ] );
		$script = $this->head( (string) get_permalink( $post ) )->query( '//script[@type="application/ld+json"]' )->item( 0 );
		$graph  = json_decode( (string) $script?->textContent, true )['@graph']; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- del DOM.
		$this->assertSame( [ 'Pizzeria & Forno', get_permalink( $post ) ], array_column( end( $graph )['itemListElement'], 'name' ) );
	}

	public function test_the_sitemap_keeps_the_conditions_of_other_plugins(): void {
		[ $sold, $kept, $noindex ] = self::factory()->post->create_many( 3 );
		$news                      = self::factory()->category->create();
		foreach ( [ $sold, $kept, $noindex ] as $id ) {
			update_post_meta( $id, 'stato', $sold === $id ? 'venduto' : 'in vendita' );
			wp_set_post_categories( $id, [ $news ] );
		}
		update_post_meta( $noindex, '_barrio_seo_index', 'noindex' );
		update_post_meta( $kept, '_barrio_seo_index', 'index' );
		$urls = static fn(): array => array_column( wp_sitemaps_get_server()->registry->get_provider( 'posts' )->get_url_list( 1, 'post' ), 'loc' );
		$add  = static function ( array $args ): void {
			add_filter( 'wp_sitemaps_posts_query_args', static fn( array $now ): array => $args + $now, 5 );
		};

		$add( [ 'meta_query' => [ [ 'key' => 'stato', 'value' => 'in vendita' ] ] ] ); // phpcs:ignore WordPress.DB.SlowDBQuery, WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( [ get_permalink( $kept ) ], $urls() );
		$index = Settings::get()['index'];
		Settings::save( [ 'index' => [ 'post_types' => [ 'post' => [ 'index' => false, 'follow' => true ] ] ] + $index ] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( [ get_permalink( $kept ) ], $urls(), 'In a noindex type too.' );
		Settings::save( [ 'index' => $index ] );

		$add( [ 'post__not_in' => [ $kept ] ] ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
		$this->assertSame( [], $urls() );
		$add( [ 'post__in' => [ $noindex, $sold ], 'meta_query' => [], 'post__not_in' => [] ] ); // phpcs:ignore WordPress.DB.SlowDBQuery, WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound, WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
		$this->assertSame( [ get_permalink( $sold ) ], $urls(), 'WordPress ignores post__not_in with post__in.' );
	}

	public function test_a_home_redirect_leaves_the_other_requests_to_wordpress(): void {
		RedirectRepository::create( '/', '/it/', RedirectCode::Found );
		$post = self::factory()->post->create();
		// Come WP_Sitemaps: go_to() rimette i soli parametri di partenza.
		$GLOBALS['wp']->add_query_var( 'sitemap' );
		$this->assertSame( [ '/it/', 302 ], $this->redirect( '/' ) );
		$this->assertSame( [ '/it/?utm_source=x', 302 ], $this->redirect( '/?utm_source=x' ) );
		foreach ( [ '/?s=ciao', "/?p={$post}", "/?p={$post}&preview=true", '/?feed=rss2', '/?sitemap=index' ] as $uri ) {
			$this->assertNull( $this->redirect( $uri ), $uri );
		}
	}

	public function test_a_query_string_matches_however_it_is_written(): void {
		// Come le salva l'admin (RestRedirects::save()) e come le salvava prima della 1.0.0, senza decodificare la query.
		RedirectRepository::create( Redirects::path( '/quad?a[]=1' ), '/nuova', RedirectCode::MovedPermanently );
		RedirectRepository::create( Redirects::path( '/q?u=caffè' ), '/bar', RedirectCode::MovedPermanently );
		RedirectRepository::create( '/vecchia?u=caff%C3%A8', '/bar', RedirectCode::MovedPermanently );
		foreach ( [ '/quad?a[]=1', '/quad?a%5B%5D=1' ] as $uri ) {
			$this->assertSame( [ '/nuova', 301 ], $this->redirect( $uri ), $uri );
		}
		foreach ( [ '/q?u=caffè', '/q?u=caff%C3%A8', '/vecchia?u=caff%C3%A8' ] as $uri ) {
			$this->assertSame( [ '/bar', 301 ], $this->redirect( $uri ), $uri );
		}
		RedirectRepository::create( '/listino', '/menu/', RedirectCode::MovedPermanently );
		$this->assertSame( [ '/menu/?q=%E9', 301 ], $this->redirect( '/listino?q=%E9' ), 'Bytes that are not UTF-8 stay as they are.' );
	}

	public function test_a_product_added_to_the_cart_is_not_added_again_by_the_redirect(): void {
		RedirectRepository::create( '/tavolo', '/tavolo-rovere/', RedirectCode::MovedPermanently );
		RedirectRepository::create( '/negozio', 'https://shop.example/', RedirectCode::Found );
		$this->assertSame( [ '/tavolo-rovere/?add-to-cart=20', 301 ], $this->redirect( '/tavolo?add-to-cart=20' ) );

		do_action( 'woocommerce_add_to_cart' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- l'azione di WooCommerce.
		$this->assertSame( [ '/tavolo-rovere/', 301 ], $this->redirect( '/tavolo?add-to-cart=20' ) );
		$this->assertSame( [ '/tavolo-rovere/?quantity=2&utm_source=x', 301 ], $this->redirect( '/tavolo?add-to-cart=20&quantity=2&utm_source=x' ) );
		$this->assertSame( [ 'https://shop.example/?add-to-cart=20', 302 ], $this->redirect( '/negozio?add-to-cart=20' ), 'Another site has its own cart.' );
	}

	public function test_saving_a_page_reads_the_pages_below_only_when_their_address_changes(): void {
		$page             = static fn( string $slug, int $above = 0 ): int => self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_name'    => $slug,
				'post_parent'  => $above,
				'post_content' => 'Il testo di una pagina.',
			]
		);
		[ $docs, $other ] = [ $page( 'docs' ), $page( 'altra' ) ];
		$child            = $page( 'guida', $docs );
		$leaf             = $page( 'avvio', $child );
		$save             = static function ( array $change ) use ( $docs ): array {
			wp_cache_flush();
			$queries = 0;
			$count   = static function ( string $query ) use ( &$queries ): string {
				$queries += str_contains( $query, 'post_parent IN' ) ? 1 : 0;
				return $query;
			};
			add_filter( 'query', $count );
			wp_update_post( [ 'ID' => $docs ] + $change );
			remove_filter( 'query', $count );
			return [ $queries, (bool) wp_cache_get( $docs, 'posts' ) ];
		};
		$this->assertSame( [ 0, true ], $save( [ 'post_title' => 'Documentazione' ] ) );
		$this->assertFalse( wp_cache_get( $other, 'posts' ), 'The other pages are not loaded, with their text.' );

		$save( [ 'post_name' => 'manuale' ] );
		$this->assertSame(
			[
				'/docs'             => '/manuale/',
				'/docs/guida'       => '/manuale/guida/',
				'/docs/guida/avvio' => '/manuale/guida/avvio/',
			],
			$this->redirects()
		);
		$this->assertSame( [ false, false ], [ wp_cache_get( $other, 'posts' ), wp_cache_get( $leaf, 'posts' ) ], 'Nor the text of the pages that move.' );
	}

	public function test_a_new_content_or_term_on_a_freed_url_removes_the_automatic_redirect(): void {
		$term = self::factory()->category->create( [ 'slug' => 'offerte' ] );
		wp_update_term( $term, 'category', [ 'slug' => 'promozioni' ] );
		foreach ( [ 'programmata', 'importata' ] as $slug ) {
			$page = self::factory()->post->create(
				[
					'post_type' => 'page',
					'post_name' => $slug,
				]
			);
			wp_update_post(
				[
					'ID'        => $page,
					'post_name' => "{$slug}-2024",
				]
			);
		}
		$this->assertSame( [ '/category/offerte', '/importata', '/programmata' ], array_keys( $this->redirects() ) );

		self::factory()->category->create( [ 'slug' => 'offerte' ] );
		$scheduled = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_name'   => 'programmata',
				'post_status' => 'future',
				'post_date'   => '2099-01-01 10:00:00',
			]
		);
		$this->assertArrayHasKey( '/programmata', $this->redirects(), 'Until it is published.' );
		wp_publish_post( $scheduled );
		wp_insert_post(
			[
				'post_type'   => 'page',
				'post_title'  => 'Importata',
				'post_name'   => 'importata',
				'post_status' => 'publish',
			]
		);
		$this->assertSame( [], $this->redirects() );
	}

	public function test_an_error_in_the_automatic_redirects_does_not_stop_the_save(): void {
		// Il percorso della sesta pagina supera i 768 caratteri di source.
		$ids = [];
		for ( $i = 1; $i <= 6; $i++ ) {
			$ids[] = self::factory()->post->create(
				[
					'post_type'   => 'page',
					'post_name'   => str_repeat( (string) $i, 150 ),
					'post_parent' => end( $ids ) ?: 0,
				]
			);
		}
		$log   = (string) ini_set( 'error_log', '/dev/null' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- l'errore atteso finisce nel log.
		$saved = wp_update_post(
			[
				'ID'        => $ids[0],
				'post_name' => 'breve',
			]
		);
		ini_set( 'error_log', $log ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		$this->assertSame( $ids[0], $saved );
		$this->assertSame( 'breve', get_post( $ids[0] )->post_name );
		$this->assertCount( 5, $this->redirects(), 'The others are there.' );
	}

	public function test_llms_txt_forgets_a_content_as_soon_as_it_is_noindex(): void {
		$post = self::factory()->post->create( [ 'post_title' => 'Margherita' ] );
		$this->assertStringContainsString( 'Margherita', Llms::get( true )['text'] );
		update_post_meta( $post, '_barrio_seo_index', 'noindex' );
		$this->assertStringNotContainsString( 'Margherita', Llms::get( true )['text'] );
	}

	public function test_llms_full_has_500_terms_at_most(): void {
		$limits = [];
		add_filter(
			'get_terms_args',
			static function ( array $args ) use ( &$limits ): array {
				if ( [ 'post_tag' ] === (array) $args['taxonomy'] && 'ids' !== $args['fields'] ) {
					$limits[] = $args['number'];
				}
				return $args;
			}
		);
		Llms::build( true );
		$this->assertSame( [ 500 ], $limits );
	}

	// L'head di un URL: un solo title, description, robots e canonical, e Open Graph coerente.
	private function assert_head( string $url, string $title, ?string $canonical, ?string $type ): void {
		$head  = $this->head( $url );
		$count = static fn( string $xpath ): int => $head->query( $xpath )->length;
		$value = static fn( string $xpath ): ?string => $head->query( $xpath )->item( 0 )?->nodeValue;

		$this->assertSame( 1, $count( '//title' ), $url );
		$this->assertSame( $title, $value( '//title' ), $url );
		$this->assertSame( 1, $count( '//meta[@name="robots"]' ), $url );
		$this->assertSame( null === $canonical ? 0 : 1, $count( '//meta[@name="description"]' ), $url );
		$this->assertSame( null === $canonical ? 0 : 1, $count( '//link[@rel="canonical"]' ), $url );
		$this->assertSame( $canonical, $value( '//link[@rel="canonical"]/@href' ), $url );
		$this->assertSame( $canonical, $value( '//meta[@property="og:url"]/@content' ), $url );
		$this->assertSame( $type, $value( '//meta[@property="og:type"]/@content' ), $url );
		$this->assertSame( $value( '//meta[@name="description"]/@content' ), $value( '//meta[@property="og:description"]/@content' ), $url );
		if ( null !== $canonical ) {
			$this->assertSame( 'Pizzeria & Forno', $value( '//meta[@property="og:site_name"]/@content' ), $url );
			$this->assertSame( 'en_US', $value( '//meta[@property="og:locale"]/@content' ), $url );
		}
	}

	private function head( string $url ): DOMXPath {
		$this->go_to( $url );
		ob_start();
		wp_head();
		$html = (string) ob_get_clean();
		$dom  = new DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( '<!doctype html><html><head><meta charset="utf-8">' . $html . '</head></html>' );
		libxml_clear_errors();
		return new DOMXPath( $dom );
	}

	private function robots( string $url ): ?string {
		return $this->head( $url )->query( '//meta[@name="robots"]/@content' )->item( 0 )?->nodeValue;
	}

	/** @return array{string, int}|null Destinazione e codice del redirect, senza uscire. */
	private function redirect( string $request_uri ): ?array {
		$redirect = null;
		$capture  = static function ( string $location, int $status ) use ( &$redirect ): bool {
			$redirect = [ $location, $status ];
			return false;
		};
		add_filter( 'wp_redirect', $capture, 10, 2 );
		$_SERVER['REQUEST_URI'] = $request_uri;
		Redirects::run();
		remove_filter( 'wp_redirect', $capture );
		return $redirect;
	}

	/** @return array<string, string|null> Sorgente => destinazione. */
	private function redirects(): array {
		global $wpdb;
		return array_column( $wpdb->get_results( "SELECT source, target FROM {$wpdb->prefix}barrio_redirects ORDER BY source", ARRAY_A ), 'target', 'source' );
	}
}
