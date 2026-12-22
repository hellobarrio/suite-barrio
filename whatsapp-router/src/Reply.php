<?php

namespace BarrioWhatsappRouter;

/**
 * Da un passo della chat di un sito ai messaggi di WhatsApp. Gli id dei pulsanti portano il sito, perché un pulsante
 * di un messaggio vecchio si tocca anche dopo aver cambiato sito: choice:{sito}:{n}, confirm:{sito}:{attesa},
 * cancel:{sito}:{attesa}, undo:{sito}:{riga del registro}, site:{sito}.
 */
final class Reply {

	private const TEXT    = 4096;
	private const BODY    = 1024;
	private const BUTTONS = 3;
	private const ROWS    = 10;

	// Fin qui si accorciano i valori di ciò che cambia una funzione in attesa, poi si tolgono le righe.
	private const SHORT = 40;

	// Una riga whole, come il codice di un file: circa tre messaggi.
	private const WHOLE = 3 * self::TEXT;

	/**
	 * I messaggi di un passo. sources: i nomi delle fonti delle ricerche sul web ancora da mostrare, che vanno in fondo al
	 * testo dopo del modello, anche di un passo dopo, o da soli alla fine dei passi.
	 *
	 * @param array<string, mixed> $step
	 * @param list<string>         $sources
	 * @param-out list<string>     $sources
	 * @return list<array<string, mixed>>
	 */
	public static function messages( array $step, int $site, array &$sources = [] ): array {
		$messages = [];
		// L'ultimo testo del modello, che con Conferma può andare nel messaggio delle funzioni in attesa.
		$said = '';
		foreach ( (array) ( $step['messages'] ?? [] ) as $message ) {
			$message  = (array) $message;
			$messages = [ ...$messages, ...self::texts( $said ) ];
			$said     = '';
			if ( isset( $message['sources'] ) ) {
				$titles  = array_map( static fn( mixed $source ): string => trim( (string) ( ( (array) $source )['title'] ?? '' ) ), (array) $message['sources'] );
				$sources = array_values( array_unique( array_filter( [ ...$sources, ...$titles ] ) ) );
			} elseif ( 'model' === ( $message['role'] ?? '' ) && ! isset( $message['choices'] ) ) {
				$said = trim( (string) ( $message['text'] ?? '' ) );
				if ( '' !== $said && $sources ) {
					$said   .= "\n\n" . self::sources( $sources );
					$sources = [];
				}
			} else {
				$messages = [
					...$messages,
					...match ( true ) {
						isset( $message['choices'] ) => self::choices( (string) $message['text'], array_values( array_map( 'strval', (array) $message['choices'] ) ), $site ),
						isset( $message['calls'] ) => self::calls( (array) $message['calls'], $site ),
						isset( $message['images'] ) => self::images( (array) $message['images'] ),
						default => [],
					},
				];
			}
		}
		$confirm = 'confirm' === ( $step['next'] ?? '' ) && ! empty( $step['confirm'] );
		$lines   = '';
		if ( $confirm ) {
			$calls = array_values( array_map( [ self::class, 'pending' ], (array) $step['confirm'] ) );
			// La frase che annuncia la modifica sta sopra le funzioni in attesa, nello stesso messaggio, se lascia almeno
			// metà del corpo a ciò che cambiano.
			$room  = self::BODY - mb_strlen( $said ) - 2;
			$lines = '' !== $said && $room >= self::BODY / 2 ? self::waiting( $calls, $room ) : '';
			if ( '' !== $lines && mb_strlen( $lines ) <= $room ) {
				$lines = "{$said}\n\n{$lines}";
				$said  = '';
			} else {
				$lines = self::waiting( $calls, self::BODY );
			}
		}
		$messages = [ ...$messages, ...self::texts( $said ) ];
		if ( $confirm ) {
			$wait     = (int) ( $step['wait'] ?? 0 );
			$messages = [
				...$messages,
				...self::interactive(
					$lines,
					__( 'Confirm what the AI asks?', 'barrio-whatsapp-router' ),
					self::buttons(
						[
							"confirm:{$site}:{$wait}" => __( 'Confirm', 'barrio-whatsapp-router' ),
							"cancel:{$site}:{$wait}"  => __( 'Cancel', 'barrio-whatsapp-router' ),
						]
					)
				),
			];
		}
		if ( 'model' !== ( $step['next'] ?? '' ) && $sources ) {
			$messages = [ ...$messages, ...self::texts( self::sources( $sources ) ) ];
			$sources  = [];
		}
		return $messages;
	}

	/**
	 * Un testo, in più messaggi oltre i 4096 caratteri: a un a capo o a uno spazio, se ce n'è.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function texts( string $text ): array {
		$texts = [];
		$text  = trim( $text );
		while ( mb_strlen( $text ) > self::TEXT ) {
			$part    = mb_substr( $text, 0, self::TEXT );
			$cut     = mb_strrpos( $part, "\n" ) ?: mb_strrpos( $part, ' ' ) ?: self::TEXT;
			$texts[] = mb_substr( $text, 0, $cut );
			$text    = ltrim( mb_substr( $text, $cut ) );
		}
		return array_map(
			static fn( string $body ): array => [
				'type' => 'text',
				'text' => [ 'body' => $body ],
			],
			'' === $text ? $texts : [ ...$texts, $text ]
		);
	}

	/**
	 * Una lista fino a 10 righe, con il pulsante che la apre (al più 20 caratteri). Una riga ha un titolo di al più 24
	 * caratteri: un testo più lungo va per intero anche nella descrizione, di al più 72. Con titolo e descrizione, la
	 * descrizione c'è sempre.
	 *
	 * @param array<string, string|array{string, string}> $rows Per id, il testo, o il titolo e la descrizione.
	 * @return array<string, mixed>
	 */
	public static function list( string $button, array $rows ): array {
		$list = [];
		foreach ( array_slice( $rows, 0, self::ROWS, true ) as $id => $text ) {
			[ $title, $description ] = is_array( $text ) ? $text : [ $text, mb_strlen( $text ) > 24 ? $text : '' ];
			$list[]                  = [
				'id'    => (string) $id,
				'title' => mb_strimwidth( $title, 0, 24, '…' ),
			] + ( '' === $description ? [] : [ 'description' => mb_strimwidth( $description, 0, 72, '…' ) ] );
		}
		return [
			'type'   => 'list',
			'action' => [
				'button'   => $button,
				'sections' => [
					[
						'title' => $button,
						'rows'  => $list,
					],
				],
			],
		];
	}

	/**
	 * Il messaggio interattivo con il testo come corpo; un testo troppo lungo per il corpo va prima, da solo, e il corpo
	 * è short.
	 *
	 * @param array<string, mixed> $interactive
	 * @return list<array<string, mixed>>
	 */
	public static function interactive( string $text, string $short, array $interactive ): array {
		$long = mb_strlen( $text ) > ( 'list' === $interactive['type'] ? self::TEXT : self::BODY );
		return [
			...( $long ? self::texts( $text ) : [] ),
			[
				'type'        => 'interactive',
				'interactive' => [
					'type'   => $interactive['type'],
					'body'   => [ 'text' => $long ? $short : $text ],
					'action' => $interactive['action'],
				],
			],
		];
	}

	/**
	 * Una funzione in attesa come la manda il sito: l'etichetta e le righe di ciò che cambia.
	 *
	 * @return array{label: string, lines: list<array{string, string, bool}>, more: bool}
	 */
	private static function pending( mixed $call ): array {
		$call = (array) $call;
		return [
			'label' => (string) ( $call['label'] ?? '' ),
			'lines' => array_values( array_map( [ self::class, 'line' ], array_filter( (array) ( $call['lines'] ?? [] ), 'is_array' ) ) ),
			'more'  => false,
		];
	}

	/**
	 * Una riga whole (un indirizzo, il codice) si legge intera prima di confermare; oltre WHOLE dice quanto manca.
	 *
	 * @param array<mixed> $line
	 * @return array{string, string, bool}
	 */
	private static function line( array $line ): array {
		$value  = (string) ( $line['value'] ?? '' );
		$length = mb_strlen( $value );
		return [
			(string) ( $line['label'] ?? '' ),
			$length > self::WHOLE
				/* translators: 1: the beginning of a long text, 2: how many characters are left out */
				? sprintf( __( '%1$s… (%2$s more characters, not shown here)', 'barrio-whatsapp-router' ), mb_substr( $value, 0, self::WHOLE ), number_format_i18n( $length - self::WHOLE ) )
				: $value,
			! empty( $line['whole'] ),
		];
	}

	/**
	 * Le funzioni in attesa, ognuna con sotto le righe di ciò che cambia, entro room caratteri se si può: prima si
	 * accorciano i valori più lunghi, fino a SHORT, poi si tolgono le righe dalla fine, con "e altro". Le etichette e le
	 * righe whole restano tutte: oltre il corpo, interactive() manda il testo prima, da solo, e allora niente si accorcia.
	 *
	 * @param list<array{label: string, lines: list<array{string, string, bool}>, more: bool}> $calls
	 */
	private static function waiting( array $calls, int $room ): string {
		$width = max( [ 0, ...array_map( 'mb_strlen', array_column( array_merge( ...array_column( $calls, 'lines' ) ), 1 ) ) ] );
		$text  = self::shown( $calls, $width );
		$whole = array_map( static fn( array $call ): array => [ 'lines' => array_values( array_filter( $call['lines'], static fn( array $line ): bool => $line[2] ) ) ] + $call, $calls );
		if ( mb_strlen( self::shown( $whole, 0 ) ) > self::BODY ) {
			return $text;
		}
		while ( mb_strlen( $text ) > $room && $width > self::SHORT ) {
			$text = self::shown( $calls, --$width );
		}
		$i = count( $calls ) - 1;
		while ( $i >= 0 && mb_strlen( $text ) > $room ) {
			$cut = array_key_last( array_filter( $calls[ $i ]['lines'], static fn( array $line ): bool => ! $line[2] ) );
			if ( null === $cut ) {
				--$i;
				continue;
			}
			$calls[ $i ] = [
				'label' => $calls[ $i ]['label'],
				'lines' => array_values( array_diff_key( $calls[ $i ]['lines'], [ $cut => true ] ) ),
				'more'  => true,
			];
			$text        = self::shown( $calls, $width );
		}
		return $text;
	}

	/** @param list<array{label: string, lines: list<array{string, string, bool}>, more: bool}> $calls */
	private static function shown( array $calls, int $width ): string {
		return implode(
			"\n",
			array_map(
				static fn( array $call ): string => implode(
					"\n  ",
					[
						"• {$call['label']}",
						...array_map( static fn( array $line ): string => ( '' === $line[0] ? '' : "{$line[0]}: " ) . ( $line[2] ? $line[1] : mb_strimwidth( $line[1], 0, $width, '…' ) ), $call['lines'] ),
						...( $call['more'] ? [ __( 'and more', 'barrio-whatsapp-router' ) ] : [] ),
					]
				),
				$calls
			)
		);
	}

	/**
	 * Fino a 3 pulsanti di risposta.
	 *
	 * @param array<string, string> $buttons Per id, il titolo (al più 20 caratteri).
	 * @return array<string, mixed>
	 */
	private static function buttons( array $buttons ): array {
		$list = [];
		foreach ( $buttons as $id => $title ) {
			$list[] = [
				'type'  => 'reply',
				'reply' => [
					'id'    => (string) $id,
					'title' => mb_strimwidth( $title, 0, 20, '…' ),
				],
			];
		}
		return [
			'type'   => 'button',
			'action' => [ 'buttons' => $list ],
		];
	}

	/**
	 * Le scelte (al più 20 caratteri, la domanda al più 1024): pulsanti fino a 3, una lista fino a 10.
	 *
	 * @param list<string> $choices
	 * @return list<array<string, mixed>>
	 */
	private static function choices( string $question, array $choices, int $site ): array {
		$ids = array_map( static fn( int $index ): string => "choice:{$site}:{$index}", array_keys( $choices ) );
		return self::interactive(
			$question,
			$question,
			count( $choices ) <= self::BUTTONS
				? self::buttons( array_combine( $ids, $choices ) )
				: self::list( __( 'Choose', 'barrio-whatsapp-router' ), array_combine( $ids, $choices ) )
		);
	}

	/**
	 * Le funzioni eseguite, tranne le letture, una riga ciascuna con il link per aprire ciò che toccano; Annulla con un
	 * pulsante per una modifica, una lista per più modifiche (al più 10 per lista), con il titolo di ciò che toccano
	 * (title, da un sito che lo manda) e la funzione sotto.
	 *
	 * @param array<mixed> $calls
	 * @return list<array<string, mixed>>
	 */
	private static function calls( array $calls, int $site ): array {
		// Le letture no (ogni modifica riuscita ha Annulla, e un annullamento dalla chat la sua riga): in chat sarebbero
		// solo rumore.
		$calls = array_values(
			array_filter(
				array_map( static fn( mixed $call ): array => (array) $call, $calls ),
				static fn( array $call ): bool => 'ok' !== ( $call['status'] ?? '' ) || ! empty( $call['undo'] ) || 'undo-change' === ( $call['name'] ?? '' )
			)
		);
		if ( ! $calls ) {
			return [];
		}
		$lines = implode(
			"\n",
			array_map(
				static fn( array $call ): string => match ( $call['status'] ?? '' ) {
					'ok' => '✓ ' . $call['label'] . ( empty( $call['link'] ) ? '' : "\n{$call['link']}" ),
					/* translators: %s: what the AI was asked to do */
					'cancelled' => '– ' . sprintf( __( '%s: cancelled', 'barrio-whatsapp-router' ), $call['label'] ),
					default => '✗ ' . $call['label'] . ( empty( $call['message'] ) ? '' : ": {$call['message']}" ),
				},
				$calls
			)
		);
		$undo  = array_values( array_filter( $calls, static fn( array $call ): bool => ! empty( $call['undo'] ) ) );
		if ( ! $undo ) {
			return self::texts( $lines );
		}
		$short = __( 'Undo a change', 'barrio-whatsapp-router' );
		if ( 1 === count( $undo ) ) {
			return self::interactive( $lines, $short, self::buttons( [ "undo:{$site}:{$undo[0]['undo']}" => __( 'Undo', 'barrio-whatsapp-router' ) ] ) );
		}
		$messages = [];
		foreach ( array_chunk( $undo, self::ROWS ) as $index => $chunk ) {
			$rows = [];
			foreach ( $chunk as $call ) {
				$title                                  = (string) ( $call['title'] ?? '' );
				$rows[ "undo:{$site}:{$call['undo']}" ] = '' === $title ? (string) $call['label'] : [ self::middle( $title ), (string) $call['label'] ];
			}
			$messages = [ ...$messages, ...self::interactive( $index ? $short : $lines, $short, self::list( $short, $rows ) ) ];
		}
		return $messages;
	}

	// Un titolo oltre i 24 caratteri di una riga accorciato nel mezzo: i file di WhatsApp si distinguono dalla fine.
	private static function middle( string $title ): string {
		return mb_strlen( $title ) > 24 ? mb_substr( $title, 0, 12 ) . '…' . mb_substr( $title, -11 ) : $title;
	}

	/**
	 * Le immagini con il file JPEG o PNG entro 5 MB che il sito dà (file): una con didascalia, da 2 a 10 in un carosello,
	 * in cui ogni scheda vuole un pulsante (Apri, al media). Le altre, come i WebP, con il link nel testo.
	 *
	 * @param array<mixed> $images
	 * @return list<array<string, mixed>>
	 */
	private static function images( array $images ): array {
		$images = array_map( static fn( mixed $image ): array => (array) $image, $images );
		$files  = array_values( array_filter( $images, static fn( array $image ): bool => ! empty( $image['file'] ) ) );
		$links  = array_filter( $images, static fn( array $image ): bool => empty( $image['file'] ) );
		$out    = match ( count( $files ) ) {
			0 => [],
			1 => [
				[
					'type'  => 'image',
					'image' => [ 'link' => (string) $files[0]['file'] ] + ( empty( $files[0]['title'] ) ? [] : [ 'caption' => mb_strimwidth( (string) $files[0]['title'], 0, self::BODY, '…' ) ] ),
				],
			],
			default => [
				[
					'type'        => 'interactive',
					'interactive' => [
						'type'   => 'carousel',
						'body'   => [ 'text' => __( 'The images from the site:', 'barrio-whatsapp-router' ) ],
						'action' => [
							'cards' => array_map(
								static fn( int $index, array $image ): array => [
									'card_index' => $index,
									'type'       => 'cta_url',
									'header'     => [
										'type'  => 'image',
										'image' => [ 'link' => (string) $image['file'] ],
									],
								] + ( empty( $image['title'] ) ? [] : [ 'body' => [ 'text' => mb_strimwidth( (string) $image['title'], 0, 160, '…' ) ] ] ) + [
									'action' => [
										'name'       => 'cta_url',
										'parameters' => [
											'display_text' => __( 'Open', 'barrio-whatsapp-router' ),
											'url'          => (string) ( $image['url'] ?? $image['file'] ),
										],
									],
								],
								array_keys( $files ),
								$files
							),
						],
					],
				],
			],
		};
		$text = implode( "\n", array_map( static fn( array $image ): string => ( empty( $image['title'] ) ? '' : "{$image['title']}: " ) . $image['url'], $links ) );
		return [ ...$out, ...self::texts( $text ) ];
	}

	/**
	 * Le fonti delle ricerche sul web del sito in una riga, con i loro titoli, che sono i domini dei siti: i link sono
	 * di Google, lunghi, e restano nella pagina.
	 *
	 * @param list<string> $titles
	 */
	private static function sources( array $titles ): string {
		/* translators: %s: names of the sites found by a web search, separated by commas */
		return sprintf( __( 'Sources: %s', 'barrio-whatsapp-router' ), implode( ', ', $titles ) );
	}
}
