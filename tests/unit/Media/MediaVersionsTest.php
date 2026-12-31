<?php
/**
 * The record of image versions, as stored.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Media;

use PHPUnit\Framework\TestCase;
use SiteChorus\Media\MediaVersions;

final class MediaVersionsTest extends TestCase {

	/**
	 * A record with a logo (12) that has an English and a French version,
	 * and an infographic (30) wider than WordPress keeps, with an English
	 * version.
	 *
	 * @return MediaVersions
	 */
	private static function record(): MediaVersions {
		return ( new MediaVersions() )
			->with_version( 12, 'en', 13, '2026/11/logo.png' )
			->with_version( 12, 'fr', 14, '2026/11/logo.png' )
			->with_version( 30, 'en', 31, '2026/11/infographic-scaled.png' );
	}

	public function test_the_stored_form_has_the_files_of_images_with_versions_and_the_versions_per_language(): void {
		$this->assertSame(
			'{"version":1,"files":{"12":"2026/11/logo.png","30":"2026/11/infographic-scaled.png"},"editions":{"en":{"12":13,"30":31},"fr":{"12":14}}}',
			self::record()->to_option()
		);

		$read = MediaVersions::from_option( self::record()->to_option() );

		$this->assertSame( self::record()->to_option(), $read->to_option() );
		$this->assertSame( 13, $read->version_of( 12, 'en' ) );
		$this->assertSame( 14, $read->version_of( 12, 'fr' ) );
		$this->assertNull( $read->version_of( 12, 'de' ) );
		$this->assertSame(
			array(
				'en' => 13,
				'fr' => 14,
			),
			$read->versions( 12 )
		);
		$this->assertSame( array( 'en' => 30 ), $read->originals( 31 ) );
		$this->assertSame(
			array(
				12 => 13,
				30 => 31,
			),
			$read->in_edition( 'en' )
		);
		$this->assertTrue( $read->has_edition( 'fr' ) );
		$this->assertFalse( $read->has_edition( 'de' ) );
		$this->assertSame( '2026/11/infographic-scaled.png', $read->file( 30 ) );
		$this->assertNull( $read->file( 13 ), 'The versions\' own files are not stored.' );
	}

	public function test_unreadable_values_and_broken_entries_count_as_no_versions(): void {
		foreach ( array( null, '', 'not json', '{"version":2,"files":{"12":"a.png"},"editions":{"en":{"12":13}}}', array( 'files' => array() ) ) as $stored ) {
			$this->assertTrue( MediaVersions::from_option( $stored )->is_empty() );
		}

		$read = MediaVersions::from_option(
			array(
				'version'  => 1,
				'files'    => array(
					'12'  => '2026/11/logo.png',
					'0'   => 'zero.png',
					'abc' => 'name.png',
					'20'  => '',
				),
				'editions' => array(
					'en' => array(
						'12' => 13,
						'20' => 21,
						'40' => 41,
						'15' => 'x',
					),
					'de' => array( '12' => 12 ),
					''   => array( '12' => 13 ),
					'fr' => 'none',
				),
			)
		);

		$this->assertSame( '{"version":1,"files":{"12":"2026/11/logo.png"},"editions":{"en":{"12":13}}}', $read->to_option(), 'An entry needs its image\'s file, two different IDs and a language.' );
	}

	public function test_removing_the_last_version_of_an_image_drops_its_file_and_an_empty_language(): void {
		$record = self::record()->without_version( 12, 'fr' );

		$this->assertFalse( $record->has_edition( 'fr' ) );
		$this->assertSame( '2026/11/logo.png', $record->file( 12 ), 'The English version still needs the file.' );

		$record = $record->without_version( 12, 'en' );

		$this->assertNull( $record->file( 12 ) );
		$this->assertSame( array( 30 => 31 ), $record->in_edition( 'en' ) );
		$this->assertTrue( $record->without_version( 30, 'en' )->is_empty() );
	}

	public function test_a_deleted_language_or_attachment_leaves_the_record(): void {
		$this->assertSame( '{"version":1,"files":{"12":"2026/11/logo.png","30":"2026/11/infographic-scaled.png"},"editions":{"en":{"12":13,"30":31}}}', self::record()->without_edition( 'fr' )->to_option() );

		$without_image = self::record()->without_attachment( 12 );
		$this->assertNull( $without_image->file( 12 ) );
		$this->assertSame( array(), $without_image->versions( 12 ) );

		$without_version = self::record()->without_attachment( 13 );
		$this->assertSame( array( 'fr' => 14 ), $without_version->versions( 12 ), 'The deleted English version leaves; the French one stays.' );

		$this->assertSame( self::record()->to_option(), self::record()->without_attachment( 99 )->to_option() );
	}

	public function test_a_changed_file_is_followed_only_for_images_with_versions(): void {
		$this->assertSame( '2026/12/logo-new.png', self::record()->with_file( 12, '2026/12/logo-new.png' )->file( 12 ) );
		$this->assertNull( self::record()->with_file( 13, '2026/12/version.png' )->file( 13 ) );
		$this->assertNull( self::record()->with_file( 77, '2026/12/other.png' )->file( 77 ) );
	}

	public function test_the_rules_keep_one_level_and_one_image_per_version_and_language(): void {
		$record = self::record();

		$this->assertNull( $record->problem( 12, 'de', 50 ), 'A new version for another language is fine.' );
		$this->assertNull( $record->problem( 12, 'en', 13 ), 'Setting the same version again is fine.' );
		$this->assertNull( $record->problem( 30, 'fr', 13 ), 'A version may stand in for another image in another language.' );
		$this->assertSame( array( 'reason' => MediaVersions::SAME_IMAGE ), $record->problem( 12, 'en', 12 ) );
		$this->assertSame(
			array(
				'reason'  => MediaVersions::CHAINED,
				'image'   => 12,
				'edition' => 'en',
			),
			$record->problem( 13, 'de', 50 ),
			'A version has no versions of its own.'
		);
		$this->assertSame( array( 'reason' => MediaVersions::CHAINED ), $record->problem( 40, 'en', 12 ), 'An image with versions is nobody\'s version.' );
		$this->assertSame(
			array(
				'reason' => MediaVersions::TAKEN,
				'image'  => 12,
			),
			$record->problem( 30, 'en', 13 ),
			'An image is the version of at most one image in each language.'
		);
	}

	public function test_the_stored_form_stays_within_32_kb(): void {
		$record = new MediaVersions();
		$count  = 0;

		while ( true ) {
			$next = $record->with_version( 1000 + $count, 'en', 5000 + $count, sprintf( '2026/11/an-infographic-with-a-long-name-%04d.png', $count ) );

			if ( ! $next->fits() ) {
				break;
			}

			$record = $next;
			++$count;
		}

		$this->assertLessThanOrEqual( MediaVersions::MAX_BYTES, strlen( $record->to_option() ) );
		$this->assertGreaterThan( 400, $count, 'About 500 images with versions fit.' );
	}

	public function test_an_address_matches_the_image_file_and_its_sizes_in_the_same_folder_with_the_same_extension(): void {
		$record = self::record();

		$this->assertSame( 12, $record->match( '2026/11/logo.png' ) );
		$this->assertSame( 12, $record->match( '/2026/11/logo.png' ) );
		$this->assertSame( 12, $record->match( '2026/11/logo-300x200.png' ) );
		$this->assertSame( 12, $record->match( '2026/11/logo-1536x1024.png' ) );
		$this->assertNull( $record->match( '2026/10/logo.png' ), 'Another folder.' );
		$this->assertNull( $record->match( '2026/11/logo.jpg' ), 'Another extension.' );
		$this->assertNull( $record->match( '2026/11/logo-large.png' ), 'Not a size.' );
		$this->assertNull( $record->match( '2026/11/other-logo.png' ) );
		$this->assertNull( $record->match( '2026/11/logo-300x200-150x100.png' ) );
		$this->assertNull( $record->match( '2026/11/logo' ) );
		$this->assertNull( ( new MediaVersions() )->match( '2026/11/logo.png' ) );
	}

	public function test_a_scaled_image_matches_its_scaled_file_its_original_and_its_sizes(): void {
		$record = self::record();

		$this->assertSame( 30, $record->match( '2026/11/infographic-scaled.png' ), 'The file WordPress shows at full size.' );
		$this->assertSame( 30, $record->match( '2026/11/infographic.png' ), 'The original before scaling.' );
		$this->assertSame( 30, $record->match( '2026/11/infographic-1024x2048.png' ), 'Sizes keep the original name.' );
		$this->assertNull( $record->match( '2026/11/infographic-scaled-1024x2048.png' ) );
	}

	public function test_the_size_of_a_file_is_found_in_the_images_own_data(): void {
		$meta = array(
			'width'          => 2560,
			'height'         => 5120,
			'file'           => '2026/11/infographic-scaled.png',
			'original_image' => 'infographic.png',
			'sizes'          => array(
				'medium' => array(
					'file'   => 'infographic-150x300.png',
					'width'  => 150,
					'height' => 300,
				),
				'large'  => array(
					'file'   => 'infographic-512x1024.png',
					'width'  => 512,
					'height' => 1024,
				),
			),
		);

		$this->assertSame( 'full', MediaVersions::size_of( $meta, 'infographic-scaled.png' ) );
		$this->assertSame( 'full', MediaVersions::size_of( $meta, 'infographic.png' ) );
		$this->assertSame( 'large', MediaVersions::size_of( $meta, 'infographic-512x1024.png' ) );
		$this->assertSame( 'medium', MediaVersions::size_of( $meta, 'infographic-150x300.png' ) );
		$this->assertNull( MediaVersions::size_of( $meta, 'infographic-1024x2048.png' ) );
		$this->assertNull( MediaVersions::size_of( $meta, '' ) );
		$this->assertNull( MediaVersions::size_of( array(), 'infographic.png' ) );
		$this->assertSame( 'logo.png', MediaVersions::basename( 'https://example.test/wp-content/uploads/2026/11/logo.png' ) );
	}
}
