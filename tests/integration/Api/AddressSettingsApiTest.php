<?php
/**
 * Translated bases and previous addresses through the API.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use SiteChorus\Settings\SettingsStore;
use SiteChorus\Tests\Support\ApiTestCase;

final class AddressSettingsApiTest extends ApiTestCase {

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German' );
		$this->set_permalink_structure( '/%postname%/' );
		$this->login_with_application_password( $this->admin() );
	}

	public function tear_down(): void {
		$this->set_permalink_structure( '' );

		parent::tear_down();
	}

	public function test_bases_round_trip_and_keep_their_earlier_values(): void {
		$settings = $this->data( $this->api( 'GET', '/settings' ) );
		$this->assertSame( array(), $settings['bases'] );
		$this->assertSame( array(), $settings['bases_previous'] );
		$this->assertTrue( $settings['bases_active'] );

		$bases = array(
			'de' => array(
				'taxonomies' => array(
					'category' => 'kategorie',
					'post_tag' => 't',
				),
				'author'     => 'autor',
				'search'     => 'suche',
				'page'       => 'seite',
			),
		);

		$preview = $this->data( $this->api( 'PATCH', '/settings', array( 'dry_run' => 'true' ), array( 'bases' => $bases ) ) );
		$this->assertSame( array( 'bases' ), $preview['fields'] );
		$this->assertSame( array(), ( new SettingsStore() )->get()->bases, 'A dry run changes nothing.' );

		$changed = $this->data( $this->api( 'PATCH', '/settings', array(), array( 'bases' => $bases ) ) );
		$this->assertSame( $bases, $changed['settings']['bases'] );

		$bases['de']['taxonomies']['category'] = 'c';
		unset( $bases['de']['author'] );

		$changed = $this->data( $this->api( 'PATCH', '/settings', array(), array( 'bases' => $bases ) ) );
		$this->assertSame(
			array(
				'de' => array(
					'taxonomies' => array( 'category' => array( 'kategorie' ) ),
					'author'     => array( 'autor' ),
				),
			),
			$changed['settings']['bases_previous']
		);

		$this->assertSame( $changed['settings'], $this->data( $this->api( 'GET', '/settings' ) ) );
	}

	public function test_the_front_round_trips_and_bases_main_names_what_each_key_translates(): void {
		$this->set_permalink_structure( '/thema/%postname%/' );
		create_initial_taxonomies();
		$this->set_permalink_structure( '/thema/%postname%/' );

		$main = $this->data( $this->api( 'GET', '/settings' ) )['bases_main'];
		$this->assertSame( array( 'thema' ), $main['front'] );
		$this->assertSame( array( 'author' ), $main['author'] );
		$this->assertSame( array( 'search' ), $main['search'] );
		$this->assertSame( array( 'page' ), $main['page'] );
		$this->assertSame( array( 'category' ), $main['taxonomies']['category'], 'Each key lists its words as bases takes them, without the front.' );
		$this->assertSame( array( 'tag' ), $main['taxonomies']['post_tag'] );

		$changed = $this->data( $this->api( 'PATCH', '/settings', array(), array( 'bases' => array( 'de' => array( 'front' => 'artikel' ) ) ) ) );
		$this->assertSame( array( 'de' => array( 'front' => 'artikel' ) ), $changed['settings']['bases'] );

		$changed = $this->data( $this->api( 'PATCH', '/settings', array(), array( 'bases' => array( 'de' => array( 'front' => 'beitraege/neu' ) ) ) ) );
		$this->assertSame( array( 'de' => array( 'front' => array( 'artikel' ) ) ), $changed['settings']['bases_previous'] );

		$changed = $this->data( $this->api( 'PATCH', '/settings', array(), array( 'bases' => array( 'de' => array( 'front' => 'thema' ) ) ) ) );
		$this->assertSame( array(), $changed['settings']['bases'], 'The main front means no translation.' );
		$this->assertSame( array( 'de' => array( 'front' => array( 'beitraege/neu', 'artikel' ) ) ), $changed['settings']['bases_previous'] );

		$data = $this->assert_error( $this->api( 'PATCH', '/settings', array(), array( 'bases' => array( 'de' => array( 'search' => 'thema' ) ) ) ), 400, 'sitechorus_invalid_setting' );
		$this->assertSame( array( 'bases.de.search' ), array_column( $data['data']['details']['errors'], 'field' ) );
		$this->assertSame( 'The base "thema" is already used by front in this language. Every base must be different.', $data['data']['details']['errors'][0]['message'] );

		$this->set_permalink_structure( '/%postname%/' );
		$this->assertSame( array(), $this->data( $this->api( 'GET', '/settings' ) )['bases_main']['front'], 'A structure without fixed words has no front.' );
	}

	public function test_invalid_bases_list_every_problem(): void {
		$data = $this->assert_error(
			$this->api(
				'PATCH',
				'/settings',
				array(),
				array(
					'bases' => array(
						'en' => array( 'search' => 'suche' ),
						'de' => array(
							'search' => 'Suche!',
							'page'   => 'de',
						),
					),
				)
			),
			400,
			'sitechorus_invalid_setting'
		);

		$this->assertSame( array( 'bases.en', 'bases.de.search', 'bases.de.page' ), array_column( $data['data']['details']['errors'], 'field' ) );
		$this->assertSame( array(), ( new SettingsStore() )->get()->bases );

		$this->assert_error( $this->api( 'PATCH', '/settings', array(), array( 'bases_active' => false ) ), 400, 'sitechorus_unknown_field' );
	}

	public function test_a_changed_prefix_is_kept_and_its_dry_run_says_it_redirects(): void {
		$changes = array(
			'address' => array(
				'mode'   => 'prefix',
				'prefix' => 'deutsch',
			),
		);

		$preview = $this->data( $this->api( 'PATCH', '/editions/de', array( 'dry_run' => 'true' ), $changes ) );
		$this->assertContains( 'Old addresses under /de/ redirect to /deutsch/.', $preview['summary'] );
		$this->assertSame( array( 'address' ), $preview['fields'] );

		$this->api( 'PATCH', '/editions/de', array(), $changes );
		$edition = $this->data( $this->api( 'GET', '/editions/de' ) );

		$this->assertSame( 'deutsch', $edition['address']['prefix'] );
		$this->assertCount( 1, $edition['previous_addresses'] );
		$this->assertSame( 'de', $edition['previous_addresses'][0]['prefix'] );

		$this->assert_error( $this->api( 'PATCH', '/editions/de', array(), array( 'previous_addresses' => array() ) ), 400, 'sitechorus_unknown_field' );
	}
}
