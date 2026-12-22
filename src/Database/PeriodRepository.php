<?php

namespace BarrioSuite\Database;

use BarrioSuite\Period;
use WP_Error;

/**
 * Ciò che hanno in comune i Repository di popup e banner: la tabella NAME con is_enabled, starts_at ed ends_at, i testi
 * per lingua in NAME_i18n (in CASCADE) e gli accesi in un transient letto nel sito. Ogni scrittura lo svuota e fa
 * partire barrio_{NAME}_changed. La classe dà NAME, LIVE, hydrate(), save() e not_found().
 *
 * @template T of array{id: int, is_enabled: bool, starts_at: string|null, ends_at: string|null}
 */
trait PeriodRepository {

	/** @return T|null */
	public static function get( int $id ): ?array {
		global $wpdb;
		return self::hydrate( Db::rows( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Db::table( self::NAME ), $id ) ) )[0] ?? null;
	}

	/** @return list<T> I più recenti per primi. */
	public static function all(): array {
		global $wpdb;
		return self::hydrate( Db::rows( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC', Db::table( self::NAME ) ) ) );
	}

	/**
	 * Gli accesi non scaduti, i più recenti per primi: quelli che il sito può mostrare. Nel transient senza scadenza,
	 * così nel sito non c'è nessuna query, con la versione del plugin: dopo un aggiornamento che cambia la forma delle
	 * righe si rileggono. E con la revisione letta prima della SELECT: una scrittura che cade tra la SELECT e
	 * set_transient() la cambia, e queste righe, già vecchie, valgono solo per questa richiesta.
	 *
	 * @return list<T>
	 */
	public static function live(): array {
		$version = BARRIO_SUITE_VERSION . '|' . get_option( self::revision() );
		$live    = get_transient( self::LIVE );
		if ( is_array( $live ) && ( $live['version'] ?? null ) === $version ) {
			/** @var list<T> */
			return $live['rows'];
		}
		global $wpdb;
		$rows = self::hydrate( Db::rows( $wpdb->prepare( 'SELECT * FROM %i WHERE is_enabled = 1 AND (ends_at IS NULL OR ends_at > %s) ORDER BY id DESC', Db::table( self::NAME ), gmdate( 'Y-m-d H:i:s' ) ) ) );
		set_transient(
			self::LIVE,
			[
				'version' => $version,
				'rows'    => $rows,
			]
		);
		return $rows;
	}

	/**
	 * Quello del sito adesso: tra gli accesi nel loro periodo il più recente, così una promozione creata dopo vince su
	 * quella di sempre.
	 *
	 * @return T|null
	 */
	public static function shown(): ?array {
		foreach ( self::live() as $item ) {
			if ( 'active' === self::status( $item ) ) {
				return $item;
			}
		}
		return null;
	}

	/**
	 * @param T $item
	 * @return 'off'|'scheduled'|'active'|'expired'
	 */
	public static function status( array $item ): string {
		return Period::status( $item['is_enabled'], $item['starts_at'], $item['ends_at'] );
	}

	// La copia è spenta: si accende dopo averla cambiata.
	public static function duplicate( int $id ): int|WP_Error {
		$item = self::get( $id );
		return null === $item ? self::not_found() : self::save( null, [ 'is_enabled' => false ] + $item );
	}

	// Quanti ne ha cambiati.
	public static function set_enabled( bool $enabled, int ...$ids ): int {
		global $wpdb;
		$count = Db::query( $wpdb->prepare( 'UPDATE %i SET is_enabled = %d, updated_at = %s WHERE id IN (', Db::table( self::NAME ), (int) $enabled, gmdate( 'Y-m-d H:i:s' ) ) . ( implode( ',', $ids ) ?: '0' ) . ')' );
		self::changed();
		return $count;
	}

	// Quanti ne ha eliminati; i testi seguono in CASCADE.
	public static function delete( int ...$ids ): int {
		global $wpdb;
		$count = Db::query( $wpdb->prepare( 'DELETE FROM %i WHERE id IN (', Db::table( self::NAME ) ) . ( implode( ',', $ids ) ?: '0' ) . ')' );
		self::changed();
		return $count;
	}

	/**
	 * Un link che lo schema rifiuterebbe citando la sua espressione regolare: qui il messaggio dice cosa scrivere.
	 *
	 * @param mixed $i18n I testi per lingua, con link_url.
	 */
	private static function link_error( mixed $i18n ): ?WP_Error {
		foreach ( is_array( $i18n ) ? $i18n : [] as $text ) {
			$link = is_array( $text ) ? ( $text['link_url'] ?? null ) : null;
			if ( is_string( $link ) && ! preg_match( '#^(/|https?://)#', $link ) ) {
				return new WP_Error( 'barrio_link', __( 'The link must be a path like /contacts/ or an address that starts with http:// or https://.', 'barrio-suite' ) );
			}
		}
		return null;
	}

	// L'opzione, in autoload dalla migrazione 0004 di popup e banner.
	private static function revision(): string {
		return 'barrio_' . self::NAME . '_revision';
	}

	private static function changed(): void {
		// Unica e non un numero che sale: due scritture insieme darebbero lo stesso.
		update_option( self::revision(), uniqid( '', true ), true );
		delete_transient( self::LIVE );
		do_action( 'barrio_' . self::NAME . '_changed' );
	}
}
