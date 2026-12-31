<?php
/**
 * `wp sitechorus market-pages`: the list of a market language's pages, and
 * leaving a page out of it.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Cli;

use ReflectionProperty;
use SiteChorus\Cli\MarketPagesCommand;
use SiteChorus\Cli\Output;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Sync\WordCounts;
use SiteChorus\Tests\Support\MarketsTestCase;
use WP_CLI;
use WP_CLI\ExitException;
use WP_CLI\Loggers\Execution;

final class MarketPagesCommandTest extends MarketsTestCase {

	public static function set_up_before_class(): void {
		parent::set_up_before_class();

		// WP-CLI's helpers, which a real command line loads itself.
		if ( ! function_exists( 'WP_CLI\Utils\get_flag_value' ) ) {
			require_once dirname( __DIR__, 3 ) . '/vendor/wp-cli/wp-cli/php/utils.php';
		}
	}

	/**
	 * Run a command and read what it printed and its exit code.
	 *
	 * @param callable $command The command.
	 * @return array{0:string,1:int}
	 */
	private function output( callable $command ): array {
		( new ReflectionProperty( WP_CLI::class, 'capture_exit' ) )->setValue( null, true );
		$code = 0;
		ob_start();

		try {
			$command();
		} catch ( ExitException $exit ) {
			$code = $exit->getCode();
		} finally {
			$output = (string) ob_get_clean();
		}

		return array( $output, $code );
	}

	/**
	 * Run a command and read its JSON.
	 *
	 * @param callable $command The command.
	 * @return array<string,mixed>
	 */
	private function answer( callable $command ): array {
		$data = json_decode( $this->output( $command )[0], true );
		$this->assertIsArray( $data );

		return $data;
	}

	public function test_list_prints_every_market_page_with_its_market_address(): void {
		// More than one read of the content list holds.
		$pages = EditionContext::creating_in(
			'de',
			static fn (): array => self::factory()->post->create_many(
				201,
				array(
					'post_type'   => 'page',
					'post_status' => 'publish',
				)
			)
		);
		MarketPages::forget();

		$list = $this->answer( static fn () => ( new MarketPagesCommand() )->list_pages( array(), array( 'edition' => 'de-at' ) ) );

		$this->assertSame( 'de-at', $list['edition'] );
		$this->assertSame( 201, $list['count'] );
		$this->assertSame( $pages, array_column( $list['items'], 'id' ) );

		$last = $list['items'][200];
		$this->assertSame( 'de', $last['edition'] );
		$this->assertSame( 'market_page', $last['translations']['de-at']['status'] );
		$this->assertSame( 'http://example.org/at/' . get_post( $pages[200] )->post_name . '/', $last['translations']['de-at']['url'] );
	}

	public function test_the_table_shows_each_page_with_its_market_address(): void {
		$page = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_title' => 'Ratgeber',
				'post_name'  => 'ratgeber',
			)
		);
		delete_post_meta( $page, WordCounts::META );
		WP_CLI::set_logger( new Execution() );

		try {
			list( $table ) = $this->output(
				static fn () => ( new MarketPagesCommand() )->list_pages(
					array(),
					array(
						'edition' => 'de-at',
						'format'  => 'table',
					)
				)
			);
		} finally {
			WP_CLI::set_logger( null );
		}

		$this->assertMatchesRegularExpression( '/kind\s*\|?\s*id\s*\|?\s*type\s*\|?\s*title\s*\|?\s*edition\s*\|?\s*url/', $table );
		$this->assertMatchesRegularExpression( '#post\s*\|?\s*' . $page . '\s*\|?\s*page\s*\|?\s*Ratgeber\s*\|?\s*de\s*\|?\s*http://example\.org/at/ratgeber/#', $table );
		$this->assertSame( '', get_post_meta( $page, WordCounts::META, true ), 'The table shows no words, so it counts none.' );
	}

	public function test_the_list_gives_the_words_as_the_content_list_does(): void {
		$page = $this->post_in(
			'de',
			array(
				'post_type'    => 'page',
				'post_title'   => 'Ratgeber',
				'post_content' => '<!-- wp:paragraph --><p>Drei Worte hier.</p><!-- /wp:paragraph -->',
			)
		);
		delete_post_meta( $page, WordCounts::META );

		$list = $this->answer( static fn () => ( new MarketPagesCommand() )->list_pages( array(), array( 'edition' => 'de-at' ) ) );

		$this->assertSame( WordCounts::of( get_post( $page ) ), $list['items'][0]['words'] );
	}

	public function test_list_names_archives_too_and_either_kind_alone(): void {
		$ids  = $this->add_topics();
		$list = fn ( array $options = array() ): array => array_map(
			static fn ( array $item ): array => array( $item['kind'], $item['id'], $item['translations']['de-at']['url'] ),
			$this->answer( static fn () => ( new MarketPagesCommand() )->list_pages( array(), array( 'edition' => 'de-at' ) + $options ) )['items']
		);

		$pages = array(
			array( 'post', $ids['handmuehle'], 'http://example.org/at/handmuehle/' ),
			array( 'post', $ids['filterpapier'], 'http://example.org/at/filterpapier/' ),
		);
		// The English original stands for its group; German (Austria) shows the German topic.
		$archives = array( array( 'term', $ids['grinders'], 'http://example.org/at/topic/muehlen/' ) );

		$this->assertSame( array_merge( $pages, $archives ), $list() );
		$this->assertSame( $pages, $list( array( 'kind' => 'post' ) ) );
		$this->assertSame( $archives, $list( array( 'kind' => 'term' ) ) );
	}

	public function test_leaving_a_page_out_takes_it_off_the_list_until_it_is_shown_again(): void {
		$page    = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_title' => 'Impressum',
				'post_name'  => 'impressum',
			)
		);
		$listed  = fn (): int => $this->answer( static fn () => ( new MarketPagesCommand() )->list_pages( array(), array( 'edition' => 'de-at' ) ) )['count'];
		$command = fn ( array $options ): array => $this->answer( static fn () => ( new MarketPagesCommand() )->leave_out( array( (string) $page ), array( 'edition' => 'de-at' ) + $options ) );
		$this->assertSame( 1, $listed() );

		$dry = $command( array( 'dry-run' => true ) );
		$this->assertTrue( $dry['dry_run'] );
		$this->assertSame( 1, $listed(), 'A dry run changes nothing.' );

		$out = $command( array() );
		$this->assertTrue( $out['changed'] );
		$this->assertFalse( $out['shown'] );
		$this->assertSame( 'left_untranslated', $out['status'] );
		$this->assertSame( array( '/at/impressum/ now leads to /de/impressum/.' ), $out['summary'] );
		$this->assertSame( 0, $listed() );

		$again = $command( array( 'undo' => true ) );
		$this->assertTrue( $again['shown'] );
		$this->assertSame( 'market_page', $again['status'] );
		$this->assertSame( 1, $listed() );
	}

	public function test_an_unknown_language_is_not_found(): void {
		list( $output, $code ) = $this->output( static fn () => ( new MarketPagesCommand() )->list_pages( array(), array( 'edition' => 'xx' ) ) );

		$this->assertSame( Output::EXIT_NOT_FOUND, $code );
		$this->assertSame( 'sitechorus_edition_not_found', json_decode( $output, true )['error']['code'] ?? $output );
	}
}
