<?php

namespace BarrioSuite\Tests\Integration;

use BarrioSuite\Columns\Cells;
use BarrioSuite\Columns\ColumnRepository;
use BarrioSuite\Columns\CustomFields;
use BarrioSuite\Columns\DateStorage;
use BarrioSuite\Columns\Filters;
use BarrioSuite\Columns\Format;
use BarrioSuite\Columns\ListScreen;
use BarrioSuite\Columns\Module;
use WP_Hook;
use WP_Query;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

// Le colonne nella lista dei contenuti: la configurazione sopra le colonne di WordPress e dei plugin, le celle di ogni
// formato, l'ordinamento per meta, i campi personalizzati e la REST della modale.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.ValidHookName.UseUnderscores -- hook di WordPress.
final class ColumnsListTest extends WP_UnitTestCase {

	/** @var array<string, WP_Hook> */
	private array $hooks;

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->hooks = array_map( static fn( WP_Hook $hook ): WP_Hook => clone $hook, $GLOBALS['wp_filter'] );
		register_post_type(
			'book',
			[
				'public'   => true,
				'label'    => 'Books',
				'supports' => [ 'title', 'thumbnail' ],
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
		// Come un'estensione: due meta che si ordinano, uno che no.
		add_filter(
			'barrio_columns_sources',
			static fn( array $sources, string $list_key ): array => 'post/book' !== $list_key ? $sources : $sources + [
				'price'   => [
					'label'  => 'Price',
					'group'  => 'Shop',
					'format' => Format::Number,
					'value'  => static fn( int $id ): mixed => get_post_meta( $id, 'price', true ),
					'meta'   => 'price',
				],
				'city'    => [
					'label'  => 'City',
					'group'  => 'Shop',
					'format' => Format::Text,
					'value'  => static fn( int $id ): mixed => get_post_meta( $id, 'city', true ),
					'meta'   => 'city',
				],
				'related' => [
					'label'  => 'Related',
					'group'  => 'Shop',
					'format' => Format::Posts,
					'value'  => static fn( int $id ): mixed => get_post_meta( $id, 'related', true ),
					'meta'   => 'related',
				],
				'broken'  => [
					'label'  => 'Broken',
					'format' => 'text',
				],
			],
			10,
			2
		);
	}

	public function tear_down(): void {
		$GLOBALS['wp_filter']      = $this->hooks; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- gli hook di prima del test.
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- il server REST di WordPress.
		unset( $_POST['action'], $_POST['post_ID'], $_REQUEST['_inline_edit'], $_GET['barrio_filter'] );
		wp_deregister_script( 'barrio-columns' );
		set_current_screen( 'front' );
		parent::tear_down();
		self::flush_cache();
		wp_roles()->for_site();
	}

	public function test_the_saved_columns_go_over_those_of_wordpress_and_of_the_plugins(): void {
		$wordpress = [
			'cb'     => '<input type="checkbox" />',
			'title'  => 'Title',
			'author' => 'Author',
			'date'   => 'Date',
			'plugin' => '<span class="icon">Plugin</span>',
		];
		$this->load( 'book' );
		$this->assertSame( $wordpress, apply_filters( 'manage_edit-book_columns', $wordpress ), 'A list never saved is the one of WordPress.' );

		ColumnRepository::save(
			'post/book',
			[
				[
					'key'   => 'barrio_id',
					'label' => '#',
				],
				[ 'key' => 'price' ],
				[ 'key' => 'title' ],
				[ 'key' => 'taxonomy-genre' ],
				[ 'key' => 'acf_field_gone' ],
				[
					'key'   => 'date',
					'label' => 'Published <b>on</b>',
				],
			],
			[ 'author' ]
		);
		$this->load( 'book' );

		// La casella resta prima; la colonna senza sorgente si salta, e quella di un plugin che non ha righe va in fondo.
		$this->assertSame(
			[
				'cb'             => '<input type="checkbox" />',
				'barrio_id'      => '#',
				'price'          => 'Price',
				'title'          => 'Title',
				'taxonomy-genre' => 'Genres',
				'date'           => 'Published on',
				'plugin'         => '<span class="icon">Plugin</span>',
			],
			apply_filters( 'manage_edit-book_columns', $wordpress )
		);
	}

	public function test_every_format_has_its_cell(): void {
		$image = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$post  = self::factory()->post->create( [ 'post_title' => 'Il nome & la cosa' ] );
		$term  = self::factory()->term->create( [ 'name' => 'Romanzi' ] );
		$user  = self::factory()->user->create( [ 'display_name' => 'Anna Rossi' ] );
		$cell  = static fn( Format $format, mixed $value, array $options = [] ): string => Cells::html(
			$options + [
				'label'  => 'Column',
				'group'  => 'Group',
				'format' => $format,
				'value'  => '__return_null',
			],
			$value
		);

		$this->assertSame( 'Ciao ' . str_repeat( 'a', 75 ) . '…', $cell( Format::Text, '<b>Ciao</b> ' . str_repeat( 'a', 100 ) ) );
		$this->assertSame( '&#8212;', $cell( Format::Text, [ 'not', 'text' ] ) );
		$this->assertSame( '1,234.5', $cell( Format::Number, '1234.50' ) );
		$this->assertSame( '0', $cell( Format::Number, 0 ) );
		$this->assertSame( '&#8212;', $cell( Format::Number, 'many' ) );
		$this->assertSame( 'March 5, 2024', $cell( Format::Date, '20240305', [ 'storage' => DateStorage::Compact ] ) );
		$this->assertSame( 'March 5, 2024 2:30 pm', $cell( Format::Date, '2024-03-05 14:30:00', [ 'storage' => DateStorage::DateTime ] ) );
		$this->assertSame( 'March 5, 2024 2:30 pm', $cell( Format::Date, (string) strtotime( '2024-03-05 14:30:00 UTC' ), [ 'storage' => DateStorage::Timestamp ] ) );
		$this->assertSame( '&#8212;', $cell( Format::Date, '0000-00-00', [ 'storage' => DateStorage::Date ] ) );
		$this->assertStringContainsString( 'dashicons-yes', $cell( Format::Boolean, '1' ) );
		$this->assertStringContainsString( 'dashicons-no-alt', $cell( Format::Boolean, '0' ) );
		$this->assertSame( '&#8212;', $cell( Format::Boolean, '' ), 'ACF saves an emptied field as an empty string.' );
		$this->assertSame( 'Alfa, x', $cell( Format::Choices, [ 'a', 'x', '' ], [ 'choices' => [ 'a' => 'Alfa' ] ] ) );
		$link = [
			'url'   => 'https://example.com/a',
			'title' => 'Il sito',
		];
		$this->assertSame( '<a href="https://example.com/a">Il sito</a>', $cell( Format::Link, $link ) );
		$this->assertSame( '<a href="mailto:info@example.com">info@example.com</a>', $cell( Format::Link, 'info@example.com' ) );
		$this->assertSame( '<a href="https://example.com/' . str_repeat( 'b', 40 ) . '">example.com/' . str_repeat( 'b', 28 ) . '…</a>', $cell( Format::Link, 'https://example.com/' . str_repeat( 'b', 40 ) ) );
		$this->assertSame( '<span class="barrio-column-color" style="background:#ff0000"></span> <code>#ff0000</code>', $cell( Format::Color, '#ff0000' ) );
		$this->assertSame( '&#8212;', $cell( Format::Color, 'red;background:url(x)' ) );
		$this->assertSame( 3, substr_count( $cell( Format::Image, [ $image, (string) $image, 'https://example.com/a.jpg', $image ] ), '<img' ) );
		$this->assertStringEndsWith( ' +1', $cell( Format::Image, [ $image, $image, $image, $image ] ) );
		$this->assertSame( '&#8212;', $cell( Format::Image, 0 ), 'A content without a featured image.' );
		$this->assertSame( '<a href="' . wp_get_attachment_url( $image ) . '">' . wp_basename( (string) wp_get_attachment_url( $image ) ) . '</a>', $cell( Format::File, (string) $image ) );
		$this->assertSame( '<a href="' . esc_url( get_edit_post_link( $post ) ) . '">' . esc_html( get_the_title( $post ) ) . '</a>', $cell( Format::Posts, [ (string) $post, 999999 ] ) );
		$this->assertSame( 'Romanzi', $cell( Format::Terms, $term ) );
		$this->assertSame( 'Anna Rossi', $cell( Format::Users, (string) $user ) );
		$this->assertSame( '3 rows', $cell( Format::Count, '3' ), 'ACF saves the number of rows of a repeater.' );
		$this->assertSame( '2 rows', $cell( Format::Count, [ [], [] ] ) );
		$this->assertSame( '&#8212;', $cell( Format::Count, '' ) );
	}

	public function test_a_relation_shows_only_the_contents_its_reader_may_read(): void {
		$admin  = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$hidden = [
			self::factory()->post->create(
				[
					'post_author' => $admin,
					'post_status' => 'private',
					'post_title'  => 'Riservato',
				]
			),
			self::factory()->post->create(
				[
					'post_author' => $admin,
					'post_status' => 'draft',
					'post_title'  => 'Bozza',
				]
			),
			self::factory()->post->create(
				[
					'post_author' => $admin,
					'post_status' => 'pending',
					'post_title'  => 'In revisione',
				]
			),
		];
		$shown  = self::factory()->post->create_many( 4, [ 'post_author' => $admin ] );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'author' ] ) );
		$source = [
			'label'  => 'Column',
			'group'  => 'Group',
			'format' => Format::Posts,
			'value'  => '__return_null',
		];

		$cell = Cells::html( $source, array_map( 'strval', [ ...$hidden, ...$shown ] ) );
		$this->assertSame( [ 3, 0 ], [ substr_count( $cell, ', ' ) + 1, preg_match( '/Riservato|Bozza|revisione/', $cell ) ], 'The first three it may read.' );
		$this->assertStringEndsWith( ' +1', $cell, 'Only those it may read count.' );
		$this->assertSame( '&#8212;', Cells::html( $source, array_map( 'strval', $hidden ) ) );
	}

	public function test_the_cells_of_a_column_load_what_they_show_once_for_the_page(): void {
		global $wpdb;
		$related = self::factory()->post->create_many( 3 );
		$books   = [];
		foreach ( $related as $n => $id ) {
			$books[] = self::factory()->post->create(
				[
					'post_type'  => 'book',
					'post_title' => "Book {$n}",
					'post_name'  => "book-{$n}",
					'meta_input' => [ 'related' => [ (string) $id ] ],
				]
			);
		}
		$GLOBALS['wp_query'] = new WP_Query( [ 'post_type' => 'book' ] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- la query della lista.
		array_map( 'clean_post_cache', $related );
		$this->load( 'book' );

		$queries = $wpdb->num_queries;
		$cells   = array_map( fn( int $book ): string => $this->cell( 'related', $book ), $books );

		$this->assertSame( 1, $wpdb->num_queries - $queries, 'One query for the related contents of every row.' );
		$this->assertStringContainsString( '>' . get_the_title( $related[2] ) . '</a>', $cells[2] );
		$this->assertSame( 'book-1', $this->cell( 'barrio_slug', $books[1] ) );
		$this->assertSame( '', $this->cell( 'title', $books[1] ), 'The columns of WordPress draw themselves.' );
	}

	public function test_a_meta_column_sorts_with_the_rows_without_value_at_the_end(): void {
		$books = [];
		foreach ( [ '10', '9.5', '', null, '100' ] as $n => $price ) {
			$books[ $n ] = self::factory()->post->create(
				[
					'post_type'  => 'book',
					'meta_input' => null === $price ? [] : [
						'price' => $price,
						'city'  => [ 'Torino', 'alba', 'Zurigo', '', 'Bra' ][ $n ],
					],
				]
			);
		}
		$this->load( 'book' );

		$this->assertSame( [ $books[1], $books[0], $books[4], $books[2], $books[3] ], $this->sorted( 'price', 'asc' ) );
		$this->assertSame( [ $books[4], $books[0], $books[1], $books[3], $books[2] ], $this->sorted( 'price', 'desc' ), 'Without value at the end also going down.' );
		$this->assertSame( [ $books[1], $books[4], $books[0], $books[2], $books[3] ], $this->sorted( 'city', 'asc' ) );
		$this->assertSame(
			[
				'barrio_id'       => [ 'ID', false ],
				'barrio_slug'     => [ 'name', false ],
				'barrio_modified' => [ 'modified', true ],
				'barrio_order'    => [ 'menu_order', false ],
				'price'           => [ 'price', false ],
				'city'            => [ 'city', false ],
			],
			apply_filters( 'manage_edit-book_sortable_columns', [] ),
			'Images, statuses, users and relations do not sort.'
		);
	}

	public function test_the_order_column_sorts_also_a_type_in_manual_order(): void {
		$this->request( 'PUT', '/ordering/settings', [ 'post_types' => [ 'book' ] ] );
		$books = array_map(
			static fn( int $order ): int => self::factory()->post->create(
				[
					'post_type'  => 'book',
					'menu_order' => $order,
				]
			),
			[ 2, 0, 1 ]
		);
		$this->load( 'book' );

		$this->assertSame( [ $books[1], $books[2], $books[0] ], $this->sorted( '', 'desc' ), 'The manual order of Ordering.' );
		$this->assertSame( [ $books[0], $books[2], $books[1] ], $this->sorted( 'menu_order', 'desc' ), 'A click on the Order column wins.' );
		$this->assertSame( '2', $this->cell( 'barrio_order', $books[0] ) );
	}

	public function test_the_list_is_saved_and_restored_by_who_can_change_its_columns(): void {
		$columns = [
			[
				'key'   => 'title',
				'label' => ' <i>Titolo</i> ',
			],
			[ 'key' => 'barrio_id' ],
			[ 'key' => 'price' ],
			[ 'key' => 'wpseo-score' ],
		];

		$saved = $this->request( 'PUT', '/columns/post/book', compact( 'columns' ) + [ 'removed' => [ 'author', 'date' ] ] );

		$this->assertSame( 200, $saved->get_status() );
		$this->assertSame(
			[
				'columns' => [
					[
						'key'   => 'title',
						'label' => 'Titolo',
					],
					[
						'key'   => 'barrio_id',
						'label' => null,
					],
					[
						'key'   => 'price',
						'label' => null,
					],
					[
						'key'   => 'wpseo-score',
						'label' => null,
					],
				],
				'removed' => [ 'author', 'date' ],
			],
			$saved->get_data()
		);
		$this->assertEquals( (object) [ 'post/book' => 4 ], Module::admin_data( [] )['columns']['counts'], 'For the Features card of the Dashboard.' );

		$restored = $this->request( 'DELETE', '/columns/post/book' );
		$this->assertSame(
			[
				'columns' => [],
				'removed' => [],
			],
			$restored->get_data()
		);

		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor );
		$this->assertSame( 200, $this->request( 'PUT', '/columns/post/book', compact( 'columns' ) )->get_status(), 'Editors, from migration 0002.' );
		get_role( 'editor' )->remove_cap( Module::CAP );
		wp_set_current_user( 0 );
		wp_set_current_user( $editor );
		$this->assertSame( 403, $this->request( 'DELETE', '/columns/post/book' )->get_status() );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'author' ] ) );
		$this->assertSame( 403, $this->request( 'PUT', '/columns/post/book', compact( 'columns' ) )->get_status() );
		$this->assertCount( 4, ColumnRepository::get( 'post/book' )['shown'] );

		wp_set_current_user( 1 );
		$this->assertSame( 403, $this->request( 'PUT', '/columns/post/attachment', [ 'columns' => [ [ 'key' => 'title' ] ] ] )->get_status(), 'Not the attachments: that is the list of the media.' );
		$this->assertSame( 403, $this->request( 'PUT', '/columns/post/gone', [ 'columns' => [ [ 'key' => 'title' ] ] ] )->get_status() );
	}

	public function test_a_list_that_would_break_the_rules_is_not_saved(): void {
		$title = [ 'key' => 'title' ];
		$wrong = [
			'duplicate column'        => [ 'columns' => [ $title, $title ] ],
			'shown and removed'       => [
				'columns' => [ $title, [ 'key' => 'date' ] ],
				'removed' => [ 'date' ],
			],
			'unknown column of ours'  => [ 'columns' => [ $title, [ 'key' => 'barrio_excerpt' ] ] ],
			'removed column of ours'  => [
				'columns' => [ $title ],
				'removed' => [ 'barrio_meta_x' ],
			],
			'without the main column' => [ 'columns' => [ [ 'key' => 'date' ] ] ],
			'too many columns'        => [ 'columns' => array_map( static fn( int $n ): array => [ 'key' => "c{$n}" ], range( 0, 30 ) ) ],
			'too many removed'        => [
				'columns' => [ $title ],
				'removed' => array_map( static fn( int $n ): string => "c{$n}", range( 0, 100 ) ),
			],
			'label too long'          => [
				'columns' => [
					[
						'key'   => 'title',
						'label' => str_repeat( 'è', 61 ),
					],
				],
			],
			'key with spaces'         => [ 'columns' => [ $title, [ 'key' => 'a b' ] ] ],
			'column without key'      => [ 'columns' => [ $title, [ 'label' => 'Price' ] ] ],
			'meta without format'     => [ 'columns' => [ $title, [ 'meta' => 'price' ] ] ],
			'format without meta'     => [
				'columns' => [
					$title,
					[
						'key'    => 'price',
						'format' => 'number',
					],
				],
			],
			'meta key of a column'    => [ 'columns' => [ $title, [ 'key' => 'barrio_meta_' . md5( 'price' ) ] ] ],
			'blank meta'              => [ 'columns' => [ $title, $this->field( ' ' ) ] ],
			'custom field of choices' => [ 'columns' => [ $title, $this->field( 'price', 'choices' ) ] ],
			'same meta twice'         => [ 'columns' => [ $title, $this->field( 'price' ), $this->field( 'price', 'number' ) ] ],
		];
		foreach ( $wrong as $case => $body ) {
			$this->assertSame( 400, $this->request( 'PUT', '/columns/post/book', $body )->get_status(), $case );
		}
		$this->assertSame( [], ColumnRepository::get( 'post/book' )['shown'] );
	}

	public function test_the_main_column_is_the_one_of_the_list(): void {
		// Come i prodotti di WooCommerce: le azioni di riga in name, e title non c'è.
		$columns = [ [ 'key' => 'name' ], [ 'key' => 'price' ] ];

		$this->assertSame( 400, $this->request( 'PUT', '/columns/post/book', compact( 'columns' ) )->get_status(), 'Title by default.' );
		$this->assertSame( 400, $this->request( 'PUT', '/columns/post/book', compact( 'columns' ) + [ 'main' => 'sku' ] )->get_status() );
		$this->assertSame( 400, $this->request( 'PUT', '/columns/post/book', [ 'columns' => [ [ 'key' => 'barrio_id' ] ] ] + [ 'main' => 'barrio_id' ] )->get_status(), 'One of the list.' );
		$this->assertSame( 200, $this->request( 'PUT', '/columns/post/book', compact( 'columns' ) + [ 'main' => 'name' ] )->get_status() );
	}

	public function test_the_columns_just_added_are_unhidden_only_for_who_saves(): void {
		$other  = self::factory()->user->create( [ 'role' => 'editor' ] );
		$option = 'manageedit-bookcolumnshidden';
		update_user_option( get_current_user_id(), $option, [ 'barrio_id', 'date' ], true );
		update_user_option( $other, $option, [ 'barrio_id' ], true );

		$this->request( 'PUT', '/columns/post/book', [ 'columns' => [ [ 'key' => 'title' ], [ 'key' => 'barrio_id' ], [ 'key' => 'date' ] ] ] );

		$this->assertSame( [ 'date' ], get_user_option( $option ), 'Date was in the list of WordPress: still hidden.' );
		$this->assertSame( [ 'barrio_id' ], get_user_option( $option, $other ) );

		update_user_option( get_current_user_id(), $option, [ 'barrio_id', 'date' ], true );
		$this->request( 'PUT', '/columns/post/book', [ 'columns' => [ [ 'key' => 'barrio_id' ], [ 'key' => 'title' ], [ 'key' => 'date' ] ] ] );
		$this->assertSame( [ 'barrio_id', 'date' ], get_user_option( $option ), 'Moved, not added: hidden again by choice.' );

		$this->request( 'PUT', '/columns/post/book', [ 'columns' => [ [ 'key' => 'title' ], [ 'key' => 'date' ] ] ] );
		$this->request( 'PUT', '/columns/post/book', [ 'columns' => [ [ 'key' => 'title' ], [ 'key' => 'date' ], [ 'key' => 'barrio_id' ] ] ] );
		$this->assertSame( [ 'date' ], get_user_option( $option ), 'Removed and added again.' );
	}

	public function test_quick_edit_draws_the_row_with_the_columns_of_the_list(): void {
		$book = self::factory()->post->create( [ 'post_type' => 'book' ] );
		add_filter( 'wp_doing_ajax', '__return_true' );

		$_POST['action'] = 'heartbeat';
		ListScreen::quick_edit();
		$this->assertFalse( has_filter( 'manage_edit-book_columns' ), 'Only the answer that draws a row.' );
		$this->assertSame( 0, did_action( 'check_ajax_referer' ), 'Without checking a nonce at every heartbeat.' );

		$_POST['action']  = 'inline-save';
		$_POST['post_ID'] = (string) $book;
		ListScreen::quick_edit();
		$this->assertFalse( has_filter( 'manage_edit-book_columns' ), 'Not without the nonce of the quick edit.' );

		$_REQUEST['_inline_edit'] = wp_create_nonce( 'inlineeditnonce' );
		ListScreen::quick_edit();
		$this->assertSame( PHP_INT_MAX, has_filter( 'manage_edit-book_columns', [ ListScreen::class, 'columns' ] ) );
		$this->assertSame( 10, has_action( 'manage_book_posts_custom_column', [ ListScreen::class, 'cell' ] ) );
		$this->assertFalse( has_action( 'admin_enqueue_scripts', [ ListScreen::class, 'enqueue' ] ) );
	}

	public function test_the_columns_button_has_the_columns_to_choose_in_groups(): void {
		register_post_type(
			'album',
			[
				'public' => true,
				'label'  => 'Albums',
			]
		);
		register_taxonomy( 'mood', 'album', [ 'show_ui' => true ] );
		register_taxonomy_for_object_type( 'genre', 'album' );
		ColumnRepository::save(
			'post/album',
			[
				[ 'key' => 'title' ],
				[
					'key'   => 'barrio_slug',
					'label' => 'Path',
				],
				[ 'key' => 'flag' ],
			],
			[ 'date' ]
		);
		// WordPress e due plugin: un'icona con il nome in alt, come le bandiere di WPML.
		add_filter(
			'manage_edit-album_columns',
			static fn(): array => [
				'cb'    => '<input type="checkbox" />',
				'title' => 'Title',
				'date'  => 'Date',
				'stock' => '<span class="tips">Stock &amp; more</span>',
				'flag'  => '<img src="it.png" alt="Italiano">',
				'genre' => 'Genres',
			]
		);

		$this->load( 'album' );
		ListScreen::enqueue();

		$data = $this->data();
		$this->assertSame( 'post/album', $data['list'] );
		$this->assertSame( 'Columns of Albums', $data['title'] );
		$this->assertTrue( $data['saved'] );
		$this->assertSame(
			[
				[
					'key'   => 'title',
					'label' => null,
				],
				[
					'key'   => 'barrio_slug',
					'label' => 'Path',
				],
				[
					'key'   => 'flag',
					'label' => null,
				],
				[
					'key'   => 'stock',
					'label' => null,
				],
				[
					'key'   => 'genre',
					'label' => null,
				],
			],
			$data['shown'],
			'What the list shows, with the columns of a new plugin at the end.'
		);
		$names = array_column(
			array_map(
				static fn( array $group ): array => [
					'label' => $group['label'],
					'names' => array_column( $group['columns'], 'name', 'key' ),
				],
				$data['groups']
			),
			'names',
			'label'
		);
		$this->assertSame(
			[
				'title' => 'Title',
				'date'  => 'Date',
				'stock' => 'Stock & more',
				'flag'  => 'Italiano',
				'genre' => 'Genres',
			],
			$names['In the list'],
			'Also the removed ones, with a readable name.'
		);
		$this->assertSame( [ 'taxonomy-mood' => 'Tags' ], $names['Taxonomies'], 'Not genre, already in the list by its name, as WooCommerce does.' );
		$this->assertSame( 'Content', $data['groups'][2]['label'] );
		$this->assertContains( 'barrio_modified', array_column( $data['groups'][2]['columns'], 'key' ) );
		$this->assertStringContainsString( 'table-layout:auto', implode( '', (array) wp_styles()->get_data( 'list-tables', 'after' ) ), 'A saved list sizes the columns by their content.' );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'author' ] ) );
		wp_dequeue_script( 'barrio-columns' );
		ListScreen::enqueue();
		$this->assertFalse( wp_script_is( 'barrio-columns' ), 'The cells for everyone, the button only for who can change them.' );
	}

	public function test_a_custom_field_is_a_column_with_the_format_chosen(): void {
		$books = [];
		foreach ( [ '1234.50', '', '7' ] as $n => $price ) {
			$books[] = self::factory()->post->create(
				[
					'post_type'  => 'book',
					'meta_input' => '' === $price ? [] : [
						'price_eur' => $price,
						'isbn'      => "isbn-{$n}",
					],
				]
			);
		}
		$price = 'barrio_meta_' . md5( 'price_eur' );
		$isbn  = 'barrio_meta_' . md5( 'isbn' );

		$saved = $this->request(
			'PUT',
			'/columns/post/book',
			[
				'columns' => [
					[ 'key' => 'title' ],
					$this->field( 'price_eur', 'number' ) + [ 'label' => 'Prezzo' ],
					$this->field( 'isbn' ) + [ 'key' => 'ignored' ],
				],
			]
		);

		$this->assertSame( 200, $saved->get_status() );
		$this->assertSame( [ 'title', $price, $isbn ], array_column( $saved->get_data()['columns'], 'key' ), 'The key comes from the meta.' );
		$this->load( 'book' );
		$this->assertSame(
			[
				'title' => 'Title',
				$price  => 'Prezzo',
				$isbn   => 'isbn',
			],
			apply_filters( 'manage_edit-book_columns', [ 'title' => 'Title' ] )
		);
		$this->assertSame( '1,234.5', $this->cell( $price, $books[0] ) );
		$this->assertSame( '&#8212;', $this->cell( $price, $books[1] ) );
		$this->assertSame( 'isbn-2', $this->cell( $isbn, $books[2] ) );
		$this->assertSame( [ $books[2], $books[0], $books[1] ], $this->sorted( $price, 'asc' ), 'Sorted as numbers, without value at the end.' );
		$this->assertSame( [ $price, false ], apply_filters( 'manage_edit-book_sortable_columns', [] )[ $price ] );

		ListScreen::enqueue();
		$data = $this->data();
		$this->assertSame(
			[
				'key'    => $price,
				'label'  => 'Prezzo',
				'meta'   => 'price_eur',
				'format' => 'number',
			],
			array_column( $data['shown'], null, 'key' )[ $price ]
		);
		$this->assertSame( Format::custom(), $data['formats'] );
		$this->assertNotContains( $price, array_merge( ...array_map( static fn( array $group ): array => array_column( $group['columns'], 'key' ), $data['groups'] ) ), 'Removed, it is added again as a custom field, with its meta.' );
	}

	public function test_the_formats_of_a_custom_field_are_all_but_choices(): void {
		$this->assertSame( array_values( array_diff( array_column( Format::cases(), 'value' ), [ Format::Choices->value ] ) ), array_keys( Format::custom() ) );
	}

	public function test_the_dates_of_a_custom_field_are_read_as_the_meta_saves_them(): void {
		$values = [
			'acf'       => [ '20240305', DateStorage::Compact ],
			'day'       => [ '2024-03-05', DateStorage::Date ],
			'moment'    => [ '2024-03-05 14:30:00', DateStorage::DateTime ],
			'timestamp' => [ '1709649000', DateStorage::Timestamp ],
		];
		foreach ( $values as $meta => [ $value ] ) {
			self::factory()->post->create(
				[
					'post_type'  => 'book',
					'meta_input' => [ $meta => $value ],
				]
			);
		}
		self::factory()->post->create(
			[
				'post_type'  => 'book',
				'meta_input' => [
					'acf'    => '',
					'number' => '12345',
				],
			]
		);
		self::factory()->post->create( [ 'meta_input' => [ 'later' => 'tomorrow' ] ] );

		foreach ( $values as $meta => [ , $storage ] ) {
			$this->assertSame( $storage, CustomFields::storage( 'post/book', $meta ), $meta );
		}
		$this->assertSame( DateStorage::Date, CustomFields::storage( 'post/book', 'later' ), 'Without values in the list, the values of other types do not count.' );
		$this->assertSame( 'barrio_columns_not_dates', CustomFields::storage( 'post/post', 'later' )->get_error_code() );
		$this->assertSame( 'barrio_columns_not_dates', CustomFields::storage( 'post/book', 'number' )->get_error_code(), 'A short number is not a moment of 1970.' );

		$this->assertSame( 200, $this->request( 'PUT', '/columns/post/book', [ 'columns' => [ [ 'key' => 'title' ], $this->field( 'acf', 'date' ) ] ] )->get_status() );
		$this->assertSame( DateStorage::Compact, ColumnRepository::get( 'post/book' )['shown'][1]['storage'] );
		$refused = $this->request( 'PUT', '/columns/post/book', [ 'columns' => [ [ 'key' => 'title' ], $this->field( 'number', 'date' ) ] ] );
		$this->assertSame( 400, $refused->get_status() );
		$this->assertSame( 'The custom field number does not hold dates.', $refused->get_data()['message'] );
	}

	public function test_the_meta_keys_are_those_of_the_list(): void {
		self::factory()->post->create(
			[
				'post_type'  => 'book',
				'meta_input' => [
					'price' => '10',
					'_sku'  => 'A1',
				],
			]
		);
		self::factory()->post->create(
			[
				'post_type'  => 'book',
				'meta_input' => [ 'city' => 'Alba' ],
			]
		);
		self::factory()->post->create( [ 'meta_input' => [ 'post_only' => '1' ] ] );

		$keys = $this->request( 'GET', '/columns/post/book/meta-keys' );
		$this->assertSame( 200, $keys->get_status() );
		$this->assertSame( [ 'city', 'price' ], $keys->get_data(), 'Protected meta are not offered.' );
		$refused = $this->request( 'PUT', '/columns/post/book', [ 'columns' => [ [ 'key' => 'title' ], $this->field( '_sku' ) ] ] );
		$this->assertSame( 'barrio_columns_protected', $refused->get_data()['code'] );
		ColumnRepository::save(
			'post/book',
			[
				[ 'key' => 'title' ],
				[
					'meta'   => '_sku',
					'format' => Format::Text,
				],
			],
			[]
		);
		$this->load( 'book' );
		$this->assertSame( [ 'title' => 'Title' ], apply_filters( 'manage_edit-book_columns', [ 'title' => 'Title' ] ), 'A protected meta saved before is not shown.' );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'author' ] ) );
		$this->assertSame( 403, $this->request( 'GET', '/columns/post/book/meta-keys' )->get_status() );
	}

	public function test_every_format_filters_its_column(): void {
		$author = self::factory()->user->create( [ 'role' => 'author' ] );
		$genre  = self::factory()->term->create(
			[
				'taxonomy' => 'genre',
				'name'     => 'Romanzi',
			]
		);
		add_post_type_support( 'book', 'author' );
		add_filter( 'theme_book_templates', static fn(): array => [ 'wide.php' => 'Wide' ] );
		add_filter(
			'barrio_columns_sources',
			static fn( array $sources ): array => $sources + [
				'topics' => [
					'label'    => 'Topics',
					'group'    => 'Shop',
					'format'   => Format::Choices,
					'value'    => '__return_null',
					'meta'     => 'topics',
					'multiple' => true,
					'choices'  => [
						'news'   => 'News',
						'events' => 'Events',
					],
				],
				'shelf'  => [
					'label'    => 'Shelf',
					'group'    => 'Shop',
					'format'   => Format::Terms,
					'value'    => '__return_null',
					'meta'     => 'shelf',
					'taxonomy' => 'genre',
				],
			]
		);
		$meta  = [
			[
				'price'             => '10',
				'city'              => 'Torino',
				'featured'          => '1',
				'when'              => '20260115',
				'stamp'             => (string) strtotime( '2026-01-15 12:00:00 UTC' ),
				'site'              => 'https://alba.example',
				'rows'              => '3',
				'topics'            => [ 'news', 'events' ],
				'related'           => [ '7' ],
				'shelf'             => (string) $genre,
				'_wp_page_template' => 'wide.php',
				'_thumbnail_id'     => '5',
				'_edit_last'        => '1',
			],
			[
				'price'             => '9.5',
				'city'              => 'Alba',
				'featured'          => '0',
				'when'              => '20251231',
				'stamp'             => (string) strtotime( '2025-12-31 23:30:00 UTC' ),
				'rows'              => '0',
				'topics'            => [ 'events' ],
				'related'           => '',
				'_wp_page_template' => 'default',
			],
			[
				'price'   => '',
				'city'    => '',
				'when'    => '',
				'related' => [],
			],
			[],
		];
		$dates = [ '2026-01-15 10:00:00', '2025-12-31 10:00:00', '2025-06-01 10:00:00', '2024-01-01 10:00:00' ];
		$books = [];
		foreach ( $meta as $n => $values ) {
			$books[] = self::factory()->post->create(
				[
					'post_type'   => 'book',
					'post_title'  => [ 'Libro uno', 'Altro', 'Libro tre', 'Quattro' ][ $n ],
					'post_date'   => $dates[ $n ],
					'post_author' => 0 === $n ? $author : get_current_user_id(),
					'menu_order'  => $n,
					'meta_input'  => $values,
				]
			);
		}
		wp_set_object_terms( $books[0], $genre, 'genre' );
		wp_set_object_terms( $books[2], $genre, 'genre' );
		$field                        = static fn( string $meta, Format $format, ?DateStorage $storage = null ): array => [
			'meta'    => $meta,
			'format'  => $format,
			'storage' => $storage,
		];
		ColumnRepository::save(
			'post/book',
			[
				[ 'key' => 'title' ],
				$field( 'featured', Format::Boolean ),
				$field( 'when', Format::Date, DateStorage::Compact ),
				$field( 'stamp', Format::Date, DateStorage::Timestamp ),
				$field( 'site', Format::Link ),
				$field( 'rows', Format::Count ),
			],
			[]
		);
		$key                          = static fn( string $meta ): string => ColumnRepository::key( $meta );
		[ $one, $two, $three, $four ] = $books;
		$cases                        = [
			'Text contains, in any case'               => [ [ 'city' => ' tor ' ], [ $one ] ],
			'Link contains'                            => [ [ $key( 'site' ) => 'alba' ], [ $one ] ],
			'Number from'                              => [ [ 'price' => [ 'from' => '9.6' ] ], [ $one ] ],
			'Number from and to, with decimals'        => [
				[
					'price' => [
						'from' => '9.5',
						'to'   => '9.5',
					],
				],
				[ $two ],
			],
			'Number to, without the empty'             => [ [ 'price' => [ 'to' => '10' ] ], [ $one, $two ] ],
			'Date Ymd from'                            => [ [ $key( 'when' ) => [ 'from' => '2026-01-01' ] ], [ $one ] ],
			'Date Ymd to, without the empty'           => [ [ $key( 'when' ) => [ 'to' => '2025-12-31' ] ], [ $two ] ],
			'Timestamp, the whole day'                 => [
				[
					$key( 'stamp' ) => [
						'from' => '2025-12-31',
						'to'   => '2025-12-31',
					],
				],
				[ $two ],
			],
			'Date of the table'                        => [
				[
					'barrio_modified' => [
						'from' => '2025-12-01',
						'to'   => '2026-01-31',
					],
				],
				[ $one, $two ],
			],
			'Number of the table'                      => [ [ 'barrio_order' => [ 'from' => '2' ] ], [ $three, $four ] ],
			'Yes'                                      => [ [ $key( 'featured' ) => '1' ], [ $one ] ],
			'No, also without the meta'                => [ [ $key( 'featured' ) => '0' ], [ $two, $three, $four ] ],
			'A choice'                                 => [ [ 'barrio_template' => 'wide.php' ], [ $one ] ],
			'The choice of who has no meta'            => [ [ 'barrio_template' => 'default' ], [ $two, $three, $four ] ],
			'One of multiple choices'                  => [ [ 'topics' => 'events' ], [ $one, $two ] ],
			'With a value'                             => [ [ 'related' => '1' ], [ $one ] ],
			'Empty: missing, empty string, empty list' => [ [ 'related' => '0' ], [ $two, $three, $four ] ],
			'Rows: zero is empty'                      => [ [ $key( 'rows' ) => '0' ], [ $two, $three, $four ] ],
			'Featured image'                           => [ [ 'barrio_image' => '1' ], [ $one ] ],
			'Modified by'                              => [ [ 'barrio_modified_by' => '0' ], [ $two, $three, $four ] ],
			'Author'                                   => [ [ 'author' => (string) $author ], [ $one ] ],
			'Taxonomy'                                 => [ [ 'taxonomy-genre' => (string) $genre ], [ $one, $three ] ],
			'A term of the taxonomy of the source'     => [ [ 'shelf' => (string) $genre ], [ $one ] ],
			'Two filters in AND'                       => [
				[
					$key( 'featured' ) => '0',
					'taxonomy-genre'   => (string) $genre,
				],
				[ $three ],
			],
			'Values that are not of the format'        => [
				[
					'barrio_image'   => '2',
					'price'          => [ 'from' => 'cheap' ],
					$key( 'when' )   => [ 'from' => '2026-02-30' ],
					'topics'         => 'sport',
					'shelf'          => '0',
					'author'         => 'me',
					'taxonomy-genre' => [ (string) $genre ],
				],
				$books,
			],
			'Columns that do not filter'               => [
				[
					'barrio_id'     => (string) $one,
					'barrio_slug'   => 'libro',
					'barrio_status' => 'publish',
					'title'         => 'Libro',
					'categories'    => '1',
				],
				$books,
			],
		];
		foreach ( $cases as $case => [ $filters, $expected ] ) {
			$this->assertEqualsCanonicalizing( $expected, $this->filtered( 'book', $filters )->posts, $case );
		}

		$this->assertEqualsCanonicalizing( [ $three ], $this->filtered( 'book', [ $key( 'featured' ) => '0' ], [ 's' => 'Libro' ] )->posts, 'With the search.' );
		$this->assertEqualsCanonicalizing( [ $two, $three ], $this->filtered( 'book', [ $key( 'featured' ) => '0' ], [ 'm' => '2025' ] )->posts, 'With the filters of WordPress.' );
		$this->assertEqualsCanonicalizing( [ $three ], $this->filtered( 'book', [ 'related' => '0' ], [ 'genre' => 'romanzi' ] )->posts, 'With a term of WordPress.' );
		$page = $this->filtered(
			'book',
			[ $key( 'featured' ) => '0' ],
			[
				'posts_per_page' => 1,
				'paged'          => 2,
				'orderby'        => 'date',
				'order'          => 'DESC',
			]
		);
		$this->assertSame( [ $three ], $page->posts, 'With the pages.' );
		$this->assertSame( 3, $page->found_posts );
		$this->assertSame( [ $two, $four, $three ], $this->filtered( 'book', [ $key( 'featured' ) => '0' ], [ 'orderby' => 'price' ] )->posts, 'With a sort by meta.' );
	}

	public function test_the_columns_of_the_table_filter_on_their_field(): void {
		$parent = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$child  = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_parent' => $parent,
			]
		);
		$post   = self::factory()->post->create( [ 'post_excerpt' => 'Un articolo breve' ] );
		self::factory()->post->create();

		$this->assertSame( [ $child ], $this->filtered( 'page', [ 'barrio_parent' => '1' ] )->posts );
		$this->assertSame( [ $parent ], $this->filtered( 'page', [ 'barrio_parent' => '0' ] )->posts );
		$this->assertSame( [ $post ], $this->filtered( 'post', [ 'barrio_excerpt' => 'BREVE' ] )->posts );
		$this->assertSame(
			[],
			Filters::values(
				'post/page',
				[],
				[
					'barrio_image' => '1',
					'tags'         => '1',
				]
			),
			'Only the sources and the taxonomies of the list.'
		);
	}

	public function test_the_filters_panel_has_a_section_for_each_column_that_filters(): void {
		register_post_type(
			'novel',
			[
				'public'   => true,
				'label'    => 'Novels',
				'supports' => [ 'title', 'author', 'thumbnail' ],
			]
		);
		register_taxonomy_for_object_type( 'genre', 'novel' );
		$genre  = self::factory()->term->create(
			[
				'taxonomy' => 'genre',
				'name'     => 'Gialli & noir',
			]
		);
		$writer = self::factory()->user->create(
			[
				'role'         => 'author',
				'display_name' => 'Anna Rossi',
			]
		);
		self::factory()->post->create(
			[
				'post_type'   => 'novel',
				'post_author' => $writer,
			]
		);
		$featured = ColumnRepository::key( 'featured' );
		ColumnRepository::save(
			'post/novel',
			[
				[ 'key' => 'title' ],
				[ 'key' => 'barrio_image' ],
				[
					'key'   => 'barrio_modified',
					'label' => 'Changed',
				],
				[ 'key' => 'barrio_id' ],
				[ 'key' => 'taxonomy-genre' ],
				[
					'meta'   => 'featured',
					'format' => Format::Boolean,
				],
				[
					'meta'   => 'note',
					'format' => Format::Text,
				],
			],
			[ 'date' ]
		);
		add_filter(
			'manage_edit-novel_columns',
			static fn(): array => [
				'cb'     => '<input type="checkbox" />',
				'title'  => 'Title',
				'author' => 'Author',
				'date'   => 'Date',
				'stock'  => 'Stock',
			]
		);
		$_GET['barrio_filter'] = [
			'barrio_modified' => [ 'from' => '2026-01-01' ],
			'barrio_order'    => [ 'to' => '5' ],
			'barrio_image'    => 'everything',
		];

		set_current_screen( 'edit-novel' );
		ListScreen::posts();
		ListScreen::enqueue();
		$data = $this->data();

		$this->assertSame(
			[
				[ 'barrio_image', 'Featured image', 'choice' ],
				[ 'barrio_modified', 'Changed', 'date' ],
				[ 'taxonomy-genre', 'Genres', 'choice' ],
				[ $featured, 'featured', 'choice' ],
				[ ColumnRepository::key( 'note' ), 'note', 'text' ],
				[ 'author', 'Author', 'choice' ],
				[ 'barrio_order', 'Order', 'number' ],
			],
			array_map( static fn( array $section ): array => [ $section['key'], $section['label'], $section['type'] ], $data['filters'] ),
			'In the order of the list, then a filtered column that the list does not show.'
		);
		$options = array_column( $data['filters'], 'options', 'key' );
		$this->assertSame(
			[
				[
					'value' => '1',
					'label' => 'With a value',
				],
				[
					'value' => '0',
					'label' => 'Empty',
				],
			],
			$options['barrio_image']
		);
		$this->assertSame( [ 'Yes', 'No' ], array_column( $options[ $featured ], 'label' ) );
		$this->assertSame( [ (string) $genre ], array_column( $options['taxonomy-genre'], 'value' ) );
		$this->assertSame( [ 'Gialli & noir' ], array_column( $options['taxonomy-genre'], 'label' ), 'As text: WordPress saves the names with the entities.' );
		$this->assertSame( [ 'Anna Rossi' ], array_column( $options['author'], 'label' ), 'The authors of the type.' );
		$this->assertSame(
			[
				'barrio_modified' => [
					'from' => '2026-01-01',
					'to'   => '',
				],
				'barrio_order'    => [
					'from' => '',
					'to'   => '5',
				],
			],
			$data['values']
		);
		$this->assertArrayHasKey( 'groups', $data );

		wp_set_current_user( $writer );
		wp_deregister_script( 'barrio-columns' );
		ListScreen::posts();
		ListScreen::enqueue();
		$data = $this->data();
		$this->assertCount( 6, $data['filters'], 'The filters for everyone who opens the list.' );
		$this->assertSame( [ 'barrio_modified' ], array_keys( $data['values'] ), 'Not for a column that the list does not show, for who cannot add it.' );
		$this->assertArrayNotHasKey( 'groups', $data, 'The columns only for who can change them.' );
	}

	public function test_a_taxonomy_with_too_many_terms_is_in_the_panel_only_when_it_is_filtered(): void {
		// Un tipo solo di questo test: WordPress tiene in memoria le intestazioni delle liste già aperte.
		register_post_type(
			'essay',
			[
				'public' => true,
				'label'  => 'Essays',
			]
		);
		register_taxonomy_for_object_type( 'genre', 'essay' );
		ColumnRepository::save( 'post/essay', [ [ 'key' => 'title' ], [ 'key' => 'taxonomy-genre' ] ], [] );
		$genres  = self::factory()->term->create_many( 501, [ 'taxonomy' => 'genre' ] );
		$options = function (): ?array {
			wp_deregister_script( 'barrio-columns' );
			set_current_screen( 'edit-essay' );
			ListScreen::posts();
			ListScreen::enqueue();
			return array_column( $this->data()['filters'], 'options', 'key' )['taxonomy-genre'] ?? null;
		};

		$this->assertNull( $options() );

		$_GET['barrio_filter'] = [ 'taxonomy-genre' => (string) $genres[7] ];
		$this->assertSame( [ (string) $genres[7] ], array_column( (array) $options(), 'value' ), 'To take the filter away.' );

		unset( $_GET['barrio_filter'] );
		wp_delete_term( $genres[0], 'genre' );
		$this->assertCount( 500, (array) $options() );
	}

	public function test_the_extension_sources_are_checked(): void {
		$this->load( 'book' );

		$this->assertSame( '&#8212;', $this->cell( 'price', self::factory()->post->create( [ 'post_type' => 'book' ] ) ) );
		$this->assertSame( '', $this->cell( 'broken', 1 ), 'A source without format and value is skipped.' );
	}

	private function load( string $type ): void {
		set_current_screen( "edit-{$type}" );
		ListScreen::posts();
	}

	private function cell( string $column, int $id ): string {
		ob_start();
		do_action( 'manage_book_posts_custom_column', $column, $id );
		return (string) ob_get_clean();
	}

	/** @return list<int> */
	private function sorted( string $orderby, string $order ): array {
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

	/**
	 * La query della lista con i filtri dell'indirizzo.
	 *
	 * @param array<string, mixed> $filters
	 * @param array<string, mixed> $args
	 */
	private function filtered( string $type, array $filters, array $args = [] ): WP_Query {
		$_GET['barrio_filter'] = $filters;
		$this->load( $type );
		$query                   = new WP_Query();
		$GLOBALS['wp_the_query'] = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- la lista è la query principale.
		$query->query(
			$args + [
				'post_type'      => $type,
				'fields'         => 'ids',
				'posts_per_page' => -1,
			]
		);
		$query->posts = array_map( 'intval', $query->posts );
		return $query;
	}

	/** @return array<string, mixed> window.barrioColumns. */
	private function data(): array {
		return json_decode( (string) preg_replace( '/^window\.barrioColumns = |;$/', '', implode( '', wp_scripts()->get_data( 'barrio-columns', 'before' ) ) ), true );
	}

	/** @return array{meta: string, format: string} */
	private function field( string $meta, string $format = 'text' ): array {
		return compact( 'meta', 'format' );
	}

	/** @param array<string, mixed> $body */
	private function request( string $method, string $path, array $body = [] ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/barrio/v1' . $path );
		$request->set_body_params( $body );
		return rest_do_request( $request );
	}
}
