<?php
/**
 * Why a market language does not show a page or an archive.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Markets;

use SiteChorus\Admin\Labels;
use SiteChorus\Content\ContentObjects;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionsDocument;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use WP_Post;
use WP_Term;

/**
 * The reasons behind "Not in this market" (`left_untranslated` by
 * `market`). Both rules give them with their answer (`MarketPages::reason()`,
 * `MarketTerms::reason()`), in the order a person would settle them: a kind
 * the site does not show in markets, a page left out of the market, an
 * address another page or term has there, an archive with nothing in it.
 *
 * Lists ask for all their rows at once (`of()`), which also names the page
 * or term that has the address: one query for posts and one for terms, and
 * none when no address is in the way.
 *
 * @phpstan-type TakenBy array{kind:string,id:int,edition:string,title:string}
 * @phpstan-type Reason array{market_reason:string|null,taken_by:TakenBy|null}
 */
final class MarketReasons {

	/**
	 * The post type or the taxonomy is not chosen for market pages.
	 */
	public const TYPE = 'type';

	/**
	 * The page is left out of the market ("Leave out of …"). Posts only.
	 */
	public const LEFT_OUT = 'left_out';

	/**
	 * Another page or term answers at the address it would have there.
	 */
	public const ADDRESS = 'address';

	/**
	 * Nothing in the archive is shown there. Terms only.
	 */
	public const NOTHING = 'empty';

	/**
	 * Every reason.
	 */
	public const ALL = array( self::TYPE, self::LEFT_OUT, self::ADDRESS, self::NOTHING );

	/**
	 * What an entry says that no market leaves out.
	 */
	public const NONE = array(
		'market_reason' => null,
		'taken_by'      => null,
	);

	/**
	 * Why originals and unlinked objects are not in market languages, with
	 * the page or term that has the address in the way. One the reader may
	 * not read is not named.
	 *
	 * @param Actor            $actor    Who reads.
	 * @param array            $pairs    Each object with its market language, by any key.
	 * @phpstan-param array<string,array{ObjectRef,Edition}> $pairs
	 * @param EditionsDocument $document Editions.
	 * @return array<string,array{market_reason:string|null,taken_by:array{kind:string,id:int,edition:string,title:string}|null}> By the same keys.
	 */
	public static function of( Actor $actor, array $pairs, EditionsDocument $document ): array {
		$reasons = array();
		$kept    = array();

		foreach ( $pairs as $key => list( $ref, $market ) ) {
			$object = $ref->is_post() ? get_post( $ref->id ) : get_term( $ref->id );
			$reason = match ( true ) {
				$object instanceof WP_Post => ( new MarketPages() )->reason( $object, $market, $document ),
				$object instanceof WP_Term => ( new MarketTerms() )->reason( $object, $market, $document ),
				default                    => null,
			};

			$reasons[ $key ] = array(
				'market_reason' => $reason,
				'taken_by'      => null,
			);

			if ( self::ADDRESS === $reason ) {
				$kept[ $ref->kind ][ $key ] = match ( true ) {
					$object instanceof WP_Post => ( new MarketPages() )->kept_out( $object, $market, $document ),
					$object instanceof WP_Term => ( new MarketTerms() )->kept_out( $object, $market, $document ),
					default                    => null,
				};
			}
		}//end foreach

		foreach ( $kept as $kind => $versions ) {
			foreach ( self::holders( $kind, array_filter( $versions ) ) as $key => list( $id, $edition ) ) {
				$holder = ( new ContentObjects() )->find( new ObjectRef( $kind, $id ) );

				if ( null !== $holder && ( new Policy() )->can_read( $actor, $holder ) ) {
					$reasons[ $key ] = array(
						'market_reason' => self::ADDRESS,
						'taken_by'      => array(
							'kind'    => $kind,
							'id'      => $id,
							'edition' => $edition,
							'title'   => (string) Labels::plain_title( $holder ),
						),
					);
				}
			}
		}

		return $reasons;
	}

	/**
	 * The posts or terms that have the addresses of some versions, in one
	 * query: of the languages an address reaches before the version, the
	 * first with one that is in the way there.
	 *
	 * @param string $kind     `post` or `term`.
	 * @param array  $versions The versions kept out (`kept_out()`), by any key.
	 * @phpstan-param array<string,array{id:int,before:list<string>}> $versions
	 * @return array<string,array{int,string}> ID and language ID by the same keys.
	 */
	private static function holders( string $kind, array $versions ): array {
		if ( array() === $versions ) {
			return array();
		}

		$ids      = array_values( array_unique( array_column( $versions, 'id' ) ) );
		$editions = array_values( array_unique( array_merge( ...array_column( $versions, 'before' ) ) ) );
		$paths    = ObjectRef::POST === $kind ? SamePath::holders( $ids, $editions ) : SamePath::term_holders( $ids, $editions );
		$holders  = array();

		foreach ( $versions as $key => $version ) {
			$holders[ $key ] = SamePath::first_in_the_way( $paths[ $version['id'] ] ?? array(), $version['before'] );
		}

		$holders = array_filter( $holders );
		$found   = array_values( array_unique( array_column( $holders, 0 ) ) );

		if ( ObjectRef::POST === $kind ) {
			_prime_post_caches( $found, false, false );
		} else {
			_prime_term_caches( $found, false );
		}

		return $holders;
	}
}
