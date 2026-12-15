<?php

namespace BarrioWhatsappRouter;

use WP_Error;

// Le impostazioni del numero e le chiamate alla Cloud API di WhatsApp, con il token dell'utente di sistema.
final class Meta {

	public const OPTION  = 'hb_whatsapp';
	public const VERSION = 'v27.0';
	public const SECRETS = [ 'token', 'secret' ];

	// Il limite dei file che un messaggio porta a un sito, insieme: tutto il corpo della richiesta sta in memoria.
	public const MAX_BYTES = 20 * MB_IN_BYTES;

	private const DEFAULTS = [
		'phone_id' => '',
		'phone'    => '',
		'token'    => '',
		'secret'   => '',
		'verify'   => '',
		'template' => '',
		'language' => 'it',
		'support'  => '',
	];

	/**
	 * Id del numero, il numero da mostrare, token, segreto dell'app, token di verifica del webhook (generato alla prima
	 * lettura), nome e lingua del modello del collegamento, il contatto dell'assistenza (un'email o un link).
	 *
	 * @return array{phone_id: string, phone: string, token: string, secret: string, verify: string, template: string, language: string, support: string}
	 */
	public static function settings(): array {
		$settings = array_intersect_key( (array) get_option( self::OPTION, [] ), self::DEFAULTS ) + self::DEFAULTS;
		$settings = array_map( 'strval', $settings );
		foreach ( self::SECRETS as $name ) {
			$settings[ $name ] = '' === $settings[ $name ] ? '' : (string) Crypto::decrypt( $settings[ $name ] );
		}
		if ( '' === $settings['verify'] ) {
			$settings['verify'] = bin2hex( random_bytes( 16 ) );
			self::save( $settings );
		}
		return $settings;
	}

	/**
	 * L'unica scrittura delle impostazioni: token e segreto dell'app cifrati.
	 *
	 * @param array<string, string> $settings Come le restituisce settings().
	 */
	public static function save( array $settings ): void {
		foreach ( self::SECRETS as $name ) {
			$settings[ $name ] = '' === $settings[ $name ] ? '' : Crypto::encrypt( $settings[ $name ] );
		}
		update_option( self::OPTION, $settings, false );
	}

	/** @return array<string, mixed>|WP_Error */
	public static function text( string $phone, string $text ): array|WP_Error {
		return self::send(
			$phone,
			[
				'type' => 'text',
				'text' => [ 'body' => $text ],
			]
		);
	}

	/**
	 * Il modello del collegamento: i testi del corpo in ordine e un payload per ogni pulsante di risposta rapida.
	 *
	 * @param list<string> $texts
	 * @param list<string> $payloads
	 * @return array<string, mixed>|WP_Error
	 */
	public static function template( string $phone, array $texts, array $payloads ): array|WP_Error {
		$settings   = self::settings();
		$components = [
			[
				'type'       => 'body',
				'parameters' => array_map(
					static fn( string $text ): array => [
						'type' => 'text',
						'text' => $text,
					],
					$texts
				),
			],
		];
		foreach ( $payloads as $index => $payload ) {
			$components[] = [
				'type'       => 'button',
				'sub_type'   => 'quick_reply',
				'index'      => (string) $index,
				'parameters' => [
					[
						'type'    => 'payload',
						'payload' => $payload,
					],
				],
			];
		}
		return self::send(
			$phone,
			[
				'type'     => 'template',
				'template' => [
					'name'       => $settings['template'],
					'language'   => [ 'code' => $settings['language'] ],
					'components' => $components,
				],
			]
		);
	}

	/**
	 * Un messaggio a un numero in E.164: Meta lo vuole senza il +.
	 *
	 * @param array<string, mixed> $message
	 * @return array<string, mixed>|WP_Error
	 */
	public static function send( string $phone, array $message ): array|WP_Error {
		$sent = self::post( [ 'to' => ltrim( $phone, '+' ) ] + $message );
		if ( is_wp_error( $sent ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- per chi gestisce l'instradatore: il tipo del messaggio e l'errore di Meta, mai il contenuto.
			error_log( sprintf( 'Barrio WhatsApp Router: WhatsApp refused a message of type %s: %s', (string) ( $message['type'] ?? 'text' ), $sent->get_error_message() ) );
		}
		return $sent;
	}

	// Il messaggio ricevuto letto e "sta scrivendo", che dura fino alla risposta o 25 secondi. Con un timeout breve: si
	// rimanda anche durante la richiesta a un sito, che aspetta.
	public static function typing( string $wamid ): bool {
		return ! is_wp_error(
			self::post(
				[
					'status'           => 'read',
					'message_id'       => $wamid,
					'typing_indicator' => [ 'type' => 'text' ],
				],
				5
			)
		);
	}

	/**
	 * Una foto, un video o un documento ricevuto, fino a $max byte, in un file temporaneo da cancellare: l'indirizzo di
	 * Meta scade dopo 5 minuti.
	 *
	 * @return array{path: string, type: string}|WP_Error
	 */
	public static function download( string $media, int $max ): array|WP_Error {
		$settings = self::settings();
		$auth     = [ 'Authorization' => "Bearer {$settings['token']}" ];
		$info     = wp_remote_get(
			'https://graph.facebook.com/' . self::VERSION . '/' . rawurlencode( $media ) . '?phone_number_id=' . rawurlencode( $settings['phone_id'] ),
			[
				'headers' => $auth,
				'timeout' => 15,
			]
		);
		$info     = is_wp_error( $info ) ? [] : (array) json_decode( wp_remote_retrieve_body( $info ), true );
		if ( empty( $info['url'] ) || (int) ( $info['file_size'] ?? 0 ) > $max ) {
			return new WP_Error( 'hb_whatsapp_media', 'The file cannot be downloaded from WhatsApp.' );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$path = wp_tempnam( $media );
		$file = wp_remote_get(
			(string) $info['url'],
			[
				'headers'             => $auth,
				'timeout'             => 60,
				'stream'              => true,
				'filename'            => $path,
				// Anche quando Meta non dice il peso.
				'limit_response_size' => $max + 1,
			]
		);
		if ( is_wp_error( $file ) || 200 !== wp_remote_retrieve_response_code( $file ) || filesize( $path ) > $max ) {
			wp_delete_file( $path );
			return new WP_Error( 'hb_whatsapp_media', 'The file cannot be downloaded from WhatsApp.' );
		}
		return [
			'path' => $path,
			'type' => (string) ( $info['mime_type'] ?? 'application/octet-stream' ),
		];
	}

	/**
	 * @param array<string, mixed> $body
	 * @return array<string, mixed>|WP_Error
	 */
	private static function post( array $body, int $timeout = 15 ): array|WP_Error {
		$settings = self::settings();
		if ( '' === $settings['phone_id'] || '' === $settings['token'] ) {
			return new WP_Error( 'hb_whatsapp_meta', 'WhatsApp is not set up on the router.', [ 'status' => 503 ] );
		}
		$response = wp_remote_post(
			'https://graph.facebook.com/' . self::VERSION . "/{$settings['phone_id']}/messages",
			[
				'headers' => [
					'Authorization' => "Bearer {$settings['token']}",
					'Content-Type'  => 'application/json',
				],
				'body'    => (string) wp_json_encode( [ 'messaging_product' => 'whatsapp' ] + $body ),
				'timeout' => $timeout,
			]
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code   = (int) wp_remote_retrieve_response_code( $response );
		$answer = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $code < 200 || $code > 299 ) {
			return new WP_Error( 'hb_whatsapp_meta', (string) ( $answer['error']['message'] ?? "WhatsApp answered {$code}." ), [ 'status' => 502 ] );
		}
		return is_array( $answer ) ? $answer : [];
	}
}
