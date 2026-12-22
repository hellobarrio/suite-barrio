<?php

namespace BarrioSuite\Chatbot;

use BarrioSuite\Admin;
use BarrioSuite\Ai;
use BarrioSuite\AiUsage;
use BarrioSuite\I18n;
use BarrioSuite\Modules;
use BarrioSuite\Roles;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Chatbot: risponde ai visitatori solo con ciò che il sito gli ha dato (i suoi contenuti, i documenti caricati e i testi
 * scritti a mano), con l'AI del core. Se la risposta non è lì, lo dice e dà il contatto dell'assistenza.
 *
 * @phpstan-type Texts array{name: string, welcome: string, unknown: string, unavailable: string, notice: string, link_label: string, link_url: string}
 * @phpstan-type Settings array{enabled: bool, floating: bool, model: string, post_types: array<string, bool>, linked: bool, acf: bool, hours: bool, company: bool, rules: string, new_tab: bool, visitor_messages: int, save_conversations: bool, retention_days: int, texts: array<string, Texts>}
 */
final class Module {

	// Chi apre la pagina del modulo e legge le conversazioni salvate (Impostazioni → Ruoli). Dalla migrazione 0002.
	public const CAP = 'barrio_manage_chatbot';

	// In autoload: ogni pagina la legge per il pulsante.
	private const OPTION = 'barrio_chatbot';

	// Costi, comportamento e privacy: solo per chi ha manage_options, come le impostazioni degli altri moduli. Con la
	// sola CAP non si leggono né si cambiano. I limiti del mese sono in Barrio → AI → Impostazioni (AiUsage).
	private const ADMIN = [ 'model', 'rules', 'visitor_messages', 'save_conversations', 'retention_days' ];

	private const DEFAULTS = [
		'enabled'            => false,
		'floating'           => true,
		// Vuoto: il modello di Barrio → AI → Impostazioni.
		'model'              => '',
		// Un tipo assente è spento: gli altri possono essere riservati, come in llms.txt.
		'post_types'         => [
			'page' => true,
			'post' => true,
		],
		// I documenti della Libreria media linkati nei contenuti che sono fonti.
		'linked'             => true,
		// I campi di ACF dei contenuti, con l'estensione ACF: anche quelli che il tema non mostra.
		'acf'                => false,
		'hours'              => true,
		'company'            => true,
		'rules'              => '',
		'new_tab'            => false,
		// Al giorno per visitatore; 0: nessun limite.
		'visitor_messages'   => 20,
		'save_conversations' => false,
		// Dall'ultimo messaggio; 0: finché non si eliminano.
		'retention_days'     => 90,
		// {lingua: Texts}. Un testo vuoto vale quello della lingua principale, poi quello standard.
		'texts'              => [],
	];

	public static function boot(): void {
		add_action( 'save_post', [ Knowledge::class, 'saved' ], 10, 2 );
		add_action( 'deleted_post', [ SourceRepository::class, 'delete_post' ] );
		add_filter( 'update_attached_file', [ Documents::class, 'attached' ], 10, 2 );
		add_filter( 'wp_update_attachment_metadata', [ Documents::class, 'attached' ], 10, 2 );
		// I tipi di contenuto, il primo salvataggio, il modello degli embedding: WP-Cron ricontrolla tutto.
		add_action( 'update_option_' . self::OPTION, [ Knowledge::class, 'schedule' ], 10, 0 );
		add_action( 'update_option_' . self::OPTION, [ self::class, 'updated' ], 10, 2 );
		add_action( 'update_option_' . Ai::OPTION, [ Knowledge::class, 'schedule' ], 10, 0 );
		add_action( Knowledge::CRON, [ Knowledge::class, 'cron' ], 10, 0 );
		add_action( 'rest_api_init', [ Knowledge::class, 'register' ] );
		add_action( 'rest_api_init', [ Answer::class, 'register' ] );
		add_action( 'rest_api_init', [ Conversations::class, 'register' ] );
		add_action( 'rest_api_init', [ self::class, 'register' ] );
		add_action( 'init', [ Widget::class, 'register' ] );
		add_action( 'wp_enqueue_scripts', [ Widget::class, 'enqueue' ] );
		add_action( 'wp_footer', [ Widget::class, 'footer' ] );
		add_action( 'admin_menu', [ self::class, 'menu' ] );
		add_filter( 'barrio_admin_data', [ self::class, 'admin_data' ] );
		add_action( 'init', [ Usage::class, 'schedule' ] );
		// Un documento collegato sovrascritto via FTP, o da un plugin che non chiama quei due filtri.
		add_action( Usage::CRON, [ Documents::class, 'compare' ], 10, 0 );
		add_action( Usage::CRON, [ SourceRepository::class, 'retry' ] );
		// Un giro fermato da un errore di Google riparte da solo, il giorno dopo.
		add_action( Usage::CRON, [ Knowledge::class, 'schedule' ], 10, 0 );
		// Le estensioni del modulo (ACF) si collegano qui, come a barrio_company_loaded.
		add_action( 'init', static fn() => do_action( 'barrio_chatbot_loaded' ), 5 );
	}

	public static function deactivate(): void {
		// Anche con gli argomenti di Knowledge::AGAIN.
		wp_unschedule_hook( Knowledge::CRON );
		wp_clear_scheduled_hook( Usage::CRON );
	}

	// Tabelle e opzione le elimina il core (src/Uninstall.php). Senza accesso diretto ai file (FTP) i documenti ancora da
	// estrarre restano in uploads.
	public static function uninstall(): void {
		Roles::remove( [ self::CAP ] );
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( WP_Filesystem() ) {
			$GLOBALS['wp_filesystem']->delete( Documents::dir(), true );
			$GLOBALS['wp_filesystem']->rmdir( dirname( Documents::dir() ) );
		}
	}

	public static function can(): bool {
		return current_user_can( self::CAP );
	}

	public static function menu(): void {
		Admin::ai_tab( self::CAP );
	}

	/**
	 * In window.barrioAdmin.chatbot, per la card AI della Bacheca, a chi gestisce il chatbot: lo stato (on, off, setup
	 * senza l'AI, full fermo per un limite del mese) e le domande senza risposta del mese. Senza, il JavaScript sa che il
	 * modulo è spento.
	 *
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	public static function admin_data( array $data ): array {
		if ( ! self::can() ) {
			return $data;
		}
		$settings = self::settings();
		return $data + [
			'chatbot' => [
				'status'     => match ( true ) {
					! $settings['enabled'] => 'off',
					! Ai::is_ready() => 'setup',
					AiUsage::full( 'chatbot' ) => 'full',
					default => 'on',
				},
				'unanswered' => Usage::unanswered(),
			],
		];
	}

	public static function register(): void {
		register_rest_route(
			'barrio/v1',
			'/chatbot',
			[
				[
					'methods'             => 'GET',
					'callback'            => [ self::class, 'get' ],
					'permission_callback' => [ self::class, 'can' ],
				],
				[
					'methods'             => 'PUT',
					'callback'            => [ self::class, 'put' ],
					'permission_callback' => [ self::class, 'can' ],
					'args'                => self::schema()['properties'],
				],
			]
		);
	}

	/**
	 * Le impostazioni e ciò che la pagina mostra con loro: se sono già state salvate, se l'AI è pronta, se Orari e Dati
	 * aziendali sono accesi, il file più grande e, per gli amministratori, il modello del sito.
	 */
	public static function get(): WP_REST_Response {
		$settings = self::settings();
		$admin    = current_user_can( 'manage_options' );
		return new WP_REST_Response(
			[
				'settings'   => $admin ? $settings : array_diff_key( $settings, array_flip( self::ADMIN ) ),
				'configured' => self::configured(),
				'ai'         => Ai::is_ready(),
				'hours'      => Modules::is_enabled( 'hours' ),
				'company'    => Modules::is_enabled( 'company' ),
				'upload'     => Documents::max(),
			] + ( $admin ? [ 'model' => basename( Ai::settings()['model'] ) ] : [] )
		);
	}

	// Un'impostazione assente resta com'è, e così una di ADMIN rimandata com'è. I testi arrivano al widget e al modello:
	// senza tag.
	public static function put( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$before  = self::settings();
		$changed = array_filter( self::ADMIN, static fn( string $key ): bool => $request->has_param( $key ) && $request[ $key ] !== $before[ $key ] );
		if ( $changed && ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'rest_forbidden', __( 'Only administrators can change the model, the rules, the limits and the conversations.', 'barrio-suite' ), [ 'status' => 403 ] );
		}
		$settings          = array_replace( $before, array_intersect_key( $request->get_params(), self::DEFAULTS ) );
		$settings['rules'] = Knowledge::plain( $settings['rules'] );
		// L'indirizzo come quelli di popup e banner.
		$settings['texts'] = array_map( static fn( array $texts ): array => array_replace( array_map( [ Knowledge::class, 'line' ], $texts ), [ 'link_url' => esc_url_raw( $texts['link_url'] ) ] ), $settings['texts'] );
		update_option( self::OPTION, $settings, true );
		return self::get();
	}

	// Riaccesi i documenti collegati, o accesi e spenti i campi di ACF, i contenuti già indicizzati si confrontano di
	// nuovo: senza, i link e i campi cambierebbero solo modificandoli.
	public static function updated( mixed $before, mixed $after ): void {
		$before = (array) $before + self::DEFAULTS;
		$after  = (array) $after + self::DEFAULTS;
		if ( ( ! $before['linked'] && $after['linked'] ) || $before['acf'] !== $after['acf'] ) {
			update_option( SourceRepository::RELINK, gmdate( 'Y-m-d H:i:s' ), false );
		}
	}

	// Dal primo salvataggio delle impostazioni: prima i contenuti del sito non diventano fonti, e niente va a Google.
	public static function configured(): bool {
		return [] !== get_option( self::OPTION, [] );
	}

	/** @return Settings */
	public static function settings(): array {
		/** @var Settings */
		return array_intersect_key( (array) get_option( self::OPTION, [] ), self::DEFAULTS ) + self::DEFAULTS;
	}

	/**
	 * I testi nella lingua $lang: uno vuoto vale quello della lingua principale, poi quello standard.
	 *
	 * @return Texts
	 */
	public static function texts( string $lang ): array {
		$saved = self::settings()['texts'];
		$texts = [
			'name'        => __( 'Assistant', 'barrio-suite' ),
			'welcome'     => __( 'Hi! How can I help you?', 'barrio-suite' ),
			'unknown'     => __( "I don't have this information.", 'barrio-suite' ),
			'unavailable' => __( 'The service is temporarily unavailable: try again later or contact us.', 'barrio-suite' ),
			'notice'      => __( 'Do not write personal data.', 'barrio-suite' ),
			'link_label'  => __( 'Contact us', 'barrio-suite' ),
			'link_url'    => '',
		];
		foreach ( $texts as $key => $text ) {
			$texts[ $key ] = ( $saved[ $lang ][ $key ] ?? '' ) ?: ( $saved[ I18n::languages()[0] ][ $key ] ?? '' ) ?: $text;
		}
		return $texts;
	}

	/** @return array<string, mixed> Una chiave assente resta com'è. */
	public static function schema(): array {
		$switch = [ 'type' => 'boolean' ];
		$count  = [
			'type'    => 'integer',
			'minimum' => 0,
		];
		$text   = static fn( int $max ): array => [
			'type'      => 'string',
			'maxLength' => $max,
		];
		$texts  = [
			'name'        => $text( 100 ),
			'welcome'     => $text( 500 ),
			'unknown'     => $text( 500 ),
			'unavailable' => $text( 500 ),
			'notice'      => $text( 500 ),
			'link_label'  => $text( 255 ),
			// Anche un'email o un telefono.
			'link_url'    => [
				'type'      => 'string',
				'maxLength' => 2048,
				'pattern'   => '^((/|https?://|mailto:|tel:)\S*)?$',
			],
		];
		return [
			'type'                 => 'object',
			'properties'           => [
				'enabled'            => $switch,
				'floating'           => $switch,
				'model'              => [
					'type'    => 'string',
					'pattern' => '(' . Ai::MODEL . ')|^$',
				],
				'post_types'         => [
					'type'                 => 'object',
					'patternProperties'    => [ '^[a-z0-9_-]{1,20}$' => $switch ],
					'additionalProperties' => false,
				],
				'linked'             => $switch,
				'acf'                => $switch,
				'hours'              => $switch,
				'company'            => $switch,
				// Va nelle istruzioni di ogni messaggio, e si paga a ogni domanda.
				'rules'              => $text( 2000 ),
				'new_tab'            => $switch,
				'visitor_messages'   => $count,
				'save_conversations' => $switch,
				'retention_days'     => [ 'maximum' => 3650 ] + $count,
				'texts'              => [
					'type'                 => 'object',
					'patternProperties'    => [
						'^[a-z]{2,3}(-[a-z0-9]{2,8})*$' => [
							'type'                 => 'object',
							'properties'           => $texts,
							'required'             => array_keys( $texts ),
							'additionalProperties' => false,
						],
					],
					'additionalProperties' => false,
				],
			],
			'additionalProperties' => false,
		];
	}
}
