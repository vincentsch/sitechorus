<?php
/**
 * Finding gettext texts in PHP, JavaScript, templates and JSON files.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Strings;

use PHPUnit\Framework\TestCase;
use SiteChorus\Strings\FoundText;
use SiteChorus\Strings\JsCalls;
use SiteChorus\Strings\JsonFields;
use SiteChorus\Strings\PhpCalls;
use SiteChorus\Strings\PotFile;

final class ExtractorsTest extends TestCase {

	private const FIXTURES = __DIR__ . '/../../fixtures/strings';

	public function test_php_calls_with_literal_texts_are_found_with_contexts_and_plurals(): void {
		$texts = self::rows( PhpCalls::find( (string) file_get_contents( self::FIXTURES . '/theme/functions.php' ) ) );

		$this->assertSame(
			array(
				array( 'birkenhof', '', 'Read more', null ),
				array( 'birkenhof', '', 'Opening hours', null ),
				array( 'birkenhof', '', 'Search the garden', null ),
				array( 'birkenhof', 'button', 'Read more', null ),
				array( 'birkenhof', 'season', 'Spring', null ),
				array( 'birkenhof', 'navigation', 'Menu', null ),
				array( 'birkenhof', '', '%d comment', '%d comments' ),
				array( 'birkenhof', 'bed contents', '%s plant', '%s plants' ),
				array( 'birkenhof', '', "Fresh \"vegetables\"\tdaily", null ),
				array( 'birkenhof', '', 'Planted by %1$s on %2$s', null ),
				array( 'birkenhof', '', "It's harvest time", null ),
			),
			$texts,
			'Texts built at runtime, constants as the domain, WordPress\'s own texts, methods and declarations are skipped.'
		);
	}

	public function test_php_inside_template_markup_is_read(): void {
		$texts = self::rows( PhpCalls::find( (string) file_get_contents( self::FIXTURES . '/theme/patterns/footer.php' ) ) );

		$this->assertSame(
			array(
				array( 'birkenhof', '', 'Designed with %s', null ),
				array( 'birkenhof', '', 'Visit the shop', null ),
			),
			$texts
		);
	}

	public function test_broken_php_gives_nothing_instead_of_failing(): void {
		$this->assertSame( array(), PhpCalls::find( '<?php __( "Unfinished", "birkenhof" ' ) );
		$this->assertSame( array(), PhpCalls::find( 'No PHP here, __( "Text", "birkenhof" ).' ) );
	}

	public function test_javascript_calls_as_written_and_as_bundled(): void {
		$texts = self::rows( JsCalls::find( (string) file_get_contents( self::FIXTURES . '/theme/assets/editor.js' ) ) );

		$this->assertSame(
			array(
				array( 'birkenhof', '', 'Garden notes', null ),
				array( 'birkenhof', 'link', 'Read more', null ),
				array( 'birkenhof', '', '%d bed', '%d beds' ),
				array( 'birkenhof', 'packet', 'One seed', '%d seeds' ),
				array( 'birkenhof', '', "Rain's coming — cover the beds", null ),
				array( 'birkenhof', '', 'Weekly harvest', null ),
				array( 'birkenhof', '', 'In a comment', null ),
			),
			$texts,
			'Template literals with placeholders, concatenation, variables and calls without a domain are skipped.'
		);

		$this->assertSame(
			array(
				array( 'birkenhof', '', 'Bundled text', null ),
				array( 'birkenhof', 'dialog', 'Close', null ),
			),
			self::rows( JsCalls::find( (string) file_get_contents( self::FIXTURES . '/theme/assets/editor.min.js' ) ) )
		);
	}

	public function test_javascript_escapes_are_decoded(): void {
		$this->assertSame(
			array( array( 'birkenhof', '', "Line one\nLine \u{00e9} \"two\"", null ) ),
			self::rows( JsCalls::find( '__( "Line one\\nLine \\u00e9 \\"two\\"", "birkenhof" );' ) )
		);
	}

	public function test_a_template_gives_its_entries_with_contexts_plurals_and_continued_lines(): void {
		$texts = PotFile::read( (string) file_get_contents( self::FIXTURES . '/plugin/languages/garden-shop.pot' ), 'fallback' );

		$this->assertSame(
			array(
				array( 'garden-shop', '', 'Add to basket', null ),
				array( 'garden-shop', 'price', 'Free', null ),
				array( 'garden-shop', '', '%d item', '%d items' ),
				array( 'garden-shop', '', 'A long text that continues on the next line', null ),
				array( 'garden-shop', '', "Say \"hello\"\n", null ),
			),
			self::rows( $texts ),
			'The header names the domain; the header entry and obsolete entries are left out.'
		);
	}

	public function test_a_template_without_a_domain_header_uses_the_given_domain(): void {
		$this->assertSame(
			array( array( 'meadow', '', 'Hello', null ) ),
			self::rows( PotFile::read( "msgid \"\"\nmsgstr \"\"\n\nmsgid \"Hello\"\nmsgstr \"\"\n", 'meadow' ) )
		);
	}

	public function test_block_and_theme_json_fields_follow_the_i18n_schema(): void {
		$block_schema = array(
			'title'       => 'block title',
			'description' => 'block description',
			'keywords'    => array( 'block keyword' ),
			'styles'      => array( array( 'label' => 'block style label' ) ),
			'variations'  => array(
				array(
					'title'       => 'block variation title',
					'description' => 'block variation description',
				),
			),
		);
		$block        = json_decode( (string) file_get_contents( self::FIXTURES . '/theme/blocks/notice/block.json' ), true );

		$this->assertSame(
			array(
				array( 'birkenhof', 'block title', 'Garden notice', null ),
				array( 'birkenhof', 'block description', 'A short notice for visitors.', null ),
				array( 'birkenhof', 'block keyword', 'alert', null ),
				array( 'birkenhof', 'block keyword', 'message', null ),
				array( 'birkenhof', 'block style label', 'Frost warning', null ),
				array( 'birkenhof', 'block variation title', 'Rain notice', null ),
				array( 'birkenhof', 'block variation description', 'Tell visitors about rain.', null ),
			),
			self::rows( JsonFields::find( $block, $block_schema, 'birkenhof' ) )
		);

		$theme_schema = array(
			'title'    => 'Style variation name',
			'settings' => array(
				'color'      => array( 'palette' => array( array( 'name' => 'Color name' ) ) ),
				'typography' => array( 'fontSizes' => array( array( 'name' => 'Font size name' ) ) ),
				'blocks'     => array( '*' => array( 'color' => array( 'palette' => array( array( 'name' => 'Color name' ) ) ) ) ),
			),
		);
		$theme        = json_decode( (string) file_get_contents( self::FIXTURES . '/theme/theme.json' ), true );

		$this->assertSame(
			array(
				array( 'birkenhof', 'Style variation name', 'Birkenhof', null ),
				array( 'birkenhof', 'Color name', 'Moss', null ),
				array( 'birkenhof', 'Color name', 'Loam', null ),
				array( 'birkenhof', 'Font size name', 'Small print', null ),
			),
			self::rows( JsonFields::find( $theme, $theme_schema, 'birkenhof' ) )
		);
	}

	public function test_duplicates_keep_the_first_and_gain_a_plural_found_later(): void {
		$unique = FoundText::unique(
			array(
				new FoundText( 'birkenhof', 'Item' ),
				new FoundText( 'birkenhof', 'Item', 'cart' ),
				new FoundText( 'birkenhof', 'Item', '', 'Items' ),
				new FoundText( 'birkenhof', '' ),
			)
		);

		$this->assertSame(
			array(
				array( 'birkenhof', '', 'Item', 'Items' ),
				array( 'birkenhof', 'cart', 'Item', null ),
			),
			self::rows( $unique )
		);
	}

	/**
	 * Texts as rows for comparing.
	 *
	 * @param list<FoundText> $texts Texts.
	 * @return list<array{0:string,1:string,2:string,3:?string}>
	 */
	private static function rows( array $texts ): array {
		return array_map( static fn ( FoundText $text ): array => array( $text->domain, $text->context, $text->original, $text->plural ), $texts );
	}
}
