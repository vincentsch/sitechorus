<?php
/**
 * A translation made from another translation (English, German made from it,
 * French made from the German) follows that one. Runs of the original leave
 * it out, and their estimate and result count it, name both posts and say
 * what to do.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Admin\ChangesScreen;
use SiteChorus\Admin\CompareScreen;
use SiteChorus\Admin\JobsScreen;
use SiteChorus\Admin\Screens;
use SiteChorus\Admin\TranslateRequest;
use SiteChorus\Admin\TranslationsFilter;
use SiteChorus\Admin\TranslationsScreen;
use SiteChorus\Api\NextStep;
use SiteChorus\Content\Coverage;
use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostCopier;
use SiteChorus\Content\PostRoles;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionService;
use SiteChorus\Jobs\ItemPlanner;
use SiteChorus\Jobs\JobService;
use SiteChorus\Jobs\RunRequest;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Sources\Registry;
use SiteChorus\Storage\JobsTable;
use SiteChorus\Storage\Ulid;
use SiteChorus\Sync\Record;
use SiteChorus\Sync\Tracking;
use SiteChorus\Tests\Support\JobsTestCase;

final class IndirectTranslationsTest extends JobsTestCase {

	private const NOTE = 'This French translation was made from German. Update it from its German page.';

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'fr', 'French' );

		// WordPress's default category would be work for a run over everything.
		foreach ( array( 'de', 'fr' ) as $edition ) {
			( new LeftUntranslated() )->set( Actor::system(), ObjectRef::term( (int) get_option( 'default_category' ) ), $edition, true );
		}
	}

	/**
	 * A published English post of three paragraphs.
	 *
	 * @param string $title Title.
	 * @return int
	 */
	private function original( string $title = 'Coffee grinders' ): int {
		return self::factory()->post->create(
			array(
				'post_title'   => $title,
				'post_status'  => 'publish',
				'post_name'    => sanitize_title( $title ),
				'post_excerpt' => '',
				'post_content' => "<!-- wp:paragraph -->\n<p>We tested ten grinders.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>The best one costs 90 euros.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Clean it once a week.</p>\n<!-- /wp:paragraph -->",
			)
		);
	}

	/**
	 * An English post, its German version, and a version made from the
	 * German one.
	 *
	 * @param string $title   Title.
	 * @param string $status  Status of the version made from the German one.
	 * @param string $edition Its language.
	 * @param string $role    Its role.
	 * @return array{0:int,1:int,2:int}
	 */
	private function chain( string $title = 'Coffee grinders', string $status = 'publish', string $edition = 'fr', string $role = GroupMeta::ROLE_TRANSLATION ): array {
		$english = $this->original( $title );
		$german  = $this->version( $english, 'de' );

		return array( $english, $german, $this->version( $german, $edition, $status, $role ) );
	}

	/**
	 * The same, with the version made from the German one outdated.
	 *
	 * @param string $title   Title.
	 * @param string $status  Status of the version made from the German one.
	 * @param string $edition Its language.
	 * @param string $role    Its role.
	 * @return array{0:int,1:int,2:int}
	 */
	private function outdated_chain( string $title = 'Coffee grinders', string $status = 'publish', string $edition = 'fr', string $role = GroupMeta::ROLE_TRANSLATION ): array {
		$chain = $this->chain( $title, $status, $edition, $role );
		$this->change( $chain[1], 'Clean it once a week.', 'Reinigen Sie sie zweimal pro Woche.' );
		$this->assertTrue( $this->record( $chain[2] )?->needs_update );

		return $chain;
	}

	/**
	 * A copy of a post into a language, which SiteChorus tracks.
	 *
	 * @param int    $post    Post.
	 * @param string $edition Language.
	 * @param string $status  Status.
	 * @param string $role    Role.
	 * @return int
	 */
	private function version( int $post, string $edition, string $status = 'publish', string $role = GroupMeta::ROLE_TRANSLATION ): int {
		return (int) ( new PostCopier() )->copy( Actor::system(), $post, $edition, $status, false, true, '', $role )['post_id'];
	}

	/**
	 * Change a post's text as its author would.
	 *
	 * @param int    $id   Post ID.
	 * @param string $from Text to replace.
	 * @param string $to   New text.
	 */
	private function change( int $id, string $from, string $to ): void {
		$content = (string) get_post_field( 'post_content', $id );
		$this->assertStringContainsString( $from, $content );
		wp_update_post(
			wp_slash(
				array(
					'ID'           => $id,
					'post_content' => str_replace( $from, $to, $content ),
				)
			)
		);
	}

	/**
	 * A translation's stored tracking record.
	 *
	 * @param int $id The translation.
	 * @return Record|null
	 */
	private function record( int $id ): ?Record {
		return ( new Tracking() )->record( $id );
	}

	/**
	 * The request of a run into French.
	 *
	 * @param list<int>           $ids  Posts.
	 * @param array<string,mixed> $more More fields, which win.
	 * @return array<string,mixed>
	 */
	private static function into_french( array $ids, array $more = array() ): array {
		return $more + array(
			'selection' => array( 'ids' => $ids ),
			'editions'  => array( 'fr' ),
			'source'    => 'wordpress-ai',
		);
	}

	/**
	 * A screen as it is printed.
	 *
	 * @param \Closure            $render The screen's `render()`.
	 * @param array<string,string> $query  Query arguments.
	 * @return string HTML.
	 */
	private function screen( \Closure $render, array $query ): string {
		$_GET = $query;
		ob_start();

		try {
			$render();
		} finally {
			$html = (string) ob_get_clean();
			$_GET = array();
		}

		return $html;
	}

	/**
	 * The query arguments of an address.
	 *
	 * @param string $url Address.
	 * @return array<string,string>
	 */
	private function query_of( string $url ): array {
		$query = array();
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

		return array_map( 'strval', $query );
	}

	/**
	 * A screen's text.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private static function text( string $html ): string {
		return (string) preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( str_replace( '><', '> <', $html ) ), ENT_QUOTES ) );
	}

	/**
	 * What coverage counts as outdated in French.
	 *
	 * @return int
	 */
	private function outdated_in_french(): int {
		$rows = array_filter( ( new Coverage() )->rows( Actor::system(), Coverage::BY_EDITION, true, true ), static fn ( array $row ): bool => 'fr' === $row['edition'] );

		return array_sum( array_column( $rows, 'outdated' ) );
	}

	/**
	 * The selections a run can name outdated translations with.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function selections(): array {
		return array(
			'by ID'       => array( 'ids' ),
			'by a filter' => array( 'filter' ),
			'everything'  => array( 'all' ),
		);
	}

	/**
	 * @dataProvider selections
	 * @param string $by How the run names them.
	 */
	public function test_a_run_with_nothing_else_to_do_says_why_and_what_to_do( string $by ): void {
		$chains  = array( $this->outdated_chain( 'Beans' ), $this->outdated_chain( 'Filters' ), $this->outdated_chain( 'Grinders' ) );
		$english = array_column( $chains, 0 );
		$french  = array_column( $chains, 2 );
		$before  = array_map( 'get_post', $french );
		$records = array_map( fn ( int $id ): mixed => $this->record( $id ), $french );
		$body    = self::into_french( $english );

		if ( 'filter' === $by ) {
			$body['selection'] = array( 'filter' => array( 'status' => 'outdated' ) );
		} elseif ( 'all' === $by ) {
			$body['selection'] = array( 'all' => true );
		}

		$this->assertSame( 3, $this->outdated_in_french() );

		$sentence = '3 French translations were made from German. Update them from their German pages.';
		$expected = array(
			'count'    => 3,
			'selected' => 3,
			'groups'   => array(
				array(
					'edition'        => 'fr',
					'source_edition' => 'de',
					'count'          => 3,
				),
			),
			'items'    => array_map(
				static fn ( array $chain, string $title ): array => array(
					'object'         => array(
						'kind' => 'post',
						'id'   => $chain[0],
					),
					'title'          => $title,
					'edition'        => 'fr',
					'translation'    => $chain[2],
					'source'         => $chain[1],
					'source_edition' => 'de',
				),
				$chains,
				array( 'Beans', 'Filters', 'Grinders' )
			),
			'more'     => 0,
			'sentence' => $sentence,
			'link'     => array(
				'label' => 'Review these translations',
				'url'   => admin_url( 'admin.php?page=sitechorus-translations&edition=fr&include=' . implode( '%2C', $english ) ),
			),
		);

		$dry = $this->estimate( $body );
		$this->assertFalse( $dry['changed'] );
		$this->assertSame( $expected, $dry['estimate']['indirect_left_out'] );
		$this->assertSame( 0, $dry['estimate']['adapted_left_out'] );
		$this->assertSame( 3, $dry['estimate']['items']['skipped'], 'They stay skipped items.' );
		$this->assertSame( array_fill( 0, 3, 'sitechorus_tracks_other_source' ), array_column( array_column( $dry['estimate']['left_out'], 'error' ), 'code' ) );
		$this->assertSame( array_fill( 0, 3, self::NOTE ), array_column( $dry['estimate']['left_out'], 'note' ) );
		$this->assertSame( $sentence, $dry['estimate']['note'], 'The only reason is the note.' );
		$this->assertContains( 'Leave out "Beans" in French: ' . self::NOTE, $dry['summary'] );

		// The run says it too, and writes and spends nothing.
		$run = $this->work( (string) $this->start_confirmed( $body )['job']['id'] );
		$this->assertSame( $expected, $run['estimate']['indirect_left_out'] );
		$this->assertSame( array( 'skipped', 'skipped', 'skipped' ), array_column( $run['items'], 'status' ) );
		$this->assertSame( self::NOTE, $run['items'][0]['note'] );
		$this->assertSame( "Address the translation through post {$chains[0][1]}, the post it was made from.", $run['items'][0]['error']['next_step']['text'] );
		$this->assertSame(
			array(
				'label' => 'Review this translation',
				'url'   => admin_url( 'admin.php?page=sitechorus-changes&kind=post&id=' . $english[0] . '&edition=fr' ),
			),
			$run['items'][0]['error']['next_step']['link']
		);
		$this->assertSame( array( 0, 0 ), array( $run['spent'], $run['reserved'] ) );
		$this->assertSame( array(), $this->ai->calls );
		$this->assertEquals( $before, array_map( 'get_post', $french ) );
		$this->assertEquals( $records, array_map( fn ( int $id ): mixed => $this->record( $id ), $french ) );
		$this->assertSame( 3, $this->outdated_in_french(), 'They stay outdated.' );
	}

	public function test_the_named_source_updates_it(): void {
		[ $english, $german, $french ] = $this->outdated_chain();

		$indirect = $this->estimate( self::into_french( array( $english ) ) )['estimate']['indirect_left_out'];
		$this->assertSame( '1 French translation was made from German. Update it from its German page.', $indirect['sentence'] );
		$this->assertSame(
			array(
				'label' => 'Review this translation',
				'url'   => admin_url( 'admin.php?page=sitechorus-changes&kind=post&id=' . $german . '&edition=fr' ),
			),
			$indirect['link']
		);

		$run = $this->work( $this->start_ai( array( $indirect['items'][0]['source'] ), array( 'fr' ) ) );
		$this->assertSame( array( $french ), array_column( $run['items'], 'translation' ) );
		$this->assertNull( $run['estimate']['indirect_left_out'] );
		$this->assertFalse( $this->record( $french )?->needs_update );

		$dry = $this->estimate( self::into_french( array( $english ) ) );
		$this->assertNull( $dry['estimate']['indirect_left_out'], 'Nothing is left to do with it.' );
		$this->assertSame( 'Already up to date.', $dry['estimate']['note'] );
	}

	public function test_a_mixed_selection_counts_them_beside_its_work(): void {
		[ $indirect ]   = $this->outdated_chain( 'Beans' );
		[ $up_to_date ] = $this->chain( 'Filters' );
		$changed        = $this->original( 'Grinders' );
		$direct         = $this->version( $changed, 'fr' );
		$missing        = $this->original( 'Kettles' );
		$this->change( $changed, 'Clean it once a week.', 'Clean it twice a week.' );

		$body = self::into_french( array( $indirect, $up_to_date, $changed, $missing ) );
		$dry  = $this->estimate( $body );
		$this->assertTrue( $dry['changed'] );
		$this->assertNull( $dry['estimate']['note'] );
		$this->assertSame( 1, $dry['estimate']['indirect_left_out']['count'] );
		$this->assertSame( array( $indirect ), array_column( array_column( $dry['estimate']['indirect_left_out']['items'], 'object' ), 'id' ) );
		$this->assertSame( array( 1, 1, 2 ), array( $dry['estimate']['items']['create'], $dry['estimate']['items']['update'], $dry['estimate']['items']['skipped'] ) );
		$this->assertSame( array( self::NOTE, 'Already up to date.' ), array_column( $dry['estimate']['left_out'], 'note' ) );

		$run = $this->work( (string) $this->start_confirmed( $body )['job']['id'] );
		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );
		$this->assertSame( 1, $run['estimate']['indirect_left_out']['count'] );
		$this->assertFalse( $this->record( $direct )?->needs_update, 'The one made from English was updated.' );
		$this->assertSame( 1, $this->outdated_in_french() );
	}

	public function test_several_left_out_for_different_reasons_have_no_note(): void {
		[ $indirect ]   = $this->outdated_chain( 'Beans' );
		[ $up_to_date ] = $this->chain( 'Filters' );

		$estimate = $this->estimate( self::into_french( array( $indirect, $up_to_date ) ) )['estimate'];
		$this->assertNull( $estimate['note'] );
		$this->assertSame( 1, $estimate['indirect_left_out']['count'] );
	}

	public function test_parts_edited_by_hand_drafts_and_waiting_updates_count_too(): void {
		$edited = $this->chain( 'Beans' );
		$this->change( $edited[2], 'Clean it once a week.', 'Nettoyez-le une fois par semaine.' );
		$this->change( $edited[1], 'Clean it once a week.', 'Reinigen Sie sie zweimal pro Woche.' );
		$draft = $this->outdated_chain( 'Filters', 'draft' );

		// "Save updates as drafts": the update from the German page waits for a person.
		$waiting = $this->outdated_chain( 'Grinders' );
		( new EditionService() )->update( Actor::system(), 'fr', array( 'update_rule' => 'draft' ) );
		$run = $this->work( $this->start_ai( array( $waiting[1] ), array( 'fr' ) ) );
		$this->assertSame( 'pending_update', $run['items'][0]['status'], (string) wp_json_encode( $run['items'] ) );
		$this->assertTrue( $this->record( $waiting[2] )?->needs_update );

		$locks  = $this->record( $edited[2] )->locks;
		$ids    = array( $edited[0], $draft[0], $waiting[0] );
		$french = array( $edited[2], $draft[2], $waiting[2] );
		$texts  = array_map( static fn ( int $id ): string => (string) get_post_field( 'post_content', $id ), $french );
		$this->assertNotSame( array(), $locks );

		$this->ai->calls = array();
		$run             = $this->work( (string) $this->start_confirmed( self::into_french( $ids ) )['job']['id'] );
		$this->assertSame( 3, $run['estimate']['indirect_left_out']['count'] );
		$this->assertSame( $french, array_column( $run['estimate']['indirect_left_out']['items'], 'translation' ) );
		$this->assertSame( array(), $this->ai->calls );
		$this->assertSame( $texts, array_map( static fn ( int $id ): string => (string) get_post_field( 'post_content', $id ), $french ) );
		$this->assertEquals( $locks, $this->record( $edited[2] )->locks, 'What a person edited stays theirs.' );
	}

	public function test_an_adapted_version_keeps_its_own_count(): void {
		[ $adapted ]  = $this->outdated_chain( 'Beans', 'publish', 'fr', GroupMeta::ROLE_ADAPTATION );
		[ $indirect ] = $this->outdated_chain( 'Filters' );

		$estimate = $this->estimate( self::into_french( array( $adapted, $indirect ) ) )['estimate'];
		$this->assertSame( 1, $estimate['adapted_left_out'] );
		$this->assertSame( 1, $estimate['indirect_left_out']['count'] );
		$this->assertSame( $indirect, $estimate['indirect_left_out']['items'][0]['object']['id'] );
	}

	public function test_one_that_is_not_checked_yet_is_to_be_checked_first(): void {
		[ $english, $german, $french ] = $this->chain();
		( new Tracking() )->retarget( $this->record( $french ), $german );
		$this->assertFalse( $this->record( $french )?->has_baseline() );

		$estimate = $this->estimate( self::into_french( array( $english ) ) )['estimate'];
		$this->assertSame( '1 French translation was made from German. Check it side by side with its German page.', $estimate['indirect_left_out']['sentence'] );
		$this->assertSame( 'This French translation was made from German. Check it side by side with its German page.', $estimate['note'] );

		// Beside an outdated one, the sentence says what that one needs.
		[ $outdated ] = $this->outdated_chain( 'Beans' );
		$estimate     = $this->estimate( self::into_french( array( $english, $outdated ) ) )['estimate'];
		$this->assertSame( '2 French translations were made from German. Update them from their German pages.', $estimate['indirect_left_out']['sentence'] );
	}

	public function test_translating_again_leaves_every_one_out(): void {
		[ $up_to_date ] = $this->chain( 'Beans' );
		[ $outdated ]   = $this->outdated_chain( 'Filters' );

		$estimate = $this->estimate( self::into_french( array( $up_to_date, $outdated ), array( 'again' => true ) ) )['estimate'];
		$this->assertSame( 2, $estimate['indirect_left_out']['count'] );
		$this->assertSame( '2 French translations were made from German. Translate them again from their German pages.', $estimate['indirect_left_out']['sentence'] );
	}

	public function test_two_versions_of_one_page_count_its_translation_once(): void {
		$this->add_edition( 'es', 'Spanish' );

		[ $english, $german, $french ] = $this->outdated_chain( 'Beans' );

		$spanish  = $this->version( $english, 'es' );
		$estimate = $this->estimate( self::into_french( array( $english, $spanish ) ) )['estimate'];
		$indirect = $estimate['indirect_left_out'];

		$this->assertSame( array( 1, 2, 0 ), array( $indirect['count'], $indirect['selected'], $indirect['more'] ) );
		$this->assertSame( array( 1 ), array_column( $indirect['groups'], 'count' ) );
		$this->assertSame( array( array( $french, $german ) ), array_map( static fn ( array $item ): array => array( $item['translation'], $item['source'] ), $indirect['items'] ) );
		$this->assertSame( '1 French translation was made from German. Update it from its German page.', $indirect['sentence'] );
		$this->assertSame( 'Review this translation', $indirect['link']['label'] );
		$this->assertSame( 2, $estimate['items']['skipped'], 'Both selected posts are skipped.' );
		$this->assertSame( $indirect['sentence'], $estimate['note'], 'It is still the only reason.' );
	}

	public function test_several_languages_share_one_sentence(): void {
		foreach ( array(
			'es' => 'Spanish',
			'it' => 'Italian',
		) as $id => $name ) {
			$this->add_edition( $id, $name );
		}

		[ $first ]  = $this->outdated_chain( 'Beans' );
		[ $second ] = $this->outdated_chain( 'Filters', 'publish', 'it' );
		$editions   = array( 'editions' => array( 'fr', 'es', 'it' ) );

		$indirect = $this->estimate( self::into_french( array( $first, $second ), $editions ) )['estimate']['indirect_left_out'];
		$this->assertSame( '2 translations were made from German. Update them from their German pages.', $indirect['sentence'] );
		$this->assertSame( array( 'fr', 'it' ), array_column( $indirect['groups'], 'edition' ) );
		$this->assertSame( array( 1, 1 ), array_column( $indirect['groups'], 'count' ) );

		$third   = $this->original( 'Grinders' );
		$spanish = $this->version( $third, 'es' );
		$this->version( $spanish, 'it' );
		$this->change( $spanish, 'Clean it once a week.', 'Limpielo dos veces por semana.' );

		$indirect = $this->estimate( self::into_french( array( $first, $second, $third ), $editions ) )['estimate']['indirect_left_out'];
		$this->assertSame( '3 translations were made from other translations. Review each one against the page it was made from.', $indirect['sentence'] );
		$this->assertCount( 3, $indirect['groups'] );
	}

	public function test_the_count_is_right_beyond_the_listed_ones(): void {
		$ids = array();

		for ( $number = 1; $number <= 52; $number++ ) {
			$ids[] = $this->outdated_chain( 'Page ' . $number )[0];
		}

		$dry = $this->estimate( self::into_french( $ids ) );
		$this->assertSame( array( 50, 2 ), array( count( $dry['estimate']['left_out'] ), $dry['estimate']['left_out_more'] ) );

		$indirect = $dry['estimate']['indirect_left_out'];
		$this->assertSame( array( 52, 50, 2, 52 ), array( $indirect['count'], count( $indirect['items'] ), $indirect['more'], $indirect['groups'][0]['count'] ) );
		$this->assertSame( '52 French translations were made from German. Update them from their German pages.', $indirect['sentence'] );
		$this->assertSame( 'Review 50 of these translations', $indirect['link']['label'] );
		$this->assertSame( $indirect['sentence'], $dry['estimate']['note'] );
		$this->assertContains( $indirect['sentence'], $dry['summary'] );
	}

	public function test_a_reader_sees_the_ids_of_what_they_may_read(): void {
		$public  = $this->outdated_chain( 'Beans' );
		$private = $this->outdated_chain( 'Filters', 'draft' );
		$run     = $this->work( (string) $this->start_confirmed( self::into_french( array( $public[0], $private[0] ) ) )['job']['id'] );
		$this->assertSame( array( $public[2], $private[2] ), array_column( $run['estimate']['indirect_left_out']['items'], 'translation' ) );

		$reader = self::factory()->user->create_and_get( array( 'role' => 'author' ) );
		$reader->add_cap( Capabilities::TRANSLATE );
		wp_set_current_user( $reader->ID );
		$this->assertFalse( current_user_can( 'edit_post', $private[2] ) );

		$indirect = $this->job( (string) $run['id'] )['estimate']['indirect_left_out'];
		$this->assertSame( 2, $indirect['count'], 'The count does not depend on who reads.' );
		$this->assertSame( array( $public[2], null ), array_column( $indirect['items'], 'translation' ) );
		$this->assertSame( array( $public[1], $private[1] ), array_column( $indirect['items'], 'source' ) );
		$this->assertSame( 'Review 1 of these translations', $indirect['link']['label'] );
		$this->assertStringContainsString( 'page=sitechorus-changes&kind=post&id=' . $public[1] . '&edition=fr', $indirect['link']['url'] );

		// Nothing to open, so no link.
		foreach ( array( $public[1], $public[2] ) as $post ) {
			wp_update_post(
				array(
					'ID'          => $post,
					'post_status' => 'private',
				)
			);
		}

		$indirect = $this->job( (string) $run['id'] )['estimate']['indirect_left_out'];
		$this->assertSame( array( null, $private[1] ), array_column( $indirect['items'], 'source' ) );
		$this->assertSame( array( null, null ), array_column( $indirect['items'], 'translation' ) );
		$this->assertNull( $indirect['link'] );
	}

	public function test_a_run_names_nothing_of_a_post_the_reader_may_not_read_in_any_field(): void {
		// IDs that no count, date or number of words can be.
		self::factory()->post->create( array( 'import_id' => 900000 ) );

		[ $english, $german, $french ] = $this->outdated_chain( 'Beans' );

		$secret = $this->original( 'Secret plans' );
		$hidden = array(
			$german => array(
				'post_title'  => 'Geheime Bohnen',
				'post_status' => 'private',
			),
			$french => array(
				'post_title'  => 'Haricots secrets',
				'post_status' => 'draft',
			),
			$secret => array( 'post_status' => 'private' ),
		);

		foreach ( $hidden as $id => $fields ) {
			wp_update_post( array( 'ID' => $id ) + $fields );
		}

		$run  = $this->work( (string) $this->start_confirmed( self::into_french( array( $english, $secret ) ) )['job']['id'] );
		$id   = (string) $run['id'];
		$made = (int) $run['items'][1]['translation'];
		$this->assertSame( array( $english, $secret ), $run['selection']['ids'] );
		$this->assertSame( array( $french, $german ), array( $run['items'][0]['error']['details']['post'], $run['items'][0]['error']['details']['source'] ) );
		$this->assertStringContainsString( "from post {$german}", $run['items'][0]['error']['message'], 'Whoever may read them sees everything as before.' );
		$this->assertGreaterThan( 0, $made );
		wp_update_post(
			array(
				'ID'          => $made,
				'post_status' => 'draft',
			)
		);

		$reader = self::factory()->user->create_and_get( array( 'role' => 'author' ) );
		$reader->add_cap( Capabilities::TRANSLATE );
		wp_set_current_user( $reader->ID );

		$closed = array( $german, $french, $secret, $made );
		$job    = $this->job( $id );
		$list   = $this->data( $this->api( 'GET', '/jobs' ) );
		$this->assertSame( array( $id ), array_column( $list['items'], 'id' ) );

		$this->assert_names_none( $closed, (string) wp_json_encode( $job ), 'GET /jobs/{id}' );
		$this->assert_names_none( $closed, (string) wp_json_encode( $list ), 'GET /jobs' );
		$this->assert_names_none( $closed, (string) wp_json_encode( ( new JobService() )->get( Actor::command_line(), $id ) ), 'wp sitechorus jobs show --user' );

		$query = array(
			'page' => Screens::JOBS,
			'job'  => $id,
		);
		$page  = $this->screen( JobsScreen::render( ... ), $query );
		$this->assert_names_none( $closed, $page, 'The run under Jobs' );
		$this->assert_names_none( $closed, $this->screen( JobsScreen::render( ... ), array( 'page' => Screens::JOBS ) ), 'The list under Jobs' );
		$this->assertStringContainsString( 'An item you may not see', self::text( $page ) );

		// What is left: the page they may read, and that something about it is closed to them.
		$this->assertSame( array( $english ), $job['selection']['ids'] );
		$this->assertSame( array( 2, 1 ), array( $job['progress']['total'], $job['estimate']['indirect_left_out']['count'] ), 'The counts do not depend on who reads.' );
		$this->assertSame( array( $english, 'Beans', null, self::NOTE ), array( $job['items'][0]['object']['id'], $job['items'][0]['title'], $job['items'][0]['translation'], $job['items'][0]['note'] ) );
		$this->assertSame(
			array(
				'details'   => array( 'hidden' => true ),
				'code'      => 'sitechorus_tracks_other_source',
				'message'   => 'This is about a page you may not see.',
				'next_step' => array(
					'text' => 'Ask someone who may edit that page.',
					'docs' => NextStep::DOCS . 'sitechorus_tracks_other_source',
				),
			),
			$job['items'][0]['error']
		);
		$this->assertSame( array( null, null, null, null, 'done' ), array( $job['items'][1]['object']['id'], $job['items'][1]['post'], $job['items'][1]['title'], $job['items'][1]['translation'], $job['items'][1]['status'] ) );

		// The French version is public again, the German one it was made from is not: nothing leads there.
		wp_publish_post( $french );
		$job = $this->job( $id );
		$this->assertSame( $french, $job['items'][0]['translation'] );
		$this->assertArrayNotHasKey( 'link', $job['items'][0]['error']['next_step'] );
		$this->assert_names_none( array( $german, $secret, $made ), (string) wp_json_encode( $job ), 'GET /jobs/{id}' );
	}

	public function test_a_missing_right_to_a_draft_does_not_name_the_draft_in_the_run(): void {
		self::factory()->post->create( array( 'import_id' => 900000 ) );

		$english = $this->original( 'Beans' );
		$draft   = $this->version( $english, 'fr', 'draft' );
		$admin   = get_current_user_id();
		wp_update_post(
			array(
				'ID'         => $draft,
				'post_title' => 'Haricots secrets',
			)
		);
		$this->change( $english, 'Clean it once a week.', 'Clean it twice a week.' );
		$this->as_a_translator();

		$dry = $this->estimate( self::into_french( array( $english ) ) );
		$run = $this->start_confirmed( self::into_french( array( $english, $this->original( 'Filters' ) ) ) );
		$id  = (string) $run['job']['id'];
		$job = $this->work( $id );

		$this->assertSame(
			array(
				'details'   => array(
					'hidden'  => true,
					'objects' => array( array( 'hidden' => true ) ),
				),
				'code'      => 'sitechorus_forbidden',
				'message'   => 'You do not have permission to edit this translation.',
				'next_step' => array(
					'text' => 'Ask someone who may edit that page.',
					'docs' => NextStep::DOCS . 'sitechorus_forbidden',
				),
			),
			$job['items'][0]['error']
		);

		foreach ( array(
			'The estimate'       => $dry,
			'The start'          => $run,
			'GET /jobs/{id}'     => $job,
			'GET /jobs'          => $this->data( $this->api( 'GET', '/jobs' ) ),
			'jobs show --user'   => ( new JobService() )->get( Actor::command_line(), $id ),
			'The run under Jobs' => $this->screen(
				JobsScreen::render( ... ),
				array(
					'page' => Screens::JOBS,
					'job'  => $id,
				)
			),
		) as $where => $answer ) {
			$this->assert_names_none( array( $draft ), is_string( $answer ) ? $answer : (string) wp_json_encode( $answer ), $where );
		}

		wp_set_current_user( $admin );
		$this->assertSame( ObjectRef::post( $draft )->to_array(), $this->job( $id )['items'][0]['error']['details']['objects'][0], 'Whoever may edit it sees which one it is.' );
	}

	public function test_no_request_for_one_page_names_a_post_the_caller_may_not_see(): void {
		self::factory()->post->create( array( 'import_id' => 900000 ) );

		[ $english, $german, $french ] = $this->outdated_chain( 'Beans' );

		foreach ( array(
			$german => 'Geheime Bohnen',
			$french => 'Haricots secrets',
		) as $id => $title ) {
			wp_update_post(
				array(
					'ID'          => $id,
					'post_title'  => $title,
					'post_status' => 'private',
				)
			);
		}

		$path     = "/content/post/{$english}";
		$requests = array(
			array( 'GET', "{$path}/segments", array( 'edition' => 'fr' ), null ),
			array(
				'PUT',
				"{$path}/translations/fr/segments",
				array(),
				array(
					'batch_id' => Ulid::generate()->to_string(),
					'segments' => array(
						array(
							'key'  => 'title',
							'hash' => 'abc',
							'text' => 'Haricots',
						),
					),
				),
			),
			array( 'GET', "{$path}/sync", array( 'edition' => 'fr' ), null ),
			array(
				'POST',
				"{$path}/sync",
				array(),
				array(
					'edition' => 'fr',
					'source'  => 'wordpress-ai',
				),
			),
			array( 'POST', "{$path}/mark-up-to-date", array(), array( 'edition' => 'fr' ) ),
			array(
				'POST',
				"{$path}/conflicts",
				array(),
				array(
					'edition'    => 'fr',
					'key'        => 'title',
					'resolution' => 'take',
					'source'     => 'wordpress-ai',
				),
			),
			array(
				'POST',
				"{$path}/translations",
				array(),
				array(
					'edition' => 'fr',
					'method'  => 'translate',
					'source'  => 'wordpress-ai',
				),
			),
		);

		$error = $this->assert_error( $this->api( ...$requests[0] ), 409, 'sitechorus_tracks_other_source' );
		$this->assertSame( array( $french, $german ), array( $error['data']['details']['post'], $error['data']['details']['source'] ), 'Whoever may read them learns where to go.' );
		$this->assertStringContainsString( (string) $german, $error['data']['next_step']['cli'] );

		$this->as_a_translator();

		foreach ( $requests as $request ) {
			$where = $request[0] . ' ' . $request[1];
			$error = $this->assert_error( $this->api( ...$request ), 409, 'sitechorus_tracks_other_source' );
			$this->assert_names_none( array( $german, $french ), (string) wp_json_encode( $error ), $where );
			$this->assertSame( 'This is about a page you may not see.', $error['message'], $where );
			$this->assertSame( array( 'hidden' => true ), $error['data']['details'], $where );
			$this->assertSame(
				array(
					'text' => 'Ask someone who may edit that page.',
					'docs' => NextStep::DOCS . 'sitechorus_tracks_other_source',
				),
				$error['data']['next_step'],
				$where
			);
		}

		// Side by side says no more: the page's original is somebody else's private page.
		wp_publish_post( $german );
		wp_update_post(
			array(
				'ID'          => $english,
				'post_title'  => 'Secret beans',
				'post_status' => 'private',
			)
		);
		$html = $this->screen(
			CompareScreen::render( ... ),
			array(
				'page'    => Screens::COMPARE,
				'kind'    => 'post',
				'id'      => (string) $german,
				'edition' => 'en',
			)
		);
		$this->assertStringContainsString( 'This is about a page you may not see.', self::text( $html ) );
		$this->assert_names_none( array( $english ), $html, 'Side by side' );
	}

	/**
	 * Go on as an author who may translate: they may edit their own posts only.
	 */
	private function as_a_translator(): void {
		$person = self::factory()->user->create_and_get( array( 'role' => 'author' ) );
		$person->add_cap( Capabilities::TRANSLATE );
		wp_set_current_user( $person->ID );
	}

	/**
	 * Assert that an answer or a screen names none of some posts, by ID or
	 * by title.
	 *
	 * @param list<int> $ids    Posts.
	 * @param string    $answer What is shown.
	 * @param string    $where  Where.
	 */
	private function assert_names_none( array $ids, string $answer, string $where ): void {
		foreach ( $ids as $id ) {
			$this->assertDoesNotMatchRegularExpression( '/(?<!\d)' . $id . '(?!\d)/', $answer, $where );
			$this->assertStringNotContainsString( get_the_title( $id ), $answer, $where );
		}
	}

	public function test_the_link_lists_the_originals_whichever_versions_the_run_named(): void {
		$this->add_edition( 'es', 'Spanish' );

		$first   = $this->outdated_chain( 'Beans' );
		$second  = $this->outdated_chain( 'Filters' );
		$spanish = array( $this->version( $first[0], 'es' ), $this->version( $second[0], 'es' ) );
		$this->original( 'Kettles' );

		$indirect = $this->estimate( self::into_french( $spanish ) )['estimate']['indirect_left_out'];
		$this->assertSame( $spanish, array_column( array_column( $indirect['items'], 'object' ), 'id' ) );
		$this->assertSame( '2 French translations were made from German. Update them from their German pages.', $indirect['sentence'] );
		$this->assertSame( 'Review these translations', $indirect['link']['label'] );
		$this->assertSame( array( $first[0], $second[0] ), $this->listed( $indirect['link']['url'] ) );

		// An original written in the language another one was skipped in.
		$french = $this->original( 'Moulins' );
		( new EditionAssignments() )->assign( Actor::system(), ObjectRef::post( $french ), 'fr' );
		$german = $this->version( $french, 'de' );
		$this->version( $german, 'en' );
		$this->change( $german, 'Clean it once a week.', 'Reinigen Sie sie zweimal pro Woche.' );

		$indirect = $this->estimate( self::into_french( array( $spanish[0], $french ), array( 'editions' => array( 'fr', 'en' ) ) ) )['estimate']['indirect_left_out'];
		$this->assertSame( array( 'fr', 'en' ), array_column( $indirect['items'], 'edition' ) );
		$this->assertSame( array( $first[0], $french ), $this->listed( $indirect['link']['url'] ) );

		// One whose original is in the trash is not in the list, so the other one opens by itself.
		wp_trash_post( $first[0] );
		$indirect = $this->estimate( self::into_french( $spanish ) )['estimate']['indirect_left_out'];
		$this->assertSame( 'Review 1 of these translations', $indirect['link']['label'] );
		$this->assertStringContainsString( 'page=sitechorus-changes&kind=post&id=' . $second[1] . '&edition=fr', $indirect['link']['url'] );
	}

	/**
	 * The posts a link into the Translations list shows, in order of ID.
	 *
	 * @param string $url Address.
	 * @return list<int>
	 */
	private function listed( string $url ): array {
		$list = $this->screen( TranslationsScreen::render( ... ), $this->query_of( $url ) );
		preg_match_all( '/data-sitechorus-row="post:(\d+)"/', $list, $rows );
		$ids = array_map( 'intval', $rows[1] );
		sort( $ids );

		return $ids;
	}

	public function test_a_run_that_only_fills_an_images_texts_says_it_too(): void {
		$image = self::factory()->attachment->create_object(
			'grinder.jpg',
			0,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_type'      => 'attachment',
				'post_title'     => 'Grinder',
			)
		);
		update_post_meta( $image, '_wp_attachment_image_alt', 'A coffee grinder on a table' );

		$english = $this->original();
		set_post_thumbnail( $english, $image );
		$german = $this->version( $english, 'de' );
		$french = $this->version( $german, 'fr' );
		$this->change( $german, 'Clean it once a week.', 'Reinigen Sie sie zweimal pro Woche.' );
		$before = (string) get_post_field( 'post_content', $french );

		$body = self::into_french( array( $english ) );
		$dry  = $this->estimate( $body );
		$this->assertTrue( $dry['changed'] );
		$this->assertSame( array( 1, 1 ), array( $dry['estimate']['media_items'], $dry['estimate']['items']['skipped'] ) );
		$this->assertSame( 1, $dry['estimate']['indirect_left_out']['count'] );
		$this->assertNull( $dry['estimate']['note'] );

		$run = $this->work( (string) $this->start_confirmed( $body )['job']['id'] );
		$this->assertSame( array( 'post', 'media' ), array_column( array_column( $run['items'], 'object' ), 'kind' ), (string) wp_json_encode( $run['items'] ) );
		$this->assertSame( array( 'skipped', 'done' ), array_column( $run['items'], 'status' ) );
		$this->assertSame( 1, $run['estimate']['indirect_left_out']['count'] );
		$this->assertSame( $before, (string) get_post_field( 'post_content', $french ), 'The page itself was not touched.' );
	}

	public function test_an_automatic_translation_of_new_pages_says_nothing_about_it(): void {
		[ $english ] = $this->outdated_chain();
		$source      = ( new Registry() )->get( 'wordpress-ai' );
		$item        = ( new ItemPlanner() )->plan( Actor::current(), $source, $english, 'fr', 'draft', automatic: RunRequest::AUTOMATIC_NEW );

		$this->assertSame( 'skipped', $item->status );
		$this->assertNull( $item->indirect );
	}

	public function test_an_estimate_from_before_the_count_has_none(): void {
		[ $english ] = $this->outdated_chain();
		$id          = (string) $this->start_confirmed( self::into_french( array( $english ) ) )['job']['id'];
		$estimate    = ( new JobsTable() )->find( $id )->estimate;
		unset( $estimate['indirect_left_out'] );

		global $wpdb;
		$wpdb->update( ( new JobsTable() )->name(), array( 'estimate' => wp_json_encode( $estimate ) ), array( 'id' => $id ) );

		$shown = $this->job( $id )['estimate'];
		$this->assertNull( $shown['indirect_left_out'] );
		$this->assertSame( array( 'adapted_left_out', 'indirect_left_out', 'left_out' ), array_slice( array_keys( $shown ), (int) array_search( 'adapted_left_out', array_keys( $shown ), true ), 3 ) );
	}

	public function test_the_screens_say_it_and_lead_to_the_page_each_one_was_made_from(): void {
		$first  = $this->outdated_chain( 'Beans' );
		$second = $this->outdated_chain( 'Filters' );
		$other  = $this->original( 'Kettles' );
		$text   = '2 French translations were made from German. Update them from their German pages. Review these translations';
		$both   = 'post:' . $first[0] . ',post:' . $second[0];

		// The Translate page without JavaScript: no button to start, the sentence and the link.
		$page = $this->screen(
			TranslationsScreen::render( ... ),
			array(
				'page'     => Screens::TRANSLATIONS,
				'view'     => 'translate',
				'objects'  => $both,
				'editions' => 'fr',
			)
		);
		$this->assertStringContainsString( $text, self::text( $page ) );
		$this->assertStringNotContainsString( '0 words', $page );
		$this->assertMatchesRegularExpression( '/<button type="submit" name="start"[^>]* disabled/', $page );

		// The run's page under Jobs, with a link for each item.
		$run  = $this->work( (string) $this->start_confirmed( self::into_french( array( $first[0], $second[0] ) ) )['job']['id'] );
		$page = $this->screen(
			JobsScreen::render( ... ),
			array(
				'page' => Screens::JOBS,
				'job'  => (string) $run['id'],
			)
		);
		$this->assertStringContainsString( $text, self::text( $page ) );
		$this->assertSame( 2, substr_count( self::text( $page ), self::NOTE . ' Review this translation' ) );
		$this->assertStringNotContainsString( 'Address it through', self::text( $page ) );

		// The link lists only these two, and its "Translate…" takes only these.
		$link = $run['estimate']['indirect_left_out']['link']['url'];
		$list = $this->screen( TranslationsScreen::render( ... ), $this->query_of( $link ) );
		$this->assertStringContainsString( 'This list shows only the pages you came to review. Show all', self::text( $list ) );
		$this->assertStringContainsString( 'Beans', $list );
		$this->assertStringContainsString( 'Filters', $list );
		$this->assertStringNotContainsString( 'Kettles', $list );
		$this->assertStringContainsString( esc_attr( (string) wp_json_encode( array( 'objects' => array( ObjectRef::post( $first[0] )->to_array(), ObjectRef::post( $second[0] )->to_array() ) ) ) ), $list );
		$this->assertStringContainsString( 'Kettles', $this->screen( TranslationsScreen::render( ... ), array( 'edition' => 'fr' ) ) );
		$this->assertGreaterThan( 0, $other );

		// Its French chip opens What changed, which compares and updates from the German page.
		$this->assertSame( 1, preg_match( '/href="([^"]*page=sitechorus-changes[^"]*id=' . $first[0] . '[^"]*edition=fr[^"]*)"/', $list, $match ), $list );
		$changes = $this->screen( ChangesScreen::render( ... ), $this->query_of( html_entity_decode( $match[1], ENT_QUOTES ) ) );
		$this->assertStringContainsString( 'Reinigen Sie sie zweimal pro Woche.', self::text( $changes ) );
		$this->assertStringContainsString( 'Update 1 part', self::text( $changes ) );
		$this->assertStringContainsString( esc_attr( '"id":' . $first[1] . '}' ), $changes, 'The update starts from the German page.' );
	}

	public function test_a_list_of_named_pages_ends_with_any_other_filter(): void {
		$registry = new EditionRegistry();
		$filter   = TranslationsFilter::from_args(
			array(
				'edition' => 'fr',
				'include' => '7,x,7,0,9',
			),
			$registry
		);

		$this->assertSame( array( 7, 9 ), $filter->included );
		$this->assertSame(
			array(
				'kind'    => 'post',
				'include' => '7,9',
			),
			$filter->api_filter(),
			'Whatever language they are written in.'
		);
		$this->assertSame( array( 7, 9 ), TranslationsFilter::from_back( $filter->back(), $registry )->included );
		$this->assertSame( array(), $filter->with_chip( 'outdated' )->included );
		$this->assertSame( 'en', TranslationsFilter::from_args( array( 'edition' => 'en' ) + $filter->args(), $registry )->edition?->id, 'Also for versions in the main language.' );

		// Several languages at once still take the named pages only.
		$request = TranslateRequest::from_args(
			array(
				'include'  => '7,9',
				'editions' => 'de,fr',
			),
			$registry
		);
		$this->assertSame( array( 'objects' => array( ObjectRef::post( 7 )->to_array(), ObjectRef::post( 9 )->to_array() ) ), $request->selection );
		$this->assertSame( array( 'de', 'fr' ), $request->editions );
	}

	public function test_making_it_a_translation_again_names_the_page_it_follows(): void {
		[ , , $french ] = $this->chain( 'Beans', 'publish', 'fr', GroupMeta::ROLE_ADAPTATION );
		$roles          = new PostRoles();

		$this->assertSame(
			array(
				'Make it a translation again.',
				'It was made from the German page. Runs of that page would update it from then on, and automatic updates would when someone edits that page. Runs of the original would leave it out. Parts edited by hand stay as they are.',
			),
			$roles->set( Actor::system(), ObjectRef::post( $french ), GroupMeta::ROLE_TRANSLATION, true )['summary']
		);
		$this->assertSame(
			array(
				'Made it a translation again.',
				'It was made from the German page. Runs of that page update it from now on, and automatic updates do when someone edits that page. Runs of the original leave it out. Parts edited by hand stay as they are.',
			),
			$roles->set( Actor::system(), ObjectRef::post( $french ), GroupMeta::ROLE_TRANSLATION )['summary']
		);
	}
}
