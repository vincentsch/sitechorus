<?php
/**
 * Runs that translate terms, alone and together with posts.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use RuntimeException;
use SiteChorus\Cli\TranslateCommand;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\TermCopier;
use SiteChorus\Content\WaitingTerms;
use SiteChorus\Jobs\JobService;
use SiteChorus\Security\Actor;
use SiteChorus\Sync\Sync;
use SiteChorus\Sync\TermParts;
use SiteChorus\Tests\Support\JobsTestCase;

final class TermRunsTest extends JobsTestCase {

	/**
	 * A category.
	 *
	 * @param string $name        Name.
	 * @param int    $parent_id   Parent.
	 * @param string $description Description.
	 * @return int
	 */
	private function category( string $name, int $parent_id = 0, string $description = '' ): int {
		return self::factory()->category->create(
			array(
				'name'        => $name,
				'parent'      => $parent_id,
				'description' => $description,
			)
		);
	}

	/**
	 * A blocks post in categories.
	 *
	 * @param list<int> $categories Categories.
	 * @param string    $title      Title.
	 * @return int
	 */
	private function post_in( array $categories, string $title = 'Watering tomatoes' ): int {
		$post = $this->format_post( 'blocks-post.html', $title );
		wp_set_post_categories( $post, $categories );

		return $post;
	}

	/**
	 * The German translation of a term, or null.
	 *
	 * @param int $term Term.
	 * @return int|null
	 */
	private function german( int $term ): ?int {
		return ( new TermParts() )->member_for( $term, 'de' )?->ref->id;
	}

	/**
	 * The German translation of a post.
	 *
	 * @param int $post Post.
	 * @return int
	 */
	private function german_post( int $post ): int {
		$member = ( new Sync() )->member_for( $post, 'de' );
		$this->assertNotNull( $member, 'The post has a German translation.' );

		return $member->ref->id;
	}

	/**
	 * A run request with WordPress AI into German.
	 *
	 * @param array<string,mixed> $selection Selection.
	 * @return array<string,mixed>
	 */
	private static function body( array $selection ): array {
		return array(
			'selection' => $selection,
			'editions'  => array( 'de' ),
			'source'    => 'wordpress-ai',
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
	 * The status of each item.
	 *
	 * @param array<string,mixed> $job Run.
	 * @return list<string>
	 */
	private static function statuses( array $job ): array {
		return array_column( $job['items'], 'status' );
	}

	public function test_a_run_of_everything_missing_creates_the_categories_first_and_the_posts_carry_them(): void {
		$garden   = $this->category( 'Garden', 0, 'Beds and paths.' );
		$tomatoes = $this->category( 'Tomatoes', $garden );
		$post     = $this->post_in( array( $tomatoes ) );
		$body     = self::body(
			array(
				'filter' => array(
					'edition' => 'de',
					'status'  => 'missing',
				),
			)
		);

		$estimate = $this->estimate( $body )['estimate'];
		$this->assertGreaterThanOrEqual( 2, $estimate['terms'] );
		$this->assertGreaterThanOrEqual( 1, $estimate['posts'] );
		$this->assertSame( 0, $estimate['skipped_unsupported'] );
		$this->assertMatchesRegularExpression( '/^1 post and \d+ categories, about \d+ words\. Runs with your key/', $estimate['sentence'], 'Categories are named as such, never as terms.' );
		$this->assertSame( array( 'category' => $estimate['terms'] ), $estimate['taxonomies'] );

		$job   = $this->job( (string) $this->start_confirmed( $body )['job']['id'] );
		$kinds = array_column( array_column( $job['items'], 'object' ), 'kind' );
		$order = array_map( static fn ( array $item ): string => $item['object']['kind'] . ':' . $item['object']['id'], $job['items'] );

		$this->assertSame( $estimate['words'], array_sum( array_column( $job['items'], 'words' ) ), 'The estimate counts the words of the terms\' parts too.' );
		$this->assertLessThan( array_search( 'post', $kinds, true ), max( array_keys( $kinds, 'term', true ) ), 'Every term comes before every post.' );
		$this->assertLessThan( array_search( 'term:' . $tomatoes, $order, true ), array_search( 'term:' . $garden, $order, true ), 'Parents come before their children.' );

		$garden_item = $job['items'][ array_search( 'term:' . $garden, $order, true ) ];
		$this->assertNull( $garden_item['post'] );
		$this->assertSame( 'Garden', $garden_item['title'] );
		$this->assertSame( 'create', $garden_item['action'] );
		$this->assertGreaterThan( 0, $garden_item['words'] );

		$job = $this->work( (string) $job['id'] );
		$this->assertSame( 'done', $job['status'] );
		$this->assertSame( array( 'done' ), array_values( array_unique( self::statuses( $job ) ) ), (string) wp_json_encode( $job['items'] ) );

		$de_garden   = (int) $this->german( $garden );
		$de_tomatoes = (int) $this->german( $tomatoes );
		$this->assertSame( 'DE Garden', get_term( $de_garden )->name );
		$this->assertSame( $de_garden, get_term( $de_tomatoes )->parent, 'The child sits under the parent\'s translation.' );
		$this->assertSame( 'machine:wordpress-ai', get_term_meta( $de_garden, GroupMeta::ORIGIN, true ) );
		$this->assertSame( $garden_item['id'], get_term_meta( $de_garden, TermCopier::RECEIPT, true ), 'The new term carries its receipt.' );
		$this->assertSame( $de_garden, $job['items'][ array_search( 'term:' . $garden, $order, true ) ]['translation'] );

		$this->assertSame( array( $de_tomatoes ), wp_get_post_categories( $this->german_post( $post ) ), 'The German post carries the German category.' );
		$prompts = array_column( $this->ai->calls, 'prompt' );
		$called  = static function ( string $text ) use ( $prompts ): int {
			foreach ( $prompts as $index => $prompt ) {
				if ( str_contains( $prompt, $text ) ) {
					return $index;
				}
			}

			return -1;
		};
		$this->assertGreaterThanOrEqual( 0, $called( '"Garden"' ) );
		$this->assertLessThan( $called( '"Tomatoes"' ), $called( '"Garden"' ), 'The parent was translated before its child.' );
		$this->assertLessThan( $called( 'Watering tomatoes' ), $called( '"Tomatoes"' ), 'The terms were translated before the post.' );

		// A second run leaves the existing German category alone.
		$again = $this->start_confirmed( self::body( self::objects( array( array( 'term', $garden ) ) ) ) );
		$item  = $this->job( (string) $again['job']['id'] )['items'][0];

		$this->assertSame( 'skipped', $item['status'] );
		$this->assertSame( 'sitechorus_term_not_updated', $item['error']['code'] );
		$this->assertSame( 'Terms are not updated by runs. Edit the German category directly.', $item['note'] );
		$this->assertSame( $de_garden, $item['translation'] );
		$this->assertSame( "/content/term/{$garden}/translations/de/segments", $item['error']['next_step']['api']['path'] );
		$this->assertSame( 'DE Garden', get_term( $de_garden )->name, 'Nothing was changed.' );
	}

	public function test_a_post_and_a_term_with_the_same_id_make_two_items(): void {
		$shared = 0;

		for ( $attempt = 1; $attempt <= 20 && 0 === $shared; $attempt++ ) {
			$term   = $this->category( 'Shared ' . $attempt );
			$post   = wp_insert_post(
				array(
					'import_id'    => $term,
					'post_title'   => 'Shared post',
					'post_status'  => 'publish',
					'post_content' => "<!-- wp:paragraph -->\n<p>Water the beds in the morning.</p>\n<!-- /wp:paragraph -->",
				)
			);
			$shared = $post === $term ? $term : 0;
		}

		$this->assertGreaterThan( 0, $shared, 'A post and a term share an ID.' );

		$body     = self::body( self::objects( array( array( 'post', $shared ), array( 'term', $shared ) ) ) );
		$estimate = $this->estimate( $body )['estimate'];

		$this->assertSame( 2, $estimate['items']['total'] );
		$this->assertSame( 2, $estimate['items']['create'] );
		$this->assertSame( 1, $estimate['posts'] );
		$this->assertSame( 1, $estimate['terms'] );
		$this->assertStringStartsWith( '1 post and 1 category', $estimate['sentence'] );

		$job = $this->work( (string) $this->start_confirmed( $body )['job']['id'] );

		$this->assertSame( array( 'done', 'done' ), self::statuses( $job ) );
		$this->assertSame(
			array(
				'kind' => 'term',
				'id'   => $shared,
			),
			$job['items'][0]['object'],
			'The term runs first.'
		);
		$this->assertNull( $job['items'][0]['post'] );
		$this->assertSame( $shared, $job['items'][1]['post'] );
		$this->assertSame( 'post', $job['items'][1]['object']['kind'] );
		$this->assertSame( 'Shared post', $job['items'][1]['title'] );
		$this->assertStringStartsWith( '1 post and 1 category into German', $job['title'] );
		$this->assertSame( (int) $this->german( $shared ), $job['items'][0]['translation'] );
		$this->assertSame( $this->german_post( $shared ), $job['items'][1]['translation'] );
	}

	public function test_an_interrupted_run_marks_a_created_term_done_from_its_receipt(): void {
		$garden = $this->category( 'Garden' );
		$job_id = (string) $this->start_confirmed( self::body( self::objects( array( array( 'term', $garden ) ) ) ) )['job']['id'];

		// The process dies right after the new term was linked and its receipt stored.
		$crash = static function ( $meta_id, $object_id, $meta_key ): void {
			unset( $meta_id, $object_id );

			if ( TermCopier::RECEIPT === $meta_key ) {
				throw new RuntimeException( 'The process died after linking.' );
			}
		};
		add_action( 'added_term_meta', $crash, 10, 3 );

		try {
			$this->action( $job_id );
			$this->fail( 'The run should have died.' );
		} catch ( RuntimeException $error ) {
			$this->assertSame( 'The process died after linking.', $error->getMessage() );
		} finally {
			remove_action( 'added_term_meta', $crash, 10 );
		}

		$item = $this->job( $job_id )['items'][0];
		$this->assertSame( 'running', $item['status'] );

		$created = TermCopier::find_by_receipt( 'category', (string) $item['id'] );
		$this->assertNotNull( $created );

		$job = $this->work( $job_id );

		$this->assertSame( 'done', $job['status'] );
		$this->assertSame( 'done', $job['items'][0]['status'] );
		$this->assertSame( $created, $job['items'][0]['translation'] );
		$this->assertSame( 'Created before the run was interrupted.', $job['items'][0]['note'] );
		$this->assertCount( 1, $this->ai->calls, 'Nothing was sent twice.' );

		global $wpdb;
		$this->assertSame( '1', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE name = %s', $wpdb->terms, 'DE Garden' ) ), 'Nothing was created twice.' );
	}

	public function test_an_interrupted_term_applies_the_received_texts_without_paying_again(): void {
		$garden = $this->category( 'Garden' );
		$job_id = (string) $this->start_confirmed( self::body( self::objects( array( array( 'term', $garden ) ) ) ) )['job']['id'];

		// The process dies when the term is about to be created, after the texts arrived.
		$crash = static function (): void {
			throw new RuntimeException( 'The process died while saving.' );
		};
		add_action( 'pre_insert_term', $crash, 1 );

		try {
			$this->action( $job_id );
			$this->fail( 'The save should have died.' );
		} catch ( RuntimeException $error ) {
			unset( $error );
		} finally {
			remove_action( 'pre_insert_term', $crash, 1 );
		}

		$this->assertNull( $this->german( $garden ) );

		$job = $this->work( $job_id );

		$this->assertSame( 'done', $job['items'][0]['status'], (string) wp_json_encode( $job['items'][0] ) );
		$this->assertCount( 1, $this->ai->calls, 'The received texts were applied without asking again.' );
		$this->assertSame( 'DE Garden', get_term( (int) $this->german( $garden ) )->name );
	}

	public function test_a_crash_while_a_term_is_sent_fails_it_as_unclear(): void {
		$garden = $this->category( 'Garden' );
		$job_id = (string) $this->start_confirmed( self::body( self::objects( array( array( 'term', $garden ) ) ) ) )['job']['id'];

		$this->ai->queue = array( 'crash' );

		try {
			$this->action( $job_id );
			$this->fail( 'The call should have died.' );
		} catch ( RuntimeException $error ) {
			unset( $error );
		}

		$job = $this->work( $job_id );

		$this->assertSame( 'failed', $job['items'][0]['status'] );
		$this->assertSame( 'sitechorus_outcome_unclear', $job['items'][0]['error']['code'] );
		$this->assertCount( 1, $this->ai->calls );
		$this->assertNull( $this->german( $garden ) );
	}

	public function test_a_term_waiting_for_its_retry_time_finishes_before_the_posts_start(): void {
		$garden = $this->category( 'Garden' );
		$post   = $this->post_in( array( $garden ) );
		$job_id = (string) $this->start_confirmed( self::body( self::objects( array( array( 'post', $post ), array( 'term', $garden ) ) ) ) )['job']['id'];

		// The term's call is slowed down: it waits for its retry time.
		$this->ai->queue = array( 'rate_limit' );
		$this->action( $job_id );

		$job = $this->job( $job_id );
		$this->assertSame( array( 'waiting', 'waiting' ), self::statuses( $job ) );
		$this->assertSame( 'term', $job['items'][0]['object']['kind'] );
		$this->assertCount( 1, $this->ai->calls, 'The post did not start.' );

		// Before the retry time, an action starts nothing.
		$this->action( $job_id );
		$this->assertCount( 1, $this->ai->calls );
		$this->assertSame( array( 'waiting', 'waiting' ), self::statuses( $this->job( $job_id ) ) );
		$this->assertNotFalse( as_next_scheduled_action( 'sitechorus_run_job', array( $job_id ), 'sitechorus' ) );

		$job = $this->work( $job_id );

		$this->assertSame( array( 'done', 'done' ), self::statuses( $job ) );
		$this->assertStringContainsString( '"Garden"', $this->ai->calls[1]['prompt'], 'The term was retried before the post was sent.' );
		$this->assertSame( array( (int) $this->german( $garden ) ), wp_get_post_categories( $this->german_post( $post ) ) );
	}

	public function test_a_failed_term_leaves_the_posts_created_without_it_and_says_so(): void {
		$garden   = $this->category( 'Garden' );
		$tomatoes = $this->category( 'Tomatoes', $garden );
		$post     = $this->post_in( array( $garden, $tomatoes ) );
		$job_id   = (string) $this->start_confirmed( self::body( self::objects( array( array( 'post', $post ), array( 'term', $tomatoes ), array( 'term', $garden ) ) ) ) )['job']['id'];

		$this->assertSame(
			array( 'term:' . $garden, 'term:' . $tomatoes, 'post:' . $post ),
			array_map( static fn ( array $item ): string => $item['object']['kind'] . ':' . $item['object']['id'], $this->job( $job_id )['items'] ),
			'Terms by depth, then posts.'
		);

		$this->ai->queue = array( 'http_error' );
		$job             = $this->work( $job_id );

		$this->assertSame( 'done', $job['status'] );
		$this->assertSame( array( 'failed', 'done', 'done' ), self::statuses( $job ) );
		$this->assertNull( $this->german( $garden ) );

		$de_tomatoes = (int) $this->german( $tomatoes );
		$this->assertSame( 0, get_term( $de_tomatoes )->parent );
		$this->assertStringContainsString( 'Its parent category has no German version yet, so it was created at the top level.', (string) $job['items'][1]['note'] );

		$this->assertSame( array( $de_tomatoes ), wp_get_post_categories( $this->german_post( $post ) ) );
		$this->assertSame( 'Translated and published. The category Garden has no German version yet. The post gets it as soon as it has one.', $job['items'][2]['note'] );

		// A retry takes exactly the failed term, with its kind.
		$retry = $this->estimate( array( 'selection' => array( 'job_items_failed_of' => $job_id ) ) )['estimate'];
		$this->assertSame( 1, $retry['items']['total'] );
		$this->assertSame( 1, $retry['terms'] );
		$this->assertSame( 0, $retry['posts'] );

		$again = $this->work( (string) $this->start_confirmed( array( 'selection' => array( 'job_items_failed_of' => $job_id ) ) )['job']['id'] );
		$this->assertSame(
			array(
				'kind' => 'term',
				'id'   => $garden,
			),
			$again['items'][0]['object']
		);
		$this->assertSame( 'done', $again['items'][0]['status'] );
		$this->assertSame( 'DE Garden', get_term( (int) $this->german( $garden ) )->name );

		// The post translated without it gets it now.
		$this->assertSame( 'Translated. Added it to 1 German post that was waiting for it.', $again['items'][0]['note'] );
		$this->assertEqualsCanonicalizing( array( $de_tomatoes, (int) $this->german( $garden ) ), wp_get_post_categories( $this->german_post( $post ) ) );
	}

	public function test_posts_translated_before_their_categories_and_tags_get_them_when_the_terms_are_translated(): void {
		$garden  = $this->category( 'Garden' );
		$beds    = $this->category( 'Beds' );
		$compost = self::factory()->tag->create( array( 'name' => 'Compost' ) );
		$default = (int) get_option( 'default_category' );
		$first   = $this->post_in( array( $garden ), 'Watering tomatoes' );
		$second  = $this->post_in( array( $garden, $beds ), 'Raised beds' );
		$third   = $this->post_in( array( $default ), 'Notes' );
		wp_set_post_terms( $second, array( $compost ), 'post_tag' );

		// The posts first, by ID, as batches of post IDs translate them.
		$posts = $this->work( (string) $this->start_confirmed( self::body( array( 'ids' => array( $first, $second, $third ) ) ) )['job']['id'] );
		$notes = array_column( $posts['items'], 'note', 'post' );

		$this->assertSame( array( 'done' ), array_values( array_unique( self::statuses( $posts ) ) ) );
		$this->assertSame( 'Translated and published. The category Garden has no German version yet. The post gets it as soon as it has one.', $notes[ $first ] );
		$this->assertSame( 'Translated and published. The categories Beds and Garden and the tag Compost have no German version yet. The post gets them as soon as they have one.', $notes[ $second ] );

		$de_first  = $this->german_post( $first );
		$de_second = $this->german_post( $second );
		$de_third  = $this->german_post( $third );

		foreach ( array( $de_first, $de_second, $de_third ) as $translation ) {
			$this->assertSame( array( $default ), wp_get_post_categories( $translation ), 'Until then WordPress puts each translation into the default category of the main language.' );
		}

		// Then the categories and tags.
		$terms = $this->work( (string) $this->start_confirmed( self::body( self::objects( array( array( 'term', $garden ), array( 'term', $beds ), array( 'term', $compost ), array( 'term', $default ) ) ) ) )['job']['id'] );
		$by_id = array();

		foreach ( $terms['items'] as $item ) {
			$by_id[ (int) $item['object']['id'] ] = $item;
		}

		$this->assertSame( array( 'done' ), array_values( array_unique( self::statuses( $terms ) ) ), (string) wp_json_encode( $terms['items'] ) );

		$de_garden  = (int) $this->german( $garden );
		$de_beds    = (int) $this->german( $beds );
		$de_compost = (int) $this->german( $compost );
		$de_default = (int) $this->german( $default );

		$this->assertEqualsCanonicalizing( array( $de_garden ), wp_get_post_categories( $de_first ) );
		$this->assertEqualsCanonicalizing( array( $de_garden, $de_beds ), wp_get_post_categories( $de_second ) );
		$this->assertSame( array( $de_compost ), wp_get_post_terms( $de_second, 'post_tag', array( 'fields' => 'ids' ) ) );
		$this->assertSame( array( $de_default ), wp_get_post_categories( $de_third ), 'The default category\'s German version replaces it.' );
		$this->assertSame( 0, get_term( $default )->count - 1, 'No German post keeps the default category of the main language: only the original of the third post is in it.' );

		$this->assertSame( 2, get_term( $de_garden )->count );
		$this->assertSame( 1, get_term( $de_beds )->count );
		$this->assertSame( 1, get_term( $de_compost )->count );
		$this->assertSame( 1, get_term( $de_default )->count );

		$this->assertSame( 'Translated. Added it to 2 German posts that were waiting for it.', $by_id[ $garden ]['note'] );
		$this->assertSame( 'Translated. Added it to 1 German post that was waiting for it.', $by_id[ $beds ]['note'] );
		$this->assertSame( 'Translated. Added it to 1 German post that was waiting for it.', $by_id[ $compost ]['note'] );
		$this->assertSame( array(), get_post_meta( $de_second, WaitingTerms::META, false ), 'Nothing waits any more.' );
	}

	public function test_posts_of_a_hidden_language_get_its_categories_and_tags_from_runs_the_queue_works_through_without_a_user(): void {
		// A hidden language, and runs worked through as Action Scheduler's async request does: no logged-in user, neither WP-Cron nor WP-CLI.
		$this->add_edition( 'fr', 'French', false );
		$garden  = $this->category( 'Garden' );
		$compost = self::factory()->tag->create( array( 'name' => 'Compost' ) );
		$default = (int) get_option( 'default_category' );
		$first   = $this->post_in( array( $garden ), 'Watering tomatoes' );
		wp_set_post_terms( $first, array( $compost ), 'post_tag' );
		$french = static fn ( array $selection ): array => array(
			'selection' => $selection,
			'editions'  => array( 'fr' ),
			'source'    => 'wordpress-ai',
		);

		// The post first: it waits for its category and tag.
		$posts = $this->work_unattended( (string) $this->start_confirmed( $french( array( 'ids' => array( $first ) ) ) )['job']['id'] );
		$this->assertSame( array( 'done' ), array_values( array_unique( self::statuses( $posts ) ) ), (string) wp_json_encode( $posts['items'] ) );
		$fr_first = (int) ( new Sync() )->member_for( $first, 'fr' )?->ref->id;
		$this->assertSame( array( $default ), wp_get_post_categories( $fr_first ), 'Until then WordPress puts it into the default category of the main language.' );
		$this->assertCount( 2, get_post_meta( $fr_first, WaitingTerms::META, false ) );

		// Then the category and the tag.
		$terms = $this->work_unattended( (string) $this->start_confirmed( $french( self::objects( array( array( 'term', $garden ), array( 'term', $compost ) ) ) ) )['job']['id'] );
		$this->assertSame( array( 'done' ), array_values( array_unique( self::statuses( $terms ) ) ), (string) wp_json_encode( $terms['items'] ) );
		$fr_garden  = (int) ( new TermParts() )->member_for( $garden, 'fr' )?->ref->id;
		$fr_compost = (int) ( new TermParts() )->member_for( $compost, 'fr' )?->ref->id;

		$this->assertSame( array( $fr_garden ), wp_get_post_categories( $fr_first ), 'The French category takes the place of the stand-in.' );
		$this->assertSame( array( $fr_compost ), wp_get_post_terms( $fr_first, 'post_tag', array( 'fields' => 'ids' ) ) );
		$this->assertSame( array(), get_post_meta( $fr_first, WaitingTerms::META, false ) );
		$this->assertSame( array( 'Translated. Added it to 1 French post that was waiting for it.' ), array_values( array_unique( array_column( $terms['items'], 'note' ) ) ) );
		$this->assertSame( 1, get_term( $fr_garden )->count );

		// A post translated once the terms have their French versions carries them at once.
		$second = $this->post_in( array( $garden ), 'Raised beds' );
		$this->work_unattended( (string) $this->start_confirmed( $french( array( 'ids' => array( $second ) ) ) )['job']['id'] );
		$this->assertSame( array( $fr_garden ), wp_get_post_categories( (int) ( new Sync() )->member_for( $second, 'fr' )?->ref->id ) );
	}

	public function test_selections_of_terms_by_filter_and_all(): void {
		$garden = $this->category( 'Garden' );
		$post   = $this->post_in( array( $garden ) );

		$terms = $this->estimate(
			self::body(
				array(
					'filter' => array(
						'kind'    => 'term',
						'edition' => 'de',
						'status'  => 'missing',
					),
				)
			)
		)['estimate'];
		$this->assertSame( 0, $terms['posts'] );
		$this->assertGreaterThanOrEqual( 1, $terms['terms'] );

		$posts = $this->estimate(
			self::body(
				array(
					'filter' => array(
						'kind'    => 'post',
						'edition' => 'de',
						'status'  => 'missing',
					),
				)
			)
		)['estimate'];
		$this->assertSame( 0, $posts['terms'] );
		$this->assertGreaterThanOrEqual( 1, $posts['posts'] );

		$all = $this->estimate( self::body( array( 'all' => true ) ) )['estimate'];
		$this->assertSame( $terms['terms'], $all['terms'], 'Everything includes the terms of translated taxonomies.' );
		$this->assertSame( $posts['posts'], $all['posts'] );
		$this->assertGreaterThan( 0, $post );

		foreach (
			array(
				array( 'objects' => array() ),
				array(
					'objects' => array(
						array(
							'kind' => 'comment',
							'id'   => 3,
						),
					),
				),
				array( 'objects' => array( array( 'kind' => 'term' ) ) ),
				array(
					'objects' => array(
						array(
							'kind' => 'term',
							'id'   => $garden,
						),
					),
					'ids'     => array( $post ),
				),
			) as $selection
		) {
			$this->assert_error( $this->api( 'POST', '/jobs/estimate', array(), self::body( $selection ) ), 400, 'sitechorus_invalid_selection' );
		}
	}

	public function test_a_term_is_translated_as_a_one_term_run_over_the_api(): void {
		$garden = $this->category( 'Garden', 0, 'Beds and paths.' );
		$route  = "/content/term/{$garden}/translations";
		$body   = array(
			'edition' => 'de',
			'method'  => 'translate',
			'source'  => 'wordpress-ai',
		);

		$this->assert_error( $this->api( 'POST', $route, array(), array_diff_key( $body, array( 'source' => true ) ) ), 400, 'sitechorus_invalid_parameter' );
		$this->assert_error( $this->api( 'POST', $route, array(), $body ), 409, 'sitechorus_estimate_required' );

		$dry = $this->data( $this->api( 'POST', $route, array(), $body + array( 'dry_run' => true ) ) );
		$this->assertNull( $dry['job'] );
		$this->assertSame( 1, $dry['estimate']['terms'] );
		$this->assertSame( 0, $dry['estimate']['posts'] );
		$this->assertSame( 3, $dry['estimate']['segments'], 'Name, slug and description.' );

		$started = $this->api( 'POST', $route, array(), $body + array( 'confirm_estimate' => $dry['estimate']['id'] ) );
		$this->assertSame( 202, $started->get_status(), (string) wp_json_encode( $started->get_data() ) );
		$this->assertSame( '"Garden" into German with WordPress AI', $this->data( $started )['job']['title'], 'A run of one term is titled by its name.' );

		$job = $this->work( (string) $this->data( $started )['job']['id'] );
		$this->assertSame( 'done', $job['items'][0]['status'] );
		$this->assertSame( 'DE Beds and paths.', get_term( (int) $this->german( $garden ) )->description );

		$taken = $this->assert_error( $this->api( 'POST', $route, array(), $body + array( 'dry_run' => true ) ), 409, 'sitechorus_term_not_updated' );
		$this->assertSame( 'Terms are not updated by runs. Edit the German category directly.', $taken['message'] );
	}

	public function test_a_term_is_copied_by_hand_in_a_manual_run(): void {
		$garden   = $this->category( 'Garden' );
		$tomatoes = $this->category( 'Tomatoes', $garden );
		$started  = $this->api( 'POST', '/jobs', array(), array( 'source' => 'manual' ) + self::body( self::objects( array( array( 'term', $tomatoes ) ) ) ) );
		$this->assertSame( 202, $started->get_status(), (string) wp_json_encode( $started->get_data() ) );

		$job  = $this->work( (string) $this->data( $started )['job']['id'] );
		$item = $job['items'][0];
		$copy = (int) $this->german( $tomatoes );

		$this->assertSame( 'done', $item['status'] );
		$this->assertSame( $copy, $item['translation'] );
		$this->assertSame( 'Tomatoes', get_term( $copy )->name );
		$this->assertSame( GroupMeta::ORIGIN_HUMAN, get_term_meta( $copy, GroupMeta::ORIGIN, true ) );
		$this->assertSame( $item['id'], get_term_meta( $copy, TermCopier::RECEIPT, true ) );
		$this->assertStringContainsString( 'created at the top level', (string) $item['note'] );
		$this->assertSame( array(), $this->ai->calls, 'Nothing is sent anywhere.' );
	}

	public function test_wp_cli_translates_terms_by_id_and_jobs_show_prints_the_kind(): void {
		$garden   = $this->category( 'Garden' );
		$requests = TranslateCommand::requests( array( $garden ), 'term', array( 'de' ), 'wordpress-ai', '', 'publish' );

		$this->assertCount( 1, $requests );
		$this->assertSame( self::objects( array( array( 'term', $garden ) ) ), json_decode( (string) wp_json_encode( $requests[0]( null )->selection->to_array() ), true ) );

		$service = new JobService();
		$dry     = $service->start( Actor::command_line(), $requests[0]( null ), true );
		$started = $service->start( Actor::command_line(), $requests[0]( (string) $dry['estimate']['id'] ), false );
		$this->work( (string) $started['job']['id'] );

		$shown = $service->get( Actor::command_line(), (string) $started['job']['id'] );
		$this->assertSame(
			array(
				'kind' => 'term',
				'id'   => $garden,
			),
			$shown['items'][0]['object']
		);
		$this->assertSame( 'done', $shown['items'][0]['status'] );

		// Without IDs, missing translations include terms unless --kind narrows them.
		$both = TranslateCommand::requests( array(), '', array( 'de' ), 'wordpress-ai', 'missing', null );
		$this->assertSame(
			array(
				'edition' => 'de',
				'status'  => 'missing',
			),
			$both[0]( null )->selection->filter
		);
		$only = TranslateCommand::requests( array(), 'term', array( 'de' ), 'wordpress-ai', 'missing', null );
		$this->assertSame( 'term', $only[0]( null )->selection->filter['kind'] );
	}

	public function test_a_run_whose_created_term_was_deleted_still_shows(): void {
		$garden = $this->category( 'Garden' );
		$job_id = (string) $this->start_confirmed( self::body( self::objects( array( array( 'term', $garden ) ) ) ) )['job']['id'];
		$this->work( $job_id );

		$created = (int) $this->german( $garden );
		wp_delete_term( $created, 'category' );
		wp_delete_term( $garden, 'category' );

		$item = $this->job( $job_id )['items'][0];
		$this->assertSame( $created, $item['translation'] );
		$this->assertNull( $item['title'], 'A term that is gone has no name to show.' );
		$this->assertSame( 'term', $item['object']['kind'] );
	}
}
