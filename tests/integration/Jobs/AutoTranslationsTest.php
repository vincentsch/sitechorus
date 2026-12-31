<?php
/**
 * Automatic translation of new pages and posts with WordPress AI: what a
 * published page or post queues, the run a few minutes later, what it
 * leaves alone, and what happens when it cannot run.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use ActionScheduler;
use ActionScheduler_Store;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\SiteStatus;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionService;
use SiteChorus\Editions\EditionsStore;
use SiteChorus\Jobs\AutoTranslations;
use SiteChorus\Jobs\AutoUpdateProblems;
use SiteChorus\Jobs\AutoUpdateQueue;
use SiteChorus\Jobs\AutoUpdates;
use SiteChorus\Jobs\NamedLock;
use SiteChorus\Jobs\Runner;
use SiteChorus\Jobs\Selection;
use SiteChorus\Jobs\SelectionResolver;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Media\MediaTexts;
use SiteChorus\Media\MediaTextsService;
use SiteChorus\Security\Actor;
use SiteChorus\Security\HtmlFiltering;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Sources\SourceChecks;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\Sync;
use SiteChorus\Sync\TermParts;
use SiteChorus\Tests\Support\HttpRecorder;
use SiteChorus\Tests\Support\JobsTestCase;

final class AutoTranslationsTest extends JobsTestCase {

	/**
	 * The administrator logged in, named Lena Hartmann.
	 *
	 * @var int
	 */
	private int $me;

	public function set_up(): void {
		parent::set_up();

		$this->me = get_current_user_id();

		add_filter( 'sitechorus_auto_translate_new_delay', '__return_zero' );
		delete_option( AutoTranslations::OPTION );
		delete_option( AutoUpdateProblems::OPTION );
		as_unschedule_all_actions( AutoTranslations::HOOK );
		wp_update_user(
			array(
				'ID'           => $this->me,
				'display_name' => 'Lena Hartmann',
			)
		);

		// WordPress's default category has a German version, as on a site whose German
		// edition exists already, so a new post brings along only what is new.
		$copy = $this->api(
			'POST',
			'/content/term/' . (int) get_option( 'default_category' ) . '/translations',
			array(),
			array(
				'edition' => 'de',
				'method'  => 'copy',
			)
		);
		$this->assertSame( 201, $copy->get_status(), (string) wp_json_encode( $copy->get_data() ) );
	}

	public function tear_down(): void {
		remove_filter( 'sitechorus_auto_translate_new_delay', '__return_zero' );
		as_unschedule_all_actions( AutoTranslations::HOOK );

		parent::tear_down();
	}

	/**
	 * Turn German's automatic translation on over the API.
	 *
	 * @param string $source Source.
	 */
	private function turn_on( string $source = 'wordpress-ai' ): void {
		$response = $this->api( 'PATCH', '/editions/de', array(), array( 'auto_translate_new' => $source ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
	}

	/**
	 * A post of two paragraphs.
	 *
	 * @param string              $title  Title.
	 * @param string              $status Status.
	 * @param array<string,mixed> $more   More fields.
	 * @return int
	 */
	private function post( string $title, string $status = 'publish', array $more = array() ): int {
		return (int) wp_insert_post(
			$more + array(
				'post_title'   => $title,
				'post_status'  => $status,
				'post_author'  => $this->me,
				'post_content' => "<!-- wp:paragraph -->\n<p>Water the beds in the morning.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Mulch keeps the soil moist.</p>\n<!-- /wp:paragraph -->",
			)
		);
	}

	/**
	 * Queued posts of a source and edition.
	 *
	 * @param string $source  Source.
	 * @param string $edition Edition.
	 * @return list<int>
	 */
	private function queued( string $source = 'wordpress-ai', string $edition = 'de' ): array {
		return array_keys( AutoTranslations::queue_store()->all()[ $source ][ $edition ] ?? array() );
	}

	/**
	 * The pending actions of a source and edition.
	 *
	 * @param string $source  Source.
	 * @param string $edition Edition.
	 * @return list<int>
	 */
	private function pending( string $source = 'wordpress-ai', string $edition = 'de' ): array {
		return array_values(
			array_map(
				'intval',
				as_get_scheduled_actions(
					array(
						'hook'     => AutoTranslations::HOOK,
						'args'     => array( $source, $edition ),
						'status'   => ActionScheduler_Store::STATUS_PENDING,
						'per_page' => 20,
					),
					'ids'
				)
			)
		);
	}

	/**
	 * Run the pair's one waiting action as Action Scheduler does, then work
	 * through the run it started without a logged-in user.
	 *
	 * @param string $source  Source.
	 * @param string $edition Edition.
	 * @return array<string,mixed>|null The run, null when none started.
	 */
	private function run_due_action( string $source = 'wordpress-ai', string $edition = 'de' ): ?array {
		$pending = $this->pending( $source, $edition );
		$this->assertCount( 1, $pending, 'One action per source and language.' );

		$before = $this->automatic_runs();
		ActionScheduler::runner()->process_action( $pending[0], 'tests' );
		$started = array_values( array_diff( $this->automatic_runs(), $before ) );

		if ( array() === $started ) {
			return null;
		}

		$this->assertCount( 1, $started, 'One run per source and language.' );
		as_unschedule_all_actions( Runner::HOOK, array( $started[0] ), 'sitechorus' );

		return $this->work_unattended( $started[0] );
	}

	/**
	 * Run the automatic translation of a pair directly, then work through the run.
	 *
	 * @param string $source  Source.
	 * @param string $edition Edition.
	 * @return array<string,mixed>|null The run, null when none started.
	 */
	private function run_now( string $source = 'wordpress-ai', string $edition = 'de' ): ?array {
		$job = ( new AutoTranslations() )->run( $source, $edition );

		if ( null === $job ) {
			return null;
		}

		as_unschedule_all_actions( Runner::HOOK, array( $job ), 'sitechorus' );

		return $this->work_unattended( $job );
	}

	/**
	 * The IDs of the automatic runs so far.
	 *
	 * @return list<string>
	 */
	private function automatic_runs(): array {
		global $wpdb;

		return array_map( 'strval', $wpdb->get_col( $wpdb->prepare( 'SELECT job_id FROM %i WHERE channel = %s ORDER BY job_id', $wpdb->prefix . 'sitechorus_jobs', 'automatic' ) ) );
	}

	/**
	 * The "Needs attention" rows of automatic translations for the admin.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function attention(): array {
		return array_values( array_filter( ( new SiteStatus() )->attention( Actor::user( $this->me ) ), static fn ( array $row ): bool => str_starts_with( (string) $row['kind'], 'auto_translate' ) ) );
	}

	/**
	 * The activity messages of an action, newest first.
	 *
	 * @param string $action Action.
	 * @return list<string>
	 */
	private function activity( string $action ): array {
		global $wpdb;

		return array_map( 'strval', $wpdb->get_col( $wpdb->prepare( 'SELECT message FROM %i WHERE action = %s ORDER BY id DESC', $wpdb->prefix . 'sitechorus_activity', $action ) ) );
	}

	/**
	 * The German version of a post, null when it has none.
	 *
	 * @param int $post Original.
	 * @return int|null
	 */
	private function german( int $post ): ?int {
		return ( new Sync() )->member_for( $post, 'de' )?->ref->id;
	}

	public function test_a_published_post_is_translated_by_itself_a_few_minutes_later(): void {
		( new EditionService() )->hide( Actor::system(), 'de' );
		$this->turn_on();
		$this->ai->calls = array();
		HttpRecorder::reset();

		$post = $this->post(
			'Watering tomatoes',
			'publish',
			array(
				'post_date'     => '2026-11-20 09:30:00',
				'post_date_gmt' => '2026-11-20 08:30:00',
			)
		);

		$this->assertSame( array( $post ), $this->queued() );
		$this->assertCount( 1, $this->pending() );
		$this->assertSame( array(), $this->ai->calls, 'Publishing sends nothing.' );
		$this->assertSame( array(), HttpRecorder::urls(), 'Publishing makes no outside request.' );

		$run = $this->run_due_action();

		$this->assertNotNull( $run );
		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );
		$this->assertSame( 'automatic', $run['by']['channel'] );
		$this->assertSame( 'new', $run['by']['automatic'] );
		$this->assertSame( $this->me, $run['by']['user'] );
		$this->assertSame( 'Automatic translation of "Watering tomatoes" into German with WordPress AI', $run['title'] );
		$this->assertSame( 'publish', $run['creation_status'] );
		$this->assertSame( 'create', $run['items'][0]['action'] );
		$this->assertArrayNotHasKey( 'automatic', $run['estimate'], 'The estimate keeps its shape.' );

		$target = $this->german( $post );
		$this->assertIsInt( $target );
		$this->assertSame( 'publish', get_post_status( $target ), 'Published like its original, also in a hidden language.' );
		$this->assertSame( '2026-11-20 09:30:00', get_post_field( 'post_date', $target ) );
		$this->assertSame( (string) $this->me, (string) get_post_field( 'post_author', $target ) );
		$this->assertSame( 'machine:wordpress-ai', get_post_meta( $target, GroupMeta::ORIGIN, true ) );
		$this->assertSame( array(), $this->queued(), 'The queue is empty again.' );

		$lines = $this->activity( 'run_finished' );
		$this->assertCount( 1, $lines, 'One finished line for the run.' );
		$this->assertMatchesRegularExpression( '/^WordPress AI translated the new post "Watering tomatoes" into German\. [\d,]+ words\.$/', $lines[0] );
		$this->assertSame( array( 'Automatic translation of "Watering tomatoes" into German with WordPress AI.' ), $this->activity( 'run_started' ), 'An automatic run is stored by its title.' );

		// The translation the run made queues nothing, and a later save of the original is not new.
		$this->assertSame( array(), $this->queued() );
		$this->edit( $post, array( 'in the morning' => 'early in the morning' ) );
		$this->assertSame( array(), $this->queued() );
		$this->assertCount( 0, $this->pending() );
	}

	public function test_a_post_with_an_embed_the_person_may_not_publish_stays_a_draft(): void {
		$this->turn_on();
		$embed = '<iframe src="https://maps.example/garden"></iframe>';
		$post  = HtmlFiltering::write( Actor::system(), fn (): int => $this->post( 'Garden map', 'publish', array( 'post_content' => "Find your way.\n\n$embed\n\nMind the beds." ) ) );
		$this->assertStringContainsString( $embed, (string) get_post_field( 'post_content', $post ) );

		// Whoever published the post, the run works for the person who turned it on.
		$lena = $this->me;
		add_filter( 'map_meta_cap', static fn ( array $caps, string $cap, int $user ): array => 'unfiltered_html' === $cap && $user === $lena ? array( 'do_not_allow' ) : $caps, 10, 3 );

		$run  = $this->run_due_action();
		$item = array_values( array_filter( $run['items'] ?? array(), static fn ( array $item ): bool => ( $item['object']['id'] ?? null ) === $post ) )[0] ?? array();
		$this->assertSame( 'failed', $item['status'] ?? null, (string) wp_json_encode( $run ) );
		$this->assertSame( 'WordPress removed <iframe> when it saved the German page, because Lena Hartmann may not publish that HTML, so it stays a draft. Someone who may publish any HTML can retry it.', $item['error']['message'] );

		$target = (int) $this->german( $post );
		$this->assertSame( 'draft', get_post_status( $target ) );
		$this->assertTrue( ( new Sync() )->state( Actor::system(), $target )->needs_update );
	}

	public function test_a_new_post_takes_its_image_along_and_the_line_names_the_post(): void {
		$this->turn_on();
		$image = self::factory()->attachment->create_object(
			'raised-bed.jpg',
			0,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_type'      => 'attachment',
				'post_title'     => 'Raised bed',
			)
		);
		update_post_meta( $image, '_wp_attachment_image_alt', 'A raised bed with young lettuce' );

		$post = $this->post( 'Watering tomatoes', 'publish', array( 'meta_input' => array( '_thumbnail_id' => $image ) ) );
		$run  = $this->run_due_action();

		$this->assertNotNull( $run );
		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );
		$this->assertSame( array( 'post:' . $post, 'media:' . $image ), array_map( static fn ( array $item ): string => $item['object']['kind'] . ':' . $item['object']['id'], $run['items'] ) );
		$this->assertSame( 'Automatic translation of "Watering tomatoes" into German with WordPress AI', $run['title'], 'A single post names the run also with its image.' );

		wp_cache_delete( $image, 'post_meta' );
		$this->assertSame( 'DE A raised bed with young lettuce', MediaTextsService::stored( $image )->text( 'de', MediaTexts::ALT ) );

		$lines = $this->activity( 'run_finished' );
		$this->assertMatchesRegularExpression( '/^WordPress AI translated the new post "Watering tomatoes" into German\. [\d,]+ words\.$/', $lines[0], 'The line counts what was published, as the run\'s title does; the image came along.' );
	}

	public function test_images_do_not_count_toward_the_most_items_of_a_run(): void {
		$this->add_edition( 'fr', 'French' );
		$image = self::factory()->attachment->create_object(
			'raised-bed.jpg',
			0,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_type'      => 'attachment',
				'post_title'     => 'Raised bed',
			)
		);
		$posts = array();

		// As many posts and languages as one run takes, all showing one image.
		for ( $i = 1; $i <= SelectionResolver::MAX_ITEMS / 2; $i++ ) {
			$posts[] = self::factory()->post->create(
				array(
					'post_status' => 'publish',
					'meta_input'  => array( '_thumbnail_id' => $image ),
				)
			);
		}

		$pairs = ( new SelectionResolver() )->resolve( Actor::user( $this->me ), Selection::ids( $posts ), array( 'de', 'fr' ), true )['pairs'];

		$this->assertCount( SelectionResolver::MAX_ITEMS + 2, $pairs, 'The image comes along in both languages beyond the posts the run takes.' );
		$this->assertSame( array( 'media', 'media' ), array_column( array_slice( $pairs, -2 ), 'kind' ) );

		// Images selected on their own count.
		try {
			( new SelectionResolver() )->resolve( Actor::user( $this->me ), Selection::media( range( 1, SelectionResolver::MAX_ITEMS + 1 ) ), array( 'de' ) );
			$this->fail( 'A run of more images than a run takes was accepted.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_selection_too_large', $error->error_code );
		}
	}

	public function test_several_posts_published_in_one_window_make_one_run(): void {
		$this->turn_on();
		$first  = $this->post( 'Sowing beans' );
		$second = $this->post( 'Pruning roses' );
		$page   = $this->post( 'Contact', 'publish', array( 'post_type' => 'page' ) );

		$this->assertSame( array( $first, $second, $page ), $this->queued() );
		$this->assertCount( 1, $this->pending() );

		$run = $this->run_due_action();

		$this->assertSame( 'done', $run['status'] ?? null, (string) wp_json_encode( $run ) );
		$this->assertCount( 3, $run['items'] );
		$this->assertSame( 'Automatic translation of 2 new posts and 1 new page into German with WordPress AI', $run['title'] );
		$this->assertMatchesRegularExpression( '/^WordPress AI translated 2 new posts and 1 new page into German\. [\d,]+ words\.$/', $this->activity( 'run_finished' )[0] );

		foreach ( array( $first, $second, $page ) as $post ) {
			$this->assertIsInt( $this->german( $post ) );
		}
	}

	public function test_a_scheduled_post_is_translated_after_it_goes_live_not_when_it_is_scheduled(): void {
		$this->turn_on();
		$later = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );
		$post  = $this->post(
			'Autumn planting',
			'future',
			array(
				'post_date'     => $later,
				'post_date_gmt' => $later,
			)
		);

		$this->assertSame( 'future', get_post_status( $post ) );
		$this->assertSame( array(), $this->queued(), 'Scheduling a post queues nothing.' );
		$this->assertCount( 0, $this->pending() );

		// Its time comes, and WP-Cron publishes it.
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS );
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_date'     => $now,
				'post_date_gmt' => $now,
			),
			array( 'ID' => $post )
		);
		clean_post_cache( $post );
		check_and_publish_future_post( $post );
		$this->assertSame( 'publish', get_post_status( $post ) );

		$this->assertSame( array( $post ), $this->queued(), 'Going live does.' );
		$run = $this->run_due_action();
		$this->assertSame( 'done', $run['status'] ?? null );
		$this->assertSame( 'publish', get_post_status( (int) $this->german( $post ) ) );
	}

	public function test_saves_that_do_not_publish_queue_nothing(): void {
		$this->turn_on();

		$draft   = $this->post( 'A draft', 'draft' );
		$pending = $this->post( 'Waiting for review', 'pending' );
		$private = $this->post( 'Members only', 'private' );
		$this->assertSame( array(), $this->queued(), 'Drafts, pending and private posts are not new pages and posts.' );

		// A published post goes back to pending, then to private: neither counts.
		$published = $this->post( 'Old news' );
		delete_option( AutoTranslations::OPTION );
		wp_update_post(
			array(
				'ID'          => $published,
				'post_status' => 'pending',
			)
		);
		wp_update_post(
			array(
				'ID'          => $published,
				'post_status' => 'private',
			)
		);
		$this->assertSame( array(), $this->queued() );

		// Draft and pending to published count.
		wp_update_post(
			array(
				'ID'          => $draft,
				'post_status' => 'publish',
			)
		);
		wp_update_post(
			array(
				'ID'          => $pending,
				'post_status' => 'publish',
			)
		);
		$this->assertSame( array( $draft, $pending ), $this->queued() );
		$this->assertNotContains( $private, $this->queued() );
	}

	public function test_site_parts_posts_in_another_language_and_translations_are_never_queued(): void {
		$this->turn_on();

		// A synced pattern is a site part.
		self::factory()->post->create(
			array(
				'post_type'   => 'wp_block',
				'post_status' => 'publish',
				'post_title'  => 'Footer note',
			)
		);
		$this->assertSame( array(), $this->queued() );

		// A post written in German.
		$german = $this->post( 'Gießen', 'draft' );
		( new \SiteChorus\Content\EditionAssignments() )->set( ( new \SiteChorus\Content\ContentObjects() )->get( ObjectRef::post( $german ) ), ( new EditionRegistry() )->get( 'de' ) );
		wp_update_post(
			array(
				'ID'          => $german,
				'post_status' => 'publish',
			)
		);
		$this->assertSame( array(), $this->queued() );

		// A translation published by a run.
		$post = $this->post( 'Composting' );
		$this->assertSame( array( $post ), $this->queued() );
		$this->assertSame( 'done', $this->run_now()['status'] ?? null );
		$this->assertSame( array(), $this->queued(), 'The German translation it made queued nothing.' );
	}

	public function test_posts_settled_otherwise_before_the_run_leave_the_queue_quietly(): void {
		$this->turn_on();

		$by_item     = $this->post( 'Left by item' );
		$by_hand     = $this->post( 'Translated by hand' );
		$elsewhere   = $this->post( 'Moved to German' );
		$unpublished = $this->post( 'Taken back' );
		$kept        = $this->post( 'Still new' );

		// Within the window: marked to stay untranslated, translated by hand, moved, unpublished.
		( new LeftUntranslated() )->set( Actor::user( $this->me ), ObjectRef::post( $by_item ), 'de', true );
		$copy = $this->api(
			'POST',
			'/content/post/' . $by_hand . '/translations',
			array(),
			array(
				'edition' => 'de',
				'method'  => 'copy',
			)
		);
		$this->assertSame( 201, $copy->get_status(), (string) wp_json_encode( $copy->get_data() ) );
		( new \SiteChorus\Content\EditionAssignments() )->set( ( new \SiteChorus\Content\ContentObjects() )->get( ObjectRef::post( $elsewhere ) ), ( new EditionRegistry() )->get( 'de' ) );
		wp_update_post(
			array(
				'ID'          => $unpublished,
				'post_status' => 'draft',
			)
		);
		$hand_copy = $this->german( $by_hand );

		$run = $this->run_now();

		$this->assertNotNull( $run );
		$this->assertSame( array( $kept ), array_column( $run['items'], 'post' ), 'Only the post that is still new goes into the run.' );
		$this->assertSame( 'Automatic translation of "Still new" into German with WordPress AI', $run['title'] );
		$this->assertNull( $this->german( $by_item ) );
		$this->assertSame( $hand_copy, $this->german( $by_hand ), 'The hand copy is not changed or doubled.' );
		$this->assertSame( 'draft', get_post_status( (int) $hand_copy ) );
		$this->assertNull( $this->german( $unpublished ) );
		$this->assertSame( array(), $this->attention(), 'Nothing is said about them.' );
		$this->assertSame( array(), $this->queued() );
	}

	public function test_a_post_type_left_untranslated_on_purpose_is_left_out(): void {
		$this->turn_on();
		$store = new SettingsStore();
		$data  = $store->get()->to_array();

		$data['untranslated_post_types'] = array( 'page' );
		$store->save( \SiteChorus\Settings\Settings::from_array( $data ) );

		$page = $this->post( 'Imprint', 'publish', array( 'post_type' => 'page' ) );
		$this->assertNull( $this->run_now(), 'Nothing starts.' );
		$this->assertNull( $this->german( $page ) );
	}

	public function test_a_market_language_leaves_its_market_pages_to_the_language_it_shows_them_from(): void {
		$this->add_edition(
			'de-at',
			'German (Austria)',
			true,
			array(
				'language'         => 'de-AT',
				'locale'           => 'de_AT',
				'address'          => array(
					'mode'   => 'prefix',
					'prefix' => 'at',
				),
				'fallback_edition' => 'de',
				'market'           => array(
					'country'  => 'AT',
					'currency' => 'EUR',
					'units'    => 'metric',
					'data'     => array(),
				),
				'content_policy'   => 'market_pages',
			)
		);
		( new SettingsService() )->update( Actor::system(), array( 'market_page_post_types' => array( 'page' ) ) );
		MarketPages::forget();
		$this->turn_on();
		$austria = $this->api( 'PATCH', '/editions/de-at', array(), array( 'auto_translate_new' => 'wordpress-ai' ) );
		$this->assertSame( 200, $austria->get_status(), (string) wp_json_encode( $austria->get_data() ) );

		$page = $this->post( 'Planting calendar', 'publish', array( 'post_type' => 'page' ) );
		$post = $this->post( 'Watering tomatoes' );
		$this->assertSame( array( $page, $post ), $this->queued( 'wordpress-ai', 'de-at' ) );

		// German (Austria)'s action comes first: German is about to translate the page, which waits a minute.
		$this->assertNull( $this->run_now( 'wordpress-ai', 'de-at' ), 'Nothing starts.' );
		$this->assertSame( array( $page ), $this->queued( 'wordpress-ai', 'de-at' ), 'The post, of a kind not shown as market pages, is left untranslated there and leaves the queue.' );
		$this->assertCount( 1, $this->pending( 'wordpress-ai', 'de-at' ), 'Its action comes again.' );

		// While German waits for its next try of the page, German (Austria) waits a minute longer than that.
		$queued = AutoTranslations::queue_store()->attempt( 'wordpress-ai', 'de', false, time() );
		$this->assertNull( $this->run_now( 'wordpress-ai', 'de-at' ) );
		$this->assertSame( array( $page ), $this->queued( 'wordpress-ai', 'de-at' ) );
		$pending = $this->pending( 'wordpress-ai', 'de-at' );
		$this->assertCount( 1, $pending );
		$at = ActionScheduler::store()->fetch_action( (string) $pending[0] )->get_schedule()->get_date()?->getTimestamp() ?? 0;
		$this->assertGreaterThanOrEqual( time() + 5 * MINUTE_IN_SECONDS + 45, $at );
		AutoTranslations::queue_store()->put_back( 'wordpress-ai', 'de', $queued, time() );

		// While German's run works on it, the page still waits.
		$job = ( new AutoTranslations() )->run( 'wordpress-ai', 'de' );
		$this->assertIsString( $job );
		as_unschedule_all_actions( Runner::HOOK, array( $job ), 'sitechorus' );
		$this->assertNull( $this->run_now( 'wordpress-ai', 'de-at' ) );
		$this->assertSame( array( $page ), $this->queued( 'wordpress-ai', 'de-at' ) );

		$run = $this->work_unattended( $job );
		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );
		$this->assertIsInt( $this->german( $page ) );

		// Then German (Austria) shows the German page as a market page and needs no version of its own.
		MarketPages::forget();
		$this->assertNull( $this->run_now( 'wordpress-ai', 'de-at' ) );
		$this->assertSame( array(), $this->queued( 'wordpress-ai', 'de-at' ) );
		$this->assertNull( ( new Sync() )->member_for( $page, 'de-at' ) );
		$this->assertNull( ( new Sync() )->member_for( $post, 'de-at' ) );
		$this->assertSame( 'market_page', ( new MarketPages() )->standing( get_post( $page ), ( new EditionRegistry() )->get( 'de-at' ), ( new EditionRegistry() )->document() ) );
		$this->assertSame( array(), $this->attention(), 'Nothing is said about them.' );
	}

	public function test_a_post_another_run_translates_already_is_left_to_it(): void {
		$this->turn_on( 'unspar' );
		$post = $this->post( 'Herb spiral' );
		$this->assertSame( array( $post ), $this->queued( 'unspar' ) );

		// A person clicked Translate right after publishing, with WordPress AI.
		$other = $this->start_ai( array( $post ) );

		$this->assertNull( ( new AutoTranslations() )->run( 'unspar', 'de' ), 'Nobody pays twice.' );
		$this->assertSame( array( $post ), $this->queued( 'unspar' ), 'It waits until that run ended.' );
		$this->assertCount( 1, $this->pending( 'unspar' ) );
		$this->assertSame( array(), $this->attention(), 'Nothing is wrong.' );

		$this->assertSame( 'done', $this->work( $other )['status'] );
		$this->assertIsInt( $this->german( $post ) );
		$this->assertNull( ( new AutoTranslations() )->run( 'unspar', 'de' ) );
		$this->assertSame( array(), $this->queued( 'unspar' ) );
	}

	public function test_a_new_tag_that_an_earlier_run_is_making_is_left_to_that_run(): void {
		$this->turn_on();
		$tag   = self::factory()->tag->create( array( 'name' => 'Seedlings' ) );
		$first = $this->post( 'Sowing tomatoes', 'publish', array( 'tags_input' => array( $tag ) ) );

		// The first run makes the new tag, and nothing has worked through it yet.
		$one = ( new AutoTranslations() )->run( 'wordpress-ai', 'de' );
		$this->assertIsString( $one );
		as_unschedule_all_actions( Runner::HOOK, array( $one ), 'sitechorus' );

		// A second post with the same tag is published before the first run is done.
		$second = $this->post( 'Pricking out', 'publish', array( 'tags_input' => array( $tag ) ) );
		$two    = ( new AutoTranslations() )->run( 'wordpress-ai', 'de' );
		$this->assertIsString( $two );
		as_unschedule_all_actions( Runner::HOOK, array( $two ), 'sitechorus' );

		$objects = static fn ( array $run ): array => array_map( static fn ( array $item ): string => $item['object']['kind'] . ':' . $item['object']['id'], $run['items'] );
		$this->assertSame( array( 'term:' . $tag, 'post:' . $first ), $objects( $this->job( $one ) ) );
		$this->assertSame( array( 'post:' . $second ), $objects( $this->job( $two ) ), 'The tag is left to the run that makes it, so it is never sent twice.' );

		// The later run is worked through first: its post waits for the tag until the earlier run makes it.
		foreach ( array( $two, $one ) as $job ) {
			$run = $this->work_unattended( $job );
			$this->assertSame( 'done', $run['status'] );
			$this->assertSame( array(), array_values( array_filter( $run['items'], static fn ( array $item ): bool => 'failed' === $item['status'] ) ), 'Nothing fails.' );
		}

		$german_tag = ( new TermParts() )->member_for( $tag, 'de' )?->ref->id;
		$this->assertIsInt( $german_tag );
		$this->assertSame( array( $german_tag ), wp_get_post_tags( (int) $this->german( $first ), array( 'fields' => 'ids' ) ) );
		$this->assertSame( array( $german_tag ), wp_get_post_tags( (int) $this->german( $second ), array( 'fields' => 'ids' ) ), 'The post that waited carries the German tag too.' );
	}

	public function test_new_categories_and_tags_come_along_and_terms_left_out_are_not_made(): void {
		$this->turn_on();
		$category = self::factory()->category->create( array( 'name' => 'Vegetables' ) );
		$tag      = self::factory()->tag->create( array( 'name' => 'Watering' ) );
		$left     = self::factory()->tag->create( array( 'name' => 'Local only' ) );
		( new LeftUntranslated() )->set( Actor::user( $this->me ), ObjectRef::term( $left ), 'de', true );

		$post = (int) wp_insert_post(
			array(
				'post_title'    => 'Carrots',
				'post_status'   => 'publish',
				'post_content'  => "<!-- wp:paragraph -->\n<p>Sow carrots thinly.</p>\n<!-- /wp:paragraph -->",
				'post_category' => array( $category ),
				'tags_input'    => array( $tag, $left ),
			)
		);

		$run = $this->run_now();

		$this->assertSame( 'done', $run['status'] ?? null, (string) wp_json_encode( $run ) );
		$this->assertSame( 'Automatic translation of 3 items into German with WordPress AI', $run['title'], 'A post, a category and a tag are three types.' );
		$kinds = array_map( static fn ( array $item ): string => $item['object']['kind'] . ':' . $item['object']['id'], $run['items'] );
		$this->assertSame( array( 'term:' . $category, 'term:' . $tag, 'post:' . $post ), $kinds, 'Terms are made before the post.' );

		$parts           = new TermParts();
		$german_category = $parts->member_for( $category, 'de' )?->ref->id;
		$german_tag      = $parts->member_for( $tag, 'de' )?->ref->id;
		$this->assertIsInt( $german_category );
		$this->assertIsInt( $german_tag );
		$this->assertNull( $parts->member_for( $left, 'de' ), 'A term left untranslated on purpose is not made.' );

		$target = (int) $this->german( $post );
		$this->assertSame( array( $german_category ), wp_get_post_categories( $target ), 'The German post carries the German category, not the default one.' );
		$this->assertContains( $german_tag, wp_get_post_tags( $target, array( 'fields' => 'ids' ) ) );
		$this->assertMatchesRegularExpression( '/^WordPress AI translated 3 items into German\. [\d,]+ words\./', $this->activity( 'run_finished' )[0] );
	}

	public function test_a_person_who_may_no_longer_start_runs_turns_it_off_with_one_activity_entry(): void {
		$lena = self::factory()->user->create(
			array(
				'role'         => 'administrator',
				'display_name' => 'Lena Hartmann',
			)
		);
		$this->login_with_application_password( $lena );
		$this->turn_on();
		$this->login_with_application_password( $this->me );
		$post = $this->post( 'Mulching' );
		get_userdata( $lena )->add_cap( 'sitechorus_translate', false );
		$updates = count( $this->activity( 'edition_updated' ) );

		$this->assertNull( ( new AutoTranslations() )->run( 'wordpress-ai', 'de' ) );

		$this->assertNull( ( new EditionRegistry() )->get( 'de' )->auto_translate_new, 'The setting turned itself off.' );
		$this->assertSame( array( 'Automatic translation into German stopped because Lena Hartmann can no longer start translation runs.' ), $this->activity( 'auto_translate_stopped' ) );
		$this->assertCount( $updates, $this->activity( 'edition_updated' ), 'No entry that looks like a person\'s change.' );

		$rows = $this->attention();
		$this->assertCount( 2, $rows );
		$this->assertSame( 'auto_translate_stopped', $rows[0]['kind'] );
		$this->assertSame( 'Automatic translation into German stopped because Lena Hartmann can no longer start translation runs. Turn it on again on the language\'s page.', $rows[0]['sentence'] );
		$this->assertSame( 'de', $rows[0]['edition'] );
		$this->assertSame( 'Edit German', $rows[0]['action']['label'] );
		$this->assertSame( 'PATCH /editions/de', $rows[0]['action']['api'] );
		$this->assertStringContainsString( 'view=edit', $rows[0]['action']['url'] );
		$this->assertNull( $rows[0]['secondary'] );
		$this->assertSame( array(), $this->queued() );

		// The post that waited is not forgotten.
		$this->assertSame( 'auto_translate_blocked', $rows[1]['kind'] );
		$this->assertSame( '1 new post was not translated into German automatically.', $rows[1]['sentence'] );
		$this->assertSame( 'Translate it', $rows[1]['action']['label'] );
		$this->assertStringContainsString( 'objects=post%3A' . $post, $rows[1]['action']['url'] );

		// Turning it on again clears the row of the stop.
		$this->turn_on();
		$this->assertSame( array( $rows[1] ), $this->attention() );
	}

	public function test_a_source_that_is_not_ready_starts_nothing_and_says_so(): void {
		$this->turn_on();
		$post = $this->post( 'Hedges' );

		$this->ai->enabled = false;
		delete_option( SourceChecks::OPTION );

		$this->assertNull( ( new AutoTranslations() )->run( 'wordpress-ai', 'de' ) );
		$this->assertSame( array(), $this->queued(), 'The posts leave the queue.' );
		$this->assertNull( $this->german( $post ), 'It stays missing.' );

		$rows = $this->attention();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'auto_translate_blocked', $rows[0]['kind'] );
		$this->assertStringStartsWith( '1 new post was not translated into German automatically. WordPress AI is not ready.', $rows[0]['sentence'] );
		$this->assertSame( 'Open Translation sources', $rows[0]['action']['label'] );
		$this->assertSame( 'POST /sources/wordpress-ai/test', $rows[0]['action']['api'] );
		$this->assertSame( 'Translate it', $rows[0]['secondary']['label'], 'One post is "it".' );
		$this->assertSame( 'POST /jobs/estimate', $rows[0]['secondary']['api'] );
		$this->assertStringContainsString( 'objects=post%3A' . $post, $rows[0]['secondary']['url'] );

		// Nothing retries by itself; the next new post is translated, and the row goes on naming the blocked one.
		$this->ai->enabled = true;
		$this->post( 'Hedges in winter' );
		$this->assertSame( 'done', $this->run_now()['status'] ?? null );
		$this->assertNull( $this->german( $post ), 'The blocked post was not tried again.' );

		$rows = $this->attention();
		$this->assertCount( 1, $rows );
		$this->assertSame( '1 new post was not translated into German automatically.', $rows[0]['sentence'], 'WordPress AI is ready again.' );
		$this->assertSame( 'Translate it', $rows[0]['action']['label'] );
		$this->assertStringContainsString( 'objects=post%3A' . $post, $rows[0]['action']['url'] );
		$this->assertNull( $rows[0]['secondary'] );

		// Once it is translated, nothing is said about it.
		$this->assertSame( 'done', $this->work( $this->start_ai( array( $post ) ) )['status'] );
		$this->assertSame( array(), $this->attention() );
	}

	public function test_a_run_that_would_go_over_the_cap_starts_nothing(): void {
		$this->turn_on();
		$this->api( 'PATCH', '/sources/wordpress-ai', array(), array( 'monthly_cap' => 5 ) );
		$this->post( 'Raised beds' );
		$this->post( 'Raised beds, part two' );

		$this->assertNull( ( new AutoTranslations() )->run( 'wordpress-ai', 'de' ) );

		$rows = $this->attention();
		$this->assertCount( 1, $rows );
		$this->assertSame( '2 new posts were not translated into German automatically. The run would have gone over the monthly cap of 5 words for WordPress AI.', $rows[0]['sentence'] );
		$this->assertSame( 'Change the cap', $rows[0]['action']['label'] );
		$this->assertSame( 'PATCH /sources/wordpress-ai', $rows[0]['action']['api'] );
		$this->assertSame( 'Translate them', $rows[0]['secondary']['label'], 'Two posts are "them".' );
	}

	public function test_the_two_features_keep_their_rows_apart_and_in_order(): void {
		$missing  = $this->post( 'Blocked new post' );
		$outdated = $this->post( 'Blocked update' );
		$this->assertSame( 'done', $this->work( $this->start_ai( array( $outdated ) ) )['status'] );
		$this->edit( $outdated, array( 'in the morning' => 'at dawn' ) );

		$me       = Actor::user( $this->me );
		$problems = new AutoUpdateProblems();
		$problems->translation_blocked( 'wordpress-ai', 'de', array( $missing ), AutoUpdateProblems::CAUSE_OTHER, 'Something else.' );
		$problems->translation_stopped( 'de', 'wordpress-ai', 'Automatic translation into German stopped because the person who turned it on no longer exists.' );
		$problems->blocked( 'wordpress-ai', 'de', array( $outdated ), AutoUpdateProblems::CAUSE_OTHER, 'Something.' );
		$problems->stopped( 'wordpress-ai', 'Automatic updates with WordPress AI stopped because the person who turned them on no longer exists.' );

		$this->assertSame( array( 'auto_update_stopped', 'auto_update_blocked', 'auto_translate_stopped', 'auto_translate_blocked' ), array_column( $problems->rows( $me ), 'kind' ) );

		// Automatic updates of the source are turned on again: only their stop goes, and the outdated post stays named.
		( new AutoUpdates() )->source_switched( 'wordpress-ai', true );
		$rows = $problems->rows( $me );
		$this->assertSame( array( 'auto_update_blocked', 'auto_translate_stopped', 'auto_translate_blocked' ), array_column( $rows, 'kind' ) );
		$this->assertStringNotContainsString( 'Something.', $rows[0]['sentence'], 'Why it was blocked then no longer holds.' );
		$this->assertStringEndsWith( 'Something else.', $rows[2]['sentence'] );

		// Turned off, they clear only their own rows.
		( new AutoUpdates() )->source_switched( 'wordpress-ai', false );
		$this->assertSame( array( 'auto_translate_stopped', 'auto_translate_blocked' ), array_column( $problems->rows( $me ), 'kind' ) );

		// The same for a change of the language's setting.
		$problems->blocked( 'wordpress-ai', 'de', array( $outdated ), AutoUpdateProblems::CAUSE_OTHER, 'Something.' );
		$this->turn_on();
		$rows = $problems->rows( $me );
		$this->assertSame( array( 'auto_update_blocked', 'auto_translate_blocked' ), array_column( $rows, 'kind' ) );
		$this->assertStringEndsWith( 'Something.', $rows[0]['sentence'] );
		$this->api( 'PATCH', '/editions/de', array(), array( 'auto_translate_new' => null ) );
		$this->assertSame( array( 'auto_update_blocked' ), array_column( $problems->rows( $me ), 'kind' ) );
	}

	public function test_another_start_holding_the_cap_lock_puts_the_posts_back_for_a_minute_later(): void {
		$this->turn_on();
		$post = $this->post( 'A busy morning' );

		// Another start of WordPress AI holds its cap lock, from another connection.
		$other = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$lock  = ( new NamedLock( 'cap', 10 ) )->name( 'wordpress-ai' );
		$this->assertSame( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) );

		try {
			$this->assertNull( ( new AutoTranslations() )->run( 'wordpress-ai', 'de' ) );
		} finally {
			$other->query( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			$other->close();
		}

		$this->assertSame( array( $post ), $this->queued(), 'The same post goes back into the queue.' );
		$pending = $this->pending();
		$this->assertCount( 1, $pending );
		$at = ActionScheduler::store()->fetch_action( (string) $pending[0] )->get_schedule()->get_date()?->getTimestamp() ?? 0;
		$this->assertGreaterThanOrEqual( time() + 45, $at, 'It runs again about a minute later.' );
		$this->assertSame( array(), $this->attention(), 'Nothing to say: it tries again by itself.' );

		$this->assertSame( 'done', $this->run_now()['status'] ?? null );
		$this->assertIsInt( $this->german( $post ) );
	}

	public function test_turning_it_off_drops_the_queue_and_the_action(): void {
		$this->turn_on();
		$post = $this->post( 'Planting garlic' );
		$this->assertSame( array( $post ), $this->queued() );
		$this->assertCount( 1, $this->pending() );

		$this->api( 'PATCH', '/editions/de', array(), array( 'auto_translate_new' => null ) );

		$this->assertSame( array(), $this->queued() );
		$this->assertCount( 0, $this->pending() );
		$this->assertNull( ( new AutoTranslations() )->run( 'wordpress-ai', 'de' ) );
		$this->assertNull( $this->german( $post ) );

		// Another source takes over what waited for the old one.
		$this->turn_on();
		$tulips = $this->post( 'Planting tulips' );
		$this->turn_on( 'unspar' );
		$this->assertSame( array(), $this->queued() );
		$this->assertCount( 0, $this->pending() );
		$this->assertSame( array( $tulips ), $this->queued( 'unspar' ) );
		$this->assertCount( 1, $this->pending( 'unspar' ) );
	}

	public function test_with_the_setting_off_publishing_queues_nothing(): void {
		$this->post( 'Spring cleaning' );

		$this->assertFalse( get_option( AutoTranslations::OPTION ), 'No option is written.' );
		$this->assertCount( 0, $this->pending() );
	}

	public function test_a_setting_turned_off_meanwhile_starts_nothing(): void {
		$this->turn_on();
		$post = $this->post( 'Seed swap' );

		// Turned off directly in the document, so the queue stays: the action finds the setting off.
		$document = ( new EditionRegistry() )->document();
		( new EditionsStore() )->save( $document->with( $document->get( 'de' )->with( array( 'auto_translate_new' => null ) ) ) );

		$this->assertNull( $this->run_due_action() );
		$this->assertSame( array(), $this->queued(), 'The posts simply leave the queue.' );
		$this->assertNull( $this->german( $post ) );
	}

	public function test_the_hourly_upkeep_schedules_a_lost_action(): void {
		$this->turn_on();
		$post = $this->post( 'Lost action' );
		as_unschedule_all_actions( AutoTranslations::HOOK );
		$this->assertCount( 0, $this->pending() );

		AutoTranslations::upkeep();

		$this->assertCount( 1, $this->pending() );
		$this->assertSame( 'done', $this->run_due_action()['status'] ?? null );
		$this->assertIsInt( $this->german( $post ) );
	}

	public function test_automatic_updates_keep_their_own_queue_and_never_create_translations(): void {
		$this->turn_on();
		$this->api( 'PATCH', '/sources/wordpress-ai', array(), array( 'auto_update' => true ) );
		$post = $this->post( 'Two features' );

		$this->assertSame( array(), ( new AutoUpdateQueue() )->all(), 'A new post is not an automatic update.' );
		$this->assertSame( 'done', $this->run_now()['status'] ?? null );
		$target = (int) $this->german( $post );

		// The translation comes from the source, so its automatic updates keep it current.
		$this->edit( $post, array( 'in the morning' => 'at dawn' ) );
		$this->assertSame( array( $post ), array_keys( ( new AutoUpdateQueue() )->all()['wordpress-ai']['de'] ?? array() ) );
		$this->assertSame( array(), $this->queued(), 'An edit is not a new post.' );

		$job = ( new AutoUpdates() )->run( 'wordpress-ai', 'de' );
		$this->assertIsString( $job );
		as_unschedule_all_actions( Runner::HOOK, array( $job ), 'sitechorus' );
		$update = $this->work( $job );
		$this->assertSame( 'update', $update['by']['automatic'] );
		$this->assertSame( 'Automatic update of "Two features" in German with WordPress AI', $update['title'] );
		$this->assertStringContainsString( 'at dawn', (string) get_post_field( 'post_content', $target ) );
	}

	public function test_each_site_of_a_network_has_its_own_setting_and_queue(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Runs on a network.' );
		}

		$this->turn_on();
		$this->post( 'On the first site' );

		$other = self::factory()->blog->create();
		switch_to_blog( $other );

		try {
			$this->assertSame( array(), AutoTranslations::queue_store()->all(), 'The other site has an empty queue.' );
			$this->assertSame( array(), AutoTranslations::targets( ( new EditionRegistry() )->document() ), 'And the setting off.' );
		} finally {
			restore_current_blog();
		}

		$this->assertCount( 1, $this->queued() );
	}
}
