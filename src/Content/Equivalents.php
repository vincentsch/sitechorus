<?php
/**
 * Pages of other languages that stand for a post without being a version of it.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Admin\Labels;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Support\ServiceError;
use WP_Post;

/**
 * The equivalents of posts: the review of an Austrian shop stands for the
 * review of a German one. It is not a translation, so nothing tracks it and
 * search engines are never told about it, but the language switcher leads
 * there where the post has neither a version nor a market page
 * (`Switcher\Targets`).
 *
 * They are stored as a map from language ID to post ID in the post meta
 * `_sitechorus_equivalents`, which only this service writes. Setting one
 * also gives the other post this one back when it has none in this post's
 * language yet, and removing one takes that back. An entry counts only
 * while its post is still in the language it was named for, and is not a
 * version of the post: readers (`of()`) leave the others out, and the map
 * keeps them, as a post may go back to its language, until someone removes
 * or replaces them.
 */
final class Equivalents {

	public const META = GroupMeta::EQUIVALENTS;

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $registry;

	/**
	 * Member loader.
	 *
	 * @var Members
	 */
	private Members $members;

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Activity log.
	 *
	 * @var ActivityLog
	 */
	private ActivityLog $activity;

	/**
	 * Create the service.
	 *
	 * @param EditionRegistry|null $registry Editions.
	 * @param Members|null         $members  Member loader.
	 * @param Policy|null          $policy   Permission policy.
	 * @param ActivityLog|null     $activity Activity log.
	 */
	public function __construct( ?EditionRegistry $registry = null, ?Members $members = null, ?Policy $policy = null, ?ActivityLog $activity = null ) {
		$this->registry = $registry ?? new EditionRegistry();
		$this->members  = $members ?? new Members( null, null, $this->registry );
		$this->policy   = $policy ?? new Policy();
		$this->activity = $activity ?? new ActivityLog();
	}

	/**
	 * The map as it is stored, entries that no longer count included.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string,int> Post ID by language ID.
	 */
	private static function stored( int $post_id ): array {
		$stored = get_post_meta( $post_id, self::META, true );
		$map    = array();

		foreach ( is_array( $stored ) ? $stored : array() as $edition => $id ) {
			if ( is_string( $edition ) && is_numeric( $id ) && (int) $id > 0 ) {
				$map[ $edition ] = (int) $id;
			}
		}

		return $map;
	}

	/**
	 * A post's equivalents: the entries whose post still exists, is still
	 * in the language it was named for and is not a version of this post.
	 * Reads only the post's own meta when it has none; else the other
	 * posts with their languages in one query, which is remembered for the
	 * request (`Counterparts`).
	 *
	 * @param int $post_id Post ID.
	 * @return array<string,int> Post ID by language ID.
	 */
	public static function of( int $post_id ): array {
		$stored = self::stored( $post_id );

		if ( array() === $stored ) {
			return array();
		}

		$members = ( new Counterparts() )->of( array_map( static fn ( int $id ): ObjectRef => ObjectRef::post( $id ), array_values( $stored ) ) );
		$found   = array();

		foreach ( $stored as $edition => $id ) {
			$language = null;
			$version  = false;

			foreach ( $members[ ObjectRef::post( $id )->key() ] ?? array() as $member ) {
				$language = $member['id'] === $id ? $member['edition'] : $language;
				$version  = $version || $member['id'] === $post_id;
			}

			if ( null === $language ) {
				// A post the background assignment has not reached yet counts as written in the main language.
				$post     = get_post( $id );
				$language = $post instanceof WP_Post ? ( new ObjectEditions() )->of_post( $post ) : null;
			}

			if ( $language === $edition && ! $version ) {
				$found[ $edition ] = $id;
			}
		}

		return $found;
	}

	/**
	 * A post's equivalents for its detail view, in the order of the
	 * languages: each with its title, its WordPress status, once it is
	 * published its address, and whether the reader may edit it, so a link
	 * leads to its edit screen only when that opens for them. A post the
	 * reader may not see is named by its ID only.
	 *
	 * @param Actor $actor   Reader.
	 * @param int   $post_id Post ID.
	 * @return array<string,array{id:int,title:string|null,status:string|null,url:string|null,editable:bool}> By language ID.
	 */
	public function describe( Actor $actor, int $post_id ): array {
		$map     = self::of( $post_id );
		$entries = array();

		foreach ( $this->registry->all() as $edition ) {
			$id   = $map[ $edition->id ] ?? 0;
			$post = $id > 0 ? get_post( $id ) : null;

			if ( ! $post instanceof WP_Post ) {
				continue;
			}

			$readable                = $this->policy->can_read( $actor, ContentObjects::from_post( $post ) );
			$entries[ $edition->id ] = array(
				'id'       => $id,
				'title'    => $readable ? Labels::plain_title( ObjectRef::post( $id ) ) : null,
				'status'   => $readable ? $post->post_status : null,
				'url'      => $readable && 'publish' === $post->post_status ? EditionUrls::current()->post_in( $post, $edition ) : null,
				'editable' => $this->policy->can_edit_post( $actor, $id ),
			);
		}

		return $entries;
	}

	/**
	 * Set or remove a post's equivalents in some languages; the others stay
	 * as they are.
	 *
	 * @param Actor     $actor   Actor.
	 * @param ObjectRef $ref     The post.
	 * @param array     $changes Post ID by language ID, null to remove that language's equivalent.
	 * @phpstan-param array<string,int|null> $changes
	 * @param bool      $dry_run Only report.
	 * @return array{action:string,dry_run:bool,changed:bool,object:array{kind:string,id:int},equivalents:array<string,int>,linked_back:list<array{object:array{kind:string,id:int},edition:string}>,summary:list<string>}
	 * @throws ServiceError When the post, an equivalent or the permission does not allow it.
	 */
	public function set( Actor $actor, ObjectRef $ref, array $changes, bool $dry_run = false ): array {
		if ( ! $ref->is_post() ) {
			$refusal = ServiceError::refused( 'sitechorus_posts_only', __( 'Only pages and posts have equivalents. Categories, tags and other terms have none.', 'sitechorus' ), $ref->to_array() );
			throw $refusal;
		}

		// A long-running process may have read these posts before they changed.
		Counterparts::forget();

		$item = $this->members->objects()->get( $ref );

		$this->policy->require_set_equivalents( $actor, $ref );
		( new EditionAssignments( $this->registry, $this->members ) )->require_translatable( $item );

		$member  = $this->members->of( $item );
		$wanted  = $this->checked( $actor, $member, $changes );
		$after   = self::of( $ref->id );
		$map     = self::stored( $ref->id );
		$set     = array();
		$removed = array();
		$linked  = array();
		$others  = array();
		$lines   = array();

		foreach ( $wanted as $edition => $id ) {
			// What is stored, also an entry that no longer counts: it goes, or is replaced, with its way back.
			$before = $map[ $edition ] ?? null;

			if ( null === $id ) {
				unset( $after[ $edition ], $map[ $edition ] );

				if ( null !== $before ) {
					$removed[ $edition ] = $before;
				}
			} else {
				$after[ $edition ] = $id;
				$map[ $edition ]   = $id;

				if ( $id !== $before ) {
					$set[ $edition ] = $id;
				}

				$lines[] = $this->set_sentence( $actor, $ref, $edition, $id );
				$this->plan_link_back( $actor, $member, $edition, $id, $others, $linked, $lines, ! $dry_run );
			}

			if ( null !== $before && $before !== $id ) {
				if ( null === $id ) {
					$lines[] = $this->removed_sentence( $ref, $edition, ! $dry_run );
				}

				$this->plan_removal( $actor, $member, $before, $others, $lines, ! $dry_run );
			}
		}//end foreach

		$changed = array() !== $set || array() !== $removed || array() !== $others;

		if ( $changed && ! $dry_run ) {
			self::store( $ref->id, $map );

			foreach ( $others as $id => $back ) {
				self::store( $id, $back );
			}

			$this->record( $actor, $member, $set, $removed, $linked );
		}

		return array(
			'action'      => 'set_equivalents',
			'dry_run'     => $dry_run,
			'changed'     => $changed,
			'object'      => $ref->to_array(),
			'equivalents' => $this->in_order( $after ),
			'linked_back' => $linked,
			'summary'     => $changed ? $lines : array( $dry_run ? __( 'Nothing would change.', 'sitechorus' ) : __( 'Nothing changed.', 'sitechorus' ) ),
		);
	}

	/**
	 * Check the languages and posts of a request. A post the person may not
	 * read is answered as one that does not exist, so nobody learns from a
	 * refusal which language it is in.
	 *
	 * @param Actor  $actor   Actor.
	 * @param Member $member  The post as a member.
	 * @param array  $changes Post ID by language ID, null to remove.
	 * @phpstan-param array<string,int|null> $changes
	 * @return array<string,int|null>
	 * @throws ServiceError When a language or a post cannot be used.
	 */
	private function checked( Actor $actor, Member $member, array $changes ): array {
		if ( array() === $changes ) {
			$refusal = ServiceError::invalid( 'sitechorus_invalid_parameter', __( 'Name at least one language with the ID of its equivalent, or with nothing to remove it.', 'sitechorus' ), array( 'params' => array( 'body' => __( 'Send a language ID with a post ID, such as {"de-at": 123}.', 'sitechorus' ) ) ) );
			throw $refusal;
		}

		$versions = array_map( static fn ( Member $other ): int => $other->ref->id, $this->members->group_of( $member ) );
		$checked  = array();

		foreach ( $changes as $edition_id => $id ) {
			$edition = $this->registry->get( (string) $edition_id );

			if ( $edition->id === $member->edition ) {
				$refusal = self::unusable(
					$edition->id,
					/* translators: 1: Post, such as "The page "Contact"", 2: Language name. */
					sprintf( __( '%1$s is in %2$s itself. Name another language.', 'sitechorus' ), ucfirst( Labels::object( $member->ref ) ), $edition->name )
				);
				throw $refusal;
			}

			if ( null === $id ) {
				$checked[ $edition->id ] = null;
				continue;
			}

			$other = $this->members->objects()->get( ObjectRef::post( $id ) );

			if ( ! $this->policy->can_read( $actor, $other ) ) {
				$refusal = ContentObjects::missing( $other->ref );
				throw $refusal;
			}

			$language = ( new TranslatableTypes() )->includes( $other ) ? $this->members->edition_of( $other ) : null;

			if ( $language !== $edition->id ) {
				$refusal = self::unusable(
					$edition->id,
					null === $language
						/* translators: %d: Post ID. */
						? sprintf( __( 'Post %d is of a kind that is not translated, so it is in no language.', 'sitechorus' ), $id )
						/* translators: 1: Post ID, 2: Language name, 3: Language name. */
						: sprintf( __( 'Post %1$d is in %2$s, not %3$s.', 'sitechorus' ), $id, Labels::language( $language ), $edition->name )
				);
				throw $refusal;
			}

			if ( in_array( $id, $versions, true ) ) {
				$refusal = self::unusable( $edition->id, __( 'That post is a version of this page. Equivalents are other pages.', 'sitechorus' ) );
				throw $refusal;
			}

			$checked[ $edition->id ] = $id;
		}//end foreach

		return $checked;
	}

	/**
	 * The refusal of one entry of a request.
	 *
	 * @param string $edition Language ID.
	 * @param string $message Why it cannot be used.
	 * @return ServiceError
	 */
	private static function unusable( string $edition, string $message ): ServiceError {
		return ServiceError::invalid(
			'sitechorus_invalid_parameter',
			$message,
			array(
				'edition' => $edition,
				'params'  => array( $edition => $message ),
			)
		);
	}

	/**
	 * Give the other post this one as its equivalent in this post's
	 * language, unless it has one there already: an existing one is never
	 * replaced. Needs the right to edit the other post; without it the
	 * summary says that it does not lead back.
	 *
	 * @param Actor                                                        $actor   Actor.
	 * @param Member                                                       $member  This post.
	 * @param string                                                       $edition The other post's language.
	 * @param int                                                          $id      The other post.
	 * @param array<int,array<string,int>>                                 $others  Maps of other posts to store, extended.
	 * @param list<array{object:array{kind:string,id:int},edition:string}> $linked  The posts linked back, extended.
	 * @param array                                                        $lines   The summary, extended.
	 * @phpstan-param list<string> $lines
	 * @param bool                                                         $done    Whether it is the real call.
	 */
	private function plan_link_back( Actor $actor, Member $member, string $edition, int $id, array &$others, array &$linked, array &$lines, bool $done ): void {
		$theirs = self::of( $id )[ $member->edition ] ?? null;

		if ( $theirs === $member->ref->id ) {
			return;
		}

		$name = ucfirst( $this->name( $actor, $id ) );

		if ( null !== $theirs ) {
			/* translators: 1: Title in quotes, such as ""Shop B review"", 2: Language name, such as "German". */
			$lines[] = sprintf( __( '%1$s keeps the equivalent it already has in %2$s.', 'sitechorus' ), $name, Labels::language( $member->edition ) );
			return;
		}

		if ( ! $this->policy->can_edit_post( $actor, $id ) ) {
			/* translators: 1: Title in quotes, such as ""Shop B review"", 2: Title in quotes, such as ""Shop A review"". */
			$lines[] = sprintf( __( '%1$s does not lead back to %2$s, because you may not edit it.', 'sitechorus' ), $name, Labels::title( $member->ref ) );
			return;
		}

		$others[ $id ] = array( $member->edition => $member->ref->id ) + self::stored( $id );
		$linked[]      = array(
			'object'  => ObjectRef::post( $id )->to_array(),
			'edition' => $edition,
		);
		$lines[]       = $done
			/* translators: 1: Title in quotes, such as ""Shop B review"", 2: Title in quotes, such as ""Shop A review"", 3: Language name, such as "German". */
			? sprintf( __( '%1$s now has %2$s as its equivalent in %3$s.', 'sitechorus' ), $name, Labels::title( $member->ref ), Labels::language( $member->edition ) )
			/* translators: 1: Title in quotes, such as ""Shop B review"", 2: Title in quotes, such as ""Shop A review"", 3: Language name, such as "German". */
			: sprintf( __( '%1$s gets %2$s as its equivalent in %3$s.', 'sitechorus' ), $name, Labels::title( $member->ref ), Labels::language( $member->edition ) );
	}

	/**
	 * Take this post back from the map of a post that stops being its
	 * equivalent, only when that post points back to it. Needs the right to
	 * edit that post.
	 *
	 * @param Actor                        $actor  Actor.
	 * @param Member                       $member This post.
	 * @param int                          $id     The former equivalent.
	 * @param array<int,array<string,int>> $others Maps of other posts to store, extended.
	 * @param array                        $lines  The summary, extended.
	 * @phpstan-param list<string> $lines
	 * @param bool                         $done   Whether it is the real call.
	 */
	private function plan_removal( Actor $actor, Member $member, int $id, array &$others, array &$lines, bool $done ): void {
		$theirs = self::stored( $id );

		if ( ( $theirs[ $member->edition ] ?? null ) !== $member->ref->id ) {
			return;
		}

		$name = ucfirst( $this->name( $actor, $id ) );

		if ( ! $this->policy->can_edit_post( $actor, $id ) ) {
			/* translators: 1: Title in quotes, such as ""Shop B review"", 2: Title in quotes, such as ""Shop A review"". */
			$lines[] = sprintf( __( '%1$s still leads to %2$s, because you may not edit it.', 'sitechorus' ), $name, Labels::title( $member->ref ) );
			return;
		}

		unset( $theirs[ $member->edition ] );
		$others[ $id ] = $theirs;
		$lines[]       = $done
			/* translators: 1: Title in quotes, such as ""Shop B review"", 2: Title in quotes, such as ""Shop A review"". */
			? sprintf( __( '%1$s no longer leads back to %2$s.', 'sitechorus' ), $name, Labels::title( $member->ref ) )
			/* translators: 1: Title in quotes, such as ""Shop B review"", 2: Title in quotes, such as ""Shop A review"". */
			: sprintf( __( '%1$s would no longer lead back to %2$s.', 'sitechorus' ), $name, Labels::title( $member->ref ) );
	}

	/**
	 * "Set "Shop B review" as the equivalent of "Shop A review" in German
	 * (Austria)." The dry run says the same.
	 *
	 * @param Actor     $actor   Reader.
	 * @param ObjectRef $ref     The post.
	 * @param string    $edition Language ID.
	 * @param int       $id      Its equivalent.
	 * @return string
	 */
	private function set_sentence( Actor $actor, ObjectRef $ref, string $edition, int $id ): string {
		/* translators: 1: Title in quotes, such as ""Shop B review"", 2: Title in quotes, such as ""Shop A review"", 3: Language name, such as "German (Austria)". */
		return sprintf( __( 'Set %1$s as the equivalent of %2$s in %3$s.', 'sitechorus' ), $this->name( $actor, $id ), Labels::title( $ref ), Labels::language( $edition ) );
	}

	/**
	 * "Removed the equivalent of "Shop A review" in German (Austria)."
	 *
	 * @param ObjectRef $ref     The post.
	 * @param string    $edition Language ID.
	 * @param bool      $done    Whether it was removed (the real call).
	 * @return string
	 */
	private function removed_sentence( ObjectRef $ref, string $edition, bool $done ): string {
		return $done
			/* translators: 1: Title in quotes, such as ""Shop A review"", 2: Language name, such as "German (Austria)". */
			? sprintf( __( 'Removed the equivalent of %1$s in %2$s.', 'sitechorus' ), Labels::title( $ref ), Labels::language( $edition ) )
			/* translators: 1: Title in quotes, such as ""Shop A review"", 2: Language name, such as "German (Austria)". */
			: sprintf( __( 'Remove the equivalent of %1$s in %2$s.', 'sitechorus' ), Labels::title( $ref ), Labels::language( $edition ) );
	}

	/**
	 * Another post in a sentence: its title in quotes, or "post 12" when
	 * the person may not read it.
	 *
	 * @param Actor $actor Reader.
	 * @param int   $id    Post ID.
	 * @return string
	 */
	private function name( Actor $actor, int $id ): string {
		$ref  = ObjectRef::post( $id );
		$item = $this->members->objects()->find( $ref );

		return null !== $item && $this->policy->can_read( $actor, $item ) ? Labels::title( $ref ) : $ref->label();
	}

	/**
	 * One Activity line for the whole request, about the post.
	 *
	 * @param Actor                                                        $actor   Actor.
	 * @param Member                                                       $member  The post.
	 * @param array<string,int>                                            $set     Equivalents set, by language ID.
	 * @param array<string,int>                                            $removed Equivalents removed, by language ID.
	 * @param list<array{object:array{kind:string,id:int},edition:string}> $linked  The posts linked back.
	 */
	private function record( Actor $actor, Member $member, array $set, array $removed, array $linked ): void {
		$lines = array();

		foreach ( $set as $edition => $id ) {
			$lines[] = $this->set_sentence( Actor::system(), $member->ref, $edition, $id );
		}

		foreach ( array_keys( $removed ) as $edition ) {
			$lines[] = $this->removed_sentence( $member->ref, $edition, true );
		}

		if ( array() === $lines ) {
			// Only the other side changed: it leads back now.
			foreach ( $linked as $entry ) {
				$lines[] = $this->set_sentence( Actor::system(), ObjectRef::post( $entry['object']['id'] ), $member->edition, $member->ref->id );
			}
		}

		$editions = array( ...array_keys( $set ), ...array_keys( $removed ) );
		$language = 1 === count( $editions ) ? $editions[0] : $member->edition;

		$this->activity->record(
			$actor,
			'equivalents_set',
			implode( ' ', $lines ),
			$member->ref,
			$language,
			(string) $member->group,
			array(
				'equivalents' => $set + array_fill_keys( array_keys( $removed ), null ),
				'linked_back' => array_map( static fn ( array $entry ): int => $entry['object']['id'], $linked ),
			)
		);
	}

	/**
	 * Store a post's map, or delete the meta when nothing is left.
	 *
	 * @param int               $post_id Post ID.
	 * @param array<string,int> $map     Post ID by language ID.
	 */
	private static function store( int $post_id, array $map ): void {
		if ( array() === $map ) {
			delete_post_meta( $post_id, self::META );
			return;
		}

		update_post_meta( $post_id, self::META, $map );
	}

	/**
	 * A map in the order of the site's languages.
	 *
	 * @param array<string,int> $map Post ID by language ID.
	 * @return array<string,int>
	 */
	private function in_order( array $map ): array {
		$ordered = array();

		foreach ( $this->registry->all() as $edition ) {
			if ( isset( $map[ $edition->id ] ) ) {
				$ordered[ $edition->id ] = $map[ $edition->id ];
			}
		}

		return $ordered;
	}

	/**
	 * A post was deleted permanently: every map that names it loses that
	 * entry. Its own map went with its meta. Posts in the trash keep
	 * everything, as the switcher skips a page visitors cannot open.
	 *
	 * @param int $post_id Deleted post.
	 * @return int Number of posts whose map changed.
	 */
	public static function forget_post( int $post_id ): int {
		return self::forget( ';i:' . $post_id . ';', static fn ( array $map ): array => array_diff( $map, array( $post_id ) ) );
	}

	/**
	 * A language was deleted: the entries for it leave every map, so a new
	 * language with the same ID starts without them.
	 *
	 * @param string $edition Language ID.
	 * @return int Number of posts whose map changed.
	 */
	public static function forget_edition( string $edition ): int {
		return self::forget( 's:' . strlen( $edition ) . ':"' . $edition . '";i:', static fn ( array $map ): array => array_diff_key( $map, array( $edition => 0 ) ) );
	}

	/**
	 * Take entries out of every map that has them: finds the posts by a
	 * piece of the stored meta with one query, and writes as `set()` does,
	 * so caches stay right. Checks no rights per post and writes no
	 * Activity line: the delete did both.
	 *
	 * @param string   $stored Piece of the stored map.
	 * @param callable $keep   The map without the entries.
	 * @phpstan-param callable(array<string,int>):array<string,int> $keep
	 * @return int Number of posts whose map changed.
	 */
	private static function forget( string $stored, callable $keep ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cleanup after a delete: the rows of SiteChorus's own meta key, which is indexed.
		$ids     = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT post_id FROM %i WHERE meta_key = %s AND meta_value LIKE %s', $wpdb->postmeta, self::META, '%' . $wpdb->esc_like( $stored ) . '%' ) ) );
		$changed = 0;

		if ( array() !== $ids ) {
			update_meta_cache( 'post', $ids );
		}

		foreach ( $ids as $id ) {
			$map  = self::stored( $id );
			$left = $keep( $map );

			if ( $left !== $map ) {
				self::store( $id, $left );
				++$changed;
			}
		}

		return $changed;
	}
}
