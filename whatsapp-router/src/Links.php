<?php

namespace BarrioWhatsappRouter;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * I numeri collegati agli utenti dei siti, uno per sito. Un collegamento parte da un sito, che chiede di mandare il
 * modello con Collega e Non sono io; il token del pulsante è legato all'utente (sha256 di "utente:token").
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- le tabelle dell'instradatore.
final class Links {

	public const UNLINK = '/scollega';

	public static function register(): void {
		$phone = [
			'type'    => 'string',
			'pattern' => '^\+[1-9][0-9]{6,14}$',
		];
		$user  = [
			'type'    => 'integer',
			'minimum' => 1,
		];
		register_rest_route(
			'barrio-whatsapp/v1',
			'/links',
			[
				[
					'methods'             => 'POST',
					'callback'            => [ self::class, 'create' ],
					'permission_callback' => [ Sites::class, 'verify' ],
					'args'                => [
						'phone' => $phone + [ 'required' => true ],
						'user'  => $user + [ 'required' => true ],
						'name'  => [
							'type'     => 'string',
							'required' => true,
						],
					],
				],
				[
					'methods'             => 'DELETE',
					'callback'            => [ self::class, 'delete' ],
					'permission_callback' => [ Sites::class, 'verify' ],
					'args'                => [
						'user' => $user,
						'all'  => [ 'type' => 'boolean' ],
					],
				],
			]
		);
	}

	// Il modello del collegamento, con il nome dell'utente e quello del sito. Il nome si salva con l'utente, per la
	// scheda Numeri. Risponde anche il numero da mostrare nel sito.
	public static function create( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		global $wpdb;
		$site  = (int) $request->get_header( 'X-Barrio-Site' );
		$phone = (string) $request['phone'];
		$user  = (int) $request['user'];
		// Meta rifiuta nei parametri dei modelli a capo, tabulazioni e più di 4 spazi di fila. Il nome lo sceglie l'utente, e
		// WhatsApp fa un link di ciò che gli somiglia: senza schema, e uno spazio dopo il punto di un dominio.
		$name  = mb_substr( trim( (string) preg_replace( [ '#\w+://#u', '/\.(?=\p{L}{2})/u', '/\s+/u' ], [ '', '. ', ' ' ], (string) $request['name'] ) ), 0, 60 );
		$row   = self::row( $site );
		$error = match ( true ) {
			'' === $name => [ 'hb_whatsapp_name', 'The name of the user is missing.', 400 ],
			// Un'attesa scaduta di un altro numero lascia il posto, e così la propria (Manda di nuovo). Il sito chiede solo
			// senza numeri: una riga collegata è uno scollegamento che non è arrivato, e il sito scollega tutto e riprova.
			$row && ( $row['linked_at'] || ( $row['phone'] !== $phone && strtotime( "{$row['expires_at']} UTC" ) >= time() ) ) => [ 'hb_whatsapp_taken', 'This site already has a number: linked, or another one waiting for Link.', 409 ],
			false !== get_transient( self::denied( $site, $phone ) ) => [ 'hb_whatsapp_denied', 'Who has this number said it is not them: it can be asked again after 30 days.', 429 ],
			default => null,
		};
		if ( $error ) {
			return new WP_Error( $error[0], $error[1], [ 'status' => $error[2] ] );
		}
		// Il numero è di tutti i clienti: pochi modelli al giorno per sito e per numero, contati solo se Meta li accetta.
		// ponytail: con richieste insieme il conteggio è approssimato, basta come freno.
		$now    = time();
		$counts = [];
		$limits = [
			"hb_whatsapp_limit_site_{$site}"     => 5,
			'hb_whatsapp_limit_' . md5( $phone ) => 3,
		];
		foreach ( $limits as $key => $limit ) {
			[ $count, $until ] = get_transient( $key ) ?: [ 0, $now + DAY_IN_SECONDS ];
			if ( $count >= $limit ) {
				return new WP_Error( 'hb_whatsapp_limit', 'Too many link messages for today.', [ 'status' => 429 ] );
			}
			$counts[ $key ] = [ $count + 1, $until ];
		}
		$token    = bin2hex( random_bytes( 16 ) );
		$template = Meta::template( $phone, [ $name, (string) ( Sites::find( $site )['name'] ?? '' ) ], [ "link:{$user}:{$token}", "deny:{$user}:{$token}" ] );
		if ( is_wp_error( $template ) ) {
			return $template;
		}
		foreach ( $counts as $key => $count ) {
			set_transient( $key, $count, max( 1, (int) $count[1] - $now ) );
		}
		$expires = time() + DAY_IN_SECONDS;
		$fields  = [
			'token_hash' => hash( 'sha256', "{$user}:{$token}" ),
			'expires_at' => gmdate( 'Y-m-d H:i:s', $expires ),
		];
		$owner   = [
			'phone'      => $phone,
			'user_id'    => $user,
			'user_name'  => $name,
			'wa_user_id' => null,
		];
		$saved   = $row
			? $wpdb->update( Schema::table( 'links' ), $fields + $owner, [ 'id' => $row['id'] ] )
			: $wpdb->insert( Schema::table( 'links' ), $fields + $owner + [ 'site_id' => $site ] );
		if ( false === $saved ) {
			return new WP_Error( 'hb_whatsapp_save', 'The link could not be saved.', [ 'status' => 500 ] );
		}
		return new WP_REST_Response(
			[
				'phone'   => $phone,
				'expires' => $expires,
				'number'  => Meta::settings()['phone'],
			],
			201
		);
	}

	// Un sito scollega il suo numero, di un utente o di chiunque sia: lo sa già, non lo si avvisa.
	public static function delete( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		global $wpdb;
		$where = array_filter(
			[
				'site_id' => (int) $request->get_header( 'X-Barrio-Site' ),
				'user_id' => $request['user'],
			]
		);
		if ( 1 === count( $where ) && ! $request['all'] ) {
			return new WP_Error( 'hb_whatsapp_invalid', 'user or all is required.', [ 'status' => 400 ] );
		}
		return new WP_REST_Response( [ 'unlinked' => (int) $wpdb->delete( Schema::table( 'links' ), $where ) ] );
	}

	/**
	 * Un messaggio che riguarda il collegamento: un tocco sul modello o /scollega.
	 *
	 * @param array<string, mixed> $message
	 */
	public static function handle( string $phone, array $message ): bool {
		$payload = (string) ( $message['button']['payload'] ?? '' );
		if ( 'button' === ( $message['type'] ?? '' ) && preg_match( '/^(link|deny):([1-9][0-9]*):([0-9a-f]{32})$/', $payload, $tap ) ) {
			self::tap( $phone, 'link' === $tap[1], (int) $tap[2], $tap[3] );
			return true;
		}
		return self::UNLINK === ( self::command( $message )[0] ?? '' ) && self::unlink( $phone );
	}

	/**
	 * Un comando scritto (Queue::FRESH, Queue::SWITCH o UNLINK, anche in maiuscolo o con uno spazio al posto del trattino)
	 * con il testo che segue, che ha solo Queue::SWITCH; null per il resto. Senza la barra vale solo scollega: "Nuova" può
	 * essere la risposta a una domanda della chat.
	 *
	 * @param array<string, mixed> $message
	 * @return array{string, string}|null
	 */
	public static function command( array $message ): ?array {
		$text = 'text' === ( $message['type'] ?? '' ) ? trim( (string) preg_replace( '/\s+/u', ' ', (string) ( $message['text']['body'] ?? '' ) ) ) : '';
		if ( ! preg_match( '/^(?:\/?(scollega)|\/(nuova)|\/cambia[ -]sito(?: (.+))?)$/iu', $text, $match, PREG_UNMATCHED_AS_NULL ) ) {
			return null;
		}
		return match ( true ) {
			null !== $match[1] => [ self::UNLINK, '' ],
			null !== $match[2] => [ Queue::FRESH, '' ],
			default            => [ Queue::SWITCH, (string) $match[3] ],
		};
	}

	// L'id di WhatsApp di un numero: cambia quando la persona cambia numero.
	public static function identify( string $phone, string $id ): void {
		global $wpdb;
		$wpdb->update( Schema::table( 'links' ), [ 'wa_user_id' => $id ], [ 'phone' => $phone ] );
	}

	public static function phone( string $id ): ?string {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( 'SELECT phone FROM %i WHERE wa_user_id = %s ORDER BY used_at DESC LIMIT 1', Schema::table( 'links' ), $id ) );
	}

	private static function denied( int $site, string $phone ): string {
		return "hb_whatsapp_denied_{$site}_" . md5( $phone );
	}

	// Il sito attivo è l'ultimo usato.
	public static function touch( int $id ): void {
		global $wpdb;
		$wpdb->update( Schema::table( 'links' ), [ 'used_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => $id ] );
	}

	// Dalla pagina dell'instradatore: il sito lo sa con unlinked.
	public static function remove( int $id ): bool {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT site_id, phone, user_id, linked_at FROM %i WHERE id = %d', Schema::table( 'links' ), $id ), ARRAY_A );
		if ( ! $row || ! $wpdb->delete( Schema::table( 'links' ), [ 'id' => $id ] ) ) {
			return false;
		}
		self::unlinked( (int) $row['site_id'], $row['phone'], (int) $row['user_id'] );
		return true;
	}

	// Il sito non ha più quell'utente, o non con quel numero: barrio_whatsapp_unlinked.
	public static function forget( int $site, string $phone, int $user ): void {
		global $wpdb;
		$wpdb->delete(
			Schema::table( 'links' ),
			[
				'site_id' => $site,
				'phone'   => $phone,
				'user_id' => $user,
			]
		);
	}

	private static function tap( string $phone, bool $link, int $user, string $token ): void {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE phone = %s AND token_hash = %s', Schema::table( 'links' ), $phone, hash( 'sha256', "{$user}:{$token}" ) ), ARRAY_A );
		if ( ! $row || strtotime( "{$row['expires_at']} UTC" ) < time() ) {
			Meta::text( $phone, __( 'This request is no longer valid. If you have already linked this number, just write here.', 'barrio-whatsapp-router' ) );
			return;
		}
		$id   = (int) $row['id'];
		$site = (int) $row['site_id'];
		$name = (string) ( Sites::find( $site )['name'] ?? '' );
		if ( ! $link ) {
			$wpdb->delete( Schema::table( 'links' ), [ 'id' => $id ] );
			set_transient( self::denied( $site, $phone ), 1, 30 * DAY_IN_SECONDS );
			self::unlinked( $site, $phone, $user );
			Meta::text( $phone, __( 'Fine, nothing has been linked. If someone asks again, you can ignore the message.', 'barrio-whatsapp-router' ) );
			return;
		}
		$now    = gmdate( 'Y-m-d H:i:s' );
		$saved  = $wpdb->update(
			Schema::table( 'links' ),
			[
				'linked_at'  => $now,
				'used_at'    => $now,
				'token_hash' => null,
				'expires_at' => null,
			],
			[ 'id' => $id ]
		);
		$linked = false === $saved ? new WP_Error( 'hb_whatsapp_save', 'The link could not be saved.' ) : Sites::call(
			$site,
			[
				'event' => 'linked',
				'phone' => $phone,
				'user'  => $user,
			]
		);
		if ( is_wp_error( $linked ) ) {
			$wpdb->update( Schema::table( 'links' ), array_diff_key( $row, [ 'id' => 0 ] ), [ 'id' => $id ] );
			Meta::text( $phone, Queue::error( $linked, $name ) );
			return;
		}
		Meta::text(
			$phone,
			/* translators: 1: name of the site, 2-4: the commands, which stay in Italian */
			sprintf( __( 'Linked to %1$s. Write here what you want to do on the site, as in the chat of the AI agents. Write %2$s to start a new conversation, %3$s to switch site, %4$s to unlink this number.', 'barrio-whatsapp-router' ), $name, Queue::FRESH, Queue::SWITCH, self::UNLINK )
		);
	}

	// /scollega: il sito attivo, poi il messaggio dice qual è ora quello attivo.
	private static function unlink( string $phone ): bool {
		global $wpdb;
		$links = self::linked( $phone );
		if ( ! $links ) {
			return false;
		}
		$wpdb->delete( Schema::table( 'links' ), [ 'id' => $links[0]['id'] ] );
		self::unlinked( $links[0]['site_id'], $phone, $links[0]['user_id'] );
		/* translators: %s: name of the site */
		$text = sprintf( __( 'This number is no longer linked to %s.', 'barrio-whatsapp-router' ), $links[0]['name'] );
		if ( isset( $links[1] ) ) {
			/* translators: %s: name of the site */
			$text .= ' ' . sprintf( __( 'Now you are writing to %s.', 'barrio-whatsapp-router' ), $links[1]['name'] );
		}
		Meta::text( $phone, $text );
		return true;
	}

	// Un avviso che non arriva non ferma lo scollegamento: il sito lo saprà al primo evento (barrio_whatsapp_unlinked).
	// 15 secondi e non i 120 di un passo della chat: un sito si elimina spesso proprio perché non risponde.
	private static function unlinked( int $site, string $phone, int $user ): void {
		Sites::call(
			$site,
			[
				'event' => 'unlinked',
				'phone' => $phone,
				'user'  => $user,
			],
			[],
			15
		);
	}

	/** @return list<array{id: int, site_id: int, user_id: int, name: string}> I collegamenti di un numero, dall'ultimo usato. */
	public static function linked( string $phone ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT l.id, l.site_id, l.user_id, s.name FROM %i l JOIN %i s ON s.id = l.site_id WHERE l.phone = %s AND l.linked_at IS NOT NULL ORDER BY l.used_at DESC, l.id DESC',
				Schema::table( 'links' ),
				Schema::table( 'sites' ),
				$phone
			),
			ARRAY_A
		);
		return array_values(
			array_map(
				static fn( array $row ): array => [
					'id'      => (int) $row['id'],
					'site_id' => (int) $row['site_id'],
					'user_id' => (int) $row['user_id'],
					'name'    => (string) $row['name'],
				],
				$rows
			)
		);
	}

	public static function waiting( string $phone ): bool {
		global $wpdb;
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE phone = %s AND linked_at IS NULL AND expires_at >= %s LIMIT 1', Schema::table( 'links' ), $phone, gmdate( 'Y-m-d H:i:s' ) ) );
	}

	/** @return array<string, string|null>|null */
	private static function row( int $site ): ?array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE site_id = %d', Schema::table( 'links' ), $site ), ARRAY_A );
	}
}
