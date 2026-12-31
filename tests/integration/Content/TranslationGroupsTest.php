<?php
/**
 * Linking and unlinking keep meta, taxonomy and index consistent.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Content;

use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\EditionTerms;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Content\TranslationState;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\Ulid;
use SiteChorus\Support\ServiceError;
use SiteChorus\Tests\Support\EditionsTestCase;

final class TranslationGroupsTest extends EditionsTestCase {

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'fr', 'French' );
	}

	private function groups(): TranslationGroups {
		return new TranslationGroups();
	}

	private function refusal( string $code, callable $callback ): ServiceError {
		try {
			$callback();
		} catch ( ServiceError $error ) {
			$this->assertSame( $code, $error->error_code, $error->getMessage() );
			return $error;
		}

		$this->fail( "Expected {$code}." );
	}

	public function test_linking_posts_assigns_the_edition_and_records_the_group(): void {
		$english = self::factory()->post->create( array( 'post_title' => 'Harbour walk' ) );
		$german  = self::factory()->post->create( array( 'post_title' => 'Hafenspaziergang' ) );

		// Written in German, but created as a normal post in the main edition.
		$this->assertSame( 'en', $this->stored_edition( ObjectRef::post( $german ) ) );

		$result = $this->groups()->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $english ),
				array(
					'id'      => $german,
					'edition' => 'de',
				),
			)
		);

		$this->assertTrue( $result['new_group'] );
		$this->assertTrue( Ulid::is_valid( (string) $result['group'] ) );
		$this->assertSame( 'de', $this->stored_edition( ObjectRef::post( $german ) ) );

		$this->assertSame(
			array(
				'group'     => $result['group'],
				'role'      => 'original',
				'source_id' => null,
				'origin'    => null,
			),
			$this->group_meta( ObjectRef::post( $english ) )
		);
		$this->assertSame(
			array(
				'group'     => $result['group'],
				'role'      => 'translation',
				'source_id' => $english,
				'origin'    => 'human',
			),
			$this->group_meta( ObjectRef::post( $german ) )
		);

		$this->assert_consistent( ObjectRef::post( $english ) );
		$this->assert_consistent( ObjectRef::post( $german ) );
		$this->assertSame( array( 'edition_assigned', 'linked' ), array_slice( $this->activity_actions(), -2 ) );

		$state = ( new TranslationState() )->for_object( Actor::system(), ObjectRef::post( $english ) );
		$this->assertSame(
			array(
				array(
					'edition'              => 'de',
					'id'                   => $german,
					'role'                 => 'translation',
					'status'               => 'unknown_baseline',
					'left_untranslated_by' => null,
					'market_reason'        => null,
					'taken_by'             => null,
					'url'                  => null,
				),
				array(
					'edition'              => 'fr',
					'id'                   => null,
					'role'                 => null,
					'status'               => 'missing',
					'left_untranslated_by' => null,
					'market_reason'        => null,
					'taken_by'             => null,
					'url'                  => null,
				),
			),
			$state['translations']
		);
	}

	public function test_a_link_names_its_members_and_says_what_stayed_the_same(): void {
		$english = self::factory()->post->create(
			array(
				'post_title' => 'Our team',
				'post_type'  => 'page',
			)
		);
		$german  = self::factory()->post->create(
			array(
				'post_title' => 'Unser Team',
				'post_type'  => 'page',
			)
		);
		$members = array(
			array( 'id' => $english ),
			array(
				'id'      => $german,
				'edition' => 'de',
			),
		);
		$content = get_post_field( 'post_content', $german );
		$slug    = get_post_field( 'post_name', $german );

		$preview = $this->groups()->link( Actor::system(), 'post', $members, true );

		$this->assertSame(
			array(
				array(
					'kind'      => 'post',
					'id'        => $english,
					'type'      => 'page',
					'title'     => 'Our team',
					'edition'   => 'en',
					'role'      => 'original',
					'source_id' => null,
				),
				array(
					'kind'      => 'post',
					'id'        => $german,
					'type'      => 'page',
					'title'     => 'Unser Team',
					'edition'   => 'de',
					'role'      => 'translation',
					'source_id' => $english,
				),
			),
			$preview['members']
		);
		$this->assertSame(
			array(
				array(
					'kind'  => 'post',
					'id'    => $german,
					'type'  => 'page',
					'title' => 'Unser Team',
					'from'  => 'en',
					'to'    => 'de',
				),
			),
			$preview['assignments']
		);
		$this->assertSame(
			array(
				'Link these as translations of each other: "Our team" (English), "Unser Team" (German).',
				'Move "Unser Team" from English to German first.',
				'Their texts and publication states stay as they are.',
				'The language switcher will lead from each of them to the others where they are published and their language is live. The language links for search engines will do the same for the pages they may index.',
				'SiteChorus has no record yet of which version of "Our team" "Unser Team" matches, so it is Not checked yet until someone marks it as up to date. Until then, a change of the original does not mark it as outdated.',
			),
			$preview['summary'],
			'A member that moves gets its address in German, so the addresses are not said to stay.'
		);

		$result = $this->groups()->link( Actor::system(), 'post', $members );

		$this->assertSame( $preview['members'], $result['members'] );
		$this->assertSame(
			array(
				'Linked "Our team" (English) and "Unser Team" (German) as translations of each other.',
				'Moved "Unser Team" from English to German first.',
				'Their texts and publication states did not change.',
				'The language switcher now leads from each of them to the others where they are published and their language is live. The language links for search engines do the same for the pages they may index.',
				'SiteChorus has no record yet of which version of "Our team" "Unser Team" matches, so it is Not checked yet until someone marks it as up to date. Until then, a change of the original does not mark it as outdated.',
			),
			$result['summary']
		);
		$this->assertSame( $content, get_post_field( 'post_content', $german ) );
		$this->assertSame( $slug, get_post_field( 'post_name', $german ) );
		$this->assertSame( 'publish', get_post_status( $german ) );

		// The Activity line's details keep IDs only.
		$entries = ( new \SiteChorus\Storage\ActivityLog() )->page( Actor::system(), 5, 0, array( 'kind' => 'translations' ) )['entries'];
		$linked  = array_values( array_filter( $entries, static fn ( array $entry ): bool => 'linked' === $entry['action'] ) )[0];
		$this->assertSame( array( 'kind', 'id', 'edition', 'role', 'source_id' ), array_keys( $linked['details']['members'][0] ) );

		// The same link again changes nothing.
		$this->assertSame( array( 'Nothing would change.' ), $this->groups()->link( Actor::system(), 'post', $members, true )['summary'] );
		$this->assertSame( array( 'Nothing changed.' ), $this->groups()->link( Actor::system(), 'post', $members )['summary'] );
	}

	public function test_a_link_without_a_move_keeps_the_addresses_and_names_no_term_or_draft_as_not_checked(): void {
		$english = self::factory()->post->create( array( 'post_title' => 'Harbour walk' ) );
		$german  = \SiteChorus\Editions\EditionContext::creating_in( 'de', fn () => self::factory()->post->create( array( 'post_title' => 'Hafenspaziergang' ) ) );
		$draft   = \SiteChorus\Editions\EditionContext::creating_in(
			'fr',
			fn () => self::factory()->post->create(
				array(
					'post_title'  => 'Promenade au port',
					'post_status' => 'draft',
				)
			)
		);

		$summary = $this->groups()->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $english ),
				array( 'id' => $german ),
				array( 'id' => $draft ),
			)
		)['summary'];

		$this->assertSame(
			array(
				'Linked "Harbour walk" (English), "Hafenspaziergang" (German), and "Promenade au port" (French) as translations of each other.',
				'Their texts and publication states did not change.',
				'Their addresses did not change.',
				'The language switcher now leads from each of them to the others where they are published and their language is live. The language links for search engines do the same for the pages they may index.',
				'SiteChorus has no record yet of which version of "Harbour walk" "Hafenspaziergang" matches, so it is Not checked yet until someone marks it as up to date. Until then, a change of the original does not mark it as outdated.',
			),
			$summary,
			'The French draft is a draft, not Not checked yet.'
		);

		$walks    = self::factory()->category->create( array( 'name' => 'Walks' ) );
		$spaziert = \SiteChorus\Editions\EditionContext::creating_in( 'de', fn () => self::factory()->category->create( array( 'name' => 'Spaziergänge' ) ) );
		$terms    = $this->groups()->link(
			Actor::system(),
			'term',
			array(
				array( 'id' => $walks ),
				array( 'id' => $spaziert ),
			),
			true
		);

		$this->assertSame(
			array(
				'Link these as translations of each other: "Walks" (English), "Spaziergänge" (German).',
				'Their texts and publication states stay as they are.',
				'Their addresses stay as they are.',
				'The language switcher will lead from each of them to the others where they are published and their language is live. The language links for search engines will do the same for the pages they may index.',
			),
			$terms['summary'],
			'A term with a translation is up to date.'
		);
		$this->assertSame( array( 'category', 'category' ), array_column( $terms['members'], 'type' ) );
		$this->assertSame( array( 'Walks', 'Spaziergänge' ), array_column( $terms['members'], 'title' ) );
	}

	public function test_a_draft_translation_has_the_draft_status(): void {
		$english = self::factory()->post->create();
		$german  = self::factory()->post->create( array( 'post_status' => 'draft' ) );

		$this->groups()->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $english ),
				array(
					'id'      => $german,
					'edition' => 'de',
				),
			)
		);

		$state = ( new TranslationState() )->for_object( Actor::system(), ObjectRef::post( $english ) );
		$this->assertSame( 'draft', $state['translations'][0]['status'] );
	}

	public function test_linking_terms_uses_the_term_taxonomy_id_inside_the_relationship_only(): void {
		$english = self::factory()->category->create( array( 'name' => 'Walks' ) );
		$german  = self::factory()->category->create( array( 'name' => 'Spaziergänge' ) );

		$result = $this->groups()->link(
			Actor::system(),
			'term',
			array(
				array( 'id' => $english ),
				array(
					'id'      => $german,
					'edition' => 'de',
				),
			)
		);

		$term_taxonomy_id = (int) get_term( $german )->term_taxonomy_id;
		$assigned         = wp_get_object_terms( $term_taxonomy_id, EditionTerms::TERM_TAXONOMY, array( 'fields' => 'slugs' ) );

		$this->assertSame( array( 'de' ), $assigned );
		$this->assertSame( 'de', $this->index_row( ObjectRef::term( $german ) )['edition'] );
		$this->assertSame( 'category', $this->index_row( ObjectRef::term( $german ) )['subtype'] );
		$this->assertSame( $english, $this->group_meta( ObjectRef::term( $german ) )['source_id'] );
		$this->assertSame( $result['group'], get_term_meta( $english, '_sitechorus_group', true ) );
		$this->assert_consistent( ObjectRef::term( $english ) );
		$this->assert_consistent( ObjectRef::term( $german ) );

		$state = ( new TranslationState() )->for_object( Actor::system(), ObjectRef::term( $english ) );
		$this->assertSame( 'up_to_date', $state['translations'][0]['status'], 'A linked term is up to date: terms are never Not checked yet.' );
	}

	public function test_objects_join_an_existing_group(): void {
		$english = self::factory()->post->create();
		$german  = self::factory()->post->create();
		$french  = self::factory()->post->create();

		$first  = $this->groups()->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $english ),
				array(
					'id'      => $german,
					'edition' => 'de',
				),
			)
		);
		$second = $this->groups()->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $german ),
				array(
					'id'      => $french,
					'edition' => 'fr',
				),
			)
		);

		$this->assertFalse( $second['new_group'] );
		$this->assertSame( $first['group'], $second['group'] );
		$this->assertSame( $english, $this->group_meta( ObjectRef::post( $french ) )['source_id'] );
		$this->assert_consistent( ObjectRef::post( $french ) );
	}

	public function test_link_rules_are_enforced_by_the_service(): void {
		$english = self::factory()->post->create();
		$other   = self::factory()->post->create();
		$page    = self::factory()->post->create( array( 'post_type' => 'page' ) );

		$this->refusal( 'sitechorus_edition_taken', fn () => $this->groups()->link( Actor::system(), 'post', array( array( 'id' => $english ), array( 'id' => $other ) ) ) );
		$this->refusal(
			'sitechorus_group_type_mismatch',
			fn () => $this->groups()->link(
				Actor::system(),
				'post',
				array(
					array( 'id' => $english ),
					array(
						'id'      => $page,
						'edition' => 'de',
					),
				)
			)
		);
		$this->refusal(
			'sitechorus_edition_not_found',
			fn () => $this->groups()->link(
				Actor::system(),
				'post',
				array(
					array( 'id' => $english ),
					array(
						'id'      => $other,
						'edition' => 'xx',
					),
				)
			)
		);
		$this->refusal( 'sitechorus_object_not_found', fn () => $this->groups()->link( Actor::system(), 'post', array( array( 'id' => $english ), array( 'id' => 999999 ) ) ) );

		$a = self::factory()->post->create();
		$b = self::factory()->post->create();
		$c = self::factory()->post->create();
		$d = self::factory()->post->create();
		$this->groups()->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $a ),
				array(
					'id'      => $b,
					'edition' => 'de',
				),
			)
		);
		$this->groups()->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $c ),
				array(
					'id'      => $d,
					'edition' => 'fr',
				),
			)
		);
		$this->refusal( 'sitechorus_groups_would_merge', fn () => $this->groups()->link( Actor::system(), 'post', array( array( 'id' => $b ), array( 'id' => $d ) ) ) );

		// A linked post's edition only changes after it is unlinked.
		$this->refusal( 'sitechorus_object_linked', fn () => ( new EditionAssignments() )->assign( Actor::system(), ObjectRef::post( $b ), 'fr' ) );
	}

	public function test_attachments_are_never_linked(): void {
		$attachment = self::factory()->attachment->create();
		$english    = self::factory()->post->create();

		$this->refusal(
			'sitechorus_type_not_translatable',
			fn () => $this->groups()->link(
				Actor::system(),
				'post',
				array(
					array( 'id' => $english ),
					array(
						'id'      => $attachment,
						'edition' => 'de',
					),
				)
			)
		);
		$this->assertNull( $this->index_row( ObjectRef::post( $attachment ) ) );
	}

	public function test_unlinking_the_original_hands_over_and_keeps_everything_consistent(): void {
		$english = self::factory()->post->create( array( 'post_date' => '2025-01-01 00:00:00' ) );
		$german  = self::factory()->post->create( array( 'post_date' => '2025-02-01 00:00:00' ) );
		$french  = self::factory()->post->create( array( 'post_date' => '2025-03-01 00:00:00' ) );

		$group = $this->groups()->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $english ),
				array(
					'id'      => $german,
					'edition' => 'de',
				),
				array(
					'id'      => $french,
					'edition' => 'fr',
				),
			)
		)['group'];

		$preview = $this->groups()->unlink( Actor::system(), ObjectRef::post( $english ), true );
		$this->assertSame(
			array(
				'kind' => 'post',
				'id'   => $german,
			),
			$preview['original']
		);
		$this->assertSame( 'original', $this->group_meta( ObjectRef::post( $english ) )['role'], 'The preview changes nothing.' );
		$this->assertSame( array( sprintf( 'Take "%s" out of its translations. Its language stays.', get_post_field( 'post_title', $english ) ) ), $preview['summary'] );

		$result = $this->groups()->unlink( Actor::system(), ObjectRef::post( $english ) );

		$this->assertFalse( $result['dissolved'] );
		$this->assertSame( array( sprintf( 'Took "%s" out of its translations. It kept its language.', get_post_field( 'post_title', $english ) ) ), $result['summary'], 'The real call says what it did.' );
		$this->assertSame(
			array(
				'group'     => null,
				'role'      => null,
				'source_id' => null,
				'origin'    => null,
			),
			$this->group_meta( ObjectRef::post( $english ) )
		);
		$this->assertSame( 'en', $this->stored_edition( ObjectRef::post( $english ) ), 'Unlinking keeps the language.' );
		$this->assertSame( 'original', $this->group_meta( ObjectRef::post( $german ) )['role'] );
		$this->assertNull( $this->group_meta( ObjectRef::post( $german ) )['source_id'] );
		$this->assertSame( $german, $this->group_meta( ObjectRef::post( $french ) )['source_id'] );
		$this->assertSame( $group, $this->group_meta( ObjectRef::post( $french ) )['group'] );

		foreach ( array( $english, $german, $french ) as $id ) {
			$this->assert_consistent( ObjectRef::post( $id ) );
		}

		// The last two: the group dissolves.
		$title = get_post_field( 'post_title', $french );
		$this->assertSame(
			array( sprintf( 'Take "%s" out of its translations. Its language stays.', $title ), 'No translations are left, so the group ends.' ),
			$this->groups()->unlink( Actor::system(), ObjectRef::post( $french ), true )['summary']
		);
		$last = $this->groups()->unlink( Actor::system(), ObjectRef::post( $french ) );
		$this->assertTrue( $last['dissolved'] );
		$this->assertSame( array( sprintf( 'Took "%s" out of its translations. It kept its language.', $title ), 'No translations were left, so the group ended.' ), $last['summary'] );
		$this->assertNull( $this->group_meta( ObjectRef::post( $german ) )['group'] );
		$this->assertSame( '', $this->index_row( ObjectRef::post( $german ) )['group_id'] );
		$this->assertSame( 'de', $this->index_row( ObjectRef::post( $german ) )['edition'] );

		$this->refusal( 'sitechorus_not_linked', fn () => $this->groups()->unlink( Actor::system(), ObjectRef::post( $german ) ) );
	}

	public function test_dry_runs_change_nothing(): void {
		$english = self::factory()->post->create();
		$german  = self::factory()->post->create();
		$term    = self::factory()->category->create();
		$term_de = self::factory()->category->create();

		$before = $this->snapshot();

		$link = $this->groups()->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $english ),
				array(
					'id'      => $german,
					'edition' => 'de',
				),
			),
			true
		);
		$this->groups()->link(
			Actor::system(),
			'term',
			array(
				array( 'id' => $term ),
				array(
					'id'      => $term_de,
					'edition' => 'de',
				),
			),
			true
		);
		( new EditionAssignments() )->assign( Actor::system(), ObjectRef::post( $german ), 'fr', true );

		$this->assertTrue( $link['dry_run'] );
		$this->assertNull( $link['group'] );
		$this->assertSame(
			array(
				array(
					'kind'  => 'post',
					'id'    => $german,
					'type'  => 'post',
					'title' => get_post_field( 'post_title', $german ),
					'from'  => 'en',
					'to'    => 'de',
				),
			),
			$link['assignments']
		);
		$this->assertSame( $before, $this->snapshot() );

		$this->groups()->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $english ),
				array(
					'id'      => $german,
					'edition' => 'de',
				),
			)
		);
		$before = $this->snapshot();
		$this->groups()->unlink( Actor::system(), ObjectRef::post( $german ), true );
		$this->assertSame( $before, $this->snapshot() );
	}

	public function test_trash_keeps_a_post_in_its_group_and_deleting_it_removes_it(): void {
		$english = self::factory()->post->create();
		$german  = self::factory()->post->create();
		$french  = self::factory()->post->create();
		$group   = $this->groups()->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $english ),
				array(
					'id'      => $german,
					'edition' => 'de',
				),
				array(
					'id'      => $french,
					'edition' => 'fr',
				),
			)
		)['group'];

		wp_trash_post( $german );
		$this->assertSame( $group, $this->group_meta( ObjectRef::post( $german ) )['group'] );
		$this->assert_consistent( ObjectRef::post( $german ) );

		wp_delete_post( $german, true );
		$this->assertNull( $this->index_row( ObjectRef::post( $german ) ) );
		$this->assertSame( array( $english, $french ), \SiteChorus\Content\GroupMeta::member_ids( 'post', (string) $group ) );

		// Deleting the original hands over; the last member left alone is unlinked.
		wp_delete_post( $english, true );
		$this->assertNull( $this->group_meta( ObjectRef::post( $french ) )['group'] );
		$this->assert_consistent( ObjectRef::post( $french ) );
		$this->assertContains( 'unlinked', $this->activity_actions() );
	}

	public function test_deleting_a_linked_term_removes_its_relationship_and_index_row(): void {
		global $wpdb;

		$english = self::factory()->category->create();
		$german  = self::factory()->category->create();
		$this->groups()->link(
			Actor::system(),
			'term',
			array(
				array( 'id' => $english ),
				array(
					'id'      => $german,
					'edition' => 'de',
				),
			)
		);

		$term_taxonomy_id = (int) get_term( $german )->term_taxonomy_id;

		wp_delete_term( $german, 'category' );

		$relationships = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->term_relationships} tr JOIN {$wpdb->term_taxonomy} tt USING (term_taxonomy_id) WHERE tr.object_id = %d AND tt.taxonomy = %s",
				$term_taxonomy_id,
				EditionTerms::TERM_TAXONOMY
			)
		);

		$this->assertSame( 0, $relationships );
		$this->assertNull( $this->index_row( ObjectRef::term( $german ) ) );
		$this->assertNull( $this->group_meta( ObjectRef::term( $english ) )['group'], 'The group of two dissolved.' );
		$this->assert_consistent( ObjectRef::term( $english ) );
	}
}
