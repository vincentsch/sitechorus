<?php
/**
 * Base class for tests of search engine output.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Seo;

use SiteChorus\Seo\Alternates;
use SiteChorus\Seo\HeadTags;
use SiteChorus\Tests\Support\RequestsTestCase;

/**
 * A bilingual site (English at the root, German at /de/ showing originals
 * where a translation is missing, hidden French at /fr/) with linked
 * posts, pages, a static front page and posts page, categories, a product
 * type with an archive and an English-only category.
 */
abstract class SearchEngineTestCase extends RequestsTestCase {

	/**
	 * Fixture IDs.
	 *
	 * @var array<string,int>
	 */
	protected array $ids = array();

	public function set_up(): void {
		parent::set_up();
		register_post_type(
			'product',
			array(
				'public'      => true,
				'has_archive' => 'products',
				'rewrite'     => array( 'slug' => 'product' ),
			)
		);
		$this->use_permalinks( '/%postname%/' );
		$this->add_german( true, array( 'content_policy' => 'fallback' ) );
		$this->add_hidden_french();
		update_option( 'posts_per_page', 2 );

		$this->ids['garden']    = $this->term_in(
			'en',
			'category',
			array(
				'name' => 'Garden',
				'slug' => 'garden',
			)
		);
		$this->ids['garten']    = $this->term_in(
			'de',
			'category',
			array(
				'name' => 'Garten',
				'slug' => 'garten',
			)
		);
		$this->ids['preserves'] = $this->term_in(
			'en',
			'category',
			array(
				'name' => 'Preserves',
				'slug' => 'preserves',
			)
		);
		$this->ids['vorraete']  = $this->term_in(
			'de',
			'category',
			array(
				'name' => 'Vorräte',
				'slug' => 'vorraete',
			)
		);
		$this->link( 'term', $this->ids['garden'], $this->ids['garten'] );
		$this->link( 'term', $this->ids['preserves'], $this->ids['vorraete'] );

		$this->ids['home']       = $this->post_in(
			'en',
			array(
				'post_type'  => 'page',
				'post_name'  => 'home',
				'post_title' => 'Home',
			)
		);
		$this->ids['startseite'] = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_name'  => 'startseite',
				'post_title' => 'Startseite',
			)
		);
		$this->ids['blog']       = $this->post_in(
			'en',
			array(
				'post_type'  => 'page',
				'post_name'  => 'blog',
				'post_title' => 'Journal',
			)
		);
		$this->ids['blog_de']    = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_name'  => 'tagebuch',
				'post_title' => 'Tagebuch',
			)
		);
		$this->ids['about']      = $this->post_in(
			'en',
			array(
				'post_type'  => 'page',
				'post_name'  => 'about',
				'post_title' => 'About',
			)
		);
		$this->ids['ueber_uns']  = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_name'  => 'ueber-uns',
				'post_title' => 'Über uns',
			)
		);
		$this->ids['team']       = $this->post_in(
			'en',
			array(
				'post_type'   => 'page',
				'post_name'   => 'team',
				'post_title'  => 'Team',
				'post_parent' => $this->ids['about'],
			)
		);
		$this->ids['team_de']    = $this->post_in(
			'de',
			array(
				'post_type'   => 'page',
				'post_name'   => 'team',
				'post_title'  => 'Team',
				'post_parent' => $this->ids['ueber_uns'],
			)
		);
		$this->link( 'post', $this->ids['home'], $this->ids['startseite'] );
		$this->link( 'post', $this->ids['blog'], $this->ids['blog_de'] );
		$this->link( 'post', $this->ids['about'], $this->ids['ueber_uns'] );
		$this->link( 'post', $this->ids['team'], $this->ids['team_de'] );

		foreach ( array( 1, 2, 3 ) as $day ) {
			$this->ids[ 'post_en_' . $day ] = $this->post_in(
				'en',
				array(
					'post_title'    => 'Tomatoes ' . $day,
					'post_name'     => 'tomatoes-' . $day,
					'post_date'     => "2026-01-0{$day} 10:00:00",
					'post_category' => array( $this->ids['garden'] ),
				)
			);
			$this->ids[ 'post_de_' . $day ] = $this->post_in(
				'de',
				array(
					'post_title'    => 'Tomaten ' . $day,
					'post_name'     => 'tomaten-' . $day,
					'post_date'     => "2026-01-0{$day} 10:00:00",
					'post_category' => array( $this->ids['garten'] ),
				)
			);
			$this->link( 'post', $this->ids[ 'post_en_' . $day ], $this->ids[ 'post_de_' . $day ] );
		}

		$this->ids['french'] = $this->post_in(
			'fr',
			array(
				'post_title' => 'Tomates',
				'post_name'  => 'tomates',
				'post_date'  => '2026-01-01 11:00:00',
			)
		);
		$this->link( 'post', $this->ids['post_en_1'], $this->ids['french'] );
		$this->ids['pickles'] = $this->post_in(
			'en',
			array(
				'post_title'    => 'Pickles',
				'post_name'     => 'pickles',
				'post_date'     => '2026-01-05 10:00:00',
				'post_category' => array( $this->ids['preserves'] ),
			)
		);
		$this->ids['spade']   = $this->post_in(
			'en',
			array(
				'post_type'  => 'product',
				'post_title' => 'Spade',
				'post_name'  => 'spade',
			)
		);
		$this->ids['spaten']  = $this->post_in(
			'de',
			array(
				'post_type'  => 'product',
				'post_title' => 'Spaten',
				'post_name'  => 'spaten',
			)
		);
		$this->link( 'post', $this->ids['spade'], $this->ids['spaten'] );

		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->ids['home'] );
		update_option( 'page_for_posts', $this->ids['blog'] );
	}

	public function tear_down(): void {
		unregister_post_type( 'product' );

		parent::tear_down();
	}

	/**
	 * Give a fixture post a password, or take it away.
	 *
	 * @param string $key      Fixture.
	 * @param string $password Password, empty for none.
	 */
	protected function protect( string $key, string $password ): void {
		wp_update_post(
			array(
				'ID'            => $this->ids[ $key ],
				'post_password' => $password,
			)
		);
	}

	/**
	 * The search engine part of a page's head: robots, WordPress's
	 * canonical and SiteChorus's tags.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	protected function head( string $url ): string {
		$this->visit( $url );
		do_action( 'wp' );

		ob_start();
		HeadTags::content_language();
		wp_robots();
		rel_canonical();
		HeadTags::alternates();

		return (string) ob_get_clean();
	}

	/**
	 * The hreflang links of a head, language => address.
	 *
	 * @param string $head Head markup.
	 * @return array<string,string>
	 */
	protected static function hreflang( string $head ): array {
		preg_match_all( '#<link rel="alternate" hreflang="([^"]+)" href="([^"]+)"#', $head, $found, PREG_SET_ORDER );

		$links = array();

		foreach ( $found as $match ) {
			$links[ $match[1] ] = html_entity_decode( $match[2] );
		}

		return $links;
	}

	/**
	 * The canonical addresses of a head.
	 *
	 * @param string $head Head markup.
	 * @return list<string>
	 */
	protected static function canonicals( string $head ): array {
		preg_match_all( "#<link rel=[\"']canonical[\"'] href=[\"']([^\"']+)[\"']#", $head, $found );

		return array_map( 'html_entity_decode', $found[1] );
	}

	/**
	 * The answers for the page visited last.
	 *
	 * @return \SiteChorus\Seo\PageAlternates
	 */
	protected static function page(): \SiteChorus\Seo\PageAlternates {
		return Alternates::current();
	}
}
