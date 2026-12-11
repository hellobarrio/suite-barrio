<?php

namespace BarrioSuite\Agents;

use BarrioSuite\Ai;
use BarrioSuite\Database\Db;
use WP_Error;

/**
 * La memoria della chat: i messaggi di testo dell'utente e del modello, a pezzi, con il loro embedding, in cui la chat
 * cerca per significato a ogni messaggio, e il modello quando vuole (Cerca nelle conversazioni). Una riga per pezzo,
 * legata alla conversazione: se ne va con lei. Il testo resta nella conversazione: la riga ne ha la posizione
 * (docs/database.md).
 */
final class Embeddings {

	public const CRON = 'barrio_agents_embed';

	// I caratteri di un pezzo: corto, dice una cosa sola, e dieci risultati restano pochi per il modello.
	private const CHUNK = 1000;

	// I vettori che si calcolano al più in una volta, da WP-Cron o prima di una ricerca: una richiesta ciascuno.
	private const BATCH = 20;

	private const RESULTS = 10;

	// I pezzi che la memoria automatica dà con un messaggio: restano nella conversazione, e vanno a Google a ogni passo.
	private const MEMORY = 5;

	// Le parole che un messaggio deve avere per i suoi pezzi e per la memoria automatica: con una o due ("sì", "ok",
	// "pubblicalo", "va bene", o "File allegati" di una foto senza didascalia da WhatsApp) si risponde alla conversazione
	// in corso, e nella ricerca sarebbero rumore.
	private const WORDS = 3;

	// Il coseno sotto cui un pezzo non c'entra con la ricerca.
	private const THRESHOLD = 0.67;

	// Quello della memoria automatica, che nessuno ha chiesto: sulle domande vere il rumore arrivava a 0,76 (quasi sempre
	// sotto 0,72), i ricordi veri partivano da 0,77.
	private const RECALL = 0.75;

	// I vettori normalizzati si salvano in int8, ogni numero per SCALE: il coseno è il prodotto scalare diviso SCALE².
	private const SCALE = 127;

	/**
	 * I pezzi dei messaggi di testo dell'utente e del modello da $first in poi, tranne i troppo corti, scritti in $date,
	 * come righe senza vettore: lo calcola WP-Cron subito dopo, per non rallentare la chat, o la ricerca, se manca ancora.
	 *
	 * @param array<int, array<string, mixed>> $messages
	 */
	public static function add( int $chat, array $messages, int $first, string $date ): void {
		$added = false;
		foreach ( array_slice( $messages, $first, null, true ) as $index => $message ) {
			$text = (string) ( $message['text'] ?? '' );
			if ( ! in_array( $message['role'] ?? null, [ 'user', 'model' ], true ) || self::short( $text ) ) {
				continue;
			}
			foreach ( self::chunks( $text ) as [ $start, $length ] ) {
				Db::insert(
					Db::table( 'agents_embeddings' ),
					[
						'chat_id'    => $chat,
						'message'    => $index,
						'start'      => $start,
						'length'     => $length,
						'created_at' => $date,
					]
				);
				$added = true;
			}
		}
		if ( $added && ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_single_event( time(), self::CRON );
		}
	}

	public static function short( string $text ): bool {
		return preg_match_all( '/[\p{L}\p{N}]+/u', $text ) < self::WORDS;
	}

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

	// Un altro modello in Barrio → Impostazioni: i vettori dell'altro si ricalcolano in background.
	public static function changed(): void {
		global $wpdb;
		if ( ! wp_next_scheduled( self::CRON ) && Db::var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE model <> %s LIMIT 1', Db::table( 'agents_embeddings' ), Ai::embedding() ) ) ) {
			wp_schedule_single_event( time(), self::CRON );
		}
	}

	// WP-Cron: se restano vettori da calcolare, un altro giro.
	public static function cron(): void {
		if ( self::embed() ) {
			wp_schedule_single_event( time(), self::CRON );
		}
	}

	/**
	 * Calcola fino a BATCH vettori che mancano, o di un altro modello, dai più recenti: di tutti, o di un utente senza la
	 * conversazione $skip. Al primo errore si ferma: gli altri restano per dopo.
	 *
	 * @return bool Se ne possono mancare altri.
	 */
	public static function embed( int $user = 0, int $skip = 0 ): bool {
		global $wpdb;
		$model    = Ai::embedding();
		$table    = Db::table( 'agents_embeddings' );
		$chats    = Db::table( 'agents_chats' );
		$rows     = Db::rows(
			$wpdb->prepare(
				'SELECT e.id, e.chat_id, e.message, e.start, e.length FROM %i e JOIN %i c ON c.id = e.chat_id WHERE (e.model IS NULL OR e.model <> %s) AND (%d = 0 OR c.user_id = %d) AND c.id <> %d ORDER BY e.id DESC LIMIT %d',
				$table,
				$chats,
				$model,
				$user,
				$user,
				$skip,
				self::BATCH
			)
		);
		$messages = [];
		foreach ( $rows as $row ) {
			$messages[ $row['chat_id'] ] ??= (array) json_decode( (string) Db::var( $wpdb->prepare( 'SELECT messages FROM %i WHERE id = %d', $chats, $row['chat_id'] ) ), true );
			$text                          = mb_substr( (string) ( $messages[ $row['chat_id'] ][ (int) $row['message'] ]['text'] ?? '' ), (int) $row['start'], (int) $row['length'] );
			$vector                        = '' === trim( $text ) ? null : self::vector( $text );
			if ( is_wp_error( $vector ) ) {
				return false;
			}
			if ( null === $vector ) {
				Db::query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %d', $table, $row['id'] ) );
				continue;
			}
			Db::update(
				$table,
				[
					'model'     => $model,
					'embedding' => $vector,
				],
				[ 'id' => (int) $row['id'] ]
			);
		}
		return self::BATCH === count( $rows );
	}

	/**
	 * Fino a RESULTS pezzi delle conversazioni dell'utente corrente, dei due canali, tranne quella in corso ($current,
	 * che il modello ha già tutta), più vicini per significato a $query sopra THRESHOLD, scritti tra $from e $to (Y-m-d
	 * nel fuso del sito, inclusi, facoltativi). Prima calcola i vettori che mancano, fino a BATCH. La memoria automatica
	 * ($memory) ne vuole MEMORY sopra RECALL e non aspetta quelli che mancano: li calcola WP-Cron dopo ogni passo.
	 *
	 * @return list<array{date: string, chat: int, title: string, channel: string, role: string, text: string}>|WP_Error
	 */
	public static function search( string $query, string $from, string $to, int $current, bool $memory = false ): array|WP_Error {
		global $wpdb;
		$vector = self::vector( $query, true );
		if ( is_wp_error( $vector ) ) {
			return $vector;
		}
		if ( ! $memory ) {
			self::embed( get_current_user_id(), $current );
		}
		$wanted = (array) unpack( 'c*', $vector );
		$min    = ( $memory ? self::RECALL : self::THRESHOLD ) * self::SCALE ** 2;
		$hits   = [];
		$last   = 0;
		// ponytail: il coseno con ogni vettore dell'utente in PHP, a blocchi di 1000 righe: regge le decine di migliaia
		// di pezzi di 90 giorni di un utente in qualche secondo. Oltre, un database con i vettori e un indice.
		do {
			$rows = Db::rows(
				$wpdb->prepare(
					'SELECT e.id, e.chat_id, c.title, c.channel, e.message, e.start, e.length, e.created_at, e.embedding FROM %i e JOIN %i c ON c.id = e.chat_id WHERE c.user_id = %d AND c.id <> %d AND e.model = %s AND e.created_at BETWEEN %s AND %s AND e.id > %d ORDER BY e.id LIMIT 1000',
					Db::table( 'agents_embeddings' ),
					Db::table( 'agents_chats' ),
					get_current_user_id(),
					$current,
					Ai::embedding(),
					'' === $from ? '1000-01-01' : get_gmt_from_date( "{$from} 00:00:00" ),
					'' === $to ? '9999-12-31' : get_gmt_from_date( "{$to} 23:59:59" ),
					$last
				)
			);
			$read = count( $rows );
			foreach ( $rows as $row ) {
				$score = 0;
				foreach ( (array) unpack( 'c*', (string) $row['embedding'] ) as $i => $value ) {
					$score += $wanted[ $i ] * $value;
				}
				if ( $score >= $min ) {
					$hits[] = [ 'score' => $score ] + array_diff_key( $row, [ 'embedding' => true ] );
				}
				$last = (int) $row['id'];
			}
		} while ( 1000 === $read );
		usort( $hits, static fn( array $a, array $b ): int => $b['score'] <=> $a['score'] );
		$results  = [];
		$messages = [];
		foreach ( array_slice( $hits, 0, $memory ? self::MEMORY : self::RESULTS ) as $hit ) {
			$chat                = (int) $hit['chat_id'];
			$messages[ $chat ] ??= (array) json_decode( (string) Db::var( $wpdb->prepare( 'SELECT messages FROM %i WHERE id = %d', Db::table( 'agents_chats' ), $chat ) ), true );
			$message             = $messages[ $chat ][ (int) $hit['message'] ] ?? [];
			$results[]           = [
				'date'    => (string) wp_date( 'Y-m-d H:i', (int) strtotime( "{$hit['created_at']} UTC" ) ),
				'chat'    => $chat,
				'title'   => (string) $hit['title'],
				'channel' => (string) $hit['channel'],
				'role'    => (string) ( $message['role'] ?? '' ),
				'text'    => trim( mb_substr( (string) ( $message['text'] ?? '' ), (int) $hit['start'], (int) $hit['length'] ) ),
			];
		}
		return $results;
	}

	private static function vector( string $text, bool $query = false ): string|WP_Error {
		$values = Ai::embed( $text, $query );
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
}
