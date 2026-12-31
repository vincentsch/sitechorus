<?php
/**
 * One language as Polylang stores it.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Import\Polylang;

/**
 * A term of Polylang's `language` taxonomy: its name, slug (the language
 * code), order (`term_group`) and, from the serialised description, the
 * locale, direction, flag code and whether it is active (Polylang Pro's
 * inactive languages store `active` false). The matching `term_language`
 * term (`pll_<slug>`) holds the language of terms.
 */
final class PolylangLanguage {

	/**
	 * Keys of the description that SiteChorus reads.
	 */
	public const KNOWN_FIELDS = array( 'locale', 'rtl', 'flag_code', 'active' );

	/**
	 * Create a language.
	 *
	 * @param int      $term_id          Term ID of the `language` term.
	 * @param int      $term_taxonomy_id Its term taxonomy ID, the object of post relationships.
	 * @param int      $term_language_id Term taxonomy ID of its `term_language` term, 0 when missing.
	 * @param string   $slug             Language code.
	 * @param string   $name             Name, as Polylang shows it (usually in the language itself).
	 * @param string   $locale           WordPress locale.
	 * @param bool     $rtl              Whether it is written right to left.
	 * @param string   $flag             Flag code, empty for none.
	 * @param int      $order            Polylang's order (`term_group`).
	 * @param bool     $active           Whether visitors see it.
	 * @param string[] $extra_fields     Other description keys, from add-ons.
	 * @phpstan-param list<string> $extra_fields
	 */
	public function __construct(
		public readonly int $term_id,
		public readonly int $term_taxonomy_id,
		public readonly int $term_language_id,
		public readonly string $slug,
		public readonly string $name,
		public readonly string $locale,
		public readonly bool $rtl,
		public readonly string $flag,
		public readonly int $order,
		public readonly bool $active = true,
		public readonly array $extra_fields = array()
	) {
	}

	/**
	 * The language tag Polylang prints in `<html lang>`: the locale with a hyphen.
	 *
	 * @return string
	 */
	public function polylang_tag(): string {
		$parts = explode( '_', $this->locale );

		return implode( '-', array_slice( $parts, 0, 2 ) );
	}
}
