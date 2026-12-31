<?php
/**
 * The Activity screen: sentences led by who did it, kind chips, filters,
 * details without secrets, the empty states and paging.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Admin;

use SiteChorus\Admin\ActivityScreen;
use SiteChorus\Admin\Menu;
use SiteChorus\Admin\Screens;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Tests\Support\EditionsTestCase;
use WPDieException;

final class ActivityScreenTest extends EditionsTestCase {

	private int $lena;

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German' );

		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', ( new ActivityLog() )->name() ) );

		$this->lena = self::factory()->user->create(
			array(
				'role'         => 'administrator',
				'display_name' => 'Lena Hartmann',
			)
		);
		$_GET       = array();
	}

	public function tear_down(): void {
		$_GET = array();

		parent::tear_down();
	}

	private function render( array $query = array(), int $user = 0 ): string {
		wp_set_current_user( 0 === $user ? $this->lena : $user );
		$_GET = $query + array( 'page' => Screens::ACTIVITY );
		ob_start();

		try {
			ActivityScreen::render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	private function text( string $html ): string {
		return (string) preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( str_replace( '><', '> <', $html ) ), ENT_QUOTES ) );
	}

	public function test_entries_start_with_who_did_it_and_carry_their_kind_and_details(): void {
		$log = new ActivityLog();
		$log->record( Actor::user( $this->lena ), 'edition_created', 'Added the language German (de). It is hidden until you make it live.', null, 'de', '', array( 'edition' => array( 'id' => 'de' ) ) );
		$log->record(
			Actor::client( $this->lena, 'sitechorus-cli', '01JC0000000000000000000000' ),
			'marked_up_to_date',
			'Marked post 41 as up to date.',
			ObjectRef::post( 41 ),
			'de',
			'01JD0000000000000000000000',
			array(
				'baseline' => 12,
				'token'    => 'never shown',
			)
		);
		$log->record( Actor::system(), 'index_rebuilt', 'Rebuilt the language index with 57 entries.' );
		$log->record( Actor::command_line(), 'settings_changed', 'Changed the settings: glossary.', null, '', '', array( 'fields' => array( 'glossary' ) ) );

		$html = $this->render();
		$text = $this->text( $html );

		$this->assertStringContainsString( 'Everything SiteChorus changed or was told to change, newest first.', $text );
		$this->assertStringContainsString( 'Lena Hartmann added the language German (de). It is hidden until you make it live.', $text );
		$this->assertStringContainsString( 'SiteChorus CLI marked post 41 as up to date.', $text, 'A tool is named for what it did.' );
		$this->assertStringContainsString( 'SiteChorus rebuilt the language index with 57 entries.', $text );
		$this->assertStringContainsString( 'WP-CLI changed the settings: glossary.', $text );
		$this->assertMatchesRegularExpression( '/<time class="sc-time" datetime="\d{4}-\d{2}-\d{2}T[^"]+Z" title="[^"]+">/', $html, 'The full date is in the title.' );
		$this->assertMatchesRegularExpression( '/<details class="sc-more sc-activity-details"><summary>Details<\/summary>/', $html, 'Details are closed.' );
		$this->assertStringContainsString( '<code>post:41</code>', $html );
		$this->assertStringContainsString( '<code>baseline</code>', $html );
		$this->assertStringNotContainsString( 'never shown', $html, 'Details never show anything named like a secret.' );
		$this->assertMatchesRegularExpression( '/sc-chip--idle">Languages</', $html );
		$this->assertMatchesRegularExpression( '/<nav class="sc-chips" aria-label="Filter by kind"><a href="[^"]+" aria-current="true">All<\/a>/', $html );
		$this->assertStringNotContainsString( 'button-primary', $html, 'Activity has no primary action.' );
		$this->assertStringNotContainsString( 'edition', strtolower( $this->text( (string) preg_replace( '/<details class="sc-more sc-activity-details">.*?<\/details>/s', '', $html ) ) ), 'Only the details show stored names.' );

		// Chips filter by kind; the other filters stay in their links.
		$runs = $this->render( array( 'kind' => 'settings' ) );
		$this->assertStringContainsString( 'WP-CLI changed the settings', $this->text( $runs ) );
		$this->assertStringNotContainsString( 'added the language', $this->text( $runs ) );
		$this->assertMatchesRegularExpression( '/kind=settings[^"]*" aria-current="true">Settings</', $runs );

		$by = $this->render( array( 'by' => 'tool:01JC0000000000000000000000' ) );
		$this->assertSame( 1, substr_count( $by, 'class="sc-activity-entry"' ) );
		$this->assertStringContainsString( 'value="tool:01JC0000000000000000000000" selected', $by );

		$about = $this->render(
			array(
				'object_kind' => 'post',
				'object_id'   => '41',
			)
		);
		$this->assertSame( 1, substr_count( $about, 'class="sc-activity-entry"' ) );
		$this->assertMatchesRegularExpression( '/<details class="sc-more" id="sitechorus-activity-more-filters"[^>]* open>/', $about, 'More filters stays open while one is set.' );
	}

	public function test_run_lines_name_the_source_link_the_run_and_automatic_updates_name_who_turned_them_on(): void {
		$log = new ActivityLog();
		$log->record( Actor::automatic( $this->lena ), 'run_started', 'Automatic update of "Contact" in German with UnSpar.', null, 'de', '', array( 'job' => '01JD5A7K3Q8R2M4N6P8S0T2V4W' ) );
		$log->record(
			Actor::automatic( $this->lena ),
			'run_finished',
			'UnSpar updated "Contact" in German. 310 words, 0 credits.',
			null,
			'de',
			'',
			array(
				'job'     => '01JD5A7K3Q8R2M4N6P8S0T2V4W',
				'subject' => 'source',
			)
		);

		$html = $this->render();
		$text = $this->text( $html );

		$this->assertStringContainsString( 'Automatic update of "Contact" in German with UnSpar (turned on by Lena Hartmann).', $text );
		$this->assertStringContainsString( 'UnSpar updated "Contact" in German. 310 words, 0 credits.', $text );
		$this->assertStringNotContainsString( 'Lena Hartmann UnSpar', $text );
		$this->assertSame( 2, substr_count( $html, 'data-sitechorus-activity-run' ), 'Each run line leads to the run.' );
		$this->assertMatchesRegularExpression( '/href="[^"]*page=sitechorus-jobs[^"]*job=01JD5A7K3Q8R2M4N6P8S0T2V4W" data-sitechorus-activity-run>Open the run</', $html );
	}

	public function test_dates_include_the_whole_last_day_and_wrong_values_are_marked(): void {
		global $wpdb;

		$log = new ActivityLog();

		foreach ( array( '2026-11-01 08:00:00', '2026-11-03 23:30:00', '2026-11-04 00:10:00' ) as $index => $time ) {
			$id = $log->record( Actor::user( $this->lena ), 'edition_updated', 'Changed German ' . $index . '.', null, 'de' );
			$wpdb->update( $log->name(), array( 'created_at' => $time ), array( 'activity_id' => $id ) );
		}

		$text = $this->text(
			$this->render(
				array(
					'from' => '2026-11-02',
					'to'   => '2026-11-03',
				)
			)
		);
		$this->assertStringContainsString( 'changed German 1.', $text );
		$this->assertStringNotContainsString( 'changed German 0.', $text );
		$this->assertStringNotContainsString( 'changed German 2.', $text );

		$html = $this->render( array( 'from' => 'last week' ) );
		$this->assertMatchesRegularExpression( '/id="sitechorus-from"[^>]*aria-invalid="true"/', $html );
		$this->assertStringContainsString( 'Use a date such as 2026-11-10', $html );
	}

	public function test_dates_are_the_days_of_the_sites_time_zone(): void {
		global $wpdb;

		update_option( 'timezone_string', 'Europe/Berlin' );
		$log = new ActivityLog();

		// 23:30 UTC on 3 November is 00:30 on 4 November in Berlin, as the row shows it.
		$id = $log->record( Actor::user( $this->lena ), 'edition_updated', 'Changed German late.', null, 'de' );
		$wpdb->update( $log->name(), array( 'created_at' => '2026-11-03 23:30:00' ), array( 'activity_id' => $id ) );

		$this->assertStringContainsString( 'changed German late.', $this->text( $this->render( array( 'from' => '2026-11-04' ) ) ) );
		$this->assertStringContainsString( 'changed German late.', $this->text( $this->render( array( 'to' => '2026-11-04' ) ) ) );
		$this->assertStringNotContainsString( 'changed German late.', $this->text( $this->render( array( 'to' => '2026-11-03' ) ) ) );
		$this->assertStringNotContainsString( 'changed German late.', $this->text( $this->render( array( 'from' => '2026-11-05' ) ) ) );
	}

	public function test_the_empty_states_and_older_pages(): void {
		$this->assertStringContainsString( 'Nothing yet Changes to languages and translations show up here.', $this->text( $this->render() ) );

		$log = new ActivityLog();

		for ( $index = 1; $index <= ActivityScreen::PAGE_SIZE + 3; $index++ ) {
			$log->record( Actor::user( $this->lena ), 'run_started', 'Started run ' . $index . '.', null, 'de' );
		}

		$first = $this->render();
		$this->assertSame( ActivityScreen::PAGE_SIZE, substr_count( $first, 'class="sc-activity-entry"' ) );
		$this->assertMatchesRegularExpression( '/href="([^"]*older=\d+[^"]*)">Older</', $first );
		preg_match( '/href="[^"]*older=(\d+)[^"]*">Older</', $first, $found );

		$older = $this->render( array( 'older' => $found[1] ) );
		$this->assertSame( 3, substr_count( $older, 'class="sc-activity-entry"' ) );
		$this->assertStringContainsString( 'started run 1.', $this->text( $older ) );
		$this->assertStringContainsString( '>Newest<', $older );
		$this->assertStringNotContainsString( '>Older<', $older );

		$none = $this->text( $this->render( array( 'kind' => 'tools' ) ) );
		$this->assertStringContainsString( 'Nothing matches these filters', $none );
		$this->assertStringContainsString( 'Show all', $none );
	}

	public function test_only_people_who_manage_see_activity(): void {
		global $submenu;

		$translator = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->assertTrue( user_can( $translator, Capabilities::TRANSLATE ) );

		try {
			$this->render( array(), $translator );
			$this->fail( 'People who only translate may not open Activity.' );
		} catch ( WPDieException $refused ) {
			$this->assertStringContainsString( 'permission', $refused->getMessage() );
		}

		wp_set_current_user( $translator );
		set_current_screen( 'dashboard' );
		$before  = $submenu;
		$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The menu is built again for this person.
		Menu::register();

		$entries = array_column( $submenu[ Screens::OVERVIEW ], 2 );
		$submenu = $before; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Put back for the tests that follow.
		$this->assertNotContains( Screens::ACTIVITY, $entries );
		$this->assertContains( Screens::SETTINGS, $entries, 'Settings opens for their own connected tools.' );
	}
}
