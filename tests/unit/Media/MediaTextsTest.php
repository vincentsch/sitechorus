<?php
/**
 * The texts of media files per language, as stored.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Media;

use PHPUnit\Framework\TestCase;
use SiteChorus\Media\MediaTexts;

final class MediaTextsTest extends TestCase {

	public function test_stored_texts_keep_only_non_empty_texts_of_known_fields_in_field_order(): void {
		$texts = MediaTexts::from_meta(
			array(
				'de' => array(
					'title'   => 'Tomaten',
					'alt'     => 'Tomatenpflanzen',
					'caption' => '',
					'colour'  => 'rot',
				),
				'fr' => array(
					'alt'         => '   ',
					'description' => null,
				),
				'it' => 'Pomodori',
				7    => array( 'alt' => 'Seven' ),
				'nl' => array( 'alt' => array( 'Tomaten' ) ),
				'es' => array( 'caption' => 'Tomates' ),
				''   => array( 'alt' => 'None' ),
			)
		);

		$this->assertSame(
			array(
				'de' => array(
					'alt'   => 'Tomatenpflanzen',
					'title' => 'Tomaten',
				),
				'es' => array( 'caption' => 'Tomates' ),
			),
			$texts->to_meta()
		);
		$this->assertSame( 'Tomatenpflanzen', $texts->text( 'de', MediaTexts::ALT ) );
		$this->assertNull( $texts->text( 'de', MediaTexts::CAPTION ), 'An empty text is no text.' );
		$this->assertNull( $texts->text( 'fr', MediaTexts::ALT ) );
		$this->assertSame( array(), $texts->of( 'fr' ), 'An edition without texts is dropped.' );
	}

	public function test_anything_but_an_array_reads_as_no_texts(): void {
		foreach ( array( '', 'a:0:{}', null, false, 42 ) as $stored ) {
			$this->assertTrue( MediaTexts::from_meta( $stored )->is_empty() );
		}

		$this->assertSame( array(), MediaTexts::none()->to_meta() );
	}

	public function test_changes_set_and_remove_texts_and_leave_fields_not_named_alone(): void {
		$texts = MediaTexts::from_meta(
			array(
				'de' => array(
					'alt'     => 'Tomatenpflanzen',
					'caption' => 'Im Hochbeet',
				),
				'fr' => array( 'alt' => 'Plants de tomates' ),
			)
		);

		$changed = $texts->with(
			'de',
			array(
				'alt'     => 'Tomatenpflanzen im Hochbeet',
				'title'   => 'Tomaten',
				'other'   => 'ignored',
				'caption' => null,
			)
		);

		$this->assertSame(
			array(
				'de' => array(
					'alt'   => 'Tomatenpflanzen im Hochbeet',
					'title' => 'Tomaten',
				),
				'fr' => array( 'alt' => 'Plants de tomates' ),
			),
			$changed->to_meta()
		);
		$this->assertSame( array( 'alt', 'caption', 'title' ), $changed->changed_fields( $texts, 'de' ) );
		$this->assertSame( array(), $changed->changed_fields( $texts, 'fr' ) );
		$this->assertSame( 'Im Hochbeet', $texts->text( 'de', 'caption' ), 'Immutable.' );
	}

	public function test_removing_the_last_texts_drops_the_edition_and_then_everything(): void {
		$texts = MediaTexts::from_meta( array( 'de' => array( 'alt' => 'Tomatenpflanzen' ) ) );

		$empty = $texts->with( 'de', array( 'alt' => '' ) );

		$this->assertTrue( $empty->is_empty() );
		$this->assertSame( array(), $empty->to_meta() );
		$this->assertSame( array( 'alt' ), $empty->changed_fields( $texts, 'de' ) );
		$this->assertTrue( MediaTexts::none()->with( 'de', array( 'alt' => null ) )->is_empty() );
	}

	public function test_an_unchanged_text_is_no_change(): void {
		$texts = MediaTexts::from_meta( array( 'de' => array( 'alt' => 'Tomatenpflanzen' ) ) );

		$this->assertSame( array(), $texts->with( 'de', array( 'alt' => 'Tomatenpflanzen' ) )->changed_fields( $texts, 'de' ) );
	}
}
