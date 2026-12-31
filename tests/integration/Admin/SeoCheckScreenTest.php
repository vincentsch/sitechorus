<?php
/**
 * The Search engines screen and its card on the Overview.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Admin;

use DOMDocument;
use DOMElement;
use DOMXPath;
use SiteChorus\Admin\OverviewScreen;
use SiteChorus\Admin\Screens;
use SiteChorus\Admin\SeoCheckScreen;
use SiteChorus\Admin\TranslateRequest;
use SiteChorus\Editions\EditionService;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Runtime\ScheduledTasks;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Seo\Integrations\SeoPlugins;
use SiteChorus\Seo\SeoCheck;
use SiteChorus\Seo\SeoCheckFacts;
use SiteChorus\Seo\SeoCheckFindings;
use SiteChorus\Seo\SeoCheckState;
use SiteChorus\Tests\Support\FieldsSeoPlugin;
use SiteChorus\Tests\Support\HttpRecorder;
use SiteChorus\Tests\Support\ImageFixtures;
use SiteChorus\Tests\Support\RequestsTestCase;
use WPDieException;

/**
 * An English site with German, live, and French, hidden, seen by an
 * administrator. Most tests store a finished check with the facts they need.
 */
final class SeoCheckScreenTest extends RequestsTestCase {

	use ImageFixtures;

	private int $admin;

	public function set_up(): void {
		parent::set_up();

		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
		SeoPlugins::use( new FieldsSeoPlugin() );
		$this->add_german();
		$this->add_hidden_french();
		$_POST    = array();
		$_REQUEST = array();
		HttpRecorder::reset();
	}

	public function tear_down(): void {
		SeoPlugins::use( null );
		$_POST    = array();
		$_REQUEST = array();
		$_GET     = array();

		parent::tear_down();
	}

	private function render( array $query = array( 'view' => 'seo-check' ) ): string {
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
		return trim( (string) preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( str_replace( '><', '> <', $html ) ), ENT_QUOTES ) ) );
	}

	/**
	 * Store a finished check with the facts a test needs.
	 *
	 * @param (callable(SeoCheckFacts):void)|null $note Notes them; null for a check that found nothing.
	 */
	private function store( ?callable $note ): void {
		$facts = new SeoCheckFacts();

		if ( null !== $note ) {
			$note( $facts );
		}

		$running = SeoCheckState::begin( false, true )['running'];
		$this->assertTrue( SeoCheckState::finish( $running, ( new SeoCheckFindings( null, new ScheduledTasks( true ) ) )->of( $facts ) ) );
	}

	/**
	 * The groups of findings on the screen: for each heading its rows, with
	 * the text of the sentence, the next step, the language and source, and
	 * the action with its address ('' for none, the command itself for one).
	 *
	 * @param string $html The screen.
	 * @return array<string,list<array{message:string,step:string,meta:string,action:string,url:string}>>
	 */
	private function groups( string $html ): array {
		$document = new DOMDocument();
		$errors   = libxml_use_internal_errors( true );
		$document->loadHTML( '<?xml encoding="UTF-8">' . $html );
		libxml_use_internal_errors( $errors );
		$path   = new DOMXPath( $document );
		$text   = static fn ( ?DOMElement $element ): string => null === $element ? '' : trim( (string) preg_replace( '/\s+/', ' ', $element->textContent ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHP's DOM.
		$first  = static function ( string $query, DOMElement $in ) use ( $path ): ?DOMElement {
			$found = $path->query( $query, $in )->item( 0 );

			return $found instanceof DOMElement ? $found : null;
		};
		$groups = array();

		foreach ( $path->query( '//section[.//ul[contains(@class,"sc-seo-findings")]]' ) as $section ) {
			foreach ( $path->query( './/ul[contains(@class,"sc-seo-findings")]/li', $section ) as $row ) {
				$action = $first( './div[2]/*', $row );
				$groups[ $text( $first( './/h2', $section ) ) ][] = array(
					'message' => $text( $first( './/div[contains(@class,"sc-list-title")]', $row ) ),
					'step'    => $text( $first( './/p[contains(@class,"sc-seo-step")]', $row ) ),
					'meta'    => implode( ' | ', array_map( $text, iterator_to_array( $path->query( './/div[contains(@class,"sc-list-meta")]/span', $row ) ) ) ),
					'action'  => $text( $action ),
					'url'     => null === $action ? '' : $action->getAttribute( 'href' ),
				);
			}
		}

		return $groups;
	}

	/**
	 * A disclosure of a finding, as HTML.
	 *
	 * @param string $html The screen.
	 * @param string $id   What it is about, such as `canonical_conflict-de`.
	 */
	private function disclosure( string $html, string $id ): string {
		$this->assertSame( 1, preg_match( '~<details class="sc-more" id="sitechorus-seo-' . preg_quote( $id, '~' ) . '"[^>]*>.*?</details>~s', $html, $found ), "The disclosure $id is on the screen once." );
		$this->assertStringNotContainsString( ' open', strstr( $found[0], '>', true ), 'It is closed at first.' );

		return $found[0];
	}

	/**
	 * Press "Check now" or "Check again".
	 *
	 * @param string|null $nonce Nonce, a valid one when null.
	 */
	private function press( ?string $nonce = null ): ?string {
		$_POST    = array( 'sitechorus_seo_check_nonce' => $nonce ?? wp_create_nonce( 'sitechorus_seo_check' ) );
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test builds the request.

		return SeoCheckScreen::handle();
	}

	public function test_before_the_first_check_the_screen_says_so_and_offers_one(): void {
		$html = $this->render();
		$text = $this->text( $html );

		$this->assertStringContainsString( '<h1>Search engines</h1>', $html );
		$this->assertStringContainsString( '<a class="sc-back" href="' . esc_url( Screens::url( Screens::OVERVIEW ) ) . '"><span aria-hidden="true">&larr; </span>Overview</a>', $html );
		$this->assertStringContainsString( 'What search engines may get wrong about your languages, from what SiteChorus and your SEO plugin store. Checking changes nothing.', $text );
		$this->assertStringContainsString( 'SiteChorus has not checked this site yet.', $text );
		$this->assertStringContainsString( 'data-sitechorus-seo-check="never"', $html );
		$this->assertSame( 1, substr_count( $html, '<button' ) );
		$this->assertStringContainsString( '<button type="submit" class="button button-primary">Check now</button>', $html );
		$this->assertStringContainsString( 'wp sitechorus seo check --again', $text );
		$this->assertStringContainsString( 'GET /wp-json/sitechorus/v1/seo/check', $text );
		$this->assertSame( array(), $this->groups( $html ) );

		// Looking at it starts nothing and asks nobody.
		$this->assertFalse( get_option( SeoCheckState::OPTION ) );
		$this->assertSame( array(), HttpRecorder::urls() );

		// Without an SEO plugin the intro names none.
		SeoPlugins::use( null );
		$this->assertStringContainsString( 'What search engines may get wrong about your languages, from what SiteChorus stores. Checking changes nothing.', $this->text( $this->render() ) );
	}

	public function test_check_now_queues_one_check_and_the_screen_follows_it(): void {
		update_post_meta( $this->post_in( 'de' ), '_test_seo_canonical', 'https://elsewhere.example/' );
		$this->assertSame( admin_url( 'admin.php?page=sitechorus&view=seo-check' ), $this->press() );

		$running = SeoCheckState::get()['running'];
		$this->assertSame( SeoCheckState::QUEUED, $running['status'] ?? null );
		$this->assertNotFalse( as_next_scheduled_action( SeoCheck::HOOK, array( $running['id'] ), ScheduledEvents::ACTION_GROUP ) );

		$html = $this->render();
		$this->assertStringContainsString( 'data-sitechorus-seo-check="queued"', $html );
		$this->assertStringContainsString( '<span data-sitechorus-progress>Checking your pages…</span>', $html );
		$this->assertStringContainsString( '<div class="sc-row" data-sitechorus-no-js><a class="button" href="' . esc_url( SeoCheckScreen::url() ) . '">Refresh</a></div>', $html );
		$this->assertStringNotContainsString( '<button', $html, 'One check at a time.' );

		// A second press, from a screen opened before, finds the same check.
		$this->press();
		$this->assertSame( $running['id'], SeoCheckState::get()['running']['id'] ?? null );

		$this->assertSame( 'running', ( new SeoCheck( null, null, null, 0.0 ) )->step( $running['id'] ) );
		$this->assertMatchesRegularExpression( '~data-sitechorus-seo-check="running".*<span data-sitechorus-progress>Checking your pages… 0 of \d+\.</span>~s', $this->render() );
	}

	public function test_the_form_needs_its_nonce_and_the_right_to_translate(): void {
		$this->assertNull( SeoCheckScreen::handle(), 'Nothing was posted here.' );

		try {
			$this->press( 'wrong' );
			$this->fail( 'A wrong nonce is refused.' );
		} catch ( WPDieException $refused ) {
			$this->assertNotSame( '', $refused->getMessage() );
		}

		// Someone who manages SiteChorus sees its Overview, but the check is for people who translate.
		$manager = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_userdata( $manager )->add_cap( Capabilities::MANAGE );
		wp_set_current_user( $manager );

		foreach ( array( fn () => $this->press(), fn () => $this->render() ) as $refuse ) {
			try {
				$refuse();
				$this->fail( 'Someone who may not translate is refused.' );
			} catch ( WPDieException $refused ) {
				$this->assertSame( 'You do not have permission to check what search engines see.', $refused->getMessage() );
			}
		}

		$this->assertFalse( get_option( SeoCheckState::OPTION ) );
	}

	public function test_the_findings_stand_in_three_groups_with_one_action_each(): void {
		$redirected = $this->post_in( 'de', array( 'post_title' => 'Über uns & mehr' ) );
		$linking    = $this->post_in( 'de', array( 'post_title' => 'Kontakt' ) );
		$image      = self::factory()->attachment->create( array( 'post_title' => 'Beet' ) );
		$this->store(
			static function ( SeoCheckFacts $facts ) use ( $redirected, $linking, $image ): void {
				$facts->add( SeoCheckFindings::ALTERNATE_REDIRECTS, 'de', 'post:' . $redirected, array( 'en' ) );
				$facts->note( SeoCheckFindings::SITE_NOT_PUBLIC );
				$facts->note( SeoCheckFindings::X_DEFAULT_HIDDEN, 'fr' );
				$facts->add( SeoCheckFindings::HIDDEN_LANGUAGE_LINKED, 'fr', 'post:' . $linking );
				$facts->count(
					SeoCheckFindings::LINKS_OTHER_LANGUAGE,
					'de',
					1,
					array( 'post:' . $linking ),
					array(),
					array(
						'other_language' => 2,
						'links'          => 9,
					)
				);
				$facts->note( SeoCheckFindings::SCHEDULED_TASKS_OFF );
				$facts->note( SeoCheckFindings::X_DEFAULT_MISSING );
				$facts->note( SeoCheckFindings::EDITION_HIDDEN, 'fr' );
				$facts->count( SeoCheckFindings::IMAGES_ALT_MISSING, 'de', 1, array( 'media:' . $image ) );
				$facts->note( SeoCheckFindings::INDEX_BUILDING, SeoCheckFindings::IMAGE_LISTS, array( 'left' => 3 ) );
			}
		);

		$html   = $this->render();
		$launch = admin_url( 'admin.php?page=sitechorus-languages&view=launch&edition=fr' );

		$this->assertStringContainsString( 'data-sitechorus-seo-check="done"', $html );
		$this->assertMatchesRegularExpression( '~<p>Checked (?:today|yesterday) at [^:<]+:\d\d[^<]*\.</p>~', $html, 'The sentence leaves the numbers to the groups.' );
		$this->assertStringContainsString( '<button type="submit" class="button">Check again</button>', $html );
		$this->assertStringNotContainsString( 'button-primary', $html );

		$groups = $this->groups( $html );
		$rows   = array_map(
			static fn ( array $rows ): array => array_map( static fn ( array $row ): array => array( $row['message'], $row['meta'], $row['action'], $row['url'] ), $rows ),
			$groups
		);
		$this->assertSame(
			array(
				'Problems'     => array(
					array( 'Search engines are asked not to index this site, so language links are off.', 'From WordPress\'s settings', 'Open the reading settings', admin_url( 'options-reading.php' ) ),
					array( '1 German page redirects elsewhere in Test SEO, but its English page lists it as its German version, so search engines miss the link back.', 'German | From Test SEO', 'Edit the page Über uns & mehr', admin_url( "post.php?post=$redirected&action=edit" ) ),
				),
				'Worth a look' => array(
					array( ScheduledTasks::stalled_sentence(), 'From WordPress\'s scheduled tasks', 'How to add a server cron job (opens in a new tab)', 'https://www.sitechorus.com/docs/scheduled-tasks/' ),
					array( '2 of 9 links on German pages lead to pages without a version in German.', 'German | From the links SiteChorus found in your pages', 'wp sitechorus seo links --edition=de', '' ),
					array( '1 published page links to French pages, but French is hidden, so visitors and search engines get an error there.', 'French | From the links SiteChorus found in your pages', 'Go live French', $launch ),
					array( 'French is hidden. Pages get no x-default link until French goes live.', 'French | From your SiteChorus settings', 'Choose a language', admin_url( 'admin.php?page=sitechorus-settings&tab=addresses' ) ),
				),
				'Good to know' => array(
					array( 'SiteChorus is still reading the images of 3 pages, so the image findings are not complete yet.', 'From the images SiteChorus found in your pages', '', '' ),
					array( 'No language is set as the default for search engines (x-default).', 'From your SiteChorus settings', 'Choose a language', admin_url( 'admin.php?page=sitechorus-settings&tab=addresses' ) ),
					array( '1 image on German pages has no German alt text.', 'German | From the images SiteChorus found in your pages', 'Translate the image texts German', $this->missing_images_url() ),
					array( 'French is hidden, so search engines see none of its pages yet.', 'French | From your languages', 'Go live French', $launch ),
				),
			),
			$rows
		);
		$this->assertSame( 'Remove the redirect, or unlink the page from its translations.', $groups['Problems'][1]['step'] );
		// The images' action opens the Translate dialog in place.
		$this->assertSame( 1, substr_count( $html, 'data-sitechorus-translate=' ) );
		$this->assertStringContainsString( 'target="_blank" rel="noopener"', $html );
		// Each list is named by its heading.
		foreach ( array( 'error', 'warning', 'notice' ) as $severity ) {
			$this->assertStringContainsString( "<h2 id=\"sitechorus-seo-$severity-title\">", $html );
			$this->assertStringContainsString( "aria-labelledby=\"sitechorus-seo-$severity-title\"><li>", $html );
		}
	}

	/**
	 * Where "Translate the image texts" leads without scripts.
	 */
	private function missing_images_url(): string {
		return TranslateRequest::missing_media( array( 'de' ) )->url();
	}

	public function test_each_finding_lists_its_pages_behind_a_disclosure(): void {
		$page     = $this->post_in( 'de', array( 'post_title' => 'Kontakt & Anfahrt' ) );
		$untitled = $this->post_in( 'de', array( 'post_title' => '' ) );
		$category = $this->term_in( 'de', 'category', array( 'name' => 'Garten' ) );
		$image    = self::factory()->attachment->create( array( 'post_title' => 'Beet' ) );
		$this->store(
			static function ( SeoCheckFacts $facts ) use ( $page, $untitled, $category, $image ): void {
				$facts->count( SeoCheckFindings::CANONICAL_CONFLICT, 'de', 12, array( "post:$page", "post:$untitled", "term:$category" ) );
				$facts->add( SeoCheckFindings::VERSION_NOINDEX, 'de', "post:$page", array( 'en' ) );
				$facts->count( SeoCheckFindings::IMAGES_ALT_MISSING, 'de', 1234, array( "media:$image" ) );
				$facts->count( SeoCheckFindings::TITLES_SHARED, 'de', 3, array( "post:$page", "post:$page" ), array(), array(), 'Titles.' );
			}
		);

		$html = $this->render();

		$conflicts = $this->disclosure( $html, 'canonical_conflict-de' );
		$this->assertStringContainsString( '<summary>Show the 12 pages</summary>', $conflicts );
		$this->assertStringContainsString( '<a href="' . esc_url( admin_url( "post.php?post=$page&action=edit" ) ) . '">Kontakt &amp; Anfahrt</a>', $conflicts );
		$this->assertStringContainsString( "\">post $untitled</a>", $conflicts );
		$this->assertStringContainsString( '<a href="' . esc_url( admin_url( "term.php?taxonomy=category&tag_ID=$category" ) ) . '">Garten</a>', $conflicts );
		$this->assertStringEndsWith( 'and 9 more. Once these are fixed, check again for the next ones: wp sitechorus seo check --again', $this->text( $conflicts ) );

		$hidden = $this->disclosure( $html, 'version_noindex-de' );
		$this->assertSame( 'Show the page Kontakt & Anfahrt', $this->text( $hidden ) );

		$images = $this->disclosure( $html, 'images_alt_missing-de' );
		$this->assertStringContainsString( '<summary>Show the 1,234 images</summary>', $images );
		$this->assertStringContainsString( esc_url( admin_url( "post.php?post=$image&action=edit" ) ), $images );
		$this->assertStringEndsWith( 'and 1,233 more: wp sitechorus seo images --edition=de', $this->text( $images ) );

		$titles = $this->disclosure( $html, 'titles_shared-de' );
		$this->assertStringContainsString( '<summary>Show the pages</summary>', $titles );
		$this->assertStringContainsString( '">Kontakt &amp; Anfahrt</a> <span class="sc-muted">' . WP_TESTS_DOMAIN . '/de/kontakt-anfahrt/</span></li>', $titles, 'Pages with one title differ by their address.' );
		$this->assertStringEndsWith( 'and 2 more titles: wp sitechorus seo titles --edition=de', $this->text( $titles ) );
	}

	public function test_people_get_only_the_links_they_may_open(): void {
		$page  = $this->post_in( 'de', array( 'post_title' => 'Kontakt' ) );
		$image = self::factory()->attachment->create( array( 'post_title' => 'Beet' ) );
		$this->store(
			static function ( SeoCheckFacts $facts ) use ( $page, $image ): void {
				$facts->add( SeoCheckFindings::CANONICAL_CONFLICT, 'de', "post:$page", array( 'en' ) );
				$facts->note( SeoCheckFindings::SITE_NOT_PUBLIC );
				$facts->note( SeoCheckFindings::X_DEFAULT_MISSING );
				$facts->note( SeoCheckFindings::EDITION_HIDDEN, 'fr' );
				$facts->count( SeoCheckFindings::IMAGES_ALT_MISSING, 'de', 1, array( "media:$image" ) );
			}
		);
		$actions = fn (): array => array_filter( array_column( array_merge( ...array_values( $this->groups( $this->render() ) ) ), 'action' ) );
		$this->assertCount( 5, $actions() );

		// An editor edits pages, but neither goes live nor changes settings.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( array( 'Edit the page Kontakt', 'Translate the image texts German' ), array_values( $actions() ) );

		// Someone who only translates reads every finding without links to what they may not edit.
		$translator = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_userdata( $translator )->add_cap( Capabilities::TRANSLATE );
		wp_set_current_user( $translator );
		$this->assertSame( array( 'Translate the image texts German' ), array_values( $actions() ) );
		$html = $this->render();
		$this->assertSame( 5, substr_count( $html, 'class="sc-seo-step"' ) );
		$this->assertStringContainsString( '<li>Kontakt</li>', $this->disclosure( $html, 'canonical_conflict-de' ) );
		$this->assertStringContainsString( 'Check again', $html );

		// A page that is gone since the check is neither linked nor named.
		wp_set_current_user( $this->admin );
		wp_delete_post( $page, true );
		$this->assertNotContains( 'Edit the page Kontakt', $actions() );
		$html = $this->render();
		$this->assertStringNotContainsString( 'sitechorus-seo-canonical_conflict-de', $html );
		$this->assertStringNotContainsString( 'Kontakt', $html );
		$this->assertContains( '1 German page names another address as its canonical address in Test SEO, so search engines treat it as a copy and ignore its language links.', array_column( $this->groups( $html )['Problems'], 'message' ), 'The finding stays as counted.' );
	}

	public function test_pages_unpublished_since_the_check_are_left_out_and_the_link_opens_the_next(): void {
		$first  = $this->post_in( 'de', array( 'post_title' => 'Impressum' ) );
		$second = $this->post_in( 'de', array( 'post_title' => 'Kontakt' ) );
		$this->store(
			static function ( SeoCheckFacts $facts ) use ( $first, $second ): void {
				$facts->count( SeoCheckFindings::CANONICAL_CONFLICT, 'de', 2, array( "post:$first", "post:$second" ) );
			}
		);
		$row = fn (): array => $this->groups( $this->render() )['Problems'][0];
		$this->assertSame( array( 'Edit the first page Impressum', admin_url( "post.php?post=$first&action=edit" ) ), array( $row()['action'], $row()['url'] ) );

		wp_update_post(
			array(
				'ID'          => $first,
				'post_status' => 'draft',
			)
		);
		$html = $this->render();
		$this->assertStringNotContainsString( 'Impressum', $html );
		$this->assertStringNotContainsString( 'post=' . $first . '&', html_entity_decode( $html ) );
		$this->assertSame( array( 'Edit the first page Kontakt', admin_url( "post.php?post=$second&action=edit" ) ), array( $row()['action'], $row()['url'] ) );
		$this->assertStringEndsWith( 'and 1 more. Once these are fixed, check again for the next ones: wp sitechorus seo check --again', $this->text( $this->disclosure( $html, 'canonical_conflict-de' ) ), 'Counted as before.' );
	}

	public function test_a_start_that_cannot_run_shows_why_and_the_command_that_checks_without_it(): void {
		add_filter( 'query', static fn ( string $query ): string => str_starts_with( $query, 'SHOW TABLES LIKE' ) && str_contains( $query, 'actionscheduler' ) ? "SHOW TABLES LIKE 'sitechorus_no_such_table'" : $query );

		$this->assertNull( $this->press(), 'The screen shows the refusal instead of a redirect.' );
		$html = $this->render();
		$this->assertStringContainsString( '<div class="notice notice-error sitechorus-notice"><p>SiteChorus cannot check this site in the background right now, because WordPress&#039;s background tasks are not ready here. Nothing was started.</p><p>Check from the server&#039;s command line instead, which needs no background tasks: <code>wp sitechorus seo check --again</code></p></div>', $html );
		$this->assertStringContainsString( 'data-sitechorus-seo-check="never"', $html );
		$this->assertFalse( get_option( SeoCheckState::OPTION ) );

		// Once.
		$this->assertStringNotContainsString( 'notice-error', $this->render() );
	}

	public function test_a_check_that_stopped_says_so_above_the_findings_before_and_offers_check_again(): void {
		$this->store( static fn ( SeoCheckFacts $facts ) => $facts->note( SeoCheckFindings::EDITION_HIDDEN, 'fr' ) );
		$this->assertTrue( SeoCheckState::fail( SeoCheckState::begin( true, false )['running']['id'] ) );

		$html = $this->render();
		$this->assertStringContainsString( 'data-sitechorus-seo-check="failed"', $html );
		$this->assertStringContainsString( '<div class="sc-callout sc-callout--warn"><p>The last check stopped before it was done. Check again. If it stops again, look in the site&#039;s error log.</p><div class="sc-row">', $html );
		$this->assertSame( 1, substr_count( $html, '<button' ) );
		$this->assertStringContainsString( '<button type="submit" class="button button-primary">Check again</button>', $html );
		$this->assertMatchesRegularExpression( '~Check again</button>.*<p class="[^"]*">These findings are from the check before, (?:today|yesterday) at [^<]+\.</p>.*Good to know~s', $html );
		$this->assertSame( 'Search engines The last check stopped before it was done. Open the check', $this->card() );

		// Check again starts the next one.
		$this->press();
		$this->assertSame( SeoCheckState::QUEUED, SeoCheckState::get()['running']['status'] ?? null );
		$this->assertStringContainsString( 'data-sitechorus-seo-check="queued"', $this->render() );
	}

	/**
	 * The Overview's card of the check, as text.
	 */
	private function card(): string {
		$this->assertSame( 1, preg_match( '~<section class="sc-card sc-card--pad[^"]*" aria-labelledby="sitechorus-seo-card-title">.*?</section>~s', $this->render( array() ), $found ) );

		return $this->text( $found[0] );
	}

	public function test_without_problems_the_screen_says_so(): void {
		$this->store( null );

		$html = $this->render();
		$this->assertMatchesRegularExpression( '~<p>No problems found\. Checked (?:today|yesterday) at [^<]+\.</p>~', $html );
		$this->assertStringContainsString( 'Check again', $html );
		$this->assertSame( array(), $this->groups( $html ) );

		// What is only good to know is no problem, and still listed.
		$this->store( static fn ( SeoCheckFacts $facts ) => $facts->note( SeoCheckFindings::EDITION_HIDDEN, 'fr' ) );

		$html = $this->render();
		$this->assertMatchesRegularExpression( '~<p>No problems found\. Checked (?:today|yesterday) at [^<]+\.</p>~', $html );
		$this->assertSame( array( 'Good to know' ), array_keys( $this->groups( $html ) ) );
	}

	public function test_the_earlier_findings_stay_while_a_new_check_runs(): void {
		$this->store( static fn ( SeoCheckFacts $facts ) => $facts->note( SeoCheckFindings::EDITION_HIDDEN, 'fr' ) );
		$this->press();

		$html = $this->render();
		$this->assertStringContainsString( 'data-sitechorus-seo-check="queued"', $html );
		$this->assertMatchesRegularExpression( '~Refresh.*<p class="[^"]*">These findings are from the check before, (?:today|yesterday) at [^<]+\.</p>.*Good to know~s', $html );
		$this->assertStringNotContainsString( '<button', $html );
	}

	public function test_a_finding_this_version_does_not_know_is_shown_without_guesses(): void {
		$this->store( static fn ( SeoCheckFacts $facts ) => $facts->note( SeoCheckFindings::EDITION_HIDDEN, 'fr' ) );
		$state                                  = get_option( SeoCheckState::OPTION );
		$state['last']['findings'][0]['code']   = 'from_a_later_version';
		$state['last']['findings'][0]['source'] = 'somewhere_else';
		update_option( SeoCheckState::OPTION, $state, false );

		$this->assertSame( 'French', $this->groups( $this->render() )['Good to know'][0]['meta'] );
	}

	public function test_the_overview_shows_the_last_check_in_one_sentence(): void {
		$card = function (): string {
			$this->assertSame( 1, preg_match( '~<section class="sc-card sc-card--pad[^"]*" aria-labelledby="sitechorus-seo-card-title">.*?</section>~s', $this->render( array() ), $found ) );

			return $this->text( $found[0] );
		};
		$this->assertSame( 'Search engines Not checked yet. Open the check', $card() );
		$this->assertFalse( get_option( SeoCheckState::OPTION ), 'The Overview only reads.' );

		$this->press();
		$this->assertSame( 'Search engines Checking your pages… Open the check', $card() );

		$this->store(
			static function ( SeoCheckFacts $facts ): void {
				$facts->note( SeoCheckFindings::SITE_NOT_PUBLIC );
				$facts->note( SeoCheckFindings::X_DEFAULT_HIDDEN, 'fr' );
				$facts->note( SeoCheckFindings::EDITION_HIDDEN, 'fr' );
			}
		);
		$this->assertMatchesRegularExpression( '~^Search engines Checked (?:today|yesterday) at .+: 1 problem, 1 to look at\. Open the check$~', $card() );

		$html = $this->render( array() );
		$this->assertStringContainsString( '<a href="' . esc_url( SeoCheckScreen::url() ) . '">Open the check</a>', $html );
		$this->assertStringNotContainsString( 'Search engines are asked', $html, 'Needs attention has no row of it.' );

		// Not for people who may not translate.
		$reader = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_userdata( $reader )->add_cap( Capabilities::MANAGE );
		wp_set_current_user( $reader );
		$this->assertStringNotContainsString( 'Open the check', $this->render( array() ) );
	}

	public function test_a_site_with_one_language_has_no_card(): void {
		foreach ( array( 'de', 'fr' ) as $edition ) {
			( new EditionService() )->delete( Actor::system(), $edition, null, true );
		}

		$this->assertStringNotContainsString( 'Open the check', $this->render( array() ) );
	}
}
