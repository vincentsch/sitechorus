<?php
/**
 * Keeps tracked translations in step with WordPress.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

use SiteChorus\Content\LinkIndex;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Seo\Integrations\SeoPlugins;
use SiteChorus\Support\ServiceError;
use WP_Post;

/**
 * Saving a post of a translatable type stores its word count and lists the
 * addresses its links lead to again (`Content\LinkIndex`). When
 * translations track it, it is segmented once and each of their states is
 * recomputed (skipped when its fingerprint did not change); when it is a
 * tracked translation, its own state is recomputed, which detects parts a
 * person edited or deleted. A post without translations only gets its word
 * count: no record is touched and no matcher runs. Permanently deleting a
 * translation removes its record. Nothing here runs on front-end reads.
 *
 * When the sync engine writes a translation itself, it records that
 * translation's new state on its own, so the save is not read as a hand
 * edit. Everything else still happens once the write is complete: the word
 * count, and the states of translations made from the written post (French
 * made from German becomes outdated when German is updated).
 *
 * SEO plugins save their fields as post meta, sometimes without saving the
 * post (Rank Math's editor sends them in a request of their own). When a
 * meta key the active SEO plugin declares (`SeoPlugin::tracked_meta_keys()`)
 * is added, changed or deleted, one recompute of that post is queued and
 * runs once the request has finished saving (`shutdown`), so it sees the
 * plugin's final values; a save of the post itself in the same request
 * covers it already.
 *
 * When a person's save of a published original (or of its SEO fields, or a
 * scheduled original publishing) leaves a translation of it outdated, the
 * public action `sitechorus_translation_outdated` fires with the
 * translation's post ID, the original's post ID and the edition: once per
 * translation whose state was recomputed because the original changed (it
 * just became outdated, or was outdated and its original changed again),
 * and for an outdated translation when its original is published. The sync
 * engine's own writes never fire it. Automatic updates listen to it.
 */
final class SyncHooks {

	/**
	 * Posts being written by the sync engine itself, which records the result on its own.
	 *
	 * @var array<int,int>
	 */
	private static array $writing = array();

	/**
	 * Posts the sync engine saved during its write, to follow up once it is complete.
	 *
	 * @var array<int,true>
	 */
	private static array $saved = array();

	/**
	 * Posts whose SEO fields changed outside a save of the post, to recompute once the request is done.
	 *
	 * @var array<int,true>
	 */
	private static array $seo_edits = array();

	/**
	 * Posts that became published in this request.
	 *
	 * @var array<int,true>
	 */
	private static array $published = array();

	/**
	 * The action fired when a person's change of a published original
	 * leaves a translation of it outdated.
	 */
	public const OUTDATED = 'sitechorus_translation_outdated';

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'transition_post_status', array( self::class, 'status_changed' ), 10, 3 );
		add_action( 'wp_insert_post', array( self::class, 'post_saved' ), 20, 2 );
		add_action( 'deleted_post', array( self::class, 'post_deleted' ), 10, 1 );
		add_action( 'added_post_meta', array( self::class, 'meta_changed' ), 10, 3 );
		add_action( 'updated_post_meta', array( self::class, 'meta_changed' ), 10, 3 );
		add_action( 'deleted_post_meta', array( self::class, 'meta_changed' ), 10, 3 );
		add_action( 'shutdown', array( self::class, 'follow_seo_edits' ), 10, 0 );
		add_action( ScheduledEvents::PRUNE_BASELINES, array( self::class, 'prune' ), 10, 0 );
		WordCounts::register_hooks();
	}

	/**
	 * Run a write of the sync engine to a post. Its own record is not
	 * recomputed on the save hook; the word count and the translations made
	 * from the post are brought up to date once the write is complete.
	 *
	 * @template T
	 * @param int          $post_id Post being written.
	 * @param callable():T $save    The save.
	 * @return T
	 */
	public static function without_tracking( int $post_id, callable $save ): mixed {
		self::$writing[ $post_id ] = ( self::$writing[ $post_id ] ?? 0 ) + 1;

		try {
			return $save();
		} finally {
			--self::$writing[ $post_id ];

			if ( self::$writing[ $post_id ] <= 0 ) {
				unset( self::$writing[ $post_id ] );

				if ( isset( self::$saved[ $post_id ] ) ) {
					unset( self::$saved[ $post_id ] );
					clean_post_cache( $post_id );
					$post = get_post( $post_id );

					if ( $post instanceof WP_Post ) {
						self::follow( $post, false );
					}
				}
			}
		}
	}

	/**
	 * Remember a post that becomes published, such as a scheduled post
	 * publishing, so its outdated translations are announced on its save.
	 *
	 * @param mixed $new_status New status.
	 * @param mixed $old_status Old status.
	 * @param mixed $post       Post.
	 */
	public static function status_changed( mixed $new_status, mixed $old_status, mixed $post ): void {
		if ( 'publish' === $new_status && 'publish' !== $old_status && $post instanceof WP_Post ) {
			self::$published[ (int) $post->ID ] = true;
		}
	}

	/**
	 * A post was saved.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post.
	 */
	public static function post_saved( int $post_id, WP_Post $post ): void {
		if ( wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) || in_array( $post->post_status, array( 'auto-draft', 'inherit' ), true ) ) {
			return;
		}

		if ( isset( self::$writing[ $post_id ] ) ) {
			self::$saved[ $post_id ] = true;
			return;
		}

		// The SEO plugin saved its fields before this hook; this recompute sees them.
		unset( self::$seo_edits[ $post_id ] );

		self::follow( $post, true );
	}

	/**
	 * Queue a recompute when one of the SEO plugin's fields of a post was
	 * added, changed or deleted.
	 *
	 * @param mixed $meta_id  Meta ID or IDs.
	 * @param mixed $post_id  Post ID.
	 * @param mixed $meta_key Meta key.
	 */
	public static function meta_changed( mixed $meta_id, mixed $post_id, mixed $meta_key ): void {
		unset( $meta_id );

		if ( ! is_numeric( $post_id ) || ! is_string( $meta_key ) ) {
			return;
		}

		$seo = SeoPlugins::active();

		if ( null === $seo || ! in_array( $meta_key, $seo->tracked_meta_keys(), true ) ) {
			return;
		}

		$post_id = (int) $post_id;

		if ( isset( self::$writing[ $post_id ] ) ) {
			// The sync engine's own write: translations made from the post follow once it is complete.
			self::$saved[ $post_id ] = true;
			return;
		}

		self::$seo_edits[ $post_id ] = true;
	}

	/**
	 * Recompute the posts whose SEO fields changed, once per post, after
	 * the request saved everything.
	 */
	public static function follow_seo_edits(): void {
		$posts           = array_keys( self::$seo_edits );
		self::$seo_edits = array();

		foreach ( $posts as $post_id ) {
			clean_post_cache( $post_id );
			$post = get_post( $post_id );

			if ( ! $post instanceof WP_Post || wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) || in_array( $post->post_status, array( 'auto-draft', 'inherit' ), true ) ) {
				continue;
			}

			self::follow( $post, true );
		}
	}

	/**
	 * Bring what depends on a saved post up to date: its word count, the
	 * translations made from it, and, for a save by a person, its own state.
	 *
	 * @param WP_Post $post Saved post.
	 * @param bool    $own  Whether to recompute the post's own record, which detects hand edits.
	 */
	private static function follow( WP_Post $post, bool $own ): void {
		$post_id = (int) $post->ID;

		if ( ! ( new TranslatableTypes() )->is_post_type( $post->post_type ) ) {
			return;
		}

		// The post's addresses are listed again; new ones are resolved in the background.
		( new LinkIndex() )->refresh( $post );

		$tracking = new Tracking();

		try {
			$snapshot = $tracking->snapshot( $post );
		} catch ( ServiceError $error ) {
			unset( $error );
			( new WordCounts() )->count( $post );
			return;
		}

		( new WordCounts() )->count( $post, $snapshot );

		$announce  = $own && 'publish' === $post->post_status;
		$published = isset( self::$published[ $post_id ] );
		unset( self::$published[ $post_id ] );

		foreach ( $tracking->records()->tracking( $post_id ) as $record ) {
			$state = self::refresh( $tracking, $record, $snapshot, false );

			if ( $announce && ( null === $state ? $published && $record->needs_update : $state->needs_update ) ) {
				/**
				 * A person's change of a published original left a translation of it outdated.
				 *
				 * @param int    $translation The translation's post ID.
				 * @param int    $original    The original's post ID.
				 * @param string $edition     The translation's edition.
				 */
				do_action( 'sitechorus_translation_outdated', $record->target_id, $post_id, $record->edition );
			}
		}

		$record = $own ? $tracking->records()->for_target( $post_id ) : null;

		if ( null !== $record ) {
			self::refresh( $tracking, $record, null, true );
		}
	}

	/**
	 * A post was deleted permanently: a record of it as a translation goes.
	 * (Translations tracking it were repointed when it left its group.)
	 *
	 * @param int $post_id Post ID.
	 */
	public static function post_deleted( int $post_id ): void {
		( new Tracking() )->forget( $post_id );
	}

	/**
	 * Daily cleanup of baselines retention no longer keeps.
	 */
	public static function prune(): void {
		$tracking = new Tracking();
		$tracking->baselines()->prune( $tracking->records()->name() );
	}

	/**
	 * Recompute one record, leaving it as it was when a post cannot be read.
	 *
	 * @param Tracking           $tracking Tracking.
	 * @param Record             $record   Record.
	 * @param SegmentedPost|null $source   The source already segmented.
	 * @param bool               $force    Compute even when the source looks unchanged.
	 * @return SyncState|null The new state, null when skipped or not readable.
	 */
	private static function refresh( Tracking $tracking, Record $record, ?SegmentedPost $source, bool $force ): ?SyncState {
		try {
			return $tracking->refresh( $record, $source, $force );
		} catch ( ServiceError $error ) {
			unset( $error );
			return null;
		}
	}
}
