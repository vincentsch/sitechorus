<?php
/**
 * A page's versions in the other editions.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo;

use SiteChorus\Content\ContentLinks;
use SiteChorus\Content\Counterparts;
use SiteChorus\Content\Equivalents;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectEditions;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\OwnCounts;
use SiteChorus\Content\PageFacts;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionsDocument;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Markets\MarketTerms;
use SiteChorus\Routing\BaseLinks;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Routing\FrontPages;
use SiteChorus\Routing\OwnRoutes;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Settings\SettingsStore;
use WP_Post;
use WP_Post_Type;
use WP_Query;
use WP_Rewrite;
use WP_Term;
use WP_User;

/**
 * The one answer to "where is this page in the other editions", which
 * hreflang, the sitemaps' alternates, the switcher and
 * `GET /seo/alternates` all read, so they never disagree. For each edition
 * the viewer may see, the counterpart's address and whether search engines
 * may index it:
 *
 * - single posts, pages and custom post types: the group's member in that
 *   edition; in a market language that shows the group as a market page
 *   (`Markets\MarketPages`, public view), that page at its market address.
 *   Addresses come from `EditionUrls::post_in()`, never from the request's
 *   context, so every page of the group builds the same set;
 * - a static front page or an edition's home, and 404 pages: that
 *   edition's home;
 * - the posts page: that edition's posts page, or its home when the home
 *   lists the posts;
 * - term archives: the group's member term's archive; in a market language
 *   that shows the group's archive (`Markets\MarketTerms`, public view),
 *   that archive at its market address, from `EditionUrls::term_in()`;
 * - post type, author and date archives and search results: the same page
 *   in that edition;
 * - a page the site serves from its own rewrite rules: the address the
 *   site gives for that edition (`Routing\OwnRoutes`);
 * - later pages of archives and split posts: the first page's counterparts;
 * - content that is not translated (`SharedContent`): a single post and a
 *   term archive have no other version, and of a post type or author
 *   archive only the main language's version may be indexed.
 *
 * Group members are loaded in one batch (`Content\Counterparts`) right
 * after the main query, and the answer for the current page is computed
 * once per request. Equivalents (`_sitechorus_equivalents`, comparable
 * pages that are not translations) are answered separately, for the
 * switcher; they are never hreflang links.
 */
final class Alternates {

	/**
	 * Answers for the main query they were computed for.
	 *
	 * @var PageAlternates|null
	 */
	private static ?PageAlternates $current = null;

	/**
	 * Main query the answers were computed for.
	 *
	 * @var WP_Query|null
	 */
	private static ?WP_Query $query = null;

	/**
	 * Robots rules.
	 *
	 * @var Indexability
	 */
	private Indexability $indexability;

	/**
	 * Group members.
	 *
	 * @var Counterparts
	 */
	private Counterparts $counterparts;

	/**
	 * Create the service.
	 *
	 * @param Indexability|null $indexability Robots rules.
	 * @param Counterparts|null $counterparts Group members.
	 */
	public function __construct( ?Indexability $indexability = null, ?Counterparts $counterparts = null ) {
		$this->indexability = $indexability ?? new Indexability();
		$this->counterparts = $counterparts ?? new Counterparts();
	}

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'wp', array( self::class, 'prime' ), 10, 0 );
	}

	/**
	 * Right after the main query, load in one batch (one query for posts
	 * and terms together) the groups the page needs:
	 *
	 * - when the page may print hreflang: the page's post or term and the
	 *   stored front page and posts page, so the address check, the
	 *   edition's front pages, the head and the switcher find the members
	 *   (and their parents) in memory;
	 * - on every page: the targets of the links of every main-query post
	 *   that point to another language (`Content\ContentLinks`), so the
	 *   page maps them without another query.
	 *
	 * Decided from the main query's flags alone, so nothing reads the front
	 * page settings before the batch is loaded.
	 */
	public static function prime(): void {
		global $wp_the_query;

		if ( ! RequestContext::is_front() || ! $wp_the_query instanceof WP_Query ) {
			return;
		}

		$query = $wp_the_query;
		$refs  = ContentLinks::targets( is_array( $query->posts ) ? $query->posts : array() );

		if ( ! Indexability::discouraged() && ! ( $query->is_404() || $query->is_search() || $query->is_feed() || $query->is_embed() || $query->is_author() || $query->is_date() || $query->is_paged() || (int) $query->get( 'page' ) > 1 ) ) {
			$ref = $query->is_singular() || $query->is_category() || $query->is_tag() || $query->is_tax() ? self::translatable_ref( $query->get_queried_object() ) : null;

			if ( null !== $ref ) {
				$refs[] = $ref;
			}

			if ( 'page' === FrontPages::stored( 'show_on_front' ) ) {
				foreach ( FrontPages::stored_pages() as $page_id ) {
					if ( $page_id > 0 ) {
						$refs[] = ObjectRef::post( $page_id );
					}
				}
			}
		}

		if ( array() !== $refs ) {
			( new Counterparts() )->of( $refs );
		}
	}

	/**
	 * The answers for the current front-end page, computed once per main
	 * query. Outside the front end, and before the main query ran, a page
	 * of type `other` in the request edition.
	 *
	 * @return PageAlternates
	 */
	public static function current(): PageAlternates {
		global $wp_the_query;

		if ( ! RequestContext::is_front() || ! $wp_the_query instanceof WP_Query || ! is_array( $wp_the_query->posts ) ) {
			return ( new self() )->other( CurrentRequest::edition() );
		}

		if ( null === self::$current || self::$query !== $wp_the_query ) {
			self::$current = ( new self() )->of_query( $wp_the_query );
			self::$query   = $wp_the_query;
		}

		return self::$current;
	}

	/**
	 * Forget the answers, as a new request would.
	 */
	public static function forget(): void {
		self::$current = null;
		self::$query   = null;
	}

	/**
	 * The answers for a main query that has run on the front end, in the
	 * request edition.
	 *
	 * @param WP_Query $query Main query.
	 * @return PageAlternates
	 */
	public function of_query( WP_Query $query ): PageAlternates {
		global $wp_the_query;

		$edition = CurrentRequest::edition();
		$routes  = $query === $wp_the_query ? OwnRoutes::page( $query ) : null;

		if ( null !== $routes ) {
			return $this->route( $query, $edition, $routes );
		}

		$type    = RequestType::of( $query );
		$page    = RequestType::page( $query );
		$facts   = $query === $wp_the_query ? PageFacts::current() : PageFacts::of( $query );
		$shared  = self::is_shared( $query, $type, $edition );
		$copy    = $shared && SharedContent::is_listed_elsewhere( $edition );
		$verdict = $this->indexability->of_page( $query, $edition, $facts, $copy );
		$address = $this->address( $query, $type, $page, $edition );

		return new PageAlternates(
			$type,
			$page,
			$edition,
			$verdict,
			$address,
			self::x_default_edition(),
			fn (): array => $this->versions( $query, $type, $edition, $verdict, $address ),
			fn (): array => $this->equivalents( $query->get_queried_object(), $edition ),
			fn ( array $versions ): array => self::empty_listings( $query, $type, $versions ),
			$copy && null !== $address ? SharedContent::address( $address ) : null,
			$shared
		);
	}

	/**
	 * Whether the page shows content that is not translated, the same in
	 * every language, or only leads to it. The home and the posts page are
	 * each language's own.
	 *
	 * @param WP_Query $query   Main query.
	 * @param string   $type    Request type.
	 * @param Edition  $edition Request edition.
	 * @return bool
	 */
	private static function is_shared( WP_Query $query, string $type, Edition $edition ): bool {
		$queried = $query->get_queried_object();

		return match ( $type ) {
			RequestType::SINGULAR                  => $queried instanceof WP_Post && ( SharedContent::is_post_type( $queried->post_type ) || SharedContent::archive_page( $edition->id ) === (int) $queried->ID ),
			RequestType::TERM                      => $queried instanceof WP_Term && SharedContent::is_taxonomy( $queried->taxonomy ),
			RequestType::POST_TYPE_ARCHIVE         => SharedContent::are_post_types( self::post_type_of( $query ) ),
			RequestType::AUTHOR, RequestType::DATE => SharedContent::is_post_type( 'post' ),
			default                                => false,
		};
	}

	/**
	 * The answers for a page the site serves from its own rewrite rules: its
	 * address in the request edition, and its versions at the addresses the
	 * site gives.
	 *
	 * @param WP_Query             $query     Main query.
	 * @param Edition              $edition   Request edition.
	 * @param array<string,string> $addresses The page's addresses by edition ID.
	 * @return PageAlternates
	 */
	private function route( WP_Query $query, Edition $edition, array $addresses ): PageAlternates {
		$verdict = $this->indexability->of_route( $query, $edition );

		return new PageAlternates(
			RequestType::ROUTE,
			RequestType::route_page( $query ),
			$edition,
			$verdict,
			$addresses[ $edition->id ] ?? null,
			self::x_default_edition(),
			fn (): array => $this->route_versions( $addresses, $edition, $verdict )
		);
	}

	/**
	 * The versions of a page the site serves from its own rewrite rules, for
	 * its entry in an edition's sitemap, that edition's marked current.
	 *
	 * @param array<string,string> $addresses The page's addresses by edition ID.
	 * @param Edition              $edition   The sitemap's edition.
	 * @return list<Alternate>
	 */
	public function for_route( array $addresses, Edition $edition ): array {
		return $this->route_versions( $addresses, $edition, $this->indexability->of_listing( $edition, null ) );
	}

	/**
	 * The versions of such a page in every edition the viewer may see, with
	 * the robots answer of their editions: what the site or its SEO plugin
	 * says about another version is known on that version only.
	 *
	 * @param array<string,string> $addresses Addresses by edition ID.
	 * @param Edition              $edition   The page's edition.
	 * @param IndexabilityVerdict  $verdict   The page's robots answer.
	 * @return list<Alternate>
	 */
	private function route_versions( array $addresses, Edition $edition, IndexabilityVerdict $verdict ): array {
		$document = EditionUrls::current()->document();
		$found    = array();

		foreach ( $addresses as $id => $address ) {
			$other = $document->find( (string) $id );

			if ( null !== $other && $other->id === $edition->id ) {
				$found[ $other->id ] = new Alternate( $other, $address, $verdict, true );
			} elseif ( null !== $other && self::visible( $other, $document ) ) {
				$found[ $other->id ] = new Alternate( $other, $address, $this->indexability->of_listing( $other, null ) );
			}
		}

		return self::in_order( $found, $document );
	}

	/**
	 * The versions of posts or terms in every edition the viewer may see,
	 * each object marked current in its own list, with one query for all
	 * of them. Sitemaps use this for a whole page of entries. A post's
	 * market pages and a term's market term archives are among its versions;
	 * in the sitemap of a market language that lists one, that version is
	 * the current one.
	 *
	 * @param ObjectRef[]  $refs      Objects.
	 * @phpstan-param list<ObjectRef> $refs
	 * @param Edition|null $listed_in Edition whose sitemap lists the objects, if any.
	 * @return array<string,list<Alternate>> By object key; objects without a group and without market pages have no other version.
	 */
	public function for_objects( array $refs, ?Edition $listed_in = null ): array {
		$document = EditionUrls::current()->document();
		$members  = $this->counterparts->of( $refs );
		$markets  = $this->markets_of_objects( $refs );
		$found    = array();

		foreach ( $refs as $ref ) {
			$versions = array();
			$shown    = $markets[ $ref->key() ] ?? array();
			// In a market language's sitemap, a post or term it shows is listed at its market address.
			$current = null !== $listed_in && isset( $shown[ $listed_in->id ] ) && self::ref_of( $shown[ $listed_in->id ] )->id === $ref->id ? $listed_in->id : null;

			foreach ( $members[ $ref->key() ] ?? array() as $member ) {
				$edition = $document->find( $member['edition'] );

				if ( null === $edition || ! self::visible( $edition, $document ) ) {
					continue;
				}

				$version = $ref->is_post() ? $this->post_version( $member['id'], $edition ) : $this->term_version( $member['id'], $edition, $member['own'] );

				if ( null !== $version ) {
					$versions[ $edition->id ] = new Alternate( $edition, $version->url, $version->verdict, null === $current && $member['id'] === $ref->id, $version->viewable, $version->object_ref );
				}
			}

			if ( array() !== $shown ) {
				$versions = $this->with_market_versions( $ref, $versions, $shown, $current, $document );
			}

			$found[ $ref->key() ] = self::in_order( $versions, $document );
		}//end foreach

		return $found;
	}

	/**
	 * An object's versions with those market languages show added, a draft
	 * member in a market language giving way to the market page shown there.
	 * An object without an index row (the main edition's, never assigned)
	 * gets its own version as well.
	 *
	 * @param ObjectRef                     $ref      The post or term.
	 * @param array<string,Alternate>       $versions Versions found so far, by edition ID.
	 * @param array<string,WP_Post|WP_Term> $shown    Members shown in market languages, by market language ID.
	 * @param string|null                   $current  Market language whose version is the current one, if any.
	 * @param EditionsDocument              $document Editions.
	 * @return array<string,Alternate>
	 */
	private function with_market_versions( ObjectRef $ref, array $versions, array $shown, ?string $current, EditionsDocument $document ): array {
		foreach ( $shown as $id => $item ) {
			$market = $document->find( $id );

			if ( null === $market || ! self::visible( $market, $document ) ) {
				continue;
			}

			$version         = $this->market_version( $item, $market );
			$versions[ $id ] = new Alternate( $market, $version->url, $version->verdict, $id === $current, $version->viewable, $version->object_ref, $version->market_page );
		}

		if ( null !== $current ) {
			return $versions;
		}

		foreach ( $versions as $version ) {
			if ( $version->current ) {
				return $versions;
			}
		}

		$item = $ref->is_post() ? get_post( $ref->id ) : get_term( $ref->id );
		$id   = match ( true ) {
			$item instanceof WP_Post => ( new ObjectEditions() )->of_post( $item ) ?? $document->main()->id,
			$item instanceof WP_Term => ( new ObjectEditions() )->of_term( $item ) ?? $document->main()->id,
			default                  => '',
		};
		$own  = $document->find( $id );
		$self = null === $own ? null : ( $ref->is_post() ? $this->post_version( $ref->id, $own ) : $this->term_version( $ref->id, $own, null ) );

		if ( null !== $own && null !== $self ) {
			$versions[ $own->id ] = new Alternate( $own, $self->url, $self->verdict, true, $self->viewable, $self->object_ref );
		}

		return $versions;
	}

	/**
	 * The members of the objects' groups shown in market languages, by
	 * object key and market language ID, in the public view: what the
	 * sitemaps and the head list. The groups and marks load in one batch,
	 * and what the terms' archives list with one query per market language.
	 * Nothing on a site without market pages, which makes no query here.
	 *
	 * @param ObjectRef[] $refs Objects.
	 * @phpstan-param list<ObjectRef> $refs
	 * @return array<string,array<string,WP_Post|WP_Term>>
	 */
	private function markets_of_objects( array $refs ): array {
		if ( array() === MarketPages::markets( EditionUrls::current()->document() ) ) {
			return array();
		}

		$posts = array();
		$terms = array();

		foreach ( $refs as $ref ) {
			$item = $ref->is_post() ? get_post( $ref->id ) : get_term( $ref->id );

			if ( $item instanceof WP_Post ) {
				$posts[ $ref->key() ] = $item;
			} elseif ( $item instanceof WP_Term ) {
				$terms[ $ref->key() ] = $item;
			}
		}

		$pages = new MarketPages();
		$pages->prime( array_values( $posts ) );
		MarketTerms::note( $terms );

		$archives = new MarketTerms();
		$found    = array();

		foreach ( $posts as $key => $post ) {
			$found[ $key ] = $pages->markets_of( $post, true );
		}

		foreach ( $terms as $key => $term ) {
			$found[ $key ] = $archives->markets_of( $term, true );
		}

		return array_filter( $found );
	}

	/**
	 * The reference of a post or term.
	 *
	 * @param WP_Post|WP_Term $item Post or term.
	 * @return ObjectRef
	 */
	private static function ref_of( WP_Post|WP_Term $item ): ObjectRef {
		return $item instanceof WP_Post ? ObjectRef::post( (int) $item->ID ) : ObjectRef::term( (int) $item->term_id );
	}

	/**
	 * The versions of an edition's home listing its latest posts, in every
	 * edition the viewer may see, the home itself marked current: every
	 * edition's home under the rules of `home_versions()`. Sitemaps use this
	 * for the home entry WordPress adds when the home lists posts.
	 *
	 * @param Edition $edition The home's edition.
	 * @return list<Alternate>
	 */
	public function for_home( Edition $edition ): array {
		$document = EditionUrls::current()->document();
		$editions = array();

		foreach ( $document->all() as $other ) {
			if ( self::visible( $other, $document ) || $other->id === $edition->id ) {
				$editions[] = $other;
			}
		}

		$found = array();

		foreach ( $this->home_versions( null, $editions ) as $id => $version ) {
			$found[ $id ] = new Alternate( $version->edition, $version->url, $version->verdict, $id === $edition->id );
		}

		return self::in_order( $found, $document );
	}

	/**
	 * The versions of a post type's archive in every edition the viewer may
	 * see, the request edition's marked current: the same archive in each
	 * edition, indexable with posts of its own of the type. Sitemaps of SEO
	 * plugins use this for the archive entries they add.
	 *
	 * @param string  $post_type Post type with an archive.
	 * @param Edition $edition   The archive's edition.
	 * @return list<Alternate>
	 */
	public function for_archive( string $post_type, Edition $edition ): array {
		$document = EditionUrls::current()->document();
		$editions = array();
		$link     = get_post_type_archive_link( $post_type );

		foreach ( $document->all() as $other ) {
			if ( self::visible( $other, $document ) || $other->id === $edition->id ) {
				$editions[] = $other;
			}
		}

		$found = array();

		foreach ( $this->archive_versions( is_string( $link ) ? $link : '', $editions, array( $post_type ) ) as $id => $version ) {
			$found[ $id ] = new Alternate( $version->edition, $version->url, $version->verdict, $id === $edition->id );
		}

		return self::in_order( $found, $document );
	}

	/**
	 * The versions of an author's archive in every edition the viewer may
	 * see, the edition's own marked current: the same author's archive in
	 * each edition, indexable when the author has published posts of their
	 * own there. Sitemaps use this for their author entries.
	 *
	 * @param int     $user_id Author.
	 * @param Edition $edition The archive's edition.
	 * @return list<Alternate>
	 */
	public function for_author( int $user_id, Edition $edition ): array {
		$document = EditionUrls::current()->document();
		$user     = get_userdata( $user_id );
		$editions = array();

		if ( ! $user instanceof WP_User ) {
			return array();
		}

		foreach ( $document->all() as $other ) {
			if ( self::visible( $other, $document ) || $other->id === $edition->id ) {
				$editions[] = $other;
			}
		}

		$found = array();

		foreach ( $this->archive_versions( get_author_posts_url( $user_id, $user->user_nicename ), $editions, array( 'post' ), $user_id ) as $id => $version ) {
			$found[ $id ] = new Alternate( $version->edition, $version->url, $version->verdict, $id === $edition->id );
		}

		return self::in_order( $found, $document );
	}

	/**
	 * The edition `x-default` points into, from the settings; null for none.
	 *
	 * @return string|null
	 */
	public static function x_default_edition(): ?string {
		return Hreflang::x_default_edition( ( new SettingsStore() )->get(), EditionUrls::current()->document() );
	}

	/**
	 * Answers for a page that is no front-end page of its own.
	 *
	 * @param Edition $edition Edition.
	 * @return PageAlternates
	 */
	private function other( Edition $edition ): PageAlternates {
		return new PageAlternates(
			RequestType::OTHER,
			1,
			$edition,
			$this->indexability->of_edition( $edition ) ?? IndexabilityVerdict::indexable(),
			null,
			self::x_default_edition(),
			static fn (): array => array()
		);
	}

	/**
	 * The versions of a page in every edition the viewer may see.
	 *
	 * @param WP_Query            $query   Main query.
	 * @param string              $type    Request type.
	 * @param Edition             $edition The page's edition.
	 * @param IndexabilityVerdict $verdict The page's robots answer.
	 * @param string|null         $address The page's own address.
	 * @return list<Alternate>
	 */
	private function versions( WP_Query $query, string $type, Edition $edition, IndexabilityVerdict $verdict, ?string $address ): array {
		if ( RequestType::OTHER === $type ) {
			return array();
		}

		$document = EditionUrls::current()->document();
		$others   = array();

		foreach ( $document->all() as $other ) {
			if ( $other->id !== $edition->id && self::visible( $other, $document ) ) {
				$others[] = $other;
			}
		}

		$queried = $query->get_queried_object();
		$found   = match ( $type ) {
			RequestType::SINGULAR          => $queried instanceof WP_Post ? $this->singular_versions( $queried, $others ) : array(),
			RequestType::FRONT_PAGE        => $this->home_versions( $queried, $others ),
			RequestType::NOT_FOUND         => $this->home_versions( null, $others ),
			RequestType::POSTS_PAGE        => $this->posts_page_versions( $queried, $others ),
			RequestType::TERM              => $queried instanceof WP_Term ? $this->term_versions( $queried, $others ) : array(),
			RequestType::POST_TYPE_ARCHIVE => $this->archive_versions( $this->post_type_archive( $query ), $others, self::post_type_of( $query ), 0 ),
			RequestType::AUTHOR            => $this->archive_versions( $this->author_archive( $query ), $others, array( 'post' ), $queried instanceof WP_User ? (int) $queried->ID : 0 ),
			RequestType::DATE              => $this->archive_versions( $this->date_archive( $query ), $others ),
			RequestType::SEARCH            => $this->archive_versions( (string) get_search_link( get_search_query( false ) ), $others, null, 0, IndexabilityVerdict::SEARCH ),
			default                        => array(),
		};

		$self = RequestType::NOT_FOUND === $type ? EditionUrls::current()->home( $edition ) : $address;

		if ( null !== $self ) {
			$object                = self::own_object( $queried, $type, $edition );
			$found[ $edition->id ] = new Alternate( $edition, $self, $verdict, true, true, $object, null !== $object && self::is_shown_as_market_page( $queried, $edition ) );
		}

		return self::in_order( $found, $document );
	}

	/**
	 * The versions of an archive (term, post type, author and date archives)
	 * that list nothing: in editions whose lists show only their own content
	 * ("Leave it out", and the main edition) or their own content and their
	 * market pages (market languages), the version has no published item
	 * there. Term versions carry it in their robots answer; the other
	 * archives share one cached `EXISTS` query for every edition, the same
	 * one the robots answers of post type and author archives ask, which
	 * counts a market language's market pages.
	 *
	 * @param WP_Query    $query    Main query.
	 * @param string      $type     Request type.
	 * @param Alternate[] $versions The page's versions.
	 * @return array<string,bool> By edition ID.
	 */
	private static function empty_listings( WP_Query $query, string $type, array $versions ): array {
		if ( ! in_array( $type, array( RequestType::TERM, RequestType::POST_TYPE_ARCHIVE, RequestType::AUTHOR, RequestType::DATE ), true ) ) {
			return array();
		}

		$document = EditionUrls::current()->document();
		$others   = array();
		$own_only = array();

		foreach ( $versions as $version ) {
			if ( $version->current ) {
				continue;
			}

			$others[] = $version->edition->id;

			if ( $document->is_main( $version->edition->id ) || 'hide' === $version->edition->content_policy || MarketPages::uses_market_pages( $version->edition, $document ) ) {
				$own_only[ $version->edition->id ] = $version;
			}
		}

		if ( array() === $own_only ) {
			return array();
		}

		$empty = array();

		if ( RequestType::TERM === $type ) {
			foreach ( $own_only as $id => $version ) {
				$empty[ $id ] = self::term_lists_nothing( $version );
			}

			return $empty;
		}

		$queried = $query->get_queried_object();
		$own     = PageFacts::editions_with_own(
			RequestType::POST_TYPE_ARCHIVE === $type ? self::post_type_of( $query ) : array( 'post' ),
			$others,
			RequestType::AUTHOR === $type && $queried instanceof WP_User ? (int) $queried->ID : 0,
			RequestType::DATE === $type ? PageFacts::date_range( $query ) : array()
		);

		foreach ( array_keys( $own_only ) as $id ) {
			$empty[ $id ] = false === ( $own[ $id ] ?? true );
		}

		return $empty;
	}

	/**
	 * Whether a term version lists nothing in its edition. Its robots answer
	 * already says so (`no_own_content`, from the term's own count that came
	 * with its counterparts); only when an earlier reason decided that answer
	 * (a site that is not public, a hidden edition) are the term's own counts
	 * read.
	 *
	 * @param Alternate $version A term archive's version.
	 * @return bool
	 */
	private static function term_lists_nothing( Alternate $version ): bool {
		if ( IndexabilityVerdict::NO_OWN_CONTENT === $version->verdict->reason ) {
			return true;
		}

		if ( ! in_array( $version->verdict->reason, array( IndexabilityVerdict::BLOG_NOT_PUBLIC, IndexabilityVerdict::HIDDEN_EDITION ), true ) ) {
			return false;
		}

		$term = null !== $version->object_ref && ! $version->object_ref->is_post() ? get_term( $version->object_ref->id ) : null;

		if ( ! $term instanceof WP_Term || OwnCounts::has_own( $term ) ) {
			return false;
		}

		return ! MarketPages::uses_market_pages( $version->edition, EditionUrls::current()->document() ) || ! ( new MarketTerms() )->lists_something( $term, $version->edition );
	}

	/**
	 * Equivalents of a page's post or term in other editions the viewer may
	 * see, from its `_sitechorus_equivalents` meta (edition ID => object ID).
	 * A post's come from `Content\Equivalents`, which leaves out a post that
	 * is no longer in the language it was named for.
	 *
	 * @param mixed   $queried The page's queried object.
	 * @param Edition $edition The page's edition.
	 * @return list<Alternate>
	 */
	private function equivalents( mixed $queried, Edition $edition ): array {
		$ref = self::translatable_ref( $queried );

		if ( null === $ref ) {
			return array();
		}

		$stored   = $ref->is_post() ? Equivalents::of( $ref->id ) : get_metadata( $ref->kind, $ref->id, GroupMeta::EQUIVALENTS, true );
		$document = EditionUrls::current()->document();
		$found    = array();

		foreach ( is_array( $stored ) ? $stored : array() as $edition_id => $object_id ) {
			$other = is_string( $edition_id ) ? $document->find( $edition_id ) : null;

			if ( null === $other || $other->id === $edition->id || ! is_numeric( $object_id ) || ! self::visible( $other, $document ) ) {
				continue;
			}

			$version = $ref->is_post() ? $this->post_version( (int) $object_id, $other ) : $this->term_version( (int) $object_id, $other, null );

			if ( null !== $version ) {
				$found[ $other->id ] = $version;
			}
		}

		return self::in_order( $found, $document );
	}

	/**
	 * Versions of a single post, page or entry: its group's members, or for
	 * a post without an index row (the main language's, not assigned yet)
	 * that post itself, which a market language may show.
	 *
	 * @param WP_Post   $post   The page's post.
	 * @param Edition[] $others Other editions.
	 * @phpstan-param list<Edition> $others
	 * @return array<string,Alternate>
	 */
	private function singular_versions( WP_Post $post, array $others ): array {
		$ref = self::translatable_ref( $post );

		if ( null === $ref ) {
			return array();
		}

		$members  = $this->counterparts->members( $ref );
		$document = EditionUrls::current()->document();
		$found    = array();

		foreach ( $others as $other ) {
			$member  = array() === $members && $document->is_main( $other->id ) ? array( 'id' => $ref->id ) : Counterparts::in_edition( $members, $other->id );
			$version = null === $member ? null : $this->post_version( $member['id'], $other );

			if ( null !== $version ) {
				$found[ $other->id ] = $version;
			}
		}

		// Market pages, in place of a draft member there.
		return $this->market_versions( $post, $others ) + $found;
	}

	/**
	 * What market languages show of a post's or term's group, among some
	 * editions: for each market language where the group is shown (public
	 * view), the member shown there at its market address, indexable when
	 * that post or term is. A hidden market language, among the editions
	 * only for those who may see it, shows what they see there, never
	 * indexable. Nothing on a site without market pages, which makes no
	 * query here.
	 *
	 * @param WP_Post|WP_Term $item     Any member of the group.
	 * @param Edition[]       $editions Editions.
	 * @phpstan-param list<Edition> $editions
	 * @return array<string,Alternate> By edition ID.
	 */
	private function market_versions( WP_Post|WP_Term $item, array $editions ): array {
		$document = EditionUrls::current()->document();
		$found    = array();

		foreach ( $editions as $edition ) {
			if ( ! MarketPages::uses_market_pages( $edition, $document ) ) {
				continue;
			}

			$member = $item instanceof WP_Post ? ( new MarketPages() )->shown( $item, $edition, $edition->is_live() ) : ( new MarketTerms() )->shown( $item, $edition, $edition->is_live() );

			if ( null !== $member ) {
				$found[ $edition->id ] = $this->market_version( $member, $edition );
			}
		}

		return $found;
	}

	/**
	 * A post or term archive shown in a market language as a version, marked
	 * as a market page: its market address from the explicit helpers (never
	 * the request's context), judged as the post or term is. A term archive
	 * is shown only while it lists something there.
	 *
	 * @param WP_Post|WP_Term $item   The member shown there.
	 * @param Edition         $market Market language.
	 * @return Alternate
	 */
	private function market_version( WP_Post|WP_Term $item, Edition $market ): Alternate {
		$urls = EditionUrls::current();

		if ( $item instanceof WP_Term ) {
			return new Alternate( $market, $urls->term_in( $item, $market ), $this->indexability->of_term( $item, $market, 1 ), false, true, self::ref_of( $item ), true );
		}

		return new Alternate( $market, $urls->post_in( $item, $market ), $this->indexability->of_post( $item, $market ), false, is_post_publicly_viewable( $item ), self::ref_of( $item ), true );
	}

	/**
	 * The stored front page or posts page as a market language shows it,
	 * as a market page (public view; a hidden one as those who may see it
	 * see it), or null when it shows none there.
	 *
	 * @param string  $option  `page_on_front` or `page_for_posts`.
	 * @param Edition $edition Edition.
	 * @return WP_Post|null
	 */
	private static function market_page_in( string $option, Edition $edition ): ?WP_Post {
		if ( 'page' !== FrontPages::stored( 'show_on_front' ) || ! MarketPages::uses_market_pages( $edition, EditionUrls::current()->document() ) ) {
			return null;
		}

		$page = get_post( (int) FrontPages::stored( $option ) );

		return $page instanceof WP_Post ? ( new MarketPages() )->shown( $page, $edition, $edition->is_live() ) : null;
	}

	/**
	 * Versions of an edition's home: every other edition's home, indexable
	 * by what it shows: its own front page, a front page shown there as a
	 * market page (judged as that page, and marked as one), another
	 * edition's front page in its place (never indexable), or its latest
	 * posts (when it has posts of its own).
	 *
	 * @param mixed     $queried The page's queried object.
	 * @param Edition[] $others  Other editions.
	 * @phpstan-param list<Edition> $others
	 * @return array<string,Alternate>
	 */
	private function home_versions( mixed $queried, array $others ): array {
		$ref = self::translatable_ref( $queried );

		if ( null !== $ref ) {
			// The front pages of the other editions are this page's group members.
			$this->counterparts->members( $ref );
		}

		$urls     = EditionUrls::current();
		$found    = array();
		$listings = array();

		foreach ( $others as $other ) {
			$front  = FrontPages::front_page_of( $other->id );
			$url    = $urls->home( $other );
			$market = $front > 0 ? null : self::market_page_in( 'page_on_front', $other );

			if ( $front > 0 ) {
				$page                = get_post( $front );
				$verdict             = $page instanceof WP_Post ? $this->indexability->of_post( $page, $other ) : IndexabilityVerdict::excluded( IndexabilityVerdict::NOT_PUBLISHED );
				$found[ $other->id ] = new Alternate( $other, $url, $verdict, false, true, $page instanceof WP_Post ? ObjectRef::post( $front ) : null );
			} elseif ( null !== $market ) {
				$found[ $other->id ] = new Alternate( $other, $url, $this->indexability->of_post( $market, $other ), false, true, ObjectRef::post( (int) $market->ID ), true );
			} elseif ( FrontPages::stand_in_front_page( $other->id ) > 0 ) {
				$found[ $other->id ] = new Alternate( $other, $url, $this->indexability->of_listing( $other, null, IndexabilityVerdict::STAND_IN ) );
			} else {
				$listings[ $other->id ] = array( $other, $url );
			}
		}

		return $found + $this->listing_versions( $listings, array( 'post' ) );
	}

	/**
	 * Versions of the posts page: every other edition's posts page, its
	 * home when the home lists the posts, a posts page shown there as a
	 * market page (marked as one), or another edition's posts page standing
	 * in at its address (never indexable).
	 *
	 * @param mixed     $queried The page's queried object.
	 * @param Edition[] $others  Other editions.
	 * @phpstan-param list<Edition> $others
	 * @return array<string,Alternate>
	 */
	private function posts_page_versions( mixed $queried, array $others ): array {
		$ref = self::translatable_ref( $queried );

		if ( null !== $ref ) {
			$this->counterparts->members( $ref );
		}

		$urls     = EditionUrls::current();
		$found    = array();
		$listings = array();

		foreach ( $others as $other ) {
			$posts_page = FrontPages::posts_page_of( $other->id );
			$home_lists = $posts_page <= 0 && 0 === FrontPages::front_page_of( $other->id ) && 0 === FrontPages::stand_in_front_page( $other->id );
			// The edition's own posts page, else one shown there as a market page.
			$page   = $posts_page > 0 ? get_post( $posts_page ) : ( $home_lists ? null : self::market_page_in( 'page_for_posts', $other ) );
			$market = $posts_page <= 0;

			if ( $page instanceof WP_Post ) {
				$link    = $urls->post_in( $page, $other );
				$verdict = $this->indexability->of_post( $page, $other );

				if ( $verdict->indexable ) {
					$listings[ $other->id ] = array( $other, $link, ObjectRef::post( (int) $page->ID ), $market );
				} else {
					$found[ $other->id ] = new Alternate( $other, $link, $verdict, false, is_post_publicly_viewable( $page ), ObjectRef::post( (int) $page->ID ), $market );
				}
			} elseif ( $home_lists ) {
				$listings[ $other->id ] = array( $other, $urls->home( $other ) );
			} elseif ( $posts_page <= 0 ) {
				$stand_in = FrontPages::stand_in_posts_page( $other->id );
				$link     = $stand_in > 0 ? get_permalink( $stand_in ) : false;

				if ( is_string( $link ) ) {
					$found[ $other->id ] = new Alternate( $other, $urls->localize( $link, $other ), $this->indexability->of_listing( $other, null, IndexabilityVerdict::STAND_IN ) );
				}
			}//end if
		}//end foreach

		return $found + $this->listing_versions( $listings, array( 'post' ) );
	}

	/**
	 * Versions of a term archive: the archives of the group's member terms,
	 * or for a term without an index row (the main language's, not assigned
	 * yet) that term itself, and those market languages show at their own
	 * address.
	 *
	 * @param WP_Term   $term   The page's term.
	 * @param Edition[] $others Other editions.
	 * @phpstan-param list<Edition> $others
	 * @return array<string,Alternate>
	 */
	private function term_versions( WP_Term $term, array $others ): array {
		$ref = self::translatable_ref( $term );

		if ( null === $ref ) {
			return array();
		}

		$members  = $this->counterparts->members( $ref );
		$document = EditionUrls::current()->document();
		$found    = array();

		foreach ( $others as $other ) {
			$member  = Counterparts::in_edition( $members, $other->id );
			$version = match ( true ) {
				null !== $member => $this->term_version( $member['id'], $other, $member['own'] ),
				array() === $members && $document->is_main( $other->id ) => $this->term_version( $ref->id, $other, null ),
				default => null,
			};

			if ( null !== $version ) {
				$found[ $other->id ] = $version;
			}
		}

		return $this->market_versions( $term, $others ) + $found;
	}

	/**
	 * Versions of a page that is the same address in every edition (post
	 * type, author and date archives, search results). Of an archive that
	 * lists only posts of types that are not translated, search engines list
	 * the main language's version.
	 *
	 * @param string            $url    The page's first page in its own edition.
	 * @param Edition[]         $others Other editions.
	 * @phpstan-param list<Edition> $others
	 * @param list<string>|null $types  Post types the page lists, when it is indexable only with posts of its own.
	 * @param int               $author Author the page lists, 0 for any.
	 * @param string|null       $reason Reason none of them is indexable, if any.
	 * @return array<string,Alternate>
	 */
	private function archive_versions( string $url, array $others, ?array $types = null, int $author = 0, ?string $reason = null ): array {
		if ( '' === $url ) {
			return array();
		}

		$listings = array();

		foreach ( $others as $other ) {
			$listings[ $other->id ] = array( $other, BaseLinks::same_address_in( $url, $other ) );
		}

		$shared = null === $reason && null !== $types && SharedContent::are_post_types( $types );

		if ( null === $types || null !== $reason || $shared ) {
			$found = array();

			foreach ( $listings as $id => list( $other, $address ) ) {
				$found[ $id ] = new Alternate( $other, $address, $this->indexability->of_listing( $other, null, $shared && SharedContent::is_listed_elsewhere( $other ) ? IndexabilityVerdict::SHARED_CONTENT : $reason ) );
			}

			return $found;
		}

		return $this->listing_versions( $listings, $types, $author );
	}

	/**
	 * Versions that list posts, indexable when their edition has posts of
	 * its own of the types listed, with one query for all of them.
	 *
	 * @param array<string,array{0:Edition,1:string,2?:ObjectRef,3?:bool}> $listings Edition, address, the page that lists them (a posts page) and whether that page is a market page, by edition ID.
	 * @param string[]                                                     $types    Post types listed.
	 * @phpstan-param list<string> $types
	 * @param int                                                          $author   Author listed, 0 for any.
	 * @return array<string,Alternate>
	 */
	private function listing_versions( array $listings, array $types, int $author = 0 ): array {
		if ( array() === $listings ) {
			return array();
		}

		$own   = PageFacts::editions_with_own( $types, array_map( 'strval', array_keys( $listings ) ), $author );
		$found = array();

		foreach ( $listings as $id => $listing ) {
			$found[ $id ] = new Alternate( $listing[0], $listing[1], $this->indexability->of_listing( $listing[0], $own[ $id ] ?? false ), false, true, $listing[2] ?? null, $listing[3] ?? false );
		}

		return $found;
	}

	/**
	 * A post in an edition as a version, at its address in that edition
	 * from the explicit helper: `get_permalink()` follows the request, and
	 * on a market page would give the post's market address.
	 *
	 * @param int     $post_id Post ID.
	 * @param Edition $edition Its edition.
	 * @return Alternate|null
	 */
	private function post_version( int $post_id, Edition $edition ): ?Alternate {
		$post = get_post( $post_id );

		if ( ! $post instanceof WP_Post ) {
			return null;
		}

		return new Alternate( $edition, EditionUrls::current()->post_in( $post, $edition ), $this->indexability->of_post( $post, $edition ), false, is_post_publicly_viewable( $post ), ObjectRef::post( (int) $post->ID ) );
	}

	/**
	 * A term's archive in an edition as a version, at its address there from
	 * the explicit helper: `get_term_link()` follows the request, and on a
	 * market term archive would give the term's market address.
	 *
	 * @param int      $term_id   Term ID.
	 * @param Edition  $edition   Its edition.
	 * @param int|null $own_count Its own count, when known.
	 * @return Alternate|null
	 */
	private function term_version( int $term_id, Edition $edition, ?int $own_count ): ?Alternate {
		$term = get_term( $term_id );
		$link = $term instanceof WP_Term ? EditionUrls::current()->term_in( $term, $edition ) : '';

		if ( ! $term instanceof WP_Term || '' === $link ) {
			return null;
		}

		return new Alternate( $edition, $link, $this->indexability->of_term( $term, $edition, $own_count ), false, true, ObjectRef::term( (int) $term->term_id ) );
	}

	/**
	 * The page's own address with its page number.
	 *
	 * @param WP_Query $query   Main query.
	 * @param string   $type    Request type.
	 * @param int      $page    Page number.
	 * @param Edition  $edition The page's edition.
	 * @return string|null
	 */
	private function address( WP_Query $query, string $type, int $page, Edition $edition ): ?string {
		$queried = $query->get_queried_object();

		$first = match ( $type ) {
			RequestType::SINGULAR          => $queried instanceof WP_Post ? get_permalink( $queried ) : false,
			RequestType::FRONT_PAGE        => EditionUrls::current()->home( $edition ),
			RequestType::POSTS_PAGE        => get_post_type_archive_link( 'post' ),
			RequestType::TERM              => $queried instanceof WP_Term ? get_term_link( $queried ) : false,
			RequestType::POST_TYPE_ARCHIVE => $this->post_type_archive( $query ),
			RequestType::AUTHOR            => $this->author_archive( $query ),
			RequestType::DATE              => $this->date_archive( $query ),
			RequestType::SEARCH            => get_search_link( get_search_query( false ) ),
			default                        => false,
		};

		if ( ! is_string( $first ) || '' === $first ) {
			return null;
		}

		if ( $query->is_singular() ) {
			$post = $queried instanceof WP_Post ? $queried : null;

			return null === $post ? $first : self::paged_post( $first, $post, $page );
		}

		return self::paged( $first, $page );
	}

	/**
	 * The first page of the post type archive the query lists.
	 *
	 * @param WP_Query $query Main query.
	 * @return string
	 */
	private function post_type_archive( WP_Query $query ): string {
		$type = self::post_type_of( $query )[0] ?? '';
		$link = '' === $type ? false : get_post_type_archive_link( $type );

		return is_string( $link ) ? $link : '';
	}

	/**
	 * The first page of the author archive the query lists.
	 *
	 * @param WP_Query $query Main query.
	 * @return string
	 */
	private function author_archive( WP_Query $query ): string {
		$author = $query->get_queried_object();

		return $author instanceof WP_User ? get_author_posts_url( (int) $author->ID, $author->user_nicename ) : '';
	}

	/**
	 * The first page of the date archive the query lists.
	 *
	 * @param WP_Query $query Main query.
	 * @return string
	 */
	private function date_archive( WP_Query $query ): string {
		$m     = (string) $query->get( 'm' );
		$year  = (int) ( '' !== $m ? substr( $m, 0, 4 ) : $query->get( 'year' ) );
		$month = (int) ( strlen( $m ) >= 6 ? substr( $m, 4, 2 ) : $query->get( 'monthnum' ) );
		$day   = (int) ( strlen( $m ) >= 8 ? substr( $m, 6, 2 ) : $query->get( 'day' ) );

		return match ( true ) {
			$query->is_day() && $year > 0     => get_day_link( $year, $month, $day ),
			$query->is_month() && $year > 0   => get_month_link( $year, $month ),
			$query->is_year() && $year > 0    => get_year_link( $year ),
			default                           => '',
		};
	}

	/**
	 * The post types a post type archive lists.
	 *
	 * @param WP_Query $query Main query.
	 * @return list<string>
	 */
	private static function post_type_of( WP_Query $query ): array {
		$queried = $query->get_queried_object();

		if ( $queried instanceof WP_Post_Type ) {
			return array( $queried->name );
		}

		$types = $query->get( 'post_type' );

		return array_values( array_filter( is_array( $types ) ? $types : array( $types ), static fn ( $type ): bool => is_string( $type ) && '' !== $type ) );
	}

	/**
	 * An archive address with a page number, as WordPress makes them, with
	 * the pagination word of the edition the address carries.
	 *
	 * @param string $url  First page.
	 * @param int    $page Page number.
	 * @return string
	 */
	public static function paged( string $url, int $page ): string {
		global $wp_rewrite;

		if ( $page < 2 ) {
			return $url;
		}

		if ( ! $wp_rewrite instanceof WP_Rewrite || ! $wp_rewrite->using_permalinks() ) {
			return add_query_arg( 'paged', $page, $url );
		}

		$parts = explode( '?', $url, 2 );
		$paged = trailingslashit( $parts[0] ) . user_trailingslashit( $wp_rewrite->pagination_base . '/' . $page, 'paged' ) . ( isset( $parts[1] ) ? '?' . $parts[1] : '' );
		$link  = BaseLinks::pagenum_link( $paged, $page );

		return is_string( $link ) ? $link : $paged;
	}

	/**
	 * A post's address with the part number of a split post, as WordPress
	 * makes its canonical address.
	 *
	 * @param string  $url  The post's address.
	 * @param WP_Post $post Post.
	 * @param int     $page Part number.
	 * @return string
	 */
	private static function paged_post( string $url, WP_Post $post, int $page ): string {
		if ( $page < 2 ) {
			return $url;
		}

		if ( '' === (string) get_option( 'permalink_structure' ) || in_array( $post->post_status, array( 'draft', 'pending' ), true ) ) {
			return add_query_arg( 'page', $page, $url );
		}

		return trailingslashit( $url ) . user_trailingslashit( (string) $page, 'single_paged' );
	}

	/**
	 * The page's own post or term: the post of a single page, the static
	 * front page or the posts page (not another edition's page standing in;
	 * a market page is the market language's page), or the term of a term
	 * archive; null for every other page.
	 *
	 * @param mixed   $queried The page's queried object.
	 * @param string  $type    Request type.
	 * @param Edition $edition The page's edition.
	 * @return ObjectRef|null
	 */
	private static function own_object( mixed $queried, string $type, Edition $edition ): ?ObjectRef {
		if ( ! in_array( $type, array( RequestType::SINGULAR, RequestType::FRONT_PAGE, RequestType::POSTS_PAGE, RequestType::TERM ), true ) ) {
			return null;
		}

		if ( $queried instanceof WP_Post && in_array( $type, array( RequestType::FRONT_PAGE, RequestType::POSTS_PAGE ), true ) && FrontPages::is_fallback_stand_in( $queried, $edition->id ) ) {
			return null;
		}

		if ( $queried instanceof WP_Post ) {
			return ObjectRef::post( (int) $queried->ID );
		}

		return $queried instanceof WP_Term ? ObjectRef::term( (int) $queried->term_id ) : null;
	}

	/**
	 * Whether the page's post or term is shown in its edition as a market
	 * page or market term archive, so the page is another language's post
	 * or term at a market address.
	 *
	 * @param mixed   $queried The page's queried object.
	 * @param Edition $edition The page's edition.
	 * @return bool
	 */
	private static function is_shown_as_market_page( mixed $queried, Edition $edition ): bool {
		if ( ! MarketPages::uses_market_pages( $edition, EditionUrls::current()->document() ) ) {
			return false;
		}

		return match ( true ) {
			$queried instanceof WP_Post => ( new MarketPages() )->is_shown( $queried, $edition ),
			$queried instanceof WP_Term => ( new MarketTerms() )->is_shown( $queried, $edition ),
			default                     => false,
		};
	}

	/**
	 * The object reference of a post or term of a translatable type.
	 *
	 * @param mixed $item Queried object.
	 * @return ObjectRef|null
	 */
	private static function translatable_ref( mixed $item ): ?ObjectRef {
		$types = new TranslatableTypes();

		if ( $item instanceof WP_Post && $types->is_post_type( $item->post_type ) ) {
			return ObjectRef::post( (int) $item->ID );
		}

		if ( $item instanceof WP_Term && $types->is_taxonomy( $item->taxonomy ) ) {
			return ObjectRef::term( (int) $item->term_id );
		}

		return null;
	}

	/**
	 * Whether the viewer may see an edition: live editions for everyone,
	 * hidden ones for people who may see them.
	 *
	 * @param Edition          $edition  Edition.
	 * @param EditionsDocument $document Editions.
	 * @return bool
	 */
	private static function visible( Edition $edition, EditionsDocument $document ): bool {
		return $edition->is_live() || $document->is_main( $edition->id ) || RequestContext::can_see_hidden();
	}

	/**
	 * Versions in edition order.
	 *
	 * @param array<string,Alternate> $versions Versions by edition ID.
	 * @param EditionsDocument        $document Editions.
	 * @return list<Alternate>
	 */
	private static function in_order( array $versions, EditionsDocument $document ): array {
		$ordered = array();

		foreach ( $document->all() as $edition ) {
			if ( isset( $versions[ $edition->id ] ) ) {
				$ordered[] = $versions[ $edition->id ];
			}
		}

		return $ordered;
	}
}
