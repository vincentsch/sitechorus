<?php
/**
 * Cached word counts of posts.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

use SiteChorus\Content\ContentCatalog;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Media\MediaReferences;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\Segmenters\HtmlSegmenter;
use WP_Post;
use WP_Term;

/**
 * Each post of a translatable type caches the words in its translatable
 * parts in the post meta `_sitechorus_words` (`words` and the segmenter
 * `version`), and the images whose own texts its pages show in
 * `_sitechorus_images` (`Media\MediaReferences`), written when it is saved. Posts that existed before are
 * counted in the background in small batches through Action Scheduler.
 * Until a post is counted, `of()` and `parts_of()` count its parts on the
 * spot the way the background count will and store that count, so a
 * post's number never changes when the background count arrives, and no
 * post is segmented for its words twice. Totals over every post
 * (coverage) read the words of the raw fields of the posts not counted
 * yet (`quick_of()`), so no page segments a whole site at once.
 *
 * `of()` and `of_term()` are the one word count of an item everywhere: the
 * words a new translation of it sends, counted as the estimate counts them
 * (`Words::in()` on every part, the slug included). The cache holds the
 * parts without the slug, which tracking leaves out, so `of()` adds the
 * slug's words.
 */
final class WordCounts {

	public const META = '_sitechorus_words';

	/**
	 * Version of the segmenting the counts come from. Version 0 marks a count
	 * of the raw fields, for posts whose format cannot be read.
	 */
	public const VERSION = 1;

	public const HOOK         = 'sitechorus_count_words';
	public const STATE_OPTION = 'sitechorus_word_counts';
	public const BATCH_SIZE   = 50;

	/**
	 * The term segmenter, shared by every count of a request.
	 *
	 * @var TermSegmenter|null
	 */
	private static ?TermSegmenter $terms = null;

	/**
	 * Translatable types.
	 *
	 * @var TranslatableTypes
	 */
	private TranslatableTypes $types;

	/**
	 * Post segmenter.
	 *
	 * @var PostSegmenter
	 */
	private PostSegmenter $segmenter;

	/**
	 * Create the service.
	 *
	 * @param TranslatableTypes|null $types     Translatable types.
	 * @param PostSegmenter|null     $segmenter Post segmenter.
	 */
	public function __construct( ?TranslatableTypes $types = null, ?PostSegmenter $segmenter = null ) {
		$this->types     = $types ?? new TranslatableTypes();
		$this->segmenter = $segmenter ?? new PostSegmenter();
	}

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( self::HOOK, array( self::class, 'run_scheduled_batch' ), 10, 0 );
		add_action( 'admin_init', array( self::class, 'check_on_admin' ), 20, 0 );

		// A featured image changes without a save of the post (the block editor writes it after `save_post`), so its list follows the meta.
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( self::class, 'featured_image_changed' ), 10, 3 );
		}
	}

	/**
	 * List a post's images again when its featured image changes.
	 *
	 * @param mixed $meta_id  Meta ID(s).
	 * @param mixed $post_id  Post ID.
	 * @param mixed $meta_key Meta key.
	 */
	public static function featured_image_changed( mixed $meta_id, mixed $post_id, mixed $meta_key ): void {
		unset( $meta_id );

		if ( '_thumbnail_id' !== $meta_key || ! is_numeric( $post_id ) ) {
			return;
		}

		$post = get_post( (int) $post_id );

		if ( $post instanceof WP_Post && ( new TranslatableTypes() )->is_post_type( $post->post_type ) ) {
			MediaReferences::store( (int) $post->ID, MediaReferences::of_post( $post ) );
		}
	}

	/**
	 * Action Scheduler callback.
	 */
	public static function run_scheduled_batch(): void {
		( new self() )->run_batch();
	}

	/**
	 * Admin page load: schedule the backfill if it waits and nothing is scheduled.
	 */
	public static function check_on_admin(): void {
		if ( ! wp_doing_ajax() && self::is_building() ) {
			( new self() )->schedule();
		}
	}

	/**
	 * The words of a post as a new translation sends them: the words of its
	 * parts (`parts_of()`) plus its slug's.
	 *
	 * @param WP_Post $post Post.
	 * @return int
	 */
	public static function of( WP_Post $post ): int {
		return self::parts_of( $post ) + self::slug_words( (string) $post->post_name, (string) $post->post_type );
	}

	/**
	 * The words of a post's parts without its slug, as "Translate again"
	 * sends them: the cached count, or, before the background count reached
	 * the post, its parts counted now exactly as that count counts them,
	 * and stored as it stores them (`store()`), so the number does not
	 * change once it arrives and the next reader segments nothing. Only
	 * the count is written, not the post's images, which the background
	 * count and a save store.
	 *
	 * @param WP_Post $post Post.
	 * @return int
	 */
	public static function parts_of( WP_Post $post ): int {
		$stored = get_post_meta( $post->ID, self::META, true );

		if ( is_array( $stored ) && isset( $stored['words'] ) ) {
			return (int) $stored['words'];
		}

		try {
			$words   = Words::in_post( ( new PostSegmenter() )->segment( $post, false ) );
			$version = self::VERSION;
		} catch ( ServiceError $error ) {
			unset( $error );
			$words   = self::raw_words( $post );
			$version = 0;
		}

		self::store( $post->ID, $words, $version );

		return $words;
	}

	/**
	 * The words of a post for totals over many posts: the cached count, or,
	 * before the background count reached the post, the words of its raw
	 * fields, which need no segmenting; plus its slug's. Only coverage's
	 * totals read it, so a page never segments every post of a site.
	 *
	 * @param WP_Post $post Post.
	 * @return int
	 */
	public static function quick_of( WP_Post $post ): int {
		$stored = get_post_meta( $post->ID, self::META, true );

		return is_array( $stored ) && isset( $stored['words'] )
			? self::with_slug( (int) $stored['words'], (string) $post->post_name, (string) $post->post_type )
			: self::raw_of( $post );
	}

	/**
	 * The words of a post's raw fields plus its slug's, for a reader that
	 * already knows the post has no stored count, so no meta is read.
	 *
	 * @param WP_Post $post Post.
	 * @return int
	 */
	public static function raw_of( WP_Post $post ): int {
		return self::raw_words( $post ) + self::slug_words( (string) $post->post_name, (string) $post->post_type );
	}

	/**
	 * The words of a post's raw title, excerpt and content without its
	 * slug: the cheap stand-in for `parts_of()` where segmenting every
	 * post would take too long. It reads no custom field and no text in a
	 * block's attributes, such as an image's alternative text, and it
	 * counts text the parts leave out, such as code, so it can come out
	 * lower or higher than the parts' count. Nothing is stored.
	 *
	 * @param WP_Post $post Post.
	 * @return int
	 */
	public static function raw_parts_of( WP_Post $post ): int {
		return self::raw_words( $post );
	}

	/**
	 * The words of a post's raw title, excerpt and content, for a post
	 * whose format cannot be read.
	 *
	 * @param WP_Post $post Post.
	 * @return int
	 */
	private static function raw_words( WP_Post $post ): int {
		return ContentCatalog::count_words( $post->post_title . "\n" . $post->post_excerpt . "\n" . $post->post_content );
	}

	/**
	 * The words of a stored count plus the slug's, for readers that read
	 * the cache themselves.
	 *
	 * @param int    $parts     Cached words of the parts without the slug.
	 * @param string $slug      `post_name` as stored (URL-encoded).
	 * @param string $post_type Post type.
	 * @return int
	 */
	public static function with_slug( int $parts, string $slug, string $post_type ): int {
		return $parts + self::slug_words( $slug, $post_type );
	}

	/**
	 * The words of a slug as a new translation sends it: none for
	 * templates and template parts, whose slug is never translated, nor
	 * for a slug without words.
	 *
	 * @param string $slug      Slug as stored (URL-encoded).
	 * @param string $post_type Post type, empty for a term.
	 * @return int
	 */
	public static function slug_words( string $slug, string $post_type = '' ): int {
		$value = urldecode( $slug );

		if ( TranslatableTypes::has_fixed_slug( $post_type ) || ! HtmlSegmenter::has_words( $value ) || HtmlSegmenter::has_markers( $value ) ) {
			return 0;
		}

		return Words::in( $value );
	}

	/**
	 * The words of a term as a new translation sends them: its name, slug,
	 * description and the SEO plugin's term fields, as parts. Reads stored
	 * fields only.
	 *
	 * @param WP_Term $term Term.
	 * @return int
	 */
	public static function of_term( WP_Term $term ): int {
		self::$terms ??= new TermSegmenter();

		try {
			$words = 0;

			// Every part a new translation sends, the slug included (Words::in_post() leaves the slug out, as tracking does).
			foreach ( self::$terms->segment( $term, true )->segments() as $segment ) {
				$words += Words::in( $segment->text );
			}

			return $words;
		} catch ( ServiceError | \InvalidArgumentException $error ) {
			unset( $error );

			return ContentCatalog::count_words( $term->name . "\n" . $term->description ) + self::slug_words( $term->slug );
		}
	}

	/**
	 * Store the words of a segmented post.
	 *
	 * @param int $post_id Post ID.
	 * @param int $words   Words.
	 * @param int $version Segmenter version, 0 for a raw count.
	 */
	public static function store( int $post_id, int $words, int $version = self::VERSION ): void {
		update_post_meta(
			$post_id,
			self::META,
			array(
				'words'   => $words,
				'version' => $version,
			)
		);
	}

	/**
	 * Count and store the words of a post; a post whose format cannot be read
	 * gets the count of its raw fields.
	 *
	 * @param WP_Post            $post      Post.
	 * @param SegmentedPost|null $segmented The post already segmented without its slug, when known.
	 */
	public function count( WP_Post $post, ?SegmentedPost $segmented = null ): void {
		try {
			$segmented ??= $this->segmenter->segment( $post, false );
			self::store( $post->ID, Words::in_post( $segmented ) );
		} catch ( ServiceError $error ) {
			unset( $error );
			self::store( $post->ID, self::raw_words( $post ), 0 );
		}

		// The images whose own texts its pages show, which coverage counts per language.
		MediaReferences::store( (int) $post->ID, MediaReferences::of_post( $post ) );
	}

	/**
	 * Start the backfill.
	 */
	public function start_backfill(): void {
		update_option( self::STATE_OPTION, 'pending', false );
		$this->schedule();
	}

	/**
	 * Count one batch of posts without a count.
	 *
	 * @return int Posts counted.
	 */
	public function run_batch(): int {
		$ids = $this->uncounted( self::BATCH_SIZE + 1 );
		$run = array_slice( $ids, 0, self::BATCH_SIZE );

		foreach ( $run as $id ) {
			$post = get_post( $id );

			if ( $post instanceof WP_Post ) {
				$this->count( $post );
			}
		}

		if ( count( $ids ) > self::BATCH_SIZE ) {
			$this->schedule( true );
		} else {
			update_option( self::STATE_OPTION, 'done', false );
		}

		return count( $run );
	}

	/**
	 * Whether the background count of the posts that existed before has not
	 * finished.
	 *
	 * @return bool
	 */
	public static function is_building(): bool {
		return 'pending' === get_option( self::STATE_OPTION );
	}

	/**
	 * Number of posts still without a count.
	 *
	 * @return int
	 */
	public function remaining(): int {
		return count( $this->uncounted( PHP_INT_MAX ) );
	}

	/**
	 * IDs of posts of translatable types without a count or without their
	 * list of images, in ID order.
	 *
	 * @param int $limit Maximum number.
	 * @return list<int>
	 */
	private function uncounted( int $limit ): array {
		global $wpdb;

		$types = $this->types->post_types();

		if ( array() === $types ) {
			return array();
		}

		$placeholders = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		$limit        = min( $limit, 1000000 );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Background batch lookup; $placeholders is one %s per post type, all values are prepared.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM %i AS p WHERE p.post_type IN ({$placeholders}) AND p.post_status NOT IN ('auto-draft', 'inherit') AND (NOT EXISTS (SELECT 1 FROM %i AS m WHERE m.post_id = p.ID AND m.meta_key = %s) OR NOT EXISTS (SELECT 1 FROM %i AS i WHERE i.post_id = p.ID AND i.meta_key = %s)) ORDER BY p.ID LIMIT %d", $wpdb->posts, ...array_merge( $types, array( $wpdb->postmeta, self::META, $wpdb->postmeta, MediaReferences::META, $limit ) ) ) );

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Schedule the next batch once. Waits for a later admin load when Action
	 * Scheduler is not ready on this site yet.
	 *
	 * @param bool $from_batch Whether a running batch schedules its successor.
	 */
	private function schedule( bool $from_batch = false ): void {
		if ( ! ScheduledEvents::action_scheduler_ready() ) {
			return;
		}

		if ( ! $from_batch && false !== as_next_scheduled_action( self::HOOK, array(), ScheduledEvents::ACTION_GROUP ) ) {
			return;
		}

		as_enqueue_async_action( self::HOOK, array(), ScheduledEvents::ACTION_GROUP, ! $from_batch );
	}
}
