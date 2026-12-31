<?php
/**
 * Which request types take part in hreflang.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Seo;

use PHPUnit\Framework\TestCase;
use SiteChorus\Seo\IndexabilityVerdict;
use SiteChorus\Seo\RequestType;

final class RequestTypeTest extends TestCase {

	/**
	 * Every row of the request table: request type => takes part on page 1.
	 *
	 * @return array<string,array{0:string,1:bool}>
	 */
	public static function rows(): array {
		return array(
			'single post, page, custom post type' => array( RequestType::SINGULAR, true ),
			'static front page or edition home'   => array( RequestType::FRONT_PAGE, true ),
			'posts page'                          => array( RequestType::POSTS_PAGE, true ),
			'term archive'                        => array( RequestType::TERM, true ),
			'post type archive'                   => array( RequestType::POST_TYPE_ARCHIVE, true ),
			'author archive'                      => array( RequestType::AUTHOR, true ),
			'date page'                           => array( RequestType::DATE, false ),
			'search results'                      => array( RequestType::SEARCH, false ),
			'404'                                 => array( RequestType::NOT_FOUND, false ),
			'feeds and other pages'               => array( RequestType::OTHER, false ),
		);
	}

	/**
	 * @dataProvider rows
	 */
	public function test_each_request_type_takes_part_on_its_first_page_only_if_it_may( string $type, bool $takes_part ): void {
		$this->assertSame( $takes_part ? null : 'request_type', RequestType::exclusion( $type, 1 ) );
		// Later pages take part in hreflang with page 1's counterparts only through the switcher.
		$this->assertSame( $takes_part ? 'paginated' : 'request_type', RequestType::exclusion( $type, 2 ) );
	}

	public function test_author_archives_take_part_on_page_one_and_date_and_search_pages_never(): void {
		$this->assertNull( RequestType::exclusion( RequestType::AUTHOR, 1 ) );
		$this->assertSame( RequestType::EXCLUDED_PAGE, RequestType::exclusion( RequestType::AUTHOR, 2 ) );

		foreach ( array( RequestType::DATE, RequestType::SEARCH ) as $type ) {
			$this->assertSame( RequestType::EXCLUDED_TYPE, RequestType::exclusion( $type, 1 ), $type );
			$this->assertSame( RequestType::EXCLUDED_TYPE, RequestType::exclusion( $type, 2 ), $type );
		}
	}

	public function test_sitechorus_asks_noindex_only_for_its_own_reasons(): void {
		$asks = array();

		foreach ( IndexabilityVerdict::REASONS as $reason ) {
			if ( IndexabilityVerdict::excluded( $reason )->asks_noindex() ) {
				$asks[] = $reason;
			}
		}

		$this->assertSame( array( 'hidden_edition', 'stand_in', 'no_own_content' ), $asks );
		$this->assertFalse( IndexabilityVerdict::indexable()->asks_noindex() );
		$this->assertTrue( IndexabilityVerdict::indexable()->indexable );
	}
}
