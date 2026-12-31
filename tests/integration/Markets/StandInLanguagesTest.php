<?php
/**
 * The sentences that say where a market language's pages come from or stay
 * name every language that stands in for it: German (Switzerland) falls
 * back to German (Austria), which falls back to German, so its pages are
 * German (Austria)'s where there is one and German's otherwise. With one
 * such language, they read as before. The go-live dialog counts what stays.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Markets;

use SiteChorus\Admin\Labels;
use SiteChorus\Admin\OverviewScreen;
use SiteChorus\Admin\Screens;
use SiteChorus\Admin\SettingsForm;
use SiteChorus\Admin\SettingsScreen;
use SiteChorus\Content\Backfill;
use SiteChorus\Content\LaunchFacts;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\SiteStatus;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionService;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\MarketTranslationsTestCase;

final class StandInLanguagesTest extends MarketTranslationsTestCase {

	public function tear_down(): void {
		SettingsForm::reset();

		parent::tear_down();
	}

	/**
	 * German (Switzerland) at /ch/ and, in it: an English page with a German
	 * version and one with a German (Austria) version, both market pages;
	 * a page left out with a German version and one left out with only a
	 * German (Austria) version, a post with a German version (posts are no
	 * market pages), which all stay where they are, and an English post
	 * without versions, which has no German address to stay at.
	 *
	 * @return array<string,int>
	 */
	private function fixture(): array {
		$this->add_switzerland();

		$rows = array(
			'imprint'  => $this->page_in( 'en', 'Imprint' ),
			'about'    => $this->page_in( 'en', 'About' ),
			'shipping' => $this->page_in( 'en', 'Shipping' ),
			'returns'  => $this->page_in( 'en', 'Returns' ),
			'beans'    => $this->post_in( 'en', array( 'post_title' => 'Sowing beans' ) ),
			'pruning'  => $this->post_in( 'en', array( 'post_title' => 'Pruning roses' ) ),
		);

		$this->link( 'post', $rows['imprint'], $this->page_in( 'de', 'Impressum' ) );
		$this->link( 'post', $rows['about'], $this->page_in( 'de', 'Über uns' ), $this->page_in( 'de-at', 'Über uns in Österreich' ) );
		$this->link( 'post', $rows['shipping'], $this->page_in( 'de', 'Versand' ) );
		$this->link( 'post', $rows['returns'], $this->page_in( 'de-at', 'Rückgabe in Österreich' ) );
		$this->link( 'post', $rows['beans'], $this->post_in( 'de', array( 'post_title' => 'Bohnen säen' ) ) );

		foreach ( array( 'shipping', 'returns' ) as $name ) {
			( new MarketPages() )->set_shown( Actor::system(), ObjectRef::post( $rows[ $name ] ), 'de-ch', false );
		}

		MarketPages::forget();

		return $rows;
	}

	/**
	 * A published page.
	 *
	 * @param string $edition Language.
	 * @param string $title   Title.
	 * @return int
	 */
	private function page_in( string $edition, string $title ): int {
		return $this->post_in(
			$edition,
			array(
				'post_type'  => 'page',
				'post_title' => $title,
			)
		);
	}

	/**
	 * The Overview.
	 *
	 * @return string
	 */
	private function overview(): string {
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

	public function test_the_overview_names_every_language_pages_stay_at(): void {
		$this->fixture();

		$html = $this->overview();

		// Three pages and posts have a German (Austria) or German version; the English post has neither.
		$this->assertStringContainsString( 'data-sitechorus-market-coverage="de-ch">German (Switzerland) shows 2 market pages. 3 pages and posts stay at their German (Austria) or German address.</p>', $html );
		$this->assertStringContainsString( 'data-sitechorus-market-coverage="de-at">German (Austria) shows 2 market pages and 2 pages of its own. 1 page or post stays at its German address.</p>', $html, 'With one language standing in, the sentence is as before.' );

		// A hidden German (Switzerland) says the same on its own card.
		$this->change_edition( 'de-ch', array( 'state' => 'hidden' ) );
		$this->assertStringContainsString( 'Hidden. Visitors and search engines do not see it yet. 3 stay at their German (Austria) or German address.', $this->text( $this->overview() ) );
	}

	public function test_the_checklist_names_every_language_pages_stay_at(): void {
		$this->fixture();
		$this->change_edition( 'de-ch', array( 'state' => 'hidden' ) );

		$steps = array_column( ( new SiteStatus() )->setup( Actor::system() )['steps'], null, 'id' );

		$this->assertStringContainsString( '2 are shown as market pages. 3 stay at their German (Austria) or German address.', $steps['translate']['text'] );
	}

	public function test_the_policy_sentence_and_the_settings_name_every_language_pages_come_from(): void {
		$this->fixture();
		$document = ( new EditionRegistry() )->document();

		$this->assertSame(
			'German (Switzerland) shows the chosen kinds of German (Austria) or German pages at its own address, with its own details, where it has no version of its own. Other pages and posts stay at their German (Austria) or German address.',
			Labels::policy_text( $document->get( 'de-ch' ), $document )
		);
		$this->assertSame(
			'German (Austria) shows the chosen kinds of German pages at its own address, with its own details, where it has no version of its own. Other pages and posts stay at their German address.',
			Labels::policy_text( $document->get( 'de-at' ), $document )
		);
		$this->assertSame( Labels::policy_text( $document->get( 'de-ch' ), $document ), ( new EditionService() )->get( Actor::system(), 'de-ch' )['content_policy_text'], 'The API says the same.' );

		// The "Market pages" card takes the first language that shows market pages as its example.
		$this->change_edition( 'de-at', array( 'content_policy' => 'fallback' ) );
		$_GET = array(
			'page' => SettingsScreen::PAGE,
			'tab'  => 'content',
		);
		ob_start();

		try {
			SettingsScreen::render();
		} finally {
			$html = (string) ob_get_clean();
		}

		$this->assertStringContainsString( 'A market language such as German (Switzerland) shows these kinds of pages at its own address with its own details, until it has its own version. Other pages and posts stay at their German (Austria) or German address.', $this->text( $html ) );
	}

	public function test_the_translations_notices_name_every_language_pages_stay_at(): void {
		$rows = $this->fixture();

		$confirm = $this->text(
			$this->render(
				array(
					'view'    => 'market',
					'objects' => 'post:' . $rows['imprint'] . ',post:' . $rows['about'],
					'shown'   => '0',
					'edition' => 'de-ch',
				)
			)
		);
		$this->assertStringContainsString( 'Leave 2 items out of German (Switzerland)?', $confirm );
		$this->assertStringContainsString( 'German (Switzerland) stops showing them. Their addresses in German (Switzerland) lead to their German (Austria) or German address.', $confirm );

		$this->assertStringContainsString(
			'Left 2 items out of German (Switzerland). They stay at their German (Austria) or German address.',
			$this->text(
				$this->render(
					array(
						'edition' => 'de-ch',
						'notice'  => 'market_left',
						'count'   => '2',
					)
				)
			)
		);
		$this->assertStringContainsString(
			'Left 1 item out of German (Austria). It stays at its German address.',
			$this->text(
				$this->render(
					array(
						'edition' => 'de-at',
						'notice'  => 'market_left',
						'count'   => '1',
					)
				)
			)
		);
	}

	public function test_the_go_live_dialog_names_every_language_and_counts_what_stays(): void {
		$this->fixture();
		$this->change_edition( 'de-ch', array( 'state' => 'hidden' ) );

		$facts = ( new LaunchFacts() )->of( Actor::system(), ( new EditionRegistry() )->get( 'de-ch' ) );

		$this->assertSame( 'Visitors will see 2 market pages in German (Switzerland) at example.org/ch/. 3 pages and posts stay at their German (Austria) or German address.', $facts['sentences'][1] );
		$this->assertContains( '1 category or tag has no German (Switzerland) version yet. German (Switzerland) lists of categories and tags leave it out, and German (Switzerland) menus link to its German (Austria) or German version instead.', $facts['sentences'] );
	}

	public function test_the_go_live_dialog_says_what_stays_only_for_what_has_a_german_address(): void {
		$this->change_edition( 'de-at', array( 'state' => 'hidden' ) );
		$english = $this->page_in( 'en', 'Imprint' );
		$this->link( 'post', $english, $this->page_in( 'de', 'Impressum' ) );
		// An English post without versions is left out of German (Austria), but has no German address to stay at.
		$this->post_in( 'en', array( 'post_title' => 'Pruning roses' ) );
		MarketPages::forget();

		$austria = ( new EditionRegistry() )->get( 'de-at' );
		$facts   = ( new LaunchFacts() )->of( Actor::system(), $austria );

		$this->assertSame( 1, $facts['posts']['left_untranslated'] );
		$this->assertSame( 'Visitors will see 1 market page in German (Austria) at example.org/at/.', $facts['sentences'][1], 'Nothing stays at a German address.' );

		// A post with a German version stays at its German address, and the sentence counts it.
		$beans = $this->post_in( 'en', array( 'post_title' => 'Sowing beans' ) );
		$this->link( 'post', $beans, $this->post_in( 'de', array( 'post_title' => 'Bohnen säen' ) ) );
		MarketPages::forget();

		$this->assertSame( 'Visitors will see 1 market page in German (Austria) at example.org/at/. 1 page or post stays at its German address.', ( new LaunchFacts() )->of( Actor::system(), $austria )['sentences'][1] );

		// With nothing to show yet, what stays still says so, and nothing is said where nothing is.
		$this->choose_types( array() );
		$this->assertSame( '2 pages and posts stay at their German address.', ( new LaunchFacts() )->of( Actor::system(), $austria )['sentences'][1] );
	}
}
