<?php
/**
 * Lab only: freshly written stand-ins for a site's own snippets and theme
 * code written for Polylang, for the parity lab (the `parity` shape of the
 * `polylang` seed). They call only Polylang's documented functions, so
 * they run on Polylang and, after the move, on SiteChorus's layer:
 *
 * - the shortcode `[polylang lang="xx"]…[/polylang]`, content shown when
 *   `pll_current_language()` matches, and a footer call to action built
 *   from it;
 * - a footer link to this page in the other language, named by that
 *   version's title, from `pll_get_post_translations()`;
 * - `[lc_get_posts]`, a listing shortcode that queries with
 *   `suppress_filters` false and `post_parent`, as a page builder's does;
 * - the German posts page, stored as `blog-2`, served and linked at
 *   `/de/blog/` as the theme does (rewrite rules, the page's link, no
 *   canonical redirect there, and a 301 from `/de/blog-2/`);
 * - a mega-menu marker on the two menu items the theme keys on.
 *
 * Once SiteChorus is active, the footer also prints SiteChorus's own
 * answers to the same two questions (the title-named switcher and a child
 * listing asked with the English services page), between the comments
 * `parity-helpers`; the parity recorder takes them out of what it compares.
 *
 * @package SiteChorus\Tools
 */

/**
 * The fixture IDs the seed stored.
 *
 * @return array{german_posts_page:int,mega_menu_items:list<int>,services_page:int}
 */
function sitechorus_lab_parity_ids(): array {
	$stored = get_option( 'sitechorus_lab_parity_snippets', array() );
	$stored = is_array( $stored ) ? $stored : array();

	return array(
		'german_posts_page' => (int) ( $stored['german_posts_page'] ?? 0 ),
		'mega_menu_items'   => array_map( 'intval', (array) ( $stored['mega_menu_items'] ?? array() ) ),
		'services_page'     => (int) ( $stored['services_page'] ?? 0 ),
	);
}

add_shortcode(
	'polylang',
	static function ( $attributes, $content = '' ): string {
		$attributes = shortcode_atts( array( 'lang' => '' ), is_array( $attributes ) ? $attributes : array() );
		$current    = function_exists( 'pll_current_language' ) ? pll_current_language() : '';

		return is_string( $current ) && $current === $attributes['lang'] ? do_shortcode( (string) $content ) : '';
	}
);

add_shortcode(
	'lc_get_posts',
	static function ( $attributes ): string {
		$attributes = shortcode_atts(
			array(
				'post_type'        => 'post',
				'post_parent'      => '',
				'posts_per_page'   => '20',
				'suppress_filters' => '1',
			),
			is_array( $attributes ) ? $attributes : array()
		);
		$query      = array(
			'post_type'        => $attributes['post_type'],
			'numberposts'      => max( 1, (int) $attributes['posts_per_page'] ),
			'orderby'          => 'menu_order title',
			'order'            => 'ASC',
			'suppress_filters' => ! in_array( $attributes['suppress_filters'], array( '0', 'false' ), true ),
		);

		if ( '' !== $attributes['post_parent'] ) {
			$query['post_parent'] = (int) $attributes['post_parent'];
		}

		$html = '<ul class="parity-lc-posts">';

		foreach ( get_posts( $query ) as $post ) {
			$html .= '<li><a href="' . esc_url( (string) get_permalink( $post ) ) . '">' . esc_html( get_the_title( $post ) ) . '</a></li>';
		}

		return $html . '</ul>';
	}
);

// The German posts page at /de/blog/, as the theme serves it.
add_action(
	'init',
	static function (): void {
		$page = sitechorus_lab_parity_ids()['german_posts_page'];

		if ( $page > 0 ) {
			add_rewrite_rule( '^de/blog/?$', 'index.php?page_id=' . $page . '&lang=de', 'top' );
			add_rewrite_rule( '^de/blog/page/([0-9]+)/?$', 'index.php?page_id=' . $page . '&lang=de&paged=$matches[1]', 'top' );
		}
	}
);

add_filter(
	'page_link',
	static function ( $link, $post_id ) {
		$page = sitechorus_lab_parity_ids()['german_posts_page'];

		if ( $page > 0 && (int) $post_id === $page && is_string( $link ) ) {
			return (string) preg_replace( '#/de/blog-2/?$#', '/de/blog/', $link );
		}

		return $link;
	},
	20,
	2
);

// WordPress would send /de/blog/ to the page's stored address; the theme keeps it, and sends /de/blog-2/ there.
add_filter(
	'redirect_canonical',
	static function ( $redirect, $requested ) {
		return is_string( $requested ) && preg_match( '#/de/blog(?:/page/\d+)?/?$#', (string) wp_parse_url( $requested, PHP_URL_PATH ) ) ? false : $redirect;
	},
	10,
	2
);

add_action(
	'template_redirect',
	static function (): void {
		$path = (string) wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '', PHP_URL_PATH );

		if ( preg_match( '#^/de/blog-2/?$#', $path ) ) {
			wp_safe_redirect( home_url( '/de/blog/' ), 301 );
			exit;
		}
	},
	1
);

// The mega menu keys on two menu item IDs.
add_filter(
	'nav_menu_css_class',
	static function ( $classes, $item ) {
		if ( is_array( $classes ) && is_object( $item ) && in_array( (int) $item->ID, sitechorus_lab_parity_ids()['mega_menu_items'], true ) ) {
			$classes[] = 'parity-mega-menu';
		}

		return $classes;
	},
	10,
	2
);

// The footer: the call to action and the link to the other language's version.
add_action(
	'wp_footer',
	static function (): void {
		echo '<div class="parity-cta">' . wp_kses_post( do_shortcode( '[polylang lang="en"]Have a small site in mind? Write to the studio.[/polylang][polylang lang="de"]Eine kleine Website im Sinn? Schreiben Sie dem Studio.[/polylang]' ) ) . '</div>';

		$object  = get_queried_object();
		$current = function_exists( 'pll_current_language' ) ? pll_current_language() : '';

		if ( $object instanceof WP_Post && function_exists( 'pll_get_post_translations' ) ) {
			foreach ( pll_get_post_translations( $object->ID ) as $language => $post_id ) {
				if ( $language !== $current && 'publish' === get_post_status( $post_id ) ) {
					echo '<p class="parity-other-version"><a href="' . esc_url( (string) get_permalink( $post_id ) ) . '" hreflang="' . esc_attr( $language ) . '">' . esc_html( get_the_title( $post_id ) ) . '</a></p>';
				}
			}
		}

		if ( function_exists( 'sitechorus_switcher' ) ) {
			$services = sitechorus_lab_parity_ids()['services_page'];

			echo '<!--parity-helpers--><div id="parity-sitechorus-helpers">';
			echo sitechorus_switcher( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SiteChorus escapes its markup.
				array(
					'names'   => 'title',
					'current' => 'hide',
					'missing' => 'hide',
				)
			);
			echo do_shortcode( '[lc_get_posts post_type="page" post_parent="' . $services . '" suppress_filters="0"]' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The shortcode escapes its markup.
			echo '</div><!--/parity-helpers-->';
		}
	},
	5
);
