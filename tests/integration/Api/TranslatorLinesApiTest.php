<?php
/**
 * The lines every translation source gets per language, with the readers
 * each language's market details or tag give by default, and its market's
 * units.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionsStore;
use SiteChorus\Runtime\Lifecycle;
use SiteChorus\Settings\Settings;
use SiteChorus\Sources\TranslationNotes;
use SiteChorus\Tests\Support\ApiTestCase;

final class TranslatorLinesApiTest extends ApiTestCase {

	private const EVERYWHERE = 'The readers live in many countries, so do not assume they live where the original was written.';

	private const ORIGINAL_FIRST = 'Keep the original\'s measurements, and where the readers usually use other units, add the converted value in brackets, for example "5 km (3.1 miles)".';

	private const NEVER_CONVERT = 'Never convert doses of medicine, lab values or nutrient amounts unless the site\'s instructions ask for it.';

	private const EXPLAIN = 'When the original states something that holds only in one country, such as a law, health insurance, a public office, a phone number or a price, say which country it applies to, and where it helps, add one short hint for readers elsewhere.';

	private const NUMBERS = 'Write numbers, dates and times the way readers of the target language write them.';

	public function set_up(): void {
		parent::set_up();

		$this->login_with_application_password( $this->admin() );
	}

	public function tear_down(): void {
		// WordPress keeps the locale it read in a global: the next test starts in English again.
		remove_all_filters( 'locale' );
		unset( $GLOBALS['locale'] );

		parent::tear_down();
	}

	/**
	 * Add German (Austria) at /at/, which falls back to German, has
	 * Austria's market details and shows pages as market pages.
	 */
	private function add_austria(): void {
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
					'data'     => array( 'partner_tag' => 'at-21' ),
				),
				'content_policy'   => 'market_pages',
			)
		);
	}

	/**
	 * Start SiteChorus anew on a site in German, whose main language is then
	 * German (`de`).
	 */
	private function use_german_site(): void {
		update_option( 'WPLANG', 'de_DE' );
		unset( $GLOBALS['locale'] );
		add_filter( 'locale', static fn (): string => 'de_DE' );
		delete_option( EditionsStore::OPTION );
		Lifecycle::activate_site();
	}

	/**
	 * Change settings through the API.
	 *
	 * @param array<string,mixed> $changes Changes.
	 */
	private function change( array $changes ): void {
		$response = $this->api( 'PATCH', '/settings', array(), $changes );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
	}

	/**
	 * The lines of a language, as `GET /editions/{id}` answers them.
	 *
	 * @param string $id Language ID.
	 * @return list<string>
	 */
	private function lines_of( string $id ): array {
		return $this->data( $this->api( 'GET', '/editions/' . $id ) )['translator_lines'];
	}

	public function test_the_default_readers_come_from_the_language_tag_and_never_from_its_locale(): void {
		foreach ( array(
			'en-gb'       => array( 'en-GB', 'en_GB', 'United Kingdom' ),
			'de-at'       => array( 'de-AT', 'de_AT', 'Austria' ),
			'en-us'       => array( 'en-US', 'en_US', 'United States' ),
			'ca-valencia' => array( 'ca-valencia', 'ca_valencia', Settings::READERS_EVERYWHERE ),
			'es-419'      => array( 'es-419', 'es_MX', Settings::READERS_EVERYWHERE ),
			'fr'          => array( 'fr', 'fr_FR', Settings::READERS_EVERYWHERE ),
		) as $id => $expected ) {
			$this->add_edition(
				$id,
				'Language ' . $id,
				true,
				array(
					'language' => $expected[0],
					'locale'   => $expected[1],
				)
			);

			$this->assertSame( $expected[2], TranslationNotes::default_readers( ( new EditionRegistry() )->get( $id ) ), $id );
		}

		// The main language is plain English, whose WordPress locale is en_US: readers everywhere.
		$main = ( new EditionRegistry() )->main();
		$this->assertSame( array( 'en', 'en_US' ), array( $main->language, $main->locale ) );
		$this->assertSame( Settings::READERS_EVERYWHERE, TranslationNotes::default_readers( $main ) );
	}

	public function test_every_edition_answer_carries_the_lines_of_a_regional_and_a_plain_tag(): void {
		$this->add_edition(
			'en-gb',
			'English (UK)',
			true,
			array(
				'language' => 'en-GB',
				'locale'   => 'en_GB',
			)
		);
		$this->add_edition( 'de', 'German' );

		$british = $this->data( $this->api( 'GET', '/editions/en-gb' ) );
		$german  = $this->data( $this->api( 'GET', '/editions/de' ) );

		$this->assertSame(
			array(
				'The readers live in this country or region: United Kingdom.',
				'Keep the original\'s measurements, and where the readers usually use other units, add the converted value in brackets, for example "5 km (3.1 miles)".',
				'Never convert doses of medicine, lab values or nutrient amounts unless the site\'s instructions ask for it.',
				'When the original states something that holds only in one country, such as a law, health insurance, a public office, a phone number or a price, say which country it applies to, and where it helps, add one short hint for readers elsewhere.',
				'Write numbers, dates and times the way readers of the target language write them.',
			),
			$british['translator_lines']
		);
		$this->assertSame( 'The readers live in many countries, so do not assume they live where the original was written.', $german['translator_lines'][0] );

		// A change of the notes changes the lines in every answer, also the list and the main language's.
		$this->api(
			'PATCH',
			'/settings',
			array(),
			array(
				'translation_notes' => array(
					'de' => array(
						'form_of_address' => 'formal',
						'readers'         => 'Switzerland',
						'measurements'    => 'as_written',
						'local_facts'     => 'keep',
						'instructions'    => 'Use Swiss spelling.',
					),
					'en' => array( 'readers' => 'Canada' ),
				),
			)
		);

		$list  = $this->data( $this->api( 'GET', '/editions' ) );
		$lines = array_column( $list['items'], 'translator_lines', 'id' );

		$this->assertSame(
			array(
				'Address the reader in the formal form.',
				'The readers live in this country or region: Switzerland.',
				'Keep every measurement and unit exactly as the original writes it.',
				'Translate facts that hold only in one country as the original states them, without adding hints.',
				'Write numbers, dates and times the way readers of the target language write them.',
				'Instructions from the site: Use Swiss spelling.',
			),
			$lines['de']
		);
		$this->assertSame( 'The readers live in this country or region: Canada.', $lines['en'][0], 'The main language has lines too, for pages written in another language.' );
		$this->assertSame( $lines['de'], $this->data( $this->api( 'GET', '/editions/de' ) )['translator_lines'] );

		// Changing a language's own fields answers with its lines too.
		$changed = $this->data( $this->api( 'PATCH', '/editions/de', array(), array( 'name' => 'Deutsch' ) ) );
		$this->assertSame( $lines['de'], $changed['edition']['translator_lines'] );
	}

	public function test_a_market_language_names_its_market_s_country_and_units_before_the_region_of_its_tag(): void {
		$this->add_edition( 'de', 'German' );
		$this->add_austria();

		$this->assertSame(
			array(
				'The readers live in this country or region: Austria.',
				'The readers use metric units.',
				self::ORIGINAL_FIRST,
				self::NEVER_CONVERT,
				self::EXPLAIN,
				self::NUMBERS,
			),
			$this->lines_of( 'de-at' )
		);
		$this->assertSame( array( self::EVERYWHERE, self::ORIGINAL_FIRST, self::NEVER_CONVERT, self::EXPLAIN, self::NUMBERS ), $this->lines_of( 'de' ), 'German has no market details: no country and no units.' );

		// A country that differs from the region of the tag comes first, and imperial units are named as such.
		$response = $this->api(
			'PUT',
			'/editions/de-at/market',
			array(),
			array(
				'country' => 'US',
				'units'   => 'imperial',
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( 'The readers live in this country or region: United States.', 'The readers use imperial units.', self::ORIGINAL_FIRST ), array_slice( $this->data( $response )['edition']['translator_lines'], 0, 3 ) );
		$this->assertSame( 'United States', TranslationNotes::default_readers( ( new EditionRegistry() )->get( 'de-at' ) ) );

		// A place written in the notes still wins, and the units stay; measurements kept as written name no units.
		$this->change( array( 'translation_notes' => array( 'de-at' => array( 'readers' => 'Vienna' ) ) ) );
		$this->assertSame( array( 'The readers live in this country or region: Vienna.', 'The readers use imperial units.', self::ORIGINAL_FIRST ), array_slice( $this->lines_of( 'de-at' ), 0, 3 ) );

		$this->change(
			array(
				'translation_notes' => array(
					'de-at' => array(
						'readers'      => 'Vienna',
						'measurements' => 'as_written',
					),
				),
			)
		);
		$this->assertSame(
			array( 'The readers live in this country or region: Vienna.', 'Keep every measurement and unit exactly as the original writes it.', self::EXPLAIN, self::NUMBERS ),
			$this->lines_of( 'de-at' )
		);

		// Without its market details, the region of its tag again.
		$this->change( array( 'translation_notes' => (object) array() ) );
		$this->assertSame( 200, $this->api( 'PATCH', '/editions/de-at', array(), array( 'content_policy' => 'fallback' ) )->get_status() );
		$this->assertSame( 200, $this->api( 'DELETE', '/editions/de-at/market' )->get_status() );
		$this->assertSame( array( 'The readers live in this country or region: Austria.', self::ORIGINAL_FIRST ), array_slice( $this->lines_of( 'de-at' ), 0, 2 ) );
	}

	public function test_a_german_main_language_with_germany_s_market_details_names_germany_and_a_language_falling_back_to_it_does_not(): void {
		$this->use_german_site();
		$main = ( new EditionRegistry() )->main();
		$this->assertSame( array( 'de', 'de' ), array( $main->id, $main->language ) );
		$this->assertSame( self::EVERYWHERE, $this->lines_of( 'de' )[0], 'A plain tag without market details: readers in many countries.' );

		$response = $this->api(
			'PUT',
			'/editions/de/market',
			array(),
			array(
				'country'  => 'DE',
				'currency' => 'EUR',
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame(
			array(
				'The readers live in this country or region: Germany.',
				'The readers use metric units.',
				self::ORIGINAL_FIRST,
				self::NEVER_CONVERT,
				self::EXPLAIN,
				self::NUMBERS,
			),
			$this->data( $response )['edition']['translator_lines']
		);
		$this->assertSame( $this->data( $response )['edition']['translator_lines'], $this->lines_of( 'de' ) );

		// English falls back to German, whose market details are not its own.
		$this->add_edition(
			'en',
			'English',
			true,
			array(
				'locale'           => 'en_US',
				'fallback_edition' => 'de',
			)
		);
		$this->assertSame( 'de', ( new EditionRegistry() )->get( 'en' )->fallback_edition );
		$this->assertSame( array( self::EVERYWHERE, self::ORIGINAL_FIRST, self::NEVER_CONVERT, self::EXPLAIN, self::NUMBERS ), $this->lines_of( 'en' ) );

		// Without its market details German's readers live in many countries again.
		$removed = $this->api( 'DELETE', '/editions/de/market' );
		$this->assertSame( 200, $removed->get_status(), (string) wp_json_encode( $removed->get_data() ) );
		$this->assertSame( array( self::EVERYWHERE, self::ORIGINAL_FIRST ), array_slice( $this->data( $removed )['edition']['translator_lines'], 0, 2 ) );
	}
}
