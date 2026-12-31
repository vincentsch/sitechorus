<?php
/**
 * Which theme texts visitors see: theme.json labels and pattern metadata
 * show only in the editors, and so does the text of patterns no template
 * or template part uses; the API lists every text unless asked for the
 * ones visitors see.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Strings;

use SiteChorus\Strings\FoundText;
use SiteChorus\Strings\PotFile;
use SiteChorus\Strings\Scanner;
use SiteChorus\Strings\ShownToVisitors;
use SiteChorus\Strings\StringSource;
use SiteChorus\Tests\Support\ApiTestCase;
use SiteChorus\Tests\Support\StringsFixtures;

final class ShownToVisitorsTest extends ApiTestCase {

	use StringsFixtures;

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German', true, array( 'locale' => 'de_DE' ) );
	}

	public function tear_down(): void {
		$this->clean_up_strings();

		parent::tear_down();
	}

	/**
	 * Whether each found text shows to visitors, by "original | context".
	 *
	 * @param list<FoundText> $texts Texts.
	 * @return array<string,bool>
	 */
	private static function marks( array $texts ): array {
		$marks = array();

		foreach ( $texts as $text ) {
			$marks[ $text->original . ( '' === $text->context ? '' : ' | ' . $text->context ) ] = $text->shown_to_visitors;
		}

		return $marks;
	}

	/**
	 * The active theme as the scanner reads it.
	 *
	 * @return StringSource
	 */
	private static function active_theme(): StringSource {
		$theme = wp_get_theme();

		return new StringSource( 'theme', $theme->get_stylesheet(), (string) $theme->get( 'Name' ), get_stylesheet_directory(), (string) $theme->get( 'TextDomain' ) );
	}

	public function test_twenty_twenty_five_palette_names_and_pattern_metadata_show_only_in_the_editors(): void {
		$this->previous_theme = get_stylesheet();
		switch_theme( 'twentytwentyfive' );
		$this->assertSame( 'twentytwentyfive', get_stylesheet(), 'Twenty Twenty-Five comes with WordPress.' );

		$marks = self::marks( ( new Scanner() )->texts_of( self::active_theme() ) );

		// theme.json labels.
		$this->assertFalse( $marks['Base | Color name'] );
		$this->assertFalse( $marks['Accent 1 | Color name'] );
		$this->assertArrayHasKey( 'Small | Font size name', $marks );
		$this->assertFalse( $marks['Small | Font size name'] );

		// Pattern metadata, as WordPress translates it for the inserter.
		$this->assertFalse( $marks['Footer | Pattern title'] );
		$this->assertFalse( $marks['Footer columns with logo, title, tagline and links. | Pattern description'] );

		// The footer template part uses the footer pattern; no template uses the book banner.
		$this->assertTrue( $marks['FAQs'] );
		$this->assertFalse( $marks['About the book'] );

		// Everything else counts as shown, such as the pattern categories' labels.
		$this->assertTrue( $marks['Pages'] );
	}

	public function test_a_template_part_changed_in_the_site_editor_counts_its_patterns(): void {
		$this->previous_theme = get_stylesheet();
		switch_theme( 'twentytwentyfive' );

		$part = self::factory()->post->create(
			array(
				'post_type'    => 'wp_template_part',
				'post_name'    => 'footer',
				'post_title'   => 'Footer',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:pattern {"slug":"twentytwentyfive/banner-about-book"} /-->',
			)
		);
		wp_set_post_terms( $part, 'twentytwentyfive', 'wp_theme' );
		wp_set_post_terms( $part, 'footer', 'wp_template_part_area' );

		$this->assertTrue( self::marks( ( new Scanner() )->texts_of( self::active_theme() ) )['About the book'] );
	}

	public function test_a_template_file_decides_by_its_references(): void {
		$this->use_birkenhof();
		$visitors = new ShownToVisitors( get_stylesheet_directory() );
		$pot      = <<<'POT'
msgid ""
msgstr ""
"X-Domain: birkenhof\n"

#: theme.json
msgctxt "Color name"
msgid "Moss"
msgstr ""

#: styles/autumn.json
msgid "Autumn"
msgstr ""

#: patterns/harvest.php:12
msgid "Fresh from the field"
msgstr ""

#: patterns/harvest.php:12 functions.php:20
msgid "Shared text"
msgstr ""

#: patterns/footer.php:10
msgid "Designed with %s"
msgstr ""

#: functions.php:3
msgid "Read more"
msgstr ""

msgctxt "Pattern title"
msgid "Harvest banner"
msgstr ""
POT;

		$this->assertSame(
			array(
				'Moss | Color name'              => false,
				'Autumn'                         => false,
				'Fresh from the field'           => false,
				'Shared text'                    => true,
				'Designed with %s'               => true,
				'Read more'                      => true,
				'Harvest banner | Pattern title' => false,
			),
			self::marks( PotFile::read( $pot, 'birkenhof', array( $visitors, 'shows_entry' ) ) )
		);
		$this->assertTrue( PotFile::read( $pot, 'birkenhof' )[0]->shown_to_visitors, 'Without a decision every entry shows, as for plugins.' );
	}

	public function test_the_api_lists_every_text_unless_asked_for_the_ones_visitors_see(): void {
		$this->use_birkenhof();
		$this->login_with_application_password( $this->admin() );
		$this->scan_now();

		$all     = $this->data( $this->api( 'GET', '/strings', array( 'edition' => 'de' ) ) );
		$by_text = array();

		foreach ( $all['items'] as $item ) {
			$by_text[ $item['text'] . ( null === $item['context'] ? '' : ' | ' . $item['context'] ) ] = $item['shown_to_visitors'];
		}

		$this->assertFalse( $by_text['Moss | Color name'] );
		$this->assertFalse( $by_text['Harvest banner | Pattern title'] );
		$this->assertFalse( $by_text['Fresh from the field'] );
		$this->assertTrue( $by_text['Designed with %s'], 'The footer template part uses the footer pattern.' );
		$this->assertTrue( $by_text['Read more'] );
		$this->assertTrue( $by_text['Opening hours'], 'Texts the site added show.' );

		$visitors = $this->data(
			$this->api(
				'GET',
				'/strings',
				array(
					'edition' => 'de',
					'shown'   => 'visitors',
				)
			)
		);
		$texts    = array_column( $visitors['items'], 'text' );

		$this->assertContains( 'Read more', $texts );
		$this->assertNotContains( 'Moss', $texts );
		$this->assertNotContains( 'Fresh from the field', $texts );
		$this->assertSame( count( array_filter( array_column( $all['items'], 'shown_to_visitors' ) ) ), $visitors['counts']['all'] );
		$this->assertSame( count( $visitors['items'] ), $visitors['counts']['all'] );
		$this->assertSame( count( $all['items'] ), $all['counts']['all'] );

		$wrong = $this->api(
			'GET',
			'/strings',
			array(
				'edition' => 'de',
				'shown'   => 'editors',
			)
		);
		$this->assertSame( 400, $wrong->get_status() );
	}
}
