<?php
/**
 * The optional bar that suggests another language.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Switcher;

use SiteChorus\Routing\EditionUrls;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Seo\Alternates;
use SiteChorus\Settings\SettingsStore;

/**
 * When the `suggestion` setting is on, front-end pages for visitors who
 * cannot translate get one small deferred script and an inline JSON with
 * the site's live languages (tag, direction, home address, texts). The
 * script compares the browser's languages with them, reads the page's own
 * hreflang links and shows a bar that suggests the visitor's language. It
 * never redirects, sets no cookie and makes no request; crawlers and
 * browsers without JavaScript never see it.
 */
final class SuggestionBar {

	/**
	 * ID of the inline JSON the script reads.
	 */
	public const DATA_ID = 'sitechorus-suggest-data';

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ), 20, 0 );
		add_action( 'wp_footer', array( self::class, 'print_data' ), 5, 0 );
	}

	/**
	 * Enqueue the script on pages that may show the bar.
	 */
	public static function enqueue(): void {
		if ( null !== self::data() ) {
			Assets::suggestion();
		}
	}

	/**
	 * Print the inline JSON the script reads.
	 */
	public static function print_data(): void {
		$data = self::data();

		if ( null === $data ) {
			return;
		}

		wp_print_inline_script_tag(
			(string) wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
			array(
				'type' => 'application/json',
				'id'   => self::DATA_ID,
			)
		);
	}

	/**
	 * What the script needs, or null when the page shows no bar: the bar is
	 * off, the page is no front-end page, the viewer can translate (they
	 * are checking pages), or the site has only one live language.
	 *
	 * @return array{page:string,position:string,home:bool,languages:list<array<string,string>>}|null
	 */
	public static function data(): ?array {
		if ( ! RequestContext::is_front() || is_admin() || is_feed() || is_embed() || is_robots() || RequestContext::can_see_hidden() ) {
			return null;
		}

		$settings = ( new SettingsStore() )->get()->suggestion;

		if ( ! $settings['enabled'] ) {
			return null;
		}

		$urls      = EditionUrls::current();
		$document  = $urls->document();
		$languages = array();

		foreach ( $document->all() as $edition ) {
			if ( ! $edition->is_live() && ! $document->is_main( $edition->id ) ) {
				continue;
			}

			$texts       = VisitorTexts::of( $edition );
			$languages[] = array(
				'tag'          => $edition->language,
				// The language and direction of the texts: the edition's, or English without a translation.
				'lang'         => $texts['lang'],
				'dir'          => $texts['dir'],
				'url'          => $urls->home( $edition ),
				'label'        => $texts['label'],
				'message'      => $texts['message'],
				'home_message' => $texts['home_message'],
				'go'           => $texts['go'],
				'close'        => $texts['close'],
			);
		}

		if ( count( $languages ) < 2 ) {
			return null;
		}

		return array(
			'page'      => Alternates::current()->edition->language,
			'position'  => $settings['position'],
			'home'      => $settings['home_when_missing'],
			'languages' => $languages,
		);
	}
}
