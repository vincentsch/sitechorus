<?php
/**
 * Redirects to an object's own address and the bare-address redirect.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Routing;

use SiteChorus\Tests\Support\RequestsTestCase;

final class RedirectsTest extends RequestsTestCase {

	private int $en_post;
	private int $de_post;

	public function set_up(): void {
		parent::set_up();
		$this->add_german();

		$this->en_post = $this->post_in( 'en', array( 'post_name' => 'rye-bread' ) );
		$this->de_post = $this->post_in( 'de', array( 'post_name' => 'roggenbrot' ) );
	}

	public function test_a_german_post_without_its_prefix_redirects_to_its_address(): void {
		$redirect = $this->request( 'http://example.org/roggenbrot/' );

		$this->assertSame(
			array(
				'location' => 'http://example.org/de/roggenbrot/',
				'status'   => 301,
			),
			$redirect
		);
	}

	public function test_an_english_post_under_the_german_prefix_redirects_to_its_address(): void {
		$redirect = $this->request( 'http://example.org/de/rye-bread/' );

		$this->assertSame(
			array(
				'location' => 'http://example.org/rye-bread/',
				'status'   => 301,
			),
			$redirect
		);
	}

	public function test_posts_at_their_own_address_do_not_redirect(): void {
		$this->assertNull( $this->request( 'http://example.org/de/roggenbrot/' ) );
		$this->assertSame( $this->de_post, get_queried_object_id() );

		$this->assertNull( $this->request( 'http://example.org/rye-bread/' ) );
		$this->assertSame( $this->en_post, get_queried_object_id() );
	}

	public function test_a_post_requested_by_id_redirects_to_its_address(): void {
		$redirect = $this->request( 'http://example.org/?p=' . $this->de_post );

		$this->assertSame( 'http://example.org/de/roggenbrot/', $redirect['location'] ?? null );
		$this->assertSame( 301, $redirect['status'] ?? null );
	}

	public function test_a_term_archive_under_the_wrong_prefix_redirects(): void {
		$category = $this->term_in( 'de', 'category', array( 'slug' => 'backen' ) );

		$redirect = $this->request( 'http://example.org/category/backen/' );

		$this->assertSame( get_term_link( $category ), $redirect['location'] ?? null );
		$this->assertSame( 'http://example.org/de/category/backen/', $redirect['location'] ?? null );
		$this->assertNull( $this->request( 'http://example.org/de/category/backen/' ) );
	}

	public function test_plain_permalinks_redirect_to_the_address_with_the_edition_argument(): void {
		$this->use_permalinks( '' );

		$redirect = $this->request( 'http://example.org/?p=' . $this->de_post );
		$this->assertSame( 'http://example.org/?p=' . $this->de_post . '&edition=de', $redirect['location'] ?? null );

		$this->assertNull( $this->request( 'http://example.org/?p=' . $this->de_post . '&edition=de' ) );

		$redirect = $this->request( 'http://example.org/?p=' . $this->en_post . '&edition=de' );
		$this->assertSame( 'http://example.org/?p=' . $this->en_post, $redirect['location'] ?? null );
	}

	public function test_domain_editions_redirect_to_their_domain(): void {
		$this->set_address(
			'de',
			array(
				'mode'   => 'domain',
				'domain' => 'example.de',
			)
		);

		$redirect = $this->request( 'http://example.org/roggenbrot/' );
		$this->assertSame( 'http://example.de/roggenbrot/', $redirect['location'] ?? null );
		$this->assertSame( 301, $redirect['status'] ?? null );

		$redirect = $this->request( 'http://example.de/rye-bread/' );
		$this->assertSame( 'http://example.org/rye-bread/', $redirect['location'] ?? null );

		$this->assertNull( $this->request( 'http://example.de/roggenbrot/' ) );
	}

	public function test_the_bare_address_redirects_to_the_main_edition_when_no_edition_uses_the_root(): void {
		$this->set_address(
			'en',
			array(
				'mode'   => 'prefix',
				'prefix' => 'en',
			)
		);

		$redirect = $this->request( 'http://example.org/' );
		$this->assertSame(
			array(
				'location' => 'http://example.org/en/',
				'status'   => 302,
			),
			$redirect
		);

		$redirect = $this->request( 'http://example.org/?utm_source=lab' );
		$this->assertSame( 'http://example.org/en/?utm_source=lab', $redirect['location'] ?? null );

		$this->assertNull( $this->request( 'http://example.org/en/' ) );
		$this->assertTrue( is_home() );
		$this->assertSame( array( get_the_title( $this->en_post ) ), $this->main_query_titles() );

		$redirect = $this->request( 'http://example.org/rye-bread/' );
		$this->assertSame( 'http://example.org/en/rye-bread/', $redirect['location'] ?? null );
		$this->assertSame( 301, $redirect['status'] ?? null );
	}

	/**
	 * Main edition addresses that leave the site's own address free.
	 *
	 * @return array<string,array{array<string,string>,string}>
	 */
	public static function main_edition_away_from_the_root(): array {
		return array(
			'prefix' => array(
				array(
					'mode'   => 'prefix',
					'prefix' => 'en',
				),
				'http://example.org/en/',
			),
			'domain' => array(
				array(
					'mode'   => 'domain',
					'domain' => 'example.com',
				),
				'http://example.com/',
			),
		);
	}

	/**
	 * @dataProvider main_edition_away_from_the_root
	 *
	 * @param array<string,string> $address Main edition address.
	 * @param string               $home    Main edition home.
	 */
	public function test_the_bare_address_redirect_stays_temporary_with_a_static_front_page( array $address, string $home ): void {
		$front = $this->post_in(
			'en',
			array(
				'post_type' => 'page',
				'post_name' => 'home',
			)
		);
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $front );
		$this->set_address( 'en', $address );

		$this->assertSame(
			array(
				'location' => $home . '?utm_source=review',
				'status'   => 302,
			),
			$this->request( 'http://example.org/?utm_source=review' )
		);
		$this->assertSame( 302, $this->request( 'http://example.org/' )['status'] ?? null );

		$this->assertNull( $this->request( $home ) );
		$this->assertSame( $front, get_queried_object_id() );
	}

	/**
	 * @dataProvider main_edition_away_from_the_root
	 *
	 * @param array<string,string> $address Main edition address.
	 * @param string               $home    Main edition home.
	 */
	public function test_the_bare_address_redirect_with_latest_posts( array $address, string $home ): void {
		update_option( 'show_on_front', 'posts' );
		$this->set_address( 'en', $address );

		$this->assertSame(
			array(
				'location' => $home . '?utm_source=review',
				'status'   => 302,
			),
			$this->request( 'http://example.org/?utm_source=review' )
		);
	}

	public function test_the_bare_address_redirects_to_a_main_edition_domain(): void {
		$this->set_address(
			'en',
			array(
				'mode'   => 'domain',
				'domain' => 'example.com',
			)
		);

		$redirect = $this->request( 'http://example.org/' );

		$this->assertSame( 'http://example.com/', $redirect['location'] ?? null );
		$this->assertSame( 302, $redirect['status'] ?? null );
		$this->assertNull( $this->request( 'http://example.com/' ) );
	}

	public function test_wordpress_admin_and_login_addresses_work_under_a_prefix(): void {
		foreach ( array( '/de/wp-admin', '/de/wp-admin/', '/de/admin', '/de/dashboard' ) as $path ) {
			$this->assertSame( admin_url(), $this->request( 'http://example.org' . $path )['location'] ?? null, $path );
		}

		foreach ( array( '/de/wp-login.php', '/de/login' ) as $path ) {
			$this->assertSame( wp_login_url(), $this->request( 'http://example.org' . $path )['location'] ?? null, $path );
		}
	}

	public function test_the_root_does_not_redirect_when_the_main_edition_uses_it(): void {
		$this->assertNull( $this->request( 'http://example.org/' ) );
		$this->assertNull( $this->request( 'http://example.org/de/' ) );
	}
}
