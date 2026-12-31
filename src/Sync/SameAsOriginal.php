<?php
/**
 * Parts of a translation that still have the original's text.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

use SiteChorus\Admin\LanguageChoices;
use SiteChorus\Content\ObjectEditions;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use WP_Post;

/**
 * Finds the parts of a translation whose text is still exactly the text of
 * one of its original's parts, such as list items nobody translated, so
 * marking the translation as up to date can say so. It never stops the mark.
 *
 * Each text is trimmed and its runs of white space collapsed before the
 * texts are compared. Only texts of at least three words count, a word
 * being a run of letters (with their accents and other marks), so numbers,
 * names and terms that read the same in both languages are left out.
 * Between two variants of one language, such as German and German
 * (Austria), nothing counts, because their texts are meant to agree.
 *
 * It reads the two snapshots the translation's state already holds, so it
 * costs a comparison in memory. The tracking leaves the address out of
 * them, and code is never part text.
 */
final class SameAsOriginal {

	/**
	 * Parts listed at most; `count` counts them all.
	 */
	public const LISTED = 20;

	/**
	 * Words a text needs to count.
	 */
	public const MIN_WORDS = 3;

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $registry;

	/**
	 * The language each post is in.
	 *
	 * @var ObjectEditions
	 */
	private ObjectEditions $objects;

	/**
	 * Create the check.
	 *
	 * @param EditionRegistry|null $registry Editions.
	 * @param ObjectEditions|null  $objects  The language each post is in.
	 */
	public function __construct( ?EditionRegistry $registry = null, ?ObjectEditions $objects = null ) {
		$this->registry = $registry ?? new EditionRegistry();
		$this->objects  = $objects ?? new ObjectEditions( null, null, $this->registry );
	}

	/**
	 * The translation's parts that still have the original's text: how many
	 * there are, and the first 20 in the translation's order. Nothing
	 * without a translation, or when both are variants of one language.
	 *
	 * @param SyncState $state The translation against its original.
	 * @return array{count:int,parts:list<array{key:string,text:string}>}
	 */
	public function of( SyncState $state ): array {
		$target = $state->target;

		if ( null === $target ) {
			return self::none();
		}

		$original    = $this->edition_of( $state->source->post_id );
		$translation = $this->edition_of( $target->post_id );

		if ( null !== $original && null !== $translation && self::variants( $original->language, $translation->language ) ) {
			return self::none();
		}

		return self::compare( $state->source->segments(), $target->segments() );
	}

	/**
	 * The sentence about those parts, null when none counts: on the dry run
	 * a warning before the mark, after the mark what it left as it was.
	 *
	 * @param SyncState $state  The translation against its original.
	 * @param array     $same   What `of()` found.
	 * @phpstan-param array{count:int,parts:list<array{key:string,text:string}>} $same
	 * @param bool      $marked Whether the translation was just marked.
	 * @return string|null
	 */
	public function sentence( SyncState $state, array $same, bool $marked ): ?string {
		if ( $same['count'] < 1 || ! isset( $same['parts'][0] ) ) {
			return null;
		}

		$count    = number_format_i18n( $same['count'] );
		$language = $this->language( $state )->name;
		$text     = wp_html_excerpt( $same['parts'][0]['text'], 60, '…' );

		if ( $marked ) {
			/* translators: 1: Number of parts, 2: Language name, such as "German", 3: The text of the first part, shortened. */
			return sprintf( _n( '%1$s part still had the same text as the %2$s original: "%3$s". Marking did not change it: edit it side by side, or translate the page again.', '%1$s parts still had the same text as the %2$s original, such as "%3$s". Marking did not change them: edit them side by side, or translate the page again.', $same['count'], 'sitechorus' ), $count, $language, $text );
		}

		/* translators: 1: Number of parts, 2: Language name, such as "German", 3: The text of the first part, shortened. */
		return sprintf( _n( '%1$s part still has the same text as the %2$s original: "%3$s". Check it side by side before you mark the translation as up to date.', '%1$s parts still have the same text as the %2$s original, such as "%3$s". Check them side by side before you mark the translation as up to date.', $same['count'], 'sitechorus' ), $count, $language, $text );
	}

	/**
	 * The original's language, which the texts of those parts are in; the
	 * main language when the original has none.
	 *
	 * @param SyncState $state The translation against its original.
	 * @return Edition
	 */
	public function language( SyncState $state ): Edition {
		return $this->edition_of( $state->source->post_id ) ?? $this->registry->main();
	}

	/**
	 * Compare a translation's parts with its original's: the translation's
	 * parts whose text, trimmed and with runs of white space collapsed, is
	 * exactly the text of one of the original's parts and has at least three
	 * words. The address part never counts.
	 *
	 * @param Segment[] $original    The original's parts.
	 * @phpstan-param list<Segment> $original
	 * @param Segment[] $translation The translation's parts, in its order.
	 * @phpstan-param list<Segment> $translation
	 * @return array{count:int,parts:list<array{key:string,text:string}>}
	 */
	public static function compare( array $original, array $translation ): array {
		$texts = array();

		foreach ( $original as $segment ) {
			$text = self::normalized( $segment->text );

			if ( Segment::KIND_SLUG !== $segment->kind && self::words( $text ) >= self::MIN_WORDS ) {
				$texts[ $text ] = true;
			}
		}

		if ( array() === $texts ) {
			return self::none();
		}

		$count = 0;
		$parts = array();

		foreach ( $translation as $segment ) {
			$text = self::normalized( $segment->text );

			if ( Segment::KIND_SLUG === $segment->kind || ! isset( $texts[ $text ] ) ) {
				continue;
			}

			++$count;

			if ( count( $parts ) < self::LISTED ) {
				$parts[] = array(
					'key'  => $segment->key,
					'text' => $text,
				);
			}
		}

		return array(
			'count' => $count,
			'parts' => $parts,
		);
	}

	/**
	 * A text trimmed, with each run of white space as one space.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function normalized( string $text ): string {
		return trim( (string) preg_replace( '/[\s\p{Z}]+/u', ' ', $text ) );
	}

	/**
	 * The words of a text: runs of letters, with their accents and other
	 * marks. Digits, markers such as `<1>` and punctuation are no words.
	 *
	 * @param string $text Text.
	 * @return int
	 */
	public static function words( string $text ): int {
		return (int) preg_match_all( '/[\p{L}\p{M}]+/u', $text );
	}

	/**
	 * Whether two language tags are variants of one language: they share a
	 * base language, such as `de` for `de` and `de-AT`.
	 *
	 * @param string $original    The original's language tag.
	 * @param string $translation The translation's language tag.
	 * @return bool
	 */
	public static function variants( string $original, string $translation ): bool {
		return strtolower( LanguageChoices::base( $original ) ) === strtolower( LanguageChoices::base( $translation ) );
	}

	/**
	 * No part counts.
	 *
	 * @return array{count:int,parts:list<array{key:string,text:string}>}
	 */
	private static function none(): array {
		return array(
			'count' => 0,
			'parts' => array(),
		);
	}

	/**
	 * The language of a post, null when it is unknown.
	 *
	 * @param int $post_id Post ID.
	 * @return Edition|null
	 */
	private function edition_of( int $post_id ): ?Edition {
		$post    = get_post( $post_id );
		$edition = $post instanceof WP_Post ? $this->objects->of_post( $post ) : null;

		return null === $edition ? null : $this->registry->find( $edition );
	}
}
