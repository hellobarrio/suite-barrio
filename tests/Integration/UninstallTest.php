<?php

namespace BarrioSuite\Tests\Integration;

use BarrioSuite\Agents\Library;
use BarrioSuite\Chatbot\Documents;
use BarrioSuite\Forms\Submission\FileStore;
use BarrioSuite\Plugin;
use WP_REST_Request;
use WP_UnitTestCase;

// Disinstallazione: i dati restano, a meno che il sito non abbia scelto di eliminarli. I DROP TABLE
// si contano e non si eseguono: nei test WordPress li trasforma in DROP TEMPORARY TABLE.
final class UninstallTest extends WP_UnitTestCase {

	/** @var list<string> */
	private array $dropped = [];

	private string $uploads;

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		add_filter(
			'query',
			function ( string $query ): string {
				if ( preg_match( '/^DROP (?:TEMPORARY )?TABLE IF EXISTS `?(\w+)`?/', $query, $m ) ) {
					$this->dropped[] = $m[1];
				}
				return $query;
			}
		);
		// uploads è la stessa cartella del sito di prova: qui la disinstallazione svuota una cartella a parte, una per sito.
		$this->uploads = get_temp_dir() . 'barrio-uninstall-' . wp_generate_password( 8, false );
		add_filter( 'upload_dir', fn( array $dir ): array => [ 'basedir' => "{$this->uploads}/" . get_current_blog_id() ] + $dir );
		// Altrimenti dipende da chi è il proprietario dei file del sito di prova.
		add_filter( 'filesystem_method', static fn(): string => 'direct' );
		wp_mkdir_p( FileStore::dir() . '/2026/11' );
		file_put_contents( FileStore::dir() . '/2026/11/abc', 'data' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		wp_mkdir_p( Library::dir() . '/abc' );
		file_put_contents( Library::dir() . '/abc/data.json', '{}' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		wp_mkdir_p( Documents::dir() );
		file_put_contents( Documents::dir() . '/abc.pdf', '%PDF' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		update_option( 'barrio_smtp', [ 'host' => 'smtp.example.com' ] );
	}

	public function tear_down(): void {
		$this->rmdir( $this->uploads );
		$this->delete_folders( $this->uploads );
		parent::tear_down();
		// I ruoli restano in memoria anche dopo il rollback: si rileggono dal database.
		self::flush_cache();
		wp_roles()->for_site();
	}

	public function test_by_default_nothing_is_deleted(): void {
		$this->assertFalse( rest_do_request( new WP_REST_Request( 'GET', '/barrio/v1/uninstall' ) )->get_data()['delete_data'] );

		Plugin::uninstall();

		$this->assertSame( [], $this->dropped );
		$this->assertSame( [ 'host' => 'smtp.example.com' ], get_option( 'barrio_smtp' ) );
		$this->assertTrue( get_role( 'editor' )->has_cap( 'barrio_manage_entries' ) );
		$this->assertFileExists( FileStore::dir() . '/2026/11/abc' );
	}

	public function test_when_chosen_every_table_option_file_and_capability_goes(): void {
		global $wpdb;
		$request = new WP_REST_Request( 'PUT', '/barrio/v1/uninstall' );
		$request->set_body_params( [ 'delete_data' => true ] );
		$this->assertTrue( rest_do_request( $request )->get_data()['delete_data'] );
		$tables = $wpdb->get_col( $wpdb->prepare( 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'barrio_' ) . '%' ) );
		$post   = self::factory()->post->create();
		$term   = self::factory()->category->create();
		update_post_meta( $post, '_barrio_seo_title', 'Title' );
		update_term_meta( $term, '_barrio_seo_index', 'noindex' );
		set_transient( 'barrio_banners_live', [] );
		set_transient( 'barrio_popups_live', [] );
		$user = get_current_user_id();
		update_user_option( $user, 'barrio_whatsapp_phone', '+393331234567' );
		update_user_option( $user, 'barrio_whatsapp_phone', '+393330000000', true );

		Plugin::uninstall();

		$this->assertEqualsCanonicalizing( $tables, $this->dropped );
		$this->assertContains( $wpdb->prefix . 'barrio_entries', $this->dropped );
		$this->assertFalse( get_option( 'barrio_smtp' ) );
		$this->assertFalse( get_option( 'barrio_forms_db_version' ) );
		$this->assertFalse( get_option( 'barrio_delete_data' ) );
		$this->assertFalse( get_role( 'administrator' )->has_cap( 'barrio_manage_forms' ) );
		$this->assertFalse( get_role( 'editor' )->has_cap( 'barrio_manage_entries' ) );
		$this->assertContains( $wpdb->prefix . 'barrio_redirects', $this->dropped );
		$this->assertFalse( get_role( 'administrator' )->has_cap( 'barrio_manage_seo' ) );
		$this->assertFalse( get_role( 'editor' )->has_cap( 'barrio_edit_seo' ) );
		$this->assertFalse( get_role( 'contributor' )->has_cap( 'barrio_duplicate' ) );
		$this->assertFalse( get_role( 'editor' )->has_cap( 'barrio_reorder' ) );
		$this->assertFalse( get_role( 'editor' )->has_cap( 'barrio_manage_columns' ) );
		$this->assertFalse( get_role( 'author' )->has_cap( 'barrio_generate_alt' ) );
		$this->assertFalse( get_role( 'editor' )->has_cap( 'barrio_manage_hours' ) );
		$this->assertFalse( get_role( 'administrator' )->has_cap( 'barrio_manage_company' ) );
		$this->assertFalse( get_role( 'administrator' )->has_cap( 'barrio_manage_performance' ) );
		$this->assertFalse( get_role( 'administrator' )->has_cap( 'barrio_manage_agents' ) );
		$this->assertFalse( get_role( 'administrator' )->has_cap( 'barrio_use_chat' ) );
		$this->assertFalse( get_role( 'administrator' )->has_cap( 'barrio_manage_chatbot' ) );
		$this->assertFalse( get_role( 'editor' )->has_cap( 'barrio_manage_banners' ) );
		$this->assertContains( $wpdb->prefix . 'barrio_banners_i18n', $this->dropped );
		$this->assertFalse( get_transient( 'barrio_banners_live' ) );
		$this->assertFalse( get_role( 'editor' )->has_cap( 'barrio_manage_popups' ) );
		$this->assertContains( $wpdb->prefix . 'barrio_popups_i18n', $this->dropped );
		$this->assertFalse( get_transient( 'barrio_popups_live' ) );
		$this->assertFalse( get_option( 'barrio_ordering_db_version' ) );
		$this->assertFalse( metadata_exists( 'post', $post, '_barrio_seo_title' ) );
		$this->assertFalse( metadata_exists( 'term', $term, '_barrio_seo_index' ) );
		$this->assertFalse( metadata_exists( 'user', $user, $wpdb->get_blog_prefix() . 'barrio_whatsapp_phone' ) );
		$this->assertSame( '+393330000000', get_user_meta( $user, 'barrio_whatsapp_phone', true ), 'Not a meta of the site.' );
		$this->assertDirectoryDoesNotExist( dirname( FileStore::dir() ), 'Also the copies of the AI agents and the documents of the chatbot.' );
		$this->assertSame( '1', $wpdb->get_var( 'SELECT @@FOREIGN_KEY_CHECKS' ) );
	}

	// uninstall.php gira una volta per tutta la rete: ogni sito ha scelto per i suoi dati.
	public function test_on_a_network_only_the_sites_that_chose_it_lose_their_data(): void {
		$this->skipWithoutMultisite();
		$here  = get_current_blog_id();
		$other = self::factory()->blog->create();
		$crons = static function (): array {
			wp_schedule_event( time(), 'daily', 'barrio_forms_retention' );
			wp_schedule_event( time(), 'daily', 'barrio_ai_purge' );
			wp_schedule_single_event( time(), 'barrio_alt_generate', [ 7 ] );
			return [ wp_next_scheduled( 'barrio_forms_retention' ), wp_next_scheduled( 'barrio_ai_purge' ), wp_next_scheduled( 'barrio_alt_generate', [ 7 ] ) ];
		};
		$this->assertNotContains( false, $crons() );
		switch_to_blog( $other );
		$this->assertNotContains( false, $crons() );
		update_option( 'barrio_delete_data', true );
		update_option( 'barrio_smtp', [ 'host' => 'smtp.example.org' ] );
		get_role( 'editor' )->add_cap( 'barrio_manage_entries' );
		restore_current_blog();

		Plugin::uninstall();

		$this->assertSame( $here, get_current_blog_id() );
		$this->assertSame( [], $this->dropped, 'No table of the site that kept its data.' );
		$this->assertSame( [ 'host' => 'smtp.example.com' ], get_option( 'barrio_smtp' ) );
		$this->assertTrue( get_role( 'editor' )->has_cap( 'barrio_manage_entries' ) );
		$this->assertFileExists( FileStore::dir() . '/2026/11/abc' );
		$gone = static fn(): array => [ wp_next_scheduled( 'barrio_forms_retention' ), wp_next_scheduled( 'barrio_ai_purge' ), wp_next_scheduled( 'barrio_alt_generate', [ 7 ] ) ];
		$this->assertSame( [ false, false, false ], $gone(), 'The events of WP-Cron go on every site, data or not.' );
		switch_to_blog( $other );
		$this->assertSame( [ false, false, false ], $gone() );
		$this->assertFalse( get_option( 'barrio_smtp' ) );
		$this->assertFalse( get_option( 'barrio_delete_data' ) );
		$this->assertFalse( get_role( 'editor' )->has_cap( 'barrio_manage_entries' ) );
		restore_current_blog();
	}

	// Con le registrazioni dei form: senza, il sito eliminato le lascerebbe nel database per sempre.
	public function test_a_site_deleted_from_the_network_takes_its_tables(): void {
		$this->skipWithoutMultisite();
		global $wpdb;
		$here   = $wpdb->get_col( $wpdb->prepare( 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'barrio_' ) . '%' ) );
		$other  = self::factory()->blog->create();
		$prefix = $wpdb->get_blog_prefix( $other );
		$tables = array_map( static fn( string $table ): string => $prefix . substr( $table, strlen( $wpdb->prefix ) ), $here );
		$user   = get_current_user_id();
		update_user_meta( $user, "{$prefix}barrio_whatsapp_phone", '+393331234567' );
		update_user_meta( $user, "{$wpdb->prefix}barrio_whatsapp_phone", '+393330000000' );
		// Nel test le tabelle del sito nuovo non ci sono: l'elenco è quello di questo sito, con il suo prefisso.
		add_filter( 'query', static fn( string $query ): string => str_contains( $query, 'information_schema.TABLES' ) && str_contains( stripslashes( $query ), $wpdb->esc_like( "{$prefix}barrio_" ) ) ? "SELECT '" . implode( "' UNION SELECT '", $tables ) . "'" : $query );

		wp_delete_site( $other );

		$this->assertEqualsCanonicalizing( $tables, array_values( array_filter( $this->dropped, static fn( string $table ): bool => str_contains( $table, 'barrio_' ) ) ) );
		$this->assertSame( '', get_user_meta( $user, "{$prefix}barrio_whatsapp_phone", true ) );
		$this->assertSame( '+393330000000', get_user_meta( $user, "{$wpdb->prefix}barrio_whatsapp_phone", true ), 'Of another site.' );
	}

	public function test_only_administrators_choose(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$request = new WP_REST_Request( 'PUT', '/barrio/v1/uninstall' );
		$request->set_body_params( [ 'delete_data' => true ] );

		$this->assertSame( 403, rest_do_request( $request )->get_status() );
	}
}
