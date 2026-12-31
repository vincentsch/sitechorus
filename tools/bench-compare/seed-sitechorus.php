<?php
/**
 * The SiteChorus lab of the comparison benchmark: German as a second
 * language at /de/, made through SiteChorus's own services as the lab's
 * bilingual site makes it.
 *
 * @package SiteChorus\Tools
 */

use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionService;
use SiteChorus\Media\MediaTextsService;
use SiteChorus\Menus\MenuVersionService;
use SiteChorus\Options\SiteTextsService;
use SiteChorus\Switcher\PlacementService;

require_once dirname( __DIR__ ) . '/lab/lab-person.php';

/**
 * Builds the SiteChorus site: a live German language at /de/, every post,
 * page and term written in its language and linked to its English
 * original as a translation, German image texts, the German version of the
 * primary menu, the language switcher at the end of both menus, and the
 * German site title and tagline.
 */
final class SiteChorusBenchSiteChorusSeed {

	/**
	 * Build the site.
	 *
	 * @return array{addresses:array<string,array<string,string>>}
	 */
	public static function build(): array {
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
					'prefix' => 'de',
				),
			)
		);
		$editions->launch( $person, 'de' );

		$main     = ( new EditionRegistry() )->main()->id;
		$language = static fn ( string $language ): string => 'en' === $language ? $main : 'de';
		$site     = new SiteChorusBenchSite(
			static fn ( array $postarr, string $lang ) => EditionContext::creating_in( $language( $lang ), static fn () => wp_insert_post( $postarr, true ) ),
			static fn ( string $name, string $taxonomy, string $slug, string $lang ) => EditionContext::creating_in( $language( $lang ), static fn () => wp_insert_term( $name, $taxonomy, array( 'slug' => $slug ) ) )
		);

		SiteChorusBenchSite::clear_defaults();

		$images  = $site->images();
		$english = $site->write( 'en' );
		$german  = $site->write( 'de' );
		$groups  = new TranslationGroups();

		foreach ( array(
			'post' => array( 'pages', 'posts' ),
			'term' => array( 'category', 'post_tag' ),
		) as $kind => $lists ) {
			foreach ( $lists as $list ) {
				foreach ( $english[ $list ] as $key => $id ) {
					$groups->link(
						$person,
						$kind,
						array(
							array( 'id' => $id ),
							array( 'id' => $german[ $list ][ $key ] ),
						)
					);
				}
			}
		}

		// One file per image, with German texts.
		SiteChorusBenchSite::featured_images( $english['posts'], $images );
		SiteChorusBenchSite::featured_images( $german['posts'], $images );
		$texts = new MediaTextsService();

		foreach ( SiteChorusBenchContent::IMAGES as $key => $image ) {
			$texts->update( $person, $images[ $key ], 'de', array( 'alt' => $image[3] ) );
		}

		$menu = SiteChorusBenchSite::menu( 'en', $english );
		SiteChorusBenchSite::locate_menu( $menu );
		( new MenuVersionService() )->translate( $person, $menu, 'de' );
		( new PlacementService() )->place( $person, 'menu' );

		SiteChorusBenchSite::widgets();
		SiteChorusBenchSite::reading( $english );
		( new SiteTextsService() )->update(
			$person,
			'de',
			array(
				'texts' => array(
					'blogname'        => SiteChorusBenchContent::SITE['title']['de'],
					'blogdescription' => SiteChorusBenchContent::SITE['tagline']['de'],
				),
			)
		);

		return array(
			'addresses' => array(
				'en' => SiteChorusBenchSite::english_addresses( $english ),
				'de' => array(
					'front'    => SiteChorusBenchSite::path( (string) get_permalink( $german['pages'][ SiteChorusBenchContent::FRONT_PAGE ] ) ),
					'article'  => SiteChorusBenchSite::path( (string) get_permalink( $german['posts'][ SiteChorusBenchContent::MEASURED_POST ] ) ),
					'category' => SiteChorusBenchSite::path( (string) get_term_link( $german['category'][ SiteChorusBenchContent::MEASURED_CATEGORY ], 'category' ) ),
				),
			),
		);
	}
}
