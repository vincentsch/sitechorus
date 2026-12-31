<?php
/**
 * The market-page rule, in PHP and as its SQL twin, on the same cases.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Markets;

use SiteChorus\Content\Counterparts;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostRoles;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Query\FallbackSelection;
use SiteChorus\Runtime\Lifecycle;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Tests\Support\MarketsTestCase;
use WP_Post;

final class MarketPagesRuleTest extends MarketsTestCase {

	/**
	 * The posts the PHP rule shows in a market language, by ID.
	 *
	 * @param string $market       Market language ID.
	 * @param bool   $hides_hidden Whether hidden languages are skipped.
	 * @return list<int>
	 */
	private function shown_by_php( string $market, bool $hides_hidden ): array {
		$edition = ( new EditionRegistry() )->get( $market );
		$rule    = new MarketPages();
		$shown   = array();

		// The answers of a new request, whatever a case changed before: languages, types, permalinks, the front page.
		MarketPages::forget();
		Counterparts::forget();

		foreach ( get_posts(
			array(
				'post_type'        => array( 'page', 'post' ),
				'post_status'      => 'publish',
				'numberposts'      => -1,
				'suppress_filters' => true,
			)
		) as $post ) {
			if ( $post instanceof WP_Post && $rule->is_shown( $post, $edition, $hides_hidden ) ) {
				$shown[] = (int) $post->ID;
			}
		}

		sort( $shown );

		return $shown;
	}

	/**
	 * The posts a listing of the market language shows that are not its
	 * own, by the SQL condition.
	 *
	 * @param string $market       Market language ID.
	 * @param bool   $hides_hidden Whether hidden languages are skipped.
	 * @return list<int>
	 */
	private function shown_by_sql( string $market, bool $hides_hidden ): array {
		global $wpdb;

		$registry  = new EditionRegistry();
		$document  = $registry->document();
		$selection = FallbackSelection::for_edition( $registry->get( $market ), $document, $hides_hidden );

		if ( null === $selection ) {
			return array();
		}

		$index     = ( new IndexTable() )->name();
		$condition = $selection->condition( 'sitechorus_ei', $index, $wpdb->posts, $document, 'p' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test query on the test database.
		$ids = $wpdb->get_col( "SELECT p.ID FROM {$wpdb->posts} AS p LEFT JOIN `{$index}` AS sitechorus_ei ON (sitechorus_ei.object_type = 'post' AND sitechorus_ei.object_id = p.ID) WHERE p.post_status = 'publish' AND p.post_type IN ('page', 'post') AND COALESCE(sitechorus_ei.edition, 'en') <> '" . esc_sql( $market ) . "' AND {$condition}" );
		$ids = array_map( 'intval', $ids );
		sort( $ids );

		return $ids;
	}

	/**
	 * Assert both forms of the rule show these posts.
	 *
	 * @param list<int> $expected     Post IDs.
	 * @param string    $market       Market language ID.
	 * @param bool      $hides_hidden Whether hidden languages are skipped.
	 */
	private function assert_shown( array $expected, string $market = 'de-at', bool $hides_hidden = true ): void {
		sort( $expected );

		$this->assertSame( $expected, $this->shown_by_php( $market, $hides_hidden ), 'PHP rule' );
		$this->assertSame( $expected, $this->shown_by_sql( $market, $hides_hidden ), 'SQL twin' );
	}

	public function test_chosen_types_without_a_version_are_shown_and_other_types_are_not(): void {
		$guide = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_title' => 'Ratgeber',
			)
		);
		$this->post_in( 'de', array( 'post_title' => 'Ein Artikel' ) );
		$this->post_in(
			'de',
			array(
				'post_type'   => 'page',
				'post_title'  => 'Entwurf',
				'post_status' => 'draft',
			)
		);

		$this->assert_shown( array( $guide ) );

		$this->choose_types( array( 'page', 'post' ) );
		$this->assertCount( 2, $this->shown_by_php( 'de-at', true ) );
		$this->assertSame( $this->shown_by_php( 'de-at', true ), $this->shown_by_sql( 'de-at', true ) );

		$this->choose_types( array() );
		$this->assert_shown( array() );
	}

	public function test_a_post_type_registered_after_the_rule_was_first_asked_counts(): void {
		$register = static fn () => register_post_type(
			'grinder',
			array(
				'public'  => true,
				'rewrite' => array( 'slug' => 'grinder' ),
			)
		);

		$register();
		$this->choose_types( array( 'page', 'grinder' ) );

		$front   = $this->post_in( 'de', array( 'post_type' => 'page' ) );
		$grinder = $this->post_in( 'de', array( 'post_type' => 'grinder' ) );

		// An SEO plugin reads its settings, and with them the front page, before other plugins registered their types.
		unregister_post_type( 'grinder' );
		MarketPages::forget();
		Counterparts::forget();
		( new Counterparts() )->members( ObjectRef::post( $front ) );
		$this->assertSame( array( 'page' ), MarketPages::types() );

		$register();
		$this->assertSame( array( 'page', 'grinder' ), MarketPages::types() );
		$this->assertTrue( ( new MarketPages() )->is_shown( get_post( $grinder ), ( new EditionRegistry() )->get( 'de-at' ) ) );

		unregister_post_type( 'grinder' );
		$this->assertSame( array( 'page' ), MarketPages::types() );
	}

	public function test_a_mark_leaves_the_whole_group_out_of_the_market(): void {
		$impressum = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_title' => 'Impressum',
			)
		);
		$english   = $this->post_in(
			'en',
			array(
				'post_type'  => 'page',
				'post_title' => 'Shipping',
			)
		);
		$german    = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_title' => 'Versand',
			)
		);
		$this->link( 'post', $english, $german );

		$this->assert_shown( array( $impressum, $german ) );

		$rule = new MarketPages();
		$rule->set_shown( Actor::system(), ObjectRef::post( $impressum ), 'de-at', false );
		$rule->set_shown( Actor::system(), ObjectRef::post( $english ), 'de-at', false );

		$this->assert_shown( array() );

		$rule->set_shown( Actor::system(), ObjectRef::post( $english ), 'de-at', true );
		$this->assert_shown( array( $german ) );
	}

	public function test_a_page_left_out_of_a_market_stays_out_when_its_group_changes(): void {
		$page = fn ( string $edition, string $title ): int => $this->post_in(
			$edition,
			array(
				'post_type'  => 'page',
				'post_title' => $title,
			)
		);
		$rule = new MarketPages();

		// Linked with an English page, which becomes the original.
		$german  = $page( 'de', 'Impressum' );
		$english = $page( 'en', 'Imprint' );
		$rule->set_shown( Actor::system(), ObjectRef::post( $german ), 'de-at', false );
		$this->assert_shown( array() );
		$this->link( 'post', $german, $english );
		$this->assert_shown( array() );
		$this->assertSame( array( 'de-at' ), MarketPages::marked( $english ), 'The original carries the mark of its group.' );
		$this->assertSame( array(), MarketPages::marked( $german ) );

		// Shown again: the one mark is gone.
		$rule->set_shown( Actor::system(), ObjectRef::post( $english ), 'de-at', true );
		$this->assert_shown( array( $german ) );
		$rule->set_shown( Actor::system(), ObjectRef::post( $english ), 'de-at', false );

		// Taken out of its translations.
		( new TranslationGroups() )->unlink( Actor::system(), ObjectRef::post( $german ) );
		$this->assert_shown( array() );
		$this->link( 'post', $english, $german );

		// The original is deleted for good.
		wp_delete_post( $english, true );
		$this->assert_shown( array() );
		$this->assertSame( array( 'de-at' ), MarketPages::marked( $german ) );
	}

	public function test_the_next_original_keeps_the_group_out_of_the_market(): void {
		$this->add_edition( 'fr', 'French', true, array( 'locale' => 'fr_FR' ) );

		$pages = array();

		foreach ( array(
			'en' => 'Imprint',
			'de' => 'Impressum',
			'fr' => 'Mentions légales',
		) as $edition => $title ) {
			$pages[ $edition ] = $this->post_in(
				$edition,
				array(
					'post_type'  => 'page',
					'post_title' => $title,
				)
			);
		}

		$this->link( 'post', ...array_values( $pages ) );
		( new MarketPages() )->set_shown( Actor::system(), ObjectRef::post( $pages['en'] ), 'de-at', false );
		$this->assert_shown( array() );

		// Another page becomes the original and keeps the group out.
		wp_delete_post( $pages['en'], true );
		$this->assert_shown( array() );
	}

	public function test_a_published_member_in_the_market_wins_and_a_draft_there_does_not(): void {
		$guide    = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_title' => 'Ratgeber',
			)
		);
		$austrian = $this->post_in(
			'de-at',
			array(
				'post_type'   => 'page',
				'post_title'  => 'Ratgeber (AT)',
				'post_status' => 'draft',
			)
		);
		$shipping = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_title' => 'Versand',
			)
		);
		$versand  = $this->post_in(
			'de-at',
			array(
				'post_type'  => 'page',
				'post_title' => 'Versand (AT)',
			)
		);
		$this->link( 'post', $guide, $austrian );
		$this->link( 'post', $shipping, $versand );

		$this->assert_shown( array( $guide ) );
	}

	public function test_only_languages_of_the_same_base_language_lend_their_pages(): void {
		$english_only = $this->post_in(
			'en',
			array(
				'post_type'  => 'page',
				'post_title' => 'About',
			)
		);
		$english      = $this->post_in(
			'en',
			array(
				'post_type'  => 'page',
				'post_title' => 'Grinders',
			)
		);
		$german_draft = $this->post_in(
			'de',
			array(
				'post_type'   => 'page',
				'post_title'  => 'Mühlen',
				'post_status' => 'draft',
			)
		);
		$english_two  = $this->post_in(
			'en',
			array(
				'post_type'  => 'page',
				'post_title' => 'Kettles',
			)
		);
		$german       = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_title' => 'Wasserkocher',
			)
		);
		$this->link( 'post', $english, $german_draft );
		$this->link( 'post', $english_two, $german );

		// English is the main language but not German: an English page is never shown at /at/.
		$this->assert_shown( array( $german ) );
		$this->assertNotContains( $english_only, $this->shown_by_php( 'de-at', true ) );
	}

	public function test_a_hidden_market_and_a_hidden_language_inside_the_chain(): void {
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
				'market'           => array( 'country' => 'CH' ),
				'content_policy'   => 'market_pages',
			)
		);
		$guide    = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_title' => 'Ratgeber',
			)
		);
		$austrian = $this->post_in(
			'de-at',
			array(
				'post_type'  => 'page',
				'post_title' => 'Ratgeber (AT)',
			)
		);
		$this->link( 'post', $guide, $austrian );
		$only_at = $this->post_in(
			'de-at',
			array(
				'post_type'  => 'page',
				'post_title' => 'Nur in Österreich',
			)
		);
		$contact = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_title' => 'Kontakt',
			)
		);

		// Two steps: Switzerland shows the Austrian version, the nearest one, and German where Austria has none.
		$this->assert_shown( array( $austrian, $only_at, $contact ), 'de-ch' );

		$this->change_edition( 'de-at', array( 'state' => 'hidden' ) );

		// A hidden language inside the chain lends nothing to visitors, so Switzerland shows German.
		$this->assert_shown( array( $guide, $contact ), 'de-ch' );
		$this->assert_shown( array( $austrian, $only_at, $contact ), 'de-ch', false );

		// A hidden market shows nothing to visitors, and its market pages to people who may see it.
		$this->assertSame( array(), $this->shown_by_php( 'de-at', true ) );
		$this->assert_shown( array( $contact ), 'de-at', false );
	}

	/**
	 * A page or post with a slug.
	 *
	 * @param string              $edition Language.
	 * @param string              $slug    Slug.
	 * @param array<string,mixed> $args    More fields.
	 * @return int
	 */
	private function named( string $edition, string $slug, array $args = array() ): int {
		return $this->post_in(
			$edition,
			$args + array(
				'post_type'  => 'page',
				'post_title' => ucfirst( $slug ) . ' ' . $edition,
				'post_name'  => $slug,
			)
		);
	}

	public function test_a_page_is_not_shown_where_another_page_has_its_path(): void {
		$this->use_permalinks( '/%year%/%postname%/' );

		$german = $this->named( 'de', 'kontakt' );
		$other  = $this->named( 'de-at', 'kontakt' );

		foreach ( array( 'draft', 'pending', 'private' ) as $status ) {
			wp_update_post(
				array(
					'ID'          => $other,
					'post_status' => $status,
					'post_name'   => 'kontakt',
				)
			);
			$this->assert_shown( array( $german ) );
		}

		// Published in a language the market address never shows, or of another type: another address.
		$this->named( 'en', 'kontakt' );
		$this->named( 'de-at', 'kontakt', array( 'post_type' => 'post' ) );
		$this->assert_shown( array( $german ) );

		wp_update_post(
			array(
				'ID'          => $other,
				'post_status' => 'publish',
				'post_name'   => 'kontakt',
			)
		);
		$this->assertSame( 'kontakt', get_post_field( 'post_name', $other ) );
		$this->assert_shown( array() );

		// The version of a group counts, whichever member its original is.
		$english = $this->named( 'en', 'contact' );
		$this->link( 'post', $english, $german );
		$this->assert_shown( array() );

		wp_update_post(
			array(
				'ID'        => $other,
				'post_name' => 'kontakt-wien',
			)
		);
		$this->assert_shown( array( $german ) );
	}

	public function test_pages_below_other_parents_have_other_paths(): void {
		$this->use_permalinks( '/%postname%/' );

		$help = $this->named( 'de', 'hilfe' );
		$page = $this->named( 'de', 'kontakt', array( 'post_parent' => $help ) );
		$deep = $this->named( 'de', 'anfahrt', array( 'post_parent' => $page ) );
		$this->named( 'de-at', 'kontakt' );
		$this->named( 'de-at', 'anfahrt' );
		$this->assert_shown( array( $help, $page, $deep ) );

		// The same path on every level: the parent's address is taken too.
		$help_at = $this->named( 'de-at', 'hilfe' );
		$this->assert_shown( array( $page, $deep ) );
		$page_at = $this->named( 'de-at', 'kontakt', array( 'post_parent' => $help_at ) );
		$this->assertSame( 'kontakt', get_post_field( 'post_name', $page_at ) );
		$this->assert_shown( array( $deep ) );
		$this->named( 'de-at', 'anfahrt', array( 'post_parent' => $page_at ) );
		$this->assert_shown( array() );

		// Moved below another parent, its path differs again.
		wp_update_post(
			array(
				'ID'          => $page_at,
				'post_parent' => 0,
				'post_name'   => 'kontakt-wien',
			)
		);
		$this->assert_shown( array( $page, $deep ) );
	}

	public function test_posts_with_the_same_slug_are_told_apart_by_what_their_address_carries(): void {
		$this->choose_types( array( 'post' ) );
		$this->use_permalinks( '/%postname%/' );

		$german = $this->named(
			'de',
			'neuigkeit',
			array(
				'post_type' => 'post',
				'post_date' => '2026-01-05 10:00:00',
			)
		);
		$own    = $this->named(
			'de-at',
			'neuigkeit',
			array(
				'post_type' => 'post',
				'post_date' => '2026-02-05 10:00:00',
			)
		);
		$this->assertSame( 'neuigkeit', get_post_field( 'post_name', $own ) );
		$this->assert_shown( array() );

		$this->use_permalinks( '/%year%/%monthnum%/%postname%/' );
		$this->assert_shown( array( $german ) );
		$this->use_permalinks( '/%year%/%postname%/' );
		$this->assert_shown( array() );

		// Addresses by ID are never shared.
		$this->use_permalinks( '/archiv/%post_id%/' );
		$this->assert_shown( array( $german ) );
		$this->use_permalinks( '' );
		$this->assert_shown( array( $german ) );
	}

	public function test_pages_and_posts_share_their_paths_where_permalinks_are_the_slug_alone(): void {
		$this->use_permalinks( '/%postname%/' );

		$page  = $this->named( 'de', 'aktionen' );
		$below = $this->named( 'de', 'messe', array( 'post_parent' => $page ) );
		$post  = $this->named( 'de', 'neuheiten', array( 'post_type' => 'post' ) );
		$this->named( 'de-at', 'aktionen', array( 'post_type' => 'post' ) );
		$this->named( 'de-at', 'messe', array( 'post_type' => 'post' ) );
		$this->named( 'de-at', 'neuheiten' );

		$this->assert_shown( array( $below ) );
		$this->choose_types( array( 'post' ) );
		$this->assert_shown( array() );

		// With anything else in the address of posts, pages have theirs alone.
		$this->use_permalinks( '/blog/%postname%/' );
		$this->assert_shown( array( $post ) );
		$this->choose_types( array( 'page', 'post' ) );
		$this->assert_shown( array( $page, $below, $post ) );

		// Shared again, also where every address goes through index.php.
		$this->use_permalinks( '/index.php/%postname%/' );
		$this->assert_shown( array( $below ) );
	}

	public function test_the_front_page_is_shown_at_the_home_whatever_has_its_slug(): void {
		$this->use_permalinks( '/%postname%/' );

		$home  = $this->named( 'en', 'home' );
		$start = $this->named( 'de', 'startseite' );
		$this->link( 'post', $home, $start );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $home );
		$this->named( 'de-at', 'startseite' );

		$this->assert_shown( array( $start ) );

		// An ordinary page again: its address is made from its slug.
		update_option( 'show_on_front', 'posts' );
		$this->assert_shown( array() );
	}

	public function test_the_nearest_language_wins_a_path_several_languages_share(): void {
		$this->use_permalinks( '/%postname%/' );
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
				'market'           => array( 'country' => 'CH' ),
				'content_policy'   => 'market_pages',
			)
		);

		$german   = $this->named( 'de', 'kontakt' );
		$austrian = $this->named( 'de-at', 'kontakt' );

		$this->assert_shown( array() );
		$this->assert_shown( array( $austrian ), 'de-ch' );

		// Left out of Switzerland, the Austrian page still has the address there: it leads to its own.
		( new MarketPages() )->set_shown( Actor::system(), ObjectRef::post( $austrian ), 'de-ch', false );
		$this->assert_shown( array(), 'de-ch' );

		// A hidden language between them has no address for visitors.
		$this->change_edition( 'de-at', array( 'state' => 'hidden' ) );
		$this->assert_shown( array( $german ), 'de-ch' );
		$this->assert_shown( array(), 'de-ch', false );
	}

	public function test_a_page_kept_only_in_a_language_on_the_way_is_passed_by(): void {
		$this->use_permalinks( '/%postname%/' );
		$this->add_switzerland();

		$german   = $this->named( 'de', 'kontakt' );
		$austrian = $this->named( 'de-at', 'kontakt' );
		$keep     = static fn ( int $id ) => ( new PostRoles() )->set( Actor::system(), ObjectRef::post( $id ), MarketPages::ROLE_MARKET_ONLY );
		$keep( $austrian );

		// It has the address in German (Austria), which shows no other page there.
		$this->assert_shown( array() );
		$this->assert_shown( array( $german ), 'de-ch' );

		// Hidden or not, for visitors and for those who may see it.
		$this->change_edition( 'de-at', array( 'state' => 'hidden' ) );
		$this->assert_shown( array( $german ), 'de-ch' );
		$this->assert_shown( array( $german ), 'de-ch', false );
		$this->change_edition( 'de-at', array( 'state' => 'live' ) );

		// An ordinary post at the page's path is in the way, one kept there is not.
		$post = $this->named( 'de-at', 'kontakt', array( 'post_type' => 'post' ) );
		$this->assert_shown( array(), 'de-ch' );
		$keep( $post );
		$this->assert_shown( array( $german ), 'de-ch' );

		// The market's own page always is.
		$keep( $this->named( 'de-ch', 'kontakt' ) );
		$this->assert_shown( array(), 'de-ch' );
	}

	public function test_each_site_of_a_network_answers_for_its_own_posts(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Runs on a network.' );
		}

		$page  = $this->named( 'de', 'versand' );
		$other = self::factory()->blog->create();
		Lifecycle::activate( true );
		switch_to_blog( $other );

		try {
			$this->add_german();
			$this->add_austria();
			$this->choose_types( array( 'page' ) );
			$same = $this->named( 'de', 'zahlung', array( 'import_id' => $page ) );
			( new MarketPages() )->set_shown( Actor::system(), ObjectRef::post( $same ), 'de-at', false );
		} finally {
			restore_current_blog();
		}

		$this->assertSame( $page, $same, 'The same ID on both sites.' );

		// One request that asks about both, as a network-wide script does.
		MarketPages::forget();
		$shown = static fn (): bool => ( new MarketPages() )->is_shown( get_post( $page ), ( new EditionRegistry() )->get( 'de-at' ) );
		$this->assertTrue( $shown() );
		switch_to_blog( $other );

		try {
			$this->assertFalse( $shown(), 'Left out of German (Austria) on the other site only.' );
		} finally {
			restore_current_blog();
		}

		$this->assertTrue( $shown() );
	}

	public function test_a_post_kept_only_in_its_own_market_is_never_a_market_page(): void {
		$guide = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_title' => 'Ratgeber',
			)
		);
		$local = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_title' => 'Nur hier',
			)
		);

		( new IndexTable() )->put( ObjectRef::post( $local ), 'page', 'de', '', MarketPages::ROLE_MARKET_ONLY );
		IndexTable::changed();

		$this->assert_shown( array( $guide ) );
	}

	public function test_a_language_without_market_details_or_another_policy_shows_none(): void {
		$guide = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_title' => 'Ratgeber',
			)
		);

		$this->assert_shown( array( $guide ) );

		$this->change_edition( 'de-at', array( 'content_policy' => 'hide' ) );
		$this->assert_shown( array() );

		$this->change_edition( 'de-at', array( 'fallback_edition' => null ) );
		$this->change_edition( 'de-at', array( 'content_policy' => 'market_pages' ) );
		// German (Austria) now falls back to English only: no language of its base language to show.
		$this->assert_shown( array() );
	}
}
