<?php

namespace BarrioSuite;

use BarrioSuite\Database\Db;
use DateTimeImmutable;
use DateTimeZone;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Limiti e consumi dell'AI, solo agli amministratori: le richieste a Google di ogni funzione e i loro token, per giorno
 * nel fuso del sito, nella tabella ai_usage del core. Un limite del mese per tutto il sito, generale, e uno facoltativo
 * per funzione, sulle sole richieste: ciò che parte da solo (automatic) si conta a parte e non si ferma mai. I token sono
 * solo statistiche: un costo dai prezzi di Google sarebbe una stima.
 * ponytail: i limiti sono solo mensili, quindi un abuso può consumarli in un giorno; un limite al giorno se succede.
 *
 * @phpstan-type Limits array{general: int, chatbot: int|null, chat: int|null, alt: int|null, seo: int|null}
 */
final class AiUsage {

	// Le funzioni, con il modulo che le ha.
	public const FEATURES = [
		'chatbot' => 'chatbot',
		'chat'    => 'agents',
		'alt'     => 'alt',
		'seo'     => 'seo',
	];

	public const CRON = 'barrio_ai_purge';

	private const OPTION = 'barrio_ai_limits';

	// null: vale solo il generale.
	private const DEFAULTS = [
		'general' => 2000,
		'chatbot' => 1000,
		'chat'    => null,
		'alt'     => null,
		'seo'     => null,
	];

	private const MAX = 1000000;

	public static function boot(): void {
		add_action( 'rest_api_init', [ self::class, 'register' ] );
		add_action( 'init', [ self::class, 'schedule' ] );
		add_action( self::CRON, [ self::class, 'purge' ] );
		add_action( self::CRON, [ Visitor::class, 'purge' ] );
		// Qui e non nel modulo: spento, le conversazioni già salvate resterebbero oltre i giorni scelti.
		add_action( self::CRON, [ Chatbot\Conversations::class, 'purge' ] );
		// Il JavaScript sa che le rotte ci sono.
		add_filter( 'barrio_admin_data', static fn( array $data ): array => $data + [ 'aiUsage' => true ] );
	}

	public static function register(): void {
		$admin = static fn(): bool => current_user_can( 'manage_options' );
		$date  = [
			'type'     => 'string',
			'pattern'  => '^\d{4}-\d{2}-\d{2}$',
			'required' => true,
		];
		$limit = [
			'type'    => 'integer',
			'minimum' => 1,
			'maximum' => self::MAX,
		];
		register_rest_route(
			'barrio/v1',
			'/ai/limits',
			[
				[
					'methods'             => 'GET',
					'callback'            => [ self::class, 'get' ],
					'permission_callback' => $admin,
				],
				[
					'methods'             => 'PUT',
					'callback'            => [ self::class, 'put' ],
					'permission_callback' => $admin,
					'args'                => [ 'general' => $limit ] + array_fill_keys( array_keys( self::FEATURES ), [ 'type' => [ 'integer', 'null' ] ] + $limit ),
				],
			]
		);
		register_rest_route(
			'barrio/v1',
			'/ai/usage',
			[
				'methods'             => 'GET',
				'callback'            => [ self::class, 'usage' ],
				'permission_callback' => $admin,
				'args'                => [
					'from' => $date,
					'to'   => $date,
				],
			]
		);
	}

	/** @return Limits */
	public static function limits(): array {
		/** @var Limits */
		return array_replace( self::DEFAULTS, array_intersect_key( (array) get_option( self::OPTION, [] ), self::DEFAULTS ) );
	}

	/** @return array<string, int> Le richieste del mese in corso, di ogni funzione. */
	public static function month(): array {
		global $wpdb;
		$month = array_fill_keys( array_keys( self::FEATURES ), 0 );
		foreach ( Db::rows( $wpdb->prepare( 'SELECT feature, SUM(requests) AS requests FROM %i WHERE day >= %s GROUP BY feature', Db::table( 'ai_usage' ), wp_date( 'Y-m-01' ) ) ) as $row ) {
			$month[ (string) $row['feature'] ] = (int) $row['requests'];
		}
		return $month;
	}

	// Con le richieste di tutte le funzioni al generale, o con le sue al suo limite; $mine: quelle già contate da chi
	// chiede (reserve()).
	public static function full( string $feature, int $mine = 0 ): bool {
		$limits = self::limits();
		$month  = self::month();
		return array_sum( $month ) - $mine >= $limits['general'] || ( null !== ( $limits[ $feature ] ?? null ) && $month[ $feature ] - $mine >= $limits[ $feature ] );
	}

	/**
	 * Conta una richiesta prima di farla, e la toglie se passa un limite: contate dopo, tante insieme lo passerebbero.
	 *
	 * @return string|null Il giorno in cui è contata, per spent(); null: un limite la ferma.
	 */
	public static function reserve( string $feature ): ?string {
		global $wpdb;
		if ( self::full( $feature ) ) {
			return null;
		}
		$day = (string) wp_date( 'Y-m-d' );
		self::count( $feature, 1, day: $day );
		if ( ! self::full( $feature, 1 ) ) {
			return $day;
		}
		Db::query( $wpdb->prepare( 'UPDATE %i SET requests = requests - 1 WHERE day = %s AND feature = %s', Db::table( 'ai_usage' ), $day, $feature ) );
		return null;
	}

	// I token di una richiesta contata da reserve() il giorno $day, e se è rimasta senza risposta.
	public static function spent( string $feature, string $day, int $input, int $output, bool $unanswered ): void {
		global $wpdb;
		Db::query( $wpdb->prepare( 'UPDATE %i SET unanswered = unanswered + %d, input_tokens = input_tokens + %d, output_tokens = output_tokens + %d WHERE day = %s AND feature = %s', Db::table( 'ai_usage' ), $unanswered, $input, $output, $day, $feature ) );
	}

	// L'errore di una richiesta che un limite ferma: della chat, dei testi alternativi e di SEO.
	public static function limited( string $feature ): ?WP_Error {
		return self::full( $feature ) ? new WP_Error( 'barrio_ai_limit', __( 'The AI requests of this month are used up: an administrator can raise the limits in Barrio → AI → Settings.', 'barrio-suite' ), [ 'status' => 429 ] ) : null;
	}

	// Atomico: due richieste insieme non perdono niente.
	public static function count( string $feature, int $requests, int $input = 0, int $output = 0, bool $automatic = false, ?string $day = null ): void {
		global $wpdb;
		$manual = $automatic ? 0 : $requests;
		$alone  = $automatic ? $requests : 0;
		Db::query( $wpdb->prepare( 'INSERT INTO %i (day, feature, requests, automatic, input_tokens, output_tokens) VALUES (%s, %s, %d, %d, %d, %d) ON DUPLICATE KEY UPDATE requests = requests + %d, automatic = automatic + %d, input_tokens = input_tokens + %d, output_tokens = output_tokens + %d', Db::table( 'ai_usage' ), $day ?? wp_date( 'Y-m-d' ), $feature, $manual, $alone, $input, $output, $manual, $alone, $input, $output ) );
	}

	// Su init, come WordPress per i suoi eventi: arriva anche agli altri siti di un multisite.
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time(), 'daily', self::CRON );
		}
	}

	public static function purge(): void {
		global $wpdb;
		Db::query( $wpdb->prepare( 'DELETE FROM %i WHERE day < %s', Db::table( 'ai_usage' ), current_datetime()->modify( '-13 months' )->format( 'Y-m-d' ) ) );
	}

	// I limiti, le richieste del mese, le funzioni dei moduli accesi e oggi, nel fuso del sito, per i periodi della pagina.
	public static function get(): WP_REST_Response {
		return new WP_REST_Response(
			[
				'limits'   => self::limits(),
				'month'    => self::month(),
				'features' => array_keys( array_filter( self::FEATURES, [ Modules::class, 'is_enabled' ] ) ),
				'today'    => wp_date( 'Y-m-d' ),
			]
		);
	}

	// Un limite assente resta com'è; null toglie quello di una funzione.
	public static function put( WP_REST_Request $request ): WP_REST_Response {
		$limits = array_map( static fn( mixed $limit ): ?int => null === $limit ? null : (int) $limit, array_intersect_key( $request->get_params(), self::DEFAULTS ) );
		update_option( self::OPTION, array_replace( self::limits(), $limits ), false );
		return self::get();
	}

	/**
	 * L'andamento da from a to, compresi: per funzione richieste, automatiche e token di ingresso e di
	 * uscita, un punto al giorno fino a 3 mesi, oltre uno al mese, con il suo primo giorno, come le Statistiche.
	 */
	public static function usage( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		global $wpdb;
		$utc  = new DateTimeZone( 'UTC' );
		$from = DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $request['from'], $utc );
		$to   = DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $request['to'], $utc );
		// Date che esistono (non 2026-02-30), in ordine; dopo 13 mesi la pulizia non lascia niente.
		if ( ! $from || ! $to || $from->format( 'Y-m-d' ) !== $request['from'] || $to->format( 'Y-m-d' ) !== $request['to'] || $from > $to || $from->diff( $to )->days > 400 ) {
			return new WP_Error( 'rest_invalid_param', __( 'Choose a start and an end date at most 400 days apart, the end not before the start.', 'barrio-suite' ), [ 'status' => 400 ] );
		}
		$features = array_keys( self::FEATURES );
		$monthly  = $from->diff( $to )->days > 92;
		$floor    = static fn( string $day ): string => $monthly ? substr( $day, 0, 8 ) . '01' : $day;
		$zero     = [
			'requests'  => 0,
			'automatic' => 0,
			'input'     => 0,
			'output'    => 0,
		];
		$sums     = [];
		foreach ( Db::rows( $wpdb->prepare( 'SELECT day, feature, requests, automatic, input_tokens, output_tokens FROM %i WHERE day BETWEEN %s AND %s', Db::table( 'ai_usage' ), $request['from'], $request['to'] ) ) as $row ) {
			$key                      = $floor( (string) $row['day'] );
			$feature                  = (string) $row['feature'];
			$point                    = $sums[ $key ][ $feature ] ?? $zero;
			$sums[ $key ][ $feature ] = [
				'requests'  => $point['requests'] + (int) $row['requests'],
				'automatic' => $point['automatic'] + (int) $row['automatic'],
				'input'     => $point['input'] + (int) $row['input_tokens'],
				'output'    => $point['output'] + (int) $row['output_tokens'],
			];
		}
		$points = [];
		for ( $date = new DateTimeImmutable( $floor( $request['from'] ), $utc ); $date <= $to; $date = $date->modify( $monthly ? '+1 month' : '+1 day' ) ) {
			$key      = $date->format( 'Y-m-d' );
			$points[] = [ 'date' => $key ] + array_map( static fn( string $feature ): array => $sums[ $key ][ $feature ] ?? $zero, array_combine( $features, $features ) );
		}
		return new WP_REST_Response(
			[
				'unit'   => $monthly ? 'month' : 'day',
				'points' => $points,
			]
		);
	}
}
