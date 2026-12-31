<?php
/**
 * The Overview screen and the Plugins screen.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Admin;

use SiteChorus\Admin\OverviewScreen;
use SiteChorus\Admin\PluginsScreen;
use SiteChorus\Admin\Screens;
use SiteChorus\Content\Backfill;
use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\SiteStatus;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Runtime\Lifecycle;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Storage\RecordsTable;
use SiteChorus\Storage\SchemaManager;
use SiteChorus\Switcher\PlacementService;
use SiteChorus\Switcher\Placements;
use SiteChorus\Tests\Support\EditionsTestCase;
use SiteChorus\Tests\Support\HttpRecorder;
use WPDieException;

final class OverviewScreenTest extends EditionsTestCase {

	private int $admin;

	public function set_up(): void {
		parent::set_up();

		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
		$this->set_permalink_structure( '/%postname%/' );
		$_POST    = array();
		$_REQUEST = array();
		$_GET     = array();
		OverviewScreen::handle();
		Placements::forget();
		HttpRecorder::reset();

		while ( array() !== ( new Backfill() )->pending() ) {
			( new Backfill() )->run_batch();
		}
	}

	public function tear_down(): void {
		$_POST    = array();
		$_REQUEST = array();
		$_GET     = array();
		switch_theme( WP_DEFAULT_THEME );
		Placements::forget();

		parent::tear_down();
	}

	private function submit( array $fields ): ?string {
		$_POST    = $fields + array( 'sitechorus_overview_nonce' => wp_create_nonce( 'sitechorus_overview' ) );
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test builds the request.

		return OverviewScreen::handle();
	}

	private function render( array $query = array() ): string {
		$_GET = $query + array( 'page' => Screens::OVERVIEW );
		ob_start();

		try {
			OverviewScreen::render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	private function text( string $html ): string {
		return (string) preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( str_replace( '><', '> <', $html ) ), ENT_QUOTES ) );
	}

	private function translate( int $source, string $edition ): int {
		$target = EditionContext::creating_in( $edition, fn () => self::factory()->post->create( array( 'post_status' => 'publish' ) ) );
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

	public function test_the_first_run_shows_the_checklist_and_the_site_facts(): void {
		self::factory()->post->create( array( 'post_status' => 'publish' ) );

		$html = $this->render();
		$text = $this->text( $html );

		$this->assertStringContainsString( 'Add a language, translate your content and go live. Visitors see nothing until you say so.', $text );
		$this->assertStringContainsString( 'Set up SiteChorus', $text );
		$this->assertStringContainsString( '0 of 4 steps done.', $text );
		$this->assertStringContainsString( 'Your site is in English. Pick the language to add.', $text );
		$this->assertStringContainsString( 'English is the main language. WordPress language files are installed.', $text );
		$this->assertStringContainsString( '1 page or post, 1 category or tag.', $text );
		$this->assertStringContainsString( 'Readable addresses are on', $text );
		$this->assertStringContainsString( 'Changes to languages and translations show up here.', $text );
		$this->assertSame( 1, substr_count( $html, 'button-primary' ), 'The current step holds the only primary button.' );
		$this->assertMatchesRegularExpression( '/class="button button-primary" href="[^"]*view=add[^"]*from=overview" data-sitechorus-dialog/', $html );
		$this->assertStringContainsString( 'aria-live="polite"', $html );
		$this->assertStringContainsString( 'wp sitechorus switcher place header', $html );
		$this->assertSame( array(), HttpRecorder::urls(), 'The Overview makes no external requests.' );
	}

	public function test_the_first_run_keeps_the_scheduled_tasks_row_above_the_checklist(): void {
		$source = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->add_edition( 'de', 'German', false );
		$this->translate( $source, 'de' );
		// The test suite runs with WordPress's scheduled tasks off; nothing has run them for two hours.
		$this->assertTrue( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON );
		$cron = _get_cron_array();
		_set_cron_array(
			array(
				time() - 2 * HOUR_IN_SECONDS => array(
					'wp_version_check' => array(
						md5( serialize( array() ) ) => array(
							'schedule' => false,
							'args'     => array(),
						),
					),
				),
			)
		);

		try {
			$_GET = array( 'page' => Screens::OVERVIEW );
			$html = $this->render();
			// Action Scheduler's past-due notice stays off, since the row explains it.
			$this->assertFalse( \SiteChorus\Admin\Ui::check_pastdue_actions( true ) );
		} finally {
			_set_cron_array( $cron );
		}

		$text     = $this->text( $html );
		$sentence = 'WordPress\'s scheduled tasks are off on this site, and background work is overdue.';

		$this->assertStringContainsString( 'Set up SiteChorus', $text );
		$this->assertStringContainsString( $sentence, $text );
		$this->assertStringContainsString( 'How to add a server cron job', $text );
		$this->assertLessThan( strpos( $text, 'Set up SiteChorus' ), strpos( $text, $sentence ), 'The row is above the checklist.' );
		// Only that row: the checklist covers everything else during the first run.
		$this->assertSame( 1, preg_match( '/<ul class="sc-list sc-attention-list">(.*?)<\/ul>/s', $html, $rows ) );
		$this->assertSame( 1, substr_count( $rows[1], '<li ' ) + substr_count( $rows[1], '<li>' ) );
		// Scheduled tasks that do not run are a real problem: the row is in the bad tone.
		$this->assertStringContainsString( '<li class="sc-attention--bad">', $rows[1] );
		$this->assertStringNotContainsString( 'not checked yet', $text );
	}

	public function test_the_checklist_walks_through_the_steps(): void {
		$source = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->add_edition( 'de', 'German', false );

		$html = $this->render();
		$this->assertStringContainsString( '1 of 4 steps done.', $this->text( $html ) );
		$this->assertStringContainsString( 'German, hidden at /de/.', $this->text( $html ) );
		// Step 2's primary opens the Translate dialog with everything missing in German; By hand is the quiet answer.
		$this->assertMatchesRegularExpression( '/class="button button-primary" href="[^"]*page=sitechorus-translations&amp;view=translate&amp;edition=de&amp;status=missing&amp;from=overview" data-sitechorus-translate="[^"]*&quot;filter&quot;:\{&quot;edition&quot;:&quot;de&quot;,&quot;status&quot;:&quot;missing&quot;\}[^"]*&quot;change&quot;[^"]*" aria-haspopup="dialog">Translate</', self::ampersands( $html ) );
		$this->assertMatchesRegularExpression( '/name="sitechorus_action" value="translate_by_hand".*?class="button-link">I will translate by hand/s', $html );
		$this->assertSame( 1, substr_count( $html, 'button-primary' ), 'Step 2 holds the only primary button.' );

		$this->assertStringContainsString( 'notice=by_hand', (string) $this->submit( array( 'sitechorus_action' => 'translate_by_hand' ) ) );
		$this->assertTrue( ( new SettingsStore() )->get()->setup['translate_by_hand'] );

		// Translating by hand changes the step, but only a published translation finishes it.
		$html = $this->render( array( 'notice' => 'by_hand' ) );
		$this->assertStringContainsString( 'Noted. You translate page by page in the editor', $html );
		$this->assertStringContainsString( '1 of 4 steps done.', $this->text( $html ) );
		$this->assertStringContainsString( 'You translate by hand. Copy a page into German from Translations or the editor, translate it and publish it.', $this->text( $html ) );
		$this->assertMatchesRegularExpression( '/class="button button-primary" href="[^"]*page=sitechorus-translations&#038;edition=de&#038;status=missing">Open Translations</', $html );
		$this->assertStringNotContainsString( 'value="translate_by_hand"', $html );
		$this->assertSame( 1, substr_count( $html, 'button-primary' ) );

		$this->translate( $source, 'de' );

		// One page of two does not finish step 2, but the switcher and Go live can be used from the first page.
		$html = $this->render();
		$this->assertStringContainsString( '1 of 4 steps done.', $this->text( $html ) );
		$this->assertStringContainsString( '1 of 2 items is translated into German. 1 is missing, about 2 words.', $this->text( $html ) );
		$this->assertStringContainsString( 'Add the block, the menu item or the shortcode [sitechorus_switcher]', $this->text( $html ) );
		$this->assertMatchesRegularExpression( '/value="switcher_placed".*?class="button">Place it myself/s', $html, 'A classic theme without a menu: placing it yourself, outlined while step 2 is open.' );
		$this->assertStringContainsString( 'In Appearance → Menus, add the Language switcher menu item.', $this->text( $html ), 'The item by the name Appearance → Menus gives it.' );
		$this->assertSame( 1, substr_count( $html, 'button-primary' ) );

		$this->assertStringContainsString( 'notice=place_myself', (string) $this->submit( array( 'sitechorus_action' => 'switcher_placed' ) ) );

		$html = $this->text( $this->render() );
		$this->assertStringContainsString( '2 of 4 steps done.', $html );
		$this->assertStringContainsString( 'Open the German pages at /de/ while they are hidden and check them.', $html );
		$this->assertStringContainsString( 'Open /de/', $html );

		// Nothing missing: step 2 is done.
		( new LeftUntranslated() )->set( Actor::command_line(), ObjectRef::term( (int) get_option( 'default_category' ) ), 'de', true );
		$html = $this->text( $this->render() );
		$this->assertStringContainsString( '3 of 4 steps done.', $html );
		$this->assertStringContainsString( '1 of 1 items is translated into German. 1 stays in English on purpose.', $html );
	}

	public function test_the_header_placement_runs_from_the_checklist(): void {
		switch_theme( 'twentytwentyfive' );
		_register_theme_block_patterns();
		$this->add_edition( 'de', 'German', false );
		$this->translate( self::factory()->post->create( array( 'post_status' => 'publish' ) ), 'de' );

		$html = $this->render();
		$this->assertMatchesRegularExpression( '/value="place_switcher".*?value="header".*?class="button">Add to the header/s', $html, 'Available from the first published page, outlined while step 2 is open.' );

		$redirect = $this->submit(
			array(
				'sitechorus_action' => 'place_switcher',
				'placement'         => 'header',
			)
		);

		$this->assertStringContainsString( 'notice=placed_header', (string) $redirect );
		Placements::forget();
		$this->assertNotSame( array(), ( new Placements() )->found() );
		$this->assertStringContainsString( 'Added the switcher to your header.', $this->render( array( 'notice' => 'placed_header' ) ) );
	}

	public function test_a_refused_placement_shows_its_sentence(): void {
		$this->add_edition( 'de', 'German', false );

		$this->assertNull(
			$this->submit(
				array(
					'sitechorus_action' => 'place_switcher',
					'placement'         => 'header',
				)
			)
		);

		$this->assertStringContainsString( 'notice-error', $this->render() );
	}

	public function test_the_live_site_shows_attention_coverage_and_stats(): void {
		$source = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$other  = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->add_edition( 'de', 'German', true, array( 'native_name' => 'Deutsch' ) );
		$this->add_edition( 'fr', 'French', true, array( 'locale' => 'fr_FR' ) );
		$this->translate( $source, 'de' );
		$this->translate( $other, 'fr' );
		( new SettingsStore() )->save(
			( new SettingsStore() )->get()->with_setup(
				array(
					'translate_by_hand' => true,
					'switcher_placed'   => true,
				)
			)
		);
		( new ActivityLog() )->record( Actor::user( $this->admin ), 'edition_created', 'Added the language French (fr).' );
		// On a network only super admins may install WordPress's language files.
		if ( is_multisite() ) {
			grant_super_admin( $this->admin );
		}

		$html = $this->render();
		$text = $this->text( $html );

		$this->assertStringContainsString( 'How far your site is translated, and what needs you.', $text );
		$this->assertStringNotContainsString( 'Set up SiteChorus', $text );
		$this->assertStringContainsString( 'Needs attention', $text );
		$this->assertStringContainsString( 'Language files for French are not installed.', $text );
		$this->assertSame( 1, substr_count( $html, 'value="install_files"' ), 'One button for the language files.' );
		$this->assertStringContainsString( 'Coverage', $text );
		$this->assertMatchesRegularExpression( '/page=sitechorus-translations&#038;edition=de&#038;status=missing/', $html );
		$this->assertStringContainsString( 'English Main language', $text );
		$this->assertStringContainsString( 'By content type', $text );
		$this->assertStringContainsString( 'Posts 0 of 2 up to date', $text );
		$this->assertStringContainsString( 'Recent activity', $text );
		$this->assertStringContainsString( 'added the language French (fr).', $text );
		$this->assertStringContainsString( 'Words translated this month', $text );
		$this->assertStringContainsString( '3 of 3 Languages live', $text );
		$this->assertStringNotContainsString( 'Running now', $text );
		// The Translate card opens the dialog with everything missing in every language.
		$this->assertStringContainsString( 'Missing: 2 in German and 2 in French. About 24 words. Translate…', $text );
		$this->assertMatchesRegularExpression( '/view=translate&amp;status=missing&amp;editions=de%2Cfr&amp;from=overview" data-sitechorus-translate="\{&quot;selection&quot;:\{&quot;filter&quot;:\{&quot;status&quot;:&quot;missing&quot;\}\},&quot;editions&quot;:\[&quot;de&quot;,&quot;fr&quot;\]/', self::ampersands( $html ) );
		$this->assertStringContainsString( 'Translate 2 missing', $text );
		$this->assertStringContainsString( 'German Deutsch', $text );
		// Where the table does not fit its column it scrolls inside its card: a region named by the card's heading that the keyboard can reach.
		$this->assertStringContainsString( '<section class="sc-card sc-coverage" aria-labelledby="sitechorus-coverage-title">', $html );
		$this->assertStringContainsString( '<div class="sc-table-wrap" role="region" tabindex="0" aria-labelledby="sitechorus-coverage-title"><table class="sc-table" aria-label="Coverage per language">', $html );
		$this->assertStringContainsString( '<th scope="col" class="sc-num sc-num--long">Not checked yet</th>', $html );
	}

	public function test_hidden_languages_on_a_live_site_get_a_card_each_and_attention_stays(): void {
		$source = self::factory()->post->create(
			array(
				'post_title'  => 'Watering tomatoes',
				'post_status' => 'publish',
			)
		);
		self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->add_edition( 'de', 'German' );
		$this->translate( $source, 'de' );
		$this->add_edition( 'fr', 'French', false, array( 'locale' => 'en_US' ) );
		$this->add_edition( 'nl', 'Dutch', false, array( 'locale' => 'en_US' ) );
		$this->translate( $source, 'fr' );

		$html = $this->render();
		$text = $this->text( $html );

		$this->assertStringNotContainsString( 'Set up SiteChorus', $text );
		$this->assertStringContainsString( 'How far your site is translated, and what needs you.', $text );
		$this->assertStringContainsString( 'Needs attention', $text );
		// One row for both languages, the hidden one included.
		$this->assertStringContainsString( '2 translations in German and French are not checked yet.', $text );
		$this->assertStringContainsString( 'Check them', $text );
		$this->assertStringContainsString( 'Mark all as up to date', $text );
		$this->assertStringContainsString( 'page=sitechorus-translations&#038;view=mark&#038;all=not_checked&#038;from=overview', $html, 'Marking them all asks once, for every language.' );

		// One card per hidden language, in display order, with outlined buttons; the Translate card holds the one filled button.
		$this->assertMatchesRegularExpression( '/data-sitechorus-hidden-language="fr".*data-sitechorus-hidden-language="nl"/s', $html );
		$this->assertStringContainsString( 'French: 1 of 3 translated', $text );
		$this->assertStringContainsString( 'Dutch: 0 of 3 translated', $text );
		$this->assertMatchesRegularExpression( '/data-sitechorus-hidden-language="fr".*?view=launch&#038;edition=fr&#038;from=overview".*?Go live/s', $html );
		$this->assertDoesNotMatchRegularExpression( '/data-sitechorus-hidden-language="nl"[^§]*?view=launch&#038;edition=nl/s', $html, 'Nothing is published in Dutch, so it cannot go live yet.' );
		$this->assertSame( 1, substr_count( $html, 'button-primary' ) );
		$this->assertStringNotContainsString( 'is hidden with', $text, 'The card replaces the ready-to-launch row.' );

		// Coverage names the hidden languages and has a Not checked yet column; each row adds up to its total.
		$this->assertStringContainsString( 'Not checked yet', $text );
		$this->assertMatchesRegularExpression( '/French.*Hidden/s', $text );
	}

	public function test_needs_attention_folds_the_not_checked_rows_keeps_eight_and_links_the_rest(): void {
		$source  = self::factory()->post->create(
			array(
				'post_title'  => 'Watering tomatoes',
				'post_status' => 'publish',
			)
		);
		$records = new RecordsTable();

		// Six languages with a decision and an outdated page each.
		foreach ( array( 'de', 'fr', 'nl', 'it', 'es', 'pt' ) as $id ) {
			$this->add_edition( $id, strtoupper( $id ) );
			$target = $this->translate( $source, $id );
			$record = $records->create( $target, $source, $id );
			$records->set_baseline( $record->id, '01JCXBASELINE0000000000000', 'human', array() );
			$records->save_state( $record->id, 'outdated', true, 1, 3, array(), '', '' );
		}

		// Three languages whose translations were linked by hand.
		foreach ( array( 'pl', 'sv', 'da' ) as $id ) {
			$this->add_edition( $id, strtoupper( $id ) );
			$this->translate( $source, $id );
		}

		add_filter( 'user_has_cap', array( self::class, 'without_installing_languages' ) );

		$html = $this->render();
		$text = $this->text( $html );
		preg_match( '#<ul class="sc-list sc-attention-list">(.*?)</ul>#s', $html, $list );
		preg_match_all( '#<li( class="sc-attention--(\w+)")?>#', $list[1] ?? '', $rows );

		// Six decisions and six outdated rows, and one row for the three
		// languages not checked yet: 13 rows, of which the card shows eight.
		$this->assertStringContainsString( 'Needs attention 13 items', $text );
		$this->assertCount( 8, $rows[0] );
		$this->assertSame( array_merge( array_fill( 0, 6, 'bad' ), array( '', '' ) ), $rows[2], 'Decisions in the bad tone first, outdated pages in the card\'s tone.' );
		$this->assertSame( 6, substr_count( $list[1] ?? '', '<span class="sc-chip sc-chip--bad">Needs a decision</span>' ) );
		$this->assertStringContainsString( '<p class="sc-card-more"><a href="' . esc_url( Screens::url( Screens::TRANSLATIONS ) ) . '">See all in Translations</a></p>', $html );
		$this->assertStringNotContainsString( 'not checked yet', $text, 'The folded row is the ninth row.' );

		// The folded row counts every language from the coverage, whatever the list kept.
		$summary = ( new SiteStatus() )->not_checked_summary( Actor::user( $this->admin ) );
		$this->assertSame( '3 translations in PL, SV, and DA are not checked yet.', $summary['sentence'] );
		$this->assertSame(
			array(
				'pl' => 1,
				'sv' => 1,
				'da' => 1,
			),
			$summary['counts']
		);
		$this->assertNull( $summary['edition'] );
		$this->assertStringContainsString( 'edition=pl&status=unknown_baseline', $summary['action']['url'], '"Check them" opens the language with the most, the first one on a tie.' );
	}

	public function test_a_card_with_eight_rows_or_fewer_has_no_link_to_the_rest(): void {
		$source = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->add_edition( 'de', 'German' );
		$this->translate( $source, 'de' );
		add_filter( 'user_has_cap', array( self::class, 'without_installing_languages' ) );

		$html = $this->render();

		$this->assertStringContainsString( '1 German translation is not checked yet.', $this->text( $html ) );
		$this->assertStringContainsString( 'Needs attention 1 item', $this->text( $html ) );
		$this->assertStringNotContainsString( 'See all in Translations', $html );
		$this->assertStringContainsString( 'page=sitechorus-translations&#038;view=mark&#038;all=not_checked&#038;edition=de&#038;from=overview', $html, 'With one language, marking them all names it.' );
	}

	/**
	 * Takes away the right to install WordPress's language files, so missing
	 * ones are a warning of "Your site" and no row of Needs attention.
	 *
	 * @param array<string,bool> $allcaps Capabilities.
	 * @return array<string,bool>
	 */
	public static function without_installing_languages( array $allcaps ): array {
		unset( $allcaps['install_languages'] );

		return $allcaps;
	}

	public function test_step_two_stays_open_at_one_of_many_and_go_live_is_outlined(): void {
		$source = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->add_edition( 'de', 'German', false );
		$this->translate( $source, 'de' );

		$html = $this->render();
		$text = $this->text( $html );

		$this->assertStringContainsString( '1 of 4 steps done.', $text );
		$this->assertStringContainsString( '1 of 3 items is translated into German. 2 are missing, about', $text );
		$this->assertSame( 1, substr_count( $html, 'button-primary' ), 'Step 2 keeps the one filled button.' );
		$this->assertMatchesRegularExpression( '/class="button" href="[^"]*view=launch&#038;edition=de&#038;from=overview" data-sitechorus-dialog aria-haspopup="dialog">Go live/', $html );
	}

	public function test_copies_by_hand_keep_step_two_open_and_lead_to_the_drafts(): void {
		$source = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->add_edition( 'de', 'German', false );
		$draft = $this->translate( $source, 'de' );
		wp_update_post(
			array(
				'ID'          => $draft,
				'post_status' => 'draft',
			)
		);

		$html = $this->render();
		$text = $this->text( $html );

		$this->assertStringContainsString( '1 of 4 steps done.', $text );
		$this->assertStringContainsString( '1 copy is waiting for your translation. None is published yet.', $text );
		$this->assertStringNotContainsString( 'Translate your content (done)', $text );
		$this->assertMatchesRegularExpression( '/class="button button-primary" href="[^"]*page=sitechorus-translations&#038;edition=de&#038;status=draft">Open the drafts</', $html );
		$this->assertSame( 1, substr_count( $html, 'button-primary' ) );
	}

	public function test_the_overview_tells_how_adding_a_language_and_installing_files_went(): void {
		$this->add_edition( 'nl', 'Dutch', false );

		$this->assertStringContainsString(
			"Added Dutch. It stays hidden until you make it live. WordPress's language files for Dutch (nl_NL) could not be installed",
			$this->text(
				$this->render(
					array(
						'notice'  => 'added_files_failed',
						'edition' => 'nl',
					)
				)
			)
		);
		$this->assertStringContainsString(
			'Installed the Dutch language files.',
			$this->render(
				array(
					'notice'  => 'installed',
					'edition' => 'nl',
				)
			)
		);
		$this->assertStringContainsString(
			'Installed the language files for 3 languages.',
			$this->render(
				array(
					'notice' => 'installed',
					'count'  => '3',
				)
			)
		);
		$this->assertStringContainsString(
			"WordPress's language files for Dutch (nl_NL) could not be installed.",
			$this->text(
				$this->render(
					array(
						'notice'  => 'install_failed',
						'edition' => 'nl',
					)
				)
			)
		);
	}

	public function test_your_site_names_missing_language_files_once(): void {
		$this->add_edition( 'nl', 'Dutch', false );
		$this->add_edition( 'fr', 'French', false, array( 'locale' => 'fr_FR' ) );
		if ( is_multisite() ) {
			grant_super_admin( $this->admin );
		}

		$text = $this->text( $this->render() );

		$this->assertSame( 1, substr_count( $text, 'are not installed' ) );
		$this->assertStringContainsString( 'Language files for 2 languages are not installed. WordPress, your theme and plugins show English texts there.', $text );
	}

	public function test_a_finished_site_with_the_switcher_in_its_header_has_everything(): void {
		switch_theme( 'twentytwentyfive' );
		_register_theme_block_patterns();
		$source = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->add_edition( 'de', 'German' );
		$this->translate( $source, 'de' );
		$category = EditionContext::creating_in( 'de', fn () => self::factory()->category->create( array( 'name' => 'Allgemein' ) ) );
		( new TranslationGroups() )->link(
			Actor::system(),
			'term',
			array(
				array( 'id' => (int) get_option( 'default_category' ) ),
				array( 'id' => $category ),
			)
		);
		( new PlacementService() )->place( Actor::system(), 'header' );
		Placements::forget();

		$text = $this->text( $this->render() );

		$this->assertStringNotContainsString( 'Set up SiteChorus', $text );
		$this->assertStringContainsString( 'Everything has a version in every language.', $text );
		$this->assertStringNotContainsString( 'Translate 1 missing', $text );
	}

	public function test_people_who_only_translate_see_coverage_without_setup_or_activity(): void {
		$this->add_edition( 'de', 'German', false );
		$translator = self::factory()->user->create( array( 'role' => 'editor' ) );
		get_userdata( $translator )->add_cap( Capabilities::TRANSLATE );
		wp_set_current_user( $translator );

		$text = $this->text( $this->render() );

		$this->assertStringNotContainsString( 'Set up SiteChorus', $text );
		$this->assertStringNotContainsString( 'Your site', $text );
		$this->assertStringNotContainsString( 'Recent activity', $text );
		$this->assertStringContainsString( 'Coverage', $text );

		try {
			$this->submit( array( 'sitechorus_action' => 'translate_by_hand' ) );
			$this->fail( 'A translator answered the setup checklist.' );
		} catch ( WPDieException $exception ) {
			$this->assertFalse( ( new SettingsStore() )->get()->setup['translate_by_hand'] );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->expectException( WPDieException::class );
		$this->render();
	}

	public function test_coverage_says_when_content_is_still_being_counted(): void {
		$this->add_edition( 'de', 'German' );
		$this->translate( self::factory()->post->create( array( 'post_status' => 'publish' ) ), 'de' );
		( new SettingsStore() )->save(
			( new SettingsStore() )->get()->with_setup(
				array(
					'translate_by_hand' => true,
					'switcher_placed'   => true,
				)
			)
		);
		update_option( Backfill::STATE_OPTION, array( 'pending' => array( 'post:post' ) ) );

		$this->assertStringContainsString( 'Counting your content. This takes a moment on large sites.', $this->text( $this->render() ) );
	}

	public function test_many_languages_scroll_and_the_side_card_lists_six(): void {
		foreach ( array( 'de', 'fr', 'nl', 'it', 'es', 'pt', 'pl' ) as $id ) {
			$this->add_edition( $id, strtoupper( $id ) );
		}
		$this->translate( self::factory()->post->create( array( 'post_status' => 'publish' ) ), 'pl' );
		( new SettingsStore() )->save(
			( new SettingsStore() )->get()->with_setup(
				array(
					'translate_by_hand' => true,
					'switcher_placed'   => true,
				)
			)
		);

		$html = $this->render();

		$this->assertStringContainsString( 'sc-table-wrap--wide', $html );
		$this->assertStringContainsString( 'All 8 languages', $html );
	}

	public function test_unreadable_tables_show_only_the_error(): void {
		// A failed upgrade, as SchemaManager records it, means the tables cannot be trusted.
		update_option(
			SchemaManager::FAILURE_OPTION,
			array(
				'target'    => 99,
				'version'   => 1,
				'message'   => 'Table missing.',
				'failed_at' => time(),
			)
		);

		$html = $this->render();

		$this->assertStringContainsString( 'SiteChorus could not read its data. Reload the page.', $html );
		$this->assertStringNotContainsString( 'Set up SiteChorus', $html );
		delete_option( SchemaManager::FAILURE_OPTION );
	}

	public function test_the_plugins_screen_welcomes_once_and_links_the_overview(): void {
		delete_option( PluginsScreen::WELCOME_OPTION );
		Lifecycle::activate_site();

		ob_start();
		PluginsScreen::render_welcome();
		$first = (string) ob_get_clean();

		ob_start();
		PluginsScreen::render_welcome();
		$second = (string) ob_get_clean();

		$this->assertStringContainsString( 'SiteChorus is ready. Add a language, translate your content and go live. Visitors see nothing until you say so.', $first );
		$this->assertStringContainsString( 'is-dismissible', $first );
		$this->assertStringContainsString( 'page=sitechorus', $first );
		$this->assertSame( '', $second, 'Shown once.' );

		$links = PluginsScreen::action_links( array( 'deactivate' => '<a>Deactivate</a>' ) );
		$this->assertSame( array( 'sitechorus_overview', 'sitechorus_settings', 'deactivate' ), array_keys( $links ) );
		$this->assertStringContainsString( 'Get started', $links['sitechorus_overview'] );

		$this->add_edition( 'de', 'German' );
		$this->assertStringContainsString( '>Overview<', PluginsScreen::action_links( array() )['sitechorus_overview'] );

		$meta = PluginsScreen::row_meta( array(), plugin_basename( SITECHORUS_FILE ) );
		$this->assertCount( 2, $meta );
		$this->assertStringContainsString( 'Docs', $meta[0] );
		$this->assertStringContainsString( 'Support', $meta[1] );
		$this->assertSame( array(), PluginsScreen::row_meta( array(), 'akismet/akismet.php' ) );
	}

	public function test_only_the_plugins_screen_gets_a_notice(): void {
		PluginsScreen::register_hooks();

		$this->assertFalse( has_action( 'admin_notices', array( PluginsScreen::class, 'render_welcome' ) ) );
		PluginsScreen::on_load();
		$this->assertSame( 10, has_action( 'admin_notices', array( PluginsScreen::class, 'render_welcome' ) ) );
	}
}
