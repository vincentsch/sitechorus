<?php
/**
 * The agent workflow for terms.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

use SiteChorus\Content\ContentCatalog;
use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\Member;
use SiteChorus\Content\Members;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TermCopier;
use SiteChorus\Content\WaitingTerms;
use SiteChorus\Seo\Integrations\SeoPlugins;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Sources\AgentSource;
use SiteChorus\Storage\Ulid;
use SiteChorus\Support\ServiceError;
use WP_Error;
use WP_Term;

/**
 * A term's parts (`Sync\TermSegmenter`) as a `sitechorus.segments.v1` batch,
 * and translated parts applied to a term: when the edition has no
 * translation yet, it is created from the parts (as a copy with the texts
 * sent); when it has one, the parts sent replace the parts with the same
 * key and the others stay as they are.
 *
 * Terms are translated once and then edited directly: they are never
 * tracked, so no record or baseline is ever written, no part is locked, and
 * the translation's parts are matched by key, as for a translation that is
 * not checked yet. A term with a translation is `up_to_date`. Runs use the
 * same path (`apply_parts()` with `source`, `job_item` and
 * `expect_no_member`).
 *
 * @phpstan-import-type Position from SegmentPages
 * @phpstan-type TermPartsResult array{term_id:?int,created:bool,applied:list<string>,skipped:list<array<string,mixed>>,rejected:list<array<string,mixed>>,waiting_posts:int}
 */
final class TermParts {

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $registry;

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Member loader.
	 *
	 * @var Members
	 */
	private Members $members;

	/**
	 * Term copier.
	 *
	 * @var TermCopier
	 */
	private TermCopier $copier;

	/**
	 * Term segmenter.
	 *
	 * @var TermSegmenter
	 */
	private TermSegmenter $segmenter;

	/**
	 * Content reader.
	 *
	 * @var ContentCatalog
	 */
	private ContentCatalog $catalog;

	/**
	 * Create the service.
	 *
	 * @param EditionRegistry|null $registry  Editions.
	 * @param Policy|null          $policy    Permission policy.
	 * @param TermCopier|null      $copier    Term copier.
	 * @param TermSegmenter|null   $segmenter Term segmenter.
	 * @param ContentCatalog|null  $catalog   Content reader.
	 */
	public function __construct( ?EditionRegistry $registry = null, ?Policy $policy = null, ?TermCopier $copier = null, ?TermSegmenter $segmenter = null, ?ContentCatalog $catalog = null ) {
		$this->registry  = $registry ?? new EditionRegistry();
		$this->policy    = $policy ?? new Policy();
		$this->members   = new Members( null, null, $this->registry );
		$this->copier    = $copier ?? new TermCopier( $this->registry, $this->members, null, null, null, $this->policy );
		$this->segmenter = $segmenter ?? new TermSegmenter();
		$this->catalog   = $catalog ?? new ContentCatalog( $this->registry, null, null, $this->policy );
	}

	/**
	 * A term's parts: name, slug (when a translation is created) and description.
	 *
	 * @param WP_Term $term         Term.
	 * @param bool    $include_slug Whether the slug is a part.
	 * @return SegmentedPost
	 */
	public function segment( WP_Term $term, bool $include_slug = true ): SegmentedPost {
		return $this->segmenter->segment( $term, $include_slug );
	}

	/**
	 * The full `sitechorus.segments.v1` document of a term for an edition,
	 * as a source receives it: for counting words and parts, and for
	 * `Sources\TranslationBatch::of()`.
	 *
	 * @param WP_Term     $term         Source term.
	 * @param string      $edition      Target edition ID.
	 * @param bool        $include_slug Whether the slug is a part (when a translation is created).
	 * @param string|null $batch_id     Batch ID; a new ULID when null.
	 * @return array<string,mixed>
	 */
	public function document( WP_Term $term, string $edition, bool $include_slug = true, ?string $batch_id = null ): array {
		return ( new SegmentBatch( $this->registry ) )->for_term( $term, $this->segment( $term, $include_slug ), $this->registry->get( $edition ), $batch_id );
	}

	/**
	 * The translation of a term in an edition, or null when there is none
	 * yet. As for posts, a translation is addressed through the term it was
	 * made from.
	 *
	 * @param int    $source_id Source term ID.
	 * @param string $edition   Edition ID.
	 * @return Member|null
	 * @throws ServiceError When the term is in that edition itself, or the member there is the original or was made from another term.
	 */
	public function member_for( int $source_id, string $edition ): ?Member {
		$this->registry->get( $edition );

		$item = $this->members->objects()->get( ObjectRef::term( $source_id ) );
		( new EditionAssignments( $this->registry, $this->members, null, null, null, null, $this->policy ) )->require_translatable( $item );

		$member = $this->members->of( $item );

		if ( $member->edition === $edition ) {
			$refusal = ServiceError::refused(
				'sitechorus_edition_taken',
				/* translators: 1: Term ID, 2: Language ID. */
				sprintf( __( 'Term %1$d is itself in the language "%2$s". Name the language to translate it into.', 'sitechorus' ), $source_id, $edition ),
				array( 'edition' => $edition )
			);
			throw $refusal;
		}

		$found = null;
		foreach ( $this->members->group_of( $member ) as $other ) {
			if ( $other->edition === $edition ) {
				$found = $other;
			}
		}

		if ( null === $found ) {
			return null;
		}

		if ( $found->is_original() ) {
			$refusal = ServiceError::refused(
				'sitechorus_not_a_translation',
				/* translators: 1: Term ID, 2: Term ID. */
				sprintf( __( 'Term %1$d, the version in that language, is the original. It is not translated from term %2$d.', 'sitechorus' ), $found->ref->id, $source_id ),
				array( 'term' => $found->ref->id )
			);
			throw $refusal;
		}

		if ( $found->source_id !== $source_id ) {
			$refusal = ServiceError::refused(
				'sitechorus_tracks_other_source',
				/* translators: 1: Term ID of the translation, 2: Term ID it was made from. */
				sprintf( __( 'Term %1$d is translated from term %2$d, not from this term. Address it through term %2$d.', 'sitechorus' ), $found->ref->id, (int) $found->source_id ),
				array(
					'term'   => $found->ref->id,
					'source' => (int) $found->source_id,
				)
			);
			throw $refusal;
		}

		return $found;
	}

	/**
	 * One page of a term's batch, as `SegmentPages::page()` serves a post's.
	 * A missing translation lists every part as `missing`, the slug
	 * included; an existing one lists its parts as `unknown` with the
	 * translation's text of the part with the same key.
	 *
	 * @param Actor         $actor     Actor.
	 * @param int           $source_id Source term ID.
	 * @param string        $edition   Target edition ID.
	 * @param string|null   $only      `changed`, `missing`, `conflicts` or null for every part.
	 * @param int           $limit     Parts per page, 1 to 200.
	 * @param Position|null $after     Where the previous page ended.
	 * @return array{batch:array<string,mixed>,next:?Position}
	 * @throws ServiceError When the term changed since the first page, or may not be read.
	 */
	public function page( Actor $actor, int $source_id, string $edition, ?string $only, int $limit, ?array $after = null ): array {
		$term = $this->term( $source_id );

		// Read access first, so the addressing errors never describe a term the caller may not read.
		$this->policy->require_read_term( $actor, $source_id, $term->taxonomy );

		$member = $this->member_for( $source_id, $edition );

		$segmented   = $this->segment( $term, null === $member );
		$fingerprint = Fingerprint::source( $segmented );

		if ( null !== $after && ! hash_equals( $after['fingerprint'], $fingerprint ) ) {
			$refusal = ServiceError::refused(
				'sitechorus_source_changed',
				__( 'The original changed since the first page of its parts was fetched, so this page would not match the others. Fetch the parts again from the first page.', 'sitechorus' ),
				array(
					'source_fingerprint' => $fingerprint,
					'next_step'          => array( 'text' => __( 'Fetch the parts again from the first page.', 'sitechorus' ) ),
				)
			);
			throw $refusal;
		}

		$translation = null === $member ? null : get_term( $member->ref->id, $term->taxonomy );
		$existing    = $translation instanceof WP_Term ? $this->segment( $translation, false ) : null;
		$document    = ( new SegmentBatch( $this->registry ) )->for_term( $term, $segmented, $this->registry->get( $edition ), $after['batch'] ?? Ulid::generate()->to_string() );
		$entries     = array();

		foreach ( $document['segments'] as $item ) {
			$entries[] = self::describe( $item, $existing );
		}

		$limit  = max( 1, min( SegmentPages::LIMIT_MAX, $limit ) );
		$skip   = null === $after ? 0 : $after['index'];
		$passed = 0;
		$slug   = null !== $after && $after['slug'];
		$page   = array();
		$next   = null;

		foreach ( $entries as $entry ) {
			$is_slug = Segment::KIND_SLUG === $entry['kind'];

			if ( $is_slug ? ( null !== $after && $after['slug'] ) : $passed < $skip ) {
				$passed += $is_slug ? 0 : 1;
				continue;
			}

			if ( self::wanted( $entry, $only ) ) {
				if ( count( $page ) === $limit ) {
					$next = array(
						'batch'       => (string) $document['batch_id'],
						'fingerprint' => $fingerprint,
						'index'       => $passed,
						'slug'        => $slug,
					);
					break;
				}

				$page[] = $entry;
			}

			if ( $is_slug ) {
				$slug = true;
			} else {
				++$passed;
			}
		}//end foreach

		$document['source_fingerprint'] = $fingerprint;
		$document['segments']           = $page;
		$document['structure']          = array(
			'removed' => array(),
			'moved'   => array(),
			'markup'  => array(),
		);
		$document['translation']        = null === $member ? null : array(
			'id'           => $member->ref->id,
			'status'       => SyncState::STATUS_UP_TO_DATE,
			'needs_update' => false,
			'conflicts'    => 0,
		);

		return array(
			'batch' => $document,
			'next'  => $next,
		);
	}

	/**
	 * Apply translated parts of a term for an edition. Without a translation
	 * there, it is created from the parts (policy `CopyTerm`); parts not
	 * sent keep the original's text, as a copy has it. With one, the parts
	 * sent replace the translation's parts with the same key (policy
	 * `UpdateTranslation`, `edit_term` on the translation); a description
	 * the translation does not have yet is filled from the original's with
	 * the parts sent. Nothing is ever tracked.
	 *
	 * When parts were sent and none of them can be applied, nothing is
	 * written; the result then has no applied parts and the caller reports
	 * the refusal.
	 *
	 * Options: `source` (who wrote the parts: `manual` for a person,
	 * `agent`, or a run's source ID; a translation made from the parts gets
	 * its origin, `human`, `agent` or `machine:<source id>`, default
	 * `agent`; an existing translation keeps its origin), `job_item` (the receipt of the run item creating it,
	 * stored in the new term's meta with its group meta), `expect_no_member`
	 * (the parts were made for a new translation: refuse with
	 * `sitechorus_translation_changed`, writing nothing, when the edition
	 * has a translation by now), `dry_run` (check everything, write nothing).
	 *
	 * @param Actor                           $actor     Actor.
	 * @param int                             $source_id Source term ID.
	 * @param string                          $edition   Edition ID.
	 * @param list<array<string,mixed>>|mixed $segments  Parts `{ key, hash, text, target_hash? }`.
	 * @param array<string,mixed>             $options   Options.
	 * @return TermPartsResult
	 * @throws ServiceError When the request cannot be applied at all.
	 */
	public function apply_parts( Actor $actor, int $source_id, string $edition, mixed $segments, array $options = array() ): array {
		$member  = $this->member_for( $source_id, $edition );
		$term    = $this->term( $source_id );
		$origin  = GroupMeta::origin_of( is_string( $options['source'] ?? null ) && '' !== $options['source'] ? $options['source'] : AgentSource::ID );
		$dry_run = ! empty( $options['dry_run'] );
		$receipt = is_string( $options['job_item'] ?? null ) ? $options['job_item'] : '';
		$sent    = self::sent( $segments );

		if ( null === $member ) {
			return $this->create( $actor, $term, $edition, $segments, $origin, $dry_run, $receipt );
		}

		if ( ! empty( $options['expect_no_member'] ) ) {
			$refusal = ServiceError::refused(
				'sitechorus_translation_changed',
				/* translators: %s: Language ID. */
				sprintf( __( 'A translation in "%s" was created while these parts were being translated, so nothing was changed. Edit that translation instead.', 'sitechorus' ), $edition ),
				array(
					'term'    => $member->ref->id,
					'edition' => $edition,
				)
			);
			throw $refusal;
		}

		$this->policy->require_update_translation( $actor, $member->ref->id, ObjectRef::TERM );

		$target = get_term( $member->ref->id, $term->taxonomy );

		if ( ! $target instanceof WP_Term ) {
			$refusal = ServiceError::not_found( 'sitechorus_object_not_found', __( 'The translation no longer exists.', 'sitechorus' ), ObjectRef::term( $member->ref->id )->to_array() );
			throw $refusal;
		}

		$source   = $this->segment( $term, false );
		$parsed   = SegmentBatch::parse( $source, $segments );
		$existing = $this->segment( $target, false );
		$hashes   = self::target_hashes( $segments );
		$reject   = $parsed['rejected'];
		$by_key   = array();
		$filled   = array();
		$fill     = '' === trim( (string) $target->description );

		foreach ( $parsed['accepted'] as $key => $text ) {
			$current = $existing->segment( $key );

			if ( isset( $hashes[ $key ] ) && ( null === $current || ( SegmentHash::of( $current->text ) !== $hashes[ $key ] && $current->hash !== $hashes[ $key ] ) ) ) {
				$reject[] = array(
					'key'     => $key,
					'code'    => 'sitechorus_target_changed',
					'message' => sprintf( /* translators: %s: Segment key. */ __( 'The translation of part "%s" changed since it was fetched. Fetch it again.', 'sitechorus' ), $key ),
					'details' => array( 'current_hash' => null === $current ? null : SegmentHash::of( $current->text ) ),
				);
				continue;
			}

			if ( null === $current && $fill && TermSegmenter::DESCRIPTION === $source->field_of( $key ) ) {
				$filled[ $key ] = $text;
				continue;
			}

			if ( null === $current || array() !== Placeholders::problems( $current, $text ) ) {
				$reject[] = array(
					'key'     => $key,
					'code'    => 'sitechorus_unknown_segment',
					'message' => sprintf( /* translators: %s: Segment key. */ __( 'The translation has no part that matches "%s", so it was not changed.', 'sitechorus' ), $key ),
					'details' => array(),
				);
				continue;
			}

			$by_key[ $key ] = $text;
		}//end foreach

		$applied = array_values( array_map( 'strval', array_keys( $by_key + $filled ) ) );

		if ( $dry_run || array() === $applied ) {
			return self::result( $member->ref->id, false, $dry_run ? $applied : array(), $reject );
		}

		$changes = TermSegmenter::rebuild( $existing, $by_key );

		if ( array() !== $filled ) {
			$changes[ TermSegmenter::DESCRIPTION ] = (string) ( TermSegmenter::rebuild( $source, $filled )[ TermSegmenter::DESCRIPTION ] ?? $term->description );
		}

		$seo = array();

		foreach ( $changes as $field => $value ) {
			if ( str_starts_with( (string) $field, SeoPlugins::FIELD_PREFIX ) ) {
				$seo[ substr( (string) $field, strlen( SeoPlugins::FIELD_PREFIX ) ) ] = $value;
				unset( $changes[ $field ] );
			}
		}

		if ( array() !== $seo ) {
			SeoPlugins::active()?->write_term( $target, $seo );
		}

		if ( array() !== $changes ) {
			$fields  = array(
				'name'        => $changes[ TermSegmenter::NAME ] ?? (string) $target->name,
				'description' => $changes[ TermSegmenter::DESCRIPTION ] ?? (string) $target->description,
			);
			$updated = wp_update_term( $member->ref->id, $term->taxonomy, wp_slash( $fields ) );

			if ( $updated instanceof WP_Error ) {
				$refusal = ServiceError::refused(
					'sitechorus_save_failed',
					__( 'WordPress could not save the translation. Nothing was changed.', 'sitechorus' ),
					array( 'reason' => $updated->get_error_code() )
				);
				throw $refusal;
			}
		}

		return self::result( $member->ref->id, false, $applied, $reject );
	}

	/**
	 * Apply translated parts as `PUT …/segments` and `wp sitechorus
	 * segments apply` do, with the report of `TranslationActions::apply_segments()`:
	 * `structure` is always `none`, `skipped` is empty (terms have no locks),
	 * and `status` is `up_to_date` (`missing` for a dry run that would
	 * create the translation).
	 *
	 * @param Actor               $actor     Actor.
	 * @param int                 $source_id Source term ID.
	 * @param string              $edition   Target edition ID.
	 * @param array<string,mixed> $request   `segments`, `edited_by_hand`.
	 * @param bool                $dry_run   Only report.
	 * @return array<string,mixed>
	 * @throws ServiceError `sitechorus_segments_rejected` when parts were sent and none could be applied, or the request is refused.
	 */
	public function apply_segments( Actor $actor, int $source_id, string $edition, array $request, bool $dry_run ): array {
		$segments = is_array( $request['segments'] ?? null ) ? $request['segments'] : array();
		$by_hand  = true === ( $request['edited_by_hand'] ?? false );
		$result   = $this->apply_parts(
			$actor,
			$source_id,
			$edition,
			$segments,
			array(
				'source'  => TranslationActions::writer( $actor, $by_hand ),
				'dry_run' => $dry_run,
			)
		);

		$rejected  = array_map( array( TranslationActions::class, 'rejected_entry' ), $result['rejected'] );
		$structure = array(
			'removed' => 0,
			'moved'   => 0,
			'markup'  => 0,
		);

		if ( count( $segments ) > 0 && array() === $result['applied'] ) {
			$refusal = ServiceError::refused(
				'sitechorus_segments_rejected',
				sprintf(
					/* translators: %d: Number of parts sent. */
					_n( '%d part was sent and could not be applied, so nothing was changed.', 'None of the %d parts sent could be applied, so nothing was changed.', count( $segments ), 'sitechorus' ),
					count( $segments )
				),
				array(
					'applied'           => array(),
					'skipped'           => array(),
					'rejected'          => $rejected,
					'structure'         => Sync::STRUCTURE_NONE,
					'structure_changes' => $structure,
				)
			);
			throw $refusal;
		}

		$report = array(
			'action'            => 'apply_segments',
			'dry_run'           => $dry_run,
			'changed'           => array() !== $result['applied'] || $result['created'],
			'source_id'         => $source_id,
			'edition'           => $edition,
			'created'           => $result['created'],
			'applied'           => $result['applied'],
			'skipped'           => array(),
			'rejected'          => $rejected,
			'structure'         => Sync::STRUCTURE_NONE,
			'structure_changes' => $structure,
			'status'            => null === $result['term_id'] ? SyncState::STATUS_MISSING : SyncState::STATUS_UP_TO_DATE,
			'needs_update'      => false,
			// WordPress filters a term's texts the same for everyone.
			'html_removed'      => null,
			'translation'       => null === $result['term_id'] ? null : $this->catalog->get( $actor, ObjectRef::term( $result['term_id'] ) ),
		);

		$report['summary'] = TranslationActions::parts_summary(
			ObjectRef::term( $source_id ),
			$edition,
			array(
				'created'   => $result['created'],
				'applied'   => count( $result['applied'] ),
				'skipped'   => 0,
				'rejected'  => count( $rejected ),
				'removed'   => 0,
				'moved'     => 0,
				'markup'    => 0,
				'structure' => Sync::STRUCTURE_NONE,
			),
			null,
			! $dry_run
		);

		$waiting = WaitingTerms::sentence( $result['waiting_posts'], $edition, ! $dry_run );

		if ( '' !== $waiting ) {
			$report['summary'][] = $waiting;
		}

		// Terms have no drafts, so a term's parts never leave anything for visitors to miss.
		$report['next_step'] = null;

		return $report;
	}

	/**
	 * Create a term's translation from the parts sent.
	 *
	 * @param Actor   $actor    Actor.
	 * @param WP_Term $term     Source term.
	 * @param string  $edition  Edition ID.
	 * @param mixed   $segments Parts sent.
	 * @param string  $origin   Origin of the translation when parts are applied.
	 * @param bool    $dry_run  Only check.
	 * @param string  $receipt  Receipt of the run item creating it.
	 * @return TermPartsResult
	 */
	private function create( Actor $actor, WP_Term $term, string $edition, mixed $segments, string $origin, bool $dry_run, string $receipt ): array {
		$full   = $this->segment( $term, true );
		$parsed = SegmentBatch::parse( $full, $segments );
		$texts  = $parsed['accepted'];
		$keys   = array_values( array_map( 'strval', array_keys( $texts ) ) );

		if ( $dry_run ) {
			// Checks as creating it would, and counts the posts that would get it.
			$report = $this->copier->create( $actor, (int) $term->term_id, $edition, array(), $origin, true );

			return self::result( null, array() !== $texts || 0 === self::sent( $segments ), $keys, $parsed['rejected'], $report['waiting_posts'] );
		}

		if ( self::sent( $segments ) > 0 && array() === $texts ) {
			$this->copier->check( $actor, (int) $term->term_id, $edition );

			return self::result( null, false, array(), $parsed['rejected'] );
		}

		$report = $this->copier->create(
			$actor,
			(int) $term->term_id,
			$edition,
			TermSegmenter::rebuild( $full, $texts ),
			array() === $texts ? GroupMeta::ORIGIN_HUMAN : $origin,
			false,
			$receipt
		);

		return self::result( $report['term_id'], true, $keys, $parsed['rejected'], $report['waiting_posts'] );
	}

	/**
	 * A term that must exist.
	 *
	 * @param int $term_id Term ID.
	 * @return WP_Term
	 * @throws ServiceError When it does not.
	 */
	private function term( int $term_id ): WP_Term {
		$term = get_term( $term_id );

		if ( ! $term instanceof WP_Term ) {
			$refusal = ServiceError::not_found( 'sitechorus_object_not_found', __( 'The original no longer exists.', 'sitechorus' ), ObjectRef::term( $term_id )->to_array() );
			throw $refusal;
		}

		return $term;
	}

	/**
	 * A batch part with what the translation holds for it.
	 *
	 * @param array<string,mixed> $item     Part as the batch builds it.
	 * @param SegmentedPost|null  $existing The translation segmented, null when it is missing.
	 * @return array<string,mixed>
	 */
	private static function describe( array $item, ?SegmentedPost $existing ): array {
		$item['reason'] = null;
		$item['change'] = null;

		if ( null === $existing ) {
			$item['status'] = SegmentPages::STATUS_MISSING;

			return $item;
		}

		$current = $existing->segment( (string) $item['key'] );

		$item['existing_translation'] = $current?->text;
		$item['target_hash']          = null === $current ? null : SegmentHash::of( $current->text );
		$item['status']               = SegmentPages::STATUS_UNKNOWN;

		return $item;
	}

	/**
	 * Whether a part belongs on a page with the filter. Terms have no
	 * decisions and are never up to date by a baseline.
	 *
	 * @param array<string,mixed> $entry Part.
	 * @param string|null         $only  Filter.
	 * @return bool
	 */
	private static function wanted( array $entry, ?string $only ): bool {
		return match ( $only ) {
			SegmentPages::ONLY_MISSING => SegmentPages::STATUS_MISSING === $entry['status'] || null === $entry['existing_translation'],
			SegmentPages::ONLY_CONFLICTS => false,
			default => true,
		};
	}

	/**
	 * The number of parts a request sent.
	 *
	 * @param mixed $segments Parts sent, as a list or as `{ "segments": [...] }`.
	 * @return int
	 */
	private static function sent( mixed $segments ): int {
		if ( is_array( $segments ) && array_key_exists( 'segments', $segments ) ) {
			$segments = $segments['segments'];
		}

		return is_array( $segments ) ? count( $segments ) : 0;
	}

	/**
	 * Target hashes sent with parts, by key.
	 *
	 * @param mixed $segments Parts sent.
	 * @return array<string,string>
	 */
	private static function target_hashes( mixed $segments ): array {
		if ( is_array( $segments ) && array_key_exists( 'segments', $segments ) ) {
			$segments = $segments['segments'];
		}

		$hashes = array();

		foreach ( is_array( $segments ) ? $segments : array() as $item ) {
			if ( is_array( $item ) && is_string( $item['key'] ?? null ) && is_string( $item['target_hash'] ?? null ) ) {
				$hashes[ $item['key'] ] = $item['target_hash'];
			}
		}

		return $hashes;
	}

	/**
	 * The result of applying parts.
	 *
	 * @param int|null                  $term_id  Translation term ID, null when a dry run would create it.
	 * @param bool                      $created  Whether the translation is (or would be) created.
	 * @param string[]                  $applied  Parts applied.
	 * @phpstan-param list<string> $applied
	 * @param list<array<string,mixed>> $rejected Parts rejected.
	 * @param int                       $waiting  Posts that got the new translation, or would get it, because they waited for a term of its group.
	 * @return TermPartsResult
	 */
	private static function result( ?int $term_id, bool $created, array $applied, array $rejected, int $waiting = 0 ): array {
		return array(
			'term_id'       => $term_id,
			'created'       => $created,
			'applied'       => $applied,
			'skipped'       => array(),
			'rejected'      => $rejected,
			'waiting_posts' => $waiting,
		);
	}
}
