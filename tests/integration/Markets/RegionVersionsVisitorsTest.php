<?php
/**
 * What visitors and search engines get of adapted versions, of posts kept
 * only in their own language, and of equivalents.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Markets;

use SiteChorus\Content\Equivalents;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostCopier;
use SiteChorus\Content\PostRoles;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\Alternates;
use SiteChorus\Seo\HeadTags;
use SiteChorus\Switcher\Options;
use SiteChorus\Switcher\Target;
use SiteChorus\Switcher\Targets;
use SiteChorus\Tests\Support\MarketsTestCase;

final class RegionVersionsVisitorsTest extends MarketsTestCase {

	/**
	 * The English guide, its German translation, the German imprint, and
	 * the German and the Austrian shop review.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	public function set_up(): void {
		parent::set_up();

		wp_sitemaps_get_server()->register_rewrites();
		$this->add_edition(
			'de-ch',
			'German (Switzerland)',
			true,
			array(
				'language'         => 'de-CH',
				'locale'           => 'de_CH',
				'address'          => array(
					'mode'   => 'prefix',
					'prefix' => 'ch',
				),
				'fallback_edition' => 'de',
				'market'           => array(
					'country'  => 'CH',
					'currency' => 'CHF',
				),
				'content_policy'   => 'market_pages',
			)
		);
		$this->use_permalinks( '/%postname%/' );
		$this->choose_types( array( 'page', 'post' ) );

		$this->ids['guide']     = $this->page( 'en', 'Guide', 'guide' );
		$this->ids['leitfaden'] = $this->page( 'de', 'Leitfaden', 'leitfaden' );
		$this->link( 'post', $this->ids['guide'], $this->ids['leitfaden'] );
		$this->ids['impressum'] = $this->page( 'de', 'Impressum', 'impressum' );
		$this->ids['shop_a']    = $this->page( 'de', 'Händler A im Test', 'haendler-a', 'post' );
		$this->ids['shop_b']    = $this->page( 'de-at', 'Händler B im Test', 'haendler-b', 'post' );
		MarketPages::forget();
	}

	public function tear_down(): void {
		remove_all_filters( 'sitechorus_switcher_target' );

		parent::tear_down();
	}

	/**
	 * A published post.
	 *
	 * @param string $edition Language.
	 * @param string $title   Title.
	 * @param string $slug    Slug.
	 * @param string $type    Post type.
	 * @return int
	 */
	private function page( string $edition, string $title, string $slug, string $type = 'page' ): int {
		return $this->post_in(
			$edition,
			array(
				'post_type'    => $type,
				'post_name'    => $slug,
				'post_title'   => $title,
				'post_content' => $title,
			)
		);
	}

	/**
	 * Adapt the German guide for German (Austria).
	 *
	 * @param string $status Status of the version.
	 * @return int The adapted version.
	 */
	private function adapt( string $status = 'draft' ): int {
		$copy = ( new PostCopier() )->copy( Actor::system(), $this->ids['leitfaden'], 'de-at', $status, role: GroupMeta::ROLE_ADAPTATION );
		MarketPages::forget();

		return (int) $copy['post_id'];
	}

	/**
	 * The hreflang links a page prints, language => address.
	 *
	 * @param string $url Address.
	 * @return array<string,string>
	 */
	private function hreflang( string $url ): array {
		$this->visit( $url );
		do_action( 'wp' );

		ob_start();
		HeadTags::alternates();
		preg_match_all( '#<link rel="alternate" hreflang="([^"]+)" href="([^"]+)"#', (string) ob_get_clean(), $found, PREG_SET_ORDER );

		return array_column( array_map( static fn ( array $link ): array => array( $link[1], html_entity_decode( $link[2] ) ), $found ), 1, 0 );
	}

	/**
	 * The pages a language's sitemap lists.
	 *
	 * @param string $prefix Address prefix of the language.
	 * @param string $type   Post type.
	 * @return list<string>
	 */
	private function sitemap( string $prefix, string $type = 'page' ): array {
		$this->visit( "http://example.org/{$prefix}/wp-sitemap-posts-{$type}-1.xml" );

		$locations = array_map( static fn ( array $entry ): string => (string) $entry['loc'], wp_sitemaps_get_server()->registry->get_provider( 'posts' )->get_url_list( 1, $type ) );
		sort( $locations );

		return array_values( $locations );
	}

	/**
	 * Where the switcher leads for each language on a page, as kind and address.
	 *
	 * @param string $url Address.
	 * @return array<string,array{0:string,1:string|null}>
	 */
	private function switcher( string $url ): array {
		$this->visit( $url );
		Targets::forget();

		$targets = array();

		foreach ( Targets::current( new Options() ) as $target ) {
			$targets[ $target->edition->id ] = array( $target->kind, $target->url );
		}

		return $targets;
	}

	public function test_a_draft_keeps_the_market_page_and_once_published_the_adapted_version_is_served_at_the_same_address(): void {
		$adapted = $this->adapt();
		$this->assertNull( $this->request( 'http://example.org/at/leitfaden/' ) );
		$this->assertSame( $this->ids['leitfaden'], get_queried_object_id(), 'Visitors still get the German page.' );
		$this->assertSame( 'de-at', sitechorus_edition() );

		wp_publish_post( $adapted );
		MarketPages::forget();
		$this->assertSame( 'leitfaden', get_post_field( 'post_name', $adapted ) );
		$this->assertNull( $this->request( 'http://example.org/at/leitfaden/' ) );
		$this->assertSame( $adapted, get_queried_object_id() );
		$this->assertSame( 'http://example.org/at/leitfaden/', get_permalink( $adapted ) );

		// German and Switzerland are as before.
		$this->assertNull( $this->request( 'http://example.org/de/leitfaden/' ) );
		$this->assertSame( $this->ids['leitfaden'], get_queried_object_id() );
		$this->assertNull( $this->request( 'http://example.org/ch/leitfaden/' ) );
		$this->assertSame( $this->ids['leitfaden'], get_queried_object_id(), 'Switzerland shows the German original, not the Austrian version.' );
		$this->assertSame( 'de-ch', sitechorus_edition() );
	}

	public function test_search_engines_get_one_reciprocal_set_and_the_sitemap_lists_the_address_once(): void {
		$expected = array(
			'en'        => 'http://example.org/guide/',
			'de'        => 'http://example.org/de/leitfaden/',
			'de-AT'     => 'http://example.org/at/leitfaden/',
			'de-CH'     => 'http://example.org/ch/leitfaden/',
			'x-default' => 'http://example.org/guide/',
		);

		foreach ( array( 'market page', 'draft', 'published' ) as $state ) {
			if ( 'draft' === $state ) {
				$adapted = $this->adapt();
			} elseif ( 'published' === $state ) {
				wp_publish_post( $adapted ?? 0 );
				MarketPages::forget();
			}

			foreach ( $expected as $url ) {
				$this->assertSame( $expected, $this->hreflang( $url ), "{$state}: {$url}" );
			}

			$this->assertCount( 1, array_keys( $this->sitemap( 'at' ), 'http://example.org/at/leitfaden/', true ), $state );
			$this->assertContains( 'http://example.org/ch/leitfaden/', $this->sitemap( 'ch' ), $state );
			$this->assertContains( 'http://example.org/de/leitfaden/', $this->sitemap( 'de' ), $state );
		}
	}

	public function test_a_page_kept_only_in_its_language_is_no_market_page_and_has_no_other_version(): void {
		$this->assertSame( array( 'de', 'de-AT', 'de-CH' ), array_keys( $this->hreflang( 'http://example.org/de/impressum/' ) ) );

		( new PostRoles() )->set( Actor::system(), ObjectRef::post( $this->ids['impressum'] ), GroupMeta::ROLE_MARKET_ONLY, false );
		MarketPages::forget();

		$this->assertSame( array(), $this->hreflang( 'http://example.org/de/impressum/' ) );
		$this->assertSame( 'no_counterparts', Alternates::current()->exclusion() );
		$this->assertSame( 'http://example.org/de/impressum/', $this->request( 'http://example.org/at/impressum/' )['location'] ?? null, 'Its former market address leads to its own.' );
		$this->assertNotContains( 'http://example.org/at/impressum/', $this->sitemap( 'at' ) );
		$this->assertNotContains( 'http://example.org/ch/impressum/', $this->sitemap( 'ch' ) );
		$this->assertContains( 'http://example.org/de/impressum/', $this->sitemap( 'de' ) );

		// Other languages list none of it.
		$this->visit( 'http://example.org/at/' );
		$this->assertSame( 'http://example.org/de/impressum/', get_permalink( $this->ids['impressum'] ) );

		( new PostRoles() )->set( Actor::system(), ObjectRef::post( $this->ids['impressum'] ), null, false );
		MarketPages::forget();
		$this->assertNull( $this->request( 'http://example.org/at/impressum/' ), 'Once it ends, German (Austria) shows it again.' );
		$this->assertSame( $this->ids['impressum'], get_queried_object_id() );
	}

	public function test_the_switcher_leads_both_ways_between_equivalents_and_search_engines_are_told_nothing(): void {
		foreach ( array( 'shop_a', 'shop_b' ) as $shop ) {
			( new PostRoles() )->set( Actor::system(), ObjectRef::post( $this->ids[ $shop ] ), GroupMeta::ROLE_MARKET_ONLY, false );
		}

		MarketPages::forget();
		$german   = 'http://example.org/de/haendler-a/';
		$austrian = 'http://example.org/at/haendler-b/';

		// Without one, the switcher asks the site's code first, then uses its option for pages without a version.
		$this->assertSame( array( Target::HOME, 'http://example.org/at/' ), $this->switcher( $german )['de-at'] );
		add_filter( 'sitechorus_switcher_target', static fn ( $url, $page, string $edition ) => 'de-at' === $edition ? 'http://example.org/at/leitfaden/' : $url, 10, 3 );
		$this->assertSame( 'http://example.org/at/leitfaden/', $this->switcher( $german )['de-at'][1] );

		( new Equivalents() )->set( Actor::system(), ObjectRef::post( $this->ids['shop_a'] ), array( 'de-at' => $this->ids['shop_b'] ) );
		$this->assertSame( array( Target::EQUIVALENT, $austrian ), $this->switcher( $german )['de-at'], 'A chosen page comes before the site\'s code.' );
		remove_all_filters( 'sitechorus_switcher_target' );
		$this->assertSame( array( Target::EQUIVALENT, $german ), $this->switcher( $austrian )['de'] );
		$this->assertSame( Target::HOME, $this->switcher( $austrian )['en'][0] );

		foreach ( array( $german, $austrian ) as $url ) {
			$this->assertSame( array(), $this->hreflang( $url ) );
		}

		$this->assertSame( array( $austrian ), $this->sitemap( 'at', 'post' ) );

		// An equivalent in the trash, or a draft, leads nowhere.
		wp_trash_post( $this->ids['shop_b'] );
		$this->assertSame( Target::HOME, $this->switcher( $german )['de-at'][0] );
	}

	public function test_each_version_has_its_own_equivalent(): void {
		$this->add_edition( 'fr', 'French', true, array( 'locale' => 'fr_FR' ) );
		$first  = $this->page( 'fr', 'Le guide', 'le-guide' );
		$second = $this->page( 'fr', 'Le manuel', 'le-manuel' );
		MarketPages::forget();
		$english = 'http://example.org/guide/';
		$german  = 'http://example.org/de/leitfaden/';

		// The German version does not take over what the English one has.
		( new Equivalents() )->set( Actor::system(), ObjectRef::post( $this->ids['guide'] ), array( 'fr' => $first ) );
		$this->assertSame( array( Target::EQUIVALENT, 'http://example.org/fr/le-guide/' ), $this->switcher( $english )['fr'] );
		$this->assertSame( Target::HOME, $this->switcher( $german )['fr'][0] );

		// It can have another one, and each leads back to its own version.
		( new Equivalents() )->set( Actor::system(), ObjectRef::post( $this->ids['leitfaden'] ), array( 'fr' => $second ) );
		$this->assertSame( array( Target::EQUIVALENT, 'http://example.org/fr/le-manuel/' ), $this->switcher( $german )['fr'] );
		$this->assertSame( array( Target::EQUIVALENT, 'http://example.org/fr/le-guide/' ), $this->switcher( $english )['fr'] );
		$this->assertSame( array( Target::EQUIVALENT, $german ), $this->switcher( 'http://example.org/fr/le-manuel/' )['de'] );
		$this->assertSame( array( Target::EQUIVALENT, $english ), $this->switcher( 'http://example.org/fr/le-guide/' )['en'] );

		// Removing one leaves the other.
		( new Equivalents() )->set( Actor::system(), ObjectRef::post( $this->ids['guide'] ), array( 'fr' => null ) );
		$this->assertSame( Target::HOME, $this->switcher( $english )['fr'][0] );
		$this->assertSame( array( Target::EQUIVALENT, 'http://example.org/fr/le-manuel/' ), $this->switcher( $german )['fr'] );
	}

	public function test_an_equivalent_in_a_hidden_language_leads_no_visitor_there(): void {
		$this->add_edition( 'fr', 'French', false, array( 'locale' => 'fr_FR' ) );
		$hidden = $this->page( 'fr', 'Le guide', 'le-guide' );
		MarketPages::forget();
		( new Equivalents() )->set( Actor::system(), ObjectRef::post( $this->ids['guide'] ), array( 'fr' => $hidden ) );

		$this->assertArrayNotHasKey( 'fr', $this->switcher( 'http://example.org/guide/' ) );
	}

	public function test_a_market_page_comes_before_an_equivalent(): void {
		( new Equivalents() )->set( Actor::system(), ObjectRef::post( $this->ids['shop_a'] ), array( 'de-at' => $this->ids['shop_b'] ) );

		$this->assertSame( array( Target::VERSION, 'http://example.org/at/haendler-a/' ), $this->switcher( 'http://example.org/de/haendler-a/' )['de-at'] );
	}
}
