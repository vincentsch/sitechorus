<?php
/**
 * Plugin Name: SiteChorus lab market module
 * Description: The market lab's demo module, written as a site's own code would use SiteChorus's market functions: offers per market on the buying guides (`[kaffee_angebote]`) with prices in the market's format, cached per language, a shipping note for German only (`[kaffee_versand]`), German (Austria) for the posts a publishing tool writes through core REST, price comparison pages served from a rewrite rule of their own, the kinds of mills as a product taxonomy, and a footer line with the market's imprint and hotline. Fictional shops only.
 *
 * The module answers SiteChorus's market hooks per language:
 *
 * - `sitechorus_market_entity` with the shops of a language (`shops`);
 * - `sitechorus_market_link` with the language's `partner_tag` on offer links;
 * - `sitechorus_legal_page` with the imprint of a language, from the option
 *   the market seed writes (`SITECHORUS_LAB_MARKET_LEGAL_PAGES`);
 * - `sitechorus_market_module` with a shipping note (`versandhinweis`) for
 *   German only, which German (Austria) takes along its chain;
 * - `sitechorus_rest_edition` with German (Austria) for core REST writes
 *   made with the application password named "Redaktion Österreich"
 *   (`SITECHORUS_LAB_MARKET_PUBLISHING_TOOL`), as a site tells its
 *   publishing tools apart. The market seed's publishing user
 *   (`redaktion`, an author) has no such password until the crawl makes
 *   one.
 *
 * The offers print each shop's price with `sitechorus_format_price()` and
 * the beans ground in the test with `sitechorus_format_number()`, so each
 * market shows its own currency and number format.
 *
 * Its price comparison pages (`/preisvergleich/<slug>/`) are no posts: a
 * rewrite rule sets the module's own query variable and nothing else, so
 * WordPress takes them for its home page. Each market compares the mills
 * its shops sell, and the filter `sitechorus_own_routes` tells SiteChorus
 * which languages have which page.
 *
 * The offers are cached in a transient whose key holds
 * `sitechorus_edition()`, as `docs/developer/markets.md` asks of fragment
 * caches: one post renders at the root and under `/at/` with different
 * offers.
 *
 * @package SiteChorus\Tools
 */

if ( ! defined( 'SITECHORUS_LAB_MARKET_LEGAL_PAGES' ) ) {
	/**
	 * The option with the imprint's page ID per language, written by the market seed.
	 */
	define( 'SITECHORUS_LAB_MARKET_LEGAL_PAGES', 'sitechorus_lab_market_legal_pages' );
}

if ( ! defined( 'SITECHORUS_LAB_MARKET_BEANS' ) ) {
	/**
	 * Kilograms of beans ground in the test, printed in each market's number format.
	 */
	define( 'SITECHORUS_LAB_MARKET_BEANS', 1234.5 );
}

if ( ! defined( 'SITECHORUS_LAB_MARKET_SHIPPING' ) ) {
	/**
	 * The demo module's shipping note, the one module it answers, for German only.
	 */
	define( 'SITECHORUS_LAB_MARKET_SHIPPING', '<p class="kaffee-versand" data-modul="de">Versand aus Deutschland: 2 bis 4 Werktage.</p>' );
}

if ( ! defined( 'SITECHORUS_LAB_MARKET_PUBLISHING_TOOL' ) ) {
	/**
	 * The name of the application password the lab's publishing tool writes
	 * with: what it creates through core REST without a prefix is German
	 * (Austria)'s.
	 */
	define( 'SITECHORUS_LAB_MARKET_PUBLISHING_TOOL', 'Redaktion Österreich' );
}

if ( ! function_exists( 'sitechorus_lab_market_shops' ) ) {
	/**
	 * The fictional shops of a language: name, address and price of each.
	 *
	 * @param string $edition Language ID.
	 * @return list<array{name:string,url:string,price:float|int}>|null Null for a language without shops of its own.
	 */
	function sitechorus_lab_market_shops( string $edition ): ?array {
		$shops = array(
			'de'    => array(
				array(
					'name'  => 'Bohnenkontor Versand',
					'url'   => 'https://bohnenkontor.example/kaffeemuehlen',
					'price' => 1299,
				),
				array(
					'name'  => 'Mühlenhaus Nord',
					'url'   => 'https://muehlenhaus-nord.example/angebote',
					'price' => 249.9,
				),
			),
			'de-at' => array(
				array(
					'name'  => 'Wiener Mahlstube',
					'url'   => 'https://wiener-mahlstube.example/kaffeemuehlen',
					'price' => 1349,
				),
				array(
					'name'  => 'Alpenröster Versand',
					'url'   => 'https://alpenroester.example/angebote',
					'price' => 259.9,
				),
			),
			'de-ch' => array(
				array(
					'name'  => 'Zürcher Bohnenladen',
					'url'   => 'https://zuercher-bohnenladen.example/muehlen',
					'price' => 1399,
				),
			),
		);

		return $shops[ $edition ] ?? null;
	}
}//end if

if ( ! function_exists( 'sitechorus_lab_market_entity' ) ) {
	/**
	 * Answer `sitechorus_market_entity` for `shops`.
	 *
	 * @param mixed  $entity  Null, or an earlier answer.
	 * @param string $key     What is asked for.
	 * @param string $edition Language ID asked about.
	 * @return mixed
	 */
	function sitechorus_lab_market_entity( $entity, $key, $edition ) {
		if ( null !== $entity || 'shops' !== $key ) {
			return $entity;
		}

		return sitechorus_lab_market_shops( (string) $edition );
	}
}

if ( ! function_exists( 'sitechorus_lab_market_link' ) ) {
	/**
	 * Answer `sitechorus_market_link` for offer links: the language's
	 * `partner_tag` as the `partner` argument.
	 *
	 * @param mixed  $url       Address.
	 * @param string $placement Where the link sits.
	 * @param string $edition   Language ID asked about.
	 * @return mixed
	 */
	function sitechorus_lab_market_link( $url, $placement, $edition ) {
		if ( 'offers' !== $placement || ! is_string( $url ) || ! function_exists( 'sitechorus_market_value' ) ) {
			return $url;
		}

		$tag = sitechorus_market_value( 'partner_tag', null, (string) $edition );

		return is_string( $tag ) && '' !== $tag ? add_query_arg( 'partner', rawurlencode( $tag ), $url ) : $url;
	}
}

if ( ! function_exists( 'sitechorus_lab_market_legal_page' ) ) {
	/**
	 * Answer `sitechorus_legal_page` for the imprint of a language.
	 *
	 * @param mixed  $page    Null, or an earlier answer.
	 * @param string $role    The page's role.
	 * @param string $edition Language ID asked about.
	 * @return mixed
	 */
	function sitechorus_lab_market_legal_page( $page, $role, $edition ) {
		if ( null !== $page || 'imprint' !== $role ) {
			return $page;
		}

		$pages = get_option( SITECHORUS_LAB_MARKET_LEGAL_PAGES, array() );

		return is_array( $pages ) && isset( $pages[ $edition ] ) ? (int) $pages[ $edition ] : null;
	}
}

if ( ! function_exists( 'sitechorus_lab_market_offers' ) ) {
	/**
	 * The shortcode `[kaffee_angebote]`: the shops of the page's market with
	 * partner links and prices in the market's currency and format, and the
	 * beans ground in the test in its number format, cached per language.
	 *
	 * @return string
	 */
	function sitechorus_lab_market_offers(): string {
		if ( ! function_exists( 'sitechorus_edition' ) || ! function_exists( 'sitechorus_format_price' ) ) {
			return '';
		}

		// One cache entry per language: the same post shows other offers under /at/.
		$key    = 'sitechorus_lab_offers_' . sitechorus_edition();
		$cached = get_transient( $key );

		if ( is_string( $cached ) ) {
			return $cached;
		}

		$shops = sitechorus_market_entity( 'shops' );

		if ( ! is_array( $shops ) ) {
			return '';
		}

		$items = '';

		foreach ( $shops as $shop ) {
			$items .= sprintf(
				'<li><a href="%1$s" rel="sponsored nofollow">%2$s</a> <span class="kaffee-preis">%3$s</span></li>',
				esc_url( sitechorus_market_link( (string) $shop['url'], 'offers' ) ),
				esc_html( (string) $shop['name'] ),
				esc_html( sitechorus_format_price( $shop['price'] ) )
			);
		}

		$html = sprintf(
			'<div class="kaffee-angebote" data-market="%1$s"><p>%2$s</p><ul>%3$s</ul><p class="kaffee-test">Im Test gemahlen: <span class="kaffee-zahl">%4$s</span> kg Bohnen</p></div>',
			esc_attr( (string) sitechorus_market_value( 'country', '' ) ),
			esc_html( sprintf( 'Aktuelle Angebote, Preise in %s:', (string) sitechorus_market_value( 'currency', '' ) ) ),
			$items,
			esc_html( sitechorus_format_number( SITECHORUS_LAB_MARKET_BEANS, 1 ) )
		);

		set_transient( $key, $html, HOUR_IN_SECONDS );

		return $html;
	}
}//end if

if ( ! function_exists( 'sitechorus_lab_market_module' ) ) {
	/**
	 * Answer `sitechorus_market_module` for the shipping note, for German
	 * only: German (Austria) has none of its own and takes German's.
	 *
	 * @param mixed  $html    '', or an earlier answer.
	 * @param string $type    Module asked for.
	 * @param array  $args    Arguments.
	 * @param string $edition Language ID asked about.
	 * @return mixed
	 */
	function sitechorus_lab_market_module( $html, $type, $args, $edition ) {
		unset( $args );

		return '' === $html && 'versandhinweis' === $type && 'de' === $edition ? SITECHORUS_LAB_MARKET_SHIPPING : $html;
	}
}

if ( ! function_exists( 'sitechorus_lab_market_rest_edition' ) ) {
	/**
	 * `sitechorus_rest_edition`: posts and terms the publishing tool creates
	 * through core REST without a prefix are German (Austria)'s. The tool is
	 * known by the application password the request was made with; the lab
	 * tells it by the password's name, a site would rather keep the IDs.
	 *
	 * @param mixed           $edition Null, or an earlier answer.
	 * @param WP_REST_Request $request Request.
	 * @param WP_User         $user    User the request is made by.
	 * @return mixed
	 */
	function sitechorus_lab_market_rest_edition( $edition, $request, $user ) {
		unset( $request );

		$uuid     = rest_get_authenticated_app_password();
		$password = null === $edition && is_string( $uuid ) ? WP_Application_Passwords::get_user_application_password( $user->ID, $uuid ) : null;

		return is_array( $password ) && SITECHORUS_LAB_MARKET_PUBLISHING_TOOL === $password['name'] ? 'de-at' : $edition;
	}
}//end if

if ( ! function_exists( 'sitechorus_lab_market_shipping' ) ) {
	/**
	 * The shortcode `[kaffee_versand]`: the market's shipping note, the
	 * module's own HTML.
	 *
	 * @return string
	 */
	function sitechorus_lab_market_shipping(): string {
		return function_exists( 'sitechorus_market_module' ) ? sitechorus_market_module( 'versandhinweis' ) : '';
	}
}

if ( ! function_exists( 'sitechorus_lab_market_comparisons' ) ) {
	/**
	 * The price comparison pages of a language, or of every language: the
	 * mills its shops sell.
	 *
	 * @param string|null $edition Language ID, null for every page.
	 * @return array<string,array{title:string,editions:list<string>}> By slug.
	 */
	function sitechorus_lab_market_comparisons( ?string $edition = null ): array {
		$pages = array(
			'handmuehle-kegelmahlwerk' => array(
				'title'    => 'Handmühle mit Kegelmahlwerk',
				'editions' => array( 'de', 'de-at', 'de-ch' ),
			),
			'scheibenmuehle-64'        => array(
				'title'    => 'Elektrische Scheibenmühle 64 mm',
				'editions' => array( 'de', 'de-at' ),
			),
			'filtermuehle-timer'       => array(
				'title'    => 'Filtermühle mit Zeitschaltung',
				'editions' => array( 'de' ),
			),
		);

		return null === $edition ? $pages : array_filter( $pages, static fn ( array $page ): bool => in_array( $edition, $page['editions'], true ) );
	}
}//end if

if ( ! function_exists( 'sitechorus_lab_market_comparison_versions' ) ) {
	/**
	 * The addresses of price comparison pages in each language that has them.
	 *
	 * @param string[] $slugs Slugs.
	 * @phpstan-param list<string> $slugs
	 * @return array<string,array<string,string>> Slug => language ID => address.
	 */
	function sitechorus_lab_market_comparison_versions( array $slugs ): array {
		$pages    = sitechorus_lab_market_comparisons();
		$versions = array_fill_keys( $slugs, array() );

		foreach ( array_unique( array_merge( ...array_column( $pages, 'editions' ) ) ) as $edition ) {
			// False for a language the visitor may not see.
			if ( ! sitechorus_switch_edition( $edition ) ) {
				continue;
			}

			$base = home_url( '/preisvergleich/' );
			sitechorus_restore_edition();

			foreach ( $slugs as $slug ) {
				if ( in_array( $edition, $pages[ $slug ]['editions'] ?? array(), true ) ) {
					$versions[ $slug ][ $edition ] = $base . $slug . '/';
				}
			}
		}

		return $versions;
	}
}//end if

if ( ! function_exists( 'sitechorus_lab_market_routes' ) ) {
	/**
	 * Answer `sitechorus_own_routes`: the price comparison pages.
	 *
	 * @param array<string,array<string,callable>> $routes Kinds of routes.
	 * @return array<string,array<string,callable>>
	 */
	function sitechorus_lab_market_routes( array $routes ): array {
		$routes['price_comparison'] = array(
			'versions' => static function ( WP $wp ): ?array {
				$slug = (string) ( $wp->query_vars['kaffee_vergleich'] ?? '' );

				return '' === $slug ? null : sitechorus_lab_market_comparison_versions( array( $slug ) )[ $slug ];
			},
			'count'    => static fn ( string $edition ): int => count( sitechorus_lab_market_comparisons( $edition ) ),
			'entries'  => static function ( string $edition, int $offset, int $limit ): array {
				$slugs = array_slice( array_keys( sitechorus_lab_market_comparisons( $edition ) ), $offset, $limit );

				return array_map(
					static fn ( array $versions ): array => array(
						'url'      => $versions[ $edition ],
						'versions' => $versions,
					),
					array_values( sitechorus_lab_market_comparison_versions( $slugs ) )
				);
			},
		);

		return $routes;
	}
}//end if

if ( ! function_exists( 'sitechorus_lab_market_comparison_request' ) ) {
	/**
	 * Answer a 404 for a mill the shops of the request's market do not sell.
	 */
	function sitechorus_lab_market_comparison_request(): void {
		global $wp_query;

		$slug = (string) get_query_var( 'kaffee_vergleich' );

		if ( '' !== $slug && function_exists( 'sitechorus_edition' ) && ! isset( sitechorus_lab_market_comparisons( sitechorus_edition() )[ $slug ] ) ) {
			$wp_query->set_404();
			status_header( 404 );
			nocache_headers();
		}
	}
}

if ( ! function_exists( 'sitechorus_lab_market_comparison_page' ) ) {
	/**
	 * Print a price comparison page in place of the theme's template: the
	 * theme's header and footer, the mill's name and the market's offers.
	 *
	 * @param mixed $template The template WordPress chose.
	 * @return mixed
	 */
	function sitechorus_lab_market_comparison_page( $template ) {
		$page = is_404() ? null : sitechorus_lab_market_comparisons()[ (string) get_query_var( 'kaffee_vergleich' ) ] ?? null;

		if ( null === $page ) {
			return $template;
		}

		$main = sprintf( '<main id="preisvergleich"><h1>%1$s</h1>%2$s</main>', esc_html( 'Preisvergleich: ' . $page['title'] ), sitechorus_lab_market_offers() );

		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above, and the theme's own blocks.
		if ( ! wp_is_block_theme() ) {
			get_header();
			echo $main;
			get_footer();

			return '';
		}

		// The template parts come first, so the head has their blocks' styles.
		$header = do_blocks( '<!-- wp:template-part {"slug":"header","tagName":"header"} /-->' );
		$footer = do_blocks( '<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->' );

		printf( '<!DOCTYPE html><html %1$s><head><meta charset="%2$s" />', get_language_attributes(), esc_attr( get_bloginfo( 'charset' ) ) );
		wp_head();
		printf( '</head><body class="%s">', esc_attr( implode( ' ', get_body_class() ) ) );
		wp_body_open();
		echo '<div class="wp-site-blocks">' . $header . $main . $footer . '</div>';
		wp_footer();
		echo '</body></html>';
		// phpcs:enable

		return '';
	}
}//end if

if ( ! function_exists( 'sitechorus_lab_market_init' ) ) {
	/**
	 * Register the kinds of mills, a taxonomy of the lab's products, and the
	 * rewrite rule of the price comparison pages.
	 */
	function sitechorus_lab_market_init(): void {
		register_taxonomy(
			'mill_type',
			'product',
			array(
				'label'        => 'Mühlenarten',
				'public'       => true,
				'hierarchical' => true,
				'rewrite'      => array( 'slug' => 'muehlenart' ),
				'show_in_rest' => true,
			)
		);
		add_rewrite_rule( '^preisvergleich/([^/]+)/?$', 'index.php?kaffee_vergleich=$matches[1]', 'top' );
	}
}//end if

if ( ! function_exists( 'sitechorus_lab_market_footer' ) ) {
	/**
	 * A footer line on every page: the market's imprint and its hotline,
	 * which German (Austria) takes from German along its chain.
	 */
	function sitechorus_lab_market_footer(): void {
		if ( ! function_exists( 'sitechorus_legal_page' ) ) {
			return;
		}

		$imprint = sitechorus_legal_page( 'imprint' );
		$hotline = sitechorus_market_value( 'hotline' );

		printf( '<p class="kaffee-fusszeile" data-market="%s">', esc_attr( (string) sitechorus_market_value( 'country', '' ) ) );

		if ( null !== $imprint ) {
			printf( '<a class="kaffee-impressum" href="%1$s">%2$s</a>', esc_url( (string) get_permalink( $imprint ) ), esc_html( get_the_title( $imprint ) ) );
		}

		if ( is_string( $hotline ) && '' !== $hotline ) {
			printf( ' · <span class="kaffee-hotline">Hotline: %s</span>', esc_html( $hotline ) );
		}

		echo '</p>';
	}
}//end if

if ( ! function_exists( 'sitechorus_lab_register_market_module' ) ) {
	/**
	 * Hook the module in: the market hooks, the publishing tool's language,
	 * the price comparison pages, the footer line and the shortcodes. The
	 * bench calls it again for its market test.
	 */
	function sitechorus_lab_register_market_module(): void {
		add_filter( 'sitechorus_market_entity', 'sitechorus_lab_market_entity', 10, 3 );
		add_filter( 'sitechorus_market_link', 'sitechorus_lab_market_link', 10, 3 );
		add_filter( 'sitechorus_legal_page', 'sitechorus_lab_market_legal_page', 10, 3 );
		add_filter( 'sitechorus_market_module', 'sitechorus_lab_market_module', 10, 4 );
		add_filter( 'sitechorus_rest_edition', 'sitechorus_lab_market_rest_edition', 10, 3 );
		add_filter( 'sitechorus_own_routes', 'sitechorus_lab_market_routes' );
		add_filter( 'query_vars', static fn ( array $names ): array => array_merge( $names, array( 'kaffee_vergleich' ) ) );
		add_action( 'init', 'sitechorus_lab_market_init' );
		add_action( 'wp', 'sitechorus_lab_market_comparison_request' );
		add_filter( 'template_include', 'sitechorus_lab_market_comparison_page' );
		add_action( 'wp_footer', 'sitechorus_lab_market_footer' );
		add_shortcode( 'kaffee_angebote', 'sitechorus_lab_market_offers' );
		add_shortcode( 'kaffee_versand', 'sitechorus_lab_market_shipping' );
	}
}//end if

sitechorus_lab_register_market_module();
