<?php
/**
 * Templates, template parts, synced patterns and navigation menus per edition.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Content;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostCopier;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\Settings;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Sync\ContentFormat;
use SiteChorus\Sync\FormatDetector;
use SiteChorus\Sync\PostSegmenter;
use SiteChorus\Tests\Support\EditionsTestCase;
use WP_Post;

final class SiteBuildingContentTest extends EditionsTestCase {

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German' );
	}

	public function test_site_building_types_are_translatable_by_default_and_a_chosen_list_is_kept(): void {
		$types = ( new TranslatableTypes( null, Settings::defaults() ) )->post_types();

		foreach ( TranslatableTypes::SITE_BUILDING_POST_TYPES as $type ) {
			$this->assertContains( $type, $types );
		}
		$this->assertContains( 'post', $types );
		$this->assertContains( 'page', $types );

		$chosen = Settings::defaults()->with_translatable_post_types( array( 'post', 'page' ) );
		$this->assertSame( array( 'post', 'page' ), ( new TranslatableTypes( null, $chosen ) )->post_types() );

		// A site may choose them explicitly too.
		$result = ( new SettingsService() )->update( Actor::system(), array( 'translatable_post_types' => array( 'post', 'wp_template_part', 'wp_navigation' ) ) );
		$this->assertSame( array( 'post', 'wp_template_part', 'wp_navigation' ), $result['settings']['translated_now']['post_types'] );
		( new SettingsStore() )->save( Settings::defaults() );

		// Their theme and area are identifiers and never translatable.
		$this->assertNotContains( 'wp_theme', ( new TranslatableTypes( null, Settings::defaults()->with_translatable_taxonomies( array( 'category', 'wp_theme', 'wp_template_part_area' ) ) ) )->taxonomies() );
	}

	public function test_new_templates_join_the_main_edition(): void {
		$part = $this->template_part( 'header', 'Header' );

		$this->assertSame( 'en', $this->stored_edition( ObjectRef::post( $part ) ) );
		$this->assertSame( 'en', $this->index_row( ObjectRef::post( $part ) )['edition'] ?? null );
	}

	public function test_templates_have_no_slug_part_and_other_posts_keep_theirs(): void {
		$segmenter = new PostSegmenter();
		$part      = get_post( $this->template_part( 'header', 'Header' ) );
		$template  = get_post( $this->template( 'single', 'Single Posts' ) );
		$pattern   = get_post( $this->post_of( 'wp_block', 'Call to action', 'call-to-action' ) );
		$post      = get_post( self::factory()->post->create( array( 'post_title' => 'Harbour walk' ) ) );

		$this->assertInstanceOf( WP_Post::class, $part );
		$this->assertInstanceOf( WP_Post::class, $template );
		$this->assertInstanceOf( WP_Post::class, $pattern );
		$this->assertInstanceOf( WP_Post::class, $post );

		$this->assertNotContains( 'slug', $this->keys( $segmenter->segment( $part, true )->segments() ) );
		$this->assertNotContains( 'slug', $this->keys( $segmenter->segment( $template, true )->segments() ) );
		$this->assertContains( 'slug', $this->keys( $segmenter->segment( $pattern, true )->segments() ) );
		$this->assertContains( 'slug', $this->keys( $segmenter->segment( $post, true )->segments() ) );
		$this->assertContains( 'title', $this->keys( $segmenter->segment( $part, true )->segments() ) );
	}

	public function test_site_building_content_is_read_as_blocks_even_when_empty(): void {
		$detector = new FormatDetector();
		$part     = get_post( $this->template_part( 'header', 'Header' ) );
		$empty    = get_post( $this->template_part( 'footer', 'Footer', '' ) );
		$page     = get_post( self::factory()->post->create( array( 'post_type' => 'page' ) ) );

		$this->assertInstanceOf( WP_Post::class, $part );
		$this->assertInstanceOf( WP_Post::class, $empty );
		$this->assertInstanceOf( WP_Post::class, $page );
		$this->assertSame( ContentFormat::Blocks, $detector->detect( $part ) );
		$this->assertSame( ContentFormat::Blocks, $detector->detect( $empty ) );
		$this->assertSame( array( 'title' ), $this->keys( ( new PostSegmenter() )->segment( $empty, true )->segments() ), 'An empty part has only its title to translate.' );

		// Other posts keep the classic format when they have no blocks.
		$this->assertSame( ContentFormat::Html, $detector->detect( $page ) );
	}

	public function test_a_copy_keeps_the_slug_theme_and_area_whether_draft_or_published(): void {
		$part     = $this->template_part( 'header', 'Header' );
		$template = $this->template( 'single', 'Single Posts' );

		foreach ( array( 'draft', 'publish' ) as $status ) {
			wp_set_current_user( 0 );
			$copies = array(
				'part'     => (int) ( new PostCopier() )->copy( Actor::system(), $part, 'de', $status )['post_id'],
				'template' => (int) ( new PostCopier() )->copy( Actor::system(), $template, 'de', $status )['post_id'],
			);

			$this->assertSame( 'header', get_post_field( 'post_name', $copies['part'] ), "The {$status} part keeps its slug." );
			$this->assertSame( 'single', get_post_field( 'post_name', $copies['template'] ), "The {$status} template keeps its slug." );
			$this->assertSame( array( get_stylesheet() ), wp_get_object_terms( $copies['part'], 'wp_theme', array( 'fields' => 'names' ) ) );
			$this->assertSame( array( get_stylesheet() ), wp_get_object_terms( $copies['template'], 'wp_theme', array( 'fields' => 'names' ) ) );
			$this->assertSame( array( 'header' ), wp_get_object_terms( $copies['part'], 'wp_template_part_area', array( 'fields' => 'names' ) ) );
			$this->assertSame( 'de', $this->stored_edition( ObjectRef::post( $copies['part'] ) ) );

			// The originals keep theirs.
			$this->assertSame( 'header', get_post_field( 'post_name', $part ) );
			$this->assertSame( 'single', get_post_field( 'post_name', $template ) );

			wp_delete_post( $copies['part'], true );
			wp_delete_post( $copies['template'], true );
		}//end foreach
	}

	public function test_a_published_copy_keeps_its_slug_when_saved_again_and_a_second_one_in_the_edition_does_not(): void {
		$part = $this->template_part( 'header', 'Header' );
		$copy = (int) ( new PostCopier() )->copy( Actor::system(), $part, 'de', 'publish' )['post_id'];

		wp_update_post(
			array(
				'ID'         => $copy,
				'post_title' => 'Kopfbereich',
			)
		);
		$this->assertSame( 'header', get_post_field( 'post_name', $copy ) );

		// Within one edition and theme, WordPress's rule stays: slugs are unique.
		$other = $this->template_part( 'header-de', 'Other', '<!-- wp:paragraph --><p>Other</p><!-- /wp:paragraph -->' );
		( new \SiteChorus\Content\EditionAssignments() )->assign( Actor::system(), ObjectRef::post( $other ), 'de' );
		wp_update_post(
			array(
				'ID'        => $other,
				'post_name' => 'header',
			)
		);
		$this->assertSame( 'header-2', get_post_field( 'post_name', $other ) );
	}

	public function test_a_translator_without_term_rights_still_copies_the_theme_and_area(): void {
		$part = $this->template_part( 'header', 'Header' );
		$user = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$role = get_user_by( 'id', $user );
		$this->assertInstanceOf( \WP_User::class, $role );
		$role->add_cap( 'edit_theme_options' );
		$role->add_cap( 'sitechorus_translate' );
		$this->assertFalse( user_can( $user, get_taxonomy( 'wp_theme' )->cap->assign_terms ), 'The translator may not assign theme terms.' );

		wp_set_current_user( $user );
		$copy = (int) ( new PostCopier() )->copy( Actor::user( $user ), $part, 'de', 'publish' )['post_id'];
		wp_set_current_user( 0 );

		$this->assertSame( 'header', get_post_field( 'post_name', $copy ) );
		$this->assertSame( array( get_stylesheet() ), wp_get_object_terms( $copy, 'wp_theme', array( 'fields' => 'names' ) ) );
		$this->assertSame( array( 'header' ), wp_get_object_terms( $copy, 'wp_template_part_area', array( 'fields' => 'names' ) ) );
	}

	/**
	 * A template part of the active theme.
	 *
	 * @param string $slug    Slug.
	 * @param string $title   Title.
	 * @param string $content Content.
	 * @return int
	 */
	private function template_part( string $slug, string $title, string $content = "<!-- wp:paragraph -->\n<p>Welcome to the harbour.</p>\n<!-- /wp:paragraph -->" ): int {
		$id = $this->post_of( 'wp_template_part', $title, $slug, $content );
		wp_set_object_terms( $id, array( 'header' ), 'wp_template_part_area' );

		return $id;
	}

	/**
	 * A template of the active theme.
	 *
	 * @param string $slug  Slug.
	 * @param string $title Title.
	 * @return int
	 */
	private function template( string $slug, string $title ): int {
		return $this->post_of( 'wp_template', $title, $slug, '<!-- wp:template-part {"slug":"header"} /-->' . "\n" . '<!-- wp:post-content /-->' );
	}

	/**
	 * A published post of a site-building type, with the active theme when it is a template.
	 *
	 * @param string $type    Post type.
	 * @param string $title   Title.
	 * @param string $slug    Slug.
	 * @param string $content Content.
	 * @return int
	 */
	private function post_of( string $type, string $title, string $slug, string $content = "<!-- wp:paragraph -->\n<p>Read on.</p>\n<!-- /wp:paragraph -->" ): int {
		$id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => $type,
					'post_title'   => $title,
					'post_name'    => $slug,
					'post_status'  => 'publish',
					'post_content' => $content,
				)
			),
			true
		);
		$this->assertIsInt( $id );

		if ( TranslatableTypes::has_fixed_slug( $type ) ) {
			wp_set_object_terms( $id, array( get_stylesheet() ), 'wp_theme' );
		}

		return $id;
	}

	/**
	 * Keys of segments.
	 *
	 * @param list<\SiteChorus\Sync\Segment> $segments Segments.
	 * @return list<string>
	 */
	private function keys( array $segments ): array {
		return array_map( static fn ( $segment ): string => $segment->key, $segments );
	}
}
