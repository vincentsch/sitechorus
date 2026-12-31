<?php
/**
 * The market routes: market details, the market-page mark, the setting and
 * discovery, checked against the OpenAPI document.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Markets;

use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Tests\Support\ApiTestCase;

final class MarketRoutesTest extends ApiTestCase {

	public function set_up(): void {
		parent::set_up();

		MarketPages::forget();
		$this->set_permalink_structure( '/%postname%/' );
		$this->login_with_application_password( $this->admin() );
		$this->add_edition( 'de', 'German', true, array( 'locale' => 'de_DE' ) );
		$this->add_edition(
			'de-at',
			'German (Austria)',
			true,
			array(
				'language'         => 'de-AT',
				'locale'           => 'de_AT',
				'address'          => array(
					'mode'   => 'prefix',
					'prefix' => 'at',
				),
				'fallback_edition' => 'de',
			)
		);
	}

	public function tear_down(): void {
		MarketPages::forget();

		parent::tear_down();
	}

	/**
	 * Give German (Austria) its market details and market pages of pages.
	 */
	private function make_market(): void {
		$this->assertSame(
			200,
			$this->api(
				'PUT',
				'/editions/de-at/market',
				array(),
				array(
					'country'  => 'AT',
					'currency' => 'EUR',
				)
			)->get_status()
		);
		$this->assertSame( 200, $this->api( 'PATCH', '/editions/de-at', array(), array( 'content_policy' => 'market_pages' ) )->get_status() );
		$this->assertSame( 200, $this->api( 'PATCH', '/settings', array(), array( 'market_page_post_types' => array( 'page' ) ) )->get_status() );
		MarketPages::forget();
	}

	/**
	 * An English page with a published German version.
	 *
	 * @return array{0:int,1:int} English and German page IDs.
	 */
	private function pair(): array {
		$english = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_title'  => 'Imprint',
				'post_name'   => 'imprint',
				'post_status' => 'publish',
			)
		);
		$german  = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_title'  => 'Impressum',
				'post_name'   => 'impressum',
				'post_status' => 'publish',
			)
		);
		( new EditionAssignments() )->assign( Actor::system(), ObjectRef::post( $german ), 'de' );
		( new TranslationGroups() )->link(
			Actor::system(),
			ObjectRef::POST,
			array(
				array( 'id' => $english ),
				array( 'id' => $german ),
			)
		);

		return array( $english, $german );
	}

	public function test_market_details_are_set_with_a_dry_run_first_and_say_what_they_are(): void {
		$before = $this->snapshot();
		$dry    = $this->data(
			$this->api(
				'PUT',
				'/editions/de-at/market',
				array( 'dry_run' => 'true' ),
				array(
					'country'  => 'AT',
					'currency' => 'EUR',
					'data'     => array( 'partner_tag' => 'at-21' ),
				)
			)
		);

		$this->assertTrue( $dry['dry_run'] );
		$this->assertTrue( $dry['changed'] );
		$this->assertSame( array( 'German (Austria) gets market details: Austria, Euro, metric units, and 1 extra detail.' ), $dry['summary'] );
		$this->assertSame( $before, $this->snapshot(), 'A dry run changes nothing.' );

		$done = $this->data(
			$this->api(
				'PUT',
				'/editions/de-at/market',
				array(),
				array(
					'country'  => 'AT',
					'currency' => 'EUR',
					'data'     => array(
						'partner_tag' => 'at-21',
						'vat_rate'    => 20,
					),
				)
			)
		);

		$this->assertSame( array( 'German (Austria) now has market details: Austria, Euro, metric units, and 2 extra details.' ), $done['summary'] );
		$this->assertSame(
			array(
				'country'  => 'AT',
				'currency' => 'EUR',
				'units'    => 'metric',
				'data'     => array(
					'partner_tag' => 'at-21',
					'vat_rate'    => 20,
				),
			),
			( new EditionRegistry() )->get( 'de-at' )->market,
			'Numbers keep their type; units default to metric.'
		);
		$this->assertSame( 'edition_updated', $this->activity_actions()[ count( $this->activity_actions() ) - 1 ] );

		$other = $this->data( $this->api( 'PUT', '/editions/de-at/market', array(), array( 'country' => 'DE' ) ) );
		$this->assertSame( 'The country, Germany, differs from the language\'s region, Austria.', $other['summary'][1], 'Allowed, and said.' );
	}

	public function test_market_details_that_are_not_valid_are_refused_by_field(): void {
		$response = $this->api( 'PUT', '/editions/de-at/market', array(), array( 'country' => 'Austria' ) );
		$error    = $this->assert_error( $response, 400, 'sitechorus_invalid_market' );

		$this->assertSame( 'market.country', $error['data']['details']['errors'][0]['field'] );
		$this->assert_error( $this->api( 'PUT', '/editions/xx/market', array(), array( 'country' => 'AT' ) ), 404, 'sitechorus_edition_not_found' );
	}

	public function test_market_pages_need_market_details_and_never_the_main_language(): void {
		$this->assert_error( $this->api( 'PATCH', '/editions/de-at', array(), array( 'content_policy' => 'market_pages' ) ), 409, 'sitechorus_market_required' );

		$main = $this->assert_error( $this->api( 'PATCH', '/editions/en', array(), array( 'content_policy' => 'market_pages' ) ), 400, 'sitechorus_invalid_setting' );
		$this->assertSame( 'The main language cannot show market pages, because they come from it.', $main['data']['details']['errors'][0]['message'] );

		// Both in one request are fine.
		$both = $this->api(
			'PATCH',
			'/editions/de-at',
			array(),
			array(
				'market'         => array( 'country' => 'AT' ),
				'content_policy' => 'market_pages',
			)
		);
		$this->assertSame( 200, $both->get_status(), (string) wp_json_encode( $both->get_data() ) );

		// Removing them is refused while it shows market pages; the next step names the policy.
		$refused = $this->assert_error( $this->api( 'DELETE', '/editions/de-at/market' ), 409, 'sitechorus_market_required' );
		$this->assertStringContainsString( 'content_policy', $refused['data']['next_step']['text'] );
		$this->assert_error( $this->api( 'PATCH', '/editions/de-at', array(), array( 'market' => null ) ), 409, 'sitechorus_market_required' );

		$this->assertSame( 200, $this->api( 'PATCH', '/editions/de-at', array(), array( 'content_policy' => 'hide' ) )->get_status() );
		$dry = $this->data( $this->api( 'DELETE', '/editions/de-at/market', array( 'dry_run' => 'true' ) ) );
		$this->assertSame( array( 'The market details of German (Austria) would be removed.' ), $dry['summary'] );
		$this->assertNotNull( ( new EditionRegistry() )->get( 'de-at' )->market );

		$done = $this->data( $this->api( 'DELETE', '/editions/de-at/market' ) );
		$this->assertSame( array( 'Removed the market details of German (Austria).' ), $done['summary'] );
		$this->assertNull( ( new EditionRegistry() )->get( 'de-at' )->market );
	}

	public function test_a_language_stored_with_an_odd_combination_keeps_saving_its_other_fields(): void {
		$store = json_decode( (string) get_option( 'sitechorus_editions' ), true );
		foreach ( $store['editions'] as $index => $edition ) {
			if ( 'de-at' === $edition['id'] ) {
				$store['editions'][ $index ]['content_policy'] = 'market_pages';
			}
		}
		update_option( 'sitechorus_editions', wp_json_encode( $store ) );

		$response = $this->api( 'PATCH', '/editions/de-at', array(), array( 'name' => 'Austrian German' ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
	}

	public function test_the_policy_sentences_name_the_language_that_stands_in(): void {
		$this->assertSame( 200, $this->api( 'PATCH', '/editions/de-at', array(), array( 'content_policy' => 'fallback' ) )->get_status() );
		$this->assertSame(
			'German (Austria) lists show the German page where a German (Austria) one is missing. Search engines are asked not to index German (Austria) pages that show only German content.',
			$this->data( $this->api( 'GET', '/editions/de-at' ) )['content_policy_text'],
			'Its fallback stands in, not the main language.'
		);

		$this->make_market();
		$this->assertSame(
			'German (Austria) shows the chosen kinds of German pages at its own address, with its own details, where it has no version of its own. Other pages and posts stay at their German address.',
			$this->data( $this->api( 'GET', '/editions/de-at' ) )['content_policy_text']
		);
	}

	public function test_discovery_and_the_setting(): void {
		$this->assertTrue( $this->data( $this->api( 'GET', '/' ) )['features']['markets'] );

		$refused = $this->assert_error( $this->api( 'PATCH', '/settings', array(), array( 'market_page_post_types' => array( 'page', 'attachment', 'wp_template' ) ) ), 400, 'sitechorus_invalid_setting' );
		$this->assertSame( 'market_page_post_types', $refused['data']['details']['field'] );
		$this->assertSame( array( 'attachment', 'wp_template' ), $refused['data']['details']['types'] );

		$this->assertSame( 200, $this->api( 'PATCH', '/settings', array(), array( 'market_page_post_types' => array( 'page' ) ) )->get_status() );
		$this->assertSame( array( 'page' ), $this->data( $this->api( 'GET', '/settings' ) )['market_page_post_types'] );

		// The archives to show: translated taxonomies with public archives, none by default.
		register_taxonomy(
			'shelf',
			array( 'page' ),
			array(
				'public' => false,
				'labels' => array( 'name' => 'Shelves' ),
			)
		);
		$this->assertSame( array(), $this->data( $this->api( 'GET', '/settings' ) )['market_page_taxonomies'] );
		$refused = $this->assert_error( $this->api( 'PATCH', '/settings', array(), array( 'market_page_taxonomies' => array( 'category', 'shelf', 'nav_menu' ) ) ), 400, 'sitechorus_invalid_setting' );
		unregister_taxonomy( 'shelf' );
		$this->assertSame( 'market_page_taxonomies', $refused['data']['details']['field'] );
		$this->assertSame( array( 'shelf', 'nav_menu' ), $refused['data']['details']['types'] );
		$this->assertSame( 200, $this->api( 'PATCH', '/settings', array(), array( 'market_page_taxonomies' => array( 'category' ) ) )->get_status() );
		$this->assertSame( array( 'category' ), $this->data( $this->api( 'GET', '/settings' ) )['market_page_taxonomies'] );
	}

	public function test_a_taxonomy_that_stops_being_translated_leaves_the_market_by_itself(): void {
		$this->assertSame( 200, $this->api( 'PATCH', '/settings', array(), array( 'market_page_taxonomies' => array( 'category', 'post_tag' ) ) )->get_status() );
		$this->assertSame( 200, $this->api( 'PATCH', '/settings', array(), array( 'translatable_taxonomies' => array( 'category' ) ) )->get_status() );
		$this->assertSame( array( 'category' ), $this->data( $this->api( 'GET', '/settings' ) )['market_page_taxonomies'] );

		// Named together with the list that drops it, it is refused at its field.
		$refused = $this->assert_error(
			$this->api(
				'PATCH',
				'/settings',
				array(),
				array(
					'translatable_taxonomies' => array( 'post_tag' ),
					'market_page_taxonomies'  => array( 'category' ),
				)
			),
			400,
			'sitechorus_invalid_setting'
		);
		$this->assertSame( 'market_page_taxonomies', $refused['data']['details']['field'] );
	}

	public function test_a_page_is_left_out_of_a_market_and_shown_again(): void {
		$this->make_market();
		list( $english, $german ) = $this->pair();
		$path                     = '/content/post/' . $english . '/market-page';

		$before = $this->snapshot();
		$dry    = $this->data(
			$this->api(
				'POST',
				$path,
				array(),
				array(
					'edition' => 'de-at',
					'shown'   => false,
					'dry_run' => true,
				)
			)
		);
		$this->assertTrue( $dry['dry_run'] );
		$this->assertTrue( $dry['changed'] );
		$this->assertSame( 'left_untranslated', $dry['status'] );
		$this->assertSame( 'market', $dry['left_untranslated_by'] );
		$this->assertSame( array( 'left_out', null ), array( $dry['market_reason'], $dry['taken_by'] ) );
		$this->assertSame( array( '/at/impressum/ would lead to /de/impressum/.' ), $dry['summary'], 'The German version shown there, at its own address.' );
		$this->assertSame( $before, $this->snapshot() );

		$done = $this->data(
			$this->api(
				'POST',
				$path,
				array(),
				array(
					'edition' => 'de-at',
					'shown'   => false,
				)
			)
		);
		$this->assertSame( 'market_page', $done['action'] );
		$this->assertSame( array( 'left_out', null ), array( $done['market_reason'], $done['taken_by'] ) );
		$this->assertSame( array( '/at/impressum/ now leads to /de/impressum/.' ), $done['summary'] );
		$this->assertSame( array( 'de-at' ), MarketPages::marked( $english ) );

		$entry = ( new ActivityLog() )->recent( Actor::system(), 1 )[0];
		$this->assertSame( 'market_page_changed', $entry['action'] );
		$this->assertSame( 'translations', $entry['kind'] );
		$this->assertSame( 'Left "Imprint" out of German (Austria).', $entry['message'] );

		$again = $this->data(
			$this->api(
				'POST',
				$path,
				array(),
				array(
					'edition' => 'de-at',
					'shown'   => false,
				)
			)
		);
		$this->assertFalse( $again['changed'] );

		$shown = $this->data(
			$this->api(
				'POST',
				$path,
				array(),
				array(
					'edition' => 'de-at',
					'shown'   => true,
				)
			)
		);
		$this->assertSame( 'market_page', $shown['status'] );
		$this->assertSame( array( null, null ), array( $shown['market_reason'], $shown['taken_by'] ) );
		$this->assertSame( 'http://example.org/at/impressum/', $shown['url'] );
		$this->assertSame( array( '/at/impressum/ is a market page now.' ), $shown['summary'] );
		$this->assertSame( array(), MarketPages::marked( $english ) );
		$this->assertSame( 'Set "Imprint" to be shown in German (Austria) again.', ( new ActivityLog() )->recent( Actor::system(), 1 )[0]['message'] );

		// The content list says the same.
		$listed = $this->data(
			$this->api(
				'GET',
				'/content',
				array(
					'edition' => 'de-at',
					'status'  => 'market_page',
				)
			)
		);
		$this->assertSame( array( $english ), array_column( $listed['items'], 'id' ) );
		$this->assertSame( 'http://example.org/at/impressum/', $listed['items'][0]['translations']['de-at']['url'] );
		$this->assertSame( 'market_page', $this->data( $this->api( 'GET', '/content/post/' . $german ) )['members']['de-at']['status'], 'The German version\'s view says the same of the group.' );
		$this->assertSame( 'http://example.org/at/impressum/', $this->data( $this->api( 'GET', '/content/post/' . $english ) )['members']['de-at']['url'] );
	}

	public function test_the_answer_for_a_page_with_a_version_in_the_market_says_what_visitors_see(): void {
		$this->make_market();
		list( $english ) = $this->pair();
		$austrian        = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_title'  => 'Impressum (AT)',
				'post_name'   => 'impressum-at',
				'post_status' => 'draft',
			)
		);
		( new EditionAssignments() )->assign( Actor::system(), ObjectRef::post( $austrian ), 'de-at' );
		( new TranslationGroups() )->link(
			Actor::system(),
			ObjectRef::POST,
			array(
				array( 'id' => $english ),
				array( 'id' => $austrian ),
			)
		);
		MarketPages::forget();

		$set = fn ( bool $shown ): array => $this->data(
			$this->api(
				'POST',
				'/content/post/' . $english . '/market-page',
				array(),
				array(
					'edition' => 'de-at',
					'shown'   => $shown,
				)
			)
		);

		// Only a draft there: visitors keep getting the market page, or the page's own address once it is left out.
		$left = $set( false );
		$this->assertSame( 'draft', $left['status'] );
		$this->assertNull( $left['url'] );
		$this->assertSame(
			array(
				'/at/impressum/ now leads to /de/impressum/.',
				'Its own version in German (Austria) is not published yet. Once it is, it is shown there instead.',
			),
			$left['summary']
		);

		$shown = $set( true );
		$this->assertSame( 'draft', $shown['status'] );
		$this->assertNull( $shown['left_untranslated_by'] );
		$this->assertSame( 'http://example.org/at/impressum/', $shown['url'] );
		$this->assertSame(
			array(
				'/at/impressum/ is a market page now.',
				'Its own version in German (Austria) is not published yet. Once it is, it is shown there instead.',
			),
			$shown['summary']
		);

		// Published, its own version is what visitors see.
		wp_publish_post( $austrian );
		$own = $set( false );
		$this->assertNotSame( 'draft', $own['status'] );
		$this->assertNull( $own['url'] );
		$this->assertSame( array( 'It has its own version in German (Austria), which is shown there instead.' ), $own['summary'] );
	}

	public function test_the_mark_is_refused_where_it_means_nothing(): void {
		$this->make_market();
		list( $english, $german ) = $this->pair();

		$this->assert_error(
			$this->api(
				'POST',
				'/content/post/' . $german . '/market-page',
				array(),
				array(
					'edition' => 'de-at',
					'shown'   => false,
				)
			),
			409,
			'sitechorus_not_an_original'
		);
		$this->assert_error(
			$this->api(
				'POST',
				'/content/post/' . $english . '/market-page',
				array(),
				array(
					'edition' => 'xx',
					'shown'   => false,
				)
			),
			404,
			'sitechorus_edition_not_found'
		);
		$this->assert_error(
			$this->api(
				'POST',
				'/content/post/' . $english . '/market-page',
				array(),
				array(
					'edition' => 'de',
					'shown'   => false,
				)
			),
			409,
			'sitechorus_not_a_market'
		);
		$this->assert_error(
			$this->api(
				'POST',
				'/content/post/' . $english . '/market-page',
				array(),
				array(
					'edition' => 'en',
					'shown'   => false,
				)
			),
			409,
			'sitechorus_not_a_market'
		);
		$this->assert_error(
			$this->api(
				'POST',
				'/content/post/999999/market-page',
				array(),
				array(
					'edition' => 'de-at',
					'shown'   => false,
				)
			),
			404,
			'sitechorus_object_not_found'
		);
	}

	public function test_showing_a_page_is_refused_while_another_page_has_its_address(): void {
		$this->make_market();
		list( $english, $german ) = $this->pair();

		$own = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_title'  => 'Impressum Wien',
				'post_status' => 'draft',
			)
		);
		( new EditionAssignments() )->assign( Actor::system(), ObjectRef::post( $own ), 'de-at' );
		wp_update_post(
			array(
				'ID'          => $own,
				'post_name'   => 'impressum',
				'post_status' => 'publish',
			)
		);

		$entry = $this->data( $this->api( 'GET', '/content/post/' . $english ) )['translations']['de-at'];
		$this->assertSame( array( 'left_untranslated', 'market', null ), array( $entry['status'], $entry['left_untranslated_by'], $entry['url'] ) );

		foreach ( array( array( 'dry_run' => 'true' ), array() ) as $query ) {
			$error = $this->assert_error(
				$this->api(
					'POST',
					'/content/post/' . $english . '/market-page',
					$query,
					array(
						'edition' => 'de-at',
						'shown'   => true,
					)
				),
				409,
				'sitechorus_slug_taken'
			);
			$this->assertSame( '/at/impressum/ is already the address of "Impressum Wien" in German (Austria), so "Imprint" cannot be shown there. Link the two as versions of each other, or change the address of one of them.', $error['message'] );
			$this->assertSame(
				array(
					array(
						'object'         => array(
							'kind' => 'post',
							'id'   => $german,
						),
						'slug'           => 'impressum',
						'edition'        => 'de-at',
						'conflicts_with' => array(
							'kind' => 'post',
							'id'   => $own,
						),
					),
				),
				json_decode( (string) wp_json_encode( $error['data']['details']['conflicts'] ), true ),
				'The version the market would show, and the page that has the address.'
			);
		}
	}

	public function test_a_mark_can_be_set_before_the_language_shows_market_pages(): void {
		$this->assertSame( 200, $this->api( 'PUT', '/editions/de-at/market', array(), array( 'country' => 'AT' ) )->get_status() );
		list( $english ) = $this->pair();

		$done = $this->data(
			$this->api(
				'POST',
				'/content/post/' . $english . '/market-page',
				array(),
				array(
					'edition' => 'de-at',
					'shown'   => false,
				)
			)
		);

		$this->assertTrue( $done['changed'] );
		$this->assertSame( array( 'German (Austria) shows no market pages yet. The choice applies once it does.' ), $done['summary'] );
	}

	public function test_deleting_a_market_language_takes_its_marks_with_it(): void {
		$this->make_market();
		list( $english ) = $this->pair();
		( new MarketPages() )->set_shown( Actor::system(), ObjectRef::post( $english ), 'de-at', false );
		$this->assertSame( array( 'de-at' ), MarketPages::marked( $english ) );

		$this->assertSame( 200, $this->api( 'DELETE', '/editions/de-at', array( 'reassign_to' => 'de' ) )->get_status() );
		$this->assertSame( array(), MarketPages::marked( $english ), 'A new language with the same ID starts without them.' );
	}

	public function test_the_launch_facts_of_a_market_language(): void {
		$this->make_market();
		$this->pair();
		$this->assertSame( 200, $this->api( 'POST', '/editions/de-at/hide' )->get_status() );
		MarketPages::forget();

		$facts = $this->data( $this->api( 'POST', '/editions/de-at/launch', array( 'dry_run' => 'true' ) ) )['facts'];

		$this->assertSame( 1, $facts['posts']['market_pages'] );
		// Nothing else has a German address to stay at, so the sentence says nothing about it.
		$this->assertSame( 'Visitors will see 1 market page in German (Austria) at example.org/at/.', $facts['sentences'][1] );
	}

	public function test_going_live_and_hiding_count_every_page_visitors_see(): void {
		$this->make_market();
		$this->pair();
		$local = self::factory()->post->create(
			array(
				'post_type'  => 'page',
				'post_title' => 'Impressum Österreich',
			)
		);
		( new EditionAssignments() )->assign( Actor::system(), ObjectRef::post( $local ), 'de-at' );
		MarketPages::forget();

		$hidden = $this->data( $this->api( 'POST', '/editions/de-at/hide', array( 'dry_run' => 'true' ) ) )['facts'];
		$this->assertSame( 2, $hidden['public'], 'A market page, and the page written for the market.' );
		$this->assertSame( 'Visitors get a 404 on German (Austria) pages until you make German (Austria) live again. 2 pages and posts are public in German (Austria) now.', $hidden['sentences'][0] );

		$this->assertSame( 200, $this->api( 'POST', '/editions/de-at/hide' )->get_status() );
		MarketPages::forget();

		$facts = $this->data( $this->api( 'POST', '/editions/de-at/launch', array( 'dry_run' => 'true' ) ) )['facts'];
		$this->assertSame( array( 0, 1 ), array( $facts['posts']['translated'], $facts['posts']['market_pages'] ) );
		$this->assertSame( 'Visitors will see 1 market page and 1 page of its own in German (Austria) at example.org/at/.', $facts['sentences'][1] );

		// Without market pages, the page written for the language is still there to find.
		$this->assertSame( 200, $this->api( 'PATCH', '/settings', array(), array( 'market_page_post_types' => array() ) )->get_status() );
		MarketPages::forget();

		$facts = $this->data( $this->api( 'POST', '/editions/de-at/launch', array( 'dry_run' => 'true' ) ) )['facts'];
		$this->assertSame( 'Visitors will see 1 page of its own in German (Austria) at example.org/at/. 1 page or post stays at its German address.', $facts['sentences'][1] );
		$this->assertStringNotContainsString( 'Visitors would find nothing', implode( ' ', $facts['sentences'] ) );
	}

	public function test_the_launch_facts_of_a_market_language_with_nothing_to_show_yet(): void {
		$this->make_market();
		list( $english ) = $this->pair();
		$this->assertSame( 200, $this->api( 'POST', '/editions/de-at/hide' )->get_status() );
		$this->assertSame(
			200,
			$this->api(
				'POST',
				'/content/post/' . $english . '/market-page',
				array(),
				array(
					'edition' => 'de-at',
					'shown'   => false,
				)
			)->get_status()
		);
		MarketPages::forget();

		$facts = $this->data( $this->api( 'POST', '/editions/de-at/launch', array( 'dry_run' => 'true' ) ) )['facts'];

		$this->assertSame( 0, $facts['posts']['market_pages'] );
		$this->assertSame( '1 page or post stays at its German address.', $facts['sentences'][1] );
		$this->assertContains( 'Visitors would find nothing in German (Austria): no page or post is published there yet. Publish at least one translation first, or go live anyway.', $facts['sentences'] );
	}
}
