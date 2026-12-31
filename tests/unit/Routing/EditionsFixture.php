<?php
/**
 * Editions for routing unit tests.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Routing;

use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionAddress;
use SiteChorus\Editions\EditionsDocument;

/**
 * English at the root, German at /de/, Austrian German at /de-at/, French on
 * its own domain, Italian hidden at /it/.
 */
final class EditionsFixture {

	public static function document( ?EditionAddress $main_address = null ): EditionsDocument {
		return new EditionsDocument(
			'en',
			array(
				self::edition( 'en', $main_address ?? EditionAddress::root(), Edition::STATE_LIVE, 0 ),
				self::edition( 'de', EditionAddress::prefix( 'de' ), Edition::STATE_LIVE, 1 ),
				self::edition( 'de-at', EditionAddress::prefix( 'de-at' ), Edition::STATE_LIVE, 2 ),
				self::edition( 'fr', EditionAddress::domain( 'example.fr' ), Edition::STATE_LIVE, 3 ),
				self::edition( 'it', EditionAddress::prefix( 'it' ), Edition::STATE_HIDDEN, 4 ),
			)
		);
	}

	private static function edition( string $id, EditionAddress $address, string $state, int $order ): Edition {
		return new Edition( $id, $id, $id . '_XX', ucfirst( $id ), ucfirst( $id ), $address, 'ltr', $state, $order );
	}
}
