<?php
/**
 * What The SEO Framework prints in each page's head stays (parity items 8
 * and 11): the title with the site title in the page's language, the
 * description, the canonical address (on the language's own home), the
 * robots answer and `og:locale`. The German home's own title and
 * description and the added `og:locale:alternate` are the move's
 * corrections.
 *
 * @package SiteChorus\Tools
 */

return array(
	'seo-head' => array(
		'items'  => array( '8', '11' ),
		'reuse'  => 'http',
		'fields' => array( 'title', 'description', 'canonical', 'robots', 'og_locale_alternate' ),
	),
);
