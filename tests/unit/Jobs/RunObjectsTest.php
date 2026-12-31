<?php
/**
 * Runs name posts and terms by kind and ID.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Jobs;

use PHPUnit\Framework\TestCase;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Jobs\JobItem;
use SiteChorus\Jobs\PlannedItem;
use SiteChorus\Jobs\Selection;
use SiteChorus\Support\ServiceError;

final class RunObjectsTest extends TestCase {

	protected function setUp(): void {
		sitechorus_fake_reset();
	}

	public function test_an_objects_selection_keeps_a_post_and_a_term_with_the_same_id_apart(): void {
		$parsed = Selection::parse(
			array(
				'objects' => array(
					array(
						'kind' => 'term',
						'id'   => 7,
					),
					array(
						'kind' => 'post',
						'id'   => 7,
					),
					array(
						'kind' => 'term',
						'id'   => 7,
					),
				),
			),
			array( 'de' )
		);

		$selection = $parsed['selection'];

		$this->assertSame( Selection::OBJECTS, $selection->kind );
		$this->assertSame( array( 'term:7', 'post:7' ), array_map( static fn ( ObjectRef $ref ): string => $ref->key(), $selection->refs() ) );
		$this->assertSame(
			array(
				'objects' => array(
					array(
						'kind' => 'term',
						'id'   => 7,
					),
					array(
						'kind' => 'post',
						'id'   => 7,
					),
				),
			),
			$selection->to_array()
		);
		$this->assertSame( array( 'post:41' ), array_map( static fn ( ObjectRef $ref ): string => $ref->key(), Selection::ids( array( 41 ) )->refs() ), 'IDs stay posts.' );
	}

	/**
	 * Malformed `objects` selections.
	 *
	 * @return array<string,array{0:mixed}>
	 */
	public static function malformed(): array {
		return array(
			'empty'         => array( array() ),
			'not a list'    => array( array( 'term' => 7 ) ),
			'unknown kind'  => array(
				array(
					array(
						'kind' => 'comment',
						'id'   => 7,
					),
				),
			),
			'id as text'    => array(
				array(
					array(
						'kind' => 'term',
						'id'   => '7',
					),
				),
			),
			'zero id'       => array(
				array(
					array(
						'kind' => 'post',
						'id'   => 0,
					),
				),
			),
			'missing kind'  => array( array( array( 'id' => 7 ) ) ),
			'unknown field' => array(
				array(
					array(
						'kind'     => 'term',
						'id'       => 7,
						'taxonomy' => 'category',
					),
				),
			),
		);
	}

	/**
	 * Check that a malformed `objects` selection is refused like the other shapes.
	 *
	 * @dataProvider malformed
	 *
	 * @param mixed $objects The `objects` value.
	 */
	public function test_a_malformed_objects_selection_is_refused( mixed $objects ): void {
		try {
			Selection::parse( array( 'objects' => $objects ), array( 'de' ) );
			$this->fail( 'The selection was accepted.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_invalid_selection', $error->error_code );
		}
	}

	public function test_objects_and_a_media_selection_name_images(): void {
		$parsed = Selection::parse(
			array(
				'objects' => array(
					array(
						'kind' => 'media',
						'id'   => 7,
					),
					array(
						'kind' => 'post',
						'id'   => 7,
					),
				),
			),
			array( 'de' )
		)['selection'];

		$this->assertSame( array( 'media:7', 'post:7' ), array_map( static fn ( $ref ): string => $ref->key(), $parsed->refs() ) );
		$this->assertTrue( $parsed->names_media() );
		$this->assertFalse( Selection::ids( array( 7 ) )->names_media() );

		$ids = Selection::parse( array( 'media' => array( 'ids' => array( 12, 13 ) ) ), array( 'de' ) )['selection'];
		$this->assertTrue( $ids->is_media() );
		$this->assertSame( array( 'media' => array( 'ids' => array( 12, 13 ) ) ), $ids->to_array() );

		$filter = Selection::parse( array( 'media' => array( 'filter' => array( 'edition' => 'de' ) ) ), array( 'en' ) )['selection'];
		$this->assertSame(
			array(
				'edition' => 'de',
				'status'  => 'missing',
			),
			$filter->filter
		);

		foreach ( array( array( 'filter' => array( 'status' => 'translated' ) ), array( 'filter' => array( 'post_type' => 'page' ) ), array( 'ids' => array( 0 ) ), array() ) as $broken ) {
			try {
				Selection::parse( array( 'media' => $broken ), array( 'de' ) );
				$this->fail( 'The selection was accepted: ' . wp_json_encode( $broken ) );
			} catch ( ServiceError $error ) {
				$this->assertSame( 'sitechorus_invalid_selection', $error->error_code );
			}
		}
	}

	public function test_the_estimate_binding_includes_the_kind(): void {
		$post = new PlannedItem( 7, 'de', 0, JobItem::ACTION_CREATE, JobItem::WAITING, 'sha256:x' );
		$term = new PlannedItem( 7, 'de', 0, JobItem::ACTION_CREATE, JobItem::WAITING, 'sha256:x', array(), null, null, 0, null, '', ObjectRef::TERM );

		$this->assertNotSame( $post->binding(), $term->binding() );
		$this->assertStringStartsWith( 'term|7|de|', $term->binding() );
	}

	public function test_terms_run_by_depth_before_posts(): void {
		$item = static fn ( string $kind, array $plan ): JobItem => new JobItem( '01JD', '01JC', 7, 'de', 0, JobItem::ACTION_CREATE, JobItem::WAITING, '', $plan, 0, 0, 0, 0, 0, array(), array(), 0, null, 0, 0, null, '', '', '', $kind );

		$top    = $item( ObjectRef::TERM, array( JobItem::TERM_DEPTH => 0 ) );
		$child  = $item( ObjectRef::TERM, array( JobItem::TERM_DEPTH => 2 ) );
		$post   = $item( ObjectRef::POST, array() );
		$legacy = new JobItem( '01JD', '01JC', 7, 'de', 0, JobItem::ACTION_CREATE, JobItem::WAITING, '', array(), 0, 0, 0, 0, 0, array(), array(), 0, null, 0, 0, null );

		$this->assertLessThan( $child->stage(), $top->stage() );
		$this->assertLessThan( $post->stage(), $child->stage() );
		$this->assertSame( JobItem::STAGE_POSTS, $legacy->stage(), 'Items stored before terms could run read as posts.' );
		$this->assertSame( 'post:7', $legacy->object()->key() );
		$this->assertSame( 'term:7', $top->object()->key() );
	}
}
