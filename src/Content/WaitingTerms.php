<?php
/**
 * Terms a new translation waits for.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Admin\Labels;
use WP_Post;

/**
 * The categories, tags and other terms of translated taxonomies that a new
 * translation of a post was left without, because they had no version in
 * its language yet (`PostCopier::copy()`, `terms.left_off`). Each waits as
 * one post meta row on the translation (`_sitechorus_waiting_term`, the
 * ID of the original's term; rows are not unique), so the posts that wait
 * for a term are one meta query.
 *
 * As soon as a term gets a version in a language, in the same request,
 * `settle()` adds that version to each post of the language that waits
 * for a term of its group, when the post's original still carries that
 * term, and deletes the rows it resolved: at the end of
 * `TermCopier::create()` (term runs, agents' term parts, the copy route)
 * and in `TranslationGroups::link()` for each term that joins a language.
 * Terms are appended, so terms a person set on the translation stay. The
 * site's default category goes in the same step when it is in another
 * language than the post: SiteChorus never assigns a term of another
 * language in a translated taxonomy, so it can only be WordPress's
 * stand-in for a post without a category. Only terms SiteChorus left off
 * wait, so a term a person removed from a translation never comes back.
 * Everything goes through WordPress's term functions with term counting
 * deferred, so counts and caches follow and each term is counted once.
 */
final class WaitingTerms {

	/**
	 * Post meta: the ID of a term of the original that the translation waits for.
	 */
	public const META = '_sitechorus_waiting_term';

	/**
	 * Members and their editions.
	 *
	 * @var Members
	 */
	private Members $members;

	/**
	 * Create the service.
	 *
	 * @param Members|null $members Members.
	 */
	public function __construct( ?Members $members = null ) {
		$this->members = $members ?? new Members();
	}

	/**
	 * Remember the terms a new translation was left without.
	 *
	 * @param int   $post_id  The new translation.
	 * @param array $left_off The terms left off (`taxonomy`, `term`: the original's term ID).
	 * @phpstan-param list<array<string,mixed>> $left_off
	 */
	public static function remember( int $post_id, array $left_off ): void {
		foreach ( $left_off as $entry ) {
			$term = (int) ( $entry['term'] ?? 0 );

			if ( $term > 0 ) {
				add_post_meta( $post_id, self::META, $term );
			}
		}
	}

	/**
	 * Give a term's version to the posts of its language that wait for a
	 * term of its group, when their original still carries that term. A
	 * dry run changes nothing and counts what would change.
	 *
	 * @param int    $term_id   The version; 0 on a dry run of a version not made yet.
	 * @param string $taxonomy  Its taxonomy.
	 * @param string $edition   Its language.
	 * @param array  $originals The other terms of its group (a waiting row names one of them).
	 * @phpstan-param list<int> $originals
	 * @param bool   $dry_run   Only count.
	 * @return int The posts that got the version, or would get it.
	 */
	public function settle( int $term_id, string $taxonomy, string $edition, array $originals, bool $dry_run = false ): int {
		$waiting = array();

		foreach ( array_unique( $originals ) as $original ) {
			if ( $original > 0 && $original !== $term_id ) {
				foreach ( self::posts_waiting_for( $original ) as $post_id ) {
					$waiting[ $post_id ][] = $original;
				}
			}
		}

		if ( array() === $waiting ) {
			return 0;
		}

		$deferred = wp_defer_term_counting();

		if ( ! $dry_run && ! $deferred ) {
			wp_defer_term_counting( true );
		}

		$changed = 0;

		try {
			foreach ( $waiting as $post_id => $terms ) {
				if ( $this->settle_post( (int) $post_id, $terms, $term_id, $taxonomy, $edition, $dry_run ) ) {
					++$changed;
				}
			}
		} finally {
			if ( ! $dry_run && ! $deferred ) {
				wp_defer_term_counting( false );
			}
		}

		return $changed;
	}

	/**
	 * The sentence about posts a term's version was added to: "Added it to
	 * 25 English posts that were waiting for it.", on a dry run "Add it to
	 * …". Empty when there are none.
	 *
	 * @param int    $count   Posts.
	 * @param string $edition The version's language.
	 * @param bool   $done    Whether they got it (the real call).
	 * @return string
	 */
	public static function sentence( int $count, string $edition, bool $done ): string {
		if ( $count < 1 ) {
			return '';
		}

		return $done
			/* translators: 1: Number of posts, 2: Language name, such as "English". */
			? sprintf( _n( 'Added it to %1$s %2$s post that was waiting for it.', 'Added it to %1$s %2$s posts that were waiting for it.', $count, 'sitechorus' ), number_format_i18n( $count ), Labels::language( $edition ) )
			/* translators: 1: Number of posts, 2: Language name, such as "English". */
			: sprintf( _n( 'Add it to %1$s %2$s post that is waiting for it.', 'Add it to %1$s %2$s posts that are waiting for it.', $count, 'sitechorus' ), number_format_i18n( $count ), Labels::language( $edition ) );
	}

	/**
	 * The sentence about posts a term named in it was added to, for answers
	 * about several terms such as a link: "Added "Nutrition" to 25 English
	 * posts that were waiting for it.". Empty when there are none.
	 *
	 * @param int    $term_id The version.
	 * @param int    $count   Posts.
	 * @param string $edition The version's language.
	 * @param bool   $done    Whether they got it (the real call).
	 * @return string
	 */
	public static function named_sentence( int $term_id, int $count, string $edition, bool $done ): string {
		if ( $count < 1 ) {
			return '';
		}

		$name = Labels::title( ObjectRef::term( $term_id ) );

		return $done
			/* translators: 1: Name of the term in quotes, such as ""Nutrition"", 2: Number of posts, 3: Language name, such as "English". */
			? sprintf( _n( 'Added %1$s to %2$s %3$s post that was waiting for it.', 'Added %1$s to %2$s %3$s posts that were waiting for it.', $count, 'sitechorus' ), $name, number_format_i18n( $count ), Labels::language( $edition ) )
			/* translators: 1: Name of the term in quotes, such as ""Nutrition"", 2: Number of posts, 3: Language name, such as "English". */
			: sprintf( _n( 'Add %1$s to %2$s %3$s post that is waiting for it.', 'Add %1$s to %2$s %3$s posts that are waiting for it.', $count, 'sitechorus' ), $name, number_format_i18n( $count ), Labels::language( $edition ) );
	}

	/**
	 * Settle one waiting post: add the version when the post is in its
	 * language and its original still carries a term it waits for (the
	 * default category of another language then goes, `DefaultCategory`),
	 * and delete the rows the version resolves (also when the original no longer carries the term,
	 * since no other version of the group can come in that language). When
	 * WordPress does not add the version (`wp_set_object_terms()` skips a
	 * term its own lookup cannot find), nothing else changes: the post
	 * keeps waiting, with its stand-in, and does not count.
	 *
	 * @param int    $post_id  Waiting post.
	 * @param array  $terms    Terms of the group it waits for.
	 * @phpstan-param list<int> $terms
	 * @param int    $term_id  The version.
	 * @param string $taxonomy Its taxonomy.
	 * @param string $edition  Its language.
	 * @param bool   $dry_run  Only check.
	 * @return bool Whether the post gets the version.
	 */
	private function settle_post( int $post_id, array $terms, int $term_id, string $taxonomy, string $edition, bool $dry_run ): bool {
		$item = $this->members->objects()->find( ObjectRef::post( $post_id ) );

		if ( null === $item || $this->members->edition_of( $item ) !== $edition ) {
			return false;
		}

		$original = GroupMeta::read( $item->ref )['source_id'];
		$source   = null === $original ? null : get_post( $original );
		$carried  = $source instanceof WP_Post && array() !== array_filter( $terms, static fn ( int $term ): bool => has_term( $term, $taxonomy, $source ) );

		if ( $dry_run ) {
			return $carried;
		}

		if ( $carried ) {
			$added = wp_set_object_terms( $post_id, array( $term_id ), $taxonomy, true );

			if ( ! is_array( $added ) || array() === $added ) {
				return false;
			}
		}

		foreach ( $terms as $term ) {
			delete_post_meta( $post_id, self::META, (string) $term );
		}

		return $carried;
	}

	/**
	 * The posts that wait for a term.
	 *
	 * @param int $term_id The original's term.
	 * @return list<int>
	 */
	private static function posts_waiting_for( int $term_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Authoritative lookup when a term gets a version; meta_key is indexed.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT post_id FROM %i WHERE meta_key = %s AND meta_value = %s ORDER BY post_id', $wpdb->postmeta, self::META, (string) $term_id ) );

		return array_values( array_map( 'intval', $ids ) );
	}
}
