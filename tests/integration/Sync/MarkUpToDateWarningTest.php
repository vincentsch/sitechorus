<?php
/**
 * Marking as up to date warns about parts that still have the original's
 * text, everywhere one translation is marked on its own.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Sync;

use SiteChorus\Admin\Screens;
use SiteChorus\Admin\TranslationsScreen;
use SiteChorus\Cli\MarkUpToDateCommand;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Sync\Sync;
use SiteChorus\Tests\Support\PartScreensTestCase;
use WP_CLI;

final class MarkUpToDateWarningTest extends PartScreensTestCase {

	private const DRY_RUN = '2 parts still have the same text as the German original, such as "Blutzucker messen und notieren". Check them side by side before you mark the translation as up to date.';

	private const MARKED = '2 parts still had the same text as the German original, such as "Blutzucker messen und notieren". Marking did not change them: edit them side by side, or translate the page again.';

	/**
	 * A published German original with a paragraph and a list.
	 *
	 * @param string $slug Its address.
	 * @return int
	 */
	private function german_original( string $slug = 'blutzucker-im-alltag-messen' ): int {
		$items = '';
		foreach ( array( 'Blutzucker messen und notieren', 'Insulin richtig lagern', 'Typ 1', '120', 'Anna Schmidt', 'Mit dem Arzt sprechen' ) as $item ) {
			$items .= "<!-- wp:list-item -->\n<li>{$item}</li>\n<!-- /wp:list-item -->";
		}

		return (int) EditionContext::creating_in(
			'de',
			fn (): int => self::factory()->post->create(
				array(
					'post_title'   => 'Blutzucker im Alltag',
					'post_name'    => $slug,
					'post_status'  => 'publish',
					'post_author'  => $this->person,
					'post_content' => "<!-- wp:paragraph -->\n<p>Wer Diabetes hat, misst den Blutzucker oft.</p>\n<!-- /wp:paragraph -->\n\n"
						. "<!-- wp:list -->\n<ul class=\"wp-block-list\">{$items}</ul>\n<!-- /wp:list -->",
				)
			)
		);
	}

	/**
	 * An English translation of a German original in which the title, the
	 * paragraph and the last list item are translated and the rest is still
	 * German, at the original's address.
	 *
	 * @param int $original The German original.
	 * @return int
	 */
	private function partly_translated( int $original ): int {
		global $wpdb;

		$translation = $this->copy( $original, 'en' );
		$texts       = array(
			'im Alltag'    => 'Blood sugar in daily life',
			'Wer Diabetes' => 'People with diabetes measure their blood sugar often.',
			'Mit dem Arzt' => 'Talk to your doctor',
		);
		$by_key      = array();

		foreach ( $texts as $phrase => $text ) {
			$by_key[ $this->key_of( $translation, $phrase ) ] = $text;
		}

		$this->edit_parts( $translation, $by_key );

		// The address the original has, with more than three words.
		$wpdb->update( $wpdb->posts, array( 'post_name' => get_post( $original )->post_name ), array( 'ID' => $translation ) );
		clean_post_cache( $translation );

		return $translation;
	}

	/**
	 * Mark the English translation over the API.
	 *
	 * @param int    $original The original.
	 * @param bool   $dry_run  Only report.
	 * @param string $edition  The translation's language.
	 * @return array<string,mixed>
	 */
	private function mark( int $original, bool $dry_run, string $edition = 'en' ): array {
		$response = $this->api(
			'POST',
			"/content/post/{$original}/mark-up-to-date",
			array(),
			array(
				'edition' => $edition,
				'dry_run' => $dry_run,
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $this->data( $response );
	}

	/**
	 * The Translations screen's confirm.
	 *
	 * @param list<int> $originals The checked rows.
	 * @return string Its visible text.
	 */
	private function translations_confirm( array $originals ): string {
		$_GET = array(
			'page'    => Screens::TRANSLATIONS,
			'view'    => 'mark',
			'edition' => 'en',
			'objects' => implode( ',', array_map( static fn ( int $id ): string => 'post:' . $id, $originals ) ),
		);
		ob_start();

		try {
			TranslationsScreen::render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	public function test_the_dry_run_and_the_mark_count_and_name_the_parts_still_in_the_original_language(): void {
		$original    = $this->german_original();
		$translation = $this->partly_translated( $original );
		$this->assertSame( get_post( $original )->post_name, get_post( $translation )->post_name, 'Both share one address.' );

		$dry  = $this->mark( $original, true );
		$same = $dry['same_as_original'];

		// "Typ 1", "120" and "Anna Schmidt" are still German too, but too short to count.
		$this->assertSame( 2, $same['count'] );
		$this->assertSame(
			array(
				array(
					'key'  => $this->key_of( $translation, 'Blutzucker messen' ),
					'text' => 'Blutzucker messen und notieren',
				),
				array(
					'key'  => $this->key_of( $translation, 'Insulin' ),
					'text' => 'Insulin richtig lagern',
				),
			),
			$same['parts']
		);
		$this->assertSame( self::DRY_RUN, $dry['summary'][0] );
		$this->assertCount( 3, $dry['summary'], 'The warning, what the mark would do, what happens next.' );
		$this->assertSame( $dry['next_change'], $dry['summary'][2] );

		$marked = $this->mark( $original, false );

		$this->assertSame( $same, $marked['same_as_original'] );
		$this->assertSame( self::MARKED, $marked['summary'][0] );
		$this->assertStringStartsWith( 'Marked the English translation of "Blutzucker im Alltag" as up to date', $marked['summary'][1] );
		$this->assertSame( 'up_to_date', $marked['status'], 'The mark goes ahead.' );
		$this->assertStringContainsString( 'Insulin richtig lagern', get_post( $translation )->post_content, 'Marking changed no text.' );

		$again = $this->mark( $original, true );
		$this->assertSame( $same, $again['same_as_original'], 'Marked, the parts still have the original\'s text.' );
	}

	public function test_a_translation_not_checked_yet_is_counted_the_same_way(): void {
		$original    = $this->german_original();
		$translation = $this->partly_translated( $original );
		$checked     = $this->mark( $original, true )['same_as_original'];

		( new Sync() )->tracking()->forget( $translation );

		$dry = $this->mark( $original, true );
		$this->assertSame( 'unknown_baseline', $dry['status'] );
		$this->assertSame( $checked, $dry['same_as_original'] );
		$this->assertSame( self::DRY_RUN, $dry['summary'][0] );

		$marked = $this->mark( $original, false );
		$this->assertSame( $checked, $marked['same_as_original'] );
		$this->assertSame( self::MARKED, $marked['summary'][0] );
	}

	public function test_nothing_counts_between_variants_of_one_language(): void {
		$this->add_edition(
			'de-at',
			'German (Austria)',
			true,
			array(
				'language' => 'de-AT',
				'locale'   => 'de_AT',
			)
		);
		$original = $this->german_original();
		$this->copy( $original, 'de-at' );
		$this->copy( $original, 'en' );

		$austrian = $this->mark( $original, true, 'de-at' );
		$this->assertSame(
			array(
				'count' => 0,
				'parts' => array(),
			),
			$austrian['same_as_original'],
			'An Austrian copy of a German original has every text of it, on purpose.'
		);
		$this->assertCount( 2, $austrian['summary'], 'No sentence about it.' );
		$this->assertStringNotContainsString( 'the same text as', implode( ' ', $austrian['summary'] ) );

		$this->assertSame( 5, $this->mark( $original, true )['same_as_original']['count'], 'An English copy counts its texts of three words or more: the title, the paragraph and three list items.' );
	}

	public function test_a_translation_with_every_text_translated_says_nothing_about_it(): void {
		list( $source ) = $this->translated_post();

		$dry = $this->mark( $source, true, 'de' );

		$this->assertSame(
			array(
				'count' => 0,
				'parts' => array(),
			),
			$dry['same_as_original']
		);
		$this->assertCount( 2, $dry['summary'] );
	}

	public function test_both_confirms_for_one_translation_warn_and_keep_the_button(): void {
		$original = $this->german_original();
		$this->partly_translated( $original );

		$parts = $this->render(
			Screens::COMPARE,
			$this->query(
				$original,
				array(
					'edition' => 'en',
					'view'    => 'mark',
				)
			)
		);
		$text  = $this->text( $parts );

		$this->assertStringContainsString( self::DRY_RUN, $text );
		$this->assertMatchesRegularExpression( '#<div class="sc-callout sc-callout--warn"><p>[^<]+</p><ul class="sc-settings-list" lang="de" dir="ltr"><li>Blutzucker messen und notieren</li><li>Insulin richtig lagern</li></ul></div>#', $parts, 'The texts, in the original\'s language.' );
		$this->assertLessThan( strpos( $parts, 'Mark as up to date</button>' ), strpos( $parts, 'sc-callout--warn' ), 'The warning stands above the button, which stays.' );

		$row = $this->translations_confirm( array( $original ) );
		$this->assertStringContainsString( self::DRY_RUN, $this->text( $row ) );
		$this->assertStringContainsString( '<li>Insulin richtig lagern</li>', $row );
		$this->assertStringContainsString( 'Mark 1 as up to date', $this->text( $row ) );
	}

	public function test_the_translations_confirm_for_two_translations_stays_as_it_is(): void {
		$first  = $this->german_original();
		$second = $this->german_original( 'blutzucker-im-alltag-notieren' );
		$this->partly_translated( $first );
		$this->partly_translated( $second );

		$both = $this->text( $this->translations_confirm( array( $first, $second ) ) );

		$this->assertStringContainsString( 'Mark 2 translations as up to date?', $both );
		$this->assertStringNotContainsString( 'the same text as the German original', $both );
		$this->assertStringNotContainsString( 'Insulin richtig lagern', $both );
	}

	public function test_wp_cli_prints_the_warning_and_marks(): void {
		// WP-CLI's helpers, which a real command line loads itself.
		if ( ! function_exists( 'WP_CLI\Utils\get_flag_value' ) ) {
			require_once dirname( __DIR__, 3 ) . '/vendor/wp-cli/wp-cli/php/utils.php';
		}

		$original = $this->german_original();
		$this->partly_translated( $original );

		$dry = $this->command(
			array( (string) $original ),
			array(
				'edition' => 'en',
				'dry-run' => true,
			)
		);
		$this->assertSame( array( self::DRY_RUN ), $dry['warnings'] );
		$this->assertSame( 2, $dry['json']['same_as_original']['count'] );
		$this->assertTrue( $dry['json']['dry_run'] );

		$marked = $this->command( array( (string) $original ), array( 'edition' => 'en' ) );
		$this->assertSame( array( self::MARKED ), $marked['warnings'] );
		$this->assertSame( 'up_to_date', $marked['json']['status'] );
		$this->assertSame( 1, $marked['json']['schema_version'] );
	}

	/**
	 * Run `wp sitechorus mark-up-to-date` and catch what it printed. A halt
	 * would throw, so returning means it exits with 0.
	 *
	 * @param list<string>              $args       Positional arguments.
	 * @param array<string,string|bool> $assoc_args Options.
	 * @return array{json:array<string,mixed>,warnings:list<string>}
	 */
	private function command( array $args, array $assoc_args ): array {
		$logger = new class() {
			/**
			 * Warnings printed.
			 *
			 * @var list<string>
			 */
			public array $warnings = array();

			/**
			 * A warning line.
			 *
			 * @param string $message Message.
			 */
			public function warning( $message ): void {
				$this->warnings[] = (string) $message;
			}

			/**
			 * Any other line, which these tests do not read.
			 *
			 * @param string       $name      Method.
			 * @param array<mixed> $arguments Arguments.
			 */
			public function __call( $name, $arguments ): void {
				unset( $name, $arguments );
			}
		};
		$before = WP_CLI::get_logger();
		WP_CLI::set_logger( $logger );
		ob_start();

		try {
			( new MarkUpToDateCommand() )( $args, $assoc_args );
		} finally {
			$output = (string) ob_get_clean();
			WP_CLI::set_logger( $before );
		}

		$json = json_decode( $output, true );
		$this->assertIsArray( $json, $output );
		$this->assertArrayNotHasKey( 'error', $json );

		return array(
			'json'     => $json,
			'warnings' => $logger->warnings,
		);
	}
}
