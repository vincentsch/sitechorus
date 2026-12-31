<?php
/**
 * The Translations screen in a language that shows market pages: the
 * "Market page" chip and filter, rows left out of the market, and "Leave
 * out of" and "Show in" as row and bulk actions with their dialog.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Admin;

use SiteChorus\Admin\NotInMarket;
use SiteChorus\Admin\Screens;
use SiteChorus\Admin\TranslationsScreen;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\MarketTranslationsTestCase;

final class TranslationsMarketTest extends MarketTranslationsTestCase {

	/**
	 * An English page with a published German version, and a German page
	 * of its own: German (Austria) shows both as market pages. An English
	 * page with a German version left out of German (Austria), an English
	 * post with a German version (posts are not shown as market pages) and
	 * an English page with nothing in German to show.
	 *
	 * @return array<string,int>
	 */
	private function fixture(): array {
		$rows = array(
			'imprint'  => $this->post_in(
				'en',
				array(
					'post_type'  => 'page',
					'post_title' => 'Imprint',
				)
			),
			'contact'  => $this->post_in(
				'de',
				array(
					'post_type'  => 'page',
					'post_title' => 'Kontakt',
					'post_name'  => 'kontakt',
				)
			),
			'shipping' => $this->post_in(
				'en',
				array(
					'post_type'  => 'page',
					'post_title' => 'Shipping',
				)
			),
			'beans'    => $this->post_in( 'en', array( 'post_title' => 'Sowing beans' ) ),
			'returns'  => $this->post_in(
				'en',
				array(
					'post_type'  => 'page',
					'post_title' => 'Returns',
				)
			),
		);

		$this->link(
			'post',
			$rows['imprint'],
			$this->post_in(
				'de',
				array(
					'post_type'  => 'page',
					'post_title' => 'Impressum',
					'post_name'  => 'impressum',
				)
			)
		);
		$this->link(
			'post',
			$rows['shipping'],
			$this->post_in(
				'de',
				array(
					'post_type'  => 'page',
					'post_title' => 'Versand',
				)
			)
		);
		$this->link( 'post', $rows['beans'], $this->post_in( 'de', array( 'post_title' => 'Bohnen säen' ) ) );
		( new MarketPages() )->set_shown( Actor::system(), ObjectRef::post( $rows['shipping'] ), 'de-at', false );
		MarketPages::forget();

		return $rows;
	}

	public function test_a_market_language_has_a_market_page_chip_and_names_rows_left_out(): void {
		$rows = $this->fixture();
		$html = $this->render( array( 'edition' => 'de-at' ) );
		$text = $this->text( $html );

		// Left untranslated: the page left out, the post, and the site's default category, as only posts are market pages.
		$this->assertStringContainsString( 'Missing 1 Outdated 0 Needs a decision 0 Draft 0 Not checked yet 0 Up to date 0 Market page 2 Left untranslated 3', $text );
		$this->assertStringContainsString( 'status=market_page', $html );

		// A market page links to its market address.
		$this->assertMatchesRegularExpression( '/<tr data-sitechorus-row="post:' . $rows['imprint'] . '".*?<a class="sc-chip sc-chip--info" href="' . preg_quote( esc_url( home_url( '/at/impressum/' ) ), '/' ) . '"[^>]*>Market page/s', $html );
		$this->assertMatchesRegularExpression( '/<tr data-sitechorus-row="post:' . $rows['contact'] . '".*?sc-chip--info" href="' . preg_quote( esc_url( home_url( '/at/kontakt/' ) ), '/' ) . '"/s', $html );

		// Left out of the market, or of a kind it does not show: the Translate dialog.
		$this->assertMatchesRegularExpression( '/<tr data-sitechorus-row="post:' . $rows['shipping'] . '".*?sc-chip--dashed[^>]*data-sitechorus-translate=[^>]*>Not in this market/s', $html );
		$this->assertMatchesRegularExpression( '/<tr data-sitechorus-row="post:' . $rows['beans'] . '".*?sc-chip--dashed[^>]*>Not in this market/s', $html );
		$this->assertMatchesRegularExpression( '/<tr data-sitechorus-row="post:' . $rows['returns'] . '".*?>Missing/s', $html );
		$this->assertMatchesRegularExpression( '/<tr data-sitechorus-row="term:' . (int) get_option( 'default_category' ) . '".*?>Missing.*?sc-chip--dashed[^>]*>Not in this market/s', $html );

		// The row actions: Leave out of a market page, Show in a page left out whose kind it shows.
		$this->assertMatchesRegularExpression( '/view=market&#038;objects=post%3A' . $rows['imprint'] . '&#038;shown=0[^"]*" data-sitechorus-dialog aria-haspopup="dialog">Leave out of German \(Austria\)/', $html );
		$this->assertMatchesRegularExpression( '/view=market&#038;objects=post%3A' . $rows['shipping'] . '&#038;shown=1[^"]*" data-sitechorus-dialog aria-haspopup="dialog">Show in German \(Austria\)/', $html );
		$this->assertDoesNotMatchRegularExpression( '/objects=post%3A' . $rows['beans'] . '&#038;shown=/', $html, 'Posts are not shown as market pages.' );

		// The bulk actions, after the others.
		$this->assertStringContainsString( '<option value="market_out">Leave out of German (Austria)</option><option value="market_in">Show in German (Austria)</option>', $html );

		// German has no market pages: no chip, no market actions.
		$german = $this->render( array( 'edition' => 'de' ) );
		$this->assertStringNotContainsString( 'status=market_page', $german );
		$this->assertStringNotContainsString( 'market_out', $german );
	}

	public function test_a_row_says_why_it_is_not_in_the_market_and_offers_the_step_that_fits(): void {
		$rows     = $this->fixture();
		$taken    = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_title' => 'Preise',
				'post_name'  => 'preise',
			)
		);
		$austrian = $this->post_in(
			'de-at',
			array(
				'post_type'  => 'page',
				'post_title' => 'Preise Wien',
			)
		);
		wp_update_post(
			array(
				'ID'        => $austrian,
				'post_name' => 'preise',
			)
		);
		MarketPages::forget();

		$html = $this->render( array( 'edition' => 'de-at' ) );
		$row  = function ( string $key ) use ( $html ): string {
			$this->assertSame( 1, preg_match( '/<tr data-sitechorus-row="' . $key . '".*?<\/tr>/s', $html, $found ), $key );

			return $found[0];
		};

		$left = $row( 'post:' . $rows['shipping'] );
		$this->assertStringContainsString( '<span class="sc-reason">Left out of German (Austria).</span>', $left );
		$this->assertStringContainsString( 'Show in German (Austria)', $left );

		$kind = $row( 'post:' . $rows['beans'] );
		$this->assertStringContainsString( '<span class="sc-reason">Posts are not chosen for market pages.</span>', $kind );
		$this->assertStringContainsString( '<a href="' . esc_url( NotInMarket::card() ) . '">Choose market pages', $kind );
		$this->assertStringNotContainsString( 'Show in German (Austria)', $kind );

		$address = $row( 'post:' . $taken );
		$this->assertStringContainsString( '<span class="sc-reason">&quot;Preise Wien&quot; has this address in German (Austria).</span>', $address );
		$this->assertStringContainsString( '<a href="' . esc_url( (string) get_edit_post_link( $austrian, 'raw' ) ) . '">Open &quot;Preise Wien&quot;', $address );

		$this->assertStringContainsString( '<span class="sc-reason">Categories are not chosen for market pages.</span>', $row( 'term:' . (int) get_option( 'default_category' ) ) );
		$this->assertStringNotContainsString( 'sc-reason', $row( 'post:' . $rows['imprint'] ) );
		$this->assertStringNotContainsString( 'sc-reason', $row( 'post:' . $rows['returns'] ) );

		// The admin script draws the same when a row changes.
		$this->assertSame( 1, preg_match( '/data-sitechorus-translations="([^"]*)"/', $html, $found ) );
		$templates = json_decode( html_entity_decode( $found[1], ENT_QUOTES ), true );
		$this->assertSame(
			array(
				'type'            => '{kind} are not chosen for market pages.',
				'left_out'        => 'Left out of {language}.',
				'address'         => '{title} has this address in {language}.',
				'empty'           => 'Nothing in it is shown in {language}.',
				'address_unnamed' => 'Another page has this address in {language}.',
			),
			$templates['reasons']
		);
		$this->assertSame( array( '"{title}"', 'Pages', 'Categories' ), array( $templates['title'], $templates['kinds']['post']['page'], $templates['kinds']['term']['category'] ) );
	}

	public function test_a_market_archive_links_there_and_has_no_leave_out(): void {
		$ids = $this->add_topics();
		MarketPages::forget();
		$html = $this->render( array( 'edition' => 'de-at' ) );

		$this->assertSame( 1, preg_match( '/<tr data-sitechorus-row="term:' . $ids['grinders'] . '".*?<\/tr>/s', $html, $found ) );
		$this->assertStringContainsString( '<a class="sc-chip sc-chip--info" href="http://example.org/at/topic/muehlen/">Market page', $found[0] );
		$this->assertStringNotContainsString( 'Leave out of', $found[0] );
		$this->assertStringNotContainsString( 'Adapt…', $found[0] );
		$this->assertStringContainsString( 'Translate', $found[0], 'It can still get a version of its own.' );
	}

	public function test_the_chips_count_the_rows_the_list_shows_for_the_languages_of_the_originals(): void {
		$rows = $this->fixture() + array(
			// Written only in German (Austria) and in German, linked to nothing.
			'hours' => $this->post_in(
				'de-at',
				array(
					'post_type'  => 'page',
					'post_title' => 'Öffnungszeiten',
				)
			),
			'hints' => $this->post_in( 'de', array( 'post_title' => 'Gartentipps' ) ),
		);
		// A German original with a version in German (Austria): a group without a member in the main language.
		$this->link( 'post', $this->post_in( 'de', array( 'post_title' => 'Bohnen gießen' ) ), $this->post_in( 'de-at', array( 'post_title' => 'Bohnen gießen in Wien' ) ) );

		foreach ( array( '', 'en', 'de', 'de-at', 'en,de' ) as $sources ) {
			$query  = array( 'edition' => 'de-at' ) + ( '' === $sources ? array() : array( 'source_edition' => $sources ) );
			$counts = $this->chips( $this->render( $query ) );

			$this->assertNotSame( array(), $counts );

			foreach ( $counts as $chip => $count ) {
				$listed = $this->listed( $query + ( 'all' === $chip ? array() : array( 'status' => $chip ) ) );

				$this->assertCount( $count, $listed, "The chip {$chip} with the originals in \"{$sources}\" counts the rows of its list." );
			}
		}

		// Each language of the originals has rows of its own.
		$this->assertSame(
			array( $rows['hours'] ),
			$this->listed(
				array(
					'edition'        => 'de-at',
					'source_edition' => 'de-at',
				)
			),
			'An item written only in German (Austria) shows in its own language.'
		);
		$this->assertSame(
			1,
			$this->chips(
				$this->render(
					array(
						'edition'        => 'de-at',
						'source_edition' => 'de-at',
					)
				)
			)['all']
		);
		$german = $this->chips(
			$this->render(
				array(
					'edition'        => 'de-at',
					'source_edition' => 'de',
				)
			)
		);
		$this->assertSame( 3, $german['all'], 'The German page, the German post and the German original with its version.' );
		$this->assertSame( 1, $german['market_page'], 'The German page shows as a market page.' );
		$this->assertSame( 1, $german['unknown_baseline'], 'The version linked by hand is not checked yet.' );
		$this->assertSame( 0, $german['missing'] );
	}

	/**
	 * The counts of the chips above the list, by chip.
	 *
	 * @param string $html The screen.
	 * @return array<string,int>
	 */
	private function chips( string $html ): array {
		$this->assertSame( 1, preg_match( '#<nav class="sc-chips"[^>]*>(.*?)</nav>#s', $html, $nav ) );
		preg_match_all( '#<a href="([^"]*)"[^>]*>[^<]*<b>([\d,]+)</b></a>#', $nav[1], $links, PREG_SET_ORDER );
		$counts = array();

		foreach ( $links as $link ) {
			parse_str( (string) wp_parse_url( html_entity_decode( $link[1] ), PHP_URL_QUERY ), $args );
			$counts[ is_string( $args['status'] ?? null ) ? $args['status'] : 'all' ] = (int) str_replace( ',', '', $link[2] );
		}

		return $counts;
	}

	/**
	 * The rows of the list for a query, as `kind:ID` for terms and the ID for posts.
	 *
	 * @param array<string,string> $query Query.
	 * @return list<int|string>
	 */
	private function listed( array $query ): array {
		preg_match_all( '/<tr data-sitechorus-row="(post|term):(\d+)"/', $this->render( $query ), $found, PREG_SET_ORDER );

		return array_map( static fn ( array $row ): int|string => 'post' === $row[1] ? (int) $row[2] : 'term:' . $row[2], $found );
	}

	public function test_the_market_page_filter_lists_only_market_pages(): void {
		$rows = $this->fixture();
		$html = $this->render(
			array(
				'edition' => 'de-at',
				'status'  => 'market_page',
			)
		);

		$this->assertStringContainsString( 'data-sitechorus-row="post:' . $rows['imprint'] . '"', $html );
		$this->assertStringContainsString( 'data-sitechorus-row="post:' . $rows['contact'] . '"', $html );
		$this->assertStringNotContainsString( 'data-sitechorus-row="post:' . $rows['shipping'] . '"', $html );
		$this->assertStringNotContainsString( 'data-sitechorus-row="post:' . $rows['returns'] . '"', $html );
	}

	public function test_an_empty_market_page_chip_says_what_shows_up_there(): void {
		$text = $this->text(
			$this->render(
				array(
					'edition' => 'de-at',
					'status'  => 'market_page',
				)
			)
		);

		$this->assertStringContainsString( 'German (Austria) shows no market pages.', $text );
		$this->assertStringContainsString( 'Pages and archives of the kinds chosen in Settings → Content show up here while German (Austria) has no version of its own.', $text );
	}

	public function test_leave_out_confirms_then_leaves_the_rows_out(): void {
		$rows = $this->fixture();

		$_GET   = array(
			'page'    => Screens::TRANSLATIONS,
			'edition' => 'de-at',
			'bulk'    => 'market_out',
			'rows'    => array( 'post:' . $rows['imprint'], 'post:' . $rows['contact'], 'post:' . $rows['beans'] ),
		);
		$dialog = (string) TranslationsScreen::bulk_redirect();
		$this->assertStringContainsString( 'view=market', $dialog );
		$this->assertStringContainsString( 'shown=0', $dialog );

		$confirm = $this->render(
			array(
				'view'    => 'market',
				'objects' => 'post:' . $rows['imprint'] . ',post:' . $rows['contact'] . ',post:' . $rows['beans'],
				'shown'   => '0',
				'edition' => 'de-at',
			)
		);
		$text    = $this->text( $confirm );
		$this->assertStringContainsString( 'Leave 2 items out of German (Austria)?', $text );
		$this->assertStringContainsString( 'German (Austria) stops showing them. Their addresses in German (Austria) lead to their German address.', $text );
		$this->assertStringContainsString( '1 row does not apply and is left as it is.', $text );
		$this->assertStringContainsString( 'Cancel Leave 2 out', $text );
		$this->assertStringContainsString( 'wp sitechorus market-pages leave-out ' . $rows['imprint'] . ' --edition=de-at', $text );
		$this->assertStringContainsString( 'POST /wp-json/sitechorus/v1/content/post/' . $rows['imprint'] . '/market-page {"edition":"de-at","shown":false}', $text );

		$redirect = (string) $this->submit(
			array(
				'sitechorus_action' => 'market',
				'edition'           => 'de-at',
				'shown'             => '0',
				'objects'           => 'post:' . $rows['imprint'] . ',post:' . $rows['contact'],
				'back'              => 'edition=de-at&status=market_page',
			)
		);
		$this->assertStringContainsString( 'notice=market_left', $redirect );
		$this->assertStringContainsString( 'count=2', $redirect );
		$this->assertStringContainsString( 'status=market_page', $redirect );
		$this->assertSame( array( 'de-at' ), MarketPages::marked( $rows['imprint'] ) );
		$this->assertSame( array( 'de-at' ), MarketPages::marked( $rows['contact'] ) );

		$this->assertStringContainsString(
			'Left 2 items out of German (Austria). They stay at their German address.',
			$this->text(
				$this->render(
					array(
						'edition' => 'de-at',
						'notice'  => 'market_left',
						'count'   => '2',
					)
				)
			)
		);
	}

	public function test_show_in_brings_back_everything_the_filter_lists(): void {
		$rows = $this->fixture();

		$confirm = $this->text(
			$this->render(
				array(
					'view'    => 'market',
					'all'     => 'filter',
					'shown'   => '1',
					'edition' => 'de-at',
					'status'  => 'left_untranslated',
				)
			)
		);
		$this->assertStringContainsString( 'Show 1 item in German (Austria)?', $confirm );
		$this->assertStringContainsString( 'German (Austria) shows them at its own address as market pages, until it has a version of its own.', $confirm );
		$this->assertStringContainsString( 'wp sitechorus market-pages leave-out ' . $rows['shipping'] . ' --edition=de-at --undo', $confirm );

		$redirect = (string) $this->submit(
			array(
				'sitechorus_action' => 'market',
				'edition'           => 'de-at',
				'shown'             => '1',
				'all'               => 'filter',
				'back'              => 'edition=de-at&status=left_untranslated',
			)
		);
		$this->assertStringContainsString( 'notice=market_shown', $redirect );
		$this->assertStringContainsString( 'count=1', $redirect );
		$this->assertSame( array(), MarketPages::marked( $rows['shipping'] ) );

		$this->assertStringContainsString(
			'German (Austria) shows 1 item again.',
			$this->text(
				$this->render(
					array(
						'edition' => 'de-at',
						'notice'  => 'market_shown',
						'count'   => '1',
					)
				)
			)
		);
	}

	public function test_rows_that_do_not_apply_are_left_as_they_are(): void {
		$rows = $this->fixture();

		$text = $this->text(
			$this->render(
				array(
					'view'    => 'market',
					'objects' => 'post:' . $rows['beans'] . ',post:' . $rows['returns'],
					'shown'   => '1',
					'edition' => 'de-at',
				)
			)
		);
		$this->assertStringContainsString( 'Show 0 items in German (Austria)?', $text );
		$this->assertStringContainsString( 'None of these rows is left out of German (Austria). The kinds of pages it shows change under Settings, Content.', $text );

		$text = $this->text(
			$this->render(
				array(
					'view'    => 'market',
					'objects' => 'post:' . $rows['returns'],
					'shown'   => '0',
					'edition' => 'de',
				)
			)
		);
		$this->assertStringContainsString( 'None of these rows is a market page in German.', $text );
	}
}
