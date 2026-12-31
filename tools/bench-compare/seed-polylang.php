<?php
/**
 * The Polylang lab of the comparison benchmark: German as a second
 * language at /de/, made through Polylang's own public functions as
 * `tools/lab/polylang-site.php` makes its site.
 *
 * @package SiteChorus\Tools
 */

/**
 * Builds the Polylang site: English (the default language, without a
 * prefix) and German at /de/, every post, page and term written in its
 * language with Polylang's functions and linked as translations, German
 * translations of the images (Polylang's media support), an English and a
 * German menu with Polylang's language switcher at their end, and the
 * German site title and tagline in Polylang's strings. The German front
 * page is at /de/ (Polylang's "The front page URL contains the language
 * code" setting), and the browser language detection is off, so the home
 * page answers every visitor without a redirect.
 */
final class SiteChorusBenchPolylangSeed {

	/**
	 * Build the site.
	 *
	 * @return array{addresses:array<string,array<string,string>>}
	 * @throws RuntimeException When Polylang is not active or refuses a step.
	 */
	public static function build(): array {
		if ( ! function_exists( 'PLL' ) || ! function_exists( 'pll_insert_post' ) ) {
			throw new RuntimeException( 'Polylang must be active to build its benchmark site.' );
		}

		foreach (
			array(
				array( 'English', 'en', 'en_US', 'us', 0 ),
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
		}

		PLL()->model->clean_languages_cache();
		self::set_options(
			array(
				'default_lang'  => 'en',
				'force_lang'    => 1,
				'hide_default'  => true,
				'rewrite'       => true,
				'redirect_lang' => true,
				'browser'       => false,
				'media_support' => true,
			)
		);

		$site = new SiteChorusBenchSite(
			static fn ( array $postarr, string $language ) => pll_insert_post( $postarr, $language ),
			static fn ( string $name, string $taxonomy, string $slug, string $language ) => pll_insert_term( $name, $taxonomy, $language, array( 'slug' => $slug ) )
		);

		SiteChorusBenchSite::clear_defaults();

		$images  = $site->images();
		$english = $site->write( 'en' );
		$german  = $site->write( 'de' );

		foreach ( array( 'pages', 'posts' ) as $list ) {
			foreach ( $english[ $list ] as $key => $id ) {
				pll_save_post_translations(
					array(
						'en' => $id,
						'de' => $german[ $list ][ $key ],
					)
				);
			}
		}

		foreach ( array( 'category', 'post_tag' ) as $taxonomy ) {
			foreach ( $english[ $taxonomy ] as $key => $id ) {
				pll_save_term_translations(
					array(
						'en' => $id,
						'de' => $german[ $taxonomy ][ $key ],
					)
				);
			}
		}

		// Each image in English, with a German translation that has the German texts.
		$german_images = array();

		foreach ( SiteChorusBenchContent::IMAGES as $key => $image ) {
			pll_set_post_language( $images[ $key ], 'en' );
			$german_images[ $key ] = (int) PLL()->model->post->create_media_translation( $images[ $key ], 'de' );

			if ( $german_images[ $key ] <= 0 ) {
				throw new RuntimeException( esc_html( 'Polylang did not translate the image ' . $key . '.' ) );
			}

			update_post_meta( $german_images[ $key ], '_wp_attachment_image_alt', $image[3] );
		}

		SiteChorusBenchSite::featured_images( $english['posts'], $images );
		SiteChorusBenchSite::featured_images( $german['posts'], $german_images );

		$menus = array(
			'en' => SiteChorusBenchSite::menu( 'en', $english ),
			'de' => SiteChorusBenchSite::menu( 'de', $german ),
		);

		foreach ( $menus as $menu ) {
			self::switcher_item( $menu );
		}

		SiteChorusBenchSite::locate_menu( $menus['en'] );
		self::set_options(
			array(
				'nav_menus' => array(
					(string) get_option( 'stylesheet' ) => array(
						'primary' => $menus,
					),
				),
			)
		);

		SiteChorusBenchSite::widgets();
		SiteChorusBenchSite::reading( $english );

		// Polylang keeps each language's front page in its cached language list.
		PLL()->model->clean_languages_cache();

		// The site title and tagline in German, as Polylang stores its strings.
		$mo = new PLL_MO();
		$mo->add_entry( $mo->make_entry( SiteChorusBenchContent::SITE['title']['en'], SiteChorusBenchContent::SITE['title']['de'] ) );
		$mo->add_entry( $mo->make_entry( SiteChorusBenchContent::SITE['tagline']['en'], SiteChorusBenchContent::SITE['tagline']['de'] ) );
		$mo->export_to_db( PLL()->model->languages->get( 'de' ) );

		// Polylang adds the language to links on the front end and in the admin only, so through its links model here.
		$links = PLL()->links_model;

		return array(
			'addresses' => array(
				'en' => SiteChorusBenchSite::english_addresses( $english ),
				'de' => array(
					'front'    => SiteChorusBenchSite::path( (string) $links->home_url( 'de' ) ),
					'article'  => SiteChorusBenchSite::path( (string) $links->add_language_to_link( (string) get_permalink( $german['posts'][ SiteChorusBenchContent::MEASURED_POST ] ), 'de' ) ),
					'category' => SiteChorusBenchSite::path( (string) $links->add_language_to_link( (string) get_term_link( $german['category'][ SiteChorusBenchContent::MEASURED_CATEGORY ], 'category' ), 'de' ) ),
				),
			),
		);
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
	 * Polylang's language switcher as a menu item, as its menu screen saves
	 * one: every language by name, the current one included.
	 *
	 * @param int $menu Menu ID.
	 */
	private static function switcher_item( int $menu ): void {
		$item = wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-type'   => 'custom',
				'menu-item-title'  => 'Languages',
				'menu-item-url'    => '#pll_switcher',
				'menu-item-status' => 'publish',
			)
		);

		if ( ! is_int( $item ) ) {
			throw new RuntimeException( 'The language switcher could not be added to the menu.' );
		}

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
	}
}
