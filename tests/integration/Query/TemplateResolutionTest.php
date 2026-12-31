<?php
/**
 * Templates and template parts per language.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Query;

use SiteChorus\Content\PostCopier;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\RequestsTestCase;
use WP_Block_Template;

final class TemplateResolutionTest extends RequestsTestCase {

	private const THEME = 'twentytwentyfive';

	private int $header;

	public function set_up(): void {
		parent::set_up();
		switch_theme( self::THEME );
		$this->add_german();

		$this->header = $this->part_in( 'en', 'header', '<!-- wp:paragraph --><p>English header</p><!-- /wp:paragraph -->' );
	}

	public function tear_down(): void {
		switch_theme( WP_DEFAULT_THEME );

		parent::tear_down();
	}

	/**
	 * A template part of the theme in an edition.
	 *
	 * @param string              $edition Edition.
	 * @param string              $slug    Slug.
	 * @param string              $content Content.
	 * @param array<string,mixed> $args    More fields.
	 */
	private function part_in( string $edition, string $slug, string $content, array $args = array() ): int {
		$id = EditionContext::creating_in(
			$edition,
			fn (): int => self::factory()->post->create(
				$args + array(
					'post_type'    => 'wp_template_part',
					'post_status'  => 'publish',
					'post_name'    => $slug,
					'post_title'   => ucfirst( $slug ),
					'post_content' => $content,
				)
			)
		);
		wp_set_object_terms( $id, self::THEME, 'wp_theme' );
		wp_set_object_terms( $id, 'header', 'wp_template_part_area' );

		return $id;
	}

	/**
	 * The header as WordPress finds it, through each of its lookups.
	 *
	 * @return array{block:string,template:string,templates:list<string>}
	 */
	private function header(): array {
		$template  = get_block_template( self::THEME . '//header', 'wp_template_part' );
		$templates = get_block_templates( array( 'slug__in' => array( 'header', 'footer' ) ), 'wp_template_part' );
		$headers   = array_values( array_filter( $templates, static fn ( WP_Block_Template $part ): bool => 'header' === $part->slug ) );

		return array(
			'block'     => do_blocks( '<!-- wp:template-part {"slug":"header","theme":"' . self::THEME . '"} /-->' ),
			'template'  => $template instanceof WP_Block_Template ? (string) $template->content : '',
			'templates' => array_map( static fn ( WP_Block_Template $part ): string => (string) $part->source . ':' . (string) $part->content, $headers ),
		);
	}

	public function test_a_translated_header_replaces_the_main_one(): void {
		$german = $this->part_in( 'de', 'header', '<!-- wp:paragraph --><p>Deutsche Kopfzeile</p><!-- /wp:paragraph -->' );
		$this->link( 'post', $this->header, $german );
		$this->assertSame( 'header', get_post_field( 'post_name', $german ) );

		$this->visit( 'http://example.org/de/' );
		$header = $this->header();
		$this->assertStringContainsString( 'Deutsche Kopfzeile', $header['block'] );
		$this->assertStringContainsString( 'Deutsche Kopfzeile', $header['template'] );
		$this->assertCount( 1, $header['templates'] );
		$this->assertStringContainsString( 'custom:', $header['templates'][0] );
		$this->assertStringContainsString( 'Deutsche Kopfzeile', $header['templates'][0] );

		$this->visit( 'http://example.org/' );
		$this->assertStringContainsString( 'English header', $this->header()['block'] );
	}

	public function test_a_missing_or_removed_translation_shows_the_main_header_not_the_theme_file(): void {
		$this->visit( 'http://example.org/de/' );
		$header = $this->header();
		$this->assertStringContainsString( 'English header', $header['block'] );
		$this->assertStringContainsString( 'English header', $header['template'] );
		$this->assertSame( array( 'custom:<!-- wp:paragraph --><p>English header</p><!-- /wp:paragraph -->' ), $header['templates'] );

		$german = $this->part_in( 'de', 'header', '<!-- wp:paragraph --><p>Deutsche Kopfzeile</p><!-- /wp:paragraph -->' );
		$this->link( 'post', $this->header, $german );
		wp_trash_post( $german );

		$this->visit( 'http://example.org/de/' );
		$this->assertStringContainsString( 'English header', $this->header()['block'] );
		$this->assertStringContainsString( 'English header', $this->header()['template'] );

		wp_delete_post( $german, true );

		$this->visit( 'http://example.org/de/' );
		$this->assertStringContainsString( 'English header', $this->header()['block'] );
	}

	public function test_a_copied_template_shows_on_pages_of_its_edition(): void {
		$this->use_permalinks( '/%postname%/' );
		$single = EditionContext::creating_in(
			'en',
			fn (): int => self::factory()->post->create(
				array(
					'post_type'    => 'wp_template',
					'post_status'  => 'publish',
					'post_name'    => 'single',
					'post_title'   => 'Single Posts',
					'post_content' => '<!-- wp:paragraph --><p>English single</p><!-- /wp:paragraph -->',
				)
			)
		);
		wp_set_object_terms( $single, self::THEME, 'wp_theme' );

		$german = (int) ( new PostCopier() )->copy( Actor::system(), $single, 'de', 'publish' )['post_id'];
		wp_update_post(
			array(
				'ID'           => $german,
				'post_content' => '<!-- wp:paragraph --><p>Deutsche Vorlage</p><!-- /wp:paragraph -->',
			)
		);
		$this->assertSame( 'single', get_post_field( 'post_name', $german ) );

		$this->post_in( 'en', array( 'post_title' => 'Tomatoes' ) );
		$this->post_in( 'de', array( 'post_title' => 'Tomaten' ) );
		$template = static function (): string {
			$found = resolve_block_template( 'single', array( 'single-post-' . get_queried_object()->post_name, 'single' ), '' );

			return $found instanceof WP_Block_Template ? (string) $found->content : '';
		};

		$this->visit( 'http://example.org/de/tomaten/' );
		$this->assertTrue( is_single() );
		$this->assertStringContainsString( 'Deutsche Vorlage', $template() );

		$this->visit( 'http://example.org/tomatoes/' );
		$this->assertStringContainsString( 'English single', $template() );

		wp_trash_post( $german );

		$this->visit( 'http://example.org/de/tomaten/' );
		$this->assertStringContainsString( 'English single', $template(), 'The main template, not the theme file.' );
	}

	public function test_unlinked_parts_with_the_same_slug_give_one_header_preferring_the_edition(): void {
		$this->part_in( 'de', 'header', '<!-- wp:paragraph --><p>Deutsche Kopfzeile</p><!-- /wp:paragraph -->' );

		$this->visit( 'http://example.org/de/' );
		$header = $this->header();
		$this->assertStringContainsString( 'Deutsche Kopfzeile', $header['block'] );
		$this->assertStringContainsString( 'Deutsche Kopfzeile', $header['template'] );
		$this->assertCount( 1, $header['templates'] );
	}

	public function test_template_lookups_outside_an_edition_find_the_main_template_once(): void {
		$german = $this->part_in( 'de', 'header', '<!-- wp:paragraph --><p>Deutsche Kopfzeile</p><!-- /wp:paragraph -->' );
		$this->link( 'post', $this->header, $german );
		set_current_screen( 'site-editor' );

		try {
			$header = $this->header();
			$this->assertStringContainsString( 'English header', $header['template'] );
			$this->assertCount( 1, $header['templates'] );
			$this->assertStringContainsString( 'English header', $header['templates'][0] );
		} finally {
			set_current_screen( 'front' );
		}
	}

	public function test_block_themes_render_the_fallback_notice_through_the_post_content_block(): void {
		$this->add_edition( 'fr', 'French', true, array( 'content_policy' => 'fallback' ) );
		$home = $this->post_in(
			'en',
			array(
				'post_type'    => 'page',
				'post_title'   => 'Home',
				'post_content' => '<!-- wp:paragraph --><p>Welcome</p><!-- /wp:paragraph -->',
			)
		);
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $home );

		$this->visit( 'http://example.org/fr/' );
		$this->assertSame( $home, get_queried_object_id() );
		the_post();
		$html                             = do_blocks( '<!-- wp:post-content /-->' );
		$GLOBALS['wp_query']->in_the_loop = false;
		wp_reset_postdata();

		$this->assertStringContainsString( '<p class="sitechorus-fallback-notice" lang="fr" dir="ltr">', $html );
		$this->assertStringContainsString( '<div class="sitechorus-fallback-content" lang="en" dir="ltr">', $html );
		$this->assertStringContainsString( 'Welcome', $html );
	}
}
