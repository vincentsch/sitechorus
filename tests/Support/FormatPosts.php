<?php
/**
 * Posts in each content format, edited the way WordPress saves them.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use SiteChorus\Content\PostCopier;
use SiteChorus\Security\Actor;
use SiteChorus\Sync\ContentFormat;
use SiteChorus\Sync\FormatWriter;
use SiteChorus\Sync\PostSegmenter;
use SiteChorus\Sync\SegmentedPost;
use WP_Post;

/**
 * Posts holding the format fixtures, edits saved through WordPress (so the
 * save hooks run), and copies.
 */
trait FormatPosts {

	/**
	 * A published post holding a fixture in its format.
	 *
	 * @param string $fixture Fixture file name.
	 * @param string $title   Title.
	 * @param string $type    Post type.
	 * @return int
	 */
	protected function format_post( string $fixture, string $title = 'Watering tomatoes', string $type = 'post' ): int {
		$format = SegmentFixtures::FILES[ $fixture ];
		$post   = self::factory()->post->create(
			array(
				'post_title'  => $title,
				'post_type'   => $type,
				'post_status' => 'publish',
			)
		);

		foreach ( $format->carried_meta() as $key ) {
			update_post_meta( $post, $key, ContentFormat::MARKDOWN_EDITOR_META === $key ? 'yes' : '1' );
		}

		$this->write( $post, SegmentFixtures::read( $fixture ) );

		return $post;
	}

	/**
	 * Save a post's text of record (and title) the way WordPress saves it.
	 *
	 * @param int         $post_id Post.
	 * @param string      $text    Text of record.
	 * @param string|null $title   New title.
	 */
	protected function write( int $post_id, string $text, ?string $title = null ): void {
		$post   = get_post( $post_id );
		$format = $this->segmented( $post_id )->format;
		$fields = array( $format->text_field() => $text );

		if ( null !== $title ) {
			$fields['post_title'] = $title;
		}

		( new FormatWriter() )->save( Actor::system(), $post_id, $format, $fields );
		$this->assertInstanceOf( WP_Post::class, $post );
	}

	/**
	 * Change a post's text of record with search and replace pairs.
	 *
	 * @param int                  $post_id      Post.
	 * @param array<string,string> $replacements Pairs.
	 * @param string|null          $title        New title.
	 */
	protected function edit( int $post_id, array $replacements, ?string $title = null ): void {
		$text = $this->segmented( $post_id )->content()->content;

		foreach ( $replacements as $search => $replace ) {
			$this->assertStringContainsString( $search, $text, 'The edit applies.' );
		}

		$this->write( $post_id, strtr( $text, $replacements ), $title );
	}

	/**
	 * A person edits parts of a post in WordPress.
	 *
	 * @param int                  $post_id Post.
	 * @param array<string,string> $texts   New texts by key.
	 */
	protected function edit_parts( int $post_id, array $texts ): void {
		$segmented = $this->segmented( $post_id );
		$changes   = $segmented->rebuild( $texts );

		( new FormatWriter() )->save( Actor::system(), $post_id, $segmented->format, $changes['fields'], $changes['meta'] );
	}

	/**
	 * A person deletes a unit of a post in WordPress.
	 *
	 * @param int    $post_id Post.
	 * @param string $unit    Unit key.
	 */
	protected function delete_unit( int $post_id, string $unit ): void {
		$segmented = $this->segmented( $post_id );

		$this->write( $post_id, $segmented->content()->edit()->remove( $unit )->apply() );
	}

	/**
	 * A post segmented as tracked (without its slug).
	 *
	 * @param int $post_id Post.
	 * @return SegmentedPost
	 */
	protected function segmented( int $post_id ): SegmentedPost {
		clean_post_cache( $post_id );

		return ( new PostSegmenter() )->segment( get_post( $post_id ), false );
	}

	/**
	 * Copy a post into an edition.
	 *
	 * @param int    $source  Source.
	 * @param string $edition Edition.
	 * @param string $status  Status.
	 * @return int
	 */
	protected function copy( int $source, string $edition = 'de', string $status = 'publish' ): int {
		return (int) ( new PostCopier() )->copy( Actor::system(), $source, $edition, $status )['post_id'];
	}
}
