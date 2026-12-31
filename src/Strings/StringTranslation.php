<?php
/**
 * A text's translation in one edition.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Strings;

/**
 * The translation of a catalogue text into one edition: one text, or one
 * text per plural form for a text with plural forms, with who wrote it.
 * Stored as the text, or as a JSON list of the forms.
 */
final class StringTranslation {

	public const BY_PERSON = 'person';
	public const BY_RUN    = 'run';
	public const BY_IMPORT = 'import';

	/**
	 * Every origin.
	 */
	public const ORIGINS = array( self::BY_PERSON, self::BY_RUN, self::BY_IMPORT );

	/**
	 * Create a translation.
	 *
	 * @param int    $string_id  Catalogue ID of the text.
	 * @param string $edition    Edition ID.
	 * @param array  $forms      The text, or one text per plural form.
	 * @phpstan-param list<string> $forms
	 * @param bool   $plural     Whether the forms are plural forms.
	 * @param string $origin     `person`, `run` or `import`.
	 * @param int    $updated_by User who wrote it last, 0 for none.
	 * @param string $updated_at When (UTC, MySQL format).
	 */
	public function __construct(
		public readonly int $string_id,
		public readonly string $edition,
		public readonly array $forms,
		public readonly bool $plural,
		public readonly string $origin,
		public readonly int $updated_by = 0,
		public readonly string $updated_at = ''
	) {
	}

	/**
	 * The text of a translation without plural forms (the first form otherwise).
	 *
	 * @return string
	 */
	public function text(): string {
		return $this->forms[0] ?? '';
	}

	/**
	 * Whether a person wrote it: runs never overwrite it.
	 *
	 * @return bool
	 */
	public function by_person(): bool {
		return self::BY_PERSON === $this->origin;
	}

	/**
	 * The stored value: the text, or the forms as a JSON list.
	 *
	 * @return string
	 */
	public function stored(): string {
		return $this->plural ? (string) wp_json_encode( array_values( $this->forms ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : $this->text();
	}

	/**
	 * The forms of a stored value.
	 *
	 * @param string $stored Stored value.
	 * @param bool   $plural Whether the text has plural forms.
	 * @return list<string>
	 */
	public static function forms_of( string $stored, bool $plural ): array {
		if ( ! $plural ) {
			return array( $stored );
		}

		$forms = json_decode( $stored, true );

		return is_array( $forms ) ? array_values( array_map( 'strval', array_filter( $forms, 'is_scalar' ) ) ) : array( $stored );
	}

	/**
	 * The value in a translation file: the forms joined with `\0`.
	 *
	 * @return string
	 */
	public function file_value(): string {
		return implode( "\0", $this->forms );
	}
}
