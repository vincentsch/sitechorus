<?php
/**
 * Which failed run items need nothing more.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Jobs;

use SiteChorus\Content\Counterparts;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Media\MediaTextsService;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Storage\JobItemsTable;
use SiteChorus\Storage\RecordsTable;
use SiteChorus\Strings\Catalogue;
use WP_Post;
use WP_Term;

/**
 * The one rule for failed items that are settled, which Needs attention
 * (`Content\SiteStatus`), the Jobs screen and a retry's selection share, so
 * they always agree. A failed item is settled when:
 *
 * - a later run's item for the same object and language ended done,
 *   skipped, kept for a decision or waiting as an update (`later_run`),
 *   but not when an automatic run skipped a post without a translation; or
 * - that object and language are in order now (`in_order`): for a post,
 *   its translation has a baseline and needs no update, which also covers
 *   "Mark as up to date" (a translation in the trash does not count, an
 *   adapted version in the trash does, see `TrashedVersions`); for a term,
 *   a translation exists; for a theme or plugin text, the catalogue has its
 *   translation; or the original is gone, in the trash, or left untranslated
 *   in that language on purpose. This is decided each time it is read, so an
 *   original restored from the trash is in the next retry again.
 *
 * A failed post of a run that translates again was in order before the
 * run, so being in order settles nothing: only a later run that translated
 * it again and ended done, kept for a decision or waiting as an update
 * settles it, or its original being gone, in the trash or left
 * untranslated (Dismiss removes the run's row as for every run).
 *
 * People repair by hand, mark as up to date or translate in the editor,
 * and none of that makes a run item, so the second rule reads the stored
 * state of each item's object: translations are found through their group
 * (a failed new translation has no `target_post`), with a few queries for
 * any number of items. Nothing is segmented.
 */
final class FailedItems {

	/**
	 * A later run's item settled it.
	 */
	public const LATER_RUN = 'later_run';

	/**
	 * Its object and language are in order now.
	 */
	public const IN_ORDER = 'in_order';

	/**
	 * Job items.
	 *
	 * @var JobItemsTable
	 */
	private JobItemsTable $items;

	/**
	 * Group loader.
	 *
	 * @var Counterparts
	 */
	private Counterparts $counterparts;

	/**
	 * Records of tracked translations.
	 *
	 * @var RecordsTable
	 */
	private RecordsTable $records;

	/**
	 * Create the reader.
	 *
	 * @param JobItemsTable|null $items        Job items.
	 * @param Counterparts|null  $counterparts Group loader.
	 * @param RecordsTable|null  $records      Records of tracked translations.
	 */
	public function __construct( ?JobItemsTable $items = null, ?Counterparts $counterparts = null, ?RecordsTable $records = null ) {
		$this->items        = $items ?? new JobItemsTable();
		$this->counterparts = $counterparts ?? new Counterparts();
		$this->records      = $records ?? new RecordsTable();
	}

	/**
	 * The failed items of a run that are settled, with how.
	 *
	 * @param string $job_id Run ULID.
	 * @return array<string,string> `later_run` or `in_order` by item ULID.
	 */
	public function settled( string $job_id ): array {
		return $this->settled_in( array( $job_id ) )[ $job_id ] ?? array();
	}

	/**
	 * The failed items of several runs that are settled, with how.
	 *
	 * @param string[] $job_ids Run ULIDs.
	 * @phpstan-param list<string> $job_ids
	 * @return array<string,array<string,string>> By run ULID: `later_run` or `in_order` by item ULID.
	 */
	public function settled_in( array $job_ids ): array {
		$job_ids = array_values( array_unique( $job_ids ) );

		if ( array() === $job_ids ) {
			return array();
		}

		$settled = array();

		foreach ( $this->items->failed_and_settled_later_in( $job_ids ) as $job_id => $item_ids ) {
			$settled[ $job_id ] = array_fill_keys( $item_ids, self::LATER_RUN );
		}

		$failed = $this->items->failed_in( $job_ids );
		$open   = array_values( array_filter( $failed['items'], static fn ( JobItem $item ): bool => ! isset( $settled[ $item->job_id ][ $item->id ] ) ) );

		foreach ( $this->in_order( $open, $failed['again'] ) as $item ) {
			$settled[ $item->job_id ][ $item->id ] = self::IN_ORDER;
		}

		return $settled;
	}

	/**
	 * The items whose object and language are in order now.
	 *
	 * @param JobItem[]          $items Failed items.
	 * @phpstan-param list<JobItem> $items
	 * @param array<string,true> $again Item ULIDs that translated a post again: only their original being gone or left untranslated puts them in order.
	 * @return list<JobItem>
	 */
	public function in_order( array $items, array $again = array() ): array {
		$by_kind = array();

		foreach ( $items as $item ) {
			$by_kind[ $item->object_kind ][] = $item;
		}

		$in_order = array();

		if ( isset( $by_kind[ ObjectRef::POST ] ) || isset( $by_kind[ ObjectRef::TERM ] ) ) {
			$in_order = $this->content_in_order( array_merge( $by_kind[ ObjectRef::POST ] ?? array(), $by_kind[ ObjectRef::TERM ] ?? array() ), $again );
		}

		if ( isset( $by_kind[ JobItem::KIND_STRING ] ) ) {
			$in_order = array_merge( $in_order, self::texts_in_order( $by_kind[ JobItem::KIND_STRING ] ) );
		}

		if ( isset( $by_kind[ JobItem::KIND_MEDIA ] ) ) {
			$in_order = array_merge( $in_order, self::images_in_order( $by_kind[ JobItem::KIND_MEDIA ] ) );
		}

		return $in_order;
	}

	/**
	 * Image items in order: the image has a text in the language for every
	 * field the item's plan names, or the image is gone.
	 *
	 * @param JobItem[] $items Image items.
	 * @phpstan-param list<JobItem> $items
	 * @return list<JobItem>
	 */
	private static function images_in_order( array $items ): array {
		_prime_post_caches( array_values( array_unique( array_map( static fn ( JobItem $item ): int => $item->source_post, $items ) ) ), false, true );

		return array_values(
			array_filter(
				$items,
				static function ( JobItem $item ): bool {
					$attachment = get_post( $item->source_post );

					if ( ! $attachment instanceof WP_Post || 'attachment' !== $attachment->post_type ) {
						return true;
					}

					$stored = MediaTextsService::stored( $item->source_post );

					foreach ( $item->media_fields() as $field ) {
						if ( null === $stored->text( $item->edition, $field ) ) {
							return false;
						}
					}

					return true;
				}
			)
		);
	}

	/**
	 * Post and term items in order: the original gone or in the trash,
	 * whatever the language has (this is decided first, for every item), or
	 * left untranslated in the language, a term's translation there, or a
	 * post's translation with a baseline that needs no update, unless that
	 * translation is in the trash.
	 *
	 * @param JobItem[]          $items Post and term items.
	 * @phpstan-param list<JobItem> $items
	 * @param array<string,true> $again Item ULIDs that translated a post again, whose translation in order settles nothing.
	 * @return list<JobItem>
	 */
	private function content_in_order( array $items, array $again = array() ): array {
		$refs = array();

		foreach ( $items as $item ) {
			$ref                 = $item->object();
			$refs[ $ref->key() ] = $ref;
		}

		// Groups as stored now, not as an earlier read in this request found them, and none left in the request's memory for later readers; the object cache follows every change.
		Counterparts::forget();

		$groups = $this->counterparts->of( array_values( $refs ) );
		Counterparts::forget();

		$targets = array();
		$checked = array();
		$left    = array();
		$ids     = array(
			ObjectRef::POST => array(),
			ObjectRef::TERM => array(),
		);

		foreach ( $refs as $ref ) {
			$ids[ $ref->kind ][ $ref->id ] = true;
		}

		// The originals in a few queries, however many items failed. Only their status is read for every item; their roles and marks only below, for those without a version.
		if ( array() !== $ids[ ObjectRef::POST ] ) {
			_prime_post_caches( array_keys( $ids[ ObjectRef::POST ] ), false, false );
		}

		if ( array() !== $ids[ ObjectRef::TERM ] ) {
			_prime_term_caches( array_keys( $ids[ ObjectRef::TERM ] ), false );
		}

		foreach ( $items as $item ) {
			$ref    = $item->object();
			$object = $ref->is_post() ? get_post( $ref->id ) : get_term( $ref->id );

			// The original is gone, or in the trash, which the content list and the coverage counts leave out too: there is nothing to translate until it is restored, whether or not the language has a version, also an adapted one in the trash.
			if ( ( ! $object instanceof WP_Post && ! $object instanceof WP_Term ) || ( $object instanceof WP_Post && 'trash' === $object->post_status ) ) {
				$checked[ $item->id ] = true;
				continue;
			}

			$translation = Counterparts::in_edition( $groups[ $ref->key() ] ?? array(), $item->edition );

			if ( null !== $translation && ( 'trash' !== $translation['status'] || GroupMeta::ROLE_ADAPTATION === $translation['role'] ) && $translation['id'] !== $ref->id && ! isset( $again[ $item->id ] ) ) {
				if ( $ref->is_post() ) {
					$targets[ $item->id ] = $translation['id'];
				} else {
					$checked[ $item->id ] = true;
				}

				continue;
			}

			$left[] = $item;
		}//end foreach

		$records = $this->records->for_targets( array_values( array_unique( $targets ) ) );

		foreach ( $targets as $item_id => $target ) {
			$record = $records[ $target ] ?? null;

			if ( null !== $record && $record->has_baseline() && ! $record->needs_update ) {
				$checked[ $item_id ] = true;
			}
		}

		$unsettled = array();

		foreach ( $left as $item ) {
			if ( $item->object()->is_post() ) {
				$unsettled[ $item->object()->id ] = true;
			}
		}

		// The roles and marks of the originals without a version, in one query.
		if ( array() !== $unsettled ) {
			update_postmeta_cache( array_keys( $unsettled ) );
		}

		$settings = null;
		$kinds    = array_fill_keys( array_map( static fn ( JobItem $item ): string => $item->object()->kind, $left ), true );
		$marks    = array(
			ObjectRef::POST => isset( $kinds[ ObjectRef::POST ] ) ? LeftUntranslated::marks( ObjectRef::POST ) : array(),
			ObjectRef::TERM => isset( $kinds[ ObjectRef::TERM ] ) ? LeftUntranslated::marks( ObjectRef::TERM ) : array(),
		);

		foreach ( $left as $item ) {
			$ref    = $item->object();
			$object = $ref->is_post() ? get_post( $ref->id ) : get_term( $ref->id );

			if ( ! $object instanceof WP_Post && ! $object instanceof WP_Term ) {
				continue;
			}

			$settings ??= ( new SettingsStore() )->get();
			$type       = $object instanceof WP_Post ? $object->post_type : $object->taxonomy;

			// Marked by hand or kept by type counts even where a market language shows the page as a market page.
			$marked = $marks[ $ref->kind ][ $ref->id ] ?? array();

			if ( null !== ( LeftUntranslated::by_item_or_type( $ref, $type, $item->edition, $settings, $marked ) ?? LeftUntranslated::by( $ref, $type, $item->edition, $settings, $marked ) ) ) {
				$checked[ $item->id ] = true;
			}
		}

		return array_values( array_filter( $items, static fn ( JobItem $item ): bool => isset( $checked[ $item->id ] ) ) );
	}

	/**
	 * Theme and plugin text items in order: the catalogue has their
	 * translation in the language, or no longer has the text.
	 *
	 * @param JobItem[] $items Text items.
	 * @phpstan-param list<JobItem> $items
	 * @return list<JobItem>
	 */
	private static function texts_in_order( array $items ): array {
		$catalogue = new Catalogue();
		$known     = $catalogue->find_many( array_values( array_map( static fn ( JobItem $item ): int => $item->source_post, $items ) ) );
		$editions  = array();

		foreach ( $items as $item ) {
			$editions[ $item->edition ][] = $item->source_post;
		}

		$translated = array();

		foreach ( $editions as $edition => $ids ) {
			$translated[ $edition ] = $catalogue->translated_in( $ids, (string) $edition );
		}

		return array_values( array_filter( $items, static fn ( JobItem $item ): bool => ! isset( $known[ $item->source_post ] ) || isset( $translated[ $item->edition ][ $item->source_post ] ) ) );
	}
}
