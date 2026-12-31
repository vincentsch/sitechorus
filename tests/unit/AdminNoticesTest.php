<?php
/**
 * Every `notice=` value the Overview and Languages screens redirect with
 * has a sentence on the screen it lands on, so no change ends in silence.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class AdminNoticesTest extends TestCase {

	/**
	 * The values the Overview's own forms redirect with, to the Overview.
	 */
	private const OVERVIEW_REDIRECTS = array( 'by_hand', 'dismissed', 'nothing_to_dismiss', 'offer_dismissed', 'place_myself', 'placed_header', 'placed_menu' );

	/**
	 * The values the Languages screen redirects with.
	 */
	private const LANGUAGES_REDIRECTS = array( 'added', 'added_files_failed', 'saved', 'launched', 'hidden', 'reordered', 'removed_deleted', 'removed_moved', 'installed', 'install_failed', 'offer_dismissed', 'nothing_to_dismiss', 'market_removed' );

	/**
	 * The Languages values that land on the Overview when the person came
	 * from there: adding a language, going live and installing language
	 * files.
	 */
	private const LANGUAGES_TO_OVERVIEW = array( 'added', 'added_files_failed', 'launched', 'installed', 'install_failed' );

	public function test_the_lists_are_every_value_the_screens_redirect_with(): void {
		$this->assertEqualsCanonicalizing( self::OVERVIEW_REDIRECTS, self::redirected( 'OverviewScreen' ) );
		$this->assertEqualsCanonicalizing( self::LANGUAGES_REDIRECTS, self::redirected( 'LanguagesScreen' ) );
		$this->assertSame( array(), array_diff( self::LANGUAGES_TO_OVERVIEW, self::LANGUAGES_REDIRECTS ) );
	}

	public function test_the_languages_screen_explains_every_value(): void {
		$this->assertSame( array(), array_diff( self::LANGUAGES_REDIRECTS, self::explained( 'LanguagesScreen' ) ) );
	}

	public function test_the_overview_explains_every_value_that_lands_on_it(): void {
		$this->assertSame( array(), array_diff( array_merge( self::OVERVIEW_REDIRECTS, self::LANGUAGES_TO_OVERVIEW ), self::explained( 'OverviewScreen' ) ) );
	}

	public function test_languages_sends_people_back_to_the_overview_only_for_the_listed_values(): void {
		$source = self::source( 'LanguagesScreen' );

		// Each `case` of the form handler that may return to the Overview.
		preg_match_all( "/case '([a-z_]+)':(?:(?!case '|default:).)*?\\\$overview \\? Screens::OVERVIEW/s", $source, $matches );
		$this->assertEqualsCanonicalizing( array( 'add', 'launch', 'install_files' ), $matches[1] );
	}

	/**
	 * The `notice` values a screen redirects with: the literal of each
	 * `'notice' => …`, both branches of a choice, and what a `$notice`
	 * variable is set to.
	 *
	 * @param string $screen Class name in `src/Admin`.
	 * @return list<string>
	 */
	private static function redirected( string $screen ): array {
		$source      = self::source( $screen );
		$expressions = array();

		preg_match_all( "/'notice'\s*=>\s*([^,\n]+)[,)]/", $source, $matches );
		$expressions = array_merge( $expressions, $matches[1] );
		preg_match_all( '/\$notice\s*=\s*([^;]+);/', $source, $matches );
		$expressions = array_merge( $expressions, $matches[1] );

		$values = array();

		foreach ( $expressions as $expression ) {
			// In a choice, only the branches are values; the condition may hold other literals.
			$branches = str_contains( $expression, '?' ) ? substr( $expression, (int) strpos( $expression, '?' ) + 1 ) : $expression;

			preg_match_all( "/'([a-z_]+)'/", $branches, $literals );
			$values = array_merge( $values, $literals[1] );
		}

		return array_values( array_unique( $values ) );
	}

	/**
	 * The `notice` values a screen has a sentence for: the keys of its
	 * `Ui::result_notice()` list.
	 *
	 * @param string $screen Class name in `src/Admin`.
	 * @return list<string>
	 */
	private static function explained( string $screen ): array {
		preg_match_all( "/'([a-z_]+)'\s*=>\s*array\(\s*'(?:success|warning|error|info)'/", self::source( $screen ), $matches );

		return array_values( array_unique( $matches[1] ) );
	}

	/**
	 * A screen's source.
	 *
	 * @param string $screen Class name in `src/Admin`.
	 * @return string
	 */
	private static function source( string $screen ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Admin/' . $screen . '.php' );
	}
}
