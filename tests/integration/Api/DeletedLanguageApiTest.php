<?php
/**
 * What a deleted language takes with it, and the letter every new language
 * ID needs.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Media\MediaTexts;
use SiteChorus\Media\MediaTextsService;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Tests\Support\ApiTestCase;
use SiteChorus\Tests\Support\ImageFixtures;

final class DeletedLanguageApiTest extends ApiTestCase {

	use ImageFixtures;

	public function set_up(): void {
		parent::set_up();

		$this->set_permalink_structure( '/%postname%/' );
		$this->login_with_application_password( $this->admin() );
	}

	public function tear_down(): void {
		$this->set_permalink_structure( '' );

		parent::tear_down();
	}

	public function test_a_deleted_language_takes_its_notes_texts_address_words_and_the_x_default_choice_with_it(): void {
		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'fr', 'French' );

		$this->assertSame(
			200,
			$this->api(
				'PATCH',
				'/settings',
				array(),
				array(
					'translation_notes' => array(
						'de' => array( 'form_of_address' => 'informal' ),
						'fr' => array(
							'form_of_address' => 'formal',
							'instructions'    => 'Vouvoyez les lecteurs.',
						),
					),
					'suggestion'        => array(
						'texts' => array(
							'de' => array( 'go' => 'Weiter' ),
							'fr' => array( 'message' => 'Cette page existe en français.' ),
						),
					),
					'bases'             => array( 'fr' => array( 'search' => 'recherche' ) ),
					'x_default'         => 'fr',
				)
			)->get_status()
		);
		$this->assertSame( 200, $this->api( 'PATCH', '/settings', array(), array( 'bases' => array( 'fr' => array( 'search' => 'chercher' ) ) ) )->get_status() );

		$tomatoes = $this->image_with_sizes( 'tomatoes', 1200, 800 );
		$basil    = $this->image_with_sizes( 'basil', 1200, 800 );
		$thyme    = $this->image_with_sizes( 'thyme', 1200, 800 );
		$this->assertSame( 200, $this->api( 'PUT', '/media/' . $tomatoes . '/texts/fr', array(), array( 'alt' => 'Des tomates' ) )->get_status() );
		$this->assertSame( 200, $this->api( 'PUT', '/media/' . $tomatoes . '/texts/de', array(), array( 'alt' => 'Tomaten' ) )->get_status() );
		$this->assertSame( 200, $this->api( 'PUT', '/media/' . $basil . '/texts/fr', array(), array( 'caption' => 'Du basilic' ) )->get_status() );
		$this->assertSame( 200, $this->api( 'PUT', '/media/' . $thyme . '/texts/de', array(), array( 'alt' => 'Thymian' ) )->get_status() );

		$settings = ( new SettingsStore() )->get()->to_array();
		$texts    = array_map( static fn ( int $id ): array => MediaTextsService::stored( $id )->to_meta(), array( $tomatoes, $basil, $thyme ) );

		$preview = $this->data( $this->api( 'DELETE', '/editions/fr', array( 'dry_run' => 'true' ) ) );
		$this->assertTrue( $preview['dry_run'] );
		$this->assertSame(
			array(
				'Delete the language French.',
				'Its notes for translators, its texts for the language suggestion, and its texts on 2 images are deleted with it.',
				'The default version for search engines goes back to English, the main language.',
			),
			$preview['summary']
		);
		$this->assertSame( $settings, ( new SettingsStore() )->get()->to_array(), 'The dry run changes no setting.' );
		$this->assertSame( $texts, array_map( static fn ( int $id ): array => MediaTextsService::stored( $id )->to_meta(), array( $tomatoes, $basil, $thyme ) ), 'The dry run changes no image text.' );

		$deleted = $this->data( $this->api( 'DELETE', '/editions/fr' ) );
		$this->assertFalse( $deleted['dry_run'] );
		$this->assertSame(
			array(
				'Deleted the language French.',
				'Its notes for translators, its texts for the language suggestion, and its texts on 2 images were deleted with it.',
				'The default version for search engines went back to English, the main language.',
			),
			$deleted['summary']
		);

		$after = $this->data( $this->api( 'GET', '/settings' ) );
		$this->assertSame( array( 'de' ), array_keys( $after['translation_notes'] ), 'German keeps its notes.' );
		$this->assertSame( array( 'de' => array( 'go' => 'Weiter' ) ), $after['suggestion']['texts'] );
		$this->assertSame( array(), $after['bases'] );
		$this->assertSame( array(), $after['bases_previous'] );
		$this->assertNull( $after['x_default'], 'x-default is the main language again.' );

		$this->assertSame( array( 'de' => array( 'alt' => 'Tomaten' ) ), MediaTextsService::stored( $tomatoes )->to_meta(), 'German keeps its texts.' );
		$this->assertFalse( metadata_exists( 'post', $basil, MediaTexts::META ), 'An image left without texts loses the meta.' );
		$this->assertSame( array( 'de' => array( 'alt' => 'Thymian' ) ), MediaTextsService::stored( $thyme )->to_meta() );

		// A new language with the same ID starts without any of it.
		$this->assertSame(
			201,
			$this->api(
				'POST',
				'/editions',
				array(),
				array(
					'id'       => 'fr',
					'language' => 'fr',
					'locale'   => 'fr_FR',
					'name'     => 'French',
				)
			)->get_status()
		);
		$again = ( new SettingsStore() )->get();
		$this->assertArrayNotHasKey( 'fr', $again->translation_notes );
		$this->assertSame( array(), $again->suggestion_texts( 'fr' ) );
		$this->assertArrayNotHasKey( 'fr', $again->bases );
		$this->assertArrayNotHasKey( 'fr', $again->bases_previous );
		$this->assertNull( $again->x_default );

		$this->assertSame(
			array(
				'alt'         => null,
				'caption'     => null,
				'title'       => null,
				'description' => null,
				'from_main'   => MediaTexts::FIELDS,
			),
			$this->data( $this->api( 'GET', '/media/' . $basil . '/texts' ) )['editions']['fr'],
			'The new French has no texts of its own on the image.'
		);
		$this->assertSame( array(), MediaTextsService::stored( $tomatoes )->of( 'fr' ) );

		$this->assertSame(
			array( 'Delete the language French.' ),
			$this->data( $this->api( 'DELETE', '/editions/fr', array( 'dry_run' => 'true' ) ) )['summary'],
			'Nothing else to lose: no such sentence.'
		);
	}

	public function test_the_sentence_names_only_what_exists(): void {
		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'fr', 'French', false );

		$image = $this->image_with_sizes( 'tomatoes', 1200, 800 );
		$this->assertSame( 200, $this->api( 'PUT', '/media/' . $image . '/texts/fr', array(), array( 'alt' => 'Des tomates' ) )->get_status() );
		$this->assertSame( 200, $this->api( 'PATCH', '/settings', array(), array( 'suggestion' => array( 'texts' => array( 'de' => array( 'go' => 'Weiter' ) ) ) ) )->get_status() );

		$this->assertSame(
			array(
				'Delete the language French.',
				'Its texts on 1 image are deleted with it.',
			),
			$this->data( $this->api( 'DELETE', '/editions/fr', array( 'dry_run' => 'true' ) ) )['summary']
		);
		$this->assertSame(
			array(
				'Delete the language German.',
				'Its texts for the language suggestion are deleted with it.',
			),
			$this->data( $this->api( 'DELETE', '/editions/de', array( 'dry_run' => 'true' ) ) )['summary']
		);

		$this->assertSame(
			array(
				'Deleted the language French.',
				'Its texts on 1 image were deleted with it.',
			),
			$this->data( $this->api( 'DELETE', '/editions/fr' ) )['summary']
		);
		$this->assertFalse( metadata_exists( 'post', $image, MediaTexts::META ) );

		$this->add_edition( 'it', 'Italian', false );
		$this->assertSame(
			array( 'Deleted the language Italian.' ),
			$this->data( $this->api( 'DELETE', '/editions/it' ) )['summary'],
			'A language without notes, suggestion texts or image texts gets no such sentence.'
		);
	}

	public function test_a_deleted_language_takes_its_marks_left_untranslated_with_it(): void {
		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'fr', 'French' );

		$imprint = self::factory()->post->create(
			array(
				'post_type'  => 'page',
				'post_title' => 'Imprint',
			)
		);
		$news    = self::factory()->post->create( array( 'post_title' => 'Harbour news' ) );
		$other   = self::factory()->post->create( array( 'post_title' => 'Lighthouses' ) );
		$term    = self::factory()->category->create( array( 'name' => 'Internal' ) );
		$leave   = new LeftUntranslated();

		foreach ( array( ObjectRef::post( $imprint ), ObjectRef::post( $news ), ObjectRef::term( $term ) ) as $ref ) {
			$leave->set( Actor::system(), $ref, 'fr', true );
		}

		$leave->set( Actor::system(), ObjectRef::post( $news ), 'de', true );

		// Read once, so the meta caches hold the marks the delete has to take away.
		$this->assertSame( array( 'fr', 'de' ), LeftUntranslated::editions( ObjectRef::post( $news ) ) );
		$this->assertSame( array( 'fr' ), LeftUntranslated::editions( ObjectRef::term( $term ) ) );
		$this->assertSame( 'left_untranslated', $this->data( $this->api( 'GET', '/content/post/' . $imprint ) )['members']['fr']['status'] );

		$preview = $this->data( $this->api( 'DELETE', '/editions/fr', array( 'dry_run' => 'true' ) ) );
		$this->assertSame(
			array(
				'Delete the language French.',
				'Its marks on 3 items left untranslated on purpose are deleted with it.',
			),
			$preview['summary']
		);
		$this->assertSame( array( 'fr' ), LeftUntranslated::editions( ObjectRef::post( $imprint ) ), 'The dry run removes nothing.' );
		$this->assertSame( array( 'fr' ), LeftUntranslated::editions( ObjectRef::term( $term ) ) );

		$deleted = $this->data( $this->api( 'DELETE', '/editions/fr' ) );
		$this->assertSame(
			array(
				'Deleted the language French.',
				'Its marks on 3 items left untranslated on purpose were deleted with it.',
			),
			$deleted['summary']
		);

		$this->assertSame( array(), LeftUntranslated::editions( ObjectRef::post( $imprint ) ) );
		$this->assertSame( array( 'de' ), LeftUntranslated::editions( ObjectRef::post( $news ) ), 'German keeps its marks.' );
		$this->assertSame( array(), LeftUntranslated::editions( ObjectRef::term( $term ) ), 'Categories and tags lose theirs too.' );
		$this->assertSame( array( $news => array( 'de' ) ), LeftUntranslated::marks( ObjectRef::POST ), 'No row names French any more.' );
		$this->assertSame( array(), LeftUntranslated::marks( ObjectRef::TERM ) );

		// A new language with the same ID starts without them: the pages are missing there again.
		$this->assertSame(
			201,
			$this->api(
				'POST',
				'/editions',
				array(),
				array(
					'id'       => 'fr',
					'language' => 'fr',
					'locale'   => 'fr_FR',
					'name'     => 'French',
				)
			)->get_status()
		);

		foreach ( array( $imprint, $news, $other ) as $post ) {
			$this->assertSame( 'missing', $this->data( $this->api( 'GET', '/content/post/' . $post ) )['members']['fr']['status'] );
		}

		$this->assertSame( array( 'Delete the language French.' ), $this->data( $this->api( 'DELETE', '/editions/fr', array( 'dry_run' => 'true' ) ) )['summary'] );
	}

	public function test_the_marks_left_untranslated_are_named_only_when_there_are_any(): void {
		$this->add_edition( 'fr', 'French', false );
		$this->add_edition( 'it', 'Italian', false );

		$page = self::factory()->post->create(
			array(
				'post_type'  => 'page',
				'post_title' => 'Imprint',
			)
		);
		( new LeftUntranslated() )->set( Actor::system(), ObjectRef::post( $page ), 'fr', true );

		$this->assertSame(
			array(
				'Delete the language French.',
				'Its mark on 1 item left untranslated on purpose is deleted with it.',
			),
			$this->data( $this->api( 'DELETE', '/editions/fr', array( 'dry_run' => 'true' ) ) )['summary']
		);
		$this->assertSame(
			array( 'Delete the language Italian.' ),
			$this->data( $this->api( 'DELETE', '/editions/it', array( 'dry_run' => 'true' ) ) )['summary'],
			'A language without marks gets no such sentence.'
		);

		$image = $this->image_with_sizes( 'tomatoes', 1200, 800 );
		$this->assertSame( 200, $this->api( 'PUT', '/media/' . $image . '/texts/fr', array(), array( 'alt' => 'Des tomates' ) )->get_status() );

		$this->assertSame(
			array(
				'Deleted the language French.',
				'Its texts on 1 image and its mark on 1 item left untranslated on purpose were deleted with it.',
			),
			$this->data( $this->api( 'DELETE', '/editions/fr' ) )['summary']
		);
		$this->assertSame( array(), LeftUntranslated::editions( ObjectRef::post( $page ) ) );
	}

	public function test_a_new_id_needs_a_letter(): void {
		$refused = $this->assert_error(
			$this->api(
				'POST',
				'/editions',
				array(),
				array(
					'id'       => '123',
					'language' => 'de',
					'locale'   => 'de_DE',
					'name'     => 'German',
				)
			),
			400,
			'sitechorus_invalid_edition_id'
		);
		$this->assertSame(
			array(
				array(
					'code'    => 'sitechorus_invalid_edition_id',
					'field'   => 'id',
					'message' => 'The language ID must be lowercase letters and numbers with at least one letter, optionally joined by hyphens, at most 20 characters, for example "de" or "de-at". "all", "none" and "default" are reserved.',
				),
			),
			$refused['data']['details']['errors']
		);
		$this->assertSame( array( 'en' ), array_column( $this->data( $this->api( 'GET', '/editions' ) )['items'], 'id' ) );

		foreach ( array(
			'de'     => array( 'de', 'de_DE', 'German' ),
			'de-at'  => array( 'de-AT', 'de_AT', 'German (Austria)' ),
			'es-419' => array( 'es-419', 'es_MX', 'Spanish (Latin America)' ),
		) as $id => $fields ) {
			$created = $this->api(
				'POST',
				'/editions',
				array(),
				array(
					'id'       => $id,
					'language' => $fields[0],
					'locale'   => $fields[1],
					'name'     => $fields[2],
				)
			);
			$this->assertSame( 201, $created->get_status(), (string) $id );
			$this->assertSame( $id, $this->data( $created )['edition']['id'] );
		}
	}
}
