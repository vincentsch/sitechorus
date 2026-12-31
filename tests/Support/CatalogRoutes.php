<?php
/**
 * A product catalog served from rewrite rules of its own.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use WP;

/**
 * Stands in for a site's own plugin that serves pages which are no posts:
 * `/preisvergleich/<slug>/` sets nothing but the plugin's query variable,
 * and `/angebote/<slug>/` is carried by a page. It declares the kind of
 * route `catalog` as `docs/developer/markets.md` shows.
 */
final class CatalogRoutes {

	/**
	 * The languages each catalog page exists in, by slug.
	 *
	 * @var array<string,list<string>>
	 */
	public array $pages = array(
		'handmuehlen' => array( 'en', 'de', 'de-at' ),
		'teekannen'   => array( 'de', 'de-at' ),
		'tea-towels'  => array( 'en' ),
	);

	/**
	 * Page that carries `/angebote/<slug>/`, 0 for none.
	 *
	 * @var int
	 */
	public int $carrier = 0;

	/**
	 * Answers `versions` in place of the catalog, when set: `fn( array $versions, WP $wp ): mixed`.
	 *
	 * @var callable|null
	 */
	public $answer = null;

	/**
	 * How often each callback was called.
	 *
	 * @var array<string,int>
	 */
	public array $calls = array(
		'versions' => 0,
		'count'    => 0,
		'entries'  => 0,
	);

	/**
	 * Register the rewrite rules, the query variable and the kind of route.
	 * WordPress's rules must be flushed again after each change of the
	 * permalink structure.
	 *
	 * @param int $carrier Page that carries `/angebote/<slug>/`, 0 for none.
	 */
	public function register( int $carrier = 0 ): void {
		$this->carrier = $carrier;

		add_filter( 'query_vars', static fn ( array $vars ): array => array_merge( $vars, array( 'catalog' ) ) );
		add_rewrite_rule( '^preisvergleich/([^/]+)/page/([0-9]+)/?$', 'index.php?catalog=$matches[1]&paged=$matches[2]', 'top' );
		add_rewrite_rule( '^preisvergleich/([^/]+)/?$', 'index.php?catalog=$matches[1]', 'top' );

		if ( $carrier > 0 ) {
			add_rewrite_rule( '^angebote/([^/]+)/?$', 'index.php?page_id=' . $carrier . '&catalog=$matches[1]', 'top' );
		}

		flush_rewrite_rules( false );
		// The test suite gives every test a new WordPress environment, set up before this query variable was added.
		$GLOBALS['wp']->add_query_var( 'catalog' );
		$this->declare_routes();
		// A site declares its routes when its plugin loads, before WordPress sets its sitemaps up; the test suite set up the first test's before.
		$GLOBALS['wp_sitemaps'] = null;
	}

	/**
	 * Declare the kind of route.
	 */
	public function declare_routes(): void {
		add_filter( 'sitechorus_own_routes', array( $this, 'routes' ) );
	}

	/**
	 * Add the kind of route.
	 *
	 * @param array<string,array<string,callable>> $routes Kinds of routes.
	 * @return array<string,array<string,callable>>
	 */
	public function routes( array $routes ): array {
		$routes['catalog'] = array(
			'versions' => array( $this, 'versions' ),
			'count'    => array( $this, 'count' ),
			'entries'  => array( $this, 'entries' ),
		);

		return $routes;
	}

	/**
	 * The versions of the catalog page a request asks for.
	 *
	 * @param WP $wp The request.
	 * @return mixed
	 */
	public function versions( WP $wp ) {
		++$this->calls['versions'];

		$slug = (string) ( $wp->query_vars['catalog'] ?? '' );

		if ( '' === $slug ) {
			return null;
		}

		$base     = isset( $wp->query_vars['page_id'] ) ? 'angebote' : 'preisvergleich';
		$page     = (int) ( $wp->query_vars['paged'] ?? 0 );
		$versions = $this->addresses( $slug, $base, $page > 1 ? "page/{$page}/" : '' );

		return null === $this->answer ? $versions : ( $this->answer )( $versions, $wp );
	}

	/**
	 * How many catalog pages a language has.
	 *
	 * @param string $edition Language ID.
	 * @return int
	 */
	public function count( string $edition ): int {
		++$this->calls['count'];

		return count( $this->slugs( $edition ) );
	}

	/**
	 * Some of a language's catalog pages.
	 *
	 * @param string $edition Language ID.
	 * @param int    $offset  How many to skip.
	 * @param int    $limit   How many at most.
	 * @return list<array<string,mixed>>
	 */
	public function entries( string $edition, int $offset, int $limit ): array {
		++$this->calls['entries'];

		return array_map(
			function ( string $slug ) use ( $edition ): array {
				$versions = $this->addresses( $slug );

				return array(
					'url'      => $versions[ $edition ],
					'lastmod'  => '2026-11-02 08:30:00',
					'versions' => $versions,
				);
			},
			array_slice( $this->slugs( $edition ), $offset, $limit )
		);
	}

	/**
	 * A catalog page's address in each language it exists in.
	 *
	 * @param string $slug Slug.
	 * @param string $base First part of the address.
	 * @param string $tail Last part of the address.
	 * @return array<string,string>
	 */
	public function addresses( string $slug, string $base = 'preisvergleich', string $tail = '' ): array {
		$versions = array();

		foreach ( $this->pages[ $slug ] ?? array() as $edition ) {
			// False where the visitor may not see the language.
			if ( sitechorus_switch_edition( $edition ) ) {
				$versions[ $edition ] = home_url( "/{$base}/{$slug}/{$tail}" );
				sitechorus_restore_edition();
			}
		}

		return $versions;
	}

	/**
	 * The slugs of a language's catalog pages.
	 *
	 * @param string $edition Language ID.
	 * @return list<string>
	 */
	private function slugs( string $edition ): array {
		return array_keys( array_filter( $this->pages, static fn ( array $editions ): bool => in_array( $edition, $editions, true ) ) );
	}
}
