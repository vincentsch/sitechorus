<?php
/**
 * Titles are plain text in every answer that is not HTML: runs, estimates,
 * items, the parts document, Activity, Needs attention and the content
 * answers, also when WordPress stores a title or a name with an entity.
 * Screens print them escaped, also a title that reads as markup once its
 * entities are decoded.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Admin\ActivityScreen;
use SiteChorus\Admin\CompareScreen;
use SiteChorus\Admin\JobsScreen;
use SiteChorus\Admin\OverviewScreen;
use SiteChorus\Admin\Screens;
use SiteChorus\Admin\TranslationsScreen;
use SiteChorus\Editor\ListColumns;
use SiteChorus\Editor\PostList;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Storage\RecordsTable;
use SiteChorus\Tests\Support\JobsTestCase;

final class PlainTitlesTest extends JobsTestCase {

	private const TITLE = 'It\'s a "notebook" & more';

	/**
	 * A published page with a title WordPress shows with curly quotes and
	 * entities on a web page (`get_the_title()`).
	 *
	 * @return int
	 */
	private function page(): int {
		return self::factory()->post->create(
			array(
				'post_title'   => self::TITLE,
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:paragraph --><p>Pages for notes, sketches and lists.</p><!-- /wp:paragraph -->',
			)
		);
	}

	/**
	 * Activity messages of the action, oldest first.
	 *
	 * @param string $action Action.
	 * @return list<string>
	 */
	private function messages( string $action ): array {
		global $wpdb;

		return array_map( 'strval', $wpdb->get_col( $wpdb->prepare( 'SELECT message FROM %i WHERE action = %s ORDER BY id ASC', ( new ActivityLog() )->name(), $action ) ) );
	}

	/**
	 * What a screen prints.
	 *
	 * @param array<string,string> $query  Query arguments.
	 * @param callable             $render Prints the screen.
	 * @return string HTML.
	 */
	private static function printed( array $query, callable $render ): string {
		$_GET = $query;
		ob_start();

		try {
			$render();
		} finally {
			$html = (string) ob_get_clean();
			$_GET = array();
		}

		return $html;
	}

	/**
	 * The titles the Translate buttons of a page give the dialog.
	 *
	 * @param string $html Page.
	 * @return list<string>
	 */
	private static function dialog_titles( string $html ): array {
		preg_match_all( '/data-sitechorus-translate="([^"]*)"/', $html, $found );
		$titles = array();

		foreach ( $found[1] as $attribute ) {
			$data = json_decode( html_entity_decode( $attribute, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), true );

			if ( is_array( $data ) && isset( $data['title'] ) ) {
				$titles[] = (string) $data['title'];
			}
		}

		return $titles;
	}

	public function test_a_title_with_quotes_and_an_ampersand_is_plain_text_in_every_answer(): void {
		$this->assertStringContainsString( '&#8217;', get_the_title( $this->page() ), 'WordPress turns the apostrophe into an entity for web pages.' );

		$page = $this->page();
		$body = array(
			'selection' => array( 'ids' => array( $page ) ),
			'editions'  => array( 'de' ),
			'source'    => 'wordpress-ai',
		);
		$run  = '"' . self::TITLE . '" into German with WordPress AI';

		$parts = $this->data( $this->api( 'GET', "/content/post/{$page}/segments", array( 'edition' => 'de' ) ) );
		$this->assertSame( self::TITLE, $parts['object']['title'], 'The parts document names the page as plain text.' );

		$estimate = $this->data( $this->api( 'POST', '/jobs/estimate', array(), $body ) );
		$this->assertSame( $run, $estimate['title'] );

		$dry_run = $this->estimate( $body );
		$this->assertSame( $run, $dry_run['estimate']['title'] );

		$started = $this->data( $this->api( 'POST', '/jobs', array(), $body + array( 'confirm_estimate' => $dry_run['estimate']['id'] ) ) );
		$this->assertSame( $run, $started['job']['title'] );

		$job = $this->work( (string) $started['job']['id'] );
		$this->assertSame( 'done', $job['status'] );
		$this->assertSame( $run, $job['title'] );
		$this->assertSame( self::TITLE, $job['items'][0]['title'] );
		$this->assertSame( $run, $this->data( $this->api( 'GET', '/jobs' ) )['items'][0]['title'], 'The list names it the same way.' );

		$this->assertSame( array( 'Started a run: ' . $run . '.' ), $this->messages( 'run_started' ) );
		$this->assertMatchesRegularExpression( '/^WordPress AI translated "' . preg_quote( self::TITLE, '/' ) . '" into German\. \d+ words?\.$/', $this->messages( 'run_finished' )[0] );
		$activity = $this->data( $this->api( 'GET', '/activity' ) );
		$this->assertStringNotContainsString( '&#', (string) wp_json_encode( $activity ), 'No sentence in Activity carries an HTML entity.' );
		$this->assertStringContainsString( '"' . self::TITLE . '"', implode( ' ', array_column( $activity['items'], 'message' ) ) );

		// A part the person edited whose original changed: a decision under Needs attention.
		$records = new RecordsTable();
		$record  = $records->for_target( (int) $job['items'][0]['translation'] );
		$this->assertNotNull( $record );
		$records->save_state( $record->id, 'outdated', true, 1, 12, array(), '', '' );

		$decision = array_values( array_filter( $this->data( $this->api( 'GET', '/status' ) )['attention'], static fn ( array $row ): bool => 'decision' === $row['kind'] ) );
		$this->assertSame( '"' . self::TITLE . '" in German needs a decision: you edited a part whose original changed.', $decision[0]['sentence'] );

		// The Jobs screen prints the same title escaped.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET = array(
			'page' => Screens::JOBS,
			'job'  => (string) $job['id'],
		);
		ob_start();

		try {
			JobsScreen::render();
		} finally {
			$html = (string) ob_get_clean();
			$_GET = array();
		}

		$this->assertStringContainsString( esc_html( $run ), $html );
		$this->assertGreaterThan( 1, substr_count( $html, esc_html( self::TITLE ) ), 'The run and its item are named escaped.' );
		$this->assertStringNotContainsString( self::TITLE, $html, 'Never printed raw.' );
		$this->assertStringNotContainsString( '&amp;#', $html, 'Nor escaped twice.' );
	}

	public function test_a_title_and_a_name_stored_with_an_entity_are_plain_text_in_the_content_answers(): void {
		// WordPress stores "&" as "&amp;" in a title saved by someone without `unfiltered_html`, and in every term name.
		$page = self::factory()->post->create(
			array(
				'post_title'   => 'Tom &amp; Jerry',
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:paragraph --><p>A cat and a mouse.</p><!-- /wp:paragraph -->',
			)
		);
		$term = self::factory()->category->create( array( 'name' => 'Tips & Tricks' ) );
		$this->assertSame( 'Tom &amp; Jerry', get_post( $page )->post_title );
		$this->assertSame( 'Tips &amp; Tricks', get_term( $term )->name );

		$titles = fn ( string $kind ): array => array_column( $this->data( $this->api( 'GET', '/content', array( 'kind' => $kind ) ) )['items'], 'title', 'id' );
		$this->assertSame( 'Tom & Jerry', $titles( 'post' )[ $page ] );
		$this->assertSame( 'Tips & Tricks', $titles( 'term' )[ $term ] );
		$this->assertSame( 'Tom & Jerry', $this->data( $this->api( 'GET', "/content/post/{$page}" ) )['title'] );
		$this->assertSame( 'Tips & Tricks', $this->data( $this->api( 'GET', "/content/term/{$term}" ) )['title'] );

		$copy = $this->data( $this->api( 'POST', "/content/post/{$page}/translations", array(), array( 'edition' => 'de' ) ) );
		$this->assertSame( 'Tom & Jerry', $copy['post']['title'], 'A copy names its new post as plain text.' );
		$this->assertSame( 'Tips & Tricks', $this->data( $this->api( 'POST', "/content/term/{$term}/translations", array(), array( 'edition' => 'de' ) ) )['term']['title'] );

		$item = $this->data( $this->api( 'GET', "/content/post/{$page}" ) );
		$this->assertSame( $item['title'], $item['members']['de']['title'], 'The item and its German copy read the same way.' );
		$this->assertStringNotContainsString( '&amp;', (string) wp_json_encode( $this->data( $this->api( 'GET', '/content' ) ) ) );

		// The Translations screen prints the title escaped, once.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET = array( 'page' => Screens::TRANSLATIONS );
		ob_start();

		try {
			TranslationsScreen::render();
		} finally {
			$html = (string) ob_get_clean();
			$_GET = array();
		}

		$this->assertStringContainsString( '>Tom &amp; Jerry</a>', $html );
		$this->assertStringNotContainsString( 'Tom & Jerry', $html, 'Never printed raw.' );
		$this->assertStringNotContainsString( '&amp;amp;', $html, 'Nor escaped twice.' );
	}

	public function test_a_title_that_reads_as_markup_is_printed_as_text_on_every_screen(): void {
		$plain = '<img src=x onerror=alert(1)>';
		// A language the page is not translated into, so the screens offer to translate it.
		$this->add_edition( 'fr', 'French' );
		$page = self::factory()->post->create(
			array(
				'post_title'   => '&lt;img src=x onerror=alert(1)&gt;',
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:paragraph --><p>Pages for notes, sketches and lists.</p><!-- /wp:paragraph -->',
			)
		);
		$this->assertSame( '&lt;img src=x onerror=alert(1)&gt;', get_post( $page )->post_title );

		$body    = array(
			'selection' => array( 'ids' => array( $page ) ),
			'editions'  => array( 'de' ),
			'source'    => 'wordpress-ai',
		);
		$dry_run = $this->estimate( $body );
		$started = $this->data( $this->api( 'POST', '/jobs', array(), $body + array( 'confirm_estimate' => $dry_run['estimate']['id'] ) ) );
		$job     = $this->work( (string) $started['job']['id'] );
		$this->assertSame( 'done', $job['status'] );
		$this->assertSame( $plain, $job['items'][0]['title'], 'The answer names the page as plain text.' );

		// A part the person edited whose original changed: a decision under Needs attention.
		$records = new RecordsTable();
		$record  = $records->for_target( (int) $job['items'][0]['translation'] );
		$this->assertNotNull( $record );
		$records->save_state( $record->id, 'outdated', true, 1, 12, array(), '', '' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$GLOBALS['wp_query'] = new \WP_Query( // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Sets up the list of pages as WordPress does.
			array(
				'post__in'  => array( $page ),
				'post_type' => 'page',
			)
		);
		$screens             = array(
			'Jobs'         => self::printed(
				array(
					'page' => Screens::JOBS,
					'job'  => (string) $job['id'],
				),
				array( JobsScreen::class, 'render' )
			),
			'Overview'     => self::printed( array( 'page' => Screens::OVERVIEW ), array( OverviewScreen::class, 'render' ) ),
			'Activity'     => self::printed( array( 'page' => Screens::ACTIVITY ), array( ActivityScreen::class, 'render' ) ),
			'Compare'      => self::printed(
				array(
					'page'    => Screens::COMPARE,
					'kind'    => 'post',
					'id'      => (string) $page,
					'edition' => 'de',
				),
				array( CompareScreen::class, 'render' )
			),
			'Translations' => self::printed( array( 'page' => Screens::TRANSLATIONS ), array( TranslationsScreen::class, 'render' ) ),
			'Pages'        => self::printed( array(), static fn () => PostList::render_cell( ListColumns::COLUMN, $page ) ) . implode( ' ', PostList::row_actions( array(), get_post( $page ) ) ),
		);

		foreach ( $screens as $screen => $html ) {
			$this->assertStringNotContainsStringIgnoringCase( '<img', $html, $screen . ': no image reaches the page.' );
			$this->assertStringNotContainsString( '&amp;lt;', $html, $screen . ': nor is the title escaped twice.' );
		}

		$this->assertStringContainsString( esc_html( $plain ), $screens['Jobs'] );
		$this->assertStringContainsString( esc_html( '"' . $plain . '" in German needs a decision' ), $screens['Overview'] );
		$this->assertStringContainsString( esc_html( 'started a run: "' . $plain . '" into German' ), $screens['Activity'] );
		$this->assertStringContainsString( esc_html( $plain ), $screens['Compare'] );

		foreach ( array( 'Compare', 'Translations', 'Pages' ) as $screen ) {
			// The site's default category has its own row on Translations.
			$titles = array_values( array_diff( self::dialog_titles( $screens[ $screen ] ), array( 'Uncategorized' ) ) );
			$this->assertNotSame( array(), $titles, $screen . ' has a Translate button for French.' );
			$this->assertSame( array_fill( 0, count( $titles ), $plain ), $titles, $screen . ': the dialog gets the plain title.' );
		}
	}
}
