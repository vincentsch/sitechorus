<?php
/**
 * What hiding a language does.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Editions\Edition;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Security\Actor;

/**
 * The facts of `POST /editions/{id}/hide`, in the words of the Hide dialog
 * (`ux.md` 5.2.3), for the dry run and, written as done, the hide itself:
 * the language's home address, how many pages and posts are public in it
 * now (they start to answer 404), that the switcher, the language links and
 * the sitemap leave it out, that search engines drop its pages over time,
 * and that its translations stay. They say only what SiteChorus does; how
 * fast search engines list the pages again is theirs.
 *
 * `public` counts every page and post visitors see in the language: its
 * published translations and market pages (the launch facts'
 * `posts.translated` and `posts.market_pages`) and what is written in it
 * (`LaunchFacts::written()`).
 *
 * @phpstan-type Facts array{url:string,public:int,sentences:list<string>}
 */
final class HideFacts {

	/**
	 * Create the facts.
	 *
	 * @param LaunchFacts|null $launch The launch facts, whose counts these use.
	 */
	public function __construct( private ?LaunchFacts $launch = null ) {
		$this->launch ??= new LaunchFacts();
	}

	/**
	 * The facts of hiding an edition.
	 *
	 * @param Actor   $actor   Who asks; counts follow what they may read.
	 * @param Edition $edition Edition.
	 * @param bool    $done    Whether the language was hidden just now.
	 * @return Facts
	 */
	public function of( Actor $actor, Edition $edition, bool $done = false ): array {
		$posts  = $this->launch?->counts( $actor, $edition )['posts'];
		$public = (int) $this->launch?->written( $actor, $edition ) + ( $posts['translated'] ?? 0 ) + ( $posts['market_pages'] ?? 0 );
		$name   = $edition->name;

		$sentences = array(
			$done
				/* translators: 1: Language name. */
				? sprintf( __( '%1$s is hidden. Visitors get a 404 on %1$s pages until you make %1$s live again.', 'sitechorus' ), $name )
				: sprintf(
					/* translators: 1: Language name, 2: Number of published pages and posts. */
					_n( 'Visitors get a 404 on %1$s pages until you make %1$s live again. %2$s page or post is public in %1$s now.', 'Visitors get a 404 on %1$s pages until you make %1$s live again. %2$s pages and posts are public in %1$s now.', $public, 'sitechorus' ),
					$name,
					number_format_i18n( $public )
				),
			/* translators: 1: Language name. */
			sprintf( __( 'The language switcher, the language links and the sitemap leave %1$s out. Search engines drop the %1$s pages over time.', 'sitechorus' ), $name ),
			/* translators: %s: Language name. */
			sprintf( __( 'Your %s translations stay.', 'sitechorus' ), $name ),
		);

		return array(
			'url'       => EditionUrls::current()->home( $edition ),
			'public'    => $public,
			'sentences' => $sentences,
		);
	}
}
