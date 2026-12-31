<?php
/**
 * Search engine routes.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Seo\ImageReport;
use SiteChorus\Seo\LinkReport;
use SiteChorus\Seo\PageReport;
use SiteChorus\Seo\SeoCheck;
use SiteChorus\Seo\TitleReport;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `/seo/check`: what search engines may get wrong about the site's languages.
 * `/seo/alternates`: what a front-end page tells search engines.
 * `/seo/links`: where the links in a language's pages lead.
 * `/seo/images`: which images on a language's pages miss their alt text or version.
 * `/seo/titles`: which titles more than one of a language's pages use.
 */
final class SeoController {

	/**
	 * Cursor type of the images report's list.
	 */
	public const IMAGES_CURSOR = 'seo_images';

	/**
	 * Cursor type of the titles report's list.
	 */
	public const TITLES_CURSOR = 'seo_titles';

	/**
	 * Report service.
	 *
	 * @var PageReport
	 */
	private PageReport $reports;

	/**
	 * Links report service.
	 *
	 * @var LinkReport
	 */
	private LinkReport $links;

	/**
	 * Images report service.
	 *
	 * @var ImageReport
	 */
	private ImageReport $images;

	/**
	 * Titles report service.
	 *
	 * @var TitleReport
	 */
	private TitleReport $titles;

	/**
	 * The SEO check.
	 *
	 * @var SeoCheck
	 */
	private SeoCheck $check;

	/**
	 * Create the controller.
	 *
	 * @param PageReport|null  $reports Report service.
	 * @param LinkReport|null  $links   Links report service.
	 * @param ImageReport|null $images  Images report service.
	 * @param TitleReport|null $titles  Titles report service.
	 * @param SeoCheck|null    $check   The SEO check.
	 */
	public function __construct( ?PageReport $reports = null, ?LinkReport $links = null, ?ImageReport $images = null, ?TitleReport $titles = null, ?SeoCheck $check = null ) {
		$this->reports = $reports ?? new PageReport();
		$this->links   = $links ?? new LinkReport();
		$this->images  = $images ?? new ImageReport();
		$this->titles  = $titles ?? new TitleReport();
		$this->check   = $check ?? new SeoCheck();
	}

	/**
	 * `GET /seo/check`: the stored check. Reading one that is queued or
	 * running starts its next step.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function check( WP_REST_Request $request, Caller $caller ): WP_REST_Response {
		unset( $request );

		return Payload::respond( $this->check->follow( $caller->actor() ) );
	}

	/**
	 * `POST /seo/check`: 202 when a new check was queued, 200 when one that
	 * is queued or running goes on, and for a dry run.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function start_check( WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		unset( $request );

		$answer = $this->check->request( $caller->actor(), $dry_run );

		return Payload::respond( $answer, $answer['changed'] && ! $dry_run ? 202 : 200 );
	}

	/**
	 * `GET /seo/alternates?url=` (with `as_public=true`, as if the site were public).
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function alternates( WP_REST_Request $request, Caller $caller ): WP_REST_Response {
		return Payload::respond( $this->reports->for_url( $caller->actor(), Payload::string( $request, 'url' ), true === $request->get_param( 'as_public' ) ) );
	}

	/**
	 * `GET /seo/links?edition=`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function links( WP_REST_Request $request, Caller $caller ): WP_REST_Response {
		return Payload::respond( $this->links->for_edition( $caller->actor(), Payload::string( $request, 'edition' ) ) );
	}

	/**
	 * `GET /seo/images?edition=`, page by page.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function images( WP_REST_Request $request, Caller $caller ): WP_REST_Response {
		$cursor = Payload::string( $request, 'cursor' );
		$after  = 0;

		if ( '' !== $cursor ) {
			$position = Cursor::decode( $cursor, self::IMAGES_CURSOR, array( 'id' ) );

			if ( ! is_int( $position['id'] ) || $position['id'] < 1 ) {
				$refusal = Cursor::invalid();
				throw $refusal;
			}

			$after = $position['id'];
		}

		$page = $this->images->for_edition( $caller->actor(), Payload::string( $request, 'edition' ), Payload::limit( $request ), $after );
		$next = $page['next'];
		unset( $page['next'] );

		return Payload::respond( $page + array( 'next_cursor' => null === $next ? null : Cursor::encode( self::IMAGES_CURSOR, array( 'id' => $next ) ) ) );
	}

	/**
	 * `GET /seo/titles?edition=`, page by page. The cursor holds the last
	 * title of the page, as stored.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function titles( WP_REST_Request $request, Caller $caller ): WP_REST_Response {
		$cursor = Payload::string( $request, 'cursor' );
		$after  = '';

		if ( '' !== $cursor ) {
			$position = Cursor::decode( $cursor, self::TITLES_CURSOR, array( 'title' ) );

			if ( ! is_string( $position['title'] ) || '' === $position['title'] ) {
				$refusal = Cursor::invalid();
				throw $refusal;
			}

			$after = $position['title'];
		}

		$page = $this->titles->for_edition( $caller->actor(), Payload::string( $request, 'edition' ), Payload::limit( $request ), $after );
		$next = $page['next'];
		unset( $page['next'] );

		return Payload::respond( $page + array( 'next_cursor' => null === $next ? null : Cursor::encode( self::TITLES_CURSOR, array( 'title' => $next ) ) ) );
	}
}
