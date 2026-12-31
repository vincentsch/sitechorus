<?php
/**
 * The rules of automatic translation of new pages and posts: which saves
 * queue a post, how a run is cut at 500 items, the queue with its own
 * option, lock and delay filter, and the sentence of the setting.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Jobs;

use PHPUnit\Framework\TestCase;
use SiteChorus\Admin\Labels;
use SiteChorus\Content\Member;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionAddress;
use SiteChorus\Editions\EditionsDocument;
use SiteChorus\Jobs\AutoTranslations;
use SiteChorus\Jobs\AutoUpdateProblems;
use SiteChorus\Jobs\AutoUpdateQueue;
use SiteChorus\Jobs\Job;
use SiteChorus\Jobs\JobView;
use SiteChorus\Jobs\NamedLock;
use SiteChorus\Jobs\RunRequest;
use SiteChorus\Jobs\SelectionResolver;
use WP_Post;

final class AutoTranslationRulesTest extends TestCase {

	/**
	 * Post IDs whose member was read.
	 *
	 * @var list<int>
	 */
	private array $members_read = array();

	/**
	 * Post types whose translation setting was read.
	 *
	 * @var list<string>
	 */
	private array $types_read = array();

	protected function setUp(): void {
		sitechorus_fake_reset();
		$GLOBALS['wpdb']    = new \wpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The unit tests' stand-in for the database, which the named locks read.
		$this->members_read = array();
		$this->types_read   = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
	}

	/**
	 * German at the root, English hidden, French; English translates new
	 * pages and posts with UnSpar unless told otherwise.
	 *
	 * @param array<string,string> $on Source IDs by edition with the setting on.
	 * @return EditionsDocument
	 */
	private static function document( array $on = array( 'en' => 'unspar' ) ): EditionsDocument {
		$editions = array();

		foreach ( array( 'de', 'en', 'fr' ) as $order => $id ) {
			$editions[] = new Edition(
				$id,
				$id,
				$id . '_XX',
				ucfirst( $id ),
				ucfirst( $id ),
				'de' === $id ? EditionAddress::root() : EditionAddress::prefix( $id ),
				'ltr',
				'de' === $id ? Edition::STATE_LIVE : Edition::STATE_HIDDEN,
				$order,
				null,
				null,
				null,
				null,
				'hide',
				'publish',
				isset( $on[ $id ] ) ? array(
					'source' => $on[ $id ],
					'by'     => 2,
					'since'  => '2026-11-23T10:00:00Z',
				) : null
			);
		}

		return new EditionsDocument( 'de', $editions );
	}

	/**
	 * A post as WordPress saves it.
	 *
	 * @param string $status Status.
	 * @param string $type   Post type.
	 * @return WP_Post
	 */
	private static function post( string $status, string $type = 'post' ): WP_Post {
		return new WP_Post(
			(object) array(
				'ID'          => 41,
				'post_status' => $status,
				'post_type'   => $type,
			)
		);
	}

	/**
	 * The languages a save queues the post for, with the post in German and
	 * unlinked unless told otherwise.
	 *
	 * @param WP_Post          $post     The post as saved.
	 * @param WP_Post|null     $before   Before the save.
	 * @param EditionsDocument $document Editions.
	 * @param Member|null      $member   The post as a member.
	 * @param list<string>     $types    Translated post types.
	 * @return array<string,string>
	 */
	private function queues( WP_Post $post, ?WP_Post $before, ?EditionsDocument $document = null, ?Member $member = null, array $types = array( 'post', 'page', 'wp_template', 'wp_block', 'wp_navigation' ) ): array {
		return AutoTranslations::languages_for(
			$post,
			$before,
			$document ?? self::document(),
			function ( string $type ) use ( $types ): bool {
				$this->types_read[] = $type;

				return in_array( $type, $types, true );
			},
			function ( int $id ) use ( $member ): ?Member {
				$this->members_read[] = $id;

				return $member ?? new Member( ObjectRef::post( $id ), 'post', 'de' );
			}
		);
	}

	public function test_a_post_that_becomes_published_is_queued_for_each_language_with_the_setting_on(): void {
		$on = self::document(
			array(
				'en' => 'unspar',
				'fr' => 'wordpress-ai',
			)
		);

		$this->assertSame(
			array(
				'en' => 'unspar',
				'fr' => 'wordpress-ai',
			),
			$this->queues( self::post( 'publish' ), null, $on ),
			'A new post published at once.'
		);

		foreach ( array( 'draft', 'pending', 'future', 'private', 'auto-draft' ) as $before ) {
			$this->assertSame( array( 'en' => 'unspar' ), $this->queues( self::post( 'publish' ), self::post( $before ) ), $before . ' to published.' );
		}
	}

	public function test_saves_that_do_not_make_a_post_published_queue_nothing(): void {
		$cases = array(
			'draft to scheduled'     => array( 'future', 'draft' ),
			'published to published' => array( 'publish', 'publish' ),
			'published to private'   => array( 'private', 'publish' ),
			'published to pending'   => array( 'pending', 'publish' ),
			'published to draft'     => array( 'draft', 'publish' ),
			'new draft'              => array( 'draft', null ),
			'new scheduled'          => array( 'future', null ),
			'new private'            => array( 'private', null ),
		);

		foreach ( $cases as $name => [ $status, $before ] ) {
			$this->assertSame( array(), $this->queues( self::post( $status ), null === $before ? null : self::post( $before ) ), $name );
		}

		$this->assertSame( array(), $this->members_read, 'Nothing is read for them.' );
		$this->assertSame( array(), $this->types_read );
	}

	public function test_nothing_is_read_when_no_language_has_the_setting_on(): void {
		$this->assertSame( array(), $this->queues( self::post( 'publish' ), null, self::document( array() ) ) );
		$this->assertSame( array(), $this->members_read );
		$this->assertSame( array(), $this->types_read );

		// The main language never translates new pages and posts, whatever is stored on it.
		$this->assertSame( array(), $this->queues( self::post( 'publish' ), null, self::document( array( 'de' => 'unspar' ) ) ) );
		$this->assertSame( array(), $this->members_read );
	}

	public function test_only_translated_content_types_are_queued(): void {
		$this->assertSame( array(), $this->queues( self::post( 'publish', 'product' ), null ), 'A post type that is not translated.' );

		foreach ( array( 'wp_template', 'wp_block', 'wp_navigation', 'wp_template_part' ) as $site_part ) {
			$this->assertSame( array(), $this->queues( self::post( 'publish', $site_part ), null ), $site_part . ' is a site part.' );
		}

		$this->assertSame( array(), $this->queues( self::post( 'publish', 'revision' ), null ), 'A revision.' );
		$autosave = new WP_Post(
			(object) array(
				'ID'          => 42,
				'post_status' => 'publish',
				'post_type'   => 'revision',
				'post_name'   => '41-autosave-v1',
			)
		);
		$this->assertSame( array(), $this->queues( $autosave, null ), 'An autosave.' );
		$this->assertSame( array(), $this->members_read, 'Their language is never read.' );
		$this->assertSame( array( 'en' => 'unspar' ), $this->queues( self::post( 'publish', 'page' ), null ), 'Pages are.' );
	}

	public function test_only_originals_and_unlinked_posts_of_the_main_language_are_queued(): void {
		$this->assertSame( array(), $this->queues( self::post( 'publish' ), null, null, new Member( ObjectRef::post( 41 ), 'post', 'en' ) ), 'A post in another language.' );
		$this->assertSame( array(), $this->queues( self::post( 'publish' ), null, null, new Member( ObjectRef::post( 41 ), 'post', 'de', '01J0GROUP', 'translation', 7 ) ), 'A translation of another post.' );
		$this->assertSame( array( 'en' => 'unspar' ), $this->queues( self::post( 'publish' ), null, null, new Member( ObjectRef::post( 41 ), 'post', 'de', '01J0GROUP', 'original' ) ), 'An original.' );
		$this->assertSame( array( 'en' => 'unspar' ), $this->queues( self::post( 'publish' ), null ), 'An unlinked post.' );
	}

	public function test_a_run_takes_at_most_500_items_the_oldest_posts_first_with_their_terms(): void {
		$posts = range( 1, 600 );
		$terms = array(
			1 => array( 9001, 9002 ),
			2 => array( 9002, 9003 ),
		);

		[ $objects, $taken, $rest ] = AutoTranslations::within_limit( $posts, $terms );

		$this->assertCount( SelectionResolver::MAX_ITEMS, $objects, 'Posts and terms together.' );
		$this->assertSame( range( 1, 497 ), $taken, 'The oldest posts, with their three new terms.' );
		$this->assertSame( range( 498, 600 ), $rest, 'The rest waits for the next run.' );
		$this->assertSame( array( 'term:9001', 'term:9002', 'term:9003' ), array_map( static fn ( ObjectRef $ref ): string => $ref->key(), array_slice( $objects, -3 ) ), 'A term shared by posts is named once.' );

		// Below the limit everything goes.
		[ $objects, $taken, $rest ] = AutoTranslations::within_limit( array( 5, 6 ), array( 5 => array( 77 ) ) );
		$this->assertSame( array( 'post:5', 'post:6', 'term:77' ), array_map( static fn ( ObjectRef $ref ): string => $ref->key(), $objects ) );
		$this->assertSame( array( 5, 6 ), $taken );
		$this->assertSame( array(), $rest );

		// A post whose terms do not fit waits, and so do the posts after it.
		[ , $taken, $rest ] = AutoTranslations::within_limit( range( 1, 499 ), array( 499 => array( 1, 2, 3 ) ) );
		$this->assertSame( range( 1, 498 ), $taken );
		$this->assertSame( array( 499 ), $rest );

		// The first post always goes, with as many terms as fit.
		[ $objects, $taken, $rest ] = AutoTranslations::within_limit( array( 1 ), array( 1 => range( 1001, 1600 ) ) );
		$this->assertSame( array( 1 ), $taken );
		$this->assertCount( SelectionResolver::MAX_ITEMS, $objects );
		$this->assertSame( array(), $rest );
	}

	public function test_the_queue_of_new_posts_has_its_own_option_lock_and_delay_filter(): void {
		$queue = AutoTranslations::queue_store();

		$this->assertSame( 'sitechorus_auto_translations', $queue->option() );

		$queue->add( 'unspar', 'en', array( 41 => 1_800_000_000 ) );
		$this->assertSame( array( 'unspar' => array( 'en' => array( 41 => 1_800_000_000 ) ) ), get_option( 'sitechorus_auto_translations' ) );
		$this->assertFalse( get_option( AutoUpdateQueue::OPTION ), 'Automatic updates keep their own queue.' );
		$this->assertStringContainsString( ( new NamedLock( 'auto_translate', 5 ) )->name( 'queue' ), implode( "\n", $GLOBALS['wpdb']->queries ), 'Changed under the lock of automatic translations.' );

		// Each queue applies its own delay filter.
		$this->assertSame( AutoUpdateQueue::DELAY, $queue->delay( 'unspar', 'en' ) );
		add_filter( 'sitechorus_auto_translate_new_delay', static fn (): int => 0 );
		$this->assertSame( 0, $queue->delay( 'unspar', 'en' ) );
		$this->assertSame( AutoUpdateQueue::DELAY, ( new AutoUpdateQueue() )->delay( 'unspar', 'en' ), 'Automatic updates are not affected.' );
		add_filter( 'sitechorus_auto_update_delay', static fn (): int => 60 );
		$this->assertSame( 60, ( new AutoUpdateQueue() )->delay( 'unspar', 'en' ) );
		$this->assertSame( 0, $queue->delay( 'unspar', 'en' ) );

		// Automatic updates keep their option and lock.
		$GLOBALS['wpdb']->queries = array();
		( new AutoUpdateQueue() )->add( 'unspar', 'en', array( 7 => 1_800_000_000 ) );
		$this->assertSame( array( 'unspar' => array( 'en' => array( 7 => 1_800_000_000 ) ) ), get_option( AutoUpdateQueue::OPTION ) );
		$this->assertStringContainsString( ( new NamedLock( 'auto_update', 5 ) )->name( 'queue' ), implode( "\n", $GLOBALS['wpdb']->queries ) );
		$this->assertSame( array( 41 => 1_800_000_000 ), $queue->take( 'unspar', 'en' ) );
		$this->assertFalse( get_option( 'sitechorus_auto_translations' ), 'Taking the last pair removes the option.' );
	}

	public function test_an_automatic_run_says_which_kind_it_is(): void {
		$run = static fn ( string $channel, array $estimate ): Job => new Job( '01J0RUN', Job::KIND_TRANSLATE, Job::OPERATION_RUN, '', Job::DONE, 'unspar', array( 'en' ), array(), 'publish', '', $estimate, 'credits', true, 3, 3, null, '', 0, '', 2, $channel, '', '', false, '2026-11-23 10:00:00', null, null, null );

		$this->assertSame( RunRequest::AUTOMATIC_NEW, $run( 'automatic', array( 'automatic' => 'new' ) )->automatic() );
		$this->assertSame( RunRequest::AUTOMATIC_UPDATE, $run( 'automatic', array( 'automatic' => 'update' ) )->automatic() );
		$this->assertSame( RunRequest::AUTOMATIC_UPDATE, $run( 'automatic', array() )->automatic(), 'Automatic runs stored before were automatic updates.' );
		$this->assertNull( $run( 'admin', array( 'automatic' => 'new' ) )->automatic(), 'A person\'s run is never automatic.' );
		$this->assertNull( $run( 'api', array() )->automatic() );

		$request = new RunRequest( \SiteChorus\Jobs\Selection::objects( array( ObjectRef::post( 41 ) ) ), array( 'en' ), 'unspar' );
		$this->assertFalse( $request->is_automatic(), 'A request starts no automatic run unless SiteChorus says so.' );
		$this->assertSame( RunRequest::AUTOMATIC_NEW, ( new RunRequest( $request->selection, array( 'en' ), 'unspar', 'publish', null, Job::OPERATION_RUN, '', array(), null, RunRequest::AUTOMATIC_NEW ) )->for_selection( $request->selection )->automatic, 'Another selection keeps the mode.' );
	}

	public function test_new_pages_and_posts_are_counted_as_new(): void {
		$this->assertSame( '3 new posts', JobView::count_phrase( 3, 0, array( 'post' => 3 ), array(), true ) );
		$this->assertSame( '1 new page', JobView::count_phrase( 1, 0, array( 'page' => 1 ), array(), true ) );
		$this->assertSame( '1 new post and 1 tag', JobView::count_phrase( 1, 1, array( 'post' => 1 ), array( 'post_tag' => 1 ), true ) );
		$this->assertSame(
			'1 new post and 1 new page',
			JobView::count_phrase(
				2,
				0,
				array(
					'post' => 1,
					'page' => 1,
				),
				array(),
				true
			),
			'Two types are both named.'
		);
		$this->assertSame(
			'4 items',
			JobView::count_phrase(
				2,
				2,
				array(
					'post' => 1,
					'page' => 1,
				),
				array(
					'category' => 1,
					'post_tag' => 1,
				),
				true
			),
			'Three types or more are items.'
		);
		$this->assertSame( '1 tag', JobView::count_phrase( 0, 1, array(), array( 'post_tag' => 1 ), true ), 'Terms are counted, never new.' );
		$this->assertSame( '3 posts', JobView::count_phrase( 3, 0, array( 'post' => 3 ) ), 'Other runs keep their words.' );
	}

	public function test_each_feature_clears_only_its_own_problems(): void {
		$problems = new AutoUpdateProblems();
		$problems->blocked( 'unspar', 'en', array( 41 ), AutoUpdateProblems::CAUSE_CAP, '' );
		$problems->stopped( 'unspar', 'Automatic updates with UnSpar stopped.' );
		$problems->translation_blocked( 'unspar', 'en', array( 42 ), AutoUpdateProblems::CAUSE_CREDITS, 'More credits are needed.' );
		$problems->translation_blocked( 'unspar', 'fr', array( 43 ), AutoUpdateProblems::CAUSE_CAP, '' );
		$problems->translation_stopped( 'fr', 'unspar', 'Automatic translation into French stopped.' );

		$keys = static fn (): array => array_keys( $problems->all() );

		// Automatic updates switched for UnSpar: their rows go, the automatic translations of UnSpar stay.
		$problems->clear( AutoUpdateProblems::UPDATES, 'unspar' );
		$this->assertSame( array( 'auto_translate_blocked:unspar:en', 'auto_translate_blocked:unspar:fr', 'auto_translate_stopped:fr' ), $keys() );

		// French's setting changed, or its next automatic translation started: only French's rows go.
		$problems->clear( AutoUpdateProblems::TRANSLATIONS, null, 'fr' );
		$this->assertSame( array( 'auto_translate_blocked:unspar:en' ), $keys() );

		// A newer block of the pair replaces the older one and adds its posts.
		$problems->translation_blocked( 'unspar', 'en', array( 44 ), AutoUpdateProblems::CAUSE_CAP, '', array( 'cap' => 50 ) );
		$this->assertSame( array( 42, 44 ), $problems->all()['auto_translate_blocked:unspar:en']['posts'] );
		$this->assertSame( AutoUpdateProblems::CAUSE_CAP, $problems->all()['auto_translate_blocked:unspar:en']['cause'] );

		// An update of English clears nothing of the automatic translations.
		$problems->blocked( 'unspar', 'en', array( 41 ), AutoUpdateProblems::CAUSE_CAP, '' );
		$problems->clear( AutoUpdateProblems::UPDATES, 'unspar', 'en' );
		$this->assertSame( array( 'auto_translate_blocked:unspar:en' ), $keys() );
	}

	public function test_the_setting_in_one_sentence(): void {
		$this->assertSame( 'New pages and posts in German are translated into English with UnSpar a few minutes after they are published.', Labels::auto_translate_new_text( 'English', 'German', 'UnSpar' ) );
		$this->assertSame( 'New pages and posts in German are not translated into English automatically.', Labels::auto_translate_new_text( 'English', 'German', null ) );
	}

	public function test_the_stored_setting_keeps_only_a_complete_one_and_is_absent_when_off(): void {
		$on = Edition::from_array(
			array(
				'id'                 => 'en',
				'update_rule'        => 'draft',
				'auto_translate_new' => array(
					'source' => 'unspar',
					'by'     => 2,
					'since'  => '2026-11-23T10:00:00Z',
					'extra'  => 'dropped',
				),
			)
		);

		$this->assertSame(
			array(
				'source' => 'unspar',
				'by'     => 2,
				'since'  => '2026-11-23T10:00:00Z',
			),
			$on->auto_translate_new
		);
		$keys = array_keys( $on->to_array() );
		$this->assertSame( 'auto_translate_new', $keys[ (int) array_search( 'update_rule', $keys, true ) + 1 ], 'Stored right after update_rule.' );

		$this->assertNull( Edition::from_array( array( 'id' => 'en' ) )->auto_translate_new, 'Off by default.' );
		$this->assertArrayNotHasKey( 'auto_translate_new', Edition::from_array( array( 'id' => 'en' ) )->to_array(), 'Absent when off.' );
		$this->assertNull(
			Edition::from_array(
				array(
					'id'                 => 'en',
					'auto_translate_new' => array(
						'source' => 'unspar',
						'by'     => 0,
						'since'  => '2026-11-23T10:00:00Z',
					),
				)
			)->auto_translate_new,
			'No person, no setting.'
		);
		$this->assertNull( $on->with( array( 'auto_translate_new' => null ) )->auto_translate_new );
		$this->assertSame( $on->auto_translate_new, $on->with( array( 'name' => 'Englisch' ) )->auto_translate_new, 'Another change keeps it.' );
	}
}
