<?php
/**
 * Who may translate and manage, and the custom fields copied into new
 * translations, through the settings API.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use SiteChorus\Content\PostCopier;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Tests\Support\ApiTestCase;

final class RolesAndCopiedFieldsSettingsTest extends ApiTestCase {

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German' );
		$this->login_with_application_password( $this->admin() );
	}

	public function tear_down(): void {
		// Put the roles back as a fresh site has them, for the tests that follow.
		Capabilities::apply(
			array(
				'administrator' => array(
					'translate' => true,
					'manage'    => true,
				),
				'editor'        => array(
					'translate' => true,
					'manage'    => false,
				),
				'author'        => array(
					'translate' => false,
					'manage'    => false,
				),
			)
		);

		parent::tear_down();
	}

	public function test_roles_report_the_defaults_until_a_change_is_stored(): void {
		$roles = $this->data( $this->api( 'GET', '/settings' ) )['roles'];

		$this->assertSame(
			array(
				'translate' => true,
				'manage'    => true,
			),
			$roles['administrator']
		);
		$this->assertSame(
			array(
				'translate' => true,
				'manage'    => false,
			),
			$roles['editor']
		);
		$this->assertSame(
			array(
				'translate' => false,
				'manage'    => false,
			),
			$roles['subscriber']
		);
		$this->assertSame( array_keys( wp_roles()->roles ), array_keys( $roles ), 'Every role of the site is listed, in WordPress\'s order.' );
		$this->assertNull( ( new SettingsStore() )->get()->roles );
	}

	public function test_a_change_is_stored_applied_to_the_roles_and_recorded(): void {
		$preview = $this->data( $this->api( 'PATCH', '/settings', array( 'dry_run' => 'true' ), array( 'roles' => array( 'author' => array( 'translate' => true ) ) ) ) );
		$this->assertSame( array( 'roles' ), $preview['fields'] );
		$this->assertFalse( get_role( 'author' )->has_cap( Capabilities::TRANSLATE ), 'A dry run changes nothing.' );

		$changed = $this->data(
			$this->api(
				'PATCH',
				'/settings',
				array(),
				array(
					'roles' => array(
						'author' => array( 'translate' => true ),
						'editor' => array(
							'translate' => false,
							'manage'    => true,
						),
					),
				)
			)
		);

		$this->assertSame( array( 'roles' ), $changed['fields'] );
		$this->assertTrue( get_role( 'author' )->has_cap( Capabilities::TRANSLATE ) );
		$this->assertFalse( get_role( 'author' )->has_cap( Capabilities::MANAGE ) );
		$this->assertFalse( get_role( 'editor' )->has_cap( Capabilities::TRANSLATE ) );
		$this->assertTrue( get_role( 'editor' )->has_cap( Capabilities::MANAGE ) );
		$this->assertTrue( get_role( 'administrator' )->has_cap( Capabilities::MANAGE ), 'Roles left out keep theirs.' );

		$stored = ( new SettingsStore() )->get()->roles;
		$this->assertIsArray( $stored );
		$this->assertSame(
			array(
				'translate' => true,
				'manage'    => true,
			),
			$stored['administrator'],
			'The stored setting names every role, so it alone decides later grants.'
		);

		$entry = ( new ActivityLog() )->recent( Actor::system(), 1 )[0];
		$this->assertSame( 'roles_changed', $entry['action'] );
		$this->assertSame( 'settings', $entry['kind'] );
		$this->assertSame( 'Changed who can translate. Editor can no longer translate. Editor can now manage languages and settings. Author can now translate.', $entry['message'] );

		$again = $this->data( $this->api( 'PATCH', '/settings', array(), array( 'roles' => array( 'author' => array( 'translate' => true ) ) ) ) );
		$this->assertFalse( $again['changed'] );
	}

	public function test_unknown_roles_and_rights_are_refused(): void {
		$error = $this->assert_error(
			$this->api(
				'PATCH',
				'/settings',
				array(),
				array(
					'roles' => array(
						'gardener' => array( 'translate' => true ),
						'editor'   => array(
							'publish'   => true,
							'translate' => 'yes',
						),
					),
				)
			),
			400,
			'sitechorus_invalid_setting'
		);

		$this->assertSame( array( 'roles.gardener', 'roles.editor.publish', 'roles.editor.translate' ), array_column( $error['data']['details']['errors'], 'field' ) );
		$this->assertNull( ( new SettingsStore() )->get()->roles );
	}

	public function test_taking_manage_from_the_last_role_that_has_it_is_refused(): void {
		$error = $this->assert_error( $this->api( 'PATCH', '/settings', array(), array( 'roles' => array( 'administrator' => array( 'manage' => false ) ) ) ), 400, 'sitechorus_invalid_setting' );

		$this->assertSame( 'roles.administrator.manage', $error['data']['details']['errors'][0]['field'] );
		$this->assertSame( 'Give another role manage first.', $error['data']['next_step']['text'] );
		$this->assertTrue( get_role( 'administrator' )->has_cap( Capabilities::MANAGE ) );

		// With another role managing, administrators may give it up.
		$this->data(
			$this->api(
				'PATCH',
				'/settings',
				array(),
				array(
					'roles' => array(
						'editor'        => array( 'manage' => true ),
						'administrator' => array( 'manage' => false ),
					),
				)
			)
		);
		$this->assertFalse( get_role( 'administrator' )->has_cap( Capabilities::MANAGE ) );
		$this->assertTrue( get_role( 'editor' )->has_cap( Capabilities::MANAGE ) );
	}

	public function test_a_new_capabilities_version_applies_the_stored_roles_not_the_defaults(): void {
		$this->data( $this->api( 'PATCH', '/settings', array(), array( 'roles' => array( 'editor' => array( 'translate' => false ) ) ) ) );
		$this->assertFalse( get_role( 'editor' )->has_cap( Capabilities::TRANSLATE ) );

		// A release with a higher capabilities version grants again.
		update_option( Capabilities::VERSION_OPTION, Capabilities::VERSION - 1 );
		Capabilities::ensure_current();

		$this->assertFalse( get_role( 'editor' )->has_cap( Capabilities::TRANSLATE ), 'The right the site took away stays away.' );
		$this->assertTrue( get_role( 'administrator' )->has_cap( Capabilities::MANAGE ) );
		$this->assertSame( Capabilities::VERSION, (int) get_option( Capabilities::VERSION_OPTION ) );

		// Without a stored setting, the defaults are granted as before.
		( new SettingsStore() )->save( ( new SettingsStore() )->get()->with_roles( array() ) );
		delete_option( SettingsStore::OPTION );
		update_option( Capabilities::VERSION_OPTION, Capabilities::VERSION - 1 );
		Capabilities::ensure_current();

		$this->assertTrue( get_role( 'editor' )->has_cap( Capabilities::TRANSLATE ) );
	}

	public function test_copied_fields_follow_the_key_rules_and_never_overlap_with_translated_ones(): void {
		$changed = $this->data( $this->api( 'PATCH', '/settings', array(), array( 'copied_meta_keys' => array( 'reading_time', 'price' ) ) ) );
		$this->assertSame( array( 'copied_meta_keys' ), $changed['fields'] );
		$this->assertSame( array( 'reading_time', 'price' ), $this->data( $this->api( 'GET', '/settings' ) )['copied_meta_keys'] );

		$error = $this->assert_error( $this->api( 'PATCH', '/settings', array(), array( 'copied_meta_keys' => array( 'price', '_wp_old_slug', '' ) ) ), 400, 'sitechorus_invalid_setting' );
		$this->assertSame( array( 'copied_meta_keys[1]', 'copied_meta_keys[2]' ), array_column( $error['data']['details']['errors'], 'field' ) );

		$error = $this->assert_error( $this->api( 'PATCH', '/settings', array(), array( 'translatable_meta_keys' => array( 'subtitle', 'price' ) ) ), 400, 'sitechorus_invalid_setting' );
		$this->assertSame( array( 'translatable_meta_keys[1]' ), array_column( $error['data']['details']['errors'], 'field' ) );
		$this->assertStringContainsString( 'either translated or copied', $error['data']['details']['errors'][0]['message'] );

		// Moving a key from one list to the other in one change works.
		$this->data(
			$this->api(
				'PATCH',
				'/settings',
				array(),
				array(
					'translatable_meta_keys' => array( 'subtitle', 'price' ),
					'copied_meta_keys'       => array( 'reading_time' ),
				)
			)
		);
		$this->assertSame( array( 'reading_time' ), ( new SettingsStore() )->get()->copied_meta_keys );
	}

	public function test_a_copy_carries_the_copied_fields_and_leaves_the_others_alone(): void {
		$this->data(
			$this->api(
				'PATCH',
				'/settings',
				array(),
				array(
					'copied_meta_keys'       => array( 'reading_time', 'gallery' ),
					'translatable_meta_keys' => array( 'subtitle' ),
				)
			)
		);

		$source = self::factory()->post->create(
			array(
				'post_title'  => 'Harbour walk',
				'post_status' => 'publish',
			)
		);
		update_post_meta( $source, 'reading_time', '4' );
		add_post_meta( $source, 'gallery', array( 'ids' => array( 3, 4 ) ) );
		add_post_meta( $source, 'gallery', wp_slash( 'second "value" \\ with a backslash' ) );
		update_post_meta( $source, 'subtitle', 'A calm route' );
		update_post_meta( $source, 'internal_note', 'Only here' );

		$copy = (int) ( new PostCopier() )->copy( Actor::system(), $source, 'de' )['post_id'];

		$this->assertSame( '4', get_post_meta( $copy, 'reading_time', true ) );
		$this->assertSame( array( array( 'ids' => array( 3, 4 ) ), 'second "value" \\ with a backslash' ), get_post_meta( $copy, 'gallery', false ), 'Every value is copied as it is.' );
		$this->assertSame( '', get_post_meta( $copy, 'internal_note', true ), 'Fields in neither list are left alone.' );
	}
}
