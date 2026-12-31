<?php
/**
 * Base class for tests of the export.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\Equivalents;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostRoles;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionService;
use SiteChorus\Editions\EditionsStore;
use SiteChorus\Export\Exporter;
use SiteChorus\Media\MediaTextsService;
use SiteChorus\Media\MediaVersionsService;
use SiteChorus\Menus\MenuVersionService;
use SiteChorus\Options\SiteTextsService;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Strings\Catalogue;
use SiteChorus\Strings\FoundText;
use SiteChorus\Strings\StringTranslation;

/**
 * A site with something in every section of the export: English, German and
 * hidden French; linked pages and categories, with a version in the trash,
 * a draft and an adapted version; choices, a menu, images, texts and
 * settings. A person whose name and address are easy to find manages it.
 */
abstract class ExportTestCase extends OAuthTestCase {

	use ImageFixtures;

	/**
	 * IDs of the site's objects, by name.
	 *
	 * @var array<string,int>
	 */
	protected array $ids = array();

	/**
	 * The person who manages the site and wrote its texts.
	 *
	 * @var int
	 */
	protected int $manager = 0;

	public function set_up(): void {
		parent::set_up();

		$this->manager = self::factory()->user->create(
			array(
				'role'         => 'administrator',
				'user_login'   => 'planted-login',
				'user_email'   => 'planted-address@example.org',
				'display_name' => 'Planted Name',
			)
		);
	}

	public function tear_down(): void {
		$this->set_permalink_structure( '' );

		parent::tear_down();
	}

	/**
	 * The export as a reader gets it: written as JSON and read again.
	 *
	 * @return array<string,mixed>
	 */
	protected function export(): array {
		$document = json_decode( Exporter::to_json( ( new Exporter() )->export( Actor::system() ) ), true );
		$this->assertIsArray( $document );

		return $document;
	}

	/**
	 * Build the site.
	 */
	protected function build_site(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$this->build_languages();
		$this->build_pages();
		$this->build_terms();
		$this->build_menu_and_images();
		$this->build_texts();
		$this->build_settings();
	}

	/**
	 * German lives at /de/ and lived at /deutsch/ before; French is hidden.
	 * New pages are translated into German by themselves, which names a
	 * translation source and the person who turned it on.
	 */
	private function build_languages(): void {
		$this->add_edition(
			'de',
			'German',
			true,
			array(
				'native_name' => 'Deutsch',
				'flag'        => 'de',
				'address'     => array(
					'mode'   => 'prefix',
					'prefix' => 'deutsch',
				),
			)
		);
		$this->add_edition(
			'fr',
			'French',
			false,
			array(
				'native_name'      => 'Français',
				'flag'             => 'fr',
				'fallback_locale'  => 'fr_CA',
				'fallback_edition' => 'de',
				'content_policy'   => 'fallback',
				'update_rule'      => 'draft',
			)
		);
		( new EditionService() )->update(
			Actor::system(),
			'de',
			array(
				'address' => array(
					'mode'   => 'prefix',
					'prefix' => 'de',
				),
			)
		);

		$document = ( new EditionRegistry() )->document();
		( new EditionsStore() )->save(
			$document->with(
				$document->get( 'de' )->with(
					array(
						'auto_translate_new' => array(
							'on'     => true,
							'source' => 'deepl',
							'by'     => $this->manager,
							'since'  => '2026-12-01T10:00:00Z',
						),
					)
				)
			)
		);
	}

	/**
	 * Pages with their versions, one of them in the trash and one a draft
	 * without a slug; a page left in English on purpose; and a page with an
	 * equivalent in German.
	 */
	private function build_pages(): void {
		$this->ids['about']    = $this->page( 'About us', 'about-us' );
		$this->ids['about_de'] = $this->page( 'Über uns', 'ueber-uns' );
		$this->ids['about_fr'] = $this->page( 'À propos', 'a-propos' );
		$this->ids['team']     = $this->page( 'Team', 'team', array( 'post_parent' => $this->ids['about'] ) );
		$this->ids['team_de']  = $this->page( 'Mannschaft', 'mannschaft', array( 'post_parent' => $this->ids['about_de'] ) );
		$this->ids['jobs']     = $this->page( 'Jobs', 'jobs' );
		$this->ids['jobs_de']  = $this->page(
			'Stellen',
			'',
			array(
				'post_status' => 'draft',
				'post_parent' => $this->ids['about_de'],
			)
		);
		$this->ids['imprint']  = $this->page( 'Imprint', 'imprint' );
		$this->ids['shop']     = $this->page( 'Shop in Leeds', 'shop' );
		$this->ids['shop_de']  = $this->page( 'Laden in Bremen', 'laden' );

		$this->link_versions(
			'post',
			array(
				'en' => 'about',
				'de' => 'about_de',
				'fr' => 'about_fr',
			)
		);
		$this->link_versions(
			'post',
			array(
				'en' => 'team',
				'de' => 'team_de',
			)
		);
		$this->link_versions(
			'post',
			array(
				'en' => 'jobs',
				'de' => 'jobs_de',
			)
		);
		( new EditionAssignments() )->assign( Actor::system(), ObjectRef::post( $this->ids['shop_de'] ), 'de' );

		// An origin as it was stored before origins had a prefix.
		update_post_meta( $this->ids['about_de'], GroupMeta::ORIGIN, 'wordpress-ai' );
		update_post_meta( $this->ids['about_fr'], GroupMeta::ORIGIN, 'machine:deepl' );
		( new PostRoles() )->set( Actor::system(), ObjectRef::post( $this->ids['about_fr'] ), 'adaptation' );
		( new Equivalents() )->set( Actor::system(), ObjectRef::post( $this->ids['shop'] ), array( 'de' => $this->ids['shop_de'] ) );
		wp_trash_post( $this->ids['team_de'] );

		( new LeftUntranslated() )->set( Actor::system(), ObjectRef::post( $this->ids['imprint'] ), 'fr', true );
		( new LeftUntranslated() )->set( Actor::system(), ObjectRef::post( $this->ids['imprint'] ), 'de', true );
	}

	/**
	 * Categories with their German versions, and a tag left in English.
	 */
	private function build_terms(): void {
		$this->ids['news']      = $this->term( 'category', 'News', 'news' );
		$this->ids['news_de']   = $this->term( 'category', 'Nachrichten', 'nachrichten' );
		$this->ids['garden']    = $this->term( 'category', 'Garden', 'garden', $this->ids['news'] );
		$this->ids['garden_de'] = $this->term( 'category', 'Garten', 'garten', $this->ids['news_de'] );
		$this->ids['leeds']     = $this->term( 'post_tag', 'Leeds', 'leeds' );

		$this->link_versions(
			'term',
			array(
				'en' => 'news',
				'de' => 'news_de',
			)
		);
		$this->link_versions(
			'term',
			array(
				'en' => 'garden',
				'de' => 'garden_de',
			)
		);

		( new LeftUntranslated() )->set( Actor::system(), ObjectRef::term( $this->ids['leeds'] ), 'de', true );
	}

	/**
	 * A menu with a German version, an image with texts and a version, one
	 * with texts only and one with a version only.
	 */
	private function build_menu_and_images(): void {
		$this->ids['menu'] = (int) wp_create_nav_menu( 'Main' );
		wp_update_nav_menu_item(
			$this->ids['menu'],
			0,
			array(
				'menu-item-title'     => 'About us',
				'menu-item-object'    => 'page',
				'menu-item-object-id' => $this->ids['about'],
				'menu-item-type'      => 'post_type',
				'menu-item-status'    => 'publish',
			)
		);
		$this->ids['menu_de'] = (int) ( new MenuVersionService() )->translate( Actor::system(), $this->ids['menu'], 'de' )['menu']['id'];

		foreach ( array( 'garden_photo', 'poster', 'poster_de', 'map', 'map_de' ) as $image ) {
			$this->ids[ $image ] = $this->image_with_sizes( str_replace( '_', '-', $image ), 1200, 800 );
		}

		$texts = new MediaTextsService();
		$texts->update(
			Actor::system(),
			$this->ids['garden_photo'],
			'fr',
			array( 'alt' => 'Notre jardin' )
		);
		$texts->update(
			Actor::system(),
			$this->ids['garden_photo'],
			'de',
			array(
				'alt'     => 'Unser Garten',
				'caption' => 'Im <em>Juni</em>',
			)
		);
		$texts->update( Actor::system(), $this->ids['poster'], 'de', array( 'title' => 'Plakat' ) );

		$versions = new MediaVersionsService();
		$versions->set( Actor::system(), $this->ids['poster'], 'de', $this->ids['poster_de'] );
		$versions->set( Actor::system(), $this->ids['map'], 'de', $this->ids['map_de'] );
	}

	/**
	 * Theme texts with translations by a person, a run and an import, one
	 * with a context, one with plural forms and one nobody translated; and
	 * the site's title and tagline.
	 */
	private function build_texts(): void {
		$catalogue = new Catalogue();
		$texts     = array(
			'read_more' => new FoundText( 'birkenhof', 'Read more' ),
			'button'    => new FoundText( 'birkenhof', 'Read more', 'button' ),
			'trees'     => new FoundText( 'birkenhof', '%s tree', '', '%s trees' ),
			'untouched' => new FoundText( 'birkenhof', 'Nobody translated this' ),
		);
		$ids       = $catalogue->record( array_values( $texts ), 'theme', 'birkenhof', '2026-11-20 08:00:00' );

		foreach ( array(
			array( 'read_more', 'de', array( 'Weiterlesen' ), StringTranslation::BY_PERSON, '2026-12-01 10:00:00' ),
			array( 'read_more', 'fr', array( 'Lire la suite' ), StringTranslation::BY_RUN, '2026-12-02 10:00:00' ),
			array( 'button', 'de', array( 'Mehr' ), StringTranslation::BY_IMPORT, '2026-12-03 10:00:00' ),
			array( 'trees', 'de', array( '%s Baum', '%s Bäume' ), StringTranslation::BY_PERSON, '2026-12-04 10:00:00' ),
		) as $translation ) {
			list( $name, $edition, $forms, $origin, $time ) = $translation;
			$catalogue->save( new StringTranslation( $ids[ $texts[ $name ]->hash() ], $edition, $forms, null !== $texts[ $name ]->plural, $origin, $this->manager, $time ) );
		}

		( new SiteTextsService() )->update(
			Actor::system(),
			'de',
			array(
				'texts' => array(
					'blogname'        => 'Birkengarten',
					'blogdescription' => 'Gärten für jede Jahreszeit',
				),
			)
		);
	}

	/**
	 * Every setting changed from its default, and source settings, which
	 * the export leaves out.
	 */
	private function build_settings(): void {
		$service = new SettingsService();
		$service->update( Actor::system(), array( 'bases' => array( 'de' => array( 'taxonomies' => array( 'category' => 'thema' ) ) ) ) );
		$service->update(
			Actor::system(),
			array(
				'translatable_post_types'            => array( 'page', 'post' ),
				'translatable_taxonomies'            => array( 'category', 'post_tag' ),
				'untranslated_post_types'            => array( 'post' ),
				'untranslated_taxonomies'            => array( 'post_tag' ),
				'translatable_meta_keys'             => array( 'subtitle' ),
				'copied_meta_keys'                   => array( 'layout' ),
				'ignored_meta_keys'                  => array( 'internal_note' ),
				'glossary'                           => array(
					array(
						'term'         => 'raised bed',
						'translations' => array(
							'fr' => 'potager surélevé',
							'de' => 'Hochbeet',
						),
						'note'         => 'Always this word.',
					),
				),
				'translation_notes'                  => array(
					'de' => array(
						'form_of_address' => 'formal',
						'instructions'    => 'Short sentences.',
						'readers'         => 'Austria',
						'measurements'    => 'as_written',
						'local_facts'     => 'keep',
					),
					'fr' => array( 'form_of_address' => 'informal' ),
				),
				'bases'                              => array(
					'de' => array(
						'taxonomies' => array( 'category' => 'themen' ),
						'author'     => 'autor',
					),
				),
				'x_default'                          => 'de',
				'suggestion'                         => array(
					'enabled'           => true,
					'position'          => 'top',
					'home_when_missing' => true,
					'texts'             => array( 'de' => array( 'message' => 'Diese Seite gibt es auch auf Deutsch.' ) ),
				),
				'setup'                              => array( 'translate_by_hand' => true ),
				'roles'                              => array( 'author' => array( 'translate' => true ) ),
				'run_paid_jobs_without_confirmation' => true,
				'keep_activity'                      => '2_years',
				'keep_old_change_records'            => 'forever',
				'delete_data_on_uninstall'           => true,
				'indexnow'                           => array( 'enabled' => true ),
			)
		);

		$store = new SettingsStore();
		$store->save(
			$store->get()->with_monthly_cap( 'deepl', 54321 )->with_auto_update(
				'deepl',
				array(
					'on'    => true,
					'by'    => $this->manager,
					'since' => '2026-12-01T10:00:00Z',
				)
			)
		);
	}

	/**
	 * A published page by the manager.
	 *
	 * @param string              $title Title.
	 * @param string              $slug  Slug.
	 * @param array<string,mixed> $args  More fields.
	 * @return int
	 */
	protected function page( string $title, string $slug, array $args = array() ): int {
		return self::factory()->post->create(
			$args + array(
				'post_type'   => 'page',
				'post_title'  => $title,
				'post_name'   => $slug,
				'post_status' => 'publish',
				'post_author' => $this->manager,
			)
		);
	}

	/**
	 * A term.
	 *
	 * @param string $taxonomy  Taxonomy.
	 * @param string $name      Name.
	 * @param string $slug      Slug.
	 * @param int    $parent_id Parent, 0 for none.
	 * @return int
	 */
	protected function term( string $taxonomy, string $name, string $slug, int $parent_id = 0 ): int {
		return self::factory()->term->create(
			array(
				'taxonomy' => $taxonomy,
				'name'     => $name,
				'slug'     => $slug,
				'parent'   => $parent_id,
			)
		);
	}

	/**
	 * Link versions of one page or term; the first is the original.
	 *
	 * @param string               $kind  `post` or `term`.
	 * @param array<string,string> $names Names in `$ids` by edition.
	 */
	protected function link_versions( string $kind, array $names ): void {
		$members = array();

		foreach ( $names as $edition => $name ) {
			$members[] = array(
				'id'      => $this->ids[ $name ],
				'edition' => $edition,
			);
		}

		( new TranslationGroups() )->link( Actor::system(), $kind, $members );
	}
}
