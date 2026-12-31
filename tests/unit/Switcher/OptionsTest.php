<?php
/**
 * Switcher options.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Switcher;

use PHPUnit\Framework\TestCase;
use SiteChorus\Switcher\Options;

final class OptionsTest extends TestCase {

	public function test_defaults_follow_the_specification(): void {
		$this->assertSame(
			array(
				'layout'  => 'list',
				'names'   => 'native',
				'flags'   => 'off',
				'current' => 'show',
				'missing' => 'home',
			),
			( new Options() )->to_array()
		);
		$this->assertSame( ( new Options() )->to_array(), Options::from_array( array() )->to_array() );
	}

	public function test_shortcode_style_input_is_read_case_insensitively(): void {
		$options = Options::from_array(
			array(
				'layout'  => ' Links ',
				'names'   => 'CODE',
				'flags'   => 'on',
				'current' => 'hide',
				'missing' => 'disabled',
			)
		);

		$this->assertSame( 'links', $options->layout );
		$this->assertSame( 'code', $options->names );
		$this->assertTrue( $options->shows_flags() );
		$this->assertSame( 'disabled', $options->missing );
	}

	public function test_entries_can_be_named_by_the_title_of_their_version(): void {
		$options = Options::from_array(
			array(
				'names'   => 'Title',
				'current' => 'hide',
				'missing' => 'hide',
			)
		);

		$this->assertSame( 'title', $options->names );
		$this->assertFalse( $options->shows_current() );
		$this->assertTrue( Options::is_valid( array( 'names' => 'title' ) ) );
	}

	public function test_the_links_layout_never_shows_the_current_language(): void {
		$this->assertTrue( ( new Options() )->shows_current() );
		$this->assertFalse( ( new Options( layout: 'links' ) )->shows_current() );
		$this->assertFalse( ( new Options( current: 'hide' ) )->shows_current() );
	}

	public function test_validity_of_input(): void {
		$this->assertTrue( Options::is_valid( array( 'layout' => 'dropdown' ) ) );
		$this->assertFalse( Options::is_valid( array( 'layout' => 'grid' ) ) );
		$this->assertFalse( Options::is_valid( array( 'size' => 'large' ) ) );
	}
}
