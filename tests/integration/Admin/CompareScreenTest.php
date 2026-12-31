<?php
/**
 * Side by side: the rows, the states of the header, saving a part by hand
 * (refused for a lost marker or a part changed meanwhile), the decisions
 * and their three choices, marking as up to date and publishing, each
 * with its refusals.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Admin;

use SiteChorus\Admin\CompareScreen;
use SiteChorus\Admin\PartForms;
use SiteChorus\Admin\Screens;
use SiteChorus\Admin\TranslateRequest;
use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostCopier;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Security\HtmlFiltering;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Sync\PartState;
use SiteChorus\Sync\Sync;
use SiteChorus\Sync\SyncState;
use SiteChorus\Tests\Support\PartScreensTestCase;

final class CompareScreenTest extends PartScreensTestCase {

	public function test_an_up_to_date_translation_shows_every_part_next_to_its_original(): void {
		list( $source, $target ) = $this->translated_post();

		$html = $this->render( Screens::COMPARE, $this->query( $source ) );
		$text = $this->text( $html );

		$this->assertStringContainsString( '<h1 lang="de" dir="ltr">DE Watering tomatoes</h1>', $html );
		$this->assertStringContainsString( 'sc-chip sc-chip--ok">Up to date', $html );
		$this->assertStringContainsString( 'German version of "Watering tomatoes". Translated by a coding agent on', $text, 'The parts came through the parts workflow.' );
		$this->assertStringContainsString( 'German is up to date.', $text );
		$this->assertStringContainsString( 'All parts 7 Changed 0 Needs a decision 0 Edited by hand 0', $text, 'Title, address, heading, three paragraphs and a list item.' );
		$this->assertStringContainsString( 'Open in editor', $text );
		$this->assertStringContainsString( 'View page', $text );
		$this->assertStringNotContainsString( 'sc-head-action', $html, 'Up to date has no primary action.' );

		// The title row, then the address row with the full address as help.
		$this->assertMatchesRegularExpression( '/sc-kind"[^>]*>Title<.*sc-kind"[^>]*>Title<.*sc-kind"[^>]*>Address<.*watering-tomatoes.*sc-kind"[^>]*>Address</s', $html );
		$this->assertStringContainsString( \SiteChorus\Admin\Labels::readable_address( (string) get_permalink( $target ) ), $text );

		// Kinds, markers as tags, and the translation in its language.
		$this->assertMatchesRegularExpression( '/sc-kind" lang="en-US" dir="ltr">Heading</', $html, 'Labels are the admin\'s words, in its language.' );
		$this->assertMatchesRegularExpression( '/sc-kind"[^>]*>List item</', $html );
		$this->assertStringContainsString( 'Read the <span class="sc-ph" dir="ltr">&lt;1&gt;</span>mulch guide<span class="sc-ph" dir="ltr">&lt;/1&gt;</span> before you start.', $html );
		$this->assertMatchesRegularExpression( '/<div class="sc-trans" lang="de" dir="ltr">/', $html );
		$this->assertMatchesRegularExpression( '/<div class="sc-orig" lang="en" dir="ltr">/', $html );

		// Each translation cell has an editor labelled with its part.
		$this->assertStringContainsString( '>German text of paragraph 2</label>', $html );
		$this->assertStringContainsString( 'Keep the markers &lt;1&gt; and &lt;/1&gt;; they stand for the link.', $html );
		$this->assertStringContainsString( 'name="sitechorus_action" value="save"', $html );
		$this->assertStringContainsString( 'data-sitechorus-parts>', $html, 'The script reads every part again after a run.' );

		// "Edit" is a button; the keyboard help is the script's, so the page without it has none.
		$this->assertStringContainsString( '<summary class="button">Edit<span class="screen-reader-text"> German paragraph 2</span></summary>', $html );
		$this->assertStringNotContainsString( 'Ctrl+Enter', $html );
		$this->assertStringNotContainsString( 'Escape cancels', $html );
	}

	public function test_a_changed_original_shows_the_diff_and_the_update_action(): void {
		list( $source ) = $this->translated_post();
		$this->change_original( $source, 'need a lot of water in summer', 'need much more water in July' );
		$key = $this->key_of( $source, 'more water' );

		$html = $this->render( Screens::COMPARE, $this->query( $source ) );
		$text = $this->text( $html );

		$this->assertStringContainsString( 'sc-chip sc-chip--warn">Outdated · 1 part', $html );
		$this->assertStringContainsString( 'Lena Hartmann changed the original on', $text, 'The author of the latest revision names the person.' );
		$this->assertStringContainsString( 'Changed 1', $text );
		$this->assertMatchesRegularExpression( '/class="sc-part sc-part--changed" id="' . preg_quote( PartForms::anchor( $key ), '/' ) . '"[^>]*data-sitechorus-attention/', $html );
		$this->assertStringContainsString( 'Paragraph · changed', $text );
		$this->assertStringContainsString( 'Tomatoes need <del><span class="screen-reader-text">removed: </span>a lot of</del><ins><span class="screen-reader-text">added: </span>much more</ins> water in <del><span class="screen-reader-text">removed: </span>summer</del><ins><span class="screen-reader-text">added: </span>July</ins>.', $html );
		$this->assertStringContainsString( 'Show the version the translation was made from', $text );
		$this->assertMatchesRegularExpression( '/<details class="sc-was">.*Tomatoes need a lot of water in summer\./s', $html, 'The old text without marks.' );

		// "Update 1 part" opens the Translate dialog for this item.
		$request = TranslateRequest::objects( array( \SiteChorus\Content\ObjectRef::post( $source ) ), array( 'de' ), 'compare' );
		$this->assertMatchesRegularExpression( '/class="button button-primary sc-head-action" href="' . preg_quote( esc_url( $request->url() ), '/' ) . '" data-sitechorus-translate="[^"]+" aria-haspopup="dialog">Update 1 part</', $html );
		$this->assertStringContainsString( 'Edit by hand', $text );
		$this->assertMatchesRegularExpression( '/href="[^"]*view=mark" data-sitechorus-dialog aria-haspopup="dialog">Mark as up to date</', $html );

		$changed = $this->text( $this->render( Screens::COMPARE, $this->query( $source, array( 'filter' => 'changed' ) ) ) );
		$this->assertStringContainsString( 'more water', $changed );
		$this->assertStringNotContainsString( 'Water the roots', $changed, 'The filter shows changed parts only.' );
	}

	public function test_saving_a_part_by_hand_makes_it_the_persons_own(): void {
		list( $source, $target ) = $this->translated_post();
		$key                     = $this->key_of( $source, 'Water the roots' );
		$html                    = $this->render( Screens::COMPARE, $this->query( $source ) );
		$fields                  = $this->editor_fields( $html, $key );

		$this->assertSame( 'save', $fields['sitechorus_action'] );

		$redirect = $this->submit( Screens::COMPARE, $this->query( $source ), $fields + array( 'text' => 'Gieße die Wurzeln, nie die Blätter.' ) );

		$this->assertIsString( $redirect );
		$this->assertStringContainsString( 'notice=saved', $redirect );
		$this->assertStringEndsWith( '#' . PartForms::anchor( $key ), $redirect );
		$this->assertStringContainsString( 'Gieße die Wurzeln, nie die Blätter.', get_post_field( 'post_content', $target ) );

		$state = $this->state_of( $target );
		$this->assertSame( PartState::LOCK_EDITED, $state->part( $key )?->lock, 'Saved by hand locks the part.' );

		$entry = ( new ActivityLog() )->recent( Actor::system(), 1 )[0];
		$this->assertSame( 'parts_saved', $entry['action'] );
		$this->assertSame( 'Edited 1 part of the post "DE Watering tomatoes" by hand.', $entry['message'] );
		$this->assertSame(
			array(
				'kind' => 'post',
				'id'   => $target,
			),
			$entry['object']
		);
		$this->assertSame( 'de', $entry['edition'] );
		$this->assertStringNotContainsString( 'Gieße', (string) wp_json_encode( $entry ), 'Texts are never recorded.' );

		$after = $this->text( $this->render( Screens::COMPARE, $this->query( $source, array( 'notice' => 'saved' ) ) ) );
		$this->assertStringContainsString( 'Saved. This part is now yours; automatic updates will not overwrite it.', $after );
		$this->assertStringContainsString( 'Edited by hand 1', $after );
		$this->assertStringContainsString( 'Paragraph · edited by hand', $after );
	}

	public function test_a_text_without_its_markers_is_refused_under_the_part(): void {
		list( $source, $target ) = $this->translated_post();
		$key                     = $this->key_of( $source, 'mulch guide' );
		$before                  = get_post_field( 'post_content', $target );
		$fields                  = $this->editor_fields( $this->render( Screens::COMPARE, $this->query( $source ) ), $key );

		$this->assertNull( $this->submit( Screens::COMPARE, $this->query( $source ), $fields + array( 'text' => 'Lies den Mulch-Ratgeber.' ) ) );
		$this->assertSame( $before, get_post_field( 'post_content', $target ), 'Nothing was saved.' );

		$html = $this->render( Screens::COMPARE, $this->query( $source ) );
		$this->assertMatchesRegularExpression( '/<details class="sc-edit" data-sitechorus-editor open lang="en-US" dir="ltr">/', $html, 'The editor stays open.' );
		$this->assertMatchesRegularExpression( '/<textarea[^>]*aria-invalid="true"[^>]*>Lies den Mulch-Ratgeber\.<\/textarea>/', $html, 'The text sent is kept.' );
		$this->assertMatchesRegularExpression( '/<p class="sc-error"[^>]*data-sitechorus-error>Keep the markers &lt;1&gt; and &lt;\/1&gt;; they stand for the link\.<\/p>/', $html );

		// The sentence shows once: the help under the editor that says the same is hidden.
		$this->assertStringContainsString( '<span data-sitechorus-markers-help hidden>Keep the markers &lt;1&gt; and &lt;/1&gt;; they stand for the link.</span>', $html );
		$this->assertSame( 1, preg_match_all( '/<(p|span)(?![^>]*\bhidden\b)[^>]*>Keep the markers &lt;1&gt;/', $html ) );
	}

	public function test_a_part_changed_meanwhile_is_refused(): void {
		list( $source, $target ) = $this->translated_post();
		$key                     = $this->key_of( $source, 'Water the roots' );
		$fields                  = $this->editor_fields( $this->render( Screens::COMPARE, $this->query( $source ) ), $key );

		// Someone else changes the German part after the page was opened.
		$this->edit_parts( $target, array( $this->target_key( $target, 'Water the roots' ) => 'Von jemand anderem.' ) );

		$this->assertNull( $this->submit( Screens::COMPARE, $this->query( $source ), $fields + array( 'text' => 'Mein Text.' ) ) );
		$this->assertStringContainsString( 'Von jemand anderem.', get_post_field( 'post_content', $target ) );
		$this->assertStringNotContainsString( 'Mein Text.', get_post_field( 'post_content', $target ) );
		$this->assertStringContainsString( 'This part changed since you opened the page. Reload to see the current text.', $this->render( Screens::COMPARE, $this->query( $source ) ) );
	}

	public function test_a_refused_part_whose_row_is_gone_is_a_notice_with_the_text_sent(): void {
		list( $source, $target ) = $this->translated_post();
		$key                     = $this->key_of( $source, 'Check pots' );
		$fields                  = $this->editor_fields( $this->render( Screens::COMPARE, $this->query( $source ) ), $key );

		// The original loses its list after the page was opened.
		$this->change_original( $source, "\n\n<!-- wp:list -->\n<ul class=\"wp-block-list\"><!-- wp:list-item -->\n<li>Check pots every day.</li>\n<!-- /wp:list-item --></ul>\n<!-- /wp:list -->", '' );

		$this->assertNull( $this->submit( Screens::COMPARE, $this->query( $source ), $fields + array( 'text' => 'Kübel täglich prüfen.' ) ) );
		$this->assertStringNotContainsString( 'Kübel täglich prüfen.', get_post_field( 'post_content', $target ) );

		$text = $this->text( $this->render( Screens::COMPARE, $this->query( $source ) ) );
		$this->assertStringContainsString( 'The original of this part changed since you opened the page. Reload to see the current text. Your text was not saved: "Kübel täglich prüfen."', $text );
	}

	public function test_saving_is_refused_without_permission_to_edit_the_translation(): void {
		list( $source, $target ) = $this->translated_post();
		$key                     = $this->key_of( $source, 'Water the roots' );
		$fields                  = $this->editor_fields( $this->render( Screens::COMPARE, $this->query( $source ) ), $key );
		$author                  = self::factory()->user->create( array( 'role' => 'author' ) );
		get_role( 'author' )?->add_cap( Capabilities::TRANSLATE );

		try {
			wp_set_current_user( $author );
			$this->assertNull( $this->submit( Screens::COMPARE, $this->query( $source ), $fields + array( 'text' => 'Nicht erlaubt.' ) ) );
			$this->assertSame( 'sitechorus_forbidden_objects', PartForms::error()?->error_code );
			$this->assertStringNotContainsString( 'Nicht erlaubt.', get_post_field( 'post_content', $target ) );
		} finally {
			get_role( 'author' )?->remove_cap( Capabilities::TRANSLATE );
		}
	}

	public function test_a_decision_is_settled_by_keeping_the_persons_text(): void {
		list( $source, $target ) = $this->decided();
		$key                     = $this->key_of( $source, 'never ever the leaves' );
		$html                    = $this->render( Screens::COMPARE, $this->query( $source ) );
		$text                    = $this->text( $html );

		$this->assertStringContainsString( 'sc-chip sc-chip--bad">Needs a decision', $html );
		$this->assertStringContainsString( '1 part needs your decision below.', $text );
		$this->assertStringNotContainsString( 'sc-head-action', $html, 'No primary action until every decision is settled.' );
		$this->assertMatchesRegularExpression( '/class="sc-part sc-part--decision" id="' . preg_quote( PartForms::anchor( $key ), '/' ) . '"/', $html );
		$this->assertStringContainsString( 'Needs a decision Paragraph You edited this part on', $text );
		$this->assertStringContainsString( 'so SiteChorus kept your text and did not update it.', $text );
		$this->assertStringContainsString( 'Original now', $text );
		$this->assertStringContainsString( 'Your text Meine eigenen Worte.', $text );
		$this->assertStringContainsString( 'Keep mine', $text );
		$this->assertStringContainsString( 'Translate this part', $text );
		$this->assertMatchesRegularExpression( '/data-sitechorus-translate="[^"]*&quot;take&quot;[^"]*"[^>]*>Translate this part/', $html );
		$this->assertStringContainsString( 'name="sitechorus_action" value="text"', $html, 'Edit writes the person\'s own text.' );

		$redirect = $this->submit(
			Screens::COMPARE,
			$this->query( $source ),
			array(
				'sitechorus_action' => PartForms::KEEP,
				'key'               => $key,
			)
		);

		$this->assertStringContainsString( 'notice=kept', (string) $redirect );
		$state = $this->state_of( $target );
		$this->assertSame( array(), $state->conflicts() );
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $state->status );
		$this->assertStringContainsString( 'Meine eigenen Worte.', get_post_field( 'post_content', $target ) );

		$after = $this->render( Screens::COMPARE, $this->query( $source, array( 'notice' => 'kept' ) ) );
		$this->assertStringContainsString( 'Kept your text.', $after );
		$this->assertStringContainsString( 'Needs a decision 0', $this->text( $after ), 'The counter drops.' );
		$this->assertStringNotContainsString( 'sc-part--decision', $after, 'The row turned calm.' );
	}

	public function test_a_decision_is_settled_with_a_new_text_of_ones_own(): void {
		list( $source, $target ) = $this->decided();
		$key                     = $this->key_of( $source, 'never ever the leaves' );

		$redirect = $this->submit(
			Screens::COMPARE,
			$this->query( $source ),
			array(
				'sitechorus_action' => PartForms::TEXT,
				'key'               => $key,
				'text'              => 'Gieße die Wurzeln, niemals die Blätter.',
			)
		);

		$this->assertStringContainsString( 'notice=saved', (string) $redirect );
		$this->assertStringContainsString( 'Gieße die Wurzeln, niemals die Blätter.', get_post_field( 'post_content', $target ) );
		$this->assertSame( array(), $this->state_of( $target )->conflicts() );
		$this->assertSame( PartState::LOCK_EDITED, $this->state_of( $target )->part( $key )?->lock, 'The text stays the person\'s.' );
	}

	public function test_translate_this_part_takes_a_new_translation_with_a_one_part_run(): void {
		list( $source, $target ) = $this->decided();
		$key                     = $this->key_of( $source, 'never ever the leaves' );

		$request = TranslateRequest::from_args(
			array(
				'objects'  => 'post:' . $source,
				'editions' => 'de',
				'take'     => $key,
				'from'     => 'compare',
			),
			new EditionRegistry()
		);
		$this->assertSame( TranslateRequest::TAKE, $request->kind() );
		$this->assertSame(
			array(
				'id'      => $source,
				'edition' => 'de',
				'key'     => $key,
			),
			$request->part()
		);

		$page = $this->translate_page( $request );
		$text = $this->text( $page );
		$this->assertStringContainsString( 'One part of "Watering tomatoes" into German.', $text );
		$this->assertStringContainsString( 'The new translation replaces your text in this part.', $text );
		$this->assertStringNotContainsString( 'sitechorus-source-manual', $page, 'By hand cannot write a new translation.' );
		$this->assertMatchesRegularExpression( '/<button type="submit" name="start" value="1" class="button button-primary">Translate this part</', $page );
		$this->assertStringContainsString( 'wp sitechorus conflicts resolve ' . $source . ' --edition=de --part=' . $key . ' --take --source=wordpress-ai --dry-run', $page );

		$redirect = $this->submit_translate_page( $page );
		$this->assertMatchesRegularExpression( '/page=sitechorus-jobs&job=([0-9A-Z]+)&notice=started/', (string) $redirect );
		preg_match( '/job=([0-9A-Z]+)/', (string) $redirect, $job );

		$run = $this->work( $job[1] );
		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run ) );
		$this->assertSame( array(), $this->state_of( $target )->conflicts(), 'The new translation settled the decision.' );
		$this->assertStringNotContainsString( 'Meine eigenen Worte.', get_post_field( 'post_content', $target ) );
	}

	public function test_a_part_removed_from_the_original_is_kept_or_removed(): void {
		list( $source, $target ) = $this->translated_post();
		$roots                   = $this->target_key( $target, 'Water the roots' );
		$this->edit_parts( $target, array( $roots => 'Meine Wurzeln.' ) );
		$this->change_original( $source, "<!-- wp:paragraph -->\n<p>Water the roots, never the leaves.</p>\n<!-- /wp:paragraph -->\n\n", '' );

		$state    = $this->state_of( $target );
		$decision = $state->conflicts()[0] ?? null;
		$this->assertSame( PartState::DECISION_REMOVED_IN_ORIGINAL, $decision?->decision );
		$key = (string) $decision?->decision_key();

		$html = $this->render( Screens::COMPARE, $this->query( $source ) );
		$text = $this->text( $html );
		$this->assertStringContainsString( 'This part is no longer in the original. Keep it as your own text, or remove it.', $text );
		$this->assertStringContainsString( 'Remove it', $text );
		$this->assertStringNotContainsString( 'Translate this part', $text );
		$this->assertStringNotContainsString( 'value="text"', $html, 'No Edit for a part the original no longer has.' );

		$redirect = $this->submit(
			Screens::COMPARE,
			$this->query( $source ),
			array(
				'sitechorus_action' => PartForms::REMOVE,
				'key'               => $key,
			)
		);

		$this->assertStringContainsString( 'notice=removed', (string) $redirect );
		$this->assertStringNotContainsString( 'Meine Wurzeln.', get_post_field( 'post_content', $target ) );
		$this->assertSame( array(), $this->state_of( $target )->conflicts() );
	}

	public function test_a_part_removed_from_the_original_has_a_row_of_its_own(): void {
		list( $source ) = $this->translated_post();
		$removed        = $this->key_of( $source, 'need a lot of water' );
		$this->change_original( $source, "<!-- wp:paragraph -->\n<p>Tomatoes need a lot of water in summer.</p>\n<!-- /wp:paragraph -->\n\n", '' );
		$this->assertSame( $removed, $this->key_of( $source, 'mulch guide' ), 'The next paragraph now has the removed one\'s key.' );

		$html = $this->render( Screens::COMPARE, $this->query( $source ) );

		preg_match_all( '/data-sitechorus-part="([^"]+)"/', $html, $keys );
		preg_match_all( '/<div class="sc-part[^"]*" id="([^"]+)"/', $html, $ids );
		$this->assertSame( array_unique( $keys[1] ), $keys[1], 'Every row has its own key.' );
		$this->assertSame( array_unique( $ids[1] ), $ids[1], 'Every row has its own ID.' );
		$this->assertContains( 'removed/' . $removed, $keys[1] );

		$row = substr( $html, (int) strpos( $html, 'data-sitechorus-part="removed/' . $removed . '"' ) );
		$row = substr( $row, 0, (int) strpos( $row, 'data-sitechorus-part="' . $removed . '"' ) );
		$this->assertStringContainsString( 'Removed from the original.', $row );
		$this->assertStringContainsString( 'Removed on update.', $row );

		// Saving the paragraph that holds the key now lands on its own row.
		$fields   = $this->editor_fields( $html, $removed );
		$redirect = $this->submit( Screens::COMPARE, $this->query( $source ), $fields + array( 'text' => 'Lies den <1>Mulch-Ratgeber</1>.' ) );
		$this->assertStringEndsWith( '#' . PartForms::anchor( $removed ), (string) $redirect );
		$this->assertNotSame( PartForms::anchor( $removed ), PartForms::anchor( 'removed/' . $removed ) );
	}

	public function test_mark_as_up_to_date_asks_first_and_accepts_the_original(): void {
		list( $source, $target ) = $this->translated_post();
		$this->change_original( $source, 'need a lot of water in summer', 'need much more water in July' );

		$confirm = $this->text( $this->render( Screens::COMPARE, $this->query( $source, array( 'view' => 'mark' ) ) ) );
		$this->assertStringContainsString( 'Mark as up to date without changing the German text? SiteChorus records the original as it is now, so these changes no longer count as outdated.', $confirm );
		$this->assertSame( SyncState::STATUS_OUTDATED, $this->state_of( $target )->status, 'Opening the confirm changes nothing.' );

		$redirect = $this->submit( Screens::COMPARE, $this->query( $source ), array( 'sitechorus_action' => PartForms::MARK ) );

		$this->assertStringContainsString( 'notice=marked', (string) $redirect );
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $this->state_of( $target )->status );
	}

	public function test_a_translation_not_checked_yet_offers_mark_as_up_to_date_first(): void {
		list( $source, $target ) = $this->translated_post();
		( new Sync() )->tracking()->forget( $target );

		$html = $this->render( Screens::COMPARE, $this->query( $source ) );
		$text = $this->text( $html );

		$this->assertStringContainsString( 'sc-chip sc-chip--dashed">Not checked yet', $html );
		$this->assertMatchesRegularExpression( '/class="button button-primary sc-head-action" href="[^"]*view=mark" data-sitechorus-dialog aria-haspopup="dialog">Mark as up to date</', $html );

		// Nothing is counted as changed or needing a decision that SiteChorus cannot know.
		$this->assertStringContainsString( 'All parts 7 Edited by hand 0', $text );
		$this->assertStringNotContainsString( 'Changed 0', $text );
		$this->assertStringNotContainsString( 'Needs a decision 0', $text );
		$this->assertStringContainsString( 'SiteChorus starts tracking changes from now.', $text );
		$this->assertStringNotContainsString( 'data-sitechorus-translate', substr( $html, 0, (int) strpos( $html, 'wp-header-end' ) ), 'No update from a source.' );

		$confirm = $this->text( $this->render( Screens::COMPARE, $this->query( $source, array( 'view' => 'mark' ) ) ) );
		$this->assertStringContainsString( 'SiteChorus starts tracking changes from now.', $confirm );

		$this->submit( Screens::COMPARE, $this->query( $source ), array( 'sitechorus_action' => PartForms::MARK ) );
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $this->state_of( $target )->status );
	}

	public function test_a_draft_is_published_after_a_confirm_with_an_address_of_its_own(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$source = self::factory()->post->create(
			array(
				'post_title'   => 'Sowing beans',
				'post_name'    => 'sowing-beans',
				'post_status'  => 'publish',
				'post_excerpt' => '',
				'post_content' => "<!-- wp:paragraph -->\n<p>Sow beans after the last frost.</p>\n<!-- /wp:paragraph -->",
			)
		);
		// A copy saved as a draft has no address yet, as WordPress leaves drafts.
		$target = $this->copy( $source, 'de', 'draft' );
		$this->assertSame( '', get_post_field( 'post_name', $target ), 'The draft has no address yet.' );

		$html = $this->render( Screens::COMPARE, $this->query( $source ) );
		$this->assertMatchesRegularExpression( '/class="button button-primary sc-head-action" href="[^"]*view=publish" data-sitechorus-dialog aria-haspopup="dialog">Publish</', $html );

		$confirm = $this->render( Screens::COMPARE, $this->query( $source, array( 'view' => 'publish' ) ) );
		$this->assertStringContainsString( 'Publish the German version?', $confirm );
		$this->assertStringContainsString( 'POST /wp-json/wp/v2/posts/' . $target . ' {&quot;status&quot;:&quot;publish&quot;}', $confirm, 'The command line names WordPress\'s own route.' );

		$redirect = $this->submit( Screens::COMPARE, $this->query( $source ), array( 'sitechorus_action' => PartForms::PUBLISH ) );

		$this->assertStringContainsString( 'notice=published', (string) $redirect );
		clean_post_cache( $target );
		$this->assertSame( 'publish', get_post_status( $target ) );

		$slug = (string) get_post_field( 'post_name', $target );
		$this->assertNotSame( '', $slug, 'Publishing gives the draft its address.' );
		$this->assertStringEndsWith( '/' . $slug . '/', (string) get_permalink( $target ) );
		$this->set_permalink_structure( '' );
	}

	public function test_a_drafts_address_is_the_one_it_will_have_once_published(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$source = self::factory()->post->create(
			array(
				'post_title'   => 'Sowing beans',
				'post_name'    => 'sowing-beans',
				'post_status'  => 'publish',
				'post_excerpt' => '',
				'post_content' => "<!-- wp:paragraph -->\n<p>Sow beans after the last frost.</p>\n<!-- /wp:paragraph -->",
			)
		);
		$target = $this->copy( $source, 'de', 'draft' );
		$this->assertStringContainsString( '?p=' . $target, (string) get_permalink( $target ), 'WordPress gives a draft only its plain address.' );

		$html = $this->render( Screens::COMPARE, $this->query( $source ) );

		$this->assertMatchesRegularExpression( '#<p class="sc-help"><span dir="ltr">[^<?]+/sowing-beans(-\d+)?/</span></p>#', $html );
		$this->assertStringNotContainsString( '?p=' . $target . '<', $html );
		$this->assertStringNotContainsString( 'Not published yet', $html );

		// Without pretty addresses there is none to show yet.
		$this->set_permalink_structure( '' );
		$plain = $this->render( Screens::COMPARE, $this->query( $source ) );

		$this->assertMatchesRegularExpression( '/<p class="sc-help"[^>]*>Not published yet<\/p>/', $plain );
		$this->assertStringNotContainsString( '?p=' . $target . '<', $plain );
	}

	public function test_publishing_changes_nothing_but_the_status(): void {
		$text   = "<!-- wp:paragraph -->\n<p>Sow beans after the last frost.</p>\n<!-- /wp:paragraph -->";
		$source = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_title'   => 'Sowing beans',
				'post_status'  => 'publish',
				'post_excerpt' => '',
				'post_content' => $text,
			)
		);
		$target = $this->copy( $source, 'de', 'draft' );
		// A page builder's template, which the theme does not offer.
		update_post_meta( $target, '_wp_page_template', 'elementor_canvas' );

		$this->submit( Screens::COMPARE, $this->query( $source ), array( 'sitechorus_action' => PartForms::PUBLISH ) );

		$this->assertNull( PartForms::error() );
		$this->assertSame( 'publish', get_post_status( $target ) );
		$this->assertSame( 'elementor_canvas', get_post_meta( $target, '_wp_page_template', true ) );
		$this->assertSame( $text, get_post_field( 'post_content', $target ) );
	}

	public function test_publishing_is_refused_without_permission_to_publish(): void {
		list( $source, $target ) = $this->translated_post();
		wp_update_post(
			array(
				'ID'          => $target,
				'post_status' => 'draft',
				'post_author' => self::factory()->user->create( array( 'role' => 'contributor' ) ),
			)
		);
		$contributor = (int) get_post_field( 'post_author', $target );
		get_role( 'contributor' )?->add_cap( Capabilities::TRANSLATE );

		try {
			wp_set_current_user( $contributor );
			$this->assertNull( $this->submit( Screens::COMPARE, $this->query( $source ), array( 'sitechorus_action' => PartForms::PUBLISH ) ) );
			$this->assertSame( 'sitechorus_forbidden', PartForms::error()?->error_code );
			$this->assertSame( 'draft', get_post_status( $target ) );
		} finally {
			get_role( 'contributor' )?->remove_cap( Capabilities::TRANSLATE );
		}
	}

	/** How each kind of version gets back what WordPress took. */
	public static function ways_back(): array {
		return array(
			'translation'     => array( 'translation', 'An update by someone who may publish any HTML puts it back.' ),
			'adapted version' => array( 'adaptation', 'Someone who may publish any HTML can put it back in the editor.' ),
		);
	}

	/** @dataProvider ways_back */
	public function test_a_draft_that_lacks_html_wordpress_took_is_not_published( string $role, string $next ): void {
		$content = "<!-- wp:paragraph -->\n<p>Sow beans <input type=\"checkbox\"> after the last frost.</p>\n<!-- /wp:paragraph -->";
		$create  = static fn (): int => self::factory()->post->create(
			array(
				'post_title'   => 'Sowing beans',
				'post_status'  => 'publish',
				'post_excerpt' => '',
				'post_content' => $content,
			)
		);
		$source  = HtmlFiltering::write( Actor::system(), $create );
		$target  = (int) ( new PostCopier() )->copy( Actor::user( $this->restricted_admin() ), $source, 'de', 'draft', role: $role )['post_id'];
		$publish = array( 'sitechorus_action' => PartForms::PUBLISH );

		wp_set_current_user( $this->unrestricted_admin() );
		$this->assertNull( $this->submit( Screens::COMPARE, $this->query( $source ), $publish ) );
		$this->assertSame( 'sitechorus_html_removed', PartForms::error()?->error_code );
		$this->assertStringContainsString( 'WordPress removed <input> when it saved the German page, because the person it was saved for may not publish that HTML, so it stays a draft. ' . $next, $this->text( $this->render( Screens::COMPARE, $this->query( $source ) ) ) );
		$this->assertSame( 'draft', get_post_status( $target ) );

		// With the checkbox back, it is.
		HtmlFiltering::write( Actor::system(), fn () => $this->write( $target, $content ) );
		$this->assertStringContainsString( 'notice=published', (string) $this->submit( Screens::COMPARE, $this->query( $source ), $publish ) );
		$this->assertSame( 'publish', get_post_status( $target ) );
	}

	public function test_publishing_never_takes_html_that_someone_else_put_back(): void {
		$content = "<!-- wp:paragraph -->\n<p>Find your way.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:html -->\n<iframe src=\"https://maps.example/garden\"></iframe>\n<!-- /wp:html -->";
		$create  = static fn (): int => self::factory()->post->create(
			array(
				'post_title'   => 'Garden map',
				'post_status'  => 'publish',
				'post_excerpt' => '',
				'post_content' => $content,
			)
		);
		$publish = array( 'sitechorus_action' => PartForms::PUBLISH );
		$lena    = $this->restricted_admin();
		$boss    = $this->unrestricted_admin();
		$source  = HtmlFiltering::write( Actor::system(), $create );
		$target  = (int) ( new PostCopier() )->copy( Actor::user( $lena ), $source, 'de', 'draft' )['post_id'];
		HtmlFiltering::write( Actor::system(), fn () => $this->write( $target, $content ) );
		$this->assertSame( $content, get_post_field( 'post_content', $target ) );

		// A draft that never lacked anything is as safe.
		$other = HtmlFiltering::write( Actor::system(), $create );
		$whole = (int) ( new PostCopier() )->copy( Actor::user( $boss ), $other, 'de', 'draft' )['post_id'];

		$drafts = array(
			$source => $target,
			$other  => $whole,
		);

		foreach ( $drafts as $original => $draft ) {
			wp_set_current_user( $lena );
			$this->assertNull( $this->submit( Screens::COMPARE, $this->query( $original ), $publish ) );
			$this->assertSame( 'sitechorus_html_removed', PartForms::error()?->error_code );
			$this->assertStringContainsString( 'WordPress would remove <iframe> from the German page, because you may not publish that HTML, so nothing was changed.', $this->text( $this->render( Screens::COMPARE, $this->query( $original ) ) ) );
			$this->assertSame( array( 'draft', $content ), array( get_post_status( $draft ), get_post_field( 'post_content', $draft ) ) );

			wp_set_current_user( $boss );
			$this->assertStringContainsString( 'notice=published', (string) $this->submit( Screens::COMPARE, $this->query( $original ), $publish ) );
			$this->assertSame( array( 'publish', $content ), array( get_post_status( $draft ), get_post_field( 'post_content', $draft ) ) );
		}
	}

	public function test_a_missing_translation_leads_to_the_translate_dialog(): void {
		$source = self::factory()->post->create(
			array(
				'post_title'  => 'Only in English',
				'post_status' => 'publish',
			)
		);
		$_GET   = array( 'page' => Screens::COMPARE ) + $this->query( $source );

		$this->assertStringContainsString( 'page=sitechorus-translations&view=translate&objects=post%3A' . $source . '&editions=de', (string) CompareScreen::missing_redirect() );
	}

	public function test_long_posts_come_in_pages_of_200_parts(): void {
		$source = $this->long_post( 450 );
		wp_update_post(
			array(
				'ID'           => $source,
				'post_excerpt' => '',
			)
		);
		$this->copy( $source );

		$first = $this->render( Screens::COMPARE, $this->query( $source ) );
		$this->assertSame( 200, substr_count( $first, 'data-sitechorus-part=' ) );
		$this->assertStringContainsString( 'Parts 1 to 200 of 452.', $this->text( $first ) );
		$this->assertMatchesRegularExpression( '/href="[^"]*start=200"[^>]*>Next 200 parts</', $first );

		$last = $this->render( Screens::COMPARE, $this->query( $source, array( 'start' => '400' ) ) );
		$this->assertSame( 52, substr_count( $last, 'data-sitechorus-part=' ) );
		$this->assertStringContainsString( 'Previous 200 parts', $this->text( $last ) );
		$this->assertStringNotContainsString( 'Next ', $this->text( $last ) );
	}

	/**
	 * A translation with a decision: a person edited the German text of the
	 * third paragraph, then the original changed it.
	 *
	 * @return array{0:int,1:int}
	 */
	private function decided(): array {
		list( $source, $target ) = $this->translated_post();
		$this->edit_parts( $target, array( $this->target_key( $target, 'Water the roots' ) => 'Meine eigenen Worte.' ) );
		$this->change_original( $source, 'never the leaves', 'never ever the leaves' );

		return array( $source, $target );
	}

	/**
	 * The key of a translation's part whose text contains a phrase.
	 *
	 * @param int    $target Translation.
	 * @param string $phrase Phrase.
	 * @return string
	 */
	private function target_key( int $target, string $phrase ): string {
		return $this->key_of( $target, $phrase );
	}

	/**
	 * The Translate dialog's page for a request.
	 *
	 * @param TranslateRequest $request Request.
	 * @return string HTML.
	 */
	private function translate_page( TranslateRequest $request ): string {
		$_GET = array( 'page' => Screens::TRANSLATIONS ) + $request->args + array( 'view' => 'translate' );
		ob_start();

		try {
			\SiteChorus\Admin\TranslationsScreen::render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	/**
	 * Start what the Translate dialog's page shows.
	 *
	 * @param string $html The page.
	 * @return string|null Redirect.
	 */
	private function submit_translate_page( string $html ): ?string {
		preg_match_all( '/<input type="hidden"[^>]* name="([^"]+)" value="([^"]*)"/', $html, $hidden, PREG_SET_ORDER );
		$fields = array();

		foreach ( $hidden as $field ) {
			$fields[ $field[1] ] = html_entity_decode( $field[2], ENT_QUOTES );
		}

		$_POST    = array(
			'source' => 'wordpress-ai',
			'start'  => '1',
		) + $fields + array( \SiteChorus\Admin\TranslatePage::NONCE_FIELD => wp_create_nonce( \SiteChorus\Admin\TranslatePage::NONCE_ACTION ) );
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test builds the request.

		return \SiteChorus\Admin\TranslatePage::handle();
	}

	public function test_a_language_tab_left_untranslated_names_it_and_opens_the_translate_dialog(): void {
		$this->add_edition( 'fr', 'French' );
		[ $source ] = $this->translated_post();
		( new LeftUntranslated() )->set( Actor::command_line(), ObjectRef::post( $source ), 'fr', true );

		$html = $this->render( Screens::COMPARE, $this->query( $source ) );

		$this->assertMatchesRegularExpression( '/<nav class="sc-lang-tabs"[^>]*>.*?<a href="[^"]*view=translate[^"]*editions=fr[^"]*" data-sitechorus-translate="[^"]*" aria-haspopup="dialog">French <span class="sc-chip sc-chip--dashed">Left in English on purpose<\/span><\/a>/s', $html );
	}

	public function test_the_tab_of_a_market_that_does_not_show_the_page_says_so(): void {
		$this->add_edition(
			'de-at',
			'German (Austria)',
			true,
			array(
				'language'         => 'de-AT',
				'locale'           => 'de_AT',
				'address'          => array(
					'mode'   => 'prefix',
					'prefix' => 'at',
				),
				'fallback_edition' => 'de',
				'market'           => array( 'country' => 'AT' ),
				'content_policy'   => 'market_pages',
			)
		);
		[ $source ] = $this->translated_post();

		// No kind of content is shown as market pages yet.
		$html = $this->render( Screens::COMPARE, $this->query( $source ) );

		$this->assertMatchesRegularExpression( '/<a href="[^"]*view=translate[^"]*editions=de-at[^"]*" data-sitechorus-translate="[^"]*" aria-haspopup="dialog">German \(Austria\) <span class="sc-chip sc-chip--dashed">Not in this market<\/span><\/a>/s', $html );
	}
}
