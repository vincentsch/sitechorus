<?php
/**
 * The bilingual lab site's content, shared by the lab seeds and the bench.
 *
 * @package SiteChorus\Tools
 */

use SiteChorus\Content\LinkIndex;
use SiteChorus\Content\PostCopier;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Editions\EditionService;
use SiteChorus\Media\MediaTextsService;
use SiteChorus\Media\MediaVersionsService;
use SiteChorus\Menus\MenuVersionService;
use SiteChorus\Options\SiteTextsService;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Switcher\MenuItem;
use SiteChorus\Switcher\PlacementService;

require_once __DIR__ . '/lab-person.php';

/**
 * Builds the layout of a real bilingual blog with fictional content:
 *
 * - English is the main edition at the root, German is live at `/de/` (it
 *   lived at `/deutsch/` first, so that address redirects), French is
 *   hidden at `/fr/`;
 * - pages with a hierarchy and shared slugs (`blog` and `team` in both
 *   languages), a static front page and a posts page, posts with
 *   categories and tags (`Bokashi` has the same name and slug in English
 *   and German), a post slug both languages use (`tomatoes`), and enough
 *   posts for pagination and a posts sitemap of more than 20 entries in
 *   each language;
 * - the lab's `product` post type (single base `product`, archive base
 *   `products`) with two products per language;
 * - German bases `c` (earlier `kategorie`), `t` and `produkte`;
 * - German shows the original where a translation is missing (content
 *   policy `fallback`, as on the site this layout follows), with English
 *   posts assigned only to English categories, so German listings and
 *   category archives carry English stand-ins;
 * - a synced pattern with a German translation, used on the About pages;
 * - a "Show in languages" block for German (a legal note) on both Team
 *   pages, which the bench measures and German pages show;
 * - images with their sizes: featured images, one with German texts and
 *   one without, a logo and a site icon (and a site logo block in both
 *   language versions of the block theme's header), and images in the
 *   rye bread posts' content; German pages show German image versions of
 *   the logo, the icon, the tomato and rye bread featured images and the
 *   content images (one found by its class, one by its address), while the
 *   compost posts' image has none, so the German tag archive mixes both;
 * - links in the content of the rye bread posts to the other language's
 *   posts and categories, which pages lead to the post's own language
 *   (`CONTENT_LINKS`); the link index is resolved to the end, as the
 *   background work would;
 * - for the block theme, a header template part customised in English with
 *   a German translation made by copy, showing a navigation post with a
 *   German translation made by copy;
 * - for the classic theme, a primary menu (pages, a submenu and the product
 *   archive) with a German version made through SiteChorus, also shown in a
 *   Navigation Menu widget, and footer widgets;
 * - a German draft of an English page and an English page without German
 *   version in those menus, so German menus show English originals for them;
 * - a German site title and tagline;
 * - the language switcher where the setup adds it: in the header after the
 *   navigation (block theme) or at the end of the primary menu and its
 *   German version (classic theme);
 * - in the footer, a link to this page in the other languages named by
 *   each version's title (`FOOTER_SWITCHER`): in a saved footer template
 *   part (block theme) or a text widget (classic theme).
 *
 * For the crawl lab (`build( $theme, true )`), menus without a German
 * version are added too: a footer menu in a widget (classic theme) and an
 * untranslated navigation post in the footer (block theme). The bench
 * leaves them out: each menu costs a query, like the menu above.
 *
 * Everything goes through SiteChorus's services, as a site owner's tools
 * would. `build()` returns a manifest of addresses and what the crawl
 * expects of them, plus the IDs the bench needs.
 */
final class SiteChorusLabBilingualSite {

	/**
	 * The footer's link to this page in the other languages, named by the
	 * title of each version.
	 */
	public const FOOTER_SWITCHER = '[sitechorus_switcher names="title" current="hide"]';

	/**
	 * The links in the content of the rye bread posts: address as stored
	 * (the post's version in the other language holds the same, as a
	 * translation copied from it would) => where the link leads a visitor.
	 */
	public const CONTENT_LINKS = array(
		'/rye-bread/'     => array(
			'/de/pflaumenkuchen/' => '/plum-cake/',
			'/de/c/backen/'       => '/category/baking/',
			'/tomatoes/'          => '/tomatoes/',
			'/garden-club/'       => '/garden-club/',
		),
		'/de/roggenbrot/' => array(
			'/plum-cake/'       => '/de/pflaumenkuchen/',
			'/category/baking/' => '/de/c/backen/',
			'/de/tomatoes/'     => '/de/tomatoes/',
			'/garden-club/'     => '/garden-club/',
		),
	);

	/**
	 * Image files pages show and must not show: German pages show the German
	 * image versions of the featured images, the content images, the logo
	 * and the site icon; English pages show the images themselves. `sized`
	 * names the size the `src` of a content image ends in: the size its
	 * address named (the starter chart `medium_large`, the timeline
	 * `medium`), also after a block theme filters the whole template's
	 * images a second time. Files can carry a number WordPress added to keep
	 * their names unique (`sauerteig-grafik-11-768x512.png`). Read it
	 * through `image_files()`, which adds what a theme lists on archives.
	 */
	public const IMAGE_FILES = array(
		'/de/roggenbrot/' => array(
			'shows'  => array( 'roggenbrot-laib', 'sauerteig-grafik', 'brot-zeitplan', 'gartennotizen-logo', 'gartennotizen-icon' ),
			'absent' => array( 'rye-loaf', 'starter-chart', 'bread-timeline', 'garden-notes-logo', 'garden-notes-icon' ),
			'sized'  => array(
				'sauerteig-grafik' => '768x512',
				'brot-zeitplan'    => '300x169',
			),
		),
		'/rye-bread/'     => array(
			'shows'  => array( 'rye-loaf', 'starter-chart', 'bread-timeline', 'garden-notes-logo', 'garden-notes-icon' ),
			'absent' => array( 'roggenbrot-laib', 'sauerteig-grafik', 'brot-zeitplan', 'gartennotizen-logo', 'gartennotizen-icon' ),
			'sized'  => array(
				'starter-chart'  => '768x512',
				'bread-timeline' => '300x169',
			),
		),
		'/de/t/beete/'    => array(
			'shows'  => array( 'gartennotizen-logo' ),
			'absent' => array( 'garden-notes-logo' ),
		),
	);

	/**
	 * The image files of `IMAGE_FILES` for a theme: Twenty Twenty-One also
	 * lists the posts' featured images on the German tag archive, one with
	 * a German version and one without; Twenty Twenty-Five's archives show
	 * none.
	 *
	 * @param string $theme `block` or `classic`.
	 * @return array<string,array{shows:list<string>,absent:list<string>,sized?:array<string,string>}>
	 */
	public static function image_files( string $theme ): array {
		$files = self::IMAGE_FILES;

		if ( 'classic' === $theme ) {
			$files['/de/t/beete/']['shows']    = array_merge( $files['/de/t/beete/']['shows'], array( 'tomatensaemlinge', 'compost-heap' ) );
			$files['/de/t/beete/']['absent'][] = 'tomato-seedlings';
		}

		return $files;
	}

	/**
	 * Object IDs by fixture name.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	/**
	 * Build the content.
	 *
	 * @param string $theme       `block` or `classic`.
	 * @param bool   $untranslated Whether to add menus without a German version (crawl lab).
	 * @return array<string,mixed> Manifest.
	 */
	public static function build( string $theme, bool $untranslated = false ): array {
		return ( new self() )->run( $theme, $untranslated );
	}

	/**
	 * Build the content.
	 *
	 * @param string $theme        `block` or `classic`.
	 * @param bool   $untranslated Whether to add menus without a German version.
	 * @return array<string,mixed> Manifest.
	 */
	private function run( string $theme, bool $untranslated ): array {
		$person   = sitechorus_lab_person();
		$editions = new EditionService();

		$editions->create(
			$person,
			array(
				'id'          => 'de',
				'language'    => 'de',
				'locale'      => 'de_DE',
				'name'        => 'German',
				'native_name' => 'Deutsch',
				'address'     => array(
					'mode'   => 'prefix',
					'prefix' => 'deutsch',
				),
			)
		);
		$editions->launch( $person, 'de' );
		$editions->update(
			$person,
			'de',
			array(
				'address' => array(
					'mode'   => 'prefix',
					'prefix' => 'de',
				),
			)
		);
		$editions->update( $person, 'de', array( 'content_policy' => 'fallback' ) );
		$editions->create(
			$person,
			array(
				'id'          => 'fr',
				'language'    => 'fr',
				'locale'      => 'fr_FR',
				'name'        => 'French',
				'native_name' => 'Français',
			)
		);

		if ( $untranslated ) {
			// A live language without any content of its own: its home and
			// posts page show the English ones in place.
			$editions->create(
				$person,
				array(
					'id'             => 'nl',
					'language'       => 'nl',
					'locale'         => 'nl_NL',
					'name'           => 'Dutch',
					'native_name'    => 'Nederlands',
					'content_policy' => 'fallback',
				)
			);
			$editions->launch( $person, 'nl' );
		}

		$this->terms();
		$this->synced_pattern();
		$this->pages();
		$this->posts();
		$this->products();
		$this->images();

		$settings = new SettingsService();
		$settings->update(
			$person,
			array(
				'bases' => array(
					'de' => array(
						'taxonomies' => array(
							'category' => 'kategorie',
							'post_tag' => 't',
						),
						'post_types' => array( 'product' => 'produkte' ),
					),
				),
			)
		);
		$settings->update(
			$person,
			array(
				'bases' => array(
					'de' => array(
						'taxonomies' => array(
							'category' => 'c',
							'post_tag' => 't',
						),
						'post_types' => array( 'product' => 'produkte' ),
					),
				),
			)
		);

		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->ids['home'] );
		update_option( 'page_for_posts', $this->ids['blog'] );
		update_option( 'blogname', 'Kitchen and Garden Notes' );
		update_option( 'blogdescription', 'Notes from a fictional kitchen and garden' );
		( new SiteTextsService() )->update(
			$person,
			'de',
			array(
				'texts' => array(
					'blogname'        => 'Küchen- und Gartennotizen',
					'blogdescription' => 'Notizen aus einer erfundenen Küche und einem Garten',
				),
			)
		);

		if ( 'classic' === $theme ) {
			$this->classic_theme_parts( $untranslated );
		} else {
			$this->header_template_part();
			$this->footer_template_part( $untranslated );
		}

		// The language switcher, as the setup adds it: in the header (block
		// theme) or at the end of the primary menu and its German version.
		( new PlacementService() )->place( $person, 'classic' === $theme ? 'menu' : 'header' );

		// What the links in content lead to, resolved as the background work would, so pages map them.
		( new LinkIndex() )->run_to_end();

		return $this->manifest( $theme, $untranslated );
	}

	/**
	 * Categories and tags, linked as translations.
	 */
	private function terms(): void {
		$pairs = array(
			array( 'category', 'baking', 'Baking', 'baking', 'backen', 'Backen', 'backen' ),
			array( 'category', 'garden', 'Garden', 'garden', 'garten', 'Garten', 'garten' ),
			array( 'category', 'bokashi', 'Bokashi', 'bokashi', 'bokashi_de', 'Bokashi', 'bokashi' ),
			array( 'post_tag', 'beds', 'Beds', 'beds', 'beete', 'Beete', 'beete' ),
			array( 'category', 'preserving', 'Preserving', 'preserving', 'einmachen', 'Einmachen', 'einmachen' ),
		);

		foreach ( $pairs as list( $taxonomy, $en_key, $en_name, $en_slug, $de_key, $de_name, $de_slug ) ) {
			$this->ids[ $en_key ] = $this->term( 'en', $taxonomy, $en_name, $en_slug );
			$this->ids[ $de_key ] = $this->term( 'de', $taxonomy, $de_name, $de_slug );
			$this->link( 'term', $this->ids[ $en_key ], $this->ids[ $de_key ] );
		}
	}

	/**
	 * Pages: front pages, posts pages and an About page with a child page.
	 */
	private function pages(): void {
		$this->ids['home']       = $this->post( 'en', 'page', 'Home', 'home', 'Welcome to a fictional journal about baking and gardening, written for testing.' );
		$this->ids['startseite'] = $this->post( 'de', 'page', 'Startseite', 'startseite', 'Willkommen in einem erfundenen Tagebuch über Backen und Gärtnern, geschrieben zum Testen.' );
		$this->ids['blog']       = $this->post( 'en', 'page', 'Journal', 'blog' );
		$this->ids['blog_de']    = $this->post( 'de', 'page', 'Tagebuch', 'blog' );
		$this->ids['about']      = $this->post( 'en', 'page', 'About this journal', 'about', 'Who writes here and why.', array( 'post_content' => $this->paragraph( 'Who writes here and why.' ) . $this->pattern_reference() ) );
		$this->ids['ueber_uns']  = $this->post( 'de', 'page', 'Über dieses Tagebuch', 'ueber-uns', 'Wer hier schreibt und warum.', array( 'post_content' => $this->paragraph( 'Wer hier schreibt und warum.' ) . $this->pattern_reference() ) );
		$this->ids['team']       = $this->post(
			'en',
			'page',
			'The garden team',
			'team',
			'',
			array(
				'post_parent'  => $this->ids['about'],
				'post_content' => $this->paragraph( 'Three people and a wheelbarrow.' ) . $this->show_in( array( 'de' ), 'Legal note for German readers: this team is fictional.' ),
			)
		);
		$this->ids['team_de']    = $this->post(
			'de',
			'page',
			'Das Gartenteam',
			'team',
			'',
			array(
				'post_parent'  => $this->ids['ueber_uns'],
				'post_content' => $this->paragraph( 'Drei Leute und eine Schubkarre.' ) . $this->show_in( array( 'de' ), 'Rechtlicher Hinweis: Dieses Team ist erfunden.' ),
			)
		);

		// Only an unpublished German draft, and a page only in English.
		$this->ids['seasons']      = $this->post( 'en', 'page', 'Seasons in the garden', 'seasons', 'What grows when.' );
		$this->ids['jahreszeiten'] = $this->post( 'de', 'page', 'Jahreszeiten im Garten', 'jahreszeiten', 'Was wann wächst.', array( 'post_status' => 'draft' ) );
		$this->ids['garden_club']  = $this->post( 'en', 'page', 'The garden club', 'garden-club', 'Tuesdays at the allotment.' );

		$this->link( 'post', $this->ids['home'], $this->ids['startseite'] );
		$this->link( 'post', $this->ids['seasons'], $this->ids['jahreszeiten'] );
		$this->link( 'post', $this->ids['blog'], $this->ids['blog_de'] );
		$this->link( 'post', $this->ids['about'], $this->ids['ueber_uns'] );
		$this->link( 'post', $this->ids['team'], $this->ids['team_de'] );
	}

	/**
	 * Posts in both languages, most of them linked, enough for pagination.
	 */
	private function posts(): void {
		$posts = array(
			array( 'rye-bread', 'Rye bread with a slow starter', 'baking', 'roggenbrot', 'Roggenbrot mit langsamem Sauerteig', 'backen' ),
			array( 'plum-cake', 'Plum cake for a rainy Sunday', 'baking', 'pflaumenkuchen', 'Pflaumenkuchen für einen verregneten Sonntag', 'backen' ),
			array( 'planting-garlic', 'Planting garlic in October', 'garden', 'knoblauch-pflanzen', 'Knoblauch im Oktober pflanzen', 'garten' ),
			array( 'tomatoes', 'Tomatoes from seed', 'garden', 'tomatoes', 'Tomaten aus Samen', 'garten' ),
			array( 'bokashi-bucket', 'Starting a bokashi bucket', 'bokashi', 'bokashi-eimer', 'Einen Bokashi-Eimer ansetzen', 'bokashi_de' ),
			array( 'compost-in-winter', 'Compost in winter', 'garden', 'kompost-im-winter', 'Kompost im Winter', 'garten' ),
			array( 'sourdough-crackers', 'Sourdough crackers', 'baking', 'sauerteig-cracker', 'Sauerteig-Cracker', 'backen' ),
			array( 'mulching-beds', 'Mulching the beds', 'garden', 'beete-mulchen', 'Die Beete mulchen', 'garten' ),
			array( 'apple-crumble', 'Apple crumble with oats', 'baking', 'apfelcrumble', 'Apfelcrumble mit Haferflocken', 'backen' ),
			array( 'seed-swap', 'Notes from the seed swap', 'garden', 'saatgut-tausch', 'Notizen vom Saatguttausch', 'garten' ),
			array( 'herb-spiral', 'Building a herb spiral', 'garden', 'kraeuterspirale', 'Eine Kräuterspirale bauen', 'garten' ),
			array( 'oat-biscuits', 'Oat biscuits for the shed', 'baking', 'haferkekse', 'Haferkekse für den Schuppen', 'backen' ),
			array( 'rhubarb-forcing', 'Forcing rhubarb under a bucket', 'garden', 'rhabarber-treiben', 'Rhabarber unter einem Eimer treiben', 'garten' ),
			array( 'focaccia', 'Focaccia with rosemary', 'baking', 'focaccia', 'Focaccia mit Rosmarin', 'backen' ),
			array( 'leaf-mould', 'Making leaf mould', 'garden', 'laubkompost', 'Laubkompost ansetzen', 'garten' ),
			array( 'scones', 'Scones on a Saturday', 'baking', 'scones', 'Scones am Samstag', 'backen' ),
			array( 'green-manure', 'Sowing green manure', 'garden', 'gruenduengung', 'Gründüngung säen', 'garten' ),
			array( 'cinnamon-buns', 'Cinnamon buns', 'baking', 'zimtschnecken', 'Zimtschnecken', 'backen' ),
			array( 'water-butt', 'Fitting a water butt', 'garden', 'regentonne', 'Eine Regentonne anschließen', 'garten' ),
			array( 'flatbread', 'Flatbread in a pan', 'baking', 'fladenbrot', 'Fladenbrot aus der Pfanne', 'backen' ),
			array( 'pruning-currants', 'Pruning currants', 'garden', 'johannisbeeren-schneiden', 'Johannisbeeren schneiden', 'garten' ),
		);

		foreach ( $posts as $index => list( $en_slug, $en_title, $en_category, $de_slug, $de_title, $de_category ) ) {
			$date    = sprintf( '2026-10-%02d 09:00:00', $index + 1 );
			$english = $this->post(
				'en',
				'post',
				$en_title,
				$en_slug,
				'A short fictional note: ' . strtolower( $en_title ) . '.',
				array(
					'post_date'     => $date,
					'post_category' => array( $this->ids[ $en_category ] ),
					'tags_input'    => 'garden' === $en_category ? array( $this->ids['beds'] ) : array(),
				)
			);
			$german  = $this->post(
				'de',
				'post',
				$de_title,
				$de_slug,
				'Eine kurze erfundene Notiz: ' . $de_title . '.',
				array(
					'post_date'     => $date,
					'post_category' => array( $this->ids[ $de_category ] ),
					'tags_input'    => 'garten' === $de_category ? array( $this->ids['beete'] ) : array(),
				)
			);

			$this->ids[ 'post_' . $en_slug ]    = $english;
			$this->ids[ 'post_de_' . $de_slug ] = $german;
			$this->link( 'post', $english, $german );
		}//end foreach

		$this->ids['post_allotment-notebook'] = $this->post(
			'en',
			'post',
			'A notebook for the allotment',
			'allotment-notebook',
			'One page per bed, one line per sowing.',
			array(
				'post_date'     => '2026-10-25 09:00:00',
				'post_category' => array( $this->ids['garden'] ),
			)
		);

		$this->ids['post_pickled-beans'] = $this->post(
			'en',
			'post',
			'Pickled green beans',
			'pickled-beans',
			'Blanch, pack, pour the brine.',
			array(
				'post_date'     => '2026-10-26 09:00:00',
				'post_category' => array( $this->ids['baking'], $this->ids['preserving'] ),
			)
		);

		$french = $this->post( 'fr', 'post', 'Pain de seigle au levain', 'pain-de-seigle', 'Nourrir le levain la veille au soir.', array( 'post_date' => '2026-10-01 09:00:00' ) );
		$this->link( 'post', $this->ids['post_rye-bread'], $french );

		// Links in content, as a translation copies them from its original: to a
		// post and a category of the other language that have a version in the
		// post's language, to the post's own language and to a page without a
		// version. Pages lead them to the post's language when they are served.
		$this->add_links( $this->ids['post_rye-bread'], self::CONTENT_LINKS['/rye-bread/'] );
		$this->add_links( $this->ids['post_de_roggenbrot'], self::CONTENT_LINKS['/de/roggenbrot/'] );
	}

	/**
	 * Add a paragraph with links to a post's content.
	 *
	 * @param int                  $post_id Post ID.
	 * @param array<string,string> $links   Address as written => where a visitor's link leads.
	 */
	private function add_links( int $post_id, array $links ): void {
		$anchors = array();

		foreach ( array_keys( $links ) as $index => $address ) {
			$anchors[] = '<a href="' . esc_url( $address ) . '">link ' . ( $index + 1 ) . '</a>';
		}

		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => get_post_field( 'post_content', $post_id ) . '<!-- wp:paragraph --><p>' . implode( ', ', $anchors ) . '</p><!-- /wp:paragraph -->',
			)
		);
	}

	/**
	 * Two products per language.
	 */
	private function products(): void {
		$this->ids['shears']       = $this->post( 'en', 'product', 'Garden shears', 'garden-shears', 'Sharp, light and fictional.' );
		$this->ids['gartenschere'] = $this->post( 'de', 'product', 'Gartenschere', 'gartenschere', 'Scharf, leicht und erfunden.' );
		$this->ids['can']          = $this->post( 'en', 'product', 'Watering can', 'watering-can', 'Ten litres with a long spout.' );
		$this->ids['giesskanne']   = $this->post( 'de', 'product', 'Gießkanne', 'giesskanne', 'Zehn Liter mit langem Ausguss.' );

		$this->link( 'post', $this->ids['shears'], $this->ids['gartenschere'] );
		$this->link( 'post', $this->ids['can'], $this->ids['giesskanne'] );
	}

	/**
	 * A primary menu with a German version, the same menu in a Navigation
	 * Menu widget, and footer widgets for Twenty Twenty-One. With
	 * `$untranslated`, a footer menu without a German version in a widget.
	 *
	 * @param bool $untranslated Whether to add the footer menu.
	 */
	private function classic_theme_parts( bool $untranslated ): void {
		$menu = wp_create_nav_menu( 'Primary' );

		if ( ! is_int( $menu ) ) {
			throw new RuntimeException( 'The primary menu could not be created: ' . $menu->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Seed script output.
		}

		$this->ids['menu']                  = $menu;
		$this->ids['menu_item_home']        = $this->menu_page( $menu, 'home' );
		$this->ids['menu_item_blog']        = $this->menu_page( $menu, 'blog' );
		$this->ids['menu_item_about']       = $this->menu_page( $menu, 'about' );
		$this->ids['menu_item_team']        = $this->menu_page( $menu, 'team', $this->ids['menu_item_about'] );
		$this->ids['menu_item_garden_club'] = $this->menu_page( $menu, 'garden_club' );
		$this->ids['menu_item_seasons']     = $this->menu_page( $menu, 'seasons', $this->ids['menu_item_garden_club'] );
		$this->ids['menu_item_products']    = (int) wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-title'  => 'Products',
				'menu-item-object' => 'product',
				'menu-item-type'   => 'post_type_archive',
				'menu-item-status' => 'publish',
			)
		);

		set_theme_mod( 'nav_menu_locations', array( 'primary' => $menu ) );

		// The German version: "The garden club" has no German page and is
		// left off, "Seasons" moves up and points to the German draft.
		$version                    = ( new MenuVersionService() )->translate( sitechorus_lab_person(), $menu, 'de' );
		$this->ids['menu_de']       = (int) $version['menu']['id'];
		$this->ids['menu_left_off'] = count( $version['items']['left_off'] );

		$menus = array(
			2              => array(
				'title'    => 'Explore',
				'nav_menu' => $menu,
			),
			'_multiwidget' => 1,
		);

		if ( $untranslated ) {
			$footer = wp_create_nav_menu( 'Footer' );

			if ( is_int( $footer ) ) {
				$this->ids['footer_menu'] = $footer;
				$this->menu_page( $footer, 'about' );
				$this->menu_page( $footer, 'garden_club' );
				$this->menu_page( $footer, 'seasons' );

				$menus[3] = array(
					'title'    => 'More',
					'nav_menu' => $footer,
				);
			}
		}

		update_option( 'widget_nav_menu', $menus );

		update_option(
			'widget_search',
			array(
				2              => array( 'title' => '' ),
				'_multiwidget' => 1,
			)
		);
		update_option(
			'widget_recent-posts',
			array(
				2              => array(
					'title'  => '',
					'number' => 5,
				),
				'_multiwidget' => 1,
			)
		);
		update_option(
			'widget_categories',
			array(
				2              => array(
					'title'        => '',
					'count'        => 0,
					'hierarchical' => 0,
					'dropdown'     => 0,
				),
				'_multiwidget' => 1,
			)
		);
		update_option(
			'widget_archives',
			array(
				2              => array(
					'title'    => '',
					'count'    => 0,
					'dropdown' => 0,
				),
				'_multiwidget' => 1,
			)
		);
		update_option(
			'widget_text',
			array(
				2              => array(
					'title'  => '',
					'text'   => self::FOOTER_SWITCHER,
					'filter' => false,
					'visual' => false,
				),
				'_multiwidget' => 1,
			)
		);
		update_option(
			'sidebars_widgets',
			array(
				'wp_inactive_widgets' => array(),
				'sidebar-1'           => array_merge( array( 'search-2', 'nav_menu-2' ), $untranslated ? array( 'nav_menu-3' ) : array(), array( 'recent-posts-2', 'categories-2', 'archives-2', 'text-2' ) ),
				'array_version'       => 3,
			)
		);
	}

	/**
	 * A menu item for a page of the fixtures.
	 *
	 * @param int    $menu        Menu ID.
	 * @param string $page        Fixture name of the page.
	 * @param int    $parent_item Parent item ID.
	 * @return int
	 */
	private function menu_page( int $menu, string $page, int $parent_item = 0 ): int {
		$item = wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-object-id' => $this->ids[ $page ],
				'menu-item-object'    => 'page',
				'menu-item-type'      => 'post_type',
				'menu-item-status'    => 'publish',
				'menu-item-parent-id' => $parent_item,
			)
		);

		if ( ! is_int( $item ) ) {
			throw new RuntimeException( 'The menu item for ' . $page . ' could not be created.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Seed script output.
		}

		return $item;
	}

	/**
	 * What the crawl checks and the bench needs.
	 *
	 * @param string $theme        Theme variant.
	 * @param bool   $untranslated Whether menus without a German version were added.
	 * @return array<string,mixed>
	 */
	private function manifest( string $theme, bool $untranslated ): array {
		$german_title = 'Küchen- und Gartennotizen';

		return array(
			'theme'         => $theme,
			'start'         => array( '/', '/de/', '/wp-sitemap.xml' ),
			'fixtures'      => array( '/about/team/', '/de/ueber-uns/team/', '/products/', '/de/produkte/', '/de/t/beete/', '/de/page/2/', '/page/2/', '/?s=bread', '/de/?s=brot' ),
			'shared_slugs'  => array(
				array(
					'/tomatoes/'    => 'Tomatoes from seed',
					'/de/tomatoes/' => 'Tomaten aus Samen',
				),
				array(
					'/blog/'    => 'Journal',
					'/de/blog/' => 'Tagebuch',
				),
				array(
					'/about/team/'        => 'The garden team',
					'/de/ueber-uns/team/' => 'Das Gartenteam',
				),
				array(
					'/category/bokashi/' => 'Starting a bokashi bucket',
					'/de/c/bokashi/'     => 'Einen Bokashi-Eimer ansetzen',
				),
			),
			'translated'    => array(
				'prefix'     => '/de/',
				'main_bases' => array( 'category', 'tag', 'product', 'products' ),
				// Twenty Twenty-Five links to no archive; the classic menu links to the product archive.
				'must_link'  => array_merge( array( '/de/produkte/gartenschere/', '/de/c/garten/', '/de/t/beete/' ), 'classic' === $theme ? array( '/de/produkte/' ) : array() ),
			),
			'redirects'     => array(
				'/deutsch/'                 => '/de/',
				'/deutsch/roggenbrot/'      => '/de/roggenbrot/',
				'/de/kategorie/garten/'     => '/de/c/garten/',
				'/de/category/garten/'      => '/de/c/garten/',
				'/de/tag/beete/'            => '/de/t/beete/',
				'/de/products/'             => '/de/produkte/',
				'/de/product/gartenschere/' => '/de/produkte/gartenschere/',
			),
			'hidden'        => array( '/fr/' ),
			'fallback'      => array(
				// German shows English originals without a published German version, one per group, at their own address.
				'listings'      => array( '/de/blog/', '/de/blog/page/2/' ),
				'groups'        => $this->post_groups(),
				'stand_ins'     => array( '/allotment-notebook/', '/pickled-beans/' ),
				'term_archives' => array(
					'/de/c/garten/' => array( '/allotment-notebook/' ),
					'/de/c/backen/' => array( '/pickled-beans/' ),
				),
			),
			'term_archives' => array( '/category/baking/', '/category/garden/', '/category/bokashi/', '/tag/beds/', '/de/c/backen/', '/de/c/garten/', '/de/c/bokashi/', '/de/t/beete/' ),
			'texts'         => array_merge_recursive(
				array(
					// The site title in each language, on pages and in feeds.
					'/'         => array( 'Kitchen and Garden Notes' ),
					'/de/'      => array( $german_title ),
					'/de/feed/' => array( $german_title ),
					'/de/blog/' => array( $german_title ),
				),
				array(
					// The German texts of a featured image, else its English ones.
					'/tomatoes/'          => array( 'Tomato seedlings on a windowsill' ),
					'/de/tomatoes/'       => array( 'Tomatensämlinge auf der Fensterbank' ),
					'/de/roggenbrot/'     => array( 'A dark rye loaf on a board' ),
					// The synced pattern in each language.
					'/about/'             => array( 'Sow little and often.' ),
					'/de/ueber-uns/'      => array( 'Wenig und oft säen.' ),
					// The "Show in languages" block for German shows on the German page only.
					'/de/ueber-uns/team/' => array( 'Rechtlicher Hinweis: Dieses Team ist erfunden.' ),
				),
				'block' === $theme ? array(
					// The header template part in each language.
					'/'             => array( 'A kitchen and garden journal' ),
					'/de/'          => array( 'Ein Küchen- und Gartentagebuch' ),
					'/de/c/garten/' => array( 'Ein Küchen- und Gartentagebuch' ),
				) : array(
					// Twenty Twenty-One shows the tagline in its header.
					'/de/' => array( 'Notizen aus einer erfundenen Küche und einem Garten' ),
				),
				// The image versions German pages show, and the images English pages show.
				array_map( static fn ( array $files ): array => $files['shows'], self::image_files( $theme ) )
			),
			'absent_texts'  => array_merge_recursive(
				array(
					'/'      => array( $german_title ),
					'/feed/' => array( $german_title ),
					'/de/'   => array( 'Kitchen and Garden Notes' ),
				),
				array(
					'/tomatoes/'     => array( 'Tomatensämlinge' ),
					'/de/tomatoes/'  => array( 'Tomato seedlings on a windowsill' ),
					'/about/'        => array( 'Wenig und oft säen.' ),
					'/de/ueber-uns/' => array( 'Sow little and often.' ),
					'/about/team/'   => array( 'Legal note for German readers', 'Rechtlicher Hinweis' ),
				),
				'block' === $theme ? array(
					'/'    => array( 'Ein Küchen- und Gartentagebuch' ),
					'/de/' => array( 'A kitchen and garden journal' ),
				) : array(),
				array_map( static fn ( array $files ): array => $files['absent'], self::image_files( $theme ) )
			),
			// Where the links in content lead visitors.
			'content_links' => array_map( 'array_values', self::CONTENT_LINKS ),
			'menus'         => $this->menu_expectations( $theme, $untranslated ),
			'switcher'      => $this->switcher_expectations( $untranslated ),
			'seo'           => $this->search_engine_expectations( $untranslated ),
			'ids'           => $this->ids,
		);
	}

	/**
	 * What the crawl expects search engines to be told, from the fixtures:
	 * each live language's sitemap entries (its published posts, pages and
	 * products, its terms with posts of their own, its authors), the pages
	 * that must be `noindex` (an archive without posts of its own and, on
	 * the crawl lab, the Dutch home and posts page showing the English ones
	 * in place), the hreflang sets of some pages (empty where none may be
	 * printed), the hidden language's addresses (404 for visitors) and the
	 * language `x-default` points into.
	 *
	 * @param bool $untranslated Whether the Dutch language was added (crawl lab).
	 * @return array<string,mixed>
	 */
	private function search_engine_expectations( bool $untranslated ): array {
		$path  = static function ( $url ): string {
			$path  = (string) wp_parse_url( (string) $url, PHP_URL_PATH );
			$query = wp_parse_url( (string) $url, PHP_URL_QUERY );

			return ( '' === $path ? '/' : $path ) . ( is_string( $query ) ? '?' . $query : '' );
		};
		$posts = array(
			'en' => array( 'home', 'blog', 'about', 'team', 'seasons', 'garden_club', 'shears', 'can', 'post_allotment-notebook', 'post_pickled-beans' ),
			'de' => array( 'startseite', 'blog_de', 'ueber_uns', 'team_de', 'gartenschere', 'giesskanne' ),
		);
		$terms = array(
			'en' => array( 'baking', 'garden', 'bokashi', 'beds', 'preserving' ),
			// Einmachen lists only an English original, so it has no posts of its own.
			'de' => array( 'backen', 'garten', 'bokashi_de', 'beete' ),
		);
		$author = (string) get_the_author_meta( 'user_nicename', 1 );

		foreach ( array_keys( $this->ids ) as $key ) {
			if ( str_starts_with( $key, 'post_de_' ) ) {
				$posts['de'][] = $key;
			} elseif ( str_starts_with( $key, 'post_' ) && ! in_array( $key, $posts['en'], true ) ) {
				$posts['en'][] = $key;
			}
		}

		$sitemaps = array();

		foreach ( array( 'en', 'de' ) as $edition ) {
			$entries = array_map( fn ( string $key ): string => $path( get_permalink( $this->ids[ $key ] ) ), $posts[ $edition ] );
			$entries = array_merge( $entries, array_map( fn ( string $key ): string => $path( get_term_link( $this->ids[ $key ] ) ), $terms[ $edition ] ) );
			$prefix  = 'en' === $edition ? '/' : '/' . $edition . '/';

			$entries[] = $prefix . 'author/' . $author . '/';
			sort( $entries );

			$sitemaps[ $prefix . 'wp-sitemap.xml' ] = array_values( array_unique( $entries ) );
		}

		if ( $untranslated ) {
			// Dutch has no posts, pages or terms of its own.
			$sitemaps['/nl/wp-sitemap.xml'] = array();
		}

		return array(
			'sitemaps'  => $sitemaps,
			'noindex'   => array_merge( array( '/de/c/einmachen/' ), $untranslated ? array( '/nl/', '/nl/blog/' ) : array() ),
			'hreflang'  => array(
				'/tomatoes/'               => array(
					'en' => '/tomatoes/',
					'de' => '/de/tomatoes/',
				),
				'/de/ueber-uns/team/'      => array(
					'en' => '/about/team/',
					'de' => '/de/ueber-uns/team/',
				),
				'/'                        => array(
					'en' => '/',
					'de' => '/de/',
				),
				'/de/blog/'                => array(
					'en' => '/blog/',
					'de' => '/de/blog/',
				),
				'/de/c/garten/'            => array(
					'en' => '/category/garden/',
					'de' => '/de/c/garten/',
				),
				'/products/'               => array(
					'en' => '/products/',
					'de' => '/de/produkte/',
				),
				'/de/produkte/'            => array(
					'en' => '/products/',
					'de' => '/de/produkte/',
				),
				// No indexable German version: the German category lists only an English original.
				'/category/preserving/'    => array(),
				'/allotment-notebook/'     => array(),
				'/de/blog/page/2/'         => array(),
				// The author has posts of their own in both languages.
				'/author/' . $author . '/' => array(
					'en' => '/author/' . $author . '/',
					'de' => '/de/author/' . $author . '/',
				),
				'/de/?s=brot'              => array(),
				'/2026/10/'                => array(),
			),
			'canonical' => array(
				'/de/blog/page/2/' => '/de/blog/page/2/',
				'/de/c/garten/'    => '/de/c/garten/',
				'/tomatoes/'       => '/tomatoes/',
				// WordPress serves a static front page under /page/2/ and gives it its own canonical address.
				'/page/2/'         => '/2/',
				'/de/page/2/'      => '/de/2/',
			),
			'hidden'    => array( '/fr/', '/fr/pain-de-seigle/', '/fr/wp-sitemap.xml' ),
			'x_default' => 'en',
			'robots'    => array_merge( array( '/wp-sitemap.xml', '/de/wp-sitemap.xml' ), $untranslated ? array( '/nl/wp-sitemap.xml' ) : array() ),
		);
	}

	/**
	 * What the crawl expects of menus and navigation blocks: on German pages
	 * every menu link points into German or to an English stand-in, never to
	 * the German draft; the German version (classic theme) or the German
	 * navigation post (block theme) is shown.
	 *
	 * @param string $theme        Theme variant.
	 * @param bool   $untranslated Whether menus without a German version were added.
	 * @return array<string,mixed>
	 */
	private function menu_expectations( string $theme, bool $untranslated ): array {
		$draft = $this->ids['jahreszeiten'];

		$expectations = array(
			// English originals German menus may show: a German draft's original and an English-only page.
			'stand_ins'    => array( '/seasons/', '/garden-club/' ),
			'drafts'       => array( '/de/jahreszeiten/', '/?page_id=' . $draft, '/de/?page_id=' . $draft ),
			'german_links' => array( '/de/', '/de/blog/', '/de/ueber-uns/', '/de/ueber-uns/team/', '/seasons/' ),
			'german_texts' => array(),
			'main_items'   => array(),
			'german_items' => array(),
		);

		if ( 'classic' === $theme ) {
			// German pages show the German version's items, never the main menu's.
			$main    = wp_get_nav_menu_items( $this->ids['menu'] );
			$version = wp_get_nav_menu_items( $this->ids['menu_de'] );

			// The language switcher's item shows as one item per language; checks/switcher.php checks it.
			$ordinary = static fn ( $items ): array => array_values( array_map( static fn ( $item ): int => (int) $item->ID, array_filter( is_array( $items ) ? $items : array(), static fn ( $item ): bool => ! MenuItem::is_switcher( $item ) ) ) );

			$expectations['main_items']   = $ordinary( $main );
			$expectations['german_items'] = $ordinary( $version );
		} else {
			$expectations['german_texts'] = array( 'Startseite', 'Das Gartenteam', 'Der Gartenverein' );
		}

		if ( $untranslated ) {
			// A menu without a German version links to the German page, and to English originals.
			$expectations['german_links'][] = '/garden-club/';
			$expectations['german_texts'][] = 'Über dieses Tagebuch';
		}

		return $expectations;
	}

	/**
	 * Where the switcher's links lead on some pages, by language: the
	 * version, or the language's home when the version is a draft or
	 * missing. Every page shows the switcher; the hidden French is never
	 * in it.
	 *
	 * @param bool $untranslated Whether the Dutch language was added (crawl lab).
	 * @return array<string,mixed>
	 */
	private function switcher_expectations( bool $untranslated ): array {
		$dutch = $untranslated ? array( 'nl' => '/nl/' ) : array();

		return array(
			'languages' => array_merge( array( 'en', 'de' ), array_keys( $dutch ) ),
			'pages'     => array(
				'/tomatoes/'          => array( 'de' => '/de/tomatoes/' ) + $dutch,
				'/de/tomatoes/'       => array( 'en' => '/tomatoes/' ) + $dutch,
				'/about/team/'        => array( 'de' => '/de/ueber-uns/team/' ),
				'/de/ueber-uns/team/' => array( 'en' => '/about/team/' ),
				// The German version is a draft, and the club has none: the German home.
				'/seasons/'           => array( 'de' => '/de/' ),
				'/garden-club/'       => array( 'de' => '/de/' ),
				'/de/'                => array( 'en' => '/' ),
			),
		);
	}

	/**
	 * A synced pattern with a German translation. The About pages of both
	 * languages refer to the English pattern, as a copied page would; German
	 * pages show its German member.
	 */
	private function synced_pattern(): void {
		$this->ids['pattern']    = $this->post( 'en', 'wp_block', 'Garden rule', 'garden-rule', 'Sow little and often.' );
		$this->ids['pattern_de'] = $this->post( 'de', 'wp_block', 'Gartenregel', 'garden-rule', 'Wenig und oft säen.' );
		$this->link( 'post', $this->ids['pattern'], $this->ids['pattern_de'] );
	}

	/**
	 * The block that shows the synced pattern.
	 *
	 * @return string
	 */
	private function pattern_reference(): string {
		return '<!-- wp:block {"ref":' . $this->ids['pattern'] . '} /-->';
	}

	/**
	 * A paragraph block.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private function paragraph( string $text ): string {
		return '<!-- wp:paragraph --><p>' . esc_html( $text ) . '</p><!-- /wp:paragraph -->';
	}

	/**
	 * A "Show in languages" block (`sitechorus/show-in`) around a paragraph,
	 * shown only on pages in those languages.
	 *
	 * @param string[] $editions Edition IDs.
	 * @param string   $text     The paragraph's text.
	 * @return string
	 */
	private function show_in( array $editions, string $text ): string {
		return '<!-- wp:sitechorus/show-in ' . wp_json_encode( array( 'editions' => $editions ) ) . ' -->' . $this->paragraph( $text ) . '<!-- /wp:sitechorus/show-in -->';
	}

	/**
	 * Images with their sizes, and German image versions of those with
	 * words in them (English is the main language):
	 *
	 * - featured images: the tomato posts share an image with German texts
	 *   and a German version, the rye bread posts one without German texts
	 *   (German pages show its English texts) and with a German version;
	 *   the compost posts one without a version, so the German tag archive
	 *   lists images with and without a version;
	 * - the site's logo and icon, each with a German version;
	 * - in the content of the rye bread posts, an image with a German
	 *   version found by its `wp-image-<id>` class and one found by its
	 *   address (`IMAGE_VERSIONS` lists what German pages show instead).
	 */
	private function images(): void {
		$person = sitechorus_lab_person();
		$texts  = new MediaTextsService();

		$this->ids['image_tomatoes']    = $this->image( 'tomato-seedlings', 'Tomato seedlings', 'Tomato seedlings on a windowsill', 'Seedlings in March.', array( 200, 60, 40 ) );
		$this->ids['image_tomatoes_de'] = $this->image( 'tomatensaemlinge', 'Tomatensämlinge', '', '', array( 160, 40, 30 ) );
		$this->ids['image_bread']       = $this->image( 'rye-loaf', 'Rye loaf', 'A dark rye loaf on a board', 'Baked on Sunday.', array( 120, 80, 50 ) );
		$this->ids['image_bread_de']    = $this->image( 'roggenbrot-laib', 'Roggenbrotlaib', '', '', array( 100, 60, 40 ) );
		$this->ids['image_compost']     = $this->image( 'compost-heap', 'Compost heap', 'A compost heap under a tarpaulin', '', array( 90, 70, 40 ) );
		$this->ids['image_starter']     = $this->image( 'starter-chart', 'Starter chart', 'Feeding times of a rye starter', '', array( 230, 210, 170 ) );
		$this->ids['image_starter_de']  = $this->image( 'sauerteig-grafik', 'Sauerteig-Grafik', '', '', array( 210, 190, 150 ) );
		$this->ids['image_timeline']    = $this->image( 'bread-timeline', 'Bread timeline', 'A day of baking rye bread', '', array( 240, 230, 200 ), 1600, 900 );
		$this->ids['image_timeline_de'] = $this->image( 'brot-zeitplan', 'Brot-Zeitplan', '', '', array( 220, 210, 180 ), 1600, 900 );
		$this->ids['logo']              = $this->image( 'garden-notes-logo', 'Kitchen and Garden Notes logo', 'Kitchen and Garden Notes', '', array( 40, 90, 60 ), 600, 200 );
		$this->ids['logo_de']           = $this->image( 'gartennotizen-logo', 'Gartennotizen-Logo', '', '', array( 40, 80, 50 ), 600, 200 );
		$this->ids['icon']              = $this->image( 'garden-notes-icon', 'Kitchen and Garden Notes icon', '', '', array( 40, 90, 60 ), 512, 512, true );
		$this->ids['icon_de']           = $this->image( 'gartennotizen-icon', 'Gartennotizen-Icon', '', '', array( 40, 80, 50 ), 512, 512, true );

		$texts->update(
			$person,
			$this->ids['image_tomatoes'],
			'de',
			array(
				'alt'     => 'Tomatensämlinge auf der Fensterbank',
				'caption' => 'Sämlinge im März.',
			)
		);
		$texts->update( $person, $this->ids['logo'], 'de', array( 'alt' => 'Küchen- und Gartennotizen' ) );
		$texts->update( $person, $this->ids['image_starter'], 'de', array( 'alt' => 'Fütterungszeiten eines Roggensauerteigs' ) );
		$texts->update( $person, $this->ids['image_timeline'], 'de', array( 'alt' => 'Ein Backtag für Roggenbrot' ) );

		$versions = new MediaVersionsService();

		foreach ( array( 'image_tomatoes', 'image_bread', 'image_starter', 'image_timeline', 'logo', 'icon' ) as $key ) {
			$versions->set( $person, $this->ids[ $key ], 'de', $this->ids[ $key . '_de' ] );
		}

		set_post_thumbnail( $this->ids['post_tomatoes'], $this->ids['image_tomatoes'] );
		set_post_thumbnail( $this->ids['post_de_tomatoes'], $this->ids['image_tomatoes'] );
		set_post_thumbnail( $this->ids['post_rye-bread'], $this->ids['image_bread'] );
		set_post_thumbnail( $this->ids['post_de_roggenbrot'], $this->ids['image_bread'] );
		set_post_thumbnail( $this->ids['post_compost-in-winter'], $this->ids['image_compost'] );
		set_post_thumbnail( $this->ids['post_de_kompost-im-winter'], $this->ids['image_compost'] );

		set_theme_mod( 'custom_logo', $this->ids['logo'] );
		update_option( 'site_logo', $this->ids['logo'] );
		update_option( 'site_icon', $this->ids['icon'] );

		// The rye bread posts' images in content: one by its class, one written as an address.
		foreach ( array( 'post_rye-bread', 'post_de_roggenbrot' ) as $key ) {
			$content = (string) get_post_field( 'post_content', $this->ids[ $key ] );
			$starter = wp_get_attachment_image_url( $this->ids['image_starter'], 'medium_large' );
			$address = wp_get_attachment_image_url( $this->ids['image_timeline'], 'medium' );

			wp_update_post(
				wp_slash(
					array(
						'ID'           => $this->ids[ $key ],
						'post_content' => $content
							. '<!-- wp:image {"id":' . $this->ids['image_starter'] . ',"sizeSlug":"medium_large"} --><figure class="wp-block-image size-medium_large"><img src="' . esc_url( (string) $starter ) . '" alt="" class="wp-image-' . $this->ids['image_starter'] . '"/></figure><!-- /wp:image -->'
							. '<!-- wp:html --><p><img src="' . esc_url( (string) $address ) . '" alt=""></p><!-- /wp:html -->',
					)
				)
			);
		}
	}

	/**
	 * An image attachment with its sizes: generated PNGs of one colour in
	 * the uploads directory, the full size and WordPress's default sizes
	 * (and the site icon's for an icon), with the metadata
	 * `wp_generate_attachment_metadata()` would store. Written without an
	 * image library, so the fixture is the same on every PHP build.
	 *
	 * @param string $name    File name without extension.
	 * @param string $title   Title.
	 * @param string $alt     Alternative text.
	 * @param string $caption Caption.
	 * @param array  $color   Red, green and blue.
	 * @phpstan-param array{0:int,1:int,2:int} $color
	 * @param int    $width   Width of the full size.
	 * @param int    $height  Height of the full size.
	 * @param bool   $icon    Whether it is a site icon, with the icon's sizes.
	 * @return int
	 */
	private function image( string $name, string $title, string $alt, string $caption, array $color, int $width = 1200, int $height = 800, bool $icon = false ): int {
		$upload = wp_upload_bits( $name . '.png', null, self::png( $width, $height, $color ) );

		if ( '' !== (string) $upload['error'] ) {
			throw new RuntimeException( 'The image ' . $name . ' could not be stored: ' . $upload['error'] ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Seed script output.
		}

		$id = wp_insert_attachment(
			array(
				'post_mime_type' => 'image/png',
				'post_title'     => $title,
				'post_excerpt'   => $caption,
				'post_status'    => 'inherit',
			),
			$upload['file'],
			0,
			true
		);

		if ( ! is_int( $id ) ) {
			throw new RuntimeException( 'The image ' . $name . ' could not be created: ' . $id->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Seed script output.
		}

		$sizes = array(
			'thumbnail'    => array( 150, 150, true ),
			'medium'       => array( 300, 300, false ),
			'medium_large' => array( 768, 0, false ),
			'large'        => array( 1024, 1024, false ),
		);

		if ( $icon ) {
			foreach ( array( 270, 192, 180, 32 ) as $side ) {
				$sizes[ 'site_icon-' . $side ] = array( $side, $side, true );
			}
		}

		$base = pathinfo( $upload['file'], PATHINFO_FILENAME );
		$meta = array(
			'width'    => $width,
			'height'   => $height,
			'file'     => _wp_relative_upload_path( $upload['file'] ),
			'filesize' => (int) filesize( $upload['file'] ),
			'sizes'    => array(),
		);

		foreach ( $sizes as $size => list( $max_width, $max_height, $crop ) ) {
			$fits = $crop ? array( $max_width, $max_height ) : wp_constrain_dimensions( $width, $height, $max_width, $max_height );

			if ( $fits[0] >= $width && $fits[1] >= $height ) {
				continue;
			}

			$file = $base . '-' . $fits[0] . 'x' . $fits[1] . '.png';
			$path = dirname( $upload['file'] ) . '/' . $file;

			file_put_contents( $path, self::png( (int) $fits[0], (int) $fits[1], $color ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed script: writes the image's sizes next to it.

			$meta['sizes'][ $size ] = array(
				'file'      => $file,
				'width'     => (int) $fits[0],
				'height'    => (int) $fits[1],
				'mime-type' => 'image/png',
				'filesize'  => (int) filesize( $path ),
			);
		}//end foreach

		wp_update_attachment_metadata( $id, $meta );

		if ( '' !== $alt ) {
			update_post_meta( $id, '_wp_attachment_image_alt', $alt );
		}

		return $id;
	}

	/**
	 * A PNG of one colour, made without an image library.
	 *
	 * @param int   $width  Width.
	 * @param int   $height Height.
	 * @param array $color  Red, green and blue.
	 * @phpstan-param array{0:int,1:int,2:int} $color
	 * @return string
	 */
	private static function png( int $width, int $height, array $color ): string {
		$chunk = static fn ( string $type, string $data ): string => pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );
		$row   = "\0" . str_repeat( pack( 'C3', $color[0], $color[1], $color[2] ), $width );

		return "\x89PNG\r\n\x1a\n"
			. $chunk( 'IHDR', pack( 'NNCCCCC', $width, $height, 8, 2, 0, 0, 0 ) )
			. $chunk( 'IDAT', (string) gzcompress( str_repeat( $row, $height ), 6 ) )
			. $chunk( 'IEND', '' );
	}

	/**
	 * The block theme's header, customised in English (as the Site Editor
	 * saves it) with a German translation made by copy. Both keep the slug
	 * `header` and the theme, so German pages show the German header. The
	 * header shows a navigation post; its German translation, made by copy,
	 * points to the German pages and has German labels.
	 */
	private function header_template_part(): void {
		$navigation = $this->post(
			'en',
			'wp_navigation',
			'Main navigation',
			'main-navigation',
			'',
			array(
				'post_content' => $this->navigation_link( 'home', 'Home' )
					. $this->navigation_link( 'blog', 'Journal' )
					. $this->navigation_link( 'about', 'About', $this->navigation_link( 'team', 'The garden team' ) )
					. $this->navigation_link( 'garden_club', 'The garden club', $this->navigation_link( 'seasons', 'Seasons' ) ),
			)
		);

		$copy = ( new PostCopier() )->copy( sitechorus_lab_person(), $navigation, 'de', 'publish' );

		$this->ids['navigation']    = $navigation;
		$this->ids['navigation_de'] = (int) $copy['post_id'];

		wp_update_post(
			wp_slash(
				array(
					'ID'           => $this->ids['navigation_de'],
					'post_title'   => 'Hauptnavigation',
					'post_content' => $this->relabelled(
						(string) get_post_field( 'post_content', $this->ids['navigation_de'] ),
						array(
							'Home'            => 'Startseite',
							'Journal'         => 'Tagebuch',
							'About'           => 'Über uns',
							'The garden team' => 'Das Gartenteam',
							'The garden club' => 'Der Gartenverein',
							'Seasons'         => 'Jahreszeiten',
						)
					),
				)
			)
		);

		$header  = '<!-- wp:group {"align":"wide","layout":{"type":"flex","flexWrap":"nowrap","justifyContent":"space-between"}} --><div class="wp-block-group alignwide"><!-- wp:site-logo {"width":90} /--><!-- wp:site-title {"level":0} /-->'
			. '<!-- wp:navigation {"ref":' . $navigation . ',"overlayMenu":"never"} /--></div><!-- /wp:group -->';
		$english = $this->template_part( 'header', 'Header', $header . $this->paragraph( 'A kitchen and garden journal' ) );

		$copy   = ( new PostCopier() )->copy( sitechorus_lab_person(), $english, 'de', 'publish' );
		$german = (int) $copy['post_id'];

		wp_update_post(
			wp_slash(
				array(
					'ID'           => $german,
					'post_title'   => 'Kopfzeile',
					'post_content' => $header . $this->paragraph( 'Ein Küchen- und Gartentagebuch' ),
				)
			)
		);

		$this->ids['header']    = $english;
		$this->ids['header_de'] = $german;
	}

	/**
	 * A footer, only in English: the theme's footer and the title-named
	 * switcher; for the crawl lab, a navigation post that has no German
	 * translation in place of the theme's footer, so German pages map its
	 * links.
	 *
	 * @param bool $untranslated Whether to add the untranslated navigation.
	 */
	private function footer_template_part( bool $untranslated ): void {
		$switcher = '<!-- wp:shortcode -->' . self::FOOTER_SWITCHER . '<!-- /wp:shortcode -->';

		if ( ! $untranslated ) {
			$this->ids['footer'] = $this->template_part( 'footer', 'Footer', '<!-- wp:pattern {"slug":"twentytwentyfive/footer"} /-->' . $switcher );

			return;
		}

		$navigation = $this->post(
			'en',
			'wp_navigation',
			'Footer navigation',
			'footer-navigation',
			'',
			array(
				'post_content' => $this->navigation_link( 'about', 'About' )
					. $this->navigation_link( 'garden_club', 'The garden club' )
					. $this->navigation_link( 'seasons', 'Seasons' ),
			)
		);

		$this->ids['footer_navigation'] = $navigation;
		$this->ids['footer']            = $this->template_part( 'footer', 'Footer', '<!-- wp:navigation {"ref":' . $navigation . ',"overlayMenu":"never"} /-->' . $switcher );
	}

	/**
	 * A template part of the active theme in the main edition.
	 *
	 * @param string $slug    Slug and area.
	 * @param string $title   Title.
	 * @param string $content Blocks.
	 * @return int
	 */
	private function template_part( string $slug, string $title, string $content ): int {
		$theme = get_stylesheet();
		$part  = $this->post( 'en', 'wp_template_part', $title, $slug, '', array( 'post_content' => $content ) );

		wp_set_post_terms( $part, array( $theme ), 'wp_theme' );
		wp_set_post_terms( $part, array( $slug ), 'wp_template_part_area' );

		return $part;
	}

	/**
	 * A navigation link to a page of the fixtures, or a submenu with links.
	 *
	 * @param string $page  Fixture name of the page.
	 * @param string $label Label.
	 * @param string $inner Links of a submenu.
	 * @return string
	 */
	private function navigation_link( string $page, string $label, string $inner = '' ): string {
		$attributes = serialize_block_attributes(
			array(
				'label' => $label,
				'type'  => 'page',
				'id'    => $this->ids[ $page ],
				'url'   => get_permalink( $this->ids[ $page ] ),
				'kind'  => 'post-type',
			)
		);

		return '' === $inner
			? '<!-- wp:navigation-link ' . $attributes . ' /-->'
			: '<!-- wp:navigation-submenu ' . $attributes . ' -->' . $inner . '<!-- /wp:navigation-submenu -->';
	}

	/**
	 * Navigation blocks with other labels, as a translator would set them.
	 *
	 * @param string               $content Blocks.
	 * @param array<string,string> $labels  Old label => new label.
	 * @return string
	 */
	private function relabelled( string $content, array $labels ): string {
		$relabel = static function ( array $blocks ) use ( &$relabel, $labels ): array {
			foreach ( $blocks as $index => $block ) {
				if ( isset( $block['attrs']['label'], $labels[ $block['attrs']['label'] ] ) ) {
					$blocks[ $index ]['attrs']['label'] = $labels[ $block['attrs']['label'] ];
				}

				$blocks[ $index ]['innerBlocks'] = $relabel( $block['innerBlocks'] );
			}

			return $blocks;
		};

		return serialize_blocks( $relabel( parse_blocks( $content ) ) );
	}

	/**
	 * The addresses of each linked English and German post, so the crawl can
	 * check that a listing shows at most one of them.
	 *
	 * @return list<list<string>>
	 */
	private function post_groups(): array {
		$groups = array();

		foreach ( $this->ids as $key => $id ) {
			if ( ! str_starts_with( $key, 'post_de_' ) ) {
				continue;
			}

			$english = (int) ( get_post_meta( $id, '_sitechorus_source_id', true ) );

			if ( $english > 0 ) {
				$groups[] = array( '/' . get_post_field( 'post_name', $english ) . '/', '/de/' . get_post_field( 'post_name', $id ) . '/' );
			}
		}

		return $groups;
	}

	/**
	 * A published post in an edition.
	 *
	 * @param string              $edition Edition ID.
	 * @param string              $type    Post type.
	 * @param string              $title   Title.
	 * @param string              $slug    Slug.
	 * @param string              $text    One paragraph of content.
	 * @param array<string,mixed> $args    More fields.
	 * @return int
	 */
	private function post( string $edition, string $type, string $title, string $slug, string $text = '', array $args = array() ): int {
		$content = '' === $text ? '' : $this->paragraph( $text );

		$post_id = EditionContext::creating_in(
			$edition,
			static fn () => wp_insert_post(
				$args + array(
					'post_type'    => $type,
					'post_title'   => $title,
					'post_name'    => $slug,
					'post_content' => $content,
					'post_status'  => 'publish',
					'post_author'  => 1,
				),
				true
			)
		);

		if ( ! is_int( $post_id ) ) {
			throw new RuntimeException( 'The post ' . $slug . ' could not be created: ' . $post_id->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Seed script output.
		}

		return $post_id;
	}

	/**
	 * A term in an edition.
	 *
	 * @param string $edition  Edition ID.
	 * @param string $taxonomy Taxonomy.
	 * @param string $name     Name.
	 * @param string $slug     Slug.
	 * @return int
	 */
	private function term( string $edition, string $taxonomy, string $name, string $slug ): int {
		$term = EditionContext::creating_in( $edition, static fn () => wp_insert_term( $name, $taxonomy, array( 'slug' => $slug ) ) );

		if ( ! is_array( $term ) ) {
			throw new RuntimeException( 'The term ' . $name . ' could not be created: ' . $term->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Seed script output.
		}

		return (int) $term['term_id'];
	}

	/**
	 * Link two objects as translations.
	 *
	 * @param string $kind     `post` or `term`.
	 * @param int    $original Object in the main edition.
	 * @param int    $other    Its translation.
	 */
	private function link( string $kind, int $original, int $other ): void {
		( new TranslationGroups() )->link(
			sitechorus_lab_person(),
			$kind,
			array(
				array( 'id' => $original ),
				array( 'id' => $other ),
			)
		);
	}
}
