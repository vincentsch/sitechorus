<?php
/**
 * Where a translation came from, and how word counts are rounded.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Content;

use PHPUnit\Framework\TestCase;
use SiteChorus\Admin\Labels;
use SiteChorus\Content\GroupMeta;

final class OriginTest extends TestCase {

	public function test_each_writer_has_its_origin(): void {
		$this->assertSame( 'human', GroupMeta::origin_of( 'manual' ) );
		$this->assertSame( 'human', GroupMeta::origin_of( '' ) );
		$this->assertSame( 'agent', GroupMeta::origin_of( 'agent' ) );
		$this->assertSame( 'machine:wordpress-ai', GroupMeta::origin_of( 'wordpress-ai' ) );
		$this->assertSame( 'machine:wordpress-ai', GroupMeta::origin_of( 'machine:wordpress-ai' ), 'An origin passes unchanged.' );
		$this->assertSame( 'imported', GroupMeta::origin_of( 'imported' ) );
	}

	public function test_an_origin_names_its_source(): void {
		$this->assertSame( 'manual', GroupMeta::source_of( 'human' ) );
		$this->assertSame( 'agent', GroupMeta::source_of( 'agent' ) );
		$this->assertSame( 'wordpress-ai', GroupMeta::source_of( 'machine:wordpress-ai' ) );
		$this->assertSame( 'wordpress-ai', GroupMeta::source_of( 'wordpress-ai' ), 'Origins stored before the prefix read as their source.' );
		$this->assertSame( '', GroupMeta::source_of( null ) );
	}

	public function test_about_keeps_counts_below_a_thousand_and_rounds_larger_ones_to_two_digits(): void {
		$this->assertSame( 0, Labels::rounded( 0 ) );
		$this->assertSame( 7, Labels::rounded( 7 ) );
		$this->assertSame( 19, Labels::rounded( 19 ) );
		$this->assertSame( 45, Labels::rounded( 45 ) );
		$this->assertSame( 793, Labels::rounded( 793 ) );
		$this->assertSame( 999, Labels::rounded( 999 ) );
		$this->assertSame( 1000, Labels::rounded( 1000 ) );
		$this->assertSame( 1200, Labels::rounded( 1234 ) );
		$this->assertSame( 9800, Labels::rounded( 9812 ) );
		$this->assertSame( 12000, Labels::rounded( 12345 ) );
	}
}
