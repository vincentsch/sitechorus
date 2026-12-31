<?php
/**
 * Adds a translation by copying a term.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Admin\Labels;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Seo\Integrations\SeoPlugins;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Support\ServiceError;
use WP_Error;
use WP_Term;

/**
 * Creates a term in another edition and adds it to the term's group as a
 * translation: with the same name, slug (slugs are unique per edition) and
 * description, or with the texts an agent or a run translated. The parent
 * maps to its translation in the target edition, else the new term is at
 * the top level (reported). Term meta is not copied, except the keys an
 * integration registers with the `sitechorus_copyable_term_meta_keys`
 * filter, and the active SEO plugin's settings as its copy rules say
 * (`Seo\Integrations\SeoPlugin::copy_term()`). Fields are `name`, `slug`
 * and `description` as stored, and the SEO plugin's `seo/<name>` fields.
 *
 * Terms are never tracked: no record and no baseline is written. A run that
 * creates a term stores its item ID (its receipt) in the new term's meta
 * `_sitechorus_job_item`, together with the group meta, so a found receipt
 * proves the term was created and linked.
 *
 * Every term translation is made here, so the new version settles, in the
 * same request, the posts of its language that wait for a term of its
 * group (`WaitingTerms`); the report counts them (`waiting_posts`), and a
 * dry run counts the posts that would get it.
 *
 * @phpstan-type Fields array<string,string>
 * @phpstan-type Report array{action:string,dry_run:bool,term_id:?int,source_id:int,edition:string,taxonomy:string,group:?string,parent:array{source:int,id:int,missing_translation:bool},waiting_posts:int}
 */
final class TermCopier {

	/**
	 * Term meta holding the ID of the run item that created the term.
	 */
	public const RECEIPT = '_sitechorus_job_item';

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
	 * Edition assignment.
	 *
	 * @var EditionAssignments
	 */
	private EditionAssignments $assignments;

	/**
	 * Groups.
	 *
	 * @var TranslationGroups
	 */
	private TranslationGroups $groups;

	/**
	 * Activity log.
	 *
	 * @var ActivityLog
	 */
	private ActivityLog $activity;

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Posts waiting for terms.
	 *
	 * @var WaitingTerms
	 */
	private WaitingTerms $waiting;

	/**
	 * Create the service.
	 *
	 * @param EditionRegistry|null    $registry    Editions.
	 * @param Members|null            $members     Member loader.
	 * @param EditionAssignments|null $assignments Edition assignment.
	 * @param TranslationGroups|null  $groups      Groups.
	 * @param ActivityLog|null        $activity    Activity log.
	 * @param Policy|null             $policy      Permission policy.
	 * @param WaitingTerms|null       $waiting     Posts waiting for terms.
	 */
	public function __construct( ?EditionRegistry $registry = null, ?Members $members = null, ?EditionAssignments $assignments = null, ?TranslationGroups $groups = null, ?ActivityLog $activity = null, ?Policy $policy = null, ?WaitingTerms $waiting = null ) {
		$this->registry    = $registry ?? new EditionRegistry();
		$this->members     = $members ?? new Members( null, null, $this->registry );
		$this->activity    = $activity ?? new ActivityLog();
		$this->policy      = $policy ?? new Policy();
		$this->assignments = $assignments ?? new EditionAssignments( $this->registry, $this->members, null, null, null, $this->activity, $this->policy );
		$this->groups      = $groups ?? new TranslationGroups( $this->registry, $this->members, $this->assignments, null, $this->activity, $this->policy );
		$this->waiting     = $waiting ?? new WaitingTerms( $this->members );
	}

	/**
	 * Copy a term into an edition.
	 *
	 * @param Actor  $actor      Actor.
	 * @param int    $source_id  Source term ID.
	 * @param string $edition_id Target edition ID.
	 * @param bool   $dry_run    Only report.
	 * @return Report
	 * @throws ServiceError When the copy is not allowed.
	 */
	public function copy( Actor $actor, int $source_id, string $edition_id, bool $dry_run = false ): array {
		return $this->create( $actor, $source_id, $edition_id, array(), GroupMeta::ORIGIN_HUMAN, $dry_run );
	}

	/**
	 * Create a term's translation in an edition: a copy of the term with the
	 * given fields in place of the source's, linked into the source's group.
	 * When `$receipt` is given, it is stored in the new term's meta in the
	 * same step as the group meta.
	 *
	 * @param Actor  $actor      Actor.
	 * @param int    $source_id  Source term ID.
	 * @param string $edition_id Target edition ID.
	 * @param array  $fields     Fields of the translation (`name`, `slug`, `description` as stored, and `seo/<name>`); missing ones are the source's.
	 * @phpstan-param Fields $fields
	 * @param string $origin     How it was made: `human`, `agent` or `machine:<source>`.
	 * @param bool   $dry_run    Only check and report.
	 * @param string $receipt    ID of the run item creating it, or empty.
	 * @return Report
	 * @throws ServiceError When the translation is not allowed, the edition has one, or WordPress refuses the term.
	 */
	public function create( Actor $actor, int $source_id, string $edition_id, array $fields = array(), string $origin = GroupMeta::ORIGIN_HUMAN, bool $dry_run = false, string $receipt = '' ): array {
		$checked = $this->check( $actor, $source_id, $edition_id );
		$source  = $checked['source'];
		$term    = $checked['term'];
		$edition = $checked['edition'];
		$parent  = $this->map_parent( $term, $edition->id );

		$report = array(
			'action'        => 'copy',
			'dry_run'       => $dry_run,
			'term_id'       => null,
			'source_id'     => $source_id,
			'edition'       => $edition->id,
			'taxonomy'      => $term->taxonomy,
			'group'         => $checked['group'],
			'parent'        => $parent,
			'waiting_posts' => 0,
		);

		if ( $dry_run ) {
			$report['waiting_posts'] = $this->waiting->settle( 0, $term->taxonomy, $edition->id, self::group_terms( $source_id, $checked['group'] ), true );

			return $report;
		}

		$copy_id = $this->insert( $term, $edition->id, $fields, $parent['id'] );

		$this->copy_meta( $term, $copy_id );
		$this->copy_seo( $term, $copy_id, $fields );

		$copy = $this->members->objects()->get( ObjectRef::term( $copy_id ) );

		// The term was created in the target edition; make sure even if a filter interfered.
		if ( $this->members->edition_of( $copy ) !== $edition->id ) {
			$this->assignments->set( $copy, $edition );
		}

		$group = $this->groups->add_copy( $actor, $source, $copy, $origin, '' === $receipt ? array() : array( self::RECEIPT => $receipt ) );

		$this->activity->record(
			$actor,
			'copied',
			sprintf(
				/* translators: 1: Source category or tag, such as "the category "Garden"", 2: Language name. */
				__( 'Copied %1$s into %2$s.', 'sitechorus' ),
				Labels::object( $source->ref ),
				$edition->name
			),
			$copy->ref,
			$edition->id,
			$group,
			array(
				'source_id' => $source_id,
				'origin'    => $origin,
				'parent'    => $parent,
			)
		);

		// The posts of its language that were translated before it got it now carry it.
		$report['waiting_posts'] = $this->waiting->settle( $copy_id, $term->taxonomy, $edition->id, self::group_terms( $source_id, $group ) );
		$report['term_id']       = $copy_id;
		$report['group']         = $group;

		return $report;
	}

	/**
	 * The terms a post may wait for when a translation of the term is
	 * made: the term itself and the other members of its group.
	 *
	 * @param int         $source_id The term translated from.
	 * @param string|null $group     Its group, null when it has none yet.
	 * @return list<int>
	 */
	private static function group_terms( int $source_id, ?string $group ): array {
		return array_values( array_unique( array_merge( array( $source_id ), null === $group ? array() : GroupMeta::member_ids( ObjectRef::TERM, $group ) ) ) );
	}

	/**
	 * Check that a term can get a translation in an edition, as creating it
	 * would: the taxonomy is translated, the edition exists and has no
	 * member of the term's group, and the actor may copy the term.
	 *
	 * @param Actor  $actor      Actor.
	 * @param int    $source_id  Source term ID.
	 * @param string $edition_id Target edition ID.
	 * @return array{source:ContentObject,term:WP_Term,edition:Edition,group:?string}
	 * @throws ServiceError When it cannot.
	 */
	public function check( Actor $actor, int $source_id, string $edition_id ): array {
		$source  = $this->members->objects()->get( ObjectRef::term( $source_id ) );
		$edition = $this->assignments->check( $source, $edition_id );

		$this->policy->require_copy_term( $actor, $source_id, $source->type );

		$member = $this->members->of( $source );
		GroupRules::check_edition_free( null === $member->group ? array( $member ) : array_merge( array( $member ), $this->members->group_of( $member ) ), $edition->id );

		$term = get_term( $source_id, $source->type );

		if ( ! $term instanceof WP_Term ) {
			$refusal = ServiceError::not_found( 'sitechorus_object_not_found', __( 'The term to copy no longer exists.', 'sitechorus' ), ObjectRef::term( $source_id )->to_array() );
			throw $refusal;
		}

		return array(
			'source'  => $source,
			'term'    => $term,
			'edition' => $edition,
			'group'   => $member->group,
		);
	}

	/**
	 * The term in a taxonomy that a run item created, found by its receipt.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param string $receipt  Run item ID.
	 * @return int|null Term ID, or null when no term has the receipt.
	 */
	public static function find_by_receipt( string $taxonomy, string $receipt ): ?int {
		global $wpdb;

		if ( '' === $receipt ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Authoritative lookup for recovering a run; meta_key is indexed.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT tm.term_id FROM %i AS tm INNER JOIN %i AS tt ON tt.term_id = tm.term_id WHERE tm.meta_key = %s AND tm.meta_value = %s AND tt.taxonomy = %s ORDER BY tm.term_id LIMIT 1',
				$wpdb->termmeta,
				$wpdb->term_taxonomy,
				self::RECEIPT,
				$receipt,
				$taxonomy
			)
		);

		return null === $found ? null : (int) $found;
	}

	/**
	 * Insert the term in its edition.
	 *
	 * @param WP_Term $term      Source.
	 * @param string  $edition   Edition ID.
	 * @param array   $fields    Fields in place of the source's.
	 * @phpstan-param Fields $fields
	 * @param int     $parent_id Parent term ID.
	 * @return int
	 * @throws ServiceError When WordPress refuses the term.
	 */
	private function insert( WP_Term $term, string $edition, array $fields, int $parent_id ): int {
		$name = $fields['name'] ?? (string) $term->name;
		$args = array(
			'slug'        => $fields['slug'] ?? (string) $term->slug,
			'description' => $fields['description'] ?? (string) $term->description,
			'parent'      => $parent_id,
		);

		$inserted = EditionContext::creating_in(
			$edition,
			static fn () => wp_insert_term( wp_slash( $name ), $term->taxonomy, wp_slash( $args ) )
		);

		if ( $inserted instanceof WP_Error ) {
			$refusal = ServiceError::refused(
				'sitechorus_copy_failed',
				'term_exists' === $inserted->get_error_code()
					? __( 'A term with this name already exists in that language at the same level, so WordPress could not save the copy. Nothing was changed.', 'sitechorus' )
					: __( 'WordPress could not save the copy. Nothing was changed.', 'sitechorus' ),
				array( 'reason' => $inserted->get_error_code() )
			);
			throw $refusal;
		}

		return (int) $inserted['term_id'];
	}

	/**
	 * Copy the term meta an integration registered as copyable.
	 *
	 * @param WP_Term $term    Source.
	 * @param int     $copy_id New term.
	 */
	private function copy_meta( WP_Term $term, int $copy_id ): void {
		/**
		 * Filters the term meta keys copied to a new translation of a term.
		 * Other term meta is never copied. SiteChorus's own keys are never
		 * copied.
		 *
		 * @param array   $keys Meta keys; empty by default.
		 * @param WP_Term $term The term translated.
		 * @phpstan-param list<string> $keys
		 */
		$keys = apply_filters( 'sitechorus_copyable_term_meta_keys', array(), $term );

		foreach ( is_array( $keys ) ? array_unique( $keys ) : array() as $key ) {
			if ( ! is_string( $key ) || '' === $key || str_starts_with( $key, '_sitechorus_' ) ) {
				continue;
			}

			$values = get_term_meta( (int) $term->term_id, $key, false );

			foreach ( is_array( $values ) ? $values : array() as $value ) {
				add_term_meta( $copy_id, $key, wp_slash( $value ) );
			}
		}
	}

	/**
	 * The active SEO plugin's settings of the term: its copy rules (robots
	 * and social image copied, canonical and redirect never), then its text
	 * fields, translated where parts were given (`seo/<name>` fields).
	 *
	 * @param WP_Term              $term    Source.
	 * @param int                  $copy_id New term.
	 * @param array<string,string> $fields  Fields of the translation.
	 */
	private function copy_seo( WP_Term $term, int $copy_id, array $fields ): void {
		$seo  = SeoPlugins::active();
		$copy = get_term( $copy_id, $term->taxonomy );

		if ( null === $seo || ! $copy instanceof WP_Term ) {
			return;
		}

		$texts = $seo->read_term( $term );

		foreach ( $fields as $field => $value ) {
			if ( str_starts_with( (string) $field, SeoPlugins::FIELD_PREFIX ) ) {
				$texts[ substr( (string) $field, strlen( SeoPlugins::FIELD_PREFIX ) ) ] = $value;
			}
		}

		$seo->copy_term( $term, $copy, $texts );
	}

	/**
	 * The parent's translation in the target edition, or 0.
	 *
	 * @param WP_Term $term    Source.
	 * @param string  $edition Edition ID.
	 * @return array{source:int,id:int,missing_translation:bool}
	 */
	private function map_parent( WP_Term $term, string $edition ): array {
		$parent_id = (int) $term->parent;

		if ( 0 === $parent_id ) {
			return array(
				'source'              => 0,
				'id'                  => 0,
				'missing_translation' => false,
			);
		}

		$translation = $this->translation_in( ObjectRef::term( $parent_id ), $edition );

		return array(
			'source'              => $parent_id,
			'id'                  => $translation ?? 0,
			'missing_translation' => null === $translation,
		);
	}

	/**
	 * The term itself when it is in the edition, else its group member there.
	 *
	 * @param ObjectRef $ref     Term.
	 * @param string    $edition Edition ID.
	 * @return int|null
	 */
	private function translation_in( ObjectRef $ref, string $edition ): ?int {
		$item = $this->members->objects()->find( $ref );

		if ( null === $item ) {
			return null;
		}

		$member = $this->members->of( $item );

		if ( $member->edition === $edition ) {
			return $ref->id;
		}

		foreach ( $this->members->group_of( $member ) as $other ) {
			if ( $other->edition === $edition ) {
				return $other->ref->id;
			}
		}

		return null;
	}
}
