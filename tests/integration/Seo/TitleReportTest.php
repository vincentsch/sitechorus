<?php
/**
 * `GET /seo/titles`, `wp sitechorus seo titles`, the report behind them and
 * the Overview's lines about shared titles.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Seo;

use SiteChorus\Admin\OverviewScreen;
use SiteChorus\Admin\Screens;
use SiteChorus\Api\Cursor;
use SiteChorus\Api\SeoController;
use SiteChorus\Cli\SeoCommand;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Seo\SeoCheck;
use SiteChorus\Seo\SeoCheckState;
use SiteChorus\Seo\TitleReport;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Tests\Support\ApiTestCase;
use WP_CLI;
use WP_CLI\Loggers\Execution;

final class TitleReportTest extends ApiTestCase {

	/**
	 * Fixture IDs.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	private int $admin;

	public static function set_up_before_class(): void {
		parent::set_up_before_class();

		// WP-CLI's helpers, which a real command line loads itself.
		if ( ! function_exists( 'WP_CLI\Utils\get_flag_value' ) ) {
			require_once dirname( __DIR__, 3 ) . '/vendor/wp-cli/wp-cli/php/utils.php';
		}
	}

	public function set_up(): void {
		parent::set_up();

		global $wpdb;

		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'fr', 'French', false );
		$this->admin = $this->admin();

		// English originals. The two contact pages differ only in case and a leading space.
		$this->ids['contact']       = $this->post( 'en', 'Contact', 'publish', 'page' );
		$this->ids['contact_lower'] = $this->post( 'en', 'contact', 'publish', 'page' );
		$wpdb->update( $wpdb->posts, array( 'post_title' => ' contact' ), array( 'ID' => $this->ids['contact_lower'] ) );
		clean_post_cache( $this->ids['contact_lower'] );
		$this->ids['garden'] = $this->post( 'en', 'Garden tips' );
		$this->ids['tips']   = $this->post( 'en', 'Tips for the garden' );
		// A main-language post without an index row still counts for English.
		$this->ids['unindexed'] = $this->post( 'en', 'Garden tips' );
		$wpdb->delete(
			( new IndexTable() )->name(),
			array(
				'object_type' => 'post',
				'object_id'   => $this->ids['unindexed'],
			)
		);
		// Neither drafts nor site parts count.
		$this->post( 'en', 'Tips for the garden', 'draft' );
		$this->post( 'en', 'Contact', 'publish', 'wp_block' );

		// German: one title from two originals with different titles, one from two originals that share theirs.
		$this->ids['garden_de']        = $this->translation( $this->ids['garden'], 'de', 'Gartentipps' );
		$this->ids['tips_de']          = $this->translation( $this->ids['tips'], 'de', 'Gartentipps' );
		$this->ids['contact_de']       = $this->translation( $this->ids['contact'], 'de', 'Kontakt' );
		$this->ids['contact_lower_de'] = $this->translation( $this->ids['contact_lower'], 'de', 'Kontakt' );
		// A post written in German has no original.
		$this->ids['own_de'] = $this->post( 'de', 'kontakt', 'publish', 'page' );
		$this->post( 'de', 'Gartentipps', 'draft' );

		// French, a hidden language: its titles stay in French.
		$this->ids['garden_fr']  = $this->translation( $this->ids['garden'], 'fr', 'Conseils de jardinage' );
		$this->ids['tips_fr']    = $this->translation( $this->ids['tips'], 'fr', 'Conseils de jardinage' );
		$this->ids['contact_fr'] = $this->translation( $this->ids['contact'], 'fr', 'Gartentipps' );
	}

	/**
	 * A post written in a language.
	 *
	 * @param string $edition Edition.
	 * @param string $title   Title.
	 * @param string $status  Status.
	 * @param string $type    Post type.
	 * @return int
	 */
	private function post( string $edition, string $title, string $status = 'publish', string $type = 'post' ): int {
		$create = static fn (): int => self::factory()->post->create(
			array(
				'post_title'  => $title,
				'post_status' => $status,
				'post_type'   => $type,
			)
		);

		return 'en' === $edition ? $create() : (int) EditionContext::creating_in( $edition, $create );
	}

	/**
	 * A published translation of an original.
	 *
	 * @param int    $original Original's post ID.
	 * @param string $edition  Edition of the translation.
	 * @param string $title    Title of the translation.
	 * @return int
	 */
	private function translation( int $original, string $edition, string $title ): int {
		$translation = $this->post( $edition, $title, 'publish', (string) get_post_type( $original ) );

		( new TranslationGroups() )->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $original ),
				array(
					'id'      => $translation,
					'edition' => $edition,
				),
			)
		);

		return $translation;
	}

	/**
	 * A page of the answer, as the report gives it.
	 *
	 * @param string $key      Fixture key.
	 * @param string $title    Title.
	 * @param string $type     Post type.
	 * @param string $original Fixture key of the original, '' for none.
	 * @param string $original_title Title of the original.
	 * @return array<string,mixed>
	 */
	private function page( string $key, string $title, string $type, string $original = '', string $original_title = '' ): array {
		return array(
			'id'       => $this->ids[ $key ],
			'type'     => $type,
			'title'    => $title,
			'url'      => (string) get_permalink( $this->ids[ $key ] ),
			'original' => '' === $original ? null : array(
				'id'    => $this->ids[ $original ],
				'title' => $original_title,
			),
		);
	}

	public function test_translations_that_share_a_title_from_originals_with_different_titles_lost_a_difference(): void {
		$this->login_with_application_password( $this->admin );

		$report = $this->data( $this->api( 'GET', '/seo/titles', array( 'edition' => 'de' ) ) );

		$this->assertSame( 'de', $report['edition'] );
		$this->assertSame( 2, $report['titles'] );
		$this->assertSame( 5, $report['pages'] );
		$this->assertSame( '2 titles are each used by more than one published German page (5 pages). For 1 of them, the pages come from English originals with different titles.', $report['sentence'] );
		$this->assertSame(
			array(
				array(
					'title'            => 'Gartentipps',
					'originals_differ' => true,
					'pages'            => array(
						$this->page( 'garden_de', 'Gartentipps', 'post', 'garden', 'Garden tips' ),
						$this->page( 'tips_de', 'Gartentipps', 'post', 'tips', 'Tips for the garden' ),
					),
				),
				array(
					'title'            => 'Kontakt',
					'originals_differ' => false,
					'pages'            => array(
						$this->page( 'contact_de', 'Kontakt', 'page', 'contact', 'Contact' ),
						$this->page( 'contact_lower_de', 'Kontakt', 'page', 'contact_lower', 'contact' ),
						$this->page( 'own_de', 'kontakt', 'page' ),
					),
				),
			),
			$report['items']
		);
		$this->assertNull( $report['next_cursor'] );
	}

	public function test_originals_that_share_a_title_and_their_translations_do_not_differ(): void {
		$english = ( new TitleReport() )->for_edition( Actor::system(), 'en' );
		$german  = ( new TitleReport() )->for_edition( Actor::system(), 'de' );
		$contact = array_values( array_filter( $german['items'], static fn ( array $item ): bool => 'Kontakt' === $item['title'] ) );

		$this->assertSame( 'Contact', $english['items'][0]['title'] );
		$this->assertFalse( $english['items'][0]['originals_differ'], 'The originals have no originals of their own.' );
		$this->assertSame( array( null, null ), array_column( $english['items'][0]['pages'], 'original' ) );
		$this->assertFalse( $contact[0]['originals_differ'], '"Contact" and " contact" are one title, compared as the titles are.' );
	}

	public function test_titles_that_differ_only_in_case_or_spaces_are_one_title(): void {
		$english = ( new TitleReport() )->for_edition( Actor::system(), 'en' );

		$this->assertSame( array( 'Contact', 'Garden tips' ), array_column( $english['items'], 'title' ) );
		$this->assertSame( array( $this->ids['contact'], $this->ids['contact_lower'] ), array_column( $english['items'][0]['pages'], 'id' ) );
		$this->assertSame( array( 'Contact', 'contact' ), array_column( $english['items'][0]['pages'], 'title' ), 'Each page keeps its own title.' );
	}

	public function test_a_main_language_post_without_an_index_row_counts_for_the_main_language(): void {
		$english = ( new TitleReport() )->for_edition( Actor::system(), 'en' );

		$this->assertSame( 2, $english['titles'] );
		$this->assertSame( 4, $english['pages'] );
		$this->assertSame( array( $this->ids['garden'], $this->ids['unindexed'] ), array_column( $english['items'][1]['pages'], 'id' ) );
		$this->assertSame( '2 titles are each used by more than one published English page (4 pages).', $english['sentence'], 'The main language leaves the originals out.' );
	}

	public function test_drafts_site_parts_and_other_languages_are_left_out(): void {
		$english = ( new TitleReport() )->for_edition( Actor::system(), 'en' );
		$german  = ( new TitleReport() )->for_edition( Actor::system(), 'de' );
		$french  = ( new TitleReport() )->for_edition( Actor::system(), 'fr' );

		$this->assertNotContains( 'Tips for the garden', array_column( $english['items'], 'title' ), 'A draft shares no title.' );
		$this->assertCount( 2, $english['items'][0]['pages'], 'The reusable block named "Contact" is a site part.' );
		$this->assertCount( 2, $german['items'][0]['pages'], 'Neither the German draft nor the French "Gartentipps" counts.' );
		$this->assertSame( array( 'Conseils de jardinage' ), array_column( $french['items'], 'title' ) );
		$this->assertSame( '1 title is used by more than one published French page (2 pages). Its pages come from English originals with different titles.', $french['sentence'] );
	}

	public function test_hidden_and_unknown_languages(): void {
		$this->login_with_application_password( $this->admin );

		$french = $this->data( $this->api( 'GET', '/seo/titles', array( 'edition' => 'fr' ) ) );
		$this->assertSame( 1, $french['titles'], 'People who may translate see the hidden language.' );

		$this->assert_error( $this->api( 'GET', '/seo/titles', array( 'edition' => 'it' ) ), 404, 'sitechorus_edition_not_found' );

		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->login_with_application_password( $author );
		$this->assert_error( $this->api( 'GET', '/seo/titles', array( 'edition' => 'fr' ) ), 403, 'sitechorus_forbidden' );
		$this->assert_error( $this->api( 'GET', '/seo/titles', array( 'edition' => 'de' ) ), 403, 'sitechorus_forbidden' );
	}

	public function test_the_cursor_holds_the_last_title_of_a_page(): void {
		$this->login_with_application_password( $this->admin );

		$first = $this->data(
			$this->api(
				'GET',
				'/seo/titles',
				array(
					'edition' => 'de',
					'limit'   => 1,
				)
			)
		);
		$this->assertSame( array( 'Gartentipps' ), array_column( $first['items'], 'title' ) );
		$this->assertIsString( $first['next_cursor'] );
		$this->assertSame( array( 'title' => 'Gartentipps' ), Cursor::decode( $first['next_cursor'], SeoController::TITLES_CURSOR, array( 'title' ) ) );
		$this->assertSame( 2, $first['titles'], 'The counts cover every title.' );
		$this->assertSame( 5, $first['pages'] );

		// A title added before the cursor's does not move the next page.
		$this->post( 'de', 'Ablage' );
		$this->post( 'de', 'Ablage' );

		$second = $this->data(
			$this->api(
				'GET',
				'/seo/titles',
				array(
					'edition' => 'de',
					'limit'   => 1,
					'cursor'  => $first['next_cursor'],
				)
			)
		);
		$this->assertSame( array( 'Kontakt' ), array_column( $second['items'], 'title' ) );
		$this->assertCount( 3, $second['items'][0]['pages'] );
		$this->assertNull( $second['next_cursor'] );
		$this->assertSame( 3, $second['titles'] );

		foreach ( array( 'not-a-cursor', Cursor::encode( SeoController::IMAGES_CURSOR, array( 'id' => 5 ) ), Cursor::encode( SeoController::TITLES_CURSOR, array( 'title' => '' ) ) ) as $cursor ) {
			$this->assert_error(
				$this->api(
					'GET',
					'/seo/titles',
					array(
						'edition' => 'de',
						'cursor'  => $cursor,
					)
				),
				400,
				'sitechorus_invalid_cursor'
			);
		}
	}

	public function test_a_language_without_shared_titles_says_so(): void {
		$this->add_edition( 'it', 'Italian' );

		$report = ( new TitleReport() )->for_edition( Actor::system(), 'it' );

		$this->assertSame( 0, $report['titles'] );
		$this->assertSame( 0, $report['pages'] );
		$this->assertSame( array(), $report['items'] );
		$this->assertNull( $report['next'] );
		$this->assertSame( 'No two published Italian pages share a title.', $report['sentence'] );
	}

	public function test_wp_cli_prints_every_item_and_a_table_with_one_row_per_page(): void {
		$printed = json_decode( $this->output( static fn () => ( new SeoCommand() )->titles( array(), array( 'edition' => 'de' ) ) ), true );

		$this->assertIsArray( $printed );
		$this->assertSame( 'de', $printed['edition'] );
		$this->assertSame( 2, $printed['titles'] );
		$this->assertSame( 5, $printed['pages'] );
		$this->assertSame( array( 'Gartentipps', 'Kontakt' ), array_column( $printed['items'], 'title' ) );
		$this->assertSame( array( $this->ids['contact_de'], $this->ids['contact_lower_de'], $this->ids['own_de'] ), array_column( $printed['items'][1]['pages'], 'id' ) );
		$this->assertArrayNotHasKey( 'next_cursor', $printed, 'WP-CLI prints every item at once.' );
		$this->assertArrayNotHasKey( 'next', $printed );

		$logger = new Execution();
		WP_CLI::set_logger( $logger );

		try {
			$table = $this->output(
				static fn () => ( new SeoCommand() )->titles(
					array(),
					array(
						'edition' => 'fr',
						'format'  => 'table',
					)
				)
			);
		} finally {
			WP_CLI::set_logger( null );
		}

		$rows = array_values( array_filter( array_map( 'trim', explode( "\n", $table ) ) ) );

		$this->assertNull( json_decode( $table, true ), 'Text, not JSON.' );
		$this->assertMatchesRegularExpression( '/shared_title\s*\|?\s*id\s*\|?\s*type\s*\|?\s*title\s*\|?\s*original/', $table );
		$this->assertMatchesRegularExpression( '/Conseils de jardinage\s*\|?\s*' . $this->ids['garden_fr'] . '\s*\|?\s*post\s*\|?\s*Conseils de jardinage\s*\|?\s*Garden tips \(' . $this->ids['garden'] . '\)/', $table );
		$this->assertMatchesRegularExpression( '/Conseils de jardinage\s*\|?\s*' . $this->ids['tips_fr'] . '\s*\|?\s*post\s*\|?\s*Conseils de jardinage\s*\|?\s*Tips for the garden \(' . $this->ids['tips'] . '\)/', $table );
		$this->assertCount( 2, array_filter( $rows, fn ( string $row ): bool => str_contains( $row, (string) $this->ids['garden_fr'] ) || str_contains( $row, (string) $this->ids['tips_fr'] ) ), 'One row per page.' );
		$this->assertSame( "1 title is used by more than one published French page (2 pages). Its pages come from English originals with different titles.\n", $logger->stdout );
	}

	public function test_only_people_who_may_read_an_original_get_its_title(): void {
		// Two German pages share a title; one original is a private page, the other a draft.
		$private    = $this->post( 'en', 'Prices before the sale', 'private', 'page' );
		$draft      = $this->post( 'en', 'Prices of next year', 'draft', 'page' );
		$private_de = $this->translation( $private, 'de', 'Unsere Preise' );
		$draft_de   = $this->translation( $draft, 'de', 'Unsere Preise' );

		// An Editor who edits other people's drafts, but nothing private.
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		get_userdata( $editor )->add_cap( 'read_private_pages', false );
		get_userdata( $editor )->add_cap( 'edit_private_pages', false );

		$shared = function (): array {
			$report = $this->data( $this->api( 'GET', '/seo/titles', array( 'edition' => 'de' ) ) );
			$found  = array_values( array_filter( $report['items'], static fn ( array $item ): bool => 'Unsere Preise' === $item['title'] ) );
			$this->assertCount( 1, $found );
			$this->assertSame( '3 titles are each used by more than one published German page (7 pages). For 1 of them, the pages come from English originals with different titles.', $report['sentence'], 'Gartentipps only.' );
			$this->assertFalse( $found[0]['originals_differ'], 'Originals that are not published are not compared, for nobody.' );

			return array_combine( array_column( $found[0]['pages'], 'id' ), array_column( $found[0]['pages'], 'original' ) );
		};

		$this->login_with_application_password( $editor );
		$this->assertSame(
			array(
				$private_de => array(
					'id'    => $private,
					'title' => null,
				),
				$draft_de   => array(
					'id'    => $draft,
					'title' => 'Prices of next year',
				),
			),
			$shared()
		);

		$table = $this->output(
			static fn () => ( new SeoCommand() )->titles(
				array(),
				array(
					'edition' => 'de',
					'format'  => 'table',
				)
			)
		);
		$this->assertStringContainsString( '(from an original you may not read) (' . $private . ')', $table );
		$this->assertStringContainsString( 'Prices of next year (' . $draft . ')', $table );
		$this->assertStringNotContainsString( 'before the sale', $table );

		$this->login_with_application_password( $this->admin );
		$this->assertSame( array( 'Prices before the sale', 'Prices of next year' ), array_column( $shared(), 'title' ) );

		// Once both are published, they count, for everyone.
		wp_publish_post( $private );
		wp_publish_post( $draft );
		$report = $this->data( $this->api( 'GET', '/seo/titles', array( 'edition' => 'de' ) ) );
		$this->assertSame( array( true, false, true ), array_column( $report['items'], 'originals_differ' ) );
	}

	public function test_the_stored_check_holds_no_title_of_an_original_that_is_not_published(): void {
		$private = $this->post( 'en', 'Prices before the sale', 'private', 'page' );
		$this->translation( $private, 'de', 'Unsere Preise' );
		$this->translation( $this->post( 'en', 'Prices', 'publish', 'page' ), 'de', 'Unsere Preise' );

		( new SeoCheck() )->run( Actor::system() );

		$stored = (string) wp_json_encode( get_option( SeoCheckState::OPTION ) );
		// The stored check keeps its pages by ID; their titles are read when the check is.
		$this->assertStringNotContainsString( 'Unsere Preise', $stored );
		$this->assertStringNotContainsString( 'before the sale', $stored );
		// Unsere Preise comes from one published original, so only Gartentipps lost a difference.
		$this->assertStringContainsString( '3 titles are each used by more than one published German page (7 pages). For 1 of them', $stored );
	}

	public function test_the_titles_are_grouped_once_until_a_title_changes(): void {
		$this->login_with_application_password( $this->admin );

		$grouped = $this->count_queries( 'GROUP BY TRIM(p.post_title)' );
		$first   = $this->data( $this->api( 'GET', '/seo/titles', array( 'edition' => 'de' ) ) );
		$second  = $this->data( $this->api( 'GET', '/seo/titles', array( 'edition' => 'de' ) ) );

		$this->assertSame( $first, $second );
		$this->assertSame( 1, $grouped(), 'Two calls, one grouped query.' );

		wp_update_post(
			array(
				'ID'         => $this->ids['tips_de'],
				'post_title' => 'Tipps für den Garten',
			)
		);
		$this->assertSame( array( 'Kontakt' ), array_column( $this->data( $this->api( 'GET', '/seo/titles', array( 'edition' => 'de' ) ) )['items'], 'title' ) );
		$this->assertSame( 2, $grouped(), 'A changed title groups them again.' );

		$this->data( $this->api( 'GET', '/seo/titles', array( 'edition' => 'fr' ) ) );
		$this->assertSame( 3, $grouped(), 'Another language has titles of its own.' );
	}

	public function test_only_the_first_page_of_titles_is_cached(): void {
		global $wp_object_cache;

		$this->login_with_application_password( $this->admin );
		// On a network, the object cache keeps a site's keys under its ID.
		$prefix = ( is_multisite() ? get_current_blog_id() . ':' : '' ) . 'titles:';
		$cached = static fn (): array => array_values( array_filter( array_keys( $wp_object_cache->cache[ IndexTable::CACHE_GROUP ] ?? array() ), static fn ( string $key ): bool => str_starts_with( $key, $prefix ) ) );

		$this->data( $this->api( 'GET', '/seo/titles', array( 'edition' => 'de' ) ) );
		$first = $cached();
		$this->assertCount( 1, $first );

		// Any reader with a token may name a cursor; made-up ones leave nothing behind.
		foreach ( array( 'Aaa', 'Made up', 'Zzz' ) as $title ) {
			$this->data(
				$this->api(
					'GET',
					'/seo/titles',
					array(
						'edition' => 'de',
						'cursor'  => Cursor::encode( SeoController::TITLES_CURSOR, array( 'title' => $title ) ),
					)
				)
			);
		}

		$this->assertSame( $first, $cached() );
	}

	public function test_the_overview_reads_how_many_titles_the_last_check_found(): void {
		$this->translator();

		$this->assertStringNotContainsString( 'used by more than one page', $this->text( $this->overview() ), 'Nothing is known before the first check.' );

		( new SeoCheck() )->run( Actor::system() );

		$compared = $this->count_queries( 'TRIM(p.post_title)' );
		$html     = $this->overview();
		$text     = $this->text( $html );

		$this->assertSame( 0, $compared(), 'The Overview compares no titles.' );
		$this->assertStringContainsString( '2 titles in German are used by more than one page.', $text );
		$this->assertStringContainsString( '1 title in French is used by more than one page.', $text, 'People who translate see the hidden language.' );
		$this->assertStringNotContainsString( 'titles in English', $text, 'The check leaves the main language out.' );
		$link = '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=sitechorus&view=seo-check' ) ) . '">Show them';
		$this->assertSame( 2, substr_count( $html, $link ), 'One link to Search engines per line.' );
		$this->assertStringContainsString( '<span class="screen-reader-text"> the titles in German</span>', $html );
		$this->assertLessThan( (int) strpos( $html, 'sc-coverage-titles' ), (int) strpos( $html, 'Coverage per language' ), 'Under the table.' );

		// Someone who manages without translating reads the numbers, without a link to a screen that is not theirs.
		$manager = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_userdata( $manager )->add_cap( Capabilities::MANAGE );
		wp_set_current_user( $manager );
		$html = $this->overview();

		$this->assertStringContainsString( '2 titles in German are used by more than one page.', $this->text( $html ) );
		$this->assertStringNotContainsString( $link, $html );
	}

	/**
	 * Count the queries that hold a text from now on.
	 *
	 * @param string $text Part of the query.
	 * @return callable():int
	 */
	private function count_queries( string $text ): callable {
		$count = 0;
		add_filter(
			'query',
			static function ( string $query ) use ( $text, &$count ): string {
				$count += str_contains( $query, $text ) ? 1 : 0;

				return $query;
			}
		);

		return static function () use ( &$count ): int {
			return $count;
		};
	}

	/**
	 * Log in someone who translates without managing, who sees the Coverage card without the setup.
	 *
	 * @return int
	 */
	private function translator(): int {
		$translator = self::factory()->user->create( array( 'role' => 'editor' ) );
		get_userdata( $translator )->add_cap( Capabilities::TRANSLATE );
		wp_set_current_user( $translator );

		return $translator;
	}

	/**
	 * The Overview as the current user sees it.
	 *
	 * @return string
	 */
	private function overview(): string {
		$_GET = array( 'page' => Screens::OVERVIEW );

		try {
			return $this->output( static fn () => OverviewScreen::render() );
		} finally {
			$_GET = array();
		}
	}

	/**
	 * What a callable prints.
	 *
	 * @param callable $command The callable.
	 * @return string
	 */
	private function output( callable $command ): string {
		ob_start();

		try {
			$command();
		} finally {
			$output = (string) ob_get_clean();
		}

		return $output;
	}

	/**
	 * Markup as the words a reader sees.
	 *
	 * @param string $html Markup.
	 * @return string
	 */
	private function text( string $html ): string {
		return (string) preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( str_replace( '><', '> <', $html ) ), ENT_QUOTES ) );
	}
}
