<?php
/**
 * Whether search engines may index a page.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo;

use SiteChorus\Content\OwnCounts;
use SiteChorus\Content\PageFacts;
use SiteChorus\Editions\Edition;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Markets\MarketTerms;
use SiteChorus\Routing\EditionUrls;
use WP_Post;
use WP_Query;
use WP_Term;

/**
 * The robots answer for front-end pages and for the objects other
 * editions' pages point to, with a reason code when the answer is no.
 * Not indexable, checked in this order:
 *
 * - anything while WordPress's "Discourage search engines" setting is on
 *   (`blog_not_public`);
 * - anything in a hidden edition (`hidden_edition`);
 * - posts that are not published or whose type is not public
 *   (`not_published`);
 * - another edition's front page or posts page shown in place of a missing
 *   one (`stand_in`);
 * - archives that list nothing of their own edition on any of their pages
 *   (`no_own_content`, `Content\PageFacts`; for terms of other editions,
 *   `Content\OwnCounts`);
 * - search results (`search`), which WordPress itself marks `noindex`;
 * - posts and pages with a password (`password_protected`), the posts page
 *   included;
 * - whatever the active SEO plugin keeps out (`seo_plugin`, through an
 *   `IndexabilityAdapter`);
 * - content that is not translated, in every language but the main one
 *   (`shared_content`, `SharedContent`): search engines list it at its
 *   address in the main language.
 *
 * A page the site serves from its own rewrite rules is judged by its
 * language, the password of the page that carries it and the SEO plugin
 * alone (`of_route()`).
 *
 * Date archives, author archives with posts of their own and later pages
 * of archives are indexable unless one of these applies. Whether a page
 * takes part in hreflang is a separate question (`RequestType`).
 */
final class Indexability {

	/**
	 * What the active SEO plugin says.
	 *
	 * @var IndexabilityAdapter
	 */
	private IndexabilityAdapter $adapter;

	/**
	 * Create the service.
	 *
	 * @param IndexabilityAdapter|null $adapter What the active SEO plugin says; the filtered default when null.
	 */
	public function __construct( ?IndexabilityAdapter $adapter = null ) {
		$this->adapter = $adapter ?? self::adapter();
	}

	/**
	 * The adapter of the active SEO plugin: `NoSeoPlugin` unless the
	 * `sitechorus_indexability_adapter` filter returns another one.
	 *
	 * @return IndexabilityAdapter
	 */
	public static function adapter(): IndexabilityAdapter {
		$adapter = apply_filters( 'sitechorus_indexability_adapter', null );

		return $adapter instanceof IndexabilityAdapter ? $adapter : new NoSeoPlugin();
	}

	/**
	 * The adapter this service asks.
	 *
	 * @return IndexabilityAdapter
	 */
	public function plugin(): IndexabilityAdapter {
		return $this->adapter;
	}

	/**
	 * Whether WordPress's "Discourage search engines" setting is on.
	 *
	 * @return bool
	 */
	public static function discouraged(): bool {
		return '0' === (string) get_option( 'blog_public', '1' );
	}

	/**
	 * The answer for a front-end page.
	 *
	 * @param WP_Query  $query   The page's main query, after it ran.
	 * @param Edition   $edition The page's edition.
	 * @param PageFacts $facts   Facts of the page.
	 * @param bool      $shared  Whether the page shows content that is not translated, outside the main language.
	 * @return IndexabilityVerdict
	 */
	public function of_page( WP_Query $query, Edition $edition, PageFacts $facts, bool $shared = false ): IndexabilityVerdict {
		$queried = $query->get_queried_object();
		$base    = $this->of_edition( $edition );

		if ( null !== $base ) {
			return $base;
		}

		if ( $query->is_singular() && $queried instanceof WP_Post && ! is_post_publicly_viewable( $queried ) ) {
			return IndexabilityVerdict::excluded( IndexabilityVerdict::NOT_PUBLISHED );
		}

		if ( $facts->stand_in ) {
			return IndexabilityVerdict::excluded( IndexabilityVerdict::STAND_IN );
		}

		if ( false === $facts->own_content ) {
			return IndexabilityVerdict::excluded( IndexabilityVerdict::NO_OWN_CONTENT );
		}

		if ( $query->is_search() ) {
			return IndexabilityVerdict::excluded( IndexabilityVerdict::SEARCH );
		}

		// The posts page too, not only singular pages: `of_post()` answers for it as another edition's version, and both sides must agree.
		if ( $queried instanceof WP_Post && '' !== $queried->post_password ) {
			return IndexabilityVerdict::excluded( IndexabilityVerdict::PASSWORD_PROTECTED );
		}

		$excluded = match ( true ) {
			$queried instanceof WP_Post && $query->is_singular() => $this->adapter->excludes_post( (int) $queried->ID ),
			$queried instanceof WP_Term                           => $this->adapter->excludes_term( (int) $queried->term_id ),
			default                                               => $this->adapter->excludes_page( $query ),
		};

		return match ( true ) {
			$excluded => IndexabilityVerdict::excluded( IndexabilityVerdict::SEO_PLUGIN ),
			$shared   => IndexabilityVerdict::excluded( IndexabilityVerdict::SHARED_CONTENT ),
			default   => IndexabilityVerdict::indexable(),
		};
	}

	/**
	 * The answer for a page the site serves from its own rewrite rules: its
	 * language's, then the password of the page that carries it, then the
	 * SEO plugin's for that page or for what WordPress's query looks like.
	 * What that query lists says nothing about the page.
	 *
	 * @param WP_Query $query   The page's main query, after it ran.
	 * @param Edition  $edition The page's edition.
	 * @return IndexabilityVerdict
	 */
	public function of_route( WP_Query $query, Edition $edition ): IndexabilityVerdict {
		$base    = $this->of_edition( $edition );
		$queried = $query->is_singular() ? $query->get_queried_object() : null;

		if ( null !== $base ) {
			return $base;
		}

		// The page that carries it asks for its password at this address too.
		if ( $queried instanceof WP_Post && '' !== $queried->post_password ) {
			return IndexabilityVerdict::excluded( IndexabilityVerdict::PASSWORD_PROTECTED );
		}

		$excluded = $queried instanceof WP_Post ? $this->adapter->excludes_post( (int) $queried->ID ) : $this->adapter->excludes_page( $query );

		return $excluded ? IndexabilityVerdict::excluded( IndexabilityVerdict::SEO_PLUGIN ) : IndexabilityVerdict::indexable();
	}

	/**
	 * The answer for a post of an edition, such as another edition's
	 * version of the page.
	 *
	 * @param WP_Post $post    Post.
	 * @param Edition $edition The post's edition.
	 * @return IndexabilityVerdict
	 */
	public function of_post( WP_Post $post, Edition $edition ): IndexabilityVerdict {
		$base = $this->of_edition( $edition );

		if ( null !== $base ) {
			return $base;
		}

		if ( ! is_post_publicly_viewable( $post ) ) {
			return IndexabilityVerdict::excluded( IndexabilityVerdict::NOT_PUBLISHED );
		}

		if ( '' !== $post->post_password ) {
			return IndexabilityVerdict::excluded( IndexabilityVerdict::PASSWORD_PROTECTED );
		}

		if ( $this->adapter->excludes_post( (int) $post->ID ) ) {
			return IndexabilityVerdict::excluded( IndexabilityVerdict::SEO_PLUGIN );
		}

		return 'page' === $post->post_type && SharedContent::archive_page( $edition->id ) === (int) $post->ID ? IndexabilityVerdict::excluded( IndexabilityVerdict::SHARED_CONTENT ) : IndexabilityVerdict::indexable();
	}

	/**
	 * The answer for a term's archive in its edition: indexable when the
	 * archive lists a published post of its own edition, or a market page in
	 * a market language (`Markets\MarketTerms`, public view). A known own
	 * count answers without reading term meta, unless descendants count too.
	 *
	 * @param WP_Term  $term      Term.
	 * @param Edition  $edition   The term's edition.
	 * @param int|null $own_count The term's own count when already known.
	 * @return IndexabilityVerdict
	 */
	public function of_term( WP_Term $term, Edition $edition, ?int $own_count = null ): IndexabilityVerdict {
		$base = $this->of_edition( $edition );

		if ( null !== $base ) {
			return $base;
		}

		$has_children = is_taxonomy_hierarchical( $term->taxonomy ) && array() !== get_term_children( (int) $term->term_id, $term->taxonomy );
		$own          = null !== $own_count && ( $own_count > 0 || ! $has_children ) ? $own_count > 0 : OwnCounts::has_own( $term );

		if ( ! $own && ! ( MarketPages::uses_market_pages( $edition, EditionUrls::current()->document() ) && ( new MarketTerms() )->lists_something( $term, $edition, true ) ) ) {
			return IndexabilityVerdict::excluded( IndexabilityVerdict::NO_OWN_CONTENT );
		}

		return $this->adapter->excludes_term( (int) $term->term_id ) ? IndexabilityVerdict::excluded( IndexabilityVerdict::SEO_PLUGIN ) : IndexabilityVerdict::indexable();
	}

	/**
	 * The answer for a page of an edition that has no single object: a home
	 * or posts page listing posts, a post type, author or date archive.
	 *
	 * @param Edition     $edition     Edition.
	 * @param bool|null   $own_content Whether the listing shows posts of its own; null when that does not apply.
	 * @param string|null $reason      A reason of the caller's that applies (`stand_in`, `search`, `shared_content`), else null.
	 * @return IndexabilityVerdict
	 */
	public function of_listing( Edition $edition, ?bool $own_content, ?string $reason = null ): IndexabilityVerdict {
		$base = $this->of_edition( $edition );

		if ( null !== $base ) {
			return $base;
		}

		if ( null !== $reason ) {
			return IndexabilityVerdict::excluded( $reason );
		}

		return false === $own_content ? IndexabilityVerdict::excluded( IndexabilityVerdict::NO_OWN_CONTENT ) : IndexabilityVerdict::indexable();
	}

	/**
	 * The answer every page of an edition shares: no while search engines
	 * are discouraged or the edition is hidden; null otherwise.
	 *
	 * @param Edition $edition Edition.
	 * @return IndexabilityVerdict|null
	 */
	public function of_edition( Edition $edition ): ?IndexabilityVerdict {
		if ( self::discouraged() ) {
			return IndexabilityVerdict::excluded( IndexabilityVerdict::BLOG_NOT_PUBLIC );
		}

		if ( ! $edition->is_live() && ! EditionUrls::current()->document()->is_main( $edition->id ) ) {
			return IndexabilityVerdict::excluded( IndexabilityVerdict::HIDDEN_EDITION );
		}

		return null;
	}
}
