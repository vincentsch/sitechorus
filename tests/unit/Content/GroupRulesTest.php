<?php
/**
 * Translation group rules.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Content;

use PHPUnit\Framework\TestCase;
use SiteChorus\Content\GroupRules;
use SiteChorus\Content\Member;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Support\ErrorKind;
use SiteChorus\Support\ServiceError;

final class GroupRulesTest extends TestCase {

	private const GROUP       = '01JC0000000000000000000001';
	private const OTHER_GROUP = '01JC0000000000000000000002';

	private function post( int $id, string $edition, ?string $group = null, ?string $role = null, ?int $source = null, string $created = '2026-01-01 00:00:00', string $type = 'post' ): Member {
		return new Member( ObjectRef::post( $id ), $type, $edition, $group, $role, $source, $created );
	}

	private function refusal( string $code, callable $callback ): ServiceError {
		try {
			$callback();
		} catch ( ServiceError $error ) {
			$this->assertSame( $code, $error->error_code );
			return $error;
		}

		$this->fail( "Expected {$code}." );
	}

	public function test_a_new_group_takes_the_main_edition_member_as_original(): void {
		$plan = GroupRules::plan_link( array( $this->post( 34, 'de' ), $this->post( 12, 'en' ) ), array(), array(), 'en' );

		$this->assertNull( $plan['group'] );
		$this->assertSame(
			array(
				array( 34, 'translation', 12 ),
				array( 12, 'original', null ),
			),
			array_map( static fn ( array $join ): array => array( $join['ref']->id, $join['role'], $join['source_id'] ), $plan['joins'] )
		);
	}

	public function test_without_a_main_edition_member_the_first_given_is_the_original(): void {
		$plan = GroupRules::plan_link( array( $this->post( 34, 'de' ), $this->post( 56, 'fr' ) ), array(), array(), 'en' );

		$this->assertSame( 'original', $plan['joins'][0]['role'] );
		$this->assertSame( 34, $plan['joins'][1]['source_id'] );
	}

	public function test_an_edition_is_assigned_while_linking(): void {
		// Post 34 was written in German but still counts as the main edition.
		$plan = GroupRules::plan_link( array( $this->post( 12, 'en' ), $this->post( 34, 'en' ) ), array( 'post:34' => 'de' ), array(), 'en' );

		$this->assertCount( 1, $plan['assignments'] );
		$this->assertSame( array( 34, 'en', 'de' ), array( $plan['assignments'][0]['ref']->id, $plan['assignments'][0]['from'], $plan['assignments'][0]['to'] ) );
		$this->assertSame( 'original', $plan['joins'][0]['role'] );
		$this->assertSame( 12, $plan['joins'][0]['ref']->id );
	}

	public function test_a_group_has_at_most_one_member_per_edition(): void {
		$error = $this->refusal( 'sitechorus_edition_taken', fn () => GroupRules::plan_link( array( $this->post( 12, 'en' ), $this->post( 34, 'en' ) ), array(), array(), 'en' ) );

		$this->assertSame( ErrorKind::Refused, $error->kind );
		$this->assertSame( 'en', $error->details['edition'] );

		// Joining a group that already has a German member.
		$group = array( $this->post( 12, 'en', self::GROUP, 'original' ), $this->post( 34, 'de', self::GROUP, 'translation', 12 ) );
		$this->refusal( 'sitechorus_edition_taken', fn () => GroupRules::plan_link( array( $group[0], $this->post( 56, 'de' ) ), array(), array( self::GROUP => $group ), 'en' ) );
	}

	public function test_only_objects_of_the_same_type_are_linked(): void {
		$this->refusal(
			'sitechorus_group_type_mismatch',
			fn () => GroupRules::plan_link( array( $this->post( 12, 'en' ), $this->post( 34, 'de', null, null, null, '', 'page' ) ), array(), array(), 'en' )
		);

		$this->refusal(
			'sitechorus_group_type_mismatch',
			fn () => GroupRules::plan_link( array( $this->post( 12, 'en' ), new Member( ObjectRef::term( 12 ), 'post', 'de' ) ), array(), array(), 'en' )
		);
	}

	public function test_two_groups_are_never_merged(): void {
		$first  = array( $this->post( 1, 'en', self::GROUP, 'original' ), $this->post( 2, 'de', self::GROUP, 'translation', 1 ) );
		$second = array( $this->post( 3, 'en', self::OTHER_GROUP, 'original' ), $this->post( 4, 'fr', self::OTHER_GROUP, 'translation', 3 ) );

		$this->refusal(
			'sitechorus_groups_would_merge',
			fn () => GroupRules::plan_link(
				array( $first[1], $second[1] ),
				array(),
				array(
					self::GROUP       => $first,
					self::OTHER_GROUP => $second,
				),
				'en'
			)
		);
	}

	public function test_others_join_the_existing_group_as_translations_of_its_original(): void {
		$group = array( $this->post( 12, 'en', self::GROUP, 'original' ), $this->post( 34, 'de', self::GROUP, 'translation', 12 ) );

		$plan = GroupRules::plan_link( array( $group[1], $this->post( 56, 'fr' ) ), array(), array( self::GROUP => $group ), 'en' );

		$this->assertSame( self::GROUP, $plan['group'] );
		$this->assertCount( 1, $plan['joins'] );
		$this->assertSame( array( 56, 'translation', 12 ), array( $plan['joins'][0]['ref']->id, $plan['joins'][0]['role'], $plan['joins'][0]['source_id'] ) );
		$this->assertCount( 3, $plan['members'] );

		// Linking members that are already together changes nothing.
		$again = GroupRules::plan_link( $group, array(), array( self::GROUP => $group ), 'en' );
		$this->assertSame( array(), $again['joins'] );
	}

	public function test_link_input_is_checked(): void {
		$this->refusal( 'sitechorus_link_needs_two', fn () => GroupRules::plan_link( array( $this->post( 12, 'en' ) ), array(), array(), 'en' ) );
		$this->refusal( 'sitechorus_duplicate_member', fn () => GroupRules::plan_link( array( $this->post( 12, 'en' ), $this->post( 12, 'en' ) ), array(), array(), 'en' ) );
	}

	public function test_a_linked_object_keeps_its_edition_until_it_is_unlinked(): void {
		$group = array( $this->post( 12, 'en', self::GROUP, 'original' ), $this->post( 34, 'de', self::GROUP, 'translation', 12 ) );

		$this->refusal( 'sitechorus_object_linked', fn () => GroupRules::check_assignment( $group[1], $group, 'fr' ) );
		$this->refusal( 'sitechorus_object_linked', fn () => GroupRules::plan_link( array( $group[1], $this->post( 56, 'fr' ) ), array( 'post:34' => 'it' ), array( self::GROUP => $group ), 'en' ) );

		// Same edition, or not in a group: allowed.
		GroupRules::check_assignment( $group[1], $group, 'de' );
		GroupRules::check_assignment( $this->post( 56, 'en' ), array(), 'fr' );
		$this->addToAssertionCount( 2 );
	}

	public function test_a_linked_object_may_move_only_to_remove_a_duplicate(): void {
		$german = $this->post( 1, 'de', self::GROUP, 'original' );
		$french = $this->post( 2, 'de', self::GROUP, 'translation', 1 );
		$group  = array( $german, $french );

		// Counted as German, which the original holds, with French among its own terms and free: the move removes the duplicate.
		$this->assertTrue( GroupRules::removes_duplicate( $french, $group, 'fr', array( 'de', 'fr' ) ) );

		// French taken by another member: the move would make a duplicate.
		$taken = array( $german, $french, $this->post( 3, 'fr', self::GROUP, 'translation', 1 ) );
		$this->assertFalse( GroupRules::removes_duplicate( $french, $taken, 'fr', array( 'de', 'fr' ) ) );

		// No other member holds the language it counts as in: nothing to remove, so the rule stays.
		$english = $this->post( 2, 'en', self::GROUP, 'translation', 1 );
		$this->assertFalse( GroupRules::removes_duplicate( $english, array( $german, $english ), 'fr', array( 'en', 'fr' ) ) );

		// Only to one of its own terms, and never to the edition it is in.
		$this->assertFalse( GroupRules::removes_duplicate( $french, $group, 'it', array( 'de', 'fr' ) ) );
		$this->assertFalse( GroupRules::removes_duplicate( $french, $group, 'de', array( 'de', 'fr' ) ) );
	}

	public function test_unlinking_the_original_hands_over_to_the_main_edition_member(): void {
		$group = array(
			$this->post( 10, 'de', self::GROUP, 'original', null, '2025-01-01 00:00:00' ),
			$this->post( 11, 'fr', self::GROUP, 'translation', 10, '2025-02-01 00:00:00' ),
			$this->post( 12, 'en', self::GROUP, 'translation', 10, '2025-03-01 00:00:00' ),
		);

		$plan = GroupRules::plan_unlink( $group[0], $group, 'en' );

		$this->assertFalse( $plan['dissolved'] );
		$this->assertSame( 12, $plan['original']->id );
		$this->assertSame( array( 10 ), array_map( static fn ( ObjectRef $ref ): int => $ref->id, $plan['cleared'] ) );
		$this->assertSame(
			array(
				array( 12, 'original', null ),
				array( 11, 'translation', 12 ),
			),
			array_map( static fn ( array $update ): array => array( $update['ref']->id, $update['role'], $update['source_id'] ), $plan['updates'] )
		);
	}

	public function test_without_a_main_edition_member_the_oldest_becomes_the_original(): void {
		$group = array(
			$this->post( 10, 'en', self::GROUP, 'original', null, '2025-01-01 00:00:00' ),
			$this->post( 11, 'fr', self::GROUP, 'translation', 10, '2025-03-01 00:00:00' ),
			$this->post( 12, 'de', self::GROUP, 'translation', 10, '2025-02-01 00:00:00' ),
		);

		$plan = GroupRules::plan_unlink( $group[0], $group, 'en' );

		$this->assertSame( 12, $plan['original']->id );
	}

	public function test_unlinking_a_translation_keeps_the_original(): void {
		$group = array(
			$this->post( 10, 'en', self::GROUP, 'original' ),
			$this->post( 11, 'fr', self::GROUP, 'translation', 10 ),
			$this->post( 12, 'de', self::GROUP, 'translation', 10 ),
		);

		$plan = GroupRules::plan_unlink( $group[2], $group, 'en' );

		$this->assertSame( 10, $plan['original']->id );
		$this->assertSame( array(), $plan['updates'] );
	}

	public function test_a_group_left_with_one_member_is_dissolved(): void {
		$group = array( $this->post( 12, 'en', self::GROUP, 'original' ), $this->post( 34, 'de', self::GROUP, 'translation', 12 ) );

		$plan = GroupRules::plan_unlink( $group[1], $group, 'en' );

		$this->assertTrue( $plan['dissolved'] );
		$this->assertSame( array( 34, 12 ), array_map( static fn ( ObjectRef $ref ): int => $ref->id, $plan['cleared'] ) );
	}

	public function test_unlinking_an_object_without_a_group_is_refused(): void {
		$this->refusal( 'sitechorus_not_linked', fn () => GroupRules::plan_unlink( $this->post( 12, 'en' ), array(), 'en' ) );
	}

	public function test_a_copy_needs_a_free_edition(): void {
		$group = array( $this->post( 12, 'en', self::GROUP, 'original' ), $this->post( 34, 'de', self::GROUP, 'translation', 12 ) );

		$this->refusal( 'sitechorus_edition_taken', fn () => GroupRules::check_edition_free( $group, 'de' ) );
		GroupRules::check_edition_free( $group, 'fr' );
		$this->addToAssertionCount( 1 );
	}
}
