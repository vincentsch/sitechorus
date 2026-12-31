<?php
/**
 * Market term archives: archives of categories, tags and other terms a
 * market language shows from another language of its own base language, at
 * its own address.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Markets;

use SiteChorus\Content\Counterparts;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\OwnCounts;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Content\TranslationState;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionsDocument;
use SiteChorus\Query\EditionSelection;
use SiteChorus\Query\FallbackSelection;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Settings\Settings;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Storage\IndexTable;
use WP_Post;
use WP_Term;

/**
 * The market-page rule for terms, in PHP for single terms (`shown()`) and
 * as SQL for sitemaps, lists and counts (`sitemap_condition()`,
 * `status_condition()`), so both answer the same cases.
 *
 * The archive of a term is shown in market language M when M shows market
 * pages (`MarketPages::uses_market_pages()`); the term's taxonomy is one of
 * `market_page_taxonomies`; its group has no term in M; the term is the
 * nearest member along M's same-language chain, skipping languages the
 * viewer may not see; no other term answers at its address in M, because M
 * or a language nearer to it has one at the same path (`SamePath`); its
 * archive in M lists at least one post; and the viewer may see M.
 *
 * What a term's archive lists in M is M's own posts and the posts M shows
 * as market pages (`Query\FallbackSelection`), in the group's terms of M and
 * of the languages M shows pages from, with their child terms, as
 * `Query\QueryFilter` lists them. Post types count as WordPress lists them:
 * posts on category and tag archives, the taxonomy's searchable types on
 * others. A site that adds more types to an archive itself changes its page,
 * not this answer.
 *
 * Whether an archive lists something is one condition too
 * (`holds_post()`). The lookups behind menus and navigation blocks select
 * the answer with the groups of the terms they link (`select_in()`,
 * `remember_group()`), so those links ask nothing more. Pages that link
 * other terms name them first (`note()`, `note_posts()`); the first
 * question then answers all of them with one query, which the object cache
 * keeps until posts, terms, languages or the settings change. Lists look
 * each term up among the groups whose archives list something, which the
 * database gathers once per query.
 *
 * Terms have no "Leave out of …" mark and no drafts. Sites without a
 * language that shows market pages never get past the first check, which
 * reads only the editions document.
 *
 * @phpstan-import-type CounterpartMember from Counterparts
 * @phpstan-type Answer array{term:int,why:string}
 */
final class MarketTerms {

	/**
	 * Answers besides the reasons of `MarketReasons`: the archive is shown,
	 * or the market has a term of its own.
	 */
	private const SHOWN = '';
	private const OWN   = 'own';

	/**
	 * Levels of child terms the SQL form follows. Terms nested deeper count
	 * for their nearest parents only.
	 */
	private const LEVELS = 10;

	/**
	 * What a lookup of linked terms selects until `select_in()` puts the
	 * condition there.
	 */
	private const COLUMN = 'NULL /* sitechorus_term_lists */';

	/**
	 * Keeps the database from taking the gathered list apart (`SamePath`).
	 */
	private const GATHERED = 'LIMIT 18446744073709551615';

	/**
	 * Answers by site, market, view and term, for this request.
	 *
	 * @var array<string,array<int,Answer>>
	 */
	private static array $answers = array();

	/**
	 * Whether the archives of a group's terms list something in a market, by
	 * site, market, view and group (`group_of()`), for this request.
	 *
	 * @var array<string,array<int,bool>>
	 */
	private static array $lists = array();

	/**
	 * Groups another lookup handed over, by site and term
	 * (`remember_group()`), for this request.
	 *
	 * @var array<int,array<int,list<CounterpartMember>>>
	 */
	private static array $groups = array();

	/**
	 * Terms this request is about to ask about, by site.
	 *
	 * @var array<int,array<int,int>>
	 */
	private static array $noted = array();

	/**
	 * Posts whose terms this request is about to link, by site.
	 *
	 * @var array<int,array<int,int>>
	 */
	private static array $noted_posts = array();

	/**
	 * The stored settings document the chosen taxonomies were read from.
	 *
	 * @var string|null
	 */
	private static ?string $taxonomies_from = null;

	/**
	 * How often taxonomies were registered or unregistered when the chosen
	 * ones were read (`MarketPages::types()`).
	 *
	 * @var int
	 */
	private static int $taxonomies_at = 0;

	/**
	 * Chosen taxonomies, read from `$taxonomies_from`.
	 *
	 * @var list<string>
	 */
	private static array $taxonomies = array();

	/**
	 * Forget what this request worked out.
	 */
	public static function forget(): void {
		self::$answers         = array();
		self::$lists           = array();
		self::$groups          = array();
		self::$noted           = array();
		self::$noted_posts     = array();
		self::$taxonomies_from = null;
		self::$taxonomies      = array();
	}

	/**
	 * The taxonomies a site can choose: translated ones, and those of
	 * WooCommerce's products whether translated or not, whose terms have
	 * public archives.
	 *
	 * @param Settings|null $settings Settings; the stored ones by default.
	 * @return list<string>
	 */
	public static function offered( ?Settings $settings = null ): array {
		return array_values(
			array_filter(
				array_values( array_unique( array_merge( ( new TranslatableTypes( null, $settings ) )->taxonomies(), TranslatableTypes::product_taxonomies() ) ) ),
				static function ( string $taxonomy ): bool {
					$object = get_taxonomy( $taxonomy );

					return false !== $object && $object->public && $object->publicly_queryable;
				}
			)
		);
	}

	/**
	 * The taxonomies whose archives are shown: the chosen ones that are
	 * still offered.
	 *
	 * @return list<string>
	 */
	public static function taxonomies(): array {
		$stored = get_option( SettingsStore::OPTION, '' );
		$stored = is_string( $stored ) ? $stored : (string) wp_json_encode( $stored );
		// Something can ask before other plugins have registered their taxonomies.
		$changes = did_action( 'registered_taxonomy' ) + did_action( 'unregistered_taxonomy' );

		if ( self::$taxonomies_from !== $stored || self::$taxonomies_at !== $changes ) {
			$settings              = ( new SettingsStore() )->get();
			self::$taxonomies      = array() === $settings->market_page_taxonomies ? array() : array_values( array_intersect( $settings->market_page_taxonomies, self::offered( $settings ) ) );
			self::$taxonomies_from = $stored;
			self::$taxonomies_at   = $changes;
		}

		return self::$taxonomies;
	}

	/**
	 * Name terms this request is about to link or ask about, so the first
	 * question about one of them answers all with one query.
	 *
	 * @param array<mixed> $terms Terms; anything else is skipped.
	 */
	public static function note( array $terms ): void {
		self::note_ids( array_values( array_map( static fn ( mixed $term ): int => $term instanceof WP_Term ? (int) $term->term_id : 0, $terms ) ) );
	}

	/**
	 * The same for the terms a menu or navigation block links.
	 *
	 * @param int[] $term_ids Term IDs.
	 * @phpstan-param list<int> $term_ids
	 */
	public static function note_ids( array $term_ids ): void {
		$site = get_current_blog_id();

		foreach ( array() === self::taxonomies() ? array() : $term_ids as $term_id ) {
			if ( $term_id > 0 ) {
				self::$noted[ $site ][ $term_id ] = $term_id;
			}
		}
	}

	/**
	 * Name the posts of a listing, whose terms the page usually links. Their
	 * terms are read from WordPress's cache when the first question comes;
	 * WordPress has not loaded them yet when it finds the posts.
	 *
	 * @param WP_Post[] $posts Posts.
	 * @phpstan-param list<WP_Post> $posts
	 */
	public static function note_posts( array $posts ): void {
		$site = get_current_blog_id();

		foreach ( array() === self::taxonomies() ? array() : $posts as $post ) {
			self::$noted_posts[ $site ][ (int) $post->ID ] = (int) $post->ID;
		}
	}

	/**
	 * Put the condition that a term itself holds a post its archive lists in
	 * a market language into a query that loads linked terms with their
	 * groups, where it selects a null with the comment
	 * `sitechorus_term_lists`. The query stays as it is for a language that
	 * shows no archives of others. `remember_group()` takes what it finds.
	 *
	 * @param string       $sql          Query, its values prepared.
	 * @param string       $taxonomy     Alias of the loaded terms in the term taxonomy table.
	 * @param string       $language     Column or expression of their languages.
	 * @param Edition|null $market       Language of the request.
	 * @param bool         $hides_hidden Whether hidden languages are skipped.
	 * @return string
	 */
	public static function select_in( string $sql, string $taxonomy, string $language, ?Edition $market, bool $hides_hidden ): string {
		return str_replace( self::COLUMN, self::column( $taxonomy, $language, $market, $hides_hidden ) ?? self::COLUMN, $sql );
	}

	/**
	 * A part for the keys of cached lookups that `select_in()` changes. Empty
	 * where it changes nothing.
	 *
	 * @param Edition|null $market       Language of the request.
	 * @param bool         $hides_hidden Whether hidden languages are skipped.
	 * @return string
	 */
	public static function cache_key( ?Edition $market, bool $hides_hidden ): string {
		$column = self::column( 'tt', 'language', $market, $hides_hidden );

		return null === $column ? '' : ':' . substr( md5( $column ), 0, 12 );
	}

	/**
	 * Remember a term's group that another lookup loaded with what the rule
	 * reads (each member's language, the languages with another term at its
	 * path and what `select_in()` found), so asking about any of its members
	 * makes no query. Menus and navigation blocks hand over the groups of
	 * the terms they link. Only where nothing but a child term can hold a
	 * post is the database asked when the question comes.
	 *
	 * @param array[] $members      Every member of the group.
	 * @phpstan-param list<array{id:int,edition:string,role:string,same_path:list<string>,lists:bool|null}> $members
	 * @param string  $taxonomy     Taxonomy.
	 * @param Edition $market       Language that shows market pages.
	 * @param bool    $hides_hidden Whether hidden languages are skipped.
	 */
	public static function remember_group( array $members, string $taxonomy, Edition $market, bool $hides_hidden ): void {
		if ( array() === $members || ! in_array( $taxonomy, self::taxonomies(), true ) ) {
			return;
		}

		$site  = get_current_blog_id();
		$ids   = array_column( $members, 'id' );
		$lists = array_column( $members, 'lists' );
		$group = array_map(
			static fn ( array $member ): array => array(
				'id'               => $member['id'],
				'edition'          => $member['edition'],
				'role'             => $member['role'],
				'status'           => null,
				'own'              => null,
				'term_taxonomy_id' => 0,
				'parent'           => 0,
				'marks'            => array(),
				'same_path'        => $member['same_path'],
			),
			$members
		);

		self::$groups[ $site ] = array_fill_keys( $ids, $group ) + ( self::$groups[ $site ] ?? array() );

		if ( in_array( null, $lists, true ) ) {
			return;
		}

		$listed   = in_array( true, $lists, true );
		$editions = MarketPages::lookup_order( $market, EditionUrls::current()->document(), $hides_hidden );

		if ( $listed || array() === array_diff( self::family( $group, $editions, $taxonomy ), $ids ) ) {
			self::$lists[ self::scope( $market, $hides_hidden ) ][ min( $ids ) ] = $listed;
		}
	}

	/**
	 * The term whose archive a market language shows for a term's group, or
	 * null when it shows none. The term may be any member.
	 *
	 * @param WP_Term   $term         Term.
	 * @param Edition   $market       Market language.
	 * @param bool|null $hides_hidden Whether hidden languages are skipped; the viewer's view by default.
	 * @return WP_Term|null
	 */
	public function shown( WP_Term $term, Edition $market, ?bool $hides_hidden = null ): ?WP_Term {
		$document     = EditionUrls::current()->document();
		$hides_hidden = $hides_hidden ?? RequestContext::hides_hidden_editions();

		if ( ! MarketPages::uses_market_pages( $market, $document ) || ( $hides_hidden && ! $market->is_live() ) || ! in_array( $term->taxonomy, self::taxonomies(), true ) ) {
			return null;
		}

		$answer = $this->answer( $term, $market, $document, $hides_hidden );
		$shown  = self::SHOWN === $answer['why'] ? get_term( $answer['term'] ) : null;

		return $shown instanceof WP_Term ? $shown : null;
	}

	/**
	 * Whether a term's own archive is shown in a market language.
	 *
	 * @param WP_Term   $term         Term.
	 * @param Edition   $market       Market language.
	 * @param bool|null $hides_hidden Whether hidden languages are skipped; the viewer's view by default.
	 * @return bool
	 */
	public function is_shown( WP_Term $term, Edition $market, ?bool $hides_hidden = null ): bool {
		return $this->shown( $term, $market, $hides_hidden )?->term_id === $term->term_id;
	}

	/**
	 * The term visitors of a market language get in place of one whose
	 * archive it showed before: its own version, else the one of a nearer
	 * language it shows now (`MarketPages::shown_instead_of()` for posts).
	 *
	 * @param WP_Term $term   Term found at the market address.
	 * @param Edition $market Market language.
	 * @return WP_Term|null
	 */
	public function shown_instead_of( WP_Term $term, Edition $market ): ?WP_Term {
		$document = EditionUrls::current()->document();

		if ( ! MarketPages::uses_market_pages( $market, $document ) || ! in_array( $term->taxonomy, self::taxonomies(), true ) ) {
			return null;
		}

		$stand_ins = MarketPages::stand_ins( $market, $document, RequestContext::hides_hidden_editions() );
		$own       = null;
		$lent      = false;

		foreach ( $this->members_of( $term, $document ) as $member ) {
			$own  = $member['edition'] === $market->id ? $member['id'] : $own;
			$lent = $lent || ( (int) $term->term_id === $member['id'] && in_array( $member['edition'], $stand_ins, true ) );
		}

		$instead = match ( true ) {
			! $lent       => null,
			null !== $own => get_term( $own ),
			default       => $this->shown( $term, $market ),
		};

		return $instead instanceof WP_Term && $instead->term_id !== $term->term_id ? $instead : null;
	}

	/**
	 * The market languages a term's group is shown in, with the term whose
	 * archive each one shows, for its alternates.
	 *
	 * @param WP_Term $term         Any member of the group.
	 * @param bool    $hides_hidden Whether hidden languages are skipped.
	 * @return array<string,WP_Term> Shown term by market language ID.
	 */
	public function markets_of( WP_Term $term, bool $hides_hidden ): array {
		$document = EditionUrls::current()->document();
		$shown    = array();

		foreach ( array() === self::taxonomies() ? array() : MarketPages::markets( $document ) as $market ) {
			$member = $this->shown( $term, $market, $hides_hidden );

			if ( null !== $member ) {
				$shown[ $market->id ] = $member;
			}
		}

		return $shown;
	}

	/**
	 * Whether the archive of a term's group lists a post in a market
	 * language: one of the language's own, or one it shows as a market page.
	 * For the language's own terms of every taxonomy, whose own counts know
	 * only its own posts, and for terms of the languages it shows pages from.
	 * The terms this request named before are answered with it.
	 *
	 * @param WP_Term   $term         Any member of the group.
	 * @param Edition   $market       Market language.
	 * @param bool|null $hides_hidden Whether hidden languages are skipped; the viewer's view by default.
	 * @return bool
	 */
	public function lists_something( WP_Term $term, Edition $market, ?bool $hides_hidden = null ): bool {
		$document     = EditionUrls::current()->document();
		$hides_hidden = $hides_hidden ?? RequestContext::hides_hidden_editions();
		$scope        = self::scope( $market, $hides_hidden );
		$group        = self::group_of( $this->members_of( $term, $document ), $term );

		if ( ! isset( self::$lists[ $scope ][ $group ] ) ) {
			$this->prime( array_merge( array( $term ), self::noted_terms( ( new TranslatableTypes() )->taxonomies(), array() ) ), $market, $hides_hidden );
		}

		return self::$lists[ $scope ][ $group ] ?? false;
	}

	/**
	 * Work out whether the archives of many terms list something in a market
	 * language, with one query for their groups and one for their posts, so
	 * `lists_something()` answers each of them without another.
	 *
	 * @param WP_Term[] $terms        Terms.
	 * @phpstan-param list<WP_Term> $terms
	 * @param Edition   $market       Market language.
	 * @param bool      $hides_hidden Whether hidden languages are skipped.
	 */
	public function prime( array $terms, Edition $market, bool $hides_hidden ): void {
		$document = EditionUrls::current()->document();
		$ask      = array();

		self::load_groups( array_map( static fn ( WP_Term $term ): int => (int) $term->term_id, $terms ) );

		foreach ( $terms as $term ) {
			$members = $this->members_of( $term, $document );

			$ask[ self::group_of( $members, $term ) ] ??= array( $term->taxonomy, $members );
		}

		$this->lists( $ask, $market, $document, $hides_hidden );
	}

	/**
	 * Where an original or unlinked term without a version in a market
	 * language stands there: `market_page` when its archive is shown,
	 * `market` when it is not, or null when markets have nothing to say (the
	 * language shows no market pages). Public view; the market's own
	 * visibility does not matter (`MarketPages::standing()`).
	 *
	 * @param WP_Term          $original Original or unlinked term.
	 * @param Edition          $market   Language.
	 * @param EditionsDocument $document Editions.
	 * @return string|null
	 */
	public function standing( WP_Term $original, Edition $market, EditionsDocument $document ): ?string {
		if ( ! MarketPages::uses_market_pages( $market, $document ) || array() === MarketPages::stand_ins( $market, $document, true ) ) {
			return null;
		}

		return null === $this->reason( $original, $market, $document ) ? TranslationState::STATUS_MARKET_PAGE : MarketPages::BY_MARKET;
	}

	/**
	 * Why a market language does not show the archive of an original or
	 * unlinked term without a version there, one of `MarketReasons::ALL`.
	 * Null when it shows it, or shows no market pages.
	 *
	 * @param WP_Term          $original Original or unlinked term.
	 * @param Edition          $market   Language.
	 * @param EditionsDocument $document Editions.
	 * @return string|null
	 */
	public function reason( WP_Term $original, Edition $market, EditionsDocument $document ): ?string {
		if ( ! MarketPages::uses_market_pages( $market, $document ) || array() === MarketPages::stand_ins( $market, $document, true ) ) {
			return null;
		}

		if ( ! in_array( $original->taxonomy, self::taxonomies(), true ) ) {
			return MarketReasons::TYPE;
		}

		$why = $this->answer( $original, $market, $document, true )['why'];

		return self::SHOWN === $why || self::OWN === $why ? null : $why;
	}

	/**
	 * The term whose archive a market language would show if another term did
	 * not have its address there, with the languages that address reaches
	 * before it, nearest first (`MarketPages::kept_out()` for posts). Null
	 * where no address is in the way.
	 *
	 * @param WP_Term          $original Original or unlinked term.
	 * @param Edition          $market   Language.
	 * @param EditionsDocument $document Editions.
	 * @return array{id:int,before:list<string>}|null
	 */
	public function kept_out( WP_Term $original, Edition $market, EditionsDocument $document ): ?array {
		if ( MarketReasons::ADDRESS !== $this->reason( $original, $market, $document ) ) {
			return null;
		}

		$term   = $this->answer( $original, $market, $document, true )['term'];
		$member = array_column( $this->members_of( $original, $document ), 'edition', 'id' );

		return array(
			'id'     => $term,
			'before' => MarketPages::reached_before( $member[ $term ] ?? '', $market->id, MarketPages::stand_ins( $market, $document, true ) ),
		);
	}

	/**
	 * Where a market language shows the archive of an original or unlinked
	 * term's group: the market address of the term it shows there, also in a
	 * hidden language. Null where it shows none.
	 *
	 * @param WP_Term $original Original or unlinked term.
	 * @param Edition $market   Language.
	 * @return string|null
	 */
	public function market_address( WP_Term $original, Edition $market ): ?string {
		$urls     = EditionUrls::current();
		$document = $urls->document();

		if ( TranslationState::STATUS_MARKET_PAGE !== $this->standing( $original, $market, $document ) ) {
			return null;
		}

		$term = get_term( $this->answer( $original, $market, $document, true )['term'] );

		return $term instanceof WP_Term ? $urls->term_in( $term, $market ) : null;
	}

	/**
	 * The SQL condition on a term (joined with its index row, which may be
	 * missing) that a market language's sitemap lists its archive: an
	 * archive that lists something in the market, of one of its own terms or
	 * of a term it shows from another language. Public view.
	 *
	 * @param Edition          $market      Market language.
	 * @param EditionsDocument $document    Editions.
	 * @param string           $term        Reference of the terms table.
	 * @param string           $taxonomy    Reference of the term taxonomy table.
	 * @param string           $alias       Alias of the joined index table.
	 * @param string[]         $taxonomies  Translated taxonomies the sitemap lists.
	 * @phpstan-param list<string> $taxonomies
	 * @param bool             $with_own    Whether the market's own terms are listed too.
	 * @return string
	 */
	public static function sitemap_condition( Edition $market, EditionsDocument $document, string $term, string $taxonomy, string $alias, array $taxonomies, bool $with_own = true ): string {
		global $wpdb;

		$index     = (string) $wpdb->prepare( '%i', ( new IndexTable() )->name() );
		$chosen    = array_values( array_intersect( $taxonomies, self::taxonomies() ) );
		$preceding = array( $market->id );
		$cases     = array();

		foreach ( array() === $chosen ? array() : MarketPages::stand_ins( $market, $document, true ) as $stand_in ) {
			$cases[]     = '(' . self::is_in( array( $stand_in ), "{$alias}.edition", $document )
				. " AND (COALESCE({$alias}.group_id, '') = '' OR NOT EXISTS (SELECT 1 FROM {$index} AS sitechorus_tn WHERE sitechorus_tn.object_type = 'term' AND sitechorus_tn.group_id = {$alias}.group_id AND sitechorus_tn.edition IN (" . self::quoted( $preceding ) . '))) AND '
				. SamePath::term_is_free( $preceding, $term, $taxonomy ) . ')';
			$preceding[] = $stand_in;
		}

		$parts = $with_own ? array( self::is_in( array( $market->id ), "{$alias}.edition", $document ) ) : array();

		if ( array() !== $cases ) {
			$parts[] = "({$taxonomy}.taxonomy IN (" . self::quoted( $chosen ) . ') AND (' . implode( ' OR ', $cases ) . '))';
		}

		return array() === $parts ? '(1 = 0)' : '((' . implode( ' OR ', $parts ) . ') AND ' . self::lists_condition( $market, $document, $taxonomy, $alias, $with_own ? $taxonomies : $chosen ) . ')';
	}

	/**
	 * The SQL condition on an original or unlinked term (joined with its
	 * index row, which may be missing) that a market language without a term
	 * of its group shows an archive for it. For the statuses of `GET
	 * /content` and the counts, in the public view.
	 *
	 * @param Edition          $market   Market language.
	 * @param EditionsDocument $document Editions.
	 * @param string           $term     Reference of the terms table.
	 * @param string           $taxonomy Reference of the term taxonomy table.
	 * @param string           $alias    Alias of the joined index table.
	 * @return string|null Null when the language shows no term archives.
	 */
	public static function status_condition( Edition $market, EditionsDocument $document, string $term, string $taxonomy, string $alias ): ?string {
		global $wpdb;

		$taxonomies = self::taxonomies();
		$stand_ins  = MarketPages::uses_market_pages( $market, $document ) && array() !== $taxonomies ? MarketPages::stand_ins( $market, $document, true ) : array();

		if ( array() === $stand_ins ) {
			return null;
		}

		$index     = (string) $wpdb->prepare( '%i', ( new IndexTable() )->name() );
		$preceding = array( $market->id );
		$cases     = array();

		foreach ( $stand_ins as $stand_in ) {
			$nearer  = array_slice( $preceding, 1 );
			$cases[] = "(COALESCE({$alias}.group_id, '') = '' AND " . self::is_in( array( $stand_in ), "{$alias}.edition", $document ) . ' AND ' . SamePath::term_is_free( $preceding, $term, $taxonomy ) . ')';
			$cases[] = "({$alias}.group_id <> '' AND EXISTS (SELECT 1 FROM {$index} AS sitechorus_ts INNER JOIN {$wpdb->term_taxonomy} AS sitechorus_tst ON sitechorus_tst.term_id = sitechorus_ts.object_id INNER JOIN {$wpdb->terms} AS sitechorus_tsn ON sitechorus_tsn.term_id = sitechorus_ts.object_id WHERE sitechorus_ts.object_type = 'term' AND sitechorus_ts.group_id = {$alias}.group_id AND sitechorus_ts.edition = " . self::quoted( array( $stand_in ) ) . ' AND ' . SamePath::term_is_free( $preceding, 'sitechorus_tsn', 'sitechorus_tst' ) . ')'
				. ( array() === $nearer ? '' : " AND NOT EXISTS (SELECT 1 FROM {$index} AS sitechorus_tn WHERE sitechorus_tn.object_type = 'term' AND sitechorus_tn.group_id = {$alias}.group_id AND sitechorus_tn.edition IN (" . self::quoted( $nearer ) . '))' ) . ')';

			$preceding[] = $stand_in;
		}

		return "({$taxonomy}.taxonomy IN (" . self::quoted( $taxonomies ) . ')'
			// Terms without a group share the empty one, which must never be looked up.
			. " AND (COALESCE({$alias}.group_id, '') = '' OR NOT EXISTS (SELECT 1 FROM {$index} AS sitechorus_tm WHERE sitechorus_tm.object_type = 'term' AND sitechorus_tm.group_id = {$alias}.group_id AND sitechorus_tm.edition = " . self::quoted( array( $market->id ) ) . '))'
			. ' AND (' . implode( ' OR ', $cases ) . ') AND ' . self::lists_condition( $market, $document, $taxonomy, $alias, $taxonomies ) . ')';
	}

	/**
	 * The originals and unlinked terms whose archives a market language
	 * shows, for counts over the whole site: one query, in the public view.
	 *
	 * @param Edition          $market   Market language.
	 * @param EditionsDocument $document Editions.
	 * @return array<int,true> By term ID.
	 */
	public static function counted( Edition $market, EditionsDocument $document ): array {
		global $wpdb;

		$condition = IndexTable::is_ready() ? self::status_condition( $market, $document, 't', 'tt', 'sitechorus_ti' ) : null;

		if ( null === $condition ) {
			return array();
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Read for a count, as the other counts are. The condition holds no placeholders, only prepared parts and the conditions of EditionSelection and FallbackSelection; the cast lets Plugin Check's scan see that, it cannot follow it.
		$sql = $wpdb->prepare(
			"SELECT tt.term_id FROM %i AS tt INNER JOIN %i AS t ON t.term_id = tt.term_id LEFT JOIN %i AS sitechorus_ti ON sitechorus_ti.object_type = 'term' AND sitechorus_ti.object_id = tt.term_id WHERE (COALESCE(sitechorus_ti.role, '') = %s OR COALESCE(sitechorus_ti.group_id, '') = '') AND ",
			$wpdb->term_taxonomy,
			$wpdb->terms,
			( new IndexTable() )->name(),
			GroupMeta::ROLE_ORIGINAL
		);
		$ids = $wpdb->get_col( (string) ( $sql . $condition ) );
		// phpcs:enable

		return array_fill_keys( array_map( 'intval', is_array( $ids ) ? $ids : array() ), true );
	}

	/**
	 * The post types a term archive lists, as WordPress does for a query
	 * that names none: posts for categories and tags, else the searchable
	 * types of the taxonomy.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return list<string>
	 */
	private static function archive_types( string $taxonomy ): array {
		if ( in_array( $taxonomy, array( 'category', 'post_tag' ), true ) ) {
			return array( 'post' );
		}

		return array_values( array_filter( get_post_types( array( 'exclude_from_search' => false ) ), static fn ( string $type ): bool => is_object_in_taxonomy( $type, $taxonomy ) ) );
	}

	/**
	 * The answer for a term, with the answers for the terms this request
	 * named before.
	 *
	 * @param WP_Term          $term         Term of a chosen taxonomy.
	 * @param Edition          $market       Language that shows market pages.
	 * @param EditionsDocument $document     Editions.
	 * @param bool             $hides_hidden Whether hidden languages are skipped.
	 * @return Answer
	 */
	private function answer( WP_Term $term, Edition $market, EditionsDocument $document, bool $hides_hidden ): array {
		$scope = self::scope( $market, $hides_hidden );
		$id    = (int) $term->term_id;

		if ( isset( self::$answers[ $scope ][ $id ] ) ) {
			return self::$answers[ $scope ][ $id ];
		}

		$terms = array( $id => $term );
		$group = self::$groups[ get_current_blog_id() ][ $id ] ?? null;

		// What a menu's lookup handed over needs no query; a question that does takes the terms named before along.
		if ( null === $group || ! isset( self::$lists[ $scope ][ self::group_of( $group, $term ) ] ) ) {
			foreach ( self::noted_terms( self::taxonomies(), self::$answers[ $scope ] ?? array() ) as $noted ) {
				$terms[ (int) $noted->term_id ] = $noted;
			}
		}

		self::$answers[ $scope ] = $this->answers_for( $terms, $market, $document, $hides_hidden ) + ( self::$answers[ $scope ] ?? array() );

		return self::$answers[ $scope ][ $id ];
	}

	/**
	 * The answers for some terms, with one query for the groups nobody
	 * handed over and one for what the archives list that nobody asked about
	 * before.
	 *
	 * @param array<int,WP_Term> $terms        Terms of chosen taxonomies, by ID.
	 * @param Edition            $market       Language that shows market pages.
	 * @param EditionsDocument   $document     Editions.
	 * @param bool               $hides_hidden Whether hidden languages are skipped.
	 * @return array<int,Answer>
	 */
	private function answers_for( array $terms, Edition $market, EditionsDocument $document, bool $hides_hidden ): array {
		$stand_ins = MarketPages::stand_ins( $market, $document, $hides_hidden );
		$answers   = array();
		$ask       = array();
		$lent      = array();

		self::load_groups( array_keys( $terms ) );

		foreach ( $terms as $id => $term ) {
			$members = $this->members_of( $term, $document );
			$nearest = null;

			if ( null !== Counterparts::in_edition( $members, $market->id ) ) {
				$answers[ $id ] = array(
					'term' => 0,
					'why'  => self::OWN,
				);
				continue;
			}

			foreach ( $stand_ins as $stand_in ) {
				$nearest ??= Counterparts::in_edition( $members, $stand_in );
			}

			$taken          = null !== $nearest && array() !== array_intersect( MarketPages::reached_before( $nearest['edition'], $market->id, $stand_ins ), $nearest['same_path'] );
			$answers[ $id ] = array(
				'term' => null === $nearest ? 0 : $nearest['id'],
				'why'  => $taken ? MarketReasons::ADDRESS : MarketReasons::NOTHING,
			);

			if ( null !== $nearest && ! $taken ) {
				$group         = self::group_of( $members, $term );
				$ask[ $group ] = array( $term->taxonomy, $members );
				$lent[ $id ]   = array( $nearest['id'], $group );
			}
		}//end foreach

		$listed = $this->lists( $ask, $market, $document, $hides_hidden );

		foreach ( $lent as $id => list( $nearest, $group ) ) {
			$answers[ $id ] = array(
				'term' => $nearest,
				'why'  => $listed[ $group ] ?? false ? self::SHOWN : MarketReasons::NOTHING,
			);
		}

		return $answers;
	}

	/**
	 * Whether the archives of some groups list a post in a market language,
	 * with one query for those nobody asked about before.
	 *
	 * @param array<int,array{string,list<array<string,mixed>>}> $terms        Taxonomy and members by group (`group_of()`).
	 * @phpstan-param array<int,array{string,list<CounterpartMember>}> $terms
	 * @param Edition                                            $market       Market language.
	 * @param EditionsDocument                                   $document     Editions.
	 * @param bool                                               $hides_hidden Whether hidden languages are skipped.
	 * @return array<int,bool>
	 */
	private function lists( array $terms, Edition $market, EditionsDocument $document, bool $hides_hidden ): array {
		global $wpdb;

		$scope = self::scope( $market, $hides_hidden );
		$known = self::$lists[ $scope ] ?? array();
		$ask   = array_diff_key( $terms, $known );

		if ( array() !== $ask && IndexTable::is_ready() ) {
			$taxonomies = array_values( array_unique( array_column( $ask, 0 ) ) );
			sort( $taxonomies );

			$editions = MarketPages::lookup_order( $market, $document, $hides_hidden );
			$holds    = self::holds_post( $market, $document, $hides_hidden, $taxonomies, 'tt', 'sitechorus_ti.edition' );
			// The condition carries the chain, the chosen types, the taxonomies' types and the permalinks.
			$base   = 'market_term:' . md5( $holds ) . ':' . IndexTable::last_changed() . ':' . wp_cache_get_last_changed( 'posts' ) . ':' . wp_cache_get_last_changed( 'terms' ) . ':';
			$cached = wp_cache_get_multiple( array_map( static fn ( int $id ): string => $base . $id, array_keys( $ask ) ), IndexTable::CACHE_GROUP );
			$family = array();

			foreach ( $ask as $id => list( $taxonomy, $members ) ) {
				$answer = $cached[ $base . $id ] ?? false;

				if ( is_int( $answer ) ) {
					$known[ $id ] = 1 === $answer;
				} else {
					$family[ $id ] = self::family( $members, $editions, $taxonomy );
				}
			}

			$ids   = array_values( array_unique( array_merge( ...array_values( $family ) ) ) );
			$found = array();

			if ( array() !== $ids ) {
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared -- Cached above. The condition of `holds_post()` holds no placeholders, only prepared parts and the conditions of EditionSelection and FallbackSelection (the cast lets Plugin Check's scan see that, it cannot follow it).
				$sql   = $wpdb->prepare( "SELECT tt.term_id FROM %i AS tt LEFT JOIN %i AS sitechorus_ti ON sitechorus_ti.object_type = 'term' AND sitechorus_ti.object_id = tt.term_id WHERE tt.term_id IN (" . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') AND ', array_merge( array( $wpdb->term_taxonomy, ( new IndexTable() )->name() ), $ids ) );
				$found = $wpdb->get_col( (string) ( $sql . $holds ) );
				// phpcs:enable
			}

			$found = array_flip( array_map( 'intval', is_array( $found ) ? $found : array() ) );

			foreach ( $family as $id => $members ) {
				$known[ $id ] = array() !== array_intersect_key( array_flip( $members ), $found );
				wp_cache_set( $base . $id, $known[ $id ] ? 1 : 0, IndexTable::CACHE_GROUP );
			}
		}//end if

		self::$lists[ $scope ] = $known;

		$answers = array();

		foreach ( array_keys( $terms ) as $id ) {
			$answers[ $id ] = $known[ $id ] ?? false;
		}

		return $answers;
	}

	/**
	 * The terms an archive lists posts of: the group's members in some
	 * languages, with their child terms.
	 *
	 * @param array[]  $members  Group members.
	 * @phpstan-param list<CounterpartMember> $members
	 * @param string[] $editions Language IDs.
	 * @phpstan-param list<string> $editions
	 * @param string   $taxonomy Taxonomy.
	 * @return list<int>
	 */
	private static function family( array $members, array $editions, string $taxonomy ): array {
		$nested = is_taxonomy_hierarchical( $taxonomy );
		$ids    = array();

		foreach ( $members as $member ) {
			if ( ! in_array( $member['edition'], $editions, true ) ) {
				continue;
			}

			$children = $nested ? get_term_children( $member['id'], $taxonomy ) : array();
			$ids      = array_merge( $ids, array( $member['id'] ), is_array( $children ) ? array_map( 'intval', $children ) : array() );
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * The SQL condition that a term itself holds a post its archive lists in
	 * a market language: published, of a type the taxonomy's archives list,
	 * and one of the language's own or shown there as a market page. The
	 * term belongs to the language or to one it shows pages from. Where the
	 * language shows no type of an archive from others, their terms are not
	 * looked into, however many posts they have.
	 *
	 * @param Edition          $market       Market language.
	 * @param EditionsDocument $document     Editions.
	 * @param bool             $hides_hidden Whether hidden languages are skipped.
	 * @param string[]         $taxonomies   Taxonomies asked about.
	 * @phpstan-param list<string> $taxonomies
	 * @param string           $taxonomy     Reference of the term taxonomy table.
	 * @param string           $language     Column or expression of the term's language; a missing one counts as the main language.
	 * @return string
	 */
	private static function holds_post( Edition $market, EditionsDocument $document, bool $hides_hidden, array $taxonomies, string $taxonomy, string $language ): string {
		global $wpdb;

		$index      = esc_sql( ( new IndexTable() )->name() );
		$table      = (string) $wpdb->prepare( '%i', ( new IndexTable() )->name() );
		$selection  = FallbackSelection::for_edition( $market, $document, $hides_hidden );
		$listed     = null === $selection
			? self::is_in( array( $market->id ), 'sitechorus_tx.edition', $document )
			: $selection->condition( 'sitechorus_tx', $index, $wpdb->posts, $document, 'sitechorus_tp' );
		$translated = ( new TranslatableTypes() )->post_types();
		$stand_ins  = MarketPages::stand_ins( $market, $document, $hides_hidden );
		$by_types   = array();
		$lending    = array();

		foreach ( $taxonomies as $name ) {
			$types = self::archive_types( $name );

			if ( array() === $types ) {
				continue;
			}

			$by_types[ self::quoted( $types ) ][] = $name;

			// Content that has no language is listed everywhere.
			if ( array() !== array_intersect( $types, $selection->types ?? array() ) || array() !== array_diff( $types, $translated ) ) {
				$lending[] = $name;
			}
		}

		if ( array() === $by_types ) {
			return '(1 = 0)';
		}

		$kinds = array();

		foreach ( $by_types as $types => $names ) {
			$kinds[] = "({$taxonomy}.taxonomy IN (" . self::quoted( $names ) . ") AND sitechorus_tp.post_type IN ({$types}))";
		}

		$holders = self::is_in( array( $market->id ), $language, $document );

		if ( array() !== $lending && array() !== $stand_ins ) {
			$holders = "({$holders} OR ({$taxonomy}.taxonomy IN (" . self::quoted( $lending ) . ') AND ' . self::is_in( $stand_ins, $language, $document ) . '))';
		}

		// Read as a value, so the database stops at the first such post: MariaDB reads every post of the term for an EXISTS.
		return "({$holders} AND (SELECT 1 FROM {$wpdb->term_relationships} AS sitechorus_tr INNER JOIN {$wpdb->posts} AS sitechorus_tp ON sitechorus_tp.ID = sitechorus_tr.object_id LEFT JOIN {$table} AS sitechorus_tx ON (sitechorus_tx.object_type = 'post' AND sitechorus_tx.object_id = sitechorus_tp.ID)"
			. " WHERE sitechorus_tr.term_taxonomy_id = {$taxonomy}.term_taxonomy_id AND sitechorus_tp.post_status = 'publish' AND (" . implode( ' OR ', $kinds ) . ')'
			. ' AND (' . ( array() === $translated ? '1 = 1' : 'sitechorus_tp.post_type NOT IN (' . self::quoted( $translated ) . ") OR {$listed}" ) . ') LIMIT 1) IS NOT NULL)';
	}

	/**
	 * The SQL condition that a term's archive lists something in a market
	 * language: the term or its group is among those the database gathers
	 * once for the query, which hold a post themselves or in a child term.
	 *
	 * @param Edition          $market     Market language.
	 * @param EditionsDocument $document   Editions.
	 * @param string           $taxonomy   Reference of the term taxonomy table.
	 * @param string           $alias      Alias of the joined index table.
	 * @param string[]         $taxonomies Taxonomies of the listed terms.
	 * @phpstan-param list<string> $taxonomies
	 * @return string
	 */
	private static function lists_condition( Edition $market, EditionsDocument $document, string $taxonomy, string $alias, array $taxonomies ): string {
		global $wpdb;

		$index    = (string) $wpdb->prepare( '%i', ( new IndexTable() )->name() );
		$editions = MarketPages::lookup_order( $market, $document, true );
		$holds    = self::holds_post( $market, $document, true, $taxonomies, 'sitechorus_l0', 'sitechorus_lh.edition' );
		$from     = "{$wpdb->term_taxonomy} AS sitechorus_l0 LEFT JOIN {$index} AS sitechorus_lh ON (sitechorus_lh.object_type = 'term' AND sitechorus_lh.object_id = sitechorus_l0.term_id)";
		$where    = 'sitechorus_l0.taxonomy IN (' . self::quoted( $taxonomies ) . ") AND {$holds}";
		$selects  = array( 'SELECT DISTINCT ' . self::group_key( 'sitechorus_l0', 'sitechorus_lh' ) . " AS sitechorus_key FROM {$from} WHERE {$where}" );

		for ( $level = 1, $levels = self::levels( $taxonomies ); $level <= $levels; ++$level ) {
			$child  = 'sitechorus_l' . ( $level - 1 );
			$parent = 'sitechorus_l' . $level;
			$from  .= " INNER JOIN {$wpdb->term_taxonomy} AS {$parent} ON ({$parent}.term_id = {$child}.parent AND {$parent}.taxonomy = {$child}.taxonomy)";

			$selects[] = 'SELECT DISTINCT ' . self::group_key( $parent, 'sitechorus_lp' ) . " FROM {$from} LEFT JOIN {$index} AS sitechorus_lp ON (sitechorus_lp.object_type = 'term' AND sitechorus_lp.object_id = {$parent}.term_id) WHERE {$where} AND " . self::is_in( $editions, 'sitechorus_lp.edition', $document );
		}

		return self::group_key( $taxonomy, $alias ) . ' IN (SELECT * FROM (' . implode( ' UNION ', $selects ) . ' ' . self::GATHERED . ') AS sitechorus_lg)';
	}

	/**
	 * SQL of what the terms of a group have in common: the group, or the
	 * term itself when it has none.
	 *
	 * @param string $taxonomy Reference of the term taxonomy table.
	 * @param string $alias    Alias of the joined index table.
	 * @return string
	 */
	private static function group_key( string $taxonomy, string $alias ): string {
		return "IF(COALESCE({$alias}.group_id, '') = '', CONCAT('#', {$taxonomy}.term_id), {$alias}.group_id)";
	}

	/**
	 * How many levels of child terms the hierarchical ones of some
	 * taxonomies have, from WordPress's stored hierarchy.
	 *
	 * @param string[] $taxonomies Taxonomies.
	 * @phpstan-param list<string> $taxonomies
	 * @return int
	 */
	private static function levels( array $taxonomies ): int {
		$deepest = 0;

		foreach ( array_filter( $taxonomies, 'is_taxonomy_hierarchical' ) as $taxonomy ) {
			$children = _get_term_hierarchy( $taxonomy );
			$level    = array_diff( array_keys( $children ), array_merge( array(), ...array_values( $children ) ) );

			for ( $depth = 0; array() !== $level && $depth <= self::LEVELS; ++$depth ) {
				$deepest = max( $deepest, $depth );
				$level   = array_merge( array(), ...array_map( static fn ( int|string $id ): array => $children[ $id ] ?? array(), array_values( $level ) ) );
			}
		}

		return min( $deepest, self::LEVELS );
	}

	/**
	 * SQL condition that an object is in one of some languages; a missing
	 * one counts as the main language.
	 *
	 * @param string[]         $editions Language IDs.
	 * @phpstan-param list<string> $editions
	 * @param string           $language Column or expression of the object's language.
	 * @param EditionsDocument $document Editions.
	 * @return string
	 */
	private static function is_in( array $editions, string $language, EditionsDocument $document ): string {
		return ( new EditionSelection( $editions ) )->condition( $language, $document ) ?? '1 = 1';
	}

	/**
	 * Values for an IN list, prepared with one placeholder each; empty when
	 * there are none.
	 *
	 * @param string[] $values Language IDs, types or taxonomies.
	 * @phpstan-param list<string> $values
	 * @return string
	 */
	private static function quoted( array $values ): string {
		global $wpdb;

		return array() === $values ? '' : (string) $wpdb->prepare( implode( ', ', array_fill( 0, count( $values ), '%s' ) ), ...array_values( $values ) );
	}

	/**
	 * The condition `select_in()` selects, or null for a language that shows
	 * no archives of others.
	 *
	 * @param string       $taxonomy     Alias of the loaded terms in the term taxonomy table.
	 * @param string       $language     Column or expression of their languages.
	 * @param Edition|null $market       Language of the request.
	 * @param bool         $hides_hidden Whether hidden languages are skipped.
	 * @return string|null
	 */
	private static function column( string $taxonomy, string $language, ?Edition $market, bool $hides_hidden ): ?string {
		$document = EditionUrls::current()->document();

		if ( null === $market || ! MarketPages::uses_market_pages( $market, $document ) || array() === self::taxonomies() || array() === MarketPages::stand_ins( $market, $document, $hides_hidden ) ) {
			return null;
		}

		return self::holds_post( $market, $document, $hides_hidden, self::taxonomies(), $taxonomy, $language );
	}

	/**
	 * The noted terms of some taxonomies that have no answer yet, with the
	 * terms of the noted posts as far as WordPress has loaded them.
	 *
	 * @param string[]         $taxonomies Taxonomies.
	 * @phpstan-param list<string> $taxonomies
	 * @param array<int,mixed> $answered   What is answered, by term ID.
	 * @return list<WP_Term>
	 */
	private static function noted_terms( array $taxonomies, array $answered ): array {
		$site  = get_current_blog_id();
		$ids   = self::$noted[ $site ] ?? array();
		$posts = array_values( self::$noted_posts[ $site ] ?? array() );

		foreach ( array() === $posts ? array() : $taxonomies as $taxonomy ) {
			foreach ( wp_cache_get_multiple( $posts, $taxonomy . '_relationships' ) as $term_ids ) {
				foreach ( is_array( $term_ids ) ? $term_ids : array() as $term_id ) {
					// Older WordPress versions kept whole terms there.
					$id = is_object( $term_id ) ? (int) ( $term_id->term_id ?? 0 ) : (int) $term_id;

					if ( $id > 0 ) {
						$ids[ $id ] = $id;
					}
				}
			}
		}

		$ids = array_values( array_diff_key( $ids, $answered ) );

		if ( array() === $ids ) {
			return array();
		}

		_prime_term_caches( $ids, false );

		return array_values( array_filter( array_map( 'get_term', $ids ), static fn ( mixed $term ): bool => $term instanceof WP_Term && in_array( $term->taxonomy, $taxonomies, true ) ) );
	}

	/**
	 * Load the groups of some terms with one query, without those another
	 * lookup handed over.
	 *
	 * @param int[] $term_ids Term IDs.
	 * @phpstan-param list<int> $term_ids
	 */
	private static function load_groups( array $term_ids ): void {
		$missing = array_diff( $term_ids, array_keys( self::$groups[ get_current_blog_id() ] ?? array() ) );

		( new Counterparts() )->of( array_map( static fn ( int $id ): ObjectRef => ObjectRef::term( $id ), array_values( $missing ) ) );
	}

	/**
	 * The members of a term's group, or the term alone when it has no index
	 * row (the main language, no group).
	 *
	 * @param WP_Term          $term     Term.
	 * @param EditionsDocument $document Editions.
	 * @return list<CounterpartMember>
	 */
	private function members_of( WP_Term $term, EditionsDocument $document ): array {
		$members = self::$groups[ get_current_blog_id() ][ (int) $term->term_id ] ?? ( new Counterparts() )->members( ObjectRef::term( (int) $term->term_id ) );

		if ( array() !== $members || ! IndexTable::is_ready() ) {
			return $members;
		}

		return array(
			array(
				'id'               => (int) $term->term_id,
				'edition'          => $document->main()->id,
				'role'             => '',
				'status'           => null,
				'own'              => null,
				'term_taxonomy_id' => (int) $term->term_taxonomy_id,
				'parent'           => (int) $term->parent,
				'marks'            => array(),
				'same_path'        => SamePath::of_term( $term ),
			),
		);
	}

	/**
	 * What stands for a term's group: its oldest member. A market's answer
	 * about what their archives list is the same for every member.
	 *
	 * @param array[] $members Group members.
	 * @phpstan-param list<CounterpartMember> $members
	 * @param WP_Term $term    The term asked about.
	 * @return int
	 */
	private static function group_of( array $members, WP_Term $term ): int {
		return array() === $members ? (int) $term->term_id : min( array_column( $members, 'id' ) );
	}

	/**
	 * Key of what this request remembers for a market and a view.
	 *
	 * @param Edition $market       Market language.
	 * @param bool    $hides_hidden Whether hidden languages are skipped.
	 * @return string
	 */
	private static function scope( Edition $market, bool $hides_hidden ): string {
		return get_current_blog_id() . ':' . $market->id . ':' . ( $hides_hidden ? 1 : 0 );
	}
}
