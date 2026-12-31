<?php
/**
 * Texts a source sent for a failed item and that were never applied: a
 * later run uses them without paying again while the source would get the
 * same instructions today, and its estimate says so. An item's own texts
 * are always applied.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Admin\Screens;
use SiteChorus\Admin\TranslatePage;
use SiteChorus\Admin\TranslationsScreen;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Jobs\JobItem;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\JobItemsTable;
use SiteChorus\Storage\JobsTable;
use SiteChorus\Strings\Catalogue;
use SiteChorus\Strings\CatalogueString;
use SiteChorus\Strings\FoundText;
use SiteChorus\Sync\InstructionsFingerprint;
use SiteChorus\Tests\Support\StringsFixtures;
use SiteChorus\Tests\Support\UnSparRunsTestCase;

final class ReusedTextsTest extends UnSparRunsTestCase {

	use StringsFixtures;

	/**
	 * The parts of `page()`: its title, its address and three paragraphs.
	 */
	private const PARTS = 5;

	/**
	 * Their words: 2, 1, 5, 5 and 4.
	 */
	private const WORDS = 17;

	/**
	 * New notes for German, and the notes a site starts with.
	 */
	private const AUSTRIAN = array( 'translation_notes' => array( 'de' => array( 'readers' => 'Austria' ) ) );
	private const AT_FIRST = array( 'translation_notes' => array( 'de' => array( 'readers' => null ) ) );

	public function tear_down(): void {
		$this->clean_up_strings();

		parent::tear_down();
	}

	/**
	 * A published page of a title and three paragraphs.
	 *
	 * @return int
	 */
	private function page(): int {
		return self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_title'   => 'Winter beds',
				'post_excerpt' => '',
				'post_status'  => 'publish',
				'post_content' => "<!-- wp:paragraph -->\n<p>Cover the beds with straw.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Water them once a month.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Uncover them in March.</p>\n<!-- /wp:paragraph -->",
			)
		);
	}

	/**
	 * Someone writes and links the German version of a page by hand.
	 *
	 * @param int $page Page.
	 * @return int The German page.
	 */
	private function written_by_hand( int $page ): int {
		$german = (int) EditionContext::creating_in(
			'de',
			fn (): int => self::factory()->post->create(
				array(
					'post_type'  => 'page',
					'post_title' => 'Winterbeete',
				)
			)
		);

		( new TranslationGroups() )->link( Actor::system(), 'post', array( array( 'id' => $page ), array( 'id' => $german ) ) );

		return $german;
	}

	/**
	 * One action that only sends the run's request. With time left it would
	 * read the texts too whenever a second passes while it sends.
	 *
	 * @param string $run Run ID.
	 */
	private function only_send( string $run ): void {
		$this->action( $run, 0.0 );
	}

	/**
	 * A run with UnSpar that fails after every text of its page arrived:
	 * someone made the German version while UnSpar translated, and has
	 * thrown it away again. Its texts arrived some days ago.
	 *
	 * @param int                 $page Page.
	 * @param int                 $days Days ago.
	 * @param array<string,mixed> $more More fields of the run, such as its quality.
	 * @return string Run ID.
	 */
	private function failed_run( int $page, int $days = 3, array $more = array() ): string {
		$run = $this->start_unspar( array( $page ), array( 'de' ), $more )['job'];
		$this->only_send( $run );

		$hand = $this->written_by_hand( $page );
		$job  = $this->work_unspar( $run );
		$this->assertSame( 'failed', $job['status'] );
		$this->assertSame( 'sitechorus_translation_changed', $job['items'][0]['error']['code'] );
		wp_delete_post( $hand, true );

		$this->change_texts( $run, static fn ( array $text ): array => array( 'received_at' => gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) + $text );

		return $run;
	}

	/**
	 * Change the stored texts of a run's items.
	 *
	 * @param string   $run    Run ID.
	 * @param callable $change Gets and returns a stored text.
	 */
	private function change_texts( string $run, callable $change ): void {
		$items = new JobItemsTable();

		foreach ( $items->for_job( $run ) as $item ) {
			$this->assertNotSame( array(), $item->received, 'The run received texts.' );
			$items->update( $item->id, array( 'received' => array_map( $change, $item->received ) ) );
		}
	}

	/**
	 * A stored text as it was before SiteChorus kept the instructions and
	 * the time with it.
	 *
	 * @param array{hash:string,text:string} $text Stored text.
	 * @return array{hash:string,text:string}
	 */
	private static function as_stored_before( array $text ): array {
		return array(
			'hash' => $text['hash'],
			'text' => $text['text'],
		);
	}

	/**
	 * The stored item of a run of one item.
	 *
	 * @param string $run Run ID.
	 * @return JobItem
	 */
	private function item_of( string $run ): JobItem {
		return ( new JobItemsTable() )->for_job( $run )[0];
	}

	/**
	 * Change settings as an agent does.
	 *
	 * @param array<string,mixed> $changes Settings.
	 */
	private function change_settings( array $changes ): void {
		$response = $this->api( 'PATCH', '/settings', array(), $changes );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
	}

	/**
	 * The parts a run sent, over all its requests from a position on.
	 *
	 * @param int $from First submission.
	 * @return list<string>
	 */
	private function keys_sent( int $from ): array {
		$keys = array();

		foreach ( array_slice( $this->submissions(), $from ) as $request ) {
			foreach ( $request['body']['batches'] as $batch ) {
				$keys = array_merge( $keys, array_column( $batch['segments'], 'key' ) );
			}
		}

		return $keys;
	}

	public function test_the_estimate_names_the_texts_of_a_failed_run_with_their_day_and_the_run_applies_them_for_nothing(): void {
		$page = $this->page();
		$this->failed_run( $page, 3 );
		$sent = count( $this->submissions() );

		$then     = time() - 3 * DAY_IN_SECONDS;
		$sentence = '5 parts use texts UnSpar sent on ' . gmdate( gmdate( 'Y' ) === gmdate( 'Y', $then ) ? 'j F' : 'j F Y', $then ) . ' for an earlier run. They cost nothing.';
		$reused   = array(
			'parts'    => self::PARTS,
			'words'    => self::WORDS,
			'since'    => gmdate( 'Y-m-d', $then ),
			'sentence' => $sentence,
		);

		$estimate = $this->unspar_estimate( array( $page ) );
		$this->assertSame( $reused, $estimate['reused'] );
		$this->assertSame( 0, $estimate['words'], 'The estimate\'s own words leave reused parts out.' );
		$this->assertStringEndsWith( ' ' . $sentence, $estimate['sentence'] );
		$this->assertSame( $reused, $this->data( $this->api( 'GET', '/jobs/' . $estimate['id'] ) )['estimate']['reused'], 'The stored estimate names them too.' );
		$this->assertSame( $reused, $this->data( $this->api( 'POST', '/jobs', array( 'dry_run' => true ), self::unspar_body( array( $page ) ) ) )['estimate']['reused'], 'And so does a dry run.' );

		// The original changed in one part: its old text is not used, and only that part is priced.
		$this->edit( $page, array( 'once a month' => 'twice a month' ) );
		$estimate = $this->unspar_estimate( array( $page ) );
		$this->assertSame( array( self::PARTS - 1, self::WORDS - 5 ), array( $estimate['reused']['parts'], $estimate['reused']['words'] ) );
		$this->assertSame( array( 1, 5 ), array( $estimate['segments'], $estimate['words'] ) );

		// The run sends what the estimate priced and applies the rest.
		$start = $this->data( $this->api( 'POST', '/jobs', array(), self::unspar_body( array( $page ) ) + array( 'confirm_estimate' => $estimate['id'] ) ) );
		$job   = $this->work_unspar( (string) $start['job']['id'] );

		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( $job['items'] ) );
		$this->assertSame( $estimate['reused'], $job['estimate']['reused'] );
		$this->assertSame( array( $this->key_of( $page, 'twice a month' ) ), $this->keys_sent( $sent ) );

		$german = (string) get_post_field( 'post_content', (int) $job['items'][0]['translation'] );
		$this->assertStringContainsString( '[German] Cover the beds with straw.', $german );
		$this->assertStringContainsString( '[German] Water them twice a month.', $german );
	}

	public function test_texts_of_an_economy_run_never_fill_a_standard_run(): void {
		$page = $this->page();
		$this->failed_run( $page );
		$sent     = count( $this->submissions() );
		$standard = array( 'source_options' => array( 'quality' => 'standard' ) );

		$estimate = $this->unspar_estimate( array( $page ), array( 'de' ), $standard );
		$this->assertSame( 'standard', $estimate['quality'] );
		$this->assertNull( $estimate['reused'], 'A Standard run is paid for its review pass.' );
		$this->assertSame( array( self::PARTS, self::WORDS ), array( $estimate['segments'], $estimate['words'] ) );

		$start = $this->data( $this->api( 'POST', '/jobs', array(), self::unspar_body( array( $page ), array( 'de' ), $standard ) + array( 'confirm_estimate' => $estimate['id'] ) ) );
		$job   = $this->work_unspar( (string) $start['job']['id'] );

		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( $job['items'] ) );
		$this->assertCount( self::PARTS, $this->keys_sent( $sent ), 'Every part went to UnSpar again.' );
		$this->assertSame( (int) $estimate['cost'], $job['spent'], 'And every part was charged.' );
		$this->assertGreaterThan( 0, $job['spent'] );
	}

	public function test_a_run_stored_without_its_options_takes_no_text_below_the_quality_it_asks_for(): void {
		$page = $this->page();
		$this->failed_run( $page );
		$this->assertSame( 200, $this->api( 'PATCH', '/sources/unspar', array(), array( 'quality' => 'standard' ) )->get_status(), 'The site translates at Standard from now on.' );

		$start = $this->start_unspar( array( $page ) );
		$this->assertSame( 'standard', $start['estimate']['quality'] );
		$this->assertNull( $start['estimate']['reused'] );

		// The run as one stored without the options it was estimated with: its requests go out at the source's quality.
		$jobs     = new JobsTable();
		$estimate = (array) $jobs->find( $start['job'] )?->estimate;
		unset( $estimate['remote']['options'] );
		$jobs->update( $start['job'], array( 'estimate' => $estimate ) );
		$this->assertSame( array(), $jobs->find( $start['job'] )?->run_options() );

		$sent = count( $this->submissions() );
		$job  = $this->work_unspar( $start['job'] );

		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( $job['items'] ) );
		$this->assertCount( self::PARTS, $this->keys_sent( $sent ), 'No Economy text filled the Standard run.' );
		$this->assertSame( 'standard', $this->submissions()[ $sent ]['body']['quality'] ?? null );
	}

	public function test_texts_of_a_standard_run_fill_an_economy_run(): void {
		$page = $this->page();
		$this->failed_run( $page, 3, array( 'source_options' => array( 'quality' => 'standard' ) ) );
		$sent = count( $this->submissions() );

		$estimate = $this->unspar_estimate( array( $page ) );
		$this->assertSame( 'economy', $estimate['quality'] );
		$this->assertSame( array( self::PARTS, self::WORDS ), array( $estimate['reused']['parts'], $estimate['reused']['words'] ), 'They are at least as good, and already paid for.' );
		$this->assertStringEndsWith( ' ' . $estimate['reused']['sentence'], $estimate['sentence'] );

		$start = $this->data( $this->api( 'POST', '/jobs', array(), self::unspar_body( array( $page ) ) + array( 'confirm_estimate' => $estimate['id'] ) ) );
		$job   = $this->work_unspar( (string) $start['job']['id'] );

		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( $job['items'] ) );
		$this->assertSame( array(), $this->keys_sent( $sent ) );
		$this->assertSame( 0, $job['spent'] );
	}

	public function test_texts_for_an_update_whose_version_went_to_the_trash_never_fill_the_new_version(): void {
		$page = $this->page();
		$old  = (int) $this->translate_over_api( $page )['translation']['id'];
		$this->edit( $page, array( 'once a month' => 'twice a month' ) );

		// While UnSpar translates the changed part, someone moves the German version to the trash.
		$run = $this->start_unspar( array( $page ) )['job'];
		$this->only_send( $run );
		wp_trash_post( $old );
		$text = (string) get_post_field( 'post_content', $old );
		$item = $this->work_unspar( $run )['items'][0];

		$this->assertSame( array( 'skipped', null ), array( $item['status'], $item['error'] ), (string) wp_json_encode( $item ) );
		$this->assertSame( 'The German version is in the trash. Restore it to update it, or translate the page to make a new one.', $item['note'] );
		$this->assertSame( $text, get_post_field( 'post_content', $old ), 'Nothing was written into the version in the trash.' );
		$this->assertSame( array(), $this->item_of( $run )->received, 'The update\'s texts are dropped.' );

		// Translating the page again makes a new version, translated whole: an update's text never fills a creation.
		$sent  = count( $this->submissions() );
		$start = $this->start_unspar( array( $page ) );
		$this->assertNull( $start['estimate']['reused'] );
		$this->assertSame( self::PARTS, $start['estimate']['segments'] );

		$job = $this->work_unspar( $start['job'] );
		$this->assertSame( array( 'done', 'create' ), array( $job['items'][0]['status'], $job['items'][0]['action'] ), (string) wp_json_encode( $job['items'] ) );
		$this->assertCount( self::PARTS, $this->keys_sent( $sent ), 'Every part went to UnSpar.' );
		$this->assertSame( (int) $start['estimate']['cost'], $job['spent'], 'And every part was charged.' );
		$this->assertNotSame( $old, $job['items'][0]['translation'] );
		$this->assertStringContainsString( '[German] Water them twice a month.', (string) get_post_field( 'post_content', (int) $job['items'][0]['translation'] ) );
	}

	public function test_texts_of_a_failed_update_fill_only_that_version(): void {
		$page = $this->page();
		$old  = (int) $this->translate_over_api( $page )['translation']['id'];
		$this->edit( $page, array( 'once a month' => 'twice a month' ) );

		// The update fails after its text arrived: while UnSpar translated, the person lost the right to change the German version.
		$this->unspar->model = static fn ( string $source, string $usual ): string => 'Update: ' . $usual;
		$run                 = $this->start_unspar( array( $page ) )['job'];
		$this->only_send( $run );
		$locked = static function ( array $caps, string $cap, int $user, array $args ) use ( $old ): array {
			$post = (int) ( $args[0] ?? 0 );

			return 'edit_post' === $cap && $old === $post ? array( 'do_not_allow' ) : $caps;
		};
		add_filter( 'map_meta_cap', $locked, 10, 4 );

		try {
			$item = $this->work_unspar( $run )['items'][0];
		} finally {
			remove_filter( 'map_meta_cap', $locked, 10 );
		}

		$this->assertSame( array( 'failed', 'update' ), array( $item['status'], $item['action'] ), (string) wp_json_encode( $item ) );
		$this->assertNotSame( array(), $this->item_of( $run )->received, 'The failed update kept its text.' );
		$this->unspar->model = null;

		// An update of the same version reuses the text.
		$this->assertSame( 1, $this->unspar_estimate( array( $page ) )['reused']['parts'] ?? null );

		// Once that version is in the trash, the new one is translated whole.
		wp_trash_post( $old );
		$sent  = count( $this->submissions() );
		$start = $this->start_unspar( array( $page ) );
		$this->assertNull( $start['estimate']['reused'], 'No text of the failed update fills the new version.' );
		$this->assertSame( self::PARTS, $start['estimate']['segments'] );

		$job = $this->work_unspar( $start['job'] );
		$this->assertSame( array( 'done', 'create' ), array( $job['items'][0]['status'], $job['items'][0]['action'] ), (string) wp_json_encode( $job['items'] ) );
		$this->assertCount( self::PARTS, $this->keys_sent( $sent ), 'Every part went to UnSpar.' );
		$content = (string) get_post_field( 'post_content', (int) $job['items'][0]['translation'] );
		$this->assertStringContainsString( '[German] Water them twice a month.', $content );
		$this->assertStringNotContainsString( 'Update: ', $content );
	}

	public function test_the_translate_page_without_javascript_names_the_reused_texts(): void {
		$page = $this->page();
		$this->failed_run( $page );
		$sentence = (string) $this->unspar_estimate( array( $page ) )['reused']['sentence'];
		$_GET     = array(
			'page'     => Screens::TRANSLATIONS,
			'view'     => 'translate',
			'objects'  => 'post:' . $page,
			'editions' => 'de',
			'source'   => 'unspar',
		);
		// As on every load of the page: forgets the form an earlier test sent.
		TranslatePage::handle();
		ob_start();

		try {
			TranslationsScreen::render();
		} finally {
			$html = (string) ob_get_clean();
			$_GET = array();
		}

		$this->assertMatchesRegularExpression( '#<p data-sitechorus-estimate>.*Economy quality \(one pass\)\. ' . preg_quote( $sentence, '#' ) . '</p>#u', $html );
	}

	public function test_after_a_change_of_the_notes_or_the_glossary_for_the_language_nothing_is_reused(): void {
		$page = $this->page();
		$this->add_edition( 'fr', 'French' );
		$this->failed_run( $page );

		$glossary = array(
			'glossary' => array(
				array(
					'term'         => 'bed',
					'translations' => array( 'de' => 'Beet' ),
				),
			),
		);

		foreach ( array( array( self::AUSTRIAN, self::AT_FIRST ), array( $glossary, array( 'glossary' => array() ) ) ) as list( $change, $back ) ) {
			$this->assertSame( self::PARTS, $this->unspar_estimate( array( $page ) )['reused']['parts'] );

			$this->change_settings( $change );
			$estimate = $this->unspar_estimate( array( $page ) );
			$this->assertNull( $estimate['reused'] );
			$this->assertSame( array( self::PARTS, self::WORDS ), array( $estimate['segments'], $estimate['words'] ) );
			$this->assertStringNotContainsString( 'earlier run', $estimate['sentence'] );

			// The old instructions again: the texts fit again.
			$this->change_settings( $back );
		}

		// Another language's notes and glossary entries change nothing for German.
		$this->change_settings(
			array(
				'translation_notes' => array( 'fr' => array( 'readers' => 'Canada' ) ),
				'glossary'          => array(
					array(
						'term'         => 'bed',
						'translations' => array( 'fr' => 'parterre' ),
					),
				),
			)
		);
		$this->assertSame( self::PARTS, $this->unspar_estimate( array( $page ) )['reused']['parts'] );

		// The run after a notes change sends every part, with the new notes.
		$this->change_settings( self::AUSTRIAN );
		$sent = count( $this->submissions() );
		$job  = $this->work_unspar( $this->start_unspar( array( $page ) )['job'] );

		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( $job['items'] ) );
		$this->assertCount( self::PARTS, $this->keys_sent( $sent ) );
		$this->assertStringContainsString( 'Austria', (string) wp_json_encode( $this->submissions()[ $sent ]['body']['batches'][0]['notes'] ) );
	}

	public function test_an_estimate_does_not_confirm_a_run_once_the_notes_changed_what_it_reuses(): void {
		$page = $this->page();
		$this->failed_run( $page );
		$estimate = $this->unspar_estimate( array( $page ) );
		$sent     = count( $this->submissions() );

		$this->change_settings( self::AUSTRIAN );
		$refused = $this->api( 'POST', '/jobs', array(), self::unspar_body( array( $page ) ) + array( 'confirm_estimate' => $estimate['id'] ) );

		$this->assertSame( 409, $refused->get_status(), 'The run would cost more than the estimate said.' );
		$this->assertCount( $sent, $this->submissions() );
	}

	public function test_texts_stored_without_their_instructions_are_not_reused(): void {
		$page = $this->page();
		$run  = $this->failed_run( $page );
		$this->change_texts( $run, array( self::class, 'as_stored_before' ) );

		$estimate = $this->unspar_estimate( array( $page ) );
		$this->assertNull( $estimate['reused'] );
		$this->assertSame( self::PARTS, $estimate['segments'] );
	}

	public function test_a_text_from_unspar_carries_the_instructions_of_its_request_when_the_notes_changed_before_it_arrived(): void {
		$page = $this->page();
		$old  = InstructionsFingerprint::for_object( 'post', $page, 'de' );
		$run  = $this->start_unspar( array( $page ) )['job'];
		$this->only_send( $run );

		// The request is out; the notes change, and the translation someone makes meanwhile fails the item.
		$this->change_settings( self::AUSTRIAN );
		$new = InstructionsFingerprint::for_object( 'post', $page, 'de' );
		$this->assertNotSame( $old, $new );

		$hand = $this->written_by_hand( $page );
		$this->assertSame( 'failed', $this->work_unspar( $run )['status'] );
		wp_delete_post( $hand, true );

		$item = $this->item_of( $run );
		$this->assertSame( array( $old ), array_values( array_unique( array_column( $item->received, 'fingerprint' ) ) ), 'The instructions the texts were made with.' );
		$this->assertSame( $old, $item->chunks[0]['fingerprint'] );
		$this->assertNull( $this->unspar_estimate( array( $page ) )['reused'], 'A text made with old notes is never taken for one made with the new ones.' );

		$this->change_settings( self::AT_FIRST );
		$this->assertSame( self::PARTS, $this->unspar_estimate( array( $page ) )['reused']['parts'] );
	}

	public function test_an_item_applies_its_own_texts_when_the_notes_changed_while_its_run_worked(): void {
		$page = $this->page();

		// UnSpar: the request is out when the notes change, and it was sent by a version that did not store its instructions.
		$run = $this->start_unspar( array( $page ) )['job'];
		$this->only_send( $run );
		$this->change_settings( self::AUSTRIAN );

		$item   = $this->item_of( $run );
		$chunks = $item->chunks;
		unset( $chunks[0]['fingerprint'] );
		( new JobItemsTable() )->update( $item->id, array( 'chunks' => $chunks ) );

		$job = $this->work_unspar( $run );
		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( $job['items'] ) );
		$this->assertSame( self::PARTS, $job['items'][0]['parts_updated'] );
		$this->assertCount( 1, $this->submissions() );
	}

	public function test_texts_that_arrived_before_an_update_of_sitechorus_are_applied_by_their_run(): void {
		$page = $this->page();
		$run  = $this->start_ai( array( $page ) );

		// The process dies when the translation is about to be saved; the next action runs a version that stores the instructions too.
		$crash = static function (): array {
			throw new \RuntimeException( 'The process died while saving.' );
		};
		add_filter( 'wp_insert_post_data', $crash, 1 );

		try {
			$this->action( $run );
			$this->fail( 'The save should have died.' );
		} catch ( \RuntimeException $error ) {
			$this->assertSame( 'The process died while saving.', $error->getMessage() );
		} finally {
			remove_filter( 'wp_insert_post_data', $crash, 1 );
		}

		$this->change_texts( $run, array( self::class, 'as_stored_before' ) );
		$this->change_settings( self::AUSTRIAN );

		$job = $this->work( $run );
		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( $job['items'] ) );
		$this->assertCount( 1, $this->ai->calls, 'Nothing was asked or paid twice.' );
	}

	public function test_a_retry_that_translates_again_reuses_its_runs_texts_until_the_notes_change(): void {
		$page = $this->page();
		$this->assertSame( 'done', $this->work_unspar( $this->start_unspar( array( $page ) )['job'] )['status'] );

		// New notes, so translating again pays; one part fails and the others stay with the run.
		$this->change_settings( self::AUSTRIAN );
		$failing = $this->key_of( $page, 'Uncover them' );
		$this->unspar->fail_segment( '#^' . preg_quote( $failing, '#' ) . '$#', 'provider_unavailable', 1 );
		$again = $this->work_unspar( $this->start_unspar( array( $page ), array( 'de' ), array( 'again' => true ) )['job'] );
		$this->assertSame( 'failed', $again['items'][0]['status'], (string) wp_json_encode( $again['items'] ) );

		$retry    = array( 'selection' => array( 'job_items_failed_of' => (string) $again['id'] ) );
		$estimate = $this->data( $this->api( 'POST', '/jobs/estimate', array(), $retry ) );
		$this->assertSame( 1, $estimate['segments'], 'Only the part that failed.' );
		$this->assertSame( gmdate( 'Y-m-d' ), $estimate['reused']['since'] );
		$kept = $estimate['reused']['parts'];
		$this->assertGreaterThan( 1, $kept );

		// Another run that translates again takes none of them.
		$other = $this->unspar_estimate( array( $page ), array( 'de' ), array( 'again' => true ) );
		$this->assertNull( $other['reused'] );
		$this->assertSame( $kept + 1, $other['segments'] );

		// Nor does the retry once the notes changed again.
		$this->change_settings( array( 'translation_notes' => array( 'de' => array( 'readers' => 'Switzerland' ) ) ) );
		$estimate = $this->data( $this->api( 'POST', '/jobs/estimate', array(), $retry ) );
		$this->assertNull( $estimate['reused'] );
		$this->assertSame( $kept + 1, $estimate['segments'] );
	}

	public function test_texts_from_several_runs_are_named_since_the_oldest_day(): void {
		$first  = $this->page();
		$second = $this->page();
		$this->failed_run( $first, 9 );
		$this->failed_run( $second, 2 );

		$estimate = $this->unspar_estimate( array( $first, $second ) );
		$then     = time() - 9 * DAY_IN_SECONDS;

		$this->assertSame( 2 * self::PARTS, $estimate['reused']['parts'] );
		$this->assertSame( gmdate( 'Y-m-d', $then ), $estimate['reused']['since'] );
		$this->assertSame(
			'10 parts use texts UnSpar sent for earlier runs since ' . gmdate( gmdate( 'Y' ) === gmdate( 'Y', $then ) ? 'j F' : 'j F Y', $then ) . '. They cost nothing.',
			$estimate['reused']['sentence']
		);
	}

	public function test_every_kind_of_batch_carries_the_instructions_the_settings_give_its_source_today(): void {
		$this->add_edition( 'fr', 'French' );
		$this->change_settings(
			array(
				'translation_notes' => array(
					'de' => array(
						'form_of_address' => 'formal',
						'readers'         => 'Austria',
						'instructions'    => "Keep product names in English.\nWrite plain sentences.",
					),
					'fr' => array( 'readers' => 'Canada' ),
				),
				'glossary'          => array(
					array(
						'term'         => 'raised bed',
						'translations' => array(
							'de' => 'Hochbeet',
							'fr' => 'potager surélevé',
						),
						'note'         => 'Never "high bed".',
					),
					array( 'term' => 'SiteChorus' ),
				),
			)
		);

		$image = self::factory()->attachment->create_object(
			'straw.jpg',
			0,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_type'      => 'attachment',
				'post_title'     => 'A bed under straw',
			)
		);
		$page  = $this->page();
		set_post_thumbnail( $page, $image );
		$term   = self::factory()->category->create( array( 'name' => 'Beds' ) );
		$text   = array_values( ( new Catalogue() )->record( array( new FoundText( 'birkenhof', 'Read more' ) ), CatalogueString::FROM_THEME, 'birkenhof', gmdate( 'Y-m-d H:i:s' ) ) )[0];
		$german = (int) EditionContext::creating_in(
			'de',
			fn (): int => self::factory()->post->create(
				array(
					'post_title'  => 'Wintergemüse',
					'post_status' => 'publish',
				)
			)
		);

		$selections = array(
			array( array( 'ids' => array( $page ) ), 'de' ),
			array(
				array(
					'objects' => array(
						array(
							'kind' => 'term',
							'id'   => $term,
						),
					),
				),
				'de',
			),
			array( array( 'strings' => array( 'ids' => array( $text ) ) ), 'de' ),
			// A German original into French: the glossary entries of that pair.
			array( array( 'ids' => array( $german ) ), 'fr' ),
		);
		$kinds = array();

		foreach ( $selections as list( $selection, $edition ) ) {
			$run = (string) $this->start_confirmed(
				array(
					'selection' => $selection,
					'editions'  => array( $edition ),
					'source'    => 'wordpress-ai',
				)
			)['job']['id'];
			$this->assertSame( 'done', $this->work( $run )['status'] );

			foreach ( ( new JobItemsTable() )->for_job( $run ) as $item ) {
				$kinds[] = $item->object_kind;
				$this->assertSame(
					InstructionsFingerprint::for_object( $item->object_kind, $item->source_post, $edition ),
					$item->chunks[0]['fingerprint'],
					$item->object_kind . ' into ' . $edition
				);
			}
		}

		sort( $kinds );
		$this->assertSame( array( 'media', 'post', 'post', 'string', 'term' ), $kinds );
		$this->assertNotSame( InstructionsFingerprint::for_object( 'post', $page, 'fr' ), InstructionsFingerprint::for_object( 'post', $german, 'fr' ), 'Another pair has other entries.' );
	}
}
