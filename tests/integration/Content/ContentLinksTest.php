<?php
/**
 * Links in content lead to the page's own language when it is served.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Content;

use ActionScheduler;
use ActionScheduler_Store;
use SiteChorus\Content\ContentLinks;
use SiteChorus\Content\LinkIndex;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostCopier;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Editions\EditionService;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Sync\FormatWriter;
use SiteChorus\Sync\PostSegmenter;
use SiteChorus\Sync\ContentFormat;
use SiteChorus\Tests\Support\RequestsTestCase;
use WP_REST_Request;

/**
 * English is the main language at the root, German lives at `/de/`. A
 * German page and its English translation link to German pages (one with
 * an English version, one without), to a German category with an English
 * version, and to another site.
 */
final class ContentLinksTest extends RequestsTestCase {

	/**
	 * Fixture IDs.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	/**
	 * The links the German page and its English translation hold.
	 */
	private const LINKS = '<!-- wp:paragraph --><p>Siehe <a href="http://example.org/de/tomaten/?ref=x#abschnitt">Tomaten</a>, <a href="http://example.org/de/nur-deutsch/">nur Deutsch</a>, <a href="http://example.org/de/category/garten/">Garten</a> und <a href="https://elsewhere.example/de/tomaten/">anderswo</a>.</p><!-- /wp:paragraph -->';

	public function set_up(): void {
		parent::set_up();

		$this->add_german();

		$this->ids['garden'] = $this->term_in(
			'en',
			'category',
			array(
				'name' => 'Garden',
				'slug' => 'garden',
			)
		);
		$this->ids['garten'] = $this->term_in(
			'de',
			'category',
			array(
				'name' => 'Garten',
				'slug' => 'garten',
			)
		);
		$this->link( 'term', $this->ids['garden'], $this->ids['garten'] );

		$this->ids['tomatoes'] = $this->post_in(
			'en',
			array(
				'post_title' => 'Tomatoes',
				'post_name'  => 'tomatoes',
			)
		);
		$this->ids['tomaten']  = $this->post_in(
			'de',
			array(
				'post_title' => 'Tomaten',
				'post_name'  => 'tomaten',
			)
		);
		$this->link( 'post', $this->ids['tomatoes'], $this->ids['tomaten'] );

		$this->ids['nur_deutsch'] = $this->post_in(
			'de',
			array(
				'post_title' => 'Nur Deutsch',
				'post_name'  => 'nur-deutsch',
			)
		);

		$this->ids['gartenjahr']  = $this->post_in(
			'de',
			array(
				'post_title'   => 'Das Gartenjahr',
				'post_name'    => 'gartenjahr',
				'post_content' => self::LINKS,
			)
		);
		$this->ids['garden_year'] = $this->post_in(
			'en',
			array(
				'post_title'   => 'The garden year',
				'post_name'    => 'garden-year',
				'post_content' => self::LINKS,
				'post_excerpt' => 'More about <a href="http://example.org/de/tomaten/">tomatoes</a>.',
			)
		);
		$this->link( 'post', $this->ids['gartenjahr'], $this->ids['garden_year'] );
	}

	public function tear_down(): void {
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * Resolve every waiting address, as the background work does.
	 */
	private function index(): void {
		( new LinkIndex() )->run_to_end();
	}

	/**
	 * The content of a post as its page serves it.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private function served( int $post_id ): string {
		$this->visit( (string) get_permalink( $post_id ) );

		return (string) apply_filters( 'the_content', get_post( $post_id )->post_content );
	}

	/**
	 * The link addresses of HTML, in order.
	 *
	 * @param string $html HTML.
	 * @return list<string>
	 */
	private static function hrefs( string $html ): array {
		preg_match_all( '#<a\s[^>]*href="([^"]*)"#', $html, $found );

		return array_map( static fn ( string $href ): string => html_entity_decode( $href, ENT_QUOTES ), $found[1] );
	}

	public function test_links_to_german_pages_lead_to_their_english_versions_and_the_stored_content_keeps_them(): void {
		$this->index();

		$mapped = array(
			'http://example.org/tomatoes/?ref=x#abschnitt',
			'http://example.org/de/nur-deutsch/',
			'http://example.org/category/garden/',
			'https://elsewhere.example/de/tomaten/',
		);

		$this->assertSame( $mapped, self::hrefs( $this->served( $this->ids['garden_year'] ) ) );
		$this->assertSame( array( 'http://example.org/tomatoes/' ), self::hrefs( get_the_excerpt( $this->ids['garden_year'] ) ) );

		// The German original's links lead to German pages already.
		$this->assertSame( self::hrefs( self::LINKS ), self::hrefs( $this->served( $this->ids['gartenjahr'] ) ) );

		// The stored text keeps every German address.
		clean_post_cache( $this->ids['garden_year'] );
		$this->assertSame( self::LINKS, get_post( $this->ids['garden_year'] )->post_content );

		// REST answers and the feed show the same mapping: the post's own language decides.
		$this->visit( 'http://example.org/' );
		$response = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/posts/' . $this->ids['garden_year'] ) );
		$data     = $response->get_data();
		$this->assertSame( $mapped, self::hrefs( (string) $data['content']['rendered'] ) );
		$this->assertSame( array( 'http://example.org/tomatoes/' ), self::hrefs( (string) $data['excerpt']['rendered'] ) );
		$this->assertSame( self::LINKS, $data['content']['raw'] ?? self::LINKS, 'The raw content is the stored one.' );

		$this->visit( 'http://example.org/feed/' );
		$GLOBALS['post'] = get_post( $this->ids['garden_year'] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The feed's loop sets it the same way.
		setup_postdata( $GLOBALS['post'] );
		$this->assertSame( $mapped, self::hrefs( get_the_content_feed( 'rss2' ) ) );
	}

	public function test_a_target_translated_later_is_linked_without_a_save_of_the_linking_page(): void {
		$this->index();
		$this->assertContains( 'http://example.org/de/nur-deutsch/', self::hrefs( $this->served( $this->ids['garden_year'] ) ) );

		$english = $this->post_in(
			'en',
			array(
				'post_title' => 'Only German',
				'post_name'  => 'only-german',
			)
		);
		$this->link( 'post', $this->ids['nur_deutsch'], $english );

		$this->assertContains( 'http://example.org/only-german/', self::hrefs( $this->served( $this->ids['garden_year'] ) ) );

		// Unpublished again: the link leads to the German page again.
		wp_update_post(
			array(
				'ID'          => $english,
				'post_status' => 'draft',
			)
		);

		$this->assertContains( 'http://example.org/de/nur-deutsch/', self::hrefs( $this->served( $this->ids['garden_year'] ) ) );
	}

	public function test_the_rule_is_the_same_in_the_main_language(): void {
		$english = $this->post_in(
			'en',
			array(
				'post_title'   => 'Seeds',
				'post_name'    => 'seeds',
				'post_content' => '<p><a href="http://example.org/de/tomaten/">Tomaten</a> and <a href="http://example.org/tomatoes/">tomatoes</a></p>',
			)
		);
		$german  = $this->post_in(
			'de',
			array(
				'post_title'   => 'Saatgut',
				'post_name'    => 'saatgut',
				'post_content' => '<p><a href="http://example.org/tomatoes/">Tomatoes</a></p>',
			)
		);
		$this->index();

		// An English page that links to a German page with an English version links to the English version.
		$this->assertSame( array( 'http://example.org/tomatoes/', 'http://example.org/tomatoes/' ), self::hrefs( $this->served( $english ) ) );
		// And a German page that links to an English page with a German version links to the German version.
		$this->assertSame( array( 'http://example.org/de/tomaten/' ), self::hrefs( $this->served( $german ) ) );
	}

	public function test_a_hidden_language_maps_only_on_its_own_pages(): void {
		$this->add_hidden_french();

		$tomates = $this->post_in(
			'fr',
			array(
				'post_title' => 'Tomates',
				'post_name'  => 'tomates',
			)
		);
		$this->link( 'post', $this->ids['tomatoes'], $tomates );

		$french  = $this->post_in(
			'fr',
			array(
				'post_title'   => 'Le jardin',
				'post_name'    => 'le-jardin',
				'post_content' => '<p><a href="http://example.org/de/tomaten/">Tomaten</a></p>',
			)
		);
		$english = $this->post_in(
			'en',
			array(
				'post_title'   => 'Links',
				'post_name'    => 'links',
				'post_content' => '<p><a href="http://example.org/fr/tomates/">Tomates</a> <a href="http://example.org/de/tomaten/">Tomaten</a></p>',
			)
		);
		$this->index();

		// The address of the hidden French page resolved while French is hidden.
		$this->assertSame( LinkIndex::entry( ObjectRef::post( $tomates ), 'fr' ), LinkIndex::read( $english )['links']['http://example.org/fr/tomates/'] );

		// Pages of a live language map into their own language only, also for an editor who may see French.
		$this->assertSame( array( 'http://example.org/tomatoes/', 'http://example.org/tomatoes/' ), self::hrefs( $this->served( $english ) ) );
		$this->as_role(
			'editor',
			function () use ( $english ): void {
				$this->assertSame( array( 'http://example.org/tomatoes/', 'http://example.org/tomatoes/' ), self::hrefs( $this->served( $english ) ) );
			}
		);

		// The hidden French page maps its links for the people who see it.
		$this->as_role(
			'editor',
			function () use ( $french ): void {
				$this->assertSame( array( 'http://example.org/fr/tomates/' ), self::hrefs( $this->served( $french ) ) );
			}
		);

		// A visitor never gets a French address from a mapping.
		$this->assertSame( 'http://example.org/de/tomaten/', ContentLinks::url( 'http://example.org/de/tomaten/', 'fr' ) );

		// Once French is live, its pages map their links for everyone.
		( new EditionService() )->launch( Actor::system(), 'fr' );
		$this->assertSame( array( 'http://example.org/fr/tomates/' ), self::hrefs( $this->served( $french ) ) );
		$this->assertSame( 'http://example.org/fr/tomates/', ContentLinks::url( 'http://example.org/de/tomaten/', 'fr' ) );
	}

	public function test_sitechorus_url_answers_by_the_same_rule(): void {
		$this->index();
		$this->visit( (string) get_permalink( $this->ids['garden_year'] ) );

		// An address the page's own index knows, with its query string and fragment.
		$this->assertSame( 'http://example.org/tomatoes/?ref=x#abschnitt', sitechorus_url( 'http://example.org/de/tomaten/?ref=x#abschnitt' ) );
		// Addresses outside the page's index: posts and term archives, either way.
		$this->assertSame( 'http://example.org/de/tomaten/', sitechorus_url( 'http://example.org/tomatoes/', 'de' ) );
		$this->assertSame( 'http://example.org/category/garden/', sitechorus_url( 'http://example.org/de/category/garten/', 'en' ) );
		$this->assertSame( 'http://example.org/de/category/garten/', sitechorus_url( 'http://example.org/category/garden/', 'de' ) );
		$this->assertSame( 'http://example.org/de/gartenjahr/', sitechorus_url( 'http://example.org/garden-year/', 'de' ) );
		// Unchanged: another site, an unknown address, no version, the same language, an unknown language.
		$this->assertSame( 'https://elsewhere.example/de/tomaten/', sitechorus_url( 'https://elsewhere.example/de/tomaten/' ) );
		$this->assertSame( 'http://example.org/no-such-page/', sitechorus_url( 'http://example.org/no-such-page/', 'de' ) );
		$this->assertSame( 'http://example.org/de/nur-deutsch/', sitechorus_url( 'http://example.org/de/nur-deutsch/', 'en' ) );
		$this->assertSame( 'http://example.org/tomatoes/', sitechorus_url( 'http://example.org/tomatoes/', 'en' ) );
		$this->assertSame( 'http://example.org/tomatoes/', sitechorus_url( 'http://example.org/tomatoes/', 'xx' ) );

		// A hidden language: only for people who may see it.
		$this->add_hidden_french();
		$tomates = $this->post_in(
			'fr',
			array(
				'post_title' => 'Tomates',
				'post_name'  => 'tomates',
			)
		);
		$this->link( 'post', $this->ids['tomatoes'], $tomates );

		$this->visit( (string) get_permalink( $this->ids['garden_year'] ) );
		$this->assertSame( 'http://example.org/tomatoes/', sitechorus_url( 'http://example.org/tomatoes/', 'fr' ) );
		$this->as_role(
			'editor',
			function (): void {
				$this->visit( (string) get_permalink( $this->ids['garden_year'] ) );
				$this->assertSame( 'http://example.org/fr/tomates/', sitechorus_url( 'http://example.org/tomatoes/', 'fr' ) );
			}
		);

		// On a German page the default is German.
		$this->visit( (string) get_permalink( $this->ids['gartenjahr'] ) );
		$this->assertSame( 'http://example.org/de/tomaten/', sitechorus_url( 'http://example.org/tomatoes/' ) );
	}

	public function test_sitechorus_url_finds_the_post_of_its_language_when_languages_share_a_slug(): void {
		// Both versions have the same slug, and the newer post with it is the German one.
		$en = EditionContext::creating_in(
			'en',
			fn (): int => self::factory()->post->create(
				array(
					'post_status' => 'publish',
					'post_title'  => 'Together',
					'post_name'   => 'gemeinsam',
					'post_date'   => '2024-01-01 10:00:00',
				)
			)
		);
		$de = EditionContext::creating_in(
			'de',
			fn (): int => self::factory()->post->create(
				array(
					'post_status' => 'publish',
					'post_title'  => 'Gemeinsam',
					'post_name'   => 'gemeinsam',
					'post_date'   => '2024-06-01 10:00:00',
				)
			)
		);
		$this->link( 'post', $en, $de );
		$this->assertSame( 'gemeinsam', get_post( $de )->post_name );

		$this->visit( (string) get_permalink( $this->ids['tomatoes'] ) );

		$this->assertSame( 'http://example.org/de/gemeinsam/', sitechorus_url( 'http://example.org/gemeinsam/', 'de' ) );
		$this->assertSame( 'http://example.org/gemeinsam/', sitechorus_url( 'http://example.org/de/gemeinsam/', 'en' ) );
		$this->assertSame( 'http://example.org/de/gemeinsam/', apply_filters( 'wpml_permalink', 'http://example.org/gemeinsam/', 'de' ) );
	}

	public function test_addresses_name_their_language_in_an_argument_where_permalinks_go_through_index_php(): void {
		$this->use_permalinks( '/index.php/%postname%/' );
		$this->assertSame( 'http://example.org/index.php/tomaten/?edition=de', get_permalink( $this->ids['tomaten'] ) );
		$this->assertSame( 'http://example.org/index.php/tomatoes/', get_permalink( $this->ids['tomatoes'] ) );

		// An English page with the German page's slug, which is no version of it.
		$namesake = $this->post_in(
			'en',
			array(
				'post_title' => 'Tomaten, the band',
				'post_name'  => 'tomaten',
			)
		);
		wp_update_post(
			array(
				'ID'        => $namesake,
				'post_name' => 'tomaten',
			)
		);
		$this->assertSame( 'http://example.org/index.php/tomaten/', get_permalink( $namesake ) );

		$this->visit( (string) get_permalink( $this->ids['tomatoes'] ) );
		$this->assertSame( 'http://example.org/index.php/tomatoes/', sitechorus_url( 'http://example.org/index.php/tomaten/?edition=de', 'en' ) );
		$this->assertSame( 'http://example.org/index.php/tomatoes/', sitechorus_url( 'http://example.org/index.php/tomaten/?lang=de', 'en' ), 'Its alias.' );
		$this->assertSame( 'http://example.org/index.php/tomatoes/?ref=x#abschnitt', sitechorus_url( 'http://example.org/index.php/tomaten/?ref=x&edition=de#abschnitt', 'en' ), 'Other arguments stay.' );
		$this->assertSame( 'http://example.org/index.php/tomaten/?edition=de', sitechorus_url( 'http://example.org/index.php/tomatoes/', 'de' ) );
		$this->assertSame( 'http://example.org/index.php/tomaten/', sitechorus_url( 'http://example.org/index.php/tomaten/', 'de' ), 'The English page has no version.' );
		$this->assertSame( 'http://example.org/index.php/nur-deutsch/?edition=de', sitechorus_url( 'http://example.org/index.php/nur-deutsch/?edition=de', 'en' ) );
		$this->assertSame( 'http://example.org/index.php/tomaten/?edition=2024', sitechorus_url( 'http://example.org/index.php/tomaten/?edition=2024', 'de' ), 'No language of the site.' );

		// Links in content follow the same rule.
		$page = $this->post_in(
			'en',
			array(
				'post_name'    => 'salads',
				'post_content' => '<p><a href="http://example.org/index.php/tomaten/?edition=de">1</a> <a href="http://example.org/index.php/tomaten/">2</a> <a href="http://example.org/index.php/nur-deutsch/?lang=de&amp;ref=x">3</a> <a href="http://example.org/index.php/tomaten/?lang=de&amp;ref=x#top">4</a></p>',
			)
		);
		$this->index();
		$this->assertSame(
			array(
				'http://example.org/index.php/nur-deutsch/?edition=de' => 'post:' . $this->ids['nur_deutsch'] . '@de',
				'http://example.org/index.php/tomaten/' => 'post:' . $namesake . '@en',
				'http://example.org/index.php/tomaten/?edition=de' => 'post:' . $this->ids['tomaten'] . '@de',
			),
			LinkIndex::read( $page )['links'] ?? null
		);
		$this->visit( (string) get_permalink( $page ) );
		$this->assertSame(
			array( 'http://example.org/index.php/tomatoes/', 'http://example.org/index.php/tomaten/', 'http://example.org/index.php/nur-deutsch/?lang=de&ref=x', 'http://example.org/index.php/tomatoes/?ref=x#top' ),
			self::hrefs( $this->served( $page ) )
		);
	}

	public function test_an_argument_names_the_language_only_where_no_prefix_does(): void {
		$this->visit( (string) get_permalink( $this->ids['tomatoes'] ) );

		// As visitors are served: the prefix decides, and without one the argument.
		$this->assertSame( 'http://example.org/tomatoes/', sitechorus_url( 'http://example.org/tomaten/?edition=de', 'en' ) );
		$this->assertSame( 'http://example.org/tomatoes/', sitechorus_url( 'http://example.org/de/tomaten/?lang=de', 'en' ), 'The new address must not ask for German.' );
		$this->assertSame( 'http://example.org/de/tomaten/?lang=php', sitechorus_url( 'http://example.org/tomatoes/?lang=php', 'de' ), 'No language of the site.' );
	}

	public function test_the_index_is_built_in_the_background_for_posts_that_existed_before(): void {
		register_post_type( 'garden_log', array( 'public' => false ) );
		$log = self::factory()->post->create(
			array(
				'post_type'    => 'garden_log',
				'post_status'  => 'publish',
				'post_content' => self::LINKS,
			)
		);

		// As before the update: no index and nothing waiting.
		delete_post_meta_by_key( LinkIndex::META );
		delete_post_meta_by_key( LinkIndex::PENDING_META );
		delete_option( LinkIndex::STATE_OPTION );
		$this->assertSame( array( 'http://example.org/de/tomaten/?ref=x#abschnitt' ), array_slice( self::hrefs( $this->served( $this->ids['garden_year'] ) ), 0, 1 ) );

		( new LinkIndex() )->start_backfill();
		$this->assertSame( 'backfill', get_option( LinkIndex::STATE_OPTION ) );
		$this->assertSame( 0, ( new LinkIndex() )->remaining(), 'The first batch marks the posts, where every post type is registered.' );

		$handled = array();
		$collect = static function ( mixed $meta_ids, mixed $object_id, mixed $meta_key ) use ( &$handled ): void {
			if ( LinkIndex::PENDING_META === $meta_key ) {
				$handled[] = (int) $object_id;
			}
		};
		add_action( 'deleted_post_meta', $collect, 10, 3 );
		$this->index();
		remove_action( 'deleted_post_meta', $collect, 10 );

		$this->assertContains( $this->ids['garden_year'], $handled );
		$this->assertNotContains( $log, $handled, 'A post of a type that is not translated is not marked.' );
		$this->assertNull( LinkIndex::read( $log ) );
		$this->assertSame( 0, ( new LinkIndex() )->remaining() );
		$this->assertSame( 'complete', get_option( LinkIndex::STATE_OPTION ) );
		$this->assertSame(
			array(
				'http://example.org/de/category/garten/' => LinkIndex::entry( ObjectRef::term( $this->ids['garten'] ), 'de' ),
				'http://example.org/de/nur-deutsch/'     => LinkIndex::entry( ObjectRef::post( $this->ids['nur_deutsch'] ), 'de' ),
				'http://example.org/de/tomaten/'         => LinkIndex::entry( ObjectRef::post( $this->ids['tomaten'] ), 'de' ),
			),
			LinkIndex::read( $this->ids['garden_year'] )['links']
		);
		$this->assertSame( 'http://example.org/tomatoes/?ref=x#abschnitt', self::hrefs( $this->served( $this->ids['garden_year'] ) )[0] );
	}

	public function test_a_post_marked_while_the_last_batch_runs_gets_a_batch_of_its_own(): void {
		$this->index();
		as_unschedule_all_actions( LinkIndex::HOOK, array(), ScheduledEvents::ACTION_GROUP );

		$with_seeds = self::LINKS . '<p><a href="http://example.org/de/saatgut/">Saatgut</a></p>';
		wp_update_post(
			array(
				'ID'           => $this->ids['gartenjahr'],
				'post_content' => $with_seeds,
			)
		);
		$saatgut = $this->post_in(
			'de',
			array(
				'post_title' => 'Saatgut',
				'post_name'  => 'saatgut',
			)
		);
		$this->assertCount( 1, $this->batches(), 'The German page waits for one batch.' );

		// Someone saves the English page while that batch handles the German one.
		$save_during_batch = function ( mixed $meta_ids, mixed $object_id, mixed $meta_key ) use ( &$save_during_batch, $with_seeds ): void {
			if ( LinkIndex::PENDING_META !== $meta_key || $this->ids['gartenjahr'] !== (int) $object_id ) {
				return;
			}

			remove_action( 'deleted_post_meta', $save_during_batch, 10 );
			wp_update_post(
				array(
					'ID'           => $this->ids['garden_year'],
					'post_content' => $with_seeds,
				)
			);
		};
		add_action( 'deleted_post_meta', $save_during_batch, 10, 3 );

		ActionScheduler::runner()->process_action( $this->batches()[0], 'tests' );

		$this->assertSame( LinkIndex::entry( ObjectRef::post( $saatgut ), 'de' ), LinkIndex::read( $this->ids['gartenjahr'] )['links']['http://example.org/de/saatgut/'] );
		$this->assertSame( '1', get_post_meta( $this->ids['garden_year'], LinkIndex::PENDING_META, true ), 'The English page waits.' );
		$this->assertSame( 'pending', get_option( LinkIndex::STATE_OPTION ) );
		$next = $this->batches();
		$this->assertCount( 1, $next, 'The batch that found the batch running is scheduled.' );

		ActionScheduler::runner()->process_action( $next[0], 'tests' );

		$this->assertSame( LinkIndex::entry( ObjectRef::post( $saatgut ), 'de' ), LinkIndex::read( $this->ids['garden_year'] )['links']['http://example.org/de/saatgut/'] );
		$this->assertSame( 0, ( new LinkIndex() )->remaining() );
		$this->assertSame( 'complete', get_option( LinkIndex::STATE_OPTION ) );
		$this->assertSame( array(), $this->batches(), 'Nothing more is scheduled.' );
	}

	/**
	 * IDs of the background batches waiting to run.
	 *
	 * @return list<int>
	 */
	private function batches(): array {
		$ids = as_get_scheduled_actions(
			array(
				'hook'     => LinkIndex::HOOK,
				'status'   => ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 20,
			),
			'ids'
		);

		return array_values( array_map( 'intval', $ids ) );
	}

	public function test_a_save_keeps_resolved_entries_and_new_addresses_wait_for_the_background(): void {
		$this->index();

		$before = LinkIndex::read( $this->ids['garden_year'] )['links'];

		wp_update_post(
			array(
				'ID'           => $this->ids['garden_year'],
				'post_content' => self::LINKS . '<p><a href="http://example.org/de/saatgut/">Saatgut</a></p>',
			)
		);

		$links = LinkIndex::read( $this->ids['garden_year'] )['links'];

		$this->assertSame( $before, array_diff_key( $links, array( 'http://example.org/de/saatgut/' => true ) ), 'Resolved entries stay.' );
		$this->assertNull( $links['http://example.org/de/saatgut/'], 'The new address waits.' );
		$this->assertSame( '1', get_post_meta( $this->ids['garden_year'], LinkIndex::PENDING_META, true ) );

		$saatgut = $this->post_in(
			'de',
			array(
				'post_title' => 'Saatgut',
				'post_name'  => 'saatgut',
			)
		);
		$this->index();

		$this->assertSame( LinkIndex::entry( ObjectRef::post( $saatgut ), 'de' ), LinkIndex::read( $this->ids['garden_year'] )['links']['http://example.org/de/saatgut/'] );
		$this->assertSame( '', get_post_meta( $this->ids['garden_year'], LinkIndex::PENDING_META, true ) );
	}

	public function test_a_translated_field_written_on_its_own_is_listed_and_mapped_on_front_end_pages_only(): void {
		( new SettingsService() )->update( Actor::system(), array( 'translatable_meta_keys' => array( 'quelle_url', 'hinweis' ) ) );
		$this->index();

		// The sync engine writes the fields alone, without saving the post.
		( new FormatWriter() )->save(
			Actor::system(),
			$this->ids['garden_year'],
			ContentFormat::Blocks,
			array(),
			array(
				'quelle_url' => 'http://example.org/de/tomaten/',
				'hinweis'    => 'Read <a href="http://example.org/de/category/garten/">the garden</a>.',
			)
		);

		$index = LinkIndex::read( $this->ids['garden_year'] );
		$this->assertSame(
			array(
				'hinweis'    => array( 'http://example.org/de/category/garten/' ),
				'quelle_url' => array( 'http://example.org/de/tomaten/' ),
			),
			$index['meta']
		);
		$this->assertSame( LinkIndex::entry( ObjectRef::post( $this->ids['tomaten'] ), 'de' ), $index['links']['http://example.org/de/tomaten/'], 'An address the post already had keeps its entry.' );

		$this->visit( (string) get_permalink( $this->ids['garden_year'] ) );
		$this->assertSame( 'http://example.org/tomatoes/', get_post_meta( $this->ids['garden_year'], 'quelle_url', true ) );
		$this->assertSame( array( 'http://example.org/tomatoes/' ), get_post_meta( $this->ids['garden_year'], 'quelle_url', false ) );
		$this->assertSame( 'Read <a href="http://example.org/category/garden/">the garden</a>.', get_post_meta( $this->ids['garden_year'], 'hinweis', true ) );

		// SiteChorus segments the post with the stored address, also on a front-end request.
		$parts = ( new PostSegmenter() )->segment( get_post( $this->ids['garden_year'] ) );
		$this->assertSame( 'http://example.org/de/tomaten/', $parts->field( 'meta/quelle_url' )?->content );
		$this->assertSame( 'Read <a href="http://example.org/de/category/garten/">the garden</a>.', $parts->field( 'meta/hinweis' )?->content );

		// The admin reads the stored address.
		set_current_screen( 'post' );
		$this->assertSame( 'http://example.org/de/tomaten/', get_post_meta( $this->ids['garden_year'], 'quelle_url', true ) );
		set_current_screen( 'front' );
	}

	public function test_a_new_translation_takes_its_originals_entries(): void {
		$original = $this->post_in(
			'en',
			array(
				'post_title'   => 'Beds',
				'post_name'    => 'beds',
				'post_content' => '<p><a href="http://example.org/de/tomaten/">Tomaten</a> <a href="http://example.org/tomatoes/">Tomatoes</a></p>',
			)
		);
		$this->index();

		$copy = (int) ( new PostCopier() )->copy( Actor::system(), $original, 'de', 'publish' )['post_id'];

		$this->assertSame( LinkIndex::read( $original )['links'], LinkIndex::read( $copy )['links'] );
		$this->assertSame( '', get_post_meta( $copy, LinkIndex::PENDING_META, true ), 'Nothing waits for the background.' );
		$this->assertSame( array( 'http://example.org/de/tomaten/', 'http://example.org/de/tomaten/' ), self::hrefs( $this->served( $copy ) ) );
	}

	public function test_old_slugs_and_old_prefixes_resolve_and_drafts_resolve_once_published(): void {
		// An old slug WordPress keeps, in the address's language.
		wp_update_post(
			array(
				'ID'        => $this->ids['tomaten'],
				'post_name' => 'tomaten-im-garten',
			)
		);
		$this->assertContains( 'tomaten', get_post_meta( $this->ids['tomaten'], '_wp_old_slug', false ) );

		// German lived at /deutsch/ before: that address redirects.
		$this->set_address(
			'de',
			array(
				'mode'   => 'prefix',
				'prefix' => 'deutsch',
			)
		);
		$this->set_address(
			'de',
			array(
				'mode'   => 'prefix',
				'prefix' => 'de',
			)
		);

		$draft = $this->post_in(
			'de',
			array(
				'post_title'  => 'Bald',
				'post_name'   => 'bald',
				'post_status' => 'draft',
			)
		);

		$linking = $this->post_in(
			'en',
			array(
				'post_title'   => 'Moved',
				'post_name'    => 'moved',
				'post_content' => '<p><a href="http://example.org/de/tomaten/">old slug</a> <a href="http://example.org/deutsch/category/garten/">old prefix</a> <a href="http://example.org/de/bald/">draft</a></p>',
			)
		);
		$this->index();

		$links = LinkIndex::read( $linking )['links'];
		$this->assertSame( LinkIndex::entry( ObjectRef::post( $this->ids['tomaten'] ), 'de' ), $links['http://example.org/de/tomaten/'] );
		$this->assertSame( LinkIndex::entry( ObjectRef::term( $this->ids['garten'] ), 'de' ), $links['http://example.org/deutsch/category/garten/'] );
		$this->assertSame( LinkIndex::NOT_FOUND, $links['http://example.org/de/bald/'] );
		$this->assertSame( array( 'http://example.org/tomatoes/', 'http://example.org/category/garden/', 'http://example.org/de/bald/' ), self::hrefs( $this->served( $linking ) ) );

		// Publishing the draft (with an English version) tries the address again.
		$soon = $this->post_in(
			'en',
			array(
				'post_title' => 'Soon',
				'post_name'  => 'soon',
			)
		);
		$this->link( 'post', $draft, $soon );
		wp_publish_post( $draft );
		$this->assertSame( '1', get_post_meta( $linking, LinkIndex::PENDING_META, true ) );
		$this->index();

		$this->assertSame( LinkIndex::entry( ObjectRef::post( $draft ), 'de' ), LinkIndex::read( $linking )['links']['http://example.org/de/bald/'] );
		$this->assertContains( 'http://example.org/soon/', self::hrefs( $this->served( $linking ) ) );
	}

	public function test_an_index_made_on_another_site_is_made_again(): void {
		$this->index();

		$stored         = get_post_meta( $this->ids['garden_year'], LinkIndex::META, true );
		$stored['home'] = 'https://elsewhere.example';
		update_post_meta( $this->ids['garden_year'], LinkIndex::META, $stored );

		$this->assertNull( LinkIndex::read( $this->ids['garden_year'] ) );
		$this->assertContains( 'http://example.org/de/nur-deutsch/', self::hrefs( $this->served( $this->ids['garden_year'] ) ) );
		$this->assertSame( 'http://example.org/de/tomaten/?ref=x#abschnitt', self::hrefs( $this->served( $this->ids['garden_year'] ) )[0], 'Nothing is mapped from an index of another site.' );

		wp_update_post(
			array(
				'ID'         => $this->ids['garden_year'],
				'post_title' => 'The garden year, again',
			)
		);
		$this->assertSame( 'http://example.org', LinkIndex::read( $this->ids['garden_year'] )['home'] );
		$this->index();

		$this->assertSame( 'http://example.org/tomatoes/?ref=x#abschnitt', self::hrefs( $this->served( $this->ids['garden_year'] ) )[0] );
	}

	public function test_an_address_that_names_its_page_in_the_query_string_stays_as_written(): void {
		$plain  = 'http://example.org/?p=' . $this->ids['tomatoes'];
		$german = $this->post_in(
			'de',
			array(
				'post_title'   => 'Beete',
				'post_name'    => 'beete',
				'post_content' => '<p><a href="' . $plain . '">Tomatoes</a> <a href="http://example.org/tomatoes/">Tomatoes</a></p>',
			)
		);
		$this->index();

		// Without its query string the address would be the home, so it is not read as the home.
		$this->assertSame( array( 'http://example.org/tomatoes/' ), array_keys( LinkIndex::read( $german )['links'] ) );
		$this->assertSame( array( $plain, 'http://example.org/de/tomaten/' ), self::hrefs( $this->served( $german ) ) );
	}

	public function test_a_new_site_address_has_every_post_indexed_again(): void {
		$this->index();
		$this->assertSame( 'complete', get_option( LinkIndex::STATE_OPTION ) );

		// The site moves to https without rewriting its stored data: every index names the old address.
		update_option( 'home', 'https://example.org' );

		$this->assertSame( 'backfill', get_option( LinkIndex::STATE_OPTION ) );
		$this->assertNotFalse( as_next_scheduled_action( LinkIndex::HOOK, array(), ScheduledEvents::ACTION_GROUP ) );

		// Back to the old address for the rest of the test; the background work indexes every post again.
		update_option( 'home', 'http://example.org' );
		CurrentRequest::forget();
		$this->index();

		$this->assertSame( 'complete', get_option( LinkIndex::STATE_OPTION ) );
		$this->assertSame( 'http://example.org', LinkIndex::read( $this->ids['garden_year'] )['home'] );
		$this->assertSame( 'http://example.org/tomatoes/?ref=x#abschnitt', self::hrefs( $this->served( $this->ids['garden_year'] ) )[0] );
	}

	public function test_nothing_is_written_while_a_visitor_reads_a_page(): void {
		global $wpdb;

		$this->index();

		$writes = array();
		$record = static function ( $sql ) use ( &$writes ) {
			if ( 1 === preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', (string) $sql ) ) {
				$writes[] = (string) $sql;
			}

			return $sql;
		};

		add_filter( 'query', $record );

		try {
			$content = $this->served( $this->ids['garden_year'] );
			get_the_excerpt( $this->ids['garden_year'] );
		} finally {
			remove_filter( 'query', $record );
		}

		$this->assertContains( 'http://example.org/tomatoes/?ref=x#abschnitt', self::hrefs( $content ) );
		$this->assertSame( array(), $writes );
		unset( $wpdb );
	}

	public function test_excerpts_made_from_content_look_nothing_up(): void {
		global $wpdb;

		$english = $this->post_in(
			'en',
			array(
				'post_title'   => 'Notes',
				'post_name'    => 'notes',
				'post_content' => self::LINKS,
			)
		);
		$this->index();
		$this->visit( (string) get_term_link( $this->ids['garden'] ) );

		$index   = $wpdb->prefix . 'sitechorus_index';
		$lookups = array();
		$record  = static function ( $sql ) use ( &$lookups, $index ) {
			if ( str_contains( (string) $sql, $index ) ) {
				$lookups[] = (string) $sql;
			}

			return $sql;
		};
		$post    = get_post( $english );

		CurrentRequest::forget();
		wp_cache_flush();
		add_filter( 'query', $record );

		try {
			$excerpt = get_the_excerpt( $post );
		} finally {
			remove_filter( 'query', $record );
		}

		$this->assertStringNotContainsString( '<a', $excerpt );
		$this->assertSame( array(), $lookups, 'An excerpt made from the content looks up no version of a link target.' );

		// The same content served as content does look its targets up.
		CurrentRequest::forget();
		wp_cache_flush();
		$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As the loop sets it.
		add_filter( 'query', $record );

		try {
			$content = (string) apply_filters( 'the_content', $post->post_content );
		} finally {
			remove_filter( 'query', $record );
		}

		$this->assertNotSame( array(), $lookups );
		$this->assertContains( 'http://example.org/category/garden/', self::hrefs( $content ) );
	}

	public function test_a_page_with_links_to_another_languages_post_and_term_makes_no_more_queries(): void {
		$plain    = $this->post_in(
			'en',
			array(
				'post_title'   => 'Plain',
				'post_name'    => 'plain',
				'post_content' => '<!-- wp:paragraph --><p>Siehe <a href="https://elsewhere.example/a/">Tomaten</a>, <a href="https://elsewhere.example/b/">nur Deutsch</a>, <a href="https://elsewhere.example/c/">Garten</a> und <a href="https://elsewhere.example/de/tomaten/">anderswo</a>.</p><!-- /wp:paragraph -->',
			)
		);
		$plain_de = $this->post_in(
			'de',
			array(
				'post_title' => 'Schlicht',
				'post_name'  => 'schlicht',
			)
		);
		$this->link( 'post', $plain, $plain_de );
		$this->index();

		$count = function ( int $post_id ): int {
			global $wpdb;

			wp_cache_flush();
			$before = $wpdb->num_queries;
			$this->served( $post_id );

			return $wpdb->num_queries - $before;
		};

		$count( $plain );
		$count( $this->ids['garden_year'] );

		$this->assertSame( $count( $plain ), $count( $this->ids['garden_year'] ) );
		$this->assertContains( 'http://example.org/category/garden/', self::hrefs( $this->served( $this->ids['garden_year'] ) ) );
	}
}
