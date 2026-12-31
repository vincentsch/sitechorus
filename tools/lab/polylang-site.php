<?php
/**
 * The small bilingual Polylang site, shared by the `polylang` lab seed and
 * the integration tests' fixture site. Built through Polylang's own public
 * functions while Polylang is active.
 *
 * @package SiteChorus\Tools
 */

/**
 * Builds a fictional garden blog the way a person would with Polylang:
 *
 * - English (`en`, the default language, without a prefix), German (`de`,
 *   at `/de/`) and French (`fr`), created in the order English, French,
 *   German but ordered English, German, French; French is marked inactive
 *   through Polylang's `pll_language_metas` filter, as Polylang Pro stores
 *   an inactive language;
 * - linked pages (About, Contact), posts (one with a German draft as its
 *   translation), categories and tags, the lab's `product` post type, and
 *   a German and French post pair without an English member;
 * - one post without any language (written before the languages existed);
 * - an image with a German translation of its texts (media support on);
 * - an English and a German menu at the theme location `primary`, each with
 *   a language switcher item;
 * - the site title, the tagline and two other texts translated into German.
 *
 * Polylang's settings: language in a directory, the default language
 * without a prefix, no `/language/` base, the browser redirect on and the
 * taxonomy synchronisation on, so the report has settings to name.
 *
 * The returned manifest names every object by a stable key.
 */
final class SiteChorusLabPolylangSite {

	/**
	 * The site title in English.
	 */
	public const SITE_TITLE = 'Garden Notes';

	/**
	 * The tagline in English.
	 */
	public const TAGLINE = 'A small garden blog';

	/**
	 * Texts translated into German besides the site title and tagline.
	 */
	public const STRINGS = array(
		'Read more'     => 'Weiterlesen',
		'Opening hours' => 'Öffnungszeiten',
	);

	/**
	 * Build the site. Polylang must be active.
	 *
	 * @param string $location Theme location of the menus.
	 * @return array{languages:array<string,int>,posts:array<string,int>,terms:array<string,int>,menus:array<string,int>,menu_items:array<string,int>,location:string}
	 * @throws RuntimeException When Polylang is not active or a step fails.
	 */
	public static function build( string $location = 'primary' ): array {
		if ( ! function_exists( 'PLL' ) || ! function_exists( 'pll_insert_post' ) ) {
			throw new RuntimeException( 'Polylang must be active to build the Polylang site.' );
		}

		update_option( 'blogname', self::SITE_TITLE );
		update_option( 'blogdescription', self::TAGLINE );

		$manifest = array(
			'languages'  => array(),
			'posts'      => array(),
			'terms'      => array(),
			'menus'      => array(),
			'menu_items' => array(),
			'location'   => $location,
		);

		// A post written before the site had languages has none.
		$manifest['posts']['no_language'] = self::post( 'post', 'A note without a language', '2026-01-03 09:00:00' );

		$inactive = static function ( array $metas, array $args ): array {
			if ( 'fr' === ( $args['slug'] ?? '' ) ) {
				$metas['active'] = false;
			}

			return $metas;
		};
		add_filter( 'pll_language_metas', $inactive, 10, 2 );

		foreach (
			array(
				array( 'English', 'en', 'en_US', 'us', 0 ),
				array( 'Français', 'fr', 'fr_FR', 'fr', 2 ),
				array( 'Deutsch', 'de', 'de_DE', 'de', 1 ),
			) as $language
		) {
			$added = PLL()->model->languages->add(
				array(
					'name'       => $language[0],
					'slug'       => $language[1],
					'locale'     => $language[2],
					'rtl'        => false,
					'flag'       => $language[3],
					'term_group' => $language[4],
				)
			);

			if ( $added instanceof WP_Error ) {
				throw new RuntimeException( esc_html( 'Polylang refused the language ' . $language[1] . ': ' . $added->get_error_message() ) );
			}
		}//end foreach

		remove_filter( 'pll_language_metas', $inactive, 10 );
		PLL()->model->clean_languages_cache();

		foreach ( PLL()->model->languages->get_list() as $language ) {
			$manifest['languages'][ $language->slug ] = (int) $language->term_id;
		}

		self::set_options(
			array(
				'default_lang'  => 'en',
				'force_lang'    => 1,
				'hide_default'  => true,
				'rewrite'       => true,
				'browser'       => true,
				'media_support' => true,
				'post_types'    => array( 'product' ),
				'sync'          => array( 'taxonomies', 'menu_order' ),
			)
		);

		// Categories and tags.
		$manifest['terms']['garden_en'] = self::term( 'Garden', 'category', 'en' );
		$manifest['terms']['garden_de'] = self::term( 'Garten', 'category', 'de' );
		pll_save_term_translations(
			array(
				'en' => $manifest['terms']['garden_en'],
				'de' => $manifest['terms']['garden_de'],
			)
		);
		$manifest['terms']['tomatoes_en'] = self::term( 'Tomatoes', 'post_tag', 'en' );
		$manifest['terms']['tomatoes_de'] = self::term( 'Tomaten', 'post_tag', 'de' );
		pll_save_term_translations(
			array(
				'en' => $manifest['terms']['tomatoes_en'],
				'de' => $manifest['terms']['tomatoes_de'],
			)
		);

		// Pages.
		$manifest['posts']['about_en'] = self::post( 'page', 'About', '2026-01-05 10:00:00', 'en' );
		$manifest['posts']['about_de'] = self::post( 'page', 'Über uns', '2026-01-06 10:00:00', 'de' );
		$manifest['posts']['about_fr'] = self::post( 'page', 'À propos', '2026-01-07 10:00:00', 'fr' );
		pll_save_post_translations(
			array(
				'en' => $manifest['posts']['about_en'],
				'de' => $manifest['posts']['about_de'],
				'fr' => $manifest['posts']['about_fr'],
			)
		);
		$manifest['posts']['contact_en'] = self::post( 'page', 'Contact', '2026-01-05 11:00:00', 'en' );
		$manifest['posts']['contact_de'] = self::post( 'page', 'Kontakt', '2026-01-06 11:00:00', 'de' );
		pll_save_post_translations(
			array(
				'en' => $manifest['posts']['contact_en'],
				'de' => $manifest['posts']['contact_de'],
			)
		);

		// Posts: a linked pair with terms, a pair whose German side is a draft, and a pair without English.
		$manifest['posts']['tomatoes_en'] = self::post( 'post', 'Planting tomatoes', '2026-02-01 08:00:00', 'en', array( $manifest['terms']['garden_en'] ), array( $manifest['terms']['tomatoes_en'] ) );
		$manifest['posts']['tomatoes_de'] = self::post( 'post', 'Tomaten pflanzen', '2026-02-02 08:00:00', 'de', array( $manifest['terms']['garden_de'] ), array( $manifest['terms']['tomatoes_de'] ) );
		pll_save_post_translations(
			array(
				'en' => $manifest['posts']['tomatoes_en'],
				'de' => $manifest['posts']['tomatoes_de'],
			)
		);
		$manifest['posts']['compost_en'] = self::post( 'post', 'Winter compost', '2026-02-03 08:00:00', 'en', array( $manifest['terms']['garden_en'] ) );
		$manifest['posts']['compost_de'] = self::post( 'post', 'Kompost im Winter', '', 'de', array( $manifest['terms']['garden_de'] ), array(), 'draft' );
		pll_save_post_translations(
			array(
				'en' => $manifest['posts']['compost_en'],
				'de' => $manifest['posts']['compost_de'],
			)
		);
		$manifest['posts']['hedges_fr'] = self::post( 'post', 'Tailler les haies', '2026-02-04 08:00:00', 'fr' );
		$manifest['posts']['hedges_de'] = self::post( 'post', 'Hecken schneiden', '2026-02-05 08:00:00', 'de' );
		pll_save_post_translations(
			array(
				'de' => $manifest['posts']['hedges_de'],
				'fr' => $manifest['posts']['hedges_fr'],
			)
		);

		// The custom post type.
		$manifest['posts']['seeds_en'] = self::post( 'product', 'Seed box', '2026-03-01 08:00:00', 'en' );
		$manifest['posts']['seeds_de'] = self::post( 'product', 'Saatgutkiste', '2026-03-02 08:00:00', 'de' );
		pll_save_post_translations(
			array(
				'en' => $manifest['posts']['seeds_en'],
				'de' => $manifest['posts']['seeds_de'],
			)
		);

		// An image and its German translation, as Polylang's media support keeps it.
		$manifest['posts']['image_en'] = self::image( 'Ripe tomatoes', 'Ripe tomatoes on the vine', 'Picked in August.', 'A bowl of red tomatoes.', 'en' );
		$manifest['posts']['image_de'] = self::image( 'Reife Tomaten', 'Reife Tomaten am Strauch', 'Im August geerntet.', 'Eine Schale roter Tomaten.', 'de' );
		pll_save_post_translations(
			array(
				'en' => $manifest['posts']['image_en'],
				'de' => $manifest['posts']['image_de'],
			)
		);

		// Menus at the theme location, each with a language switcher item.
		$manifest['menus']['main_en']          = self::menu( 'Main' );
		$manifest['menus']['main_de']          = self::menu( 'Hauptmenü' );
		$manifest['menu_items']['about_en']    = self::menu_item( $manifest['menus']['main_en'], $manifest['posts']['about_en'] );
		$manifest['menu_items']['contact_en']  = self::menu_item( $manifest['menus']['main_en'], $manifest['posts']['contact_en'] );
		$manifest['menu_items']['switcher_en'] = self::switcher_item( $manifest['menus']['main_en'] );
		$manifest['menu_items']['about_de']    = self::menu_item( $manifest['menus']['main_de'], $manifest['posts']['about_de'] );
		$manifest['menu_items']['contact_de']  = self::menu_item( $manifest['menus']['main_de'], $manifest['posts']['contact_de'] );
		$manifest['menu_items']['switcher_de'] = self::switcher_item( $manifest['menus']['main_de'] );
		$locations                             = get_theme_mod( 'nav_menu_locations', array() );
		$locations                             = is_array( $locations ) ? $locations : array();
		$locations[ $location ]                = $manifest['menus']['main_en'];
		set_theme_mod( 'nav_menu_locations', $locations );
		self::set_options(
			array(
				'nav_menus' => array(
					(string) get_option( 'stylesheet' ) => array(
						$location => array(
							'en' => $manifest['menus']['main_en'],
							'de' => $manifest['menus']['main_de'],
						),
					),
				),
			)
		);

		// Translated texts, stored as Polylang stores them for each language.
		$texts = array(
			self::SITE_TITLE => 'Gartennotizen',
			self::TAGLINE    => 'Ein kleiner Gartenblog',
		) + self::STRINGS;
		$mo    = new PLL_MO();

		foreach ( $texts as $original => $translation ) {
			$mo->add_entry( $mo->make_entry( $original, $translation ) );
		}

		$mo->export_to_db( PLL()->model->languages->get( 'de' ) );

		return $manifest;
	}

	/**
	 * Change Polylang's settings and store them.
	 *
	 * @param array<string,mixed> $values Setting values by key.
	 * @throws RuntimeException When Polylang refuses a value.
	 */
	private static function set_options( array $values ): void {
		$options = PLL()->options;

		foreach ( $values as $key => $value ) {
			$result = $options->set( $key, $value );

			if ( $result instanceof WP_Error && $result->has_errors() ) {
				throw new RuntimeException( esc_html( 'Polylang refused the setting ' . $key . ': ' . $result->get_error_message() ) );
			}
		}

		$options->save();
	}

	/**
	 * Create a published post (or a draft) through Polylang.
	 *
	 * @param string $type       Post type.
	 * @param string $title      Title.
	 * @param string $date       Publication date, empty for now.
	 * @param string $language   Language slug, empty for none.
	 * @param int[]  $categories Category IDs.
	 * @phpstan-param list<int> $categories
	 * @param int[]  $tags       Tag IDs.
	 * @phpstan-param list<int> $tags
	 * @param string $status     Post status.
	 * @return int
	 * @throws RuntimeException When WordPress refuses the post.
	 */
	private static function post( string $type, string $title, string $date, string $language = '', array $categories = array(), array $tags = array(), string $status = 'publish' ): int {
		$postarr = array(
			'post_type'    => $type,
			'post_title'   => $title,
			'post_content' => '<!-- wp:paragraph --><p>' . esc_html( $title ) . '.</p><!-- /wp:paragraph -->',
			'post_status'  => $status,
		);

		if ( '' !== $date ) {
			$postarr['post_date']     = $date;
			$postarr['post_date_gmt'] = $date;
		}

		if ( array() !== $categories ) {
			$postarr['post_category'] = $categories;
		}

		if ( array() !== $tags ) {
			$postarr['tags_input'] = array_map(
				static fn ( int $tag ): string => (string) get_term_field( 'name', $tag, 'post_tag' ),
				$tags
			);
		}

		$id = '' === $language ? wp_insert_post( $postarr, true ) : pll_insert_post( $postarr, $language );

		if ( $id instanceof WP_Error || 0 === $id ) {
			throw new RuntimeException( esc_html( 'The post "' . $title . '" could not be created.' ) );
		}

		if ( array() !== $tags ) {
			wp_set_post_terms( (int) $id, $tags, 'post_tag' );
		}

		return (int) $id;
	}

	/**
	 * Create a term through Polylang.
	 *
	 * @param string $name     Name.
	 * @param string $taxonomy Taxonomy.
	 * @param string $language Language slug.
	 * @return int
	 * @throws RuntimeException When WordPress refuses the term.
	 */
	private static function term( string $name, string $taxonomy, string $language ): int {
		$term = pll_insert_term( $name, $taxonomy, $language );

		if ( $term instanceof WP_Error ) {
			throw new RuntimeException( esc_html( 'The term "' . $name . '" could not be created: ' . $term->get_error_message() ) );
		}

		return (int) $term['term_id'];
	}

	/**
	 * An image attachment without a file, with its four texts.
	 *
	 * @param string $title       Title.
	 * @param string $alt         Alt text.
	 * @param string $caption     Caption.
	 * @param string $description Description.
	 * @param string $language    Language slug.
	 * @return int
	 * @throws RuntimeException When WordPress refuses the attachment.
	 */
	private static function image( string $title, string $alt, string $caption, string $description, string $language ): int {
		$id = wp_insert_attachment(
			array(
				'post_title'     => $title,
				'post_excerpt'   => $caption,
				'post_content'   => $description,
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
				'guid'           => home_url( '/wp-content/uploads/ripe-tomatoes.jpg' ),
			),
			false,
			0,
			true
		);

		if ( $id instanceof WP_Error || 0 === $id ) {
			throw new RuntimeException( esc_html( 'The image "' . $title . '" could not be created.' ) );
		}

		update_post_meta( (int) $id, '_wp_attachment_image_alt', $alt );
		pll_set_post_language( (int) $id, $language );

		return (int) $id;
	}

	/**
	 * A new menu.
	 *
	 * @param string $name Menu name.
	 * @return int
	 * @throws RuntimeException When WordPress refuses the menu.
	 */
	private static function menu( string $name ): int {
		$menu = wp_create_nav_menu( $name );

		if ( $menu instanceof WP_Error ) {
			throw new RuntimeException( esc_html( 'The menu "' . $name . '" could not be created.' ) );
		}

		return (int) $menu;
	}

	/**
	 * A menu item for a page.
	 *
	 * @param int $menu Menu ID.
	 * @param int $page Page ID.
	 * @return int
	 */
	private static function menu_item( int $menu, int $page ): int {
		return (int) wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-type'      => 'post_type',
				'menu-item-object'    => 'page',
				'menu-item-object-id' => $page,
				'menu-item-status'    => 'publish',
			)
		);
	}

	/**
	 * A language switcher item, as Polylang's menu screen saves one.
	 *
	 * @param int $menu Menu ID.
	 * @return int
	 */
	private static function switcher_item( int $menu ): int {
		$item = (int) wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-type'   => 'custom',
				'menu-item-title'  => 'Languages',
				'menu-item-url'    => '#pll_switcher',
				'menu-item-status' => 'publish',
			)
		);

		update_post_meta(
			$item,
			'_pll_menu_item',
			array(
				'hide_if_no_translation' => 0,
				'hide_current'           => 0,
				'force_home'             => 0,
				'show_flags'             => 0,
				'show_names'             => 1,
				'dropdown'               => 0,
			)
		);

		return $item;
	}
}
