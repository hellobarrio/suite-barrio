<?php

namespace BarrioSuite\Chatbot;

use BarrioSuite\Database\Db;

/**
 * I contatori del chatbot, una riga per giorno nel fuso del sito, e i tetti del mese, che sono la somma dei suoi giorni.
 *
 * @phpstan-import-type Settings from Module
 */
final class Usage {

	// La pulizia di ogni giorno, anche delle conversazioni salvate.
	public const CRON = 'barrio_chatbot_purge';

	/** @return array{messages: int, unanswered: int, input_tokens: int, output_tokens: int} Il mese in corso. */
	public static function month(): array {
		global $wpdb;
		$row = Db::rows( $wpdb->prepare( 'SELECT SUM(messages) AS messages, SUM(unanswered) AS unanswered, SUM(input_tokens) AS input_tokens, SUM(output_tokens) AS output_tokens FROM %i WHERE day >= %s', Db::table( 'chatbot_usage' ), wp_date( 'Y-m-01' ) ) )[0] ?? [];
		return [
			'messages'      => (int) ( $row['messages'] ?? 0 ),
			'unanswered'    => (int) ( $row['unanswered'] ?? 0 ),
			'input_tokens'  => (int) ( $row['input_tokens'] ?? 0 ),
			'output_tokens' => (int) ( $row['output_tokens'] ?? 0 ),
		];
	}

	/**
	 * Se un tetto del mese ferma il chatbot: i messaggi o, con un budget, il costo dei token ai prezzi per milione.
	 * ponytail: il tetto è solo mensile, quindi un abuso può consumarlo in un giorno; un tetto al giorno se succede.
	 *
	 * @param Settings $settings
	 */
	public static function full( array $settings ): bool {
		$month = self::month();
		$cost  = ( $month['input_tokens'] * $settings['price_input'] + $month['output_tokens'] * $settings['price_output'] ) / 1000000;
		return $month['messages'] >= $settings['monthly_messages'] || ( $settings['budget'] > 0 && $cost >= $settings['budget'] );
	}

	// Un messaggio arrivato a Google, con i token della risposta. Atomico: due risposte insieme non perdono niente.
	public static function count( bool $unanswered, int $input, int $output ): void {
		global $wpdb;
		Db::query( $wpdb->prepare( 'INSERT INTO %i (day, messages, unanswered, input_tokens, output_tokens) VALUES (%s, 1, %d, %d, %d) ON DUPLICATE KEY UPDATE messages = messages + 1, unanswered = unanswered + %d, input_tokens = input_tokens + %d, output_tokens = output_tokens + %d', Db::table( 'chatbot_usage' ), wp_date( 'Y-m-d' ), $unanswered, $input, $output, $unanswered, $input, $output ) );
	}

	// Su init, come WordPress per i suoi eventi: arriva anche agli altri siti di un multisite.
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time(), 'daily', self::CRON );
		}
	}

	public static function purge(): void {
		global $wpdb;
		Db::query( $wpdb->prepare( 'DELETE FROM %i WHERE day < %s', Db::table( 'chatbot_usage' ), current_datetime()->modify( '-13 months' )->format( 'Y-m-d' ) ) );
	}
}
