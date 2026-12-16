<?php

namespace BarrioSuite\Tests\Integration;

use BarrioSuite\Agents\Abilities;
use BarrioSuite\Agents\Module;
use BarrioSuite\Database\Db;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

// Agenti AI: Codice del tema, i file del tema attivo. Si scrivono in temi in una cartella temporanea, mai nei temi del
// sito di prova.
final class AgentsThemeFilesTest extends WP_UnitTestCase {

	private string $root = '';

	/** @var list<string> */
	private array $directories = [];

	/** @var list<string> Gli indirizzi delle prove dal vivo, senza la chiave. */
	private array $tried = [];

	// L'header Authorization dell'ultima prova dal vivo.
	private ?string $authorization = null;

	// Cosa risponde il sito alla prova dal vivo: true, l'errore fatale, o null se non risponde.
	private mixed $site = true;

	public function set_up(): void {
		parent::set_up();
		remove_all_filters( 'barrio_agents_groups' );
		$this->directories = $GLOBALS['wp_theme_directories'];
		switch_theme( 'twentytwentyfive' );
		add_filter( 'pre_http_request', [ $this, 'scrape' ], 10, 3 );
	}

	public function tear_down(): void {
		unset( $_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'] );
		if ( '' !== $this->root ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
			( new \WP_Filesystem_Direct( null ) )->delete( $this->root, true );
		}
		$GLOBALS['wp_theme_directories'] = $this->directories; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- le cartelle dei temi di prima.
		parent::tear_down();
		search_theme_directories( true );
		wp_clean_themes_cache();
		wp_clean_theme_json_cache();
	}

	/**
	 * La risposta del sito alla prova dal vivo, come la scrive wp_finalize_scraping_edited_file_errors().
	 *
	 * @param false|array<string, mixed> $pre
	 * @param array<string, mixed>       $args
	 * @return false|array<string, mixed>
	 */
	public function scrape( false|array $pre, array $args, string $url ): false|array {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		if ( ! isset( $query['wp_scrape_key'] ) ) {
			return $pre;
		}
		$this->tried[]       = remove_query_arg( [ 'wp_scrape_key', 'wp_scrape_nonce' ], $url );
		$this->authorization = $args['headers']['Authorization'] ?? null;
		$key                 = (string) $query['wp_scrape_key'];
		$this->assertSame( get_transient( "scrape_key_{$key}" ), $query['wp_scrape_nonce'] );
		return [
			'headers'  => [],
			'body'     => null === $this->site ? '<html>Bad gateway</html>' : "0\n###### wp_scraping_result_start:{$key} ######\n" . wp_json_encode( $this->site ) . "\n###### wp_scraping_result_end:{$key} ######\n",
			'response' => [
				'code'    => null === $this->site ? 502 : 400,
				'message' => '',
			],
			'cookies'  => [],
			'filename' => null,
		];
	}

	public function test_code_follows_the_file_editing_of_the_site(): void {
		$names = static fn(): array => array_keys( array_filter( Abilities::rows(), static fn( array $row ): bool => in_array( $row['group'], [ 'appearance', 'code' ], true ) ) );
		$this->assertContains( 'code-update-file', $names() );

		switch_theme( 'twentytwentyone' );
		$this->assertSame( [ 'appearance-get-css', 'appearance-update-css', 'code-list-files', 'code-get-file', 'code-search', 'code-create-file', 'code-update-file', 'code-delete-file' ], $names(), 'After Appearance.' );

		add_filter( 'file_mod_allowed', '__return_false' );
		$this->assertSame( [ 'appearance-get-css', 'appearance-update-css' ], $names(), 'Without file editing, as with DISALLOW_FILE_EDIT.' );
		$this->admin();
		$this->assertStringContainsString( 'DISALLOW_FILE_EDIT', $this->rest( 'GET', '/barrio/v1/agents' )->get_data()['code']['off'], 'The Tools card says why.' );
	}

	public function test_who_cannot_edit_the_theme_files_neither_sees_nor_uses_them(): void {
		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor );
		update_option( 'barrio_agents', $this->all() );
		$this->assertFalse( Abilities::usable( Abilities::rows()['code-list-files'] ) );
		$this->assertSame( 403, $this->run_ability( 'code-list-files' )->get_error_data()['status'] );
		$this->assertSame( [ [ 'denied' ] ], $this->log( 'status' ), 'Refusals are logged.' );
	}

	public function test_the_files_of_the_theme_and_of_its_parent_are_listed_read_and_searched(): void {
		$this->child();
		$this->admin();
		$files = $this->run_ability( 'code-list-files' );
		$this->assertSame( [ 'barrio-child', 'twentytwentyfive' ], [ $files['theme'], $files['parent'] ] );
		$this->assertContains( 'barrio-child/functions.php', $files['files'] );
		$this->assertContains( 'twentytwentyfive/theme.json', $files['files'] );
		$this->assertNotContains( 'twentytwentyfive/screenshot.png', $files['files'], 'Only the types of the theme file editor.' );

		$this->assertSame(
			[
				'file'    => 'barrio-child/functions.php',
				'content' => "<?php\n\nfunction barrio_child_setup() {}\n",
				'lines'   => 4,
				'from'    => 1,
				'to'      => 4,
			],
			$this->run_ability( 'code-get-file', [ 'file' => 'barrio-child/functions.php' ] )
		);
		file_put_contents( "{$this->root}/barrio-child/long.css", str_repeat( str_repeat( 'a', 999 ) . "\n", 100 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$long = $this->run_ability( 'code-get-file', [ 'file' => 'barrio-child/long.css' ] );
		$this->assertSame( [ 1, 80, 81, 101 ], [ $long['from'], $long['to'], $long['next'], $long['lines'] ], 'In pieces of whole lines.' );
		$this->assertSame(
			101,
			$this->run_ability(
				'code-get-file',
				[
					'file'   => 'barrio-child/long.css',
					'offset' => 81,
				]
			)['to']
		);
		$this->assertSame( 'barrio_theme_path', $this->run_ability( 'code-get-file', [ 'file' => 'functions.php' ] )->get_error_code(), 'The path starts with the folder of the theme.' );

		$found = $this->run_ability( 'code-search', [ 'text' => 'BARRIO_CHILD_SETUP' ] );
		$this->assertSame(
			[
				'items' => [
					[
						'file' => 'barrio-child/functions.php',
						'line' => 3,
						'text' => 'function barrio_child_setup() {}',
					],
				],
				'total' => 1,
			],
			$found
		);
	}

	public function test_files_are_created_changed_and_deleted_and_each_one_undone(): void {
		$this->child();
		$this->admin();
		$functions = "{$this->root}/barrio-child/functions.php";
		$before    = file_get_contents( $functions ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		$this->assertSame(
			[
				'file'  => 'barrio-child/inc/hooks.php',
				'lines' => 1,
			],
			$this->run_ability(
				'code-create-file',
				[
					'file'    => 'barrio-child/inc/hooks.php',
					'content' => '<?php add_filter( "excerpt_length", fn() => 30 );',
				]
			)
		);
		$this->assertSame( [ admin_url( 'admin-ajax.php?action=barrio_theme_check' ), home_url( '/' ) ], $this->tried, 'The live check of the core: the admin, as far as admin_init, and the home.' );
		$this->assertSame(
			409,
			$this->run_ability(
				'code-create-file',
				[
					'file'    => 'barrio-child/inc/hooks.php',
					'content' => '',
				]
			)->get_error_data()['status']
		);
		$created = $this->log_id();

		$this->run_ability(
			'code-update-file',
			[
				'file'    => 'barrio-child/functions.php',
				'replace' => [
					[
						'old' => 'function barrio_child_setup() {}',
						'new' => "require __DIR__ . '/inc/hooks.php';",
					],
				],
			]
		);
		$this->assertStringContainsString( 'inc/hooks.php', file_get_contents( $functions ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$changed = $this->log_id();

		$this->run_ability( 'code-delete-file', [ 'file' => 'barrio-child/readme.txt' ] );
		$this->assertFileDoesNotExist( "{$this->root}/barrio-child/readme.txt" );
		$rows = array_filter( $this->rest( 'GET', '/barrio/v1/agents/log' )->get_data()['rows'], static fn( array $row ): bool => $row['undo'] );
		$this->assertSame(
			[ 'Delete a theme file: barrio-child/readme.txt', 'Update a theme file: barrio-child/functions.php', 'Create a theme file: barrio-child/inc/hooks.php' ],
			array_values( array_map( static fn( array $row ): string => "{$row['summary']}: {$row['object']}", $rows ) ),
			'The log says which file changed.'
		);

		$this->undo_last();
		$this->assertSame( "Barrio Child\n", file_get_contents( "{$this->root}/barrio-child/readme.txt" ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame( 200, $this->undo( $changed )->get_status() );
		$this->assertSame( $before, file_get_contents( $functions ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame( 200, $this->undo( $created )->get_status() );
		$this->assertFileDoesNotExist( "{$this->root}/barrio-child/inc/hooks.php" );
	}

	public function test_php_that_breaks_the_site_never_stays_written(): void {
		$this->child();
		$this->admin();
		$functions = "{$this->root}/barrio-child/functions.php";
		$before    = file_get_contents( $functions ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$write     = fn( string $text ): mixed => $this->run_ability(
			'code-update-file',
			[
				'file'    => 'barrio-child/functions.php',
				'content' => $text,
			]
		);

		$syntax = $write( "<?php\n\nfunction barrio_child_setup() {\n" );
		$this->assertSame( 'barrio_theme_syntax', $syntax->get_error_code() );
		$this->assertStringStartsWith( 'Syntax error on line 4 of barrio-child/functions.php', $syntax->get_error_message() );
		$this->assertSame( [], $this->tried, 'Refused before writing.' );

		$this->site = [
			'type'    => E_COMPILE_ERROR,
			'message' => 'Cannot redeclare function barrio_child_setup() (previously declared in wp-content/themes/barrio-child/functions.php:3)',
			'file'    => 'wp-content/themes/barrio-child/functions.php',
			'line'    => 4,
		];
		$fatal      = $write( "<?php\n\nfunction barrio_child_setup() {}\nfunction barrio_child_setup() {}\n" );
		$this->assertSame( 'barrio_theme_php', $fatal->get_error_code() );
		$this->assertStringContainsString( 'Cannot redeclare function barrio_child_setup()', $fatal->get_error_message() );
		$this->assertStringContainsString( 'on line 4', $fatal->get_error_message() );
		$this->assertSame( $before, file_get_contents( $functions ), 'Back as it was.' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame( [ admin_url( 'admin-ajax.php?action=barrio_theme_check' ) ], $this->tried, 'The home is not tried after the admin stopped.' );

		$this->site = null;
		$this->assertSame(
			500,
			$this->run_ability(
				'code-create-file',
				[
					'file'    => 'barrio-child/extra.php',
					'content' => '<?php',
				]
			)->get_error_data()['status']
		);
		$this->assertFileDoesNotExist( "{$this->root}/barrio-child/extra.php", 'Without the live check PHP is not written, as in the core.' );
		$this->assertTrue(
			$this->run_ability(
				'code-create-file',
				[
					'file'    => 'barrio-child/extra.css',
					'content' => 'a{}',
				]
			)['lines'] > 0,
			'The other files need no live check.'
		);

		$this->assertSame(
			'barrio_theme_syntax',
			$this->run_ability(
				'code-create-file',
				[
					'file'    => 'barrio-child/theme.json',
					'content' => '{"version": 3,}',
				]
			)->get_error_code()
		);
		$this->assertSame( [ 'error', 'error', 'error', 'ok', 'error' ], array_column( $this->log( 'status' ), 0 ) );
	}

	public function test_only_the_files_of_the_editor_inside_the_active_theme_are_written(): void {
		$this->child();
		$this->admin();
		$create = fn( string $file ): string => $this->run_ability(
			'code-create-file',
			[
				'file'    => $file,
				'content' => 'x',
			]
		)->get_error_code();

		$this->assertSame( 'barrio_theme_path', $create( 'barrio-child/../../wp-config.php' ) );
		$this->assertSame( 'barrio_theme_path', $create( 'barrio-child/inc/../../escape.txt' ) );
		$this->assertSame( 'barrio_theme_type', $create( 'barrio-child/.htaccess' ) );
		$this->assertSame( 'barrio_theme_type', $create( 'barrio-child/logo.png' ) );
		$this->assertSame( 'barrio_theme_parent', $create( 'twentytwentyfive/extra.css' ), 'The parent is only read: its update would delete the change.' );
		// Una cartella del test, che la pulizia svuota anche attraverso il link.
		wp_mkdir_p( "{$this->root}/outside" );
		symlink( "{$this->root}/outside", "{$this->root}/barrio-child/out" );
		$this->assertSame( 'barrio_theme_path', $create( 'barrio-child/out/x.txt' ), 'Not through a link out of the theme.' );
		file_put_contents( "{$this->root}/outside/secret.txt", 'BARRIO_OUTSIDE' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->assertSame( 0, $this->run_ability( 'code-search', [ 'text' => 'BARRIO_OUTSIDE' ] )['total'], 'Nor searched through it.' );
		$this->assertNotContains( 'barrio-child/out/secret.txt', $this->run_ability( 'code-list-files' )['files'] );
		symlink( "{$this->root}/missing.php", "{$this->root}/barrio-child/broken.php" );
		symlink( "{$this->root}/missing", "{$this->root}/barrio-child/gone" );
		$this->assertSame( 'barrio_theme_path', $create( 'barrio-child/broken.php' ), 'Not through a broken link.' );
		$this->assertSame( 'barrio_theme_path', $create( 'barrio-child/gone/x.txt' ) );
		$this->assertFileDoesNotExist( "{$this->root}/missing.php" );
		$this->assertDirectoryDoesNotExist( "{$this->root}/missing" );
		wp_mkdir_p( "{$this->root}/barrio-child/parts" );
		symlink( "{$this->root}/barrio-child/parts", "{$this->root}/barrio-child/inside" );
		foreach ( [ 'barrio-child/inside/x.txt', 'barrio-child/new/deep/x.txt' ] as $file ) {
			$this->assertSame(
				1,
				$this->run_ability(
					'code-create-file',
					[
						'file'    => $file,
						'content' => 'x',
					]
				)['lines'],
				'A link inside the theme and new folders.'
			);
		}
		$this->assertSame(
			'barrio_theme_large',
			$this->run_ability(
				'code-create-file',
				[
					'file'    => 'barrio-child/big.txt',
					'content' => str_repeat( 'a', 1048577 ),
				]
			)->get_error_code()
		);
	}

	public function test_every_kind_of_php_file_is_checked_and_tried(): void {
		$this->child();
		$this->admin();
		$helpers = "{$this->root}/barrio-child/inc/helpers.inc";
		$write   = fn( string $ability, string $file, ?string $text = null ): mixed => $this->run_ability( $ability, [ 'file' => $file ] + ( null === $text ? [] : [ 'content' => $text ] ) );

		$this->assertSame( 'barrio_theme_syntax', $write( 'code-create-file', 'barrio-child/inc/helpers.inc', "<?php\n\nfunction barrio_helpers( {\n" )->get_error_code() );
		$this->assertSame( [], $this->tried, 'Refused before writing.' );
		$write( 'code-create-file', 'barrio-child/inc/helpers.inc', "<?php\n" );
		$this->assertCount( 2, $this->tried, 'Tried as a .php file.' );

		$this->site = [
			'type'    => E_ERROR,
			'message' => 'Call to undefined function barrio_missing()',
			'file'    => 'wp-content/themes/barrio-child/inc/helpers.inc',
			'line'    => 2,
		];
		$this->assertSame( 'barrio_theme_php', $write( 'code-update-file', 'barrio-child/inc/helpers.inc', "<?php\nbarrio_missing();\n" )->get_error_code() );
		$this->assertSame( "<?php\n", file_get_contents( $helpers ), 'Back as it was.' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame( 'barrio_theme_php', $write( 'code-delete-file', 'barrio-child/inc/helpers.inc' )->get_error_code() );
		$this->assertFileExists( $helpers, 'Something needed it: it comes back.' );
		$this->assertSame( 'barrio_theme_php', $write( 'code-create-file', 'barrio-child/view.phtml', '<?php' )->get_error_code() );
		$this->assertFileDoesNotExist( "{$this->root}/barrio-child/view.phtml" );

		$this->site = true;
		$write( 'code-update-file', 'barrio-child/inc/helpers.inc', "<?php\n// 2\n" );
		$this->undo_last();
		$this->assertSame( "<?php\n", file_get_contents( $helpers ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		$this->tried = [];
		$this->assertSame( 'barrio_theme_syntax', $write( 'code-create-file', 'barrio-child/extra.json', '{"a": 1,}' )->get_error_code() );
		$this->assertSame( 1, $write( 'code-create-file', 'barrio-child/extra.css', 'a{}' )['lines'] );
		$this->assertSame( [], $this->tried, 'CSS and JSON are not tried.' );
	}

	public function test_a_pattern_written_or_deleted_shows_at_once(): void {
		$this->child();
		$this->admin();
		$patterns = static fn(): array => array_keys( wp_get_theme()->get_block_patterns() );
		$this->assertSame( [], $patterns(), 'The cache is warm.' );

		$this->run_ability(
			'code-create-file',
			[
				'file'    => 'barrio-child/patterns/barrio.php',
				'content' => "<?php\n/**\n * Title: Barrio\n * Slug: barrio-child/barrio\n */\n?>\n<!-- wp:paragraph --><p>Barrio</p><!-- /wp:paragraph -->\n",
			]
		);
		$this->assertSame( [ 'barrio.php' ], $patterns() );
		$this->undo_last();
		$this->assertSame( [], $patterns() );
	}

	public function test_the_files_that_keep_the_theme_active_are_not_deleted(): void {
		$this->root = get_temp_dir() . 'barrio-themes-' . wp_generate_password( 8, false );
		wp_mkdir_p( "{$this->root}/barrio-solo/templates" );
		wp_mkdir_p( "{$this->root}/barrio-solo/assets" );
		$files = [
			'style.css'            => "/*\nTheme Name: Barrio Solo\n*/\n",
			'index.php'            => "<?php\n",
			'templates/index.html' => '<!-- wp:post-content /-->',
			'assets/style.css'     => 'a{}',
		];
		foreach ( $files as $file => $text ) {
			file_put_contents( "{$this->root}/barrio-solo/{$file}", $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		register_theme_directory( $this->root );
		search_theme_directories( true );
		switch_theme( 'barrio-solo' );
		$this->admin();
		$delete = fn( string $file ): mixed => $this->run_ability( 'code-delete-file', [ 'file' => "barrio-solo/{$file}" ] );

		$this->assertSame( 'barrio_theme_needed', $delete( 'style.css' )->get_error_code() );
		$this->assertTrue( $delete( 'assets/style.css' )['deleted'], 'Another style.css is a file like the others.' );
		$this->assertTrue( $delete( 'templates/index.html' )['deleted'], 'index.php is still there.' );
		$this->assertSame( 'barrio_theme_needed', $delete( 'index.php' )->get_error_code(), 'The last index.' );
		$this->assertSame( 'barrio-solo', get_stylesheet() );
	}

	public function test_a_child_theme_keeps_its_style_and_a_new_index_of_it_is_undone(): void {
		$this->child();
		$this->admin();
		$this->assertSame( 'barrio_theme_needed', $this->run_ability( 'code-delete-file', [ 'file' => 'barrio-child/style.css' ] )->get_error_code() );
		$this->run_ability(
			'code-create-file',
			[
				'file'    => 'barrio-child/templates/index.html',
				'content' => '<!-- wp:post-content /-->',
			]
		);
		$this->undo_last();
		$this->assertFileDoesNotExist( "{$this->root}/barrio-child/templates/index.html", 'The indexes of the parent count.' );
	}

	public function test_the_live_check_sends_a_password_of_the_server_never_one_of_wordpress(): void {
		$this->child();
		$this->admin();
		$update                   = fn(): mixed => $this->run_ability(
			'code-update-file',
			[
				'file'    => 'barrio-child/functions.php',
				'content' => "<?php\n",
			]
		);
		$_SERVER['PHP_AUTH_USER'] = 'staging';
		$_SERVER['PHP_AUTH_PW']   = 'secret';
		$update();
		$this->assertSame( 'Basic c3RhZ2luZzpzZWNyZXQ=', $this->authorization, 'As the core, behind a password of the server.' );

		do_action( 'application_password_did_authenticate', wp_get_current_user(), [] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- l'azione del core.
		$update();
		$this->assertNull( $this->authorization, 'Through MCP they are the application password of who writes.' );
	}

	// Un tema figlio di Twenty Twenty-Five, attivo, in una cartella dei temi temporanea.
	private function child(): void {
		$this->root = get_temp_dir() . 'barrio-themes-' . wp_generate_password( 8, false );
		wp_mkdir_p( "{$this->root}/barrio-child" );
		file_put_contents( "{$this->root}/barrio-child/style.css", "/*\nTheme Name: Barrio Child\nTemplate: twentytwentyfive\n*/\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( "{$this->root}/barrio-child/functions.php", "<?php\n\nfunction barrio_child_setup() {}\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( "{$this->root}/barrio-child/readme.txt", "Barrio Child\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		register_theme_directory( $this->root );
		search_theme_directories( true );
		switch_theme( 'barrio-child' );
		$this->assertSame( 'twentytwentyfive', wp_get_theme()->get_template() );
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
