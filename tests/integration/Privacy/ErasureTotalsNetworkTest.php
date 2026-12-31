<?php
/**
 * The totals of an erasure that stopped half-way are kept per site, and go
 * from every site with the person, or with the daily cleanup on a site the
 * person had left before.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Privacy;

use SiteChorus\Privacy\DataInventory;
use SiteChorus\Privacy\PersonalDataEraser;
use WP_UnitTestCase;

/**
 * @group ms-required
 */
final class ErasureTotalsNetworkTest extends WP_UnitTestCase {

	/**
	 * Totals of an erasure that stopped after a few pages.
	 */
	private const STOPPED = array(
		'entries'  => 4,
		'runs'     => 0,
		'tools'    => 0,
		'personal' => 0,
		'other'    => 1,
	);

	public function test_deleting_a_person_from_the_network_forgets_their_totals_on_every_site(): void {
		$person = self::factory()->user->create( array( 'user_email' => 'mia@example.com' ) );
		$garden = self::factory()->blog->create( array( 'domain' => 'garden.example.org' ) );
		$shop   = self::factory()->blog->create( array( 'domain' => 'shop.example.org' ) );
		$option = DataInventory::ERASURE_OPTIONS[0] . $person;

		add_user_to_blog( $garden, $person, 'editor' );
		add_user_to_blog( $shop, $person, 'author' );
		update_option( $option, array( 'at' => time() ) + self::STOPPED, false );

		foreach ( array( $garden, $shop ) as $site ) {
			switch_to_blog( $site );
			update_option( $option, array( 'at' => time() ) + self::STOPPED, false );
			restore_current_blog();
		}

		// WordPress removes the person from each site and says once that the user is deleted.
		require_once ABSPATH . 'wp-admin/includes/ms.php';
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$this->assertTrue( wpmu_delete_user( $person ) );

		$this->assertFalse( get_option( $option ), 'The site the person was deleted from.' );

		foreach ( array( $garden, $shop ) as $site ) {
			switch_to_blog( $site );
			$kept = get_option( $option );
			restore_current_blog();

			$this->assertFalse( $kept, "Site {$site} keeps no totals of the deleted person." );
		}
	}

	public function test_the_daily_cleanup_forgets_the_totals_on_a_site_the_person_had_left_before_they_were_deleted(): void {
		$person = self::factory()->user->create( array( 'user_email' => 'mia@example.com' ) );
		$garden = self::factory()->blog->create( array( 'domain' => 'garden.example.org' ) );
		$option = DataInventory::ERASURE_OPTIONS[0] . $person;

		// An erasure works by email address, so it also ran on a site the person had left:
		// WordPress says nothing there when it deletes them from the network.
		switch_to_blog( $garden );
		update_option( $option, array( 'at' => time() - DAY_IN_SECONDS - 60 ) + self::STOPPED, false );
		restore_current_blog();

		require_once ABSPATH . 'wp-admin/includes/ms.php';
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$this->assertTrue( wpmu_delete_user( $person ) );

		// The daily cleanup's step for them (`Retention::apply()`), on that site.
		switch_to_blog( $garden );
		$left = get_option( $option );
		$gone = PersonalDataEraser::forget_old_totals( time() );
		$kept = get_option( $option );
		restore_current_blog();

		$this->assertIsArray( $left, 'WordPress said nothing on the site the person had left.' );
		$this->assertSame( 1, $gone );
		$this->assertFalse( $kept, 'The next daily cleanup there deletes the totals, which count for nothing after a day.' );
	}

	public function test_removing_a_person_from_one_site_forgets_their_totals_there_only(): void {
		$person = self::factory()->user->create( array( 'user_email' => 'mia@example.com' ) );
		$garden = self::factory()->blog->create( array( 'domain' => 'garden.example.org' ) );
		$option = DataInventory::ERASURE_OPTIONS[0] . $person;

		add_user_to_blog( $garden, $person, 'editor' );
		update_option( $option, array( 'at' => time() ) + self::STOPPED, false );
		switch_to_blog( $garden );
		update_option( $option, array( 'at' => time() ) + self::STOPPED, false );
		restore_current_blog();

		remove_user_from_blog( $person, $garden );

		switch_to_blog( $garden );
		$kept = get_option( $option );
		restore_current_blog();

		$this->assertFalse( $kept, 'The site the person left keeps no totals.' );
		$this->assertIsArray( get_option( $option ), 'Another site the person still belongs to keeps its own.' );
	}
}
