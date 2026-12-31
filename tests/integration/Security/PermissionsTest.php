<?php
/**
 * The permission policy, checked in the services.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Security;

use SiteChorus\Content\Index;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostCopier;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Content\TranslationState;
use SiteChorus\Editions\EditionService;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Support\ErrorKind;
use SiteChorus\Support\ServiceError;
use SiteChorus\Tests\Support\EditionsTestCase;

final class PermissionsTest extends EditionsTestCase {

	private int $translator;

	private int $author;

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German' );

		add_role( 'sitechorus_test_translator', 'Translator', get_role( 'contributor' )->capabilities + array( Capabilities::TRANSLATE => true ) );

		$this->translator = self::factory()->user->create( array( 'role' => 'sitechorus_test_translator' ) );
		$this->author     = self::factory()->user->create( array( 'role' => 'author' ) );
	}

	private function as_translator(): Actor {
		return Actor::user( $this->translator, Actor::CHANNEL_API );
	}

	private function forbidden( callable $callback ): ServiceError {
		try {
			$callback();
		} catch ( ServiceError $error ) {
			$this->assertSame( ErrorKind::Forbidden, $error->kind, $error->error_code . ': ' . $error->getMessage() );
			return $error;
		}

		$this->fail( 'The action was allowed.' );
	}

	public function test_a_translator_can_link_their_own_posts_but_not_someone_elses(): void {
		$own       = self::factory()->post->create(
			array(
				'post_author' => $this->translator,
				'post_status' => 'draft',
			)
		);
		$own_de    = self::factory()->post->create(
			array(
				'post_author' => $this->translator,
				'post_status' => 'draft',
			)
		);
		$published = self::factory()->post->create(
			array(
				'post_author' => $this->author,
				'post_status' => 'publish',
			)
		);

		$result = ( new TranslationGroups() )->link(
			$this->as_translator(),
			'post',
			array(
				array( 'id' => $own ),
				array(
					'id'      => $own_de,
					'edition' => 'de',
				),
			)
		);
		$this->assertTrue( $result['changed'] );
		$this->assertSame( 'de', $this->stored_edition( ObjectRef::post( $own_de ) ) );

		$other  = self::factory()->post->create(
			array(
				'post_author' => $this->translator,
				'post_status' => 'draft',
			)
		);
		$before = $this->snapshot();
		$error  = $this->forbidden(
			fn () => ( new TranslationGroups() )->link(
				$this->as_translator(),
				'post',
				array(
					array( 'id' => $published ),
					array(
						'id'      => $other,
						'edition' => 'de',
					),
				)
			)
		);
		$this->assertSame(
			array(
				array(
					'kind' => 'post',
					'id'   => $published,
				),
			),
			$error->details['objects']
		);
		$this->assertSame( $before, $this->snapshot(), 'Nothing changed.' );

		// Unlinking needs edit rights on the leaving member.
		( new TranslationGroups() )->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $published ),
				array(
					'id'      => $other,
					'edition' => 'de',
				),
			)
		);
		$this->forbidden( fn () => ( new TranslationGroups() )->unlink( $this->as_translator(), ObjectRef::post( $published ) ) );
		( new TranslationGroups() )->unlink( $this->as_translator(), ObjectRef::post( $other ) );
		$this->assertNull( $this->group_meta( ObjectRef::post( $other ) )['group'] );
	}

	public function test_a_translator_can_copy_into_a_draft_but_not_publish(): void {
		$source = self::factory()->post->create(
			array(
				'post_author' => $this->author,
				'post_status' => 'publish',
			)
		);

		$this->forbidden( fn () => ( new PostCopier() )->copy( $this->as_translator(), $source, 'de', 'publish' ) );

		$result = ( new PostCopier() )->copy( $this->as_translator(), $source, 'de' );
		$this->assertSame( 'draft', get_post_status( (int) $result['post_id'] ) );
		$this->assertSame( $this->translator, (int) get_post( (int) $result['post_id'] )->post_author );

		// Someone else's private post cannot be read, so it cannot be copied.
		$private = self::factory()->post->create(
			array(
				'post_author' => $this->author,
				'post_status' => 'private',
			)
		);
		$this->forbidden( fn () => ( new PostCopier() )->copy( $this->as_translator(), $private, 'de' ) );
	}

	public function test_a_translator_cannot_change_editions_settings_or_read_activity(): void {
		$service = new EditionService();

		$this->assertCount( 2, $service->list( $this->as_translator() )['editions'], 'Translators see hidden languages too.' );

		$this->forbidden(
			fn () => $service->create(
				$this->as_translator(),
				array(
					'id'       => 'fr',
					'language' => 'fr',
					'locale'   => 'fr_FR',
					'name'     => 'French',
				)
			)
		);
		$this->forbidden( fn () => $service->update( $this->as_translator(), 'de', array( 'name' => 'Deutsch' ) ) );
		$this->forbidden( fn () => $service->hide( $this->as_translator(), 'de' ) );
		$this->forbidden( fn () => $service->launch( $this->as_translator(), 'de' ) );
		$this->forbidden( fn () => $service->reorder( $this->as_translator(), array( 'de', 'en' ) ) );
		$this->forbidden( fn () => $service->delete( $this->as_translator(), 'de', 'en' ) );
		$this->forbidden( fn () => ( new SettingsService() )->update( $this->as_translator(), array( 'delete_data_on_uninstall' => true ) ) );
		$this->forbidden( fn () => ( new Index() )->rebuild( $this->as_translator() ) );
		$this->forbidden( fn () => ( new ActivityLog() )->recent( $this->as_translator() ) );

		$this->assertArrayHasKey( 'translatable_post_types', ( new SettingsService() )->get( $this->as_translator() ) );
	}

	public function test_translation_state_shows_published_content_and_own_drafts_only(): void {
		$published = self::factory()->post->create(
			array(
				'post_author' => $this->author,
				'post_status' => 'publish',
			)
		);
		$draft     = self::factory()->post->create(
			array(
				'post_author' => $this->author,
				'post_status' => 'draft',
			)
		);
		$own       = self::factory()->post->create(
			array(
				'post_author' => $this->translator,
				'post_status' => 'draft',
			)
		);

		$this->assertSame( 'en', ( new TranslationState() )->for_object( $this->as_translator(), ObjectRef::post( $published ) )['edition'] );
		$this->assertSame( 'en', ( new TranslationState() )->for_object( $this->as_translator(), ObjectRef::post( $own ) )['edition'] );
		$this->forbidden( fn () => ( new TranslationState() )->for_object( $this->as_translator(), ObjectRef::post( $draft ) ) );

		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->forbidden( fn () => ( new TranslationState() )->for_object( Actor::user( $subscriber ), ObjectRef::post( $published ) ) );
		$this->forbidden( fn () => ( new EditionService() )->list( Actor::user( $subscriber ) ) );
	}

	public function test_deleting_an_edition_lists_every_object_the_user_may_not_change(): void {
		add_role(
			'sitechorus_test_manager',
			'Language manager',
			array(
				'read'               => true,
				Capabilities::MANAGE => true,
			)
		);
		$manager = self::factory()->user->create( array( 'role' => 'sitechorus_test_manager' ) );

		$post = self::factory()->post->create();
		( new TranslationGroups() )->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => self::factory()->post->create() ),
				array(
					'id'      => $post,
					'edition' => 'de',
				),
			)
		);

		$before = $this->snapshot();
		$error  = $this->forbidden( fn () => ( new EditionService() )->delete( Actor::user( $manager ), 'de', null, true ) );

		$this->assertSame( 'sitechorus_forbidden_objects', $error->error_code );
		$this->assertSame(
			array(
				array(
					'kind'  => 'post',
					'id'    => $post,
					'needs' => 'delete_post',
				),
			),
			$error->details['objects']
		);
		$this->assertSame( $before, $this->snapshot() );

		// An administrator may.
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		( new EditionService() )->delete( Actor::user( $admin ), 'de', 'en' );
		$this->assertSame( 'en', $this->stored_edition( ObjectRef::post( $post ) ) );
	}

	public function test_the_command_line_is_trusted_only_without_a_user(): void {
		wp_set_current_user( 0 );
		$this->assertTrue( Actor::command_line()->trusted );

		wp_set_current_user( $this->translator );
		$actor = Actor::command_line();
		$this->assertFalse( $actor->trusted );
		$this->assertSame( Actor::CHANNEL_CLI, $actor->channel );
		$this->forbidden(
			fn () => ( new EditionService() )->create(
				$actor,
				array(
					'id'       => 'fr',
					'language' => 'fr',
					'locale'   => 'fr_FR',
					'name'     => 'French',
				)
			)
		);
	}

	public function test_activity_records_the_user_and_never_secrets(): void {
		$own    = self::factory()->post->create(
			array(
				'post_author' => $this->translator,
				'post_status' => 'draft',
			)
		);
		$own_de = self::factory()->post->create(
			array(
				'post_author' => $this->translator,
				'post_status' => 'draft',
			)
		);
		( new TranslationGroups() )->link(
			$this->as_translator(),
			'post',
			array(
				array( 'id' => $own ),
				array(
					'id'      => $own_de,
					'edition' => 'de',
				),
			)
		);

		$entries = ( new ActivityLog() )->recent( Actor::system(), 2 );

		$this->assertSame( 'linked', $entries[0]['action'] );
		$this->assertSame( $this->translator, $entries[0]['user_id'] );
		$this->assertSame( 'api', $entries[0]['channel'] );
		$this->assertStringContainsString( 'German', $entries[0]['message'] );
		$this->assertSame( 'edition_assigned', $entries[1]['action'] );
		$this->assertDoesNotMatchRegularExpression( '/password|token|secret/i', (string) wp_json_encode( $entries ) );
	}
}
