<?php
/**
 * The SEO check reads what each SEO plugin stores.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Seo\Plugins;

use SiteChorus\Content\LinkIndex;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Runtime\ScheduledTasks;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\Integrations\SeoPlugins;
use SiteChorus\Seo\SeoCheck;
use SiteChorus\Tests\Support\RequestsTestCase;
use WP_REST_Request;
use WPSEO_Meta;
use WPSEO_Taxonomy_Meta;

/**
 * An English site with German, live: a page and a category for each thing
 * an SEO plugin can get in the way of, stored the way the pinned plugin
 * stores it, through its own functions.
 */
final class PluginSeoCheckTest extends RequestsTestCase {

	/**
	 * What is stored, with the code of its finding.
	 */
	private const STORED = array(
		'redirect'    => 'alternate_redirects',
		'canonical'   => 'canonical_conflict',
		'noindex'     => 'version_noindex',
		'description' => 'seo_text_untranslated',
	);

	/**
	 * The German version of a page or a category, and its original.
	 *
	 * @var array<string,array<string,array{ObjectRef,ObjectRef}>>
	 */
	private array $pairs = array();

	public function set_up(): void {
		parent::set_up();
		$this->add_german();

		foreach ( array_keys( self::STORED ) as $what ) {
			$ids   = array();
			$terms = array();

			foreach ( array( 'en', 'de' ) as $edition ) {
				$name              = $what . ' ' . $edition;
				$ids[ $edition ]   = $this->post_in(
					$edition,
					array(
						'post_type'  => 'page',
						'post_title' => 'Page ' . $name,
					)
				);
				$terms[ $edition ] = $this->term_in( $edition, 'category', array( 'name' => 'Category ' . $name ) );
				// An archive without posts is not for search engines anyway.
				$this->post_in( $edition, array( 'post_category' => array( $terms[ $edition ] ) ) );
			}

			$this->link( 'post', $ids['en'], $ids['de'] );
			$this->link( 'term', $terms['en'], $terms['de'] );
			$this->pairs[ $what ] = array(
				'post' => array( ObjectRef::post( $ids['de'] ), ObjectRef::post( $ids['en'] ) ),
				'term' => array( ObjectRef::term( $terms['de'] ), ObjectRef::term( $terms['en'] ) ),
			);
		}
	}

	/**
	 * Store one thing with each German page and category, check, and compare
	 * the pages and categories of every finding.
	 *
	 * @param string                                $name      What the findings call the plugin.
	 * @param callable(ObjectRef,string,mixed):void $store     Stores `redirect`, `canonical` or `noindex` with an object, as the plugin does.
	 * @param list<string>                          $redirects The kinds of objects the plugin keeps a redirect with.
	 */
	private function assert_found( string $name, callable $store, array $redirects ): void {
		$plugin = SeoPlugins::active();
		$this->assertNotNull( $plugin );
		$expected = array();

		foreach ( self::STORED as $what => $code ) {
			foreach ( $this->pairs[ $what ] as $kind => list( $german, $english ) ) {
				if ( 'redirect' === $what && ! in_array( $kind, $redirects, true ) ) {
					continue;
				}

				if ( 'description' === $what ) {
					foreach ( array( $german, $english ) as $object ) {
						$values = array( 'description' => 'What we grow, and why.' );
						$object->is_post() ? $plugin->write_post( $object->id, $values ) : $plugin->write_term( get_term( $object->id ), $values );
					}
				} else {
					$store(
						$german,
						$what,
						array(
							'redirect'  => 'https://elsewhere.example/neu/',
							'canonical' => $english->is_post() ? get_permalink( $english->id ) : get_term_link( $english->id ),
							'noindex'   => true,
						)[ $what ]
					);
				}

				$expected[ $code ][] = $german->to_array();
			}
		}

		( new LinkIndex() )->run_to_end();
		$check = new SeoCheck( null, new ScheduledTasks( true ) );
		$this->assertSame( SeoCheck::DONE, $check->run( Actor::command_line() ) );
		$found = array();

		foreach ( $check->read( Actor::command_line() )['findings'] as $finding ) {
			if ( 'seo_plugin' !== $finding['source'] ) {
				continue;
			}

			$this->assertSame( 'de', $finding['edition'] );
			$this->assertStringContainsString( $name, $finding['message'] );
			$this->assertSame( count( $finding['items'] ), $finding['count'] );
			$found[ $finding['code'] ] = array_map( static fn ( array $item ): array => array_intersect_key( $item, array_flip( array( 'kind', 'id' ) ) ), $finding['items'] );
		}

		ksort( $expected );
		ksort( $found );
		$this->assertSame( $expected, $found );
	}

	/**
	 * @group tsf
	 */
	public function test_what_the_seo_framework_stores_is_found(): void {
		$this->assert_found(
			'The SEO Framework',
			static function ( ObjectRef $ref, string $what, mixed $value ): void {
				if ( $ref->is_post() ) {
					$key = array(
						'redirect'  => 'redirect',
						'canonical' => '_genesis_canonical_uri',
						'noindex'   => '_genesis_noindex',
					)[ $what ];
					tsf()->data()->plugin()->post()->update_single_meta_item( $key, true === $value ? 1 : $value, $ref->id );
				} else {
					tsf()->data()->plugin()->term()->update_single_meta_item( $what, true === $value ? 1 : $value, $ref->id );
				}
			},
			array( 'post', 'term' )
		);
	}

	/**
	 * @group yoast
	 */
	public function test_what_yoast_seo_stores_is_found(): void {
		$this->assert_found(
			'Yoast SEO',
			static function ( ObjectRef $ref, string $what, mixed $value ): void {
				if ( $ref->is_post() ) {
					WPSEO_Meta::set_value( 'noindex' === $what ? 'meta-robots-noindex' : $what, true === $value ? '1' : $value, $ref->id );
				} else {
					WPSEO_Taxonomy_Meta::set_value( $ref->id, 'category', $what, true === $value ? 'noindex' : $value );
				}
			},
			array( 'post' )
		);
	}

	/**
	 * @group rank-math
	 */
	public function test_what_rank_math_stores_is_found(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assert_found(
			'Rank Math SEO',
			function ( ObjectRef $ref, string $what, mixed $value ): void {
				$request = new WP_REST_Request( 'POST', '/rankmath/v1/updateMeta' );
				$request->set_body_params(
					array(
						'objectID'   => $ref->id,
						'objectType' => $ref->kind,
						'meta'       => 'noindex' === $what ? array( 'rank_math_robots' => array( 'noindex' ) ) : array( 'rank_math_canonical_url' => $value ),
					)
				);
				$this->assertSame( 200, rest_do_request( $request )->get_status() );
			},
			array()
		);
	}
}
