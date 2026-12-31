<?php
/**
 * Moving content between editions keeps addresses unique.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use SiteChorus\Cli\Output;
use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Security\Actor;
use SiteChorus\Support\ServiceError;
use SiteChorus\Tests\Support\ApiTestCase;

final class AddressConflictsApiTest extends ApiTestCase {

	private int $english;
	private int $german;

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German' );
		$this->set_permalink_structure( '/%postname%/' );
		$this->login_with_application_password( $this->admin() );

		$this->english = $this->post_in( 'en', 'tomatoes' );
		$this->german  = $this->post_in( 'de', 'tomatoes' );
	}

	/**
	 * A published post in an edition.
	 *
	 * @param string $edition Edition ID.
	 * @param string $slug    Slug.
	 * @param string $type    Post type.
	 * @return int
	 */
	private function post_in( string $edition, string $slug, string $type = 'post' ): int {
		return EditionContext::creating_in(
			$edition,
			fn (): int => self::factory()->post->create(
				array(
					'post_name'   => $slug,
					'post_type'   => $type,
					'post_status' => 'publish',
				)
			)
		);
	}

	public function test_linking_with_an_edition_refuses_a_taken_slug(): void {
		$salad  = $this->post_in( 'de', 'salat' );
		$before = $this->snapshot();

		foreach ( array( array( 'dry_run' => 'true' ), array() ) as $query ) {
			$response = $this->api(
				'POST',
				'/groups',
				$query,
				array(
					'members' => array(
						array(
							'kind' => 'post',
							'id'   => $salad,
						),
						array(
							'kind'    => 'post',
							'id'      => $this->german,
							'edition' => 'en',
						),
					),
				)
			);

			$data = $this->assert_error( $response, 409, 'sitechorus_slug_taken' );
			$this->assertSame( 'Another English post already uses the address /tomatoes/.', $data['message'] );
			$this->assertSame(
				array(
					array(
						'object'         => array(
							'kind' => 'post',
							'id'   => $this->german,
						),
						'slug'           => 'tomatoes',
						'edition'        => 'en',
						'conflicts_with' => array(
							'kind' => 'post',
							'id'   => $this->english,
						),
					),
				),
				$data['data']['details']['conflicts']
			);
			$this->assertSame( 'Change the address of one of them, then try again.', $data['data']['next_step']['text'] );
		}//end foreach

		$this->assertSame( $before, $this->snapshot(), 'Nothing changed.' );
	}

	public function test_assigning_an_edition_refuses_a_taken_slug(): void {
		try {
			( new EditionAssignments() )->assign( Actor::system(), ObjectRef::post( $this->german ), 'en', true );
			$this->fail( 'The move was not refused.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_slug_taken', $error->error_code );
		}

		$this->assertSame( 'de', $this->edition_of( ObjectRef::post( $this->german ) ) );
		$this->assertSame( 'tomatoes', get_post( $this->german )->post_name, 'Published slugs are never renamed.' );

		$free = $this->post_in( 'de', 'tomaten' );
		$this->assertTrue( ( new EditionAssignments() )->assign( Actor::system(), ObjectRef::post( $free ), 'en' )['changed'] );
	}

	public function test_deleting_an_edition_lists_every_conflict_and_changes_nothing(): void {
		$en_page = $this->post_in( 'en', 'blog', 'page' );
		$de_page = $this->post_in( 'de', 'blog', 'page' );
		$this->post_in( 'de', 'only-german' );
		$en_term = (int) EditionContext::creating_in( 'en', static fn () => wp_insert_term( 'Garten', 'category' ) )['term_id'];
		$de_term = (int) EditionContext::creating_in( 'de', static fn () => wp_insert_term( 'Garten', 'category', array( 'slug' => 'garten-de' ) ) )['term_id'];
		$before  = $this->snapshot();

		foreach ( array( array( 'dry_run' => 'true' ), array() ) as $query ) {
			$data = $this->assert_error(
				$this->api( 'DELETE', '/editions/de', $query + array( 'reassign_to' => 'en' ) ),
				409,
				'sitechorus_slug_taken'
			);

			$conflicts = array_map(
				static fn ( array $conflict ): string => $conflict['object']['kind'] . ':' . $conflict['object']['id'] . '>' . $conflict['conflicts_with']['id'],
				$data['data']['details']['conflicts']
			);
			sort( $conflicts );
			$expected = array( 'post:' . $this->german . '>' . $this->english, 'post:' . $de_page . '>' . $en_page, 'term:' . $de_term . '>' . $en_term );
			sort( $expected );

			$this->assertSame( $expected, $conflicts, 'A term with the same name collides too.' );
			$this->assertSame( '3 posts and terms would share their addresses with other English ones.', $data['message'] );
		}

		$this->assertSame( $before, $this->snapshot() );
		$this->assertNotNull( $this->data( $this->api( 'GET', '/editions/de' ) )['id'] ?? null );
	}

	public function tear_down(): void {
		$this->set_permalink_structure( '' );

		parent::tear_down();
	}

	public function test_the_cli_exits_with_2_for_a_taken_slug(): void {
		$this->assertSame( 2, Output::exit_code( ServiceError::refused( 'sitechorus_slug_taken', 'Taken.' ) ) );
	}
}
