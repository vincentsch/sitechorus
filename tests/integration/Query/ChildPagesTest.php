<?php
/**
 * Lists of child pages follow the request edition.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Query;

use SiteChorus\Tests\Integration\Seo\SearchEngineTestCase;
use WP_Query;

final class ChildPagesTest extends SearchEngineTestCase {

	/**
	 * Services pages by key.
	 *
	 * @var array<string,int>
	 */
	private array $pages = array();

	public function set_up(): void {
		parent::set_up();

		$this->pages['services']    = $this->child_page( 'en', 'Services', 'services' );
		$this->pages['leistungen']  = $this->child_page( 'de', 'Leistungen', 'leistungen' );
		$this->pages['design']      = $this->child_page( 'en', 'Design', 'design', $this->pages['services'] );
		$this->pages['gestaltung']  = $this->child_page( 'de', 'Gestaltung', 'gestaltung', $this->pages['leistungen'] );
		$this->pages['planting']    = $this->child_page( 'en', 'Planting', 'planting', $this->pages['services'] );
		$this->pages['bepflanzung'] = $this->child_page( 'de', 'Bepflanzung', 'bepflanzung', $this->pages['leistungen'] );
		$this->link( 'post', $this->pages['services'], $this->pages['leistungen'] );
		$this->link( 'post', $this->pages['design'], $this->pages['gestaltung'] );
		$this->link( 'post', $this->pages['planting'], $this->pages['bepflanzung'] );

		// A parent whose German version is still a draft, and one without any.
		$this->pages['events']    = $this->child_page( 'en', 'Events', 'events' );
		$this->pages['termine']   = $this->child_page( 'de', 'Termine', 'termine', 0, 'draft' );
		$this->pages['fairs']     = $this->child_page( 'en', 'Fairs', 'fairs', $this->pages['events'] );
		$this->pages['press']     = $this->child_page( 'en', 'Press', 'press' );
		$this->pages['press_kit'] = $this->child_page( 'en', 'Press kit', 'press-kit', $this->pages['press'] );
		$this->link( 'post', $this->pages['events'], $this->pages['termine'] );
	}

	public function test_wp_query_and_get_posts_list_the_children_of_the_german_version(): void {
		$this->visit( get_permalink( $this->pages['leistungen'] ) );

		$german = array( 'Bepflanzung', 'Gestaltung' );

		$this->assertSame( $german, self::titles( new WP_Query( self::children( array( 'post_parent' => $this->pages['services'] ) ) ) ) );
		$this->assertSame( $german, self::titles( get_posts( self::children( array( 'post_parent' => $this->pages['services'] ) ) ) ), 'get_posts() skips filters, but not pre_get_posts.' );
		$this->assertSame(
			$german,
			self::titles(
				get_posts(
					self::children(
						array(
							'post_parent'      => $this->pages['services'],
							'suppress_filters' => false,
						)
					)
				)
			),
			'The listing shortcodes of page builders query like this.'
		);
		$this->assertSame(
			array( 'Bepflanzung', 'Gestaltung', 'Team' ),
			self::titles( get_posts( self::children( array( 'post_parent__in' => array( $this->pages['services'], $this->ids['about'] ) ) ) ) )
		);
	}

	public function test_get_pages_with_a_parent_and_the_page_list_block_follow_the_language(): void {
		$this->visit( get_permalink( $this->pages['leistungen'] ) );

		$pages = get_pages(
			array(
				'parent'      => $this->pages['services'],
				'sort_column' => 'post_title',
			)
		);
		$this->assertSame( array( 'Bepflanzung', 'Gestaltung' ), self::titles( $pages ) );

		$list = do_blocks( '<!-- wp:page-list {"parentPageID":' . $this->pages['services'] . '} /-->' );
		$this->assertStringContainsString( '>Gestaltung<', $list );
		$this->assertStringContainsString( '>Bepflanzung<', $list );
		$this->assertStringNotContainsString( '>Design<', $list );
	}

	public function test_english_pages_and_german_parents_are_left_alone(): void {
		$this->visit( get_permalink( $this->pages['services'] ) );
		$this->assertSame( array( 'Design', 'Planting' ), self::titles( get_posts( self::children( array( 'post_parent' => $this->pages['services'] ) ) ) ), 'The main language is never mapped.' );
		$this->assertStringContainsString( '>Design<', do_blocks( '<!-- wp:page-list {"parentPageID":' . $this->pages['services'] . '} /-->' ) );

		$this->visit( get_permalink( $this->pages['leistungen'] ) );
		$this->assertSame( array( 'Bepflanzung', 'Gestaltung' ), self::titles( get_posts( self::children( array( 'post_parent' => $this->pages['leistungen'] ) ) ) ) );
	}

	public function test_queries_that_name_a_language_are_not_mapped(): void {
		$this->visit( get_permalink( $this->pages['leistungen'] ) );

		$this->assertSame(
			array( 'Design', 'Planting' ),
			self::titles(
				get_posts(
					self::children(
						array(
							'post_parent' => $this->pages['services'],
							'lang'        => 'en',
						)
					)
				)
			)
		);
		$this->assertSame(
			array( 'Design', 'Planting' ),
			self::titles(
				get_posts(
					self::children(
						array(
							'post_parent' => $this->pages['services'],
							'edition'     => 'en',
						)
					)
				)
			)
		);
		$this->assertSame(
			array( 'Design', 'Planting' ),
			self::titles(
				get_posts(
					self::children(
						array(
							'post_parent' => $this->pages['services'],
							'lang'        => '',
						)
					)
				)
			),
			'Every language means the parent asked for.'
		);
	}

	public function test_parents_without_a_published_german_version_are_left_alone(): void {
		$this->visit( get_permalink( $this->pages['leistungen'] ) );

		$this->assertSame( array( 'Fairs' ), self::titles( get_posts( self::children( array( 'post_parent' => $this->pages['events'] ) ) ) ), 'A German draft is no version visitors can see.' );
		$this->assertSame( array( 'Press kit' ), self::titles( get_posts( self::children( array( 'post_parent' => $this->pages['press'] ) ) ) ) );
		$this->assertSame(
			array( 'Press kit' ),
			self::titles(
				get_posts(
					self::children(
						array(
							'post_parent'      => $this->pages['press'],
							'suppress_filters' => false,
						)
					)
				)
			),
			'German shows English pages in place of missing ones, so the English child stands in.'
		);
	}

	public function test_the_admin_is_never_mapped(): void {
		$this->visit( get_permalink( $this->pages['leistungen'] ) );
		set_current_screen( 'edit-page' );

		try {
			$this->assertSame( array( 'Design', 'Planting' ), self::titles( get_posts( self::children( array( 'post_parent' => $this->pages['services'] ) ) ) ) );
			$this->assertStringContainsString( '>Design<', do_blocks( '<!-- wp:page-list {"parentPageID":' . $this->pages['services'] . '} /-->' ) );
		} finally {
			set_current_screen( 'front' );
		}
	}

	public function test_attachments_keep_the_post_they_belong_to(): void {
		$image = self::factory()->attachment->create_object(
			array(
				'file'           => 'design.jpg',
				'post_parent'    => $this->pages['design'],
				'post_mime_type' => 'image/jpeg',
				'post_title'     => 'Design sketch',
			)
		);
		$this->visit( get_permalink( $this->pages['gestaltung'] ) );

		$this->assertSame( array( $image ), array_keys( get_children( array( 'post_parent' => $this->pages['design'] ) ) ) );
	}

	/**
	 * Arguments of a query for child pages, sorted by title.
	 *
	 * @param array<string,mixed> $args Arguments.
	 * @return array<string,mixed>
	 */
	private static function children( array $args ): array {
		return $args + array(
			'post_type'   => 'page',
			'orderby'     => 'title',
			'order'       => 'ASC',
			'numberposts' => 20,
		);
	}

	/**
	 * Titles of the posts a query found.
	 *
	 * @param WP_Query|array<mixed> $found Query or posts.
	 * @return list<string>
	 */
	private static function titles( WP_Query|array $found ): array {
		$posts = $found instanceof WP_Query ? $found->posts : $found;

		return array_values( array_map( static fn ( $post ): string => get_post( $post )->post_title ?? '', $posts ) );
	}

	/**
	 * A page in an edition.
	 *
	 * @param string $edition Edition ID.
	 * @param string $title   Title.
	 * @param string $slug    Slug.
	 * @param int    $parent_id Parent page ID.
	 * @param string $status  Status.
	 * @return int
	 */
	private function child_page( string $edition, string $title, string $slug, int $parent_id = 0, string $status = 'publish' ): int {
		return $this->post_in(
			$edition,
			array(
				'post_type'   => 'page',
				'post_title'  => $title,
				'post_name'   => $slug,
				'post_parent' => $parent_id,
				'post_status' => $status,
			)
		);
	}
}
