<?php
/**
 * A site as the Polylang import leaves it, for code written for Polylang.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use SiteChorus\Compat\Polylang\Strings;
use SiteChorus\Import\Polylang\ImportedStrings;
use SiteChorus\Import\Polylang\PolylangRecord;
use SiteChorus\Security\Actor;
use SiteChorus\Strings\Compiler;
use SiteChorus\Switcher\Assets;
use SiteChorus\Switcher\MenuItem;
use SiteChorus\Switcher\Placements;
use SiteChorus\Switcher\VisitorTexts;
use WP_Translation_Controller;

/**
 * English at the root (the main language), German at /de/ showing originals
 * where a translation is missing, French hidden at /fr/, with what the
 * importer keeps of a Polylang site: Polylang's language numbers in the
 * Polylang record, texts in the `polylang` text domain, and a primary menu
 * with Polylang's language switcher item. Built without Polylang, so the
 * tests can call the `pll_*` functions SiteChorus defines.
 */
abstract class ImportedPolylangTestCase extends RequestsTestCase {

	/**
	 * Polylang's language numbers of the fixture.
	 */
	protected const NUMBERS = array(
		'en' => 2,
		'de' => 5,
		'fr' => 9,
	);

	/**
	 * Fixture IDs.
	 *
	 * @var array<string,int>
	 */
	protected array $ids = array();

	public function set_up(): void {
		parent::set_up();

		$this->add_german( true, array( 'content_policy' => 'fallback' ) );
		$this->add_hidden_french();
		( new PolylangRecord() )->save( array( 'term_ids' => self::NUMBERS ) );

		$this->ids['garden'] = $this->term_in(
			'en',
			'category',
			array(
				'name' => 'Garden',
				'slug' => 'garden',
			)
		);
		$this->ids['garten'] = $this->term_in(
			'de',
			'category',
			array(
				'name' => 'Garten',
				'slug' => 'garten',
			)
		);
		$this->ids['news']   = $this->term_in(
			'en',
			'category',
			array(
				'name' => 'News',
				'slug' => 'news',
			)
		);
		$this->ids['jardin'] = $this->term_in(
			'fr',
			'category',
			array(
				'name' => 'Jardin',
				'slug' => 'jardin',
			)
		);
		$this->link( 'term', $this->ids['garden'], $this->ids['garten'], $this->ids['jardin'] );

		$this->ids['about']     = $this->post_in(
			'en',
			array(
				'post_type'  => 'page',
				'post_name'  => 'about',
				'post_title' => 'About',
			)
		);
		$this->ids['ueber_uns'] = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_name'  => 'ueber-uns',
				'post_title' => 'Über uns',
			)
		);
		$this->ids['a_propos']  = $this->post_in(
			'fr',
			array(
				'post_type'  => 'page',
				'post_name'  => 'a-propos',
				'post_title' => 'À propos',
			)
		);
		$this->ids['contact']   = $this->post_in(
			'en',
			array(
				'post_type'  => 'page',
				'post_name'  => 'contact',
				'post_title' => 'Contact',
			)
		);
		$this->link( 'post', $this->ids['about'], $this->ids['ueber_uns'], $this->ids['a_propos'] );

		$this->ids['seeds_en']    = $this->post_in(
			'en',
			array(
				'post_name'     => 'saving-seeds',
				'post_title'    => 'Saving seeds',
				'post_date'     => '2026-01-01 10:00:00',
				'post_category' => array( $this->ids['garden'] ),
			)
		);
		$this->ids['seeds_de']    = $this->post_in(
			'de',
			array(
				'post_name'     => 'samen-aufbewahren',
				'post_title'    => 'Samen aufbewahren',
				'post_date'     => '2026-01-02 10:00:00',
				'post_category' => array( $this->ids['garten'] ),
			)
		);
		$this->ids['tomatoes_en'] = $this->post_in(
			'en',
			array(
				'post_name'     => 'tomatoes',
				'post_title'    => 'Tomatoes',
				'post_date'     => '2026-01-03 10:00:00',
				'post_category' => array( $this->ids['garden'] ),
			)
		);
		$this->ids['compost_en']  = $this->post_in(
			'en',
			array(
				'post_name'     => 'compost',
				'post_title'    => 'Compost',
				'post_date'     => '2026-01-04 10:00:00',
				'post_category' => array( $this->ids['news'] ),
			)
		);
		$this->ids['compost_de']  = $this->post_in(
			'de',
			array(
				'post_name'   => 'kompost',
				'post_title'  => 'Kompost',
				'post_status' => 'draft',
				'post_date'   => '2026-01-05 10:00:00',
			)
		);
		$this->ids['secret_fr']   = $this->post_in(
			'fr',
			array(
				'post_name'  => 'secret',
				'post_title' => 'Secret',
				'post_date'  => '2026-01-06 10:00:00',
			)
		);
		$this->link( 'post', $this->ids['seeds_en'], $this->ids['seeds_de'] );
		$this->link( 'post', $this->ids['compost_en'], $this->ids['compost_de'] );

		( new ImportedStrings() )->apply(
			Actor::system(),
			array(
				array(
					'edition'  => 'de',
					'original' => 'Read more',
					'text'     => 'Weiterlesen',
				),
				array(
					'edition'  => 'fr',
					'original' => 'Read more',
					'text'     => 'Lire la suite',
				),
			)
		);

		register_nav_menus( array( 'primary' => 'Primary' ) );
		$this->ids['menu'] = (int) wp_create_nav_menu( 'Main' );
		wp_update_nav_menu_item(
			$this->ids['menu'],
			0,
			array(
				'menu-item-object-id' => $this->ids['about'],
				'menu-item-object'    => 'page',
				'menu-item-type'      => 'post_type',
				'menu-item-status'    => 'publish',
			)
		);
		$this->ids['switcher'] = $this->polylang_switcher_item( $this->ids['menu'] );
		set_theme_mod( 'nav_menu_locations', array( 'primary' => $this->ids['menu'] ) );
		Placements::forget();
	}

	public function tear_down(): void {
		Strings::forget();
		Compiler::remove_all();
		Placements::forget();
		wp_dequeue_style( Assets::STYLE );
		wp_dequeue_script( Assets::DROPDOWN );
		delete_option( VisitorTexts::OPTION );
		VisitorTexts::forget();
		$this->unload_strings();

		// Undo every locale a test switched to.
		$restored = restore_previous_locale();
		while ( false !== $restored ) {
			$restored = restore_previous_locale();
		}

		remove_all_filters( 'locale' );
		unset( $GLOBALS['locale'] );

		parent::tear_down();
	}

	/**
	 * A language switcher item as Polylang's menu screen saves one.
	 *
	 * @param int                $menu     Menu ID.
	 * @param array<string,int>  $settings Polylang's options of the item.
	 * @return int
	 */
	protected function polylang_switcher_item( int $menu, array $settings = array() ): int {
		$item = (int) wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-type'   => 'custom',
				'menu-item-title'  => 'Languages',
				'menu-item-url'    => MenuItem::POLYLANG_URL,
				'menu-item-status' => 'publish',
			)
		);

		update_post_meta(
			$item,
			MenuItem::POLYLANG_META,
			$settings + array(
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

	/**
	 * Forget the loaded translations of the `polylang` text domain, as a new
	 * request would.
	 */
	protected function unload_strings(): void {
		unload_textdomain( Strings::DOMAIN, true );
		WP_Translation_Controller::get_instance()->unload_textdomain( Strings::DOMAIN );
	}

	/**
	 * The primary menu as the theme prints it.
	 *
	 * @return string
	 */
	protected function menu_html(): string {
		return (string) wp_nav_menu(
			array(
				'theme_location' => 'primary',
				'echo'           => false,
				'container'      => false,
				'fallback_cb'    => false,
			)
		);
	}
}
