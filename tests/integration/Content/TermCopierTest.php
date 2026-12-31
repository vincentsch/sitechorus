<?php
/**
 * Adding a translation by copying a term.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Content;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TermCopier;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Storage\BaselinesTable;
use SiteChorus\Storage\RecordsTable;
use SiteChorus\Support\ServiceError;
use SiteChorus\Tests\Support\EditionsTestCase;
use WP_Term;

final class TermCopierTest extends EditionsTestCase {

	private const PRIVATE_TAXONOMY = 'sitechorus_test_shelf';

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German' );
	}

	public function tear_down(): void {
		remove_all_filters( 'sitechorus_copyable_term_meta_keys' );
		unregister_taxonomy( self::PRIVATE_TAXONOMY );

		parent::tear_down();
	}

	public function test_a_copy_has_the_same_name_slug_and_description_and_joins_the_group(): void {
		$source = self::factory()->category->create(
			array(
				'name'        => 'Garden & Yard',
				'slug'        => 'garden',
				'description' => 'All about <strong>raised beds</strong>.',
			)
		);
		update_term_meta( $source, 'colour', 'green' );
		update_term_meta( $source, 'icon', 'leaf' );
		add_filter( 'sitechorus_copyable_term_meta_keys', static fn ( array $keys ): array => array_merge( $keys, array( 'icon', '_sitechorus_group' ) ) );

		$result = ( new TermCopier() )->copy( Actor::system(), $source, 'de' );
		$copy   = get_term( (int) $result['term_id'], 'category' );

		$this->assertInstanceOf( WP_Term::class, $copy );
		$this->assertNotSame( $source, $copy->term_id );
		$this->assertSame( 'Garden &amp; Yard', $copy->name );
		$this->assertSame( 'garden', $copy->slug, 'Slugs are unique per language, so the copy keeps it.' );
		$this->assertSame( 'All about <strong>raised beds</strong>.', $copy->description );
		$this->assertSame( 0, $copy->parent );
		$this->assertSame( '', get_term_meta( $copy->term_id, 'colour', true ), 'Term meta is not copied.' );
		$this->assertSame( 'leaf', get_term_meta( $copy->term_id, 'icon', true ), 'Keys registered as copyable are.' );

		$this->assertSame( 'copy', $result['action'] );
		$this->assertFalse( $result['dry_run'] );
		$this->assertSame( 'category', $result['taxonomy'] );
		$this->assertSame( 'de', $this->stored_edition( ObjectRef::term( $copy->term_id ) ) );
		$this->assertSame(
			array(
				'group'     => $result['group'],
				'role'      => 'translation',
				'source_id' => $source,
				'origin'    => 'human',
			),
			$this->group_meta( ObjectRef::term( $copy->term_id ) )
		);
		$this->assertSame( 'original', $this->group_meta( ObjectRef::term( $source ) )['role'] );
		$this->assert_consistent( ObjectRef::term( $source ) );
		$this->assert_consistent( ObjectRef::term( $copy->term_id ) );
		$this->assertContains( 'copied', $this->activity_actions() );
		$this->assertSame( '', get_term_meta( $copy->term_id, TermCopier::RECEIPT, true ), 'Only a run leaves a receipt.' );
		$this->assert_never_tracked();

		try {
			( new TermCopier() )->copy( Actor::system(), $source, 'de' );
			$this->fail( 'A second German member was allowed.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_edition_taken', $error->error_code );
		}
	}

	public function test_the_parent_maps_to_its_translation_or_the_copy_goes_to_the_top_level(): void {
		$parent = self::factory()->category->create( array( 'name' => 'Garden' ) );
		$child  = self::factory()->category->create(
			array(
				'name'   => 'Tomatoes',
				'parent' => $parent,
			)
		);

		$orphan = ( new TermCopier() )->copy( Actor::system(), $child, 'de' );

		$this->assertSame(
			array(
				'source'              => $parent,
				'id'                  => 0,
				'missing_translation' => true,
			),
			$orphan['parent']
		);
		$this->assertSame( 0, get_term( (int) $orphan['term_id'], 'category' )->parent );

		$parent_de = (int) ( new TermCopier() )->copy( Actor::system(), $parent, 'de' )['term_id'];
		$sibling   = self::factory()->category->create(
			array(
				'name'   => 'Beans',
				'parent' => $parent,
			)
		);
		$mapped    = ( new TermCopier() )->copy( Actor::system(), $sibling, 'de' );

		$this->assertSame(
			array(
				'source'              => $parent,
				'id'                  => $parent_de,
				'missing_translation' => false,
			),
			$mapped['parent']
		);
		$this->assertSame( $parent_de, get_term( (int) $mapped['term_id'], 'category' )->parent );
	}

	public function test_a_dry_run_reports_and_changes_nothing(): void {
		$parent = self::factory()->category->create( array( 'name' => 'Garden' ) );
		$source = self::factory()->category->create(
			array(
				'name'   => 'Tomatoes',
				'parent' => $parent,
			)
		);
		$before = $this->snapshot();

		$result = ( new TermCopier() )->copy( Actor::system(), $source, 'de', true );

		$this->assertTrue( $result['dry_run'] );
		$this->assertNull( $result['term_id'] );
		$this->assertNull( $result['group'] );
		$this->assertTrue( $result['parent']['missing_translation'] );
		$this->assertSame( $before, $this->snapshot() );
	}

	public function test_copying_needs_translate_the_taxonomys_edit_terms_and_read_access(): void {
		$source = self::factory()->category->create( array( 'name' => 'Garden' ) );

		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		get_userdata( $editor )->remove_cap( Capabilities::TRANSLATE );
		get_userdata( $editor )->add_cap( Capabilities::TRANSLATE, false );
		$this->assert_forbidden( Actor::user( $editor ), $source, 'Without the translate capability.' );

		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		get_userdata( $author )->add_cap( Capabilities::TRANSLATE );
		$this->assert_forbidden( Actor::user( $author ), $source, 'Without manage_categories, the edit_terms capability of categories.' );

		get_userdata( $editor )->add_cap( Capabilities::TRANSLATE );
		$this->assertIsInt( ( new TermCopier() )->copy( Actor::user( $editor ), $source, 'de', true )['source_id'] );

		// A term of a taxonomy visitors cannot see must be one the person may edit.
		register_taxonomy(
			self::PRIVATE_TAXONOMY,
			'post',
			array(
				'public'             => true,
				'publicly_queryable' => false,
			)
		);
		$shelf = (int) wp_insert_term( 'Top shelf', self::PRIVATE_TAXONOMY )['term_id'];
		$deny  = static fn ( array $caps, string $cap, int $user_id, array $args ): array => 'edit_term' === $cap && array( $shelf ) === array_map( 'intval', array_slice( $args, 0, 1 ) ) ? array( 'do_not_allow' ) : $caps;
		add_filter( 'map_meta_cap', $deny, 10, 4 );

		try {
			$this->assert_forbidden( Actor::user( $editor ), $shelf, 'Without read access to the source.' );
		} finally {
			remove_filter( 'map_meta_cap', $deny, 10 );
		}

		$this->assertIsInt( ( new TermCopier() )->copy( Actor::user( $editor ), $shelf, 'de', true )['source_id'] );
	}

	public function test_a_run_receipt_is_stored_with_the_group_meta_and_finds_the_term(): void {
		$source = self::factory()->tag->create( array( 'name' => 'Compost' ) );

		$result = ( new TermCopier() )->create(
			Actor::system(),
			$source,
			'de',
			array(
				'name'        => 'Kompost',
				'slug'        => 'kompost',
				'description' => 'Alles über Kompost.',
			),
			'machine:wordpress-ai',
			false,
			'01JD0000000000000000000001'
		);
		$term   = get_term( (int) $result['term_id'], 'post_tag' );

		$this->assertSame( 'Kompost', $term->name );
		$this->assertSame( 'kompost', $term->slug );
		$this->assertSame( 'Alles über Kompost.', $term->description );
		$this->assertSame( 'machine:wordpress-ai', $this->group_meta( ObjectRef::term( $term->term_id ) )['origin'] );
		$this->assertSame( '01JD0000000000000000000001', get_term_meta( $term->term_id, TermCopier::RECEIPT, true ) );
		$this->assertSame( $term->term_id, TermCopier::find_by_receipt( 'post_tag', '01JD0000000000000000000001' ) );
		$this->assertNull( TermCopier::find_by_receipt( 'category', '01JD0000000000000000000001' ) );
		$this->assertNull( TermCopier::find_by_receipt( 'post_tag', '01JD0000000000000000000002' ) );
		$this->assertNull( TermCopier::find_by_receipt( 'post_tag', '' ) );
		$this->assert_never_tracked();
	}

	/**
	 * A copy by this actor is refused with `sitechorus_forbidden`, and changes nothing.
	 *
	 * @param Actor  $actor   Actor.
	 * @param int    $source  Source term.
	 * @param string $message Why.
	 */
	private function assert_forbidden( Actor $actor, int $source, string $message ): void {
		$before = $this->snapshot();

		try {
			( new TermCopier() )->copy( $actor, $source, 'de' );
			$this->fail( $message );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_forbidden', $error->error_code, $message );
		}

		$this->assertSame( $before, $this->snapshot(), $message );
	}

	/**
	 * No record or baseline exists: terms are never tracked.
	 */
	private function assert_never_tracked(): void {
		global $wpdb;

		$this->assertSame( 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . ( new RecordsTable() )->name() ) );
		$this->assertSame( 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . ( new BaselinesTable() )->name() ) );
	}
}
