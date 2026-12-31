<?php
/**
 * Changing a post's role: adapted versions and translations, and posts kept
 * only in their own language, with their statuses, counts and refusals.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Markets;

use SiteChorus\Content\Coverage;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Tests\Support\MarketsApiTestCase;

final class PostRolesTest extends MarketsApiTestCase {

	/**
	 * Ask for a role.
	 *
	 * @param int                 $id    Post ID.
	 * @param string|null         $role  Role.
	 * @param array<string,mixed> $query Query parameters.
	 * @return array<string,mixed>
	 */
	private function role( int $id, ?string $role, array $query = array() ): array {
		$response = $this->api( 'POST', "/content/post/{$id}/role", $query, array( 'role' => $role ) );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $this->data( $response );
	}

	/**
	 * The coverage row of pages and posts in a language.
	 *
	 * @param string $edition Language.
	 * @return array<string,mixed>
	 */
	private function counts( string $edition ): array {
		foreach ( ( new Coverage() )->rows( Actor::system() ) as $row ) {
			if ( $edition === $row['edition'] && ObjectRef::POST === $row['kind'] ) {
				return $row;
			}
		}

		$this->fail( 'No counts for ' . $edition );
	}

	public function test_a_version_becomes_an_adapted_version_and_a_translation_again(): void {
		$german = $this->page_in( 'de', 'Entkalker' );
		$copy   = $this->data(
			$this->api(
				'POST',
				"/content/post/{$german}/translations",
				array(),
				array(
					'edition' => 'de-at',
					'status'  => 'publish',
				)
			)
		)['post_id'];
		$before = $this->snapshot();

		$dry = $this->role( $copy, 'adaptation', array( 'dry_run' => 'true' ) );
		$this->assertTrue( $dry['changed'] );
		$this->assertSame( array( 'Make the German (Austria) version of "Entkalker" an adapted version.', 'Runs would no longer update it.' ), $dry['summary'] );
		$this->assertSame( $before, $this->snapshot() );

		$done = $this->role( $copy, 'adaptation' );
		$this->assertSame(
			array(
				'action'        => 'change_role',
				'dry_run'       => false,
				'changed'       => true,
				'object'        => array(
					'kind' => 'post',
					'id'   => $copy,
				),
				'edition'       => 'de-at',
				'role'          => 'adaptation',
				'previous_role' => 'translation',
				'status'        => 'up_to_date',
				'summary'       => array( 'Made the German (Austria) version of "Entkalker" an adapted version.', 'Runs no longer update it.' ),
			),
			$done
		);
		$this->assert_consistent( ObjectRef::post( $copy ) );
		$this->assertSame( $german, $this->group_meta( ObjectRef::post( $copy ) )['source_id'], 'It stays linked to its source.' );
		$this->assertSame( 'human', $this->group_meta( ObjectRef::post( $copy ) )['origin'] );
		$this->assertSame( 'adaptation', $this->member( $german, 'de-at' )['role'] );

		$line = $this->latest_activity();
		$this->assertSame( 'role_changed', $line['action'] );
		$this->assertSame( 'translations', $line['kind'] );
		$this->assertSame( 'Made the German (Austria) version of "Entkalker" an adapted version.', $line['message'] );
		$this->assertSame(
			array(
				'role'          => 'adaptation',
				'previous_role' => 'translation',
			),
			$line['details']
		);

		$again = $this->role( $copy, 'adaptation' );
		$this->assertFalse( $again['changed'] );
		$this->assertSame( array( 'Nothing changed.' ), $again['summary'] );
		$this->assertSame( $line['id'], $this->latest_activity()['id'], 'What changes nothing writes no line.' );

		$back = $this->role( $copy, 'translation' );
		$this->assertSame( array( 'Made it a translation again.', 'Runs and automatic updates update it from now on; parts edited by hand stay as they are.' ), $back['summary'] );
		$this->assertSame( 'adaptation', $back['previous_role'] );
		$this->assertSame( 'translation', $this->member( $german, 'de-at' )['role'] );
		$this->assertSame( 'Made the German (Austria) version of "Entkalker" a translation again.', $this->latest_activity()['message'] );
	}

	public function test_only_a_version_of_another_post_can_be_adapted_or_a_translation(): void {
		$german = $this->page_in( 'de', 'Entkalker' );

		$error = $this->assert_error( $this->api( 'POST', "/content/post/{$german}/role", array(), array( 'role' => 'adaptation' ) ), 409, 'sitechorus_not_a_translation' );
		$this->assertStringContainsString( 'The page "Entkalker" is not a translation of another post.', $error['message'] );

		$this->adapt( $german );
		$this->assert_error( $this->api( 'POST', "/content/post/{$german}/role", array(), array( 'role' => 'translation' ) ), 409, 'sitechorus_not_a_translation' );
		$this->assertSame( 'original', $this->group_meta( ObjectRef::post( $german ) )['role'] );
	}

	public function test_terms_have_no_roles_and_unknown_roles_are_refused(): void {
		$term = self::factory()->category->create();
		$this->assert_error( $this->api( 'POST', "/content/term/{$term}/role", array(), array( 'role' => 'market_only' ) ), 409, 'sitechorus_posts_only' );

		$page = $this->page_in( 'de', 'Entkalker' );
		$this->assertSame( 400, $this->api( 'POST', "/content/post/{$page}/role", array(), array( 'role' => 'original' ) )->get_status() );
		$this->assertSame( 400, $this->api( 'POST', "/content/post/{$page}/role", array(), array() )->get_status(), 'The role is never guessed.' );
		$this->assert_error( $this->api( 'POST', '/content/post/999999/role', array(), array( 'role' => 'market_only' ) ), 404, 'sitechorus_object_not_found' );
	}

	public function test_changing_a_role_needs_the_right_to_edit_the_post(): void {
		$page = $this->page_in( 'de-at', 'Impressum' );
		$this->login_with_application_password( self::factory()->user->create( array( 'role' => 'author' ) ) );

		$this->assertSame( 403, $this->api( 'POST', "/content/post/{$page}/role", array(), array( 'role' => 'market_only' ) )->get_status() );
		$this->assertNull( $this->group_meta( ObjectRef::post( $page ) )['role'] );
	}

	public function test_a_page_kept_only_in_its_language_is_left_untranslated_everywhere_else(): void {
		$page = $this->page_in( 'de-at', 'Impressum' );

		$this->assertSame( 'missing', $this->member( $page, 'en' )['status'] );
		$missing = $this->counts( 'en' );

		$dry = $this->role( $page, 'market_only', array( 'dry_run' => 'true' ) );
		$this->assertSame( array( 'Keep "Impressum" only in German (Austria).', 'No other language would count it as missing or show it, and runs would leave it alone unless they name it.' ), $dry['summary'] );

		$done = $this->role( $page, 'market_only' );
		$this->assertSame( 'market_only', $done['role'] );
		$this->assertNull( $done['previous_role'] );
		$this->assertNull( $done['status'] );
		$this->assertSame( array( '"Impressum" is only in German (Austria) now.', 'No other language counts it as missing or shows it, and runs leave it alone unless they name it.' ), $done['summary'] );
		$this->assertSame( 'Kept the page "Impressum" only in German (Austria).', $this->latest_activity()['message'] );
		$this->assert_consistent( ObjectRef::post( $page ) );

		$detail = $this->data( $this->api( 'GET', "/content/post/{$page}" ) );
		$this->assertSame( 'market_only', $detail['role'] );
		$this->assertNull( $detail['group'] );

		foreach ( array( 'en', 'de' ) as $edition ) {
			$this->assertSame( 'left_untranslated', $detail['members'][ $edition ]['status'], $edition );
			$this->assertSame( 'market_only', $detail['members'][ $edition ]['left_untranslated_by'], $edition );
		}

		$after = $this->counts( 'en' );
		$this->assertSame( $missing['missing'] - 1, $after['missing'] );
		$this->assertSame( $missing['left_untranslated'] + 1, $after['left_untranslated'] );
		$this->assertLessThan( $missing['words_to_translate'], $after['words_to_translate'] );

		$listed = $this->data(
			$this->api(
				'GET',
				'/content',
				array(
					'edition' => 'en',
					'status'  => 'left_untranslated',
				)
			)
		);
		$this->assertSame( array( $page ), array_column( $listed['items'], 'id' ) );
		$this->assertSame( 'market_only', $listed['items'][0]['translations']['en']['left_untranslated_by'] );
		$this->assertSame(
			array(),
			$this->data(
				$this->api(
					'GET',
					'/content',
					array(
						'edition' => 'en',
						'status'  => 'missing',
					)
				)
			)['items']
		);

		$ended = $this->role( $page, null );
		$this->assertTrue( $ended['changed'] );
		$this->assertSame( 'market_only', $ended['previous_role'] );
		$this->assertSame( array( '"Impressum" is no longer only in German (Austria).', 'Other languages treat it like any other page again.' ), $ended['summary'] );
		$this->assertSame( 'missing', $this->member( $page, 'en' )['status'] );
		$this->assert_consistent( ObjectRef::post( $page ) );
	}

	public function test_it_is_the_first_reason_of_all(): void {
		$page = $this->page_in( 'de', 'Impressum' );
		$this->assertSame( 'market_page', $this->member( $page, 'de-at' )['status'] );

		// Marked for English, its type kept in its own language, and left out of German (Austria).
		( new LeftUntranslated() )->set( Actor::system(), ObjectRef::post( $page ), 'en', true );
		( new SettingsService() )->update( Actor::system(), array( 'untranslated_post_types' => array( 'page' ) ) );
		( new MarketPages() )->set_shown( Actor::system(), ObjectRef::post( $page ), 'de-at', false );
		$this->role( $page, 'market_only' );

		$detail = $this->data( $this->api( 'GET', "/content/post/{$page}" ) );
		$this->assertSame( array( 'market_only', 'market_only' ), array( $detail['members']['en']['left_untranslated_by'], $detail['members']['de-at']['left_untranslated_by'] ) );

		// Taking a mark back changes nothing visible while the page is only in its language.
		$answer = $this->data(
			$this->api(
				'POST',
				"/content/post/{$page}/leave-untranslated",
				array(),
				array(
					'edition' => 'en',
					'left'    => true,
				)
			)
		);
		$this->assertSame( 'market_only', $answer['left_untranslated_by'] );
		$answer = $this->data(
			$this->api(
				'POST',
				"/content/post/{$page}/leave-untranslated",
				array(),
				array(
					'edition' => 'en',
					'left'    => false,
				)
			)
		);
		$this->assertSame( 'left_untranslated', $answer['status'] );
		$this->assertSame( 'market_only', $answer['left_untranslated_by'] );

		$this->role( $page, null );
		$detail = $this->data( $this->api( 'GET', "/content/post/{$page}" ) );
		$this->assertSame( 'type', $detail['members']['en']['left_untranslated_by'], 'What was set before still holds afterwards.' );
	}

	public function test_a_post_with_versions_is_not_kept_in_one_language(): void {
		$german = $this->page_in( 'de', 'Entkalker' );
		$copy   = $this->adapt( $german )['post_id'];

		foreach ( array( $german, $copy ) as $id ) {
			$error = $this->assert_error( $this->api( 'POST', "/content/post/{$id}/role", array(), array( 'role' => 'market_only' ) ), 409, 'sitechorus_has_versions' );
			$this->assertStringEndsWith( 'has versions in other languages. Unlink them first, or leave it out of single languages instead.', $error['message'] );
			$this->assertSame( "sitechorus translations unlink post {$id}", $error['data']['next_step']['cli'] );
		}

		$nothing = $this->role( $copy, null );
		$this->assertFalse( $nothing['changed'] );
		$this->assertSame( 'adaptation', $nothing['role'] );
		$this->assertSame( 'It has versions in other languages, so it is not kept only in its own.', $nothing['summary'][1] );
	}

	public function test_linking_and_copying_end_it_and_say_so(): void {
		$austrian = $this->page_in( 'de-at', 'Impressum AT' );
		$german   = $this->page_in( 'de', 'Impressum' );
		$this->role( $austrian, 'market_only' );
		$this->assertSame( 'market_only', GroupMeta::read( ObjectRef::post( $austrian ) )['role'] );

		$body = array(
			'members' => array(
				array(
					'kind' => 'post',
					'id'   => $german,
				),
				array(
					'kind' => 'post',
					'id'   => $austrian,
				),
			),
		);
		$dry  = $this->data( $this->api( 'POST', '/groups', array( 'dry_run' => 'true' ), $body ) );
		$this->assertContains( 'It is only in German (Austria) until now; this gives it versions.', $dry['summary'] );
		$done = $this->data( $this->api( 'POST', '/groups', array(), $body ) );
		$this->assertContains( 'It was only in German (Austria); now it has versions.', $done['summary'] );
		$this->assertNotSame( 'market_only', GroupMeta::read( ObjectRef::post( $austrian ) )['role'] );
		$this->assert_consistent( ObjectRef::post( $austrian ) );

		// Unlinked again, it is an ordinary page: the choice does not come back by itself.
		( new TranslationGroups() )->unlink( Actor::system(), ObjectRef::post( $austrian ) );
		$this->assertNull( GroupMeta::read( ObjectRef::post( $austrian ) )['role'] );

		$this->role( $austrian, 'market_only' );
		$copy = array( 'edition' => 'en' );
		$dry  = $this->data( $this->api( 'POST', "/content/post/{$austrian}/translations", array( 'dry_run' => 'true' ), $copy ) );
		$this->assertSame( 'Copy "Impressum AT" into English as a draft.', $dry['summary'][0] );
		$this->assertSame( 'It is only in German (Austria) until now; this gives it versions.', end( $dry['summary'] ) );
		$done = $this->data( $this->api( 'POST', "/content/post/{$austrian}/translations", array(), $copy ) );
		$this->assertSame( array( 'It was only in German (Austria); now it has versions.' ), $done['summary'] );
		$this->assertSame( 'original', GroupMeta::read( ObjectRef::post( $austrian ) )['role'] );
	}

	public function test_sending_parts_ends_it_and_says_so(): void {
		$austrian = $this->page_in( 'de-at', 'Impressum AT' );
		$this->role( $austrian, 'market_only' );

		$batch = $this->data( $this->api( 'GET', "/content/post/{$austrian}/segments", array( 'edition' => 'en' ) ) );
		$parts = array_map(
			static fn ( array $part ): array => array(
				'key'  => $part['key'],
				'hash' => $part['hash'],
				'text' => 'slug' === $part['key'] ? 'imprint' : 'EN ' . $part['text'],
			),
			$batch['segments']
		);
		$body  = array(
			'batch_id' => $batch['batch_id'],
			'segments' => $parts,
		);
		$path  = "/content/post/{$austrian}/translations/en/segments";

		$dry = $this->data( $this->api( 'PUT', $path, array( 'dry_run' => 'true' ), $body ) );
		$this->assertSame( 'It is only in German (Austria) until now; this gives it versions.', end( $dry['summary'] ) );
		$done = $this->data( $this->api( 'PUT', $path, array(), $body ) );
		$this->assertSame( 'It was only in German (Austria); now it has versions.', end( $done['summary'] ) );
		$this->assertSame( 'original', GroupMeta::read( ObjectRef::post( $austrian ) )['role'] );

		$more = $this->data( $this->api( 'PUT', $path, array(), $body ) );
		$this->assertNotContains( 'It was only in German (Austria); now it has versions.', $more['summary'] );
	}

	public function test_the_same_request_is_answered_from_memory_only_for_who_may_still_edit(): void {
		$page    = $this->page_in( 'de-at', 'Impressum' );
		$headers = array( 'Idempotency-Key' => 'keep-impressum' );
		$first   = $this->api( 'POST', "/content/post/{$page}/role", array(), array( 'role' => 'market_only' ), $headers );
		$second  = $this->api( 'POST', "/content/post/{$page}/role", array(), array( 'role' => 'market_only' ), $headers );

		$this->assertTrue( $this->data( $first )['changed'] );
		$this->assertTrue( $this->data( $second )['changed'], 'The stored answer, not a second change.' );
	}
}
