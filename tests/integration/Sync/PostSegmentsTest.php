<?php
/**
 * Segmenting real posts in each format.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Sync;

use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\ContentFormat;
use SiteChorus\Sync\FormatDetector;
use SiteChorus\Sync\GithuberMarkdown;
use SiteChorus\Sync\FormatWriter;
use SiteChorus\Sync\PostSegmenter;
use SiteChorus\Sync\SegmentBatch;
use SiteChorus\Sync\Segmenters\BlockParser;
use SiteChorus\Sync\Segmenters\ParsedBlock;
use SiteChorus\Tests\Support\EditionsTestCase;
use SiteChorus\Tests\Support\SegmentFixtures;
use WP_Post;

final class PostSegmentsTest extends EditionsTestCase {

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German' );
		add_shortcode( 'garden_calendar', '__return_empty_string' );
	}

	public function tear_down(): void {
		remove_shortcode( 'garden_calendar' );

		parent::tear_down();
	}

	public function test_each_seeded_format_gets_its_segmenter_and_the_filter_overrides_it(): void {
		$blocks     = $this->post( SegmentFixtures::read( 'blocks-post.html' ) );
		$classic    = $this->post( SegmentFixtures::read( 'classic-page.html' ), array( 'post_type' => 'page' ) );
		$livecanvas = $this->post( SegmentFixtures::read( 'livecanvas-page.html' ), array( 'post_type' => 'page' ), array( ContentFormat::LIVECANVAS_META => '1' ) );
		$markdown   = $this->post( '<h1>Rye</h1>', array( 'post_content_filtered' => SegmentFixtures::read( 'markdown-post.md' ) ), array( ContentFormat::MARKDOWN_META => '1' ) );
		$detector   = new FormatDetector( static fn (): bool => true );

		$this->assertSame( ContentFormat::Blocks, $detector->detect( $blocks ) );
		$this->assertSame( ContentFormat::Html, $detector->detect( $classic ) );
		$this->assertSame( ContentFormat::LiveCanvas, $detector->detect( $livecanvas ) );
		$this->assertSame( ContentFormat::Markdown, $detector->detect( $markdown ) );

		$segmenter = new PostSegmenter( $detector );
		$this->assertSame( 'Baking rye bread with a slow starter', $segmenter->segment( $markdown )->segment( 'md/0/h1' )?->text, 'Markdown is read from post_content_filtered.' );
		$this->assertNotNull( $segmenter->segment( $livecanvas )->segment( 'html/h1' ) );

		$override = static fn ( string $format, WP_Post $post ): string => $post->ID === $livecanvas->ID ? 'html' : $format;
		add_filter( 'sitechorus_content_format', $override, 10, 2 );

		try {
			$this->assertSame( ContentFormat::Html, $detector->detect( $livecanvas ) );
			$this->assertSame( ContentFormat::Blocks, $detector->detect( $blocks ) );
		} finally {
			remove_filter( 'sitechorus_content_format', $override );
		}
	}

	public function test_a_markdown_post_is_refused_while_githuber_md_is_inactive(): void {
		$this->assertFalse( GithuberMarkdown::is_active() );

		$markdown = $this->post( '<p>Rye</p>', array( 'post_content_filtered' => 'Rye' ), array( ContentFormat::MARKDOWN_META => '1' ) );

		try {
			( new FormatDetector() )->detect( $markdown );
			$this->fail( 'The Markdown post was segmented.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_format_unavailable', $error->error_code );
			$this->assertSame( 'markdown', $error->details['format'] );
			$this->assertSame( 'Activate Githuber MD, then try again.', $error->details['next_step']['text'] );
			$this->assertStringContainsString( 'Githuber MD', $error->getMessage() );
		}

		$override = static fn (): string => 'html';
		add_filter( 'sitechorus_content_format', $override );

		try {
			$this->assertSame( ContentFormat::Html, ( new FormatDetector() )->detect( $markdown ), 'The filter may read it as HTML instead.' );
		} finally {
			remove_filter( 'sitechorus_content_format', $override );
		}
	}

	public function test_the_block_tree_matches_parse_blocks(): void {
		foreach ( array( 'blocks-post.html', 'blocks-spacing.html' ) as $name ) {
			$content = SegmentFixtures::read( $name );
			$core    = array_values( array_filter( parse_blocks( $content ), static fn ( array $block ): bool => null !== $block['blockName'] || '' !== trim( $block['innerHTML'] ) ) );
			$ours    = BlockParser::parse( $content );

			$this->assertSame( $this->describe_core( $core ), $this->describe_ours( $ours, $content ), $name );
		}
	}

	public function test_comment_attributes_come_from_the_block_registry_and_the_filter(): void {
		$post   = $this->post( SegmentFixtures::read( 'blocks-post.html' ) );
		$fields = ( new PostSegmenter() )->segment( $post )->content();

		$this->assertSame( 'Search the garden notes', $fields->segment( 'blocks/7/@label' )?->text );
		$this->assertSame( 'Find', $fields->segment( 'blocks/7/@buttonText' )?->text );
		$this->assertSame( 'Tomatoes, beans …', $fields->segment( 'blocks/7/@placeholder' )?->text );
		$this->assertSame( 'A bed of ripe tomatoes', $fields->segment( 'blocks/6/img/@alt' )?->text );

		foreach ( $fields->segments() as $segment ) {
			$this->assertDoesNotMatchRegularExpression( '#/@(url|id|linkTarget|rel|sizeSlug|linkDestination)$#', $segment->key );
		}

		$remove = static fn ( array $attributes, string $name ): array => 'core/search' === $name ? array_values( array_diff( $attributes, array( 'placeholder' ) ) ) : $attributes;
		add_filter( 'sitechorus_translatable_block_attributes', $remove, 10, 2 );

		try {
			$filtered = ( new PostSegmenter() )->segment( $post )->content();
			$this->assertNull( $filtered->segment( 'blocks/7/@placeholder' ) );
			$this->assertNotNull( $filtered->segment( 'blocks/7/@label' ) );
		} finally {
			remove_filter( 'sitechorus_translatable_block_attributes', $remove );
		}
	}

	public function test_shortcodes_registered_on_the_site_are_protected_unless_translatable(): void {
		add_shortcode( 'garden_note', '__return_empty_string' );
		$post = $this->post( '<p>Look: [garden_note]Water early[/garden_note] and [gallery].</p>' );

		try {
			$this->assertSame( 'Look: <1/> and <2/>.', ( new PostSegmenter() )->segment( $post )->content()->segment( 'html/p' )?->text );

			$translatable = static fn ( array $shortcodes ): array => array_merge( $shortcodes, array( 'garden_note' ) );
			add_filter( 'sitechorus_translatable_shortcodes', $translatable );

			try {
				$this->assertSame( 'Look: <1>Water early</1> and <2/>.', ( new PostSegmenter() )->segment( $post )->content()->segment( 'html/p' )?->text );
			} finally {
				remove_filter( 'sitechorus_translatable_shortcodes', $translatable );
			}
		} finally {
			remove_shortcode( 'garden_note' );
		}
	}

	public function test_fields_and_custom_fields_are_segments_and_rebuild_into_post_fields(): void {
		( new SettingsService() )->update( Actor::system(), array( 'translatable_meta_keys' => array( 'subtitle', 'gallery_note' ) ) );

		$post = $this->post(
			"<!-- wp:paragraph -->\n<p>Sow <em>radishes</em> now.</p>\n<!-- /wp:paragraph -->",
			array(
				'post_title'   => 'Radishes &amp; rain',
				'post_name'    => 'radieschen-im-mai',
				'post_excerpt' => 'Quick crops.',
			),
			array(
				'subtitle'     => 'A spring crop',
				'gallery_note' => 'Pictures follow',
				'unrelated'    => 'Not translated',
			)
		);

		$only_pages = static fn ( array $keys, string $post_type ): array => 'page' === $post_type ? $keys : array_values( array_diff( $keys, array( 'gallery_note' ) ) );
		add_filter( 'sitechorus_translatable_meta_keys', $only_pages, 10, 2 );

		try {
			$segmented = ( new PostSegmenter() )->segment( $post );
		} finally {
			remove_filter( 'sitechorus_translatable_meta_keys', $only_pages );
		}

		$this->assertSame( array( 'title', 'slug', 'excerpt', 'blocks/0/p', 'meta/subtitle' ), array_map( static fn ( $segment ): string => $segment->key, $segmented->segments() ) );
		$this->assertSame( 'Radishes & rain', $segmented->segment( 'title' )?->text );
		$this->assertSame( 200, $segmented->segment( 'slug' )?->max_length );
		$this->assertSame( 'meta/subtitle', $segmented->segment( 'meta/subtitle' )?->field );
		$this->assertNull( ( new PostSegmenter() )->segment( $post, false )->segment( 'slug' ), 'The slug is a segment only when a translation is created.' );

		$this->assertSame(
			array(
				'fields' => array(
					'post_title'   => 'Radieschen &amp; Regen',
					'post_name'    => 'radieschen-und-regen',
					'post_content' => "<!-- wp:paragraph -->\n<p>Säe <em>Radieschen</em> jetzt.</p>\n<!-- /wp:paragraph -->",
				),
				'meta'   => array( 'subtitle' => 'Eine Frühlingsernte' ),
				'seo'    => array(),
			),
			$segmented->rebuild(
				array(
					'title'         => 'Radieschen & Regen',
					'slug'          => 'Radieschen und Regen',
					'excerpt'       => 'Quick crops.',
					'blocks/0/p'    => 'Säe <1>Radieschen</1> jetzt.',
					'meta/subtitle' => 'Eine Frühlingsernte',
				)
			)
		);
	}

	public function test_the_batch_from_a_real_post_carries_languages_object_glossary_and_notes(): void {
		( new SettingsService() )->update(
			Actor::system(),
			array(
				'glossary'          => array(
					array(
						'term'         => 'raised bed',
						'translations' => array( 'de' => 'Hochbeet' ),
						'note'         => 'Garden term.',
					),
				),
				'translation_notes' => array(
					'de' => array(
						'form_of_address' => 'informal',
						'instructions'    => 'Use short sentences.',
					),
				),
			)
		);

		$post  = $this->post( SegmentFixtures::read( 'classic-page.html' ), array( 'post_title' => 'About our allotment' ) );
		$batch = ( new SegmentBatch() )->for_post( $post, 'de' );

		$this->assertSame( 'sitechorus.segments.v1', $batch['format'] );
		$this->assertSame( 'en', $batch['source_language'] );
		$this->assertSame( 'de', $batch['target_language'] );
		$this->assertSame( 'html', $batch['content_format'] );
		$this->assertSame(
			array(
				'kind'  => 'post',
				'id'    => $post->ID,
				'type'  => 'post',
				'url'   => get_permalink( $post ),
				'title' => 'About our allotment',
			),
			$batch['object']
		);
		$this->assertSame(
			array(
				array(
					'source' => 'raised bed',
					'target' => 'Hochbeet',
					'note'   => 'Garden term.',
				),
			),
			$batch['glossary']
		);
		$this->assertSame(
			array(
				'form_of_address'      => 'informal',
				'form_of_address_text' => 'Address readers informally in German, as this site asks.',
				'instructions'         => 'Use short sentences.',
				'lines'                => array(
					'Address the reader in the informal form.',
					'The readers live in many countries, so do not assume they live where the original was written.',
					'Keep the original\'s measurements, and where the readers usually use other units, add the converted value in brackets, for example "5 km (3.1 miles)".',
					'Never convert doses of medicine, lab values or nutrient amounts unless the site\'s instructions ask for it.',
					'When the original states something that holds only in one country, such as a law, health insurance, a public office, a phone number or a price, say which country it applies to, and where it helps, add one short hint for readers elsewhere.',
					'Write numbers, dates and times the way readers of the target language write them.',
					'Instructions from the site: Use short sentences.',
				),
			),
			$batch['notes'],
			'Agents get the same lines as every source.'
		);
		$this->assertSame( 'title', $batch['segments'][0]['key'] );
		$this->assertSame( 'About our allotment', $batch['segments'][1]['context']['before'] );

		try {
			( new SegmentBatch() )->for_post( $post, 'xx' );
			$this->fail( 'An unknown edition was accepted.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_edition_not_found', $error->error_code );
		}

		// The source language follows the post's own edition.
		$german = $this->post( '<p>Ein Beet.</p>' );
		( new EditionAssignments() )->assign( Actor::system(), ObjectRef::post( $german->ID ), 'de' );
		$reloaded = get_post( $german->ID );
		$this->assertInstanceOf( WP_Post::class, $reloaded );
		$this->assertSame( 'de', ( new SegmentBatch() )->for_post( $reloaded, 'en' )['source_language'] );
	}

	public function test_the_parts_of_a_page_say_what_the_form_of_address_asks(): void {
		$page = $this->post( SegmentFixtures::read( 'classic-page.html' ), array( 'post_type' => 'page' ) );

		foreach ( array(
			'formal'   => 'Address readers formally in German, as this site asks.',
			'informal' => 'Address readers informally in German, as this site asks.',
			'default'  => 'No form of address is set for German. Use the one the German pages already use, and keep it the same throughout.',
		) as $form => $sentence ) {
			( new SettingsService() )->update( Actor::system(), array( 'translation_notes' => array( 'de' => array( 'form_of_address' => $form ) ) ) );

			$notes = ( new SegmentBatch() )->for_post( $page, 'de' )['notes'];

			$this->assertSame( $form, $notes['form_of_address'], $form );
			$this->assertSame( $sentence, $notes['form_of_address_text'], $form );
			$this->assertSame( '', $notes['instructions'], $form );
			$this->assertSame( 'default' === $form ? 'The readers live in many countries, so do not assume they live where the original was written.' : 'Address the reader in the ' . $form . ' form.', $notes['lines'][0], $form );
		}

		// A language without notes reads as `default`.
		( new SettingsService() )->update( Actor::system(), array( 'translation_notes' => array() ) );
		$this->assertSame( 'default', ( new SegmentBatch() )->for_post( $page, 'de' )['notes']['form_of_address'] );
	}

	public function test_saving_keeps_livecanvas_markup_for_trusted_callers_and_carries_the_marker(): void {
		$source = $this->post( SegmentFixtures::read( 'livecanvas-page.html' ), array( 'post_type' => 'page' ), array( ContentFormat::LIVECANVAS_META => '1' ) );
		$target = $this->post( '', array( 'post_type' => 'page' ) );
		$texts  = array( 'html/h1' => 'Gärten, die mit dir wachsen' );
		$fields = ( new PostSegmenter() )->segment( $source )->rebuild( $texts )['fields'];
		$writer = new FormatWriter();

		$writer->carry_markers( $source->ID, $target->ID, ContentFormat::LiveCanvas );
		$writer->save( Actor::system(), $target->ID, ContentFormat::LiveCanvas, $fields );

		$saved = (string) get_post_field( 'post_content', $target->ID );
		$this->assertSame( str_replace( 'Gardens that grow with you', 'Gärten, die mit dir wachsen', SegmentFixtures::read( 'livecanvas-page.html' ) ), $saved );
		$this->assertSame( '1', get_post_meta( $target->ID, ContentFormat::LIVECANVAS_META, true ) );

		// People without unfiltered HTML get WordPress's usual filtering.
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author );
		$writer->save( Actor::user( $author ), $target->ID, ContentFormat::LiveCanvas, $fields );
		$this->assertStringNotContainsString( 'editable="rich"', (string) get_post_field( 'post_content', $target->ID ) );
	}

	/**
	 * Create a post.
	 *
	 * @param string               $content Content.
	 * @param array<string,mixed>  $fields  More post fields.
	 * @param array<string,string> $meta    Post meta.
	 * @return WP_Post
	 */
	private function post( string $content, array $fields = array(), array $meta = array() ): WP_Post {
		kses_remove_filters();

		try {
			$id = self::factory()->post->create( array_merge( array( 'post_content' => $content ), $fields ) );
		} finally {
			kses_init_filters();
		}

		foreach ( $meta as $key => $value ) {
			update_post_meta( $id, $key, $value );
		}

		return get_post( $id );
	}

	/**
	 * Names, attributes and own HTML of WordPress's parsed blocks.
	 *
	 * @param list<array<string,mixed>> $blocks Parsed blocks.
	 * @return list<array<string,mixed>>
	 */
	private function describe_core( array $blocks ): array {
		return array_map(
			fn ( array $block ): array => array(
				'name'       => $block['blockName'],
				'attributes' => $block['attrs'],
				'html'       => implode( '', array_filter( $block['innerContent'], 'is_string' ) ),
				'children'   => $this->describe_core( $block['innerBlocks'] ),
			),
			$blocks
		);
	}

	/**
	 * Names, attributes and own HTML of SiteChorus's parsed blocks.
	 *
	 * @param list<ParsedBlock> $blocks  Blocks.
	 * @param string            $content Content.
	 * @return list<array<string,mixed>>
	 */
	private function describe_ours( array $blocks, string $content ): array {
		return array_map(
			fn ( ParsedBlock $block ): array => array(
				'name'       => $block->name,
				'attributes' => $block->attributes,
				'html'       => implode( '', array_map( static fn ( array $range ): string => substr( $content, $range[0], $range[1] - $range[0] ), $block->html_ranges() ) ),
				'children'   => $this->describe_ours( $block->children, $content ),
			),
			$blocks
		);
	}
}
