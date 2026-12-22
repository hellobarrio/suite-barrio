<?php

namespace BarrioSuite\Chatbot;

use BarrioSuite\Database\Db;

/**
 * I messaggi del chatbot sono nella tabella ai_usage del core (AiUsage), con quelli senza risposta, che sono solo suoi.
 */
final class Usage {

	// Ogni giorno: il confronto dei documenti collegati con i loro file, e le fonti con un errore che si riprovano. Il
	// nome è di quando toglieva anche le conversazioni, che ora toglie il core (AiUsage::CRON), anche a modulo spento.
	public const CRON = 'barrio_chatbot_purge';

	// Le domande senza risposta del mese in corso, per la Bacheca.
	public static function unanswered(): int {
		global $wpdb;
		return (int) Db::var( $wpdb->prepare( "SELECT SUM(unanswered) FROM %i WHERE feature = 'chatbot' AND day >= %s", Db::table( 'ai_usage' ), wp_date( 'Y-m-01' ) ) );
	}

	// Su init, come WordPress per i suoi eventi: arriva anche agli altri siti di un multisite.
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time(), 'daily', self::CRON );
		}
	}
}
