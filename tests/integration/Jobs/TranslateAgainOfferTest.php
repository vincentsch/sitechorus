<?php
/**
 * The offer to translate a language again once its notes, its glossary
 * entries or the lines its market details make changed: recorded once,
 * shown on the Overview and the language's page, and gone with Not now, a
 * run that translates it again, or the language.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Admin\Labels;
use SiteChorus\Admin\LanguagesScreen;
use SiteChorus\Admin\OverviewScreen;
use SiteChorus\Admin\Screens;
use SiteChorus\Cli\EditionsCommand;
use SiteChorus\Cli\StatusCommand;
use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionService;
use SiteChorus\Jobs\TranslateAgainOffers;
use SiteChorus\Security\Actor;
use SiteChorus\Sources\UnSpar\Connection;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Sync\Sync;
use SiteChorus\Sync\WordCounts;
use SiteChorus\Tests\Support\UnSparRunsTestCase;

final class TranslateAgainOfferTest extends UnSparRunsTestCase {

	public static function set_up_before_class(): void {
		parent::set_up_before_class();

		// WP-CLI's helpers, which a real command line loads itself.
		if ( ! function_exists( 'WP_CLI\Utils\get_flag_value' ) ) {
			require_once dirname( __DIR__, 3 ) . '/vendor/wp-cli/wp-cli/php/utils.php';
		}
	}

	public function tear_down(): void {
		$_POST    = array();
		$_REQUEST = array();
		$_GET     = array();

		parent::tear_down();
	}

	/**
	 * Posts translated into German with UnSpar, which also stores UnSpar's rate.
	 *
	 * @param int $count How many.
	 * @return list<int>
	 */
	private function translated_posts( int $count ): array {
		$posts = array();

		for ( $i = 1; $i <= $count; $i++ ) {
			$posts[] = $this->format_post( 'blocks-post.html', 'Watering tomatoes ' . $i );
		}

		$job = $this->work_unspar( $this->start_unspar( $posts )['job'] );
		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( array_column( $job['items'], 'error' ) ) );

		return $posts;
	}

	/**
	 * Change settings through the API.
	 *
	 * @param array<string,mixed> $changes Changes.
	 * @return array<string,mixed>
	 */
	private function change( array $changes ): array {
		$response = $this->api( 'PATCH', '/settings', array(), $changes );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $this->data( $response );
	}

	/**
	 * The offer rows of `GET /status`.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function offer_rows(): array {
		$status = $this->data( $this->api( 'GET', '/status' ) );

		return array_values( array_filter( $status['attention'], static fn ( array $row ): bool => 'notes_changed' === $row['kind'] ) );
	}

	/**
	 * A screen's output.
	 *
	 * @param callable():void $render Renders it.
	 * @return string
	 */
	private static function output( callable $render ): string {
		ob_start();

		try {
			$render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	public function test_a_change_of_the_notes_or_the_glossary_records_one_offer_and_a_change_that_alters_nothing_records_none(): void {
		$this->add_edition( 'fr', 'French' );
		$this->translated_posts( 1 );
		$this->assertSame( array(), TranslateAgainOffers::all(), 'The plugin\'s own defaults offer nothing.' );

		// French has no translation with a baseline, so its notes offer nothing.
		$this->change( array( 'translation_notes' => array( 'fr' => array( 'readers' => 'Canada' ) ) ) );
		$this->assertSame( array(), TranslateAgainOffers::all() );

		$this->change(
			array(
				'translation_notes' => array(
					'fr' => array( 'readers' => 'Canada' ),
					'de' => array( 'readers' => 'Austria' ),
				),
			)
		);
		$offers = TranslateAgainOffers::all();
		$this->assertSame( array( 'de' ), array_keys( $offers ) );
		$this->assertSame( get_current_user_id(), $offers['de']['by'], 'Who changed the notes.' );
		$this->assertGreaterThan( 0, $offers['de']['by'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $offers['de']['at'] );
		$this->assertArrayNotHasKey( TranslateAgainOffers::OPTION, wp_load_alloptions(), 'The option is not autoloaded.' );

		// The same notes again, or instructions of spaces only, change no line: nothing is recorded.
		TranslateAgainOffers::forget( 'de' );
		$this->change(
			array(
				'translation_notes' => array(
					'fr' => array( 'readers' => 'Canada' ),
					'de' => array(
						'readers'      => 'Austria',
						'instructions' => '   ',
					),
				),
			)
		);
		$this->assertSame( array(), TranslateAgainOffers::all() );

		// A glossary entry that reaches German offers again; one that only has French offers nothing for German.
		$this->change(
			array(
				'glossary' => array(
					array(
						'term'         => 'raised bed',
						'translations' => array( 'fr' => 'potager surélevé' ),
					),
				),
			)
		);
		$this->assertSame( array(), TranslateAgainOffers::all() );

		$this->change(
			array(
				'glossary' => array(
					array(
						'term'         => 'raised bed',
						'translations' => array(
							'fr' => 'potager surélevé',
							'de' => 'Hochbeet',
						),
					),
				),
			)
		);
		$this->assertSame( array( 'de' ), array_keys( TranslateAgainOffers::all() ) );

		// A dry run records nothing.
		TranslateAgainOffers::forget( 'de' );
		$this->assertSame( 200, $this->api( 'PATCH', '/settings', array( 'dry_run' => 'true' ), array( 'translation_notes' => array( 'de' => array( 'readers' => 'Switzerland' ) ) ) )->get_status() );
		$this->assertSame( array(), TranslateAgainOffers::all() );
	}

	public function test_both_calls_name_the_languages_whose_instructions_change_and_the_pages_offered_again(): void {
		$this->add_edition( 'fr', 'French' );
		$posts = $this->translated_posts( 2 );

		$both = array(
			'translation_notes' => array(
				'de' => array( 'readers' => 'Austria' ),
				'fr' => array( 'readers' => 'Canada' ),
			),
		);

		// The dry run names both languages and the German pages, and records nothing.
		$preview = $this->data( $this->api( 'PATCH', '/settings', array( 'dry_run' => 'true' ), $both ) );
		$this->assertSame( array( 'de', 'fr' ), $preview['notes_changed'] );
		$this->assertSame(
			array(
				'Would change the translation notes.',
				'From now on, German and French pages would be translated with the new instructions, and SiteChorus would offer to translate the 2 German pages again.',
			),
			$preview['summary']
		);
		$this->assertSame( array(), TranslateAgainOffers::all() );

		// The real call names the same languages and pages; French, without translations SiteChorus tracks, gets no offer.
		$changed = $this->change( $both );
		$this->assertSame( $preview['notes_changed'], $changed['notes_changed'] );
		$this->assertSame(
			array(
				'Changed the translation notes.',
				'From now on, German and French pages are translated with the new instructions. SiteChorus offers to translate the 2 German pages again under Needs attention.',
			),
			$changed['summary']
		);
		$this->assertSame( array( 'de' ), array_keys( TranslateAgainOffers::all() ) );
		$this->assertSame( array( 'de' ), array_column( $this->offer_rows(), 'edition' ) );
		$this->assertSame( 2, TranslateAgainOffers::facts( 'de' )['pages'], 'The sentence counts what the offer counts.' );

		// Only German: its pages are "their" pages.
		$german  = array(
			'translation_notes' => array(
				'de' => array( 'readers' => 'Switzerland' ),
				'fr' => array( 'readers' => 'Canada' ),
			),
		);
		$preview = $this->data( $this->api( 'PATCH', '/settings', array( 'dry_run' => 'true' ), $german ) );
		$this->assertSame( array( 'de' ), $preview['notes_changed'] );
		$this->assertSame( 'From now on, German pages would be translated with the new instructions, and SiteChorus would offer to translate their 2 pages again.', $preview['summary'][1] );
		$changed = $this->change( $german );
		$this->assertSame( array( 'de' ), $changed['notes_changed'] );
		$this->assertSame( 'From now on, German pages are translated with the new instructions. SiteChorus offers to translate their 2 pages again under Needs attention.', $changed['summary'][1] );

		// Only French: the first half, on both calls, and no offer.
		TranslateAgainOffers::forget( 'de' );
		$french  = array(
			'translation_notes' => array(
				'de' => array( 'readers' => 'Switzerland' ),
				'fr' => array( 'readers' => 'Belgium' ),
			),
		);
		$preview = $this->data( $this->api( 'PATCH', '/settings', array( 'dry_run' => 'true' ), $french ) );
		$this->assertSame( array( 'fr' ), $preview['notes_changed'] );
		$this->assertSame( array( 'Would change the translation notes.', 'From now on, French pages would be translated with the new instructions.' ), $preview['summary'] );
		$changed = $this->change( $french );
		$this->assertSame( array( 'fr' ), $changed['notes_changed'] );
		$this->assertSame( array( 'Changed the translation notes.', 'From now on, French pages are translated with the new instructions.' ), $changed['summary'] );
		$this->assertSame( array(), TranslateAgainOffers::all() );

		// A glossary entry that reaches both languages, once one original is a draft again, which the offer leaves out.
		wp_update_post(
			array(
				'ID'          => $posts[0],
				'post_status' => 'draft',
			)
		);
		$glossary = $this->change(
			array(
				'glossary' => array(
					array(
						'term'         => 'raised bed',
						'translations' => array(
							'de' => 'Hochbeet',
							'fr' => 'potager surélevé',
						),
					),
				),
			)
		);
		$this->assertSame( array( 'de', 'fr' ), $glossary['notes_changed'] );
		$this->assertSame(
			array(
				'Changed the glossary.',
				'From now on, German and French pages are translated with the new instructions. SiteChorus offers to translate the 1 German page again under Needs attention.',
			),
			$glossary['summary']
		);
	}

	public function test_a_change_that_gives_no_language_other_instructions_says_so_and_names_none(): void {
		$this->translated_posts( 1 );
		$main = ( new EditionRegistry() )->main()->id;

		// A glossary term without translations reaches no language's sources.
		$term = array( 'glossary' => array( array( 'term' => 'SiteChorus' ) ) );

		$preview = $this->data( $this->api( 'PATCH', '/settings', array( 'dry_run' => 'true' ), $term ) );
		$this->assertSame( array(), $preview['notes_changed'] );
		$this->assertSame( array( 'Would change the glossary.', 'No language\'s translation instructions change.' ), $preview['summary'] );

		$changed = $this->change( $term );
		$this->assertSame( array( 'glossary' ), $changed['fields'] );
		$this->assertSame( array(), $changed['notes_changed'] );
		$this->assertSame( array( 'Changed the glossary.', 'No language\'s translation instructions change.' ), $changed['summary'] );

		// Nor do the main language's own notes: its pages are the originals.
		$notes = $this->change( array( 'translation_notes' => array( $main => array( 'readers' => 'Canada' ) ) ) );
		$this->assertSame( array( 'translation_notes' ), $notes['fields'] );
		$this->assertSame( array(), $notes['notes_changed'] );
		$this->assertSame( array( 'Changed the translation notes.', 'No language\'s translation instructions change.' ), $notes['summary'] );
		$this->assertSame( array(), TranslateAgainOffers::all() );

		// A change of other settings has no such sentence.
		$other = $this->change( array( 'keep_activity' => '2_years' ) );
		$this->assertSame( array(), $other['notes_changed'] );
		$this->assertSame( array( 'Changed how long activity is kept.' ), $other['summary'] );
	}

	public function test_the_row_counts_the_pages_with_their_words_and_credits_and_opens_the_dialog_to_translate_again(): void {
		$posts = $this->translated_posts( 2 );
		$this->change( array( 'translation_notes' => array( 'de' => array( 'readers' => 'Austria' ) ) ) );

		$rows = $this->offer_rows();
		$this->assertCount( 1, $rows );

		$facts = TranslateAgainOffers::facts( 'de' );
		$this->assertSame( 2, $facts['pages'] );
		$this->assertGreaterThan( 0, $facts['words'] );
		$this->assertNotNull( $facts['credits'], 'UnSpar reported a rate with its first estimate.' );

		$date = wp_date( 'j F', (int) strtotime( TranslateAgainOffers::all()['de']['at'] ) );
		$this->assertSame(
			'The translation notes for German changed on ' . $date . '. 2 posts were translated before that. Translate them again? About ' . number_format_i18n( Labels::rounded( $facts['words'] ) ) . ' words, about ' . Labels::amount( (int) $facts['credits'], 'credits' ) . ' with UnSpar.',
			$rows[0]['sentence']
		);
		$this->assertSame( 'de', $rows[0]['edition'] );
		$this->assertSame( 'Translate again', $rows[0]['action']['label'] );
		$this->assertSame( 'POST /jobs', $rows[0]['action']['api'] );
		$this->assertStringContainsString( 'view=translate', $rows[0]['action']['url'] );
		$this->assertStringContainsString( 'again=1', $rows[0]['action']['url'] );
		$this->assertSame( 'Not now', $rows[0]['secondary']['label'] );
		$this->assertSame( 'POST /editions/de/dismiss-offer', $rows[0]['secondary']['api'] );
		$this->assertSame( 'Translation notes', Labels::attention_kind( 'notes_changed' ) );

		// The same row on the command line, and a draft original leaves its translation out.
		wp_update_post(
			array(
				'ID'          => $posts[1],
				'post_status' => 'draft',
			)
		);
		$cli = array_values( array_filter( StatusCommand::report( Actor::command_line() )['attention'], static fn ( array $row ): bool => 'notes_changed' === $row['kind'] ) );
		$this->assertCount( 1, $cli );
		$this->assertStringContainsString( '1 post was translated before that. Translate it again?', $cli[0]['sentence'] );

		// The Overview shows it with "Translate again", which opens the dialog with the language's versions of the originals the change concerns and "Translate again" ticked, and "Not now".
		$html = self::output( static fn () => OverviewScreen::render() );
		$this->assertStringContainsString( esc_html( 'The translation notes for German changed on ' . $date . '.' ), $html );
		$this->assertMatchesRegularExpression( '/data-sitechorus-translate="[^"]*&quot;again&quot;:true/', $html );
		$this->assertStringContainsString( '&quot;filter&quot;:{&quot;edition&quot;:&quot;de&quot;,&quot;status&quot;:&quot;any&quot;,&quot;source_edition&quot;:&quot;en&quot;}', $html );
		$this->assertStringContainsString( 'name="sitechorus_action" value="dismiss_offer"', $html );
		$this->assertStringContainsString( '>Not now<', $html );
		$this->assertStringContainsString( '>Translation notes<', $html );
	}

	public function test_needs_attention_reads_the_offers_of_every_language_in_the_same_few_queries(): void {
		$this->add_edition( 'fr', 'French' );
		$posts = array(
			$this->format_post( 'blocks-post.html', 'Watering tomatoes 1' ),
			$this->format_post( 'blocks-post.html', 'Watering tomatoes 2' ),
		);
		$job   = $this->work_unspar( $this->start_unspar( $posts, array( 'de', 'fr' ) )['job'] );
		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( array_column( $job['items'], 'error' ) ) );

		// A glossary entry for both languages offers both.
		$this->change(
			array(
				'glossary' => array(
					array(
						'term'         => 'raised bed',
						'translations' => array(
							'de' => 'Hochbeet',
							'fr' => 'potager surélevé',
						),
					),
				),
			)
		);
		$this->assertSame( array( 'de', 'fr' ), array_keys( TranslateAgainOffers::all() ) );

		$two_languages = $this->attention_queries();
		$this->assertSame( array( 'de', 'fr' ), array_column( $two_languages['rows'], 'edition' ) );
		$this->assertStringContainsString( '2 posts were translated before that. Translate them again?', $two_languages['rows'][1]['sentence'] );

		TranslateAgainOffers::forget( 'fr' );
		$one_language = $this->attention_queries();
		$this->assertSame( array( 'de' ), array_column( $one_language['rows'], 'edition' ) );

		// The offers option, one query for the translations of every language with an offer, and UnSpar's stored connection for the credits.
		$this->assertSame( 3, $two_languages['queries'] );
		$this->assertSame( $one_language['queries'], $two_languages['queries'], 'A second language with an offer costs no query of its own.' );

		$facts = TranslateAgainOffers::facts_of( array( 'de', 'fr' ) );
		$this->assertSame( TranslateAgainOffers::facts( 'de' ), $facts['de'] );
		$this->assertSame( TranslateAgainOffers::facts( 'fr' ), $facts['fr'] );
		$this->assertSame( 2, $facts['fr']['pages'] );
	}

	/**
	 * The Needs attention rows of the offers with the queries they cost: the
	 * person, the languages and the autoloaded options loaded, as on every
	 * admin screen, and neither the offers nor UnSpar's stored connection.
	 *
	 * @return array{rows:list<array<string,mixed>>,queries:int}
	 */
	private function attention_queries(): array {
		global $wpdb;

		$offers = new TranslateAgainOffers();
		$actor  = Actor::user( $this->admin() );
		$offers->attention( $actor );
		wp_cache_delete( TranslateAgainOffers::OPTION, 'options' );
		wp_cache_delete( Connection::OPTION, 'options' );

		$before = $wpdb->num_queries;
		$rows   = $offers->attention( $actor );

		return array(
			'rows'    => $rows,
			'queries' => $wpdb->num_queries - $before,
		);
	}

	public function test_while_words_are_still_being_counted_the_row_names_no_credits(): void {
		$posts = $this->translated_posts( 2 );
		$this->change( array( 'translation_notes' => array( 'de' => array( 'readers' => 'Austria' ) ) ) );

		// The background count has not reached the originals, and this read has no time to
		// count their parts: their words are a stand-in from the title, excerpt and content,
		// which can be far too low where a page's text sits in custom fields.
		foreach ( $posts as $post ) {
			delete_post_meta( $post, WordCounts::META );
		}

		add_filter( 'sitechorus_word_count_budget', '__return_zero' );

		try {
			$facts = TranslateAgainOffers::facts( 'de' );
			$rows  = $this->offer_rows();
		} finally {
			remove_filter( 'sitechorus_word_count_budget', '__return_zero' );
		}

		$this->assertTrue( $facts['estimated'] ?? false );
		$this->assertGreaterThan( 0, $facts['words'] );
		$this->assertNull( $facts['credits'], 'No credits worked out from a stand-in.' );
		$this->assertStringEndsWith( 'Translate them again? About ' . number_format_i18n( Labels::rounded( $facts['words'] ) ) . ' words.', $rows[0]['sentence'] );

		// The next read counts the parts, and the credits come back with the finished count.
		$facts = TranslateAgainOffers::facts( 'de' );
		$this->assertFalse( $facts['estimated'] ?? true );
		$this->assertNotNull( $facts['credits'] );
		$this->assertStringEndsWith( 'Translate them again? About ' . number_format_i18n( Labels::rounded( $facts['words'] ) ) . ' words, about ' . Labels::amount( (int) $facts['credits'], 'credits' ) . ' with UnSpar.', $this->offer_rows()[0]['sentence'] );
	}

	public function test_above_the_500_items_of_a_run_the_offer_sends_people_to_translations(): void {
		$edition = ( new EditionRegistry() )->get( 'de' );
		$facts   = array(
			'pages'   => 515,
			'words'   => 366000,
			'credits' => 370,
		);
		$offer   = array(
			'at'      => '2026-11-24T09:00:00Z',
			'by'      => null,
			'sources' => null,
			'causes'  => array( TranslateAgainOffers::CAUSE_GLOSSARY ),
		);

		$this->assertSame(
			'The glossary for German changed on ' . wp_date( 'j F', (int) strtotime( '2026-11-24T09:00:00Z' ) ) . '. 515 posts were translated before that. Translate them again? About ' . number_format_i18n( 370000 ) . ' words, about 370 credits with UnSpar. One run takes at most 500: choose them on Translations.',
			TranslateAgainOffers::sentence( $edition, $offer, $facts )
		);

		$action = TranslateAgainOffers::action( $edition, $facts );
		$this->assertSame( Screens::url( Screens::TRANSLATIONS, array( 'edition' => 'de' ) ), $action['url'] );
		$this->assertSame( 'GET /content?edition=de&status=any', $action['api'] );

		$without = array( 'credits' => null ) + $facts;
		$this->assertStringContainsString( 'Translate them again? About ' . number_format_i18n( 370000 ) . ' words. One run', TranslateAgainOffers::sentence( $edition, $offer, $without ), 'Without a known rate, no credits.' );
	}

	public function test_the_count_and_words_are_what_the_run_translates_again_and_its_limit_counts_what_the_run_selects(): void {
		$this->translated_posts( 2 );
		$page = $this->format_post( 'blocks-post.html', 'Watering in summer', 'page' );
		$job  = $this->work_unspar( $this->start_unspar( array( $page ) )['job'] );
		$this->assertSame( 'done', $job['status'] );

		// A version not checked yet, linked by hand as after an import: the run selects it, then skips it.
		$linked = self::factory()->post->create(
			array(
				'post_title'  => 'Sowing beans',
				'post_status' => 'publish',
			)
		);
		$german = self::factory()->post->create(
			array(
				'post_title'  => 'Bohnen säen',
				'post_status' => 'publish',
			)
		);
		( new TranslationGroups() )->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $linked ),
				array(
					'id'      => $german,
					'edition' => 'de',
				),
			)
		);

		$again = static fn (): array => array(
			'selection' => array(
				'filter' => array(
					'edition' => 'de',
					'status'  => 'any',
				),
			),
			'editions'  => array( 'de' ),
			'source'    => 'wordpress-ai',
			'again'     => true,
		);
		$facts = TranslateAgainOffers::facts( 'de' );
		$run   = $this->estimate( $again() )['estimate'];
		$this->assertSame( 3, $facts['pages'] );
		$this->assertSame( (int) $run['items']['update'], $facts['pages'], 'The pages are those the run translates again.' );
		$this->assertSame( (int) $run['words'], $facts['words'], 'Their words are the run\'s: no slug is translated again.' );
		$this->assertSame( 4, $facts['selection'] ?? null, 'The run selects the version not checked yet too.' );
		$this->assertSame( (int) $run['existing'], $facts['selection'] ?? null );

		// A version in the trash is none: the run leaves it alone, and the offer does not count it.
		$trashed = (int) ( new Sync() )->member_for( $page, 'de' )?->ref->id;
		wp_trash_post( $trashed );
		$facts = TranslateAgainOffers::facts( 'de' );
		$run   = $this->estimate( $again() )['estimate'];
		$this->assertSame( 2, $facts['pages'] );
		$this->assertSame( (int) $run['items']['update'], $facts['pages'] );
		$this->assertSame( (int) $run['words'], $facts['words'] );
		$this->assertSame( 3, $facts['selection'] ?? null );
		$this->assertSame( (int) $run['existing'], $facts['selection'] ?? null );
		wp_untrash_post( $trashed );
		$this->assertSame( 3, TranslateAgainOffers::facts( 'de' )['pages'], 'Restored, it counts again.' );

		// Pages no longer translated: the offer counts only what runs translate.
		$this->change( array( 'translatable_post_types' => array( 'post' ) ) );
		$facts = TranslateAgainOffers::facts( 'de' );
		$run   = $this->estimate( $again() )['estimate'];
		$this->assertSame( 2, $facts['pages'] );
		$this->assertSame( (int) $run['items']['update'], $facts['pages'] );
		$this->assertSame( (int) $run['existing'], $facts['selection'] ?? null );

		// Whether one run takes the language counts what the run selects, so a language with fewer pages to translate again than versions is sent to Translations too.
		$edition = ( new EditionRegistry() )->get( 'de' );
		$offer   = array(
			'at'      => '2026-11-24T09:00:00Z',
			'by'      => null,
			'sources' => null,
			'causes'  => array( TranslateAgainOffers::CAUSE_NOTES ),
		);
		$large   = array(
			'pages'     => 250,
			'words'     => 50000,
			'credits'   => null,
			'selection' => 501,
		);
		$this->assertSame( 'GET /content?edition=de&status=any', TranslateAgainOffers::action( $edition, $large )['api'] );
		$this->assertStringContainsString( 'One run takes at most 500: choose them on Translations.', TranslateAgainOffers::sentence( $edition, $offer, $large ) );
		$this->assertSame( 'POST /jobs', TranslateAgainOffers::action( $edition, array( 'selection' => 500 ) + $large )['api'] );
	}

	public function test_not_now_removes_the_offer_on_the_overview_the_edit_page_the_api_and_wp_cli(): void {
		$this->translated_posts( 1 );
		$offer = function (): void {
			TranslateAgainOffers::record( 'de', $this->admin(), array( TranslateAgainOffers::CAUSE_NOTES ) );
		};

		// The Overview.
		$offer();
		$_POST    = array(
			'sitechorus_action'         => 'dismiss_offer',
			'edition'                   => 'de',
			'sitechorus_overview_nonce' => wp_create_nonce( 'sitechorus_overview' ),
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test builds the request.
		$this->assertStringContainsString( 'notice=offer_dismissed', (string) OverviewScreen::handle() );
		$this->assertSame( array(), TranslateAgainOffers::all() );
		$this->assertSame( array(), $this->offer_rows() );

		$lines = array_values( array_filter( ( new ActivityLog() )->page( Actor::system(), 20, 0, array( 'kind' => 'runs' ) )['entries'], static fn ( array $entry ): bool => TranslateAgainOffers::DISMISSED === $entry['action'] ) );
		$this->assertSame( 'Dismissed the offer to translate German again.', $lines[0]['message'] );

		// The language's page shows the offer in its card, with Not now.
		$offer();
		$_GET = array(
			'page'    => Screens::LANGUAGES,
			'view'    => 'edit',
			'edition' => 'de',
		);
		$html = self::output( static fn () => LanguagesScreen::render() );
		$card = (string) strstr( (string) strstr( $html, 'id="sitechorus-notes-title"' ), 'id="sitechorus-order-title"', true );
		$this->assertStringContainsString( 'The translation notes for German changed on', $card );
		$this->assertStringContainsString( '&quot;again&quot;:true', $card );
		$this->assertStringContainsString( 'value="dismiss_offer"', $card );

		$_POST    = array(
			'sitechorus_action'          => 'dismiss_offer',
			'edition'                    => 'de',
			'sitechorus_languages_nonce' => wp_create_nonce( 'sitechorus_languages' ),
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test builds the request.
		$this->assertStringContainsString( 'notice=offer_dismissed', (string) LanguagesScreen::handle() );
		$this->assertSame( array(), TranslateAgainOffers::all() );

		// The API, with a dry run, and someone who may not translate.
		$offer();
		$preview = $this->data( $this->api( 'POST', '/editions/de/dismiss-offer', array( 'dry_run' => 'true' ) ) );
		$this->assertSame( 'dismiss_offer', $preview['action'] );
		$this->assertTrue( $preview['dry_run'] );
		$this->assertTrue( $preview['changed'] );
		$this->assertSame( 'de', $preview['edition'] );
		$this->assertNotNull( TranslateAgainOffers::of( 'de' ), 'A dry run changes nothing.' );

		$reader = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->login_with_application_password( $reader );
		$this->assertSame( 403, $this->api( 'POST', '/editions/de/dismiss-offer' )->get_status() );
		$this->login_with_application_password( $this->admin() );

		$dismissed = $this->data( $this->api( 'POST', '/editions/de/dismiss-offer' ) );
		$this->assertTrue( $dismissed['changed'] );
		$again = $this->data( $this->api( 'POST', '/editions/de/dismiss-offer' ) );
		$this->assertFalse( $again['changed'] );
		$this->assertSame( array( 'Nothing to dismiss.' ), $again['summary'] );
		$this->assert_error( $this->api( 'POST', '/editions/xx/dismiss-offer' ), 404, 'sitechorus_edition_not_found' );

		// WP-CLI.
		$offer();
		ob_start();

		try {
			( new EditionsCommand() )->dismiss_offer( array( 'de' ), array() );
		} finally {
			$output = (string) ob_get_clean();
		}

		$this->assertTrue( json_decode( $output, true )['changed'] ?? false, $output );
		$this->assertSame( array(), TranslateAgainOffers::all() );
	}

	public function test_a_run_that_translates_the_language_again_and_deleting_the_language_settle_the_offer(): void {
		$posts = $this->translated_posts( 1 );
		$this->change( array( 'translation_notes' => array( 'de' => array( 'readers' => 'Austria' ) ) ) );
		$this->assertNotNull( TranslateAgainOffers::of( 'de' ) );

		// An estimate or a normal run leaves it.
		$this->unspar_estimate( $posts, array( 'de' ), array( 'again' => true ) );
		$this->assertNotNull( TranslateAgainOffers::of( 'de' ) );

		$this->start_unspar( $posts, array( 'de' ), array( 'again' => true ) );
		$this->assertNull( TranslateAgainOffers::of( 'de' ), 'Starting to translate German again settles it.' );

		TranslateAgainOffers::record( 'de', null, array( TranslateAgainOffers::CAUSE_NOTES ) );
		( new EditionService() )->delete( Actor::system(), 'de', 'en' );
		$this->assertSame( array(), TranslateAgainOffers::all() );
		$this->assertFalse( get_option( TranslateAgainOffers::OPTION ), 'The option goes with the last offer.' );
	}

	public function test_a_change_of_market_details_that_changes_the_lines_offers_to_translate_again_and_one_that_keeps_them_offers_nothing(): void {
		$posts  = $this->translated_posts( 1 );
		$market = function ( string $method, string $path, ?array $body = null, bool $dry_run = false ): void {
			$response = $this->api( $method, $path, $dry_run ? array( 'dry_run' => 'true' ) : array(), $body );
			$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		};

		// A dry run records nothing, although it would give German readers in Austria and metric units.
		$market( 'PUT', '/editions/de/market', array( 'country' => 'AT' ), true );
		$this->assertSame( array(), TranslateAgainOffers::all() );

		// Setting them (`set_market()`) offers German once, from the person who set them, with its Needs attention row.
		$market( 'PUT', '/editions/de/market', array( 'country' => 'AT' ) );
		$offers = TranslateAgainOffers::all();
		$this->assertSame( array( 'de' ), array_keys( $offers ) );
		$this->assertSame( get_current_user_id(), $offers['de']['by'] );
		$this->assertGreaterThan( 0, $offers['de']['by'] );
		$this->assertNull( $offers['de']['sources'], 'Every translation into German, whatever its original\'s language.' );
		$this->assertSame( array( 'de' ), array_column( $this->offer_rows(), 'edition' ) );
		$this->assertSame( array( TranslateAgainOffers::CAUSE_MARKET ), $offers['de']['causes'] );
		$this->assertStringStartsWith( 'The market details of German changed on ' . wp_date( 'j F', (int) strtotime( $offers['de']['at'] ) ) . '. 1 post was translated before that. Translate it again? About ', $this->offer_rows()[0]['sentence'], 'The sentence names the change that happened, not notes or a glossary nobody touched.' );
		$this->assertStringNotContainsString( 'notes', $this->offer_rows()[0]['sentence'] );
		$this->assertStringNotContainsString( 'source_edition', $this->offer_rows()[0]['action']['url'], 'The offer selects all originals.' );
		$this->assertSame( 1, TranslateAgainOffers::facts( 'de' )['pages'] );

		// Agents get the new lines in the segments document, as every source does.
		$lines = $this->data( $this->api( 'GET', '/editions/de' ) )['translator_lines'];
		$this->assertSame( array( 'The readers live in this country or region: Austria.', 'The readers use metric units.' ), array_slice( $lines, 0, 2 ) );
		$this->assertSame( $lines, $this->fetch_all( $posts[0], 'de' )['pages'][0]['notes']['lines'] );

		// The currency and the extra details are in no line: nothing is recorded.
		TranslateAgainOffers::forget( 'de' );
		$market(
			'PUT',
			'/editions/de/market',
			array(
				'country'  => 'AT',
				'currency' => 'EUR',
				'data'     => array( 'partner_tag' => 'at-21' ),
			)
		);
		$this->assertSame( array(), TranslateAgainOffers::all() );

		// Other units through `PATCH /editions/{id}` (`update()`) give other lines. An offer that named the languages of its originals is for every translation afterwards.
		TranslateAgainOffers::record( 'de', null, array( TranslateAgainOffers::CAUSE_NOTES ), array( 'en' ) );
		$this->assertSame( array( 'en' ), TranslateAgainOffers::all()['de']['sources'] );
		$this->assertStringContainsString( 'source_edition=en', $this->offer_rows()[0]['action']['url'] );
		$market(
			'PATCH',
			'/editions/de',
			array(
				'market' => array(
					'country' => 'AT',
					'units'   => 'imperial',
				),
			)
		);
		$this->assertSame( array( 'de' ), array_keys( TranslateAgainOffers::all() ) );
		$this->assertNull( TranslateAgainOffers::all()['de']['sources'] );
		$this->assertStringNotContainsString( 'source_edition', $this->offer_rows()[0]['action']['url'] );

		// Removing them (`remove_market()`): a dry run records nothing, the real call offers again.
		TranslateAgainOffers::forget( 'de' );
		$market( 'DELETE', '/editions/de/market', null, true );
		$this->assertSame( array(), TranslateAgainOffers::all() );
		$market( 'DELETE', '/editions/de/market' );
		$this->assertSame( array( 'de' ), array_keys( TranslateAgainOffers::all() ) );

		// With a place in the notes and measurements as written, the market reaches no line: neither setting nor removing it offers anything.
		$this->change(
			array(
				'translation_notes' => array(
					'de' => array(
						'readers'      => 'Austria',
						'measurements' => 'as_written',
					),
				),
			)
		);
		TranslateAgainOffers::forget( 'de' );
		$market(
			'PUT',
			'/editions/de/market',
			array(
				'country' => 'CH',
				'units'   => 'imperial',
			)
		);
		$market( 'DELETE', '/editions/de/market' );
		$this->assertSame( array(), TranslateAgainOffers::all() );
	}

	public function test_the_offer_names_what_changed_and_a_later_change_adds_its_own(): void {
		$this->translated_posts( 1 );
		$opening = static function (): string {
			$offer = (array) TranslateAgainOffers::of( 'de' );
			$date  = wp_date( 'j F', (int) strtotime( (string) $offer['at'] ) );

			return str_replace( $date, '<date>', strstr( TranslateAgainOffers::sentence( ( new EditionRegistry() )->get( 'de' ), $offer, TranslateAgainOffers::facts( 'de' ) ), ' 1 post was', true ) );
		};
		$market  = function ( string $country ): void {
			$response = $this->api( 'PUT', '/editions/de/market', array(), array( 'country' => $country ) );
			$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		};
		$entry   = static fn ( string $german ): array => array(
			'glossary' => array(
				array(
					'term'         => 'raised bed',
					'translations' => array( 'de' => $german ),
				),
			),
		);

		// The notes alone.
		$this->change( array( 'translation_notes' => array( 'de' => array( 'readers' => 'Austria' ) ) ) );
		$this->assertSame( array( TranslateAgainOffers::CAUSE_NOTES ), TranslateAgainOffers::of( 'de' )['causes'] ?? null );
		$this->assertSame( 'The translation notes for German changed on <date>.', $opening() );

		// The glossary alone.
		TranslateAgainOffers::forget( 'de' );
		$this->change( $entry( 'Hochbeet' ) );
		$this->assertSame( 'The glossary for German changed on <date>.', $opening() );

		// The notes, and later the market details, before the offer is taken: one sentence names both.
		TranslateAgainOffers::forget( 'de' );
		$this->change( array( 'translation_notes' => array( 'de' => array( 'instructions' => 'Use short sentences.' ) ) ) );
		$market( 'CH' );
		$this->assertSame( array( TranslateAgainOffers::CAUSE_NOTES, TranslateAgainOffers::CAUSE_MARKET ), TranslateAgainOffers::of( 'de' )['causes'] ?? null );
		$this->assertSame( 'The translation notes for German and its market details changed on <date>.', $opening() );
		$this->assertCount( 1, $this->offer_rows(), 'Still one offer.' );

		// The glossary joins them; the order stays the same, whichever came first.
		$this->change( $entry( 'Hochbeet aus Holz' ) );
		$this->assertSame( 'The translation notes, the glossary and the market details for German changed on <date>.', $opening() );

		// One save that changes the notes and the glossary names only what changed for each language.
		$this->add_edition( 'fr', 'French' );
		TranslateAgainOffers::forget( 'de' );
		$this->change(
			array(
				'translation_notes' => array(
					'de' => array( 'instructions' => 'Use short sentences.' ),
					'fr' => array( 'readers' => 'Canada' ),
				),
				'glossary'          => array(
					array(
						'term'         => 'raised bed',
						'translations' => array( 'de' => 'Hochbeet' ),
					),
				),
			)
		);
		$this->assertSame( array( TranslateAgainOffers::CAUSE_GLOSSARY ), TranslateAgainOffers::of( 'de' )['causes'] ?? null, 'German\'s notes stayed the same.' );

		// Both at once for German.
		TranslateAgainOffers::forget( 'de' );
		$this->change(
			array(
				'translation_notes' => array( 'de' => array( 'readers' => 'Switzerland' ) ),
				'glossary'          => array(
					array(
						'term'         => 'raised bed',
						'translations' => array( 'de' => 'Hochbeet' ),
					),
					array(
						'term'         => 'bulb',
						'translations' => array( 'de' => 'Zwiebel' ),
					),
				),
			)
		);
		$this->assertSame( 'The translation notes and the glossary for German changed on <date>.', $opening() );

		// An offer stored before causes were kept names all three, and a later change keeps it so.
		update_option(
			TranslateAgainOffers::OPTION,
			array(
				'de' => array(
					'at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
					'by' => null,
				),
			),
			false
		);
		$this->assertSame( array(), TranslateAgainOffers::of( 'de' )['causes'] ?? null );
		$this->assertSame( 'What SiteChorus tells German\'s translation sources changed on <date>: its translation notes, glossary or market details.', $opening() );
		$market( 'AT' );
		$this->assertSame( 'What SiteChorus tells German\'s translation sources changed on <date>: its translation notes, glossary or market details.', $opening(), 'Which change came first is not known.' );
	}

	public function test_market_details_of_the_main_language_offer_only_when_pages_were_translated_into_it_as_its_notes_do(): void {
		$market = function ( array $details ): array {
			$response = $this->api( 'PUT', '/editions/en/market', array(), $details );
			$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

			return $this->data( $response )['edition']['translator_lines'];
		};

		// Nothing was translated into English, the main language: its pages are the originals.
		$this->translated_posts( 1 );
		$this->assertSame( 'The readers live in this country or region: United States.', $market( array( 'country' => 'US' ) )[0], 'The lines of English changed.' );
		$this->assertSame( array(), TranslateAgainOffers::all() );

		// A German page translated into English, which could be translated again.
		$german = $this->format_post( 'blocks-post.html', 'Tomaten gießen' );
		( new EditionAssignments() )->assign( Actor::system(), ObjectRef::post( $german ), 'de' );
		$job = $this->work_unspar( $this->start_unspar( array( $german ), array( 'en' ) )['job'] );
		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( array_column( $job['items'], 'error' ) ) );
		$this->assertSame( 1, TranslateAgainOffers::facts( 'en' )['pages'] );

		$lines = $market(
			array(
				'country' => 'US',
				'units'   => 'imperial',
			)
		);
		$this->assertSame( 'The readers use imperial units.', $lines[1] );
		$this->assertSame( array( 'en' ), array_keys( TranslateAgainOffers::all() ), 'Translations into English get other instructions.' );
		$this->assertNull( TranslateAgainOffers::all()['en']['sources'] );
		$this->assertContains( 'en', array_column( $this->offer_rows(), 'edition' ) );
	}
}
