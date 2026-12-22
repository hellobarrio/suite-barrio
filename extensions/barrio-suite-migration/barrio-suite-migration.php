<?php
/**
 * Plugin Name:       Barrio Suite Migration
 * Description:       Moves the data of Suite Barrio, the previous plugin, to Barrio Suite from Barrio → Migration, one module at a time: forms, SEO, company details, popups, banners, opening hours, blocks, ordering, duplication, columns, alt text and analytics. Once done, it can be removed.
 * Version:           0.1.7
 * Requires at least: 6.9
 * Requires PHP:      8.2
 * Author:            Hellobarrio
 * License:           GPL-2.0-or-later
 * Update URI:        https://github.com/hellobarrio/suite-barrio
 * Text Domain:       barrio-suite-migration
 * Domain Path:       /languages
 * Requires Plugins:  barrio-suite
 */

// Un file per modulo. I form si collegano solo con il loro modulo acceso; gli altri sempre, perché tengono spento il
// modulo finché il prototipo non è migrato.
//
// Ogni barrio_migration_{modulo}_run( $dry_run, &$report ) riempie il report (BarrioMigrationReport in
// phpstan.neon.dist) e restituisce null, o un WP_Error se non c'è niente da migrare.

use BarrioSuite\Admin;
use BarrioSuite\Database\Db;
use BarrioSuite\Modules;

defined( 'ABSPATH' ) || exit;

// Con un Barrio Suite più vecchio di così l'estensione non si collega. Si guarda agli agganci e non quando si carica il
// file: Barrio Suite si carica dopo (ordine alfabetico).
const BARRIO_MIGRATION_CORE = '0.1.7';

function barrio_migration_core(): bool {
	if ( defined( 'BARRIO_SUITE_VERSION' ) && version_compare( BARRIO_SUITE_VERSION, BARRIO_MIGRATION_CORE, '>=' ) ) {
		return true;
	}
	add_action( 'admin_notices', 'barrio_migration_core_notice' );
	return false;
}

function barrio_migration_core_notice(): void {
	if ( current_user_can( 'manage_options' ) ) {
		/* translators: 1: name of the extension, 2: version number. */
		wp_admin_notice( esc_html( sprintf( __( '%1$s does nothing until Barrio Suite is updated: it needs version %2$s or later.', 'barrio-suite-migration' ), 'Barrio Suite Migration', BARRIO_MIGRATION_CORE ) ), [ 'type' => 'error' ] );
	}
}

load_plugin_textdomain( 'barrio-suite-migration', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );

require __DIR__ . '/forms.php';
require __DIR__ . '/seo.php';
require __DIR__ . '/popups.php';
require __DIR__ . '/banners.php';
require __DIR__ . '/hours.php';
require __DIR__ . '/company.php';
require __DIR__ . '/blocks.php';
require __DIR__ . '/ordering.php';
require __DIR__ . '/duplicate.php';
require __DIR__ . '/columns.php';
require __DIR__ . '/alt.php';
require __DIR__ . '/analytics.php';

// I moduli di Barrio Suite con il nome del loro modulo nel prototipo (Suite Barrio → Strumenti). stats e info_azienda
// non sono tra gli strumenti: nel prototipo sono sempre accesi. Nell'ordine della pagina Migrazione, dopo Forms e SEO:
// Dati aziendali prende Info Azienda e, dove non ha niente, lo schema del SEO.
const BARRIO_MIGRATION_MODULES = [
	'company'   => 'info_azienda',
	'popups'    => 'popups',
	'banners'   => 'banners',
	'hours'     => 'orari',
	'blocks'    => 'blocks',
	'ordering'  => 'orders',
	'duplicate' => 'duplicate',
	'columns'   => 'columns',
	'alt'       => 'auto_alt',
	'analytics' => 'stats',
];

// Prima del boot di Barrio Suite (plugins_loaded, 10), che non carica i moduli spenti.
add_action(
	'plugins_loaded',
	static function (): void {
		if ( barrio_migration_core() ) {
			add_action( 'barrio_forms_loaded', 'barrio_migration_forms_boot' );
			barrio_migration_seo_boot();
			barrio_migration_modules_boot();
			add_action( 'admin_notices', 'barrio_migration_notice' );
			// Prima di Estensioni e Impostazioni (Admin::menu_end(), 11, aggiunta dopo).
			add_action( 'admin_menu', 'barrio_migration_menu', 11 );
			add_action( 'rest_api_init', 'barrio_migration_rest' );
			add_filter( 'barrio_admin_data', 'barrio_migration_admin_data' );
		}
	},
	9
);

function barrio_migration_modules_boot(): void {
	foreach ( BARRIO_MIGRATION_MODULES as $module => $prototype ) {
		// Altrimenti il sito avrebbe due popup, due link Duplica, due pulsanti Colonne, due sincronizzazioni degli orari,
		// e in GraphQL i tipi del prototipo. Una volta sola: chi riaccende il modulo prima della migrazione lo sceglie.
		if ( barrio_migration_prototype( $prototype ) && false === get_option( "barrio_migration_{$module}" ) ) {
			Modules::set( $module, false );
			update_option( "barrio_migration_{$module}", 'held' );
		}
	}
	barrio_migration_popups_boot();
	barrio_migration_banners_boot();
}

// Eliminando l'estensione a metà nessuno direbbe più perché i moduli trattenuti sono spenti: si riaccendono, tranne quelli
// che il prototipo ha ancora accesi, che il sito avrebbe due volte. Cosa è già passato resta scritto (barrio_migration_*):
// senza, reinstallandola popup e banner si migrerebbero di nuovo e i form sembrerebbero di un altro.
function barrio_migration_uninstall(): void {
	$sites = is_multisite() ? get_sites(
		[
			'fields' => 'ids',
			'number' => 0,
		]
	) : [ 0 ];
	foreach ( $sites as $site ) {
		if ( $site ) {
			switch_to_blog( (int) $site );
		}
		$disabled = (array) get_option( 'barrio_disabled_modules', [] );
		foreach ( [ 'seo' => 'seo' ] + BARRIO_MIGRATION_MODULES as $module => $prototype ) {
			if ( 'held' === get_option( "barrio_migration_{$module}" ) ) {
				delete_option( "barrio_migration_{$module}" );
				if ( ! barrio_migration_prototype( $prototype ) ) {
					$disabled = array_diff( $disabled, [ $module ] );
				}
			}
		}
		update_option( 'barrio_disabled_modules', array_values( $disabled ) );
		if ( $site ) {
			restore_current_blog();
		}
	}
}

// Il prototipo è attivo con quel modulo acceso.
function barrio_migration_prototype( string $module ): bool {
	return function_exists( 'suite_barrio_tools_module_enabled' ) && suite_barrio_tools_module_enabled( $module );
}

// I dati del prototipo che il run di un passaggio trova nel database, con gli stessi controlli: restano anche con Suite
// Barrio disattivato, e la prova a vuoto li migra.
function barrio_migration_found( string $id ): bool {
	global $wpdb;
	$saved = static fn( string ...$names ): bool => (bool) array_filter( $names, static fn( string $name ): bool => false !== get_option( $name ) );
	return match ( $id ) {
		'seo'       => $saved( 'suite_barrio_meta_settings', 'suite_barrio_meta_content', 'suite_barrio_schema_settings', 'suite_barrio_redirects' ) || barrio_migration_seo_meta_found(),
		'company'   => [] !== array_filter( (array) get_option( 'suite_barrio_company_info', [] ) ),
		'popups'    => barrio_migration_records( "{$wpdb->prefix}wpb_popups" ),
		'banners'   => barrio_migration_records( "{$wpdb->prefix}wpb_banners" ),
		'hours'     => [] !== (array) get_option( 'suite_barrio_orari_settings', [] ) || [] !== (array) get_option( 'suite_barrio_orari_data', [] ),
		'blocks'    => $saved( 'suite_barrio_blocks_settings' ),
		'ordering'  => $saved( 'suite_barrio_orders_settings' ) || null !== Db::var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE meta_key = %s LIMIT 1', $wpdb->termmeta, 'suite_barrio_term_order' ) ),
		'duplicate' => $saved( 'suite_barrio_duplicate_settings' ),
		'columns'   => [] !== array_filter( (array) get_option( 'suite_barrio_columns_settings', [] ) ),
		'alt'       => $saved( ...array_map( static fn( string $name ): string => "suite_barrio_alt_ai_{$name}", BARRIO_MIGRATION_ALT_OPTIONS ) ),
		'analytics' => [] !== (array) get_option( 'suite_barrio_stats_settings', [] ) || $saved( 'suite_barrio_stats_tokens' ),
		default     => false,
	};
}

// I moduli trattenuti, con il link alla pagina che li migra.
function barrio_migration_notice(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$titles = barrio_migration_titles();
	$held   = array_filter( [ 'seo', ...array_keys( BARRIO_MIGRATION_MODULES ) ], static fn( string $module ): bool => 'held' === get_option( "barrio_migration_{$module}" ) && ! Modules::is_enabled( $module ) );
	if ( $held ) {
		printf(
			'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: %s: list of module names. */
					__( 'These modules of Barrio Suite stay off until the same modules of Suite Barrio are migrated, so the site does not get them twice: %s.', 'barrio-suite-migration' ),
					implode( ', ', array_map( static fn( string $module ): string => $titles[ $module ][0], $held ) )
				)
			),
			esc_url( admin_url( 'admin.php?page=barrio-migration' ) ),
			esc_html__( 'Migrate them', 'barrio-suite-migration' )
		);
	}
}

/**
 * Nome e descrizione di ogni passaggio, nell'ordine della pagina.
 *
 * @return array<string, array{string, string}>
 */
function barrio_migration_titles(): array {
	return [
		'forms'     => [ __( 'Forms', 'barrio-suite-migration' ), __( 'Forms with the same ID, their entries and uploaded files, notifications and settings. Last, the old shortcodes in contents, meta and widgets become [barrio_form].', 'barrio-suite-migration' ) ],
		'seo'       => [ __( 'SEO', 'barrio-suite-migration' ), __( 'Settings, schema of the organization, meta of contents and terms, redirects.', 'barrio-suite-migration' ) ],
		'company'   => [ __( 'Company details', 'barrio-suite-migration' ), __( 'The company details of Suite Barrio (Info Azienda) first, then the SEO schema where Info Azienda has nothing. Only in the empty fields.', 'barrio-suite-migration' ) ],
		'popups'    => [ __( 'Popups', 'barrio-suite-migration' ), __( 'Popups with their translations: the active one stays on.', 'barrio-suite-migration' ) ],
		'banners'   => [ __( 'Banners', 'barrio-suite-migration' ), __( 'Banners with their translations: the active one stays on.', 'barrio-suite-migration' ) ],
		'hours'     => [ __( 'Opening hours', 'barrio-suite-migration' ), __( 'The Google Place ID and the last week read from Google.', 'barrio-suite-migration' ) ],
		'blocks'    => [ __( 'Blocks', 'barrio-suite-migration' ), __( 'The blocks allowed to each role and the editor of each content type.', 'barrio-suite-migration' ) ],
		'ordering'  => [ __( 'Ordering', 'barrio-suite-migration' ), __( 'The sortable types and taxonomies, with the order of the terms.', 'barrio-suite-migration' ) ],
		'duplicate' => [ __( 'Duplication', 'barrio-suite-migration' ), __( 'The content types with the Duplicate link.', 'barrio-suite-migration' ) ],
		'columns'   => [ __( 'Columns', 'barrio-suite-migration' ), __( 'The columns chosen in each list of contents, with their names.', 'barrio-suite-migration' ) ],
		'alt'       => [ __( 'Alt text', 'barrio-suite-migration' ), __( 'The alt text written on upload.', 'barrio-suite-migration' ) ],
		'analytics' => [ __( 'Analytics', 'barrio-suite-migration' ), __( 'The Google Analytics property, checked with the service account.', 'barrio-suite-migration' ) ],
	];
}

/**
 * I passaggi di Barrio → Migration, nell'ordine in cui farli. status: pending, migrated o empty (niente da migrare);
 * items: ciò che la pagina chiede uno per richiesta (i form, i blocchi di ID del SEO), prima di chiudere con una senza
 * item. Contare i blocchi legge tutti i loro meta: senza $items si ha solo lo stato.
 *
 * @return list<array{id: string, title: string, description: string, status: string, path: string, items: list<int>, columns: array<string, string>}>
 */
function barrio_migration_steps( bool $with_items = true ): array {
	$titles = barrio_migration_titles();
	$counts = [
		'data'     => __( 'Data', 'barrio-suite-migration' ),
		'found'    => __( 'Found', 'barrio-suite-migration' ),
		'migrated' => __( 'Migrated', 'barrio-suite-migration' ),
		'skipped'  => __( 'Skipped', 'barrio-suite-migration' ),
	];
	$steps  = [];
	foreach ( barrio_migration_ids() as $id ) {
		$columns = $counts;
		$items   = [];
		if ( 'forms' === $id ) {
			[ $items, $pending ] = barrio_migration_forms_ids();
			$status              = $pending ? 'pending' : ( $items ? 'migrated' : 'empty' );
			$columns             = [
				'id'            => __( 'ID', 'barrio-suite-migration' ),
				'title'         => __( 'Form', 'barrio-suite-migration' ),
				'entries'       => __( 'Entries', 'barrio-suite-migration' ),
				'migrated'      => __( 'Migrated', 'barrio-suite-migration' ),
				'files'         => __( 'Files', 'barrio-suite-migration' ),
				'missing_files' => __( 'Missing files', 'barrio-suite-migration' ),
				'result'        => __( 'Result', 'barrio-suite-migration' ),
			];
		} else {
			$state  = get_option( "barrio_migration_{$id}" );
			$status = match ( true ) {
				'migrated' === $state => 'migrated',
				'held' === $state || barrio_migration_prototype( BARRIO_MIGRATION_MODULES[ $id ] ?? 'seo' ) || barrio_migration_found( $id ) => 'pending',
				default => 'empty',
			};
			if ( 'seo' === $id ) {
				$columns = array_slice( $counts, 0, 3 ) + [ 'default' => __( 'Default', 'barrio-suite-migration' ) ] + $counts;
				$items   = $with_items && 'empty' !== $status ? barrio_migration_seo_items() : [];
			}
		}
		$steps[] = [
			'id'          => $id,
			'title'       => $titles[ $id ][0],
			'description' => $titles[ $id ][1],
			'status'      => $status,
			'path'        => "/barrio/v1/migration/{$id}",
			'items'       => $items,
			'columns'     => $columns,
		];
	}
	return $steps;
}

// Forms solo con il suo modulo acceso: scrive con le sue classi e nelle sue tabelle.
/** @return list<string> */
function barrio_migration_ids(): array {
	return [ ...( Modules::is_enabled( 'forms' ) ? [ 'forms' ] : [] ), 'seo', ...array_keys( BARRIO_MIGRATION_MODULES ) ];
}

// Solo con qualcosa da migrare: un modulo del prototipo acceso o con i suoi dati, uno trattenuto o un form non ancora
// passato.
function barrio_migration_menu(): void {
	if ( current_user_can( 'manage_options' ) && in_array( 'pending', array_column( barrio_migration_steps( false ), 'status' ), true ) ) {
		Admin::add_page( 'barrio-migration', __( 'Migration', 'barrio-suite-migration' ), 'manage_options' );
	}
}

/**
 * Per la pagina Migrazione del core, in window.barrioAdmin.migration.
 *
 * @param array<string, mixed> $data
 * @return array<string, mixed>
 */
function barrio_migration_admin_data( array $data ): array {
	return current_user_can( 'manage_options' ) ? $data + [ 'migration' => barrio_migration_steps() ] : $data;
}

function barrio_migration_rest(): void {
	$admin = static fn(): bool => current_user_can( 'manage_options' );
	register_rest_route(
		'barrio/v1',
		'/migration/(?P<step>[a-z]+)',
		[
			'methods'             => 'POST',
			'callback'            => 'barrio_migration_rest_run',
			'permission_callback' => $admin,
			'args'                => [
				'step'    => [
					'type' => 'string',
					'enum' => barrio_migration_ids(),
				],
				'dry_run' => [
					'type'     => 'boolean',
					'required' => true,
				],
				'item'    => [
					'type'    => 'integer',
					'minimum' => 1,
				],
			],
		]
	);
}

/**
 * Un passaggio, o un suo item (un form, un blocco di ID del SEO), con il passaggio com'è dopo.
 *
 * @return array{rows: list<array<string, int|string>>, notes: list<string>, warnings: list<string>, step: array<string, mixed>}|WP_Error
 */
function barrio_migration_rest_run( WP_REST_Request $request ): array|WP_Error {
	global $wpdb;
	// Due richieste insieme creerebbero popup e banner due volte. Il lock cade con la connessione, quindi anche dopo un
	// tempo scaduto; il nome include il database, come in Migrator.
	$lock = 'barrio_migration_' . md5( DB_NAME . '.' . $wpdb->prefix ); // @phpstan-ignore constant.notFound (definita in wp-config.php)
	if ( '1' !== Db::var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
		return new WP_Error( 'barrio_migration_running', 'Another migration is running.', [ 'status' => 409 ] );
	}
	// Un form con molte registrazioni o file può durare: il limite si alza, mai si abbassa. Quello dell'hosting resta:
	// un form interrotto si annulla da solo e si rilancia.
	$limit = (int) ini_get( 'max_execution_time' );
	if ( $limit > 0 && $limit < 300 && function_exists( 'set_time_limit' ) ) {
		set_time_limit( 300 );
	}
	$step    = (string) $request['step'];
	$dry_run = (bool) $request['dry_run'];
	try {
		$report = match ( true ) {
			'forms' === $step => isset( $request['item'] ) ? barrio_migration_run( $dry_run, [ (int) $request['item'] ], false ) : barrio_migration_run( $dry_run, [] ),
			'seo' === $step => isset( $request['item'] ) ? barrio_migration_seo_run( $dry_run, [ (int) $request['item'] ], false ) : barrio_migration_seo_run( $dry_run, [] ),
			array_key_exists( $step, BARRIO_MIGRATION_MODULES ) => barrio_migration_module_run( $step, $dry_run ),
			default => new WP_Error( 'rest_invalid_param', 'Unknown step.' ),
		};
	} catch ( Throwable $e ) {
		// Un errore del database (Db lancia RuntimeException) con il suo motivo, non come errore critico di WordPress.
		return new WP_Error( 'barrio_migration_error', $e->getMessage(), [ 'status' => 500 ] );
	} finally {
		Db::var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
	}
	if ( $report instanceof WP_Error ) {
		return new WP_Error( $report->get_error_code(), $report->get_error_message(), [ 'status' => 400 ] );
	}
	$now = current( wp_list_filter( barrio_migration_steps(), [ 'id' => $step ] ) );
	// La prova a vuoto non migra: le sue righe dicono cosa si migrerebbe.
	if ( $dry_run && $now ) {
		$now['columns']['migrated'] = __( 'Migratable', 'barrio-suite-migration' );
	}
	return [
		'rows'     => $report['forms'] ?? $report['counts'],
		'notes'    => $report['notes'],
		'warnings' => $report['warnings'],
		'step'     => $now,
	];
}

// L'indirizzo del frontend headless (barrio_frontend, di barrio-suite-wpgraphql) da un URL del prototipo; vuoto se è
// quello di WordPress, o se Barrio Suite ne ha già uno, che resta.
function barrio_migration_frontend( string $url ): string {
	$url = trim( $url );
	if ( '' === $url || ! empty( ( (array) get_option( 'barrio_frontend', [] ) )['url'] ) ) {
		return '';
	}
	$url = untrailingslashit( esc_url_raw( preg_match( '#^https?://#i', $url ) ? $url : "https://{$url}", [ 'http', 'https' ] ) );
	return untrailingslashit( home_url() ) === $url ? '' : $url;
}

/**
 * Il passaggio di un modulo, poi lo scambio tra il modulo del prototipo e quello di Barrio Suite. Si può rilanciare:
 * ciò che Barrio Suite ha già resta com'è. La prova a vuoto dà gli stessi conteggi e avvisi e non scrive niente.
 *
 * @param key-of<BARRIO_MIGRATION_MODULES> $module
 * @return BarrioMigrationReport|WP_Error
 */
function barrio_migration_module_run( string $module, bool $dry_run ): array|WP_Error {
	$report = [
		'counts'   => [],
		'notes'    => [],
		'warnings' => [],
	];
	$error  = match ( $module ) {
		'popups'    => barrio_migration_popups_run( $dry_run, $report ),
		'banners'   => barrio_migration_banners_run( $dry_run, $report ),
		'hours'     => barrio_migration_hours_run( $dry_run, $report ),
		'company'   => barrio_migration_company_run( $dry_run, $report ),
		'blocks'    => barrio_migration_blocks_run( $dry_run, $report ),
		'ordering'  => barrio_migration_ordering_run( $dry_run, $report ),
		'duplicate' => barrio_migration_duplicate_run( $dry_run, $report ),
		'columns'   => barrio_migration_columns_run( $dry_run, $report ),
		'alt'       => barrio_migration_alt_run( $dry_run, $report ),
		'analytics' => barrio_migration_analytics_run( $dry_run, $report ),
	};
	// Il modulo del prototipo acceso ma mai configurato: senza lo scambio quello di Barrio Suite resterebbe spento.
	if ( $error && 'barrio_migration_no_prototype' === $error->get_error_code() && barrio_migration_prototype( BARRIO_MIGRATION_MODULES[ $module ] ) ) {
		$report['notes'][] = $error->get_error_message() . ' Nothing to migrate.';
		$error             = null;
	}
	if ( $error || $dry_run ) {
		return $error ?? $report;
	}
	update_option( 'suite_barrio_tools_modules', [ BARRIO_MIGRATION_MODULES[ $module ] => 0 ] + (array) get_option( 'suite_barrio_tools_modules', [] ) );
	Modules::set( $module, true );
	update_option( "barrio_migration_{$module}", 'migrated' );
	return $report;
}

/**
 * Le tabelle di un modulo, prima di scriverci: se all'avvio non sono state create, l'errore arriva qui.
 *
 * @param key-of<BARRIO_MIGRATION_MODULES> $module
 */
function barrio_migration_tables( string $module ): ?WP_Error {
	$migrator = Modules::migrator( $module );
	$error    = $migrator->run();
	if ( $error || ! $migrator->is_current() ) {
		return $error ?? new WP_Error( 'barrio_migration_tables', "The tables of the Barrio Suite {$module} module are being created by another request: migrate again." );
	}
	return null;
}

function barrio_migration_table_exists( string $table ): bool {
	global $wpdb;
	return Db::var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;
}

// La tabella c'è e ha almeno un record: il prototipo la crea all'accensione del modulo, anche se poi resta vuota.
function barrio_migration_records( string $table ): bool {
	global $wpdb;
	return barrio_migration_table_exists( $table ) && null !== Db::var( $wpdb->prepare( 'SELECT 1 FROM %i LIMIT 1', $table ) );
}

/**
 * Le traduzioni di popup o banner del prototipo, per ID e lingua, senza la principale, che è nella riga del record.
 * La tabella c'è dalla versione 1.1 dei moduli: prima c'era una lingua sola.
 *
 * @return array<int, array<string, array<string, string|null>>>
 */
function barrio_migration_translations( string $table, string $key, string $main ): array {
	global $wpdb;
	$texts = [];
	if ( barrio_migration_table_exists( $table ) ) {
		foreach ( Db::rows( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id', $table ) ) as $text ) {
			$lang = barrio_migration_lang( (string) $text['lang'], $main );
			if ( $lang !== $main ) {
				$texts[ (int) $text[ $key ] ][ $lang ] = $text;
			}
		}
	}
	return $texts;
}

/**
 * I contenuti con gli shortcode del prototipo, con i loro attributi: dopo la migrazione non stampano niente.
 *
 * @param list<string> $tags
 * @return list<string>
 */
function barrio_migration_shortcode_uses( array $tags ): array {
	global $wpdb;
	$like  = implode( ' OR ', array_map( static fn( string $tag ): string => $wpdb->prepare( 'post_content LIKE %s', '%' . $wpdb->esc_like( "[{$tag}" ) . '%' ), $tags ) );
	$posts = Db::rows( $wpdb->prepare( 'SELECT ID, post_title, post_type, post_content FROM %i WHERE post_type <> %s AND post_status <> %s AND (', $wpdb->posts, 'revision', 'auto-draft' ) . $like . ') ORDER BY ID' );
	$uses  = [];
	foreach ( $posts as $post ) {
		preg_match_all( '/' . get_shortcode_regex( $tags ) . '/', (string) $post['post_content'], $matches, PREG_SET_ORDER );
		foreach ( $matches as $match ) {
			$uses[] = "{$post['post_type']} {$post['ID']} \"{$post['post_title']}\": {$match[0]}";
		}
	}
	return $uses;
}

/**
 * Un avviso per ogni dato pieno con una chiave che il prototipo, in tutta la storia del suo repo, non ha mai avuto: viene
 * da una versione modificata per un sito, e senza avviso si perderebbe. Solo il nome: il valore
 * può essere una chiave segreta.
 *
 * @param array<mixed>  $data
 * @param list<string>  $known
 * @param list<string>  $warnings
 */
function barrio_migration_unknown( string $where, array $data, array $known, array &$warnings ): void {
	foreach ( array_keys( array_diff_key( array_filter( $data ), array_flip( $known ) ) ) as $key ) {
		$warnings[] = "{$where}: Suite Barrio never had \"{$key}\" (a version changed for this site?), it was not migrated.";
	}
}

/**
 * Le opzioni del modulo, per prefisso, che il prototipo non ha mai avuto. Quelle per ID (le colonne scelte di un form)
 * valgono per il nome senza l'ID.
 *
 * @param list<string> $prefixes
 * @param list<string> $known
 * @param list<string> $warnings
 */
function barrio_migration_unknown_options( string $where, array $prefixes, array $known, array &$warnings ): void {
	global $wpdb;
	$options = [];
	foreach ( $prefixes as $prefix ) {
		foreach ( Db::col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s ORDER BY option_name', $wpdb->options, $wpdb->esc_like( $prefix ) . '%' ) ) as $name ) {
			if ( ! in_array( preg_replace( '/_\d+$/', '', $name ), $known, true ) ) {
				$options[ $name ] = get_option( $name );
			}
		}
	}
	barrio_migration_unknown( $where, $options, [], $warnings );
}

/**
 * Le colonne di una tabella del prototipo che il prototipo non ha mai avuto, anche vuote: sono già una modifica.
 *
 * @param list<string> $known
 * @param list<string> $warnings
 */
function barrio_migration_unknown_columns( string $where, string $table, array $known, array &$warnings ): void {
	global $wpdb;
	$columns = array_diff( Db::col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) ), $known );
	barrio_migration_unknown( $where, array_fill_keys( array_map( static fn( string $column ): string => "{$table}.{$column}", $columns ), true ), [], $warnings );
}

/**
 * Un link come lo vogliono popup e banner (un percorso o http/https), o null.
 */
function barrio_migration_link( string $link ): ?string {
	$link = esc_url_raw( trim( $link ) );
	return preg_match( '#^(/|https?://)#', $link ) && strlen( $link ) <= 2048 ? $link : null;
}
