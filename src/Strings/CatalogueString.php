<?php
/**
 * One text of the string catalogue.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Strings;

/**
 * A text a theme, a plugin or the site shows, as gettext identifies it: its
 * text domain, its context and its original (with the plural original for
 * a text with plural forms), plus where it was found and when.
 */
final class CatalogueString {

	public const FROM_THEME  = 'theme';
	public const FROM_PLUGIN = 'plugin';
	public const FROM_SITE   = 'site';
	public const FROM_IMPORT = 'import';

	/**
	 * Every kind of source.
	 */
	public const SOURCE_KINDS = array( self::FROM_THEME, self::FROM_PLUGIN, self::FROM_SITE, self::FROM_IMPORT );

	/**
	 * Create a text.
	 *
	 * @param int         $id          Catalogue ID.
	 * @param string      $domain      Text domain.
	 * @param string      $context     Gettext context, empty for none.
	 * @param string      $original    Original text (the singular for a plural text).
	 * @param string|null $plural      Plural original, null for a text without plural forms.
	 * @param string      $source_kind `theme`, `plugin`, `site` or `import`.
	 * @param string      $source_slug The theme's or plugin's slug, `site`, or the import's.
	 * @param string      $first_seen  When a scan first found it (UTC, MySQL format).
	 * @param string      $last_seen   When a scan last found it (UTC, MySQL format).
	 * @param bool        $shown_to_visitors Whether visitors see it, as the last scan decided (`ShownToVisitors`).
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $domain,
		public readonly string $context,
		public readonly string $original,
		public readonly ?string $plural,
		public readonly string $source_kind,
		public readonly string $source_slug,
		public readonly string $first_seen = '',
		public readonly string $last_seen = '',
		public readonly bool $shown_to_visitors = true
	) {
	}

	/**
	 * Whether the text has plural forms.
	 *
	 * @return bool
	 */
	public function has_plural(): bool {
		return null !== $this->plural;
	}

	/**
	 * The key that makes a text unique: domain, context and original.
	 *
	 * @param string $domain   Text domain.
	 * @param string $context  Context.
	 * @param string $original Original.
	 * @return string SHA-256 in hex.
	 */
	public static function hash( string $domain, string $context, string $original ): string {
		return hash( 'sha256', $domain . "\0" . $context . "\0" . $original );
	}

	/**
	 * Its key in a translation file: the context, `\4`, and the original.
	 *
	 * @return string
	 */
	public function file_key(): string {
		return '' === $this->context ? $this->original : $this->context . "\4" . $this->original;
	}
}
