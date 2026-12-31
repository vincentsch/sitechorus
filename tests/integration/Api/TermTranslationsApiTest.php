<?php
/**
 * Term copies and term parts over the API.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Sources\TranslationNotes;
use SiteChorus\Storage\BaselinesTable;
use SiteChorus\Storage\RecordsTable;
use SiteChorus\Tests\Support\SegmentsApiTestCase;
use WP_REST_Response;

final class TermTranslationsApiTest extends SegmentsApiTestCase {

	public function test_a_category_is_copied_with_its_parent_mapped(): void {
		$parent    = self::factory()->category->create( array( 'name' => 'Garden' ) );
		$parent_de = self::factory()->category->create( array( 'name' => 'Garten' ) );
		$linked    = $this->api(
			'POST',
			'/groups',
			array(),
			array(
				'members' => array(
					array(
						'kind' => 'term',
						'id'   => $parent,
					),
					array(
						'kind'    => 'term',
						'id'      => $parent_de,
						'edition' => 'de',
					),
				),
			)
		);
		$this->assertSame( 201, $linked->get_status() );
		$source = self::factory()->category->create(
			array(
				'name'        => 'Tomatoes',
				'description' => 'Red and round.',
				'parent'      => $parent,
			)
		);

		$dry = $this->api( 'POST', "/content/term/{$source}/translations", array( 'dry_run' => 'true' ), array( 'edition' => 'de' ) );
		$this->assertSame( 200, $dry->get_status() );
		$this->assertNull( $this->data( $dry )['term_id'] );
		$this->assertNull( $this->data( $dry )['term'] );

		$response = $this->api( 'POST', "/content/term/{$source}/translations", array(), array( 'edition' => 'de' ) );
		$data     = $this->data( $response );

		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $data ) );
		$this->assertSame(
			array(
				'source'              => $parent,
				'id'                  => $parent_de,
				'missing_translation' => false,
			),
			$data['parent']
		);
		$this->assertArrayNotHasKey( 'terms', $data );
		$this->assertArrayNotHasKey( 'post_id', $data );
		$this->assertSame( $data['term_id'], $data['term']['id'] );
		$this->assertSame( 'term', $data['term']['kind'] );
		$this->assertSame( 'de', $data['term']['edition'] );
		$this->assertSame( 'translation', $data['term']['role'] );
		$this->assertSame( $source, $data['term']['source_id'] );
		$this->assertSame( 'human', $data['term']['origin'] );
		$this->assertSame( 'up_to_date', $data['term']['status'] );
		$this->assertSame( $parent_de, get_term( (int) $data['term_id'], 'category' )->parent );
		$this->assertSame( 'tomatoes', get_term( (int) $data['term_id'], 'category' )->slug );

		$this->assert_error( $this->api( 'POST', "/content/term/{$source}/translations", array(), array( 'edition' => 'de' ) ), 409, 'sitechorus_edition_taken' );
		$this->assert_error(
			$this->api(
				'POST',
				"/content/term/{$parent}/translations",
				array(),
				array(
					'edition' => 'de',
					'method'  => 'translate',
					'source'  => 'manual',
				)
			),
			409,
			'sitechorus_term_not_updated'
		);
	}

	public function test_copying_a_term_needs_the_taxonomys_edit_terms(): void {
		$source = self::factory()->category->create( array( 'name' => 'Garden' ) );
		$this->login_with_application_password( $this->translator() );

		$this->assert_error( $this->api( 'POST', "/content/term/{$source}/translations", array(), array( 'edition' => 'de' ) ), 403, 'sitechorus_forbidden' );
		$this->assert_error( $this->put_term_parts( $source, $this->translated_term( $source ) ), 403, 'sitechorus_forbidden' );
		$this->assertSame( '', get_term_meta( $source, GroupMeta::GROUP, true ) );
	}

	public function test_changing_a_term_translation_needs_edit_term_on_it(): void {
		$source = self::factory()->tag->create( array( 'name' => 'Compost' ) );
		$this->assertSame( 200, $this->put_term_parts( $source, $this->translated_term( $source ) )->get_status() );
		$german = (int) get_term_by( 'name', 'DE Compost', 'post_tag' )->term_id;

		$translator = $this->translator();
		get_user_by( 'id', $translator )->add_cap( 'manage_categories' );
		add_filter(
			'map_meta_cap',
			static fn ( array $caps, string $cap, int $user_id, array $args ): array => 'edit_term' === $cap && (int) ( $args[0] ?? 0 ) === $german ? array( 'do_not_allow' ) : $caps,
			10,
			4
		);
		$this->login_with_application_password( $translator );

		$body = $this->translated_term( $source );

		foreach ( array( array( 'dry_run' => 'true' ), array() ) as $query ) {
			$error = $this->assert_error( $this->put_term_parts( $source, $body, 'de', $query ), 403, 'sitechorus_forbidden_objects' );
			$this->assertStringContainsString( (string) $german, (string) wp_json_encode( $error ) );
		}

		$this->assertSame( 'DE Compost', get_term( $german, 'post_tag' )->name );
	}

	public function test_an_agent_creates_a_tag_from_parts_and_later_replaces_only_the_parts_it_sends(): void {
		$source = self::factory()->tag->create(
			array(
				'name'        => 'Compost',
				'slug'        => 'compost',
				'description' => "Kitchen scraps turn into soil.\n\nTurn the heap every week.",
			)
		);

		$batch = $this->fetch_term( $source );

		$this->assertSame(
			array(
				'kind'     => 'term',
				'id'       => $source,
				'taxonomy' => 'post_tag',
				'url'      => get_term_link( $source ),
				'title'    => 'Compost',
			),
			$batch['object']
		);
		$this->assertSame( array( 'name', 'slug', 'description/text/0', 'description/text/1' ), array_column( $batch['segments'], 'key' ) );
		$this->assertSame( array( 'missing' ), array_values( array_unique( array_column( $batch['segments'], 'status' ) ) ) );
		$this->assertSame( 'title', $batch['segments'][0]['kind'] );
		$this->assertNull( $batch['translation'] );

		// A dry run creates nothing.
		$dry = $this->put_term_parts( $source, $this->translated_term( $source ), 'de', array( 'dry_run' => 'true' ) );
		$this->assertSame( 200, $dry->get_status(), (string) wp_json_encode( $dry->get_data() ) );
		$this->assertTrue( $this->data( $dry )['created'] );
		$this->assertNull( $this->data( $dry )['translation'] );
		$this->assertSame( 'missing', $this->data( $dry )['status'] );
		$this->assertSame( array( 'Create a German translation of the tag "Compost" and link it.', 'Apply 4 parts.' ), $this->data( $dry )['summary'] );
		$this->assertSame( '', get_term_meta( $source, GroupMeta::GROUP, true ) );

		$created = $this->put_term_parts( $source, $this->translated_term( $source ) );
		$data    = $this->data( $created );

		$this->assertSame( 200, $created->get_status(), (string) wp_json_encode( $data ) );
		$this->assertTrue( $data['created'] );
		$this->assertSame( array( 'name', 'slug', 'description/text/0', 'description/text/1' ), $data['applied'] );
		$this->assertSame( array(), $data['skipped'] );
		$this->assertSame( 'none', $data['structure'] );
		$this->assertSame( 'up_to_date', $data['status'] );
		$this->assertFalse( $data['needs_update'] );
		$this->assertSame( 'agent', $data['translation']['origin'] );
		$this->assertSame( 'de', $data['translation']['edition'] );
		$this->assertSame( array( 'Created a German translation of the tag "Compost" and linked it.', 'Applied 4 parts.' ), $data['summary'], 'The real call says what it did.' );
		$this->assertSame( 'DE Compost', $data['translation']['members']['de']['title'] );
		$this->assertSame( 'Compost', $data['translation']['members']['en']['title'] );

		$german = get_term( (int) $data['translation']['id'], 'post_tag' );
		$this->assertSame( 'DE Compost', $german->name );
		$this->assertSame( 'de-compost', $german->slug );
		$this->assertSame( "DE Kitchen scraps turn into soil.\n\nDE Turn the heap every week.", $german->description );
		$this->assertSame( $source, GroupMeta::read( ObjectRef::term( $german->term_id ) )['source_id'] );
		$this->assert_never_tracked();

		// The translation's parts, matched by key, without the slug.
		$existing = $this->fetch_term( $source );
		$this->assertSame( array( 'name', 'description/text/0', 'description/text/1' ), array_column( $existing['segments'], 'key' ) );
		$this->assertSame( array( 'unknown' ), array_values( array_unique( array_column( $existing['segments'], 'status' ) ) ) );
		$this->assertSame( 'DE Compost', $existing['segments'][0]['existing_translation'] );
		$this->assertSame(
			array(
				'id'           => $german->term_id,
				'status'       => 'up_to_date',
				'needs_update' => false,
				'conflicts'    => 0,
			),
			$existing['translation']
		);

		// A person edits the German description; the agent sends only the name, with one stale and one unknown part.
		wp_update_term( $german->term_id, 'post_tag', array( 'description' => "Küchenabfälle werden zu Erde.\n\nDE Turn the heap every week." ) );
		$parts   = array(
			array(
				'key'         => 'name',
				'hash'        => $existing['segments'][0]['hash'],
				'text'        => 'Kompost',
				'target_hash' => $existing['segments'][0]['target_hash'],
			),
			array(
				'key'  => 'description/text/1',
				'hash' => 'sha256:stale',
				'text' => 'Den Haufen jede Woche umsetzen.',
			),
			array(
				'key'  => 'excerpt',
				'hash' => 'sha256:x',
				'text' => 'Nichts',
			),
			array(
				'key'         => 'description/text/0',
				'hash'        => $existing['segments'][1]['hash'],
				'text'        => 'Aus Küchenabfällen wird Erde.',
				'target_hash' => $existing['segments'][1]['target_hash'],
			),
		);
		$updated = $this->put_term_parts( $source, array( 'segments' => $parts ) );
		$result  = $this->data( $updated );

		$this->assertSame( 200, $updated->get_status(), (string) wp_json_encode( $result ) );
		$this->assertFalse( $result['created'] );
		$this->assertSame( array( 'name' ), $result['applied'] );
		$this->assertSame( array( 'description/text/1', 'excerpt', 'description/text/0' ), array_column( $result['rejected'], 'key' ) );
		$this->assertSame( array( 'sitechorus_source_changed', 'sitechorus_unknown_segment', 'sitechorus_target_changed' ), array_column( $result['rejected'], 'code' ) );
		$this->assertArrayHasKey( 'next_step', $result['rejected'][0] );
		$this->assertSame( array( 'Applied 1 part.', 'Rejected 3 parts; see rejected for why.' ), $result['summary'] );

		$german = get_term( $german->term_id, 'post_tag' );
		$this->assertSame( 'Kompost', $german->name );
		$this->assertSame( 'de-compost', $german->slug, 'The slug is only translated when the translation is created.' );
		$this->assertSame( "Küchenabfälle werden zu Erde.\n\nDE Turn the heap every week.", $german->description, 'Parts not applied stay as they are.' );
		$this->assert_never_tracked();

		// Nothing applicable: refused, nothing written.
		$this->assert_error( $this->put_term_parts( $source, array( 'segments' => array( $parts[1] ) ) ), 409, 'sitechorus_segments_rejected' );
		$this->assertSame( 'Kompost', get_term( $german->term_id, 'post_tag' )->name );
	}

	public function test_the_parts_of_a_term_and_a_page_say_what_the_form_of_address_asks(): void {
		$term = self::factory()->category->create( array( 'name' => 'Garden' ) );
		$page = $this->format_post( 'blocks-post.html', 'Watering tomatoes', 'page' );

		foreach ( array(
			'formal'   => 'Address readers formally in German, as this site asks.',
			'informal' => 'Address readers informally in German, as this site asks.',
			'default'  => 'No form of address is set for German. Use the one the German pages already use, and keep it the same throughout.',
		) as $form => $sentence ) {
			$changed = $this->api(
				'PATCH',
				'/settings',
				array(),
				array(
					'translation_notes' => array(
						'de' => array(
							'form_of_address' => $form,
							'instructions'    => 'Keep product names in English.',
						),
					),
				)
			);
			$this->assertSame( 200, $changed->get_status(), (string) wp_json_encode( $changed->get_data() ) );

			$expected = array(
				'form_of_address'      => $form,
				'form_of_address_text' => $sentence,
				'instructions'         => 'Keep product names in English.',
				'lines'                => TranslationNotes::lines( ( new SettingsStore() )->get()->translation_note( 'de' ), ( new EditionRegistry() )->get( 'de' ) ),
			);
			$this->assertSame( 'Instructions from the site: Keep product names in English.', end( $expected['lines'] ) );
			$this->assertSame( $expected, $this->fetch_term( $term )['notes'], 'term: ' . $form );
			$this->assertSame( $expected, $this->fetch_all( $page, 'de', array( 'limit' => 5 ) )['pages'][0]['notes'], 'page: ' . $form );
			$this->assertSame( $expected['lines'], $this->data( $this->api( 'GET', '/editions/de' ) )['translator_lines'], 'The edition shows the exact lines its parts carry: ' . $form );
		}

		// The settings keep the choices and the instructions, never the sentences.
		$settings = $this->data( $this->api( 'GET', '/settings' ) );
		$this->assertSame(
			array(
				'form_of_address' => 'default',
				'instructions'    => 'Keep product names in English.',
				'measurements'    => 'original_first',
				'local_facts'     => 'explain',
			),
			$settings['translation_notes']['de']
		);
	}

	public function test_an_empty_description_of_the_translation_is_filled_from_the_parts(): void {
		$source = self::factory()->category->create(
			array(
				'name'        => 'Soil',
				'description' => '<strong>Dark</strong> and crumbly.',
			)
		);
		$german = (int) $this->data( $this->api( 'POST', "/content/term/{$source}/translations", array(), array( 'edition' => 'de' ) ) )['term_id'];
		wp_update_term( $german, 'category', array( 'description' => '' ) );

		$batch = $this->fetch_term( $source );
		$this->assertNull( $batch['segments'][1]['existing_translation'] );

		$response = $this->put_term_parts(
			$source,
			array(
				'segments' => array(
					array(
						'key'  => $batch['segments'][1]['key'],
						'hash' => $batch['segments'][1]['hash'],
						'text' => '<1>Dunkel</1> und krümelig.',
					),
				),
			)
		);

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( '<strong>Dunkel</strong> und krümelig.', get_term( $german, 'category' )->description );
		$this->assertSame( 'Soil', get_term( $german, 'category' )->name );
	}

	public function test_the_routes_that_need_tracking_answer_that_terms_are_edited_directly(): void {
		$source = self::factory()->category->create( array( 'name' => 'Garden' ) );
		$this->api( 'POST', "/content/term/{$source}/translations", array(), array( 'edition' => 'de' ) );

		$error = $this->assert_error( $this->api( 'GET', "/content/term/{$source}/sync", array( 'edition' => 'de' ) ), 409, 'sitechorus_segments_unsupported' );
		$this->assertSame( 'GET', $error['data']['next_step']['api']['method'] );
		$this->assertSame( "/content/term/{$source}", $error['data']['next_step']['api']['path'] );
		$this->assertStringContainsString( 'edited directly', $error['message'] );

		$this->assert_error( $this->api( 'POST', "/content/term/{$source}/mark-up-to-date", array(), array( 'edition' => 'de' ) ), 409, 'sitechorus_segments_unsupported' );
		$this->assert_error(
			$this->api(
				'POST',
				"/content/term/{$source}/conflicts",
				array(),
				array(
					'edition'    => 'de',
					'key'        => 'name',
					'resolution' => 'keep',
				)
			),
			409,
			'sitechorus_segments_unsupported'
		);
		$this->assert_error(
			$this->api(
				'POST',
				"/content/term/{$source}/sync",
				array(),
				array(
					'edition' => 'de',
					'pending' => 'apply',
				)
			),
			409,
			'sitechorus_segments_unsupported'
		);
		$this->assert_never_tracked();
	}

	public function test_a_term_cursor_belongs_to_the_term(): void {
		$source = self::factory()->category->create(
			array(
				'name'        => 'Garden',
				'description' => "One.\n\nTwo.\n\nThree.",
			)
		);

		$first = $this->data(
			$this->api(
				'GET',
				"/content/term/{$source}/segments",
				array(
					'edition' => 'de',
					'limit'   => 2,
				)
			)
		);
		$this->assertSame( array( 'name', 'slug' ), array_column( $first['segments'], 'key' ) );
		$this->assertNotNull( $first['next_cursor'] );

		$second = $this->data(
			$this->api(
				'GET',
				"/content/term/{$source}/segments",
				array(
					'edition' => 'de',
					'limit'   => 2,
					'cursor'  => $first['next_cursor'],
				)
			)
		);
		$this->assertSame( $first['batch_id'], $second['batch_id'] );
		$this->assertSame( array( 'description/text/0', 'description/text/1' ), array_column( $second['segments'], 'key' ) );

		$post = self::factory()->post->create();
		$this->assert_error(
			$this->api(
				'GET',
				"/content/post/{$post}/segments",
				array(
					'edition' => 'de',
					'cursor'  => $first['next_cursor'],
				)
			),
			400,
			'sitechorus_invalid_cursor'
		);
	}

	/**
	 * Every part of a term's batch, in one page.
	 *
	 * @param int    $source  Source term.
	 * @param string $edition Edition.
	 * @return array<string,mixed>
	 */
	private function fetch_term( int $source, string $edition = 'de' ): array {
		$response = $this->api(
			'GET',
			"/content/term/{$source}/segments",
			array(
				'edition' => $edition,
				'limit'   => 200,
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $this->data( $response );
	}

	/**
	 * Every part of a term translated ("DE " in front, "de-" for the slug).
	 *
	 * @param int $source Source term.
	 * @return array<string,mixed>
	 */
	private function translated_term( int $source ): array {
		$batch = $this->fetch_term( $source );

		return array(
			'batch_id'           => $batch['batch_id'],
			'source_fingerprint' => $batch['source_fingerprint'],
			'segments'           => $this->translated( $batch['segments'] ),
		);
	}

	/**
	 * Send a term's parts back.
	 *
	 * @param int                 $source  Source term.
	 * @param array<string,mixed> $body    Body; a `batch_id` is added when missing.
	 * @param string              $edition Edition.
	 * @param array<string,mixed> $query   Query parameters.
	 * @return WP_REST_Response
	 */
	private function put_term_parts( int $source, array $body, string $edition = 'de', array $query = array() ): WP_REST_Response {
		return $this->api( 'PUT', "/content/term/{$source}/translations/{$edition}/segments", $query, $body + array( 'batch_id' => 'batch' ) );
	}

	/**
	 * No record or baseline exists: terms are never tracked.
	 */
	private function assert_never_tracked(): void {
		global $wpdb;

		$this->assertSame( 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . ( new RecordsTable() )->name() ) );
		$this->assertSame( 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . ( new BaselinesTable() )->name() ) );
	}
}
