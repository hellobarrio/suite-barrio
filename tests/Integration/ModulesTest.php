<?php

namespace BarrioSuite\Tests\Integration;

use BarrioSuite\Agents\Log;
use BarrioSuite\Agents\LogStatus;
use BarrioSuite\Banners\BannerRepository;
use BarrioSuite\Database\Db;
use BarrioSuite\Forms\Model\FormVersion;
use BarrioSuite\Forms\Privacy;
use BarrioSuite\Forms\Repository\FormRepository;
use BarrioSuite\Modules;
use BarrioSuite\Plugin;
use BarrioSuite\Seo\RedirectCode;
use BarrioSuite\Seo\Repository\RedirectRepository;
use Closure;
use ReflectionFunction;
use ReflectionMethod;
use WP_Block_Type_Registry;
use WP_Hook;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

// Moduli accesi e spenti: uno spento non registra niente, ma i suoi dati restano.
final class ModulesTest extends WP_UnitTestCase {

	/** @var array<string, WP_Hook> */
	private array $hooks;

	/** @var array<string, callable> */
	private array $shortcodes;

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->hooks      = array_map( static fn( WP_Hook $hook ): WP_Hook => clone $hook, $GLOBALS['wp_filter'] );
		$this->shortcodes = $GLOBALS['shortcode_tags'];
	}

	public function tear_down(): void {
		$GLOBALS['wp_filter']      = $this->hooks; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- gli hook di prima del test.
		$GLOBALS['shortcode_tags'] = $this->shortcodes; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- il server REST di WordPress.
		parent::tear_down();
	}

	public function test_every_module_is_on_by_default(): void {
		$this->assertSame( [], get_option( 'barrio_disabled_modules' ), 'Created empty at the first request, so reading it is never a query.' );
		$this->assertSame(
			[
				'analytics'   => true,
				'forms'       => true,
				'seo'         => true,
				'alt'         => true,
				'popups'      => true,
				'banners'     => true,
				'hours'       => true,
				'company'     => true,
				'blocks'      => true,
				'ordering'    => true,
				'duplicate'   => true,
				'columns'     => true,
				'performance' => true,
				'agents'      => true,
				'chatbot'     => true,
			],
			rest_do_request( new WP_REST_Request( 'GET', '/barrio/v1/modules' ) )->get_data()
		);
	}

	public function test_a_module_turned_off_registers_nothing_and_keeps_its_data(): void {
		$form = FormRepository::create( 'Contact', [], [], new FormVersion( [] ) );
		Privacy::schedule();
		$this->assertNotFalse( wp_next_scheduled( Privacy::CRON ) );

		$this->assertSame(
			[
				'analytics'   => true,
				'forms'       => false,
				'seo'         => true,
				'alt'         => true,
				'popups'      => true,
				'banners'     => true,
				'hours'       => true,
				'company'     => true,
				'blocks'      => true,
				'ordering'    => true,
				'duplicate'   => true,
				'columns'     => true,
				'performance' => true,
				'agents'      => true,
				'chatbot'     => true,
			],
			$this->put( [ 'forms' => false ] )->get_data()
		);
		$this->assertSame( [ 'forms' ], get_option( 'barrio_disabled_modules' ) );
		$this->assertFalse( wp_next_scheduled( Privacy::CRON ), 'Its WP-Cron events go.' );

		$this->boot();
		$this->assertSame( [], $this->callbacks( 'forms' ), 'No hook of the module, so no menu, blocks or extensions (barrio_forms_loaded).' );
		$routes = array_keys( rest_get_server()->get_routes( 'barrio/v1' ) );
		$this->assertSame( [], preg_grep( '#^/barrio/v1/(forms|entries|settings)#', $routes ) );
		$this->assertContains( '/barrio/v1/smtp', $routes, 'The email settings stay.' );

		$this->put( [ 'forms' => true ] );
		$this->boot();
		$this->assertNotSame( [], $this->callbacks( 'forms' ) );
		$this->assertSame( 'Contact', FormRepository::get( $form->id )?->title );
	}

	// Le tabelle di un modulo spento restano nei dump del sito: con lo schema vecchio un dump può non importarsi.
	public function test_a_module_turned_off_still_updates_its_database(): void {
		$this->put( [ 'hours' => false ] );
		delete_option( 'barrio_hours' );
		update_option( 'barrio_hours_db_version', 1 );

		$this->boot();

		$this->assertSame( 2, (int) get_option( 'barrio_hours_db_version' ) );
		$this->assertSame( [], get_option( 'barrio_hours' ) );
		$this->assertSame( [], $this->callbacks( 'hours' ) );
	}

	// Pagina, readme e testo per la privacy promettono 90 giorni.
	public function test_the_ai_agents_turned_off_still_delete_what_is_older_than_90_days(): void {
		$this->put( [ 'agents' => false ] );
		wp_clear_scheduled_hook( Log::CRON );
		Log::add( 'barrio-suite/site-get', LogStatus::Ok, 'Get the site' );
		Db::query( 'UPDATE ' . Db::table( 'agents_log' ) . " SET created_at = '" . gmdate( 'Y-m-d H:i:s', time() - 91 * DAY_IN_SECONDS ) . "'" );

		$this->boot();
		$this->assertNotFalse( has_action( 'init', [ Log::class, 'schedule' ] ) );
		do_action( 'barrio_agents_purge' );

		$this->assertSame( '0', Db::var( 'SELECT COUNT(*) FROM ' . Db::table( 'agents_log' ) ) );
		$this->assertArrayNotHasKey( '/barrio/v1/agents', rest_get_server()->get_routes( 'barrio/v1' ) );
	}

	// In una richiesta nuova, dove nessuno ha ancora registrato gli shortcode.
	public function test_without_its_module_a_shortcode_leaves_no_text(): void {
		$form  = FormRepository::create( 'Contact', [], [], new FormVersion( [] ) );
		$text  = 'Before [barrio_form id="' . $form->id . '"] and [barrio_hours] after[barrio_chatbot]';
		$fresh = function () use ( $text ): string {
			remove_shortcode( 'barrio_form' );
			remove_shortcode( 'barrio_hours' );
			remove_shortcode( 'barrio_chatbot' );
			$this->go_to_home();
			return do_shortcode( $text );
		};
		$this->assertStringContainsString( '<form', $fresh() );

		$this->put(
			[
				'forms'   => false,
				'hours'   => false,
				'chatbot' => false,
			]
		);
		$this->assertSame( 'Before  and  after', $fresh() );

		// Acceso, ma con una migrazione che non passa: il modulo non parte.
		$this->put( [ 'forms' => true ] );
		update_option( 'barrio_forms_db_version', 0 );
		set_transient( 'barrio_forms_db_version_failed', '0001_forms.php: no', MINUTE_IN_SECONDS );
		$this->assertSame( 'Before  and  after', $fresh() );
	}

	public function test_the_seo_module_turned_off_registers_nothing_and_keeps_its_data(): void {
		$post = self::factory()->post->create();
		update_post_meta( $post, '_barrio_seo_title', 'Title' );
		RedirectRepository::create( '/old', '/new', RedirectCode::MovedPermanently );

		$this->put( [ 'seo' => false ] );
		$this->boot();
		$this->assertSame( [], $this->callbacks( 'seo' ) );
		$this->assertSame( [], preg_grep( '#^/barrio/v1/seo#', array_keys( rest_get_server()->get_routes( 'barrio/v1' ) ) ) );
		$this->assertNotSame( [], $this->callbacks( 'forms' ), 'The other modules stay on.' );

		$this->put( [ 'seo' => true ] );
		$this->boot();
		$this->assertSame( 'Title', get_post_meta( $post, '_barrio_seo_title', true ) );
		$this->assertSame( '/new', RedirectRepository::find( '/old' )['target'] ?? null );
	}

	public function test_popups_and_banners_turned_off_register_nothing_and_keep_their_data(): void {
		$id = BannerRepository::save(
			null,
			[
				'is_enabled' => true,
				'starts_at'  => null,
				'ends_at'    => null,
				'new_tab'    => false,
				'i18n'       => [
					'en' => [
						'text'     => 'Sale',
						'link_url' => null,
					],
				],
			]
		);

		$this->put(
			[
				'popups'  => false,
				'banners' => false,
			]
		);
		$this->boot();
		foreach ( [ 'popups', 'banners' ] as $module ) {
			$this->assertSame( [], $this->callbacks( $module ), "{$module}: no query and no asset in the site, no page and no route." );
			$this->assertSame( [], preg_grep( "#^/barrio/v1/{$module}#", array_keys( rest_get_server()->get_routes( 'barrio/v1' ) ) ) );
		}

		$this->put( [ 'banners' => true ] );
		$this->boot();
		$this->assertSame( 'Sale', BannerRepository::get( (int) $id )['i18n']['en']['text'] ?? null );
	}

	public function test_company_details_turned_off_register_nothing_and_keep_their_data(): void {
		update_option( 'barrio_company', [ 'legal_name' => 'Trattoria Mario S.r.l.' ] );

		$this->put( [ 'company' => false ] );
		remove_shortcode( 'barrio_company' );
		$this->go_to_home();
		$this->assertSame( [], $this->callbacks( 'company' ), 'No page, route, block or extension (barrio_company_loaded).' );
		$this->assertSame( [], preg_grep( '#^/barrio/v1/company#', array_keys( rest_get_server()->get_routes( 'barrio/v1' ) ) ) );
		$this->assertFalse( WP_Block_Type_Registry::get_instance()->is_registered( 'barrio/company' ) );
		$this->assertSame( '', do_shortcode( '[barrio_company]' ), 'The shortcode leaves no text.' );

		$this->put( [ 'company' => true ] );
		$this->go_to_home();
		$this->assertStringContainsString( 'Trattoria Mario S.r.l.', do_shortcode( '[barrio_company]' ) );
	}

	// Un'opzione che non esiste non resta in cache tra una richiesta e l'altra: ognuna letta nel sito va creata
	// all'avvio o da una migrazione, anche dove l'attivazione non è mai passata (gli altri siti di una rete). La prima
	// richiesta le crea e scrive i transient, la seconda deve leggere tutto in autoload.
	public function test_a_page_of_the_site_reads_every_option_from_autoload(): void {
		delete_option( Modules::OPTION );
		$this->go_to_home();
		$this->assertSame( [], array_values( preg_grep( "/option_name = '(_site)?(_transient_)?(timeout_)?barrio_/", $this->go_to_home() ) ) );
	}

	public function test_only_administrators_switch_modules(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		$this->assertSame( 403, rest_do_request( new WP_REST_Request( 'GET', '/barrio/v1/modules' ) )->get_status() );
		$this->assertSame( 403, $this->put( [ 'forms' => false ] )->get_status() );
		$this->assertSame( 400, $this->put( [ 'forms' => 'no' ] )->get_status() );
	}

	/** @param array<string, mixed> $body */
	private function put( array $body ): WP_REST_Response {
		$request = new WP_REST_Request( 'PUT', '/barrio/v1/modules' );
		$request->set_body_params( $body );
		return rest_do_request( $request );
	}

	// Come all'inizio di una richiesta: senza gli hook di prima, anche quelli di WordPress.
	private function boot(): void {
		$GLOBALS['wp_filter']      = []; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- il server REST di WordPress.
		Plugin::boot();
	}

	// Una richiesta della home con i soli hook del plugin e la cache delle opzioni vuota, come all'inizio di una
	// richiesta senza cache degli oggetti. I blocchi si registrano di nuovo su init.
	/** @return list<string> Le query della richiesta. */
	private function go_to_home(): array {
		foreach ( array_keys( WP_Block_Type_Registry::get_instance()->get_all_registered() ) as $name ) {
			if ( str_starts_with( $name, 'barrio/' ) ) {
				unregister_block_type( $name );
			}
		}
		$GLOBALS['wp_filter']      = []; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- il server REST di WordPress.
		wp_cache_flush();
		$queries = [];
		add_filter(
			'query',
			static function ( string $query ) use ( &$queries ): string {
				$queries[] = $query;
				return $query;
			}
		);
		Plugin::boot();
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- le azioni del core.
		do_action( 'init' );
		$this->go_to( home_url( '/' ) );
		do_action( 'template_redirect' );
		do_action( 'wp_enqueue_scripts' );
		// phpcs:enable
		get_echo( 'wp_head' );
		get_echo( 'wp_body_open' );
		get_echo( 'wp_footer' );
		return $queries;
	}

	/** @return list<string> Gli hook con una callback scritta nella cartella del modulo. */
	private function callbacks( string $module ): array {
		$found = [];
		foreach ( $GLOBALS['wp_filter'] as $name => $hook ) {
			foreach ( $hook->callbacks as $callbacks ) {
				foreach ( $callbacks as [ 'function' => $callback ] ) {
					$reflection = $callback instanceof Closure ? new ReflectionFunction( $callback ) : ( is_array( $callback ) ? new ReflectionMethod( $callback[0], $callback[1] ) : null );
					if ( $reflection && str_contains( (string) $reflection->getFileName(), "/modules/{$module}/" ) ) {
						$found[] = (string) $name;
					}
				}
			}
		}
		return array_values( array_unique( $found ) );
	}
}
