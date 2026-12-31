<?php
/**
 * Creating a term translation from received texts, as a run does.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Sync;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TermCopier;
use SiteChorus\Security\Actor;
use SiteChorus\Sources\TranslationBatch;
use SiteChorus\Storage\BaselinesTable;
use SiteChorus\Storage\RecordsTable;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\TermParts;
use SiteChorus\Tests\Support\EditionsTestCase;

final class TermPartsTest extends EditionsTestCase {

	private const RECEIPT = '01JD00000000000000000000T1';

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German' );
	}

	public function test_a_run_creates_the_term_with_its_origin_and_receipt(): void {
		$parent    = self::factory()->category->create( array( 'name' => 'Garden' ) );
		$source    = self::factory()->category->create(
			array(
				'name'        => 'Tomatoes',
				'description' => 'Red and <em>round</em>.',
				'parent'      => $parent,
			)
		);
		$term      = get_term( $source, 'category' );
		$parts     = new TermParts();
		$segmented = $parts->segment( $term );
		$texts     = array(
			'name'             => 'Tomaten',
			'slug'             => 'tomaten',
			'description/text' => 'Rot und <1>rund</1>.',
		);

		// What an estimate counts: the parts of the document a source receives.
		$batch = TranslationBatch::of( $parts->document( $term, 'de' ), $segmented->segments() );
		$this->assertSame( array( 'name', 'slug', 'description/text' ), $batch->keys() );
		$this->assertSame( 5, $batch->words() );
		$this->assertSame( 'term', $batch->document['object']['kind'] );

		$sent = array();
		foreach ( $segmented->segments() as $segment ) {
			$sent[] = array(
				'key'  => $segment->key,
				'hash' => $segment->hash,
				'text' => $texts[ $segment->key ],
			);
		}

		$result = $parts->apply_parts(
			Actor::system(),
			$source,
			'de',
			$sent,
			array(
				'source'           => 'machine:wordpress-ai',
				'job_item'         => self::RECEIPT,
				'expect_no_member' => true,
			)
		);
		$german = get_term( (int) $result['term_id'], 'category' );

		$this->assertTrue( $result['created'] );
		$this->assertSame( array( 'name', 'slug', 'description/text' ), $result['applied'] );
		$this->assertSame( 'Tomaten', $german->name );
		$this->assertSame( 'tomaten', $german->slug );
		$this->assertSame( 'Rot und <em>rund</em>.', $german->description );
		$this->assertSame( 0, $german->parent, 'The parent has no German translation, so the term is at the top level.' );
		$this->assertSame( 'machine:wordpress-ai', $this->group_meta( ObjectRef::term( $german->term_id ) )['origin'] );
		$this->assertSame( $source, $this->group_meta( ObjectRef::term( $german->term_id ) )['source_id'] );
		$this->assertSame( self::RECEIPT, get_term_meta( $german->term_id, TermCopier::RECEIPT, true ) );
		$this->assertSame( $german->term_id, TermCopier::find_by_receipt( 'category', self::RECEIPT ) );
		$this->assert_consistent( ObjectRef::term( $german->term_id ) );

		global $wpdb;
		$this->assertSame( 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . ( new RecordsTable() )->name() ) );
		$this->assertSame( 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . ( new BaselinesTable() )->name() ) );

		// The same texts again, after the term exists: refused, nothing changes.
		$before = $this->snapshot();

		try {
			$parts->apply_parts(
				Actor::system(),
				$source,
				'de',
				$sent,
				array(
					'source'           => 'machine:wordpress-ai',
					'job_item'         => '01JD00000000000000000000T2',
					'expect_no_member' => true,
				)
			);
			$this->fail( 'Parts made for a new translation were applied to an existing one.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_translation_changed', $error->error_code );
			$this->assertSame( $german->term_id, $error->details['term'] );
		}

		$this->assertSame( $before, $this->snapshot() );
		$this->assertSame( 'Tomaten', get_term( $german->term_id, 'category' )->name );
	}

	public function test_a_dry_run_or_parts_that_all_fail_create_nothing(): void {
		$source = self::factory()->tag->create( array( 'name' => 'Compost' ) );
		$before = $this->snapshot();
		$parts  = new TermParts();

		$dry = $parts->apply_parts(
			Actor::system(),
			$source,
			'de',
			array(
				array(
					'key'  => 'name',
					'hash' => (string) $parts->segment( get_term( $source ) )->segment( 'name' )?->hash,
					'text' => 'Kompost',
				),
			),
			array( 'dry_run' => true )
		);

		$this->assertTrue( $dry['created'] );
		$this->assertNull( $dry['term_id'] );
		$this->assertSame( array( 'name' ), $dry['applied'] );

		$failed = $parts->apply_parts(
			Actor::system(),
			$source,
			'de',
			array(
				array(
					'key'  => 'name',
					'hash' => 'sha256:stale',
					'text' => 'Kompost',
				),
			)
		);

		$this->assertFalse( $failed['created'] );
		$this->assertSame( array(), $failed['applied'] );
		$this->assertSame( 'sitechorus_source_changed', $failed['rejected'][0]['code'] );
		$this->assertSame( $before, $this->snapshot() );
	}

	public function test_a_term_is_addressed_through_the_term_it_was_made_from(): void {
		$this->add_edition( 'fr', 'French' );
		$source = self::factory()->category->create( array( 'name' => 'Garden' ) );
		$german = (int) ( new TermCopier() )->copy( Actor::system(), $source, 'de' )['term_id'];
		( new TermCopier() )->copy( Actor::system(), $german, 'fr' );

		$parts = new TermParts();

		$this->assertSame( $german, $parts->member_for( $source, 'de' )?->ref->id );

		foreach ( array(
			array( $source, 'fr', 'sitechorus_tracks_other_source' ),
			array( $german, 'en', 'sitechorus_not_a_translation' ),
			array( $source, 'en', 'sitechorus_edition_taken' ),
		) as $case ) {
			try {
				$parts->member_for( $case[0], $case[1] );
				$this->fail( $case[2] );
			} catch ( ServiceError $error ) {
				$this->assertSame( $case[2], $error->error_code );
			}
		}
	}
}
