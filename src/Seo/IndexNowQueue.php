<?php
/**
 * What waits to be sent to IndexNow.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo;

use SiteChorus\Jobs\NamedLock;

/**
 * The option `sitechorus_indexnow_queue` (not autoloaded):
 *
 * - `posts`: the IDs of new and changed pages and posts, without
 *   duplicates, oldest first;
 * - `launches`: the languages that went live, oldest first, each with the
 *   last object already sent: `{ "en": null }` before anything is sent,
 *   later `{ "en": "home" }`, `{ "en": "term:12" }` or `{ "en": "post:4231" }`.
 *   A launch goes through its home, then its terms by ID, then its posts
 *   by ID; a market language's goes on with the pages and then the term
 *   archives it shows from other languages (`market_post:4231`,
 *   `market_term:12`). A live market language that starts showing pages
 *   of another language waits at `market_post:0`: only those steps run
 *   (`add_market_steps()`).
 *
 * Every change, adding as well as taking, happens under the named lock
 * `indexnow`, so two saves at the same moment, or a save and the send,
 * never lose a page. Without the lock (another process holds it for too
 * long, or the database has no named locks) the change is written only
 * while the stored queue is still the one it was made from, and made again
 * from the new one otherwise (`change_without_lock()`): the queue is the
 * only record of what to send. When every one of those tries loses, the
 * change waits for the lock once more, longer; when that fails too, one
 * line in the site's error log names what was lost.
 *
 * @phpstan-type Queue array{posts:list<int>,launches:array<string,string|null>}
 */
final class IndexNowQueue {

	public const OPTION = 'sitechorus_indexnow_queue';

	/**
	 * Where the market steps of a launch start.
	 */
	public const MARKET_STEPS = 'market_post:0';

	/**
	 * How often a change without the lock is made again because another
	 * process changed the queue meanwhile.
	 */
	private const TRIES = 10;

	/**
	 * Posts a line of the error log names at most.
	 */
	private const NAMED = 10;

	/**
	 * Lock around the option's changes.
	 *
	 * @var NamedLock
	 */
	private NamedLock $lock;

	/**
	 * The same lock, waited for longer: the last chance of a change whose
	 * tries without the lock all lost.
	 *
	 * @var NamedLock
	 */
	private NamedLock $last_lock;

	/**
	 * Create the queue.
	 *
	 * @param NamedLock|null $lock      Lock around its changes, `indexnow` by default.
	 * @param NamedLock|null $last_lock The same lock with a longer wait, for a change whose tries without it lost.
	 */
	public function __construct( ?NamedLock $lock = null, ?NamedLock $last_lock = null ) {
		$this->lock      = $lock ?? new NamedLock( 'indexnow', 5 );
		$this->last_lock = $last_lock ?? new NamedLock( 'indexnow', 30 );
	}

	/**
	 * Everything queued, read from the database again, also when this
	 * process emptied the queue itself earlier (`IndexNowState::fresh()`).
	 *
	 * @return Queue
	 */
	public function all(): array {
		return self::stored( IndexNowState::fresh( self::OPTION ) );
	}

	/**
	 * Everything queued as this request knows it, through the options
	 * cache: for showing it (see `IndexNowState::shown()`).
	 *
	 * @return Queue
	 */
	public static function shown(): array {
		return self::stored( get_option( self::OPTION, array() ) );
	}

	/**
	 * Whether anything waits.
	 *
	 * @return bool
	 */
	public function has_work(): bool {
		return ! self::is_empty( $this->all() );
	}

	/**
	 * Queue a new or changed page or post, once.
	 *
	 * @param int $post_id Post ID.
	 */
	public function add_post( int $post_id ): void {
		$this->change(
			static function ( array $queue ) use ( $post_id ): array {
				if ( ! in_array( $post_id, $queue['posts'], true ) ) {
					$queue['posts'][] = $post_id;
				}

				return $queue;
			},
			sprintf( 'post %d was not queued', $post_id )
		);
	}

	/**
	 * Queue a language that went live. A launch that waits already keeps
	 * its place and how far it got; market steps that wait and have not
	 * started become the whole launch, which ends with them.
	 *
	 * @param string $edition Edition ID.
	 */
	public function add_launch( string $edition ): void {
		$this->change(
			static function ( array $queue ) use ( $edition ): array {
				if ( ! array_key_exists( $edition, $queue['launches'] ) || self::MARKET_STEPS === $queue['launches'][ $edition ] ) {
					$queue['launches'][ $edition ] = null;
				}

				return $queue;
			},
			sprintf( 'the launch of the language %s was not queued', $edition )
		);
	}

	/**
	 * Queue the market steps of a live market language: the pages and the
	 * term archives it shows from other languages, without its home, its
	 * own terms and its own posts, which went out with its launch. A
	 * launch of it that waits already keeps its place and how far it got.
	 *
	 * @param string $edition Edition ID.
	 */
	public function add_market_steps( string $edition ): void {
		$this->change(
			static function ( array $queue ) use ( $edition ): array {
				if ( ! array_key_exists( $edition, $queue['launches'] ) ) {
					$queue['launches'][ $edition ] = self::MARKET_STEPS;
				}

				return $queue;
			},
			sprintf( 'the market pages of the language %s were not queued', $edition )
		);
	}

	/**
	 * Take pages and posts out of the queue: those a run sends, and those
	 * it no longer may send. Pages queued meanwhile stay.
	 *
	 * @param array $posts Post IDs.
	 * @phpstan-param list<int> $posts
	 */
	public function take( array $posts ): void {
		if ( array() === $posts ) {
			return;
		}

		$this->change(
			static function ( array $queue ) use ( $posts ): array {
				$queue['posts'] = array_values( array_diff( $queue['posts'], $posts ) );

				return $queue;
			},
			sprintf( '%s stayed queued and may be sent again', self::posts_named( $posts ) )
		);
	}

	/**
	 * Queue pages and posts again that a run took but did not send, before
	 * those queued since, without duplicates.
	 *
	 * @param array $posts Post IDs.
	 * @phpstan-param list<int> $posts
	 */
	public function put_back( array $posts ): void {
		if ( array() === $posts ) {
			return;
		}

		$this->change(
			static function ( array $queue ) use ( $posts ): array {
				$queue['posts'] = array_values( array_unique( array_merge( $posts, $queue['posts'] ) ) );

				return $queue;
			},
			sprintf( '%s left the queue unsent', self::posts_named( $posts ) )
		);
	}

	/**
	 * Remember how far a launch got, or end it. A launch no longer queued
	 * (the setting was turned off meanwhile) stays out.
	 *
	 * @param string      $edition Edition ID.
	 * @param string|null $last    The last object sent, such as `post:4231`; null ends the launch.
	 */
	public function advance_launch( string $edition, ?string $last ): void {
		$this->change(
			static function ( array $queue ) use ( $edition, $last ): array {
				if ( null === $last ) {
					unset( $queue['launches'][ $edition ] );
				} elseif ( array_key_exists( $edition, $queue['launches'] ) ) {
					$queue['launches'][ $edition ] = $last;
				}

				return $queue;
			},
			null === $last
				? sprintf( 'the launch of the language %s stayed queued and may be sent again', $edition )
				: sprintf( 'the launch of the language %1$s did not keep its place (%2$s) and may send some addresses again', $edition, $last )
		);
	}

	/**
	 * Empty the queue.
	 */
	public function clear(): void {
		$this->change(
			static fn (): array => array(
				'posts'    => array(),
				'launches' => array(),
			),
			'what waited stayed queued'
		);
	}

	/**
	 * Change the stored queue under the lock. Without it, the change is
	 * made without the lock (`change_without_lock()`); when every try of
	 * that loses, it waits for the lock longer, and when that fails too, a
	 * line in the error log names what was lost.
	 *
	 * @param callable $change Returns the new queue.
	 * @phpstan-param callable(Queue):Queue $change
	 * @param string   $lost   What is lost when the change is never made, for the error log.
	 */
	private function change( callable $change, string $lost ): void {
		if ( $this->lock->acquire( 'queue' ) ) {
			$this->change_under( $this->lock, $change );
			return;
		}

		if ( $this->change_without_lock( $change ) ) {
			return;
		}

		if ( $this->last_lock->acquire( 'queue' ) ) {
			$this->change_under( $this->last_lock, $change );
			return;
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- The queue is the only record of what to send; the log names what it lost for the site owner.
		error_log( sprintf( 'SiteChorus could not change the IndexNow queue: on every try another process changed it at the same moment or held its lock, so %s.', $lost ) );
	}

	/**
	 * Change the stored queue under a lock taken, and give the lock back.
	 *
	 * @param NamedLock $lock   The lock, taken.
	 * @param callable  $change Returns the new queue.
	 * @phpstan-param callable(Queue):Queue $change
	 */
	private function change_under( NamedLock $lock, callable $change ): void {
		try {
			$queue = $change( $this->all() );

			if ( self::is_empty( $queue ) ) {
				delete_option( self::OPTION );
			} else {
				update_option( self::OPTION, $queue, false );
			}
		} finally {
			$lock->release( 'queue' );
		}
	}

	/**
	 * Change the stored queue without the lock, so that nothing another
	 * process writes at the same moment is lost: the new queue replaces
	 * exactly the one it was made from. When that one is no longer stored,
	 * the change is made again from the queue that is.
	 *
	 * @param callable $change Returns the new queue.
	 * @phpstan-param callable(Queue):Queue $change
	 * @return bool Whether the change is stored; false when every try lost.
	 */
	private function change_without_lock( callable $change ): bool {
		global $wpdb;

		$stored = false;

		for ( $try = 0; $try < self::TRIES && ! $stored; $try++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The row as it is now, not as a cache or an open transaction remembers it.
			$before = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s FOR UPDATE', $wpdb->options, self::OPTION ) );
			$queue  = $change( self::stored( is_string( $before ) ? maybe_unserialize( $before ) : null ) );
			$stored = self::replace( is_string( $before ) ? $before : null, self::is_empty( $queue ) ? null : (string) maybe_serialize( $queue ) );
		}

		IndexNowState::forget( self::OPTION );

		return $stored;
	}

	/**
	 * Replace the option's row, only while it still holds the value read.
	 *
	 * @param string|null $before Value read, null when there was no row.
	 * @param string|null $after  New value, null for no row.
	 * @return bool Whether the row holds the new value now.
	 */
	private static function replace( ?string $before, ?string $after ): bool {
		global $wpdb;

		if ( $before === $after ) {
			return true;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- update_option() cannot compare with the value read; IndexNowState::forget() drops the cached copy afterwards.
		// The stored value is compared byte for byte: by the column's collation, a queue would equal one that differs in case or accents.
		if ( null === $before ) {
			$replaced = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i ( option_name, option_value, autoload ) VALUES ( %s, %s, 'off' )", $wpdb->options, self::OPTION, $after ) );
		} elseif ( null === $after ) {
			$replaced = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND BINARY option_value = %s', $wpdb->options, self::OPTION, $before ) );
		} else {
			$replaced = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND BINARY option_value = %s', $wpdb->options, $after, self::OPTION, $before ) );
		}
		// phpcs:enable

		return 1 === $replaced;
	}

	/**
	 * Posts as a line of the error log names them: their IDs, the first
	 * few of many.
	 *
	 * @param array $posts Post IDs.
	 * @phpstan-param list<int> $posts
	 * @return string
	 */
	private static function posts_named( array $posts ): string {
		$named = implode( ', ', array_slice( $posts, 0, self::NAMED ) );

		if ( count( $posts ) > self::NAMED ) {
			return sprintf( 'posts %1$s and %2$d more', $named, count( $posts ) - self::NAMED );
		}

		return ( 1 === count( $posts ) ? 'post ' : 'posts ' ) . $named;
	}

	/**
	 * Whether nothing waits in a queue.
	 *
	 * @param array $queue Queue.
	 * @phpstan-param Queue $queue
	 * @return bool
	 */
	private static function is_empty( array $queue ): bool {
		return array() === $queue['posts'] && array() === $queue['launches'];
	}

	/**
	 * The queue as stored; malformed entries are left out.
	 *
	 * @param mixed $value Stored value.
	 * @return Queue
	 */
	private static function stored( mixed $value ): array {
		$value    = is_array( $value ) ? $value : array();
		$posts    = array();
		$launches = array();

		foreach ( is_array( $value['posts'] ?? null ) ? $value['posts'] : array() as $post_id ) {
			if ( is_numeric( $post_id ) && (int) $post_id > 0 ) {
				$posts[] = (int) $post_id;
			}
		}

		foreach ( is_array( $value['launches'] ?? null ) ? $value['launches'] : array() as $edition => $last ) {
			if ( '' !== (string) $edition ) {
				// `market_post:0` is where the market steps start; any other position names an object.
				$launches[ (string) $edition ] = is_string( $last ) && 1 === preg_match( '/^(home|(market_)?(term|post):[1-9][0-9]*|market_post:0)$/', $last ) ? $last : null;
			}
		}

		return array(
			'posts'    => array_values( array_unique( $posts ) ),
			'launches' => $launches,
		);
	}
}
