<?php

namespace BarrioSuite;

use DateTimeImmutable;
use Plugin_Upgrader;
use stdClass;
use WP_Ajax_Upgrader_Skin;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Le estensioni sono plugin separati, pubblicati con Barrio Suite come asset delle release GitHub del
 * repository (npm run release). Il catalog.json dell'ultima release dà nome e versione di ognuno; lo zip
 * è sempre l'asset {slug}.zip della stessa release, quindi un catalogo alterato non fa scaricare altro:
 *
 * - la pagina Estensioni (Barrio → Extensions) le installa, attiva, disattiva, aggiorna ed elimina con
 *   l'installatore di WordPress;
 * - la pagina Impostazioni (Barrio → Settings) aggiorna Barrio Suite allo stesso modo e attiva per tutti
 *   gli aggiornamenti automatici di WordPress, che per i nostri plugin avvengono ogni notte (nightly());
 * - gli aggiornamenti, anche di Barrio Suite, compaiono in Bacheca → Aggiornamenti come quelli degli
 *   altri plugin: ognuno ha l'header "Update URI: {REPO}" e qui si risponde al filtro di WordPress
 *   per quell'host (update_plugins_github.com).
 *
 * tested e changelog, le novità della versione dal readme, mancano nei cataloghi fino alla 0.1.7.
 *
 * @phpstan-type Item array{name: string, description: string, version: string, requires: string, requires_php: string, tested?: string, changelog?: string}
 */
final class Extensions {

	// Anche nell'header Update URI di ogni plugin: ExtensionsTest controlla che coincidano.
	public const REPO      = 'https://github.com/hellobarrio/suite-barrio';
	private const DOWNLOAD = self::REPO . '/releases/latest/download/';
	private const CATALOG  = self::DOWNLOAD . 'catalog.json';
	private const CACHE    = 'barrio_extensions_catalog';
	private const FAILED   = 'barrio_extensions_catalog_error';
	private const NIGHTLY  = 'barrio_nightly_update';

	/** @var array<string, Item>|WP_Error|null Per richiesta: anche un errore, così non si riprova per ogni plugin. */
	private static array|WP_Error|null $catalog = null;

	// Durante nightly(): solo allora WordPress aggiorna da solo i nostri plugin.
	private static bool $night = false;

	public static function boot(): void {
		register_deactivation_hook( dirname( __DIR__ ) . '/barrio-suite.php', [ self::class, 'deactivate' ] );
		add_filter( 'barrio_launch_steps', [ self::class, 'launch_steps' ] );
		add_filter( 'update_plugins_github.com', [ self::class, 'update' ], 10, 3 );
		add_filter( 'plugins_api', [ self::class, 'details' ], 10, 3 );
		add_action( 'rest_api_init', [ self::class, 'register' ] );
		add_action( 'init', [ self::class, 'schedule' ] );
		add_action( self::NIGHTLY, [ self::class, 'nightly' ] );
		add_filter( 'auto_update_plugin', [ self::class, 'at_night' ], 10, 2 );
		add_filter( 'barrio_admin_data', static fn( array $data ): array => $data + [ 'canActivatePlugins' => current_user_can( 'activate_plugins' ) ] );
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::NIGHTLY );
	}

	/**
	 * Messa online (src/Launch.php): fatto con gli aggiornamenti automatici accesi. Solo per chi gestisce
	 * i plugin, come la pagina Estensioni da cui legge (non l'amministratore di un sito di un multisite).
	 *
	 * @param array<string, bool> $steps
	 * @return array<string, bool>
	 */
	public static function launch_steps( array $steps ): array {
		return current_user_can( 'activate_plugins' ) ? $steps + [ 'updates' => self::auto_update() ] : $steps;
	}

	/*
	 * Un evento singolo alla prossima mezzanotte del sito, rimesso dopo ogni giro: segue il fuso del sito
	 * e l'ora legale, che un evento 'daily' sposterebbe. WP-Cron parte alla prima visita dopo mezzanotte.
	 * Solo sul sito principale, come gli aggiornamenti automatici di WordPress: i plugin sono di tutta la rete.
	 */
	public static function schedule(): void {
		if ( is_main_network() && is_main_site() && ! wp_next_scheduled( self::NIGHTLY ) ) {
			wp_schedule_single_event( ( new DateTimeImmutable( 'tomorrow', wp_timezone() ) )->getTimestamp(), self::NIGHTLY );
		}
	}

	/**
	 * Ogni notte i nostri plugin con gli aggiornamenti automatici accesi passano all'ultima versione, con il
	 * giro degli aggiornamenti automatici di WordPress: controlla la compatibilità, torna alla versione di prima
	 * se il sito dà un errore fatale, e manda l'email con l'esito. Nello stesso giro WordPress applica anche gli
	 * altri aggiornamenti automatici accesi, che farebbe comunque entro dodici ore.
	 */
	public static function nightly(): void {
		$ours = array_column( self::installed(), 'file' );
		if ( ! array_intersect( $ours, (array) get_site_option( 'auto_update_plugins', [] ) ) ) {
			return;
		}
		// Il catalogo e le versioni di adesso, non quelli dell'ultimo controllo di WordPress.
		delete_site_transient( self::CACHE );
		delete_site_transient( self::FAILED );
		self::$catalog = null;
		delete_site_transient( 'update_plugins' );
		self::$night = true;
		wp_maybe_auto_update();
		self::$night = false;
	}

	/**
	 * Nel suo giro con WP-Cron WordPress non aggiorna i nostri plugin: lo fa nightly(), che lascia fuori le
	 * copie di sviluppo. Fuori da WP-Cron il filtro non cambia niente, così in Plugin il link degli
	 * aggiornamenti automatici resta il solito.
	 *
	 * @param bool|null $update
	 */
	public static function at_night( mixed $update, object $item ): mixed {
		if ( self::REPO !== ( $item->id ?? null ) ) {
			return $update;
		}
		if ( self::$night ) {
			return self::is_checkout( dirname( (string) ( $item->plugin ?? '' ) ) ) ? false : $update;
		}
		return wp_doing_cron() ? false : $update;
	}

	/**
	 * Per WordPress, quando controlla gli aggiornamenti: la versione nel catalogo di un nostro plugin, con il logo
	 * che Bacheca → Aggiornamenti gli mette accanto. Il confronto con quella installata lo fa WordPress. Una copia di
	 * sviluppo non ne ha.
	 *
	 * @param array<string, mixed>|false $update
	 * @param array<string, string>      $plugin_data
	 * @return array<string, mixed>|false
	 */
	public static function update( mixed $update, array $plugin_data, string $plugin_file ): mixed {
		$catalog = self::REPO === ( $plugin_data['UpdateURI'] ?? '' ) ? self::catalog() : [];
		$item    = is_array( $catalog ) ? $catalog[ dirname( $plugin_file ) ] ?? null : null;
		return null === $item || self::is_checkout( dirname( $plugin_file ) ) ? $update : [
			'slug'         => dirname( $plugin_file ),
			'version'      => $item['version'],
			'package'      => self::DOWNLOAD . dirname( $plugin_file ) . '.zip',
			'url'          => self::REPO,
			'requires'     => $item['requires'],
			'requires_php' => $item['requires_php'],
			'tested'       => self::tested( $item ),
			'icons'        => [ 'svg' => plugins_url( 'assets/icon.svg', __DIR__ ) ],
		];
	}

	/**
	 * "Visualizza i dettagli" di un nostro plugin, che WordPress cercherebbe su WordPress.org: le novità della versione
	 * del catalogo e il link alla release.
	 */
	public static function details( mixed $result, string $action, object $args ): mixed {
		$slug = 'plugin_information' === $action ? (string) ( $args->slug ?? '' ) : '';
		if ( ! str_starts_with( $slug, 'barrio-suite' ) ) {
			return $result;
		}
		$catalog = self::catalog();
		if ( $catalog instanceof WP_Error ) {
			return $catalog;
		}
		$item = $catalog[ $slug ] ?? null;
		if ( null === $item ) {
			return $result;
		}
		$release = self::REPO . '/releases/latest';
		// Le voci del readme: "* " e il testo, con il codice tra apici inversi.
		$changes = preg_replace( [ '/^\* (.+)$/m', '/`([^`]+)`/', '/\n/' ], [ '<li>$1</li>', '<code>$1</code>', '' ], esc_html( $item['changelog'] ?? '' ) );
		return (object) [
			'name'          => $item['name'],
			'slug'          => $slug,
			'version'       => $item['version'],
			'author'        => 'Hellobarrio',
			'homepage'      => $release,
			'requires'      => $item['requires'],
			'requires_php'  => $item['requires_php'],
			'tested'        => self::tested( $item ),
			'download_link' => self::DOWNLOAD . "{$slug}.zip",
			'sections'      => [
				'changelog' => ( $changes ? "<ul>{$changes}</ul>" : '' ) . sprintf( '<p><a href="%s">%s</a></p>', esc_url( $release ), esc_html__( 'What is new in this release, on GitHub', 'barrio-suite' ) ),
			],
		];
	}

	/**
	 * La versione di WordPress con cui è provato: 7.2 vale anche per la 7.2.3, come su WordPress.org, o Bacheca →
	 * Aggiornamenti direbbe "non verificata" a ogni versione minore.
	 *
	 * @param Item $item
	 */
	private static function tested( array $item ): string {
		$tested  = $item['tested'] ?? '';
		$current = (string) preg_replace( '/-.*/', '', wp_get_wp_version() );
		return '' !== $tested && str_starts_with( "{$current}.", "{$tested}." ) ? $current : $tested;
	}

	public static function register(): void {
		register_rest_route(
			'barrio/v1',
			'/extensions',
			[
				[
					'methods'             => 'GET',
					'callback'            => [ self::class, 'list' ],
					'permission_callback' => static fn(): bool => current_user_can( 'activate_plugins' ),
					// refresh: senza la copia del catalogo dell'ultima ora ("Cerca aggiornamenti").
					'args'                => [ 'refresh' => [ 'type' => 'boolean' ] ],
				],
				[
					'methods'             => 'PUT',
					'callback'            => [ self::class, 'save' ],
					// Come il link "Attiva gli aggiornamenti automatici" in Plugin.
					'permission_callback' => static fn(): bool => self::can_auto_update(),
					'args'                => [
						'auto_update' => [
							'type'     => 'boolean',
							'required' => true,
						],
					],
				],
			]
		);
		register_rest_route(
			'barrio/v1',
			'/extensions/(?P<slug>[a-z0-9-]+)',
			[
				'methods'             => 'POST',
				'callback'            => [ self::class, 'act' ],
				// DISALLOW_FILE_MODS, o un sito di un multisite, toglie già install_plugins e update_plugins.
				'permission_callback' => static fn( WP_REST_Request $request ): bool => current_user_can(
					[
						'install'    => 'install_plugins',
						'update'     => 'update_plugins',
						'activate'   => 'activate_plugins',
						'deactivate' => 'activate_plugins',
						'delete'     => 'delete_plugins',
					][ $request['action'] ] ?? 'do_not_allow'
				),
				'args'                => [
					'action' => [
						'type'     => 'string',
						'enum'     => [ 'install', 'update', 'activate', 'deactivate', 'delete' ],
						'required' => true,
					],
				],
			]
		);
	}

	/**
	 * Le estensioni del catalogo e quelle installate, con lo stato. Senza catalogo (GitHub non
	 * risponde) restano quelle installate, con l'errore.
	 */
	public static function list( WP_REST_Request $request ): WP_REST_Response {
		if ( $request['refresh'] ) {
			delete_site_transient( self::CACHE );
			delete_site_transient( self::FAILED );
			self::$catalog = null;
		}
		$catalog   = self::catalog();
		$installed = self::installed();
		$items     = is_array( $catalog ) ? $catalog : [];
		$slugs     = array_diff( array_unique( [ ...array_keys( $items ), ...array_keys( $installed ) ] ), [ 'barrio-suite' ] );
		$list      = [];
		foreach ( $slugs as $slug ) {
			$local  = $installed[ $slug ] ?? null;
			$list[] = [
				'slug'        => $slug,
				'name'        => ( $local['Name'] ?? '' ) ?: $items[ $slug ]['name'] ?? $slug,
				// Tradotta, come in Plugin: get_plugins() non lo fa.
				'description' => ( $local ? get_plugin_data( WP_PLUGIN_DIR . "/{$local['file']}", false )['Description'] : '' ) ?: $items[ $slug ]['description'] ?? '',
				// L'ultima versione pubblicata e quella installata (null = non c'è).
				'version'     => $items[ $slug ]['version'] ?? null,
				'installed'   => $local['Version'] ?? null,
				'active'      => null !== $local && is_plugin_active( $local['file'] ),
			];
		}
		usort( $list, static fn( array $a, array $b ): int => strcasecmp( $a['name'], $b['name'] ) );
		return new WP_REST_Response(
			[
				'extensions'      => $list,
				// Barrio Suite si aggiorna come un'estensione, dalla pagina Impostazioni.
				'suite'           => [
					'version'   => $items['barrio-suite']['version'] ?? null,
					'installed' => BARRIO_SUITE_VERSION,
				],
				'error'           => $catalog instanceof WP_Error ? $catalog->get_error_message() : null,
				'can_install'     => current_user_can( 'install_plugins' ),
				'can_update'      => current_user_can( 'update_plugins' ),
				'can_delete'      => current_user_can( 'delete_plugins' ),
				'auto_update'     => self::auto_update(),
				'can_auto_update' => self::can_auto_update(),
				'auto_update_off' => self::runs_at_night() ? null : __( 'In a network of sites Barrio Suite updates by itself only if it is active on the main site, or on the whole network.', 'barrio-suite' ),
				'upload_url'      => network_admin_url( 'plugin-install.php?tab=upload' ),
			]
		);
	}

	// Risponde con l'elenco aggiornato, come GET /extensions.
	public static function save( WP_REST_Request $request ): WP_REST_Response {
		self::set_auto_update( (bool) $request['auto_update'] );
		return self::list( new WP_REST_Request() );
	}

	// Risponde con l'elenco aggiornato, come GET /extensions.
	public static function act( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$slug   = (string) $request['slug'];
		$action = (string) $request['action'];
		$local  = self::installed()[ $slug ] ?? null;
		$item   = in_array( $action, [ 'install', 'update' ], true ) ? self::catalog() : [];
		if ( $item instanceof WP_Error ) {
			return new WP_Error( $item->get_error_code(), $item->get_error_message(), [ 'status' => 502 ] );
		}
		$item = $item[ $slug ] ?? null;

		$error = null;
		if ( 'install' === $action && null === $local && null !== $item ) {
			$error = self::install( self::DOWNLOAD . "{$slug}.zip" );
			// Come WordPress in Plugin → Aggiungi: installare non basta per attivare.
			if ( null === $error && current_user_can( 'activate_plugins' ) ) {
				$error = activate_plugin( (string) ( self::installed()[ $slug ]['file'] ?? '' ) );
			}
			// Una nuova estensione si aggiorna da sola come le altre.
			if ( null === $error && self::auto_update() ) {
				self::set_auto_update( true );
			}
		} elseif ( 'update' === $action && self::is_checkout( $slug ) ) {
			$error = new WP_Error( 'barrio_checkout', __( 'This is a development copy with git: update it with git.', 'barrio-suite' ), [ 'status' => 409 ] );
		} elseif ( 'update' === $action && null !== $local && null !== $item && version_compare( $item['version'], $local['Version'], '>' ) ) {
			$error = self::upgrade( $local['file'], $item );
		} elseif ( 'activate' === $action && null !== $local ) {
			$error = activate_plugin( $local['file'] );
		} elseif ( 'deactivate' === $action && null !== $local && ! is_plugin_active_for_network( $local['file'] ) ) {
			// Non se è attiva in tutta la rete di un multisite: si disattiverebbe ovunque.
			deactivate_plugins( $local['file'] );
		} elseif ( 'delete' === $action && null !== $local && ! is_plugin_active( $local['file'] ) ) {
			$error = self::delete( $local['file'] );
		} else {
			$error = new WP_Error( 'barrio_extension_state', __( 'This extension cannot do that now: reload the page.', 'barrio-suite' ), [ 'status' => 409 ] );
		}
		if ( $error instanceof WP_Error ) {
			$data = $error->get_error_data();
			return new WP_Error( $error->get_error_code(), $error->get_error_message(), [ 'status' => is_array( $data ) ? $data['status'] ?? 500 : 500 ] );
		}
		return self::list( new WP_REST_Request() );
	}

	/*
	 * Gli aggiornamenti automatici sono quelli di WordPress (l'opzione auto_update_plugins, la stessa del
	 * link in Plugin): attivi per Barrio Suite e tutte le estensioni insieme, e si leggono da Barrio Suite.
	 */
	public static function auto_update(): bool {
		return self::runs_at_night() && in_array( plugin_basename( dirname( __DIR__ ) . '/barrio-suite.php' ), (array) get_site_option( 'auto_update_plugins', [] ), true );
	}

	private static function set_auto_update( bool $on ): void {
		$ours = array_column( self::installed(), 'file' );
		$list = array_diff( (array) get_site_option( 'auto_update_plugins', [] ), $ours );
		update_site_option( 'auto_update_plugins', array_values( $on ? [ ...$list, ...$ours ] : $list ) );
	}

	// Spenti da AUTOMATIC_UPDATER_DISABLED o da un filtro, o senza update_plugins (DISALLOW_FILE_MODS).
	public static function can_auto_update(): bool {
		require_once ABSPATH . 'wp-admin/includes/update.php';
		return self::runs_at_night() && current_user_can( 'update_plugins' ) && wp_is_auto_update_enabled_for_type( 'plugin' );
	}

	// Se nightly() può partire: WordPress aggiorna da solo soltanto dal sito principale della rete, e lì Barrio Suite
	// deve essere attivo.
	private static function runs_at_night(): bool {
		if ( ! is_multisite() ) {
			return true;
		}
		$suite   = plugin_basename( dirname( __DIR__ ) . '/barrio-suite.php' );
		$network = get_main_network_id();
		return isset( ( (array) get_network_option( $network, 'active_sitewide_plugins', [] ) )[ $suite ] )
			|| in_array( $suite, (array) get_blog_option( get_main_site_id( $network ), 'active_plugins', [] ), true );
	}

	// Una copia di sviluppo non si sovrascrive con lo zip: si perderebbe il lavoro non pubblicato. In un worktree .git è
	// un file.
	private static function is_checkout( string $slug ): bool {
		return file_exists( WP_PLUGIN_DIR . "/{$slug}/.git" );
	}

	/** @return array<string, Item>|WP_Error Per slug, cioè la cartella del plugin. */
	private static function catalog(): array|WP_Error {
		self::$catalog ??= self::fetch();
		return self::$catalog;
	}

	/** @return array<string, Item>|WP_Error */
	private static function fetch(): array|WP_Error {
		/** @var array<string, Item>|false $cached */
		$cached = get_site_transient( self::CACHE );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		// Un errore vale 5 minuti, come last_checked di WordPress: senza uscita verso GitHub ogni pagina aspetterebbe il
		// timeout. Si tiene il motivo, e il messaggio si traduce a ogni lettura.
		$reason  = get_site_transient( self::FAILED );
		$plugins = null;
		if ( ! is_string( $reason ) ) {
			$response = wp_remote_get( self::CATALOG, [ 'timeout' => 10 ] );
			$plugins  = is_wp_error( $response ) ? null : ( json_decode( wp_remote_retrieve_body( $response ), true )['plugins'] ?? null );
			if ( ! is_array( $plugins ) ) {
				$reason = is_wp_error( $response ) ? $response->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code( $response );
				set_site_transient( self::FAILED, $reason, 5 * MINUTE_IN_SECONDS );
			}
		}
		if ( ! is_array( $plugins ) ) {
			return new WP_Error(
				'barrio_catalog_unavailable',
				sprintf(
					/* translators: %s: error, for example "HTTP 404". */
					__( 'The list of extensions could not be loaded from GitHub (%s). Try again later, or upload the zip of an extension.', 'barrio-suite' ),
					(string) $reason
				)
			);
		}
		// Lo slug finisce nell'URL dello zip e nella cartella del plugin.
		$catalog = [];
		foreach ( $plugins as $slug => $item ) {
			if ( is_array( $item ) && preg_match( '/^[a-z0-9-]+$/', (string) $slug ) ) {
				$catalog[ (string) $slug ] = array_map( static fn( mixed $value ): string => is_scalar( $value ) ? (string) $value : '', $item + array_fill_keys( [ 'name', 'description', 'version', 'requires', 'requires_php' ], '' ) );
			}
		}
		/** @var array<string, Item> $catalog */
		set_site_transient( self::CACHE, $catalog, HOUR_IN_SECONDS );
		return $catalog;
	}

	/** @return array<string, array<string, string>> I nostri plugin installati per cartella, con file e header. */
	private static function installed(): array {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$installed = [];
		foreach ( get_plugins() as $file => $data ) {
			if ( self::REPO === ( $data['UpdateURI'] ?? '' ) ) {
				$installed[ dirname( $file ) ] = [ 'file' => $file ] + $data;
			}
		}
		return $installed;
	}

	// Come Plugin → Elimina, che esegue anche l'uninstall.php del plugin, se ce l'ha.
	private static function delete( string $file ): ?WP_Error {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		// Senza accesso diretto ai file WordPress stamperebbe il modulo delle credenziali FTP: qui nessuno lo vede.
		ob_start();
		$result = delete_plugins( [ $file ] );
		ob_end_clean();
		wp_clean_plugins_cache();
		if ( true === $result ) {
			return null;
		}
		return $result instanceof WP_Error ? $result : new WP_Error( 'barrio_filesystem', __( 'WordPress cannot delete plugin files on this server: delete the extension from Plugins.', 'barrio-suite' ) );
	}

	// Con l'installatore di WordPress, come Plugin → Aggiungi nuovo.
	private static function install( string $package ): ?WP_Error {
		return self::upgrader( static fn( Plugin_Upgrader $upgrader ): mixed => $upgrader->install( $package ) );
	}

	/**
	 * Con bulk_upgrade(), come "Aggiorna ora" in Plugin, e non install(): tiene la copia della versione di prima
	 * e la rimette se i file nuovi non si scrivono tutti, e il plugin resta attivo. Il pacchetto lo legge dal
	 * transient degli aggiornamenti: gli si dà il nostro, senza passare dal controllo di WordPress, che senza
	 * wordpress.org non vede nemmeno i nostri plugin.
	 *
	 * @param Item $item La voce del catalogo.
	 */
	private static function upgrade( string $file, array $item ): ?WP_Error {
		$updates           = get_site_transient( 'update_plugins' );
		$updates           = $updates instanceof stdClass ? $updates : new stdClass();
		$updates->response = [
			$file => (object) [
				'plugin'       => $file,
				'slug'         => dirname( $file ),
				'new_version'  => $item['version'],
				'package'      => self::DOWNLOAD . dirname( $file ) . '.zip',
				'requires'     => $item['requires'],
				'requires_php' => $item['requires_php'],
			],
		] + (array) ( $updates->response ?? [] );
		set_site_transient( 'update_plugins', $updates );
		return self::upgrader(
			static function ( Plugin_Upgrader $upgrader ) use ( $file ): mixed {
				$results = $upgrader->bulk_upgrade( [ $file ] );
				$result  = is_array( $results ) ? $results[ $file ] ?? false : false;
				// Riuscito, il risultato è l'array con i dettagli dell'installazione.
				return is_array( $result ) ? true : $result;
			}
		);
	}

	/**
	 * @param callable(Plugin_Upgrader): mixed $run
	 */
	private static function upgrader( callable $run ): ?WP_Error {
		// Fuori da wp-admin, come in WP_REST_Plugins_Controller.
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$skin   = new WP_Ajax_Upgrader_Skin();
		$result = $run( new Plugin_Upgrader( $skin ) );
		wp_clean_plugins_cache();
		if ( true === $result ) {
			return null;
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( $skin->get_errors()->has_errors() ) {
			return $skin->get_errors();
		}
		// Senza errori ma senza risultato: WordPress non può scrivere i file senza le credenziali FTP.
		return new WP_Error( 'barrio_filesystem', __( 'WordPress cannot write plugin files on this server. Download the zip of the extension and upload it from Plugins → Add New Plugin → Upload Plugin.', 'barrio-suite' ) );
	}
}
