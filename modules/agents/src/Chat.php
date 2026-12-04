<?php

namespace BarrioSuite\Agents;

use BarrioSuite\Ai;
use BarrioSuite\Database\Db;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * La chat degli Agenti AI: Gemini (src/Ai.php) con gli strumenti accesi per la chat come funzioni, eseguite come
 * l'utente loggato e senza il server MCP. La conversazione la tiene il server (Conversations) e una richiesta è un passo: il messaggio
 * di chi scrive, un turno del modello con le funzioni che chiede eseguite subito, le funzioni che aspettavano
 * Conferma o Annulla, oppure quelle del turno rimaste dal passo prima. Il browser chiede il passo dopo finché il modello
 * risponde con un testo: così nessuna richiesta supera i tempi degli hosting.
 *
 * @phpstan-import-type Row from Abilities
 * @phpstan-import-type File from Abilities
 * @phpstan-type Content array{role: 'user'|'model', parts: list<array<string, mixed>>}
 */
final class Chat {

	// I turni del modello dopo un messaggio di chi scrive: all'ultimo può solo rispondere con un testo.
	private const ROUNDS = 10;

	// Quanto pesano al più i file che il modello vede in un turno: gli allegati della conversazione ripartono a ogni
	// turno, i più recenti per primi.
	private const FILES = 20 * MB_IN_BYTES;

	// Dopo quanti secondi dall'inizio della richiesta non si esegue un'altra funzione del turno: il modello ne chiede
	// anche molte insieme (sette Genera il testo alternativo, un minuto) e le altre vanno al passo dopo.
	private const SECONDS = 20;

	/** @return array<string, array<string, mixed>> */
	public static function args( bool $first = false ): array {
		return [
			'message' => [
				'type'     => 'string',
				'pattern'  => '\S',
				'required' => $first,
			],
			// Per le funzioni in attesa: true le esegue, false le annulla. Senza default: un passo senza confirm non
			// annulla niente.
			'confirm' => [ 'type' => 'boolean' ],
		];
	}

	// Un passo alla volta per conversazione: due insieme (la pagina ricaricata mentre il primo gira) leggerebbero lo
	// stesso stato ed eseguirebbero le funzioni due volte. Il lock cade con la connessione.
	public static function step( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		global $wpdb;
		// Dal percorso: un id nel corpo della richiesta di una conversazione nuova non conta.
		$id = (int) ( $request->get_url_params()['id'] ?? 0 );
		if ( ! $id ) {
			return self::turn( $request, 0 );
		}
		$lock = 'barrio_agents_chat_' . md5( DB_NAME . '.' . $wpdb->prefix . $id ); // @phpstan-ignore constant.notFound (definita in wp-config.php)
		if ( '1' !== Db::var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
			return self::running();
		}
		try {
			return self::turn( $request, $id );
		} finally {
			Db::var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	private static function running(): WP_Error {
		return new WP_Error( 'barrio_agents_chat_running', __( 'The AI has not finished yet: try again.', 'barrio-suite' ), [ 'status' => 409 ] );
	}

	private static function waiting(): WP_Error {
		return new WP_Error( 'barrio_agents_chat_waiting', __( 'First confirm or cancel what the AI asks.', 'barrio-suite' ), [ 'status' => 409 ] );
	}

	// messages: ciò che il passo aggiunge alla pagina.
	private static function turn( WP_REST_Request $request, int $id ): WP_REST_Response|WP_Error {
		$chat = $id ? Conversations::find( $id ) : null;
		if ( $id && ! $chat ) {
			return Conversations::missing();
		}
		$contents = $chat['contents'] ?? [];
		$last     = $contents ? $contents[ count( $contents ) - 1 ] : null;
		$waiting  = $last ? self::calls( $last ) : [];
		$left     = self::left( $contents );
		$tools    = self::tools();
		$message  = trim( (string) $request['message'] );
		$until    = (float) ( $_SERVER['REQUEST_TIME_FLOAT'] ?? microtime( true ) ) + self::SECONDS;
		if ( '' !== $message ) {
			if ( $waiting ) {
				return self::waiting();
			}
			if ( $left ) {
				return self::running();
			}
			$files = $request->get_file_params();
			if ( $files && ! self::attachable() ) {
				return new WP_Error( 'barrio_agents_chat_files', __( 'You cannot attach files: it takes the permission to upload files and the Write switch of Media turned on for the chat.', 'barrio-suite' ), [ 'status' => 403 ] );
			}
			[ $parts, $calls ] = self::attach( $files );
			$added             = [
				[
					'role'  => 'user',
					'parts' => [ [ 'text' => $message ], ...$parts ],
				],
			];
			$shown             = [
				[
					'role' => 'user',
					'text' => $message,
				],
				// attached: non sono le risposte a delle funzioni del modello (undone()).
				...( $calls ? [
					[
						'calls'    => $calls,
						'attached' => true,
					],
				] : [] ),
			];
		} elseif ( $waiting ) {
			if ( null === $request['confirm'] ) {
				return self::waiting();
			}
			[ $answer, $calls ] = self::answer( $waiting, $tools, (bool) $request['confirm'], $until );
			$added              = [ $answer ];
			$shown              = [ [ 'calls' => $calls ] ];
		} elseif ( $last && $left ) {
			// Le risposte di un turno vanno al modello tutte insieme: si aggiungono a quelle del passo prima.
			[ $answer, $calls ] = self::answer( $left, $tools, true, $until );
			array_pop( $contents );
			$added = [
				[
					'role'  => 'user',
					'parts' => [ ...$last['parts'], ...$answer['parts'] ],
				],
			];
			$shown = [ [ 'calls' => $calls ] ];
		} elseif ( 'user' === ( $last['role'] ?? null ) ) {
			$model = Ai::turn( self::body( self::undone( $contents, $chat['messages'] ?? [] ), $tools ) );
			if ( is_wp_error( $model ) ) {
				return $model;
			}
			$added = [ $model ];
			$text  = trim( implode( '', array_column( array_filter( $model['parts'], static fn( array $part ): bool => empty( $part['thought'] ) ), 'text' ) ) );
			$shown = '' === $text ? [] : [
				[
					'role' => 'model',
					'text' => $text,
				],
			];
			$calls = self::calls( $model );
			if ( $calls && ! array_filter( $calls, static fn( array $call ): bool => self::confirms( $tools[ $call['name'] ?? '' ] ?? null, (array) ( $call['args'] ?? [] ) ) ) ) {
				[ $answer, $calls ] = self::answer( $calls, $tools, true, $until );
				$added[]            = $answer;
				$shown[]            = [ 'calls' => $calls ];
			}
		} else {
			return new WP_Error( 'barrio_agents_chat_answered', __( 'The AI has already answered: write a message.', 'barrio-suite' ), [ 'status' => 400 ] );
		}
		$contents = [ ...$contents, ...$added ];
		return new WP_REST_Response(
			[
				'id'       => Conversations::save( $id, $contents, [ ...$chat['messages'] ?? [], ...$shown ] ),
				'messages' => $shown,
			] + self::state( $contents, $tools )
		);
	}

	// Allegare file: chi può caricarli nei media, con la Scrittura dei Media accesa per la chat, come per Carica un file
	// nei media. Senza, il pulsante non c'è.
	public static function attachable(): bool {
		return current_user_can( 'upload_files' ) && Abilities::through( Channel::Chat, static fn(): bool => Abilities::can( 'media', 'write' ) );
	}

	// Una conversazione dell'utente da riaprire, con Annulla com'è adesso nel registro.
	public static function open( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$chat = Conversations::find( (int) $request['id'] );
		return $chat ? new WP_REST_Response(
			[
				'id'       => $chat['id'],
				'messages' => Log::with_undo( $chat['messages'] ),
			] + self::state( $chat['contents'], self::tools() )
		) : Conversations::missing();
	}

	/** @return list<string> I gruppi con almeno uno strumento che l'utente può usare nella chat. */
	public static function groups(): array {
		return array_values( array_unique( array_column( self::tools(), 'group' ) ) );
	}

	/**
	 * Se una funzione aspetta la Conferma: è destructive o mette qualcosa online subito (live), e non la ferma già
	 * Pubblicare spento, che la rifiuterebbe dopo una Conferma data per niente.
	 *
	 * @param Row|null             $row
	 * @param array<string, mixed> $args
	 */
	private static function confirms( ?array $row, array $args ): bool {
		if ( null === $row ) {
			return false;
		}
		// live con il nome di un argomento: solo se nasce acceso.
		$live = $row['live'] ?? false;
		return ( ! empty( $row['destructive'] ) || true === $live || ( $live && ! empty( $args[ $live ] ) ) )
			&& ! Abilities::through( Channel::Chat, static fn(): bool => Abilities::blocked( $row, $args ) );
	}

	/**
	 * L'etichetta di una funzione per la pagina, con il titolo di ciò che tocca.
	 *
	 * @param Row|null $row
	 */
	private static function label( ?array $row, string $name, string $title ): string {
		$label = $row['label'] ?? $name;
		return '' === $title ? $label : "{$label}: " . mb_strimwidth( $title, 0, 80, '…' );
	}

	/**
	 * confirm: le funzioni che aspettano Conferma o Annulla, perché almeno una la chiede (confirms()). next: model se il
	 * browser deve chiedere subito il passo dopo, confirm o user se aspetta chi scrive.
	 *
	 * @param list<Content>      $contents
	 * @param array<string, Row> $tools
	 * @return array{confirm: list<array<string, mixed>>, next: string}
	 */
	private static function state( array $contents, array $tools ): array {
		$last  = $contents[ count( $contents ) - 1 ];
		$calls = self::calls( $last );
		return [
			'confirm' => array_map(
				static function ( array $call ) use ( $tools ): array {
					$name = (string) ( $call['name'] ?? '' );
					$row  = $tools[ $name ] ?? null;
					return [
						'name'  => $name,
						'label' => self::label( $row, $name, $row ? Abilities::title( $row, (array) ( $call['args'] ?? [] ) ) : '' ),
						'args'  => (object) ( $call['args'] ?? [] ),
					];
				},
				$calls
			),
			'next'    => match ( true ) {
				'user' === $last['role'] => 'model',
				(bool) $calls => 'confirm',
				default => 'user',
			},
		];
	}

	/**
	 * Le funzioni chieste, eseguite come l'utente o annullate: le loro risposte per il modello e, in breve, per la
	 * pagina. Almeno una; passato until, le altre restano al passo dopo (left()).
	 *
	 * @param list<array<string, mixed>> $calls
	 * @param array<string, Row>         $tools
	 * @return array{Content, list<array<string, mixed>>}
	 */
	private static function answer( array $calls, array $tools, bool $run, float $until ): array {
		$parts   = [];
		$summary = [];
		foreach ( $calls as $call ) {
			if ( $run && $parts && microtime( true ) > $until ) {
				break;
			}
			$name = (string) ( $call['name'] ?? '' );
			$args = (array) ( $call['args'] ?? [] );
			$row  = $tools[ $name ] ?? null;
			// Prima di eseguirla: dopo un'eliminazione non si legge più. Di una lettura lo dice il risultato.
			$title  = $row && 'read' !== Abilities::toggle( $row ) ? Abilities::title( $row, $args ) : '';
			$result = match ( true ) {
				null === $row => new WP_Error( 'barrio_agents_tool', __( 'This tool does not exist or is turned off.', 'barrio-suite' ) ),
				! $run => new WP_Error( 'barrio_agents_cancelled', __( 'The user cancelled this call.', 'barrio-suite' ) ),
				default => Abilities::through( Channel::Chat, static fn(): mixed => wp_get_ability( Abilities::CATEGORY . "/{$name}" )?->execute( $args ) ),
			};
			$summary[] = self::summary( $name, $row, $result, (int) ( $args['id'] ?? 0 ), $run ? null : 'cancelled', $title );
			$parts[]   = [
				'functionResponse' => [
					'name'     => $name,
					'response' => is_wp_error( $result ) ? [ 'error' => $result->get_error_message() ] : [ 'output' => $result ],
				] + ( isset( $call['id'] ) ? [ 'id' => $call['id'] ] : [] ),
			];
		}
		return [
			[
				'role'  => 'user',
				'parts' => $parts,
			],
			$summary,
		];
	}

	/**
	 * Una funzione eseguita, in breve per la pagina.
	 *
	 * @param Row|null $row
	 * @return array<string, mixed>
	 */
	private static function summary( string $name, ?array $row, mixed $result, int $id = 0, ?string $status = null, string $title = '' ): array {
		$id   = $id ?: (int) ( is_array( $result ) ? $result['id'] ?? 0 : 0 );
		$post = ObjectType::Post === ( $row['object'] ?? null ) && ! is_wp_error( $result ) && $id > 0 && 'trash' !== get_post_status( $id );
		return [
			'name'    => $name,
			'label'   => self::label( $row, $name, $title ?: Abilities::name( $result ) ),
			'status'  => $status ?? LogStatus::of( $result )->value,
			'message' => is_wp_error( $result ) ? $result->get_error_message() : '',
			// Il contenuto toccato, da aprire nell'editor se chi scrive può: non nel cestino, che l'editor rifiuta.
			'link'    => $post && get_post_type_object( (string) get_post_type( $id ) )?->show_ui ? get_edit_post_link( $id, 'raw' ) : null,
			// La riga del registro da annullare, se la funzione ha cambiato qualcosa.
			'undo'    => Log::undoable(),
		];
	}

	/**
	 * I file allegati a un messaggio, caricati nella libreria come Carica un file nei media della chat, con la riga del
	 * registro e Annulla. Al modello il testo che li descrive e l'id del media (attachment), che files() rilegge a ogni
	 * turno; alla pagina le funzioni in breve, con il nome del file.
	 *
	 * @param array<string, File> $files Come in $_FILES, un file per chiave.
	 * @return array{list<array<string, mixed>>, list<array<string, mixed>>}
	 */
	private static function attach( array $files ): array {
		$row   = Abilities::rows()['media-upload'];
		$parts = [];
		$calls = [];
		foreach ( $files as $file ) {
			$name    = sanitize_file_name( $file['name'] );
			$result  = Abilities::through( Channel::Chat, static fn(): mixed => Abilities::execute( 'media-upload', [ 'execute' => static fn(): mixed => Abilities::attach( $file ) ] + $row, [] ) );
			$calls[] = [ 'label' => "{$row['label']}: {$name}" ] + self::summary( 'media-upload', $row, $result );
			if ( is_wp_error( $result ) ) {
				$parts[] = [ 'text' => "The file {$name} could not be uploaded: {$result->get_error_message()}" ];
			} elseif ( is_array( $result ) ) {
				$parts[] = [ 'text' => 'Attached file, now in the media library: ' . wp_json_encode( [ 'file' => $name ] + array_intersect_key( $result, array_flip( [ 'id', 'mime_type', 'source_url' ] ) ) ) ];
				$parts[] = [ 'attachment' => (int) $result['id'] ];
			}
		}
		return [ $parts, $calls ];
	}

	/**
	 * Gli allegati (attachment) come li vede il modello, riletti dai media a ogni turno, dai più recenti finché stanno
	 * in FILES.
	 *
	 * @param list<Content> $contents
	 * @return list<Content>
	 */
	private static function files( array $contents ): array {
		$left = self::FILES;
		for ( $i = count( $contents ) - 1; $i >= 0; $i-- ) {
			foreach ( $contents[ $i ]['parts'] as $j => $part ) {
				if ( isset( $part['attachment'] ) ) {
					$contents[ $i ]['parts'][ $j ] = self::file( (int) $part['attachment'], $left );
				}
			}
		}
		return $contents;
	}

	/**
	 * Un allegato per il modello, se pesa al più $left, che scala: un'immagine come la manda Testi alternativi, un PDF
	 * com'è. Degli altri tipi e di ciò che non sta il modello ha solo il testo che lo descrive.
	 *
	 * @return array<string, mixed>
	 */
	private static function file( int $id, int &$left ): array {
		$post = get_post( $id );
		if ( 'attachment' !== $post?->post_type ) {
			return [ 'text' => 'Later this file was deleted: it is no longer in the media library.' ];
		}
		$path = (string) get_attached_file( $id );
		$pdf  = 'application/pdf' === $post->post_mime_type && is_file( $path ) && filesize( $path ) <= $left;
		$data = match ( true ) {
			wp_attachment_is_image( $post ) => Ai::image( $post ),
			$pdf => [
				'mimeType' => 'application/pdf',
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- un PDF dei media di questo sito, nel formato di inlineData.
				'data'     => base64_encode( (string) file_get_contents( $path ) ),
			],
			default => null,
		};
		$size = is_array( $data ) ? (int) ( strlen( $data['data'] ) * 3 / 4 ) : 0;
		if ( ! is_array( $data ) || $size > $left ) {
			return [ 'text' => 'You cannot see the content of this file, only what the text before says about it.' ];
		}
		$left -= $size;
		return [ 'inlineData' => $data ];
	}

	/**
	 * La richiesta a Gemini: le istruzioni del server MCP, la conversazione e gli strumenti dell'utente.
	 *
	 * @param list<Content>      $contents
	 * @param array<string, Row> $tools
	 * @return array<string, mixed>
	 */
	private static function body( array $contents, array $tools ): array {
		// Il modello non sa che giorno è: serve per le date di popup, banner e orari. La chat mostra il testo com'è.
		$text  = Abilities::instructions() . "\n\nNow it is " . wp_date( 'l, Y-m-d H:i' ) . ' in the time zone of the site. Answer in plain text, without Markdown: the chat shows it as it is.';
		$text .= ' Before you call a tool that changes or removes something or puts it online, say in one sentence what is about to happen: for those the user is then asked to confirm. Next to each change you make, this chat shows the user an Undo button: point to it to take a change back, not to the log, which not every user sees.';
		$text .= Abilities::through( Channel::Chat, static fn(): bool => Abilities::can( 'content', 'publish' ) )
			? ' The Publish switch is on for this chat.'
			: ' The Publish switch is off for this chat: you cannot publish contents, nor change or trash those that are no longer drafts. Say so instead of trying, and that who manages the AI agents can turn it on. The rest, like opening hours, popups, banners, menus or media, does not depend on it and goes online at once.';
		// Senza, il modello non sa che ci sono e manda a cercare altre strade (un altro plugin, il server).
		$denied = array_column( array_diff_key( self::enabled(), $tools ), 'label' );
		if ( $denied ) {
			$text .= "\n\nTurned on, but this user is not allowed to use them, so they are not among your tools: " . implode( ', ', $denied ) . '. If asked for them, tell the user to ask an administrator for the permission.';
		}
		$body = [
			'contents'          => array_map( [ self::class, 'objects' ], self::files( $contents ) ),
			'systemInstruction' => [ 'parts' => [ [ 'text' => $text ] ] ],
		];
		if ( ! $tools ) {
			return $body;
		}
		$rounds = 0;
		foreach ( array_reverse( $contents ) as $content ) {
			if ( 'user' === $content['role'] && array_column( $content['parts'], 'text' ) ) {
				break;
			}
			$rounds += 'model' === $content['role'] ? 1 : 0;
		}
		$declarations = [];
		foreach ( $tools as $name => $row ) {
			$declarations[] = [
				'name'                 => $name,
				'description'          => $row['description'],
				'parametersJsonSchema' => Abilities::input( $row ),
			];
		}
		return $body + [
			'tools'      => [ [ 'functionDeclarations' => $declarations ] ],
			'toolConfig' => [ 'functionCallingConfig' => [ 'mode' => $rounds < self::ROUNDS - 1 ? 'AUTO' : 'NONE' ] ],
		];
	}

	/**
	 * In PHP {} diventa []: gli argomenti di una funzione, anche senza, vanno a Vertex AI come oggetto.
	 *
	 * @param Content $content
	 * @return array<string, mixed>
	 */
	private static function objects( array $content ): array {
		foreach ( $content['parts'] as $i => $part ) {
			if ( is_array( $part['functionCall'] ?? null ) ) {
				$content['parts'][ $i ]['functionCall']['args'] = (object) ( $part['functionCall']['args'] ?? [] );
			}
		}
		return $content;
	}

	/**
	 * @param Content $content
	 * @return list<array<string, mixed>> Le funzioni chieste in un turno del modello.
	 */
	private static function calls( array $content ): array {
		return 'model' === $content['role'] ? array_values( array_filter( array_column( $content['parts'], 'functionCall' ), 'is_array' ) ) : [];
	}

	/**
	 * Le funzioni dell'ultimo turno del modello ancora senza risposta, lasciate da answer() al passo dopo.
	 *
	 * @param list<Content> $contents
	 * @return list<array<string, mixed>>
	 */
	private static function left( array $contents ): array {
		$count = count( $contents );
		return $count > 1 && 'user' === $contents[ $count - 1 ]['role']
			? array_slice( self::calls( $contents[ $count - 2 ] ), count( array_column( $contents[ $count - 1 ]['parts'], 'functionResponse' ) ) )
			: [];
	}

	/**
	 * Le funzioni annullate dopo, dalla chat o dal registro: la loro risposta lo dice al modello, che altrimenti
	 * crederebbe la modifica ancora sul sito. Le risposte alle funzioni e le chiamate dei messaggi sono nello stesso
	 * ordine (answer()), anche quando le risposte di un turno arrivano in più passi.
	 *
	 * @param list<Content>              $contents
	 * @param list<array<string, mixed>> $messages
	 * @return list<Content>
	 */
	private static function undone( array $contents, array $messages ): array {
		$shown = array_merge( ...array_column( array_filter( Log::with_undo( $messages ), static fn( array $message ): bool => empty( $message['attached'] ) ), 'calls' ) );
		foreach ( $contents as $i => $content ) {
			foreach ( 'user' === $content['role'] ? $content['parts'] : [] as $p => $part ) {
				if ( ! isset( $part['functionResponse'] ) ) {
					continue;
				}
				$call = array_shift( $shown );
				if ( ! empty( $call['undone'] ) ) {
					$contents[ $i ]['parts'][ $p ] = array_replace_recursive( $part, [ 'functionResponse' => [ 'response' => [ 'undone' => 'Later the user undid this change: it is no longer on the site.' ] ] ] );
				}
			}
		}
		return $contents;
	}

	/** @return array<string, Row> Per nome di funzione, gli strumenti accesi che l'utente può usare. */
	private static function tools(): array {
		return array_filter( self::enabled(), [ Abilities::class, 'usable' ] );
	}

	/** @return array<string, Row> Per nome di funzione, gli strumenti accesi per la chat. */
	private static function enabled(): array {
		$enabled = Abilities::enabled( Channel::Chat );
		return array_filter(
			Abilities::rows(),
			static fn( string $name ): bool => in_array( Abilities::CATEGORY . "/{$name}", $enabled, true ),
			ARRAY_FILTER_USE_KEY
		);
	}
}
