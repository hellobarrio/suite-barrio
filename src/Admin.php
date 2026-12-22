<?php

namespace BarrioSuite;

use WP_Post_Type;

/**
 * Menu "Barrio" e la sua app React (assets/src, compilata in build/) per tutte le pagine: la Bacheca,
 * una voce per ogni modulo acceso, Estensioni e Impostazioni. Un modulo aggiunge la sua pagina con
 * add_page() su admin_menu e i suoi dati per il JavaScript con il filtro barrio_admin_data.
 */
final class Admin {

	private const PAGE = 'barrio';

	/** @var list<string> */
	private static array $ai = [];

	// L'icona del prototipo: WordPress ricolora l'SVG come le altre icone del menu.
	private const ICON = 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAyMCAyMCIgd2lkdGg9IjIwIiBoZWlnaHQ9IjIwIiBhcmlhLWhpZGRlbj0idHJ1ZSIgZm9jdXNhYmxlPSJmYWxzZSIgcm9sZT0iaW1nIj48cGF0aCBmaWxsPSJibGFjayIgZD0iTTUsNWgyLjV2Mi41SDVaTTAsOC43NWgyLjV2Mi41SDBaTTIuNSwxMS4yNWgyLjV2Mi41SDIuNVpNNSwxMy43NWgxMHYyLjVINVpNMTcuNSw4Ljc1aDIuNXYyLjVIMTcuNVpNMTUsMTEuMjVoMi41djIuNUgxNVpNMTIuNSw1aDIuNXYyLjVIMTIuNVoiLz48L3N2Zz4=';

	public static function boot(): void {
		// Prima e dopo le pagine dei moduli, che si aggiungono con la priorità di default.
		add_action( 'admin_menu', [ self::class, 'menu' ], 9 );
		add_action( 'admin_menu', [ self::class, 'menu_end' ], 11 );
		add_action( 'admin_init', [ self::class, 'privacy' ] );
	}

	// Impostazioni → Privacy: il testo suggerito per l'informativa del sito, dei moduli accesi che tengono dati di
	// persone. Le estensioni con servizi esterni aggiungono il loro.
	public static function privacy(): void {
		$text = array_filter(
			[
				Modules::is_enabled( 'forms' ) ? __( 'When someone sends a form of this site, the site keeps what they fill in and the files they attach, with the date and the address of the page, but not their IP address or their browser. Entries stay until they are deleted, or for the days chosen in the settings of the forms, and the personal data tools of WordPress export and erase them by email address. A form can also send its entries to another service, such as a newsletter, when an integration is turned on for it.', 'barrio-suite' ) : '',
				Modules::is_enabled( 'agents' ) ? sprintf(
					/* translators: %s: address of the privacy policy of Google. */
					__( 'Users of this site who write to its AI agents send their messages, and what the tools read on the site, to Google (Vertex AI). Their conversations are kept for 90 days after the last message, and only who wrote them can see them. Privacy policy of Google: %s', 'barrio-suite' ),
					'https://policies.google.com/privacy'
				) : '',
				Modules::is_enabled( 'chatbot' ) ? sprintf(
					/* translators: %s: address of the privacy policy of Google. */
					__( 'Visitors who write to the chatbot of this site send their questions, with the last messages of the conversation, to Google (Vertex AI), which answers only from the contents of the site. The conversation stays in their browser until they close the tab; to limit the messages of each visitor, the site keeps a hash of the IP address, not the address, for a day. If the site saves the conversations, it keeps questions and answers, without the IP address or anything else that says who wrote them, for the days chosen in the settings of the chatbot. Privacy policy of Google: %s', 'barrio-suite' ),
					'https://policies.google.com/privacy'
				) : '',
			]
		);
		if ( $text ) {
			wp_add_privacy_policy_content( 'Barrio Suite', '<p>' . implode( '</p><p>', array_map( 'esc_html', $text ) ) . '</p>' );
		}
	}

	// La Bacheca si apre con read: ogni card controlla la capability del suo modulo (menu_end() la toglie a chi non
	// ne ha).
	public static function menu(): void {
		self::$ai = [];
		add_menu_page( 'Barrio Suite', 'Barrio', 'read', self::PAGE, [ self::class, 'page' ], self::ICON, 30 );
		self::add_page( self::PAGE, __( 'Dashboard', 'barrio-suite' ), 'read' );
	}

	public static function menu_end(): void {
		$ai = current( array_filter( [ 'manage_options', ...self::$ai ], 'current_user_can' ) );
		if ( $ai ) {
			self::add_page( 'barrio-ai', __( 'AI', 'barrio-suite' ), $ai );
		}
		// Installare e aggiornare richiedono altre capability (src/Extensions.php).
		self::add_page( 'barrio-extensions', __( 'Extensions', 'barrio-suite' ), 'activate_plugins' );
		self::add_page( 'barrio-settings', __( 'Settings', 'barrio-suite' ), 'manage_options' );
		// Con la sola Bacheca, vuota per chi non ha la capability di alcun modulo, niente menu. WordPress la aprirebbe
		// ancora dal suo indirizzo, con i dati per il JavaScript nel sorgente.
		if ( count( $GLOBALS['submenu'][ self::PAGE ] ?? [] ) < 2 ) {
			remove_menu_page( self::PAGE );
			add_action( 'load-toplevel_page_' . self::PAGE, static fn() => wp_die( esc_html__( 'You are not allowed to open this page.', 'barrio-suite' ), 403 ), 0 );
		}
	}

	/**
	 * Barrio → AI: le schede dei moduli dell'AI accesi, che qui su admin_menu dicono chi le apre, più la Panoramica e le
	 * Impostazioni degli amministratori. La pagina si aggiunge una volta, in menu_end().
	 */
	public static function ai_tab( string ...$caps ): void {
		array_push( self::$ai, ...$caps );
	}

	/**
	 * Barrio → Funzionalità: gli strumenti per i contenuti (Blocchi, Ordinamento, Duplicazione, Colonne) in una pagina
	 * sola, con una scheda per modulo acceso, per gli amministratori. Ogni modulo la chiede su admin_menu: la pagina si
	 * aggiunge una volta. Con tutti spenti non c'è.
	 */
	public static function contents_tab(): void {
		if ( current_user_can( 'manage_options' ) && ! get_plugin_page_hook( 'barrio-contents', self::PAGE ) ) {
			self::add_page( 'barrio-contents', __( 'Features', 'barrio-suite' ), 'manage_options' );
		}
	}

	/**
	 * I tipi di contenuto e le tassonomie degli strumenti di Funzionalità: quelli nel menu dell'admin, senza gli
	 * allegati. Fuori quelli interni, che hanno l'interfaccia ma non il menu: pattern, menu di navigazione, i gruppi di
	 * campi di ACF. Le tassonomie solo di quei tipi (non le categorie dei link), con i nomi dei tipi che le usano: due
	 * possono chiamarsi entrambe "Categorie". viewable: ha pagine nel sito.
	 *
	 * @return array{post_types: list<array{name: string, label: string, viewable: bool}>, taxonomies: list<array{name: string, label: string, viewable: bool, types: list<string>}>}
	 */
	public static function content_types(): array {
		$types = array_filter( get_post_types( [ 'show_ui' => true ], 'objects' ), static fn( WP_Post_Type $type ): bool => (bool) $type->show_in_menu );
		unset( $types['attachment'] );
		$label      = static fn( WP_Post_Type $type ): string => $type->labels->name;
		$taxonomies = [];
		foreach ( get_taxonomies( [ 'show_ui' => true ], 'objects' ) as $taxonomy ) {
			$used = array_intersect_key( $types, array_flip( $taxonomy->object_type ) );
			if ( $used && $taxonomy->show_in_menu ) {
				$taxonomies[] = [
					'name'     => $taxonomy->name,
					'label'    => $taxonomy->labels->name,
					'viewable' => is_taxonomy_viewable( $taxonomy ),
					'types'    => array_values( array_map( $label, $used ) ),
				];
			}
		}
		return [
			'post_types' => array_values(
				array_map(
					static fn( WP_Post_Type $type ): array => [
						'name'     => $type->name,
						'label'    => $label( $type ),
						'viewable' => is_post_type_viewable( $type ),
					],
					$types
				)
			),
			'taxonomies' => $taxonomies,
		];
	}

	// Gli avvisi del plugin solo qui, non in tutto l'admin: la Bacheca, Plugin e le pagine Barrio.
	public static function notices_here(): bool {
		$screen = (string) get_current_screen()?->id;
		return in_array( $screen, [ 'dashboard', 'plugins' ], true ) || str_contains( $screen, 'barrio' );
	}

	// L'hook della pagina, per caricare altro con load-{$hook}; false se chi guarda non può aprirla.
	public static function add_page( string $slug, string $title, string $capability ): string|false {
		$hook = add_submenu_page( self::PAGE, $title, $title, $capability, $slug, [ self::class, 'page' ] );
		if ( $hook ) {
			add_action( "load-{$hook}", [ self::class, 'enqueue' ] );
		}
		return $hook;
	}

	public static function enqueue(): void {
		$root       = dirname( __DIR__ ) . '/barrio-suite.php';
		$asset_file = dirname( __DIR__ ) . '/build/barrio-admin.asset.php';
		if ( ! is_file( $asset_file ) ) {
			return;
		}
		/** @var array{dependencies: list<non-empty-string>, version: string} $asset */
		$asset = require $asset_file;
		wp_enqueue_script( 'barrio-admin', plugins_url( 'build/barrio-admin.js', $root ), $asset['dependencies'], $asset['version'], true );
		// Un'etichetta con <!--<script non deve lasciare aperto il tag: JSON_HEX_TAG.
		wp_add_inline_script( 'barrio-admin', 'window.barrioAdmin = ' . wp_json_encode( self::data(), JSON_HEX_TAG ) . ';', 'before' );
		wp_set_script_translations( 'barrio-admin', 'barrio-suite', dirname( __DIR__ ) . '/languages' );
		self::style();
		// La messa online sceglie le immagini (il logo delle email…); i moduli caricano la libreria sul loro hook.
		if ( isset( $_GET['launch'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo quale pagina caricare.
			wp_enqueue_media();
		}
	}

	// Gli stili delle pagine Barrio, anche per una modale fuori da queste (Riordina nella lista di un tipo).
	public static function style(): void {
		$asset_file = dirname( __DIR__ ) . '/build/barrio-admin.asset.php';
		if ( is_file( $asset_file ) ) {
			/** @var array{version: string} $asset */
			$asset = require $asset_file;
			wp_enqueue_style( 'barrio-admin', plugins_url( 'build/barrio-admin.css', dirname( __DIR__ ) . '/barrio-suite.php' ), [ 'wp-components' ], $asset['version'] );
			wp_style_add_data( 'barrio-admin', 'rtl', 'replace' );
		}
	}

	// L'intestazione, compreso il titolo, la mostra React. wp-header-end tiene gli avvisi di
	// WordPress sopra la pagina.
	public static function page(): void {
		echo '<div class="wrap"><hr class="wp-header-end">';
		if ( ! is_file( dirname( __DIR__ ) . '/build/barrio-admin.js' ) ) {
			// Solo in sviluppo: il pacchetto del plugin contiene la build.
			echo '<div class="notice notice-error"><p>' . esc_html__( 'This page has not been built: run npm run build.', 'barrio-suite' ) . '</p></div>';
		}
		echo '<div id="barrio-admin"></div></div>';
	}

	/** @return array<string, mixed> */
	private static function data(): array {
		return apply_filters(
			'barrio_admin_data',
			[
				// La prima è la principale; le altre si scelgono nella barra delle pagine per tradurre i testi.
				'languages'        => I18n::languages(),
				// Un oggetto anche se vuoto: [] in JSON sarebbe una lista.
				'flags'            => (object) I18n::flags(),
				'canManageOptions' => current_user_can( 'manage_options' ),
				'contentTypes'     => self::content_types(),
				'version'          => BARRIO_SUITE_VERSION,
				// Per i download (file ed export CSV), che sono link e non passano da apiFetch.
				'rest'             => [
					'url'   => rest_url( 'barrio/v1/' ),
					'nonce' => wp_create_nonce( 'wp_rest' ),
				],
			]
		);
	}
}
