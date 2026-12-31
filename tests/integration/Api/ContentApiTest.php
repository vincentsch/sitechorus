<?php
/**
 * Content and translation state through the API.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Security\Capabilities;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Tests\Support\ApiTestCase;

final class ContentApiTest extends ApiTestCase {

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German' );
		$this->login_with_application_password( $this->admin() );
	}

	/**
	 * IDs of a content list.
	 *
	 * @param array<string,mixed> $query Query.
	 * @return list<int>
	 */
	private function ids( array $query ): array {
		return array_column( $this->data( $this->api( 'GET', '/content', $query ) )['items'], 'id' );
	}

	/**
	 * Link two posts or terms, the second in German.
	 */
	private function link( string $kind, int $original, int $german ): string {
		return $this->data(
			$this->api(
				'POST',
				'/groups',
				array(),
				array(
					'members' => array(
						array(
							'kind' => $kind,
							'id'   => $original,
						),
						array(
							'kind'    => $kind,
							'id'      => $german,
							'edition' => 'de',
						),
					),
				)
			)
		)['group'];
	}

	public function test_the_three_documented_examples(): void {
		$hello = self::factory()->post->create(
			array(
				'post_title'   => 'Hello',
				'post_excerpt' => '',
				'post_content' => '<!-- wp:paragraph --><p>Hello there, reader.</p><!-- /wp:paragraph -->',
			)
		);

		// An original with a draft German copy.
		$with_draft = self::factory()->post->create( array( 'post_title' => 'Prices' ) );
		$draft      = $this->data( $this->api( 'POST', '/content/post/' . $with_draft . '/translations', array(), array( 'edition' => 'de' ) ) )['post_id'];

		// A published German translation linked by hand.
		$original = self::factory()->post->create( array( 'post_title' => 'Contact' ) );
		$german   = self::factory()->post->create( array( 'post_title' => 'Kontakt' ) );
		$group    = $this->link( 'post', $original, $german );

		// GET /content?edition=de&status=missing: everything not yet in German.
		$missing = $this->data(
			$this->api(
				'GET',
				'/content',
				array(
					'edition' => 'de',
					'status'  => 'missing',
					'kind'    => 'post',
				)
			)
		);
		$this->assertSame( array( $hello ), array_column( $missing['items'], 'id' ) );
		$this->assertNull( $missing['next_cursor'] );
		$item = $missing['items'][0];
		$this->assertSame( 'post', $item['kind'] );
		$this->assertSame( 'post', $item['type'] );
		$this->assertSame( 'Hello', $item['title'] );
		$this->assertSame( 'en', $item['edition'] );
		$this->assertNull( $item['group'] );
		$this->assertNull( $item['role'] );
		$this->assertSame(
			array(
				'id'                   => null,
				'role'                 => null,
				'status'               => 'missing',
				'needs_update'         => false,
				'conflicts'            => 0,
				'left_untranslated_by' => null,
				'market_reason'        => null,
				'taken_by'             => null,
				'url'                  => null,
				'changed_parts'        => null,
			),
			$item['translations']['de']
		);
		$this->assertSame( 5, $item['words'], 'The words a new translation sends: its parts and its slug.' );
		$this->assertStringContainsString( 'post.php?post=' . $hello . '&action=edit', $item['links']['admin'] );
		$this->assertSame( get_permalink( $hello ), $item['links']['view'] );
		$this->assertSame( rest_url( 'sitechorus/v1/content/post/' . $hello ), $item['links']['api'] );

		// GET /content?edition=de&status=draft.
		$drafts = $this->data(
			$this->api(
				'GET',
				'/content',
				array(
					'edition' => 'de',
					'status'  => 'draft',
				)
			)
		);
		$this->assertSame( array( $with_draft ), array_column( $drafts['items'], 'id' ) );
		$this->assertSame( 'original', $drafts['items'][0]['role'] );
		$this->assertSame(
			array(
				'id'                   => $draft,
				'role'                 => 'translation',
				'status'               => 'draft',
				'needs_update'         => false,
				'conflicts'            => 0,
				'left_untranslated_by' => null,
				'market_reason'        => null,
				'taken_by'             => null,
				'url'                  => null,
				'changed_parts'        => null,
			),
			$drafts['items'][0]['translations']['de']
		);

		$this->assertSame(
			array( $original ),
			$this->ids(
				array(
					'edition' => 'de',
					'status'  => 'unknown_baseline',
				)
			)
		);

		// GET /content/post/{id} of the published German translation linked by hand.
		$detail = $this->data( $this->api( 'GET', '/content/post/' . $german ) );
		$this->assertSame( 'de', $detail['edition'] );
		$this->assertSame( 'translation', $detail['role'] );
		$this->assertSame( $group, $detail['group'] );
		$this->assertSame( $original, $detail['source_id'] );
		$this->assertSame( 'human', $detail['origin'] );
		$this->assertSame( 'unknown_baseline', $detail['status'] );
		$this->assertNull( $detail['baseline'], 'A translation linked by hand has no baseline.' );
		$this->assertSame(
			array(
				'en' => array(
					'id'                   => $original,
					'title'                => 'Contact',
					'post_status'          => 'publish',
					'role'                 => 'original',
					'status'               => null,
					'needs_update'         => false,
					'conflicts'            => 0,
					'left_untranslated_by' => null,
					'market_reason'        => null,
					'taken_by'             => null,
					'url'                  => null,
					'editable'             => true,
					'source'               => null,
					'origin'               => null,
					'changed_parts'        => null,
					'translating'          => false,
					'view'                 => get_permalink( $original ),
					'auto_update_queued'   => false,
				),
				'de' => array(
					'id'                   => $german,
					'title'                => 'Kontakt',
					'post_status'          => 'publish',
					'role'                 => 'translation',
					'status'               => 'unknown_baseline',
					'needs_update'         => false,
					'conflicts'            => 0,
					'left_untranslated_by' => null,
					'market_reason'        => null,
					'taken_by'             => null,
					'url'                  => null,
					'editable'             => true,
					'source'               => null,
					'origin'               => 'human',
					'changed_parts'        => null,
					'translating'          => false,
					'view'                 => get_permalink( $german ),
					'auto_update_queued'   => false,
				),
			),
			$detail['members']
		);

		// Without status, edition lists the objects in that edition.
		$this->assertSame(
			array( $draft, $german ),
			$this->ids(
				array(
					'edition' => 'de',
					'kind'    => 'post',
				)
			)
		);
	}

	public function test_content_show_gives_each_language_versions_publication_status(): void {
		$this->add_edition( 'fr', 'French' );
		$this->add_edition( 'es', 'Spanish' );
		$this->add_edition( 'it', 'Italian' );
		$original  = self::factory()->post->create( array( 'post_title' => 'Raised bed' ) );
		$published = $this->data(
			$this->api(
				'POST',
				'/content/post/' . $original . '/translations',
				array(),
				array(
					'edition' => 'de',
					'status'  => 'publish',
				)
			)
		)['post_id'];
		$draft     = $this->data( $this->api( 'POST', '/content/post/' . $original . '/translations', array(), array( 'edition' => 'fr' ) ) )['post_id'];
		$scheduled = self::factory()->post->create(
			array(
				'post_title'  => 'Bancal elevado',
				'post_status' => 'future',
				'post_date'   => '2030-01-01 10:00:00',
			)
		);
		$this->assertSame(
			200,
			$this->api(
				'POST',
				'/groups',
				array(),
				array(
					'members' => array(
						array(
							'kind' => 'post',
							'id'   => $original,
						),
						array(
							'kind'    => 'post',
							'id'      => $scheduled,
							'edition' => 'es',
						),
					),
				)
			)->get_status()
		);

		$members = $this->data( $this->api( 'GET', '/content/post/' . $original ) )['members'];

		$this->assertSame( 'publish', $members['en']['post_status'] );
		$this->assertSame( 'publish', $members['de']['post_status'] );
		$this->assertSame( $published, $members['de']['id'] );
		$this->assertSame( 'draft', $members['fr']['post_status'] );
		$this->assertSame( 'future', $members['es']['post_status'] );
		$this->assertNull( $members['it']['post_status'], 'A missing version has none.' );

		// A term has none.
		$garden = self::factory()->category->create( array( 'name' => 'Garden' ) );
		$garten = self::factory()->category->create( array( 'name' => 'Garten' ) );
		$this->link( 'term', $garden, $garten );
		$this->assertNull( $this->data( $this->api( 'GET', '/content/term/' . $garden ) )['members']['de']['post_status'] );

		// A caller who may not read someone else's French draft sees neither its title nor its status.
		add_role( 'sitechorus_test_translator', 'Translator', get_role( 'contributor' )->capabilities + array( Capabilities::TRANSLATE => true ) );
		$this->login_with_application_password( self::factory()->user->create( array( 'role' => 'sitechorus_test_translator' ) ) );
		$members = $this->data( $this->api( 'GET', '/content/post/' . $original ) )['members'];

		$this->assertSame( $draft, $members['fr']['id'] );
		$this->assertNull( $members['fr']['title'] );
		$this->assertNull( $members['fr']['post_status'] );
		$this->assertSame( 'publish', $members['de']['post_status'] );
	}

	public function test_content_show_names_each_language_version_by_its_title(): void {
		$this->add_edition( 'fr', 'French' );
		$author   = self::factory()->user->create( array( 'role' => 'author' ) );
		$original = self::factory()->post->create( array( 'post_title' => 'Fish &amp; Chips' ) );
		$draft    = $this->data( $this->api( 'POST', '/content/post/' . $original . '/translations', array(), array( 'edition' => 'de' ) ) )['post_id'];
		wp_update_post(
			array(
				'ID'          => $draft,
				'post_title'  => 'Fisch mit Pommes',
				'post_author' => $author,
			)
		);

		$members = $this->data( $this->api( 'GET', '/content/post/' . $original ) )['members'];
		$this->assertSame( 'Fish & Chips', $members['en']['title'], 'Plain text, without entities.' );
		$this->assertSame( 'Fisch mit Pommes', $members['de']['title'], 'The German version by its own title, not by its address.' );
		$this->assertSame( array( 'id', 'title', 'post_status', 'role' ), array_slice( array_keys( $members['de'] ), 0, 4 ), 'The title and the publication status follow the ID.' );
		$this->assertNull( $members['fr']['id'] );
		$this->assertNull( $members['fr']['title'], 'A missing version has no title.' );
		$this->assertSame( 'Fisch mit Pommes', $this->data( $this->api( 'GET', '/content/post/' . $draft ) )['members']['de']['title'], 'The view of the translation names it too.' );

		// The list items keep their translation entries without titles.
		$listed = $this->data( $this->api( 'GET', '/content', array( 'include' => (string) $original ) ) )['items'][0];
		$this->assertSame( array( 'id', 'role', 'status', 'needs_update', 'conflicts', 'left_untranslated_by', 'market_reason', 'taken_by', 'url', 'changed_parts' ), array_keys( $listed['translations']['de'] ) );

		// A term by its name.
		$garden = self::factory()->category->create( array( 'name' => 'Garden' ) );
		$garten = self::factory()->category->create( array( 'name' => 'Garten' ) );
		$this->link( 'term', $garden, $garten );
		$terms = $this->data( $this->api( 'GET', '/content/term/' . $garden ) )['members'];
		$this->assertSame( 'Garden', $terms['en']['title'] );
		$this->assertSame( 'Garten', $terms['de']['title'] );
		$this->assertNull( $terms['fr']['title'] );

		// A translator reads the published original, but not someone else's German draft.
		add_role( 'sitechorus_test_translator', 'Translator', get_role( 'contributor' )->capabilities + array( Capabilities::TRANSLATE => true ) );
		$this->login_with_application_password( self::factory()->user->create( array( 'role' => 'sitechorus_test_translator' ) ) );
		$members = $this->data( $this->api( 'GET', '/content/post/' . $original ) )['members'];
		$this->assertSame( 'Fish & Chips', $members['en']['title'] );
		$this->assertSame( $draft, $members['de']['id'] );
		$this->assertSame( 'draft', $members['de']['status'] );
		$this->assertNull( $members['de']['title'], 'The caller may not read the draft, so its title stays out.' );
	}

	public function test_content_show_says_which_versions_the_caller_may_edit(): void {
		$this->add_edition( 'fr', 'French' );
		$this->add_edition( 'es', 'Spanish' );
		$admin  = get_current_user_id();
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		get_user_by( 'id', $author )->add_cap( Capabilities::TRANSLATE );

		// The author's published original, with a published German version and a French draft someone else made.
		$original = self::factory()->post->create(
			array(
				'post_title'  => 'Raised bed',
				'post_author' => $author,
			)
		);
		$german   = $this->data(
			$this->api(
				'POST',
				'/content/post/' . $original . '/translations',
				array(),
				array(
					'edition' => 'de',
					'status'  => 'publish',
				)
			)
		)['post_id'];
		$french   = $this->data( $this->api( 'POST', '/content/post/' . $original . '/translations', array(), array( 'edition' => 'fr' ) ) )['post_id'];
		foreach ( array( $german, $french ) as $id ) {
			wp_update_post(
				array(
					'ID'          => $id,
					'post_author' => $admin,
				)
			);
		}

		// Categories need the taxonomy's own right.
		$garden = self::factory()->category->create( array( 'name' => 'Garden' ) );
		$garten = self::factory()->category->create( array( 'name' => 'Garten' ) );
		$this->link( 'term', $garden, $garten );

		$editable = static fn ( array $entries ): array => array_map( static fn ( array $entry ): bool => $entry['editable'], $entries );

		// An editor may edit every version; a language without one has nothing to edit.
		$this->login_with_application_password( $editor );
		$detail = $this->data( $this->api( 'GET', '/content/post/' . $original ) );
		$this->assertSame(
			array(
				'en' => true,
				'de' => true,
				'fr' => true,
				'es' => false,
			),
			$editable( $detail['members'] )
		);
		$this->assertSame(
			array(
				'de' => true,
				'fr' => true,
				'es' => false,
			),
			$editable( $detail['translations'] )
		);
		$this->assertSame(
			array(
				'en' => true,
				'de' => true,
				'fr' => false,
				'es' => false,
			),
			$editable( $this->data( $this->api( 'GET', '/content/term/' . $garden ) )['members'] )
		);

		// The author may edit only their own original: the edit screens of the others would refuse them.
		$this->login_with_application_password( $author );
		$detail = $this->data( $this->api( 'GET', '/content/post/' . $original ) );
		$this->assertSame(
			array(
				'en' => true,
				'de' => false,
				'fr' => false,
				'es' => false,
			),
			$editable( $detail['members'] )
		);
		$this->assertSame(
			array(
				'de' => false,
				'fr' => false,
				'es' => false,
			),
			$editable( $detail['translations'] )
		);
		$this->assertSame( get_permalink( $german ), $detail['members']['de']['view'], 'The published German version has a public address to lead to.' );
		$this->assertNull( $detail['members']['fr']['view'], 'The French draft has none.' );

		// The German version's own view says the same about its original.
		$this->assertSame(
			array(
				'en' => true,
				'fr' => false,
				'es' => false,
			),
			$editable( $this->data( $this->api( 'GET', '/content/post/' . $german ) )['translations'] )
		);

		// Neither category is the author's to edit.
		$this->assertSame(
			array(
				'en' => false,
				'de' => false,
				'fr' => false,
				'es' => false,
			),
			$editable( $this->data( $this->api( 'GET', '/content/term/' . $garden ) )['members'] )
		);

		// The lists stay as they are, so no row costs a check.
		$listed = $this->data( $this->api( 'GET', '/content', array( 'include' => (string) $original ) ) )['items'][0];
		$this->assertArrayNotHasKey( 'editable', $listed['translations']['de'] );
	}

	public function test_a_link_answers_titles_and_what_it_did_on_the_real_call(): void {
		$english = self::factory()->post->create( array( 'post_title' => 'Our team' ) );
		$german  = self::factory()->post->create( array( 'post_title' => 'Unser Team' ) );
		$body    = array(
			'members' => array(
				array(
					'kind' => 'post',
					'id'   => $english,
				),
				array(
					'kind'    => 'post',
					'id'      => $german,
					'edition' => 'de',
				),
			),
		);

		$preview = $this->data( $this->api( 'POST', '/groups', array( 'dry_run' => 'true' ), $body ) );
		$this->assertSame( array( 'Our team', 'Unser Team' ), array_column( $preview['members'], 'title' ) );
		$this->assertSame( array( 'post', 'post' ), array_column( $preview['members'], 'type' ) );
		$this->assertSame( 'Unser Team', $preview['assignments'][0]['title'] );
		$this->assertSame( 'Link these as translations of each other: "Our team" (English), "Unser Team" (German).', $preview['summary'][0] );
		$this->assertContains( 'The language switcher will lead from each of them to the others where they are published and their language is live. The language links for search engines will do the same for the pages they may index.', $preview['summary'] );

		$response = $this->api( 'POST', '/groups', array(), $body );
		$this->assertSame( 201, $response->get_status() );

		$linked = $this->data( $response );
		$this->assertSame( $preview['members'], $linked['members'] );
		$this->assertSame(
			array(
				'Linked "Our team" (English) and "Unser Team" (German) as translations of each other.',
				'Moved "Unser Team" from English to German first.',
				'Their texts and publication states did not change.',
				'The language switcher now leads from each of them to the others where they are published and their language is live. The language links for search engines do the same for the pages they may index.',
				'SiteChorus has no record yet of which version of "Our team" "Unser Team" matches, so it is Not checked yet until someone marks it as up to date. Until then, a change of the original does not mark it as outdated.',
			),
			$linked['summary']
		);

		$again = $this->data( $this->api( 'POST', '/groups', array(), $body ) );
		$this->assertFalse( $again['changed'] );
		$this->assertSame( array( 'Nothing changed.' ), $again['summary'] );

		// As the summary says: a change of the original leaves the translation Not checked yet, not outdated.
		$this->assertIsInt(
			wp_update_post(
				array(
					'ID'           => $english,
					'post_content' => '<!-- wp:paragraph --><p>Four of us run the farm now.</p><!-- /wp:paragraph -->',
				),
				true
			)
		);
		$translation = $this->data( $this->api( 'GET', '/content/post/' . $german ) );
		$this->assertSame( 'unknown_baseline', $translation['status'] );
		$this->assertNull( $translation['baseline'] );
		$this->assertFalse( $translation['members']['de']['needs_update'] );
		$this->assertSame(
			array( $english ),
			$this->ids(
				array(
					'edition' => 'de',
					'status'  => 'unknown_baseline',
				)
			)
		);
		$this->assertSame(
			array(),
			$this->ids(
				array(
					'edition' => 'de',
					'status'  => 'outdated',
				)
			)
		);
	}

	public function test_coverage_says_what_it_counts(): void {
		$coverage = $this->data( $this->api( 'GET', '/coverage' ) );
		$counted  = $coverage['counted'];

		$this->assertContains( 'post', $counted['post_types'] );
		$this->assertContains( 'page', $counted['post_types'] );

		foreach ( array( 'wp_template', 'wp_template_part', 'wp_block', 'wp_navigation' ) as $site_part ) {
			$this->assertNotContains( $site_part, $counted['post_types'], 'Site parts are not counted.' );
		}

		$this->assertContains( 'category', $counted['taxonomies'] );
		$this->assertContains( 'post_tag', $counted['taxonomies'] );
		$this->assertStringStartsWith( 'Counts published ', $counted['sentence'] );
		$this->assertStringContainsString( 'posts', $counted['sentence'] );
		$this->assertStringContainsString( 'pages', $counted['sentence'] );
		$this->assertStringContainsString( 'categories', $counted['sentence'] );
		$this->assertStringEndsWith( 'Site parts such as templates and menus, and unpublished originals, are not counted. The content list shows them.', $counted['sentence'] );

		// The rows themselves do not change, and the same field comes with `by=type`.
		$this->assertSame( array( 'edition', 'post' ), array( $coverage['by'], $coverage['items'][0]['kind'] ) );
		$this->assertSame( $counted, $this->data( $this->api( 'GET', '/coverage', array( 'by' => 'type' ) ) )['counted'] );
	}

	public function test_a_copy_that_is_not_published_says_to_translate_its_parts_next(): void {
		$contact = self::factory()->post->create( array( 'post_title' => 'Contact' ) );
		$step    = array(
			'text'   => 'The German copy is not published yet and still has the English text. Translate its parts next, and publish it with them.',
			'cli'    => "sitechorus segments get {$contact} --edition de --json",
			'wp_cli' => "wp sitechorus segments get {$contact} --edition=de",
			'api'    => array(
				'method' => 'GET',
				'path'   => "/content/post/{$contact}/segments?edition=de",
			),
		);

		$dry = $this->data( $this->api( 'POST', "/content/post/{$contact}/translations", array( 'dry_run' => 'true' ), array( 'edition' => 'de' ) ) );
		$this->assertSame( 'Copy "Contact" into German as a draft.', $dry['summary'][0] );
		$this->assertSame( $step, $dry['next_step'] );

		$response = $this->api( 'POST', "/content/post/{$contact}/translations", array(), array( 'edition' => 'de' ) );
		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( $step, $this->data( $response )['next_step'] );

		// The copy of an original that is not published stays as unpublished, so it is not published with its parts either.
		$prices = self::factory()->post->create(
			array(
				'post_title'  => 'Prices',
				'post_status' => 'private',
			)
		);
		$copied = $this->data(
			$this->api(
				'POST',
				"/content/post/{$prices}/translations",
				array(),
				array(
					'edition' => 'de',
					'status'  => 'publish',
				)
			)
		);
		$this->assertSame( 'private', $copied['status'] );
		$this->assertSame( 'The German copy is not published and still has the English text. Translate its parts next.', $copied['next_step']['text'] );
		$this->assertSame( "/content/post/{$prices}/segments?edition=de", $copied['next_step']['api']['path'] );

		// A published copy and a term copy have nothing to add.
		$team = self::factory()->post->create( array( 'post_title' => 'Team' ) );
		$this->assertNull(
			$this->data(
				$this->api(
					'POST',
					"/content/post/{$team}/translations",
					array(),
					array(
						'edition' => 'de',
						'status'  => 'publish',
					)
				)
			)['next_step']
		);

		$garden = self::factory()->category->create( array( 'name' => 'Garden' ) );
		$term   = $this->data( $this->api( 'POST', "/content/term/{$garden}/translations", array(), array( 'edition' => 'de' ) ) );
		$this->assertArrayHasKey( 'next_step', $term );
		$this->assertNull( $term['next_step'] );
	}

	public function test_content_the_background_assignment_has_not_reached_is_listed_by_its_group(): void {
		$waiting = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		wp_delete_object_term_relationships( $waiting, 'sitechorus_edition' );
		( new IndexTable() )->remove( ObjectRef::post( $waiting ) );
		$this->assertNull( $this->stored_edition( ObjectRef::post( $waiting ) ) );

		$query = array(
			'edition' => 'de',
			'kind'    => 'post',
		);
		$this->assertSame( array( $waiting ), $this->ids( $query + array( 'status' => 'missing' ) ), 'Without an edition it counts as the main edition.' );

		$copy = $this->data( $this->api( 'POST', '/content/post/' . $waiting . '/translations', array(), array( 'edition' => 'de' ) ) );

		$this->assertSame( 'en', $this->stored_edition( ObjectRef::post( $waiting ) ), 'Joining a group stores its edition.' );
		$this->assert_consistent( ObjectRef::post( $waiting ) );
		$this->assertSame( array(), $this->ids( $query + array( 'status' => 'missing' ) ) );
		$this->assertSame( array( $waiting ), $this->ids( $query + array( 'status' => 'draft' ) ) );
		$this->assertSame( $copy['post_id'], $this->data( $this->api( 'GET', '/content/post/' . $waiting ) )['translations']['de']['id'] );

		// Linking does the same.
		$english = self::factory()->post->create();
		wp_delete_object_term_relationships( $english, 'sitechorus_edition' );
		( new IndexTable() )->remove( ObjectRef::post( $english ) );
		$this->link( 'post', $english, self::factory()->post->create() );
		$this->assert_consistent( ObjectRef::post( $english ) );
	}

	public function test_a_linked_term_and_term_statuses(): void {
		$news          = self::factory()->category->create( array( 'name' => 'News' ) );
		$nachrichten   = self::factory()->category->create( array( 'name' => 'Nachrichten' ) );
		$uncategorized = (int) get_option( 'default_category' );
		$group         = $this->link( 'term', $news, $nachrichten );

		$detail = $this->data( $this->api( 'GET', '/content/term/' . $nachrichten ) );
		$this->assertSame( 'term', $detail['kind'] );
		$this->assertSame( 'category', $detail['type'] );
		$this->assertSame( 'Nachrichten', $detail['title'] );
		$this->assertSame( $group, $detail['group'] );
		$this->assertSame( 'up_to_date', $detail['status'], 'A term with a translation is up to date: terms are never draft or Not checked yet.' );
		$this->assertNull( $detail['post_status'] );
		$this->assertNull( $detail['modified_at'] );
		$this->assertStringContainsString( 'term.php?taxonomy=category&tag_ID=' . $nachrichten, $detail['links']['admin'] );

		$query = array(
			'edition' => 'de',
			'kind'    => 'term',
		);
		$this->assertSame( array( $news ), $this->ids( $query + array( 'status' => 'up_to_date' ) ) );
		$this->assertSame( array(), $this->ids( $query + array( 'status' => 'unknown_baseline' ) ) );
		$this->assertSame( array(), $this->ids( $query + array( 'status' => 'outdated' ) ) );
		$this->assertSame( array(), $this->ids( $query + array( 'status' => 'draft' ) ) );
		$this->assertSame( array( $uncategorized ), $this->ids( $query + array( 'status' => 'missing' ) ) );
		$this->assertSame( array( $nachrichten ), $this->ids( $query ) );
		$this->assertSame(
			array( $news ),
			$this->ids(
				array(
					'taxonomy' => 'category',
					'search'   => 'New',
				)
			)
		);
	}

	public function test_modified_after_applies_to_posts_only(): void {
		$post = self::factory()->post->create();
		self::factory()->category->create();

		$after = array( 'modified_after' => '2000-01-01T00:00:00Z' );

		$this->assert_error( $this->api( 'GET', '/content', $after + array( 'kind' => 'term' ) ), 400, 'sitechorus_filter_unsupported' );
		$this->assert_error( $this->api( 'GET', '/content', $after + array( 'taxonomy' => 'category' ) ), 400, 'sitechorus_filter_unsupported' );

		$items = $this->data( $this->api( 'GET', '/content', $after ) )['items'];
		$this->assertSame( array( $post ), array_column( $items, 'id' ), 'Without a kind, the list holds posts only.' );
		$this->assertSame( array( 'post' ), array_values( array_unique( array_column( $items, 'kind' ) ) ) );

		$this->assertSame( array(), $this->ids( array( 'modified_after' => gmdate( 'c', time() + HOUR_IN_SECONDS ) ) ) );
		$this->assert_error( $this->api( 'GET', '/content', array( 'modified_after' => 'yesterday' ) ), 400, 'sitechorus_invalid_parameter' );
	}

	public function test_modified_after_respects_the_offset_of_the_time_given(): void {
		global $wpdb;

		$post = self::factory()->post->create();
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_modified_gmt' => '2026-01-01 11:00:00',
				'post_modified'     => '2026-01-01 11:00:00',
			),
			array( 'ID' => $post )
		);
		clean_post_cache( $post );

		// The same moment, 10:00 UTC, written three ways: the post was modified after it.
		foreach ( array( '2026-01-01T10:00:00Z', '2026-01-01T12:00:00+02:00', '2026-01-01T05:00:00-05:00', '2026-01-01T10:00:00' ) as $time ) {
			$this->assertSame( array( $post ), $this->ids( array( 'modified_after' => $time ) ), $time );
		}

		// 11:00 UTC and later: not after it.
		foreach ( array( '2026-01-01T11:00:00Z', '2026-01-01T13:00:00+02:00', '2026-01-01T06:30:00-05:00' ) as $time ) {
			$this->assertSame( array(), $this->ids( array( 'modified_after' => $time ) ), $time );
		}

		$this->assertSame( '2026-01-01T11:00:00Z', $this->data( $this->api( 'GET', '/content/post/' . $post ) )['modified_at'] );
	}

	public function test_pages_follow_the_cursor_across_the_boundary_between_posts_and_terms(): void {
		$posts = array( self::factory()->post->create(), self::factory()->post->create() );
		$terms = array( (int) get_option( 'default_category' ), self::factory()->category->create(), self::factory()->tag->create() );
		sort( $terms );

		$first = $this->data( $this->api( 'GET', '/content', array( 'limit' => 2 ) ) );
		$this->assertSame( $posts, array_column( $first['items'], 'id' ) );
		$this->assertNotNull( $first['next_cursor'], 'The page ends exactly at the last post.' );

		// Content changes between pages: a new post appears, an earlier one goes away.
		$late = self::factory()->post->create();
		wp_delete_post( $posts[0], true );

		$second = $this->data(
			$this->api(
				'GET',
				'/content',
				array(
					'limit'  => 2,
					'cursor' => $first['next_cursor'],
				)
			)
		);
		$this->assertSame( array( $late, $terms[0] ), array_column( $second['items'], 'id' ) );
		$this->assertSame( array( 'post', 'term' ), array_column( $second['items'], 'kind' ) );

		$third = $this->data(
			$this->api(
				'GET',
				'/content',
				array(
					'limit'  => 2,
					'cursor' => $second['next_cursor'],
				)
			)
		);
		$this->assertSame( array( $terms[1], $terms[2] ), array_column( $third['items'], 'id' ) );
		$this->assertNull( $third['next_cursor'] );
	}

	public function test_filters_are_checked(): void {
		$this->assert_error( $this->api( 'GET', '/content', array( 'status' => 'missing' ) ), 400, 'sitechorus_invalid_filter' );
		$this->assert_error( $this->api( 'GET', '/content', array( 'status' => 'outdated' ) ), 400, 'sitechorus_invalid_filter' );
		$this->assert_error( $this->api( 'GET', '/content', array( 'status' => 'stale' ) ), 400, 'sitechorus_invalid_parameter' );
		$this->assert_error(
			$this->api(
				'GET',
				'/content',
				array(
					'kind'      => 'term',
					'post_type' => 'post',
				)
			),
			400,
			'sitechorus_filter_unsupported'
		);
		$this->assert_error( $this->api( 'GET', '/content', array( 'post_type' => 'attachment' ) ), 400, 'sitechorus_invalid_filter' );
		$this->assert_error( $this->api( 'GET', '/content', array( 'edition' => 'fr' ) ), 404, 'sitechorus_edition_not_found' );
		$this->assert_error( $this->api( 'GET', '/content/post/999999' ), 404, 'sitechorus_object_not_found' );

		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		self::factory()->post->create();
		$this->assertSame( array( $page ), $this->ids( array( 'post_type' => 'page' ) ) );
	}

	public function test_a_translator_sees_published_content_and_their_own_drafts(): void {
		add_role( 'sitechorus_test_translator', 'Translator', get_role( 'contributor' )->capabilities + array( Capabilities::TRANSLATE => true ) );
		$translator = self::factory()->user->create( array( 'role' => 'sitechorus_test_translator' ) );
		$author     = self::factory()->user->create( array( 'role' => 'author' ) );

		$published = self::factory()->post->create( array( 'post_author' => $author ) );
		$others    = self::factory()->post->create(
			array(
				'post_author' => $author,
				'post_status' => 'draft',
			)
		);
		$own       = self::factory()->post->create(
			array(
				'post_author' => $translator,
				'post_status' => 'draft',
			)
		);

		$this->login_with_application_password( $translator );

		$this->assertSame( array( $published, $own ), $this->ids( array( 'kind' => 'post' ) ) );
		$this->assertSame(
			array( $published ),
			$this->ids(
				array(
					'kind'  => 'post',
					'limit' => 1,
				)
			)
		);
		$this->assert_error( $this->api( 'GET', '/content/post/' . $others ), 403, 'sitechorus_forbidden' );

		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->login_with_application_password( $subscriber );
		$this->assert_error( $this->api( 'GET', '/content' ), 403, 'sitechorus_forbidden' );
	}
}
