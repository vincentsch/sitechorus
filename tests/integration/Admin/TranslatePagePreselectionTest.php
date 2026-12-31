<?php
/**
 * The source the Translate dialog's page chooses, in the order the dialog
 * preselects one: the source asked for and the last one used when they
 * can run, then a source that translates and is known to be ready, then
 * one not checked yet, then By hand.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Admin;

use SiteChorus\Admin\Screens;
use SiteChorus\Admin\TranslatePage;
use SiteChorus\Admin\TranslationsScreen;
use SiteChorus\Jobs\RunChoices;
use SiteChorus\Sources\SourceChecks;
use SiteChorus\Sources\UnSpar\Connection;
use SiteChorus\Tests\Support\UnSparRunsTestCase;

final class TranslatePagePreselectionTest extends UnSparRunsTestCase {

	/**
	 * The person at the screen.
	 *
	 * @var int
	 */
	private int $person;

	/**
	 * The post to translate.
	 *
	 * @var int
	 */
	private int $post;

	public function set_up(): void {
		parent::set_up();

		$this->person = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->person );
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		TranslatePage::handle();

		$this->post = self::factory()->post->create(
			array(
				'post_title'   => 'Watering tomatoes',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:paragraph --><p>Water the beds in the morning.</p><!-- /wp:paragraph -->',
			)
		);
	}

	public function tear_down(): void {
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();

		parent::tear_down();
	}

	/**
	 * The dialog's page for the post into German.
	 *
	 * @param array<string,string> $query More of the query, such as `source`.
	 * @return string HTML.
	 */
	private function page( array $query = array() ): string {
		$_GET = $query + array(
			'page'     => Screens::TRANSLATIONS,
			'view'     => 'translate',
			'objects'  => 'post:' . $this->post,
			'editions' => 'de',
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
	 * The source the page chose.
	 *
	 * @param string $html The page.
	 * @return string Source ID.
	 */
	private function chosen( string $html ): string {
		preg_match_all( '/name="source" value="([^"]+)" checked/', $html, $checked );
		$this->assertCount( 1, $checked[1], 'One source is chosen.' );

		return $checked[1][0];
	}

	/**
	 * UnSpar as never connected.
	 */
	private function disconnect_unspar(): void {
		delete_option( Connection::OPTION );
	}

	public function test_a_source_known_to_be_ready_comes_before_one_not_checked_yet(): void {
		$this->assertNull( ( new SourceChecks() )->get( 'wordpress-ai' ), 'WordPress AI was never checked.' );

		$html = $this->page();
		$this->assertSame( 'unspar', $this->chosen( $html ) );
		$this->assertMatchesRegularExpression( '/name="estimate_source" value="unspar"/', $html, 'Its estimate is on screen.' );
		$this->assertStringNotContainsString( 'is not ready', $html );
		$this->assertSame( 0, $this->ai->checks, 'WordPress AI was not checked on the way.' );

		// Without a ready source that translates, the one not checked yet.
		$this->disconnect_unspar();
		$this->assertSame( 'wordpress-ai', $this->chosen( $this->page() ) );
	}

	public function test_the_source_asked_for_and_the_last_one_used_come_first_when_they_can_run(): void {
		$this->assertSame( 'wordpress-ai', $this->chosen( $this->page( array( 'source' => 'wordpress-ai' ) ) ) );

		RunChoices::remember( $this->person, 'manual', array( 'de' ), null );
		$this->assertSame( 'manual', $this->chosen( $this->page() ) );
		$this->assertSame( 'unspar', $this->chosen( $this->page( array( 'source' => 'unspar' ) ) ), 'The source asked for comes before the last one used.' );

		// A source asked for or used last that cannot run is passed over.
		$this->disconnect_unspar();
		$this->assertSame( 'manual', $this->chosen( $this->page( array( 'source' => 'unspar' ) ) ) );
		RunChoices::remember( $this->person, 'unspar', array( 'de' ), null );
		$this->assertSame( 'wordpress-ai', $this->chosen( $this->page() ) );
	}

	public function test_a_source_that_is_not_ready_is_never_chosen(): void {
		$this->disconnect_unspar();
		( new SourceChecks() )->store( 'wordpress-ai', false, 'no_ai_provider' );

		$html = $this->page( array( 'source' => 'wordpress-ai' ) );
		$this->assertSame( 'manual', $this->chosen( $html ) );
		$this->assertMatchesRegularExpression( '/name="source" value="wordpress-ai" disabled/', $html );
		$this->assertStringContainsString( 'Connect an AI provider that writes text in WordPress&#039;s AI settings, then test the source again.', $html );
	}
}
