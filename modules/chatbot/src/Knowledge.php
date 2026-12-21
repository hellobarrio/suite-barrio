<?php

namespace BarrioSuite\Chatbot;

use BarrioSuite\Admin;
use BarrioSuite\Ai;
use BarrioSuite\I18n;
use BarrioSuite\Period;
use BarrioSuite\Vectors;
use Throwable;
use WP_Error;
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

	// Le fonti da indicizzare e i vettori da calcolare in un giro di WP-Cron: the_content e una richiesta a Google ciascuno.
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
						'enum'     => [ 'enable', 'disable', 'delete' ],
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

	// save_post, anche nel cestino e fuori: WP-Cron controlla il contenuto, che può non essere più una fonte.
	public static function saved( int $id, WP_Post $post ): void {
		if ( Module::configured() && in_array( $post->post_type, self::types(), true ) ) {
			self::schedule();
		}
	}

	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_single_event( time(), self::CRON );
		}
	}

	// WP-Cron: allinea le fonti dei contenuti, estrae un passo di un documento, indicizza, calcola i vettori; se ne
	// restano, un altro giro, ma non dopo un errore di Google nei vettori: uno su un documento può essere solo suo.
	public static function cron(): void {
		if ( Module::configured() ) {
			SourceRepository::sync_posts( self::types(), I18n::languages()[0] );
		}
		$read  = Documents::extract();
		$more  = self::index();
		$embed = self::embed();
		if ( ! is_wp_error( $embed ) && ( true === $read || $embed || $more ) ) {
			self::schedule();
		}
	}

	/**
	 * Le fonti, con lo stato: pronta, da indicizzare (pending) o con un errore. Se ne restano da indicizzare, riparte
	 * WP-Cron, che si ferma al primo errore di Google.
	 */
	public static function rows(): WP_REST_Response {
		$rows = array_map( [ self::class, 'row' ], SourceRepository::all( self::types(), Ai::embedding() ) );
		if ( array_filter( $rows, static fn( array $row ): bool => $row['is_enabled'] && 'ready' !== $row['status'] ) ) {
			self::schedule();
		}
		return new WP_REST_Response( $rows );
	}

	public static function delete( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$source = SourceRepository::get( (int) $request['id'] );
		if ( null === $source ) {
			return SourceRepository::not_found();
		}
		if ( SourceType::Post->value === $source['type'] ) {
			return new WP_Error( 'barrio_chatbot_post', __( 'A content of the site leaves the knowledge when you turn it off.', 'barrio-suite' ), [ 'status' => 400 ] );
		}
		SourceRepository::delete( $source['id'] );
		return new WP_REST_Response( [ 'deleted' => true ] );
	}

	public static function bulk( WP_REST_Request $request ): WP_REST_Response {
		$ids = array_map( 'intval', (array) $request['ids'] );
		// Eliminati documenti e testi, i contenuti del sito restano: si spengono.
		$count = 'delete' === $request['action'] ? SourceRepository::delete( ...$ids ) + SourceRepository::set_enabled( false, ...$ids ) : SourceRepository::set_enabled( 'enable' === $request['action'], ...$ids );
		if ( 'enable' === $request['action'] ) {
			self::schedule();
		}
		return new WP_REST_Response( [ 'count' => $count ] );
	}

	/**
	 * Fino a RESULTS pezzi delle fonti accese più vicini per significato a $question, sopra THRESHOLD: della lingua $lang
	 * e di tutte le lingue o, se non ce ne sono, della lingua principale. Ogni pezzo con la sua fonte: titolo, indirizzo
	 * (solo dei contenuti), data dell'ultima modifica nel fuso del sito e Contesto.
	 *
	 * @return list<array{source: int, title: string, url: string, date: string, context: string|null, text: string, score: float}>|WP_Error
	 */
	public static function search( string $question, string $lang ): array|WP_Error {
		$vector = Vectors::of( $question, true );
		if ( is_wp_error( $vector ) ) {
			return $vector;
		}
		$main = I18n::languages()[0];
		$hits = SourceRepository::closest( $vector, Ai::embedding(), array_values( array_unique( [ $lang, $main ] ) ), self::types(), self::THRESHOLD );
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
			$results[] = [
				'source'  => $chunk['source_id'],
				'title'   => $post ? self::text( get_the_title( $post ) ) : $chunk['title'],
				// Un tipo senza pagine nel sito non ha un indirizzo da citare.
				'url'     => $post && is_post_type_viewable( $post->post_type ) ? (string) get_permalink( $post ) : '',
				'date'    => $post ? (string) get_post_modified_time( 'Y-m-d', false, $post ) : get_date_from_gmt( $chunk['updated_at'], 'Y-m-d' ),
				'context' => $chunk['context'],
				'text'    => $chunk['text'],
				'score'   => $hit['score'],
			];
		}
		return $results;
	}

	/**
	 * Testo semplice, a righe come lo dà the_content: senza tag, entità, spazi ripetuti e righe vuote, né i form e le
	 * icone, che sarebbero rumore. Un tag separa le parole.
	 */
	public static function text( string $html ): string {
		$html = (string) preg_replace( '#<(form|svg)\b.*?</\1>#is', ' ', $html );
		return self::lines( html_entity_decode( wp_strip_all_tags( str_replace( '<', ' <', $html ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	// Un testo scritto o ricevuto, senza tag: sanitize_textarea_field() codifica un "<" e gli apostrofi che lo seguono.
	public static function plain( string $text ): string {
		return html_entity_decode( sanitize_textarea_field( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	// Senza spazi ripetuti e righe vuote: gli a capo restano, perché i pezzi si tagliano tra una riga e l'altra.
	public static function lines( string $text ): string {
		return trim( (string) preg_replace( [ '/[^\S\n]+/u', '/ ?\n\s*/u' ], [ ' ', "\n" ], $text ) );
	}

	/**
	 * Indicizza fino a BATCH fonti: un contenuto con the_content, come lo vede chi visita il sito nella sua lingua.
	 *
	 * @return bool Se ne possono restare altre.
	 */
	private static function index(): bool {
		$sources = SourceRepository::pending( self::types(), self::BATCH );
		$failed  = 0;
		foreach ( $sources as $source ) {
			$post = null === $source['post_id'] ? null : get_post( $source['post_id'] );
			try {
				if ( null === $source['post_id'] ) {
					SourceRepository::write( $source['id'] );
				} elseif ( null !== $post ) {
					$lang = I18n::post( $post );
					SourceRepository::write(
						$source['id'],
						[
							'title' => self::text( get_the_title( $post ) ),
							'text'  => I18n::in( $lang, static fn(): string => self::content( $post ) ),
							'lang'  => $lang,
						]
					);
				}
			} catch ( Throwable $error ) {
				// Un blocco o uno shortcode del sito che lancia un errore fuori dalla sua pagina: resta sulla fonte, e
				// le altre si indicizzano.
				SourceRepository::fail( $source['id'], $error->getMessage() );
				++$failed;
			}
		}
		// Le fonti con un errore tornano per ultime: un giro fatto solo di loro non ne chiede un altro.
		return self::BATCH === count( $sources ) && $failed < self::BATCH;
	}

	/**
	 * Calcola fino a BATCH vettori che mancano, o di un altro modello, con il titolo della fonte. Al primo errore lo
	 * scrive sulla fonte e si ferma: gli altri restano per quando qualcuno salva un contenuto o apre l'elenco delle fonti,
	 * o per il giorno dopo (Usage::CRON).
	 *
	 * @return bool|WP_Error Se ne possono restare altri.
	 */
	private static function embed(): bool|WP_Error {
		$model  = Ai::embedding();
		$chunks = SourceRepository::unembedded( $model, self::BATCH );
		foreach ( $chunks as $chunk ) {
			$title  = null === $chunk['post_id'] ? $chunk['title'] : self::text( get_the_title( $chunk['post_id'] ) );
			$vector = Vectors::of( $chunk['text'], false, $title );
			if ( is_wp_error( $vector ) ) {
				SourceRepository::fail( $chunk['source_id'], $vector->get_error_message() );
				return $vector;
			}
			SourceRepository::embedded( $chunk['id'], $chunk['source_id'], $model, $vector );
		}
		return self::BATCH === count( $chunks );
	}

	// the_content fuori dal loop: i blocchi che leggono il contenuto corrente lo trovano. Senza i blocchi e gli shortcode di
	// Orari e Dati aziendali: qui resterebbero come all'indicizzazione ("chiuso, apre alle 20"), e il modello li legge già
	// al momento, se sono accesi. Poi le righe che the_content non dà, dalle estensioni (i campi di ACF).
	private static function content( WP_Post $post ): string {
		$block     = static fn( ?string $pre, array $block ): ?string => in_array( $block['blockName'], [ 'barrio/hours', 'barrio/company' ], true ) ? '' : $pre;
		$shortcode = static fn( false|string $pre, string $tag ): false|string => in_array( $tag, [ 'barrio_hours', 'barrio_company' ], true ) ? '' : $pre;
		add_filter( 'pre_render_block', $block, 10, 2 );
		add_filter( 'pre_do_shortcode_tag', $shortcode, 10, 2 );
		$previous = $GLOBALS['post'] ?? null;
		// Come un visitatore: con ALTERNATE_WP_CRON il giro parte nella richiesta di chi naviga, anche collegato.
		$user = get_current_user_id();
		wp_set_current_user( 0 );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- il contenuto corrente, ripristinato subito dopo.
		$GLOBALS['post'] = $post;
		setup_postdata( $post );
		try {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- il filtro di WordPress.
			$html = (string) apply_filters( 'the_content', $post->post_content );
			// Anche le estensioni con gli shortcode spenti: un campo WYSIWYG di ACF li esegue.
			$text = (string) apply_filters( 'barrio_chatbot_text', self::text( $html ), $post );
		} finally {
			remove_filter( 'pre_render_block', $block );
			remove_filter( 'pre_do_shortcode_tag', $shortcode );
			wp_set_current_user( $user );
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- come prima.
			$GLOBALS['post'] = $previous;
			if ( $previous instanceof WP_Post ) {
				setup_postdata( $previous );
			}
		}
		return self::lines( $text );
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
		return new WP_REST_Response( [ 'title' => $post ? self::text( get_the_title( $post ) ) : $source['title'] ] + $source, $status );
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
