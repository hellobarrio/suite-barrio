<?php

namespace BarrioSuite\Tests\Unit;

use PHPUnit\Framework\TestCase;

// Le estensioni con un Barrio Suite più vecchio di quello che chiedono, in un processo a parte: qui sono già collegate.
final class ExtensionsCoreTest extends TestCase {

	/** @return array<string, array{string}> */
	public static function extensions(): array {
		$slugs = array_map( 'basename', (array) glob( dirname( __DIR__, 2 ) . '/extensions/*', GLOB_ONLYDIR ) );
		return array_combine( $slugs, array_map( static fn( string $slug ): array => [ $slug ], $slugs ) );
	}

	/** @dataProvider extensions */
	public function test_with_an_older_core_only_a_notice_is_hooked( string $slug ): void {
		$code = sprintf(
			'define( "ABSPATH", %s );
			define( "BARRIO_SUITE_VERSION", "0.0.1" );
			define( "WP_PLUGIN_DIR", ABSPATH . "wp-content/plugins" );
			define( "WPMU_PLUGIN_DIR", ABSPATH . "wp-content/mu-plugins" );
			$wp_plugin_paths = [];
			require ABSPATH . "wp-includes/plugin.php";
			function load_plugin_textdomain() {}
			function wp_normalize_path( $path ) { return $path; }
			function acf_get_field_groups() {}
			function register_graphql_field() {}
			require %s;
			do_action( "plugins_loaded" );
			foreach ( [ "forms", "seo", "popups", "banners", "hours", "company", "chatbot", "columns", "agents" ] as $module ) {
				do_action( "barrio_{$module}_loaded" );
			}
			foreach ( $wp_filter as $hook => $added ) {
				if ( ! in_array( $hook, [ "admin_init", "plugins_loaded" ], true ) && ! preg_match( "/^barrio_[a-z]+_loaded$/", $hook ) ) {
					echo $hook, " ", implode( ",", array_keys( array_merge( ...$added->callbacks ) ) ), "\n";
				}
			}',
			var_export( ABSPATH, true ), // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- un percorso nel codice.
			var_export( dirname( __DIR__, 2 ) . "/extensions/{$slug}/{$slug}.php", true ) // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
		);
		exec( escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $code ) . ' 2>&1', $lines ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- il processo a parte.

		$this->assertSame( [ 'admin_notices barrio_' . str_replace( 'barrio-suite-', '', $slug ) . '_core_notice' ], $lines );
	}

	/** @dataProvider extensions */
	public function test_with_this_core_the_extension_is_not_stopped( string $slug ): void {
		$name = str_replace( 'barrio-suite-', '', $slug );
		$this->assertTrue( ( "barrio_{$name}_core" )() );
	}
}
