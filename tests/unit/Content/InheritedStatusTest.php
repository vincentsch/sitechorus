<?php
/**
 * The publication status a translation inherits from its original.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Content;

use PHPUnit\Framework\TestCase;
use SiteChorus\Content\InheritedStatus;
use SiteChorus\Support\ServiceError;
use WP_Post;

final class InheritedStatusTest extends TestCase {

	public function test_a_translation_is_never_more_public_than_its_original(): void {
		$this->assertSame( 'publish', InheritedStatus::capped( 'publish', 'publish' ) );
		$this->assertSame( 'draft', InheritedStatus::capped( 'publish', 'draft' ) );
		$this->assertSame( 'pending', InheritedStatus::capped( 'publish', 'pending' ) );
		$this->assertSame( 'private', InheritedStatus::capped( 'publish', 'private' ) );
		$this->assertSame( 'future', InheritedStatus::capped( 'publish', 'future' ) );
		$this->assertSame( 'draft', InheritedStatus::capped( 'publish', 'auto-draft' ), 'Any other status counts as a draft.' );
		$this->assertSame( 'draft', InheritedStatus::capped( 'publish', 'some_plugin_status' ) );
	}

	public function test_a_request_for_less_is_kept(): void {
		$this->assertSame( 'draft', InheritedStatus::capped( 'draft', 'publish' ) );
		$this->assertSame( 'draft', InheritedStatus::capped( 'draft', 'future' ) );
		$this->assertSame( 'draft', InheritedStatus::capped( 'draft', 'draft' ) );
	}

	public function test_an_existing_translation_only_changes_when_asked_and_never_loses_what_it_has_to_a_cap(): void {
		$this->assertSame( 'publish', InheritedStatus::for_existing( 'publish', 'publish', 'draft' ) );
		$this->assertNull( InheritedStatus::for_existing( 'publish', 'publish', 'publish' ), 'Nothing to change.' );
		$this->assertNull( InheritedStatus::for_existing( 'publish', 'draft', 'draft' ), 'A draft original keeps a draft translation a draft.' );
		$this->assertNull( InheritedStatus::for_existing( 'publish', 'draft', 'publish' ), 'A translation published by hand stays published when its original went back to draft.' );
		$this->assertSame( 'private', InheritedStatus::for_existing( 'publish', 'private', 'draft' ) );
		$this->assertSame( 'draft', InheritedStatus::for_existing( 'draft', 'publish', 'publish' ), 'Asking for a draft is honoured.' );
	}

	public function test_only_publish_counts_as_published(): void {
		$this->assertTrue( InheritedStatus::is_published( 'publish' ) );
		$this->assertFalse( InheritedStatus::is_published( 'future' ) );
		$this->assertFalse( InheritedStatus::is_published( 'private' ) );
	}

	public function test_the_order_stays_the_published_statuses_and_the_password_adds_none(): void {
		$this->assertSame( array( 'draft', 'pending', 'private', 'future', 'publish' ), InheritedStatus::ORDER );
	}

	public function test_a_translation_is_more_public_when_its_status_comes_later_or_it_lacks_the_original_password(): void {
		// The case for which the password is a second step after the status.
		$this->assertSame( 'password', InheritedStatus::why_more_public( self::post( 'future' ), self::post( 'publish', 'garlic' ) ), 'A scheduled translation without a password of a protected published original goes live open.' );
		$this->assertSame( 'password', InheritedStatus::why_more_public( self::post( 'publish' ), self::post( 'publish', 'garlic' ) ) );
		$this->assertSame( 'not_published', InheritedStatus::why_more_public( self::post( 'publish' ), self::post( 'draft' ) ) );
		$this->assertSame( 'not_published', InheritedStatus::why_more_public( self::post( 'publish', 'garlic' ), self::post( 'draft', 'garlic' ) ), 'A password of its own does not make up for the status.' );
		$this->assertSame( 'not_published', InheritedStatus::why_more_public( self::post( 'publish' ), self::post( 'future' ) ) );
		$this->assertSame( 'not_published', InheritedStatus::why_more_public( self::post( 'private' ), self::post( 'pending' ) ) );
		$this->assertSame( 'not_published', InheritedStatus::why_more_public( self::post( 'publish' ), self::post( 'some_plugin_status' ) ), 'Any other status counts as a draft.' );
	}

	public function test_an_original_that_is_both_unpublished_and_protected_gives_not_published(): void {
		$this->assertSame( 'not_published', InheritedStatus::why_more_public( self::post( 'publish' ), self::post( 'draft', 'garlic' ) ) );
		$this->assertSame( 'not_published', InheritedStatus::why_more_public( self::post( 'future' ), self::post( 'future', 'garlic' ) ), 'A scheduled original is not published yet.' );
	}

	public function test_a_translation_that_is_not_more_public_takes_new_text(): void {
		$this->assertNull( InheritedStatus::why_more_public( self::post( 'draft' ), self::post( 'draft' ) ), 'A draft translation of a draft original.' );
		$this->assertNull( InheritedStatus::why_more_public( self::post( 'publish', 'kale' ), self::post( 'publish' ) ), 'A protected translation of an open original.' );
		$this->assertNull( InheritedStatus::why_more_public( self::post( 'publish', 'kale' ), self::post( 'publish', 'garlic' ) ), 'A password of its own counts.' );
		$this->assertNull( InheritedStatus::why_more_public( self::post( 'publish' ), self::post( 'publish' ) ) );
		$this->assertNull( InheritedStatus::why_more_public( self::post( 'draft' ), self::post( 'publish', 'garlic' ) ), 'Visitors cannot see a draft, so its password changes nothing.' );
		$this->assertNull( InheritedStatus::why_more_public( self::post( 'private' ), self::post( 'private', 'garlic' ) ) );
		$this->assertNull( InheritedStatus::why_more_public( self::post( 'pending' ), self::post( 'publish' ) ) );
	}

	public function test_a_translation_made_scheduled_or_published_gets_the_original_password_unless_it_has_its_own(): void {
		$this->assertSame( 'garlic', InheritedStatus::password_for( 'publish', self::post( 'draft' ), self::post( 'publish', 'garlic' ) ) );
		$this->assertSame( 'garlic', InheritedStatus::password_for( 'future', self::post( 'draft' ), self::post( 'future', 'garlic' ) ) );
		$this->assertNull( InheritedStatus::password_for( 'publish', self::post( 'draft', 'kale' ), self::post( 'publish', 'garlic' ) ), 'A password of its own stays.' );
		$this->assertNull( InheritedStatus::password_for( 'publish', self::post( 'draft' ), self::post( 'publish' ) ), 'An open original gives no password.' );
		$this->assertNull( InheritedStatus::password_for( 'private', self::post( 'draft' ), self::post( 'private', 'garlic' ) ), 'A private post needs none.' );
		$this->assertNull( InheritedStatus::password_for( 'draft', self::post( 'draft' ), self::post( 'publish', 'garlic' ) ) );
	}

	public function test_the_refusal_says_why_names_both_posts_and_never_the_password(): void {
		$refusal = InheritedStatus::refusal( 'password', 12, 11 );

		$this->assertSame( 'sitechorus_original_not_public', $refusal->error_code );
		$this->assertSame( 'The original has a password and its translation does not, so the translation was not changed.', $refusal->getMessage() );
		$this->assertSame(
			array(
				'reason'    => 'password',
				'post'      => 12,
				'source'    => 11,
				'next_step' => array( 'text' => 'Give the translation the original\'s password, then update it again.' ),
			),
			$refusal->details
		);

		$this->assertSame( 'The original is not published, so its translation was not changed.', InheritedStatus::refusal( 'not_published', 12, 11 )->getMessage() );
		$this->assertSame( 'Publish the original first, then update the translation.', InheritedStatus::next_step( 'not_published' ) );

		try {
			InheritedStatus::require_not_more_public( self::post( 'publish', '', 12 ), self::post( 'draft', 'garlic', 11 ) );
			$this->fail( 'A published translation of a draft takes no new text.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'not_published', $error->details['reason'] );
			$this->assertStringNotContainsString( 'garlic', (string) wp_json_encode( $error->details ) . $error->getMessage() );
		}

		InheritedStatus::require_not_more_public( self::post( 'draft', '', 12 ), self::post( 'draft', '', 11 ) );
		$this->addToAssertionCount( 1 );
	}

	/**
	 * A post with a status and a password.
	 *
	 * @param string $status   Post status.
	 * @param string $password Password, empty for none.
	 * @param int    $id       Post ID.
	 * @return WP_Post
	 */
	private static function post( string $status, string $password = '', int $id = 1 ): WP_Post {
		return new WP_Post(
			(object) array(
				'ID'            => $id,
				'post_status'   => $status,
				'post_password' => $password,
			)
		);
	}
}
