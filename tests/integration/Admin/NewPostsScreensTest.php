<?php
/**
 * What people see of the automatic translation of new pages and posts: the
 * card "New pages and posts" on a language's page, the Translate page's
 * "Then" lines and checkbox without JavaScript, the Job screen's notice
 * when the setting could not be turned on, and the saves that keep it.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Admin;

use SiteChorus\Admin\JobsScreen;
use SiteChorus\Admin\LanguagesScreen;
use SiteChorus\Admin\Screens;
use SiteChorus\Admin\TranslatePage;
use SiteChorus\Admin\TranslationsScreen;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionService;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\JobsTestCase;

final class NewPostsScreensTest extends JobsTestCase {

	/**
	 * The administrator, named Lena Hartmann.
	 *
	 * @var int
	 */
	private int $lena;

	public function set_up(): void {
		parent::set_up();

		$this->lena = self::factory()->user->create(
			array(
				'role'         => 'administrator',
				'display_name' => 'Lena Hartmann',
			)
		);
		wp_set_current_user( $this->lena );
		$this->set_permalink_structure( '/%postname%/' );
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		LanguagesScreen::handle();
		TranslatePage::handle();
	}

	public function tear_down(): void {
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();

		parent::tear_down();
	}

	/**
	 * A language's page.
	 *
	 * @param string $edition Edition.
	 * @return string
	 */
	private function language_page( string $edition = 'de' ): string {
		$_GET = array(
			'page'    => Screens::LANGUAGES,
			'view'    => 'edit',
			'edition' => $edition,
		);
		ob_start();

		try {
			LanguagesScreen::render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	/**
	 * The card "New pages and posts" of a page, empty when it has none.
	 *
	 * @param string $html Page.
	 * @return string
	 */
	private static function card( string $html ): string {
		return 1 === preg_match( '/<section class="sc-card sc-card--pad sc-stack " aria-labelledby="sitechorus-new-posts-title">.*?<\/section>/s', $html, $match ) ? $match[0] : '';
	}

	/**
	 * Save a language's page with the fields its form posts.
	 *
	 * @param string               $edition Edition.
	 * @param array<string,string> $changes Fields to post besides the language's own.
	 * @return string|null
	 */
	private function save( string $edition, array $changes = array() ): ?string {
		$language = ( new EditionRegistry() )->get( $edition );
		$_POST    = $changes + array(
			'sitechorus_action'          => 'save',
			'edition'                    => $edition,
			'name'                       => $language->name,
			'native_name'                => $language->native_name,
			'tag'                        => $language->language,
			'locale'                     => $language->locale,
			'direction'                  => $language->direction,
			'flag'                       => '',
			'address_mode'               => $language->address->mode,
			'prefix'                     => (string) $language->address->prefix,
			'content_policy'             => $language->content_policy,
			'update_rule'                => $language->update_rule,
			'sitechorus_languages_nonce' => wp_create_nonce( 'sitechorus_languages' ),
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test builds the request.

		return LanguagesScreen::handle();
	}

	/**
	 * Text of HTML.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private function text( string $html ): string {
		return (string) preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( str_replace( '><', '> <', $html ) ), ENT_QUOTES ) );
	}

	/**
	 * German's stored setting.
	 *
	 * @return array{source:string,by:int,since:string}|null
	 */
	private function stored(): ?array {
		return ( new EditionRegistry() )->get( 'de' )->auto_translate_new;
	}

	/**
	 * Turn German's setting on for a person.
	 *
	 * @param int    $person Person.
	 * @param string $source Source.
	 */
	private function turn_on_for( int $person, string $source = 'wordpress-ai' ): void {
		( new EditionService() )->update( Actor::user( $person ), 'de', array( 'auto_translate_new' => $source ) );
	}

	public function test_the_card_offers_the_sources_that_translate_in_runs_and_says_what_they_do(): void {
		$html = $this->language_page();
		$card = self::card( $html );
		$text = $this->text( $card );

		$this->assertNotSame( '', $card, 'The card follows "Automatic updates".' );
		$this->assertLessThan( strpos( $html, 'sitechorus-new-posts-title' ), strpos( $html, 'sitechorus-updates-title' ) );
		$this->assertStringContainsString( 'New pages and posts in English are not translated into German automatically.', $text );
		$this->assertStringContainsString( '<legend class="screen-reader-text">Translate new pages and posts</legend>', $card );
		$this->assertMatchesRegularExpression( '/value="off" checked=\'checked\'/', $card, 'Off by default.' );
		$this->assertStringContainsString( 'Not automatically New pages and posts stay missing in German until you translate them.', $text );
		$this->assertStringContainsString( 'Automatically with WordPress AI These runs start without asking you to confirm the estimate, and count against WordPress AI\'s monthly cap. No monthly cap is set for WordPress AI. Set a cap', $text );
		$this->assertMatchesRegularExpression( '/value="wordpress-ai"(?![^>]*disabled)/', $card, 'WordPress AI before its first check can be chosen.' );
		$this->assertMatchesRegularExpression( '/value="unspar"[^>]*disabled/', $card, 'UnSpar is not connected.' );
		$this->assertStringContainsString( 'Automatically with UnSpar UnSpar is not connected. Connect UnSpar in Translation sources.', $text );
		$this->assertStringNotContainsString( 'manual', $card, 'By hand does not translate by itself.' );
		$this->assertStringContainsString( 'When a page or post in English is published, SiteChorus translates it into German a few minutes later and publishes the translation like its original. A scheduled post is translated a few minutes after it goes live. Drafts, private posts and what you leave untranslated stay as they are, and existing translations are never changed. Pages and posts that are missing now are not included: translate them from the Overview.', $text );
		$this->assertStringNotContainsString( 'is hidden', $text, 'German is live.' );
		$this->assertStringContainsString( 'wp sitechorus editions update de --auto-translate-new=&lt;source|off&gt; --user=&lt;user&gt;', $html, 'The footer names the command.' );

		// The main language has no card.
		$this->assertSame( '', self::card( $this->language_page( 'en' ) ) );
	}

	public function test_turning_it_on_and_off_on_the_language_page(): void {
		$this->assertStringContainsString( 'notice=saved', (string) $this->save( 'de', array( 'auto_translate_new' => 'wordpress-ai' ) ) );
		$this->assertSame( 'wordpress-ai', $this->stored()['source'] ?? null );
		$this->assertSame( $this->lena, $this->stored()['by'] ?? null );

		$text = $this->text( self::card( $this->language_page() ) );
		$this->assertStringContainsString( 'New pages and posts in English are translated into German with WordPress AI a few minutes after they are published. Turned on by Lena Hartmann on ' . wp_date( 'j F' ) . '.', $text );
		$this->assertStringContainsString( 'To keep these translations current when their originals change, turn on automatic updates for WordPress AI in Translation sources. Open Translation sources', $text );

		// With automatic updates and a cap, the card says neither.
		$this->api( 'PATCH', '/sources/wordpress-ai', array(), array( 'auto_update' => true ) );
		$this->api( 'PATCH', '/sources/wordpress-ai', array(), array( 'monthly_cap' => 50000 ) );
		$text = $this->text( self::card( $this->language_page() ) );
		$this->assertStringNotContainsString( 'To keep these translations current', $text );
		$this->assertStringNotContainsString( 'No monthly cap is set for WordPress AI.', $text );

		// Saving the page again keeps who and since.
		$kept = $this->stored();
		$this->save( 'de', array( 'auto_translate_new' => 'wordpress-ai' ) );
		$this->assertSame( $kept, $this->stored() );

		$this->save( 'de', array( 'auto_translate_new' => 'off' ) );
		$this->assertNull( $this->stored() );
	}

	public function test_a_hidden_language_says_that_only_you_see_the_translations(): void {
		( new EditionService() )->hide( Actor::system(), 'de' );

		$this->assertStringContainsString( 'German is hidden, so only you see the translations.', $this->text( self::card( $this->language_page() ) ) );
	}

	public function test_saves_of_other_fields_keep_it_with_who_and_since(): void {
		$this->turn_on_for( $this->lena );
		$kept = $this->stored();

		// A save of the page that posts no choice, as a disabled choice posts nothing.
		$this->save( 'de', array( 'native_name' => 'Deutsch' ) );
		$this->assertSame( 'Deutsch', ( new EditionRegistry() )->get( 'de' )->native_name );
		$this->assertSame( $kept, $this->stored() );

		// A save of the main language's page, which has no card.
		$this->assertStringContainsString( 'notice=saved', (string) $this->save( 'en', array( 'native_name' => 'English' ) ) );
		$this->assertSame( $kept, $this->stored() );
	}

	public function test_a_manager_who_may_not_start_runs_can_only_turn_it_off(): void {
		$this->turn_on_for( $this->lena );
		$kept    = $this->stored();
		$manager = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_userdata( $manager )->add_cap( 'sitechorus_manage' );
		wp_set_current_user( $manager );

		$card = self::card( $this->language_page() );
		$this->assertMatchesRegularExpression( '/value="wordpress-ai" checked=\'checked\'[^>]*disabled/', $card );
		$this->assertMatchesRegularExpression( '/value="unspar"[^>]*disabled/', $card );
		$this->assertMatchesRegularExpression( '/value="off"(?![^>]*disabled)/', $card );
		$this->assertStringContainsString( 'Only people who may start translation runs can turn this on.', $this->text( $card ) );

		// Saving the page keeps it: the disabled choice posts nothing.
		$this->save( 'de', array( 'native_name' => 'Deutsch' ) );
		$this->assertSame( $kept, $this->stored(), 'A save by a manager who may not start runs keeps it.' );

		$this->save( 'de', array( 'auto_translate_new' => 'off' ) );
		$this->assertNull( $this->stored(), '"Not automatically" stays available.' );
	}

	public function test_a_refusal_keeps_the_person_on_the_page_with_the_card_marked(): void {
		$this->assertNull( $this->save( 'de', array( 'auto_translate_new' => 'manual' ) ) );

		$card = self::card( $this->language_page() );
		$this->assertStringContainsString( '<p class="sc-error" id="sitechorus-auto-translate-new-error">By hand and the coding agent do not translate by themselves. Choose a source that translates in runs, such as UnSpar or WordPress AI.</p>', $card );
		$this->assertNull( $this->stored() );
	}

	/**
	 * The Translate page without JavaScript for the missing posts in German.
	 *
	 * @return string
	 */
	private function translate_page(): string {
		$_GET = array(
			'page'    => Screens::TRANSLATIONS,
			'view'    => 'translate',
			'type'    => 'post:post',
			'edition' => 'de',
			'status'  => 'missing',
			'source'  => 'wordpress-ai',
		);
		ob_start();

		try {
			TranslationsScreen::render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	/**
	 * Start the run on the Translate page with the fields it carries.
	 *
	 * @param string               $html    The page.
	 * @param array<string,string> $changes Fields to post.
	 * @return string The redirect.
	 */
	private function start( string $html, array $changes ): string {
		preg_match_all( '/<input type="hidden"[^>]* name="([^"]+)" value="([^"]*)"/', $html, $hidden, PREG_SET_ORDER );
		$fields = array();

		foreach ( $hidden as $field ) {
			$fields[ $field[1] ] = html_entity_decode( $field[2], ENT_QUOTES );
		}

		$_POST    = $changes + array(
			'source'  => 'wordpress-ai',
			'publish' => 'publish',
			'start'   => '1',
		) + $fields + array( TranslatePage::NONCE_FIELD => wp_create_nonce( TranslatePage::NONCE_ACTION ) );
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test builds the request.

		return (string) TranslatePage::handle();
	}

	public function test_the_translate_page_offers_the_setting_and_turns_it_on_after_the_run_started(): void {
		self::factory()->post->create(
			array(
				'post_title'   => 'Garden note',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:paragraph --><p>Water the beds in the morning.</p><!-- /wp:paragraph -->',
			)
		);

		$html = $this->translate_page();
		$text = $this->text( $html );
		$this->assertMatchesRegularExpression( '/<input type="checkbox" id="sitechorus-translate-auto-translate-new" name="auto_translate_new" value="1"(?! checked)/', $html, 'Unticked.' );
		$this->assertStringContainsString( 'Also translate new pages and posts automatically', $text );
		$this->assertStringContainsString( 'From now on, new pages and posts in English are translated into German with WordPress AI a few minutes after they are published. Their translations are published like their originals. These runs start without asking you to confirm the estimate, and count against the monthly cap.', $text );

		$redirect = $this->start( $html, array( 'auto_translate_new' => '1' ) );

		$this->assertStringContainsString( 'notice=started', $redirect );
		$this->assertStringNotContainsString( 'auto_translate=failed', $redirect );
		$this->assertSame( 'wordpress-ai', $this->stored()['source'] ?? null );
		$this->assertSame( $this->lena, $this->stored()['by'] ?? null );

		// Now German has it on: the line names it, and the checkbox is gone.
		$html = $this->translate_page();
		$this->assertStringContainsString( 'New pages and posts in English are translated into German with WordPress AI a few minutes after they are published.', $this->text( $html ) );
		$this->assertStringNotContainsString( 'name="auto_translate_new"', $html );
	}

	public function test_the_translate_page_keeps_the_box_ticked_when_it_comes_back(): void {
		self::factory()->post->create(
			array(
				'post_title'   => 'Garden note',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:paragraph --><p>Water the beds in the morning.</p><!-- /wp:paragraph -->',
			)
		);

		// The person ticked the box, chose drafts and clicked Translate without asking for the new estimate.
		$ticked = array(
			'auto_translate_new' => '1',
			'publish'            => 'draft',
		);
		$this->assertSame( '', $this->start( $this->translate_page(), $ticked ) );
		$this->assertNull( $this->stored(), 'Nothing started, so nothing changed.' );

		$html = $this->translate_page();
		$this->assertStringContainsString( 'The choice changed since the estimate on screen.', $this->text( $html ) );
		$this->assertMatchesRegularExpression( '/<input type="checkbox" id="sitechorus-translate-auto-translate-new" name="auto_translate_new" value="1" checked/', $html, 'Still ticked.' );

		// Translate again as the page shows it: the run starts and German has the setting on.
		$redirect = $this->start( $html, $ticked );
		$this->assertStringContainsString( 'notice=started', $redirect );
		$this->assertSame( 'wordpress-ai', $this->stored()['source'] ?? null );
	}

	public function test_without_the_box_ticked_nothing_changes_and_a_refusal_shows_on_the_job_screen(): void {
		self::factory()->post->create(
			array(
				'post_title'   => 'Garden note',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:paragraph --><p>Water the beds in the morning.</p><!-- /wp:paragraph -->',
			)
		);

		$this->start( $this->translate_page(), array() );
		$this->assertNull( $this->stored(), 'Unticked, nothing changes.' );

		// Someone who may start runs but not manage languages gets no checkbox; a forged one is refused, and the run goes on.
		$translator = self::factory()->user->create( array( 'role' => 'editor' ) );
		get_userdata( $translator )->add_cap( 'sitechorus_translate' );
		wp_set_current_user( $translator );
		self::factory()->post->create(
			array(
				'post_title'   => 'Another note',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:paragraph --><p>Mulch keeps the soil moist.</p><!-- /wp:paragraph -->',
			)
		);
		$html = $this->translate_page();
		$this->assertStringNotContainsString( 'name="auto_translate_new"', $html );

		$redirect = $this->start( $html, array( 'auto_translate_new' => '1' ) );
		$this->assertStringContainsString( 'notice=started', $redirect );
		$this->assertStringContainsString( 'auto_translate=failed', $redirect );
		$this->assertStringContainsString( 'edition=de', $redirect );
		$this->assertNull( $this->stored() );

		parse_str( (string) wp_parse_url( $redirect, PHP_URL_QUERY ), $query );
		$_GET = $query;
		ob_start();

		try {
			JobsScreen::render();
		} finally {
			$jobs = (string) ob_get_clean();
		}

		$this->assertStringContainsString( 'New pages and posts are not translated automatically yet. Turn it on on the language\'s page.', $this->text( $jobs ) );
		$this->assertMatchesRegularExpression( '/notice-warning[^>]*><p>New pages and posts are not translated automatically yet\. Turn it on on the language&#039;s page\. <a href="[^"]*view=edit[^"]*edition=de[^"]*">Edit German<\/a>/', $jobs );
	}
}
