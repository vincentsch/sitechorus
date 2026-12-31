<?php
/**
 * The translation notes as lines for translation sources.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources;

use SiteChorus\Admin\LanguageChoices;
use SiteChorus\Editions\Edition;
use SiteChorus\Markets\Countries;
use SiteChorus\Settings\Settings;
use SiteChorus\Switcher\Languages;

/**
 * What a language's translation notes (Settings → General, "How to
 * translate": the form of address, where the readers live, how to write
 * measurements and facts that hold in one country, and the site's
 * instructions) ask of a translation source, in the English lines every
 * source receives. The batches make them (`notes.lines` of
 * `Sync\SegmentBatch::document()`, `Media\MediaParts::batch()` and
 * `Strings\StringParts::batch()`), with their target language: WordPress AI
 * adds them to its prompt, UnSpar gets them joined as the batch's notes,
 * and agents read them in the segments document. The lines are fixed
 * sentences; only the place where the readers live and the instructions
 * are the site's own words, and the instructions come last, so they can
 * refine everything above them. The sentence for people
 * (`form_of_address_text`, in the site's language) is never sent.
 *
 * For a language with market details of its own (`Edition::$market`,
 * never details borrowed along its fallback chain), the readers live in
 * its market's country unless its note names a place, and the lines name
 * its market's units when measurements are converted.
 */
final class TranslationNotes {

	/**
	 * The line that names the units a market's readers use, by the
	 * market's `units`.
	 */
	public const UNITS_LINES = array(
		'metric'   => 'The readers use metric units.',
		'imperial' => 'The readers use imperial units.',
	);

	/**
	 * The lines of a language's translation note, in this order: the form
	 * of address (none for `default`), the readers, the market's units (only
	 * for a language with market details of its own whose measurements are
	 * converted), measurements, the rule for doses and lab values when
	 * measurements are converted, facts that hold in one country, numbers
	 * and dates, and the site's instructions. Joined with spaces they stay
	 * within the 2,000 characters UnSpar takes, even with a 60-character
	 * place, the market's units and 1,000 characters of instructions.
	 *
	 * @param array<mixed> $note   A translation note (`Settings::translation_note()`): `form_of_address`, `instructions`, `readers` (absent for the language's default), `measurements` and `local_facts`.
	 * @param Edition      $target The language translated into, whose market details and tag give the default readers.
	 * @return list<string>
	 */
	public static function lines( array $note, Edition $target ): array {
		$lines = array();
		$form  = is_string( $note['form_of_address'] ?? null ) ? $note['form_of_address'] : 'default';

		if ( 'formal' === $form || 'informal' === $form ) {
			$lines[] = sprintf( 'Address the reader in the %s form.', $form );
		}

		$readers = is_string( $note['readers'] ?? null ) && '' !== trim( $note['readers'] ) ? trim( $note['readers'] ) : self::default_readers( $target );

		$lines[] = Settings::READERS_EVERYWHERE === $readers
			? 'The readers live in many countries, so do not assume they live where the original was written.'
			: 'The readers live in this country or region: ' . rtrim( $readers, '.' ) . '.';

		$measurements = in_array( $note['measurements'] ?? null, Settings::MEASUREMENTS, true ) ? (string) $note['measurements'] : Settings::MEASUREMENTS[0];

		if ( 'as_written' === $measurements ) {
			$lines[] = 'Keep every measurement and unit exactly as the original writes it.';
		} else {
			// Converting needs the readers' units, which a market names.
			if ( null !== $target->market ) {
				$lines[] = self::UNITS_LINES[ 'imperial' === ( $target->market['units'] ?? null ) ? 'imperial' : 'metric' ];
			}

			$lines[] = 'readers_first' === $measurements
				? 'Give measurements in the units the readers usually use, with the original\'s value in brackets, for example "3.1 miles (5 km)".'
				: 'Keep the original\'s measurements, and where the readers usually use other units, add the converted value in brackets, for example "5 km (3.1 miles)".';
			$lines[] = 'Never convert doses of medicine, lab values or nutrient amounts unless the site\'s instructions ask for it.';
		}

		$lines[] = 'keep' === ( $note['local_facts'] ?? null )
			? 'Translate facts that hold only in one country as the original states them, without adding hints.'
			: 'When the original states something that holds only in one country, such as a law, health insurance, a public office, a phone number or a price, say which country it applies to, and where it helps, add one short hint for readers elsewhere.';

		$lines[] = 'Write numbers, dates and times the way readers of the target language write them.';

		$instructions = is_string( $note['instructions'] ?? null ) ? trim( $note['instructions'] ) : '';

		if ( '' !== $instructions ) {
			$lines[] = 'Instructions from the site: ' . $instructions;
		}

		return $lines;
	}

	/**
	 * Where a language's readers live when its note names no place, the
	 * first of these that applies:
	 *
	 * - the English name of its market's country from the bundled table
	 *   (`Markets\Countries`), when the language has market details of its
	 *   own with a country the table has: "Germany" for a German main
	 *   language with Germany's details, also where the country differs
	 *   from the region of its tag. Details it would borrow along its
	 *   fallback chain never count;
	 * - the region of its tag when the tag has a region subtag (two letters
	 *   or three digits) and the bundled languages table has a row for
	 *   exactly that tag, such as "United Kingdom" for `en-GB`;
	 * - `everywhere` for every other tag (`en`, `de`, `ca-valencia`,
	 *   `es-419`).
	 *
	 * Never the WordPress locale, which is `en_US` for plain English, and
	 * never the languages table's fallback to the base language. Plain tags
	 * without market details read no table.
	 *
	 * @param Edition $edition Language.
	 * @return string `everywhere`, or the English name of the country or region.
	 */
	public static function default_readers( Edition $edition ): string {
		$country = $edition->market['country'] ?? null;

		if ( is_string( $country ) && Countries::is_country( $country ) ) {
			return Countries::country_name( $country, 'en_US' );
		}

		if ( 1 !== preg_match( '/^[a-z]{2,3}(?:-[a-z]{3}){0,3}(?:-[a-z]{4})?-(?:[a-z]{2}|[0-9]{3})(?:-|$)/i', $edition->language ) ) {
			return Settings::READERS_EVERYWHERE;
		}

		$row = Languages::all()[ $edition->language ] ?? null;

		return null === $row ? Settings::READERS_EVERYWHERE : LanguageChoices::region_name( $row );
	}

	/**
	 * The `notes` of a batch of image or theme texts: the form of address
	 * and the instructions as stored, and the lines every source gets.
	 *
	 * @param array<mixed> $note   A translation note (`Settings::translation_note()`).
	 * @param Edition      $target The language translated into.
	 * @return array{form_of_address:string,instructions:string,lines:list<string>}
	 */
	public static function of_note( array $note, Edition $target ): array {
		return array(
			'form_of_address' => is_string( $note['form_of_address'] ?? null ) ? $note['form_of_address'] : 'default',
			'instructions'    => is_string( $note['instructions'] ?? null ) ? $note['instructions'] : '',
			'lines'           => self::lines( $note, $target ),
		);
	}

	/**
	 * The lines a batch carries (`notes.lines`), for the sources that send
	 * them as they are: a list of texts, empty when the batch has none.
	 *
	 * @param array<mixed> $notes A batch's `notes`.
	 * @return list<string>
	 */
	public static function of_batch( array $notes ): array {
		$lines = is_array( $notes['lines'] ?? null ) ? $notes['lines'] : array();

		return array_values( array_filter( $lines, static fn ( mixed $line ): bool => is_string( $line ) && '' !== $line ) );
	}
}
