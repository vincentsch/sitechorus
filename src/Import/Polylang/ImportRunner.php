<?php
/**
 * Works through an import from Polylang in batches.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Import\Polylang;

use ActionScheduler;
use SiteChorus\Content\Backfill;
use SiteChorus\Content\ContentObjects;
use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\Index;
use SiteChorus\Content\Members;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionService;
use SiteChorus\Jobs\NamedLock;
use SiteChorus\Menus\MenuVersions;
use SiteChorus\Options\SiteTexts;
use SiteChorus\Options\SiteTextsService;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Support\ServiceError;
use Throwable;

/**
 * The run of an import (Action Scheduler hook `sitechorus_import_polylang`,
 * group `sitechorus`), one batch per action under a named lock. Each batch
 * reads Polylang's data and plans again with the content policies stored
 * on its record, then continues at the step and position its record names:
 *
 * 1. `prepare`: the translated types, the main edition's new ID, the
 *    editions (created, updated, made live);
 * 2. `content`: about 200 posts and terms per batch (filter
 *    `sitechorus_import_batch_size`): editions set, groups linked with
 *    origin `imported`, objects already right counted as unchanged,
 *    conflicts with what a person made skipped; then the objects without
 *    a language join the main edition;
 * 3. `menus`, `strings`, `media`;
 * 4. `verify`, then `finish`: the switcher answer, address rules refreshed,
 *    the Polylang record, the activity entry and the final status.
 *
 * There are no transactions (MyISAM sites): every step is safe to repeat,
 * and an interrupted batch continues from the record. The writes go
 * through the services as SiteChorus itself, after the person's right to
 * import is checked again. A step that throws ends the import `failed`
 * with the step and the reason; it is never retried automatically.
 */
final class ImportRunner {

	public const HOOK = 'sitechorus_import_polylang';

	public const STEP_PREPARE = 'prepare';
	public const STEP_CONTENT = 'content';
	public const STEP_MENUS   = 'menus';
	public const STEP_STRINGS = 'strings';
	public const STEP_MEDIA   = 'media';
	public const STEP_VERIFY  = 'verify';
	public const STEP_FINISH  = 'finish';

	/**
	 * The steps in order.
	 */
	public const STEPS = array( self::STEP_PREPARE, self::STEP_CONTENT, self::STEP_MENUS, self::STEP_STRINGS, self::STEP_MEDIA, self::STEP_VERIFY, self::STEP_FINISH );

	/**
	 * Objects per batch.
	 */
	public const BATCH_SIZE = 200;

	/**
	 * Records.
	 *
	 * @var ImportRecords
	 */
	private ImportRecords $records;

	/**
	 * Create the runner.
	 *
	 * @param ImportRecords|null $records Records.
	 */
	public function __construct( ?ImportRecords $records = null ) {
		$this->records = $records ?? new ImportRecords();
	}

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( self::HOOK, array( self::class, 'run_scheduled' ), 10, 1 );
		add_action( ScheduledEvents::RUN_UPKEEP, array( self::class, 'upkeep' ), 10, 0 );
		add_action( 'action_scheduler_failed_execution', array( self::class, 'resume_failed_action' ), 10, 1 );
		add_action( 'action_scheduler_unexpected_shutdown', array( self::class, 'resume_failed_action' ), 10, 1 );
	}

	/**
	 * Action Scheduler callback.
	 *
	 * @param mixed $import_id Import ID.
	 */
	public static function run_scheduled( mixed $import_id ): void {
		if ( is_string( $import_id ) && '' !== $import_id ) {
			( new self() )->run( $import_id );
		}
	}

	/**
	 * Schedule the next batch. Nothing runs inline on a page load.
	 *
	 * @param string $import_id Import ID.
	 * @param int    $delay     Seconds to wait.
	 * @param bool   $unique    Whether to skip it when an action is waiting or running (a batch that schedules its successor is still running).
	 */
	public static function schedule( string $import_id, int $delay = 0, bool $unique = true ): void {
		if ( ! ScheduledEvents::action_scheduler_ready() || ( $unique && false !== as_next_scheduled_action( self::HOOK, array( $import_id ), ScheduledEvents::ACTION_GROUP ) ) ) {
			return;
		}

		if ( $delay > 0 ) {
			as_schedule_single_action( time() + $delay, self::HOOK, array( $import_id ), ScheduledEvents::ACTION_GROUP );
		} else {
			as_enqueue_async_action( self::HOOK, array( $import_id ), ScheduledEvents::ACTION_GROUP );
		}
	}

	/**
	 * Hourly upkeep: an import still working without a waiting action
	 * (its action was lost) gets a new one.
	 */
	public static function upkeep(): void {
		$latest = PolylangRecord::stored()->latest_import;
		$record = '' === $latest ? null : ( new ImportRecords() )->find( $latest );

		if ( null !== $record && in_array( $record['status'], ImportRecords::ACTIVE, true ) ) {
			self::schedule( $latest );
		}
	}

	/**
	 * When a batch was interrupted (a fatal error, a timeout), continue in a
	 * minute from the record.
	 *
	 * @param mixed $action_id Action Scheduler action ID.
	 */
	public static function resume_failed_action( mixed $action_id ): void {
		if ( ! is_numeric( $action_id ) || ! class_exists( ActionScheduler::class, false ) ) {
			return;
		}

		try {
			$action = ActionScheduler::store()->fetch_action( (string) $action_id );
		} catch ( Throwable $error ) {
			unset( $error );
			return;
		}

		$args = $action->get_args();

		if ( self::HOOK === $action->get_hook() && is_string( $args[0] ?? null ) ) {
			self::schedule( $args[0], MINUTE_IN_SECONDS );
		}
	}

	/**
	 * Work on an import for one batch, and schedule the next one while it
	 * is not finished.
	 *
	 * @param string $import_id Import ID.
	 * @param bool   $schedule  Whether to schedule the next batch (WP-CLI runs them here instead).
	 * @return array<string,mixed>|null The record after the batch, null when there is none.
	 */
	public function run( string $import_id, bool $schedule = true ): ?array {
		$lock = new NamedLock( 'import', 0 );

		if ( ! $lock->acquire( $import_id ) ) {
			return $this->records->find( $import_id );
		}

		try {
			$record = $this->records->find( $import_id );

			if ( null === $record || ! in_array( $record['status'], ImportRecords::ACTIVE, true ) ) {
				return $record;
			}

			$record = $this->batch( $record );
			$this->records->save( $record );

			if ( $schedule && in_array( $record['status'], ImportRecords::ACTIVE, true ) ) {
				self::schedule( $import_id, 0, false );
			}

			if ( ! in_array( $record['status'], ImportRecords::ACTIVE, true ) ) {
				// The background assignment stood still for the import; it takes what the import did not place.
				( new Backfill() )->start_for_new_types();
			}

			return $record;
		} finally {
			$lock->release( $import_id );
		}//end try
	}

	/**
	 * One batch.
	 *
	 * @param array<string,mixed> $record Record.
	 * @return array<string,mixed> The record after it.
	 */
	private function batch( array $record ): array {
		$initiator = self::initiator( $record );
		$step      = (string) $record['step'];

		try {
			// The person's right to import is checked again for every batch.
			( new Policy() )->require_import_polylang( $initiator );

			$record['status'] = ImportRecords::STATUS_RUNNING;
			$budget           = max( 1, (int) apply_filters( 'sitechorus_import_batch_size', self::BATCH_SIZE ) );

			while ( $budget > 0 && in_array( $record['status'], ImportRecords::ACTIVE, true ) ) {
				$step = (string) $record['step'];
				$plan = ( new ImportPlanner() )->plan( ( new PolylangReader() )->read(), ImportRecords::content_policies( $record ) );

				if ( ! $plan->runnable() ) {
					$first   = $plan->blocking[0];
					$refusal = ServiceError::refused( $first['code'], $first['message'] );
					throw $refusal;
				}

				switch ( $step ) {
					case self::STEP_PREPARE:
						$record = $this->prepare( $record, $plan );
						$record = self::next_step( $record );
						break;

					case self::STEP_CONTENT:
						$record = $this->content( $record, $plan, $budget );
						break;

					case self::STEP_MENUS:
						$record = $this->menus( $record, $plan );
						$record = self::next_step( $record );
						break;

					case self::STEP_STRINGS:
						$record = $this->strings( $record, $plan );
						$record = self::next_step( $record );
						break;

					case self::STEP_MEDIA:
						foreach ( $plan->media as $entry ) {
							$record['counts']['media_texts'] += ImportedMedia::apply( Actor::system(), $entry ) ? 1 : 0;
						}
						$record = self::next_step( $record );
						break;

					case self::STEP_VERIFY:
						$record['status']       = ImportRecords::STATUS_VERIFYING;
						$record['verification'] = ( new ImportVerifier() )->verify( $plan );
						$record                 = self::next_step( $record );
						$record['status']       = ImportRecords::STATUS_VERIFYING;
						break;

					default:
						$record = $this->finish( $record, $plan, $initiator );
						break;
				}//end switch
			}//end while
		} catch ( Throwable $error ) {
			$record['status']      = ImportRecords::STATUS_FAILED;
			$record['finished_at'] = gmdate( 'Y-m-d\TH:i:s\Z' );
			$record['error']       = array(
				'step'    => $step,
				'code'    => $error instanceof ServiceError ? $error->error_code : 'sitechorus_import_failed',
				'message' => $error instanceof ServiceError ? $error->getMessage() : __( 'The import stopped because of an unexpected problem on the site.', 'sitechorus' ),
			);
		}//end try

		return $record;
	}

	/**
	 * Who the import acts for: the person, tool or command line that started
	 * it, or SiteChorus when it started itself.
	 *
	 * @param array<string,mixed> $record Record.
	 * @return Actor
	 */
	private static function initiator( array $record ): Actor {
		$started_by = is_array( $record['started_by'] ?? null ) ? $record['started_by'] : array();
		$channel    = (string) ( $started_by['channel'] ?? '' );

		return Actor::CHANNEL_SYSTEM === $channel && 0 === (int) ( $started_by['user_id'] ?? 0 )
			? Actor::system()
			: Actor::initiator( (int) ( $started_by['user_id'] ?? 0 ), $channel, (string) ( $started_by['client'] ?? '' ), (string) ( $started_by['connection'] ?? '' ) );
	}

	/**
	 * The record at the next step.
	 *
	 * @param array<string,mixed> $record Record.
	 * @return array<string,mixed>
	 */
	private static function next_step( array $record ): array {
		$index            = array_search( $record['step'], self::STEPS, true );
		$record['step']   = self::STEPS[ false === $index ? 0 : min( count( self::STEPS ) - 1, $index + 1 ) ];
		$record['cursor'] = 0;

		return $record;
	}

	/**
	 * Make the types translatable, give the main edition Polylang's code
	 * and create or update the editions.
	 *
	 * @param array<string,mixed> $record Record.
	 * @param ImportPlan          $plan   Plan.
	 * @return array<string,mixed>
	 */
	private function prepare( array $record, ImportPlan $plan ): array {
		$system  = Actor::system();
		$silent  = ActivityLog::silent();
		$changes = ImportPlanner::type_changes( $plan, new TranslatableTypes() );

		if ( array() !== $changes ) {
			( new SettingsService( null, null, $silent ) )->update( $system, $changes );
		}

		$service = new EditionService( null, $silent );

		if ( null !== $plan->rename ) {
			$service->rename_for_import( $plan->rename['from'], $plan->rename['to'] );
		}

		$editions = $plan->editions;

		// The main edition first, so its address is free before the others take theirs.
		usort( $editions, static fn ( array $a, array $b ): int => (int) $b['main'] <=> (int) $a['main'] );

		foreach ( $editions as $entry ) {
			$edition = $entry['edition'];
			$fields  = self::fields( $edition );

			if ( 'create' === $entry['action'] ) {
				$service->create( $system, $fields + array( 'id' => $edition->id ) );
				++$record['counts']['editions_created'];
			} elseif ( 'update' === $entry['action'] ) {
				$service->update( $system, $edition->id, $fields );
				++$record['counts']['editions_updated'];
			}

			$current = ( new EditionRegistry() )->get( $edition->id );

			if ( $edition->is_live() && ! $current->is_live() ) {
				$service->launch( $system, $edition->id );
			} elseif ( ! $edition->is_live() && $current->is_live() && ! $entry['main'] ) {
				$service->hide( $system, $edition->id );
			}
		}

		return $record;
	}

	/**
	 * The fields of an edition that the import sets.
	 *
	 * @param Edition $edition Edition.
	 * @return array<string,mixed>
	 */
	private static function fields( Edition $edition ): array {
		return array_intersect_key( $edition->to_array(), array_flip( array( 'language', 'locale', 'name', 'native_name', 'direction', 'address', 'flag', 'order', 'content_policy' ) ) );
	}

	/**
	 * Work through posts and terms until the batch is used up.
	 *
	 * @param array<string,mixed> $record Record.
	 * @param ImportPlan          $plan   Plan.
	 * @param int                 $budget Objects left in this batch; counted down.
	 * @return array<string,mixed>
	 */
	private function content( array $record, ImportPlan $plan, int &$budget ): array {
		$system      = Actor::system();
		$silent      = ActivityLog::silent();
		$registry    = new EditionRegistry();
		$members     = new Members( null, null, $registry );
		$index       = new Index( null, null, null, null, $silent );
		$assignments = new EditionAssignments( $registry, $members, null, null, $index, $silent );
		$groups      = new TranslationGroups( $registry, $members, $assignments, $index, $silent );
		$repairs     = new EditionAssignments( $registry, $members, null, null, $index, new ActivityLog() );
		$initiator   = self::initiator( $record );
		$objects     = new ContentObjects();
		$state       = new ContentState();
		$units       = $plan->units;
		$unassigned  = $plan->data->unassigned;
		$cursor      = (int) $record['cursor'];
		$unit_count  = count( $units );
		$end         = $unit_count + count( $unassigned );

		while ( $budget > 0 && $cursor < $end ) {
			if ( $cursor < $unit_count ) {
				$unit   = $units[ $cursor ];
				$result = ImportPlanner::evaluate( $unit, $state, $plan->main );

				// An object with two languages keeps one first, so what the unit writes next reads that one.
				self::keep_one_language( $unit['kind'], $result['repair'], $state, $repairs, $members, $registry, $initiator );

				$record                      = $this->unit( $record, $unit, $result, $groups, $assignments, $objects );
				$budget                     -= count( $unit['members'] );
				$record['progress']['done'] += count( $unit['members'] );
			} else {
				$object = $unassigned[ $cursor - $unit_count ];
				$item   = $objects->find( new ObjectRef( $object['kind'], $object['id'] ) );
				$stored = $state->editions( $object['kind'], $object['id'] );

				if ( null !== $item && array() === $stored && ( new TranslatableTypes() )->includes( $item ) ) {
					$assignments->set( $item, $registry->main() );
					++$record['counts']['objects_assigned'];
				} elseif ( count( $stored ) > 1 ) {
					// Without a language in Polylang, it keeps the one visitors see.
					self::keep_one_language(
						$object['kind'],
						array(
							array(
								'id'      => $object['id'],
								'edition' => $stored[0],
							),
						),
						$state,
						$repairs,
						$members,
						$registry,
						$initiator
					);
				}

				--$budget;
				++$record['progress']['done'];
			}//end if

			++$cursor;
		}//end while

		$record['cursor'] = $cursor;

		if ( $cursor >= $end ) {
			// Objects with two languages the plan does not reach, such as posts in the trash, keep the one visitors see. They are few, so one batch takes them all.
			$others = array();

			foreach ( ImportPlanner::other_repairs( $plan, $state ) as $object ) {
				$others[ $object['kind'] ][] = array(
					'id'      => $object['id'],
					'edition' => $object['edition'],
				);
			}

			foreach ( $others as $kind => $planned ) {
				self::keep_one_language( $kind, $planned, $state, $repairs, $members, $registry, $initiator );
			}

			$record['progress']['done'] = $record['progress']['total'];
			$record                     = self::next_step( $record );
		}//end if

		return $record;
	}

	/**
	 * Leave objects that have more than one language term only the one
	 * planned for each, with an Activity line each, led by whoever started
	 * the import. An object its type, its address or the group rules refuse
	 * (`ImportPlanner::may_repair()`: no move that would give it the address
	 * of another object in that language; a linked object gets another
	 * language than the one visitors see only where that removes a
	 * duplicate from its group, keeps the one visitors see only where no
	 * other member has it too, and a group keeps one member per language),
	 * or a language that is gone, leaves the object as it is; the
	 * verification then reports it with the next step that can settle it.
	 * Every repair is decided before the first is written, as the preview
	 * counts them. The moves come first, against the group as it was: two
	 * members that share a language no other member has both end the
	 * duplicate, and the first move does not take away the second one's
	 * reason. Then the objects that keep the language visitors see, against
	 * the group without the members that move away from it, so one import
	 * settles the whole group.
	 *
	 * @param string             $kind     `post` or `term`.
	 * @param array<mixed>       $planned  Objects, the language each keeps and, for members of a unit, their language in Polylang.
	 * @phpstan-param list<array{id:int,edition:string,polylang?:string}> $planned
	 * @param ContentState       $state    SiteChorus's state when the batch started.
	 * @param EditionAssignments $repairs  Edition assignment that records its lines.
	 * @param Members            $members  Group members, with their object loader.
	 * @param EditionRegistry    $registry Editions.
	 * @param Actor              $actor    Who started the import.
	 */
	private static function keep_one_language( string $kind, array $planned, ContentState $state, EditionAssignments $repairs, Members $members, EditionRegistry $registry, Actor $actor ): void {
		$allowed = array();
		$moved   = array();

		foreach ( array( true, false ) as $moves ) {
			foreach ( $planned as $repair ) {
				$item    = $members->objects()->find( new ObjectRef( $kind, $repair['id'] ) );
				$edition = $registry->find( $repair['edition'] );

				if ( null !== $item && null !== $edition && ( $state->edition( $kind, $repair['id'] ) !== $edition->id ) === $moves && ImportPlanner::may_repair( $kind, $repair['id'], $edition->id, $state, $members, $repair['polylang'] ?? '', null, $moved ) ) {
					$allowed[] = array( $item, $edition );

					if ( $moves ) {
						$moved[ $repair['id'] ] = true;
					}
				}
			}
		}

		foreach ( $allowed as list( $item, $edition ) ) {
			try {
				$repairs->keep_one( $actor, $item, $edition );
			} catch ( ServiceError $refused ) {
				continue;
			}
		}
	}

	/**
	 * Apply one work unit.
	 *
	 * @param array<string,mixed> $record      Record.
	 * @param array<string,mixed> $unit        Unit.
	 * @phpstan-param array{kind:string,group:int,type:string,members:list<array{id:int,edition:string,type:string,status:string}>,problem:string} $unit
	 * @param array<string,mixed> $result      Its evaluation.
	 * @phpstan-param array{action:string,assign:list<array{id:int,edition:string}>,link:list<array{id:int,edition:string}>,group:?string,skipped:list<array{id:int,reason:string,polylang:string,sitechorus:string,linked:list<int>}>,repair:list<array{id:int,edition:string,polylang:string}>} $result
	 * @param TranslationGroups   $groups      Groups.
	 * @param EditionAssignments  $assignments Edition assignment.
	 * @param ContentObjects      $objects     Object loader.
	 * @return array<string,mixed>
	 */
	private function unit( array $record, array $unit, array $result, TranslationGroups $groups, EditionAssignments $assignments, ContentObjects $objects ): array {
		$kind   = $unit['kind'];
		$system = Actor::system();

		foreach ( $result['skipped'] as $item ) {
			$record = self::skip( $record, ImportReport::skipped_item( $kind, $item ) );
		}

		if ( 'unchanged' === $result['action'] ) {
			$record['counts']['objects_unchanged'] += count( $unit['members'] );

			if ( $unit['group'] > 0 && null !== $result['group'] ) {
				$record['groups'][ (string) $unit['group'] ] = $result['group'];
			}

			return $record;
		}

		try {
			if ( array() !== $result['link'] ) {
				$linked = $groups->link( $system, $kind, $result['link'], false, GroupMeta::ORIGIN_IMPORTED );

				$record['counts']['groups_linked']    += 1;
				$record['counts']['objects_assigned'] += count( $result['assign'] );

				if ( $unit['group'] > 0 && is_string( $linked['group'] ) ) {
					$record['groups'][ (string) $unit['group'] ] = $linked['group'];
				}

				return $record;
			}

			foreach ( $result['assign'] as $assign ) {
				$item    = $objects->get( new ObjectRef( $kind, $assign['id'] ) );
				$edition = ( new EditionRegistry() )->get( $assign['edition'] );

				$move = array(
					'item'    => $item,
					'edition' => $edition->id,
				);

				$assignments->require_translatable( $item );
				$assignments->refuse_collisions( array( $move ) );
				$assignments->move( $item, $edition, $assignments->site_part_changes( array( $move ) )[ $item->ref->key() ] ?? array() );
				++$record['counts']['objects_assigned'];
			}
		} catch ( ServiceError $error ) {
			foreach ( $unit['members'] as $member ) {
				$record = self::skip(
					$record,
					array(
						'object'     => ( new ObjectRef( $kind, $member['id'] ) )->to_array(),
						'reason'     => $error->error_code,
						'detail'     => $error->getMessage(),
						'polylang'   => array( 'edition' => $member['edition'] ),
						'sitechorus' => array(
							'edition' => '',
							'linked'  => array(),
						),
					)
				);
			}
		}//end try

		return $record;
	}

	/**
	 * Remember a skipped item once.
	 *
	 * @param array<string,mixed> $record Record.
	 * @param array<string,mixed> $item   Skipped item.
	 * @return array<string,mixed>
	 */
	private static function skip( array $record, array $item ): array {
		foreach ( $record['skipped'] as $known ) {
			if ( ( $known['object'] ?? null ) === $item['object'] ) {
				return $record;
			}
		}

		$record['skipped'][] = $item;
		++$record['counts']['objects_skipped'];

		return $record;
	}

	/**
	 * Place the main menus at their theme locations and link the menus of
	 * the other languages as their versions.
	 *
	 * @param array<string,mixed> $record Record.
	 * @param ImportPlan          $plan   Plan.
	 * @return array<string,mixed>
	 */
	private function menus( array $record, ImportPlan $plan ): array {
		$versions = new MenuVersions();

		foreach ( $plan->menus as $location ) {
			if ( '' !== $location['problem'] ) {
				continue;
			}

			if ( $location['set_location'] ) {
				$locations                          = get_theme_mod( 'nav_menu_locations', array() );
				$locations                          = is_array( $locations ) ? $locations : array();
				$locations[ $location['location'] ] = $location['menu'];

				set_theme_mod( 'nav_menu_locations', $locations );
				++$record['counts']['menu_locations_set'];
			}

			foreach ( $location['versions'] as $version ) {
				if ( 'link' === $version['action'] ) {
					$versions->link( $location['menu'], $version['edition'], $version['menu'] );
					++$record['counts']['menu_versions'];
				}
			}
		}//end foreach

		return $record;
	}

	/**
	 * The site title and tagline as site texts, the other texts in the
	 * string catalogue. Texts a person set stay.
	 *
	 * @param array<string,mixed> $record Record.
	 * @param ImportPlan          $plan   Plan.
	 * @return array<string,mixed>
	 */
	private function strings( array $record, ImportPlan $plan ): array {
		$system  = Actor::system();
		$service = new SiteTextsService( null, null, ActivityLog::silent() );
		$by      = array();

		foreach ( $plan->site_texts as $text ) {
			$current = SiteTexts::stored()->text( $text['edition'], $text['key'] );

			if ( null === $current ) {
				$by[ $text['edition'] ][ $text['key'] ] = $text['text'];
			} elseif ( $current !== $text['text'] ) {
				++$record['counts']['site_texts_kept'];
			}
		}

		foreach ( $by as $edition => $texts ) {
			$service->update( $system, (string) $edition, array( 'texts' => $texts ) );
			$record['counts']['site_texts'] += count( $texts );
		}

		$result = ( new ImportedStrings() )->apply( $system, $plan->strings, new \SiteChorus\Strings\StringsService( null, null, null, ActivityLog::silent() ) );

		$record['counts']['strings_imported'] += $result['imported'];
		$record['counts']['strings_kept']     += $result['kept'];
		$record['counts']['strings_skipped']  += count( $result['skipped'] );

		return $record;
	}

	/**
	 * End the import: the switcher answer when Polylang had switcher items,
	 * the address rules refreshed, the Polylang record, one activity entry
	 * with the counts, and the final status from the verification.
	 *
	 * @param array<string,mixed> $record    Record.
	 * @param ImportPlan          $plan      Plan.
	 * @param Actor               $initiator Who started it.
	 * @return array<string,mixed>
	 */
	private function finish( array $record, ImportPlan $plan, Actor $initiator ): array {
		if ( $plan->data->switcher_count() > 0 ) {
			( new SettingsService( null, null, ActivityLog::silent() ) )->update( Actor::system(), array( 'setup' => array( 'switcher_placed' => true ) ) );
		}

		flush_rewrite_rules( false );

		$passed                = true === ( $record['verification']['passed'] ?? false );
		$record['status']      = $passed ? ImportRecords::STATUS_DONE : ImportRecords::STATUS_DONE_WITH_PROBLEMS;
		$record['finished_at'] = gmdate( 'Y-m-d\TH:i:s\Z' );

		$term_ids = array();

		foreach ( $plan->data->languages as $language ) {
			$term_ids[ $language->slug ] = $language->term_id;
		}

		PolylangRecord::stored()->save(
			array(
				'import_id'   => $record['id'],
				'finished_at' => $record['finished_at'],
				'term_ids'    => $term_ids,
			)
		);

		$counts = $record['counts'];

		( new ActivityLog() )->record(
			$initiator,
			'polylang_imported',
			sprintf(
				/* translators: 1: Number of languages, 2: Number of linked translations, 3: Number of pages, posts, categories and tags placed in a language. */
				__( 'Imported from Polylang: %1$s, %2$s, %3$s.', 'sitechorus' ),
				/* translators: %s: Number of languages. */
				sprintf( _n( '%s language', '%s languages', count( $plan->editions ), 'sitechorus' ), number_format_i18n( count( $plan->editions ) ) ),
				/* translators: %s: Number of groups of translations. */
				sprintf( _n( '%s set of translations linked', '%s sets of translations linked', (int) $counts['groups_linked'], 'sitechorus' ), number_format_i18n( (int) $counts['groups_linked'] ) ),
				/* translators: %s: Number of items. */
				sprintf( _n( '%s item placed in its language', '%s items placed in their languages', (int) $counts['objects_assigned'], 'sitechorus' ), number_format_i18n( (int) $counts['objects_assigned'] ) )
			),
			null,
			'',
			'',
			array(
				'import'   => $record['id'],
				'counts'   => $counts,
				'problems' => (int) ( $record['verification']['problem_count'] ?? 0 ),
			)
		);

		return $record;
	}
}
