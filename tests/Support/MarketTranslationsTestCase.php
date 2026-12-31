<?php
/**
 * The Translations screen on a site with a market language.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use SiteChorus\Admin\Screens;
use SiteChorus\Admin\TranslationsScreen;
use SiteChorus\Content\Counterparts;
use SiteChorus\Markets\MarketPages;

/**
 * English at the root, German at /de/, and German (Austria) at /at/, which
 * shows German pages as market pages; an administrator at the screen, and
 * helpers that render it and post its forms.
 */
abstract class MarketTranslationsTestCase extends MarketsTestCase {

	public function set_up(): void {
		parent::set_up();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		TranslationsScreen::handle();
	}

	public function tear_down(): void {
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();

		parent::tear_down();
	}

	/**
	 * The screen for a query.
	 *
	 * @param array<string,string> $query Query.
	 * @return string
	 */
	protected function render( array $query = array() ): string {
		$_GET = $query + array( 'page' => Screens::TRANSLATIONS );
		ob_start();

		try {
			TranslationsScreen::render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	/**
	 * Send a form of the screen.
	 *
	 * @param array<string,string> $fields Fields.
	 * @return string|null Redirect.
	 */
	protected function submit( array $fields ): ?string {
		$_POST    = $fields + array( TranslationsScreen::NONCE_FIELD => wp_create_nonce( TranslationsScreen::NONCE_ACTION ) );
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test builds the request.

		try {
			return TranslationsScreen::handle();
		} finally {
			MarketPages::forget();
			Counterparts::forget();
		}
	}

	/**
	 * Visible text of HTML.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	protected function text( string $html ): string {
		return trim( (string) preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( str_replace( '><', '> <', $html ) ), ENT_QUOTES ) ) );
	}
}
