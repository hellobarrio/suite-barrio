<?php

namespace BarrioSuite\Tests\Integration;

use BarrioSuite\Columns\Cells;
use BarrioSuite\Columns\DateStorage;
use BarrioSuite\Columns\Filters;
use BarrioSuite\Columns\Format;
use BarrioSuite\Columns\ListScreen;
use BarrioSuite\Columns\Sources;
use WP_Hook;
use WP_Query;
use WP_UnitTestCase;

// L'estensione barrio-suite-acf (caricata da tests/bootstrap.php). Gira solo con ACF (WP_ACF), nelle righe della CI con
// i plugin di terzi; nelle altre la suite prova che senza ACF non dà errori. I campi si registrano in codice, come
// acf_add_local_field_group(), e i valori si salvano come li salva il form di ACF.
final class AcfTest extends WP_UnitTestCase {

	/** @var array<string, WP_Hook> */
	private array $hooks;

	public function set_up(): void {
		parent::set_up();
		if ( ! function_exists( 'acf_add_local_field_group' ) ) {
			$this->markTestSkipped( 'Needs ACF (WP_ACF=advanced-custom-fields/acf.php).' );
		}
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->hooks = array_map( static fn( WP_Hook $hook ): WP_Hook => clone $hook, $GLOBALS['wp_filter'] );
		register_post_type(
			'book',
			[
				'public' => true,
				'label'  => 'Books',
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
				'subtitle'  => [ 'type' => 'text' ],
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
				'chapters'  => [ 'type' => 'repeater' ],
				'code'      => [ 'type' => 'password' ],
				'details'   => [ 'type' => 'group' ],
				''          => [ 'type' => 'tab' ],
			]
		);
		$this->group( 'template', [ 'page_template', '==', 'templates/wide.php' ], [ 'banner' => [ 'type' => 'text' ] ] );
		$this->group( 'statuses', [ 'post_status', '==', 'draft' ], [ 'note' => [ 'type' => 'textarea' ] ] );
		$this->group( 'genres', [ 'taxonomy', '==', 'genre' ], [ 'color' => [ 'type' => 'color_picker' ] ] );
		$this->group( 'off', [ 'post_type', '==', 'book' ], [ 'old' => [ 'type' => 'text' ] ], false );
	}

	public function tear_down(): void {
		if ( function_exists( 'acf_reset_local' ) ) {
			acf_reset_local();
			$GLOBALS['wp_filter'] = $this->hooks; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- gli hook di prima del test.
			// Fuori dai test del core WordPress non li toglie, e i test dopo (BlocksTest) li vedrebbero.
			unregister_taxonomy( 'genre' );
			unregister_post_type( 'book' );
		}
		unset( $_GET['barrio_filter'] );
		set_current_screen( 'front' );
		parent::tear_down();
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
