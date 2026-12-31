<?php
/**
 * The WPML lab of the comparison benchmark, for a run with a local copy of
 * WPML (SITECHORUS_WPML_DIR): German as a second language at /de/, with
 * the language of every post, term and menu set and linked through WPML's
 * documented hooks (`wpml_set_element_language_details`,
 * `wpml_element_trid`, `wpml_switch_language`, `wpml_permalink`).
 *
 * WPML is never downloaded, so this seed only runs where someone has a
 * copy; the check after seeding stops the run with a clear message if a
 * WPML version sets up differently.
 *
 * @package SiteChorus\Tools
 */

/**
 * Builds the WPML site: English (the default language, without a prefix)
 * and German in the /de/ directory, the English content written in English
 * and the German content written while WPML's current language is German,
 * each German post, page, term and menu linked to its English original,
 * the browser language redirect off, and WPML's language switcher at the
 * end of the primary menu. The images stay as they are: translating media
 * is WPML's separate add-on. The site title stays English on German pages
 * for the same reason (WPML translates it with its string add-on).
 */
final class SiteChorusBenchWpmlSeed {

	/**
	 * Build the site.
	 *
	 * @return array{addresses:array<string,array<string,string>>,german_site_title:bool}
	 * @throws RuntimeException When WPML is not active or refuses a step.
	 */
	public static function build(): array {
		global $sitepress;

		if ( ! $sitepress instanceof SitePress || false === has_action( 'wpml_set_element_language_details' ) ) {
			throw new RuntimeException( 'WPML must be active to build its benchmark site.' );
		}

		$sitepress->set_default_language( 'en' );
		$sitepress->set_active_languages( array( 'en', 'de' ) );

		foreach (
			array(
				'language_negotiation_type'          => 1,
				'urls'                               => array_merge( (array) $sitepress->get_setting( 'urls', array() ), array( 'directory_for_default_language' => 0 ) ),
				'automatic_redirect'                 => 0,
				'existing_content_language_verified' => 1,
				'setup_complete'                     => 1,
			) as $key => $value
		) {
			$sitepress->set_setting( $key, $value );
		}

		$sitepress->save_settings();
		$sitepress->get_active_languages( true );

		if ( array( 'de', 'en' ) !== self::active_languages() ) {
			throw new RuntimeException( 'WPML did not make English and German its languages: ' . esc_html( implode( ', ', self::active_languages() ) ) . '.' );
		}

		$site = new SiteChorusBenchSite(
			static function ( array $postarr, string $language ) {
				$id = wp_insert_post( $postarr, true );

				if ( is_int( $id ) ) {
					self::set_language( $id, 'post_' . $postarr['post_type'], $language );
				}

				return $id;
			},
			static function ( string $name, string $taxonomy, string $slug, string $language ) {
				$term = wp_insert_term( $name, $taxonomy, array( 'slug' => $slug ) );

				if ( is_array( $term ) ) {
					self::set_language( (int) $term['term_taxonomy_id'], 'tax_' . $taxonomy, $language );
				}

				return $term;
			}
		);

		SiteChorusBenchSite::clear_defaults();

		$images  = $site->images();
		$english = $site->write( 'en' );

		do_action( 'wpml_switch_language', 'de' );
		$german = $site->write( 'de' );
		do_action( 'wpml_switch_language', 'en' );

		foreach ( array( 'pages', 'posts' ) as $list ) {
			foreach ( $english[ $list ] as $key => $id ) {
				self::link( $id, $german[ $list ][ $key ], 'post_' . ( 'pages' === $list ? 'page' : 'post' ) );
			}
		}

		foreach ( array( 'category', 'post_tag' ) as $taxonomy ) {
			foreach ( $english[ $taxonomy ] as $key => $id ) {
				self::link( self::taxonomy_id( $id, $taxonomy ), self::taxonomy_id( $german[ $taxonomy ][ $key ], $taxonomy ), 'tax_' . $taxonomy );
			}
		}

		SiteChorusBenchSite::featured_images( $english['posts'], $images );
		SiteChorusBenchSite::featured_images( $german['posts'], $images );

		$menus = array( 'en' => SiteChorusBenchSite::menu( 'en', $english ) );
		do_action( 'wpml_switch_language', 'de' );
		$menus['de'] = SiteChorusBenchSite::menu( 'de', $german );
		do_action( 'wpml_switch_language', 'en' );

		self::set_language( self::taxonomy_id( $menus['en'], 'nav_menu' ), 'tax_nav_menu', 'en' );
		self::set_language( self::taxonomy_id( $menus['de'], 'nav_menu' ), 'tax_nav_menu', 'de' );
		self::link( self::taxonomy_id( $menus['en'], 'nav_menu' ), self::taxonomy_id( $menus['de'], 'nav_menu' ), 'tax_nav_menu' );
		SiteChorusBenchSite::locate_menu( $menus['en'] );
		self::switcher( $menus );

		SiteChorusBenchSite::widgets();
		SiteChorusBenchSite::reading( $english );

		do_action( 'wpml_switch_language', 'de' );
		$addresses = array(
			'front'    => SiteChorusBenchSite::path( (string) apply_filters( 'wpml_permalink', home_url( '/' ), 'de' ) ),
			'article'  => SiteChorusBenchSite::path( (string) get_permalink( $german['posts'][ SiteChorusBenchContent::MEASURED_POST ] ) ),
			'category' => SiteChorusBenchSite::path( (string) get_term_link( $german['category'][ SiteChorusBenchContent::MEASURED_CATEGORY ], 'category' ) ),
		);
		do_action( 'wpml_switch_language', 'en' );

		return array(
			'addresses'         => array(
				'en' => SiteChorusBenchSite::english_addresses( $english ),
				'de' => $addresses,
			),
			'german_site_title' => false,
		);
	}

	/**
	 * WPML's active language codes, sorted.
	 *
	 * @return list<string>
	 */
	private static function active_languages(): array {
		$codes = array_keys( (array) apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) ) );
		sort( $codes );

		return $codes;
	}

	/**
	 * Give an element its language, in a translation group of its own.
	 *
	 * @param int    $id       Element ID (post ID, or term taxonomy ID for a term).
	 * @param string $type     WPML element type (`post_page`, `tax_category`, ...).
	 * @param string $language Language code.
	 */
	private static function set_language( int $id, string $type, string $language ): void {
		do_action(
			'wpml_set_element_language_details',
			array(
				'element_id'           => $id,
				'element_type'         => $type,
				'trid'                 => apply_filters( 'wpml_element_trid', null, $id, $type ),
				'language_code'        => $language,
				'source_language_code' => null,
			)
		);
	}

	/**
	 * Link a German element to its English original.
	 *
	 * @param int    $english English element ID.
	 * @param int    $german  German element ID.
	 * @param string $type    WPML element type.
	 * @throws RuntimeException When WPML has no translation group for the original.
	 */
	private static function link( int $english, int $german, string $type ): void {
		$trid = apply_filters( 'wpml_element_trid', null, $english, $type );

		if ( empty( $trid ) ) {
			throw new RuntimeException( esc_html( 'WPML has no translation group for ' . $type . ' ' . $english . '.' ) );
		}

		do_action(
			'wpml_set_element_language_details',
			array(
				'element_id'           => $german,
				'element_type'         => $type,
				'trid'                 => $trid,
				'language_code'        => 'de',
				'source_language_code' => 'en',
			)
		);
	}

	/**
	 * The term taxonomy ID of a term, which WPML uses for terms.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy.
	 * @return int
	 * @throws RuntimeException When the term does not exist.
	 */
	private static function taxonomy_id( int $term_id, string $taxonomy ): int {
		$term = get_term( $term_id, $taxonomy );

		if ( ! $term instanceof WP_Term ) {
			throw new RuntimeException( esc_html( 'The term ' . $term_id . ' does not exist in ' . $taxonomy . '.' ) );
		}

		return (int) $term->term_taxonomy_id;
	}

	/**
	 * WPML's language switcher at the end of both menus, every language by
	 * its name, as its language switcher settings store a menu switcher.
	 *
	 * @param array<string,int> $menus Language => menu ID.
	 */
	private static function switcher( array $menus ): void {
		global $sitepress;

		$settings          = (array) $sitepress->get_setting( 'wpml_language_switcher', array() );
		$settings['menus'] = isset( $settings['menus'] ) ? (array) $settings['menus'] : array();

		foreach ( $menus as $menu ) {
			$settings['menus'][ $menu ] = array(
				'slot_group'                    => 'menus',
				'slot_slug'                     => $menu,
				'show'                          => 1,
				'template'                      => 'wpml-menu-item',
				'display_flags'                 => 0,
				'display_link_for_current_lang' => 1,
				'display_names_in_native_lang'  => 1,
				'display_names_in_current_lang' => 1,
				'position_in_menu'              => 'after',
				'is_hierarchical'               => 0,
			);
		}

		$sitepress->set_setting( 'wpml_language_switcher', $settings );
		$sitepress->save_settings();
	}
}
