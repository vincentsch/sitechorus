<?php
/**
 * The sitemaps of the site's own routes.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo\Integrations;

use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\OwnRoutes;
use SiteChorus\Seo\Alternates;

/**
 * What the sitemaps of pages a site serves from its own rewrite rules
 * (`Routing\OwnRoutes`) list, for WordPress's sitemaps (`CoreRouteSitemaps`)
 * and those of Yoast SEO and Rank Math (`YoastRouteSitemaps`,
 * `RankMathRouteSitemaps`): for each kind of route, the pages the request's
 * language has, as many per sitemap page as the sitemap takes, with the
 * alternates of each (`links_of()`) under the head's rules. A hidden
 * language has none.
 */
final class RouteSitemaps {

	/**
	 * How the plugins name a kind's sitemap: this and the kind, such as
	 * `routes-catalog` in `routes-catalog-sitemap.xml`.
	 */
	private const TYPE = 'routes-';

	/**
	 * Alternates of the entries listed so far (language tag or `x-default`
	 * => address), by entry address.
	 *
	 * @var array<string,array<string,string>>
	 */
	private static array $links = array();

	/**
	 * How many sitemap pages a kind has in the request's language.
	 *
	 * @param string $kind     The kind's name.
	 * @param int    $per_page Entries per sitemap page.
	 * @return int 0 for an unknown kind.
	 */
	public static function pages( string $kind, int $per_page ): int {
		return PluginOutput::serves_sitemaps() ? (int) ceil( OwnRoutes::count( $kind, CurrentRequest::edition() ) / max( 1, $per_page ) ) : 0;
	}

	/**
	 * The entries of a sitemap page, whose alternates `links_of()` answers
	 * from then on.
	 *
	 * @param string $kind     The kind's name.
	 * @param int    $page     Sitemap page, from 1.
	 * @param int    $per_page Entries per sitemap page.
	 * @return list<array{loc:string,lastmod:string|null}> Nothing for an unknown kind.
	 */
	public static function entries( string $kind, int $page, int $per_page ): array {
		if ( $page < 1 || $per_page < 1 || ! PluginOutput::serves_sitemaps() ) {
			return array();
		}

		$edition    = CurrentRequest::edition();
		$alternates = new Alternates();
		$listed     = array();

		foreach ( OwnRoutes::entries( $kind, $edition, ( $page - 1 ) * $per_page, $per_page ) as $entry ) {
			$loc                 = $entry['url'];
			self::$links[ $loc ] = SitemapRenderer::links( $loc, $alternates->for_route( $entry['versions'], $edition ) )[ $loc ] ?? array();
			$listed[]            = array(
				'loc'     => $loc,
				'lastmod' => $entry['lastmod'],
			);
		}

		return $listed;
	}

	/**
	 * The alternates of an entry listed for one of the site's own routes, by
	 * language tag (and `x-default`); null for every other entry.
	 *
	 * @param string $loc Entry address.
	 * @return array<string,string>|null
	 */
	public static function links_of( string $loc ): ?array {
		return self::$links[ $loc ] ?? null;
	}

	/**
	 * Forget the entries, once a sitemap is rendered.
	 */
	public static function forget(): void {
		self::$links = array();
	}

	/**
	 * The kind a plugin's sitemap type names, such as `catalog` for
	 * `routes-catalog`; null for every other type.
	 *
	 * @param string $type The plugin's sitemap type.
	 * @return string|null
	 */
	public static function kind_of( string $type ): ?string {
		$kind = str_starts_with( $type, self::TYPE ) ? substr( $type, strlen( self::TYPE ) ) : '';

		return isset( OwnRoutes::kinds()[ $kind ] ) ? $kind : null;
	}

	/**
	 * A plugin's index entries: every sitemap page of every kind. The first
	 * page has no number, as the plugins write theirs.
	 *
	 * @param int      $per_page Entries per sitemap page.
	 * @param callable $address  The plugin's address for a file name.
	 * @phpstan-param callable(string):string $address
	 * @return list<array{loc:string,lastmod:string}>
	 */
	public static function index_links( int $per_page, callable $address ): array {
		$links = array();

		foreach ( array_keys( OwnRoutes::kinds() ) as $kind ) {
			$pages = self::pages( (string) $kind, $per_page );

			for ( $page = 1; $page <= $pages; $page++ ) {
				$links[] = array(
					'loc'     => $address( self::TYPE . $kind . '-sitemap' . ( 1 === $page ? '' : $page ) . '.xml' ),
					'lastmod' => '',
				);
			}
		}

		return $links;
	}

	/**
	 * A plugin's entries of a sitemap page, with the date where the plugins
	 * read it.
	 *
	 * @param string $type     The plugin's sitemap type.
	 * @param int    $page     Sitemap page, from 1.
	 * @param int    $per_page Entries per sitemap page.
	 * @return list<array{loc:string,mod:string|null}>
	 */
	public static function plugin_entries( string $type, int $page, int $per_page ): array {
		$kind = self::kind_of( $type );

		return array_map(
			static fn ( array $entry ): array => array(
				'loc' => $entry['loc'],
				'mod' => $entry['lastmod'],
			),
			null === $kind ? array() : self::entries( $kind, $page, $per_page )
		);
	}
}
