<?php
/**
 * What the importer reads as an object's language.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Import;

use SiteChorus\Content\EditionTerms;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Import\Polylang\ContentState;
use SiteChorus\Tests\Support\EditionsTestCase;

final class ContentStateTest extends EditionsTestCase {

	public function test_an_object_with_two_language_terms_counts_as_the_language_the_site_reads(): void {
		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'fr', 'French' );

		$english  = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$german   = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$category = self::factory()->category->create();

		// Two requests wrote at the same moment: each object kept the main language and another one.
		wp_set_object_terms( $english, array( 'en', 'fr' ), EditionTerms::POST_TAXONOMY, false );
		wp_set_object_terms( $german, array( 'en', 'de' ), EditionTerms::POST_TAXONOMY, false );
		wp_set_object_terms( (int) get_term( $category )->term_taxonomy_id, array( 'en', 'fr' ), EditionTerms::TERM_TAXONOMY, false );

		$state = new ContentState();

		$this->assertSame( 'en', $this->stored_edition( ObjectRef::post( $english ) ) );
		$this->assertSame( 'en', $state->edition( 'post', $english ) );
		$this->assertSame( 'de', $this->stored_edition( ObjectRef::post( $german ) ) );
		$this->assertSame( 'de', $state->edition( 'post', $german ) );
		$this->assertSame( 'en', $this->stored_edition( ObjectRef::term( $category ) ) );
		$this->assertSame( 'en', $state->edition( 'term', $category ) );

		// Every language is kept too, for the verification and the repair.
		$this->assertSame( array( 'en', 'fr' ), $state->editions( 'post', $english ) );
		$this->assertSame( array( 'de', 'en' ), $state->editions( 'post', $german ) );
		$this->assertSame(
			array(
				array(
					'kind'     => 'post',
					'id'       => $english,
					'editions' => array( 'en', 'fr' ),
				),
				array(
					'kind'     => 'post',
					'id'       => $german,
					'editions' => array( 'de', 'en' ),
				),
				array(
					'kind'     => 'term',
					'id'       => $category,
					'editions' => array( 'en', 'fr' ),
				),
			),
			$state->with_two_languages()
		);
	}

	public function test_an_object_with_one_language_or_none_is_not_counted_as_two(): void {
		$page    = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$without = self::factory()->post->create( array( 'post_type' => 'page' ) );
		wp_delete_object_term_relationships( $without, EditionTerms::POST_TAXONOMY );

		$state = new ContentState();

		$this->assertSame( array( 'en' ), $state->editions( 'post', $page ) );
		$this->assertSame( array(), $state->editions( 'post', $without ) );
		$this->assertSame( array(), $state->with_two_languages() );
	}
}
