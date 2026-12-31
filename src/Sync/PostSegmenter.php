<?php
/**
 * Cuts posts into segments.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

use SiteChorus\Content\ContentLinks;
use SiteChorus\Content\FieldRules;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Seo\Integrations\SeoPlugin;
use SiteChorus\Seo\Integrations\SeoPlugins;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Sync\Segmenters\BlocksSegmenter;
use SiteChorus\Sync\Segmenters\ClassicSegmenter;
use SiteChorus\Sync\Segmenters\HtmlScope;
use SiteChorus\Sync\Segmenters\HtmlSegmenter;
use SiteChorus\Sync\Segmenters\LiveCanvasSegmenter;
use SiteChorus\Sync\Segmenters\MarkdownSegmenter;
use SiteChorus\Sync\Segmenters\Segmenter;
use WP_Post;

/**
 * Turns a post into a `SegmentedPost`: its title, slug (when a translation
 * is being created), excerpt (when not empty), its content in its format,
 * the custom fields chosen in the settings, and the active SEO plugin's
 * text fields (`seo/<name>`, see `Seo\Integrations\SeoPlugin`). Templates
 * and template parts have no slug part: WordPress finds them by theme and
 * slug, so a translation keeps the original's slug.
 */
final class PostSegmenter {

	/**
	 * Most characters of a slug: the length of `post_name`.
	 */
	public const SLUG_LENGTH = 200;

	/**
	 * Format detector.
	 *
	 * @var FormatDetector
	 */
	private FormatDetector $detector;

	/**
	 * Settings storage.
	 *
	 * @var SettingsStore
	 */
	private SettingsStore $settings;

	/**
	 * Protection rules, read from the site when first needed.
	 *
	 * @var Protection|null
	 */
	private ?Protection $protection;

	/**
	 * Block attribute rules, read from the site when first needed.
	 *
	 * @var BlockAttributeRules|null
	 */
	private ?BlockAttributeRules $rules;

	/**
	 * The SEO plugin whose fields are parts; the active one when not given.
	 *
	 * @var SeoPlugin|null
	 */
	private ?SeoPlugin $seo;

	/**
	 * Whether the SEO plugin was given.
	 *
	 * @var bool
	 */
	private bool $seo_given;

	/**
	 * Create the segmenter.
	 *
	 * @param FormatDetector|null      $detector   Format detector.
	 * @param Protection|null          $protection Rules for protected content.
	 * @param BlockAttributeRules|null $rules      Which block comment attributes are translated.
	 * @param SettingsStore|null       $settings   Settings storage.
	 * @param SeoPlugin|null|false     $seo        The SEO plugin whose fields are parts; the active one when null, none when false.
	 */
	public function __construct( ?FormatDetector $detector = null, ?Protection $protection = null, ?BlockAttributeRules $rules = null, ?SettingsStore $settings = null, SeoPlugin|null|false $seo = null ) {
		$this->detector   = $detector ?? new FormatDetector();
		$this->protection = $protection;
		$this->rules      = $rules;
		$this->settings   = $settings ?? new SettingsStore();
		$this->seo        = $seo instanceof SeoPlugin ? $seo : null;
		$this->seo_given  = null !== $seo;
	}

	/**
	 * Segment a post.
	 *
	 * @param WP_Post $post         Post.
	 * @param bool    $include_slug Whether the slug is a segment: only when a translation is created, and never for templates and template parts.
	 * @return SegmentedPost
	 */
	public function segment( WP_Post $post, bool $include_slug = true ): SegmentedPost {
		$format = $this->detector->detect( $post );
		$fields = array( 'title' => $this->inline_field( (string) $post->post_title, 'title', Segment::KIND_TITLE ) );

		if ( $include_slug && ! TranslatableTypes::has_fixed_slug( $post->post_type ) ) {
			$fields['slug'] = self::plain_field( urldecode( (string) $post->post_name ), 'slug', Segment::KIND_SLUG, self::SLUG_LENGTH );
		}

		if ( '' !== trim( (string) $post->post_excerpt ) ) {
			$fields['excerpt'] = $this->inline_field( (string) $post->post_excerpt, 'excerpt', Segment::KIND_EXCERPT );
		}

		$fields['content'] = $this->segmenter( $format )->segment( $format->text_of( $post ) );

		foreach ( $this->meta_keys( $post ) as $key ) {
			// As stored, with no address mapped for the page being served.
			$values = ContentLinks::stored( static fn (): mixed => get_post_meta( $post->ID, $key, false ) );

			if ( is_array( $values ) && 1 === count( $values ) && is_string( $values[0] ) ) {
				$fields[ 'meta/' . $key ] = self::plain_field( $values[0], 'meta/' . $key, Segment::KIND_FIELD, null );
			}
		}

		$seo = $this->seo_plugin();

		if ( null !== $seo ) {
			$fields += self::seo_fields( $seo->read_post( (int) $post->ID ), $seo );
		}

		return new SegmentedPost( $post->ID, $format, $fields );
	}

	/**
	 * The SEO plugin whose fields are parts, if any.
	 *
	 * @return SeoPlugin|null
	 */
	private function seo_plugin(): ?SeoPlugin {
		return $this->seo_given ? $this->seo : SeoPlugins::active();
	}

	/**
	 * An SEO plugin's text fields as field parts keyed `seo/<name>`, in the
	 * plugin's order, each with its template variables as placeholders.
	 *
	 * @param array<string,string> $values Field values by name.
	 * @param SeoPlugin            $seo    The plugin.
	 * @return array<string,SegmentedContent>
	 */
	public static function seo_fields( array $values, SeoPlugin $seo ): array {
		$fields = array();

		foreach ( $values as $name => $value ) {
			if ( '' !== trim( $value ) ) {
				$fields[ SeoPlugins::FIELD_PREFIX . $name ] = self::template_field( $value, SeoPlugins::FIELD_PREFIX . $name, $seo->variables() );
			}
		}

		return $fields;
	}

	/**
	 * A plain field whose template variables (such as `%%title%%`) are
	 * protected: each becomes a self-closing placeholder, so it survives
	 * translation. One segment over the whole value when it has words
	 * besides the variables.
	 *
	 * @param string      $value     Field value.
	 * @param string      $key       Segment key and field name.
	 * @param string|null $variables Pattern of the template variables, or null.
	 * @return SegmentedContent
	 */
	public static function template_field( string $value, string $key, ?string $variables ): SegmentedContent {
		if ( null === $variables || HtmlSegmenter::has_markers( $value ) || 0 === (int) preg_match_all( $variables, $value, $matches, PREG_OFFSET_CAPTURE ) ) {
			return self::plain_field( $value, $key, Segment::KIND_FIELD, null );
		}

		$text         = '';
		$words        = '';
		$offset       = 0;
		$placeholders = array();
		$markup       = array();

		foreach ( $matches[0] as $number => $match ) {
			$start                       = (int) $match[1];
			$end                         = $start + strlen( (string) $match[0] );
			$between                     = substr( $value, $offset, $start - $offset );
			$text                       .= $between . '<' . ( $number + 1 ) . '/>';
			$words                      .= $between;
			$placeholders[ $number + 1 ] = new Placeholder( $number + 1, false, $start, $end, -1, -1, (string) $match[0] );
			$markup[ $number + 1 ]       = (string) $match[0];
			$offset                      = $end;
		}

		$text  .= substr( $value, $offset );
		$words .= substr( $value, $offset );

		if ( ! HtmlSegmenter::has_words( $words ) ) {
			return new SegmentedContent( $value );
		}

		return new SegmentedContent(
			$value,
			array( new Segment( $key, Segment::KIND_FIELD, $key, $text, SegmentHash::of( $text, $markup ), 0, strlen( $value ), Destination::Plain, $placeholders ) )
		);
	}

	/**
	 * The segmenter of a format.
	 *
	 * @param ContentFormat $format Format.
	 * @return Segmenter
	 */
	public function segmenter( ContentFormat $format ): Segmenter {
		$this->protection ??= Protection::for_site();
		$html               = new HtmlSegmenter( $this->protection );

		return match ( $format ) {
			ContentFormat::Blocks => new BlocksSegmenter( $html, $this->rules ??= BlockAttributeRules::for_site() ),
			ContentFormat::Markdown => MarkdownSegmenter::with( $this->protection ),
			ContentFormat::LiveCanvas => new LiveCanvasSegmenter( $html ),
			ContentFormat::Html => new ClassicSegmenter( $html ),
		};
	}

	/**
	 * Custom fields translated for a post: `Content\FieldRules` (the
	 * person's `translatable_meta_keys`, then the translate rules of
	 * themes' and plugins' `wpml-config.xml`), adjusted per post type by the
	 * `sitechorus_translatable_meta_keys` filter.
	 *
	 * @param WP_Post $post Post.
	 * @return list<string>
	 */
	public function meta_keys( WP_Post $post ): array {
		/**
		 * Filters the custom fields (post meta keys) whose text is translated.
		 *
		 * @param array $keys      Meta keys the field rules translate.
		 * @param string       $post_type Post type.
		 * @param WP_Post      $post      The post.
		 * @phpstan-param list<string> $keys
		 */
		$keys = apply_filters( 'sitechorus_translatable_meta_keys', ( new FieldRules( $this->settings->get() ) )->translated_keys(), $post->post_type, $post );

		return is_array( $keys ) ? array_values( array_unique( array_filter( $keys, static fn ( mixed $key ): bool => is_string( $key ) && '' !== $key && ! str_starts_with( $key, '_sitechorus_' ) ) ) ) : array();
	}

	/**
	 * A field that may hold inline HTML (title, excerpt): one segment, or
	 * one per paragraph, keyed by the field name.
	 *
	 * @param string $value Field value.
	 * @param string $field Field name.
	 * @param string $kind  Segment kind.
	 * @return SegmentedContent
	 */
	public function inline_field( string $value, string $field, string $kind ): SegmentedContent {
		$this->protection ??= Protection::for_site();

		$parts    = ( new HtmlSegmenter( $this->protection ) )->segment( $value, array( array( 0, strlen( $value ) ) ), new HtmlScope( $field, $field ) );
		$segments = array();
		$pieces   = 0;

		foreach ( $parts->segments as $segment ) {
			$is_text = Destination::HtmlText === $segment->destination;
			$key     = $is_text ? ( 0 === $pieces ? $field : $field . '/' . $pieces ) : $segment->key;

			if ( $is_text ) {
				++$pieces;
			}

			$segments[] = new Segment( $key, $is_text ? $kind : $segment->kind, $field, $segment->text, $segment->hash, $segment->start, $segment->end, $segment->destination, $segment->placeholders );
		}

		return new SegmentedContent( $value, $segments );
	}

	/**
	 * A plain field (slug, custom field): one segment over the whole value,
	 * when it has words.
	 *
	 * @param string   $value      Field value.
	 * @param string   $key        Segment key and field name.
	 * @param string   $kind       Segment kind.
	 * @param int|null $max_length Most characters, or null.
	 * @return SegmentedContent
	 */
	public static function plain_field( string $value, string $key, string $kind, ?int $max_length ): SegmentedContent {
		if ( ! HtmlSegmenter::has_words( $value ) || HtmlSegmenter::has_markers( $value ) ) {
			return new SegmentedContent( $value );
		}

		return new SegmentedContent(
			$value,
			array( new Segment( $key, $kind, $key, $value, SegmentHash::of( $value ), 0, strlen( $value ), Destination::Plain, array(), '', $max_length ) )
		);
	}
}
