<?php
/**
 * The Translations screen: filters, chips and their links, states,
 * pagination, and the bulk actions with their refusals.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Admin;

use SiteChorus\Admin\Screens;
use SiteChorus\Admin\TranslationsFilter;
use SiteChorus\Admin\TranslationsScreen;
use SiteChorus\Content\Backfill;
use SiteChorus\Content\ContentObjects;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\Members;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostCopier;
use SiteChorus\Content\TermCopier;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Jobs\Job;
use SiteChorus\Jobs\JobItem;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Storage\Ulid;
use SiteChorus\Sync\Sync;
use SiteChorus\Tests\Support\EditionsTestCase;
use SiteChorus\Tests\Support\HttpRecorder;

final class TranslationsScreenTest extends EditionsTestCase {

	private int $admin;

	public function set_up(): void {
		parent::set_up();

		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
		$this->set_permalink_structure( '/%postname%/' );
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		TranslationsScreen::handle();
		HttpRecorder::reset();
	}

	public function tear_down(): void {
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();

		parent::tear_down();
	}

	private function render( array $query = array() ): string {
		$_GET = $query + array( 'page' => Screens::TRANSLATIONS );
		ob_start();

		try {
			TranslationsScreen::render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	private function submit( array $fields ): ?string {
		$_POST    = $fields + array( TranslationsScreen::NONCE_FIELD => wp_create_nonce( TranslationsScreen::NONCE_ACTION ) );
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test builds the request.

		return TranslationsScreen::handle();
	}

	private function text( string $html ): string {
		return (string) preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( str_replace( '><', '> <', $html ) ), ENT_QUOTES ) );
	}

	private function post( string $title, string $type = 'post' ): int {
		return self::factory()->post->create(
			array(
				'post_title'   => $title,
				'post_type'    => $type,
				'post_status'  => 'publish',
				'post_author'  => $this->admin,
				'post_content' => '<!-- wp:paragraph --><p>' . $title . ' in the garden.</p><!-- /wp:paragraph -->',
			)
		);
	}

	private function copy( int $source, string $status = 'publish' ): int {
		return (int) ( new PostCopier() )->copy( Actor::system(), $source, 'de', $status )['post_id'];
	}

	private function settle(): void {
		while ( array() !== ( new Backfill() )->pending() ) {
			( new Backfill() )->run_batch();
		}
	}

	/**
	 * The originals of the usual fixture: missing, up to date, outdated,
	 * draft, needing a decision, and linked by hand.
	 *
	 * @return array<string,int>
	 */
	private function fixture(): array {
		global $wpdb;

		$this->add_edition( 'de', 'German' );

		$posts = array(
			'missing'  => $this->post( 'Pruning roses' ),
			'current'  => $this->post( 'Sowing beans' ),
			'outdated' => $this->post( 'Watering tomatoes' ),
			'draft'    => $this->post( 'Mulching beds', 'page' ),
			'decision' => $this->post( 'Raised beds' ),
			'linked'   => $this->post( 'Compost' ),
		);

		$this->copy( $posts['current'] );
		$posts['outdated_de'] = $this->copy( $posts['outdated'] );
		$posts['draft_de']    = $this->copy( $posts['draft'], 'draft' );
		$posts['decision_de'] = $this->copy( $posts['decision'] );

		$by_hand = EditionContext::creating_in( 'de', fn () => self::factory()->post->create( array( 'post_status' => 'publish' ) ) );
		( new TranslationGroups() )->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $posts['linked'] ),
				array( 'id' => $by_hand ),
			)
		);

		$records = $wpdb->prefix . 'sitechorus_records';
		$wpdb->update( $records, array( 'needs_update' => 1 ), array( 'target_id' => $posts['outdated_de'] ) );
		$wpdb->update(
			$records,
			array(
				'needs_update' => 1,
				'conflicts'    => 1,
			),
			array( 'target_id' => $posts['decision_de'] )
		);
		$this->settle();

		return $posts;
	}

	public function test_a_site_with_one_language_asks_for_a_language_first(): void {
		$html = $this->render();

		$this->assertStringContainsString( 'Add a language first.', $this->text( $html ) );
		$this->assertMatchesRegularExpression( '/class="button button-primary" href="[^"]*page=sitechorus-languages&#038;view=add" data-sitechorus-dialog/', $html );
	}

	public function test_every_chip_links_to_the_next_step_of_its_status(): void {
		$posts = $this->fixture();
		$html  = $this->render();
		$text  = $this->text( $html );

		$this->assertStringContainsString( 'Each row is an original with its versions.', $text );
		// Chip filters with counts for German, the default language; the site's default category is missing too.
		$this->assertStringContainsString( 'All 7 Missing 2 Outdated 2 Needs a decision 1 Draft 1 Not checked yet 1 Up to date 1', $text );
		$this->assertMatchesRegularExpression( '/<a href="[^"]*page=sitechorus-translations&#038;edition=de" aria-current="true">All/', $html );

		$compare = static fn ( int $id ): string => 'page=sitechorus-compare&#038;kind=post&#038;id=' . $id . '&#038;edition=de';

		// Missing opens the Translate dialog for this one item.
		$this->assertMatchesRegularExpression( '/class="sc-chip sc-chip--idle" href="[^"]*view=translate&#038;objects=post%3A' . $posts['missing'] . '&#038;editions=de&#038;from=translations" data-sitechorus-translate="[^"]+"[^>]*>Missing/', $html );
		// Outdated opens What changed.
		$this->assertMatchesRegularExpression( '/class="sc-chip sc-chip--warn" href="[^"]*page=sitechorus-changes&#038;kind=post&#038;id=' . $posts['outdated'] . '&#038;edition=de">Outdated/', $html );
		// Needs a decision opens Side by side, and its row is warm.
		$this->assertMatchesRegularExpression( '/class="sc-chip sc-chip--bad" href="[^"]*' . $compare( $posts['decision'] ) . '">Needs a decision/', $html );
		$this->assertMatchesRegularExpression( '/<tr data-sitechorus-row="post:' . $posts['decision'] . '" data-sitechorus-type="post" class="sc-attention">/', $html );
		// Draft opens the draft in the editor.
		$this->assertMatchesRegularExpression( '/class="sc-chip sc-chip--info" href="[^"]*post\.php\?action=edit&#038;post=' . $posts['draft_de'] . '">Draft/', $html );
		// Up to date and Not checked yet open Side by side.
		$this->assertMatchesRegularExpression( '/class="sc-chip sc-chip--ok" href="[^"]*' . $compare( $posts['current'] ) . '">Up to date/', $html );
		$this->assertMatchesRegularExpression( '/class="sc-chip sc-chip--dashed" href="[^"]*' . $compare( $posts['linked'] ) . '">Not checked yet/', $html );

		// Missing is grey, never red: only the decision is.
		$this->assertSame( 1, substr_count( $html, 'sc-chip--bad' ) );
		$this->assertSame( 1, substr_count( $html, 'button-primary' ), 'The header holds the only primary button.' );
		$this->assertMatchesRegularExpression( '/class="button button-primary sc-head-action" href="[^"]*view=translate&#038;edition=de&#038;from=translations" data-sitechorus-translate="[^"]*&quot;status&quot;:&quot;any&quot;/', $html, '"Translate…" sends the current filter.' );
		$this->assertStringContainsString( 'GET /wp-json/sitechorus/v1/content?edition=de&amp;status=any', $html );
		$this->assertSame( array(), HttpRecorder::urls() );
	}

	public function test_the_filters_narrow_the_list_and_say_when_nothing_matches(): void {
		$posts = $this->fixture();

		$missing = $this->text( $this->render( array( 'status' => 'missing' ) ) );
		$this->assertStringContainsString( 'Pruning roses', $missing );
		$this->assertStringNotContainsString( 'Sowing beans', $missing );

		$decision = $this->render( array( 'status' => 'decision' ) );
		$this->assertStringContainsString( 'Raised beds', $this->text( $decision ) );
		$this->assertStringNotContainsString( 'Watering tomatoes', $this->text( $decision ) );
		$this->assertStringContainsString( '&quot;conflicts&quot;:&quot;true&quot;', $decision, 'Translate… from this chip sends the decision filter.' );

		$pages = $this->text( $this->render( array( 'type' => 'post:page' ) ) );
		$this->assertStringContainsString( 'Mulching beds', $pages );
		$this->assertStringNotContainsString( 'Pruning roses', $pages );

		$search = $this->text( $this->render( array( 'search' => 'tomato' ) ) );
		$this->assertStringContainsString( 'Watering tomatoes', $search );
		$this->assertStringNotContainsString( 'Compost', $search );

		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->assertStringContainsString( 'Nothing matches these filters.', $this->text( $this->render( array( 'author' => (string) $author ) ) ) );

		// Translate the missing one: the Missing chip is empty and says so.
		$this->copy( $posts['missing'] );
		( new TermCopier() )->copy( Actor::system(), 1, 'de' );
		$this->assertStringContainsString( 'Nothing is missing in German. Every item has a German version.', $this->text( $this->render( array( 'status' => 'missing' ) ) ) );
	}

	public function test_an_empty_chip_says_what_shows_up_there(): void {
		$this->add_edition( 'de', 'German' );
		$this->post( 'Pruning roses' );
		$this->settle();

		$this->assertStringContainsString( 'No German translation is outdated. When an original changes, its translation shows up here.', $this->text( $this->render( array( 'status' => 'outdated' ) ) ) );
		$this->assertStringContainsString( 'No German translation needs a decision.', $this->text( $this->render( array( 'status' => 'decision' ) ) ) );
	}

	public function test_a_sentence_names_what_the_list_shows_besides_published_content(): void {
		$this->fixture();
		$explained = 'The Overview counts published content only.';

		// The usual fixture is published content only, so nothing needs explaining.
		$this->assertStringNotContainsString( $explained, $this->text( $this->render() ) );

		// A synced pattern (a site part), an unpublished page and a post written only in German.
		self::factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_title'   => 'Footer note',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:paragraph --><p>Thanks for reading.</p><!-- /wp:paragraph -->',
			)
		);
		self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_title'  => 'Seed swap',
				'post_status' => 'draft',
			)
		);
		self::factory()->post->create(
			array(
				'post_type'   => 'post',
				'post_title'  => 'Seed list',
				'post_status' => 'draft',
			)
		);
		EditionContext::creating_in( 'de', fn () => self::factory()->post->create( array( 'post_title' => 'Gartenfest' ) ) );
		$this->settle();

		$html = $this->render( array( 'status' => 'missing' ) );
		$this->assertStringContainsString( '<p class="sc-muted sc-small sc-list-extras">This list also shows 2 unpublished originals, 1 item written only in German and 1 site part, such as a template or menu. ' . $explained . '</p>', $html );
		// It sits under the chips, above the list.
		$this->assertLessThan( strpos( $html, 'sc-list-extras' ), strpos( $html, 'class="sc-chips"' ) );
		$this->assertLessThan( strpos( $html, 'sitechorus-translations-title' ), strpos( $html, 'sc-list-extras' ) );

		// It follows the content type: pages hold only the unpublished page.
		$this->assertStringContainsString( 'This list also shows 1 unpublished original. ' . $explained, $this->text( $this->render( array( 'type' => 'post:page' ) ) ) );
		$this->assertStringContainsString( 'This list also shows 1 site part, such as a template or menu. ' . $explained, $this->text( $this->render( array( 'type' => 'post:wp_block' ) ) ) );
		$this->assertStringContainsString( 'This list also shows 1 unpublished original and 1 item written only in German. ' . $explained, $this->text( $this->render( array( 'type' => 'post:post' ) ) ) );
		$this->assertStringNotContainsString( $explained, $this->text( $this->render( array( 'type' => 'term:category' ) ) ) );

		// And the language: French has no items written only in French.
		$this->add_edition( 'fr', 'French' );
		$this->settle();
		$this->assertStringContainsString( 'This list also shows 2 unpublished originals and 1 site part, such as a template or menu. ' . $explained, $this->text( $this->render( array( 'edition' => 'fr' ) ) ) );
	}

	public function test_the_language_is_remembered_and_many_languages_scroll(): void {
		$this->fixture();
		foreach ( array( 'fr', 'nl', 'es', 'it', 'pt', 'pl' ) as $id ) {
			$this->add_edition( $id, strtoupper( $id ) . ' language' );
		}

		$this->render( array( 'edition' => 'nl' ) );
		$this->assertSame( 'nl', get_user_meta( $this->admin, TranslationsFilter::META_EDITION, true ) );

		$html = $this->render();
		$this->assertMatchesRegularExpression( '/<option value="nl" selected=\'selected\'>/', $html, 'The language comes back on the next visit.' );
		$this->assertStringContainsString( 'sc-table-wrap sc-table-wrap--wide', $html, 'Seven languages scroll inside the table.' );
	}

	public function test_fifty_rows_per_page_with_next_and_previous(): void {
		$this->add_edition( 'de', 'German' );

		for ( $index = 1; $index <= 51; $index++ ) {
			$this->post( sprintf( 'Note %02d', $index ) );
		}

		$this->settle();

		$first = $this->render( array( 'type' => 'post:post' ) );
		$this->assertStringContainsString( 'Note 50', $this->text( $first ) );
		$this->assertStringNotContainsString( 'Note 51', $this->text( $first ) );
		$this->assertSame( 1, preg_match( '/href="([^"]*cursor=[^"]*)">Next 50</', $first, $next ) );
		$this->assertStringNotContainsString( '>Previous<', $first );

		wp_parse_str( (string) wp_parse_url( html_entity_decode( $next[1] ), PHP_URL_QUERY ), $query );
		$second = $this->render( $query );
		$this->assertStringContainsString( 'Note 51', $this->text( $second ) );
		$this->assertStringContainsString( '>Previous<', $second );
		$this->assertStringNotContainsString( '>Next 50<', $second );
		$this->assertStringContainsString( 'All 51', $this->text( $second ), 'The active chip counts the total.' );
	}

	public function test_rows_a_run_works_on_say_translating(): void {
		global $wpdb;

		$posts = $this->fixture();
		$job   = Ulid::generate()->to_string();
		$now   = gmdate( 'Y-m-d H:i:s' );

		$wpdb->insert(
			$wpdb->prefix . 'sitechorus_jobs',
			array(
				'job_id'     => $job,
				'status'     => Job::RUNNING,
				'source'     => 'manual',
				'editions'   => '["de"]',
				'selection'  => '{}',
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		$wpdb->insert(
			$wpdb->prefix . 'sitechorus_job_items',
			array(
				'item_id'     => Ulid::generate()->to_string(),
				'job_id'      => $job,
				'object_kind' => ObjectRef::POST,
				'source_post' => $posts['missing'],
				'edition'     => 'de',
				'status'      => JobItem::WAITING,
				'created_at'  => $now,
				'updated_at'  => $now,
			)
		);

		$html = $this->render();
		$this->assertMatchesRegularExpression( '/<tr data-sitechorus-row="post:' . $posts['missing'] . '"[^>]*>.*?sc-chip--busy[^>]*><span class="sc-spin" aria-hidden="true"><\/span>Translating/s', $html );
		$this->assertMatchesRegularExpression( '/data-sitechorus-no-js>Refresh</', $html, 'Without JavaScript, Refresh reloads the list.' );
		$this->assertMatchesRegularExpression( '/data-sitechorus-translations="[^"]*&quot;Left in \{language\} on purpose&quot;/', $html, 'The admin script redraws the chips from the API, and names the language of each row.' );
	}

	public function test_bulk_actions_lead_to_their_dialogs(): void {
		$posts = $this->fixture();

		$_GET = array(
			'page'    => Screens::TRANSLATIONS,
			'edition' => 'de',
			'bulk'    => 'translate',
			'rows'    => array( 'post:' . $posts['missing'], 'post:' . $posts['current'] ),
		);
		$this->assertStringContainsString( 'view=translate&objects=post%3A' . $posts['missing'] . '%2Cpost%3A' . $posts['current'] . '&editions=de', (string) TranslationsScreen::bulk_redirect() );

		$_GET['bulk'] = 'mark';
		$this->assertStringContainsString( 'view=mark&objects=post%3A' . $posts['missing'], (string) TranslationsScreen::bulk_redirect() );

		$_GET['bulk'] = 'link';
		$this->assertStringContainsString( 'view=link', (string) TranslationsScreen::bulk_redirect() );

		$_GET['rows'] = array();
		$this->assertStringContainsString( 'notice=none_checked', (string) TranslationsScreen::bulk_redirect() );
	}

	public function test_translate_again_is_a_row_action_of_versions_and_a_bulk_action(): void {
		$posts = $this->fixture();
		$html  = $this->render( array( 'edition' => 'de' ) );
		$rows  = array();

		foreach ( array_slice( explode( '<tr data-sitechorus-row="', $html ), 1 ) as $row ) {
			$rows[ (string) strtok( $row, '"' ) ] = (string) strstr( $row, '</tr>', true );
		}

		foreach ( array( 'current', 'outdated', 'draft', 'decision' ) as $name ) {
			$row = $rows[ 'post:' . $posts[ $name ] ] ?? '';
			$this->assertStringContainsString( '>Translate again<', $row, $name );
			$this->assertStringContainsString( '&quot;again&quot;:true', $row, $name );
			$this->assertLessThan( (int) strpos( $row, '>Translate again<' ), (int) strpos( $row, '>Side by side<' ), 'After Side by side: ' . $name );
		}

		foreach ( array( 'missing', 'linked' ) as $name ) {
			$this->assertStringNotContainsString( '>Translate again<', $rows[ 'post:' . $posts[ $name ] ] ?? '', $name . ': no version, or not checked yet.' );
		}

		$this->assertStringContainsString( '<option value="again">Translate again…</option>', $html );

		// The bulk action opens the dialog's page with the rows and "Translate again" ticked, also with "Select all that match".
		$_GET     = array(
			'page'    => Screens::TRANSLATIONS,
			'edition' => 'de',
			'bulk'    => 'again',
			'rows'    => array( 'post:' . $posts['current'], 'post:' . $posts['outdated'] ),
		);
		$redirect = (string) TranslationsScreen::bulk_redirect();
		$this->assertStringContainsString( 'view=translate&objects=post%3A' . $posts['current'] . '%2Cpost%3A' . $posts['outdated'] . '&editions=de', $redirect );
		$this->assertStringContainsString( 'again=1', $redirect );

		$_GET['all'] = '1';
		$all         = (string) TranslationsScreen::bulk_redirect();
		$this->assertStringContainsString( 'view=translate', $all );
		$this->assertStringContainsString( 'again=1', $all );
		$this->assertStringNotContainsString( 'objects=', $all );
	}

	public function test_mark_as_up_to_date_confirms_and_marks_the_checked_translations(): void {
		global $wpdb;

		$posts   = $this->fixture();
		$objects = 'post:' . $posts['outdated'] . ',post:' . $posts['missing'];
		$confirm = $this->text(
			$this->render(
				array(
					'view'    => 'mark',
					'objects' => $objects,
					'edition' => 'de',
				)
			)
		);

		$this->assertStringContainsString( 'Mark 1 translation as up to date?', $confirm );
		$this->assertStringContainsString( 'SiteChorus records the originals as they are now.', $confirm );
		$this->assertStringContainsString( '1 checked row has no German translation to mark and is left as it is.', $confirm );

		$redirect = (string) $this->submit(
			array(
				'sitechorus_action' => 'mark',
				'edition'           => 'de',
				'objects'           => $objects,
			)
		);

		$this->assertStringContainsString( 'notice=marked', $redirect );
		$this->assertStringContainsString( 'count=1', $redirect );
		$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT needs_update FROM %i WHERE target_id = %d', $wpdb->prefix . 'sitechorus_records', $posts['outdated_de'] ) ) );
		$this->assertStringContainsString(
			'Marked 1 translation as up to date.',
			$this->text(
				$this->render(
					array(
						'notice' => 'marked',
						'count'  => '1',
					)
				)
			)
		);
	}

	public function test_mark_as_up_to_date_marks_a_version_made_from_another_translation(): void {
		$this->add_edition( 'de', 'German' );
		$this->add_edition(
			'de-at',
			'German (Austria)',
			true,
			array(
				'language'         => 'de-AT',
				'locale'           => 'de_AT',
				'address'          => array(
					'mode'   => 'prefix',
					'prefix' => 'at',
				),
				'fallback_edition' => 'de',
			)
		);
		$post    = $this->post( 'Sowing beans' );
		$german  = $this->copy( $post );
		$adapted = (int) ( new PostCopier() )->copy( Actor::system(), $post, 'de-at', 'publish', false, false, '', GroupMeta::ROLE_ADAPTATION )['post_id'];
		$status  = static fn (): string => ( new Sync() )->state( Actor::system(), $adapted )->status;
		( new Sync() )->mark_up_to_date( Actor::system(), $adapted );
		wp_update_post(
			array(
				'ID'           => $german,
				'post_content' => '<!-- wp:paragraph --><p>Bohnen kommen im Mai in die Erde.</p><!-- /wp:paragraph -->',
			)
		);
		$this->assertSame( 'outdated', $status() );

		// The list has one row, the English post's. The Austrian version follows the German one.
		$confirm = $this->render(
			array(
				'view'    => 'mark',
				'objects' => 'post:' . $post,
				'edition' => 'de-at',
			)
		);
		$this->assertStringContainsString( 'Mark 1 translation as up to date?', $this->text( $confirm ) );
		$this->assertStringContainsString( "wp sitechorus mark-up-to-date {$german} --edition=de-at", $confirm );

		$redirect = (string) $this->submit(
			array(
				'sitechorus_action' => 'mark',
				'edition'           => 'de-at',
				'objects'           => 'post:' . $post,
			)
		);
		$this->assertStringContainsString( 'notice=marked&count=1&skipped=0', $redirect );
		$this->assertSame( 'up_to_date', $status() );
	}

	public function test_the_filter_stays_after_every_bulk_action(): void {
		$posts = $this->fixture();
		$list  = array(
			'edition' => 'de',
			'status'  => 'outdated',
			'type'    => 'post:post',
			'search'  => 'tomatoes',
		);

		// The bulk form carries the filter, its dialogs keep it, and the result returns to it.
		$html = $this->render( $list );
		$this->assertMatchesRegularExpression( '/data-sitechorus-bulk-form>.*?name="status" value="outdated".*?name="search" value="tomatoes"/s', $html );

		$_GET   = $list + array(
			'page' => Screens::TRANSLATIONS,
			'bulk' => 'mark',
			'rows' => array( 'post:' . $posts['outdated'] ),
		);
		$dialog = (string) TranslationsScreen::bulk_redirect();
		$this->assertStringContainsString( 'view=mark', $dialog );
		$this->assertStringContainsString( 'status=outdated', $dialog );
		$this->assertStringContainsString( 'search=tomatoes', $dialog );

		$_GET['bulk'] = 'translate';
		$this->assertStringContainsString( 'back=edition%3Dde%26status%3Doutdated%26type%3Dpost%3Apost%26search%3Dtomatoes', (string) TranslationsScreen::bulk_redirect(), 'The Translate page returns to the same list.' );

		$confirm = $this->render(
			array(
				'view'    => 'mark',
				'objects' => 'post:' . $posts['outdated'],
			) + $list
		);
		$this->assertStringContainsString( 'name="back" value="edition=de&amp;status=outdated&amp;type=post:post&amp;search=tomatoes"', $confirm );

		$redirect = (string) $this->submit(
			array(
				'sitechorus_action' => 'mark',
				'edition'           => 'de',
				'objects'           => 'post:' . $posts['outdated'],
				'back'              => 'edition=de&status=outdated&type=post:post&search=tomatoes',
			)
		);
		$this->assertStringContainsString( 'notice=marked', $redirect );
		$this->assertStringContainsString( 'type=post%3Apost', $redirect, 'The content type stays too.' );
		$this->assertStringContainsString( 'status=outdated', $redirect );
		$this->assertStringContainsString( 'search=tomatoes', $redirect );
		$this->assertStringContainsString( 'edition=de', $redirect );
	}

	public function test_select_all_offers_everything_that_matches_and_its_dialog_takes_it(): void {
		$this->add_edition( 'de', 'German' );

		for ( $i = 1; $i <= 52; $i++ ) {
			$this->post( 'Garden note ' . $i );
		}

		$this->settle();
		$html = $this->render(
			array(
				'edition' => 'de',
				'status'  => 'missing',
			)
		);

		$this->assertStringContainsString( 'data-sitechorus-select-page', $html );
		$this->assertStringContainsString( 'Select all 53 that match', $this->text( $html ), '52 posts and the default category.' );

		$_GET   = array(
			'page'    => Screens::TRANSLATIONS,
			'edition' => 'de',
			'status'  => 'missing',
			'bulk'    => 'leave',
			'all'     => '1',
			'rows'    => array( 'post:1' ),
		);
		$dialog = (string) TranslationsScreen::bulk_redirect();
		$this->assertStringContainsString( 'view=leave', $dialog );
		$this->assertStringContainsString( 'all=filter', $dialog );
		$this->assertStringContainsString( 'left=1', $dialog );

		$confirm = $this->text(
			$this->render(
				array(
					'view'    => 'leave',
					'all'     => 'filter',
					'left'    => '1',
					'edition' => 'de',
					'status'  => 'missing',
				)
			)
		);
		$this->assertStringContainsString( 'Leave 53 items untranslated in German?', $confirm );

		$redirect = (string) $this->submit(
			array(
				'sitechorus_action' => 'leave',
				'edition'           => 'de',
				'left'              => '1',
				'all'               => 'filter',
				'back'              => 'edition=de&status=missing',
			)
		);
		$this->assertStringContainsString( 'notice=left', $redirect );
		$this->assertStringContainsString( 'count=53', $redirect );
		$this->assertStringContainsString( 'status=missing', $redirect );

		$list = $this->text( $this->render( array( 'edition' => 'de' ) ) );
		$this->assertStringContainsString( 'Left untranslated 53', $list );
		$this->assertStringContainsString( 'Left in English on purpose', $list );
	}

	public function test_a_row_is_left_untranslated_and_translated_after_all(): void {
		$posts = $this->fixture();
		$html  = $this->render( array( 'edition' => 'de' ) );

		$this->assertMatchesRegularExpression( '/view=leave&#038;objects=post%3A' . $posts['missing'] . '&#038;left=1&#038;edition=de" data-sitechorus-dialog aria-haspopup="dialog">Leave untranslated/', $html );

		$confirm = $this->text(
			$this->render(
				array(
					'view'    => 'leave',
					'objects' => 'post:' . $posts['missing'] . ',post:' . $posts['current'],
					'left'    => '1',
					'edition' => 'de',
				)
			)
		);
		$this->assertStringContainsString( 'Leave 1 item untranslated in German?', $confirm );
		$this->assertStringContainsString( '1 row does not apply and is left as it is.', $confirm );

		$this->assertStringContainsString(
			'notice=left',
			(string) $this->submit(
				array(
					'sitechorus_action' => 'leave',
					'edition'           => 'de',
					'left'              => '1',
					'objects'           => 'post:' . $posts['missing'],
				)
			)
		);

		$html = $this->render( array( 'edition' => 'de' ) );
		$this->assertMatchesRegularExpression( '/<tr data-sitechorus-row="post:' . $posts['missing'] . '".*?sc-chip--dashed[^>]*data-sitechorus-translate=[^>]*>Left in English on purpose/s', $html, 'The chip leads to the Translate dialog: translating it on purpose still works.' );
		$this->assertMatchesRegularExpression( '/left=0&#038;edition=de" data-sitechorus-dialog aria-haspopup="dialog">Translate after all/', $html );

		$this->assertStringContainsString(
			'notice=unleft',
			(string) $this->submit(
				array(
					'sitechorus_action' => 'leave',
					'edition'           => 'de',
					'left'              => '0',
					'objects'           => 'post:' . $posts['missing'],
				)
			)
		);
		$this->assertStringContainsString(
			'1 item is missing in German again, so it will be translated.',
			$this->text(
				$this->render(
					array(
						'edition' => 'de',
						'notice'  => 'unleft',
						'count'   => '1',
					)
				)
			)
		);
	}

	public function test_mark_all_not_checked_asks_once_and_returns_to_the_overview(): void {
		$posts   = $this->fixture();
		$confirm = $this->text(
			$this->render(
				array(
					'view'    => 'mark',
					'all'     => 'not_checked',
					'edition' => 'de',
					'from'    => 'overview',
				)
			)
		);

		$this->assertStringContainsString( 'Mark 1 German translation as up to date?', $confirm );
		$this->assertStringContainsString( 'Use this when they are the German your visitors see today.', $confirm );

		$redirect = (string) $this->submit(
			array(
				'sitechorus_action' => 'mark',
				'edition'           => 'de',
				'all'               => 'not_checked',
				'from'              => 'overview',
			)
		);

		$this->assertStringContainsString( 'page=sitechorus&', $redirect );
		$this->assertStringContainsString( 'notice=marked', $redirect );
		$this->assertStringContainsString( 'count=1', $redirect );
		$this->assertSame(
			array(),
			( new \SiteChorus\Content\ContentCatalog() )->list(
				Actor::command_line(),
				array(
					'edition' => 'de',
					'status'  => 'unknown_baseline',
					'kind'    => 'post',
				),
				10
			)['items']
		);
		unset( $posts );
	}

	public function test_mark_all_not_checked_in_every_language_names_each_count_and_marks_each_language(): void {
		$posts = $this->fixture();
		$this->add_edition( 'fr', 'French' );
		$catalog = new \SiteChorus\Content\ContentCatalog();

		foreach ( array( 'current', 'outdated' ) as $key ) {
			$french = EditionContext::creating_in( 'fr', fn () => self::factory()->post->create( array( 'post_status' => 'publish' ) ) );
			( new TranslationGroups() )->link(
				Actor::system(),
				'post',
				array(
					array( 'id' => $posts[ $key ] ),
					array( 'id' => $french ),
				)
			);
		}

		$this->settle();

		$confirm = $this->text(
			$this->render(
				array(
					'view' => 'mark',
					'all'  => 'not_checked',
					'from' => 'overview',
				)
			)
		);

		$this->assertStringContainsString( 'Mark 3 translations as up to date?', $confirm );
		$this->assertStringContainsString( 'German: 1 translation', $confirm );
		$this->assertStringContainsString( 'French: 2 translations', $confirm );
		$this->assertStringContainsString( 'Mark 3 as up to date', $confirm );

		$redirect = (string) $this->submit(
			array(
				'sitechorus_action' => 'mark',
				'edition'           => '',
				'all'               => 'not_checked',
				'from'              => 'overview',
			)
		);

		$this->assertStringContainsString( 'page=sitechorus&', $redirect );
		$this->assertStringContainsString( 'notice=marked_all&', $redirect, 'One notice for every language.' );
		$this->assertStringContainsString( 'count=3', $redirect );

		foreach ( array( 'de', 'fr' ) as $edition ) {
			$this->assertSame(
				array(),
				$catalog->list(
					Actor::command_line(),
					array(
						'edition' => $edition,
						'status'  => 'unknown_baseline',
						'kind'    => 'post',
					),
					10
				)['items'],
				$edition . ' has nothing left to check.'
			);
		}
	}

	public function test_mark_as_up_to_date_is_refused_without_the_rights(): void {
		$posts      = $this->fixture();
		$translator = self::factory()->user->create( array( 'role' => 'contributor' ) );
		get_userdata( $translator )->add_cap( Capabilities::TRANSLATE );
		wp_set_current_user( $translator );

		$this->assertNull(
			$this->submit(
				array(
					'sitechorus_action' => 'mark',
					'edition'           => 'de',
					'objects'           => 'post:' . $posts['outdated'],
				)
			)
		);
		$this->assertStringContainsString( 'notice-error', $this->render( array( 'edition' => 'de' ) ) );
	}

	public function test_link_as_translations_links_one_row_per_language_and_refuses_two_in_one(): void {
		$this->add_edition( 'de', 'German' );
		$english = $this->post( 'Herb spiral' );
		$second  = $this->post( 'Herb garden' );
		$german  = EditionContext::creating_in( 'de', fn () => $this->post( 'Kräuterspirale' ) );
		$this->settle();

		$opened = $this->render(
			array(
				'view'    => 'link',
				'objects' => "post:{$english},post:{$second},post:{$german}",
				'edition' => 'de',
			)
		);
		$dialog = $this->text( $opened );
		$this->assertStringContainsString( 'Pick one row per language', $dialog );
		$this->assertStringContainsString( 'Kräuterspirale German', $dialog );
		preg_match_all( '/name="members\[\]" value="([^"]+)"[^>]* checked/', $opened, $checked );
		$this->assertSame( array( "post:{$english}", "post:{$german}" ), $checked[1], 'The dialog opens with the first row of each language ticked.' );
		$this->assertStringNotContainsString( 'already', $dialog );

		$this->assertNull(
			$this->submit(
				array(
					'sitechorus_action' => 'link',
					'edition'           => 'de',
					'members'           => array( "post:{$english}", "post:{$second}", "post:{$german}" ),
				)
			)
		);
		$refused = $this->render(
			array(
				'view'    => 'link',
				'objects' => "post:{$english},post:{$second},post:{$german}",
				'edition' => 'de',
			)
		);
		$this->assertStringContainsString( '"Herb spiral" and "Herb garden" are both in English. Pick one row per language.', $this->text( $refused ) );
		$this->assertStringContainsString( 'aria-invalid="true"', $refused );
		preg_match_all( '/name="members\[\]" value="([^"]+)"[^>]* checked/', $refused, $checked );
		$this->assertSame( array( "post:{$english}", "post:{$second}", "post:{$german}" ), $checked[1], 'After a refusal the rows that were sent stay ticked.' );
		$this->assertNull( ( new Members() )->of( ( new ContentObjects() )->get( ObjectRef::post( $english ) ) )->group );

		$redirect = (string) $this->submit(
			array(
				'sitechorus_action' => 'link',
				'edition'           => 'de',
				'members'           => array( "post:{$english}", "post:{$german}" ),
			)
		);
		$this->assertStringContainsString( 'notice=linked', $redirect );
		$this->assertNotNull( ( new Members() )->of( ( new ContentObjects() )->get( ObjectRef::post( $english ) ) )->group );

		// A row that is already part of a group says what that means.
		$linked = $this->text(
			$this->render(
				array(
					'view'    => 'link',
					'objects' => "post:{$english},post:{$second}",
					'edition' => 'de',
				)
			)
		);
		$this->assertStringContainsString( 'Herb spiral English · Post · already has translations', $linked );
		$this->assertStringNotContainsString( 'already linked', $linked );

		$this->assertNull(
			$this->submit(
				array(
					'sitechorus_action' => 'link',
					'edition'           => 'de',
					'members'           => array( "post:{$second}", 'term:1' ),
				)
			)
		);
	}

	public function test_two_unlinked_posts_are_linked_from_the_list_on_a_two_language_site(): void {
		global $wpdb;

		$this->add_edition( 'de', 'German' );
		$english = $this->post( 'Herb spiral' );
		$german  = EditionContext::creating_in( 'de', fn () => $this->post( 'Kräuterspirale' ) );
		$this->settle();

		// "All" in German lists the English original and the German post written in German.
		$html = $this->render();
		$this->assertMatchesRegularExpression( '/<select id="sitechorus-edition" name="edition"><option value="de" selected=\'selected\'>German<\/option><\/select>/', $html, 'German is the only language to choose.' );
		$this->assertStringContainsString( 'value="post:' . $english . '"', $html );
		$this->assertStringContainsString( 'value="post:' . $german . '"', $html );
		$this->assertMatchesRegularExpression( '/<tr data-sitechorus-row="post:' . $german . '".*?<span data-sitechorus-chip="de"><span class="sc-muted sc-small">Original<\/span>/s', $html );
		$this->assertStringContainsString( 'All 3', $this->text( $html ), 'The English post, the default category and the German post.' );

		// Check both rows, choose "Link as translations…", confirm the dialog as it is.
		$_GET = array(
			'page'    => Screens::TRANSLATIONS,
			'edition' => 'de',
			'bulk'    => 'link',
			'rows'    => array( 'post:' . $english, 'post:' . $german ),
		);
		wp_parse_str( (string) wp_parse_url( (string) TranslationsScreen::bulk_redirect(), PHP_URL_QUERY ), $dialog );
		$page = $this->render( $dialog );
		preg_match_all( '/name="members\[\]" value="([^"]+)"[^>]* checked/', $page, $checked );
		$this->assertSame( array( 'post:' . $english, 'post:' . $german ), $checked[1] );

		$redirect = (string) $this->submit(
			array(
				'sitechorus_action' => 'link',
				'edition'           => 'de',
				'members'           => $checked[1],
			)
		);
		$this->assertStringContainsString( 'notice=linked', $redirect );

		$groups = $wpdb->get_col( $wpdb->prepare( "SELECT group_id FROM %i WHERE object_type = 'post' AND object_id IN (%d, %d)", $wpdb->prefix . 'sitechorus_index', $english, $german ) );
		$this->assertCount( 2, $groups );
		$this->assertNotSame( '', $groups[0] );
		$this->assertSame( $groups[0], $groups[1], 'Both posts are one group now.' );

		// The German post is the German version now, not a row of its own.
		$after = $this->render();
		$this->assertStringNotContainsString( 'value="post:' . $german . '"', $after );
		$this->assertStringContainsString(
			'Linked 2 items as translations of each other.',
			$this->text(
				$this->render(
					array(
						'notice' => 'linked',
						'count'  => '2',
					)
				)
			)
		);
	}
}
