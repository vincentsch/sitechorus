<?php
/**
 * Why automatic updates did not run, for "Needs attention".
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Jobs;

use SiteChorus\Admin\Labels;
use SiteChorus\Admin\Screens;
use SiteChorus\Admin\SettingsScreen;
use SiteChorus\Admin\SettingsSources;
use SiteChorus\Admin\TranslateRequest;
use SiteChorus\Content\ContentObject;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Sources\KeyedSource;
use SiteChorus\Sources\Registry;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Storage\RecordsTable;

/**
 * The option `sitechorus_auto_update_problems` (not autoloaded), the one
 * store of what kept the two automatic features from running, kept apart by
 * feature (`UPDATES`, `TRANSLATIONS`, the prefix of each entry's kind).
 *
 * Automatic updates: one entry per source and edition whose automatic
 * update could not start (`auto_update_blocked`: the source was not ready,
 * the credits were missing, or the run would have gone over the monthly
 * cap), and one per source whose automatic updates stopped
 * (`auto_update_stopped`). Automatic translations of new pages and posts:
 * one entry per source and edition whose automatic translation could not
 * start (`auto_translate_blocked`, for the same causes), and one per
 * edition whose automatic translation stopped (`auto_translate_stopped`).
 * Each becomes one "Needs attention" row with its sentence, one next step
 * and, for a blocked run, "Update them" or "Translate them" ("Update it"
 * and "Translate it" for one page), the Translate dialog with those pages.
 *
 * An entry that names posts stays until each of them is in order: it has a
 * version in the edition (for an update: one that needs no update), is left
 * untranslated there, or is gone (`open()`). A later run of its own feature
 * takes only the posts it covers out of it, and what stopped the others
 * then is no longer said, since it no longer holds (`settle()`). A stop
 * goes after seven days, like the rows of runs that failed, or when its
 * setting is turned on again. Turning the setting off drops the feature's
 * entries, also those that name posts. One feature never clears the
 * other's entries (`clear()`).
 *
 * Posts the queues try again by themselves are not stored here; the rows
 * read them from the queues once a second try failed (`waiting()`).
 *
 * The rows name and count only posts the reader may read (`readable()`);
 * what is stored keeps all of them.
 *
 * @phpstan-type Problem array{kind:string,cause:string,source:string,edition:string,posts:list<int>,sentence:string,details:array<string,mixed>,at:int}
 * @phpstan-import-type Attention from \SiteChorus\Content\SiteStatus
 */
final class AutoUpdateProblems {

	public const OPTION = 'sitechorus_auto_update_problems';

	/**
	 * The feature of automatic updates: the prefix of its kinds.
	 */
	public const UPDATES = 'auto_update';

	/**
	 * The feature of automatic translations of new pages and posts: the
	 * prefix of its kinds.
	 */
	public const TRANSLATIONS = 'auto_translate';

	public const KIND_BLOCKED = 'auto_update_blocked';
	public const KIND_STOPPED = 'auto_update_stopped';

	public const KIND_TRANSLATE_BLOCKED = 'auto_translate_blocked';
	public const KIND_TRANSLATE_STOPPED = 'auto_translate_stopped';

	public const CAUSE_NOT_READY = 'not_ready';
	public const CAUSE_CREDITS   = 'credits';
	public const CAUSE_CAP       = 'cap';
	public const CAUSE_OTHER     = 'other';
	public const CAUSE_STOPPED   = 'stopped';

	/**
	 * The source could not translate now, and the posts are tried again.
	 */
	public const CAUSE_WAITING = 'waiting';

	/**
	 * The source could not translate for a day, and nothing tries again.
	 */
	public const CAUSE_GAVE_UP = 'gave_up';

	/**
	 * What stopped the posts then no longer holds.
	 */
	public const CAUSE_EARLIER = 'earlier';

	/**
	 * Posts read at a time.
	 */
	private const BATCH = 1000;

	/**
	 * How long a stop is shown.
	 */
	private const LIFETIME = 7 * DAY_IN_SECONDS;

	/**
	 * Record that the automatic update of a source and edition did not
	 * start. A newer one of the pair replaces it, with its originals added.
	 *
	 * @param string              $source   Source ID.
	 * @param string              $edition  Edition.
	 * @param array               $posts    Originals whose translations stay outdated.
	 * @phpstan-param list<int> $posts
	 * @param string              $cause    `not_ready`, `credits`, `cap`, `gave_up`, `earlier` or `other`.
	 * @param string              $reason   The sentence after "… were not updated automatically.", empty for a cause with its own.
	 * @param array<string,mixed> $details  `purchase_url`, `cap`.
	 */
	public function blocked( string $source, string $edition, array $posts, string $cause, string $reason, array $details = array() ): void {
		$this->record_blocked( self::KIND_BLOCKED, $source, $edition, $posts, $cause, $reason, $details );
	}

	/**
	 * Record that the automatic translation of new pages and posts of a
	 * source and edition did not start. A newer one of the pair replaces
	 * it, with its posts added.
	 *
	 * @param string              $source   Source ID.
	 * @param string              $edition  Edition.
	 * @param array               $posts    New pages and posts that stay missing.
	 * @phpstan-param list<int> $posts
	 * @param string              $cause    `not_ready`, `credits`, `cap`, `gave_up`, `earlier` or `other`.
	 * @param string              $reason   The sentence after "… were not translated into English automatically.", empty for a cause with its own.
	 * @param array<string,mixed> $details  `purchase_url`, `cap`.
	 */
	public function translation_blocked( string $source, string $edition, array $posts, string $cause, string $reason, array $details = array() ): void {
		$this->record_blocked( self::KIND_TRANSLATE_BLOCKED, $source, $edition, $posts, $cause, $reason, $details );
	}

	/**
	 * Record a blocked run of either feature.
	 *
	 * @param string              $kind     `auto_update_blocked` or `auto_translate_blocked`.
	 * @param string              $source   Source ID.
	 * @param string              $edition  Edition.
	 * @param array               $posts    Posts the run was for.
	 * @phpstan-param list<int> $posts
	 * @param string              $cause    Cause.
	 * @param string              $reason   Sentence.
	 * @param array<string,mixed> $details  Details.
	 */
	private function record_blocked( string $kind, string $source, string $edition, array $posts, string $cause, string $reason, array $details ): void {
		if ( array() === $posts ) {
			return;
		}

		$this->change(
			static function ( array $problems ) use ( $kind, $source, $edition, $posts, $cause, $reason, $details ): array {
				$key = $kind . ':' . $source . ':' . $edition;

				$problems[ $key ] = array(
					'kind'     => $kind,
					'cause'    => $cause,
					'source'   => $source,
					'edition'  => $edition,
					'posts'    => array_values( array_unique( array_merge( $problems[ $key ]['posts'] ?? array(), $posts ) ) ),
					'sentence' => $reason,
					'details'  => $details,
					'at'       => time(),
				);

				return $problems;
			}
		);
	}

	/**
	 * Record that automatic updates of a source stopped.
	 *
	 * @param string $source   Source ID.
	 * @param string $sentence Why.
	 */
	public function stopped( string $source, string $sentence ): void {
		$this->record_stopped( self::KIND_STOPPED . ':' . $source, self::KIND_STOPPED, $source, '', $sentence );
	}

	/**
	 * Record that the automatic translation of an edition stopped, because
	 * the person it ran for may no longer start runs.
	 *
	 * @param string $edition  Edition.
	 * @param string $source   The source it used.
	 * @param string $sentence Why.
	 */
	public function translation_stopped( string $edition, string $source, string $sentence ): void {
		$this->record_stopped( self::KIND_TRANSLATE_STOPPED . ':' . $edition, self::KIND_TRANSLATE_STOPPED, $source, $edition, $sentence );
	}

	/**
	 * Record a stop of either feature.
	 *
	 * @param string $key      Key of the entry.
	 * @param string $kind     `auto_update_stopped` or `auto_translate_stopped`.
	 * @param string $source   Source ID.
	 * @param string $edition  Edition, empty for automatic updates.
	 * @param string $sentence Why.
	 */
	private function record_stopped( string $key, string $kind, string $source, string $edition, string $sentence ): void {
		$this->change(
			static function ( array $problems ) use ( $key, $kind, $source, $edition, $sentence ): array {
				$problems[ $key ] = array(
					'kind'     => $kind,
					'cause'    => self::CAUSE_STOPPED,
					'source'   => $source,
					'edition'  => $edition,
					'posts'    => array(),
					'sentence' => $sentence,
					'details'  => array(),
					'at'       => time(),
				);

				return $problems;
			}
		);
	}

	/**
	 * Replace the sentence of the stop notices that still say one sentence,
	 * so "Needs attention" no longer names a person whose personal data is
	 * erased.
	 *
	 * @param string $sentence    The sentence a notice must still say.
	 * @param string $replacement The new sentence.
	 * @return int Notices changed.
	 */
	public function reword_stopped( string $sentence, string $replacement ): int {
		$changed = 0;

		$this->change(
			static function ( array $problems ) use ( $sentence, $replacement, &$changed ): array {
				foreach ( $problems as $key => $problem ) {
					if ( in_array( $problem['kind'], array( self::KIND_STOPPED, self::KIND_TRANSLATE_STOPPED ), true ) && $sentence === $problem['sentence'] ) {
						$problems[ $key ]['sentence'] = $replacement;
						++$changed;
					}
				}

				return $problems;
			}
		);

		return $changed;
	}

	/**
	 * Forget problems of one feature, and only of that one: of automatic
	 * updates (`UPDATES`), every problem of a source, or of one of its
	 * editions (its blocked rows; a stop is per source); of automatic
	 * translations (`TRANSLATIONS`), every problem of an edition, with any
	 * source.
	 *
	 * @param string      $feature `auto_update` or `auto_translate`.
	 * @param string|null $source  Source ID, null for any.
	 * @param string|null $edition Edition, null for any.
	 */
	public function clear( string $feature, ?string $source = null, ?string $edition = null ): void {
		$this->change( static fn ( array $problems ): array => array_filter( $problems, static fn ( array $problem ): bool => ! self::concerns( $problem, $feature, $source, $edition ) ) );
	}

	/**
	 * What stopped a feature before no longer holds, because a run of it
	 * started or its setting was turned on or changed: stops go, and so do
	 * the posts the run covers. The posts left stay named, without the
	 * reason of then.
	 *
	 * @param string      $feature `auto_update` or `auto_translate`.
	 * @param string|null $source  Source ID, null for any.
	 * @param string|null $edition Edition, null for any.
	 * @param array       $posts   Posts the run covers.
	 * @phpstan-param list<int> $posts
	 */
	public function settle( string $feature, ?string $source, ?string $edition, array $posts = array() ): void {
		$this->change(
			static function ( array $problems ) use ( $feature, $source, $edition, $posts ): array {
				foreach ( $problems as $key => $problem ) {
					if ( ! self::concerns( $problem, $feature, $source, $edition ) ) {
						continue;
					}

					$left = array_values( array_diff( $problem['posts'], $posts ) );

					if ( array() === $left ) {
						unset( $problems[ $key ] );
						continue;
					}

					$problems[ $key ] = array(
						'cause'    => self::CAUSE_EARLIER,
						'posts'    => $left,
						'sentence' => '',
						'details'  => array(),
					) + $problem;
				}

				return $problems;
			}
		);
	}

	/**
	 * Take posts out of what is said about a source and edition, because
	 * they need no automatic run any more.
	 *
	 * @param string $feature `auto_update` or `auto_translate`.
	 * @param string $source  Source ID.
	 * @param string $edition Edition.
	 * @param array  $posts   Post IDs.
	 * @phpstan-param list<int> $posts
	 */
	public function forget( string $feature, string $source, string $edition, array $posts ): void {
		if ( array() === $posts ) {
			return;
		}

		$this->change(
			static function ( array $problems ) use ( $feature, $source, $edition, $posts ): array {
				foreach ( $problems as $key => $problem ) {
					if ( array() === $problem['posts'] || ! self::concerns( $problem, $feature, $source, $edition ) ) {
						continue;
					}

					$problems[ $key ]['posts'] = array_values( array_diff( $problem['posts'], $posts ) );

					if ( array() === $problems[ $key ]['posts'] ) {
						unset( $problems[ $key ] );
					}
				}

				return $problems;
			}
		);
	}

	/**
	 * Hourly upkeep: posts that are in order leave the entries, so one that
	 * was translated is not named again when its translation goes later.
	 */
	public function prune(): void {
		$this->change(
			static function ( array $problems ): array {
				foreach ( $problems as $key => $problem ) {
					if ( array() === $problem['posts'] ) {
						continue;
					}

					$problems[ $key ]['posts'] = array_keys( self::open( $problem ) );

					if ( array() === $problems[ $key ]['posts'] ) {
						unset( $problems[ $key ] );
					}
				}

				return $problems;
			}
		);
	}

	/**
	 * Whether a problem is one of a feature, of a source and an edition.
	 *
	 * @param array       $problem Problem.
	 * @phpstan-param Problem $problem
	 * @param string      $feature `auto_update` or `auto_translate`.
	 * @param string|null $source  Source ID, null for any.
	 * @param string|null $edition Edition, null for any.
	 * @return bool
	 */
	private static function concerns( array $problem, string $feature, ?string $source, ?string $edition ): bool {
		return self::feature( $problem['kind'] ) === $feature && ( null === $source || $source === $problem['source'] ) && ( null === $edition || $edition === $problem['edition'] );
	}

	/**
	 * The feature of a kind: `auto_translate` for the kinds of automatic
	 * translations, else `auto_update`.
	 *
	 * @param string $kind Kind.
	 * @return string
	 */
	private static function feature( string $kind ): string {
		return str_starts_with( $kind, self::TRANSLATIONS . '_' ) ? self::TRANSLATIONS : self::UPDATES;
	}

	/**
	 * The posts of a problem that are not in order yet, by ID, the oldest
	 * first. An automatic translation: the post is there, has no version in
	 * the edition (one in the trash does not count, unless it is an adapted
	 * one, which keeps its place), is not left untranslated there and is not
	 * one of its market pages, nor kept from being one. An automatic update:
	 * its translation still needs an update.
	 *
	 * A problem can name thousands of posts and every view of the Overview
	 * asks, so they are read in batches and never as whole posts.
	 *
	 * @param array $problem Problem.
	 * @phpstan-param Problem $problem
	 * @return array<int,array{type:string,status:string}>
	 */
	private static function open( array $problem ): array {
		$document = ( new EditionRegistry() )->document();
		$edition  = $document->find( $problem['edition'] );

		if ( null === $edition || array() === $problem['posts'] ) {
			return array();
		}

		$update    = self::UPDATES === self::feature( $problem['kind'] );
		$index     = new IndexTable();
		$records   = ( new RecordsTable() )->name();
		$kept      = $update ? array() : LeftUntranslated::kept_types()[ ObjectRef::POST ];
		$stand_ins = ! $update && MarketPages::uses_market_pages( $edition, $document ) ? MarketPages::stand_ins( $edition, $document, true ) : array();
		$types     = array() === $stand_ins ? null : MarketPages::types();
		$open      = array();

		foreach ( array_chunk( $problem['posts'], self::BATCH ) as $ids ) {
			$posts   = self::posts( $ids );
			$marks   = $update ? array() : self::marks( array_keys( $posts ), $edition->id );
			$members = array();

			foreach ( IndexTable::is_ready() ? $index->list_states( ObjectRef::POST, array_keys( $posts ), $records ) : array() as $member ) {
				$members[ $member['of'] ][] = $member;
			}

			foreach ( $posts as $id => $post ) {
				$version = null;
				$settled = in_array( $post['type'], $kept, true ) || isset( $marks[ $id ][ LeftUntranslated::META ] );

				if ( null !== $types ) {
					// A language with market pages shows the nearest published version, unless its type or a mark keeps the post out. One without an index row is in the main language.
					$settled = $settled || ! in_array( $post['type'], $types, true ) || isset( $marks[ $id ][ MarketPages::MARK ] )
						|| ( ! isset( $members[ $id ] ) && 'publish' === $post['status'] && in_array( $document->main()->id, $stand_ins, true ) );
				}

				foreach ( $members[ $id ] ?? array() as $member ) {
					$settled = $settled || ( $id === $member['id'] && GroupMeta::ROLE_MARKET_ONLY === $member['role'] ) || ( $member['published'] && in_array( $member['edition'], $stand_ins, true ) );

					if ( $edition->id === $member['edition'] && ( ! $member['trashed'] || GroupMeta::ROLE_ADAPTATION === $member['role'] ) ) {
						$version ??= $member;
					}
				}

				if ( $update ? null !== $version && $version['needs_update'] : null === $version && ! $settled ) {
					$open[ $id ] = $post;
				}
			}//end foreach
		}//end foreach

		return $open;
	}

	/**
	 * The type and status of posts that are there and not in the trash, in
	 * the order given.
	 *
	 * @param array $ids Post IDs.
	 * @phpstan-param list<int> $ids
	 * @return array<int,array{type:string,status:string}>
	 */
	private static function posts( array $ids ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Two columns of up to a batch of posts; the list holds one placeholder per post.
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT ID, post_type, post_status FROM %i WHERE post_status <> %s AND ID IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', $wpdb->posts, 'trash', ...$ids ), ARRAY_A );
		$found = array_fill_keys( $ids, null );

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$found[ (int) $row['ID'] ] = array(
				'type'   => (string) $row['post_type'],
				'status' => (string) $row['post_status'],
			);
		}

		return array_filter( $found );
	}

	/**
	 * Which of some posts are marked as left untranslated in a language, or
	 * as left out of its market pages: the meta keys by post ID.
	 *
	 * @param array  $ids     Post IDs.
	 * @phpstan-param list<int> $ids
	 * @param string $edition Edition.
	 * @return array<int,array<string,true>>
	 */
	private static function marks( array $ids, string $edition ): array {
		global $wpdb;

		if ( array() === $ids ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- SiteChorus's own meta keys of up to a batch of posts; the list holds one placeholder per post.
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT post_id, meta_key FROM %i WHERE meta_key IN (%s, %s) AND meta_value = %s AND post_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', $wpdb->postmeta, LeftUntranslated::META, MarketPages::MARK, $edition, ...$ids ), ARRAY_A );
		$marks = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$marks[ (int) $row['post_id'] ][ (string) $row['meta_key'] ] = true;
		}

		return $marks;
	}

	/**
	 * The posts among some that a person may read, with their types: rows,
	 * counts and links never tell of others. Whether a post that is not
	 * public may be read takes the whole post, so only as many of those are
	 * looked at as one run takes; the row names the next ones once these are
	 * in order.
	 *
	 * @param array<int,array{type:string,status:string}> $posts Posts by ID.
	 * @param Actor                                       $actor Who reads.
	 * @return array<int,string> Post types by ID.
	 */
	private static function readable( array $posts, Actor $actor ): array {
		$policy = new Policy();
		$hidden = array_slice( array_filter( $posts, static fn ( array $post ): bool => 'publish' !== $post['status'] ), 0, SelectionResolver::MAX_ITEMS, true );
		$types  = array();

		_prime_post_caches( array_keys( $hidden ), false, false );

		foreach ( $posts as $id => $post ) {
			if ( ( 'publish' === $post['status'] || isset( $hidden[ $id ] ) ) && $policy->can_read( $actor, new ContentObject( ObjectRef::post( $id ), $post['type'], '', $post['status'] ) ) ) {
				$types[ $id ] = $post['type'];
			}
		}

		return $types;
	}

	/**
	 * The stored problems: those that name posts, and the stops of the last
	 * seven days. A cap that was reached holds only for its month (UTC, as
	 * `SpendingCaps` counts it): after that, its posts are named without it.
	 *
	 * @return array<string,Problem>
	 */
	public function all(): array {
		wp_cache_delete( self::OPTION, 'options' );

		$stored   = get_option( self::OPTION, array() );
		$problems = array();
		$since    = time() - self::LIFETIME;

		foreach ( is_array( $stored ) ? $stored : array() as $key => $problem ) {
			if ( ! is_array( $problem ) || ! is_string( $problem['kind'] ?? null ) || ! is_string( $problem['source'] ?? null ) || ! is_int( $problem['at'] ?? null ) || ( $problem['at'] < $since && array() === ( $problem['posts'] ?? array() ) ) ) {
				continue;
			}

			if ( self::CAUSE_CAP === ( $problem['cause'] ?? null ) && gmdate( 'Y-m', $problem['at'] ) !== gmdate( 'Y-m' ) ) {
				$problem = array(
					'cause'   => self::CAUSE_EARLIER,
					'details' => array(),
				) + $problem;
			}

			$problems[ (string) $key ] = array(
				'kind'     => $problem['kind'],
				'cause'    => is_string( $problem['cause'] ?? null ) ? $problem['cause'] : self::CAUSE_OTHER,
				'source'   => $problem['source'],
				'edition'  => is_string( $problem['edition'] ?? null ) ? $problem['edition'] : '',
				'posts'    => array_values( array_map( 'intval', is_array( $problem['posts'] ?? null ) ? $problem['posts'] : array() ) ),
				'sentence' => is_string( $problem['sentence'] ?? null ) ? $problem['sentence'] : '',
				'details'  => is_array( $problem['details'] ?? null ) ? $problem['details'] : array(),
				'at'       => $problem['at'],
			);
		}//end foreach

		return $problems;
	}

	/**
	 * The problems as "Needs attention" rows: those of automatic updates
	 * first (stops, then blocked updates), then those of automatic
	 * translations (stops, then blocked translations), each newest first.
	 * What the queues try again by themselves is among the blocked ones.
	 * Blocked rows name and count only posts the reader may read; what is
	 * stored keeps the others for those who may.
	 *
	 * @param Actor $actor Who reads.
	 * @return list<Attention>
	 */
	public function rows( Actor $actor ): array {
		$problems = array_merge( array_values( $this->all() ), self::waiting() );
		$editions = new EditionRegistry();

		usort( $problems, static fn ( array $a, array $b ): int => array( self::UPDATES === self::feature( $b['kind'] ), self::CAUSE_STOPPED === $b['cause'], $b['at'] ) <=> array( self::UPDATES === self::feature( $a['kind'] ), self::CAUSE_STOPPED === $a['cause'], $a['at'] ) );

		$rows = array();

		foreach ( $problems as $problem ) {
			$row = match ( $problem['kind'] ) {
				self::KIND_STOPPED           => self::stopped_row( $problem ),
				self::KIND_TRANSLATE_STOPPED => self::translation_stopped_row( $problem, $editions ),
				self::KIND_TRANSLATE_BLOCKED => self::translation_blocked_row( $problem, $editions, $actor ),
				default                      => self::blocked_row( $problem, $editions, $actor ),
			};

			if ( null !== $row ) {
				$rows[] = $row;
			}
		}

		return $rows;
	}

	/**
	 * The posts the queues try again by themselves, as one problem per
	 * feature, source and edition. Only those first tried at least five
	 * minutes ago, so an outage that is over by the second try is never
	 * mentioned. Reads no queue whose feature is off.
	 *
	 * @return list<Problem>
	 */
	private static function waiting(): array {
		$waiting = array();
		$queues  = array();
		$since   = time() - RunPause::wait( 1 );

		if ( array() !== ( new SettingsStore() )->get()->auto_update_sources() ) {
			$queues[ self::KIND_BLOCKED ] = new AutoUpdateQueue();
		}

		if ( array() !== AutoTranslations::targets( ( new EditionRegistry() )->document() ) ) {
			$queues[ self::KIND_TRANSLATE_BLOCKED ] = AutoTranslations::queue_store();
		}

		foreach ( $queues as $kind => $queue ) {
			foreach ( $queue->all() as $source => $editions ) {
				foreach ( $editions as $edition => $queued ) {
					$tried = array_filter( $queued, static fn ( int|array $entry ): bool => is_array( $entry ) && AutoUpdateQueue::waits( $entry ) && $entry['since'] <= $since );

					if ( array() !== $tried ) {
						$waiting[] = array(
							'kind'     => $kind,
							'cause'    => self::CAUSE_WAITING,
							'source'   => $source,
							'edition'  => $edition,
							'posts'    => array_keys( $tried ),
							'sentence' => '',
							'details'  => array(),
							'at'       => min( array_column( $tried, 'since' ) ),
						);
					}
				}
			}
		}

		return $waiting;
	}

	/**
	 * Why a blocked run did not start: the stored sentence, or that of a
	 * cause with its own.
	 *
	 * @param array $problem Problem.
	 * @phpstan-param Problem $problem
	 * @return string
	 */
	private static function reason( array $problem ): string {
		return match ( $problem['cause'] ) {
			/* translators: %s: Source name, such as "UnSpar". */
			self::CAUSE_WAITING => sprintf( __( '%s cannot translate right now. SiteChorus tries again by itself.', 'sitechorus' ), AutoUpdates::source_name( $problem['source'] ) ),
			/* translators: %s: Source name, such as "UnSpar". */
			self::CAUSE_GAVE_UP => sprintf( __( '%s could not translate for a day, so SiteChorus stopped trying.', 'sitechorus' ), AutoUpdates::source_name( $problem['source'] ) ),
			self::CAUSE_CAP     => sprintf(
				/* translators: 1: The monthly cap, such as "50 credits", 2: Source name, such as "UnSpar". */
				__( 'The run would have gone over the monthly cap of %1$s for %2$s.', 'sitechorus' ),
				Labels::amount( (int) ( $problem['details']['cap'] ?? 0 ), ( new Registry() )->find( $problem['source'] )?->capabilities()->unit ?? 'credits' ),
				AutoUpdates::source_name( $problem['source'] )
			),
			default             => $problem['sentence'],
		};
	}

	/**
	 * The row of a blocked update: "3 pages in German were not updated
	 * automatically. The UnSpar connection ended because it was not used
	 * for 30 days." → "Connect again", with "Update them".
	 *
	 * @param array           $problem  Problem.
	 * @phpstan-param Problem $problem
	 * @param EditionRegistry $editions Editions.
	 * @param Actor           $actor    Who reads.
	 * @return Attention|null Null when the edition is gone or no translation the reader may know of needs an update.
	 */
	private static function blocked_row( array $problem, EditionRegistry $editions, Actor $actor ): ?array {
		$edition = $editions->find( $problem['edition'] );
		$types   = self::readable( self::open( $problem ), $actor );
		$posts   = array_keys( $types );

		if ( null === $edition || array() === $posts ) {
			return null;
		}

		$sentence = trim(
			sprintf(
				/* translators: 1: What was not updated, such as "3 pages", 2: Language name. */
				_n( '%1$s in %2$s was not updated automatically.', '%1$s in %2$s were not updated automatically.', count( $posts ), 'sitechorus' ),
				JobView::count_phrase( count( $posts ), 0, array_count_values( $types ) ),
				$edition->name
			) . ' ' . self::reason( $problem )
		);

		$label = 1 === count( $posts ) ? __( 'Update it', 'sitechorus' ) : __( 'Update them', 'sitechorus' );

		if ( count( $posts ) > SelectionResolver::MAX_ITEMS ) {
			/* translators: %s: The number of pages one run takes, such as "500". */
			$label = sprintf( __( 'Update the first %s', 'sitechorus' ), number_format_i18n( SelectionResolver::MAX_ITEMS ) );
		}

		return array(
			'kind'     => self::KIND_BLOCKED,
			'sentence' => $sentence,
			'object'   => null,
			'edition'  => $edition->id,
		) + self::blocked_actions( $problem, self::run_action( $label, $posts, $edition ) );
	}

	/**
	 * The row of a blocked automatic translation: "2 new posts were not
	 * translated into English automatically. Vincent's Team needs 9 more
	 * UnSpar credits." → "Buy credits", with "Translate them".
	 *
	 * @param array           $problem  Problem.
	 * @phpstan-param Problem $problem
	 * @param EditionRegistry $editions Editions.
	 * @param Actor           $actor    Who reads.
	 * @return Attention|null Null when the edition is gone or all its posts the reader may know of are in order.
	 */
	private static function translation_blocked_row( array $problem, EditionRegistry $editions, Actor $actor ): ?array {
		$edition = $editions->find( $problem['edition'] );
		$types   = self::readable( self::open( $problem ), $actor );
		$posts   = array_keys( $types );

		if ( null === $edition || array() === $posts ) {
			return null;
		}

		$sentence = trim(
			sprintf(
				/* translators: 1: What was not translated, such as "2 new posts", 2: Language name. */
				_n( '%1$s was not translated into %2$s automatically.', '%1$s were not translated into %2$s automatically.', count( $posts ), 'sitechorus' ),
				JobView::count_phrase( count( $posts ), 0, array_count_values( $types ), array(), true ),
				$edition->name
			) . ' ' . self::reason( $problem )
		);

		$label = 1 === count( $posts ) ? __( 'Translate it', 'sitechorus' ) : __( 'Translate them', 'sitechorus' );

		if ( count( $posts ) > SelectionResolver::MAX_ITEMS ) {
			/* translators: %s: The number of posts one run takes, such as "500". */
			$label = sprintf( __( 'Translate the first %s', 'sitechorus' ), number_format_i18n( SelectionResolver::MAX_ITEMS ) );
		}

		return array(
			'kind'     => self::KIND_TRANSLATE_BLOCKED,
			'sentence' => $sentence,
			'object'   => null,
			'edition'  => $edition->id,
		) + self::blocked_actions( $problem, self::run_action( $label, $posts, $edition ) );
	}

	/**
	 * The action that opens the Translate dialog with the posts of a blocked
	 * run, the oldest first and no more than one run takes. The row stays
	 * with the others.
	 *
	 * @param string  $label   Label.
	 * @param array   $posts   Posts.
	 * @phpstan-param list<int> $posts
	 * @param Edition $edition Edition.
	 * @return array{label:string,url:string,api:string|null}
	 */
	private static function run_action( string $label, array $posts, Edition $edition ): array {
		$request = TranslateRequest::objects( array_map( array( ObjectRef::class, 'post' ), array_slice( $posts, 0, SelectionResolver::MAX_ITEMS ) ), array( $edition->id ), 'overview' );

		return self::action( $label, $request->url(), 'POST /jobs/estimate' );
	}

	/**
	 * The actions of a blocked run: the next step of its cause, then the
	 * run itself ("Translate them"), or only the run where the cause leaves
	 * nothing else to do.
	 *
	 * @param array                                          $problem Problem.
	 * @phpstan-param Problem $problem
	 * @param array{label:string,url:string,api:string|null} $run  The action that opens the Translate dialog.
	 * @return array{action:array{label:string,url:string,api:string|null},secondary:array{label:string,url:string,api:string|null}|null}
	 */
	private static function blocked_actions( array $problem, array $run ): array {
		$only = in_array( $problem['cause'], array( self::CAUSE_WAITING, self::CAUSE_GAVE_UP, self::CAUSE_EARLIER ), true );

		return array(
			'action'    => $only ? $run : self::blocked_action( $problem ),
			'secondary' => $only ? null : $run,
		);
	}

	/**
	 * The row of an automatic translation that stopped: "Automatic
	 * translation into English stopped because Lena Hartmann can no longer
	 * start translation runs. Turn it on again on the language's page." →
	 * "Edit English".
	 *
	 * @param array           $problem  Problem.
	 * @phpstan-param Problem $problem
	 * @param EditionRegistry $editions Editions.
	 * @return Attention|null Null when the edition is gone.
	 */
	private static function translation_stopped_row( array $problem, EditionRegistry $editions ): ?array {
		$edition = $editions->find( $problem['edition'] );

		if ( null === $edition ) {
			return null;
		}

		return array(
			'kind'      => self::KIND_TRANSLATE_STOPPED,
			'sentence'  => trim( $problem['sentence'] . ' ' . __( 'Turn it on again on the language\'s page.', 'sitechorus' ) ),
			'object'    => null,
			'edition'   => $edition->id,
			'action'    => self::action(
				/* translators: %s: Language name. */
				sprintf( __( 'Edit %s', 'sitechorus' ), $edition->name ),
				Screens::url(
					Screens::LANGUAGES,
					array(
						'view'    => 'edit',
						'edition' => $edition->id,
					)
				),
				'PATCH /editions/' . $edition->id
			),
			'secondary' => null,
		);
	}

	/**
	 * The next step of a blocked run, by its cause: for a source that is
	 * not ready, the action of a source that takes a key ("Connect again"
	 * for UnSpar, "Add a DeepL key" or "Replace the DeepL key" for DeepL)
	 * or "Open Translation sources" for other sources; "Buy credits",
	 * "Change the cap", or "Open Translation sources".
	 *
	 * @param array $problem Problem.
	 * @phpstan-param Problem $problem
	 * @return array{label:string,url:string,api:string|null}
	 */
	private static function blocked_action( array $problem ): array {
		$source  = $problem['source'];
		$sources = SettingsScreen::url( array( 'tab' => SettingsSources::TAB ) );

		$keyed = self::CAUSE_NOT_READY === $problem['cause'] ? ( new Registry() )->find( $source ) : null;
		$keyed = $keyed instanceof KeyedSource ? $keyed->repair_action() : null;

		return match ( $problem['cause'] ) {
			self::CAUSE_NOT_READY => null !== $keyed
				? self::action( $keyed['label'], $sources, $keyed['api'] )
				: self::action( __( 'Open Translation sources', 'sitechorus' ), $sources, 'POST /sources/' . $source . '/test' ),
			self::CAUSE_CREDITS   => self::action( __( 'Buy credits', 'sitechorus' ), is_string( $problem['details']['purchase_url'] ?? null ) ? $problem['details']['purchase_url'] : AutoUpdates::purchase_page(), null ),
			self::CAUSE_CAP       => self::action( __( 'Change the cap', 'sitechorus' ), $sources, 'PATCH /sources/' . $source ),
			default               => self::action( __( 'Open Translation sources', 'sitechorus' ), $sources, 'GET /sources/' . $source ),
		};
	}

	/**
	 * The row of stopped automatic updates.
	 *
	 * @param array $problem Problem.
	 * @phpstan-param Problem $problem
	 * @return Attention
	 */
	private static function stopped_row( array $problem ): array {
		return array(
			'kind'      => self::KIND_STOPPED,
			'sentence'  => trim( $problem['sentence'] . ' ' . __( 'Turn them on again in Translation sources.', 'sitechorus' ) ),
			'object'    => null,
			'edition'   => null,
			'action'    => self::action( __( 'Open Translation sources', 'sitechorus' ), SettingsScreen::url( array( 'tab' => SettingsSources::TAB ) ), 'PATCH /sources/' . $problem['source'] ),
			'secondary' => null,
		);
	}

	/**
	 * An action.
	 *
	 * @param string      $label Label.
	 * @param string      $url   Address.
	 * @param string|null $api   Method and route.
	 * @return array{label:string,url:string,api:string|null}
	 */
	private static function action( string $label, string $url, ?string $api ): array {
		return array(
			'label' => $label,
			'url'   => $url,
			'api'   => $api,
		);
	}

	/**
	 * Change the stored problems under a lock, so two actions that end at
	 * once lose none. As with the queue, the change is made anyway when the
	 * lock does not come in time.
	 *
	 * @param callable $change Returns the new problems.
	 * @phpstan-param callable(array<string,Problem>):array<string,Problem> $change
	 */
	private function change( callable $change ): void {
		$lock   = new NamedLock( 'auto_problems', 5 );
		$locked = $lock->acquire( 'problems' );

		try {
			$before   = $this->all();
			$problems = $change( $before );

			if ( $problems === $before ) {
				return;
			}

			if ( array() === $problems ) {
				delete_option( self::OPTION );
			} else {
				update_option( self::OPTION, $problems, false );
			}
		} finally {
			if ( $locked ) {
				$lock->release( 'problems' );
			}
		}
	}
}
