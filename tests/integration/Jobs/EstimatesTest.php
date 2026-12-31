<?php
/**
 * Estimates and their confirmation.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Admin\Labels;
use SiteChorus\Auth\TokenIssuer;
use SiteChorus\Security\Actor;
use SiteChorus\Sources\WordPressAiSource;
use SiteChorus\Tests\Support\JobsTestCase;
use SiteChorus\Tests\Support\RenamedSource;

final class EstimatesTest extends JobsTestCase {

	/**
	 * A blocks post to translate.
	 *
	 * @var int
	 */
	private int $post;

	public function set_up(): void {
		parent::set_up();

		$this->post = $this->format_post( 'blocks-post.html' );
	}

	/**
	 * The body of a run with WordPress AI.
	 *
	 * @param array<string,mixed> $more More fields.
	 * @return array<string,mixed>
	 */
	private function body( array $more = array() ): array {
		return $more + array(
			'selection' => array( 'ids' => array( $this->post ) ),
			'editions'  => array( 'de' ),
			'source'    => 'wordpress-ai',
		);
	}

	/**
	 * Rows of the jobs table by status.
	 *
	 * @return array<string,int>
	 */
	private function job_rows(): array {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS n FROM %i GROUP BY status', $wpdb->prefix . 'sitechorus_jobs' ), ARRAY_A );

		return array_map( 'intval', array_column( $rows, 'n', 'status' ) );
	}

	/**
	 * A German translation linked by hand: published and Not checked yet.
	 *
	 * @param int    $source Original.
	 * @param string $title  Title.
	 * @return int
	 */
	private function linked_translation( int $source, string $title ): int {
		$target = \SiteChorus\Editions\EditionContext::creating_in(
			'de',
			fn () => self::factory()->post->create(
				array(
					'post_title'  => $title,
					'post_status' => 'publish',
				)
			)
		);

		( new \SiteChorus\Content\TranslationGroups() )->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $source ),
				array( 'id' => $target ),
			)
		);

		return $target;
	}

	/**
	 * Posts written in German, which a run into German leaves out.
	 *
	 * @param int $count How many.
	 * @return list<int>
	 */
	private function german_posts( int $count ): array {
		$ids = array();

		for ( $index = 1; $index <= $count; $index++ ) {
			$ids[] = \SiteChorus\Editions\EditionContext::creating_in( 'de', fn () => self::factory()->post->create( array( 'post_title' => 'Gartennotiz ' . $index ) ) );
		}

		return $ids;
	}

	/**
	 * A published site part, such as a synced pattern or a navigation menu.
	 *
	 * @param string $type    Post type.
	 * @param string $title   Title.
	 * @param string $content Content.
	 * @return int
	 */
	private function site_part( string $type, string $title, string $content ): int {
		$id = wp_insert_post(
			array(
				'post_type'    => $type,
				'post_title'   => $title,
				'post_status'  => 'publish',
				'post_content' => $content,
			),
			true
		);
		$this->assertIsInt( $id );

		return $id;
	}

	/**
	 * What `GET /coverage` counts in one edition, pages, posts and terms together.
	 *
	 * @param string $edition Edition.
	 * @param string $field   `words_to_translate` or `words_outdated`.
	 * @return int
	 */
	private function coverage_words( string $edition, string $field = 'words_to_translate' ): int {
		$words = 0;

		foreach ( $this->data( $this->api( 'GET', '/coverage' ) )['items'] as $row ) {
			$words += $edition === $row['edition'] ? (int) $row[ $field ] : 0;
		}

		return $words;
	}

	public function test_an_estimate_says_what_it_counts_that_coverage_leaves_out(): void {
		$this->add_edition( 'fr', 'French', false );
		$privacy = $this->format_post( 'classic-page.html', 'Privacy Policy', 'page' );
		wp_update_post(
			array(
				'ID'          => $privacy,
				'post_status' => 'draft',
			)
		);
		$this->site_part( 'wp_block', 'Garden rule', "<!-- wp:paragraph -->\n<p>Water the soil, not the plant.</p>\n<!-- /wp:paragraph -->" );
		$this->site_part( 'wp_navigation', 'Main menu', '<!-- wp:navigation-link {"label":"Shop","url":"/shop/"} /-->' );
		$french = array(
			'editions' => array( 'fr' ),
			'source'   => 'wordpress-ai',
		);

		// Everything into French, where nothing is outdated: what coverage counts, plus the site parts and the draft.
		$all     = $this->estimate( array( 'selection' => array( 'all' => true ) ) + $french );
		$outside = $all['estimate']['outside_coverage'];
		$this->assertSame( 2, $outside['site_parts'] );
		$this->assertSame( 1, $outside['unpublished'] );
		$this->assertGreaterThan( 0, $outside['words'] );
		$this->assertSame( $all['estimate']['words'], $this->coverage_words( 'fr' ) + $outside['words'], 'Both count words the same way.' );
		$this->assertSame( sprintf( 'Of these, %s are in 2 site parts and 1 unpublished original, which the coverage counts leave out.', Labels::about_words( $outside['words'] ) ), $outside['sentence'] );
		$this->assertSame( array( $all['estimate']['sentence'], $outside['sentence'] ), array_slice( $all['summary'], 0, 2 ), 'The dry run says it right after the estimate.' );

		// The draft alone.
		$draft = $this->estimate( array( 'selection' => array( 'ids' => array( $privacy ) ) ) + $french )['estimate'];
		$this->assertSame(
			array(
				'site_parts'  => 0,
				'unpublished' => 1,
				'images'      => 0,
				'words'       => $draft['words'],
				'sentence'    => sprintf( 'Of these, %s are in 1 unpublished original, which the coverage counts leave out.', Labels::about_words( $draft['words'] ) ),
			),
			$draft['outside_coverage']
		);

		// A filter that names a site part type.
		$menus = $this->estimate(
			array(
				'selection' => array(
					'filter' => array(
						'edition'   => 'fr',
						'status'    => 'missing',
						'post_type' => 'wp_navigation',
					),
				),
			) + $french
		)['estimate'];
		$this->assertSame(
			array(
				'site_parts'  => 1,
				'unpublished' => 0,
				'images'      => 0,
				'words'       => $menus['words'],
				'sentence'    => sprintf( 'Of these, %s are in 1 site part, such as templates and menus, which the coverage counts leave out.', Labels::about_words( $menus['words'] ) ),
			),
			$menus['outside_coverage']
		);

		// Everything missing, as a filter: neither, so exactly what coverage counts, and the summary adds nothing.
		$missing = $this->estimate(
			array(
				'selection' => array(
					'filter' => array(
						'edition' => 'fr',
						'status'  => 'missing',
					),
				),
			) + $french
		);
		$this->assertSame(
			array(
				'site_parts'  => 0,
				'unpublished' => 0,
				'images'      => 0,
				'words'       => 0,
				'sentence'    => null,
			),
			$missing['estimate']['outside_coverage']
		);
		$this->assertSame( $this->coverage_words( 'fr' ), $missing['estimate']['words'] );
		$this->assertSame( 1, $missing['estimate']['unpublished_left_out'] );
		$this->assertStringNotContainsString( 'coverage counts', implode( ' ', $missing['summary'] ) );

		// The estimate route of the command line's dry run, the stored estimate and the run carry it too.
		$this->assertSame( $outside, $this->data( $this->api( 'POST', '/jobs/estimate', array(), array( 'selection' => array( 'all' => true ) ) + $french ) )['outside_coverage'] );
		$this->assertSame( $outside, $this->data( $this->api( 'GET', '/jobs/' . $all['estimate']['id'] ) )['estimate']['outside_coverage'] );
		$started = $this->api( 'POST', '/jobs', array(), array( 'selection' => array( 'all' => true ) ) + $french + array( 'confirm_estimate' => $all['estimate']['id'] ) );
		$this->assertSame( 202, $started->get_status(), (string) wp_json_encode( $started->get_data() ) );
		$this->assertSame( $outside, $this->data( $started )['estimate']['outside_coverage'] );
		$this->assertSame( $outside, $this->job( (string) $this->data( $started )['job']['id'] )['estimate']['outside_coverage'] );
	}

	public function test_an_update_counts_the_words_coverage_counts_as_outdated_and_older_estimates_read_null(): void {
		$this->work( $this->start_ai( array( $this->post ) ) );
		$this->edit( $this->post, array( 'Patience' => 'Lots of patience' ) );

		$update = $this->estimate( $this->body() );
		$this->assertSame( 1, $update['estimate']['items']['update'] );
		$this->assertGreaterThan( 0, $update['estimate']['words'] );
		$this->assertSame( $this->coverage_words( 'de', 'words_outdated' ), $update['estimate']['words'], 'An update sends the words coverage counts as outdated.' );
		$this->assertNull( $update['estimate']['outside_coverage']['sentence'] );

		// An estimate stored before these fields existed reads null.
		$id    = (string) $update['estimate']['id'];
		$older = ( new \SiteChorus\Storage\JobsTable() )->find( $id )->estimate;
		unset( $older['outside_coverage'], $older['reused'] );
		( new \SiteChorus\Storage\JobsTable() )->update( $id, array( 'estimate' => $older ) );

		$stored = $this->data( $this->api( 'GET', '/jobs/' . $id ) )['estimate'];

		foreach ( array( 'outside_coverage', 'reused' ) as $field ) {
			$this->assertArrayHasKey( $field, $stored );
			$this->assertNull( $stored[ $field ] );
		}

		$this->assertSame( array( 'left_out', 'left_out_more', 'outside_coverage', 'reused', 'sentence' ), array_slice( array_keys( $stored ), array_search( 'left_out', array_keys( $stored ), true ), 5 ) );
		$this->assertSame( array_keys( $update['estimate'] ), array_keys( $stored ), 'Every field at its place.' );
	}

	public function test_an_estimate_names_the_items_it_leaves_out_failed_ones_first(): void {
		$german  = $this->german_posts( 1 )[0];
		$privacy = $this->format_post( 'classic-page.html', 'Privacy Policy' );
		$this->linked_translation( $privacy, 'Datenschutz' );
		$body = array(
			'selection' => array( 'ids' => array( $this->post, $german, $privacy ) ),
			'editions'  => array( 'de' ),
			'source'    => 'wordpress-ai',
		);

		$dry = $this->estimate( $body );
		$out = $dry['estimate']['left_out'];

		$this->assertSame( 1, $dry['estimate']['items']['failed'] );
		$this->assertSame( 1, $dry['estimate']['items']['skipped'] );
		$this->assertCount( 2, $out );
		$this->assertSame( 0, $dry['estimate']['left_out_more'] );

		// The failed one first, although its ID comes later.
		$this->assertSame(
			array(
				'kind' => 'post',
				'id'   => $privacy,
			),
			$out[0]['object']
		);
		$this->assertSame( 'Privacy Policy', $out[0]['title'] );
		$this->assertSame( 'de', $out[0]['edition'] );
		$this->assertSame( 'failed', $out[0]['status'] );
		$this->assertSame( 'sitechorus_baseline_unknown', $out[0]['error']['code'] );
		$this->assertSame( 'SiteChorus does not know which version of the original this translation was made from, so it cannot update it. Check it side by side, then mark it as up to date. It then counts as up to date, and later runs update it when the original changes.', $out[0]['error']['message'], 'It says what marking leads to.' );
		$this->assertSame( array( 'code', 'message' ), array_keys( $out[0]['error'] ) );
		$this->assertSame( 'skipped', $out[1]['status'] );
		$this->assertSame( 'Gartennotiz 1', $out[1]['title'] );
		$this->assertSame( 'sitechorus_edition_taken', $out[1]['error']['code'] );

		// Up to three are named with their reason; none of them points to a run that does not exist yet.
		$reason = (string) ( $out[0]['note'] ?? $out[0]['error']['message'] );
		$this->assertContains( 'Leave out "Privacy Policy" in German: ' . $reason, $dry['summary'] );
		$this->assertContains( 'Leave out "Gartennotiz 1" in German: ' . (string) ( $out[1]['note'] ?? $out[1]['error']['message'] ), $dry['summary'] );
		$this->assertStringNotContainsString( 'the run lists why', implode( ' ', $dry['summary'] ) );

		// The stored estimate keeps the list; it has no run items yet.
		$stored = $this->data( $this->api( 'GET', '/jobs/' . $dry['estimate']['id'] ) );
		$this->assertSame( 'estimated', $stored['status'] );
		$this->assertSame( array(), $stored['items'] );
		$this->assertSame( $out, $stored['estimate']['left_out'] );

		// The estimate route and its dry run list them too, and the run keeps them in its estimate.
		$this->assertSame( $out, $this->data( $this->api( 'POST', '/jobs/estimate', array(), $body ) )['left_out'] );
		$this->assertSame( $out, $this->data( $this->api( 'POST', '/jobs/estimate', array(), $body + array( 'dry_run' => true ) ) )['left_out'] );
		$started = $this->api( 'POST', '/jobs', array(), $body + array( 'confirm_estimate' => $dry['estimate']['id'] ) );
		$this->assertSame( 202, $started->get_status() );
		$this->assertSame( $out, $this->data( $started )['estimate']['left_out'] );
	}

	public function test_titles_of_items_left_out_are_plain_text_as_in_the_other_lists(): void {
		$original = $this->format_post( 'classic-page.html', "Don't panic & breathe" );
		$this->linked_translation( $original, 'Keine Panik' );
		$german = \SiteChorus\Editions\EditionContext::creating_in( 'de', fn () => self::factory()->post->create( array( 'post_title' => 'Rosen & Tulpen' ) ) );

		$dry = $this->estimate(
			array(
				'selection' => array( 'ids' => array( $this->post, $original, $german ) ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		);
		$out = $dry['estimate']['left_out'];

		// WordPress's display title has entities for the apostrophe and the ampersand; the list and the summary have the plain text a link answers with.
		$this->assertSame( "Don't panic & breathe", $out[0]['title'] );
		$this->assertSame( 'Rosen & Tulpen', $out[1]['title'] );
		$this->assertContains( 'Leave out "Don\'t panic & breathe" in German: ' . (string) ( $out[0]['note'] ?? $out[0]['error']['message'] ), $dry['summary'] );
		$this->assertSame( $out, $this->data( $this->api( 'GET', '/jobs/' . $dry['estimate']['id'] ) )['estimate']['left_out'] );
	}

	public function test_many_items_left_out_are_counted_beyond_the_first_fifty(): void {
		$few = $this->estimate(
			array(
				'selection' => array( 'ids' => $this->german_posts( 4 ) ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		);
		$this->assertCount( 4, $few['estimate']['left_out'] );
		$this->assertContains( 'Leave out 4 items. The estimate lists each one with the reason.', $few['summary'] );

		$failed = $this->format_post( 'classic-page.html', 'Privacy Policy' );
		$this->linked_translation( $failed, 'Datenschutz' );
		$many = $this->estimate(
			array(
				'selection' => array( 'ids' => array_merge( $this->german_posts( 51 ), array( $failed ) ) ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		);

		$this->assertCount( 50, $many['estimate']['left_out'] );
		$this->assertSame( 2, $many['estimate']['left_out_more'] );
		$this->assertSame( $failed, $many['estimate']['left_out'][0]['object']['id'], 'Failed items come first.' );
		$this->assertSame( 'failed', $many['estimate']['left_out'][0]['status'] );
		$this->assertContains( 'Leave out 52 items. The estimate lists the first 50 with the reason, failed ones first.', $many['summary'] );
	}

	public function test_an_estimate_stored_before_the_list_reads_an_empty_one_and_titles_follow_the_reader(): void {
		$dry = $this->estimate(
			array(
				'selection' => array( 'ids' => $this->german_posts( 1 ) ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		);
		$id  = (string) $dry['estimate']['id'];
		$job = ( new \SiteChorus\Storage\JobsTable() )->find( $id );
		$this->assertNotNull( $job );

		$older = $job->estimate;
		unset( $older['left_out'], $older['left_out_more'] );
		( new \SiteChorus\Storage\JobsTable() )->update( $id, array( 'estimate' => $older ) );

		$stored = $this->data( $this->api( 'GET', '/jobs/' . $id ) );
		$this->assertSame( array(), $stored['estimate']['left_out'] );
		$this->assertSame( 0, $stored['estimate']['left_out_more'] );

		// A reader who may not read an item sees neither its title nor its ID, in the list and in the summary.
		$author     = self::factory()->user->create( array( 'role' => 'author' ) );
		$draft      = self::factory()->post->create(
			array(
				'post_title'  => 'Secret plans',
				'post_status' => 'draft',
				'post_author' => $author,
			)
		);
		$translator = self::factory()->user->create( array( 'role' => 'contributor' ) );
		( new \WP_User( $translator ) )->add_cap( \SiteChorus\Security\Capabilities::TRANSLATE );
		$this->login_with_application_password( $translator );

		$refused = $this->api(
			'POST',
			'/jobs',
			array(),
			array(
				'selection' => array( 'ids' => array( $draft ) ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
				'dry_run'   => true,
			)
		);
		$this->assertSame( 200, $refused->get_status(), (string) wp_json_encode( $refused->get_data() ) );

		$entry = $this->data( $refused )['estimate']['left_out'][0];
		$this->assertSame(
			array(
				'kind' => 'post',
				'id'   => null,
			),
			$entry['object']
		);
		$this->assertNull( $entry['title'] );
		$this->assertSame(
			array(
				'code'    => 'sitechorus_forbidden',
				'message' => 'This is about a page you may not see.',
			),
			$entry['error']
		);
		$this->assertStringNotContainsString( 'Secret plans', (string) wp_json_encode( $this->data( $refused ) ) );
		$this->assertContains( 'Leave out one item in German that you may not see.', $this->data( $refused )['summary'] );
	}

	public function test_a_paid_run_needs_a_confirmed_estimate(): void {
		$refused = $this->api( 'POST', '/jobs', array(), $this->body() );
		$error   = $this->assert_error( $refused, 409, 'sitechorus_estimate_required' );

		$this->assertSame( 'POST', $error['data']['next_step']['api']['method'] );
		$this->assertSame( '/jobs/estimate', $error['data']['next_step']['api']['path'] );
		$this->assertSame( array(), $this->job_rows(), 'Nothing was stored.' );
		$this->assertSame( array(), $this->ai->calls );
	}

	public function test_a_dry_run_stores_the_estimate_and_nothing_else(): void {
		$posts = wp_count_posts()->publish;
		$dry   = $this->estimate( $this->body() );

		$this->assertTrue( $dry['dry_run'] );
		$this->assertNull( $dry['job'] );
		$this->assertMatchesRegularExpression( '/^[0-9A-Z]{26}$/', (string) $dry['estimate']['id'] );
		$this->assertTrue( $dry['estimate']['paid'] );
		$this->assertNull( $dry['estimate']['cost'], 'WordPress AI reports no price.' );
		$this->assertSame( 'words', $dry['estimate']['unit'] );
		$this->assertGreaterThan( 0, $dry['estimate']['words'] );
		$this->assertSame( 1, $dry['estimate']['items']['create'] );
		$this->assertStringContainsString( 'Runs with your key', $dry['estimate']['sentence'] );
		$this->assertNotEmpty( $dry['summary'] );
		$this->assertSame( $dry['estimate']['words'], $dry['reserved'] );

		$this->assertSame( array( 'estimated' => 1 ), $this->job_rows() );
		$this->assertSame( array(), $this->data( $this->api( 'GET', '/jobs' ) )['items'], 'An estimate is not a run.' );
		$this->assertSame( $posts, wp_count_posts()->publish );
		$this->assertNull( ( new \SiteChorus\Sync\Sync() )->member_for( $this->post, 'de' ) );
		$this->assertSame( array(), $this->ai->calls, 'An estimate sends nothing.' );
		$this->assertSame( 1, $this->ai->checks, 'An estimate checks that WordPress has a provider for text.' );

		// The estimate route stores one too; its dry run stores nothing.
		$this->assertSame( 201, $this->api( 'POST', '/jobs/estimate', array(), $this->body() )->get_status() );
		$preview = $this->api( 'POST', '/jobs/estimate', array(), $this->body( array( 'dry_run' => true ) ) );
		$this->assertSame( 200, $preview->get_status() );
		$this->assertNull( $this->data( $preview )['id'] );
		$this->assertSame( array( 'estimated' => 2 ), $this->job_rows() );
	}

	public function test_a_confirmed_estimate_whose_pages_were_translated_since_answers_that_it_changed(): void {
		$body = array(
			'selection' => array(
				'filter' => array(
					'status' => 'missing',
					'kind'   => 'post',
				),
			),
			'editions'  => array( 'de' ),
			'source'    => 'wordpress-ai',
		);
		$dry  = $this->estimate( $body );
		$this->assertSame( 1, $dry['estimate']['items']['total'] );

		// Someone translates the page before the estimate is confirmed: the selection matches nothing now.
		$this->assertSame( 'done', $this->work( $this->start_ai( array( $this->post ) ) )['status'] );
		$runs  = count( $this->data( $this->api( 'GET', '/jobs' ) )['items'] );
		$error = $this->assert_error( $this->api( 'POST', '/jobs', array(), $body + array( 'confirm_estimate' => $dry['estimate']['id'] ) ), 409, 'sitechorus_estimate_changed' );

		$this->assertSame( 'Nothing the estimate covered is left to translate, so nothing was started.', $error['message'] );
		$this->assertSame( 0, $error['data']['details']['new_estimate']['items']['total'] );
		$this->assertCount( $runs, $this->data( $this->api( 'GET', '/jobs' ) )['items'], 'Nothing was started.' );

		// The update of one post answers the same once a run updated its translation.
		$this->edit( $this->post, array( '</p>' => ' Changed since.</p>' ) );
		$sync = array(
			'edition' => 'de',
			'source'  => 'wordpress-ai',
		);
		$dry  = $this->data( $this->api( 'POST', '/content/post/' . $this->post . '/sync', array(), $sync + array( 'dry_run' => true ) ) );
		$this->assertGreaterThan( 0, $dry['estimate']['items']['update'] );
		$this->assertSame( 'done', $this->work( $this->start_ai( array( $this->post ) ) )['status'] );

		$error = $this->assert_error( $this->api( 'POST', '/content/post/' . $this->post . '/sync', array(), $sync + array( 'confirm_estimate' => $dry['estimate']['id'] ) ), 409, 'sitechorus_estimate_changed' );
		$this->assertSame( 'Nothing the estimate covered is left to translate, so nothing was started.', $error['message'] );
		$this->assertCount( $runs + 1, $this->data( $this->api( 'GET', '/jobs' ) )['items'] );

		// Confirmed, the new estimate says there is nothing to do.
		$answer = $this->data( $this->api( 'POST', '/content/post/' . $this->post . '/sync', array(), $sync + array( 'confirm_estimate' => $error['data']['details']['new_estimate']['id'] ) ) );
		$this->assertNull( $answer['job'] );
		$this->assertFalse( $answer['changed'] );
	}

	public function test_a_confirmed_estimate_starts_one_run_only(): void {
		$dry     = $this->estimate( $this->body() );
		$started = $this->api( 'POST', '/jobs', array(), $this->body( array( 'confirm_estimate' => $dry['estimate']['id'] ) ) );
		$data    = $this->data( $started );

		$this->assertSame( 202, $started->get_status() );
		$this->assertSame( $dry['estimate']['id'], $data['job']['id'], 'The estimate became the run.' );
		$this->assertSame( 'queued', $data['job']['status'] );
		$this->assertSame(
			array(
				'done'   => 0,
				'total'  => 1,
				'failed' => 0,
			),
			$data['job']['progress']
		);
		$this->assertSame( $dry['estimate']['words'], $data['reserved'] );
		$this->assertNull( $data['cost'] );
		$this->assertNotFalse( as_next_scheduled_action( 'sitechorus_run_job', array( $data['job']['id'] ), 'sitechorus' ), 'The run waits for Action Scheduler; nothing ran inline.' );
		$this->assertSame( array(), $this->ai->calls );

		$again = $this->api( 'POST', '/jobs', array(), $this->body( array( 'confirm_estimate' => $dry['estimate']['id'] ) ) );
		$this->assert_error( $again, 409, 'sitechorus_estimate_used' );
		$this->assertSame( array( 'queued' => 1 ), $this->job_rows() );
	}

	public function test_a_stored_estimate_is_read_and_confirmed_by_whoever_made_it(): void {
		$dry = $this->estimate( $this->body() );
		$id  = (string) $dry['estimate']['id'];

		$read = $this->job( $id );
		$this->assertSame( 'estimated', $read['status'] );
		$this->assertSame( $id, $read['id'] );
		$this->assertSame( $dry['estimate']['expires_at'], $read['expires_at'] );
		$this->assertSame( $dry['estimate']['words'], $read['estimate']['words'] );
		$this->assertSame( array(), $read['items'], 'An estimate has no items yet.' );
		$this->assertSame( 0, $read['progress']['done'] );
		$this->assertSame( 1, $read['progress']['total'] );
		$this->assertStringContainsString( 'estimate', $read['summary'] );
		$this->assertStringContainsString( 'into German with WordPress AI', $read['title'] );
		$this->assertSame( $read['title'], $dry['estimate']['title'], 'The estimate names the run it would start.' );

		// The hint is the request to send again: the same body with confirm_estimate.
		$this->assertSame( 'POST', $read['confirm']['method'] );
		$this->assertSame( '/jobs', $read['confirm']['path'] );
		$this->assertSame( $id, $read['confirm']['confirm_estimate'] );
		$this->assertSame(
			array(
				'selection'        => array( 'ids' => array( $this->post ) ),
				'editions'         => array( 'de' ),
				'source'           => 'wordpress-ai',
				'status'           => 'publish',
				'confirm_estimate' => $id,
			),
			$read['confirm']['body']
		);

		// An estimate is no run: it cannot be cancelled or retried.
		$this->assert_error( $this->api( 'POST', '/jobs/' . $id . '/cancel' ), 404, 'sitechorus_job_not_found' );
		$this->assert_error( $this->api( 'POST', '/jobs', array(), array( 'selection' => array( 'job_items_failed_of' => $id ) ) ), 404, 'sitechorus_job_not_found' );

		// Another person never sees it.
		$owner = get_current_user_id();
		$this->login_with_application_password( $this->admin() );
		$this->assert_error( $this->api( 'GET', '/jobs/' . $id ), 404, 'sitechorus_job_not_found' );

		// Its maker confirms it with the hint's body.
		$this->login_with_application_password( $owner );
		$started = $this->api( 'POST', '/jobs', array(), $read['confirm']['body'] );
		$this->assertSame( 202, $started->get_status(), (string) wp_json_encode( $started->get_data() ) );
		$this->assertSame( $id, $this->data( $started )['job']['id'] );

		// Once it is a run, it reads as a run, with string item IDs.
		$run = $this->job( $id );
		$this->assertSame( 'queued', $run['status'] );
		$this->assertNull( $run['confirm'] );
		$this->assertNull( $run['expires_at'] );
		$this->assertCount( 1, $run['items'] );
		$this->assertIsString( $run['items'][0]['id'] );
		$this->assertMatchesRegularExpression( '/^[0-9A-Z]{26}$/', $run['items'][0]['id'] );
	}

	public function test_an_estimate_made_with_a_token_is_seen_through_that_token_only(): void {
		$user   = get_current_user_id();
		$issuer = new TokenIssuer();
		$scopes = array( 'read', 'write', 'translate' );
		$mine   = $issuer->create_personal( $user, 'Deploy script', $scopes, 30, Actor::user( $user ) )['token'];
		$other  = $issuer->create_personal( $user, 'Another script', $scopes, 30, Actor::user( $user ) )['token'];

		$dry = $this->data( $this->bearer( $mine, 'POST', '/jobs', array(), $this->body( array( 'dry_run' => true ) ) ) );
		$id  = (string) $dry['estimate']['id'];

		$this->assertSame( 'estimated', $this->data( $this->bearer( $mine, 'GET', '/jobs/' . $id ) )['status'] );
		$this->assert_error( $this->bearer( $other, 'GET', '/jobs/' . $id ), 404, 'sitechorus_job_not_found' );

		// The same person logged in another way is another caller too.
		wp_set_current_user( $user );
		$this->assert_error( $this->api( 'GET', '/jobs/' . $id ), 404, 'sitechorus_job_not_found' );

		$this->assertSame( 202, $this->bearer( $mine, 'POST', '/jobs', array(), $this->body( array( 'confirm_estimate' => $id ) ) )->get_status() );
	}

	public function test_an_estimate_expires_after_an_hour(): void {
		global $wpdb;

		$dry = $this->estimate( $this->body() );
		$wpdb->update( $wpdb->prefix . 'sitechorus_jobs', array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ), array( 'job_id' => $dry['estimate']['id'] ) );

		$this->assert_error( $this->api( 'POST', '/jobs', array(), $this->body( array( 'confirm_estimate' => $dry['estimate']['id'] ) ) ), 409, 'sitechorus_estimate_expired' );
		$this->assert_error( $this->api( 'POST', '/jobs', array(), $this->body( array( 'confirm_estimate' => '01JD5A7K3Q8R2M4N6P8S0T2V4W' ) ) ), 404, 'sitechorus_estimate_not_found' );
	}

	public function test_an_estimate_confirms_only_the_request_it_was_made_for(): void {
		$ai = $this->ai;
		add_filter(
			'sitechorus_sources',
			static function ( array $sources ) use ( $ai ): array {
				$sources['other-ai'] = new RenamedSource( 'other-ai', new WordPressAiSource( $ai ) );

				return $sources;
			}
		);
		$this->add_edition( 'fr', 'French' );

		$dry = $this->estimate( $this->body() );
		$id  = $dry['estimate']['id'];

		// Another source.
		$other = $this->api(
			'POST',
			'/jobs',
			array(),
			$this->body(
				array(
					'source'           => 'other-ai',
					'confirm_estimate' => $id,
				)
			)
		);
		$this->assertSame( array( 'source' ), $this->assert_error( $other, 409, 'sitechorus_estimate_mismatch' )['data']['details']['mismatched'] );

		// Other editions.
		$more = $this->api(
			'POST',
			'/jobs',
			array(),
			$this->body(
				array(
					'editions'         => array( 'de', 'fr' ),
					'confirm_estimate' => $id,
				)
			)
		);
		$this->assertSame( array( 'editions' ), $this->assert_error( $more, 409, 'sitechorus_estimate_mismatch' )['data']['details']['mismatched'] );

		// Another creation status.
		$draft = $this->api(
			'POST',
			'/jobs',
			array(),
			$this->body(
				array(
					'status'           => 'draft',
					'confirm_estimate' => $id,
				)
			)
		);
		$this->assertSame( array( 'creation_status' ), $this->assert_error( $draft, 409, 'sitechorus_estimate_mismatch' )['data']['details']['mismatched'] );

		// Another caller.
		$owner = get_current_user_id();
		$this->login_with_application_password( $this->admin() );
		$caller = $this->api( 'POST', '/jobs', array(), $this->body( array( 'confirm_estimate' => $id ) ) );
		$this->assertSame( array( 'caller' ), $this->assert_error( $caller, 409, 'sitechorus_estimate_mismatch' )['data']['details']['mismatched'] );

		// The estimate was not used by any of them.
		$this->login_with_application_password( $owner );
		$this->assertSame( 202, $this->api( 'POST', '/jobs', array(), $this->body( array( 'confirm_estimate' => $id ) ) )->get_status() );
	}

	public function test_an_estimate_for_one_part_does_not_confirm_another(): void {
		$source = $this->format_post( 'classic-page.html', 'Our allotment' );
		$target = (int) $this->translate_over_api( $source )['translation']['id'];

		$this->edit_parts(
			$target,
			array(
				'html/h3' => 'Was wir anbauen',
				$this->key_of( $target, 'Tomatoes and peppers' ) => 'Tomaten und Paprika',
			)
		);
		$this->edit(
			$source,
			array(
				'What we grow'         => 'What we grow each year',
				'Tomatoes and peppers' => 'Tomatoes and sweet peppers',
			)
		);

		$keys = array_column( $this->sync_report( $source )['conflicts'], 'key' );
		$this->assertCount( 2, $keys );

		$take = static fn ( string $key, array $more = array() ): array => $more + array(
			'edition'    => 'de',
			'key'        => $key,
			'resolution' => 'take',
			'source'     => 'wordpress-ai',
		);

		$first = $this->data( $this->api( 'POST', '/content/post/' . $source . '/conflicts', array(), $take( $keys[0], array( 'dry_run' => true ) ) ) );
		$this->assertSame( 1, $first['estimate']['segments'] );

		$other = $this->api( 'POST', '/content/post/' . $source . '/conflicts', array(), $take( $keys[1], array( 'confirm_estimate' => $first['estimate']['id'] ) ) );
		$this->assertSame( array( 'operation' ), $this->assert_error( $other, 409, 'sitechorus_estimate_mismatch' )['data']['details']['mismatched'] );

		$this->assertSame( 202, $this->api( 'POST', '/content/post/' . $source . '/conflicts', array(), $take( $keys[0], array( 'confirm_estimate' => $first['estimate']['id'] ) ) )->get_status() );

		// Until the run applies the new text, the hand edit and its lock stay.
		$this->assertCount( 2, $this->sync_report( $source )['conflicts'] );
		$this->assertStringContainsString( 'Was wir anbauen', (string) get_post_field( 'post_content', $target ) );
	}

	public function test_a_changed_original_needs_a_new_estimate(): void {
		$dry = $this->estimate( $this->body() );

		$this->edit( $this->post, array( 'A watering can with a long spout' => 'A watering can with a long, thin spout' ) );

		$changed = $this->api( 'POST', '/jobs', array(), $this->body( array( 'confirm_estimate' => $dry['estimate']['id'] ) ) );
		$error   = $this->assert_error( $changed, 409, 'sitechorus_estimate_changed' );
		$fresh   = $error['data']['details']['new_estimate'];

		$this->assertNotSame( $dry['estimate']['id'], $fresh['id'] );
		$this->assertSame( $dry['estimate']['words'] + 1, $fresh['words'], 'The new estimate counts the added word.' );
		$this->assertStringContainsString( 'new_estimate', $error['data']['next_step']['text'] );

		$this->assertSame( 202, $this->api( 'POST', '/jobs', array(), $this->body( array( 'confirm_estimate' => $fresh['id'] ) ) )->get_status() );
	}

	public function test_the_site_setting_skips_only_the_confirmation(): void {
		$this->assertTrue( $this->data( $this->api( 'PATCH', '/settings', array(), array( 'run_paid_jobs_without_confirmation' => true ) ) )['changed'] );

		$started = $this->api( 'POST', '/jobs', array(), $this->body() );
		$this->assertSame( 202, $started->get_status(), (string) wp_json_encode( $started->get_data() ) );
		$this->assertSame( $this->data( $started )['estimate']['words'], $this->data( $started )['reserved'] );

		// A confirmation that is sent is still checked.
		$this->assert_error( $this->api( 'POST', '/jobs', array(), $this->body( array( 'confirm_estimate' => $this->data( $started )['job']['id'] ) ) ), 409, 'sitechorus_estimate_used' );
	}

	public function test_a_free_source_needs_no_confirmation(): void {
		$started = $this->api(
			'POST',
			'/jobs',
			array(),
			array(
				'selection' => array( 'ids' => array( $this->post ) ),
				'editions'  => array( 'de' ),
				'source'    => 'manual',
				'status'    => 'publish',
			)
		);

		$this->assertSame( 202, $started->get_status(), (string) wp_json_encode( $started->get_data() ) );
		$this->assertSame( 'draft', $this->data( $started )['job']['creation_status'], 'Copies by hand are always drafts.' );
		$this->assertSame( 0, $this->data( $started )['reserved'] );
	}
}
