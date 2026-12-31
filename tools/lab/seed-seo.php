<?php
/**
 * Add an SEO plugin's settings to the bilingual lab. Runs inside WordPress
 * through `wp eval-file` after the bilingual seed, with the plugin (`tsf`,
 * `yoast` or `rank-math`) active and its ID as the argument:
 *
 * - SEO titles (with the plugin's template variables) and descriptions on
 *   the tomato posts and the front pages in English and German;
 * - a post and a tag the plugin keeps out of search engines (`noindex`);
 * - the homepage title and description as the plugin's settings in
 *   English and as German site texts;
 * - the plugin's sitemaps per language, listed in robots.txt.
 *
 * It rewrites the manifest's search engine expectations for the plugin:
 * its sitemap addresses and the entries its providers list for these
 * fixtures, the `noindex` additions, the homepage titles and descriptions
 * per language, and whether its sitemaps carry alternates.
 *
 * @package SiteChorus\Tools
 */

use SiteChorus\Options\SiteTextsService;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\Integrations\SeoPlugins;

$sitechorus_plugin = isset( $args[0] ) ? (string) $args[0] : '';
$sitechorus_seo    = SeoPlugins::active();

if ( null === $sitechorus_seo || $sitechorus_seo->id() !== $sitechorus_plugin ) {
	WP_CLI::error( sprintf( 'The SEO plugin %s is not active, or SiteChorus cannot work with it.', $sitechorus_plugin ) );
}

$sitechorus_file     = WP_CONTENT_DIR . '/sitechorus-lab-seed.json';
$sitechorus_manifest = json_decode( (string) file_get_contents( $sitechorus_file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Lab seed.
$sitechorus_ids      = $sitechorus_manifest['ids'];

$sitechorus_path = static function ( $url ): string {
	$path  = (string) wp_parse_url( (string) $url, PHP_URL_PATH );
	$query = wp_parse_url( (string) $url, PHP_URL_QUERY );

	return ( '' === $path ? '/' : $path ) . ( is_string( $query ) ? '?' . $query : '' );
};

// The plugin's settings: remote features off, archives as on the other labs.
if ( 'rank-math' === $sitechorus_plugin ) {
	$sitechorus_titles                               = (array) get_option( 'rank-math-options-titles', array() );
	$sitechorus_titles['disable_date_archives']      = 'off';
	$sitechorus_titles['tax_post_tag_custom_robots'] = 'off';
	update_option( 'rank-math-options-titles', $sitechorus_titles );
}

if ( 'yoast' === $sitechorus_plugin ) {
	// Its author sitemap lists people whose profile it saw saved.
	update_user_meta( 1, '_yoast_wpseo_profile_updated', time() );
}

// Titles and descriptions, with the plugin's variables, in both languages.
$sitechorus_variables = array(
	'tsf'       => array( '', '' ),
	'yoast'     => array( '%%title%% ', ' %%sep%% %%sitename%%' ),
	'rank-math' => array( '%title% ', ' %sep% %sitename%' ),
)[ $sitechorus_plugin ];

$sitechorus_fields = array(
	'post_tomatoes'    => array( 'Growing tomatoes from seed', 'How to raise tomato seedlings on a windowsill.' ),
	'post_de_tomatoes' => array( 'Tomaten aus Samen ziehen', 'Wie Tomatensämlinge auf der Fensterbank gedeihen.' ),
	'home'             => array( 'Kitchen and Garden Notes for every season', 'A fictional journal about baking and gardening.' ),
	'startseite'       => array( 'Küchen- und Gartennotizen für jede Jahreszeit', 'Ein erfundenes Tagebuch über Backen und Gärtnern.' ),
);

foreach ( $sitechorus_fields as $sitechorus_key => list( $sitechorus_title, $sitechorus_description ) ) {
	$sitechorus_seo->write_post(
		(int) $sitechorus_ids[ $sitechorus_key ],
		array(
			'title'       => str_starts_with( $sitechorus_key, 'post_' ) ? $sitechorus_variables[0] . $sitechorus_title . $sitechorus_variables[1] : $sitechorus_title,
			'description' => $sitechorus_description,
		)
	);
}

// A post and a tag the plugin keeps out of search engines.
$sitechorus_noindex_post = (int) $sitechorus_ids['post_seed-swap'];
$sitechorus_noindex_tag  = get_term( (int) $sitechorus_ids['beds'] );

switch ( $sitechorus_plugin ) {
	case 'tsf':
		update_post_meta( $sitechorus_noindex_post, '_genesis_noindex', 1 );
		$sitechorus_term_meta            = tsf()->data()->plugin()->term()->get_meta( $sitechorus_noindex_tag->term_id );
		$sitechorus_term_meta['noindex'] = 1;
		tsf()->data()->plugin()->term()->save_meta( $sitechorus_noindex_tag->term_id, $sitechorus_term_meta );

		tsf()->data()->plugin()->update_option(
			array(
				'homepage_title'       => 'Kitchen and Garden Notes for every season',
				'homepage_description' => 'A fictional journal about baking and gardening.',
			)
		);
		break;
	case 'yoast':
		update_post_meta( $sitechorus_noindex_post, '_yoast_wpseo_meta-robots-noindex', '1' );
		$sitechorus_term_meta                  = (array) WPSEO_Taxonomy_Meta::get_term_meta( $sitechorus_noindex_tag, 'post_tag' );
		$sitechorus_term_meta['wpseo_noindex'] = 'noindex';
		WPSEO_Taxonomy_Meta::set_values( $sitechorus_noindex_tag->term_id, 'post_tag', $sitechorus_term_meta );
		break;
	case 'rank-math':
		update_post_meta( $sitechorus_noindex_post, 'rank_math_robots', array( 'noindex' ) );
		update_term_meta( $sitechorus_noindex_tag->term_id, 'rank_math_robots', array( 'noindex' ) );
		break;
}//end switch

// The homepage texts as German site texts (The SEO Framework uses them on the static front page).
$sitechorus_home_texts = array(
	'tsf'       => array( 'autodescription-site-settings/homepage_title', 'autodescription-site-settings/homepage_description' ),
	'yoast'     => array( 'wpseo_titles/title-home-wpseo', 'wpseo_titles/metadesc-home-wpseo' ),
	'rank-math' => array( 'rank-math-options-titles/homepage_title', 'rank-math-options-titles/homepage_description' ),
)[ $sitechorus_plugin ];

( new SiteTextsService() )->update(
	Actor::command_line(),
	'de',
	array(
		'texts' => array(
			$sitechorus_home_texts[0] => 'Küchen- und Gartennotizen für jede Jahreszeit',
			$sitechorus_home_texts[1] => 'Ein erfundenes Tagebuch über Backen und Gärtnern.',
		),
	)
);

// What the plugin's sitemaps list for the fixtures, per language.
$sitechorus_index = 'tsf' === $sitechorus_plugin ? 'sitemap.xml' : 'sitemap_index.xml';
$sitechorus_seo_e = $sitechorus_manifest['seo'];
$sitechorus_core  = $sitechorus_seo_e['sitemaps'];
$sitechorus_maps  = array();
$sitechorus_drop  = array(
	$sitechorus_path( get_permalink( $sitechorus_noindex_post ) ),
	$sitechorus_path( get_term_link( $sitechorus_noindex_tag ) ),
);

foreach ( $sitechorus_core as $sitechorus_core_index => $sitechorus_entries ) {
	$sitechorus_prefix  = substr( (string) $sitechorus_core_index, 0, -strlen( 'wp-sitemap.xml' ) );
	$sitechorus_entries = array_values( array_diff( (array) $sitechorus_entries, $sitechorus_drop ) );
	$sitechorus_kept    = array();

	foreach ( $sitechorus_entries as $sitechorus_entry ) {
		$sitechorus_is_term   = 1 === preg_match( '#/(category|tag|c|t)/#', $sitechorus_entry );
		$sitechorus_is_author = str_contains( $sitechorus_entry, '/author/' );

		if ( 'tsf' === $sitechorus_plugin && ( $sitechorus_is_term || $sitechorus_is_author ) ) {
			// Its own sitemap lists posts, pages and products only.
			continue;
		}

		if ( 'rank-math' === $sitechorus_plugin && ( $sitechorus_is_author || str_contains( $sitechorus_entry, '/tag/' ) || str_contains( $sitechorus_entry, '/t/' ) ) ) {
			// Its author archives are noindex by default, so it has no author sitemap, and tags are not in its sitemaps by default.
			continue;
		}

		$sitechorus_kept[] = $sitechorus_entry;
	}

	// The product archive of a language with products of its own.
	if ( 'tsf' !== $sitechorus_plugin && in_array( $sitechorus_prefix, array( '/', '/de/' ), true ) ) {
		$sitechorus_kept[] = '/' === $sitechorus_prefix ? '/products/' : '/de/produkte/';
	}

	sort( $sitechorus_kept );
	$sitechorus_maps[ $sitechorus_prefix . $sitechorus_index ] = array_values( array_unique( $sitechorus_kept ) );
}//end foreach

$sitechorus_seo_e['sitemaps']  = $sitechorus_maps;
$sitechorus_seo_e['robots']    = array_map( static fn ( string $index ): string => $index, array_keys( $sitechorus_maps ) );
$sitechorus_seo_e['noindex']   = array_merge( (array) $sitechorus_seo_e['noindex'], $sitechorus_drop );
$sitechorus_seo_e['hidden']    = array_merge( array_diff( (array) $sitechorus_seo_e['hidden'], array( '/fr/wp-sitemap.xml' ) ), array( '/fr/' . $sitechorus_index ) );
$sitechorus_seo_e['hreflang'] += array(
	// Their counterparts are kept out of search engines by the plugin.
	$sitechorus_path( get_permalink( (int) $sitechorus_ids['post_de_saatgut-tausch'] ) ) => array(),
	$sitechorus_path( get_term_link( (int) $sitechorus_ids['beete'] ) ) => array(),
);

if ( 'rank-math' === $sitechorus_plugin ) {
	// Its author archives are noindex by default, so they list no versions.
	foreach ( array_keys( (array) $sitechorus_seo_e['hreflang'] ) as $sitechorus_page ) {
		if ( str_contains( (string) $sitechorus_page, '/author/' ) ) {
			$sitechorus_seo_e['hreflang'][ $sitechorus_page ] = array();
		}
	}
}
// A static front page's later pages (`/page/2/`) keep the plugin's own canonical address, which may differ from WordPress's.
$sitechorus_own_canonical      = array( '/page/2/', '/de/page/2/' );
$sitechorus_seo_e['canonical'] = array_diff_key( (array) $sitechorus_seo_e['canonical'], array_flip( $sitechorus_own_canonical ) );
$sitechorus_seo_e['plugin']    = array(
	'own_canonical'      => $sitechorus_own_canonical,
	'id'                 => $sitechorus_plugin,
	// The SEO Framework offers no filter for a sitemap entry's markup, so its sitemaps carry no alternates.
	'sitemap_alternates' => 'tsf' !== $sitechorus_plugin,
	'homes'              => array(
		'/'    => array(
			'title'       => 'Kitchen and Garden Notes for every season',
			'description' => 'A fictional journal about baking and gardening.',
			'og_locale'   => 'en_US',
		),
		'/de/' => array(
			'title'       => 'Küchen- und Gartennotizen für jede Jahreszeit',
			'description' => 'Ein erfundenes Tagebuch über Backen und Gärtnern.',
			'og_locale'   => 'de_DE',
		),
	),
	'titles'             => array(
		'/tomatoes/'    => 'Growing tomatoes from seed',
		'/de/tomatoes/' => 'Tomaten aus Samen ziehen',
	),
);

$sitechorus_manifest['seo']   = $sitechorus_seo_e;
$sitechorus_manifest['start'] = array_values(
	array_merge(
		array_diff( (array) $sitechorus_manifest['start'], array( '/wp-sitemap.xml' ) ),
		array_keys( $sitechorus_maps )
	)
);

file_put_contents( $sitechorus_file, (string) wp_json_encode( $sitechorus_manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Lab seed output.

WP_CLI::log( sprintf( 'Seeded %s: SEO titles and descriptions, a noindex post and tag, homepage texts per language.', $sitechorus_seo->name() ) );
