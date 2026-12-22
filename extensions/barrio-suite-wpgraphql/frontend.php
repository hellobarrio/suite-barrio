<?php
// Il frontend headless: indirizzo e token in barrio_frontend, con le rotte /barrio/v1/frontend della card di Barrio →
// Impostazioni (assets/src/general/Frontend.js, nel core, che la mostra con barrioAdmin.frontend), e la revalidation di
// Next.js al posto di quella del prototipo, con la stessa chiamata e gli stessi tag, così i frontend non cambiano. Si
// collega sempre, anche con i moduli spenti: i tag di una richiesta partono alla fine, in una chiamata sola.

use BarrioSuite\Banners\BannerRepository;
use BarrioSuite\Content;
use BarrioSuite\Crypto;
use BarrioSuite\Popups\PopupRepository;
use WpOrg\Requests\Exception as RequestsException;
use WpOrg\Requests\Response;

defined( 'ABSPATH' ) || exit;

function barrio_wpgraphql_frontend_boot(): void {
	// Con l'opzione che esiste, anche vuota, le richieste GraphQL non la cercano nel database finché il frontend non è
	// configurato. Qui e non all'attivazione, come barrio_disabled_modules nel core: in una rete l'attivazione gira solo
	// sul sito da cui parte.
	$frontend = get_option( 'barrio_frontend' );
	if ( false === $frontend ) {
		add_option( 'barrio_frontend', [], '', true );
	} elseif ( isset( $frontend['token'] ) ) {
		// Fino alla 0.1.7 il token era in chiaro.
		barrio_wpgraphql_frontend_save( (string) ( $frontend['url'] ?? '' ), (string) $frontend['token'] );
	}
	add_action( 'rest_api_init', 'barrio_wpgraphql_frontend_rest' );
	add_filter( 'barrio_admin_data', static fn( array $data ): array => $data + [ 'frontend' => current_user_can( 'manage_options' ) ] );
	// Messa online (src/Launch.php del core, che ha anche i campi): fatto con l'indirizzo e niente in sospeso.
	add_filter( 'barrio_launch_steps', static fn( array $steps ): array => $steps + [ 'frontend' => '' !== barrio_wpgraphql_frontend()['url'] && ! barrio_wpgraphql_pending()['tags'] ] );
	// Per ultima: con PHP-FPM chiude la risposta, e dopo gli altri callback di shutdown non potrebbero più stampare.
	add_action( 'shutdown', 'barrio_wpgraphql_revalidate_shutdown', PHP_INT_MAX );
	add_action(
		'barrio_wpgraphql_revalidate_retry',
		static function (): void {
			barrio_wpgraphql_revalidate_send( true );
		}
	);

	add_action( 'wp_after_insert_post', static fn( int $id, WP_Post $post, bool $update, ?WP_Post $before ) => barrio_wpgraphql_revalidate( ...barrio_wpgraphql_post_tags( $post, $before ) ), 10, 4 );
	add_action( 'before_delete_post', static fn( int $id, WP_Post $post ) => barrio_wpgraphql_revalidate( ...barrio_wpgraphql_post_tags( $post ) ), 10, 2 );
	// Il termine prima della modifica, per l'indirizzo di prima, e dopo.
	add_action( 'edit_terms', static fn( int $id ) => barrio_wpgraphql_revalidate( ...barrio_wpgraphql_term_tags( $id ) ) );
	add_action( 'edited_term', static fn( int $id ) => barrio_wpgraphql_revalidate( ...barrio_wpgraphql_term_tags( $id ) ) );
	add_action( 'pre_delete_term', static fn( int $id ) => barrio_wpgraphql_revalidate( ...barrio_wpgraphql_term_tags( $id ) ) );
	add_action( 'wp_update_nav_menu', static fn() => barrio_wpgraphql_revalidate( 'wp:menu' ) );
	add_action( 'wp_delete_nav_menu', static fn() => barrio_wpgraphql_revalidate( 'wp:menu' ) );
	add_action( 'barrio_seo_changed', static fn( string $what, int $id = 0 ) => barrio_wpgraphql_revalidate( ...barrio_wpgraphql_seo_tags( $what, $id ) ), 10, 2 );
	add_action( 'barrio_forms_changed', static fn( int $id ) => barrio_wpgraphql_revalidate( "form_{$id}" ) );
	add_action( 'barrio_hours_changed', static fn() => barrio_wpgraphql_revalidate( 'wp:orari' ) );
	// wp:option nel frontend copre anche lo schema, che prende da qui nome, contatti e indirizzo.
	add_action( 'barrio_company_changed', static fn() => barrio_wpgraphql_revalidate( 'wp:option' ) );
	add_action( 'barrio_ordering_changed', static fn( string $kind, string $name ) => barrio_wpgraphql_revalidate( "wp:type:{$name}" ), 10, 2 );
	// hbChatbot cambia con le impostazioni del chatbot e con l'AI del sito, senza la quale è null (Chatbot\Widget::on()).
	foreach ( [ 'barrio_chatbot', 'barrio_ai', 'barrio_google' ] as $option ) {
		foreach ( [ 'add_option_', 'update_option_', 'delete_option_' ] as $hook ) {
			add_action( $hook . $option, static fn() => barrio_wpgraphql_revalidate( 'wp:chatbot' ) );
		}
	}
	// Un alt cambiato, a mano o generato, è nelle pagine del contenuto a cui l'immagine è allegata.
	foreach ( [ 'added_post_meta', 'updated_post_meta' ] as $hook ) {
		add_action(
			$hook,
			static function ( mixed $meta_id, int $id, string $key ): void {
				$parent = '_wp_attachment_image_alt' === $key ? wp_get_post_parent_id( $id ) : 0;
				// get_post( 0 ) darebbe il contenuto della pagina.
				$parent = $parent ? get_post( $parent ) : null;
				if ( $parent ) {
					barrio_wpgraphql_revalidate( ...barrio_wpgraphql_post_tags( $parent ) );
				}
			},
			10,
			3
		);
	}
	$periods = [
		'popups'  => [ 'wp:popup', PopupRepository::class ],
		'banners' => [ 'wp:banner', BannerRepository::class ],
	];
	foreach ( $periods as $module => [ $tag, $repository ] ) {
		add_action(
			"barrio_{$module}_changed",
			static function () use ( $module, $tag, $repository ): void {
				barrio_wpgraphql_revalidate( $tag );
				barrio_wpgraphql_schedule( "barrio_wpgraphql_{$module}_period", [ $repository, 'all' ] );
			}
		);
		add_action( "barrio_wpgraphql_{$module}_period", static fn() => barrio_wpgraphql_revalidate( $tag ) );
	}
}

/** @return array{url: string, token: string} */
function barrio_wpgraphql_frontend(): array {
	$frontend = (array) get_option( 'barrio_frontend', [] );
	return [
		'url'   => (string) ( $frontend['url'] ?? '' ),
		'token' => isset( $frontend['secret'] ) ? (string) Crypto::decrypt( (string) $frontend['secret'] ) : (string) ( $frontend['token'] ?? '' ),
	];
}

function barrio_wpgraphql_frontend_save( string $url, string $token ): void {
	update_option(
		'barrio_frontend',
		[
			'url'    => $url,
			'secret' => '' === $token ? '' : Crypto::encrypt( $token ),
		],
		true
	);
}

/**
 * Per la card: i tag che il frontend non ha ancora ricevuto, con l'errore e l'ora dell'ultima chiamata non riuscita.
 *
 * @return array{url: string, token: string, error: string, pending: int, failed: int}
 */
function barrio_wpgraphql_frontend_get(): array {
	$pending = barrio_wpgraphql_pending();
	return barrio_wpgraphql_frontend() + [
		'error'   => $pending['error'],
		'pending' => count( $pending['tags'] ),
		'failed'  => $pending['time'],
	];
}

/** @return array{tags: list<string>, error: string, time: int} */
function barrio_wpgraphql_pending(): array {
	$pending = (array) get_option( 'barrio_frontend_pending', [] );
	return [
		'tags'  => array_values( array_map( 'strval', (array) ( $pending['tags'] ?? [] ) ) ),
		'error' => (string) ( $pending['error'] ?? '' ),
		'time'  => (int) ( $pending['time'] ?? 0 ),
	];
}

function barrio_wpgraphql_frontend_rest(): void {
	register_rest_route(
		'barrio/v1',
		'/frontend',
		[
			[
				'methods'             => 'GET',
				'callback'            => 'barrio_wpgraphql_frontend_get',
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
			],
			[
				'methods'             => 'PUT',
				'callback'            => 'barrio_wpgraphql_frontend_put',
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
				'args'                => [
					'url'   => [
						'type'     => 'string',
						'required' => true,
					],
					'token' => [
						'type'      => 'string',
						'required'  => true,
						'maxLength' => 200,
					],
				],
			],
		]
	);
	register_rest_route(
		'barrio/v1',
		'/frontend/clear',
		[
			'methods'             => 'POST',
			'callback'            => 'barrio_wpgraphql_frontend_clear',
			'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
			'args'                => [
				// Senza: rimanda i tag in sospeso (Riprova).
				'tags' => [
					'type'    => 'string',
					'default' => '',
				],
			],
		]
	);
}

/** @return array{url: string, token: string, error: string, pending: int, failed: int}|WP_Error */
function barrio_wpgraphql_frontend_put( WP_REST_Request $request ): array|WP_Error {
	$url = trim( (string) $request['url'] );
	// https per primo: è il protocollo che esc_url_raw() mette a un indirizzo scritto senza.
	$clean = '' === $url ? '' : untrailingslashit( esc_url_raw( $url, [ 'https', 'http' ] ) );
	$parts = (array) wp_parse_url( $clean );
	// Un percorso è ammesso (il basePath di Next.js); con una query /api/revalidate/ finirebbe dentro di lei.
	if ( '' !== $url && ( empty( $parts['host'] ) || array_intersect_key( $parts, array_flip( [ 'query', 'fragment', 'user' ] ) ) ) ) {
		return new WP_Error( 'barrio_frontend_url', __( 'The address of the frontend must start with https:// or http://.', 'barrio-suite-wpgraphql' ), [ 'status' => 400 ] );
	}
	// Salvato com'è, non ripulito: deve restare uguale a quello del frontend. Senza spazi né a capo, che in un header
	// non sono ammessi.
	$token = trim( (string) $request['token'] );
	if ( ! preg_match( '#^[A-Za-z0-9._~+/=-]*$#D', $token ) ) {
		return new WP_Error( 'barrio_frontend_token', __( 'The token can only have letters, numbers and the characters . _ ~ + / = - without spaces.', 'barrio-suite-wpgraphql' ), [ 'status' => 400 ] );
	}
	barrio_wpgraphql_frontend_save( $clean, $token );
	// Senza indirizzo non si manda più niente: l'errore resterebbe per sempre.
	if ( '' === $clean ) {
		delete_option( 'barrio_frontend_pending' );
	}
	return barrio_wpgraphql_frontend_get();
}

/**
 * Svuota a mano la cache di alcuni tag, come il pulsante del prototipo, con l'indirizzo e il token salvati; senza tag
 * rimanda quelli in sospeso.
 *
 * @return array{message: string}|WP_Error
 */
function barrio_wpgraphql_frontend_clear( WP_REST_Request $request ): array|WP_Error {
	$tags = array_filter( array_map( 'trim', explode( ',', sanitize_text_field( (string) $request['tags'] ) ) ) );
	if ( '' === barrio_wpgraphql_frontend()['url'] || ( ! $tags && ! barrio_wpgraphql_pending()['tags'] ) ) {
		return new WP_Error( 'barrio_frontend_clear', __( 'Write the address of the frontend and at least one tag.', 'barrio-suite-wpgraphql' ), [ 'status' => 400 ] );
	}
	barrio_wpgraphql_revalidate( ...$tags );
	$error = barrio_wpgraphql_frontend_error( barrio_wpgraphql_revalidate_send( ! $tags ) );
	return '' === $error ? [ 'message' => __( 'The frontend cleared its cache.', 'barrio-suite-wpgraphql' ) ] : new WP_Error( 'barrio_frontend_clear', $error, [ 'status' => 502 ] );
}

/**
 * Perché il frontend non ha svuotato la cache, o '' se l'ha fatto.
 *
 * @param array<string, mixed>|WP_Error|null $response
 */
function barrio_wpgraphql_frontend_error( array|WP_Error|null $response ): string {
	if ( null === $response ) {
		return '';
	}
	$code = is_array( $response ) ? (int) wp_remote_retrieve_response_code( $response ) : 0;
	if ( 0 === $code ) {
		return trim( __( 'The frontend did not answer: check its address.', 'barrio-suite-wpgraphql' ) . ' ' . ( is_wp_error( $response ) ? $response->get_error_message() : '' ) );
	}
	/* translators: %d: HTTP status code, like 401. */
	return $code >= 300 ? sprintf( __( 'The frontend answered with the error %d: with 401, the token is not the one of the frontend.', 'barrio-suite-wpgraphql' ), $code ) : '';
}

// Alla chiamata di fine richiesta, ognuno una volta: i tag sono le chiavi.
function barrio_wpgraphql_revalidate( string ...$tags ): void {
	global $barrio_wpgraphql_tags;
	$barrio_wpgraphql_tags = (array) $barrio_wpgraphql_tags + array_fill_keys( $tags, true );
}

function barrio_wpgraphql_revalidate_shutdown(): void {
	global $barrio_wpgraphql_tags;
	if ( ! $barrio_wpgraphql_tags || '' === barrio_wpgraphql_frontend()['url'] ) {
		$barrio_wpgraphql_tags = [];
		return;
	}
	// Chi salva non aspetta il frontend: con PHP-FPM e LiteSpeed la risposta parte prima della chiamata. Senza, la aspetta
	// per poco: ciò che non arriva resta in sospeso e riparte dopo 5 minuti.
	$finish = current( array_filter( [ 'fastcgi_finish_request', 'litespeed_finish_request' ], 'function_exists' ) );
	if ( $finish ) {
		$finish();
	}
	barrio_wpgraphql_revalidate_send( false, $finish ? 5 : 2 );
}

/**
 * Il token non segue un redirect verso un altro host; quello di Next.js per lo slash finale sì, e così il www.
 *
 * @param array<string, string> $headers
 * @param mixed                 $data
 * @param array<string, mixed>  $options
 */
function barrio_wpgraphql_same_host( string $location, array $headers, mixed $data, array $options, Response $from ): void {
	$host = static fn( string $url ): string => (string) preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) );
	if ( $host( $location ) !== $host( $from->url ) ) {
		/* translators: %s: host name, like www.example.com. */
		throw new RequestsException( sprintf( __( 'It redirects to another host, %s: the token goes only to the address written here.', 'barrio-suite-wpgraphql' ), $host( $location ) ), 'barrio_frontend_redirect' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- lo mostra React, che fa già l'escape.
	}
}

/**
 * La chiamata del prototipo, GET {frontend}/api/revalidate/?tag=a,b, con il token al posto del suo "Bearer YOUR_TOKEN".
 * Svuota la coda, con i tag rimasti in sospeso, e dà il primo fallimento o l'ultima risposta; null se non c'era niente
 * o manca l'indirizzo. $retry rimanda quelli in sospeso anche senza tag nuovi, e se fallisce non ritenta più da solo.
 *
 * @return array<string, mixed>|WP_Error|null
 */
function barrio_wpgraphql_revalidate_send( bool $retry = false, int $timeout = 5 ): array|WP_Error|null {
	global $barrio_wpgraphql_tags;
	$tags                  = (array) $barrio_wpgraphql_tags;
	$barrio_wpgraphql_tags = [];
	// Prima di leggere l'opzione: finché nessuno la salva non esiste, e costerebbe una query a ogni richiesta.
	if ( ! $tags && ! $retry ) {
		return null;
	}
	$frontend = barrio_wpgraphql_frontend();
	if ( '' === $frontend['url'] ) {
		return null;
	}
	$pending = barrio_wpgraphql_pending();
	$tags    = array_keys( array_fill_keys( $pending['tags'], true ) + $tags );
	if ( ! $tags ) {
		return null;
	}
	$response = null;
	$failure  = null;
	$failed   = [];
	// In una rete di siti chi scrive l'indirizzo non è il super admin: niente host privati. Su un sito singolo sì, per
	// il frontend in sviluppo su localhost.
	$get = is_multisite() ? 'wp_safe_remote_get' : 'wp_remote_get';
	// Una chiamata ogni 100 tag: con una modifica in blocco di molti contenuti un URL oltre gli 8 KB si può rifiutare.
	$chunks = array_chunk( $tags, 100 );
	add_action( 'requests-requests.before_redirect', 'barrio_wpgraphql_same_host', 10, 5 );
	while ( $chunks ) {
		$chunk    = array_shift( $chunks );
		$response = $get(
			"{$frontend['url']}/api/revalidate/?" . http_build_query( [ 'tag' => implode( ',', $chunk ) ] ),
			[
				'timeout' => $timeout,
				'headers' => '' === $frontend['token'] ? [] : [ 'Authorization' => "Bearer {$frontend['token']}" ],
			]
		);
		if ( '' === barrio_wpgraphql_frontend_error( $response ) ) {
			continue;
		}
		$failure ??= $response;
		$failed    = [ ...$failed, ...$chunk ];
		// Un frontend che non risponde, un token rifiutato o una rotta che non c'è valgono per ogni blocco: non si
		// chiama una volta per blocco, e i tag che restano aspettano con questi. Un 403 no: un WAF può rifiutare un
		// blocco solo, che in testa ai sospesi fermerebbe tutto.
		if ( is_wp_error( $response ) || in_array( (int) wp_remote_retrieve_response_code( $response ), [ 401, 404 ], true ) ) {
			$failed = array_merge( $failed, ...$chunks );
			break;
		}
	}
	remove_action( 'requests-requests.before_redirect', 'barrio_wpgraphql_same_host' );
	if ( ! $failed && ! $pending['tags'] ) {
		return $response;
	}
	// Riletti dal database: se intanto un'altra richiesta li ha cambiati i suoi restano, al più partono due volte.
	wp_cache_delete( 'barrio_frontend_pending', 'options' );
	wp_cache_delete( 'notoptions', 'options' );
	$now = barrio_wpgraphql_pending();
	// I tag non arrivati restano per la chiamata successiva, e l'errore per la card finché non arrivano: altrimenti
	// il sito smette di aggiornarsi e in WordPress non lo dice niente.
	if ( $failed ) {
		update_option(
			'barrio_frontend_pending',
			[
				'tags'  => $now === $pending ? $failed : array_values( array_unique( [ ...$now['tags'], ...$failed ] ) ),
				'error' => barrio_wpgraphql_frontend_error( $failure ),
				'time'  => time(),
			],
			false
		);
		if ( ! $retry && ! wp_next_scheduled( 'barrio_wpgraphql_revalidate_retry' ) ) {
			wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, 'barrio_wpgraphql_revalidate_retry' );
		}
	} elseif ( $now === $pending ) {
		delete_option( 'barrio_frontend_pending' );
	}
	return $failure ?? $response;
}

/**
 * I tag di un contenuto che il frontend legge, se era o è pubblico: l'URI di prima e quello di adesso, perché il
 * frontend tiene in cache anche la pagina che un cestino, una bozza o un nuovo slug tolgono; poi il tipo e l'ID.
 * Le bozze, le revisioni e i salvataggi automatici non cambiano il frontend; le immagini nemmeno, e ogni caricamento
 * sarebbe una chiamata. Con un indirizzo nuovo anche i discendenti, che lo hanno nel loro.
 *
 * @return list<string>
 */
function barrio_wpgraphql_post_tags( WP_Post $post, ?WP_Post $before = null ): array {
	if ( 'attachment' === $post->post_type || ! in_array( $post->post_type, get_post_types( [ 'show_in_graphql' => true ] ), true ) ) {
		return [];
	}
	$tags = [];
	foreach ( [ $before, $post ] as $item ) {
		if ( $item && is_post_status_viewable( (string) get_post_status( $item ) ) ) {
			$tags[] = barrio_wpgraphql_uri_tag( (string) get_permalink( $item ) );
		}
	}
	$tags = $tags ? [ ...$tags, "wp:type:{$post->post_type}", "page_{$post->ID}" ] : [];
	$path = static fn( WP_Post $item ): string => str_replace( '/', '_', (string) get_page_uri( $item ) );
	if ( $before && is_post_type_hierarchical( $post->post_type ) && $path( $before ) !== $path( $post ) ) {
		try {
			$pages = Content::below( $post );
		} catch ( RuntimeException ) {
			// Un errore del database non ferma il salvataggio: restano i tag della pagina.
			$pages = [];
		}
		foreach ( $pages as $page ) {
			$tag  = barrio_wpgraphql_uri_tag( (string) get_permalink( $page ) );
			$old  = $path( $before ) . substr( $path( $page ), strlen( $path( $post ) ) );
			$tags = [ ...$tags, substr( $tag, 0, -strlen( $path( $page ) ) ) . $old, $tag, "page_{$page->ID}" ];
		}
	}
	return $tags;
}

/**
 * I tag della pagina di un termine di una tassonomia pubblica che il frontend legge, e quello della tassonomia.
 *
 * @return list<string>
 */
function barrio_wpgraphql_term_tags( int $id ): array {
	$term  = get_term( $id );
	$shown = get_taxonomies(
		[
			'public'          => true,
			'show_in_graphql' => true,
		]
	);
	$link  = $term instanceof WP_Term && in_array( $term->taxonomy, $shown, true ) ? get_term_link( $term ) : null;
	return is_string( $link ) ? [ barrio_wpgraphql_uri_tag( $link ), "wp:type:{$term->taxonomy}" ] : [];
}

// Come nel frontend: /servizi/web-design/ → wp:uri:servizi_web-design, la home → wp:uri:. Con WordPress in una
// sottocartella l'URI che il frontend conosce, quello di WPGraphQL, non ha il percorso della home.
function barrio_wpgraphql_uri_tag( string $link ): string {
	$home = '#^' . preg_quote( trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' ), '#' ) . '(/|$)#';
	return 'wp:uri:' . str_replace( '/', '_', (string) preg_replace( $home, '', trim( wp_make_link_relative( $link ), '/' ) ) );
}

/** @return list<string> */
function barrio_wpgraphql_seo_tags( string $what, int $id ): array {
	$post = 'post' === $what ? get_post( $id ) : null;
	$tags = $post ? barrio_wpgraphql_post_tags( $post ) : [];
	return match ( $what ) {
		// Il noindex di un contenuto lo toglie anche dalla sitemap; una bozza non c'è mai stata.
		'post'      => $tags ? [ ...$tags, 'wp:sitemap' ] : [],
		'redirects' => [ 'wp:redirects' ],
		// I meta di un termine anche nella sua pagina; llms.txt elenca i termini indicizzabili.
		'term'      => [ ...barrio_wpgraphql_term_tags( $id ), 'wp:seo', 'wp:schema', 'wp:sitemap', 'wp:llms' ],
		default     => [ 'wp:seo', 'wp:schema', 'wp:sitemap', 'wp:llms' ],
	};
}

/**
 * Una revalidation a ogni inizio e fine futuri degli accesi, perché lì cambia ciò che il frontend mostra senza che
 * niente si salvi. Il timestamp negli argomenti tiene distinti due eventi a meno di 10 minuti.
 *
 * @param callable(): list<array{is_enabled: bool, starts_at: string|null, ends_at: string|null}> $all
 */
function barrio_wpgraphql_schedule( string $hook, callable $all ): void {
	wp_unschedule_hook( $hook );
	foreach ( array_filter( $all(), static fn( array $item ): bool => $item['is_enabled'] ) as $item ) {
		foreach ( [ $item['starts_at'], $item['ends_at'] ] as $date ) {
			$time = null === $date ? 0 : (int) strtotime( "{$date} UTC" );
			if ( $time > time() ) {
				wp_schedule_single_event( $time, $hook, [ $time ] );
			}
		}
	}
}

// Eliminando l'estensione: l'indirizzo e il token del frontend, i tag in sospeso, la sitemap in cache e gli eventi.
function barrio_wpgraphql_uninstall(): void {
	$sites = is_multisite() ? get_sites(
		[
			'fields' => 'ids',
			'number' => 0,
		]
	) : [ 0 ];
	foreach ( $sites as $site ) {
		if ( $site ) {
			switch_to_blog( (int) $site );
		}
		delete_option( 'barrio_frontend' );
		delete_option( 'barrio_frontend_pending' );
		delete_transient( 'barrio_wpgraphql_sitemap_entries' );
		foreach ( [ 'barrio_wpgraphql_revalidate_retry', 'barrio_wpgraphql_popups_period', 'barrio_wpgraphql_banners_period' ] as $hook ) {
			wp_unschedule_hook( $hook );
		}
		if ( $site ) {
			restore_current_blog();
		}
	}
}
