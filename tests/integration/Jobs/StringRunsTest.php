<?php
/**
 * Runs over theme and plugin texts.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Security\Actor;
use SiteChorus\Strings\Catalogue;
use SiteChorus\Strings\Compiler;
use SiteChorus\Strings\CatalogueString;
use SiteChorus\Strings\FoundText;
use SiteChorus\Strings\StringsService;
use SiteChorus\Tests\Support\JobsTestCase;
use SiteChorus\Tests\Support\StringsFixtures;
use WP_Translation_File;

final class StringRunsTest extends JobsTestCase {

	use StringsFixtures;

	/**
	 * Catalogue IDs by original.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	public function set_up(): void {
		parent::set_up();

		$texts     = array(
			new FoundText( 'birkenhof', 'Read more' ),
			new FoundText( 'birkenhof', 'Designed with %s' ),
			new FoundText( 'birkenhof', '%d comment', '', '%d comments' ),
			new FoundText( 'birkenhof', 'Opening hours' ),
		);
		$ids       = ( new Catalogue() )->record( $texts, CatalogueString::FROM_THEME, 'birkenhof', gmdate( 'Y-m-d H:i:s' ) );
		$this->ids = array();

		foreach ( $texts as $text ) {
			$this->ids[ $text->original ] = $ids[ $text->hash() ];
		}

		// A person translated the opening hours.
		( new StringsService() )->set( Actor::command_line(), $this->ids['Opening hours'], 'de', array( 'text' => 'Öffnungszeiten' ) );
	}

	public function tear_down(): void {
		$this->clean_up_strings();

		parent::tear_down();
	}

	public function test_a_run_selects_texts_by_the_words_of_their_context(): void {
		( new Catalogue() )->record( array( new FoundText( 'birkenhof', 'Send', 'Submit button' ), new FoundText( 'birkenhof', 'Send', 'Mail verb' ) ), CatalogueString::FROM_THEME, 'birkenhof', gmdate( 'Y-m-d H:i:s' ) );

		$estimate = $this->estimate(
			array(
				'selection' => array( 'strings' => array( 'filter' => array( 'context' => 'button' ) ) ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		);

		$this->assertSame( 1, $estimate['estimate']['strings'], 'Only the text whose context holds "button".' );
		$this->assertSame( 1, $estimate['estimate']['items']['create'] );
	}

	public function test_a_list_filter_a_run_does_not_take_is_refused_naming_the_filters_it_does(): void {
		// `shown` filters `GET /strings` but not a run: an agent that copies its list query learns to keep `context`.
		$refused = $this->assert_error(
			$this->api(
				'POST',
				'/jobs/estimate',
				array(),
				array(
					'selection' => array(
						'strings' => array(
							'filter' => array(
								'context' => 'button',
								'shown'   => 'visitors',
							),
						),
					),
					'editions'  => array( 'de' ),
					'source'    => 'wordpress-ai',
				)
			),
			400,
			'sitechorus_invalid_selection'
		);

		$this->assertSame( 'The filter "shown" is not one of the filters of the texts list ("edition", "status", "domain", "search", "context"), or its value is not text.', $refused['message'] );
	}

	public function test_a_run_translates_the_untranslated_texts_and_keeps_a_persons(): void {
		$estimate = $this->estimate(
			array(
				'selection' => array( 'strings' => array( 'filter' => array( 'status' => 'untranslated' ) ) ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		);
		$this->assertSame( 3, $estimate['estimate']['strings'] );
		$this->assertSame( 0, $estimate['estimate']['posts'] );
		$this->assertSame( 3, $estimate['estimate']['items']['create'] );
		$this->assertSame( 4, $estimate['estimate']['segments'], 'One part per text, one per plural form for the comments.' );
		$this->assertStringStartsWith( '3 texts, about', $estimate['estimate']['sentence'] );
		$this->assertContains( 'Translate 3 texts; they show on the site when the run ends.', $estimate['summary'] );

		// The texts of a run with IDs, the person's included.
		$started = $this->start_confirmed(
			array(
				'selection' => array( 'strings' => array( 'ids' => array_values( $this->ids ) ) ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		);
		$this->assertSame( '3 theme or plugin texts into German with WordPress AI', $started['job']['title'], 'The text a person translated is left as it is, so the title does not count it.' );

		$job = $this->work( (string) $started['job']['id'] );

		$this->assertSame( 'done', $job['status'] );
		$items = array_column( $job['items'], null, 'title' );
		$this->assertSame( 'done', $items['Read more']['status'] );
		$this->assertSame(
			array(
				'kind' => 'string',
				'id'   => $this->ids['Read more'],
			),
			$items['Read more']['object']
		);
		$this->assertNull( $items['Read more']['translation'], 'The translation lives in the catalogue, not in a post.' );
		$this->assertNull( $items['Read more']['post'] );
		$this->assertSame( 'skipped', $items['Opening hours']['status'] );
		$this->assertSame( 'A person translated this text, so the run left it as it is.', $items['Opening hours']['note'] );

		// The markers came back as placeholders, and the file was written once at the end.
		$file = WP_Translation_File::create( Compiler::file( 'de', 'birkenhof' ) );
		$this->assertSame( 'DE Read more', $file->translate( 'Read more' ) );
		$this->assertSame( 'DE Designed with %s', $file->translate( 'Designed with %s' ) );
		$this->assertSame( "DE %d comment\0DE %d comments", $file->translate( '%d comment' ) );
		$this->assertSame( 'Öffnungszeiten', $file->translate( 'Opening hours' ) );

		$catalogue = new Catalogue();
		$read_more = $catalogue->find( $this->ids['Read more'] );
		$this->assertInstanceOf( CatalogueString::class, $read_more );
		$this->assertSame( 'run', $catalogue->translation( $read_more, 'de' )?->origin );
		$this->assertStringNotContainsString( '<1/>', (string) file_get_contents( Compiler::file( 'de', 'birkenhof' ) ) );

		// A second run updates a run's translation but still keeps the person's.
		$again = $this->work(
			(string) $this->start_confirmed(
				array(
					'selection' => array( 'strings' => array( 'ids' => array( $this->ids['Read more'], $this->ids['Opening hours'] ) ) ),
					'editions'  => array( 'de' ),
					'source'    => 'wordpress-ai',
				)
			)['job']['id']
		);
		$this->assertSame( array( 'done', 'skipped' ), array_column( $again['items'], 'status' ) );
		$this->assertSame( 'update', $again['items'][0]['action'] );
	}

	public function test_a_source_that_does_not_translate_texts_is_refused_with_the_ones_that_do(): void {
		$refused = $this->assert_error(
			$this->api(
				'POST',
				'/jobs/estimate',
				array(),
				array(
					'selection' => array( 'strings' => array( 'ids' => array( $this->ids['Read more'] ) ) ),
					'editions'  => array( 'de' ),
					'source'    => 'manual',
				)
			),
			409,
			'sitechorus_strings_unsupported'
		);

		$this->assertSame( 'This source does not translate theme and plugin texts.', $refused['message'] );
		$this->assertSame( array( 'wordpress-ai', 'deepl', 'unspar' ), $refused['data']['details']['sources'] );
		$this->assertSame( 'Choose a source that translates them: WordPress AI, DeepL, and UnSpar.', $refused['data']['next_step']['text'] );

		$sources = array_column( $this->data( $this->api( 'GET', '/sources' ) )['items'], null, 'id' );
		$this->assertTrue( $sources['wordpress-ai']['capabilities']['strings'] );
		$this->assertFalse( $sources['manual']['capabilities']['strings'] );
		$this->assertFalse( $sources['agent']['capabilities']['strings'] );

		// The coding agent translates nothing in runs, and texts not at all: the texts' refusal comes first.
		$this->assert_error(
			$this->api(
				'POST',
				'/jobs/estimate',
				array(),
				array(
					'selection' => array( 'strings' => array( 'ids' => array( $this->ids['Read more'] ) ) ),
					'editions'  => array( 'de' ),
					'source'    => 'agent',
				)
			),
			409,
			'sitechorus_strings_unsupported'
		);

		$this->assert_error(
			$this->api(
				'POST',
				'/jobs/estimate',
				array(),
				array(
					'selection' => array( 'strings' => array( 'ids' => array( 0 ) ) ),
					'editions'  => array( 'de' ),
					'source'    => 'wordpress-ai',
				)
			),
			400,
			'sitechorus_invalid_selection'
		);
	}

	public function test_a_filter_with_an_unknown_status_or_language_selects_nothing(): void {
		foreach ( array(
			array( 'status' => 'untranslatd' ),
			array(
				'status'  => 'untranslated',
				'edition' => 'xx',
			),
		) as $filter ) {
			$this->assert_error(
				$this->api(
					'POST',
					'/jobs',
					array(),
					array(
						'selection' => array( 'strings' => array( 'filter' => $filter ) ),
						'editions'  => array( 'de' ),
						'source'    => 'wordpress-ai',
						'dry_run'   => true,
					)
				),
				400,
				'sitechorus_invalid_selection'
			);
		}

		$this->assertSame( array(), $this->ai->calls, 'Nothing was sent.' );
	}

	public function test_a_placeholder_the_source_dropped_fails_the_text_and_sends_nothing_twice(): void {
		$this->ai->queue = array( 'drop_placeholders' );

		$job   = $this->work( $this->start_strings( array( $this->ids['Designed with %s'] ) ) );
		$items = $job['items'];

		$this->assertSame( 'failed', $items[0]['status'] );
		$this->assertSame( 'sitechorus_placeholder_mismatch', $items[0]['error']['code'] );
		$designed = ( new Catalogue() )->find( $this->ids['Designed with %s'] );
		$this->assertInstanceOf( CatalogueString::class, $designed );
		$this->assertNull( ( new Catalogue() )->translation( $designed, 'de' ) );
		$this->assertSame( 'Öffnungszeiten', WP_Translation_File::create( Compiler::file( 'de', 'birkenhof' ) )->translate( 'Opening hours' ), 'The file holds only what was translated.' );
		$this->assertFalse( WP_Translation_File::create( Compiler::file( 'de', 'birkenhof' ) )->translate( 'Designed with %s' ) );
	}

	/**
	 * Start a confirmed WordPress AI run over texts into German.
	 *
	 * @param list<int> $ids Catalogue IDs.
	 * @return string Run ID.
	 */
	private function start_strings( array $ids ): string {
		return (string) $this->start_confirmed(
			array(
				'selection' => array( 'strings' => array( 'ids' => $ids ) ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		)['job']['id'];
	}
}
