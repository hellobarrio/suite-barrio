<?php

namespace BarrioSuite\Tests\Integration;

use BarrioSuite\Admin;
use BarrioSuite\AiUsage;
use BarrioSuite\Alt\Module as Alt;
use BarrioSuite\Forms\Module;
use BarrioSuite\Modules;
use BarrioSuite\Plugin;
use BarrioSuite\Popups\Module as Popups;
use BarrioSuite\Requirements;
use WP_UnitTestCase;

final class PluginTest extends WP_UnitTestCase {

	public function test_boots_on_plugins_loaded(): void {
		$this->assertSame( 10, has_action( 'plugins_loaded', [ Plugin::class, 'boot' ] ) );
	}

	public function test_forms_module_boots_once_its_schema_is_current(): void {
		$this->assertSame( '6', get_option( 'barrio_forms_db_version' ) );
		$this->assertSame( 10, has_action( 'deleted_user', [ Module::class, 'forget_user' ] ) );
	}

	public function test_capabilities_are_assigned_by_a_migration(): void {
		$this->assertTrue( get_role( 'administrator' )->has_cap( 'barrio_manage_forms' ) );
		$this->assertTrue( get_role( 'administrator' )->has_cap( 'barrio_manage_entries' ) );
		$this->assertTrue( get_role( 'editor' )->has_cap( 'barrio_manage_entries' ) );
		$this->assertFalse( get_role( 'editor' )->has_cap( 'barrio_manage_forms' ) );
		$this->assertFalse( get_role( 'author' )->has_cap( 'barrio_manage_entries' ) );
	}

	public function test_a_label_cannot_leave_the_script_of_the_pages_open(): void {
		register_post_type(
			'book',
			[
				'label'   => 'Books <!--<script>',
				'show_ui' => true,
			]
		);
		Admin::enqueue();
		$data = implode( '', (array) wp_scripts()->get_data( 'barrio-admin', 'before' ) );
		wp_deregister_script( 'barrio-admin' );

		$this->assertStringContainsString( 'Books ', $data );
		$this->assertStringNotContainsString( '<', $data );
	}

	// Chi non ha la capability di alcun modulo avrebbe solo la Bacheca, vuota.
	public function test_the_menu_is_for_who_can_open_more_than_the_dashboard(): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$names = [ 'menu', 'submenu', '_registered_pages', '_parent_pages', 'admin_page_hooks', '_wp_submenu_nopriv' ];
		$saved = array_map( static fn( string $name ): mixed => $GLOBALS[ $name ] ?? null, $names );
		$shown = [];
		foreach ( [ 'subscriber', 'contributor', 'author', 'editor', 'administrator' ] as $role ) {
			foreach ( $names as $name ) {
				$GLOBALS[ $name ] = []; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- i menu di WordPress.
			}
			remove_all_actions( 'load-toplevel_page_barrio' );
			wp_set_current_user( self::factory()->user->create( [ 'role' => $role ] ) );
			do_action( 'admin_menu' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- hook di WordPress.
			// Il menu, e la pagina che dal suo indirizzo risponde 403.
			$shown[ $role ] = [ in_array( 'barrio', array_column( $GLOBALS['menu'], 2 ), true ), isset( $GLOBALS['wp_filter']['load-toplevel_page_barrio'][0] ) ];
		}
		foreach ( $names as $index => $name ) {
			$GLOBALS[ $name ] = $saved[ $index ]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- i menu di WordPress.
		}

		$this->assertSame( 10, has_action( 'load-toplevel_page_barrio', [ Admin::class, 'enqueue' ] ), 'The hook of the Dashboard.' );
		$this->assertSame(
			[
				'subscriber'    => [ false, true ],
				'contributor'   => [ false, true ],
				'author'        => [ true, false ],
				'editor'        => [ true, false ],
				'administrator' => [ true, false ],
			],
			$shown
		);
	}

	// Barrio → AI: a chi apre la scheda di un modulo dell'AI acceso, e sempre agli amministratori.
	public function test_the_ai_page_is_for_who_opens_one_of_its_tabs(): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$names = [ 'menu', 'submenu', '_registered_pages', '_parent_pages', 'admin_page_hooks', '_wp_submenu_nopriv' ];
		$saved = array_map( static fn( string $name ): mixed => $GLOBALS[ $name ] ?? null, $names );
		$shown = function ( string $role, bool $alt ) use ( $names ): bool {
			foreach ( $names as $name ) {
				$GLOBALS[ $name ] = []; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- i menu di WordPress.
			}
			wp_set_current_user( self::factory()->user->create( [ 'role' => $role ] ) );
			Admin::menu();
			if ( $alt ) {
				Alt::menu();
			}
			Admin::menu_end();
			return in_array( 'barrio-ai', array_column( $GLOBALS['submenu']['barrio'] ?? [], 2 ), true );
		};

		$this->assertSame( [ false, true, false, true ], [ $shown( 'contributor', true ), $shown( 'author', true ), $shown( 'author', false ), $shown( 'administrator', false ) ], 'Alt text off, the authors do not see it.' );
		get_role( 'contributor' )->add_cap( 'barrio_generate_alt' );
		$alone = $shown( 'contributor', true );
		get_role( 'contributor' )->remove_cap( 'barrio_generate_alt' );
		$this->assertFalse( $alone, 'The permission without the media opens nothing: no empty page.' );

		foreach ( $names as $index => $name ) {
			$GLOBALS[ $name ] = $saved[ $index ]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- i menu di WordPress.
		}
	}

	// In CI gira su MySQL 8.0 e MariaDB 10.5, le versioni minime.
	public function test_database_meets_requirements(): void {
		$this->assertTrue( Requirements::met( ...Requirements::server() ) );
	}

	// La correzione della seconda revisione di WordPress.org: senza i requisiti niente migrazioni, i moduli con lo schema
	// arretrato restano spenti e l'avviso lo dice. Il plugin è già partito (tests/bootstrap.php): si riparte.
	public function test_without_the_requirements_nothing_migrates_and_a_module_behind_stays_off(): void {
		$version = (int) get_option( 'barrio_forms_db_version' );
		update_option( 'barrio_forms_db_version', $version - 1 );
		remove_action( 'deleted_user', [ Module::class, 'forget_user' ] );
		remove_action( 'wp_enqueue_scripts', [ Popups::class, 'enqueue' ] );
		add_filter( 'query', static fn( string $query ): string => 'SELECT VERSION()' === $query ? "SELECT '5.7.44'" : $query );
		$texts = 0;
		add_filter(
			'gettext_barrio-suite',
			static function ( string $text ) use ( &$texts ): string {
				++$texts;
				return $text;
			}
		);

		Plugin::boot();

		$this->assertSame( 0, $texts, 'No text before after_setup_theme: it would load the translations too early.' );
		$this->assertSame( $version - 1, (int) get_option( 'barrio_forms_db_version' ) );
		$this->assertFalse( has_action( 'deleted_user', [ Module::class, 'forget_user' ] ), 'Forms stays off.' );
		$this->assertSame( 10, has_action( 'wp_enqueue_scripts', [ Popups::class, 'enqueue' ] ), 'A module up to date starts.' );
		set_current_screen( 'dashboard' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->assertStringContainsString( 'This site uses 5.7.44.', get_echo( 'do_action', [ 'admin_notices' ] ) );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertStringNotContainsString( 'Barrio Suite', get_echo( 'do_action', [ 'admin_notices' ] ) );

		update_option( 'barrio_core_db_version', (int) get_option( 'barrio_core_db_version' ) - 1 );
		remove_action( 'wp_enqueue_scripts', [ Popups::class, 'enqueue' ] );
		remove_action( 'rest_api_init', [ AiUsage::class, 'register' ] );
		Plugin::boot();
		$this->assertFalse( has_action( 'wp_enqueue_scripts', [ Popups::class, 'enqueue' ] ), 'With the core behind every module stays off.' );
		$this->assertFalse( has_action( 'rest_api_init', [ AiUsage::class, 'register' ] ), 'And the AI usage has no routes without its table.' );
	}

	// Un database sotto requisito non costa le stesse query a ogni pagina del sito, e la cache di pagina resta.
	public function test_without_the_requirements_the_server_is_checked_every_hour(): void {
		global $wpdb;
		foreach ( [ 'core', ...array_keys( Modules::ALL ) ] as $module ) {
			delete_option( "barrio_{$module}_db_version" );
		}
		add_filter( 'query', static fn( string $query ): string => 'SELECT VERSION()' === $query ? "SELECT '5.7.44'" : $query );
		$boot = static function () use ( $wpdb ): int {
			wp_cache_flush();
			wp_load_alloptions();
			$queries = $wpdb->num_queries;
			Plugin::boot();
			return $wpdb->num_queries - $queries;
		};
		$boot();

		$this->assertLessThanOrEqual( 1, $boot() );
		$this->assertFalse( has_action( 'send_headers', 'nocache_headers' ) );

		update_option( 'barrio_unmet_server', [ 'until' => time() - 1 ] + get_option( 'barrio_unmet_server' ) );
		$this->assertGreaterThan( 1, $boot(), 'After an hour it looks again.' );
		$this->assertGreaterThan( time(), get_option( 'barrio_unmet_server' )['until'] );
	}

	// La pagina esce senza un modulo acceso mentre un'altra richiesta migra: una cache di pagina non la deve tenere.
	public function test_a_page_without_a_module_that_is_behind_is_not_cached(): void {
		Plugin::boot();
		$this->assertFalse( has_action( 'send_headers', 'nocache_headers' ) );

		update_option( 'barrio_forms_db_version', (int) get_option( 'barrio_forms_db_version' ) - 1 );
		set_transient( 'barrio_forms_db_version_failed', 'Error' );
		update_option( Modules::OPTION, [ 'forms' ] );
		Plugin::boot();
		$this->assertFalse( has_action( 'send_headers', 'nocache_headers' ), 'A module turned off is not in the page.' );

		update_option( Modules::OPTION, [] );
		Plugin::boot();
		$this->assertSame( 10, has_action( 'send_headers', 'nocache_headers' ) );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
	}

	// Garantisce che il ramo "con WPGraphQL" della CI lo carichi davvero.
	public function test_wpgraphql_loaded_only_when_requested(): void {
		$this->assertSame( (bool) getenv( 'WP_GRAPHQL' ), class_exists( 'WPGraphQL' ) );
	}

	// Lo stesso per MCP Adapter.
	public function test_mcp_adapter_loaded_only_when_requested(): void {
		$this->assertSame( (bool) getenv( 'WP_MCP' ), class_exists( 'WP\MCP\Core\McpAdapter' ) );
	}
}
