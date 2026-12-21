<?php

namespace BarrioSuite\Chatbot;

use BarrioSuite\Database\Db;
use BarrioSuite\I18n;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

// Le conversazioni dei visitatori, solo con Salva le conversazioni: domande e risposte, senza niente che dica chi ha scritto.
final class Conversations {

	// Le colonne su cui si ordina l'elenco: la data dell'ultimo messaggio, la prima domanda, i messaggi, senza risposta.
	private const SORT = [
		'updated_at' => 'updated_at',
		'question'   => "JSON_UNQUOTE(JSON_EXTRACT(messages, '$[0].text'))",
		'questions'  => 'JSON_LENGTH(messages)',
		'unanswered' => 'unanswered',
		'lang'       => 'lang',
	];

	private const PER_PAGE = 20;

	// Le domande senza risposta date agli agenti AI, sotto il limite di claude.ai per il risultato di uno strumento.
	private const QUESTIONS = 100;

	public static function register(): void {
		register_rest_route(
			'barrio/v1',
			'/chatbot/conversations',
			[
				[
					'methods'             => 'GET',
					'callback'            => [ self::class, 'list' ],
					'permission_callback' => [ Module::class, 'can' ],
					'args'                => [
						'search'     => [
							'type'    => 'string',
							'default' => '',
						],
						// Solo quelle con almeno una domanda senza risposta.
						'unanswered' => [
							'type'    => 'boolean',
							'default' => false,
						],
						'lang'       => [
							'type' => 'string',
							'enum' => I18n::languages(),
						],
						'sort'       => [
							'type'    => 'string',
							'enum'    => array_keys( self::SORT ),
							'default' => 'updated_at',
						],
						'order'      => [
							'type'    => 'string',
							'enum'    => [ 'asc', 'desc' ],
							'default' => 'desc',
						],
						'page'       => [
							'type'    => 'integer',
							'minimum' => 1,
							'default' => 1,
						],
					],
				],
				[
					'methods'             => 'DELETE',
					'callback'            => [ self::class, 'delete' ],
					'permission_callback' => [ Module::class, 'can' ],
					'args'                => [
						'ids' => [
							'type'     => 'array',
							'items'    => [ 'type' => 'integer' ],
							'minItems' => 1,
							'required' => true,
						],
					],
				],
			]
		);
		register_rest_route(
			'barrio/v1',
			'/chatbot/conversations/(?P<id>\d+)',
			[
				'methods'             => 'GET',
				'callback'            => [ self::class, 'get' ],
				'permission_callback' => [ Module::class, 'can' ],
				'args'                => [ 'id' => [ 'type' => 'integer' ] ],
			]
		);
		$day = [
			'type'    => 'string',
			'pattern' => '^\d{4}-\d{2}-\d{2}$',
		];
		// Per gli agenti AI (Abilities), che non leggono le conversazioni una a una.
		register_rest_route(
			'barrio/v1',
			'/chatbot/unanswered',
			[
				'methods'             => 'GET',
				'callback'            => [ self::class, 'unanswered' ],
				'permission_callback' => [ Module::class, 'can' ],
				'args'                => [
					'from' => $day + [ 'description' => __( 'The first day, like 2026-11-01, in the time zone of the site. Without it, the first day of this month.', 'barrio-suite' ) ],
					'to'   => $day + [ 'description' => __( 'The last day, like 2026-11-30. Without it, today.', 'barrio-suite' ) ],
				],
			]
		);
	}

	/**
	 * Le domande senza risposta di un periodo, le più recenti per prime, ognuna con quella prima, che può spiegarla
	 * ("e il sabato?"), e i contatori dei giorni del periodo, che ci sono anche senza Salva le conversazioni. Il giorno
	 * è quello dell'ultimo messaggio della conversazione: i messaggi non hanno una data loro. Ogni conversazione letta
	 * ha almeno una domanda senza risposta: le prime QUESTIONS bastano per le prime QUESTIONS domande.
	 */
	public static function unanswered( WP_REST_Request $request ): WP_REST_Response {
		global $wpdb;
		$from      = (string) ( $request['from'] ?? wp_date( 'Y-m-01' ) );
		$to        = (string) ( $request['to'] ?? wp_date( 'Y-m-d' ) );
		$counts    = Db::rows( $wpdb->prepare( "SELECT COALESCE(SUM(requests), 0) AS messages, COALESCE(SUM(unanswered), 0) AS unanswered FROM %i WHERE feature = 'chatbot' AND day BETWEEN %s AND %s", Db::table( 'ai_usage' ), $from, $to ) )[0];
		$where     = $wpdb->prepare( 'FROM %i WHERE unanswered > 0 AND updated_at BETWEEN %s AND %s', Db::table( 'chatbot_conversations' ), get_gmt_from_date( "{$from} 00:00:00" ), get_gmt_from_date( "{$to} 23:59:59" ) );
		$rows      = Db::rows( "SELECT id, lang, messages, updated_at {$where}" . $wpdb->prepare( ' ORDER BY updated_at DESC, id DESC LIMIT %d', self::QUESTIONS ) );
		$questions = [];
		foreach ( $rows as $row ) {
			$messages = (array) json_decode( (string) $row['messages'], true );
			// Domanda e risposta si alternano: prima di una risposta c'è la sua domanda, e due prima quella di prima.
			foreach ( $messages as $i => $message ) {
				if ( 'unknown' === ( $message['type'] ?? '' ) ) {
					$questions[] = [
						'conversation' => (int) $row['id'],
						'date'         => self::date( (string) $row['updated_at'] ),
						'lang'         => (string) $row['lang'],
						'question'     => (string) ( $messages[ $i - 1 ]['text'] ?? '' ),
						'before'       => (string) ( $messages[ $i - 3 ]['text'] ?? '' ),
					];
				}
			}
		}
		return new WP_REST_Response(
			[
				'messages'   => (int) $counts['messages'],
				'unanswered' => (int) $counts['unanswered'],
				'saving'     => Module::settings()['save_conversations'],
				'total'      => (int) Db::var( "SELECT COALESCE(SUM(unanswered), 0) {$where}" ),
				'questions'  => array_slice( $questions, 0, self::QUESTIONS ),
			]
		);
	}

	/**
	 * Una pagina dell'elenco, con la prima domanda, quante domande e quante senza risposta, quante sono in tutto con e
	 * senza il filtro delle domande senza risposta e se si salvano. La ricerca guarda i testi dei messaggi, non le chiavi
	 * del JSON.
	 */
	public static function list( WP_REST_Request $request ): WP_REST_Response {
		global $wpdb;
		$table = Db::table( 'chatbot_conversations' );
		$where = '1 = 1';
		if ( null !== $request['lang'] ) {
			$where .= $wpdb->prepare( ' AND lang = %s', $request['lang'] );
		}
		$search = mb_strtolower( trim( (string) $request['search'] ) );
		if ( '' !== $search ) {
			// LOWER: JSON_SEARCH distingue le maiuscole.
			$where .= $wpdb->prepare( " AND JSON_SEARCH(LOWER(messages), 'one', %s, NULL, '$[*].text') IS NOT NULL", '%' . $wpdb->esc_like( $search ) . '%' );
		}
		$counts = Db::rows( $wpdb->prepare( 'SELECT COUNT(*) AS total, COALESCE(SUM(unanswered > 0), 0) AS unanswered FROM %i', $table ) . " WHERE {$where}" )[0];
		if ( $request['unanswered'] ) {
			$where .= ' AND unanswered > 0';
		}
		$total     = (int) Db::var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) . " WHERE {$where}" );
		$page      = min( (int) $request['page'], max( 1, (int) ceil( $total / self::PER_PAGE ) ) );
		$direction = 'asc' === $request['order'] ? 'ASC' : 'DESC';
		$order     = ( self::SORT[ $request['sort'] ] ?? self::SORT['updated_at'] ) . " {$direction}, id {$direction}";
		$rows      = Db::rows( $wpdb->prepare( "SELECT id, lang, unanswered, updated_at, JSON_LENGTH(messages) AS messages, JSON_UNQUOTE(JSON_EXTRACT(messages, '$[0].text')) AS question FROM %i", $table ) . " WHERE {$where} ORDER BY {$order}" . $wpdb->prepare( ' LIMIT %d OFFSET %d', self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE ) );
		return new WP_REST_Response(
			[
				'rows'   => array_map(
					static fn( array $row ): array => [
						'id'         => (int) $row['id'],
						'lang'       => (string) $row['lang'],
						'question'   => (string) $row['question'],
						// Una domanda e la sua risposta.
						'questions'  => intdiv( (int) $row['messages'], 2 ),
						'unanswered' => (int) $row['unanswered'],
						'date'       => self::date( (string) $row['updated_at'] ),
					],
					$rows
				),
				'total'  => $total,
				'counts' => [
					'all'        => (int) $counts['total'],
					'unanswered' => (int) $counts['unanswered'],
				],
				// Spenta, quelle salvate prima restano fino alla pulizia.
				'saving' => Module::settings()['save_conversations'],
			]
		);
	}

	public static function get( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		global $wpdb;
		$row = Db::rows( $wpdb->prepare( 'SELECT id, lang, messages, updated_at FROM %i WHERE id = %d', Db::table( 'chatbot_conversations' ), $request['id'] ) )[0] ?? null;
		if ( null === $row ) {
			return new WP_Error( 'barrio_chatbot_not_found', __( 'Conversation not found.', 'barrio-suite' ), [ 'status' => 404 ] );
		}
		return new WP_REST_Response(
			[
				'id'       => (int) $row['id'],
				'lang'     => (string) $row['lang'],
				'date'     => self::date( (string) $row['updated_at'] ),
				'messages' => json_decode( (string) $row['messages'], true ),
			]
		);
	}

	public static function delete( WP_REST_Request $request ): WP_REST_Response {
		global $wpdb;
		$ids = array_map( 'intval', (array) $request['ids'] );
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- un %d per ogni id.
		$count = Db::query( $wpdb->prepare( 'DELETE FROM %i WHERE id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', Db::table( 'chatbot_conversations' ), ...$ids ) );
		return new WP_REST_Response( [ 'count' => $count ] );
	}

	/**
	 * Aggiunge i messaggi alla conversazione $token, o li mette in una nuova, con un token nuovo, se non c'è: un token
	 * scritto dal browser non sceglie la riga.
	 *
	 * @param list<array<string, mixed>> $messages
	 * @return string Il token della conversazione.
	 */
	public static function save( string $token, string $lang, array $messages, bool $unanswered ): string {
		global $wpdb;
		$table = Db::table( 'chatbot_conversations' );
		$now   = gmdate( 'Y-m-d H:i:s' );
		$json  = (string) wp_json_encode( $messages );
		if ( '' !== $token && Db::query( $wpdb->prepare( 'UPDATE %i SET messages = JSON_MERGE_PRESERVE(messages, %s), unanswered = unanswered + %d, updated_at = %s WHERE token = %s', $table, $json, $unanswered, $now, $token ) ) ) {
			return $token;
		}
		$token = bin2hex( random_bytes( 16 ) );
		Db::insert(
			$table,
			[
				'token'      => $token,
				'lang'       => $lang,
				'messages'   => $json,
				'unanswered' => (int) $unanswered,
				'created_at' => $now,
				'updated_at' => $now,
			]
		);
		return $token;
	}

	// Dopo i giorni scelti dall'ultimo messaggio; con 0 restano finché non si eliminano.
	public static function purge(): void {
		global $wpdb;
		$days = Module::settings()['retention_days'];
		if ( $days > 0 ) {
			Db::query( $wpdb->prepare( 'DELETE FROM %i WHERE updated_at < %s', Db::table( 'chatbot_conversations' ), gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) );
		}
	}

	// L'ultimo messaggio, nel formato delle date del sito.
	private static function date( string $utc ): string {
		return (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( "{$utc} UTC" ) );
	}
}
