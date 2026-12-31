<?php
/**
 * A post cut into segments.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

use InvalidArgumentException;
use SiteChorus\Seo\Integrations\SeoPlugins;

/**
 * One snapshot of a post as segments: the field segments (`title`, `slug`,
 * `excerpt`, `meta/<key>`) and the content's segments and units, in that
 * order. Rebuilding returns the changed field values; nothing is saved here.
 */
final class SegmentedPost {

	/**
	 * Field names by segment key.
	 *
	 * @var array<string,string>
	 */
	private array $owners = array();

	/**
	 * Create a snapshot.
	 *
	 * @param int                            $post_id Post ID.
	 * @param ContentFormat                  $format  Content format.
	 * @param array<string,SegmentedContent> $fields  Segmented values by field: `title`, `slug`, `excerpt`, `content` and `meta/<key>`.
	 */
	public function __construct(
		public readonly int $post_id,
		public readonly ContentFormat $format,
		private readonly array $fields
	) {
		foreach ( $fields as $field => $content ) {
			foreach ( $content->segments() as $segment ) {
				$this->owners[ $segment->key ] = $field;
			}
		}
	}

	/**
	 * Every segment, fields first, then the content in document order, then custom fields.
	 *
	 * @return list<Segment>
	 */
	public function segments(): array {
		$segments = array();

		foreach ( $this->fields as $content ) {
			$segments = array_merge( $segments, $content->segments() );
		}

		return $segments;
	}

	/**
	 * A segment by key.
	 *
	 * @param string $key Segment key.
	 * @return Segment|null
	 */
	public function segment( string $key ): ?Segment {
		$field = $this->owners[ $key ] ?? null;

		return null === $field ? null : $this->fields[ $field ]->segment( $key );
	}

	/**
	 * The segmented content (the format's text of record).
	 *
	 * @return SegmentedContent
	 */
	public function content(): SegmentedContent {
		return $this->fields['content'] ?? new SegmentedContent( '' );
	}

	/**
	 * A segmented field value.
	 *
	 * @param string $field `title`, `slug`, `excerpt`, `content` or `meta/<key>`.
	 * @return SegmentedContent|null
	 */
	public function field( string $field ): ?SegmentedContent {
		return $this->fields[ $field ] ?? null;
	}

	/**
	 * Every segmented field by name, in order.
	 *
	 * @return array<string,SegmentedContent>
	 */
	public function fields(): array {
		return $this->fields;
	}

	/**
	 * The field a segment belongs to.
	 *
	 * @param string $key Segment key.
	 * @return string|null
	 */
	public function field_of( string $key ): ?string {
		return $this->owners[ $key ] ?? null;
	}

	/**
	 * Rebuild the post with new texts for some segments. Returns only the
	 * values that change: post fields by name (the content under the
	 * format's text field), custom fields by key and the SEO plugin's
	 * fields by name (`seo/<name>` fields, written through the SEO plugin,
	 * never into the content). The slug goes through `sanitize_title()`.
	 *
	 * @param array<string,string> $texts New texts by segment key.
	 * @return array{fields:array<string,string>,meta:array<string,string>,seo:array<string,string>}
	 */
	public function rebuild( array $texts ): array {
		$grouped = array();

		foreach ( $texts as $key => $text ) {
			$field = $this->owners[ (string) $key ] ?? null;

			if ( null === $field ) {
				$error = new InvalidArgumentException( sprintf( 'There is no segment "%s" in this post.', (string) $key ) );
				throw $error;
			}

			$grouped[ $field ][ (string) $key ] = $text;
		}

		$changes = array(
			'fields' => array(),
			'meta'   => array(),
			'seo'    => array(),
		);

		foreach ( $grouped as $field => $field_texts ) {
			$content = $this->fields[ $field ];
			$value   = $content->rebuild( $field_texts );

			if ( $value === $content->content ) {
				continue;
			}

			if ( str_starts_with( $field, 'meta/' ) ) {
				$changes['meta'][ substr( $field, 5 ) ] = $value;
				continue;
			}

			if ( str_starts_with( $field, SeoPlugins::FIELD_PREFIX ) ) {
				$changes['seo'][ substr( $field, strlen( SeoPlugins::FIELD_PREFIX ) ) ] = $value;
				continue;
			}

			$name = match ( $field ) {
				'title' => 'post_title',
				'slug' => 'post_name',
				'excerpt' => 'post_excerpt',
				default => $this->format->text_field(),
			};

			$changes['fields'][ $name ] = 'post_name' === $name && function_exists( 'sanitize_title' ) ? sanitize_title( $value ) : $value;
		}//end foreach

		return $changes;
	}
}
