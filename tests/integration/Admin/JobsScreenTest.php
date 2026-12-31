<?php
/**
 * The Jobs list and the Job screen: states, a paused run (also on the
 * Overview), stop, failed items and their retry, and titles only for what
 * the person may read.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Admin;

use SiteChorus\Admin\JobsScreen;
use SiteChorus\Admin\Labels;
use SiteChorus\Admin\OverviewScreen;
use SiteChorus\Admin\Screens;
use SiteChorus\Security\Capabilities;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Tests\Support\JobsTestCase;

final class JobsScreenTest extends JobsTestCase {

	/**
	 * The person at the screen.
	 *
	 * @var int
	 */
	private int $person;

	public function set_up(): void {
		parent::set_up();

		$this->person = self::factory()->user->create(
			array(
				'role'         => 'administrator',
				'display_name' => 'Lena Hartmann',
			)
		);
		$_GET         = array();
		$_POST        = array();
		$_REQUEST     = array();
		JobsScreen::handle();
	}

	public function tear_down(): void {
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();

		parent::tear_down();
	}

	private function render( array $query = array() ): string {
		wp_set_current_user( $this->person );
		$_GET = $query + array( 'page' => Screens::JOBS );
		ob_start();

		try {
			JobsScreen::render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	private function text( string $html ): string {
		return (string) preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( str_replace( '><', '> <', $html ) ), ENT_QUOTES ) );
	}

	/**
	 * Posts in English.
	 *
	 * @param int $count How many.
	 * @return list<int>
	 */
	private function posts( int $count ): array {
		$ids = array();

		for ( $index = 1; $index <= $count; $index++ ) {
			$ids[] = self::factory()->post->create(
				array(
					'post_title'   => 'Garden note ' . $index,
					'post_status'  => 'publish',
					'post_content' => '<!-- wp:paragraph --><p>Water the beds, note ' . $index . '.</p><!-- /wp:paragraph -->',
				)
			);
		}

		return $ids;
	}

	public function test_the_cost_column_names_what_a_source_charged_in_its_own_unit(): void {
		$run = static fn ( string $unit, int $spent ): array => array(
			'paid'  => true,
			'unit'  => $unit,
			'cost'  => null,
			'spent' => $spent,
		);

		$this->assertSame( 'None', Labels::run_cost( array( 'paid' => false ) ) );
		$this->assertSame( 'Your key', Labels::run_cost( $run( 'words', 9800 ) ), 'WordPress AI counts words and reports no price.' );
		$this->assertSame( '4 credits', Labels::run_cost( $run( 'credits', 4 ) ), 'UnSpar charges credits.' );
		$this->assertSame( '1 credit', Labels::run_cost( $run( 'credits', 1 ) ) );
		$this->assertSame( '0 credits', Labels::run_cost( $run( 'credits', 0 ) ), 'A run covered by free words.' );

		// A finished run that reserved credits and was charged none.
		$waived = $run( 'credits', 0 ) + array(
			'status'   => 'done',
			'reserved' => 3,
		);
		$this->assertSame( 'Not charged', Labels::run_cost( $waived ) );
		$this->assertSame( 'Not charged', Labels::run_cost( array( 'status' => 'cancelled' ) + $waived ) );
		$this->assertSame( '0 credits', Labels::run_cost( array( 'reserved' => 0 ) + $waived ), 'The free start reserves nothing.' );
		$this->assertSame(
			'3 credits',
			Labels::run_cost(
				array(
					'status' => 'running',
					'spent'  => 3,
				) + $waived
			),
			'Until it settles.'
		);
		$this->assertSame( 'Your key', Labels::run_cost( array( 'unit' => 'words' ) + $waived ), 'WordPress AI counts words.' );
	}

	public function test_without_runs_the_list_says_where_to_start_one(): void {
		$text = $this->text( $this->render() );

		$this->assertStringContainsString( 'Translation runs, newest first.', $text );
		$this->assertStringContainsString( 'No runs yet. Start one from Translations or from a page\'s editor.', $text );
	}

	public function test_a_running_run_shows_its_progress_cost_and_stop(): void {
		$job  = $this->start_ai( $this->posts( 2 ) );
		$html = $this->render();
		$text = $this->text( $html );

		$this->assertStringContainsString( 'Running 1 Done 0 Stopped 0 Failed 0 All 1', $text );
		$this->assertStringContainsString( '2 posts into German with WordPress AI', $text );
		$this->assertStringContainsString( '0 of 2', $text );
		$this->assertStringContainsString( 'Your key', $text, 'WordPress AI reports no price.' );
		$this->assertStringContainsString( 'with an application password', $text, 'The run was started over the API with an application password.' );
		$this->assertMatchesRegularExpression( '/href="[^"]*page=sitechorus-jobs&#038;job=' . $job . '&#038;view=stop" data-sitechorus-dialog aria-haspopup="dialog">Stop/', $html );
		$this->assertStringContainsString( 'data-sitechorus-refresh="jobs"', $html );

		$screen = $this->render( array( 'job' => $job ) );
		$intro  = $this->text( $screen );
		$this->assertMatchesRegularExpression( '/Started [^.]* ago by [^.]*\. WordPress AI\./', $intro );
		$this->assertSame( 1, substr_count( $intro, '0 of 2 done.' ), 'The progress sentence shows once, under the bar.' );
		$this->assertStringContainsString( 'data-sitechorus-job="' . $job . '" data-sitechorus-job-status="queued"', $screen, 'The admin script follows the run.' );
		$this->assertMatchesRegularExpression( '/data-sitechorus-no-js>.*?Refresh/s', $screen );
		$this->assertMatchesRegularExpression( '/class="button sc-head-action" href="[^"]*view=stop"[^>]*>Stop</', $screen, 'Stop is a secondary button, as in the list.' );
		$this->assertStringContainsString( 'Garden note 1', $intro );
		$this->assertStringContainsString( 'Waiting', $intro );
	}

	public function test_a_paused_run_stays_running_and_says_why_it_waits_and_when_it_tries_again(): void {
		$job             = $this->start_ai( $this->posts( 2 ) );
		$this->ai->queue = array_fill( 0, 5, 'unavailable' );
		$run             = $this->work( $job, null, 6 );
		$sentence        = (string) $run['paused']['sentence'];
		$this->assertStringStartsWith( 'Paused: WordPress AI cannot translate right now. SiteChorus tries again at ', $sentence );

		// The list: the chip stays Running, and the progress cell says the rest.
		$html = $this->render();
		$text = $this->text( $html );
		$this->assertStringContainsString( 'Running 1 Done 0 Stopped 0 Failed 0 All 1', $text );
		$this->assertStringContainsString( '<p class="sc-paused">' . esc_html( $sentence ) . '</p>', $html );
		$this->assertStringContainsString( '0 of 2', $text );
		$this->assertMatchesRegularExpression( '/view=stop" data-sitechorus-dialog aria-haspopup="dialog">Stop/', $html, 'A paused run can be stopped.' );

		// The run's own screen: the intro says it, and the script follows the next try.
		$html = $this->render( array( 'job' => $job ) );
		$this->assertMatchesRegularExpression( '/Started [^.]* ago by [^.]*\. WordPress AI\. ' . preg_quote( $sentence, '/' ) . '/', $this->text( $html ) );
		$this->assertStringContainsString( 'data-sitechorus-job-status="running"', $html );
		$this->assertStringContainsString( 'data-sitechorus-job-paused="' . $run['paused']['next_try_at'] . '"', $html );

		// Once WordPress AI answers again, nothing of the pause is left.
		$this->pass_time( $job );
		$this->assertSame( 'done', $this->work( $job )['status'] );

		foreach ( array( array(), array( 'job' => $job ) ) as $query ) {
			$html = $this->render( $query );
			$this->assertStringNotContainsString( 'Paused', $this->text( $html ) );
			$this->assertStringNotContainsString( 'sc-paused', $html );
		}

		$this->assertStringContainsString( 'data-sitechorus-job-paused=""', $html );
	}

	public function test_the_overview_names_a_paused_run_under_needs_attention_and_in_its_running_card(): void {
		$settings = new SettingsStore();
		$settings->save(
			$settings->get()->with_setup(
				array(
					'translate_by_hand' => true,
					'switcher_placed'   => true,
				)
			)
		);
		$job             = $this->start_ai( $this->posts( 1 ) );
		$this->ai->queue = array_fill( 0, 3, 'unavailable' );
		$run             = $this->work( $job, null, 3 );

		$overview = function (): string {
			wp_set_current_user( $this->person );
			$_GET = array( 'page' => Screens::OVERVIEW );
			ob_start();

			try {
				OverviewScreen::render();
			} finally {
				$html = (string) ob_get_clean();
			}

			return $html;
		};

		$html = $overview();
		$text = $this->text( $html );
		$this->assertStringContainsString( 'A run into German is paused: WordPress AI cannot translate right now. It goes on by itself when WordPress AI works again. Paused Open the run', $text );
		$this->assertStringContainsString( 'page=sitechorus-jobs&#038;job=' . $job, $html );
		$this->assertStringContainsString( $run['title'] . '. 0 done. ' . $run['paused']['sentence'], $text );
		$this->assertStringNotContainsString( 'Translating ' . $run['title'], $text );

		$this->pass_time( $job );
		$this->action( $job );
		$text = $this->text( $overview() );
		$this->assertStringNotContainsString( 'is paused', $text );
		$this->assertStringNotContainsString( 'Paused:', $text );
	}

	public function test_stop_asks_first_and_then_stops_the_run(): void {
		$job = $this->start_ai( $this->posts( 2 ) );

		$confirm = $this->text(
			$this->render(
				array(
					'job'  => $job,
					'view' => 'stop',
				)
			)
		);
		$this->assertStringContainsString( 'Stop this run?', $confirm );
		$this->assertStringContainsString( 'Items already translated stay. Parts not started are not charged.', $confirm );
		$this->assertSame( 'queued', $this->job( $job )['status'], 'Opening the confirmation changes nothing.' );

		wp_set_current_user( $this->person );
		$_POST    = array(
			'job'                   => $job,
			JobsScreen::NONCE_FIELD => wp_create_nonce( JobsScreen::NONCE_ACTION ),
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test builds the request.

		$this->assertStringContainsString( 'notice=stopped', (string) JobsScreen::handle() );
		$this->assertSame( 'cancelled', $this->job( $job )['status'] );

		$html = $this->text(
			$this->render(
				array(
					'job'    => $job,
					'notice' => 'stopped',
				)
			)
		);
		$this->assertStringContainsString( 'Stopped the run. Items already translated stay.', $html );
		$this->assertStringContainsString( 'Stopped', $html );

		// Stopping an ended run is refused with the service's sentence.
		$this->assertNull( JobsScreen::handle() );
		$this->assertStringContainsString( 'This run already ended', $this->text( $this->render( array( 'job' => $job ) ) ) );
	}

	public function test_failed_items_show_their_sentence_and_next_step_and_retry_exactly_them(): void {
		$posts           = $this->posts( 3 );
		$this->ai->queue = array( 'http_error' );
		$job             = $this->start_ai( $posts );
		$run             = $this->work( $job );

		$this->assertSame( 'done', $run['status'] );

		$html = $this->render( array( 'job' => $job ) );
		$text = $this->text( $html );

		$this->assertMatchesRegularExpression( '/Done in .*\. 2 items translated, 1 failed\. Estimated [0-9,]+ words, sent [0-9,]+ words?\. WordPress AI does not report a price\./', $text );
		// A run with a failed item never reads as done: its chip says what failed, in the problem colour.
		$this->assertMatchesRegularExpression( '/<div class="sc-head"><h1>[^<]+<\/h1><span class="sc-chip sc-chip--bad">1 failed<\/span><\/div>/', $html );
		$list = $this->render();
		$this->assertMatchesRegularExpression( '/<tr class="sc-attention">.*?<span class="sc-chip sc-chip--bad">1 failed<\/span>/s', $list );
		// Its bar shows the share that worked and the share that failed, in two tones.
		$this->assertStringContainsString( '<i style="width:67%"></i><i class="sc-progress-failed" style="width:33%"></i></div><p>2 of 3 done, 1 failed.</p>', $list );
		$this->assertStringNotContainsString( 'released', $text, 'Words reserve nothing at the provider, so nothing comes back.' );
		$this->assertStringContainsString( 'Failed items', $text );
		$this->assertStringContainsString( '1 item failed.', $text );

		$failed = array_values( array_filter( $run['items'], static fn ( array $item ): bool => 'failed' === $item['status'] ) )[0];
		$this->assertStringContainsString( (string) $failed['error']['message'], $text, 'The stored plain sentence.' );
		$this->assertStringContainsString( (string) $failed['error']['next_step']['text'], $text, 'Its next step from the catalogue.' );

		// "Retry 1 failed item" opens the Translate dialog with exactly the failed items of this run.
		$this->assertMatchesRegularExpression( '/class="button button-primary" href="[^"]*view=translate&amp;failed_of=' . $job . '&amp;source=wordpress-ai&amp;from=jobs" data-sitechorus-translate="\{&quot;selection&quot;:\{&quot;job_items_failed_of&quot;:&quot;' . $job . '&quot;\},&quot;editions&quot;:\[&quot;de&quot;\],&quot;from&quot;:&quot;jobs&quot;,&quot;source&quot;:&quot;wordpress-ai&quot;\}"[^>]*>Retry 1 failed item</', self::ampersands( $html ), 'The retry names the run\'s languages and preselects its source.' );
		$this->assertSame( 1, substr_count( $html, 'button-primary' ) );
		$this->assertStringContainsString( 'Open side by side', $text );
		$this->assertMatchesRegularExpression( '/data-sitechorus-translate="[^"]*&quot;objects&quot;:\[\{&quot;kind&quot;:&quot;post&quot;,&quot;id&quot;:' . $failed['object']['id'] . '\}\][^"]*"[^>]*>Retry</', $html, 'Each failed item has its own Retry.' );

		// The retry is a new run of exactly that item; the old run stays as it was.
		$retry = $this->start_confirmed(
			array(
				'selection' => array( 'job_items_failed_of' => $job ),
				'source'    => 'wordpress-ai',
			)
		);
		$this->assertSame( 1, $retry['job']['progress']['total'] );
		$this->assertNotSame( $job, $retry['job']['id'] );
		$this->assertSame( 'done', $this->work( (string) $retry['job']['id'] )['status'] );
		$this->assertSame( 1, $this->job( $job )['counts']['failed'] );
	}

	public function test_the_summary_gives_each_number_its_own_plural(): void {
		$run = array(
			'counts'      => array(
				'done'   => 1,
				'failed' => 2,
			),
			'source'      => 'wordpress-ai',
			'estimate'    => array(),
			'by'          => array(
				'user'    => $this->person,
				'channel' => 'admin',
			),
			'status'      => 'done',
			'created_at'  => '2026-12-21 10:00:00',
			'started_at'  => '2026-12-21 10:00:00',
			'finished_at' => '2026-12-21 10:00:07',
			'paid'        => false,
		);

		$this->assertSame( 'Done in 7 seconds. 1 item translated, 2 failed.', JobsScreen::intro( $run ) );

		$run['counts'] = array(
			'done'   => 2,
			'failed' => 1,
		);
		$this->assertSame( 'Done in 7 seconds. 2 items translated, 1 failed.', JobsScreen::intro( $run ) );
	}

	public function test_an_automatic_run_names_who_turned_it_on_and_a_run_from_the_admin_says_so_in_words(): void {
		$name = get_userdata( $this->person )->display_name;
		$run  = array(
			'counts'      => array( 'done' => 1 ),
			'source'      => 'wordpress-ai',
			'estimate'    => array(),
			'by'          => array(
				'user'    => $this->person,
				'channel' => 'automatic',
			),
			'status'      => 'done',
			'created_at'  => '2026-12-21 10:00:00',
			'started_at'  => '2026-12-21 10:00:00',
			'finished_at' => '2026-12-21 10:00:07',
			'paid'        => false,
		);

		$this->assertSame( 'Started automatically (turned on by ' . $name . '). Done in 7 seconds. 1 item translated.', JobsScreen::intro( $run ) );
		$this->assertMatchesRegularExpression( '/^Started automatically .+ ago \(turned on by ' . preg_quote( $name, '/' ) . '\)\. WordPress AI\.$/', JobsScreen::intro( array( 'status' => 'running' ) + $run ) );
		$this->assertSame( 'Automatically (turned on by ' . $name . ')', Labels::run_starter( $run['by'] ) );
		$this->assertSame( $name . ', in the admin', Labels::run_starter( array( 'channel' => 'admin' ) + $run['by'] ) );
		$this->assertSame( 'the admin', Labels::channel( 'admin' ), 'The Activity details say "Through the admin".' );

		// A running run whose starter no longer exists says only where it came from.
		$gone = array(
			'status' => 'running',
			'by'     => array(
				'user'    => 999999,
				'channel' => 'admin',
			),
		) + $run;
		$this->assertMatchesRegularExpression( '/^Started .+ ago, in the admin\. WordPress AI\.$/', JobsScreen::intro( $gone ) );
		$this->assertMatchesRegularExpression( '/^Started .+ ago by ' . preg_quote( $name, '/' ) . ', in the admin\. WordPress AI\.$/', JobsScreen::intro( array( 'by' => array( 'user' => $this->person ) + $gone['by'] ) + $gone ) );
	}

	public function test_the_money_line_says_released_credits_in_plain_words_and_only_when_some_came_back(): void {
		$run = array(
			'source'   => 'unspar',
			'paid'     => true,
			'unit'     => 'credits',
			'estimate' => array( 'cost' => 24 ),
			'reserved' => 24,
			'spent'    => 22,
			'released' => 2,
		);

		$this->assertSame( 'Estimated 24 credits, charged 22. 2 credits were not needed and are back on your account.', JobsScreen::money_line( $run, 'UnSpar' ) );
		$this->assertSame(
			'Estimated 2 credits, charged 1. 1 credit was not needed and is back on your account.',
			JobsScreen::money_line(
				array(
					'estimate' => array( 'cost' => 2 ),
					'spent'    => 1,
					'released' => 1,
				) + $run,
				'UnSpar'
			)
		);
		$this->assertSame(
			'Estimated 24 credits, charged 24.',
			JobsScreen::money_line(
				array(
					'spent'    => 24,
					'released' => 0,
				) + $run,
				'UnSpar'
			)
		);

		// Words and characters reserve nothing at the provider: the two numbers show the difference.
		$this->assertSame(
			'Estimated 9,800 words, sent 9,500 words. WordPress AI does not report a price.',
			JobsScreen::money_line(
				array(
					'source'   => 'wordpress-ai',
					'unit'     => 'words',
					'estimate' => array( 'cost' => 9800 ),
					'spent'    => 9500,
					'released' => 300,
				) + $run,
				'WordPress AI'
			)
		);
		$this->assertSame(
			'Estimated 12,000 characters, sent 11,400 characters.',
			JobsScreen::money_line(
				array(
					'source'   => 'deepl',
					'unit'     => 'characters',
					'estimate' => array( 'cost' => 12000 ),
					'spent'    => 11400,
					'released' => 600,
				) + $run,
				'DeepL'
			)
		);
	}

	public function test_items_the_person_may_not_read_show_no_title(): void {
		$private = self::factory()->post->create(
			array(
				'post_title'   => 'Secret plans',
				'post_status'  => 'private',
				'post_author'  => $this->person,
				'post_content' => '<!-- wp:paragraph --><p>Hidden.</p><!-- /wp:paragraph -->',
			)
		);
		$job     = $this->start_ai( array( $private ) );

		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		get_userdata( $author )->add_cap( Capabilities::TRANSLATE );
		$this->person = $author;

		$html = $this->render( array( 'job' => $job ) );
		$text = $this->text( $html );
		$this->assertStringNotContainsString( 'Secret plans', $text );
		$this->assertStringContainsString( 'An item you may not see', $text );
		$this->assertStringNotContainsString( 'Item ' . $private, $text );
		$this->assertStringNotContainsString( 'post%3A' . $private, $html, 'Nothing to retry or to open either.' );
		$this->assertStringContainsString( '1 post into German with WordPress AI', $text, 'The run of one post the person may not read is titled by its count.' );
		$this->assertStringNotContainsString( 'Secret plans', $this->text( $this->render() ), 'Nor does the list name it.' );
	}

	public function test_a_refused_item_links_to_the_source_settings_and_never_says_later(): void {
		$posts           = $this->posts( 2 );
		$this->ai->queue = array( 'http_error' );
		$job             = $this->start_ai( $posts );
		$run             = $this->work( $job );
		$failed          = array_values( array_filter( $run['items'], static fn ( array $item ): bool => 'failed' === $item['status'] ) )[0];

		$this->assertSame( 'sitechorus_source_failed', $failed['error']['code'] );
		$this->assertSame( 'refused', $failed['error']['details']['reason'], 'A refusal says so in details.reason.' );
		$this->assertSame( 'Check the settings of WordPress AI before you retry.', $failed['error']['next_step']['text'] );
		$this->assertSame( 'Open WordPress AI settings', $failed['error']['next_step']['link']['label'] );
		$this->assertStringContainsString( 'page=sitechorus-settings&tab=sources', $failed['error']['next_step']['link']['url'] );

		$html = $this->render( array( 'job' => $job ) );
		$text = $this->text( $html );

		$this->assertStringContainsString( 'WordPress AI\'s provider refused the request, so nothing was translated. Check the settings of WordPress AI before you retry. Open WordPress AI settings', $text );
		$this->assertMatchesRegularExpression( '/<a href="[^"]*page=sitechorus-settings&#038;tab=sources">Open WordPress AI settings<\/a>/', $html );
		$this->assertMatchesRegularExpression( '/>Retry</', $html );
		$this->assertStringNotContainsString( 'later', $text, 'Never "Retry later" next to a Retry button.' );
		$this->assertStringNotContainsString( 'Bad request', $text, 'Never the provider\'s own text.' );
	}

	public function test_an_item_without_an_answer_offers_retry_without_saying_it_twice(): void {
		// Two calls for one long post: the first one is answered, so the service being down for the second one fails the item.
		$this->ai->queue = array( 'text', 'unavailable', 'unavailable', 'unavailable' );
		$job             = $this->start_ai( array( $this->long_post( 60 ) ) );
		$run             = $this->work( $job );
		$failed          = $run['items'][0];

		$this->assertSame( 'failed', $failed['status'] );
		$this->assertSame( 'sitechorus_source_failed', $failed['error']['code'], 'One code for API clients.' );
		$this->assertSame( 'no_answer', $failed['error']['details']['reason'] );
		$this->assertSame( 'Retry the failed items.', $failed['error']['next_step']['text'] );
		$this->assertArrayNotHasKey( 'link', $failed['error']['next_step'] );

		$html = $this->render( array( 'job' => $job ) );
		$text = $this->text( $html );

		$this->assertStringContainsString( 'WordPress AI\'s provider did not answer.', $text );
		$this->assertStringNotContainsString( 'Retry the failed items', $text, 'Next to the Retry button the step is left out.' );
		$this->assertStringNotContainsString( 'later', $text );
		$this->assertMatchesRegularExpression( '/>Retry 1 failed item</', $html );
		$this->assertMatchesRegularExpression( '/>Retry</', $html );
	}
}
