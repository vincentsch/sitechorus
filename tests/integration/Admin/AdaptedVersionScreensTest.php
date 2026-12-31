<?php
/**
 * Side by side and What changed for an adapted version, which a person
 * keeps in step with its original: no update to start, no decision to
 * make, "Edit by hand" first, the sentences that say so, and what stays
 * the same (keeping a part, one part translated on demand, mark as up to
 * date).
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Admin;

use SiteChorus\Admin\PartForms;
use SiteChorus\Admin\Screens;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostRoles;
use SiteChorus\Security\Actor;
use SiteChorus\Sync\SyncState;
use SiteChorus\Tests\Support\PartScreensTestCase;

final class AdaptedVersionScreensTest extends PartScreensTestCase {

	/**
	 * The English post about tomatoes with an adapted version in German.
	 *
	 * @return array{0:int,1:int} The original and the adapted version.
	 */
	private function adapted_post(): array {
		$posts = $this->translated_post();
		( new PostRoles() )->set( Actor::system(), ObjectRef::post( $posts[1] ), GroupMeta::ROLE_ADAPTATION );

		return $posts;
	}

	public function test_what_changed_puts_editing_by_hand_first_and_starts_no_update(): void {
		list( $source ) = $this->adapted_post();
		$this->edit(
			$source,
			array(
				'need a lot of water in summer' => 'need much more water in July',
				'never the leaves'              => 'never ever the leaves',
			)
		);

		$html = $this->render( Screens::CHANGES, $this->query( $source ) );
		$text = $this->text( $html );

		$this->assertStringContainsString( 'sc-chip sc-chip--warn">Outdated · 2 parts<', $html );
		$this->assertMatchesRegularExpression( '/class="button button-primary sc-head-action" href="[^"]*page=sitechorus-compare[^"]*filter=changed">Edit by hand</', $html );
		$this->assertSame( 1, substr_count( $html, 'button-primary' ) );
		$this->assertMatchesRegularExpression( '/<a class="button" href="[^"]*view=mark" data-sitechorus-dialog aria-haspopup="dialog">Mark as up to date</', $html );
		$this->assertStringContainsString( 'German still shows the old text. Runs leave adapted versions to you.', $text );
		$this->assertSame( 1, substr_count( $text, 'Mark as up to date' ), 'The header has it, so the intro does not repeat it.' );

		// Both parts with the old and the new text, as for any translation.
		$this->assertStringContainsString( 'Paragraph · changed Before Tomatoes need a lot of water in summer. Now Tomatoes need much more water in July.', str_replace( array( 'removed: ', 'added: ' ), '', $text ) );
		$this->assertStringContainsString( '2 parts changed, 0 added, 0 removed, 0 moved.', $text );

		// Nothing that would write it: no run, no words to translate, no command that updates.
		$this->assertStringNotContainsString( 'data-sitechorus-translate=', $html );
		$this->assertStringNotContainsString( 'Update 2 parts', $text );
		$this->assertStringNotContainsString( 'words to translate', $text );
		$this->assertStringContainsString( 'wp sitechorus sync ' . $source . ' --edition=de', $html );
		$this->assertStringNotContainsString( '--update', $html );
	}

	public function test_side_by_side_says_the_role_and_offers_the_same(): void {
		list( $source ) = $this->adapted_post();
		$this->add_edition( 'fr', 'French' );

		$html = $this->render( Screens::COMPARE, $this->query( $source ) );
		$text = $this->text( $html );
		$this->assertStringContainsString( 'Adapted version, translated by a coding agent on', $text );
		$this->assertStringContainsString( 'German <span class="sc-muted sc-small">Adapted version</span> <span class="sc-chip sc-chip--ok">Up to date', $html, 'The language tab says the role next to the state.' );
		$this->assertStringContainsString( 'German is up to date.', $text );
		$this->assertStringNotContainsString( 'Runs leave adapted versions to you.', $text, 'There is nothing to do.' );

		$this->change_original( $source, 'need a lot of water in summer', 'need much more water in July' );
		$html = $this->render( Screens::COMPARE, $this->query( $source ) );
		$text = $this->text( $html );
		$key  = $this->key_of( $source, 'more water' );

		$this->assertStringContainsString( 'sc-chip sc-chip--warn">Outdated · 1 part', $html );
		$this->assertStringContainsString( 'Runs leave adapted versions to you.', $text );
		$this->assertMatchesRegularExpression( '/class="button button-primary sc-head-action" href="[^"]*#' . preg_quote( PartForms::anchor( $key ), '/' ) . '">Edit by hand</', $html );
		$this->assertStringNotContainsString( 'Update 1 part', $text );
		$this->assertStringNotContainsString( '&quot;editions&quot;:[&quot;de&quot;]', $html, 'Only the French tab leads to the Translate dialog.' );
	}

	public function test_a_part_the_original_lost_stays_until_the_person_removes_it(): void {
		list( $source, $target ) = $this->adapted_post();
		$this->change_original( $source, "<!-- wp:paragraph -->\n<p>Water the roots, never the leaves.</p>\n<!-- /wp:paragraph -->\n\n", '' );

		$this->assertStringContainsString( 'German keeps this part until you remove it.', $this->text( $this->render( Screens::CHANGES, $this->query( $source ) ) ) );
		$this->assertStringContainsString( 'Remove it in the editor if it should go here too.', $this->text( $this->render( Screens::COMPARE, $this->query( $source ) ) ) );
		$this->assertStringContainsString( 'DE Water the roots', get_post_field( 'post_content', $target ) );
	}

	public function test_when_parts_only_moved_the_order_changes_in_the_editor(): void {
		list( $source, $target ) = $this->adapted_post();
		$heading                 = "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">How much water</h2>\n<!-- /wp:heading -->\n\n";
		$content                 = (string) get_post_field( 'post_content', $source );
		$this->write( $source, str_replace( '<!-- wp:list -->', $heading . '<!-- wp:list -->', str_replace( $heading, '', $content ) ) );

		foreach ( array( Screens::CHANGES, Screens::COMPARE ) as $screen ) {
			$html = $this->render( $screen, $this->query( $source ) );

			$this->assertStringContainsString( 'class="button button-primary sc-head-action" href="' . esc_url( (string) get_edit_post_link( $target, 'raw' ) ) . '">Open in editor<', $html, $screen );
			$this->assertStringNotContainsString( 'Update the order of parts', $html, $screen );
		}
	}

	public function test_a_part_the_person_wrote_is_one_of_the_changed_parts_and_can_be_kept_or_translated_alone(): void {
		list( $source, $target ) = $this->adapted_post();
		$this->edit_parts( $target, array( $this->key_of( $target, 'Water the roots' ) => 'Meine eigenen Worte.' ) );
		$this->edit(
			$source,
			array(
				'need a lot of water in summer' => 'need much more water in July',
				'never the leaves'              => 'never ever the leaves',
			)
		);
		$key  = $this->key_of( $source, 'never ever' );
		$calm = function ( string $html, string $screen ): void {
			$this->assertStringContainsString( 'sc-chip sc-chip--warn">Outdated · 2 parts<', $html, $screen );
			$this->assertMatchesRegularExpression( '/class="button button-primary sc-head-action" href="[^"]*page=sitechorus-compare[^"]*">Edit by hand</', $html, $screen );
			$this->assertStringNotContainsString( 'ecision', $this->text( $html ), $screen . ': nothing waits for a decision, as nothing would overwrite the text.' );
			$this->assertStringNotContainsString( 'sc-part--decision', $html, $screen );
			$this->assertStringNotContainsString( 'sc-callout', $html, $screen );
		};

		$html = $this->render( Screens::CHANGES, $this->query( $source ) );
		$calm( $html, Screens::CHANGES );
		$this->assertStringContainsString( 'Lena Hartmann changed the original in 2 places.', $this->text( $html ) );
		$this->assertStringContainsString( 'In German now Meine eigenen Worte. You edited the German text of this part.', $this->text( $html ) );

		// "Edit by hand" leads to both parts. The one the person wrote keeps its choices.
		$html = $this->render( Screens::COMPARE, $this->query( $source, array( 'filter' => 'changed' ) ) );
		$calm( $html, Screens::COMPARE );
		$this->assertSame( 2, substr_count( $html, '<div class="sc-part sc-part--changed"' ) );
		$this->assertStringContainsString( 'Changed 2', $this->text( $html ) );
		$this->assertMatchesRegularExpression( '/>Keep mine<[^>]*> paragraph 3</', $html );
		$this->assertMatchesRegularExpression( '/data-sitechorus-translate="[^"]*&quot;take&quot;[^"]*"[^>]*>Translate this part/', $html, 'One part on demand is the person\'s choice.' );

		$this->submit(
			Screens::COMPARE,
			$this->query( $source ),
			array(
				'sitechorus_action' => PartForms::KEEP,
				'key'               => $key,
			)
		);
		$this->assertSame( 1, $this->state_of( $target )->changed_parts() );
		$this->assertTrue( GroupMeta::is_adaptation( ObjectRef::post( $target ) ) );
		$this->assertStringContainsString( 'Outdated · 1 part', $this->text( $this->render( Screens::CHANGES, $this->query( $source ) ) ) );
	}

	public function test_a_part_the_person_wrote_that_the_original_lost_is_kept_or_removed_side_by_side(): void {
		list( $source, $target ) = $this->adapted_post();
		$this->edit_parts( $target, array( $this->key_of( $target, 'Water the roots' ) => 'Meine eigenen Worte.' ) );
		$this->change_original( $source, "<!-- wp:paragraph -->\n<p>Water the roots, never the leaves.</p>\n<!-- /wp:paragraph -->\n\n", '' );

		$changes = $this->text( $this->render( Screens::CHANGES, $this->query( $source ) ) );
		$this->assertStringContainsString( 'Outdated · 1 part', $changes );
		$this->assertStringContainsString( 'German keeps this part until you remove it.', $changes );
		$this->assertStringNotContainsString( 'Side by side asks you', $changes );

		$html = $this->render( Screens::COMPARE, $this->query( $source ) );
		$this->assertStringContainsString( 'Paragraph · removed This part is no longer in the original. Keep it as your own text, or remove it.', $this->text( $html ) );
		$this->assertStringNotContainsString( 'Needs a decision', $html );

		$this->submit(
			Screens::COMPARE,
			$this->query( $source ),
			array(
				'sitechorus_action' => PartForms::REMOVE,
				'key'               => $this->state_of( $target )->conflicts()[0]->decision_key(),
			)
		);
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $this->state_of( $target )->status );
		$this->assertStringNotContainsString( 'Meine eigenen Worte.', get_post_field( 'post_content', $target ) );
	}

	public function test_mark_as_up_to_date_settles_it_and_it_stays_an_adapted_version(): void {
		list( $source, $target ) = $this->adapted_post();
		$this->edit_parts( $target, array( $this->key_of( $target, 'Water the roots' ) => 'Meine eigenen Worte.' ) );
		$this->edit(
			$source,
			array(
				'need a lot of water in summer' => 'need much more water in July',
				'never the leaves'              => 'never ever the leaves',
			)
		);

		$redirect = $this->submit( Screens::CHANGES, $this->query( $source ), array( 'sitechorus_action' => PartForms::MARK ) );

		$this->assertStringContainsString( 'page=sitechorus-changes', (string) $redirect );
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $this->state_of( $target )->status );
		$this->assertTrue( GroupMeta::is_adaptation( ObjectRef::post( $target ) ) );
		$this->assertStringContainsString( 'DE Tomatoes need a lot of water in summer.', get_post_field( 'post_content', $target ), 'The text stays the person\'s.' );
		$this->assertStringContainsString( 'Meine eigenen Worte.', get_post_field( 'post_content', $target ) );
	}
}
