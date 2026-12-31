<?php
/**
 * Lists posts and terms with their translation state.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Admin\Labels;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Jobs\AutoUpdateQueue;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Markets\MarketReasons;
use SiteChorus\Markets\MarketTerms;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Security\PolicyAction;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Storage\BaselinesTable;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Storage\JobItemsTable;
use SiteChorus\Storage\RecordsTable;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\Baseline;
use SiteChorus\Sync\Record;
use SiteChorus\Sync\SegmentedPost;
use SiteChorus\Sync\Tracking;
use SiteChorus\Sync\WordCounts;
use WP_Post;
use WP_Term;
use wpdb;

/**
 * Reads content and translation state for people and tools.
 *
 * The list holds existing posts and terms of translatable types (posts in
 * the trash and auto-drafts are left out), posts before terms, then by
 * ascending ID. Filters:
 *
 * - `edition` without `status`: objects whose own edition it is;
 * - `status` with `edition`: the originals (an unlinked object counts as the
 *   original of its own group) whose member in that edition has the status,
 *   so `edition=de&status=missing` is everything not yet in German, except
 *   what is left untranslated there on purpose (`left_untranslated`,
 *   `LeftUntranslated`). Tracked
 *   translations are `up_to_date` or `outdated` from the values cached in
 *   their record; nothing is compared while listing;
 * - `status=any` with `edition`: every such original, whatever the status
 *   of its member there (the Translations screen's "All");
 * - `conflicts=true` with `edition`: the originals whose member in that
 *   edition has parts edited by hand that need a decision; with a `status`
 *   both apply;
 * - `kind`, `post_type`, `taxonomy`, `search` and `include` (IDs) narrow
 *   the list;
 * - `modified_after` and `author` apply to posts only and limit the list to
 *   posts.
 *
 * A translation in the trash is no version of its original, as in Coverage
 * and when the page is translated (`TrashedVersions`): the original is
 * `missing` in that edition. An adapted version in the trash is one: it
 * keeps its language until a person restores it or deletes it permanently.
 *
 * Each object is checked with the permission policy, so a translator sees
 * published objects and the unpublished ones they can edit.
 */
final class ContentCatalog {

	public const STATUSES = array( TranslationState::STATUS_MISSING, TranslationState::STATUS_LEFT_UNTRANSLATED, TranslationState::STATUS_MARKET_PAGE, TranslationState::STATUS_DRAFT, TranslationState::STATUS_UNKNOWN_BASELINE, TranslationState::STATUS_OUTDATED, TranslationState::STATUS_UP_TO_DATE );

	/**
	 * The status filter that asks for every original, whatever the status of
	 * its member in the edition.
	 */
	public const STATUS_ANY = 'any';

	/**
	 * Most IDs one `include` filter takes.
	 */
	public const MAX_INCLUDE = 100;

	/**
	 * Post statuses left out of the list.
	 */
	private const SKIPPED_POST_STATUSES = array( 'auto-draft', 'trash', 'inherit' );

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
	 * Translatable types.
	 *
	 * @var TranslatableTypes
	 */
	private TranslatableTypes $types;

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Index table.
	 *
	 * @var IndexTable
	 */
	private IndexTable $index;

	/**
	 * Records table.
	 *
	 * @var RecordsTable
	 */
	private RecordsTable $records;

	/**
	 * Database connection.
	 *
	 * @var wpdb
	 */
	private wpdb $db;

	/**
	 * The types kept in their own language, read once.
	 *
	 * @var array{post:list<string>,term:list<string>}|null
	 */
	private ?array $kept = null;

	/**
	 * Create the reader.
	 *
	 * @param EditionRegistry|null   $registry Editions.
	 * @param Members|null           $members  Member loader.
	 * @param TranslatableTypes|null $types    Translatable types.
	 * @param Policy|null            $policy   Permission policy.
	 * @param IndexTable|null        $index    Index table.
	 * @param RecordsTable|null      $records  Records table.
	 */
	public function __construct( ?EditionRegistry $registry = null, ?Members $members = null, ?TranslatableTypes $types = null, ?Policy $policy = null, ?IndexTable $index = null, ?RecordsTable $records = null ) {
		global $wpdb;

		$this->registry = $registry ?? new EditionRegistry();
		$this->members  = $members ?? new Members( null, null, $this->registry );
		$this->types    = $types ?? new TranslatableTypes();
		$this->policy   = $policy ?? new Policy();
		$this->index    = $index ?? new IndexTable();
		$this->records  = $records ?? new RecordsTable();
		$this->db       = $wpdb;
	}

	/**
	 * One page of the list.
	 *
	 * @param Actor                          $actor   Actor.
	 * @param array<string,string>           $filters `kind`, `post_type`, `taxonomy`, `edition`, `status`, `conflicts` (`true`), `author` (user ID), `include` (IDs, separated by commas), `search`, `modified_after` (`Y-m-d H:i:s` UTC), `source_edition` (edition IDs, separated by commas: objects whose original is in one of them).
	 * @param int                            $limit   Items per page, 1 to 200.
	 * @param array{kind:string,id:int}|null $after   Position of the last item of the previous page.
	 * @param bool                           $words   Whether items count their words; callers that never show them leave them out (`words` null), so a post the background count has not reached is not segmented for them.
	 * @return array{items:list<array<string,mixed>>,next:?array{kind:string,id:int}}
	 */
	public function list( Actor $actor, array $filters, int $limit, ?array $after = null, bool $words = true ): array {
		$this->policy->require_action( $actor, PolicyAction::ReadContent );

		$filters = $this->checked_filters( $filters );
		$limit   = max( 1, min( 200, $limit ) );
		$found   = array();

		foreach ( ObjectRef::KINDS as $kind ) {
			if ( ! $this->kind_listed( $kind, $filters ) || ( null !== $after && ObjectRef::POST === $kind && ObjectRef::TERM === $after['kind'] ) ) {
				continue;
			}

			$last = null !== $after && $after['kind'] === $kind ? $after['id'] : 0;

			// Read one more readable object than needed, to know whether another page follows.
			$enough = count( $found ) > $limit;

			while ( ! $enough ) {
				$rows = $this->rows( $kind, $filters, $last, $limit + 1 );
				$ids  = array_column( $rows, 'id' );

				// Load the batch in one query each instead of one per object.
				if ( ObjectRef::POST === $kind ) {
					_prime_post_caches( $ids, true, true );
				} else {
					_prime_term_caches( $ids, true );
				}

				foreach ( $rows as $row ) {
					$last = $row['id'];
					$item = $this->members->objects()->find( new ObjectRef( $kind, $row['id'] ) );

					if ( null !== $item && $this->policy->can_read( $actor, $item ) ) {
						$found[] = array(
							'item' => $item,
							'row'  => $row,
						);

						$enough = count( $found ) > $limit;

						if ( $enough ) {
							break;
						}
					}
				}

				if ( count( $rows ) <= $limit ) {
					break;
				}
			}//end while
		}//end foreach

		$next = null;
		if ( count( $found ) > $limit ) {
			array_pop( $found );
			$last_item = end( $found )['item'];
			$next      = $last_item->ref->to_array();
		}

		return array(
			'items' => $this->describe_rows( $actor, $found, $words ),
			'next'  => $next,
		);
	}

	/**
	 * One object with its provenance and its group members per edition.
	 * Unlike the list, it says of each version and equivalent, and of the
	 * page or term that has its address in a market (`taken_by`), whether
	 * the actor may edit it (`editable`).
	 *
	 * @param Actor     $actor Actor.
	 * @param ObjectRef $ref   Object.
	 * @return array<string,mixed>
	 */
	public function get( Actor $actor, ObjectRef $ref ): array {
		$this->policy->require_action( $actor, PolicyAction::ReadContent );

		$item = $this->members->objects()->get( $ref );
		$this->policy->require_read( $actor, $item );

		$member = $this->members->of( $item );
		$meta   = GroupMeta::read( $ref );
		// A translation in the trash is no version, unless it is the object asked for.
		$group      = array_values( array_filter( $this->members->group_of( $member ), static fn ( Member $other ): bool => $other->ref->equals( $ref ) || ! TrashedVersions::in_trash( $other ) ) );
		$members    = array() === $group ? array( $member ) : $group;
		$by_edition = array();
		foreach ( $members as $other ) {
			$by_edition[ $other->edition ] = $other;
		}

		$records     = $this->records_of( $members );
		$translating = $this->translating( $ref->kind, $members );
		$queued      = $ref->is_post() ? self::queued_updates() : array();
		$editable    = $this->editable( $actor, $by_edition );
		$snapshots   = array();
		$per_edition = array();
		foreach ( $this->registry->all() as $edition ) {
			$other = $by_edition[ $edition->id ] ?? null;
			$entry = $this->market_entry( self::anchor_of( $member, $members ), $edition, $this->member_entry( $other, $records, $this->left_by( $item, $member, $by_edition, $edition->id ) ) );

			$per_edition[ $edition->id ] = array_slice( $entry, 0, 1, true ) + $this->member_names( $actor, $other ) + $entry + array( 'editable' => $editable[ $edition->id ] ?? false ) + $this->member_details( $other, $entry, $records, isset( $translating[ $edition->id ] ), $snapshots ) + array(
				'auto_update_queued' => null !== $other && ! $other->is_original() && ! $other->is_adaptation() && null !== $other->source_id && isset( $queued[ $edition->id ][ $other->source_id ] ),
			);
		}

		$own         = $records[ $ref->id ] ?? null;
		$baseline    = null !== $own && $ref->is_post() ? ( new BaselinesTable() )->find( $own->baseline_id ) : null;
		$per_edition = (object) $per_edition;
		$described   = $this->describe( $item, $member, $members, $records, $editable );

		$this->add_market_reasons( $actor, array( array( $ref, $per_edition ), array( $ref, $described['translations'] ) ) );
		$this->add_holder_links( $actor, array( $per_edition, $described['translations'] ) );

		return $described + array(
			'source_id'   => $member->source_id,
			'origin'      => $meta['origin'],
			'status'      => null === $member->group ? null : TranslationState::status_of( $member, $ref->is_post() ? $own : null ),
			'baseline'    => $baseline instanceof Baseline ? $baseline->describe() : null,
			'members'     => $per_edition,
			// Pages of other languages that stand for a post without being a version of it; terms have none.
			'equivalents' => (object) ( $ref->is_post() ? ( new Equivalents( $this->registry, $this->members, $this->policy ) )->describe( $actor, $ref->id ) : array() ),
		);
	}

	/**
	 * The newest posts of a type written in a language that the actor may
	 * read, for a select: their titles by ID, the newest first. Reads only
	 * the posts, nothing of their versions.
	 *
	 * @param Actor  $actor     Actor.
	 * @param string $post_type Post type.
	 * @param string $edition   Language ID.
	 * @param int    $limit     Most posts.
	 * @return array<int,string> Title as plain text by post ID.
	 * @throws ServiceError When the permission or a filter does not allow it.
	 */
	public function newest( Actor $actor, string $post_type, string $edition, int $limit ): array {
		$this->policy->require_action( $actor, PolicyAction::ReadContent );

		$filters = $this->checked_filters(
			array(
				'kind'      => ObjectRef::POST,
				'post_type' => $post_type,
				'edition'   => $edition,
			)
		);
		$titles  = array();
		$before  = PHP_INT_MAX;

		// Read on past the posts the actor may not read.
		do {
			$ids = array_column( $this->rows( ObjectRef::POST, $filters, 0, $limit, $before ), 'id' );
			_prime_post_caches( $ids, false, false );

			foreach ( $ids as $id ) {
				$before = $id;
				$item   = $this->members->objects()->find( ObjectRef::post( $id ) );

				if ( null !== $item && $this->policy->can_read( $actor, $item ) ) {
					$titles[ $id ] = (string) Labels::plain_title( $item );
				}
			}

			$more = count( $ids ) === $limit && count( $titles ) < $limit;
		} while ( $more );

		return array_slice( $titles, 0, $limit, true );
	}

	/**
	 * Words in a text, after removing markup and shortcodes.
	 *
	 * @param string $text Text or HTML.
	 * @return int
	 */
	public static function count_words( string $text ): int {
		$plain = wp_strip_all_tags( strip_shortcodes( $text ) );
		$count = preg_match_all( "/[\\p{L}\\p{N}][\\p{L}\\p{N}\\p{M}'’_-]*/u", html_entity_decode( $plain, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );

		return false === $count ? 0 : $count;
	}

	/**
	 * Validate the filters.
	 *
	 * @param array<string,string> $filters Filters.
	 * @return array<string,string>
	 * @throws ServiceError When a filter is unknown or two do not combine.
	 */
	private function checked_filters( array $filters ): array {
		$filters = array_filter( $filters, static fn ( string $value ): bool => '' !== $value );
		$kind    = $filters['kind'] ?? null;

		if ( null !== $kind && ! in_array( $kind, ObjectRef::KINDS, true ) ) {
			$refusal = $this->invalid_filter( __( 'The kind is "post" or "term".', 'sitechorus' ), 'kind' );
			throw $refusal;
		}

		if ( isset( $filters['post_type'] ) && ( isset( $filters['taxonomy'] ) || ObjectRef::TERM === $kind ) ) {
			$refusal = $this->unsupported( __( 'A post type filter lists posts, so it cannot be combined with terms or a taxonomy.', 'sitechorus' ), array( 'post_type', isset( $filters['taxonomy'] ) ? 'taxonomy' : 'kind' ) );
			throw $refusal;
		}

		if ( isset( $filters['taxonomy'] ) && ObjectRef::POST === $kind ) {
			$refusal = $this->unsupported( __( 'A taxonomy filter lists terms, so it cannot be combined with posts.', 'sitechorus' ), array( 'taxonomy', 'kind' ) );
			throw $refusal;
		}

		if ( isset( $filters['modified_after'] ) && ( ObjectRef::TERM === $kind || isset( $filters['taxonomy'] ) ) ) {
			$refusal = $this->unsupported( __( 'Terms have no modification time, so "modified_after" works for posts only.', 'sitechorus' ), array( 'modified_after', isset( $filters['taxonomy'] ) ? 'taxonomy' : 'kind' ) );
			throw $refusal;
		}

		$filters = $this->checked_post_filters( $filters, $kind );

		if ( isset( $filters['post_type'] ) && ! $this->types->is_post_type( $filters['post_type'] ) ) {
			/* translators: %s: Post type name. */
			$refusal = $this->invalid_filter( sprintf( __( 'Posts of the type "%s" are not translated.', 'sitechorus' ), $filters['post_type'] ), 'post_type' );
			throw $refusal;
		}

		if ( isset( $filters['taxonomy'] ) && ! $this->types->is_taxonomy( $filters['taxonomy'] ) ) {
			/* translators: %s: Taxonomy name. */
			$refusal = $this->invalid_filter( sprintf( __( 'Terms of the taxonomy "%s" are not translated.', 'sitechorus' ), $filters['taxonomy'] ), 'taxonomy' );
			throw $refusal;
		}

		if ( isset( $filters['status'] ) ) {
			if ( ! in_array( $filters['status'], array_merge( self::STATUSES, array( self::STATUS_ANY ) ), true ) ) {
				/* translators: %s: Allowed values, separated by commas. */
				$refusal = $this->invalid_filter( sprintf( __( 'The status is one of: %s.', 'sitechorus' ), implode( ', ', array_merge( self::STATUSES, array( self::STATUS_ANY ) ) ) ), 'status' );
				throw $refusal;
			}

			if ( ! isset( $filters['edition'] ) ) {
				$refusal = $this->invalid_filter( __( 'A status filter asks about translations into one language. Name it with "edition".', 'sitechorus' ), 'status' );
				throw $refusal;
			}
		}

		if ( isset( $filters['conflicts'] ) && ! isset( $filters['edition'] ) ) {
			$refusal = $this->invalid_filter( __( 'The "conflicts" filter asks about translations into one language. Name it with "edition".', 'sitechorus' ), 'conflicts' );
			throw $refusal;
		}

		if ( isset( $filters['include'] ) ) {
			$filters['include'] = $this->checked_ids( $filters['include'] );
		}

		if ( isset( $filters['edition'] ) ) {
			$this->registry->get( $filters['edition'] );
		}

		if ( isset( $filters['source_edition'] ) ) {
			$filters['source_edition'] = $this->checked_editions( $filters['source_edition'] );
		}

		return $filters;
	}

	/**
	 * Check a `source_edition` filter: edition IDs separated by commas, the
	 * main language as much as any other.
	 *
	 * @param string $value Filter value.
	 * @return string The IDs, separated by commas.
	 * @throws ServiceError `sitechorus_edition_not_found` for a language the site does not have.
	 */
	private function checked_editions( string $value ): string {
		$ids = array();

		foreach ( explode( ',', $value ) as $id ) {
			$id = trim( $id );

			if ( '' !== $id ) {
				$ids[ $id ] = $this->registry->get( $id )->id;
			}
		}

		if ( array() === $ids ) {
			$refusal = $this->invalid_filter( __( 'Name the languages of the originals by their IDs, separated by commas, for example "de,en".', 'sitechorus' ), 'source_edition' );
			throw $refusal;
		}

		return implode( ',', $ids );
	}

	/**
	 * Check the filters that only posts have: `conflicts` (parts edited by
	 * hand belong to post translations) and `author`. Both limit the list
	 * to posts, so they refuse terms and taxonomies.
	 *
	 * @param array<string,string> $filters Filters.
	 * @param string|null          $kind    The `kind` filter.
	 * @return array<string,string>
	 * @throws ServiceError When a value is wrong or the filter is combined with terms.
	 */
	private function checked_post_filters( array $filters, ?string $kind ): array {
		if ( isset( $filters['conflicts'] ) ) {
			$value = strtolower( $filters['conflicts'] );

			if ( ! in_array( $value, array( 'true', '1', 'false', '0' ), true ) ) {
				$refusal = $this->invalid_filter( __( 'The "conflicts" filter is true or false.', 'sitechorus' ), 'conflicts' );
				throw $refusal;
			}

			if ( in_array( $value, array( 'false', '0' ), true ) ) {
				unset( $filters['conflicts'] );
			} else {
				$filters['conflicts'] = 'true';
			}
		}

		if ( isset( $filters['author'] ) && ( ! ctype_digit( $filters['author'] ) || (int) $filters['author'] < 1 ) ) {
			$refusal = $this->invalid_filter( __( 'The author is a user ID, a positive whole number.', 'sitechorus' ), 'author' );
			throw $refusal;
		}

		foreach ( array(
			'conflicts' => __( 'Only translations of posts have parts edited by hand, so "conflicts" works for posts only.', 'sitechorus' ),
			'author'    => __( 'Terms have no author, so "author" works for posts only.', 'sitechorus' ),
		) as $name => $message ) {
			if ( isset( $filters[ $name ] ) && ( ObjectRef::TERM === $kind || isset( $filters['taxonomy'] ) ) ) {
				$refusal = $this->unsupported( $message, array( $name, isset( $filters['taxonomy'] ) ? 'taxonomy' : 'kind' ) );
				throw $refusal;
			}
		}

		return $filters;
	}

	/**
	 * Check an `include` filter: IDs separated by commas, at most
	 * `MAX_INCLUDE`.
	 *
	 * @param string $value Filter value.
	 * @return string The IDs, separated by commas.
	 * @throws ServiceError When an ID is not a positive whole number or there are too many.
	 */
	private function checked_ids( string $value ): string {
		$ids = array();

		foreach ( explode( ',', $value ) as $id ) {
			$id = trim( $id );

			if ( '' === $id ) {
				continue;
			}

			if ( ! ctype_digit( $id ) || (int) $id < 1 ) {
				$refusal = $this->invalid_filter( __( 'List the IDs to include as positive whole numbers separated by commas, for example "12,41".', 'sitechorus' ), 'include' );
				throw $refusal;
			}

			$ids[ (int) $id ] = (int) $id;
		}

		if ( array() === $ids || count( $ids ) > self::MAX_INCLUDE ) {
			/* translators: %d: Most IDs. */
			$refusal = $this->invalid_filter( sprintf( __( 'List between 1 and %d IDs to include.', 'sitechorus' ), self::MAX_INCLUDE ), 'include' );
			throw $refusal;
		}

		return implode( ',', $ids );
	}

	/**
	 * Whether a kind of object can match the filters.
	 *
	 * @param string               $kind    `post` or `term`.
	 * @param array<string,string> $filters Checked filters.
	 * @return bool
	 */
	private function kind_listed( string $kind, array $filters ): bool {
		if ( isset( $filters['kind'] ) ) {
			return $filters['kind'] === $kind;
		}

		if ( ObjectRef::POST === $kind ) {
			return ! isset( $filters['taxonomy'] );
		}

		return ! isset( $filters['post_type'] ) && ! isset( $filters['modified_after'] ) && ! isset( $filters['conflicts'] ) && ! isset( $filters['author'] );
	}

	/**
	 * Candidate rows of one kind after an ID, in ID order; with `$before`
	 * those below that ID, the highest first.
	 *
	 * @param string               $kind    `post` or `term`.
	 * @param array<string,string> $filters Checked filters.
	 * @param int                  $after   Last ID seen.
	 * @param int                  $limit   Maximum rows.
	 * @param int|null             $before  Read down from this ID instead.
	 * @return list<array{id:int,edition:string,group:string,role:string}>
	 */
	private function rows( string $kind, array $filters, int $after, int $limit, ?int $before = null ): array {
		$db    = $this->db;
		$main  = $this->registry->main()->id;
		$index = $this->index->name();
		$post  = ObjectRef::POST === $kind;
		$types = $post ? $this->types->post_types() : $this->types->taxonomies();

		if ( isset( $filters['post_type'] ) ) {
			$types = array( $filters['post_type'] );
		} elseif ( isset( $filters['taxonomy'] ) ) {
			$types = array( $filters['taxonomy'] );
		}

		if ( array() === $types ) {
			return array();
		}

		$edition = (string) $db->prepare( 'COALESCE(i.edition, %s)', $main );
		$columns = $edition . " AS edition, COALESCE(i.group_id, '') AS group_id, COALESCE(i.role, '') AS role ";
		$where   = array();

		if ( $post ) {
			$select  = 'SELECT p.ID AS id, ' . $columns . $db->prepare( 'FROM %i AS p LEFT JOIN %i AS i ON i.object_type = %s AND i.object_id = p.ID', $db->posts, $index, $kind );
			$id      = 'p.ID';
			$where[] = 'p.post_type IN (' . $this->in_list( $types ) . ')';
			$where[] = 'p.post_status NOT IN (' . $this->in_list( self::SKIPPED_POST_STATUSES ) . ')';

			if ( isset( $filters['search'] ) ) {
				$where[] = (string) $db->prepare( 'p.post_title LIKE %s', '%' . $db->esc_like( $filters['search'] ) . '%' );
			}

			if ( isset( $filters['modified_after'] ) ) {
				$where[] = (string) $db->prepare( 'p.post_modified_gmt > %s', $filters['modified_after'] );
			}

			if ( isset( $filters['author'] ) ) {
				$where[] = (string) $db->prepare( 'p.post_author = %d', (int) $filters['author'] );
			}
		} else {
			$select  = 'SELECT tt.term_id AS id, ' . $columns . $db->prepare( 'FROM %i AS tt INNER JOIN %i AS t ON t.term_id = tt.term_id LEFT JOIN %i AS i ON i.object_type = %s AND i.object_id = tt.term_id', $db->term_taxonomy, $db->terms, $index, $kind );
			$id      = 'tt.term_id';
			$where[] = 'tt.taxonomy IN (' . $this->in_list( $types ) . ')';

			if ( isset( $filters['search'] ) ) {
				$where[] = (string) $db->prepare( 't.name LIKE %s', '%' . $db->esc_like( $filters['search'] ) . '%' );
			}
		}//end if

		$where[] = $id . ( null === $before ? $db->prepare( ' > %d', $after ) : $db->prepare( ' < %d', $before ) );

		if ( isset( $filters['include'] ) ) {
			$include = array_map( 'intval', explode( ',', $filters['include'] ) );
			$where[] = $id . $db->prepare( ' IN (' . implode( ', ', array_fill( 0, count( $include ), '%d' ) ) . ')', ...$include );
		}

		if ( isset( $filters['edition'] ) && ! isset( $filters['status'] ) && ! isset( $filters['conflicts'] ) ) {
			$where[] = $edition . $db->prepare( ' = %s', $filters['edition'] );
		}

		if ( isset( $filters['edition'] ) && ( isset( $filters['status'] ) || isset( $filters['conflicts'] ) ) ) {
			$where[] = $this->status_condition( $kind, $filters['status'] ?? self::STATUS_ANY, $filters['edition'], $edition );
		}

		if ( isset( $filters['conflicts'], $filters['edition'] ) ) {
			$where[] = $this->conflicts_condition( $filters['edition'] );
		}

		if ( isset( $filters['source_edition'] ) ) {
			// The language of the object's original: its own for an original or an unlinked object, else its group's original's.
			$original = (string) $db->prepare( 'SELECT o.edition FROM %i AS o WHERE o.object_type = %s AND o.group_id = i.group_id AND o.role = %s LIMIT 1', $index, $kind, GroupMeta::ROLE_ORIGINAL );
			$where[]  = "(CASE WHEN COALESCE(i.group_id, '') = '' OR i.role = " . $db->prepare( '%s', GroupMeta::ROLE_ORIGINAL ) . " THEN {$edition} ELSE ({$original}) END) IN (" . $this->in_list( explode( ',', $filters['source_edition'] ) ) . ')';
		}

		$sql = $select . ' WHERE ' . implode( ' AND ', $where ) . " ORDER BY {$id} " . ( null === $before ? 'ASC ' : 'DESC ' ) . $db->prepare( 'LIMIT %d', $limit );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads one page of candidate rows.
		$rows = $db->get_results( $sql, ARRAY_A );

		return array_map(
			static fn ( array $row ): array => array(
				'id'      => (int) $row['id'],
				'edition' => (string) $row['edition'],
				'group'   => (string) $row['group_id'],
				'role'    => (string) $row['role'],
			),
			is_array( $rows ) ? array_values( $rows ) : array()
		);
	}

	/**
	 * SQL condition for originals whose member in the target edition has a status.
	 *
	 * @param string $kind    `post` or `term`.
	 * @param string $status  One of `STATUSES`.
	 * @param string $target  Target edition ID.
	 * @param string $edition SQL expression of the object's own edition.
	 * @return string
	 */
	private function status_condition( string $kind, string $status, string $target, string $edition ): string {
		$db    = $this->db;
		$index = $this->index->name();

		// An original, or an unlinked object (the original of its own group), not in the target edition itself.
		$original = $db->prepare( "(COALESCE(i.role, '') = %s OR COALESCE(i.group_id, '') = '') AND ", GroupMeta::ROLE_ORIGINAL ) . $edition . $db->prepare( ' <> %s', $target );
		$member   = (string) $db->prepare( 'SELECT 1 FROM %i AS m WHERE m.object_type = %s AND m.group_id = i.group_id AND m.edition = %s', $index, $kind, $target );

		if ( ObjectRef::POST === $kind ) {
			// A translation in the trash is no version; an adapted version in the trash keeps its language.
			$member .= $db->prepare( " AND (m.role = %s OR NOT EXISTS (SELECT 1 FROM %i AS mt WHERE mt.ID = m.object_id AND mt.post_status = 'trash'))", GroupMeta::ROLE_ADAPTATION, $db->posts );
		}

		if ( self::STATUS_ANY === $status ) {
			// Also the unlinked objects written in the edition itself, so a list of it can link them.
			return "(({$original}) OR (COALESCE(i.group_id, '') = '' AND " . $edition . $db->prepare( ' = %s))', $target );
		}

		if ( in_array( $status, array( TranslationState::STATUS_MISSING, TranslationState::STATUS_LEFT_UNTRANSLATED, TranslationState::STATUS_MARKET_PAGE ), true ) ) {
			// Left untranslated on purpose: the post is kept only in its own language, the object is marked for the edition, or its type is kept in its own language.
			$post         = ObjectRef::POST === $kind;
			$this->kept ??= LeftUntranslated::kept_types();
			$left         = '(' . ( $post ? $db->prepare( "COALESCE(i.role, '') = %s OR ", GroupMeta::ROLE_MARKET_ONLY ) : '' ) . ( $post ? 'p.ID' : 'tt.term_id' ) . ' IN (' . $db->prepare( 'SELECT lu.%i FROM %i AS lu WHERE lu.meta_key = %s AND lu.meta_value = %s', $post ? 'post_id' : 'term_id', $post ? $db->postmeta : $db->termmeta, LeftUntranslated::META, $target ) . ') OR ' . ( $post ? 'p.post_type' : 'tt.taxonomy' ) . ' IN (' . $this->in_list( $this->kept[ $kind ] ) . ')';
			$document     = $this->registry->document();
			$market       = $document->find( $target );
			$stand_ins    = null === $market || ! MarketPages::uses_market_pages( $market, $document ) ? array() : MarketPages::stand_ins( $market, $document, true );
			// A language that shows market pages leaves out the posts whose type is not shown as market pages, those left out of it, and every term whose archive it does not show.
			$left .= match ( true ) {
				array() === $stand_ins => ')',
				$post => ' OR p.post_type NOT IN (' . $this->in_list( MarketPages::types() ) . ') OR p.ID IN (' . $db->prepare( 'SELECT nm.post_id FROM %i AS nm WHERE nm.meta_key = %s AND nm.meta_value = %s', $db->postmeta, MarketPages::MARK, $target ) . '))',
				default => ' OR 1 = 1)',
			};
			$shown = match ( true ) {
				null === $market => null,
				$post => MarketPages::status_condition( $market, $document, 'p', 'i', $index, $db->posts ),
				default => MarketTerms::status_condition( $market, $document, 't', 'tt', 'i' ),
			};
			$taken = null === $shown || null === $market || ! $post ? null : MarketPages::status_condition( $market, $document, 'p', 'i', $index, $db->posts, true );
			$none  = "{$original} AND (COALESCE(i.group_id, '') = '' OR NOT EXISTS ({$member}))";

			// Nor does it show a post whose address there another page has.
			$left = null === $taken ? $left : "({$left} OR {$taken})";

			// A market page is one, marked or not: visitors see it there (`LeftUntranslated::by()`).
			return match ( $status ) {
				TranslationState::STATUS_LEFT_UNTRANSLATED => "{$none} AND {$left}" . ( null === $shown ? '' : " AND NOT {$shown}" ),
				TranslationState::STATUS_MARKET_PAGE => null === $shown ? '1 = 0' : "{$none} AND {$shown}",
				default => "{$none} AND NOT {$left}" . ( null === $shown ? '' : " AND NOT {$shown}" ),
			};
		}//end if

		if ( ObjectRef::TERM === $kind && TranslationState::STATUS_UP_TO_DATE === $status ) {
			// Term translations have no versions to compare and no publication state: a member is always `up_to_date`.
			return "{$original} AND i.group_id <> '' AND EXISTS ({$member})";
		}

		if ( ObjectRef::TERM === $kind ) {
			return '1 = 0';
		}

		// Published members are Not checked yet without a baseline, else outdated or up to date as cached in their record.
		$tracked = match ( $status ) {
			TranslationState::STATUS_DRAFT => (string) $db->prepare( "mp.post_status <> 'publish' AND (mp.post_status <> 'trash' OR m.role = %s)", GroupMeta::ROLE_ADAPTATION ),
			TranslationState::STATUS_UNKNOWN_BASELINE => "mp.post_status = 'publish' AND COALESCE(r.baseline_id, '') = ''",
			TranslationState::STATUS_OUTDATED => "mp.post_status = 'publish' AND r.baseline_id <> '' AND r.needs_update = 1",
			default => "mp.post_status = 'publish' AND r.baseline_id <> '' AND r.needs_update = 0",
		};

		$with_post = (string) $db->prepare(
			'SELECT 1 FROM %i AS m INNER JOIN %i AS mp ON mp.ID = m.object_id LEFT JOIN %i AS r ON r.target_id = m.object_id WHERE m.object_type = %s AND m.group_id = i.group_id AND m.edition = %s AND ',
			$index,
			$db->posts,
			$this->records->name(),
			$kind,
			$target
		) . $tracked;

		return "{$original} AND i.group_id <> '' AND EXISTS ({$with_post})";
	}

	/**
	 * SQL condition for originals whose post member in the target edition
	 * has open decisions: a tracked translation whose record counts parts
	 * edited by hand that need a decision.
	 *
	 * @param string $target Target edition ID.
	 * @return string
	 */
	private function conflicts_condition( string $target ): string {
		$db = $this->db;

		return "i.group_id <> '' AND EXISTS (" . $db->prepare(
			"SELECT 1 FROM %i AS m INNER JOIN %i AS mp ON mp.ID = m.object_id AND (mp.post_status <> 'trash' OR m.role = %s) INNER JOIN %i AS r ON r.target_id = m.object_id WHERE m.object_type = 'post' AND m.group_id = i.group_id AND m.edition = %s AND r.baseline_id <> '' AND r.conflicts > 0",
			$this->index->name(),
			$db->posts,
			GroupMeta::ROLE_ADAPTATION,
			$this->records->name(),
			$target
		) . ')';
	}

	/**
	 * List items for found rows, loading the groups' members in one query.
	 *
	 * @param Actor                                                                                     $actor Reader.
	 * @param list<array{item:ContentObject,row:array{id:int,edition:string,group:string,role:string}}> $found Found objects.
	 * @param bool                                                                                      $words Whether items count their words.
	 * @return list<array<string,mixed>>
	 */
	private function describe_rows( Actor $actor, array $found, bool $words = true ): array {
		$groups = array();

		foreach ( $found as $entry ) {
			if ( '' !== $entry['row']['group'] ) {
				$groups[ $entry['item']->ref->kind ][ $entry['row']['group'] ] = true;
			}
		}

		$by_group = $this->group_members( $groups );
		$all      = array();

		foreach ( $by_group[ ObjectRef::POST ] ?? array() as $members ) {
			$all = array_merge( $all, $members );
		}

		$records = $this->records_of( $all );
		$items   = array();

		// Market statuses read the groups and marks of the listed posts, and what the archives of the listed terms show, in one batch each.
		if ( array() !== MarketPages::markets( $this->registry->document() ) ) {
			$posts = array();
			$terms = array();

			foreach ( $found as $entry ) {
				$ref    = $entry['item']->ref;
				$object = $ref->is_post() ? get_post( $ref->id ) : get_term( $ref->id );

				if ( $object instanceof WP_Post ) {
					$posts[] = $object;
				} elseif ( $object instanceof WP_Term ) {
					$terms[] = $object;
				}
			}

			( new MarketPages() )->prime( $posts );
			MarketTerms::note( $terms );
		}

		$lists = array();

		foreach ( $found as $entry ) {
			$item   = $entry['item'];
			$row    = $entry['row'];
			$member = new Member( $item->ref, $item->type, $row['edition'], '' === $row['group'] ? null : $row['group'], '' === $row['role'] ? null : $row['role'], null, $item->created, $item->is_published() );

			$described = $this->describe( $item, $member, $by_group[ $item->ref->kind ][ $row['group'] ] ?? array( $member ), $records, null, $words );
			$items[]   = $described;
			$lists[]   = array( $item->ref, $described['translations'] );
		}

		$this->add_market_reasons( $actor, $lists );

		return $items;
	}

	/**
	 * Say in every entry that is left untranslated by a market why it is
	 * (`market_reason`), and which page or term has the address there
	 * (`taken_by`), for all entries of a list at once
	 * (`Markets\MarketReasons::of()`).
	 *
	 * @param Actor $actor Reader.
	 * @param array $lists Each object with its entries by edition ID, which are changed in place.
	 * @phpstan-param list<array{ObjectRef,object}> $lists
	 */
	private function add_market_reasons( Actor $actor, array $lists ): void {
		$document = $this->registry->document();
		$pairs    = array();

		foreach ( $lists as $index => list( $ref, $entries ) ) {
			foreach ( get_object_vars( $entries ) as $edition => $entry ) {
				$market = LeftUntranslated::BY_MARKET === $entry['left_untranslated_by'] ? $document->find( (string) $edition ) : null;

				if ( null !== $market ) {
					$pairs[ $index . '|' . $edition ] = array( $ref, $market );
				}
			}
		}

		foreach ( array() === $pairs ? array() : MarketReasons::of( $actor, $pairs, $document ) as $key => $reason ) {
			list( $index, $edition ) = explode( '|', $key, 2 );

			$entries             = $lists[ (int) $index ][1];
			$entries->{$edition} = array_merge( $entries->{$edition}, $reason );
		}
	}

	/**
	 * Say of each page or term that has an entry's address in a market
	 * (`taken_by`) whether the reader may edit it (`editable`) and where its
	 * page is (`view`), as the view of one object says it of each version,
	 * so a link leads to its edit screen only where that opens for the
	 * reader. Only the view of one object does this: no row of a list costs
	 * a check.
	 *
	 * @param Actor $actor Reader.
	 * @param array $lists Entries by edition ID, which are changed in place.
	 * @phpstan-param list<object> $lists
	 */
	private function add_holder_links( Actor $actor, array $lists ): void {
		foreach ( $lists as $entries ) {
			foreach ( get_object_vars( $entries ) as $edition => $entry ) {
				$taken = $entry['taken_by'] ?? null;

				if ( ! is_array( $taken ) ) {
					continue;
				}

				$holder = new ObjectRef( (string) $taken['kind'], (int) $taken['id'] );
				$link   = $holder->is_post()
					? ( 'publish' === get_post_status( $holder->id ) ? get_permalink( $holder->id ) : false )
					: get_term_link( $holder->id );

				$entry['taken_by']   = $taken + array(
					'editable' => $this->policy->can_edit( $actor, $holder ),
					'view'     => is_string( $link ) ? $link : null,
				);
				$entries->{$edition} = $entry;
			}
		}
	}

	/**
	 * Members of groups from the index, with the publication state of
	 * posts, translations in the trash left out (an adapted version in the
	 * trash stays, `TrashedVersions`).
	 *
	 * @param array<string,array<string,bool>> $groups Group IDs by kind.
	 * @return array<string,array<string,list<Member>>>
	 */
	private function group_members( array $groups ): array {
		$db      = $this->db;
		$members = array();

		foreach ( $groups as $kind => $ids ) {
			$list = $this->in_list( array_map( 'strval', array_keys( $ids ) ) );

			$sql = $db->prepare( "SELECT i.object_id, i.subtype, i.edition, i.group_id, i.role, p.post_status FROM %i AS i LEFT JOIN %i AS p ON i.object_type = 'post' AND p.ID = i.object_id WHERE i.object_type = %s AND i.group_id IN ", $this->index->name(), $db->posts, $kind ) . '(' . $list . ') ORDER BY i.object_id';

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own index table.
			$rows = $db->get_results( $sql, ARRAY_A );

			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				if ( 'trash' === $row['post_status'] && ! in_array( $row['role'], array( GroupMeta::ROLE_ORIGINAL, GroupMeta::ROLE_ADAPTATION ), true ) ) {
					continue;
				}

				$members[ $kind ][ (string) $row['group_id'] ][] = new Member(
					new ObjectRef( $kind, (int) $row['object_id'] ),
					(string) $row['subtype'],
					(string) $row['edition'],
					(string) $row['group_id'],
					'' === (string) $row['role'] ? null : (string) $row['role'],
					null,
					'',
					ObjectRef::TERM === $kind || 'publish' === $row['post_status']
				);
			}
		}//end foreach

		return $members;
	}

	/**
	 * An object as a list item.
	 *
	 * @param ContentObject           $item     Object.
	 * @param Member                  $member   The object as a member.
	 * @param Member[]                $members  Members of its group, including itself.
	 * @param array<int,Record>       $records  Records of tracked post translations, by post ID.
	 * @param array<string,bool>|null $editable For the view of one object, whether the reader may edit each edition's member (`editable()`); lists leave it out, so no row costs a check.
	 * @param bool                    $words    Whether to count its words; `words` is null without them.
	 * @phpstan-param list<Member> $members
	 * @return array<string,mixed>
	 */
	private function describe( ContentObject $item, Member $member, array $members, array $records, ?array $editable = null, bool $words = true ): array {
		$by_edition = array();
		foreach ( $members as $other ) {
			$by_edition[ $other->edition ] = $other;
		}

		$translations = array();
		foreach ( $this->registry->all() as $edition ) {
			if ( $edition->id !== $member->edition ) {
				$entry = $this->market_entry( self::anchor_of( $member, $members ), $edition, $this->member_entry( $by_edition[ $edition->id ] ?? null, $records, $this->left_by( $item, $member, $by_edition, $edition->id ) ) );

				$entry['changed_parts'] = self::stored_parts( $by_edition[ $edition->id ] ?? null, $entry, $records );

				$translations[ $edition->id ] = null === $editable ? $entry : $entry + array( 'editable' => $editable[ $edition->id ] ?? false );
			}
		}

		$post = $item->ref->is_post() ? get_post( $item->ref->id ) : null;
		$term = $item->ref->is_post() ? null : get_term( $item->ref->id );

		return array(
			'id'           => $item->ref->id,
			'kind'         => $item->ref->kind,
			'type'         => $item->type,
			'title'        => Labels::plain_text( $item->title ),
			'edition'      => $member->edition,
			'group'        => $member->group,
			'role'         => $member->role,
			'post_status'  => $item->ref->is_post() ? $item->status : null,
			'modified_at'  => $post instanceof WP_Post ? self::timestamp( $post->post_modified_gmt ) : null,
			'words'        => ! $words ? null : ( $post instanceof WP_Post
				? WordCounts::of( $post )
				: ( $term instanceof WP_Term ? WordCounts::of_term( $term ) : 0 ) ),
			'links'        => $this->links( $item ),
			'translations' => (object) $translations,
		);
	}

	/**
	 * A group member, or a missing one, per edition, with whether work is
	 * outstanding and its open decisions.
	 *
	 * @param Member|null       $member  Member in the edition, or null.
	 * @param array<int,Record> $records Records of tracked post translations, by post ID.
	 * @param string|null       $left    Why a missing member is left untranslated on purpose (`LeftUntranslated::REASONS`), null when it is missing.
	 * @return array{id:?int,role:?string,status:?string,needs_update:bool,conflicts:int,left_untranslated_by:?string,market_reason:?string,taken_by:?array{kind:string,id:int,edition:string,title:string},url:?string}
	 */
	private function member_entry( ?Member $member, array $records, ?string $left = null ): array {
		if ( null === $member ) {
			return array(
				'id'                   => null,
				'role'                 => null,
				'status'               => null === $left ? TranslationState::STATUS_MISSING : TranslationState::STATUS_LEFT_UNTRANSLATED,
				'needs_update'         => false,
				'conflicts'            => 0,
				'left_untranslated_by' => $left,
				...MarketReasons::NONE,
				'url'                  => null,
			);
		}

		$record  = $member->ref->is_post() && ! $member->is_original() ? ( $records[ $member->ref->id ] ?? null ) : null;
		$tracked = null !== $record && $record->has_baseline();

		return array(
			'id'                   => $member->ref->id,
			'role'                 => $member->role,
			'status'               => null === $member->group ? null : TranslationState::status_of( $member, $record ),
			'needs_update'         => $tracked && $record->needs_update,
			'conflicts'            => $tracked ? $record->conflicts : 0,
			'left_untranslated_by' => null,
			...MarketReasons::NONE,
			'url'                  => null,
		);
	}

	/**
	 * The parts an outdated translation needs, as its record kept them when
	 * it was last compared (`Sync\Tracking::store()`), so a list reads them
	 * without comparing anything: "Outdated · 3 parts". Null for other
	 * statuses, and for a record not compared since the count was kept.
	 *
	 * @param Member|null         $member  Member in the edition, or null.
	 * @param array<string,mixed> $entry   Its entry (`member_entry()`).
	 * @param array<int,Record>   $records Records of tracked post translations, by post ID.
	 * @return int|null
	 */
	private static function stored_parts( ?Member $member, array $entry, array $records ): ?int {
		if ( null === $member || ! $member->ref->is_post() || TranslationState::STATUS_OUTDATED !== $entry['status'] ) {
			return null;
		}

		return ( $records[ $member->ref->id ] ?? null )?->changed_parts;
	}

	/**
	 * The member a group's statuses are about: its original, or the object
	 * itself when it has no group.
	 *
	 * @param Member   $member  The object as a member.
	 * @param Member[] $members Members of its group, including itself.
	 * @phpstan-param list<Member> $members
	 * @return Member
	 */
	private static function anchor_of( Member $member, array $members ): Member {
		if ( null === $member->group ) {
			return $member;
		}

		foreach ( $members as $other ) {
			if ( $other->is_original() ) {
				return $other;
			}
		}

		return $member;
	}

	/**
	 * A missing member's entry in a language that shows market pages: when
	 * the original (or unlinked object) is shown there as a market page, or
	 * as a term's archive, `market_page` with its market address as `url`,
	 * also when the item or its type is left untranslated there (visitors
	 * see it). Every other entry stays as it is.
	 *
	 * @param Member              $anchor  The group's original, or the unlinked object.
	 * @param Edition             $edition Language.
	 * @param array<string,mixed> $entry   Its entry (`member_entry()`).
	 * @return array<string,mixed>
	 */
	private function market_entry( Member $anchor, Edition $edition, array $entry ): array {
		$open = TranslationState::STATUS_MISSING === $entry['status'] || ( TranslationState::STATUS_LEFT_UNTRANSLATED === $entry['status'] && MarketPages::BY_MARKET !== $entry['left_untranslated_by'] );

		if ( ! $open || null !== $entry['id'] || ( null !== $anchor->group && ! $anchor->is_original() ) ) {
			return $entry;
		}

		if ( ! MarketPages::uses_market_pages( $edition, $this->registry->document() ) ) {
			return $entry;
		}

		$object = $anchor->ref->is_post() ? get_post( $anchor->ref->id ) : get_term( $anchor->ref->id );
		$url    = match ( true ) {
			$object instanceof WP_Post => ( new MarketPages() )->market_address( $object, $edition ),
			$object instanceof WP_Term => ( new MarketTerms() )->market_address( $object, $edition ),
			default => null,
		};

		if ( null === $url ) {
			return $entry;
		}

		$entry['status']               = TranslationState::STATUS_MARKET_PAGE;
		$entry['left_untranslated_by'] = null;
		$entry['url']                  = $url;

		return $entry;
	}

	/**
	 * The title of a member's post, or its term's name, as plain text, so a
	 * reader names each language's version by it, and a post's WordPress
	 * status (`post_status`: `publish`, `draft`, `pending`, `private`,
	 * `future`), so the reader knows whether visitors can see it. Both are
	 * null for a missing member, one that no longer exists and one the
	 * reader may not read; `post_status` is null for terms too.
	 *
	 * @param Actor       $actor  Reader.
	 * @param Member|null $member Member in the edition, or null.
	 * @return array{title:string|null,post_status:string|null}
	 */
	private function member_names( Actor $actor, ?Member $member ): array {
		$object = null === $member ? null : $this->members->objects()->find( $member->ref );

		if ( null === $object || ! $this->policy->can_read( $actor, $object ) ) {
			return array(
				'title'       => null,
				'post_status' => null,
			);
		}

		return array(
			'title'       => Labels::plain_title( $object ),
			'post_status' => $object->ref->is_post() && '' !== $object->status ? $object->status : null,
		);
	}

	/**
	 * Whether the reader may edit each edition's member: WordPress's
	 * `edit_post`, or `edit_term` for a term. The view of one object says
	 * it (`editable`), so its links lead to an edit screen only where that
	 * opens for the reader. An edition without a member is left out, as
	 * there is nothing to edit.
	 *
	 * @param Actor                $actor      Reader.
	 * @param array<string,Member> $by_edition Members by edition ID.
	 * @return array<string,bool> By edition ID.
	 */
	private function editable( Actor $actor, array $by_edition ): array {
		return array_map( fn ( Member $other ): bool => $this->policy->can_edit( $actor, $other->ref ), $by_edition );
	}

	/**
	 * Why an object has no version in an edition on purpose: `market_only`,
	 * `item`, `type`, `market`, or null when it has one there, is a
	 * translation itself, is shown there as a market page, or is simply
	 * missing.
	 *
	 * @param ContentObject        $item       Object.
	 * @param Member               $member     The object as a member.
	 * @param array<string,Member> $by_edition Members of its group by edition.
	 * @param string               $edition    Edition ID.
	 * @return string|null
	 */
	private function left_by( ContentObject $item, Member $member, array $by_edition, string $edition ): ?string {
		if ( isset( $by_edition[ $edition ] ) || $edition === $member->edition || ( null !== $member->group && ! $member->is_original() ) ) {
			return null;
		}

		if ( $member->is_market_only() ) {
			return LeftUntranslated::BY_MARKET_ONLY;
		}

		$this->kept ??= LeftUntranslated::kept_types();

		if ( in_array( $edition, LeftUntranslated::editions( $item->ref ), true ) ) {
			return LeftUntranslated::BY_ITEM;
		}

		if ( in_array( $item->type, $this->kept[ $item->ref->kind ], true ) ) {
			return LeftUntranslated::BY_TYPE;
		}

		// A language that shows market pages leaves out what it does not show as market pages.
		return LeftUntranslated::by( $item->ref, $item->type, $edition, null, array() );
	}

	/**
	 * What one object's view adds to each member: the source that wrote the
	 * translation's current state (the record's `updated_by`), where the
	 * translation came from (its origin, which hand edits never change), how many
	 * parts an outdated translation needs (changed, new and removed parts
	 * without a decision; moves never count), whether a run is working on
	 * the language now, and the published page's address.
	 *
	 * @param Member|null               $member      Member in the edition, or null.
	 * @param array<string,mixed>       $entry       The member's entry.
	 * @param array<int,Record>         $records     Records of tracked post translations, by post ID.
	 * @param bool                      $translating Whether a run works on the language.
	 * @param array<int,?SegmentedPost> $snapshots   Sources already segmented, by post ID (filled here).
	 * @return array{source:?string,origin:?string,changed_parts:?int,translating:bool,view:?string}
	 */
	private function member_details( ?Member $member, array $entry, array $records, bool $translating, array &$snapshots ): array {
		$record = null === $member ? null : ( $records[ $member->ref->id ] ?? null );
		$view   = null;

		if ( null !== $member && $member->ref->is_post() && $member->published ) {
			$link = get_permalink( $member->ref->id );
			$view = is_string( $link ) ? $link : null;
		}

		$origin = null === $member || $member->is_original() ? '' : get_metadata( $member->ref->is_post() ? 'post' : 'term', $member->ref->id, GroupMeta::ORIGIN, true );

		return array(
			'source'        => null === $record || '' === $record->updated_by ? null : $record->updated_by,
			'origin'        => is_string( $origin ) && '' !== $origin ? $origin : null,
			'changed_parts' => TranslationState::STATUS_OUTDATED === $entry['status'] && null !== $record ? $this->changed_parts( $record, $snapshots ) : null,
			'translating'   => $translating,
			'view'          => $view,
		);
	}

	/**
	 * Parts an outdated translation needs: changed, new and removed parts
	 * of its source that wait for no decision. Null when the posts cannot
	 * be read (a format whose plugin is inactive).
	 *
	 * @param Record                    $record    Record.
	 * @param array<int,?SegmentedPost> $snapshots Sources already segmented, by post ID.
	 * @return int|null
	 */
	private function changed_parts( Record $record, array &$snapshots ): ?int {
		$tracking = new Tracking( $this->records );

		try {
			if ( ! array_key_exists( $record->source_id, $snapshots ) ) {
				$source = get_post( $record->source_id );

				$snapshots[ $record->source_id ] = $source instanceof WP_Post ? $tracking->snapshot( $source ) : null;
			}

			$source = $snapshots[ $record->source_id ];

			if ( null === $source ) {
				return null;
			}

			return $tracking->state( $record, $source )->changed_parts();
		} catch ( ServiceError $error ) {
			unset( $error );
			return null;
		}
	}

	/**
	 * The originals queued for an automatic update, by edition and post
	 * ID, whatever the source. Sites without automatic updates read
	 * nothing.
	 *
	 * @return array<string,array<int,true>>
	 */
	private static function queued_updates(): array {
		if ( array() === ( new SettingsStore() )->get()->auto_update_sources() ) {
			return array();
		}

		$queued = array();

		foreach ( ( new AutoUpdateQueue() )->all() as $editions ) {
			foreach ( $editions as $edition => $posts ) {
				foreach ( array_keys( $posts ) as $post_id ) {
					$queued[ (string) $edition ][ (int) $post_id ] = true;
				}
			}
		}

		return $queued;
	}

	/**
	 * The editions a run is working on for the members of a group: waiting
	 * or running items of queued or running runs that name any member as
	 * their source.
	 *
	 * @param string   $kind    `post` or `term`.
	 * @param Member[] $members Members.
	 * @phpstan-param list<Member> $members
	 * @return array<string,true> By edition ID.
	 */
	private function translating( string $kind, array $members ): array {
		$pairs    = ( new JobItemsTable() )->in_progress_for( $kind, array_map( static fn ( Member $member ): int => $member->ref->id, $members ) );
		$editions = array();

		foreach ( array_keys( $pairs ) as $pair ) {
			$editions[ substr( $pair, (int) strrpos( $pair, '|' ) + 1 ) ] = true;
		}

		return $editions;
	}

	/**
	 * Records of the post members, by post ID, in one query.
	 *
	 * @param Member[] $members Members.
	 * @phpstan-param list<Member> $members
	 * @return array<int,Record>
	 */
	private function records_of( array $members ): array {
		$ids = array();

		foreach ( $members as $member ) {
			if ( $member->ref->is_post() && ! $member->is_original() && null !== $member->group ) {
				$ids[] = $member->ref->id;
			}
		}

		return $this->records->for_targets( $ids );
	}

	/**
	 * Addresses of an object: its edit screen, its page and its API resource.
	 *
	 * @param ContentObject $item Object.
	 * @return array{admin:string,view:?string,api:string}
	 */
	private function links( ContentObject $item ): array {
		if ( $item->ref->is_post() ) {
			$admin = admin_url( 'post.php?post=' . $item->ref->id . '&action=edit' );
			$view  = get_permalink( $item->ref->id );
		} else {
			$admin = admin_url( 'term.php?taxonomy=' . rawurlencode( $item->type ) . '&tag_ID=' . $item->ref->id );
			$view  = get_term_link( $item->ref->id, $item->type );
		}

		return array(
			'admin' => $admin,
			'view'  => is_string( $view ) ? $view : null,
			'api'   => rest_url( 'sitechorus/v1/content/' . $item->ref->kind . '/' . $item->ref->id ),
		);
	}

	/**
	 * A stored UTC time as ISO 8601, or null for an empty date.
	 *
	 * @param string $gmt `Y-m-d H:i:s` in UTC.
	 * @return string|null
	 */
	private static function timestamp( string $gmt ): ?string {
		if ( '' === $gmt || str_starts_with( $gmt, '0000-00-00' ) ) {
			return null;
		}

		return gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $gmt . ' UTC' ) );
	}

	/**
	 * A filter error.
	 *
	 * @param string $message Plain sentence.
	 * @param string $filter  Filter name.
	 * @return ServiceError
	 */
	private function invalid_filter( string $message, string $filter ): ServiceError {
		return ServiceError::invalid( 'sitechorus_invalid_filter', $message, array( 'filter' => $filter ) );
	}

	/**
	 * An error for filters that do not combine.
	 *
	 * @param string   $message Plain sentence.
	 * @param string[] $filters Filter names.
	 * @phpstan-param list<string> $filters
	 * @return ServiceError
	 */
	private function unsupported( string $message, array $filters ): ServiceError {
		return ServiceError::invalid( 'sitechorus_filter_unsupported', $message, array( 'filters' => $filters ) );
	}

	/**
	 * Values for an IN list, prepared with one placeholder each; a quoted
	 * empty string when there are none.
	 *
	 * @param string[] $values Values.
	 * @phpstan-param list<string> $values
	 * @return string
	 */
	private function in_list( array $values ): string {
		$values = array() === $values ? array( '' ) : array_values( $values );

		return (string) $this->db->prepare( implode( ', ', array_fill( 0, count( $values ), '%s' ) ), ...$values );
	}
}
