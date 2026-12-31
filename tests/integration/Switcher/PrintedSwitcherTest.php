<?php
/**
 * A language switcher the theme or a plugin prints from PHP counts as placed.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Switcher;

use SiteChorus\Compat\Polylang\Layer as PolylangLayer;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\PageRun;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Security\Actor;
use SiteChorus\Switcher\PlacementService;
use SiteChorus\Switcher\Placements;
use SiteChorus\Tests\Support\ApiTestCase;
use WP_REST_Request;

/**
 * A site in English with a hidden German, whose theme (the fixture
 * `tests/fixtures/switcher-theme`) prints the switcher in its header with
 * `sitechorus_switcher()`, so nothing about it is stored. Pages that ask for
 * the switcher leave the `seen` record, which the setup checklist, the
 * launch facts and `GET /switcher/placements` count as placed.
 */
final class PrintedSwitcherTest extends ApiTestCase {

	private int $admin;

	/**
	 * Writes of the record so far.
	 *
	 * @var int
	 */
	private int $writes = 0;

	public function set_up(): void {
		parent::set_up();

		$this->set_permalink_structure( '/%postname%/' );
		$this->add_edition( 'de', 'German', false, array( 'native_name' => 'Deutsch' ) );
		$this->admin  = $this->admin();
		$this->writes = 0;
		delete_option( Placements::SEEN );
		Placements::forget();
		Placements::forget_note();

		add_action( 'added_option', array( $this, 'count_write' ), 10, 1 );
		add_action( 'updated_option', array( $this, 'count_write' ), 10, 1 );
	}

	public function tear_down(): void {
		delete_option( Placements::SEEN );
		Placements::forget();
		Placements::forget_note();
		set_current_screen( 'front' );
		$_SERVER['HTTP_HOST'] = WP_TESTS_DOMAIN;
		CurrentRequest::detect( WP_TESTS_DOMAIN, '/' );
		$this->set_permalink_structure( '' );

		parent::tear_down();
	}

	/**
	 * Count a write of the record.
	 *
	 * @param mixed $option Option name.
	 */
	public function count_write( $option ): void {
		if ( Placements::SEEN === $option ) {
			++$this->writes;
		}
	}

	public function test_a_theme_that_prints_the_switcher_places_it_without_storing_it(): void {
		$post = self::factory()->post->create(
			array(
				'post_title' => 'Harbor walk',
				'post_name'  => 'harbor-walk',
			)
		);

		// An editor, who sees the hidden German, opens a page: the theme's header prints the switcher.
		wp_set_current_user( $this->admin );
		$this->visit_page( (string) get_permalink( $post ) );
		$header = $this->theme_header();

		$this->assertStringContainsString( 'sitechorus-switcher--dropdown', $header );
		$this->assertSame( 1, $this->writes );

		$answer = $this->data( $this->api( 'GET', '/switcher/placements' ) );

		$this->assertSame( array(), $answer['found'], 'Nothing about the switcher is stored, so nothing is found.' );
		$this->assertSame( 'template_function', $answer['seen']['how'] );
		$this->assertSame( 'http://example.org/harbor-walk/', $answer['seen']['url'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $answer['seen']['at'] );
		$this->assertTrue( $answer['placed'] );
		$this->assertSame(
			array( 'Your theme or a plugin shows the switcher. SiteChorus last saw it on example.org/harbor-walk/ on ' . wp_date( (string) get_option( 'date_format' ) ) . '.' ),
			$answer['sentences'],
			'The sentence replaces the one that says the switcher is not on the site yet.'
		);
		$this->assertSame( $answer['seen'], ( new PlacementService() )->report( Actor::command_line() )['seen'], '`wp sitechorus switcher list` answers the same.' );

		// The setup checklist's switcher step is done; nothing stored could be changed, so it has no action.
		$step = $this->switcher_step();

		$this->assertTrue( $step['done'] );
		$this->assertSame( 'On your site.', $step['text'] );
		$this->assertNull( $step['action'] );
		$this->assertNull( $step['secondary'] );

		// The launch facts of the hidden German count the switcher as placed.
		$facts = $this->data( $this->api( 'POST', '/editions/de/launch', array( 'dry_run' => 'true' ) ) )['facts'];

		$this->assertTrue( $facts['switcher_placed'] );

		foreach ( $facts['sentences'] as $sentence ) {
			$this->assertStringNotContainsString( 'switcher', $sentence );
		}
	}

	public function test_a_page_counts_while_the_switcher_shows_the_visitor_nothing(): void {
		// German is hidden, so a visitor sees English only and the switcher prints nothing.
		$this->visit_page( home_url( '/' ) );

		$this->assertSame( '', sitechorus_switcher() );
		$this->assertSame( 1, $this->writes );

		$seen = ( new Placements() )->seen();

		$this->assertNotNull( $seen );
		$this->assertSame( 'template_function', $seen['how'] );
		$this->assertSame( 'http://example.org/', $seen['url'] );
		$this->assertTrue( ( new Placements() )->placed() );
	}

	public function test_every_way_to_ask_for_the_switcher_counts(): void {
		$ways = array(
			'shortcode' => static fn (): string => do_shortcode( '[sitechorus_switcher]' ),
			'block'     => static fn (): string => do_blocks( '<!-- wp:sitechorus/switcher /-->' ),
		);

		if ( PolylangLayer::is_active() ) {
			// A theme that builds its own switcher from Polylang's raw entries has placed one too.
			$ways['polylang'] = static fn (): mixed => pll_the_languages( array( 'raw' => 1 ) );
		}

		foreach ( $ways as $how => $ask ) {
			delete_option( Placements::SEEN );
			$this->visit_page( home_url( '/' ) );
			$ask();

			$this->assertSame( $how, ( new Placements() )->seen()['how'] ?? null, $how );
		}

		$this->assertTrue( PolylangLayer::is_active(), 'The Polylang layer defines pll_the_languages() while Polylang is not active.' );
	}

	public function test_feeds_embeds_rest_the_admin_cron_and_background_work_never_count(): void {
		$post = self::factory()->post->create( array( 'post_name' => 'harbor-walk' ) );
		wp_set_current_user( $this->admin );

		// The block editor's preview renders the block in a REST request.
		$request = new WP_REST_Request( 'GET', '/wp/v2/block-renderer/sitechorus/switcher' );
		$request->set_query_params( array( 'context' => 'edit' ) );
		$response = $this->server->dispatch( $request );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		$this->visit_page( home_url( '/feed/' ) );
		$this->assertTrue( is_feed() );
		do_shortcode( '[sitechorus_switcher]' );

		$this->visit_page( get_permalink( $post ) . 'embed/' );
		$this->assertTrue( is_embed() );
		sitechorus_switcher();

		// A page served inside another request, as the API's reports and the background work do.
		PageRun::serve( home_url( '/' ), true, static fn (): string => sitechorus_switcher() );

		$this->visit_page( home_url( '/' ) );
		RequestContext::in_background( static fn () => sitechorus_switcher() );

		add_filter( 'wp_doing_cron', '__return_true' );
		sitechorus_switcher();
		remove_filter( 'wp_doing_cron', '__return_true' );

		set_current_screen( 'dashboard' );
		sitechorus_switcher();
		do_shortcode( '[sitechorus_switcher]' );
		set_current_screen( 'front' );

		$this->assertSame( 0, $this->writes );
		$this->assertFalse( get_option( Placements::SEEN ) );

		// The same page as a front-end page counts.
		$this->visit_page( home_url( '/' ) );
		sitechorus_switcher();
		$this->assertSame( 1, $this->writes );
	}

	public function test_the_record_is_written_at_most_once_a_day(): void {
		$this->visit_page( home_url( '/' ) );
		sitechorus_switcher();
		do_shortcode( '[sitechorus_switcher]' );
		do_blocks( '<!-- wp:sitechorus/switcher /-->' );

		$this->assertSame( 1, $this->writes, 'A page that asks several times writes once.' );
		$this->assertSame( 'template_function', get_option( Placements::SEEN )['how'], 'The first way the page asked is kept.' );

		// The next page the same day writes nothing.
		$this->visit_page( home_url( '/?s=harbor' ) );
		do_shortcode( '[sitechorus_switcher]' );
		$this->assertSame( 1, $this->writes );

		// A day later, the first page that asks writes the record again.
		$stored       = get_option( Placements::SEEN );
		$stored['at'] = gmdate( 'Y-m-d\TH:i:s\Z', time() - DAY_IN_SECONDS - 60 );
		update_option( Placements::SEEN, $stored );
		$this->writes = 0;

		$this->visit_page( home_url( '/?s=harbor' ) );
		do_shortcode( '[sitechorus_switcher]' );
		sitechorus_switcher();

		$this->assertSame( 1, $this->writes );
		$this->assertSame( 'shortcode', get_option( Placements::SEEN )['how'] );
		$this->assertSame( 'http://example.org/', get_option( Placements::SEEN )['url'], 'The query string a visitor typed is never kept.' );
		$this->assertSame( get_stylesheet(), get_option( Placements::SEEN )['theme'] );
		$this->assertArrayHasKey( Placements::SEEN, wp_load_alloptions(), 'Front-end pages read the record with the autoloaded options, without a query of its own.' );
	}

	public function test_the_record_keeps_no_address_a_visitor_typed(): void {
		// A search in WordPress's own address form, and an address that answers 404, name the home of the page's language.
		$this->visit_page( home_url( '/search/jane.doe@example.com/' ) );
		sitechorus_switcher();
		$this->assertSame( 'http://example.org/', get_option( Placements::SEEN )['url'] );

		delete_option( Placements::SEEN );
		$this->visit_page( home_url( '/wp-config.php.bak/' ) );
		$this->assertTrue( is_404() );
		sitechorus_switcher();
		$this->assertSame( 'http://example.org/', get_option( Placements::SEEN )['url'] );

		// A page of the site keeps its own address.
		delete_option( Placements::SEEN );
		$post = self::factory()->post->create( array( 'post_title' => 'Harbor walk' ) );
		$this->visit_page( (string) get_permalink( $post ) );
		sitechorus_switcher();
		$this->assertSame( get_permalink( $post ), get_option( Placements::SEEN )['url'] );
	}

	public function test_a_record_of_another_theme_or_older_than_thirty_days_does_not_count(): void {
		wp_set_current_user( $this->admin );
		$placements = new Placements();

		$this->store_record( get_stylesheet(), 29 * DAY_IN_SECONDS );
		$this->assertNotNull( $placements->seen() );

		$this->store_record( get_stylesheet(), 31 * DAY_IN_SECONDS );
		$this->assertNull( $placements->seen() );
		$this->assertFalse( $placements->placed() );

		$this->store_record( 'another-theme', HOUR_IN_SECONDS );
		$this->assertNull( $placements->seen() );

		// Switching the theme makes a fresh record stale at once.
		$this->store_record( get_stylesheet(), HOUR_IN_SECONDS );
		$this->assertNotNull( $placements->seen() );
		add_filter( 'stylesheet', array( $this, 'another_theme' ) );

		$answer = $this->data( $this->api( 'GET', '/switcher/placements' ) );

		$this->assertNull( $answer['seen'] );
		$this->assertFalse( $answer['placed'] );
		$this->assertSame( array( 'The switcher is not on the site yet, so visitors can reach other languages only through links.' ), $answer['sentences'] );
		$this->assertFalse( $this->switcher_step()['done'] );

		// The next page that asks writes the record for the new theme.
		$this->visit_page( home_url( '/' ) );
		sitechorus_switcher();
		$this->assertSame( 'another-theme', get_option( Placements::SEEN )['theme'] );
		$this->assertNotNull( $placements->seen() );
	}

	public function test_the_sentence_follows_the_switchers_that_are_stored(): void {
		$post = self::factory()->post->create(
			array(
				'post_title'   => 'Languages',
				'post_content' => '[sitechorus_switcher]',
			)
		);
		Placements::forget();
		$this->visit_page( home_url( '/' ) );
		sitechorus_switcher();
		wp_set_current_user( $this->admin );

		$answer = $this->data( $this->api( 'GET', '/switcher/placements' ) );

		$this->assertSame(
			array(
				array(
					'kind' => 'shortcode',
					'post' => $post,
				),
			),
			$answer['found'],
			'`found` lists only what is stored, so nothing is listed twice.'
		);
		$this->assertSame( 'template_function', $answer['seen']['how'] );
		$this->assertSame(
			array(
				'The switcher is in the content of "Languages", so it shows on that page.',
				'Your theme or a plugin shows the switcher. SiteChorus last saw it on example.org/ on ' . wp_date( (string) get_option( 'date_format' ) ) . '.',
			),
			$answer['sentences']
		);

		// What is stored keeps its own text and "Change".
		$step = $this->switcher_step();

		$this->assertSame( 'On your site.', $step['text'] );
		$this->assertSame( 'Change', $step['action']['label'] ?? null );
	}

	/**
	 * Another theme's stylesheet, as if the site had switched themes.
	 *
	 * @return string
	 */
	public function another_theme(): string {
		return 'another-theme';
	}

	/**
	 * Make a front-end request for an address: detection, parsing and the
	 * main query.
	 *
	 * @param string $url Address of the site.
	 */
	private function visit_page( string $url ): void {
		$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
		$query = wp_parse_url( $url, PHP_URL_QUERY );

		$_SERVER['HTTP_HOST'] = WP_TESTS_DOMAIN;
		CurrentRequest::detect( WP_TESTS_DOMAIN, ( '' === $path ? '/' : $path ) . ( is_string( $query ) ? '?' . $query : '' ) );
		$this->go_to( $url );
	}

	/**
	 * What the fixture theme's header prints on the current page.
	 *
	 * @return string
	 */
	private function theme_header(): string {
		ob_start();
		load_template( dirname( __DIR__, 2 ) . '/fixtures/switcher-theme/header.php', false );

		return (string) ob_get_clean();
	}

	/**
	 * The setup checklist's switcher step, as an administrator reads it.
	 *
	 * @return array<string,mixed>
	 */
	private function switcher_step(): array {
		wp_set_current_user( $this->admin );
		$status = $this->data( $this->api( 'GET', '/status' ) );
		$this->assertIsArray( $status['setup'] );

		foreach ( $status['setup']['steps'] as $step ) {
			if ( 'switcher' === $step['id'] ) {
				return $step;
			}
		}

		$this->fail( 'The checklist has no switcher step.' );
	}

	/**
	 * Store a record as a page would have left it.
	 *
	 * @param string $theme The theme's stylesheet.
	 * @param int    $age   Seconds since it was written.
	 */
	private function store_record( string $theme, int $age ): void {
		update_option(
			Placements::SEEN,
			array(
				'theme' => $theme,
				'how'   => 'template_function',
				'url'   => 'http://example.org/',
				'at'    => gmdate( 'Y-m-d\TH:i:s\Z', time() - $age ),
			),
			true
		);
	}
}
