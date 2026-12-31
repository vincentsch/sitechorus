<?php
/**
 * Market pages: chosen kinds of pages a market language shows from another
 * language of its own base language, at its own address.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Markets;

use SiteChorus\Admin\Labels;
use SiteChorus\Content\ContentObject;
use SiteChorus\Content\Counterparts;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\Member;
use SiteChorus\Content\Members;
use SiteChorus\Content\ObjectEditions;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Content\TranslationState;
use SiteChorus\Content\TrashedVersions;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionsDocument;
use SiteChorus\Editions\FallbackChain;
use SiteChorus\Query\EditionSelection;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Settings\Settings;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Storage\RecordsTable;
use SiteChorus\Support\ServiceError;
use WP_Post;

/**
 * The market-page rule, in PHP for single posts (`shown()`) and as one SQL
 * condition for listings, sitemaps and counts (`listing_condition()`,
 * `status_condition()`), so both answer the same cases.
 *
 * A post is shown in market language M as a market page when M has market
 * details, uses the content policy `market_pages` and is not the main
 * language; the post's type is one of `market_page_post_types`; its group
 * (or the post alone) has no published member in M (a draft does not
 * count); the group's original, or the unlinked post, is not left out of M
 * ("Leave out of …", the post meta `_sitechorus_not_in_market`) and does
 * not have the role `market_only`; the post is the nearest published member
 * along M's same-language chain (`FallbackChain::same_language()`),
 * skipping languages the viewer may not see; no other page answers at its
 * address in M, because M has a post of its own at the same path, or a
 * language nearer to it has one that is not kept only there (`SamePath`);
 * and the viewer may see M.
 *
 * Sites without a market language never get past the first check, which
 * reads only the editions document, so they make no query here. The rule
 * reads a post's group with each member's marks and the languages with
 * another post at its path from `Counterparts`; on a listing, `prime()`
 * loads the groups of the listed posts in one batch, and menus and
 * navigation blocks hand over the groups they already loaded
 * (`remember_group()`), so linking each post asks the database nothing
 * more. What it worked out is remembered per site for the request, until
 * a post is published, withdrawn, deleted or gets another path
 * (`MarketHooks`), or another language or group (`IndexTable::changed()`).
 *
 * @phpstan-type GroupMember array{id:int,edition:string,role:string,status:string|null,marks:list<string>,same_path:list<string>}
 */
final class MarketPages {

	/**
	 * The mark "Leave out of …": post meta, one row per language ID.
	 */
	public const MARK = GroupMeta::NOT_IN_MARKET;

	/**
	 * The role of a post kept only in its own language: it is never shown as
	 * a market page elsewhere (`Content\PostRoles`).
	 */
	public const ROLE_MARKET_ONLY = GroupMeta::ROLE_MARKET_ONLY;

	/**
	 * Why an item is left untranslated in a market language: the language
	 * does not show it as a market page (`MarketReasons` says why).
	 */
	public const BY_MARKET = 'market';

	/**
	 * The rule's answer for a post that is shown, besides the reasons of
	 * `MarketReasons`.
	 */
	private const SHOWN = '';

	/**
	 * Alias of the meta table inside the conditions' subqueries.
	 */
	private const MARK_ALIAS = 'sitechorus_mk';

	/**
	 * Alias of the index table of the original inside the conditions' subqueries.
	 */
	private const ORIGINAL_ALIAS = 'sitechorus_mo';

	/**
	 * Shown members by site, post, market and view, for this request.
	 *
	 * @var array<string,int>
	 */
	private static array $memo = array();

	/**
	 * Every mark by site and post ID, once read in this request
	 * (`marks_of()`).
	 *
	 * @var array<int,array<int,list<string>>>
	 */
	private static array $all_marks = array();

	/**
	 * Groups other lookups already loaded in this request, by site and the
	 * ID of each post member (`remember_group()`).
	 *
	 * @var array<int,array<int,list<GroupMember>>>
	 */
	private static array $groups = array();

	/**
	 * The stored settings document the chosen types were read from.
	 *
	 * @var string|null
	 */
	private static ?string $types_from = null;

	/**
	 * How often post types were registered or unregistered when the chosen
	 * types were read. Types are translated by default, so the answer
	 * changes while plugins still register theirs.
	 *
	 * @var int
	 */
	private static int $types_at = 0;

	/**
	 * Chosen post types, read from `$types_from`.
	 *
	 * @var list<string>
	 */
	private static array $types = array();

	/**
	 * Forget what this request worked out.
	 */
	public static function forget(): void {
		self::$memo       = array();
		self::$all_marks  = array();
		self::$groups     = array();
		self::$types_from = null;
		self::$types      = array();
	}

	/**
	 * Remember a post's group that another lookup loaded with what the rule
	 * reads (each member's edition, status, role, marks and the languages
	 * with another post at its path), so asking the rule about any of its
	 * members makes no query. Menus and navigation blocks hand over the
	 * groups of the posts they link.
	 *
	 * @param array<int,array{id:int,edition:string,status:string|null,role:string,marks:list<string>,same_path:list<string>}> $members Every member of the group.
	 */
	public static function remember_group( array $members ): void {
		$site  = get_current_blog_id();
		$group = array();

		foreach ( $members as $member ) {
			$group[] = array(
				'id'        => $member['id'],
				'edition'   => $member['edition'],
				'role'      => $member['role'],
				'status'    => $member['status'],
				'marks'     => $member['marks'],
				'same_path' => $member['same_path'],
			);
		}

		foreach ( $group as $member ) {
			self::$groups[ $site ][ $member['id'] ] = $group;
		}
	}

	/**
	 * Whether a language shows market pages: it has market details, uses
	 * `market_pages` and is not the main language (which always behaves as
	 * `hide`).
	 *
	 * @param Edition          $edition  Language.
	 * @param EditionsDocument $document Editions.
	 * @return bool
	 */
	public static function uses_market_pages( Edition $edition, EditionsDocument $document ): bool {
		return 'market_pages' === $edition->content_policy && null !== $edition->market && ! $document->is_main( $edition->id );
	}

	/**
	 * The languages that show market pages, in display order.
	 *
	 * @param EditionsDocument $document Editions.
	 * @return list<Edition>
	 */
	public static function markets( EditionsDocument $document ): array {
		return array_values( array_filter( $document->all(), static fn ( Edition $edition ): bool => self::uses_market_pages( $edition, $document ) ) );
	}

	/**
	 * Whether any language has market details.
	 *
	 * @param EditionsDocument $document Editions.
	 * @return bool
	 */
	public static function site_has_markets( EditionsDocument $document ): bool {
		foreach ( $document->all() as $edition ) {
			if ( null !== $edition->market ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The post types shown as market pages: the chosen ones that are
	 * translated.
	 *
	 * @param Settings|null $settings Settings; the stored ones by default.
	 * @return list<string>
	 */
	public static function types( ?Settings $settings = null ): array {
		if ( null !== $settings ) {
			return array_values( array_intersect( $settings->market_page_post_types, ( new TranslatableTypes( null, $settings ) )->post_types() ) );
		}

		$stored = get_option( SettingsStore::OPTION, '' );
		$stored = is_string( $stored ) ? $stored : (string) wp_json_encode( $stored );
		// An SEO plugin can ask for the front page before other plugins have registered their post types.
		$changes = did_action( 'registered_post_type' ) + did_action( 'unregistered_post_type' );

		if ( self::$types_from !== $stored || self::$types_at !== $changes ) {
			$settings         = ( new SettingsStore() )->get();
			self::$types      = array() === $settings->market_page_post_types ? array() : self::types( $settings );
			self::$types_from = $stored;
			self::$types_at   = $changes;
		}

		return self::$types;
	}

	/**
	 * The languages whose posts a market language shows, nearest first: its
	 * same-language chain without the language itself.
	 *
	 * @param Edition          $market       Market language.
	 * @param EditionsDocument $document     Editions.
	 * @param bool             $hides_hidden Whether hidden languages are skipped.
	 * @return list<string>
	 */
	public static function stand_ins( Edition $market, EditionsDocument $document, bool $hides_hidden ): array {
		$chain = FallbackChain::same_language( FallbackChain::of( $market, $document, $hides_hidden ) );

		return array_values( array_map( static fn ( Edition $edition ): string => $edition->id, array_slice( $chain, 1 ) ) );
	}

	/**
	 * The languages a lookup by slug or path prefers, nearest first: the
	 * language asked for, then, when it shows market pages, the languages
	 * it shows them from. A slug is unique within a language only, so an
	 * English and a German page may share one, and only the German one can
	 * be a market page in German (Austria). Lookups of posts take one kept
	 * only in a language it shows pages from after those of all of them
	 * (`Routing\PagePaths`, `Query\QueryFilter`, `Routing\AddressResolver`).
	 *
	 * @param Edition          $edition      Language asked for.
	 * @param EditionsDocument $document     Editions.
	 * @param bool             $hides_hidden Whether hidden languages are skipped.
	 * @return list<string>
	 */
	public static function lookup_order( Edition $edition, EditionsDocument $document, bool $hides_hidden ): array {
		return array( $edition->id, ...( self::uses_market_pages( $edition, $document ) ? self::stand_ins( $edition, $document, $hides_hidden ) : array() ) );
	}

	/**
	 * The market languages a post is left out of.
	 *
	 * @param int $post_id Original or unlinked post.
	 * @return list<string>
	 */
	public static function marked( int $post_id ): array {
		$stored = get_post_meta( $post_id, self::MARK, false );

		return array_values( array_unique( array_filter( is_array( $stored ) ? array_map( 'strval', $stored ) : array(), static fn ( string $id ): bool => '' !== $id ) ) );
	}

	/**
	 * Move the marks of posts that joined a group to its original, which
	 * carries the marks of the whole group: a page left out of a market
	 * stays out once it is linked with its versions in other languages.
	 * Terms have no marks.
	 *
	 * @param ObjectRef   $original The group's original.
	 * @param ObjectRef[] $members  Its other members.
	 * @phpstan-param list<ObjectRef> $members
	 */
	public static function gather_marks( ObjectRef $original, array $members ): void {
		$markets = array();

		foreach ( $members as $member ) {
			$own = $member->is_post() ? self::marked( $member->id ) : array();

			if ( array() !== $own ) {
				$markets = array_merge( $markets, $own );
				delete_post_meta( $member->id, self::MARK );
			}
		}

		self::add_marks( array( $original ), $markets );
	}

	/**
	 * Give posts that shared a group the marks its original carried: those
	 * that leave it, and its next original. Taking a page out of its
	 * translations, or deleting their original, never shows it in a market
	 * it was left out of. Terms have no marks.
	 *
	 * @param ObjectRef[] $refs The leaving members and the original.
	 * @phpstan-param list<ObjectRef> $refs
	 */
	public static function share_marks( array $refs ): void {
		$markets = array();

		foreach ( $refs as $ref ) {
			$markets = array_merge( $markets, $ref->is_post() ? self::marked( $ref->id ) : array() );
		}

		self::add_marks( $refs, $markets );
	}

	/**
	 * Remove every mark of a deleted language, so a new language with the
	 * same ID starts without them.
	 *
	 * @param string $market Language ID.
	 */
	public static function forget_edition( string $market ): void {
		delete_metadata( 'post', 0, self::MARK, $market, true );
		self::forget();
	}

	/**
	 * Add the marks posts do not have yet.
	 *
	 * @param ObjectRef[] $refs    Posts; terms are skipped.
	 * @phpstan-param list<ObjectRef> $refs
	 * @param string[]    $markets Market language IDs.
	 * @phpstan-param list<string> $markets
	 */
	private static function add_marks( array $refs, array $markets ): void {
		if ( array() === $markets ) {
			return;
		}

		foreach ( $refs as $ref ) {
			foreach ( $ref->is_post() ? array_diff( array_unique( $markets ), self::marked( $ref->id ) ) : array() as $market ) {
				add_post_meta( $ref->id, self::MARK, $market );
			}
		}

		// The groups this request loaded carry the marks as they were.
		self::forget();
		Counterparts::forget();
	}

	/**
	 * Every mark of every post, in one query: market language IDs by post ID.
	 *
	 * @return array<int,list<string>>
	 */
	public static function marks(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One read of SiteChorus's own meta key, which is indexed.
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT post_id AS id, meta_value AS edition FROM %i WHERE meta_key = %s', $wpdb->postmeta, self::MARK ), ARRAY_A );
		$marks = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$marks[ (int) $row['id'] ][] = (string) $row['edition'];
		}

		return $marks;
	}

	/**
	 * The market languages a post is left out of, from every mark read once
	 * per request and kept in the object cache until posts or their meta
	 * change. Marks are few, so this one read replaces a meta query for each
	 * post the rule asks about.
	 *
	 * @param int $post_id Original or unlinked post.
	 * @return list<string>
	 */
	private static function marks_of( int $post_id ): array {
		$site = get_current_blog_id();

		if ( ! isset( self::$all_marks[ $site ] ) ) {
			$key    = 'market_marks:' . $site . ':' . wp_cache_get_last_changed( 'posts' );
			$cached = wp_cache_get( $key, IndexTable::CACHE_GROUP );

			if ( is_array( $cached ) ) {
				self::$all_marks[ $site ] = $cached;
			} else {
				self::$all_marks[ $site ] = self::marks();
				wp_cache_set( $key, self::$all_marks[ $site ], IndexTable::CACHE_GROUP );
			}
		}

		return array_values( array_unique( self::$all_marks[ $site ][ $post_id ] ?? array() ) );
	}

	/**
	 * The member of a post's group shown as a market page in a market
	 * language, or null when none is. The post may be any member.
	 *
	 * @param WP_Post   $post         Post.
	 * @param Edition   $market       Market language.
	 * @param bool|null $hides_hidden Whether hidden languages are skipped; the viewer's view by default.
	 * @return WP_Post|null
	 */
	public function shown( WP_Post $post, Edition $market, ?bool $hides_hidden = null ): ?WP_Post {
		$document     = EditionUrls::current()->document();
		$hides_hidden = $hides_hidden ?? RequestContext::hides_hidden_editions();

		if ( ! self::uses_market_pages( $market, $document ) || ( $hides_hidden && ! $market->is_live() ) || ! in_array( $post->post_type, self::types(), true ) ) {
			return null;
		}

		$key = get_current_blog_id() . ':' . $post->ID . ':' . $market->id . ':' . ( $hides_hidden ? 1 : 0 );

		if ( ! isset( self::$memo[ $key ] ) ) {
			$stand_ins          = self::stand_ins( $market, $document, $hides_hidden );
			$members            = array() === $stand_ins ? array() : $this->members_of( $post, $document );
			$nearest            = array() === $members || in_array( $market->id, self::anchor( $members )['marks'], true ) ? null : self::nearest( $members, $market->id, $stand_ins );
			self::$memo[ $key ] = null === $nearest || self::is_taken( $nearest, $market->id, $stand_ins ) ? 0 : $nearest['id'];
		}

		$shown = self::$memo[ $key ];

		return $shown > 0 ? get_post( $shown ) : null;
	}

	/**
	 * Whether a post is itself shown as a market page in a market language.
	 *
	 * @param WP_Post   $post         Post.
	 * @param Edition   $market       Market language.
	 * @param bool|null $hides_hidden Whether hidden languages are skipped; the viewer's view by default.
	 * @return bool
	 */
	public function is_shown( WP_Post $post, Edition $market, ?bool $hides_hidden = null ): bool {
		return $this->shown( $post, $market, $hides_hidden )?->ID === $post->ID;
	}

	/**
	 * The version visitors of a market language get in place of a post it
	 * showed before: its own published version, else the one of a nearer
	 * language it shows now. The post's market address leads there when that
	 * version answers at another one, because people and search engines know
	 * the address from when it showed the post. Null for a post the market
	 * never shows (a kind that is not chosen, or a language it shows
	 * nothing of), and where nothing took its place.
	 *
	 * @param WP_Post $post   Post found at the market address.
	 * @param Edition $market Market language.
	 * @return WP_Post|null
	 */
	public function shown_instead_of( WP_Post $post, Edition $market ): ?WP_Post {
		$document = EditionUrls::current()->document();

		if ( ! self::uses_market_pages( $market, $document ) || ! in_array( $post->post_type, self::types(), true ) ) {
			return null;
		}

		$stand_ins = self::stand_ins( $market, $document, RequestContext::hides_hidden_editions() );
		$own       = null;
		$lent      = false;

		foreach ( $this->members_of( $post, $document ) as $member ) {
			$own  = $member['edition'] === $market->id && 'publish' === $member['status'] ? $member['id'] : $own;
			$lent = $lent || ( (int) $post->ID === $member['id'] && in_array( $member['edition'], $stand_ins, true ) );
		}

		$instead = match ( true ) {
			! $lent       => null,
			null !== $own => get_post( $own ),
			default       => $this->shown( $post, $market ),
		};

		return $instead?->ID === $post->ID ? null : $instead;
	}

	/**
	 * The market languages a post's group is shown in, with the member
	 * shown there, for its alternates.
	 *
	 * @param WP_Post $post         Any member of the group.
	 * @param bool    $hides_hidden Whether hidden languages are skipped.
	 * @return array<string,WP_Post> Shown member by market language ID.
	 */
	public function markets_of( WP_Post $post, bool $hides_hidden ): array {
		$document = EditionUrls::current()->document();
		$shown    = array();

		foreach ( self::markets( $document ) as $market ) {
			$member = $this->shown( $post, $market, $hides_hidden );

			if ( null !== $member ) {
				$shown[ $market->id ] = $member;
			}
		}

		return $shown;
	}

	/**
	 * Load what the rule reads for many posts at once: their groups, with
	 * the members' marks, in one batch, so linking a listing asks the
	 * database nothing more per post. Does nothing on a site without market
	 * pages.
	 *
	 * @param WP_Post[] $posts Posts.
	 * @phpstan-param list<WP_Post> $posts
	 */
	public function prime( array $posts ): void {
		$document = EditionUrls::current()->document();
		$types    = array() === self::markets( $document ) ? array() : self::types();

		if ( array() === $types ) {
			return;
		}

		$refs = array();

		foreach ( $posts as $post ) {
			if ( in_array( $post->post_type, $types, true ) ) {
				$refs[] = ObjectRef::post( (int) $post->ID );
			}
		}

		if ( array() !== $refs ) {
			( new Counterparts() )->of( $refs );
		}
	}

	/**
	 * Where an original or unlinked post without a member in a market
	 * language stands there: `market_page` when it is shown, `market` when
	 * it is not (`reason()` says why), or null when markets have nothing to
	 * say (then it is missing, or left untranslated for its own reasons).
	 * Public view; the market's own visibility does not matter, so a hidden
	 * market language counts what it will show.
	 *
	 * @param WP_Post          $original Original or unlinked post.
	 * @param Edition          $market   Language.
	 * @param EditionsDocument $document Editions.
	 * @param bool|null        $left_out Whether it is left out of the market; read from its mark by default.
	 * @return string|null
	 */
	public function standing( WP_Post $original, Edition $market, EditionsDocument $document, ?bool $left_out = null ): ?string {
		return match ( $this->answer( $original, $market, $document, $left_out )['why'] ) {
			null        => null,
			self::SHOWN => TranslationState::STATUS_MARKET_PAGE,
			default     => self::BY_MARKET,
		};
	}

	/**
	 * Why a market language does not show an original or unlinked post
	 * without a member there, one of `MarketReasons::ALL`. Null when it
	 * shows it, or markets have nothing to say (`standing()`).
	 *
	 * @param WP_Post          $original Original or unlinked post.
	 * @param Edition          $market   Language.
	 * @param EditionsDocument $document Editions.
	 * @param bool|null        $left_out Whether it is left out of the market; read from its mark by default.
	 * @return string|null
	 */
	public function reason( WP_Post $original, Edition $market, EditionsDocument $document, ?bool $left_out = null ): ?string {
		$why = $this->answer( $original, $market, $document, $left_out )['why'];

		return self::SHOWN === $why ? null : $why;
	}

	/**
	 * The version a market language would show if another page did not have
	 * its address there, with the languages that address reaches before it,
	 * nearest first: one of them has that page (`MarketReasons::of()`). Null
	 * where no address is in the way.
	 *
	 * @param WP_Post          $original Original or unlinked post.
	 * @param Edition          $market   Language.
	 * @param EditionsDocument $document Editions.
	 * @return array{id:int,before:list<string>}|null
	 */
	public function kept_out( WP_Post $original, Edition $market, EditionsDocument $document ): ?array {
		$answer = $this->answer( $original, $market, $document, null );

		return MarketReasons::ADDRESS !== $answer['why'] || null === $answer['member'] ? null : array(
			'id'     => $answer['member']['id'],
			'before' => self::reached_before( $answer['member']['edition'], $market->id, self::stand_ins( $market, $document, true ) ),
		);
	}

	/**
	 * The rule's answer about an original or unlinked post, in the public
	 * view: why a market language does not show it (`MarketReasons`),
	 * `SHOWN` when it does, or null when markets have nothing to say, with
	 * the version that stands in.
	 *
	 * @param WP_Post          $original Original or unlinked post.
	 * @param Edition          $market   Language.
	 * @param EditionsDocument $document Editions.
	 * @param bool|null        $left_out Whether it is left out of the market, null to read its mark.
	 * @return array{why:string|null,member:GroupMember|null}
	 */
	private function answer( WP_Post $original, Edition $market, EditionsDocument $document, ?bool $left_out ): array {
		$stand_ins = self::uses_market_pages( $market, $document ) ? self::stand_ins( $market, $document, true ) : array();
		$why       = match ( true ) {
			array() === $stand_ins => null,
			! in_array( $original->post_type, self::types(), true ) => MarketReasons::TYPE,
			$left_out ?? in_array( $market->id, self::marks_of( (int) $original->ID ), true ) => MarketReasons::LEFT_OUT,
			default => self::SHOWN,
		};
		$nearest = self::SHOWN === $why ? self::nearest( $this->members_of( $original, $document ), $market->id, $stand_ins ) : null;

		if ( self::SHOWN === $why ) {
			$why = match ( true ) {
				null === $nearest => null,
				self::is_taken( $nearest, $market->id, $stand_ins ) => MarketReasons::ADDRESS,
				default => self::SHOWN,
			};
		}

		return array(
			'why'    => $why,
			'member' => $nearest,
		);
	}

	/**
	 * Where a market language shows a post as a market page: the market
	 * address of the version it shows there (`standing()`). A hidden
	 * language has one too, as its translations do: people who may see it
	 * check the page there before it goes live. Null for a post it does not
	 * show.
	 *
	 * @param WP_Post   $original Original or unlinked post.
	 * @param Edition   $market   Language.
	 * @param bool|null $left_out Whether it is left out of the market; read from its mark by default.
	 * @return string|null
	 */
	public function market_address( WP_Post $original, Edition $market, ?bool $left_out = null ): ?string {
		$urls     = EditionUrls::current();
		$document = $urls->document();

		if ( TranslationState::STATUS_MARKET_PAGE !== $this->standing( $original, $market, $document, $left_out ) ) {
			return null;
		}

		$post = $this->stand_in_of( $original, $market );

		return null === $post ? null : $urls->post_in( $post, $market );
	}

	/**
	 * The version of a post that stands in for a language without one: the
	 * nearest published member of its group in the same base language, which
	 * is the one a market page shows. Answers also where no market page is
	 * shown (a kind that is not chosen, a page left out of the market, or
	 * one whose address there another page has), because an adapted version
	 * starts from this text there too (`Content\PostCopier`). Public view.
	 * Null when the group has none, or the post is kept only in its own
	 * language.
	 *
	 * @param WP_Post $post     Any member of the group.
	 * @param Edition $language Language without a version.
	 * @return WP_Post|null
	 */
	public function stand_in_of( WP_Post $post, Edition $language ): ?WP_Post {
		$document  = EditionUrls::current()->document();
		$stand_ins = self::stand_ins( $language, $document, true );
		$nearest   = array() === $stand_ins ? null : self::nearest( $this->members_of( $post, $document ), $language->id, $stand_ins );

		return null === $nearest ? null : get_post( $nearest['id'] );
	}

	/**
	 * The SQL condition a stand-in post of a market listing must meet on
	 * top of the fallback rule (`Query\FallbackSelection`): a chosen type,
	 * not the role `market_only`, no "Leave out of" mark for the market on
	 * the post or on its group's original, and no other post at its path in
	 * a language the market address reaches first, unless that post is kept
	 * only there (`SamePath`).
	 *
	 * @param string   $market      Market language ID.
	 * @param string[] $types       Chosen post types, not empty.
	 * @phpstan-param list<string> $types
	 * @param string   $post        Reference of the listed posts table (its alias, or its name).
	 * @param string   $alias       Alias of the joined index table.
	 * @param string   $index_table Index table name.
	 * @param string[] $preceding   The market, then the languages it shows before the post's own.
	 * @phpstan-param list<string> $preceding
	 * @return string
	 */
	public static function listing_condition( string $market, array $types, string $post, string $alias, string $index_table, array $preceding ): string {
		return self::may_show( $market, $types, $post, $alias, $index_table ) . ' AND ' . SamePath::is_free( $preceding, $post );
	}

	/**
	 * The part of the rule that is about the post itself: a chosen type, not
	 * the role `market_only`, and no "Leave out of" mark for the market on
	 * the post or on its group's original.
	 *
	 * @param string   $market      Market language ID.
	 * @param string[] $types       Chosen post types, not empty.
	 * @phpstan-param list<string> $types
	 * @param string   $post        Reference of the posts table.
	 * @param string   $alias       Alias of the joined index table.
	 * @param string   $index_table Index table name.
	 * @return string
	 */
	private static function may_show( string $market, array $types, string $post, string $alias, string $index_table ): string {
		return "{$post}.post_type IN (" . EditionSelection::quoted( $types ) . ") AND COALESCE({$alias}.role, '') <> '" . self::ROLE_MARKET_ONLY . "'"
			. ' AND ' . self::has_no_mark( $market, $post, $alias, $index_table );
	}

	/**
	 * The SQL condition on an original or unlinked post (joined with its
	 * index row, which may be missing) that it is shown as a market page in
	 * a market language: the market's rule, a chosen type, no mark and not
	 * `market_only`, no member in the market at all (a draft there keeps its
	 * own status, and so does an adapted version in the trash; a translation
	 * in the trash is no member, `Content\TrashedVersions`), a published
	 * member in a stand-in language, and no other post at the nearest one's
	 * path in a language the market address reaches first, but for one kept
	 * only there. For the statuses of `GET /content`, in the public view.
	 *
	 * @param Edition          $market      Market language.
	 * @param EditionsDocument $document    Editions.
	 * @param string           $post        Reference of the posts table.
	 * @param string           $alias       Alias of the joined index table.
	 * @param string           $index_table Index table name.
	 * @param string           $posts_table Posts table name.
	 * @param bool             $taken       Whether to ask instead for the posts only that other post keeps out.
	 * @return string|null Null when the language shows no market pages.
	 */
	public static function status_condition( Edition $market, EditionsDocument $document, string $post, string $alias, string $index_table, string $posts_table, bool $taken = false ): ?string {
		$types     = self::types();
		$stand_ins = self::stand_ins( $market, $document, true );

		if ( ! self::uses_market_pages( $market, $document ) || array() === $types || array() === $stand_ins ) {
			return null;
		}

		// A post without an index row is in the main language; left null, it would have no status at all.
		$own       = "COALESCE({$alias}.edition, '" . esc_sql( $document->main()->id ) . "')";
		$member    = 'sitechorus_mm';
		$member_p  = 'sitechorus_mmp';
		$shown     = 'sitechorus_ms';
		$shown_p   = 'sitechorus_msp';
		$nearer    = 'sitechorus_mn';
		$nearer_p  = 'sitechorus_mnp';
		$cases     = array();
		$preceding = array( $market->id );

		foreach ( $stand_ins as $stand_in ) {
			$id      = "'" . esc_sql( $stand_in ) . "'";
			$address = static fn ( string $reference ): string => $taken ? SamePath::is_taken( $preceding, $reference ) : SamePath::is_free( $preceding, $reference );
			$first   = array_slice( $preceding, 1 );
			$cases[] = "(COALESCE({$alias}.group_id, '') = '' AND {$own} = {$id} AND {$post}.post_status = 'publish' AND " . $address( $post ) . ')';
			$cases[] = "({$alias}.group_id <> '' AND EXISTS (SELECT 1 FROM `{$index_table}` AS {$shown} INNER JOIN {$posts_table} AS {$shown_p} ON {$shown_p}.ID = {$shown}.object_id WHERE {$shown}.object_type = 'post' AND {$shown}.group_id = {$alias}.group_id AND {$shown}.edition = {$id} AND {$shown_p}.post_status = 'publish' AND " . $address( $shown_p ) . ')'
				. ( array() === $first ? '' : " AND NOT EXISTS (SELECT 1 FROM `{$index_table}` AS {$nearer} INNER JOIN {$posts_table} AS {$nearer_p} ON {$nearer_p}.ID = {$nearer}.object_id WHERE {$nearer}.object_type = 'post' AND {$nearer}.group_id = {$alias}.group_id AND {$nearer}.edition IN (" . EditionSelection::quoted( $first ) . ") AND {$nearer_p}.post_status = 'publish')" ) . ')';

			$preceding[] = $stand_in;
		}

		return '(' . self::may_show( $market->id, $types, $post, $alias, $index_table )
			// Posts without a group share the empty one, which must never be looked up.
			. " AND (COALESCE({$alias}.group_id, '') = '' OR NOT EXISTS (SELECT 1 FROM `{$index_table}` AS {$member} WHERE {$member}.object_type = 'post' AND {$member}.group_id = {$alias}.group_id AND {$member}.edition = '" . esc_sql( $market->id ) . "'"
			// A translation in the trash is no member there; an adapted version in the trash still is (`Content\TrashedVersions`).
			. " AND ({$member}.role = '" . GroupMeta::ROLE_ADAPTATION . "' OR NOT EXISTS (SELECT 1 FROM {$posts_table} AS {$member_p} WHERE {$member_p}.ID = {$member}.object_id AND {$member_p}.post_status = 'trash'))))"
			. ' AND (' . implode( ' OR ', $cases ) . '))';
	}

	/**
	 * Show a post in a market language again, or leave it out ("Leave out
	 * of German (Austria)"). Applies to the whole group there. A mark may be
	 * set before the language turns market pages on, so a site can prepare.
	 * Showing a page is refused while another page answers at its address
	 * there, with that page's title and what to do.
	 *
	 * @param Actor     $actor   Actor.
	 * @param ObjectRef $ref     Original or unlinked post.
	 * @param string    $edition Market language ID.
	 * @param bool      $shown   Whether it is shown there.
	 * @param bool      $dry_run Only report.
	 * @return array{action:string,dry_run:bool,changed:bool,object:array{kind:string,id:int},edition:string,shown:bool,status:string,left_untranslated_by:string|null,market_reason:string|null,taken_by:null,url:string|null,summary:list<string>}
	 * @throws ServiceError When the change is not allowed.
	 */
	public function set_shown( Actor $actor, ObjectRef $ref, string $edition, bool $shown, bool $dry_run = false ): array {
		$policy   = new Policy();
		$registry = new EditionRegistry();
		$members  = new Members( null, null, $registry );

		if ( ! $ref->is_post() ) {
			$refusal = ServiceError::invalid( 'sitechorus_invalid_parameter', __( 'Only posts and pages can be market pages.', 'sitechorus' ), $ref->to_array() );
			throw $refusal;
		}

		$item = $members->objects()->get( $ref );

		$policy->require_leave_untranslated( $actor, $ref );

		$member = $members->of( $item );

		if ( null !== $member->group && ! $member->is_original() ) {
			$refusal = ServiceError::refused(
				'sitechorus_not_an_original',
				__( 'This is a version of another post. Show or leave out its original instead.', 'sitechorus' ),
				$ref->to_array() + array( 'source_id' => $member->source_id )
			);
			throw $refusal;
		}

		$document = $registry->document();
		$market   = $document->find( $edition );

		if ( null === $market ) {
			$refusal = ServiceError::not_found(
				'sitechorus_edition_not_found',
				/* translators: %s: Language ID. */
				sprintf( __( 'There is no language "%s".', 'sitechorus' ), $edition ),
				array( 'edition' => $edition )
			);
			throw $refusal;
		}

		if ( $market->id === $member->edition || null === $market->market ) {
			$refusal = ServiceError::refused(
				'sitechorus_not_a_market',
				$market->id === $member->edition
					/* translators: %s: Language name. */
					? sprintf( __( 'This is written in %s, so it is never a market page there.', 'sitechorus' ), $market->name )
					/* translators: %s: Language name. */
					: sprintf( __( '%s has no market details, so it shows no market pages. Add market details to it first.', 'sitechorus' ), $market->name ),
				$ref->to_array() + array( 'edition' => $market->id )
			);
			throw $refusal;
		}

		if ( $shown ) {
			$this->require_free_address( $item, $market, $document );
		}

		$marked  = in_array( $market->id, self::marked( $ref->id ), true );
		$changed = $shown === $marked;

		if ( ! $dry_run && $changed ) {
			if ( $shown ) {
				delete_post_meta( $ref->id, self::MARK, $market->id );
			} else {
				add_post_meta( $ref->id, self::MARK, $market->id );
			}

			// The groups this request loaded carry the marks as they were.
			self::forget();
			Counterparts::forget();
			( new ActivityLog() )->record(
				$actor,
				'market_page_changed',
				$shown
					/* translators: 1: Title, such as "Impressum", 2: Language name. */
					? sprintf( __( 'Set "%1$s" to be shown in %2$s again.', 'sitechorus' ), self::title( $ref ), $market->name )
					/* translators: 1: Title, such as "Impressum", 2: Language name. */
					: sprintf( __( 'Left "%1$s" out of %2$s.', 'sitechorus' ), self::title( $ref ), $market->name ),
				$ref,
				$market->id,
				(string) $member->group,
				array( 'shown' => $shown )
			);
		}//end if

		$state = $this->state_after( $item, $member, $members, $market, $document, $shown, $dry_run );

		return array(
			'action'               => 'market_page',
			'dry_run'              => $dry_run,
			'changed'              => $changed,
			'object'               => $ref->to_array(),
			'edition'              => $market->id,
			'shown'                => $shown,
			'status'               => $state['status'],
			'left_untranslated_by' => $state['by'],
			'market_reason'        => $state['reason'],
			// Showing a page whose address another one has is refused above, so none is ever in the way here.
			'taken_by'             => null,
			'url'                  => $state['url'],
			'summary'              => $state['summary'],
		);
	}

	/**
	 * Refuse to show a post in a market language where another page already
	 * answers at the address it would have: a page of the market's own with
	 * the same path, or one the market shows first.
	 *
	 * @param ContentObject    $item     The original or unlinked post.
	 * @param Edition          $market   Market language.
	 * @param EditionsDocument $document Editions.
	 * @throws ServiceError `sitechorus_slug_taken`.
	 */
	private function require_free_address( ContentObject $item, Edition $market, EditionsDocument $document ): void {
		$post = get_post( $item->ref->id );

		if ( ! $post instanceof WP_Post || ! self::uses_market_pages( $market, $document ) || ! in_array( $post->post_type, self::types(), true ) ) {
			return;
		}

		// The groups this request loaded may be older than the page in the way.
		self::forget();
		Counterparts::forget();

		$stand_ins = self::stand_ins( $market, $document, true );
		$nearest   = array() === $stand_ins ? null : self::nearest( $this->members_of( $post, $document ), $market->id, $stand_ins );
		$page      = null === $nearest || ! self::is_taken( $nearest, $market->id, $stand_ins ) ? null : get_post( $nearest['id'] );
		$holder    = null === $nearest || ! $page instanceof WP_Post ? null : SamePath::holder( $page, self::reached_before( $nearest['edition'], $market->id, $stand_ins ) );

		if ( ! $page instanceof WP_Post || null === $holder ) {
			return;
		}

		$held = ObjectRef::post( (int) $holder->ID );

		$refusal = ServiceError::refused(
			'sitechorus_slug_taken',
			sprintf(
				$holder->post_type === $page->post_type
					/* translators: 1: Address in the market language, such as "/at/contact/", 2: Title in quotes, such as ""Contact"", 3: Title in quotes of the page that has the address, 4: Language name. */
					? __( '%1$s is already the address of %3$s in %4$s, so %2$s cannot be shown there. Link the two as versions of each other, or change the address of one of them.', 'sitechorus' )
					/* translators: 1: Address in the market language, such as "/at/contact/", 2: Title in quotes, such as ""Contact"", 3: Title in quotes of the page or post that has the address, 4: Language name. */
					: __( '%1$s is already the address of %3$s in %4$s, so %2$s cannot be shown there. Change the address of one of them.', 'sitechorus' ),
				self::path( EditionUrls::current()->post_in( $page, $market ) ),
				Labels::title( $item->ref ),
				Labels::title( $held ),
				Labels::language( (string) ( new ObjectEditions() )->of_post( $holder ) )
			),
			array(
				'edition'   => $market->id,
				'conflicts' => array(
					array(
						'object'         => ObjectRef::post( (int) $page->ID )->to_array(),
						'slug'           => $page->post_name,
						'edition'        => $market->id,
						'conflicts_with' => $held->to_array(),
					),
				),
			)
		);
		throw $refusal;
	}

	/**
	 * The pair's status in the market language after a change, the market
	 * address while it is shown there as a market page, and what visitors
	 * get, in sentences. A version there that is not published keeps its
	 * own status; visitors get what they would get without it. A
	 * translation there in the trash is no version (`TrashedVersions`).
	 *
	 * @param ContentObject    $item     The original or unlinked post.
	 * @param Member           $member   Its member.
	 * @param Members          $members  Members.
	 * @param Edition          $market   Market language.
	 * @param EditionsDocument $document Editions.
	 * @param bool             $shown    Whether it is to be shown there.
	 * @param bool             $dry_run  Whether nothing changes yet.
	 * @return array{status:string,by:string|null,reason:string|null,url:string|null,summary:list<string>}
	 */
	private function state_after( ContentObject $item, Member $member, Members $members, Edition $market, EditionsDocument $document, bool $shown, bool $dry_run ): array {
		$own = null;

		foreach ( $members->group_of( $member ) as $other ) {
			// A translation in the trash is no version of the market's own, as in the content list; an adapted version in the trash is one.
			$own = $other->edition === $market->id && ! TrashedVersions::in_trash( $other ) ? $other : $own;
		}

		if ( null === $own ) {
			return $this->state_without_version( $item, $market, $document, $shown, $dry_run );
		}

		$status = (string) TranslationState::status_of( $own, ( new RecordsTable() )->for_targets( array( $own->ref->id ) )[ $own->ref->id ] ?? null );

		if ( $own->published ) {
			return array(
				'status'  => $status,
				'by'      => null,
				'reason'  => null,
				'url'     => null,
				/* translators: %s: Language name. */
				'summary' => array( sprintf( __( 'It has its own version in %s, which is shown there instead.', 'sitechorus' ), $market->name ) ),
			);
		}

		$state = $this->state_without_version( $item, $market, $document, $shown, $dry_run );

		$state['status'] = $status;
		$state['by']     = null;
		$state['reason'] = null;
		/* translators: %s: Language name. */
		$state['summary'][] = sprintf( __( 'Its own version in %s is not published yet. Once it is, it is shown there instead.', 'sitechorus' ), $market->name );

		return $state;
	}

	/**
	 * What `state_after()` answers for a post without a published version
	 * in the market language.
	 *
	 * @param ContentObject    $item     The original or unlinked post.
	 * @param Edition          $market   Market language.
	 * @param EditionsDocument $document Editions.
	 * @param bool             $shown    Whether it is to be shown there.
	 * @param bool             $dry_run  Whether nothing changes yet.
	 * @return array{status:string,by:string|null,reason:string|null,url:string|null,summary:list<string>}
	 */
	private function state_without_version( ContentObject $item, Edition $market, EditionsDocument $document, bool $shown, bool $dry_run ): array {
		$post = get_post( $item->ref->id );
		$urls = EditionUrls::current();
		$url  = $post instanceof WP_Post ? $this->market_address( $post, $market, ! $shown ) : null;

		// A market page wins over the item's and its type's own marks, as `LeftUntranslated::by()` says.
		if ( null !== $url ) {
			return array(
				'status'  => TranslationState::STATUS_MARKET_PAGE,
				'by'      => null,
				'reason'  => null,
				'url'     => $url,
				'summary' => array(
					$dry_run
						/* translators: %s: Address, such as "/at/impressum/". */
						? sprintf( __( '%s would be a market page.', 'sitechorus' ), self::path( $url ) )
						/* translators: %s: Address, such as "/at/impressum/". */
						: sprintf( __( '%s is a market page now.', 'sitechorus' ), self::path( $url ) ),
				),
			);
		}

		$reason = $post instanceof WP_Post ? $this->reason( $post, $market, $document, ! $shown ) : null;
		$by     = LeftUntranslated::by_item_or_type( $item->ref, $item->type, $market->id ) ?? ( null === $reason ? null : self::BY_MARKET );
		$reason = self::BY_MARKET === $by ? $reason : null;

		if ( ! self::uses_market_pages( $market, $document ) ) {
			return array(
				'status'  => null === $by ? TranslationState::STATUS_MISSING : TranslationState::STATUS_LEFT_UNTRANSLATED,
				'by'      => $by,
				'reason'  => $reason,
				'url'     => null,
				/* translators: %s: Language name. */
				'summary' => array( sprintf( __( '%s shows no market pages yet. The choice applies once it does.', 'sitechorus' ), $market->name ) ),
			);
		}

		// The page the market address would show without the mark, and where that address leads instead; another page that has the address keeps it.
		$stand_ins = self::stand_ins( $market, $document, true );
		$nearest   = $post instanceof WP_Post ? self::nearest( $this->members_of( $post, $document ), $market->id, $stand_ins ) : null;
		$page      = null === $nearest || self::is_taken( $nearest, $market->id, $stand_ins ) ? null : get_post( $nearest['id'] );
		$own       = null !== $nearest && $page instanceof WP_Post ? $urls->post_in( $page, $urls->edition( $nearest['edition'] ) ) : '';
		$in        = $page instanceof WP_Post ? $urls->post_in( $page, $market ) : '';

		return array(
			'status'  => null === $by ? TranslationState::STATUS_MISSING : TranslationState::STATUS_LEFT_UNTRANSLATED,
			'by'      => $by,
			'reason'  => $reason,
			'url'     => null,
			'summary' => array(
				'' === $own || '' === $in
					/* translators: %s: Language name. */
					? sprintf( __( 'It is not shown in %s.', 'sitechorus' ), $market->name )
					: ( $dry_run
						/* translators: 1: Address in the market language, such as "/at/impressum/", 2: The post's own address, such as "/impressum/". */
						? sprintf( __( '%1$s would lead to %2$s.', 'sitechorus' ), self::path( $in ), self::path( $own ) )
						/* translators: 1: Address in the market language, such as "/at/impressum/", 2: The post's own address, such as "/impressum/". */
						: sprintf( __( '%1$s now leads to %2$s.', 'sitechorus' ), self::path( $in ), self::path( $own ) ) ),
			),
		);
	}

	/**
	 * The members of a post's group with their editions, roles and
	 * statuses, or the post alone when it has no index row (the main
	 * language, no group).
	 *
	 * @param WP_Post          $post     Post.
	 * @param EditionsDocument $document Editions.
	 * @return list<GroupMember>
	 */
	private function members_of( WP_Post $post, EditionsDocument $document ): array {
		$known = self::$groups[ get_current_blog_id() ][ (int) $post->ID ] ?? null;

		if ( null !== $known ) {
			return $known;
		}

		$members = array();

		foreach ( ( new Counterparts() )->members( ObjectRef::post( (int) $post->ID ) ) as $member ) {
			$members[] = array(
				'id'        => (int) $member['id'],
				'edition'   => (string) $member['edition'],
				'role'      => (string) ( $member['role'] ?? '' ),
				'status'    => $member['status'],
				'marks'     => $member['marks'],
				'same_path' => $member['same_path'],
			);
		}

		if ( array() === $members && IndexTable::is_ready() ) {
			$members[] = array(
				'id'        => (int) $post->ID,
				'edition'   => $document->main()->id,
				'role'      => '',
				'status'    => $post->post_status,
				'marks'     => self::marked( (int) $post->ID ),
				'same_path' => SamePath::of( $post ),
			);
		}

		return $members;
	}

	/**
	 * The original of a group, or the only member of a post without one.
	 *
	 * @param array $members Members.
	 * @phpstan-param list<GroupMember> $members
	 * @return GroupMember
	 */
	private static function anchor( array $members ): array {
		foreach ( $members as $member ) {
			if ( GroupMeta::ROLE_ORIGINAL === $member['role'] ) {
				return $member;
			}
		}

		return $members[0];
	}

	/**
	 * The member that stands in for a market language: the nearest published
	 * member of the stand-in languages, or null when the market has a
	 * published member itself, none has one, or the post is kept only in
	 * its own language.
	 *
	 * @param array    $members   Members.
	 * @phpstan-param list<GroupMember> $members
	 * @param string   $market    Market language ID.
	 * @param string[] $stand_ins Stand-in language IDs, nearest first.
	 * @phpstan-param list<string> $stand_ins
	 * @return GroupMember|null
	 */
	private static function nearest( array $members, string $market, array $stand_ins ): ?array {
		if ( array() === $members || self::ROLE_MARKET_ONLY === self::anchor( $members )['role'] ) {
			return null;
		}

		$published = array();

		foreach ( $members as $member ) {
			if ( 'publish' === $member['status'] ) {
				$published[ $member['edition'] ] ??= $member;
			}
		}

		if ( isset( $published[ $market ] ) ) {
			return null;
		}

		foreach ( $stand_ins as $stand_in ) {
			if ( isset( $published[ $stand_in ] ) ) {
				return $published[ $stand_in ];
			}
		}

		return null;
	}

	/**
	 * The languages a market address reaches before a stand-in language:
	 * the market itself, then the nearer stand-ins.
	 *
	 * @param string   $stand_in  Stand-in language ID.
	 * @param string   $market    Market language ID.
	 * @param string[] $stand_ins Stand-in language IDs, nearest first.
	 * @phpstan-param list<string> $stand_ins
	 * @return list<string>
	 */
	public static function reached_before( string $stand_in, string $market, array $stand_ins ): array {
		$position = array_search( $stand_in, $stand_ins, true );

		return array( $market, ...( is_int( $position ) ? array_slice( $stand_ins, 0, $position ) : array() ) );
	}

	/**
	 * Whether another page answers at a member's market address, because a
	 * language the address reaches first has a post of its own at the same
	 * path that is in the way there (`SamePath::in_the_way()`).
	 *
	 * @param array    $member    The member standing in.
	 * @phpstan-param GroupMember $member
	 * @param string   $market    Market language ID.
	 * @param string[] $stand_ins Stand-in language IDs, nearest first.
	 * @phpstan-param list<string> $stand_ins
	 * @return bool
	 */
	private static function is_taken( array $member, string $market, array $stand_ins ): bool {
		return array() !== array_intersect( SamePath::in_the_way( self::reached_before( $member['edition'], $market, $stand_ins ) ), $member['same_path'] );
	}

	/**
	 * The SQL condition that no "Leave out of" mark of a market is on a post
	 * or on its group's original. The marks of a market are the same for
	 * every post, so the database reads them once for a whole listing.
	 *
	 * @param string $market      Market language ID.
	 * @param string $post        Reference of the posts table.
	 * @param string $alias       Alias of the joined index table.
	 * @param string $index_table Index table name.
	 * @return string
	 */
	private static function has_no_mark( string $market, string $post, string $alias, string $index_table ): string {
		global $wpdb;

		$mark     = self::MARK_ALIAS;
		$original = self::ORIGINAL_ALIAS;
		$marked   = "{$mark}.meta_key = '" . esc_sql( self::MARK ) . "' AND {$mark}.meta_value = '" . esc_sql( $market ) . "'";

		return "{$post}.ID NOT IN (SELECT {$mark}.post_id FROM {$wpdb->postmeta} AS {$mark} WHERE {$marked})"
			. " AND COALESCE({$alias}.group_id, '') NOT IN (SELECT {$original}.group_id FROM {$wpdb->postmeta} AS {$mark} INNER JOIN `{$index_table}` AS {$original} ON {$original}.object_type = 'post' AND {$original}.object_id = {$mark}.post_id WHERE {$marked} AND {$original}.role = '" . GroupMeta::ROLE_ORIGINAL . "' AND {$original}.group_id <> '')";
	}

	/**
	 * A post's title for a sentence.
	 *
	 * @param ObjectRef $ref Post.
	 * @return string
	 */
	private static function title( ObjectRef $ref ): string {
		return Labels::plain_title( $ref ) ?? Labels::object( $ref );
	}

	/**
	 * An address without its scheme and host, as sentences show it.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	private static function path( string $url ): string {
		$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );

		return ( '' === $path ? '/' : $path ) . ( '' === $query ? '' : '?' . $query );
	}
}
