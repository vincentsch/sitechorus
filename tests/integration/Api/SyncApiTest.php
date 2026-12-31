<?php
/**
 * Addressing, coverage, discovery and the shared error format.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use SiteChorus\Api\RestApi;
use SiteChorus\Content\PostCopier;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\Ulid;
use SiteChorus\Sync\WordCounts;
use SiteChorus\Tests\Support\SegmentsApiTestCase;

final class SyncApiTest extends SegmentsApiTestCase {

	public function test_a_translation_is_addressed_through_the_post_it_tracks(): void {
		$this->add_edition( 'fr', 'French', false );

		$english = $this->format_post( 'blocks-post.html' );
		$german  = (int) $this->translate_over_api( $english )['translation']['id'];
		$french  = (int) ( new PostCopier() )->copy( Actor::system(), $german, 'fr', 'draft' )['post_id'];

		// French tracks German: addressed through German.
		$batch = $this->fetch_all( $german, 'fr', array( 'limit' => 200 ) )['pages'][0];
		$this->assertSame( $french, $batch['translation']['id'] );
		$this->assertSame( 'de', $batch['source_edition'] );
		$this->assertSame( 'fr', $this->sync_report( $german, 'fr' )['edition'] );

		// Addressed through English, the answer names German.
		$error = $this->assert_error( $this->api( 'GET', "/content/post/{$english}/segments", array( 'edition' => 'fr' ) ), 409, 'sitechorus_tracks_other_source' );
		$this->assertSame( $german, $error['data']['details']['source'] );
		$this->assertStringContainsString( (string) $german, $error['data']['next_step']['text'] );
		$this->assertSame( "sitechorus segments get {$german} --edition fr --json", $error['data']['next_step']['cli'] );
		$this->assertSame( "/content/post/{$german}/segments?edition=fr", $error['data']['next_step']['api']['path'] );

		$this->assert_error(
			$this->put_parts(
				$english,
				array(
					'batch_id' => 'x',
					'segments' => array(),
				),
				'fr'
			),
			409,
			'sitechorus_tracks_other_source'
		);
		$this->assert_error( $this->api( 'POST', "/content/post/{$english}/mark-up-to-date", array(), array( 'edition' => 'fr' ) ), 409, 'sitechorus_tracks_other_source' );

		// Every edition at once: French is reported against German, its own source.
		$all = $this->data( $this->api( 'GET', "/content/post/{$english}/sync" ) );
		$this->assertSame( $english, $all['source_id'] );
		$this->assertSame( array( 'de', 'fr' ), array_column( $all['editions'], 'edition' ) );
		$this->assertSame( array( $english, $german ), array_column( $all['editions'], 'source_id' ) );

		// The post's own language and the original are not translations of it.
		$this->assert_error( $this->api( 'GET', "/content/post/{$english}/segments", array( 'edition' => 'en' ) ), 409, 'sitechorus_edition_taken' );
		$this->assert_error( $this->api( 'GET', "/content/post/{$german}/segments", array( 'edition' => 'en' ) ), 409, 'sitechorus_not_a_translation' );
		$this->assert_error( $this->api( 'GET', "/content/post/{$english}/segments", array( 'edition' => 'xx' ) ), 404, 'sitechorus_edition_not_found' );
	}

	public function test_coverage_counts_by_edition_and_by_type(): void {
		$this->add_edition( 'fr', 'French', false );

		$done    = $this->format_post( 'blocks-post.html' );
		$missing = $this->format_post( 'classic-page.html', 'Our allotment', 'page' );
		$target  = (int) $this->translate_over_api( $done )['translation']['id'];

		$this->edit( $done, array( 'Patience' => 'Lots of patience' ) );

		$response = $this->api( 'GET', '/coverage' );
		$data     = $this->data( $response );
		$rows     = array();
		foreach ( $data['items'] as $row ) {
			$rows[ $row['edition'] . '/' . $row['kind'] ] = $row;
		}

		$this->assertSame( 'edition', $data['by'] );
		$this->assertSame( array( 'en/post', 'en/term', 'de/post', 'de/term', 'fr/post', 'fr/term' ), array_keys( $rows ), 'Every edition, hidden ones for those who may see them.' );
		$this->assertSame( 2, $rows['de/post']['total'] );
		$this->assertSame( 1, $rows['de/post']['outdated'] );
		$this->assertSame( 1, $rows['de/post']['missing'] );
		$this->assertSame( 1, $rows['de/post']['needs_update'] );
		$this->assertSame( 3, $rows['de/post']['words_outdated'], 'The changed list item, "Lots of patience".' );
		$this->assertSame( $rows['de/post']['words_outdated'] + WordCounts::of( get_post( $missing ) ), $rows['de/post']['words_to_translate'], 'A missing post counts its parts and its slug.' );
		$this->assertSame( 2, $rows['fr/post']['missing'] );
		$this->assertSame( 0, $rows['en/post']['total'], 'The originals are English.' );
		$this->assertNull( $rows['de/post']['type'] );

		$by_type = $this->data( $this->api( 'GET', '/coverage', array( 'by' => 'type' ) ) );
		$types   = array();
		foreach ( $by_type['items'] as $row ) {
			if ( 'de' === $row['edition'] ) {
				$types[ $row['type'] ] = $row;
			}
		}
		$this->assertSame( 1, $types['post']['outdated'] );
		$this->assertSame( 1, $types['page']['missing'] );
		$this->assertArrayHasKey( 'category', $types );

		$this->assert_error( $this->api( 'GET', '/coverage', array( 'by' => 'colour' ) ), 400, 'sitechorus_invalid_parameter' );
		$this->assertSame( 'outdated', $this->sync_report( $done )['status'] );
		$this->assertGreaterThan( 0, $target );
	}

	public function test_every_answer_has_a_request_id_and_every_error_its_next_step(): void {
		$ok = $this->api( 'GET', '/' );
		$id = $ok->get_headers()[ RestApi::REQUEST_ID_HEADER ] ?? '';

		$this->assertTrue( Ulid::is_valid( $id ) );
		$features = $this->data( $ok )['features'];
		$this->assertSame( array( true, true, true ), array( $features['segments'], $features['coverage'], $features['jobs'] ) );
		$this->assertSame( array( 'manual', 'agent', 'wordpress-ai', 'deepl', 'unspar' ), array_column( $features['sources'], 'id' ) );
		$this->assertSame(
			array(
				'integration' => null,
				'fields'      => array(),
			),
			$features['seo'],
			'Without a supported SEO plugin there are no SEO parts.'
		);
		$this->assertSame(
			array(
				'list_limit_max'   => 200,
				'segments_per_put' => 200,
				'job_items_max'    => 500,
			),
			$this->data( $ok )['limits']
		);

		$missing = $this->api( 'GET', '/editions/xx' );
		$error   = $this->assert_error( $missing, 404, 'sitechorus_edition_not_found' );
		$this->assertSame( $missing->get_headers()[ RestApi::REQUEST_ID_HEADER ], $error['data']['request_id'] );
		$this->assertNotSame( $id, $error['data']['request_id'] );
		$this->assertSame( 'List the languages and use one of their IDs.', $error['data']['next_step']['text'] );
		$this->assertSame( 'sitechorus editions list', $error['data']['next_step']['cli'] );
		$this->assertSame(
			array(
				'method' => 'GET',
				'path'   => '/editions',
			),
			$error['data']['next_step']['api']
		);
		$this->assertSame( 'https://www.sitechorus.com/docs/api/errors/#sitechorus_edition_not_found', $error['data']['next_step']['docs'] );

		// WordPress's own errors and errors before the handler get them too.
		wp_set_current_user( 0 );
		$login = $this->assert_error( $this->api( 'GET', '/editions' ), 401, 'sitechorus_authentication_required' );
		$this->assertSame( 'sitechorus login ' . home_url(), $login['data']['next_step']['cli'] );
		$this->assertTrue( Ulid::is_valid( $login['data']['request_id'] ) );

		// The OAuth protocol endpoints keep their RFC format, with the header.
		$oauth = $this->form(
			'/oauth/token',
			array(
				'grant_type' => 'refresh_token',
				'client_id'  => 'sitechorus-cli',
			)
		);
		$this->assertSame( 400, $oauth->get_status() );
		$this->assertArrayNotHasKey( 'data', $this->data( $oauth ) );
		$this->assertTrue( Ulid::is_valid( $oauth->get_headers()[ RestApi::REQUEST_ID_HEADER ] ?? '' ) );
	}

	public function test_dry_runs_of_every_kind_of_write_return_a_summary(): void {
		$post = self::factory()->post->create( array( 'post_status' => 'publish' ) );

		$cases = array(
			array(
				'POST',
				'/editions',
				array(
					'id'       => 'fr',
					'language' => 'fr',
					'locale'   => 'fr_FR',
					'name'     => 'French',
				),
				'Add French (fr) as a hidden language.',
			),
			array( 'POST', '/editions/de/hide', null, 'Visitors get a 404 on German pages until you make German live again. 0 pages and posts are public in German now.' ),
			array( 'PATCH', '/editions/de', array( 'native_name' => 'Deutsch' ), 'Change German: native_name.' ),
			array( 'POST', "/content/post/{$post}/translations", array( 'edition' => 'de' ), 'Copy "' . get_the_title( $post ) . '" into German as a draft.' ),
			array( 'PATCH', '/settings', array( 'delete_data_on_uninstall' => true ), 'Would change whether deleting SiteChorus deletes its data.' ),
		);

		foreach ( $cases as $case ) {
			$response = $this->api( $case[0], $case[1], array( 'dry_run' => true ), $case[2] );
			$data     = $this->data( $response );

			$this->assertLessThan( 300, $response->get_status(), (string) wp_json_encode( $data ) );
			$this->assertTrue( $data['dry_run'] );
			$this->assertSame( $case[3], $data['summary'][0], "{$case[0]} {$case[1]}" );
		}

		$this->assertSame( 'live', $this->data( $this->api( 'GET', '/editions/de' ) )['state'], 'Dry runs change nothing.' );
	}
}
