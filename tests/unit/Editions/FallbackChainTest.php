<?php
/**
 * The fallback chain of a language.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Editions;

use PHPUnit\Framework\TestCase;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionsDocument;
use SiteChorus\Editions\EditionValidator;
use SiteChorus\Editions\FallbackChain;

final class FallbackChainTest extends TestCase {

	/**
	 * A language.
	 *
	 * @param string      $id       ID.
	 * @param string      $language Language tag.
	 * @param string|null $fallback Language it falls back to.
	 * @param string      $state    `live` or `hidden`.
	 * @param int         $order    Position.
	 */
	private function edition( string $id, string $language, ?string $fallback = null, string $state = 'live', int $order = 0 ): Edition {
		return EditionValidator::edition_from_input(
			array(
				'id'               => $id,
				'language'         => $language,
				'locale'           => str_replace( '-', '_', $language ),
				'name'             => $id,
				'state'            => $state,
				'fallback_edition' => $fallback,
				'order'            => $order,
				'address'          => array( 'mode' => 'prefix' ),
			)
		);
	}

	/**
	 * A document with a main language and others.
	 *
	 * @param Edition $main   Main language.
	 * @param Edition ...$others Other languages.
	 */
	private function document( Edition $main, Edition ...$others ): EditionsDocument {
		$editions = array( $main->id => $main->with( array( 'address' => array( 'mode' => 'root' ) ) ) );

		foreach ( $others as $other ) {
			$editions[ $other->id ] = $other;
		}

		return new EditionsDocument( $main->id, $editions );
	}

	/**
	 * IDs of a chain.
	 *
	 * @param list<Edition> $chain Chain.
	 * @return list<string>
	 */
	private static function ids( array $chain ): array {
		return array_map( static fn ( Edition $edition ): string => $edition->id, $chain );
	}

	public function test_a_language_without_a_fallback_falls_back_to_the_main_language(): void {
		$document = $this->document( $this->edition( 'en', 'en' ), $this->edition( 'de', 'de' ) );

		$this->assertSame( array( 'de', 'en' ), self::ids( FallbackChain::of( $document->get( 'de' ), $document, true ) ) );
		$this->assertSame( array( 'en' ), self::ids( FallbackChain::of( $document->get( 'en' ), $document, true ) ) );
	}

	public function test_a_chain_follows_each_fallback_and_ends_with_the_main_language_once(): void {
		$document = $this->document(
			$this->edition( 'en', 'en' ),
			$this->edition( 'de', 'de' ),
			$this->edition( 'de-at', 'de-AT', 'de' ),
			$this->edition( 'de-ch', 'de-CH', 'de-at' )
		);

		$this->assertSame( array( 'de-ch', 'de-at', 'de', 'en' ), self::ids( FallbackChain::of( $document->get( 'de-ch' ), $document, true ) ) );
		$this->assertSame( array( 'de-at', 'de', 'en' ), self::ids( FallbackChain::of( $document->get( 'de-at' ), $document, true ) ) );
	}

	public function test_a_fallback_to_the_main_language_lists_it_once_at_the_end(): void {
		$document = $this->document( $this->edition( 'de', 'de' ), $this->edition( 'de-at', 'de-AT', 'de' ), $this->edition( 'de-ch', 'de-CH', 'de-at' ) );

		$this->assertSame( array( 'de-ch', 'de-at', 'de' ), self::ids( FallbackChain::of( $document->get( 'de-ch' ), $document, true ) ) );
	}

	public function test_hidden_languages_are_skipped_only_for_viewers_who_may_not_see_them(): void {
		$document = $this->document(
			$this->edition( 'de', 'de' ),
			$this->edition( 'de-at', 'de-AT', 'de', 'hidden' ),
			$this->edition( 'de-ch', 'de-CH', 'de-at' )
		);

		$this->assertSame( array( 'de-ch', 'de' ), self::ids( FallbackChain::of( $document->get( 'de-ch' ), $document, true ) ) );
		$this->assertSame( array( 'de-ch', 'de-at', 'de' ), self::ids( FallbackChain::of( $document->get( 'de-ch' ), $document, false ) ) );
		// The language itself always comes first; whether it may be seen is its callers' question.
		$this->assertSame( array( 'de-at', 'de' ), self::ids( FallbackChain::of( $document->get( 'de-at' ), $document, true ) ) );
	}

	public function test_a_missing_fallback_ends_the_walk_at_the_main_language(): void {
		$document = $this->document( $this->edition( 'en', 'en' ), $this->edition( 'en-gb', 'en-GB', 'gone' ) );

		$this->assertSame( array( 'en-gb', 'en' ), self::ids( FallbackChain::of( $document->get( 'en-gb' ), $document, true ) ) );
	}

	public function test_the_same_language_keeps_the_languages_that_share_the_first_ones_base_language(): void {
		$document = $this->document(
			$this->edition( 'en', 'en' ),
			$this->edition( 'de', 'de' ),
			$this->edition( 'fr', 'fr' ),
			$this->edition( 'de-at', 'de-AT', 'fr' ),
			$this->edition( 'de-ch', 'de-CH', 'de-at' )
		);

		$this->assertSame( array( 'de-ch', 'de-at', 'fr', 'en' ), self::ids( FallbackChain::of( $document->get( 'de-ch' ), $document, true ) ) );
		$this->assertSame( array( 'de-ch', 'de-at' ), self::ids( FallbackChain::same_language( FallbackChain::of( $document->get( 'de-ch' ), $document, true ) ) ) );
		$this->assertSame( array( 'de-at' ), self::ids( FallbackChain::same_language( FallbackChain::of( $document->get( 'de-at' ), $document, true ) ) ) );
		$this->assertSame( array(), FallbackChain::same_language( array() ) );
	}

	public function test_the_first_language_after_the_language_stands_in(): void {
		$document = $this->document( $this->edition( 'en', 'en' ), $this->edition( 'de', 'de' ), $this->edition( 'de-at', 'de-AT', 'de' ) );
		$chain    = FallbackChain::of( $document->get( 'de-at' ), $document, true );

		$this->assertSame( 'de', FallbackChain::first_after( $chain )?->id );
		$this->assertSame( 'de', FallbackChain::first_after( FallbackChain::same_language( $chain ) )?->id );
		$this->assertNull( FallbackChain::first_after( FallbackChain::of( $document->get( 'en' ), $document, true ) ) );
	}
}
