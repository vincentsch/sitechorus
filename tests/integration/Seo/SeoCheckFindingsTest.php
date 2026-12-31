<?php
/**
 * What the SEO check finds.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Seo;

use SiteChorus\Content\LinkIndex;
use SiteChorus\Editions\EditionService;
use SiteChorus\Media\MediaReferences;
use SiteChorus\Media\MediaTextsService;
use SiteChorus\Media\MediaVersionsService;
use SiteChorus\Runtime\ScheduledTasks;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\Integrations\SeoPlugins;
use SiteChorus\Seo\SeoCheck;
use SiteChorus\Seo\SeoCheckFacts;
use SiteChorus\Seo\SeoCheckFindings;
use SiteChorus\Seo\SeoCheckState;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Sync\WordCounts;
use SiteChorus\Tests\Support\FieldsSeoPlugin;
use SiteChorus\Tests\Support\ImageFixtures;
use SiteChorus\Tests\Support\RequestsTestCase;

/**
 * An English site with German, live, and an SEO plugin that stores its
 * fields as meta: two pages and a category with a German version each.
 * Every test plants one problem and reads what the check says about it.
 */
final class SeoCheckFindingsTest extends RequestsTestCase {

	use ImageFixtures;

	private const DOCS = 'https://www.sitechorus.com/docs/seo-check/#';

	/**
	 * Fixture IDs.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	public function set_up(): void {
		parent::set_up();

		SeoPlugins::use( new FieldsSeoPlugin() );
		$this->add_german();

		foreach ( array(
			'about'   => array( 'About us', 'Über uns' ),
			'contact' => array( 'Contact', 'Kontakt' ),
		) as $key => [ $english, $german ] ) {
			$this->ids[ $key ]         = $this->page( 'en', $english );
			$this->ids[ $key . '_de' ] = $this->page( 'de', $german );
			$this->link( 'post', $this->ids[ $key ], $this->ids[ $key . '_de' ] );
		}

		$this->ids['garden']    = $this->term_in( 'en', 'category', array( 'name' => 'Garden' ) );
		$this->ids['garden_de'] = $this->term_in( 'de', 'category', array( 'name' => 'Garten' ) );
		$this->link( 'term', $this->ids['garden'], $this->ids['garden_de'] );
		// A post in each, so both archives list something of their own.
		$this->ids['post']    = $this->post_in(
			'en',
			array(
				'post_title'    => 'Tomatoes',
				'post_category' => array( $this->ids['garden'] ),
			)
		);
		$this->ids['post_de'] = $this->post_in(
			'de',
			array(
				'post_title'    => 'Tomaten',
				'post_category' => array( $this->ids['garden_de'] ),
			)
		);
		$this->link( 'post', $this->ids['post'], $this->ids['post_de'] );
	}

	public function tear_down(): void {
		SeoPlugins::use( null );

		parent::tear_down();
	}

	/**
	 * A published page.
	 *
	 * @param string $edition Edition.
	 * @param string $title   Title.
	 * @param string $content Content.
	 */
	private function page( string $edition, string $title, string $content = '' ): int {
		return $this->post_in(
			$edition,
			array(
				'post_type'    => 'page',
				'post_title'   => $title,
				'post_content' => $content,
			)
		);
	}

	/**
	 * Run a check with the indexes complete, and return its findings.
	 *
	 * @param ScheduledTasks|null $tasks   Scheduled tasks, running when null.
	 * @param bool                $indexes Whether to complete the link index and the image lists first.
	 * @return list<array<string,mixed>>
	 */
	private function check( ?ScheduledTasks $tasks = null, bool $indexes = true ): array {
		if ( $indexes ) {
			( new LinkIndex() )->run_to_end();

			do {
				( new WordCounts() )->run_batch();
			} while ( ( new WordCounts() )->remaining() > 0 );
		}

		$check = new SeoCheck( null, $tasks ?? new ScheduledTasks( true ) );
		$this->assertSame( SeoCheck::DONE, $check->run( Actor::command_line() ) );

		return $check->read( Actor::command_line() )['findings'];
	}

	/**
	 * The finding of a code about a language, after a check.
	 *
	 * @param list<array<string,mixed>> $findings Findings.
	 * @param string                    $code     Code.
	 * @param string|null               $edition  Language, null for the whole site.
	 * @param string|null               $source   Source, any when null.
	 * @return array<string,mixed>
	 */
	private function finding( array $findings, string $code, ?string $edition, ?string $source = null ): array {
		$found = array_values( array_filter( $findings, static fn ( array $finding ): bool => $code === $finding['code'] && $edition === $finding['edition'] && ( null === $source || $source === $finding['source'] ) ) );

		$this->assertCount( 1, $found, $code . ' is found once: ' . wp_json_encode( $findings ) );
		$this->assertSame( self::DOCS . $code, $found[0]['next_step']['docs'] );

		return $found[0];
	}

	/**
	 * Check that no finding has a code.
	 *
	 * @param list<array<string,mixed>> $findings Findings.
	 * @param string                    $code     Code.
	 */
	private function assert_no( array $findings, string $code ): void {
		$this->assertNotContains( $code, array_column( $findings, 'code' ), (string) wp_json_encode( $findings ) );
	}

	/**
	 * A finding without its items and next step.
	 *
	 * @param array<string,mixed> $finding Finding.
	 * @return array{string,string,string,int}
	 */
	private static function head( array $finding ): array {
		return array( $finding['severity'], $finding['source'], $finding['message'], $finding['count'] );
	}

	/**
	 * Objects of a finding, such as `post:12`.
	 *
	 * @param array<string,mixed> $finding Finding.
	 * @return list<string>
	 */
	private static function objects( array $finding ): array {
		return array_map( static fn ( array $item ): string => $item['kind'] . ':' . $item['id'], $finding['items'] );
	}

	public function test_a_clean_site_has_no_findings(): void {
		$this->assertSame( array(), $this->check() );
		$this->assertStringStartsWith( 'No problems found. Checked today at ', ( new SeoCheck() )->read( Actor::command_line() )['sentence'] );
	}

	public function test_a_version_the_seo_plugin_redirects_is_found(): void {
		update_post_meta( $this->ids['about_de'], '_test_seo_redirect', 'https://elsewhere.example/neu/' );

		$finding = $this->finding( $this->check(), 'alternate_redirects', 'de' );

		$this->assertSame(
			array( 'error', 'seo_plugin', '1 German page redirects elsewhere in Test SEO, but its English page lists it as its German version, so search engines miss the link back.', 1 ),
			self::head( $finding )
		);
		$this->assertSame(
			array(
				array(
					'kind'  => 'post',
					'id'    => $this->ids['about_de'],
					'type'  => 'page',
					'title' => 'Über uns',
					'url'   => get_permalink( $this->ids['about_de'] ),
				),
			),
			$finding['items']
		);
		$this->assertSame(
			array(
				'text' => 'Remove the redirect, or unlink the page from its translations.',
				'docs' => self::DOCS . 'alternate_redirects',
				'link' => array(
					'label' => 'Edit the page',
					'url'   => admin_url( 'post.php?post=' . $this->ids['about_de'] . '&action=edit' ),
				),
			),
			$finding['next_step'] + array()
		);

		// Several, with a category: the count covers all, the link opens the first.
		update_post_meta( $this->ids['contact_de'], '_test_seo_redirect', 'https://elsewhere.example/neu/' );
		update_term_meta( $this->ids['garden_de'], '_test_seo_redirect', 'https://elsewhere.example/garten/' );

		$finding = $this->finding( $this->check(), 'alternate_redirects', 'de' );

		$this->assertSame( '3 German pages redirect elsewhere in Test SEO, but their English pages list them as their German versions, so search engines miss the links back.', $finding['message'] );
		$this->assertSame( array( 'post:' . $this->ids['about_de'], 'post:' . $this->ids['contact_de'], 'term:' . $this->ids['garden_de'] ), self::objects( $finding ) );
		$this->assertSame( 'category', $finding['items'][2]['type'] );
		$this->assertSame( get_term_link( $this->ids['garden_de'] ), $finding['items'][2]['url'] );
		$this->assertSame( 'Edit the first page', $finding['next_step']['link']['label'] );
	}

	public function test_a_redirect_no_other_version_notices_is_no_finding(): void {
		// A page without another version, and one whose only other version is a draft.
		$alone = $this->page( 'de', 'Nur Deutsch' );
		update_post_meta( $alone, '_test_seo_redirect', 'https://elsewhere.example/' );
		wp_update_post(
			array(
				'ID'          => $this->ids['contact'],
				'post_status' => 'draft',
			)
		);
		update_post_meta( $this->ids['contact_de'], '_test_seo_redirect', 'https://elsewhere.example/' );

		$this->assert_no( $this->check(), 'alternate_redirects' );
	}

	public function test_a_canonical_address_of_another_page_is_found(): void {
		update_post_meta( $this->ids['about_de'], '_test_seo_canonical', get_permalink( $this->ids['about'] ) );

		$finding = $this->finding( $this->check(), 'canonical_conflict', 'de' );

		$this->assertSame(
			array( 'error', 'seo_plugin', '1 German page names another address as its canonical address in Test SEO, its English original, so search engines treat it as a copy and ignore its language links.', 1 ),
			self::head( $finding )
		);
		$this->assertSame( array( 'post:' . $this->ids['about_de'] ), self::objects( $finding ) );
		$this->assertSame( 'Remove the canonical address in each page\'s Test SEO settings.', $finding['next_step']['text'] );
		$this->assertSame( admin_url( 'post.php?post=' . $this->ids['about_de'] . '&action=edit' ), $finding['next_step']['link']['url'] );

		// The original's address without its trailing slash and the category's original are "their original" too; one of three names another page.
		update_post_meta( $this->ids['contact_de'], '_test_seo_canonical', 'https://elsewhere.example/contact/' );
		update_term_meta( $this->ids['garden_de'], '_test_seo_canonical', untrailingslashit( get_term_link( $this->ids['garden'] ) ) );

		$finding = $this->finding( $this->check(), 'canonical_conflict', 'de' );

		$this->assertSame( '3 German pages name another address as their canonical address in Test SEO, often their English original, so search engines treat them as copies and ignore their language links.', $finding['message'] );
		$this->assertSame( array( 'post:' . $this->ids['about_de'], 'post:' . $this->ids['contact_de'], 'term:' . $this->ids['garden_de'] ), self::objects( $finding ) );

		// Most of them name other pages.
		delete_post_meta( $this->ids['about_de'], '_test_seo_canonical' );
		update_post_meta( $this->ids['post_de'], '_test_seo_canonical', 'https://elsewhere.example/tomaten/' );

		$this->assertSame( '3 German pages name another address as their canonical address in Test SEO, so search engines treat them as copies and ignore their language links.', $this->finding( $this->check(), 'canonical_conflict', 'de' )['message'] );
	}

	public function test_a_canonical_address_that_is_the_pages_own_is_no_finding(): void {
		$own = get_permalink( $this->ids['about_de'] );

		foreach ( array( $own, untrailingslashit( $own ), wp_parse_url( $own, PHP_URL_PATH ) ) as $address ) {
			update_post_meta( $this->ids['about_de'], '_test_seo_canonical', $address );
			$this->assert_no( $this->check(), 'canonical_conflict' );
		}

		update_term_meta( $this->ids['garden_de'], '_test_seo_canonical', get_term_link( $this->ids['garden_de'] ) );
		$this->assert_no( $this->check(), 'canonical_conflict' );
	}

	public function test_a_pages_own_canonical_address_counts_over_https_with_www_and_in_capitals(): void {
		// The site's address says http://, as behind a proxy that serves it over HTTPS.
		$this->assertStringStartsWith( 'http://', home_url() );
		$own  = (string) get_permalink( $this->ids['about_de'] );
		$host = (string) wp_parse_url( $own, PHP_URL_HOST );

		update_post_meta( $this->ids['about_de'], '_test_seo_canonical', 'https://WWW.' . strtoupper( $host ) . wp_parse_url( $own, PHP_URL_PATH ) );
		$this->assert_no( $this->check(), 'canonical_conflict' );

		// Another page's address is still found, in that form too.
		update_post_meta( $this->ids['about_de'], '_test_seo_canonical', 'https://WWW.' . strtoupper( $host ) . wp_parse_url( (string) get_permalink( $this->ids['contact_de'] ), PHP_URL_PATH ) );
		$this->assertSame( array( 'post:' . $this->ids['about_de'] ), self::objects( $this->finding( $this->check(), 'canonical_conflict', 'de' ) ) );
	}

	public function test_a_version_kept_out_of_search_engines_is_found_while_its_original_is_in_them(): void {
		update_post_meta( $this->ids['about_de'], '_test_seo_noindex', '1' );
		update_term_meta( $this->ids['garden_de'], '_test_seo_noindex', '1' );
		// The original is out too: nothing to report.
		update_post_meta( $this->ids['contact'], '_test_seo_noindex', '1' );
		update_post_meta( $this->ids['contact_de'], '_test_seo_noindex', '1' );
		// Only the original is out: its own decision.
		update_post_meta( $this->ids['post'], '_test_seo_noindex', '1' );

		$finding = $this->finding( $this->check(), 'version_noindex', 'de' );

		$this->assertSame(
			array( 'notice', 'seo_plugin', 'Test SEO keeps 2 German pages out of search engines, while their English originals are in them, so the English pages list no German version.', 2 ),
			self::head( $finding )
		);
		$this->assertSame( array( 'post:' . $this->ids['about_de'], 'term:' . $this->ids['garden_de'] ), self::objects( $finding ) );
		$this->assertSame( 'If the page is ready, let search engines index it in Test SEO.', $finding['next_step']['text'] );
		$this->assertSame( 'Edit the first page', $finding['next_step']['link']['label'] );

		delete_term_meta( $this->ids['garden_de'], '_test_seo_noindex' );
		$this->assertSame( 'Test SEO keeps 1 German page out of search engines, while its English original is in them, so the English page lists no German version.', $this->finding( $this->check(), 'version_noindex', 'de' )['message'] );
	}

	public function test_a_version_the_plugins_general_settings_keep_out_is_found_through_its_original(): void {
		// Everything is out unless a page says otherwise; only the original does.
		SeoPlugins::use(
			new class() extends FieldsSeoPlugin {

				public function excludes_post( int $post_id ): bool {
					return '2' !== get_post_meta( $post_id, '_test_seo_noindex', true );
				}
			}
		);
		update_post_meta( $this->ids['about'], '_test_seo_noindex', '2' );

		$finding = $this->finding( $this->check(), 'version_noindex', 'de' );

		$this->assertSame( array( 'post:' . $this->ids['about_de'] ), self::objects( $finding ) );
		$this->assertSame( 1, $finding['count'] );

		// With a setting of its own, the version is found once, not twice.
		update_post_meta( $this->ids['about_de'], '_test_seo_noindex', '1' );
		$this->assertSame( 1, $this->finding( $this->check(), 'version_noindex', 'de' )['count'] );
	}

	public function test_seo_texts_still_in_the_originals_language_are_found(): void {
		update_post_meta( $this->ids['about'], '_test_seo_description', 'All about our small garden shop.' );
		update_post_meta( $this->ids['about_de'], '_test_seo_description', " All about  our small\ngarden shop. " );
		update_term_meta( $this->ids['garden'], '_test_seo_title', 'Garden tips and tools' );
		update_term_meta( $this->ids['garden_de'], '_test_seo_title', 'Garden tips and tools' );
		// Translated, empty, and too short to tell.
		update_post_meta( $this->ids['contact'], '_test_seo_title', 'How to reach us' );
		update_post_meta( $this->ids['contact_de'], '_test_seo_title', 'So erreichen Sie uns' );
		update_post_meta( $this->ids['post'], '_test_seo_title', 'Tomatoes 2026' );
		update_post_meta( $this->ids['post_de'], '_test_seo_title', 'Tomatoes 2026' );
		update_post_meta( $this->ids['post'], '_test_seo_description', 'Everything about tomatoes in a garden' );

		$finding = $this->finding( $this->check(), 'seo_text_untranslated', 'de' );

		$this->assertSame( array( 'warning', 'seo_plugin', '2 German pages have the English SEO title or description in Test SEO.', 2 ), self::head( $finding ) );
		$this->assertSame( array( 'post:' . $this->ids['about_de'], 'term:' . $this->ids['garden_de'] ), self::objects( $finding ) );
		$this->assertSame(
			array(
				'text'   => 'Translate the SEO title and description side by side, or translate the pages again.',
				'cli'    => 'sitechorus segments get ' . $this->ids['about'] . ' --edition de',
				'wp_cli' => 'wp sitechorus segments get ' . $this->ids['about'] . ' --edition=de',
				'api'    => array(
					'method' => 'GET',
					'path'   => '/content/post/' . $this->ids['about'] . '/segments?edition=de',
				),
				'docs'   => self::DOCS . 'seo_text_untranslated',
				'link'   => array(
					'label' => 'Open the first page side by side',
					'url'   => admin_url( 'admin.php?page=sitechorus-compare&kind=post&id=' . $this->ids['about'] . '&edition=de' ),
				),
			),
			array_merge( array_flip( array( 'text', 'cli', 'wp_cli', 'api', 'docs', 'link' ) ), $finding['next_step'] )
		);

		// A term has no side by side view, and the CLI reads only posts' parts.
		delete_post_meta( $this->ids['about_de'], '_test_seo_description' );
		$finding = $this->finding( $this->check(), 'seo_text_untranslated', 'de' );

		$this->assertSame( '1 German page has the English SEO title or description in Test SEO.', $finding['message'] );
		$this->assertArrayNotHasKey( 'cli', $finding['next_step'] );
		$this->assertSame( 'wp sitechorus segments get ' . $this->ids['garden'] . ' --edition=de --kind=term', $finding['next_step']['wp_cli'] );
		$this->assertSame( admin_url( 'term.php?taxonomy=category&tag_ID=' . $this->ids['garden_de'] ), $finding['next_step']['link']['url'] );
	}

	public function test_seo_texts_of_pages_unpublished_since_the_check_lead_to_the_next_page(): void {
		foreach ( array( 'about', 'contact' ) as $key ) {
			update_post_meta( $this->ids[ $key ], '_test_seo_description', 'All about our small garden shop.' );
			update_post_meta( $this->ids[ $key . '_de' ], '_test_seo_description', 'All about our small garden shop.' );
		}

		$before = $this->finding( $this->check(), 'seo_text_untranslated', 'de' );
		$this->assertSame( array( 'post:' . $this->ids['about_de'], 'post:' . $this->ids['contact_de'] ), self::objects( $before ) );
		$read = fn (): array => $this->finding( ( new SeoCheck() )->read( Actor::command_line() )['findings'], 'seo_text_untranslated', 'de' );

		wp_update_post(
			array(
				'ID'          => $this->ids['about_de'],
				'post_status' => 'draft',
			)
		);
		$after = $read();

		$this->assertSame( array( 'post:' . $this->ids['contact_de'] ), self::objects( $after ) );
		$this->assertSame( array( 2, $before['message'] ), array( $after['count'], $after['message'] ), 'As counted.' );
		$this->assertSame(
			array(
				'text'   => $before['next_step']['text'],
				'cli'    => 'sitechorus segments get ' . $this->ids['contact'] . ' --edition de',
				'wp_cli' => 'wp sitechorus segments get ' . $this->ids['contact'] . ' --edition=de',
				'api'    => array(
					'method' => 'GET',
					'path'   => '/content/post/' . $this->ids['contact'] . '/segments?edition=de',
				),
				'docs'   => self::DOCS . 'seo_text_untranslated',
				'link'   => array(
					'label' => 'Open the first page side by side',
					'url'   => admin_url( 'admin.php?page=sitechorus-compare&kind=post&id=' . $this->ids['contact'] . '&edition=de' ),
				),
			),
			$after['next_step'],
			'The step reads the next page that is left.'
		);

		wp_update_post(
			array(
				'ID'          => $this->ids['contact_de'],
				'post_status' => 'private',
			)
		);
		$none = $read();

		$this->assertSame( array( array(), 2 ), array( $none['items'], $none['count'] ) );
		$this->assertSame(
			array(
				'text' => $before['next_step']['text'],
				'docs' => self::DOCS . 'seo_text_untranslated',
			),
			$none['next_step'],
			'Without a page left, nothing points at one.'
		);
	}

	public function test_the_stored_check_keeps_its_pages_by_id_and_names_them_when_read(): void {
		foreach ( array( 'about', 'contact' ) as $key ) {
			update_post_meta( $this->ids[ $key . '_de' ], '_test_seo_canonical', 'https://elsewhere.example/' );
		}

		$read   = fn (): array => $this->finding( ( new SeoCheck() )->read( Actor::command_line() )['findings'], 'canonical_conflict', 'de' );
		$before = $this->finding( $this->check(), 'canonical_conflict', 'de' );
		$stored = static fn (): string => (string) wp_json_encode( get_option( SeoCheckState::OPTION ) );

		$this->assertSame( array( 'Über uns', 'Kontakt' ), array_column( $before['items'], 'title' ) );
		$this->assertSame( array( get_permalink( $this->ids['about_de'] ), get_permalink( $this->ids['contact_de'] ) ), array_column( $before['items'], 'url' ) );

		foreach ( array( 'Über uns', 'Kontakt', get_permalink( $this->ids['about_de'] ), get_permalink( $this->ids['contact_de'] ) ) as $text ) {
			$this->assertStringNotContainsString( (string) wp_json_encode( $text ), $stored() );
		}

		wp_update_post(
			array(
				'ID'          => $this->ids['about_de'],
				'post_title'  => 'Über uns, neu',
				'post_status' => 'draft',
			)
		);
		wp_update_post(
			array(
				'ID'         => $this->ids['contact_de'],
				'post_title' => 'Kontakt, neu',
			)
		);

		// The read names the pages as they are now; the unpublished one not at all.
		$this->assertSame( array( 'Kontakt, neu' ), array_column( $read()['items'], 'title' ) );
		$this->assertStringNotContainsString( 'Über uns', $stored() );
	}

	public function test_a_check_stored_with_titles_and_addresses_is_read_without_them(): void {
		$this->check();

		$state = get_option( SeoCheckState::OPTION );
		$this->assertIsArray( $state );
		$state['last']['findings'] = array(
			array(
				'code'      => 'canonical_conflict',
				'severity'  => 'error',
				'edition'   => 'de',
				'source'    => 'seo_plugin',
				'message'   => '1 German page names another address as its canonical address in Test SEO, so search engines treat it as a copy and ignore its language links.',
				'count'     => 1,
				'items'     => array(
					array(
						'kind'  => 'post',
						'id'    => $this->ids['about_de'],
						'type'  => 'page',
						'title' => 'A title from before',
						'url'   => 'http://example.org/an-address-from-before/',
					),
				),
				'next_step' => array(
					'text' => 'Remove the canonical address in each page\'s Test SEO settings.',
					'docs' => self::DOCS . 'canonical_conflict',
				),
			),
		);
		update_option( SeoCheckState::OPTION, $state, false );

		$items = $this->finding( ( new SeoCheck() )->read( Actor::command_line() )['findings'], 'canonical_conflict', 'de' )['items'];

		$this->assertSame(
			array(
				array(
					'kind'  => 'post',
					'id'    => $this->ids['about_de'],
					'type'  => 'page',
					'title' => 'Über uns',
					'url'   => get_permalink( $this->ids['about_de'] ),
				),
			),
			$items
		);
	}

	public function test_a_page_unpublished_before_the_check_ends_is_not_named(): void {
		$facts = new SeoCheckFacts();
		$facts->count( SeoCheckFindings::CANONICAL_CONFLICT, 'de', 2, array( 'post:' . $this->ids['about_de'], 'post:' . $this->ids['contact_de'] ) );
		wp_update_post(
			array(
				'ID'          => $this->ids['about_de'],
				'post_status' => 'pending',
			)
		);

		$finding = ( new SeoCheckFindings( null, new ScheduledTasks( true ) ) )->of( $facts )[0];

		$this->assertSame( array( 'post:' . $this->ids['contact_de'] ), self::objects( $finding ) );
		$this->assertSame( 2, $finding['count'] );
		$this->assertSame( admin_url( 'post.php?post=' . $this->ids['contact_de'] . '&action=edit' ), $finding['next_step']['link']['url'] );
	}

	public function test_the_seo_plugins_variables_are_no_words(): void {
		foreach ( array( '{{title}} {{separator}} {{sitename}} {{page}}', '{{title}} - Garden shop' ) as $template ) {
			update_post_meta( $this->ids['about'], '_test_seo_title', $template );
			update_post_meta( $this->ids['about_de'], '_test_seo_title', $template );
			$this->assert_no( $this->check(), 'seo_text_untranslated' );
		}

		update_post_meta( $this->ids['about'], '_test_seo_title', '{{title}} - Our little garden shop' );
		update_post_meta( $this->ids['about_de'], '_test_seo_title', '{{title}} - Our little garden shop' );
		$this->assertSame( 1, $this->finding( $this->check(), 'seo_text_untranslated', 'de' )['count'] );
	}

	public function test_seo_texts_agree_between_variants_of_one_language_and_are_read_in_hidden_ones(): void {
		$this->add_edition(
			'en-gb',
			'English (UK)',
			true,
			array(
				'language' => 'en-GB',
				'locale'   => 'en_GB',
			)
		);
		$this->add_hidden_french();
		update_post_meta( $this->ids['about'], '_test_seo_title', 'All about our shop' );

		foreach ( array( 'en-gb', 'fr' ) as $edition ) {
			$version = $this->page( $edition, 'About ' . $edition );
			update_post_meta( $version, '_test_seo_title', 'All about our shop' );
			$this->link( 'post', $this->ids['about'], $version );
			$this->ids[ $edition ] = $version;
		}

		$findings = $this->check();

		$this->assertSame( array( 'fr' ), array_column( array_filter( $findings, static fn ( array $finding ): bool => 'seo_text_untranslated' === $finding['code'] ), 'edition' ) );
		$this->assertSame( array( 'post:' . $this->ids['fr'] ), self::objects( $this->finding( $findings, 'seo_text_untranslated', 'fr' ) ) );
	}

	public function test_a_site_search_engines_may_not_index_is_found(): void {
		update_option( 'blog_public', '0' );
		// Nothing about single pages while no page has language links at all.
		update_post_meta( $this->ids['about_de'], '_test_seo_redirect', 'https://elsewhere.example/' );

		$findings = $this->check();
		$finding  = $this->finding( $findings, 'site_not_public', null );

		$this->assertSame( array( 'error', 'wordpress', 'Search engines are asked not to index this site, so language links are off.', 0 ), self::head( $finding ) );
		$this->assertSame( array(), $finding['items'] );
		$this->assertSame( 'Open the reading settings', $finding['next_step']['link']['label'] );
		$this->assertSame( admin_url( 'options-reading.php' ), $finding['next_step']['link']['url'] );
		$this->assert_no( $findings, 'alternate_redirects' );
	}

	public function test_x_default_left_out_or_in_a_hidden_language_is_found(): void {
		$store = new SettingsStore();
		$store->save( $store->get()->with_x_default( 'none' ) );

		$finding = $this->finding( $this->check(), 'x_default_missing', null );

		$this->assertSame( array( 'notice', 'settings', 'No language is set as the default for search engines (x-default).', 0 ), self::head( $finding ) );
		$this->assertSame( array(), $finding['items'] );
		$this->assertSame(
			array(
				'method' => 'PATCH',
				'path'   => '/settings',
			),
			$finding['next_step']['api']
		);
		$this->assertSame( admin_url( 'admin.php?page=sitechorus-settings&tab=addresses' ), $finding['next_step']['link']['url'] );

		$this->add_hidden_french();
		$store->save( $store->get()->with_x_default( 'fr' ) );
		$findings = $this->check();
		$finding  = $this->finding( $findings, 'x_default_hidden', 'fr' );

		$this->assertSame( array( 'warning', 'settings', 'French is hidden. Pages get no x-default link until French goes live.', 0 ), self::head( $finding ) );
		$this->assertSame( array(), $finding['items'] );
		$this->assertSame( admin_url( 'admin.php?page=sitechorus-settings&tab=addresses' ), $finding['next_step']['link']['url'] );
		$this->assert_no( $findings, 'x_default_missing' );

		( new EditionService() )->launch( Actor::system(), 'fr' );
		$this->assert_no( $this->check(), 'x_default_hidden' );
	}

	public function test_a_hidden_language_is_found(): void {
		$this->add_hidden_french();

		$finding = $this->finding( $this->check(), 'edition_hidden', 'fr' );

		$this->assertSame( array( 'notice', 'languages', 'French is hidden, so search engines see none of its pages yet.', 0 ), self::head( $finding ) );
		$this->assertSame( array(), $finding['items'] );
		$this->assertSame(
			array(
				'text'   => 'Go live when French is ready.',
				'cli'    => 'sitechorus editions launch fr',
				'wp_cli' => 'wp sitechorus editions launch fr',
				'api'    => array(
					'method' => 'POST',
					'path'   => '/editions/fr/launch',
				),
				'docs'   => self::DOCS . 'edition_hidden',
				'link'   => array(
					'label' => 'Go live',
					'url'   => admin_url( 'admin.php?page=sitechorus-languages&view=launch&edition=fr' ),
				),
			),
			array_merge( array_flip( array( 'text', 'cli', 'wp_cli', 'api', 'docs', 'link' ) ), $finding['next_step'] )
		);
	}

	public function test_links_into_a_hidden_language_name_the_pages_that_hold_them(): void {
		$this->add_hidden_french();
		$french = $this->page( 'fr', 'Le jardin' );
		$target = '<p><a href="' . get_permalink( $french ) . '">Le jardin</a></p>';

		$this->ids['linking']    = $this->page( 'en', 'Links to French', $target );
		$this->ids['linking_de'] = $this->page( 'de', 'Links ins Französische', $target . $target );
		// A draft and the language's own page do not count.
		$this->post_in(
			'de',
			array(
				'post_status'  => 'draft',
				'post_content' => $target,
			)
		);
		$this->page( 'fr', 'Au jardin', $target );

		$finding = $this->finding( $this->check(), 'hidden_language_linked', 'fr' );

		$this->assertSame( array( 'warning', 'link_index', '2 published pages link to French pages, but French is hidden, so visitors and search engines get an error there.', 2 ), self::head( $finding ) );
		$this->assertEqualsCanonicalizing( array( 'post:' . $this->ids['linking'], 'post:' . $this->ids['linking_de'] ), self::objects( $finding ) );
		$this->assertSame( 'Make French live, or change the links.', $finding['next_step']['text'] );
		$this->assertSame( 'sitechorus editions launch fr', $finding['next_step']['cli'] );
		$this->assertSame( admin_url( 'admin.php?page=sitechorus-languages&view=launch&edition=fr' ), $finding['next_step']['link']['url'] );

		// Once the French page has a German version, German visitors get that one.
		$german = $this->page( 'de', 'Der Garten' );
		$this->link( 'post', $french, $german );
		$this->assertSame( array( 'post:' . $this->ids['linking'] ), self::objects( $this->finding( $this->check(), 'hidden_language_linked', 'fr' ) ) );
	}

	public function test_links_to_another_language_name_the_pages_that_hold_them(): void {
		$only    = $this->page( 'en', 'Only English' );
		$english = get_permalink( $only );
		$mapped  = get_permalink( $this->ids['about'] );
		$holds   = $this->page( 'de', 'Zwei Links', '<p><a href="' . $english . '">a</a> <a href="' . $english . '?b=1">b</a> <a href="' . $mapped . '">c</a></p>' );
		$holds_2 = $this->page( 'de', 'Ein Link', '<p><a href="' . $english . '">a</a></p>' );
		$this->page( 'de', 'Kein solcher Link', '<p><a href="' . $mapped . '">c</a></p>' );

		$finding = $this->finding( $this->check(), 'links_other_language', 'de' );

		$this->assertSame( 'warning', $finding['severity'] );
		$this->assertSame( 'link_index', $finding['source'] );
		$this->assertMatchesRegularExpression( '/^\d of \d links on German pages lead to pages without a version in German\.$/', $finding['message'] );
		$this->assertSame( 2, $finding['count'] );
		$this->assertSame( array( 'post:' . $holds, 'post:' . $holds_2 ), self::objects( $finding ) );
		$this->assertSame( 'Translate the pages they lead to, or change the links.', $finding['next_step']['text'] );
		$this->assertSame( 'sitechorus seo links --edition de', $finding['next_step']['cli'] );
		$this->assertSame( 'wp sitechorus seo links --edition=de', $finding['next_step']['wp_cli'] );
		$this->assertSame(
			array(
				'method' => 'GET',
				'path'   => '/seo/links?edition=de',
			),
			$finding['next_step']['api']
		);
		$this->assertArrayNotHasKey( 'link', $finding['next_step'] );
	}

	public function test_images_without_an_alt_text_or_a_version_are_found(): void {
		$this->add_hidden_french();

		$alt   = $this->image_with_sizes( 'beans', 600, 400, array( 'alt' => 'Beans' ) );
		$chart = $this->image_with_sizes( 'chart', 600, 400, array( 'alt' => 'Chart' ) );
		( new MediaTextsService() )->update( Actor::system(), $chart, 'de', array( 'alt' => 'Diagramm' ) );
		( new MediaVersionsService() )->set( Actor::system(), $chart, 'fr', $this->image_with_sizes( 'graphique', 600, 400 ) );

		// The background count sees the featured image; the other one is in the list as the report reads it.
		set_post_thumbnail( $this->ids['about_de'], $alt );
		$this->check();
		MediaReferences::store( $this->ids['about_de'], array( $alt, $chart ) );

		$findings = $this->check( null, false );
		$missing  = $this->finding( $findings, 'images_alt_missing', 'de' );

		$this->assertSame( array( 'notice', 'image_lists', '1 image on German pages has no German alt text.', 1 ), self::head( $missing ) );
		$this->assertSame(
			array(
				array(
					'kind'  => 'media',
					'id'    => $alt,
					'type'  => 'attachment',
					'title' => get_post( $alt )->post_title,
					'url'   => wp_get_attachment_url( $alt ),
				),
			),
			$missing['items']
		);
		$this->assertSame( 'sitechorus seo images --edition de', $missing['next_step']['cli'] );
		$this->assertSame( 'Translate the image texts', $missing['next_step']['link']['label'] );
		$this->assertStringContainsString( 'media=missing', $missing['next_step']['link']['url'] );
		$this->assertStringContainsString( 'editions=de', $missing['next_step']['link']['url'] );

		$version = $this->finding( $findings, 'images_version_missing', 'de' );

		$this->assertSame( array( 'notice', 'image_lists', '1 image on German pages has a version in French, but not in German.', 1 ), self::head( $version ) );
		$this->assertSame( array( 'media:' . $chart ), self::objects( $version ) );
		$this->assertSame( 'sitechorus seo images --edition de', $version['next_step']['cli'] );
		$this->assertSame( admin_url( 'post.php?post=' . $chart . '&action=edit' ), $version['next_step']['link']['url'] );
	}

	public function test_reading_a_finding_about_many_images_costs_no_query_more_than_about_one(): void {
		global $wpdb;

		$images = array();

		foreach ( array( 'one', 'two', 'three', 'four', 'five' ) as $name ) {
			$images[] = $this->image_with_sizes( $name, 60, 40 );
		}

		$read = static function ( array $ids ) use ( $wpdb ): array {
			$stored = array(
				'code'      => SeoCheckFindings::IMAGES_ALT_MISSING,
				'severity'  => 'notice',
				'edition'   => 'de',
				'source'    => 'image_lists',
				'message'   => 'Images on German pages have no German alt text.',
				'count'     => count( $ids ),
				'items'     => array_map(
					static fn ( int $id ): array => array(
						'kind' => 'media',
						'id'   => $id,
					),
					$ids
				),
				'next_step' => array(
					'text' => 'Translate the image texts.',
					'docs' => self::DOCS . 'images_alt_missing',
				),
			);

			wp_cache_flush();
			$before = $wpdb->num_queries;
			$items  = SeoCheckFindings::current( array( $stored ) )[0]['items'];

			return array( $wpdb->num_queries - $before, array_column( $items, 'url' ) );
		};

		list( $one, $first ) = $read( array_slice( $images, 0, 1 ) );
		list( $five, $all )  = $read( $images );

		// Each image's address comes from its meta, which loads for all of them at once.
		$this->assertSame( array_map( 'wp_get_attachment_url', $images ), $all );
		$this->assertSame( array( $all[0] ), $first );
		$this->assertSame( $one, $five );
	}

	public function test_titles_several_pages_share_are_found(): void {
		wp_update_post(
			array(
				'ID'         => $this->ids['contact_de'],
				'post_title' => 'Über uns',
			)
		);

		$finding = $this->finding( $this->check(), 'titles_shared', 'de' );

		$this->assertSame(
			array( 'warning', 'titles', '1 title is used by more than one published German page (2 pages). Its pages come from English originals with different titles.', 1 ),
			self::head( $finding )
		);
		$this->assertSame( array( 'post:' . $this->ids['about_de'], 'post:' . $this->ids['contact_de'] ), self::objects( $finding ) );
		$this->assertSame( 'Give each page its own title.', $finding['next_step']['text'] );
		$this->assertSame( 'sitechorus seo titles --edition de', $finding['next_step']['cli'] );
	}

	public function test_batches_of_any_size_find_the_same_and_read_no_more_than_a_batch(): void {
		$this->add_hidden_french();

		$french = '<a href="' . get_permalink( $this->page( 'fr', 'Le jardin' ) ) . '">a</a> ';
		$only   = '<a href="' . get_permalink( $this->page( 'en', 'Only English' ) ) . '">b</a> ';
		$mapped = '<a href="' . get_permalink( $this->ids['about'] ) . '">c</a> ';
		$images = array();

		foreach ( array( 'beans', 'chart', 'peas', 'shed', 'tools' ) as $name ) {
			$images[ $name ] = $this->image_with_sizes( $name, 60, 40, array( 'alt' => $name ) );
		}

		( new MediaTextsService() )->update( Actor::system(), $images['peas'], 'de', array( 'alt' => 'Erbsen' ) );
		( new MediaVersionsService() )->set( Actor::system(), $images['chart'], 'fr', $this->image_with_sizes( 'graphique', 60, 40 ) );
		( new MediaVersionsService() )->set( Actor::system(), $images['tools'], 'fr', $this->image_with_sizes( 'outils', 60, 40 ) );

		// Pages with links and images, pages without any, and images that several pages show.
		$lists = array();

		foreach ( array(
			array( $mapped, array( 'chart' ) ),
			array( $only . $only . $french, array( 'beans', 'tools' ) ),
			array( '', array() ),
			array( $mapped . $french, array( 'beans', 'peas' ) ),
			array( $mapped, array( 'shed' ) ),
			array( $only . $mapped, array( 'beans' ) ),
			array( $french, array( 'tools', 'shed' ) ),
		) as $number => [ $links, $shown ] ) {
			$page           = $this->page( 'de', 'Seite ' . $number, '<p>' . $links . '</p>' );
			$lists[ $page ] = array_map( static fn ( string $name ): int => $images[ $name ], $shown );

			// The second and the fifth page share a title.
			if ( 1 === $number % 3 ) {
				wp_update_post(
					array(
						'ID'         => $page,
						'post_title' => 'Gleicher Titel',
					)
				);
			}
		}

		// Completes the indexes; the lists are then stored as the report reads them.
		$this->check();

		foreach ( $lists as $page => $shown ) {
			MediaReferences::store( $page, $shown );
		}

		[ $findings, $read ] = $this->check_in_batches_of( 200 );

		$this->assertSame(
			array(
				array( 'links_other_language', 4 ),
				array( 'titles_shared', 1 ),
				array( 'hidden_language_linked', 3 ),
				array( 'images_alt_missing', 4 ),
				array( 'images_version_missing', 2 ),
				array( 'edition_hidden', 0 ),
			),
			array_map( static fn ( array $finding ): array => array( $finding['code'], $finding['count'] ), $findings )
		);
		$this->assertSame( '5 of 9 links on German pages lead to pages without a version in German.', $findings[0]['message'] );
		$this->assertGreaterThanOrEqual( 7, $read, 'One batch reads all of them.' );

		foreach ( array( 1, 2 ) as $batch ) {
			$this->assertSame( array( $findings, $batch ), $this->check_in_batches_of( $batch ) );
		}
	}

	/**
	 * Run a check that looks at so many pages, terms or images together.
	 *
	 * @param int $batch How many.
	 * @return array{list<array<string,mixed>>,int} Its findings, and the most pages one query read from the link index or the image lists.
	 */
	private function check_in_batches_of( int $batch ): array {
		global $wpdb;

		$most  = 0;
		$probe = static function ( string $query ) use ( &$most, $wpdb ): string {
			// When a query starts, the one before it is still the last one.
			if ( 1 === preg_match( "/^\s*SELECT.+'(" . LinkIndex::META . '|' . MediaReferences::META . ")'/s", (string) $wpdb->last_query ) ) {
				$most = max( $most, (int) $wpdb->num_rows );
			}

			return $query;
		};

		add_filter( 'query', $probe );

		try {
			$this->assertSame( SeoCheck::DONE, ( new SeoCheck( null, new ScheduledTasks( true ), null, null, $batch ) )->run( Actor::command_line() ) );
		} finally {
			remove_filter( 'query', $probe );
		}

		return array( ( new SeoCheck() )->read( Actor::command_line() )['findings'], $most );
	}

	public function test_an_index_still_being_built_is_found_once_each(): void {
		$this->check();
		$this->assert_no( $this->check(), 'index_building' );

		update_option( LinkIndex::STATE_OPTION, 'backfill', false );
		update_option( WordCounts::STATE_OPTION, 'pending', false );
		delete_post_meta( $this->ids['about'], MediaReferences::META );
		delete_post_meta( $this->ids['about'], WordCounts::META );

		$findings = $this->check( null, false );
		$links    = $this->finding( $findings, 'index_building', null, 'link_index' );

		$this->assertSame( array( 'notice', 'link_index', 'SiteChorus has not read the links of your pages yet, so the link findings are not complete.', 0 ), self::head( $links ) );
		$this->assertSame( array(), $links['items'] );
		$this->assertSame( 'Check again when it is done.', $links['next_step']['text'] );
		$this->assertSame( 'wp sitechorus seo check --again', $links['next_step']['wp_cli'] );
		$this->assertSame(
			array(
				'method' => 'POST',
				'path'   => '/seo/check',
			),
			$links['next_step']['api']
		);

		$left   = ( new WordCounts() )->remaining();
		$images = $this->finding( $findings, 'index_building', null, 'image_lists' );

		$this->assertGreaterThan( 0, $left );
		$this->assertSame( array( 'notice', 'image_lists', 1 === $left ? 'SiteChorus is still reading the images of 1 page, so the image findings are not complete yet.' : "SiteChorus is still reading the images of {$left} pages, so the image findings are not complete yet.", 0 ), self::head( $images ) );

		// The first batch marked the posts: now there is a number.
		update_option( LinkIndex::STATE_OPTION, 'pending', false );
		update_post_meta( $this->ids['about'], LinkIndex::PENDING_META, '1' );
		update_post_meta( $this->ids['contact'], LinkIndex::PENDING_META, '1' );
		$this->assertSame( 'SiteChorus is still reading the links of 2 pages, so the link findings are not complete yet.', $this->finding( $this->check( null, false ), 'index_building', null, 'link_index' )['message'] );

		// While scheduled tasks are off, waiting does not help.
		$links = $this->finding( $this->check( new ScheduledTasks( false, array( time() - DAY_IN_SECONDS ) ), false ), 'index_building', null, 'link_index' );
		$this->assertSame( 'Turn scheduled tasks on, or add a server cron job.', $links['next_step']['text'] );
		$this->assertSame( 'https://www.sitechorus.com/docs/scheduled-tasks/', $links['next_step']['link']['url'] );
	}

	public function test_scheduled_tasks_that_do_not_run_are_found(): void {
		$finding = $this->finding( $this->check( new ScheduledTasks( false, array( time() - DAY_IN_SECONDS ) ) ), 'scheduled_tasks_off', null );

		$this->assertSame( array( 'warning', 'scheduled_tasks', ScheduledTasks::stalled_sentence(), 0 ), self::head( $finding ) );
		$this->assertSame( array(), $finding['items'] );
		$this->assertSame(
			array(
				'label' => 'How to add a server cron job',
				'url'   => 'https://www.sitechorus.com/docs/scheduled-tasks/',
			),
			$finding['next_step']['link']
		);
	}

	public function test_without_an_seo_plugin_the_other_findings_remain(): void {
		update_post_meta( $this->ids['about_de'], '_test_seo_redirect', 'https://elsewhere.example/' );
		update_post_meta( $this->ids['about_de'], '_test_seo_canonical', 'https://elsewhere.example/' );
		$this->add_hidden_french();
		SeoPlugins::use( null );

		$this->assertSame( array( 'edition_hidden' ), array_column( $this->check(), 'code' ) );
	}

	public function test_findings_are_ordered_and_every_code_has_the_shape_readers_know(): void {
		$this->add_hidden_french();
		$this->add_edition( 'nl', 'Dutch' );
		$store = new SettingsStore();
		$store->save( $store->get()->with_x_default( 'fr' ) );
		update_post_meta( $this->ids['about_de'], '_test_seo_redirect', 'https://elsewhere.example/' );
		update_post_meta( $this->ids['contact_de'], '_test_seo_canonical', 'https://elsewhere.example/' );
		update_post_meta( $this->ids['post'], '_test_seo_redirect', 'https://elsewhere.example/' );
		$this->page( 'de', 'Links', '<p><a href="' . get_permalink( $this->page( 'fr', 'Le jardin' ) ) . '">x</a></p>' );

		$findings = $this->check( new ScheduledTasks( false, array( time() - DAY_IN_SECONDS ) ) );

		$this->assertSame(
			array(
				array( 'error', 'en', 'alternate_redirects' ),
				array( 'error', 'de', 'alternate_redirects' ),
				array( 'error', 'de', 'canonical_conflict' ),
				array( 'warning', null, 'scheduled_tasks_off' ),
				array( 'warning', 'de', 'links_other_language' ),
				array( 'warning', 'fr', 'hidden_language_linked' ),
				array( 'warning', 'fr', 'x_default_hidden' ),
				array( 'notice', 'fr', 'edition_hidden' ),
			),
			array_map( static fn ( array $finding ): array => array( $finding['severity'], $finding['edition'], $finding['code'] ), $findings )
		);

		foreach ( $findings as $finding ) {
			$this->assertSame( array( 'code', 'severity', 'edition', 'source', 'message', 'count', 'items', 'next_step' ), array_keys( $finding ) );
			$this->assertNotSame( '', $finding['message'] );
			$this->assertNotSame( '', $finding['next_step']['text'] );
			$this->assertSame( SeoCheckFindings::CODES[ $finding['code'] ], array( $finding['severity'], $finding['source'] ) );
		}
	}

	public function test_a_finding_counts_every_page_and_names_the_first_twenty(): void {
		for ( $number = 1; $number <= 23; $number++ ) {
			$english = $this->page( 'en', 'Page ' . $number );
			$german  = $this->page( 'de', 'Seite ' . $number );
			$this->link( 'post', $english, $german );
			update_post_meta( $german, '_test_seo_redirect', 'https://elsewhere.example/' );
			$pages[] = 'post:' . $german;
		}

		$finding = $this->finding( $this->check(), 'alternate_redirects', 'de' );

		$this->assertSame( 23, $finding['count'] );
		$this->assertStringStartsWith( '23 German pages redirect elsewhere', $finding['message'] );
		$this->assertSame( array_slice( $pages, 0, 20 ), self::objects( $finding ) );
	}
}
