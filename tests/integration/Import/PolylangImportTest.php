<?php
/**
 * Importing the fixture site built with the pinned Polylang.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Import;

use RuntimeException;
use SiteChorus\Admin\Labels;
use SiteChorus\Content\Backfill;
use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\EditionTerms;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\Members;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Content\TranslationState;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionsStore;
use SiteChorus\Import\Polylang\ContentState;
use SiteChorus\Import\Polylang\ImportPlanner;
use SiteChorus\Import\Polylang\ImportRecords;
use SiteChorus\Import\Polylang\ImportRunner;
use SiteChorus\Import\Polylang\ImportService;
use SiteChorus\Import\Polylang\ImportVerifier;
use SiteChorus\Import\Polylang\PolylangDetector;
use SiteChorus\Import\Polylang\PolylangReader;
use SiteChorus\Import\Polylang\PolylangRecord;
use SiteChorus\Menus\MenuVersions;
use SiteChorus\Options\SiteTexts;
use SiteChorus\Runtime\Lifecycle;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\IndexNowQueue;
use SiteChorus\Seo\IndexNowRun;
use SiteChorus\Seo\IndexNowState;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Strings\Compiler;
use SiteChorus\Support\ServiceError;
use SiteChorus\Tests\Support\EditionsTestCase;
use SiteChorus\Tests\Support\FakeIndexNow;
use SiteChorus\Tests\Support\HttpRecorder;
use SiteChorus\Tests\Support\PolylangSite;
use WP_Translation_File;

/**
 * @group polylang
 */
final class PolylangImportTest extends EditionsTestCase {

	/**
	 * The next step for a linked object the import leaves with two languages.
	 */
	private const LINKED_STEP = 'Open it and choose its language in its Translations box. To give it another language than the one visitors see, unlink it there first.';

	/**
	 * The fixture site's manifest.
	 *
	 * @var array<string,mixed>
	 */
	private array $site = array();

	public function set_up(): void {
		parent::set_up();

		$this->set_permalink_structure( '/%postname%/' );
		$this->site = PolylangSite::build();
	}

	public function tear_down(): void {
		PolylangDetector::stop_waiting();
		Compiler::remove_all();
		remove_all_filters( 'sitechorus_import_batch_size' );
		remove_all_filters( 'locale' );
		unset( $GLOBALS['locale'] );

		parent::tear_down();
	}

	/**
	 * Start an import and work through it here.
	 *
	 * @return array<string,mixed>
	 */
	private function import(): array {
		$service = new ImportService();
		$import  = $service->start( Actor::system(), false );

		return $service->run_here( Actor::system(), (string) $import['id'] );
	}

	/**
	 * A fixture post's ID.
	 *
	 * @param string $key Manifest key.
	 */
	private function post( string $key ): int {
		return (int) $this->site['posts'][ $key ];
	}

	public function test_the_preview_reports_the_fixture_and_writes_nothing(): void {
		$before = $this->snapshot();
		$check  = PolylangSite::checksum();
		$report = ( new ImportService() )->preview( Actor::system() )['report'];

		$this->assertSame( $before, $this->snapshot(), 'The preview writes nothing.' );
		$this->assertSame( $check, PolylangSite::checksum() );
		$this->assertSame( array(), $report['blocking'] );
		$this->assertFalse( $report['nothing_to_import'] );

		$languages = array_column( $report['languages'], null, 'code' );
		$this->assertSame( array( 'en', 'de', 'fr' ), array_keys( $languages ), 'In Polylang\'s order (term_group), not the order they were added.' );
		$this->assertSame( array( 'mode' => 'root' ), $languages['en']['edition']['address'] );
		$this->assertSame( '/de/', $languages['de']['address'] );
		$this->assertSame(
			array(
				'mode'   => 'prefix',
				'prefix' => 'de',
			),
			$languages['de']['edition']['address']
		);
		$this->assertSame( 'reuse', $languages['en']['action'] );
		$this->assertSame( 'create', $languages['de']['action'] );
		$this->assertSame( 'live', $languages['de']['state'] );
		$this->assertSame( 'hidden', $languages['fr']['state'], 'An inactive Polylang language stays hidden.' );
		$this->assertSame( 'hide', $languages['de']['edition']['content_policy'], 'German lists show only German pages, as they did with Polylang.' );
		$this->assertSame( 'hide', $languages['fr']['edition']['content_policy'] );
		$this->assertContains( 'German lists show only German pages. Where a page has no German version, the switcher links the German home.', $report['changes'] );
		$this->assertContains( 'The import takes a few seconds. During it, some German pages may not show yet.', $report['changes'] );

		$types = array();
		foreach ( $report['content']['types'] as $type ) {
			$types[ $type['kind'] . ':' . $type['type'] ] = $type;
		}

		$this->assertSame(
			array(
				'en' => array(
					'items'     => 2,
					'published' => 2,
					'drafts'    => 0,
				),
				'de' => array(
					'items'     => 3,
					'published' => 2,
					'drafts'    => 1,
				),
				'fr' => array(
					'items'     => 1,
					'published' => 1,
					'drafts'    => 0,
				),
			),
			$types['post:post']['languages']
		);
		$this->assertSame( 3, $types['post:post']['groups'] );
		$this->assertSame( 2, $types['post:post']['linked_pairs'], 'The German draft is not counted as a linked translation.' );
		$this->assertSame( 1, $types['post:post']['draft_pairs'] );
		$this->assertSame( 2, $types['post:page']['groups'] );
		$this->assertSame( 3, $types['post:page']['linked_pairs'] );
		$this->assertSame( 1, $types['post:product']['groups'] );
		$this->assertSame( 1, $types['term:post_tag']['groups'] );
		$this->assertSame( 2, $types['term:category']['groups'], 'Garden and Polylang\'s own Uncategorized per language.' );
		$this->assertGreaterThanOrEqual( 1, $report['content']['totals']['without_language'] );

		$this->assertSame( 1, count( $report['menus'] ) );
		$this->assertSame( 'primary', $report['menus'][0]['location'] );
		$this->assertSame( $this->site['menus']['main_en'], $report['menus'][0]['menu'] );
		$this->assertSame( 'link', $report['menus'][0]['versions'][0]['action'] );
		$this->assertSame( 2, $report['menus'][0]['switcher_items'] );
		$this->assertSame( 2, $report['strings']['site_texts'] );
		$this->assertSame( 2, $report['strings']['catalogue'] );
		$this->assertSame( 1, $report['media']['texts'] );

		$this->assertContains( 'Every page and post keeps its address and ID.', $report['stays_the_same'] );
		$this->assertContains( 'The language codes stay en, de, and fr, so your theme and snippets that use them keep working.', $report['stays_the_same'] );
		$this->assertContains( 'Pages tell browsers their language with the short code: en-US becomes en, de-DE becomes de, and fr-FR becomes fr. The language links for search engines stay as they are.', $report['changes'] );
		$this->assertContains( 'French stays hidden, as it is inactive in Polylang: only people who work on translations see it.', $report['changes'] );
		$this->assertContains( 'WordPress\'s address rules are refreshed after the import.', $report['outside_changes'] );
		$this->assertStringContainsString( 'browser', implode( ' ', $report['not_taken_over'] ) );
		$this->assertStringContainsString( 'categories and tags and the page order', implode( ' ', $report['not_taken_over'] ) );
		$this->assertStringContainsString( 'deactivate SiteChorus and activate Polylang again', $report['going_back'] );
	}

	public function test_the_import_takes_everything_over_and_verifies_itself(): void {
		$check  = PolylangSite::checksum();
		$import = $this->import();

		$this->assertSame( ImportRecords::STATUS_DONE, $import['status'], (string) wp_json_encode( array( $import['verification'], $import['error'] ) ) );
		$this->assertTrue( $import['verification']['passed'] );
		$this->assertSame( $import['progress']['total'], $import['progress']['done'] );
		$this->assertSame( $check, PolylangSite::checksum(), 'Polylang\'s data is untouched.' );

		$registry = new EditionRegistry();
		$this->assertSame( array( 'en', 'de', 'fr' ), $registry->document()->ids() );
		$this->assertSame( 'en', $registry->main()->id );
		$this->assertTrue( $registry->get( 'de' )->is_live() );
		$this->assertFalse( $registry->get( 'fr' )->is_live() );
		$this->assertSame( 'hide', $registry->get( 'de' )->content_policy );
		$this->assertSame( 'de', $registry->get( 'de' )->language );
		$this->assertSame( 'de_DE', $registry->get( 'de' )->locale );
		$this->assertSame( 'Deutsch', $registry->get( 'de' )->native_name );

		// Every object keeps its ID, slug and address, and is in its language.
		foreach ( $this->site['posts'] as $key => $id ) {
			$post = get_post( $id );
			$this->assertNotNull( $post, $key );
		}

		foreach ( array( 'about_en', 'about_de', 'contact_de', 'tomatoes_de', 'seeds_de', 'hedges_fr' ) as $key ) {
			$this->assertSame( $this->site['permalinks'][ $key ], get_permalink( $this->post( $key ) ), "{$key} keeps its address." );
		}

		$this->assertSame( 'de', $this->edition_of( ObjectRef::post( $this->post( 'about_de' ) ) ) );
		$this->assertSame( 'fr', $this->edition_of( ObjectRef::post( $this->post( 'hedges_fr' ) ) ) );
		$this->assertSame( 'de', $this->edition_of( ObjectRef::term( (int) $this->site['terms']['garden_de'] ) ) );
		$this->assertSame( 'en', $this->stored_edition( ObjectRef::post( $this->post( 'no_language' ) ) ), 'A post without a language joins the main language.' );

		// Groups with the same members, imported and not checked yet.
		$about = GroupMeta::read( ObjectRef::post( $this->post( 'about_de' ) ) );
		$this->assertSame( 'translation', $about['role'] );
		$this->assertSame( GroupMeta::ORIGIN_IMPORTED, $about['origin'] );
		$this->assertSame( $this->post( 'about_en' ), $about['source_id'] );
		$this->assertSame( 'original', GroupMeta::read( ObjectRef::post( $this->post( 'about_en' ) ) )['role'] );
		$this->assert_consistent( ObjectRef::post( $this->post( 'about_fr' ) ) );

		$states = array_column( ( new TranslationState() )->for_object( Actor::system(), ObjectRef::post( $this->post( 'about_en' ) ) )['translations'], 'status', 'edition' );
		$this->assertSame( TranslationState::STATUS_UNKNOWN_BASELINE, $states['de'] );
		$this->assertSame( TranslationState::STATUS_UNKNOWN_BASELINE, $states['fr'] );

		$compost = array_column( ( new TranslationState() )->for_object( Actor::system(), ObjectRef::post( $this->post( 'compost_en' ) ) )['translations'], 'status', 'edition' );
		$this->assertSame( TranslationState::STATUS_DRAFT, $compost['de'] );

		// Without a member in the main language, the earliest published one is the original.
		$this->assertSame( 'original', GroupMeta::read( ObjectRef::post( $this->post( 'hedges_fr' ) ) )['role'] );
		$this->assertSame( $this->post( 'hedges_fr' ), GroupMeta::read( ObjectRef::post( $this->post( 'hedges_de' ) ) )['source_id'] );

		// Menus keep their items and locations; the German menu is the main menu's version.
		$main = (int) $this->site['menus']['main_en'];
		$this->assertSame( array( 'de' => (int) $this->site['menus']['main_de'] ), ( new MenuVersions() )->versions( $main ) );
		$this->assertSame( $main, get_nav_menu_locations()[ PolylangSite::LOCATION ] ?? null );
		$menu  = wp_get_nav_menu_items( $main );
		$items = array_map( static fn ( $item ): int => (int) $item->ID, is_array( $menu ) ? $menu : array() );
		$this->assertSame( array( (int) $this->site['menu_items']['about_en'], (int) $this->site['menu_items']['contact_en'], (int) $this->site['menu_items']['switcher_en'] ), $items );

		// Texts: the site title and tagline in German, the other texts in the catalogue and its file.
		$this->assertSame( 'Gartennotizen', SiteTexts::stored()->text( 'de', 'blogname' ) );
		$this->assertSame( 'Ein kleiner Gartenblog', SiteTexts::stored()->text( 'de', 'blogdescription' ) );
		$file = Compiler::file( 'de', 'polylang' );
		$this->assertFileExists( $file );
		$compiled = WP_Translation_File::create( $file );
		$this->assertNotFalse( $compiled );
		$this->assertSame( 'Weiterlesen', $compiled->translate( 'Read more' ) );
		$this->assertSame( 'Öffnungszeiten', $compiled->translate( 'Opening hours' ) );

		// The image's German texts belong to the original file now.
		$this->assertSame( 'Reife Tomaten am Strauch', \SiteChorus\Media\MediaTextsService::stored( $this->post( 'image_en' ) )->text( 'de', 'alt' ) );

		// The switcher counts as placed, and one activity entry has the counts.
		$this->assertTrue( ( new SettingsStore() )->get()->setup['switcher_placed'] );
		$this->assertContains( 'polylang_imported', $this->activity_actions() );
		$this->assertNotContains( 'linked', $this->activity_actions(), 'The import writes one entry, not one per group.' );

		$record = PolylangRecord::stored();
		$this->assertSame( $import['id'], $record->import_id );
		$this->assertSame( (int) $this->site['languages']['de'], $record->term_ids['de'] );
	}

	public function test_a_second_import_changes_nothing(): void {
		$this->import();
		$before = $this->snapshot();

		$preview = ( new ImportService() )->preview( Actor::system() )['report'];
		$this->assertTrue( $preview['nothing_to_import'] );
		$this->assertSame( array( 'Nothing to import; everything matches.' ), $preview['changes'] );

		$second = $this->import();
		$this->assertSame( ImportRecords::STATUS_DONE, $second['status'] );
		$this->assertSame( 0, $second['counts']['objects_assigned'] );
		$this->assertSame( 0, $second['counts']['groups_linked'] );
		$this->assertSame( 0, $second['counts']['menu_versions'] );
		$this->assertSame( 0, $second['counts']['editions_created'] );

		$after              = $this->snapshot();
		$before['activity'] = $after['activity'];
		$this->assertSame( $before, $after );
	}

	public function test_an_object_with_two_languages_is_reported_and_the_next_import_leaves_it_one_removing_a_duplicate_in_its_group(): void {
		$this->import();

		$contact = $this->post( 'contact_en' );
		$hedges  = $this->post( 'hedges_fr' );
		$note    = $this->post( 'no_language' );

		// Two requests gave each a language at the same moment. Visitors see the first in
		// alphabetical order: English for the contact page, as in Polylang, but German for
		// the French post, and English for the note Polylang has no language for.
		wp_set_object_terms( $contact, array( 'en', 'fr' ), EditionTerms::POST_TAXONOMY, false );
		wp_set_object_terms( $hedges, array( 'de', 'fr' ), EditionTerms::POST_TAXONOMY, false );
		wp_set_object_terms( $note, array( 'en', 'fr' ), EditionTerms::POST_TAXONOMY, false );

		$verification = ( new ImportVerifier() )->verify( ( new ImportPlanner() )->plan( ( new PolylangReader() )->read() ) );
		$problems     = array_map( array( ImportVerifier::class, 'view' ), $verification['problems'] );

		$this->assertFalse( $verification['passed'] );
		$this->assertSame( array_fill( 0, 3, 'sitechorus_polylang_two_languages' ), array_column( $problems, 'code' ), 'One problem each, also where visitors see the language Polylang has, and none that the French post reads as German.' );

		$found = array();
		foreach ( $problems as $problem ) {
			$found[ $problem['objects'][0]['id'] ] = $problem;
		}

		$ids    = array_keys( $found );
		$sorted = $ids;
		sort( $sorted );
		$this->assertSame( $sorted, $ids, 'Posts in ID order.' );
		$this->assertEqualsCanonicalizing( array( $contact, $hedges, $note ), $ids );
		$this->assertSame( array( 'en', 'fr' ), $found[ $contact ]['editions'] );
		$this->assertSame( 'The page "Contact" has two languages: English and French.', $found[ $contact ]['message'] );
		$this->assertSame( self::LINKED_STEP, $found[ $contact ]['next_step']['text'], 'A linked page is settled in its Translations box.' );
		$this->assertSame( array( 'de', 'fr' ), $found[ $hedges ]['editions'] );
		$this->assertSame( 'The post "Tailler les haies" has two languages: German and French.', $found[ $hedges ]['message'] );
		$this->assertSame( "Set its language with \"wp sitechorus set-language post {$note} --edition=<language>\", or with \"PATCH /content/post/{$note}\".", $found[ $note ]['next_step']['text'], 'A post without linked versions is settled with the command or the API.' );

		// The French post is linked to the German one and counts as German, which the German
		// post holds already, and French, its language in Polylang, is free in the group: the
		// repair removes the duplicate, so the import counts and repairs all three.
		$preview = ( new ImportService() )->preview( Actor::system() )['report'];
		$this->assertFalse( $preview['nothing_to_import'] );
		$this->assertContains( '3 items have two languages. The import leaves each only one: its language in Polylang where the import takes it over or where that ends a duplicate, otherwise the one visitors see.', $preview['changes'] );

		$second = $this->import();

		$this->assertSame( ImportRecords::STATUS_DONE, $second['status'], (string) wp_json_encode( array( $second['verification'], $second['error'] ) ) );
		$this->assertTrue( $second['verification']['passed'] );
		$this->assertSame( array( 'en' ), $this->stored_slugs( $contact ) );
		$this->assertSame( array( 'en' ), $this->stored_slugs( $note ), 'Without a language in Polylang, the one visitors saw stays.' );
		$this->assertSame( array( 'fr' ), $this->stored_slugs( $hedges ), 'French, its language in Polylang and the free place in its group.' );
		$this->assert_consistent( ObjectRef::post( $hedges ) );

		$group    = (string) GroupMeta::read( ObjectRef::post( $hedges ) )['group'];
		$editions = array();
		foreach ( GroupMeta::member_ids( 'post', $group ) as $id ) {
			$editions[] = $this->stored_slugs( $id );
		}
		sort( $editions );
		$this->assertSame( array( array( 'de' ), array( 'fr' ) ), $editions, 'One member per language again.' );

		$lines = array_values(
			array_filter(
				( new ActivityLog() )->recent( Actor::system(), 200 ),
				static fn ( array $entry ): bool => 'extra_language_removed' === $entry['action']
			)
		);

		$sentences = array_map( array( Labels::class, 'activity_sentence' ), $lines );
		sort( $sentences );
		$this->assertSame(
			array(
				'SiteChorus moved the post "Tailler les haies" to French (it was in German). It had two languages.',
				'The page "Contact" had two languages. It is now in English only.',
				'The post "A note without a language" had two languages. It is now in English only.',
			),
			$sentences,
			'One line each, as Activity shows it.'
		);
		$this->assertEqualsCanonicalizing( array( $contact, $hedges, $note ), array_column( array_column( $lines, 'object' ), 'id' ) );

		$third = ( new ImportService() )->preview( Actor::system() )['report'];
		$this->assertTrue( $third['nothing_to_import'], 'Repaired once, and nothing is counted again.' );
	}

	public function test_a_linked_object_keeps_the_language_visitors_see_when_no_other_member_has_it(): void {
		$this->import();

		$hedges = $this->post( 'hedges_fr' );

		// Visitors see English, which no other member of its group has: a move to French
		// would remove no duplicate, so the group rules keep it until a person settles it.
		wp_set_object_terms( $hedges, array( 'en', 'fr' ), EditionTerms::POST_TAXONOMY, false );

		$this->assertFalse( ImportPlanner::may_repair( 'post', $hedges, 'fr', new ContentState(), new Members(), 'fr' ) );

		$preview = ( new ImportService() )->preview( Actor::system() )['report'];
		$this->assertTrue( $preview['nothing_to_import'], 'The preview counts no repair the import does not make.' );

		$second = $this->import();

		$this->assertSame( ImportRecords::STATUS_DONE_WITH_PROBLEMS, $second['status'] );
		$this->assertSame( array( 'en', 'fr' ), $this->stored_slugs( $hedges ) );
		$left = array_map( array( ImportVerifier::class, 'view' ), $second['verification']['problems'] );
		$this->assertSame( array( 'sitechorus_polylang_two_languages' ), array_column( $left, 'code' ) );
		$this->assertSame( self::LINKED_STEP, $left[0]['next_step']['text'] );
	}

	public function test_a_linked_object_never_moves_to_a_language_another_member_has(): void {
		$this->import();

		$german = $this->post( 'hedges_de' );
		$hedges = $this->post( 'hedges_fr' );
		$winter = self::factory()->post->create( array( 'post_title' => 'Haies en hiver' ) );

		// A person linked another post to the group in English, and two requests at the
		// same moment put that one in French and gave the French post German as well.
		( new TranslationGroups() )->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $german ),
				array( 'id' => $hedges ),
				array(
					'id'      => $winter,
					'edition' => 'en',
				),
			)
		);
		wp_set_object_terms( $winter, array( 'fr' ), EditionTerms::POST_TAXONOMY, false );
		wp_set_object_terms( $hedges, array( 'de', 'fr' ), EditionTerms::POST_TAXONOMY, false );

		// German, which visitors see, is the German post's too, but French is taken: a move
		// there would only make another duplicate, and keeping German would keep this one.
		$this->assertFalse( ImportPlanner::may_repair( 'post', $hedges, 'fr', new ContentState(), new Members(), 'fr' ) );
		$this->assertFalse( ImportPlanner::may_repair( 'post', $hedges, 'de', new ContentState(), new Members(), 'fr' ), 'Keeping the language visitors see would keep the duplicate.' );

		$preview = ( new ImportService() )->preview( Actor::system() )['report'];
		$second  = $this->import();

		$this->assertSame( array( 'de', 'fr' ), $this->stored_slugs( $hedges ), 'Both terms stay for a person to settle.' );
		$this->assertEmpty( preg_grep( '/two languages/', $preview['changes'] ), 'The preview counts no repair the import does not make.' );
		$left = array_values( array_filter( array_map( array( ImportVerifier::class, 'view' ), $second['verification']['problems'] ), static fn ( array $problem ): bool => 'sitechorus_polylang_two_languages' === $problem['code'] ) );
		$this->assertCount( 1, $left );
		$this->assertSame( $hedges, $left[0]['objects'][0]['id'] );
		$this->assertSame( self::LINKED_STEP, $left[0]['next_step']['text'] );
	}

	public function test_a_member_whose_version_in_the_language_visitors_see_is_in_the_trash_moves_to_its_language_in_polylang(): void {
		$this->import();

		$german = $this->post( 'hedges_de' );
		$hedges = $this->post( 'hedges_fr' );

		// Two requests gave the French post German as well, so visitors see German, and the
		// German post went to the trash. Polylang's list leaves the trashed post out, so the
		// import skips the group, which still holds it: the French post keeps French, its
		// language in Polylang and the free place in its group, which ends the duplicate.
		wp_set_object_terms( $hedges, array( 'de', 'fr' ), EditionTerms::POST_TAXONOMY, false );
		wp_trash_post( $german );

		$preview = ( new ImportService() )->preview( Actor::system() )['report'];
		$second  = $this->import();

		$this->assertContains( '1 item has two languages. The import leaves it only one: its language in Polylang where the import takes it over or where that ends a duplicate, otherwise the one visitors see.', $preview['changes'] );
		$this->assertSame( array( 'fr' ), $this->stored_slugs( $hedges ) );
		$this->assertSame( array( 'de' ), $this->stored_slugs( $german ) );
		$this->assertSame( 'trash', get_post_status( $german ), 'Still in the trash.' );
		$this->assertSame( GroupMeta::read( ObjectRef::post( $german ) )['group'], GroupMeta::read( ObjectRef::post( $hedges ) )['group'], 'Still linked.' );
		$this->assertNotContains( 'sitechorus_polylang_two_languages', array_column( $second['verification']['problems'], 'code' ) );
		$this->assertSame(
			array( 'SiteChorus moved the post "Tailler les haies" to French (it was in German). It had two languages.' ),
			array_map(
				array( Labels::class, 'activity_sentence' ),
				array_values(
					array_filter(
						( new ActivityLog() )->recent( Actor::system(), 200 ),
						static fn ( array $entry ): bool => 'extra_language_removed' === $entry['action']
					)
				)
			)
		);
		$this->assertEmpty( preg_grep( '/two languages/', ( new ImportService() )->preview( Actor::system() )['report']['changes'] ), 'Repaired once.' );
	}

	public function test_a_member_in_the_trash_whose_language_visitors_see_is_another_members_keeps_both_languages(): void {
		$this->import();

		$german = $this->post( 'hedges_de' );
		$hedges = $this->post( 'hedges_fr' );

		// The French post has German as well and is in the trash, where Polylang's list
		// leaves it out. Keeping German, which visitors see, would give the group two
		// German members, so the import changes nothing and names the step that works.
		wp_set_object_terms( $hedges, array( 'de', 'fr' ), EditionTerms::POST_TAXONOMY, false );
		wp_trash_post( $hedges );

		$preview = ( new ImportService() )->preview( Actor::system() )['report'];
		$second  = $this->import();

		$this->assertEmpty( preg_grep( '/two languages/', $preview['changes'] ), 'The preview counts no repair the import does not make.' );
		$this->assertSame( array( 'de', 'fr' ), $this->stored_slugs( $hedges ), 'Both terms stay.' );
		$this->assertSame( array( 'de' ), $this->stored_slugs( $german ) );
		$this->assertSame( ImportRecords::STATUS_DONE_WITH_PROBLEMS, $second['status'] );
		$left = array_values( array_filter( array_map( array( ImportVerifier::class, 'view' ), $second['verification']['problems'] ), static fn ( array $problem ): bool => 'sitechorus_polylang_two_languages' === $problem['code'] ) );
		$this->assertCount( 1, $left );
		$this->assertSame( $hedges, $left[0]['objects'][0]['id'] );
		$this->assertSame( 'Restore it from the trash, then choose its language in its Translations box. To give it another language than the one visitors see, unlink it there first.', $left[0]['next_step']['text'] );
		$this->assertNotContains( 'extra_language_removed', array_column( ( new ActivityLog() )->recent( Actor::system(), 200 ), 'action' ) );
	}

	public function test_two_members_that_share_a_language_no_other_member_has_each_keep_their_language_in_polylang(): void {
		$this->import();

		$english = $this->post( 'about_en' );
		$french  = $this->post( 'about_fr' );
		$german  = $this->post( 'about_de' );

		// The group has no German page any more, and two requests gave both other pages German
		// as well, so visitors see German on both. Judged against the group before the import,
		// each move ends the duplicate; the first must not take away the second one's reason.
		( new TranslationGroups() )->unlink( Actor::system(), ObjectRef::post( $german ) );
		wp_delete_post( $german, true );
		wp_set_object_terms( $english, array( 'de', 'en' ), EditionTerms::POST_TAXONOMY, false );
		wp_set_object_terms( $french, array( 'de', 'fr' ), EditionTerms::POST_TAXONOMY, false );
		$group = GroupMeta::read( ObjectRef::post( $english ) )['group'];

		$preview = ( new ImportService() )->preview( Actor::system() )['report'];
		$second  = $this->import();

		$this->assertContains( '2 items have two languages. The import leaves each only one: its language in Polylang where the import takes it over or where that ends a duplicate, otherwise the one visitors see.', $preview['changes'] );
		$this->assertSame( array( 'en' ), $this->stored_slugs( $english ) );
		$this->assertSame( array( 'fr' ), $this->stored_slugs( $french ) );
		$this->assertSame( ImportRecords::STATUS_DONE, $second['status'], (string) wp_json_encode( $second['verification'] ) );
		$this->assertSame( $group, GroupMeta::read( ObjectRef::post( $english ) )['group'], 'Still linked.' );
		$this->assertSame( $group, GroupMeta::read( ObjectRef::post( $french ) )['group'] );
		$this->assertCount(
			2,
			array_filter(
				( new ActivityLog() )->recent( Actor::system(), 200 ),
				static fn ( array $entry ): bool => 'extra_language_removed' === $entry['action']
			),
			'The preview counts exactly the repairs the import makes.'
		);
		$this->assertTrue( ( new ImportService() )->preview( Actor::system() )['report']['nothing_to_import'] );
	}

	public function test_one_import_settles_a_group_where_one_member_moves_away_from_the_language_another_keeps(): void {
		$this->import();

		$german = $this->post( 'about_de' );
		$french = $this->post( 'about_fr' );

		// Two requests gave each of the two pages the other one's language, so visitors see
		// German on both: the French page moves to French, and the German page keeps German.
		wp_set_object_terms( $german, array( 'de', 'fr' ), EditionTerms::POST_TAXONOMY, false );
		wp_set_object_terms( $french, array( 'de', 'fr' ), EditionTerms::POST_TAXONOMY, false );

		$preview = ( new ImportService() )->preview( Actor::system() )['report'];
		$second  = $this->import();

		$this->assertNotEmpty( preg_grep( '/^2 items have two languages\./', $preview['changes'] ) );
		$this->assertSame( array( 'de' ), $this->stored_slugs( $german ) );
		$this->assertSame( array( 'fr' ), $this->stored_slugs( $french ) );
		$this->assertSame( ImportRecords::STATUS_DONE, $second['status'], (string) wp_json_encode( $second['verification'] ) );
		$this->assertSame( 2, $this->repairs() );
		$this->assertTrue( ( new ImportService() )->preview( Actor::system() )['report']['nothing_to_import'], 'One import was enough.' );
	}

	public function test_the_preview_counts_a_member_in_the_trash_that_keeps_its_language_once_another_moves_away(): void {
		$this->import();

		$german = $this->post( 'hedges_de' );
		$french = $this->post( 'hedges_fr' );

		// The French post moves to French, so the German one in the trash is the only German
		// member left and keeps German alone.
		wp_set_object_terms( $german, array( 'de', 'en' ), EditionTerms::POST_TAXONOMY, false );
		wp_set_object_terms( $french, array( 'de', 'fr' ), EditionTerms::POST_TAXONOMY, false );
		wp_trash_post( $german );

		$preview = ( new ImportService() )->preview( Actor::system() )['report'];
		$this->import();

		$this->assertNotEmpty( preg_grep( '/^2 items have two languages\./', $preview['changes'] ) );
		$this->assertSame( array( 'de' ), $this->stored_slugs( $german ) );
		$this->assertSame( array( 'fr' ), $this->stored_slugs( $french ) );
		$this->assertSame( 2, $this->repairs(), 'The preview counts exactly the repairs the import makes.' );
	}

	public function test_the_preview_counts_a_repair_the_import_makes_once_it_translates_the_type_again(): void {
		$this->import();

		$note = $this->post( 'no_language' );

		// Posts are no longer translated, and a post Polylang has no language for has two terms.
		( new SettingsService() )->update( Actor::system(), array( 'translatable_post_types' => array( 'page' ) ) );
		wp_set_object_terms( $note, array( 'en', 'fr' ), EditionTerms::POST_TAXONOMY, false );

		$this->assertContains( 'post', ( new ImportPlanner() )->plan( ( new PolylangReader() )->read() )->post_types, 'The import translates posts again first.' );

		$preview = ( new ImportService() )->preview( Actor::system() )['report'];
		$this->assertContains( '1 item has two languages. The import leaves it only one: its language in Polylang where the import takes it over or where that ends a duplicate, otherwise the one visitors see.', $preview['changes'] );

		$second = $this->import();

		$this->assertSame( ImportRecords::STATUS_DONE, $second['status'], (string) wp_json_encode( $second['verification'] ) );
		$this->assertSame( array( 'en' ), $this->stored_slugs( $note ) );
		$this->assertSame(
			array( 'The post "A note without a language" had two languages. It is now in English only.' ),
			array_map(
				array( Labels::class, 'activity_sentence' ),
				array_values(
					array_filter(
						( new ActivityLog() )->recent( Actor::system(), 200 ),
						static fn ( array $entry ): bool => 'extra_language_removed' === $entry['action']
					)
				)
			)
		);
	}

	public function test_the_preview_does_not_count_a_repair_whose_move_would_take_another_address(): void {
		global $wpdb;

		$this->import();

		$hedges = $this->post( 'hedges_fr' );
		$taken  = self::factory()->post->create( array( 'post_title' => 'Haies au printemps' ) );
		( new EditionAssignments() )->assign( Actor::system(), ObjectRef::post( $taken ), 'fr' );

		// Two requests gave the French post German as well, so visitors see German, and
		// another French post holds its address in French now: moving it back to French
		// would give two French posts one address, so the import leaves it to a person.
		wp_set_object_terms( $hedges, array( 'de', 'fr' ), EditionTerms::POST_TAXONOMY, false );
		$wpdb->update( $wpdb->posts, array( 'post_name' => (string) get_post_field( 'post_name', $hedges ) ), array( 'ID' => $taken ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The address taken as a person's edit elsewhere would take it.
		clean_post_cache( $taken );

		$this->assertFalse( ImportPlanner::may_repair( 'post', $hedges, 'fr', new ContentState(), new Members(), 'fr' ) );

		$preview = ( new ImportService() )->preview( Actor::system() )['report'];
		$this->assertTrue( $preview['nothing_to_import'], 'The preview counts no repair the import does not make.' );

		$second = $this->import();

		$this->assertSame( ImportRecords::STATUS_DONE_WITH_PROBLEMS, $second['status'] );
		$this->assertSame( array( 'de', 'fr' ), $this->stored_slugs( $hedges ), 'Left as it was.' );
		$this->assertSame( array( 'fr' ), $this->stored_slugs( $taken ) );
		$this->assertContains( 'sitechorus_polylang_two_languages', array_column( $second['verification']['problems'], 'code' ) );
		$this->assertNotContains(
			'extra_language_removed',
			array_column( ( new ActivityLog() )->recent( Actor::system(), 200 ), 'action' )
		);
	}

	public function test_a_repair_in_a_group_a_person_linked_keeps_the_language_visitors_see(): void {
		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'fr', 'French' );

		$german = $this->post( 'hedges_de' );
		$hedges = $this->post( 'hedges_fr' );
		$french = self::factory()->post->create( array( 'post_title' => 'Haies en hiver' ) );

		// A person linked the French post, still in English for SiteChorus, with its German
		// version and another French post. Then two requests gave it French as well:
		// visitors see English.
		( new TranslationGroups() )->link(
			Actor::system(),
			'post',
			array(
				array(
					'id'      => $german,
					'edition' => 'de',
				),
				array( 'id' => $hedges ),
				array(
					'id'      => $french,
					'edition' => 'fr',
				),
			)
		);
		wp_set_object_terms( $hedges, array( 'en', 'fr' ), EditionTerms::POST_TAXONOMY, false );

		$preview = ( new ImportService() )->preview( Actor::system() )['report'];
		$import  = $this->import();

		$this->assertSame( array( 'en' ), $this->stored_slugs( $hedges ), 'The import skips the group, so the post keeps English, the language visitors see, not French as in Polylang.' );
		$this->assertSame( ImportRecords::STATUS_DONE_WITH_PROBLEMS, $import['status'], 'The group a person linked differently stays and is reported.' );
		$this->assertContains( '1 item has two languages. The import leaves it only one: its language in Polylang where the import takes it over or where that ends a duplicate, otherwise the one visitors see.', $preview['changes'] );

		$group    = (string) GroupMeta::read( ObjectRef::post( $hedges ) )['group'];
		$editions = array();
		foreach ( GroupMeta::member_ids( 'post', $group ) as $id ) {
			$editions[ $id ] = $this->stored_slugs( $id );
		}
		ksort( $editions );
		$expected = array(
			$german => array( 'de' ),
			$hedges => array( 'en' ),
			$french => array( 'fr' ),
		);
		ksort( $expected );
		$this->assertSame( $expected, $editions, 'One member per language.' );

		$this->assertNotContains( 'sitechorus_polylang_two_languages', array_column( $import['verification']['problems'], 'code' ) );
		$lines = array_values(
			array_filter(
				( new ActivityLog() )->recent( Actor::system(), 200 ),
				static fn ( array $entry ): bool => 'extra_language_removed' === $entry['action']
			)
		);
		$this->assertSame( array( 'The post "Tailler les haies" had two languages. It is now in English only.' ), array_map( array( Labels::class, 'activity_sentence' ), $lines ) );
	}

	public function test_objects_with_two_languages_the_plan_does_not_reach_keep_the_language_visitors_see(): void {
		$this->import();

		// Two requests at the same moment gave each a second language: a post in the trash,
		// which the import reads nothing of, and a synced pattern, a type Polylang never
		// translated and SiteChorus does.
		$trashed = self::factory()->post->create(
			array(
				'post_title'  => 'Old plans',
				'post_status' => 'trash',
			)
		);
		$pattern = self::factory()->post->create(
			array(
				'post_type'   => 'wp_block',
				'post_title'  => 'Opening hours',
				'post_status' => 'publish',
			)
		);
		wp_set_object_terms( $trashed, array( 'en', 'fr' ), EditionTerms::POST_TAXONOMY, false );
		wp_set_object_terms( $pattern, array( 'de', 'fr' ), EditionTerms::POST_TAXONOMY, false );

		$preview = ( new ImportService() )->preview( Actor::system() )['report'];
		$second  = $this->import();

		$this->assertSame( array( 'en' ), $this->stored_slugs( $trashed ) );
		$this->assertSame( array( 'de' ), $this->stored_slugs( $pattern ) );
		$this->assertSame( ImportRecords::STATUS_DONE, $second['status'], (string) wp_json_encode( $second['verification'] ) );
		$this->assertTrue( $second['verification']['passed'] );
		$this->assertFalse( $preview['nothing_to_import'] );
		$this->assertContains( '2 items have two languages. The import leaves each only one: its language in Polylang where the import takes it over or where that ends a duplicate, otherwise the one visitors see.', $preview['changes'], 'The preview counts the repairs the import makes.' );
		$this->assert_consistent( ObjectRef::post( $pattern ) );
		$this->assertSame( 'trash', get_post_status( $trashed ), 'Still in the trash.' );

		$repaired = array_column(
			array_column(
				array_filter(
					( new ActivityLog() )->recent( Actor::system(), 200 ),
					static fn ( array $entry ): bool => 'extra_language_removed' === $entry['action']
				),
				'object'
			),
			'id'
		);
		$this->assertEqualsCanonicalizing( array( $trashed, $pattern ), $repaired, 'One Activity line each.' );

		$third = ( new ImportService() )->preview( Actor::system() )['report'];
		$this->assertTrue( $third['nothing_to_import'] );
	}

	public function test_an_object_left_with_two_languages_gets_the_step_that_settles_it(): void {
		$this->import();

		$linked   = $this->post( 'hedges_fr' );
		$unlinked = $this->post( 'no_language' );
		$step     = static fn ( int $id ): string => ImportVerifier::view(
			array(
				'code'     => 'sitechorus_polylang_two_languages',
				'objects'  => array( ObjectRef::post( $id )->to_array() ),
				'editions' => array( 'de', 'fr' ),
			)
		)['next_step']['text'];

		$this->assertSame( self::LINKED_STEP, $step( $linked ) );
		$this->assertSame( "Set its language with \"wp sitechorus set-language post {$unlinked} --edition=<language>\", or with \"PATCH /content/post/{$unlinked}\".", $step( $unlinked ) );

		wp_trash_post( $linked );
		wp_trash_post( $unlinked );

		$this->assertSame( 'Restore it from the trash, then choose its language in its Translations box. To give it another language than the one visitors see, unlink it there first.', $step( $linked ) );
		$this->assertSame( "Restore it from the trash, then set its language with \"wp sitechorus set-language post {$unlinked} --edition=<language>\", or with \"PATCH /content/post/{$unlinked}\".", $step( $unlinked ) );

		// Once posts are no longer translated, the next import repairs neither until they are again.
		( new SettingsService() )->update( Actor::system(), array( 'translatable_post_types' => array( 'page' ) ) );

		$type_step = 'SiteChorus no longer translates its type. Add the type under SiteChorus → Settings → Content, "What gets translated", then start the import again.';
		$this->assertSame( $type_step, $step( $linked ) );
		$this->assertSame( $type_step, $step( $unlinked ) );
	}

	/**
	 * How many objects with two languages an import left only one.
	 *
	 * @return int
	 */
	private function repairs(): int {
		return count(
			array_filter(
				( new ActivityLog() )->recent( Actor::system(), 200 ),
				static fn ( array $entry ): bool => 'extra_language_removed' === $entry['action']
			)
		);
	}

	/**
	 * The language slugs stored for a post, in alphabetical order, read past every cache.
	 *
	 * @param int $post_id Post.
	 * @return list<string>
	 */
	private function stored_slugs( int $post_id ): array {
		global $wpdb;

		$slugs = $wpdb->get_col( $wpdb->prepare( "SELECT t.slug FROM {$wpdb->term_relationships} tr JOIN {$wpdb->term_taxonomy} tt USING (term_taxonomy_id) JOIN {$wpdb->terms} t USING (term_id) WHERE tr.object_id = %d AND tt.taxonomy = %s ORDER BY t.slug", $post_id, EditionTerms::POST_TAXONOMY ) );

		return array_values( array_map( 'strval', $slugs ) );
	}

	public function test_the_chosen_content_policies_are_stored_on_the_import_and_used_by_every_batch(): void {
		add_filter( 'sitechorus_import_batch_size', static fn (): int => 5 );

		$service = new ImportService();
		$preview = $service->preview( Actor::system(), array( 'de' => 'fallback' ) )['report'];
		$this->assertSame( 'fallback', array_column( $preview['languages'], null, 'code' )['de']['edition']['content_policy'], 'The dry run shows the choice.' );
		$this->assertContains( 'German lists show the English page where a German one is missing. Search engines are asked not to index German pages that show only English content.', $preview['changes'] );

		$import = $service->start( Actor::system(), false, array( 'de' => 'fallback' ) );
		$record = ( new ImportRecords() )->find( (string) $import['id'] );

		$this->assertIsArray( $record );
		$this->assertSame(
			array(
				'de' => 'fallback',
				'fr' => 'hide',
			),
			$record['content_policies'],
			'Every other language is stored with its policy, the default included.'
		);
		$this->assertNull( ( new EditionRegistry() )->find( 'de' ), 'Nothing is written when the import starts.' );

		// Each batch runs as its own request would: it plans again from Polylang's data and the record.
		$first = ( new ImportRunner() )->run( (string) $import['id'], false );
		$this->assertIsArray( $first );
		$this->assertSame( 'content', $first['step'] );
		$this->assertSame( 'fallback', ( new EditionRegistry() )->get( 'de' )->content_policy );
		$this->assertSame( 'hide', ( new EditionRegistry() )->get( 'fr' )->content_policy );

		$done = $service->run_here( Actor::system(), (string) $import['id'] );
		$this->assertSame( ImportRecords::STATUS_DONE, $done['status'] );
		$this->assertSame( 'fallback', ( new EditionRegistry() )->get( 'de' )->content_policy );

		// A second import keeps the language's policy unless it names another.
		$this->assertTrue( $service->preview( Actor::system() )['report']['nothing_to_import'] );
	}

	public function test_content_policies_must_be_hide_or_fallback_for_a_language_besides_the_main_one(): void {
		foreach ( array( array( 'de' => 'sometimes' ), array( 'en' => 'hide' ), array( 'nl' => 'hide' ) ) as $policies ) {
			try {
				( new ImportService() )->start( Actor::system(), false, $policies );
				$this->fail( 'The import started with ' . (string) wp_json_encode( $policies ) );
			} catch ( ServiceError $error ) {
				$this->assertSame( 'sitechorus_invalid_content_policy', $error->error_code );
				$this->assertSame( 'Name only these languages, each with hide or fallback: de, fr.', $error->details['next_step']['text'] );
			}
		}

		$this->assertNull( ( new ImportService() )->running() );
	}

	public function test_starting_switches_polylang_off_and_drops_its_address_rules(): void {
		update_option( 'active_plugins', array( 'polylang/polylang.php' ) );
		update_option( 'rewrite_rules', array( '^de/blog/?$' => 'index.php?lang=de&pagename=blog' ) );
		$this->assertTrue( PolylangDetector::decide_waiting() );

		( new ImportService() )->start( Actor::system(), false );

		$this->assertSame( array(), get_option( 'active_plugins' ), 'Polylang is switched off; its data stays.' );
		$this->assertFalse( get_option( 'rewrite_rules' ), 'The rules Polylang wrote are gone, so the next request builds them.' );
		$this->assertFalse( PolylangDetector::waiting_for_import() );

		// The next request builds the rules without Polylang's.
		$rules = $GLOBALS['wp_rewrite']->wp_rewrite_rules();
		$this->assertIsArray( $rules );
		$this->assertNotEmpty( $rules );
		$this->assertArrayNotHasKey( '^de/blog/?$', $rules );
		$this->assertFalse( PolylangDetector::decide_waiting(), 'A started import ends the waiting.' );
	}

	public function test_an_interrupted_import_continues_from_its_record(): void {
		add_filter( 'sitechorus_import_batch_size', static fn (): int => 5 );

		$service = new ImportService();
		$import  = $service->start( Actor::system(), false );
		$first   = ( new ImportRunner() )->run( (string) $import['id'], false );

		$this->assertIsArray( $first );
		$this->assertSame( ImportRecords::STATUS_RUNNING, $first['status'] );
		$this->assertSame( 'content', $first['step'] );
		$this->assertGreaterThan( 0, $first['progress']['done'] );
		$this->assertLessThan( $first['progress']['total'], $first['progress']['done'] );

		$this->assertSame( (string) $import['id'], $service->running() );

		try {
			$service->start( Actor::system(), false );
			$this->fail( 'A second import was started while one runs.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_import_running', $error->error_code );
			$this->assertSame( $import['id'], $error->details['import'] );
		}

		$done = $service->run_here( Actor::system(), (string) $import['id'] );
		$this->assertSame( ImportRecords::STATUS_DONE, $done['status'] );
		$this->assertTrue( $done['verification']['passed'] );
		$this->assertSame( array( 'en', 'de', 'fr' ), ( new EditionRegistry() )->document()->ids() );
	}

	public function test_with_indexnow_on_a_language_the_import_makes_live_goes_out_once_its_pages_are_in(): void {
		( new SettingsService() )->update( Actor::system(), array( 'indexnow' => array( 'enabled' => true ) ) );
		add_filter( 'sitechorus_import_batch_size', static fn (): int => 1 );
		$fake = new FakeIndexNow();
		$fake->install();
		HttpRecorder::reset();
		$send = static function (): void {
			$state               = IndexNowState::get();
			$state['sent_at']    = null;
			$state['wait_until'] = null;
			IndexNowState::save( $state );
			( new IndexNowRun() )->run();
		};

		$service = new ImportService();
		$import  = $service->start( Actor::system(), false );
		$first   = ( new ImportRunner() )->run( (string) $import['id'], false );
		$this->assertIsArray( $first );
		$this->assertSame( 'content', $first['step'], 'The import still moves pages in.' );
		$this->assertArrayHasKey( 'de', ( new IndexNowQueue() )->all()['launches'], 'Making German live queued its launch.' );

		// The send is due a few minutes after the launch, and a large import takes longer.
		$send();
		$this->assertSame( array(), $fake->requests, 'The launch waits for the import.' );
		$this->assertArrayHasKey( 'de', ( new IndexNowQueue() )->all()['launches'] );

		$this->assertSame( ImportRecords::STATUS_DONE, $service->run_here( Actor::system(), (string) $import['id'] )['status'] );

		// One launch per host and run: every language the import made live goes out in turn.
		$runs = 0;
		while ( $runs < 3 && array() !== ( new IndexNowQueue() )->all()['launches'] ) {
			$send();
			++$runs;
		}

		$by_home = array_column( array_map( static fn ( array $urls ): array => array( $urls[0] ?? '', $urls ), $fake->url_lists() ), 1, 0 );
		$this->assertArrayHasKey( home_url( '/de/' ), $by_home, 'German went out with its home first.' );
		$imported = $by_home[ home_url( '/de/' ) ];

		// A launch of the finished German, for comparison.
		( new IndexNowQueue() )->add_launch( 'de' );
		$send();
		$fake->uninstall();

		$this->assertSame( $fake->url_lists()[ count( $fake->requests ) - 1 ], $imported, 'Every German address went out with the launch.' );
		$this->assertGreaterThan( 1, count( $imported ) );
	}

	public function test_a_link_a_person_made_is_kept_and_reported(): void {
		$this->add_edition( 'de', 'German' );
		( new TranslationGroups() )->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $this->post( 'about_en' ) ),
				array(
					'id'      => $this->post( 'contact_de' ),
					'edition' => 'de',
				),
			)
		);
		$group = GroupMeta::read( ObjectRef::post( $this->post( 'about_en' ) ) )['group'];

		$report  = ( new ImportService() )->preview( Actor::system() )['report'];
		$skipped = array_column( array_column( $report['skipped'], 'object' ), 'id' );

		$this->assertContains( $this->post( 'about_en' ), $skipped );
		$this->assertContains( $this->post( 'contact_de' ), $skipped );
		$about = array_values( array_filter( $report['skipped'], fn ( array $item ): bool => $item['object']['id'] === $this->post( 'about_en' ) ) )[0];
		$this->assertSame( 'linked_differently', $about['reason'] );
		$this->assertSame( 'en', $about['polylang']['edition'] );
		$this->assertStringContainsString( 'Kontakt', $about['message'], 'The sentence names both sides.' );

		$import = $this->import();
		$this->assertSame( ImportRecords::STATUS_DONE_WITH_PROBLEMS, $import['status'] );
		$this->assertSame( $group, GroupMeta::read( ObjectRef::post( $this->post( 'about_en' ) ) )['group'], 'The person\'s link stays.' );
		$this->assertSame( GroupMeta::ORIGIN_HUMAN, GroupMeta::read( ObjectRef::post( $this->post( 'contact_de' ) ) )['origin'] );
		$this->assertContains( 'sitechorus_polylang_group_differs', array_column( $import['verification']['problems'], 'code' ) );
		$this->assertNotSame( '', $import['verification']['problems'][0]['next_step']['text'] );

		// Everything else still came over.
		$this->assertSame( 'imported', GroupMeta::read( ObjectRef::post( $this->post( 'tomatoes_de' ) ) )['origin'] );
	}

	public function test_the_background_assignment_stands_still_until_the_import_is_done(): void {
		$german = $this->post( 'about_de' );

		// Activated on a site Polylang runs: nothing has a SiteChorus language, and the first batch is queued.
		$this->use_main_edition( 'en_US' );
		as_unschedule_all_actions( Backfill::HOOK, array(), ScheduledEvents::ACTION_GROUP );
		update_option( 'active_plugins', array( 'polylang/polylang.php' ) );
		$this->assertTrue( PolylangDetector::decide_waiting() );

		$backfill = new Backfill();
		$backfill->start_for_new_types();
		$this->assertContains( 'post:page', $backfill->pending() );
		$this->assertFalse( as_next_scheduled_action( Backfill::HOOK, array(), ScheduledEvents::ACTION_GROUP ), 'No batch is queued while the site waits.' );

		// The batch that WP-Cron runs next to the import writes no language beside Polylang's.
		$this->assertSame( 0, $backfill->run_batch() );
		$this->assertNull( $this->stored_edition( ObjectRef::post( $german ) ) );
		$this->assertContains( 'post:page', $backfill->pending() );

		// Nor while the import works.
		$service = new ImportService();
		$import  = $service->start( Actor::system(), false );
		$this->assertFalse( PolylangDetector::waiting_for_import() );
		$this->assertSame( 0, $backfill->run_batch() );
		$this->assertNull( $this->stored_edition( ObjectRef::post( $german ) ) );

		$import = $service->run_here( Actor::system(), (string) $import['id'] );
		$this->assertSame( ImportRecords::STATUS_DONE, $import['status'], (string) wp_json_encode( array( $import['verification'], $import['error'] ) ) );
		$this->assertSame( 'de', $this->stored_edition( ObjectRef::post( $german ) ) );

		// The import starts the batches again for what it did not place.
		$this->assertNotFalse( as_next_scheduled_action( Backfill::HOOK, array(), ScheduledEvents::ACTION_GROUP ) );
		$backfill->run_batch();
		$this->assertSame( 'de', $this->stored_edition( ObjectRef::post( $german ) ), 'A later batch leaves the imported language.' );
	}

	public function test_an_import_that_stops_starts_the_background_assignment_again(): void {
		$service = new ImportService();
		$import  = $service->start( Actor::system(), false );

		update_option(
			Backfill::STATE_OPTION,
			array(
				'covered' => array( 'post:page' ),
				'pending' => array( 'post:page' ),
			),
			false
		);
		as_unschedule_all_actions( Backfill::HOOK, array(), ScheduledEvents::ACTION_GROUP );

		add_filter(
			'sitechorus_import_batch_size',
			static function (): int {
				throw new RuntimeException( 'The site broke.' );
			}
		);

		$import = $service->run_here( Actor::system(), (string) $import['id'] );

		$this->assertSame( ImportRecords::STATUS_FAILED, $import['status'] );
		$this->assertNotFalse( as_next_scheduled_action( Backfill::HOOK, array(), ScheduledEvents::ACTION_GROUP ), 'What the import did not reach still gets the main language.' );
	}

	public function test_the_main_language_takes_polylangs_code(): void {
		$this->use_main_edition( 'en_GB' );
		$this->assertSame( 'en-gb', ( new EditionRegistry() )->main()->id );
		( new Backfill() )->start_for_new_types();
		( new Backfill() )->run_batch();
		$this->assertSame( 'en-gb', $this->stored_edition( ObjectRef::post( $this->post( 'about_en' ) ) ) );

		$report = ( new ImportService() )->preview( Actor::system() )['report'];
		$this->assertSame( array(), $report['blocking'] );
		$this->assertStringContainsString( 'becomes en (it is en-gb now)', implode( ' ', $report['changes'] ) );

		$import = $this->import();
		$this->assertSame( ImportRecords::STATUS_DONE, $import['status'], (string) wp_json_encode( array( $import['verification'], $import['error'] ) ) );

		$document = ( new EditionsStore() )->load();
		$this->assertNotNull( $document );
		$this->assertSame( 'en', $document->main_edition );
		$this->assertSame( array( 'en', 'de', 'fr' ), $document->ids() );
		$this->assertSame( 'en_US', $document->get( 'en' )->locale, 'The locale is Polylang\'s.' );
		$this->assertSame( 'en', $document->get( 'en' )->language );

		foreach ( array( EditionTerms::POST_TAXONOMY, EditionTerms::TERM_TAXONOMY ) as $taxonomy ) {
			$this->assertInstanceOf( \WP_Term::class, get_term_by( 'slug', 'en', $taxonomy ), $taxonomy );
			$this->assertFalse( get_term_by( 'slug', 'en-gb', $taxonomy ), $taxonomy );
		}

		$this->assertSame( 'en', $this->index_row( ObjectRef::post( $this->post( 'about_en' ) ) )['edition'] ?? null );
		$this->assertSame( array(), array_values( array_filter( ( new IndexTable() )->all(), static fn ( array $row ): bool => 'en-gb' === $row['edition'] ) ) );
	}

	public function test_the_main_language_keeps_its_code_once_a_person_linked_pages(): void {
		$this->use_main_edition( 'en_GB' );
		$this->add_edition( 'de', 'German' );
		( new TranslationGroups() )->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $this->post( 'about_en' ) ),
				array(
					'id'      => $this->post( 'about_de' ),
					'edition' => 'de',
				),
			)
		);

		$report = ( new ImportService() )->preview( Actor::system() )['report'];
		$this->assertSame( array( 'sitechorus_main_edition_change_refused' ), array_column( $report['blocking'], 'code' ) );
		$this->assertNotSame( '', $report['blocking'][0]['next_step']['text'] );

		try {
			( new ImportService() )->start( Actor::system(), false );
			$this->fail( 'A blocked import started.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_import_blocked', $error->error_code );
			$this->assertSame( 'sitechorus_main_edition_change_refused', $error->details['blocking'][0]['code'] );
		}
	}

	public function test_a_polylang_code_that_cannot_be_an_id_blocks_the_import(): void {
		global $wpdb;

		$wpdb->update( $wpdb->terms, array( 'slug' => 'de_formal' ), array( 'term_id' => (int) $this->site['languages']['de'] ) );
		wp_cache_flush();

		$report = ( new ImportService() )->preview( Actor::system() )['report'];
		$this->assertContains( 'sitechorus_polylang_invalid_code', array_column( $report['blocking'], 'code' ) );
		$this->assertStringContainsString( 'Rename the code of Deutsch in Polylang', implode( ' ', array_map( static fn ( array $reason ): string => $reason['next_step']['text'], $report['blocking'] ) ) );
	}

	public function test_a_polylang_code_without_a_letter_blocks_the_import_with_the_rule(): void {
		global $wpdb;

		$wpdb->update( $wpdb->terms, array( 'slug' => '123' ), array( 'term_id' => (int) $this->site['languages']['de'] ) );
		wp_cache_flush();

		$report  = ( new ImportService() )->preview( Actor::system() )['report'];
		$blocked = array_values( array_filter( $report['blocking'], static fn ( array $reason ): bool => 'sitechorus_polylang_invalid_code' === $reason['code'] ) );

		$this->assertCount( 1, $blocked );
		$this->assertSame( 'The Polylang language Deutsch has the code "123". SiteChorus keeps the codes, and this one is not possible: codes use lowercase letters and digits with at least one letter, joined by single dashes, at most 20 characters, and not all, none or default.', $blocked[0]['message'] );
		$this->assertSame( 'Rename the code of Deutsch in Polylang (Languages, then edit the language), then preview the import again.', $blocked[0]['next_step']['text'] );
	}

	public function test_going_back_shows_the_polylang_site_as_before(): void {
		$this->import();

		Lifecycle::deactivate();
		PolylangSite::reactivate();

		$this->assertSame( $this->site['polylang_view'], PolylangSite::polylang_view( $this->site ) );

		PolylangSite::deactivate();
	}

	/**
	 * Start SiteChorus anew on a site in another language.
	 *
	 * @param string $locale Site language.
	 */
	private function use_main_edition( string $locale ): void {
		global $wpdb;

		// As if SiteChorus had been activated on a site in that language: no edition data yet.
		$wpdb->query( "DELETE tr FROM {$wpdb->term_relationships} tr JOIN {$wpdb->term_taxonomy} tt USING (term_taxonomy_id) WHERE tt.taxonomy IN ('sitechorus_edition', 'sitechorus_term_edition')" );
		$wpdb->query( "DELETE t, tt FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} tt USING (term_id) WHERE tt.taxonomy IN ('sitechorus_edition', 'sitechorus_term_edition')" );
		$wpdb->query( 'DELETE FROM ' . ( new IndexTable() )->name() );
		wp_cache_flush();

		update_option( 'WPLANG', $locale );
		unset( $GLOBALS['locale'] );
		add_filter( 'locale', static fn (): string => $locale );
		delete_option( EditionsStore::OPTION );
		delete_option( Backfill::STATE_OPTION );
		Lifecycle::activate_site();
	}
}
