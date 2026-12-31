<?php
/**
 * The Translations screen on a site with a market language: "Adapt…" with
 * its confirmation, the role next to a version's chip, the actions that
 * change what a page is among its versions, and pages kept only in their
 * own language.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Admin;

use SiteChorus\Admin\TranslationsScreen;
use SiteChorus\Content\ContentCatalog;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostCopier;
use SiteChorus\Content\PostRoles;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\MarketTranslationsTestCase;
use WPDieException;

final class TranslationsRolesTest extends MarketTranslationsTestCase {

	/**
	 * The buying guide: an English page with a published German version,
	 * which German (Austria) shows as a market page.
	 *
	 * @return array{0:int,1:int} The page and its German version.
	 */
	private function guide(): array {
		$page   = $this->post_in(
			'en',
			array(
				'post_type'    => 'page',
				'post_title'   => 'Buying guide',
				'post_content' => '<!-- wp:paragraph --><p>Which grinder fits you?</p><!-- /wp:paragraph -->',
			)
		);
		$german = $this->post_in(
			'de',
			array(
				'post_type'    => 'page',
				'post_title'   => 'Kaufratgeber',
				'post_name'    => 'kaufratgeber',
				'post_content' => '<!-- wp:paragraph --><p>Welche Mühle passt zu dir?</p><!-- /wp:paragraph -->',
			)
		);
		$this->link( 'post', $page, $german );
		MarketPages::forget();

		return array( $page, $german );
	}

	/**
	 * Adapt a page for German (Austria), published.
	 *
	 * @param int $page Page.
	 * @return int The adapted version.
	 */
	private function adapt( int $page ): int {
		$adapted = (int) ( new PostCopier() )->copy( Actor::system(), $page, 'de-at', 'publish', false, true, '', GroupMeta::ROLE_ADAPTATION )['post_id'];
		MarketPages::forget();

		return $adapted;
	}

	/**
	 * A page written in German (Austria).
	 *
	 * @return int
	 */
	private function imprint(): int {
		return $this->post_in(
			'de-at',
			array(
				'post_type'  => 'page',
				'post_title' => 'Impressum',
				'post_name'  => 'impressum',
			)
		);
	}

	/**
	 * One row of the list.
	 *
	 * @param string $html The screen.
	 * @param int    $id   Post of the row.
	 * @return string
	 */
	private function row( string $html, int $id ): string {
		$this->assertSame( 1, preg_match( '/<tr data-sitechorus-row="post:' . $id . '".*?<\/tr>/s', $html, $match ), 'The list shows the row.' );

		return $match[0];
	}

	public function test_a_page_without_a_version_in_a_market_offers_adapt_and_its_confirmation(): void {
		list( $page, $german ) = $this->guide();
		$row                   = $this->row( $this->render( array( 'edition' => 'de-at' ) ), $page );

		$this->assertMatchesRegularExpression( '/view=adapt&#038;objects=post%3A' . $page . '&#038;edition=de-at[^"]*" data-sitechorus-dialog aria-haspopup="dialog">Adapt…/', $row );

		// German has no market details, so nothing is adapted for it.
		$this->assertStringNotContainsString( 'Adapt…', $this->render( array( 'edition' => 'de' ) ) );

		$html = $this->render(
			array(
				'view'    => 'adapt',
				'objects' => 'post:' . $page,
				'edition' => 'de-at',
			)
		);
		$text = $this->text( $html );
		$dry  = ( new PostCopier() )->copy( Actor::current(), $page, 'de-at', 'draft', true, true, '', GroupMeta::ROLE_ADAPTATION );

		$this->assertSame( $german, $dry['source_id'], 'The page visitors in Austria see now is the one adapted.' );
		$this->assertStringContainsString( 'Adapt for German (Austria)?', $text );
		foreach ( $dry['summary'] as $sentence ) {
			$this->assertStringContainsString( $sentence, $text );
		}
		$this->assertMatchesRegularExpression( '/<button type="submit" class="button button-primary">Make a draft<\/button>/', $html );
		$this->assertSame( 1, substr_count( $html, 'button-primary' ) );
		$this->assertStringContainsString( 'wp sitechorus adapt ' . $german . ' --edition=de-at', $text );
		$this->assertStringContainsString( 'POST /wp-json/sitechorus/v1/content/post/' . $german . '/translations {"edition":"de-at","role":"adaptation"}', $text );
		$this->assertNull( $this->member_in( $page, 'de-at' ), 'Asking changes nothing.' );
	}

	public function test_confirming_makes_the_draft_and_opens_it(): void {
		list( $page, $german ) = $this->guide();

		$redirect = (string) $this->submit(
			array(
				'sitechorus_action' => 'adapt',
				'objects'           => 'post:' . $page,
				'edition'           => 'de-at',
				'back'              => 'edition=de-at',
			)
		);

		$adapted = (int) $this->member_in( $page, 'de-at' );
		$this->assertGreaterThan( 0, $adapted );
		$this->assertSame( admin_url( 'post.php?action=edit&post=' . $adapted ), $redirect );
		$this->assertSame( 'draft', get_post_status( $adapted ) );

		$meta = $this->group_meta( ObjectRef::post( $adapted ) );
		$this->assertSame( GroupMeta::ROLE_ADAPTATION, $meta['role'] );
		$this->assertSame( $german, $meta['source_id'] );

		// Asked again, the language is taken: the dialog says so and offers nothing to confirm.
		$again = $this->submit(
			array(
				'sitechorus_action' => 'adapt',
				'objects'           => 'post:' . $page,
				'edition'           => 'de-at',
			)
		);
		$this->assertNull( $again );
		$html = $this->render(
			array(
				'view'    => 'adapt',
				'objects' => 'post:' . $page,
				'edition' => 'de-at',
			)
		);
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringNotContainsString( 'Make a draft', $html );
	}

	public function test_from_the_editor_the_way_back_is_the_editor(): void {
		list( , $german ) = $this->guide();

		$html = $this->render(
			array(
				'view'    => 'adapt',
				'objects' => 'post:' . $german,
				'edition' => 'de-at',
				'from'    => 'editor',
			)
		);

		$editor = esc_url( (string) get_edit_post_link( $german, 'raw' ) );
		$this->assertStringContainsString( 'Back to the editor', $this->text( $html ) );
		$this->assertStringContainsString( '<a class="button" href="' . $editor . '" data-sitechorus-dialog-close>Cancel</a>', $html );
		$this->assertMatchesRegularExpression( '/<form method="post" action="[^"]*view=adapt[^"]*from=editor[^"]*"/', $html, 'A refusal shows here, with the same way back.' );
	}

	public function test_an_adapted_version_says_its_role_and_is_made_a_translation_and_back(): void {
		list( $page, $german ) = $this->guide();
		$adapted               = $this->adapt( $page );
		wp_update_post(
			array(
				'ID'           => $german,
				'post_content' => '<!-- wp:paragraph --><p>Welche Mühle passt zu deinem Kaffee?</p><!-- /wp:paragraph -->',
			)
		);

		$html = $this->render( array( 'edition' => 'de-at' ) );
		$row  = $this->row( $html, $page );
		// The chip counts the part that changed in German, as the editor does.
		$this->assertMatchesRegularExpression( '/<a class="sc-chip sc-chip--warn" href="[^"]*page=sitechorus-changes[^"]*"[^>]*>Outdated · 1 part<.*?<span class="sc-role">Adapted version<\/span>/s', $row );
		$this->assertStringContainsString( 'What changed', $row );
		$this->assertStringContainsString( 'Mark as up to date', $row );
		$this->assertStringNotContainsString( 'Translate again', $row, 'Runs leave it to the person.' );
		$this->assertStringNotContainsString( 'Adapt…', $row );
		$this->assertMatchesRegularExpression( '/view=role&#038;objects=post%3A' . $adapted . '&#038;role=translation[^"]*" data-sitechorus-dialog aria-haspopup="dialog">Make it a translation/', $row );

		$text = $this->text(
			$this->render(
				array(
					'view'    => 'role',
					'objects' => 'post:' . $adapted,
					'role'    => 'translation',
					'edition' => 'de-at',
				)
			)
		);
		$this->assertStringContainsString( 'Make it a translation?', $text );
		$this->assertStringContainsString( 'Make it a translation again. It was made from the German page. Runs of that page would update it from then on, and automatic updates would when someone edits that page. Runs of the original would leave it out. Parts edited by hand stay as they are.', $text );
		$this->assertStringContainsString( 'wp sitechorus set-role ' . $adapted . ' translation', $text );
		$this->assertStringContainsString( 'POST /wp-json/sitechorus/v1/content/post/' . $adapted . '/role {"role":"translation"}', $text );

		$redirect = (string) $this->submit(
			array(
				'sitechorus_action' => 'role',
				'objects'           => 'post:' . $adapted,
				'role'              => 'translation',
				'back'              => 'edition=de-at&status=outdated',
			)
		);
		$this->assertStringContainsString( 'notice=role&post=' . $adapted, $redirect );
		$this->assertStringContainsString( 'status=outdated', $redirect, 'The list stays as it was.' );
		$this->assertSame( GroupMeta::ROLE_TRANSLATION, $this->group_meta( ObjectRef::post( $adapted ) )['role'] );

		$html = $this->render(
			array(
				'edition' => 'de-at',
				'notice'  => 'role',
				'post'    => (string) $adapted,
			)
		);
		$this->assertStringContainsString( 'Made the German (Austria) version of "Kaufratgeber" a translation again. It was made from the German page. Runs of that page update it from now on, and automatic updates do when someone edits that page. Runs of the original leave it out. Parts edited by hand stay as they are.', $this->text( $html ) );
		$row = $this->row( $html, $page );
		$this->assertStringNotContainsString( 'sc-role', $row );
		$this->assertStringContainsString( 'Translate again', $row );
		$this->assertMatchesRegularExpression( '/view=role&#038;objects=post%3A' . $adapted . '&#038;role=adaptation[^"]*"[^>]*>Make it an adapted version/', $row );
	}

	public function test_a_page_kept_only_in_its_language_says_so_in_every_other(): void {
		$imprint = $this->imprint();
		$row     = $this->row( $this->render( array( 'edition' => 'de' ) ), $imprint );
		$this->assertMatchesRegularExpression( '/view=role&#038;objects=post%3A' . $imprint . '&#038;role=market_only[^"]*" data-sitechorus-dialog aria-haspopup="dialog">Keep only in German \(Austria\)/', $row );

		$redirect = (string) $this->submit(
			array(
				'sitechorus_action' => 'role',
				'objects'           => 'post:' . $imprint,
				'role'              => 'market_only',
				'back'              => 'edition=de',
			)
		);
		$this->assertStringContainsString( 'notice=role', $redirect );
		$this->assertTrue( GroupMeta::is_market_only( ObjectRef::post( $imprint ) ) );

		$html = $this->render(
			array(
				'edition' => 'de',
				'notice'  => 'role',
				'post'    => (string) $imprint,
			)
		);
		$this->assertStringContainsString( '"Impressum" is only in German (Austria) now.', $this->text( $html ) );
		$row = $this->row( $html, $imprint );
		$this->assertMatchesRegularExpression( '/sc-chip sc-chip--dashed" href="[^"]*view=translate[^"]*" data-sitechorus-translate=[^>]*>Only in German \(Austria\)/', $row );
		$this->assertMatchesRegularExpression( '/view=role&#038;objects=post%3A' . $imprint . '&#038;role&#038;[^"]*"[^>]*>Allow other languages again/', $row );
		$this->assertStringNotContainsString( 'Leave untranslated', $row, 'It is left in its language already.' );

		// It counts as left untranslated, not as missing.
		$listed = $this->render(
			array(
				'edition' => 'de',
				'status'  => 'left_untranslated',
			)
		);
		$this->row( $listed, $imprint );
		$this->assertStringNotContainsString(
			'data-sitechorus-row="post:' . $imprint . '"',
			$this->render(
				array(
					'edition' => 'de',
					'status'  => 'missing',
				)
			)
		);

		$text = $this->text(
			$this->render(
				array(
					'view'    => 'role',
					'objects' => 'post:' . $imprint,
					'role'    => '',
					'edition' => 'de',
				)
			)
		);
		$this->assertStringContainsString( 'Allow other languages again?', $text );
		$this->assertStringContainsString( 'wp sitechorus set-role ' . $imprint . ' none', $text );
		$this->assertStringContainsString( '/role {"role":null}', $text );

		$this->submit(
			array(
				'sitechorus_action' => 'role',
				'objects'           => 'post:' . $imprint,
				'role'              => '',
				'back'              => 'edition=de',
			)
		);
		$this->assertFalse( GroupMeta::is_market_only( ObjectRef::post( $imprint ) ) );
	}

	public function test_a_refused_change_says_why_and_offers_nothing_to_confirm(): void {
		list( $page ) = $this->guide();

		$html = $this->render(
			array(
				'view'    => 'role',
				'objects' => 'post:' . $page,
				'role'    => 'market_only',
			)
		);
		$this->assertStringContainsString( 'The page "Buying guide" has versions in other languages. Unlink them first, or leave it out of single languages instead.', $this->text( $html ) );
		$this->assertStringNotContainsString( 'button-primary', $html );

		// A category has no role, whatever the address says.
		$html = $this->render(
			array(
				'view'    => 'role',
				'objects' => 'term:' . $this->term_in( 'en' ),
				'role'    => 'market_only',
			)
		);
		$this->assertStringContainsString( 'This page or post does not exist.', $this->text( $html ) );
	}

	public function test_the_notice_names_a_page_only_to_people_who_may_edit_it(): void {
		$imprint = $this->imprint();
		( new PostRoles() )->set( Actor::system(), ObjectRef::post( $imprint ), GroupMeta::ROLE_MARKET_ONLY );

		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		get_user_by( 'id', $author )->add_cap( 'sitechorus_translate' );
		wp_set_current_user( $author );

		$query = array(
			'edition' => 'de',
			'notice'  => 'role',
			'post'    => (string) $imprint,
		);
		$this->assertStringNotContainsString( 'is only in German (Austria) now', $this->text( $this->render( $query ) ) );
	}

	public function test_the_forms_check_the_nonce_and_the_rights(): void {
		list( $page ) = $this->guide();

		try {
			$this->submit(
				array(
					'sitechorus_action'             => 'adapt',
					'objects'                       => 'post:' . $page,
					'edition'                       => 'de-at',
					TranslationsScreen::NONCE_FIELD => 'no',
				)
			);
			$this->fail( 'A wrong nonce was accepted.' );
		} catch ( WPDieException $refused ) {
			$this->assertNull( $this->member_in( $page, 'de-at' ) );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );

		try {
			$this->submit(
				array(
					'sitechorus_action' => 'role',
					'objects'           => 'post:' . $this->imprint(),
					'role'              => 'market_only',
				)
			);
			$this->fail( 'Someone without the right to translate changed a role.' );
		} catch ( WPDieException $refused ) {
			$this->assertNull( $this->member_in( $page, 'de-at' ) );
		}
	}

	public function test_a_site_without_market_details_offers_none_of_it(): void {
		list( $page ) = $this->guide();
		$this->change_edition(
			'de-at',
			array(
				'content_policy' => 'hide',
				'market'         => null,
			)
		);

		foreach ( array( 'de', 'de-at' ) as $edition ) {
			$row = $this->row( $this->render( array( 'edition' => $edition ) ), $page );

			foreach ( array( 'Adapt…', 'view=role', 'Keep only in', 'adapted version' ) as $market ) {
				$this->assertStringNotContainsString( $market, $row );
			}
		}
	}

	/**
	 * The ID of a page's version in a language.
	 *
	 * @param int    $page    Page.
	 * @param string $edition Language.
	 * @return int|null
	 */
	private function member_in( int $page, string $edition ): ?int {
		$members = (array) ( new ContentCatalog() )->get( Actor::system(), ObjectRef::post( $page ) )['members'];

		return $members[ $edition ]['id'] ?? null;
	}
}
