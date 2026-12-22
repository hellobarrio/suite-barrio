<?php

namespace BarrioSuite\Tests\Integration;

use BarrioSuite\Database\Db;
use BarrioSuite\Database\Migrator;
use BarrioSuite\Modules;
use BarrioSuite\Roles;
use WP_UnitTestCase;
use wpdb;

final class MigratorTest extends WP_UnitTestCase {

	private const FIXTURES = __DIR__ . '/../fixtures/migrations';

	public function set_up(): void {
		parent::set_up();
		$GLOBALS['barrio_migrations_ran'] = [];
		// Un'istruzione DDL di un altro test conferma la sua transazione, e la versione resta.
		delete_option( 'barrio_test_db_version' );
	}

	public function test_runs_pending_migrations_in_order_once(): void {
		$migrator = new Migrator( 'test', self::FIXTURES . '/ok' );
		$this->assertFalse( $migrator->is_current() );

		$this->assertNull( $migrator->run() );
		$this->assertNull( $migrator->run() );

		$this->assertSame( [ '0001_first.php', '0002_second.php' ], $GLOBALS['barrio_migrations_ran'] );
		$this->assertSame( 2, $migrator->version() );
		$this->assertTrue( $migrator->is_current() );
	}

	public function test_stops_at_failed_migration(): void {
		$migrator = new Migrator( 'test', self::FIXTURES . '/failing' );

		$error = $migrator->run();

		$this->assertSame( '0002_broken.php: Table already exists', $error?->get_error_message() );
		$this->assertSame( [ '0001_first.php' ], $GLOBALS['barrio_migrations_ran'] );
		$this->assertSame( 1, $migrator->version() );

		// Per un minuto le richieste dopo ricevono lo stesso errore, senza prendere il lock e rieseguirla.
		$locks = 0;
		add_filter(
			'query',
			static function ( string $query ) use ( &$locks ): string {
				$locks += (int) str_contains( $query, 'GET_LOCK' );
				return $query;
			}
		);
		$again = ( new Migrator( 'test', self::FIXTURES . '/failing' ) )->run();
		$this->assertSame( '0002_broken.php: Table already exists', $again?->get_error_message() );
		$this->assertSame( 0, $locks );

		delete_transient( 'barrio_test_db_version_failed' );
		$this->assertNotNull( $migrator->run() );
		$this->assertSame( 1, $locks, 'Then it tries again.' );
	}

	// Il database importato senza una tabella, che il dump non è riuscito a creare: la versione dice che c'è.
	public function test_recreates_a_table_the_version_says_exists(): void {
		global $wpdb;
		update_option( 'barrio_test_db_version', 1 );
		$migrator = new Migrator( 'test', self::FIXTURES . '/table' );

		$suppress = $wpdb->suppress_errors();
		$this->assertNull( $migrator->run() );
		$wpdb->suppress_errors( $suppress );

		$this->assertSame( 2, $migrator->version() );
		$this->assertSame( [], Db::rows( 'SELECT id, name FROM ' . Db::table( 'test_repair' ) ) );
		$this->assertFalse( get_role( 'editor' )?->has_cap( 'barrio_test_repair' ), 'The capabilities stay as the site left them.' );
	}

	/**
	 * Un sito con il prefisso delle tabelle cambiato (RENAME TABLE, i vincoli tengono i nomi vecchi), o copiato tabella
	 * per tabella (LIKE: MySQL chiama i CHECK {tabella}_chk_N), si aggiorna e finisce con gli stessi vincoli di uno nuovo.
	 *
	 * @dataProvider copies
	 */
	public function test_updates_a_site_whose_prefix_changed( string $copy ): void {
		global $wpdb;
		remove_filter( 'query', [ $this, '_create_temporary_tables' ] );
		remove_filter( 'query', [ $this, '_drop_temporary_tables' ] );
		$here   = $wpdb->prefix;
		$roles  = get_option( wp_roles()->role_key );
		$relink = get_option( 'barrio_chatbot_relink' );
		$checks = static function ( string $prefix ) use ( $wpdb ): array {
			$name = str_contains( strtolower( (string) $wpdb->get_var( 'SELECT VERSION()' ) ), 'mariadb' ) ? ' AND c.TABLE_NAME = t.TABLE_NAME' : '';
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT t.TABLE_NAME AS name, c.CHECK_CLAUSE AS clause FROM information_schema.TABLE_CONSTRAINTS t JOIN information_schema.CHECK_CONSTRAINTS c ON c.CONSTRAINT_SCHEMA = t.CONSTRAINT_SCHEMA AND c.CONSTRAINT_NAME = t.CONSTRAINT_NAME{$name} WHERE t.TABLE_SCHEMA = DATABASE() AND t.TABLE_NAME LIKE %s AND t.CONSTRAINT_TYPE = 'CHECK'", $wpdb->esc_like( "{$prefix}barrio_" ) . '%' ) );
			$list = array_map( static fn( object $row ): string => substr( $row->name, strlen( $prefix ) ) . ': ' . $row->clause, $rows );
			sort( $list );
			return $list;
		};
		$tables = static fn( string $prefix ): array => $wpdb->get_col( $wpdb->prepare( 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s', $wpdb->esc_like( "{$prefix}barrio_" ) . '%' ) );
		$drop   = static function () use ( $wpdb, $tables ): void {
			$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 0' );
			foreach ( [ ...$tables( 'bta_' ), ...$tables( 'btb_' ) ] as $table ) {
				$wpdb->query( "DROP TABLE {$table}" );
			}
			$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 1' );
		};
		$drop();
		try {
			$expected     = $checks( $here );
			$wpdb->prefix = 'bta_';
			$after        = [];
			foreach ( [ dirname( __DIR__, 2 ) . '/migrations', ...glob( dirname( __DIR__, 2 ) . '/modules/*/migrations' ) ] as $dir ) {
				// Fino a quella che rifà i primi vincoli: le altre girano dopo il cambio.
				$old = true;
				foreach ( glob( "{$dir}/*.php" ) as $file ) {
					$old = $old && ! str_contains( (string) file_get_contents( $file ), 'Db::recheck' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- un file del plugin.
					if ( $old ) {
						( require $file )( $wpdb );
					} else {
						$after[] = $file;
					}
				}
			}
			$this->assertGreaterThanOrEqual( 7, count( $after ) );
			foreach ( $tables( 'bta_' ) as $table ) {
				$to = 'btb_' . substr( $table, 4 );
				$wpdb->query( 'rename' === $copy ? "RENAME TABLE {$table} TO {$to}" : "CREATE TABLE {$to} LIKE {$table}" );
			}
			$wpdb->prefix = 'btb_';
			foreach ( $after as $file ) {
				( require $file )( $wpdb );
			}
			$this->assertSame( $expected, $checks( 'btb_' ) );
			// La 0004 degli agenti interrotta tra le sue due istruzioni.
			$wpdb->query( "ALTER TABLE btb_barrio_agents_log ALTER COLUMN channel SET DEFAULT 'mcp'" );
			( require dirname( __DIR__, 2 ) . '/modules/agents/migrations/0004_channel.php' )( $wpdb );
			$this->assertNull( $wpdb->get_row( 'SHOW COLUMNS FROM btb_barrio_agents_log LIKE \'channel\'' )->Default );
		} finally {
			$wpdb->prefix = $here;
			$drop();
			update_option( wp_roles()->role_key, $roles );
			wp_roles()->for_site();
			update_option( 'barrio_chatbot_relink', $relink, false );
			$wpdb->query( 'COMMIT' );
		}
	}

	/** @return array<string, array{string}> */
	public static function copies(): array {
		return [
			'RENAME TABLE'      => [ 'rename' ],
			'CREATE TABLE LIKE' => [ 'like' ],
		];
	}

	// Uno per sito, non per modulo: due richieste che migrano moduli diversi si toglierebbero le capability a vicenda.
	public function test_does_nothing_while_another_connection_holds_the_lock_of_the_site(): void {
		global $wpdb;
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$other->query( "SELECT GET_LOCK('barrio_migrate_" . md5( DB_NAME . '.' . $wpdb->prefix ) . "', 0)" );

		$this->assertNull( ( new Migrator( 'test', self::FIXTURES . '/ok', 1 ) )->run() );
		$start = microtime( true );
		$this->assertNull( ( new Migrator( 'test2', self::FIXTURES . '/ok', 5 ) )->run() );
		$this->assertLessThan( 4, microtime( true ) - $start, 'It has already waited: not again for each module.' );
		$this->assertSame( [], $GLOBALS['barrio_migrations_ran'] );

		$other->close();
	}

	public function test_a_server_without_locks_is_an_error_and_not_a_wait(): void {
		add_filter( 'query', static fn( string $query ): string => str_contains( $query, 'GET_LOCK' ) ? 'SELECT NULL' : $query );

		$error = ( new Migrator( 'test', self::FIXTURES . '/ok' ) )->run();

		$this->assertSame( 'GET_LOCK() failed', $error?->get_error_message() );
		$this->assertSame( [], $GLOBALS['barrio_migrations_ran'] );
	}

	// add_cap() riscrive tutti i ruoli da ciò che la richiesta ha letto all'inizio.
	public function test_keeps_the_capabilities_that_another_request_has_just_added(): void {
		global $wpdb;
		$key   = wp_roles()->role_key;
		$roles = get_option( $key );
		$roles['editor']['capabilities']['barrio_test_other'] = true;
		// Un'altra richiesta: le cache di questa non lo sanno.
		$wpdb->update( $wpdb->options, [ 'option_value' => maybe_serialize( $roles ) ], [ 'option_name' => $key ] );

		$this->assertNull( ( new Migrator( 'test', self::FIXTURES . '/capability' ) )->run() );

		wp_cache_flush();
		$capabilities = get_option( $key )['editor']['capabilities'];
		$this->assertTrue( $capabilities['barrio_test_other'] ?? false );
		$this->assertTrue( $capabilities['barrio_test_mine'] ?? false );
		$wpdb->query( 'ROLLBACK' );
		wp_cache_flush();
		wp_roles()->for_site();
	}

	// I siti che le hanno già perse: disattivare e riattivare non le ridava, e la scheda Ruoli non cambia gli
	// amministratori.
	public function test_the_core_gives_back_every_capability_to_the_administrators(): void {
		$caps = array_merge( ...array_values( Roles::modules( true ) ) );
		foreach ( $caps as $cap ) {
			get_role( 'administrator' )->remove_cap( $cap );
		}
		update_option( Modules::OPTION, [ 'popups' ] );
		update_option( 'barrio_core_db_version', 1 );

		$this->assertNull( ( new Migrator( 'core', dirname( __DIR__, 2 ) . '/migrations' ) )->run() );

		$has = array_keys( array_filter( get_role( 'administrator' )->capabilities ) );
		$this->assertSame( [], array_diff( $caps, $has ), 'Also those of a module turned off.' );
		$this->assertCount( 17, $caps );
	}

	public function test_missing_folder_means_no_migrations(): void {
		global $wpdb;
		wp_cache_delete( 'notoptions', 'options' );
		$queries = $wpdb->num_queries;
		$this->assertTrue( ( new Migrator( 'test', self::FIXTURES . '/missing' ) )->is_current() );
		$this->assertSame( $queries, $wpdb->num_queries, 'No version to read.' );
	}
}
