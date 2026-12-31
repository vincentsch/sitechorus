<?php
/**
 * The SEO check on a site with market pages.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Seo;

use SiteChorus\Cli\StatusCommand;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\LinkIndex;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostCopier;
use SiteChorus\Editions\EditionService;
use SiteChorus\Markets\MarketGaps;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Markets\MarketTerms;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Runtime\ScheduledTasks;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\Alternate;
use SiteChorus\Seo\Alternates;
use SiteChorus\Seo\Integrations\SeoPlugins;
use SiteChorus\Seo\SeoCheck;
use SiteChorus\Seo\SeoCheckFacts;
use SiteChorus\Seo\SeoCheckObjects;
use SiteChorus\Seo\SeoCheckState;
use SiteChorus\Seo\SeoCheckSteps;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Sync\WordCounts;
use SiteChorus\Tests\Support\FieldsSeoPlugin;
use SiteChorus\Tests\Support\MarketsTestCase;

/**
 * A post shown as a market page, or a term shown as a market term archive,
 * is one of its own versions, at the market address, marked as such by
 * `Alternates`. The check reads it as the post or term it is: a market page
 * is no other page that lists the post for a redirect, no second original
 * and no second page the SEO plugin keeps out. Terms a market shows are
 * looked at whether they have versions of their own or not. It names each
 * market gap once, as `GET /status` does.
 */
final class SeoCheckMarketsTest extends MarketsTestCase {

	public function set_up(): void {
		parent::set_up();

		SeoPlugins::use( new FieldsSeoPlugin() );
	}

	public function tear_down(): void {
		SeoPlugins::use( null );

		parent::tear_down();
	}

	/**
	 * A published page.
	 *
	 * @param string $edition Edition.
	 * @param string $title   Title.
	 */
	private function page( string $edition, string $title ): int {
		return $this->post_in(
			$edition,
			array(
				'post_type'  => 'page',
				'post_title' => $title,
			)
		);
	}

	/**
	 * Run a check with the indexes complete, and return its findings.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function check(): array {
		( new LinkIndex() )->run_to_end();

		do {
			( new WordCounts() )->run_batch();
		} while ( ( new WordCounts() )->remaining() > 0 );

		$check = new SeoCheck( null, new ScheduledTasks( true ) );
		$this->assertSame( SeoCheck::DONE, $check->run( Actor::command_line() ) );

		return $check->read( Actor::command_line() )['findings'];
	}

	/**
	 * The findings of a code, by language.
	 *
	 * @param list<array<string,mixed>> $findings Findings.
	 * @param string                    $code     Code.
	 * @return array<string,array<string,mixed>>
	 */
	private static function by_edition( array $findings, string $code ): array {
		$found = array();

		foreach ( $findings as $finding ) {
			if ( $code === $finding['code'] ) {
				$found[ (string) $finding['edition'] ] = $finding;
			}
		}

		return $found;
	}

	/**
	 * The languages a post has versions in, as the head and sitemaps list them.
	 *
	 * @param int $post_id Post.
	 * @return list<string>
	 */
	private static function versions_of( int $post_id ): array {
		$ref = ObjectRef::post( $post_id );

		return array_map( static fn ( $version ): string => $version->edition->id, ( new Alternates() )->for_objects( array( $ref ) )[ $ref->key() ] ?? array() );
	}

	/**
	 * Whether each version of an object is marked as a market page, by language.
	 *
	 * @param ObjectRef $ref Post or term.
	 * @return array<string,bool>
	 */
	private static function marks_of( ObjectRef $ref ): array {
		$marks = array();

		foreach ( ( new Alternates() )->for_objects( array( $ref ) )[ $ref->key() ] ?? array() as $version ) {
			$marks[ $version->edition->id ] = $version->market_page;
		}

		return $marks;
	}

	/**
	 * What the check notes about the language links of one field, by code
	 * and language: its whole unit, as the check works it.
	 *
	 * @param string $of `canonical`, `redirect`, `noindex` or `term`.
	 * @return array<string,array<string,mixed>>
	 */
	private static function language_link_facts( string $of ): array {
		$steps = new SeoCheckSteps( null, new ScheduledTasks( true ) );
		$facts = new SeoCheckFacts();
		$unit  = array(
			'step'    => SeoCheckSteps::LANGUAGE_LINKS,
			'of'      => $of,
			'edition' => '',
			'after'   => 0,
			'objects' => 0,
		);

		do {
			$unit = $steps->work( $unit, $facts );
		} while ( null !== $unit );

		$found = array();

		foreach ( $facts->to_array() as $fact ) {
			$found[ $fact['code'] . '|' . $fact['about'] ] = $fact;
		}

		return $found;
	}

	/**
	 * An SEO plugin that keeps everything out of search engines unless a
	 * page or term says otherwise (`_test_seo_noindex` of `2`).
	 *
	 * @return FieldsSeoPlugin
	 */
	private static function everything_out(): FieldsSeoPlugin {
		return new class() extends FieldsSeoPlugin {

			public function excludes_post( int $post_id ): bool {
				return '2' !== get_post_meta( $post_id, '_test_seo_noindex', true );
			}

			public function excludes_term( int $term_id ): bool {
				return '2' !== get_term_meta( $term_id, '_test_seo_noindex', true );
			}
		};
	}

	/**
	 * The findings that are market gaps.
	 *
	 * @param list<array<string,mixed>> $findings Findings.
	 * @return list<array<string,mixed>>
	 */
	private static function market_findings( array $findings ): array {
		return array_values( array_filter( $findings, static fn ( array $finding ): bool => in_array( $finding['code'], MarketGaps::KINDS, true ) ) );
	}

	public function test_a_complete_market_setup_gives_no_market_finding(): void {
		$this->page( 'de', 'Ratgeber' );

		$this->assertSame( array(), self::market_findings( $this->check() ) );
	}

	public function test_each_market_gap_is_one_finding_with_the_sentence_and_action_of_the_status(): void {
		// German (Switzerland), hidden, borrows German (Austria)'s euro.
		$this->add_switzerland();
		$this->change_edition( 'de-ch', array( 'state' => 'hidden' ) );
		// German (Austria) falls back to English only, so it has no German pages to show.
		$this->change_edition( 'de-at', array( 'fallback_edition' => null ) );
		// And no kind of page is chosen.
		$this->choose_types( array() );

		$gaps     = array_values( array_filter( StatusCommand::report( Actor::command_line() )['warnings'], static fn ( array $warning ): bool => in_array( $warning['kind'], MarketGaps::KINDS, true ) ) );
		$findings = self::market_findings( $this->check() );

		$this->assertSame( array( 'market_currency_unusual', 'market_pages_no_kinds', 'market_pages_no_source' ), array_column( $gaps, 'kind' ), 'One gap of each kind.' );
		$this->assertCount( 3, $findings, 'Exactly one finding per gap.' );

		$by_code = array_column( $findings, null, 'code' );

		foreach ( $gaps as $gap ) {
			$finding = $by_code[ $gap['kind'] ];

			$this->assertSame( 'warning', $finding['severity'] );
			$this->assertSame( $gap['sentence'], $finding['message'] );
			$this->assertSame( $gap['edition'], $finding['edition'] );
			$this->assertSame(
				array(
					'label' => $gap['action']['label'],
					'url'   => $gap['action']['url'],
				),
				$finding['next_step']['link']
			);
			$this->assertSame( $gap['action']['api'], $finding['next_step']['api']['method'] . ' ' . $finding['next_step']['api']['path'] );
			$this->assertSame( 'https://www.sitechorus.com/docs/seo-check/#' . $gap['kind'], $finding['next_step']['docs'] );
			$this->assertSame( 0, $finding['count'] );
			$this->assertSame( array(), $finding['items'] );
		}

		$this->assertSame( 'de-ch', $by_code['market_currency_unusual']['edition'], 'The hidden language is named.' );
		$this->assertSame( 'German (Switzerland) uses German (Austria)\'s currency, Euro, but Switzerland usually uses Swiss Franc.', $by_code['market_currency_unusual']['message'] );
		$this->assertSame( 'languages', $by_code['market_currency_unusual']['source'] );
		$this->assertSame( 'Choose the currency of German (Switzerland) in the Market group of its page.', $by_code['market_currency_unusual']['next_step']['text'] );
		$this->assertSame( 'Edit German (Switzerland)', $by_code['market_currency_unusual']['next_step']['link']['label'] );
		$this->assertNull( $by_code['market_pages_no_kinds']['edition'], 'Two languages share it.' );
		$this->assertSame( 'settings', $by_code['market_pages_no_kinds']['source'] );
		$this->assertSame( 'Choose kinds of pages', $by_code['market_pages_no_kinds']['next_step']['link']['label'] );
		$this->assertSame( 'de-at', $by_code['market_pages_no_source']['edition'] );
		$this->assertSame( 'languages', $by_code['market_pages_no_source']['source'] );
	}

	public function test_a_gap_settled_while_the_check_runs_is_not_named(): void {
		$this->choose_types( array() );

		$check = new SeoCheck( null, new ScheduledTasks( true ), null, 0.0 );
		$id    = SeoCheckState::begin( true, false )['running']['id'];

		// The first action looks at the site and stops.
		$this->assertSame( SeoCheckState::RUNNING, $check->step( $id ) );
		$this->choose_types( array( 'page' ) );

		do {
			$outcome = $check->step( $id );
		} while ( SeoCheckState::RUNNING === $outcome );

		$this->assertSame( SeoCheck::DONE, $outcome );
		$this->assertSame( array(), self::market_findings( $check->read( Actor::command_line() )['findings'] ) );
	}

	public function test_a_redirected_page_its_own_market_page_lists_is_no_finding(): void {
		// A German page without a translation, shown as a market page for Austria.
		$alone = $this->page( 'de', 'Nur Deutsch' );
		update_post_meta( $alone, '_test_seo_redirect', 'https://elsewhere.example/' );

		$this->assertSame( array( 'de', 'de-at' ), self::versions_of( $alone ), 'The page is shown as a market page.' );
		$this->assertSame( array(), self::by_edition( $this->check(), 'alternate_redirects' ) );

		// Its market page has a canonical address of its own and lists the page, so another canonical address is still found.
		$other = $this->page( 'de', 'Auch nur Deutsch' );
		update_post_meta( $other, '_test_seo_canonical', 'https://elsewhere.example/' );

		$found = self::by_edition( $this->check(), 'canonical_conflict' );

		$this->assertSame( array( 'de' ), array_keys( $found ) );
		$this->assertSame( array( $other ), array_column( $found['de']['items'], 'id' ) );
		delete_post_meta( $other, '_test_seo_canonical' );

		// With a translation, the other page that lists it is the English one; the market page is the same post.
		$english = $this->page( 'en', 'Guide' );
		$german  = $this->page( 'de', 'Leitfaden' );
		$this->link( 'post', $english, $german );
		update_post_meta( $german, '_test_seo_redirect', 'https://elsewhere.example/' );

		$found = self::by_edition( $this->check(), 'alternate_redirects' );

		$this->assertSame( array( 'de' ), array_keys( $found ) );
		$this->assertSame( '1 German page redirects elsewhere in Test SEO, but its English page lists it as its German version, so search engines miss the link back.', $found['de']['message'] );
		$this->assertSame( array( $german ), array_column( $found['de']['items'], 'id' ) );
	}

	public function test_the_original_is_the_post_in_its_own_language_not_its_market_page(): void {
		// A German original with a French translation. German (Austria) comes before German, so the original's market page is the first of its versions.
		$this->add_edition( 'fr', 'French' );
		( new EditionService() )->reorder( Actor::system(), array( 'en', 'de-at', 'fr', 'de' ) );
		MarketPages::forget();

		$german = $this->page( 'de', 'Ratgeber' );
		$french = $this->page( 'fr', 'Conseils' );
		$this->link( 'post', $german, $french );

		$this->assertSame( 'original', $this->group_meta( ObjectRef::post( $german ) )['role'] );
		$this->assertSame( array( 'de-at', 'fr', 'de' ), self::versions_of( $french ) );

		// A translation that names its original as its canonical address.
		update_post_meta( $french, '_test_seo_canonical', get_permalink( $german ) );

		$found = self::by_edition( $this->check(), 'canonical_conflict' );

		$this->assertSame( array( 'fr' ), array_keys( $found ) );
		$this->assertSame( '1 French page names another address as its canonical address in Test SEO, its German original, so search engines treat it as a copy and ignore its language links.', $found['fr']['message'] );

		delete_post_meta( $french, '_test_seo_canonical' );

		// Everything is out unless a page says otherwise; only the original does. Its version is found through it.
		SeoPlugins::use( self::everything_out() );
		update_post_meta( $german, '_test_seo_noindex', '2' );

		$found = self::by_edition( $this->check(), 'version_noindex' );

		$this->assertSame( array( 'fr' ), array_keys( $found ) );
		$this->assertSame( array( $french ), array_column( $found['fr']['items'], 'id' ) );
	}

	public function test_a_version_kept_out_of_search_engines_is_found_once_not_again_as_a_market_page(): void {
		SeoPlugins::use( self::everything_out() );

		$english = $this->page( 'en', 'Guide' );
		$german  = $this->page( 'de', 'Leitfaden' );
		$this->link( 'post', $english, $german );
		update_post_meta( $english, '_test_seo_noindex', '2' );

		$this->assertSame( array( 'en', 'de', 'de-at' ), self::versions_of( $english ) );

		// Found through its original, as the German page it is.
		$found = self::by_edition( $this->check(), 'version_noindex' );

		$this->assertSame( array( 'de' ), array_keys( $found ) );
		$this->assertSame( 1, $found['de']['count'] );

		// And the same through a setting of its own.
		update_post_meta( $german, '_test_seo_noindex', '1' );
		$found = self::by_edition( $this->check(), 'version_noindex' );

		$this->assertSame( array( 'de' ), array_keys( $found ) );
		$this->assertSame( 1, $found['de']['count'] );
	}

	public function test_the_original_term_is_the_term_in_its_own_language_not_its_market_archive(): void {
		// A German topic with a French translation. German (Austria) comes before German, so the original's market archive is the first of its versions.
		$this->add_page_taxonomies();
		$this->add_edition( 'fr', 'French' );
		( new EditionService() )->reorder( Actor::system(), array( 'en', 'de-at', 'fr', 'de' ) );
		MarketPages::forget();
		MarketTerms::forget();

		$german = $this->named_term( 'de', 'kaffee' );
		$french = $this->named_term( 'fr', 'cafe' );
		$this->link( ObjectRef::TERM, $german, $french );
		$this->page_with( 'de', 'topic', array( $german ) );
		$this->page_with( 'fr', 'topic', array( $french ) );

		$this->assertSame( 'original', $this->group_meta( ObjectRef::term( $german ) )['role'] );
		$this->assertSame(
			array(
				'de-at' => true,
				'fr'    => false,
				'de'    => false,
			),
			self::marks_of( ObjectRef::term( $french ) )
		);

		// A translation that names its original as its canonical address.
		update_term_meta( $french, '_test_seo_canonical', get_term_link( $german ) );

		$found = self::by_edition( $this->check(), 'canonical_conflict' );

		$this->assertSame( array( 'fr' ), array_keys( $found ) );
		$this->assertSame( '1 French page names another address as its canonical address in Test SEO, its German original, so search engines treat it as a copy and ignore its language links.', $found['fr']['message'] );
		$this->assertSame( array( $french ), array_column( $found['fr']['items'], 'id' ) );

		delete_term_meta( $french, '_test_seo_canonical' );

		// Everything is out unless a term says otherwise; only the original does. Its version is found through it.
		SeoPlugins::use( self::everything_out() );
		update_term_meta( $german, '_test_seo_noindex', '2' );

		$facts = self::language_link_facts( ObjectRef::TERM );

		$this->assertSame( array( 'version_noindex|fr' ), array_keys( $facts ) );
		$this->assertSame( array( 'term:' . $french ), $facts['version_noindex|fr']['items'] );
		$this->assertSame( array( 'de' ), $facts['version_noindex|fr']['languages'], 'The original is the German term, not its market archive.' );
	}

	public function test_a_category_a_market_shows_is_looked_at_with_versions_of_its_own_or_none(): void {
		$this->choose_types( array( 'page', 'post' ) );
		$this->choose_taxonomies( array( 'category' ) );

		// A German category without any version, shown at /at/, and one with an English version.
		$alone   = $this->named_term( 'de', 'zubereitung', 'category' );
		$german  = $this->named_term( 'de', 'kaffee', 'category' );
		$english = $this->named_term( 'en', 'coffee', 'category' );
		$this->link( ObjectRef::TERM, $english, $german );
		$this->post_in( 'de', array( 'post_category' => array( $alone, $german ) ) );
		$this->post_in( 'en', array( 'post_category' => array( $english ) ) );

		$this->assertSame(
			array(
				'de'    => false,
				'de-at' => true,
			),
			self::marks_of( ObjectRef::term( $alone ) )
		);

		foreach ( array( $alone, $german ) as $term ) {
			update_term_meta( $term, '_test_seo_canonical', 'https://elsewhere.example/' );
		}

		$units = array_values( array_filter( ( new SeoCheckSteps() )->plan(), static fn ( array $unit ): bool => SeoCheckSteps::LANGUAGE_LINKS === $unit['step'] && ObjectRef::TERM === $unit['of'] ) );
		$this->assertCount( 1, $units );
		$this->assertGreaterThanOrEqual( 3, $units[0]['objects'], 'The plan counts the category without versions.' );

		// In batches of two, every term once and in ID order, as many as the plan counts.
		$objects = new SeoCheckObjects( null, 2 );
		$listed  = array();
		$batch   = $objects->terms_with_versions( 0 );

		while ( array() !== $batch ) {
			$listed = array_merge( $listed, $batch );
			$batch  = 2 === count( $batch ) ? $objects->terms_with_versions( $batch[1] ) : array();
		}

		$this->assertContains( $alone, $listed );
		$this->assertContains( $english, $listed );
		$sorted = array_values( array_unique( $listed ) );
		sort( $sorted );
		$this->assertSame( $sorted, $listed );
		$this->assertSame( count( $listed ), $objects->count_terms_with_versions() );
		$this->assertSame( $units[0]['objects'], $objects->count_terms_with_versions() );

		$found = self::by_edition( $this->check(), 'canonical_conflict' );

		$this->assertSame( array( 'de' ), array_keys( $found ) );
		$this->assertSame( 2, $found['de']['count'] );
		$this->assertEqualsCanonicalizing( array( $alone, $german ), array_column( $found['de']['items'], 'id' ) );

		// While no live market shows it, a category without a version has no language links to lose.
		$this->change_edition( 'de-at', array( 'state' => 'hidden' ) );

		$found = self::by_edition( $this->check(), 'canonical_conflict' );

		$this->assertSame( array( $german ), array_column( $found['de']['items'], 'id' ) );
	}

	public function test_a_redirected_page_is_listed_by_the_market_page_of_its_translation(): void {
		$english = $this->page( 'en', 'Guide' );
		$german  = $this->page( 'de', 'Leitfaden' );
		$this->link( 'post', $english, $german );
		update_post_meta( $english, '_test_seo_redirect', 'https://elsewhere.example/' );

		$this->assertSame(
			array(
				'en'    => false,
				'de'    => false,
				'de-at' => true,
			),
			self::marks_of( ObjectRef::post( $english ) )
		);

		// The Austrian market page is the German post, not the English one, and lists the English page too.
		$facts = self::language_link_facts( 'redirect' );

		$this->assertSame( array( 'alternate_redirects|en' ), array_keys( $facts ) );
		$this->assertSame( array( 'de', 'de-at' ), $facts['alternate_redirects|en']['languages'] );

		$found = self::by_edition( $this->check(), 'alternate_redirects' );

		$this->assertSame( array( 'en' ), array_keys( $found ) );
		$this->assertSame( '1 English page redirects elsewhere in Test SEO, but its versions in other languages list it as their English version, so search engines miss the links back.', $found['en']['message'] );
	}

	public function test_a_page_two_markets_show_counts_once(): void {
		$this->add_switzerland();
		MarketPages::forget();

		$alone = $this->page( 'de', 'Nur Deutsch' );
		update_post_meta( $alone, '_test_seo_canonical', 'https://elsewhere.example/' );

		$this->assertSame(
			array(
				'de'    => false,
				'de-at' => true,
				'de-ch' => true,
			),
			self::marks_of( ObjectRef::post( $alone ) )
		);

		$found = self::by_edition( $this->check(), 'canonical_conflict' );

		$this->assertSame( array( 'de' ), array_keys( $found ) );
		$this->assertSame( 1, $found['de']['count'] );
		$this->assertSame( array( $alone ), array_column( $found['de']['items'], 'id' ) );

		delete_post_meta( $alone, '_test_seo_canonical' );

		// Kept out through its original, as the German page it is, not once more per market.
		SeoPlugins::use( self::everything_out() );
		$english = $this->page( 'en', 'Guide' );
		$german  = $this->page( 'de', 'Leitfaden' );
		$this->link( 'post', $english, $german );
		update_post_meta( $english, '_test_seo_noindex', '2' );

		$found = self::by_edition( $this->check(), 'version_noindex' );

		$this->assertSame( array( 'de' ), array_keys( $found ) );
		$this->assertSame( 1, $found['de']['count'] );
		$this->assertSame( array( $german ), array_column( $found['de']['items'], 'id' ) );
	}

	public function test_a_main_language_page_without_an_index_row_is_a_market_page_in_a_market_of_the_main_language(): void {
		global $wpdb;

		$this->add_edition(
			'en-gb',
			'English (UK)',
			true,
			array(
				'language'         => 'en-GB',
				'locale'           => 'en_GB',
				'address'          => array(
					'mode'   => 'prefix',
					'prefix' => 'uk',
				),
				'fallback_edition' => 'en',
				'market'           => array(
					'country'  => 'GB',
					'currency' => 'GBP',
				),
				'content_policy'   => 'market_pages',
			)
		);

		$page = $this->page( 'en', 'Guide' );
		$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The state the test is about.
			( new IndexTable() )->name(),
			array(
				'object_type' => 'post',
				'object_id'   => $page,
			)
		);
		IndexTable::changed();
		MarketPages::forget();
		update_post_meta( $page, '_test_seo_canonical', 'https://elsewhere.example/' );

		$this->assertSame(
			array(
				'en'    => false,
				'en-gb' => true,
			),
			self::marks_of( ObjectRef::post( $page ) )
		);

		$facts = self::language_link_facts( 'canonical' );

		$this->assertSame( array( 'canonical_conflict|en' ), array_keys( $facts ) );
		$this->assertSame( array( 'post:' . $page ), $facts['canonical_conflict|en']['items'] );
	}

	public function test_an_adapted_version_in_a_market_is_checked_as_a_version_of_its_own(): void {
		SeoPlugins::use( self::everything_out() );

		$english = $this->page( 'en', 'Guide' );
		$german  = $this->page( 'de', 'Leitfaden' );
		$this->link( 'post', $english, $german );
		$adapted = (int) ( new PostCopier() )->copy( Actor::system(), $german, 'de-at', 'publish', false, true, '', GroupMeta::ROLE_ADAPTATION )['post_id'];
		MarketPages::forget();
		update_post_meta( $english, '_test_seo_noindex', '2' );

		$this->assertSame( GroupMeta::ROLE_ADAPTATION, $this->group_meta( ObjectRef::post( $adapted ) )['role'] );
		$this->assertSame(
			array(
				'en'    => false,
				'de'    => false,
				'de-at' => false,
			),
			self::marks_of( ObjectRef::post( $english ) )
		);

		$found = self::by_edition( $this->check(), 'version_noindex' );

		$this->assertSame( array( 'de', 'de-at' ), array_keys( $found ) );
		$this->assertSame( array( $german ), array_column( $found['de']['items'], 'id' ) );
		$this->assertSame( array( $adapted ), array_column( $found['de-at']['items'], 'id' ) );
	}

	public function test_a_batch_of_language_links_reads_no_language_per_member(): void {
		global $wpdb;

		$this->add_switzerland();
		MarketPages::forget();
		$measured = array();
		$pages    = 0;

		// Each German page has an English version and is shown in Austria and Switzerland. The first run writes what every later one finds.
		foreach ( array( 1, 2, 12 ) as $count ) {
			for ( $i = 0; $i < $count; ++$i ) {
				$english = $this->page( 'en', "Guide {$count} {$i}" );
				$german  = $this->page( 'de', "Leitfaden {$count} {$i}" );
				$this->link( 'post', $english, $german );
				update_post_meta( $german, '_test_seo_canonical', 'https://elsewhere.example/' );
				update_post_meta( $english, '_test_seo_redirect', 'https://elsewhere.example/' );
				++$pages;
			}

			wp_cache_flush();
			MarketPages::forget();
			$before             = $wpdb->num_queries;
			$facts              = self::language_link_facts( 'canonical' ) + self::language_link_facts( 'redirect' );
			$measured[ $count ] = $wpdb->num_queries - $before;

			$this->assertSame( $pages, $facts['canonical_conflict|de']['count'] );
			$this->assertSame( $pages, $facts['alternate_redirects|en']['count'] );
		}

		$this->assertSame( $measured[2], $measured[12], 'One batch costs the same queries however many members its posts have.' );
	}

	public function test_an_adapted_version_is_compared_with_the_page_it_was_adapted_from(): void {
		$copier = new PostCopier();

		// Adapted from the German translation, keeping its German SEO title: two variants of German are meant to agree.
		$english = $this->page( 'en', 'Grinders' );
		$german  = $this->page( 'de', 'Mühlen' );
		$this->link( 'post', $english, $german );
		update_post_meta( $english, '_test_seo_title', 'All about coffee grinders at home' );
		update_post_meta( $german, '_test_seo_title', 'Alles über Kaffeemühlen zu Hause' );
		$from_german = (int) $copier->copy( Actor::system(), $german, 'de-at', 'publish', false, true, '', GroupMeta::ROLE_ADAPTATION )['post_id'];
		update_post_meta( $from_german, '_test_seo_title', 'Alles über Kaffeemühlen zu Hause' );

		// Adapted from the English page, keeping its English SEO title.
		$guide = $this->page( 'en', 'Guide' );
		update_post_meta( $guide, '_test_seo_title', 'A guide to brewing coffee at home' );
		$from_english = (int) $copier->copy( Actor::system(), $guide, 'de-at', 'publish', false, true, '', GroupMeta::ROLE_ADAPTATION )['post_id'];
		update_post_meta( $from_english, '_test_seo_title', 'A guide to brewing coffee at home' );

		// A German translation with the English SEO title.
		$tips    = $this->page( 'en', 'Tips' );
		$tips_de = $this->page( 'de', 'Tipps' );
		$this->link( 'post', $tips, $tips_de );
		update_post_meta( $tips, '_test_seo_title', 'Ten tips for better coffee' );
		update_post_meta( $tips_de, '_test_seo_title', 'Ten tips for better coffee' );

		$this->assertSame( $german, $this->group_meta( ObjectRef::post( $from_german ) )['source_id'] );
		$this->assertSame( $guide, $this->group_meta( ObjectRef::post( $from_english ) )['source_id'] );

		$objects = new SeoCheckObjects();
		$this->assertSame(
			array(
				array(
					'id'      => $from_german,
					'source'  => $german,
					'edition' => 'de',
					'adapted' => true,
				),
				array(
					'id'      => $from_english,
					'source'  => $guide,
					'edition' => 'en',
					'adapted' => true,
				),
			),
			$objects->translations( ObjectRef::POST, 'de-at', 0 )
		);
		$this->assertSame( 2, $objects->count_translations( ObjectRef::POST, 'de-at' ) );
		$this->assertSame( array( $from_english ), array_column( $objects->translations( ObjectRef::POST, 'de-at', $from_german ), 'id' ) );

		// A translation is compared with its group's original.
		$translations = array_column( $objects->translations( ObjectRef::POST, 'de', 0 ), null, 'id' );
		$this->assertSame(
			array(
				'id'      => $german,
				'source'  => $english,
				'edition' => 'en',
				'adapted' => false,
			),
			$translations[ $german ]
		);
		$this->assertSame( $tips, $translations[ $tips_de ]['source'] );
		$this->assertSame( count( $translations ), $objects->count_translations( ObjectRef::POST, 'de' ) );

		$findings = $this->check();
		$adapted  = self::by_edition( $findings, 'adapted_seo_text_untranslated' );
		$texts    = self::by_edition( $findings, 'seo_text_untranslated' );

		$this->assertSame( array( 'de-at' ), array_keys( $adapted ) );
		$this->assertSame( array( 'warning', 'seo_plugin' ), array( $adapted['de-at']['severity'], $adapted['de-at']['source'] ) );
		$this->assertSame( '1 German (Austria) adapted version has the English SEO title or description in Test SEO.', $adapted['de-at']['message'] );
		$this->assertSame( array( $from_english ), array_column( $adapted['de-at']['items'], 'id' ) );
		$this->assertSame(
			array(
				'text' => 'Write the adapted version\'s own SEO title and description in Test SEO.',
				'docs' => 'https://www.sitechorus.com/docs/seo-check/#adapted_seo_text_untranslated',
				'link' => array(
					'label' => 'Edit the page',
					'url'   => admin_url( 'post.php?post=' . $from_english . '&action=edit' ),
				),
			),
			$adapted['de-at']['next_step']
		);

		// Translations keep their finding and its step; no adapted version is to be translated again.
		$this->assertSame( array( 'de' ), array_keys( $texts ) );
		$this->assertSame( array( $tips_de ), array_column( $texts['de']['items'], 'id' ) );
		$this->assertStringContainsString( 'translate the pages again', $texts['de']['next_step']['text'] );
	}

	public function test_a_link_to_a_hidden_markets_address_leads_into_that_language(): void {
		$this->page( 'de', 'Kaffee' );
		$german  = $this->post_in(
			'de',
			array(
				'post_type'    => 'page',
				'post_title'   => 'Ratgeber',
				'post_content' => '<a href="' . home_url( '/at/kaffee/' ) . '">Kaffee in Österreich</a>',
			)
		);
		$english = $this->post_in(
			'en',
			array(
				'post_type'    => 'page',
				'post_title'   => 'Guide',
				'post_content' => '<a href="' . home_url( '/at/kaffee/' ) . '">Coffee in Austria</a>',
			)
		);
		$this->change_edition( 'de-at', array( 'state' => 'hidden' ) );

		$found = self::by_edition( $this->check(), 'hidden_language_linked' );

		// The address shows the German page, but visitors get an error there while German (Austria) is hidden.
		$this->assertSame( array( 'de-at' ), array_keys( $found ) );
		$this->assertSame( 2, $found['de-at']['count'] );
		$this->assertEqualsCanonicalizing( array( $german, $english ), array_column( $found['de-at']['items'], 'id' ) );
		$this->assertSame( '2 published pages link to German (Austria) pages, but German (Austria) is hidden, so visitors and search engines get an error there.', $found['de-at']['message'] );
	}

	public function test_the_reports_of_a_market_language_name_its_own_pages(): void {
		$english = $this->page( 'en', 'Guide' );

		foreach ( array( 'Erste', 'Zweite' ) as $title ) {
			$this->post_in(
				'de-at',
				array(
					'post_type'    => 'page',
					'post_title'   => 'Kaffee in Wien',
					'post_name'    => sanitize_title( $title ),
					'post_content' => '<a href="' . get_permalink( $english ) . '">Guide</a>',
				)
			);
		}

		// A German page German (Austria) shows, with the same title and link: it is German's, not counted again as a market page.
		$german = $this->post_in(
			'de',
			array(
				'post_type'    => 'page',
				'post_title'   => 'Kaffee in Wien',
				'post_name'    => 'dritte',
				'post_content' => '<a href="' . get_permalink( $english ) . '">Guide</a>',
			)
		);
		$this->assertTrue( self::marks_of( ObjectRef::post( $german ) )['de-at'] ?? false, 'German (Austria) shows it as a market page.' );

		$findings = $this->check();
		$links    = self::by_edition( $findings, 'links_other_language' );
		$titles   = self::by_edition( $findings, 'titles_shared' );

		$this->assertSame( '2 of 2 links on German (Austria)\'s own pages lead to pages without a version in German (Austria).', $links['de-at']['message'] );
		$this->assertSame( '1 title is used by more than one of German (Austria)\'s own published pages (2 pages).', $titles['de-at']['message'] );
		$this->assertNotContains( $german, array_column( $links['de-at']['items'], 'id' ) );
		$this->assertNotContains( $german, array_column( $titles['de-at']['items'], 'id' ) );
		$this->assertContains( $german, array_column( $links['de']['items'], 'id' ) );

		// Without market pages, every page the language shows is its own.
		$this->change_edition( 'de-at', array( 'content_policy' => 'hide' ) );

		$links = self::by_edition( $this->check(), 'links_other_language' );

		$this->assertSame( '2 of 2 links on German (Austria) pages lead to pages without a version in German (Austria).', $links['de-at']['message'] );
	}

	public function test_a_finding_read_on_a_market_page_names_each_page_at_its_own_address(): void {
		$german = $this->page( 'de', 'Ratgeber' );
		update_post_meta( $german, '_test_seo_canonical', 'https://elsewhere.example/' );
		$own    = home_url( '/de/ratgeber/' );
		$market = home_url( '/at/ratgeber/' );

		$this->assertSame( array( $own ), array_column( self::by_edition( $this->check(), 'canonical_conflict' )['de']['items'], 'url' ) );

		// The German page is shown at /at/ratgeber/; read there, the finding still names its own address.
		$this->visit( $market );
		$this->assertSame( 'de-at', CurrentRequest::edition()->id );
		$this->assertSame( $market, get_permalink( $german ), 'The request gives the market address.' );

		$found = self::by_edition( ( new SeoCheck() )->read( Actor::command_line() )['findings'], 'canonical_conflict' );

		$this->assertSame( array( $own ), array_column( $found['de']['items'], 'url' ) );
	}
}
