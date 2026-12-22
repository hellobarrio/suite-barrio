<?php

namespace BarrioSuite\Tests\Integration;

use BarrioSuite\Admin;
use BarrioSuite\Agents\Abilities;
use BarrioSuite\Agents\Changes;
use BarrioSuite\Agents\Log;
use BarrioSuite\Agents\Module;
use BarrioSuite\Chatbot\SourceRepository;
use BarrioSuite\Columns\Cells;
use BarrioSuite\Columns\DateStorage;
use BarrioSuite\Columns\Filters;
use BarrioSuite\Columns\Format;
use BarrioSuite\Columns\ListScreen;
use BarrioSuite\Columns\Sources;
use BarrioSuite\Database\Db;
use BarrioSuite\Roles;
use BarrioSuite\Seo\Module as Seo;
use WP_Error;
use WP_Hook;
use WP_Query;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

// L'estensione barrio-suite-acf (caricata da tests/bootstrap.php): le colonne e gli Agenti AI. Gira solo con ACF
// (WP_ACF), nelle righe della CI con i plugin di terzi; nelle altre la suite prova che senza ACF non dà errori. I campi
// si registrano in codice, come acf_add_local_field_group(), e i valori si salvano come li salva il form di ACF. Il
// ripetitore e i blocchi ci sono solo con ACF PRO (WP_ACF=advanced-custom-fields-pro/acf.php).
final class AcfTest extends WP_UnitTestCase {

	/** @var array<string, WP_Hook> */
	private array $hooks;

	// Il server REST di prima: quello dei libri non ha i meta del SEO, che i test dopo si aspettano.
	private ?WP_REST_Server $server = null;

	public function set_up(): void {
		parent::set_up();
		if ( ! function_exists( 'acf_add_local_field_group' ) ) {
			$this->markTestSkipped( 'Needs ACF (WP_ACF=advanced-custom-fields/acf.php).' );
		}
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		// I filtri dei dati dei blocchi: ACF li aggiunge alla prima chiamata, e la fine di quel test li toglie.
		acf_get_instance( 'ACF_Local_Meta' )->__construct();
		$this->hooks  = array_map( static fn( WP_Hook $hook ): WP_Hook => clone $hook, $GLOBALS['wp_filter'] );
		$this->server = $GLOBALS['wp_rest_server'] ?? null;
		register_post_type(
			'book',
			[
				'public'       => true,
				'label'        => 'Books',
				'show_in_rest' => true,
			]
		);
		register_taxonomy(
			'genre',
			'book',
			[
				'label'   => 'Genres',
				'show_ui' => true,
			]
		);
		$this->group(
			'book',
			[ 'post_type', '==', 'book' ],
			[
				'subtitle'  => [
					'type'     => 'text',
					'required' => 1,
				],
				'pages'     => [ 'type' => 'number' ],
				'published' => [ 'type' => 'date_picker' ],
				'arrived'   => [ 'type' => 'date_time_picker' ],
				'available' => [ 'type' => 'true_false' ],
				'cover'     => [
					'type'    => 'select',
					'choices' => [
						'paper' => 'Paper',
						'ebook' => 'E-book',
					],
				],
				'topics'    => [
					'type'    => 'checkbox',
					'choices' => [
						'news'   => 'News',
						'events' => 'Events',
						1        => 'One',
					],
				],
				'site'      => [ 'type' => 'url' ],
				'shop'      => [ 'type' => 'link' ],
				'place'     => [ 'type' => 'google_map' ],
				'photo'     => [ 'type' => 'image' ],
				'related'   => [ 'type' => 'relationship' ],
				'shelf'     => [
					'type'       => 'taxonomy',
					'taxonomy'   => 'genre',
					'field_type' => 'checkbox',
				],
				'main'      => [
					'type'       => 'taxonomy',
					'taxonomy'   => 'genre',
					'field_type' => 'select',
				],
				'editor'    => [ 'type' => 'user' ],
				'chapters'  => [
					'type'       => 'repeater',
					'sub_fields' => [
						[
							'key'      => 'field_book_chapters_title',
							'name'     => 'title',
							'label'    => 'Title',
							'type'     => 'text',
							'required' => 1,
						],
						[
							'key'   => 'field_book_chapters_secret',
							'name'  => 'secret',
							'label' => 'Secret',
							'type'  => 'password',
						],
					],
				],
				'code'      => [ 'type' => 'password' ],
				'details'   => [
					'type'       => 'group',
					'sub_fields' => [
						[
							'key'   => 'field_book_details_isbn',
							'name'  => 'isbn',
							'label' => 'ISBN',
							'type'  => 'text',
						],
					],
				],
				''          => [ 'type' => 'tab' ],
			]
		);
		$this->group( 'template', [ 'page_template', '==', 'templates/wide.php' ], [ 'banner' => [ 'type' => 'text' ] ] );
		$this->group( 'statuses', [ 'post_status', '==', 'draft' ], [ 'note' => [ 'type' => 'textarea' ] ] );
		$this->group( 'genres', [ 'taxonomy', '==', 'genre' ], [ 'color' => [ 'type' => 'color_picker' ] ] );
		$this->group( 'off', [ 'post_type', '==', 'book' ], [ 'old' => [ 'type' => 'text' ] ], false );
	}

	public function tear_down(): void {
		foreach ( [ 'acf/hero', 'acf/faq' ] as $block ) {
			if ( function_exists( 'acf_remove_block_type' ) && acf_get_block_type( $block ) ) {
				acf_remove_block_type( $block );
				unregister_block_type( $block );
			}
		}
		if ( function_exists( 'acf_reset_local' ) ) {
			acf_reset_local();
			$GLOBALS['wp_filter'] = $this->hooks; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- gli hook di prima del test.
			// Fuori dai test del core WordPress non li toglie, e i test dopo (BlocksTest) li vedrebbero.
			unregister_taxonomy( 'genre' );
			unregister_post_type( 'book' );
			unregister_taxonomy( 'collana' );
			if ( post_type_exists( 'libro' ) ) {
				unregister_post_type( 'libro' );
			}
			$GLOBALS['wp_rest_server'] = $this->server; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- il server REST di WordPress.
		}
		unset( $_GET['barrio_filter'] );
		set_current_screen( 'front' );
		parent::tear_down();
		self::flush_cache();
		wp_roles()->for_site();
	}

	public function test_the_fields_of_the_groups_of_the_list_are_its_columns(): void {
		$sources = Sources::get( 'post/book' );
		$columns = array_map(
			static fn( array $source ): array => [ $source['format'], $source['meta'] ?? null, $source['group'] ],
			array_filter( $sources, static fn( string $key ): bool => str_starts_with( $key, 'acf_field_book_' ), ARRAY_FILTER_USE_KEY )
		);
		$book    = static fn( Format $format, ?string $meta ): array => [ $format, $meta, 'ACF — Book' ];

		$this->assertSame(
			[
				'acf_field_book_subtitle'  => $book( Format::Text, 'subtitle' ),
				'acf_field_book_pages'     => $book( Format::Number, 'pages' ),
				'acf_field_book_published' => $book( Format::Date, 'published' ),
				'acf_field_book_arrived'   => $book( Format::Date, 'arrived' ),
				'acf_field_book_available' => $book( Format::Boolean, 'available' ),
				'acf_field_book_cover'     => $book( Format::Choices, 'cover' ),
				'acf_field_book_topics'    => $book( Format::Choices, 'topics' ),
				'acf_field_book_site'      => $book( Format::Link, 'site' ),
				'acf_field_book_shop'      => $book( Format::Link, null ),
				'acf_field_book_place'     => $book( Format::Text, null ),
				'acf_field_book_photo'     => $book( Format::Image, 'photo' ),
				'acf_field_book_related'   => $book( Format::Posts, 'related' ),
				'acf_field_book_shelf'     => $book( Format::Terms, 'shelf' ),
				'acf_field_book_main'      => $book( Format::Terms, 'main' ),
				'acf_field_book_editor'    => $book( Format::Users, 'editor' ),
				'acf_field_book_chapters'  => $book( Format::Count, 'chapters' ),
			],
			$columns,
			'Without passwords, layout fields and the inactive group.'
		);
		$this->assertSame( 'Pages', $sources['acf_field_book_pages']['label'] );
		$this->assertSame( DateStorage::Compact, $sources['acf_field_book_published']['storage'] ?? null );
		$this->assertSame( DateStorage::DateTime, $sources['acf_field_book_arrived']['storage'] ?? null );
		$this->assertSame(
			[
				'news'   => 'News',
				'events' => 'Events',
				1        => 'One',
			],
			$sources['acf_field_book_topics']['choices'] ?? null
		);
		$this->assertSame( [ false, true ], [ $sources['acf_field_book_cover']['multiple'] ?? null, $sources['acf_field_book_topics']['multiple'] ?? null ] );
		$this->assertSame( [ 'genre', true ], [ $sources['acf_field_book_shelf']['taxonomy'] ?? null, $sources['acf_field_book_shelf']['multiple'] ?? null ] );
		$this->assertFalse( $sources['acf_field_book_main']['multiple'] ?? null );
	}

	public function test_a_group_is_in_the_lists_of_the_objects_of_its_rules(): void {
		$groups = static fn( string $list_key ): array => array_values( array_unique( array_column( array_filter( Sources::get( $list_key ), static fn( string $key ): bool => str_starts_with( $key, 'acf_' ), ARRAY_FILTER_USE_KEY ), 'group' ) ) );

		$this->assertEqualsCanonicalizing( [ 'ACF — Book', 'ACF — Statuses' ], $groups( 'post/book' ) );
		$this->assertEqualsCanonicalizing( [ 'ACF — Template', 'ACF — Statuses' ], $groups( 'post/page' ), 'A rule on one object counts for the whole list: a template is a page.' );
		$this->assertSame( [ 'ACF — Statuses' ], $groups( 'post/post' ) );
		$this->assertSame( [], $groups( 'term/genre' ), 'Only the lists of contents.' );

		$this->group(
			'either',
			[ 'post_type', '==', 'post' ],
			[ 'summary' => [ 'type' => 'text' ] ],
			true,
			[ [ 'taxonomy', '==', 'genre' ] ]
		);

		$this->assertEqualsCanonicalizing( [ 'ACF — Statuses', 'ACF — Either' ], $groups( 'post/post' ), 'Each set of rules counts on its own.' );
	}

	public function test_the_values_are_those_saved_by_acf(): void {
		$book = self::factory()->post->create( [ 'post_type' => 'book' ] );
		update_field( 'field_book_subtitle', 'Un sottotitolo', $book );
		update_field( 'field_book_topics', [ 'news', 'events' ], $book );
		update_field(
			'field_book_place',
			[
				'address' => 'Piazza Duomo, Alba',
				'lat'     => 44.7,
				'lng'     => 8.03,
			],
			$book
		);
		$value = static fn( string $list_key, string $key, int $id ): mixed => ( Sources::get( $list_key )[ $key ]['value'] )( $id );

		$this->assertSame( 'Un sottotitolo', $value( 'post/book', 'acf_field_book_subtitle', $book ) );
		$this->assertSame( [ 'news', 'events' ], $value( 'post/book', 'acf_field_book_topics', $book ) );
		$this->assertSame( 'Piazza Duomo, Alba', $value( 'post/book', 'acf_field_book_place', $book ), 'The address of a map.' );
		$this->assertNull( $value( 'post/book', 'acf_field_book_place', self::factory()->post->create( [ 'post_type' => 'book' ] ) ) );
		$this->assertSame( 'News, Events', Cells::html( Sources::get( 'post/book' )['acf_field_book_topics'], [ 'news', 'events' ] ) );
	}

	public function test_the_acf_columns_sort_and_filter_on_their_meta(): void {
		$romance = self::factory()->term->create(
			[
				'taxonomy' => 'genre',
				'name'     => 'Romanzi',
			]
		);
		$poetry  = self::factory()->term->create( [ 'taxonomy' => 'genre' ] );
		$values  = [
			[
				'pages'     => '120',
				'published' => '20260115',
				'available' => 1,
				'cover'     => 'paper',
				'topics'    => [ 'news', 'events' ],
				'shelf'     => [ (string) $romance, (string) $poetry ],
				'main'      => (string) $romance,
			],
			[
				'pages'     => '80',
				'published' => '20251231',
				'available' => 0,
				'cover'     => 'ebook',
				'topics'    => [ 'events' ],
				'shelf'     => [ (string) $poetry ],
				'main'      => (string) $poetry,
			],
			[],
		];
		$books   = [];
		foreach ( $values as $fields ) {
			$books[] = self::factory()->post->create( [ 'post_type' => 'book' ] );
			foreach ( $fields as $name => $field ) {
				update_field( "field_book_{$name}", $field, end( $books ) );
			}
		}
		[ $one, $two, $three ] = $books;
		$cases                 = [
			'Number'                   => [ [ 'acf_field_book_pages' => [ 'from' => '100' ] ], [ $one ] ],
			'Date'                     => [ [ 'acf_field_book_published' => [ 'to' => '2025-12-31' ] ], [ $two ] ],
			'Yes'                      => [ [ 'acf_field_book_available' => '1' ], [ $one ] ],
			'No, also without a value' => [ [ 'acf_field_book_available' => '0' ], [ $two, $three ] ],
			'A choice'                 => [ [ 'acf_field_book_cover' => 'ebook' ], [ $two ] ],
			'One of multiple choices'  => [ [ 'acf_field_book_topics' => 'events' ], [ $one, $two ] ],
			'A term of a checkbox'     => [ [ 'acf_field_book_shelf' => (string) $romance ], [ $one ] ],
			'A term of a select'       => [ [ 'acf_field_book_main' => (string) $poetry ], [ $two ] ],
			'Not a term'               => [ [ 'acf_field_book_shelf' => '0' ], $books ],
		];
		foreach ( $cases as $case => [ $filters, $expected ] ) {
			$this->assertEqualsCanonicalizing( $expected, $this->query( $filters ), $case );
		}

		$this->assertSame( [ $two, $one, $three ], $this->query( [], 'acf_field_book_pages' ) );
		$this->assertSame( [ $one, $two, $three ], $this->query( [], 'acf_field_book_published', 'desc' ) );
		$sections = Filters::sections( 'post/book', Sources::get( 'post/book' ), [], [ 'acf_field_book_shelf' => (string) $romance ] );
		$this->assertContains(
			[
				'value' => (string) $romance,
				'label' => 'Romanzi',
			],
			$sections[0]['options'] ?? [],
			'The terms of the taxonomy of the field.'
		);
	}

	public function test_the_ai_reads_the_fields_of_a_type_or_of_a_content(): void {
		$this->agents();
		$pro    = (bool) acf_get_field_type( 'repeater' );
		$draft  = self::factory()->post->create(
			[
				'post_type'   => 'book',
				'post_status' => 'draft',
			]
		);
		$type   = $this->ability( 'content-fields', [ 'type' => 'book' ] );
		$fields = array_column( $type[0]['fields'] ?? [], null, 'name' );

		$this->assertSame( [ 'Book' ], array_column( $type, 'title' ) );
		$this->assertSame( [ 'Book', 'Statuses' ], array_column( $this->ability( 'content-fields', [ 'id' => $draft ] ), 'title' ), 'A content has the groups of its rules.' );
		$this->assertSame(
			[
				'name'     => 'subtitle',
				'label'    => 'Subtitle',
				'type'     => 'text',
				'required' => true,
				'value'    => [ 'type' => [ 'string', 'null' ] ],
			],
			$fields['subtitle'] ?? null
		);
		$this->assertSame(
			[
				'paper' => 'Paper',
				'ebook' => 'E-book',
			],
			$fields['cover']['choices'] ?? null
		);
		$this->assertSame( [ 'string', 'array', 'integer', 'null' ], $fields['cover']['value']['type'] ?? null, 'Standard JSON Schema: ACF writes int.' );
		$this->assertSame( 'A `Ymd` formatted date string.', $fields['published']['value']['description'] ?? null );
		$this->assertSame( [ 'integer', 'null' ], $fields['photo']['value']['type'] ?? null, 'An image is the id of a media.' );
		$this->assertSame( [ 'isbn' ], array_column( $fields['details']['fields'] ?? [], 'name' ), 'A group has its fields, not a value.' );
		$this->assertArrayNotHasKey( 'value', $fields['details'] ?? [] );
		$this->assertArrayNotHasKey( 'code', $fields, 'Passwords stay out.' );
		$this->assertArrayNotHasKey( 'key', $fields['subtitle'] ?? [], 'Contents take the values by name.' );
		$this->assertSame( $pro ? [ 'title' ] : null, isset( $fields['chapters'] ) ? array_column( $fields['chapters']['fields'], 'name' ) : null, 'Without the password inside, without the repeater in ACF free.' );

		acf_add_local_field_group(
			[
				'key'      => 'group_twin',
				'title'    => 'Book',
				'fields'   => [
					[
						'key'   => 'field_twin_isbn',
						'name'  => 'isbn',
						'label' => 'ISBN',
						'type'  => 'text',
					],
				],
				'location' => [
					[
						[
							'param'    => 'post_type',
							'operator' => '==',
							'value'    => 'book',
						],
					],
				],
			]
		);
		$twins = $this->ability( 'content-fields', [ 'type' => 'book' ] );
		$this->assertSame( [ [ 'Book', 'Book' ], [ 'isbn' ] ], [ array_column( $twins, 'title' ), array_column( $twins[1]['fields'] ?? [], 'name' ) ], 'Two groups with the same title are two groups.' );
		$this->assertContains( 'subtitle', array_column( $twins[0]['fields'], 'name' ) );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'contributor' ] ) );
		$this->assertSame( [ 403, 403 ], [ $this->status( $this->ability( 'content-fields', [ 'id' => $draft ] ) ), $this->status( $this->ability( 'content-fields', [] ) ) ] );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$this->assertSame( 403, $this->status( $this->ability( 'content-fields', [ 'type' => 'book' ] ) ) );
	}

	public function test_the_values_go_in_barrio_acf_with_create_and_update_and_are_undone(): void {
		$this->agents();
		$pro    = (bool) acf_get_field_type( 'repeater' );
		$values = [
			'subtitle'  => 'Un sottotitolo',
			'pages'     => 120,
			'published' => '20261224',
			'available' => true,
			'cover'     => 'ebook',
			'topics'    => [ 'news', 'events' ],
			'photo'     => self::factory()->attachment->create( [ 'post_mime_type' => 'image/jpeg' ] ),
		] + ( $pro ? [ 'chapters' => [ [ 'title' => 'Uno' ], [ 'title' => 'Due' ] ] ] : [] ) + [ 'details' => [ 'isbn' => '978-88' ] ];
		$books  = static fn(): int => count(
			get_posts(
				[
					'post_type'   => 'book',
					'post_status' => 'any',
					'fields'      => 'ids',
				]
			)
		);

		$this->assertSame( 'object', Abilities::input( Abilities::rows()['content-create'] )['properties']['barrio_acf']['type'] ?? null );
		$book = $this->ability(
			'content-create',
			[
				'type'       => 'book',
				'title'      => [ 'raw' => 'Il libro' ],
				'barrio_acf' => $values,
			]
		);
		$this->assertSame( $values, array_intersect_key( $book['barrio_acf'], $values ), 'Read as written.' );
		$this->assertSame( [ 'draft', 'Un sottotitolo', '978-88' ], [ $book['status'], get_field( 'subtitle', $book['id'] ), get_field( 'details', $book['id'] )['isbn'] ?? null ], 'Saved as ACF saves it.' );
		update_field( 'field_book_code', 'segreta', $book['id'] );
		$this->assertArrayNotHasKey( 'code', Abilities::current( rest_get_route_for_post( $book['id'] ) )['barrio_acf'] );

		$count  = $books();
		$errors = [
			'Not a field of the content' => [ [ 'code' => 'nuova' ], 'Not ACF fields of this content: code.' ],
			'Not a choice'               => [ [ 'cover' => 'hardback' ], 'barrio_acf[cover] is not one of paper, ebook' ],
			'Not a number'               => [ [ 'pages' => 'tante' ], 'barrio_acf[pages] is not of type number,null.' ],
			'Not the format of a date'   => [ [ 'published' => '2026-12-24' ], 'barrio_acf[published] must be in the format Ymd, like ' ],
			'Not a day of the calendar'  => [ [ 'arrived' => '2026-13-40 10:00:00' ], 'barrio_acf[arrived] must be in the format Y-m-d H:i:s, like ' ],
		];
		foreach ( $errors as $case => [ $wrong, $message ] ) {
			$error = $this->ability(
				'content-create',
				[
					'type'       => 'book',
					'barrio_acf' => $wrong,
				]
			);
			$this->assertStringStartsWith( $message, $error instanceof WP_Error ? $error->get_error_message() : '', $case );
		}
		$this->assertSame( $count, $books(), 'Refused before the content is created.' );

		$this->ability(
			'content-update',
			[
				'type'       => 'book',
				'id'         => $book['id'],
				'barrio_acf' => [
					'subtitle' => 'Un altro',
					'details'  => [ 'isbn' => '979-12' ],
				] + ( $pro ? [ 'chapters' => [ [ 'title' => 'Uno bis' ], [ 'title' => 'Due' ] ] ] : [] ),
			]
		);
		$this->assertSame( 'Un altro', get_field( 'subtitle', $book['id'] ) );
		$this->undo_last();
		$this->assertSame( $values, array_intersect_key( Abilities::current( rest_get_route_for_post( $book['id'] ) )['barrio_acf'], $values ), 'Undone as they were.' );
		$this->assertSame( 'segreta', get_field( 'code', $book['id'] ) );

		$online = self::factory()->post->create( [ 'post_type' => 'book' ] );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'author' ] ) );
		$this->assertNull( barrio_acf_agents_values( [ 'id' => $online ] ), 'Only for who can edit the content.' );
		wp_set_current_user( 0 );
		$this->assertArrayNotHasKey( 'barrio_acf', rest_do_request( new WP_REST_Request( 'GET', rest_get_route_for_post( $online ) ) )->get_data(), 'Not in the public REST API.' );
		$anonymous = new WP_REST_Request( 'POST', rest_get_route_for_post( $online ) );
		$anonymous->set_body_params( [ 'barrio_acf' => [ 'cover' => 'hardback' ] ] );
		$this->assertSame( 401, rest_do_request( $anonymous )->get_status(), 'WordPress validates before the permission: no choices of a field to who cannot edit.' );
	}

	public function test_the_rows_with_a_password_inside_change_but_do_not_move(): void {
		$text   = [
			'name' => 'title',
			'type' => 'text',
		];
		$secret = [
			'name' => 'secret',
			'type' => 'password',
		];
		$rows   = [
			'name'       => 'rows',
			'type'       => 'repeater',
			'sub_fields' => [ $text, $secret ],
		];
		$list   = static fn( string ...$titles ): array => array_map( static fn( string $title ): array => [ 'title' => $title ], $titles );
		$old    = $list( 'A', 'B' );
		$cases  = [
			'Changed in place'      => [ $rows, $old, $list( 'A', 'C' ), false ],
			'Removed'               => [ $rows, $old, $list( 'B' ), true ],
			'Added'                 => [ $rows, $old, $list( 'A', 'B', 'C' ), true ],
			'Swapped'               => [ $rows, $old, $list( 'B', 'A' ), true ],
			'One out, another in'   => [ $rows, $old, $list( 'B', 'C' ), true ],
			'Filled in'             => [ $rows, [], $old, false ],
			'Emptied'               => [ $rows, $old, [], false ],
			'Without a password'    => [ [ 'sub_fields' => [ $text ] ] + $rows, $old, $list( 'B' ), false ],
			'In a group'            => [
				[
					'name'       => 'box',
					'type'       => 'group',
					'sub_fields' => [ $rows ],
				],
				[ 'rows' => $old ],
				[ 'rows' => $list( 'B' ) ],
				true,
			],
			'In a repeater'         => [
				[
					'name'       => 'list',
					'type'       => 'repeater',
					'sub_fields' => [ $text, $rows ],
				],
				[
					[
						'title' => 'X',
						'rows'  => $old,
					],
				],
				[
					[
						'title' => 'X',
						'rows'  => $list( 'B' ),
					],
				],
				true,
			],
			'Another kind of block' => [
				[
					'name'    => 'blocks',
					'type'    => 'flexible_content',
					'layouts' => [
						[
							'name'       => 'login',
							'sub_fields' => [ $text, $secret ],
						],
						[
							'name'       => 'note',
							'sub_fields' => [ $text ],
						],
					],
				],
				[ [ 'acf_fc_layout' => 'login' ] + $list( 'A' )[0] ],
				[ [ 'acf_fc_layout' => 'note' ] + $list( 'A' )[0] ],
				true,
			],
		];
		foreach ( $cases as $case => [ $field, $was, $is, $moved ] ) {
			$this->assertSame( $moved, barrio_acf_agents_moved( $field, $was, $is ), $case );
		}

		if ( ! acf_get_field_type( 'repeater' ) ) {
			$this->markTestSkipped( 'The rest needs the repeater: ACF PRO or Secure Custom Fields.' );
		}
		$this->agents();
		$book  = self::factory()->post->create(
			[
				'post_type'   => 'book',
				'post_status' => 'draft',
			]
		);
		$saved = static fn(): array => array_map( static fn( string $name ): string => get_post_meta( $book, "chapters_{$name}", true ), [ '0_title', '0_secret', '1_title', '1_secret' ] );
		update_field(
			'field_book_chapters',
			[
				[
					'title'  => 'A',
					'secret' => 'pwA',
				],
				[
					'title'  => 'B',
					'secret' => 'pwB',
				],
			],
			$book
		);
		$write = fn( array $rows ): mixed => $this->ability(
			'content-update',
			[
				'type'       => 'book',
				'id'         => $book,
				'barrio_acf' => [ 'chapters' => $rows ],
			]
		);
		$error = $write( $list( 'B' ) );
		$this->assertSame( [ 'A', 'pwA', 'B', 'pwB' ], $saved() );
		$this->assertStringContainsString( 'chapters', $error instanceof WP_Error ? $error->get_error_message() : '' );
		$this->assertIsArray( $write( $list( 'A', 'C' ) ) );
		$this->assertSame( [ 'A', 'pwA', 'C', 'pwB' ], $saved() );
		$this->undo_last();
		$this->assertSame( [ 'A', 'pwA', 'B', 'pwB' ], $saved() );
	}

	public function test_the_structure_of_acf_has_its_tools_only_with_the_functions_that_write_it(): void {
		$this->agents();
		$there = function_exists( 'acf_import_internal_post_type' );
		$this->assertSame( $there, isset( Abilities::rows()['acf-list'] ) );
		$this->assertSame( $there, isset( Module::groups()['acf'] ) );
		$this->assertSame( $there, isset( rest_get_server()->get_routes()['/barrio/v1/acf'] ) );
		$this->assertArrayHasKey( 'content-fields', Abilities::rows(), 'The fields of the contents stay.' );
	}

	public function test_the_usage_of_a_media_is_without_the_acf_fields_that_hold_its_number_for_something_else(): void {
		$this->agents();
		$photo = self::factory()->attachment->create( [ 'post_mime_type' => 'image/jpeg' ] );
		$shown = self::factory()->post->create( [ 'post_type' => 'book' ] );
		$count = self::factory()->post->create( [ 'post_type' => 'book' ] );
		update_field( 'field_book_photo', $photo, $shown );
		update_field( 'field_book_pages', $photo, $shown );
		update_field( 'field_book_pages', $photo, $count );
		update_post_meta( $count, 'legacy_image', $photo );

		$usage = array_column( $this->ability( 'media-usage', [ 'id' => $photo ] ), 'where', 'id' );
		$this->assertSame(
			[
				$shown => [ 'photo' ],
				$count => [ 'legacy_image' ],
			],
			$usage,
			'A number of pages equal to the id is not the media; a meta that is not of ACF stays.'
		);
		delete_post_meta( $count, 'legacy_image' );
		$this->assertSame( [ $shown ], array_column( $this->ability( 'media-usage', [ 'id' => $photo ] ), 'id' ), 'A content left with nothing is not there.' );
	}

	public function test_publishing_refuses_an_empty_required_field_and_a_draft_does_not(): void {
		$this->agents();
		// Obbligatorio solo con Available acceso: nascosto, l'editor di ACF non lo chiede.
		$this->group(
			'hidden',
			[ 'post_type', '==', 'book' ],
			[
				'preview' => [
					'type'              => 'url',
					'required'          => 1,
					'conditional_logic' => [
						[
							[
								'field'    => 'field_book_available',
								'operator' => '==',
								'value'    => '1',
							],
						],
					],
				],
			]
		);
		$book    = $this->ability(
			'content-create',
			[
				'type'  => 'book',
				'title' => [ 'raw' => 'Senza sottotitolo' ],
			]
		)['id'];
		$refused = $this->ability( 'content-publish', $this->book( $book ) );

		$this->assertSame( 'draft', get_post_status( $book ), 'A draft can stay incomplete, not be published.' );
		$this->assertSame( [ 'barrio_acf_invalid', 'Fill in the ACF fields first: Subtitle value is required' ], $refused instanceof WP_Error ? [ $refused->get_error_code(), $refused->get_error_message() ] : null );

		$this->ability( 'content-update', $this->book( $book ) + [ 'barrio_acf' => [ 'subtitle' => 'Eccolo' ] ] );
		$this->assertSame( 'publish', $this->ability( 'content-publish', $this->book( $book ) )['status'] ?? null );
		$emptied = $this->ability( 'content-update', $this->book( $book ) + [ 'barrio_acf' => [ 'subtitle' => '' ] ] );
		$this->assertSame( 'barrio_acf_invalid', $emptied instanceof WP_Error ? $emptied->get_error_code() : null, 'Online, as the editor of ACF.' );
		$this->assertSame( 'Eccolo', get_field( 'subtitle', $book ) );

		if ( acf_get_field_type( 'repeater' ) ) {
			$draft = $this->ability(
				'content-create',
				[
					'type'       => 'book',
					'barrio_acf' => [
						'subtitle' => 'Con i capitoli',
						'chapters' => [ [ 'title' => '' ] ],
					],
				]
			)['id'];
			$this->assertSame( 'barrio_acf_invalid', $this->status( $this->ability( 'content-publish', $this->book( $draft ) ), 'code' ), 'The required fields of a row too.' );
		}
		$log = Db::rows( 'SELECT ability, status FROM ' . Db::table( 'agents_log' ) . " WHERE ability = 'barrio-suite/content-publish' ORDER BY id" );
		$this->assertSame( [ 'error', 'ok' ], array_slice( array_column( $log, 'status' ), 0, 2 ) );
	}

	public function test_an_acf_block_has_its_fields_by_key_as_it_reads_them_from_its_data(): void {
		if ( ! function_exists( 'acf_register_block_type' ) ) {
			$this->markTestSkipped( 'Blocks need ACF PRO.' );
		}
		$this->agents();
		acf_register_block_type(
			[
				'name'            => 'hero',
				'title'           => 'Hero',
				'render_callback' => static function (): void {
					echo esc_html( get_field( 'claim' ) . '|' . implode( ',', array_column( (array) get_field( 'points' ), 'text' ) ) );
				},
			]
		);
		$this->group(
			'hero',
			[ 'block', '==', 'acf/hero' ],
			[
				'claim'  => [ 'type' => 'text' ],
				'points' => [
					'type'       => 'repeater',
					'sub_fields' => [
						[
							'key'   => 'field_hero_points_text',
							'name'  => 'text',
							'label' => 'Text',
							'type'  => 'text',
						],
					],
				],
			]
		);
		$fields = $this->ability( 'content-fields', [ 'block' => 'acf/hero' ] )[0]['fields'] ?? [];

		$this->assertContains( 'acf/hero', Abilities::input( Abilities::rows()['content-fields'] )['properties']['block']['enum'] ?? [] );
		$this->assertSame( [ 'field_hero_claim', 'field_hero_points' ], array_column( $fields, 'key' ) );
		$this->assertSame( [ 'text', null ], [ $fields[1]['fields'][0]['name'] ?? null, $fields[1]['fields'][0]['key'] ?? null ], 'Inside, by name.' );
		$this->assertSame( 'Ciao|Uno,Due', trim( do_blocks( '<!-- wp:acf/hero {"name":"acf/hero","data":{"field_hero_claim":"Ciao","field_hero_points":[{"text":"Uno"},{"text":"Due"}]}} /-->' ) ), 'The format the AI is told.' );
	}

	public function test_the_chatbot_reads_the_fields_of_a_content_but_not_its_passwords(): void {
		update_option(
			'barrio_chatbot',
			[
				'post_types' => [ 'book' => true ],
				'acf'        => true,
			]
		);
		$book   = self::factory()->post->create(
			[
				'post_type'    => 'book',
				'post_content' => '<p>Un romanzo.</p>',
			]
		);
		$values = [
			'subtitle'  => 'Una storia <em>vera</em>',
			'pages'     => 120,
			'available' => 1,
			'cover'     => 'paper',
			'topics'    => [ 'news', 'events' ],
			'shop'      => [
				'title'  => 'Compra',
				'url'    => 'https://example.org/compra',
				'target' => '',
			],
			'place'     => [
				'address' => 'Piazza Duomo, Alba',
				'lat'     => 44.7,
				'lng'     => 8.03,
			],
			// Solo ciò che il sito pubblica: ACF lascia scegliere anche una bozza.
			'related'   => [
				self::factory()->post->create( [ 'post_title' => 'Il seguito' ] ),
				self::factory()->post->create(
					[
						'post_title'  => 'In lavorazione',
						'post_status' => 'draft',
					]
				),
				self::factory()->post->create(
					[
						'post_title'    => 'Per gli iscritti',
						'post_password' => 'segreta',
					]
				),
			],
			'main'      => self::factory()->term->create(
				[
					'taxonomy' => 'genre',
					'name'     => 'Gialli & noir',
				]
			),
			'editor'    => get_current_user_id(),
			'chapters'  => [
				[
					'title'  => 'Primo',
					'secret' => 'nascosto',
				],
			],
			'code'      => 'segreto',
			'details'   => [ 'isbn' => '978-88' ],
		];
		foreach ( $values as $name => $value ) {
			update_field( "field_book_{$name}", $value, $book );
		}
		// Gruppi che l'editor di ACF non mostra in un libro pubblicato.
		update_field( 'field_statuses_note', 'Solo nelle bozze', $book );
		update_field( 'field_off_old', 'Gruppo spento', $book );
		do_action( 'barrio_chatbot_index' );

		$this->assertSame(
			"Un romanzo.\nSubtitle: Una storia vera\nPages: 120\nCover: Paper\nTopics: News, Events\nShop: Compra https://example.org/compra\nPlace: Piazza Duomo, Alba\nRelated: Il seguito\nMain: Gialli & noir\n"
			. ( acf_get_field_type( 'repeater' ) ? "Title: Primo\n" : '' ) . 'ISBN: 978-88',
			$this->chunks( $book )
		);
	}

	// Anche i campi che il tema non mostra, come le note interne: entrano solo se qualcuno lo sceglie.
	public function test_the_chatbot_reads_the_fields_only_with_their_switch_on(): void {
		$settings = [
			'enabled'    => false,
			'post_types' => [ 'book' => true ],
		];
		update_option( 'barrio_chatbot', $settings );
		$file = self::factory()->attachment->create_object(
			[
				'file'           => 'contratto.pdf',
				'post_mime_type' => 'application/pdf',
			]
		);
		$book = self::factory()->post->create(
			[
				'post_type'    => 'book',
				'post_content' => '<p>Un romanzo.</p>',
			]
		);
		update_field( 'field_book_subtitle', 'Nota interna', $book );
		update_field(
			'field_book_shop',
			[
				'title'  => 'Contratto',
				'url'    => wp_get_attachment_url( $file ),
				'target' => '',
			],
			$book
		);
		$links = static fn(): string => (string) Db::var( 'SELECT COUNT(*) FROM ' . Db::table( 'chatbot_links' ) );
		do_action( 'barrio_chatbot_index' );
		$this->assertSame( [ 'Un romanzo.', '0' ], [ $this->chunks( $book ), $links() ], 'Off by default.' );

		// Il contenuto non cambia: l'interruttore lo fa confrontare di nuovo.
		Db::query( 'UPDATE ' . $GLOBALS['wpdb']->posts . " SET post_modified_gmt = '2020-01-01 00:00:00' WHERE ID = {$book}" );
		delete_option( SourceRepository::RELINK );
		update_option( 'barrio_chatbot', [ 'acf' => true ] + $settings );
		do_action( 'barrio_chatbot_index' );
		$this->assertStringContainsString( 'Subtitle: Nota interna', $this->chunks( $book ) );
		$this->assertSame( '1', $links() );

		update_option( 'barrio_chatbot', [ 'acf' => false ] + $settings );
		do_action( 'barrio_chatbot_index' );
		$this->assertSame( [ 'Un romanzo.', '0' ], [ $this->chunks( $book ), $links() ], 'Turned off, they leave.' );

		$this->assertTrue( apply_filters( 'barrio_admin_data', [] )['chatbotAcf'] ?? false );
	}

	// Chi aggiorna l'estensione ha già i pezzi con i campi, fatti prima dell'interruttore.
	public function test_the_first_time_with_the_switch_every_content_is_compared_again(): void {
		delete_option( 'barrio_acf_chatbot' );
		delete_option( SourceRepository::RELINK );
		wp_clear_scheduled_hook( 'barrio_chatbot_index' );
		barrio_acf_chatbot_boot();
		$this->assertNotEmpty( get_option( SourceRepository::RELINK ) );
		$this->assertNotFalse( wp_next_scheduled( 'barrio_chatbot_index' ) );

		delete_option( SourceRepository::RELINK );
		barrio_acf_chatbot_boot();
		$this->assertFalse( get_option( SourceRepository::RELINK ), 'Once.' );
	}

	public function test_the_chatbot_leaves_the_hours_out_of_a_field_and_reads_a_flexible_content(): void {
		update_option(
			'barrio_chatbot',
			[
				'post_types' => [ 'page' => true ],
				'acf'        => true,
			]
		);
		update_option(
			'barrio_hours',
			[
				'week' => array_fill(
					1,
					7,
					[
						[
							'open'  => '09:00',
							'close' => '13:00',
						],
					]
				),
			]
		);
		$flexible = (bool) acf_get_field_type( 'flexible_content' );
		$fields   = [ 'intro' => [ 'type' => 'wysiwyg' ] ];
		if ( $flexible ) {
			$fields['sections'] = [
				'type'    => 'flexible_content',
				'layouts' => [
					[
						'key'        => 'layout_price',
						'name'       => 'price',
						'label'      => 'Price',
						'sub_fields' => [
							[
								'key'   => 'field_page_item',
								'name'  => 'item',
								'label' => 'Item',
								'type'  => 'text',
							],
						],
					],
				],
			];
		}
		$this->group( 'page', [ 'post_type', '==', 'page' ], $fields );
		$page = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_content' => '<p>Chi siamo.</p>',
			]
		);
		// Un WYSIWYG di ACF esegue gli shortcode: gli Orari resterebbero com'erano all'indicizzazione.
		update_field( 'field_page_intro', '<p>Siamo aperti.</p>[barrio_hours]', $page );
		if ( $flexible ) {
			update_field(
				'field_page_sections',
				[
					[
						'acf_fc_layout'   => 'price',
						'field_page_item' => 'Pizza 8 euro',
					],
				],
				$page
			);
		}
		do_action( 'barrio_chatbot_index' );

		$this->assertSame( "Chi siamo.\nIntro: Siamo aperti." . ( $flexible ? "\nItem: Pizza 8 euro" : '' ), $this->chunks( $page ) );
		wp_dequeue_script_module( '@barrio/hours' );
	}

	public function test_a_content_made_only_of_acf_blocks_is_in_the_knowledge_of_the_chatbot(): void {
		if ( ! function_exists( 'acf_register_block_type' ) ) {
			$this->markTestSkipped( 'Blocks need ACF PRO.' );
		}
		update_option(
			'barrio_chatbot',
			[
				'post_types' => [ 'page' => true ],
				'acf'        => true,
			]
		);
		// Come in un sito headless: senza un modello, il blocco lo mostra il frontend e the_content non dà niente.
		acf_register_block_type(
			[
				'name'  => 'faq',
				'title' => 'FAQ',
			]
		);
		$this->group(
			'faq',
			[ 'block', '==', 'acf/faq' ],
			[
				'question' => [ 'type' => 'text' ],
				'answer'   => [ 'type' => 'wysiwyg' ],
				'code'     => [ 'type' => 'password' ],
			]
		);
		// Con un modello è già nel testo, come lo vede chi visita il sito.
		acf_register_block_type(
			[
				'name'            => 'hero',
				'title'           => 'Hero',
				'render_callback' => static function (): void {
					echo esc_html( (string) get_field( 'claim' ) );
				},
			]
		);
		$this->group( 'hero', [ 'block', '==', 'acf/hero' ], [ 'claim' => [ 'type' => 'text' ] ] );
		$page  = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_content' => '<!-- wp:acf/hero {"name":"acf/hero","data":{"field_hero_claim":"Benvenuti al lago"}} /-->'
					. '<!-- wp:acf/faq {"name":"acf/faq","data":{"field_faq_question":"Si può prenotare?","field_faq_answer":"<p>Sì, al telefono.</p>","field_faq_code":"segreto"}} /-->'
					. '<!-- wp:group --><div class="wp-block-group"><!-- wp:acf/faq {"name":"acf/faq","data":{"question":"C\'è il parcheggio?","_question":"field_faq_question"}} /--></div><!-- /wp:group -->',
			]
		);
		$other = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_content' => '<!-- wp:acf/faq {"name":"acf/faq","data":{"field_faq_question":"Avete il Wi-Fi?"}} /-->',
			]
		);
		do_action( 'barrio_chatbot_index' );

		$this->assertSame( "Benvenuti al lago\nQuestion: Si può prenotare?\nAnswer: Sì, al telefono.\nQuestion: C'è il parcheggio?", $this->chunks( $page ), 'Inside other blocks too, by key or by name.' );
		$this->assertSame( 'Question: Avete il Wi-Fi?', $this->chunks( $other ), 'Not the values of the block of another content.' );
	}

	public function test_the_documents_of_the_file_fields_and_those_linked_in_the_text_fields_enter_the_knowledge(): void {
		update_option(
			'barrio_chatbot',
			[
				'post_types' => [ 'page' => true ],
				'acf'        => true,
			]
		);
		$gallery = (bool) acf_get_field_type( 'gallery' );
		$fields  = [
			'brochure' => [ 'type' => 'file' ],
			'photo'    => [ 'type' => 'file' ],
			'prices'   => [
				'type'          => 'file',
				'return_format' => 'url',
			],
			'intro'    => [ 'type' => 'wysiwyg' ],
			'menu'     => [ 'type' => 'link' ],
			'rules'    => [ 'type' => 'url' ],
		];
		if ( $gallery ) {
			$fields['archive'] = [
				'type'          => 'gallery',
				'return_format' => 'id',
			];
		}
		$this->group( 'page', [ 'post_type', '==', 'page' ], $fields );
		$file  = static fn( string $name, string $type ): int => self::factory()->attachment->create_object(
			[
				'file'           => $name,
				'post_mime_type' => $type,
			]
		);
		$pdf   = $file( 'brochure.pdf', 'application/pdf' );
		$jpg   = $file( 'sala.jpg', 'image/jpeg' );
		$docx  = $file( 'listino.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' );
		$txt   = $file( 'orari.txt', 'text/plain' );
		$md    = $file( 'note.md', 'text/plain' );
		$rules = $file( 'regole.pdf', 'application/pdf' );
		$old   = $file( 'archivio.pdf', 'application/pdf' );
		$page  = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_content' => '<p>Chi siamo.</p>',
			]
		);
		update_field( 'field_page_brochure', $pdf, $page );
		update_field( 'field_page_photo', $jpg, $page );
		update_field( 'field_page_prices', $docx, $page );
		update_field( 'field_page_intro', '<p>Gli <a href="' . wp_get_attachment_url( $txt ) . '">orari</a> e <a href="https://altro.example/menu.pdf">un altro</a>.</p>', $page );
		update_field(
			'field_page_menu',
			[
				'title'  => 'Note',
				'url'    => get_attachment_link( $md ),
				'target' => '',
			],
			$page
		);
		update_field( 'field_page_rules', wp_get_attachment_url( $rules ), $page );
		if ( $gallery ) {
			update_field( 'field_page_archive', [ $old, $jpg ], $page );
		}
		do_action( 'barrio_chatbot_index' );

		$this->assertSame(
			$gallery ? [ $pdf, $docx, $txt, $md, $rules, $old ] : [ $pdf, $docx, $txt, $md, $rules ],
			array_map( 'intval', Db::col( 'SELECT post_id FROM ' . Db::table( 'chatbot_sources' ) . " WHERE type = 'link' ORDER BY post_id" ) ),
			'File (array or address) and Gallery, links in WYSIWYG, Link and URL; not an image or another site.'
		);
		$this->assertSame( $gallery ? '6' : '5', Db::var( 'SELECT COUNT(*) FROM ' . Db::table( 'chatbot_links' ) ) );
	}

	public function test_the_ai_creates_changes_trashes_and_undoes_the_acf_structure(): void {
		$this->agents();
		$keys   = static fn( array $fields ): array => array_column( $fields, 'key', 'name' );
		$group  = $this->ability(
			'acf-create',
			[
				'kind'     => 'acf-field-group',
				'settings' => [
					'title'    => 'Extra',
					'fields'   => [
						[
							'label' => 'Tagline',
							'type'  => 'text',
						],
						[
							'label'      => 'Extra details',
							'type'       => 'group',
							'sub_fields' => [
								[
									'label' => 'Notes',
									'type'  => 'textarea',
								],
							],
						],
					],
					'location' => [
						[
							[
								'param'    => 'post_type',
								'operator' => '==',
								'value'    => 'book',
							],
						],
					],
				],
			]
		);
		$fields = $group['settings']['fields'];
		$this->assertSame( [ 'tagline', 'extra_details' ], array_column( $fields, 'name' ), 'Names from the labels.' );
		$this->assertMatchesRegularExpression( '/^field_\w+$/', $fields[1]['sub_fields'][0]['key'] ?? '', 'Keys inside too.' );
		$this->assertSame( [ $group['id'] ], array_column( $this->ability( 'acf-list', [ 'kind' => 'acf-field-group' ] ), 'id' ), 'Only the ones in the database, not the ones in code.' );
		$this->assertSame(
			[
				[ 'Fields › Extra details (extra_details) › Instructions', 'Short' ],
				[ 'Fields › Pages', 'Added; Type: number' ],
				[ 'Fields › Tagline (tagline)', 'Removed' ],
			],
			array_map(
				'array_values',
				Changes::lines(
					Abilities::rows()['acf-update'],
					[
						'id'       => $group['id'],
						'settings' => [
							'fields' => [
								[
									'key'          => $fields[1]['key'],
									'instructions' => 'Short',
									'required'     => false,
									'sub_fields'   => [ [ 'key' => $fields[1]['sub_fields'][0]['key'] ?? '' ] ],
								],
								[
									'label' => 'Pages',
									'type'  => 'number',
								],
							],
						],
					]
				)
			),
			'The Confirm card has only the fields added, removed or changed, by their label.'
		);

		$errors = [
			'No title'                          => [ 'title' => '' ],
			'A field type ACF does not have'    => [
				'fields' => [
					[
						'label' => 'X',
						'type'  => 'nope',
					],
				],
			],
			'A location rule ACF does not have' => [
				'location' => [
					[
						[
							'param'    => 'nope',
							'operator' => '==',
							'value'    => 'x',
						],
					],
				],
			],
			'A field that is not an object'     => [ 'fields' => [ $fields[0], null ] ],
			'A new field without a label'       => [ 'fields' => [ $fields[0], [ 'type' => 'text' ] ] ],
			'The key of a field twice'          => [ 'fields' => [ $fields[0], $fields[0] ] ],
			'A new field with the name of one'  => [
				'fields' => [
					...$fields,
					[
						'label' => 'Tagline',
						'type'  => 'text',
					],
				],
			],
			'The same name inside'              => [
				'fields' => [
					$fields[0],
					[
						'sub_fields' => [
							...$fields[1]['sub_fields'],
							[
								'name'  => 'notes',
								'label' => 'More notes',
								'type'  => 'text',
							],
						],
					] + $fields[1],
				],
			],
			'The key of another group'          => [
				'fields' => [
					[
						'key'   => 'field_book_subtitle',
						'label' => 'Mine',
						'type'  => 'text',
					],
				],
			],
		];
		foreach ( $errors as $case => $wrong ) {
			$error = $this->ability(
				'acf-update',
				[
					'id'       => $group['id'],
					'settings' => $wrong + $group['settings'],
				]
			);
			$this->assertSame( 'rest_invalid_param', $this->status( $error, 'code' ), $case );
		}
		$this->assertSame( $keys( $fields ), $keys( $this->ability( 'acf-get', [ 'id' => $group['id'] ] )['settings']['fields'] ), 'Refused before anything is written.' );
		$create = fn( array $fields ): mixed => $this->ability(
			'acf-create',
			[
				'kind'     => 'acf-field-group',
				'settings' => [
					'title'    => 'Prices',
					'fields'   => $fields,
					'location' => $group['settings']['location'],
				],
			]
		);
		$price  = [
			'label' => 'Price',
			'type'  => 'number',
		];
		$twice  = $create( [ $price, [ 'name' => 'price' ] + $price ] );
		$this->assertSame( 'rest_invalid_param', $this->status( $twice, 'code' ) );
		$this->assertStringContainsString( 'are named price: give each its own name', $twice->get_error_message(), 'What the model fixes.' );
		$sale = [
			'label'      => 'Sale',
			'type'       => 'group',
			'sub_fields' => [ $price ],
		];
		$this->assertSame( [ 'price', 'sale' ], array_column( $create( [ $price, $sale ] )['settings']['fields'], 'name' ), 'The same name one level down.' );

		$page   = self::factory()->post->create(
			[
				'post_type'  => 'page',
				'post_title' => 'Intatta',
			]
		);
		$merged = $this->ability(
			'acf-update',
			[
				'id'       => $group['id'],
				'settings' => [
					'location' => null,
					'custom'   => 'x',
					'fields'   => [
						[
							'key'          => $fields[0]['key'],
							'label'        => null,
							'instructions' => 'Short',
						],
						[ 'key' => $fields[1]['key'] ],
						[
							'ID'    => $page,
							'label' => 'New',
							'type'  => 'text',
						],
					],
				],
			]
		)['settings'];
		$this->assertSame(
			[ 'Extra', 'book', 'Tagline', 'Short', 'notes', 'new', 'x' ],
			[ $merged['title'], $merged['location'][0][0]['value'] ?? null, $merged['fields'][0]['label'], $merged['fields'][0]['instructions'], $merged['fields'][1]['sub_fields'][0]['name'] ?? null, $merged['fields'][2]['name'] ?? null, $merged['custom'] ?? null ],
			'What is left out, or null, stays as it is.'
		);
		$this->assertSame( [ 'page', 'Intatta' ], [ get_post_type( $page ), get_the_title( $page ) ], 'The ID of a field is not a post to write on.' );
		$this->undo_last();
		$undone = $this->ability( 'acf-get', [ 'id' => $group['id'] ] )['settings'];
		$this->assertSame( [ $keys( $fields ), '', false ], [ $keys( $undone['fields'] ), $undone['fields'][0]['instructions'], isset( $undone['custom'] ) ], 'Undone whole, from the export of before.' );

		$settings           = $group['settings'];
		$settings['fields'] = [
			$fields[1],
			[
				'label' => 'Pages',
				'type'  => 'number',
			],
		];
		$updated            = $this->ability(
			'acf-update',
			[
				'id'       => $group['id'],
				'settings' => $settings,
			]
		);
		$this->assertSame( [ 'extra_details', 'pages' ], array_column( $updated['settings']['fields'], 'name' ), 'A field left out is removed.' );
		$this->assertSame( [ $fields[1]['key'], $group['settings']['key'] ], [ $updated['settings']['fields'][0]['key'], $updated['settings']['key'] ], 'Keys stay.' );
		$this->undo_last();
		$this->assertSame( $keys( $fields ), $keys( $this->ability( 'acf-get', [ 'id' => $group['id'] ] )['settings']['fields'] ), 'Undone from the export of before, with the same keys.' );

		$this->assertSame( 'trash', $this->ability( 'acf-trash', [ 'id' => $group['id'] ] )['status'] );
		$this->assertContains( 'group_book', array_column( acf_get_field_groups( [ 'post_type' => 'book' ] ), 'key' ), 'ACF turns its filters off to trash: on again after.' );
		$this->undo_last();
		$this->assertSame( 'publish', get_post_status( $group['id'] ) );
		$this->assertSame( $keys( $fields ), $keys( $this->ability( 'acf-get', [ 'id' => $group['id'] ] )['settings']['fields'] ), 'Out of the trash with its fields.' );

		$type    = $this->ability(
			'acf-create',
			[
				'kind'     => 'acf-post-type',
				'settings' => [
					'post_type' => 'libro',
					'title'     => 'Libri',
					'labels'    => [
						'name'          => 'Libri',
						'singular_name' => 'Libro',
					],
				],
			]
		);
		$created = Log::undoable();
		$this->assertContains( 'libro', Abilities::types(), 'In the tools of the Contents group.' );
		foreach ( [
			'Already there'     => 'book',
			'A taxonomy'        => 'genre',
			'Not lowercase'     => 'Libro',
			'Too long'          => str_repeat( 'a', 21 ),
			'Kept by WordPress' => 'author',
		] as $case => $name ) {
			$error = $this->ability(
				'acf-create',
				[
					'kind'     => 'acf-post-type',
					'settings' => [ 'post_type' => $name ] + $type['settings'],
				]
			);
			$this->assertSame( 'rest_invalid_param', $this->status( $error, 'code' ), $case );
		}
		$again = $this->ability(
			'acf-update',
			[
				'id'       => $type['id'],
				'settings' => $type['settings'],
			]
		);
		$this->assertSame( 'libro', $again['settings']['post_type'] ?? null, 'Its own name stays free.' );
		$this->undo_last( $created );
		$this->assertSame( 'trash', get_post_status( $type['id'] ), 'A creation is undone in the trash of ACF.' );

		$this->assertSame( class_exists( 'WPGraphQL' ), str_contains( Abilities::rows()['acf-create']['description'], 'show_in_graphql' ), 'GraphQL only with WPGraphQL.' );
		$this->assertTrue( Abilities::live( Abilities::rows()['acf-create'], [] ), 'What it creates works at once: the chat asks first.' );
		$this->assertNotEmpty( $this->ability( 'acf-field-types', [ 'types' => [ 'text' ] ] )['text'] ?? null );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertSame( 403, rest_do_request( new WP_REST_Request( 'GET', '/barrio/v1/acf' ) )->get_status(), 'Only with the capability of ACF.' );
		$this->assertFalse( Abilities::usable( Abilities::rows()['acf-field-types'] ), 'Not among the tools of who cannot use it.' );
		$this->assertSame( 403, $this->status( $this->ability( 'acf-field-types', [ 'types' => [ 'text' ] ] ) ) );
	}

	public function test_the_internal_types_of_acf_are_not_in_features(): void {
		$this->assertTrue( post_type_exists( 'acf-field-group' ) );
		$names = array_column( Admin::content_types()['post_types'], 'name' );
		$this->assertSame( [], array_intersect( [ 'acf-field-group', 'acf-post-type', 'acf-taxonomy', 'acf-ui-options-page' ], $names ), 'Only the types in the menu.' );
		$this->assertContains( 'book', $names );
	}

	public function test_the_types_of_acf_take_their_own_permissions(): void {
		$roles = static fn(): array => rest_do_request( new WP_REST_Request( 'GET', '/barrio/v1/roles' ) )->get_data();
		$this->assertSame( 'manage_options', acf_get_setting( 'capability' ), 'ACF stays with administrators.' );
		$this->assertSame( [], array_intersect( [ 'acf-field-group', 'acf-post-type', 'acf-taxonomy' ], array_keys( (array) $roles()['types'] ) ), 'Not the types of ACF itself.' );

		$register = static function (): void {
			acf_get_internal_post_type_instance( 'acf-post-type' )->register_post_types();
			acf_get_internal_post_type_instance( 'acf-taxonomy' )->register_taxonomies();
		};
		acf_update_internal_post_type(
			[
				'key'       => 'post_type_libro',
				'title'     => 'Libri',
				'post_type' => 'libro',
				'labels'    => [
					'name'          => 'Libri',
					'singular_name' => 'Libro',
				],
			],
			'acf-post-type'
		);
		acf_update_internal_post_type(
			[
				'key'         => 'taxonomy_collana',
				'title'       => 'Collane',
				'taxonomy'    => 'collana',
				'object_type' => [ 'libro' ],
				'labels'      => [
					'name'          => 'Collane',
					'singular_name' => 'Collana',
				],
			],
			'acf-taxonomy'
		);
		$register();
		$this->assertSame( 'edit_posts', get_post_type_object( 'libro' )->cap->edit_posts );
		$this->assertContains( 'libro', array_column( $roles()['switchable'], 'name' ) );
		$request = new WP_REST_Request( 'PUT', '/barrio/v1/roles/types/libro' );
		$request->set_body_params( [ 'own' => true ] );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		$this->assertSame( [ 'libro' ], get_option( Roles::OPTION ) );
		unregister_taxonomy( 'collana' );
		unregister_post_type( 'libro' );
		$register();
		$this->assertSame( [ 'edit_libros', 'publish_libros' ], [ get_post_type_object( 'libro' )->cap->edit_posts, get_post_type_object( 'libro' )->cap->publish_posts ] );
		$this->assertSame( 'edit_libros', get_taxonomy( 'collana' )->cap->assign_terms );
		$this->assertTrue( get_role( 'author' )->has_cap( 'publish_libros' ) );
		$this->assertFalse( get_role( 'author' )->has_cap( 'edit_others_libros' ) );
		$this->assertSame( 'Libri', ( (array) $roles()['types'] )['libro']['label'] ?? null, 'In Content types.' );
	}

	// Tutti gli interruttori accesi e le rotte dei libri. Con i meta del SEO, come in AgentsTest: lo schema dei
	// contenuti nella REST si legge una volta sola, e i test dopo li aspettano.
	private function agents(): void {
		Seo::register_meta();
		update_option( 'barrio_agents', array_fill_keys( [ 'mcp', 'chat' ], array_map( static fn( array $switches ): array => array_fill_keys( $switches, true ), Module::groups() ) ) );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- il server REST di WordPress.
	}

	// I pezzi di un contenuto nella conoscenza del chatbot, senza i vettori: senza l'AI di Google non si calcolano.
	private function chunks( int $post ): string {
		global $wpdb;
		return implode( "\n", Db::col( $wpdb->prepare( 'SELECT c.text FROM %i c JOIN %i s ON s.id = c.source_id WHERE s.post_id = %d ORDER BY c.position', Db::table( 'chatbot_chunks' ), Db::table( 'chatbot_sources' ), $post ) ) );
	}

	/** @param array<string, mixed> $input */
	private function ability( string $name, array $input ): mixed {
		return Abilities::execute( $name, Abilities::rows()[ $name ], $input );
	}

	/** @return array{type: string, id: int} */
	private function book( int $id ): array {
		return [
			'type' => 'book',
			'id'   => $id,
		];
	}

	private function status( mixed $error, string $what = 'status' ): mixed {
		return $error instanceof WP_Error ? ( 'code' === $what ? $error->get_error_code() : ( (array) $error->get_error_data() )['status'] ?? null ) : null;
	}

	private function undo_last( ?int $id = null ): void {
		global $wpdb;
		$id ??= (int) Db::var( $wpdb->prepare( 'SELECT MAX(id) FROM %i WHERE revert IS NOT NULL', Db::table( 'agents_log' ) ) );
		$this->assertSame( 200, rest_do_request( new WP_REST_Request( 'POST', "/barrio/v1/agents/log/{$id}/undo" ) )->get_status() );
	}

	/**
	 * Un gruppo di campi locale: chiave group_{nome}, i campi field_{gruppo}_{nome}.
	 *
	 * @param array{string, string, string}       $rule
	 * @param array<string, array<string, mixed>> $fields
	 * @param list<list<string>>                  $more Altri insiemi di una regola, in OR.
	 */
	private function group( string $name, array $rule, array $fields, bool $active = true, array $more = [] ): void {
		$fields = array_map(
			static fn( string $field, array $settings ): array => $settings + [
				'key'   => "field_{$name}_" . ( '' === $field ? 'tab' : $field ),
				'name'  => $field,
				'label' => ucfirst( $field ),
			],
			array_map( 'strval', array_keys( $fields ) ),
			$fields
		);
		acf_add_local_field_group(
			[
				'key'      => "group_{$name}",
				'title'    => ucfirst( $name ),
				'fields'   => $fields,
				'active'   => $active,
				'location' => array_map(
					static fn( array $set ): array => [
						[
							'param'    => $set[0],
							'operator' => $set[1],
							'value'    => $set[2],
						],
					],
					[ $rule, ...$more ]
				),
			]
		);
	}

	/**
	 * La lista dei libri, filtrata e ordinata.
	 *
	 * @param array<string, mixed> $filters
	 * @return list<int>
	 */
	private function query( array $filters, string $orderby = 'ID', string $order = 'asc' ): array {
		$_GET['barrio_filter'] = $filters;
		set_current_screen( 'edit-book' );
		ListScreen::posts();
		$query                   = new WP_Query();
		$GLOBALS['wp_the_query'] = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- la lista è la query principale.
		return array_map(
			'intval',
			$query->query(
				[
					'post_type'      => 'book',
					'orderby'        => $orderby,
					'order'          => $order,
					'fields'         => 'ids',
					'posts_per_page' => -1,
				]
			)
		);
	}
}
