<?php
/**
 * The texts of a media file in other languages.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Media;

/**
 * The alt text, caption, title and description of one attachment for each
 * edition other than the main one, as stored in its post meta
 * `_sitechorus_media_texts`: `{ "de": { "alt": "…", "caption": "…" } }`.
 * Empty texts are never kept, and neither are editions without a text, so
 * a missing text always means "use the main edition's". The main edition
 * uses WordPress's own fields. Immutable.
 */
final class MediaTexts {

	public const META = '_sitechorus_media_texts';

	public const ALT         = 'alt';
	public const CAPTION     = 'caption';
	public const TITLE       = 'title';
	public const DESCRIPTION = 'description';

	/**
	 * Every text, in the order the API lists them.
	 */
	public const FIELDS = array( self::ALT, self::CAPTION, self::TITLE, self::DESCRIPTION );

	/**
	 * The most characters one text may have.
	 */
	public const MAX_LENGTH = 1000;

	/**
	 * Create the texts.
	 *
	 * @param array<string,array<string,string>> $texts Non-empty texts by edition ID and field.
	 */
	private function __construct( private readonly array $texts ) {
	}

	/**
	 * No texts.
	 *
	 * @return self
	 */
	public static function none(): self {
		return new self( array() );
	}

	/**
	 * The texts as stored, with anything that is not a non-empty text of a
	 * known field left out.
	 *
	 * @param mixed $value Stored meta value.
	 * @return self
	 */
	public static function from_meta( mixed $value ): self {
		$texts = array();

		foreach ( is_array( $value ) ? $value : array() as $edition => $fields ) {
			if ( ! is_string( $edition ) || '' === $edition || ! is_array( $fields ) ) {
				continue;
			}

			$kept = self::clean( $fields );

			if ( array() !== $kept ) {
				$texts[ $edition ] = $kept;
			}
		}

		return new self( $texts );
	}

	/**
	 * The texts of an edition, by field. Fields without a text are left out.
	 *
	 * @param string $edition Edition ID.
	 * @return array<string,string>
	 */
	public function of( string $edition ): array {
		return $this->texts[ $edition ] ?? array();
	}

	/**
	 * One text of an edition, or null when the edition has none of its own.
	 *
	 * @param string $edition Edition ID.
	 * @param string $field   `alt`, `caption`, `title` or `description`.
	 * @return string|null
	 */
	public function text( string $edition, string $field ): ?string {
		return $this->texts[ $edition ][ $field ] ?? null;
	}

	/**
	 * The texts with one edition's texts changed: a text sets the field, null
	 * or an empty text removes it, and fields not named stay as they are.
	 *
	 * @param string                    $edition Edition ID.
	 * @param array<string,string|null> $changes Texts by field.
	 * @return self
	 */
	public function with( string $edition, array $changes ): self {
		$fields = $this->of( $edition );

		foreach ( $changes as $field => $text ) {
			if ( ! in_array( $field, self::FIELDS, true ) ) {
				continue;
			}

			if ( null === $text ) {
				unset( $fields[ $field ] );
			} else {
				$fields[ $field ] = $text;
			}
		}

		$texts             = $this->texts;
		$texts[ $edition ] = $fields;

		return self::from_meta( $texts );
	}

	/**
	 * The fields whose text differs in an edition between these texts and others.
	 *
	 * @param self   $other   Other texts.
	 * @param string $edition Edition ID.
	 * @return list<string>
	 */
	public function changed_fields( self $other, string $edition ): array {
		return array_values(
			array_filter(
				self::FIELDS,
				fn ( string $field ): bool => $this->text( $edition, $field ) !== $other->text( $edition, $field )
			)
		);
	}

	/**
	 * Whether no edition has a text.
	 *
	 * @return bool
	 */
	public function is_empty(): bool {
		return array() === $this->texts;
	}

	/**
	 * The value to store in the meta.
	 *
	 * @return array<string,array<string,string>>
	 */
	public function to_meta(): array {
		return $this->texts;
	}

	/**
	 * Known fields with a non-empty text, in the order of FIELDS.
	 *
	 * @param array<mixed> $fields Texts by field.
	 * @return array<string,string>
	 */
	private static function clean( array $fields ): array {
		$kept = array();

		foreach ( self::FIELDS as $field ) {
			$text = $fields[ $field ] ?? null;

			if ( is_string( $text ) && '' !== trim( $text ) ) {
				$kept[ $field ] = $text;
			}
		}

		return $kept;
	}
}
