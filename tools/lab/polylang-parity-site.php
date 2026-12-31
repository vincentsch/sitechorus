<?php
/**
 * The Polylang site shaped like the first real migration, for the `parity`
 * shape of the `polylang` lab seed. Built through Polylang's own public
 * functions while Polylang and the site's other plugins are active and
 * SiteChorus is not.
 *
 * @package SiteChorus\Tools
 */

/**
 * Builds a fictional one-person studio site the way its owner would with
 * Polylang, with the structure of the site the parity list describes (every
 * name, text and image is invented):
 *
 * - English (`en`, default, no prefix) and German (`de`, at `/de/`),
 *   German created first, so it is listed first and its language number is
 *   lower than English's;
 * - a static front page in each language (the German one at `/de/`), an
 *   English posts page `blog` and a German one stored as `blog-2` that the
 *   lab's snippets serve at `/de/blog/`;
 * - category and tag bases `c` and `t`, terms with Polylang's `-de` twins
 *   (same name in both languages), an English category whose German twin
 *   has no German posts;
 * - pages with the same slug under different parents, "Services" and
 *   "Leistungen" with children, LiveCanvas-style pages, Markdown posts
 *   written with Githuber MD, English-only posts;
 * - The SEO Framework's titles and descriptions on pages and terms, its
 *   homepage title and description in English only;
 * - the site title, the tagline and the theme's two texts translated in
 *   Polylang's strings;
 * - a `primary` menu per language with Polylang's switcher item (flags,
 *   names, a dropdown), whose two top items the lab's mega menu keys on;
 * - a Contact Form 7 form on the contact page of each language and a
 *   Redirection rule.
 *
 * The returned manifest names every object by a stable key and lists what
 * the importer's dry run must count.
 */
final class SiteChorusLabPolylangParitySite {

	/**
	 * The site title in English and German.
	 */
	public const SITE_TITLE = array( 'Harbor Lane Studio', 'Studio Hafengasse' );

	/**
	 * The tagline in English and German.
	 */
	public const TAGLINE = array( 'Websites and writing from a small studio', 'Websites und Texte aus einem kleinen Studio' );

	/**
	 * The theme's texts (registered by the fixture child theme) in German.
	 */
	public const THEME_STRINGS = array(
		'Read more'     => 'Weiterlesen',
		'Opening hours' => 'Öffnungszeiten',
	);

	/**
	 * The option the lab's snippets read their fixture IDs from.
	 */
	public const SNIPPETS_OPTION = 'sitechorus_lab_parity_snippets';

	/**
	 * The manifest being built.
	 *
	 * @var array<string,mixed>
	 */
	private static array $manifest = array();

	/**
	 * Build the site. Polylang must be active.
	 *
	 * @param string $location Theme location of the menus.
	 * @return array<string,mixed>
	 * @throws RuntimeException When a plugin is missing or a step fails.
	 */
	public static function build( string $location = 'primary' ): array {
		foreach ( array( 'pll_insert_post', 'tsf', 'wpcf7_contact_form', 'wpcf7_save_contact_form' ) as $function ) {
			if ( ! function_exists( $function ) ) {
				throw new RuntimeException( esc_html( 'The parity site needs ' . $function . '(): Polylang, The SEO Framework and Contact Form 7 must be active.' ) );
			}
		}

		if ( ! class_exists( 'Red_Item' ) ) {
			throw new RuntimeException( 'The parity site needs Redirection to be active.' );
		}

		update_option( 'blogname', self::SITE_TITLE[0] );
		update_option( 'blogdescription', self::TAGLINE[0] );
		update_option( 'category_base', 'c' );
		update_option( 'tag_base', 't' );
		update_option( 'posts_per_page', 10 );

		self::$manifest = array(
			'shape'      => 'parity',
			'languages'  => array(),
			'posts'      => array(),
			'terms'      => array(),
			'menus'      => array(),
			'menu_items' => array(),
			'forms'      => array(),
			'location'   => $location,
		);

		self::languages();
		self::terms();
		self::pages();
		self::posts();
		self::forms();
		self::menus( $location );
		self::strings();
		self::seo();
		self::redirect();
		self::front_pages();
		self::snippets_option();
		self::expectations();

		return self::$manifest;
	}

	/**
	 * German first, then English (the default, without a prefix), and
	 * Polylang's settings: languages in directories, the default hidden, no
	 * browser redirect, no media translation.
	 *
	 * @throws RuntimeException When Polylang refuses a language or setting.
	 */
	private static function languages(): void {
		foreach (
			array(
				array( 'Deutsch', 'de', 'de_DE', 'de' ),
				array( 'English', 'en', 'en_US', 'us' ),
			) as $language
		) {
			$added = PLL()->model->languages->add(
				array(
					'name'       => $language[0],
					'slug'       => $language[1],
					'locale'     => $language[2],
					'rtl'        => false,
					'flag'       => $language[3],
					'term_group' => 0,
				)
			);

			if ( $added instanceof WP_Error ) {
				throw new RuntimeException( esc_html( 'Polylang refused the language ' . $language[1] . ': ' . $added->get_error_message() ) );
			}
		}//end foreach

		PLL()->model->clean_languages_cache();

		foreach ( PLL()->model->languages->get_list() as $language ) {
			self::$manifest['languages'][ $language->slug ] = (int) $language->term_id;
		}

		self::set_options(
			array(
				'default_lang'  => 'en',
				'force_lang'    => 1,
				'hide_default'  => true,
				'rewrite'       => true,
				'browser'       => false,
				'media_support' => false,
				'redirect_lang' => true,
			)
		);
	}

	/**
	 * Categories and tags, linked across languages. "Markdown" has the same
	 * name in both languages, so Polylang gives the German one a `-de` slug.
	 * "Tools" has a German twin without German posts.
	 */
	private static function terms(): void {
		$pairs = array(
			'design'        => array( 'category', 'Design', 'Gestaltung' ),
			'notes'         => array( 'category', 'Notes', 'Notizen' ),
			'tools'         => array( 'category', 'Tools', 'Werkzeuge' ),
			'accessibility' => array( 'post_tag', 'Accessibility', 'Barrierefreiheit' ),
			'markdown'      => array( 'post_tag', 'Markdown', 'Markdown' ),
		);

		foreach ( $pairs as $key => list( $taxonomy, $english, $german ) ) {
			self::$manifest['terms'][ $key . '_en' ] = self::term( $english, $taxonomy, 'en' );
			// A German name equal to the English one gets Polylang's language suffix in its slug, as its term screen gives it.
			self::$manifest['terms'][ $key . '_de' ] = self::term( $german, $taxonomy, 'de', $german === $english ? sanitize_title( $german ) . '-de' : '' );
			pll_save_term_translations(
				array(
					'en' => self::$manifest['terms'][ $key . '_en' ],
					'de' => self::$manifest['terms'][ $key . '_de' ],
				)
			);
		}
	}

	/**
	 * The pages: front pages, posts pages, Services and Leistungen with their
	 * children, About pages with a child whose slug a service child shares,
	 * contact pages, LiveCanvas-style studio pages.
	 */
	private static function pages(): void {
		$posts = &self::$manifest['posts'];

		$posts['home_en'] = self::page( 'Home', 'home', self::paragraphs( 'Small websites, written and built with care.' ), 'en' );
		$posts['home_de'] = self::page( 'Home – Deutsch', 'startseite', self::paragraphs( 'Kleine Websites, sorgfältig geschrieben und gebaut.' ), 'de' );
		self::link_posts( 'home' );

		// The German posts page gets WordPress's unique slug blog-2, as without shared slugs.
		$posts['blog_en'] = self::page( 'Blog', 'blog', '', 'en' );
		$posts['blog_de'] = self::page( 'Blog', 'blog', '', 'de' );
		self::link_posts( 'blog' );

		$posts['services_en'] = self::page( 'Services', 'services', '', 'en' );
		$posts['services_de'] = self::page( 'Leistungen', 'leistungen', '', 'de' );
		self::link_posts( 'services' );

		// The child listings, written as on the real site: each page lists its own children.
		foreach ( array( 'en', 'de' ) as $language ) {
			wp_update_post(
				array(
					'ID'           => $posts[ 'services_' . $language ],
					'post_content' => self::paragraphs( 'en' === $language ? 'What the studio does.' : 'Was das Studio macht.' )
						. '<!-- wp:shortcode -->[lc_get_posts post_type="page" post_parent="' . $posts[ 'services_' . $language ] . '" suppress_filters="0"]<!-- /wp:shortcode -->',
				)
			);
		}

		$children = array(
			'web_design' => array( 'Web design', 'web-design', 'Webdesign', 'webdesign', 1 ),
			'writing'    => array( 'Writing', 'writing', 'Texte', 'texte', 2 ),
			'faq'        => array( 'Questions about services', 'faq', 'Fragen zu Leistungen', 'faq', 3 ),
		);

		foreach ( $children as $key => list( $english, $english_slug, $german, $german_slug, $order ) ) {
			$posts[ 'service_' . $key . '_en' ] = self::page( $english, $english_slug, self::paragraphs( $english . '.' ), 'en', $posts['services_en'], $order );
			$posts[ 'service_' . $key . '_de' ] = self::page( $german, $german_slug, self::paragraphs( $german . '.' ), 'de', $posts['services_de'], $order );
			self::link_posts( 'service_' . $key );
		}

		$posts['about_en']     = self::page( 'About', 'about', self::paragraphs( 'A studio of one, near the harbour.' ), 'en' );
		$posts['about_de']     = self::page( 'Über das Studio', 'ueber-das-studio', self::paragraphs( 'Ein Studio mit einer Person, nahe am Hafen.' ), 'de' );
		$posts['about_faq_en'] = self::page( 'Questions', 'faq', self::paragraphs( 'Questions people ask about the studio.' ), 'en', $posts['about_en'] );
		$posts['about_faq_de'] = self::page( 'Häufige Fragen', 'faq', self::paragraphs( 'Fragen, die oft zum Studio gestellt werden.' ), 'de', $posts['about_de'] );
		self::link_posts( 'about' );
		self::link_posts( 'about_faq' );

		$posts['contact_en'] = self::page( 'Contact', 'contact', '', 'en' );
		$posts['contact_de'] = self::page( 'Kontakt', 'kontakt', '', 'de' );
		self::link_posts( 'contact' );

		// The site passes suppress_filters="0" to every [lc_get_posts], so its lists follow the page's language.
		$livecanvas = str_replace( '[lc_get_posts post_type="post"', '[lc_get_posts suppress_filters="0" post_type="post"', (string) file_get_contents( dirname( __DIR__, 2 ) . '/tests/fixtures/formats/livecanvas-page.html' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local fixture.

		kses_remove_filters();
		$posts['studio_en'] = self::page( 'Studio', 'studio', $livecanvas, 'en' );
		$posts['studio_de'] = self::page( 'Atelier', 'atelier', $livecanvas, 'de' );
		kses_init_filters();
		self::link_posts( 'studio' );

		// An English page built with LiveCanvas that has no German version yet.
		kses_remove_filters();
		$posts['process_en'] = self::page( 'How a project runs', 'process', $livecanvas, 'en' );
		kses_init_filters();

		foreach ( array( 'studio_en', 'studio_de', 'process_en' ) as $key ) {
			update_post_meta( $posts[ $key ], '_lc_livecanvas_enabled', '1' );
			update_post_meta( $posts[ $key ], '_wp_page_template', 'page-templates/empty.php' );
		}
	}

	/**
	 * Posts: linked pairs (one written in Markdown with Githuber MD) and
	 * English-only posts, two of them in "Tools", whose German twin has no
	 * German posts.
	 */
	private static function posts(): void {
		$posts = &self::$manifest['posts'];
		$terms = self::$manifest['terms'];

		$posts['calm_en'] = self::post( 'Designing calm interfaces', 'designing-calm-interfaces', '2026-03-02 09:00:00', 'en', array( $terms['design_en'] ), array( $terms['accessibility_en'] ) );
		$posts['calm_de'] = self::post( 'Ruhige Oberflächen gestalten', 'ruhige-oberflaechen-gestalten', '2026-03-03 09:00:00', 'de', array( $terms['design_de'] ), array( $terms['accessibility_de'] ) );
		self::link_posts( 'calm' );

		$posts['small_sites_en'] = self::post( 'Small sites, long lives', 'small-sites-long-lives', '2026-03-10 09:00:00', 'en', array( $terms['notes_en'] ) );
		$posts['small_sites_de'] = self::post( 'Kleine Websites, langes Leben', 'kleine-websites-langes-leben', '2026-03-11 09:00:00', 'de', array( $terms['notes_de'] ) );
		self::link_posts( 'small_sites' );

		$posts['markdown_en'] = self::markdown(
			'Notes on writing for the web',
			'notes-on-writing-for-the-web',
			'2026-03-20 09:00:00',
			'en',
			array( $terms['notes_en'] ),
			array( $terms['markdown_en'] ),
			array( 'Short sentences carry far.', 'Read it aloud', 'Cut every second adjective.', 'Keep one idea per paragraph.' )
		);
		$posts['markdown_de'] = self::markdown(
			'Notizen zum Schreiben fürs Web',
			'notizen-zum-schreiben-fuers-web',
			'2026-03-21 09:00:00',
			'de',
			array( $terms['notes_de'] ),
			array( $terms['markdown_de'] ),
			array( 'Kurze Sätze tragen weit.', 'Laut vorlesen', 'Jedes zweite Adjektiv streichen.', 'Eine Idee pro Absatz.' )
		);
		self::link_posts( 'markdown' );

		$posts['plain_text_en']         = self::markdown(
			'Plain text first',
			'plain-text-first',
			'2026-04-20 09:00:00',
			'en',
			array( $terms['notes_en'] ),
			array( $terms['markdown_en'] ),
			array( 'Every page starts as plain text.', 'Why', 'Text outlives every editor.', 'Structure comes from headings.' )
		);
		$posts['tools_list_en']         = self::post( 'A short list of useful tools', 'a-short-list-of-useful-tools', '2026-04-01 09:00:00', 'en', array( $terms['tools_en'] ) );
		$posts['font_pairs_en']         = self::post( 'Choosing a font pairing', 'choosing-a-font-pairing', '2026-04-08 09:00:00', 'en', array( $terms['tools_en'], $terms['design_en'] ) );
		$posts['tools_note_en']         = self::post( 'Keeping a plain changelog', 'keeping-a-plain-changelog', '2026-04-15 09:00:00', 'en', array( $terms['notes_en'] ) );
		self::$manifest['english_only'] = array( $posts['tools_list_en'], $posts['font_pairs_en'], $posts['tools_note_en'], $posts['plain_text_en'] );
	}

	/**
	 * A Contact Form 7 form per language, on its contact page, plus a
	 * `[polylang]` block on the English page (as the site's snippets use them).
	 *
	 * @throws RuntimeException When Contact Form 7 refuses a form.
	 */
	private static function forms(): void {
		$posts = self::$manifest['posts'];

		foreach (
			array(
				'en' => array( 'Contact form', 'Your name', 'Your message', 'Send', 'Write to the studio.' ),
				'de' => array( 'Kontaktformular', 'Ihr Name', 'Ihre Nachricht', 'Senden', 'Schreiben Sie dem Studio.' ),
			) as $language => list( $title, $name, $message, $send, $intro )
		) {
			$form = wpcf7_save_contact_form(
				array(
					'title'  => $title,
					'locale' => 'de' === $language ? 'de_DE' : 'en_US',
					'form'   => '<label>' . $name . ' [text* your-name]</label>' . "\n" . '<label>' . $message . ' [textarea your-message]</label>' . "\n" . '[submit "' . $send . '"]',
				)
			);

			if ( ! $form instanceof WPCF7_ContactForm || $form->id() <= 0 ) {
				throw new RuntimeException( esc_html( 'Contact Form 7 refused the form ' . $title . '.' ) );
			}

			self::$manifest['forms'][ $language ] = (int) $form->id();

			wp_update_post(
				array(
					'ID'           => $posts[ 'contact_' . $language ],
					'post_content' => self::paragraphs( $intro )
						. '<!-- wp:shortcode -->[polylang lang="en"]The studio answers within two days.[/polylang][polylang lang="de"]Das Studio antwortet innerhalb von zwei Tagen.[/polylang]<!-- /wp:shortcode -->'
						. '<!-- wp:shortcode -->[contact-form-7 id="' . $form->id() . '" title="' . $title . '"]<!-- /wp:shortcode -->',
				)
			);
		}//end foreach
	}

	/**
	 * A `primary` menu per language: the services with two children, the
	 * blog, the studio, the "Tools" category, contact and Polylang's
	 * switcher item as a dropdown with flags and names.
	 *
	 * @param string $location Theme location.
	 */
	private static function menus( string $location ): void {
		$posts = self::$manifest['posts'];
		$terms = self::$manifest['terms'];
		$items = &self::$manifest['menu_items'];

		self::$manifest['menus']['main_en'] = self::menu( 'Main menu' );
		self::$manifest['menus']['main_de'] = self::menu( 'Main menu (Deutsch)' );

		foreach ( array( 'en', 'de' ) as $language ) {
			$menu                               = self::$manifest['menus'][ 'main_' . $language ];
			$items[ 'services_' . $language ]   = self::page_item( $menu, $posts[ 'services_' . $language ] );
			$items[ 'web_design_' . $language ] = self::page_item( $menu, $posts[ 'service_web_design_' . $language ], $items[ 'services_' . $language ] );
			$items[ 'writing_' . $language ]    = self::page_item( $menu, $posts[ 'service_writing_' . $language ], $items[ 'services_' . $language ] );
			$items[ 'blog_' . $language ]       = self::page_item( $menu, $posts[ 'blog_' . $language ] );
			$items[ 'studio_' . $language ]     = self::page_item( $menu, $posts[ 'studio_' . $language ] );
			$items[ 'tools_' . $language ]      = (int) wp_update_nav_menu_item(
				$menu,
				0,
				array(
					'menu-item-type'      => 'taxonomy',
					'menu-item-object'    => 'category',
					'menu-item-object-id' => $terms[ 'tools_' . $language ],
					'menu-item-status'    => 'publish',
				)
			);
			$items[ 'contact_' . $language ]    = self::page_item( $menu, $posts[ 'contact_' . $language ] );
			$items[ 'switcher_' . $language ]   = self::switcher_item( $menu );
		}

		$locations              = get_theme_mod( 'nav_menu_locations', array() );
		$locations              = is_array( $locations ) ? $locations : array();
		$locations[ $location ] = self::$manifest['menus']['main_en'];
		set_theme_mod( 'nav_menu_locations', $locations );
		self::set_options(
			array(
				'nav_menus' => array(
					(string) get_option( 'stylesheet' ) => array(
						$location => array(
							'en' => self::$manifest['menus']['main_en'],
							'de' => self::$manifest['menus']['main_de'],
						),
					),
				),
			)
		);
	}

	/**
	 * The site title, the tagline and the theme's texts in German, stored as
	 * Polylang stores them.
	 */
	private static function strings(): void {
		$texts = array(
			self::SITE_TITLE[0] => self::SITE_TITLE[1],
			self::TAGLINE[0]    => self::TAGLINE[1],
		) + self::THEME_STRINGS;
		$mo    = new PLL_MO();

		foreach ( $texts as $original => $translation ) {
			$mo->add_entry( $mo->make_entry( $original, $translation ) );
		}

		$mo->export_to_db( PLL()->model->languages->get( 'de' ) );
	}

	/**
	 * The SEO Framework's titles and descriptions on pages and terms, and
	 * its homepage title and description, which are in English only (the
	 * German home shows them too until the move).
	 */
	private static function seo(): void {
		$posts = self::$manifest['posts'];
		$terms = self::$manifest['terms'];

		foreach (
			array(
				'services_en'           => array( 'Services for small websites', 'Design, writing and care for small websites.' ),
				'services_de'           => array( 'Leistungen für kleine Websites', 'Gestaltung, Texte und Pflege für kleine Websites.' ),
				'service_web_design_en' => array( 'Web design for small sites', 'Calm, fast pages that are easy to keep.' ),
				'service_web_design_de' => array( 'Webdesign für kleine Websites', 'Ruhige, schnelle Seiten, die leicht zu pflegen sind.' ),
				'about_en'              => array( 'About the studio', 'Who works here and how.' ),
				'about_de'              => array( 'Über das Studio', 'Wer hier arbeitet und wie.' ),
				// The front pages' own fields, which The SEO Framework's homepage settings override (in English only).
				'home_en'               => array( 'Small websites, written and built with care', 'Design and writing for small websites.' ),
				'home_de'               => array( 'Kleine Websites, sorgfältig geschrieben und gebaut', 'Gestaltung und Texte für kleine Websites.' ),
				'studio_en'             => array( 'The studio', 'Where the work happens.' ),
				'studio_de'             => array( 'Das Atelier', 'Wo die Arbeit entsteht.' ),
				'process_en'            => array( 'How a project runs', 'From the first call to the launch.' ),
				'calm_en'               => array( 'Calm interfaces', 'Fewer choices, clearer pages.' ),
				'calm_de'               => array( 'Ruhige Oberflächen', 'Weniger Auswahl, klarere Seiten.' ),
			) as $key => list( $title, $description )
		) {
			update_post_meta( $posts[ $key ], '_genesis_title', $title );
			update_post_meta( $posts[ $key ], '_genesis_description', $description );
		}

		foreach (
			array(
				'design_en' => array( 'Design notes', 'Articles about design.' ),
				'design_de' => array( 'Notizen zur Gestaltung', 'Artikel über Gestaltung.' ),
				'tools_en'  => array( 'Useful tools', 'Tools the studio uses.' ),
				'tools_de'  => array( 'Nützliche Werkzeuge', 'Werkzeuge, die das Studio nutzt.' ),
			) as $key => list( $title, $description )
		) {
			$meta                = tsf()->data()->plugin()->term()->get_meta( $terms[ $key ] );
			$meta['doctitle']    = $title;
			$meta['description'] = $description;
			tsf()->data()->plugin()->term()->save_meta( $terms[ $key ], $meta );
		}

		tsf()->data()->plugin()->update_option(
			array(
				'homepage_title'       => 'Harbor Lane Studio: websites and writing',
				'homepage_description' => 'A fictional studio that designs and writes small websites.',
			)
		);
	}

	/**
	 * A Redirection rule from an old address to the services page.
	 *
	 * @throws RuntimeException When Redirection refuses the rule.
	 */
	private static function redirect(): void {
		$groups = Red_Group::get_all();
		$group  = is_array( $groups ) && isset( $groups[0]['id'] ) ? (int) $groups[0]['id'] : 1;
		$item   = Red_Item::create(
			array(
				'url'         => '/old-services/',
				'action_data' => array( 'url' => '/services/' ),
				'action_type' => 'url',
				'action_code' => 301,
				'match_type'  => 'url',
				'group_id'    => $group,
				'regex'       => false,
			)
		);

		if ( $item instanceof WP_Error ) {
			throw new RuntimeException( esc_html( 'Redirection refused the rule: ' . $item->get_error_message() ) );
		}

		self::$manifest['redirects'] = array( '/old-services/' => '/services/' );
	}

	/**
	 * The static front page and posts page (Polylang serves the German ones).
	 */
	private static function front_pages(): void {
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', self::$manifest['posts']['home_en'] );
		update_option( 'page_for_posts', self::$manifest['posts']['blog_en'] );
	}

	/**
	 * The IDs the lab's snippets read: the German posts page they serve at
	 * `/de/blog/`, the two menu items the mega menu keys on, and the English
	 * services page whose children the German pages ask for.
	 */
	private static function snippets_option(): void {
		update_option(
			self::SNIPPETS_OPTION,
			array(
				'german_posts_page' => self::$manifest['posts']['blog_de'],
				'mega_menu_items'   => array( self::$manifest['menu_items']['services_en'], self::$manifest['menu_items']['services_de'] ),
				'services_page'     => self::$manifest['posts']['services_en'],
			)
		);
	}

	/**
	 * What the importer's dry run must count, and the addresses the crawls
	 * start from besides the homes and sitemaps.
	 */
	private static function expectations(): void {
		$posts = self::$manifest['posts'];
		$types = array();

		foreach ( $posts as $key => $id ) {
			$type     = (string) get_post_type( $id );
			$language = substr( (string) $key, -2 );

			$types[ $type ][ $language ] = ( $types[ $type ][ $language ] ?? 0 ) + 1;

			if ( 'en' === $language && isset( $posts[ substr( (string) $key, 0, -3 ) . '_de' ] ) ) {
				$types[ $type ]['groups'] = ( $types[ $type ]['groups'] ?? 0 ) + 1;
			}
		}

		foreach ( array( 'category', 'post_tag' ) as $taxonomy ) {
			$types[ $taxonomy ]['groups'] = 0;

			foreach ( self::$manifest['terms'] as $key => $id ) {
				if ( str_ends_with( (string) $key, '_en' ) && get_term( $id )->taxonomy === $taxonomy ) {
					++$types[ $taxonomy ]['groups'];
				}
			}
		}

		// Polylang adds the default category in every language and links them.
		++$types['category']['groups'];

		self::$manifest['expected'] = array(
			'languages'      => array( 'de', 'en' ),
			'main'           => 'en',
			'types'          => $types,
			'menu_versions'  => 1,
			'switcher_items' => 2,
			'site_texts'     => 2,
			'catalogue'      => count( self::THEME_STRINGS ),
		);

		self::$manifest['start'] = array(
			'/old-services/',
			'/de/services/',
			'/feed/',
			'/de/feed/',
			'/de/blog-2/',
			'/c/tools/',
			'/de/c/werkzeuge/',
		);

		self::$manifest['expected_addresses'] = array(
			'/'                         => '200',
			'/de/'                      => '200',
			'/blog/'                    => '200',
			'/de/blog/'                 => '200',
			'/services/faq/'            => '200',
			'/about/faq/'               => '200',
			'/de/leistungen/faq/'       => '200',
			'/de/ueber-das-studio/faq/' => '200',
			'/c/tools/'                 => '200',
			'/de/c/werkzeuge/'          => '200',
			'/t/markdown/'              => '200',
			'/de/t/markdown-de/'        => '200',
			'/feed/'                    => '200',
			'/de/feed/'                 => '200',
			'/de/services/'             => '301 /services/',
			'/old-services/'            => '301 /services/',
		);

		self::$manifest['mega_menu_items'] = array( self::$manifest['menu_items']['services_en'], self::$manifest['menu_items']['services_de'] );

		self::$manifest['german_services_children']  = array( $posts['service_web_design_de'], $posts['service_writing_de'], $posts['service_faq_de'] );
		self::$manifest['english_services_children'] = array( $posts['service_web_design_en'], $posts['service_writing_en'], $posts['service_faq_en'] );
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
	 * Link the English and German posts of a manifest key.
	 *
	 * @param string $key Key without the language suffix.
	 */
	private static function link_posts( string $key ): void {
		pll_save_post_translations(
			array(
				'en' => self::$manifest['posts'][ $key . '_en' ],
				'de' => self::$manifest['posts'][ $key . '_de' ],
			)
		);
	}

	/**
	 * Paragraph blocks.
	 *
	 * @param string ...$texts Paragraphs.
	 * @return string
	 */
	private static function paragraphs( string ...$texts ): string {
		$html = '';

		foreach ( $texts as $text ) {
			$html .= '<!-- wp:paragraph --><p>' . esc_html( $text ) . '</p><!-- /wp:paragraph -->';
		}

		return $html;
	}

	/**
	 * Create a published page through Polylang.
	 *
	 * @param string $title    Title.
	 * @param string $slug     Slug.
	 * @param string $content  Content.
	 * @param string $language Language slug.
	 * @param int    $parent_id   Parent page ID.
	 * @param int    $order    Menu order.
	 * @return int
	 * @throws RuntimeException When WordPress refuses the page.
	 */
	private static function page( string $title, string $slug, string $content, string $language, int $parent_id = 0, int $order = 0 ): int {
		$id = pll_insert_post(
			array(
				'post_type'    => 'page',
				'post_title'   => $title,
				'post_name'    => $slug,
				'post_content' => $content,
				'post_status'  => 'publish',
				'post_parent'  => $parent_id,
				'menu_order'   => $order,
				'post_date'    => '2026-02-01 08:00:00',
			),
			$language
		);

		if ( $id instanceof WP_Error || 0 === $id ) {
			throw new RuntimeException( esc_html( 'The page "' . $title . '" could not be created.' ) );
		}

		return (int) $id;
	}

	/**
	 * Create a published post through Polylang.
	 *
	 * @param string $title      Title.
	 * @param string $slug       Slug.
	 * @param string $date       Publication date.
	 * @param string $language   Language slug.
	 * @param int[]  $categories Category IDs.
	 * @phpstan-param list<int> $categories
	 * @param int[]  $tags       Tag IDs.
	 * @phpstan-param list<int> $tags
	 * @param string $content    Content, paragraphs from the title when empty.
	 * @param string $markdown   Markdown source, for posts written with Githuber MD.
	 * @return int
	 * @throws RuntimeException When WordPress refuses the post.
	 */
	private static function post( string $title, string $slug, string $date, string $language, array $categories, array $tags = array(), string $content = '', string $markdown = '' ): int {
		$id = pll_insert_post(
			array(
				'post_type'             => 'post',
				'post_title'            => $title,
				'post_name'             => $slug,
				'post_content'          => '' !== $content ? $content : self::paragraphs( $title . '.' ),
				'post_content_filtered' => $markdown,
				'post_status'           => 'publish',
				'post_date'             => $date,
				'post_date_gmt'         => $date,
				'post_category'         => $categories,
			),
			$language
		);

		if ( $id instanceof WP_Error || 0 === $id ) {
			throw new RuntimeException( esc_html( 'The post "' . $title . '" could not be created.' ) );
		}

		if ( array() !== $tags ) {
			wp_set_post_terms( (int) $id, $tags, 'post_tag' );
		}

		return (int) $id;
	}

	/**
	 * A post written in Markdown with Githuber MD: the Markdown in
	 * `post_content_filtered`, its HTML in `post_content` and Githuber MD's
	 * two flags, as the plugin stores a post it saved.
	 *
	 * @param string   $title      Title.
	 * @param string   $slug       Slug.
	 * @param string   $date       Publication date.
	 * @param string   $language   Language slug.
	 * @param int[]    $categories Category IDs.
	 * @phpstan-param list<int> $categories
	 * @param int[]    $tags       Tag IDs.
	 * @phpstan-param list<int> $tags
	 * @param string[] $lines      Lead, heading and two list items.
	 * @phpstan-param list<string> $lines
	 * @return int
	 */
	private static function markdown( string $title, string $slug, string $date, string $language, array $categories, array $tags, array $lines ): int {
		$markdown = $lines[0] . "\n\n## " . $lines[1] . "\n\n- " . $lines[2] . "\n- **" . $lines[3] . "**\n";
		$html     = '<p>' . esc_html( $lines[0] ) . '</p>' . "\n" . '<h2>' . esc_html( $lines[1] ) . '</h2>' . "\n" . '<ul>' . "\n" . '<li>' . esc_html( $lines[2] ) . '</li>' . "\n" . '<li><strong>' . esc_html( $lines[3] ) . '</strong></li>' . "\n" . '</ul>';
		$id       = self::post( $title, $slug, $date, $language, $categories, $tags, $html, $markdown );

		update_post_meta( $id, '_is_githuber_markdown', '1' );
		update_post_meta( $id, '_is_githuber_markdown_enabled', 'yes' );

		return $id;
	}

	/**
	 * Create a term through Polylang.
	 *
	 * @param string $name     Name.
	 * @param string $taxonomy Taxonomy.
	 * @param string $language Language slug.
	 * @param string $slug     Slug, WordPress's when empty.
	 * @return int
	 * @throws RuntimeException When WordPress refuses the term.
	 */
	private static function term( string $name, string $taxonomy, string $language, string $slug = '' ): int {
		$term = pll_insert_term( $name, $taxonomy, $language, '' === $slug ? array() : array( 'slug' => $slug ) );

		if ( $term instanceof WP_Error ) {
			throw new RuntimeException( esc_html( 'The term "' . $name . '" could not be created: ' . $term->get_error_message() ) );
		}

		return (int) $term['term_id'];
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
	 * @param int $menu   Menu ID.
	 * @param int $page   Page ID.
	 * @param int $parent_id Parent menu item ID.
	 * @return int
	 */
	private static function page_item( int $menu, int $page, int $parent_id = 0 ): int {
		return (int) wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-type'      => 'post_type',
				'menu-item-object'    => 'page',
				'menu-item-object-id' => $page,
				'menu-item-parent-id' => $parent_id,
				'menu-item-status'    => 'publish',
			)
		);
	}

	/**
	 * Polylang's language switcher item, as its menu screen saves one: a
	 * dropdown with flags and names, linking to the home when a page has no
	 * translation.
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
				'show_flags'             => 1,
				'show_names'             => 1,
				'dropdown'               => 1,
			)
		);

		return $item;
	}
}
