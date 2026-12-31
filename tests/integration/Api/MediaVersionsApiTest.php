<?php
/**
 * `GET /media/{id}/versions`, `PUT` and `DELETE /media/{id}/versions/{edition}`.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use SiteChorus\Media\MediaVersions;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Tests\Support\ApiTestCase;
use SiteChorus\Tests\Support\ImageFixtures;

final class MediaVersionsApiTest extends ApiTestCase {

	use ImageFixtures;

	private int $logo;

	private int $logo_de;

	private int $admin;

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'fr', 'French', false );

		$this->admin   = $this->admin();
		$this->logo    = $this->image_with_sizes( 'logo', 600, 200, array( 'title' => 'Logo' ) );
		$this->logo_de = $this->image_with_sizes( 'logo-de', 600, 200, array( 'title' => 'Logo (Deutsch)' ) );

		add_role( 'sitechorus_test_version_translator', 'Translator', get_role( 'author' )->capabilities + array( Capabilities::TRANSLATE => true ) );
	}

	public function tear_down(): void {
		remove_role( 'sitechorus_test_version_translator' );

		parent::tear_down();
	}

	/**
	 * Set a version as the logged-in user.
	 *
	 * @param int                  $image   Version.
	 * @param string               $edition Edition.
	 * @param array<string,mixed>  $query   Query.
	 * @param array<string,string> $headers Headers.
	 * @param int|null             $of      The image; the logo by default.
	 */
	private function put( int $image, string $edition = 'de', array $query = array(), array $headers = array(), ?int $of = null ): \WP_REST_Response {
		return $this->api( 'PUT', '/media/' . ( $of ?? $this->logo ) . '/versions/' . $edition, $query, array( 'image' => $image ), $headers );
	}

	public function test_a_version_is_set_listed_from_both_sides_and_removed(): void {
		$this->login_with_application_password( $this->admin );

		$this->assertSame(
			array(
				'id'         => $this->logo,
				'title'      => 'Logo',
				'versions'   => array(),
				'version_of' => array(),
				'sentence'   => 'Pages in every language show this image.',
			),
			$this->data( $this->api( 'GET', '/media/' . $this->logo . '/versions' ) )
		);

		$set = $this->data( $this->put( $this->logo_de ) );

		$this->assertSame( 'set_media_version', $set['action'] );
		$this->assertFalse( $set['dry_run'] );
		$this->assertTrue( $set['changed'] );
		$this->assertSame( array( 'Set "Logo (Deutsch)" as the German version of the image "Logo". German pages now show it wherever "Logo" appears, with the texts of "Logo".' ), $set['summary'] );
		$this->assertSame(
			array(
				array(
					'edition' => 'de',
					'image'   => array(
						'id'       => $this->logo_de,
						'title'    => 'Logo (Deutsch)',
						'url'      => self::upload_url( '2026/11/logo-de.png' ),
						'edit_url' => admin_url( 'post.php?post=' . $this->logo_de . '&action=edit' ),
					),
				),
			),
			$set['versions']['versions']
		);
		$this->assertSame( 'German pages show "Logo (Deutsch)" instead of this image. Pages in the other languages show this image.', $set['versions']['sentence'] );
		$this->assertSame( $set['versions'], $this->data( $this->api( 'GET', '/media/' . $this->logo . '/versions' ) ) );

		$this->assertSame(
			array(
				'id'         => $this->logo_de,
				'title'      => 'Logo (Deutsch)',
				'versions'   => array(),
				'version_of' => array(
					array(
						'edition' => 'de',
						'image'   => array(
							'id'    => $this->logo,
							'title' => 'Logo',
						),
					),
				),
				'sentence'   => 'German pages show this image instead of "Logo".',
			),
			$this->data( $this->api( 'GET', '/media/' . $this->logo_de . '/versions' ) )
		);

		$this->assertSame( '{"version":1,"files":{"' . $this->logo . '":"2026/11/logo.png"},"editions":{"de":{"' . $this->logo . '":' . $this->logo_de . '}}}', get_option( MediaVersions::OPTION ) );
		$this->assertArrayHasKey( MediaVersions::OPTION, wp_load_alloptions(), 'The record is autoloaded.' );

		$same = $this->data( $this->put( $this->logo_de ) );
		$this->assertFalse( $same['changed'] );
		$this->assertSame( array( '"Logo (Deutsch)" is already the German version of the image "Logo". Nothing changed.' ), $same['summary'] );

		$removed = $this->data( $this->api( 'DELETE', '/media/' . $this->logo . '/versions/de' ) );
		$this->assertSame( 'remove_media_version', $removed['action'] );
		$this->assertTrue( $removed['changed'] );
		$this->assertSame( array( 'Removed the German version of the image "Logo". German pages now show "Logo" again.' ), $removed['summary'] );
		$this->assertSame( array(), $removed['versions']['versions'] );
		$this->assertFalse( get_option( MediaVersions::OPTION ), 'No versions, no option.' );

		$nothing = $this->data( $this->api( 'DELETE', '/media/' . $this->logo . '/versions/de' ) );
		$this->assertFalse( $nothing['changed'] );
		$this->assertSame( array( 'The image "Logo" has no German version, so German pages show it already. Nothing to remove.' ), $nothing['summary'] );
	}

	public function test_dry_runs_change_nothing_and_say_what_would_happen(): void {
		$this->login_with_application_password( $this->admin );

		$dry = $this->data( $this->put( $this->logo_de, 'de', array( 'dry_run' => true ) ) );

		$this->assertTrue( $dry['dry_run'] );
		$this->assertTrue( $dry['changed'] );
		$this->assertSame( $this->logo_de, $dry['versions']['versions'][0]['image']['id'], 'The answer shows the versions as they would be.' );
		$this->assertSame( array( 'Set "Logo (Deutsch)" as the German version of the image "Logo". German pages then show it wherever "Logo" appears, with the texts of "Logo".' ), $dry['summary'] );
		$this->assertFalse( get_option( MediaVersions::OPTION ) );

		$this->put( $this->logo_de );
		$removal = $this->data( $this->api( 'DELETE', '/media/' . $this->logo . '/versions/de', array( 'dry_run' => true ) ) );
		$this->assertTrue( $removal['changed'] );
		$this->assertSame( array(), $removal['versions']['versions'] );
		$this->assertSame( array( 'Remove the German version of the image "Logo". German pages then show "Logo" again.' ), $removal['summary'] );
		$this->assertSame( $this->logo_de, MediaVersions::stored()->version_of( $this->logo, 'de' ) );
		$this->assertSame( array( 'media_version_changed' ), array_values( array_intersect( array_column( ( new ActivityLog() )->recent( Actor::system(), 10 ), 'action' ), array( 'media_version_changed' ) ) ), 'Only the real change is logged.' );
	}

	public function test_changes_are_logged_with_the_language_and_the_versions_id(): void {
		$this->login_with_application_password( $this->admin );

		$this->put( $this->logo_de );
		$set = ( new ActivityLog() )->recent( Actor::system(), 1 )[0];

		$this->assertSame( 'media_version_changed', $set['action'] );
		$this->assertSame( 'Set the German version of the image "Logo".', $set['message'] );
		$this->assertSame(
			array(
				'kind' => 'post',
				'id'   => $this->logo,
			),
			$set['object']
		);
		$this->assertSame( 'de', $set['edition'] );
		$this->assertSame( array( 'version' => $this->logo_de ), $set['details'] );
		$this->assertContains( 'media_version_changed', ActivityLog::KINDS['translations'] );

		$this->api( 'DELETE', '/media/' . $this->logo . '/versions/de' );
		$removed = ( new ActivityLog() )->recent( Actor::system(), 1 )[0];

		$this->assertSame( 'Removed the German version of the image "Logo".', $removed['message'] );
		$this->assertSame( array( 'version' => null ), $removed['details'] );
	}

	public function test_the_rules_are_refused_with_their_reason_and_status(): void {
		$this->login_with_application_password( $this->admin );

		$pdf = self::factory()->attachment->create_object(
			array(
				'file'           => '2026/11/menu.pdf',
				'post_title'     => 'Menu',
				'post_status'    => 'inherit',
				'post_mime_type' => 'application/pdf',
			)
		);

		$not_image = $this->assert_error( $this->put( $pdf ), 400, 'sitechorus_invalid_media_version' );
		$this->assertSame( 'not_image', $not_image['data']['details']['reason'] );
		$this->assertSame( 'not_image', $this->assert_error( $this->put( $this->logo_de, 'de', array(), array(), $pdf ), 400, 'sitechorus_invalid_media_version' )['data']['details']['reason'], 'Only images have versions.' );
		$this->assertSame( 'not_image', $this->assert_error( $this->put( 999999 ), 400, 'sitechorus_invalid_media_version' )['data']['details']['reason'] );
		$this->assertSame( 'same_image', $this->assert_error( $this->put( $this->logo ), 400, 'sitechorus_invalid_media_version' )['data']['details']['reason'] );

		$copy = self::factory()->attachment->create_object(
			array(
				'file'           => '2026/11/logo.png',
				'post_status'    => 'inherit',
				'post_mime_type' => 'image/png',
			)
		);
		$this->assertSame( 'same_image', $this->assert_error( $this->put( $copy ), 400, 'sitechorus_invalid_media_version' )['data']['details']['reason'], 'Another attachment of the same file.' );

		$this->assertSame( 200, $this->put( $this->logo_de )->get_status() );

		$other   = $this->image_with_sizes( 'banner', 1200, 400, array( 'title' => 'Banner' ) );
		$chained = $this->assert_error( $this->put( $other, 'de', array(), array(), $this->logo_de ), 409, 'sitechorus_invalid_media_version' );
		$this->assertSame( 'chained', $chained['data']['details']['reason'], 'A version has no versions of its own.' );
		$this->assertSame( $this->logo, $chained['data']['details']['image'] );
		$this->assertSame( 'chained', $this->assert_error( $this->put( $this->logo, 'fr', array(), array(), $other ), 409, 'sitechorus_invalid_media_version' )['data']['details']['reason'], 'An image with versions is nobody\'s version.' );

		$taken = $this->assert_error( $this->put( $this->logo_de, 'de', array(), array(), $other ), 409, 'sitechorus_invalid_media_version' );
		$this->assertSame( 'taken', $taken['data']['details']['reason'] );
		$this->assertSame( $this->logo, $taken['data']['details']['image'] );
		$this->assertStringContainsString( '"Logo"', $taken['message'] );
		$this->assertSame( 200, $this->put( $this->logo_de, 'fr', array(), array(), $other )->get_status(), 'In another language it may stand in for another image.' );

		$main = $this->assert_error( $this->put( $this->logo_de, 'en' ), 409, 'sitechorus_main_edition_media_versions' );
		$this->assertStringContainsString( 'post.php?post=' . $this->logo . '&action=edit', $main['data']['details']['edit_url'] );

		$this->assert_error( $this->put( $this->logo_de, 'it' ), 404, 'sitechorus_edition_not_found' );
		$this->assert_error( $this->api( 'GET', '/media/999999/versions' ), 404, 'sitechorus_object_not_found' );
		$this->assert_error( $this->api( 'DELETE', '/media/' . self::factory()->post->create() . '/versions/de' ), 404, 'sitechorus_object_not_found' );
		$this->assert_error( $this->api( 'PUT', '/media/' . $this->logo . '/versions/de', array(), array( 'image' => 'logo' ) ), 400, 'sitechorus_invalid_parameter' );
	}

	public function test_the_record_stays_within_32_kb(): void {
		$this->login_with_application_password( $this->admin );

		$files    = array();
		$editions = array();
		$id       = 100000;
		$size     = 0;

		while ( $size < MediaVersions::MAX_BYTES - 60 ) {
			$files[ $id ]          = sprintf( '2026/11/a-long-file-name-of-an-infographic-%d.png', $id );
			$editions['de'][ $id ] = $id + 1;
			$size                  = strlen( ( new MediaVersions( $files, $editions ) )->to_option() );
			$id                   += 2;
		}

		update_option( MediaVersions::OPTION, ( new MediaVersions( $files, $editions ) )->to_option(), true );
		MediaVersions::forget();

		$error = $this->assert_error( $this->put( $this->logo_de ), 409, 'sitechorus_media_versions_full' );
		$this->assertSame( MediaVersions::MAX_BYTES, $error['data']['details']['max_bytes'] );
		$this->assertNull( MediaVersions::stored()->version_of( $this->logo, 'de' ) );
	}

	public function test_changing_a_version_needs_the_images_rights_and_a_version_the_caller_may_read(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->login_with_application_password( $author );

		$this->assert_error( $this->api( 'GET', '/media/' . $this->logo . '/versions' ), 403, 'sitechorus_forbidden' );
		$this->assert_error( $this->put( $this->logo_de ), 403, 'sitechorus_forbidden' );

		$translator = self::factory()->user->create( array( 'role' => 'sitechorus_test_version_translator' ) );
		$this->login_with_application_password( $translator );

		$this->assertSame( 200, $this->api( 'GET', '/media/' . $this->logo . '/versions' )->get_status() );
		$error = $this->assert_error( $this->put( $this->logo_de ), 403, 'sitechorus_forbidden_objects' );
		$this->assertSame( $this->logo, $error['data']['details']['objects'][0]['id'], 'Someone else\'s image.' );

		$own   = $this->image_with_sizes( 'own', 600, 200 );
		$draft = self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_author' => $this->admin,
			)
		);
		wp_update_post(
			array(
				'ID'          => $own,
				'post_author' => $translator,
			)
		);
		$private = $this->image_with_sizes( 'private', 600, 200, array( 'parent' => $draft ) );
		wp_update_post(
			array(
				'ID'          => $private,
				'post_author' => $this->admin,
			)
		);

		$error = $this->assert_error( $this->put( $private, 'de', array(), array(), $own ), 403, 'sitechorus_forbidden_objects' );
		$this->assertSame( array( 'hidden' => true ), $error['data']['details'], 'A version attached to someone else\'s draft is not public.' );

		$this->assertSame( 200, $this->put( $this->logo_de, 'de', array(), array(), $own )->get_status() );
		$this->assertSame( 200, $this->put( $this->logo, 'fr', array(), array(), $own )->get_status(), 'Hidden languages are the translators\'.' );
	}

	public function test_a_replay_answers_the_same_and_checks_the_rights_again(): void {
		$translator = self::factory()->user->create( array( 'role' => 'sitechorus_test_version_translator' ) );
		$own        = $this->image_with_sizes( 'own', 600, 200 );
		wp_update_post(
			array(
				'ID'          => $own,
				'post_author' => $translator,
			)
		);
		$this->login_with_application_password( $translator );

		$headers = array( 'Idempotency-Key' => 'media-version-1' );
		$first   = $this->data( $this->put( $this->logo_de, 'de', array(), $headers, $own ) );
		$again   = $this->data( $this->put( $this->logo_de, 'de', array(), $headers, $own ) );

		$this->assertTrue( $first['changed'] );
		$this->assertSame( $first, $again );

		// The image moves to someone else: the stored answer is not replayed.
		wp_update_post(
			array(
				'ID'          => $own,
				'post_author' => $this->admin,
			)
		);
		$this->assert_error( $this->put( $this->logo_de, 'de', array(), $headers, $own ), 403, 'sitechorus_forbidden_objects' );
	}
}
