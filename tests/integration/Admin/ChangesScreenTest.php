<?php
/**
 * What changed: the cards with Before, Now and the translation now, the
 * moved parts and the summary, the hand-edit warning, nothing changed,
 * Not checked yet, and an update waiting under "Save updates as drafts"
 * applied, discarded, or dropped because the original changed again.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Admin;

use SiteChorus\Admin\PartForms;
use SiteChorus\Admin\Screens;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionService;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Sync\Sync;
use SiteChorus\Sync\SyncState;
use SiteChorus\Tests\Support\PartScreensTestCase;

final class ChangesScreenTest extends PartScreensTestCase {

	public function test_each_changed_part_shows_before_now_and_the_translation_now(): void {
		list( $source, $target ) = $this->translated_post();
		$this->edit_parts( $target, array( $this->key_of( $target, 'Water the roots' ) => 'Meine Worte.' ) );
		$this->edit(
			$source,
			array(
				'need a lot of water in summer' => 'need much more water in July',
				'never the leaves'              => 'never ever the leaves',
				"<li>Check pots every day.</li>\n<!-- /wp:list-item -->" => "<li>Check pots every day.</li>\n<!-- /wp:list-item -->\n\n<!-- wp:list-item -->\n<li>Feed them in June.</li>\n<!-- /wp:list-item -->",
			)
		);

		$html = $this->render( Screens::CHANGES, $this->query( $source ) );
		$text = $this->text( $html );

		$this->assertStringContainsString( 'What changed in "Watering tomatoes"', $text );
		$this->assertStringContainsString( 'sc-chip sc-chip--bad">Needs a decision', $html, 'A part edited by hand needs a decision.' );
		// The intro counts what the button counts; the part edited by hand is a decision of its own.
		// "Places" in the intro, so "changed" means only the changed parts of the summary.
		$this->assertMatchesRegularExpression( '/Since the German version was made on .*, Lena Hartmann changed the original in 2 places\. 1 part you edited by hand needs your decision\. German still shows the old text\./', $text );
		$this->assertMatchesRegularExpression( '/class="button button-primary sc-head-action" href="[^"]*view=translate[^"]*" data-sitechorus-translate="[^"]+" aria-haspopup="dialog">Update 2 parts</', $html );
		$this->assertMatchesRegularExpression( '/class="button" href="[^"]*page=sitechorus-compare[^"]*filter=changed">Edit by hand</', $html );
		$this->assertMatchesRegularExpression( '/href="[^"]*view=mark" data-sitechorus-dialog aria-haspopup="dialog">Mark as up to date<\/a> if the German text is fine as it is\./', $html );

		// A changed part: the old text with its removed words, the new one with its added words.
		$this->assertStringContainsString( 'Paragraph · changed Before Tomatoes need a lot of water in summer. Now Tomatoes need much more water in July. In German now DE Tomatoes need a lot of water in summer.', str_replace( array( 'removed: ', 'added: ' ), '', $text ) );
		$this->assertStringContainsString( 'Tomatoes need <del><span class="screen-reader-text">removed: </span>a lot of</del> water in <del>', $html );
		$this->assertStringContainsString( 'Tomatoes need <ins><span class="screen-reader-text">added: </span>much more</ins> water in <ins>', $html );
		$this->assertMatchesRegularExpression( '/<div lang="de" dir="ltr"><span class="sc-kind"[^>]*>In German now<\/span>/', $html );

		// A new part.
		$this->assertStringContainsString( 'List item · new Now added: Feed them in June. In German now Not there yet.', $text );

		// A part edited by hand.
		$this->assertStringContainsString( 'Meine Worte. You edited the German text of this part. An update asks you before changing it.', $text );
		$this->assertStringContainsString( 'Decide side by side', $text );

		$this->assertStringContainsString( '2 parts changed, 1 added, 0 removed, 0 moved. About', $text );
		$this->assertStringContainsString( 'words to translate.', $text );
		$this->assertStringContainsString( 'wp sitechorus sync ' . $source . ' --edition=de', $html );
		$this->assertStringContainsString( '<p class="sc-intro" data-sitechorus-changes>', $html, 'The script reloads the screen after a run.' );
	}

	public function test_both_screens_name_the_person_after_a_block_editor_save(): void {
		list( $source ) = $this->translated_post();
		delete_post_meta( $source, '_edit_last' );

		// The block editor saves over the REST API, which leaves `_edit_last` empty.
		$request = new \WP_REST_Request( 'PUT', '/wp/v2/posts/' . $source );
		$request->set_body_params( array( 'content' => str_replace( 'a lot of water in summer', 'much more water in July', (string) get_post_field( 'post_content', $source ) ) ) );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		$this->assertSame( '', get_post_meta( $source, '_edit_last', true ) );

		$this->assertMatchesRegularExpression( '/Since the German version was made on .*, Lena Hartmann changed the original in 1 place\./', $this->text( $this->render( Screens::CHANGES, $this->query( $source ) ) ) );
		$this->assertMatchesRegularExpression( '/Lena Hartmann changed the original on [^.]+\./', $this->text( $this->render( Screens::COMPARE, $this->query( $source ) ) ) );
	}

	public function test_without_a_person_on_record_the_screens_say_when_the_original_changed(): void {
		list( $source ) = $this->translated_post();
		add_filter( 'wp_revisions_to_keep', '__return_zero' );
		$this->change_original( $source, 'a lot of water in summer', 'much more water in July' );
		remove_filter( 'wp_revisions_to_keep', '__return_zero' );
		delete_post_meta( $source, '_edit_last' );
		foreach ( wp_get_post_revisions( $source ) as $revision ) {
			wp_delete_post_revision( $revision );
		}

		$this->assertMatchesRegularExpression( '/Since the German version was made on .*, the original changed in 1 place\./', $this->text( $this->render( Screens::CHANGES, $this->query( $source ) ) ) );
		$compare = $this->text( $this->render( Screens::COMPARE, $this->query( $source ) ) );
		$this->assertMatchesRegularExpression( '/The original changed on [^.]+\./', $compare );
		$this->assertStringNotContainsString( 'Lena Hartmann changed', $compare );
	}

	public function test_moved_and_removed_parts(): void {
		list( $source ) = $this->translated_post();
		$heading        = "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">How much water</h2>\n<!-- /wp:heading -->\n\n";
		$roots          = "<!-- wp:paragraph -->\n<p>Water the roots, never the leaves.</p>\n<!-- /wp:paragraph -->\n\n";
		$content        = (string) get_post_field( 'post_content', $source );
		$this->write( $source, str_replace( '<!-- wp:list -->', $heading . '<!-- wp:list -->', str_replace( array( $heading, $roots ), '', $content ) ) );

		$html = $this->render( Screens::CHANGES, $this->query( $source ) );
		$text = $this->text( $html );

		$this->assertStringContainsString( 'Paragraph · removed Before removed: Water the roots, never the leaves. In German now DE Water the roots, never the leaves. This part is removed from German on update.', $text );
		$this->assertStringContainsString( '1 part moved. Its translation is kept.', $text );
		$this->assertStringContainsString( 'Moving a part never changes its translation.', $text );
		$this->assertStringContainsString( '0 parts changed, 0 added, 1 removed, 1 moved.', $text );

		// Chip, intro and button count the same part; the move is listed, never counted.
		$this->assertStringContainsString( 'sc-chip sc-chip--warn">Outdated · 1 part<', $html );
		$this->assertMatchesRegularExpression( '/Since the German version was made on .*, Lena Hartmann changed the original in 1 place\. German still shows the old text\./', $text );
		$this->assertMatchesRegularExpression( '/class="button button-primary sc-head-action" href="[^"]*view=carry" data-sitechorus-dialog aria-haspopup="dialog">Update 1 part</', $html );
		$this->assertStringNotContainsString( 'Update 2 parts', $text );

		// Side by side counts the same.
		$compare = $this->render( Screens::COMPARE, $this->query( $source ) );
		$this->assertStringContainsString( 'sc-chip sc-chip--warn">Outdated · 1 part<', $compare );
		$this->assertMatchesRegularExpression( '/view=carry" data-sitechorus-dialog aria-haspopup="dialog">Update 1 part</', $compare );
	}

	public function test_a_text_written_anew_is_one_changed_part(): void {
		list( $source ) = $this->translated_post();
		$this->edit(
			$source,
			array(
				'Tomatoes need a lot of water in summer.' => 'Our shop opens on Sundays.',
				'Water the roots, never the leaves.'      => 'Visit the greenhouse!',
			)
		);

		$html = $this->render( Screens::CHANGES, $this->query( $source ) );
		$text = str_replace( array( 'removed: ', 'added: ' ), '', $this->text( $html ) );
		$this->assertStringContainsString( 'sc-chip sc-chip--warn">Outdated · 2 parts<', $html );
		$this->assertStringContainsString( 'changed the original in 2 places.', $text );
		$this->assertStringContainsString( 'Paragraph · changed Before Water the roots, never the leaves. Now Visit the greenhouse! In German now DE Water the roots, never the leaves.', $text );
		$this->assertStringContainsString( '2 parts changed, 0 added, 0 removed, 0 moved. About', $text );
		$this->assertMatchesRegularExpression( '/aria-haspopup="dialog">Update 2 parts</', $html );
		$this->assertSame( 2, substr_count( $html, 'class="sc-change"' ) );

		// Side by side keeps a row for each, since the translation still has the old text.
		$compare = $this->render( Screens::COMPARE, $this->query( $source ) );
		$this->assertStringContainsString( 'sc-chip sc-chip--warn">Outdated · 2 parts<', $compare );
		$this->assertStringContainsString( 'Changed 2', $this->text( $compare ) );
		$this->assertStringContainsString( 'Removed on update.', $this->text( $compare ) );

		$run = $this->work( $this->start_ai( array( $source ) ) );
		$this->assertSame( '2 parts updated.', $run['items'][0]['note'], 'The run counts them the same way.' );
	}

	public function test_a_decision_about_a_link_shows_both_addresses(): void {
		list( $source, $target ) = $this->translated_post();
		$this->edit( $target, array( 'https://garden.example/mulch' => 'https://garden.example/de/mulchen' ) );
		$this->edit( $source, array( 'https://garden.example/mulch' => 'https://garden.example/guides?for=mulch&page=2' ) );

		$text = $this->text( $this->render( Screens::CHANGES, $this->query( $source ) ) );
		$this->assertStringContainsString( 'Link: garden.example/guides?for=mulch&page=2 In German now', $text );
		$this->assertStringContainsString( 'Link: garden.example/de/mulchen You edited the German text of this part.', $text );

		$text = $this->text( $this->render( Screens::COMPARE, $this->query( $source ) ) );
		$this->assertStringContainsString( 'Its words are the same, but a link leads to another address.', $text );
		$this->assertStringContainsString( 'Link: garden.example/guides?for=mulch&page=2 Your text', $text );
		$this->assertStringContainsString( 'Link: garden.example/de/mulchen Keep mine', $text );

		// With new words the texts themselves differ.
		$this->edit( $source, array( 'before you start' => 'before you begin' ) );
		$this->assertStringNotContainsString( 'data-sitechorus-link', $this->render( Screens::CHANGES, $this->query( $source ) ) );
	}

	public function test_a_refused_update_without_a_new_text_says_so_in_its_dialog(): void {
		list( $source, $target ) = $this->translated_post();
		$this->write( $source, str_replace( '<!-- wp:list -->', "<!-- wp:html -->\n<iframe src=\"https://garden.example/map\"></iframe>\n<!-- /wp:html -->\n\n<!-- wp:list -->", (string) get_post_field( 'post_content', $source ) ) );
		wp_set_current_user( $this->restricted_admin() );

		$html = $this->render( Screens::CHANGES, $this->query( $source, array( 'view' => 'carry' ) ) );
		$this->assertSame( 1, preg_match( '~<div class="sc-dialog-body">(.*?)sc-dialog-foot~s', $html, $body ), $html );
		$this->assertStringContainsString( 'WordPress would remove <iframe> from the German page, because you may not publish that HTML', $this->text( $body[1] ) );
		$this->assertStringNotContainsString( 'Nothing has to be translated', $html );
		$this->assertStringNotContainsString( '<ul', $body[1], 'No empty list.' );
		$this->assertStringNotContainsString( 'iframe', (string) get_post_field( 'post_content', $target ) );
	}

	public function test_what_has_no_text_is_listed_by_its_name_and_an_image_by_its_file(): void {
		list( $source ) = $this->translated_post();
		$this->write(
			$source,
			str_replace(
				'<!-- wp:list -->',
				"<!-- wp:separator -->\n<hr class=\"wp-block-separator has-alpha-channel-opacity\"/>\n<!-- /wp:separator -->\n\n"
				. "<!-- wp:image -->\n<figure class=\"wp-block-image\"><img src=\"https://garden.example/uploads/2026/12/can.jpg\" alt=\"\"/></figure>\n<!-- /wp:image -->\n\n<!-- wp:list -->",
				(string) get_post_field( 'post_content', $source )
			)
		);

		$text = $this->text( $this->render( Screens::CHANGES, $this->query( $source ) ) );
		$this->assertStringContainsString( '2 changes outside the texts', $text );
		$this->assertStringContainsString( 'Separator · new', $text );
		$this->assertStringContainsString( 'Image · new can.jpg', $text );
	}

	public function test_an_original_whose_parts_only_moved_offers_to_update_the_order(): void {
		list( $source ) = $this->translated_post();
		$heading        = "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">How much water</h2>\n<!-- /wp:heading -->\n\n";
		$content        = (string) get_post_field( 'post_content', $source );
		$this->write( $source, str_replace( '<!-- wp:list -->', $heading . '<!-- wp:list -->', str_replace( $heading, '', $content ) ) );

		$html = $this->render( Screens::CHANGES, $this->query( $source ) );
		$text = $this->text( $html );

		$this->assertMatchesRegularExpression( '/Since the German version was made on .*, parts of the original moved\./', $text );
		$this->assertMatchesRegularExpression( '/href="[^"]*view=carry" data-sitechorus-dialog aria-haspopup="dialog">Update the order of parts</', $html, 'It needs no translation source.' );
		$this->assertStringNotContainsString( 'Update 1 part', $text, 'A move is never counted as a changed part.' );
	}

	public function test_what_changed_outside_the_texts_is_listed_and_counts_as_one_part(): void {
		list( $source, $target ) = $this->translated_post();
		$code                    = static fn ( string $code ): string => "<!-- wp:code -->\n<pre class=\"wp-block-code\"><code>{$code}</code></pre>\n<!-- /wp:code -->\n\n";
		$this->write( $source, str_replace( '<!-- wp:list -->', $code( "water --litres=2\nwater --stop" ) . '<!-- wp:list -->', (string) get_post_field( 'post_content', $source ) ) );

		$html = $this->render( Screens::CHANGES, $this->query( $source ) );
		$text = $this->text( $html );

		$this->assertStringContainsString( 'sc-chip sc-chip--warn">Outdated · 1 part<', $html );
		$this->assertMatchesRegularExpression( '/Lena Hartmann changed the original, but none of its texts\. German does not have this yet\./', $text );
		$this->assertStringContainsString( '1 change outside the texts Code · new water --litres=2 An update carries this over without translating anything.', $text );
		$this->assertStringContainsString( 'if German is fine as it is.', $text );
		$this->assertStringNotContainsString( 'About', $text, 'It costs no words.' );
		$this->assertMatchesRegularExpression( '/aria-haspopup="dialog">Update 1 part</', $html );
		$this->assertMatchesRegularExpression( '/class="button" href="[^"]*post=' . $target . '[^"]*">Open in editor</', $html );
		$this->assertStringNotContainsString( 'Edit by hand', $text, 'Side by side has no part to edit.' );

		$compare = $this->render( Screens::COMPARE, $this->query( $source ) );
		$this->assertStringContainsString( 'sc-chip sc-chip--warn">Outdated · 1 part<', $compare );
		$this->assertStringNotContainsString( 'Edit by hand', $this->text( $compare ) );
		$this->assertStringContainsString( 'No text changed. "What changed" lists what did, such as code, an image or the layout.', $this->text( $compare ) );

		// With a changed text beside it, the text's card comes first and both count.
		$this->edit(
			$source,
			array(
				'never the leaves'                      => 'never ever the leaves',
				'<h2 class="wp-block-heading">How much' => '<h2 class="wp-block-heading has-text-align-center">How much',
			)
		);
		$html = $this->render( Screens::CHANGES, $this->query( $source ) );
		$text = $this->text( $html );
		$this->assertStringContainsString( 'sc-chip sc-chip--warn">Outdated · 2 parts<', $html );
		$this->assertStringContainsString( 'German still shows the old text.', $text );
		$this->assertStringContainsString( '2 changes outside the texts', $text );
		$this->assertStringContainsString( 'Layout · changed How much water', $text );
		$this->assertStringContainsString( '1 part changed, 0 added, 0 removed, 0 moved. About', $text );
		$this->assertMatchesRegularExpression( '/filter=changed">Edit by hand</', $html );
	}

	public function test_an_update_without_a_new_text_runs_at_once_and_needs_no_source(): void {
		list( $source, $target ) = $this->translated_post();
		$code                    = static fn ( string $code ): string => "<!-- wp:code -->\n<pre class=\"wp-block-code\"><code>{$code}</code></pre>\n<!-- /wp:code -->\n\n";
		$before                  = ( new Sync() )->tracking()->record( $target )->updated_by ?? null;
		$this->write( $source, str_replace( '<!-- wp:list -->', $code( 'water --litres=2' ) . '<!-- wp:list -->', (string) get_post_field( 'post_content', $source ) ) );

		foreach ( array( Screens::CHANGES, Screens::COMPARE ) as $screen ) {
			$html = $this->render( $screen, $this->query( $source ) );
			$this->assertMatchesRegularExpression( '/class="button button-primary sc-head-action" href="[^"]*page=' . $screen . '[^"]*view=carry" data-sitechorus-dialog aria-haspopup="dialog">Update 1 part</', $html );
			$this->assertStringNotContainsString( 'data-sitechorus-translate', $html );

			$dialog = $this->render( $screen, $this->query( $source, array( 'view' => 'carry' ) ) );
			$text   = $this->text( $dialog );
			$this->assertStringContainsString( 'Update German?', $text );
			$this->assertStringContainsString( 'Nothing has to be translated for this update, so it costs nothing. Visitors see it at once. Carry over 1 change outside the texts, such as to code, an image or the layout.', $text );
			$this->assertSame( 1, preg_match( '/name="fingerprint" value="([^"]+)"/', $dialog, $print ) );
		}

		$this->assertStringNotContainsString( '--litres', (string) get_post_field( 'post_content', $target ), 'Opening the confirm changes nothing.' );
		$fields = array(
			'sitechorus_action' => PartForms::CARRY,
			'fingerprint'       => $print[1],
		);

		// The original changes while the confirm is open.
		$this->edit( $source, array( '--litres=2' => '--litres=3' ) );
		$this->assertNull( $this->submit( Screens::CHANGES, $this->query( $source ), $fields ) );
		$this->assertStringContainsString( 'The original changed again after you opened this page, so nothing was changed.', $this->text( $this->render( Screens::CHANGES, $this->query( $source ) ) ) );
		$this->assertStringNotContainsString( '--litres', (string) get_post_field( 'post_content', $target ) );

		$fields['fingerprint'] = ( new Sync() )->state( Actor::system(), $target )->source_fingerprint;
		$redirect              = $this->submit( Screens::CHANGES, $this->query( $source ), $fields );
		$this->assertStringContainsString( 'notice=carried', (string) $redirect );
		$this->assertStringContainsString( $code( 'water --litres=3' ), (string) get_post_field( 'post_content', $target ) );
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, ( new Sync() )->state( Actor::system(), $target )->status );
		$this->assertSame( $before, ( new Sync() )->tracking()->record( $target )->updated_by ?? null, 'Who translated it stays on record.' );
		$this->assertStringContainsString( 'Updated German. Nothing had to be translated.', $this->text( $this->render( Screens::CHANGES, $this->query( $source, array( 'notice' => 'carried' ) ) ) ) );
		$this->assertStringContainsString( 'without translating anything', (string) ( new ActivityLog() )->recent( Actor::system(), 1 )[0]['message'] );
	}

	public function test_a_waiting_update_without_a_new_text_speaks_of_no_text(): void {
		list( $source, $target ) = $this->translated_post();
		$this->write( $source, str_replace( '<!-- wp:list -->', "<!-- wp:code -->\n<pre class=\"wp-block-code\"><code>water --litres=2</code></pre>\n<!-- /wp:code -->\n\n<!-- wp:list -->", (string) get_post_field( 'post_content', $source ) ) );
		( new EditionService() )->update( Actor::system(), 'de', array( 'update_rule' => 'draft' ) );
		$sync   = new Sync();
		$result = $sync->apply( Actor::system(), $sync->plan_update( Actor::system(), $target ), array(), array( 'use_rule' => true ) );
		$this->assertTrue( $result['pending'] );

		$text = $this->text( $this->render( Screens::CHANGES, $this->query( $source ) ) );
		$this->assertStringContainsString( 'An update is waiting. German does not have it yet.', $text );
		$this->assertStringContainsString( 'Apply the waiting update to bring German up to date.', $text );
		$this->assertStringNotContainsString( 'old text', $text );
		$this->assertStringNotContainsString( 'new German text', $text );
	}

	public function test_nothing_changed_leads_back_to_the_translation(): void {
		list( $source ) = $this->translated_post();

		$html = $this->render( Screens::CHANGES, $this->query( $source ) );
		$text = $this->text( $html );

		$this->assertStringContainsString( 'Nothing changed since the translation was made. German is up to date.', $text );
		$this->assertMatchesRegularExpression( '/class="button button-primary sc-head-action" href="[^"]*page=sitechorus-compare[^"]*">Open side by side</', $html );
		$this->assertSame( 1, substr_count( $text, 'Open side by side' ) );
		$this->assertSame( 1, substr_count( $html, 'button-primary' ) );
		$this->assertStringNotContainsString( 'Update', $text );
	}

	public function test_not_checked_yet_leads_to_side_by_side_and_offers_mark_as_up_to_date(): void {
		list( $source, $target ) = $this->translated_post();
		( new Sync() )->tracking()->forget( $target );

		$html = $this->render( Screens::CHANGES, $this->query( $source ) );
		$text = $this->text( $html );

		$this->assertStringContainsString( 'SiteChorus does not know which version this translation was made from. Compare both versions side by side, then mark it as up to date.', $text );
		$this->assertMatchesRegularExpression( '/class="button button-primary sc-head-action" href="[^"]*page=sitechorus-compare[^"]*">Open side by side</', $html );
		$this->assertSame( 1, substr_count( $text, 'Open side by side' ), 'Side by side is offered once.' );
		$this->assertMatchesRegularExpression( '/<a class="button" href="[^"]*view=mark" data-sitechorus-dialog aria-haspopup="dialog">Mark as up to date</', $html );
		$this->assertSame( 1, substr_count( $html, 'button-primary' ) );
		$this->assertStringNotContainsString( 'data-sitechorus-translate', $html, 'No update: a source would overwrite text a person may have written.' );
		$this->assertStringNotContainsString( 'Update', $text );

		$redirect = $this->submit( Screens::CHANGES, $this->query( $source ), array( 'sitechorus_action' => PartForms::MARK ) );
		$this->assertStringContainsString( 'page=sitechorus-changes', (string) $redirect );
		$this->assertStringContainsString( 'notice=marked', (string) $redirect );
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, ( new Sync() )->state( Actor::system(), $target )->status );
	}

	public function test_a_waiting_update_is_applied(): void {
		list( $source, $target ) = $this->waiting();

		$html = $this->render( Screens::CHANGES, $this->query( $source ) );
		$text = $this->text( $html );

		$this->assertStringContainsString( 'An update of 1 part is waiting. German still shows the old text.', $text );
		// The intro offers the waiting update, not marking as up to date.
		$this->assertMatchesRegularExpression( '/<p class="sc-intro" data-sitechorus-changes>[^<]*German still shows the old text\. <a href="#sitechorus-pending">Apply the waiting update<\/a> to show the new German text\.<\/p>/', $html );
		$this->assertStringContainsString( 'id="sitechorus-pending"', $html );
		$this->assertStringNotContainsString( 'Mark as up to date', $text );
		$this->assertStringContainsString( 'name="sitechorus_action" value="apply_pending"', $html );
		$this->assertStringContainsString( 'name="sitechorus_action" value="discard_pending"', $html );
		$this->assertStringNotContainsString( 'sc-head-action', $html, 'The waiting update is the next step, not another run.' );

		// The prepared text can be read before it is applied: a fourth block with its changes marked.
		$this->assertStringContainsString( 'In German after the update', $text );
		$this->assertSame( 1, substr_count( $html, 'data-sitechorus-pending-text' ) );
		$this->assertStringContainsString( 'sc-change-grid sc-change-grid--pending', $html );
		$this->assertMatchesRegularExpression( '/data-sitechorus-pending-text[^>]*>.*?<ins>.*?Viel mehr Wasser.*?<\/ins>/s', $html );

		$compare = $this->render( Screens::COMPARE, $this->query( $source ) );
		$this->assertStringNotContainsString( 'data-sitechorus-translate', substr( $compare, 0, (int) strpos( $compare, 'wp-header-end' ) ), 'Side by side offers no second update either.' );
		$this->assertStringContainsString( 'Review it under What changed', $compare );

		$redirect = $this->submit( Screens::CHANGES, $this->query( $source ), array( 'sitechorus_action' => PartForms::APPLY_PENDING ) );

		$this->assertStringContainsString( 'notice=applied', (string) $redirect );
		$this->assertStringContainsString( 'Viel mehr Wasser', get_post_field( 'post_content', $target ) );
		$this->assertNull( ( new Sync() )->pending( Actor::system(), $target ) );
		$entry = ( new ActivityLog() )->recent( Actor::system(), 1 )[0];
		$this->assertSame( 'update_applied', $entry['action'] );
		$this->assertSame( 'Applied the update waiting for the post "' . get_post_field( 'post_title', $target ) . '".', $entry['message'] );
		$this->assertStringContainsString( 'Applied the update to German.', $this->text( $this->render( Screens::CHANGES, $this->query( $source, array( 'notice' => 'applied' ) ) ) ) );
	}

	public function test_a_waiting_update_is_discarded(): void {
		list( $source, $target ) = $this->waiting();

		$redirect = $this->submit( Screens::CHANGES, $this->query( $source ), array( 'sitechorus_action' => PartForms::DISCARD_PENDING ) );

		$this->assertStringContainsString( 'notice=discarded', (string) $redirect );
		$this->assertStringNotContainsString( 'Viel mehr Wasser', get_post_field( 'post_content', $target ) );
		$this->assertNull( ( new Sync() )->pending( Actor::system(), $target ) );
		$this->assertSame( 'update_discarded', ( new ActivityLog() )->recent( Actor::system(), 1 )[0]['action'] );
		$this->assertSame( SyncState::STATUS_OUTDATED, ( new Sync() )->state( Actor::system(), $target )->status );
	}

	public function test_a_waiting_update_is_dropped_when_the_original_changed_again(): void {
		list( $source, $target ) = $this->waiting();
		$this->edit( $source, array( 'Check pots every day.' => 'Check pots twice a day.' ) );

		$redirect = $this->submit( Screens::CHANGES, $this->query( $source ), array( 'sitechorus_action' => PartForms::APPLY_PENDING ) );

		$this->assertStringContainsString( 'notice=pending_dropped', (string) $redirect );
		$this->assertStringNotContainsString( 'Viel mehr Wasser', get_post_field( 'post_content', $target ) );
		$this->assertNull( ( new Sync() )->pending( Actor::system(), $target ) );
		$this->assertStringContainsString( 'The original changed since this update was prepared. It was discarded; update the translation again.', $this->text( $this->render( Screens::CHANGES, $this->query( $source, array( 'notice' => 'pending_dropped' ) ) ) ) );
	}

	public function test_a_waiting_update_is_refused_without_permission_to_edit(): void {
		list( $source, $target ) = $this->waiting();
		$author                  = self::factory()->user->create( array( 'role' => 'author' ) );
		get_role( 'author' )?->add_cap( 'sitechorus_translate' );

		try {
			wp_set_current_user( $author );
			$this->assertNull( $this->submit( Screens::CHANGES, $this->query( $source ), array( 'sitechorus_action' => PartForms::APPLY_PENDING ) ) );
			$this->assertSame( 'sitechorus_forbidden_objects', PartForms::error()?->error_code );
			$this->assertNotNull( ( new Sync() )->pending( Actor::system(), $target ) );
		} finally {
			get_role( 'author' )?->remove_cap( 'sitechorus_translate' );
		}
	}

	/**
	 * A published translation with an update waiting under "Save updates
	 * as drafts": the first paragraph changed, and a run prepared its new
	 * text.
	 *
	 * @return array{0:int,1:int}
	 */
	private function waiting(): array {
		list( $source, $target ) = $this->translated_post();
		( new EditionService() )->update( Actor::system(), 'de', array( 'update_rule' => Edition::UPDATE_DRAFT ) );
		$this->edit( $source, array( 'need a lot of water in summer' => 'need much more water in July' ) );

		$sync = new Sync();
		$plan = $sync->plan_update( Actor::system(), $target, true );
		$sync->apply( Actor::system(), $plan, array_fill_keys( $plan->translate, 'Viel mehr Wasser' ), array( 'use_rule' => true ) );
		$this->assertNotNull( $sync->pending( Actor::system(), $target ) );

		return array( $source, $target );
	}
}
