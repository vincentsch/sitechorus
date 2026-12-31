<?php
/**
 * How often each unit without a text may be in a translation.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Sync;

use PHPUnit\Framework\TestCase;
use SiteChorus\Sync\ContentFormat;
use SiteChorus\Sync\Inventory;
use SiteChorus\Sync\PlanDraft;
use SiteChorus\Sync\Unit;
use SiteChorus\Tests\Support\PageSketch;
use SiteChorus\Tests\Support\SyncFixtures;

/**
 * Pages are sketches (`PageSketch`): the original when the translation was
 * last updated, the original now and the translation.
 */
final class InventoryTest extends TestCase {

	protected function setUp(): void {
		sitechorus_fake_reset();
	}

	/**
	 * A draft for a translation of blocks.
	 *
	 * @param string $before      The original when the translation was last updated.
	 * @param string $after       The original now.
	 * @param string $translation The translation.
	 * @return PlanDraft
	 */
	private static function draft( string $before, string $after, string $translation ): PlanDraft {
		$post   = static fn ( string $sketch, string $start = '' ) => SyncFixtures::post( $start . 'Beans', PageSketch::page( $sketch, ContentFormat::Blocks, $start ), ContentFormat::Blocks );
		$source = $post( $after );
		$target = $post( $translation, 'DE ' );
		$state  = SyncFixtures::state( $source, $target, SyncFixtures::baseline( $post( $before ), $post( $before, 'DE ' ) ) );
		$draft  = new PlanDraft( $state, $source, $target );

		foreach ( $state->parts as $part ) {
			if ( null !== $part->target ) {
				$draft->target_for[ $part->key ]    = $part->target;
				$draft->source_for[ $part->target ] = $part->key;
			}
		}

		return $draft;
	}

	/** What an update leaves out, by key: the first block is `blocks/0`, the first one in it `blocks/0/0`. */
	public static function pages(): array {
		return array(
			'nothing removed'                       => array( 'p:One code:1 hr', 'p:One hr code:2', 'p:One code:1 hr', array() ),
			'removed'                               => array( 'p:One code:1 hr', 'p:One code:1 hr', 'p:One hr', array( 'blocks/1' ) ),
			'removed, changed'                      => array( 'p:One code:1 hr', 'p:One code:2 hr', 'p:One hr', array( 'blocks/1' ) ),
			'removed, moved into a group'           => array( 'p:One code:1 hr', 'p:One hr g[ p:Two code:1 ]', 'p:One hr', array( 'blocks/2/1' ) ),
			'removed, the only one in a group now'  => array( 'p:One code:1 hr', 'p:One g[ code:1 ] hr', 'p:One hr', array( 'blocks/1' ) ),
			'one of two that are the same removed'  => array( 'p:One hr p:Two hr', 'p:One hr p:Two hr', 'p:One p:Two hr', array( 'blocks/1' ) ),
			'changed'                               => array( 'p:One code:1', 'p:One code:1', 'p:One code:1!', array( 'blocks/1' ) ),
			'an image removed, there once more now' => array( 'p:One image:1 p:Two', 'p:One image:1 p:Two image:1', 'p:One p:Two', array( 'blocks/1', 'blocks/3' ) ),
			'new'                                   => array( 'p:One', 'p:One code:1 g[ hr ]', 'p:One', array() ),
		);
	}

	/** @dataProvider pages */
	public function test_an_update_leaves_out_what_a_person_does_not_want( string $before, string $after, string $translation, array $keys ): void {
		$inventory = new Inventory( self::draft( $before, $after, $translation ) );

		$this->assertSame( $keys, array_map( static fn ( Unit $unit ): string => $unit->key, $inventory->unwanted() ) );
	}

	/** Operations on a translation, and how far off they would be all in all. */
	public static function operations(): array {
		$page    = array( 'p:One code:1 hr', 'p:One hr g[ code:1 ]', 'p:One code:1 hr' );
		$rebuild = array(
			'op'   => 'rebuild',
			'fill' => array(),
		);
		$insert  = array(
			'op'     => 'insert',
			'source' => 'blocks/2',
			'after'  => 'blocks/2',
			'fill'   => array(),
		);
		$remove  = array(
			'op'   => 'remove',
			'unit' => 'blocks/1',
		);

		return array(
			'none'                         => array( $page, array(), 0 ),
			'moved into its new group'     => array( $page, array( $insert, $remove ), 0 ),
			'there twice'                  => array( $page, array( $insert ), 1 ),
			'gone'                         => array( $page, array( $remove ), 1 ),
			'the group without it'         => array( $page, array( array( 'units' => array( 'blocks/2/0' => null ) ) + $insert ), 0 ),
			'the group with the one there' => array( $page, array( array( 'units' => array( 'blocks/2/0' => 'blocks/1' ) ) + $insert, $remove ), 0 ),
			'all written anew'             => array( $page, array( $rebuild ), 0 ),
			'back with all written anew'   => array( array( $page[0], $page[1], 'p:One hr' ), array( $rebuild ), 1 ),
			'all written anew without it'  => array( array( $page[0], $page[1], 'p:One hr' ), array( array( 'units' => array( 'blocks/2' => null ) ) + $rebuild ), 0 ),
		);
	}

	/** @dataProvider operations */
	public function test_operations_say_what_is_there_afterwards( array $page, array $operations, int $wrong ): void {
		$draft             = self::draft( ...$page );
		$draft->operations = $operations;

		$this->assertSame( $wrong, array_sum( ( new Inventory( $draft ) )->wrong() ) );
	}

	public function test_what_goes_elsewhere_too_can_go_from_where_it_was(): void {
		$draft             = self::draft( 'p:One code:1 hr', 'p:One hr g[ code:1 ]', 'p:One code:1 hr' );
		$draft->operations = array(
			array(
				'op'     => 'insert',
				'source' => 'blocks/2',
				'after'  => 'blocks/2',
				'fill'   => array(),
			),
		);

		$doubled = static fn ( bool $goes ): array => array_map( static fn ( Unit $unit ): string => $unit->key, ( new Inventory( $draft ) )->doubled( static fn (): bool => $goes ) );

		$this->assertSame( array( 'blocks/1' ), $doubled( true ) );
		$this->assertSame( array(), $doubled( false ) );
	}
}
