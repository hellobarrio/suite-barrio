<?php

namespace BarrioSuite;

use WP_Error;

// I testi a pezzi e i loro vettori in int8: la memoria della chat degli Agenti AI e la conoscenza del Chatbot.
final class Vectors {

	// I vettori normalizzati si salvano in int8, ogni numero per SCALE: il coseno è il prodotto scalare diviso SCALE².
	private const SCALE = 127;

	// I caratteri di un pezzo: corto, dice una cosa sola, e dieci risultati restano pochi per il modello.
	private const CHUNK = 1000;

	/**
	 * Inizio e lunghezza, in caratteri, dei pezzi di un testo: al più CHUNK, tagliati a un a capo o a uno spazio nella
	 * loro seconda metà.
	 *
	 * @return list<array{int, int}>
	 */
	public static function chunks( string $text ): array {
		$chunks = [];
		$total  = mb_strlen( $text );
		for ( $start = 0; $start < $total; $start += $length ) {
			$length = min( self::CHUNK, $total - $start );
			if ( $start + $length < $total ) {
				$piece  = mb_substr( $text, $start, $length );
				$cut    = mb_strrpos( $piece, "\n", intdiv( self::CHUNK, 2 ) );
				$cut    = false === $cut ? mb_strrpos( $piece, ' ', intdiv( self::CHUNK, 2 ) ) : $cut;
				$length = false === $cut ? $length : $cut + 1;
			}
			$chunks[] = [ $start, $length ];
		}
		return $chunks;
	}

	// Il vettore di un testo dal modello degli embedding (Ai::embed()), in int8.
	public static function of( string $text, bool $query = false, string $title = '' ): string|WP_Error {
		$values = Ai::embed( $text, $query, $title );
		return is_wp_error( $values ) ? $values : self::int8( $values );
	}

	/**
	 * Un vettore normalizzato e in int8: ogni numero è tra -1 e 1, quindi tra -127 e 127 per SCALE.
	 *
	 * @param array<float> $values
	 */
	public static function int8( array $values ): string {
		$norm = sqrt( array_sum( array_map( static fn( float $value ): float => $value * $value, $values ) ) ) ?: 1.0;
		return pack( 'c*', ...array_map( static fn( float $value ): int => (int) round( $value / $norm * self::SCALE ), $values ) );
	}

	/**
	 * Il coseno tra la domanda, già spacchettata una volta per tutti i confronti, e un vettore salvato.
	 *
	 * @param array<int, int> $query unpack( 'c*', $vettore )
	 */
	public static function cosine( array $query, string $vector ): float {
		$dot = 0;
		foreach ( (array) unpack( 'c*', $vector ) as $i => $value ) {
			$dot += $query[ $i ] * $value;
		}
		return $dot / self::SCALE ** 2;
	}
}
