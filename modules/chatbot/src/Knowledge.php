<?php

namespace BarrioSuite\Chatbot;

use BarrioSuite\Admin;
use BarrioSuite\Ai;
use BarrioSuite\AiUsage;
use BarrioSuite\Content;
use BarrioSuite\I18n;
use BarrioSuite\Period;
use BarrioSuite\Vectors;
use Throwable;
use WP_Error;
use WP_HTML_Tag_Processor;
use WP_Http;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;

/**
 * La conoscenza del chatbot: le fonti, i loro pezzi con i vettori, calcolati in WP-Cron, e la ricerca per significato.
 * I contenuti del sito diventano fonti da soli, dal primo salvataggio delle impostazioni (Module::configured()), e si
 * aggiornano quando si salvano.
 *
 * @phpstan-import-type Row from SourceRepository
 */
final class Knowledge {

	public const CRON = 'barrio_chatbot_index';

	// L'argomento dell'evento che fa ripartire un giro fermato a metà.
	private const AGAIN = [ 'again' ];

	// Le fonti da indicizzare e i vettori da calcolare in un blocco: the_content e una richiesta a Google ciascuno.
	private const BATCH = 20;

	private const RESULTS = 8;

	// Il coseno sotto cui un pezzo non c'entra con la domanda, misurato con gemini-embedding-2: i pezzi che rispondono a
	// una domanda vera stanno sopra, le domande fuori tema quasi sempre sotto. Un pezzo in più costa solo token: il modello
	// risponde solo citandolo.
	private const THRESHOLD = 0.62;

	public static function register(): void {
		$id = [ 'id' => [ 'type' => 'integer' ] ];
		register_rest_route(
			'barrio/v1',
			'/chatbot/sources',
			[
				[
					'methods'             => 'GET',
					'callback'            => [ self::class, 'rows' ],
					'permission_callback' => [ Module::class, 'can' ],
				],
				[
					'methods'             => 'POST',
					'callback'            => static fn( WP_REST_Request $request ): WP_REST_Response|WP_Error => self::save( null, $request ),
					'permission_callback' => [ Module::class, 'can' ],
				],
			]
		);
		register_rest_route(
			'barrio/v1',
			'/chatbot/sources/status',
			[
				'methods'             => 'GET',
				'callback'            => [ self::class, 'status' ],
				'permission_callback' => [ Module::class, 'can' ],
			]
		);
		register_rest_route(
			'barrio/v1',
			'/chatbot/sources/(?P<id>\d+)',
			[
				[
					'methods'             => 'GET',
					'callback'            => static fn( WP_REST_Request $request ): WP_REST_Response|WP_Error => self::response( (int) $request['id'] ),
					'permission_callback' => [ Module::class, 'can' ],
					'args'                => $id,
				],
				[
					'methods'             => 'PUT',
					'callback'            => static fn( WP_REST_Request $request ): WP_REST_Response|WP_Error => self::save( (int) $request['id'], $request ),
					'permission_callback' => [ Module::class, 'can' ],
					'args'                => $id,
				],
				[
					'methods'             => 'DELETE',
					'callback'            => [ self::class, 'delete' ],
					'permission_callback' => [ Module::class, 'can' ],
					'args'                => $id,
				],
			]
		);
		register_rest_route(
			'barrio/v1',
			'/chatbot/sources/bulk',
			[
				'methods'             => 'POST',
				'callback'            => [ self::class, 'bulk' ],
				'permission_callback' => [ Module::class, 'can' ],
				'args'                => [
					'action' => [
						'type'     => 'string',
						'enum'     => [ 'enable', 'disable', 'delete', 'read' ],
						'required' => true,
					],
					'ids'    => [
						'type'     => 'array',
						'items'    => [ 'type' => 'integer' ],
						'required' => true,
					],
				],
			]
		);
	}

	/** @return list<string> I tipi di contenuto accesi, tra quelli che l'admin offre: non uno interno, né uno che non c'è più. */
	public static function types(): array {
		return array_values( array_intersect( array_keys( array_filter( Module::settings()['post_types'] ) ), array_column( Admin::content_types()['post_types'], 'name' ) ) );
	}

	// save_post, anche nel cestino e fuori: WP-Cron controlla il contenuto, che può non essere più una fonte. Qualche
	// plugin lo chiama con il solo ID.
	public static function saved( int $id, mixed $post = null ): void {
		$post = $post instanceof WP_Post ? $post : get_post( $id );
		if ( $post && Module::configured() && in_array( $post->post_type, self::types(), true ) ) {
			self::schedule();
		}
	}

	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_single_event( time(), self::CRON );
		}
	}

	/**
	 * WP-Cron, per circa $seconds secondi: allinea le fonti dei contenuti, poi a blocchi indicizza, allinea i documenti
	 * collegati ai link trovati, calcola i vettori ed estrae un passo di un documento, anche di uno appena linkato; se ne
	 * restano, un altro giro, ma non dopo un errore di Google nei vettori: uno su un documento può essere solo suo.
	 */
	public static function cron( int $seconds = 20 ): void {
		$ends     = microtime( true ) + $seconds;
		$settings = Module::settings();
		SourceRepository::stopped( __( 'PHP stopped while reading this source: a block or shortcode that ends the page, or a file too large for the memory of the server. It is read again tomorrow, or when it changes. If it happens again, turn it off.', 'barrio-suite' ) );
		// Se una fonte ferma PHP anche questa volta, qui sotto non si arriva: le altre ripartono da questo evento.
		wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, self::CRON, self::AGAIN );
		if ( Module::configured() ) {
			SourceRepository::sync_posts( self::types(), I18n::languages()[0] );
		}
		$index = true;
		// Le fonti che hanno un errore in questo giro: si riprovano nei prossimi.
		$failed = [];
		do {
			if ( $index ) {
				$index = self::index( $ends, $failed );
				SourceRepository::sync_links( $settings['linked'] );
			}
			$embed = self::embed( $ends, $failed );
			$index = Documents::extract( self::types(), $settings['linked'] && $settings['enabled'], $failed ) || $index;
			// Le fonti lette in un giro lungo riempirebbero la memoria.
			if ( wp_cache_supports( 'flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}
			$more = ! is_wp_error( $embed ) && ( $embed || $index );
		} while ( $more && microtime( true ) < $ends );
		wp_clear_scheduled_hook( self::CRON, self::AGAIN );
		if ( $more ) {
			self::schedule();
		}
	}

	/**
	 * Le fonti, con lo stato: pronta, da indicizzare (pending) o con un errore. Se ne restano da indicizzare, riparte
	 * WP-Cron, che si ferma al primo errore di Google.
	 */
	public static function rows(): WP_REST_Response {
		$rows = array_map( [ self::class, 'row' ], SourceRepository::all( self::types(), Module::settings()['linked'], Ai::embedding() ) );
		if ( array_filter( $rows, static fn( array $row ): bool => $row['is_enabled'] && 'ready' !== $row['status'] ) ) {
			self::schedule();
		}
		return new WP_REST_Response( $rows );
	}

	/**
	 * Solo a che punto è l'indicizzazione, per l'admin che la segue: di migliaia di fonti l'elenco pesa megabyte. Come
	 * l'elenco, fa ripartire WP-Cron. late: WP-Cron non parte da più di un'ora.
	 */
	public static function status(): WP_REST_Response {
		$settings = Module::settings();
		$progress = SourceRepository::progress( self::types(), $settings['linked'], $settings['enabled'], AiUsage::full( 'chatbot' ), Ai::embedding() );
		$next     = wp_next_scheduled( self::CRON );
		if ( $progress['pending'] ) {
			self::schedule();
		}
		return new WP_REST_Response( $progress + [ 'late' => $next && $next < time() - HOUR_IN_SECONDS ] );
	}

	public static function delete( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$source = SourceRepository::get( (int) $request['id'] );
		if ( null === $source ) {
			return SourceRepository::not_found();
		}
		if ( SourceType::Post->value === $source['type'] ) {
			return new WP_Error( 'barrio_chatbot_post', __( 'A content of the site leaves the knowledge when you turn it off.', 'barrio-suite' ), [ 'status' => 400 ] );
		}
		if ( SourceType::Link->value === $source['type'] ) {
			return new WP_Error( 'barrio_chatbot_link', __( 'A linked document leaves the knowledge when no content links it.', 'barrio-suite' ), [ 'status' => 400 ] );
		}
		SourceRepository::delete( $source['id'] );
		return new WP_REST_Response( [ 'deleted' => true ] );
	}

	public static function bulk( WP_REST_Request $request ): WP_REST_Response {
		$ids   = array_map( 'intval', (array) $request['ids'] );
		$count = match ( $request['action'] ) {
			// Eliminati documenti e testi, i contenuti del sito e i documenti collegati restano: si spengono.
			'delete' => SourceRepository::delete( ...$ids ) + SourceRepository::set_enabled( false, ...$ids ),
			// Leggi di nuovo, solo dei documenti collegati: il file di uno caricato non c'è più.
			'read' => count( array_filter( $ids, [ SourceRepository::class, 'reset' ] ) ),
			default => SourceRepository::set_enabled( 'enable' === $request['action'], ...$ids ),
		};
		if ( in_array( $request['action'], [ 'enable', 'read' ], true ) ) {
			self::schedule();
		}
		return new WP_REST_Response( [ 'count' => $count ] );
	}

	/**
	 * Fino a RESULTS pezzi delle fonti accese più vicini per significato a $question, sopra THRESHOLD: della lingua $lang
	 * e di tutte le lingue o, se non ce ne sono, della lingua principale. Ogni pezzo con la sua fonte: titolo, indirizzo
	 * (dei contenuti e dei file dei documenti collegati), data dell'ultima modifica nel fuso del sito e Contesto.
	 *
	 * @return list<array{source: int, title: string, url: string, date: string, context: string|null, text: string, score: float}>|WP_Error
	 */
	public static function search( string $question, string $lang ): array|WP_Error {
		$vector = Vectors::of( $question, true );
		if ( is_wp_error( $vector ) ) {
			return $vector;
		}
		$main = I18n::languages()[0];
		$hits = SourceRepository::closest( $vector, Ai::embedding(), array_values( array_unique( [ $lang, $main ] ) ), self::types(), Module::settings()['linked'], self::THRESHOLD );
		$own  = array_filter( $hits, static fn( array $hit ): bool => in_array( $hit['lang'], [ $lang, null ], true ) );
		$hits = array_slice( $own ?: $hits, 0, self::RESULTS );

		$chunks  = SourceRepository::chunks( array_column( $hits, 'chunk' ) );
		$results = [];
		foreach ( $hits as $hit ) {
			$chunk = $chunks[ $hit['chunk'] ] ?? null;
			if ( null === $chunk ) {
				continue;
			}
			$post      = null === $chunk['post_id'] ? null : get_post( $chunk['post_id'] );
			$link      = SourceType::Link->value === $chunk['type'];
			$read      = get_date_from_gmt( $chunk['updated_at'], 'Y-m-d' );
			$results[] = [
				'source'  => $chunk['source_id'],
				'title'   => $post ? self::text( get_the_title( $post ) ) : $chunk['title'],
				'url'     => match ( true ) {
					null === $post => '',
					$link => (string) wp_get_attachment_url( $post->ID ),
					// Un tipo senza pagine nel sito non ha un indirizzo da citare.
					is_post_type_viewable( $post->post_type ) => (string) get_permalink( $post ),
					default => '',
				},
				// Di un documento collegato la fine dell'estrazione. Di un contenuto modificato e non ancora riletto l'ultimo
				// confronto: il testo è quello di prima, e per il modello il più recente vale di più.
				'date'    => $post && ! $link ? min( (string) get_post_modified_time( 'Y-m-d', false, $post ), $read ) : $read,
				'context' => $chunk['context'],
				'text'    => $chunk['text'],
				'score'   => $hit['score'],
			];
		}
		return $results;
	}

	/**
	 * Testo semplice, a righe come lo dà the_content: senza tag, entità, spazi ripetuti e righe vuote, né i form e le
	 * icone, che sarebbero rumore, né ciò che è per chi non ha JavaScript. Un tag separa le parole.
	 */
	public static function text( string $html ): string {
		$html = (string) preg_replace( '#<(form|svg|noscript)\b.*?</\1>#is', ' ', $html );
		return self::lines( html_entity_decode( wp_strip_all_tags( str_replace( '<', ' <', $html ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	// Un testo scritto o ricevuto, senza tag, come sanitize_textarea_field(), che però toglie i %20 degli indirizzi e su un
	// testo enorme ci mette secondi. Un "<" che non apre un tag resta, codificato: le entità si tolgono alla fine.
	public static function plain( string $text ): string {
		$text = wp_check_invalid_utf8( $text );
		$text = str_contains( $text, '<' ) ? wp_strip_all_tags( wp_pre_kses_less_than( $text ) ) : trim( $text );
		return html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	// Lo stesso, su una riga sola.
	public static function line( string $text ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', self::plain( $text ) ) );
	}

	// Senza spazi ripetuti e righe vuote: gli a capo restano, perché i pezzi si tagliano tra una riga e l'altra.
	public static function lines( string $text ): string {
		return trim( (string) preg_replace( [ '/[^\S\n]+/u', '/ ?\n\s*/u' ], [ ' ', "\n" ], $text ) );
	}

	/**
	 * Indicizza fino a BATCH fonti, fino a $ends: un contenuto con the_content, come lo vede chi visita il sito nella sua
	 * lingua.
	 *
	 * @param list<int> $failed Le fonti che in questo giro hanno già avuto un errore.
	 * @return bool Se ne possono restare altre.
	 */
	private static function index( float $ends, array &$failed ): bool {
		$sources = SourceRepository::pending( self::types(), self::BATCH, $failed );
		$errors  = 0;
		foreach ( $sources as $i => $source ) {
			if ( $i && microtime( true ) > $ends ) {
				return true;
			}
			// Di un documento collegato post_id è l'allegato: il suo testo è quello estratto, come di un documento.
			$post = SourceType::Post->value === $source['type'] ? get_post( (int) $source['post_id'] ) : null;
			try {
				if ( SourceType::Post->value !== $source['type'] ) {
					SourceRepository::write( $source['id'] );
				} elseif ( null !== $post ) {
					SourceRepository::start( $source['id'] );
					$lang    = I18n::post( $post );
					$content = apply_filters( 'barrio_chatbot_source', true, $post ) ? I18n::in( $lang, static fn(): array => self::content( $post ) ) : [
						'text'  => '',
						'files' => [],
					];
					SourceRepository::write(
						$source['id'],
						[
							'title' => self::text( get_the_title( $post ) ),
							'text'  => $content['text'],
							'lang'  => $lang,
							'files' => $content['files'],
						],
						$source['before']['hash']
					);
				}
			} catch ( Throwable $error ) {
				// Un blocco o uno shortcode del sito che lancia un errore fuori dalla sua pagina: resta sulla fonte, e
				// le altre si indicizzano.
				SourceRepository::fail( $source['id'], $error->getMessage(), $source['before'] );
				$failed[] = $source['id'];
				++$errors;
			}
		}
		// Le fonti con un errore tornano per ultime: un giro fatto solo di loro non ne chiede un altro.
		return self::BATCH === count( $sources ) && $errors < self::BATCH;
	}

	/**
	 * Calcola fino a BATCH vettori che mancano, o di un altro modello, con il titolo della fonte, fino a $ends. Un errore
	 * di Google si scrive sulla fonte: se riguarda solo quel pezzo si va avanti, altrimenti gli altri restano per quando
	 * qualcuno salva un contenuto o apre l'elenco delle fonti, o per il giorno dopo (Usage::CRON).
	 *
	 * @param list<int> $failed Le fonti che in questo giro hanno già avuto un errore.
	 * @return bool|WP_Error Se ne possono restare altri.
	 */
	private static function embed( float $ends, array &$failed ): bool|WP_Error {
		$model  = Ai::embedding();
		$chunks = SourceRepository::unembedded( $model, self::BATCH, $failed );
		$left   = count( $chunks );
		$more   = self::BATCH === $left;
		$errors = [];
		$stop   = null;
		foreach ( $chunks as $i => $chunk ) {
			if ( null !== $stop || ( $i && microtime( true ) > $ends ) ) {
				break;
			}
			--$left;
			$title  = null === $chunk['post_id'] ? $chunk['title'] : self::text( get_the_title( $chunk['post_id'] ) );
			$vector = Vectors::of( $chunk['text'], false, $title );
			if ( is_wp_error( $vector ) ) {
				$errors[ $chunk['source_id'] ] = $vector->get_error_message();
				$stop                          = self::refused( $vector ) ? null : $vector;
				continue;
			}
			SourceRepository::embedded( $chunk['id'], $chunk['source_id'], $model, $vector );
		}
		// Alla fine: un altro pezzo della stessa fonte, andato bene, toglierebbe l'errore.
		foreach ( $errors as $source => $error ) {
			SourceRepository::fail( $source, $error );
			$failed[] = $source;
		}
		// Un blocco fatto solo di rifiuti non ne chiede un altro.
		return $stop ?? ( ( $more || $left ) && count( $chunks ) - $left > count( $errors ) );
	}

	// Se l'errore può essere solo di ciò che si è mandato a Google, e il resto può andare bene. Non gli altri 4xx: il
	// ruolo del service account, il modello, la quota.
	public static function refused( WP_Error $error ): bool {
		return in_array( ( (array) $error->get_error_data() )['code'] ?? 0, [ 400, 413 ], true ) || in_array( $error->get_error_code(), [ 'barrio_ai_empty', 'barrio_ai_json', 'barrio_ai_embedding' ], true );
	}

	/**
	 * the_content fuori dal loop: i blocchi che leggono il contenuto corrente lo trovano. Senza i blocchi e gli shortcode
	 * di Orari e Dati aziendali: qui resterebbero come all'indicizzazione ("chiuso, apre alle 20"), e il modello li legge
	 * già al momento, se sono accesi. Poi le righe che the_content non dà, dalle estensioni (i campi di ACF), e i
	 * documenti collegati.
	 *
	 * @return array{text: string, files: list<int>}
	 */
	private static function content( WP_Post $post ): array {
		$block     = static fn( mixed $pre, array $block ): mixed => in_array( $block['blockName'], [ 'barrio/hours', 'barrio/company' ], true ) ? '' : $pre;
		$shortcode = static fn( mixed $pre, string $tag ): mixed => in_array( $tag, [ 'barrio_hours', 'barrio_company' ], true ) ? '' : $pre;
		add_filter( 'pre_render_block', $block, 10, 2 );
		add_filter( 'pre_do_shortcode_tag', $shortcode, 10, 2 );
		try {
			// Come un visitatore: con ALTERNATE_WP_CRON il giro parte nella richiesta di chi naviga, anche collegato.
			return Content::read(
				$post,
				static fn( string $html ): array => [
					// Anche le estensioni con gli shortcode spenti: un campo WYSIWYG di ACF li esegue.
					'text'  => self::lines( (string) apply_filters( 'barrio_chatbot_text', self::text( $html ), $post ) ),
					'files' => Module::settings()['linked'] ? self::files( $html, $post ) : [],
				]
			);
		} finally {
			remove_filter( 'pre_render_block', $block );
			remove_filter( 'pre_do_shortcode_tag', $shortcode );
		}
	}

	/**
	 * Gli allegati PDF, DOCX, TXT e MD linkati in $html (l'indirizzo del file, la pagina dell'allegato o ?attachment_id=):
	 * quelli di the_content, o quelli che un'estensione trova altrove (i campi di ACF). Costa una query solo un indirizzo
	 * del sito e, in uploads, solo con l'estensione di un documento: non le foto di una galleria.
	 *
	 * @return list<int>
	 */
	public static function linked( string $html ): array {
		$bare    = static fn( string $url ): string => (string) preg_replace( '#^https?:#i', '', $url );
		$uploads = $bare( wp_get_upload_dir()['baseurl'] ) . '/';
		$host    = wp_parse_url( home_url(), PHP_URL_HOST );
		$urls    = [];
		$tags    = new WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag() ) {
			$href = $tags->get_attribute( 'href' );
			$href = is_string( $href ) ? explode( '#', $href, 2 )[0] : '';
			if ( '' !== $href ) {
				$urls[ WP_Http::make_absolute_url( $href, home_url( '/' ) ) ] = true;
			}
		}
		$ids = [];
		foreach ( array_keys( $urls ) as $url ) {
			$file  = explode( '?', $url, 2 )[0];
			$ids[] = match ( true ) {
				str_starts_with( $bare( $url ), $uploads ) => wp_check_filetype( $file, Documents::linkable() )['type'] ? attachment_url_to_postid( $file ) : 0,
				wp_parse_url( $url, PHP_URL_HOST ) === $host => url_to_postid( $url ),
				default => 0,
			};
		}
		return self::documents( $ids );
	}

	/**
	 * I documenti collegati di un contenuto: quelli di the_content e quelli che danno le estensioni.
	 *
	 * @return list<int>
	 */
	private static function files( string $html, WP_Post $post ): array {
		return self::documents( (array) apply_filters( 'barrio_chatbot_files', self::linked( $html ), $post ) );
	}

	/**
	 * @param array<mixed> $ids
	 * @return list<int>
	 */
	private static function documents( array $ids ): array {
		$document = static fn( int $id ): bool => 'attachment' === get_post_type( $id ) && in_array( get_post_mime_type( $id ), Documents::linkable(), true );
		return array_values( array_unique( array_filter( array_map( 'intval', $ids ), $document ) ) );
	}

	// Un file caricato è un documento, altrimenti un testo.
	private static function save( ?int $id, WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id = null === $id && $request->get_file_params() ? Documents::upload( $request ) : SourceRepository::save( $id, $request->get_params() );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		self::schedule();
		return self::response( $id, 'POST' === $request->get_method() ? 201 : 200 );
	}

	private static function response( int $id, int $status = 200 ): WP_REST_Response|WP_Error {
		$source = SourceRepository::get( $id );
		if ( null === $source ) {
			return SourceRepository::not_found();
		}
		$post = null === $source['post_id'] ? null : get_post( $source['post_id'] );
		$data = [ 'title' => $post ? self::text( get_the_title( $post ) ) : $source['title'] ] + $source;
		if ( $post && SourceType::Link->value === $source['type'] ) {
			$data += [
				'url'         => (string) wp_get_attachment_url( $post->ID ),
				'linked_from' => array_map(
					static fn( int $content ): array => [
						'id'    => $content,
						'title' => self::text( get_the_title( $content ) ),
					],
					SourceRepository::linking( $id, self::types() )
				),
			];
		}
		return new WP_REST_Response( $data, $status );
	}

	/**
	 * @param Row $row
	 * @return array<string, mixed>
	 */
	private static function row( array $row ): array {
		return [
			'title'      => self::text( $row['title'] ),
			'status'     => match ( true ) {
				null !== $row['error'] => 'error',
				$row['pending'] => 'pending',
				default => 'ready',
			},
			'updated_at' => Period::local( $row['updated_at'] ),
		] + array_diff_key( $row, [ 'pending' => true ] );
	}
}
