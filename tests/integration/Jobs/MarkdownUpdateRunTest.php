<?php
/**
 * The whole update loop on a Markdown post with the pinned Githuber MD.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Security\Actor;
use SiteChorus\Sync\ContentFormat;
use SiteChorus\Sync\PartState;
use SiteChorus\Sync\Sync;
use SiteChorus\Tests\Support\JobsTestCase;

/**
 * Runs with Githuber MD loaded as on a real site outside wp-admin.
 *
 * @group githuber
 */
final class MarkdownUpdateRunTest extends JobsTestCase {

	public function test_an_update_run_keeps_the_translation_in_markdown(): void {
		$target = $this->run_scenario(
			array(
				'fixture'   => 'markdown-post.md',
				'title'     => 'Rye bread',
				'new_title' => 'Rye bread at home',
				'hand'      => array(
					'md/2/h2'  => 'Was du brauchst',
					'md/5/0/p' => 'Roggenteig klebt.',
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
				'removed'   => array( '500 g rye flour' ),
				'conflicts' => array(
					PartState::DECISION_CHANGED => 'What you need',
					PartState::DECISION_REMOVED_IN_ORIGINAL => "Rye dough is sticky.\nDo not add more flour.",
				),
				'order'     => array( 'DE Shape it with wet hands.', 'DE Rest the dough for an hour.' ),
			)
		);

		$html = (string) get_post_field( 'post_content', $target );

		$this->assertTrue( (bool) get_post_meta( $target, ContentFormat::MARKDOWN_META, true ), 'The translation is still Markdown.' );
		$this->assertStringContainsString( '<p>DE The crust should be dark.</p>', $html, 'Githuber MD rendered the update.' );
		$this->assertStringContainsString( '<h2>DE What you need at home</h2>', $html, 'The taken part is rendered.' );
	}

	/** WordPress writes `>` as `&gt;` for people who may not publish any HTML, which in Markdown is no quote any more. */
	public function test_quotes_stay_quotes_whoever_saves_them(): void {
		$text   = "Water & mulch.\n\n> Early.\n>\n> > Deeply.\n\n- One\n  > `a && b`";
		$german = "DE Water & mulch well.\n\n> DE Early.\n>\n> > DE Deeply.\n\n- DE One\n  > `a && b`";
		$post   = $this->format_post( 'markdown-post.md' );
		$this->write( $post, $text );
		$target = (int) $this->translate_over_api( $post )['translation']['id'];
		$this->edit( $post, array( 'mulch.' => 'mulch well.' ) );

		$fetched = $this->translated( $this->fetch_all( $post, 'de', array( 'only' => 'changed' ) )['segments'] );
		$person  = $this->restricted_admin();
		$done    = ( new Sync() )->apply_parts( Actor::user( $person ), $post, 'de', $fetched );

		clean_post_cache( $target );
		$this->assertCount( 1, $done['applied'] );
		$this->assertSame( $german, get_post( $target )->post_content_filtered );
		$this->assertSame( 3, substr_count( (string) get_post_field( 'post_content', $target ), '<blockquote>' ) );

		// The original as Githuber MD keeps it when that person saves it there.
		$keys = array_column( $this->fetch_all( $post )['segments'], 'key' );
		wp_update_post(
			array(
				'ID'                    => $post,
				'post_content_filtered' => (string) preg_replace( '/^>/m', '&gt;', get_post( $post )->post_content_filtered ),
			)
		);
		$this->assertStringContainsString( "&gt; Early.\n&gt;\n", get_post( $post )->post_content_filtered );
		$this->assertSame( $keys, array_column( $this->fetch_all( $post )['segments'], 'key' ), 'The same parts, quotes too.' );
	}
}
