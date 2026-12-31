<?php
/**
 * Each site of a network has its own UnSpar connection.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Sources;

use SiteChorus\Runtime\Lifecycle;
use SiteChorus\Security\Actor;
use SiteChorus\Sources\SourceService;
use SiteChorus\Sources\UnSpar\Connection;
use SiteChorus\Tests\Support\UnSparTestCase;

/**
 * @group ms-required
 */
final class UnSparNetworkTest extends UnSparTestCase {

	public function test_each_site_of_a_network_connects_on_its_own(): void {
		$this->connect_by_oauth();

		$other = self::factory()->blog->create( array( 'domain' => 'garden.example.org' ) );
		switch_to_blog( $other );

		try {
			Lifecycle::activate_site();
			$this->assertNull( ( new Connection() )->connection( true ), 'The other site has no connection.' );
			$this->assertSame( 'not_connected', ( new SourceService() )->get( Actor::system(), 'unspar' )['reason'] );
		} finally {
			restore_current_blog();
		}

		$this->assertTrue( $this->unspar_item()['ready'], 'The first site keeps its own.' );
	}
}
