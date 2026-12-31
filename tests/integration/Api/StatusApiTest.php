<?php
/**
 * `GET /status`, the setup answers of `PATCH /settings` and the go-live
 * facts of `POST /editions/{id}/launch?dry_run=true`.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use SiteChorus\Cli\StatusCommand;
use SiteChorus\Content\Backfill;
use SiteChorus\Content\SiteStatus;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Import\Polylang\PolylangDetector;
use SiteChorus\Import\Polylang\PolylangRecord;
use SiteChorus\Jobs\DismissedRuns;
use SiteChorus\Jobs\RunProblems;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Storage\JobItemsTable;
use SiteChorus\Storage\JobsTable;
use SiteChorus\Storage\RecordsTable;
use SiteChorus\Switcher\Placements;
use SiteChorus\Sync\Sync;
use SiteChorus\Tests\Support\ApiTestCase;
use SiteChorus\Tests\Support\HttpRecorder;

final class StatusApiTest extends ApiTestCase {

	private int $admin;

	public function set_up(): void {
		parent::set_up();

		$this->admin = $this->admin();
		wp_set_current_user( $this->admin );
		$this->set_permalink_structure( '/%postname%/' );
		Placements::forget();
		HttpRecorder::reset();
	}

	public function tear_down(): void {
		Placements::forget();
		switch_theme( WP_DEFAULT_THEME );
		update_option( 'active_plugins', array() );
		PolylangDetector::forget();
		PolylangDetector::decide_waiting();

		parent::tear_down();
	}

	/**
	 * Polylang active with a language of its own, as a request on a site
	 * that has not imported yet would boot.
	 */
	private function polylang_waits(): void {
		global $wpdb;

		$wpdb->insert(
			$wpdb->terms,
			array(
				'name' => 'Deutsch',
				'slug' => 'de',
			)
		);
		$wpdb->insert(
			$wpdb->term_taxonomy,
			array(
				'term_id'     => (int) $wpdb->insert_id,
				'taxonomy'    => 'language',
				'description' => '',
			)
		);
		update_option( 'active_plugins', array( 'polylang/polylang.php' ) );
		PolylangDetector::forget();
		$this->assertTrue( PolylangDetector::decide_waiting() );
	}

	private function status(): array {
		$response = $this->api( 'GET', '/status' );
		$this->assertSame( 200, $response->get_status() );

		return $this->data( $response );
	}

	/**
	 * On a network only super admins may install WordPress's language files;
	 * a single site's administrator already may.
	 */
	private function let_the_admin_install_languages(): void {
		if ( is_multisite() ) {
			grant_super_admin( $this->admin );
		}
	}

	private function steps( array $status ): array {
		return array_column( $status['setup']['steps'], null, 'id' );
	}

	private function english_post( string $title ): int {
		return self::factory()->post->create(
			array(
				'post_title'   => $title,
				'post_content' => '<!-- wp:paragraph --><p>Water the tomatoes in the morning, never in the midday sun.</p><!-- /wp:paragraph -->',
				'post_status'  => 'publish',
			)
		);
	}

	private function translate( int $source, string $edition, string $title, string $status = 'publish' ): int {
		$target = EditionContext::creating_in(
			$edition,
			fn () => self::factory()->post->create(
				array(
					'post_title'  => $title,
					'post_status' => $status,
				)
			)
		);

		( new TranslationGroups() )->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $source ),
				array( 'id' => $target ),
			)
		);

		return $target;
	}

	public function test_a_fresh_site_starts_with_the_first_step(): void {
		$this->english_post( 'Watering tomatoes' );

		// Right after activation SiteChorus is still assigning existing content.
		$counting = $this->status()['site']['counting'];
		$this->assertFalse( $counting['done'] );
		$this->assertIsInt( $counting['assigned'] );

		while ( array() !== ( new Backfill() )->pending() ) {
			( new Backfill() )->run_batch();
		}

		$status = $this->status();
		$steps  = $this->steps( $status );

		$this->assertFalse( $status['setup']['done'] );
		$this->assertSame( array( 'add_language', 'translate', 'switcher', 'go_live' ), array_keys( $steps ) );
		$this->assertTrue( $steps['add_language']['current'] );
		$this->assertFalse( $steps['add_language']['done'] );
		$this->assertSame( 'Your site is in English. Pick the language to add. It stays hidden until you go live.', $steps['add_language']['text'] );
		$this->assertSame( 'Add a language', $steps['add_language']['action']['label'] );
		$this->assertSame( 'POST /editions', $steps['add_language']['action']['api'] );
		$this->assertStringContainsString( 'page=sitechorus-languages&view=add', $steps['add_language']['action']['url'] );
		$this->assertFalse( $steps['translate']['current'] );
		$this->assertSame( 'Posts, pages, categories and tags: 2 items, about 19 words. Translate them in one run, or page by page in the editor.', $steps['translate']['text'] );

		$this->assertSame( array(), $status['attention'] );
		$this->assertSame( array(), $status['running_jobs'] );
		$this->assertSame( 'English', $status['site']['main_edition']['name'] );
		$this->assertSame( 'built_in', $status['site']['main_edition']['language_files'] );
		$this->assertSame( 1, $status['site']['content']['posts'] );
		$this->assertSame( 1, $status['site']['content']['terms'], 'The default category.' );
		$this->assertSame( '1 page or post, 1 category or tag.', $status['site']['content']['sentence'] );
		$this->assertTrue( $status['site']['counting']['done'] );
		$this->assertSame(
			array(
				'words_this_month' => 0,
				'runs_this_week'   => 0,
				'editions_live'    => 1,
				'editions_total'   => 1,
			),
			$status['stats']
		);
		$this->assertSame( array(), HttpRecorder::urls(), 'The status makes no external requests.' );
	}

	public function test_adding_a_language_moves_the_checklist_to_translating(): void {
		$this->english_post( 'Watering tomatoes' );
		$this->add_edition( 'de', 'German', false );

		$steps = $this->steps( $this->status() );

		$this->assertTrue( $steps['add_language']['done'] );
		$this->assertSame( 'German, hidden at /de/.', $steps['add_language']['text'] );
		$this->assertSame( 'Manage', $steps['add_language']['action']['label'] );
		$this->assertTrue( $steps['translate']['current'] );
		$this->assertSame( 'Translate', $steps['translate']['action']['label'] );
		$this->assertStringContainsString( 'page=sitechorus-translations&edition=de&status=missing', $steps['translate']['action']['url'] );
		$this->assertSame( 'I will translate by hand', $steps['translate']['secondary']['label'] );
		$this->assertSame( 'PATCH /settings', $steps['translate']['secondary']['api'] );
		$this->assertFalse( $steps['go_live']['done'] );
		$this->assertSame( 'Go live', $steps['go_live']['action']['label'] );
		$this->assertSame( 'POST /editions/de/launch', $steps['go_live']['action']['api'] );
		$this->assertSame( 'Open /de/', $steps['go_live']['link']['label'] );
		$this->assertStringEndsWith( '/de/', $steps['go_live']['link']['url'] );
	}

	public function test_one_translation_shows_the_progress_and_every_translation_finishes_the_translate_step(): void {
		$source = $this->english_post( 'Watering tomatoes' );
		$beans  = $this->english_post( 'Sowing beans' );
		$this->add_edition( 'de', 'German', false );
		$this->translate( $source, 'de', 'Tomaten gießen' );

		$steps = $this->steps( $this->status() );

		$this->assertFalse( $steps['translate']['done'] );
		$this->assertTrue( $steps['translate']['current'] );
		$this->assertStringStartsWith( '1 of 3 items is translated into German. 2 are missing, about ', $steps['translate']['text'] );
		$this->assertSame( 'Translate', $steps['translate']['action']['label'] );
		$this->assertSame( 'I will translate by hand', $steps['translate']['secondary']['label'] );
		$this->assertFalse( $steps['switcher']['current'] );
		$this->assertTrue( $steps['switcher']['available'] );

		$this->translate( $beans, 'de', 'Bohnen säen' );
		$this->assertSame( 201, $this->api( 'POST', '/content/term/' . (int) get_option( 'default_category' ) . '/translations', array(), array( 'edition' => 'de' ) )->get_status() );
		$steps = $this->steps( $this->status() );

		$this->assertTrue( $steps['translate']['done'] );
		$this->assertSame( '3 of 3 items are translated into German.', $steps['translate']['text'] );
		$this->assertSame( 'Open Translations', $steps['translate']['action']['label'] );
		$this->assertNull( $steps['translate']['secondary'] );
		$this->assertTrue( $steps['switcher']['current'] );
	}

	public function test_the_setup_answers_finish_their_steps_and_a_new_language_asks_again(): void {
		$this->add_edition( 'de', 'German', false );

		$changed = $this->data(
			$this->api(
				'PATCH',
				'/settings',
				array(),
				array(
					'setup' => array(
						'translate_by_hand' => true,
						'switcher_placed'   => true,
					),
				)
			)
		);
		$this->assertSame( array( 'setup' ), $changed['fields'] );
		$this->assertSame(
			array(
				'translate_by_hand' => true,
				'switcher_placed'   => true,
			),
			$changed['settings']['setup']
		);

		// "By hand" changes step 2, but only a published translation finishes it.
		$steps = $this->steps( $this->status() );
		$this->assertFalse( $steps['translate']['done'] );
		$this->assertTrue( $steps['translate']['current'] );
		$this->assertSame( 'You translate by hand. Copy a page into German from Translations or the editor, translate it and publish it.', $steps['translate']['text'] );
		$this->assertSame( 'Open Translations', $steps['translate']['action']['label'] );
		$this->assertSame( 'GET /content?edition=de&status=missing', $steps['translate']['action']['api'] );
		$this->assertNull( $steps['translate']['secondary'] );
		$this->assertTrue( $steps['switcher']['done'] );
		$this->assertSame( 'You place it yourself.', $steps['switcher']['text'] );
		$this->assertFalse( $steps['go_live']['current'] );

		// A language added later: steps 1 and 3 stay done, step 2 asks again.
		$this->add_edition( 'fr', 'French', false );
		$this->assertSame(
			array(
				'translate_by_hand' => false,
				'switcher_placed'   => true,
			),
			( new SettingsStore() )->get()->setup
		);

		$status = $this->status();
		$steps  = $this->steps( $status );
		$this->assertFalse( $status['setup']['done'] );
		$this->assertTrue( $steps['add_language']['done'] );
		$this->assertSame( 'French, hidden at /fr/.', $steps['add_language']['text'] );
		$this->assertTrue( $steps['translate']['current'] );
		$this->assertTrue( $steps['switcher']['done'] );
	}

	public function test_the_command_line_reports_the_same_setup_and_attention(): void {
		$source = $this->english_post( 'Watering tomatoes' );
		$this->add_edition( 'de', 'German', false );
		$this->add_edition( 'nl', 'Dutch', false, array( 'locale' => 'nl_NL' ) );
		$this->translate( $source, 'de', 'Tomaten gießen' );
		$this->let_the_admin_install_languages();

		$api = $this->status();

		// WP-CLI without --user runs with no WordPress user: the trusted command line.
		wp_set_current_user( 0 );
		$cli = StatusCommand::report( Actor::command_line() );
		wp_set_current_user( $this->admin );

		if ( current_user_can( 'install_languages' ) ) {
			$this->assertContains( 'language_files', array_column( $cli['attention'], 'kind' ), 'Dutch has no language files on the test site.' );
			$this->assertNotNull( $cli['warnings'][0]['action'], 'The command line may install them.' );
		}

		$this->assertSame( $api['setup'], $cli['setup'] );
		$this->assertSame( $api['attention'], $cli['attention'] );
		$this->assertSame( $api['running_jobs'], $cli['running_jobs'] );
		$this->assertSame( $api['warnings'], $cli['warnings'] );
		$this->assertSame( array( 'en', 'de', 'nl' ), array_column( $cli['editions'], 'edition' ), 'The per-language summaries stay.' );
		$this->assertStringStartsWith( 'German (hidden): ', $cli['editions'][1]['summary'] );
	}

	public function test_bad_setup_answers_are_refused(): void {
		$error = $this->assert_error(
			$this->api(
				'PATCH',
				'/settings',
				array(),
				array(
					'setup' => array(
						'translate_by_hand' => 'yes',
						'skip'              => true,
					),
				)
			),
			400,
			'sitechorus_invalid_setting'
		);

		$this->assertSame( array( 'setup.translate_by_hand', 'setup.skip' ), array_column( $error['data']['details']['errors'], 'field' ) );
		$this->assertFalse( ( new SettingsStore() )->get()->setup['translate_by_hand'] );
	}

	public function test_a_placed_switcher_finishes_the_switcher_step(): void {
		$this->add_edition( 'de', 'German', false );
		self::factory()->post->create(
			array(
				'post_title'   => 'Languages',
				'post_content' => '[sitechorus_switcher]',
				'post_status'  => 'publish',
			)
		);
		Placements::forget();

		$steps = $this->steps( $this->status() );

		$this->assertTrue( $steps['switcher']['done'] );
		$this->assertSame( 'On your site.', $steps['switcher']['text'] );
		$this->assertSame( 'Change', $steps['switcher']['action']['label'] );
	}

	public function test_the_switcher_step_suggests_the_header_on_a_block_theme(): void {
		switch_theme( 'twentytwentyfive' );
		$this->add_edition( 'de', 'German', false );
		$this->translate( $this->english_post( 'Watering tomatoes' ), 'de', 'Tomaten gießen' );

		$step = $this->steps( $this->status() )['switcher'];

		$this->assertFalse( $step['current'], 'Step 2 is open: the default category is missing in German.' );
		$this->assertTrue( $step['available'] );
		$this->assertSame( 'Visitors pick a language with the switcher. SiteChorus can add it to your header.', $step['text'] );
		$this->assertSame( 'Add to the header', $step['action']['label'] );
		$this->assertSame( 'POST /switcher/placements', $step['action']['api'] );
		$this->assertSame( 'Place it myself', $step['secondary']['label'] );
	}

	public function test_going_live_hands_over_to_the_live_overview(): void {
		$source = $this->english_post( 'Watering tomatoes' );
		$this->add_edition( 'de', 'German', false );
		$this->translate( $source, 'de', 'Tomaten gießen' );
		$this->api( 'PATCH', '/settings', array(), array( 'setup' => array( 'switcher_placed' => true ) ) );
		$this->assertFalse( $this->status()['setup']['done'] );

		$this->api( 'POST', '/editions/de/launch' );
		$status = $this->status();

		$this->assertNull( $status['setup'], 'With another language live, the live Overview takes over.' );
		$this->assertSame( 2, $status['stats']['editions_live'] );
		$this->assertSame( 2, $status['stats']['editions_total'] );
	}

	public function test_people_who_only_translate_get_no_checklist(): void {
		$this->add_edition( 'de', 'German', false );
		$translator = self::factory()->user->create( array( 'role' => 'editor' ) );
		get_userdata( $translator )->add_cap( Capabilities::TRANSLATE );
		wp_set_current_user( $translator );

		$status = $this->status();

		$this->assertNull( $status['setup'] );
		$this->assertIsArray( $status['attention'] );
		$this->assertSame( 'English', $status['site']['main_edition']['name'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assert_error( $this->api( 'GET', '/status' ), 403, 'sitechorus_forbidden' );
	}

	public function test_attention_lists_decisions_outdated_pages_runs_and_ready_languages(): void {
		$source = $this->english_post( 'Watering tomatoes' );
		$other  = $this->english_post( 'Sowing beans' );
		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'fr', 'French', false );
		$german = $this->translate( $source, 'de', 'Tomaten gießen' );
		$this->translate( $source, 'fr', 'Arroser les tomates' );
		$this->translate( $other, 'fr', 'Semer des haricots' );
		$french_category = EditionContext::creating_in( 'fr', fn () => self::factory()->category->create( array( 'name' => 'Non classé' ) ) );
		( new TranslationGroups() )->link(
			Actor::system(),
			'term',
			array(
				array( 'id' => (int) get_option( 'default_category' ) ),
				array( 'id' => $french_category ),
			)
		);

		$records = new RecordsTable();
		$record  = $records->create( $german, $source, 'de' );
		$records->set_baseline( $record->id, '01JCXBASELINE0000000000000', 'human', array() );
		$records->save_state( $record->id, 'outdated', true, 1, 12, array(), '', '' );

		$job = '01JCXRUN000000000000000000';
		$this->insert_run( $job, 'done', array( 'fr' ) );
		$this->insert_item( $job, $other, 'failed', 0 );
		$this->insert_item( $job, $source, 'done', 120 );
		$this->let_the_admin_install_languages();

		$attention = $this->status()['attention'];
		$kinds     = array_column( $attention, 'kind' );

		// Real problems first: the failed run, then the decision; then the
		// outdated page, the hidden language that is ready, its missing
		// WordPress language files (none on the test site), and last the
		// French posts linked by hand, which are not checked yet.
		$this->assertSame( array( 'run_failed_items', 'decision', 'outdated', 'ready_to_launch', 'language_files', 'not_checked' ), $kinds );
		$this->assertSame( 'A run into French finished, but 1 item failed.', $attention[0]['sentence'] );
		$this->assertSame( 'GET /jobs/' . $job, $attention[0]['action']['api'] );
		$this->assertSame( '"Watering tomatoes" in German needs a decision: you edited a part whose original changed.', $attention[1]['sentence'] );
		$this->assertSame(
			array(
				'kind' => 'post',
				'id'   => $source,
			),
			$attention[1]['object']
		);
		$this->assertStringContainsString( 'page=sitechorus-compare&kind=post&id=' . $source . '&edition=de', $attention[1]['action']['url'] );
		$this->assertSame( '1 German page is outdated.', $attention[2]['sentence'] );
		$this->assertStringContainsString( 'page=sitechorus-translations&edition=de&status=outdated', $attention[2]['action']['url'] );
		$this->assertSame( 'French is hidden with 3 items translated.', $attention[3]['sentence'] );
		$this->assertSame( 'Go live', $attention[3]['action']['label'] );
		$this->assertSame( '2 French translations are not checked yet.', $attention[5]['sentence'] );
		$this->assertSame( 'fr', $attention[5]['edition'] );

		$stats = $this->status()['stats'];
		$this->assertSame( 120, $stats['words_this_month'], 'Words of finished items this month.' );
		$this->assertSame( 1, $stats['runs_this_week'] );
	}

	public function test_missing_language_files_are_a_warning_for_people_who_cannot_install_them(): void {
		$this->add_edition( 'fr', 'French', true, array( 'locale' => 'fr_FR' ) );
		// A network's site administrators, or a site that turned installing off.
		add_filter(
			'user_has_cap',
			static function ( array $allcaps ): array {
				unset( $allcaps['install_languages'] );
				return $allcaps;
			}
		);

		$status = $this->status();

		$this->assertNotContains( 'language_files', array_column( $status['attention'], 'kind' ), 'Every attention row has an action the person can take.' );
		$this->assertSame( array( 'language_files' ), array_column( $status['warnings'], 'kind' ) );
		$this->assertNull( $status['warnings'][0]['action'] );
		$this->assertSame( 'Language files for French are not installed. WordPress, your theme and plugins show English texts there.', $status['warnings'][0]['sentence'] );
		$this->assertSame( 'fr', $status['warnings'][0]['edition'] );
		$this->assertSame( array( 'fr' ), $status['warnings'][0]['editions'] );
	}

	public function test_attention_has_at_most_eight_rows(): void {
		$source  = $this->english_post( 'Watering tomatoes' );
		$records = new RecordsTable();

		foreach ( array( 'de', 'fr', 'nl', 'it', 'es', 'pt', 'pl', 'sv', 'da' ) as $id ) {
			$this->add_edition( $id, strtoupper( $id ) );
			$target = $this->translate( $source, $id, 'Copy ' . $id );
			$record = $records->create( $target, $source, $id );
			$records->set_baseline( $record->id, '01JCXBASELINE0000000000000', 'human', array() );
			$records->save_state( $record->id, 'outdated', true, 1, 3, array(), '', '' );
		}

		$this->assertCount( SiteStatus::ATTENTION_LIMIT, $this->status()['attention'] );
	}

	public function test_the_eight_rows_are_the_first_of_the_order_so_not_checked_rows_never_push_a_problem_out(): void {
		$source  = $this->english_post( 'Watering tomatoes' );
		$records = new RecordsTable();

		// Six languages with a decision and an outdated page each.
		foreach ( array( 'de', 'fr', 'nl', 'it', 'es', 'pt' ) as $id ) {
			$this->add_edition( $id, strtoupper( $id ) );
			$target = $this->translate( $source, $id, 'Copy ' . $id );
			$record = $records->create( $target, $source, $id );
			$records->set_baseline( $record->id, '01JCXBASELINE0000000000000', 'human', array() );
			$records->save_state( $record->id, 'outdated', true, 1, 3, array(), '', '' );
		}

		// Three languages whose translations were linked by hand: not checked yet.
		foreach ( array( 'pl', 'sv', 'da' ) as $id ) {
			$this->add_edition( $id, strtoupper( $id ) );
			$this->translate( $source, $id, 'Copy ' . $id );
		}

		// Missing language files are then a warning, not a row.
		add_filter(
			'user_has_cap',
			static function ( array $allcaps ): array {
				unset( $allcaps['install_languages'] );
				return $allcaps;
			}
		);

		$every = ( new SiteStatus() )->attention( Actor::user( $this->admin ), null, null );
		$kinds = array_column( $this->status()['attention'], 'kind' );

		$this->assertSame( array_merge( array_fill( 0, 6, 'decision' ), array_fill( 0, 6, 'outdated' ), array_fill( 0, 3, 'not_checked' ) ), array_column( $every, 'kind' ), 'Without a limit, every row in the order.' );
		$this->assertSame( array_slice( array_column( $every, 'kind' ), 0, SiteStatus::ATTENTION_LIMIT ), $kinds, 'GET /status answers the first eight rows of the order.' );
		$this->assertSame( array_merge( array_fill( 0, 6, 'decision' ), array_fill( 0, 2, 'outdated' ) ), $kinds, 'The decisions come before the rows that only say a page was not checked yet.' );
		$this->assertSame( array( 'pl', 'sv', 'da' ), array_column( array_slice( $every, 12 ), 'edition' ), 'Agents keep one not-checked row per language.' );
	}

	public function test_a_run_that_stopped_this_week_needs_attention(): void {
		$this->add_edition( 'de', 'German' );
		$job = '01JCXSTOPPED00000000000000';
		$this->insert_run( $job, 'failed', array( 'de' ), gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ) );
		// Items of originals that still exist: an item whose original is gone needs nothing more.
		$this->insert_item( $job, $this->english_post( 'Watering tomatoes' ), 'failed', 0 );
		$this->insert_item( $job, $this->english_post( 'Sowing beans' ), 'failed', 0 );

		$runs = array_values( array_filter( $this->status()['attention'], static fn ( array $row ): bool => str_starts_with( $row['kind'], 'run' ) ) );

		$this->assertCount( 1, $runs );
		$this->assertSame( 'run_stopped', $runs[0]['kind'] );
		$this->assertSame( 'A run into German stopped. 2 items were not translated.', $runs[0]['sentence'] );
		$this->assertSame( 'de', $runs[0]['edition'] );
		$this->assertSame( 'Open the run', $runs[0]['action']['label'] );
		$this->assertStringContainsString( 'page=sitechorus-jobs&job=' . $job, $runs[0]['action']['url'] );
	}

	/**
	 * The rows Needs attention has about runs.
	 *
	 * @param array<string,mixed> $status Status.
	 * @return list<array<string,mixed>>
	 */
	private static function run_rows( array $status ): array {
		return array_values( array_filter( $status['attention'], static fn ( array $row ): bool => str_starts_with( $row['kind'], 'run' ) ) );
	}

	/**
	 * A German translation of a post, marked as up to date as a person
	 * does after repairing it.
	 *
	 * @param int $source Original.
	 * @return int
	 */
	private function repaired_translation( int $source ): int {
		$german = $this->translate( $source, 'de', 'Repariert', 'draft' );
		( new Sync() )->mark_up_to_date( Actor::user( $this->admin ), $german );

		return $german;
	}

	public function test_a_failed_item_marked_as_up_to_date_leaves_no_row(): void {
		$source = $this->english_post( 'Watering tomatoes' );
		$this->add_edition( 'de', 'German' );
		$job = '01JCXRVNMARKED00000000000A';
		$this->insert_run( $job, 'done', array( 'de' ) );
		$this->insert_item( $job, $source, 'failed', 0 );

		$this->assertSame( 'A run into German finished, but 1 item failed.', self::run_rows( $this->status() )[0]['sentence'] );

		// Linked by hand, it is not checked yet: the item is not in order.
		$german = $this->translate( $source, 'de', 'Tomaten gießen', 'draft' );
		$this->assertCount( 1, self::run_rows( $this->status() ) );

		// Marked as up to date, the person took it as in order, also as a draft.
		( new Sync() )->mark_up_to_date( Actor::user( $this->admin ), $german );
		$this->assertSame( array(), self::run_rows( $this->status() ) );
	}

	public function test_one_of_two_failed_items_repaired_leaves_one_failed_item(): void {
		$first  = $this->english_post( 'Watering tomatoes' );
		$second = $this->english_post( 'Sowing beans' );
		$this->add_edition( 'de', 'German' );
		$job = '01JCXRVNHALF00000000000000';
		$this->insert_run( $job, 'done', array( 'de' ) );
		$this->insert_item( $job, $first, 'failed', 0 );
		$this->insert_item( $job, $second, 'failed', 0 );

		$this->assertSame( 'A run into German finished, but 2 items failed.', self::run_rows( $this->status() )[0]['sentence'] );

		$this->repaired_translation( $first );

		$rows = self::run_rows( $this->status() );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'A run into German finished, but 1 item failed.', $rows[0]['sentence'] );
	}

	public function test_a_stopped_retry_whose_items_are_in_order_now_leaves_no_row(): void {
		$source = $this->english_post( 'Watering tomatoes' );
		$this->add_edition( 'de', 'German' );
		$job = '01JCXRVNSTPPED0000000000AB';
		$this->insert_run( $job, 'failed', array( 'de' ) );
		$this->insert_item( $job, $source, 'failed', 0 );

		$this->assertSame( 'run_stopped', self::run_rows( $this->status() )[0]['kind'] );

		$this->repaired_translation( $source );

		$this->assertSame( array(), self::run_rows( $this->status() ) );
	}

	public function test_a_failed_item_whose_original_is_gone_or_left_untranslated_leaves_no_row(): void {
		$gone = $this->english_post( 'Watering tomatoes' );
		$left = $this->english_post( 'Sowing beans' );
		$this->add_edition( 'de', 'German' );
		$job = '01JCXRVNG0NE00000000000000';
		$this->insert_run( $job, 'done', array( 'de' ) );
		$this->insert_item( $job, $gone, 'failed', 0 );
		$this->insert_item( $job, $left, 'failed', 0 );
		$this->assertCount( 1, self::run_rows( $this->status() ) );

		wp_delete_post( $gone, true );
		$this->assertSame(
			200,
			$this->api(
				'POST',
				'/content/post/' . $left . '/leave-untranslated',
				array(),
				array(
					'edition' => 'de',
					'left'    => true,
				)
			)->get_status()
		);

		$this->assertSame( array(), self::run_rows( $this->status() ) );
	}

	public function test_dismiss_removes_a_runs_row_for_everyone_and_needs_the_right_to_translate(): void {
		$source = $this->english_post( 'Watering tomatoes' );
		$this->add_edition( 'de', 'German' );
		$job = '01JCXRVNDSMSS0000000000000';
		$this->insert_run( $job, 'done', array( 'de' ) );
		$this->insert_item( $job, $source, 'failed', 0 );

		$row = self::run_rows( $this->status() )[0];
		$this->assertSame( 'Dismiss', $row['secondary']['label'] );
		$this->assertSame( 'POST /jobs/' . $job . '/dismiss', $row['secondary']['api'] );

		// Someone who may not translate cannot dismiss it.
		$reader = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $reader );
		$this->assertSame( 403, $this->api( 'POST', '/jobs/' . $job . '/dismiss' )->get_status() );
		wp_set_current_user( $this->admin );

		$preview = $this->data( $this->api( 'POST', '/jobs/' . $job . '/dismiss', array( 'dry_run' => 'true' ) ) );
		$this->assertSame( 'dismiss_run', $preview['action'] );
		$this->assertTrue( $preview['dry_run'] );
		$this->assertTrue( $preview['changed'] );
		$this->assertCount( 1, self::run_rows( $this->status() ), 'A dry run changes nothing.' );

		$dismissed = $this->data( $this->api( 'POST', '/jobs/' . $job . '/dismiss' ) );
		$this->assertTrue( $dismissed['changed'] );
		$this->assertFalse( $dismissed['dry_run'] );
		$this->assertSame( $job, $dismissed['job']['id'] );
		$this->assertSame( 1, $dismissed['job']['counts']['failed'], 'The run and its items stay.' );

		$this->assertSame( array(), self::run_rows( $this->status() ) );

		// For everyone, also on the command line.
		wp_set_current_user( 0 );
		$cli = StatusCommand::report( Actor::command_line() );
		wp_set_current_user( $this->admin );
		$this->assertSame( array(), self::run_rows( $cli ) );

		$entries = ( new ActivityLog() )->page( Actor::system(), 20, 0, array( 'kind' => 'runs' ) );
		$lines   = array_values( array_filter( $entries['entries'], static fn ( array $entry ): bool => 'run_dismissed' === $entry['action'] ) );
		$this->assertCount( 1, $lines );
		$this->assertSame( 'Dismissed the failed items of a run into German.', $lines[0]['message'] );

		$again = $this->data( $this->api( 'POST', '/jobs/' . $job . '/dismiss' ) );
		$this->assertFalse( $again['changed'] );
		$this->assertSame( array( 'Nothing to dismiss.' ), $again['summary'] );
		$this->assertCount( 1, array_filter( ( new ActivityLog() )->page( Actor::system(), 20, 0, array( 'kind' => 'runs' ) )['entries'], static fn ( array $entry ): bool => 'run_dismissed' === $entry['action'] ), 'Nothing more is recorded.' );

		$this->assertSame( 'sitechorus_job_not_found', $this->data( $this->api( 'POST', '/jobs/01JCXRVNVNKN0WN00000000000/dismiss' ) )['code'] );
	}

	public function test_dismissals_are_kept_for_seven_days(): void {
		update_option(
			DismissedRuns::OPTION,
			array(
				'01JCXRVNRECENT000000000000' => time() - DAY_IN_SECONDS,
				'01JCXRVN0LD000000000000000' => time() - 8 * DAY_IN_SECONDS,
			),
			false
		);

		$this->assertSame( array( '01JCXRVNRECENT000000000000' ), array_keys( DismissedRuns::all() ) );

		DismissedRuns::add( '01JCXRVNNEW000000000000000' );

		$this->assertSame( array( '01JCXRVNRECENT000000000000', '01JCXRVNNEW000000000000000' ), array_keys( (array) get_option( DismissedRuns::OPTION ) ), 'Old dismissals are pruned on the next write.' );
		$this->assertTrue( DismissedRuns::has( '01JCXRVNNEW000000000000000' ) );
	}

	public function test_twelve_later_runs_leave_a_failures_row_in_place(): void {
		$source = $this->english_post( 'Watering tomatoes' );
		$this->add_edition( 'de', 'German' );
		$failed = '01JCXA0000000000000000000A';
		$this->insert_run( $failed, 'done', array( 'de' ), gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS ) );
		$this->insert_item( $failed, $source, 'failed', 0 );

		// Automatic translation makes several runs a day, each newer than the failure.
		for ( $run = 1; $run <= 12; $run++ ) {
			$job = sprintf( '01JCXB%020d', $run );
			$this->insert_run( $job, 'done', array( 'de' ), gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS + $run ) );
			$this->insert_item( $job, $this->english_post( 'Post ' . $run ), 'done', 10 );
		}

		$rows = self::run_rows( $this->status() );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'GET /jobs/' . $failed, $rows[0]['action']['api'] );
	}

	public function test_old_runs_are_not_attention_and_stats_count_their_window(): void {
		$this->add_edition( 'de', 'German' );
		$old = '01JCXOLD000000000000000000';
		$this->insert_run( $old, 'failed', array( 'de' ), gmdate( 'Y-m-d H:i:s', time() - 9 * DAY_IN_SECONDS ) );
		$this->insert_item( $old, 1, 'done', 50, gmdate( 'Y-m-01 00:00:00', strtotime( 'first day of last month' ) ) );

		$status = $this->status();

		$this->assertSame( array(), array_filter( $status['attention'], static fn ( array $row ): bool => str_starts_with( $row['kind'], 'run' ) ) );
		$this->assertSame( 0, $status['stats']['runs_this_week'] );
		$this->assertSame( 0, $status['stats']['words_this_month'] );
	}

	public function test_running_jobs_and_warnings(): void {
		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'nl', 'Dutch', false, array( 'locale' => 'nl_NL' ) );
		$this->set_permalink_structure( '' );
		$job = '01JCXRUNNING00000000000000';
		$this->insert_run( $job, 'running', array( 'de' ) );
		$this->insert_item( $job, 1, 'done', 10 );
		$this->insert_item( $job, 2, 'waiting', 10 );

		$status = $this->status();

		$this->assertSame( array( $job ), array_column( $status['running_jobs'], 'id' ) );
		$this->assertSame(
			array(
				'done'   => 1,
				'total'  => 2,
				'failed' => 0,
			),
			$status['running_jobs'][0]['progress']
		);
		$this->assertSame( array( 'plain_permalinks', 'language_files' ), array_column( $status['warnings'], 'kind' ) );
		$this->assertSame( 'nl', $status['warnings'][1]['edition'] );
		$this->assertSame( array( 'nl' ), $status['warnings'][1]['editions'] );
		$this->assertStringStartsWith( 'Language files for Dutch are not installed.', $status['warnings'][1]['sentence'] );
		$this->assertFalse( $status['site']['addresses']['readable'] );

		$this->set_permalink_structure( '/%postname%/' );
	}

	public function test_while_waiting_for_the_import_the_status_names_only_the_import(): void {
		$this->add_edition( 'de', 'German', false );
		$this->set_permalink_structure( '' );
		$this->polylang_waits();

		$status = $this->status();

		$this->assertNull( $status['setup'], 'No checklist before the import.' );
		$this->assertSame( array(), $status['attention'] );
		$this->assertCount( 1, $status['warnings'], 'The import is the one thing to do; plain permalinks wait.' );
		$this->assertSame( 'waiting_for_import', $status['warnings'][0]['kind'] );
		$this->assertSame( 'SiteChorus is waiting for the import from Polylang. Nothing changes for visitors until then.', $status['warnings'][0]['sentence'] );
		$this->assertNull( $status['warnings'][0]['edition'] );
		$this->assertSame( 'Preview the import', $status['warnings'][0]['action']['label'] );
		$this->assertSame( 'POST /imports/polylang', $status['warnings'][0]['action']['api'] );
		$this->assertStringContainsString( 'view=import-polylang', $status['warnings'][0]['action']['url'] );

		$discovery = $this->data( $this->api( 'GET', '/' ) );
		$this->assertTrue( $discovery['features']['waiting_for_import'] );
		$this->assertTrue( $discovery['features']['polylang_data'] );

		// Polylang switched off by hand, without an import: SiteChorus runs and offers the import.
		update_option( 'active_plugins', array() );
		$this->assertFalse( PolylangDetector::decide_waiting() );
		$this->assertNotNull( $this->status()['setup'] );
		$this->assertFalse( $this->data( $this->api( 'GET', '/' ) )['features']['waiting_for_import'] );

		// Once an import finished, Polylang active again never makes SiteChorus wait.
		PolylangRecord::stored()->save(
			array(
				'import_id'   => '01JCXIMPORTED0000000000000',
				'finished_at' => '2026-11-13T10:00:00Z',
			)
		);
		update_option( 'active_plugins', array( 'polylang/polylang.php' ) );
		$this->assertFalse( PolylangDetector::decide_waiting() );
		$this->set_permalink_structure( '/%postname%/' );
	}

	public function test_a_site_that_asks_search_engines_not_to_index_it_says_language_links_are_off(): void {
		update_option( 'blog_public', '0' );

		$status = $this->status();

		$this->assertSame( array( 'not_public' ), array_column( $status['warnings'], 'kind' ) );
		$this->assertSame( 'Search engines are asked not to index this site, so language links are off.', $status['warnings'][0]['sentence'] );
		$this->assertSame( 'Open the reading settings', $status['warnings'][0]['action']['label'] );

		update_option( 'blog_public', '1' );
		$this->assertSame( array(), $this->status()['warnings'] );
	}

	public function test_the_launch_preview_reports_what_going_live_changes(): void {
		$source = $this->english_post( 'Watering tomatoes' );
		$this->english_post( 'Sowing beans' );
		$this->add_edition( 'de', 'German', false );
		$this->translate( $source, 'de', 'Tomaten gießen' );

		$preview = $this->data( $this->api( 'POST', '/editions/de/launch', array( 'dry_run' => 'true' ) ) );

		$this->assertTrue( $preview['dry_run'] );
		$this->assertSame( 3, $preview['facts']['total'] );
		$this->assertSame( 1, $preview['facts']['translated'] );
		$this->assertSame( 0, $preview['facts']['draft'] );
		$this->assertSame( 2, $preview['facts']['missing'] );
		$this->assertSame( 'hide', $preview['facts']['content_policy'] );
		$this->assertFalse( $preview['facts']['switcher_placed'] );
		$this->assertStringEndsWith( '/de/', $preview['facts']['url'] );
		$this->assertSame( $preview['facts']['sentences'], $preview['summary'] );
		$this->assertSame( 'German becomes visible at example.org/de/.', $preview['summary'][0] );
		$this->assertSame( 'Visitors will see 1 of 2 pages and posts in German. 1 is missing. They are left out of German pages.', $preview['summary'][1] );
		$this->assertSame( '1 category or tag has no German version yet, so German pages leave it out, also in menus.', $preview['summary'][2], 'The default category has no German version.' );
		$this->assertSame( 'Search engines are told about the German pages through language links and the sitemap.', $preview['summary'][3] );
		$this->assertSame( 'The language switcher is not on your site yet. Visitors can only reach German through links.', $preview['summary'][4] );
		$this->assertFalse( ( new \SiteChorus\Editions\EditionRegistry() )->get( 'de' )->is_live() );

		$this->api( 'PATCH', '/editions/de', array(), array( 'content_policy' => 'fallback' ) );
		self::factory()->post->create(
			array(
				'post_content' => '[sitechorus_switcher]',
				'post_status'  => 'publish',
			)
		);
		Placements::forget();

		$preview = $this->data( $this->api( 'POST', '/editions/de/launch', array( 'dry_run' => 'true' ) ) );
		$this->assertSame( 'Visitors will see 1 of 3 pages and posts in German. 2 are missing. They are shown in English instead, hidden from search engines.', $preview['summary'][1] );
		$this->assertSame( '1 category or tag has no German version yet. German lists of categories and tags leave it out, and German menus link to its English version instead.', $preview['summary'][2] );
		$this->assertCount( 4, $preview['summary'] );
	}

	public function test_drafts_keep_the_translate_step_open_and_are_named(): void {
		$tomatoes = $this->english_post( 'Watering tomatoes' );
		$beans    = $this->english_post( 'Sowing beans' );
		$this->add_edition( 'de', 'German', false );
		// Copies by hand: drafts that still hold the English text.
		$draft = $this->translate( $tomatoes, 'de', 'Watering tomatoes', 'draft' );
		$this->translate( $beans, 'de', 'Sowing beans', 'draft' );

		$step = $this->steps( $this->status() )['translate'];

		$this->assertFalse( $step['done'] );
		$this->assertTrue( $step['current'] );
		$this->assertSame( '2 copies are waiting for your translation. None is published yet.', $step['text'] );
		$this->assertSame( 'Open the drafts', $step['action']['label'] );
		$this->assertSame( 'GET /content?edition=de&status=draft', $step['action']['api'] );
		$this->assertStringContainsString( 'page=sitechorus-translations&edition=de&status=draft', $step['action']['url'] );
		$this->assertNull( $step['secondary'] );

		// Choosing "by hand" does not finish it either.
		$this->api( 'PATCH', '/settings', array(), array( 'setup' => array( 'translate_by_hand' => true ) ) );
		$this->assertFalse( $this->steps( $this->status() )['translate']['done'] );

		// One published translation shows the progress; the drafts are still named, and the step stays open.
		wp_update_post(
			array(
				'ID'          => $draft,
				'post_status' => 'publish',
			)
		);
		$step = $this->steps( $this->status() )['translate'];

		$this->assertFalse( $step['done'] );
		$this->assertStringStartsWith( '1 of 3 items is translated into German. 1 is missing, about ', $step['text'] );
		$this->assertStringEndsWith( ' 1 is still a draft.', $step['text'] );
		$this->assertSame( 'Open Translations', $step['action']['label'], 'By hand: Translations with what is missing.' );
	}

	public function test_a_hidden_language_on_a_live_site_keeps_the_live_overview(): void {
		$source = $this->english_post( 'Watering tomatoes' );
		$this->english_post( 'Sowing beans' );
		$this->add_edition( 'de', 'German' );
		$this->translate( $source, 'de', 'Tomaten gießen' );
		$this->add_edition( 'fr', 'French', false, array( 'locale' => 'en_US' ) );
		$this->add_edition( 'nl', 'Dutch', false, array( 'locale' => 'en_US' ) );

		$status = $this->status();

		$this->assertNull( $status['setup'], 'Once one other language is live, the checklist does not come back.' );
		$this->assertContains( 'not_checked', array_column( $status['attention'], 'kind' ), 'Needs attention shows while languages are hidden.' );

		// Agents read the hidden languages' progress from the coverage.
		$editions = array_unique( array_column( $this->data( $this->api( 'GET', '/coverage' ) )['items'], 'edition' ) );
		$this->assertSame( array( 'de', 'fr', 'nl' ), array_values( array_diff( $editions, array( 'en' ) ) ) );
	}

	public function test_step_two_stays_open_until_nothing_is_missing_and_go_live_is_available_from_the_first_page(): void {
		$posts = array();

		for ( $i = 1; $i <= 37; $i++ ) {
			$posts[] = $this->english_post( 'Garden note ' . $i );
		}

		$this->add_edition( 'de', 'German', false );
		$steps = $this->steps( $this->status() );

		$this->assertTrue( $steps['translate']['current'] );
		$this->assertTrue( $steps['translate']['available'] );
		$this->assertFalse( $steps['switcher']['available'], 'Nothing is published in German yet.' );
		$this->assertFalse( $steps['go_live']['available'] );

		$this->translate( $posts[0], 'de', 'Gartennotiz 1' );
		$steps = $this->steps( $this->status() );

		$this->assertFalse( $steps['translate']['done'], '1 of 38 is not done.' );
		$this->assertTrue( $steps['translate']['current'] );
		$this->assertStringStartsWith( '1 of 38 items is translated into German. 37 are missing, about ', $steps['translate']['text'] );
		$this->assertSame( 'Translate', $steps['translate']['action']['label'] );
		$this->assertSame( 'POST /jobs', $steps['translate']['action']['api'] );
		$this->assertTrue( $steps['go_live']['available'], 'Go live is available from the first published page.' );
		$this->assertTrue( $steps['switcher']['available'] );
		$this->assertFalse( $steps['go_live']['current'] );

		// Everything translated, the default category left in English on purpose: done.
		foreach ( array_slice( $posts, 1 ) as $index => $post ) {
			$this->translate( $post, 'de', 'Gartennotiz ' . ( $index + 2 ) );
		}

		$this->assertSame(
			200,
			$this->api(
				'POST',
				'/content/term/' . (int) get_option( 'default_category' ) . '/leave-untranslated',
				array(),
				array(
					'edition' => 'de',
					'left'    => true,
				)
			)->get_status()
		);
		$steps = $this->steps( $this->status() );

		$this->assertTrue( $steps['translate']['done'] );
		$this->assertSame( '37 of 37 items are translated into German. 1 stays in English on purpose.', $steps['translate']['text'] );
		$this->assertSame( 'Open Translations', $steps['translate']['action']['label'] );
		$this->assertTrue( $steps['switcher']['current'] );
	}

	public function test_translations_not_checked_yet_are_a_row_with_check_and_mark_all(): void {
		$source = $this->english_post( 'Watering tomatoes' );
		$other  = $this->english_post( 'Sowing beans' );
		$this->add_edition( 'de', 'German' );
		$this->translate( $source, 'de', 'Tomaten gießen' );
		$this->translate( $other, 'de', 'Bohnen säen' );

		$rows = array_values( array_filter( $this->status()['attention'], static fn ( array $row ): bool => 'not_checked' === $row['kind'] ) );

		$this->assertCount( 1, $rows );
		$this->assertSame( '2 German translations are not checked yet.', $rows[0]['sentence'] );
		$this->assertSame( 'de', $rows[0]['edition'] );
		$this->assertSame( 'Check them', $rows[0]['action']['label'] );
		$this->assertSame( 'GET /content?edition=de&status=unknown_baseline', $rows[0]['action']['api'] );
		$this->assertStringContainsString( 'page=sitechorus-translations&edition=de&status=unknown_baseline', $rows[0]['action']['url'] );
		$this->assertSame( 'Mark all as up to date', $rows[0]['secondary']['label'] );
		$this->assertStringContainsString( 'view=mark&all=not_checked&edition=de', $rows[0]['secondary']['url'] );

		// After an import from Polylang the row says where they came from.
		PolylangRecord::stored()->save( array( 'import_id' => '01JCXIMPORT000000000000000' ) );
		$rows = array_values( array_filter( $this->status()['attention'], static fn ( array $row ): bool => 'not_checked' === $row['kind'] ) );
		$this->assertSame( '2 German translations came from Polylang and are not checked yet.', $rows[0]['sentence'] );

		// Marking them all settles the row.
		$this->assertSame( 2, ( new \SiteChorus\Sync\TranslationActions() )->mark_all_not_checked( Actor::command_line(), 'de', false )['marked'] );
		$this->assertNotContains( 'not_checked', array_column( $this->status()['attention'], 'kind' ) );
	}

	public function test_a_hidden_language_with_drafts_is_not_ready_to_launch(): void {
		$source = $this->english_post( 'Watering tomatoes' );
		$this->add_edition( 'fr', 'French', false, array( 'locale' => 'en_US' ) );
		$this->translate( $source, 'fr', 'Arroser les tomates', 'draft' );
		$french_category = EditionContext::creating_in( 'fr', fn () => self::factory()->category->create( array( 'name' => 'Non classé' ) ) );
		( new TranslationGroups() )->link(
			Actor::system(),
			'term',
			array(
				array( 'id' => (int) get_option( 'default_category' ) ),
				array( 'id' => $french_category ),
			)
		);

		$this->assertNotContains( 'ready_to_launch', array_column( $this->status()['attention'], 'kind' ), 'Every item has a version, but one is a draft.' );
	}

	public function test_the_launch_preview_counts_drafts_apart_and_names_an_empty_language(): void {
		$tomatoes = $this->english_post( 'Watering tomatoes' );
		$beans    = $this->english_post( 'Sowing beans' );
		$this->add_edition( 'de', 'German', false );
		$this->translate( $tomatoes, 'de', 'Watering tomatoes', 'draft' );
		$this->translate( $beans, 'de', 'Sowing beans', 'pending' );

		$facts = $this->data( $this->api( 'POST', '/editions/de/launch', array( 'dry_run' => 'true' ) ) )['facts'];

		$this->assertSame( 3, $facts['total'] );
		$this->assertSame( 0, $facts['translated'], 'Visitors see no draft.' );
		$this->assertSame( 2, $facts['draft'], 'A pending translation is a draft too.' );
		$this->assertSame( 1, $facts['missing'] );
		$this->assertSame( 'Visitors will see 0 of 2 pages and posts in German. 2 are still drafts. They are left out of German pages.', $facts['sentences'][1] );
		$this->assertSame( 'Visitors would find nothing in German: no page or post is published there yet. Publish at least one translation first, or go live anyway.', $facts['sentences'][3], 'After the sentence about the default category, which has no German version.' );

		$this->translate( self::factory()->post->create( array( 'post_status' => 'publish' ) ), 'de', 'Bohnen säen' );
		$facts = $this->data( $this->api( 'POST', '/editions/de/launch', array( 'dry_run' => 'true' ) ) )['facts'];

		$this->assertSame( 1, $facts['translated'] );
		$this->assertSame( 'Visitors will see 1 of 3 pages and posts in German. 2 are still drafts. They are left out of German pages.', $facts['sentences'][1] );
		$this->assertStringNotContainsString( 'Visitors would find nothing', implode( ' ', $facts['sentences'] ) );
	}

	public function test_site_parts_are_not_counted_after_the_switcher_is_placed_in_the_header(): void {
		switch_theme( 'twentytwentyfive' );
		// WordPress registers the theme's patterns on `init`, which ran before the switch.
		_register_theme_block_patterns();
		$source = $this->english_post( 'Watering tomatoes' );
		$this->add_edition( 'de', 'German', false );
		$this->translate( $source, 'de', 'Tomaten gießen' );
		$german_category = EditionContext::creating_in( 'de', fn () => self::factory()->category->create( array( 'name' => 'Allgemein' ) ) );
		( new TranslationGroups() )->link(
			Actor::system(),
			'term',
			array(
				array( 'id' => (int) get_option( 'default_category' ) ),
				array( 'id' => $german_category ),
			)
		);

		$this->assertSame( 200, $this->api( 'POST', '/switcher/placements', array(), array( 'placement' => 'header' ) )->get_status() );
		Placements::forget();
		$parts = get_posts(
			array(
				'post_type'   => array( 'wp_template_part', 'wp_navigation' ),
				'post_status' => 'any',
				'numberposts' => -1,
				'fields'      => 'ids',
			)
		);
		$this->assertNotSame( array(), $parts, 'Placing the switcher saved the header as a site part.' );

		$coverage = $this->data( $this->api( 'GET', '/coverage' ) )['items'];
		$german   = array_values( array_filter( $coverage, static fn ( array $row ): bool => 'de' === $row['edition'] ) );
		$this->assertSame( array( 1, 1 ), array_column( $german, 'total' ), 'One post and one category; the header is not content.' );
		$this->assertSame( array( 0, 0 ), array_column( $german, 'missing' ) );

		$types = array_column( $this->data( $this->api( 'GET', '/coverage', array( 'by' => 'type' ) ) )['items'], 'type' );
		$this->assertNotContains( 'wp_template_part', $types );
		$this->assertNotContains( 'wp_navigation', $types );

		$status = $this->status();
		$this->assertTrue( $this->steps( $status )['translate']['done'] );
		$this->assertSame( '2 of 2 items are translated into German.', $this->steps( $status )['translate']['text'] );
		$this->assertSame( 1, $status['site']['content']['posts'] );
		$this->assertContains( 'ready_to_launch', array_column( $status['attention'], 'kind' ), 'Nothing is missing: the header does not count.' );

		$facts = $this->data( $this->api( 'POST', '/editions/de/launch', array( 'dry_run' => 'true' ) ) )['facts'];
		$this->assertSame( 2, $facts['total'] );
		$this->assertSame( 'All 2 items are translated.', $facts['sentences'][1] );

		// Lists keep site parts: Translations and the content list still show the header.
		$listed = $this->data(
			$this->api(
				'GET',
				'/content',
				array(
					'edition'   => 'de',
					'status'    => 'missing',
					'post_type' => 'wp_template_part',
				)
			)
		);
		$this->assertNotSame( array(), $listed['items'] );
	}

	public function test_one_language_files_warning_names_every_language(): void {
		$this->add_edition( 'fr', 'French', false, array( 'locale' => 'fr_FR' ) );
		$this->add_edition( 'nl', 'Dutch', false, array( 'locale' => 'nl_NL' ) );
		$this->add_edition( 'it', 'Italian', false, array( 'locale' => 'it_IT' ) );
		$this->let_the_admin_install_languages();

		$status   = $this->status();
		$warnings = array_values( array_filter( $status['warnings'], static fn ( array $warning ): bool => 'language_files' === $warning['kind'] ) );

		$this->assertCount( 1, $warnings );
		$this->assertSame( 'Language files for 3 languages are not installed. WordPress, your theme and plugins show English texts there.', $warnings[0]['sentence'] );
		$this->assertSame( array( 'fr', 'nl', 'it' ), $warnings[0]['editions'] );
		$this->assertNull( $warnings[0]['edition'] );

		if ( current_user_can( 'install_languages' ) ) {
			$this->assertSame( 'Install all', $warnings[0]['action']['label'] );
			$rows = array_values( array_filter( $status['attention'], static fn ( array $row ): bool => 'language_files' === $row['kind'] ) );
			$this->assertCount( 1, $rows, 'At most one attention row for language files.' );
			$this->assertSame( 'Language files for 3 languages are not installed.', $rows[0]['sentence'] );
		}
	}

	public function test_needs_attention_reads_any_number_of_failed_items_in_a_few_queries(): void {
		$measure = static function (): int {
			global $wpdb;

			wp_cache_flush();
			$before = $wpdb->num_queries;
			( new RunProblems() )->open();

			return $wpdb->num_queries - $before;
		};
		$run     = '01JD5A7K3Q8R2M4N6P8S0T2V4W';

		$this->insert_run( $run, 'done', array( 'de' ) );
		$this->insert_item( $run, $this->english_post( 'Bed 0' ), 'failed', 10 );
		$one = $measure();

		// A large run that failed, as when a source is out of credits: its row costs no more to read than one with one failed item.
		for ( $i = 1; $i <= 20; $i++ ) {
			$this->insert_item( $run, $this->english_post( 'Bed ' . $i ), 'failed', 10 );
		}

		$this->assertCount( 1, ( new RunProblems() )->open() );
		$this->assertLessThanOrEqual( $one + 1, $measure(), 'Failed items are read in a few queries, not one per item.' );
	}

	/**
	 * Store a run as the runner would leave it.
	 *
	 * @param string       $job_id   Run ID.
	 * @param string       $status   Status.
	 * @param list<string> $editions Editions.
	 * @param string|null  $started  Start time, now by default.
	 */
	private function insert_run( string $job_id, string $status, array $editions, ?string $started = null ): void {
		global $wpdb;

		$now = $started ?? gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Test fixture.
			( new JobsTable() )->name(),
			array(
				'job_id'      => $job_id,
				'status'      => $status,
				'source'      => 'manual',
				'editions'    => (string) wp_json_encode( $editions ),
				'selection'   => '{"all":true}',
				'estimate'    => (string) wp_json_encode(
					array(
						'words'               => 20,
						'segments'            => 2,
						'cost'                => null,
						'unit'                => '',
						'paid'                => false,
						'kept'                => 0,
						'posts'               => 2,
						'terms'               => 0,
						'items'               => array(
							'total'             => 2,
							'create'            => 2,
							'update'            => 0,
							'skipped'           => 0,
							'failed'            => 0,
							'left_outdated'     => 0,
							'kept_for_decision' => 0,
						),
						'skipped_unsupported' => 0,
						'sentence'            => '2 posts.',
					)
				),
				'created_at'  => $now,
				'started_at'  => $now,
				'finished_at' => in_array( $status, array( 'done', 'failed', 'cancelled' ), true ) ? $now : null,
				'updated_at'  => $now,
			)
		);
	}

	/**
	 * Store an item of a run.
	 *
	 * @param string      $job_id  Run ID.
	 * @param int         $post_id Source post.
	 * @param string      $status  Status.
	 * @param int         $words   Words.
	 * @param string|null $updated Time it last changed, now by default.
	 */
	private function insert_item( string $job_id, int $post_id, string $status, int $words, ?string $updated = null ): void {
		global $wpdb;

		static $count = 0;
		++$count;
		$now = $updated ?? gmdate( 'Y-m-d H:i:s' );

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Test fixture.
			( new JobItemsTable() )->name(),
			array(
				'item_id'     => substr( $job_id, 0, 20 ) . sprintf( '%06d', $count ),
				'job_id'      => $job_id,
				'source_post' => $post_id,
				'edition'     => 'de',
				'status'      => $status,
				'words'       => $words,
				'created_at'  => $now,
				'updated_at'  => $now,
			)
		);
	}
}
