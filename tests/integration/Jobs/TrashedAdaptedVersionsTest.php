<?php
/**
 * An adapted version in the trash keeps its language: no run, automatic
 * translation, copy or agent's parts makes a translation in its place,
 * unlinks it or writes into it, and it is not counted as missing.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostCopier;
use SiteChorus\Editor\ListColumns;
use SiteChorus\Jobs\AutoTranslations;
use SiteChorus\Jobs\JobItem;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\Sync;
use SiteChorus\Tests\Support\HttpRecorder;
use SiteChorus\Tests\Support\JobsTestCase;

final class TrashedAdaptedVersionsTest extends JobsTestCase {

	private const NOTE = 'German has an adapted version of this page, so runs leave it to you. Check What changed, or make it a translation.';

	private const TEXT = "<!-- wp:paragraph -->\n<p>In Deutschland pflanzt man die Zwiebeln im Oktober.</p>\n<!-- /wp:paragraph -->";

	public function set_up(): void {
		parent::set_up();

		add_filter( 'sitechorus_auto_translate_new_delay', '__return_zero' );
		delete_option( AutoTranslations::OPTION );
		as_unschedule_all_actions( AutoTranslations::HOOK );

		// WordPress's default category would be work for a run over everything.
		( new LeftUntranslated() )->set( Actor::system(), ObjectRef::term( (int) get_option( 'default_category' ) ), 'de', true );
	}

	public function tear_down(): void {
		remove_filter( 'sitechorus_auto_translate_new_delay', '__return_zero' );
		as_unschedule_all_actions( AutoTranslations::HOOK );

		parent::tear_down();
	}

	/**
	 * A published page.
	 *
	 * @return int
	 */
	private function page(): int {
		return self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_title'   => 'Planting guide',
				'post_name'    => 'planting-guide',
				'post_status'  => 'publish',
				'post_excerpt' => '',
				'post_content' => "<!-- wp:paragraph -->\n<p>Plant the bulbs in autumn.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Water them once.</p>\n<!-- /wp:paragraph -->",
			)
		);
	}

	/**
	 * Give a page a German adapted version with a text of its own, and
	 * move that version to the trash.
	 *
	 * @param int $page The page.
	 * @return int The adapted version.
	 */
	private function adapt_and_trash( int $page ): int {
		$adapted = (int) ( new PostCopier() )->copy( Actor::system(), $page, 'de', 'publish', role: GroupMeta::ROLE_ADAPTATION )['post_id'];

		wp_update_post(
			wp_slash(
				array(
					'ID'           => $adapted,
					'post_title'   => 'Pflanzanleitung',
					'post_content' => self::TEXT,
				)
			)
		);
		wp_trash_post( $adapted );
		$this->assertSame( 'trash', get_post_status( $adapted ) );
		$this->ai->calls = array();
		HttpRecorder::reset();

		return $adapted;
	}

	/**
	 * A published page whose German adapted version is in the trash.
	 *
	 * @return array{0:int,1:int} The page and its adapted version.
	 */
	private function page_with_adapted_version_in_trash(): array {
		$page = $this->page();

		return array( $page, $this->adapt_and_trash( $page ) );
	}

	/**
	 * Change the page's first paragraph, as its author would.
	 *
	 * @param int $page The page.
	 */
	private function change_original( int $page ): void {
		wp_update_post(
			wp_slash(
				array(
					'ID'           => $page,
					'post_content' => str_replace( 'in autumn', 'in October', (string) get_post_field( 'post_content', $page ) ),
				)
			)
		);
	}

	/**
	 * The posts in German, whatever their status.
	 *
	 * @return list<int>
	 */
	private function german_posts(): array {
		$ids = get_posts(
			array(
				'post_type'        => array( 'page', 'post' ),
				'post_status'      => array( 'publish', 'draft', 'pending', 'private', 'future', 'trash' ),
				'posts_per_page'   => -1,
				'fields'           => 'ids',
				'suppress_filters' => true,
			)
		);

		return array_values( array_filter( array_map( 'intval', $ids ), fn ( int $id ): bool => 'de' === $this->stored_edition( ObjectRef::post( $id ) ) ) );
	}

	/**
	 * Check that the adapted version in the trash is what it was: still in
	 * the trash, still the page's German version with its role, its text
	 * untouched, and no other German post made.
	 *
	 * @param int $adapted The adapted version.
	 * @param int $page    The page.
	 */
	private function assert_kept( int $adapted, int $page ): void {
		$meta = GroupMeta::read( ObjectRef::post( $adapted ) );

		$this->assertSame( 'trash', get_post_status( $adapted ), 'It stays in the trash.' );
		$this->assertSame( GroupMeta::ROLE_ADAPTATION, $meta['role'], 'It keeps its role.' );
		$this->assertNotNull( $meta['group'] );
		$this->assertSame( GroupMeta::read( ObjectRef::post( $page ) )['group'], $meta['group'], 'It is still linked to its page.' );
		$this->assertSame( $adapted, ( new Sync() )->member_for( $page, 'de' )?->ref->id, 'It is still the page\'s German version.' );
		$this->assertSame( self::TEXT, (string) get_post_field( 'post_content', $adapted ), 'Nothing was written into it.' );
		$this->assertSame( 'Pflanzanleitung', (string) get_post_field( 'post_title', $adapted ) );
		$this->assertSame( array( $adapted ), $this->german_posts(), 'No translation was made in its place.' );
		$this->assertNotContains( 'unlinked', $this->activity_actions(), 'Nothing was unlinked.' );
		$this->assertSame( array(), $this->ai->calls, 'Nothing was sent.' );
	}

	/**
	 * The selections a run can reach the page with.
	 *
	 * @return array<string,array{0:array<string,mixed>}>
	 */
	public static function selections(): array {
		return array(
			'by ID'              => array( array( 'selection' => array( 'ids' => true ) ) ),
			'everything'         => array( array( 'selection' => array( 'all' => true ) ) ),
			'everything missing' => array(
				array(
					'selection' => array(
						'filter' => array(
							'status'  => 'missing',
							'edition' => 'de',
							'kind'    => 'post',
						),
					),
				),
			),
			'translate again'    => array(
				array(
					'selection' => array( 'ids' => true ),
					'again'     => true,
				),
			),
		);
	}

	/**
	 * @dataProvider selections
	 * @param array<string,mixed> $more The run's selection.
	 */
	public function test_a_run_on_its_original_leaves_it_to_the_person_and_makes_no_translation( array $more ): void {
		list( $page, $adapted ) = $this->page_with_adapted_version_in_trash();
		$this->change_original( $page );

		if ( array( 'ids' => true ) === $more['selection'] ) {
			$more['selection'] = array( 'ids' => array( $page ) );
		}

		$body     = $more + array(
			'editions' => array( 'de' ),
			'source'   => 'wordpress-ai',
		);
		$response = $this->api( 'POST', '/jobs', array(), $body + array( 'dry_run' => true ) );
		$dry      = $this->data( $response );

		if ( isset( $more['selection']['filter'] ) ) {
			// It is not missing, so "everything missing" does not select it at all.
			$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $dry ) );
			$this->assertSame( 0, $dry['estimate']['items'][ JobItem::ACTION_CREATE ], (string) wp_json_encode( $dry ) );
			$this->assertSame( 0, $dry['estimate']['items'][ JobItem::ACTION_UPDATE ] );
			$this->assertSame( 0, $dry['estimate']['words'] );
			$this->assertSame( array(), $dry['estimate']['left_out'], 'The selection does not reach the page.' );
			$this->assert_kept( $adapted, $page );
			return;
		}

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $dry ) );
		$this->assertSame( 0, $dry['estimate']['items'][ JobItem::ACTION_CREATE ], 'No new translation is planned.' );
		$this->assertSame( 0, $dry['estimate']['words'] );
		$this->assertSame( 1, $dry['estimate']['adapted_left_out'] );

		$mine = array_values( array_filter( $dry['estimate']['left_out'], static fn ( array $row ): bool => 'post' === $row['object']['kind'] && $page === $row['object']['id'] ) );
		$this->assertSame( array( JobItem::LEFT_OUTDATED ), array_column( $mine, 'status' ) );
		$this->assertSame( self::NOTE, $mine[0]['note'] );

		$run  = $this->work( (string) $this->start_confirmed( $body )['job']['id'] );
		$item = array_values( array_filter( $run['items'], static fn ( array $row ): bool => 'post' === $row['object']['kind'] && $page === $row['object']['id'] ) );

		$this->assertCount( 1, $item, (string) wp_json_encode( $run['items'] ) );
		$this->assertSame( JobItem::LEFT_OUTDATED, $item[0]['status'] );
		$this->assertSame( self::NOTE, $item[0]['note'] );
		$this->assertSame( 0, $run['spent'] );
		$this->assert_kept( $adapted, $page );
	}

	public function test_a_run_that_planned_a_new_translation_writes_nothing_once_an_adapted_version_is_in_the_trash(): void {
		$page = $this->page();
		$run  = $this->start_ai( array( $page ) );

		// Someone makes the language's own version and moves it to the trash while the run waits.
		$adapted = $this->adapt_and_trash( $page );
		$job     = $this->work( $run );

		$this->assertSame( array( JobItem::FAILED ), array_column( $job['items'], 'status' ), (string) wp_json_encode( $job['items'] ) );
		$this->assertSame( 'sitechorus_translation_changed', $job['items'][0]['error']['code'] );
		$this->assert_kept( $adapted, $page );
	}

	public function test_a_retry_of_a_failed_item_writes_nothing_and_pays_nothing_also_when_the_original_is_in_the_trash(): void {
		$page  = $this->page();
		$other = $this->page();
		$run   = $this->start_ai( array( $page, $other ) );

		// The source refuses both; then someone makes the language's own version of the first and moves it to the trash.
		$this->ai->queue = array( 'http_error', 'http_error' );
		$this->assertSame( array( JobItem::FAILED, JobItem::FAILED ), array_column( $this->work( $run )['items'], 'status' ) );

		$adapted = $this->adapt_and_trash( $page );
		$this->change_original( $page );

		$retry = array( 'selection' => array( 'job_items_failed_of' => $run ) );
		$mine  = static fn ( array $rows ): array => array_values( array_filter( $rows, static fn ( array $row ): bool => (int) ( $row['object']['id'] ?? $row['post'] ?? 0 ) === $page ) );

		// The original is there: the retry leaves the page to the person, as every run does.
		$estimate = $this->estimate( $retry )['estimate'];
		$this->assertSame( 1, $estimate['items'][ JobItem::ACTION_CREATE ], 'Only the other page is translated.' );
		$this->assertSame( 0, $estimate['items'][ JobItem::ACTION_UPDATE ] );
		$this->assertSame( array( JobItem::LEFT_OUTDATED ), array_column( $mine( $estimate['left_out'] ), 'status' ), (string) wp_json_encode( $estimate['left_out'] ) );
		$this->assertSame( self::NOTE, $mine( $estimate['left_out'] )[0]['note'] );

		// The original in the trash: the page is no item at all, and the adapted version is what it was.
		wp_trash_post( $page );
		$this->assertSame( 'trash', get_post_status( $adapted ) );

		$estimate = $this->estimate( $retry )['estimate'];
		$this->assertSame( 1, $estimate['items']['total'], (string) wp_json_encode( $estimate ) );
		$this->assertSame( array(), $estimate['left_out'], 'A page in the trash is left out without a row, as a deleted one.' );

		$job = $this->work( (string) $this->start_confirmed( $retry )['job']['id'] );
		$this->assertSame( array(), $mine( $job['items'] ), (string) wp_json_encode( $job['items'] ) );
		$this->assertSame( array( JobItem::DONE ), array_column( $job['items'], 'status' ) );
		$this->assertSame( array(), array_filter( $this->ai->calls, static fn ( array $call ): bool => str_contains( $call['prompt'], 'bulbs in October' ) ), 'Nothing of the page in the trash was sent.' );

		$meta = GroupMeta::read( ObjectRef::post( $adapted ) );
		$this->assertSame( 'trash', get_post_status( $adapted ) );
		$this->assertSame( GroupMeta::ROLE_ADAPTATION, $meta['role'] );
		$this->assertSame( GroupMeta::read( ObjectRef::post( $page ) )['group'], $meta['group'] );
		$this->assertSame( self::TEXT, (string) get_post_field( 'post_content', $adapted ), 'Nothing was written into it.' );
		$this->assertNotContains( 'unlinked', $this->activity_actions(), 'Nothing was unlinked.' );
	}

	public function test_update_now_starts_no_run_and_names_the_adapted_version(): void {
		list( $page, $adapted ) = $this->page_with_adapted_version_in_trash();
		$this->change_original( $page );

		$response = $this->api( 'POST', "/content/post/{$page}/sync", array(), array( 'edition' => 'de' ) );
		$answer   = $this->data( $response );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $answer ) );
		$this->assertFalse( $answer['changed'] );
		$this->assertNull( $answer['job'] );
		$this->assertSame( self::NOTE, $answer['note'] );
		$this->assert_kept( $adapted, $page );
	}

	public function test_automatic_translation_of_new_pages_leaves_it_alone(): void {
		list( $page, $adapted ) = $this->page_with_adapted_version_in_trash();

		$turned_on = $this->api( 'PATCH', '/editions/de', array(), array( 'auto_translate_new' => 'wordpress-ai' ) );
		$this->assertSame( 200, $turned_on->get_status(), (string) wp_json_encode( $turned_on->get_data() ) );

		$automatic = new AutoTranslations();
		$automatic->queue( 'wordpress-ai', 'de', array( $page ) );
		$job = $automatic->run( 'wordpress-ai', 'de' );

		$this->assertNull( $job, 'The page has its German version, so no run starts.' );
		$this->assert_kept( $adapted, $page );
	}

	public function test_a_copy_by_hand_is_refused_and_a_run_by_hand_copies_nothing(): void {
		list( $page, $adapted ) = $this->page_with_adapted_version_in_trash();

		foreach ( array( array(), array( 'dry_run' => true ), array( 'role' => 'adaptation' ) ) as $more ) {
			$response = $this->api( 'POST', "/content/post/{$page}/translations", array(), array( 'edition' => 'de' ) + $more );

			$this->assertSame( 409, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
			$this->assertSame( 'sitechorus_edition_taken', $this->code( $response ) );
		}

		$this->change_original( $page );

		$by_hand = $this->api(
			'POST',
			'/jobs',
			array(),
			array(
				'selection' => array( 'ids' => array( $page ) ),
				'editions'  => array( 'de' ),
				'source'    => 'manual',
			)
		);
		$this->assertSame( 202, $by_hand->get_status(), (string) wp_json_encode( $by_hand->get_data() ) );

		$job = $this->work( (string) $this->data( $by_hand )['job']['id'] );

		$this->assertSame( array( JobItem::LEFT_OUTDATED ), array_column( $job['items'], 'status' ), (string) wp_json_encode( $job['items'] ) );
		$this->assertSame( array( JobItem::ACTION_NONE ), array_column( $job['items'], 'action' ) );
		$this->assertSame( self::NOTE, $job['items'][0]['note'] );

		$this->assert_kept( $adapted, $page );
	}

	public function test_a_run_by_hand_that_planned_a_copy_copies_nothing_once_an_adapted_version_is_in_the_trash(): void {
		$page    = $this->page();
		$started = $this->api(
			'POST',
			'/jobs',
			array(),
			array(
				'selection' => array( 'ids' => array( $page ) ),
				'editions'  => array( 'de' ),
				'source'    => 'manual',
			)
		);
		$this->assertSame( 202, $started->get_status(), (string) wp_json_encode( $started->get_data() ) );

		$adapted = $this->adapt_and_trash( $page );
		$job     = $this->work( (string) $this->data( $started )['job']['id'] );

		$this->assertSame( array( JobItem::FAILED ), array_column( $job['items'], 'status' ), (string) wp_json_encode( $job['items'] ) );
		$this->assertSame( 'sitechorus_translation_changed', $job['items'][0]['error']['code'] );
		$this->assert_kept( $adapted, $page );
	}

	public function test_an_agents_parts_are_refused_and_nothing_is_written(): void {
		list( $page, $adapted ) = $this->page_with_adapted_version_in_trash();
		$this->change_original( $page );

		$batch = $this->fetch_all( $page, 'de', array( 'limit' => 200 ) );
		$this->assertNotContains( 'slug', array_column( $batch['segments'], 'key' ), 'The batch is the adapted version\'s, not one for a new translation.' );

		$body = array(
			'batch_id'           => $batch['pages'][0]['batch_id'],
			'source_fingerprint' => $batch['pages'][0]['source_fingerprint'],
			'segments'           => $this->translated( $batch['segments'] ),
		);

		foreach ( array( array( 'dry_run' => true ), array() ) as $more ) {
			$response = $this->put_parts( $page, $body + $more );

			$this->assertSame( 409, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
			$this->assertSame( 'sitechorus_adapted_version_in_trash', $this->code( $response ) );
			$this->assertSame(
				'The adapted version in German is in the trash, so nothing was changed. Restore it to change it, or delete it permanently to translate the page into that language.',
				$response->get_data()['message']
			);
		}

		$this->assert_kept( $adapted, $page );
	}

	public function test_someone_who_may_not_change_it_is_not_told_about_it(): void {
		list( $page, $adapted ) = $this->page_with_adapted_version_in_trash();

		$batch = $this->fetch_all( $page, 'de', array( 'limit' => 200 ) );
		$body  = array(
			'batch_id'           => $batch['pages'][0]['batch_id'],
			'source_fingerprint' => $batch['pages'][0]['source_fingerprint'],
			'segments'           => $this->translated( $batch['segments'] ),
		);

		// An author who may translate and write posts, and edit nobody else's.
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		get_userdata( $author )->add_cap( Capabilities::TRANSLATE );
		$this->login_with_application_password( $author );

		foreach ( array( array( 'dry_run' => true ), array() ) as $more ) {
			$response = $this->put_parts( $page, $body + $more );
			$answer   = (string) wp_json_encode( $response->get_data() );

			$this->assertSame( 403, $response->get_status(), $answer );
			$this->assertNotSame( 'sitechorus_adapted_version_in_trash', $this->code( $response ) );
			$this->assertStringNotContainsString( 'adapted version', $answer, 'Neither its role nor that it is in the trash is told.' );
			$this->assertStringNotContainsString( 'trash', $answer );
		}

		$this->login_with_application_password( $this->admin() );
		$this->assert_kept( $adapted, $page );
	}

	public function test_it_is_nobodys_parent_and_no_links_target_while_it_is_in_the_trash(): void {
		list( $page, $adapted ) = $this->page_with_adapted_version_in_trash();

		$child = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_title'   => 'Tulips',
				'post_status'  => 'publish',
				'post_parent'  => $page,
				'post_content' => "<!-- wp:paragraph -->\n<p>Tulips need a cold winter.</p>\n<!-- /wp:paragraph -->",
			)
		);
		$menu  = self::factory()->post->create(
			array(
				'post_type'    => 'wp_navigation',
				'post_title'   => 'Main menu',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:navigation-link {"label":"Planting guide","type":"page","id":' . $page . ',"url":"/planting-guide/","kind":"post-type"} /-->',
			)
		);

		$run = $this->work( $this->start_ai( array( $child, $menu ) ) );
		$this->assertSame( array( JobItem::DONE, JobItem::DONE ), array_column( $run['items'], 'status' ), (string) wp_json_encode( $run['items'] ) );

		$german = array_column( $run['items'], 'translation', 'post' );
		$this->assertSame( 0, wp_get_post_parent_id( (int) $german[ $child ] ), 'The child page goes to the top level, as below a page without a version.' );

		$links = (string) get_post_field( 'post_content', (int) $german[ $menu ] );
		$this->assertStringContainsString( '"id":' . $page . ',', $links, 'The link still names the original.' );
		$this->assertStringNotContainsString( '"id":' . $adapted . ',', $links, 'No link leads to the post in the trash.' );

		$next = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_parent' => $page,
			)
		);
		$this->assertSame(
			array(
				'source'              => $page,
				'copy'                => 0,
				'missing_translation' => true,
			),
			( new PostCopier() )->copy( Actor::system(), $next, 'de', 'draft', true )['parent']
		);

		// Restored, it is the parent again.
		wp_untrash_post( $adapted );
		$this->assertSame( $adapted, ( new PostCopier() )->copy( Actor::system(), $next, 'de', 'draft', true )['parent']['copy'] );
	}

	public function test_a_markets_adapted_version_made_from_the_stand_in_is_left_alone_too(): void {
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
				),
				'content_policy'   => 'market_pages',
			)
		);
		( new SettingsService() )->update( Actor::system(), array( 'market_page_post_types' => array( 'page', 'post' ) ) );
		( new LeftUntranslated() )->set( Actor::system(), ObjectRef::term( (int) get_option( 'default_category' ) ), 'de-at', true );
		MarketPages::forget();

		// The English original, its German translation, and Austria's adapted version, made from the German page that stood in for it.
		$page    = $this->page();
		$german  = (int) ( new PostCopier() )->copy( Actor::system(), $page, 'de', 'publish' )['post_id'];
		$adapted = (int) ( new PostCopier() )->copy( Actor::system(), $page, 'de-at', 'publish', role: GroupMeta::ROLE_ADAPTATION )['post_id'];
		$this->assertSame( $german, GroupMeta::read( ObjectRef::post( $adapted ) )['source_id'], 'It tracks the German page, not the original.' );

		wp_update_post(
			wp_slash(
				array(
					'ID'           => $adapted,
					'post_content' => self::TEXT,
				)
			)
		);
		wp_trash_post( $adapted );
		$this->change_original( $page );
		$this->ai->calls = array();

		$in_austria = fn (): array => array_values(
			array_filter(
				array_map(
					'intval',
					get_posts(
						array(
							'post_type'        => array( 'page', 'post' ),
							'post_status'      => 'any,trash',
							'posts_per_page'   => -1,
							'fields'           => 'ids',
							'suppress_filters' => true,
						)
					)
				),
				fn ( int $id ): bool => 'de-at' === $this->stored_edition( ObjectRef::post( $id ) )
			)
		);
		$untouched  = function () use ( $adapted, $german, $page, $in_austria ): void {
			$meta = GroupMeta::read( ObjectRef::post( $adapted ) );

			$this->assertSame( 'trash', get_post_status( $adapted ) );
			$this->assertSame( GroupMeta::ROLE_ADAPTATION, $meta['role'] );
			$this->assertSame( GroupMeta::read( ObjectRef::post( $page ) )['group'], $meta['group'], 'It is still linked.' );
			$this->assertSame( $german, $meta['source_id'] );
			$this->assertSame( self::TEXT, (string) get_post_field( 'post_content', $adapted ), 'Nothing was written into it.' );
			$this->assertSame( array( $adapted ), $in_austria(), 'No translation was made in its place.' );
			$this->assertNotContains( 'unlinked', $this->activity_actions() );
			$this->assertSame( array(), $this->ai->calls, 'Nothing was sent.' );
		};

		// A run named for the original and one for the page it tracks: no new translation, nothing sent.
		foreach ( array( $page, $german ) as $named ) {
			$body = array(
				'selection' => array( 'ids' => array( $named ) ),
				'editions'  => array( 'de-at' ),
				'source'    => 'wordpress-ai',
			);
			$dry  = $this->estimate( $body );

			$this->assertSame( 0, $dry['estimate']['items'][ JobItem::ACTION_CREATE ], (string) wp_json_encode( $dry['estimate'] ) );
			$this->assertSame( 0, $dry['estimate']['items'][ JobItem::ACTION_UPDATE ] );
			$this->assertSame( 0, $dry['estimate']['words'] );
			$this->assertCount( 1, $dry['estimate']['left_out'], (string) wp_json_encode( $dry['estimate'] ) );

			$run = $this->work( (string) $this->start_confirmed( $body )['job']['id'] );
			$this->assertSame( array( JobItem::ACTION_NONE ), array_column( $run['items'], 'action' ), (string) wp_json_encode( $run['items'] ) );
			$this->assertNotContains( JobItem::DONE, array_column( $run['items'], 'status' ) );
			$untouched();
		}

		// Automatic translation of new pages.
		$turned_on = $this->api( 'PATCH', '/editions/de-at', array(), array( 'auto_translate_new' => 'wordpress-ai' ) );
		$this->assertSame( 200, $turned_on->get_status(), (string) wp_json_encode( $turned_on->get_data() ) );
		$automatic = new AutoTranslations();
		$automatic->queue( 'wordpress-ai', 'de-at', array( $page ) );
		$this->assertNull( $automatic->run( 'wordpress-ai', 'de-at' ) );
		$untouched();

		// A copy and an agent's parts, for either page.
		foreach ( array( $page, $german ) as $named ) {
			$copy = $this->api( 'POST', "/content/post/{$named}/translations", array(), array( 'edition' => 'de-at' ) );
			$this->assertSame( 409, $copy->get_status(), (string) wp_json_encode( $copy->get_data() ) );
			$this->assertSame( 'sitechorus_edition_taken', $this->code( $copy ) );

			$code = null;

			try {
				( new Sync() )->apply_parts(
					Actor::system(),
					$named,
					'de-at',
					array(
						array(
							'key'  => 'title',
							'hash' => 'sha256:' . hash( 'sha256', 'x' ),
							'text' => 'Neu',
						),
					)
				);
			} catch ( ServiceError $error ) {
				$code = $error->error_code;
			}

			$this->assertSame( $named === $german ? 'sitechorus_adapted_version_in_trash' : 'sitechorus_tracks_other_source', $code, 'Parts are refused before anything is read or written.' );
			$untouched();
		}
	}

	public function test_it_is_not_counted_as_missing(): void {
		list( $page, $adapted ) = $this->page_with_adapted_version_in_trash();

		$rows = array();
		foreach ( $this->data( $this->api( 'GET', '/coverage' ) )['items'] as $row ) {
			$rows[ $row['edition'] . '/' . $row['kind'] ] = $row;
		}
		$this->assertSame( 0, $rows['de/post']['missing'], 'Coverage does not count the page as missing in German.' );

		$missing = $this->data(
			$this->api(
				'GET',
				'/content',
				array(
					'edition' => 'de',
					'status'  => 'missing',
					'kind'    => 'post',
				)
			)
		);
		$this->assertNotContains( $page, array_column( $missing['items'], 'id' ), 'The content list does not find it missing in German.' );

		$detail = $this->data( $this->api( 'GET', '/content/post/' . $page ) );
		$this->assertNotSame( 'missing', $detail['translations']['de']['status'] );
		$this->assertSame( $adapted, $detail['translations']['de']['id'] );

		$drafts = $this->data(
			$this->api(
				'GET',
				'/content',
				array(
					'edition' => 'de',
					'status'  => $detail['translations']['de']['status'],
					'kind'    => 'post',
				)
			)
		);
		$this->assertContains( $page, array_column( $drafts['items'], 'id' ), 'The list filter and the page agree on its status.' );

		$states = array_values( array_filter( ListColumns::states( ObjectRef::POST, $page ), static fn ( array $state ): bool => $state['id'] === $adapted ) );
		$this->assertCount( 1, $states );
		$this->assertFalse( ListColumns::is_trashed_version( $states[0] ), 'The Languages column keeps its chip.' );

		$this->assert_kept( $adapted, $page );
	}

	public function test_restoring_it_brings_it_back_and_deleting_it_makes_the_language_free(): void {
		list( $page, $adapted ) = $this->page_with_adapted_version_in_trash();

		wp_untrash_post( $adapted );
		$this->assertSame( $adapted, ( new Sync() )->member_for( $page, 'de' )?->ref->id );
		$this->assertSame( GroupMeta::ROLE_ADAPTATION, GroupMeta::read( ObjectRef::post( $adapted ) )['role'], 'Restored, it is the adapted version it was.' );

		wp_trash_post( $adapted );
		wp_delete_post( $adapted, true );

		$run = $this->work( $this->start_ai( array( $page ) ) );

		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );
		$this->assertSame( JobItem::ACTION_CREATE, $run['items'][0]['action'] );
		$this->assertSame( GroupMeta::ROLE_TRANSLATION, GroupMeta::read( ObjectRef::post( (int) $run['items'][0]['translation'] ) )['role'] );
	}
}
