<?php
/**
 * Which texts of a theme visitors see.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Strings;

/**
 * Decides, while a scan still knows where a theme's text came from,
 * whether visitors see it on the site's pages. Not shown:
 *
 * - theme.json labels (palette, gradient, font size and style variation
 *   names: every context of WordPress's `theme-i18n.json`), which only the
 *   editors show;
 * - pattern titles and descriptions, the pattern's metadata WordPress
 *   translates for the inserter;
 * - the body text of patterns that no template or template part uses. A
 *   pattern inserted into a post is copied into the post's content, so its
 *   text is translated as content and cannot be traced back to the pattern.
 *
 * Everything else counts as shown, and so does a text found in both kinds
 * of places (`FoundText::unique()`). Templates and template parts are the
 * active theme's as WordPress resolves them (`get_block_templates()`:
 * the theme's files and the person's changes in the Site Editor), and a
 * pattern that a used pattern includes is used too. Files are read, never
 * run.
 */
final class ShownToVisitors {

	/**
	 * Contexts of pattern metadata, as WordPress translates them.
	 */
	public const PATTERN_CONTEXTS = array( 'Pattern title', 'Pattern description' );

	/**
	 * The folder of a theme's patterns, below its root.
	 */
	private const PATTERNS_FOLDER = 'patterns';

	/**
	 * The theme's root folder, resolved.
	 *
	 * @var string
	 */
	private string $root;

	/**
	 * Pattern slugs that templates and template parts use, by slug; null
	 * until first needed.
	 *
	 * @var array<string,true>|null
	 */
	private ?array $used = null;

	/**
	 * Contexts of theme.json labels, by context; null until first needed.
	 *
	 * @var array<string,true>|null
	 */
	private static ?array $theme_contexts = null;

	/**
	 * Create the decision for one theme.
	 *
	 * @param string $root The theme's folder.
	 */
	public function __construct( string $root ) {
		$real       = realpath( $root );
		$this->root = false === $real ? rtrim( $root, '/\\' ) : $real;
	}

	/**
	 * Whether a context marks a label only the editors show: a theme.json
	 * label or pattern metadata.
	 *
	 * @param string $context Gettext context.
	 * @return bool
	 */
	public static function is_editor_label( string $context ): bool {
		if ( '' === $context ) {
			return false;
		}

		if ( in_array( $context, self::PATTERN_CONTEXTS, true ) ) {
			return true;
		}

		if ( null === self::$theme_contexts ) {
			$contexts = array();
			$schema   = JsonFields::schema( JsonFields::THEME_SCHEMA );
			// The schema's leaves are the contexts.
			array_walk_recursive(
				$schema,
				static function ( mixed $leaf ) use ( &$contexts ): void {
					if ( is_string( $leaf ) && '' !== $leaf ) {
						$contexts[ $leaf ] = true;
					}
				}
			);
			self::$theme_contexts = $contexts;
		}

		return isset( self::$theme_contexts[ $context ] );
	}

	/**
	 * Whether a file of the theme is a pattern no template or template
	 * part uses.
	 *
	 * @param string $path File.
	 * @return bool
	 */
	public function is_unused_pattern( string $path ): bool {
		$slug = $this->pattern_slug( $path );

		return null !== $slug && ! isset( $this->used_slugs()[ $slug ] );
	}

	/**
	 * Whether a `.pot` entry of the theme shows to visitors: not when its
	 * context marks an editor label, nor when every place it comes from
	 * (`#:` references, relative to the theme's folder) is theme.json, a
	 * style variation or a pattern no template uses.
	 *
	 * @param string $context    Gettext context.
	 * @param array  $references References without their line numbers.
	 * @phpstan-param list<string> $references
	 * @return bool
	 */
	public function shows_entry( string $context, array $references ): bool {
		if ( self::is_editor_label( $context ) ) {
			return false;
		}

		if ( array() === $references ) {
			return true;
		}

		foreach ( $references as $reference ) {
			$reference = ltrim( str_replace( '\\', '/', $reference ), './' );

			if ( 'theme.json' === $reference || ( str_starts_with( $reference, 'styles/' ) && str_ends_with( $reference, '.json' ) ) ) {
				continue;
			}

			if ( ! $this->is_unused_pattern( $this->root . '/' . $reference ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A pattern file's title and description, the metadata WordPress
	 * translates for the inserter, as texts visitors do not see; empty
	 * for any other file.
	 *
	 * @param string $path   File.
	 * @param string $domain Text domain.
	 * @return list<FoundText>
	 */
	public function pattern_metadata( string $path, string $domain ): array {
		if ( null === $this->pattern_slug( $path ) ) {
			return array();
		}

		$headers = get_file_data(
			$path,
			array(
				'title'       => 'Title',
				'description' => 'Description',
			)
		);
		$texts   = array();

		foreach ( array(
			'title'       => self::PATTERN_CONTEXTS[0],
			'description' => self::PATTERN_CONTEXTS[1],
		) as $header => $context ) {
			$value = trim( (string) ( $headers[ $header ] ?? '' ) );

			if ( '' !== $value ) {
				$texts[] = new FoundText( $domain, $value, $context, null, false );
			}
		}

		return $texts;
	}

	/**
	 * The slug of a pattern file of the theme (`patterns/*.php` with a
	 * `Slug` header), else null.
	 *
	 * @param string $path File.
	 * @return string|null
	 */
	private function pattern_slug( string $path ): ?string {
		$real = realpath( $path );
		$real = false === $real ? $path : $real;

		if ( ! str_ends_with( $real, '.php' ) || dirname( $real ) !== $this->root . DIRECTORY_SEPARATOR . self::PATTERNS_FOLDER ) {
			return null;
		}

		return self::slug_of( $real );
	}

	/**
	 * The `Slug` header of a pattern file, else null.
	 *
	 * @param string $file Pattern file.
	 * @return string|null
	 */
	private static function slug_of( string $file ): ?string {
		$slug = trim( (string) ( get_file_data( $file, array( 'slug' => 'Slug' ) )['slug'] ?? '' ) );

		return '' === $slug ? null : $slug;
	}

	/**
	 * Pattern slugs the active theme's templates and template parts use,
	 * with the patterns those patterns use in turn.
	 *
	 * @return array<string,true>
	 */
	private function used_slugs(): array {
		if ( null !== $this->used ) {
			return $this->used;
		}

		$files = array();

		// The theme's own patterns and its parent's, which a child theme's templates may use.
		foreach ( array_unique( array( $this->root, (string) get_stylesheet_directory(), (string) get_template_directory() ) ) as $folder ) {
			$found = glob( rtrim( $folder, '/\\' ) . '/' . self::PATTERNS_FOLDER . '/*.php' );

			foreach ( false === $found ? array() : $found as $file ) {
				$slug = self::slug_of( $file );

				if ( null !== $slug && ! isset( $files[ $slug ] ) ) {
					$files[ $slug ] = $file;
				}
			}
		}

		$queue = array();

		foreach ( array( 'wp_template', 'wp_template_part' ) as $type ) {
			foreach ( get_block_templates( array(), $type ) as $template ) {
				$queue = array_merge( $queue, self::referenced( (string) $template->content ) );
			}
		}

		$used = array();

		while ( array() !== $queue ) {
			$slug = (string) array_shift( $queue );

			if ( isset( $used[ $slug ] ) ) {
				continue;
			}

			$used[ $slug ] = true;

			if ( isset( $files[ $slug ] ) && is_readable( $files[ $slug ] ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads the theme's pattern file, never runs it.
				$queue = array_merge( $queue, self::referenced( (string) file_get_contents( $files[ $slug ] ) ) );
			}
		}

		$this->used = $used;

		return $used;
	}

	/**
	 * The pattern slugs block markup uses (`<!-- wp:pattern {"slug":…} /-->`).
	 *
	 * @param string $markup Block markup.
	 * @return list<string>
	 */
	private static function referenced( string $markup ): array {
		if ( ! str_contains( $markup, 'wp:pattern' ) && ! str_contains( $markup, 'wp:core/pattern' ) ) {
			return array();
		}

		preg_match_all( '/<!--\s+wp:(?:core\/)?pattern\s+(\{.*?\})\s*\/?-->/s', $markup, $matches );
		$slugs = array();

		foreach ( $matches[1] as $attributes ) {
			$decoded = json_decode( $attributes, true );

			if ( is_array( $decoded ) && is_string( $decoded['slug'] ?? null ) && '' !== $decoded['slug'] ) {
				$slugs[] = $decoded['slug'];
			}
		}

		return $slugs;
	}
}
