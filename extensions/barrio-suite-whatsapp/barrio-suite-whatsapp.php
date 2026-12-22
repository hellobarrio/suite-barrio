<?php
/**
 * Plugin Name:       Barrio Suite WhatsApp
 * Description:       Write to the chat of the Barrio Suite AI agents from WhatsApp, with the permissions of the linked user, through a Barrio WhatsApp Router.
 * Version:           1.0.0
 * Requires at least: 6.9
 * Requires PHP:      8.2
 * Author:            Hellobarrio
 * License:           GPL-2.0-or-later
 * Update URI:        https://github.com/hellobarrio/suite-barrio
 * Text Domain:       barrio-suite-whatsapp
 * Domain Path:       /languages
 * Requires Plugins:  barrio-suite
 */

// La chat degli Agenti AI da WhatsApp. Il sito non parla mai con Meta: riceve dall'instradatore (il plugin Barrio
// WhatsApp Router) richieste firmate per un utente collegato e chiama le rotte della chat e di Annulla come lui, con
// i suoi permessi e gli interruttori della chat.

use BarrioSuite\Agents\Channel;
use BarrioSuite\Agents\Chat;
use BarrioSuite\Agents\Conversations;
use BarrioSuite\Agents\Log;
use BarrioSuite\Agents\Module;
use BarrioSuite\Crypto;
use BarrioSuite\Outbound;

defined( 'ABSPATH' ) || exit;

// Con un Barrio Suite più vecchio di così l'estensione non si collega. Si guarda agli agganci e non quando si carica il
// file: Barrio Suite si carica dopo (ordine alfabetico).
const BARRIO_WHATSAPP_CORE = '1.0.0';

function barrio_whatsapp_core(): bool {
	if ( defined( 'BARRIO_SUITE_VERSION' ) && version_compare( BARRIO_SUITE_VERSION, BARRIO_WHATSAPP_CORE, '>=' ) ) {
		return true;
	}
	add_action( 'admin_notices', 'barrio_whatsapp_core_notice' );
	return false;
}

function barrio_whatsapp_core_notice(): void {
	if ( current_user_can( 'manage_options' ) ) {
		/* translators: 1: name of the extension, 2: version number. */
		wp_admin_notice( esc_html( sprintf( __( '%1$s does nothing until Barrio Suite is updated: it needs version %2$s or later.', 'barrio-suite-whatsapp' ), 'Barrio Suite WhatsApp', BARRIO_WHATSAPP_CORE ) ), [ 'type' => 'error' ] );
	}
}

load_plugin_textdomain( 'barrio-suite-whatsapp', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );

// Impostazioni → Privacy: il testo suggerito per l'informativa del sito.
add_action(
	'admin_init',
	static fn() => wp_add_privacy_policy_content(
		'Barrio Suite WhatsApp',
		'<p>' . esc_html(
			sprintf(
				/* translators: %s: address of the privacy policy of WhatsApp. */
				__( 'Users of this site who link their WhatsApp number to write to its AI agents send their number, their name and their messages to the Barrio WhatsApp Router of Hellobarrio, which passes them through Meta (WhatsApp Business Platform). Privacy policy of WhatsApp: %s', 'barrio-suite-whatsapp' ),
				'https://www.whatsapp.com/legal/privacy-policy'
			)
		) . '</p>'
	)
);

// Non in autoload: l'indirizzo delle rotte dell'instradatore, l'id e il segreto del sito (cifrato), il numero da
// mostrare.
const BARRIO_WHATSAPP_OPTION = 'barrio_whatsapp';

// I meta dell'utente per sito (in un multisite i meta degli utenti sono della rete): il numero collegato, quello in
// attesa del tocco su Collega con la sua scadenza, la conversazione in corso.
const BARRIO_WHATSAPP_META = [ 'barrio_whatsapp_phone', 'barrio_whatsapp_pending', 'barrio_whatsapp_chat' ];

// L'attesa di Conferma per l'instradatore è conversazione × WAITS + turni: i turni da soli si ripetono in un'altra
// conversazione (dopo 24 ore o /nuova), e un pulsante vecchio confermerebbe le funzioni di quella di adesso.
const BARRIO_WHATSAPP_WAITS = 100000;

add_action(
	'barrio_agents_loaded',
	static function (): void {
		if ( ! barrio_whatsapp_core() ) {
			return;
		}
		add_action( 'rest_api_init', 'barrio_whatsapp_routes' );
		add_action( 'delete_user', 'barrio_whatsapp_user_gone' );
		add_action( 'remove_user_from_blog', 'barrio_whatsapp_user_gone' );
		add_filter( 'wp_privacy_personal_data_exporters', 'barrio_whatsapp_exporters' );
		add_filter( 'wp_privacy_personal_data_erasers', 'barrio_whatsapp_erasers' );
		// Per la pagina degli Agenti AI: se il sito ha la chiave, così la Chat mostra la card WhatsApp.
		add_filter(
			'barrio_admin_data',
			static fn( array $data ): array => $data + ( current_user_can( Module::CAP ) || current_user_can( Module::CHAT_CAP ) ? [ 'whatsapp' => [ 'connected' => null !== barrio_whatsapp_settings() ] ] : [] )
		);
	}
);

function barrio_whatsapp_routes(): void {
	$chat   = static fn(): bool => current_user_can( Module::CHAT_CAP );
	$manage = static fn(): bool => current_user_can( Module::CAP );
	register_rest_route(
		'barrio/v1',
		'/whatsapp',
		[
			'methods'             => 'POST',
			'callback'            => 'barrio_whatsapp_event',
			'permission_callback' => 'barrio_whatsapp_verify',
		]
	);
	// Il numero del sito: chi usa la chat collega il suo se il sito non ne ha, e scollega anche quello di un altro.
	register_rest_route(
		'barrio/v1',
		'/whatsapp/link',
		[
			[
				'methods'             => 'GET',
				'callback'            => static fn(): WP_REST_Response => barrio_whatsapp_status( get_current_user_id() ),
				'permission_callback' => $chat,
			],
			[
				'methods'             => 'POST',
				'callback'            => 'barrio_whatsapp_link',
				'permission_callback' => $chat,
				'args'                => [
					'phone' => [
						'type'     => 'string',
						'required' => true,
					],
				],
			],
			[
				'methods'             => 'DELETE',
				'callback'            => 'barrio_whatsapp_unlink',
				'permission_callback' => $chat,
			],
		]
	);
	register_rest_route(
		'barrio/v1',
		'/whatsapp/settings',
		[
			[
				'methods'             => 'GET',
				'callback'            => 'barrio_whatsapp_admin',
				'permission_callback' => $manage,
			],
			[
				'methods'             => 'PUT',
				'callback'            => static function ( WP_REST_Request $request ): WP_REST_Response|WP_Error {
					$connected = barrio_whatsapp_connect( (string) $request['key'] );
					return is_wp_error( $connected ) ? $connected : barrio_whatsapp_admin();
				},
				'permission_callback' => $manage,
				'args'                => [
					'key' => [
						'type'     => 'string',
						'required' => true,
					],
				],
			],
			[
				'methods'             => 'DELETE',
				'callback'            => static function (): WP_REST_Response {
					barrio_whatsapp_disconnect();
					return barrio_whatsapp_admin();
				},
				'permission_callback' => $manage,
			],
		]
	);
}

/** @return array{router: string, site: int, secret: string, number: string}|null */
function barrio_whatsapp_settings(): ?array {
	$settings = get_option( BARRIO_WHATSAPP_OPTION );
	if ( ! is_array( $settings ) ) {
		return null;
	}
	// Con i salt di WordPress cambiati non si legge più: la chiave va incollata di nuovo.
	$settings['secret'] = Crypto::decrypt( (string) ( $settings['secret'] ?? '' ) );
	return true === rest_validate_value_from_schema( $settings, barrio_whatsapp_key_schema() ) ? [
		'router' => (string) $settings['router'],
		'site'   => (int) $settings['site'],
		'secret' => (string) $settings['secret'],
		'number' => (string) ( $settings['number'] ?? '' ),
	] : null;
}

/** @return array<string, mixed> */
function barrio_whatsapp_key_schema(): array {
	return [
		'type'       => 'object',
		'properties' => [
			'router' => [
				'type'    => 'string',
				'format'  => 'uri',
				'pattern' => '^https://',
			],
			'site'   => [
				'type'    => 'integer',
				'minimum' => 1,
			],
			'secret' => [
				'type'    => 'string',
				'pattern' => '^[0-9a-f]{64}$',
			],
		],
		'required'   => [ 'router', 'site', 'secret' ],
	];
}

// La chiave di collegamento creata nell'instradatore: il JSON di indirizzo, id e segreto in base64url.
function barrio_whatsapp_connect( string $key ): true|WP_Error {
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- la chiave dell'instradatore.
	$settings = json_decode( (string) base64_decode( strtr( trim( $key ), '-_', '+/' ), true ), true );
	if ( ! is_array( $settings ) || true !== rest_validate_value_from_schema( $settings, barrio_whatsapp_key_schema() ) ) {
		return new WP_Error( 'barrio_whatsapp_key', __( 'This is not a key of a WhatsApp router: copy it again, whole.', 'barrio-suite-whatsapp' ), [ 'status' => 400 ] );
	}
	update_option(
		BARRIO_WHATSAPP_OPTION,
		[
			'router' => (string) $settings['router'],
			'site'   => (int) $settings['site'],
			'secret' => Crypto::encrypt( (string) $settings['secret'] ),
		],
		false
	);
	return true;
}

function barrio_whatsapp_hash( string $secret, string $method, string $route, string $time, string $nonce, string $body ): string {
	return hash_hmac( 'sha256', implode( "\n", [ strtoupper( $method ), $route, $time, $nonce, $body ] ), $secret );
}

// Il JSON firmato: il corpo, o con dei file il campo json.
function barrio_whatsapp_json( WP_REST_Request $request ): string {
	return 'multipart/form-data' === ( $request->get_content_type()['value'] ?? '' )
		? (string) ( $request->get_body_params()['json'] ?? '' )
		: $request->get_body();
}

/**
 * Una richiesta dell'instradatore: in https, per questo sito, firmata da meno di 5 minuti, con un nonce mai visto e
 * con i file di cui il JSON firmato dà l'SHA-256.
 */
function barrio_whatsapp_verify( WP_REST_Request $request ): true|WP_Error {
	// Oltre post_max_size PHP scarta campi e file, oltre upload_max_filesize il file: la firma non tornerebbe mai, e
	// chi scrive deve sapere che riprovare non serve.
	$files = $request->get_file_params();
	if ( 'multipart/form-data' === ( $request->get_content_type()['value'] ?? '' ) && ( ! $files || in_array( UPLOAD_ERR_INI_SIZE, array_column( $files, 'error' ), true ) ) ) {
		/* translators: %s: the largest size of a file, like 8 MB */
		return new WP_Error( 'barrio_whatsapp_size', sprintf( __( 'This site takes files up to %s: send a smaller one.', 'barrio-suite-whatsapp' ), size_format( wp_max_upload_size() ) ), [ 'status' => 413 ] );
	}
	$settings = barrio_whatsapp_settings();
	$json     = barrio_whatsapp_json( $request );
	$time     = (string) $request->get_header( 'X-Barrio-Time' );
	$nonce    = (string) $request->get_header( 'X-Barrio-Nonce' );
	$seen     = 'barrio_whatsapp_nonce_' . md5( $nonce );
	$error    = match ( true ) {
		null === $settings => __( 'WhatsApp is not set up on this site.', 'barrio-suite-whatsapp' ),
		! is_ssl() => __( 'The request is not in https.', 'barrio-suite-whatsapp' ),
		(string) $settings['site'] !== $request->get_header( 'X-Barrio-Site' ) => __( 'The request is for another site.', 'barrio-suite-whatsapp' ),
		abs( time() - (int) $time ) > 5 * MINUTE_IN_SECONDS => __( 'The request is too old, or a clock is wrong.', 'barrio-suite-whatsapp' ),
		'' === $nonce || ! hash_equals( barrio_whatsapp_hash( $settings['secret'], $request->get_method(), $request->get_route(), $time, $nonce, $json ), (string) $request->get_header( 'X-Barrio-Signature' ) ) => __( 'The signature is wrong.', 'barrio-suite-whatsapp' ),
		false !== get_transient( $seen ) => __( 'The request has already been received.', 'barrio-suite-whatsapp' ),
		! barrio_whatsapp_files( $request, $json ) => __( 'The files do not match the signature.', 'barrio-suite-whatsapp' ),
		default => null,
	};
	if ( $error ) {
		return new WP_Error( 'barrio_whatsapp_signature', $error, [ 'status' => 401 ] );
	}
	// Oltre i 5 minuti l'ora la rifiuta già.
	set_transient( $seen, 1, 10 * MINUTE_IN_SECONDS );
	return true;
}

function barrio_whatsapp_files( WP_REST_Request $request, string $json ): bool {
	$hashes = (array) ( json_decode( $json, true )['files'] ?? [] );
	$files  = $request->get_file_params();
	if ( array_diff_key( $hashes, $files ) || array_diff_key( $files, $hashes ) ) {
		return false;
	}
	foreach ( $files as $key => $file ) {
		if ( ! is_file( $file['tmp_name'] ) || ! hash_equals( (string) $hashes[ $key ], (string) hash_file( 'sha256', $file['tmp_name'] ) ) ) {
			return false;
		}
	}
	return true;
}

/**
 * Un evento dell'instradatore per un utente con quel numero collegato e la chat: un messaggio (testo e file), il
 * passo dopo (continue), Conferma o Annulla di un'attesa (confirm), Annulla di una modifica (undo) o una conversazione
 * nuova (new). Risponde il passo della chat, o il suo errore: niente si ripete. Annulla risponde ciò che ha annullato,
 * o, se perde anche delle modifiche venute dopo, il passo che chiede la Conferma. Prima del collegamento, il tocco su
 * Collega (linked) e la fine di un collegamento o di un'attesa (unlinked).
 */
function barrio_whatsapp_event( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$data  = json_decode( barrio_whatsapp_json( $request ), true );
	$valid = rest_validate_value_from_schema(
		$data,
		[
			'type'       => 'object',
			'properties' => [
				'event'   => [
					'type' => 'string',
					'enum' => [ 'message', 'continue', 'confirm', 'undo', 'new', 'linked', 'unlinked' ],
				],
				'phone'   => [
					'type'    => 'string',
					'pattern' => '^\+[1-9][0-9]{6,14}$',
				],
				'user'    => [
					'type'    => 'integer',
					'minimum' => 1,
				],
				'text'    => [ 'type' => 'string' ],
				'confirm' => [ 'type' => 'boolean' ],
				'wait'    => [
					'type'    => 'integer',
					'minimum' => 1,
				],
				'log'     => [
					'type'    => 'integer',
					'minimum' => 1,
				],
				'files'   => [ 'type' => 'object' ],
			],
			'required'   => [ 'event', 'phone', 'user' ],
		],
		'json'
	);
	if ( is_wp_error( $valid ) ) {
		return new WP_Error( 'barrio_whatsapp_invalid', $valid->get_error_message(), [ 'status' => 400 ] );
	}
	$user = (int) $data['user'];
	if ( 'linked' === $data['event'] ) {
		return barrio_whatsapp_linked( $user, $data['phone'] );
	}
	if ( 'unlinked' === $data['event'] ) {
		barrio_whatsapp_forget( $user, $data['phone'] );
		return new WP_REST_Response( [ 'unlinked' => true ] );
	}
	// Con questo codice l'instradatore toglie il collegamento: chi non usa più la chat lo perde qui.
	$can = user_can( $user, Module::CHAT_CAP );
	if ( ! $can ) {
		barrio_whatsapp_forget( $user );
	}
	if ( ! $can || get_user_option( 'barrio_whatsapp_phone', $user ) !== $data['phone'] ) {
		return new WP_Error( 'barrio_whatsapp_unlinked', __( 'This number is not linked to a user of this site who can use the chat.', 'barrio-suite-whatsapp' ), [ 'status' => 410 ] );
	}
	wp_set_current_user( $user );
	// I testi del sito nella lingua dell'utente, come nella sua pagina: la richiesta dell'instradatore non ne ha una.
	switch_to_user_locale( $user );
	// Una conversazione eliminata o passata con la pulizia dei 90 giorni, o ferma da 24 ore quando arriva un messaggio o
	// un Annulla (non Conferma o il passo dopo, che sono suoi): ne parte una nuova, perché il modello la riceve intera a
	// ogni passo.
	$chat  = (int) get_user_option( 'barrio_whatsapp_chat', $user );
	$found = $chat ? Conversations::find( $chat, Channel::Whatsapp ) : null;
	$chat  = $found && ( ! in_array( $data['event'], [ 'message', 'undo' ], true ) || $found['updated'] > time() - DAY_IN_SECONDS ) ? $chat : 0;
	$path  = $chat ? "/barrio/v1/agents/chats/{$chat}" : '/barrio/v1/agents/chats';
	if ( isset( $data['wait'] ) ) {
		// Di un'altra conversazione: un'attesa che la chat non ha, e che dà come già risposta.
		$data['wait'] = intdiv( $data['wait'], BARRIO_WHATSAPP_WAITS ) === $chat ? $data['wait'] % BARRIO_WHATSAPP_WAITS : PHP_INT_MAX;
	}
	$text = trim( (string) ( $data['text'] ?? '' ) );
	$log  = (int) ( $data['log'] ?? 0 );
	$step = match ( true ) {
		'new' === $data['event'] => null,
		'undo' === $data['event'] && ! $log => new WP_Error( 'barrio_whatsapp_invalid', 'json[log] is required.', [ 'status' => 400 ] ),
		// Dopo la modifica ce ne sono altre allo stesso oggetto, che si perderebbero: prima la Conferma, come nella pagina.
		'undo' === $data['event'] && Log::later( $log ) => barrio_whatsapp_as( static fn(): WP_REST_Response|WP_Error => Chat::ask_undo( $chat, $log ) ),
		'undo' === $data['event'] => barrio_whatsapp_rest( "/barrio/v1/agents/log/{$log}/undo" ),
		// La chat vuole un messaggio anche con i soli file, come una foto senza didascalia.
		'message' === $data['event'] => barrio_whatsapp_rest( $path, [ 'message' => '' === $text && $request->get_file_params() ? __( 'Attached files', 'barrio-suite-whatsapp' ) : $text ], $request->get_file_params() ),
		default => $chat ? barrio_whatsapp_rest( $path, array_intersect_key( $data, array_flip( [ 'confirm', 'wait' ] ) ) ) : Conversations::missing(),
	};
	if ( null === $step ) {
		delete_user_option( $user, 'barrio_whatsapp_chat' );
		return new WP_REST_Response( [] );
	}
	if ( $step instanceof WP_REST_Response && ! $step->is_error() && isset( $step->get_data()['id'] ) && $chat !== (int) $step->get_data()['id'] ) {
		update_user_option( $user, 'barrio_whatsapp_chat', (int) $step->get_data()['id'] );
	}
	if ( $step instanceof WP_REST_Response && isset( $step->get_data()['wait'] ) ) {
		$out         = $step->get_data();
		$out['wait'] = $out['id'] * BARRIO_WHATSAPP_WAITS + $out['wait'];
		$step->set_data( $out );
	}
	return $step;
}

/**
 * @param array<string, mixed> $params
 * @param array<string, mixed> $files
 */
function barrio_whatsapp_rest( string $path, array $params = [], array $files = [] ): WP_REST_Response {
	$request = new WP_REST_Request( 'POST', $path );
	$request->set_body_params( $params );
	$request->set_file_params( $files );
	return barrio_whatsapp_as( static fn(): WP_REST_Response => rest_do_request( $request ) );
}

/**
 * Una chiamata agli Agenti AI con le istruzioni della chat per WhatsApp e il suo canale.
 *
 * @template T
 * @param callable(): T $call
 * @return T
 */
function barrio_whatsapp_as( callable $call ): mixed {
	$channel = static fn(): string => 'whatsapp';
	add_filter( 'barrio_agents_chat_instructions', 'barrio_whatsapp_instructions' );
	add_filter( 'barrio_agents_chat_channel', $channel );
	try {
		return $call();
	} finally {
		remove_filter( 'barrio_agents_chat_instructions', 'barrio_whatsapp_instructions' );
		remove_filter( 'barrio_agents_chat_channel', $channel );
	}
}

function barrio_whatsapp_instructions(): string {
	return 'This chat is WhatsApp: write like a person in a chat, briefly and conversationally, and ask one question at a time. Format the text only as WhatsApp does, with *bold* and _italic_: no headings, tables or other Markdown, and no bulleted lists unless the user asks for a list or it really helps. Under each change you make WhatsApp already shows a line with its link and an Undo button, and after your answer the sources of a web search: do not repeat links or list the sources again. The user can write /nuova for a new conversation, /cambia-sito to write to another site linked to the same number, and /scollega to unlink this number from this site. After 24 hours without messages a new conversation starts by itself: if the user refers to something you cannot see, it was in an earlier one, so look for it with search-chats.';
}

/**
 * Una richiesta firmata all'instradatore, in JSON. La sua risposta, o il suo errore con il suo codice.
 *
 * @param array<string, mixed> $data
 * @return array<string, mixed>|WP_Error
 */
function barrio_whatsapp_send( string $method, string $route, array $data ): array|WP_Error {
	// Una copia di prova firma come la produzione: collegherebbe e scollegherebbe i suoi numeri.
	if ( class_exists( Outbound::class ) && ! Outbound::allowed() ) {
		return new WP_Error( 'barrio_whatsapp_outbound', __( 'This is a test copy of the site: it does not write to the WhatsApp router.', 'barrio-suite-whatsapp' ), [ 'status' => 409 ] );
	}
	$settings = barrio_whatsapp_settings();
	if ( ! $settings ) {
		return new WP_Error( 'barrio_whatsapp_settings', __( 'WhatsApp is not set up on this site.', 'barrio-suite-whatsapp' ), [ 'status' => 400 ] );
	}
	$route = '/' . ltrim( $route, '/' );
	$body  = (string) wp_json_encode( $data );
	$time  = (string) time();
	$nonce = bin2hex( random_bytes( 16 ) );
	// L'indirizzo delle rotte finisce con / anche senza i permalink (?rest_route=/).
	$response = wp_safe_remote_request(
		$settings['router'] . ltrim( $route, '/' ),
		[
			'method'  => $method,
			'headers' => [
				'Content-Type'       => 'application/json',
				'X-Barrio-Site'      => (string) $settings['site'],
				'X-Barrio-Time'      => $time,
				'X-Barrio-Nonce'     => $nonce,
				'X-Barrio-Signature' => barrio_whatsapp_hash( $settings['secret'], $method, $route, $time, $nonce, $body ),
			],
			'body'    => $body,
			'timeout' => 15,
		]
	);
	if ( is_wp_error( $response ) ) {
		return new WP_Error( 'barrio_whatsapp_router', __( 'The WhatsApp router does not answer.', 'barrio-suite-whatsapp' ), [ 'status' => 502 ] );
	}
	$code   = (int) wp_remote_retrieve_response_code( $response );
	$answer = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( $code < 200 || $code > 299 ) {
		return new WP_Error( (string) ( $answer['code'] ?? 'barrio_whatsapp_router' ), (string) ( $answer['message'] ?? __( 'The WhatsApp router does not answer.', 'barrio-suite-whatsapp' ) ), [ 'status' => $code ] );
	}
	// Una pagina al posto del JSON, come quella di un login o di un anti-bot, non è una risposta vuota.
	return is_array( $answer ) ? $answer : new WP_Error( 'barrio_whatsapp_router', __( 'The WhatsApp router does not answer.', 'barrio-suite-whatsapp' ), [ 'status' => 502 ] );
}

// Il tocco su Collega: solo per il numero che l'utente aspetta, entro la scadenza.
function barrio_whatsapp_linked( int $user, string $phone ): WP_REST_Response|WP_Error {
	$pending = (array) get_user_option( 'barrio_whatsapp_pending', $user );
	if ( ! user_can( $user, Module::CHAT_CAP ) || ( $pending['phone'] ?? '' ) !== $phone || (int) ( $pending['expires'] ?? 0 ) < time() ) {
		return new WP_Error( 'barrio_whatsapp_pending', __( 'This number is not waiting to be linked to this user: ask again from the site.', 'barrio-suite-whatsapp' ), [ 'status' => 409 ] );
	}
	barrio_whatsapp_forget( $user );
	update_user_option( $user, 'barrio_whatsapp_phone', $phone );
	// Chi usa per poco la sessione di un altro può collegare il proprio telefono, e un cambio di password non lo scollega.
	switch_to_user_locale( $user );
	$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	wp_mail(
		( new WP_User( $user ) )->user_email,
		/* translators: %s: name of the site. */
		sprintf( __( '[%s] A WhatsApp number was linked to your user', 'barrio-suite-whatsapp' ), $site ),
		sprintf(
			/* translators: 1: phone number, 2: name of the site, 3: address of the page of the chat. */
			__( "The number %1\$s now writes to the AI of %2\$s from WhatsApp, with your permissions.\n\nIf it is not yours, unlink it here, then change your password:\n%3\$s", 'barrio-suite-whatsapp' ),
			$phone,
			$site,
			admin_url( 'admin.php?page=barrio-ai&tab=chat' )
		)
	);
	restore_previous_locale();
	return new WP_REST_Response( [ 'linked' => true ] );
}

/**
 * Strumenti → Esporta e Cancella i dati personali: il numero dell'utente con quell'email. Le sue conversazioni sono fra
 * quelle degli Agenti AI.
 *
 * @param mixed $exporters array<string, mixed>
 * @return mixed array<string, mixed>
 */
function barrio_whatsapp_exporters( mixed $exporters ): mixed {
	if ( ! is_array( $exporters ) ) {
		return $exporters;
	}
	$exporters['barrio-whatsapp'] = [
		'exporter_friendly_name' => 'Barrio Suite WhatsApp',
		'callback'               => 'barrio_whatsapp_export',
	];
	return $exporters;
}

/**
 * @param mixed $erasers array<string, mixed>
 * @return mixed array<string, mixed>
 */
function barrio_whatsapp_erasers( mixed $erasers ): mixed {
	if ( ! is_array( $erasers ) ) {
		return $erasers;
	}
	$erasers['barrio-whatsapp'] = [
		'eraser_friendly_name' => 'Barrio Suite WhatsApp',
		'callback'             => 'barrio_whatsapp_erase',
	];
	return $erasers;
}

/** @return array{data: list<array{group_id: string, group_label: string, item_id: string, data: list<array{name: string, value: string}>}>, done: bool} */
function barrio_whatsapp_export( string $email ): array {
	$user    = get_user_by( 'email', $email );
	$phone   = $user ? (string) get_user_option( 'barrio_whatsapp_phone', $user->ID ) : '';
	$pending = $user ? (array) get_user_option( 'barrio_whatsapp_pending', $user->ID ) : [];
	$data    = [];
	if ( $phone ) {
		$data[] = [
			'name'  => __( 'Linked number', 'barrio-suite-whatsapp' ),
			'value' => $phone,
		];
	}
	// Anche scaduta: il numero resta scritto finché non ne parte un'altra.
	if ( isset( $pending['phone'] ) ) {
		$data[] = [
			'name'  => __( 'Number waiting to be linked', 'barrio-suite-whatsapp' ),
			'value' => (string) $pending['phone'],
		];
	}
	return [
		'data' => $data ? [
			[
				'group_id'    => 'barrio-whatsapp',
				'group_label' => 'WhatsApp',
				'item_id'     => 'barrio-whatsapp',
				'data'        => $data,
			],
		] : [],
		'done' => true,
	];
}

/** @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool} */
function barrio_whatsapp_erase( string $email ): array {
	$user = get_user_by( 'email', $email );
	$had  = (bool) barrio_whatsapp_export( $email )['data'];
	if ( $user && $had ) {
		barrio_whatsapp_user_gone( $user->ID );
	}
	return [
		'items_removed'  => $had,
		'items_retained' => false,
		'messages'       => [],
		'done'           => true,
	];
}

// Senza numero tutto; con un numero solo ciò che è di quel numero.
function barrio_whatsapp_forget( int $user, ?string $phone = null ): void {
	if ( null === $phone || get_user_option( 'barrio_whatsapp_phone', $user ) === $phone ) {
		delete_user_option( $user, 'barrio_whatsapp_phone' );
		delete_user_option( $user, 'barrio_whatsapp_chat' );
	}
	if ( null === $phone || ( ( (array) get_user_option( 'barrio_whatsapp_pending', $user ) )['phone'] ?? '' ) === $phone ) {
		delete_user_option( $user, 'barrio_whatsapp_pending' );
	}
}

// Il numero dell'utente e, se il numero del sito è di un altro utente (holder), il suo con il suo nome.
function barrio_whatsapp_status( int $user ): WP_REST_Response {
	$holder = barrio_whatsapp_holder( $user );
	return new WP_REST_Response(
		barrio_whatsapp_state( $user ) + [
			'number' => barrio_whatsapp_settings()['number'] ?? '',
			'holder' => $holder ? [ 'name' => $holder->display_name ] + barrio_whatsapp_state( $holder->ID ) : null,
		]
	);
}

/** @return array{phone: string|null, pending: array<string, mixed>|null} */
function barrio_whatsapp_state( int $user ): array {
	$pending = (array) get_user_option( 'barrio_whatsapp_pending', $user );
	return [
		'phone'   => (string) get_user_option( 'barrio_whatsapp_phone', $user ) ?: null,
		'pending' => (int) ( $pending['expires'] ?? 0 ) > time() ? $pending : null,
	];
}

// L'utente che ha il numero del sito, collegato o in attesa, se non è $except.
function barrio_whatsapp_holder( int $except ): ?WP_User {
	foreach ( barrio_whatsapp_users() as $user ) {
		$state = barrio_whatsapp_state( $user->ID );
		if ( $user->ID !== $except && ( $state['phone'] || $state['pending'] ) ) {
			return $user;
		}
	}
	return null;
}

// Chiede all'instradatore il modello con Collega e Non sono io per il numero dell'utente, anche di nuovo (Manda di
// nuovo). Un numero per sito: se ne ha già uno, collegato o in attesa e di chiunque, è un 409 finché non lo si
// scollega, tranne Manda di nuovo per la propria attesa con lo stesso numero.
function barrio_whatsapp_link( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$user  = get_current_user_id();
	$phone = (string) preg_replace( [ '/[\s().\/-]/', '/^00/' ], [ '', '+' ], (string) $request['phone'] );
	if ( ! preg_match( '/^\+[1-9][0-9]{6,14}$/', $phone ) ) {
		return new WP_Error( 'barrio_whatsapp_phone', __( 'Write the number with its country code, like +39 347 123 4567.', 'barrio-suite-whatsapp' ), [ 'status' => 400 ] );
	}
	$own = barrio_whatsapp_state( $user );
	if ( $own['phone'] || ( $own['pending']['phone'] ?? $phone ) !== $phone || barrio_whatsapp_holder( $user ) ) {
		return new WP_Error( 'barrio_whatsapp_taken', __( 'This site already has a WhatsApp number: unlink it first.', 'barrio-suite-whatsapp' ), [ 'status' => 409 ] );
	}
	$userdata = new WP_User( $user );
	$data     = [
		'phone' => $phone,
		'user'  => $user,
		'name'  => $userdata->display_name ? $userdata->display_name : $userdata->user_login,
	];
	$sent     = barrio_whatsapp_send( 'POST', '/barrio-whatsapp/v1/links', $data );
	// Il sito non ha altri numeri: quello dell'instradatore è di uno scollegamento che non gli è arrivato.
	if ( is_wp_error( $sent ) && 'hb_whatsapp_taken' === $sent->get_error_code() ) {
		barrio_whatsapp_send( 'DELETE', '/barrio-whatsapp/v1/links', [ 'all' => true ] );
		$sent = barrio_whatsapp_send( 'POST', '/barrio-whatsapp/v1/links', $data );
	}
	if ( is_wp_error( $sent ) && 'hb_whatsapp_limit' === $sent->get_error_code() ) {
		return new WP_Error( 'hb_whatsapp_limit', __( 'Too many messages to link a number today: try again tomorrow.', 'barrio-suite-whatsapp' ), [ 'status' => 429 ] );
	}
	if ( is_wp_error( $sent ) && 'hb_whatsapp_denied' === $sent->get_error_code() ) {
		return new WP_Error( 'hb_whatsapp_denied', __( 'Who has this number tapped Not me: it can be asked again after 30 days.', 'barrio-suite-whatsapp' ), [ 'status' => 429 ] );
	}
	if ( is_wp_error( $sent ) ) {
		return $sent;
	}
	update_user_option(
		$user,
		'barrio_whatsapp_pending',
		[
			'phone'   => $phone,
			'expires' => (int) ( $sent['expires'] ?? 0 ),
		]
	);
	$settings = (array) get_option( BARRIO_WHATSAPP_OPTION );
	if ( isset( $sent['number'] ) && ( $settings['number'] ?? '' ) !== $sent['number'] ) {
		update_option( BARRIO_WHATSAPP_OPTION, [ 'number' => (string) $sent['number'] ] + $settings, false );
	}
	return barrio_whatsapp_status( $user );
}

// Il numero del sito, di chiunque sia. Anche se l'instradatore non risponde: lo saprà al primo messaggio, con
// barrio_whatsapp_unlinked.
function barrio_whatsapp_unlink(): WP_REST_Response {
	foreach ( barrio_whatsapp_users() as $user ) {
		barrio_whatsapp_user_gone( $user->ID );
	}
	return barrio_whatsapp_status( get_current_user_id() );
}

function barrio_whatsapp_user_gone( int $user ): void {
	if ( get_user_option( 'barrio_whatsapp_phone', $user ) || get_user_option( 'barrio_whatsapp_pending', $user ) ) {
		barrio_whatsapp_send( 'DELETE', '/barrio-whatsapp/v1/links', [ 'user' => $user ] );
		barrio_whatsapp_forget( $user );
	}
}

// Per chi gestisce gli agenti: l'instradatore (null senza la chiave) e il suo numero.
function barrio_whatsapp_admin(): WP_REST_Response {
	$settings = barrio_whatsapp_settings();
	return new WP_REST_Response(
		[
			'router' => $settings['router'] ?? null,
			'number' => $settings['number'] ?? '',
			// Dietro un proxy che non passa HTTPS a PHP barrio_whatsapp_verify rifiuta ogni richiesta dell'instradatore.
			'proxy'  => 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME ) && ! is_ssl(),
		]
	);
}

/** @return array<WP_User> Gli utenti di questo sito con un numero collegato o in attesa. */
function barrio_whatsapp_users(): array {
	global $wpdb;
	$prefix = $wpdb->get_blog_prefix();
	return get_users(
		[
			// In una rete di siti anche un super admin che non è iscritto a questo.
			'blog_id'    => 0,
			'meta_query' => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- pochi utenti.
				'relation' => 'OR',
				[
					'key'     => "{$prefix}barrio_whatsapp_phone",
					'compare' => 'EXISTS',
				],
				[
					'key'     => "{$prefix}barrio_whatsapp_pending",
					'compare' => 'EXISTS',
				],
			],
			'orderby'    => 'display_name',
		]
	);
}

// La chiave tolta: l'instradatore scollega il numero del sito, e anche se non risponde il sito lo dimentica.
function barrio_whatsapp_disconnect(): void {
	global $wpdb;
	// Senza Barrio Suite attivo (eliminando l'estensione dopo averli disattivati) Crypto non c'è: l'instradatore non lo
	// sa, il numero si scollega dalla sua scheda Numeri.
	if ( class_exists( Crypto::class ) && barrio_whatsapp_settings() ) {
		barrio_whatsapp_send( 'DELETE', '/barrio-whatsapp/v1/links', [ 'all' => true ] );
	}
	delete_option( BARRIO_WHATSAPP_OPTION );
	foreach ( BARRIO_WHATSAPP_META as $key ) {
		delete_metadata( 'user', 0, $wpdb->get_blog_prefix() . $key, '', true );
	}
}

// Dalla disinstallazione dell'estensione, su ogni sito della rete.
function barrio_whatsapp_uninstall(): void {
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
		barrio_whatsapp_disconnect();
		if ( $site ) {
			restore_current_blog();
		}
	}
}
