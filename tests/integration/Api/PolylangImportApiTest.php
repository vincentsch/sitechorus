<?php
/**
 * `POST /imports/polylang` and `GET /imports/{id}` on the Polylang fixture site.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use SiteChorus\Api\Idempotency;
use SiteChorus\Import\Polylang\ImportRecords;
use SiteChorus\Import\Polylang\ImportRunner;
use SiteChorus\Tests\Support\ApiTestCase;
use SiteChorus\Tests\Support\PolylangSite;

/**
 * Every answer is checked against the OpenAPI document by `ApiTestCase`.
 *
 * @group polylang
 */
final class PolylangImportApiTest extends ApiTestCase {

	/**
	 * The fixture site's manifest.
	 *
	 * @var array<string,mixed>
	 */
	private array $site = array();

	public function set_up(): void {
		parent::set_up();

		$this->site = PolylangSite::build();
		$this->login_with_application_password( $this->admin() );
	}

	public function test_a_preview_then_an_import_followed_until_it_is_done(): void {
		$preview = $this->api( 'POST', '/imports/polylang', array(), array( 'dry_run' => true ) );
		$data    = $this->data( $preview );

		$this->assertSame( 200, $preview->get_status() );
		$this->assertTrue( $data['dry_run'] );
		$this->assertSame( array( 'en', 'de', 'fr' ), array_column( $data['report']['languages'], 'code' ) );
		$this->assertSame( $data['report']['changes'], $data['summary'] );
		$this->assertNull( ( new \SiteChorus\Import\Polylang\ImportService() )->running(), 'A preview starts nothing.' );

		$started = $this->api( 'POST', '/imports/polylang', array(), array( 'dry_run' => false ) );
		$import  = $this->data( $started );

		$this->assertSame( 202, $started->get_status() );
		$this->assertArrayNotHasKey( 'Location', $started->get_headers() );
		$this->assertSame( ImportRecords::STATUS_QUEUED, $import['status'] );
		$this->assertSame( 'polylang', $import['source'] );
		$this->assertSame( 'api', $import['started_by']['channel'] );
		$this->assertNull( $import['verification']['passed'] );

		( new ImportRunner() )->run( $import['id'], false );

		$followed = $this->api( 'GET', '/imports/' . $import['id'] );
		$done     = $this->data( $followed );

		$this->assertSame( 200, $followed->get_status() );
		$this->assertSame( ImportRecords::STATUS_DONE, $done['status'] );
		$this->assertTrue( $done['verification']['passed'] );
		$this->assertNotNull( $done['finished_at'] );
		$this->assertSame( $done['progress']['total'], $done['progress']['done'] );
		$this->assertNotSame( '', $done['next_step']['text'] );
		$this->assertSame( 'private, max-age=1', $followed->get_headers()['Cache-Control'] );
	}

	public function test_the_listing_choice_is_previewed_and_kept_on_the_import(): void {
		$preview = $this->data( $this->api( 'POST', '/imports/polylang', array(), array( 'dry_run' => true ) ) );
		$this->assertSame( 'hide', array_column( $preview['report']['languages'], null, 'code' )['de']['edition']['content_policy'], '"Leave it out" by default.' );

		$chosen = $this->data(
			$this->api(
				'POST',
				'/imports/polylang',
				array(),
				array(
					'dry_run'          => true,
					'content_policies' => array( 'de' => 'fallback' ),
				)
			)
		);
		$this->assertSame( 'fallback', array_column( $chosen['report']['languages'], null, 'code' )['de']['edition']['content_policy'] );

		$refused = $this->api(
			'POST',
			'/imports/polylang',
			array(),
			array(
				'dry_run'          => false,
				'content_policies' => array( 'de' => 'market_pages' ),
			)
		);
		$this->assertSame( 400, $refused->get_status() );
		$this->assertSame( 'sitechorus_invalid_content_policy', $this->data( $refused )['code'] );

		$not_an_object = $this->api(
			'POST',
			'/imports/polylang',
			array(),
			array(
				'dry_run'          => true,
				'content_policies' => 'fallback',
			)
		);
		$this->assertSame( 400, $not_an_object->get_status() );
		$this->assertSame( 'sitechorus_invalid_content_policy', $this->data( $not_an_object )['code'] );

		$started = $this->api(
			'POST',
			'/imports/polylang',
			array(),
			array(
				'dry_run'          => false,
				'content_policies' => array( 'de' => 'fallback' ),
			)
		);
		$this->assertSame( 202, $started->get_status() );
		$record = ( new ImportRecords() )->find( (string) $this->data( $started )['id'] );
		$this->assertIsArray( $record );
		$this->assertSame( 'fallback', $record['content_policies']['de'] );
	}

	public function test_a_blocked_import_lists_its_reasons(): void {
		global $wpdb;

		$wpdb->update( $wpdb->terms, array( 'slug' => 'de_formal' ), array( 'term_id' => (int) $this->site['languages']['de'] ) );
		wp_cache_flush();

		$preview = $this->data( $this->api( 'POST', '/imports/polylang', array(), array( 'dry_run' => true ) ) );
		$this->assertSame( 'sitechorus_polylang_invalid_code', $preview['report']['blocking'][0]['code'] );

		$error = $this->assert_error( $this->api( 'POST', '/imports/polylang', array(), array( 'dry_run' => false ) ), 409, 'sitechorus_import_blocked' );
		$this->assertSame( 'sitechorus_polylang_invalid_code', $error['data']['details']['blocking'][0]['code'] );
		$this->assertNotSame( '', $error['data']['next_step']['text'] );
	}

	public function test_a_second_start_while_one_runs_names_the_running_import(): void {
		$first = $this->data( $this->api( 'POST', '/imports/polylang', array(), array( 'dry_run' => false ) ) );
		$error = $this->assert_error( $this->api( 'POST', '/imports/polylang', array(), array( 'dry_run' => false ) ), 409, 'sitechorus_import_running' );

		$this->assertSame( $first['id'], $error['data']['details']['import'] );
		$this->assertSame( '/imports/' . $first['id'], $error['data']['next_step']['api']['path'] );
	}

	public function test_a_repeated_start_with_the_same_key_starts_one_import(): void {
		$headers = array( 'Idempotency-Key' => 'import-polylang-once' );
		$first   = $this->api( 'POST', '/imports/polylang', array(), array( 'dry_run' => false ), $headers );
		$repeat  = $this->api( 'POST', '/imports/polylang', array(), array( 'dry_run' => false ), $headers );

		$this->assertSame( 202, $first->get_status() );
		$this->assertSame( 202, $repeat->get_status() );
		$this->assertSame( $this->data( $first ), $this->data( $repeat ) );
		$this->assertSame( 'true', $repeat->get_headers()[ Idempotency::REPLAYED_HEADER ] );
	}

	public function test_the_discovery_document_offers_the_import_until_one_finished(): void {
		$this->assertTrue( $this->data( $this->api( 'GET', '/' ) )['features']['polylang_data'] );
		$this->assertStringContainsString( '## Coming from Polylang', \SiteChorus\Api\Guide::build( true ) );

		$import = $this->data( $this->api( 'POST', '/imports/polylang', array(), array( 'dry_run' => false ) ) );
		( new ImportRunner() )->run( $import['id'], false );

		$this->assertFalse( $this->data( $this->api( 'GET', '/' ) )['features']['polylang_data'] );
	}
}
