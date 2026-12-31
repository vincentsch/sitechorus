<?php
/**
 * Posts translated before their categories and tags get them as soon as
 * the terms have a version in their language, by agents' parts and links.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use SiteChorus\Content\TermCopier;
use SiteChorus\Content\WaitingTerms;
use SiteChorus\Editions\EditionService;
use SiteChorus\Security\Actor;
use SiteChorus\Sync\Sync;
use SiteChorus\Sync\TermParts;
use SiteChorus\Tests\Support\SegmentsApiTestCase;
use WP_REST_Response;

final class WaitingTermsApiTest extends SegmentsApiTestCase {

	public function test_a_post_an_agent_translated_gets_its_category_when_an_agent_translates_the_category(): void {
		$garden = self::factory()->category->create( array( 'name' => 'Garden' ) );
		$post   = $this->post_in( 'Watering tomatoes', array( $garden ) );

		$this->translate_over_api( $post );
		$german = $this->german_post( $post );

		$this->assertNotContains( $garden, wp_get_post_categories( $german ), 'The English category is never put on the German post.' );
		$this->assertSame( array( (string) $garden ), get_post_meta( $german, WaitingTerms::META, false ), 'It waits for the category.' );

		// A dry run of the category's parts says what would happen and changes nothing.
		$dry = $this->put_term_parts( $garden, array( 'dry_run' => 'true' ) );
		$this->assertSame( 200, $dry->get_status(), (string) wp_json_encode( $dry->get_data() ) );
		$this->assertContains( 'Add it to 1 German post that is waiting for it.', $this->data( $dry )['summary'] );
		$this->assertNull( ( new TermParts() )->member_for( $garden, 'de' ) );
		$this->assertSame( array( (string) $garden ), get_post_meta( $german, WaitingTerms::META, false ) );

		$response = $this->put_term_parts( $garden );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		$de_garden = (int) ( new TermParts() )->member_for( $garden, 'de' )?->ref->id;

		$this->assertContains( 'Added it to 1 German post that was waiting for it.', $this->data( $response )['summary'] );
		$this->assertSame( array( $de_garden ), wp_get_post_categories( $german ), 'The post carries the German category, and the default category of the main language is gone.' );
		$this->assertSame( array(), get_post_meta( $german, WaitingTerms::META, false ) );
	}

	public function test_a_post_waiting_for_a_tag_gets_it_when_a_person_links_a_german_tag_they_wrote(): void {
		$compost = self::factory()->tag->create( array( 'name' => 'Compost' ) );
		$post    = $this->post_in( 'Making compost', array(), array( $compost ) );

		$this->translate_over_api( $post );
		$german  = $this->german_post( $post );
		$kompost = self::factory()->tag->create( array( 'name' => 'Kompost' ) );
		$members = array(
			array(
				'kind' => 'term',
				'id'   => $compost,
			),
			array(
				'kind'    => 'term',
				'id'      => $kompost,
				'edition' => 'de',
			),
		);

		$dry = $this->api( 'POST', '/groups', array( 'dry_run' => 'true' ), array( 'members' => $members ) );
		$this->assertSame( 200, $dry->get_status(), (string) wp_json_encode( $dry->get_data() ) );
		$this->assertContains( 'Add "Kompost" to 1 German post that is waiting for it.', $this->data( $dry )['summary'] );
		$this->assertSame( array(), wp_get_post_terms( $german, 'post_tag', array( 'fields' => 'ids' ) ), 'The dry run changes nothing.' );

		$linked = $this->api( 'POST', '/groups', array(), array( 'members' => $members ) );
		$this->assertSame( 201, $linked->get_status(), (string) wp_json_encode( $linked->get_data() ) );
		$this->assertContains( 'Added "Kompost" to 1 German post that was waiting for it.', $this->data( $linked )['summary'] );
		$this->assertSame( array( $kompost ), wp_get_post_terms( $german, 'post_tag', array( 'fields' => 'ids' ) ) );
	}

	public function test_the_default_category_of_the_main_language_goes_once_the_german_version_of_the_original_category_exists(): void {
		$default = (int) get_option( 'default_category' );
		$post    = $this->post_in( 'Notes', array( $default ) );

		$this->translate_over_api( $post );
		$german = $this->german_post( $post );

		$this->assertSame( array( $default ), wp_get_post_categories( $german ), 'Until then the German post sits in the default category of the main language.' );

		$response = $this->api( 'POST', "/content/term/{$default}/translations", array(), array( 'edition' => 'de' ) );
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'waiting_posts', $this->data( $response ), 'The copy route\'s answer keeps its shape.' );

		$this->assertSame( array( (int) $this->data( $response )['term_id'] ), wp_get_post_categories( $german ), 'It carries the German version and no longer the main language\'s.' );
	}

	public function test_what_a_person_did_stays(): void {
		$garden = self::factory()->category->create( array( 'name' => 'Garden' ) );
		$beds   = self::factory()->category->create( array( 'name' => 'Beds' ) );
		$post   = $this->post_in( 'Raised beds', array( $garden, $beds ) );

		$this->translate_over_api( $post );
		$german = $this->german_post( $post );

		// A person files the German post under a German category of their own, and the original leaves "Beds".
		$picked = self::factory()->category->create( array( 'name' => 'Handverlesen' ) );
		$moved  = $this->api( 'PATCH', "/content/term/{$picked}", array(), array( 'edition' => 'de' ) );
		$this->assertSame( 200, $moved->get_status(), (string) wp_json_encode( $moved->get_data() ) );
		wp_set_post_categories( $german, array( $picked ), true );
		wp_remove_object_terms( $post, $beds, 'category' );

		foreach ( array( $garden, $beds ) as $term ) {
			$this->assertSame( 201, $this->api( 'POST', "/content/term/{$term}/translations", array(), array( 'edition' => 'de' ) )->get_status() );
		}

		$de_garden = (int) ( new TermParts() )->member_for( $garden, 'de' )?->ref->id;
		$de_beds   = (int) ( new TermParts() )->member_for( $beds, 'de' )?->ref->id;
		$carried   = wp_get_post_categories( $german );

		$this->assertContains( $picked, $carried, 'The category the person set stays.' );
		$this->assertContains( $de_garden, $carried );
		$this->assertNotContains( $de_beds, $carried, 'A category the original no longer has is not added.' );
		$this->assertNotContains( (int) get_option( 'default_category' ), $carried );
		$this->assertSame( array(), get_post_meta( $german, WaitingTerms::META, false ) );
	}

	public function test_a_version_wordpress_does_not_add_leaves_the_post_waiting_with_its_stand_in(): void {
		$garden  = self::factory()->category->create( array( 'name' => 'Garden' ) );
		$default = (int) get_option( 'default_category' );
		$post    = $this->post_in( 'Watering tomatoes', array( $garden ) );

		$this->translate_over_api( $post );
		$german = $this->german_post( $post );
		$this->assertSame( array( $default ), wp_get_post_categories( $german ) );

		// German is hidden, and its category is made in a request that hides hidden languages from WordPress's own term lookups.
		( new EditionService() )->hide( Actor::system(), 'de' );
		$user = get_current_user_id();
		wp_set_current_user( 0 );

		try {
			$report = ( new TermCopier() )->create( Actor::system(), $garden, 'de' );
		} finally {
			wp_set_current_user( $user );
		}

		$this->assertNotNull( ( new TermParts() )->member_for( $garden, 'de' ), 'The German category exists.' );
		$this->assertSame( 0, $report['waiting_posts'], 'No post counts as having got it.' );
		$this->assertSame( array( $default ), wp_get_post_categories( $german ), 'The post keeps its stand-in instead of ending up without a category.' );
		$this->assertSame( array( (string) $garden ), get_post_meta( $german, WaitingTerms::META, false ), 'It still waits.' );
	}

	/**
	 * A published post with blocks in categories and tags.
	 *
	 * @param string    $title      Title.
	 * @param list<int> $categories Categories.
	 * @param list<int> $tags       Tags.
	 * @return int
	 */
	private function post_in( string $title, array $categories, array $tags = array() ): int {
		$post = self::factory()->post->create(
			array(
				'post_title'   => $title,
				'post_status'  => 'publish',
				'post_content' => "<!-- wp:paragraph -->\n<p>{$title} in the garden.</p>\n<!-- /wp:paragraph -->",
			)
		);

		if ( array() !== $categories ) {
			wp_set_post_categories( $post, $categories );
		}

		if ( array() !== $tags ) {
			wp_set_post_terms( $post, $tags, 'post_tag' );
		}

		return $post;
	}

	/**
	 * The German translation of a post.
	 *
	 * @param int $post Post.
	 * @return int
	 */
	private function german_post( int $post ): int {
		$member = ( new Sync() )->member_for( $post, 'de' );
		$this->assertNotNull( $member );

		return $member->ref->id;
	}

	/**
	 * Send every part of a term translated ("DE " in front, "de-" for the slug).
	 *
	 * @param int                  $source Source term.
	 * @param array<string,string> $query  Query parameters.
	 * @return WP_REST_Response
	 */
	private function put_term_parts( int $source, array $query = array() ): WP_REST_Response {
		$response = $this->api(
			'GET',
			"/content/term/{$source}/segments",
			array(
				'edition' => 'de',
				'limit'   => 200,
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$batch = $this->data( $response );

		return $this->api(
			'PUT',
			"/content/term/{$source}/translations/de/segments",
			$query,
			array(
				'batch_id'           => $batch['batch_id'],
				'source_fingerprint' => $batch['source_fingerprint'],
				'segments'           => $this->translated( $batch['segments'] ),
			)
		);
	}
}
