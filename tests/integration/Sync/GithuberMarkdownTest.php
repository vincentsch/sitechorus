<?php
/**
 * Markdown posts with each pinned version of Githuber MD.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Sync;

use SiteChorus\Content\PostCopier;
use SiteChorus\Editions\EditionService;
use SiteChorus\Security\Actor;
use SiteChorus\Security\HtmlFiltering;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\ContentFormat;
use SiteChorus\Sync\FormatDetector;
use SiteChorus\Sync\FormatWriter;
use SiteChorus\Sync\GithuberMarkdown;
use SiteChorus\Sync\LostHtml;
use SiteChorus\Sync\PostSegmenter;
use SiteChorus\Sync\Segment;
use SiteChorus\Tests\Support\EditionsTestCase;
use SiteChorus\Tests\Support\SegmentFixtures;

/**
 * Runs with Githuber MD loaded as on a real site outside wp-admin (API,
 * WP-CLI, background work), where Githuber MD itself loads no save hooks.
 * `in_wp_admin()` adds them as Githuber MD does there.
 *
 * @group githuber
 */
final class GithuberMarkdownTest extends EditionsTestCase {

	/**
	 * Removes the hooks `in_wp_admin()` added.
	 *
	 * @var list<callable():void>
	 */
	private array $undo = array();

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German' );
	}

	public function tear_down(): void {
		foreach ( $this->undo as $undo ) {
			$undo();
		}

		$this->undo = array();
		parent::tear_down();
	}

	public function test_githuber_md_is_the_pinned_version(): void {
		$this->assertTrue( GithuberMarkdown::is_active() );
		$this->assertSame( '2' === getenv( 'SITECHORUS_TEST_GITHUBER' ) ? '2.0.2' : '1.16.3', GithuberMarkdown::version() );
	}

	public function test_a_translated_markdown_post_stays_markdown_and_renders_its_html(): void {
		$writer   = new FormatWriter();
		$markdown = SegmentFixtures::read( 'markdown-post.md' );
		$source   = self::factory()->post->create( array( 'post_title' => 'Rye bread' ) );

		update_post_meta( $source, ContentFormat::MARKDOWN_META, '1' );
		$writer->save( Actor::system(), $source, ContentFormat::Markdown, array( 'post_content_filtered' => $markdown ) );

		$this->assertSame( $markdown, get_post_field( 'post_content_filtered', $source ), 'Githuber MD keeps the Markdown.' );
		$this->assertStringContainsString( '<h1>Baking rye bread with a slow starter</h1>', (string) get_post_field( 'post_content', $source ), 'and renders it.' );

		$post      = get_post( $source );
		$segmented = ( new PostSegmenter() )->segment( $post );
		$this->assertSame( ContentFormat::Markdown, $segmented->format );

		$changes = $segmented->rebuild(
			array(
				'title'            => 'Roggenbrot',
				'md/0/h1'          => 'Roggenbrot mit langsamem Sauerteig backen',
				'md/1/p'           => 'Roggen braucht <1>Zeit</1>, kein Kneten. Füttere den Sauerteig am Vorabend und lass ihn bei <2>Zimmertemperatur</2> stehen.',
				'md/7/p'           => 'Backe es im Gusseisentopf. Das Rezept folgt <1>der Anleitung der Bäckerei</1> und <2/>.',
				'md/3/li/2/1/li/0' => 'Riecht er nach Nagellack, füttere ihn zweimal',
				'md/6/tr/3/td/0'   => 'Backen | Ofen',
			)
		);

		$this->assertSame( array( 'post_title', 'post_content_filtered' ), array_keys( $changes['fields'] ) );

		$target = self::factory()->post->create( array( 'post_title' => 'Draft' ) );
		$writer->carry_markers( $source, $target, ContentFormat::Markdown );
		$writer->save( Actor::system(), $target, ContentFormat::Markdown, $changes['fields'] );

		$translated = (string) get_post_field( 'post_content_filtered', $target );
		$html       = (string) get_post_field( 'post_content', $target );

		$this->assertSame( $changes['fields']['post_content_filtered'], $translated, 'The Markdown is the text of record.' );
		$this->assertTrue( (bool) get_post_meta( $target, ContentFormat::MARKDOWN_META, true ), 'Still flagged as Markdown.' );
		$this->assertStringContainsString( '# Roggenbrot mit langsamem Sauerteig backen', $translated );
		$this->assertStringContainsString( '<h1>Roggenbrot mit langsamem Sauerteig backen</h1>', $html );
		$this->assertStringContainsString( '<strong>Zeit</strong>', $html );
		$this->assertStringContainsString( '<em>Zimmertemperatur</em>', $html );
		$this->assertStringContainsString( '<a href="https://bakery.example/rye" title="Rye guide">der Anleitung der Bäckerei</a>', $html );
		$this->assertStringContainsString( '<code>the 1:1 starter rule</code>', $html );
		$this->assertStringContainsString( 'Riecht er nach Nagellack', $html );
		$this->assertStringContainsString( '<td>Backen | Ofen</td>', $html );
		$this->assertStringContainsString( 'oven --preheat 230 --steam', $html );
		$this->assertSame( 'Roggenbrot', get_post_field( 'post_title', $target ) );

		// Githuber MD's editor opens the Markdown.
		$this->in_wp_admin();
		$this->assertSame( $translated, apply_filters( 'edit_post_content', $html, $target ) );

		// A segmented translation reads back its translated texts.
		$again = ( new PostSegmenter() )->segment( get_post( $target ) );
		$this->assertSame( 'Riecht er nach Nagellack, füttere ihn zweimal', $again->segment( 'md/3/li/2/1/li/0' )?->text );
		$this->assertSame( 'Backen | Ofen', $again->segment( 'md/6/tr/3/td/0' )?->text );
	}

	public function test_githuber_md_hooks_loaded_for_a_save_are_removed_afterwards(): void {
		$before = has_filter( 'wp_insert_post_data' );
		$post   = self::factory()->post->create();

		update_post_meta( $post, ContentFormat::MARKDOWN_META, '1' );
		( new FormatWriter() )->save( Actor::system(), $post, ContentFormat::Markdown, array( 'post_content_filtered' => 'Some *text*.' ) );

		$this->assertSame( $before, has_filter( 'wp_insert_post_data' ) );
		$this->assertFalse( post_type_supports( 'post', 'githuber_markdown' ) );
		$this->assertSame( '<p>Some <em>text</em>.</p>', get_post_field( 'post_content', $post ) );

		// A normal save afterwards is not converted.
		wp_update_post(
			array(
				'ID'           => $post,
				'post_content' => 'Plain *stars*',
			)
		);
		$this->assertSame( 'Plain *stars*', get_post_field( 'post_content', $post ) );
	}

	public function test_translated_reference_links_still_render_as_links(): void {
		$writer = new FormatWriter();
		$source = self::factory()->post->create();

		update_post_meta( $source, ContentFormat::MARKDOWN_META, '1' );
		$writer->save( Actor::system(), $source, ContentFormat::Markdown, array( 'post_content_filtered' => "Read [the guide][] or [the plan].\n\n[the guide]: https://bakery.example/guide\n[the plan]: https://bakery.example/plan" ) );

		$changes = ( new PostSegmenter() )->segment( get_post( $source ) )->rebuild( array( 'md/0/p' => 'Lies <1>die Anleitung</1> oder <2>den Plan</2>.' ) );
		$writer->save( Actor::system(), $source, ContentFormat::Markdown, $changes['fields'] );

		$html = (string) get_post_field( 'post_content', $source );
		$this->assertStringContainsString( '<a href="https://bakery.example/guide">die Anleitung</a>', $html );
		$this->assertStringContainsString( '<a href="https://bakery.example/plan">den Plan</a>', $html );
	}

	public function test_a_save_without_text_keeps_the_markdown_in_wp_admin(): void {
		$post = $this->markdown_post( "Rye needs *time*.\n\n- Flour\n- Water" );
		$html = (string) get_post_field( 'post_content', $post );

		$this->in_wp_admin();
		$hooks = $this->hooks();
		( new FormatWriter() )->save(
			Actor::system(),
			$post,
			ContentFormat::Markdown,
			array(
				'post_status' => 'publish',
				'post_title'  => 'Rye',
			)
		);

		$this->assertSame( 'publish', get_post_status( $post ) );
		$this->assertSame( "Rye needs *time*.\n\n- Flour\n- Water", get_post_field( 'post_content_filtered', $post ), 'The HTML did not take the place of the Markdown.' );
		$this->assertSame( $html, get_post_field( 'post_content', $post ) );
		$this->assertSame( $hooks, $this->hooks(), 'Githuber MD has its hooks back.' );
	}

	public function test_publishing_for_a_person_who_may_not_publish_any_html_keeps_the_markdown(): void {
		$markdown = "See [the plan](https://bakery.example/?a=1&b=2) or ask info&#64;bakery.example.\n\n> Rye\n>> needs time";
		$post     = $this->markdown_post( $markdown );
		$html     = (string) get_post_field( 'post_content', $post );
		$author   = self::factory()->user->create( array( 'role' => 'author' ) );

		$this->in_wp_admin();
		( new FormatWriter() )->save( Actor::user( $author ), $post, ContentFormat::Markdown, array( 'post_status' => 'publish' ) );

		$this->assertSame( 'publish', get_post_status( $post ) );
		$this->assertSame( str_replace( '&#64;', '&#064;', $markdown ), get_post_field( 'post_content_filtered', $post ), 'WordPress writes the number with three digits, and leaves the rest.' );
		$this->assertSame( str_replace( '&#64;', '&#064;', $html ), get_post_field( 'post_content', $post ) );
	}

	public function test_markdown_is_converted_once_in_wp_admin(): void {
		$this->in_wp_admin();
		$hooks    = $this->hooks();
		$markdown = "Use `<b>` for *bold*.\n\n```html\n<b>1 & 2</b>\n```";
		$post     = $this->markdown_post( $markdown );
		$html     = (string) get_post_field( 'post_content', $post );

		$this->assertStringContainsString( '<code>&lt;b&gt;</code> for <em>bold</em>', $html );
		$this->assertStringContainsString( '&lt;b&gt;1 &amp; 2&lt;/b&gt;', $html );
		$this->assertStringNotContainsString( '&amp;lt;', $html );
		$this->assertSame( $markdown, apply_filters( 'edit_post_content', $html, $post ), 'Githuber MD opens the Markdown that was saved.' );
		$this->assertSame( $hooks, $this->hooks() );
	}

	public function test_copies_and_saves_of_other_formats_never_become_markdown_in_wp_admin(): void {
		$this->in_wp_admin();
		$writer = new FormatWriter();

		foreach ( array(
			'<!-- wp:paragraph --><p>Rye needs *time* and `patience`.</p><!-- /wp:paragraph -->' => ContentFormat::Blocks,
			"<p>Rye needs *time*.</p>\n    <p>And patience.</p>" => ContentFormat::Html,
		) as $content => $format ) {
			$source = $this->plain_post( $content );
			$copy   = (int) ( new PostCopier() )->copy( Actor::system(), $source, 'de' )['post_id'];

			$this->assertSame( $content, get_post_field( 'post_content', $copy ) );
			$this->assertSame( '', get_post_field( 'post_content_filtered', $copy ) );
			$this->assertSame( '', get_post_meta( $copy, ContentFormat::MARKDOWN_META, true ) );

			$writer->save( Actor::system(), $copy, $format, array( 'post_content' => str_replace( 'Rye', 'Roggen', $content ) ) );
			$this->assertSame( str_replace( 'Rye', 'Roggen', $content ), get_post_field( 'post_content', $copy ) );
			$this->assertSame( $format, ( new FormatDetector() )->detect( get_post( $copy ) ) );
		}
	}

	public function test_a_copy_of_a_markdown_post_keeps_its_markdown_in_wp_admin(): void {
		$source = $this->markdown_post( "## Rye\n\nIt needs *time*." );

		$this->in_wp_admin();
		$copy = (int) ( new PostCopier() )->copy( Actor::system(), $source, 'de' )['post_id'];

		$this->assertSame( "## Rye\n\nIt needs *time*.", get_post_field( 'post_content_filtered', $copy ) );
		$this->assertSame( get_post_field( 'post_content', $source ), get_post_field( 'post_content', $copy ) );
		$this->assertSame( ContentFormat::Markdown, ( new FormatDetector() )->detect( get_post( $copy ) ) );
	}

	public function test_a_translation_goes_to_the_trash_with_its_markdown_in_wp_admin(): void {
		$copy = (int) ( new PostCopier() )->copy( Actor::system(), $this->markdown_post( 'Rye needs *time*.' ), 'de', 'publish' )['post_id'];

		$this->in_wp_admin();
		( new EditionService() )->delete( Actor::system(), 'de', null, true );

		$this->assertSame( 'trash', get_post_status( $copy ) );
		$this->assertSame( 'Rye needs *time*.', get_post_field( 'post_content_filtered', $copy ) );
	}

	public function test_a_post_moved_to_the_rich_editor_keeps_what_was_written_there(): void {
		$post = $this->markdown_post( 'Old *text*.' );
		update_post_meta( $post, ContentFormat::MARKDOWN_EDITOR_META, 'no' );
		$written = "<!-- wp:paragraph -->\n<p>Rye needs *time*.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Written in the block editor.</p>\n<!-- /wp:paragraph -->";
		GithuberMarkdown::without(
			static fn () => wp_update_post(
				array(
					'ID'           => $post,
					'post_content' => $written,
				)
			)
		);

		$this->in_wp_admin();
		$segmented = ( new PostSegmenter() )->segment( get_post( $post ) );
		$this->assertSame( ContentFormat::Blocks, $segmented->format, 'The post is read by its content, not by the Markdown it left behind.' );

		$copy = (int) ( new PostCopier() )->copy( Actor::system(), $post, 'de' )['post_id'];
		$this->assertSame( $written, get_post_field( 'post_content', $copy ) );
		$this->assertSame( 'no', get_post_meta( $copy, ContentFormat::MARKDOWN_EDITOR_META, true ), 'The copy opens in the same editor.' );

		$keys    = array_map( static fn ( Segment $segment ): string => $segment->key, $segmented->segments() );
		$texts   = array_map( static fn ( Segment $segment ): string => $segment->text, $segmented->segments() );
		$changes = $segmented->rebuild( array( array_combine( $texts, $keys )['Rye needs *time*.'] => 'Roggen braucht *Zeit*.' ) );
		( new FormatWriter() )->save( Actor::system(), $copy, $segmented->format, $changes['fields'] );
		$this->assertSame( str_replace( 'Rye needs *time*', 'Roggen braucht *Zeit*', $written ), get_post_field( 'post_content', $copy ) );

		// Githuber MD's editor would open the old Markdown and save it over the page.
		( new FormatWriter() )->save( Actor::system(), $post, $segmented->format, $changes['fields'] );
		$this->assertSame( str_replace( 'Rye needs *time*', 'Roggen braucht *Zeit*', $written ), get_post_field( 'post_content', $post ) );
		$this->assertSame( '', get_post_field( 'post_content_filtered', $post ) );
		$this->assertSame( '', get_post_meta( $post, ContentFormat::MARKDOWN_META, true ) );
	}

	/** Pages that were written in Markdown once. */
	public static function rebuilt_pages(): array {
		return array(
			'with LiveCanvas'       => array( '<section class="hero"><div class="container"><h1 class="lc-block">Bread from our oven</h1></div></section>', array( ContentFormat::LIVECANVAS_META => '1' ), ContentFormat::LiveCanvas ),
			'with the block editor' => array( "<!-- wp:heading {\"level\":1} -->\n<h1 class=\"wp-block-heading\">Bread from our oven</h1>\n<!-- /wp:heading -->", array(), ContentFormat::Blocks ),
		);
	}

	/**
	 * @dataProvider rebuilt_pages
	 * @param array<string,string> $meta Custom fields.
	 */
	public function test_a_page_built_in_another_way_never_goes_back_to_its_old_markdown( string $content, array $meta, ContentFormat $format ): void {
		$post = $this->markdown_post( "# Our bakery in 2019\n\nWe sell *cake*." );
		GithuberMarkdown::without(
			static fn () => wp_update_post(
				array(
					'ID'           => $post,
					'post_content' => $content,
					'meta_input'   => $meta,
				)
			)
		);
		$this->assertSame( "# Our bakery in 2019\n\nWe sell *cake*.", get_post_field( 'post_content_filtered', $post ) );

		$this->in_wp_admin();
		$segmented = ( new PostSegmenter() )->segment( get_post( $post ) );
		$this->assertSame( $format, $segmented->format );
		$this->assertContains( 'Bread from our oven', array_map( static fn ( Segment $segment ): string => $segment->text, $segmented->segments() ) );

		$copy = (int) ( new PostCopier() )->copy( Actor::system(), $post, 'de' )['post_id'];
		$this->assertSame( $content, get_post_field( 'post_content', $copy ) );
		$this->assertSame( '', get_post_field( 'post_content_filtered', $copy ) );
		$this->assertSame( $format, ( new FormatDetector() )->detect( get_post( $copy ) ) );
		$this->assertSame( 'no', get_post_meta( $copy, ContentFormat::MARKDOWN_EDITOR_META, true ), 'Githuber MD would take the page for Markdown.' );
		$this->assertSame( '', get_post_meta( $post, ContentFormat::MARKDOWN_EDITOR_META, true ), 'A copy changes nothing about the original.' );

		( new FormatWriter() )->save( Actor::system(), $post, $format, array( 'post_status' => 'publish' ) );
		$this->assertSame( $content, get_post_field( 'post_content', $post ) );
		$this->assertSame( 'no', get_post_meta( $post, ContentFormat::MARKDOWN_EDITOR_META, true ), 'Githuber MD would open the old Markdown.' );
	}

	public function test_a_post_type_that_githuber_md_no_longer_edits_is_read_by_its_html(): void {
		$post = $this->markdown_post( 'Open on *Monday*.' );
		$this->assertSame( ContentFormat::Markdown, ( new FormatDetector() )->detect( get_post( $post ) ) );

		update_option( 'githuber_markdown', array( 'enable_markdown_for_post_types' => array( 'page' => 'page' ) ) );
		wp_update_post(
			array(
				'ID'           => $post,
				'post_content' => '<p>Open on <em>Friday</em>.</p>',
			)
		);

		$segmented = ( new PostSegmenter() )->segment( get_post( $post ) );
		$this->assertSame( ContentFormat::Html, $segmented->format );
		$this->assertContains( 'Open on <1>Friday</1>.', array_map( static fn ( Segment $segment ): string => $segment->text, $segmented->segments() ) );
	}

	public function test_markdown_in_the_content_stays_as_it_is_there_without_a_new_text(): void {
		$markdown = "See [the plan](/?a=1&b=2).\n\n> Rye\n>> needs *time*";
		$post     = HtmlFiltering::write( Actor::system(), fn (): int => $this->plain_post( $markdown ) );
		$author   = Actor::user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		update_post_meta( $post, ContentFormat::MARKDOWN_META, '1' );

		$this->assertSame( array(), LostHtml::of( $author, get_post( $post ) ) );
		( new FormatWriter() )->save( $author, $post, ContentFormat::Markdown, array( 'post_title' => 'Rye' ) );
		$this->assertSame( $markdown, get_post_field( 'post_content', $post ) );

		$copy = (int) ( new PostCopier() )->copy( Actor::system(), $post, 'de' )['post_id'];
		$this->assertSame( $markdown, get_post_field( 'post_content', $copy ) );
		$this->assertSame( ContentFormat::Markdown, ( new FormatDetector() )->detect( get_post( $copy ) ) );
	}

	public function test_finished_html_with_the_flag_of_markdown_is_translated_as_html(): void {
		$html = "<p>Rye needs time.</p>\n<h2>Water &amp; flour</h2>\n<p>Use 2 * 3 * 4 grams.</p>\n<pre><code>mix:\n\nwater\n\n# flour</code></pre>\n<p>Then wait.</p>";
		$post = $this->plain_post( $html );
		update_post_meta( $post, ContentFormat::MARKDOWN_META, '1' );
		$this->in_wp_admin();

		$copy      = (int) ( new PostCopier() )->copy( Actor::system(), $post, 'de' )['post_id'];
		$segmented = ( new PostSegmenter() )->segment( get_post( $post ) );
		$this->assertSame( ContentFormat::Html, $segmented->format );

		foreach ( array( $copy, $post ) as $saved ) {
			$keys    = array_map( static fn ( Segment $segment ): string => $segment->key, $segmented->segments() );
			$texts   = array_map( static fn ( Segment $segment ): string => $segment->text, $segmented->segments() );
			$changes = $segmented->rebuild( array( array_combine( $texts, $keys )['Then wait.'] => 'Dann warten.' ) );
			( new FormatWriter() )->save( Actor::system(), $saved, $segmented->format, $changes['fields'] );
			$this->assertSame( str_replace( 'Then wait', 'Dann warten', $html ), get_post_field( 'post_content', $saved ) );
			$this->assertSame( ContentFormat::Html, ( new FormatDetector() )->detect( get_post( $saved ) ) );
			$this->assertSame( 'no', get_post_meta( $saved, ContentFormat::MARKDOWN_EDITOR_META, true ), 'Githuber MD would take the HTML for Markdown.' );
		}

		$post = $this->plain_post( "<img src=\"/loaf.jpg\" alt=\"Bread\">\n\n" . $html );
		update_post_meta( $post, ContentFormat::MARKDOWN_META, '1' );
		$this->assertSame( ContentFormat::Html, ( new FormatDetector() )->detect( get_post( $post ) ) );

		foreach ( array( '# Rye', "<div>\n\nSome *text*.\n\n</div>", '<https://bakery.example/> has *bread*' ) as $markdown ) {
			$post = $this->plain_post( $markdown );
			update_post_meta( $post, ContentFormat::MARKDOWN_META, '1' );
			$this->assertSame( ContentFormat::Markdown, ( new FormatDetector() )->detect( get_post( $post ) ), $markdown );
		}
	}

	public function test_a_copy_that_githuber_md_cannot_render_leaves_nothing_behind(): void {
		$post = $this->markdown_post( 'The *plan*.' );
		HtmlFiltering::write(
			Actor::system(),
			static fn (): mixed => GithuberMarkdown::without(
				static fn (): mixed => wp_update_post(
					array(
						'ID'                    => $post,
						'post_content_filtered' => '[plan]: https://bakery.example/&#64;',
					)
				)
			)
		);
		$count = array_sum( (array) wp_count_posts() );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		add_filter( 'map_meta_cap', static fn ( array $caps, string $cap ): array => 'unfiltered_html' === $cap ? array( 'do_not_allow' ) : $caps, 10, 2 );

		try {
			( new PostCopier() )->copy( Actor::user( $admin ), $post, 'de' );
			$this->fail( 'The copy was not refused.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_save_failed', $error->error_code );
		}

		wp_cache_flush();
		$this->assertSame( $count, array_sum( (array) wp_count_posts() ) );
	}

	public function test_a_filter_can_still_call_a_post_of_the_rich_editor_markdown(): void {
		$post = $this->plain_post( '' );
		update_post_meta( $post, ContentFormat::MARKDOWN_META, '1' );
		update_post_meta( $post, ContentFormat::MARKDOWN_EDITOR_META, 'no' );
		update_option( 'githuber_preferences', array( 'richeditor_by_default' => 'yes' ) );
		add_filter( 'sitechorus_content_format', static fn (): string => 'markdown' );

		( new FormatWriter() )->save( Actor::system(), $post, ( new FormatDetector() )->detect( get_post( $post ) ), array( 'post_content_filtered' => 'Some *text*.' ) );

		$this->assertSame( '<p>Some <em>text</em>.</p>', get_post_field( 'post_content', $post ) );
		$this->assertSame( 'Some *text*.', get_post_field( 'post_content_filtered', $post ) );
		$this->assertSame( 'no', get_post_meta( $post, ContentFormat::MARKDOWN_EDITOR_META, true ), 'Which editor opens the post is still what the person chose.' );
	}

	public function test_code_keeps_its_quotation_marks_when_another_part_is_translated(): void {
		$post   = $this->markdown_post( "Say *hello*.\n\n```js\nconsole.log('hello', \"you\", `a & <b>`); // it's\n```\n\nUse `it's` &#039;here&#039;." );
		$stored = (string) get_post_field( 'post_content_filtered', $post );
		$html   = (string) get_post_field( 'post_content', $post );

		foreach ( array( 'Sag <1>hallo</1>.', 'Sag <1>servus</1>.' ) as $text ) {
			$changes = ( new PostSegmenter() )->segment( get_post( $post ) )->rebuild( array( 'md/0/p' => $text ) );
			( new FormatWriter() )->save( Actor::system(), $post, ContentFormat::Markdown, $changes['fields'] );
		}

		$this->assertSame( str_replace( 'Say *hello*', 'Sag *servus*', $stored ), get_post_field( 'post_content_filtered', $post ) );
		$this->assertSame( str_replace( 'Say <em>hello</em>', 'Sag <em>servus</em>', $html ), get_post_field( 'post_content', $post ) );
		$this->assertStringNotContainsString( '_!_', (string) get_post_field( 'post_content', $post ) );
	}

	public function test_a_text_in_quotation_marks_between_two_blocks_of_code_changes_neither(): void {
		// Githuber MD takes the indented "```" for no fence, so it pairs the others the wrong way and keeps the text between them as code.
		$post = $this->markdown_post( "- Item\n\n  ```bash\n  echo one\n```\n\nSay hello.\n\n```bash\necho 'two'\n```\n\nBye." );
		$text = str_replace( 'Say hello.', "Sag 'hallo' \"du\".", (string) get_post_field( 'post_content_filtered', $post ) );
		$html = (string) get_post_field( 'post_content', $post );
		( new FormatWriter() )->save( Actor::system(), $post, ContentFormat::Markdown, array( 'post_content_filtered' => $text ) );

		$this->assertStringContainsString( "echo 'two'", html_entity_decode( $html, ENT_QUOTES ) );
		$this->assertSame( str_replace( 'Say hello.', "Sag 'hallo' \"du\".", html_entity_decode( $html, ENT_QUOTES ) ), html_entity_decode( (string) get_post_field( 'post_content', $post ), ENT_QUOTES ) );
	}

	public function test_html_in_code_that_was_never_encoded_counts_as_lost_when_only_the_title_changes(): void {
		$raw  = "Rye\n\n```html\n<iframe src=\"https://bakery.example/\"></iframe>\n```";
		$post = $this->markdown_post( $raw );
		$user = Actor::user( self::factory()->user->create( array( 'role' => 'author' ) ) );

		$this->assertSame( array(), LostHtml::of( $user, get_post( $post ), null, array( 'post_title' => 'Rye' ) ), 'Githuber MD keeps code encoded.' );

		// As another plugin left it.
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_content_filtered' => $raw ), array( 'ID' => $post ) );
		clean_post_cache( $post );

		$this->assertSame( array( 'content' ), array_keys( LostHtml::of( $user, get_post( $post ), null, array( 'post_title' => 'Rye' ) ) ), 'The save filters the Markdown the post has.' );
		$this->assertSame( array(), LostHtml::of( $user, get_post( $post ), null, array( 'post_content_filtered' => $raw ) ), 'A text that is saved is encoded first.' );
	}

	public function test_revisions_hold_the_markdown_of_each_save(): void {
		$post   = $this->markdown_post( 'Rye needs *time*.' );
		$writer = new FormatWriter();
		$this->in_wp_admin();

		$writer->save( Actor::system(), $post, ContentFormat::Markdown, array( 'post_content_filtered' => 'Rye needs *patience*.' ) );
		$this->assert_latest_revision( $post, 'Rye needs *patience*.', '<p>Rye needs <em>patience</em>.</p>' );

		$writer->save( Actor::system(), $post, ContentFormat::Markdown, array( 'post_title' => 'Rye bread' ) );
		$this->assert_latest_revision( $post, 'Rye needs *patience*.', '<p>Rye needs <em>patience</em>.</p>' );
	}

	public function test_githuber_md_keeps_its_place_among_other_callbacks(): void {
		$this->in_wp_admin();
		$footer = static fn ( mixed $data ): mixed => $data;
		add_filter( 'wp_insert_post_data', $footer, 10 );
		$before = $this->order( 'wp_insert_post_data', 10 );

		$this->markdown_post( 'Some *text*.' );

		$this->assertGreaterThan( 1, count( $before ) );
		$this->assertSame( $before, $this->order( 'wp_insert_post_data', 10 ) );
	}

	public function test_footnotes_are_counted_per_post(): void {
		if ( '2' !== getenv( 'SITECHORUS_TEST_GITHUBER' ) ) {
			$this->markTestSkipped( 'Version 1 makes a parser for every request, and its tests share one.' );
		}

		update_option( 'githuber_extensions', array( 'support_mardown_extra' => 'yes' ) );
		\Githuber\Markdown\Converter::reset();

		$markdown = "Rye needs time.[^a]\n\n[^a]: Two days.";
		$first    = (string) get_post_field( 'post_content', $this->markdown_post( $markdown ) );
		$second   = (string) get_post_field( 'post_content', $this->markdown_post( $markdown ) );

		$this->assertStringContainsString( '>1</a></sup>', $first );
		$this->assertSame( $first, $second );
	}

	public function test_markdown_is_converted_once_while_githuber_md_converts_rest_saves(): void {
		if ( '2' !== getenv( 'SITECHORUS_TEST_GITHUBER' ) ) {
			$this->markTestSkipped( 'Version 2 has this setting.' );
		}

		update_option( 'githuber_markdown', array( 'convert_rest_saves' => 'yes' ) );
		$saves = new \Githuber\Rest\Rest_Saves( new \Githuber\Settings() );
		$this->assertTrue( $saves->register() );
		$this->undo[] = static fn () => $saves->markdown_hooks()->unregister();
		$hooks        = $this->hooks();

		$this->assertNotSame( array(), $hooks );
		$post = $this->markdown_post( 'Some *text*.' );

		$this->assertSame( '<p>Some <em>text</em>.</p>', get_post_field( 'post_content', $post ) );
		$this->assertSame( 'Some *text*.', get_post_field( 'post_content_filtered', $post ) );
		$this->assertSame( $hooks, $this->hooks() );
	}

	public function test_what_other_plugins_do_during_a_save_changes_no_markdown(): void {
		$this->in_wp_admin();
		$other = $this->plain_post( 'Plain *stars*' );
		$post  = $this->markdown_post( 'Rye *bread*.' );
		$once  = false;
		$saves = static function ( mixed $data, mixed $given ) use ( $other, $post, &$once ): mixed {
			if ( ! $once && (int) ( $given['ID'] ?? 0 ) === $post ) {
				$once = true;

				foreach ( array( $post, $other ) as $id ) {
					wp_update_post(
						array(
							'ID'         => $id,
							'post_title' => 'Named by a plugin',
						)
					);
				}

				$data['post_content'] .= '<p>Footer</p>';
			}

			return $data;
		};
		add_filter( 'wp_insert_post_data', $saves, 5, 2 );

		( new FormatWriter() )->save( Actor::system(), $post, ContentFormat::Markdown, array( 'post_content_filtered' => 'Roggen*brot*.' ) );

		$this->assertTrue( $once );
		$this->assertSame( 'Roggen*brot*.', get_post_field( 'post_content_filtered', $post ) );
		$this->assertSame( '<p>Roggen<em>brot</em>.</p><p>Footer</p>', get_post_field( 'post_content', $post ) );
		$this->assertSame( 'Plain *stars*', get_post_field( 'post_content', $other ) );
		$this->assertSame( '', get_post_meta( $other, ContentFormat::MARKDOWN_META, true ) );
	}

	public function test_a_text_that_githuber_md_makes_nothing_of_is_not_saved(): void {
		$post = $this->markdown_post( 'Rye *bread*.' );

		try {
			( new FormatWriter() )->save( Actor::system(), $post, ContentFormat::Markdown, array( 'post_content_filtered' => '[plan]: https://bakery.example/plan' ) );
			$this->fail( 'The save was not refused.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_save_failed', $error->error_code );
		}

		$this->assertSame( 'Rye *bread*.', get_post_field( 'post_content_filtered', $post ) );
		$this->assertSame( '<p>Rye <em>bread</em>.</p>', get_post_field( 'post_content', $post ) );
	}

	public function test_html_the_author_may_not_publish_stays_away_as_githuber_md_has_it(): void {
		$post = $this->plain_post( '' );
		wp_update_post(
			array(
				'ID'          => $post,
				'post_author' => self::factory()->user->create( array( 'role' => 'author' ) ),
			)
		);
		$text = "Rye\n\n<iframe src=\"https://bakery.example/\"></iframe>";
		( new FormatWriter() )->save( Actor::system(), $post, ContentFormat::Markdown, array( 'post_content_filtered' => $text ) );

		$this->assertSame( $text, get_post_field( 'post_content_filtered', $post ) );
		$this->assertSame( '2' !== getenv( 'SITECHORUS_TEST_GITHUBER' ), str_contains( (string) get_post_field( 'post_content', $post ), '<iframe' ), 'Only version 2 filters for the author.' );
	}

	public function test_code_too_long_to_encode_stays_in_the_post(): void {
		$code     = str_repeat( "copy 'C:\\Users\\Anna\\bread.txt' 'D:\\'\n", 18000 );
		$markdown = "Intro\n\n```\n" . $code . "```\n\nEnd";

		$this->assertSame( 18000, substr_count( GithuberMarkdown::kept( $markdown ), 'bread.txt' ) );
	}

	public function test_a_revision_without_markdown_is_not_marked_as_markdown(): void {
		$post = $this->plain_post( 'Rye *bread*.' );
		update_post_meta( $post, ContentFormat::MARKDOWN_META, '1' );

		GithuberMarkdown::without(
			static fn () => wp_update_post(
				array(
					'ID'         => $post,
					'post_title' => 'Rye',
				)
			)
		);

		$revision = (int) wp_get_latest_revision_id_and_total_count( $post )['latest_id'];
		$this->assertSame( 'Rye *bread*.', get_post_field( 'post_content', $revision ) );
		$this->assertSame( '', get_post_meta( $revision, ContentFormat::MARKDOWN_META, true ), 'Githuber MD would restore an empty text.' );
	}

	public function test_a_save_that_another_plugin_makes_meanwhile_is_not_converted(): void {
		$other = $this->plain_post( 'Plain *stars*' );
		$again = static function ( int $id ) use ( $other, &$again ): void {
			remove_action( 'save_post', $again );

			foreach ( array( $id, $other ) as $saved ) {
				wp_update_post(
					array(
						'ID'         => $saved,
						'post_title' => 'Named by a plugin',
					)
				);
			}
		};

		$post = $this->plain_post( '' );
		update_post_meta( $post, ContentFormat::MARKDOWN_META, '1' );
		add_action( 'save_post', $again );
		( new FormatWriter() )->save( Actor::system(), $post, ContentFormat::Markdown, array( 'post_content_filtered' => 'Some *text*.' ) );

		$this->assertSame( 'Named by a plugin', get_post_field( 'post_title', $post ) );
		$this->assertSame( 'Some *text*.', get_post_field( 'post_content_filtered', $post ) );
		$this->assertSame( '<p>Some <em>text</em>.</p>', get_post_field( 'post_content', $post ) );
		$this->assertSame( 'Plain *stars*', get_post_field( 'post_content', $other ) );
	}

	/**
	 * Add Githuber MD's hooks as it does in wp-admin for a request that saves
	 * no post of its own.
	 */
	private function in_wp_admin(): void {
		$supported = post_type_supports( 'post', 'githuber_markdown' );
		add_post_type_support( 'post', 'githuber_markdown' );

		if ( '2' === getenv( 'SITECHORUS_TEST_GITHUBER' ) ) {
			$hooks = new \Githuber\Post\Markdown_Hooks( new \Githuber\Settings() );
			$hooks->register();
			$this->undo[] = static fn () => $hooks->unregister();
		} else {
			$controller = new \Githuber\Controller\Markdown();
			$controller->load_markdown( 'posting' );
			$this->undo[] = static fn () => $controller->unload_markdown( 'posting' );
		}

		if ( ! $supported ) {
			$this->undo[] = static fn () => remove_post_type_support( 'post', 'githuber_markdown' );
		}
	}

	/**
	 * Check the newest revision of a post.
	 *
	 * @param int    $post     Post.
	 * @param string $markdown Its Markdown.
	 * @param string $html     Its HTML.
	 */
	private function assert_latest_revision( int $post, string $markdown, string $html ): void {
		$revision = (int) wp_get_latest_revision_id_and_total_count( $post )['latest_id'];

		$this->assertGreaterThan( 0, $revision );
		$this->assertSame( $markdown, get_post_field( 'post_content_filtered', $revision ) );
		$this->assertSame( $html, get_post_field( 'post_content', $revision ) );
		$this->assertTrue( (bool) get_post_meta( $revision, ContentFormat::MARKDOWN_META, true ), 'Without the flag, Githuber MD restores the HTML as Markdown.' );
	}

	/**
	 * The names of the callbacks of a hook with a priority, in their order.
	 *
	 * @param string $hook     Hook.
	 * @param int    $priority Priority.
	 * @return list<string>
	 */
	private function order( string $hook, int $priority ): array {
		global $wp_filter;

		return array_map( 'strval', array_keys( $wp_filter[ $hook ]->callbacks[ $priority ] ?? array() ) );
	}

	/**
	 * The hooks that Githuber MD has on the save of a post.
	 *
	 * @return list<string>
	 */
	private function hooks(): array {
		global $wp_filter;

		$hooks = array();

		foreach ( array( 'content_save_pre', 'wp_insert_post_data', 'wp_insert_attachment_data', 'wp_insert_post' ) as $hook ) {
			foreach ( isset( $wp_filter[ $hook ] ) ? $wp_filter[ $hook ]->callbacks : array() as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'];

					if ( is_array( $function ) && is_object( $function[0] ) && str_starts_with( $function[0]::class, 'Githuber\\' ) ) {
						$hooks[] = implode( ' ', array( $hook, $priority, spl_object_id( $function[0] ), $function[1], $callback['accepted_args'] ) );
					}
				}
			}
		}

		return $hooks;
	}

	/**
	 * A post in English saved as it is, whatever hooks the request has.
	 *
	 * @param string $content Content.
	 * @return int
	 */
	private function plain_post( string $content ): int {
		return (int) GithuberMarkdown::without( static fn () => self::factory()->post->create( array( 'post_content' => $content ) ) );
	}

	/**
	 * A post in English with Markdown, saved through SiteChorus.
	 *
	 * @param string $markdown Markdown.
	 * @return int
	 */
	private function markdown_post( string $markdown ): int {
		$post = $this->plain_post( '' );

		update_post_meta( $post, ContentFormat::MARKDOWN_META, '1' );
		( new FormatWriter() )->save( Actor::system(), $post, ContentFormat::Markdown, array( 'post_content_filtered' => $markdown ) );

		return $post;
	}
}
