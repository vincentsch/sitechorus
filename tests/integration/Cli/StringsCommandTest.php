<?php
/**
 * `wp sitechorus strings` and `wp sitechorus translate --kind=string`.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Cli;

use SiteChorus\Cli\StringsCommand;
use SiteChorus\Cli\TranslateCommand;
use SiteChorus\Jobs\Selection;
use SiteChorus\Strings\Compiler;
use SiteChorus\Tests\Support\EditionsTestCase;
use SiteChorus\Tests\Support\StringsFixtures;
use WP_Translation_File;

final class StringsCommandTest extends EditionsTestCase {

	use StringsFixtures;

	public static function set_up_before_class(): void {
		parent::set_up_before_class();

		// WP-CLI's helpers, which a real command line loads itself.
		if ( ! function_exists( 'WP_CLI\Utils\get_flag_value' ) ) {
			require_once dirname( __DIR__, 3 ) . '/vendor/wp-cli/wp-cli/php/utils.php';
		}
	}

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German', true, array( 'locale' => 'de_DE' ) );
		$this->use_birkenhof();
		wp_set_current_user( 0 );
	}

	public function tear_down(): void {
		$this->clean_up_strings();

		parent::tear_down();
	}

	/**
	 * Run a command and decode what it printed.
	 *
	 * @param callable $command The command.
	 * @return array<string,mixed>
	 */
	private function run_command( callable $command ): array {
		ob_start();

		try {
			$command();
		} finally {
			$output = (string) ob_get_clean();
		}

		$data = json_decode( $output, true );
		$this->assertIsArray( $data, $output );
		$this->assertSame( 1, $data['schema_version'] ?? null );

		return $data;
	}

	public function test_list_says_to_scan_first_until_a_scan_finished(): void {
		$before = $this->run_command( static fn () => ( new StringsCommand() )->list_( array(), array( 'edition' => 'de' ) ) );
		$this->assertSame( array(), $before['items'] );
		$this->assertSame( 'wp sitechorus strings scan', $before['next_step']['wp_cli'] );
		$this->assertSame( 'sitechorus strings scan', $before['next_step']['cli'] );

		$this->run_command( static fn () => ( new StringsCommand() )->scan( array(), array() ) );

		$after = $this->run_command( static fn () => ( new StringsCommand() )->list_( array(), array( 'edition' => 'de' ) ) );
		$this->assertNotSame( array(), $after['items'] );
		$this->assertArrayHasKey( 'next_step', $after );
		$this->assertNull( $after['next_step'] );
	}

	public function test_scan_list_and_set_give_the_apis_results(): void {
		$scan = $this->run_command( static fn () => ( new StringsCommand() )->scan( array(), array() ) );
		$this->assertSame( 'done', $scan['scan']['status'], 'The command line scans right away.' );
		$this->assertGreaterThan( 10, $scan['scan']['found'] );

		$list = $this->run_command(
			static fn () => ( new StringsCommand() )->list_(
				array(),
				array(
					'edition' => 'de',
					'search'  => 'Designed with',
				)
			)
		);
		$this->assertSame( 'Designed with %s', $list['items'][0]['text'] );
		$this->assertSame( array( '%s' ), $list['items'][0]['placeholders'] );
		$this->assertArrayHasKey( 'files', $list );
		$id = (string) $list['items'][0]['id'];

		$dry = $this->run_command(
			static fn () => ( new StringsCommand() )->set(
				array( $id, 'Gestaltet mit %s' ),
				array(
					'edition' => 'de',
					'dry-run' => true,
				)
			)
		);
		$this->assertTrue( $dry['dry_run'] );
		$this->assertFileDoesNotExist( Compiler::file( 'de', 'birkenhof' ) );

		$set = $this->run_command( static fn () => ( new StringsCommand() )->set( array( $id, 'Gestaltet mit %s' ), array( 'edition' => 'de' ) ) );
		$this->assertSame( 'Gestaltet mit %s', $set['string']['translation']['text'] );
		$this->assertSame( 'Gestaltet mit %s', WP_Translation_File::create( Compiler::file( 'de', 'birkenhof' ) )->translate( 'Designed with %s' ) );

		// One text per plural form.
		$comments = $this->run_command( static fn () => ( new StringsCommand() )->list_( array(), array( 'search' => '%d comment' ) ) )['items'][0];
		$plural   = $this->run_command( static fn () => ( new StringsCommand() )->set( array( (string) $comments['id'], '%d Kommentar', '%d Kommentare' ), array( 'edition' => 'de' ) ) );
		$this->assertSame( array( '%d Kommentar', '%d Kommentare' ), $plural['string']['translation']['plural'] );

		// An empty text removes the translation.
		$removed = $this->run_command( static fn () => ( new StringsCommand() )->set( array( $id, '' ), array( 'edition' => 'de' ) ) );
		$this->assertNull( $removed['string']['translation'] );
	}

	public function test_list_filters_by_the_words_of_the_context(): void {
		$this->run_command( static fn () => ( new StringsCommand() )->scan( array(), array() ) );

		// WP-CLI keeps `--context` for itself (which WordPress context to load), so the option is `--gettext-context`.
		$list = $this->run_command(
			static fn () => ( new StringsCommand() )->list_(
				array(),
				array(
					'edition'         => 'de',
					'gettext-context' => 'button',
				)
			)
		);

		$this->assertSame( array( 'Read more' ), array_column( $list['items'], 'text' ) );
		$this->assertSame( array( 'button' ), array_column( $list['items'], 'context' ) );
		$this->assertSame( 1, $list['counts']['all'] );
	}

	public function test_translate_selects_texts_by_id_or_the_untranslated_ones(): void {
		$by_id = TranslateCommand::requests( array( 12, 13 ), 'string', array( 'de' ), 'wordpress-ai', '', null );
		$this->assertSame( array( 'strings' => array( 'ids' => array( 12, 13 ) ) ), $by_id[0]( null )->selection->to_array() );

		$untranslated = TranslateCommand::requests( array(), 'string', array( 'de', 'fr' ), 'wordpress-ai', 'untranslated', null );
		$this->assertCount( 1, $untranslated, 'One run for every language.' );
		$selection = $untranslated[0]( null )->selection;
		$this->assertSame( Selection::STRINGS, $selection->kind );
		$this->assertSame( array( 'status' => 'untranslated' ), $selection->filter );
		$this->assertSame( array( 'de', 'fr' ), $untranslated[0]( null )->editions );
	}
}
