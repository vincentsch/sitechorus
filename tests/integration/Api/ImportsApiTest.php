<?php
/**
 * The import routes on a site without Polylang data.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use SiteChorus\Import\Polylang\PolylangDetector;
use SiteChorus\Tests\Support\ApiTestCase;

final class ImportsApiTest extends ApiTestCase {

	public function test_a_site_without_polylang_data_has_nothing_to_import(): void {
		$this->login_with_application_password( $this->admin() );

		foreach ( array( true, false ) as $dry_run ) {
			$error = $this->assert_error( $this->api( 'POST', '/imports/polylang', array(), array( 'dry_run' => $dry_run ) ), 404, 'sitechorus_polylang_not_found' );
			$this->assertSame( 'This site has no Polylang data.', $error['message'] );
		}

		$this->assertFalse( $this->data( $this->api( 'GET', '/' ) )['features']['polylang_data'] );
		$this->assertFalse( get_option( PolylangDetector::CACHE )['found'], 'One cached check.' );
	}

	public function test_an_unknown_import_is_not_found(): void {
		$this->login_with_application_password( $this->admin() );

		$this->assert_error( $this->api( 'GET', '/imports/01JD5A7K3Q8R2M4N6P8S0T2V4W' ), 404, 'sitechorus_import_not_found' );
	}

	public function test_importing_needs_the_right_to_manage_sitechorus(): void {
		$this->login_with_application_password( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assert_error( $this->api( 'POST', '/imports/polylang', array(), array( 'dry_run' => true ) ), 403, 'sitechorus_forbidden' );
		$this->assert_error( $this->api( 'GET', '/imports/01JD5A7K3Q8R2M4N6P8S0T2V4W' ), 403, 'sitechorus_forbidden' );
	}
}
