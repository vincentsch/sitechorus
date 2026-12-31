<?php
/**
 * `wp sitechorus media texts` and `set-texts` give the API's results.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Cli;

use SiteChorus\Cli\MediaCommand;
use SiteChorus\Cli\SeoCommand;
use SiteChorus\Media\MediaReferences;
use SiteChorus\Media\MediaTexts;
use SiteChorus\Media\MediaTextsService;
use SiteChorus\Media\MediaVersions;
use SiteChorus\Media\MediaVersionsService;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\ImageReport;
use SiteChorus\Support\ServiceError;
use SiteChorus\Tests\Support\EditionsTestCase;
use SiteChorus\Tests\Support\ImageFixtures;

final class MediaCommandTest extends EditionsTestCase {

	use ImageFixtures;

	public static function set_up_before_class(): void {
		parent::set_up_before_class();

		// WP-CLI's helpers, which a real command line loads itself.
		if ( ! function_exists( 'WP_CLI\Utils\get_flag_value' ) ) {
			require_once dirname( __DIR__, 3 ) . '/vendor/wp-cli/wp-cli/php/utils.php';
		}
	}

	private int $image;

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German' );

		$this->image = self::factory()->attachment->create_object(
			array(
				'file'         => 'tomatoes.jpg',
				'post_title'   => 'tomatoes',
				'post_excerpt' => 'In a raised bed',
				'post_status'  => 'inherit',
			)
		);
		update_post_meta( $this->image, '_wp_attachment_image_alt', 'Tomato plants' );
	}

	public function test_options_set_texts_an_empty_option_removes_one_and_others_stay(): void {
		$set = MediaCommand::set(
			Actor::command_line(),
			$this->image,
			'de',
			array(
				'edition' => 'de',
				'alt'     => 'Tomatenpflanzen',
				'caption' => 'Im Hochbeet',
			),
			false
		);
		$this->assertTrue( $set['changed'] );

		$removed = MediaCommand::set(
			Actor::command_line(),
			$this->image,
			'de',
			array(
				'edition' => 'de',
				'caption' => '',
			),
			false
		);

		$this->assertSame( array( 'de' => array( 'alt' => 'Tomatenpflanzen' ) ), get_post_meta( $this->image, MediaTexts::META, true ) );
		$this->assertSame( ( new MediaTextsService() )->get( Actor::command_line(), $this->image ), $removed['media'] );
		$this->assertSame( array( 'caption', 'title', 'description' ), $removed['media']['editions']['de']['from_main'] );
	}

	public function test_a_dry_run_changes_nothing(): void {
		$dry = MediaCommand::set( Actor::command_line(), $this->image, 'de', array( 'alt' => 'Tomatenpflanzen' ), true );

		$this->assertTrue( $dry['dry_run'] );
		$this->assertTrue( $dry['changed'] );
		$this->assertSame( array( 'Change the alt text of the media file "tomatoes" in German.' ), $dry['summary'] );
		$this->assertSame( '', get_post_meta( $this->image, MediaTexts::META, true ) );
	}

	public function test_an_option_without_a_value_is_refused(): void {
		try {
			MediaCommand::changes( array( 'alt' => true ) );
			$this->fail( 'Accepted.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_invalid_parameter', $error->error_code );
			$this->assertArrayHasKey( 'alt', $error->details['params'] );
		}

		$this->assertSame(
			array(
				'alt'   => null,
				'title' => 'Tomaten',
			),
			MediaCommand::changes(
				array(
					'edition' => 'de',
					'alt'     => '',
					'title'   => 'Tomaten',
					'dry-run' => true,
				)
			)
		);
	}

	public function test_the_main_edition_and_other_users_rights_are_refused_as_in_the_api(): void {
		try {
			MediaCommand::set( Actor::command_line(), $this->image, 'en', array( 'alt' => 'x' ), false );
			$this->fail( 'Changed the main edition.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_main_edition_media_texts', $error->error_code );
		}

		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		try {
			MediaCommand::set( Actor::user( $subscriber, Actor::CHANNEL_CLI ), $this->image, 'de', array( 'alt' => 'x' ), false );
			$this->fail( 'Changed without permission.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_forbidden', $error->error_code );
		}
	}

	public function test_the_table_has_one_row_per_language_main_first(): void {
		( new MediaTextsService() )->update( Actor::system(), $this->image, 'de', array( 'alt' => 'Tomatenpflanzen' ) );

		$this->assertSame(
			array(
				array(
					'edition'     => 'en',
					'alt'         => 'Tomato plants',
					'caption'     => 'In a raised bed',
					'title'       => 'tomatoes',
					'description' => '',
					'from_main'   => '',
				),
				array(
					'edition'     => 'de',
					'alt'         => 'Tomatenpflanzen',
					'caption'     => '',
					'title'       => '',
					'description' => '',
					'from_main'   => 'caption, title, description',
				),
			),
			MediaCommand::rows( ( new MediaTextsService() )->get( Actor::command_line(), $this->image ) )
		);
	}

	public function test_versions_set_version_and_remove_version_print_the_apis_answers(): void {
		$logo    = $this->image_with_sizes( 'logo', 600, 200, array( 'title' => 'Logo' ) );
		$logo_de = $this->image_with_sizes( 'logo-de', 600, 200, array( 'title' => 'Logo (Deutsch)' ) );

		$dry = $this->run_command(
			static fn () => ( new MediaCommand() )->set_version(
				array( (string) $logo ),
				array(
					'edition' => 'de',
					'image'   => (string) $logo_de,
					'dry-run' => true,
				)
			)
		);
		$this->assertTrue( $dry['dry_run'] );
		$this->assertTrue( $dry['changed'] );
		$this->assertNull( MediaVersions::stored()->version_of( $logo, 'de' ) );

		$set = $this->run_command(
			static fn () => ( new MediaCommand() )->set_version(
				array( (string) $logo ),
				array(
					'edition' => 'de',
					'image'   => (string) $logo_de,
				)
			)
		);
		$this->assertSame( 'set_media_version', $set['action'] );
		$this->assertSame( $logo_de, MediaVersions::stored()->version_of( $logo, 'de' ) );

		$shown = $this->run_command( static fn () => ( new MediaCommand() )->versions( array( (string) $logo ), array() ) );
		unset( $shown['schema_version'] );
		$this->assertSame( ( new MediaVersionsService() )->get( Actor::command_line(), $logo ), $shown );
		$this->assertSame(
			array(
				array(
					'edition' => 'de',
					'shows'   => 'version',
					'id'      => (string) $logo_de,
					'title'   => 'Logo (Deutsch)',
				),
			),
			MediaCommand::version_rows( $shown )
		);
		$this->assertSame(
			array(
				array(
					'edition' => 'de',
					'shows'   => 'instead of',
					'id'      => (string) $logo,
					'title'   => 'Logo',
				),
			),
			MediaCommand::version_rows( ( new MediaVersionsService() )->get( Actor::command_line(), $logo_de ) )
		);

		$removed = $this->run_command( static fn () => ( new MediaCommand() )->remove_version( array( (string) $logo ), array( 'edition' => 'de' ) ) );
		$this->assertSame( 'remove_media_version', $removed['action'] );
		$this->assertTrue( $removed['changed'] );
		$this->assertTrue( MediaVersions::stored()->is_empty() );
	}

	public function test_seo_images_prints_every_item_of_the_report(): void {
		$images = array();

		for ( $index = 0; $index < 3; $index++ ) {
			$images[] = $this->image_with_sizes( 'photo-' . $index, 600, 400 );
		}

		$post = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		MediaReferences::store( $post, $images );

		$printed = $this->run_command( static fn () => ( new SeoCommand() )->images( array(), array( 'edition' => 'en' ) ) );

		$this->assertSame( 'en', $printed['edition'] );
		$this->assertSame( 3, $printed['images'] );
		$this->assertSame( 3, $printed['alt_missing'] );
		$this->assertSame( $images, array_column( $printed['items'], 'id' ) );
		$this->assertSame( array( ImageReport::NONE ), array_values( array_unique( array_column( $printed['items'], 'alt' ) ) ) );
		$this->assertArrayNotHasKey( 'next_cursor', $printed, 'WP-CLI prints every item at once.' );
	}

	/**
	 * Run a command and read the JSON it printed.
	 *
	 * @param callable $command Command.
	 * @return array<string,mixed>
	 */
	private function run_command( callable $command ): array {
		ob_start();

		try {
			$command();
		} finally {
			$output = (string) ob_get_clean();
		}

		$data = json_decode( $output, true );
		$this->assertIsArray( $data, $output );

		return $data;
	}
}
