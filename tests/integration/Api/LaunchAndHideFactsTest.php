<?php
/**
 * What launching and hiding a language answer, before and after.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use SiteChorus\Cli\EditionsCommand;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Security\Actor;
use SiteChorus\Switcher\Placements;
use SiteChorus\Tests\Support\ApiTestCase;

final class LaunchAndHideFactsTest extends ApiTestCase {

	public static function set_up_before_class(): void {
		parent::set_up_before_class();

		// WP-CLI's helpers, which a real command line loads itself.
		if ( ! function_exists( 'WP_CLI\Utils\get_flag_value' ) ) {
			require_once dirname( __DIR__, 3 ) . '/vendor/wp-cli/wp-cli/php/utils.php';
		}
	}

	public function set_up(): void {
		parent::set_up();

		$this->set_permalink_structure( '/%postname%/' );
		Placements::forget();
		$this->login_with_application_password( $this->admin() );
	}

	public function tear_down(): void {
		Placements::forget();

		parent::tear_down();
	}

	/**
	 * A published English post.
	 *
	 * @param string $title Title.
	 * @return int
	 */
	private function english_post( string $title ): int {
		return self::factory()->post->create(
			array(
				'post_title'   => $title,
				'post_content' => '<!-- wp:paragraph --><p>Water the tomatoes in the morning.</p><!-- /wp:paragraph -->',
				'post_status'  => 'publish',
			)
		);
	}

	/**
	 * A translation of a post, linked by hand (so Not checked yet when published).
	 *
	 * @param int    $source  Original.
	 * @param string $edition Edition.
	 * @param string $title   Title.
	 * @param string $status  Status.
	 * @return int
	 */
	private function translate( int $source, string $edition, string $title, string $status = 'publish' ): int {
		$target = EditionContext::creating_in(
			$edition,
			fn () => self::factory()->post->create(
				array(
					'post_title'  => $title,
					'post_status' => $status,
				)
			)
		);

		( new TranslationGroups() )->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $source ),
				array( 'id' => $target ),
			)
		);

		return $target;
	}

	/**
	 * A category or tag in another language, linked to a term as its translation.
	 *
	 * @param int    $source  Original term.
	 * @param string $edition Edition, added hidden first when it does not exist.
	 * @param string $name    Name.
	 * @param string $label   Language name, for a new edition.
	 */
	private function link_terms( int $source, string $edition, string $name, string $label = '' ): void {
		if ( '' !== $label && ! ( new \SiteChorus\Editions\EditionRegistry() )->has( $edition ) ) {
			$this->add_edition( $edition, $label, false );
		}

		$taxonomy = get_term( $source )->taxonomy;
		$target   = EditionContext::creating_in(
			$edition,
			fn () => self::factory()->term->create(
				array(
					'taxonomy' => $taxonomy,
					'name'     => $name,
				)
			)
		);

		( new TranslationGroups() )->link(
			Actor::system(),
			'term',
			array(
				array( 'id' => $source ),
				array( 'id' => $target ),
			)
		);
	}

	/**
	 * Check that every set of counts adds up.
	 *
	 * @param array<string,mixed> $facts Launch facts.
	 */
	private function assert_adds_up( array $facts ): void {
		$this->assertSame( $facts['total'], $facts['translated'] + $facts['draft'] + $facts['missing'] + $facts['left_untranslated'] + $facts['market_pages'] );
		$this->assertSame( $facts['posts']['total'], $facts['posts']['translated'] + $facts['posts']['draft'] + $facts['posts']['missing'] + $facts['posts']['left_untranslated'] + $facts['posts']['market_pages'] );
		$this->assertSame( $facts['terms']['total'], $facts['terms']['translated'] + $facts['terms']['missing'] + $facts['terms']['left_untranslated'] );

		foreach ( array( 'total', 'translated', 'missing', 'left_untranslated' ) as $count ) {
			$this->assertSame( $facts[ $count ], $facts['posts'][ $count ] + $facts['terms'][ $count ], $count );
		}

		$this->assertSame( $facts['draft'], $facts['posts']['draft'] );
	}

	/**
	 * Run a WP-CLI command and decode what it printed.
	 *
	 * @param callable $command The command.
	 * @return array<string,mixed>
	 */
	private function run_command( callable $command ): array {
		ob_start();

		try {
			$command();
		} finally {
			$output = (string) ob_get_clean();
		}

		$data = json_decode( $output, true );
		$this->assertIsArray( $data, $output );

		return $data;
	}

	public function test_a_launch_reports_its_facts_afterwards_with_pages_and_terms_apart(): void {
		$translated = $this->english_post( 'Watering tomatoes' );
		$kept       = $this->english_post( 'Opening hours' );
		$this->english_post( 'Sowing beans' );
		$this->add_edition( 'de', 'German', false );
		$this->translate( $translated, 'de', 'Tomaten gießen' );

		// One page stays English on purpose: neither translated nor missing.
		$this->assertSame(
			200,
			$this->api(
				'POST',
				"/content/post/{$kept}/leave-untranslated",
				array(),
				array(
					'edition' => 'de',
					'left'    => true,
				)
			)->get_status()
		);

		$preview = $this->data( $this->api( 'POST', '/editions/de/launch', array( 'dry_run' => 'true' ) ) );
		$facts   = $preview['facts'];

		$this->assertSame(
			array(
				'total'             => 3,
				'translated'        => 1,
				'draft'             => 0,
				'missing'           => 1,
				'left_untranslated' => 1,
				'market_pages'      => 0,
			),
			$facts['posts']
		);
		$this->assertSame(
			array(
				'total'             => 1,
				'translated'        => 0,
				'missing'           => 1,
				'left_untranslated' => 0,
				'market_pages'      => 0,
			),
			$facts['terms'],
			'The default category has no German version.'
		);
		$this->assertSame( 4, $facts['total'] );
		$this->assertSame( 1, $facts['translated'], 'The page left in English is not counted as translated.' );
		$this->assertSame( 2, $facts['missing'] );
		$this->assertSame( 1, $facts['left_untranslated'] );
		$this->assert_adds_up( $facts );
		$this->assertSame( 'Visitors will see 1 of 2 pages and posts in German. 1 is missing. They are left out of German pages.', $facts['sentences'][1], '"Of N" leaves out the page left in English.' );
		$this->assertSame( '1 category or tag has no German version yet, so German pages leave it out, also in menus.', $facts['sentences'][2], 'The default category has no German version, so the launch says what visitors see of it.' );

		// The Overview's setup step counts the same: everything but the page left in English.
		$steps = array_column( $this->data( $this->api( 'GET', '/status' ) )['setup']['steps'], null, 'id' );
		$this->assertStringStartsWith( '1 of 3 items is translated into German.', $steps['translate']['text'] );
		$this->assertSame( 3, $facts['total'] - $facts['left_untranslated'] );

		$response = $this->api( 'POST', '/editions/de/launch' );
		$this->assertSame( 200, $response->get_status() );

		$launched = $this->data( $response );
		$this->assertFalse( $launched['dry_run'] );
		$this->assertTrue( $launched['changed'] );
		$this->assertSame( $launched['facts']['sentences'], $launched['summary'] );
		$this->assertSame( 'German is live at example.org/de/.', $launched['summary'][0] );
		$this->assertSame( 'Visitors can see 1 of 2 pages and posts in German. 1 is missing. They are left out of German pages.', $launched['summary'][1] );
		$this->assertSame( $facts['sentences'][2], $launched['summary'][2], 'The sentence about categories and tags is the same before and after.' );
		$this->assertSame( 'Search engines are told about the German pages through language links and the sitemap.', $launched['summary'][3] );

		// The launch's answer carries the language's content policy in a sentence, before and after.
		$sentence = 'German lists show only German pages. Where a page has no German version, the switcher links the German home.';
		$this->assertSame( $sentence, $preview['edition']['content_policy_text'] );
		$this->assertSame( $sentence, $launched['before']['content_policy_text'] );
		$this->assertSame( $sentence, $launched['edition']['content_policy_text'] );
		$this->assertSame( 'The language switcher is not on your site yet. Visitors can only reach German through links.', $launched['summary'][4] );
		$this->assertSame( $facts['posts'], $launched['facts']['posts'] );
		$this->assertSame( $facts['terms'], $launched['facts']['terms'] );

		// Launching a live language changes nothing and has no facts.
		$again = $this->data( $this->api( 'POST', '/editions/de/launch' ) );
		$this->assertFalse( $again['changed'] );
		$this->assertArrayNotHasKey( 'facts', $again );
		$this->assertSame( array( 'Nothing changed.' ), $again['summary'] );
	}

	public function test_the_missing_pages_in_the_sentence_are_the_missing_pages_and_posts_only(): void {
		$published = $this->english_post( 'Watering tomatoes' );

		foreach ( array( 'Sowing beans', 'Planting garlic', 'Pruning roses' ) as $title ) {
			$this->english_post( $title );
		}

		self::factory()->category->create( array( 'name' => 'Vegetables' ) );
		$this->add_edition( 'fr', 'French', false );
		$this->translate( $published, 'fr', 'Arroser les tomates' );

		$facts = $this->data( $this->api( 'POST', '/editions/fr/launch', array( 'dry_run' => 'true' ) ) )['facts'];

		$this->assertSame( 3, $facts['posts']['missing'] );
		$this->assertSame( 2, $facts['terms']['missing'] );
		$this->assertSame( 5, $facts['missing'], 'The top level still counts pages, posts and terms together.' );
		$this->assertSame( 'Visitors will see 1 of 4 pages and posts in French. 3 are missing. They are left out of French pages.', $facts['sentences'][1] );
		$this->assertSame( '2 categories and tags have no French version yet, so French pages leave them out, also in menus.', $facts['sentences'][2], 'The categories in their own sentence.' );
		$this->assert_adds_up( $facts );
	}

	public function test_a_launch_says_what_visitors_see_of_categories_and_tags_without_a_version(): void {
		$tomatoes = $this->english_post( 'Watering tomatoes' );
		$beans    = $this->english_post( 'Sowing beans' );
		$garden   = self::factory()->category->create( array( 'name' => 'Garden' ) );
		$compost  = self::factory()->tag->create( array( 'name' => 'Compost' ) );
		$kept     = self::factory()->tag->create( array( 'name' => 'Opening hours' ) );
		$this->add_edition( 'de', 'German', false );
		$this->add_edition( 'nl', 'Dutch', false, array( 'content_policy' => 'fallback' ) );

		foreach ( array( 'de', 'nl' ) as $edition ) {
			$this->translate( $tomatoes, $edition, 'Tomaten' );
			$this->translate( $beans, $edition, 'Bohnen' );
			// A tag kept in English on purpose is never counted.
			$this->api(
				'POST',
				"/content/term/{$kept}/leave-untranslated",
				array(),
				array(
					'edition' => $edition,
					'left'    => true,
				)
			);
		}

		// Under "Leave it out": the default category, Garden and Compost, after the pages and posts.
		$hide     = '3 categories and tags have no German version yet, so German pages leave them out, also in menus.';
		$preview  = $this->data( $this->api( 'POST', '/editions/de/launch', array( 'dry_run' => 'true' ) ) );
		$launched = $this->data( $this->api( 'POST', '/editions/de/launch' ) );
		$this->assertSame( 3, $preview['facts']['terms']['missing'] );
		$this->assertSame( 1, $preview['facts']['terms']['left_untranslated'], 'The tag kept in English is not counted.' );
		$this->assertSame( 'Visitors will see 2 of 2 pages and posts in German.', $preview['facts']['sentences'][1] );
		$this->assertSame( $hide, $preview['facts']['sentences'][2] );
		$this->assertSame( 'Visitors can see 2 of 2 pages and posts in German.', $launched['summary'][1] );
		$this->assertSame( $hide, $launched['summary'][2], 'The same sentence on the real call.' );
		$this->assertSame( 'Search engines are told about the German pages through language links and the sitemap.', $launched['summary'][3] );

		// The launch's answer carries the language's content policy in a sentence, before and after.
		$sentence = 'German lists show only German pages. Where a page has no German version, the switcher links the German home.';
		$this->assertSame( $sentence, $preview['edition']['content_policy_text'] );
		$this->assertSame( $sentence, $launched['before']['content_policy_text'] );
		$this->assertSame( $sentence, $launched['edition']['content_policy_text'] );

		// Under "Show the original", one left: the singular.
		$this->link_terms( $garden, 'nl', 'Tuin' );
		$this->link_terms( $compost, 'nl', 'Komposthoop' );
		$fallback = '1 category or tag has no Dutch version yet. Dutch lists of categories and tags leave it out, and Dutch menus link to its English version instead.';
		$preview  = $this->data( $this->api( 'POST', '/editions/nl/launch', array( 'dry_run' => 'true' ) ) );
		$this->assertSame( 1, $preview['facts']['terms']['missing'] );
		$this->assertSame( $fallback, $preview['facts']['sentences'][2] );
		$launched = $this->data( $this->api( 'POST', '/editions/nl/launch' ) );
		$this->assertSame( $fallback, $launched['summary'][2] );

		$sentence = 'Dutch lists show the English page where a Dutch one is missing. Search engines are asked not to index Dutch pages that show only English content.';
		$this->assertSame( $sentence, $launched['before']['content_policy_text'] );
		$this->assertSame( $sentence, $launched['edition']['content_policy_text'] );
		$this->assertSame( 'hidden', $launched['before']['state'] );

		// With every category and tag translated, there is no such sentence.
		$this->link_terms( (int) get_option( 'default_category' ), 'fr', 'Non classé', 'French' );
		$this->link_terms( $garden, 'fr', 'Jardin' );
		$this->link_terms( $compost, 'fr', 'Le compost' );
		$this->link_terms( $kept, 'fr', 'Horaires' );
		$this->translate( $tomatoes, 'fr', 'Tomates' );
		$this->translate( $beans, 'fr', 'Haricots' );
		$facts = $this->data( $this->api( 'POST', '/editions/fr/launch', array( 'dry_run' => 'true' ) ) )['facts'];
		$this->assertSame( 0, $facts['terms']['missing'] );
		$this->assertSame( 'All 6 items are translated.', $facts['sentences'][1] );
		$this->assertSame( array(), preg_grep( '/categor/', $facts['sentences'] ) );
	}

	public function test_without_pages_or_posts_the_sentence_about_categories_follows_the_address(): void {
		$this->add_edition( 'de', 'German', false, array( 'content_policy' => 'fallback' ) );

		$sentences = $this->data( $this->api( 'POST', '/editions/de/launch', array( 'dry_run' => 'true' ) ) )['facts']['sentences'];
		$this->assertSame( 'German becomes visible at example.org/de/.', $sentences[0] );
		$this->assertSame( '1 category or tag has no German version yet. German lists of categories and tags leave it out, and German menus link to its English version instead.', $sentences[1] );
		$this->assertSame( 'No page or post is published in German yet, so visitors would only find English pages there. Publish at least one translation first, or go live anyway.', $sentences[2], 'Before the warning that nothing is visible.' );
		$this->assertStringStartsWith( 'Search engines', $sentences[3] );
	}

	public function test_a_launch_with_nothing_published_says_what_visitors_find_now(): void {
		$this->english_post( 'Watering tomatoes' );
		$this->add_edition( 'de', 'German', false );
		$this->add_edition( 'nl', 'Dutch', false, array( 'content_policy' => 'fallback' ) );

		$hidden = $this->data( $this->api( 'POST', '/editions/de/launch' ) )['summary'];
		$this->assertContains( 'Visitors find nothing in German yet: no page or post is published there. Publish a translation to change that.', $hidden );

		$fallback = $this->data( $this->api( 'POST', '/editions/nl/launch' ) )['summary'];
		$this->assertContains( 'No page or post is published in Dutch yet, so visitors find only English pages there. Publish a translation to change that.', $fallback );
		$this->assertContains( 'Visitors can see 0 of 1 page or post in Dutch. 1 is missing. They are shown in English instead, hidden from search engines.', $fallback );
	}

	public function test_hiding_says_what_it_does_with_the_number_of_public_pages(): void {
		$first  = $this->english_post( 'Watering tomatoes' );
		$second = $this->english_post( 'Sowing beans' );
		$this->english_post( 'Pruning roses' );
		$this->add_edition( 'fr', 'French' );
		$this->translate( $first, 'fr', 'Arroser les tomates' );
		$this->translate( $second, 'fr', 'Semer des haricots', 'draft' );

		$launch = $this->data( $this->api( 'POST', '/editions/fr/launch', array( 'dry_run' => 'true' ) ) );
		$this->assertFalse( $launch['changed'], 'French is live already.' );

		$preview = $this->data( $this->api( 'POST', '/editions/fr/hide', array( 'dry_run' => 'true' ) ) );

		$this->assertTrue( $preview['changed'] );
		$this->assertSame( 1, $preview['facts']['public'], 'Only the published translation becomes a 404; the draft was never public.' );
		$this->assertStringEndsWith( '/fr/', $preview['facts']['url'] );
		$this->assertSame(
			array(
				'Visitors get a 404 on French pages until you make French live again. 1 page or post is public in French now.',
				'The language switcher, the language links and the sitemap leave French out. Search engines drop the French pages over time.',
				'Your French translations stay.',
			),
			$preview['facts']['sentences']
		);
		$this->assertSame( $preview['facts']['sentences'], $preview['summary'] );

		$hidden = $this->data( $this->api( 'POST', '/editions/fr/hide' ) );
		$this->assertTrue( $hidden['changed'] );
		$this->assertSame( 'hidden', $hidden['edition']['state'] );
		$this->assertSame(
			array(
				'French is hidden. Visitors get a 404 on French pages until you make French live again.',
				'The language switcher, the language links and the sitemap leave French out. Search engines drop the French pages over time.',
				'Your French translations stay.',
			),
			$hidden['summary']
		);
		$this->assertSame( 1, $hidden['facts']['public'] );

		// The same number as the launch facts' published pages and posts.
		$relaunch = $this->data( $this->api( 'POST', '/editions/fr/launch', array( 'dry_run' => 'true' ) ) );
		$this->assertSame( $relaunch['facts']['posts']['translated'], $hidden['facts']['public'] );

		// Hiding a hidden language changes nothing and has no facts.
		$again = $this->data( $this->api( 'POST', '/editions/fr/hide' ) );
		$this->assertFalse( $again['changed'] );
		$this->assertArrayNotHasKey( 'facts', $again );
		$this->assertSame( array( 'Nothing changed.' ), $again['summary'] );
		$this->assertSame( array( 'Nothing would change.' ), $this->data( $this->api( 'POST', '/editions/fr/hide', array( 'dry_run' => 'true' ) ) )['summary'] );
	}

	public function test_wp_cli_answers_the_same_facts(): void {
		$this->english_post( 'Watering tomatoes' );
		$this->add_edition( 'de', 'German', false );

		$launch = $this->run_command( static fn () => ( new EditionsCommand() )->launch( array( 'de' ), array() ) );
		$this->assertTrue( $launch['changed'] );
		$this->assertSame( 'German is live at example.org/de/.', $launch['summary'][0] );
		$this->assertSame( 1, $launch['facts']['posts']['missing'] );

		$hide = $this->run_command( static fn () => ( new EditionsCommand() )->hide( array( 'de' ), array( 'dry-run' => true ) ) );
		$this->assertTrue( $hide['dry_run'] );
		$this->assertSame( 0, $hide['facts']['public'] );
		$this->assertSame( 'Your German translations stay.', $hide['summary'][2] );

		$unchanged = $this->run_command( static fn () => ( new EditionsCommand() )->launch( array( 'de' ), array() ) );
		$this->assertFalse( $unchanged['changed'] );
		$this->assertSame( array( 'Nothing changed.' ), $unchanged['summary'] );
	}
}
