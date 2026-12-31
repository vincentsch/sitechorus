<?php
/**
 * Yoast SEO's Open Graph locale alternates.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo\Integrations;

use Yoast\WP\SEO\Presenters\Abstract_Indexable_Presenter;

/**
 * A presenter Yoast SEO prints with its own Open Graph tags (added through
 * `wpseo_frontend_presenters`, so it exists only while Yoast SEO runs):
 * one `og:locale:alternate` per locale given.
 */
final class YoastLocaleAlternates extends Abstract_Indexable_Presenter {

	/**
	 * Tag key.
	 *
	 * @var string
	 */
	protected $key = 'og:locale:alternate';

	/**
	 * Create the presenter.
	 *
	 * @param string[] $locales Locales of the indexable versions in other editions.
	 * @phpstan-param list<string> $locales
	 */
	public function __construct( private readonly array $locales ) {
	}

	/**
	 * The tags.
	 *
	 * @return string
	 */
	public function present() {
		$tags = array();

		foreach ( $this->locales as $locale ) {
			$tags[] = '<meta property="og:locale:alternate" content="' . esc_attr( $locale ) . '" />';
		}

		return implode( "\n\t", $tags );
	}

	/**
	 * The locales.
	 *
	 * @return string[]
	 */
	public function get() {
		return $this->locales;
	}
}
