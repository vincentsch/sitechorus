<?php
/**
 * What an error tells a person about posts they may not see.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Security;

use ReflectionProperty;
use SiteChorus\Cli\Output;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Security\ErrorForReader;
use SiteChorus\Support\ServiceError;
use SiteChorus\Tests\Support\EditionsTestCase;
use WP_CLI;
use WP_CLI\ExitException;
use WP_CLI\Loggers\Execution;

final class ErrorForReaderTest extends EditionsTestCase {

	private const NEUTRAL = 'This is about a page you may not see.';

	private Actor $reader;

	private int $draft;

	private int $public;

	public function set_up(): void {
		parent::set_up();

		$reader = self::factory()->user->create_and_get( array( 'role' => 'author' ) );
		$reader->add_cap( Capabilities::TRANSLATE );

		$this->reader = Actor::user( $reader->ID, Actor::CHANNEL_API );
		$this->draft  = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$this->public = self::factory()->post->create();
	}

	public function tear_down(): void {
		( new ReflectionProperty( WP_CLI::class, 'capture_exit' ) )->setValue( null, false );

		parent::tear_down();
	}

	/**
	 * Errors that name the draft in a way no list of keys foresees.
	 *
	 * @return array<string,array{callable(int,int):array<string,mixed>}>
	 */
	public function details_that_name_it(): array {
		return array(
			'a key nobody listed'  => array( static fn ( int $draft ): array => array( 'neighbour' => $draft ) ),
			'text'                 => array( static fn ( int $draft ): array => array( 'neighbour' => (string) $draft ) ),
			'a list'               => array( static fn ( int $draft, int $other ): array => array( 'neighbours' => array( $other, $draft ) ) ),
			'far down'             => array( static fn ( int $draft ): array => array( 'a' => array( array( 'b' => array( 'c' => $draft ) ) ) ) ),
			'beside its own title' => array(
				static fn ( int $draft ): array => array(
					'found' => array(
						'object' => array(
							'kind' => 'post',
							'id'   => $draft,
						),
						'title'  => 'Secret plans',
					),
				),
			),
		);
	}

	/**
	 * @dataProvider details_that_name_it
	 *
	 * @param callable(int,int):array<string,mixed> $details The error's details.
	 */
	public function test_an_error_that_names_a_hidden_post_anywhere_keeps_only_its_code( callable $details ): void {
		$error = ServiceError::refused( 'sitechorus_something_new', 'Something about "Secret plans".', $details( $this->draft, $this->public ) + array( 'edition' => 'de' ) );
		$shown = ErrorForReader::of( $error, $this->reader );

		$this->assertSame(
			array(
				'code'    => 'sitechorus_something_new',
				'message' => self::NEUTRAL,
				'kind'    => $error->kind->value,
				'details' => array(
					'hidden'    => true,
					'next_step' => array( 'text' => 'Ask someone who may edit that page.' ),
				),
			),
			$shown->to_array()
		);

		// Whoever may edit the draft gets the error as it is, and so does everyone once it is public.
		$this->assertSame( $error, ErrorForReader::of( $error, Actor::system() ) );
		wp_publish_post( $this->draft );
		$this->assertSame( $error, ErrorForReader::of( $error, $this->reader ) );
	}

	public function test_a_missing_right_keeps_its_sentence_and_the_posts_the_person_may_see(): void {
		$name  = static fn ( int $id ): array => array(
			'kind' => 'post',
			'id'   => $id,
		);
		$error = ServiceError::forbidden( 'sitechorus_forbidden_objects', 'You can only link posts and terms you are allowed to edit.', array( 'objects' => array( $name( $this->public ), $name( $this->draft ) ) ) );
		$shown = ErrorForReader::of( $error, $this->reader );

		$this->assertSame( $error->getMessage(), $shown->getMessage() );
		$this->assertSame(
			array(
				'hidden'  => true,
				'objects' => array( $name( $this->public ), array( 'hidden' => true ) ),
			),
			$shown->details
		);
	}

	public function test_a_number_that_is_no_post_hides_nothing(): void {
		$errors = array(
			ServiceError::invalid(
				'sitechorus_text_too_long',
				"The text for part \"blocks/{$this->draft}/p\" can have at most {$this->draft} characters.",
				array(
					'key'        => "blocks/{$this->draft}/p",
					'max_length' => $this->draft,
				)
			),
			ServiceError::refused(
				'sitechorus_tracks_other_source',
				"Term {$this->draft} is translated from term {$this->draft}.",
				array(
					'term'   => $this->draft,
					'source' => $this->draft,
				)
			),
			ServiceError::forbidden(
				'sitechorus_forbidden_objects',
				'You can only link posts and terms you are allowed to edit.',
				array(
					'objects' => array(
						array(
							'kind' => 'term',
							'id'   => $this->draft,
						),
					),
				)
			),
			// What someone wrote can be a number, and so can the share of a price.
			ServiceError::refused(
				'sitechorus_segments_rejected',
				'No part could be applied.',
				array(
					'skipped' => array(
						array(
							'key'  => 'title',
							'text' => (string) $this->draft,
						),
					),
					'share'   => $this->draft,
				)
			),
			ServiceError::refused( 'sitechorus_not_a_translation', "The page \"{$this->draft} Gründe für Sport\" is not a translation of another post.", array( 'post' => $this->public ) ),
			ServiceError::refused( 'sitechorus_not_a_translation', "Die Seite „{$this->draft} Gründe für Sport“ ist keine Übersetzung.", array( 'post' => $this->public ) ),
			// Asking for an image by a hidden post's ID gets the answer any other number gets.
			ServiceError::not_found(
				'sitechorus_object_not_found',
				"There is no media file with the ID {$this->draft}.",
				array(
					'kind' => 'post',
					'id'   => $this->draft,
				)
			),
		);

		foreach ( $errors as $error ) {
			$this->assertSame( $error, ErrorForReader::of( $error, $this->reader ), $error->getMessage() );
		}
	}

	public function test_wp_cli_answers_the_person_it_runs_as(): void {
		$refuse = function (): never {
			$refusal = ServiceError::refused( 'sitechorus_not_a_translation', "Post {$this->draft} is the original.", array( 'post' => $this->draft ) );
			throw $refusal;
		};

		wp_set_current_user( 0 );
		$this->assertSame( array( 'post' => $this->draft ), $this->printed( $refuse )['details'], 'The trusted command line sees everything.' );

		wp_set_current_user( $this->reader->user_id );
		$error = $this->printed( $refuse );
		$this->assertSame( array( 'sitechorus_not_a_translation', self::NEUTRAL, true ), array( $error['code'], $error['message'], $error['details']['hidden'] ) );
		$this->assertArrayNotHasKey( 'post', $error['details'] );
	}

	/**
	 * The error a command prints.
	 *
	 * @param callable $body The command.
	 * @phpstan-param callable(): never $body
	 * @return array<string,mixed>
	 */
	private function printed( callable $body ): array {
		WP_CLI::set_logger( new Execution() );
		( new ReflectionProperty( WP_CLI::class, 'capture_exit' ) )->setValue( null, true );
		ob_start();

		try {
			Output::run( $body );
		} catch ( ExitException $exit ) {
			$this->assertSame( Output::EXIT_REFUSED, $exit->getCode() );
		} finally {
			$printed = (string) ob_get_clean();
			WP_CLI::set_logger( null );
		}

		return json_decode( $printed, true )['error'];
	}
}
