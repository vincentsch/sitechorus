<?php
/**
 * What "Needs attention" names of automatic runs that did not start: only
 * posts that are still open, only those the reader may read, and thousands
 * of them without reading each one whole.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Admin\OverviewScreen;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\SiteStatus;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Jobs\AutoUpdateProblems;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Storage\RecordsTable;
use SiteChorus\Sync\WordCounts;
use SiteChorus\Tests\Support\JobsTestCase;

final class AutoUpdateProblemsTest extends JobsTestCase {

	/**
	 * Blocked posts of each feature.
	 */
	private const BLOCKED = 5000;

	/**
	 * Added to the number of a post for the ID of a new one, of an original
	 * whose translation is outdated, and of that translation.
	 */
	private const MISSING    = 700000;
	private const OUTDATED   = 710000;
	private const TRANSLATED = 720000;

	/**
	 * The administrator logged in.
	 *
	 * @var int
	 */
	private int $me;

	public function set_up(): void {
		parent::set_up();

		$this->me = get_current_user_id();
		delete_option( AutoUpdateProblems::OPTION );
	}

	public function tear_down(): void {
		MarketPages::forget();

		parent::tear_down();
	}

	/**
	 * Write rows straight into a table, and let the database count them, as
	 * it does by itself on a site in use.
	 *
	 * @param string       $table   Table.
	 * @param string       $columns Columns.
	 * @param list<string> $rows    Rows.
	 */
	private function insert( string $table, string $columns, array $rows ): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Fixed test data.
		foreach ( array_chunk( $rows, 1000 ) as $some ) {
			$wpdb->query( "INSERT INTO `{$table}` ({$columns}) VALUES " . implode( ', ', $some ) );
		}

		$wpdb->query( "ANALYZE TABLE `{$table}`" );
		// phpcs:enable
	}

	/**
	 * Thousands of posts without a German version, and as many whose German
	 * version is outdated, all of them blocked. Their words are counted
	 * already, as the background count does it.
	 */
	private function block_thousands(): void {
		global $wpdb;

		$date    = '2026-01-05 10:00:00';
		$posts   = array();
		$index   = array();
		$words   = array();
		$records = array();

		for ( $number = 1; $number <= self::BLOCKED; $number++ ) {
			foreach ( array( self::MISSING, self::OUTDATED, self::TRANSLATED ) as $kind ) {
				$id      = $kind + $number;
				$edition = self::TRANSLATED === $kind ? 'de' : 'en';
				$group   = self::MISSING === $kind ? '' : 'group-' . $number;
				$role    = match ( $kind ) {
					self::MISSING => '',
					self::OUTDATED => GroupMeta::ROLE_ORIGINAL,
					default => GroupMeta::ROLE_TRANSLATION,
				};
				$posts[] = "({$id}, '{$date}', '{$date}', '{$date}', '{$date}', 'Text', 'Note {$id}', '', '', '', '', 'publish', 'note-{$id}', 'post')";
				$index[] = "('post', {$id}, '{$edition}', 'post', '{$group}', '{$role}')";
				$words[] = "({$id}, '" . WordCounts::META . "', 'a:1:{s:5:\"words\";i:3;}')";
			}

			$records[] = '(' . ( self::TRANSLATED + $number ) . ', ' . ( self::OUTDATED + $number ) . ", 'de', 'baseline', 1, '{$date}', '{$date}')";
		}

		$this->insert( $wpdb->posts, 'ID, post_date, post_date_gmt, post_modified, post_modified_gmt, post_content, post_title, post_excerpt, to_ping, pinged, post_content_filtered, post_status, post_name, post_type', $posts );
		$this->insert( $wpdb->postmeta, 'post_id, meta_key, meta_value', $words );
		$this->insert( ( new IndexTable() )->name(), 'object_type, object_id, edition, subtype, group_id, role', $index );
		$this->insert( ( new RecordsTable() )->name(), 'target_id, source_id, edition, baseline_id, needs_update, created_at, updated_at', $records );
		IndexTable::changed();

		$problems = new AutoUpdateProblems();
		$problems->translation_blocked( 'wordpress-ai', 'de', range( self::MISSING + 1, self::MISSING + self::BLOCKED ), AutoUpdateProblems::CAUSE_EARLIER, '' );
		$problems->blocked( 'wordpress-ai', 'de', range( self::OUTDATED + 1, self::OUTDATED + self::BLOCKED ), AutoUpdateProblems::CAUSE_EARLIER, '' );
	}

	/**
	 * Do some work with an empty cache, and count what it takes.
	 *
	 * @param callable $work Work.
	 * @return array{answer:mixed,queries:int,rows:int,whole:int} What it returned, its queries, the rows the database read for them, and the posts read whole.
	 */
	private function measure( callable $work ): array {
		global $wpdb, $wp_object_cache;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Counters of the connection.
		$read = static fn (): int => (int) array_sum( $wpdb->get_col( "SHOW SESSION STATUS LIKE 'Handler_read%'", 1 ) );

		wp_cache_flush();
		$rows    = $read();
		$queries = $wpdb->num_queries;
		$answer  = $work();
		$queries = $wpdb->num_queries - $queries;

		return array(
			'answer'  => $answer,
			'queries' => $queries,
			'rows'    => $read() - $rows,
			'whole'   => count( $wp_object_cache->cache['posts'] ?? array() ),
		);
	}

	/**
	 * The sentences of the rows on "Needs attention" about automatic runs.
	 *
	 * @param list<array<string,mixed>> $rows Rows.
	 * @return list<string>
	 */
	private static function sentences( array $rows ): array {
		return array_values( array_column( array_filter( $rows, static fn ( array $row ): bool => str_starts_with( (string) $row['kind'], 'auto_' ) ), 'sentence' ) );
	}

	public function test_thousands_of_blocked_posts_are_counted_without_reading_them_whole(): void {
		$this->block_thousands();
		$sentences = array( '5,000 posts in German were not updated automatically.', '5,000 new posts were not translated into German automatically.' );

		$rows = $this->measure( fn (): array => ( new AutoUpdateProblems() )->rows( Actor::user( $this->me ) ) );
		$this->assertSame( $sentences, self::sentences( $rows['answer'] ) );
		$this->assertSame( array( 'Update the first 500', 'Translate the first 500' ), array_column( array_column( $rows['answer'], 'action' ), 'label' ) );
		$this->assertLessThan( 10, $rows['whole'], 'No post is read whole.' );
		$this->assertLessThan( 50, $rows['queries'] );
		$this->assertLessThan( 20 * 2 * self::BLOCKED, $rows['rows'] );

		$status = $this->measure( fn (): array => $this->data( $this->api( 'GET', '/status' ) ) );
		$this->assertSame( $sentences, self::sentences( $status['answer']['attention'] ) );
		$this->assertLessThan( 500, $status['whole'] );

		// Every one of them stays stored.
		( new AutoUpdateProblems() )->prune();
		$this->assertSame( array( self::BLOCKED, self::BLOCKED ), array_values( array_map( static fn ( array $problem ): int => count( $problem['posts'] ), ( new AutoUpdateProblems() )->all() ) ) );
	}

	/**
	 * A published post in English.
	 *
	 * @param string              $title Title.
	 * @param array<string,mixed> $more  More fields.
	 * @return int
	 */
	private function post( string $title, array $more = array() ): int {
		return self::factory()->post->create(
			$more + array(
				'post_title'  => $title,
				'post_author' => $this->me,
			)
		);
	}

	/**
	 * The posts the row of a language offers to translate, in order.
	 *
	 * @param string $edition Edition.
	 * @return list<int>
	 */
	private function offered( string $edition ): array {
		$rows = array_values( array_filter( ( new AutoUpdateProblems() )->rows( Actor::user( $this->me ) ), static fn ( array $row ): bool => $edition === $row['edition'] ) );
		preg_match_all( '/post%3A(\d+)/', (string) ( $rows[0]['action']['url'] ?? '' ), $found );

		return array_map( 'intval', $found[1] );
	}

	public function test_its_button_opens_the_translate_dialog_also_as_the_only_one(): void {
		$post     = $this->post( 'Open' );
		$problems = new AutoUpdateProblems();

		foreach ( array(
			AutoUpdateProblems::CAUSE_EARLIER   => 'button',
			AutoUpdateProblems::CAUSE_NOT_READY => '',
		) as $cause => $class ) {
			$problems->translation_blocked( 'wordpress-ai', 'de', array( $post ), $cause, '' );

			ob_start();
			OverviewScreen::render();
			$html = (string) ob_get_clean();

			$this->assertMatchesRegularExpression( '#<a' . ( '' === $class ? '' : ' class="' . $class . '"' ) . ' href="[^"]+" data-sitechorus-translate="[^"]*' . $post . '[^"]*" aria-haspopup="dialog">Translate it<#', $html, $cause );
		}
	}

	public function test_a_row_names_only_posts_that_are_still_open(): void {
		$this->add_edition(
			'de-at',
			'German (Austria)',
			true,
			array(
				'language'         => 'de-AT',
				'locale'           => 'de_AT',
				'address'          => array(
					'mode'   => 'prefix',
					'prefix' => 'at',
				),
				'fallback_edition' => 'de',
				'market'           => array(
					'country'  => 'AT',
					'currency' => 'EUR',
					'units'    => 'metric',
					'data'     => array(),
				),
				'content_policy'   => 'market_pages',
			)
		);
		( new SettingsService() )->update( Actor::system(), array( 'market_page_post_types' => array( 'page' ) ) );
		MarketPages::forget();

		$me         = Actor::user( $this->me );
		$page       = array( 'post_type' => 'page' );
		$open       = $this->post( 'Open' );
		$open_page  = $this->post( 'Open page', $page );
		$draft      = $this->post( 'Not public any more', array( 'post_status' => 'draft' ) + $page );
		$trashed    = $this->post( 'Trashed', $page );
		$left       = $this->post( 'Left in English', $page );
		$translated = $this->post( 'Translated', $page );
		$unfinished = $this->post( 'Translated as a draft', $page );
		$thrown     = $this->post( 'Translation thrown away', $page );
		wp_trash_post( $trashed );
		( new LeftUntranslated() )->set( $me, ObjectRef::post( $left ), 'de', true );
		( new LeftUntranslated() )->set( $me, ObjectRef::post( $left ), 'de-at', true );
		$this->copy( $translated );
		$this->copy( $unfinished, 'de', 'draft' );
		wp_trash_post( $this->copy( $thrown ) );
		$posts = array( $thrown, $open, $open_page, $draft, $trashed, $left, $translated, $unfinished, 999999999 );

		$problems = new AutoUpdateProblems();
		$problems->translation_blocked( 'wordpress-ai', 'de', $posts, AutoUpdateProblems::CAUSE_EARLIER, '' );
		$this->assertSame( array( $thrown, $open, $open_page, $draft ), $this->offered( 'de' ), 'One in the trash is no version.' );

		// German (Austria) shows pages from German, or from English where German has none, and no posts.
		$problems->translation_blocked( 'wordpress-ai', 'de-at', $posts, AutoUpdateProblems::CAUSE_EARLIER, '' );
		$document = ( new EditionRegistry() )->document();
		$austria  = $document->find( 'de-at' );
		$expected = array_values( array_filter( array( $thrown, $open, $open_page, $draft, $translated, $unfinished ), static fn ( int $id ): bool => null === ( new MarketPages() )->standing( get_post( $id ), $austria, $document ) ) );
		$this->assertNotContains( $open, $expected );
		$this->assertNotContains( $translated, $expected );
		$this->assertContains( $draft, $expected );
		$this->assertSame( $expected, $this->offered( 'de-at' ) );

		// What is in order leaves the list for good.
		$problems->prune();
		$this->assertSame( array( array( $thrown, $open, $open_page, $draft ), $expected ), array_values( array_column( $problems->all(), 'posts' ) ) );
	}

	public function test_a_row_tells_nobody_of_posts_they_may_not_read(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$other  = self::factory()->user->create( array( 'role' => 'author' ) );
		get_userdata( $author )->add_cap( Capabilities::TRANSLATE );
		get_userdata( $other )->add_cap( Capabilities::TRANSLATE );

		$public   = $this->post( 'Raised beds' );
		$secret   = $this->post( 'Our move to Lyon', array( 'post_author' => $author ) );
		$outdated = $this->post( 'Prices of next year', array( 'post_author' => $author ) );
		$this->assertSame( 'done', $this->work( $this->start_ai( array( $outdated ) ) )['status'] );
		$this->write( $outdated, 'New prices.' );

		$problems = new AutoUpdateProblems();
		$problems->translation_blocked( 'wordpress-ai', 'de', array( $public, $secret ), AutoUpdateProblems::CAUSE_EARLIER, '' );
		$problems->blocked( 'wordpress-ai', 'de', array( $outdated ), AutoUpdateProblems::CAUSE_EARLIER, '' );
		$stored = $problems->all();

		// Both posts of the author become private meanwhile.
		foreach ( array( $secret, $outdated ) as $post ) {
			wp_update_post(
				array(
					'ID'          => $post,
					'post_status' => 'private',
				)
			);
		}

		$rows = static fn ( int $user ): array => array_values( array_filter( ( new SiteStatus() )->attention( Actor::user( $user ) ), static fn ( array $row ): bool => str_starts_with( (string) $row['kind'], 'auto_' ) ) );
		$both = array( '1 post in German was not updated automatically.', '2 new posts were not translated into German automatically.' );

		$seen = $rows( $other );
		$this->assertSame( array( '1 new post was not translated into German automatically.' ), array_column( $seen, 'sentence' ) );
		$this->assertStringContainsString( 'post%3A' . $public, $seen[0]['action']['url'] );
		$this->assertStringNotContainsString( (string) $secret, (string) wp_json_encode( $seen ) );
		$this->assertStringNotContainsString( (string) $outdated, (string) wp_json_encode( $seen ) );

		$this->assertSame( $both, array_column( $rows( $author ), 'sentence' ), 'Their author reads them.' );
		$this->assertSame( $both, array_column( $rows( $this->me ), 'sentence' ), 'So does an administrator.' );
		$this->assertSame( $stored, $problems->all(), 'All of them stay stored.' );
	}
}
