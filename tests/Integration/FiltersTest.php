<?php

namespace BarrioSuite\Tests\Integration;

use BarrioSuite\Alt\Module as Alt;
use BarrioSuite\Blocks\Module as Blocks;
use BarrioSuite\Chatbot\Knowledge;
use BarrioSuite\Columns\ListScreen;
use BarrioSuite\Duplicate\Module as Duplicate;
use BarrioSuite\Mail\Smtp;
use BarrioSuite\Performance\Module as Performance;
use Closure;
use Generator;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionParameter;
use stdClass;
use WP_Query;
use WP_REST_Request;
use WP_REST_Response;
use WP_Theme_JSON_Data;
use WP_UnitTestCase;

// Le funzioni di Barrio Suite e delle estensioni sui filtri di WordPress e di altri plugin (docs/development.md): ciò
// che ricevono lo ha già toccato chiunque, e un valore del tipo sbagliato torna com'è, senza un errore fatale.
final class FiltersTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		// Quelle che i moduli aggiungono solo in una schermata o con un'impostazione.
		Duplicate::admin_init();
		add_filter( 'image_editor_output_format', [ Performance::class, 'image_format' ] );
		add_filter( 'manage_edit-post_columns', [ ListScreen::class, 'columns' ] );
		add_filter( 'manage_edit-post_sortable_columns', [ ListScreen::class, 'sortable' ] );
		add_filter( 'posts_where', [ ListScreen::class, 'where' ], 10, 2 );
		add_filter( 'posts_clauses', [ ListScreen::class, 'clauses' ], 10, 2 );
	}

	public function test_a_value_of_the_wrong_type_goes_back_as_it_is(): void {
		$request = new WP_REST_Request( 'GET', '/' );
		$tested  = [];
		foreach ( $this->callbacks() as $hook => $callback ) {
			$rest = match ( $hook ) {
				'register_post_type_args'                    => [ 'book' ],
				'register_taxonomy_args'                     => [ 'genre', [ 'book' ] ],
				'map_meta_cap'                               => [ 'edit_post', 1, [ 1 ] ],
				'use_block_editor_for_post_type'             => [ 'post' ],
				'rest_pre_serve_request'                     => [ new WP_REST_Response(), $request, rest_get_server() ],
				'rest_request_before_callbacks'              => [ [], $request ],
				'update_attached_file', 'wp_update_attachment_metadata', 'wp_generate_attachment_metadata' => [ 1, 'update' ],
				'attachment_fields_to_edit', 'post_row_actions', 'page_row_actions' => [ self::factory()->post->create_and_get() ],
				'terms_clauses'                              => [ [ 'category' ], [] ],
				'posts_where', 'posts_clauses'               => [ new WP_Query() ],
				'wp_sitemaps_posts_query_args'               => [ 'post' ],
				'wp_sitemaps_taxonomies_query_args'          => [ 'category' ],
				'wp_sitemaps_add_provider'                   => [ 'posts' ],
				'wp_content_img_tag'                         => [ 'the_content', 1 ],
				'mcp_adapter_tools_list'                     => null,
				default                                      => match ( true ) {
					str_starts_with( $hook, 'auth_' )                       => [ '_barrio_seo_title', 1, 1 ],
					str_starts_with( $hook, 'handle_bulk_actions-edit-' )   => [ 'barrio_duplicate', [] ],
					str_ends_with( $hook, '_row_actions' )                  => [ self::factory()->category->create_and_get() ],
					default                                                 => $this->others( $callback ),
				},
			};
			if ( null === $rest ) {
				$this->assertContains( (string) $this->reflect( $callback )->getParameters()[0]->getType(), [ '', 'mixed' ], $hook );
				continue;
			}
			foreach ( [ null, new stdClass() ] as $value ) {
				$result = $callback( $value, ...$rest );
				if ( ! is_bool( $result ) && ! str_starts_with( $hook, 'sanitize_' ) ) {
					$this->assertSame( $value, $result, $hook );
				}
			}
			$tested[] = $hook;
		}
		// Uno di ogni gruppo: se la ricerca non trovasse più niente il test passerebbe da solo.
		foreach ( [ 'map_meta_cap', 'wp_mail_from', 'wp_theme_json_data_theme', 'wp_robots', 'terms_clauses', 'wp_content_img_tag', 'image_editor_output_format', 'posts_where', 'bulk_actions-edit-post', 'wp_privacy_personal_data_erasers', 'update_attached_file' ] as $hook ) {
			$this->assertContains( $hook, $tested );
		}
	}

	// Un plugin che registra un menu con la capability null, o che chiede un permesso senza utente.
	public function test_a_wrong_argument_after_the_first_does_no_harm(): void {
		$this->assertFalse( current_user_can( null ) ); // @phpstan-ignore argument.type (un plugin di terzi lo fa)
		update_option( 'barrio_own_caps', [ 'book' ] );
		$post = self::factory()->attachment->create_object( 'a.jpg', 0, [ 'post_author' => get_current_user_id() ] );
		$this->assertIsArray( map_meta_cap( 'edit_post', null, $post ) ); // @phpstan-ignore argument.type
		$this->assertTrue( Blocks::use_block_editor( true, null ) );
		$this->assertSame( [], Duplicate::post_row_actions( [], new stdClass() ) );
		$this->assertSame( [], Duplicate::term_row_actions( [], null ) );
		$this->assertSame( [], Alt::fields( [], null ) );
		$this->assertSame( '<img>', Alt::content_image( '<img>', null, null ) );
	}

	// Il plugin Gutenberg dà a wp_theme_json_data_theme il suo WP_Theme_JSON_Data_Gutenberg, che non estende quello di
	// WordPress.
	public function test_the_theme_json_of_gutenberg_takes_the_restrictions(): void {
		$gutenberg = new class() {
			/** @var array<string, mixed> */
			public array $added = [];

			/** @param array<string, mixed> $data */
			public function update_with( array $data ): self {
				$this->added = $data;
				return $this;
			}
		};
		$this->assertSame( $gutenberg, Blocks::theme_json( $gutenberg ) );
		$this->assertSame( [], $gutenberg->added, 'Not on the site.' );

		$user = self::factory()->user->create_and_get( [ 'role' => 'editor' ] );
		wp_set_current_user( $user->ID );
		update_option( 'barrio_blocks', [ 'roles' => [ 'editor' => array_fill_keys( [ 'h1', 'styles', 'code', 'lock', 'panels' ], true ) + [ 'disabled' => [] ] ] ] );
		set_current_screen( 'post' );
		$this->assertSame( $gutenberg, Blocks::theme_json( $gutenberg ) );
		$this->assertFalse( $gutenberg->added['settings']['color']['custom'] );
		$this->assertInstanceOf( WP_Theme_JSON_Data::class, Blocks::theme_json( new WP_Theme_JSON_Data() ) );
		set_current_screen( 'front' );
	}

	public function test_a_filter_that_forgets_to_return_does_not_stop_the_emails_or_the_editor(): void {
		add_filter( 'wp_mail_from', '__return_null' );
		add_filter( 'wp_mail_from_name', '__return_null' );
		add_filter( 'use_block_editor_for_post_type', '__return_null' );
		$this->assertNull( apply_filters( 'wp_mail_from', 'wordpress@example.org' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtro di WordPress.
		Smtp::save(
			[
				'from_email' => 'info@example.com',
				'from_name'  => 'Example',
			]
		);
		$this->assertSame( 'info@example.com', apply_filters( 'wp_mail_from', 'wordpress@example.org' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtro di WordPress.
		$this->assertSame( 'Example', apply_filters( 'wp_mail_from_name', 'WordPress' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtro di WordPress.
		$this->assertFalse( (bool) use_block_editor_for_post_type( 'post' ) );
	}

	// Le due funzioni che il chatbot mette sui filtri mentre legge un contenuto.
	public function test_the_chatbot_reads_a_content_with_blocks_and_shortcodes_replaced_by_others(): void {
		add_filter( 'pre_render_block', static fn( mixed $pre, array $block ): mixed => 'core/separator' === $block['blockName'] ? [] : $pre, 1, 2 );
		add_filter( 'pre_do_shortcode_tag', '__return_null', 1 );
		$post = self::factory()->post->create_and_get( [ 'post_content' => '<!-- wp:paragraph --><p>Testo [barrio_company]</p><!-- /wp:paragraph -->' ] );
		$read = ( new ReflectionMethod( Knowledge::class, 'content' ) )->invoke( null, $post );
		$this->assertStringContainsString( 'Testo', $read['text'] );
	}

	/** @return Generator<string, callable> Le funzioni di Barrio con un valore da restituire, per hook, tranne quelle sui nostri. */
	private function callbacks(): Generator {
		$plugin = dirname( __DIR__, 2 );
		foreach ( $GLOBALS['wp_filter'] as $hook => $filter ) {
			foreach ( $filter->callbacks as $callbacks ) {
				foreach ( array_column( $callbacks, 'function' ) as $callback ) {
					if ( str_starts_with( $hook, 'barrio_' ) || ! is_callable( $callback ) ) {
						continue;
					}
					$function = $this->reflect( $callback );
					$file     = (string) $function->getFileName();
					// Le azioni sono dichiarate void, o senza un tipo.
					$filters = $function->getNumberOfParameters() && ! in_array( (string) $function->getReturnType(), [ '', 'void', 'never' ], true );
					if ( $filters && preg_match( '#^' . preg_quote( $plugin, '#' ) . '/(src|modules|extensions)/#', $file ) ) {
						yield $hook => $callback;
					}
				}
			}
		}
	}

	/** @return list<mixed> Un valore vuoto del suo tipo per ogni argomento obbligatorio dopo il primo. */
	private function others( callable $callback ): array {
		$function = $this->reflect( $callback );
		return array_map(
			static fn( ReflectionParameter $parameter ): mixed => match ( (string) $parameter->getType() ) {
				'array'  => [],
				'string' => '',
				'object' => new stdClass(),
				default  => null,
			},
			array_slice( $function->getParameters(), 1, max( 0, $function->getNumberOfRequiredParameters() - 1 ) )
		);
	}

	private function reflect( callable $callback ): ReflectionFunction {
		return new ReflectionFunction( Closure::fromCallable( $callback ) );
	}
}
