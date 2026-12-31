<?php
/**
 * What the links in posts point to.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Editions\Edition;
use SiteChorus\Jobs\NamedLock;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Routing\OldSlugs;
use SiteChorus\Routing\PageRun;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Sync\BlockAttributeRules;
use SiteChorus\Sync\PostSegmenter;
use Throwable;
use WP_HTML_Tag_Processor;
use WP_Post;
use WP_Query;
use WP_Term;

/**
 * Keeps, for each post of a translated type, the addresses of this site
 * that its content, its excerpt and its translated custom fields hold, and
 * what each address shows, in the post meta `_sitechorus_links`:
 *
 * - `version` and the site's `home`: an index made on another site (an
 *   imported post) does not count and is made again;
 * - `links`: address => what it shows, `post:<id>@<edition>` or
 *   `term:<id>@<edition>` for a post, page, custom post type item or term
 *   archive, `""` for an address that shows none of them (the home listing
 *   posts, other archives, files), `"404"` for an address that answered
 *   404, and null while it waits to be resolved;
 * - `meta`: the addresses in each translated custom field.
 *
 * The addresses are the `href` of every `<a>` in the content and the
 * excerpt, the address attributes of blocks (`BlockAttributeRules::ADDRESSES`)
 * and translated custom fields that hold an address or HTML with links,
 * each made absolute and without its query string and fragment; where an
 * argument names the language (`/index.php/ratgeber/?edition=de`), it stays
 * as `edition`. An address belongs to this site when
 * `EditionUrls::split_at_home()` knows it.
 *
 * A save lists a post's addresses again (`refresh()`): addresses already
 * resolved keep their entry, new ones wait, and the post gets the mark
 * `_sitechorus_links_pending`. The Action Scheduler action
 * `sitechorus_index_links` resolves marked posts in the background, never
 * during a visitor's request: each address is served inside the request
 * (`Routing\PageRun`) as someone who may see hidden languages, a redirect
 * it reports (an old prefix or base) is followed once, and an old slug is
 * looked up in the address's language (`Routing\OldSlugs`). When a post is
 * published, posts with an address that answered 404 are marked again, so
 * a link to a page written later resolves once that page exists. When a
 * post is kept only in its own language from now on, or no longer, or one
 * of several posts with one slug is published, taken offline or deleted,
 * the addresses in market languages that may show another post since then
 * wait again, and the background work reads the stored indexes through for
 * them (`role_changed()`, `post_saved()`). A link to a page that moved
 * keeps following the page. After an update, the first batch marks every
 * post of a translated type that existed before (`start_backfill()`).
 *
 * The index never changes what is stored: `ContentLinks` maps the links
 * when a page is served.
 *
 * @phpstan-type StoredLinks array{version:int,home:string,links:array<string,string|null>,meta:array<string,list<string>>}
 * @phpstan-type Again array{slugs:list<string>|null,after:int,changes:int}
 */
final class LinkIndex {

	public const META         = '_sitechorus_links';
	public const PENDING_META = '_sitechorus_links_pending';
	public const HOOK         = 'sitechorus_index_links';
	public const STATE_OPTION = 'sitechorus_link_index';
	public const VERSION      = 1;
	public const BATCH_SIZE   = 25;

	/**
	 * Option of the addresses in market languages that may show another
	 * post than when they were read, autoloaded because every page that maps
	 * links asks for it (`again()`):
	 *
	 * - `slugs`: the slugs in those addresses, null for every address in a
	 *   market language;
	 * - `after`: the last post whose index was read again for them;
	 * - `changes`: how often `slugs` grew, so a batch notices a change made
	 *   while it ran.
	 *
	 * No option means that this site's indexes were made before SiteChorus
	 * kept it, when a page kept only in German (Austria) took its address in
	 * every market that shows Austria's pages.
	 */
	public const AGAIN_OPTION = 'sitechorus_link_index_again';

	/**
	 * What an address shows that answered 404.
	 */
	public const NOT_FOUND = '404';

	/**
	 * What an address of this site shows that is no post, page, custom post
	 * type item or term archive.
	 */
	public const NO_OBJECT = '';

	/**
	 * Stored indexes `read_again()` reads at once.
	 */
	private const READ_SIZE = 500;

	/**
	 * Most slugs `AGAIN_OPTION` names; with more, every address in a market
	 * language is read again.
	 */
	private const MOST_SLUGS = 50;

	/**
	 * Seconds a background batch works before it hands the rest to the next one.
	 */
	private const BATCH_SECONDS = 15.0;

	/**
	 * Statuses of posts that are never indexed.
	 */
	private const SKIPPED_STATUSES = array( 'auto-draft', 'inherit', 'trash' );

	/**
	 * State while the posts that existed before wait for the next batch to
	 * mark them.
	 */
	private const BACKFILL = 'backfill';

	/**
	 * State when nothing waits. Before SiteChorus kept `AGAIN_OPTION`, it
	 * was `done`.
	 */
	private const COMPLETE = 'complete';

	/**
	 * Translatable types.
	 *
	 * @var TranslatableTypes
	 */
	private TranslatableTypes $types;

	/**
	 * Create the index.
	 *
	 * @param TranslatableTypes|null $types Translatable types.
	 */
	public function __construct( ?TranslatableTypes $types = null ) {
		$this->types = $types ?? new TranslatableTypes();
	}

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( self::HOOK, array( self::class, 'run_scheduled_batch' ), 10, 0 );
		add_action( 'transition_post_status', array( self::class, 'status_changed' ), 10, 3 );
		add_action( 'wp_after_insert_post', array( self::class, 'post_saved' ), 20, 4 );
		add_action( 'deleted_post', array( self::class, 'post_deleted' ), 20, 2 );
		add_action( 'admin_init', array( self::class, 'check_on_admin' ), 20, 0 );
		add_action( ScheduledEvents::RUN_UPKEEP, array( self::class, 'upkeep' ), 10, 0 );
		add_action( 'update_option_home', array( self::class, 'home_changed' ), 10, 0 );
	}

	/**
	 * The site's address changed, for example from `http` to `https`: every
	 * index names the old one and counts as made on another site, so the
	 * background work lists and resolves the addresses of every post again.
	 */
	public static function home_changed(): void {
		( new self() )->start_backfill();
	}

	/**
	 * Action Scheduler callback.
	 */
	public static function run_scheduled_batch(): void {
		( new self() )->run_batch();
	}

	/**
	 * Admin page load: schedule the background work if something waits and
	 * nothing is scheduled (Action Scheduler was not ready earlier, or
	 * SiteChorus was updated).
	 */
	public static function check_on_admin(): void {
		if ( ! wp_doing_ajax() ) {
			self::upkeep();
		}
	}

	/**
	 * The same once an hour, for a site nobody logs in to.
	 */
	public static function upkeep(): void {
		// An older SiteChorus resolved addresses last, so the site was updated since, perhaps after going back to it for a while.
		if ( 'done' === get_option( self::STATE_OPTION ) && array() !== MarketPages::markets( EditionUrls::current()->document() ) ) {
			delete_option( self::AGAIN_OPTION );
		}

		if ( self::is_building() ) {
			( new self() )->schedule();
		}
	}

	/**
	 * A post became published: posts with an address that answered 404 are
	 * resolved again in the background.
	 *
	 * @param mixed $new_status New status.
	 * @param mixed $old_status Old status.
	 * @param mixed $post       Post.
	 */
	public static function status_changed( mixed $new_status, mixed $old_status, mixed $post ): void {
		if ( 'publish' !== $new_status || 'publish' === $old_status || ! $post instanceof WP_Post || ! ( new TranslatableTypes() )->is_post_type( $post->post_type ) ) {
			return;
		}

		( new self() )->retry_not_found();
	}

	/**
	 * `wp_after_insert_post`, once a new post has its language: a post that
	 * was published, went offline or into the trash, or took another slug
	 * while published. In a market language, its address may show another
	 * post since then: the one it gave way to, or the one that gave way to
	 * it.
	 *
	 * @param mixed $post_id Post ID.
	 * @param mixed $post    The post as it is.
	 * @param mixed $update  Whether it existed before.
	 * @param mixed $before  The post as it was, null for a new one.
	 */
	public static function post_saved( mixed $post_id, mixed $post, mixed $update, mixed $before = null ): void {
		unset( $post_id, $update );

		if ( ! $post instanceof WP_Post ) {
			return;
		}

		$was = $before instanceof WP_Post && 'publish' === $before->post_status;
		$is  = 'publish' === $post->post_status;

		if ( $is && ( ! $was || $before->post_name !== $post->post_name || (int) $before->post_parent !== (int) $post->post_parent ) ) {
			( new self() )->address_changed( $post );
		} elseif ( $was && ! $is ) {
			// By the slug it had: WordPress adds to it in the trash.
			( new self() )->address_changed( $before );
		}
	}

	/**
	 * A published post was deleted for good without a stay in the trash.
	 *
	 * @param mixed $post_id Post ID.
	 * @param mixed $post    The post as it was.
	 */
	public static function post_deleted( mixed $post_id, mixed $post = null ): void {
		unset( $post_id );

		if ( $post instanceof WP_Post && 'publish' === $post->post_status ) {
			( new self() )->address_changed( $post );
		}
	}

	/**
	 * Have the addresses in market languages with a post's slug read again
	 * (`read_slug_again()`), when another post has that slug, or had it
	 * before it went into the trash. Without one, nothing else can be shown
	 * there: one lookup by slug, and most posts need no more.
	 *
	 * @param WP_Post $post The post, with the slug it has or had.
	 */
	private function address_changed( WP_Post $post ): void {
		global $wpdb;

		if ( '' === $post->post_name || ! $this->types->is_post_type( $post->post_type ) || ! is_post_type_viewable( $post->post_type ) || array() === MarketPages::markets( EditionUrls::current()->document() ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Runs when a post is published or goes offline, never for a visitor; reads the slug's index.
		$other = $wpdb->get_var( $wpdb->prepare( 'SELECT ID FROM %i WHERE post_name IN ( %s, %s ) AND ID <> %d LIMIT 1', $wpdb->posts, $post->post_name, $post->post_name . '__trashed', $post->ID ) );

		if ( null !== $other ) {
			$this->read_slug_again( $post->post_name );
		}
	}

	/**
	 * Mark the posts with an address that answered 404, so the background
	 * work tries those addresses again.
	 *
	 * @return int Posts marked.
	 */
	public function retry_not_found(): int {
		global $wpdb;

		// The value as WordPress stores it inside the serialized index.
		$stored = sprintf( 's:%d:"%s";', strlen( self::NOT_FOUND ), self::NOT_FOUND );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Runs when a post is published, never for a visitor; finds the stored indexes that hold an address that answered 404.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT post_id FROM %i WHERE meta_key = %s AND meta_value LIKE %s', $wpdb->postmeta, self::META, '%' . $wpdb->esc_like( $stored ) . '%' ) );

		$marked = 0;

		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			if ( add_post_meta( (int) $id, self::PENDING_META, '1', true ) ) {
				++$marked;
			}
		}

		if ( $marked > 0 ) {
			$this->schedule();
		}

		return $marked;
	}

	/**
	 * A post is kept only in its own language from now on, or no longer. In
	 * a market that shows pages from its language, its address may show
	 * another post since then (`Markets\SamePath`).
	 *
	 * @param ObjectRef $ref The post.
	 */
	public function role_changed( ObjectRef $ref ): void {
		$post     = $ref->is_post() ? get_post( $ref->id ) : null;
		$edition  = $post instanceof WP_Post ? ( new ObjectEditions( null, $this->types ) )->of_post( $post ) : null;
		$document = EditionUrls::current()->document();
		$markets  = array_filter( MarketPages::markets( $document ), static fn ( Edition $market ): bool => in_array( $edition, MarketPages::stand_ins( $market, $document, false ), true ) );

		// A post that is not published has no address; publishing it is a change of its own (`post_saved()`).
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status || '' === $post->post_name || array() === $markets ) {
			return;
		}

		$this->read_slug_again( $post->post_name );
	}

	/**
	 * Have the addresses in market languages with a slug read again. Only
	 * the slug is noted here, however many posts link there: from now on the
	 * entries of these addresses do not count (`valid()`), so links lead
	 * where they say, until the background work has resolved them again
	 * (`read_again()`).
	 *
	 * @param string $slug Slug.
	 */
	private function read_slug_again( string $slug ): void {
		self::change_again(
			static function ( array $again ) use ( $slug ): array {
				$slugs = null === $again['slugs'] ? array() : array_values( array_unique( array( ...$again['slugs'], $slug ) ) );

				return array(
					'slugs'   => null === $again['slugs'] || count( $slugs ) > self::MOST_SLUGS ? null : $slugs,
					'after'   => 0,
					'changes' => $again['changes'] + 1,
				);
			}
		);
		$this->schedule();
	}

	/**
	 * Which addresses in market languages to read again: `AGAIN_OPTION`,
	 * with no slugs on a site without market languages.
	 *
	 * @param bool $now Whether to read it past the options cache, which in a long background process can be minutes old.
	 * @return Again
	 */
	private static function again( bool $now = false ): array {
		$none = array(
			'slugs'   => array(),
			'after'   => 0,
			'changes' => 0,
		);

		if ( array() === MarketPages::markets( EditionUrls::current()->document() ) ) {
			return $none;
		}

		if ( $now ) {
			foreach ( array( self::AGAIN_OPTION, 'notoptions', 'alloptions' ) as $key ) {
				wp_cache_delete( $key, 'options' );
			}
		}

		$stored = get_option( self::AGAIN_OPTION );

		if ( ! is_array( $stored ) ) {
			return array( 'slugs' => null ) + $none;
		}

		return array(
			'slugs'   => is_array( $stored['slugs'] ?? null ) ? array_values( array_filter( $stored['slugs'], 'is_string' ) ) : null,
			'after'   => (int) ( $stored['after'] ?? 0 ),
			'changes' => (int) ( $stored['changes'] ?? 0 ),
		);
	}

	/**
	 * Change which addresses are read again, under a lock, so a request and
	 * a batch that end at once lose nothing. The change is made anyway when
	 * the lock does not come in time.
	 *
	 * @param callable $change Returns what is stored from now on.
	 * @phpstan-param callable(Again):Again $change
	 * @return Again
	 */
	private static function change_again( callable $change ): array {
		$lock   = new NamedLock( 'link_index', 5 );
		$locked = $lock->acquire( 'again' );

		try {
			$again = $change( self::again( true ) );
			update_option( self::AGAIN_OPTION, $again, true );

			return $again;
		} finally {
			if ( $locked ) {
				$lock->release( 'again' );
			}
		}
	}

	/**
	 * Whether an address in a market language may show another post than
	 * when it was read: its path holds one of these slugs, alone or with
	 * what the permalinks add to it, however the link writes its letters.
	 *
	 * @param string     $address Absolute address of this site.
	 * @param array|null $slugs   Slugs, null for every address in a market language.
	 * @phpstan-param list<string>|null $slugs
	 * @return bool
	 */
	private static function is_read_again( string $address, ?array $slugs ): bool {
		$urls    = EditionUrls::current();
		$edition = $urls->served_in( $address );

		if ( null === $edition || ! MarketPages::uses_market_pages( $edition, $urls->document() ) ) {
			return false;
		}

		if ( null === $slugs ) {
			return true;
		}

		$path = implode( '/', array_map( static fn ( string $part ): string => sanitize_title_for_query( urldecode( $part ) ), explode( '/', (string) wp_parse_url( $address, PHP_URL_PATH ) ) ) );

		foreach ( $slugs as $slug ) {
			if ( str_contains( $path, $slug ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Resolve again what addresses in market languages show that may show
	 * another post since they were read (`AGAIN_OPTION`): the next posts
	 * whose index holds one, as many as one batch handles. Once the stored
	 * indexes are read through, every entry counts again.
	 *
	 * @param array<string,string> $memo  Addresses resolved in this batch.
	 * @param float                $start When the batch started.
	 * @return int Posts handled.
	 */
	private function read_again( array &$memo, float $start ): int {
		global $wpdb;

		$again = self::again( true );

		// The first time after an update, only the pages kept in one language can have addresses that show another post now.
		if ( 0 === $again['changes'] && null === $again['slugs'] ) {
			$again = self::change_again(
				static fn ( array $now ): array => 0 === $now['changes'] ? array(
					'slugs'   => self::kept_slugs(),
					'after'   => 0,
					'changes' => 1,
				) : $now
			);
		}

		if ( array() === $again['slugs'] ) {
			return 0;
		}

		// One process can run many batches: what it remembers may be older than the change of role.
		CurrentRequest::forget();

		if ( wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}

		$after = $again['after'];
		$done  = 0;
		$full  = false;

		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Background batch lookup.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT post_id, meta_value AS links FROM %i WHERE meta_key = %s AND post_id > %d ORDER BY post_id LIMIT %d', $wpdb->postmeta, self::META, $after, self::READ_SIZE ), ARRAY_A );
			$rows = is_array( $rows ) ? $rows : array();
			$read = count( $rows );

			foreach ( $rows as $row ) {
				$full = self::BATCH_SIZE === $done || ( $after > $again['after'] && microtime( true ) - $start > self::BATCH_SECONDS );

				if ( $full ) {
					break;
				}

				$after = (int) $row['post_id'];
				$index = self::valid( $row['links'] );

				if ( null === $index || ! in_array( null, $index['links'], true ) ) {
					continue;
				}

				$post = get_post( $after );

				if ( $post instanceof WP_Post && $this->indexes( $post ) ) {
					$this->index( $post, $memo );
				} else {
					// In the trash, where nothing is resolved: the addresses wait until it is restored.
					$this->store( $after, $index['links'], $index['meta'] );
				}

				++$done;
			}//end foreach
		} while ( ! $full && self::READ_SIZE === $read );

		self::change_again(
			static fn ( array $now ): array => match ( true ) {
				// Another change of role while this batch ran: from the start again.
				$now['changes'] !== $again['changes'] => $now,
				$full                                 => array( 'after' => $after ) + $now,
				default                               => array(
					'slugs' => array(),
					'after' => 0,
				) + $now,
			}
		);

		return $done;
	}

	/**
	 * The slugs of the published posts kept only in their own language, or
	 * null when there are more than `MOST_SLUGS`.
	 *
	 * @return list<string>|null
	 */
	private static function kept_slugs(): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Background work, once after an update.
		$slugs = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT p.post_name FROM %i AS ei INNER JOIN %i AS p ON p.ID = ei.object_id WHERE ei.object_type = 'post' AND ei.role = %s AND p.post_status = 'publish' AND p.post_name <> '' LIMIT %d", ( new IndexTable() )->name(), $wpdb->posts, GroupMeta::ROLE_MARKET_ONLY, self::MOST_SLUGS + 1 ) );

		return count( $slugs ) > self::MOST_SLUGS ? null : array_values( array_map( 'strval', $slugs ) );
	}

	/**
	 * List a saved post's addresses again. Addresses already resolved keep
	 * their entry; new ones wait, and the post is marked for the background
	 * work. Writes nothing when nothing changed.
	 *
	 * @param WP_Post $post Saved post.
	 */
	public function refresh( WP_Post $post ): void {
		if ( ! $this->indexes( $post ) ) {
			return;
		}

		$found  = $this->addresses( $post );
		$stored = self::read( (int) $post->ID );
		$links  = array();

		foreach ( $found['links'] as $address ) {
			$links[ $address ] = $stored['links'][ $address ] ?? null;
		}

		$this->store( (int) $post->ID, $links, $found['meta'] );
		$this->mark( (int) $post->ID, in_array( null, $links, true ) );
	}

	/**
	 * List a post's addresses again by ID, after a write of its translated
	 * custom fields alone.
	 *
	 * @param int $post_id Post ID.
	 */
	public function refresh_post( int $post_id ): void {
		$post = get_post( $post_id );

		if ( $post instanceof WP_Post ) {
			$this->refresh( $post );
		}
	}

	/**
	 * Give a new translation its original's entries: a copy's addresses are
	 * the original's, so they need no background work.
	 *
	 * @param int $original_id Original post ID.
	 * @param int $copy_id     The new translation's post ID.
	 */
	public function copy_entries( int $original_id, int $copy_id ): void {
		$original = self::read( $original_id );
		$copy     = get_post( $copy_id );

		if ( null === $original || ! $copy instanceof WP_Post || ! $this->indexes( $copy ) ) {
			return;
		}

		$found = $this->addresses( $copy );
		$own   = self::read( $copy_id );
		$links = array();

		foreach ( $found['links'] as $address ) {
			$links[ $address ] = $own['links'][ $address ] ?? $original['links'][ $address ] ?? null;
		}

		$this->store( $copy_id, $links, $found['meta'] );
		$this->mark( $copy_id, in_array( null, $links, true ) );
	}

	/**
	 * Have the next batch mark every post of a translated type for the
	 * background work, as after an update. The batch decides which types
	 * are translated, because it runs once every post type is registered:
	 * an update runs at `init`, and a network activation sets each site up
	 * with the types of the site it runs on.
	 */
	public function start_backfill(): void {
		update_option( self::STATE_OPTION, self::BACKFILL, false );
		$this->schedule();
	}

	/**
	 * Resolve one batch of marked posts. The first batch after an update
	 * marks the posts that existed before.
	 *
	 * @return int Posts handled.
	 */
	public function run_batch(): int {
		if ( self::waits_for_backfill() ) {
			$this->mark_existing();
			update_option( self::STATE_OPTION, 'pending', false );
		}

		$start = microtime( true );
		$memo  = array();
		$again = $this->read_again( $memo, $start );
		$ids   = self::pending( self::BATCH_SIZE + 1 );
		$run   = array_slice( $ids, 0, self::BATCH_SIZE );
		$done  = 0;

		foreach ( $run as $id ) {
			if ( $done > 0 && microtime( true ) - $start > self::BATCH_SECONDS ) {
				break;
			}

			$post = get_post( $id );

			if ( $post instanceof WP_Post && $this->indexes( $post ) ) {
				$this->index( $post, $memo );
			}

			delete_post_meta( $id, self::PENDING_META );
			++$done;
		}

		// More posts wait, or an update asked for the backfill while this
		// batch ran: the next batch goes on.
		if ( count( $ids ) > $done || self::waits_for_backfill() || array() !== self::again()['slugs'] ) {
			$this->schedule( true );

			return $again + $done;
		}

		// A post marked while this batch ran found the batch still running
		// and scheduled nothing, and so did a change of role. Both are looked
		// at again after the state says complete, so they either show here or set
		// the state back to pending after this look, for the next admin page
		// load.
		update_option( self::STATE_OPTION, self::COMPLETE, false );

		if ( array() !== self::pending( 1 ) || array() !== self::again( true )['slugs'] ) {
			update_option( self::STATE_OPTION, 'pending', false );
			$this->schedule( true );
		}

		return $again + $done;
	}

	/**
	 * Resolve every marked post now, as the background work would: for
	 * lab sites and tests that need the index complete.
	 *
	 * @return int Posts handled.
	 */
	public function run_to_end(): int {
		$done = 0;

		for ( $batch = 0; $batch < 1000; $batch++ ) {
			$handled = $this->run_batch();
			$done   += $handled;

			if ( array() === self::again()['slugs'] && ( 0 === $handled || array() === self::pending( 1 ) ) ) {
				break;
			}
		}

		return $done;
	}

	/**
	 * Whether the posts that existed before still wait for the first batch
	 * to mark them: until then nothing is known about their links, and
	 * `remaining()` cannot count them.
	 *
	 * @return bool
	 */
	public static function waits_for_backfill(): bool {
		return self::BACKFILL === get_option( self::STATE_OPTION );
	}

	/**
	 * Whether the background work has not finished: posts wait for it, or
	 * are not even marked for it, or addresses in market languages are read
	 * again after a change of role or an update.
	 *
	 * @return bool
	 */
	public static function is_building(): bool {
		return in_array( get_option( self::STATE_OPTION ), array( 'pending', self::BACKFILL ), true ) || array() !== self::again()['slugs'];
	}

	/**
	 * Number of posts that wait for the background work: none while the
	 * posts that existed before are not marked yet (`waits_for_backfill()`).
	 * While addresses are read again, every post whose index is not read
	 * through yet waits too.
	 *
	 * @return int
	 */
	public function remaining(): int {
		global $wpdb;

		$again = self::again();

		if ( array() === $again['slugs'] ) {
			return count( self::pending( PHP_INT_MAX ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Counts background work for a report asked for on purpose.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT post_id) FROM %i WHERE meta_key = %s OR ( meta_key = %s AND post_id > %d )', $wpdb->postmeta, self::PENDING_META, self::META, $again['after'] ) );
	}

	/**
	 * The stored index of a post, when it was made on this site with this
	 * version; null otherwise.
	 *
	 * @param int $post_id Post ID.
	 * @return StoredLinks|null
	 */
	public static function read( int $post_id ): ?array {
		return self::valid( get_post_meta( $post_id, self::META, true ) );
	}

	/**
	 * A stored index read back, when it was made on this site with this
	 * version; null otherwise. An address that may show another post since
	 * it was read waits (`role_changed()`).
	 *
	 * @param mixed $stored Stored value.
	 * @return StoredLinks|null
	 */
	public static function valid( mixed $stored ): ?array {
		$stored = maybe_unserialize( $stored );

		if ( ! is_array( $stored ) || self::VERSION !== ( $stored['version'] ?? null ) || self::home() !== ( $stored['home'] ?? null ) || ! is_array( $stored['links'] ?? null ) ) {
			return null;
		}

		$links = array();
		$again = self::again()['slugs'];

		foreach ( $stored['links'] as $address => $entry ) {
			if ( is_string( $address ) && ( null === $entry || is_string( $entry ) ) ) {
				$links[ $address ] = null !== $entry && array() !== $again && self::is_read_again( $address, $again ) ? null : $entry;
			}
		}

		$meta = array();

		foreach ( is_array( $stored['meta'] ?? null ) ? $stored['meta'] : array() as $key => $addresses ) {
			if ( is_string( $key ) && is_array( $addresses ) ) {
				$meta[ $key ] = array_values( array_filter( $addresses, 'is_string' ) );
			}
		}

		return array(
			'version' => self::VERSION,
			'home'    => self::home(),
			'links'   => $links,
			'meta'    => $meta,
		);
	}

	/**
	 * The object an entry names, with its edition: null for entries that
	 * name none (`""`, `"404"`, null).
	 *
	 * @param string|null $entry Entry.
	 * @return array{ref:ObjectRef,edition:string}|null
	 */
	public static function parse( ?string $entry ): ?array {
		if ( null === $entry || 1 !== preg_match( '/^(post|term):([1-9][0-9]*)@([a-z0-9]+(?:-[a-z0-9]+)*)$/', $entry, $match ) ) {
			return null;
		}

		return array(
			'ref'     => new ObjectRef( $match[1], (int) $match[2] ),
			'edition' => $match[3],
		);
	}

	/**
	 * The entry of an object in an edition.
	 *
	 * @param ObjectRef $ref     Object.
	 * @param string    $edition Edition ID.
	 * @return string
	 */
	public static function entry( ObjectRef $ref, string $edition ): string {
		return $ref->kind . ':' . $ref->id . '@' . $edition;
	}

	/**
	 * The index key of an address of this site: absolute, without query
	 * string and fragment, except an argument that names its language; null
	 * for addresses of other sites and for what is no address (fragments,
	 * `mailto:`, plain text).
	 *
	 * @param string $href Address as written.
	 * @return string|null
	 */
	public static function key_of( string $href ): ?string {
		$href = trim( html_entity_decode( $href, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );

		if ( '' === $href || str_starts_with( $href, '#' ) || str_starts_with( $href, '?' ) || 1 === preg_match( '/\s/', $href ) ) {
			return null;
		}

		$split = EditionUrls::current()->split_at_home( $href );

		if ( null === $split ) {
			return null;
		}

		// A plain address names its page in the query string (`/?p=8`, `/de/?cat=3`); without it, it would be the home, so it stays as written.
		if ( '' === trim( $split['path'], '/' ) && self::query_names_the_page( $split['tail'] ) ) {
			return null;
		}

		$absolute = self::absolute( $href );
		$address  = substr( $absolute, 0, strcspn( $absolute, '?#' ) );
		$named    = EditionUrls::current()->named_in_argument( $href );

		return null === $named ? $address : EditionUrls::with_arg( $address, $named->id );
	}

	/**
	 * Whether a query string names a page through WordPress's own query
	 * variables (`p`, `page_id`, `cat`, `s` and the others WordPress reads
	 * from addresses).
	 *
	 * @param string $tail The query string and fragment of an address.
	 * @return bool
	 */
	private static function query_names_the_page( string $tail ): bool {
		global $wp;

		$query = ltrim( substr( $tail, 0, strcspn( $tail, '#' ) ), '?' );

		if ( '' === $query ) {
			return false;
		}

		wp_parse_str( $query, $vars );

		$public = $wp instanceof \WP ? $wp->public_query_vars : array( 'p', 'page_id', 'cat', 'tag', 'name', 'pagename', 's', 'author', 'attachment_id', 'post_type', 'taxonomy', 'term' );

		return array() !== array_intersect( array_map( 'strval', array_keys( $vars ) ), $public );
	}

	/**
	 * The query string and fragment of an address as written, empty for none.
	 *
	 * @param string $href Address.
	 * @return string
	 */
	public static function tail_of( string $href ): string {
		$href = trim( $href );
		$cut  = strcspn( $href, '?#' );

		return substr( $href, $cut );
	}

	/**
	 * The addresses of this site a post holds: in its content, its excerpt
	 * and its translated custom fields (which are read as stored).
	 *
	 * @param WP_Post $post Post.
	 * @return array{links:list<string>,meta:array<string,list<string>>}
	 */
	public function addresses( WP_Post $post ): array {
		$links = array_merge(
			self::hrefs( (string) $post->post_content ),
			self::block_addresses( (string) $post->post_content ),
			self::hrefs( (string) $post->post_excerpt )
		);
		$meta  = array();

		foreach ( ( new PostSegmenter() )->meta_keys( $post ) as $key ) {
			$values = ContentLinks::stored( static fn (): mixed => get_post_meta( (int) $post->ID, $key, false ) );

			foreach ( is_array( $values ) ? $values : array() as $value ) {
				if ( ! is_string( $value ) ) {
					continue;
				}

				$whole = self::whole_address( $value );
				$found = null === $whole ? self::hrefs( $value ) : array( $whole );

				foreach ( $found as $address ) {
					$meta[ $key ][] = $address;
					$links[]        = $address;
				}
			}
		}

		return array(
			'links' => array_values( array_unique( $links ) ),
			'meta'  => array_map( static fn ( array $addresses ): array => array_values( array_unique( $addresses ) ), $meta ),
		);
	}

	/**
	 * The index key of a field value that is one address of this site and
	 * nothing else; null otherwise.
	 *
	 * @param string $value Field value.
	 * @return string|null
	 */
	public static function whole_address( string $value ): ?string {
		$value = trim( $value );

		return '' === $value || str_contains( $value, '<' ) ? null : self::key_of( $value );
	}

	/**
	 * The index keys of the links (`<a href>`) in HTML.
	 *
	 * @param string $html HTML.
	 * @return list<string>
	 */
	public static function hrefs( string $html ): array {
		if ( false === stripos( $html, '<a' ) ) {
			return array();
		}

		$found = array();
		$tags  = new WP_HTML_Tag_Processor( $html );

		while ( $tags->next_tag( array( 'tag_name' => 'A' ) ) ) {
			$href = $tags->get_attribute( 'href' );
			$key  = is_string( $href ) ? self::key_of( $href ) : null;

			if ( null !== $key ) {
				$found[] = $key;
			}
		}

		return $found;
	}

	/**
	 * The index keys of the addresses in blocks' attributes.
	 *
	 * @param string $content Post content.
	 * @return list<string>
	 */
	public static function block_addresses( string $content ): array {
		if ( ! str_contains( $content, '<!-- wp:' ) ) {
			return array();
		}

		$found = array();
		self::walk_blocks( parse_blocks( $content ), $found );

		return $found;
	}

	/**
	 * Collect the addresses in parsed blocks, at every depth.
	 *
	 * @param array<mixed> $blocks Parsed blocks.
	 * @param array        $found  Addresses found so far.
	 * @phpstan-param list<string> $found
	 */
	private static function walk_blocks( array $blocks, array &$found ): void {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}

			if ( is_array( $block['attrs'] ?? null ) ) {
				self::walk_attributes( $block['attrs'], $found );
			}

			if ( is_array( $block['innerBlocks'] ?? null ) ) {
				self::walk_blocks( $block['innerBlocks'], $found );
			}
		}
	}

	/**
	 * Collect the addresses in block attributes that hold addresses, at
	 * every depth.
	 *
	 * @param array<mixed> $attributes Attributes.
	 * @param array        $found      Addresses found so far.
	 * @phpstan-param list<string> $found
	 */
	private static function walk_attributes( array $attributes, array &$found ): void {
		foreach ( $attributes as $name => $value ) {
			if ( is_array( $value ) ) {
				self::walk_attributes( $value, $found );
				continue;
			}

			if ( is_string( $name ) && is_string( $value ) && BlockAttributeRules::holds_address( $name ) ) {
				$key = self::key_of( $value );

				if ( null !== $key ) {
					$found[] = $key;
				}
			}
		}
	}

	/**
	 * What an address shows, as a visitor who may see hidden languages
	 * would be served it: an entry for `links`.
	 *
	 * @param string $address Absolute address of this site.
	 * @return string
	 */
	public function resolve( string $address ): string {
		$answer = $this->serve( $address );

		if ( null === $answer ) {
			return self::NO_OBJECT;
		}

		if ( in_array( $answer['status'], array( 301, 302, 307, 308 ), true ) && '' !== $answer['location'] ) {
			// A redirect SiteChorus reports, such as for an old prefix or base, is followed once.
			$answer = $this->serve( $answer['location'] );

			if ( null === $answer || in_array( $answer['status'], array( 301, 302, 307, 308 ), true ) ) {
				return self::NO_OBJECT;
			}
		}

		return $answer['entry'];
	}

	/**
	 * Serve an address and read what it shows.
	 *
	 * @param string $address Address.
	 * @return array{status:int,location:string,entry:string}|null Null for addresses that are no page of this site.
	 */
	private function serve( string $address ): ?array {
		$edition = ( EditionUrls::current()->served_in( $address ) ?? EditionUrls::current()->document()->main() )->id;

		try {
			return PageRun::serve(
				$address,
				true,
				fn ( int $status, string $location, WP_Query $query ): array => array(
					'status'   => $status,
					'location' => $location,
					'entry'    => match ( true ) {
						PageRun::SERVED === $status => $this->shown( $query ),
						PageRun::NOT_FOUND === $status => $this->not_found( $query, $edition ),
						default => self::NO_OBJECT,
					},
				)
			);
		} catch ( Throwable $error ) {
			unset( $error );

			// Tried again when a post is published.
			return array(
				'status'   => PageRun::NOT_FOUND,
				'location' => '',
				'entry'    => self::NOT_FOUND,
			);
		}//end try
	}

	/**
	 * What a served page shows: its post or term, when it is a single post,
	 * page or custom post type item, a posts page or a term archive of a
	 * translated type, on its first page; else nothing to map.
	 *
	 * @param WP_Query $query Main query.
	 * @return string
	 */
	private function shown( WP_Query $query ): string {
		if ( $query->is_paged() || (int) $query->get( 'page' ) > 1 || $query->is_feed() || $query->is_embed() ) {
			return self::NO_OBJECT;
		}

		$queried = $query->get_queried_object();
		$objects = new ObjectEditions();

		if ( $queried instanceof WP_Post && ( $query->is_singular() || $query->is_posts_page ) && $this->types->is_post_type( $queried->post_type ) ) {
			$edition = $objects->of_post( $queried );

			return null === $edition ? self::NO_OBJECT : self::entry( ObjectRef::post( (int) $queried->ID ), $edition );
		}

		if ( $queried instanceof WP_Term && ( $query->is_category() || $query->is_tag() || $query->is_tax() ) && $this->types->is_taxonomy( $queried->taxonomy ) ) {
			$edition = $objects->of_term( $queried );

			return null === $edition ? self::NO_OBJECT : self::entry( ObjectRef::term( (int) $queried->term_id ), $edition );
		}

		return self::NO_OBJECT;
	}

	/**
	 * What an address that answered 404 shows: a post with that old slug in
	 * the address's language (`_wp_old_slug`, which WordPress redirects
	 * from), feeds and embeds nothing to map, anything else `"404"`.
	 *
	 * @param WP_Query $query   Main query.
	 * @param string   $edition The address's edition.
	 * @return string
	 */
	private function not_found( WP_Query $query, string $edition ): string {
		if ( $query->is_feed() || $query->is_embed() || $query->is_robots() || $query->is_favicon() || $query->is_trackback() ) {
			return self::NO_OBJECT;
		}

		$slug = (string) $query->get( 'name' );
		$type = $query->get( 'post_type' );
		$type = is_string( $type ) && '' !== $type ? $type : 'post';

		if ( '' === $slug || ! $this->types->is_post_type( $type ) ) {
			return self::NOT_FOUND;
		}

		$id = OldSlugs::post_with_old_slug( $slug, $type, $edition, (int) $query->get( 'year' ), (int) $query->get( 'monthnum' ), (int) $query->get( 'day' ) );

		return $id > 0 ? self::entry( ObjectRef::post( $id ), $edition ) : self::NOT_FOUND;
	}

	/**
	 * Resolve a marked post's addresses: those waiting and those that
	 * answered 404 when they were last tried.
	 *
	 * @param WP_Post              $post Post.
	 * @param array<string,string> $memo Addresses resolved in this batch.
	 */
	private function index( WP_Post $post, array &$memo ): void {
		$found  = $this->addresses( $post );
		$stored = self::read( (int) $post->ID );
		$links  = array();

		foreach ( $found['links'] as $address ) {
			$known = $stored['links'][ $address ] ?? null;

			if ( null === $known || self::NOT_FOUND === $known ) {
				$memo[ $address ] ??= $this->resolve( $address );
				$known              = $memo[ $address ];
			}

			$links[ $address ] = $known;
		}

		$this->store( (int) $post->ID, $links, $found['meta'] );
	}

	/**
	 * Store a post's index; a post without addresses has none.
	 *
	 * @param int                        $post_id Post ID.
	 * @param array<string,string|null>  $links   Address => entry.
	 * @param array<string,list<string>> $meta    Addresses by custom field.
	 */
	private function store( int $post_id, array $links, array $meta ): void {
		$current = get_post_meta( $post_id, self::META, true );

		if ( array() === $links ) {
			if ( '' !== $current ) {
				delete_post_meta( $post_id, self::META );
			}

			return;
		}

		ksort( $links );
		ksort( $meta );

		$index = array(
			'version' => self::VERSION,
			'home'    => self::home(),
			'links'   => $links,
			'meta'    => $meta,
		);

		if ( $current !== $index ) {
			update_post_meta( $post_id, self::META, wp_slash( $index ) );
		}
	}

	/**
	 * Mark a post for the background work, or take the mark away.
	 *
	 * @param int  $post_id Post ID.
	 * @param bool $waiting Whether addresses wait to be resolved.
	 */
	private function mark( int $post_id, bool $waiting ): void {
		if ( ! $waiting ) {
			if ( '' !== get_post_meta( $post_id, self::PENDING_META, true ) ) {
				delete_post_meta( $post_id, self::PENDING_META );
			}

			return;
		}

		if ( add_post_meta( $post_id, self::PENDING_META, '1', true ) ) {
			$this->schedule();
		}
	}

	/**
	 * Mark every post of a translated type that is not marked yet, with one
	 * query whatever the number of posts.
	 *
	 * @return int Posts marked.
	 */
	private function mark_existing(): int {
		global $wpdb;

		$types = $this->types->post_types();

		if ( array() === $types ) {
			return 0;
		}

		$type_placeholders   = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		$status_placeholders = implode( ', ', array_fill( 0, count( self::SKIPPED_STATUSES ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One-off marking of existing posts after an update; the placeholders are one %s per post type and status, all values are prepared. The mark is read only by the background work's own query, so cached meta without it does no harm.
		$marked = $wpdb->query( $wpdb->prepare( "INSERT INTO %i (post_id, meta_key, meta_value) SELECT p.ID, %s, '1' FROM %i AS p WHERE p.post_type IN ({$type_placeholders}) AND p.post_status NOT IN ({$status_placeholders}) AND NOT EXISTS ( SELECT 1 FROM ( SELECT post_id FROM %i WHERE meta_key = %s ) AS m WHERE m.post_id = p.ID )", ...array_merge( array( $wpdb->postmeta, self::PENDING_META, $wpdb->posts ), $types, self::SKIPPED_STATUSES, array( $wpdb->postmeta, self::PENDING_META ) ) ) );

		return max( 0, (int) $marked );
	}

	/**
	 * Whether a post is indexed: a post of a translated type that is not an
	 * automatic draft, a revision or in the trash.
	 *
	 * @param WP_Post $post Post.
	 * @return bool
	 */
	private function indexes( WP_Post $post ): bool {
		return ! in_array( $post->post_status, self::SKIPPED_STATUSES, true ) && $this->types->is_post_type( $post->post_type );
	}

	/**
	 * IDs of the marked posts, in ID order.
	 *
	 * @param int $limit Maximum number.
	 * @return list<int>
	 */
	private static function pending( int $limit ): array {
		global $wpdb;

		$limit = min( $limit, 1000000 );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Background batch lookup.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT post_id FROM %i WHERE meta_key = %s ORDER BY post_id LIMIT %d', $wpdb->postmeta, self::PENDING_META, $limit ) );

		return array_values( array_map( 'intval', is_array( $ids ) ? $ids : array() ) );
	}

	/**
	 * Schedule the next batch once. Waits for a later admin load when Action
	 * Scheduler is not ready on this site yet.
	 *
	 * @param bool $from_batch Whether a running batch schedules its successor.
	 */
	private function schedule( bool $from_batch = false ): void {
		// The backfill's state stays until its batch has marked the posts.
		if ( ! $from_batch && self::BACKFILL !== get_option( self::STATE_OPTION ) ) {
			update_option( self::STATE_OPTION, 'pending', false );
		}

		if ( ! ScheduledEvents::action_scheduler_ready() ) {
			return;
		}

		if ( ! $from_batch && false !== as_next_scheduled_action( self::HOOK, array(), ScheduledEvents::ACTION_GROUP ) ) {
			return;
		}

		as_enqueue_async_action( self::HOOK, array(), ScheduledEvents::ACTION_GROUP, ! $from_batch );
	}

	/**
	 * An address made absolute with the site's scheme and host.
	 *
	 * @param string $href Address of this site.
	 * @return string
	 */
	private static function absolute( string $href ): string {
		if ( 1 === preg_match( '#^[a-z][a-z0-9+.-]*://#i', $href ) ) {
			return $href;
		}

		$home   = self::home();
		$scheme = (string) wp_parse_url( $home, PHP_URL_SCHEME );
		$scheme = '' === $scheme ? 'http' : $scheme;

		if ( str_starts_with( $href, '//' ) ) {
			return $scheme . ':' . $href;
		}

		$host = (string) wp_parse_url( $home, PHP_URL_HOST );
		$port = wp_parse_url( $home, PHP_URL_PORT );

		return $scheme . '://' . $host . ( is_int( $port ) ? ':' . $port : '' ) . $href;
	}

	/**
	 * The site's home address an index belongs to.
	 *
	 * @return string
	 */
	private static function home(): string {
		return untrailingslashit( EditionUrls::current()->site_home() );
	}
}
