<?php
/**
 * The classic editor's "Translations" box and its forms.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Editor;

use SiteChorus\Admin\Labels;
use SiteChorus\Content\ContentCatalog;
use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\EditionTerms;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editor\ClassicBox;
use SiteChorus\Editor\EditorForms;
use SiteChorus\Editor\TranslationRows;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Sync\WordCounts;
use SiteChorus\Tests\Support\EditorScreensTestCase;
use WPDieException;

final class ClassicBoxTest extends EditorScreensTestCase {

	/**
	 * The box of a post, with the forms printed at the end of the page.
	 *
	 * @param int $post_id Post.
	 * @return string
	 */
	private function box( int $post_id ): string {
		return $this->capture(
			static function () use ( $post_id ): void {
				ClassicBox::render( get_post( $post_id ) );
				EditorForms::print_forms();
			}
		);
	}

	public function test_an_original_shows_a_row_per_language_with_its_action(): void {
		$original = $this->post( 'Watering tomatoes' );
		$this->copy( $original );
		wp_update_post(
			array(
				'ID'           => $original,
				'post_content' => '<!-- wp:paragraph --><p>Watering tomatoes in the greenhouse.</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>Water in the morning.</p><!-- /wp:paragraph -->',
			)
		);

		$html = $this->box( $original );
		$text = $this->text( $html );

		$this->assertStringContainsString( 'English · main language', $text );
		$this->assertStringContainsString( 'German Outdated · 1 part Update… in German What changed in German Side by side in German', $text );
		$this->assertStringContainsString( 'French Hidden Missing Translate… into French', $text );
		$this->assertStringContainsString( 'data-sitechorus-translate=', $html, 'Translate… opens the dialog in place with JavaScript.' );
		$this->assertStringContainsString( 'view=translate&amp;objects=post%3A' . $original . '&amp;editions=fr&amp;from=editor', self::ampersands( $html ), 'Without JavaScript it is the dialog\'s page.' );
		$this->assertStringContainsString( 'Unlink this page from its translations?', $text );
		$this->assertStringNotContainsString( 'Translate all missing', $text, 'One language is missing.' );
		$this->assertMatchesRegularExpression( '/page=sitechorus-changes[^"]*edition=de&#038;from=editor"/', $html, 'The way back from What changed reads "Back to the editor".' );
		$this->assertMatchesRegularExpression( '/page=sitechorus-compare[^"]*edition=de&#038;from=editor"/', $html );
	}

	public function test_the_pages_offered_for_linking_count_no_words(): void {
		$original = $this->post( 'Watering tomatoes' );
		$german   = $this->post( 'Tomaten gießen' );
		( new EditionAssignments() )->assign( Actor::system(), ObjectRef::post( $german ), 'de' );
		delete_post_meta( $german, WordCounts::META );

		$candidates = ClassicBox::candidates( get_post( $original ), TranslationRows::for_current_user( ObjectRef::post( $original ) ) );

		$this->assertArrayHasKey( $german, $candidates['German'] ?? array() );
		$this->assertSame( '', get_post_meta( $german, WordCounts::META, true ), 'The choice shows titles, so nothing is segmented for words.' );
	}

	public function test_the_box_sits_below_the_publish_box(): void {
		global $wp_meta_boxes;

		$post  = get_post( $this->post( 'Watering tomatoes' ) );
		$saved = $wp_meta_boxes;

		try {
			ClassicBox::add( 'post', $post );

			$this->assertArrayHasKey( 'sitechorus-translations', $wp_meta_boxes['post']['side']['default'] ?? array(), 'WordPress puts default boxes after the core Publish box.' );
			$this->assertArrayNotHasKey( 'sitechorus-translations', $wp_meta_boxes['post']['side']['high'] ?? array() );
		} finally {
			$wp_meta_boxes = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Puts WordPress's boxes back for the next test.
		}
	}

	public function test_an_unlinked_post_offers_change_link_and_translate_all_missing(): void {
		$post   = $this->post( 'Compost' );
		$german = $this->post( 'Kompost' );
		( new TranslationGroups() )->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $this->post( 'Sowing' ) ),
				array(
					'id'      => $this->post( 'Säen' ),
					'edition' => 'de',
				),
			)
		);
		$this->set_language( $german, 'de' );

		$html = $this->box( $post );
		$text = $this->text( $html );

		$this->assertStringContainsString( 'Change the language', $text );
		$this->assertStringContainsString( 'Linked pages cannot change language. Unlink first.', $text );
		$this->assertStringContainsString( 'Translate all missing…', $text );
		$this->assertMatchesRegularExpression( '/<optgroup label="German"><option value="' . $german . '">Kompost<\/option><\/optgroup>/', $html, 'Only unlinked German posts can be linked.' );
		$this->assertMatchesRegularExpression( '/<select id="sitechorus-link-' . $post . '" name="with" form="sitechorus-form-link-post-' . $post . '"/', $html );
		$this->assertMatchesRegularExpression( '/<form id="sitechorus-form-link-post-' . $post . '" method="post" action="[^"]*admin-post\.php" hidden><input type="hidden" name="action" value="sitechorus_link" \/>/', $html, 'The form sits outside the post\'s own form.' );
	}

	public function test_a_translation_names_its_original_and_its_own_state(): void {
		$original = $this->post( 'Watering tomatoes' );
		$german   = $this->copy( $original );

		$text = $this->text( $this->box( $german ) );

		$this->assertStringContainsString( 'German version of "Watering tomatoes"', $text );
		$this->assertStringContainsString( 'Original · Side by side Up to date', $text );
		$this->assertStringContainsString( 'English Original', $text );
	}

	public function test_versions_a_person_may_not_edit_lead_to_their_pages(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		( new \WP_User( $author ) )->add_cap( Capabilities::TRANSLATE );

		// The author's own post, with an administrator's published German version and French draft.
		$own    = $this->post( 'Watering tomatoes', array( 'post_author' => $author ) );
		$german = $this->copy( $own );
		$french = $this->copy( $own, 'fr', 'draft' );
		// An administrator's post, with the author's own German version.
		$theirs      = $this->post( 'Compost' );
		$translation = $this->copy( $theirs );

		foreach ( array(
			$german      => $this->admin,
			$french      => $this->admin,
			$translation => $author,
		) as $id => $by ) {
			wp_update_post(
				array(
					'ID'          => $id,
					'post_author' => $by,
				)
			);
		}

		$view = static fn ( int $post, string $edition ): string => (string) ( (array) ( (array) ( new ContentCatalog() )->get( Actor::system(), ObjectRef::post( $post ) )['members'] )[ $edition ] )['view'];

		wp_set_current_user( $author );
		$html = $this->box( $own );
		$text = $this->text( $html );

		$this->assertStringContainsString( '<a href="' . esc_url( $view( $own, 'de' ) ) . '">Open<span class="screen-reader-text"> in German</span></a>', $html, 'The German version opens at its page.' );
		$this->assertStringContainsString( 'German Up to date Open in German Side by side in German French', $text, '"Open" already leads to the page, so the row has no "View page".' );
		$this->assertStringContainsString( '<span class="sc-muted">Open draft<span class="screen-reader-text"> in French</span></span>', $html, 'A draft the person may not edit has nowhere to go.' );
		$this->assertStringNotContainsString( 'href=""', $html );
		$this->assertStringNotContainsString( 'post=' . $german . '&amp;action=edit', $html );
		$this->assertStringNotContainsString( 'post=' . $german . '&#038;action=edit', $html );

		$html = $this->box( $translation );

		$this->assertStringContainsString( '<a href="' . esc_url( $view( $theirs, 'en' ) ) . '">Original</a>', $html, 'The original opens at its page.' );
		$this->assertStringNotContainsString( 'href=""', $html );

		// People who may edit them get the edit screens, as before.
		wp_set_current_user( $this->admin );
		$this->assertStringContainsString( 'post=' . $german . '&#038;action=edit', $this->box( $own ) );
		$this->assertStringContainsString( 'post=' . $theirs . '&#038;action=edit', $this->box( $translation ) );
	}

	public function test_an_unsaved_post_and_people_without_rights(): void {
		$draft = self::factory()->post->create( array( 'post_status' => 'auto-draft' ) );
		$this->assertSame( 'Save the post to add translations.', $this->text( $this->box( $draft ) ) );

		$original = $this->post( 'Watering tomatoes' );
		$this->copy( $original );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );

		$html = $this->box( $original );
		$text = $this->text( $html );

		$this->assertStringContainsString( 'German Up to date', $text );
		$this->assertStringContainsString( 'Ask an administrator to let you translate.', $text );
		$this->assertStringNotContainsString( 'Translate…', $text );
		$this->assertStringNotContainsString( '<form', $html );
	}

	public function test_change_language_link_and_unlink_through_their_forms(): void {
		$post   = $this->post( 'Kompost' );
		$german = $this->post( 'Compost' );

		$back = $this->submit( array( EditorForms::class, 'handle_set_language' ), EditorForms::SET_LANGUAGE, 'post', $post, array( 'edition' => 'de' ) );
		$this->assertSame( admin_url( 'post.php?post=' . $post . '&action=edit' ), $back );
		$this->assertSame( 'de', $this->edition_of( ObjectRef::post( $post ) ) );
		$this->assertSame( 'Changed the language to German.', $this->notice() );
		$this->assertSame( '', $this->notice(), 'A notice shows once.' );

		$this->submit( array( EditorForms::class, 'handle_link' ), EditorForms::LINK, 'post', $german, array( 'with' => (string) $post ) );
		$this->assertSame( 'Linked. The two pages are now translations of each other.', $this->notice() );
		$this->assertNotNull( $this->group_meta( ObjectRef::post( $post ) )['group'] );

		// Linked: the language cannot change.
		$this->submit( array( EditorForms::class, 'handle_set_language' ), EditorForms::SET_LANGUAGE, 'post', $post, array( 'edition' => 'fr' ) );
		$this->assertStringContainsString( 'is linked to translations, so its language cannot change. Unlink it first.', $this->notice() );
		$this->assertSame( 'de', $this->edition_of( ObjectRef::post( $post ) ) );

		$this->submit( array( EditorForms::class, 'handle_unlink' ), EditorForms::UNLINK, 'post', $post );
		$this->assertStringStartsWith( 'Unlinked.', $this->notice() );
		$this->assertNull( $this->group_meta( ObjectRef::post( $post ) )['group'] );
	}

	public function test_a_form_whose_address_to_go_back_to_is_not_text_still_changes_the_language_and_goes_to_the_dashboard(): void {
		$post = $this->post( 'Kompost' );

		$back = $this->submit(
			array( EditorForms::class, 'handle_set_language' ),
			EditorForms::SET_LANGUAGE,
			'post',
			$post,
			array(
				'edition' => 'de',
				'back'    => array( 'x' ),
			)
		);

		$this->assertSame( admin_url(), $back );
		$this->assertSame( 'de', $this->edition_of( ObjectRef::post( $post ) ) );
		$this->assertSame( 'Changed the language to German.', $this->notice() );
	}

	public function test_setting_the_language_of_a_post_with_two_leaves_it_one(): void {
		$post = $this->post( 'Kompost' );
		$ref  = ObjectRef::post( $post );

		// Two requests gave the post a language each at the same moment; visitors see English.
		wp_set_object_terms( $post, array( 'en', 'fr' ), EditionTerms::POST_TAXONOMY, false );
		$this->assertSame( 'en', $this->stored_edition( $ref ) );

		$this->submit( array( EditorForms::class, 'handle_set_language' ), EditorForms::SET_LANGUAGE, 'post', $post, array( 'edition' => 'en' ) );

		$this->assertSame( 'Changed the language to English.', $this->notice() );
		$this->assertSame( array( 'en' ), wp_get_object_terms( $post, EditionTerms::POST_TAXONOMY, array( 'fields' => 'slugs' ) ) );
		$this->assert_consistent( $ref );

		$entries = ( new ActivityLog() )->recent( Actor::system(), 50 );
		$this->assertSame( 'extra_language_removed', $entries[0]['action'] );
		$this->assertSame( 'The post "Kompost" had two languages. It is now in English only.', Labels::activity_sentence( $entries[0] ) );
		$this->assertSame( $this->admin, $entries[0]['user_id'] );
		$this->assertSame( $ref->to_array(), $entries[0]['object'] );

		// With one language left, the same choice changes nothing and writes no line.
		$this->submit( array( EditorForms::class, 'handle_set_language' ), EditorForms::SET_LANGUAGE, 'post', $post, array( 'edition' => 'en' ) );
		$this->assertSame( 'The language stays English.', $this->notice() );
		$this->assertCount( count( $entries ), ( new ActivityLog() )->recent( Actor::system(), 50 ) );

		$this->assertSame(
			array(
				'from' => 'en',
				'to'   => 'en',
			),
			array_intersect_key( $entries[0]['details'], array_flip( array( 'from', 'to' ) ) ),
			'The language visitors saw is on record.'
		);

		// Choosing a third language moves it out of the one visitors saw, and the line says so.
		wp_set_object_terms( $post, array( 'en', 'fr' ), EditionTerms::POST_TAXONOMY, false );
		$this->submit( array( EditorForms::class, 'handle_set_language' ), EditorForms::SET_LANGUAGE, 'post', $post, array( 'edition' => 'de' ) );
		$this->assertSame( 'Changed the language to German.', $this->notice() );
		$this->assertSame( array( 'de' ), wp_get_object_terms( $post, EditionTerms::POST_TAXONOMY, array( 'fields' => 'slugs' ) ) );
		$moved = ( new ActivityLog() )->recent( Actor::system(), 1 )[0];
		$this->assertSame( 'extra_language_removed', $moved['action'] );
		$this->assertSame( 'Moved the post "Kompost" to German (it was in English). It had two languages.', $moved['message'] );
		$this->assertSame( Labels::activity_actor( $moved ) . ' moved the post "Kompost" to German (it was in English). It had two languages.', Labels::activity_sentence( $moved ), 'Led by who moved it, as every move is.' );
		$this->assertSame( 'en', $moved['details']['from'] ?? null );
		$this->assertSame( 'de', $moved['details']['to'] ?? null );

		// So does choosing the other of its two languages.
		wp_set_object_terms( $post, array( 'en', 'fr' ), EditionTerms::POST_TAXONOMY, false );
		$this->submit( array( EditorForms::class, 'handle_set_language' ), EditorForms::SET_LANGUAGE, 'post', $post, array( 'edition' => 'fr' ) );
		$this->assertSame( array( 'fr' ), wp_get_object_terms( $post, EditionTerms::POST_TAXONOMY, array( 'fields' => 'slugs' ) ) );
		$this->assertSame( 'Moved the post "Kompost" to French (it was in English). It had two languages.', ( new ActivityLog() )->recent( Actor::system(), 1 )[0]['message'] );
	}

	public function test_forms_check_their_nonce_and_the_capability_first(): void {
		$post = $this->post( 'Kompost' );

		$_POST    = array(
			'action'                 => EditorForms::SET_LANGUAGE,
			'kind'                   => 'post',
			'id'                     => (string) $post,
			'edition'                => 'de',
			EditorForms::NONCE_FIELD => wp_create_nonce( EditorForms::nonce_action( EditorForms::SET_LANGUAGE, 'post', $post + 1 ) ),
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test builds the request.

		try {
			EditorForms::handle_set_language();
			$this->fail( 'A nonce for another post was accepted.' );
		} catch ( WPDieException $refused ) {
			$this->assertSame( 'en', $this->edition_of( ObjectRef::post( $post ) ) );
		}

		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author );

		try {
			$this->submit( array( EditorForms::class, 'handle_set_language' ), EditorForms::SET_LANGUAGE, 'post', $post, array( 'edition' => 'de' ) );
			$this->fail( 'Someone without the right to translate changed the language.' );
		} catch ( WPDieException $refused ) {
			$this->assertSame( 'en', $this->edition_of( ObjectRef::post( $post ) ) );
		}

		// A translator who may not edit the post is refused by the service.
		get_user_by( 'id', $author )->add_cap( 'sitechorus_translate' );
		wp_set_current_user( 0 );
		wp_set_current_user( $author );
		$this->submit( array( EditorForms::class, 'handle_set_language' ), EditorForms::SET_LANGUAGE, 'post', $post, array( 'edition' => 'de' ) );
		$this->assertStringContainsString( 'allowed to edit', $this->notice() );
		$this->assertSame( 'en', $this->edition_of( ObjectRef::post( $post ) ) );
	}

	public function test_a_site_without_a_market_offers_neither_roles_nor_equivalents(): void {
		$original = $this->post( 'Watering tomatoes' );
		$german   = $this->copy( $original );

		foreach ( array( $original, $german, $this->post( 'Compost' ) ) as $post ) {
			$html = $this->box( $post );

			foreach ( array( 'Adapt…', 'Adapted version', 'data-sitechorus-role', 'Keep only in', 'Equivalent in other languages' ) as $market ) {
				$this->assertStringNotContainsString( $market, $html );
			}
		}
	}

	public function test_the_box_escapes_titles(): void {
		global $wpdb;

		$original = $this->post( 'Tomatoes' );
		$german   = $this->copy( $original );

		// Stored as it is, as a site whose editors may post any HTML keeps it.
		$wpdb->update( $wpdb->posts, array( 'post_title' => '<script>alert(1)</script> & tomatoes' ), array( 'ID' => $original ) );
		clean_post_cache( $original );

		$html = $this->box( $german );

		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
	}

	/**
	 * Move a post to a language.
	 *
	 * @param int    $post_id Post.
	 * @param string $edition Language.
	 */
	private function set_language( int $post_id, string $edition ): void {
		( new EditionAssignments() )->assign( Actor::system(), ObjectRef::post( $post_id ), $edition );
	}
}
