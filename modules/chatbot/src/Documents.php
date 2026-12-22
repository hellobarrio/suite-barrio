<?php

namespace BarrioSuite\Chatbot;

use BarrioSuite\Ai;
use BarrioSuite\AiUsage;
use BarrioSuite\Folder;
use WP_Error;
use WP_REST_Request;
use ZipArchive;

/**
 * I documenti della conoscenza: il file aspetta nella cartella protetta finché WP-Cron non ne ha estratto il testo, poi
 * si elimina. Un documento collegato si legge dove sta, in uploads, e il file resta: si rilegge quando cambia
 * (compare()). PDF e immagini li trascrive Gemini, che fa anche da OCR; DOCX, TXT e MD si leggono qui. Il Contesto lo
 * scrive Gemini dal documento intero, una volta sola: poi è di chi lo corregge.
 *
 * @phpstan-type Read array{text: string, context: string|null, next: int|null}
 */
final class Documents {

	// MD come testo semplice: WordPress non ammette text/markdown.
	private const TYPES = [
		'pdf'      => 'application/pdf',
		'docx'     => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
		'txt'      => 'text/plain',
		'md'       => 'text/plain',
		'jpg|jpeg' => 'image/jpeg',
		'png'      => 'image/png',
		'webp'     => 'image/webp',
	];

	// Come gli allegati della chat: Gemini riceve il file intero a ogni richiesta.
	private const BYTES = 20 * MB_IN_BYTES;

	// ponytail: 5 pagine di un PDF per richiesta, perché la trascrizione stia nei 60 secondi di Ai: 5 pagine fitte di
	// testo ne chiedono circa 30. Ogni richiesta rimanda il PDF intero: N pagine costano N/5 volte i loro token in
	// ingresso; per i PDF lunghi, dividerli in PHP.
	private const PAGES = 5;

	// Il PDF più lungo che si legge: il costo cresce con il quadrato delle pagine, e un catalogo di 400 collegato in una
	// pagina costerebbe 8 milioni di token.
	private const MAX_PAGES = 200;

	// Il word/document.xml più grande che si legge: uno zip piccolo può gonfiarsi molto, e leggerlo chiede qualche volta
	// la sua memoria.
	private const XML_BYTES = 20 * MB_IN_BYTES;

	private const CONTEXT = 'at most 400 characters, in the language of the document, that say what the whole document is, when and where it applies and for whom, with the dates, places and people exactly as the document writes them and nothing it does not say.';

	public static function max(): int {
		return min( self::BYTES, wp_max_upload_size() );
	}

	/** @return array<string, string> Estensione e tipo dei documenti collegati: le immagini linkate sono quasi sempre ingrandimenti di foto. */
	public static function linkable(): array {
		return array_filter( self::TYPES, static fn( string $type ): bool => ! str_starts_with( $type, 'image/' ) );
	}

	public static function dir(): string {
		return wp_upload_dir( null, false )['basedir'] . '/barrio-suite/chatbot';
	}

	// Un documento caricato: titolo (di default il nome del file) e lingua come quelli di un testo.
	public static function upload( WP_REST_Request $request ): int|WP_Error {
		$file = self::check( $request->get_file_params()['file'] ?? null );
		if ( is_string( $file ) ) {
			return new WP_Error( 'barrio_chatbot_file', $file, [ 'status' => 400 ] );
		}
		$name  = bin2hex( random_bytes( 16 ) ) . ".{$file['ext']}";
		$title = $request['title'] ?? '';
		Folder::protect( self::dir() );
		// Prima il file e poi la riga: un giro di WP-Cron in corso non deve trovare la riga senza il file.
		// rename() e non move_uploaded_file(), come i file dei form: accetta anche i file temporanei dei test.
		if ( ! rename( $file['tmp_name'], self::dir() . "/{$name}" ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			return new WP_Error( 'barrio_chatbot_file', __( 'The file could not be uploaded. Please try again.', 'barrio-suite' ), [ 'status' => 500 ] );
		}
		$id = SourceRepository::save(
			null,
			[
				'title' => '' === $title ? pathinfo( $file['name'], PATHINFO_FILENAME ) : $title,
				'lang'  => $request['lang'] ?? null,
			],
			$name
		);
		if ( is_wp_error( $id ) ) {
			wp_delete_file( self::dir() . "/{$name}" );
		}
		return $id;
	}

	/**
	 * Un passo dell'estrazione del primo documento che aspetta: un gruppo di pagine di un PDF, un'immagine, o un file da
	 * leggere qui con il suo Contesto. Ciò che non si legge (il file manca, non ha testo, è troppo lungo) lascia l'errore
	 * ed elimina il file caricato; dopo un errore di Google il file resta, e si riprova dalla stessa pagina. Con le
	 * richieste del mese finite aspetta: i documenti sono la spesa più grande del chatbot.
	 *
	 * @param list<string> $types
	 * @param bool         $linked Anche quelli collegati, solo con il chatbot acceso: partono da soli.
	 * @param list<int>    $failed Le fonti che in questo giro hanno già avuto un errore.
	 * @return bool Se ne possono restare altri.
	 */
	public static function extract( array $types, bool $linked, array &$failed ): bool {
		$source = AiUsage::full( 'chatbot' ) ? null : SourceRepository::waiting( $types, $linked, $failed );
		if ( null === $source ) {
			return false;
		}
		$link = SourceType::Link->value === $source['type'];
		$path = $link ? (string) get_attached_file( (int) $source['post_id'] ) : self::dir() . "/{$source['file']}";
		$md5  = $link && is_file( $path ) ? ( md5_file( $path ) ?: null ) : null;
		// Sostituito a metà da chi non passa dagli hook di WordPress: si ricomincia dalla prima pagina.
		if ( null !== $md5 && $source['page'] > 1 && $md5 !== $source['checksum'] ) {
			SourceRepository::reset( $source['id'] );
			return true;
		}
		SourceRepository::start( $source['id'] );
		$file = match ( true ) {
			! is_file( $path ) => $link ? __( 'The file is missing.', 'barrio-suite' ) : __( 'The file is missing: upload it again.', 'barrio-suite' ),
			// Senza il limite degli upload: il file è già sul sito.
			$link => self::verify( $path, $path, self::BYTES, false ),
			default => [ 'ext' => pathinfo( (string) $source['file'], PATHINFO_EXTENSION ) ],
		};
		$read = match ( true ) {
			is_string( $file ) => $file,
			in_array( $file['ext'], [ 'docx', 'txt', 'md' ], true ) => self::read( $path, $file['ext'] ),
			default => self::transcribe( $path, $file['ext'], $source['page'] ),
		};
		if ( is_array( $read ) && $source['length'] + mb_strlen( $read['text'] ) > SourceRepository::LENGTH ) {
			$read = self::too_long();
		}
		if ( is_wp_error( $read ) ) {
			// Con l'MD5, perché compare() non lo prenda per un file nuovo e non lo rimetta in testa ogni notte.
			SourceRepository::fail(
				$source['id'],
				$read->get_error_message(),
				[
					'hash'     => null,
					'checksum' => $md5,
				]
			);
			$failed[] = $source['id'];
			$next     = SourceRepository::waiting( $types, $linked, $failed );
			return Knowledge::refused( $read ) && null !== $next && ! $next['failed'];
		}
		if ( is_string( $read ) ) {
			SourceRepository::unreadable( $source['id'], $read, $md5 );
		} elseif ( ! SourceRepository::extracted( $source['id'], $source['page'], $read['text'], $read['context'], $read['next'], $md5 ) || null !== $read['next'] ) {
			return true;
		}
		// Il file di un documento collegato è della Libreria media.
		if ( ! $link ) {
			wp_delete_file( $path );
		}
		return true;
	}

	/**
	 * I documenti collegati di $attachment, o tutti, il cui file non è più quello letto: si leggono di nuovo dalla prima
	 * pagina. Con l'MD5 e non con data e peso, che cambiano quando si sposta il sito e farebbero rileggere (e ripagare)
	 * tutto. Un file che manca, o troppo grande per leggerlo, non si confronta: lo dice la riga quando si legge.
	 */
	public static function compare( int $attachment = 0 ): void {
		$changed = false;
		foreach ( SourceRepository::links( $attachment ) as $link ) {
			$path = (string) get_attached_file( $link['post_id'] );
			$md5  = is_file( $path ) && filesize( $path ) <= self::BYTES ? md5_file( $path ) : false;
			if ( false !== $md5 && $md5 !== $link['checksum'] ) {
				SourceRepository::reset( $link['id'] );
				$changed = true;
			}
		}
		if ( $changed ) {
			Knowledge::schedule();
		}
	}

	/**
	 * update_attached_file e wp_update_attachment_metadata, che Sostituisci degli Agenti AI ed Enable Media Replace
	 * chiamano con il file nuovo già al suo posto. Con un percorso nuovo il primo vede ancora il vecchio: lo trova il
	 * secondo. Qualche plugin applica quei filtri senza l'allegato.
	 */
	public static function attached( mixed $value, mixed $attachment = 0 ): mixed {
		if ( is_numeric( $attachment ) && $attachment > 0 ) {
			self::compare( (int) $attachment );
		}
		return $value;
	}

	/**
	 * Il testo di un DOCX, TXT o MD, e il suo Contesto da Gemini.
	 *
	 * @return Read|string|WP_Error
	 */
	private static function read( string $path, string $ext ): array|string|WP_Error {
		$text = 'docx' === $ext ? self::docx( $path ) : (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- un file della cartella protetta o della Libreria media.
		if ( null === $text ) {
			return __( 'This DOCX file cannot be read.', 'barrio-suite' );
		}
		// Un testo salvato da Windows può non essere in UTF-8: "Testo Unicode" di Excel è UTF-16, con il BOM.
		$text = str_starts_with( $text, "\xFF\xFE" ) || str_starts_with( $text, "\xFE\xFF" ) ? mb_convert_encoding( $text, 'UTF-8', 'UTF-16' ) : $text;
		$text = mb_check_encoding( $text, 'UTF-8' ) ? $text : mb_convert_encoding( $text, 'UTF-8', 'Windows-1252' );
		$text = self::clean( str_starts_with( $text, "\u{FEFF}" ) ? substr( $text, 3 ) : $text );
		if ( '' === $text ) {
			return __( 'There is no text in this file.', 'barrio-suite' );
		}
		if ( mb_strlen( $text ) > SourceRepository::LENGTH ) {
			return self::too_long();
		}
		$context = self::generate( 'Write the context of this document, for a chatbot that answers questions with it: ' . self::CONTEXT . " Plain text, without Markdown.\n\nThe document:\n{$text}", Ai::thinking() );
		return is_wp_error( $context ) ? $context : [
			'text'    => $text,
			'context' => self::context( $context ),
			'next'    => null,
		];
	}

	/**
	 * Un'immagine, o le pagine di un PDF da $page, trascritte da Gemini; con la prima anche il Contesto, che Gemini scrive
	 * vedendo il PDF intero. Quante pagine ha il PDF lo dice lui.
	 *
	 * @return Read|string|WP_Error
	 */
	private static function transcribe( string $path, string $ext, int $page ): array|string|WP_Error {
		$pdf   = 'pdf' === $ext;
		$last  = $page + self::PAGES - 1;
		$first = 1 === $page;
		// Le righe in una lista: in una stringa sola, Gemini a volte le unisce, e le tabelle perdono le loro.
		$properties = [
			'lines' => [
				'type'  => 'ARRAY',
				'items' => [ 'type' => 'STRING' ],
			],
		] + ( $pdf ? [ 'pages' => [ 'type' => 'INTEGER' ] ] : [] ) + ( $first ? [ 'context' => [ 'type' => 'STRING' ] ] : [] );
		$json       = self::generate(
			( $pdf ? "Transcribe pages {$page} to {$last} of this PDF document" : 'Transcribe this image' ) . ", for a chatbot that answers questions with it.\n"
			. '- lines: all its text as it is written, in its language, from top to bottom, one item for each title, paragraph, list item and table row: every word, number, price and date, handwritten too. In a table row, the cells separated by " | ". Describe in one line, in square brackets, a picture that says something the text does not, such as a map. Plain text, without Markdown or comments.'
			. ( $pdf ? " Only pages {$page} to {$last}; empty if the document ends before page {$page}.\n- pages: how many pages the whole document has." : '' )
			. ( $first ? "\n- context: " . self::CONTEXT : '' ),
			[
				'responseMimeType' => 'application/json',
				'responseSchema'   => [
					'type'       => 'OBJECT',
					'properties' => $properties,
					'required'   => array_keys( $properties ),
				],
			] + Ai::thinking(),
			[
				[
					'inlineData' => [
						'mimeType' => self::TYPES[ 'jpg' === $ext ? 'jpg|jpeg' : $ext ],
						// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- un file della cartella protetta o della Libreria media, nel formato di inlineData.
						'data'     => base64_encode( (string) file_get_contents( $path ) ),
					],
				],
			]
		);
		$json       = is_wp_error( $json ) ? $json : json_decode( $json, true );
		if ( ! is_array( $json ) ) {
			return $json instanceof WP_Error ? $json : new WP_Error( 'barrio_ai_json', __( 'The answer of Google is not valid. Try again, or choose another model.', 'barrio-suite' ), [ 'status' => 502 ] );
		}
		$pages = (int) ( $json['pages'] ?? 0 );
		if ( $first && $pages > self::MAX_PAGES ) {
			/* translators: 1: number of pages of a PDF, 2: maximum number of pages. */
			return sprintf( __( 'This PDF has %1$d pages, and the chatbot reads up to %2$d: split it into shorter files.', 'barrio-suite' ), $pages, self::MAX_PAGES );
		}
		$text = self::clean( implode( "\n", array_filter( (array) ( $json['lines'] ?? [] ), 'is_string' ) ) );
		if ( $first && '' === $text ) {
			return __( 'There is no text in this file.', 'barrio-suite' );
		}
		return [
			'text'    => $text,
			'context' => $first ? self::context( $json['context'] ?? '' ) : null,
			'next'    => $pdf && '' !== $text && $last < $pages ? $last + 1 : null,
		];
	}

	/**
	 * Il testo di word/document.xml, a righe: un paragrafo per riga, le celle di una riga di tabella separate da " | ",
	 * senza le parti eliminate con le revisioni né i codici dei campi. null se il file non si legge.
	 */
	private static function docx( string $path ): ?string {
		$zip = new ZipArchive();
		if ( true !== $zip->open( $path, ZipArchive::RDONLY ) ) {
			return null;
		}
		$stat = $zip->statName( 'word/document.xml' );
		$xml  = is_array( $stat ) && $stat['size'] <= self::XML_BYTES ? $zip->getFromName( 'word/document.xml' ) : false;
		$zip->close();
		if ( ! is_string( $xml ) ) {
			return null;
		}
		// Un <w:del/> vuoto segna un a capo cancellato: non apre niente da togliere.
		$xml = (string) preg_replace( '#<w:(del|moveFrom|instrText)\b[^>]*(?<!/)>.*?</w:\1>#s', '', $xml );
		$xml = (string) preg_replace_callback( '#<w:tc\b.*?</w:tc>#s', static fn( array $cell ): string => str_replace( '</w:p>', ' ', $cell[0] ) . ' | ', $xml );
		$xml = (string) preg_replace( [ '#<w:tab\b[^>]*/>#', '#( \| )?</w:tr>|</w:p>|<w:(br|cr)\b[^>]*/>#' ], [ ' ', "\n" ], $xml );
		// Senza uno spazio al posto dei tag: una parola può essere divisa tra più tag.
		return html_entity_decode( wp_strip_all_tags( $xml ), ENT_QUOTES | ENT_XML1, 'UTF-8' );
	}

	/**
	 * Un file caricato, controllato come i file dei form.
	 *
	 * @param mixed $upload Un elemento di $_FILES.
	 * @return array{tmp_name: string, name: string, ext: string}|string Il file controllato, o il messaggio di errore.
	 */
	private static function check( mixed $upload ): array|string {
		$error = is_array( $upload ) ? ( $upload['error'] ?? null ) : null;
		if ( in_array( $error, [ UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ], true ) ) {
			return self::too_large( self::max() );
		}
		$file = is_array( $upload ) && is_string( $upload['tmp_name'] ?? null ) && is_file( $upload['tmp_name'] ) ? $upload['tmp_name'] : '';
		if ( UPLOAD_ERR_OK !== $error || '' === $file || ! is_string( $upload['name'] ?? null ) ) {
			return __( 'The file could not be uploaded. Please try again.', 'barrio-suite' );
		}
		$name    = wp_basename( $upload['name'] );
		$checked = self::verify( $file, $name, self::max(), true );
		return is_string( $checked ) ? $checked : [
			'tmp_name' => $file,
			'name'     => $name,
		] + $checked;
	}

	/**
	 * L'estensione del file $path di nome $name, dal contenuto e dal nome: al più $max byte, non vuoto, di uno dei tipi
	 * (le immagini solo con $images). Un DOCX solo se il server ha ZipArchive, un PDF solo con l'intestazione dei PDF.
	 *
	 * @return array{ext: string}|string L'estensione, o il messaggio di errore.
	 */
	private static function verify( string $path, string $name, int $max, bool $images ): array|string {
		$types = array_filter( class_exists( ZipArchive::class ) ? self::TYPES : array_diff_key( self::TYPES, [ 'docx' => true ] ), static fn( string $type ): bool => $images || ! str_starts_with( $type, 'image/' ) );
		$size  = (int) filesize( $path );
		if ( $size > $max ) {
			return self::too_large( $max );
		}
		if ( 0 === $size ) {
			return __( 'The file is empty.', 'barrio-suite' );
		}
		$checked = wp_check_filetype_and_ext( $path, sanitize_file_name( wp_basename( $name ) ), $types );
		$ext     = strtolower( (string) $checked['ext'] );
		// WordPress accetta come PDF un file che non riconosce: Gemini lo rifiuterebbe a ogni tentativo.
		$pdf = 'pdf' !== $ext || str_contains( (string) file_get_contents( $path, false, null, 0, 1024 ), '%PDF-' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- l'inizio del file.
		if ( ! $checked['type'] || '' === $ext || ! $pdf ) {
			return sprintf(
				/* translators: %s: allowed file extensions, for example "PDF, DOCX". */
				__( 'This file type is not allowed. Accepted formats: %s.', 'barrio-suite' ),
				strtoupper( str_replace( '|', ', ', implode( ', ', array_keys( $types ) ) ) )
			);
		}
		return [ 'ext' => 'jpeg' === $ext ? 'jpg' : $ext ];
	}

	/**
	 * Come Ai::generate(), senza la descrizione del sito: è scritta per i testi dell'admin, e un Contesto deve dire solo
	 * ciò che dice il documento.
	 *
	 * @param array<string, mixed>       $config
	 * @param list<array<string, mixed>> $parts
	 */
	private static function generate( string $prompt, array $config, array $parts = [] ): string|WP_Error {
		$answer = Ai::ask(
			[
				'contents'         => [
					[
						'role'  => 'user',
						'parts' => [ ...$parts, [ 'text' => $prompt ] ],
					],
				],
				'generationConfig' => $config,
			]
		);
		$tokens = Ai::used( $answer );
		// Una risposta vuota o troncata si paga come le altre.
		if ( ! is_wp_error( $answer ) || $tokens[0] ) {
			AiUsage::count( 'chatbot', 1, ...$tokens, automatic: true );
		}
		return is_wp_error( $answer ) ? $answer : $answer['text'];
	}

	// Testo semplice a righe, come quello dei contenuti.
	private static function clean( string $text ): string {
		return Knowledge::lines( Knowledge::plain( $text ) );
	}

	private static function context( mixed $context ): ?string {
		$context = trim( mb_substr( self::clean( is_string( $context ) ? $context : '' ), 0, 500 ) );
		return '' === $context ? null : $context;
	}

	private static function too_large( int $max ): string {
		/* translators: %s: maximum size, for example "5 MB". */
		return sprintf( __( 'The file is too large. Maximum size: %s.', 'barrio-suite' ), size_format( $max ) );
	}

	private static function too_long(): string {
		/* translators: %s: a number of characters, for example "1,000,000". */
		return sprintf( __( 'The text of this file is longer than %s characters.', 'barrio-suite' ), number_format_i18n( SourceRepository::LENGTH ) );
	}
}
