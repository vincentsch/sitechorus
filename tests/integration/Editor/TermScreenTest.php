<?php
/**
 * The "Translations" section of term edit screens and its forms.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Editor;

use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\ObjectEditions;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editor\EditorForms;
use SiteChorus\Editor\ListColumns;
use SiteChorus\Editor\TermScreen;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\EditorScreensTestCase;

final class TermScreenTest extends EditorScreensTestCase {

	/**
	 * The section of a term, with the forms printed at the end of the page.
	 *
	 * @param int $term_id Term.
	 * @return string
	 */
	private function section( int $term_id ): string {
		return $this->capture(
			static function () use ( $term_id ): void {
				TermScreen::render( get_term( $term_id ), 'category' );
				EditorForms::print_forms();
			}
		);
	}

	public function test_an_unlinked_term_offers_its_language_add_and_link(): void {
		$garden = self::factory()->category->create( array( 'name' => 'Garden' ) );
		$garten = self::factory()->category->create( array( 'name' => 'Garten' ) );
		( new EditionAssignments() )->assign( Actor::system(), ObjectRef::term( $garten ), 'de' );

		$html = $this->section( $garden );
		$text = $this->text( $html );

		$this->assertStringContainsString( 'Translations Language English German French Save language', $text );
		$this->assertStringContainsString( 'German Missing Add the German version Link an existing category… Category in German Garten Link', $text );
		$this->assertStringContainsString( 'French Hidden Missing Add the French version Link an existing category… No categories in French can be linked. Each language can have one version.', $text, 'As on posts, linking is offered next to adding, and says why nothing can be linked.' );
		$this->assertStringNotContainsString( 'Category in French', $text, 'No French category exists to link.' );
		$this->assertMatchesRegularExpression( '/<button type="submit" class="button" name="edition" value="de" form="sitechorus-form-add-term-version-term-' . $garden . '">/', $html );
		$this->assertMatchesRegularExpression( '/<select id="sitechorus-term-link-' . $garden . '-de" name="with" form="sitechorus-form-link-term-' . $garden . '-de">/', $html );
	}

	public function test_add_the_version_copies_links_and_opens_it(): void {
		$garden = self::factory()->category->create( array( 'name' => 'Garden' ) );

		$location = $this->submit( array( EditorForms::class, 'handle_add_term' ), EditorForms::ADD_TERM, 'term', $garden, array( 'edition' => 'de' ) );

		$this->assertMatchesRegularExpression( '/term\.php\?taxonomy=category&tag_ID=(\d+)$/', $location );
		preg_match( '/tag_ID=(\d+)$/', $location, $match );
		$copy = (int) $match[1];

		$this->assertSame( 'Garden', get_term( $copy )->name );
		$this->assertSame( 'de', $this->edition_of( ObjectRef::term( $copy ) ) );
		$this->assertSame( $this->group_meta( ObjectRef::term( $garden ) )['group'], $this->group_meta( ObjectRef::term( $copy ) )['group'] );
		$this->assertSame( 'Added the German version. Translate its name and description here.', $this->notice() );

		// Now the original links to it.
		$text = $this->text( $this->section( $garden ) );
		$this->assertStringContainsString( 'English · main language', $text );
		$this->assertStringContainsString( 'German Garden', $text );
		$this->assertStringContainsString( 'Unlink this term from its translations?', $text );
	}

	public function test_link_an_existing_term_and_change_an_unlinked_terms_language(): void {
		$garden = self::factory()->category->create( array( 'name' => 'Garden' ) );
		$garten = self::factory()->category->create( array( 'name' => 'Garten' ) );

		$this->submit( array( EditorForms::class, 'handle_set_language' ), EditorForms::SET_LANGUAGE, 'term', $garten, array( 'edition' => 'de' ) );
		$this->assertSame( 'de', $this->edition_of( ObjectRef::term( $garten ) ) );

		$this->submit( array( EditorForms::class, 'handle_link' ), EditorForms::LINK, 'term', $garden, array( 'with' => (string) $garten ) );
		$this->assertSame( 'Linked. The two are now translations of each other.', $this->notice() );

		$text = $this->text( $this->section( $garten ) );
		$this->assertStringContainsString( 'German version', $text );
		$this->assertStringContainsString( 'English Original Garden', $text );
		$this->assertStringNotContainsString( 'Save language', $text, 'A linked term keeps its language.' );
	}

	public function test_people_without_rights_see_the_rows_without_actions(): void {
		$garden = self::factory()->category->create( array( 'name' => 'Garden' ) );
		$garten = self::factory()->category->create( array( 'name' => 'Garten' ) );
		( new TranslationGroups() )->link(
			Actor::system(),
			'term',
			array(
				array( 'id' => $garden ),
				array(
					'id'      => $garten,
					'edition' => 'de',
				),
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );

		$html = $this->section( $garden );

		$this->assertStringContainsString( 'Ask an administrator to let you translate.', $this->text( $html ) );
		$this->assertStringNotContainsString( '<form', $html );
		$this->assertStringNotContainsString( 'Add the', $html );
	}

	public function test_the_row_after_quick_edit_and_after_adding_a_term_keeps_the_languages(): void {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		require_once ABSPATH . 'wp-admin/includes/ajax-actions.php';
		set_current_screen( 'edit-category' );
		TermScreen::register_hooks();
		$garten = self::factory()->category->create( array( 'name' => 'Garten' ) );
		( new EditionAssignments() )->assign( Actor::system(), ObjectRef::term( $garten ), 'de' );

		$edited = $this->answer_to(
			'inline-save-tax',
			'wp_ajax_inline_save_tax',
			array(
				'_inline_edit' => wp_create_nonce( 'taxinlineeditnonce' ),
				'taxonomy'     => 'category',
				'tax_ID'       => (string) $garten,
				'name'         => 'Garten und Balkon',
				'slug'         => 'garten',
			)
		);

		$this->assertStringContainsString( 'Garten und Balkon', $edited );
		$this->assertStringContainsString( ListColumns::cell( ObjectRef::TERM, $garten, 'Garten und Balkon' ), $edited );
		$this->assertSame( 'de', ( new ObjectEditions() )->of_term( get_term( $garten, 'category' ) ) );

		remove_all_filters( 'manage_edit-category_columns' );
		remove_all_filters( 'manage_category_custom_column' );

		$added = $this->answer_to(
			'add-tag',
			'wp_ajax_add_tag',
			array(
				'_wpnonce_add-tag' => wp_create_nonce( 'add-tag' ),
				'taxonomy'         => 'category',
				'screen'           => 'edit-category',
				'tag-name'         => 'Balcony',
			)
		);

		$this->assertStringContainsString( 'Balcony', $added );
		$balcony = (int) get_term_by( 'name', 'Balcony', 'category' )->term_id;
		$this->assertStringContainsString( ListColumns::cell( ObjectRef::TERM, $balcony, 'Balcony' ), $added );
	}
}
