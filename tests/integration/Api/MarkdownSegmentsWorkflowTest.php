<?php
/**
 * The segments workflow on a Markdown post with the pinned Githuber MD.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use SiteChorus\Sync\ContentFormat;
use SiteChorus\Tests\Support\SegmentsApiTestCase;

/**
 * Runs with Githuber MD loaded as on a real site outside wp-admin.
 *
 * @group githuber
 */
final class MarkdownSegmentsWorkflowTest extends SegmentsApiTestCase {

	public function test_the_documented_workflow_works_step_by_step_and_stays_markdown(): void {
		$this->run_workflow( 'markdown-post.md', array( '- 10 g salt' => '- 12 g salt' ) );

		$translations = get_posts(
			array(
				'post_type'        => 'post',
				'post_status'      => 'any',
				'edition'          => 'de',
				'fields'           => 'ids',
				'suppress_filters' => false,
			)
		);
		$target       = (int) $translations[0];

		$this->assertTrue( (bool) get_post_meta( $target, ContentFormat::MARKDOWN_META, true ), 'The translation is still Markdown.' );
		$this->assertStringContainsString( 'DE 12 g salt', (string) get_post_field( 'post_content_filtered', $target ) );
		$this->assertStringContainsString( '<li>DE 12 g salt</li>', (string) get_post_field( 'post_content', $target ), 'Githuber MD rendered the update.' );
	}
}
