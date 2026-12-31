<?php
/**
 * A market's own version in the trash: a translation there is no version,
 * so the page is a market page again wherever it is counted; an adapted
 * version there keeps the language, while visitors see the market page as
 * for every market without a published version of its own.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Markets;

use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostCopier;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Security\Actor;
use SiteChorus\Sync\Sync;
use SiteChorus\Tests\Support\MarketsApiTestCase;

final class TrashedMarketVersionsTest extends MarketsApiTestCase {

	/**
	 * The pages the content list finds with a status in German (Austria).
	 *
	 * @param string $status Status.
	 * @return list<int>
	 */
	private function listed( string $status ): array {
		$response = $this->api(
			'GET',
			'/content',
			array(
				'edition' => 'de-at',
				'status'  => $status,
				'kind'    => 'post',
			)
		);

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return array_map( 'intval', array_column( $this->data( $response )['items'], 'id' ) );
	}

	/**
	 * The status of a page in German (Austria), as `GET /content/post/{id}` says it.
	 *
	 * @param int $page Page.
	 * @return string
	 */
	private function status_of( int $page ): string {
		MarketPages::forget();

		return (string) $this->data( $this->api( 'GET', "/content/post/{$page}" ) )['translations']['de-at']['status'];
	}

	/**
	 * The post visitors of German (Austria) see for a page, 0 for none.
	 *
	 * @param int $page Page.
	 * @return int
	 */
	private function shown_for( int $page ): int {
		MarketPages::forget();

		return (int) ( ( new MarketPages() )->shown( get_post( $page ), ( new EditionRegistry() )->get( 'de-at' ), true )?->ID ?? 0 );
	}

	/**
	 * How `GET /coverage` counts the posts in German (Austria): missing,
	 * drafts and market pages.
	 *
	 * @return array{missing:int,draft:int,market_pages:int}
	 */
	private function coverage(): array {
		foreach ( $this->data( $this->api( 'GET', '/coverage' ) )['items'] as $row ) {
			if ( 'de-at' === $row['edition'] && 'post' === $row['kind'] ) {
				return array(
					'missing'      => (int) $row['missing'],
					'draft'        => (int) $row['draft'],
					'market_pages' => (int) $row['market_pages'],
				);
			}
		}

		$this->fail( 'Coverage has no row for posts in German (Austria).' );
	}

	/**
	 * What "show in German (Austria)" answers for a page, as a dry run.
	 *
	 * @param int $page Page.
	 * @return array<string,mixed>
	 */
	private function market_page_answer( int $page ): array {
		MarketPages::forget();

		$response = $this->api(
			'POST',
			"/content/post/{$page}/market-page",
			array(),
			array(
				'edition' => 'de-at',
				'shown'   => true,
				'dry_run' => true,
			)
		);

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $this->data( $response );
	}

	public function test_a_translation_in_the_trash_makes_the_page_a_market_page_again_in_the_list_and_on_the_page(): void {
		$german = $this->page_in( 'de', 'Kaffeemühlen-Ratgeber', array( 'post_name' => 'kaffeemuehlen-ratgeber' ) );
		$copy   = $this->api( 'POST', "/content/post/{$german}/translations", array(), array( 'edition' => 'de-at' ) );
		$this->assertSame( 201, $copy->get_status(), (string) wp_json_encode( $copy->get_data() ) );

		wp_trash_post( (int) $this->data( $copy )['post_id'] );

		$this->assertSame( 'market_page', $this->status_of( $german ) );
		$this->assertContains( $german, $this->listed( 'market_page' ), 'The list filter agrees with the page.' );
		$this->assertNotContains( $german, $this->listed( 'missing' ) );
		$this->assertSame( $german, $this->shown_for( $german ), 'Visitors see the German page at the market address.' );
		$this->assertSame(
			array(
				'missing'      => 0,
				'draft'        => 0,
				'market_pages' => 1,
			),
			$this->coverage(),
			'Coverage leaves the translation in the trash out.'
		);

		// The market-page route, the command and the screens say the same.
		$answer = $this->market_page_answer( $german );
		$this->assertSame( 'market_page', $answer['status'] );
		$this->assertNotNull( $answer['url'] );
		$this->assertNotContains( 'Its own version in German (Austria) is not published yet. Once it is, it is shown there instead.', $answer['summary'] );
	}

	public function test_adapting_a_page_says_that_its_translation_in_the_trash_is_unlinked(): void {
		$german = $this->page_in( 'de', 'Kaffeemühlen-Ratgeber', array( 'post_name' => 'kaffeemuehlen-ratgeber' ) );
		$old    = (int) $this->data( $this->api( 'POST', "/content/post/{$german}/translations", array(), array( 'edition' => 'de-at' ) ) )['post_id'];
		$group  = GroupMeta::read( ObjectRef::post( $old ) )['group'];
		wp_trash_post( $old );

		$dry = $this->data(
			$this->api(
				'POST',
				"/content/post/{$german}/translations",
				array( 'dry_run' => 'true' ),
				array(
					'edition' => 'de-at',
					'role'    => 'adaptation',
				)
			)
		);
		$this->assertSame( $old, $dry['unlinked_id'] );
		$this->assertSame(
			array(
				'Make a draft adapted version of "Kaffeemühlen-Ratgeber" for German (Austria).',
				'Changes of the German page will show on What changed, but nothing updates it automatically.',
				'Unlink the German (Austria) version in the trash from "Kaffeemühlen-Ratgeber". It stays in the trash.',
			),
			$dry['summary']
		);
		$this->assertSame( $group, GroupMeta::read( ObjectRef::post( $old ) )['group'], 'A dry run unlinks nothing.' );

		// The command and the Adapt screen read the same report.
		$this->assertSame( $dry['summary'], ( new PostCopier() )->copy( Actor::system(), $german, 'de-at', 'draft', true, role: GroupMeta::ROLE_ADAPTATION )['summary'] );

		$done = $this->adapt( $german );
		$this->assertSame( $old, $done['unlinked_id'] );
		$this->assertContains( 'Unlinked the German (Austria) version in the trash from "Kaffeemühlen-Ratgeber". It stays in the trash.', $done['summary'] );
		$this->assertNull( GroupMeta::read( ObjectRef::post( $old ) )['group'] );
		$this->assertSame( $done['post_id'], ( new Sync() )->member_for( $german, 'de-at' )?->ref->id );
	}

	public function test_adapting_a_page_without_a_version_in_the_trash_says_nothing_about_one(): void {
		$german = $this->page_in( 'de', 'Kaffeemühlen-Ratgeber', array( 'post_name' => 'kaffeemuehlen-ratgeber' ) );
		$done   = $this->adapt( $german );

		$this->assertNull( $done['unlinked_id'] );
		$this->assertCount( 2, $done['summary'] );
	}

	public function test_an_adapted_version_in_the_trash_keeps_the_language_and_visitors_see_the_market_page(): void {
		$german  = $this->page_in( 'de', 'Kaffeemühlen-Ratgeber', array( 'post_name' => 'kaffeemuehlen-ratgeber' ) );
		$adapted = (int) $this->adapt( $german )['post_id'];
		$draft   = $this->status_of( $german );

		$this->assertSame( $german, $this->shown_for( $german ), 'A draft of its own does not replace the market page.' );

		wp_trash_post( $adapted );

		// What visitors see follows the rule of a market without a published version of its own.
		$this->assertSame( $german, $this->shown_for( $german ) );

		// What is counted and listed: the language has its own version, as before it went to the trash.
		$this->assertSame( $draft, $this->status_of( $german ) );
		$this->assertNotContains( $draft, array( 'missing', 'market_page' ) );
		$this->assertContains( $german, $this->listed( $draft ), 'The list filter agrees with the page.' );
		$this->assertNotContains( $german, $this->listed( 'missing' ) );
		$this->assertNotContains( $german, $this->listed( 'market_page' ) );
		$this->assertSame(
			array(
				'missing'      => 0,
				'draft'        => 1,
				'market_pages' => 0,
			),
			$this->coverage(),
			'Coverage keeps the adapted version in the trash as the language\'s own.'
		);

		// The market-page route agrees: the language has a version of its own that is not published.
		$answer = $this->market_page_answer( $german );
		$this->assertSame( $draft, $answer['status'] );
		$this->assertContains( 'Its own version in German (Austria) is not published yet. Once it is, it is shown there instead.', $answer['summary'] );

		// Nothing takes its place.
		foreach ( array( array(), array( 'role' => 'adaptation' ) ) as $more ) {
			$response = $this->api( 'POST', "/content/post/{$german}/translations", array(), array( 'edition' => 'de-at' ) + $more );

			$this->assertSame( 409, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
			$this->assertSame( 'sitechorus_edition_taken', $response->get_data()['code'] );
		}

		$this->assertSame( $adapted, ( new Sync() )->member_for( $german, 'de-at' )?->ref->id );
		$this->assertSame( GroupMeta::ROLE_ADAPTATION, GroupMeta::read( ObjectRef::post( $adapted ) )['role'] );
		$this->assertSame( 'trash', get_post_status( $adapted ) );
	}
}
