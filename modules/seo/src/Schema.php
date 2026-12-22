<?php

namespace BarrioSuite\Seo;

use BarrioSuite\Company\Module as Company;
use BarrioSuite\Content;
use BarrioSuite\Hours\Module as Hours;
use BarrioSuite\I18n;
use BarrioSuite\Modules;
use WP_Post;
use WP_Term;

/**
 * Il grafo JSON-LD di una pagina indicizzabile: l'organizzazione (le impostazioni SEO), il sito, la pagina
 * e il suo breadcrumb. Le pagine con un post type in _barrio_seo_collection sono CollectionPage con
 * l'ItemList di quel tipo; gli archivi sono CollectionPage.
 *
 * @phpstan-import-type Resolved from Meta
 */
final class Schema {

	/**
	 * @param Resolved|null        $meta    Null per il solo sito: l'organizzazione e WebSite, senza la pagina.
	 * @param WP_Post|WP_Term|null $queried Il contenuto o il termine della pagina; null per gli altri archivi.
	 * @return array<string, mixed>
	 */
	public static function graph( ?array $meta, WP_Post|WP_Term|null $queried = null ): array {
		$home  = Meta::url( home_url( '/' ) );
		$lang  = str_replace( '_', '-', I18n::locale( I18n::current() ) );
		$graph = [
			self::organization( Settings::get()['organization'], $home, Settings::text( 'organization_description', I18n::current() ) ),
			self::clean(
				[
					'@type'       => 'WebSite',
					'@id'         => "{$home}#website",
					'url'         => $home,
					'name'        => Meta::text( get_bloginfo( 'name' ) ),
					'description' => Meta::default_description(),
					'inLanguage'  => $lang,
					'publisher'   => [ '@id' => "{$home}#organization" ],
				]
			),
		];
		if ( null !== $meta ) {
			// La pagina degli articoli è il loro archivio, come per Meta: le date della pagina non dicono niente.
			$posts  = $queried instanceof WP_Post && 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_for_posts' ) === $queried->ID;
			$crumbs = self::breadcrumb( $meta, $queried, $home );
			$page   = [
				'@type'              => $queried instanceof WP_Post && ! $posts ? 'WebPage' : 'CollectionPage',
				'@id'                => "{$meta['canonical']}#webpage",
				'url'                => $meta['canonical'],
				'name'               => $meta['title'],
				'description'        => $meta['description'],
				'inLanguage'         => $lang,
				'isPartOf'           => [ '@id' => "{$home}#website" ],
				'primaryImageOfPage' => self::image( $meta['image'] ),
				'breadcrumb'         => $crumbs ? [ '@id' => $crumbs['@id'] ] : null,
			];
			if ( $queried instanceof WP_Post ) {
				if ( ! $posts ) {
					$page['datePublished'] = get_post_time( DATE_W3C, true, $queried );
					$page['dateModified']  = get_post_modified_time( DATE_W3C, true, $queried );
				}
				$list = self::item_list( (string) get_post_meta( $queried->ID, '_barrio_seo_collection', true ) );
				if ( $list ) {
					$page['@type']      = 'CollectionPage';
					$page['mainEntity'] = $list;
				}
			}
			$graph[] = self::clean( $page );
			$graph[] = $crumbs;
		}

		return [
			'@context' => 'https://schema.org',
			'@graph'   => array_values( array_filter( $graph ) ),
		];
	}

	/**
	 * L'organizzazione delle impostazioni SEO con l'anagrafica di Dati aziendali, che si legge anche con quel modulo
	 * spento: si scrive solo lì.
	 *
	 * @param array<string, mixed> $o L'organizzazione delle impostazioni SEO.
	 * @return array<string, mixed>
	 */
	public static function organization( array $o, string $home, string $description ): array {
		$company = Company::settings();
		// La sede legale, se è un indirizzo: il solo paese no.
		$place   = Company::data()['address'];
		$address = $place ? self::clean(
			[
				'@type'           => 'PostalAddress',
				'streetAddress'   => $place['street'],
				'postalCode'      => $place['postal_code'],
				'addressLocality' => $place['locality'],
				'addressRegion'   => $place['region'],
				'addressCountry'  => $place['country'],
			]
		) : null;
		$offers  = array_map(
			static fn( array $item ): array => self::clean(
				[
					'@type'         => 'Offer',
					'itemOffered'   => self::clean(
						[
							'@type'       => $item['type'],
							'name'        => $item['name'],
							'description' => $item['description'],
							'category'    => $item['category'],
							'url'         => $item['url'],
							'image'       => $item['image'] ? wp_get_attachment_image_url( $item['image'], 'full' ) : null,
						]
					),
					'url'           => $item['url'],
					'price'         => $item['price'],
					'priceCurrency' => null === $item['price'] ? null : $o['offers']['currency'],
					'availability'  => $item['availability'] ? "https://schema.org/{$item['availability']}" : null,
				]
			),
			$o['offers']['items']
		);
		$geo     = $o['geo'];
		// Google chiede l'indirizzo a un'attività locale.
		$type = $address ? $o['type'] : 'Organization';

		return self::clean(
			[
				'@type'           => $type,
				'@id'             => "{$home}#organization",
				'name'            => $company['name'] ?: Meta::text( get_bloginfo( 'name' ) ),
				'legalName'       => $company['legal_name'],
				'url'             => $home,
				'description'     => $description,
				'logo'            => self::image( $o['logo'] ),
				'image'           => self::image( $o['image'] ),
				'telephone'       => $company['phone'],
				'email'           => $company['email'],
				'vatID'           => $company['vat_id'],
				'taxID'           => $company['tax_code'],
				'address'         => $address,
				// Come gli orari: una proprietà dei luoghi, cioè delle attività locali.
				'geo'             => 'Organization' === $type || null === $geo['latitude'] || null === $geo['longitude'] ? null : [
					'@type'     => 'GeoCoordinates',
					'latitude'  => $geo['latitude'],
					'longitude' => $geo['longitude'],
				],
				'areaServed'      => array_map(
					static fn( array $area ): array => [
						'@type' => $area['type'],
						'name'  => $area['name'],
					],
					$o['area_served']
				),
				'knowsAbout'      => $o['knows_about'],
				'sameAs'          => $company['profiles'],
				'hasOfferCatalog' => $offers ? self::clean(
					[
						'@type'           => 'OfferCatalog',
						'name'            => $o['offers']['name'],
						'itemListElement' => $offers,
					]
				) : null,
			] + [
				// Gli orari del modulo Orari, se acceso: una proprietà delle attività locali, non di Organization.
				'openingHoursSpecification' => 'Organization' !== $type && Modules::is_enabled( 'hours' ) ? Hours::specification() : null,
			]
		);
	}

	/**
	 * Home, antenati (le pagine genitore, o i termini genitore), pagina. La home non ne ha.
	 *
	 * @param Resolved $meta
	 * @return array<string, mixed>|null
	 */
	private static function breadcrumb( array $meta, WP_Post|WP_Term|null $queried, string $home ): ?array {
		if ( $meta['canonical'] === $home ) {
			return null;
		}
		$crumbs = [ [ Meta::text( get_bloginfo( 'name' ) ), $home ] ];
		if ( $queried instanceof WP_Post ) {
			foreach ( array_reverse( get_post_ancestors( $queried ) ) as $id ) {
				$crumbs[] = [ Meta::text( get_the_title( $id ) ), Meta::url( (string) get_permalink( $id ) ) ];
			}
		} elseif ( $queried instanceof WP_Term ) {
			foreach ( array_reverse( get_ancestors( $queried->term_id, $queried->taxonomy, 'taxonomy' ) ) as $id ) {
				$term     = get_term( $id, $queried->taxonomy );
				$link     = get_term_link( $id, $queried->taxonomy );
				$crumbs[] = [ $term instanceof WP_Term ? Meta::text( $term->name ) : '', is_string( $link ) ? Meta::url( $link ) : '' ];
			}
		}
		$name = match ( true ) {
			$queried instanceof WP_Post => Meta::text( $queried->post_title ),
			$queried instanceof WP_Term => Meta::text( $queried->name ),
			default                     => $meta['title'],
		};
		$crumbs[] = [ $name, $meta['canonical'] ];

		return [
			'@type'           => 'BreadcrumbList',
			'@id'             => "{$meta['canonical']}#breadcrumb",
			'itemListElement' => array_map(
				static fn( array $crumb, int $i ): array => [
					'@type'    => 'ListItem',
					'position' => $i + 1,
					'name'     => $crumb[0] ?: $crumb[1],
					'item'     => $crumb[1],
				],
				$crumbs,
				array_keys( $crumbs )
			),
		];
	}

	/**
	 * I contenuti indicizzabili di un post type nella lingua della pagina, per una CollectionPage. Al più per un'ora
	 * dalla cache (Llms::flush()): la pagina è di tutti, quindi come li vede chi non ha un account.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function item_list( string $post_type ): ?array {
		if ( ! isset( Module::post_types()[ $post_type ] ) ) {
			return null;
		}
		$key   = implode( ' ', [ Meta::url( home_url( '/' ) ), I18n::current(), $post_type ] );
		$lists = get_transient( 'barrio_seo_lists' );
		$lists = is_array( $lists ) ? $lists : [];
		if ( ! array_key_exists( $key, $lists ) ) {
			$lists[ $key ] = Content::as_visitor( static fn(): ?array => self::items( $post_type ) );
			set_transient( 'barrio_seo_lists', $lists, HOUR_IN_SECONDS );
		}
		return $lists[ $key ];
	}

	/**
	 * ponytail: al più 200 voci; oltre, un ItemList a pagine.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function items( string $post_type ): ?array {
		/** @var list<WP_Post> $posts */
		$posts = get_posts(
			[
				'post_type'        => $post_type,
				'numberposts'      => 200, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_numberposts -- il limite dell'ItemList.
				// Con i filtri, perché il plugin multilingua tenga la lingua della pagina.
				'suppress_filters' => false,
				'orderby'          => [
					'menu_order' => 'ASC',
					'date'       => 'DESC',
				],
			] + Meta::indexable( 'post_types', $post_type )
		);
		return $posts ? [
			'@type'           => 'ItemList',
			'numberOfItems'   => count( $posts ),
			'itemListElement' => array_map(
				static fn( WP_Post $post, int $i ): array => [
					'@type'    => 'ListItem',
					'position' => $i + 1,
					'name'     => Meta::post_title( $post ),
					'url'      => Meta::url( (string) get_permalink( $post ) ),
				],
				$posts,
				array_keys( $posts )
			),
		] : null;
	}

	/** @return array<string, mixed>|null Le immagini restano su WordPress, anche nei siti headless. */
	private static function image( int $id ): ?array {
		$image = $id ? wp_get_attachment_image_src( $id, 'full' ) : false;
		return $image ? [
			'@type'  => 'ImageObject',
			'url'    => $image[0],
			'width'  => $image[1],
			'height' => $image[2],
		] : null;
	}

	/**
	 * Senza le proprietà vuote; 0 resta (un prezzo, una coordinata).
	 *
	 * @param array<string, mixed> $node
	 * @return array<string, mixed>
	 */
	private static function clean( array $node ): array {
		return array_filter( $node, static fn( mixed $value ): bool => null !== $value && '' !== $value && [] !== $value && false !== $value );
	}
}
