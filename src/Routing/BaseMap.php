<?php
/**
 * Translated address bases of one edition.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Routing;

/**
 * Turns paths between an edition's translated bases and WordPress's own
 * (main) bases. Paths are relative to the edition's home address, without
 * a leading slash: `c/garten/`, `produkte/seite/2/`.
 *
 * - `to_main()` maps translated and earlier bases back to the main bases,
 *   so WordPress's own rewrite rules match the request. A single base on
 *   its own (`autor/`) is left alone, so a page with that slug keeps its
 *   address; an archive base on its own (`produkte/`) is mapped;
 * - `to_translated()` maps the main bases of a request path to the current
 *   translated ones, which tells whether a request needs a redirect;
 * - `link_path()` and `page_link_path()` translate the base of a link whose
 *   kind is known.
 *
 * A post type's one translated value stands for its single base and its
 * archive base: a request maps back to the archive when the rest of the
 * path is empty, a page number or a feed, and to the single base otherwise.
 *
 * The front item is the edition's translation of the fixed start of the
 * permalink structure (`thema` of `/thema/%postname%/`), which WordPress
 * puts in front of posts, date archives, author archives and the archives
 * whose rewrite uses it. Every path that continues below the main front
 * uses the edition's front: posts and date archives, which have no item of
 * their own, and the items, which hold their paths with the main front
 * (`thema/kategorie`). A request path is mapped in two steps, the front
 * first, then the base after it, so an address with the main front, the
 * translated one or an earlier one reaches WordPress's rules alike. The
 * front on its own is left alone, as a single base is. Immutable.
 *
 * @phpstan-type Item array{group:string,name:string,single:string,archive:string,single_translated:string,archive_translated:string,single_previous:list<string>,archive_previous:list<string>}
 * @phpstan-type Page array{main:string,translated:string,previous:list<string>}
 * @phpstan-type Front array{main:string,translated:string,previous:list<string>}
 */
final class BaseMap {

	public const SINGLE  = 'single';
	public const ARCHIVE = 'archive';

	/**
	 * Translatable bases that differ from the main edition's, or have earlier values.
	 *
	 * @var list<Item>
	 */
	private array $items;

	/**
	 * Pagination word.
	 *
	 * @var Page
	 */
	private array $page;

	/**
	 * The front item: the main front (empty when the permalink structure has
	 * no fixed start), the edition's translation (empty for none) and its
	 * earlier values, as paths without surrounding slashes.
	 *
	 * @var Front
	 */
	private array $front;

	/**
	 * Create the map.
	 *
	 * @param array $items Bases with a translation or earlier values.
	 * @phpstan-param list<Item> $items
	 * @param array $page  Pagination word.
	 * @phpstan-param Page $page
	 * @param array $front The front item.
	 * @phpstan-param Front|null $front
	 */
	public function __construct( array $items, array $page, ?array $front = null ) {
		$this->items = $items;
		$this->page  = $page;
		$this->front = $front ?? array(
			'main'       => '',
			'translated' => '',
			'previous'   => array(),
		);

		// Without a fixed start in the permalink structure a stored front has no effect.
		if ( '' === $this->front['main'] ) {
			$this->front['translated'] = '';
			$this->front['previous']   = array();
		}
	}

	/**
	 * A map that changes nothing.
	 *
	 * @return self
	 */
	public static function none(): self {
		return new self(
			array(),
			array(
				'main'       => 'page',
				'translated' => '',
				'previous'   => array(),
			)
		);
	}

	/**
	 * Whether the map changes anything.
	 *
	 * @return bool
	 */
	public function is_empty(): bool {
		return array() === $this->items && '' === $this->page['translated'] && array() === $this->page['previous'] && '' === $this->front['translated'] && array() === $this->front['previous'];
	}

	/**
	 * A request path with translated and earlier bases replaced by the main ones.
	 *
	 * @param string $path Path after the edition's home address.
	 * @return string
	 */
	public function to_main( string $path ): string {
		if ( $this->is_empty() ) {
			return $path;
		}

		list( $inner, $slash ) = self::trim( $path );

		foreach ( array_merge( array( $this->page['translated'] ), $this->page['previous'] ) as $word ) {
			if ( '' !== $word ) {
				$inner = self::replace_page_word( $inner, $word, $this->page['main'] );
			}
		}

		$front = $this->front_source( $inner );

		if ( '' !== $front ) {
			$best = $this->best_source( $inner );

			// A base of its own that is longer than the front, such as a
			// search word with a slash, wins over the front.
			if ( null === $best || strlen( $best[0] ) <= strlen( $front ) ) {
				$inner = self::join( $this->front['main'], substr( $inner, strlen( $front ) + 1 ) );
			}
		}

		$best = $this->best_source( $inner );

		if ( null !== $best ) {
			list( $source, $item ) = $best;
			$rest                  = ltrim( substr( $inner, strlen( $source ) ), '/' );
			$main                  = $this->main_for( $item, $source, $rest );

			// A single base needs something after it; on its own the path is
			// an ordinary address, such as a page that shares the word.
			if ( '' !== $rest || $main === $item['archive'] ) {
				$inner = self::join( $main, $rest );
			}
		}

		return self::untrim( $inner, $slash );
	}

	/**
	 * A request path with the main bases replaced by the current translated
	 * ones. A single base needs something after it, so a post that happens
	 * to share a base's slug is left alone. A path below the main front gets
	 * the edition's front, unless the base it starts with does not use the
	 * front.
	 *
	 * @param string $path Path in main bases, after the edition's home address.
	 * @return string
	 */
	public function to_translated( string $path ): string {
		if ( $this->is_empty() ) {
			return $path;
		}

		list( $inner, $slash ) = self::trim( $path );

		$best = null;

		foreach ( $this->items as $item ) {
			foreach ( array( self::SINGLE, self::ARCHIVE ) as $role ) {
				$main       = $item[ $role ];
				$translated = $item[ $role . '_translated' ];

				if ( '' === $main || '' === $translated || ! self::starts_with_path( $inner, $main ) ) {
					continue;
				}

				if ( self::SINGLE === $role && $inner === $main ) {
					continue;
				}

				if ( null === $best || strlen( $main ) > strlen( $best[0] ) ) {
					$best = array( $main, $translated );
				}
			}
		}

		if ( null !== $best ) {
			$inner = self::join( $best[1], ltrim( substr( $inner, strlen( $best[0] ) ), '/' ) );
		}

		if ( null === $best || $this->uses_front( $best[0] ) ) {
			$inner = $this->with_front( $inner );
		}

		return self::untrim( $this->with_page_word( $inner ), $slash );
	}

	/**
	 * The path of a link with the base of one kind translated. A link whose
	 * kind has no translated base of its own still gets the edition's front
	 * when its path starts with the main front, so parts without a
	 * translation follow the front (`topic/author/anna/`).
	 *
	 * @param string $path  Path after the edition's home address.
	 * @param string $group `taxonomies`, `post_types`, `author` or `search`; any other kind, such as `front` for posts and date archives, uses the front alone.
	 * @param string $name  Taxonomy or post type, empty for the others.
	 * @param string $role  `single` or `archive`.
	 * @return string
	 */
	public function link_path( string $path, string $group, string $name, string $role = self::SINGLE ): string {
		list( $inner, $slash ) = self::trim( $path );

		$changed = $inner;
		$front   = true;

		foreach ( $this->items as $item ) {
			if ( $item['group'] !== $group || $item['name'] !== $name ) {
				continue;
			}

			$archive    = self::ARCHIVE === $role;
			$main       = $archive ? $item['archive'] : $item['single'];
			$translated = $archive ? $item['archive_translated'] : $item['single_translated'];

			if ( '' !== $main && '' !== $translated && self::starts_with_path( $inner, $main ) ) {
				$changed = self::join( $translated, ltrim( substr( $inner, strlen( $main ) ), '/' ) );
				$front   = $this->uses_front( $main );
			}

			break;
		}

		if ( $front ) {
			$changed = $this->with_front( $changed );
		}

		return $changed === $inner ? $path : self::untrim( $changed, $slash );
	}

	/**
	 * The path of a post or date archive link with the edition's front.
	 *
	 * @param string $path Path after the edition's home address.
	 * @return string
	 */
	public function front_path( string $path ): string {
		return $this->link_path( $path, 'front', '' );
	}

	/**
	 * The edition's translation of the front, or empty when it uses the main one.
	 *
	 * @return string
	 */
	public function front(): string {
		return $this->front['translated'];
	}

	/**
	 * The longest translated or earlier base a path starts with, and its item.
	 *
	 * @param string $inner Path without surrounding slashes.
	 * @return array{0:string,1:Item}|null
	 */
	private function best_source( string $inner ): ?array {
		$best = null;

		foreach ( $this->items as $item ) {
			$sources = array_merge(
				array( $item['single_translated'], $item['archive_translated'] ),
				$item['single_previous'],
				$item['archive_previous']
			);

			foreach ( $sources as $source ) {
				if ( '' !== $source && self::starts_with_path( $inner, $source ) && ( null === $best || strlen( $source ) > strlen( $best[0] ) ) ) {
					$best = array( $source, $item );
				}
			}
		}

		return $best;
	}

	/**
	 * The edition's front or earlier front a path continues below, or empty.
	 * The front on its own is an ordinary address, such as a page with that
	 * slug. A path below a longer main front is a main path, such as the old
	 * address `blog/artikel/<slug>` when the edition translates the main
	 * front `blog/artikel` as `blog`: it stays as it is, so WordPress finds
	 * the post and the old address redirects to the new one.
	 *
	 * @param string $inner Path without surrounding slashes.
	 * @return string
	 */
	private function front_source( string $inner ): string {
		$found = '';

		foreach ( array_merge( array( $this->front['translated'] ), $this->front['previous'] ) as $source ) {
			if ( '' !== $source && $source !== $this->front['main'] && str_starts_with( $inner, $source . '/' ) && strlen( $source ) > strlen( $found ) ) {
				$found = $source;
			}
		}

		if ( '' !== $found && $this->uses_front( $inner ) && strlen( $this->front['main'] ) > strlen( $found ) ) {
			return '';
		}

		return $found;
	}

	/**
	 * Whether a main path continues below the main front, so it uses the
	 * edition's front.
	 *
	 * @param string $main Main path.
	 * @return bool
	 */
	private function uses_front( string $main ): bool {
		return '' !== $this->front['main'] && str_starts_with( $main, $this->front['main'] . '/' );
	}

	/**
	 * A path below the main front with the edition's front in its place.
	 *
	 * @param string $inner Path without surrounding slashes.
	 * @return string
	 */
	private function with_front( string $inner ): string {
		if ( '' === $this->front['translated'] || ! $this->uses_front( $inner ) ) {
			return $inner;
		}

		return $this->front['translated'] . substr( $inner, strlen( $this->front['main'] ) );
	}

	/**
	 * The path of a paginated link with the translated pagination word.
	 * WordPress builds the next page's link from the current address, so a
	 * path can end in both words (`seite/2/page/3/`); every trailing page part
	 * is removed and the page number is added once in the translated word.
	 *
	 * @param string   $path    Path after the edition's home address.
	 * @param int|null $pagenum Page the link is for, or null to keep the path's own number.
	 * @return string
	 */
	public function page_link_path( string $path, ?int $pagenum = null ): string {
		$word = $this->page['translated'];

		if ( '' === $word ) {
			return $path;
		}

		list( $inner, $slash ) = self::trim( $path );

		$words   = '(?:' . preg_quote( $this->page['main'], '#' ) . '|' . preg_quote( $word, '#' ) . ')';
		$pattern = '#(?:^|/)' . $words . '/([0-9]+)$#';
		$found   = null;

		while ( 1 === preg_match( $pattern, $inner, $match ) ) {
			$found ??= (int) $match[1];
			$inner   = (string) preg_replace( $pattern, '', $inner );
		}

		$number = $pagenum ?? $found;

		if ( null === $number || $number <= 1 ) {
			return self::untrim( $inner, $slash || '' === $inner );
		}

		return self::untrim( self::join( $inner, $word . '/' . $number ), $slash );
	}

	/**
	 * The translated pagination word, or empty when the edition uses the main one.
	 *
	 * @return string
	 */
	public function page_word(): string {
		return $this->page['translated'];
	}

	/**
	 * A path with a trailing `page/<n>` in the translated pagination word.
	 *
	 * @param string $inner Path without surrounding slashes.
	 * @return string
	 */
	private function with_page_word( string $inner ): string {
		if ( '' === $this->page['translated'] ) {
			return $inner;
		}

		return self::replace_page_word( $inner, $this->page['main'], $this->page['translated'] );
	}

	/**
	 * The main path a translated or earlier base stands for.
	 *
	 * @param array  $item   Base.
	 * @phpstan-param Item $item
	 * @param string $source Translated or earlier path that matched.
	 * @param string $rest   Rest of the path after it.
	 * @return string
	 */
	private function main_for( array $item, string $source, string $rest ): string {
		$is_single  = $source === $item['single_translated'] || in_array( $source, $item['single_previous'], true );
		$is_archive = $source === $item['archive_translated'] || in_array( $source, $item['archive_previous'], true );

		if ( $is_archive && '' !== $item['archive'] && ( ! $is_single || '' === $item['single'] || $this->is_archive_rest( $rest ) ) ) {
			return $item['archive'];
		}

		return '' !== $item['single'] ? $item['single'] : $item['archive'];
	}

	/**
	 * Whether the rest of a path after a post type's base belongs to its
	 * archive: nothing, a page number or a feed.
	 *
	 * @param string $rest Rest of the path, in main bases.
	 * @return bool
	 */
	private function is_archive_rest( string $rest ): bool {
		$rest = trim( $rest, '/' );

		return '' === $rest || 1 === preg_match( '#^(?:' . preg_quote( $this->page['main'], '#' ) . '/[0-9]+|feed(?:/[^/]+)?|feed|rdf|rss|rss2|atom)$#', $rest );
	}

	/**
	 * Replace a trailing `<word>/<n>` pagination part.
	 *
	 * @param string $inner Path without surrounding slashes.
	 * @param string $from  Word to replace.
	 * @param string $to    Word to put in.
	 * @return string
	 */
	private static function replace_page_word( string $inner, string $from, string $to ): string {
		return (string) preg_replace( '#(^|/)' . preg_quote( $from, '#' ) . '/([0-9]+)$#', '${1}' . $to . '/${2}', $inner );
	}

	/**
	 * Whether a path is a base or continues below it.
	 *
	 * @param string $path Path without surrounding slashes.
	 * @param string $base Base path.
	 * @return bool
	 */
	private static function starts_with_path( string $path, string $base ): bool {
		return $path === $base || str_starts_with( $path, $base . '/' );
	}

	/**
	 * A path without surrounding slashes, and whether it ended in one.
	 *
	 * @param string $path Path.
	 * @return array{0:string,1:bool}
	 */
	private static function trim( string $path ): array {
		return array( trim( $path, '/' ), str_ends_with( $path, '/' ) );
	}

	/**
	 * A path with its trailing slash back.
	 *
	 * @param string $inner Path without surrounding slashes.
	 * @param bool   $slash Whether it ends in a slash.
	 * @return string
	 */
	private static function untrim( string $inner, bool $slash ): string {
		return '' === $inner ? '' : $inner . ( $slash ? '/' : '' );
	}

	/**
	 * Two path parts joined by a slash.
	 *
	 * @param string $first  First part.
	 * @param string $second Second part.
	 * @return string
	 */
	private static function join( string $first, string $second ): string {
		return trim( $first . '/' . $second, '/' );
	}
}
