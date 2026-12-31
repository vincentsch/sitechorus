<?php
/**
 * Making adapted versions: the copy route with a role, the source and slug
 * of the copy, the address of child pages, the answers, and the refusals.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Markets;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostCopier;
use SiteChorus\Jobs\RunChoices;
use SiteChorus\Security\Actor;
use SiteChorus\Sync\Sync;
use SiteChorus\Sync\SyncState;
use SiteChorus\Tests\Support\MarketsApiTestCase;

final class AdaptedVersionsTest extends MarketsApiTestCase {

	public function test_a_dry_run_says_what_the_adapted_version_will_do_and_changes_nothing(): void {
		$german = $this->page_in( 'de', 'Kaffeemühlen-Ratgeber', array( 'post_name' => 'kaffeemuehlen-ratgeber' ) );
		$before = $this->snapshot();

		$response = $this->api(
			'POST',
			"/content/post/{$german}/translations",
			array( 'dry_run' => 'true' ),
			array(
				'edition' => 'de-at',
				'role'    => 'adaptation',
			)
		);
		$dry      = $this->data( $response );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $dry['dry_run'] );
		$this->assertSame( 'adaptation', $dry['role'] );
		$this->assertSame( 'draft', $dry['status'] );
		$this->assertNull( $dry['post_id'] );
		$this->assertSame(
			array(
				'Make a draft adapted version of "Kaffeemühlen-Ratgeber" for German (Austria).',
				'Changes of the German page will show on What changed, but nothing updates it automatically.',
			),
			$dry['summary']
		);
		$this->assertSame( 'The German (Austria) adapted version is a draft with the German text. Change what differs, then publish it.', $dry['next_step']['text'] );
		$this->assertSame( $before, $this->snapshot() );
	}

	public function test_an_adapted_version_is_a_tracked_draft_copy_with_the_slug_of_its_source(): void {
		$german = $this->page_in( 'de', 'Kaffeemühlen-Ratgeber', array( 'post_name' => 'kaffeemuehlen-ratgeber' ) );

		$done = $this->adapt( $german );
		$copy = $done['post_id'];
		$post = get_post( $copy );

		$this->assertSame( 'copy', $done['action'] );
		$this->assertSame( 'adaptation', $done['role'] );
		$this->assertSame(
			array(
				'Made a draft adapted version of "Kaffeemühlen-Ratgeber" for German (Austria).',
				'Changes of the German page will show on What changed, but nothing updates it automatically.',
			),
			$done['summary']
		);
		$this->assertSame(
			array(
				'text'   => 'The German (Austria) adapted version is a draft with the German text. Change what differs, then publish it.',
				'cli'    => 'sitechorus content show post ' . $copy,
				'wp_cli' => 'wp post get ' . $copy,
				'api'    => array(
					'method' => 'GET',
					'path'   => '/content/post/' . $copy,
				),
			),
			$done['next_step']
		);

		$this->assertSame( 'draft', $post->post_status );
		$this->assertSame( 'kaffeemuehlen-ratgeber', $post->post_name, 'Once published it answers where the market page is now.' );
		$this->assertSame( get_post( $german )->post_content, $post->post_content );

		$this->assertSame( 'adaptation', $done['post']['role'] );
		$this->assertSame( 'human', $done['post']['origin'] );
		$this->assertSame( $german, $done['post']['source_id'] );
		$this->assertSame( 'draft', $done['post']['status'] );
		$this->assertNotNull( $done['post']['baseline'], 'It is tracked from the start.' );
		$this->assert_consistent( ObjectRef::post( $copy ) );
		$this->assert_consistent( ObjectRef::post( $german ) );

		$line = $this->latest_activity();
		$this->assertSame( 'copied', $line['action'] );
		$this->assertSame( 'Made an adapted version of the page "Kaffeemühlen-Ratgeber" for German (Austria).', $line['message'] );
		$this->assertSame( 'adaptation', $line['details']['role'] );

		$this->assertSame( array(), RunChoices::of( get_current_user_id() )['sources'] ?? array(), 'Adapting is no choice of a translation source for next time.' );
	}

	public function test_a_copy_without_a_role_stays_a_translation(): void {
		$german   = $this->page_in( 'de', 'Entkalker' );
		$response = $this->api( 'POST', "/content/post/{$german}/translations", array(), array( 'edition' => 'de-at' ) );
		$done     = $this->data( $response );

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 'translation', $done['role'] );
		$this->assertSame( 'translation', $done['post']['role'] );
		$this->assertArrayNotHasKey( 'summary', $done );
		$this->assertSame( '', get_post( $done['post_id'] )->post_name, 'A translation gets its own address.' );
		$this->assertSame( 'Copied the page "Entkalker" into German (Austria).', $this->latest_activity()['message'] );
	}

	public function test_it_follows_the_version_the_market_page_showed(): void {
		$english = $this->page_in( 'en', 'Coffee grinders' );
		$german  = $this->page_in( 'de', 'Kaffeemühlen', array( 'post_name' => 'kaffeemuehlen' ) );
		$this->link( $english, $german );

		$this->assertSame( 'market_page', $this->member( $english, 'de-at' )['status'] );

		$copy = $this->adapt( $german );

		$this->assertSame( $german, $copy['post']['source_id'], 'It was made from the German version, not from the English original.' );
		$this->assertSame( $copy['group'], $this->data( $this->api( 'GET', "/content/post/{$english}" ) )['group'], 'It joins the group of its source.' );

		// A change of the English original alone does not touch it; a change of the German page does.
		$this->rewrite( $english, 'eins', 'one' );
		$this->assertFalse( $this->member( $english, 'de-at' )['needs_update'] );
		$this->rewrite( $german, 'eins', 'Eins' );
		$this->assertTrue( $this->member( $english, 'de-at' )['needs_update'] );
	}

	public function test_it_starts_from_the_text_the_market_has_whichever_version_is_named(): void {
		$english = $this->page_in( 'en', 'Opening hours' );
		$german  = $this->page_in( 'de', 'Öffnungszeiten', array( 'post_name' => 'oeffnungszeiten' ) );
		$this->link( $english, $german );

		// The market page shows the German version, so the English original's ID makes the German text's version.
		$copy = $this->adapt( $english );
		$this->assertSame( $german, $copy['source_id'] );
		$this->assertSame( 'Öffnungszeiten', get_post( $copy['post_id'] )->post_title );
		$this->assertSame( 'oeffnungszeiten', get_post( $copy['post_id'] )->post_name );
		$this->assertSame( 'Changes of the German page will show on What changed, but nothing updates it automatically.', $copy['summary'][1] );

		// Also where no market page is shown: left out of the market.
		$prices = $this->page_in( 'en', 'Prices' );
		$preise = $this->page_in( 'de', 'Preise' );
		$this->link( $prices, $preise );
		$this->api(
			'POST',
			"/content/post/{$prices}/market-page",
			array(),
			array(
				'edition' => 'de-at',
				'shown'   => false,
			)
		);
		$this->assertSame( $preise, $this->adapt( $prices )['source_id'] );

		// Without a published version in the market's own base language, it is the post that was named.
		$about = $this->page_in( 'en', 'About us' );
		$ueber = $this->page_in( 'de', 'Über uns', array( 'post_status' => 'draft' ) );
		$this->link( $about, $ueber );
		$this->assertSame( $about, $this->adapt( $about )['source_id'] );

		// A translation is always made from the post that was named.
		$team = $this->page_in( 'en', 'Team' );
		$wir  = $this->page_in( 'de', 'Wir' );
		$this->link( $team, $wir );
		$this->assertSame( $team, $this->data( $this->api( 'POST', "/content/post/{$team}/translations", array(), array( 'edition' => 'de-at' ) ) )['source_id'] );
	}

	public function test_the_slug_is_made_unique_when_the_language_has_it_already(): void {
		$german = $this->page_in( 'de', 'Kontakt' );
		$this->page_in( 'de-at', 'Kontakt' );

		$this->assertSame( 'kontakt-2', get_post( $this->adapt( $german )['post_id'] )->post_name );
	}

	public function test_the_status_asked_for_applies_as_for_any_copy(): void {
		$german = $this->page_in( 'de', 'Datenschutz' );
		$done   = $this->adapt( $german, 'de-at', array( 'status' => 'publish' ) );

		$this->assertSame( 'publish', get_post_status( $done['post_id'] ) );
		$this->assertSame( 'Made an adapted version of "Datenschutz" for German (Austria).', $done['summary'][0] );
		$this->assertNull( $done['next_step'] );
		$this->assertSame( 'up_to_date', $this->member( $german, 'de-at' )['status'] );

		// Never more public than its source.
		$draft = $this->page_in( 'de', 'Entwurf', array( 'post_status' => 'draft' ) );
		$this->assertSame( 'draft', get_post_status( $this->adapt( $draft, 'de-at', array( 'status' => 'publish' ) )['post_id'] ) );
	}

	public function test_a_child_page_says_where_it_answers_when_its_parent_has_no_version(): void {
		$parent = $this->page_in( 'de', 'Eltern' );
		$child  = $this->page_in( 'de', 'Kind', array( 'post_parent' => $parent ) );

		$done = $this->adapt( $child );

		$this->assertSame( 'Its address becomes …/at/kind/, because "Eltern" has no German (Austria) version. Adapt "Eltern" first to keep …/at/eltern/kind/.', $done['summary'][2] );
		$this->assertSame( 0, get_post( $done['post_id'] )->post_parent );
	}

	public function test_a_child_page_names_every_page_above_it_that_needs_a_version(): void {
		$top    = $this->page_in( 'de', 'Haus' );
		$middle = $this->page_in(
			'de',
			'Küche',
			array(
				'post_name'   => 'kueche',
				'post_parent' => $top,
			)
		);
		$child  = $this->page_in(
			'de',
			'Mühlen',
			array(
				'post_name'   => 'muehlen',
				'post_parent' => $middle,
			)
		);

		$summary = ( new PostCopier() )->copy( Actor::system(), $child, 'de-at', 'draft', true, role: 'adaptation' )['summary'];
		$this->assertSame( 'Its address becomes …/at/muehlen/, because "Haus" and "Küche" have no German (Austria) version. Adapt "Haus" and "Küche" first, in this order, to keep …/at/haus/kueche/muehlen/.', $summary[2] );

		// With its parent adapted, the child keeps its place and needs no sentence.
		$this->adapt( $top );
		$this->adapt( $middle );
		$done = $this->adapt( $child );
		$this->assertCount( 2, $done['summary'] );
		$this->assertSame( 'muehlen', get_post( $done['post_id'] )->post_name );
		$this->assertNotSame( 0, get_post( $done['post_id'] )->post_parent );
	}

	public function test_plain_addresses_name_no_parent(): void {
		$parent = $this->page_in( 'de', 'Eltern' );
		$child  = $this->page_in( 'de', 'Kind', array( 'post_parent' => $parent ) );
		$this->set_permalink_structure( '' );

		$this->assertCount( 2, $this->adapt( $child )['summary'] );
	}

	public function test_adapting_is_refused_with_a_source_for_terms_and_where_a_version_exists(): void {
		$german = $this->page_in( 'de', 'Entkalker' );
		$body   = array(
			'edition' => 'de-at',
			'role'    => 'adaptation',
		);

		$error = $this->assert_error(
			$this->api(
				'POST',
				"/content/post/{$german}/translations",
				array(),
				$body + array(
					'method' => 'translate',
					'source' => 'manual',
				)
			),
			400,
			'sitechorus_invalid_parameter'
		);
		$this->assertSame( 'An adapted version starts as a copy of the original. Translate it afterwards, or make a translation and change its role.', $error['message'] );

		$term = self::factory()->category->create();
		$this->assert_error( $this->api( 'POST', "/content/term/{$term}/translations", array(), $body ), 409, 'sitechorus_posts_only' );

		$this->assertSame( 400, $this->api( 'POST', "/content/post/{$german}/translations", array(), array( 'role' => 'market_only' ) + $body )->get_status(), 'A copy is a translation or an adapted version.' );

		$this->adapt( $german );
		$this->assert_error( $this->api( 'POST', "/content/post/{$german}/translations", array(), $body ), 409, 'sitechorus_edition_taken' );
	}

	public function test_adapting_needs_the_rights_a_copy_needs(): void {
		$german = $this->page_in( 'de', 'Entkalker' );
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->login_with_application_password( $author );

		$response = $this->api(
			'POST',
			"/content/post/{$german}/translations",
			array(),
			array(
				'edition' => 'de-at',
				'role'    => 'adaptation',
			)
		);

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( '', (string) $this->index_row( ObjectRef::post( $german ) )['group_id'] );
	}

	public function test_adapting_needs_the_right_to_read_the_version_that_is_named(): void {
		$english = $this->page_in( 'en', 'Descaler', array( 'post_status' => 'draft' ) );
		$german  = $this->page_in( 'de', 'Entkalker' );
		$this->link( $english, $german );
		$editor = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$person = get_user_by( 'id', $editor );
		$person->add_cap( 'sitechorus_translate' );
		$person->add_cap( 'edit_pages' );
		$this->login_with_application_password( $editor );
		$body = array(
			'edition' => 'de-at',
			'role'    => 'adaptation',
			'dry_run' => true,
		);

		$refused = $this->api( 'POST', "/content/post/{$english}/translations", array(), $body );
		$this->assertSame( 403, $refused->get_status(), (string) wp_json_encode( $refused->get_data() ) );
		$this->assertStringNotContainsString( 'Entkalker', (string) wp_json_encode( $refused->get_data() ), 'Nothing about the version the market shows.' );

		// The published version itself can be named.
		$this->assertSame( 200, $this->api( 'POST', "/content/post/{$german}/translations", array(), $body )->get_status() );
	}

	public function test_the_same_idempotency_key_makes_one_adapted_version(): void {
		$german  = $this->page_in( 'de', 'Entkalker' );
		$body    = array(
			'edition' => 'de-at',
			'role'    => 'adaptation',
		);
		$headers = array( 'Idempotency-Key' => 'adapt-entkalker' );
		$first   = $this->api( 'POST', "/content/post/{$german}/translations", array(), $body, $headers );
		$second  = $this->api( 'POST', "/content/post/{$german}/translations", array(), $body, $headers );

		$this->assertSame( 201, $first->get_status() );
		$this->assertSame( $this->data( $first )['post_id'], $this->data( $second )['post_id'] );
	}

	public function test_the_answer_names_a_post_as_a_post(): void {
		$post = $this->page_in( 'de', 'Roggenbrot', array( 'post_type' => 'post' ) );

		$this->assertSame( 'Changes of the German post will show on What changed, but nothing updates it automatically.', $this->adapt( $post )['summary'][1] );
	}

	public function test_hand_edits_of_the_adapted_version_are_kept_as_its_own_text(): void {
		$german = $this->page_in( 'de', 'Entkalker' );
		$copy   = $this->adapt( $german )['post_id'];
		$this->rewrite( $copy, 'Entkalker eins.', 'Entkalker in Österreich.' );

		$state = ( new Sync() )->state( Actor::system(), $copy );
		$this->assertSame( SyncState::STATUS_DRAFT, $state->status );
		$this->assertFalse( $state->needs_update );
		$this->assertCount( 1, array_filter( $state->parts, static fn ( $part ): bool => 'edited' === $part->lock ) );
	}
}
