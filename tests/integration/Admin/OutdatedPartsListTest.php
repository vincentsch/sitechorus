<?php
/**
 * The Translations list says how many parts an outdated translation needs,
 * "Outdated · 2 parts", as the editor and What changed do. The count comes
 * from the translation's record, written when it was last compared, so no
 * row is compared while listing; the lists of `GET /content` carry it as
 * `changed_parts`.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Admin;

use SiteChorus\Admin\Screens;
use SiteChorus\Admin\TranslationsScreen;
use SiteChorus\Content\ContentCatalog;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\RecordsTable;
use SiteChorus\Sync\Sync;
use SiteChorus\Tests\Support\PartScreensTestCase;

final class OutdatedPartsListTest extends PartScreensTestCase {

	/**
	 * The Translations list of German.
	 *
	 * @return string
	 */
	private function translations(): string {
		$_GET = array(
			'page'    => Screens::TRANSLATIONS,
			'edition' => 'de',
		);
		ob_start();

		try {
			TranslationsScreen::render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	/**
	 * The German entry of an original in the list of `GET /content`.
	 *
	 * @param int $source The original.
	 * @return array<string,mixed>
	 */
	private function entry( int $source ): array {
		$list = ( new ContentCatalog() )->list(
			Actor::system(),
			array(
				'edition' => 'de',
				'status'  => ContentCatalog::STATUS_ANY,
				'kind'    => 'post',
			),
			50
		);

		foreach ( $list['items'] as $item ) {
			if ( $source === $item['id'] ) {
				return (array) $item['translations']->de;
			}
		}

		$this->fail( 'The original is listed.' );
	}

	/**
	 * The German chip of an original in the list, as a pattern.
	 *
	 * @param int    $source The original.
	 * @param string $words  What the chip says.
	 * @return string
	 */
	private static function chip( int $source, string $words ): string {
		return '/<a class="sc-chip sc-chip--warn" href="[^"]*page=sitechorus-changes&#038;kind=post&#038;id=' . $source . '&#038;edition=de">' . preg_quote( $words, '/' ) . '<span class="screen-reader-text"> Watering tomatoes in German<\/span><\/a>/';
	}

	public function test_an_outdated_chip_counts_the_parts_the_translation_needs(): void {
		list( $source ) = $this->translated_post();

		$this->assertNull( $this->entry( $source )['changed_parts'], 'An up-to-date translation needs no parts.' );

		$this->change_original( $source, 'Tomatoes need a lot of water in summer.', 'Tomatoes need even more water in a hot summer.' );
		$this->change_original( $source, 'Water the roots, never the leaves.', 'Water the roots early, never the leaves.' );

		$this->assertSame( 2, $this->entry( $source )['changed_parts'] );
		$this->assertMatchesRegularExpression( self::chip( $source, 'Outdated · 2 parts' ), $this->translations() );

		// The count follows the next comparison: with one paragraph back as it was, one part is left.
		$this->change_original( $source, 'Tomatoes need even more water in a hot summer.', 'Tomatoes need a lot of water in summer.' );

		$this->assertSame( 1, $this->entry( $source )['changed_parts'] );
		$this->assertMatchesRegularExpression( self::chip( $source, 'Outdated · 1 part' ), $this->translations() );
	}

	public function test_a_translation_compared_before_the_count_was_kept_says_outdated(): void {
		global $wpdb;

		list( $source, $target ) = $this->translated_post();
		$this->change_original( $source, 'Water the roots, never the leaves.', 'Water the roots early, never the leaves.' );

		// A record compared before its count was kept: the status is known, the parts are not, and listing compares nothing.
		$wpdb->update( ( new RecordsTable() )->name(), array( 'changed_parts' => null ), array( 'target_id' => $target ) );

		$this->assertNull( $this->entry( $source )['changed_parts'] );
		$this->assertMatchesRegularExpression( self::chip( $source, 'Outdated' ), $this->translations() );

		// The view of one object counts them now, and the next comparison keeps the count for the list.
		$this->assertSame( 1, ( new ContentCatalog() )->get( Actor::system(), ObjectRef::post( $source ) )['members']->de['changed_parts'] );

		( new Sync() )->state( Actor::system(), $target );

		$this->assertSame( 1, $this->entry( $source )['changed_parts'] );
		$this->assertMatchesRegularExpression( self::chip( $source, 'Outdated · 1 part' ), $this->translations() );
	}
}
