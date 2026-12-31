<?php
/**
 * `wp sitechorus translate --again [--include-edited]`.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Cli;

use SiteChorus\Cli\TranslateCommand;
use SiteChorus\Jobs\Job;
use SiteChorus\Jobs\JobService;
use SiteChorus\Jobs\Selection;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\JobsTestCase;

final class TranslateAgainCommandTest extends JobsTestCase {

	public function test_the_ids_or_every_version_of_a_language_are_translated_again(): void {
		$post   = $this->format_post( 'blocks-post.html' );
		$target = (int) $this->work( $this->start_ai( array( $post ) ) )['items'][0]['translation'];
		$this->format_post( 'blocks-post.html', 'Pruning roses' );

		// With IDs: those posts, translating again.
		$by_ids = TranslateCommand::requests( array( $post ), '', array( 'de' ), 'wordpress-ai', '', null, array(), Job::OPERATION_AGAIN )[0]( null );
		$this->assertSame( Job::OPERATION_AGAIN, $by_ids->operation );
		$this->assertSame( Selection::IDS, $by_ids->selection->kind );

		$included = TranslateCommand::requests( array( $post ), '', array( 'de' ), 'wordpress-ai', '', null, array(), Job::OPERATION_AGAIN_ALL )[0]( null );
		$this->assertSame( Job::OPERATION_AGAIN_ALL, $included->operation );

		// Without IDs: one run per language of every post with a version, `any` by default.
		$requests = TranslateCommand::requests( array(), '', array( 'de' ), 'wordpress-ai', 'any', null, array(), Job::OPERATION_AGAIN );
		$this->assertCount( 1, $requests );
		$request = $requests[0]( null );
		$this->assertSame( Job::OPERATION_AGAIN, $request->operation );
		$this->assertSame(
			array(
				'edition' => 'de',
				'status'  => 'any',
			),
			$request->selection->filter
		);

		$dry = ( new JobService() )->start( Actor::command_line(), $request, true );
		$this->assertSame( 1, (int) $dry['estimate']['items']['total'], 'Only the post with a German version.' );
		$this->assertSame( 'again', $dry['estimate']['operation'] );
		$this->assertContains( 'Translate 1 post into German again; it keeps its address and publication state.', $dry['summary'] );
		$this->assertStringStartsWith( 'DE ', get_the_title( $target ), 'A dry run changes nothing.' );
	}

	public function test_options_that_do_not_go_with_translating_again_are_refused(): void {
		$this->assertNull( TranslateCommand::again_problem( true, false, '', '' ) );
		$this->assertNull( TranslateCommand::again_problem( true, true, 'post', 'up_to_date' ) );
		$this->assertNull( TranslateCommand::again_problem( false, false, '', 'missing' ) );

		$this->assertSame( 'Use --include-edited together with --again: it includes the parts edited by hand when pages are translated again.', TranslateCommand::again_problem( false, true, '', '' ) );

		foreach ( array( 'term', 'string', 'media' ) as $kind ) {
			$this->assertSame( 'Translate again works on pages and posts. Leave out --kind, or use --kind=post.', TranslateCommand::again_problem( true, false, $kind, '' ), $kind );
		}

		$this->assertSame( 'With --again, choose what to translate again with --status=any, up_to_date, outdated or draft.', TranslateCommand::again_problem( true, false, '', 'missing' ) );
		$this->assertSame( 'Use --status=any and --status=up_to_date together with --again.', TranslateCommand::again_problem( false, false, '', 'up_to_date' ) );
	}
}
