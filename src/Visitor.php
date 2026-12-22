<?php

namespace BarrioSuite;

use BarrioSuite\Database\Db;

// Il limite per visitatore dei form e del chatbot: i tentativi di un IP in una finestra che parte dal primo.
final class Visitor {

	// La finestra e i tentativi stanno nello stesso numero: i secondi della sua fine per STEP, più quanti sono.
	private const STEP = 1000000;

	/**
	 * L'IP di chi visita, solo per i limiti: non si salva. Null per chi scrive almeno un tipo di contenuto, come un
	 * frontend headless con la sua application password, che ha lo stesso IP per tutti i visitatori. Di un IPv6 il /64:
	 * chi ne ha uno cambia indirizzo quando vuole.
	 */
	public static function ip(): ?string {
		if ( Roles::writes() || ! isset( $_SERVER['REMOTE_ADDR'] ) ) {
			return null;
		}
		$ip = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );
		// Un IPv4 scritto come IPv6 (::ffff:1.2.3.4) resta com'è.
		$v6 = ! str_contains( $ip, '.' ) && filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 );
		return $v6 ? (string) inet_ntop( substr( (string) inet_pton( $ip ), 0, 8 ) . str_repeat( "\0", 8 ) ) : $ip;
	}

	// Se $ip ha già fatto $limit tentativi di $what nella finestra. Senza IP o con $limit 0 nessun limite.
	public static function limited( string $what, ?string $ip, int $limit ): bool {
		return $ip && $limit > 0 && self::attempts( self::name( $what, $ip ) ) >= $limit;
	}

	/**
	 * Conta un tentativo, in una scrittura sola: due richieste insieme non ne perdono uno. La fine della finestra resta
	 * quella del primo: spostarla a ogni tentativo terrebbe bloccato chi riprova.
	 *
	 * @return int I tentativi nella finestra, con questo; 0 senza IP.
	 */
	public static function count( string $what, ?string $ip, int $window ): int {
		global $wpdb;
		if ( ! $ip ) {
			return 0;
		}
		$name = self::name( $what, $ip );
		$now  = time();
		// Non ON DUPLICATE KEY UPDATE: con le due chiavi di wp_options, tante richieste insieme possono bloccarsi a vicenda.
		Db::query( $wpdb->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, '0', 'off')", $wpdb->options, $name ) );
		Db::query( $wpdb->prepare( 'UPDATE %i SET option_value = LAST_INSERT_ID(IF(CAST(option_value AS UNSIGNED) < %d, %d, CAST(option_value AS UNSIGNED) + 1)) WHERE option_name = %s', $wpdb->options, $now * self::STEP, ( $now + $window ) * self::STEP + 1, $name ) );
		// Il valore scritto da questa richiesta, non da un'altra subito dopo.
		return (int) Db::var( 'SELECT LAST_INSERT_ID()' ) % self::STEP;
	}

	// Ogni giorno, le finestre finite.
	public static function purge(): void {
		global $wpdb;
		Db::query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d', $wpdb->options, $wpdb->esc_like( 'barrio_rate_' ) . '%', time() * self::STEP ) );
	}

	// Dal database e non da get_option(), che tiene in memoria il valore di prima.
	private static function attempts( string $name ): int {
		global $wpdb;
		$saved = (int) Db::var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $name ) );
		return $saved > time() * self::STEP ? $saved % self::STEP : 0;
	}

	// Privacy by default: nel database c'è solo un hash dell'IP, che va via quando la finestra è finita.
	private static function name( string $what, string $ip ): string {
		return "barrio_rate_{$what}_" . hash_hmac( 'md5', $ip, wp_salt() );
	}
}
