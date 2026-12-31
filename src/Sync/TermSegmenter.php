<?php
/**
 * Cuts terms into segments.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

use InvalidArgumentException;
use SiteChorus\Seo\Integrations\SeoPlugin;
use SiteChorus\Seo\Integrations\SeoPlugins;
use SiteChorus\Sync\Segmenters\HtmlScope;
use SiteChorus\Sync\Segmenters\HtmlSegmenter;
use WP_Term;

/**
 * Turns a term into parts: its `name` (kind `title`), its `slug` (only when
 * a translation is created) and its description, segmented with the
 * classic HTML rules under keys that start with `description/` (such as
 * `description/p/0` or `description/text/0`), then the active SEO plugin's
 * text fields for the term (`seo/<name>`, as for posts).
 *
 * A term is read as a `SegmentedPost` in the `html` format whose ID is the
 * term ID, so the exchange batch, fingerprints and the part checks work for
 * it as for posts. Terms are never tracked: nothing here is stored.
 */
final class TermSegmenter {

	public const NAME        = 'name';
	public const SLUG        = 'slug';
	public const DESCRIPTION = 'description';

	/**
	 * Protection rules, read from the site when first needed.
	 *
	 * @var Protection|null
	 */
	private ?Protection $protection;

	/**
	 * Create the segmenter.
	 *
	 * @param Protection|null $protection Rules for protected content.
	 */
	public function __construct( ?Protection $protection = null ) {
		$this->protection = $protection;
	}

	/**
	 * Segment a term.
	 *
	 * @param WP_Term $term         Term.
	 * @param bool    $include_slug Whether the slug is a part: only when a translation is created.
	 * @return SegmentedPost
	 */
	public function segment( WP_Term $term, bool $include_slug = true ): SegmentedPost {
		$seo = SeoPlugins::active();

		return $this->segment_fields( (int) $term->term_id, (string) $term->name, (string) $term->slug, (string) $term->description, $include_slug, $seo, null === $seo ? array() : $seo->read_term( $term ) );
	}

	/**
	 * Segment a term's stored fields.
	 *
	 * @param int            $term_id      Term ID.
	 * @param string         $name         Name as stored (HTML text).
	 * @param string         $slug         Slug as stored (URL-encoded).
	 * @param string         $description  Description as stored (HTML).
	 * @param bool           $include_slug Whether the slug is a part.
	 * @param SeoPlugin|null $seo          The SEO plugin whose fields are parts.
	 * @param array          $seo_values   The SEO plugin's field values by name.
	 * @phpstan-param array<string,string> $seo_values
	 * @return SegmentedPost
	 */
	public function segment_fields( int $term_id, string $name, string $slug, string $description, bool $include_slug = true, ?SeoPlugin $seo = null, array $seo_values = array() ): SegmentedPost {
		$this->protection ??= Protection::for_site();
		$posts              = new PostSegmenter( null, $this->protection );
		$fields             = array( self::NAME => $posts->inline_field( $name, self::NAME, Segment::KIND_TITLE ) );

		if ( $include_slug ) {
			$fields[ self::SLUG ] = PostSegmenter::plain_field( urldecode( $slug ), self::SLUG, Segment::KIND_SLUG, PostSegmenter::SLUG_LENGTH );
		}

		$fields[ self::DESCRIPTION ] = ( new HtmlSegmenter( $this->protection ) )
			->segment( $description, array( array( 0, strlen( $description ) ) ), new HtmlScope( self::DESCRIPTION, self::DESCRIPTION ) )
			->content( $description, "\n\n" );

		if ( null !== $seo ) {
			$fields += PostSegmenter::seo_fields( $seo_values, $seo );
		}

		return new SegmentedPost( $term_id, ContentFormat::Html, $fields );
	}

	/**
	 * The term fields that change when some parts get new texts: `name`,
	 * `slug` (through `sanitize_title()`), `description` and the SEO
	 * plugin's `seo/<name>` fields, as
	 * `wp_insert_term()` and `wp_update_term()` take them.
	 *
	 * @param SegmentedPost        $term  The term segmented.
	 * @param array<string,string> $texts New texts by part key.
	 * @return array<string,string>
	 * @throws InvalidArgumentException When a key is not a part of the term.
	 */
	public static function rebuild( SegmentedPost $term, array $texts ): array {
		$grouped = array();

		foreach ( $texts as $key => $text ) {
			$field = $term->field_of( (string) $key );

			if ( null === $field ) {
				$error = new InvalidArgumentException( sprintf( 'There is no part "%s" in this term.', (string) $key ) );
				throw $error;
			}

			$grouped[ $field ][ (string) $key ] = $text;
		}

		$changes = array();

		foreach ( $grouped as $field => $field_texts ) {
			$content = $term->field( $field );

			if ( null === $content ) {
				continue;
			}

			$value = $content->rebuild( $field_texts );

			if ( $value === $content->content ) {
				continue;
			}

			$changes[ $field ] = self::SLUG === $field && function_exists( 'sanitize_title' ) ? sanitize_title( $value ) : $value;
		}

		return $changes;
	}
}
