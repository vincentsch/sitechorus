<?php
/**
 * Applies update plans.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

use InvalidArgumentException;
use SiteChorus\Admin\Labels;
use SiteChorus\Content\InheritedStatus;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Seo\Integrations\SeoPlugins;
use SiteChorus\Security\Actor;
use SiteChorus\Security\HtmlFiltering;
use SiteChorus\Security\Policy;
use SiteChorus\Storage\Ulid;
use SiteChorus\Support\ServiceError;
use WP_Post;

/**
 * Carries out a plan with translated texts:
 *
 * 1. takes the translation's database lock (waiting a few seconds at most);
 * 2. reads the source and the translation again and refuses, writing
 *    nothing, when the source, the translation or its baseline changed
 *    since planning (`sitechorus_source_changed`,
 *    `sitechorus_translation_changed`), so a plan never applies twice;
 * 3. applies the planned texts and unit operations, and refuses, writing
 *    nothing, when WordPress would remove HTML from the page as it saves
 *    it, because the person may not publish that HTML
 *    (`sitechorus_html_removed`);
 * 4. saves through WordPress, so revisions and the format's save hooks run;
 * 5. writes the new baseline, which advances only the parts written;
 * 6. releases the lock.
 *
 * For updates made by a source run, the edition's update rule applies: with
 * "Save updates as drafts" a published translation stays unchanged and the
 * prepared update is stored as pending instead.
 *
 * Under the lock, after the recheck and the right to publish, a
 * translation that is more public than its original (its original is not
 * published, or has a password the scheduled or published translation
 * lacks) is refused with `sitechorus_original_not_public` before anything
 * is written or stored as pending (`InheritedStatus::why_more_public()`).
 *
 * @phpstan-type Result array{applied:list<string>,rejected:list<array{key:string,code:string,message:string,details:array<string,mixed>}>,missing:list<string>,inserted:int,removed:int,moved:int,markup:int,pending:bool,baseline:?string,state:?SyncState}
 */
final class Applier {

	/**
	 * Tracking.
	 *
	 * @var Tracking
	 */
	private Tracking $tracking;

	/**
	 * Format writer.
	 *
	 * @var FormatWriter
	 */
	private FormatWriter $writer;

	/**
	 * Per-translation lock.
	 *
	 * @var TranslationLock
	 */
	private TranslationLock $lock;

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $registry;

	/**
	 * Create the applier.
	 *
	 * @param Tracking|null        $tracking Tracking.
	 * @param FormatWriter|null    $writer   Format writer.
	 * @param TranslationLock|null $lock     Per-translation lock.
	 * @param Policy|null          $policy   Permission policy.
	 * @param EditionRegistry|null $registry Editions.
	 */
	public function __construct( ?Tracking $tracking = null, ?FormatWriter $writer = null, ?TranslationLock $lock = null, ?Policy $policy = null, ?EditionRegistry $registry = null ) {
		$this->tracking = $tracking ?? new Tracking();
		$this->writer   = $writer ?? new FormatWriter();
		$this->lock     = $lock ?? new TranslationLock();
		$this->policy   = $policy ?? new Policy();
		$this->registry = $registry ?? new EditionRegistry();
	}

	/**
	 * Apply a plan.
	 *
	 * Options:
	 * - `source`: translation source recorded with the baseline (default `manual`);
	 * - `job_item`: receipt of the job item applying it;
	 * - `status`: `publish` or `draft` to set the translation's status, never
	 *   more public than the original's (`InheritedStatus`); a status that
	 *   makes the translation of a protected original scheduled or published
	 *   gives it the original's password in the same write, unless it has
	 *   one of its own;
	 * - `use_rule`: apply the edition's update rule (updates made by a source run);
	 * - `edited_by_hand`: whether the texts are a person's own, which locks them.
	 *
	 * @param Actor                $actor   Who applies it.
	 * @param Plan                 $plan    Plan.
	 * @param array<string,string> $texts   New texts by source key.
	 * @param array<string,mixed>  $options Options.
	 * @return Result
	 * @throws ServiceError When the plan is stale, the translation is busy or more public than its original, or the actor may not change it.
	 */
	public function apply( Actor $actor, Plan $plan, array $texts, array $options = array() ): array {
		$this->policy->require_update_translation( $actor, $plan->target_id );

		$status = isset( $options['status'] ) && is_string( $options['status'] ) ? $options['status'] : null;

		if ( ! $this->lock->acquire( $plan->target_id ) ) {
			$refusal = ServiceError::refused(
				'sitechorus_translation_busy',
				__( 'Another update of this translation is running. Try again in a moment. Nothing was changed.', 'sitechorus' ),
				array( 'post' => $plan->target_id )
			);
			throw $refusal;
		}

		try {
			// Another request may have saved either post since this one cached it.
			$this->tracking->reload( $plan->target_id );
			clean_post_cache( $plan->source_id );

			$record = $this->tracking->record( $plan->target_id );
			$state  = null === $record ? null : $this->tracking->state( $record );
			$this->recheck( $plan, $record, $state );

			$target_post = get_post( $plan->target_id );
			$published   = $target_post instanceof WP_Post && 'publish' === $target_post->post_status;
			$source_post = get_post( $plan->source_id );
			$password    = null;

			if ( null !== $status && $target_post instanceof WP_Post && $source_post instanceof WP_Post ) {
				// Never more public than the original, and made public with the original's password.
				$status   = InheritedStatus::for_existing( $status, $source_post->post_status, $target_post->post_status );
				$password = null === $status ? null : InheritedStatus::password_for( $status, $target_post, $source_post );
			}

			// Scheduling or making it private needs the right to publish too.
			if ( null !== $status && InheritedStatus::needs_publish_right( $status ) && $target_post instanceof WP_Post && $target_post->post_status !== $status ) {
				$this->policy->require_publish_translation( $actor, $target_post->post_type );
			}

			if ( $target_post instanceof WP_Post && $source_post instanceof WP_Post ) {
				// No new text for a translation more public than its original, not even a waiting update.
				InheritedStatus::require_not_more_public( $target_post, $source_post );
			}

			$edition = $this->registry->find( $plan->edition );

			if ( ! empty( $options['use_rule'] ) && $published && Edition::UPDATE_DRAFT === $edition?->update_rule ) {
				return $this->keep_pending( $actor, $plan, $texts, $options );
			}

			return $this->write( $actor, $plan, $record, $state, $texts, $options, $status, $password );
		} finally {
			$this->lock->release( $plan->target_id );
		}//end try
	}

	/**
	 * Refuse a plan whose source, translation or baseline changed.
	 *
	 * @param Plan           $plan   Plan.
	 * @param Record|null    $record Record now.
	 * @param SyncState|null $state  State now.
	 * @phpstan-assert Record $record
	 * @phpstan-assert SyncState $state
	 * @throws ServiceError `sitechorus_source_changed` or `sitechorus_translation_changed`.
	 */
	private function recheck( Plan $plan, ?Record $record, ?SyncState $state ): void {
		$source = get_post( $plan->source_id );

		if ( null === $record || null === $state || ! $source instanceof WP_Post || $record->source_id !== $plan->source_id || $state->source_fingerprint !== $plan->source_fingerprint || $source->post_modified_gmt !== $plan->source_modified ) {
			$refusal = ServiceError::refused(
				'sitechorus_source_changed',
				__( 'The original changed after this update was planned, so nothing was changed. Plan the update again.', 'sitechorus' ),
				array(
					'post'      => $plan->target_id,
					'source'    => $plan->source_id,
					'next_step' => array( 'text' => __( 'Plan the update again from the current original.', 'sitechorus' ) ),
				)
			);
			throw $refusal;
		}

		if ( $record->baseline_id !== $plan->baseline_id || $state->target_fingerprint !== $plan->target_fingerprint ) {
			$refusal = ServiceError::refused(
				'sitechorus_translation_changed',
				__( 'The translation changed after this update was planned, so nothing was changed. Plan the update again.', 'sitechorus' ),
				array(
					'post'      => $plan->target_id,
					'next_step' => array( 'text' => __( 'Plan the update again from the current translation.', 'sitechorus' ) ),
				)
			);
			throw $refusal;
		}
	}

	/**
	 * Store the prepared update as pending, replacing an older one.
	 *
	 * @param Actor                $actor   Actor.
	 * @param Plan                 $plan    Plan.
	 * @param array<string,string> $texts   Texts.
	 * @param array<string,mixed>  $options Options.
	 * @return Result
	 */
	private function keep_pending( Actor $actor, Plan $plan, array $texts, array $options ): array {
		$source  = is_string( $options['source'] ?? null ) ? $options['source'] : 'manual';
		$pending = new Baseline(
			Ulid::generate()->to_string(),
			$plan->record_id,
			Baseline::PENDING,
			'',
			array(),
			$plan->source_fingerprint,
			$plan->target_fingerprint,
			gmdate( 'Y-m-d H:i:s' ),
			$actor->user_id,
			$actor->channel,
			$source,
			is_string( $options['job_item'] ?? null ) ? $options['job_item'] : '',
			array(
				'plan'  => $plan->to_array(),
				'texts' => array_intersect_key( $texts, array_flip( $plan->translate ) ),
			)
		);

		$this->tracking->baselines()->replace_pending( $pending );

		return array(
			'applied'  => array(),
			'rejected' => array(),
			'missing'  => array(),
			'inserted' => 0,
			'removed'  => 0,
			'moved'    => 0,
			'markup'   => 0,
			'pending'  => true,
			'baseline' => $pending->id,
			'state'    => null,
		);
	}

	/**
	 * Apply the plan to the translation and write the new baseline.
	 *
	 * @param Actor                $actor   Actor.
	 * @param Plan                 $plan    Plan.
	 * @param Record               $record  Record.
	 * @param SyncState            $state   State now (equal to the plan's).
	 * @param array<string,string> $texts   Texts by source key.
	 * @param array<string,mixed>  $options Options.
	 * @param string|null          $status  Status to set.
	 * @param string|null          $password The original's password, given with a status that makes the translation public.
	 * @return Result
	 * @throws ServiceError When the translation cannot be saved.
	 */
	private function write( Actor $actor, Plan $plan, Record $record, SyncState $state, array $texts, array $options, ?string $status, ?string $password = null ): array {
		$source  = $state->source;
		$target  = $state->target;
		$checked = $this->check_texts( $plan, $source, $texts );
		$valid   = $checked['valid'] + $plan->known;

		if ( null === $target ) {
			$refusal = ServiceError::not_found( 'sitechorus_object_not_found', __( 'The translation no longer exists.', 'sitechorus' ) );
			throw $refusal;
		}

		$content     = $target->content();
		$edit        = $content->edit();
		$field_texts = array();
		$field_sets  = array();
		$advanced    = array();
		$removed     = array();
		$counts      = array(
			'inserted' => 0,
			'removed'  => 0,
			'moved'    => 0,
		);
		$inserted_ok = false;
		$carried_out = array() === array_filter( $plan->parts, static fn ( array $part ): bool => false === ( $part['moved'] ?? null ) );
		$format      = $target->format;
		$lacks_new   = array() !== array_filter( $plan->parts, static fn ( array $part ): bool => Plan::INSERT === $part['action'] && ! empty( $part['placed'] ) && ! isset( $valid[ $part['key'] ] ) );
		$lacks_any   = array() !== array_diff( $plan->translate, array_map( 'strval', array_keys( $valid ) ) );

		foreach ( $plan->operations as $operation ) {
			$op = (string) $operation['op'];

			if ( $lacks_any && ( 'frame' === $op || ! empty( $operation['textless'] ) ) ) {
				// What has no text comes along once every new text is there, so nothing is there twice until then.
				$carried_out = false;
				continue;
			}

			try {
				switch ( $op ) {
					case 'text':
						$key        = (string) $operation['source'];
						$target_key = (string) $operation['target'];
						$segment    = $target->segment( $target_key );

						if ( ! isset( $valid[ $key ] ) || null === $segment || ( empty( $operation['markup'] ) && array() !== Placeholders::problems( $segment, $valid[ $key ] ) ) ) {
							$carried_out = $carried_out && ! isset( $operation['unit'] );
							break;
						}

						$field = (string) $target->field_of( $target_key );

						if ( ! empty( $operation['markup'] ) ) {
							$edit->text_from( $target_key, $source->content(), $key, $valid[ $key ] );
						} elseif ( 'content' === $field ) {
							$edit->texts( array( $target_key => $valid[ $key ] ) );
						} else {
							$field_texts[ $field ][ $target_key ] = $valid[ $key ];
						}

						$advanced[ $key ] = $valid[ $key ];

						if ( isset( $operation['unit'] ) ) {
							// It takes the place of a part that is gone.
							$removed = array_merge( $removed, $this->removed_at( $state, array( $target_key => true ) ) );
							++$counts['inserted'];
							++$counts['removed'];
						}
						break;

					case 'alt':
						$key = (string) $operation['source'];

						if ( ! isset( $valid[ $key ] ) ) {
							$carried_out = false;
							break;
						}

						$edit->alt( (string) $operation['unit'], (int) $operation['image'], $source->content(), $key, $valid[ $key ] );
						$advanced[ $key ] = $valid[ $key ];
						++$counts['inserted'];
						break;

					case 'empty':
						$edit->clear( (string) $operation['target'] );
						$removed = array_merge( $removed, $this->removed_at( $state, array( (string) $operation['target'] => true ) ) );
						++$counts['removed'];
						break;

					case 'insert':
						$filled      = $this->filled( $operation, $source, $target, $valid );
						$inserted_ok = false;

						// Without the texts it `needs`, the unit it stood in stays, and it in there.
						if ( null === $filled || array() !== array_diff_key( array_flip( $operation['needs'] ?? array() ), $valid ) ) {
							$carried_out = false;
							break;
						}

						$after = isset( $operation['after'] ) ? (string) $operation['after'] : null;
						$edit->insert( $source->content(), (string) $operation['source'], $filled->texts, $after, null === $after ? (string) $operation['container'] : null, $filled->kept, $filled->units );
						$advanced    = array_merge( $advanced, $filled->added );
						$inserted_ok = true;

						if ( empty( $operation['textless'] ) ) {
							++$counts['inserted'];
						}
						break;

					case 'frame':
						$edit->frame( (string) $operation['unit'], $source->content(), (string) $operation['source'], $operation['gaps'] );
						break;

					case 'replace':
						$filled      = $this->filled( $operation, $source, $target, $valid );
						$inserted_ok = null !== $filled;
						$carried_out = $carried_out && $inserted_ok;

						if ( null !== $filled ) {
							$edit->replace( (string) $operation['unit'], $source->content(), (string) $operation['source'], $filled->texts, $filled->kept, $filled->units );
							$advanced = array_merge( $advanced, $filled->added );
							$removed  = array_merge( $removed, $this->removed_within( $state, $content, (string) $operation['unit'] ) );
						}
						break;

					case 'remove':
						if ( ! empty( $operation['moved'] ) && ! $inserted_ok ) {
							break;
						}

						if ( empty( $operation['moved'] ) && $lacks_new ) {
							// It may be what a new part replaces: it goes once all of them are there.
							$carried_out = false;
							break;
						}

						$edit->remove( (string) $operation['unit'] );
						$removed = array_merge( $removed, $this->removed_within( $state, $content, (string) $operation['unit'] ) );

						if ( ! empty( $operation['moved'] ) ) {
							++$counts['moved'];
						} elseif ( empty( $operation['textless'] ) ) {
							++$counts['removed'];
						}
						break;

					case 'move':
						$edit->move( (string) $operation['unit'], isset( $operation['after'] ) ? (string) $operation['after'] : null );
						++$counts['moved'];
						break;

					case 'rebuild':
						$filled      = $this->filled( $operation, $source, $target, $valid );
						$carried_out = $carried_out && null !== $filled;

						if ( null !== $filled ) {
							$edit->rebuild( $source->content(), $filled->texts, $filled->kept, $filled->units );
							$format              = $source->format;
							$advanced            = array_merge( $advanced, $filled->added );
							$removed             = array_merge( $removed, $this->removed_in_field( $state, 'content' ) );
							$counts['inserted'] += $this->count_placed( $plan, $source, Plan::INSERT );
							$counts['removed']  += $this->count_placed( $plan, $target, Plan::REMOVE );
							$counts['moved']    += $this->count_placed( $plan, $source, Plan::MOVE );
						}
						break;

					case 'field':
						$field   = (string) $operation['field'];
						$filled  = $this->filled( $operation, $source, $target, $valid );
						$segment = $source->field( $field );

						if ( null !== $filled && null !== $segment ) {
							$field_sets[ $field ] = $segment->rebuild( $filled->texts, $filled->kept );
							$advanced             = array_merge( $advanced, $filled->added );
							$removed              = array_merge( $removed, $this->removed_in_field( $state, $field ) );
						}
						break;

					case 'clear':
						$field_sets[ (string) $operation['field'] ] = '';
						$removed                                    = array_merge( $removed, $this->removed_in_field( $state, (string) $operation['field'] ) );
						break;
				}//end switch
			} catch ( InvalidArgumentException | ServiceError $error ) {
				// An operation that does not fit this translation is left out; its parts stay outstanding.
				unset( $error );
				$inserted_ok = false;
				$carried_out = false;
			}//end try
		}//end foreach

		$changes = $this->changes( $target, $edit, $field_texts, $field_sets, $format );

		if ( null !== $status && $target->post_id > 0 ) {
			$current = get_post_status( $target->post_id );

			if ( $current !== $status ) {
				$changes['fields']['post_status'] = $status;

				if ( null !== $password ) {
					// In the same write, so the translation is never public without it.
					$changes['fields']['post_password'] = $password;
				}
			}
		}

		// Parts of which only the markup inside changed kept their text: they count with the markup.
		$delivered = array_keys( array_diff_key( $advanced, $plan->known ) );

		self::require_whole( $actor, $plan->target_id, $plan->edition, $format, $changes['fields'] );

		$result = array(
			'applied'  => $delivered,
			'rejected' => $checked['rejected'],
			'missing'  => $checked['missing'],
			'inserted' => $counts['inserted'],
			'removed'  => $counts['removed'],
			// A list or section that is written anew takes along the parts that move within it.
			'moved'    => max( $counts['moved'], $carried_out ? $this->count_placed( $plan, $source, Plan::MOVE ) : 0 ),
			'markup'   => count( array_filter( $plan->markup, static fn ( array $change ): bool => isset( $plan->known[ (string) $change['source'] ] ) ? isset( $advanced[ (string) $change['source'] ] ) : ! $lacks_any ) ),
			'pending'  => false,
			'baseline' => null,
			'state'    => $state,
		);

		if ( ! empty( $options['dry_run'] ) ) {
			return $result;
		}

		$settled = ! $carried_out ? array() : array_filter( $plan->parts, static fn ( array $part ): bool => in_array( $part['action'], array( Plan::MOVE, Plan::REMOVE ), true ) && ! empty( $part['placed'] ) );

		if ( array() === $changes['fields'] && array() === $changes['meta'] && array() === $changes['seo'] && array() === $advanced && array() === $removed && array() === $settled && ( ! $carried_out || array() === $plan->markup ) ) {
			return $result;
		}

		SyncHooks::without_tracking(
			$plan->target_id,
			function () use ( $actor, $plan, $target, $format, $changes ): void {
				if ( $format !== $target->format ) {
					$this->writer->convert( $plan->source_id, $plan->target_id, $target->format, $format );
				}

				$this->writer->save( $actor, $plan->target_id, $format, $changes['fields'], $changes['meta'], $changes['seo'] );
			}
		);

		$edited    = ! empty( $options['edited_by_hand'] );
		$writer    = is_string( $options['source'] ?? null ) ? $options['source'] : 'manual';
		$committed = $this->tracking->commit(
			$record,
			$state,
			$this->tracking->writer()->for_update( $state, $advanced, array_fill_keys( $removed, true ), $plan->structure && $carried_out ),
			$actor,
			// Without a new text, whoever wrote the texts stays the last writer, so later updates use the same source.
			array() === $delivered && '' !== $record->updated_by ? $record->updated_by : $writer,
			array(
				'lock'     => $edited ? $delivered : array(),
				// The part a `take` authorizes, and the parts planned despite their lock that this write wrote; other locks stay.
				'unlock'   => array_values( array_unique( array_merge( null === $plan->authorized ? array() : array( $plan->authorized ), array_intersect( $plan->unlocked, array_keys( $advanced ) ) ) ) ),
				'drop'     => $removed,
				'job_item' => is_string( $options['job_item'] ?? null ) ? $options['job_item'] : '',
			),
			$plan->structure && $carried_out && ! $plan->partial && array() === $checked['missing'] && array() === $checked['rejected']
		);

		$result['baseline'] = $committed['baseline']->id;
		$result['state']    = $committed['state'];
		$lost               = $committed['state']->not_kept( $result['applied'] );

		if ( array() !== $lost ) {
			$result['applied']  = array_values( array_diff( $result['applied'], $lost ) );
			$result['rejected'] = array_merge( $result['rejected'], array_map( array( self::class, 'not_kept' ), $lost ) );
		}

		return $result;
	}

	/**
	 * Refuse what `apply()` would refuse because of HTML the actor may not
	 * publish, for a dry run: nothing is written.
	 *
	 * @param Actor                $actor  Actor.
	 * @param Plan                 $plan   Plan.
	 * @param Record               $record Record.
	 * @param SyncState            $state  The pair as planned.
	 * @param array<string,string> $texts  Texts by source key.
	 * @param string|null          $status Status to set.
	 * @throws ServiceError `sitechorus_html_removed`.
	 */
	public function check_html( Actor $actor, Plan $plan, Record $record, SyncState $state, array $texts, ?string $status = null ): void {
		if ( ! HtmlFiltering::filters( $actor ) ) {
			return;
		}

		$target = get_post( $plan->target_id );
		$source = get_post( $plan->source_id );

		if ( null !== $status && $target instanceof WP_Post && $source instanceof WP_Post ) {
			$status = InheritedStatus::for_existing( $status, $source->post_status, $target->post_status );
		}

		$this->write( $actor, $plan, $record, $state, $texts, array( 'dry_run' => true ), $status );
	}

	/**
	 * Refuse a save that would take HTML from the page, because the person
	 * it is for may not publish it. WordPress runs the title, the excerpt
	 * and the whole content through its filters again whatever changed, so
	 * an embed beside a new text would go as well.
	 *
	 * @param Actor               $actor   Actor.
	 * @param int                 $post_id The translation.
	 * @param string              $edition Its edition.
	 * @param ContentFormat|null  $format  The format it is saved in, null for its own.
	 * @param array<string,mixed> $fields  Post fields to save; without any, WordPress filters nothing.
	 * @throws ServiceError `sitechorus_html_removed`.
	 */
	public static function require_whole( Actor $actor, int $post_id, string $edition, ?ContentFormat $format, array $fields ): void {
		$post = array() !== $fields && HtmlFiltering::filters( $actor ) ? get_post( $post_id ) : null;

		if ( ! $post instanceof WP_Post ) {
			return;
		}

		$tags = LostHtml::names( LostHtml::of( $actor, $post, $format, $fields ) );

		if ( array() !== $tags ) {
			$refusal = ServiceError::refused(
				'sitechorus_html_removed',
				sprintf(
					/* translators: 1: HTML tags, such as "<iframe>", 2: Language name. */
					__( 'WordPress would remove %1$s from the %2$s page, because you may not publish that HTML, so nothing was changed. Someone who may publish any HTML can make this update.', 'sitechorus' ),
					HtmlFiltering::named( $tags ),
					Labels::language( $edition )
				),
				array(
					'post'            => $post_id,
					'tags'            => $tags,
					'filtered'        => true,
					'nothing_written' => true,
				)
			);
			throw $refusal;
		}
	}

	/**
	 * The rejection of a part that was written but that the translation does
	 * not read back as its part, so it still counts as never delivered.
	 *
	 * @param string $key Source key.
	 * @return array{key:string,code:string,message:string,details:array<string,mixed>}
	 */
	public static function not_kept( string $key ): array {
		return array(
			'key'     => $key,
			'code'    => 'sitechorus_part_not_kept',
			/* translators: %s: Segment key. */
			'message' => sprintf( __( 'The text of part "%s" does not read back as one part of the translation (a blank line it added splits it, for example), so the part still counts as not translated.', 'sitechorus' ), $key ),
			'details' => array(),
		);
	}

	/**
	 * Check the texts the plan needs: present, and with the source part's
	 * placeholders.
	 *
	 * @param Plan                 $plan   Plan.
	 * @param SegmentedPost        $source Source.
	 * @param array<string,string> $texts  Texts by source key.
	 * @return array{valid:array<string,string>,rejected:list<array{key:string,code:string,message:string,details:array<string,mixed>}>,missing:list<string>}
	 */
	private function check_texts( Plan $plan, SegmentedPost $source, array $texts ): array {
		$valid    = array();
		$rejected = array();
		$missing  = array();

		foreach ( $plan->translate as $key ) {
			$segment = $source->segment( $key );

			if ( ! isset( $texts[ $key ] ) || null === $segment ) {
				$missing[] = $key;
				continue;
			}

			try {
				Placeholders::check( $segment, $texts[ $key ] );
				$valid[ $key ] = $texts[ $key ];
			} catch ( ServiceError $error ) {
				$rejected[] = array(
					'key'     => $key,
					'code'    => $error->error_code,
					'message' => $error->getMessage(),
					'details' => $error->details,
				);
			}
		}

		return array(
			'valid'    => $valid,
			'rejected' => $rejected,
			'missing'  => $missing,
		);
	}

	/**
	 * What goes into every part of a unit or field an operation fills. Null
	 * when a new text is missing.
	 *
	 * @param array<string,mixed>  $operation Operation with `fill`.
	 * @param SegmentedPost        $source    Source.
	 * @param SegmentedPost        $target    Translation.
	 * @param array<string,string> $valid     Valid new texts.
	 * @return Filling|null
	 */
	private function filled( array $operation, SegmentedPost $source, SegmentedPost $target, array $valid ): ?Filling {
		return Filling::of( is_array( $operation['fill'] ?? null ) ? $operation['fill'] : array(), is_array( $operation['units'] ?? null ) ? $operation['units'] : array(), $source, $target, $valid );
	}

	/**
	 * Entries of removed parts whose translation sits inside a unit of the translation.
	 *
	 * @param SyncState        $state   State.
	 * @param SegmentedContent $content The translation's content.
	 * @param string           $unit    Unit key.
	 * @return list<int>
	 */
	private function removed_within( SyncState $state, SegmentedContent $content, string $unit ): array {
		$inside = array();
		$found  = $content->unit( $unit );

		if ( null === $found ) {
			return array();
		}

		foreach ( $content->segments_within( $found ) as $segment ) {
			$inside[ $segment->key ] = true;
		}

		return $this->removed_at( $state, $inside );
	}

	/**
	 * Entries of removed parts by their keys in the translation.
	 *
	 * @param SyncState          $state State.
	 * @param array<string,true> $keys  Keys.
	 * @return list<int>
	 */
	private function removed_at( SyncState $state, array $keys ): array {
		$entries = array();

		foreach ( $state->removed as $part ) {
			if ( null !== $part->entry && null !== $part->target && isset( $keys[ $part->target ] ) ) {
				$entries[] = $part->entry->id;
			}
		}

		return $entries;
	}

	/**
	 * How many parts with an action the plan carries out in the content.
	 *
	 * @param Plan          $plan   Plan.
	 * @param SegmentedPost $post   The post the parts are in: the source, or the translation for removed ones.
	 * @param string        $action Action.
	 * @return int
	 */
	private function count_placed( Plan $plan, SegmentedPost $post, string $action ): int {
		$key = Plan::REMOVE === $action ? 'target' : 'key';

		return count( array_filter( $plan->parts, static fn ( array $part ): bool => $part['action'] === $action && ! empty( $part['placed'] ) && 'content' === $post->field_of( (string) $part[ $key ] ) ) );
	}

	/**
	 * Entries of removed parts of a field.
	 *
	 * @param SyncState $state State.
	 * @param string    $field Field.
	 * @return list<int>
	 */
	private function removed_in_field( SyncState $state, string $field ): array {
		$entries = array();

		foreach ( $state->removed as $part ) {
			if ( null !== $part->entry && $part->field === $field ) {
				$entries[] = $part->entry->id;
			}
		}

		return $entries;
	}

	/**
	 * The post fields and custom fields that change.
	 *
	 * @param SegmentedPost                      $target      Translation.
	 * @param ContentEdit                        $edit        Content edit.
	 * @param array<string,array<string,string>> $field_texts New texts of field parts, by field.
	 * @param array<string,string>               $field_sets  Fields rebuilt from the source.
	 * @param ContentFormat                      $format      Format the content is saved in.
	 * @return array{fields:array<string,string>,meta:array<string,string>,seo:array<string,string>}
	 */
	private function changes( SegmentedPost $target, ContentEdit $edit, array $field_texts, array $field_sets, ContentFormat $format ): array {
		$changes = array(
			'fields' => array(),
			'meta'   => array(),
			'seo'    => array(),
		);
		$values  = array();

		try {
			$content = $edit->apply();
		} catch ( InvalidArgumentException $error ) {
			$refusal = ServiceError::refused(
				'sitechorus_update_failed',
				__( 'SiteChorus could not fit the update into this translation. Nothing was changed.', 'sitechorus' ),
				array( 'reason' => $error->getMessage() )
			);
			throw $refusal;
		}

		if ( $content !== $target->content()->content || $format !== $target->format ) {
			$values['content'] = $content;
		}

		if ( ContentFormat::Markdown === $target->format && $format !== $target->format ) {
			$changes['fields']['post_content_filtered'] = '';
		}

		foreach ( $field_texts as $field => $texts ) {
			$segmented = $target->field( $field );

			if ( null !== $segmented ) {
				$values[ $field ] = $segmented->rebuild( $texts );
			}
		}

		$values = array_merge( $values, $field_sets );

		foreach ( $values as $field => $value ) {
			if ( str_starts_with( $field, 'meta/' ) ) {
				$changes['meta'][ substr( $field, 5 ) ] = $value;
				continue;
			}

			if ( str_starts_with( $field, SeoPlugins::FIELD_PREFIX ) ) {
				$changes['seo'][ substr( $field, strlen( SeoPlugins::FIELD_PREFIX ) ) ] = $value;
				continue;
			}

			$name = match ( $field ) {
				'title' => 'post_title',
				'excerpt' => 'post_excerpt',
				default => $format->text_field(),
			};

			$changes['fields'][ $name ] = $value;
		}

		return $changes;
	}
}
