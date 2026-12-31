<?php
/**
 * The market lab site's content, shared by the lab seed and the bench.
 *
 * @package SiteChorus\Tools
 */

use SiteChorus\Content\Equivalents;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\LinkIndex;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostCopier;
use SiteChorus\Content\PostRoles;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionService;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Menus\MenuVersionService;
use SiteChorus\Seo\Integrations\SeoPlugins;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Switcher\PlacementService;

require_once __DIR__ . '/lab-person.php';

/**
 * Builds a fictional German comparison site about coffee grinders, with no
 * real brand or site name, and a market language:
 *
 * - German is the main language at the root (the site's language is German
 *   before SiteChorus is set up, as on a German site that installs it), with
 *   market details: Germany, euro, metric units and the extra details
 *   `partner_tag` and `hotline`;
 * - German (Austria) `de-at` is live at `/at/`, falls back to German and
 *   shows the chosen kinds of German pages as market pages
 *   (`market_pages`), with market details of its own (Austria, euro, metric,
 *   its own `partner_tag` and no `hotline`, so the chain fills it from
 *   German) and the translated base `produkte` for products;
 * - German (Switzerland) `de-ch` is hidden at `/ch/`, a market language too,
 *   so visitors never meet it;
 * - `market_page_post_types` holds pages and the lab's `product` type
 *   (`tools/lab/product-type.php`: single base `product`, archive base
 *   `products`), so pages and products are market pages and ordinary posts
 *   stay at their German address;
 * - `market_page_taxonomies` holds categories and the module's kinds of
 *   mills (base `muehlenart`, `muehlenarten` in German (Austria)), three
 *   German terms that hold the products. "Handmühlen" has an Austrian
 *   version at another slug, whose archive lists the German products.
 *   "Elektrische Mühlen" has none, so its archive is a market page itself,
 *   linked in the header menu. "Espressomühlen" shares its slug with an
 *   Austrian term nobody linked to it, which holds a product only Austria
 *   has, so the German term keeps its own address alone. The categories
 *   hold ordinary posts only, so their archives stay at their German
 *   address;
 * - ten products, five buying guides (one with a child page, one split
 *   with a page break) that show the demo module's offers with prices and a
 *   number in each market's format, a static front page, an "About us" page
 *   and twenty ordinary posts in four categories;
 * - the guide "Espressomühlen im Test" has paragraphs bound to the market
 *   details `partner_tag` and `hotline` (`sitechorus/market`) and the demo
 *   module's shipping note, which only German answers; "About us" prints
 *   the hotline with `[sitechorus_market key="hotline"]`. German (Austria)
 *   and German (Switzerland) take German's hotline along their chains,
 *   which is no market gap: each has its own country's usual currency;
 * - the guide "Mühlen für Filterkaffee" has an adapted version in German
 *   (Austria): published at the address its market page had, with two
 *   paragraphs written for Austria;
 * - the German imprint ("Impressum" at `/impressum-deutschland/`) is left
 *   out of German (Austria); an Austrian imprint is written in German
 *   (Austria) at `/at/impressum/` and kept only there. They have different
 *   addresses, so the German one under `/at/` shows what a left-out page
 *   does (a 301);
 * - a contact page in German (`/kontakt/`) and another one written in German
 *   (Austria) with the same slug (`/at/kontakt/`), two pages nobody linked
 *   or marked: the address under `/at/` is the Austrian page's, so the
 *   German one is no market page, and the first guide's link to it stays at
 *   its own address;
 * - two shop reviews, ordinary posts: "Händler A im Test" in German, and
 *   "Händler B im Test" written in German (Austria) and kept only there.
 *   Each is the other's equivalent, so the switcher leads from one to the
 *   other and no hreflang link does;
 * - a header menu (the front page, the guides, a product, the product
 *   archive on the classic theme, a category and an ordinary post) without
 *   an Austrian version, and a footer menu (About us and the imprint) with
 *   an Austrian version that links the Austrian imprint: classic menus and
 *   SiteChorus's menu version on Twenty Twenty-One, navigation posts in
 *   saved template parts and a copy of the footer navigation on Twenty
 *   Twenty-Five;
 * - links in the first guide's content to a product, an ordinary post,
 *   "About us" and the contact page, with the link index resolved to the
 *   end;
 * - the demo module (`tools/lab/market-module.php`, loaded as a mu-plugin
 *   by the lab and required by the bench) answers the market hooks and
 *   serves price comparison pages from a rewrite rule of its own; the seed
 *   tells it the imprint of each language;
 * - a publishing user (`redaktion`, an author) whose publishing tool
 *   writes through core REST without a prefix: the demo module gives what
 *   it creates with the application password "Redaktion Österreich" to
 *   German (Austria), and the crawl makes that password, writes a draft
 *   and removes both again;
 * - the language switcher where the setup adds it.
 *
 * Everything goes through SiteChorus's services, as a site owner's tools
 * would. `build()` returns a manifest of addresses and what the crawl
 * expects of them (the `market` section is for the market checks in
 * `tools/lab/crawl/checks/market-*.php`), plus the IDs the bench needs.
 * `with_seo_plugin()` adds an SEO plugin's settings and expectations.
 */
final class SiteChorusLabMarketSite {

	/**
	 * The market details of each language. German (Austria) has no hotline:
	 * its pages show German's.
	 */
	public const MARKETS = array(
		'de'    => array(
			'country'  => 'DE',
			'currency' => 'EUR',
			'units'    => 'metric',
			'data'     => array(
				'partner_tag' => 'mahlgrad-de-21',
				'hotline'     => '+49 000 0000000',
			),
		),
		'de-at' => array(
			'country'  => 'AT',
			'currency' => 'EUR',
			'units'    => 'metric',
			'data'     => array( 'partner_tag' => 'mahlgrad-at-21' ),
		),
		'de-ch' => array(
			'country'  => 'CH',
			'currency' => 'CHF',
			'units'    => 'metric',
			'data'     => array( 'partner_tag' => 'mahlgrad-ch-21' ),
		),
	);

	/**
	 * The buying guides: slug => title and first paragraph. The first has a
	 * child page, the second is split with a page break.
	 */
	public const GUIDES = array(
		'kaffeemuehlen-ratgeber'    => array( 'Kaffeemühlen-Ratgeber', 'Worauf es beim Kauf einer Kaffeemühle ankommt: Mahlwerk, Mahlgrad und Reinigung.' ),
		'handmuehlen-vergleich'     => array( 'Handmühlen im Vergleich', 'Fünf erfundene Handmühlen, nebeneinander gestellt.' ),
		'espressomuehlen-test'      => array( 'Espressomühlen im Test', 'Wie fein eine Mühle für Espresso mahlen muss.' ),
		'kaffeemuehle-reinigen'     => array( 'Kaffeemühle reinigen', 'Mahlwerk ausbauen, bürsten und wieder einsetzen.' ),
		'muehlen-fuer-filterkaffee' => array( 'Mühlen für Filterkaffee', 'Gleichmäßig mittelfein: was Filterkaffee braucht.' ),
	);

	/**
	 * The guide with an adapted version in German (Austria).
	 */
	public const ADAPTED_GUIDE = 'muehlen-fuer-filterkaffee';

	/**
	 * That guide's paragraphs about the market: German text => what the
	 * adapted version says instead.
	 */
	public const ADAPTED_TEXTS = array(
		'In Deutschland kosten gute Handmühlen ab 60 Euro, elektrische Mühlen ab 120 Euro.' => 'In Österreich kosten gute Handmühlen ab 65 Euro, elektrische Mühlen ab 130 Euro.',
		'Viele deutsche Händler liefern innerhalb von zwei Tagen.'                          => 'Viele österreichische Händler liefern innerhalb von drei Tagen.',
	);

	/**
	 * The guide with paragraphs bound to market details and the demo
	 * module's shipping note.
	 */
	public const DETAILS_GUIDE = 'espressomuehlen-test';

	/**
	 * Its paragraphs bound to market details: key => the paragraph's own
	 * text, which a language without the detail keeps.
	 */
	public const BOUND = array(
		'partner_tag' => 'Partner-Kennung',
		'hotline'     => 'Hotline',
	);

	/**
	 * The paragraph of "About us" with the hotline through the shortcode.
	 */
	public const HOTLINE_SHORTCODE = '<!-- wp:paragraph {"className":"kaffee-hotline-kurz"} --><p class="kaffee-hotline-kurz">Fragen zu den Mühlen: [sitechorus_market key="hotline"]</p><!-- /wp:paragraph -->';

	/**
	 * The publishing user: an author whose publishing tool writes through
	 * core REST without a prefix, with the application password named
	 * `SITECHORUS_LAB_MARKET_PUBLISHING_TOOL`, which the crawl makes.
	 */
	public const PUBLISHER = 'redaktion';

	/**
	 * The products: slug => title. Descriptions, no brands.
	 */
	public const PRODUCTS = array(
		'handmuehle-kegelmahlwerk' => 'Handmühle mit Kegelmahlwerk',
		'scheibenmuehle-64'        => 'Elektrische Scheibenmühle 64 mm',
		'reisemuehle-edelstahl'    => 'Reisemühle aus Edelstahl',
		'espressomuehle-stufenlos' => 'Espressomühle mit stufenloser Einstellung',
		'filtermuehle-timer'       => 'Filtermühle mit Zeitschaltung',
		'keramik-handmuehle'       => 'Handmühle mit Keramikmahlwerk',
		'einzeldosierer-83'        => 'Einzeldosierer mit 83-mm-Scheiben',
		'kompaktmuehle-buero'      => 'Kompaktmühle fürs Büro',
		'muehle-mit-waage'         => 'Mühle mit eingebauter Waage',
		'kurbelmuehle-holz'        => 'Kurbelmühle im Holzgehäuse',
	);

	/**
	 * The kinds of mills: slug => name and the products they hold.
	 */
	public const MILL_TYPES = array(
		'handmuehlen'         => array( 'Handmühlen', array( 'handmuehle-kegelmahlwerk', 'reisemuehle-edelstahl', 'keramik-handmuehle', 'kurbelmuehle-holz' ) ),
		'elektrische-muehlen' => array( 'Elektrische Mühlen', array( 'scheibenmuehle-64', 'filtermuehle-timer', 'einzeldosierer-83', 'kompaktmuehle-buero', 'muehle-mit-waage' ) ),
		'espressomuehlen'     => array( 'Espressomühlen', array( 'espressomuehle-stufenlos' ) ),
	);

	/**
	 * The slug of the Austrian version of the hand mills.
	 */
	public const AUSTRIAN_HAND_MILLS = 'handkaffeemuehlen';

	/**
	 * The product only German (Austria) has: slug and title.
	 */
	public const AUSTRIAN_PRODUCT = array( 'wiener-espressomuehle', 'Wiener Espressomühle mit Holzgriff' );

	/**
	 * The categories of the ordinary posts: slug => name.
	 */
	public const CATEGORIES = array(
		'zubereitung' => 'Zubereitung',
		'bohnen'      => 'Bohnen',
		'ausstattung' => 'Ausstattung',
		'wissen'      => 'Wissen',
	);

	/**
	 * The ordinary posts: slug => title and category.
	 */
	public const POSTS = array(
		'espresso-mahlgrad-einstellen' => array( 'Den Mahlgrad für Espresso einstellen', 'zubereitung' ),
		'french-press-grob-mahlen'     => array( 'French Press: grob mahlen, lange ziehen', 'zubereitung' ),
		'bohnen-richtig-lagern'        => array( 'Kaffeebohnen richtig lagern', 'bohnen' ),
		'roestgrade-erklaert'          => array( 'Röstgrade einfach erklärt', 'bohnen' ),
		'kegel-oder-scheibe'           => array( 'Kegel- oder Scheibenmahlwerk?', 'wissen' ),
		'totraum-einer-muehle'         => array( 'Was der Totraum einer Mühle bedeutet', 'wissen' ),
		'kaffeewaage-hilft'            => array( 'Warum eine Kaffeewaage hilft', 'ausstattung' ),
		'wasserhaerte-und-kaffee'      => array( 'Wasserhärte und Kaffee', 'wissen' ),
		'handfilter-rezept'            => array( 'Ein einfaches Rezept für den Handfilter', 'zubereitung' ),
		'siebtraeger-pflegen'          => array( 'Den Siebträger pflegen', 'ausstattung' ),
		'bohnen-aus-einer-region'      => array( 'Bohnen aus einer einzigen Region', 'bohnen' ),
		'cold-brew-ansetzen'           => array( 'Cold Brew ansetzen', 'zubereitung' ),
		'wie-laut-ist-eine-muehle'     => array( 'Wie laut ist eine Mühle?', 'wissen' ),
		'kaffeedose-mit-ventil'        => array( 'Kaffeedosen mit Ventil', 'ausstattung' ),
		'sanft-entkalken'              => array( 'Sanft entkalken', 'ausstattung' ),
		'mahlgrad-mokkakanne'          => array( 'Der Mahlgrad für die Mokkakanne', 'zubereitung' ),
		'frisch-gemahlen'              => array( 'Warum frisch gemahlen besser schmeckt', 'wissen' ),
		'bohnen-einfrieren'            => array( 'Kaffeebohnen einfrieren?', 'bohnen' ),
		'milch-aufschaeumen'           => array( 'Milch aufschäumen ohne Dampflanze', 'zubereitung' ),
		'neue-muehle-einstellen'       => array( 'Eine neue Mühle in fünf Schritten einstellen', 'ausstattung' ),
	);

	/**
	 * The links in the first guide's content, written as root addresses
	 * (a product, an ordinary post, "About us", the contact page) => where
	 * they lead a visitor at the root and under `/at/`: market pages lead to
	 * their market address there, the ordinary post stays at its own, and so
	 * does the contact page, whose address under `/at/` is another page's.
	 */
	public const CONTENT_LINKS = array(
		'/product/handmuehle-kegelmahlwerk/' => array( '/product/handmuehle-kegelmahlwerk/', '/at/produkte/handmuehle-kegelmahlwerk/' ),
		'/bohnen-richtig-lagern/'            => array( '/bohnen-richtig-lagern/', '/bohnen-richtig-lagern/' ),
		'/ueber-uns/'                        => array( '/ueber-uns/', '/at/ueber-uns/' ),
		'/kontakt/'                          => array( '/kontakt/', '/kontakt/' ),
	);

	/**
	 * The text of the two contact pages, which have the same slug, by
	 * language.
	 */
	public const CONTACT_TEXTS = array(
		'de'    => 'Fragen zu den erfundenen Mühlen beantwortet die Redaktion in Musterstadt.',
		'de-at' => 'Fragen aus Österreich beantwortet die Redaktion in Musterort.',
	);

	/**
	 * The demo module's shortcode, on every buying guide.
	 */
	public const OFFERS = '[kaffee_angebote]';

	/**
	 * SEO titles and descriptions the SEO plugin labs write.
	 */
	public const SEO_TEXTS = array(
		'home'  => array( 'Mahlgrad-Ratgeber: Kaffeemühlen im Vergleich', 'Erfundene Vergleiche von Kaffeemühlen, zum Testen geschrieben.' ),
		'guide' => array( 'Kaffeemühlen kaufen: der Ratgeber', 'Mahlwerk, Mahlgrad und Reinigung, erklärt an erfundenen Mühlen.' ),
	);

	/**
	 * Object IDs by fixture name.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	/**
	 * Build the content.
	 *
	 * @param string $theme `block` or `classic`.
	 * @return array<string,mixed> Manifest.
	 */
	public static function build( string $theme ): array {
		return ( new self() )->run( $theme );
	}

	/**
	 * Add an active SEO plugin's settings to the built site and rewrite the
	 * manifest's expectations for it: SEO titles and descriptions on the
	 * front page and the first guide (the guide's with the plugin's
	 * variables), the homepage texts, and the plugin's sitemap addresses,
	 * whose entries carry alternates except under The SEO Framework. Its
	 * sitemap has no terms either, and WordPress's own sitemaps list the
	 * price comparison pages next to it. Rank Math's sitemaps list the kinds
	 * of mills because its settings here say so.
	 *
	 * @param array<string,mixed> $manifest Manifest of `build()`.
	 * @param string              $plugin   `tsf`, `yoast` or `rank-math`.
	 * @return array<string,mixed> Manifest.
	 */
	public static function with_seo_plugin( array $manifest, string $plugin ): array {
		$seo = SeoPlugins::active();

		if ( null === $seo || $seo->id() !== $plugin ) {
			throw new RuntimeException( sprintf( 'The SEO plugin %s is not active, or SiteChorus cannot work with it.', $plugin ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Seed script output.
		}

		$ids       = $manifest['ids'];
		$variables = array(
			'tsf'       => array( '', '' ),
			'yoast'     => array( '%%title%% ', ' %%sep%% %%sitename%%' ),
			'rank-math' => array( '%title% ', ' %sep% %sitename%' ),
		)[ $plugin ];

		$seo->write_post(
			(int) $ids['startseite'],
			array(
				'title'       => self::SEO_TEXTS['home'][0],
				'description' => self::SEO_TEXTS['home'][1],
			)
		);
		$seo->write_post(
			(int) $ids['guide_kaffeemuehlen-ratgeber'],
			array(
				'title'       => $variables[0] . self::SEO_TEXTS['guide'][0] . $variables[1],
				'description' => self::SEO_TEXTS['guide'][1],
			)
		);

		if ( 'tsf' === $plugin ) {
			// The SEO Framework takes a static front page's texts from its homepage settings.
			tsf()->data()->plugin()->update_option(
				array(
					'homepage_title'       => self::SEO_TEXTS['home'][0],
					'homepage_description' => self::SEO_TEXTS['home'][1],
				)
			);
		}

		if ( 'rank-math' === $plugin ) {
			// Rank Math lists no taxonomy but categories until the site owner adds it to its sitemaps.
			update_option( 'rank-math-options-sitemap', array( 'tax_mill_type_sitemap' => 'on' ) + (array) get_option( 'rank-math-options-sitemap', array() ) );
		}

		$index    = 'tsf' === $plugin ? 'sitemap.xml' : 'sitemap_index.xml';
		$sitemaps = array(
			'main'   => '/' . $index,
			'market' => '/at/' . $index,
		);
		$indexes  = array_merge( array_values( $sitemaps ), 'tsf' === $plugin ? array_values( $manifest['market']['route_sitemaps'] ) : array() );
		$home     = array(
			'title'       => self::SEO_TEXTS['home'][0],
			'description' => self::SEO_TEXTS['home'][1],
		);

		$manifest['start']                        = array_values( array_unique( array_merge( array_diff( (array) $manifest['start'], array_values( $manifest['market']['route_sitemaps'] ) ), $indexes ) ) );
		$manifest['seo']['robots']                = $indexes;
		$manifest['seo']['hidden']                = array_merge( (array) $manifest['seo']['hidden'], array( '/ch/' . $index ) );
		$manifest['market']['sitemaps']           = $sitemaps;
		$manifest['market']['route_sitemaps']     = 'tsf' === $plugin ? $manifest['market']['route_sitemaps'] : $sitemaps;
		$manifest['market']['sitemap_alternates'] = 'tsf' !== $plugin;
		$manifest['market']['sitemap_terms']      = 'tsf' !== $plugin;
		$manifest['seo']['plugin']                = array(
			'id'                 => $plugin,
			'own_canonical'      => array(),
			// The SEO Framework offers no filter for a sitemap entry's markup, so its sitemaps carry no alternates.
			'sitemap_alternates' => 'tsf' !== $plugin,
			// German (Austria)'s home shows the German front page in place, with its texts.
			'homes'              => array(
				'/'    => $home + array( 'og_locale' => 'de_DE' ),
				'/at/' => $home + array( 'og_locale' => 'de_AT' ),
			),
			'titles'             => array(
				'/kaffeemuehlen-ratgeber/'    => self::SEO_TEXTS['guide'][0],
				'/at/kaffeemuehlen-ratgeber/' => self::SEO_TEXTS['guide'][0],
			),
		);

		return $manifest;
	}

	/**
	 * Build the content.
	 *
	 * @param string $theme `block` or `classic`.
	 * @return array<string,mixed> Manifest.
	 */
	private function run( string $theme ): array {
		$person = sitechorus_lab_person();
		$main   = ( new EditionRegistry() )->document()->main();

		if ( 'de' !== $main->id ) {
			throw new RuntimeException( 'The market site needs German as the site language before SiteChorus is set up; the main language is ' . $main->id . '.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Seed script output.
		}

		if ( ! function_exists( 'sitechorus_lab_market_shops' ) ) {
			throw new RuntimeException( 'The market module (tools/lab/market-module.php) is not loaded.' );
		}

		$this->languages();
		$this->terms();
		$this->pages();
		$this->products();
		$this->posts();
		$this->reviews();
		$this->publisher();

		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->ids['startseite'] );
		update_option( 'blogname', 'Mahlgrad-Ratgeber' );
		update_option( 'blogdescription', 'Erfundene Vergleiche von Kaffeemühlen' );

		// The links in the first guide's content, as its author wrote them.
		$this->add_links( $this->ids['guide_kaffeemuehlen-ratgeber'], array_keys( self::CONTENT_LINKS ) );

		// The German imprint is no imprint for Austria: left out of German (Austria), whose own is kept only there.
		( new MarketPages() )->set_shown( $person, ObjectRef::post( $this->ids['impressum'] ), 'de-at', false );
		MarketPages::forget();
		( new PostRoles() )->set( $person, ObjectRef::post( $this->ids['impressum_at'] ), GroupMeta::ROLE_MARKET_ONLY );

		$this->adapted_guide();

		// The demo module's answer to sitechorus_legal_page( 'imprint' ), per language.
		update_option(
			SITECHORUS_LAB_MARKET_LEGAL_PAGES,
			array(
				'de'    => $this->ids['impressum'],
				'de-at' => $this->ids['impressum_at'],
			)
		);

		if ( 'classic' === $theme ) {
			$this->classic_menus();
		} else {
			$this->block_template_parts();
		}

		// The language switcher, as the setup adds it.
		( new PlacementService() )->place( $person, 'classic' === $theme ? 'menu' : 'header' );

		// What the links in content lead to, resolved as the background work would.
		( new LinkIndex() )->run_to_end();

		$this->check_addresses();

		return $this->manifest( $theme );
	}

	/**
	 * Market details for German, German (Austria) live with market pages,
	 * German (Switzerland) hidden, the chosen kinds of pages and archives,
	 * and the Austrian bases.
	 */
	private function languages(): void {
		$person   = sitechorus_lab_person();
		$editions = new EditionService();

		$editions->set_market( $person, 'de', self::MARKETS['de'] );
		$editions->create(
			$person,
			array(
				'id'               => 'de-at',
				'language'         => 'de-AT',
				'locale'           => 'de_AT',
				'name'             => 'German (Austria)',
				'native_name'      => 'Deutsch (Österreich)',
				'address'          => array(
					'mode'   => 'prefix',
					'prefix' => 'at',
				),
				'fallback_edition' => 'de',
				'market'           => self::MARKETS['de-at'],
				'content_policy'   => 'market_pages',
			)
		);
		$editions->launch( $person, 'de-at' );
		$editions->create(
			$person,
			array(
				'id'               => 'de-ch',
				'language'         => 'de-CH',
				'locale'           => 'de_CH',
				'name'             => 'German (Switzerland)',
				'native_name'      => 'Deutsch (Schweiz)',
				'address'          => array(
					'mode'   => 'prefix',
					'prefix' => 'ch',
				),
				'fallback_edition' => 'de',
				'market'           => self::MARKETS['de-ch'],
				'content_policy'   => 'market_pages',
			)
		);

		( new SettingsService() )->update(
			$person,
			array(
				'market_page_post_types' => array( 'page', 'product' ),
				'market_page_taxonomies' => array( 'category', 'mill_type' ),
				'bases'                  => array(
					'de-at' => array(
						'post_types' => array( 'product' => 'produkte' ),
						'taxonomies' => array( 'mill_type' => 'muehlenarten' ),
					),
				),
			)
		);
		MarketPages::forget();
	}

	/**
	 * The categories of the ordinary posts and the kinds of mills, with the
	 * Austrian version of one kind and an Austrian term that shares another
	 * one's slug and nothing else.
	 */
	private function terms(): void {
		foreach ( self::CATEGORIES as $slug => $name ) {
			$this->ids[ 'category_' . $slug ] = $this->term( 'de', 'category', $name, $slug );
		}

		foreach ( self::MILL_TYPES as $slug => list( $name ) ) {
			$this->ids[ 'mills_' . $slug ] = $this->term( 'de', 'mill_type', $name, $slug );
		}

		$this->ids['mills_at'] = $this->term( 'de-at', 'mill_type', 'Handkaffeemühlen', self::AUSTRIAN_HAND_MILLS );
		( new TranslationGroups() )->link( sitechorus_lab_person(), 'term', array( array( 'id' => $this->ids['mills_handmuehlen'] ), array( 'id' => $this->ids['mills_at'] ) ) );

		$this->ids['mills_at_espresso'] = $this->term( 'de-at', 'mill_type', 'Espressomühlen aus Österreich', 'espressomuehlen' );
	}

	/**
	 * The front page, the buying guides, "About us", both imprints and both
	 * contact pages.
	 */
	private function pages(): void {
		$this->ids['startseite'] = $this->post( 'de', 'page', 'Startseite', 'startseite', 'Willkommen bei erfundenen Vergleichen von Kaffeemühlen, geschrieben zum Testen.' );

		foreach ( self::GUIDES as $slug => list( $title, $text ) ) {
			$content = $this->paragraph( $text ) . '<!-- wp:shortcode -->' . self::OFFERS . '<!-- /wp:shortcode -->';

			if ( 'handmuehlen-vergleich' === $slug ) {
				$content .= '<!-- wp:nextpage --><!--nextpage--><!-- /wp:nextpage -->' . $this->paragraph( 'Seite zwei: die Ergebnisse des Vergleichs.' );
			}

			if ( self::ADAPTED_GUIDE === $slug ) {
				$content .= implode( '', array_map( array( $this, 'paragraph' ), array_keys( self::ADAPTED_TEXTS ) ) );
			}

			if ( self::DETAILS_GUIDE === $slug ) {
				$content .= implode( '', array_map( array( $this, 'bound_paragraph' ), array_keys( self::BOUND ) ) ) . '<!-- wp:shortcode -->[kaffee_versand]<!-- /wp:shortcode -->';
			}

			$this->ids[ 'guide_' . $slug ] = $this->post( 'de', 'page', $title, $slug, '', array( 'post_content' => $content ) );
		}

		$this->ids['guide_mahlgrad'] = $this->post(
			'de',
			'page',
			'Den richtigen Mahlgrad finden',
			'mahlgrad',
			'Vom Pulver für Mokka bis zum groben Schrot für die French Press.',
			array( 'post_parent' => $this->ids['guide_kaffeemuehlen-ratgeber'] )
		);

		$this->ids['ueber_uns']    = $this->post( 'de', 'page', 'Über uns', 'ueber-uns', '', array( 'post_content' => $this->paragraph( 'Wer hier vergleicht und warum.' ) . self::HOTLINE_SHORTCODE ) );
		$this->ids['impressum']    = $this->post( 'de', 'page', 'Impressum', 'impressum-deutschland', 'Verantwortlich für diese erfundene Seite: Mahlgrad-Ratgeber, Musterstraße 1, 12345 Musterstadt.' );
		$this->ids['impressum_at'] = $this->post( 'de-at', 'page', 'Impressum', 'impressum', 'Verantwortlich für Österreich: Mahlgrad-Ratgeber, Mustergasse 1, 1234 Musterort.' );
		$this->ids['kontakt']      = $this->post( 'de', 'page', 'Kontakt', 'kontakt', self::CONTACT_TEXTS['de'] );
		$this->ids['kontakt_at']   = $this->post( 'de-at', 'page', 'Kontakt in Österreich', 'kontakt', self::CONTACT_TEXTS['de-at'] );
	}

	/**
	 * The products with their kind of mill, and the one only German (Austria)
	 * has.
	 */
	private function products(): void {
		foreach ( self::PRODUCTS as $slug => $title ) {
			$this->ids[ 'product_' . $slug ] = $this->post( 'de', 'product', $title, $slug, 'Eine erfundene Mühle: ' . $title . '.' );
		}

		foreach ( self::MILL_TYPES as $kind => list( , $products ) ) {
			foreach ( $products as $slug ) {
				wp_set_object_terms( $this->ids[ 'product_' . $slug ], array( $this->ids[ 'mills_' . $kind ] ), 'mill_type' );
			}
		}

		list( $slug, $title ) = self::AUSTRIAN_PRODUCT;

		$this->ids['product_at'] = $this->post( 'de-at', 'product', $title, $slug, 'Eine erfundene Mühle, die es nur in Österreich gibt.' );
		wp_set_object_terms( $this->ids['product_at'], array( $this->ids['mills_at_espresso'] ), 'mill_type' );
	}

	/**
	 * The ordinary posts, one per day in November 2026.
	 */
	private function posts(): void {
		$day = 0;

		foreach ( self::POSTS as $slug => list( $title, $category ) ) {
			++$day;
			$this->ids[ 'post_' . $slug ] = $this->post(
				'de',
				'post',
				$title,
				$slug,
				'Eine kurze erfundene Notiz: ' . $title,
				array(
					'post_date'     => sprintf( '2026-11-%02d 09:00:00', $day ),
					'post_category' => array( $this->ids[ 'category_' . $category ] ),
				)
			);
		}
	}

	/**
	 * The shop reviews, ordinary posts: a German one, and one written in
	 * German (Austria) and kept only there. Each is the other's equivalent.
	 */
	private function reviews(): void {
		$person = sitechorus_lab_person();

		$this->ids['review']    = $this->post(
			'de',
			'post',
			'Händler A im Test',
			'haendler-a-im-test',
			'Ein erfundener deutscher Versandhändler: Auswahl, Versand und Rückgabe.',
			array(
				'post_date'     => '2026-11-21 09:00:00',
				'post_category' => array( $this->ids['category_ausstattung'] ),
			)
		);
		$this->ids['review_at'] = $this->post(
			'de-at',
			'post',
			'Händler B im Test',
			'haendler-b-im-test',
			'Ein erfundenes Wiener Fachgeschäft: Beratung, Auswahl und Service.',
			array( 'post_date' => '2026-11-22 09:00:00' )
		);

		( new PostRoles() )->set( $person, ObjectRef::post( $this->ids['review_at'] ), GroupMeta::ROLE_MARKET_ONLY );
		( new Equivalents() )->set( $person, ObjectRef::post( $this->ids['review'] ), array( 'de-at' => $this->ids['review_at'] ) );
	}

	/**
	 * The adapted version of a guide in German (Austria): a copy of the
	 * German text its market page showed, published at that address, then
	 * written for Austria.
	 */
	private function adapted_guide(): void {
		$copy = ( new PostCopier() )->copy( sitechorus_lab_person(), $this->ids[ 'guide_' . self::ADAPTED_GUIDE ], 'de-at', 'publish', false, true, '', GroupMeta::ROLE_ADAPTATION );

		$this->ids['guide_at'] = (int) $copy['post_id'];

		wp_update_post(
			wp_slash(
				array(
					'ID'           => $this->ids['guide_at'],
					'post_content' => strtr( (string) get_post_field( 'post_content', $this->ids['guide_at'] ), self::ADAPTED_TEXTS ),
				)
			)
		);
	}

	/**
	 * Add a paragraph with links (`link 1`, `link 2`, …) to a post's content.
	 *
	 * @param int      $post_id   Post ID.
	 * @param string[] $addresses Addresses as written.
	 */
	private function add_links( int $post_id, array $addresses ): void {
		$anchors = array();

		foreach ( $addresses as $index => $address ) {
			$anchors[] = '<a href="' . esc_url( $address ) . '">link ' . ( $index + 1 ) . '</a>';
		}

		wp_update_post(
			wp_slash(
				array(
					'ID'           => $post_id,
					'post_content' => get_post_field( 'post_content', $post_id ) . '<!-- wp:paragraph --><p>Weiterlesen: ' . implode( ', ', $anchors ) . '</p><!-- /wp:paragraph -->',
				)
			)
		);
	}

	/**
	 * Twenty Twenty-One's menus: the header menu at `primary` without an
	 * Austrian version, and the footer menu at `footer` with one made
	 * through SiteChorus, where the Austrian imprint takes the German one's
	 * place.
	 */
	private function classic_menus(): void {
		$primary = $this->menu( 'Hauptmenü' );
		$guide   = $this->menu_post( $primary, 'guide_kaffeemuehlen-ratgeber' );

		$this->ids['menu'] = $primary;
		$this->menu_post( $primary, 'startseite' );
		$this->menu_post( $primary, 'guide_mahlgrad', $guide );
		$this->menu_post( $primary, 'guide_handmuehlen-vergleich', $guide );
		$this->menu_post( $primary, 'guide_espressomuehlen-test', $guide );
		$this->menu_post( $primary, 'product_handmuehle-kegelmahlwerk' );
		$this->menu_item(
			$primary,
			array(
				'menu-item-title'  => 'Produkte',
				'menu-item-object' => 'product',
				'menu-item-type'   => 'post_type_archive',
			)
		);

		foreach ( array(
			'mills_elektrische-muehlen' => 'mill_type',
			'category_zubereitung'      => 'category',
		) as $key => $taxonomy ) {
			$this->menu_item(
				$primary,
				array(
					'menu-item-object-id' => $this->ids[ $key ],
					'menu-item-object'    => $taxonomy,
					'menu-item-type'      => 'taxonomy',
				)
			);
		}

		$this->menu_post( $primary, 'post_bohnen-richtig-lagern' );

		$footer = $this->menu( 'Fußzeile' );

		$this->ids['footer_menu'] = $footer;
		$this->menu_post( $footer, 'ueber_uns' );
		$this->menu_post( $footer, 'impressum' );

		set_theme_mod(
			'nav_menu_locations',
			array(
				'primary' => $primary,
				'footer'  => $footer,
			)
		);

		$version  = ( new MenuVersionService() )->translate( sitechorus_lab_person(), $footer, 'de-at' );
		$austrian = (int) $version['menu']['id'];

		foreach ( (array) wp_get_nav_menu_items( $austrian ) as $item ) {
			if ( $item instanceof WP_Post && ( (int) $item->object_id === $this->ids['impressum'] || str_ends_with( (string) $item->url, '/impressum-deutschland/' ) ) ) {
				wp_delete_post( $item->ID, true );
			}
		}

		$this->menu_post( $austrian, 'impressum_at' );
		$this->ids['footer_menu_at'] = $austrian;
	}

	/**
	 * A menu.
	 *
	 * @param string $name Name.
	 * @return int
	 */
	private function menu( string $name ): int {
		$menu = wp_create_nav_menu( $name );

		if ( ! is_int( $menu ) ) {
			throw new RuntimeException( 'The menu ' . $name . ' could not be created: ' . $menu->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Seed script output.
		}

		return $menu;
	}

	/**
	 * A menu item for a post, page or product of the fixtures.
	 *
	 * @param int    $menu        Menu ID.
	 * @param string $key         Fixture name.
	 * @param int    $parent_item Parent item ID.
	 * @return int
	 */
	private function menu_post( int $menu, string $key, int $parent_item = 0 ): int {
		return $this->menu_item(
			$menu,
			array(
				'menu-item-object-id' => $this->ids[ $key ],
				'menu-item-object'    => (string) get_post_type( $this->ids[ $key ] ),
				'menu-item-type'      => 'post_type',
				'menu-item-parent-id' => $parent_item,
			)
		);
	}

	/**
	 * A published menu item.
	 *
	 * @param int                 $menu Menu ID.
	 * @param array<string,mixed> $args Item fields.
	 * @return int
	 */
	private function menu_item( int $menu, array $args ): int {
		$item = wp_update_nav_menu_item( $menu, 0, $args + array( 'menu-item-status' => 'publish' ) );

		if ( ! is_int( $item ) ) {
			throw new RuntimeException( 'A menu item of menu ' . $menu . ' could not be created.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Seed script output.
		}

		return $item;
	}

	/**
	 * Twenty Twenty-Five's header and footer, saved as the Site Editor saves
	 * them: the header shows a navigation post without an Austrian version,
	 * the footer one whose Austrian copy links the Austrian imprint.
	 */
	private function block_template_parts(): void {
		$navigation = $this->post(
			'de',
			'wp_navigation',
			'Hauptnavigation',
			'hauptnavigation',
			'',
			array(
				'post_content' => $this->navigation_link( 'startseite', 'Startseite' )
					. $this->navigation_link(
						'guide_kaffeemuehlen-ratgeber',
						'Ratgeber',
						$this->navigation_link( 'guide_mahlgrad', 'Mahlgrad' )
						. $this->navigation_link( 'guide_handmuehlen-vergleich', 'Handmühlen' )
						. $this->navigation_link( 'guide_espressomuehlen-test', 'Espressomühlen' )
					)
					. $this->navigation_link( 'product_handmuehle-kegelmahlwerk', 'Unsere Empfehlung' )
					. $this->navigation_term( 'mills_elektrische-muehlen' )
					. $this->navigation_term( 'category_zubereitung' )
					. $this->navigation_link( 'post_bohnen-richtig-lagern', 'Bohnen lagern' ),
			)
		);

		$this->ids['navigation'] = $navigation;
		$this->ids['header']     = $this->template_part(
			'header',
			'Kopfzeile',
			'<!-- wp:group {"align":"wide","layout":{"type":"flex","flexWrap":"nowrap","justifyContent":"space-between"}} --><div class="wp-block-group alignwide"><!-- wp:site-title {"level":0} /-->'
				. '<!-- wp:navigation {"ref":' . $navigation . ',"overlayMenu":"never"} /--></div><!-- /wp:group -->'
		);

		$footer = $this->post(
			'de',
			'wp_navigation',
			'Fußzeilennavigation',
			'fusszeilennavigation',
			'',
			array( 'post_content' => $this->navigation_link( 'ueber_uns', 'Über uns' ) . $this->navigation_link( 'impressum', 'Impressum' ) )
		);
		$copy   = ( new PostCopier() )->copy( sitechorus_lab_person(), $footer, 'de-at', 'publish' );

		$this->ids['footer_navigation']    = $footer;
		$this->ids['footer_navigation_at'] = (int) $copy['post_id'];

		wp_update_post(
			wp_slash(
				array(
					'ID'           => $this->ids['footer_navigation_at'],
					'post_title'   => 'Fußzeilennavigation Österreich',
					'post_content' => $this->navigation_link( 'ueber_uns', 'Über uns' ) . $this->navigation_link( 'impressum_at', 'Impressum' ),
				)
			)
		);

		$this->ids['footer'] = $this->template_part(
			'footer',
			'Fußzeile',
			'<!-- wp:group {"align":"wide","layout":{"type":"flex","justifyContent":"space-between"}} --><div class="wp-block-group alignwide">'
				. '<!-- wp:navigation {"ref":' . $footer . ',"overlayMenu":"never"} /-->'
				. $this->paragraph( 'Erfundene Vergleiche, zum Testen geschrieben.' )
				. '</div><!-- /wp:group -->'
		);
	}

	/**
	 * A template part of the active theme in German.
	 *
	 * @param string $slug    Slug and area.
	 * @param string $title   Title.
	 * @param string $content Blocks.
	 * @return int
	 */
	private function template_part( string $slug, string $title, string $content ): int {
		$part = $this->post( 'de', 'wp_template_part', $title, $slug, '', array( 'post_content' => $content ) );

		wp_set_post_terms( $part, array( get_stylesheet() ), 'wp_theme' );
		wp_set_post_terms( $part, array( $slug ), 'wp_template_part_area' );

		return $part;
	}

	/**
	 * A navigation link to a post, page or product of the fixtures, or a
	 * submenu with links.
	 *
	 * @param string $key   Fixture name.
	 * @param string $label Label.
	 * @param string $inner Links of a submenu.
	 * @return string
	 */
	private function navigation_link( string $key, string $label, string $inner = '' ): string {
		$attributes = serialize_block_attributes(
			array(
				'label' => $label,
				'type'  => (string) get_post_type( $this->ids[ $key ] ),
				'id'    => $this->ids[ $key ],
				'url'   => get_permalink( $this->ids[ $key ] ),
				'kind'  => 'post-type',
			)
		);

		return '' === $inner
			? '<!-- wp:navigation-link ' . $attributes . ' /-->'
			: '<!-- wp:navigation-submenu ' . $attributes . ' -->' . $inner . '<!-- /wp:navigation-submenu -->';
	}

	/**
	 * A navigation link to a term of the fixtures.
	 *
	 * @param string $key Fixture name.
	 * @return string
	 */
	private function navigation_term( string $key ): string {
		$term = get_term( $this->ids[ $key ] );

		if ( ! $term instanceof WP_Term ) {
			throw new RuntimeException( 'The term ' . $key . ' does not exist.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Seed script output.
		}

		return '<!-- wp:navigation-link ' . serialize_block_attributes(
			array(
				'label' => $term->name,
				'type'  => $term->taxonomy,
				'id'    => $term->term_id,
				'url'   => get_term_link( $term ),
				'kind'  => 'taxonomy',
			)
		) . ' /-->';
	}

	/**
	 * Stop when WordPress gave a fixture another address than the manifest
	 * expects (a slug taken twice, a base that moved).
	 */
	private function check_addresses(): void {
		$expected = array_merge( $this->market_pages(), array_values( $this->left_out() ), $this->only_in_austria(), array( '/at/' . self::ADAPTED_GUIDE . '/', '/kontakt/' ), array_keys( $this->market_archives() ), $this->market_archives(), $this->separate_archives() );
		$found    = array();

		foreach ( array_merge( array( 'startseite', 'ueber_uns', 'impressum', 'impressum_at', 'kontakt', 'kontakt_at', 'guide_mahlgrad', 'review', 'review_at' ), preg_grep( '/^(guide|product|post)_/', array_keys( $this->ids ) ) ) as $key ) {
			$found[] = (string) wp_make_link_relative( (string) get_permalink( $this->ids[ $key ] ) );
		}

		foreach ( preg_grep( '/^(category|mills)_/', array_keys( $this->ids ) ) as $key ) {
			$found[] = (string) wp_make_link_relative( (string) get_term_link( $this->ids[ $key ] ) );
		}

		$missing = array_diff( array_unique( $found ), $expected );

		if ( array() !== $missing ) {
			throw new RuntimeException( 'These fixtures have addresses the manifest does not expect: ' . implode( ', ', $missing ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Seed script output.
		}
	}

	/**
	 * The pages German (Austria) shows of German ones: address under `/at/`
	 * => the German post's own address. All but one are market pages; the
	 * adapted guide took the address of its market page, and everything a
	 * market page has with it (the hreflang links, one entry in each
	 * language's sitemap).
	 *
	 * @return array<string,string>
	 */
	private function market_pages(): array {
		$pages = array( '/at/' => '/' );

		foreach ( array_keys( self::GUIDES ) as $slug ) {
			$pages[ '/at/' . $slug . '/' ] = '/' . $slug . '/';
		}

		$pages['/at/kaffeemuehlen-ratgeber/mahlgrad/'] = '/kaffeemuehlen-ratgeber/mahlgrad/';
		$pages['/at/ueber-uns/']                       = '/ueber-uns/';

		foreach ( array_keys( self::PRODUCTS ) as $slug ) {
			$pages[ '/at/produkte/' . $slug . '/' ] = '/product/' . $slug . '/';
		}

		return $pages;
	}

	/**
	 * The archives German (Austria) shows of German terms: address under
	 * `/at/` => the German term's own address. The first is Austria's own
	 * version of its term, the second a market page.
	 *
	 * @return array<string,string>
	 */
	private function market_archives(): array {
		return array(
			'/at/muehlenarten/' . self::AUSTRIAN_HAND_MILLS . '/' => '/muehlenart/handmuehlen/',
			'/at/muehlenarten/elektrische-muehlen/' => '/muehlenart/elektrische-muehlen/',
		);
	}

	/**
	 * The archives of the two terms that share a slug and nothing else: the
	 * Austrian one and the German one.
	 *
	 * @return array{market:string,main:string}
	 */
	private function separate_archives(): array {
		return array(
			'market' => '/at/muehlenarten/espressomuehlen/',
			'main'   => '/muehlenart/espressomuehlen/',
		);
	}

	/**
	 * The products each archive of a kind of mills lists, by the archive's
	 * address: a German one lists them at their own addresses, an Austrian
	 * one at those of their market pages.
	 *
	 * @return array<string,list<string>>
	 */
	private function mill_lists(): array {
		$lists    = array();
		$separate = $this->separate_archives();
		$paths    = static fn ( string $kind, string $base ): array => array_map( static fn ( string $slug ): string => $base . $slug . '/', self::MILL_TYPES[ $kind ][1] );

		foreach ( $this->market_archives() as $at => $root ) {
			$kind           = basename( $root );
			$lists[ $at ]   = $paths( $kind, '/at/produkte/' );
			$lists[ $root ] = $paths( $kind, '/product/' );
		}

		$lists[ $separate['main'] ]   = $paths( 'espressomuehlen', '/product/' );
		$lists[ $separate['market'] ] = array( '/at/produkte/' . self::AUSTRIAN_PRODUCT[0] . '/' );

		return $lists;
	}

	/**
	 * The price comparison pages both languages have: address under `/at/`
	 * => the German page's. German has one more.
	 *
	 * @return array<string,string>
	 */
	private function comparisons(): array {
		$pages = array();

		foreach ( array_keys( sitechorus_lab_market_comparisons( 'de-at' ) ) as $slug ) {
			$pages[ '/at/preisvergleich/' . $slug . '/' ] = '/preisvergleich/' . $slug . '/';
		}

		return $pages;
	}

	/**
	 * The pages written in German (Austria), which have no other version:
	 * the imprint and the review, kept only there, the contact page, and the
	 * product only Austria has.
	 *
	 * @return list<string>
	 */
	private function only_in_austria(): array {
		return array( '/at/impressum/', '/at/haendler-b-im-test/', '/at/kontakt/', '/at/produkte/' . self::AUSTRIAN_PRODUCT[0] . '/' );
	}

	/**
	 * What stays at the root: the ordinary posts, their categories and the
	 * left-out German imprint, address under `/at/` => its own address.
	 * The categories' addresses under `/at/` redirect for now only
	 * (`empty_archives()`).
	 *
	 * @return array<string,string>
	 */
	private function left_out(): array {
		$pages = array();

		foreach ( array_merge( array_keys( self::POSTS ), array( 'haendler-a-im-test' ) ) as $slug ) {
			$pages[ '/at/' . $slug . '/' ] = '/' . $slug . '/';
		}

		foreach ( array_keys( self::CATEGORIES ) as $slug ) {
			$pages[ '/at/category/' . $slug . '/' ] = '/category/' . $slug . '/';
		}

		return $pages + array( '/at/impressum-deutschland/' => '/impressum-deutschland/' );
	}

	/**
	 * The archives German (Austria) would show that list nothing it shows
	 * yet: the categories, which hold ordinary posts only. Their addresses
	 * under `/at/` answer 302, not 301, because the first post that becomes
	 * a market page there ends the redirect.
	 *
	 * @return list<string>
	 */
	private function empty_archives(): array {
		return array_map( static fn ( string $slug ): string => '/at/category/' . $slug . '/', array_keys( self::CATEGORIES ) );
	}

	/**
	 * What the crawl checks and the bench need.
	 *
	 * @param string $theme Theme variant.
	 * @return array<string,mixed>
	 */
	private function manifest( string $theme ): array {
		$market_pages = $this->market_pages();
		$menu_links   = array( '/at/', '/at/kaffeemuehlen-ratgeber/', '/at/kaffeemuehlen-ratgeber/mahlgrad/', '/at/handmuehlen-vergleich/', '/at/espressomuehlen-test/', '/at/produkte/handmuehle-kegelmahlwerk/', '/at/muehlenarten/elektrische-muehlen/', '/at/ueber-uns/', '/at/impressum/' );
		$comparisons  = $this->comparisons();
		$offer_pages  = array(
			'/kaffeemuehlen-ratgeber/'    => 'de',
			'/at/kaffeemuehlen-ratgeber/' => 'de-at',
			'/espressomuehlen-test/'      => 'de',
			'/at/espressomuehlen-test/'   => 'de-at',
		) + array_fill_keys( array_keys( $comparisons ), 'de-at' ) + array_fill_keys( array_values( $comparisons ), 'de' );
		$german_route = '/preisvergleich/filtermuehle-timer/';
		$separate     = $this->separate_archives();
		$mill_lists   = $this->mill_lists();
		$pairs        = array();
		$shop_names   = static fn ( string $edition ): array => array_column( (array) sitechorus_lab_market_shops( $edition ), 'name' );
		$category     = '/category/zubereitung/';
		$post         = '/bohnen-richtig-lagern/';
		$guide        = '/' . self::ADAPTED_GUIDE . '/';
		$reviews      = array(
			'de'    => '/haendler-a-im-test/',
			'de-at' => '/at/haendler-b-im-test/',
		);

		foreach ( $this->market_archives() + $comparisons as $at => $root ) {
			$pairs[ $root ] = array( 'de-at' => $at );
			$pairs[ $at ]   = array( 'de' => $root );
		}

		return array(
			'theme'         => $theme,
			'start'         => array( '/', '/at/', '/wp-sitemap.xml', '/at/wp-sitemap.xml' ),
			'fixtures'      => array_merge( array( '/products/', '/at/produkte/', '/handmuehlen-vergleich/2/', '/at/handmuehlen-vergleich/2/', '/impressum-deutschland/', '/at/impressum/', '/kontakt/', '/at/kontakt/', $reviews['de'], $reviews['de-at'], $german_route ), array_keys( $mill_lists ), array_keys( $comparisons ) ),
			'hidden'        => array( '/ch/' ),
			// German (Austria)'s translated bases, on market pages too.
			'translated'    => array(
				'prefix'     => '/at/',
				'main_bases' => array( 'product', 'products', 'muehlenart' ),
				'must_link'  => array_merge( array( '/at/produkte/handmuehle-kegelmahlwerk/', '/at/muehlenarten/elektrische-muehlen/' ), 'classic' === $theme ? array( '/at/produkte/' ) : array() ),
			),
			'redirects'     => array(
				'/at/product/handmuehle-kegelmahlwerk/' => '/at/produkte/handmuehle-kegelmahlwerk/',
				'/at/products/'                         => '/at/produkte/',
				'/at/muehlenart/elektrische-muehlen/'   => '/at/muehlenarten/elektrische-muehlen/',
				// The German term's slug leads to its Austrian version.
				'/at/muehlenarten/handmuehlen/'         => '/at/muehlenarten/' . self::AUSTRIAN_HAND_MILLS . '/',
			),
			'term_archives' => array_merge( array_map( static fn ( string $slug ): string => '/category/' . $slug . '/', array_keys( self::CATEGORIES ) ), array_keys( $mill_lists ) ),
			// The pages the demo module serves from its own rewrite rule.
			'routes'        => array_merge( array_keys( $comparisons ), array_values( $comparisons ), array( $german_route ) ),
			'content_links' => array(
				'/kaffeemuehlen-ratgeber/'    => array_column( array_values( self::CONTENT_LINKS ), 0 ),
				'/at/kaffeemuehlen-ratgeber/' => array_column( array_values( self::CONTENT_LINKS ), 1 ),
			),
			// Where the switcher leads: a market page, an adapted version or a price comparison and its German page to each other, a review to its equivalent, else the other language's home (the contact pages and the two terms with one slug too, which have nothing but their slug in common).
			'switcher'      => array(
				'languages' => array( 'de', 'de-at' ),
				'pages'     => $pairs + array(
					'/'                                  => array( 'de-at' => '/at/' ),
					'/at/'                               => array( 'de' => '/' ),
					'/kaffeemuehlen-ratgeber/'           => array( 'de-at' => '/at/kaffeemuehlen-ratgeber/' ),
					'/at/kaffeemuehlen-ratgeber/'        => array( 'de' => '/kaffeemuehlen-ratgeber/' ),
					'/product/handmuehle-kegelmahlwerk/' => array( 'de-at' => '/at/produkte/handmuehle-kegelmahlwerk/' ),
					'/at/produkte/handmuehle-kegelmahlwerk/' => array( 'de' => '/product/handmuehle-kegelmahlwerk/' ),
					$post                                => array( 'de-at' => '/at/' ),
					'/impressum-deutschland/'            => array( 'de-at' => '/at/' ),
					'/at/impressum/'                     => array( 'de' => '/' ),
					'/kontakt/'                          => array( 'de-at' => '/at/' ),
					'/at/kontakt/'                       => array( 'de' => '/' ),
					$guide                               => array( 'de-at' => '/at' . $guide ),
					'/at' . $guide                       => array( 'de' => $guide ),
					$reviews['de']                       => array( 'de-at' => $reviews['de-at'] ),
					$reviews['de-at']                    => array( 'de' => $reviews['de'] ),
					$separate['main']                    => array( 'de-at' => '/at/' ),
					$separate['market']                  => array( 'de' => '/' ),
					$german_route                        => array( 'de-at' => '/at/' ),
				),
			),
			'seo'           => array(
				'x_default' => 'de',
				'robots'    => array( '/wp-sitemap.xml', '/at/wp-sitemap.xml' ),
				'noindex'   => array(),
				'canonical' => array(),
				'hidden'    => array( '/ch/', '/ch/kaffeemuehlen-ratgeber/', '/ch/wp-sitemap.xml' ),
				// Pages with exactly these hreflang links; market pages are checked in checks/market-pages.php.
				'hreflang'  => array(
					'/products/'              => array(
						'de'    => '/products/',
						'de-AT' => '/at/produkte/',
					),
					'/at/produkte/'           => array(
						'de'    => '/products/',
						'de-AT' => '/at/produkte/',
					),
					// No other version: no hreflang links (an ordinary post, both imprints, both contact pages, a category, the reviews, whose equivalents are other pages, the two terms with one slug, a price comparison only German has).
					$post                     => array(),
					'/impressum-deutschland/' => array(),
					'/at/impressum/'          => array(),
					'/kontakt/'               => array(),
					'/at/kontakt/'            => array(),
					$category                 => array(),
					$reviews['de']            => array(),
					$reviews['de-at']         => array(),
					$separate['main']         => array(),
					$separate['market']       => array(),
					$german_route             => array(),
				),
			),
			'market'        => array(
				'edition'            => 'de-at',
				'prefix'             => '/at/',
				'language'           => 'de-AT',
				'hreflang'           => array(
					'main'   => 'de',
					'market' => 'de-AT',
				),
				'pages'              => $market_pages,
				'paginated'          => array( '/at/handmuehlen-vergleich/2/' => '/handmuehlen-vergleich/2/' ),
				'archives'           => array( '/at/produkte/' => '/products/' ),
				// Term archives with a German counterpart, the Austrian term that has none, and the products every archive lists.
				'terms'              => $this->market_archives(),
				'own_terms'          => array( $separate['market'] ),
				'term_lists'         => $mill_lists,
				// The price comparison pages both languages have, those only German has, and addresses without one.
				'routes'             => $comparisons,
				'main_routes'        => array( $german_route ),
				'absent_routes'      => array( '/at' . $german_route, '/preisvergleich/gibt-es-nicht/', '/ch/preisvergleich/handmuehle-kegelmahlwerk/' ),
				'own'                => $this->only_in_austria(),
				'left_out'           => $this->left_out(),
				'empty_archives'     => $this->empty_archives(),
				// The adapted version: its address, its original's, the texts only it shows and the German ones it replaced.
				'adapted'            => array(
					array(
						'path'     => '/at' . $guide,
						'original' => $guide,
						'texts'    => array_values( self::ADAPTED_TEXTS ),
						'replaced' => array_keys( self::ADAPTED_TEXTS ),
					),
				),
				// Two pages, and two terms, with the same slug that are no versions of each other: the address under /at/ is the Austrian one's.
				'same_slug'          => array(
					array(
						'path'     => '/at/kontakt/',
						'original' => '/kontakt/',
						'texts'    => array( self::CONTACT_TEXTS['de-at'] ),
						'replaced' => array( self::CONTACT_TEXTS['de'] ),
					),
					array(
						'path'     => $separate['market'],
						'original' => $separate['main'],
						'texts'    => array( self::AUSTRIAN_PRODUCT[1] ),
						'replaced' => array( self::PRODUCTS['espressomuehle-stufenlos'] ),
					),
				),
				// Posts that are each other's equivalent: language => address.
				'equivalents'        => array( $reviews ),
				// Sitemap indexes of the main and the market language, and those that list the price comparison pages.
				'sitemaps'           => array(
					'main'   => '/wp-sitemap.xml',
					'market' => '/at/wp-sitemap.xml',
				),
				'route_sitemaps'     => array(
					'main'   => '/wp-sitemap.xml',
					'market' => '/at/wp-sitemap.xml',
				),
				'sitemap_alternates' => true,
				'sitemap_terms'      => true,
				'menus'              => array(
					'pages'        => array( '/at/', '/at/kaffeemuehlen-ratgeber/', '/at/produkte/handmuehle-kegelmahlwerk/', '/at/impressum/' ),
					'market_links' => array_merge( $menu_links, 'classic' === $theme ? array( '/at/produkte/' ) : array() ),
					'root_links'   => array( $category, $post ),
					'absent'       => array( '/impressum-deutschland/', '/at/impressum-deutschland/' ),
				),
				'offers'             => array(
					'pages'   => $offer_pages,
					'shops'   => array(
						'de'    => $shop_names( 'de' ),
						'de-at' => $shop_names( 'de-at' ),
					),
					'tags'    => array(
						'de'    => 'partner=' . self::MARKETS['de']['data']['partner_tag'],
						'de-at' => 'partner=' . self::MARKETS['de-at']['data']['partner_tag'],
					),
					'country' => array(
						'de'    => 'DE',
						'de-at' => 'AT',
					),
				),
				'details'            => $this->details( $offer_pages ),
				// The publishing user, the name of its tool's application password, the language the tool's core REST writes get, and the one its other writes get.
				'publishing'         => array(
					'user'    => self::PUBLISHER,
					'tool'    => SITECHORUS_LAB_MARKET_PUBLISHING_TOOL,
					'edition' => 'de-at',
					'main'    => 'de',
				),
				// The footer line of every page: the market's imprint, and German's hotline in both (German (Austria) has none).
				'footer'             => array(
					'main'   => array(
						'imprint' => '/impressum-deutschland/',
						'hotline' => self::MARKETS['de']['data']['hotline'],
						'country' => 'DE',
					),
					'market' => array(
						'imprint' => '/at/impressum/',
						'hotline' => self::MARKETS['de']['data']['hotline'],
						'country' => 'AT',
					),
				),
				'hidden'             => array(
					'edition'  => 'de-ch',
					'hreflang' => 'de-CH',
					'paths'    => array( '/ch/', '/ch/kaffeemuehlen-ratgeber/', '/ch/product/handmuehle-kegelmahlwerk/' ),
				),
			),
			'ids'           => $this->ids,
		);
	}

	/**
	 * The publishing user, an author as a publishing tool's account would
	 * be. Its password is random: the tool writes with an application
	 * password, which the crawl makes.
	 */
	private function publisher(): void {
		$user = wp_insert_user(
			array(
				'user_login'   => self::PUBLISHER,
				'user_pass'    => wp_generate_password( 32 ),
				'user_email'   => self::PUBLISHER . '@lab.invalid',
				'display_name' => 'Redaktion',
				'role'         => 'author',
			)
		);

		if ( ! is_int( $user ) ) {
			throw new RuntimeException( 'The publishing user could not be created: ' . $user->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Seed script output.
		}
	}

	/**
	 * What the market functions print, per page, as the lab's own PHP
	 * formats it, so the crawl does not depend on the ICU of the machine
	 * it runs on: each shop's price on the offer pages
	 * (`sitechorus_format_price()`, the market's currency in the language's
	 * locale) and the beans ground in the test (`sitechorus_format_number()`),
	 * the bound paragraphs and the shipping note on the details guide, and
	 * the hotline of "About us". German (Austria) has its own partner tag
	 * and takes German's hotline and shipping note.
	 *
	 * @param array<string,string> $offer_pages Pages with offers => language ID.
	 * @return array<string,array<string,mixed>>
	 */
	private function details( array $offer_pages ): array {
		$registry = new EditionRegistry();
		$prices   = array();
		$numbers  = array();

		foreach ( array( 'de', 'de-at' ) as $edition ) {
			$currency = (string) self::MARKETS[ $edition ]['currency'];

			sitechorus_switch_edition( $edition );

			// A language without a locale of its own formats in the site's.
			$locale = '' !== $registry->get( $edition )->locale ? $registry->get( $edition )->locale : get_locale();

			foreach ( (array) sitechorus_lab_market_shops( $edition ) as $shop ) {
				$prices[ $edition ][ $shop['name'] ] = self::expected_number( $locale, $shop['price'], 2, $currency );
			}

			$numbers[ $edition ] = self::expected_number( $locale, SITECHORUS_LAB_MARKET_BEANS, 1 );

			sitechorus_restore_edition();
		}

		$guides   = array(
			'/' . self::DETAILS_GUIDE . '/'    => 'de',
			'/at/' . self::DETAILS_GUIDE . '/' => 'de-at',
		);
		$hotline  = (string) self::MARKETS['de']['data']['hotline'];
		$expected = array(
			'prices'    => array(),
			'numbers'   => array(),
			'bound'     => array(),
			'shipping'  => array_fill_keys( array_keys( $guides ), SITECHORUS_LAB_MARKET_SHIPPING ),
			'shortcode' => array(
				'/ueber-uns/'    => $hotline,
				'/at/ueber-uns/' => $hotline,
			),
		);

		foreach ( $offer_pages as $path => $edition ) {
			$expected['prices'][ $path ]  = $prices[ $edition ];
			$expected['numbers'][ $path ] = $numbers[ $edition ];
		}

		foreach ( $guides as $path => $edition ) {
			$expected['bound'][ $path ] = array(
				'partner_tag' => (string) self::MARKETS[ $edition ]['data']['partner_tag'],
				'hotline'     => $hotline,
			);
		}

		return $expected;
	}

	/**
	 * A price or a number as PHP formats it in a locale: with intl as
	 * `NumberFormatter` answers, else with the separators of the language
	 * WordPress serves (switched to by the caller) and the currency's code.
	 *
	 * @param string      $locale   WordPress locale.
	 * @param float|int   $value    Amount or number.
	 * @param int         $decimals Decimals.
	 * @param string|null $currency Currency code, null for a number.
	 * @return string
	 */
	private static function expected_number( string $locale, float|int $value, int $decimals, ?string $currency = null ): string {
		if ( ! class_exists( '\NumberFormatter' ) ) {
			return number_format_i18n( (float) $value, $decimals ) . ( null === $currency ? '' : ' ' . $currency );
		}

		$formatter = new \NumberFormatter( $locale, null === $currency ? \NumberFormatter::DECIMAL : \NumberFormatter::CURRENCY );
		$formatter->setAttribute( \NumberFormatter::ROUNDING_MODE, \NumberFormatter::ROUND_HALFUP );

		if ( null === $currency ) {
			$formatter->setAttribute( \NumberFormatter::MIN_FRACTION_DIGITS, $decimals );
			$formatter->setAttribute( \NumberFormatter::MAX_FRACTION_DIGITS, $decimals );
		}

		return (string) ( null === $currency ? $formatter->format( (float) $value ) : $formatter->formatCurrency( (float) $value, $currency ) );
	}

	/**
	 * A paragraph bound to a market detail, with its own text and a class
	 * the crawl finds it by.
	 *
	 * @param string $key Market detail.
	 * @return string
	 */
	private function bound_paragraph( string $key ): string {
		$class      = 'kaffee-detail-' . str_replace( '_', '-', $key );
		$attributes = array(
			'className' => $class,
			'metadata'  => array(
				'bindings' => array(
					'content' => array(
						'source' => 'sitechorus/market',
						'args'   => array( 'key' => $key ),
					),
				),
			),
		);

		return '<!-- wp:paragraph ' . wp_json_encode( $attributes, JSON_UNESCAPED_SLASHES ) . ' --><p class="' . esc_attr( $class ) . '">' . esc_html( self::BOUND[ $key ] ) . '</p><!-- /wp:paragraph -->';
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
	 * A term in a language.
	 *
	 * @param string $edition  Language ID.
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
	 * A published post in a language.
	 *
	 * @param string              $edition Language ID.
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
				wp_slash(
					$args + array(
						'post_type'    => $type,
						'post_title'   => $title,
						'post_name'    => $slug,
						'post_content' => $content,
						'post_status'  => 'publish',
						'post_author'  => 1,
					)
				),
				true
			)
		);

		if ( ! is_int( $post_id ) ) {
			throw new RuntimeException( 'The post ' . $slug . ' could not be created: ' . $post_id->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Seed script output.
		}

		return $post_id;
	}
}
