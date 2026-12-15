<?php

namespace BarrioSuite\Agents;

use BarrioSuite\Admin;
use BarrioSuite\Ai;
use BarrioSuite\Roles;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Agenti AI: un client MCP, come Claude Code, o la chat della pagina con Gemini legge e modifica il sito con le abilità
 * di WordPress e i permessi di chi lo usa. Gli strumenti sono a gruppi, ognuno con i suoi interruttori, una serie per
 * canale (Channel), tutti spenti finché non si accendono, tranne quello delle ricerche della chat (WEB).
 */
final class Module {

	// Chi apre la pagina del modulo (Permessi). Dalla migrazione 0002.
	public const CAP = 'barrio_manage_agents';

	// Chi usa la chat. Dalla migrazione 0002.
	public const CHAT_CAP = 'barrio_use_chat';

	private const CAPS = [ self::CAP, self::CHAT_CAP ];

	// I canali con i loro interruttori: WhatsApp ha quelli della chat (Channel::switches()).
	private const CHANNELS = [ Channel::Mcp, Channel::Chat ];

	// Non in autoload: la leggono solo l'admin, il server MCP e la chat. Per canale, per gruppo, gli interruttori.
	private const OPTION = 'barrio_agents';

	// publish: pubblicare e modificare ciò che è già pubblicato, oltre a write.
	private const GROUPS = [
		'content'    => [ 'read', 'write', 'publish' ],
		'media'      => [ 'read', 'write' ],
		'menus'      => [ 'read', 'write' ],
		'appearance' => [ 'read', 'write' ],
		'code'       => [ 'read', 'write' ],
		'seo'        => [ 'read', 'write' ],
		'forms'      => [ 'read', 'write' ],
		'popups'     => [ 'read', 'write' ],
		'banners'    => [ 'read', 'write' ],
		'hours'      => [ 'read', 'write' ],
		'company'    => [ 'read', 'write' ],
		'analytics'  => [ 'read' ],
		'site'       => [ 'read' ],
	];

	// Della sola chat, acceso finché non si spegne: Cerca sul web e Cerca foto libere, funzioni della chat (Chat::own()).
	private const WEB = [ 'web' => [ 'search' ] ];

	/**
	 * I gruppi e i loro interruttori, con dopo quelli delle estensioni, che non cambiano quelli del modulo.
	 *
	 * @return array<string, list<string>>
	 */
	public static function groups(): array {
		return self::GROUPS + array_map( static fn( array $group ): array => $group['switches'], self::extension_groups() );
	}

	/** @return array<string, array{label: string, switches: list<string>, help?: array<string, string>}> */
	private static function extension_groups(): array {
		return (array) apply_filters( 'barrio_agents_groups', [] );
	}

	public static function boot(): void {
		add_action( 'wp_abilities_api_categories_init', [ Abilities::class, 'register_category' ] );
		add_action( 'wp_abilities_api_init', [ Abilities::class, 'register' ] );
		add_action( 'init', [ Log::class, 'schedule' ] );
		add_action( Log::CRON, [ Log::class, 'purge' ] );
		add_action( Log::CRON, [ Conversations::class, 'purge' ] );
		add_action( Log::CRON, [ Library::class, 'purge' ] );
		add_action( Embeddings::CRON, [ Embeddings::class, 'cron' ] );
		add_action( 'update_option_' . Ai::OPTION, [ Embeddings::class, 'changed' ] );
		add_action(
			'deleted_user',
			static function ( int $user ): void {
				Conversations::forget_user( $user );
			}
		);
		add_filter( 'wp_privacy_personal_data_exporters', [ Conversations::class, 'exporters' ] );
		add_filter( 'wp_privacy_personal_data_erasers', [ Conversations::class, 'erasers' ] );
		add_action( 'rest_api_init', [ self::class, 'register' ] );
		add_action( 'admin_menu', [ self::class, 'menu' ] );
		add_filter( 'barrio_admin_data', [ self::class, 'admin_data' ] );
		// Il server MCP (barrio-suite-mcp) si collega qui, come a barrio_forms_loaded.
		add_action( 'init', static fn() => do_action( 'barrio_agents_loaded' ), 5 );
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( Log::CRON );
		wp_clear_scheduled_hook( Embeddings::CRON );
	}

	// Tabella e opzione le elimina il core (src/Uninstall.php).
	public static function uninstall(): void {
		Roles::remove( self::CAPS );
		Library::uninstall();
	}

	public static function can(): bool {
		return current_user_can( self::CAP );
	}

	// Si apre anche con la sola chat, che allora è la sola scheda (Agents.js).
	public static function menu(): void {
		Admin::add_page( 'barrio-agents', __( 'AI agents', 'barrio-suite' ), current_user_can( self::CAP ) ? self::CAP : self::CHAT_CAP );
	}

	/**
	 * In window.barrioAdmin.agents, per la pagina e la card della Bacheca: i gruppi accesi per almeno un canale su
	 * quelli dei moduli accesi, l'ultima chiamata, se l'utente gestisce gli agenti e, se usa la chat, se l'AI è pronta e
	 * quanto pesano al più i file che allega (0: non può allegarne).
	 * Senza, il JavaScript sa che il modulo è spento.
	 *
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	public static function admin_data( array $data ): array {
		$chat = current_user_can( self::CHAT_CAP );
		if ( ! self::can() && ! $chat ) {
			return $data;
		}
		$groups   = array_keys( Abilities::tools() );
		$settings = self::settings();
		$on       = array_filter( $groups, static fn( string $group ): bool => (bool) array_filter( $settings, static fn( array $channel ): bool => in_array( true, $channel[ $group ], true ) ) );
		$last     = Log::last();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo quale pagina si carica.
		$here = 'barrio-agents' === sanitize_key( wp_unslash( $_GET['page'] ?? '' ) );
		return $data + [
			'agents' => [
				'on'     => count( $on ),
				'groups' => count( $groups ),
				'last'   => $last ? Log::date( $last ) : '',
				'manage' => self::can(),
				'chat'   => $chat ? [
					'ai'     => Ai::is_ready(),
					'files'  => Chat::attachable() ? wp_max_upload_size() : 0,
					// Solo nella pagina della chat: chiederlo alle rotte costa a ogni pagina Barrio.
					'groups' => $here ? Chat::groups() : [],
				] : null,
			],
		];
	}

	public static function register(): void {
		Theme::register();
		ThemeFiles::register();
		register_rest_route(
			'barrio/v1',
			'/agents',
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
					'args'                => [
						'settings' => self::schema(),
						'roles'    => Roles::schema( self::CAPS ),
					],
				],
			]
		);
		register_rest_route(
			'barrio/v1',
			'/agents/log',
			[
				'methods'             => 'GET',
				'callback'            => [ Log::class, 'list' ],
				'permission_callback' => [ self::class, 'can' ],
				'args'                => [
					'search'  => [
						'type'    => 'string',
						'default' => '',
					],
					'user'    => [
						'type'    => 'integer',
						'minimum' => 1,
					],
					'ability' => [ 'type' => 'string' ],
					'channel' => [
						'type' => 'string',
						'enum' => array_column( Channel::cases(), 'value' ),
					],
					'status'  => [
						'type' => 'string',
						'enum' => array_column( LogStatus::cases(), 'value' ),
					],
					'sort'    => [
						'type'    => 'string',
						'enum'    => array_keys( Log::SORT ),
						'default' => 'created_at',
					],
					'order'   => [
						'type'    => 'string',
						'enum'    => [ 'asc', 'desc' ],
						'default' => 'desc',
					],
					'page'    => [
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					],
				],
			]
		);
		register_rest_route(
			'barrio/v1',
			'/agents/chats',
			[
				[
					'methods'             => 'GET',
					'callback'            => [ Conversations::class, 'list' ],
					'permission_callback' => static fn(): bool => current_user_can( self::CHAT_CAP ),
				],
				[
					'methods'             => 'POST',
					'callback'            => [ Chat::class, 'step' ],
					'permission_callback' => static fn(): bool => current_user_can( self::CHAT_CAP ),
					'args'                => Chat::args( true ),
				],
			]
		);
		register_rest_route(
			'barrio/v1',
			'/agents/chats/(?P<id>\d+)',
			[
				[
					'methods'             => 'GET',
					'callback'            => [ Chat::class, 'open' ],
					'permission_callback' => static fn(): bool => current_user_can( self::CHAT_CAP ),
				],
				[
					'methods'             => 'POST',
					'callback'            => [ Chat::class, 'step' ],
					'permission_callback' => static fn(): bool => current_user_can( self::CHAT_CAP ),
					'args'                => Chat::args(),
				],
				[
					'methods'             => 'DELETE',
					'callback'            => [ Conversations::class, 'delete' ],
					'permission_callback' => static fn(): bool => current_user_can( self::CHAT_CAP ),
				],
			]
		);
		// Annulla di una sostituzione o di un'eliminazione di un media: il nome della copia è solo nel registro.
		register_rest_route(
			'barrio/v1',
			'/agents/copies/(?P<copy>[0-9a-f]{32})',
			[
				'methods'             => 'POST',
				'callback'            => [ Library::class, 'restore' ],
				'permission_callback' => [ Library::class, 'can_restore' ],
			]
		);
		// Chi gestisce gli agenti, dal registro, o chi ha fatto la modifica, anche dalla chat.
		register_rest_route(
			'barrio/v1',
			'/agents/log/(?P<id>\d+)/undo',
			[
				'methods'             => 'POST',
				'callback'            => [ Log::class, 'undo' ],
				'permission_callback' => static fn( WP_REST_Request $request ): bool => self::can() || Log::author( (int) $request['id'] ) === get_current_user_id(),
			]
		);
	}

	/**
	 * Gli interruttori, gli strumenti di ogni gruppo dei moduli accesi, il nome dei gruppi delle estensioni e cosa
	 * permettono i loro interruttori (quelli del modulo li ha il JavaScript), se i file del tema si possono modificare
	 * (senza, il gruppo Codice non c'è) e, per il collegamento, se WordPress ha le application password. Agli
	 * amministratori anche i Permessi.
	 */
	public static function get(): WP_REST_Response {
		$data = [
			'settings'  => self::settings(),
			// WEB ha le funzioni della chat, non degli strumenti.
			'tools'     => Abilities::tools() + [ 'web' => [ 'search' => [] ] ],
			'labels'    => array_map( static fn( array $group ): string => $group['label'], self::extension_groups() ),
			'help'      => array_map( static fn( array $group ): array => $group['help'] ?? [], self::extension_groups() ),
			'files'     => ThemeFiles::editable(),
			'passwords' => wp_is_application_passwords_available(),
		];
		if ( current_user_can( 'manage_options' ) ) {
			$data += Roles::get( self::CAPS );
		}
		return new WP_REST_Response( $data );
	}

	public static function put( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( $request->has_param( 'roles' ) && ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'rest_forbidden', __( 'Only administrators can change the permissions.', 'barrio-suite' ), [ 'status' => 403 ] );
		}
		if ( is_array( $request['settings'] ) ) {
			update_option( self::OPTION, $request['settings'], false );
		}
		if ( is_array( $request['roles'] ) ) {
			Roles::save( self::CAPS, $request['roles'] );
		}
		return self::get();
	}

	/** @return array<string, mixed> */
	public static function schema(): array {
		$schema = [];
		foreach ( self::CHANNELS as $channel ) {
			$schema[ $channel->value ] = [
				'type'                 => 'object',
				'properties'           => array_map(
					static fn( array $switches ): array => [
						'type'                 => 'object',
						'properties'           => array_fill_keys( $switches, [ 'type' => 'boolean' ] ),
						'additionalProperties' => false,
					],
					self::switches( $channel )
				),
				'additionalProperties' => false,
			];
		}
		return [
			'type'                 => 'object',
			'properties'           => $schema,
			'additionalProperties' => false,
		];
	}

	/**
	 * Gli interruttori, spenti se non salvati, tranne WEB: acceso anche nei siti che li hanno salvati prima che ci fosse.
	 *
	 * @return array<value-of<Channel>, array<string, array<string, bool>>>
	 */
	public static function settings(): array {
		$saved    = (array) get_option( self::OPTION, [] );
		$settings = [];
		foreach ( self::CHANNELS as $channel ) {
			foreach ( self::switches( $channel ) as $group => $switches ) {
				foreach ( $switches as $switch ) {
					$settings[ $channel->value ][ $group ][ $switch ] = (bool) ( $saved[ $channel->value ][ $group ][ $switch ] ?? isset( self::WEB[ $group ] ) );
				}
			}
		}
		return $settings;
	}

	/** @return array<string, list<string>> I gruppi e i loro interruttori in un canale: la chat ha anche WEB. */
	private static function switches( Channel $channel ): array {
		return Channel::Chat === $channel ? self::groups() + self::WEB : self::groups();
	}
}
