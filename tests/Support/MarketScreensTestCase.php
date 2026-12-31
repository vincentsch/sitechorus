<?php
/**
 * Shared setup for a market language on WordPress's own screens.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use SiteChorus\Editor\ClassicBox;
use SiteChorus\Editor\EditorForms;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsService;

/**
 * English at the root, German at /de/, hidden French, and German (Austria)
 * at /at/, which shows German pages as market pages.
 */
abstract class MarketScreensTestCase extends EditorScreensTestCase {

	public function set_up(): void {
		parent::set_up();

		MarketPages::forget();
		$this->add_edition(
			'de-at',
			'German (Austria)',
			true,
			array(
				'language'         => 'de-AT',
				'locale'           => 'de_AT',
				'address'          => array(
					'mode'   => 'prefix',
					'prefix' => 'at',
				),
				'fallback_edition' => 'de',
				'market'           => array(
					'country'  => 'AT',
					'currency' => 'EUR',
					'units'    => 'metric',
				),
				'content_policy'   => 'market_pages',
			)
		);
		( new SettingsService() )->update( Actor::system(), array( 'market_page_post_types' => array( 'page' ) ) );
		MarketPages::forget();
	}

	public function tear_down(): void {
		MarketPages::forget();

		parent::tear_down();
	}

	/**
	 * An English page with a published German version, which German
	 * (Austria) shows as a market page.
	 *
	 * @param string $title Title.
	 * @return array{0:int,1:int} The page and its German version.
	 */
	protected function page( string $title ): array {
		$page = $this->post( $title, array( 'post_type' => 'page' ) );

		return array( $page, $this->copy( $page ) );
	}

	/**
	 * The classic box of a post, with the forms printed at the end of the
	 * page.
	 *
	 * @param int $post Post.
	 * @return string
	 */
	protected function box_html( int $post ): string {
		return $this->capture(
			static function () use ( $post ): void {
				ClassicBox::render( get_post( $post ) );
				EditorForms::print_forms();
			}
		);
	}

	/**
	 * The classic box of a post, as text.
	 *
	 * @param int $post Post.
	 * @return string
	 */
	protected function box( int $post ): string {
		return $this->text( $this->box_html( $post ) );
	}
}
