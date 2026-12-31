<?php
/**
 * The Overview card and the import page on the Polylang fixture site.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Admin;

use SiteChorus\Admin\OverviewScreen;
use SiteChorus\Admin\PluginsScreen;
use SiteChorus\Admin\PolylangImportScreen;
use SiteChorus\Admin\Screens;
use SiteChorus\Import\Polylang\ImportRecords;
use SiteChorus\Import\Polylang\ImportRunner;
use SiteChorus\Import\Polylang\ImportService;
use SiteChorus\Import\Polylang\PolylangDetector;
use SiteChorus\Import\Polylang\PolylangRecord;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\EditionsTestCase;
use SiteChorus\Tests\Support\PolylangSite;

/**
 * @group polylang
 */
final class PolylangImportScreenTest extends EditionsTestCase {

	/**
	 * The fixture site's manifest.
	 *
	 * @var array<string,mixed>
	 */
	private array $site = array();

	public function set_up(): void {
		parent::set_up();

		$this->site = PolylangSite::build();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_POST    = array();
		$_REQUEST = array();
		$_GET     = array();
	}

	public function tear_down(): void {
		$_POST    = array();
		$_REQUEST = array();
		$_GET     = array();
		update_option( 'active_plugins', array() );
		PolylangDetector::decide_waiting();

		parent::tear_down();
	}

	/**
	 * Polylang active next to SiteChorus, as the request would have booted.
	 */
	private function polylang_active(): void {
		update_option( 'active_plugins', array( 'polylang/polylang.php' ) );
		$this->assertTrue( PolylangDetector::decide_waiting() );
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

	private function submit( string $action, array $fields = array() ): ?string {
		$_POST    = $fields + array(
			'sitechorus_action'         => $action,
			'sitechorus_polylang_nonce' => wp_create_nonce( 'sitechorus_polylang_import' ),
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test builds the request.

		return PolylangImportScreen::handle();
	}

	public function test_the_overview_offers_the_import_above_the_checklist_until_not_now(): void {
		$html = $this->render();
		$text = $this->text( $html );

		$this->assertStringContainsString( 'Polylang data found: 3 languages, ', $text );
		$this->assertStringContainsString( 'linked pages and posts. SiteChorus can take them over; nothing is deleted.', $text );
		$this->assertStringContainsString( 'Preview the import', $text );
		$this->assertStringContainsString( 'Not now', $text );
		$this->assertLessThan( strpos( $html, 'Set up SiteChorus' ), strpos( $html, 'Coming from Polylang' ), 'Above the checklist.' );
		$this->assertSame( 1, substr_count( $html, 'button-primary' ), 'The card adds no second primary button.' );

		$this->assertStringContainsString( 'notice=polylang_not_now', (string) $this->submit( 'polylang_not_now' ) );
		$this->assertTrue( PolylangRecord::stored()->dismissed );
		$this->assertStringNotContainsString( 'Coming from Polylang', $this->render() );
	}

	public function test_people_who_only_translate_never_see_the_card(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertStringNotContainsString( 'Coming from Polylang', $this->render() );
	}

	public function test_the_import_page_shows_the_report_in_order_with_one_import_button(): void {
		$html = $this->render( array( 'view' => PolylangImportScreen::VIEW ) );
		$text = $this->text( $html );

		$positions = array();
		foreach ( array( 'What you have', 'What stays the same', 'What will change', 'What is not taken over', 'How to go back' ) as $heading ) {
			$positions[] = strpos( $text, $heading );
			$this->assertNotFalse( end( $positions ), $heading );
		}

		$sorted = $positions;
		sort( $sorted );
		$this->assertSame( $sorted, $positions, 'The sections come in the order of the specification.' );
		$this->assertSame( 1, substr_count( $html, 'button-primary' ) );
		// "Import" sends the listing choice to the confirm dialog.
		$this->assertStringContainsString( '<button type="submit" form="sitechorus-polylang-choice" class="button button-primary sc-head-action">Import</button>', $html );
		$this->assertMatchesRegularExpression( '/<form method="get" id="sitechorus-polylang-choice" action="[^"]*admin\.php" data-sitechorus-dialog>/', $html );
		$this->assertStringContainsString( '<input type="hidden" name="step" value="confirm" />', $html );
		$this->assertStringContainsString( 'Deutsch', $text );
		$this->assertStringContainsString( 'German, live at /de/', $text );
		$this->assertStringContainsString( 'English, live at the site address', $text );

		$confirm = $this->text(
			$this->render(
				array(
					'view' => PolylangImportScreen::VIEW,
					'step' => 'confirm',
				)
			)
		);
		$this->assertStringContainsString( 'Nothing is deleted', $confirm );
		$this->assertStringContainsString( 'Polylang is switched off already and stays off.', $confirm );
	}

	public function test_the_preview_offers_the_listing_choice_per_language_with_leave_it_out_chosen(): void {
		$html = $this->render( array( 'view' => PolylangImportScreen::VIEW ) );
		$text = $this->text( $html );

		$this->assertStringContainsString( 'What each language lists', $text );
		$this->assertStringContainsString( 'What German lists show', $text );
		$this->assertStringContainsString( 'German lists show only German pages. Where a page has no German version, the switcher links the German home.', $text );
		$this->assertStringContainsString( 'German lists show the English page where a German one is missing. Search engines are asked not to index German pages that show only English content.', $text );
		$this->assertMatchesRegularExpression( '/name="content_policies\[de\]" value="hide" checked=\'checked\'/', $html );
		$this->assertMatchesRegularExpression( '/name="content_policies\[de\]" value="fallback" \/>/', $html );
		$this->assertStringNotContainsString( 'name="content_policies[en]"', $html, 'The main language has no choice.' );
		$this->assertStringNotContainsString( 'as listings and archives do with Polylang now', $text );
		$this->assertMatchesRegularExpression( '/The import takes (a few seconds|about a minute|a few minutes)\. During it, some German pages may not show yet\./', $text );
	}

	public function test_the_confirm_dialog_carries_the_choice_into_the_import(): void {
		$confirm = $this->render(
			array(
				'view'             => PolylangImportScreen::VIEW,
				'step'             => 'confirm',
				'content_policies' => array( 'de' => 'fallback' ),
			)
		);
		$text    = $this->text( $confirm );

		$this->assertStringContainsString( '<input type="hidden" name="content_policies[de]" value="fallback" />', $confirm );
		$this->assertStringContainsString( 'German lists show the English page where a German one is missing.', $text );
		$this->assertStringContainsString( 'The import takes a few seconds. During it, some German pages may not show yet.', $text );

		$redirect = (string) $this->submit( 'polylang_import', array( 'content_policies' => array( 'de' => 'fallback' ) ) );
		parse_str( (string) wp_parse_url( $redirect, PHP_URL_QUERY ), $query );
		$record = ( new ImportRecords() )->find( (string) $query['import'] );

		$this->assertIsArray( $record );
		$this->assertSame( 'fallback', $record['content_policies']['de'] );
	}

	public function test_while_waiting_for_the_import_the_overview_shows_only_the_import(): void {
		$this->polylang_active();

		$html = $this->render();
		$text = $this->text( $html );

		$this->assertStringContainsString( 'SiteChorus found Polylang. Nothing changes for visitors until you import.', $text );
		$this->assertStringContainsString( 'Coming from Polylang', $text );
		$this->assertMatchesRegularExpression( '/Polylang data found: 3 languages, \d+ linked pages and posts and \d+ menus?\./', $text );
		$this->assertStringContainsString( 'Your site keeps working with Polylang until the import starts.', $text );
		$this->assertSame( 1, substr_count( $html, 'button-primary' ) );
		$this->assertMatchesRegularExpression( '/class="button button-primary" href="[^"]*view=import-polylang[^"]*">Preview the import</', $html );

		foreach ( array( 'Not now', 'Set up SiteChorus', 'Add a language', 'Coverage', 'Your site is in' ) as $absent ) {
			$this->assertStringNotContainsString( $absent, $text, $absent );
		}
	}

	public function test_while_waiting_the_plugins_screen_offers_the_preview(): void {
		$this->polylang_active();
		PluginsScreen::welcome_after_activation();

		ob_start();
		PluginsScreen::render_welcome();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'SiteChorus found Polylang. Nothing changes for visitors until you import.', $this->text( $html ) );
		$this->assertStringNotContainsString( 'Visitors see nothing until you say so', $html );
		$this->assertMatchesRegularExpression( '/<a class="button button-primary" href="[^"]*view=import-polylang[^"]*">Preview the import<\/a>/', $html );
	}

	public function test_blocking_reasons_take_the_place_of_the_import_button(): void {
		global $wpdb;

		$wpdb->update( $wpdb->terms, array( 'slug' => 'de_formal' ), array( 'term_id' => (int) $this->site['languages']['de'] ) );
		wp_cache_flush();

		$html = $this->render( array( 'view' => PolylangImportScreen::VIEW ) );

		$this->assertSame( 0, substr_count( $html, 'button-primary' ) );
		$this->assertStringContainsString( 'Before you can import', $this->text( $html ) );
		$this->assertStringContainsString( 'Rename the code of Deutsch in Polylang', $this->text( $html ) );
	}

	public function test_import_progress_and_result(): void {
		add_filter( 'sitechorus_import_batch_size', static fn (): int => 5 );

		$redirect = (string) $this->submit( 'polylang_import' );
		$this->assertStringContainsString( 'view=import-polylang', $redirect );
		parse_str( (string) wp_parse_url( $redirect, PHP_URL_QUERY ), $query );
		$id = (string) $query['import'];

		$running = $this->render( array( 'view' => PolylangImportScreen::VIEW ) );
		$this->assertStringContainsString( 'The import is running', $this->text( $running ) );
		$this->assertStringContainsString( 'data-sitechorus-refresh="import"', $running );
		$this->assertStringContainsString( '<noscript><meta http-equiv="refresh"', $running );
		$this->assertStringContainsString( 'You can leave this page.', $this->text( $running ) );

		( new ImportService() )->run_here( Actor::system(), $id );
		remove_all_filters( 'sitechorus_import_batch_size' );

		$done = $this->render(
			array(
				'view'   => PolylangImportScreen::VIEW,
				'import' => $id,
			)
		);
		$text = $this->text( $done );
		$this->assertStringContainsString( 'data-sitechorus-refreshed="import"', $done );
		$this->assertStringContainsString( 'Imported from Polylang', $text );
		$this->assertStringContainsString( 'Verification passed', $text );
		$this->assertStringContainsString( 'Open your site', $text );
		$this->assertStringContainsString( 'See your languages', $text );
		$this->assertMatchesRegularExpression( '/href="[^"]*page=sitechorus-translations[^"]*status=unknown_baseline/', $done );
		$this->assertStringNotContainsString( 'Coming from Polylang', $this->render(), 'The card never comes back after an import.' );
	}
}
