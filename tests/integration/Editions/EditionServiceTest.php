<?php
/**
 * Creating, changing and deleting editions.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Editions;

use SiteChorus\Content\EditionTerms;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionService;
use SiteChorus\Security\Actor;
use SiteChorus\Security\HtmlFiltering;
use SiteChorus\Security\Capabilities;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Support\ServiceError;
use SiteChorus\Tests\Support\EditionsTestCase;

final class EditionServiceTest extends EditionsTestCase {

	private function service(): EditionService {
		return new EditionService();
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

	public function test_a_new_language_starts_hidden_at_its_prefix_and_can_go_live(): void {
		$created = $this->service()->create(
			Actor::system(),
			array(
				'id'          => 'de',
				'language'    => 'de',
				'locale'      => 'de_DE',
				'name'        => 'German',
				'native_name' => 'Deutsch',
			)
		);

		$this->assertSame( 'hidden', $created['edition']['state'] );
		$this->assertSame(
			array(
				'mode'   => 'prefix',
				'prefix' => 'de',
			),
			$created['edition']['address']
		);
		$this->assertFalse( $created['edition']['main'] );
		$this->assertSame( 1, $created['edition']['order'] );
		$this->assertInstanceOf( \WP_Term::class, get_term_by( 'slug', 'de', EditionTerms::POST_TAXONOMY ) );
		$this->assertInstanceOf( \WP_Term::class, get_term_by( 'slug', 'de', EditionTerms::TERM_TAXONOMY ) );

		$launched = $this->service()->launch( Actor::system(), 'de' );
		$this->assertTrue( $launched['changed'] );
		$this->assertTrue( ( new EditionRegistry() )->get( 'de' )->is_live() );
		$this->assertFalse( $this->service()->launch( Actor::system(), 'de' )['changed'] );

		$this->service()->hide( Actor::system(), 'de' );
		$this->assertFalse( ( new EditionRegistry() )->get( 'de' )->is_live() );

		$this->assertSame( array( 'edition_created', 'edition_launched', 'edition_hidden' ), array_slice( $this->activity_actions(), -3 ) );
	}

	public function test_a_language_created_without_an_address_needs_a_usable_prefix(): void {
		$before = $this->snapshot();

		$this->refusal(
			'sitechorus_invalid_prefix',
			fn () => $this->service()->create(
				Actor::system(),
				array(
					'id'       => 'feed',
					'language' => 'fr',
					'locale'   => 'fr_FR',
					'name'     => 'French',
				)
			)
		);
		$this->refusal(
			'sitechorus_invalid_prefix',
			fn () => $this->service()->create(
				Actor::system(),
				array(
					'id'       => 'wp-admin',
					'language' => 'fr',
					'locale'   => 'fr_FR',
					'name'     => 'French',
				)
			)
		);

		$this->assertSame( $before, $this->snapshot() );
		$this->assertFalse( ( new EditionRegistry() )->has( 'feed' ) );
	}

	public function test_main_edition_rules(): void {
		$this->refusal( 'sitechorus_main_edition_must_be_live', fn () => $this->service()->hide( Actor::system(), 'en' ) );
		$this->refusal( 'sitechorus_main_edition_delete_refused', fn () => $this->service()->delete( Actor::system(), 'en' ) );
		$this->refusal(
			'sitechorus_new_edition_hidden',
			fn () => $this->service()->create(
				Actor::system(),
				array(
					'id'       => 'fr',
					'language' => 'fr',
					'locale'   => 'fr_FR',
					'name'     => 'French',
					'state'    => 'live',
				)
			)
		);
		$this->refusal(
			'sitechorus_main_edition_change_refused',
			fn () => $this->service()->create(
				Actor::system(),
				array(
					'id'       => 'fr',
					'language' => 'fr',
					'locale'   => 'fr_FR',
					'name'     => 'French',
					'main'     => true,
				)
			)
		);

		$this->add_edition( 'de', 'German' );
		$this->refusal( 'sitechorus_main_edition_change_refused', fn () => $this->service()->update( Actor::system(), 'de', array( 'main' => true ) ) );
		$this->refusal( 'sitechorus_root_address_not_main', fn () => $this->service()->update( Actor::system(), 'de', array( 'address' => array( 'mode' => 'root' ) ) ) );

		// Moving the main edition to a prefix keeps it the main edition.
		$moved = $this->service()->update(
			Actor::system(),
			'en',
			array(
				'address' => array(
					'mode'   => 'prefix',
					'prefix' => 'en',
				),
			)
		);
		$this->assertTrue( $moved['edition']['main'] );
		$this->assertSame( 'en', ( new EditionRegistry() )->main()->id );
		$this->assertSame( array( 'address' ), $moved['fields'] );
	}

	public function test_updates_validate_the_whole_document(): void {
		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'fr', 'French' );

		$this->refusal(
			'sitechorus_duplicate_prefix',
			fn () => $this->service()->update(
				Actor::system(),
				'fr',
				array(
					'address' => array(
						'mode'   => 'prefix',
						'prefix' => 'de',
					),
				)
			)
		);
		$this->refusal( 'sitechorus_edition_id_immutable', fn () => $this->service()->update( Actor::system(), 'fr', array( 'id' => 'fra' ) ) );
		$this->refusal( 'sitechorus_edition_exists', fn () => $this->add_edition( 'de', 'German again', false, array( 'language' => 'de-CH' ) ) );
		$this->refusal( 'sitechorus_edition_not_found', fn () => $this->service()->update( Actor::system(), 'it', array( 'name' => 'Italian' ) ) );

		$this->service()->update( Actor::system(), 'fr', array( 'fallback_edition' => 'de' ) );
		$this->refusal( 'sitechorus_fallback_cycle', fn () => $this->service()->update( Actor::system(), 'de', array( 'fallback_edition' => 'fr' ) ) );
	}

	public function test_reorder_needs_every_edition_once(): void {
		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'fr', 'French' );

		$result = $this->service()->reorder( Actor::system(), array( 'fr', 'en', 'de' ) );

		$this->assertSame( array( 'fr', 'en', 'de' ), $result['editions'] );
		$this->assertSame( array( 'fr', 'en', 'de' ), array_map( static fn ( $e ) => $e->id, ( new EditionRegistry() )->all() ) );
		$this->refusal( 'sitechorus_invalid_order', fn () => $this->service()->reorder( Actor::system(), array( 'fr', 'en' ) ) );
	}

	public function test_every_dry_run_changes_nothing(): void {
		$this->add_edition( 'de', 'German' );
		$post = self::factory()->post->create();
		( new TranslationGroups() )->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => self::factory()->post->create() ),
				array(
					'id'      => $post,
					'edition' => 'de',
				),
			)
		);

		$before = $this->snapshot();

		$this->service()->create(
			Actor::system(),
			array(
				'id'       => 'fr',
				'language' => 'fr',
				'locale'   => 'fr_FR',
				'name'     => 'French',
			),
			true
		);
		$this->service()->update( Actor::system(), 'de', array( 'name' => 'Deutsch' ), true );
		$this->service()->hide( Actor::system(), 'de', true );
		$this->service()->reorder( Actor::system(), array( 'de', 'en' ), true );
		$this->service()->delete( Actor::system(), 'de', 'en', false, true );
		$this->service()->delete( Actor::system(), 'de', null, true, true );

		$this->assertSame( $before, $this->snapshot() );
		$this->assertFalse( get_term_by( 'slug', 'fr', EditionTerms::POST_TAXONOMY ) );
	}

	public function test_deletion_is_refused_while_content_exists_or_another_edition_falls_back_to_it(): void {
		$this->add_edition( 'de', 'German' );
		$this->add_edition(
			'at',
			'German (Austria)',
			true,
			array(
				'language'         => 'de-AT',
				'locale'           => 'de_AT',
				'fallback_edition' => 'de',
			)
		);

		$error = $this->refusal( 'sitechorus_edition_is_fallback', fn () => $this->service()->delete( Actor::system(), 'de', 'en' ) );
		$this->assertSame( array( 'at' ), $error->details['fallbacks'] );

		$post = self::factory()->post->create();
		( new TranslationGroups() )->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => self::factory()->post->create() ),
				array(
					'id'      => $post,
					'edition' => 'at',
				),
			)
		);

		$error = $this->refusal( 'sitechorus_edition_has_content', fn () => $this->service()->delete( Actor::system(), 'at' ) );
		$this->assertSame( 1, $error->details['posts'] );
		$this->refusal( 'sitechorus_delete_options_conflict', fn () => $this->service()->delete( Actor::system(), 'at', 'en', true ) );
	}

	public function test_deleting_with_reassign_to_moves_content_and_hands_over_the_original(): void {
		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'fr', 'French' );
		$this->add_edition( 'it', 'Italian' );

		// A group without a main-edition member: German is the original.
		$german  = self::factory()->post->create( array( 'post_date' => '2025-01-01 00:00:00' ) );
		$french  = self::factory()->post->create( array( 'post_date' => '2025-03-01 00:00:00' ) );
		$italian = self::factory()->post->create( array( 'post_date' => '2025-02-01 00:00:00' ) );
		$group   = ( new TranslationGroups() )->link(
			Actor::system(),
			'post',
			array(
				array(
					'id'      => $german,
					'edition' => 'de',
				),
				array(
					'id'      => $french,
					'edition' => 'fr',
				),
				array(
					'id'      => $italian,
					'edition' => 'it',
				),
			)
		)['group'];

		// A German post whose group has nobody in French keeps its group when it moves.
		$lonely_de = self::factory()->post->create();
		$english   = self::factory()->post->create();
		$other     = ( new TranslationGroups() )->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $english ),
				array(
					'id'      => $lonely_de,
					'edition' => 'de',
				),
			)
		)['group'];

		$term          = self::factory()->category->create();
		$term_original = self::factory()->category->create();
		( new TranslationGroups() )->link(
			Actor::system(),
			'term',
			array(
				array( 'id' => $term_original ),
				array(
					'id'      => $term,
					'edition' => 'de',
				),
			)
		);

		// A German term whose group already has a French member leaves it.
		$term_de = self::factory()->category->create( array( 'name' => 'Brot &amp; Kuchen' ) );
		$term_fr = self::factory()->category->create( array( 'name' => 'Pain &amp; gâteaux' ) );
		( new TranslationGroups() )->link(
			Actor::system(),
			'term',
			array(
				array(
					'id'      => $term_de,
					'edition' => 'de',
				),
				array(
					'id'      => $term_fr,
					'edition' => 'fr',
				),
			)
		);

		$preview = $this->service()->delete( Actor::system(), 'de', 'fr', false, true );
		$this->assertTrue( $preview['dry_run'] );
		$this->assertTrue( ( new EditionRegistry() )->has( 'de' ) );
		$this->assertSame(
			array(
				'posts' => 2,
				'terms' => 2,
			),
			$preview['content']
		);

		$result = $this->service()->delete( Actor::system(), 'de', 'fr' );

		$this->assertFalse( ( new EditionRegistry() )->has( 'de' ) );
		$this->assertFalse( get_term_by( 'slug', 'de', EditionTerms::POST_TAXONOMY ) );
		// A move that leaves its group names the member that stays there.
		$this->assertContains(
			array(
				'kind'         => 'post',
				'id'           => $german,
				'type'         => 'post',
				'title'        => get_post_field( 'post_title', $german ),
				'left_group'   => true,
				'group_member' => array(
					'id'    => $french,
					'title' => get_post_field( 'post_title', $french ),
				),
				'post_status'  => 'publish',
				'role'         => null,
				'original'     => null,
			),
			$result['moved']
		);
		$this->assertContains(
			array(
				'kind'         => 'post',
				'id'           => $lonely_de,
				'type'         => 'post',
				'title'        => get_post_field( 'post_title', $lonely_de ),
				'left_group'   => false,
				'group_member' => null,
				'post_status'  => 'publish',
				'role'         => 'translation',
				'original'     => array(
					'id'    => $english,
					'title' => get_post_field( 'post_title', $english ),
				),
			),
			$result['moved']
		);
		$this->assertContains(
			array(
				'kind'         => 'term',
				'id'           => $term,
				'type'         => 'category',
				'title'        => get_term( $term )->name,
				'left_group'   => false,
				'group_member' => null,
				'post_status'  => null,
				'role'         => 'translation',
				'original'     => array(
					'id'    => $term_original,
					'title' => get_term( $term_original )->name,
				),
			),
			$result['moved']
		);
		$this->assertContains(
			array(
				'kind'         => 'term',
				'id'           => $term_de,
				'type'         => 'category',
				'title'        => 'Brot & Kuchen',
				'left_group'   => true,
				'group_member' => array(
					'id'    => $term_fr,
					'title' => 'Pain & gâteaux',
				),
				'post_status'  => null,
				'role'         => null,
				'original'     => null,
			),
			$result['moved']
		);
		$this->assertSame( $preview['moved'], $result['moved'], 'The dry run names the same items.' );
		$this->assertSame( array( 'Delete the language German.', 'Move 4 posts and terms to French.', 'French visitors will be able to see the 2 published pages and posts.' ), $preview['summary'], 'The service writes the dry run\'s summary, with its counts.' );
		$this->assertSame( array( 'Deleted the language German.', 'Moved 4 posts and terms to French.', 'French visitors can see the 2 published pages and posts.' ), $result['summary'], 'The real call says what was done, from what it moved.' );

		// The German original left its group (French already had a member) and is now an unlinked French post.
		$this->assertSame( 'fr', $this->stored_edition( ObjectRef::post( $german ) ) );
		$this->assertNull( $this->group_meta( ObjectRef::post( $german ) )['group'] );
		// The oldest remaining member took over as original.
		$this->assertSame( 'original', $this->group_meta( ObjectRef::post( $italian ) )['role'] );
		$this->assertSame( $italian, $this->group_meta( ObjectRef::post( $french ) )['source_id'] );
		$this->assertSame( $group, $this->group_meta( ObjectRef::post( $french ) )['group'] );

		$this->assertSame( 'fr', $this->stored_edition( ObjectRef::post( $lonely_de ) ) );
		$this->assertSame( $other, $this->group_meta( ObjectRef::post( $lonely_de ) )['group'] );
		$this->assertSame( 'fr', $this->stored_edition( ObjectRef::term( $term ) ) );
		$this->assertSame( 'fr', $this->stored_edition( ObjectRef::term( $term_de ) ) );
		$this->assertNull( $this->group_meta( ObjectRef::term( $term_de ) )['group'], 'The German term left its group.' );

		foreach ( array( $german, $french, $italian, $lonely_de, $english ) as $id ) {
			$this->assert_consistent( ObjectRef::post( $id ) );
		}
		$this->assert_consistent( ObjectRef::term( $term ) );
		$this->assert_consistent( ObjectRef::term( $term_de ) );
		$this->assertContains( 'edition_deleted', $this->activity_actions() );
	}

	public function test_a_move_names_the_member_that_stays_without_a_title_the_deleting_person_may_not_read(): void {
		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'fr', 'French' );
		add_role(
			'sitechorus_test_manager',
			'Language manager',
			array(
				'read'                 => true,
				Capabilities::MANAGE   => true,
				'edit_posts'           => true,
				'edit_others_posts'    => true,
				'edit_published_posts' => true,
			)
		);
		$manager = self::factory()->user->create( array( 'role' => 'sitechorus_test_manager' ) );

		$german = self::factory()->post->create( array( 'post_title' => 'Roggenbrot' ) );
		$french = self::factory()->post->create( array( 'post_title' => 'Pain de seigle' ) );
		( new TranslationGroups() )->link(
			Actor::system(),
			'post',
			array(
				array(
					'id'      => $german,
					'edition' => 'de',
				),
				array(
					'id'      => $french,
					'edition' => 'fr',
				),
			)
		);

		// The manager may move the German post but not read content, so no title is named.
		$preview = $this->service()->delete( Actor::user( $manager ), 'de', 'fr', false, true );
		$this->assertSame(
			array(
				array(
					'kind'         => 'post',
					'id'           => $german,
					'type'         => 'post',
					'title'        => null,
					'left_group'   => true,
					'group_member' => array(
						'id'    => $french,
						'title' => null,
					),
					'post_status'  => 'publish',
					'role'         => null,
					'original'     => null,
				),
			),
			$preview['moved']
		);
		$this->assertSame( 'Pain de seigle', $this->service()->delete( Actor::system(), 'de', 'fr', false, true )['moved'][0]['group_member']['title'] );
	}

	public function test_moved_items_say_what_they_became_and_the_summary_says_what_visitors_see(): void {
		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'fr', 'French' );

		// Stays a translation: German has no version of its original yet.
		$beds     = self::factory()->post->create( array( 'post_title' => 'Raised beds' ) );
		$potagers = self::factory()->post->create( array( 'post_title' => 'Potagers surélevés' ) );
		// Leaves its group: German already has a version.
		$soil  = self::factory()->post->create( array( 'post_title' => 'Soil' ) );
		$boden = self::factory()->post->create( array( 'post_title' => 'Boden' ) );
		$sol   = self::factory()->post->create( array( 'post_title' => 'Sol' ) );
		// In no group, and waiting for review.
		$pending = \SiteChorus\Editions\EditionContext::creating_in(
			'fr',
			fn () => self::factory()->post->create(
				array(
					'post_title'  => 'Paillage',
					'post_status' => 'pending',
				)
			)
		);
		$link    = static function ( array $members ): void {
			( new TranslationGroups() )->link( Actor::system(), 'post', $members );
		};
		$link(
			array(
				array( 'id' => $beds ),
				array(
					'id'      => $potagers,
					'edition' => 'fr',
				),
			)
		);
		$link(
			array(
				array( 'id' => $soil ),
				array(
					'id'      => $boden,
					'edition' => 'de',
				),
				array(
					'id'      => $sol,
					'edition' => 'fr',
				),
			)
		);

		$preview = $this->service()->delete( Actor::system(), 'fr', 'de', false, true );
		$moved   = array_column( $preview['moved'], null, 'id' );

		$this->assertSame( 'translation', $moved[ $potagers ]['role'] );
		$this->assertSame(
			array(
				'id'    => $beds,
				'title' => 'Raised beds',
			),
			$moved[ $potagers ]['original'],
			'It is now the German version of its original.'
		);
		$this->assertSame( 'publish', $moved[ $potagers ]['post_status'] );
		$this->assertTrue( $moved[ $sol ]['left_group'] );
		$this->assertNull( $moved[ $sol ]['role'] );
		$this->assertNull( $moved[ $sol ]['original'] );
		$this->assertNull( $moved[ $pending ]['role'] );
		$this->assertNull( $moved[ $pending ]['original'] );
		$this->assertSame( 'pending', $moved[ $pending ]['post_status'] );
		$this->assertSame( 'German visitors will be able to see the 2 published pages and posts. 1 is not published.', end( $preview['summary'] ), 'A pending post is not published, and never called a draft.' );

		// Into a hidden language.
		$this->service()->hide( Actor::system(), 'de' );
		$hidden = $this->service()->delete( Actor::system(), 'fr', 'de', false, true );
		$this->assertSame( 'German is hidden, so visitors will see none of them yet.', end( $hidden['summary'] ) );

		$result = $this->service()->delete( Actor::system(), 'fr', 'de' );
		$this->assertSame( 'German is hidden, so visitors see none of them yet.', end( $result['summary'] ) );
		$this->assertSame( $hidden['moved'], $result['moved'], 'The dry run says what the items become.' );
		$this->assertSame( 'translation', \SiteChorus\Content\GroupMeta::read( ObjectRef::post( $potagers ) )['role'] );
		$this->assertSame( $beds, \SiteChorus\Content\GroupMeta::read( ObjectRef::post( $potagers ) )['source_id'] );
	}

	public function test_a_language_is_not_deleted_with_posts_a_plugin_keeps_out_of_the_trash(): void {
		$this->add_edition( 'de', 'German' );
		$english = self::factory()->post->create();
		$kept    = self::factory()->post->create();
		( new TranslationGroups() )->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $english ),
				array(
					'id'      => $kept,
					'edition' => 'de',
				),
			)
		);
		$asked = 0;
		add_filter(
			'pre_trash_post',
			static function ( mixed $trash, \WP_Post $post ) use ( $kept, &$asked ): mixed {
				++$asked;

				return $post->ID === $kept ? true : $trash;
			},
			10,
			2
		);

		$this->service()->delete( Actor::system(), 'de', null, true, true );
		$this->assertSame( 0, $asked, 'A plugin may do more than answer, so a dry run does not ask it.' );

		$error = $this->refusal( 'sitechorus_trash_refused', fn () => $this->service()->delete( Actor::system(), 'de', null, true ) );
		$this->assertSame( $kept, $error->details['post'] );
		$this->assertSame( 'publish', get_post_status( $kept ) );
		$this->assertSame( 'de', $this->edition_of( ObjectRef::post( $kept ) ), 'The post is still German, and no page of the main language.' );
		$this->assertNotNull( $this->group_meta( ObjectRef::post( $english ) )['group'], 'Both are still linked.' );
		$this->assertNotNull( $this->service()->get( Actor::system(), 'de' ) );

		$this->service()->delete( Actor::system(), 'de', 'en' );
		$this->assertSame( 'publish', get_post_status( $kept ) );
	}

	public function test_a_post_goes_to_the_trash_as_it_is(): void {
		$this->add_edition( 'de', 'German' );
		$content = '<section data-x="1" lc-helper="background"><h1 editable="inline">Brot & Zeit</h1><svg viewBox="0 0 1 1"><path d="M0 0"/></svg></section>';
		$post    = HtmlFiltering::write(
			Actor::system(),
			static fn (): int => self::factory()->post->create(
				array(
					'post_type'    => 'page',
					'post_content' => $content,
					'meta_input'   => array( '_wp_page_template' => 'builder/empty.php' ),
				)
			)
		);
		$this->assertSame( $content, get_post_field( 'post_content', $post ) );
		$this->link( 'post', self::factory()->post->create( array( 'post_type' => 'page' ) ), $post );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		add_filter( 'map_meta_cap', static fn ( array $caps, string $cap ): array => 'unfiltered_html' === $cap ? array( 'do_not_allow' ) : $caps, 10, 2 );

		$this->service()->delete( Actor::user( $admin ), 'de', null, true );

		$this->assertSame( 'trash', get_post_status( $post ) );
		$this->assertSame( $content, get_post_field( 'post_content', $post ) );
		$this->assertSame( 'builder/empty.php', get_post_meta( $post, '_wp_page_template', true ) );
		$this->assertTrue( update_post_meta( $post, '_wp_page_template', 'default' ), 'Only the way to the trash leaves the template alone.' );
	}

	public function test_a_post_that_comes_back_while_others_go_to_the_trash_stays_in_its_language(): void {
		$this->add_edition( 'de', 'German' );
		$posts = self::factory()->post->create_many( 2 );

		foreach ( $posts as $post ) {
			$this->link( 'post', self::factory()->post->create(), $post );
		}

		$first = null;
		add_action(
			'trashed_post',
			static function ( int $post ) use ( &$first ): void {
				if ( null !== $first ) {
					wp_untrash_post( $first );
				}

				$first ??= $post;
			}
		);

		$error = $this->refusal( 'sitechorus_trash_refused', fn () => $this->service()->delete( Actor::system(), 'de', null, true ) );
		$this->assertSame( $first, $error->details['post'] );
		$this->assertSame( 'de', $this->edition_of( ObjectRef::post( (int) $first ) ) );
	}

	public function test_deleting_with_delete_content_trashes_posts_that_come_back_unlinked_in_the_main_edition(): void {
		$this->add_edition( 'de', 'German' );

		$english = self::factory()->post->create();
		$german  = self::factory()->post->create( array( 'post_title' => 'Hafen' ) );
		( new TranslationGroups() )->link(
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

		$term    = self::factory()->category->create();
		$term_de = self::factory()->category->create( array( 'name' => 'Häfen & Küsten' ) );
		( new TranslationGroups() )->link(
			Actor::system(),
			'term',
			array(
				array( 'id' => $term ),
				array(
					'id'      => $term_de,
					'edition' => 'de',
				),
			)
		);

		$preview = $this->service()->delete( Actor::system(), 'de', null, true, true );
		$result  = $this->service()->delete( Actor::system(), 'de', null, true );

		$this->assertSame(
			array(
				array(
					'kind'         => 'post',
					'id'           => $german,
					'type'         => 'post',
					'title'        => 'Hafen',
					'left_group'   => true,
					'group_member' => null,
				),
			),
			$result['trashed']
		);
		// A deleted term keeps the name it had, as plain text.
		$this->assertSame(
			array(
				array(
					'kind'         => 'term',
					'id'           => $term_de,
					'type'         => 'category',
					'title'        => 'Häfen & Küsten',
					'left_group'   => true,
					'group_member' => null,
				),
			),
			$result['deleted_terms']
		);
		$this->assertSame( $preview['trashed'], $result['trashed'] );
		$this->assertSame( $preview['deleted_terms'], $result['deleted_terms'] );
		$this->assertSame( array( 'Delete the language German.', 'Move 1 post to the trash.', 'Delete 1 term.' ), $preview['summary'], 'The service writes the dry run\'s summary, with its counts.' );
		$this->assertSame( array( 'Deleted the language German.', 'Moved 1 post to the trash.', 'Deleted 1 term.' ), $result['summary'], 'The real call says what was done.' );
		$this->assertSame( 'trash', get_post_status( $german ) );
		$this->assertNull( get_term( $term_de ) );
		$this->assertNull( $this->index_row( ObjectRef::term( $term_de ) ) );
		$this->assertNull( $this->group_meta( ObjectRef::post( $english ) )['group'], 'The English post is no longer linked.' );

		wp_untrash_post( $german );

		$this->assertNotSame( 'trash', get_post_status( $german ) );
		$this->assertSame( 'en', $this->stored_edition( ObjectRef::post( $german ) ) );
		$this->assertNull( $this->group_meta( ObjectRef::post( $german ) )['group'] );
		$this->assert_consistent( ObjectRef::post( $german ) );

		$this->assertSame( array(), array_values( array_filter( ( new IndexTable() )->all(), static fn ( array $row ): bool => 'de' === $row['edition'] ) ), 'Nothing points at the deleted language.' );
	}

	/**
	 * Link an object of the main language with its version in German, and
	 * one in French when it is given.
	 *
	 * @param string   $kind   `post` or `term`.
	 * @param int      $en     Original.
	 * @param int      $de     German version.
	 * @param int|null $fr     French version.
	 */
	private function link( string $kind, int $en, int $de, ?int $fr = null ): void {
		$members = array(
			array( 'id' => $en ),
			array(
				'id'      => $de,
				'edition' => 'de',
			),
		);

		if ( null !== $fr ) {
			$members[] = array(
				'id'      => $fr,
				'edition' => 'fr',
			);
		}

		( new TranslationGroups() )->link( Actor::system(), $kind, $members );
	}

	public function test_deleting_a_language_with_its_content_writes_one_entry(): void {
		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'fr', 'French' );

		$this->link( 'post', self::factory()->post->create(), self::factory()->post->create() );
		// The French version stays with the original, so this group goes on.
		$this->link( 'post', self::factory()->post->create(), self::factory()->post->create(), self::factory()->post->create() );
		$this->link( 'term', self::factory()->category->create(), self::factory()->category->create() );
		$this->link( 'term', self::factory()->tag->create(), self::factory()->tag->create() );
		$this->link( 'term', self::factory()->tag->create(), self::factory()->tag->create(), self::factory()->tag->create() );

		$before = $this->activity_actions();
		$this->service()->delete( Actor::system(), 'de', null, true );

		$this->assertSame( array( 'edition_deleted' ), array_slice( $this->activity_actions(), count( $before ) ) );
		$this->assertSame(
			'Deleted the language German, moved its 2 pages and posts to the trash and deleted its 3 categories and tags.',
			( new ActivityLog() )->recent( Actor::system(), 1 )[0]['message']
		);
	}

	public function test_deleting_a_language_that_moves_its_content_writes_one_entry(): void {
		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'fr', 'French' );

		// French has its own version of each, so the German ones leave their translations when they move.
		$this->link( 'post', self::factory()->post->create(), self::factory()->post->create(), self::factory()->post->create() );
		$this->link( 'term', self::factory()->category->create(), self::factory()->category->create(), self::factory()->category->create() );
		$this->link( 'term', self::factory()->tag->create(), self::factory()->tag->create() );

		$before = $this->activity_actions();
		$this->service()->delete( Actor::system(), 'de', 'fr' );

		$this->assertSame( array( 'edition_deleted' ), array_slice( $this->activity_actions(), count( $before ) ) );
		$this->assertSame(
			'Deleted the language German and moved its 1 page or post and its 2 categories and tags to French.',
			( new ActivityLog() )->recent( Actor::system(), 1 )[0]['message']
		);
	}

	public function test_a_deletion_that_breaks_off_leaves_later_entries_in_activity(): void {
		$this->add_edition( 'de', 'German' );

		$this->link( 'term', self::factory()->tag->create(), self::factory()->tag->create() );
		$this->link( 'post', self::factory()->post->create(), self::factory()->post->create() );

		$break = static function (): void {
			throw new \RuntimeException( 'Another plugin failed.' );
		};
		add_action( 'pre_delete_term', $break );
		add_action( 'wp_trash_post', $break );

		try {
			$this->service()->delete( Actor::system(), 'de', null, true );
			$this->fail( 'The deletion went through.' );
		} catch ( \RuntimeException $error ) {
			$this->assertSame( 'Another plugin failed.', $error->getMessage() );
		}

		remove_action( 'pre_delete_term', $break );
		remove_action( 'wp_trash_post', $break );
		$this->assertTrue( ( new EditionRegistry() )->has( 'de' ), 'The language is still there.' );

		// What a person links and unlinks afterwards is recorded as always.
		$english = self::factory()->post->create();
		$german  = self::factory()->post->create();
		$before  = $this->activity_actions();
		$this->link( 'post', $english, $german );
		( new TranslationGroups() )->unlink( Actor::system(), ObjectRef::post( $german ) );

		$this->assertSame( array( 'edition_assigned', 'linked', 'unlinked' ), array_slice( $this->activity_actions(), count( $before ) ) );
	}
}
