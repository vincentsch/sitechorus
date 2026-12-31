<?php
/**
 * What WordPress takes from a new translation.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

use SiteChorus\Admin\Labels;
use SiteChorus\Security\Actor;
use SiteChorus\Security\HtmlFiltering;
use WP_Post;

/**
 * WordPress takes HTML from what it saves for someone who may not publish
 * any, such as an `<iframe>`. A new translation starts as a copy of its
 * original, so it would lack that without anyone noticing: often there is
 * no text in it, so no part of the translation is missing.
 *
 * Such a translation stays a draft and says why. Its baseline is written
 * against the original as WordPress saved it for that person
 * (`as_saved()`). To every later update, what WordPress took is then
 * something the original has and the translation never had, so the first
 * one by someone who may publish it puts it in. What a person removes from
 * the translation themselves was in the baseline, and stays removed.
 *
 * The baseline also names the fields it took something from
 * (`KnownMarkup::$lost`). That finds what is around the texts of a title or
 * an excerpt, and keeps the page a draft until all is back
 * (`missing_from()`).
 *
 * @phpstan-type Note array{code:string,message:string,tags:list<string>}
 */
final class LostHtml {

	/**
	 * Code of everything that is about HTML WordPress removed.
	 */
	public const CODE = 'sitechorus_html_removed';

	/**
	 * What WordPress would take from a post's title, excerpt and content if
	 * it saved them for a person, by the field.
	 *
	 * @param Actor               $actor  Who the save would be for.
	 * @param WP_Post             $post   Post.
	 * @param ContentFormat|null  $format The format it is saved in, its own when left out.
	 * @param array<string,mixed> $fields Post fields that get another value.
	 * @return array<string,list<string>> As `HtmlFiltering::removed_from()` names it, under `title`, `excerpt` and `content`, each only when there is something.
	 */
	public static function of( Actor $actor, WP_Post $post, ?ContentFormat $format = null, array $fields = array() ): array {
		if ( ! HtmlFiltering::filters( $actor ) ) {
			return array();
		}

		$lost = array();

		if ( is_string( $fields['post_content_filtered'] ?? null ) ) {
			// As it will be saved. The Markdown the post has already is saved as it is.
			$fields['post_content_filtered'] = GithuberMarkdown::kept( $fields['post_content_filtered'] );
		}

		foreach ( self::texts( $format ?? ( new FormatDetector() )->declared( $post ), $fields + get_object_vars( $post ) ) as $name => list( $field, $text, $hook, $markdown ) ) {
			$lost[ $name ] = HtmlFiltering::removed_from( $actor, $text, $hook, $markdown );
		}

		return array_filter( $lost );
	}

	/**
	 * A post as WordPress would save it for a person.
	 *
	 * @param Actor   $actor Who the save would be for.
	 * @param WP_Post $post  Post; it stays as it is.
	 * @return WP_Post
	 */
	public static function as_saved( Actor $actor, WP_Post $post ): WP_Post {
		$saved = clone $post;

		foreach ( self::texts( ( new FormatDetector() )->declared( $post ), get_object_vars( $post ) ) as list( $field, $text, $hook, $markdown ) ) {
			$saved->$field = self::saved( $actor, $text, $hook, $markdown );
		}

		return $saved;
	}

	/**
	 * What WordPress leaves of a piece of content when it saves it for
	 * someone who may not publish any HTML.
	 *
	 * @param string $content Content.
	 * @return string
	 */
	public static function rest_of( string $content ): string {
		return self::saved( Actor::user( 0 ), $content, 'content_save_pre', false );
	}

	/**
	 * All that is lost, whatever field it was in.
	 *
	 * @param array<string,list<string>> $lost What `of()` found.
	 * @return list<string>
	 */
	public static function names( array $lost ): array {
		return array_values( array_unique( array_merge( ...array_values( $lost ) ) ) );
	}

	/**
	 * What a translation still lacks of the HTML WordPress took from it.
	 * SiteChorus makes no page public while there is any. No update writes
	 * into an adapted version, so there it counts what the version has.
	 *
	 * @param SyncState $state   The translation.
	 * @param string[]  $written The original's keys of parts that get a new text now, and with it the HTML in them.
	 * @phpstan-param list<string> $written
	 * @param bool      $around  Whether what is around the texts comes along now too.
	 * @return list<string> As `names()` gives it. Empty also when the original has no such HTML any more.
	 */
	public static function missing_from( SyncState $state, array $written = array(), bool $around = false ): array {
		$fields = array_flip( $state->lost_fields() );
		$source = array() === $fields || ( ! $state->adapted && ! $state->lacks_markup( $written, $around ) ) ? null : get_post( $state->source->post_id );

		if ( ! $source instanceof WP_Post ) {
			return array();
		}

		$names  = self::names( array_intersect_key( self::of( Actor::user( 0 ), $source ), $fields ) );
		$target = $state->adapted ? get_post( $state->target->post_id ?? 0 ) : null;

		return $target instanceof WP_Post ? array_values( array_diff( $names, self::names( self::of( Actor::user( 0 ), $target ) ) ) ) : $names;
	}

	/**
	 * Whether a title or an excerpt has other markup around its texts in the
	 * original than in the translation.
	 *
	 * @param SegmentedPost $source The original.
	 * @param SegmentedPost $target The translation.
	 * @param string        $field  Field.
	 * @return bool
	 */
	public static function differs_around( SegmentedPost $source, SegmentedPost $target, string $field ): bool {
		return ! HtmlFiltering::are_alike( (string) $source->field( $field )?->without_texts(), (string) $target->field( $field )?->without_texts() );
	}

	/**
	 * What the answer says about a new translation or copy that WordPress
	 * took HTML from.
	 *
	 * @param string[] $names   What is lost.
	 * @param string   $edition Its edition.
	 * @param bool     $done    Whether it was saved; a dry run says what would be.
	 * @param bool     $adapted Whether it is an adapted version, which no update writes into.
	 * @return Note
	 */
	public static function note( array $names, string $edition, bool $done, bool $adapted = false ): array {
		$message = match ( true ) {
			/* translators: 1: HTML tags, such as "<iframe>", 2: Language name. */
			$done && $adapted => __( 'WordPress removed %1$s when it saved the %2$s page, because the person it was saved for may not publish that HTML, so it stays a draft. Someone who may publish any HTML can put it back in the editor.', 'sitechorus' ),
			/* translators: 1: HTML tags, such as "<iframe>", 2: Language name. */
			$done             => __( 'WordPress removed %1$s when it saved the %2$s page, because the person it was saved for may not publish that HTML, so it stays a draft. An update by someone who may publish any HTML puts it back.', 'sitechorus' ),
			/* translators: 1: HTML tags, such as "<iframe>", 2: Language name. */
			$adapted          => __( 'WordPress will remove %1$s when it saves the %2$s page, because the person it is saved for may not publish that HTML, so it stays a draft. Someone who may publish any HTML can then put it back in the editor.', 'sitechorus' ),
			/* translators: 1: HTML tags, such as "<iframe>", 2: Language name. */
			default           => __( 'WordPress will remove %1$s when it saves the %2$s page, because the person it is saved for may not publish that HTML, so it stays a draft. An update by someone who may publish any HTML then puts it back.', 'sitechorus' ),
		};

		return array(
			'code'    => self::CODE,
			'message' => sprintf( $message, HtmlFiltering::named( $names ), Labels::language( $edition ) ),
			'tags'    => array_values( $names ),
		);
	}

	/**
	 * A text as WordPress would save it for a person.
	 *
	 * @param Actor  $actor    Who the save would be for.
	 * @param string $text     Text.
	 * @param string $hook     The filters a save runs it through.
	 * @phpstan-param non-empty-string $hook
	 * @param bool   $markdown Whether it is Markdown.
	 * @return string
	 */
	private static function saved( Actor $actor, string $text, string $hook, bool $markdown ): string {
		return wp_unslash( (string) HtmlFiltering::write( $actor, static fn (): mixed => GithuberMarkdown::without( static fn (): mixed => apply_filters( $hook, wp_slash( $text ) ) ), $markdown ? $hook : '' ) );
	}

	/**
	 * The texts of a post that WordPress filters: the field each is in, the
	 * filters it goes through and whether it is Markdown. Without a Markdown
	 * of its own, a Markdown post has it in its content.
	 *
	 * @param ContentFormat       $format Format.
	 * @param array<string,mixed> $fields Post fields.
	 * @return array<string,array{0:string,1:string,2:non-empty-string,3:bool}>
	 */
	private static function texts( ContentFormat $format, array $fields ): array {
		$markdown = $format->markdown_filter( (string) ( $fields['post_content_filtered'] ?? '' ) );
		$content  = 'content_filtered_save_pre' === $markdown ? 'post_content_filtered' : 'post_content';
		$text     = static fn ( string $field ): string => (string) ( $fields[ $field ] ?? '' );

		return array(
			'title'   => array( 'post_title', $text( 'post_title' ), 'title_save_pre', false ),
			'excerpt' => array( 'post_excerpt', $text( 'post_excerpt' ), 'excerpt_save_pre', false ),
			'content' => array( $content, $text( $content ), '' === $markdown ? 'content_save_pre' : $markdown, '' !== $markdown ),
		);
	}
}
