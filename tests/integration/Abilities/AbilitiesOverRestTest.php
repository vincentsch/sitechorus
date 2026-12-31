<?php
/**
 * Running the SiteChorus abilities through WordPress's own REST routes.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Abilities;

use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Tests\Support\AbilitiesTestCase;
use WP_REST_Request;
use WP_REST_Response;

final class AbilitiesOverRestTest extends AbilitiesTestCase {

	/**
	 * Run an ability through `wp-abilities/v1`, with the method WordPress
	 * expects for its annotations: GET for reads, POST for the others.
	 *
	 * @param string              $name  Ability name.
	 * @param array<string,mixed> $input Input.
	 * @return WP_REST_Response
	 */
	private function run_over_rest( string $name, array $input = array() ): WP_REST_Response {
		$read    = true === wp_get_ability( $name )->get_meta_item( 'annotations' )['readonly'];
		$request = new WP_REST_Request( $read ? 'GET' : 'POST', '/wp-abilities/v1/abilities/' . $name . '/run' );

		if ( $read ) {
			$request->set_query_params( array() === $input ? array() : array( 'input' => $input ) );
		} else {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( array( 'input' => (object) $input ) ) );
		}

		return rest_ensure_response( $this->server->dispatch( $request ) );
	}

	public function test_a_translator_runs_the_translation_abilities_but_cannot_launch_a_language_or_place_the_switcher(): void {
		$this->add_edition( 'fr', 'French', false );
		$post = $this->format_post( 'blocks-post.html' );
		wp_set_current_user( $this->translator() );

		$listed = $this->server->dispatch( new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities' ) );
		$this->assertSame( 200, $listed->get_status() );
		$this->assertCount( 21, array_filter( array_column( $listed->get_data(), 'name' ), static fn ( string $name ): bool => str_starts_with( $name, 'sitechorus/' ) ) );

		$status = $this->run_over_rest( 'sitechorus/get-status' );
		$this->assertSame( 200, $status->get_status(), (string) wp_json_encode( $status->get_data() ) );

		$parts = $this->run_over_rest(
			'sitechorus/get-segments',
			array(
				'kind'    => 'post',
				'id'      => $post,
				'edition' => 'de',
			)
		);
		$this->assertSame( 200, $parts->get_status(), (string) wp_json_encode( $parts->get_data() ) );
		$this->assertNotEmpty( json_decode( (string) wp_json_encode( $parts->get_data() ), true )['segments'] );

		$estimate = $this->run_over_rest(
			'sitechorus/estimate-job',
			array(
				'selection' => array( 'ids' => array( $post ) ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		);
		$this->assertSame( 200, $estimate->get_status(), (string) wp_json_encode( $estimate->get_data() ) );

		foreach ( array(
			'sitechorus/launch-edition' => array(
				'id'      => 'fr',
				'confirm' => true,
			),
			'sitechorus/place-switcher' => array( 'placement' => 'header' ),
		) as $name => $input ) {
			$refused = $this->run_over_rest( $name, $input );
			$this->assertSame( 403, $refused->get_status(), $name );
			$this->assertSame( 'rest_ability_cannot_execute', $refused->get_data()['code'], $name );
		}

		$this->assertFalse( ( new EditionRegistry() )->get( 'fr' )->is_live() );

		// Nobody logged in may not run any.
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->run_over_rest( 'sitechorus/get-status' )->get_status() );
	}

	public function test_running_an_ability_never_asks_the_sites_filter_for_the_language_of_a_rest_write(): void {
		$this->add_edition( 'fr', 'French', false );
		$asked = 0;
		$count = static function ( mixed $edition ) use ( &$asked ): mixed {
			++$asked;

			return $edition;
		};
		add_filter( 'sitechorus_rest_edition', $count );

		try {
			$this->assertSame( 200, $this->run_over_rest( 'sitechorus/get-status' )->get_status() );
			$launched = $this->run_over_rest(
				'sitechorus/launch-edition',
				array(
					'id'      => 'fr',
					'confirm' => true,
				)
			);
			$this->assertSame( 200, $launched->get_status(), (string) wp_json_encode( $launched->get_data() ) );
		} finally {
			remove_filter( 'sitechorus_rest_edition', $count );
		}

		$this->assertSame( 0, $asked, 'The filter is for new posts and terms of WordPress\'s own routes.' );
	}

	public function test_a_manager_launches_a_language_only_with_confirm(): void {
		$this->add_edition( 'fr', 'French', false );

		$refused = $this->run_over_rest( 'sitechorus/launch-edition', array( 'id' => 'fr' ) );
		$data    = json_decode( (string) wp_json_encode( $refused->get_data() ), true );

		$this->assertSame( 400, $refused->get_status() );
		$this->assertSame( 'sitechorus_confirmation_required', $data['code'] );
		$this->assertMatchesRegularExpression( '/^[0-9A-HJKMNP-TV-Z]{26}$/', $data['data']['request_id'] );
		$this->assertStringEndsWith( $data['data']['next_step']['text'], $data['message'] );
		$this->assertFalse( ( new EditionRegistry() )->get( 'fr' )->is_live() );

		$launched = $this->run_over_rest(
			'sitechorus/launch-edition',
			array(
				'id'      => 'fr',
				'confirm' => true,
			)
		);
		$this->assertSame( 200, $launched->get_status(), (string) wp_json_encode( $launched->get_data() ) );
		$this->assertTrue( ( new EditionRegistry() )->get( 'fr' )->is_live() );

		$menu     = wp_create_nav_menu( 'Main menu' );
		$switcher = $this->run_over_rest(
			'sitechorus/place-switcher',
			array(
				'placement' => 'menu',
				'menu_id'   => $menu,
			)
		);
		$this->assertSame( 200, $switcher->get_status(), (string) wp_json_encode( $switcher->get_data() ) );
		$this->assertCount( 1, wp_get_nav_menu_items( $menu ) );
	}
}
