<?php
/**
 * The Overview of a site with languages that show market pages: the
 * coverage table's "Market pages" column, the line under it, coverage by
 * content type and the card of a hidden market language.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Admin;

use SiteChorus\Admin\OverviewScreen;
use SiteChorus\Admin\Screens;
use SiteChorus\Content\Backfill;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostRoles;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\MarketsTestCase;

/**
 * English at the root, German at /de/, and German (Austria) at /at/, which
 * shows German pages as market pages.
 */
final class OverviewMarketTest extends MarketsTestCase {

	public function set_up(): void {
		parent::set_up();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		OverviewScreen::handle();
	}

	public function tear_down(): void {
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();

		parent::tear_down();
	}

	/**
	 * The Overview.
	 *
	 * @return string
	 */
	private function render(): string {
		while ( array() !== ( new Backfill() )->pending() ) {
			( new Backfill() )->run_batch();
		}

		MarketPages::forget();
		$_GET = array( 'page' => Screens::OVERVIEW );
		ob_start();

		try {
			OverviewScreen::render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	/**
	 * Visible text of HTML.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private function text( string $html ): string {
		return trim( (string) preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( str_replace( '><', '> <', $html ) ), ENT_QUOTES ) ) );
	}

	/**
	 * A page in English with versions in other languages.
	 *
	 * @param string               $title    English title.
	 * @param array<string,string> $versions Titles by language.
	 * @param string               $type     Post type.
	 * @return int The English page.
	 */
	private function page( string $title, array $versions, string $type = 'page' ): int {
		$page = $this->post_in(
			'en',
			array(
				'post_type'  => $type,
				'post_title' => $title,
			)
		);
		$ids  = array( $page );

		foreach ( $versions as $edition => $version ) {
			$ids[] = $this->post_in(
				$edition,
				array(
					'post_type'  => $type,
					'post_title' => $version,
				)
			);
		}

		if ( count( $ids ) > 1 ) {
			$this->link( 'post', ...$ids );
		}

		return $page;
	}

	/**
	 * Two pages German (Austria) shows as market pages (one of them a German
	 * page of its own), a page it has a version of, a page left out of it
	 * and a post (posts are not shown as market pages). The default
	 * category is left untranslated in German; German (Austria) leaves it
	 * out by itself, as categories are no market pages.
	 *
	 * @return array<string,int>
	 */
	private function fixture(): array {
		$rows = array(
			'imprint'  => $this->page( 'Imprint', array( 'de' => 'Impressum' ) ),
			'contact'  => $this->post_in(
				'de',
				array(
					'post_type'  => 'page',
					'post_title' => 'Kontakt',
				)
			),
			'about'    => $this->page(
				'About',
				array(
					'de'    => 'Über uns',
					'de-at' => 'Über uns (AT)',
				)
			),
			'shipping' => $this->page( 'Shipping', array( 'de' => 'Versand' ) ),
			'beans'    => $this->page( 'Sowing beans', array( 'de' => 'Bohnen säen' ), 'post' ),
		);

		( new MarketPages() )->set_shown( Actor::system(), ObjectRef::post( $rows['shipping'] ), 'de-at', false );

		( new LeftUntranslated() )->set( Actor::system(), ObjectRef::term( (int) get_option( 'default_category' ) ), 'de', true );

		return $rows;
	}

	public function test_coverage_counts_market_pages_apart_and_says_what_a_market_language_shows(): void {
		$this->fixture();

		$html = $this->render();
		$text = $this->text( $html );

		// The column follows "Left untranslated", so each row still adds up.
		$this->assertMatchesRegularExpression( '/<th scope="col" class="sc-num sc-num--long">Left untranslated<\/th><th scope="col" class="sc-num sc-num--long">Market pages<\/th>/', $html );
		$this->assertMatchesRegularExpression( '/href="[^"]*page=sitechorus-translations&#038;edition=de-at&#038;status=market_page">2<span class="screen-reader-text"> Market pages, German \(Austria\)<\/span>/', $html );
		$this->assertMatchesRegularExpression( '/href="[^"]*edition=de-at&#038;status=left_untranslated">3</', $html, 'The page left out, the post and the category.' );
		$this->assertDoesNotMatchRegularExpression( '/edition=de-at&#038;status=missing"/', $html, 'Nothing is missing in German (Austria).' );

		// Under the table: what German (Austria) shows, from its pages and posts.
		$this->assertMatchesRegularExpression( '/<p class="sc-muted" data-sitechorus-market-coverage="de-at">German \(Austria\) shows 2 market pages and 1 page of its own. 2 pages and posts stay at their German address.<\/p>/', $html );
		$this->assertStringNotContainsString( 'data-sitechorus-market-coverage="de"', $html );

		// By content type.
		$this->assertStringContainsString( 'German (Austria): Pages 0 of 4 up to date, 2 market pages · Posts 0 of 1 up to date', $text );

		// Market pages and pages left out of the market are never missing: nothing to translate.
		$this->assertStringContainsString( 'Everything has a version in every language.', $text );
	}

	public function test_the_archives_it_shows_are_counted_and_named_by_kind(): void {
		$this->add_topics();

		$html = $this->render();

		$this->assertStringContainsString( 'data-sitechorus-market-coverage="de-at">German (Austria) shows 2 market pages. 1 topic is shown as a market page.</p>', $html );
		$this->assertMatchesRegularExpression( '/edition=de-at&#038;status=market_page">3<span class="screen-reader-text"> Market pages, German \(Austria\)<\/span>/', $html, 'Two pages and an archive.' );
		$this->assertStringContainsString( 'Topics 1 of 2 up to date, 1 market page', $this->text( $html ) );
	}

	public function test_the_sentence_names_only_what_exists(): void {
		$austria = ( new EditionRegistry() )->get( 'de-at' );

		$this->assertSame( 'German (Austria) shows 76 market pages.', OverviewScreen::market_sentence( $austria, array( 'market_pages' => 76 ) ) );
		$this->assertSame(
			'German (Austria) shows 76 market pages and 3 pages of its own. 430 pages and posts stay at their German address.',
			OverviewScreen::market_sentence(
				$austria,
				array(
					'market_pages'      => 76,
					'up_to_date'        => 1,
					'outdated'          => 1,
					'unknown_baseline'  => 1,
					'left_untranslated' => 430,
				)
			)
		);
		$this->assertSame(
			'German (Austria) shows 1 page of its own. 1 page or post stays at its German address.',
			OverviewScreen::market_sentence(
				$austria,
				array(
					'up_to_date'        => 1,
					'left_untranslated' => 1,
				)
			)
		);
		$this->assertSame( '', OverviewScreen::market_sentence( $austria, array() ) );
	}

	public function test_a_hidden_market_language_counts_its_market_pages_apart(): void {
		$this->add_edition(
			'de-ch',
			'German (Switzerland)',
			false,
			array(
				'language'         => 'de-CH',
				'locale'           => 'de_CH',
				'address'          => array(
					'mode'   => 'prefix',
					'prefix' => 'ch',
				),
				'fallback_edition' => 'de',
				'market'           => array(
					'country'  => 'CH',
					'currency' => 'CHF',
					'units'    => 'metric',
				),
				'content_policy'   => 'market_pages',
			)
		);
		$this->fixture();

		$html = $this->render();
		$text = $this->text( $html );

		// Nothing to translate: the title names the market pages, with no bar of 0 of 0. The default category has no German version, so only the post has a German address.
		$this->assertStringContainsString( 'German (Switzerland): 4 market pages', $text );
		$this->assertStringContainsString( 'Hidden. Visitors and search engines do not see it yet. 1 stays at its German address.', $text );
		$this->assertDoesNotMatchRegularExpression( '/data-sitechorus-hidden-language="de-ch".*?role="progressbar".*?<\/section>/s', $html );
		$this->assertMatchesRegularExpression( '/data-sitechorus-hidden-language="de-ch".*?view=launch&#038;edition=de-ch&#038;from=overview".*?Go live/s', $html, 'Visitors would see its market pages.' );
		$this->assertDoesNotMatchRegularExpression( '/data-sitechorus-hidden-language="de-ch".*?Translate<\/a>.*?Go live/s', $html );

		// With a page to translate, the bar counts only that page; the market pages are a fact of their own.
		$this->page( 'Returns', array() );
		$text = $this->text( $this->render() );
		$this->assertStringContainsString( 'German (Switzerland): 0 of 1 translated', $text );
		$this->assertStringContainsString( 'Hidden. Visitors and search engines do not see it yet. 4 are shown as market pages. 1 stays at its German address.', $text );
	}

	public function test_the_sentences_count_only_what_they_say(): void {
		$this->add_edition( 'fr', 'French', false, array( 'locale' => 'fr_FR' ) );
		$rows = $this->fixture();
		( new LeftUntranslated() )->set( Actor::system(), ObjectRef::post( $rows['imprint'] ), 'fr', true );

		// Written for German (Austria): a page only for that region, and a post. An English post has no German version.
		$local = $this->post_in(
			'de-at',
			array(
				'post_type'  => 'page',
				'post_title' => 'Impressum Österreich',
			)
		);
		( new PostRoles() )->set( Actor::system(), ObjectRef::post( $local ), GroupMeta::ROLE_MARKET_ONLY );
		$this->post_in( 'de-at', array( 'post_title' => 'Markt in Wien' ) );
		$this->page( 'Pruning roses', array(), 'post' );

		$html = $this->render();
		$this->assertStringContainsString( 'data-sitechorus-market-coverage="de-at">German (Austria) shows 2 market pages and 3 pages of its own. 2 pages and posts stay at their German address.</p>', $html );
		$this->assertMatchesRegularExpression( '/href="[^"]*edition=de-at&#038;status=left_untranslated">4</', $html, 'The table counts the English post too.' );

		// Two pages are left untranslated in French, and one of them is English.
		$this->assertMatchesRegularExpression( '/href="[^"]*edition=fr&#038;status=left_untranslated">2</', $html );
		$this->assertStringContainsString( 'Visitors and search engines do not see it yet. 1 stays in English on purpose.', $this->text( $html ) );
	}

	public function test_a_row_with_nothing_up_to_date_says_nothing_is_missing(): void {
		$this->page( 'Imprint', array( 'de' => 'Impressum' ) );
		$this->page( 'Shipping', array( 'de' => 'Versand' ) );

		$html = $this->render();

		// German (Austria) shows both as market pages: nothing is missing there, and nothing of its own is up to date.
		$this->assertSame( 1, preg_match( '/<tr[^>]*>(?:(?!<\/tr>).)*German \(Austria\)(?:(?!<\/tr>).)*<\/tr>/s', $html, $row ) );
		$this->assertStringContainsString( '<span class="sc-muted">Nothing missing</span>', $row[0] );
		$this->assertStringNotContainsString( '<span class="sc-muted">Up to date</span>', $row[0] );
	}

	public function test_a_site_without_market_pages_has_no_market_column_or_line(): void {
		$this->fixture();
		$this->change_edition( 'de-at', array( 'content_policy' => 'fallback' ) );

		$html = $this->render();

		$this->assertStringNotContainsString( '>Market pages</th>', $html );
		$this->assertStringNotContainsString( 'data-sitechorus-market-coverage', $html );
		$this->assertStringNotContainsString( 'market page', $this->text( $html ) );
	}
}
