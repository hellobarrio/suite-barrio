<?php

namespace BarrioWhatsappRouter\Tests;

use BarrioWhatsappRouter\Meta;
use BarrioWhatsappRouter\Schema;
use BarrioWhatsappRouter\Sites;
use WP_UnitTestCase;

// Le tabelle le crea il bootstrap, fuori dalle transazioni dei test: dentro, WordPress cambia CREATE e DROP TABLE in
// tabelle temporanee, che non hanno FK, e ALTER TABLE chiuderebbe la transazione. Per questo installazione e
// disinstallazione si contano e non si eseguono.
// Nel SQL {tabella} diventa il nome completo, {nome} l'id creato in set_up.
final class SchemaTest extends WP_UnitTestCase {

	/** @var array<string, int> */
	private array $id = [];

	public function set_up(): void {
		parent::set_up();
		$this->id['site']  = $this->insert(
			'sites',
			[
				'name'   => 'Libreria',
				'url'    => 'https://libreria.example.com',
				'secret' => str_repeat( 'a', 64 ),
			]
		);
		$this->id['other'] = $this->insert(
			'sites',
			[
				'name'   => 'Pizzeria',
				'url'    => 'https://pizzeria.example.com',
				'secret' => str_repeat( 'b', 64 ),
			]
		);
		$this->id['link']  = $this->insert(
			'links',
			[
				'site_id'   => $this->id['site'],
				'phone'     => '+393471234567',
				'user_id'   => 1,
				'linked_at' => '2026-12-01 10:00:00',
			]
		);
		$this->insert(
			'links',
			[
				'site_id'    => $this->id['other'],
				'phone'      => '+393471234567',
				'user_id'    => 7,
				'token_hash' => hash( 'sha256', 'token' ),
				'expires_at' => '2026-12-02 10:00:00',
			]
		);
		$this->insert(
			'messages',
			[
				'wamid'   => 'wamid.HBgLMzkzNDcxMjM0NTY3FQIAEhgg',
				'phone'   => '+393471234567',
				'payload' => '{"type":"text"}',
				'status'  => 'queued',
			]
		);
	}

	public function test_tables_are_innodb_with_the_cascade_from_sites_to_links(): void {
		global $wpdb;
		foreach ( [ 'sites', 'links', 'messages' ] as $name ) {
			$this->assertSame( 'InnoDB', $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', Schema::table( $name ) ) ) );
		}
		$this->assertSame(
			[
				'REFERENCED_TABLE_NAME' => Schema::table( 'sites' ),
				'DELETE_RULE'           => 'CASCADE',
			],
			$wpdb->get_row( $wpdb->prepare( 'SELECT REFERENCED_TABLE_NAME, DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = %s', Schema::table( 'links' ) ), ARRAY_A )
		);
		$this->assertSame( Schema::VERSION, (int) get_option( Schema::OPTION ) );
	}

	/** @return array<string, array{string, string}> */
	public static function rejected_writes(): array {
		return [
			'two sites at the same url'       => [ "INSERT INTO {sites} (name, url, secret, created_at) VALUES ('Copia', 'https://libreria.example.com', 'c', '2026-01-01')", "url'" ],
			'a second number on a site'       => [ "INSERT INTO {links} (site_id, phone, user_id) VALUES ({site}, '+393470000000', 1)", "site_id'" ],
			'a link to a site that is not'    => [ "INSERT INTO {links} (site_id, phone, user_id) VALUES (999999, '+393470000000', 1)", 'hbwl_site_fk' ],
			'a site moved to one that is not' => [ 'UPDATE {links} SET site_id = 999999 WHERE id = {link}', 'hbwl_site_fk' ],
			'the same message twice'          => [ "INSERT INTO {messages} (wamid, phone, status, created_at) VALUES ('wamid.HBgLMzkzNDcxMjM0NTY3FQIAEhgg', '+393471234567', 'queued', '2026-01-01')", "wamid'" ],
		];
	}

	/** @dataProvider rejected_writes */
	public function test_rejects( string $sql, string $error ): void {
		global $wpdb;
		$suppress = $wpdb->suppress_errors();
		$result   = $wpdb->query( $this->sql( $sql ) );
		$wpdb->suppress_errors( $suppress );

		$this->assertFalse( $result, 'The database accepted: ' . $this->sql( $sql ) );
		$this->assertStringContainsString( $error, $wpdb->last_error );
	}

	/** @return array<string, array{string}> */
	public static function accepted_writes(): array {
		return [
			'a number on a third site'        => [ "INSERT INTO {sites} (name, url, secret, created_at) VALUES ('Bar', 'https://bar.example.com', 'c', '2026-01-01'); INSERT INTO {links} (site_id, phone, user_id) VALUES (LAST_INSERT_ID(), '+393471234567', 1)" ],
			'message ids that differ by case' => [ "INSERT INTO {messages} (wamid, phone, status, created_at) VALUES ('wamid.hbglmzkzndcxmjm0nty3fqiaehgg', '+393471234567', 'done', '2026-01-01')" ],
			'a message out of the queue'      => [ "UPDATE {messages} SET payload = NULL, status = 'done' WHERE phone = '+393471234567'" ],
		];
	}

	/** @dataProvider accepted_writes */
	public function test_accepts( string $sql ): void {
		global $wpdb;
		foreach ( explode( '; ', $this->sql( $sql ) ) as $query ) {
			$this->assertNotFalse( $wpdb->query( $query ), $wpdb->last_error );
		}
	}

	public function test_deleting_a_site_deletes_its_links_only(): void {
		global $wpdb;
		$wpdb->query( $this->sql( 'DELETE FROM {sites} WHERE id = {site}' ) );

		$this->assertSame( [ (string) $this->id['other'] ], $wpdb->get_col( $this->sql( 'SELECT site_id FROM {links}' ) ) );
	}

	public function test_an_old_schema_is_installed_again_once(): void {
		$created = $this->watch( 'CREATE' );
		$altered = $this->watch( 'ALTER' );
		update_option( Schema::OPTION, 0 );

		Schema::boot();
		Schema::boot();

		$this->assertSame( [ Schema::table( 'sites' ), Schema::table( 'links' ), Schema::table( 'messages' ) ], $created->tables );
		$this->assertSame( [ Schema::table( 'sites' ) ], $altered->tables, 'A table of version 1 gets the room of an encrypted secret.' );
		$this->assertSame( Schema::VERSION, (int) get_option( Schema::OPTION ) );
		$this->assertNotFalse( wp_next_scheduled( Schema::PURGE ) );
	}

	public function test_the_links_of_version_2_get_the_whatsapp_id(): void {
		global $wpdb;
		$this->assertSame( 'varchar(131)', $wpdb->get_row( $this->sql( "SHOW COLUMNS FROM {links} LIKE 'wa_user_id'" ) )->Type ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- la colonna di MySQL.
		$this->watch( 'CREATE' );
		$altered = $this->watch( 'ALTER' );
		add_filter( 'query', static fn( string $query ): string => str_starts_with( $query, 'SHOW COLUMNS' ) ? "SHOW TABLES LIKE 'no_such_table'" : $query );
		update_option( Schema::OPTION, 2 );

		Schema::boot();

		$this->assertContains( Schema::table( 'links' ), $altered->tables );
		$this->assertSame( Schema::VERSION, (int) get_option( Schema::OPTION ) );
	}

	public function test_the_secrets_of_version_1_are_encrypted_once(): void {
		global $wpdb;
		$this->watch( 'CREATE' );
		$this->watch( 'ALTER' );
		update_option(
			Meta::OPTION,
			[
				'phone_id' => '1065',
				'token'    => 'meta-token',
				'secret'   => 'app-secret',
			],
			false
		);

		Schema::install();
		Schema::install();

		$this->assertSame( str_repeat( 'a', 64 ), Sites::find( $this->id['site'] )['secret'] );
		$this->assertSame( '0', $wpdb->get_var( $this->sql( "SELECT COUNT(*) FROM {sites} WHERE secret LIKE '%aaaa%' OR secret LIKE '%bbbb%'" ) ) );
		$this->assertSame( [ '1065', 'meta-token', 'app-secret' ], [ Meta::settings()['phone_id'], Meta::settings()['token'], Meta::settings()['secret'] ] );
		$this->assertStringNotContainsString( 'secret', (string) wp_json_encode( array_values( get_option( Meta::OPTION ) ) ) );
	}

	public function test_a_failed_install_keeps_the_old_version(): void {
		add_filter( 'query', static fn( string $query ): string => ! str_contains( $query, 'CREATE' ) ? $query : ( str_contains( $query, Schema::table( 'links' ) ) ? 'SELECT * FROM no_such_table' : 'SELECT 1' ) );
		update_option( Schema::OPTION, 0 );
		global $wpdb;
		$suppress = $wpdb->suppress_errors();

		Schema::install();

		$wpdb->suppress_errors( $suppress );
		$this->assertSame( 0, (int) get_option( Schema::OPTION ) );
	}

	public function test_the_daily_purge_deletes_messages_older_than_a_day_and_expired_waits(): void {
		global $wpdb;
		$waiting = $this->insert(
			'links',
			[
				'site_id'    => $this->insert(
					'sites',
					[
						'name'   => 'Ferramenta',
						'url'    => 'https://ferramenta.example.com',
						'secret' => str_repeat( 'c', 64 ),
					]
				),
				'phone'      => '+393471234568',
				'user_id'    => 2,
				'token_hash' => hash( 'sha256', 'other' ),
				'expires_at' => gmdate( 'Y-m-d H:i:s', time() + 60 ),
			]
		);
		foreach ( [
			'wamid.old'    => DAY_IN_SECONDS + 60,
			'wamid.recent' => DAY_IN_SECONDS - 60,
		] as $wamid => $age ) {
			$this->insert(
				'messages',
				[
					'wamid'      => $wamid,
					'phone'      => '+393471234567',
					'status'     => 'done',
					'created_at' => gmdate( 'Y-m-d H:i:s', time() - $age ),
				]
			);
		}

		Schema::purge();

		$this->assertSame( [ 'wamid.HBgLMzkzNDcxMjM0NTY3FQIAEhgg', 'wamid.recent' ], $wpdb->get_col( $this->sql( 'SELECT wamid FROM {messages} ORDER BY id' ) ) );
		$this->assertSame( [ (string) $this->id['link'], (string) $waiting ], $wpdb->get_col( $this->sql( 'SELECT id FROM {links} ORDER BY id' ) ), 'The link and the wait still valid stay.' );
	}

	public function test_uninstall_removes_tables_options_transients_and_cron(): void {
		$dropped = $this->watch( 'DROP' );
		update_option( 'hb_whatsapp', [ 'token' => 'x' ], false );
		set_transient( 'hb_whatsapp_nonce_abc', 1, 600 );
		update_option( 'hb_whatsappx', 'other plugin' );
		update_option( 'barrio_whatsapp', 'Barrio Suite' );

		Schema::uninstall();

		$this->assertSame( [ Schema::table( 'messages' ), Schema::table( 'links' ), Schema::table( 'sites' ) ], $dropped->tables );
		$this->assertFalse( get_option( 'hb_whatsapp' ) );
		$this->assertFalse( get_option( Schema::OPTION ) );
		$this->assertFalse( get_transient( 'hb_whatsapp_nonce_abc' ) );
		$this->assertFalse( wp_next_scheduled( Schema::PURGE ) );
		$this->assertSame( 'Barrio Suite', get_option( 'barrio_whatsapp' ) );
	}

	public function test_on_a_network_every_site_loses_its_tables(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$blog = self::factory()->blog->create();
		switch_to_blog( $blog );
		$prefix = $GLOBALS['wpdb']->prefix;
		restore_current_blog();
		$dropped = $this->watch( 'DROP' );

		Schema::uninstall();

		$this->assertContains( $prefix . 'hb_whatsapp_sites', $dropped->tables );
		$this->assertContains( Schema::table( 'sites' ), $dropped->tables );
	}

	// Raccoglie le tabelle create o eliminate, senza eseguire la query.
	private function watch( string $verb ): object {
		$seen = new class() {
			/** @var list<string> */
			public array $tables = [];
		};
		add_filter(
			'query',
			static function ( string $query ) use ( $verb, $seen ): string {
				if ( preg_match( "/^\s*{$verb} (?:TEMPORARY )?TABLE (?:IF (?:NOT )?EXISTS )?`?(\w+)`?/", $query, $m ) ) {
					$seen->tables[] = $m[1];
					return 'SELECT 1';
				}
				return $query;
			}
		);
		return $seen;
	}

	/** @param array<string, scalar> $row */
	private function insert( string $table, array $row ): int {
		global $wpdb;
		$wpdb->insert( Schema::table( $table ), $row + ( 'links' === $table ? [] : [ 'created_at' => current_time( 'mysql', true ) ] ) );
		return (int) $wpdb->insert_id;
	}

	private function sql( string $sql ): string {
		return (string) preg_replace_callback(
			'/\{(\w+)\}/',
			fn( array $m ): string => isset( $this->id[ $m[1] ] ) ? (string) $this->id[ $m[1] ] : Schema::table( $m[1] ),
			$sql
		);
	}
}
