<?php
/**
 * Which other editions stand in for content an edition does not have.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Query;

use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionsDocument;
use SiteChorus\Editions\FallbackChain;
use SiteChorus\Markets\MarketPages;

/**
 * A listing of one edition that fills up with other editions' content: the
 * edition's own objects, plus, for every translation group without a member
 * a visitor can see in the edition (published), the group's visible member in
 * the first stand-in edition that has one. Objects of the stand-in editions
 * that belong to no group stand in too. So each group appears at most once.
 *
 * Under the `fallback` content policy the stand-in editions are the rest of
 * the edition's fallback chain, as far as the visitor may see them
 * (`Editions\FallbackChain`, which ends with the main edition). Under
 * `market_pages` they are the editions of that chain with its base
 * language, and only posts of the chosen types stand in, as market pages
 * (`Markets\MarketPages`). A post kept only in its own language (role
 * `market_only`) stands in nowhere. Site-building content (templates,
 * template parts, synced patterns, navigation) always falls back to the
 * main edition. Immutable.
 */
final class FallbackSelection {

	/**
	 * Alias of the index table inside the conditions' subqueries.
	 */
	private const MEMBER_ALIAS = 'sitechorus_fm';

	/**
	 * Alias of the posts table inside the conditions' subqueries.
	 */
	private const POST_ALIAS = 'sitechorus_fp';

	/**
	 * Create a selection.
	 *
	 * @param string            $edition   Edition the listing is for.
	 * @param string[]          $stand_ins Editions whose objects stand in, in order.
	 * @phpstan-param list<string> $stand_ins
	 * @param list<string>|null $types     Post types whose posts stand in, as market pages; null for every type (fallback).
	 * @param bool              $always    Whether every member stands in, whatever its role (site-building content).
	 */
	public function __construct( public readonly string $edition, public readonly array $stand_ins, public readonly ?array $types = null, private readonly bool $always = false ) {
	}

	/**
	 * The selection of an edition under its content policy, or null when its
	 * listings show only its own content (`hide`, `market_pages` without a
	 * chosen type or a language of its base language to show, or the main
	 * edition).
	 *
	 * @param Edition          $edition      Edition.
	 * @param EditionsDocument $document     Editions.
	 * @param bool             $hides_hidden Whether hidden editions are left out for the current user.
	 * @return self|null
	 */
	public static function for_edition( Edition $edition, EditionsDocument $document, bool $hides_hidden ): ?self {
		if ( $document->is_main( $edition->id ) ) {
			return null;
		}

		if ( 'fallback' === $edition->content_policy ) {
			$chain = FallbackChain::of( $edition, $document, $hides_hidden );

			return new self( $edition->id, array_values( array_map( static fn ( Edition $stand_in ): string => $stand_in->id, array_slice( $chain, 1 ) ) ) );
		}

		if ( ! MarketPages::uses_market_pages( $edition, $document ) ) {
			return null;
		}

		$stand_ins = MarketPages::stand_ins( $edition, $document, $hides_hidden );
		$types     = array() === $stand_ins ? array() : MarketPages::types();

		return array() === $types ? null : new self( $edition->id, $stand_ins, $types );
	}

	/**
	 * Whether the stand-ins are market pages.
	 *
	 * @return bool
	 */
	public function is_market(): bool {
		return null !== $this->types;
	}

	/**
	 * The selection for site-building content in an edition: its own
	 * members, else the main edition's. Null for the main edition itself.
	 *
	 * @param string           $edition  Edition ID.
	 * @param EditionsDocument $document Editions.
	 * @return self|null
	 */
	public static function always( string $edition, EditionsDocument $document ): ?self {
		if ( $document->is_main( $edition ) || ! $document->has( $edition ) ) {
			return null;
		}

		return new self( $edition, array( $document->main()->id ), null, true );
	}

	/**
	 * Editions whose members a listing of this selection may show: the
	 * edition first, then the stand-ins.
	 *
	 * @return list<string>
	 */
	public function editions(): array {
		return array_values( array_unique( array_merge( array( $this->edition ), $this->stand_ins ) ) );
	}

	/**
	 * The SQL condition on a post joined with its index row: the edition's
	 * posts, plus each stand-in edition's posts that belong to no group or
	 * whose group has no published member in the edition or an earlier
	 * stand-in edition. A missing index row counts as the main edition and no
	 * group. Post status is left to the query itself. A post kept only in its
	 * own language never stands in. Market pages must also be of a chosen type,
	 * not left out of the market, and the page its market address shows
	 * (`MarketPages::listing_condition()`), which reads the listed post.
	 *
	 * @param string           $alias       Alias of the joined index table.
	 * @param string           $index_table Index table name.
	 * @param string           $posts_table Posts table name.
	 * @param EditionsDocument $document    Editions.
	 * @param string           $listed      Reference of the listed posts (its alias, or the table name when it has none); the posts table by default.
	 * @return string
	 */
	public function condition( string $alias, string $index_table, string $posts_table, EditionsDocument $document, string $listed = '' ): string {
		$column    = $alias . '.edition';
		$group     = $alias . '.group_id';
		$own       = (string) ( new EditionSelection( array( $this->edition ) ) )->condition( $column, $document );
		$parts     = array( $own );
		$preceding = array( $this->edition );

		foreach ( $this->stand_ins as $stand_in ) {
			if ( in_array( $stand_in, $preceding, true ) ) {
				continue;
			}

			$in_edition = (string) ( new EditionSelection( array( $stand_in ) ) )->condition( $column, $document );
			$member     = self::MEMBER_ALIAS;
			$post       = self::POST_ALIAS;
			$visible    = "SELECT 1 FROM `{$index_table}` AS {$member} INNER JOIN {$posts_table} AS {$post} ON {$post}.ID = {$member}.object_id"
				. " WHERE {$member}.object_type = '" . ObjectRef::POST . "' AND {$member}.group_id = {$group}"
				. " AND {$member}.edition IN (" . EditionSelection::quoted( $preceding ) . ") AND {$post}.post_status = 'publish'";

			$may_stand = match ( true ) {
				null !== $this->types => ' AND ' . MarketPages::listing_condition( $this->edition, $this->types, '' === $listed ? $posts_table : $listed, $alias, $index_table, $preceding ),
				$this->always         => '',
				default               => " AND COALESCE({$alias}.role, '') <> '" . GroupMeta::ROLE_MARKET_ONLY . "'",
			};

			$parts[]     = "({$in_edition}{$may_stand} AND ({$group} IS NULL OR {$group} = '' OR NOT EXISTS ({$visible})))";
			$preceding[] = $stand_in;
		}//end foreach

		return '(' . implode( ' OR ', $parts ) . ')';
	}

	/**
	 * Whether a listing of this selection shows anything beyond the edition.
	 *
	 * @return bool
	 */
	public function has_stand_ins(): bool {
		return array() !== array_diff( $this->stand_ins, array( $this->edition ) );
	}
}
