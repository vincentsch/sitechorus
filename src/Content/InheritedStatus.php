<?php
/**
 * How public a translation may be compared with its original.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Support\ServiceError;
use WP_Post;

/**
 * A translation is never more public than its original. From least to
 * most public: draft, pending, private, scheduled (`future`), published.
 * A run, a copy or a part asked to publish the translation of a draft
 * creates a draft; a scheduled original gives a scheduled translation (the
 * copy keeps the original's date, so it goes live at the same moment); a
 * private original gives a private translation. Statuses only ever move
 * toward less public than asked, never more. An original that is published
 * later leaves its translation as it is: SiteChorus never publishes by
 * itself.
 *
 * The password is a second step after the status: a scheduled or
 * published post with a password is less public than the same post
 * without one (for draft, pending and private posts it changes nothing,
 * visitors cannot see them anyway). A new translation keeps its original's
 * password, and when SiteChorus itself makes a translation scheduled or
 * published, a translation without a password of its own gets the
 * original's. SiteChorus never removes a password.
 *
 * New text is written into an existing translation only while the
 * translation is not more public than its original (`why_more_public()`);
 * otherwise the write is refused with `sitechorus_original_not_public`.
 */
final class InheritedStatus {

	/**
	 * Post statuses from least to most public. Any other status (an
	 * auto-draft, a status a plugin registers) counts as a draft.
	 */
	public const ORDER = array( 'draft', 'pending', 'private', 'future', 'publish' );

	/**
	 * The refusal of a write into a translation that is more public than
	 * its original.
	 */
	public const NOT_PUBLIC = 'sitechorus_original_not_public';

	/**
	 * Why a translation is more public: its original is not published
	 * (draft, pending, private or scheduled).
	 */
	public const NOT_PUBLISHED = 'not_published';

	/**
	 * Why a translation is more public: its original has a password, and
	 * the scheduled or published translation has none.
	 */
	public const PASSWORD = 'password';

	/**
	 * The status a translation gets: the one asked for, unless the
	 * original's is less public.
	 *
	 * @param string $requested Status asked for, such as `publish` or `draft`.
	 * @param string $original  The original's post status.
	 * @return string
	 */
	public static function capped( string $requested, string $original ): string {
		return self::rank( $original ) < self::rank( $requested ) ? self::known( $original ) : $requested;
	}

	/**
	 * The status to give an existing translation when a run or a part asks
	 * for one, or null to leave it as it is: capped by the original, and a
	 * cap never takes back what the translation already has.
	 *
	 * @param string $requested Status asked for.
	 * @param string $original  The original's post status.
	 * @param string $current   The translation's post status.
	 * @return string|null
	 */
	public static function for_existing( string $requested, string $original, string $current ): ?string {
		$capped = self::capped( $requested, $original );

		if ( $capped === $current || ( $capped !== $requested && self::rank( $capped ) <= self::rank( $current ) ) ) {
			return null;
		}

		return $capped;
	}

	/**
	 * Whether giving a post this status takes the right to publish: it is
	 * then visible (published, private) or goes live by itself (scheduled).
	 *
	 * @param string $status Post status.
	 * @return bool
	 */
	public static function needs_publish_right( string $status ): bool {
		return in_array( $status, array( 'publish', 'future', 'private' ), true );
	}

	/**
	 * Whether the original is published.
	 *
	 * @param string $original The original's post status.
	 * @return bool
	 */
	public static function is_published( string $original ): bool {
		return 'publish' === $original;
	}

	/**
	 * Whether a password makes a post with this status less public: visitors
	 * see a published post, and a scheduled one once its moment comes.
	 *
	 * @param string $status Post status.
	 * @return bool
	 */
	public static function password_counts( string $status ): bool {
		return in_array( $status, array( 'future', 'publish' ), true );
	}

	/**
	 * Whether a post has a password.
	 *
	 * @param WP_Post $post Post.
	 * @return bool
	 */
	public static function has_password( WP_Post $post ): bool {
		return '' !== (string) $post->post_password;
	}

	/**
	 * Why a translation is more public than its original, or null when it
	 * is not: `not_published` when the original is not published and the
	 * translation is more public than it (its status comes later in the
	 * order, or it lacks the original's password), `password` when the
	 * original is published with a password and the translation is
	 * scheduled or published without one.
	 *
	 * @param WP_Post $translation The translation.
	 * @param WP_Post $original    Its original.
	 * @return string|null `not_published`, `password` or null.
	 */
	public static function why_more_public( WP_Post $translation, WP_Post $original ): ?string {
		return self::why_more_public_from( $translation->post_status, self::has_password( $translation ), $original->post_status, self::has_password( $original ) );
	}

	/**
	 * The comparison of `why_more_public()`, from each post's status and
	 * whether it has a password.
	 *
	 * @param string $status            The translation's post status.
	 * @param bool   $password          Whether the translation has a password.
	 * @param string $original          The original's post status.
	 * @param bool   $original_password Whether the original has a password.
	 * @return string|null `not_published`, `password` or null.
	 */
	public static function why_more_public_from( string $status, bool $password, string $original, bool $original_password ): ?string {
		$later = self::rank( $status ) > self::rank( $original );
		$open  = $original_password && ! $password && self::password_counts( $status );

		if ( ! $later && ! $open ) {
			return null;
		}

		return self::is_published( $original ) ? self::PASSWORD : self::NOT_PUBLISHED;
	}

	/**
	 * Refuse to write new text into a translation that is more public than
	 * its original. Nothing is written then, and the translation keeps its
	 * text and stays outdated.
	 *
	 * @param WP_Post $translation The translation.
	 * @param WP_Post $original    Its original.
	 * @throws ServiceError `sitechorus_original_not_public`.
	 */
	public static function require_not_more_public( WP_Post $translation, WP_Post $original ): void {
		$reason = self::why_more_public( $translation, $original );

		if ( null !== $reason ) {
			$refusal = self::refusal( $reason, $translation->ID, $original->ID );
			throw $refusal;
		}
	}

	/**
	 * The refusal of a write into a translation that is more public than
	 * its original: its sentence, `details.reason`, the translation
	 * (`post`), the original (`source`) and the next step for the reason.
	 * It never carries a password.
	 *
	 * @param string $reason      `not_published` or `password`.
	 * @param int    $translation The translation's post ID.
	 * @param int    $original    The original's post ID.
	 * @return ServiceError
	 */
	public static function refusal( string $reason, int $translation, int $original ): ServiceError {
		$details = array(
			'reason' => $reason,
			'post'   => $translation,
			'source' => $original,
		);
		$next    = self::next_step( $reason );

		if ( null !== $next ) {
			$details['next_step'] = array( 'text' => $next );
		}

		return ServiceError::refused( 'sitechorus_original_not_public', self::sentence( $reason ), $details );
	}

	/**
	 * The sentence of the refusal, which is also the run item's note.
	 *
	 * @param string $reason `not_published` or `password`.
	 * @return string
	 */
	public static function sentence( string $reason ): string {
		return self::PASSWORD === $reason
			? __( 'The original has a password and its translation does not, so the translation was not changed.', 'sitechorus' )
			: __( 'The original is not published, so its translation was not changed.', 'sitechorus' );
	}

	/**
	 * The next step of the refusal for its reason, null for an unknown one.
	 *
	 * @param string $reason `not_published` or `password`.
	 * @return string|null
	 */
	public static function next_step( string $reason ): ?string {
		return match ( $reason ) {
			self::NOT_PUBLISHED => __( 'Publish the original first, then update the translation.', 'sitechorus' ),
			self::PASSWORD      => __( 'Give the translation the original\'s password, then update it again.', 'sitechorus' ),
			default             => null,
		};
	}

	/**
	 * The password to give an existing translation that SiteChorus makes
	 * scheduled or published with this status: the original's, when the
	 * translation would be more public than its original with that status
	 * only because it lacks the password (the original has one, and the
	 * translation has none of its own). Null leaves the translation's
	 * password as it is.
	 *
	 * @param string  $status      The status the translation gets.
	 * @param WP_Post $translation The translation.
	 * @param WP_Post $original    Its original.
	 * @return string|null
	 */
	public static function password_for( string $status, WP_Post $translation, WP_Post $original ): ?string {
		$protected = self::has_password( $original );
		$open      = self::why_more_public_from( $status, self::has_password( $translation ), $original->post_status, $protected );
		$closed    = self::why_more_public_from( $status, true, $original->post_status, $protected );

		return null !== $open && null === $closed ? (string) $original->post_password : null;
	}

	/**
	 * How public a status is.
	 *
	 * @param string $status Post status.
	 * @return int
	 */
	private static function rank( string $status ): int {
		$rank = array_search( $status, self::ORDER, true );

		return false === $rank ? 0 : (int) $rank;
	}

	/**
	 * A status of the order; anything else is a draft.
	 *
	 * @param string $status Post status.
	 * @return string
	 */
	private static function known( string $status ): string {
		return in_array( $status, self::ORDER, true ) ? $status : 'draft';
	}
}
