<?php
/**
 * The index is a derived copy that can always be rebuilt.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Content;

use SiteChorus\Content\Index;
use SiteChorus\Content\PostCopier;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Tests\Support\EditionsTestCase;

final class IndexTest extends EditionsTestCase {

	public function test_a_rebuild_restores_an_emptied_index_to_the_same_rows(): void {
		global $wpdb;

		$this->add_edition( 'de', 'German' );

		$post = self::factory()->post->create();
		( new PostCopier() )->copy( Actor::system(), $post, 'de' );
		( new TranslationGroups() )->link(
			Actor::system(),
			'term',
			array(
				array( 'id' => self::factory()->category->create() ),
				array(
					'id'      => self::factory()->category->create(),
					'edition' => 'de',
				),
			)
		);
		self::factory()->post->create( array( 'post_type' => 'page' ) );
		self::factory()->tag->create();

		$table    = new IndexTable();
		$expected = $table->all();
		$this->assertGreaterThan( 5, count( $expected ) );

		$wpdb->query( "DELETE FROM {$table->name()}" );

		$preview = ( new Index() )->rebuild( Actor::system(), true );
		$this->assertSame( 0, $preview['rows_before'] );
		$this->assertSame( count( $expected ), $preview['rows_after'] );
		$this->assertSame( count( $expected ), $preview['added'] );
		$this->assertSame( 0, $table->count(), 'The dry run changes nothing.' );

		$result = ( new Index() )->rebuild( Actor::system() );

		$this->assertSame( count( $expected ), $result['added'] );
		$this->assertSame( $expected, $table->all() );

		// A rebuild of a correct index changes nothing.
		$again = ( new Index() )->rebuild( Actor::system(), true );
		$this->assertSame( array( 0, 0, 0 ), array( $again['added'], $again['removed'], $again['changed'] ) );
	}

	public function test_a_rebuild_reports_and_fixes_wrong_and_stale_rows(): void {
		global $wpdb;

		$this->add_edition( 'de', 'German' );
		$post  = self::factory()->post->create();
		$table = new IndexTable();

		$wpdb->update(
			$table->name(),
			array( 'edition' => 'de' ),
			array(
				'object_type' => 'post',
				'object_id'   => $post,
			)
		);
		$wpdb->insert(
			$table->name(),
			array(
				'object_type' => 'post',
				'object_id'   => 999999,
				'edition'     => 'en',
				'subtype'     => 'post',
			)
		);

		$preview = ( new Index() )->rebuild( Actor::system(), true );
		$this->assertSame( array( 0, 1, 1 ), array( $preview['added'], $preview['removed'], $preview['changed'] ) );

		( new Index() )->rebuild( Actor::system() );

		$this->assertSame( 'en', $table->find( \SiteChorus\Content\ObjectRef::post( $post ) )['edition'] );
		$this->assertNull( $table->find( \SiteChorus\Content\ObjectRef::post( 999999 ) ) );
		$this->assertContains( 'index_rebuilt', $this->activity_actions() );
	}
}
