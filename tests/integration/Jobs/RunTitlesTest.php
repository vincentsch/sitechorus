<?php
/**
 * Run titles and the sentences that name runs: one object by its title,
 * several by counts that name pages, categories and tags, "by hand" for
 * the manual source, and word counts rounded when they are estimates.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Admin\Labels;
use SiteChorus\Admin\TranslatePage;
use SiteChorus\Jobs\JobView;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Storage\JobsTable;
use SiteChorus\Storage\Ulid;
use SiteChorus\Sync\Sync;
use SiteChorus\Tests\Support\JobsTestCase;

final class RunTitlesTest extends JobsTestCase {

	/**
	 * A published post or page with one paragraph.
	 *
	 * @param string $title Title.
	 * @param string $type  Post type.
	 * @return int
	 */
	private function post( string $title, string $type = 'post' ): int {
		return self::factory()->post->create(
			array(
				'post_title'   => $title,
				'post_type'    => $type,
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:paragraph --><p>Water the beds in the morning.</p><!-- /wp:paragraph -->',
			)
		);
	}

	/**
	 * A run request into German.
	 *
	 * @param array<string,mixed> $selection Selection.
	 * @param string              $source    Source.
	 * @return array<string,mixed>
	 */
	private static function body( array $selection, string $source = 'wordpress-ai' ): array {
		return array(
			'selection' => $selection,
			'editions'  => array( 'de' ),
			'source'    => $source,
		);
	}

	/**
	 * An `objects` selection.
	 *
	 * @param array<int,array{0:string,1:int}> $objects Kind and ID pairs.
	 * @return array<string,mixed>
	 */
	private static function objects( array $objects ): array {
		return array(
			'objects' => array_map(
				static fn ( array $pair ): array => array(
					'kind' => $pair[0],
					'id'   => $pair[1],
				),
				$objects
			),
		);
	}

	/**
	 * Start a run by hand, which needs no estimate.
	 *
	 * @param array<string,mixed> $selection Selection.
	 * @return array<string,mixed> The run as the start answers it.
	 */
	private function start_by_hand( array $selection ): array {
		$response = $this->api( 'POST', '/jobs', array(), self::body( $selection, 'manual' ) );
		$this->assertSame( 202, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $this->data( $response )['job'];
	}

	/**
	 * The activity messages of one kind of entry, oldest first.
	 *
	 * @param string $action Action, such as `run_started`.
	 * @return list<string>
	 */
	private function messages( string $action ): array {
		global $wpdb;

		return array_map( 'strval', $wpdb->get_col( $wpdb->prepare( 'SELECT message FROM %i WHERE action = %s ORDER BY id ASC', ( new ActivityLog() )->name(), $action ) ) );
	}

	public function test_a_run_of_one_post_is_titled_by_the_post_everywhere(): void {
		$herb = $this->post( 'Herb spiral' );
		$job  = $this->start_ai( array( $herb ) );
		$run  = $this->work( $job );

		$this->assertSame( '"Herb spiral" into German with WordPress AI', $run['title'] );
		$this->assertSame( '"Herb spiral" into German with WordPress AI', $this->data( $this->api( 'GET', '/jobs' ) )['items'][0]['title'], 'The list names it the same way.' );
		$this->assertSame( array( 'Started a run: "Herb spiral" into German with WordPress AI.' ), $this->messages( 'run_started' ) );
		$finished = $this->messages( 'run_finished' );
		$this->assertCount( 1, $finished );
		$this->assertMatchesRegularExpression( '/^WordPress AI translated "Herb spiral" into German\. \d+ words?\.$/', $finished[0] );
	}

	public function test_an_update_of_a_translation_is_titled_apart_from_the_run_that_made_it(): void {
		$herb = $this->post( 'Herb spiral' );
		$this->work( $this->start_ai( array( $herb ) ) );
		wp_update_post(
			array(
				'ID'           => $herb,
				'post_content' => '<!-- wp:paragraph --><p>Water the beds in the evening.</p><!-- /wp:paragraph -->',
			)
		);

		$update = $this->work( $this->start_ai( array( $herb ) ) );

		$this->assertSame( 'Update of "Herb spiral" in German with WordPress AI', $update['title'] );
		$this->assertSame(
			array( 'Update of "Herb spiral" in German with WordPress AI', '"Herb spiral" into German with WordPress AI' ),
			array_column( $this->data( $this->api( 'GET', '/jobs' ) )['items'], 'title' ),
			'Jobs tells the update from the translation of the same page.'
		);

		$tomatoes = $this->post( 'Watering tomatoes' );
		$this->work( $this->start_ai( array( $tomatoes ) ) );
		foreach ( array( $herb, $tomatoes ) as $id ) {
			wp_update_post(
				array(
					'ID'           => $id,
					'post_content' => '<!-- wp:paragraph --><p>Water the beds at noon.</p><!-- /wp:paragraph -->',
				)
			);
		}
		$this->assertSame( 'Update of 2 posts in German with WordPress AI', $this->start_confirmed( self::body( array( 'ids' => array( $herb, $tomatoes ) ) ) )['job']['title'] );
	}

	public function test_an_update_that_fills_the_texts_of_an_image_is_still_an_update(): void {
		$herb = $this->post( 'Herb spiral' );
		$this->work( $this->start_ai( array( $herb ) ) );

		// The page and its translation get a featured image without German texts, and the page new content.
		$image       = self::factory()->attachment->create_object(
			'herbs.jpg',
			0,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_type'      => 'attachment',
				'post_title'     => 'Herbs in a spiral',
			)
		);
		$translation = (int) ( new Sync() )->member_for( $herb, 'de' )?->ref->id;
		set_post_thumbnail( $herb, $image );
		set_post_thumbnail( $translation, $image );
		wp_update_post(
			array(
				'ID'           => $herb,
				'post_content' => '<!-- wp:paragraph --><p>Water the beds in the evening.</p><!-- /wp:paragraph -->',
			)
		);

		$estimate = $this->estimate( self::body( array( 'ids' => array( $herb ) ) ) )['estimate'];

		$this->assertSame( 1, $estimate['items']['update'] );
		$this->assertSame( 1, $estimate['items']['create'], 'The image counts with the items to create.' );
		$this->assertSame( 1, $estimate['media_items'] );
		$this->assertSame( 'Update of "Herb spiral" in German with WordPress AI', $estimate['title'] );
		// The image comes along with the page and is not counted: the button counts what was selected.
		$this->assertSame( 1, $estimate['work_objects'] );
		$this->assertSame( 'Update 1 post', TranslatePage::primary_label( 'wordpress-ai', $estimate ) );

		// Images alone are translated (asked before the run starts: an image a waiting run translates is not selected again).
		$this->assertSame( 'Translate 1 image', TranslatePage::primary_label( 'wordpress-ai', $this->estimate( self::body( array( 'media' => array( 'ids' => array( $image ) ) ) ) )['estimate'] ) );

		$this->assertSame( 'Update of "Herb spiral" in German with WordPress AI', $this->start_confirmed( self::body( array( 'ids' => array( $herb ) ) ) )['job']['title'] );
	}

	public function test_a_run_of_one_term_is_titled_by_its_name_and_a_filter_finds_it_through_the_item(): void {
		$garden = self::factory()->category->create( array( 'name' => 'Raised beds' ) );

		$named = $this->start_confirmed( self::body( self::objects( array( array( 'term', $garden ) ) ) ) );
		$this->assertSame( '"Raised beds" into German with WordPress AI', $named['job']['title'] );

		// A filter names no object, so the title comes from the run's one item.
		$this->post( 'Herb spiral' );
		$filtered = $this->start_confirmed(
			self::body(
				array(
					'filter' => array(
						'kind'    => 'post',
						'search'  => 'Herb spiral',
						'edition' => 'de',
						'status'  => 'missing',
					),
				)
			)
		);
		$this->assertSame( 1, $filtered['job']['progress']['total'] );
		$this->assertSame( '"Herb spiral" into German with WordPress AI', $filtered['job']['title'] );
		$this->assertSame( '"Herb spiral" into German with WordPress AI', $this->job( (string) $filtered['job']['id'] )['title'] );
	}

	public function test_runs_of_several_items_name_pages_categories_and_tags(): void {
		$pages = array( $this->post( 'Contact', 'page' ), $this->post( 'About us', 'page' ) );
		$this->assertSame( '2 pages into German with WordPress AI', $this->start_confirmed( self::body( array( 'ids' => $pages ) ) )['job']['title'] );

		$post       = $this->post( 'Watering tomatoes' );
		$categories = array( self::factory()->category->create( array( 'name' => 'Garden' ) ), self::factory()->category->create( array( 'name' => 'Beds' ) ) );
		$started    = $this->start_confirmed( self::body( self::objects( array( array( 'post', $post ), array( 'term', $categories[0] ), array( 'term', $categories[1] ) ) ) ) );
		$this->assertSame( '1 post and 2 categories into German with WordPress AI', $started['job']['title'] );
		$this->assertSame( array( 'post' => 1 ), $started['estimate']['post_types'] );
		$this->assertSame( array( 'category' => 2 ), $started['estimate']['taxonomies'] );
		$this->assertStringStartsWith( '1 post and 2 categories, about ', $started['estimate']['sentence'] );

		$tags = array( self::factory()->tag->create( array( 'name' => 'Compost' ) ), self::factory()->tag->create( array( 'name' => 'Mulch' ) ) );
		$this->assertSame( '2 tags into German with WordPress AI', $this->start_confirmed( self::body( self::objects( array( array( 'term', $tags[0] ), array( 'term', $tags[1] ) ) ) ) )['job']['title'] );

		$mixed = self::factory()->category->create( array( 'name' => 'Paths' ) );
		$tag   = self::factory()->tag->create( array( 'name' => 'Weeds' ) );
		$both  = $this->start_confirmed( self::body( self::objects( array( array( 'post', $this->post( 'Weeding' ) ), array( 'term', $mixed ), array( 'term', $tag ) ) ) ) );
		// Three types (a post, a category and a tag) are items, as on the Translate dialog's button.
		$this->assertSame( '3 items into German with WordPress AI', $both['job']['title'] );

		$read = array_merge( array_column( $this->data( $this->api( 'GET', '/jobs' ) )['items'], 'title' ), $this->messages( 'run_started' ) );
		$this->assertCount( 8, $read );
		$this->assertDoesNotMatchRegularExpression( '/\bterms?\b/', implode( "\n", $read ), 'People never read "term".' );
	}

	public function test_runs_by_hand_say_by_hand_in_lowercase_without_with(): void {
		$herb  = $this->post( 'Herb spiral' );
		$posts = array( $this->post( 'Watering tomatoes' ), $this->post( 'Weeding' ) );

		$this->assertSame( '2 posts into German by hand', $this->start_by_hand( array( 'ids' => $posts ) )['title'] );
		$this->assertSame( '"Herb spiral" into German by hand', $this->start_by_hand( array( 'ids' => array( $herb ) ) )['title'] );
		$this->assertSame( array( 'Started a run: 2 posts into German by hand.', 'Started a run: "Herb spiral" into German by hand.' ), $this->messages( 'run_started' ) );
	}

	public function test_a_title_without_a_title_falls_back_to_the_count(): void {
		$untitled = $this->post( '' );

		$this->assertSame( '1 post into German with WordPress AI', $this->start_confirmed( self::body( array( 'ids' => array( $untitled ) ) ) )['job']['title'] );
	}

	public function test_stopping_a_run_counts_the_items_it_stopped_in_words(): void {
		$one = $this->start_ai( array( $this->post( 'Herb spiral' ) ) );
		$two = $this->start_ai( array( $this->post( 'Watering tomatoes' ), $this->post( 'Weeding' ) ) );

		$this->assertSame( 200, $this->api( 'POST', '/jobs/' . $one . '/cancel' )->get_status() );
		$this->assertSame( 200, $this->api( 'POST', '/jobs/' . $two . '/cancel' )->get_status() );

		$this->assertSame(
			array(
				'Stopped a run: "Herb spiral" into German with WordPress AI. 1 item that had not started was stopped.',
				'Stopped a run: 2 posts into German with WordPress AI. 2 items that had not started were stopped.',
			),
			array_values( array_filter( $this->messages( 'run_cancelled' ), static fn ( string $message ): bool => str_starts_with( $message, 'Stopped' ) ) )
		);
	}

	public function test_an_estimate_rounds_its_words_and_names_no_number_of_parts(): void {
		$post     = $this->long_post( 40 );
		$estimate = $this->estimate( self::body( array( 'ids' => array( $post ) ) ) )['estimate'];
		$words    = (int) $estimate['words'];

		$this->assertGreaterThan( 100, $words );
		$this->assertGreaterThan( 1, (int) $estimate['segments'], 'The API still counts the parts.' );
		$this->assertStringStartsWith( '1 post, about ' . number_format_i18n( Labels::rounded( $words ) ) . ' words. Runs with your key;', $estimate['sentence'] );
		$this->assertStringNotContainsString( 'part', $estimate['sentence'] );

		$by_hand = $this->data( $this->api( 'POST', '/jobs', array(), self::body( array( 'ids' => array( $this->post( 'Herb spiral' ) ) ), 'manual' ) + array( 'dry_run' => true ) ) )['estimate'];
		$this->assertMatchesRegularExpression( '/^1 post, about \d+ words?\. Nothing is sent anywhere\.$/', $by_hand['sentence'] );
	}

	public function test_counts_without_a_breakdown_never_say_terms(): void {
		$this->assertSame( '9 posts and 13 categories and tags', JobView::count_phrase( 9, 13 ) );
		$this->assertSame( '1 category or tag', JobView::count_phrase( 0, 1 ) );
		$this->assertSame( '1 post', JobView::count_phrase( 1, 0 ) );
		$this->assertSame( '3 posts', JobView::count_phrase( 3, 0, array( 'page' => 2 ) ), 'Pages only when every post is a page.' );
		$this->assertSame( '2 categories and tags', JobView::count_phrase( 0, 2, array(), array( 'genre' => 2 ) ), 'Other taxonomies are not named.' );
	}

	public function test_a_run_stored_before_the_breakdown_still_reads_and_answers_its_schema(): void {
		global $wpdb;

		$id  = Ulid::generate()->to_string();
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Test fixture.
			( new JobsTable() )->name(),
			array(
				'job_id'      => $id,
				'status'      => 'done',
				'source'      => 'manual',
				'editions'    => '["de"]',
				'selection'   => '{"all":true}',
				'estimate'    => (string) wp_json_encode(
					array(
						'words'               => 793,
						'segments'            => 20,
						'cost'                => null,
						'unit'                => '',
						'paid'                => false,
						'kept'                => 0,
						'posts'               => 9,
						'terms'               => 13,
						'items'               => array(
							'total'             => 22,
							'create'            => 22,
							'update'            => 0,
							'skipped'           => 0,
							'failed'            => 0,
							'left_outdated'     => 0,
							'kept_for_decision' => 0,
						),
						'skipped_unsupported' => 0,
						'sentence'            => '9 posts and 13 terms, about 793 words.',
					)
				),
				'created_at'  => $now,
				'started_at'  => $now,
				'finished_at' => $now,
				'updated_at'  => $now,
			)
		);

		// The API checks the answer against its schema.
		$run = $this->job( $id );

		$this->assertSame( '9 posts and 13 categories and tags into German by hand', $run['title'] );
		$this->assertSame( array(), $run['estimate']['post_types'] );
		$this->assertSame( array(), $run['estimate']['taxonomies'] );
		$this->assertSame( 0, $run['estimate']['strings'] );
	}
}
