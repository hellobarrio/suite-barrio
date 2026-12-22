<?php

namespace BarrioSuite\Seo;

use BarrioSuite\Content;
use BarrioSuite\I18n;
use WP;
use WP_Post;
use WP_Term;

/**
 * llms.txt e llms-full.txt: li genera WordPress alla prima richiesta e li tiene in cache finché un
 * contenuto, un termine, un menu o le impostazioni non cambiano. Solo contenuti indicizzabili e mai quelli
 * protetti da password. Un file vero nella cartella del sito ha la precedenza: il web server lo serve prima.
 * Un sito nascosto ai motori di ricerca non li pubblica; l'estensione WPGraphQL li dà comunque al frontend.
 */
final class Llms {

	private const FILES = [
		'llms.txt'      => false,
		'llms-full.txt' => true,
	];

	// parse_request.
	public static function serve( WP $wp ): void {
		if ( ! isset( self::FILES[ $wp->request ] ) || ! get_option( 'blog_public' ) ) {
			return;
		}
		header( 'Content-Type: text/plain; charset=utf-8' );
		send_nosniff_header();
		echo self::get( self::FILES[ $wp->request ] )['text']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- testo semplice, non HTML: esc_html() cambierebbe le &.
		exit;
	}

	/**
	 * Il testo dalla cache, con il momento in cui è stato generato. Una copia per indirizzo del sito, perché
	 * l'estensione WPGraphQL porta i link sul frontend headless (barrio_seo_url) e WordPress no, e per versione del
	 * plugin: una precedente poteva contenere testi riservati.
	 *
	 * @return array{text: string, time: int}
	 */
	public static function get( bool $full ): array {
		$key   = $full ? 'barrio_seo_llms_full' : 'barrio_seo_llms';
		$home  = Meta::url( home_url( '/' ) ) . ' ' . BARRIO_SUITE_VERSION;
		$cache = get_transient( $key );
		$cache = is_array( $cache ) ? $cache : [];
		// Al più un giorno, per ciò che cambia senza passare dagli hook di flush().
		if ( ! isset( $cache[ $home ]['time'] ) || $cache[ $home ]['time'] < time() - DAY_IN_SECONDS ) {
			$cache[ $home ] = [
				'text' => self::build( $full ),
				'time' => time(),
			];
			set_transient( $key, $cache, DAY_IN_SECONDS );
		}
		return $cache[ $home ];
	}

	// Con i conteggi (RestContents) e gli elenchi dei contenuti (Schema), che cambiano con le stesse cose. Su ogni
	// clean_post_cache: con la cache già vuota, nessuna query.
	public static function flush(): void {
		foreach ( [ 'barrio_seo_llms', 'barrio_seo_llms_full', 'barrio_seo_stats', 'barrio_seo_lists' ] as $key ) {
			if ( false !== get_transient( $key ) ) {
				delete_transient( $key );
			}
		}
	}

	/**
	 * Includi, Solo link o Escludi, senza una scelta. Dei tipi diversi da articoli e pagine solo i link: il loro
	 * testo può essere riservato senza che the_content lo dica (corsi, aree per gli iscritti, modelli dei page builder).
	 */
	public static function preset( string $group, string $name ): string {
		return 'post_types' === $group && ! in_array( $name, [ 'post', 'page' ], true ) ? 'links' : 'include';
	}

	// Con più lingue un blocco per lingua, la principale per prima. Come lo vede chi non ha un account, chiunque lo chieda.
	public static function build( bool $full ): string {
		$languages = I18n::languages();
		return Content::as_visitor(
			static fn(): string => implode(
				"---\n\n",
				array_map( static fn( string $lang ): string => I18n::in( $lang, static fn(): string => self::language( $full, count( $languages ) > 1 ? $lang : '' ) ), $languages )
			)
		);
	}

	/**
	 * Intestazione e introduzione, una sezione per tipo e per tassonomia secondo le impostazioni (Includi,
	 * Solo link, Escludi), poi i menu, nella lingua attuale. llms.txt ha 10 voci per sezione e i riassunti,
	 * llms-full.txt 500 contenuti per tipo, 500 termini per tassonomia e i contenuti.
	 *
	 * @param string $lang Il codice nel titolo, con più lingue.
	 */
	private static function language( bool $full, string $lang ): string {
		$settings = Settings::get()['llms'];
		$limit    = $full ? 500 : 10;
		$intro    = Settings::text( 'llms_intro', I18n::current() );
		// ponytail: con WPML la riga > è l'indirizzo del sito in ogni lingua, perché WPML converte home_url
		// con la lingua della richiesta; i link dei contenuti sono quelli della lingua.
		$md = '# ' . Meta::text( get_bloginfo( 'name' ) ) . ( '' === $lang ? '' : ' (' . strtoupper( $lang ) . ')' )
			. "\n\n> " . Meta::url( home_url( '/' ) ) . "\n\n" . ( '' === $intro ? '' : "{$intro}\n\n" );

		foreach ( Module::post_types() as $type ) {
			$mode = $settings['post_types'][ $type->name ] ?? self::preset( 'post_types', $type->name );
			/** @var list<WP_Post> $posts */
			$posts = 'exclude' === $mode ? [] : get_posts(
				[
					'post_type'        => $type->name,
					'numberposts'      => $limit,
					'orderby'          => $type->hierarchical ? [
						'menu_order' => 'ASC',
						'title'      => 'ASC',
					] : [ 'date' => 'DESC' ],
					// Con i filtri, perché il plugin multilingua tenga la lingua del blocco.
					'suppress_filters' => false,
				] + Meta::indexable( 'post_types', $type->name )
			);
			if ( $posts ) {
				$md .= "## {$type->labels->name}\n\n";
				foreach ( $posts as $post ) {
					$md .= self::post( $post, $mode, $full, $settings['taxonomies'] );
				}
				$md .= 'links' === $mode ? "\n" : '';
			}
		}

		foreach ( Module::taxonomies() as $taxonomy ) {
			$mode = $settings['taxonomies'][ $taxonomy->name ] ?? self::preset( 'taxonomies', $taxonomy->name );
			/** @var list<WP_Term>|\WP_Error $terms */
			$terms = 'exclude' === $mode ? [] : get_terms(
				[
					'taxonomy' => $taxonomy->name,
					'number'   => $limit,
				] + Meta::indexable( 'taxonomies', $taxonomy->name )
			);
			if ( is_array( $terms ) && $terms ) {
				$md .= "## {$taxonomy->labels->name}\n\n";
				foreach ( $terms as $term ) {
					$description = 'include' === $mode ? Meta::text( $term->description ) : '';
					$md         .= '- ' . self::link( $term->name, get_term_link( $term ) ) . ( '' === $description ? '' : " — {$description}" ) . "\n";
				}
				$md .= "\n";
			}
		}

		$menus = '';
		// Solo i menu che il tema mostra: quelli senza posizione restano da un tema precedente.
		$shown = array_filter( get_nav_menu_locations() );
		foreach ( $shown ? wp_get_nav_menus( [ 'include' => $shown ] ) : [] as $menu ) {
			$links = [];
			foreach ( wp_get_nav_menu_items( $menu->term_id ) ?: [] as $item ) {
				// Il core lascia valide le voci verso pagine private o in bozza; link e archivi restano.
				$post   = 'post_type' === $item->type ? get_post( (int) $item->object_id ) : null;
				$term   = 'taxonomy' === $item->type ? get_term( (int) $item->object_id, $item->object ) : null;
				$hidden = match ( $item->type ) {
					'post_type' => ! $post || ! is_post_publicly_viewable( $post ) || '' !== $post->post_password || ! Meta::post( $post, false )['index'],
					'taxonomy'  => ! $term instanceof WP_Term || ! is_taxonomy_viewable( $term->taxonomy ) || ! Meta::term( $term )['index'],
					default     => false,
				};
				if ( $item->url && $item->title && ! $hidden ) {
					$links[] = self::link( $item->title, $item->url );
				}
			}
			$menus .= $links ? "**{$menu->name}:** " . implode( ' · ', $links ) . "\n" : '';
		}
		return $md . ( '' === $menus ? '' : '## ' . __( 'Navigation', 'barrio-suite' ) . "\n\n{$menus}" );
	}

	/** @param array<string, string> $tax_modes */
	private static function post( WP_Post $post, string $mode, bool $full, array $tax_modes ): string {
		$link = self::link( Meta::post_title( $post ), get_permalink( $post ) );
		if ( 'links' === $mode ) {
			return "- {$link}\n";
		}
		$text = $full ? Meta::content( $post, 4000 ) : Meta::post( $post )['description'];
		$info = 'post' === $post->post_type ? '**' . __( 'Date', 'barrio-suite' ) . ':** ' . get_the_date( 'Y-m-d', $post ) . "  \n" : '';
		foreach ( array_intersect_key( get_object_taxonomies( $post, 'objects' ), Module::taxonomies() ) as $taxonomy ) {
			$tax_mode = $tax_modes[ $taxonomy->name ] ?? self::preset( 'taxonomies', $taxonomy->name );
			$terms    = 'exclude' !== $tax_mode ? get_the_terms( $post, $taxonomy->name ) : false;
			if ( is_array( $terms ) ) {
				$names = array_map( static fn( WP_Term $term ): string => 'links' === $tax_mode ? self::link( $term->name, get_term_link( $term ) ) : Meta::text( $term->name ), $terms );
				$info .= "**{$taxonomy->labels->name}:** " . implode( ', ', $names ) . "  \n";
			}
		}
		return "### {$link}\n\n" . ( '' === $text ? '' : "{$text}\n\n" ) . ( '' === $info ? '' : "{$info}\n" );
	}

	private static function link( string $text, mixed $url ): string {
		$text = Meta::text( $text );
		return is_string( $url ) && '' !== $url ? "[{$text}](" . Meta::url( $url ) . ')' : $text;
	}
}
