<?php
/**
 * Content left in its own language on purpose.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Admin\Labels;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionsStore;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Markets\MarketTerms;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Settings\Settings;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Storage\RecordsTable;
use SiteChorus\Support\ServiceError;
use WP_Post;
use WP_Term;

/**
 * An original (or unlinked object) without a version in a language is
 * `left_untranslated` there, not `missing`, when it is kept only in its
 * own language (`market_only`: the role of a post without versions, such
 * as a legal page that exists only in German (Austria); it holds in every
 * other language), it is marked for that
 * language (`item`: the meta `_sitechorus_left_untranslated` on the
 * original, one row per edition ID), its post type or taxonomy is kept in
 * its own language (`type`: the settings `untranslated_post_types` and
 * `untranslated_taxonomies`, and WooCommerce's products while only market
 * pages show them), or the language shows market pages and not
 * this one (`market`: a post, or the archive of a category, tag or other
 * term, that stays at its own address; `Markets\MarketReasons` says why).
 * Such items are not missing, add no words to
 * translate and are left out of "everything missing"; a run or copy that
 * names one still translates it, and creating its translation clears the
 * item's mark for that language and ends `market_only`
 * (`TranslationGroups`).
 */
final class LeftUntranslated {

	public const META = GroupMeta::LEFT_UNTRANSLATED;

	public const BY_MARKET_ONLY = GroupMeta::ROLE_MARKET_ONLY;
	public const BY_ITEM        = 'item';
	public const BY_TYPE        = 'type';
	public const BY_MARKET      = MarketPages::BY_MARKET;

	/**
	 * Every reason, the one that holds first.
	 */
	public const REASONS = array( self::BY_MARKET_ONLY, self::BY_ITEM, self::BY_TYPE, self::BY_MARKET );

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $registry;

	/**
	 * Member loader.
	 *
	 * @var Members
	 */
	private Members $members;

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Activity log.
	 *
	 * @var ActivityLog
	 */
	private ActivityLog $activity;

	/**
	 * Translatable types.
	 *
	 * @var TranslatableTypes
	 */
	private TranslatableTypes $types;

	/**
	 * Create the service.
	 *
	 * @param EditionRegistry|null   $registry Editions.
	 * @param Members|null           $members  Member loader.
	 * @param Policy|null            $policy   Permission policy.
	 * @param ActivityLog|null       $activity Activity log.
	 * @param TranslatableTypes|null $types    Translatable types.
	 */
	public function __construct( ?EditionRegistry $registry = null, ?Members $members = null, ?Policy $policy = null, ?ActivityLog $activity = null, ?TranslatableTypes $types = null ) {
		$this->registry = $registry ?? new EditionRegistry();
		$this->members  = $members ?? new Members( null, null, $this->registry );
		$this->policy   = $policy ?? new Policy();
		$this->activity = $activity ?? new ActivityLog();
		$this->types    = $types ?? new TranslatableTypes();
	}

	/**
	 * The editions an object is marked as left untranslated in.
	 *
	 * @param ObjectRef $ref Object.
	 * @return list<string>
	 */
	public static function editions( ObjectRef $ref ): array {
		$stored = get_metadata( $ref->kind, $ref->id, self::META, false );

		return array_values( array_unique( array_filter( is_array( $stored ) ? array_map( 'strval', $stored ) : array(), static fn ( string $id ): bool => '' !== $id ) ) );
	}

	/**
	 * The post types and taxonomies kept in their own language: those of the
	 * settings, and WooCommerce's products and their taxonomies chosen for
	 * market pages without being translated.
	 *
	 * @param Settings|null $settings Settings, null for the stored ones.
	 * @return array{post:list<string>,term:list<string>}
	 */
	public static function kept_types( ?Settings $settings = null ): array {
		$settings ??= ( new SettingsStore() )->get();
		$types      = new TranslatableTypes( null, $settings );

		return array(
			ObjectRef::POST => array_values( array_unique( array_merge( $settings->untranslated_post_types, $types->only_for_markets( ObjectRef::POST ) ) ) ),
			ObjectRef::TERM => array_values( array_unique( array_merge( $settings->untranslated_taxonomies, $types->only_for_markets( ObjectRef::TERM ) ) ) ),
		);
	}

	/**
	 * Why an object without a version in an edition is left untranslated
	 * there: `market_only`, `item`, `type`, `market`, or null when it is
	 * not (it is missing, or shown there as a market page). A post kept
	 * only in its own language says so first, as it is in no other
	 * language, whatever else is marked. A post or term a language shows
	 * as a market page is never left untranslated there, whatever its
	 * marks: visitors see it. Otherwise `item` and `type` come first, so an
	 * item someone marked keeps saying so; `market` applies in a language
	 * that shows market pages, to what it does not show
	 * (`Markets\MarketPages::standing()`, `Markets\MarketTerms::standing()`).
	 *
	 * @param ObjectRef     $ref      Object.
	 * @param string        $type     Its post type or taxonomy.
	 * @param string        $edition  Edition ID.
	 * @param Settings|null $settings Settings, null for the stored ones.
	 * @param array|null    $marked   Its marks when already read, null to read them.
	 * @phpstan-param list<string>|null $marked
	 * @return string|null
	 */
	public static function by( ObjectRef $ref, string $type, string $edition, ?Settings $settings = null, ?array $marked = null ): ?string {
		$own = self::by_item_or_type( $ref, $type, $edition, $settings, $marked );

		if ( null !== $own ) {
			return self::shown_by_market( $ref, $type, $edition, $settings ) ? null : $own;
		}

		return self::left_by_market( $ref, $type, $edition, $settings ) ? self::BY_MARKET : null;
	}

	/**
	 * The reasons of `by()` that belong to the item and its type:
	 * `market_only`, `item`, `type`, or null.
	 *
	 * @param ObjectRef     $ref      Object.
	 * @param string        $type     Its post type or taxonomy.
	 * @param string        $edition  Edition ID.
	 * @param Settings|null $settings Settings, null for the stored ones.
	 * @param array|null    $marked   Its marks when already read, null to read them.
	 * @phpstan-param list<string>|null $marked
	 * @return string|null
	 */
	public static function by_item_or_type( ObjectRef $ref, string $type, string $edition, ?Settings $settings = null, ?array $marked = null ): ?string {
		if ( GroupMeta::is_market_only( $ref ) ) {
			return self::BY_MARKET_ONLY;
		}

		if ( in_array( $edition, $marked ?? self::editions( $ref ), true ) ) {
			return self::BY_ITEM;
		}

		return in_array( $type, self::kept_types( $settings )[ $ref->kind ], true ) ? self::BY_TYPE : null;
	}

	/**
	 * Whether a market language leaves an object out: it shows market pages
	 * (with a language of its base language to show them from), and the
	 * object is not one of them. Reads only the editions document and the
	 * settings on sites without market pages.
	 *
	 * @param ObjectRef     $ref      Original or unlinked object.
	 * @param string        $type     Its post type or taxonomy.
	 * @param string        $edition  Language ID.
	 * @param Settings|null $settings Settings, null for the stored ones.
	 * @return bool
	 */
	private static function left_by_market( ObjectRef $ref, string $type, string $edition, ?Settings $settings ): bool {
		$document = EditionUrls::current()->document();
		$market   = $document->find( $edition );

		if ( null === $market || ! MarketPages::uses_market_pages( $market, $document ) || array() === MarketPages::stand_ins( $market, $document, true ) ) {
			return false;
		}

		if ( ! $ref->is_post() ) {
			$term = get_term( $ref->id );

			return ! $term instanceof WP_Term || MarketPages::BY_MARKET === ( new MarketTerms() )->standing( $term, $market, $document );
		}

		if ( ! in_array( $type, MarketPages::types( $settings ), true ) || in_array( $edition, MarketPages::marked( $ref->id ), true ) ) {
			return true;
		}

		$post = get_post( $ref->id );

		return $post instanceof WP_Post && MarketPages::BY_MARKET === ( new MarketPages() )->standing( $post, $market, $document, false );
	}

	/**
	 * Whether a language shows a post or a term's archive as a market page.
	 * Reads only the editions document and the settings on sites without
	 * market pages and for types that are not shown as market pages.
	 *
	 * @param ObjectRef     $ref      Original or unlinked object.
	 * @param string        $type     Its post type or taxonomy.
	 * @param string        $edition  Language ID.
	 * @param Settings|null $settings Settings, null for the stored ones.
	 * @return bool
	 */
	private static function shown_by_market( ObjectRef $ref, string $type, string $edition, ?Settings $settings ): bool {
		$document = EditionUrls::current()->document();
		$market   = $document->find( $edition );

		if ( null === $market || ! MarketPages::uses_market_pages( $market, $document ) || ! in_array( $type, $ref->is_post() ? MarketPages::types( $settings ) : MarketTerms::taxonomies(), true ) ) {
			return false;
		}

		$object = $ref->is_post() ? get_post( $ref->id ) : get_term( $ref->id );

		return TranslationState::STATUS_MARKET_PAGE === match ( true ) {
			$object instanceof WP_Post => ( new MarketPages() )->standing( $object, $market, $document ),
			$object instanceof WP_Term => ( new MarketTerms() )->standing( $object, $market, $document ),
			default => null,
		};
	}

	/**
	 * Every mark of one kind, in one query: edition IDs by object ID.
	 *
	 * @param string $kind `post` or `term`.
	 * @return array<int,list<string>>
	 */
	public static function marks( string $kind ): array {
		global $wpdb;

		$post = ObjectRef::POST === $kind;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One read of SiteChorus's own meta key, which is indexed.
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT %i AS id, meta_value AS edition FROM %i WHERE meta_key = %s', $post ? 'post_id' : 'term_id', $post ? $wpdb->postmeta : $wpdb->termmeta, self::META ), ARRAY_A );
		$marks = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$marks[ (int) $row['id'] ][] = (string) $row['edition'];
		}

		return $marks;
	}

	/**
	 * A language is deleted: its marks leave every post and term. Finds the
	 * objects by the mark, in pages of IDs, and deletes each one's mark
	 * through the metadata API, so caches stay right. Checks no rights and
	 * writes no Activity line: the delete checked the rights and writes its
	 * own line.
	 *
	 * @param string $edition Edition ID.
	 * @return int Number of posts and terms whose mark for the language was deleted.
	 */
	public static function forget_edition( string $edition ): int {
		global $wpdb;

		$page    = 500;
		$removed = 0;

		foreach ( array( ObjectRef::POST, ObjectRef::TERM ) as $kind ) {
			$column = ObjectRef::POST === $kind ? 'post_id' : 'term_id';
			$table  = ObjectRef::POST === $kind ? $wpdb->postmeta : $wpdb->termmeta;
			$after  = 0;
			$more   = true;

			while ( $more ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cleanup of a deleted language, in pages of IDs.
				$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT %i FROM %i WHERE meta_key = %s AND meta_value = %s AND %i > %d ORDER BY %i LIMIT %d', $column, $table, self::META, $edition, $column, $after, $column, $page ) ) );

				if ( array() === $ids ) {
					break;
				}

				foreach ( $ids as $id ) {
					if ( delete_metadata( $kind, $id, self::META, $edition ) ) {
						++$removed;
					}
				}

				$after = max( $ids );
				$more  = count( $ids ) === $page;
			}//end while
		}//end foreach

		return $removed;
	}

	/**
	 * The daily cleanup (`Privacy\Retention`): delete the marks of languages
	 * that are no longer in the editions document, which a delete that
	 * stopped halfway or a delete before it took the marks along left
	 * behind. Reads up to `$page` marks at a time, posts first, in the order
	 * of their objects, and starts no further page of a kind after the
	 * deadline; what is left goes the next day. Each mark goes through the
	 * metadata API, so caches stay right.
	 *
	 * Before each page it reads the languages from the database
	 * (`EditionsStore::load_stored()`), not from the option cache, which in
	 * a WP-Cron process can be minutes old: a language a person added
	 * while the cleanup runs keeps the marks editors set in it. A document
	 * that cannot be read deletes no mark.
	 *
	 * @param float $deadline `microtime( true )` after which no further page starts.
	 * @param int   $page     Most marks one page reads.
	 * @return int Marks deleted.
	 */
	public static function forget_other_editions( float $deadline, int $page ): int {
		global $wpdb;

		$store   = new EditionsStore();
		$removed = 0;

		foreach ( array( ObjectRef::POST, ObjectRef::TERM ) as $kind ) {
			$column = ObjectRef::POST === $kind ? 'post_id' : 'term_id';
			$table  = ObjectRef::POST === $kind ? $wpdb->postmeta : $wpdb->termmeta;
			$after  = array( 0, '' );

			do {
				$editions = $store->load_stored()?->ids() ?? array();

				if ( array() === $editions ) {
					return $removed;
				}

				$known = implode( ', ', array_fill( 0, count( $editions ), '%s' ) );

				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One placeholder per language, the values in one list.
				$sql = $wpdb->prepare( "SELECT DISTINCT %i AS id, meta_value AS edition FROM %i WHERE meta_key = %s AND meta_value NOT IN ($known) AND ( %i > %d OR ( %i = %d AND meta_value > %s ) ) ORDER BY id, edition LIMIT %d", array_merge( array( $column, $table, self::META ), $editions, array( $column, $after[0], $column, $after[0], $after[1], $page ) ) );

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Daily cleanup of SiteChorus's own meta key in pages; prepared above.
				$rows = $wpdb->get_results( (string) $sql, ARRAY_A );

				if ( ! is_array( $rows ) || array() === $rows ) {
					break;
				}

				foreach ( $rows as $row ) {
					$after = array( (int) $row['id'], (string) $row['edition'] );

					if ( delete_metadata( $kind, $after[0], self::META, $after[1] ) ) {
						++$removed;
					}
				}

				$found = count( $rows );
			} while ( $found === $page && microtime( true ) < $deadline );
		}//end foreach

		return $removed;
	}

	/**
	 * The prepared query that counts the posts and terms marked as left
	 * untranslated in a language, which `EditionService::deleted_with()`
	 * runs together with its other counts in one query.
	 *
	 * @param string $edition Edition ID.
	 * @return string SQL that answers one number.
	 */
	public static function marked_in_query( string $edition ): string {
		global $wpdb;

		return (string) $wpdb->prepare( 'SELECT ( SELECT COUNT(DISTINCT post_id) FROM %i WHERE meta_key = %s AND meta_value = %s ) + ( SELECT COUNT(DISTINCT term_id) FROM %i WHERE meta_key = %s AND meta_value = %s )', $wpdb->postmeta, self::META, $edition, $wpdb->termmeta, self::META, $edition );
	}

	/**
	 * Remove an object's mark for an edition, as when its translation there
	 * was created. Does nothing when it has none.
	 *
	 * @param ObjectRef $ref     Object.
	 * @param string    $edition Edition ID.
	 */
	public static function clear( ObjectRef $ref, string $edition ): void {
		if ( in_array( $edition, self::editions( $ref ), true ) ) {
			delete_metadata( $ref->kind, $ref->id, self::META, $edition );
		}
	}

	/**
	 * Give an object its mark for an edition back, as when the translation
	 * whose creation took it back went again. Does nothing when it has it.
	 *
	 * @param ObjectRef $ref     Object.
	 * @param string    $edition Edition ID.
	 */
	public static function restore( ObjectRef $ref, string $edition ): void {
		if ( ! in_array( $edition, self::editions( $ref ), true ) ) {
			add_metadata( $ref->kind, $ref->id, self::META, $edition );
		}
	}

	/**
	 * Leave an original untranslated in an edition on purpose (`left`
	 * true), or translate it after all (`left` false), as
	 * `POST /content/{kind}/{id}/leave-untranslated` does.
	 *
	 * @param Actor     $actor   Actor.
	 * @param ObjectRef $ref     The original, or an unlinked object.
	 * @param string    $edition Edition ID.
	 * @param bool      $left    Whether it stays untranslated there.
	 * @param bool      $dry_run Only report.
	 * @return array{action:string,dry_run:bool,changed:bool,object:array{kind:string,id:int},edition:string,left:bool,status:string,left_untranslated_by:string|null}
	 * @throws ServiceError When the object, the edition or the permission does not allow it.
	 */
	public function set( Actor $actor, ObjectRef $ref, string $edition, bool $left, bool $dry_run = false ): array {
		$item = $this->members->objects()->get( $ref );

		$this->policy->require_leave_untranslated( $actor, $ref );

		if ( ! $this->types->includes( $item ) ) {
			$refusal = ServiceError::refused(
				'sitechorus_type_not_translatable',
				__( 'This kind of content is not translated, so it is never missing in another language.', 'sitechorus' ),
				$ref->to_array() + array( 'type' => $item->type )
			);
			throw $refusal;
		}

		$target = $this->registry->find( $edition );
		$member = $this->members->of( $item );

		if ( null === $target || $target->id === $member->edition ) {
			$refusal = ServiceError::invalid(
				'sitechorus_invalid_parameter',
				__( 'Name another language than the original\'s own, by its ID.', 'sitechorus' ),
				array( 'params' => array( 'edition' => __( 'Use the ID of another language of the site.', 'sitechorus' ) ) )
			);
			throw $refusal;
		}

		if ( null !== $member->group && ! $member->is_original() ) {
			$refusal = ServiceError::refused(
				'sitechorus_not_an_original',
				__( 'This is a translation. Leave its original untranslated instead.', 'sitechorus' ),
				$ref->to_array() + array( 'source_id' => $member->source_id )
			);
			throw $refusal;
		}

		$existing = null;

		foreach ( $this->members->group_of( $member ) as $other ) {
			// A version in the trash does not count: the content list shows the original as missing there.
			if ( $other->edition === $target->id && ! TrashedVersions::in_trash( $other ) ) {
				$existing = $other;
			}
		}

		if ( $left && null !== $existing ) {
			$refusal = ServiceError::refused(
				'sitechorus_edition_taken',
				/* translators: %s: Language name. */
				sprintf( __( 'This already has a version in %s, so it is not missing there.', 'sitechorus' ), $target->name ),
				$ref->to_array() + array(
					'edition' => $target->id,
					'member'  => $existing->ref->to_array(),
				)
			);
			throw $refusal;
		}

		$marked  = in_array( $target->id, self::editions( $ref ), true );
		$changed = $left !== $marked;

		if ( ! $dry_run && $changed ) {
			if ( $left ) {
				add_metadata( $ref->kind, $ref->id, self::META, $target->id );
			} else {
				delete_metadata( $ref->kind, $ref->id, self::META, $target->id );
			}

			$this->activity->record(
				$actor,
				'left_untranslated',
				$left
					/* translators: 1: Post or term, such as "the page "Guides"", 2: Language name. */
					? sprintf( __( 'Left %1$s untranslated in %2$s.', 'sitechorus' ), Labels::object( $ref ), $target->name )
					/* translators: 1: Post or term, such as "the page "Guides"", 2: Language name. */
					: sprintf( __( 'Set %1$s to be translated into %2$s after all.', 'sitechorus' ), Labels::object( $ref ), $target->name ),
				$ref,
				$target->id,
				(string) $member->group,
				array( 'left' => $left )
			);
		}//end if

		// A page the language shows as a market page stays one, marked or not: visitors see it there.
		$shown = null === $existing && self::shown_by_market( $ref, $item->type, $target->id, null );
		$by    = null !== $existing || $shown ? null : self::by( $ref, $item->type, $target->id, null, $left ? array( $target->id ) : array() );

		return array(
			'action'               => 'leave_untranslated',
			'dry_run'              => $dry_run,
			'changed'              => $changed,
			'object'               => $ref->to_array(),
			'edition'              => $target->id,
			'left'                 => $left,
			'status'               => null !== $existing ? (string) TranslationState::status_of( $existing, ( new RecordsTable() )->for_targets( array( $existing->ref->id ) )[ $existing->ref->id ] ?? null ) : ( $shown ? TranslationState::STATUS_MARKET_PAGE : ( null === $by ? TranslationState::STATUS_MISSING : TranslationState::STATUS_LEFT_UNTRANSLATED ) ),
			'left_untranslated_by' => $by,
		);
	}
}
