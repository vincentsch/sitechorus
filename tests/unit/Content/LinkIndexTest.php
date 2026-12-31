<?php
/**
 * The link index's entries and the mapping rule's choice of links.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Content;

use PHPUnit\Framework\TestCase;
use SiteChorus\Content\ContentLinks;
use SiteChorus\Content\LinkIndex;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Sync\BlockAttributeRules;

final class LinkIndexTest extends TestCase {

	public function test_entries_name_a_post_or_term_with_its_language(): void {
		$this->assertSame( 'post:812@de', LinkIndex::entry( ObjectRef::post( 812 ), 'de' ) );
		$this->assertSame( 'term:15@pt-br', LinkIndex::entry( ObjectRef::term( 15 ), 'pt-br' ) );

		$parsed = LinkIndex::parse( 'term:15@pt-br' );
		$this->assertNotNull( $parsed );
		$this->assertSame( array( 'term', 15, 'pt-br' ), array( $parsed['ref']->kind, $parsed['ref']->id, $parsed['edition'] ) );

		// Addresses that show no post or term, that answered 404 or that wait name nothing.
		foreach ( array( LinkIndex::NO_OBJECT, LinkIndex::NOT_FOUND, null, 'post:0@de', 'post:12', 'page:12@de', 'post:12@DE' ) as $entry ) {
			$this->assertNull( LinkIndex::parse( $entry ), (string) $entry );
		}
	}

	public function test_the_query_string_and_fragment_of_an_address_are_kept_apart(): void {
		$this->assertSame( '?ref=x#abschnitt', LinkIndex::tail_of( 'https://example.org/de/tomaten/?ref=x#abschnitt' ) );
		$this->assertSame( '#saat', LinkIndex::tail_of( ' https://example.org/tomatoes/#saat ' ) );
		$this->assertSame( '', LinkIndex::tail_of( 'https://example.org/tomatoes/' ) );
	}

	public function test_only_links_to_another_languages_post_or_term_need_a_version(): void {
		$links = array(
			'https://example.org/de/tomaten/'         => 'post:12@de',
			'https://example.org/tomatoes/'           => 'post:11@en',
			'https://example.org/de/category/garten/' => 'term:5@de',
			'https://example.org/wp-content/plan.pdf' => LinkIndex::NO_OBJECT,
			'https://example.org/de/kommt-noch/'      => LinkIndex::NOT_FOUND,
			'https://example.org/de/neu/'             => null,
		);

		$this->assertSame(
			array(
				'https://example.org/de/tomaten/'         => 'post:12@de',
				'https://example.org/de/category/garten/' => 'term:5@de',
			),
			ContentLinks::foreign( $links, 'en' )
		);
		$this->assertSame( array( 'https://example.org/tomatoes/' => 'post:11@en' ), ContentLinks::foreign( $links, 'de' ) );
	}

	public function test_block_attributes_that_hold_addresses(): void {
		foreach ( array( 'url', 'href', 'src', 'linkUrl', 'imageURL', 'rssLink', 'customHref', 'iconSrc' ) as $name ) {
			$this->assertTrue( BlockAttributeRules::holds_address( $name ), $name );
		}

		foreach ( array( 'id', 'className', 'linkTarget', 'linkDestination', 'rel', 'title', 'label', 'content' ) as $name ) {
			$this->assertFalse( BlockAttributeRules::holds_address( $name ), $name );
		}
	}
}
