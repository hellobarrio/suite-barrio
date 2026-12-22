<?php

namespace BarrioSuite;

use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;

/**
 * I modelli Gemini di Vertex AI, con il service account di Google (src/Google.php): Vertex AI accetta i suoi token,
 * l'API Gemini di AI Studio solo le chiavi API. Modelli e regione si scelgono dalle liste che dà l'API, quindi
 * nessun nome di modello o di regione è scritto qui, tranne il modello degli embedding se non se ne sceglie uno.
 * Finché mancano il service account o il modello, i "Genera" dei moduli sono spenti (is_ready()) e generate() e
 * turn() rispondono con un errore.
 *
 * @phpstan-type Settings array{model: string, location: string, instructions: string, embedding: string}
 */
final class Ai {

	public const OPTION = 'barrio_ai';
	private const SCOPE = 'https://www.googleapis.com/auth/cloud-platform';
	private const API   = 'https://aiplatform.googleapis.com/';
	// Il nome di un modello di Google come lo dà la lista: publishers/google/models/gemini-…
	public const MODEL = '^publishers/google/models/[A-Za-z0-9._-]+$';
	// L'ID di una regione (europe-west8): finisce nel nome dell'host.
	private const LOCATION = '^[a-z]+(-[a-z0-9]+)+$';
	private const ABOUT    = "About the site, from its owner:\n";
	// Le immagini che Gemini legge; le altre (AVIF, GIF, HEIC) si convertono in JPEG.
	private const IMAGES = [ 'image/jpeg', 'image/png', 'image/webp' ];
	// L'immagine più pesante che si manda a Google: la dimensione large ne pesa una frazione.
	private const IMAGE_BYTES = 5 * MB_IN_BYTES;
	// I modelli di embedding che embed() sa chiamare: Gemini Embedding 2 e i successivi, con :embedContent e il compito
	// nel testo. gemini-embedding-001 vuole il task_type; text-embedding-*, text-multilingual-embedding-* e
	// multimodalembedding usano :predict. Minuscole, come la colonna model di agents_embeddings.
	private const EMBEDDINGS = '^publishers/google/models/gemini-embedding-[1-9][a-z0-9.-]*$';
	// Senza una scelta, il modello degli embedding della chat (Agents\Embeddings), multilingue.
	private const EMBEDDING  = 'publishers/google/models/gemini-embedding-2';
	private const DIMENSIONS = 768;

	public static function boot(): void {
		add_action( 'rest_api_init', [ self::class, 'register' ] );
	}

	public static function register(): void {
		register_rest_route(
			'barrio/v1',
			'/ai',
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
						'model'        => [
							'type'    => 'string',
							'pattern' => '(' . self::MODEL . ')|^$',
						],
						// Vuota = l'endpoint globale, dove Google sceglie la regione.
						'location'     => [
							'type'    => 'string',
							'pattern' => '(' . self::LOCATION . ')|^$',
						],
						'instructions' => [
							'type'      => 'string',
							'maxLength' => 2000,
						],
						'embedding'    => [
							'type'    => 'string',
							'pattern' => '(' . self::EMBEDDINGS . ')|^$',
						],
					],
				],
			]
		);
		register_rest_route(
			'barrio/v1',
			'/ai/models',
			[
				'methods'             => 'GET',
				'callback'            => [ self::class, 'models' ],
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
			]
		);
		register_rest_route(
			'barrio/v1',
			'/ai/locations',
			[
				'methods'             => 'GET',
				'callback'            => [ self::class, 'locations' ],
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
			]
		);
	}

	/** @return Settings */
	public static function settings(): array {
		$saved = (array) get_option( self::OPTION, [] );
		return [
			'model'        => (string) ( $saved['model'] ?? '' ),
			'location'     => (string) ( $saved['location'] ?? '' ),
			'instructions' => (string) ( $saved['instructions'] ?? '' ),
			'embedding'    => (string) ( $saved['embedding'] ?? '' ) ?: self::EMBEDDING,
		];
	}

	// Il modello degli embedding scelto, come lo salva la colonna model di agents_embeddings: gemini-embedding-2.
	public static function embedding(): string {
		return basename( self::settings()['embedding'] );
	}

	/** @param array<string, string> $values model, location, instructions, embedding; quelli assenti restano come sono. */
	public static function save( array $values ): void {
		$settings                 = array_intersect_key( $values, self::settings() ) + self::settings();
		$settings['instructions'] = sanitize_textarea_field( $settings['instructions'] );
		update_option( self::OPTION, $settings, false );
	}

	public static function is_ready(): bool {
		return '' !== self::settings()['model'] && null !== Google::account();
	}

	public static function get(): WP_REST_Response {
		return new WP_REST_Response( self::settings() );
	}

	public static function put( WP_REST_Request $request ): WP_REST_Response {
		self::save( array_filter( array_intersect_key( $request->get_params(), self::settings() ), 'is_string' ) );
		return self::get();
	}

	/**
	 * I modelli Gemini di Google in Vertex AI (models) e quelli di embedding che embed() sa chiamare (embeddings), come
	 * { value, label }. La lista non dice quali scrivono testo: senza gli altri (Imagen, Veo, embedding) non si sceglie
	 * un modello che darebbe errore solo generando.
	 */
	public static function models(): WP_REST_Response|WP_Error {
		$models = self::pages( 'v1beta1/publishers/google/models', 'publisherModels' );
		if ( $models instanceof WP_Error ) {
			return $models;
		}
		$options = [
			'models'     => [],
			'embeddings' => [],
		];
		foreach ( $models as $model ) {
			$name   = (string) ( $model['name'] ?? '' );
			$option = [
				'value' => $name,
				'label' => basename( $name ),
			];
			if ( preg_match( '#' . self::EMBEDDINGS . '#', $name ) ) {
				$options['embeddings'][ $name ] = $option;
			} elseif ( preg_match( '#' . self::MODEL . '#', $name ) && preg_match( '#/gemini-(?!embedding)#', $name ) ) {
				$options['models'][ $name ] = $option;
			}
		}
		ksort( $options['models'] );
		ksort( $options['embeddings'] );
		return new WP_REST_Response( array_map( 'array_values', $options ) );
	}

	// Le regioni di Vertex AI per il progetto del service account, come { value, label } ("Milan (europe-west8)").
	public static function locations(): WP_REST_Response|WP_Error {
		$project   = Google::account()['project_id'] ?? '';
		$locations = self::pages( "v1/projects/{$project}/locations", 'locations' );
		if ( $locations instanceof WP_Error ) {
			return $locations;
		}
		$options = [];
		foreach ( $locations as $location ) {
			$id = (string) ( $location['locationId'] ?? '' );
			if ( preg_match( '#' . self::LOCATION . '#', $id ) ) {
				$city           = (string) ( $location['displayName'] ?? '' );
				$options[ $id ] = [
					'value' => $id,
					'label' => '' === $city ? $id : "{$city} ({$id})",
				];
			}
		}
		uasort( $options, static fn( array $a, array $b ): int => strcmp( $a['label'], $b['label'] ) );
		return new WP_REST_Response( array_values( $options ) );
	}

	/**
	 * Il testo che il modello scelto scrive per $prompt, con la descrizione del sito in fondo, e i token che Google fa
	 * pagare. $config va in generationConfig: per esempio la risposta in JSON con il suo schema. $parts va prima del
	 * testo: per esempio un'immagine, [ 'inlineData' => [ 'mimeType' => 'image/jpeg', 'data' => base64 ] ].
	 *
	 * @param array<string, mixed>       $config
	 * @param list<array<string, mixed>> $parts
	 * @return array{text: string, input: int, output: int}|WP_Error
	 */
	public static function generate( string $prompt, array $config = [], array $parts = [] ): array|WP_Error {
		$instructions = self::settings()['instructions'];
		if ( '' !== $instructions ) {
			$prompt .= "\n\n" . self::ABOUT . $instructions;
		}
		return self::ask(
			[
				'contents' => [
					[
						'role'  => 'user',
						'parts' => [ ...$parts, [ 'text' => $prompt ] ],
					],
				],
			] + ( $config ? [ 'generationConfig' => $config ] : [] )
		);
	}

	/**
	 * Una ricerca con Google Search (Grounding with Google Search): la risposta del modello scelto e le sue fonti, una
	 * per sito, con il dominio come titolo e l'indirizzo, un rimando di Google, e i token che Google fa pagare. Vertex AI
	 * non mette googleSearch insieme alle funzioni, quindi per la chat è una richiesta a parte, senza la conversazione né
	 * la descrizione del sito.
	 *
	 * @return array{text: string, sources: list<array{title: string, url: string}>, input: int, output: int}|WP_Error
	 */
	public static function search( string $query ): array|WP_Error {
		$body = self::content(
			[
				'contents'          => [
					[
						'role'  => 'user',
						'parts' => [ [ 'text' => $query ] ],
					],
				],
				'systemInstruction' => [ 'parts' => [ [ 'text' => 'Search the web and answer briefly, with facts only and the dates they refer to. Today is ' . wp_date( 'l, Y-m-d' ) . '.' ] ] ],
				'tools'             => [ [ 'googleSearch' => (object) [] ] ],
			]
		);
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$text = self::text( $body );
		if ( is_wp_error( $text ) ) {
			return $text;
		}
		$sources = [];
		foreach ( (array) ( $body['candidates'][0]['groundingMetadata']['groundingChunks'] ?? [] ) as $chunk ) {
			$url   = esc_url_raw( (string) ( $chunk['web']['uri'] ?? '' ), [ 'https', 'http' ] );
			$title = (string) ( $chunk['web']['domain'] ?? $chunk['web']['title'] ?? wp_parse_url( $url, PHP_URL_HOST ) );
			if ( '' !== $url && ! isset( $sources[ $title ] ) ) {
				$sources[ $title ] = [
					'title' => $title,
					'url'   => $url,
				];
			}
		}
		return [
			'text'    => $text,
			'sources' => array_values( $sources ),
		] + self::tokens( $body );
	}

	/**
	 * Il testo di una risposta di generateContent. I modelli che ragionano possono restituire anche i pensieri: si
	 * tengono solo le parti della risposta.
	 *
	 * @param array<string, mixed> $body
	 */
	private static function text( array $body ): string|WP_Error {
		$text = '';
		foreach ( (array) ( $body['candidates'][0]['content']['parts'] ?? [] ) as $part ) {
			$text .= empty( $part['thought'] ) ? (string) ( $part['text'] ?? '' ) : '';
		}
		return '' === trim( $text ) ? self::empty( $body ) : trim( $text );
	}

	/**
	 * Una richiesta di generateContent così com'è, senza la descrizione del sito, al modello $model (vuoto: quello
	 * scelto), che aspetta al più $timeout secondi: il testo della risposta e i token che Google fa pagare.
	 *
	 * @param array<string, mixed> $body
	 * @return array{text: string, input: int, output: int}|WP_Error
	 */
	public static function ask( array $body, string $model = '', ?int $timeout = null ): array|WP_Error {
		$response = self::content( $body, $model, $timeout );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$text = self::text( $response );
		if ( is_wp_error( $text ) ) {
			return $text;
		}
		return [ 'text' => $text ] + self::tokens( $response );
	}

	/**
	 * I token che Google fa pagare per una risposta: i pensieri dei modelli che ragionano si pagano come la risposta.
	 *
	 * @param array<string, mixed> $response
	 * @return array{input: int, output: int}
	 */
	private static function tokens( array $response ): array {
		$usage = (array) ( $response['usageMetadata'] ?? [] );
		return [
			'input'  => (int) ( $usage['promptTokenCount'] ?? 0 ),
			'output' => (int) ( $usage['candidatesTokenCount'] ?? 0 ) + (int) ( $usage['thoughtsTokenCount'] ?? 0 ),
		];
	}

	/**
	 * @param array<string, mixed>|WP_Error $answer La risposta di ask().
	 * @return array{int, int} I token in ingresso e in uscita, anche di una risposta vuota o troncata (empty()).
	 */
	public static function used( array|WP_Error $answer ): array {
		$data = is_wp_error( $answer ) ? (array) $answer->get_error_data() : $answer;
		return [ (int) ( $data['input'] ?? 0 ), (int) ( $data['output'] ?? 0 ) ];
	}

	/**
	 * Il ragionamento più basso che il modello $model (vuoto: quello scelto) accetta, da mettere in generationConfig, per
	 * un compito che non ne chiede molto: senza, i pensieri sono la parte più cara e più lenta di una risposta. Gemini 2.5
	 * vuole un budget (512 va bene per Pro, Flash e Flash-Lite), i successivi un livello (LOW c'è in tutti, MINIMAL non
	 * nei Pro).
	 * ponytail: si riconosce dal nome; un modello nuovo che rifiuta LOW risponde 400, e va aggiunto qui.
	 *
	 * @return array<string, mixed>
	 */
	public static function thinking( string $model = '' ): array {
		$name = basename( $model ?: self::settings()['model'] );
		return match ( true ) {
			str_starts_with( $name, 'gemini-2.5' ) => [ 'thinkingConfig' => [ 'thinkingBudget' => 512 ] ],
			(bool) preg_match( '/^gemini-([3-9]|[1-9]\d)/', $name ) => [ 'thinkingConfig' => [ 'thinkingLevel' => 'LOW' ] ],
			default => [],
		};
	}

	/**
	 * Un turno di una conversazione: $body è la richiesta di generateContent (contents, tools, systemInstruction…),
	 * con la descrizione del sito in fondo alle istruzioni: il turno del modello e i token che Google fa pagare. Le parti
	 * del modello vanno rimandate come sono arrivate: i modelli che ragionano vogliono indietro le firme dei loro pensieri.
	 *
	 * @param array<string, mixed> $body
	 * @return array{content: array{role: 'model', parts: list<array<string, mixed>>}, input: int, output: int}|WP_Error
	 */
	public static function turn( array $body ): array|WP_Error {
		$instructions = self::settings()['instructions'];
		if ( '' !== $instructions ) {
			$body['systemInstruction']['parts'][] = [ 'text' => self::ABOUT . $instructions ];
		}
		$response = self::content( $body );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		// Solo testo, pensieri e funzioni: le immagini di un modello che disegna non tornano nella conversazione.
		$parts = [];
		foreach ( (array) ( $response['candidates'][0]['content']['parts'] ?? [] ) as $part ) {
			$part = array_intersect_key( (array) $part, array_flip( [ 'text', 'thought', 'thoughtSignature', 'functionCall' ] ) );
			if ( $part ) {
				$parts[] = $part;
			}
		}
		return $parts ? [
			'content' => [
				'role'  => 'model',
				'parts' => $parts,
			],
		] + self::tokens( $response ) : self::empty( $response );
	}

	/**
	 * L'embedding di un testo, dal modello scelto: $query per ciò che si cerca, altrimenti un testo in cui cercare, con il
	 * titolo del suo documento se ce l'ha. I modelli di EMBEDDINGS non hanno i task type: il compito va nel testo, nei
	 * formati di Google. Non ci sono nelle regioni, solo in global e nelle multi-regioni: con una regione europea o
	 * americana va alla sua multi-regione, che tiene lì i dati come la regione scelta.
	 *
	 * @return list<float>|WP_Error
	 */
	public static function embed( string $text, bool $query = false, string $title = '' ): array|WP_Error {
		$account = Google::account();
		if ( null === $account ) {
			return new WP_Error( 'barrio_ai_setup', __( 'Set up Google AI: the service account in Barrio → Settings and the model in Barrio → AI → Settings.', 'barrio-suite' ), [ 'status' => 400 ] );
		}
		$region   = self::settings()['location'];
		$location = match ( true ) {
			str_starts_with( $region, 'europe-' ) => 'eu',
			str_starts_with( $region, 'us-' ) => 'us',
			default => 'global',
		};
		$host     = 'global' === $location ? self::API : "https://aiplatform.{$location}.rep.googleapis.com/";
		$response = self::request(
			"{$host}v1/projects/{$account['project_id']}/locations/{$location}/" . self::settings()['embedding'] . ':embedContent',
			[
				'content'            => [ 'parts' => [ [ 'text' => ( $query ? 'task: search result | query: ' : 'title: ' . ( '' === $title ? 'none' : $title ) . ' | text: ' ) . $text ] ] ],
				'embedContentConfig' => [ 'outputDimensionality' => self::DIMENSIONS ],
			],
			15
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$values = $response['embedding']['values'] ?? null;
		return is_array( $values ) && self::DIMENSIONS === count( $values )
			? array_map( 'floatval', array_values( $values ) )
			: new WP_Error( 'barrio_ai_embedding', 'Google returned no embedding.', [ 'status' => 502 ] );
	}

	// I formati che Gemini legge, e quelli che l'editor di immagini del server converte. Non SVG: è un testo.
	public static function supported( string $mime ): bool {
		return in_array( $mime, self::IMAGES, true ) || ( str_starts_with( $mime, 'image/' ) && 'image/svg+xml' !== $mime && wp_image_editor_supports( [ 'mime_type' => $mime ] ) );
	}

	/**
	 * Un'immagine dei media per Google, come inlineData (Testi alternativi e gli allegati della chat): la dimensione
	 * large, o il file caricato se è più piccolo; mai un file oltre IMAGE_BYTES. In AVIF (il modulo Prestazioni), GIF o
	 * HEIC si converte in JPEG.
	 *
	 * @return array{mimeType: string, data: string}|WP_Error
	 */
	public static function image( WP_Post $post ): array|WP_Error {
		$file  = (string) get_attached_file( $post->ID );
		$large = image_get_intermediate_size( $post->ID, 'large' );
		if ( $large ) {
			$file = path_join( dirname( $file ), $large['file'] );
		}
		$mime = (string) wp_check_filetype( $file )['type'];
		$temp = '';
		if ( ! in_array( $mime, self::IMAGES, true ) ) {
			$editor = self::supported( $mime ) && is_file( $file ) ? wp_get_image_editor( $file ) : null;
			if ( null === $editor || is_wp_error( $editor ) ) {
				return self::unsupported();
			}
			// wp_tempnam() non c'è nella REST e in WP-Cron.
			require_once ABSPATH . 'wp-admin/includes/file.php';
			$temp = wp_tempnam( 'barrio-ai' );
			// Prestazioni trasformerebbe il JPEG in WebP o AVIF: questa copia resta JPEG.
			$jpeg  = static fn( mixed $formats ): mixed => is_array( $formats ) ? array_diff_key( $formats, [ 'image/jpeg' => true ] ) : $formats;
			add_filter( 'image_editor_output_format', $jpeg, PHP_INT_MAX );
			$saved = $editor->save( $temp, 'image/jpeg' );
			remove_filter( 'image_editor_output_format', $jpeg, PHP_INT_MAX );
			wp_delete_file( $temp );
			if ( is_wp_error( $saved ) ) {
				return self::unsupported();
			}
			[ $file, $temp, $mime ] = [ $saved['path'], $saved['path'], 'image/jpeg' ];
		}
		// Senza la dimensione large (spenta dal tema, o non generata) il file caricato può essere di qualunque peso.
		$size = is_file( $file ) ? (int) filesize( $file ) : 0;
		$data = $size && $size <= self::IMAGE_BYTES ? file_get_contents( $file ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- un file dei media di questo sito.
		if ( '' !== $temp ) {
			wp_delete_file( $temp );
		}
		if ( $size > self::IMAGE_BYTES ) {
			return new WP_Error( 'barrio_ai_size', __( 'The image is too large to send to Google.', 'barrio-suite' ), [ 'status' => 413 ] );
		}
		if ( false === $data ) {
			return new WP_Error( 'barrio_ai_file', __( 'The image file is missing.', 'barrio-suite' ), [ 'status' => 404 ] );
		}
		return [
			'mimeType' => $mime,
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- il formato di inlineData di Gemini.
			'data'     => base64_encode( $data ),
		];
	}

	private static function unsupported(): WP_Error {
		return new WP_Error( 'barrio_ai_format', __( 'This image format cannot be sent to Google.', 'barrio-suite' ), [ 'status' => 415 ] );
	}

	/**
	 * generateContent del modello $model, o di quello scelto.
	 *
	 * @param array<string, mixed> $body
	 * @return array<string, mixed>|WP_Error
	 */
	private static function content( array $body, string $model = '', ?int $timeout = null ): array|WP_Error {
		$settings = self::settings();
		$account  = Google::account();
		$model    = $model ?: $settings['model'];
		if ( null === $account || '' === $model ) {
			return new WP_Error( 'barrio_ai_setup', __( 'Set up Google AI: the service account in Barrio → Settings and the model in Barrio → AI → Settings.', 'barrio-suite' ), [ 'status' => 400 ] );
		}
		// Senza una regione, l'endpoint globale: Google sceglie quella con capacità libera.
		$location = $settings['location'] ?: 'global';
		$host     = '' === $settings['location'] ? self::API : "https://{$location}-aiplatform.googleapis.com/";
		return self::request( "{$host}v1/projects/{$account['project_id']}/locations/{$location}/{$model}:generateContent", $body, $timeout );
	}

	/**
	 * Bloccata dai filtri di sicurezza o troncata: il motivo è in blockReason o finishReason. I token si pagano lo stesso,
	 * e sono nei dati dell'errore.
	 *
	 * @param array<string, mixed> $body
	 */
	private static function empty( array $body ): WP_Error {
		$reason = (string) ( $body['promptFeedback']['blockReason'] ?? $body['candidates'][0]['finishReason'] ?? '' );
		/* translators: %s: reason given by Google, for example SAFETY or MAX_TOKENS. */
		return new WP_Error( 'barrio_ai_empty', sprintf( __( 'Google returned no text (%s). Try again, or choose another model.', 'barrio-suite' ), $reason ), self::tokens( $body ) + [ 'status' => 502 ] );
	}

	/**
	 * Gli elementi $key di tutte le pagine di una lista dell'API.
	 *
	 * @return list<array<string, mixed>>|WP_Error
	 */
	private static function pages( string $path, string $key ): array|WP_Error {
		$items = [];
		$page  = '';
		// ponytail: al più 10 pagine da 100, più dei modelli e delle regioni di Google di oggi.
		for ( $i = 0; $i < 10; $i++ ) {
			$body = self::request( self::API . "{$path}?pageSize=100" . ( '' === $page ? '' : '&pageToken=' . rawurlencode( $page ) ) );
			if ( is_wp_error( $body ) ) {
				return $body;
			}
			$items = [ ...$items, ...array_values( array_filter( (array) ( $body[ $key ] ?? [] ), 'is_array' ) ) ];
			$page  = (string) ( $body['nextPageToken'] ?? '' );
			if ( '' === $page ) {
				break;
			}
		}
		return $items;
	}

	/**
	 * GET senza $body, POST con, con il token del service account. Nei dati dell'errore il codice HTTP di Google (code).
	 *
	 * @param array<string, mixed>|null $body
	 * @return array<string, mixed>|WP_Error
	 */
	private static function request( string $url, ?array $body = null, ?int $timeout = null ): array|WP_Error {
		$token = Google::token( self::SCOPE );
		if ( $token instanceof WP_Error ) {
			return $token;
		}
		$response = wp_remote_request(
			$url,
			[
				'method'  => null === $body ? 'GET' : 'POST',
				// I modelli che ragionano possono metterci decine di secondi.
				'timeout' => $timeout ?? ( null === $body ? 15 : 60 ),
				'headers' => [
					'Authorization' => "Bearer {$token}",
					'Content-Type'  => 'application/json',
					// Oltre 1 MB (le immagini di una conversazione) WordPress manderebbe Expect: 100-Continue, a cui
					// Google risponde 417.
					'Expect'        => '',
				],
				'body'    => null === $body ? '' : (string) wp_json_encode( $body ),
			]
		);
		if ( is_wp_error( $response ) ) {
			/* translators: %s: the technical error, like cURL error 28: Operation timed out. */
			return new WP_Error( 'barrio_ai_http', sprintf( __( 'Google AI did not answer: try again in a moment. (%s)', 'barrio-suite' ), $response->get_error_message() ), [ 'status' => 502 ] );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$json = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || ! is_array( $json ) ) {
			// Per esempio l'API di Vertex AI non attiva nel progetto, o il ruolo che manca al service account.
			$message = is_array( $json ) ? (string) ( $json['error']['message'] ?? '' ) : '';
			/* translators: 1: HTTP status code, 2: error message from Google. */
			return new WP_Error( 'barrio_ai_http', trim( sprintf( __( 'Google answered with error %1$d. %2$s', 'barrio-suite' ), $code, $message ) ), compact( 'code' ) + [ 'status' => 502 ] );
		}
		return $json;
	}
}
