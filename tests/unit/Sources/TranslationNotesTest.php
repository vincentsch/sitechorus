<?php
/**
 * The lines every translation source gets from a language's notes.
 *
 * These tests read no languages table: `data/languages.php` exits without
 * WordPress, so the defaults of regional tags are tested in
 * `tests/integration/Api/TranslatorLinesApiTest.php`.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Sources;

use PHPUnit\Framework\TestCase;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionAddress;
use SiteChorus\Settings\Settings;
use SiteChorus\Sources\TranslationNotes;

final class TranslationNotesTest extends TestCase {

	private const EVERYWHERE = 'The readers live in many countries, so do not assume they live where the original was written.';

	private const ORIGINAL_FIRST = 'Keep the original\'s measurements, and where the readers usually use other units, add the converted value in brackets, for example "5 km (3.1 miles)".';

	private const READERS_FIRST = 'Give measurements in the units the readers usually use, with the original\'s value in brackets, for example "3.1 miles (5 km)".';

	private const AS_WRITTEN = 'Keep every measurement and unit exactly as the original writes it.';

	private const NEVER_CONVERT = 'Never convert doses of medicine, lab values or nutrient amounts unless the site\'s instructions ask for it.';

	private const EXPLAIN = 'When the original states something that holds only in one country, such as a law, health insurance, a public office, a phone number or a price, say which country it applies to, and where it helps, add one short hint for readers elsewhere.';

	private const KEEP = 'Translate facts that hold only in one country as the original states them, without adding hints.';

	private const NUMBERS = 'Write numbers, dates and times the way readers of the target language write them.';

	public function test_the_defaults_of_a_plain_tag_give_readers_in_many_countries_and_numbers_in_their_own_way(): void {
		$this->assertSame(
			array( self::EVERYWHERE, self::ORIGINAL_FIRST, self::NEVER_CONVERT, self::EXPLAIN, self::NUMBERS ),
			TranslationNotes::lines( Settings::default_note(), self::edition( 'en' ) ),
			'No form of address line for default, and no instructions line without instructions.'
		);
		$this->assertSame( Settings::READERS_EVERYWHERE, TranslationNotes::default_readers( self::edition( 'en' ) ), 'Plain English is for readers everywhere, whatever its locale (en_US).' );
		$this->assertSame( Settings::READERS_EVERYWHERE, TranslationNotes::default_readers( self::edition( 'ca-valencia' ) ), 'A variant is not a region.' );
	}

	public function test_each_choice_gives_its_line_in_the_fixed_order(): void {
		$note = array(
			'form_of_address' => 'formal',
			'instructions'    => '  Keep product names in German.  ',
			'readers'         => 'United States',
			'measurements'    => 'readers_first',
			'local_facts'     => 'keep',
		);

		$this->assertSame(
			array(
				'Address the reader in the formal form.',
				'The readers live in this country or region: United States.',
				self::READERS_FIRST,
				self::NEVER_CONVERT,
				self::KEEP,
				self::NUMBERS,
				'Instructions from the site: Keep product names in German.',
			),
			TranslationNotes::lines( $note, self::edition( 'en' ) ),
			'The site\'s instructions come last, so they can refine every line above.'
		);

		$this->assertSame(
			array( 'Address the reader in the informal form.', self::EVERYWHERE, self::AS_WRITTEN, self::EXPLAIN, self::NUMBERS ),
			TranslationNotes::lines(
				array(
					'form_of_address' => 'informal',
					'readers'         => 'everywhere',
					'measurements'    => 'as_written',
				),
				self::edition( 'de' )
			),
			'Measurements as written need no rule about doses, which only comes with converting.'
		);

		$this->assertSame(
			'The readers live in this country or region: Scotland.',
			TranslationNotes::lines( array( 'readers' => 'Scotland' ), self::edition( 'en-GB' ) )[0],
			'A place given in the note wins over the tag\'s region, and needs no languages table.'
		);
		$this->assertSame(
			'The readers live in this country or region: the U.S.',
			TranslationNotes::lines( array( 'readers' => 'the U.S.' ), self::edition( 'en' ) )[0],
			'A place ending with a full stop gets no second one.'
		);
		$this->assertSame(
			TranslationNotes::lines( Settings::default_note(), self::edition( 'en' ) ),
			TranslationNotes::lines(
				array(
					'form_of_address' => 'polite',
					'readers'         => '   ',
					'measurements'    => 'metric',
					'local_facts'     => 'hide',
				),
				self::edition( 'en' )
			),
			'Values that are not choices read as the defaults.'
		);
	}

	public function test_the_longest_lines_stay_within_what_unspar_takes(): void {
		$lines  = TranslationNotes::lines(
			array(
				'form_of_address' => 'informal',
				'instructions'    => str_repeat( 'Watch the units. ', 58 ) . str_repeat( 'x', Settings::INSTRUCTIONS_LIMIT - 58 * 17 ),
				'readers'         => str_repeat( 'Ü', Settings::READERS_PLACE_LIMIT ),
				'measurements'    => 'original_first',
				'local_facts'     => 'explain',
			),
			self::edition( 'en' )
		);
		$joined = implode( ' ', $lines );

		$this->assertSame( Settings::INSTRUCTIONS_LIMIT, mb_strlen( (string) preg_replace( '/^Instructions from the site: /', '', end( $lines ) ) ) );
		$this->assertCount( 7, $lines );
		$this->assertLessThanOrEqual( 2000, mb_strlen( $joined ), 'UnSpar takes 2,000 characters of notes, so its limit never cuts the site\'s instructions.' );
		$this->assertGreaterThan( 1700, mb_strlen( $joined ), 'This is the longest case: the longest choices, a 60-character place and 1,000 characters of instructions.' );
	}

	public function test_a_batch_without_lines_gives_none(): void {
		$this->assertSame( array(), TranslationNotes::of_batch( array( 'form_of_address' => 'formal' ) ) );
		$this->assertSame( array( 'A line.' ), TranslationNotes::of_batch( array( 'lines' => array( 'A line.', '', 7 ) ) ) );
		$this->assertSame(
			array(
				'form_of_address' => 'formal',
				'instructions'    => 'Short.',
				'lines'           => TranslationNotes::lines(
					array(
						'form_of_address' => 'formal',
						'instructions'    => 'Short.',
					),
					self::edition( 'en' )
				),
			),
			TranslationNotes::of_note(
				array(
					'form_of_address' => 'formal',
					'instructions'    => 'Short.',
					'measurements'    => 'original_first',
				),
				self::edition( 'en' )
			),
			'Image and theme text batches carry the form of address, the instructions and the lines.'
		);
	}

	/**
	 * A language.
	 *
	 * @param string $tag Language tag, also its ID in lowercase.
	 * @return Edition
	 */
	private static function edition( string $tag ): Edition {
		$id = strtolower( $tag );

		return new Edition( $id, $tag, str_replace( '-', '_', $tag ), $id, $id, EditionAddress::prefix( $id ) );
	}
}
