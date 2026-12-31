<?php
/**
 * Validates the settings that are sent to translation sources.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Settings;

use SiteChorus\Editions\Edition;
use SiteChorus\Sources\TranslationNotes;

/**
 * Checks input for the glossary, the translation notes and the translatable
 * custom fields. Every problem is collected with its field, so a request
 * learns about all of them at once.
 *
 * @phpstan-import-type GlossaryEntry from Settings
 * @phpstan-import-type TranslationNote from Settings
 * @phpstan-type Problem array{code:string,field:string,message:string}
 */
final class TranslationSettingsInput {

	/**
	 * Longest glossary term, translation or note, in characters.
	 */
	public const TEXT_LIMIT = 500;

	/**
	 * Meta key prefixes that are never translated: SiteChorus's own and WordPress's internal ones.
	 */
	public const RESERVED_META_PREFIXES = array( '_sitechorus_', '_wp_', '_edit_' );

	/**
	 * Problems found so far.
	 *
	 * @var list<Problem>
	 */
	private array $problems = array();

	/**
	 * The fields of a translation note.
	 */
	public const NOTE_FIELDS = array( 'form_of_address', 'instructions', 'readers', 'measurements', 'local_facts' );

	/**
	 * Editions that exist, by ID.
	 *
	 * @var array<string,Edition>
	 */
	private readonly array $editions;

	/**
	 * Create the checker.
	 *
	 * @param array $editions Editions that exist: their IDs, and their market details and language tags for the default readers.
	 * @phpstan-param list<Edition> $editions
	 */
	public function __construct( array $editions ) {
		$by_id = array();

		foreach ( $editions as $edition ) {
			$by_id[ $edition->id ] = $edition;
		}

		$this->editions = $by_id;
	}

	/**
	 * Problems found by the checks run so far.
	 *
	 * @return list<Problem>
	 */
	public function problems(): array {
		return $this->problems;
	}

	/**
	 * A glossary from input.
	 *
	 * @param mixed $value Input.
	 * @return list<GlossaryEntry>
	 */
	public function glossary( mixed $value ): array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			$this->problem( 'glossary', __( 'The glossary must be a list of terms.', 'sitechorus' ) );
			return array();
		}

		if ( count( $value ) > Settings::GLOSSARY_LIMIT ) {
			/* translators: %d: Most entries allowed. */
			$this->problem( 'glossary', sprintf( __( 'The glossary can have at most %d terms.', 'sitechorus' ), Settings::GLOSSARY_LIMIT ) );
			return array();
		}

		$entries = array();
		$seen    = array();

		foreach ( $value as $index => $entry ) {
			$field = 'glossary[' . $index . ']';

			if ( ! is_array( $entry ) || ( array_is_list( $entry ) && array() !== $entry ) ) {
				$this->problem( $field, __( 'Each glossary entry must be an object with a term.', 'sitechorus' ) );
				continue;
			}

			$term = $this->text( $entry['term'] ?? null, $field . '.term', true );

			if ( null !== $term ) {
				$folded = mb_strtolower( $term );

				if ( isset( $seen[ $folded ] ) ) {
					/* translators: %s: Glossary term. */
					$this->problem( $field . '.term', sprintf( __( 'The glossary lists "%s" twice.', 'sitechorus' ), $term ) );
				}

				$seen[ $folded ] = true;
			}

			$translations = $this->glossary_translations( $entry['translations'] ?? array(), $field . '.translations' );
			$note         = $this->text( $entry['note'] ?? '', $field . '.note', false );

			$unknown = array_diff( array_keys( $entry ), array( 'term', 'translations', 'note' ) );

			foreach ( $unknown as $key ) {
				/* translators: %s: Field name. */
				$this->problem( $field . '.' . $key, sprintf( __( 'Glossary entries have no field called "%s".', 'sitechorus' ), (string) $key ) );
			}

			if ( null !== $term && null !== $translations && null !== $note && array() === $unknown ) {
				$entries[] = array(
					'term'         => $term,
					'translations' => $translations,
					'note'         => $note,
				);
			}
		}//end foreach

		return $entries;
	}

	/**
	 * Translation notes per edition from input.
	 *
	 * @param mixed $value Input.
	 * @return array<string,TranslationNote>
	 */
	public function translation_notes( mixed $value ): array {
		if ( ! is_array( $value ) || ( array_is_list( $value ) && array() !== $value ) ) {
			$this->problem( 'translation_notes', __( 'The translation notes must be an object with one entry per language ID.', 'sitechorus' ) );
			return array();
		}

		$notes = array();

		foreach ( $value as $edition => $note ) {
			$field = 'translation_notes.' . $edition;

			if ( ! $this->edition_exists( (string) $edition, $field ) ) {
				continue;
			}

			if ( ! is_array( $note ) || ( array_is_list( $note ) && array() !== $note ) ) {
				$this->problem( $field, __( 'Each translation note must be an object with "form_of_address", "instructions", "readers", "measurements" and "local_facts".', 'sitechorus' ) );
				continue;
			}

			$entry = $this->translation_note( $note, $field, $this->editions[ (string) $edition ] );

			// A note with only default values is the same as none.
			if ( null !== $entry && Settings::default_note() !== $entry ) {
				$notes[ (string) $edition ] = $entry;
			}
		}//end foreach

		ksort( $notes );

		return $notes;
	}

	/**
	 * One language's translation note from input; every problem of its
	 * fields is recorded. A `readers` equal to the language's default
	 * (`TranslationNotes::default_readers()`: its market's country, else
	 * its tag's region, else `everywhere`) is left out, so the default keeps
	 * following the language's market details and tag. Any other place, and
	 * `everywhere` for a language whose default is a place, is stored.
	 *
	 * @param array<mixed> $note    Input.
	 * @param string       $field   Field path, `translation_notes.<id>`.
	 * @param Edition      $edition The note's language.
	 * @return TranslationNote|null Null when a field is invalid.
	 */
	private function translation_note( array $note, string $field, Edition $edition ): ?array {
		$valid = true;
		$form  = $note['form_of_address'] ?? 'default';

		if ( ! in_array( $form, Settings::FORMS_OF_ADDRESS, true ) ) {
			$this->problem( $field . '.form_of_address', __( 'The form of address must be "default", "formal" or "informal".', 'sitechorus' ) );
			$valid = false;
		}

		$instructions = $note['instructions'] ?? '';

		if ( ! is_string( $instructions ) ) {
			$this->problem( $field . '.instructions', __( 'The instructions must be text.', 'sitechorus' ) );
			$valid = false;
		} elseif ( mb_strlen( trim( $instructions ) ) > Settings::INSTRUCTIONS_LIMIT ) {
			/* translators: %d: Most characters allowed. */
			$this->problem( $field . '.instructions', sprintf( __( 'The instructions can have at most %d characters.', 'sitechorus' ), Settings::INSTRUCTIONS_LIMIT ) );
			$valid = false;
		}

		$readers = $note['readers'] ?? null;

		if ( null !== $readers ) {
			$readers = is_string( $readers ) ? sanitize_text_field( $readers ) : '';

			if ( '' === $readers ) {
				$this->problem( $field . '.readers', __( 'Name the country or region where the readers live.', 'sitechorus' ) );
				$valid = false;
			} elseif ( mb_strlen( $readers ) > Settings::READERS_PLACE_LIMIT ) {
				/* translators: %d: Most characters allowed. */
				$this->problem( $field . '.readers', sprintf( __( 'Where the readers live can have at most %d characters.', 'sitechorus' ), Settings::READERS_PLACE_LIMIT ) );
				$valid = false;
			}
		}

		$measurements = $note['measurements'] ?? Settings::MEASUREMENTS[0];

		if ( ! in_array( $measurements, Settings::MEASUREMENTS, true ) ) {
			$this->problem( $field . '.measurements', __( 'Measurements are "original_first", "readers_first" or "as_written".', 'sitechorus' ) );
			$valid = false;
		}

		$local_facts = $note['local_facts'] ?? Settings::LOCAL_FACTS[0];

		if ( ! in_array( $local_facts, Settings::LOCAL_FACTS, true ) ) {
			$this->problem( $field . '.local_facts', __( 'Facts that hold in one country are "explain" or "keep".', 'sitechorus' ) );
			$valid = false;
		}

		foreach ( array_keys( $note ) as $key ) {
			if ( ! in_array( $key, self::NOTE_FIELDS, true ) ) {
				/* translators: %s: Field name. */
				$this->problem( $field . '.' . $key, sprintf( __( 'Translation notes have no field called "%s".', 'sitechorus' ), (string) $key ) );
				$valid = false;
			}
		}

		if ( ! $valid || ! is_string( $form ) || ! is_string( $instructions ) || ! is_string( $measurements ) || ! is_string( $local_facts ) ) {
			return null;
		}

		$entry = array(
			'form_of_address' => $form,
			'instructions'    => trim( $instructions ),
		);

		if ( is_string( $readers ) && TranslationNotes::default_readers( $edition ) !== $readers ) {
			$entry['readers'] = $readers;
		}

		$entry['measurements'] = $measurements;
		$entry['local_facts']  = $local_facts;

		return $entry;
	}

	/**
	 * Custom field keys from input, for `translatable_meta_keys`,
	 * `copied_meta_keys` or `ignored_meta_keys`: the same key rules apply
	 * to all three.
	 *
	 * @param mixed  $value Input.
	 * @param string $field The setting.
	 * @return list<string>
	 */
	public function meta_keys( mixed $value, string $field = 'translatable_meta_keys' ): array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			$this->problem(
				$field,
				match ( $field ) {
					'copied_meta_keys'  => __( 'The custom fields to copy must be a list of field names.', 'sitechorus' ),
					'ignored_meta_keys' => __( 'The custom fields to leave alone must be a list of field names.', 'sitechorus' ),
					default             => __( 'The custom fields to translate must be a list of field names.', 'sitechorus' ),
				}
			);
			return array();
		}

		$keys = array();

		foreach ( $value as $index => $key ) {
			$path = $field . '[' . $index . ']';

			if ( ! is_string( $key ) || '' === trim( $key ) || strlen( $key ) > 255 ) {
				$this->problem( $path, __( 'A custom field name must be text of 1 to 255 characters.', 'sitechorus' ) );
				continue;
			}

			foreach ( self::RESERVED_META_PREFIXES as $prefix ) {
				if ( str_starts_with( $key, $prefix ) ) {
					$this->problem(
						$path,
						match ( $field ) {
							/* translators: %s: Custom field name. */
							'copied_meta_keys'  => sprintf( __( 'The custom field "%s" belongs to WordPress or SiteChorus and cannot be copied.', 'sitechorus' ), $key ),
							/* translators: %s: Custom field name. */
							'ignored_meta_keys' => sprintf( __( 'The custom field "%s" belongs to WordPress or SiteChorus, which decide what happens to it.', 'sitechorus' ), $key ),
							/* translators: %s: Custom field name. */
							default             => sprintf( __( 'The custom field "%s" belongs to WordPress or SiteChorus and cannot be translated.', 'sitechorus' ), $key ),
						}
					);
					continue 2;
				}
			}

			$keys[] = $key;
		}//end foreach

		return array_values( array_unique( $keys ) );
	}

	/**
	 * Check that each custom field is in at most one of the lists:
	 * translated, copied, or left alone. The problem names the key in the
	 * last list the change named that holds it.
	 *
	 * @param array<string,list<string>> $lists   Keys by setting, in the order `translatable_meta_keys`, `copied_meta_keys`, `ignored_meta_keys`.
	 * @param array                      $changed The settings the change named.
	 * @phpstan-param list<string> $changed
	 */
	public function check_meta_overlap( array $lists, array $changed ): void {
		$holders = array();

		foreach ( $lists as $field => $keys ) {
			foreach ( $keys as $index => $key ) {
				$holders[ $key ][ $field ] = $index;
			}
		}

		foreach ( $holders as $key => $fields ) {
			if ( count( $fields ) < 2 ) {
				continue;
			}

			$named = array_values( array_intersect( array_keys( $fields ), $changed ) );
			$field = array() === $named ? (string) array_key_last( $fields ) : $named[ count( $named ) - 1 ];

			$this->problem(
				$field . '[' . $fields[ $field ] . ']',
				isset( $fields['ignored_meta_keys'] )
					/* translators: %s: Custom field name. */
					? sprintf( __( 'The custom field "%s" is left alone, so it cannot also be translated or copied.', 'sitechorus' ), (string) $key )
					/* translators: %s: Custom field name. */
					: sprintf( __( 'The custom field "%s" is either translated or copied, not both.', 'sitechorus' ), (string) $key )
			);
		}
	}

	/**
	 * Glossary translations by edition from input.
	 *
	 * @param mixed  $value Input.
	 * @param string $field Field path.
	 * @return array<string,string>|null
	 */
	private function glossary_translations( mixed $value, string $field ): ?array {
		if ( ! is_array( $value ) || ( array_is_list( $value ) && array() !== $value ) ) {
			$this->problem( $field, __( 'Glossary translations must be an object with one text per language ID.', 'sitechorus' ) );
			return null;
		}

		$translations = array();
		$valid        = true;

		foreach ( $value as $edition => $text ) {
			if ( ! $this->edition_exists( (string) $edition, $field . '.' . $edition ) ) {
				$valid = false;
				continue;
			}

			$text = $this->text( $text, $field . '.' . $edition, false );

			if ( null === $text ) {
				$valid = false;
			} elseif ( '' !== $text ) {
				$translations[ (string) $edition ] = $text;
			}
		}

		ksort( $translations );

		return $valid ? $translations : null;
	}

	/**
	 * A short text from input, trimmed.
	 *
	 * @param mixed  $value    Input.
	 * @param string $field    Field path.
	 * @param bool   $required Whether it may be empty.
	 * @return string|null Null when invalid.
	 */
	private function text( mixed $value, string $field, bool $required ): ?string {
		if ( ! is_string( $value ) ) {
			$this->problem( $field, __( 'This value must be text.', 'sitechorus' ) );
			return null;
		}

		$value = trim( $value );

		if ( $required && '' === $value ) {
			$this->problem( $field, __( 'This value cannot be empty.', 'sitechorus' ) );
			return null;
		}

		if ( mb_strlen( $value ) > self::TEXT_LIMIT ) {
			/* translators: %d: Most characters allowed. */
			$this->problem( $field, sprintf( __( 'This text can have at most %d characters.', 'sitechorus' ), self::TEXT_LIMIT ) );
			return null;
		}

		return $value;
	}

	/**
	 * Whether an edition exists; records a problem when not.
	 *
	 * @param string $edition Edition ID.
	 * @param string $field   Field path.
	 * @return bool
	 */
	private function edition_exists( string $edition, string $field ): bool {
		if ( isset( $this->editions[ $edition ] ) ) {
			return true;
		}

		/* translators: %s: Language ID the request named. */
		$this->problem( $field, sprintf( __( 'There is no language with the ID "%s".', 'sitechorus' ), $edition ) );

		return false;
	}

	/**
	 * Record a problem.
	 *
	 * @param string $field   Field path.
	 * @param string $message Plain sentence.
	 */
	private function problem( string $field, string $message ): void {
		$this->problems[] = array(
			'code'    => 'sitechorus_invalid_setting',
			'field'   => $field,
			'message' => $message,
		);
	}
}
