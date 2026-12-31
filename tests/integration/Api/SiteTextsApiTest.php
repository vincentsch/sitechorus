<?php
/**
 * `GET /site-texts` and `PUT /site-texts/{edition}`.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use SiteChorus\Options\SiteTexts;
use SiteChorus\Options\TranslatableOptions;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Tests\Support\ApiTestCase;

final class SiteTextsApiTest extends ApiTestCase {

	private int $admin;

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'fr', 'French', false );
		$this->admin = $this->admin();

		update_option( 'blogname', 'Birch Garden' );
		update_option( 'blogdescription', 'Vegetables from our garden' );
		add_role( 'sitechorus_test_text_translator', 'Translator', get_role( 'author' )->capabilities + array( Capabilities::TRANSLATE => true ) );
	}

	public function tear_down(): void {
		remove_role( 'sitechorus_test_text_translator' );
		remove_all_filters( 'sitechorus_translatable_options' );
		TranslatableOptions::forget();

		parent::tear_down();
	}

	/**
	 * Change texts as the logged-in user.
	 *
	 * @param array<string,mixed> $texts   Texts.
	 * @param string              $edition Edition.
	 * @param array<string,mixed> $query   Query.
	 */
	private function put( array $texts, string $edition = 'de', array $query = array() ): \WP_REST_Response {
		return $this->api( 'PUT', '/site-texts/' . $edition, $query, array( 'texts' => $texts ) );
	}

	public function test_texts_are_listed_with_the_main_value_and_every_other_edition(): void {
		$this->login_with_application_password( $this->admin );

		$this->assertSame( 200, $this->put( array( 'blogdescription' => 'Gemüse aus unserem Garten' ) )->get_status() );

		$this->assertSame(
			array(
				'main_edition' => 'en',
				'texts'        => array(
					array(
						'key'      => 'blogname',
						'label'    => 'Site title',
						'main'     => 'Birch Garden',
						'editions' => array(
							'de' => null,
							'fr' => null,
						),
					),
					array(
						'key'      => 'blogdescription',
						'label'    => 'Tagline',
						'main'     => 'Vegetables from our garden',
						'editions' => array(
							'de' => 'Gemüse aus unserem Garten',
							'fr' => null,
						),
					),
				),
			),
			$this->data( $this->api( 'GET', '/site-texts' ) )
		);
	}

	public function test_null_removes_a_text_omitted_ones_stay_and_the_last_removal_deletes_the_option(): void {
		$this->login_with_application_password( $this->admin );

		$first = $this->data(
			$this->put(
				array(
					'blogname'        => 'Birkengarten',
					'blogdescription' => 'Gemüse aus unserem Garten',
				)
			)
		);
		$this->assertSame( 'update_site_texts', $first['action'] );
		$this->assertTrue( $first['changed'] );
		$this->assertSame(
			array(
				'version' => 1,
				'texts'   => array(
					'de' => array(
						'blogname'        => 'Birkengarten',
						'blogdescription' => 'Gemüse aus unserem Garten',
					),
				),
			),
			json_decode( (string) get_option( SiteTexts::OPTION ), true )
		);
		$this->assertArrayHasKey( SiteTexts::OPTION, wp_load_alloptions(), 'The site texts are autoloaded.' );

		$second = $this->data( $this->put( array( 'blogname' => null ) ) );
		$this->assertTrue( $second['changed'] );
		$this->assertNull( $second['texts'][0]['editions']['de'] );
		$this->assertSame( 'Gemüse aus unserem Garten', $second['texts'][1]['editions']['de'], 'An omitted text stays.' );

		$this->assertFalse( $this->data( $this->put( array( 'blogname' => null ) ) )['changed'] );

		$this->assertTrue( $this->data( $this->put( array( 'blogdescription' => '' ) ) )['changed'] );
		$this->assertFalse( get_option( SiteTexts::OPTION ), 'No texts, no option.' );
	}

	public function test_unknown_keys_and_wrong_values_are_refused_together_and_nothing_is_saved(): void {
		$this->login_with_application_password( $this->admin );

		$error = $this->assert_error(
			$this->put(
				array(
					'blogname'        => 'Birkengarten',
					'blogdescription' => str_repeat( 'a', 1001 ),
					'admin_email'     => 'x@example.com',
					'colour'          => 42,
				)
			),
			400,
			'sitechorus_invalid_setting'
		);

		$this->assertSame(
			array(
				array( 'sitechorus_text_too_long', 'texts.blogdescription' ),
				array( 'sitechorus_unknown_field', 'texts.admin_email' ),
				array( 'sitechorus_unknown_field', 'texts.colour' ),
			),
			array_map( static fn ( array $problem ): array => array( $problem['code'], $problem['field'] ), $error['data']['details']['errors'] )
		);
		$this->assertFalse( get_option( SiteTexts::OPTION ) );
	}

	public function test_a_bare_object_of_texts_is_refused_with_the_shape_it_needs(): void {
		$this->login_with_application_password( $this->admin );

		$error = $this->assert_error( $this->api( 'PUT', '/site-texts/de', array(), array( 'blogname' => 'Birkengarten' ) ), 400, 'sitechorus_invalid_setting' );

		// The message alone says what to send, so a tool without --json can show it.
		$this->assertStringContainsString( '{"texts": {"blogname": "Birkengarten"}}', $error['message'] );
		$this->assertSame( array( array( 'sitechorus_invalid_setting', 'texts' ) ), array_map( static fn ( array $problem ): array => array( $problem['code'], $problem['field'] ), $error['data']['details']['errors'] ) );
		$this->assertSame( array( 'texts' => array( 'blogname' => 'Birkengarten' ) ), $error['data']['details']['expected'] );
		$this->assertFalse( get_option( SiteTexts::OPTION ) );

		// The same text inside "texts" is saved.
		$this->assertTrue( $this->data( $this->put( array( 'blogname' => 'Birkengarten' ) ) )['changed'] );
	}

	public function test_the_main_edition_is_refused_with_a_next_step_to_the_settings(): void {
		$this->login_with_application_password( $this->admin );

		$error = $this->assert_error( $this->put( array( 'blogname' => 'Birch' ), 'en' ), 409, 'sitechorus_main_edition_site_texts' );

		$this->assertStringContainsString( 'Settings → General', $error['data']['next_step']['text'] );
		$this->assertSame( 'Birch Garden', get_option( 'blogname' ) );
		$this->assert_error( $this->put( array( 'blogname' => 'Birch' ), 'nl' ), 404, 'sitechorus_edition_not_found' );
	}

	public function test_the_texts_together_are_capped(): void {
		$this->login_with_application_password( $this->admin );

		add_filter(
			'sitechorus_translatable_options',
			static function ( array $options ): array {
				for ( $i = 0; $i < 40; $i++ ) {
					$options[] = array(
						'key'   => 'lab_texts/text_' . $i,
						'label' => 'Text ' . $i,
					);
				}

				return $options;
			}
		);
		TranslatableOptions::forget();

		$texts = array();
		for ( $i = 0; $i < 40; $i++ ) {
			$texts[ 'lab_texts/text_' . $i ] = str_repeat( 'ü', 450 );
		}

		$this->assert_error( $this->put( $texts ), 409, 'sitechorus_site_texts_too_large' );
		$this->assertFalse( get_option( SiteTexts::OPTION ) );
	}

	public function test_a_dry_run_reports_and_changes_nothing(): void {
		$this->login_with_application_password( $this->admin );

		$data = $this->data( $this->put( array( 'blogname' => 'Birkengarten' ), 'de', array( 'dry_run' => true ) ) );

		$this->assertTrue( $data['dry_run'] );
		$this->assertTrue( $data['changed'] );
		$this->assertSame( 'Birkengarten', $data['texts'][0]['editions']['de'] );
		$this->assertSame( array( 'Change the Site title in German.' ), $data['summary'] );
		$this->assertFalse( get_option( SiteTexts::OPTION ) );
	}

	public function test_texts_are_plain_text_and_changes_are_logged_without_them(): void {
		$this->login_with_application_password( $this->admin );

		$data = $this->data( $this->put( array( 'blogname' => '<b>Birken</b> & Garten' ) ) );

		$this->assertSame( sanitize_option( 'blogname', '<b>Birken</b> & Garten' ), $data['texts'][0]['editions']['de'] );

		$entry = ( new ActivityLog() )->recent( Actor::system(), 1 )[0];
		$this->assertSame( 'site_texts_updated', $entry['action'] );
		$this->assertSame( array( 'keys' => array( 'blogname' ) ), $entry['details'] );
		$this->assertStringNotContainsString( 'Birken', (string) wp_json_encode( $entry ) );
	}

	public function test_translators_may_read_and_only_managers_may_change(): void {
		$translator = self::factory()->user->create( array( 'role' => 'sitechorus_test_text_translator' ) );
		$this->login_with_application_password( $translator );

		$this->assertSame( 200, $this->api( 'GET', '/site-texts' )->get_status() );
		$this->assert_error( $this->put( array( 'blogname' => 'Birkengarten' ) ), 403, 'sitechorus_forbidden' );
	}
}
