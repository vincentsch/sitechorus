<?php
/**
 * The importer's rename of the main edition, and links with an origin.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Editions;

use SiteChorus\Content\EditionTerms;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionService;
use SiteChorus\Editions\EditionsStore;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Support\ServiceError;
use SiteChorus\Tests\Support\EditionsTestCase;

final class RenameForImportTest extends EditionsTestCase {

	public function test_the_main_edition_gets_a_new_id_everywhere(): void {
		$post = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$term = self::factory()->category->create();
		$this->assertSame( 'en', $this->stored_edition( ObjectRef::post( $post ) ) );

		$this->assertSame( array(), ( new EditionService() )->rename_blockers() );
		$this->assertTrue( ( new EditionService() )->rename_for_import( 'en', 'english' ) );

		$document = ( new EditionsStore() )->load();
		$this->assertNotNull( $document );
		$this->assertSame( 'english', $document->main_edition );
		$this->assertSame( array( 'english' ), $document->ids() );
		$this->assertSame( 'english', ( new EditionRegistry() )->main()->id );
		$this->assertTrue( ( new EditionRegistry() )->main()->is_live() );

		foreach ( array( EditionTerms::POST_TAXONOMY, EditionTerms::TERM_TAXONOMY ) as $taxonomy ) {
			$renamed = get_term_by( 'slug', 'english', $taxonomy );
			$this->assertInstanceOf( \WP_Term::class, $renamed, $taxonomy );
			$this->assertSame( 'english', $renamed->name );
			$this->assertFalse( get_term_by( 'slug', 'en', $taxonomy ) );
		}

		$this->assertSame( 'english', $this->stored_edition( ObjectRef::post( $post ) ) );
		$this->assertSame( 'english', $this->stored_edition( ObjectRef::term( $term ) ) );
		$this->assertSame( 'english', $this->index_row( ObjectRef::post( $post ) )['edition'] ?? null );
		$this->assertSame( array(), array_filter( ( new IndexTable() )->all(), static fn ( array $row ): bool => 'en' === $row['edition'] ) );
	}

	public function test_it_is_refused_once_a_person_made_something(): void {
		$this->add_edition( 'de', 'German' );
		$this->assertContains( 'editions', ( new EditionService() )->rename_blockers() );

		try {
			( new EditionService() )->rename_for_import( 'en', 'english' );
			$this->fail( 'The main edition was renamed although a person added a language.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_edition_id_immutable', $error->error_code );
		}

		$this->expectException( ServiceError::class );
		( new EditionService() )->rename_for_import( 'de', 'deutsch' );
	}

	public function test_the_new_id_needs_a_letter_and_the_refusal_names_the_rule(): void {
		try {
			( new EditionService() )->rename_for_import( 'en', '123' );
			$this->fail( 'The main edition was renamed to an ID without a letter.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_invalid_edition_id', $error->error_code );
			$this->assertSame( 'The language ID must be lowercase letters and numbers with at least one letter, optionally joined by hyphens, at most 20 characters, for example "de" or "de-at". "all", "none" and "default" are reserved.', $error->getMessage() );
		}

		$this->assertSame( 'en', ( new EditionRegistry() )->main()->id );
		$this->assertTrue( ( new EditionService() )->rename_for_import( 'en', 'en-419' ) );
		$this->assertSame( 'en-419', ( new EditionRegistry() )->main()->id );
	}

	public function test_a_link_records_the_origin_it_is_given(): void {
		$this->add_edition( 'de', 'German' );
		$english = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$german  = self::factory()->post->create( array( 'post_status' => 'publish' ) );

		( new TranslationGroups() )->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $english ),
				array(
					'id'      => $german,
					'edition' => 'de',
				),
			),
			false,
			GroupMeta::ORIGIN_IMPORTED
		);

		$this->assertSame( GroupMeta::ORIGIN_IMPORTED, GroupMeta::read( ObjectRef::post( $german ) )['origin'] );
		$this->assertNull( GroupMeta::read( ObjectRef::post( $english ) )['origin'], 'The original has no origin.' );
		$this->assertContains( 'groups', ( new EditionService() )->rename_blockers() );
	}
}
