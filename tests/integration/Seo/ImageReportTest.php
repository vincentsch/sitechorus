<?php
/**
 * `GET /seo/images` and the report behind it.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Seo;

use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Media\MediaReferences;
use SiteChorus\Media\MediaTextsService;
use SiteChorus\Media\MediaVersionsService;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\ImageReport;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\WordCounts;
use SiteChorus\Tests\Support\ApiTestCase;
use SiteChorus\Tests\Support\ImageFixtures;

final class ImageReportTest extends ApiTestCase {

	use ImageFixtures;

	/**
	 * Fixture IDs.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	private int $admin;

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'fr', 'French', false );
		$this->admin = $this->admin();

		$texts = new MediaTextsService();

		// German alt text: translated.
		$this->ids['tomatoes'] = $this->image_with_sizes( 'tomatoes', 600, 400, array( 'alt' => 'Tomatoes' ) );
		$texts->update( Actor::system(), $this->ids['tomatoes'], 'de', array( 'alt' => 'Tomaten' ) );
		// Only the English alt text: main_language.
		$this->ids['beans'] = $this->image_with_sizes( 'beans', 600, 400, array( 'alt' => 'Beans' ) );
		// No alt text at all: none.
		$this->ids['soil'] = $this->image_with_sizes( 'soil', 600, 400 );
		// A French version but no German one.
		$this->ids['chart'] = $this->image_with_sizes( 'chart', 600, 400, array( 'alt' => 'Chart' ) );
		$texts->update( Actor::system(), $this->ids['chart'], 'de', array( 'alt' => 'Diagramm' ) );
		$this->ids['chart_fr'] = $this->image_with_sizes( 'graphique', 600, 400 );
		( new MediaVersionsService() )->set( Actor::system(), $this->ids['chart'], 'fr', $this->ids['chart_fr'] );
		// A German version.
		$this->ids['logo'] = $this->image_with_sizes( 'logo', 600, 200, array( 'alt' => 'Logo' ) );
		$texts->update( Actor::system(), $this->ids['logo'], 'de', array( 'alt' => 'Logo' ) );
		$this->ids['logo_de'] = $this->image_with_sizes( 'logo-de', 600, 200 );
		( new MediaVersionsService() )->set( Actor::system(), $this->ids['logo'], 'de', $this->ids['logo_de'] );

		$this->ids['english'] = $this->post( 'en', 'publish', array( 'tomatoes', 'beans', 'soil' ) );
		$this->ids['german']  = $this->post( 'de', 'publish', array( 'tomatoes', 'beans', 'soil', 'chart', 'logo' ) );
		// Drafts and posts of other languages add nothing.
		$this->post( 'de', 'draft', array( 'chart_fr' ) );
		$this->post( 'fr', 'publish', array( 'logo_de' ) );
	}

	/**
	 * A post in a language with the images its pages show.
	 *
	 * @param string       $edition Edition.
	 * @param string       $status  Status.
	 * @param list<string> $images  Keys of the images, the first as its featured image.
	 * @return int
	 */
	private function post( string $edition, string $status, array $images ): int {
		$post = self::factory()->post->create( array( 'post_status' => $status ) );

		if ( 'en' !== $edition ) {
			( new EditionAssignments() )->assign( Actor::system(), ObjectRef::post( $post ), $edition );
		}

		set_post_thumbnail( $post, $this->ids[ $images[0] ] );
		MediaReferences::store( $post, array_map( fn ( string $key ): int => $this->ids[ $key ], $images ) );

		return $post;
	}

	public function test_the_report_counts_the_languages_own_images_and_lists_what_is_missing(): void {
		$this->login_with_application_password( $this->admin );

		$report = $this->data( $this->api( 'GET', '/seo/images', array( 'edition' => 'de' ) ) );

		$this->assertSame( 'de', $report['edition'] );
		$this->assertSame( 5, $report['images'] );
		$this->assertSame( 2, $report['alt_missing'] );
		$this->assertSame( 1, $report['version_missing'] );
		$this->assertSame( '2 of 5 images on German pages have no German alt text. 1 image has a version in French but not in German.', $report['sentence'] );
		$this->assertSame(
			array(
				array(
					'id'              => $this->ids['beans'],
					'title'           => 'beans',
					'alt'             => ImageReport::MAIN_LANGUAGE,
					'version'         => null,
					'version_missing' => false,
				),
				array(
					'id'              => $this->ids['soil'],
					'title'           => 'soil',
					'alt'             => ImageReport::NONE,
					'version'         => null,
					'version_missing' => false,
				),
				array(
					'id'              => $this->ids['chart'],
					'title'           => 'chart',
					'alt'             => ImageReport::TRANSLATED,
					'version'         => null,
					'version_missing' => true,
				),
			),
			$report['items']
		);
		$this->assertNull( $report['next_cursor'] );
	}

	public function test_an_image_with_a_version_and_an_alt_text_is_counted_but_not_listed(): void {
		$report = ( new ImageReport() )->for_edition( Actor::system(), 'de', 200 );

		$this->assertNotContains( $this->ids['logo'], array_column( $report['items'], 'id' ) );
		$this->assertNotContains( $this->ids['tomatoes'], array_column( $report['items'], 'id' ) );

		( new MediaVersionsService() )->remove( Actor::system(), $this->ids['logo'], 'de' );
		( new MediaVersionsService() )->set( Actor::system(), $this->ids['logo'], 'fr', $this->ids['logo_de'] );

		$report = ( new ImageReport() )->for_edition( Actor::system(), 'de', 200 );
		$logo   = array_values( array_filter( $report['items'], fn ( array $item ): bool => $this->ids['logo'] === $item['id'] ) );

		$this->assertSame( 2, $report['version_missing'] );
		$this->assertTrue( $logo[0]['version_missing'] );
		$this->assertStringContainsString( '2 images have a version in French but not in German.', $report['sentence'] );
	}

	public function test_the_main_language_judges_its_own_alt_texts_and_never_misses_a_version(): void {
		$report = ( new ImageReport() )->for_edition( Actor::system(), 'en', 200 );

		$this->assertSame( 3, $report['images'] );
		$this->assertSame( 1, $report['alt_missing'] );
		$this->assertSame( 0, $report['version_missing'] );
		$this->assertSame( array( $this->ids['soil'] ), array_column( $report['items'], 'id' ) );
		$this->assertSame( '1 of 3 images on English pages has no English alt text.', $report['sentence'] );
	}

	public function test_items_follow_the_list_rule(): void {
		$this->login_with_application_password( $this->admin );

		$first = $this->data(
			$this->api(
				'GET',
				'/seo/images',
				array(
					'edition' => 'de',
					'limit'   => 2,
				)
			)
		);
		$this->assertSame( array( $this->ids['beans'], $this->ids['soil'] ), array_column( $first['items'], 'id' ) );
		$this->assertIsString( $first['next_cursor'] );
		$this->assertSame( 5, $first['images'], 'The counts cover every image on every page.' );

		$second = $this->data(
			$this->api(
				'GET',
				'/seo/images',
				array(
					'edition' => 'de',
					'limit'   => 2,
					'cursor'  => $first['next_cursor'],
				)
			)
		);
		$this->assertSame( array( $this->ids['chart'] ), array_column( $second['items'], 'id' ) );
		$this->assertNull( $second['next_cursor'] );

		$this->assert_error(
			$this->api(
				'GET',
				'/seo/images',
				array(
					'edition' => 'de',
					'cursor'  => 'not-a-cursor',
				)
			),
			400,
			'sitechorus_invalid_cursor'
		);
	}

	public function test_hidden_and_unknown_languages(): void {
		$this->login_with_application_password( $this->admin );

		$french = $this->data( $this->api( 'GET', '/seo/images', array( 'edition' => 'fr' ) ) );
		$this->assertSame( 1, $french['images'], 'People who may translate see the hidden language.' );

		$this->assert_error( $this->api( 'GET', '/seo/images', array( 'edition' => 'it' ) ), 404, 'sitechorus_edition_not_found' );

		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->login_with_application_password( $author );
		$this->assert_error( $this->api( 'GET', '/seo/images', array( 'edition' => 'de' ) ), 403, 'sitechorus_forbidden' );
	}

	public function test_while_images_are_still_being_listed_the_report_says_so_before_any_count(): void {
		$this->login_with_application_password( $this->admin );
		$done = array(
			'state' => 'done',
			'left'  => 0,
		);
		$this->assertSame( $done, $this->data( $this->api( 'GET', '/seo/images', array( 'edition' => 'de' ) ) )['index'] );

		// After an update, one page still waits for the background count.
		do {
			( new WordCounts() )->run_batch();
		} while ( ( new WordCounts() )->remaining() > 0 );

		update_option( WordCounts::STATE_OPTION, 'pending', false );
		delete_post_meta( $this->ids['german'], WordCounts::META );

		$report = $this->data( $this->api( 'GET', '/seo/images', array( 'edition' => 'de' ) ) );
		$this->assertSame(
			array(
				'state' => 'building',
				'left'  => 1,
			),
			$report['index']
		);
		$this->assertStringStartsWith( 'SiteChorus is still reading the images of 1 page, so these counts are not complete yet. ', $report['sentence'] );

		// "No images" would not be known yet.
		wp_delete_post( $this->ids['english'], true );
		$this->assertSame( 'SiteChorus is still reading the images of 1 page, so these counts are not complete yet.', ( new ImageReport() )->for_edition( Actor::system(), 'en' )['sentence'] );

		( new WordCounts() )->run_batch();
		$this->assertSame( $done, ( new ImageReport() )->for_edition( Actor::system(), 'de' )['index'] );
		$this->assertSame( 'English pages show no images from the media library.', ( new ImageReport() )->for_edition( Actor::system(), 'en' )['sentence'] );
	}

	public function test_a_language_without_images_says_so(): void {
		$this->add_edition( 'it', 'Italian' );

		try {
			$report = ( new ImageReport() )->for_edition( Actor::system(), 'it' );
		} catch ( ServiceError $error ) {
			$this->fail( $error->getMessage() );
		}

		$this->assertSame( 0, $report['images'] );
		$this->assertSame( array(), $report['items'] );
		$this->assertSame( 'Italian pages show no images from the media library.', $report['sentence'] );
	}
}
