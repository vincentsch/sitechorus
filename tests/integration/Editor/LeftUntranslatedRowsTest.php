<?php
/**
 * An original left untranslated in a language on purpose, as WordPress's
 * own screens show it: named so, and still translatable or linkable.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Editor;

use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editor\ClassicBox;
use SiteChorus\Editor\EditorForms;
use SiteChorus\Editor\ListColumns;
use SiteChorus\Editor\PostList;
use SiteChorus\Editor\TermScreen;
use SiteChorus\Editor\TranslationRows;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Tests\Support\EditorScreensTestCase;
use WP_Query;

final class LeftUntranslatedRowsTest extends EditorScreensTestCase {

	public function test_the_classic_box_names_it_and_still_offers_translate_and_link(): void {
		$guide = $this->post( 'Composting guide' );
		( new LeftUntranslated() )->set( Actor::command_line(), ObjectRef::post( $guide ), 'fr', true );

		$text = $this->text(
			$this->capture(
				static function () use ( $guide ): void {
					ClassicBox::render( get_post( $guide ) );
					EditorForms::print_forms();
				}
			)
		);

		$this->assertStringContainsString( 'French Hidden Left in English on purpose Translate… into French', $text );

		// A French page can still become its version.
		$french = $this->post( 'Guide du compost' );
		( new EditionAssignments() )->assign( Actor::system(), ObjectRef::post( $french ), 'fr' );
		$candidates = ClassicBox::candidates( get_post( $guide ), TranslationRows::for_current_user( ObjectRef::post( $guide ) ) );
		$this->assertArrayHasKey( $french, $candidates['French'] ?? array() );
	}

	public function test_the_post_list_shows_it_and_links_to_the_translate_dialog(): void {
		$guide = $this->post( 'Composting guide' );
		( new SettingsService() )->update( Actor::command_line(), array( 'untranslated_post_types' => array( 'post' ) ) );

		$GLOBALS['wp_query'] = new WP_Query( // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Sets up the screen as WordPress does.
			array(
				'post__in'  => array( $guide ),
				'post_type' => 'post',
			)
		);
		$cell                = $this->capture( static fn () => PostList::render_cell( ListColumns::COLUMN, $guide ) );

		$this->assertStringContainsString( 'German: Left untranslated', $cell );
		$this->assertStringContainsString( 'sc-mini--dashed', $cell );
		$this->assertMatchesRegularExpression( '/href="[^"]*view=translate[^"]*editions=de[^"]*" title="German: Left untranslated" data-sitechorus-translate=/', $cell );
	}

	public function test_a_term_screen_names_it_and_still_adds_or_links_the_version(): void {
		$garden = self::factory()->category->create( array( 'name' => 'Garden' ) );
		$garten = self::factory()->category->create( array( 'name' => 'Garten' ) );
		( new EditionAssignments() )->assign( Actor::system(), ObjectRef::term( $garten ), 'de' );
		( new LeftUntranslated() )->set( Actor::command_line(), ObjectRef::term( $garden ), 'de', true );

		$text = $this->text(
			$this->capture(
				static function () use ( $garden ): void {
					TermScreen::render( get_term( $garden ), 'category' );
					EditorForms::print_forms();
				}
			)
		);

		$this->assertStringContainsString( 'German Left in English on purpose Add the German version Link an existing category… Category in German Garten Link', $text );
	}
}
