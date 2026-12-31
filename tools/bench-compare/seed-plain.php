<?php
/**
 * The plain WordPress lab of the comparison benchmark: the English site
 * only, with no multilingual plugin, as the reference.
 *
 * @package SiteChorus\Tools
 */

/**
 * Builds the reference site.
 */
final class SiteChorusBenchPlainSeed {

	/**
	 * Build the site.
	 *
	 * @return array{addresses:array<string,array<string,string>>}
	 */
	public static function build(): array {
		$site = new SiteChorusBenchSite();

		SiteChorusBenchSite::clear_defaults();

		$images  = $site->images();
		$english = $site->write( 'en' );

		SiteChorusBenchSite::featured_images( $english['posts'], $images );
		SiteChorusBenchSite::locate_menu( SiteChorusBenchSite::menu( 'en', $english ) );
		SiteChorusBenchSite::widgets();
		SiteChorusBenchSite::reading( $english );

		return array(
			'addresses' => array( 'en' => SiteChorusBenchSite::english_addresses( $english ) ),
		);
	}
}
