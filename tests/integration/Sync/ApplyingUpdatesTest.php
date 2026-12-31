<?php
/**
 * Applying plans safely: rechecks under a lock, and the update rules.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Sync;

use SiteChorus\Editions\EditionService;
use SiteChorus\Security\Actor;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\Applier;
use SiteChorus\Sync\Plan;
use SiteChorus\Sync\Sync;
use SiteChorus\Sync\SyncState;
use SiteChorus\Sync\TranslationLock;
use SiteChorus\Tests\Support\SyncTestCase;
use wpdb;

final class ApplyingUpdatesTest extends SyncTestCase {

	/**
	 * A published classic page with a published, translated German copy whose
	 * original then changed in two parts, one of which the translation
	 * locked by hand.
	 *
	 * @param string $status Status of the copy.
	 * @return array{source:int,target:int}
	 */
	private function outdated( string $status = 'publish' ): array {
		$source = $this->format_post( 'classic-page.html', 'Our allotment', 'page' );
		$target = $this->copy( $source, 'de', $status );
		$this->translate_all( $source );
		$this->edit_parts( $target, array( 'html/h3' => 'Was wir anbauen' ) );
		$this->edit(
			$source,
			array(
				'What we grow'                      => 'What we grow each year',
				'Everyone is welcome on Saturdays.' => 'Everyone is welcome on Sundays.',
			)
		);

		return array(
			'source' => $source,
			'target' => $target,
		);
	}

	/**
	 * Texts for a plan.
	 *
	 * @param Plan $plan   Plan.
	 * @param int  $source Source.
	 * @return array<string,string>
	 */
	private function texts( Plan $plan, int $source ): array {
		$texts = array();

		foreach ( $plan->translate as $key ) {
			$texts[ $key ] = 'NEW ' . (string) $this->segmented( $source )->segment( $key )?->text;
		}

		return $texts;
	}

	/**
	 * Revisions of a post.
	 *
	 * @param int $post Post.
	 * @return int
	 */
	private function revisions( int $post ): int {
		return count( wp_get_post_revisions( $post ) );
	}

	/**
	 * Set the update rule of German.
	 *
	 * @param string $rule Rule.
	 */
	private function rule( string $rule ): void {
		( new EditionService() )->update( Actor::system(), 'de', array( 'update_rule' => $rule ) );
	}

	public function test_formatting_added_or_removed_in_the_original_reaches_the_translation(): void {
		$source = $this->format_post( 'classic-page.html', 'Our allotment', 'page' );
		$target = $this->copy( $source, 'de', 'publish' );
		$this->translate_all( $source );
		$this->edit(
			$source,
			array(
				'We grow vegetables on' => 'We grow <strong>vegetables</strong> on',
				'The plot has <strong>twelve beds</strong>' => 'The plot has twelve beds',
			)
		);

		$sync  = new Sync();
		$plan  = $sync->plan_update( Actor::system(), $target );
		$texts = $this->texts( $plan, $source );

		$this->assertCount( 2, $texts, 'Both reformatted paragraphs need a new text.' );

		$result = $sync->apply( Actor::system(), $plan, $texts );

		$this->assertEqualsCanonicalizing( array_keys( $texts ), $result['applied'] );
		$this->assertSame( array(), $result['rejected'] );
		$this->assertSame( array(), $result['missing'] );

		$content = (string) get_post_field( 'post_content', $target );
		$this->assertStringContainsString( 'NEW We grow <strong>vegetables</strong> on a shared plot', $content );
		$this->assertStringContainsString( 'NEW The plot has twelve beds, a shed', $content );
		$this->assertStringNotContainsString( '<strong>twelve beds</strong>', $content );
		$this->assertStringContainsString( 'DE What we grow', $content, 'Other parts keep their translation.' );
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $this->state( $target )->status );
	}

	public function test_a_link_address_changed_in_the_original_reaches_the_translation(): void {
		$source = $this->format_post( 'classic-page.html', 'Our allotment', 'page' );
		$target = $this->copy( $source, 'de', 'publish' );
		$this->translate_all( $source );
		$this->edit( $source, array( 'mailto:plot@allotment.example' => 'mailto:garden@allotment.example' ) );

		$sync = new Sync();
		$plan = $sync->plan_update( Actor::system(), $target );
		$this->assertSame( array(), $plan->translate, 'The words stayed, so nothing is translated.' );

		$result = $sync->apply( Actor::system(), $plan, array() );

		$this->assertSame( array( array(), 1 ), array( $result['applied'], $result['markup'] ) );
		$content = (string) get_post_field( 'post_content', $target );
		$this->assertStringContainsString( 'href="mailto:garden@allotment.example"', $content );
		$this->assertStringNotContainsString( 'plot@allotment.example', $content );
		$this->assertStringContainsString( 'DE Opening hours', $content, 'Other parts keep their translation.' );
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $this->state( $target )->status );
	}

	public function test_rewritten_moved_and_described_parts_reach_the_translation_whole(): void {
		$block   = static fn ( string $name, string $html ): string => "<!-- wp:$name -->\n$html\n<!-- /wp:$name -->";
		$beds    = $block( 'heading', '<h2 class="wp-block-heading">The beds</h2>' ) . "\n\n" . $block( 'paragraph', '<p>Twelve beds lie along the southern wall.</p>' );
		$compost = $block( 'heading', '<h2 class="wp-block-heading">The compost</h2>' ) . "\n\n" . $block( 'paragraph', '<p>Three bins stand behind the shed.</p>' );
		$image   = $block( 'image', '<figure class="wp-block-image"><img src="https://garden.example/plot.jpg" alt=""/></figure>' );
		$group   = $block( 'group', '<div class="wp-block-group">' . $block( 'paragraph', '<p>Write to us today.</p>' ) . "\n\n" . $block( 'shortcode', '[contact-form id="7"]' ) . '</div>' );
		$last    = $block( 'paragraph', '<p>See you on Saturday.</p>' );
		$source  = self::factory()->post->create(
			array(
				'post_title'   => 'Our allotment',
				'post_content' => implode( "\n\n", array( $beds, $compost, $image, $group, $last ) ),
			)
		);
		$target  = $this->copy( $source, 'de', 'publish' );
		$this->translate_all( $source );

		// The sections change places, a paragraph is written anew, the image
		// gets an alternative text, and the text beside the form goes.
		$this->write(
			$source,
			strtr(
				implode( "\n\n", array( $compost, $beds, $image, $group, $last ) ),
				array(
					'Three bins stand behind the shed.' => 'Kitchen scraps turn into soil within a year.',
					'alt=""'                            => 'alt="Our plot in spring"',
					$block( 'paragraph', '<p>Write to us today.</p>' ) . "\n\n" => '',
				)
			)
		);

		$sync   = new Sync();
		$plan   = $sync->plan_update( Actor::system(), $target );
		$result = $sync->apply( Actor::system(), $plan, $this->texts( $plan, $source ) );

		$this->assertSame( array(), $result['rejected'] );
		$this->assertSame( array(), $result['missing'] );

		// The image is the translation's own, as WordPress saved it with the
		// translation: only its alternative text is written into it.
		$expected = strtr(
			(string) get_post_field( 'post_content', $source ),
			array(
				'The beds'              => 'DE The beds',
				'Twelve beds'           => 'DE Twelve beds',
				'The compost'           => 'DE The compost',
				'Kitchen scraps turn into soil within a year.' => 'NEW Kitchen scraps turn into soil within a year.',
				'Our plot in spring"/>' => 'NEW Our plot in spring" />',
				'See you'               => 'DE See you',
			)
		);

		$this->assertSame( $expected, (string) get_post_field( 'post_content', $target ) );
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $this->state( $target )->status );
	}

	public function test_a_video_stays_in_the_translation_until_the_text_above_it_is_there(): void {
		$video  = '[video src="https://garden.example/harvest.mp4"]';
		$source = self::factory()->post->create(
			array(
				'post_title'   => 'Our allotment',
				'post_content' => "<p>Twelve beds lie along the wall.</p>\nWatch the first harvest.\n$video",
			)
		);
		$target = $this->copy( $source, 'de', 'publish' );
		$this->translate_all( $source );
		$this->write( $source, "<p>Twelve beds lie along the wall.</p>\nWatch the first harvest.\n<p>Kitchen scraps turn into soil within a year.</p>\n$video" );

		$sync   = new Sync();
		$plan   = $sync->plan_update( Actor::system(), $target );
		$texts  = $this->texts( $plan, $source );
		$result = $sync->apply( Actor::system(), $plan, array_filter( $texts, static fn ( string $text ): bool => ! str_contains( $text, 'first harvest' ) ) );

		$this->assertCount( 1, $result['missing'] );
		$this->assertSame( 1, substr_count( (string) get_post_field( 'post_content', $target ), $video ) );
		$this->assertStringContainsString( 'NEW Kitchen scraps', (string) get_post_field( 'post_content', $target ) );

		$plan   = $sync->plan_update( Actor::system(), $target );
		$result = $sync->apply( Actor::system(), $plan, $this->texts( $plan, $source ) );

		$this->assertSame( array(), $result['missing'] );
		$this->assertSame( "<p>DE Twelve beds lie along the wall.</p>\nNEW Watch the first harvest.\n<p>NEW Kitchen scraps turn into soil within a year.</p>\n$video", (string) get_post_field( 'post_content', $target ) );
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $this->state( $target )->status );
	}

	/**
	 * A published original with a translated German copy that a person then
	 * changed, and that the original's new content makes outdated.
	 *
	 * @param string               $before  The original as translated.
	 * @param array<string,string> $by_hand What the person replaced in the copy.
	 * @param string               $after   The original as edited.
	 * @return array{source:int,target:int}
	 */
	private function changed_in_both( string $before, array $by_hand, string $after ): array {
		$source = self::factory()->post->create(
			array(
				'post_title'   => 'Our allotment',
				'post_content' => $before,
			)
		);
		$target = $this->copy( $source, 'de', 'publish' );
		$this->translate_all( $source );

		if ( array() !== $by_hand ) {
			$this->write( $target, strtr( (string) get_post_field( 'post_content', $target ), $by_hand ) );
		}

		$this->write( $source, $after );

		return array(
			'source' => $source,
			'target' => $target,
		);
	}

	public function test_an_image_and_a_link_a_person_chose_stay_through_two_updates(): void {
		$image  = static fn ( string $alt ): string => "<!-- wp:image {\"id\":5} -->\n<figure class=\"wp-block-image\"><a href=\"/plan\"><img src=\"https://garden.example/plan.jpg\" alt=\"$alt\" class=\"wp-image-5\" /></a></figure>\n<!-- /wp:image -->";
		$text   = static fn ( string $text ): string => "<!-- wp:paragraph -->\n<p>$text</p>\n<!-- /wp:paragraph -->";
		$group  = static fn ( string $inner ): string => "<!-- wp:group -->\n<div class=\"wp-block-group\">$inner</div>\n<!-- /wp:group -->";
		$chosen = array(
			'plan.jpg' => 'lageplan.jpg',
			'"/plan"'  => '"/de/lageplan"',
		);
		$posts  = $this->changed_in_both( $text( 'Twelve beds lie along the wall.' ) . "\n\n" . $image( '' ), $chosen, $text( 'Twelve beds lie along the wall.' ) . "\n\n" . $image( 'Plan of the beds' ) );
		$sync   = new Sync();
		$plan   = $sync->plan_update( Actor::system(), $posts['target'] );
		$sync->apply( Actor::system(), $plan, $this->texts( $plan, $posts['source'] ) );

		$this->assertSame( strtr( $text( 'DE Twelve beds lie along the wall.' ) . "\n\n" . $image( 'NEW Plan of the beds' ), $chosen ), (string) get_post_field( 'post_content', $posts['target'] ) );
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $this->state( $posts['target'] )->status );

		// The stored baseline still tells the person's image from the original's.
		$this->write( $posts['source'], $group( $image( 'Plan of the beds' ) . "\n\n" . $text( 'Twelve beds lie along the wall.' ) ) . "\n\n" . $text( 'See you on Saturday.' ) );
		$plan = $sync->plan_update( Actor::system(), $posts['target'] );
		$sync->apply( Actor::system(), $plan, $this->texts( $plan, $posts['source'] ) );

		$content = (string) get_post_field( 'post_content', $posts['target'] );
		$this->assertStringContainsString( strtr( $image( 'NEW Plan of the beds' ), $chosen ), $content );
		$this->assertStringNotContainsString( '/plan.jpg', $content );
		$this->assertStringContainsString( 'NEW See you on Saturday.', $content );
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $this->state( $posts['target'] )->status );
	}

	public function test_a_page_laid_out_anew_is_rebuilt_and_waits_for_all_its_texts(): void {
		$posts  = $this->changed_in_both(
			"<div class=\"card\">\n<p>Twelve beds lie along the wall.</p>\n<p>Three bins stand behind the shed.</p>\n</div>\n<div class=\"row\">\n<h3>See you on Saturday.</h3>\n</div>",
			array(),
			"<div class=\"col\">\n<p>Three bins stand behind the shed.</p>\n<h3>See you on Saturday.</h3>\n</div>\n<div class=\"body\">\n<div class=\"row\">\n<div class=\"col\">\n<p>Twelve beds lie along the wall.</p>\n<p>Kitchen scraps turn into soil.</p>\n</div>\n</div>\n</div>"
		);
		$before = (string) get_post_field( 'post_content', $posts['target'] );
		$sync   = new Sync();
		$plan   = $sync->plan_update( Actor::system(), $posts['target'] );
		$result = $sync->apply( Actor::system(), $plan, array() );

		$this->assertSame( array( 'rebuild' ), array_column( $plan->operations, 'op' ) );
		$this->assertCount( 1, $result['missing'] );
		$this->assertSame( $before, (string) get_post_field( 'post_content', $posts['target'] ) );
		$this->assertSame( SyncState::STATUS_OUTDATED, $this->state( $posts['target'] )->status );

		$plan   = $sync->plan_update( Actor::system(), $posts['target'] );
		$result = $sync->apply( Actor::system(), $plan, $this->texts( $plan, $posts['source'] ) );

		$this->assertSame( array(), $result['missing'] );
		$this->assertSame( 1, $result['inserted'] );
		$this->assertSame( "<div class=\"col\">\n<p>DE Three bins stand behind the shed.</p>\n<h3>DE See you on Saturday.</h3>\n</div>\n<div class=\"body\">\n<div class=\"row\">\n<div class=\"col\">\n<p>DE Twelve beds lie along the wall.</p>\n<p>NEW Kitchen scraps turn into soil.</p>\n</div>\n</div>\n</div>", (string) get_post_field( 'post_content', $posts['target'] ) );
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $this->state( $posts['target'] )->status );
	}

	public function test_a_classic_original_converted_to_blocks_takes_its_translation_along(): void {
		$text  = static fn ( string ...$texts ): string => implode( "\n\n", array_map( static fn ( string $text ): string => "<!-- wp:paragraph -->\n<p>$text</p>\n<!-- /wp:paragraph -->", $texts ) );
		$posts = $this->changed_in_both( '<p>Twelve beds lie along the wall.</p>' . "\n" . '<p>See you on Saturday.</p>', array(), $text( 'Twelve beds lie along the wall.', 'Three bins stand behind the shed.', 'See you on Saturday.' ) );
		$sync  = new Sync();
		$plan  = $sync->plan_update( Actor::system(), $posts['target'] );
		$sync->apply( Actor::system(), $plan, $this->texts( $plan, $posts['source'] ) );

		$this->assertSame( $text( 'DE Twelve beds lie along the wall.', 'NEW Three bins stand behind the shed.', 'DE See you on Saturday.' ), (string) get_post_field( 'post_content', $posts['target'] ) );
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $this->state( $posts['target'] )->status );
	}

	public function test_a_translation_built_with_blocks_gets_no_classic_markup(): void {
		$posts  = $this->changed_in_both( "<p>Twelve beds lie along the wall.</p>\n<p>See you on Saturday.</p>", array(), "<p>Twelve beds lie along the wall.</p>\n<p>Three bins stand behind the shed.</p>\n<p>See you on Saturday.</p>" );
		$blocks = "<!-- wp:paragraph -->\n<p>DE Twelve beds lie along the wall.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>DE See you on Saturday.</p>\n<!-- /wp:paragraph -->";
		$this->write( $posts['target'], $blocks );

		$sync   = new Sync();
		$plan   = $sync->plan_update( Actor::system(), $posts['target'] );
		$result = $sync->apply( Actor::system(), $plan, $this->texts( $plan, $posts['source'] ) );

		$this->assertSame( array(), $result['applied'] );
		$this->assertSame( $blocks, (string) get_post_field( 'post_content', $posts['target'] ) );
		$this->assertSame( SyncState::STATUS_OUTDATED, $this->state( $posts['target'] )->status, 'The new paragraph stays outstanding.' );
	}

	public function test_a_removed_paragraph_goes_once_the_new_texts_are_there(): void {
		$posts  = $this->changed_in_both( "<p>Twelve beds lie along the wall.</p>\n<p>See you on Saturday.</p>", array(), "<p>Twelve beds lie along the wall.</p>\n<ul>\n<li>Kitchen scraps turn into soil.</li>\n</ul>" );
		$before = (string) get_post_field( 'post_content', $posts['target'] );
		$sync   = new Sync();
		$plan   = $sync->plan_update( Actor::system(), $posts['target'] );
		$sync->apply( Actor::system(), $plan, array() );

		$this->assertSame( $before, (string) get_post_field( 'post_content', $posts['target'] ) );

		$plan = $sync->plan_update( Actor::system(), $posts['target'] );
		$sync->apply( Actor::system(), $plan, $this->texts( $plan, $posts['source'] ) );

		$this->assertSame( "<p>DE Twelve beds lie along the wall.</p>\n<ul>\n<li>NEW Kitchen scraps turn into soil.</li>\n</ul>", (string) get_post_field( 'post_content', $posts['target'] ) );
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $this->state( $posts['target'] )->status );
	}

	public function test_one_paragraph_of_a_text_typed_on_windows_is_updated_alone(): void {
		$source = self::factory()->post->create(
			array(
				'post_title'   => 'Our allotment',
				'post_content' => "Twelve beds lie along the wall.\r\n\r\nThree bins stand behind the shed.\r\n\r\nSee you on Saturday.",
			)
		);
		$target = $this->copy( $source, 'de', 'publish' );
		$this->translate_all( $source );
		$this->write( $source, "Twelve beds lie along the wall.\r\n\r\nFour bins stand behind the shed.\r\n\r\nSee you on Saturday." );

		$sync  = new Sync();
		$plan  = $sync->plan_update( Actor::system(), $target );
		$texts = $this->texts( $plan, $source );

		$this->assertCount( 1, $texts );
		$sync->apply( Actor::system(), $plan, $texts );
		$this->assertSame( "DE Twelve beds lie along the wall.\r\n\r\nNEW Four bins stand behind the shed.\r\n\r\nDE See you on Saturday.", (string) get_post_field( 'post_content', $target ) );
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $this->state( $target )->status );
	}

	public function test_an_editor_save_after_planning_is_refused_without_writing(): void {
		$posts = $this->outdated();
		$sync  = new Sync();
		$plan  = $sync->plan_update( Actor::system(), $posts['target'] );

		$this->edit_parts( $posts['target'], array( 'html/td/0' => 'Öffnungszeiten' ) );
		$content = (string) get_post_field( 'post_content', $posts['target'] );
		$record  = $this->record( $posts['target'] );

		try {
			$sync->apply( Actor::system(), $plan, $this->texts( $plan, $posts['source'] ) );
			$this->fail( 'A plan was applied over an editor\'s save.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_translation_changed', $error->error_code );
			$this->assertSame( \SiteChorus\Support\ErrorKind::Refused, $error->kind );
		}

		$this->assertSame( $content, (string) get_post_field( 'post_content', $posts['target'] ) );
		$this->assertSame( $record?->baseline_id, $this->record( $posts['target'] )?->baseline_id );
	}

	public function test_a_source_save_after_planning_is_refused_without_writing(): void {
		$posts = $this->outdated();
		$sync  = new Sync();
		$plan  = $sync->plan_update( Actor::system(), $posts['target'] );

		$this->edit( $posts['source'], array( 'Opening hours' => 'Hours' ) );
		$content = (string) get_post_field( 'post_content', $posts['target'] );

		try {
			$sync->apply( Actor::system(), $plan, $this->texts( $plan, $posts['source'] ) );
			$this->fail( 'A plan was applied after the original changed.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_source_changed', $error->error_code );
		}

		$this->assertSame( $content, (string) get_post_field( 'post_content', $posts['target'] ) );
	}

	/**
	 * Save a post's content the way another request does: straight to the
	 * database, leaving this request's cached copy stale.
	 *
	 * @param int    $post_id Post.
	 * @param string $content New content.
	 */
	private function saved_elsewhere( int $post_id, string $content ): void {
		global $wpdb;

		get_post( $post_id );
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_content'      => $content,
				'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', time() + 60 ),
			),
			array( 'ID' => $post_id )
		);
	}

	public function test_saves_from_other_requests_are_seen_through_this_requests_cache(): void {
		$posts  = $this->outdated();
		$sync   = new Sync();
		$plan   = $sync->plan_update( Actor::system(), $posts['target'] );
		$edited = str_replace( '<h3>Was wir anbauen</h3>', "<h3>Was wir anbauen</h3>\n<p>Ein Absatz von Hand.</p>", (string) get_post_field( 'post_content', $posts['target'] ) );
		$this->assertStringContainsString( 'Ein Absatz von Hand.', $edited );

		$this->saved_elsewhere( $posts['target'], $edited );

		try {
			$sync->apply( Actor::system(), $plan, $this->texts( $plan, $posts['source'] ) );
			$this->fail( 'A plan was applied over an editor\'s save in another request.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_translation_changed', $error->error_code );
		}

		clean_post_cache( $posts['target'] );
		$this->assertSame( $edited, get_post_field( 'post_content', $posts['target'] ), 'The editor\'s paragraph is kept.' );

		$plan = $sync->plan_update( Actor::system(), $posts['target'] );
		$this->saved_elsewhere( $posts['source'], str_replace( 'Opening hours', 'Hours', (string) get_post_field( 'post_content', $posts['source'] ) ) );

		try {
			$sync->apply( Actor::system(), $plan, $this->texts( $plan, $posts['source'] ) );
			$this->fail( 'A plan was applied after the original changed in another request.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_source_changed', $error->error_code );
		}

		clean_post_cache( $posts['target'] );
		$this->assertSame( $edited, get_post_field( 'post_content', $posts['target'] ) );
	}

	public function test_the_same_plan_changes_the_translation_once(): void {
		$posts     = $this->outdated();
		$sync      = new Sync();
		$plan      = $sync->plan_update( Actor::system(), $posts['target'] );
		$texts     = $this->texts( $plan, $posts['source'] );
		$revisions = $this->revisions( $posts['target'] );

		$result = $sync->apply( Actor::system(), $plan, $texts );
		$this->assertSame( array( 'html/text/0' ), $result['applied'] );
		$this->assertSame( $revisions + 1, $this->revisions( $posts['target'] ), 'Saved through WordPress, with a revision.' );

		try {
			$sync->apply( Actor::system(), $plan, $texts );
			$this->fail( 'A plan was applied twice.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_translation_changed', $error->error_code );
		}

		$this->assertSame( $revisions + 1, $this->revisions( $posts['target'] ) );
		$this->assertStringContainsString( 'Was wir anbauen', (string) get_post_field( 'post_content', $posts['target'] ), 'The locked part is untouched.' );
	}

	public function test_a_competing_applier_waits_for_the_lock_and_gives_up(): void {
		$posts = $this->outdated();
		$plan  = ( new Sync() )->plan_update( Actor::system(), $posts['target'] );
		$lock  = new TranslationLock();
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );

		$this->assertSame( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $lock->name( $posts['target'] ) ) ), 'Another request holds the lock.' );

		try {
			( new Applier( null, null, new TranslationLock( null, 1 ) ) )->apply( Actor::system(), $plan, $this->texts( $plan, $posts['source'] ) );
			$this->fail( 'Two appliers ran at once.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_translation_busy', $error->error_code );
		} finally {
			$other->query( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $lock->name( $posts['target'] ) ) );
			$other->close();
		}

		$this->assertSame( SyncState::STATUS_OUTDATED, $this->state( $posts['target'] )->status );
	}

	public function test_save_updates_as_drafts_keeps_a_published_translation_and_applies_the_pending_update_later(): void {
		$this->rule( 'draft' );
		$posts   = $this->outdated();
		$sync    = new Sync();
		$plan    = $sync->plan_update( Actor::system(), $posts['target'], true );
		$content = (string) get_post_field( 'post_content', $posts['target'] );

		$result = $sync->apply(
			Actor::system(),
			$plan,
			$this->texts( $plan, $posts['source'] ),
			array(
				'use_rule' => true,
				'job_item' => 'item-7',
			)
		);

		$this->assertTrue( $result['pending'] );
		$this->assertSame( $content, (string) get_post_field( 'post_content', $posts['target'] ), 'The published translation is unchanged.' );
		$this->assertSame( 'publish', get_post_status( $posts['target'] ) );
		$this->assertSame( SyncState::STATUS_OUTDATED, $this->state( $posts['target'] )->status );
		$this->assertSame( 'item-7', $sync->pending( Actor::system(), $posts['target'] )?->job_item );

		$sync->apply_pending( Actor::system(), $posts['target'] );

		$this->assertNull( $sync->pending( Actor::system(), $posts['target'] ) );
		$this->assertStringContainsString( 'NEW We grow vegetables', (string) get_post_field( 'post_content', $posts['target'] ) );
		$this->assertStringContainsString( 'Was wir anbauen', (string) get_post_field( 'post_content', $posts['target'] ), 'The pending update never overwrites a locked part.' );
		$this->assertSame( 'item-7', ( new \SiteChorus\Storage\BaselinesTable() )->find( (string) $this->record( $posts['target'] )?->baseline_id )?->job_item, 'The baseline carries the receipt.' );
	}

	public function test_a_stale_pending_update_is_dropped_and_a_newer_one_replaces_it(): void {
		$this->rule( 'draft' );
		$posts = $this->outdated();
		$sync  = new Sync();

		$first = $sync->plan_update( Actor::system(), $posts['target'], true );
		$sync->apply( Actor::system(), $first, $this->texts( $first, $posts['source'] ), array( 'use_rule' => true ) );
		$older = $sync->pending( Actor::system(), $posts['target'] )?->id;

		$second = $sync->plan_update( Actor::system(), $posts['target'], true );
		$sync->apply( Actor::system(), $second, $this->texts( $second, $posts['source'] ), array( 'use_rule' => true ) );
		$this->assertNotSame( $older, $sync->pending( Actor::system(), $posts['target'] )?->id, 'A newer run replaces the older pending update.' );

		$this->edit( $posts['source'], array( 'Opening hours' => 'Hours' ) );

		try {
			$sync->apply_pending( Actor::system(), $posts['target'] );
			$this->fail( 'A stale pending update was applied.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_source_changed', $error->error_code );
		}

		$this->assertNull( $sync->pending( Actor::system(), $posts['target'] ), 'It was dropped.' );
		$this->assertSame( SyncState::STATUS_OUTDATED, $this->state( $posts['target'] )->status );

		$third = $sync->plan_update( Actor::system(), $posts['target'], true );
		$sync->apply( Actor::system(), $third, $this->texts( $third, $posts['source'] ), array( 'use_rule' => true ) );
		$sync->discard_pending( Actor::system(), $posts['target'] );
		$this->assertNull( $sync->pending( Actor::system(), $posts['target'] ) );

		try {
			$sync->discard_pending( Actor::system(), $posts['target'] );
			$this->fail( 'Nothing was discarded twice.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_no_pending_update', $error->error_code );
		}
	}

	public function test_save_updates_as_drafts_updates_a_translation_that_is_not_published(): void {
		$this->rule( 'draft' );
		$posts = $this->outdated( 'draft' );
		$sync  = new Sync();
		$plan  = $sync->plan_update( Actor::system(), $posts['target'], true );

		$result = $sync->apply( Actor::system(), $plan, $this->texts( $plan, $posts['source'] ), array( 'use_rule' => true ) );

		$this->assertFalse( $result['pending'] );
		$this->assertStringContainsString( 'NEW We grow vegetables', (string) get_post_field( 'post_content', $posts['target'] ) );
		$this->assertSame( 'draft', get_post_status( $posts['target'] ) );
	}

	public function test_publish_updates_keep_a_draft_a_draft(): void {
		$posts = $this->outdated( 'draft' );
		$sync  = new Sync();

		$this->assertSame( SyncState::STATUS_DRAFT, $this->state( $posts['target'] )->status );
		$this->assertTrue( $this->state( $posts['target'] )->needs_update, 'A draft that fell behind is found.' );

		$plan = $sync->plan_update( Actor::system(), $posts['target'], true );
		$sync->apply( Actor::system(), $plan, $this->texts( $plan, $posts['source'] ), array( 'use_rule' => true ) );

		$this->assertSame( 'draft', get_post_status( $posts['target'] ) );
		$this->assertSame( SyncState::STATUS_DRAFT, $this->state( $posts['target'] )->status );
	}

	public function test_only_mark_as_outdated_changes_nothing(): void {
		$this->rule( 'flag_only' );
		$posts   = $this->outdated();
		$content = (string) get_post_field( 'post_content', $posts['target'] );

		$plan = ( new Sync() )->plan_update( Actor::system(), $posts['target'], true );

		$this->assertTrue( $plan->left_outdated );
		$this->assertSame( array(), $plan->translate );
		$this->assertSame( $content, (string) get_post_field( 'post_content', $posts['target'] ) );
		$this->assertSame( SyncState::STATUS_OUTDATED, $this->state( $posts['target'] )->status );
	}
}
