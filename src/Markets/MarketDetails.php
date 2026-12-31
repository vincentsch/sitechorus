<?php
/**
 * Market details along a language's fallback chain, and the market hooks.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Markets;

use SiteChorus\Editions\Edition;
use SiteChorus\Editions\FallbackChain;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Routing\RequestContext;

/**
 * What the template functions `sitechorus_market()`,
 * `sitechorus_market_value()`, `sitechorus_market_entity()`,
 * `sitechorus_market_link()`, `sitechorus_market_module()` and
 * `sitechorus_legal_page()` answer. Each
 * walks the language's fallback chain (`FallbackChain`) in order, so a
 * detail or an answer German (Switzerland) lacks comes from German without
 * the site writing it. The chain skips languages the viewer may not see,
 * as on a visitor's page. Values are returned as stored; escape them at
 * output.
 */
final class MarketDetails {

	/**
	 * The fields of market details besides `data`.
	 */
	public const FIELDS = array( 'country', 'currency', 'units' );

	/**
	 * The chain of a language, the request's by default; empty for an
	 * unknown language.
	 *
	 * @param string|null $edition Language ID.
	 * @return list<Edition>
	 */
	public static function chain( ?string $edition = null ): array {
		$document = EditionUrls::current()->document();
		$language = null === $edition ? CurrentRequest::edition() : $document->find( $edition );

		return null === $language ? array() : FallbackChain::of( $language, $document, RequestContext::hides_hidden_editions() );
	}

	/**
	 * A language's market details: `country`, `currency`, `units` and each
	 * key of `data` from the nearest language of its chain where they are
	 * set, so `data` is merged along the chain, the nearer language
	 * winning. Null when no language of the chain has market details.
	 *
	 * @param string|null $edition Language ID, the request's by default.
	 * @return array{edition:string,country:string|null,currency:string|null,units:string|null,data:array<string,int|float|bool|string>}|null
	 */
	public static function of( ?string $edition = null ): ?array {
		return self::merged( self::chain( $edition ) );
	}

	/**
	 * The market details of a chain (`of()`), its first language being the
	 * one asked about: each field and each key of `data` from the nearest
	 * language that has it. Null for an empty chain and when no language of
	 * it has market details.
	 *
	 * @param Edition[] $chain Languages, nearest first.
	 * @phpstan-param list<Edition> $chain
	 * @return array{edition:string,country:string|null,currency:string|null,units:string|null,data:array<string,int|float|bool|string>}|null
	 */
	public static function merged( array $chain ): ?array {
		if ( array() === $chain ) {
			return null;
		}

		$found  = false;
		$market = array(
			'edition'  => $chain[0]->id,
			'country'  => null,
			'currency' => null,
			'units'    => null,
			'data'     => array(),
		);

		foreach ( $chain as $language ) {
			if ( null === $language->market ) {
				continue;
			}

			$found = true;

			foreach ( self::FIELDS as $field ) {
				$market[ $field ] ??= is_string( $language->market[ $field ] ?? null ) ? $language->market[ $field ] : null;
			}

			foreach ( (array) ( $language->market['data'] ?? array() ) as $key => $value ) {
				if ( ! array_key_exists( (string) $key, $market['data'] ) ) {
					$market['data'][ (string) $key ] = $value;
				}
			}
		}

		return $found ? $market : null;
	}

	/**
	 * One market detail, `country`, `currency`, `units` or a key of
	 * `data`, from the nearest language of the chain that has it.
	 *
	 * @param string      $key     Detail.
	 * @param mixed       $fallback Value when no language of the chain has it.
	 * @param string|null $edition Language ID, the request's by default.
	 * @return mixed
	 */
	public static function value( string $key, mixed $fallback = null, ?string $edition = null ): mixed {
		return self::value_in( self::chain( $edition ), $key, $fallback );
	}

	/**
	 * One market detail of a chain (`value()`): from the nearest language
	 * that has it, else the fallback.
	 *
	 * @param Edition[] $chain    Languages, nearest first.
	 * @param string    $key      Detail.
	 * @param mixed     $fallback Value when no language of the chain has it.
	 * @phpstan-param list<Edition> $chain
	 * @return mixed
	 */
	public static function value_in( array $chain, string $key, mixed $fallback = null ): mixed {
		foreach ( $chain as $language ) {
			$market = $language->market;

			if ( null === $market ) {
				continue;
			}

			if ( in_array( $key, self::FIELDS, true ) ) {
				if ( null !== ( $market[ $key ] ?? null ) ) {
					return $market[ $key ];
				}

				continue;
			}

			if ( is_array( $market['data'] ?? null ) && array_key_exists( $key, $market['data'] ) ) {
				return $market['data'][ $key ];
			}
		}

		return $fallback;
	}

	/**
	 * Something a site names per market, such as a shop or a regulator:
	 * the first answer of the filter `sitechorus_market_entity` that is not
	 * null, asked for each language of the chain in order.
	 *
	 * @param string      $key     What is asked for, in the site's own words.
	 * @param string|null $edition Language ID, the request's by default.
	 * @return mixed
	 */
	public static function entity( string $key, ?string $edition = null ): mixed {
		foreach ( self::chain( $edition ) as $language ) {
			/**
			 * Something a site names per market, such as a shop.
			 *
			 * @param mixed  $entity  Null, or an earlier answer.
			 * @param string $key     What is asked for.
			 * @param string $edition Language ID asked about.
			 */
			$entity = apply_filters( 'sitechorus_market_entity', null, $key, $language->id );

			if ( null !== $entity ) {
				return $entity;
			}
		}

		return null;
	}

	/**
	 * An address with a market's own tags, such as a partner link: the
	 * first answer of the filter `sitechorus_market_link` that changes it,
	 * asked for each language of the chain in order; the address given when
	 * none does.
	 *
	 * @param string      $url       Address.
	 * @param string      $placement Where the link sits, in the site's own words.
	 * @param string|null $edition   Language ID, the request's by default.
	 * @return string
	 */
	public static function link( string $url, string $placement = '', ?string $edition = null ): string {
		foreach ( self::chain( $edition ) as $language ) {
			/**
			 * An address with a market's tags.
			 *
			 * @param string $url       Address.
			 * @param string $placement Where the link sits.
			 * @param string $edition   Language ID asked about.
			 */
			$changed = apply_filters( 'sitechorus_market_link', $url, $placement, $language->id );

			if ( is_string( $changed ) && $changed !== $url ) {
				return $changed;
			}
		}

		return $url;
	}

	/**
	 * A module a site swaps per market, such as a box of offers or a
	 * partner form: the first answer of the filter
	 * `sitechorus_market_module` that is a non-empty string, asked for each
	 * language of the chain in order, as given; an empty string when none
	 * answers. The HTML is the site's own, escaped by the site.
	 *
	 * @param string       $type    The module, in the site's own words (`offers`).
	 * @param array<mixed> $args    What the site's module needs, passed on as given.
	 * @param string|null  $edition Language ID, the request's by default.
	 * @return string
	 */
	public static function module( string $type, array $args = array(), ?string $edition = null ): string {
		foreach ( self::chain( $edition ) as $language ) {
			/**
			 * A market's version of a module, as HTML the site escaped.
			 *
			 * @param string       $html    An empty string, or an earlier answer.
			 * @param string       $type    The module.
			 * @param array<mixed> $args    What the module needs.
			 * @param string       $edition Language ID asked about.
			 */
			$html = apply_filters( 'sitechorus_market_module', '', $type, $args, $language->id );

			if ( is_string( $html ) && '' !== $html ) {
				return $html;
			}
		}

		return '';
	}

	/**
	 * A market's legal page, such as its imprint: the first published page
	 * the filter `sitechorus_legal_page` names, asked for each language of
	 * the chain in order, or null.
	 *
	 * @param string      $role    The page's role, in the site's own words (`imprint`, `privacy`).
	 * @param string|null $edition Language ID, the request's by default.
	 * @return int|null
	 */
	public static function legal_page( string $role, ?string $edition = null ): ?int {
		foreach ( self::chain( $edition ) as $language ) {
			/**
			 * A market's legal page.
			 *
			 * @param int|null $page_id Null, or an earlier answer.
			 * @param string   $role    The page's role.
			 * @param string   $edition Language ID asked about.
			 */
			$page = apply_filters( 'sitechorus_legal_page', null, $role, $language->id );

			if ( is_numeric( $page ) && (int) $page > 0 && 'publish' === get_post_status( (int) $page ) ) {
				return (int) $page;
			}
		}

		return null;
	}
}
