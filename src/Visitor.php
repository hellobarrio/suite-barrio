<?php

namespace BarrioSuite;

// Il limite per visitatore dei form e del chatbot: i tentativi di un IP in una finestra che parte dal primo.
final class Visitor {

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
	public static function limited( string $what, ?string $ip, int $limit, int $window ): bool {
		return $ip && $limit > 0 && self::window( $what, $ip, $window )[0] >= $limit;
	}

	public static function count( string $what, ?string $ip, int $window ): void {
		if ( $ip ) {
			[ $count, $ends ] = self::window( $what, $ip, $window );
			// La scadenza resta la fine della finestra: riscriverla a ogni tentativo terrebbe bloccato chi riprova.
			// ponytail: lettura e scrittura separate, una raffica in parallelo passa il limite; un contatore
			// atomico chiede un object cache.
			set_transient( self::key( $what, $ip ), [ $count + 1, $ends ], $ends - time() );
		}
	}

	/** @return array{int, int} I tentativi e la fine della finestra. */
	private static function window( string $what, string $ip, int $window ): array {
		$saved = get_transient( self::key( $what, $ip ) );
		return is_array( $saved ) && ( $saved[1] ?? 0 ) > time() ? [ (int) $saved[0], (int) $saved[1] ] : [ 0, time() + $window ];
	}

	// Privacy by default: nel transient c'è solo un hash dell'IP, che scade con la finestra.
	private static function key( string $what, string $ip ): string {
		return "barrio_rate_{$what}_" . hash_hmac( 'md5', $ip, wp_salt() );
	}
}
