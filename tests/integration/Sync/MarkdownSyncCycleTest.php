<?php
/**
 * The full sync cycle on a Markdown post with the pinned Githuber MD.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Sync;

use SiteChorus\Sync\ContentFormat;
use SiteChorus\Sync\PartState;
use SiteChorus\Tests\Support\SyncTestCase;

/**
 * Runs with Githuber MD loaded as on a real site outside wp-admin.
 *
 * @group githuber
 */
final class MarkdownSyncCycleTest extends SyncTestCase {

	public function test_the_full_cycle_keeps_the_translation_in_markdown(): void {
		$this->run_cycle(
			array(
				'fixture'   => 'markdown-post.md',
				'title'     => 'Rye bread',
				'new_title' => 'Rye bread at home',
				'hand'      => array(
					'md/2/h2'  => 'Was du brauchst',
					'md/5/0/p' => 'Roggenteig klebt.',
				),
				'deleted'   => array(
					'unit' => 'md/11',
					'key'  => 'md/11/p',
					'text' => 'DE Questions go to',
				),
				'edits'     => array(
					'## What you need'    => '## What you need at home',
					"> Rye dough is sticky.\n> Do not add more flour.\n\n" => '',
					'- 10 g salt'         => '- 12 g salt',
					"2. Rest the dough for an hour.\n3. Shape it with wet hands." => "2. Shape it with wet hands.\n3. Rest the dough for an hour.",
					"```bash\n"           => "The crust should be dark.\n\n```bash\n",
					"- 500 g rye flour\n" => '',
				),
				'changed'   => array( 'Rye bread at home', '12 g salt' ),
				'added'     => array( 'The crust should be dark.' ),
				'moved'     => 1,
				'removed'   => array( '500 g rye flour' ),
				'conflicts' => array(
					PartState::DECISION_CHANGED => 'What you need',
					PartState::DECISION_REMOVED_IN_ORIGINAL => "Rye dough is sticky.\nDo not add more flour.",
				),
				'order'     => array( 'DE Shape it with wet hands.', 'DE Rest the dough for an hour.' ),
			)
		);

		$target = (int) array_key_last( $this->markdown_translations() );
		$html   = (string) get_post_field( 'post_content', $target );

		$this->assertTrue( (bool) get_post_meta( $target, ContentFormat::MARKDOWN_META, true ), 'The translation is still Markdown.' );
		$this->assertStringContainsString( '<p>NEW The crust should be dark.</p>', $html, 'Githuber MD rendered the update.' );
		$this->assertStringContainsString( '<h2>Was du brauchst</h2>', $html );
	}

	/**
	 * Markdown posts in German, by ID.
	 *
	 * @return array<int,true>
	 */
	private function markdown_translations(): array {
		$ids = get_posts(
			array(
				'post_type'        => 'post',
				'post_status'      => 'any',
				'edition'          => 'de',
				'fields'           => 'ids',
				'suppress_filters' => false,
				'orderby'          => 'ID',
				'order'            => 'ASC',
			)
		);

		return array_fill_keys( array_map( 'intval', $ids ), true );
	}
}
