<?php
/**
 * Base class for API tests of the segments workflow.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use WP_REST_Response;

/**
 * Posts in each content format, a German edition, and helpers that walk
 * the agent workflow over the API: fetch every page of a batch, translate
 * the parts ("DE " in front) and send them back.
 */
abstract class SegmentsApiTestCase extends OAuthTestCase {

	use FormatPosts;

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German' );
		add_shortcode( 'garden_calendar', '__return_empty_string' );
		add_shortcode( 'lc_get_posts', '__return_empty_string' );
		$admin = $this->admin();

		// On a network only super admins may save markup such as form fields, which the fixtures hold.
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}

		$this->login_with_application_password( $admin );
	}

	public function tear_down(): void {
		remove_shortcode( 'garden_calendar' );
		remove_shortcode( 'lc_get_posts' );

		parent::tear_down();
	}

	/**
	 * Every page of a batch.
	 *
	 * @param int                 $source  Source post.
	 * @param string              $edition Edition.
	 * @param array<string,mixed> $query   More query parameters.
	 * @return array{pages:list<array<string,mixed>>,segments:list<array<string,mixed>>}
	 */
	protected function fetch_all( int $source, string $edition = 'de', array $query = array() ): array {
		$pages  = array();
		$parts  = array();
		$cursor = null;

		do {
			$response = $this->api( 'GET', "/content/post/{$source}/segments", array( 'edition' => $edition ) + $query + ( null === $cursor ? array() : array( 'cursor' => $cursor ) ) );
			$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

			$page    = $this->data( $response );
			$pages[] = $page;
			$parts   = array_merge( $parts, $page['segments'] );
			$cursor  = $page['next_cursor'];
		} while ( null !== $cursor );

		return array(
			'pages'    => $pages,
			'segments' => $parts,
		);
	}

	/**
	 * Parts translated: "DE " in front of every text.
	 *
	 * @param list<array<string,mixed>> $segments Parts from a batch.
	 * @return list<array{key:string,hash:string,text:string}>
	 */
	protected function translated( array $segments ): array {
		$parts = array();

		foreach ( $segments as $segment ) {
			if ( null === $segment['hash'] || true === $segment['locked'] ) {
				continue;
			}

			$parts[] = array(
				'key'  => $segment['key'],
				'hash' => $segment['hash'],
				'text' => 'slug' === $segment['key'] ? 'de-' . $segment['text'] : 'DE ' . $segment['text'],
			);
		}

		return $parts;
	}

	/**
	 * Send parts back.
	 *
	 * @param int                 $source  Source post.
	 * @param array<string,mixed> $body    Body.
	 * @param string              $edition Edition.
	 * @param array<string,mixed> $query   Query parameters.
	 * @param array<string,string> $headers Headers.
	 * @return WP_REST_Response
	 */
	protected function put_parts( int $source, array $body, string $edition = 'de', array $query = array(), array $headers = array() ): WP_REST_Response {
		return $this->api( 'PUT', "/content/post/{$source}/translations/{$edition}/segments", $query, $body, $headers );
	}

	/**
	 * The status of a translation as `GET …/sync` reports it.
	 *
	 * @param int    $source  Source post.
	 * @param string $edition Edition.
	 * @return array<string,mixed>
	 */
	protected function sync_report( int $source, string $edition = 'de' ): array {
		$response = $this->api( 'GET', "/content/post/{$source}/sync", array( 'edition' => $edition ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $this->data( $response );
	}

	/**
	 * Translate a post completely over the API and publish it.
	 *
	 * @param int    $source  Source post.
	 * @param string $edition Edition.
	 * @return array<string,mixed> The last answer.
	 */
	protected function translate_over_api( int $source, string $edition = 'de' ): array {
		$batch    = $this->fetch_all( $source, $edition, array( 'limit' => 200 ) );
		$response = $this->put_parts(
			$source,
			array(
				'batch_id'           => $batch['pages'][0]['batch_id'],
				'source_fingerprint' => $batch['pages'][0]['source_fingerprint'],
				'segments'           => $this->translated( $batch['segments'] ),
				'status'             => 'publish',
			),
			$edition
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $this->data( $response );
	}

	/**
	 * Walk the documented workflow on one format: list what is missing, fetch the parts
	 * over two pages with one batch ID, apply them in two calls (outdated,
	 * then up to date and published), change the original, fetch only what
	 * changed and apply it.
	 *
	 * @param string               $fixture Fixture file.
	 * @param array<string,string> $edit    Edit of the original.
	 */
	protected function run_workflow( string $fixture, array $edit ): void {
		$source = $this->format_post( $fixture );

		// 1. What is missing in German.
		$missing = $this->data(
			$this->api(
				'GET',
				'/content',
				array(
					'edition' => 'de',
					'status'  => 'missing',
				)
			)
		);
		$this->assertContains( $source, array_column( $missing['items'], 'id' ) );

		// The parts over two pages of one batch.
		$count = count( $this->fetch_all( $source, 'de', array( 'limit' => 200 ) )['segments'] );
		$half  = (int) ceil( $count / 2 );
		$first = $this->data(
			$this->api(
				'GET',
				"/content/post/{$source}/segments",
				array(
					'edition' => 'de',
					'limit'   => $half,
				)
			)
		);
		$this->assertNotNull( $first['next_cursor'] );
		$second = $this->data(
			$this->api(
				'GET',
				"/content/post/{$source}/segments",
				array(
					'edition' => 'de',
					'limit'   => $half,
					'cursor'  => $first['next_cursor'],
				)
			)
		);

		$this->assertNull( $second['next_cursor'] );
		$this->assertSame( $first['batch_id'], $second['batch_id'] );
		$this->assertSame( $first['source_fingerprint'], $second['source_fingerprint'] );
		$this->assertSame( $count, count( $first['segments'] ) + count( $second['segments'] ) );
		$this->assertNull( $first['translation'] );
		$this->assertSame( array( 'missing' ), array_values( array_unique( array_column( array_merge( $first['segments'], $second['segments'] ), 'status' ) ) ) );
		$this->assertSame( 'slug', $first['segments'][1]['key'], 'The slug is translated when the translation is created.' );

		// 2. Applied in two calls: outdated after the first, up to date after the second.
		$key      = 'translate:' . $source . ':de:1';
		$body     = array(
			'batch_id'           => $first['batch_id'],
			'source_fingerprint' => $first['source_fingerprint'],
			'segments'           => $this->translated( $first['segments'] ),
			'status'             => 'publish',
		);
		$response = $this->put_parts( $source, $body, 'de', array(), array( 'Idempotency-Key' => $key ) );
		$applied  = $this->data( $response );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $applied ) );
		$this->assertTrue( $applied['created'] );
		$this->assertSame( array_column( $body['segments'], 'key' ), $applied['applied'] );
		$this->assertSame( array(), $applied['rejected'] );
		$this->assertSame( 'outdated', $applied['status'] );
		$this->assertTrue( $applied['needs_update'] );
		$this->assertSame( 'publish', $applied['translation']['post_status'] );
		$this->assertSame( 'agent', $applied['translation']['origin'] );

		$target = (int) $applied['translation']['id'];
		$rest   = $this->put_parts(
			$source,
			array(
				'batch_id'           => $second['batch_id'],
				'source_fingerprint' => $second['source_fingerprint'],
				'segments'           => $this->translated( $second['segments'] ),
			)
		);
		$done   = $this->data( $rest );

		$this->assertSame( 200, $rest->get_status(), (string) wp_json_encode( $done ) );
		$this->assertFalse( $done['created'] );
		$this->assertSame( array(), $done['rejected'] );
		$this->assertSame( 'up_to_date', $done['status'], (string) wp_json_encode( $this->sync_report( $source ) ) );
		$this->assertSame( $target, $done['translation']['id'] );

		$report = $this->sync_report( $source );
		$this->assertSame( 'up_to_date', $report['status'] );
		$this->assertSame( '', $report['diff'] );
		$this->assertSame( 'agent', $report['baseline']['source'] );

		// A replay returns the first answer and changes nothing.
		$replay = $this->put_parts( $source, $body, 'de', array(), array( 'Idempotency-Key' => $key ) );
		$this->assertSame( 'true', $replay->get_headers()['Idempotent-Replayed'] ?? null );
		$this->assertSame( $applied, $this->data( $replay ) );
		$this->assertSame( 'up_to_date', $this->sync_report( $source )['status'] );

		// 3. The original changes; only what changed is fetched and applied.
		$this->edit( $source, $edit, 'Watering tomatoes properly' );

		$report = $this->sync_report( $source );
		$this->assertSame( 'outdated', $report['status'] );
		$this->assertStringContainsString( '+Watering tomatoes properly', (string) $report['diff'] );
		$this->assertStringContainsString( '-Watering tomatoes', (string) $report['diff'] );

		$changed = $this->fetch_all( $source, 'de', array( 'only' => 'changed' ) );
		$keys    = array_column( $changed['segments'], 'key' );

		$this->assertContains( 'title', $keys );
		$this->assertCount( 2, $keys, (string) wp_json_encode( $changed['segments'] ) );
		$this->assertSame( array( 'changed' ), array_values( array_unique( array_column( $changed['segments'], 'status' ) ) ) );
		$this->assertSame( 'Watering tomatoes properly', $changed['segments'][0]['change']['after'] );
		$this->assertSame( 'Watering tomatoes', $changed['segments'][0]['change']['before'] );
		$this->assertSame( 'DE Watering tomatoes', $changed['segments'][0]['existing_translation'] );
		$this->assertMatchesRegularExpression( '/^sha256:[0-9a-f]{64}$/', (string) $changed['segments'][0]['target_hash'] );

		$update = $this->put_parts(
			$source,
			array(
				'batch_id'           => $changed['pages'][0]['batch_id'],
				'source_fingerprint' => $changed['pages'][0]['source_fingerprint'],
				'segments'           => array_map(
					static fn ( array $part, array $segment ): array => $part + array( 'target_hash' => $segment['target_hash'] ),
					$this->translated( $changed['segments'] ),
					$changed['segments']
				),
			)
		);

		$this->assertSame( 200, $update->get_status(), (string) wp_json_encode( $update->get_data() ) );
		$this->assertSame( 'up_to_date', $this->data( $update )['status'] );
		$this->assertSame( 'DE Watering tomatoes properly', get_post_field( 'post_title', $target ) );
		$this->assertSame( 'up_to_date', $this->sync_report( $source )['status'] );
	}
}
