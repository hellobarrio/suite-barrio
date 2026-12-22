<?php

namespace BarrioSuite\Seo;

use BarrioSuite\I18n;

/**
 * La sitemap è quella del core (wp-sitemap.xml, con lastmod): qui solo cosa contiene. In sitemap c'è ciò
 * che è indicizzabile, senza un interruttore a parte; niente priority né changefreq, che Google ignora.
 */
final class Sitemaps {

	public static function hook(): void {
		add_filter( 'wp_sitemaps_posts_query_args', [ self::class, 'posts' ], 10, 2 );
		add_filter( 'wp_sitemaps_taxonomies_query_args', [ self::class, 'terms' ], 10, 2 );
	}

	/**
	 * @param mixed $args array<string, mixed>
	 * @return mixed array<string, mixed>
	 */
	public static function posts( mixed $args, string $post_type ): mixed {
		return is_array( $args ) ? Meta::indexable( 'post_types', $post_type, $args ) : $args;
	}

	/**
	 * @param mixed $args array<string, mixed>
	 * @return mixed array<string, mixed>
	 */
	public static function terms( mixed $args, string $taxonomy ): mixed {
		return is_array( $args ) ? Meta::indexable( 'taxonomies', $taxonomy, $args ) : $args;
	}

	// Gli autori solo con i loro archivi indicizzati.
	public static function provider( mixed $provider, string $name ): mixed {
		return 'users' === $name && ! Meta::robots( 'archives', 'author' )['index'] ? false : $provider;
	}

	/**
	 * Tutti gli URL della sitemap, dai provider del core con i filtri del modulo: sono quelli che legge Google.
	 * Li usano i conteggi di SEO → Impostazioni e hbSitemap dell'estensione WPGraphQL. Se il sito chiede ai
	 * motori di non indicizzarlo il core non registra i provider: si registrano per questa richiesta, per
	 * mostrare cosa conterrà (e per i frontend headless, il cui WordPress spesso non va indicizzato). Con più
	 * lingue una alla volta: il plugin multilingua filtra le query, e WPML dà a ogni lingua la sua sitemap
	 * (/en/wp-sitemap.xml).
	 * ponytail: legge tutti gli URL, una query per pagina della sitemap (2000 URL); su siti enormi i conteggi
	 * si fanno con le query dei provider.
	 *
	 * @param callable(string, string, array<int, array<string, mixed>>): void $callback Il provider (posts,
	 *        taxonomies, users), il sottotipo ('' per gli autori) e una pagina di URL: anche vuota, se il
	 *        sottotipo non ne ha.
	 */
	public static function each( callable $callback ): void {
		$server = wp_sitemaps_get_server();
		if ( ! $server->registry->get_providers() ) {
			$server->register_sitemaps();
		}
		// Con un altro plugin SEO (Module::outputs()) i filtri si aggiungono solo per questo giro.
		$hooked = has_filter( 'wp_sitemaps_posts_query_args', [ self::class, 'posts' ] );
		self::hook();
		$providers = array_filter( $server->registry->get_providers(), static fn( mixed $provider, string $name ): bool => (bool) self::provider( $provider, $name ), ARRAY_FILTER_USE_BOTH );
		foreach ( I18n::languages() as $lang ) {
			I18n::in(
				$lang,
				static function () use ( $providers, $callback ): void {
					foreach ( $providers as $name => $provider ) {
						foreach ( array_keys( $provider->get_object_subtypes() ?: [ '' => null ] ) as $subtype ) {
							$pages = $provider->get_max_num_pages( (string) $subtype );
							foreach ( $pages ? range( 1, $pages ) : [ 0 ] as $page ) {
								$callback( $name, (string) $subtype, $page ? $provider->get_url_list( $page, (string) $subtype ) : [] );
							}
						}
					}
				}
			);
		}
		if ( false === $hooked ) {
			remove_filter( 'wp_sitemaps_posts_query_args', [ self::class, 'posts' ] );
			remove_filter( 'wp_sitemaps_taxonomies_query_args', [ self::class, 'terms' ] );
		}
	}
}
