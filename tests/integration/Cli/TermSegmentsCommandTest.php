<?php
/**
 * `wp sitechorus segments --kind=term` gives the API's results.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Cli;

use SiteChorus\Cli\SegmentsCommand;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Support\ServiceError;
use SiteChorus\Tests\Support\SegmentsApiTestCase;

final class TermSegmentsCommandTest extends SegmentsApiTestCase {

	public function test_segments_get_and_apply_work_for_a_term(): void {
		$source = self::factory()->category->create(
			array(
				'name'        => 'Garden',
				'description' => "Beds and paths.\n\nSoil and water.",
			)
		);

		$batch = SegmentsCommand::batch( $source, 'de', null, ObjectRef::TERM );
		$api   = $this->data(
			$this->api(
				'GET',
				"/content/term/{$source}/segments",
				array(
					'edition' => 'de',
					'limit'   => 1,
				)
			)
		);

		$this->assertSame( 'term', $batch['object']['kind'] );
		$this->assertSame( array( 'name', 'slug', 'description/text/0', 'description/text/1' ), array_column( $batch['segments'], 'key' ) );
		$this->assertSame( $api['source_fingerprint'], $batch['source_fingerprint'] );
		$this->assertNull( $batch['next_cursor'] );

		$file = $batch;
		foreach ( $file['segments'] as $index => $part ) {
			$file['segments'][ $index ]['text'] = 'slug' === $part['key'] ? 'garten' : 'DE ' . $part['text'];
		}

		$dry = SegmentsCommand::apply_in_chunks( $source, 'de', $file, true, ObjectRef::TERM );
		$this->assertTrue( $dry['created'] );
		$this->assertSame( array( 'Create a German translation of the category "Garden" and link it.', 'Apply 4 parts.' ), $dry['summary'] );
		$this->assertSame( '', get_term_meta( $source, GroupMeta::GROUP, true ) );

		$result = SegmentsCommand::apply_in_chunks( $source, 'de', $file, false, ObjectRef::TERM );
		$german = get_term( (int) $result['translation']['id'], 'category' );

		$this->assertTrue( $result['created'] );
		$this->assertSame( 'up_to_date', $result['status'] );
		$this->assertSame( array( 'Created a German translation of the category "Garden" and linked it.', 'Applied 4 parts.' ), $result['summary'] );
		$this->assertSame( 'DE Garden', $german->name );
		$this->assertSame( 'garten', $german->slug );
		$this->assertSame( 'de', $result['translation']['edition'] );

		// Parts that no longer match the original are refused, as over the API.
		try {
			SegmentsCommand::apply_in_chunks(
				$source,
				'de',
				array(
					'segments' => array(
						array(
							'key'  => 'name',
							'hash' => 'sha256:stale',
							'text' => 'Garten',
						),
					),
				),
				false,
				ObjectRef::TERM
			);
			$this->fail( 'Parts that cannot be applied were accepted.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_segments_rejected', $error->error_code );
			$this->assertSame( 'sitechorus_source_changed', $error->details['rejected'][0]['code'] );
		}
	}
}
