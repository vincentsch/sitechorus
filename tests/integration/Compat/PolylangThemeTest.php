<?php
/**
 * A theme written for Polylang on a SiteChorus site.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Compat;

use SiteChorus\Tests\Support\ImportedPolylangTestCase;

/**
 * The fixture child theme of Twenty Twenty-One (`tests/fixtures/polylang-theme`)
 * asks Polylang's functions what its templates need and prints the answers
 * as data attributes.
 */
final class PolylangThemeTest extends ImportedPolylangTestCase {

	/**
	 * The fixture theme's folder.
	 *
	 * @return string
	 */
	private static function theme_dir(): string {
		return dirname( __DIR__, 2 ) . '/fixtures/polylang-theme';
	}

	public function set_up(): void {
		parent::set_up();

		// The theme's functions, without switching the site's theme (which
		// would leave theme root options behind for later tests); its hooks
		// are put back after each test with every other hook.
		require_once self::theme_dir() . '/functions.php';
	}

	/**
	 * What the theme printed on the current page.
	 *
	 * @return array<string,mixed>
	 */
	private function answers(): array {
		ob_start();
		load_template( self::theme_dir() . '/template-parts/language-answers.php', false );
		$html = (string) ob_get_clean();

		$this->assertStringStartsWith( '<div id="garden-notes-languages" hidden', $html );
		preg_match_all( '/ data-([a-z-]+)="([^"]*)"/', $html, $found, PREG_SET_ORDER );

		$answers = array();

		foreach ( $found as $match ) {
			$value                = html_entity_decode( $match[2], ENT_QUOTES );
			$decoded              = json_decode( $value, true );
			$answers[ $match[1] ] = null === $decoded && 'null' !== $value ? $value : $decoded;
		}

		return $answers;
	}

	public function test_the_theme_is_a_child_of_the_pinned_classic_theme(): void {
		$headers = get_file_data( self::theme_dir() . '/style.css', array( 'template' => 'Template' ) );

		$this->assertSame( 'twentytwentyone', $headers['template'] );
		$this->assertTrue( wp_get_theme( 'twentytwentyone' )->exists() );
		$this->assertTrue( function_exists( 'garden_notes_mixed_posts' ) );
	}

	public function test_a_german_page_gets_german_answers_and_a_mixed_listing(): void {
		$this->visit( 'http://example.org/de/ueber-uns/' );
		$this->unload_strings();

		$answers = $this->answers();

		$this->assertSame( 'de', $answers['current'] );
		$this->assertSame( 'de_DE', $answers['current-locale'] );
		$this->assertSame( 'German', $answers['current-name'] );
		$this->assertSame( 'en', $answers['default'] );
		$this->assertSame( array( 'en', 'de' ), $answers['languages'] );
		$this->assertSame( array( 2, 5 ), $answers['language-numbers'] );
		$this->assertSame( 'http://example.org/de/', $answers['home'] );
		$this->assertSame( array( 'Weiterlesen', 'Opening hours' ), $answers['strings'] );
		$this->assertSame(
			array(
				'en' => 'http://example.org/about/',
				'de' => 'http://example.org/de/ueber-uns/',
			),
			$answers['switcher']
		);
		$this->assertSame(
			array(
				'en' => $this->ids['about'],
				'de' => $this->ids['ueber_uns'],
			),
			$answers['translations']
		);
		$this->assertSame( 'de', $answers['post-language'] );
		$this->assertSame( $this->ids['about'], $answers['other-version'] );
		$this->assertSame(
			array( $this->ids['seeds_de'], $this->ids['tomatoes_en'], $this->ids['compost_en'] ),
			$answers['mixed'],
			'Every language at once (lang => \'\' with suppress_filters), the published German version preferred, the hidden French post left out.'
		);
		$this->assertContains( $this->ids['garden'], $answers['english-categories'], 'get_terms() with lang => en on a German page.' );
		$this->assertContains( $this->ids['news'], $answers['english-categories'] );
		$this->assertNotContains( $this->ids['garten'], $answers['english-categories'] );
	}

	public function test_an_english_page_and_a_german_term_archive(): void {
		$this->visit( 'http://example.org/saving-seeds/' );
		$this->unload_strings();

		$answers = $this->answers();
		$this->assertSame( 'en', $answers['current'] );
		$this->assertSame( array( 'Read more', 'Opening hours' ), $answers['strings'] );
		$this->assertSame( 'http://example.org/', $answers['home'] );
		$this->assertSame( $this->ids['seeds_de'], $answers['other-version'] );
		$this->assertSame( array( $this->ids['seeds_en'], $this->ids['tomatoes_en'], $this->ids['compost_en'] ), $answers['mixed'] );

		$this->visit( 'http://example.org/de/category/garten/' );
		$answers = $this->answers();
		$this->assertSame( 'de', $answers['current'] );
		$this->assertSame(
			array(
				'en' => $this->ids['garden'],
				'de' => $this->ids['garten'],
			),
			$answers['term-translations']
		);
		$this->assertSame( array( $this->ids['garden'], $this->ids['garten'] ), $answers['term-family'] );
		$this->assertSame( 'de', $answers['term-language'] );
		$this->assertSame(
			array(
				'en' => 'http://example.org/category/garden/',
				'de' => 'http://example.org/de/category/garten/',
			),
			$answers['switcher']
		);
	}
}
