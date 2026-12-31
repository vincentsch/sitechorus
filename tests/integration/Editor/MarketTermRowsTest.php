<?php
/**
 * Market archives on WordPress's term screens: the rows of the
 * "Translations" section and the chips of the term list.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Editor;

use SiteChorus\Admin\NotInMarket;
use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editor\EditorForms;
use SiteChorus\Editor\ListColumns;
use SiteChorus\Editor\TermScreen;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Markets\MarketTerms;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Tests\Support\MarketScreensTestCase;

/**
 * German (Austria) shows German posts and the archives of their categories.
 */
final class MarketTermRowsTest extends MarketScreensTestCase {

	public function set_up(): void {
		parent::set_up();

		// Categories get their addresses back, which setting the permalinks dropped.
		create_initial_taxonomies();
		$this->set_permalink_structure( '/%postname%/' );
		$this->choose( array( 'category' ) );
	}

	public function tear_down(): void {
		MarketTerms::forget();

		parent::tear_down();
	}

	/**
	 * Show posts and the archives of some taxonomies in German (Austria).
	 *
	 * @param list<string> $taxonomies Taxonomies.
	 */
	private function choose( array $taxonomies ): void {
		( new SettingsService() )->update(
			Actor::system(),
			array(
				'market_page_post_types' => array( 'post' ),
				'market_page_taxonomies' => $taxonomies,
			)
		);
		MarketPages::forget();
		MarketTerms::forget();
	}

	/**
	 * A category in a language, with a post in it.
	 *
	 * @param string $edition Language.
	 * @param string $name    Name.
	 * @param string $slug    Slug.
	 * @param bool   $filled  Whether a post is in it.
	 * @return int
	 */
	private function category( string $edition, string $name, string $slug, bool $filled = true ): int {
		$term = self::factory()->category->create( array( 'name' => $name ) );
		( new EditionAssignments() )->assign( Actor::system(), ObjectRef::term( $term ), $edition );
		wp_update_term( $term, 'category', array( 'slug' => $slug ) );

		if ( $filled ) {
			$post = $this->post( $name . ' post' );
			( new EditionAssignments() )->assign( Actor::system(), ObjectRef::post( $post ), $edition );
			wp_set_post_categories( $post, array( $term ) );
		}

		return $term;
	}

	/**
	 * The row of German (Austria) in a term's "Translations" section.
	 *
	 * @param int $term Term.
	 * @return string HTML.
	 */
	private function row( int $term ): string {
		MarketPages::forget();
		MarketTerms::forget();
		$html = $this->capture(
			static function () use ( $term ): void {
				TermScreen::render( get_term( $term ), 'category' );
				EditorForms::print_forms();
			}
		);

		$this->assertSame( 1, preg_match( '/<tr><th scope="row">German \(Austria\).*?<\/tr>/s', $html, $found ), $html );

		return $found[0];
	}

	public function test_an_archive_shown_in_the_market_links_there_and_can_still_get_a_version(): void {
		$term = $this->category( 'de', 'Mühlen', 'muehlen' );
		$row  = $this->row( $term );

		$this->assertStringContainsString( '<a class="sc-chip sc-chip--info" href="http://example.org/at/category/muehlen/">Market page<span class="screen-reader-text"> Mühlen</span></a>', $row );
		$this->assertStringContainsString( 'Add the German (Austria) version', $this->text( $row ) );
		$this->assertStringContainsString( 'Link an existing category…', $this->text( $row ) );
		$this->assertStringNotContainsString( 'sc-reason', $row );
	}

	public function test_an_archive_the_market_does_not_show_says_why_and_what_to_do(): void {
		$empty = $this->row( $this->category( 'de', 'Leer', 'leer', false ) );
		$this->assertStringContainsString( 'German (Austria) Not in this market Nothing in it is shown in German (Austria). Add the German (Austria) version', $this->text( $empty ) );

		$taken    = $this->category( 'de', 'Mahlgrad', 'mahlgrad' );
		$austrian = $this->category( 'de-at', 'Mahlgrad Wien', 'mahlgrad', false );
		$row      = $this->row( $taken );
		$this->assertStringContainsString( 'German (Austria) Not in this market "Mahlgrad Wien" has this address in German (Austria). Open "Mahlgrad Wien" Add the German (Austria) version', $this->text( $row ) );
		$this->assertStringContainsString( 'href="' . esc_url( (string) get_edit_term_link( $austrian ) ) . '"', $row );

		$this->choose( array() );
		$row = $this->row( $taken );
		$this->assertStringContainsString( 'German (Austria) Not in this market Categories are not chosen for market pages. Choose market pages Add the German (Austria) version', $this->text( $row ) );
		$this->assertStringContainsString( 'href="' . esc_url( NotInMarket::card() ) . '"', $row );
	}

	public function test_a_term_shown_in_the_market_can_be_linked_to_one_of_its_own(): void {
		$german   = $this->category( 'de', 'Mühlen', 'muehlen' );
		$austrian = $this->category( 'de-at', 'Kaffeemühlen', 'kaffeemuehlen', false );

		MarketPages::forget();
		MarketTerms::forget();
		$html = $this->capture( static fn () => TermScreen::render( get_term( $austrian ), 'category' ) );
		$this->assertMatchesRegularExpression( '/<option value="' . $german . '">Mühlen<\/option>/', $html );
	}

	public function test_the_term_list_marks_archives_and_reads_no_more_per_row(): void {
		global $wpdb;

		$rows = array(
			$this->category( 'de', 'Mühlen', 'muehlen' ),
			$this->category( 'de', 'Filter', 'filter' ),
			$this->category( 'de', 'Leer', 'leer', false ),
			$this->category( 'de', 'Mahlgrad', 'mahlgrad' ),
			$this->category( 'de', 'Wasser', 'wasser' ),
		);
		$this->category( 'de-at', 'Mahlgrad Wien', 'mahlgrad', false );
		$this->category( 'de-at', 'Wasser Wien', 'wasser', false );
		$english = $this->category( 'en', 'Filters', 'filters' );
		( new TranslationGroups() )->link( Actor::system(), ObjectRef::TERM, array( array( 'id' => $english ), array( 'id' => $rows[1] ) ) );

		wp_cache_flush();
		ListColumns::forget();
		MarketPages::forget();
		MarketTerms::forget();
		$listed                   = get_terms(
			array(
				'taxonomy'   => 'category',
				'include'    => $rows,
				'hide_empty' => false,
			)
		);
		$GLOBALS['wp_list_table'] = (object) array( 'items' => $listed ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Sets up the screen as WordPress does.
		$cells                    = array();
		$counts                   = array();

		foreach ( $rows as $term ) {
			$before   = $wpdb->num_queries;
			$cells[]  = TermScreen::cell( '', ListColumns::COLUMN, $term );
			$counts[] = $wpdb->num_queries - $before;
		}

		unset( $GLOBALS['wp_list_table'] );

		$this->assertMatchesRegularExpression( '/<a class="sc-mini sc-mini--info" href="http:\/\/example\.org\/at\/category\/muehlen\/" title="German \(Austria\): Market page"><span aria-hidden="true">DE-AT ◇<\/span>/', $cells[0] );
		$this->assertStringContainsString( 'href="http://example.org/at/category/filter/"', $cells[1], 'The row of a version links the archive the market shows.' );
		$this->assertStringContainsString( 'title="German (Austria): Not in this market. Nothing in it is shown in German (Austria)."', $cells[2] );
		$this->assertStringContainsString( 'title="German (Austria): Not in this market. &quot;Mahlgrad Wien&quot; has this address in German (Austria)."', $cells[3] );
		$this->assertStringContainsString( 'href="' . esc_url( admin_url( 'term.php?tag_ID=' . $rows[3] ) ) . '"', $cells[3] );
		$this->assertSame( array( 0, 0, 0 ), array( $counts[1], $counts[3], $counts[4] ), 'The first cell reads the page of rows, the first reason all of them.' );
	}
}
