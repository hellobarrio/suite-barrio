<?php

namespace BarrioWhatsappRouter;

use WP_Error;
use WP_HTTP_Response;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- la coda dei messaggi.
final class Webhook {

	public const ROUTE = '/barrio-whatsapp/v1/webhook';

	public static function register(): void {
		register_rest_route(
			'barrio-whatsapp/v1',
			'/webhook',
			[
				[
					'methods'             => 'GET',
					'callback'            => [ self::class, 'verify' ],
					'permission_callback' => '__return_true',
				],
				[
					'methods'             => 'POST',
					'callback'            => [ self::class, 'receive' ],
					'permission_callback' => [ self::class, 'signed' ],
				],
			]
		);
	}

	// La verifica dell'indirizzo, quando lo si scrive in Meta: hub.challenge torna solo con il token giusto.
	public static function verify( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$token = (string) $request['hub_verify_token'];
		if ( 'subscribe' !== $request['hub_mode'] || '' === $token || ! hash_equals( Meta::settings()['verify'], $token ) ) {
			return new WP_Error( 'hb_whatsapp_verify', 'The verify token is wrong.', [ 'status' => 403 ] );
		}
		return new WP_REST_Response( (string) $request['hub_challenge'] );
	}

	// Meta vuole hub.challenge com'è, non in JSON.
	public static function challenge( mixed $served, WP_HTTP_Response $result, WP_REST_Request $request, WP_REST_Server $server ): mixed {
		if ( $served || self::ROUTE !== $request->get_route() || 'GET' !== $request->get_method() || 200 !== $result->get_status() ) {
			return $served;
		}
		$server->send_header( 'Content-Type', 'text/plain; charset=utf-8' );
		echo esc_html( (string) $result->get_data() );
		return true;
	}

	public static function signed( WP_REST_Request $request ): true|WP_Error {
		$secret = Meta::settings()['secret'];
		$hash   = 'sha256=' . hash_hmac( 'sha256', $request->get_body(), $secret );
		return '' !== $secret && hash_equals( $hash, (string) $request->get_header( 'X-Hub-Signature-256' ) )
			? true
			: new WP_Error( 'hb_whatsapp_signature', 'The signature of WhatsApp is wrong.', [ 'status' => 401 ] );
	}

	// Meta ripete il webhook finché non riceve 200: un messaggio già in coda si ignora, uno che il database non ha preso
	// lo si fa ripetere. La coda si lavora dopo.
	public static function receive( WP_REST_Request $request ): WP_REST_Response {
		$phone_id = Meta::settings()['phone_id'];
		$phones   = [];
		foreach ( (array) ( $request->get_json_params()['entry'] ?? [] ) as $entry ) {
			foreach ( (array) ( $entry['changes'] ?? [] ) as $change ) {
				$value = (array) ( $change['value'] ?? [] );
				if ( 'messages' === ( $change['field'] ?? '' ) && (string) ( $value['metadata']['phone_number_id'] ?? '' ) === $phone_id ) {
					$phones = [ ...$phones, ...array_map( [ self::class, 'message' ], array_filter( (array) ( $value['messages'] ?? [] ), 'is_array' ) ) ];
					// Un errore che Meta dice dopo, come un numero senza WhatsApp: solo il codice, mai numero o testo.
					foreach ( array_filter( (array) ( $value['statuses'] ?? [] ), 'is_array' ) as $status ) {
						if ( 'failed' === ( $status['status'] ?? '' ) ) {
							// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- per chi gestisce l'instradatore.
							error_log( sprintf( 'Barrio WhatsApp Router: WhatsApp could not deliver a message (error %d).', (int) ( $status['errors'][0]['code'] ?? 0 ) ) );
						}
					}
				}
			}
		}
		array_map( [ Queue::class, 'kick' ], array_unique( array_filter( $phones ) ) );
		return new WP_REST_Response( null, in_array( false, $phones, true ) ? 500 : 200 );
	}

	/**
	 * Il numero di un messaggio nuovo in coda; null se non va in coda, false se il database non l'ha preso.
	 *
	 * @param array<string, mixed> $message
	 */
	private static function message( array $message ): string|false|null {
		global $wpdb;
		$wamid = (string) ( $message['id'] ?? '' );
		$from  = (string) ( $message['from'] ?? '' );
		$id    = (string) ( $message['from_user_id'] ?? '' );
		$id    = preg_match( '/^[A-Z]{2}\.[A-Za-z0-9]{1,128}$/', $id ) ? $id : '';
		// I doppioni si riconoscono per un giorno (Schema::purge()): un messaggio più vecchio, ripetuto da Meta o da chi ne
		// ha una copia firmata, non rientra come nuovo.
		if ( '' === $wamid || (int) ( $message['timestamp'] ?? time() ) < time() - DAY_IN_SECONDS ) {
			return null;
		}
		// Meta omette il numero di chi ha uno username e non scrive a questo da 30 giorni: resta il suo id di WhatsApp, letto
		// dai messaggi di prima.
		if ( preg_match( '/^[1-9][0-9]{6,14}$/', $from ) ) {
			$phone = "+{$from}";
			if ( $id ) {
				Links::identify( $phone, $id );
			}
		} else {
			$phone = $id ? Links::phone( $id ) : null;
		}
		if ( ! $phone ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- per chi gestisce l'instradatore: mai l'id o il testo.
			error_log( sprintf( 'Barrio WhatsApp Router: a message of type %s came without a phone number, from a WhatsApp user no link knows.', sanitize_key( (string) ( $message['type'] ?? '' ) ) ) );
			return null;
		}
		$added = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (wamid, phone, payload, status, created_at) VALUES (%s, %s, %s, %s, %s)',
				Schema::table( 'messages' ),
				$wamid,
				$phone,
				(string) wp_json_encode( array_diff_key( $message, array_flip( [ 'id', 'from', 'from_user_id', 'from_parent_user_id', 'context' ] ) ) ),
				'queued',
				gmdate( 'Y-m-d H:i:s' )
			)
		);
		return match ( $added ) {
			false   => false,
			1       => $phone,
			default => null,
		};
	}
}
