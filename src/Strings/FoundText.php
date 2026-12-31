<?php
/**
 * A text found in a theme, a plugin or the site's own list.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Strings;

/**
 * One translatable text as a scan found it: its text domain, context,
 * original and plural original, and whether visitors see it
 * (`ShownToVisitors` decides that while the scan still knows the file).
 */
final class FoundText {

	/**
	 * Create a found text.
	 *
	 * @param string      $domain   Text domain.
	 * @param string      $original Original (the singular of a plural text).
	 * @param string      $context  Context, empty for none.
	 * @param string|null $plural   Plural original, null for none.
	 * @param bool        $shown_to_visitors Whether visitors see it.
	 */
	public function __construct(
		public readonly string $domain,
		public readonly string $original,
		public readonly string $context = '',
		public readonly ?string $plural = null,
		public readonly bool $shown_to_visitors = true
	) {
	}

	/**
	 * The same text, marked as one visitors do not see.
	 *
	 * @return self
	 */
	public function not_shown(): self {
		return new self( $this->domain, $this->original, $this->context, $this->plural, false );
	}

	/**
	 * The catalogue key of the text.
	 *
	 * @return string
	 */
	public function hash(): string {
		return CatalogueString::hash( $this->domain, $this->context, $this->original );
	}

	/**
	 * Texts without duplicates, the first of each key kept (a plural
	 * original found later fills one that had none). A text found in a
	 * place visitors see and in one they do not counts as shown.
	 *
	 * @param array $texts Texts.
	 * @phpstan-param list<FoundText> $texts
	 * @return list<FoundText>
	 */
	public static function unique( array $texts ): array {
		$unique = array();

		foreach ( $texts as $text ) {
			if ( '' === $text->original || '' === $text->domain ) {
				continue;
			}

			$key      = $text->hash();
			$existing = $unique[ $key ] ?? null;

			if ( null === $existing ) {
				$unique[ $key ] = $text;
				continue;
			}

			$kept  = null === $existing->plural && null !== $text->plural ? $text : $existing;
			$shown = $existing->shown_to_visitors || $text->shown_to_visitors;

			$unique[ $key ] = $kept->shown_to_visitors === $shown ? $kept : new self( $kept->domain, $kept->original, $kept->context, $kept->plural, $shown );
		}

		return array_values( $unique );
	}
}
