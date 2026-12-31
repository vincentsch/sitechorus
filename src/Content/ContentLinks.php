<?php
/**
 * Links in content lead to the page's own language.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Editions\Edition;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Markets\MarketTerms;
use SiteChorus\Routing\AddressResolver;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Routing\RequestContext;
use WP_HTML_Tag_Processor;
use WP_Post;
use WP_Term;

/**
 * When a post is served, a link in its content, its excerpt or a
 * translated custom field to a page of another language leads to that
 * page's version in the post's own language, when that version is a
 * published post or a term. The post's own language decides
 * (`ObjectEditions::of_post()`), also in REST answers and feeds, where no
 * page language exists; the rule is the same in every language, the main
 * one included. Addresses of other sites, addresses the link index has not
 * resolved (waiting or `"404"`) and addresses that show no post or term
 * stay as they are; the query string and the fragment are kept, without an
 * argument that names the old language.
 *
 * - `the_content` at priority 50 (after blocks, shortcodes and image tags,
 *   before the fallback notice at 99), except while `get_the_excerpt`
 *   runs: that is `wp_trim_excerpt()` making an excerpt from the content,
 *   which keeps no links;
 * - `get_the_excerpt` at 20, after `wp_trim_excerpt()`;
 * - `get_post_metadata` at 99, on front-end pages only, for the custom
 *   fields the post's index found addresses in: a field whose whole value
 *   is an address is replaced as a whole, a field that holds HTML has its
 *   links changed. A field another filter answers is left alone.
 *
 * Only the `href` of `<a>` elements changes (`WP_HTML_Tag_Processor`).
 * Nothing runs in the admin, in SiteChorus's own reading of stored fields
 * (`stored()`: segmenting, saves, baselines and What changed read what is
 * stored), or while switched to another site of a network, so parts,
 * baselines and hashes never see a mapped address and nothing mapped is
 * ever saved.
 *
 * A version in a hidden language is used only on that language's own
 * pages, which only people who may see it are served: a post of a hidden
 * language maps nothing for anyone else (WP-Cron and WP-CLI see every
 * language), and a page of a live language maps into its own language only.
 *
 * Reading the index costs no query (WordPress loads post meta with the
 * post). The versions come from `Content\Counterparts`, which
 * `Seo\Alternates::prime()` filled for every main-query post in its one
 * batch; a post whose links all point to its own language looks nothing
 * up. The answers are remembered for the request (`forget()` with
 * `CurrentRequest::forget()`).
 *
 * Market pages: served in a language that shows market pages, a post
 * shown there as a market page maps its links into that language, as the
 * language's own posts do, and a link whose target has no published
 * version there but is shown there as a market page or market term archive
 * leads to its market address. Any other link stays as written.
 *
 * `url()` gives the same answer for any address, for `sitechorus_url()`
 * and `wpml_permalink`.
 */
final class ContentLinks {

	/**
	 * SiteChorus's own reads of stored fields running right now.
	 *
	 * @var int
	 */
	private static int $stored = 0;

	/**
	 * Whether the custom field filter is reading stored fields itself.
	 *
	 * @var bool
	 */
	private static bool $reading = false;

	/**
	 * The mapped addresses of each post served in this request, by site and
	 * post ID: index key => the version's address.
	 *
	 * @var array<string,array<string,string>>
	 */
	private static array $memo = array();

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_filter( 'the_content', array( self::class, 'content' ), 50, 1 );
		add_filter( 'get_the_excerpt', array( self::class, 'excerpt' ), 20, 2 );
		// Late, so a filter that answers a field itself (media texts, menu items) is left alone.
		add_filter( 'get_post_metadata', array( self::class, 'field' ), 99, 4 );
	}

	/**
	 * Forget what this request mapped.
	 */
	public static function forget(): void {
		self::$memo = array();
	}

	/**
	 * Read stored fields as they are stored, with no address mapped: for
	 * SiteChorus's own reading of posts.
	 *
	 * @template T
	 * @param callable():T $read The read.
	 * @return T
	 */
	public static function stored( callable $read ): mixed {
		++self::$stored;

		try {
			return $read();
		} finally {
			--self::$stored;
		}
	}

	/**
	 * `the_content`: map the links of the post being shown.
	 *
	 * @param mixed $content Content.
	 * @return mixed
	 */
	public static function content( mixed $content ): mixed {
		if ( ! is_string( $content ) || false === stripos( $content, '<a' ) || doing_filter( 'get_the_excerpt' ) || ! self::applies() ) {
			return $content;
		}

		$post = get_post();

		return $post instanceof WP_Post ? self::map_html( $content, $post ) : $content;
	}

	/**
	 * `get_the_excerpt`: map the links of an excerpt written by hand.
	 *
	 * @param mixed $excerpt Excerpt.
	 * @param mixed $post    Post.
	 * @return mixed
	 */
	public static function excerpt( mixed $excerpt, mixed $post = null ): mixed {
		if ( ! is_string( $excerpt ) || false === stripos( $excerpt, '<a' ) || ! self::applies() ) {
			return $excerpt;
		}

		$post = $post instanceof WP_Post ? $post : get_post();

		return $post instanceof WP_Post ? self::map_html( $excerpt, $post ) : $excerpt;
	}

	/**
	 * `get_post_metadata` on front-end pages: a translated custom field the
	 * post's index found addresses in, with them mapped. Null (WordPress
	 * reads the field itself) for every other field.
	 *
	 * @param mixed $value     The value so far, null for none.
	 * @param mixed $object_id Post ID.
	 * @param mixed $meta_key  Meta key.
	 * @param mixed $single    Whether one value is asked for.
	 * @return mixed
	 */
	public static function field( mixed $value, mixed $object_id, mixed $meta_key, mixed $single = false ): mixed {
		if ( null !== $value || ! is_numeric( $object_id ) || ! is_string( $meta_key ) || '' === $meta_key || LinkIndex::META === $meta_key || LinkIndex::PENDING_META === $meta_key || self::$reading || ! RequestContext::is_front() || ! self::applies() ) {
			return $value;
		}

		$post_id = (int) $object_id;

		self::$reading = true;

		try {
			$stored = wp_cache_get( $post_id, 'post_meta' );

			if ( ! is_array( $stored ) ) {
				$cached = wp_cache_get( $post_id, 'posts' );

				// Only a post of a translated type that is already loaded can hold an index.
				if ( ! is_object( $cached ) || ! isset( $cached->post_type ) || ! ( new TranslatableTypes() )->is_post_type( (string) $cached->post_type ) ) {
					return $value;
				}

				// The same query WordPress makes for this read right after.
				$loaded = update_meta_cache( 'post', array( $post_id ) );
				$stored = is_array( $loaded ) && is_array( $loaded[ $post_id ] ?? null ) ? $loaded[ $post_id ] : array();
			}

			if ( ! isset( $stored[ LinkIndex::META ] ) ) {
				return $value;
			}

			$index = LinkIndex::valid( $stored[ LinkIndex::META ][0] ?? null );

			if ( null === $index || ! isset( $index['meta'][ $meta_key ] ) || ! is_array( $stored[ $meta_key ] ?? null ) ) {
				return $value;
			}

			$post = get_post( $post_id );

			if ( ! $post instanceof WP_Post ) {
				return $value;
			}

			$values  = array_map( 'maybe_unserialize', $stored[ $meta_key ] );
			$mapped  = array();
			$changed = false;

			foreach ( $values as $raw ) {
				$new      = is_string( $raw ) ? self::map_field( $raw, $post, $index['meta'][ $meta_key ] ) : $raw;
				$changed  = $changed || $new !== $raw;
				$mapped[] = $new;
			}
		} finally {
			self::$reading = false;
		}//end try

		if ( ! $changed || array() === $mapped ) {
			return $value;
		}

		// WordPress takes the first value of a list for a single value.
		return $single ? array( $mapped[0] ) : $mapped;
	}

	/**
	 * HTML with its links to pages of other languages leading to their
	 * versions in the post's language.
	 *
	 * @param string  $html HTML of the post.
	 * @param WP_Post $post The post it belongs to.
	 * @return string
	 */
	public static function map_html( string $html, WP_Post $post ): string {
		$map = self::map_of( $post );

		if ( array() === $map || false === stripos( $html, '<a' ) ) {
			return $html;
		}

		$tags    = new WP_HTML_Tag_Processor( $html );
		$changed = false;

		while ( $tags->next_tag( array( 'tag_name' => 'A' ) ) ) {
			$href   = $tags->get_attribute( 'href' );
			$mapped = is_string( $href ) ? self::mapped( $href, $map ) : null;

			if ( null !== $mapped ) {
				$tags->set_attribute( 'href', $mapped );
				$changed = true;
			}
		}

		return $changed ? $tags->get_updated_html() : $html;
	}

	/**
	 * The address of the same post, page or term archive in an edition, by
	 * the rule above: the current page's index first, else
	 * `Routing\AddressResolver`. A market address leads to the post's or
	 * term's own address when its own edition is asked for. The address
	 * unchanged when it shows no post or term, has no published version in
	 * the edition, belongs to another site, or when the edition is hidden
	 * and the viewer may not see it.
	 *
	 * @param string      $url     Address.
	 * @param string|null $edition Edition ID; when null the one served: the current page's language, or the one code switched to.
	 * @return string
	 */
	public static function url( string $url, ?string $edition = null ): string {
		$document = EditionUrls::current()->document();
		$target   = null === $edition ? CurrentRequest::edition() : $document->find( $edition );
		$key      = LinkIndex::key_of( $url );

		if ( null === $target || null === $key || ! self::may_see( $target ) ) {
			return $url;
		}

		$entry   = self::page_entry( $key ) ?? AddressResolver::resolve( $url );
		$version = null === $entry ? null : self::versions( array( $entry ), $target->id )[ $entry ] ?? self::own_address( $entry, $url, $target );

		return null === $version ? $url : self::with_tail( $version, LinkIndex::tail_of( $url ) );
	}

	/**
	 * The own address of a post or term whose own edition is asked for, when
	 * the address given is one in a market language; else null.
	 *
	 * @param string  $entry  Entry naming the post or term an address shows.
	 * @param string  $url    The address.
	 * @param Edition $target Edition asked for.
	 * @return string|null
	 */
	private static function own_address( string $entry, string $url, Edition $target ): ?string {
		$urls   = EditionUrls::current();
		$named  = $urls->served_in( $url );
		$parsed = null === $named || ! MarketPages::uses_market_pages( $named, $urls->document() ) ? null : LinkIndex::parse( $entry );

		if ( null === $parsed || null === $named || $named->id === $target->id || $parsed['edition'] !== $target->id ) {
			return null;
		}

		if ( ! $parsed['ref']->is_post() ) {
			$term = get_term( $parsed['ref']->id );
			$link = $term instanceof WP_Term ? $urls->term_in( $term, $target ) : '';

			return '' === $link ? null : $link;
		}

		$post = get_post( $parsed['ref']->id );

		return $post instanceof WP_Post && 'publish' === $post->post_status ? $urls->post_in( $post, $target ) : null;
	}

	/**
	 * Whether links are mapped in this request: never in the admin, in
	 * SiteChorus's own reads, or while switched to another site.
	 *
	 * @return bool
	 */
	private static function applies(): bool {
		return 0 === self::$stored && ! RequestContext::is_admin_screen() && ! ( is_multisite() && ms_is_switched() );
	}

	/**
	 * A custom field's value with its addresses mapped: as a whole when it
	 * is one listed address, else its links.
	 *
	 * @param string  $value     Stored value.
	 * @param WP_Post $post      The post.
	 * @param array   $addresses Addresses the index found in the field.
	 * @phpstan-param list<string> $addresses
	 * @return string
	 */
	private static function map_field( string $value, WP_Post $post, array $addresses ): string {
		$whole = LinkIndex::whole_address( $value );

		if ( null !== $whole ) {
			if ( ! in_array( $whole, $addresses, true ) ) {
				return $value;
			}

			return self::mapped( trim( $value ), self::map_of( $post ) ) ?? $value;
		}

		return self::map_html( $value, $post );
	}

	/**
	 * The mapped address of one link, with its query string and fragment,
	 * or null when it stays as it is.
	 *
	 * @param string               $href Address as written.
	 * @param array<string,string> $map  Index key => the version's address.
	 * @return string|null
	 */
	private static function mapped( string $href, array $map ): ?string {
		$key = LinkIndex::key_of( $href );

		return null === $key || ! isset( $map[ $key ] ) ? null : self::with_tail( $map[ $key ], LinkIndex::tail_of( $href ) );
	}

	/**
	 * An address with the query string and fragment of the one it replaces
	 * added, without an argument that names that one's language.
	 *
	 * @param string $url  Address.
	 * @param string $tail Query string and fragment, as written.
	 * @return string
	 */
	private static function with_tail( string $url, string $tail ): string {
		$tail = '' === $tail ? '' : EditionUrls::current()->without_named_edition( $tail );

		if ( '' === $tail ) {
			return $url;
		}

		if ( str_starts_with( $tail, '?' ) && str_contains( $url, '?' ) ) {
			$tail = '&' . substr( $tail, 1 );
		}

		return $url . $tail;
	}

	/**
	 * The addresses a post's links lead to instead: index key => the
	 * version's address, for links to pages of another language with a
	 * published version in the post's language.
	 *
	 * @param WP_Post $post Post.
	 * @return array<string,string>
	 */
	private static function map_of( WP_Post $post ): array {
		$edition  = self::mapped_into( $post );
		$memo_key = get_current_blog_id() . ':' . $post->ID . ':' . $edition;

		if ( isset( self::$memo[ $memo_key ] ) ) {
			return self::$memo[ $memo_key ];
		}

		$map     = array();
		$index   = null === $edition ? null : LinkIndex::read( (int) $post->ID );
		$foreign = null === $index ? array() : self::foreign( $index['links'], $edition );

		if ( array() !== $foreign && null !== $edition && self::may_use( $edition ) ) {
			$versions = self::versions( array_values( array_unique( $foreign ) ), $edition );

			foreach ( $foreign as $address => $entry ) {
				if ( isset( $versions[ $entry ] ) ) {
					$map[ $address ] = $versions[ $entry ];
				}
			}
		}

		self::$memo[ $memo_key ] = $map;

		return $map;
	}

	/**
	 * The language a post's links lead into: the language served when it
	 * shows the post as a market page there, else the post's own.
	 *
	 * @param WP_Post $post Post.
	 * @return string|null
	 */
	private static function mapped_into( WP_Post $post ): ?string {
		$own    = ( new ObjectEditions() )->of_post( $post );
		$served = CurrentRequest::edition();

		return $served->id !== $own && ( new MarketPages() )->is_shown( $post, $served ) ? $served->id : $own;
	}

	/**
	 * Whether a post may be shown as a market page in the language served,
	 * without asking the rule: that language shows market pages, the post's
	 * type is chosen and its language is one of the served language's base
	 * languages.
	 *
	 * @param WP_Post $post    Post.
	 * @param string  $edition The post's edition.
	 * @return bool
	 */
	private static function may_be_market_page( WP_Post $post, string $edition ): bool {
		$served   = CurrentRequest::edition();
		$document = EditionUrls::current()->document();

		return $served->id !== $edition
			&& MarketPages::uses_market_pages( $served, $document )
			&& in_array( $post->post_type, MarketPages::types(), true )
			&& in_array( $edition, MarketPages::stand_ins( $served, $document, RequestContext::hides_hidden_editions() ), true );
	}

	/**
	 * The entries of an index that name a post or term of another edition
	 * than the post's, by address.
	 *
	 * @param array<string,string|null> $links   Address => entry.
	 * @param string                    $edition The post's edition.
	 * @return array<string,string>
	 */
	public static function foreign( array $links, string $edition ): array {
		$foreign = array();

		foreach ( $links as $address => $entry ) {
			$parsed = LinkIndex::parse( $entry );

			if ( null !== $parsed && null !== $entry && $parsed['edition'] !== $edition ) {
				$foreign[ $address ] = $entry;
			}
		}

		return $foreign;
	}

	/**
	 * The targets of the links of posts in other editions than their own,
	 * for one batch with the page's other objects (`Seo\Alternates::prime()`).
	 * A post that may be shown as a market page in the language served (its
	 * type is chosen and its language is one of that language's base
	 * languages) brings all its targets, since its links may lead into that
	 * language; the batch is loaded before the rule is asked.
	 *
	 * @param array $posts Posts.
	 * @phpstan-param array<mixed> $posts
	 * @return list<ObjectRef>
	 */
	public static function targets( array $posts ): array {
		$refs     = array();
		$editions = new ObjectEditions();

		foreach ( $posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}

			$edition = $editions->of_post( $post );
			$index   = null === $edition ? null : LinkIndex::read( (int) $post->ID );

			if ( null === $index || null === $edition || ! self::may_use( $edition ) ) {
				continue;
			}

			$links = self::may_be_market_page( $post, $edition ) ? array_filter( $index['links'], static fn ( mixed $entry ): bool => is_string( $entry ) ) : self::foreign( $index['links'], $edition );

			foreach ( $links as $entry ) {
				$parsed = LinkIndex::parse( $entry );

				if ( null !== $parsed ) {
					$refs[ $parsed['ref']->key() ] = $parsed['ref'];
				}
			}
		}//end foreach

		return array_values( $refs );
	}

	/**
	 * The addresses of the versions in an edition of the objects entries
	 * name, for those that have a published version there: entry => address.
	 *
	 * @param array  $entries Entries naming posts or terms.
	 * @phpstan-param list<string> $entries
	 * @param string $edition Edition ID.
	 * @return array<string,string>
	 */
	public static function versions( array $entries, string $edition ): array {
		$refs     = array();
		$document = EditionUrls::current()->document();
		$market   = $document->find( $edition );
		$market   = null !== $market && MarketPages::uses_market_pages( $market, $document ) ? $market : null;

		foreach ( $entries as $entry ) {
			$parsed = LinkIndex::parse( $entry );

			if ( null !== $parsed && $parsed['edition'] !== $edition ) {
				$refs[ $entry ] = $parsed['ref'];
			}
		}

		if ( array() === $refs ) {
			return array();
		}

		$members = ( new Counterparts() )->of( array_values( $refs ) );
		$found   = array();
		$pages   = null === $market ? null : self::prime_market_targets( $refs );

		foreach ( $refs as $entry => $ref ) {
			$member = Counterparts::in_edition( $members[ $ref->key() ] ?? array(), $edition );

			// A market language shows a target without its own published version as a market page, at its market address.
			if ( null !== $pages && null !== $market && $ref->is_post() && ( null === $member || 'publish' !== $member['status'] ) ) {
				$target = get_post( $ref->id );
				$shown  = $target instanceof WP_Post ? $pages->shown( $target, $market ) : null;

				if ( null !== $shown ) {
					$found[ $entry ] = EditionUrls::current()->post_in( $shown, $market );
					continue;
				}
			}

			// And so the archive of a term without one.
			if ( null !== $market && ! $ref->is_post() && null === $member ) {
				$target = get_term( $ref->id );
				$shown  = $target instanceof WP_Term ? ( new MarketTerms() )->shown( $target, $market ) : null;

				if ( null !== $shown ) {
					$found[ $entry ] = EditionUrls::current()->term_in( $shown, $market );
				}

				continue;
			}

			if ( null === $member || $member['id'] === $ref->id ) {
				continue;
			}

			$link = null;

			if ( $ref->is_post() ) {
				// Counterparts does not check the status; only a published version is linked.
				$link = 'publish' === $member['status'] ? get_permalink( $member['id'] ) : null;
			} else {
				$term = get_term( $member['id'] );
				$link = $term instanceof WP_Term ? EditionUrls::current()->own_term_address( $term ) : null;
			}

			if ( is_string( $link ) && '' !== $link ) {
				$found[ $entry ] = $link;
			}
		}//end foreach

		return $found;
	}

	/**
	 * Load the posts links lead to and what the market rule reads of them,
	 * in one batch each.
	 *
	 * @param array<string,ObjectRef> $refs Targets by entry.
	 * @return MarketPages
	 */
	private static function prime_market_targets( array $refs ): MarketPages {
		$ids   = array();
		$terms = array();

		foreach ( $refs as $ref ) {
			if ( $ref->is_post() ) {
				$ids[] = $ref->id;
			} else {
				$terms[] = $ref->id;
			}
		}

		MarketTerms::note_ids( $terms );
		$pages = new MarketPages();

		if ( array() !== $ids ) {
			_prime_post_caches( array_values( array_unique( $ids ) ), false, false );
			$pages->prime( array_values( array_filter( array_map( 'get_post', $ids ), static fn ( $post ): bool => $post instanceof WP_Post ) ) );
		}

		return $pages;
	}

	/**
	 * The entry the current page's index holds for an address, when it
	 * names a post or term.
	 *
	 * @param string $key Index key.
	 * @return string|null
	 */
	private static function page_entry( string $key ): ?string {
		$queried = RequestContext::is_front() ? get_queried_object() : null;
		$index   = $queried instanceof WP_Post ? LinkIndex::read( (int) $queried->ID ) : null;
		$entry   = $index['links'][ $key ] ?? null;

		return null === LinkIndex::parse( $entry ) ? null : $entry;
	}

	/**
	 * Whether a post of an edition maps its links for this viewer: a
	 * hidden edition's posts only for people who may see it, and in
	 * WP-Cron and WP-CLI.
	 *
	 * @param string $edition Edition ID.
	 * @return bool
	 */
	private static function may_use( string $edition ): bool {
		$found = EditionUrls::current()->document()->find( $edition );

		return null === $found || self::may_see( $found );
	}

	/**
	 * Whether the viewer may see an edition: live editions and the main
	 * one for everyone, hidden ones for people who may see them, and in
	 * WP-Cron and WP-CLI (`RequestContext::may_serve_hidden()`), as a post's
	 * own link leads there too.
	 *
	 * @param Edition $edition Edition.
	 * @return bool
	 */
	private static function may_see( Edition $edition ): bool {
		return $edition->is_live() || EditionUrls::current()->document()->is_main( $edition->id ) || RequestContext::may_serve_hidden();
	}
}
