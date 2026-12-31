<?php
/**
 * What a front-end address tells search engines, for the API and WP-CLI.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo;

use SiteChorus\Routing\PageRun;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Support\ServiceError;
use WP_Query;

/**
 * `GET /seo/alternates` and `wp sitechorus seo alternates`: serves a
 * front-end address of this site inside the request (no HTTP request) and
 * reports what its head prints, with both answers truthfully: whether the
 * page may be indexed (`indexable`, `reason`) and whether it prints
 * hreflang (`hreflang`, `hreflang_reason`), its canonical address (the
 * address the canonical tag names; SiteChorus prints the tag itself only
 * on indexable archives while at least two editions are live, see
 * `HeadTags`), its hreflang set (`alternates`) and `x-default`. On a site that asks search
 * engines not to index it, `as_public` reports what the page would print
 * if the site were public: the setting reads as public inside the served
 * page only, and nothing is written.
 *
 * @phpstan-type Report array{url:string,edition:string,request:string,page:int,indexable:bool,reason:string|null,hreflang:bool,hreflang_reason:string|null,canonical:string|null,alternates:list<array{edition:string,hreflang:string,url:string}>,x_default:string|null}
 */
final class PageReport {

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Create the service.
	 *
	 * @param Policy|null $policy Permission policy.
	 */
	public function __construct( ?Policy $policy = null ) {
		$this->policy = $policy ?? new Policy();
	}

	/**
	 * The report for an address. The page is served as the actor would see
	 * it: hidden editions only for people who may see them.
	 *
	 * @param Actor  $actor     Actor.
	 * @param string $url       Front-end address of this site.
	 * @param bool   $as_public Report what the page prints when the site is public, also while it asks search engines not to index it.
	 * @return Report
	 * @throws ServiceError When the actor may not read content, or the address is no page of this site.
	 */
	public function for_url( Actor $actor, string $url, bool $as_public = false ): array {
		$this->policy->require_read_content( $actor );

		$url    = trim( $url );
		$public = static fn (): string => '1';

		if ( $as_public ) {
			add_filter( 'pre_option_blog_public', $public, PHP_INT_MAX, 0 );
		}

		try {
			$answer = PageRun::serve(
				$url,
				$this->policy->can_see_hidden_editions( $actor ),
				static fn ( int $status, string $location, WP_Query $query ): array => array(
					'location' => $location,
					'report'   => PageRun::SERVED === $status ? self::describe( $url, ( new Alternates() )->of_query( $query ) ) : null,
				)
			);
		} finally {
			remove_filter( 'pre_option_blog_public', $public, PHP_INT_MAX );
		}

		if ( null !== $answer && null !== $answer['report'] ) {
			return $answer['report'];
		}

		$redirect = null !== $answer && '' !== $answer['location'] ? $answer['location'] : null;

		$refusal = ServiceError::not_found(
			'sitechorus_url_not_found',
			null === $redirect
				? __( 'This address is not a page of this site.', 'sitechorus' )
				/* translators: %s: Address the page redirects to. */
				: sprintf( __( 'This address redirects to %s.', 'sitechorus' ), $redirect ),
			array(
				'url'      => $url,
				'redirect' => $redirect,
			)
		);
		throw $refusal;
	}

	/**
	 * The report of a served page.
	 *
	 * @param string         $url  Address asked for.
	 * @param PageAlternates $page The page's answers.
	 * @return Report
	 */
	public static function describe( string $url, PageAlternates $page ): array {
		$set       = $page->hreflang();
		$x_default = $page->x_default();

		return array(
			'url'             => $url,
			'edition'         => $page->edition->id,
			'request'         => $page->type,
			'page'            => $page->page,
			'indexable'       => $page->verdict->indexable,
			'reason'          => $page->verdict->reason,
			'hreflang'        => array() !== $set,
			'hreflang_reason' => $page->exclusion(),
			'canonical'       => $page->canonical(),
			'alternates'      => array_map(
				static fn ( Alternate $version ): array => array(
					'edition'  => $version->edition->id,
					'hreflang' => $version->hreflang(),
					'url'      => $version->url,
				),
				$set
			),
			'x_default'       => null === $x_default ? null : $x_default->url,
		);
	}
}
