<?php

namespace BarrioSuite\Tests\Integration;

use BarrioSuite\Agents\Abilities;
use BarrioSuite\Agents\Changes;
use BarrioSuite\Agents\Module;
use BarrioSuite\Database\Db;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

// Agenti AI: Aspetto del tema attivo. I file del tema sono in AgentsThemeFilesTest.
final class AgentsThemeTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		remove_all_filters( 'barrio_agents_groups' );
		switch_theme( 'twentytwentyfive' );
	}

	public function tear_down(): void {
		parent::tear_down();
		wp_clean_themes_cache();
		wp_clean_theme_json_cache();
	}

	public function test_appearance_follows_the_kind_of_theme(): void {
		$names = static fn(): array => array_keys( array_filter( Abilities::rows(), static fn( array $row ): bool => 'appearance' === $row['group'] ) );
		$this->assertContains( 'appearance-update-part', $names() );
		$this->assertNotContains( 'appearance-update-css', $names(), 'A block theme has its CSS in the styles.' );

		switch_theme( 'twentytwentyone' );
		$this->assertSame( [ 'appearance-get-css', 'appearance-update-css' ], $names(), 'A classic theme has no Site Editor.' );
	}

	public function test_a_confirmation_shows_the_links_of_the_blocks_drawn_by_the_site(): void {
		$this->admin();
		$menu  = self::factory()->post->create(
			[
				'post_type'    => 'wp_navigation',
				'post_content' => '<!-- wp:navigation-link {"label":"Paga","url":"https://banca.it/"} /-->',
			]
		);
		$lines = static fn( string $content ): array => array_map(
			'array_values',
			Changes::lines(
				Abilities::rows()['appearance-update-navigation'],
				[
					'id'      => $menu,
					'content' => [ 'raw' => $content ],
				]
			)
		);

		$this->assertContains( [ 'Link', 'Paga (https://evil.example/)', true ], $lines( '<!-- wp:navigation-link {"label":"Paga","url":"https://evil.example/"} /-->' ) );
		$this->assertContains( [ 'Contains code', '<img onerror="alert(1)">', true ], $lines( '<!-- wp:navigation-link {"label":"Paga\u003cimg src=x onerror=alert(1)\u003e","url":"https://banca.it/"} /-->' ) );
	}

	public function test_who_cannot_change_the_theme_neither_sees_nor_uses_it(): void {
		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor );
		update_option( 'barrio_agents', $this->all() );
		$rows = Abilities::rows();

		$this->assertTrue( current_user_can( 'edit_posts' ), 'The routes of the templates let editors read them.' );
		$this->assertFalse( Abilities::usable( $rows['appearance-list-templates'] ) );
		$this->assertTrue( Abilities::usable( $rows['content-list'] ) );
		$this->assertSame( 403, $this->run_ability( 'appearance-list-templates' )->get_error_data()['status'] );
		$this->assertSame( [ [ 'denied' ] ], $this->log( 'status' ), 'Refusals are logged.' );

		$this->admin();
		$this->assertTrue( Abilities::usable( $rows['appearance-list-templates'] ) );
		$this->assertContains( 'twentytwentyfive//index', array_column( $this->run_ability( 'appearance-list-templates' ), 'id' ) );
	}

	public function test_a_template_part_of_the_theme_changes_in_pieces_and_undo_goes_back_to_the_file(): void {
		$this->admin();
		$part = $this->run_ability( 'appearance-get-part', [ 'id' => 'twentytwentyfive//header' ] );
		$this->assertSame( [ 'theme', 0 ], [ $part['source'], $part['wp_id'] ] );
		$text = $part['content']['raw'];
		$this->assertStringContainsString( 'twentytwentyfive/header', $text );

		$changed = $this->run_ability(
			'appearance-update-part',
			[
				'id'      => 'twentytwentyfive//header',
				'replace' => [
					[
						'old' => '"twentytwentyfive/header"',
						'new' => '"twentytwentyfive/header-large-title"',
					],
				],
			]
		);
		$this->assertSame( 'custom', $changed['source'] );
		$this->assertSame( str_replace( 'twentytwentyfive/header"', 'twentytwentyfive/header-large-title"', $text ), $changed['content']['raw'] );
		$this->assertSame( [ 'post', (string) $changed['wp_id'] ], $this->log( 'object_type', 'object_id' )[1], 'The log has the post of the template.' );

		$this->undo_last();
		$back = $this->run_ability( 'appearance-get-part', [ 'id' => 'twentytwentyfive//header' ] );
		$this->assertSame( [ 'theme', 0, $text ], [ $back['source'], $back['wp_id'], $back['content']['raw'] ], 'Undo is the Reset of the Site Editor.' );
	}

	public function test_a_saved_template_goes_back_as_it_was_and_a_new_one_goes_away(): void {
		$this->admin();
		$template = $this->run_ability(
			'appearance-create-template',
			[
				'slug'    => 'page-contatti',
				'title'   => 'Contatti',
				'content' => '<!-- wp:post-content /-->',
			]
		);
		$this->assertSame( 'twentytwentyfive//page-contatti', $template['id'] );
		$created = $this->log_id();
		$this->run_ability(
			'appearance-update-template',
			[
				'id'      => $template['id'],
				'content' => '<!-- wp:post-title /--><!-- wp:post-content /-->',
			]
		);
		$this->assertTrue( Abilities::rows()['appearance-update-template']['live'], 'The chat asks to confirm.' );

		$this->undo_last();
		$this->assertSame( '<!-- wp:post-content /-->', get_block_template( $template['id'] )->content );
		$this->assertSame( 200, $this->undo( $created )->get_status() );
		$this->assertNull( get_block_template( $template['id'] ) );
	}

	public function test_global_styles_and_navigations_are_written_and_undone(): void {
		$this->admin();
		$styles = $this->run_ability( 'appearance-get-styles' );
		$this->assertArrayHasKey( 'palette', $styles['theme']['settings']['color'] );
		$text = [ 'color' => [ 'text' => 'var:preset|color|contrast' ] ];
		$this->run_ability(
			'appearance-update-styles',
			[
				'id'     => $styles['id'],
				'styles' => $text,
			]
		);
		$saved = $this->run_ability( 'appearance-get-styles' )['saved'];
		$this->assertSame( [ 'color' => [ 'text' => 'var(--wp--preset--color--contrast)' ] ], $saved['styles'], 'The route of the core gives the presets as CSS.' );
		$this->run_ability(
			'appearance-update-styles',
			[
				'id'     => $styles['id'],
				'styles' => $text + [ 'elements' => [ 'link' => [ 'color' => [ 'text' => 'var:preset|color|accent-1' ] ] ] ],
			]
		);
		$this->undo_last();
		wp_clean_theme_json_cache();
		$this->assertEquals( $saved, $this->run_ability( 'appearance-get-styles' )['saved'] );

		$navigation = self::factory()->post->create(
			[
				'post_type'    => 'wp_navigation',
				'post_status'  => 'publish',
				'post_title'   => 'Navigation',
				'post_content' => '<!-- wp:navigation-link {"label":"Libri","url":"/libri/"} /-->',
			]
		);
		$this->run_ability(
			'appearance-update-navigation',
			[
				'id'      => $navigation,
				'replace' => [
					[
						'old' => '"Libri"',
						'new' => '"Catalogo"',
					],
				],
			]
		);
		$this->assertStringContainsString( 'Catalogo', get_post_field( 'post_content', $navigation ) );
		$this->undo_last();
		$this->assertStringContainsString( '"Libri"', get_post_field( 'post_content', $navigation ) );
	}

	public function test_a_classic_theme_has_its_additional_css(): void {
		switch_theme( 'twentytwentyone' );
		$this->admin();
		$this->assertSame( [ 'css' => '' ], $this->run_ability( 'appearance-get-css' ) );
		$this->run_ability( 'appearance-update-css', [ 'css' => 'body { color: #222; }' ] );
		$this->assertSame( 'body { color: #222; }', wp_get_custom_css() );
		$this->assertSame( 'barrio_theme_css', $this->run_ability( 'appearance-update-css', [ 'css' => '</style><script>alert(1)</script>' ] )->get_error_code() );

		$this->undo_last();
		$this->assertSame( '', wp_get_custom_css() );
	}

	private function admin(): void {
		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
		update_option( 'barrio_agents', $this->all() );
	}

	/** @return array<string, array<string, array<string, bool>>> */
	private function all(): array {
		return array_fill_keys( [ 'mcp', 'chat' ], array_map( static fn( array $switches ): array => array_fill_keys( $switches, true ), Module::groups() ) );
	}

	/** @param array<string, mixed> $input */
	private function run_ability( string $name, ?array $input = null ): mixed {
		// Le abilities si registrano all'avvio, con il tema a blocchi.
		return wp_has_ability( Abilities::CATEGORY . "/{$name}" ) ? wp_get_ability( Abilities::CATEGORY . "/{$name}" )->execute( $input ) : Abilities::execute( $name, Abilities::rows()[ $name ], (array) $input );
	}

	/** @param array<string, mixed> $params */
	private function rest( string $method, string $route, array $params = [] ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		'GET' === $method ? $request->set_query_params( $params ) : $request->set_body_params( $params );
		return rest_do_request( $request );
	}

	private function undo( int $id ): WP_REST_Response {
		return $this->rest( 'POST', "/barrio/v1/agents/log/{$id}/undo" );
	}

	private function undo_last(): void {
		$this->assertSame( 200, $this->undo( $this->log_id() )->get_status() );
	}

	private function log_id(): int {
		global $wpdb;
		return (int) Db::var( $wpdb->prepare( 'SELECT MAX(id) FROM %i WHERE revert IS NOT NULL', Db::table( 'agents_log' ) ) );
	}

	/** @return list<list<string|null>> */
	private function log( string ...$columns ): array {
		return array_map( 'array_values', Db::rows( 'SELECT ' . implode( ', ', $columns ) . ' FROM ' . Db::table( 'agents_log' ) . ' ORDER BY id' ) );
	}
}
