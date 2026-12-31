<?php
/**
 * Content left in its own language on purpose, and one word count for the
 * same selection everywhere.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Content;

use SiteChorus\Content\Coverage;
use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Tests\Support\JobsTestCase;

final class LeftUntranslatedTest extends JobsTestCase {

	/**
	 * A guide that stays English.
	 *
	 * @var int
	 */
	private int $guide;

	/**
	 * A page that is translated.
	 *
	 * @var int
	 */
	private int $page;

	public function set_up(): void {
		parent::set_up();

		$this->guide = $this->format_post( 'blocks-post.html', 'Composting guide' );
		$this->page  = $this->format_post( 'classic-page.html', 'Watering tomatoes', 'page' );
	}

	/**
	 * The coverage row of German, summed over posts and terms.
	 *
	 * @return array<string,int>
	 */
	private function german(): array {
		$summed = array();

		foreach ( $this->data( $this->api( 'GET', '/coverage' ) )['items'] as $row ) {
			if ( 'de' !== $row['edition'] ) {
				continue;
			}

			foreach ( $row as $field => $value ) {
				if ( is_int( $value ) ) {
					$summed[ $field ] = ( $summed[ $field ] ?? 0 ) + $value;
				}
			}
		}

		return $summed;
	}

	/**
	 * IDs `GET /content` lists for a filter.
	 *
	 * @param array<string,string> $query Query.
	 * @return list<int>
	 */
	private function listed( array $query ): array {
		return array_map( 'intval', array_column( $this->data( $this->api( 'GET', '/content', $query + array( 'kind' => 'post' ) ) )['items'], 'id' ) );
	}

	/**
	 * Leave a post untranslated in German, or take it back.
	 *
	 * @param int  $id   Post.
	 * @param bool $left Whether it stays untranslated.
	 * @param bool $dry  Dry run.
	 * @return array<string,mixed>
	 */
	private function leave( int $id, bool $left = true, bool $dry = false ): array {
		$response = $this->api(
			'POST',
			'/content/post/' . $id . '/leave-untranslated',
			array(),
			array(
				'edition' => 'de',
				'left'    => $left,
				'dry_run' => $dry,
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $this->data( $response );
	}

	/**
	 * The posts an "everything missing in German" estimate would create.
	 *
	 * @return array<string,mixed>
	 */
	private function everything_missing(): array {
		return $this->estimate(
			array(
				'selection' => array( 'filter' => array( 'status' => 'missing' ) ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		)['estimate'];
	}

	public function test_an_item_left_untranslated_is_not_missing_and_an_explicit_run_clears_it(): void {
		$before = $this->german();
		$guide  = $this->data( $this->api( 'GET', '/content/post/' . $this->guide ) );

		$dry = $this->leave( $this->guide, true, true );
		$this->assertTrue( $dry['changed'] );
		$this->assertSame( array(), LeftUntranslated::editions( ObjectRef::post( $this->guide ) ), 'A dry run changes nothing.' );

		$answer = $this->leave( $this->guide );
		$this->assertSame( 'leave_untranslated', $answer['action'] );
		$this->assertSame( 'left_untranslated', $answer['status'] );
		$this->assertSame( 'item', $answer['left_untranslated_by'] );
		$this->assertFalse( $this->leave( $this->guide )['changed'], 'Leaving it again changes nothing.' );

		// Not missing, no words to translate, its own count.
		$after = $this->german();
		$this->assertSame( $before['missing'] - 1, $after['missing'] );
		$this->assertSame( 1, $after['left_untranslated'] );
		$this->assertSame( $before['words_to_translate'] - $guide['words'], $after['words_to_translate'] );
		$this->assertSame( $after['total'], $after['up_to_date'] + $after['outdated'] + $after['missing'] + $after['draft'] + $after['unknown_baseline'] + $after['left_untranslated'], 'The columns add up to the total.' );

		$this->assertNotContains(
			$this->guide,
			$this->listed(
				array(
					'edition' => 'de',
					'status'  => 'missing',
				)
			)
		);
		$this->assertSame(
			array( $this->guide ),
			$this->listed(
				array(
					'edition' => 'de',
					'status'  => 'left_untranslated',
				)
			)
		);
		$entry = $this->data( $this->api( 'GET', '/content/post/' . $this->guide ) )['members']['de'];
		$this->assertSame( 'left_untranslated', $entry['status'] );
		$this->assertSame( 'item', $entry['left_untranslated_by'] );

		// "Everything missing" leaves it out; naming it translates it, and that takes the mark back.
		$missing = $this->everything_missing();
		$this->assertSame( 0, $missing['items']['total'] - $missing['items']['create'] - $missing['items']['skipped'] );
		$this->assertSame( $after['missing'], $missing['items']['create'] );

		$job = $this->work( $this->start_ai( array( $this->guide ) ) );
		$this->assertSame( 'done', $job['status'] );
		$this->assertSame( array(), LeftUntranslated::editions( ObjectRef::post( $this->guide ) ) );
		$this->assertSame( 0, $this->german()['left_untranslated'] );
		$this->assertContains( 'left_untranslated', $this->activity_actions() );
	}

	public function test_taking_it_back_makes_it_missing_again(): void {
		$this->leave( $this->guide );

		$answer = $this->leave( $this->guide, false );
		$this->assertTrue( $answer['changed'] );
		$this->assertSame( 'missing', $answer['status'] );
		$this->assertNull( $answer['left_untranslated_by'] );
		$this->assertContains(
			$this->guide,
			$this->listed(
				array(
					'edition' => 'de',
					'status'  => 'missing',
				)
			)
		);

		$entries = ( new ActivityLog() )->recent( Actor::command_line(), 2 );
		$this->assertStringContainsString( 'to be translated into German after all', $entries[0]['message'] );
		$this->assertStringContainsString( 'untranslated in German', $entries[1]['message'] );
	}

	public function test_a_whole_type_stays_in_its_own_language(): void {
		$before = $this->german();

		$settings = $this->api( 'PATCH', '/settings', array(), array( 'untranslated_post_types' => array( 'page' ) ) );
		$this->assertSame( 200, $settings->get_status(), (string) wp_json_encode( $settings->get_data() ) );
		$this->assertSame( array( 'page' ), $this->data( $this->api( 'GET', '/settings' ) )['untranslated_post_types'] );

		$after = $this->german();
		$this->assertSame( $before['missing'] - 1, $after['missing'] );
		$this->assertSame( 1, $after['left_untranslated'] );
		$this->assertSame( 'type', $this->data( $this->api( 'GET', '/content/post/' . $this->page ) )['members']['de']['left_untranslated_by'] );
		$this->assertNotContains(
			$this->page,
			$this->listed(
				array(
					'edition' => 'de',
					'status'  => 'missing',
				)
			)
		);

		// Every selection of "everything" leaves the kept type out; naming the page still translates it.
		$all = $this->estimate(
			array(
				'selection' => array( 'all' => true ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		)['estimate'];
		$this->assertSame( $after['missing'], $all['items']['create'] );

		$job = $this->work( $this->start_ai( array( $this->page ) ) );
		$this->assertSame( 'done', $job['status'] );
		$this->assertNotSame( 'left_untranslated', $this->data( $this->api( 'GET', '/content/post/' . $this->page ) )['members']['de']['status'] );
		$this->assertSame( array( 'page' ), $this->data( $this->api( 'GET', '/settings' ) )['untranslated_post_types'], 'The type stays kept.' );

		// Undoing the item alone does not change a kept type.
		$taken_back = $this->api(
			'POST',
			'/content/post/' . $this->format_post( 'classic-page.html', 'Seed calendar', 'page' ) . '/leave-untranslated',
			array(),
			array(
				'edition' => 'de',
				'left'    => false,
			)
		);
		$this->assertSame( 'type', $this->data( $taken_back )['left_untranslated_by'] );
	}

	public function test_only_originals_without_a_version_that_the_person_may_edit(): void {
		$translation = $this->copy( $this->page );

		$this->assert_error(
			$this->api(
				'POST',
				'/content/post/' . $translation . '/leave-untranslated',
				array(),
				array(
					'edition' => 'en',
					'left'    => true,
				)
			),
			409,
			'sitechorus_not_an_original'
		);
		$this->assert_error(
			$this->api(
				'POST',
				'/content/post/' . $this->page . '/leave-untranslated',
				array(),
				array(
					'edition' => 'de',
					'left'    => true,
				)
			),
			409,
			'sitechorus_edition_taken'
		);
		$this->assert_error(
			$this->api(
				'POST',
				'/content/post/' . $this->guide . '/leave-untranslated',
				array(),
				array(
					'edition' => 'en',
					'left'    => true,
				)
			),
			400,
			'sitechorus_invalid_parameter'
		);
		$this->assert_error( $this->api( 'POST', '/content/post/' . $this->guide . '/leave-untranslated', array(), array( 'edition' => 'de' ) ), 400, 'sitechorus_invalid_parameter' );

		// A translator who may not edit the original is refused.
		$translator = self::factory()->user->create( array( 'role' => 'contributor' ) );
		get_user_by( 'id', $translator )->add_cap( 'sitechorus_translate' );
		$this->login_with_application_password( $translator );
		$this->assert_error(
			$this->api(
				'POST',
				'/content/post/' . $this->guide . '/leave-untranslated',
				array(),
				array(
					'edition' => 'de',
					'left'    => true,
				)
			),
			403,
			'sitechorus_forbidden_objects'
		);
		$this->assertSame( array(), LeftUntranslated::editions( ObjectRef::post( $this->guide ) ) );
	}

	public function test_a_page_whose_version_is_in_the_trash_is_missing_and_can_be_left_untranslated(): void {
		$missing = array(
			'edition' => 'de',
			'status'  => 'missing',
		);
		$version = $this->copy( $this->page );
		$this->assertNotContains( $this->page, $this->listed( $missing ) );

		wp_trash_post( $version );
		$this->assertContains( $this->page, $this->listed( $missing ) );

		$before = $this->german();
		$answer = $this->leave( $this->page );
		$after  = $this->german();
		$this->assertTrue( $answer['changed'] );
		$this->assertSame( 'left_untranslated', $answer['status'] );
		$this->assertSame( $before['missing'] - 1, $after['missing'] );
		$this->assertSame( $before['left_untranslated'] + 1, $after['left_untranslated'] );
		$this->assertNotContains( $this->page, $this->listed( $missing ) );

		// Restored, the version counts again, whatever was chosen meanwhile.
		wp_untrash_post( $version );
		$this->assertSame( $before['left_untranslated'], $this->german()['left_untranslated'] );
		$this->assertSame( 'draft', $this->data( $this->api( 'GET', '/content/post/' . $this->page ) )['members']['de']['status'] );
	}

	public function test_the_word_count_of_what_is_missing_is_the_estimates(): void {
		wp_update_term( 1, 'category', array( 'description' => '<p>Notes about <strong>raised beds</strong> and soil.</p>' ) );
		self::factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'Late summer',
			)
		);
		wp_set_post_terms( $this->guide, array( 'Late summer' ), 'post_tag' );

		$coverage = $this->german();
		$estimate = $this->everything_missing();

		$this->assertGreaterThan( 0, $coverage['words_to_translate'] );
		$this->assertSame( 0, $coverage['words_outdated'] );
		$this->assertSame( $coverage['missing'], $estimate['items']['create'] );
		$this->assertSame( $coverage['words_to_translate'], $estimate['words'], 'GET /coverage and the estimate count the same words for the same selection.' );

		// GET /content says the same per item.
		$listed = 0;

		foreach ( array( 'post', 'term' ) as $kind ) {
			foreach ( $this->data(
				$this->api(
					'GET',
					'/content',
					array(
						'edition' => 'de',
						'status'  => 'missing',
						'kind'    => $kind,
					)
				)
			)['items'] as $item ) {
				$listed += $item['words'];
			}
		}

		$this->assertSame( $coverage['words_to_translate'], $listed );
		$this->assertSame( $coverage['words_to_translate'], array_sum( array_column( ( new Coverage() )->rows( Actor::command_line() ), 'words_to_translate' ) ) );
	}
}
