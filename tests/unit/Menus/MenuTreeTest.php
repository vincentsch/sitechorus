<?php
/**
 * Menu trees with items left out.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Menus;

use PHPUnit\Framework\TestCase;
use SiteChorus\Menus\MenuTree;

final class MenuTreeTest extends TestCase {

	/**
	 * Home (1) > Services (2) > Design (3), Hosting (4) > Support (5); Contact (6) under Home; Blog (7) at the top.
	 *
	 * @return array<int,int>
	 */
	private static function menu(): array {
		return array(
			1 => 0,
			2 => 1,
			3 => 2,
			4 => 2,
			5 => 4,
			6 => 1,
			7 => 0,
		);
	}

	public function test_children_of_a_left_out_item_move_to_its_parent_in_their_order(): void {
		$this->assertSame(
			array(
				1 => 0,
				3 => 1,
				4 => 1,
				5 => 4,
				6 => 1,
				7 => 0,
			),
			MenuTree::without( self::menu(), array( 2 => true ) )
		);
		$this->assertSame( array( 2 => 2 ), MenuTree::children_moved( self::menu(), array( 2 => true ) ) );
	}

	public function test_children_move_past_several_left_out_ancestors_to_the_top(): void {
		$this->assertSame(
			array(
				3 => 0,
				5 => 0,
				6 => 0,
				7 => 0,
			),
			MenuTree::without(
				self::menu(),
				array(
					1 => true,
					2 => true,
					4 => true,
				)
			)
		);
		$this->assertSame(
			array(
				1 => 1,
				2 => 1,
				4 => 1,
			),
			MenuTree::children_moved(
				self::menu(),
				array(
					1 => true,
					2 => true,
					4 => true,
				)
			)
		);
	}

	public function test_nothing_left_out_and_broken_parents(): void {
		$this->assertSame( self::menu(), MenuTree::without( self::menu(), array() ) );

		// A parent that is not in the menu, and a loop of left-out items, end at the top.
		$this->assertSame( array( 2 => 0 ), MenuTree::without( array( 2 => 99 ), array() ) );
		$this->assertSame(
			array( 3 => 0 ),
			MenuTree::without(
				array(
					1 => 2,
					2 => 1,
					3 => 1,
				),
				array(
					1 => true,
					2 => true,
				)
			)
		);
	}

	public function test_a_left_out_block_hands_its_inner_blocks_its_place(): void {
		$link    = static fn ( string $label, array $inner = array() ): array => array(
			'blockName'    => array() === $inner ? 'core/navigation-link' : 'core/navigation-submenu',
			'attrs'        => array( 'label' => $label ),
			'innerBlocks'  => $inner,
			'innerHTML'    => '',
			'innerContent' => array_fill( 0, count( $inner ), null ),
		);
		$blocks  = array(
			$link( 'Home' ),
			$link( 'Services', array( $link( 'Design' ), $link( 'Support', array( $link( 'Hosting' ) ) ) ) ),
			$link( 'Contact' ),
		);
		$leave   = array( 'Services', 'Hosting' );
		$kept    = MenuTree::blocks_without( $blocks, static fn ( array $block ): ?array => in_array( $block['attrs']['label'], $leave, true ) ? null : $block );
		$outline = static function ( array $blocks ) use ( &$outline ): array {
			return array_map( static fn ( array $block ): array => array( $block['attrs']['label'] => $outline( $block['innerBlocks'] ) ), $blocks );
		};

		$this->assertSame(
			array(
				array( 'Home' => array() ),
				array( 'Design' => array() ),
				array( 'Support' => array() ),
				array( 'Contact' => array() ),
			),
			$outline( $kept )
		);
		$this->assertSame( array(), $kept[2]['innerContent'], 'A submenu that lost its children has no slots left.' );
	}
}
