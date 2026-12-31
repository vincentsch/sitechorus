<?php
/**
 * Placeholders such as %s in theme and plugin texts.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Strings;

use PHPUnit\Framework\TestCase;
use SiteChorus\Strings\CatalogueString;
use SiteChorus\Strings\PrintfPlaceholders;
use SiteChorus\Support\ServiceError;

final class PrintfPlaceholdersTest extends TestCase {

	public function test_placeholders_are_found_and_percent_signs_are_not(): void {
		$this->assertSame( array( '%s', '%d', '%1$s', '%2$.1f', "%'*10s", '%05d' ), PrintfPlaceholders::in( "%s and %d, %1\$s, %2\$.1f, %'*10s, %05d" ) );
		$this->assertSame( array(), PrintfPlaceholders::in( '100% sure, 50%% off' ) );
		$this->assertSame( array(), PrintfPlaceholders::in( 'No placeholders' ) );
	}

	public function test_a_translation_keeps_every_placeholder_in_any_order(): void {
		$text = self::text( 'Planted by %1$s on %2$s' );

		PrintfPlaceholders::check( $text, array( 'Am %2$s von %1$s gepflanzt' ) );
		$this->assertNull( PrintfPlaceholders::problem( $text, array( 'Am %2$s von %1$s gepflanzt' ) ) );
	}

	public function test_a_dropped_placeholder_is_refused_with_the_sentence(): void {
		try {
			PrintfPlaceholders::check( self::text( 'Designed with %s' ), array( 'Gestaltet mit WordPress' ) );
			$this->fail( 'A translation without %s is refused.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_string_placeholder_mismatch', $error->error_code );
			$this->assertSame( 'Keep %s; WordPress fills it in.', $error->getMessage() );
			$this->assertSame( 'missing', $error->details['problem'] );
			$this->assertSame( '%s', $error->details['placeholder'] );
		}
	}

	public function test_an_added_placeholder_is_refused(): void {
		$problem = PrintfPlaceholders::problem( self::text( 'Read more' ), array( 'Weiterlesen %s' ) );

		$this->assertSame(
			array(
				'problem'     => 'extra',
				'placeholder' => '%s',
				'form'        => 0,
			),
			$problem
		);

		// A placeholder repeated is one too many.
		$this->assertSame( 'extra', PrintfPlaceholders::problem( self::text( '%s apples' ), array( '%s Äpfel, %s' ) )['problem'] ?? null );
	}

	public function test_plural_forms_may_leave_out_what_only_one_original_has(): void {
		$text = new CatalogueString( 7, 'birkenhof', '', 'One comment', '%d comments', 'theme', 'birkenhof' );

		$this->assertNull( PrintfPlaceholders::problem( $text, array( 'Ein Kommentar', '%d Kommentare' ) ) );
		$this->assertNull( PrintfPlaceholders::problem( $text, array( '%d Kommentar', '%d Kommentare' ) ) );
		$this->assertSame( 'extra', PrintfPlaceholders::problem( $text, array( 'Ein Kommentar', '%d Kommentare %s' ) )['problem'] ?? null );

		$both = new CatalogueString( 8, 'birkenhof', '', '%s comment on %s', '%s comments on %s', 'theme', 'birkenhof' );
		$this->assertSame(
			array(
				'problem'     => 'missing',
				'placeholder' => '%s',
				'form'        => 1,
			),
			PrintfPlaceholders::problem( $both, array( '%s Kommentar zu %s', 'Kommentare' ) )
		);
	}

	public function test_placeholders_become_markers_and_come_back(): void {
		$marked = PrintfPlaceholders::to_markers( 'Planted by %1$s on %2$s, 100%% organic' );

		$this->assertSame( 'Planted by <1/> on <2/>, 100%% organic', $marked['text'] );
		$this->assertSame(
			array(
				1 => '%1$s',
				2 => '%2$s',
			),
			$marked['markers']
		);
		$this->assertSame( 'Am %2$s von %1$s gepflanzt, 100%% bio', PrintfPlaceholders::from_markers( 'Am <2/> von <1/> gepflanzt, 100%% bio', $marked['markers'] ) );
	}

	/**
	 * A text without plural forms.
	 *
	 * @param string $original Original.
	 * @return CatalogueString
	 */
	private static function text( string $original ): CatalogueString {
		return new CatalogueString( 1, 'birkenhof', '', $original, null, 'theme', 'birkenhof' );
	}
}
