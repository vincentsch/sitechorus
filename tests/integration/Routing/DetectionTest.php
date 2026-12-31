<?php
/**
 * Request edition detection on real requests.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Routing;

use SiteChorus\Editions\EditionContext;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\RequestEdition;
use SiteChorus\Tests\Support\RequestsTestCase;

final class DetectionTest extends RequestsTestCase {

	public function set_up(): void {
		parent::set_up();
		$this->add_german();
	}

	public function test_the_root_is_the_main_edition(): void {
		$this->visit( home_url( '/' ) );

		$this->assertSame( 'en', CurrentRequest::edition()->id );
		$this->assertSame( RequestEdition::MAIN, CurrentRequest::request()->source );
		$this->assertTrue( is_home() );
		$this->assertNull( EditionContext::request_edition() );
	}

	public function test_a_prefix_selects_its_edition_and_wordpress_parses_the_rest(): void {
		$post_id = $this->post_in( 'de', array( 'post_name' => 'roggenbrot' ) );

		$this->visit( 'http://example.org/de/' );
		$this->assertSame( 'de', CurrentRequest::edition()->id );
		$this->assertTrue( is_home() );
		$this->assertSame( 'de', EditionContext::request_edition() );

		$this->visit( 'http://example.org/de/roggenbrot/' );
		$this->assertTrue( is_single() );
		$this->assertSame( $post_id, get_queried_object_id() );
	}

	public function test_a_url_argument_under_a_prefix_is_ignored(): void {
		$this->visit( 'http://example.org/de/?edition=en' );

		$this->assertSame( 'de', CurrentRequest::edition()->id );
		$this->assertSame( RequestEdition::PREFIX, CurrentRequest::request()->source );

		$this->visit( 'http://example.org/de/?lang=en' );
		$this->assertSame( 'de', CurrentRequest::edition()->id );
	}

	public function test_the_url_argument_selects_an_edition_with_plain_permalinks(): void {
		$this->use_permalinks( '' );
		$post_id = $this->post_in( 'de' );

		$this->visit( 'http://example.org/?edition=de' );
		$this->assertSame( 'de', CurrentRequest::edition()->id );
		$this->assertSame( RequestEdition::QUERY, CurrentRequest::request()->source );

		$this->visit( 'http://example.org/?p=' . $post_id . '&lang=de' );
		$this->assertSame( 'de', CurrentRequest::edition()->id );
		$this->assertSame( $post_id, get_queried_object_id() );

		$this->visit( 'http://example.org/de/' );
		$this->assertSame( 'en', CurrentRequest::edition()->id );
	}

	public function test_a_domain_selects_its_edition_before_prefixes_and_arguments(): void {
		$this->set_address(
			'de',
			array(
				'mode'   => 'domain',
				'domain' => 'example.de',
			)
		);
		$post_id = $this->post_in( 'de', array( 'post_name' => 'roggenbrot' ) );

		$this->visit( 'http://example.de/roggenbrot/?edition=en' );

		$this->assertSame( 'de', CurrentRequest::edition()->id );
		$this->assertSame( RequestEdition::DOMAIN, CurrentRequest::request()->source );
		$this->assertSame( $post_id, get_queried_object_id() );
		$this->assertSame( 'http://example.de/', home_url( '/' ) );
	}

	public function test_admin_requests_use_the_main_edition(): void {
		set_current_screen( 'dashboard' );

		try {
			$request = CurrentRequest::detect( 'example.org', '/de/wp-admin/' );

			$this->assertSame( 'en', $request->edition );
			$this->assertSame( 'http://example.org/', home_url( '/' ) );
		} finally {
			set_current_screen( 'front' );
		}
	}

	public function test_a_hidden_edition_named_in_the_url_is_ignored_for_visitors(): void {
		$this->add_hidden_french();

		$this->visit( 'http://example.org/?edition=fr' );
		$this->assertSame( 'en', CurrentRequest::edition()->id );
		$this->assertFalse( is_404() );

		$this->as_role(
			'editor',
			function (): void {
				$this->visit( 'http://example.org/?edition=fr' );
				$this->assertSame( 'fr', CurrentRequest::edition()->id );
			}
		);
	}
}
