<?php

namespace BarrioWhatsappRouter;

use CurlHandle;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * I messaggi in coda, lavorati fuori dal webhook, che risponde subito: un numero alla volta, nell'ordine in cui sono
 * arrivati. Ogni messaggio va al sito attivo del numero come il browser fa con la chat, una richiesta per passo.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- la coda dei messaggi.
final class Queue {

	public const ROUTE  = '/barrio-whatsapp/v1/queue';
	public const CRON   = 'hb_whatsapp_queue';
	public const FRESH  = '/nuova';
	public const SWITCH = '/cambia-sito';

	// Foto mandate insieme arrivano un messaggio per foto: dopo quanti secondi dall'ultimo messaggio del numero vanno al
	// sito, in uno solo.
	private const ALBUM = 3;

	// Con un messaggio unsupported in coda, che Meta manda con un album, le foto in HD arrivano anche molto dopo.
	private const HD = 15;

	// I messaggi che una persona scrive o manda: le reazioni, gli unsupported e gli eventi di Meta non hanno risposte.
	private const PERSON = [ 'text', 'image', 'video', 'document', 'audio', 'voice', 'location', 'contacts', 'sticker', 'interactive', 'button' ];

	// I file di un messaggio al sito: PHP ne accetta 20 per richiesta (max_file_uploads).
	private const FILES = 10;

	// Ogni quanti secondi si rimanda "sta scrivendo" durante le attese lunghe: Meta lo spegne dopo 25.
	private const TYPING = 20;

	// Quando "sta scrivendo" è stato acceso l'ultima volta; INF dopo un errore.
	private static float $typed = 0.0;

	public static function register(): void {
		register_rest_route(
			'barrio-whatsapp/v1',
			'/queue',
			[
				'methods'             => 'POST',
				'callback'            => static function ( WP_REST_Request $request ): WP_REST_Response {
					self::work( (string) $request['phone'] );
					return new WP_REST_Response( null, 204 );
				},
				// La chiama solo l'instradatore, firmata come i webhook di Meta.
				'permission_callback' => [ Webhook::class, 'signed' ],
				'args'                => [
					'phone' => [
						'type'     => 'string',
						'pattern'  => '^\+[1-9][0-9]{6,14}$',
						'required' => true,
					],
				],
			]
		);
	}

	// Una richiesta a sé stesso, che non si aspetta; se non parte, WP-Cron fra un minuto.
	public static function kick( string $phone ): void {
		wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::CRON, [ $phone ] );
		$body = (string) wp_json_encode( [ 'phone' => $phone ] );
		wp_remote_post(
			rest_url( self::ROUTE ),
			[
				'blocking'  => false,
				'timeout'   => 1,
				'headers'   => [
					'Content-Type'        => 'application/json',
					'X-Hub-Signature-256' => 'sha256=' . hash_hmac( 'sha256', $body, Meta::settings()['secret'] ),
				],
				'body'      => $body,
				// Come spawn_cron(): a sé stesso, anche con un certificato che il server non sa verificare.
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- il filtro di WordPress.
			]
		);
	}

	// Chi non prende il lock lascia fare a chi ce l'ha, che rilegge la coda finché non è vuota.
	public static function work( string $phone ): void {
		global $wpdb;
		$lock = 'hb_whatsapp_' . md5( DB_NAME . '.' . $wpdb->prefix . $phone ); // @phpstan-ignore constant.notFound (definita in wp-config.php)
		if ( '1' !== $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
			return;
		}
		// Un passo di un sito dura fino a due minuti, e chi ha lanciato la richiesta non la aspetta.
		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 );
		}
		wp_raise_memory_limit( 'admin' );
		try {
			while ( true ) {
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, wamid, payload, created_at FROM %i WHERE phone = %s AND status = %s ORDER BY id', Schema::table( 'messages' ), $phone, 'queued' ), ARRAY_A );
				if ( ! $rows ) {
					break;
				}
				$messages = array_map( static fn( array $row ): array => (array) json_decode( (string) $row['payload'], true ), $rows );
				$delay    = in_array( 'unsupported', array_column( $messages, 'type' ), true ) ? self::HD : self::ALBUM;
				$wait     = (int) strtotime( $rows[ count( $rows ) - 1 ]['created_at'] . ' UTC' ) + $delay - time();
				if ( self::album( $messages[0] ) && $wait > 0 ) {
					if ( Links::linked( $phone ) ) {
						self::typing( (string) $rows[ count( $rows ) - 1 ]['wamid'] );
					}
					sleep( $wait );
					continue;
				}
				$taken = [];
				$wamid = '';
				foreach ( array_slice( $rows, 0, self::run( $messages ) ) as $index => $row ) {
					// Fuori dalla coda prima di chiamare il sito: un passo ripetuto eseguirebbe le funzioni due volte.
					$done = $wpdb->update(
						Schema::table( 'messages' ),
						[
							'payload' => null,
							'status'  => 'done',
						],
						[
							'id'     => $row['id'],
							'status' => 'queued',
						]
					);
					if ( 1 === $done ) {
						$taken[] = $messages[ $index ];
						$wamid   = (string) $row['wamid'];
					}
				}
				if ( $taken ) {
					self::handle( $phone, $wamid, $taken );
				}
			}
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/**
	 * Quanti messaggi in coda vanno al sito insieme, dal primo: dopo un messaggio di album() anche i testi e gli altri
	 * di album() che lo seguono di fila, fino a FILES file. Un comando, un tocco o un altro tipo ferma la fila.
	 *
	 * @param array<int, array<string, mixed>> $messages
	 */
	private static function run( array $messages ): int {
		if ( ! self::album( $messages[0] ) ) {
			return 1;
		}
		$files = 0;
		foreach ( $messages as $index => $message ) {
			$files += (int) self::media( $message );
			$text   = 'text' === ( $message['type'] ?? '' ) && null === Links::command( $message );
			if ( $files > self::FILES || ! ( $text || self::album( $message ) ) ) {
				return $index;
			}
		}
		return count( $messages );
	}

	/** @param array<string, mixed> $message */
	private static function media( array $message ): bool {
		return in_array( $message['type'] ?? '', [ 'image', 'video', 'document' ], true );
	}

	/**
	 * Foto, video e documenti mandati insieme, e il messaggio unsupported che Meta manda con un album (forse anche con
	 * una foto in HD).
	 *
	 * @param array<string, mixed> $message
	 */
	private static function album( array $message ): bool {
		return self::media( $message ) || 'unsupported' === ( $message['type'] ?? '' );
	}

	/**
	 * Un messaggio, o una fila di run().
	 *
	 * @param non-empty-list<array<string, mixed>> $messages
	 */
	private static function handle( string $phone, string $wamid, array $messages ): void {
		foreach ( $messages as $index => $message ) {
			$type = $message['type'] ?? '';
			if ( ! in_array( $type, self::PERSON, true ) ) {
				if ( 'reaction' !== $type ) {
					self::log( $message, 'did not go to the site' );
				}
				unset( $messages[ $index ] );
			}
		}
		$messages = array_values( $messages );
		if ( ! $messages || Links::handle( $phone, $messages[0] ) ) {
			return;
		}
		$links = Links::linked( $phone );
		if ( ! $links ) {
			self::unknown( $phone, $messages[0] );
			return;
		}
		self::typing( $wamid );
		$message             = $messages[0];
		$type                = (string) ( $message['type'] ?? '' );
		[ $command, $query ] = Links::command( $message ) ?? [ '', '' ];
		$reply               = (array) ( $message['interactive']['button_reply'] ?? $message['interactive']['list_reply'] ?? [] );
		if ( preg_match( '/^(choice|confirm|cancel|undo|site):([1-9][0-9]*)(?::([0-9]+))?$/', (string) ( $reply['id'] ?? '' ), $tap ) ) {
			$link = current( array_filter( $links, static fn( array $link ): bool => (int) $tap[2] === $link['site_id'] ) );
			if ( ! $link ) {
				Meta::text( $phone, __( 'This button is for a site this number is no longer linked to.', 'barrio-whatsapp-router' ) );
			} elseif ( 'site' === $tap[1] ) {
				Links::touch( $link['id'] );
				/* translators: %s: name of the site */
				Meta::text( $phone, sprintf( __( 'Now you are writing to %s.', 'barrio-whatsapp-router' ), $link['name'] ) );
			} elseif ( 'undo' === $tap[1] ) {
				self::chat(
					$phone,
					$wamid,
					$link,
					[
						'event' => 'undo',
						'log'   => (int) ( $tap[3] ?? 0 ),
					]
				);
			} elseif ( 'choice' === $tap[1] ) {
				self::chat( $phone, $wamid, $link, [ 'text' => (string) ( $reply['title'] ?? '' ) ] );
			} else {
				self::chat(
					$phone,
					$wamid,
					$link,
					[
						'event'   => 'confirm',
						'confirm' => 'confirm' === $tap[1],
						'wait'    => (int) ( $tap[3] ?? 0 ),
					]
				);
			}
		} elseif ( self::FRESH === $command ) {
			$fresh = self::call( $phone, $wamid, $links[0], [ 'event' => 'new' ] );
			/* translators: %s: name of the site */
			Meta::text( $phone, is_wp_error( $fresh ) ? self::error( $fresh, $links[0]['name'] ) : sprintf( __( 'New conversation with %s: write what you want to do.', 'barrio-whatsapp-router' ), $links[0]['name'] ) );
		} elseif ( self::SWITCH === $command ) {
			self::sites( $phone, $links, $query );
		} elseif ( 'text' === $type || self::media( $message ) ) {
			self::message( $phone, $wamid, $links[0], $messages );
		} else {
			self::log( $message, 'did not go to the site' );
			Meta::text( $phone, __( 'Sorry, voice messages, places, contacts and stickers do not reach the site. Just write, or send photos, videos and documents.', 'barrio-whatsapp-router' ) );
		}
	}

	/**
	 * Un messaggio (testo e file), Conferma o Annulla alla chat del sito, poi il passo dopo finché next è model, come il
	 * browser; i messaggi di ogni passo partono appena arriva. Annulla risponde ciò che ha annullato, o un passo con la
	 * Conferma, se perde anche delle modifiche venute dopo.
	 *
	 * @param array{id: int, site_id: int, user_id: int, name: string}         $link
	 * @param array<string, mixed>                                            $data
	 * @param array<string, array{name: string, type: string, path: string}> $files
	 */
	private static function chat( string $phone, string $wamid, array $link, array $data, array $files = [] ): void {
		$data    = array_merge( [ 'event' => 'message' ], $data );
		$sources = [];
		// Più dei 10 giri della chat del core: un giro lungo si divide in più passi.
		for ( $round = 0; $round < 30; ++$round ) {
			$step  = self::call( $phone, $wamid, $link, $data, $files );
			$files = [];
			if ( is_wp_error( $step ) ) {
				Meta::text( $phone, self::error( $step, $link['name'] ) );
				return;
			}
			if ( isset( $step['undone'] ) ) {
				/* translators: %s: the change undone, such as "Create a banner: Sale" */
				Meta::text( $phone, trim( sprintf( __( 'Done: "%s" is undone.', 'barrio-whatsapp-router' ), (string) ( $step['change'] ?? '' ) ) . ' ' . (string) ( $step['notice'] ?? '' ) ) );
				return;
			}
			foreach ( Reply::messages( $step, $link['site_id'], $sources ) as $message ) {
				// Un messaggio interattivo che Meta rifiuta arriva almeno come testo.
				if ( is_wp_error( Meta::send( $phone, $message ) ) && isset( $message['interactive']['body']['text'] ) ) {
					Meta::text( $phone, (string) $message['interactive']['body']['text'] );
				}
			}
			if ( 'model' !== ( $step['next'] ?? '' ) ) {
				return;
			}
			// I messaggi mandati hanno spento "sta scrivendo", e arriva un altro passo.
			self::typing( $wamid );
			$data = [ 'event' => 'continue' ];
		}
		Meta::text( $phone, self::error( new WP_Error( 'hb_whatsapp_steps', 'it asked for another step 30 times in a row.', [ 'status' => 508 ] ), $link['name'] ) );
	}

	/**
	 * Un evento al sito. Un passo dura anche due minuti: "sta scrivendo" si rimanda dal progresso di cURL di questa
	 * richiesta, che cURL chiama circa ogni secondo anche mentre aspetta (senza cURL resta spento dopo 25 secondi).
	 *
	 * @param array{id: int, site_id: int, user_id: int, name: string}         $link
	 * @param array<string, mixed>                                            $data
	 * @param array<string, array{name: string, type: string, path: string}> $files
	 * @return array<string, mixed>|WP_Error
	 */
	private static function call( string $phone, string $wamid, array $link, array $data, array $files = [] ): array|WP_Error {
		Links::touch( $link['id'] );
		$typing = static function ( CurlHandle $handle, array $args, string $url ) use ( $wamid ): void {
			if ( str_ends_with( $url, Sites::ROUTE ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array -- la richiesta di wp_remote_post() a un sito, da http_api_curl.
				curl_setopt_array(
					$handle,
					[
						CURLOPT_NOPROGRESS       => false,
						CURLOPT_PROGRESSFUNCTION => static function () use ( $wamid ): int {
							self::typing( $wamid, true );
							return 0;
						},
					]
				);
			}
		};
		add_action( 'http_api_curl', $typing, 10, 3 );
		try {
			return Sites::call(
				$link['site_id'],
				$data + [
					'phone' => $phone,
					'user'  => $link['user_id'],
				],
				$files
			);
		} finally {
			remove_action( 'http_api_curl', $typing );
		}
	}

	// "Sta scrivendo" sul messaggio ricevuto, che Meta spegne al primo messaggio mandato o dopo 25 secondi. again: solo
	// se è acceso da TYPING secondi, e dopo un errore non più, perché aspettare Meta ferma la richiesta in corso.
	private static function typing( string $wamid, bool $again = false ): void {
		if ( ! $again || microtime( true ) - self::$typed >= self::TYPING ) {
			self::$typed = Meta::typing( $wamid ) ? microtime( true ) : INF;
		}
	}

	/**
	 * Testi, foto, video e documenti alla chat come un messaggio: i testi e le didascalie nell'ordine, a capo, e i file
	 * come allegati, fino a 20 MB insieme. Senza testo ne scrive uno il sito. Un file che non arriva resta fuori, ma non
	 * la sua didascalia, che va con i testi dopo l'avviso; senza testi e senza file non va niente.
	 *
	 * @param array{id: int, site_id: int, user_id: int, name: string} $link
	 * @param list<array<string, mixed>>                              $messages
	 */
	private static function message( string $phone, string $wamid, array $link, array $messages ): void {
		$texts  = [];
		$files  = [];
		$failed = 0;
		$left   = Meta::MAX_BYTES;
		try {
			foreach ( $messages as $message ) {
				$type    = (string) ( $message['type'] ?? '' );
				$media   = (array) ( $message[ $type ] ?? [] );
				$texts[] = (string) ( $media['body'] ?? $media['caption'] ?? '' );
				if ( 'text' === $type ) {
					continue;
				}
				self::typing( $wamid, true );
				$file = Meta::download( (string) ( $media['id'] ?? '' ), $left );
				if ( is_wp_error( $file ) ) {
					++$failed;
					continue;
				}
				$left                   -= (int) filesize( $file['path'] );
				$count                   = count( $files );
				$files[ "file{$count}" ] = [
					'name' => (string) ( $media['filename'] ?? 'whatsapp-' . wp_date( 'Ymd-His' ) . ( $count ? '-' . ( $count + 1 ) : '' ) . '.' . wp_get_default_extension_for_mime_type( $file['type'] ) ),
					'type' => $file['type'],
					'path' => $file['path'],
				];
			}
			if ( $failed ) {
				/* translators: %d: number of files */
				Meta::text( $phone, sprintf( _n( '%d file did not arrive: send it again, up to 20 MB at a time.', '%d files did not arrive: send them again, up to 20 MB at a time.', $failed, 'barrio-whatsapp-router' ), $failed ) );
			}
			$text = implode( "\n", array_filter( array_map( 'trim', $texts ), static fn( string $text ): bool => '' !== $text ) );
			if ( $files || '' !== $text ) {
				if ( $failed ) {
					self::typing( $wamid );
				}
				self::chat( $phone, $wamid, $link, [ 'text' => $text ], $files );
			}
		} finally {
			foreach ( $files as $file ) {
				wp_delete_file( $file['path'] );
			}
		}
	}

	/**
	 * La lista dei siti del numero, i 10 usati per ultimi; con un testo quelli che lo hanno nel nome, e se è uno solo
	 * il numero passa subito a lui.
	 *
	 * @param list<array{id: int, site_id: int, user_id: int, name: string}> $links
	 */
	private static function sites( string $phone, array $links, string $query ): void {
		if ( 1 === count( $links ) ) {
			/* translators: %s: name of the site */
			Meta::text( $phone, sprintf( __( 'This number is linked only to %s.', 'barrio-whatsapp-router' ), $links[0]['name'] ) );
			return;
		}
		$found = array_values( array_filter( $links, static fn( array $link ): bool => false !== mb_stripos( $link['name'], $query ) ) );
		if ( ! $found ) {
			/* translators: %s: what the user wrote after the command */
			Meta::text( $phone, sprintf( __( 'No site of this number has "%s" in its name.', 'barrio-whatsapp-router' ), $query ) );
			return;
		}
		if ( 1 === count( $found ) ) {
			Links::touch( $found[0]['id'] );
			/* translators: %s: name of the site */
			Meta::text( $phone, sprintf( __( 'Now you are writing to %s.', 'barrio-whatsapp-router' ), $found[0]['name'] ) );
			return;
		}
		$rows = [];
		foreach ( $found as $link ) {
			$rows[ "site:{$link['site_id']}" ] = $link['name'];
		}
		/* translators: %s: name of the site */
		$text = sprintf( __( 'You are writing to %s. Which site do you want to write to?', 'barrio-whatsapp-router' ), $links[0]['name'] );
		if ( count( $rows ) > 10 ) {
			/* translators: %s: the command, which stays in Italian */
			$text .= ' ' . sprintf( __( 'If it is not in the list, write %s and a part of its name.', 'barrio-whatsapp-router' ), self::SWITCH );
		}
		Meta::send( $phone, Reply::interactive( $text, '', Reply::list( __( 'Sites', 'barrio-whatsapp-router' ), $rows ) )[0] );
	}

	/**
	 * Nel log di PHP il tipo di un messaggio e il codice dell'errore di Meta, mai il contenuto.
	 *
	 * @param array<string, mixed> $message
	 */
	private static function log( array $message, string $what ): void {
		$type  = implode( '/', array_filter( array_map( 'sanitize_key', [ (string) ( $message['type'] ?? '' ), (string) ( $message['unsupported']['type'] ?? '' ) ] ) ) );
		$error = (int) ( $message['errors'][0]['code'] ?? 0 );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- per chi gestisce l'instradatore: cosa manda Meta, mai il contenuto.
		error_log( sprintf( 'Barrio WhatsApp Router: a message of type %s %s%s.', $type, $what, $error ? " (error {$error})" : '' ) );
	}

	/**
	 * Un numero senza siti: una risposta al giorno con dove collegarlo, o, se aspetta il tocco su Collega, una al giorno
	 * che lo dice. Gli altri messaggi si ignorano.
	 *
	 * @param array<string, mixed> $message
	 */
	private static function unknown( string $phone, array $message ): void {
		$waiting = Links::waiting( $phone );
		$key     = 'hb_whatsapp_' . ( $waiting ? 'waiting' : 'unknown' ) . "_{$phone}";
		if ( false !== get_transient( $key ) ) {
			return;
		}
		set_transient( $key, 1, DAY_IN_SECONDS );
		self::log( $message, $waiting ? 'got the answer for a number waiting for Link' : 'got the answer for a number that is not linked' );
		Meta::text(
			$phone,
			$waiting
				/* translators: Link is the first button of the link template, as WhatsApp shows it */
				? __( 'Just one step left: tap Link in the message above.', 'barrio-whatsapp-router' )
				: __( 'Hi! Your number is not linked to any site yet. Link it from your site, in Barrio → AI → Chat, then write to me here.', 'barrio-whatsapp-router' )
		);
	}

	// Sotto il 500 un errore di Barrio Suite è un testo per l'utente (Conferma che aspetta, un permesso che manca). Il
	// resto (Google, il server, un sito che non risponde, la firma, una richiesta non valida, l'estensione spenta, un
	// firewall) è un testo fisso con il contatto dell'assistenza, e il dettaglio va nel log di PHP.
	public static function error( WP_Error $error, string $site ): string {
		$status = (int) ( ( (array) $error->get_error_data() )['status'] ?? 0 );
		$code   = (string) $error->get_error_code();
		if ( $status && $status < 500 && str_starts_with( $code, 'barrio_' ) && ! in_array( $code, [ 'barrio_whatsapp_signature', 'barrio_whatsapp_invalid' ], true ) ) {
			return $error->get_error_message();
		}
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- per chi gestisce l'instradatore: il codice e il testo dell'errore, mai i messaggi dell'utente.
		error_log( sprintf( 'Barrio WhatsApp Router: %s answered %s %s: %s', $site, $status ?: 'nothing', $error->get_error_code(), $error->get_error_message() ) );
		$support = Meta::settings()['support'];
		return '' === $support
			? __( 'It did not work: try again in a few minutes. If it happens again, write to who manages the site.', 'barrio-whatsapp-router' )
			/* translators: %s: email address or link of the support */
			: sprintf( __( 'It did not work: try again in a few minutes. If it happens again, write to %s.', 'barrio-whatsapp-router' ), $support );
	}
}
