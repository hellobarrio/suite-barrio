<?php

namespace BarrioSuite\Chatbot;

use BarrioSuite\Database\Db;
use BarrioSuite\I18n;
use BarrioSuite\Vectors;
use WP_Error;

/**
 * L'unico punto che legge e scrive le fonti del chatbot e i loro pezzi. Un contenuto del sito è una fonte finché è
 * pubblicato, senza password e di un tipo acceso (eligible()). Quando non lo è più perde i pezzi, ma la riga resta, con
 * la scelta di Accesa o Spenta, finché il contenuto non si elimina.
 *
 * @phpstan-type Row array{id: int, type: string, post_id: int|null, post_type: string|null, lang: string|null, title: string, is_enabled: bool, error: string|null, page: int|null, pending: bool, chunks: int, updated_at: string}
 * @phpstan-type Source array{id: int, type: string, post_id: int|null, lang: string|null, title: string, content: string|null, context: string|null, is_enabled: bool, page: int|null}
 */
final class SourceRepository {

	// Il testo più lungo di una fonte: ogni pezzo da 1.000 caratteri costa un embedding.
	public const LENGTH = 1000000;

	// I contenuti confrontati con WordPress fino a questo momento (GMT) si confrontano di nuovo, per trovare i loro
	// documenti collegati e i campi di ACF, senza ricalcolare i pezzi che non cambiano: quando si accendono o si spengono
	// (Module::updated()).
	public const RELINK = 'barrio_chatbot_relink';

	// L'hash di una fonte da quando si comincia a leggerla a quando si finisce (start()): se resta, PHP si è fermato lì,
	// per un exit o per la memoria, e la fonte non si legge più fino al giorno dopo o a quando cambia.
	private const STOPPED = '00000000000000000000000000000000';

	private const FIELDS = [ 'title', 'content', 'context', 'lang', 'is_enabled' ];

	/** @return array<string, mixed> Lo schema di ciò che si scrive di una fonte: di un contenuto del sito solo is_enabled. */
	public static function schema(): array {
		return [
			'type'                 => 'object',
			'properties'           => [
				'title'      => [
					'type'      => 'string',
					'minLength' => 1,
					'maxLength' => 255,
				],
				'content'    => [
					'type'      => 'string',
					'minLength' => 1,
					'maxLength' => self::LENGTH,
				],
				'context'    => [
					'type'      => [ 'string', 'null' ],
					'maxLength' => 500,
				],
				// null: tutte le lingue.
				'lang'       => [
					'type' => [ 'string', 'null' ],
					'enum' => [ ...I18n::languages(), null ],
				],
				'is_enabled' => [ 'type' => 'boolean' ],
			],
			'additionalProperties' => false,
		];
	}

	/**
	 * Allinea le fonti dei contenuti a WordPress: i contenuti nuovi diventano fonti da indicizzare, quelli che non lo sono
	 * più perdono i pezzi e i link, quelli e gli allegati eliminati mentre il modulo era spento perdono la riga.
	 *
	 * @param list<string> $types
	 */
	public static function sync_posts( array $types, string $lang ): void {
		global $wpdb;
		$sources  = Db::table( 'chatbot_sources' );
		$eligible = self::eligible( $types );
		$now      = gmdate( 'Y-m-d H:i:s' );
		Db::query( $wpdb->prepare( "DELETE s FROM %i s LEFT JOIN %i p ON p.ID = s.post_id WHERE s.type IN ('post', 'link') AND p.ID IS NULL", $sources, $wpdb->posts ) );
		Db::query( $wpdb->prepare( "DELETE c FROM %i c JOIN %i s ON s.id = c.source_id JOIN %i p ON p.ID = s.post_id WHERE s.type = 'post'", Db::table( 'chatbot_chunks' ), $sources, $wpdb->posts ) . " AND NOT {$eligible}" );
		Db::query( $wpdb->prepare( 'DELETE l FROM %i l JOIN %i s ON s.id = l.source_id JOIN %i p ON p.ID = s.post_id', Db::table( 'chatbot_links' ), $sources, $wpdb->posts ) . " WHERE NOT {$eligible}" );
		Db::query( $wpdb->prepare( "UPDATE %i s JOIN %i p ON p.ID = s.post_id SET s.hash = NULL WHERE s.type = 'post' AND s.hash IS NOT NULL", $sources, $wpdb->posts ) . " AND NOT {$eligible}" );
		Db::query( $wpdb->prepare( "INSERT INTO %i (type, post_id, lang, created_at, updated_at) SELECT 'post', p.ID, %s, %s, %s FROM %i p LEFT JOIN %i s ON s.post_id = p.ID WHERE s.id IS NULL", $sources, $lang, $now, $now, $wpdb->posts, $sources ) . " AND {$eligible}" );
	}

	/**
	 * Elimina i documenti collegati che nessun contenuto linka più, o tutti con l'interruttore spento, con i loro pezzi;
	 * la lingua degli altri è quella dei contenuti che li linkano, se è una sola, altrimenti NULL (tutte).
	 */
	public static function sync_links( bool $linked ): void {
		global $wpdb;
		$sources = Db::table( 'chatbot_sources' );
		$links   = Db::table( 'chatbot_links' );
		if ( ! $linked ) {
			Db::query( $wpdb->prepare( "DELETE FROM %i WHERE type = 'link'", $sources ) );
			return;
		}
		Db::query( $wpdb->prepare( "DELETE s FROM %i s LEFT JOIN %i l ON l.link_id = s.id WHERE s.type = 'link' AND l.link_id IS NULL", $sources, $links ) );
		Db::query( $wpdb->prepare( 'UPDATE %i s JOIN (SELECT l.link_id, IF(COUNT(DISTINCT c.lang) = 1, MIN(c.lang), NULL) AS lang FROM %i l JOIN %i c ON c.id = l.source_id GROUP BY l.link_id) x ON x.link_id = s.id SET s.lang = x.lang WHERE NOT (s.lang <=> x.lang)', $sources, $links, $sources ) );
	}

	/**
	 * I documenti collegati del contenuto $source al posto dei suoi di prima: i file nuovi diventano fonti da estrarre
	 * dalla prima pagina, quelli che nessuno linka più li toglie sync_links(). Solo da un contenuto a un file: un CHECK
	 * non vede l'altra riga, e l'ID di un contenuto che è una fonte non diventa un file.
	 *
	 * @param list<int> $attachments
	 */
	public static function link( int $source, array $attachments ): void {
		global $wpdb;
		$sources = Db::table( 'chatbot_sources' );
		$links   = Db::table( 'chatbot_links' );
		Db::transaction(
			static function () use ( $wpdb, $sources, $links, $source, $attachments ): void {
				if ( SourceType::Post->value !== Db::var( $wpdb->prepare( 'SELECT type FROM %i WHERE id = %d FOR UPDATE', $sources, $source ) ) ) {
					return;
				}
				$now = gmdate( 'Y-m-d H:i:s' );
				foreach ( $attachments as $attachment ) {
					// Non INSERT IGNORE, che farebbe di un CHECK violato un avviso.
					Db::query( $wpdb->prepare( "INSERT INTO %i (type, post_id, page, created_at, updated_at) VALUES ('link', %d, 1, %s, %s) ON DUPLICATE KEY UPDATE id = id", $sources, $attachment, $now, $now ) );
				}
				Db::query( $wpdb->prepare( 'DELETE FROM %i WHERE source_id = %d', $links, $source ) );
				if ( $attachments ) {
					// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- un %d per ogni allegato.
					Db::query( $wpdb->prepare( "INSERT INTO %i (source_id, link_id) SELECT %d, id FROM %i WHERE type = 'link' AND post_id IN (" . implode( ', ', array_fill( 0, count( $attachments ), '%d' ) ) . ')', $links, $source, $sources, ...$attachments ) );
				}
			}
		);
	}

	/**
	 * Fino a $limit fonti accese da indicizzare: senza hash, o contenuti da confrontare di nuovo con WordPress (stale()).
	 * Quelle con un errore per ultime, e mai quelle di $skip, che l'hanno avuto in questo giro.
	 *
	 * @param list<string> $types
	 * @param list<int>    $skip
	 * @return list<array{id: int, type: string, post_id: int|null, before: array{hash: string|null, updated_at: string}}>
	 */
	public static function pending( array $types, int $limit, array $skip ): array {
		global $wpdb;
		$eligible = self::eligible( $types );
		$rows     = Db::rows(
			$wpdb->prepare( 'SELECT s.id, s.type, s.post_id, s.hash, s.updated_at FROM %i s LEFT JOIN %i p ON p.ID = s.post_id', Db::table( 'chatbot_sources' ), $wpdb->posts )
			. " WHERE s.is_enabled = 1 AND ((s.type = 'post' AND {$eligible} AND (s.hash IS NULL OR " . self::stale() . '))'
			. " OR (s.type <> 'post' AND s.hash IS NULL AND s.content IS NOT NULL AND s.page IS NULL))"
			. self::without( $skip ) . $wpdb->prepare( ' ORDER BY s.error IS NOT NULL, s.id LIMIT %d', $limit )
		);
		return array_map(
			static fn( array $row ): array => [
				'id'      => (int) $row['id'],
				'type'    => (string) $row['type'],
				'post_id' => null === $row['post_id'] ? null : (int) $row['post_id'],
				'before'  => [
					'hash'       => $row['hash'],
					'updated_at' => (string) $row['updated_at'],
				],
			],
			$rows
		);
	}

	// Prima di leggere una fonte che può fermare PHP: il contenuto di una pagina, o un file.
	public static function start( int $id ): void {
		Db::update(
			Db::table( 'chatbot_sources' ),
			[
				'hash'       => self::STOPPED,
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			],
			[ 'id' => $id ]
		);
	}

	// All'inizio di un giro, l'errore delle fonti che hanno fermato quelli prima.
	public static function stopped( string $error ): void {
		global $wpdb;
		Db::query( $wpdb->prepare( 'UPDATE %i SET error = %s WHERE hash = %s AND error IS NULL', Db::table( 'chatbot_sources' ), mb_substr( $error, 0, 255 ), self::STOPPED ) );
	}

	// Ogni giorno quelle fonti si riprovano, dopo le altre: a fermarle può essere stato un plugin, nel frattempo corretto.
	public static function retry(): void {
		global $wpdb;
		Db::query( $wpdb->prepare( 'UPDATE %i SET hash = NULL WHERE hash = %s', Db::table( 'chatbot_sources' ), self::STOPPED ) );
	}

	/**
	 * Indicizza una fonte: se il suo titolo o il suo testo sono cambiati, i pezzi nuovi prendono il posto dei vecchi,
	 * senza vettore. Titolo, testo, lingua e documenti collegati di un contenuto li dà WordPress ($post), e la riga segna
	 * l'ora del confronto; di documenti e testi sono quelli salvati. I link si scrivono anche se il testo è lo stesso:
	 * possono cambiare senza di lui.
	 *
	 * @param array{title: string, text: string, lang: string, files: list<int>}|null $post
	 * @param string|null                                                             $before L'hash prima di start().
	 * @return bool Se i pezzi sono cambiati.
	 */
	public static function write( int $id, ?array $post = null, ?string $before = null ): bool {
		global $wpdb;
		$sources = Db::table( 'chatbot_sources' );
		$chunks  = Db::table( 'chatbot_chunks' );
		return Db::transaction(
			static function () use ( $wpdb, $sources, $chunks, $id, $post, $before ): bool {
				// Il lock aspetta una modifica del testo in corso, che altrimenti resterebbe senza indice.
				$row = Db::rows( $wpdb->prepare( 'SELECT title, content, hash FROM %i WHERE id = %d FOR UPDATE', $sources, $id ) )[0] ?? null;
				if ( null === $row ) {
					return false;
				}
				$text    = $post['text'] ?? (string) $row['content'];
				$hash    = md5( ( $post['title'] ?? $row['title'] ) . "\n" . $text );
				$changed = ( self::STOPPED === $row['hash'] ? $before : $row['hash'] ) !== $hash;
				if ( $changed ) {
					// ponytail: i pezzi nuovi sono senza vettore, e la fonte non si trova finché WP-Cron non li calcola, per
					// qualche secondo; tenere i vecchi fino ai vettori nuovi, se serve.
					Db::query( $wpdb->prepare( 'DELETE FROM %i WHERE source_id = %d', $chunks, $id ) );
					$position = 0;
					foreach ( Vectors::chunks( $text ) as [ $start, $length ] ) {
						$piece = trim( mb_substr( $text, $start, $length ) );
						if ( '' !== $piece ) {
							Db::insert(
								$chunks,
								[
									'source_id' => $id,
									'position'  => $position++,
									'text'      => $piece,
								]
							);
						}
					}
				}
				$update = [
					'hash'  => $hash,
					'error' => null,
				];
				if ( null !== $post ) {
					$update += [
						'lang'       => $post['lang'],
						'updated_at' => gmdate( 'Y-m-d H:i:s' ),
					];
				}
				Db::update( $sources, $update, [ 'id' => $id ] );
				if ( null !== $post ) {
					self::link( $id, $post['files'] );
				}
				return $changed;
			}
		);
	}

	/**
	 * Fino a $limit pezzi delle fonti accese senza il vettore del modello $model, con il titolo della loro fonte (di un
	 * contenuto e di un documento collegato lo dà WordPress). Quelli delle fonti con un errore per ultimi, e mai quelli
	 * di $skip: uno che Google rifiuta non ferma gli altri.
	 *
	 * @param list<int> $skip
	 * @return list<array{id: int, source_id: int, text: string, post_id: int|null, title: string}>
	 */
	public static function unembedded( string $model, int $limit, array $skip ): array {
		global $wpdb;
		$rows = Db::rows(
			$wpdb->prepare( 'SELECT c.id, c.source_id, c.text, s.post_id, s.title FROM %i c JOIN %i s ON s.id = c.source_id WHERE s.is_enabled = 1 AND (c.model IS NULL OR c.model <> %s)', Db::table( 'chatbot_chunks' ), Db::table( 'chatbot_sources' ), $model )
			. self::without( $skip ) . $wpdb->prepare( ' ORDER BY s.error IS NOT NULL, c.id LIMIT %d', $limit )
		);
		return array_map(
			static fn( array $row ): array => [
				'id'        => (int) $row['id'],
				'source_id' => (int) $row['source_id'],
				'text'      => (string) $row['text'],
				'post_id'   => null === $row['post_id'] ? null : (int) $row['post_id'],
				'title'     => (string) $row['title'],
			],
			$rows
		);
	}

	public static function embedded( int $chunk, int $source, string $model, string $vector ): void {
		global $wpdb;
		Db::update(
			Db::table( 'chatbot_chunks' ),
			[
				'model'     => $model,
				'embedding' => $vector,
			],
			[ 'id' => $chunk ]
		);
		Db::query( $wpdb->prepare( 'UPDATE %i SET error = NULL WHERE id = %d AND error IS NOT NULL', Db::table( 'chatbot_sources' ), $source ) );
	}

	/** @param array<string, string|null> $before Ciò che start() ha cambiato, da rimettere, e l'MD5 di un documento collegato. */
	public static function fail( int $source, string $error, array $before = [] ): void {
		Db::update( Db::table( 'chatbot_sources' ), [ 'error' => mb_substr( trim( $error ), 0, 255 ) ?: 'Error.' ] + $before, [ 'id' => $source ] );
	}

	/**
	 * Il primo documento acceso che aspetta l'estrazione, con i caratteri già estratti: di quelli collegati, con $linked,
	 * solo uno che un contenuto acceso linka. Quelli con un errore per ultimi, dal tentativo più vecchio, e mai quelli di
	 * $skip: riprovano quando gli altri hanno finito, a turno. Prima di quelli collegati i documenti caricati, che non
	 * aspettano dietro centinaia di PDF del sito.
	 *
	 * @phpstan-impure
	 * @param list<string> $types
	 * @param list<int>    $skip
	 * @return array{id: int, type: string, post_id: int|null, file: string|null, page: int, checksum: string|null, length: int, failed: bool}|null
	 */
	public static function waiting( array $types, bool $linked, array $skip ): ?array {
		global $wpdb;
		$row = Db::rows(
			$wpdb->prepare( 'SELECT s.id, s.type, s.post_id, s.file, s.page, s.checksum, COALESCE(CHAR_LENGTH(s.content), 0) AS length, s.error IS NOT NULL AS failed FROM %i s LEFT JOIN %i p ON p.ID = s.post_id WHERE s.page IS NOT NULL AND s.is_enabled = 1 AND NOT (s.hash <=> %s) AND ', Db::table( 'chatbot_sources' ), $wpdb->posts, self::STOPPED )
			. self::valid( $types, $linked, true ) . self::without( $skip ) . " ORDER BY failed, IF(s.error IS NULL, NULL, s.updated_at), s.type <> 'file', s.id LIMIT 1"
		)[0] ?? null;
		return null === $row ? null : [
			'id'       => (int) $row['id'],
			'type'     => (string) $row['type'],
			'post_id'  => null === $row['post_id'] ? null : (int) $row['post_id'],
			'file'     => $row['file'],
			'page'     => (int) $row['page'],
			'checksum' => $row['checksum'],
			'length'   => (int) $row['length'],
			'failed'   => (bool) $row['failed'],
		];
	}

	/**
	 * Aggiunge il testo di un passo dell'estrazione, solo se il documento è ancora alla pagina $page: due giri di WP-Cron
	 * insieme non lo aggiungono due volte. Il Contesto solo se non c'è. $next null: il testo è finito, il documento va
	 * indicizzato e il suo file caricato si può eliminare.
	 *
	 * @return bool Se il documento era alla pagina $page.
	 */
	public static function extracted( int $id, int $page, string $text, ?string $context, ?int $next, ?string $checksum ): bool {
		global $wpdb;
		$set = [ 'error = NULL', 'hash = NULL' ];
		if ( null !== $checksum ) {
			$set[] = $wpdb->prepare( 'checksum = %s', $checksum );
		}
		if ( '' !== $text ) {
			$set[] = $wpdb->prepare( 'content = IF(content IS NULL, %s, CONCAT(content, %s))', $text, "\n{$text}" );
		}
		if ( null !== $context ) {
			$set[] = $wpdb->prepare( 'context = COALESCE(context, %s)', $context );
		}
		$set[] = null === $next ? $wpdb->prepare( 'file = NULL, page = NULL, updated_at = %s', gmdate( 'Y-m-d H:i:s' ) ) : $wpdb->prepare( 'page = %d', $next );
		return 1 === Db::query( $wpdb->prepare( 'UPDATE %i SET ', Db::table( 'chatbot_sources' ) ) . implode( ', ', $set ) . $wpdb->prepare( ' WHERE id = %d AND page = %d', $id, $page ) );
	}

	// Un documento da cui non si estrae niente: resta l'errore, senza il file e senza il testo estratto fin lì. Di uno
	// collegato l'MD5 del file, che si rilegge solo se cambia.
	public static function unreadable( int $id, string $error, ?string $checksum ): void {
		Db::update(
			Db::table( 'chatbot_sources' ),
			[
				'file'     => null,
				'page'     => null,
				'content'  => null,
				'hash'     => null,
				'checksum' => $checksum,
				'error'    => $error,
			],
			[ 'id' => $id ]
		);
	}

	/**
	 * I contenuti che sono fonti e linkano il documento collegato $link, per titolo.
	 *
	 * @param list<string> $types
	 * @return list<int>
	 */
	public static function linking( int $link, array $types ): array {
		global $wpdb;
		return array_map( 'intval', Db::col( $wpdb->prepare( 'SELECT p.ID FROM %i l JOIN %i s ON s.id = l.source_id JOIN %i p ON p.ID = s.post_id WHERE l.link_id = %d AND ', Db::table( 'chatbot_links' ), Db::table( 'chatbot_sources' ), $wpdb->posts, $link ) . self::eligible( $types ) . ' ORDER BY p.post_title, p.ID' ) );
	}

	/** @return list<array{id: int, post_id: int, checksum: string|null}> I documenti collegati dell'allegato $attachment, o tutti. */
	public static function links( int $attachment = 0 ): array {
		global $wpdb;
		$rows = Db::rows( $wpdb->prepare( "SELECT id, post_id, checksum FROM %i WHERE type = 'link'", Db::table( 'chatbot_sources' ) ) . ( $attachment ? $wpdb->prepare( ' AND post_id = %d', $attachment ) : '' ) );
		return array_map(
			static fn( array $row ): array => [
				'id'       => (int) $row['id'],
				'post_id'  => (int) $row['post_id'],
				'checksum' => $row['checksum'],
			],
			$rows
		);
	}

	// Un documento collegato si legge di nuovo dalla prima pagina, perché il suo file è cambiato o con Leggi di nuovo, e
	// i pezzi vecchi escono subito. false se $id non è un documento collegato: i suoi pezzi restano.
	public static function reset( int $id ): bool {
		global $wpdb;
		return Db::transaction(
			static function () use ( $wpdb, $id ): bool {
				$sources = Db::table( 'chatbot_sources' );
				if ( SourceType::Link->value !== Db::var( $wpdb->prepare( 'SELECT type FROM %i WHERE id = %d FOR UPDATE', $sources, $id ) ) ) {
					return false;
				}
				Db::update(
					$sources,
					[
						'content'  => null,
						'context'  => null,
						'hash'     => null,
						'error'    => null,
						'checksum' => null,
						'page'     => 1,
					],
					[ 'id' => $id ]
				);
				Db::query( $wpdb->prepare( 'DELETE FROM %i WHERE source_id = %d', Db::table( 'chatbot_chunks' ), $id ) );
				return true;
			}
		);
	}

	/**
	 * I pezzi accesi delle lingue $langs e di tutte le lingue con il coseno con $query di almeno $min, dal più vicino. Un
	 * contenuto si controlla qui, non solo in WP-Cron: cestinato o chiuso da una password non si trova più da subito, e
	 * con lui i documenti che solo lui linka. Né uno che adesso ferma PHP: può rimandare altrove chi non è un socio.
	 *
	 * @param list<string> $langs
	 * @param list<string> $types
	 * @return list<array{chunk: int, lang: string|null, score: float}>
	 */
	public static function closest( string $query, string $model, array $langs, array $types, bool $linked, float $min ): array {
		global $wpdb;
		$wanted = (array) unpack( 'c*', $query );
		$valid  = self::valid( $types, $linked, true );
		$hits   = [];
		$last   = 0;
		// ponytail: il coseno con ogni pezzo in PHP, a blocchi di 1000 righe, regge fino a circa 20.000 pezzi. Oltre, un
		// indice vettoriale (il tipo VECTOR di MariaDB 11.7, che oggi non è tra i requisiti). STRAIGHT_JOIN: i pezzi
		// nell'ordine in cui servono; partendo dalle fonti il database li ordinerebbe tutti a ogni blocco, nel doppio del
		// tempo.
		do {
			$rows = Db::rows(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- un %s per ogni lingua.
				$wpdb->prepare( 'SELECT STRAIGHT_JOIN c.id, s.lang, c.embedding FROM %i c JOIN %i s ON s.id = c.source_id LEFT JOIN %i p ON p.ID = s.post_id WHERE c.model = %s AND c.id > %d AND s.is_enabled = 1 AND NOT (s.hash <=> %s) AND (s.lang IS NULL OR s.lang IN (' . implode( ', ', array_fill( 0, count( $langs ), '%s' ) ) . '))', Db::table( 'chatbot_chunks' ), Db::table( 'chatbot_sources' ), $wpdb->posts, $model, $last, self::STOPPED, ...$langs )
				. " AND {$valid} ORDER BY c.id LIMIT 1000"
			);
			$read = count( $rows );
			foreach ( $rows as $row ) {
				$score = Vectors::cosine( $wanted, (string) $row['embedding'] );
				if ( $score >= $min ) {
					$hits[] = [
						'chunk' => (int) $row['id'],
						'lang'  => $row['lang'],
						'score' => $score,
					];
				}
				$last = (int) $row['id'];
			}
		} while ( 1000 === $read );
		usort( $hits, static fn( array $a, array $b ): int => $b['score'] <=> $a['score'] );
		return $hits;
	}

	/**
	 * I pezzi $ids con la loro fonte.
	 *
	 * @param list<int> $ids
	 * @return array<int, array{text: string, source_id: int, type: string, post_id: int|null, title: string, context: string|null, updated_at: string}>
	 */
	public static function chunks( array $ids ): array {
		global $wpdb;
		if ( ! $ids ) {
			return [];
		}
		$chunks = [];
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- un %d per ogni pezzo.
		foreach ( Db::rows( $wpdb->prepare( 'SELECT c.id, c.text, s.id AS source_id, s.type, s.post_id, s.title, s.context, s.updated_at FROM %i c JOIN %i s ON s.id = c.source_id WHERE c.id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', Db::table( 'chatbot_chunks' ), Db::table( 'chatbot_sources' ), ...$ids ) ) as $row ) {
			$chunks[ (int) $row['id'] ] = [
				'text'       => (string) $row['text'],
				'source_id'  => (int) $row['source_id'],
				'type'       => (string) $row['type'],
				'post_id'    => null === $row['post_id'] ? null : (int) $row['post_id'],
				'title'      => (string) $row['title'],
				'context'    => $row['context'],
				'updated_at' => (string) $row['updated_at'],
			];
		}
		return $chunks;
	}

	/**
	 * Le fonti, dalla più recente: documenti, testi, i contenuti che oggi sono fonti e i documenti che linkano. pending:
	 * da indicizzare, o con pezzi senza il vettore del modello $model. updated_at: di un contenuto la modifica in
	 * WordPress, di un documento collegato la fine dell'estrazione, come nella ricerca.
	 *
	 * @param list<string> $types
	 * @return list<Row>
	 */
	public static function all( array $types, bool $linked, string $model ): array {
		global $wpdb;
		$rows = Db::rows(
			"SELECT s.id, s.type, s.post_id, p.post_type, s.lang, COALESCE(s.title, p.post_title) AS title, s.is_enabled, s.error, s.page, IF(s.type = 'post', p.post_modified_gmt, s.updated_at) AS updated_at, " . self::unfinished( $model )
			. $wpdb->prepare( ' AS pending, (SELECT COUNT(*) FROM %i c WHERE c.source_id = s.id) AS chunks FROM %i s LEFT JOIN %i p ON p.ID = s.post_id', Db::table( 'chatbot_chunks' ), Db::table( 'chatbot_sources' ), $wpdb->posts )
			. ' WHERE ' . self::valid( $types, $linked, false ) . ' ORDER BY s.id DESC'
		);
		return array_map(
			static fn( array $row ): array => [
				'id'         => (int) $row['id'],
				'type'       => (string) $row['type'],
				'post_id'    => null === $row['post_id'] ? null : (int) $row['post_id'],
				'post_type'  => $row['post_type'],
				'lang'       => $row['lang'],
				'title'      => (string) $row['title'],
				'is_enabled' => (bool) $row['is_enabled'],
				'error'      => $row['error'],
				// La prossima pagina di un documento da estrarre.
				'page'       => null === $row['page'] ? null : (int) $row['page'],
				'pending'    => (bool) $row['pending'],
				// Zero su una fonte pronta: il suo testo è vuoto, e il chatbot non la trova.
				'chunks'     => (int) $row['chunks'],
				'updated_at' => (string) $row['updated_at'],
			],
			$rows
		);
	}

	/**
	 * Quante fonti accese un giro di WP-Cron può ancora indicizzare (pending, senza quelle con un errore), con le pagine
	 * a cui sono i documenti (page), e quanti documenti non può leggere (waiting): tutti con $full, e quelli collegati
	 * con $enabled spento o che nessun contenuto acceso linka.
	 *
	 * @param list<string> $types
	 * @return array{pending: int, page: int, waiting: int}
	 */
	public static function progress( array $types, bool $linked, bool $enabled, bool $full, string $model ): array {
		global $wpdb;
		$read = '(s.page IS NULL OR ' . ( $full ? '0' : self::valid( $types, $linked && $enabled, true ) ) . ')';
		$row  = Db::rows(
			"SELECT SUM({$read}) AS pending, SUM(IF({$read}, s.page, 0)) AS page, SUM(NOT {$read}) AS waiting"
			. $wpdb->prepare( ' FROM %i s LEFT JOIN %i p ON p.ID = s.post_id WHERE s.is_enabled = 1 AND s.error IS NULL AND ', Db::table( 'chatbot_sources' ), $wpdb->posts )
			. self::valid( $types, $linked, false ) . ' AND ' . self::unfinished( $model )
		)[0];
		return [
			'pending' => (int) $row['pending'],
			'page'    => (int) $row['page'],
			'waiting' => (int) $row['waiting'],
		];
	}

	/** @return Source|null */
	public static function get( int $id ): ?array {
		global $wpdb;
		$row = Db::rows( $wpdb->prepare( 'SELECT id, type, post_id, lang, title, content, context, is_enabled, page FROM %i WHERE id = %d', Db::table( 'chatbot_sources' ), $id ) )[0] ?? null;
		return null === $row ? null : [
			'id'         => (int) $row['id'],
			'type'       => (string) $row['type'],
			'post_id'    => null === $row['post_id'] ? null : (int) $row['post_id'],
			'lang'       => $row['lang'],
			'title'      => (string) $row['title'],
			'content'    => $row['content'],
			'context'    => $row['context'],
			'is_enabled' => (bool) $row['is_enabled'],
			'page'       => null === $row['page'] ? null : (int) $row['page'],
		];
	}

	/**
	 * Crea un testo ($id null), o un documento da estrarre con $file, o cambia una fonte: di un contenuto del sito solo
	 * is_enabled, di un documento collegato anche il Contesto, di documenti e testi anche titolo, testo, Contesto e
	 * lingua, ma non testo e Contesto di un documento che Google sta ancora leggendo. Ciò che manca resta com'è, e così
	 * il resto: Annulla degli Agenti AI rimanda tutto il record. Un titolo o un testo nuovi vanno indicizzati.
	 *
	 * @param array<string, mixed> $input
	 * @param string               $file  Il nome del file nella cartella dei documenti.
	 */
	public static function save( ?int $id, array $input, string $file = '' ): int|WP_Error {
		$current = null === $id ? [
			'type'       => '' === $file ? SourceType::Text->value : SourceType::File->value,
			'title'      => '',
			'content'    => '' === $file ? '' : null,
			'context'    => null,
			'lang'       => null,
			'is_enabled' => true,
			'page'       => null,
		] : self::get( $id );
		if ( null === $current ) {
			return self::not_found();
		}
		$post   = SourceType::Post->value === $current['type'];
		$fields = match ( true ) {
			$post                     => [ 'is_enabled' ],
			// Titolo e testo vengono dal file, la lingua dai contenuti che lo linkano.
			SourceType::Link->value === $current['type'] => null === $current['page'] ? [ 'context', 'is_enabled' ] : [ 'is_enabled' ],
			null !== $current['page'] => [ 'title', 'lang', 'is_enabled' ],
			default                   => self::FIELDS,
		};
		$fields = array_flip( $fields );
		// Il testo che un documento non ha ancora non si controlla.
		$source = self::clean( array_intersect_key( $input, $fields ) ) + array_filter( array_intersect_key( $current, $fields ), static fn( mixed $value, string $key ): bool => 'content' !== $key || null !== $value, ARRAY_FILTER_USE_BOTH );
		$valid  = rest_validate_value_from_schema( $source, self::schema(), 'source' );
		if ( is_wp_error( $valid ) ) {
			return new WP_Error( 'rest_invalid_param', $valid->get_error_message(), [ 'status' => 400 ] );
		}
		/** @var array{title?: string, content?: string, context?: string|null, lang?: string|null, is_enabled: bool} $source */
		$source = rest_sanitize_value_from_schema( $source, self::schema(), 'source' );
		$row    = [ 'is_enabled' => (int) $source['is_enabled'] ];
		$now    = gmdate( 'Y-m-d H:i:s' );
		if ( ! $post ) {
			$texts   = array_intersect_key( $source, array_flip( [ 'title', 'content', 'context', 'lang' ] ) );
			$changed = array_keys( array_filter( $texts, static fn( mixed $value, string $key ): bool => $value !== $current[ $key ], ARRAY_FILTER_USE_BOTH ) );
			$row    += $texts + ( $changed ? [ 'updated_at' => $now ] : [] );
			if ( array_intersect( $changed, [ 'title', 'content' ] ) ) {
				$row['hash'] = null;
			}
		}
		if ( null === $id ) {
			return Db::insert(
				Db::table( 'chatbot_sources' ),
				$row + [
					'type'       => $current['type'],
					'file'       => '' === $file ? null : $file,
					'page'       => '' === $file ? null : 1,
					'created_at' => $now,
					'updated_at' => $now,
				]
			);
		}
		Db::update( Db::table( 'chatbot_sources' ), $row, [ 'id' => $id ] );
		return $id;
	}

	public static function set_enabled( bool $enabled, int ...$ids ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- un %d per ogni id.
		return $ids ? Db::query( $wpdb->prepare( 'UPDATE %i SET is_enabled = %d WHERE id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', Db::table( 'chatbot_sources' ), (int) $enabled, ...$ids ) ) : 0;
	}

	// Solo documenti e testi, con il file di un documento ancora da estrarre: un contenuto del sito esce dalla conoscenza
	// spento, o quando non è più pubblicato, un documento collegato quando nessuno lo linka.
	public static function delete( int ...$ids ): int {
		global $wpdb;
		if ( ! $ids ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- un %d per ogni id.
		$files = Db::col( $wpdb->prepare( 'SELECT file FROM %i WHERE file IS NOT NULL AND id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', Db::table( 'chatbot_sources' ), ...$ids ) );
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- come sopra.
		$count = Db::query( $wpdb->prepare( "DELETE FROM %i WHERE type IN ('file', 'text') AND id IN (" . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', Db::table( 'chatbot_sources' ), ...$ids ) );
		foreach ( $files as $file ) {
			wp_delete_file( Documents::dir() . "/{$file}" );
		}
		return $count;
	}

	public static function delete_post( int $post ): void {
		global $wpdb;
		Db::query( $wpdb->prepare( 'DELETE FROM %i WHERE post_id = %d', Db::table( 'chatbot_sources' ), $post ) );
	}

	public static function not_found(): WP_Error {
		return new WP_Error( 'barrio_chatbot_not_found', __( 'Source not found.', 'barrio-suite' ), [ 'status' => 404 ] );
	}

	/**
	 * Come li scrive l'admin: testi senza tag, un Contesto e una lingua vuoti a null. Ciò che non è una stringa lo
	 * rifiuta lo schema.
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	private static function clean( array $input ): array {
		foreach ( array_filter( $input, 'is_string' ) as $key => $value ) {
			$value         = 'title' === $key ? Knowledge::line( $value ) : $value;
			$value         = in_array( $key, [ 'content', 'context' ], true ) ? trim( Knowledge::plain( $value ) ) : $value;
			$input[ $key ] = '' === $value && in_array( $key, [ 'context', 'lang' ], true ) ? null : $value;
		}
		return $input;
	}

	/** @param list<int> $sources */
	private static function without( array $sources ): string {
		return $sources ? ' AND s.id NOT IN (' . implode( ', ', array_map( 'intval', $sources ) ) . ')' : '';
	}

	/**
	 * Le condizioni su s di una fonte che vale: un documento o un testo, un contenuto che è una fonte e, con $linked, un
	 * documento collegato che uno di loro linka, per la ricerca ($enabled) acceso. Dentro EXISTS p è il contenuto che
	 * linka, non l'allegato della riga di fuori.
	 *
	 * @param list<string> $types
	 */
	private static function valid( array $types, bool $linked, bool $enabled ): string {
		global $wpdb;
		$eligible = self::eligible( $types );
		return "(s.type IN ('file', 'text') OR (s.type = 'post' AND {$eligible})" . ( $linked ? $wpdb->prepare( " OR (s.type = 'link' AND EXISTS (SELECT 1 FROM %i l JOIN %i ls ON ls.id = l.source_id JOIN %i p ON p.ID = ls.post_id WHERE l.link_id = s.id", Db::table( 'chatbot_links' ), Db::table( 'chatbot_sources' ), $wpdb->posts ) . ( $enabled ? ' AND ls.is_enabled = 1' : '' ) . " AND {$eligible}))" : '' ) . ')';
	}

	// Le condizioni su s e p di un contenuto da confrontare di nuovo con WordPress: modificato dopo l'ultimo confronto, o
	// confrontato prima di RELINK. Lo stesso secondo vale come dopo: un confronto di troppo costa the_content, uno perso
	// lascerebbe il testo vecchio.
	private static function stale(): string {
		global $wpdb;
		$relink = (string) get_option( self::RELINK, '' );
		return '(s.updated_at <= p.post_modified_gmt' . ( '' === $relink ? '' : $wpdb->prepare( ' OR s.updated_at <= %s', $relink ) ) . ')';
	}

	// Le condizioni su s e p di una fonte da leggere o da indicizzare, o con pezzi senza il vettore del modello $model.
	private static function unfinished( string $model ): string {
		global $wpdb;
		return $wpdb->prepare( '(s.hash IS NULL OR s.hash = %s', self::STOPPED ) . " OR (s.type = 'post' AND " . self::stale() . ')'
			. $wpdb->prepare( ' OR EXISTS (SELECT 1 FROM %i c WHERE c.source_id = s.id AND (c.model IS NULL OR c.model <> %s)))', Db::table( 'chatbot_chunks' ), $model );
	}

	/**
	 * Le condizioni su p (wp_posts) di un contenuto che è una fonte. Senza tipi accesi nessuno: '' non è il tipo di un
	 * contenuto.
	 *
	 * @param list<string> $types
	 */
	private static function eligible( array $types ): string {
		global $wpdb;
		$types = $types ?: [ '' ];
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- un %s per ogni tipo.
		return $wpdb->prepare( "(p.post_status = 'publish' AND p.post_password = '' AND p.post_type IN (" . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . '))', ...$types );
	}
}
