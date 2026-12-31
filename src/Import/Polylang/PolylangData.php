<?php
/**
 * Everything the importer reads from Polylang's storage.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Import\Polylang;

/**
 * Polylang's data as it is in the database, read in one pass by
 * `PolylangReader`: languages, the language of every post and term, the
 * translation groups, the `polylang` settings, the translated texts, the
 * language switcher menu items, and what has no SiteChorus meaning.
 * Immutable.
 *
 * @phpstan-type PostRow array{language:string,type:string,status:string,date:string}
 * @phpstan-type TermRow array{language:string,taxonomy:string}
 * @phpstan-type Group array{id:int,members:array<string,int>}
 * @phpstan-type Unassigned array{kind:string,type:string,id:int}
 */
final class PolylangData {

	/**
	 * Address modes of Polylang's `force_lang` setting.
	 */
	public const MODE_CONTENT   = 0;
	public const MODE_DIRECTORY = 1;
	public const MODE_SUBDOMAIN = 2;
	public const MODE_DOMAINS   = 3;

	/**
	 * Post types and taxonomies Polylang always translates.
	 */
	public const BUILT_IN_POST_TYPES = array( 'post', 'page' );
	public const BUILT_IN_TAXONOMIES = array( 'category', 'post_tag' );

	/**
	 * Create the data.
	 *
	 * @param array<string,PolylangLanguage>                $languages   Languages by slug, in Polylang's order.
	 * @param array<string,mixed>                           $settings    The `polylang` option.
	 * @param array<int,array<string,string>>               $posts       Posts with a language, by ID.
	 * @phpstan-param array<int,PostRow> $posts
	 * @param array<int,array<string,string>>               $terms       Terms with a language, by term ID.
	 * @phpstan-param array<int,TermRow> $terms
	 * @param list<array{id:int,members:array<string,int>}> $post_groups Translation groups of posts.
	 * @param list<array{id:int,members:array<string,int>}> $term_groups Translation groups of terms.
	 * @param array<string,array<string,string>>            $strings     Translated texts by language slug: original => translation.
	 * @param array<int,int>                                $switchers   Language switcher items by menu ID.
	 * @param list<array{kind:string,type:string,id:int}>   $unassigned  Posts and terms of translated types without a language.
	 * @param array<string,int>                             $extras      Data without a SiteChorus meaning: what it is => how many.
	 */
	public function __construct(
		public readonly array $languages,
		public readonly array $settings,
		public readonly array $posts,
		public readonly array $terms,
		public readonly array $post_groups,
		public readonly array $term_groups,
		public readonly array $strings,
		public readonly array $switchers,
		public readonly array $unassigned,
		public readonly array $extras
	) {
	}

	/**
	 * Whether there is anything to import: at least one language.
	 *
	 * @return bool
	 */
	public function exists(): bool {
		return array() !== $this->languages;
	}

	/**
	 * Slug of the default language: the setting, else the first language.
	 *
	 * @return string
	 */
	public function default_language(): string {
		$default = $this->settings['default_lang'] ?? '';

		if ( is_string( $default ) && isset( $this->languages[ $default ] ) ) {
			return $default;
		}

		return (string) array_key_first( $this->languages );
	}

	/**
	 * How the language shows in addresses (`force_lang`).
	 *
	 * @return int
	 */
	public function mode(): int {
		$mode = $this->settings['force_lang'] ?? self::MODE_DIRECTORY;

		return is_numeric( $mode ) && in_array( (int) $mode, array( self::MODE_CONTENT, self::MODE_DIRECTORY, self::MODE_SUBDOMAIN, self::MODE_DOMAINS ), true ) ? (int) $mode : self::MODE_DIRECTORY;
	}

	/**
	 * A boolean setting.
	 *
	 * @param string $key Setting.
	 * @return bool
	 */
	public function flag( string $key ): bool {
		return ! empty( $this->settings[ $key ] );
	}

	/**
	 * The address of each language in "domains" mode, by slug.
	 *
	 * @return array<string,string>
	 */
	public function domains(): array {
		$domains = array();

		foreach ( is_array( $this->settings['domains'] ?? null ) ? $this->settings['domains'] : array() as $slug => $url ) {
			if ( is_string( $slug ) && is_string( $url ) && '' !== $url ) {
				$domains[ $slug ] = $url;
			}
		}

		return $domains;
	}

	/**
	 * A list setting of names.
	 *
	 * @param string $key Setting.
	 * @return list<string>
	 */
	public function names( string $key ): array {
		$value = $this->settings[ $key ] ?? array();

		return is_array( $value ) ? array_values( array_unique( array_filter( $value, static fn ( mixed $name ): bool => is_string( $name ) && '' !== $name ) ) ) : array();
	}

	/**
	 * Post types Polylang translates: posts and pages, the ones its settings
	 * name, and every other type that has posts with a language. Media files
	 * are handled apart (see Media).
	 *
	 * @return list<string>
	 */
	public function post_types(): array {
		$types = array_merge( self::BUILT_IN_POST_TYPES, $this->names( 'post_types' ), array_column( $this->posts, 'type' ) );

		return array_values( array_diff( array_unique( $types ), array( 'attachment', 'nav_menu_item', 'revision' ) ) );
	}

	/**
	 * Taxonomies Polylang translates: categories and tags, the ones its
	 * settings name, and every other taxonomy that has terms with a language.
	 *
	 * @return list<string>
	 */
	public function taxonomies(): array {
		$taxonomies = array_merge( self::BUILT_IN_TAXONOMIES, $this->names( 'taxonomies' ), array_column( $this->terms, 'taxonomy' ) );

		return array_values( array_diff( array_unique( $taxonomies ), array( 'nav_menu', 'post_format' ) ) );
	}

	/**
	 * The menus of every theme location: theme => location => language => menu ID.
	 *
	 * @return array<string,array<string,array<string,int>>>
	 */
	public function nav_menus(): array {
		$menus = array();

		foreach ( is_array( $this->settings['nav_menus'] ?? null ) ? $this->settings['nav_menus'] : array() as $theme => $locations ) {
			if ( ! is_string( $theme ) || ! is_array( $locations ) ) {
				continue;
			}

			foreach ( $locations as $location => $languages ) {
				if ( ! is_string( $location ) || ! is_array( $languages ) ) {
					continue;
				}

				foreach ( $languages as $slug => $menu ) {
					if ( is_string( $slug ) && is_numeric( $menu ) && (int) $menu > 0 ) {
						$menus[ $theme ][ $location ][ $slug ] = (int) $menu;
					}
				}
			}
		}

		return $menus;
	}

	/**
	 * Number of language switcher menu items on the site.
	 *
	 * @return int
	 */
	public function switcher_count(): int {
		return array_sum( $this->switchers );
	}
}
