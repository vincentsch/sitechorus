<?php
/**
 * Integration tests: the sentences the activity log stores, and who they name.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Admin;

use SiteChorus\Admin\Labels;
use SiteChorus\Admin\LanguagesScreen;
use SiteChorus\Admin\OverviewScreen;
use SiteChorus\Admin\SettingsForm;
use SiteChorus\Admin\SettingsScreen;
use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostCopier;
use SiteChorus\Content\TermCopier;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionService;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Sources\SourceChecks;
use SiteChorus\Sources\SourceService;
use SiteChorus\Sources\WordPressAiSource;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Tests\Support\EditionsTestCase;
use SiteChorus\Tests\Support\FakeAiClient;

/**
 * Sentences name pages and posts by their titles, settings and language
 * fields in words, and counts with plurals; IDs and stored names stay in
 * the details. Everything a person changes in wp-admin is recorded as
 * that person, never as SiteChorus.
 */
final class ActivitySentencesTest extends EditionsTestCase {

	/**
	 * The person at the screen.
	 *
	 * @var int
	 */
	private int $person;

	/**
	 * The filter that puts the fake AI client behind WordPress AI.
	 *
	 * @var \Closure
	 */
	private \Closure $install;

	public function set_up(): void {
		parent::set_up();

		$ai            = new FakeAiClient();
		$this->install = static function ( array $sources ) use ( $ai ): array {
			$sources[ WordPressAiSource::ID ] = new WordPressAiSource( $ai );

			return $sources;
		};
		add_filter( 'sitechorus_sources', $this->install );
		delete_option( SourceChecks::OPTION );

		$this->add_edition( 'de', 'German' );
		$this->person = self::factory()->user->create(
			array(
				'role'         => 'administrator',
				'display_name' => 'Lena Hartmann',
			)
		);
		wp_set_current_user( $this->person );
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
	}

	public function tear_down(): void {
		remove_filter( 'sitechorus_sources', $this->install );
		SettingsForm::reset();
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();

		parent::tear_down();
	}

	public function test_a_copy_names_the_page_or_category_by_its_title(): void {
		$page = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_title'  => 'Contact',
				'post_status' => 'publish',
			)
		);
		$copy = ( new PostCopier() )->copy( Actor::current(), $page, 'de' );

		$entry = $this->last();
		$this->assertSame( 'copied', $entry['action'] );
		$this->assertSame( 'Copied the page "Contact" into German.', $entry['message'] );
		$this->assertSame( 'Lena Hartmann copied the page "Contact" into German.', Labels::activity_sentence( $entry ) );
		$this->assertSame( ObjectRef::post( (int) $copy['post_id'] )->to_array(), $entry['object'], 'The IDs stay in the entry.' );
		$this->assertSame( $page, $entry['details']['source_id'] );

		$category = self::factory()->category->create( array( 'name' => 'Garden' ) );
		( new TermCopier() )->copy( Actor::current(), $category, 'de' );
		$this->assertSame( 'Copied the category "Garden" into German.', $this->last()['message'] );

		$tag = self::factory()->tag->create( array( 'name' => 'Seeds' ) );
		( new TermCopier() )->copy( Actor::current(), $tag, 'de' );
		$this->assertSame( 'Copied the tag "Seeds" into German.', $this->last()['message'] );
	}

	public function test_links_unlinks_and_moves_name_titles(): void {
		$english = self::factory()->post->create(
			array(
				'post_title'  => 'Watering tomatoes',
				'post_status' => 'publish',
			)
		);
		$german  = EditionContext::creating_in(
			'de',
			fn () => self::factory()->post->create(
				array(
					'post_title'  => 'Tomaten gießen',
					'post_status' => 'publish',
				)
			)
		);
		$groups  = new TranslationGroups();

		$groups->link(
			Actor::current(),
			'post',
			array(
				array( 'id' => $english ),
				array( 'id' => $german ),
			)
		);
		$this->assertSame( 'Linked the post "Watering tomatoes" (English) and the post "Tomaten gießen" (German) as translations of each other.', $this->last()['message'] );

		$groups->unlink( Actor::current(), ObjectRef::post( $german ) );
		$this->assertSame( 'Unlinked the post "Tomaten gießen" from its translations. No translations were left, so the group was removed.', $this->last()['message'] );

		$objects = ( new \SiteChorus\Content\ContentObjects() );
		( new EditionAssignments() )->apply( Actor::current(), $objects->get( ObjectRef::post( $german ) ), ( new EditionRegistry() )->get( 'en' ), 'de', array() );
		$this->assertSame( 'Moved the post "Tomaten gießen" to English (it was in German).', $this->last()['message'] );

		$untitled = self::factory()->post->create( array( 'post_title' => '' ) );
		$this->assertSame( 'post ' . $untitled, Labels::object( ObjectRef::post( $untitled ) ), 'Without a title the ID names it.' );
	}

	/**
	 * German translations linked by hand, so Not checked yet.
	 *
	 * @param int $count  How many.
	 * @param int $author Who wrote the translations.
	 * @return list<int> The originals.
	 */
	private function not_checked( int $count, int $author = 0 ): array {
		$originals = array();

		for ( $index = 1; $index <= $count; $index++ ) {
			$original = self::factory()->post->create(
				array(
					'post_title'  => 'Garden note ' . $index,
					'post_status' => 'publish',
				)
			);
			$german   = EditionContext::creating_in(
				'de',
				fn () => self::factory()->post->create(
					array(
						'post_title'  => 'Gartennotiz ' . $index,
						'post_status' => 'publish',
						'post_author' => $author > 0 ? $author : $this->person,
					)
				)
			);

			( new TranslationGroups() )->link(
				Actor::system(),
				'post',
				array(
					array( 'id' => $original ),
					array( 'id' => $german ),
				)
			);
			$originals[] = $original;
		}

		return $originals;
	}

	/**
	 * Entries of an action since a row.
	 *
	 * @param string $action Action.
	 * @return list<array<string,mixed>>
	 */
	private function entries_of( string $action ): array {
		return array_values( array_filter( ( new ActivityLog() )->recent( Actor::system(), 200 ), static fn ( array $entry ): bool => $action === $entry['action'] ) );
	}

	public function test_mark_all_as_up_to_date_writes_one_line_with_ids_in_its_details(): void {
		$originals = $this->not_checked( 3 );
		$actions   = new \SiteChorus\Sync\TranslationActions();

		// A dry run writes nothing.
		$preview = $actions->mark_all_not_checked( Actor::current(), 'de', true );
		$this->assertSame( 3, $preview['marked'] );
		$this->assertSame( array(), $this->entries_of( 'marked_all_up_to_date' ) );
		$this->assertSame( array(), $this->entries_of( 'marked_up_to_date' ) );

		$result = $actions->mark_all_not_checked( Actor::current(), 'de', false );
		$this->assertSame( 3, $result['marked'] );
		$this->assertSame( $originals, array_column( $result['items'], 'source_id' ) );

		foreach ( $result['items'] as $item ) {
			$this->assertSame( ( new \SiteChorus\Sync\Sync() )->member_for( $item['source_id'], 'de' )?->ref->id, $item['translation_id'] );
		}

		$this->assertSame( array(), $this->entries_of( 'marked_up_to_date' ), 'No line per translation.' );
		$lines = $this->entries_of( 'marked_all_up_to_date' );
		$this->assertCount( 1, $lines );

		$entry = $lines[0];
		$this->assertSame( 'Marked 3 German translations as up to date.', $entry['message'] );
		$this->assertSame( 'Lena Hartmann marked 3 German translations as up to date.', Labels::activity_sentence( $entry ) );
		$this->assertSame( 'translations', $entry['kind'] );
		$this->assertSame( 'de', $entry['edition'] );
		$this->assertNull( $entry['object'] );
		$this->assertSame( array( 'marked', 'skipped', 'failed', 'items', 'items_more' ), array_keys( $entry['details'] ) );
		$this->assertSame( 3, $entry['details']['marked'] );
		$this->assertSame( 0, $entry['details']['items_more'] );
		$this->assertSame( $result['items'], $entry['details']['items'], 'IDs only.' );

		// A single mark keeps its own line.
		$single = $this->not_checked( 1 )[0];
		$actions->mark_up_to_date( Actor::current(), $single, 'de', false );
		$this->assertCount( 1, $this->entries_of( 'marked_up_to_date' ) );
		$this->assertCount( 1, $this->entries_of( 'marked_all_up_to_date' ) );

		// Nothing left to mark writes no line.
		$actions->mark_all_not_checked( Actor::current(), 'de', false );
		$this->assertCount( 1, $this->entries_of( 'marked_all_up_to_date' ) );
	}

	public function test_mark_all_as_up_to_date_says_what_it_could_not_mark_and_lists_it_first(): void {
		add_role( 'sitechorus_test_author', 'Author who translates', get_role( 'author' )->capabilities + array( \SiteChorus\Security\Capabilities::TRANSLATE => true ) );

		try {
			$author = self::factory()->user->create(
				array(
					'role'         => 'sitechorus_test_author',
					'display_name' => 'Tom Berger',
				)
			);
			$others = $this->not_checked( 2 );
			$own    = $this->not_checked( 1, $author )[0];

			wp_set_current_user( $author );
			$result = ( new \SiteChorus\Sync\TranslationActions() )->mark_all_not_checked( Actor::current(), 'de', false );

			$this->assertSame( 1, $result['marked'] );
			$this->assertSame( 2, $result['skipped'] );

			$entry = $this->entries_of( 'marked_all_up_to_date' )[0];
			$this->assertSame( 'Marked 1 German translation as up to date. 2 could not be marked.', $entry['message'] );
			$this->assertSame( 'Tom Berger marked 1 German translation as up to date. 2 could not be marked.', Labels::activity_sentence( $entry ) );
			$this->assertSame( array( 'skipped', 'skipped', 'marked' ), array_column( $entry['details']['items'], 'result' ), 'Those that could not be marked come first.' );
			$this->assertSame( array_merge( $others, array( $own ) ), array_column( $entry['details']['items'], 'source_id' ) );
			$this->assertSame( 'sitechorus_forbidden_objects', $entry['details']['items'][0]['code'] );
		} finally {
			remove_role( 'sitechorus_test_author' );
		}
	}

	public function test_mark_all_as_up_to_date_lists_at_most_100_translations_in_its_details(): void {
		$this->not_checked( 102 );

		$result = ( new \SiteChorus\Sync\TranslationActions() )->mark_all_not_checked( Actor::current(), 'de', false );
		$this->assertSame( 102, $result['marked'] );

		$entry = $this->entries_of( 'marked_all_up_to_date' )[0];
		$this->assertSame( 'Marked 102 German translations as up to date.', $entry['message'] );
		$this->assertCount( 100, $entry['details']['items'] );
		$this->assertSame( 2, $entry['details']['items_more'] );
		$this->assertSame( array(), $this->entries_of( 'marked_up_to_date' ) );
	}

	public function test_settings_and_language_fields_are_named_in_words(): void {
		$settings = new SettingsService();

		$settings->update(
			Actor::current(),
			array(
				'glossary'                           => array(
					array(
						'term' => 'Compost',
					),
				),
				'run_paid_jobs_without_confirmation' => true,
			)
		);
		$this->assertSame( 'Changed the glossary and whether paid runs need a confirmation.', $this->last()['message'] );
		$this->assertSame( array( 'glossary', 'run_paid_jobs_without_confirmation' ), $this->last()['details']['fields'], 'The stored names stay in the details.' );

		$settings->update( Actor::current(), array( 'setup' => array( 'translate_by_hand' => true ) ) );
		$this->assertSame( 'Chose to translate by hand.', $this->last()['message'] );
		$this->assertSame( 'Lena Hartmann chose to translate by hand.', Labels::activity_sentence( $this->last() ) );

		$settings->update(
			Actor::current(),
			array(
				'setup' => array(
					'translate_by_hand' => false,
					'switcher_placed'   => false,
				),
			)
		);
		$this->assertSame( 'Changed the answers of the setup checklist.', $this->last()['message'] );

		$settings->update(
			Actor::current(),
			array(
				'setup' => array(
					'translate_by_hand' => true,
					'switcher_placed'   => true,
				),
			)
		);
		$this->assertSame(
			'Lena Hartmann chose to translate by hand and to place the language switcher on the site by hand.',
			Labels::activity_sentence( $this->last() ),
			'Both answers at once are one sentence, so the name stands before all of it.'
		);

		$settings->update(
			Actor::current(),
			array(
				'glossary' => array(),
				'setup'    => array( 'translate_by_hand' => false ),
			)
		);
		$this->assertSame( 'Changed the glossary and the answers of the setup checklist.', $this->last()['message'] );

		$editions = new EditionService();
		$editions->update( Actor::current(), 'de', array( 'update_rule' => 'draft' ) );
		$this->assertSame( 'Changed how German is updated.', $this->last()['message'] );
		$this->assertSame( array( 'update_rule' ), $this->last()['details']['fields'] );

		$editions->update(
			Actor::current(),
			'de',
			array(
				'content_policy' => 'fallback',
				'address'        => array(
					'mode'   => 'prefix',
					'prefix' => 'deutsch',
				),
			)
		);
		$this->assertSame( 'Changed the address of German and what German shows where content is not translated.', $this->last()['message'] );
	}

	public function test_counts_are_written_with_plurals(): void {
		$sources = new SourceService();

		$sources->update( Actor::current(), WordPressAiSource::ID, array( 'monthly_cap' => 1000 ), false );
		$this->assertSame( 'Set the monthly cap of WordPress AI to 1,000 words.', $this->last()['message'] );
		$sources->update( Actor::current(), WordPressAiSource::ID, array( 'monthly_cap' => 1 ), false );
		$this->assertSame( 'Set the monthly cap of WordPress AI to 1 word.', $this->last()['message'] );

		$this->add_edition( 'fr', 'French', false );
		EditionContext::creating_in( 'fr', fn () => self::factory()->post->create( array( 'post_title' => 'Arroser' ) ) );
		( new EditionService() )->delete( Actor::current(), 'fr', 'en' );
		$this->assertSame( 'Deleted the language French and moved its 1 page or post and its 0 categories and tags to English.', $this->last( 'edition_deleted' )['message'] );

		$this->assertSame( 'about 793 words', Labels::about_words( 793 ) );
		$this->assertSame( 'about 1,200 words', Labels::about_words( 1234 ) );
		$this->assertSame( 'about 9,800 words', Labels::about_words( 9812 ) );
		$this->assertSame( 'about 7 words', Labels::about_words( 7 ) );
		$this->assertSame( 'about 1 word', Labels::about_words( 1 ) );
	}

	public function test_the_overviews_answers_record_the_person(): void {
		foreach ( array(
			'translate_by_hand' => 'Chose to translate by hand.',
			'switcher_placed'   => 'Chose to place the language switcher on the site by hand.',
		) as $action => $message ) {
			$_POST    = array(
				'sitechorus_action'         => $action,
				'sitechorus_overview_nonce' => wp_create_nonce( 'sitechorus_overview' ),
			);
			$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test builds the request.
			$this->assertIsString( OverviewScreen::handle() );

			$this->assert_by_the_person( $this->last(), $message );
		}
	}

	public function test_every_settings_form_records_the_person(): void {
		foreach ( array(
			array( 'addresses', array( 'x_default' => 'de' ), 'Changed the default version for search engines.' ),
			array(
				'sources',
				array(
					'run_paid_jobs_without_confirmation_shown' => '1',
					'run_paid_jobs_without_confirmation' => '1',
				),
				'Changed whether paid runs need a confirmation.',
			),
			array( 'content', array( 'translatable_post_types' => array( 'post' ) ), 'Changed which content, categories and tags are translated.' ),
			array( 'sources', array( 'monthly_cap' => array( 'wordpress-ai' => '50000' ) ), 'Set the monthly cap of WordPress AI to 50,000 words.' ),
		) as list( $tab, $fields, $message ) ) {
			$_GET     = array(
				'page' => SettingsScreen::PAGE,
				'tab'  => $tab,
			);
			$_POST    = $fields + array(
				SettingsForm::nonce_field( $tab ) => wp_create_nonce( SettingsForm::nonce_action( $tab ) ),
				'settings_complete'               => '1',
			);
			$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test builds the request.
			$this->assertIsString( SettingsScreen::handle(), $tab );

			$this->assert_by_the_person( $this->last(), $message );
		}

		$_POST    = array(
			'sitechorus_action'          => 'save',
			'edition'                    => 'de',
			'name'                       => 'German',
			'native_name'                => ( new EditionRegistry() )->get( 'de' )->native_name,
			'tag'                        => 'de',
			'locale'                     => 'de_DE',
			'direction'                  => 'ltr',
			'flag'                       => '',
			'address_mode'               => 'prefix',
			'prefix'                     => 'de',
			'content_policy'             => 'hide',
			'update_rule'                => 'draft',
			'sitechorus_languages_nonce' => wp_create_nonce( 'sitechorus_languages' ),
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test builds the request.
		$this->assertStringContainsString( 'notice=saved', (string) LanguagesScreen::handle() );
		$this->assert_by_the_person( $this->last(), 'Changed how German is updated.' );
	}

	/**
	 * The newest entry, of an action when given.
	 *
	 * @param string $action Action.
	 * @return array<string,mixed>
	 */
	private function last( string $action = '' ): array {
		foreach ( ( new ActivityLog() )->recent( Actor::system(), 20 ) as $entry ) {
			if ( '' === $action || $action === $entry['action'] ) {
				return $entry;
			}
		}

		$this->fail( 'No entry' . ( '' === $action ? '' : ' of ' . $action ) . '.' );
	}

	/**
	 * An entry made by the person in wp-admin.
	 *
	 * @param array<string,mixed> $entry   Entry.
	 * @param string              $message Its sentence.
	 */
	private function assert_by_the_person( array $entry, string $message ): void {
		$this->assertSame( $message, $entry['message'] );
		$this->assertSame( $this->person, $entry['user_id'], $message );
		$this->assertSame( Actor::CHANNEL_ADMIN, $entry['channel'], $message );
		$this->assertStringStartsWith( 'Lena Hartmann ', Labels::activity_sentence( $entry ) );
	}
}
