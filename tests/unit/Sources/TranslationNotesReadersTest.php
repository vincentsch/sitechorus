<?php
/**
 * Where the readers live and which units they use, in the lines every
 * translation source gets: the place a note names, else the country of the
 * language's own market details, else the region of its tag, else many
 * countries; and the market's units when measurements are converted.
 *
 * These tests read the bundled countries and languages tables, which exit
 * without WordPress, so each test runs in its own process with ABSPATH and
 * the plugin's directory set there, and no other test sees them.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Sources;

use PHPUnit\Framework\TestCase;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionAddress;
use SiteChorus\Settings\Settings;
use SiteChorus\Sources\DeepL\Request;
use SiteChorus\Sources\TranslationNotes;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class TranslationNotesReadersTest extends TestCase {

	private const EVERYWHERE = 'The readers live in many countries, so do not assume they live where the original was written.';

	private const METRIC = 'The readers use metric units.';

	private const IMPERIAL = 'The readers use imperial units.';

	private const ORIGINAL_FIRST = 'Keep the original\'s measurements, and where the readers usually use other units, add the converted value in brackets, for example "5 km (3.1 miles)".';

	private const READERS_FIRST = 'Give measurements in the units the readers usually use, with the original\'s value in brackets, for example "3.1 miles (5 km)".';

	private const AS_WRITTEN = 'Keep every measurement and unit exactly as the original writes it.';

	private const NEVER_CONVERT = 'Never convert doses of medicine, lab values or nutrient amounts unless the site\'s instructions ask for it.';

	private const EXPLAIN = 'When the original states something that holds only in one country, such as a law, health insurance, a public office, a phone number or a price, say which country it applies to, and where it helps, add one short hint for readers elsewhere.';

	private const NUMBERS = 'Write numbers, dates and times the way readers of the target language write them.';

	protected function setUp(): void {
		parent::setUp();

		if ( ! defined( 'ABSPATH' ) ) {
			define( 'ABSPATH', dirname( __DIR__, 3 ) . '/' );
		}

		if ( ! defined( 'SITECHORUS_DIR' ) ) {
			define( 'SITECHORUS_DIR', dirname( __DIR__, 3 ) );
		}
	}

	public function test_the_default_readers_are_the_market_s_country_then_the_tag_s_region_then_many_countries(): void {
		$this->assertSame( 'Germany', TranslationNotes::default_readers( self::edition( 'de', array( 'country' => 'DE' ) ) ), 'A plain tag with market details: the market\'s country.' );
		$this->assertSame( 'Austria', TranslationNotes::default_readers( self::edition( 'de-AT', array( 'country' => 'AT' ) ) ) );
		$this->assertSame( 'Ireland', TranslationNotes::default_readers( self::edition( 'en-GB', array( 'country' => 'IE' ) ) ), 'The market\'s country comes before the tag\'s region where they differ.' );
		$this->assertSame( 'Germany', TranslationNotes::default_readers( self::edition( 'de-AT', array( 'country' => 'DE' ) ) ) );
		$this->assertSame( 'United States', TranslationNotes::default_readers( self::edition( 'en', array( 'country' => 'US' ) ) ), 'The English name from the bundled table, whatever the language.' );

		$this->assertSame( 'United Kingdom', TranslationNotes::default_readers( self::edition( 'en-GB' ) ), 'Without market details, the tag\'s region.' );
		$this->assertSame( 'Austria', TranslationNotes::default_readers( self::edition( 'de-AT' ) ) );

		foreach ( array( 'en', 'de', 'es-419', 'ca-valencia' ) as $tag ) {
			$this->assertSame( Settings::READERS_EVERYWHERE, TranslationNotes::default_readers( self::edition( $tag ) ), $tag );
		}

		// A country the table does not have names no place: the tag decides.
		$this->assertSame( 'Austria', TranslationNotes::default_readers( self::edition( 'de-AT', array( 'country' => 'ZZ' ) ) ) );
		$this->assertSame( Settings::READERS_EVERYWHERE, TranslationNotes::default_readers( self::edition( 'de', array( 'country' => 'ZZ' ) ) ) );

		// Only the language's own market details count, never those of the language it falls back to.
		$english = new Edition( 'en', 'en', 'en_US', 'English', 'English', EditionAddress::prefix( 'en' ), fallback_edition: 'de' );
		$this->assertSame( Settings::READERS_EVERYWHERE, TranslationNotes::default_readers( $english ) );
		$this->assertSame( array( self::EVERYWHERE, self::ORIGINAL_FIRST, self::NEVER_CONVERT, self::EXPLAIN, self::NUMBERS ), TranslationNotes::lines( Settings::default_note(), $english ), 'Nor are its units named.' );
	}

	public function test_the_lines_of_each_market_tag_place_and_measurement_choice(): void {
		$markets = array(
			'none'     => null,
			'metric'   => array(
				'country'  => 'AT',
				'currency' => 'EUR',
				'units'    => 'metric',
				'data'     => array(),
			),
			'imperial' => array(
				'country'  => 'US',
				'currency' => 'USD',
				'units'    => 'imperial',
				'data'     => array(),
			),
		);
		$tags    = array(
			'de-AT' => 'Austria',
			'de'    => null,
		);
		$places  = array( null, 'Vienna' );
		$choices = array(
			'original_first' => array( self::ORIGINAL_FIRST, self::NEVER_CONVERT ),
			'readers_first'  => array( self::READERS_FIRST, self::NEVER_CONVERT ),
			'as_written'     => array( self::AS_WRITTEN ),
		);
		$checked = 0;

		foreach ( $markets as $market_name => $market ) {
			foreach ( $tags as $tag => $region ) {
				foreach ( $places as $place ) {
					foreach ( $choices as $measurements => $measurement_lines ) {
						$note = array( 'measurements' => $measurements ) + ( null === $place ? array() : array( 'readers' => $place ) );

						// The place wins, then the market's country, then the tag's region.
						$readers  = $place ?? ( null === $market ? $region : ( 'AT' === $market['country'] ? 'Austria' : 'United States' ) );
						$expected = array( null === $readers ? self::EVERYWHERE : 'The readers live in this country or region: ' . $readers . '.' );

						// The market's units only come with converting.
						if ( null !== $market && 'as_written' !== $measurements ) {
							$expected[] = 'imperial' === $market['units'] ? self::IMPERIAL : self::METRIC;
						}

						$expected = array_merge( $expected, $measurement_lines, array( self::EXPLAIN, self::NUMBERS ) );
						$label    = "{$market_name} market, {$tag}, " . ( $place ?? 'no place' ) . ", {$measurements}";

						$this->assertSame( $expected, TranslationNotes::lines( $note, self::edition( $tag, $market ) ), $label );
						++$checked;
					}
				}
			}
		}//end foreach

		$this->assertSame( 36, $checked );

		// Spelled out once: German (Austria) with Austria's market details and the default notes.
		$this->assertSame(
			array(
				'The readers live in this country or region: Austria.',
				self::METRIC,
				self::ORIGINAL_FIRST,
				self::NEVER_CONVERT,
				self::EXPLAIN,
				self::NUMBERS,
			),
			TranslationNotes::lines( Settings::default_note(), self::edition( 'de-AT', $markets['metric'] ) )
		);

		// Readers in many countries, chosen in the note, still get the market's units, and the form of address stays first.
		$this->assertSame(
			array( 'Address the reader in the formal form.', self::EVERYWHERE, self::IMPERIAL, self::READERS_FIRST, self::NEVER_CONVERT, self::EXPLAIN, self::NUMBERS, 'Instructions from the site: Use US spelling.' ),
			TranslationNotes::lines(
				array(
					'form_of_address' => 'formal',
					'readers'         => Settings::READERS_EVERYWHERE,
					'measurements'    => 'readers_first',
					'instructions'    => 'Use US spelling.',
				),
				self::edition( 'en', $markets['imperial'] )
			)
		);
	}

	public function test_the_longest_lines_of_a_market_language_stay_within_what_unspar_and_deepl_take(): void {
		$note    = array(
			'form_of_address' => 'informal',
			'instructions'    => str_repeat( 'Watch the units. ', 58 ) . str_repeat( 'x', Settings::INSTRUCTIONS_LIMIT - 58 * 17 ),
			'readers'         => str_repeat( 'Ü', Settings::READERS_PLACE_LIMIT ),
			'measurements'    => 'original_first',
			'local_facts'     => 'explain',
		);
		$edition = self::edition(
			'en-GB',
			array(
				'country' => 'US',
				'units'   => 'imperial',
			)
		);
		$lines   = TranslationNotes::lines( $note, $edition );

		$this->assertCount( 8, $lines );
		$this->assertSame( self::IMPERIAL, $lines[2], 'Right after the readers.' );
		$this->assertLessThanOrEqual( 2000, mb_strlen( implode( ' ', $lines ) ), 'UnSpar takes 2,000 characters of notes, so its limit never cuts the site\'s instructions.' );

		// DeepL takes ten instructions of 300 characters: every line but the site's instructions goes whole and first, the units with the readers as one instruction, with or without formality.
		$plain = self::edition( 'en-GB' );

		foreach ( array( true, false ) as $formality ) {
			$found   = Request::instructions( Request::note_lines( TranslationNotes::of_note( $note, $edition ), $formality ) );
			$without = Request::instructions( Request::note_lines( TranslationNotes::of_note( $note, $plain ), $formality ) );
			$fixed   = array_merge( $formality ? array() : array( $lines[0] ), array( $lines[1] . ' ' . self::IMPERIAL ), array_slice( $lines, 3, 4 ) );

			$this->assertSame( $fixed, array_slice( $found['sent'], 0, count( $fixed ) ) );
			$this->assertLessThanOrEqual( Request::MAX_INSTRUCTIONS, count( $found['sent'] ) );
			$this->assertStringStartsWith( 'Instructions from the site: Watch the units.', $found['sent'][ count( $fixed ) ], 'The site\'s instructions follow, cut to fit.' );
			$this->assertLessThanOrEqual( $without['left_out'], $found['left_out'], 'The market language leaves out no more of the site\'s instructions than a language without market details.' );
			$this->assertSame( count( $without['sent'] ), count( $found['sent'] ) );

			foreach ( $found['sent'] as $piece ) {
				$this->assertLessThanOrEqual( Request::MAX_INSTRUCTION_LENGTH, mb_strlen( $piece ) );
			}
		}

		$this->assertSame( 0, $found['left_out'], 'Without formality, the six fixed instructions leave four for the site\'s 1,000 characters.' );
	}

	/**
	 * A language, with market details or none.
	 *
	 * @param string                   $tag    Language tag, also its ID in lowercase.
	 * @param array<string,mixed>|null $market Market details.
	 * @return Edition
	 */
	private static function edition( string $tag, ?array $market = null ): Edition {
		$id = strtolower( $tag );

		return new Edition( $id, $tag, str_replace( '-', '_', $tag ), $id, $id, EditionAddress::prefix( $id ), market: $market );
	}
}
