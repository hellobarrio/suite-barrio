<?php

namespace BarrioSuite\Alt;

use BarrioSuite\Admin;
use BarrioSuite\Ai;
use BarrioSuite\AiUsage;
use BarrioSuite\I18n;
use BarrioSuite\Roles;
use WP_Error;
use WP_HTML_Tag_Processor;
use WP_Post;
use WP_Query;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Testi alternativi: l'alt delle immagini, e a scelta il titolo, scritti dall'AI del core (src/Ai.php) guardando
 * l'immagine. Dal pulsante nei dettagli dell'allegato, dalla scheda Testi alternativi di Barrio → AI e, se acceso, dopo
 * il caricamento. Nessun dato nuovo: l'alt è il meta del core, il titolo è post_title.
 *
 * @phpstan-type Settings array{on_upload: bool, title: bool, in_content: bool}
 * @phpstan-type Text array{alt: string, title: string}
 */
final class Module {

	// Chi genera (Impostazioni → Ruoli), oltre a upload_files e a edit_post sull'immagine. Dalla migrazione 0001.
	public const CAP = 'barrio_generate_alt';

	// In autoload: la leggono le immagini dei contenuti nel sito.
	private const OPTION = 'barrio_alt';

	// in_content: spento sui siti nuovi, acceso dalla migrazione 0002 su chi aveva già il modulo.
	private const DEFAULTS = [
		'on_upload'  => false,
		'title'      => false,
		'in_content' => false,
	];

	public const META = '_wp_attachment_image_alt';

	// L'evento singolo di WP-Cron dopo un caricamento: l'upload non aspetta Google.
	private const CRON = 'barrio_alt_generate';

	private const PER_PAGE = 20;

	public static function boot(): void {
		add_action( 'rest_api_init', [ self::class, 'register' ] );
		add_action( 'admin_menu', [ self::class, 'menu' ] );
		add_filter( 'barrio_admin_data', [ self::class, 'admin_data' ] );
		add_filter( 'wp_generate_attachment_metadata', [ self::class, 'uploaded' ], 10, 3 );
		add_action( self::CRON, [ self::class, 'cron' ] );
		add_filter( 'attachment_fields_to_edit', [ self::class, 'fields' ], 10, 2 );
		add_action( 'wp_enqueue_media', [ self::class, 'enqueue' ] );
		// Dopo i campi dell'immagine, che WordPress stampa con la priorità di default.
		add_action( 'edit_form_after_title', [ self::class, 'edit_screen' ], 11 );
		add_filter( 'wp_content_img_tag', [ self::class, 'content_image' ], 10, 3 );
	}

	public static function deactivate(): void {
		wp_unschedule_hook( self::CRON );
	}

	// L'opzione la elimina il core (src/Uninstall.php); gli alt sono del core e restano.
	public static function uninstall(): void {
		Roles::remove( [ self::CAP ] );
	}

	public static function menu(): void {
		if ( self::can() ) {
			Admin::ai_tab( self::CAP );
		}
	}

	/**
	 * In window.barrioAdmin.alt, per la pagina e la card AI della Bacheca, a chi genera. Senza, il JavaScript sa che il
	 * modulo è spento.
	 *
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	public static function admin_data( array $data ): array {
		return self::can() ? $data + [ 'alt' => [ 'ai' => Ai::is_ready() ] ] : $data;
	}

	public static function register(): void {
		register_rest_route(
			'barrio/v1',
			'/alt/images',
			[
				'methods'             => 'GET',
				'callback'            => [ self::class, 'images' ],
				'permission_callback' => [ self::class, 'can' ],
				'args'                => [
					'search' => [
						'type'    => 'string',
						'default' => '',
					],
					// missing: senza testo alternativo.
					'alt'    => [
						'type'    => 'string',
						'enum'    => [ '', 'missing' ],
						'default' => '',
					],
					'sort'   => [
						'type'    => 'string',
						'enum'    => [ 'date', 'title', 'alt', 'file', 'parent' ],
						'default' => 'date',
					],
					'order'  => [
						'type'    => 'string',
						'enum'    => [ 'asc', 'desc' ],
						'default' => 'desc',
					],
					'page'   => [
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					],
					// ids: tutte quelle trovate che chi chiede può generare, senza pagine, per la massa.
					'fields' => [
						'type'    => 'string',
						'enum'    => [ '', 'ids' ],
						'default' => '',
					],
				],
			]
		);
		register_rest_route(
			'barrio/v1',
			'/alt/(?P<id>\d+)',
			[
				'methods'             => 'POST',
				'callback'            => [ self::class, 'generate_route' ],
				// Un id che non c'è è il 404 di generate(), non un divieto: gli Agenti AI chiedono senza id chi può generare.
				'permission_callback' => static fn( WP_REST_Request $request ): bool => self::can() && ( ! get_post( (int) $request['id'] ) || current_user_can( 'edit_post', (int) $request['id'] ) ),
				'args'                => [
					// Scrive i testi generati, solo dove mancano.
					'save' => [
						'type'    => 'boolean',
						'default' => false,
					],
				],
			]
		);
		register_rest_route(
			'barrio/v1',
			'/alt/settings',
			[
				[
					'methods'             => 'GET',
					'callback'            => [ self::class, 'get' ],
					'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
				],
				[
					'methods'             => 'PUT',
					'callback'            => [ self::class, 'put' ],
					'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
					'args'                => [
						'on_upload'  => [ 'type' => 'boolean' ],
						'title'      => [ 'type' => 'boolean' ],
						'in_content' => [ 'type' => 'boolean' ],
					],
				],
			]
		);
	}

	/** @return Settings */
	public static function settings(): array {
		/** @var Settings */
		return array_replace( self::DEFAULTS, array_intersect_key( (array) get_option( self::OPTION, [] ), self::DEFAULTS ) );
	}

	public static function get(): WP_REST_Response {
		return new WP_REST_Response( self::settings() );
	}

	// Un valore assente resta com'è.
	public static function put( WP_REST_Request $request ): WP_REST_Response {
		update_option( self::OPTION, array_intersect_key( $request->get_params(), self::DEFAULTS ) + self::settings(), true );
		return self::get();
	}

	// La scheda in Barrio → AI, la sua REST e i pulsanti: chi carica i media, tra i ruoli con barrio_generate_alt.
	public static function can(): bool {
		return current_user_can( 'upload_files' ) && current_user_can( self::CAP );
	}

	// Le immagini, una pagina alla volta, con ricerca, filtro e ordinamento sul server, come le registrazioni.
	public static function images( WP_REST_Request $request ): WP_REST_Response {
		$ids   = 'ids' === $request['fields'];
		$sort  = (string) $request['sort'];
		$order = strtoupper( (string) $request['order'] );
		$by    = AltRepository::sort( $sort, $order );
		if ( $by ) {
			add_filter( 'posts_clauses', $by );
		}
		$query = self::find(
			'missing' === $request['alt'],
			[
				's'                      => (string) $request['search'],
				'orderby'                => $by ? 'ID' : $sort,
				'order'                  => $order,
				'posts_per_page'         => $ids ? -1 : self::PER_PAGE,
				'paged'                  => (int) $request['page'],
				'fields'                 => $ids ? 'ids' : 'all',
				'update_post_term_cache' => false,
			]
		);
		if ( $by ) {
			remove_filter( 'posts_clauses', $by );
		}
		if ( $ids ) {
			// Il tipo MIME e edit_post leggono l'allegato: una query per tutti invece di una per immagine.
			_prime_post_caches( wp_parse_id_list( (array) $query->posts ), false, false );
			$can = static fn( int|WP_Post $id ): bool => is_int( $id ) && Ai::supported( (string) get_post_mime_type( $id ) ) && current_user_can( 'edit_post', $id );
			return new WP_REST_Response( [ 'ids' => array_values( array_filter( (array) $query->posts, $can ) ) ] );
		}
		$rows = [];
		foreach ( (array) $query->posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}
			$can    = current_user_can( 'edit_post', $post->ID );
			$rows[] = [
				'id'        => $post->ID,
				'title'     => self::plain( $post->post_title ),
				'file'      => wp_basename( (string) get_attached_file( $post->ID ) ),
				'thumb'     => (string) wp_get_attachment_image_url( $post->ID ),
				'alt'       => (string) get_post_meta( $post->ID, self::META, true ),
				// Come la colonna di WordPress: il titolo solo di un contenuto che chi guarda può leggere.
				'parent'    => $post->post_parent && current_user_can( 'read_post', $post->post_parent ) ? self::plain( get_the_title( $post->post_parent ) ) : '',
				'date'      => get_the_date( '', $post ),
				'can'       => $can,
				'supported' => Ai::supported( $post->post_mime_type ),
				'edit'      => $can ? (string) get_edit_post_link( $post->ID, 'raw' ) : '',
			];
		}
		return new WP_REST_Response(
			[
				'rows'   => $rows,
				'total'  => $query->found_posts,
				// Per i filtri: tutte le immagini e quelle senza alt, senza la ricerca.
				'counts' => [
					'all'     => self::count( false ),
					'missing' => self::count( true ),
				],
			]
		);
	}

	// POST /alt/{id}: i testi per il pulsante e la modale, che si salvano come ogni modifica; con save (la massa) si
	// scrivono subito, solo dove mancano, e dove non manca niente la risposta è vuota senza chiamare Google.
	public static function generate_route( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id = (int) $request['id'];
		if ( $request['save'] && ! self::wanted( $id ) ) {
			return new WP_REST_Response( array_fill_keys( [ 'alt', 'title' ], '' ) );
		}
		$limited = AiUsage::limited( 'alt' );
		if ( $limited ) {
			return $limited;
		}
		$text = self::generate( $id );
		if ( is_wp_error( $text ) ) {
			return $text;
		}
		if ( $request['save'] ) {
			self::save( $id, $text );
		}
		return new WP_REST_Response( $text );
	}

	// Dopo che WordPress ha creato le dimensioni di un'immagine caricata: un evento singolo di WP-Cron, così l'upload
	// non aspetta Google.
	public static function uploaded( mixed $metadata, mixed $id, mixed $context = 'create' ): mixed {
		if ( 'create' === $context && is_numeric( $id ) && self::settings()['on_upload'] && Ai::is_ready() && wp_attachment_is_image( (int) $id ) ) {
			wp_schedule_single_event( time(), self::CRON, [ (int) $id ] );
		}
		return $metadata;
	}

	// Nessun registro degli errori: un'immagine rimasta senza alt si vede nella tabella. Fuori dai limiti, come tutto ciò
	// che parte da solo.
	public static function cron( int $id ): void {
		$text = self::wanted( $id ) ? self::generate( $id, true ) : null;
		if ( is_array( $text ) ) {
			self::save( $id, $text );
		}
	}

	/**
	 * "Genera con AI" nei dettagli di un'immagine nella finestra dei media. Nella schermata di modifica i campi dei
	 * plugin stanno in una tabella stretta: lì lo stampa edit_screen().
	 *
	 * @param mixed $fields array<string, array<string, mixed>>
	 * @return mixed array<string, array<string, mixed>>
	 */
	public static function fields( mixed $fields, mixed $post ): mixed {
		$button = is_array( $fields ) && $post instanceof WP_Post ? self::button( $post ) : '';
		if ( '' !== $button ) {
			$fields['barrio_alt'] = [
				'label'        => '',
				'input'        => 'html',
				'html'         => $button,
				'show_in_edit' => false,
			];
		}
		return $fields;
	}

	// Nella schermata di modifica di un'immagine, sotto la descrizione e largo come i campi di WordPress.
	public static function edit_screen( WP_Post $post ): void {
		if ( 'attachment' === $post->post_type ) {
			echo wp_kses(
				self::button( $post ),
				[
					'div'    => [ 'class' => true ],
					'button' => array_fill_keys( [ 'type', 'class', 'style', 'data-id', 'disabled' ], true ),
					'p'      => array_fill_keys( [ 'class', 'aria-live' ], true ),
				]
			);
		}
	}

	// Il pulsante, largo quanto i campi sopra, a chi può generare per questa immagine; '' agli altri. Lo script
	// riempie i campi dell'alt e del titolo.
	private static function button( WP_Post $post ): string {
		if ( ! wp_attachment_is_image( $post ) || ! Ai::supported( $post->post_mime_type ) || ! self::can() || ! current_user_can( 'edit_post', $post->ID ) ) {
			return '';
		}
		// La schermata di modifica non carica la finestra dei media: lo script si aggiunge qui.
		self::enqueue();
		$ready = Ai::is_ready();
		return sprintf(
			'<div class="barrio-alt-field"><button type="button" class="button barrio-alt-generate" style="width: 100%%" data-id="%d"%s>%s</button><p class="help description barrio-alt-status" aria-live="polite">%s</p></div>',
			$post->ID,
			disabled( $ready, false, false ),
			esc_html__( 'Generate alt text with AI', 'barrio-suite' ),
			$ready ? '' : esc_html__( 'Set up Google AI: the service account in Barrio → Settings and the model in Barrio → AI → Settings.', 'barrio-suite' )
		);
	}

	public static function enqueue(): void {
		if ( wp_script_is( 'barrio-alt' ) || ! self::can() ) {
			return;
		}
		wp_enqueue_script( 'barrio-alt', plugins_url( 'assets/editor/alt.js', __DIR__ ), [ 'wp-api-fetch' ], BARRIO_SUITE_VERSION, true );
		$data = [
			'generating' => __( 'Generating…', 'barrio-suite' ),
			'generated'  => __( 'Alt text generated.', 'barrio-suite' ),
		];
		wp_add_inline_script( 'barrio-alt', 'window.barrioAlt = ' . wp_json_encode( $data ) . ';', 'before' );
	}

	/**
	 * Alt e, se scelto nelle impostazioni, titolo di un'immagine, nella lingua principale del sito. A Google vanno
	 * l'immagine (Ai::image()), il nome del file e il titolo del contenuto a cui è allegata. $automatic: dopo il
	 * caricamento.
	 *
	 * @return Text|WP_Error
	 */
	public static function generate( int $id, bool $automatic = false ): array|WP_Error {
		$post = get_post( $id );
		if ( ! $post || ! wp_attachment_is_image( $post ) ) {
			return new WP_Error( 'barrio_alt_not_image', __( 'This is not an image.', 'barrio-suite' ), [ 'status' => 404 ] );
		}
		$image = Ai::image( $post );
		if ( is_wp_error( $image ) ) {
			return $image;
		}
		$title      = self::settings()['title'];
		$properties = [ 'alt' => [ 'type' => 'STRING' ] ] + ( $title ? [ 'title' => [ 'type' => 'STRING' ] ] : [] );
		$json       = Ai::generate(
			'Write the alternative text of this image, in the language of the locale ' . I18n::locale( I18n::languages()[0] ) . ".\n"
			. '- alt: what the image shows, for people who cannot see it, in at most 125 characters. Do not start with words such as "image of" or "photo of", and do not list keywords.'
			. ( $title ? "\n- title: a short title for the image, at most 60 characters." : '' )
			. "\n\nFile name: " . wp_basename( (string) get_attached_file( $id ) )
			. ( $post->post_parent ? "\nIt is used in the content: " . wp_strip_all_tags( get_the_title( $post->post_parent ) ) : '' ),
			[
				'responseMimeType' => 'application/json',
				'responseSchema'   => [
					'type'       => 'OBJECT',
					'properties' => $properties,
					'required'   => array_keys( $properties ),
				],
			],
			[ [ 'inlineData' => $image ] ]
		);
		if ( ! is_wp_error( $json ) ) {
			AiUsage::count( 'alt', 1, $json['input'], $json['output'], $automatic );
		}
		$json = is_wp_error( $json ) ? $json : json_decode( $json['text'], true );
		if ( ! is_array( $json ) ) {
			return $json instanceof WP_Error ? $json : new WP_Error( 'barrio_ai_json', __( 'The answer of Google is not valid. Try again, or choose another model.', 'barrio-suite' ), [ 'status' => 502 ] );
		}
		$text = static fn( string $key ): string => sanitize_text_field( is_string( $json[ $key ] ?? null ) ? $json[ $key ] : '' );
		if ( '' === $text( 'alt' ) ) {
			return new WP_Error( 'barrio_ai_empty', __( 'Google returned no text for this image. Try again, or choose another model.', 'barrio-suite' ), [ 'status' => 502 ] );
		}
		return [
			'alt'   => $text( 'alt' ),
			'title' => $title ? $text( 'title' ) : '',
		];
	}

	/**
	 * Scrive solo dove manca: l'alt se è vuoto, il titolo se è ancora il nome del file. Un testo vuoto non si scrive.
	 * Mentre Google rispondeva qualcuno può averli scritti a mano: si rileggono dal database, non dalla cache di questa
	 * richiesta.
	 *
	 * @param Text $text
	 */
	public static function save( int $id, array $text ): void {
		clean_post_cache( $id );
		if ( '' !== $text['alt'] && self::no_alt( $id ) ) {
			update_post_meta( $id, self::META, wp_slash( $text['alt'] ) );
		}
		if ( '' !== $text['title'] && self::default_title( $id ) ) {
			wp_update_post(
				wp_slash(
					[
						'ID'         => $id,
						'post_title' => $text['title'],
					]
				)
			);
		}
	}

	// Se scelto nelle impostazioni, un'immagine già nel contenuto con l'alt vuoto prende quello della libreria, anche se
	// è stato scritto dopo. Non distingue un'immagine decorativa, che l'alt vuoto lo vuole: per questo è una scelta.
	public static function content_image( mixed $html, mixed $context, mixed $id ): mixed {
		if ( ! is_string( $html ) || ! is_numeric( $id ) ) {
			return $html;
		}
		$id  = (int) $id;
		$tag = new WP_HTML_Tag_Processor( $html );
		if ( ! $id || ! self::settings()['in_content'] || ! $tag->next_tag( [ 'tag_name' => 'img' ] ) ) {
			return $html;
		}
		$own = $tag->get_attribute( 'alt' );
		$alt = trim( (string) get_post_meta( $id, self::META, true ) );
		if ( ( is_string( $own ) && '' !== trim( $own ) ) || '' === $alt ) {
			return $html;
		}
		// In un contenuto importato la classe wp-image-N può avere l'ID di un altro sito: l'alt vale solo se src è un
		// file di questo allegato (anche una sua misura), come fa il core per srcset.
		$file = (string) preg_replace( '/-(scaled|rotated)$/', '', pathinfo( (string) get_attached_file( $id ), PATHINFO_FILENAME ) );
		$src  = rawurldecode( wp_basename( (string) strtok( (string) $tag->get_attribute( 'src' ), '?#' ) ) );
		if ( '' === $file || ! str_starts_with( $src, $file ) ) {
			return $html;
		}
		$tag->set_attribute( 'alt', $alt );
		return $tag->get_updated_html();
	}

	// Se save() scriverebbe qualcosa: altrimenti Google non si chiama.
	private static function wanted( int $id ): bool {
		return self::no_alt( $id ) || ( self::settings()['title'] && self::default_title( $id ) );
	}

	private static function no_alt( int $id ): bool {
		return '' === trim( (string) get_post_meta( $id, self::META, true ) );
	}

	/**
	 * Le immagini nella libreria dei media, solo quelle senza alt con $missing.
	 *
	 * @param array<string, mixed> $args
	 */
	private static function find( bool $missing, array $args ): WP_Query {
		$where = AltRepository::missing();
		if ( $missing ) {
			add_filter( 'posts_where', $where );
		}
		$query = new WP_Query(
			[
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => 'image',
			] + $args
		);
		remove_filter( 'posts_where', $where );
		return $query;
	}

	private static function count( bool $missing ): int {
		return self::find(
			$missing,
			[
				'posts_per_page' => 1,
				'fields'         => 'ids',
			]
		)->found_posts;
	}

	// WordPress salva i titoli con le entità, se chi scrive non può usare HTML: qui sono testo.
	private static function plain( string $title ): string {
		return html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	// Il titolo che WordPress dà a un'immagine caricata è il nome del file, senza il -2 di un nome già usato: quello si
	// sostituisce, uno scritto no.
	private static function default_title( int $id ): bool {
		$file = wp_get_original_image_path( $id );
		$name = $file ? pathinfo( $file, PATHINFO_FILENAME ) : '';
		return '' !== $name && in_array( sanitize_title( get_post_field( 'post_title', $id ) ), [ sanitize_title( $name ), sanitize_title( (string) preg_replace( '/-\d+$/', '', $name ) ) ], true );
	}
}
