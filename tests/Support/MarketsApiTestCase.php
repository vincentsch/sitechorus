<?php
/**
 * A site with market languages, seen through the API.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use SiteChorus\Content\ContentObjects;
use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsService;

/**
 * English at the root (the test suite's main language), German at /de/,
 * and German (Austria) at /at/, which falls back to German and shows pages
 * and posts as market pages. An administrator is logged in with an
 * application password.
 */
abstract class MarketsApiTestCase extends ApiTestCase {

	public function set_up(): void {
		parent::set_up();

		MarketPages::forget();
		$this->set_permalink_structure( '/%postname%/' );
		$this->login_with_application_password( $this->admin() );
		$this->add_edition( 'de', 'German', true, array( 'locale' => 'de_DE' ) );
		$this->add_market( 'de-at', 'German (Austria)', 'at', 'AT' );
		( new SettingsService() )->update( Actor::system(), array( 'market_page_post_types' => array( 'page', 'post' ) ) );
		MarketPages::forget();
	}

	public function tear_down(): void {
		MarketPages::forget();

		parent::tear_down();
	}

	/**
	 * Add a German market language that shows market pages.
	 *
	 * @param string $id      Language ID.
	 * @param string $name    Name.
	 * @param string $prefix  Address prefix.
	 * @param string $country Country code.
	 */
	protected function add_market( string $id, string $name, string $prefix, string $country ): void {
		$this->add_edition(
			$id,
			$name,
			true,
			array(
				'language'         => 'de-' . $country,
				'locale'           => 'de_' . $country,
				'address'          => array(
					'mode'   => 'prefix',
					'prefix' => $prefix,
				),
				'fallback_edition' => 'de',
				'market'           => array(
					'country'  => $country,
					'currency' => 'CH' === $country ? 'CHF' : 'EUR',
				),
				'content_policy'   => 'market_pages',
			)
		);
	}

	/**
	 * A published page in a language.
	 *
	 * @param string              $edition Language.
	 * @param string              $title   Title.
	 * @param array<string,mixed> $args    More fields.
	 * @return int
	 */
	protected function page_in( string $edition, string $title, array $args = array() ): int {
		$id = self::factory()->post->create(
			$args + array(
				'post_type'    => 'page',
				'post_title'   => $title,
				'post_name'    => sanitize_title( $title ),
				'post_status'  => 'publish',
				'post_excerpt' => '',
				'post_content' => '<!-- wp:paragraph --><p>' . $title . ' eins.</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>' . $title . ' zwei.</p><!-- /wp:paragraph -->',
			)
		);

		( new EditionAssignments() )->set( ( new ContentObjects() )->get( ObjectRef::post( $id ) ), ( new EditionRegistry() )->get( $edition ) );

		return $id;
	}

	/**
	 * Link posts as translations of each other.
	 *
	 * @param int ...$ids Post IDs.
	 */
	protected function link( int ...$ids ): void {
		( new TranslationGroups() )->link( Actor::system(), ObjectRef::POST, array_map( static fn ( int $id ): array => array( 'id' => $id ), $ids ) );
	}

	/**
	 * Make an adapted version over the API.
	 *
	 * @param int                  $source  Post ID.
	 * @param string               $edition Language.
	 * @param array<string,mixed>  $more    More of the body.
	 * @return array<string,mixed> The answer.
	 */
	protected function adapt( int $source, string $edition = 'de-at', array $more = array() ): array {
		$response = $this->api(
			'POST',
			"/content/post/{$source}/translations",
			array(),
			$more + array(
				'edition' => $edition,
				'role'    => 'adaptation',
			)
		);

		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $this->data( $response );
	}

	/**
	 * Where a post stands in a language, as `GET /content/post/{id}` lists it.
	 *
	 * @param int    $id      Post ID.
	 * @param string $edition Language.
	 * @return array<string,mixed>
	 */
	protected function member( int $id, string $edition ): array {
		return $this->data( $this->api( 'GET', "/content/post/{$id}" ) )['members'][ $edition ];
	}

	/**
	 * Change a post's text as its author would.
	 *
	 * @param int    $id   Post ID.
	 * @param string $from Text to replace.
	 * @param string $to   New text.
	 */
	protected function rewrite( int $id, string $from, string $to ): void {
		wp_update_post(
			wp_slash(
				array(
					'ID'           => $id,
					'post_content' => str_replace( $from, $to, (string) get_post( $id )->post_content ),
				)
			)
		);
	}

	/**
	 * The latest line of the activity log.
	 *
	 * @return array<string,mixed>
	 */
	protected function latest_activity(): array {
		return $this->data( $this->api( 'GET', '/activity', array( 'limit' => 1 ) ) )['items'][0];
	}
}
