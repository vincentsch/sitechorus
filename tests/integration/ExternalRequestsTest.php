<?php
/**
 * Safety gate: SiteChorus makes no external HTTP requests on its own.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration;

use SiteChorus\Admin\SettingsScreen;
use SiteChorus\Runtime\Lifecycle;
use SiteChorus\Runtime\Upgrader;
use SiteChorus\Security\SecretBox;
use SiteChorus\Sources\UnSpar\Connection;
use SiteChorus\Tests\Support\HttpRecorder;
use WP_UnitTestCase;

final class ExternalRequestsTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		HttpRecorder::reset();
	}

	public function test_activation_makes_no_external_requests(): void {
		Lifecycle::activate( false );
		Lifecycle::deactivate( false );
		Lifecycle::activate( false );

		$this->assertSame( array(), HttpRecorder::urls() );
	}

	public function test_a_front_end_request_makes_no_external_requests(): void {
		$post_id = self::factory()->post->create( array( 'post_title' => 'Morning market' ) );

		$this->go_to( home_url( '/' ) );
		Upgrader::check_versions();
		do_action( 'template_redirect' );
		ob_start();
		do_action( 'wp_head' );
		do_action( 'wp_footer' );
		ob_end_clean();

		$this->go_to( get_permalink( $post_id ) );
		do_action( 'template_redirect' );

		$this->assertSame( array(), HttpRecorder::urls() );
	}

	public function test_an_admin_page_load_makes_no_external_requests(): void {
		// WordPress's own update checks are core behaviour, not SiteChorus's.
		remove_action( 'admin_init', '_maybe_update_core' );
		remove_action( 'admin_init', '_maybe_update_plugins' );
		remove_action( 'admin_init', '_maybe_update_themes' );
		// Headers cannot be sent from a test process.
		remove_action( 'admin_init', 'wp_admin_headers' );
		remove_action( 'admin_init', 'send_frame_options_header' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'dashboard' );

		Upgrader::check_versions();
		do_action( 'admin_init' );
		ob_start();
		do_action( 'admin_notices' );
		ob_end_clean();

		$this->assertSame( array(), HttpRecorder::urls() );
	}

	public function test_the_translation_sources_tab_with_unspar_connected_makes_no_external_requests(): void {
		$box = new SecretBox();
		update_option(
			Connection::OPTION,
			array(
				'connection' => array(
					'kind'              => Connection::KIND_OAUTH,
					'access_token'      => $box->seal( 'acc_example' ),
					'refresh_token'     => $box->seal( 'ref_example' ),
					'access_expires_at' => time() - 60,
					'api_key'           => '',
					'connected_site_id' => 'site_1',
					'site_url'          => untrailingslashit( home_url() ),
					'user_id'           => 1,
					'connected_at'      => '2026-11-07T09:00:00Z',
					'approved_at'       => '2026-11-07T09:00:00Z',
					'expires_at'        => '2026-12-07T09:00:00Z',
					'record'            => '',
				),
				'facts'      => array(
					'team'       => 'Birkenhof',
					'credits'    => 25,
					'checked_at' => '2026-11-12T08:00:00Z',
				),
			),
			false
		);
		Lifecycle::activate( false );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		HttpRecorder::reset();

		// An expired access token is not refreshed by a page load either.
		$_GET = array(
			'page' => SettingsScreen::PAGE,
			'tab'  => 'sources',
		);
		ob_start();
		SettingsScreen::render();
		$html = (string) ob_get_clean();
		$_GET = array();

		$this->assertStringContainsString( 'Birkenhof', $html );
		$this->assertSame( array(), HttpRecorder::urls() );
	}
}
