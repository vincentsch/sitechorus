<?php
/**
 * Integration tests: where a translation came from, and who wrote its parts.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Sync;

use SiteChorus\Admin\PartForms;
use SiteChorus\Admin\Screens;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Sync\Sync;
use SiteChorus\Tests\Support\PartScreensTestCase;

/**
 * `_sitechorus_origin` is written once, when a translation is made, and
 * "Translated by" reads it; the writer of each part (`updated_by`) is
 * `manual` for a person in their browser and `agent` for a tool.
 */
final class ProvenanceTest extends PartScreensTestCase {

	public function test_a_part_saved_side_by_side_is_the_persons_and_keeps_translated_by(): void {
		list( $source, $target ) = $this->translated_post();
		$key                     = $this->key_of( $source, 'Water the roots' );
		$before                  = $this->translated_by( $source );

		$this->assertSame( 'Translated by a coding agent', $before, 'The parts came through the parts workflow.' );

		$fields = $this->editor_fields( $this->render( Screens::COMPARE, $this->query( $source ) ), $key );
		$this->submit( Screens::COMPARE, $this->query( $source ), $fields + array( 'text' => 'Gieße die Wurzeln.' ) );

		$this->assertSame( 'manual', $this->record_of( $target )->updated_by, 'The side by side form writes as the person.' );
		$this->assertSame( GroupMeta::ORIGIN_AGENT, $this->origin_of( $target ), 'The origin stays.' );

		$entry = ( new ActivityLog() )->recent( Actor::system(), 1 )[0];
		$this->assertSame( 'parts_saved', $entry['action'] );
		$this->assertSame( $this->person, $entry['user_id'] );
		$this->assertSame( 'admin', $entry['channel'] );
		$this->assertSame( $before, $this->translated_by( $source ), 'A save by hand does not change who translated it.' );
	}

	public function test_the_compare_script_saves_as_the_person_and_a_token_as_an_agent(): void {
		list( $source, $target ) = $this->translated_post();

		// The compare script: the person's cookie and a REST nonce.
		unset( $GLOBALS['wp_rest_application_password_uuid'] );
		$GLOBALS['wp_rest_auth_cookie'] = true;
		wp_set_current_user( $this->person );

		try {
			$response = $this->put_parts( $source, $this->one_part( $source, 'Water the roots', 'Gieße die Wurzeln.' ) );
		} finally {
			unset( $GLOBALS['wp_rest_auth_cookie'] );
		}

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'manual', $this->record_of( $target )->updated_by );
		$this->assertSame( $this->person, ( new ActivityLog() )->recent( Actor::system(), 1 )[0]['user_id'] );

		// The same request from a tool with a token is an agent's, even marked as edited by hand.
		$token    = $this->device_login( $this->person )['access_token'];
		$response = $this->bearer( (string) $token, 'PUT', "/content/post/{$source}/translations/de/segments", array(), $this->one_part( $source, 'Check pots', 'Töpfe täglich prüfen.' ) );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'agent', $this->record_of( $target )->updated_by );
		$this->assertSame( GroupMeta::ORIGIN_AGENT, $this->origin_of( $target ) );
		$this->assertStringContainsString( 'Töpfe täglich prüfen.', get_post_field( 'post_content', $target ) );
	}

	public function test_a_runs_copy_is_the_machines_and_later_writers_never_change_it(): void {
		$source = $this->tomatoes();
		$this->work( $this->start_ai( array( $source ) ) );
		$target = (int) ( new Sync() )->member_for( $source, 'de' )?->ref->id;

		$this->assertGreaterThan( 0, $target );
		$this->assertSame( 'machine:wordpress-ai', $this->origin_of( $target ) );
		$this->assertSame( 'Translated by WordPress AI', $this->translated_by( $source ) );

		// A part saved by hand, then a decision kept: still WordPress AI's translation.
		$key    = $this->key_of( $source, 'Water the roots' );
		$fields = $this->editor_fields( $this->render( Screens::COMPARE, $this->query( $source ) ), $key );
		$this->submit( Screens::COMPARE, $this->query( $source ), $fields + array( 'text' => 'Meine eigenen Worte.' ) );
		$this->assertSame( 'Translated by WordPress AI', $this->translated_by( $source ) );

		$this->change_original( $source, 'Water the roots, never the leaves.', 'Water the roots, never ever the leaves.' );
		$redirect = $this->submit(
			Screens::COMPARE,
			$this->query( $source ),
			array(
				'sitechorus_action' => PartForms::KEEP,
				'key'               => $key,
			)
		);
		$this->assertStringContainsString( 'notice=kept', (string) $redirect );
		$this->assertSame( 'machine:wordpress-ai', $this->origin_of( $target ) );
		$this->assertSame( 'Translated by WordPress AI', $this->translated_by( $source ), 'Keep mine does not change who translated it.' );

		// An agent writing into it later does not either.
		( new Sync() )->apply_parts( Actor::system(), $source, 'de', $this->one_part( $source, 'Check pots', 'Töpfe prüfen.' )['segments'] );
		$this->assertSame( 'machine:wordpress-ai', $this->origin_of( $target ) );
	}

	public function test_a_persons_copy_is_human_until_a_run_translates_it(): void {
		$source = $this->tomatoes();
		$target = $this->copy( $source );

		$this->assertSame( GroupMeta::ORIGIN_HUMAN, $this->origin_of( $target ) );
		$this->assertSame( 'Translated by hand', $this->translated_by( $source ) );

		// Copy now, translate later: the first run that delivers text makes it the run's.
		$this->change_original( $source, 'Water the roots, never the leaves.', 'Water the roots in the morning.' );
		$this->work( $this->start_ai( array( $source ) ) );

		$this->assertSame( 'machine:wordpress-ai', $this->origin_of( $target ) );
		$this->assertSame( 'Translated by WordPress AI', $this->translated_by( $source ) );
	}

	public function test_a_copy_a_person_edited_stays_human(): void {
		$source = $this->tomatoes();
		$target = $this->copy( $source );
		$key    = $this->key_of( $source, 'Check pots' );
		$fields = $this->editor_fields( $this->render( Screens::COMPARE, $this->query( $source ) ), $key );
		$this->submit( Screens::COMPARE, $this->query( $source ), $fields + array( 'text' => 'Töpfe täglich prüfen.' ) );

		$this->assertSame( GroupMeta::ORIGIN_HUMAN, $this->origin_of( $target ) );
		$this->assertSame( 'manual', $this->record_of( $target )->updated_by );
		$this->assertSame( 'Translated by hand', $this->translated_by( $source ) );
	}

	public function test_an_agents_first_apply_makes_an_agents_translation(): void {
		$source = $this->tomatoes();
		$token  = $this->device_login( $this->person )['access_token'];
		$parts  = array();

		foreach ( $this->segmented( $source )->segments() as $segment ) {
			$parts[] = array(
				'key'  => $segment->key,
				'hash' => $segment->hash,
				'text' => 'slug' === $segment->key ? 'de-' . $segment->text : 'DE ' . $segment->text,
			);
		}

		$response = $this->bearer(
			(string) $token,
			'PUT',
			"/content/post/{$source}/translations/de/segments",
			array(),
			array(
				'batch_id' => 'batch',
				'segments' => $parts,
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		$target = (int) ( new Sync() )->member_for( $source, 'de' )?->ref->id;
		$this->assertSame( GroupMeta::ORIGIN_AGENT, $this->origin_of( $target ) );
		$this->assertSame( 'agent', $this->record_of( $target )->updated_by );
	}

	public function test_a_term_made_from_parts_takes_the_origin_of_its_writer(): void {
		$english = self::factory()->category->create_and_get( array( 'name' => 'Garden' ) );
		$this->assertInstanceOf( \WP_Term::class, $english );
		$parts = array( $this->term_name_part( $english->term_id, 'Garten' ) );

		// A person in their browser.
		unset( $GLOBALS['wp_rest_application_password_uuid'] );
		$GLOBALS['wp_rest_auth_cookie'] = true;
		wp_set_current_user( $this->person );

		try {
			$response = $this->api(
				'PUT',
				"/content/term/{$english->term_id}/translations/de/segments",
				array(),
				array(
					'batch_id'       => 'batch',
					'segments'       => $parts,
					'edited_by_hand' => true,
				)
			);
		} finally {
			unset( $GLOBALS['wp_rest_auth_cookie'] );
		}

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$german = (int) $this->data( $response )['translation']['id'];
		$this->assertSame( GroupMeta::ORIGIN_HUMAN, $this->origin_of_term( $german ) );

		// A tool with a token marking its text as edited by hand is still an agent.
		$tags  = self::factory()->tag->create_and_get( array( 'name' => 'Seeds' ) );
		$token = $this->device_login( $this->person )['access_token'];
		$this->assertInstanceOf( \WP_Term::class, $tags );

		$response = $this->bearer(
			(string) $token,
			'PUT',
			"/content/term/{$tags->term_id}/translations/de/segments",
			array(),
			array(
				'batch_id'       => 'batch',
				'segments'       => array( $this->term_name_part( $tags->term_id, 'Saatgut' ) ),
				'edited_by_hand' => true,
			)
		);

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( GroupMeta::ORIGIN_AGENT, $this->origin_of_term( (int) $this->data( $response )['translation']['id'] ) );
	}

	/**
	 * The English post of `translated_post()`, without a translation.
	 *
	 * @return int
	 */
	private function tomatoes(): int {
		return self::factory()->post->create(
			array(
				'post_title'   => 'Watering tomatoes',
				'post_status'  => 'publish',
				'post_author'  => $this->person,
				'post_content' => "<!-- wp:paragraph -->\n<p>Tomatoes need a lot of water in summer.</p>\n<!-- /wp:paragraph -->\n\n"
					. "<!-- wp:paragraph -->\n<p>Water the roots, never the leaves.</p>\n<!-- /wp:paragraph -->\n\n"
					. "<!-- wp:list -->\n<ul class=\"wp-block-list\"><!-- wp:list-item -->\n<li>Check pots every day.</li>\n<!-- /wp:list-item --></ul>\n<!-- /wp:list -->",
			)
		);
	}

	/**
	 * A request body with one part of the original, translated.
	 *
	 * @param int    $source Original.
	 * @param string $phrase Text in the part.
	 * @param string $text   New text.
	 * @return array{batch_id:string,segments:list<array{key:string,hash:string,text:string}>,edited_by_hand:bool}
	 */
	private function one_part( int $source, string $phrase, string $text ): array {
		foreach ( $this->segmented( $source )->segments() as $segment ) {
			if ( str_contains( $segment->text, $phrase ) ) {
				return array(
					'batch_id'       => 'batch',
					'segments'       => array(
						array(
							'key'  => $segment->key,
							'hash' => $segment->hash,
							'text' => $text,
						),
					),
					'edited_by_hand' => true,
				);
			}
		}

		$this->fail( 'No part contains "' . $phrase . '".' );
	}

	/**
	 * The name part of a term, translated.
	 *
	 * @param int    $term_id Term.
	 * @param string $text    Translated name.
	 * @return array{key:string,hash:string,text:string}
	 */
	private function term_name_part( int $term_id, string $text ): array {
		$response = $this->api( 'GET', "/content/term/{$term_id}/segments", array( 'edition' => 'de' ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		foreach ( $this->data( $response )['segments'] as $segment ) {
			if ( 'name' === $segment['key'] ) {
				return array(
					'key'  => 'name',
					'hash' => (string) $segment['hash'],
					'text' => $text,
				);
			}
		}

		$this->fail( 'The term has no name part.' );
	}

	/**
	 * "Translated by …" from the side by side header.
	 *
	 * @param int $source Original.
	 * @return string
	 */
	private function translated_by( int $source ): string {
		$text = $this->text( $this->render( Screens::COMPARE, $this->query( $source ) ) );
		$this->assertMatchesRegularExpression( '/Translated by [^.]+? on /', $text );
		preg_match( '/(Translated by [^.]+?) on /', $text, $match );

		return $match[1];
	}

	/**
	 * The stored origin of a post.
	 *
	 * @param int $post_id Post.
	 * @return string|null
	 */
	private function origin_of( int $post_id ): ?string {
		return GroupMeta::read( ObjectRef::post( $post_id ) )['origin'];
	}

	/**
	 * The stored origin of a term.
	 *
	 * @param int $term_id Term.
	 * @return string|null
	 */
	private function origin_of_term( int $term_id ): ?string {
		return GroupMeta::read( ObjectRef::term( $term_id ) )['origin'];
	}

	/**
	 * The record of a translation.
	 *
	 * @param int $target Translation.
	 * @return \SiteChorus\Sync\Record
	 */
	private function record_of( int $target ): \SiteChorus\Sync\Record {
		$record = ( new Sync() )->tracking()->record( $target );
		$this->assertNotNull( $record );

		return $record;
	}
}
