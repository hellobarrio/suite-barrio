<?php

namespace BarrioSuite\Agents;

use WP_Error;
use WP_REST_Request;
use WP_Theme_JSON_Resolver;

/**
 * Aspetto del tema attivo dagli Agenti AI (edit_theme_options): i template, le parti, gli stili globali e la
 * navigazione dell'Editor del sito con le rotte del core, o il CSS aggiuntivo di un tema classico.
 *
 * @phpstan-import-type Row from Abilities
 */
final class Theme {

	// La rotta dei file del tema, che il registro riconosce anche dove il gruppo Codice del tema non c'è.
	public const FILES = '/barrio/v1/theme/files';

	// L'id di un template nella rotta del core: tema//slug.
	private const ID = '(?P<id>([^\/:<>\*\?"\|]+(?:\/[^\/:<>\*\?"\|]+)?)[\/\w%-]+)';

	/** @return array<lowercase-string, Row> Aspetto, per quel che il tema attivo permette. */
	public static function rows(): array {
		$block = wp_is_block_theme();
		$view  = [ 'context' => 'edit' ];
		$write = [
			'destructive' => true,
			'live'        => true,
			'object'      => ObjectType::Post,
		];
		$rows  = $block ? [
			'appearance-list-templates'    => [
				'label'       => __( 'List templates', 'barrio-suite' ),
				'description' => __( 'Lists the templates of the active theme, the layouts of the Site Editor for each kind of page (home, single post, page, archive, 404…), with id (theme//slug), title and source: theme for the file of the theme as it is, custom for one changed or created in the Site Editor (has_theme_file says whether the theme has a file for it).', 'barrio-suite' ),
				'route'       => '/wp/v2/templates',
				'args'        => [],
				'query'       => $view + [ '_fields' => 'id,slug,title,description,source,has_theme_file,modified' ],
			],
			'appearance-get-template'      => [
				'label'       => __( 'Get a template', 'barrio-suite' ),
				'description' => __( 'Returns one template, by its id (theme//slug), with its block markup (content.raw).', 'barrio-suite' ),
				'route'       => '/wp/v2/templates/' . self::ID,
				'args'        => [],
				'query'       => $view,
				'object'      => ObjectType::Post,
			],
			'appearance-update-template'   => [
				'label'       => __( 'Update a template', 'barrio-suite' ),
				'description' => __( 'Changes the block markup (content), the title or the description of one template: the site shows it at once. For a small change give replace instead of content. Template parts go in with the template-part block, by slug.', 'barrio-suite' ),
				'route'       => '/wp/v2/templates/' . self::ID,
				'method'      => 'POST',
				'args'        => [ 'title', 'description', 'content' ],
				'schema'      => [ Abilities::class, 'replace_arg' ],
				'undo'        => 'template',
			] + $write,
			'appearance-create-template'   => [
				'label'       => __( 'Create a template', 'barrio-suite' ),
				'description' => __( 'Creates a template in the Site Editor, with its block markup (content). slug says which pages it is for, as in the template hierarchy of WordPress, like page-contacts, single-product or category-news: the site uses it for them at once.', 'barrio-suite' ),
				'route'       => '/wp/v2/templates',
				'method'      => 'POST',
				'args'        => [ 'slug', 'title', 'description', 'content' ],
				'undo'        => 'template',
				'live'        => true,
				'idempotent'  => false,
				'object'      => ObjectType::Post,
			],
			'appearance-list-parts'        => [
				'label'       => __( 'List template parts', 'barrio-suite' ),
				'description' => __( 'Lists the template parts of the active theme, such as the header and the footer, with id (theme//slug), title, area and source, as in List templates.', 'barrio-suite' ),
				'route'       => '/wp/v2/template-parts',
				'args'        => [],
				'query'       => $view + [ '_fields' => 'id,slug,title,description,area,source,has_theme_file,modified' ],
			],
			'appearance-get-part'          => [
				'label'       => __( 'Get a template part', 'barrio-suite' ),
				'description' => __( 'Returns one template part, by its id (theme//slug), with its block markup (content.raw).', 'barrio-suite' ),
				'route'       => '/wp/v2/template-parts/' . self::ID,
				'args'        => [],
				'query'       => $view,
				'object'      => ObjectType::Post,
			],
			'appearance-update-part'       => [
				'label'       => __( 'Update a template part', 'barrio-suite' ),
				'description' => __( 'Changes the block markup (content), the title or the description of one template part, such as the header: every page that shows it changes at once. For a small change give replace instead of content.', 'barrio-suite' ),
				'route'       => '/wp/v2/template-parts/' . self::ID,
				'method'      => 'POST',
				'args'        => [ 'title', 'description', 'content' ],
				'schema'      => [ Abilities::class, 'replace_arg' ],
				'undo'        => 'template',
			] + $write,
			'appearance-create-part'       => [
				'label'       => __( 'Create a template part', 'barrio-suite' ),
				'description' => __( 'Creates a template part in the Site Editor, with its block markup (content) and its area (header, footer or uncategorized). It shows where a template puts it.', 'barrio-suite' ),
				'route'       => '/wp/v2/template-parts',
				'method'      => 'POST',
				'args'        => [ 'slug', 'title', 'description', 'content', 'area' ],
				'undo'        => 'template',
				'live'        => true,
				'idempotent'  => false,
				'object'      => ObjectType::Post,
			],
			'appearance-get-styles'        => [
				'label'       => __( 'Get the styles', 'barrio-suite' ),
				'description' => __( 'Returns the global styles of the active theme: theme, those of its theme.json (the presets of colors, fonts and sizes in settings, the styles of the site, of the elements and of the blocks in styles), and saved, those saved in the Site Editor on top of them, which win; styles.css of saved is the additional CSS. id is the one to write them with.', 'barrio-suite' ),
				'execute'     => [ self::class, 'styles' ],
			],
			'appearance-update-styles'     => [
				'label'       => __( 'Update the styles', 'barrio-suite' ),
				'description' => __( 'Writes the saved global styles of the active theme (id from Get the styles): settings and styles each go whole, so start from the saved ones and add or change only what is asked. Refer to the presets of the theme by slug, like var:preset|color|accent-1. The whole site changes at once.', 'barrio-suite' ),
				'route'       => '/wp/v2/global-styles/(?P<id>[\/\d+]+)',
				'method'      => 'PUT',
				'args'        => [ 'settings', 'styles' ],
			] + $write,
			'appearance-list-navigations'  => [
				'label'       => __( 'List navigations', 'barrio-suite' ),
				'description' => __( 'Lists the navigations of the Site Editor, the menus of a block theme: the navigation block of a template part shows one by its id (ref).', 'barrio-suite' ),
				'route'       => '/wp/v2/navigation',
				'args'        => [],
				'query'       => $view + [ '_fields' => 'id,title,status,modified' ],
			],
			'appearance-get-navigation'    => [
				'label'       => __( 'Get a navigation', 'barrio-suite' ),
				'description' => __( 'Returns one navigation of the Site Editor with its links as block markup (content.raw).', 'barrio-suite' ),
				'route'       => '/wp/v2/navigation/(?P<id>[\d]+)',
				'args'        => [],
				'query'       => $view,
				'object'      => ObjectType::Post,
			],
			'appearance-update-navigation' => [
				'label'       => __( 'Update a navigation', 'barrio-suite' ),
				'description' => __( 'Changes the title or the links (content, block markup with navigation-link and navigation-submenu blocks) of one navigation of the Site Editor: the site shows it at once. For a small change give replace instead of content.', 'barrio-suite' ),
				'route'       => '/wp/v2/navigation/(?P<id>[\d]+)',
				'method'      => 'POST',
				'args'        => [ 'title', 'content' ],
				'schema'      => [ Abilities::class, 'replace_arg' ],
			] + $write,
		] : [
			'appearance-get-css'    => [
				'label'       => __( 'Get the additional CSS', 'barrio-suite' ),
				'description' => __( 'Returns the additional CSS of the theme, the one of Customize → Additional CSS.', 'barrio-suite' ),
				'route'       => '/barrio/v1/theme/css',
			],
			'appearance-update-css' => [
				'label'       => __( 'Update the additional CSS', 'barrio-suite' ),
				'description' => __( 'Writes the additional CSS of the theme, whole: start from the one there is. The site shows it at once.', 'barrio-suite' ),
				'route'       => '/barrio/v1/theme/css',
				'method'      => 'PUT',
				'destructive' => true,
				'live'        => true,
			],
		];
		return array_map(
			static fn( array $row ): array => $row + [
				'group' => 'appearance',
				'cap'   => 'edit_theme_options',
			],
			$rows
		);
	}

	public static function register(): void {
		register_rest_route(
			'barrio/v1',
			'/theme/css',
			[
				[
					'methods'             => 'GET',
					'callback'            => static fn(): array => [ 'css' => wp_get_custom_css() ],
					'permission_callback' => static fn(): bool => current_user_can( 'edit_css' ),
				],
				[
					'methods'             => 'PUT',
					'callback'            => [ self::class, 'save_css' ],
					'permission_callback' => static fn(): bool => current_user_can( 'edit_css' ),
					'args'                => [
						'css' => [
							'type'        => 'string',
							'required'    => true,
							'description' => __( 'The whole additional CSS.', 'barrio-suite' ),
						],
					],
				],
			]
		);
	}

	/**
	 * Gli stili globali del tema attivo: quelli del suo theme.json e quelli salvati, con l'id per scriverli.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function styles(): array|WP_Error {
		$id    = WP_Theme_JSON_Resolver::get_user_global_styles_post_id();
		$parts = [
			'theme' => Abilities::current( '/wp/v2/global-styles/themes/' . get_stylesheet() ),
			'saved' => Abilities::current( "/wp/v2/global-styles/{$id}" ),
		];
		$data  = [ 'id' => $id ];
		foreach ( $parts as $key => $part ) {
			if ( is_wp_error( $part ) ) {
				return $part;
			}
			$data[ $key ] = array_intersect_key( (array) $part, array_flip( [ 'settings', 'styles' ] ) );
		}
		return $data;
	}

	/** @return array{css: string}|WP_Error */
	public static function save_css( WP_REST_Request $request ): array|WP_Error {
		$css = (string) $request['css'];
		// Come la validazione del Customizer.
		if ( preg_match( '#</?\w+#', $css ) ) {
			return new WP_Error( 'barrio_theme_css', __( 'The CSS cannot contain HTML tags.', 'barrio-suite' ), [ 'status' => 400 ] );
		}
		$post = wp_update_custom_css_post( $css );
		return is_wp_error( $post ) ? $post : [ 'css' => $css ];
	}
}
