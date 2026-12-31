<?php
/**
 * The rule for term archives in a market language, in PHP and as its SQL
 * twins, on the same cases.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Markets;

use SiteChorus\Content\Counterparts;
use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\ObjectEditions;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Content\TranslationState;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Markets\MarketReasons;
use SiteChorus\Markets\MarketTerms;
use SiteChorus\Runtime\Lifecycle;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Tests\Support\MarketsTestCase;
use WP_Term;

final class MarketTermsRuleTest extends MarketsTestCase {

	/**
	 * Taxonomies the cases use.
	 */
	private const TAXONOMIES = array( 'category', 'post_tag', 'topic', 'label' );

	public function set_up(): void {
		parent::set_up();

		$this->add_page_taxonomies();
	}

	/**
	 * Every term of the cases' taxonomies.
	 *
	 * @return list<WP_Term>
	 */
	private function terms(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Every language's terms, whatever the request shows.
		$ids   = $wpdb->get_col( "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE taxonomy IN ('category', 'post_tag', 'topic', 'label')" );
		$terms = array_map( static fn ( string $id ): mixed => get_term( (int) $id ), $ids );

		return array_values( array_filter( $terms, static fn ( mixed $term ): bool => $term instanceof WP_Term ) );
	}

	/**
	 * The terms whose archive the PHP rule shows in a market language.
	 *
	 * @param string $market       Market language ID.
	 * @param bool   $hides_hidden Whether hidden languages are skipped.
	 * @return list<int>
	 */
	private function shown_by_php( string $market, bool $hides_hidden ): array {
		$edition = ( new EditionRegistry() )->get( $market );
		$rule    = new MarketTerms();
		$shown   = array();

		// The answers of a new request, whatever a case changed before.
		MarketTerms::forget();
		Counterparts::forget();

		foreach ( $this->terms() as $term ) {
			if ( $rule->is_shown( $term, $edition, $hides_hidden ) ) {
				$shown[] = (int) $term->term_id;
			}
		}

		sort( $shown );

		return $shown;
	}

	/**
	 * The terms of other languages a market language's sitemap lists.
	 *
	 * @param string $market Market language ID.
	 * @return list<int>
	 */
	private function shown_by_sql( string $market ): array {
		return $this->selected( MarketTerms::sitemap_condition( ( new EditionRegistry() )->get( $market ), ( new EditionRegistry() )->document(), 't', 'tt', 'ti', self::TAXONOMIES, false ) );
	}

	/**
	 * The IDs of the terms that meet a condition.
	 *
	 * @param string $condition Condition on `t`, `tt` and `ti`.
	 * @return list<int>
	 */
	private function selected( string $condition ): array {
		global $wpdb;

		$index = ( new IndexTable() )->name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test query on the test database.
		$ids = array_map( 'intval', $wpdb->get_col( "SELECT tt.term_id FROM {$wpdb->term_taxonomy} AS tt INNER JOIN {$wpdb->terms} AS t ON t.term_id = tt.term_id LEFT JOIN `{$index}` AS ti ON (ti.object_type = 'term' AND ti.object_id = tt.term_id) WHERE tt.taxonomy IN ('category', 'post_tag', 'topic', 'label') AND {$condition}" ) );
		$this->assertSame( '', $wpdb->last_error );
		sort( $ids );

		return $ids;
	}

	/**
	 * The originals and unlinked terms without a version in a market
	 * language, with where each stands there by the PHP rule.
	 *
	 * @param string $market Market language ID.
	 * @return array<int,string|null> Reason by term ID, null when the archive is shown.
	 */
	private function reasons( string $market = 'de-at' ): array {
		$registry = new EditionRegistry();
		$edition  = $registry->get( $market );
		$rule     = new MarketTerms();
		$groups   = new Counterparts();
		$editions = new ObjectEditions();
		$reasons  = array();

		MarketTerms::forget();
		Counterparts::forget();

		foreach ( $this->terms() as $term ) {
			$members  = $groups->members( ObjectRef::term( (int) $term->term_id ) );
			$roles    = array_column( $members, 'role', 'id' );
			$original = count( $members ) < 2 || 'original' === ( $roles[ (int) $term->term_id ] ?? '' );

			if ( ! $original || in_array( $market, array_column( $members, 'edition' ), true ) || $editions->of_term( $term ) === $market ) {
				continue;
			}

			$reason = $rule->reason( $term, $edition, $registry->document() );
			$this->assertSame( null === $reason ? TranslationState::STATUS_MARKET_PAGE : MarketPages::BY_MARKET, $rule->standing( $term, $edition, $registry->document() ) );
			$reasons[ (int) $term->term_id ] = $reason;
		}

		ksort( $reasons );

		return $reasons;
	}

	/**
	 * Assert every form of the rule shows the archives of these terms.
	 *
	 * @param list<int>      $expected     The terms shown.
	 * @param string         $market       Market language ID.
	 * @param bool           $hides_hidden Whether hidden languages are skipped; the SQL twins have the public view only.
	 * @param list<int>|null $originals    The originals or unlinked terms of their groups, where they are others.
	 */
	private function assert_shown( array $expected, string $market = 'de-at', bool $hides_hidden = true, ?array $originals = null ): void {
		sort( $expected );

		$this->assertSame( $expected, $this->shown_by_php( $market, $hides_hidden ), 'PHP rule' );

		if ( ! $hides_hidden ) {
			return;
		}

		$this->assertSame( $expected, $this->shown_by_sql( $market ), 'SQL of sitemaps' );

		$originals ??= $expected;
		sort( $originals );
		$counted = array_keys( MarketTerms::counted( ( new EditionRegistry() )->get( $market ), ( new EditionRegistry() )->document() ) );
		sort( $counted );
		$this->assertSame( $originals, $counted, 'SQL of statuses and counts' );
		$this->assertSame( $originals, array_keys( array_filter( $this->reasons( $market ), 'is_null' ) ), 'PHP rule for originals' );
	}

	public function test_a_chosen_taxonomys_term_is_shown_while_something_in_it_is(): void {
		$grinders = $this->named_term( 'de', 'muehlen' );
		$empty    = $this->named_term( 'de', 'leer' );
		$drafts   = $this->named_term( 'de', 'entwuerfe' );
		$label    = $this->named_term( 'de', 'neu', 'label' );
		$category = $this->named_term( 'de', 'zubereitung', 'category' );
		$english  = $this->named_term( 'en', 'grinders' );
		$this->page_with( 'de', 'topic', array( $grinders ) );
		$this->page_with( 'de', 'topic', array( $drafts ), array( 'post_status' => 'draft' ) );
		$this->page_with( 'de', 'label', array( $label ) );
		$this->page_with( 'en', 'topic', array( $english ) );
		$this->post_in( 'de', array( 'post_category' => array( $category ) ) );

		$this->assert_shown( array( $grinders, $label ) );

		$reasons = $this->reasons();
		$this->assertSame( MarketReasons::NOTHING, $reasons[ $empty ] );
		$this->assertSame( MarketReasons::NOTHING, $reasons[ $drafts ] );
		$this->assertSame( MarketReasons::NOTHING, $reasons[ $english ], 'No language of the same base language has it.' );
		$this->assertSame( MarketReasons::TYPE, $reasons[ $category ] );

		// Choosing and dropping a taxonomy counts at once, and so does the kind of what is in it.
		$this->choose_taxonomies( array( 'label', 'category' ) );
		$this->assert_shown( array( $label ) );
		$this->assertSame( MarketReasons::NOTHING, $this->reasons()[ $category ] );
		$this->assertSame( MarketReasons::TYPE, $this->reasons()[ $grinders ] );

		$this->choose_types( array( 'post' ) );
		$this->assert_shown( array( $category ) );

		$this->choose_types( array() );
		$this->assert_shown( array() );

		$this->choose_types( array( 'page', 'post' ) );
		$this->choose_taxonomies( array() );
		$this->assert_shown( array() );
		$this->assertSame( array( MarketReasons::TYPE ), array_values( array_unique( $this->reasons() ) ) );
	}

	public function test_posts_the_market_does_not_show_do_not_count(): void {
		$german = $this->named_term( 'de', 'muehlen' );
		$page   = $this->page_with( 'de', 'topic', array( $german ) );
		$this->assert_shown( array( $german ) );

		// Left out of the market.
		$rule = new MarketPages();
		$rule->set_shown( Actor::system(), ObjectRef::post( $page ), 'de-at', false );
		$this->assert_shown( array() );
		$rule->set_shown( Actor::system(), ObjectRef::post( $page ), 'de-at', true );
		$this->assert_shown( array( $german ) );

		// Kept only in its own language.
		( new IndexTable() )->put( ObjectRef::post( $page ), 'page', 'de', '', MarketPages::ROLE_MARKET_ONLY );
		IndexTable::changed();
		$this->assert_shown( array() );
		( new IndexTable() )->put( ObjectRef::post( $page ), 'page', 'de', '', '' );
		IndexTable::changed();

		// With a version of the market's own that is in another term, the German one is not listed.
		$own = $this->post_in( 'de-at', array( 'post_type' => 'page' ) );
		$this->link( 'post', $page, $own );
		$this->assert_shown( array() );

		// A post of the market itself in the German term is.
		wp_set_object_terms( $own, array( $german ), 'topic' );
		$this->assert_shown( array( $german ) );
	}

	public function test_child_terms_count_where_wordpress_counts_them(): void {
		$kitchen = $this->named_term( 'de', 'kueche' );
		$devices = $this->named_term( 'de', 'geraete', 'topic', array( 'parent' => $kitchen ) );
		$mills   = $this->named_term( 'de', 'muehlen', 'topic', array( 'parent' => $devices ) );
		$hand    = $this->named_term( 'de', 'handmuehlen', 'topic', array( 'parent' => $mills ) );
		$garden  = $this->named_term( 'de', 'garten' );
		$page    = $this->page_with( 'de', 'topic', array( $mills ) );

		$this->assert_shown( array( $kitchen, $devices, $mills ) );

		// The original is an English term without children.
		$english = $this->named_term( 'en', 'kitchen' );
		$this->link( 'term', $english, $kitchen );
		$this->assert_shown( array( $kitchen, $devices, $mills ), 'de-at', true, array( $english, $devices, $mills ) );

		// Below another parent, its former ones hold nothing.
		wp_update_term( $mills, 'topic', array( 'parent' => $garden ) );
		$this->assert_shown( array( $garden, $mills ) );

		wp_set_object_terms( $page, array( $hand ), 'topic' );
		$this->assert_shown( array( $garden, $mills, $hand ) );
	}

	public function test_a_version_of_the_markets_own_wins_and_the_nearest_language_lends(): void {
		$english  = $this->named_term( 'en', 'grinders' );
		$german   = $this->named_term( 'de', 'muehlen' );
		$austrian = $this->named_term( 'de-at', 'kaffeemuehlen' );
		$other    = $this->named_term( 'de', 'filter' );
		$this->page_with( 'de', 'topic', array( $german, $other ) );
		$this->link( 'term', $english, $german );
		$this->assert_shown( array( $german, $other ), 'de-at', true, array( $english, $other ) );

		$this->link( 'term', $english, $german, $austrian );
		$this->assert_shown( array( $other ) );

		// Two steps: Switzerland shows the Austrian archive where there is one, which lists the German page too.
		$this->add_switzerland();
		$this->assert_shown( array( $austrian, $other ), 'de-ch', true, array( $english, $other ) );

		// A hidden language inside the chain lends nothing to visitors.
		$this->change_edition( 'de-at', array( 'state' => 'hidden' ) );
		$this->assert_shown( array( $german, $other ), 'de-ch', true, array( $english, $other ) );
		$this->assert_shown( array( $austrian, $other ), 'de-ch', false );

		// A hidden market shows nothing to visitors, and its archives to people who may see it.
		$this->assertSame( array(), $this->shown_by_php( 'de-at', true ) );
		$this->assert_shown( array( $other ), 'de-at', false );
	}

	public function test_a_term_is_not_shown_where_another_one_has_its_path(): void {
		$german = $this->named_term( 'de', 'filter' );
		$label  = $this->named_term( 'de', 'filter', 'label' );
		$page   = $this->page_with( 'de', 'topic', array( $german ) );
		wp_set_object_terms( $page, array( $label ), 'label' );

		// In another taxonomy, or in a language the market address never shows: another address.
		$this->named_term( 'en', 'filter' );
		$this->named_term( 'de-at', 'filter', 'category' );
		$this->assert_shown( array( $german, $label ) );

		$own = $this->named_term( 'de-at', 'filter' );
		$this->assert_shown( array( $label ) );
		$this->assertSame( MarketReasons::ADDRESS, $this->reasons()[ $german ] );

		// An empty archive says so only when its address is free.
		$nothing = $this->named_term( 'de', 'becher' );
		$this->named_term( 'de-at', 'becher' );
		$this->assertSame( MarketReasons::ADDRESS, $this->reasons()[ $nothing ] );

		// Linked as versions, the Austrian one simply has the archive.
		$this->link( 'term', $german, $own );
		$this->assert_shown( array( $label ) );
		$this->assertArrayNotHasKey( $german, $this->reasons() );
		( new TranslationGroups() )->unlink( Actor::system(), ObjectRef::term( $own ) );
		$this->assert_shown( array( $label ) );

		wp_update_term( $own, 'topic', array( 'slug' => 'filter-wien' ) );
		$this->assert_shown( array( $german, $label ) );
	}

	public function test_parents_tell_two_terms_with_one_slug_apart_where_addresses_carry_them(): void {
		$coffee  = $this->named_term( 'de', 'kaffee' );
		$filters = $this->named_term( 'de', 'filter', 'topic', array( 'parent' => $coffee ) );
		$papers  = $this->named_term( 'de', 'papier', 'topic', array( 'parent' => $filters ) );
		$tea     = $this->named_term( 'de-at', 'tee' );
		$this->named_term( 'de-at', 'papier' );
		$filter_2 = $this->named_term( 'de-at', 'filter', 'topic', array( 'parent' => $tea ) );
		$this->page_with( 'de', 'topic', array( $papers ) );

		$this->assert_shown( array( $coffee, $filters, $papers ) );

		// The same path on every level.
		$coffee_2 = $this->named_term( 'de-at', 'kaffee' );
		$this->assert_shown( array( $filters, $papers ) );
		wp_update_term( $filter_2, 'topic', array( 'parent' => $coffee_2 ) );
		$this->assert_shown( array( $papers ) );
		$this->named_term( 'de-at', 'papier', 'topic', array( 'parent' => $filter_2 ) );
		$this->assert_shown( array() );

		// Categories carry their parents as well; flat addresses do not.
		register_taxonomy(
			'topic',
			array( 'page' ),
			array(
				'public'       => true,
				'hierarchical' => true,
				'rewrite'      => array( 'slug' => 'topic' ),
			)
		);
		wp_update_term( $filter_2, 'topic', array( 'parent' => $tea ) );
		$this->assert_shown( array() );
	}

	public function test_a_path_deeper_than_compared_counts_as_another_terms(): void {
		$german   = 0;
		$austrian = 0;

		// Six levels with the same slugs in German and German (Austria): one address in the market.
		foreach ( array( 'haushalt', 'kueche', 'kaffee', 'zubehoer', 'filter', 'papier' ) as $slug ) {
			$german   = $this->named_term( 'de', $slug, 'topic', array( 'parent' => $german ) );
			$austrian = $this->named_term( 'de-at', $slug, 'topic', array( 'parent' => $austrian ) );
		}
		$this->page_with( 'de', 'topic', array( $german ) );

		// What lies below the levels compared is not compared: the German archive stays at its own address.
		$this->assert_shown( array() );
		$this->assertSame( MarketReasons::ADDRESS, $this->reasons()[ $german ] );

		// Where the paths part within the levels compared, it is shown.
		wp_update_term( $austrian, 'topic', array( 'slug' => 'papier-wien' ) );
		$this->assert_shown( array( $german ) );
	}

	public function test_categories_on_plain_permalinks_are_addressed_by_their_id(): void {
		$this->choose_types( array( 'post' ) );
		$this->choose_taxonomies( array( 'category', 'post_tag' ) );

		$category = $this->named_term( 'de', 'filter', 'category' );
		$tag      = $this->named_term( 'de', 'filter', 'post_tag' );
		$this->named_term( 'de-at', 'filter', 'category' );
		$this->named_term( 'de-at', 'filter', 'post_tag' );
		$post = $this->post_in( 'de', array( 'post_category' => array( $category ) ) );
		wp_set_object_terms( $post, array( $tag ), 'post_tag' );

		$this->assert_shown( array() );
		$this->use_permalinks( '' );
		$this->assert_shown( array( $category ) );
	}

	public function test_the_nearest_language_wins_a_path_several_languages_share(): void {
		$this->add_switzerland();
		$german   = $this->named_term( 'de', 'filter' );
		$austrian = $this->named_term( 'de-at', 'filter' );
		$this->page_with( 'de', 'topic', array( $german ) );
		$this->page_with( 'de-at', 'topic', array( $austrian ) );

		$this->assert_shown( array() );
		$this->assert_shown( array( $austrian ), 'de-ch' );
		$this->assertSame( MarketReasons::ADDRESS, $this->reasons( 'de-ch' )[ $german ] );

		// A hidden language between them has no address for visitors.
		$this->change_edition( 'de-at', array( 'state' => 'hidden' ) );
		$this->assert_shown( array( $german ), 'de-ch' );
		$this->assert_shown( array( $austrian ), 'de-ch', false );
	}

	public function test_a_change_in_the_same_request_counts_at_once(): void {
		$market = ( new EditionRegistry() )->get( 'de-at' );
		$mills  = $this->named_term( 'de', 'muehlen' );
		$filter = $this->named_term( 'de', 'filter' );
		$page   = $this->page_with( 'de', 'topic', array( $mills ), array( 'post_name' => 'ratgeber' ) );

		// The caches a persistent object cache would keep stay as they are; only hooks may drop answers here.
		$shown = static fn ( int $term ): bool => ( new MarketTerms() )->is_shown( get_term( $term ), $market );
		$this->assertTrue( $shown( $mills ) );
		$this->assertFalse( $shown( $filter ) );

		wp_set_object_terms( $page, array( $filter ), 'topic' );
		$this->assertFalse( $shown( $mills ), 'Another term.' );
		$this->assertTrue( $shown( $filter ) );

		wp_set_object_terms( $page, array( $mills ), 'topic', true );
		$this->assertTrue( $shown( $mills ), 'One more term.' );
		wp_remove_object_terms( $page, array( $mills ), 'topic' );
		$this->assertFalse( $shown( $mills ), 'One term less.' );

		wp_update_post(
			array(
				'ID'          => $page,
				'post_status' => 'draft',
			)
		);
		$this->assertFalse( $shown( $filter ), 'A draft.' );
		wp_publish_post( $page );
		$this->assertTrue( $shown( $filter ) );

		// A page of the market's own at its path keeps it out of the market, until one of them moves.
		$own = $this->post_in(
			'de-at',
			array(
				'post_type' => 'page',
				'post_name' => 'ratgeber',
			)
		);
		$this->assertFalse( $shown( $filter ), 'Another page has its address.' );
		wp_update_post(
			array(
				'ID'        => $own,
				'post_name' => 'ratgeber-wien',
			)
		);
		$this->assertTrue( $shown( $filter ) );
		$parent = $this->post_in( 'de', array( 'post_type' => 'page' ) );
		wp_update_post(
			array(
				'ID'        => $own,
				'post_name' => 'ratgeber',
			)
		);
		$this->assertFalse( $shown( $filter ) );
		wp_update_post(
			array(
				'ID'          => $page,
				'post_parent' => $parent,
			)
		);
		$this->assertTrue( $shown( $filter ), 'Moved below another page.' );

		// The same for terms.
		$term = $this->named_term( 'de-at', 'filter' );
		$this->assertFalse( $shown( $filter ), 'Another term has its address.' );
		wp_delete_term( $term, 'topic' );
		$this->assertTrue( $shown( $filter ) );
		wp_update_term( $filter, 'topic', array( 'parent' => $mills ) );
		$this->assertTrue( $shown( $mills ), 'Its child holds the page.' );

		wp_delete_post( $page, true );
		$this->assertFalse( $shown( $filter ), 'Deleted.' );
		$this->assertFalse( $shown( $mills ) );
	}

	public function test_the_terms_of_a_page_are_answered_together(): void {
		global $wpdb;

		$market = ( new EditionRegistry() )->get( 'de-at' );
		$terms  = array();

		foreach ( range( 1, 12 ) as $number ) {
			$terms[] = $this->named_term( 'de', 'thema-' . $number );
		}

		$this->page_with( 'de', 'topic', array_slice( $terms, 0, 6 ) );
		$objects = array_map( 'get_term', $terms );
		wp_cache_flush();
		MarketTerms::forget();
		Counterparts::forget();

		( new MarketTerms() )->is_shown( get_term( $terms[0] ), $market );
		wp_cache_flush();
		MarketTerms::forget();
		Counterparts::forget();
		get_option( 'home' );
		array_map( 'get_term', $terms );

		$before = $wpdb->num_queries;
		( new MarketTerms() )->is_shown( $objects[0], $market );
		$one = $wpdb->num_queries - $before;

		wp_cache_flush();
		MarketTerms::forget();
		Counterparts::forget();
		get_option( 'home' );
		array_map( 'get_term', $terms );
		MarketTerms::note( $objects );

		$before = $wpdb->num_queries;
		$shown  = array_filter( $objects, static fn ( WP_Term $term ): bool => ( new MarketTerms() )->is_shown( $term, $market ) );
		$this->assertCount( 6, $shown );
		$this->assertLessThanOrEqual( $one, $wpdb->num_queries - $before );

		// A new request with a persistent object cache asks nothing.
		MarketTerms::forget();
		Counterparts::forget();
		MarketTerms::note( $objects );
		$before = $wpdb->num_queries;
		$this->assertCount( 6, array_filter( $objects, static fn ( WP_Term $term ): bool => ( new MarketTerms() )->is_shown( $term, $market ) ) );
		$this->assertSame( $before, $wpdb->num_queries );
	}

	public function test_a_taxonomy_registered_after_the_rule_was_first_asked_counts(): void {
		$term = $this->named_term( 'de', 'neu', 'label' );
		$this->page_with( 'de', 'label', array( $term ) );

		unregister_taxonomy( 'label' );
		$this->assertSame( array( 'topic' ), MarketTerms::taxonomies() );
		register_taxonomy( 'label', array( 'page' ), array( 'public' => true ) );
		$this->assertSame( array( 'topic', 'label' ), MarketTerms::taxonomies() );
		$this->assert_shown( array( $term ) );
	}

	public function test_a_language_without_market_details_or_another_policy_shows_none(): void {
		$term = $this->named_term( 'de', 'muehlen' );
		$this->page_with( 'de', 'topic', array( $term ) );
		$this->assert_shown( array( $term ) );

		$this->change_edition( 'de-at', array( 'content_policy' => 'hide' ) );
		$registry = new EditionRegistry();
		$this->assertSame( array(), $this->shown_by_php( 'de-at', true ) );
		$this->assertSame( array(), MarketTerms::counted( $registry->get( 'de-at' ), $registry->document() ) );
		$this->assertNull( ( new MarketTerms() )->standing( get_term( $term ), $registry->get( 'de-at' ), $registry->document() ) );

		// German (Austria) falls back to English only: no language of its base language to show.
		$this->change_edition( 'de-at', array( 'fallback_edition' => null ) );
		$this->change_edition( 'de-at', array( 'content_policy' => 'market_pages' ) );
		$registry = new EditionRegistry();
		$this->assertSame( array(), $this->shown_by_php( 'de-at', true ) );
		$this->assertSame( array(), MarketTerms::counted( $registry->get( 'de-at' ), $registry->document() ) );
		$this->assertNull( ( new MarketTerms() )->standing( get_term( $term ), $registry->get( 'de-at' ), $registry->document() ) );
	}

	public function test_each_site_of_a_network_answers_for_its_own_terms(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Runs on a network.' );
		}

		// A term of the same ID on both sites, written by hand: the database gives IDs out as it likes.
		$term   = 700000;
		$create = static function () use ( $term ): void {
			global $wpdb;

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixed test data.
			$wpdb->insert(
				$wpdb->terms,
				array(
					'term_id' => $term,
					'name'    => 'Versand',
					'slug'    => 'versand',
				)
			);
			$wpdb->insert(
				$wpdb->term_taxonomy,
				array(
					'term_taxonomy_id' => $term,
					'term_id'          => $term,
					'taxonomy'         => 'topic',
					'description'      => '',
				)
			);
			// phpcs:enable
			clean_term_cache( $term, 'topic' );
			( new EditionAssignments() )->assign( Actor::system(), ObjectRef::term( $term ), 'de' );
		};

		$create();
		$this->page_with( 'de', 'topic', array( $term ) );
		$other = self::factory()->blog->create();
		Lifecycle::activate( true );
		switch_to_blog( $other );

		try {
			$this->add_german();
			$this->add_austria();
			$this->choose_types( array( 'page' ) );
			$this->choose_taxonomies( array( 'topic' ) );
			$create();
		} finally {
			restore_current_blog();
		}

		// One request that asks about both, as a network-wide script does.
		MarketTerms::forget();
		$shown = static fn (): bool => ( new MarketTerms() )->is_shown( get_term( $term ), ( new EditionRegistry() )->get( 'de-at' ) );
		$this->assertTrue( $shown() );
		switch_to_blog( $other );

		try {
			$this->assertFalse( $shown(), 'Nothing is in it on the other site.' );
		} finally {
			restore_current_blog();
		}

		$this->assertTrue( $shown() );
	}
}
