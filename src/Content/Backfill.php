<?php
/**
 * Assigns existing content to the main edition in the background.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Import\Polylang\ImportService;
use SiteChorus\Import\Polylang\PolylangDetector;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Storage\IndexTable;
use WP_Post;
use WP_Term;

/**
 * When SiteChorus is set up on a site, and when a type becomes translatable,
 * the posts and terms that have no edition yet are assigned to the main
 * edition in small batches through Action Scheduler. Until a batch reaches
 * an object, it counts as the main edition wherever SiteChorus reads editions.
 *
 * A batch never gives an object a language somebody else gave it first: it
 * does not run, and none is queued, while SiteChorus waits for the import
 * from Polylang or while an import works, and it writes each object's
 * language with one statement that writes only while the object has none
 * (`EditionAssignments::set_if_none()`), because an editor or the API may
 * have set its language since the batch read its list. It never removes or
 * replaces a language. The import places what Polylang knows and starts
 * the batches again for the rest when it ends, however it ends. When the
 * waiting ends without an import (Polylang switched off by hand), the next
 * admin page load or the hourly upkeep starts them.
 *
 * The state lives in a small option that is not autoloaded: the types already
 * covered and the types still being worked through. A type of WooCommerce's
 * products that was covered and is no longer translated by default stays
 * translated while it has translations (`keep_translated_products()`).
 */
final class Backfill {

	public const HOOK         = 'sitechorus_assign_main_edition';
	public const STATE_OPTION = 'sitechorus_backfill';
	public const BATCH_SIZE   = 200;

	/**
	 * Translatable types.
	 *
	 * @var TranslatableTypes
	 */
	private TranslatableTypes $types;

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $registry;

	/**
	 * Edition assignment.
	 *
	 * @var EditionAssignments
	 */
	private EditionAssignments $assignments;

	/**
	 * Edition taxonomies.
	 *
	 * @var EditionTerms
	 */
	private EditionTerms $terms;

	/**
	 * Create the service.
	 *
	 * @param TranslatableTypes|null  $types       Translatable types.
	 * @param EditionRegistry|null    $registry    Editions.
	 * @param EditionAssignments|null $assignments Edition assignment.
	 * @param EditionTerms|null       $terms       Edition taxonomies.
	 */
	public function __construct( ?TranslatableTypes $types = null, ?EditionRegistry $registry = null, ?EditionAssignments $assignments = null, ?EditionTerms $terms = null ) {
		$this->types       = $types ?? new TranslatableTypes();
		$this->registry    = $registry ?? new EditionRegistry();
		$this->terms       = $terms ?? new EditionTerms();
		$this->assignments = $assignments ?? new EditionAssignments( $this->registry, null, $this->terms, $this->types );
	}

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( self::HOOK, array( self::class, 'run_scheduled_batch' ), 10, 0 );
		// Admin loads notice types that became translatable, for example a new plugin's post type.
		add_action( 'admin_init', array( self::class, 'check_on_admin' ), 20, 0 );
		// Batches that stood still for the import from Polylang start again without an admin page load.
		add_action( ScheduledEvents::RUN_UPKEEP, array( self::class, 'upkeep' ), 10, 0 );
	}

	/**
	 * Action Scheduler callback.
	 */
	public static function run_scheduled_batch(): void {
		( new self() )->run_batch();
	}

	/**
	 * Admin page load check.
	 */
	public static function check_on_admin(): void {
		if ( wp_doing_ajax() ) {
			return;
		}

		self::upkeep();
	}

	/**
	 * Hourly upkeep: work that is waiting without a queued batch gets one.
	 */
	public static function upkeep(): void {
		$backfill = new self();
		$backfill->keep_translated_products();
		$backfill->start_for_new_types();
	}

	/**
	 * Name WooCommerce's products, or a taxonomy only they use, in the
	 * settings where they were translated by default until now and have
	 * translations: after an update from a version that translated them by
	 * default, or where WooCommerce took over a site's own `product` type.
	 * Without this, their originals and translations would stand side by side
	 * in every language, no longer linked. Only while the list is the default
	 * one, and only until `start_for_new_types()` notes that the type is no
	 * longer covered, so a person's choice stays theirs.
	 */
	private function keep_translated_products(): void {
		$dropped = array_diff( $this->state()['covered'], $this->types->keys() );

		if ( array() === $dropped || ! IndexTable::is_ready() ) {
			return;
		}

		$index    = new IndexTable();
		$settings = $this->types->settings();
		$posts    = null === $settings->translatable_post_types ? $index->translated_subtypes( ObjectRef::POST, self::dropped_among( TranslatableTypes::product_post_types(), ObjectRef::POST, $dropped ) ) : array();
		$terms    = null === $settings->translatable_taxonomies ? $index->translated_subtypes( ObjectRef::TERM, self::dropped_among( TranslatableTypes::product_taxonomies(), ObjectRef::TERM, $dropped ) ) : array();
		$changes  = array();

		if ( array() !== $posts ) {
			$changes['translatable_post_types'] = array_merge( $this->types->listed_post_types(), $posts );
		}

		if ( array() !== $terms ) {
			$changes['translatable_taxonomies'] = array_merge( $this->types->listed_taxonomies(), $terms );
		}

		if ( array() !== $changes ) {
			( new SettingsService() )->update( Actor::system(), $changes );
		}
	}

	/**
	 * The types among some that are no longer translated.
	 *
	 * @param string[] $types   Post types or taxonomies.
	 * @phpstan-param list<string> $types
	 * @param string   $kind    `post` or `term`.
	 * @param string[] $dropped Types no longer translated, as `post:<type>` or `term:<taxonomy>`.
	 * @return list<string>
	 */
	private static function dropped_among( array $types, string $kind, array $dropped ): array {
		return array_values( array_filter( $types, static fn ( string $type ): bool => in_array( $kind . ':' . $type, $dropped, true ) ) );
	}

	/**
	 * Queue every translatable type that is not covered yet, and schedule a
	 * batch if work is waiting.
	 *
	 * @return list<string> Types queued now, as `post:<type>` or `term:<taxonomy>`.
	 */
	public function start_for_new_types(): array {
		$state     = $this->state();
		$current   = $this->types->keys();
		$covered   = array_values( array_intersect( $state['covered'], $current ) );
		$new_types = array_values( array_diff( $current, $covered ) );

		if ( array() !== $new_types || $covered !== $state['covered'] ) {
			$state = array(
				'covered' => array_values( array_unique( array_merge( $covered, $new_types ) ) ),
				'pending' => array_values( array_unique( array_merge( array_intersect( $state['pending'], $current ), $new_types ) ) ),
			);
			$this->save_state( $state );
		}

		if ( array() !== $state['pending'] ) {
			$this->schedule();
		}

		return $new_types;
	}

	/**
	 * Assign one batch of objects without an edition to the main edition.
	 *
	 * @return int Number of objects assigned.
	 */
	public function run_batch(): int {
		if ( self::import_decides() ) {
			return 0;
		}

		$state   = $this->state();
		$main    = $this->registry->main();
		$current = $this->types->keys();
		$left    = self::BATCH_SIZE;
		$done    = 0;

		$this->terms->ensure( $main );
		wp_defer_term_counting( true );

		try {
			foreach ( $state['pending'] as $key ) {
				if ( ! in_array( $key, $current, true ) ) {
					$state['pending'] = array_values( array_diff( $state['pending'], array( $key ) ) );
					continue;
				}

				$objects = $this->unassigned( $key, $left );

				foreach ( $objects as $item ) {
					// Written only where no language is: one somebody set since the list was read stays.
					if ( $this->assignments->set_if_none( $item, $main ) ) {
						++$done;
					}
				}

				$left -= count( $objects );

				if ( $left > 0 ) {
					$state['pending'] = array_values( array_diff( $state['pending'], array( $key ) ) );
				} else {
					break;
				}
			}//end foreach
		} finally {
			wp_defer_term_counting( false );
		}//end try

		$this->save_state( $state );

		if ( array() !== $state['pending'] ) {
			$this->schedule( true );
		}

		return $done;
	}

	/**
	 * Number of objects of translatable types that have no edition yet.
	 *
	 * @return int
	 */
	public function remaining(): int {
		$count = 0;

		foreach ( $this->types->keys() as $key ) {
			$count += count( $this->unassigned_ids( $key, PHP_INT_MAX ) );
		}

		return $count;
	}

	/**
	 * Types still being worked through.
	 *
	 * @return list<string>
	 */
	public function pending(): array {
		return $this->state()['pending'];
	}

	/**
	 * Objects of a type without an edition.
	 *
	 * @param string $key   `post:<type>` or `term:<taxonomy>`.
	 * @param int    $limit Maximum number.
	 * @return list<ContentObject>
	 */
	private function unassigned( string $key, int $limit ): array {
		$objects = array();
		$kind    = explode( ':', $key, 2 )[0];

		foreach ( $this->unassigned_ids( $key, $limit ) as $id ) {
			if ( ObjectRef::POST === $kind ) {
				$post = get_post( $id );
				if ( $post instanceof WP_Post ) {
					$objects[] = ContentObjects::from_post( $post );
				}
				continue;
			}

			$term = get_term( $id );
			if ( $term instanceof WP_Term ) {
				$objects[] = ContentObjects::from_term( $term );
			}
		}

		return $objects;
	}

	/**
	 * IDs of objects of a type without an edition, in ID order.
	 *
	 * @param string $key   `post:<type>` or `term:<taxonomy>`.
	 * @param int    $limit Maximum number.
	 * @return list<int>
	 */
	private function unassigned_ids( string $key, int $limit ): array {
		global $wpdb;

		list( $kind, $type ) = array_pad( explode( ':', $key, 2 ), 2, '' );
		$limit               = min( $limit, 1000000 );

		if ( ObjectRef::POST === $kind ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Background batch lookup of unassigned posts.
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM %i AS p WHERE p.post_type = %s AND p.post_status <> 'auto-draft' AND NOT EXISTS (SELECT 1 FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = p.ID AND tt.taxonomy = %s) ORDER BY p.ID LIMIT %d", $wpdb->posts, $type, $wpdb->term_relationships, $wpdb->term_taxonomy, EditionTerms::POST_TAXONOMY, $limit ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Background batch lookup of unassigned terms.
			$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT t.term_id FROM %i AS t WHERE t.taxonomy = %s AND NOT EXISTS (SELECT 1 FROM %i AS tr INNER JOIN %i AS et ON et.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = t.term_taxonomy_id AND et.taxonomy = %s) ORDER BY t.term_id LIMIT %d', $wpdb->term_taxonomy, $type, $wpdb->term_relationships, $wpdb->term_taxonomy, EditionTerms::TERM_TAXONOMY, $limit ) );
		}

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Whether the import from Polylang decides languages on the current site
	 * now: SiteChorus waits for it (Polylang is active with data nobody
	 * imported), or an import is working. The import places what Polylang
	 * knows, also the objects without a language there, and calls
	 * start_for_new_types() for the rest when it ends.
	 *
	 * Asked of the site's options each time, not of the answer remembered at
	 * boot: network activation queues the batches of every site in one
	 * request.
	 *
	 * @return bool
	 */
	private static function import_decides(): bool {
		return PolylangDetector::waits_now() || null !== ( new ImportService() )->running();
	}

	/**
	 * Schedule the next batch once. Waits for a later admin load when Action
	 * Scheduler is not ready on this site yet.
	 *
	 * @param bool $from_batch Whether a running batch schedules its successor.
	 */
	private function schedule( bool $from_batch = false ): void {
		if ( ! ScheduledEvents::action_scheduler_ready() || self::import_decides() ) {
			return;
		}

		if ( ! $from_batch && false !== as_next_scheduled_action( self::HOOK, array(), ScheduledEvents::ACTION_GROUP ) ) {
			return;
		}

		as_enqueue_async_action( self::HOOK, array(), ScheduledEvents::ACTION_GROUP, ! $from_batch );
	}

	/**
	 * Stored state.
	 *
	 * @return array{covered:list<string>,pending:list<string>}
	 */
	private function state(): array {
		$stored = get_option( self::STATE_OPTION, array() );
		$list   = static fn ( mixed $value ): array => is_array( $value ) ? array_values( array_filter( $value, 'is_string' ) ) : array();

		return array(
			'covered' => $list( is_array( $stored ) ? ( $stored['covered'] ?? null ) : null ),
			'pending' => $list( is_array( $stored ) ? ( $stored['pending'] ?? null ) : null ),
		);
	}

	/**
	 * Store the state, not autoloaded.
	 *
	 * @param array{covered:list<string>,pending:list<string>} $state State.
	 */
	private function save_state( array $state ): void {
		update_option( self::STATE_OPTION, $state, false );
	}
}
