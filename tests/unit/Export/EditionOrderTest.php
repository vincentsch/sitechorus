<?php
/**
 * The order of the languages in the export.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Export;

use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionAddress;
use SiteChorus\Editions\EditionsDocument;
use SiteChorus\Export\EditionOrder;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

final class EditionOrderTest extends TestCase {

	/**
	 * German first, then French, then English, as a site orders them.
	 *
	 * @return EditionOrder
	 */
	private static function order(): EditionOrder {
		$editions = array();

		foreach ( array(
			'en' => 2,
			'de' => 0,
			'fr' => 1,
		) as $id => $place ) {
			$editions[] = new Edition( $id, $id, $id, $id, $id, 'de' === $id ? EditionAddress::root() : EditionAddress::prefix( $id ), 'ltr', Edition::STATE_LIVE, $place );
		}

		return new EditionOrder( new EditionsDocument( 'de', $editions ) );
	}

	public function test_languages_come_in_the_sites_order_and_deleted_ones_last(): void {
		$order = self::order();

		$this->assertSame( array( 'de', 'fr', 'en', 'es', 'it' ), $order->ids( array( 'it', 'en', 'de', 'es', 'fr', 'en' ) ) );
		$this->assertSame(
			'{"fr":2,"en":1,"es":3}',
			json_encode(
				$order->map(
					array(
						'en' => 1,
						'es' => 3,
						'fr' => 2,
					)
				)
			)
		);
		$this->assertSame( '{}', json_encode( $order->map( array() ) ), 'An empty map is still an object for readers.' );
	}
}
