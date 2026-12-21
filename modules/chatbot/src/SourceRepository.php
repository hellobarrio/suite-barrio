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
	 * più perdono i pezzi, quelli eliminati mentre il modulo era spento perdono la riga.
	 *
	 * @param list<string> $types
	 */
	public static function sync_posts( array $types, string $lang ): void {
		global $wpdb;
		$sources  = Db::table( 'chatbot_sources' );
		$eligible = self::eligible( $types );
		$now      = gmdate( 'Y-m-d H:i:s' );
		Db::query( $wpdb->prepare( "DELETE s FROM %i s LEFT JOIN %i p ON p.ID = s.post_id WHERE s.type = 'post' AND p.ID IS NULL", $sources, $wpdb->posts ) );
		Db::query( $wpdb->prepare( 'DELETE c FROM %i c JOIN %i s ON s.id = c.source_id JOIN %i p ON p.ID = s.post_id', Db::table( 'chatbot_chunks' ), $sources, $wpdb->posts ) . " WHERE NOT {$eligible}" );
		Db::query( $wpdb->prepare( 'UPDATE %i s JOIN %i p ON p.ID = s.post_id SET s.hash = NULL WHERE s.hash IS NOT NULL', $sources, $wpdb->posts ) . " AND NOT {$eligible}" );
		Db::query( $wpdb->prepare( "INSERT INTO %i (type, post_id, lang, created_at, updated_at) SELECT 'post', p.ID, %s, %s, %s FROM %i p LEFT JOIN %i s ON s.post_id = p.ID WHERE s.id IS NULL", $sources, $lang, $now, $now, $wpdb->posts, $sources ) . " AND {$eligible}" );
	}

	/**
	 * Fino a $limit fonti accese da indicizzare: senza hash, o contenuti modificati in WordPress dopo l'ultimo confronto.
	 * Lo stesso secondo vale come dopo: un confronto di troppo costa the_content, uno perso lascerebbe il testo vecchio.
	 *
	 * @param list<string> $types
	 * @return list<array{id: int, post_id: int|null}>
	 */
	public static function pending( array $types, int $limit ): array {
		global $wpdb;
		$eligible = self::eligible( $types );
		$rows     = Db::rows(
			$wpdb->prepare( 'SELECT s.id, s.post_id FROM %i s LEFT JOIN %i p ON p.ID = s.post_id', Db::table( 'chatbot_sources' ), $wpdb->posts )
			. " WHERE s.is_enabled = 1 AND ((s.type = 'post' AND {$eligible} AND (s.hash IS NULL OR s.updated_at <= p.post_modified_gmt))"
			. " OR (s.type <> 'post' AND s.hash IS NULL AND s.content IS NOT NULL AND s.file IS NULL))"
			. $wpdb->prepare( ' ORDER BY s.error IS NOT NULL, s.id LIMIT %d', $limit )
		);
		return array_map(
			static fn( array $row ): array => [
				'id'      => (int) $row['id'],
				'post_id' => null === $row['post_id'] ? null : (int) $row['post_id'],
			],
			$rows
		);
	}

	/**
	 * Indicizza una fonte: se il suo titolo o il suo testo sono cambiati, i pezzi nuovi prendono il posto dei vecchi,
	 * senza vettore. Titolo, testo e lingua di un contenuto li dà WordPress ($post), e la riga segna l'ora del confronto;
	 * di documenti e testi sono quelli salvati.
	 *
	 * @param array{title: string, text: string, lang: string}|null $post
	 * @return bool Se i pezzi sono cambiati.
	 */
	public static function write( int $id, ?array $post = null ): bool {
		global $wpdb;
		$sources = Db::table( 'chatbot_sources' );
		$chunks  = Db::table( 'chatbot_chunks' );
		return Db::transaction(
			static function () use ( $wpdb, $sources, $chunks, $id, $post ): bool {
				// Il lock aspetta una modifica del testo in corso, che altrimenti resterebbe senza indice.
				$row = Db::rows( $wpdb->prepare( 'SELECT title, content, hash FROM %i WHERE id = %d FOR UPDATE', $sources, $id ) )[0] ?? null;
				if ( null === $row ) {
					return false;
				}
				$text    = $post['text'] ?? (string) $row['content'];
				$hash    = md5( ( $post['title'] ?? $row['title'] ) . "\n" . $text );
				$changed = $hash !== $row['hash'];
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
				return $changed;
			}
		);
	}

	/**
	 * Fino a $limit pezzi delle fonti accese senza il vettore del modello $model, con il titolo della loro fonte (di un
	 * contenuto lo dà WordPress).
	 *
	 * @return list<array{id: int, source_id: int, text: string, post_id: int|null, title: string}>
	 */
	public static function unembedded( string $model, int $limit ): array {
		global $wpdb;
		$rows = Db::rows( $wpdb->prepare( 'SELECT c.id, c.source_id, c.text, s.post_id, s.title FROM %i c JOIN %i s ON s.id = c.source_id WHERE s.is_enabled = 1 AND (c.model IS NULL OR c.model <> %s) ORDER BY c.id LIMIT %d', Db::table( 'chatbot_chunks' ), Db::table( 'chatbot_sources' ), $model, $limit ) );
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

	public static function fail( int $source, string $error ): void {
		Db::update( Db::table( 'chatbot_sources' ), [ 'error' => mb_substr( trim( $error ), 0, 255 ) ?: 'Error.' ], [ 'id' => $source ] );
	}

	/**
	 * Il primo documento acceso che aspetta l'estrazione, con i caratteri già estratti. Quelli con un errore per ultimi:
	 * riprovano quando gli altri hanno finito.
	 *
	 * @return array{id: int, file: string, page: int, length: int}|null
	 */
	public static function waiting(): ?array {
		global $wpdb;
		$row = Db::rows( $wpdb->prepare( 'SELECT id, file, page, COALESCE(CHAR_LENGTH(content), 0) AS length FROM %i WHERE file IS NOT NULL AND is_enabled = 1 ORDER BY error IS NOT NULL, id LIMIT 1', Db::table( 'chatbot_sources' ) ) )[0] ?? null;
		return null === $row ? null : [
			'id'     => (int) $row['id'],
			'file'   => (string) $row['file'],
			'page'   => (int) $row['page'],
			'length' => (int) $row['length'],
		];
	}

	/**
	 * Aggiunge il testo di un passo dell'estrazione, solo se il documento è ancora alla pagina $page: due giri di WP-Cron
	 * insieme non lo aggiungono due volte. Il Contesto solo se non c'è. $next null: il testo è finito, il documento va
	 * indicizzato e il suo file si può eliminare.
	 *
	 * @return bool Se il documento era alla pagina $page.
	 */
	public static function extracted( int $id, int $page, string $text, ?string $context, ?int $next ): bool {
		global $wpdb;
		$set = [ 'error = NULL' ];
		if ( '' !== $text ) {
			$set[] = $wpdb->prepare( 'content = IF(content IS NULL, %s, CONCAT(content, %s))', $text, "\n{$text}" );
		}
		if ( null !== $context ) {
			$set[] = $wpdb->prepare( 'context = COALESCE(context, %s)', $context );
		}
		$set[] = null === $next ? $wpdb->prepare( 'file = NULL, page = NULL, hash = NULL, updated_at = %s', gmdate( 'Y-m-d H:i:s' ) ) : $wpdb->prepare( 'page = %d', $next );
		return 1 === Db::query( $wpdb->prepare( 'UPDATE %i SET ', Db::table( 'chatbot_sources' ) ) . implode( ', ', $set ) . $wpdb->prepare( ' WHERE id = %d AND page = %d', $id, $page ) );
	}

	// Un documento da cui non si estrae niente: resta l'errore, senza il file e senza il testo estratto fin lì.
	public static function unreadable( int $id, string $error ): void {
		Db::update(
			Db::table( 'chatbot_sources' ),
			[
				'file'    => null,
				'page'    => null,
				'content' => null,
				'hash'    => null,
				'error'   => $error,
			],
			[ 'id' => $id ]
		);
	}

	/**
	 * I pezzi accesi delle lingue $langs e di tutte le lingue con il coseno con $query di almeno $min, dal più vicino. Un
	 * contenuto si controlla qui, non solo in WP-Cron: cestinato o chiuso da una password non si trova più da subito.
	 *
	 * @param list<string> $langs
	 * @param list<string> $types
	 * @return list<array{chunk: int, lang: string|null, score: float}>
	 */
	public static function closest( string $query, string $model, array $langs, array $types, float $min ): array {
		global $wpdb;
		$wanted   = (array) unpack( 'c*', $query );
		$eligible = self::eligible( $types );
		$hits     = [];
		$last     = 0;
		// ponytail: il coseno con ogni pezzo in PHP, a blocchi di 1000 righe, regge fino a circa 20.000 pezzi. Oltre, un
		// indice vettoriale (il tipo VECTOR di MariaDB 11.7, che oggi non è tra i requisiti).
		do {
			$rows = Db::rows(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- un %s per ogni lingua.
				$wpdb->prepare( 'SELECT c.id, s.lang, c.embedding FROM %i c JOIN %i s ON s.id = c.source_id LEFT JOIN %i p ON p.ID = s.post_id WHERE c.model = %s AND c.id > %d AND s.is_enabled = 1 AND (s.lang IS NULL OR s.lang IN (' . implode( ', ', array_fill( 0, count( $langs ), '%s' ) ) . '))', Db::table( 'chatbot_chunks' ), Db::table( 'chatbot_sources' ), $wpdb->posts, $model, $last, ...$langs )
				. " AND (s.type <> 'post' OR {$eligible}) ORDER BY c.id LIMIT 1000"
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
	 * @return array<int, array{text: string, source_id: int, post_id: int|null, title: string, context: string|null, updated_at: string}>
	 */
	public static function chunks( array $ids ): array {
		global $wpdb;
		if ( ! $ids ) {
			return [];
		}
		$chunks = [];
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- un %d per ogni pezzo.
		foreach ( Db::rows( $wpdb->prepare( 'SELECT c.id, c.text, s.id AS source_id, s.post_id, s.title, s.context, s.updated_at FROM %i c JOIN %i s ON s.id = c.source_id WHERE c.id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', Db::table( 'chatbot_chunks' ), Db::table( 'chatbot_sources' ), ...$ids ) ) as $row ) {
			$chunks[ (int) $row['id'] ] = [
				'text'       => (string) $row['text'],
				'source_id'  => (int) $row['source_id'],
				'post_id'    => null === $row['post_id'] ? null : (int) $row['post_id'],
				'title'      => (string) $row['title'],
				'context'    => $row['context'],
				'updated_at' => (string) $row['updated_at'],
			];
		}
		return $chunks;
	}

	/**
	 * Le fonti, dalla più recente: documenti, testi e i contenuti che oggi sono fonti. pending: da indicizzare, o con
	 * pezzi senza il vettore del modello $model.
	 *
	 * @param list<string> $types
	 * @return list<Row>
	 */
	public static function all( array $types, string $model ): array {
		global $wpdb;
		$rows = Db::rows(
			$wpdb->prepare( "SELECT s.id, s.type, s.post_id, p.post_type, s.lang, COALESCE(s.title, p.post_title) AS title, s.is_enabled, s.error, s.page, COALESCE(p.post_modified_gmt, s.updated_at) AS updated_at, s.hash IS NULL OR (s.type = 'post' AND s.updated_at <= p.post_modified_gmt) OR EXISTS (SELECT 1 FROM %i c WHERE c.source_id = s.id AND (c.model IS NULL OR c.model <> %s)) AS pending, (SELECT COUNT(*) FROM %i c WHERE c.source_id = s.id) AS chunks FROM %i s LEFT JOIN %i p ON p.ID = s.post_id", Db::table( 'chatbot_chunks' ), $model, Db::table( 'chatbot_chunks' ), Db::table( 'chatbot_sources' ), $wpdb->posts )
			. " WHERE s.type <> 'post' OR " . self::eligible( $types ) . ' ORDER BY s.id DESC'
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
	 * is_enabled, di documenti e testi anche titolo, testo, Contesto e lingua, ma non testo e Contesto di un documento
	 * che Google sta ancora leggendo. Ciò che manca resta com'è. Un titolo o un testo nuovi vanno indicizzati.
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
	// spento, o quando non è più pubblicato.
	public static function delete( int ...$ids ): int {
		global $wpdb;
		if ( ! $ids ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- un %d per ogni id.
		$files = Db::col( $wpdb->prepare( 'SELECT file FROM %i WHERE file IS NOT NULL AND id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', Db::table( 'chatbot_sources' ), ...$ids ) );
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- come sopra.
		$count = Db::query( $wpdb->prepare( "DELETE FROM %i WHERE type <> 'post' AND id IN (" . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', Db::table( 'chatbot_sources' ), ...$ids ) );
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
			$value         = 'title' === $key ? Knowledge::plain( sanitize_text_field( $value ) ) : $value;
			$value         = in_array( $key, [ 'content', 'context' ], true ) ? trim( Knowledge::plain( $value ) ) : $value;
			$input[ $key ] = '' === $value && in_array( $key, [ 'context', 'lang' ], true ) ? null : $value;
		}
		return $input;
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
