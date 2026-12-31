<?php
/**
 * Front-end safety gates: locale, cookies, outgoing HTTP and query count.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Routing;

use SiteChorus\Tests\Support\HttpRecorder;
use SiteChorus\Tests\Support\RequestsTestCase;

final class FrontEndSafetyTest extends RequestsTestCase {

	/**
	 * Cookie hooks that fired.
	 *
	 * @var list<string>
	 */
	private array $cookie_hooks = array();

	private int $de_post;

	public function set_up(): void {
		parent::set_up();
		$this->add_german();
		$this->add_hidden_french();
		HttpRecorder::reset();

		$en_category = $this->term_in( 'en', 'category', array( 'name' => 'Baking' ) );
		$de_category = $this->term_in( 'de', 'category', array( 'name' => 'Backen' ) );
		$de_tag      = $this->term_in( 'de', 'post_tag', array( 'name' => 'Brot' ) );
		$this->link( 'term', $en_category, $de_category );

		$en_post       = $this->post_in(
			'en',
			array(
				'post_name'     => 'rye-bread',
				'post_category' => array( $en_category ),
			)
		);
		$this->de_post = $this->post_in(
			'de',
			array(
				'post_name'     => 'roggenbrot',
				'post_category' => array( $de_category ),
				'tags_input'    => array( $de_tag ),
			)
		);
		$this->link( 'post', $en_post, $this->de_post );
		$this->post_in(
			'de',
			array(
				'post_name'     => 'pflaumenkuchen',
				'post_category' => array( $de_category ),
				'post_date'     => '2026-01-01 10:00:00',
			)
		);
		$this->post_in( 'fr', array( 'post_name' => 'pain' ) );

		$home       = $this->post_in(
			'en',
			array(
				'post_type' => 'page',
				'post_name' => 'home',
			)
		);
		$startseite = $this->post_in(
			'de',
			array(
				'post_type' => 'page',
				'post_name' => 'startseite',
			)
		);
		$this->link( 'post', $home, $startseite );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $home );

		foreach ( array( 'set_auth_cookie', 'set_logged_in_cookie', 'clear_auth_cookie', 'set_comment_cookies' ) as $hook ) {
			add_action(
				$hook,
				function () use ( $hook ): void {
					$this->cookie_hooks[] = $hook;
				}
			);
		}
	}

	/**
	 * Render what a typical theme prints on a single post.
	 */
	private function render_page(): string {
		ob_start();
		echo '<html ' . get_language_attributes() . '>';
		wp_head();

		while ( have_posts() ) {
			the_post();
			the_title();
			the_permalink();
			echo get_the_category_list( ', ' );
			echo get_the_tag_list();
			previous_post_link();
			next_post_link();
		}

		wp_list_categories();
		wp_get_archives();
		get_search_form();
		echo esc_url( home_url( '/' ) );
		wp_footer();

		return (string) ob_get_clean();
	}

	public function test_the_locale_and_document_language_follow_the_request_edition(): void {
		$this->add_edition(
			'ar',
			'Arabic',
			true,
			array(
				'locale'    => 'ar',
				'direction' => 'rtl',
			)
		);

		$this->visit( 'http://example.org/de/roggenbrot/' );
		$this->assertSame( 'de_DE', determine_locale() );
		$this->assertSame( 'dir="ltr" lang="de"', get_language_attributes() );
		$this->assertSame( 'dir="ltr" xml:lang="de"', get_language_attributes( 'xhtml' ) );

		load_default_textdomain( determine_locale() );
		try {
			// phpcs:ignore WordPress.WP.I18n -- WordPress's own string, to check that its German translation file loaded.
			$this->assertSame( 'Jetzt %s aktualisieren', __( 'Update %s now' ) );
		} finally {
			unload_textdomain( 'default' );
		}

		$this->visit( 'http://example.org/ar/' );
		$this->assertSame( 'ar', determine_locale() );
		$this->assertSame( 'dir="rtl" lang="ar"', get_language_attributes() );

		$this->visit( 'http://example.org/' );
		$this->assertSame( 'en_US', determine_locale() );
		$this->assertSame( 'dir="ltr" lang="en"', get_language_attributes() );
	}

	public function test_the_admin_keeps_the_users_language(): void {
		$user = self::factory()->user->create(
			array(
				'role'   => 'administrator',
				'locale' => 'es_ES',
			)
		);
		wp_set_current_user( $user );
		$this->visit( 'http://example.org/de/' );
		set_current_screen( 'dashboard' );

		try {
			$this->assertSame( 'es_ES', determine_locale() );
		} finally {
			set_current_screen( 'front' );
		}
	}

	public function test_anonymous_responses_set_no_cookie(): void {
		// With output started, any cookie WordPress or SiteChorus tried to set
		// would raise a warning, and warnings fail the suite.
		$this->assertTrue( headers_sent() );

		foreach ( array( 'http://example.org/', 'http://example.org/de/', 'http://example.org/de/roggenbrot/', 'http://example.org/roggenbrot/', 'http://example.org/fr/', 'http://example.org/?edition=de' ) as $url ) {
			$this->request( $url );
			$this->render_page();
		}

		$this->assertSame( array(), $this->cookie_hooks );
		$this->assertSame( array(), $_COOKIE );
	}

	public function test_front_end_requests_make_no_external_requests(): void {
		foreach ( array( 'http://example.org/de/', 'http://example.org/de/roggenbrot/', 'http://example.org/roggenbrot/', 'http://example.org/fr/', 'http://example.org/de/feed/' ) as $url ) {
			$this->request( $url );
			$this->render_page();
		}

		$this->assertSame( array(), HttpRecorder::urls() );
	}

	public function test_query_count_of_a_typical_page(): void {
		$counts = array();

		foreach ( array( 'cold', 'warm' ) as $cache ) {
			$queries = array();
			$record  = static function ( $sql ) use ( &$queries ) {
				// WordPress loads its autoloaded options on the first option read
				// of every request, whoever reads first; that query is not extra.
				if ( str_contains( (string) $sql, 'autoload IN' ) ) {
					return $sql;
				}

				$caller = wp_debug_backtrace_summary( null, 0, false ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions -- Attributes queries to their caller.

				foreach ( $caller as $frame ) {
					if ( str_starts_with( $frame, 'SiteChorus\\' ) && ! str_starts_with( $frame, 'SiteChorus\\Tests\\' ) ) {
						$queries[] = $frame . ': ' . $sql;
						break;
					}
				}

				return $sql;
			};

			add_filter( 'query', $record );
			$this->request( 'http://example.org/de/roggenbrot/', 'cold' === $cache );
			$html = $this->render_page();
			remove_filter( 'query', $record );

			$this->assertStringContainsString( 'http://example.org/de/category/', $html );
			$counts[ $cache ] = $queries;
		}

		// The recorded numbers are the starting point for the benchmark gate.
		// Budget (architecture.md): at most two extra queries on a warm object
		// cache and four without one.
		$this->assertLessThanOrEqual( 2, count( $counts['warm'] ), implode( "\n", $counts['warm'] ) );
		$this->assertLessThanOrEqual( 4, count( $counts['cold'] ), implode( "\n", $counts['cold'] ) );
		fwrite( STDERR, sprintf( "\nSiteChorus queries on a typical single post page: %d cold, %d warm.\n", count( $counts['cold'] ), count( $counts['warm'] ) ) );
	}
}
