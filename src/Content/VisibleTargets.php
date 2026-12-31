<?php
/**
 * Which translation a link on a public page may point to.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionsDocument;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Markets\MarketTerms;
use SiteChorus\Markets\SamePath;
use SiteChorus\Query\FallbackSelection;
use SiteChorus\Storage\IndexTable;
use WP_Term;

/**
 * The one rule for links to posts and terms in visitor-facing output (menus,
 * navigation blocks, later the switcher): a link points to the member of
 * the object's group in the request edition when a visitor can see it
 * (a published post, or any term, in the request edition). Otherwise the
 * edition's content policy decides: under `fallback` the link points to the
 * visible member of the first stand-in edition that has one (the edition's
 * fallback chain, skipping editions the visitor may not see, then the main
 * edition); under `market_pages` to the visible member of the first edition
 * of its chain with its base language (`MarketPages::stand_ins()`), whatever
 * kinds of pages are chosen: a post or term archive shown there as a market
 * page then links its market address (`Routing\Links`), any other post or
 * term its own address; under `hide`, and for a market language whose chain
 * has no edition of its base language, the link is left out. A draft is
 * never a target.
 *
 * @phpstan-import-type LinkCandidates from IndexTable
 */
final class VisibleTargets {

	/**
	 * Index table.
	 *
	 * @var IndexTable
	 */
	private IndexTable $index;

	/**
	 * Translatable types.
	 *
	 * @var TranslatableTypes
	 */
	private TranslatableTypes $types;

	/**
	 * Edition taxonomies.
	 *
	 * @var EditionTerms
	 */
	private EditionTerms $terms;

	/**
	 * Create the resolver.
	 *
	 * @param IndexTable|null        $index Index table.
	 * @param TranslatableTypes|null $types Translatable types.
	 * @param EditionTerms|null      $terms Edition taxonomies.
	 */
	public function __construct( ?IndexTable $index = null, ?TranslatableTypes $types = null, ?EditionTerms $terms = null ) {
		$this->index = $index ?? new IndexTable();
		$this->types = $types ?? new TranslatableTypes();
		$this->terms = $terms ?? new EditionTerms();
	}

	/**
	 * The editions whose members a link in an edition may point to, in
	 * order: the edition itself, then its stand-ins under `fallback`, or
	 * the editions of its base language under `market_pages`.
	 *
	 * @param Edition          $edition      Request edition.
	 * @param EditionsDocument $document     Editions.
	 * @param bool             $hides_hidden Whether hidden editions are left out for the visitor.
	 * @return list<string>
	 */
	public static function editions_for( Edition $edition, EditionsDocument $document, bool $hides_hidden ): array {
		if ( MarketPages::uses_market_pages( $edition, $document ) ) {
			return array_values( array_unique( array_merge( array( $edition->id ), MarketPages::stand_ins( $edition, $document, $hides_hidden ) ) ) );
		}

		$selection = FallbackSelection::for_edition( $edition, $document, $hides_hidden );

		return null === $selection ? array( $edition->id ) : $selection->editions();
	}

	/**
	 * The member a link points to: the first member, in edition order, that
	 * a visitor can see. A post member is visible when it is published; a
	 * term member always (terms have no publication state).
	 *
	 * @param array<int,array{id:int,edition:string,status:string|null}> $members  Members of the object's group, the object included.
	 * @param string[]                                                   $editions Editions in order, from editions_for().
	 * @phpstan-param list<string> $editions
	 * @return int|null Null when no member may be linked.
	 */
	public static function choose( array $members, array $editions ): ?int {
		foreach ( $editions as $edition ) {
			foreach ( $members as $member ) {
				if ( $member['edition'] === $edition && ( null === $member['status'] || 'publish' === $member['status'] ) ) {
					return $member['id'];
				}
			}
		}

		return null;
	}

	/**
	 * Targets of links to posts and terms in an edition, with one cached
	 * query for all of them. The posts' and terms' editions and the terms'
	 * rows are remembered, and in a language that shows market pages their
	 * groups for the market rule, so their links cost nothing more.
	 *
	 * Objects of types that are not translatable, and terms SiteChorus has
	 * not indexed yet, keep their link (no entry). A post of a translatable
	 * type without an index row belongs to the main edition and has no group.
	 *
	 * @param ObjectRef[]      $refs         Linked objects.
	 * @phpstan-param list<ObjectRef> $refs
	 * @param Edition          $edition      Request edition.
	 * @param EditionsDocument $document     Editions.
	 * @param bool             $hides_hidden Whether hidden editions are left out for the visitor.
	 * @return array<string,int> Object key => target ID of the same kind, 0 when the link is left out.
	 */
	public function resolve( array $refs, Edition $edition, EditionsDocument $document, bool $hides_hidden ): array {
		if ( array() === $refs ) {
			return array();
		}

		$editions   = self::editions_for( $edition, $document, $hides_hidden );
		$market     = MarketPages::uses_market_pages( $edition, $document );
		$candidates = $this->candidates( $refs, $market ? $edition : null, $hides_hidden );
		$targets    = array();
		$post_ids   = array();
		$terms      = array();

		foreach ( $refs as $ref ) {
			$found = $candidates[ $ref->key() ] ?? null;

			if ( null !== $found ) {
				$this->terms->remember_post_editions( $found['post_editions'] );
				$this->terms->remember_term_editions( $found['term_editions'] );
				self::cache_terms( $found['terms'] );

				// The market rule reads these groups when it makes the links.
				if ( $market && $ref->is_post() ) {
					MarketPages::remember_group( $found['members'] );
				} elseif ( $market ) {
					MarketTerms::remember_group( $found['members'], $found['terms'][ $ref->id ]['taxonomy'] ?? '', $edition, $hides_hidden );
				}

				$targets[ $ref->key() ] = self::choose( $found['members'], $editions ) ?? 0;

				if ( $market && ! $ref->is_post() ) {
					$terms[] = $targets[ $ref->key() ];
				}
			} elseif ( $ref->is_post() ) {
				$post_ids[] = $ref->id;
			}
		}//end foreach

		// What these groups do not answer is asked for all of them together.
		MarketTerms::note_ids( $terms );

		if ( array() !== $post_ids ) {
			_prime_post_caches( $post_ids, false, false );
		}

		foreach ( $post_ids as $post_id ) {
			$type = get_post_type( $post_id );

			if ( false === $type || ! $this->types->is_post_type( $type ) ) {
				continue;
			}

			// No edition yet: the main edition's, alone in its group.
			$member = array(
				'id'      => $post_id,
				'edition' => $document->main()->id,
				'status'  => (string) get_post_status( $post_id ),
			);

			$targets[ ObjectRef::post( $post_id )->key() ] = self::choose( array( $member ), $editions ) ?? 0;
		}

		return $targets;
	}

	/**
	 * Put the linked terms' rows into WordPress's term cache where they are
	 * missing, so their links load nothing more.
	 *
	 * @param array<int,array<string,int|string>> $terms Term rows by term ID.
	 */
	private static function cache_terms( array $terms ): void {
		$missing = array();

		foreach ( $terms as $term_id => $fields ) {
			if ( false === wp_cache_get( $term_id, 'terms' ) ) {
				$missing[] = new WP_Term( (object) $fields );
			}
		}

		if ( array() !== $missing ) {
			update_term_cache( $missing );
		}
	}

	/**
	 * The objects' group members, from the object cache or one query.
	 *
	 * @param ObjectRef[]  $refs         Objects.
	 * @phpstan-param list<ObjectRef> $refs
	 * @param Edition|null $market       Request edition, when it shows market pages.
	 * @param bool         $hides_hidden Whether hidden editions are left out for the visitor.
	 * @return array<string,array<string,mixed>>
	 * @phpstan-return array<string,LinkCandidates>
	 */
	private function candidates( array $refs, ?Edition $market, bool $hides_hidden ): array {
		$keys = array_map( static fn ( ObjectRef $ref ): string => $ref->key(), $refs );
		sort( $keys );

		// The prefix names the shape of the entries, so entries of an older shape are not read.
		$key    = 'link_targets:' . md5( implode( ',', $keys ) . '|' . $this->index->name() ) . ':' . IndexTable::last_changed() . ':' . wp_cache_get_last_changed( 'posts' ) . ':' . wp_cache_get_last_changed( 'terms' ) . SamePath::cache_key() . MarketTerms::cache_key( $market, $hides_hidden );
		$cached = wp_cache_get( $key, IndexTable::CACHE_GROUP );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$found = $this->index->link_candidates( $refs, $market, $hides_hidden );
		wp_cache_set( $key, $found, IndexTable::CACHE_GROUP );

		return $found;
	}
}
