<?php
/**
 * The market functions for themes, the hooks they ask along the fallback
 * chain, and switching languages in code.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Markets;

use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Tests\Support\MarketsTestCase;
use WP_REST_Request;

final class MarketFunctionsTest extends MarketsTestCase {

	public function set_up(): void {
		parent::set_up();

		$this->use_permalinks( '/%postname%/' );
		$this->change_edition(
			'de',
			array(
				'market' => array(
					'country'  => 'DE',
					'currency' => 'EUR',
					'data'     => array(
						'partner_tag' => 'de-21',
						'hotline'     => '+49 30 1234',
					),
				),
			)
		);
	}

	public function test_the_details_of_the_request_language_fill_their_gaps_along_the_chain(): void {
		$this->visit( 'http://example.org/at/' );

		$this->assertSame( 'de-at', sitechorus_edition() );
		$this->assertSame( '+49 30 1234', sitechorus_market_value( 'hotline' ), 'German (Austria) has no hotline, so German\'s answers.' );
		$this->assertSame( 'at-21', sitechorus_market_value( 'partner_tag' ) );
		$this->assertSame( 'none', sitechorus_market_value( 'regulator', 'none' ) );
		$this->assertSame(
			array(
				'edition'  => 'de-at',
				'country'  => 'AT',
				'currency' => 'EUR',
				'units'    => 'metric',
				'data'     => array(
					'partner_tag' => 'at-21',
					'hotline'     => '+49 30 1234',
				),
			),
			sitechorus_market()
		);
		$this->assertSame( 'DE', sitechorus_market( 'de' )['country'] ?? null, 'Another language, named.' );
		$this->assertSame( 'de-21', sitechorus_market_value( 'partner_tag', null, 'de' ) );
		$this->assertNull( sitechorus_market( 'xx' ), 'An unknown language.' );

		$this->visit( 'http://example.org/' );

		$this->assertSame( 'en', sitechorus_edition() );
		$this->assertNull( sitechorus_market(), 'English has no market details, and its chain is English alone.' );
		$this->assertSame( 'none', sitechorus_market_value( 'country', 'none' ) );
	}

	public function test_each_hook_is_asked_along_the_chain_nearest_first(): void {
		$asked = array();
		add_filter(
			'sitechorus_market_entity',
			static function ( $entity, string $key, string $edition ) use ( &$asked ) {
				$asked[] = $edition;

				return null === $entity && 'shops' === $key && 'de' === $edition ? array( 'Bohnenkontor' ) : $entity;
			},
			10,
			3
		);

		$this->visit( 'http://example.org/at/' );

		$this->assertSame( array( 'Bohnenkontor' ), sitechorus_market_entity( 'shops' ), 'German (Austria) names no shops, so German\'s answer.' );
		$this->assertSame( array( 'de-at', 'de' ), $asked );
		$asked = array();
		$this->assertNull( sitechorus_market_entity( 'regulator' ) );
		$this->assertSame( array( 'de-at', 'de', 'en' ), $asked, 'Every language of the chain, the main language last.' );

		$url = 'https://shop.example/grinders';
		add_filter(
			'sitechorus_market_link',
			static fn ( string $link, string $placement, string $edition ): string => 'offers' === $placement && 'de' === $edition ? add_query_arg( 'partner', 'de-21', $link ) : $link,
			10,
			3
		);
		$this->assertSame( $url . '?partner=de-21', sitechorus_market_link( $url, 'offers' ) );
		$this->assertSame( $url, sitechorus_market_link( $url, 'footer' ), 'No language changes it there.' );
		add_filter(
			'sitechorus_market_link',
			static fn ( string $link, string $placement, string $edition ): string => 'de-at' === $edition ? add_query_arg( 'partner', 'at-21', $link ) : $link,
			20,
			3
		);
		$this->assertSame( $url . '?partner=at-21', sitechorus_market_link( $url, 'offers' ), 'The nearer language wins.' );

		$draft  = $this->post_in(
			'de-at',
			array(
				'post_type'   => 'page',
				'post_title'  => 'Impressum (Entwurf)',
				'post_status' => 'draft',
			)
		);
		$german = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_title' => 'Impressum',
			)
		);
		add_filter(
			'sitechorus_legal_page',
			static function ( $page, string $role, string $edition ) use ( $draft, $german ) {
				$imprints = array(
					'de-at' => $draft,
					'de'    => $german,
				);

				return null === $page && 'imprint' === $role ? ( $imprints[ $edition ] ?? null ) : $page;
			},
			10,
			3
		);
		$this->assertSame( $german, sitechorus_legal_page( 'imprint' ), 'Only a published page counts, so German\'s answers.' );
		$this->assertNull( sitechorus_legal_page( 'privacy' ) );
	}

	public function test_a_hidden_language_of_the_chain_answers_only_for_people_who_may_see_it(): void {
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
				'fallback_edition' => 'de-at',
			)
		);
		$this->change_edition( 'de-at', array( 'state' => 'hidden' ) );

		$this->visit( 'http://example.org/ch/' );

		$this->assertSame( 'de-ch', sitechorus_edition() );
		$this->assertSame( 'DE', sitechorus_market_value( 'country' ), 'Visitors skip the hidden German (Austria).' );
		$this->assertFalse( sitechorus_switch_edition( 'de-at' ), 'Nor can code switch to it for them.' );
		$this->as_role(
			'administrator',
			function (): void {
				$this->assertSame( 'AT', sitechorus_market_value( 'country' ), 'Someone who may see it gets its details.' );
			}
		);
	}

	public function test_a_cron_job_can_render_for_a_hidden_market(): void {
		$page = $this->german_page();
		$this->change_edition( 'de-at', array( 'state' => 'hidden' ) );
		add_filter( 'wp_doing_cron', '__return_true' );
		CurrentRequest::detect( '', '/' );

		$this->assertTrue( sitechorus_switch_edition( 'de-at' ) );
		$this->assertSame( 'de-at', sitechorus_edition() );
		$this->assertSame( 'AT', sitechorus_market_value( 'country' ) );
		$this->assertSame( 'http://example.org/at/ratgeber/', get_permalink( $page ) );
		$this->assertTrue( sitechorus_restore_edition() );
		$this->assertSame( 'en', sitechorus_edition() );
		$this->assertSame( 'http://example.org/de/ratgeber/', get_permalink( $page ) );
	}

	public function test_in_the_admin_only_people_who_may_see_a_hidden_language_can_switch_to_it(): void {
		$this->change_edition( 'de-at', array( 'state' => 'hidden' ) );
		set_current_screen( 'dashboard' );
		CurrentRequest::detect( WP_TESTS_DOMAIN, '/wp-admin/' );

		$roles = array(
			'subscriber'    => false,
			'administrator' => true,
		);

		foreach ( $roles as $role => $may ) {
			$this->as_role(
				$role,
				function () use ( $role, $may ): void {
					$this->assertSame( $may, sitechorus_switch_edition( 'de-at' ), $role );
					$this->assertSame( $may ? 'de-at' : 'en', sitechorus_edition(), $role );
					$this->assertSame( $may, sitechorus_restore_edition(), $role );
					$this->assertSame( 'en', sitechorus_edition(), $role );
				}
			);
		}
	}

	public function test_a_rest_handler_can_render_for_a_market_its_visitor_may_see(): void {
		$page = $this->german_page();
		add_action(
			'rest_api_init',
			static function () use ( $page ): void {
				register_rest_route(
					'potting-shed/v1',
					'/offers',
					array(
						'methods'             => 'GET',
						'permission_callback' => '__return_true',
						'callback'            => static function () use ( $page ): array {
							$switched = sitechorus_switch_edition( 'de-at' );
							$answer   = array(
								'switched' => $switched,
								'edition'  => sitechorus_edition(),
								'country'  => sitechorus_market_value( 'country' ),
								'address'  => get_permalink( $page ),
							);

							if ( $switched ) {
								sitechorus_restore_edition();
							}

							return $answer + array( 'afterwards' => sitechorus_edition() );
						},
					)
				);
			}
		);
		$GLOBALS['wp_rest_server'] = null;
		$ask                       = static function () {
			CurrentRequest::detect( WP_TESTS_DOMAIN, '/wp-json/potting-shed/v1/offers' );

			return rest_do_request( new WP_REST_Request( 'GET', '/potting-shed/v1/offers' ) )->get_data();
		};

		$this->assertSame(
			array(
				'switched'   => true,
				'edition'    => 'de-at',
				'country'    => 'AT',
				'address'    => 'http://example.org/at/ratgeber/',
				'afterwards' => 'en',
			),
			$ask()
		);

		$this->change_edition( 'de-at', array( 'state' => 'hidden' ) );
		$this->assertSame(
			array(
				'switched'   => false,
				'edition'    => 'en',
				'country'    => null,
				'address'    => 'http://example.org/de/ratgeber/',
				'afterwards' => 'en',
			),
			$ask(),
			'A visitor gets nothing of a hidden market.'
		);
		$GLOBALS['wp_rest_server'] = null;
	}

	/**
	 * A published German page: a market page in German (Austria).
	 *
	 * @return int
	 */
	private function german_page(): int {
		return $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_title' => 'Ratgeber',
				'post_name'  => 'ratgeber',
			)
		);
	}

	public function test_switches_change_the_locale_and_each_restore_undoes_its_own(): void {
		$this->visit( 'http://example.org/' );
		$this->assertSame( 'en_US', get_locale() );

		$this->assertTrue( sitechorus_switch_edition( 'de-at' ) );
		$this->assertSame( 'de_AT', get_locale() );
		$this->assertSame( 'AT', sitechorus_market_value( 'country' ) );

		$this->assertTrue( sitechorus_switch_edition( 'de' ) );
		$this->assertSame( 'de_DE', get_locale() );
		$this->assertSame( 'DE', sitechorus_market_value( 'country' ) );

		$this->assertTrue( sitechorus_restore_edition() );
		$this->assertSame( 'de-at', sitechorus_edition() );
		$this->assertSame( 'de_AT', get_locale() );

		$this->assertTrue( sitechorus_restore_edition() );
		$this->assertSame( 'en', sitechorus_edition() );
		$this->assertSame( 'en_US', get_locale() );
		$this->assertFalse( sitechorus_restore_edition(), 'Nothing is left to undo.' );
	}
}
