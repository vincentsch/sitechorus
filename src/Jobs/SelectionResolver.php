<?php
/**
 * Turns a selection into source objects and editions.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Jobs;

use SiteChorus\Content\ContentCatalog;
use SiteChorus\Content\Counterparts;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Content\TranslationState;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Media\MediaCoverage;
use SiteChorus\Media\MediaParts;
use SiteChorus\Media\MediaReferences;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\JobItemsTable;
use SiteChorus\Storage\JobsTable;
use SiteChorus\Strings\Catalogue;
use SiteChorus\Strings\Scanner;
use SiteChorus\Support\ServiceError;
use WP_Post;
use WP_Term;

/**
 * Resolves a selection into deduplicated pairs of a source object (a post
 * or a term) and a target edition, so one object and edition is one item.
 *
 * - IDs are posts; `objects` name posts and terms; each is the source for
 *   each listed edition.
 * - Filters and `all` read the content list as the person sees it, and
 *   take the originals and unlinked posts and terms as sources (`all`:
 *   posts and the terms of translatable taxonomies). A filter leaves out
 *   posts whose original is not published (counted as `unpublished`)
 *   unless it says `include_unpublished`. A filter without a
 *   `post_type` leaves site parts out (templates, template parts, synced
 *   patterns and navigation menus, which are not counted as content), so
 *   "everything missing" is the content the counts name. Filters and `all`
 *   leave out the pairs whose original is left untranslated in that
 *   edition on purpose (`Content\LeftUntranslated`, a market's left-out
 *   pages included) and the pairs a market language shows as market pages
 *   (`Markets\MarketPages`), unless the filter asks for that status
 *   (`left_untranslated` or `market_page`); a post kept only in its own
 *   language is left out whatever the filter asks. IDs and objects take
 *   them all. A filter with a
 *   `status` or `conflicts` but no `edition` is applied to each target
 *   edition, so `{ status: "missing" }` into two editions is what is
 *   missing in each.
 * - `job_items_failed_of` takes exactly the failed pairs of that run, with
 *   their kind, leaving out those that are settled (`FailedItems`): a later
 *   run translated them since, they are in order now, or their original is
 *   gone or in the trash.
 * - `strings` takes texts of the string catalogue (kind `string`): by ID
 *   for each edition, or what a filter of the texts list shows; a filter
 *   without an edition is applied to each target edition, so
 *   `{ status: "untranslated" }` is what is untranslated in each.
 *
 * - `media` takes images (kind `media`): by attachment ID for each edition,
 *   or the images coverage counts that miss a text in a language
 *   (`Media\MediaCoverage`); `objects` may name images too.
 * - A run that translates again takes, through filters and `all`, only
 *   posts, and only the pairs that have a version in their language; listed
 *   `ids` and `objects` are taken as they are, and the planner skips what
 *   it cannot translate again.
 * - A run that translates posts (`ids`, `objects`, `filter` or `all`, with
 *   the operation `run` or translating again, and a source that translates image texts) also
 *   takes the images of its posts (`images_of()`): once per image and
 *   language, after the posts, only images with a text to fill in that
 *   language, and none a waiting or running item already translates.
 *   These images do not count toward a run's most items.
 *
 * Pairs come in stages: terms by their depth (parents before children),
 * then posts and images; within a stage, in the selection's order. The
 * runner starts no item while an item of an earlier stage is unfinished, so
 * the terms a post uses exist in the edition before the post is created.
 *
 * @phpstan-type Pair array{kind:string,id:int,edition:string,depth:int,post?:int}
 */
final class SelectionResolver {

	/**
	 * Most items one run may have.
	 */
	public const MAX_ITEMS = 500;

	/**
	 * Content listing.
	 *
	 * @var ContentCatalog
	 */
	private ContentCatalog $catalog;

	/**
	 * Jobs.
	 *
	 * @var JobsTable
	 */
	private JobsTable $jobs;

	/**
	 * Job items.
	 *
	 * @var JobItemsTable
	 */
	private JobItemsTable $items;

	/**
	 * Whether the selection being resolved leaves unpublished originals out.
	 *
	 * @var bool
	 */
	private bool $published_only = false;

	/**
	 * Unpublished originals the selection being resolved left out, by object key.
	 *
	 * @var array<string,true>
	 */
	private array $unpublished = array();

	/**
	 * Whether the selection being resolved translates again, so its filter
	 * takes only posts with a version in the target language.
	 *
	 * @var bool
	 */
	private bool $again = false;


	/**
	 * Create the resolver.
	 *
	 * @param ContentCatalog|null $catalog Content listing.
	 * @param JobsTable|null      $jobs    Jobs.
	 * @param JobItemsTable|null  $items   Job items.
	 */
	public function __construct( ?ContentCatalog $catalog = null, ?JobsTable $jobs = null, ?JobItemsTable $items = null ) {
		$this->catalog = $catalog ?? new ContentCatalog();
		$this->jobs    = $jobs ?? new JobsTable();
		$this->items   = $items ?? new JobItemsTable();
	}

	/**
	 * The pairs of a selection, in stage order.
	 *
	 * @param Actor     $actor     Who asks.
	 * @param Selection $selection Selection.
	 * @param array     $editions  Target editions (not for retries).
	 * @phpstan-param list<string> $editions
	 * @param bool      $images    Whether the images of the posts come along: a run that translates whole posts with a source that translates image texts.
	 * @param bool      $again     Whether the run translates again: filters and `all` then take only posts, and only the pairs that have a version in their language, counted toward the limit while they are read, so a large language is refused instead of cut short.
	 * @param bool      $automatic Whether SiteChorus starts the run by itself: images whose texts may have been paid for already then stay behind.
	 * @return array{pairs:list<Pair>,skipped_unsupported:int,unpublished:int}
	 * @throws ServiceError When the run to retry does not exist or the selection is too large.
	 */
	public function resolve( Actor $actor, Selection $selection, array $editions, bool $images = false, bool $again = false, bool $automatic = false ): array {
		$unsupported          = 0;
		$objects              = array();
		$left                 = array();
		$this->unpublished    = array();
		$this->published_only = Selection::FILTER === $selection->kind && ! $selection->include_unpublished;
		$this->again          = $again && ( Selection::FILTER === $selection->kind || Selection::ALL === $selection->kind );

		if ( Selection::FAILED_OF === $selection->kind ) {
			$job = $this->jobs->find( $selection->failed_of );

			if ( null === $job || Job::ESTIMATED === $job->status ) {
				$refusal = JobErrors::not_found( $selection->failed_of );
				throw $refusal;
			}

			$pairs   = array();
			$settled = ( new FailedItems( $this->items ) )->settled( $job->id );

			foreach ( $this->items->with_status( $job->id, JobItem::FAILED ) as $item ) {
				if ( isset( $settled[ $item->id ] ) ) {
					// A later run translated it since, or it is in order now.
					continue;
				}

				$object = $item->object();

				$pairs[ $object->key() . '|' . $item->edition ] = array(
					'kind'    => $object->kind,
					'id'      => $object->id,
					'edition' => $item->edition,
					'depth'   => self::depth( $object ),
				) + ( $item->is_media() ? array( 'post' => $item->media_post() ) : array() );
			}

			return array(
				'pairs'               => self::limited( self::staged( $this->without_busy_images( array_values( $pairs ) ) ) ),
				'skipped_unsupported' => 0,
				'unpublished'         => 0,
			);
		}//end if

		if ( $selection->is_strings() ) {
			return array(
				'pairs'               => self::limited( $this->string_pairs( $selection, $editions ) ),
				'skipped_unsupported' => 0,
				'unpublished'         => 0,
			);
		}

		if ( $selection->is_media() ) {
			return array(
				'pairs'               => self::limited( $this->without_busy_images( $this->media_pairs( $selection, $editions ) ) ),
				'skipped_unsupported' => 0,
				'unpublished'         => 0,
			);
		}

		if ( Selection::IDS === $selection->kind || Selection::OBJECTS === $selection->kind ) {
			$objects = $selection->refs();
		} else {
			$filter = Selection::FILTER === $selection->kind ? $selection->filter : array();

			if ( isset( $filter['modified_after'] ) ) {
				$filter['modified_after'] = gmdate( 'Y-m-d H:i:s', (int) rest_parse_date( $filter['modified_after'] ) );
			}

			// A filter that names no post type selects content, not site parts.
			$content_only = Selection::FILTER === $selection->kind && ! isset( $filter['post_type'] );

			// A status or decision filter without a language asks about each target language.
			if ( ! isset( $filter['edition'] ) && ( isset( $filter['status'] ) || isset( $filter['conflicts'] ) ) ) {
				$resolved = $this->per_edition( $actor, $filter, $editions, $content_only );

				return array( 'pairs' => $images ? $this->with_images( $resolved['pairs'] ) : $resolved['pairs'] ) + $resolved;
			}

			$objects = $this->sources( $actor, $filter, $editions, $unsupported, $content_only, $left );
		}//end if

		$unique = array();
		foreach ( $objects as $object ) {
			$unique[ $object->key() ] = $unique[ $object->key() ] ?? $object;
		}

		$pairs = array();
		foreach ( $unique as $object ) {
			$depth = self::depth( $object );

			foreach ( $editions as $edition ) {
				if ( isset( $left[ $object->key() . '|' . $edition ] ) ) {
					continue;
				}

				$pairs[] = array(
					'kind'    => $object->kind,
					'id'      => $object->id,
					'edition' => $edition,
					'depth'   => $depth,
				);
			}
		}

		$pairs = self::limited( self::staged( $this->without_busy_images( $pairs ) ) );

		return array(
			'pairs'               => $images ? $this->with_images( $pairs, $automatic ) : $pairs,
			'skipped_unsupported' => $unsupported,
			'unpublished'         => count( $this->unpublished ),
		);
	}

	/**
	 * Pairs with the images of their posts added after them (they do not
	 * count toward the most items of a run). An image named in the
	 * selection itself is not added again.
	 *
	 * @param array $pairs     Pairs, staged and within the limit.
	 * @phpstan-param list<Pair> $pairs
	 * @param bool  $automatic Whether SiteChorus starts the run by itself, which never sends again what may have been paid for.
	 * @return list<Pair>
	 */
	private function with_images( array $pairs, bool $automatic = false ): array {
		$named = array();

		foreach ( $pairs as $pair ) {
			if ( JobItem::KIND_MEDIA === $pair['kind'] ) {
				$named[ $pair['id'] . '|' . $pair['edition'] ] = true;
			}
		}

		$images = $this->images_of( array_values( array_filter( $pairs, static fn ( array $pair ): bool => ObjectRef::POST === $pair['kind'] ) ) );

		foreach ( $automatic ? array_unique( array_column( $images, 'edition' ) ) : array() as $edition ) {
			$ids = array_column( array_filter( $images, static fn ( array $image ): bool => $edition === $image['edition'] ), 'id' );

			foreach ( $this->items->maybe_paid( JobItem::KIND_MEDIA, $ids, $edition ) as $id ) {
				$named[ $id . '|' . $edition ] = true;
			}
		}

		foreach ( $images as $image ) {
			if ( ! isset( $named[ $image['id'] . '|' . $image['edition'] ] ) ) {
				$pairs[] = $image;
			}
		}

		return $pairs;
	}

	/**
	 * Pairs without the images no item would fill, by the rule for the
	 * images a run takes along: none in the main language, whose texts are
	 * the attachment's own, and none a waiting or running item already
	 * translates into that language, so an image selected on its own is
	 * never sent and paid for twice. Other pairs stay as they are.
	 *
	 * @param array $pairs Pairs.
	 * @phpstan-param list<Pair> $pairs
	 * @return list<Pair>
	 */
	private function without_busy_images( array $pairs ): array {
		$ids = array();

		foreach ( $pairs as $pair ) {
			if ( JobItem::KIND_MEDIA === $pair['kind'] ) {
				$ids[] = $pair['id'];
			}
		}

		if ( array() === $ids ) {
			return $pairs;
		}

		$busy     = $this->items->in_progress_for( JobItem::KIND_MEDIA, $ids );
		$document = ( new EditionRegistry() )->document();

		return array_values( array_filter( $pairs, static fn ( array $pair ): bool => JobItem::KIND_MEDIA !== $pair['kind'] || ( ! $document->is_main( $pair['edition'] ) && ! isset( $busy[ JobItem::KIND_MEDIA . ':' . $pair['id'] . '|' . $pair['edition'] ] ) ) ) );
	}

	/**
	 * The image pairs of post pairs: for each post and language, the images
	 * whose own texts its pages show (for a post with a translation there
	 * that is not in the trash, the images both show,
	 * `MediaReferences::shown_by()`), worked out fresh, as `MediaCoverage`
	 * counts them. Each image once per language, with the first post that shows
	 * it; only images with a text to fill in that language
	 * (`MediaParts::to_fill()`), and none a waiting or running item already
	 * translates.
	 *
	 * @param array $posts Post pairs.
	 * @phpstan-param list<Pair> $posts
	 * @return list<Pair>
	 */
	public function images_of( array $posts ): array {
		if ( array() === $posts ) {
			return array();
		}

		$refs = array();

		foreach ( $posts as $pair ) {
			$refs[ $pair['id'] ] = ObjectRef::post( $pair['id'] );
		}

		// Groups as stored now: the run may follow other work in this request, and its own work changes them, so nothing stays in the request's memory.
		Counterparts::forget();
		$groups = ( new Counterparts() )->of( array_values( $refs ) );
		Counterparts::forget();
		_prime_post_caches( array_keys( $refs ), false, true );

		$found = array();

		foreach ( $posts as $pair ) {
			$post = get_post( $pair['id'] );

			if ( ! $post instanceof WP_Post ) {
				continue;
			}

			$member = Counterparts::in_edition( $groups[ ObjectRef::post( $pair['id'] )->key() ] ?? array(), $pair['edition'] );

			if ( null !== $member && $member['id'] === $pair['id'] ) {
				// The post is itself in that language, so the run leaves it out, and its images with it (coverage counts them the same way).
				continue;
			}

			// A new translation takes the place of a translation in the trash (`TrashedVersions`) and shows every image of the original; an adapted version in the trash keeps its place.
			$translation = null === $member || ( 'trash' === $member['status'] && GroupMeta::ROLE_ADAPTATION !== $member['role'] ) ? null : get_post( $member['id'] );

			foreach ( MediaReferences::shown_by( $post, $translation instanceof WP_Post ? $translation : null ) as $image ) {
				$found[ $image . '|' . $pair['edition'] ] ??= array(
					'kind'    => JobItem::KIND_MEDIA,
					'id'      => $image,
					'edition' => $pair['edition'],
					'depth'   => 0,
					'post'    => $pair['id'],
				);
			}
		}//end foreach

		if ( array() === $found ) {
			return array();
		}

		$ids  = array_values( array_unique( array_column( $found, 'id' ) ) );
		$busy = $this->items->in_progress_for( JobItem::KIND_MEDIA, $ids );
		_prime_post_caches( $ids, false, true );

		$pairs = array();

		foreach ( $found as $pair ) {
			$attachment = get_post( $pair['id'] );

			if ( isset( $busy[ JobItem::KIND_MEDIA . ':' . $pair['id'] . '|' . $pair['edition'] ] ) || ! $attachment instanceof WP_Post || array() === MediaParts::to_fill( $attachment, $pair['edition'] ) ) {
				continue;
			}

			$pairs[] = $pair;
		}

		return $pairs;
	}

	/**
	 * The pairs of a media selection: each image by ID for each edition, or
	 * the images coverage counts that miss a text in each edition (in the
	 * filter's own edition when it names one).
	 *
	 * @param Selection $selection Media selection.
	 * @param array     $editions  Target editions.
	 * @phpstan-param list<string> $editions
	 * @return list<Pair>
	 * @throws ServiceError When the filter names a language the site does not have.
	 */
	private function media_pairs( Selection $selection, array $editions ): array {
		$pairs = array();

		if ( ! $selection->by_filter ) {
			foreach ( $selection->ids as $id ) {
				foreach ( $editions as $edition ) {
					$pairs[] = self::media_pair( $id, $edition );
				}
			}

			return $pairs;
		}

		$filter = $selection->filter;

		if ( isset( $filter['edition'] ) && ! ( new EditionRegistry() )->has( $filter['edition'] ) ) {
			$refusal = ServiceError::invalid(
				'sitechorus_invalid_selection',
				/* translators: %s: Language ID the request named. */
				sprintf( __( 'The filter names the language "%s", which this site does not have.', 'sitechorus' ), $filter['edition'] ),
				array( 'edition' => $filter['edition'] )
			);
			throw $refusal;
		}

		$coverage = new MediaCoverage();

		foreach ( isset( $filter['edition'] ) ? array( $filter['edition'] ) : $editions as $edition ) {
			$missing = $coverage->of( $edition )['missing'];
			$targets = isset( $filter['edition'] ) ? $editions : array( $edition );

			foreach ( $missing as $id ) {
				foreach ( $targets as $target ) {
					$pairs[ $id . '|' . $target ] = self::media_pair( $id, $target );
				}
			}

			if ( count( $pairs ) > self::MAX_ITEMS ) {
				break;
			}
		}

		return array_values( $pairs );
	}

	/**
	 * One image and edition, selected on its own.
	 *
	 * @param int    $id      Attachment ID.
	 * @param string $edition Edition ID.
	 * @return Pair
	 */
	private static function media_pair( int $id, string $edition ): array {
		return array(
			'kind'    => JobItem::KIND_MEDIA,
			'id'      => $id,
			'edition' => $edition,
			'depth'   => 0,
			'post'    => 0,
		);
	}

	/**
	 * The source objects a filter lists as the person sees the list:
	 * originals and unlinked posts and terms.
	 *
	 * A run that translates again takes only posts, and marks the pairs
	 * without a version in a target language as left out (`$left`), so the
	 * limit counts the pairs it will really have.
	 *
	 * @param Actor                $actor        Who asks.
	 * @param array<string,string> $filter       Content filters.
	 * @param array                $editions     Target editions, to stop reading past the limit.
	 * @phpstan-param list<string> $editions
	 * @param int                  $unsupported  Objects of kinds runs do not translate, counted up.
	 * @param bool                 $content_only Whether to leave site parts out.
	 * @param array<string,true>   $left         Pairs left untranslated on purpose or, when translating again, without a version (`<kind>:<id>|<edition>`), filled here.
	 * @return list<ObjectRef>
	 */
	private function sources( Actor $actor, array $filter, array $editions, int &$unsupported, bool $content_only, array &$left ): array {
		$objects = array();
		$after   = null;
		$pairs   = 0;

		do {
			$page = $this->catalog->list( $actor, $filter, 200, $after, false );

			foreach ( $page['items'] as $item ) {
				if ( ! in_array( $item['kind'], ObjectRef::KINDS, true ) ) {
					++$unsupported;
					continue;
				}

				if ( $content_only && ObjectRef::POST === $item['kind'] && ! TranslatableTypes::counts_as_content( (string) $item['type'] ) ) {
					continue;
				}

				// Sources are originals and unlinked objects; a translation is reached through its original.
				// With a status the edition is the target, so objects written in it are no source for it.
				if ( in_array( $item['role'], array( GroupMeta::ROLE_TRANSLATION, GroupMeta::ROLE_ADAPTATION ), true ) || ( isset( $filter['status'], $filter['edition'] ) && $item['edition'] === $filter['edition'] ) ) {
					continue;
				}

				$ref = new ObjectRef( (string) $item['kind'], (int) $item['id'] );

				// What is left untranslated on purpose, or left out of a market, and what a market shows as a market page are not part of "everything", unless the filter asks for that status.
				// A post kept only in its own language is never taken by a filter: only a run that names it translates it.
				foreach ( (array) $item['translations'] as $edition => $entry ) {
					$entry  = (array) $entry;
					$status = $entry['status'] ?? null;
					$only   = LeftUntranslated::BY_MARKET_ONLY === ( $entry['left_untranslated_by'] ?? null );

					if ( $only || ( in_array( $status, array( TranslationState::STATUS_LEFT_UNTRANSLATED, TranslationState::STATUS_MARKET_PAGE ), true ) && ( $filter['status'] ?? '' ) !== $status ) ) {
						$left[ $ref->key() . '|' . $edition ] = true;
					}
				}

				// A filter leaves out what the owner has not published, unless asked to include it.
				if ( $this->published_only && ObjectRef::POST === $ref->kind && 'publish' !== ( $item['post_status'] ?? 'publish' ) ) {
					$this->unpublished[ $ref->key() ] = true;
					continue;
				}

				if ( $this->again ) {
					// Translating again takes posts only, and only their versions that exist.
					if ( ObjectRef::POST !== $ref->kind ) {
						continue;
					}

					$versions = 0;

					foreach ( $editions as $edition ) {
						$entry = (array) ( ( (array) $item['translations'] )[ $edition ] ?? array() );

						if ( isset( $left[ $ref->key() . '|' . $edition ] ) || $edition === $item['edition'] || null === ( $entry['id'] ?? null ) ) {
							$left[ $ref->key() . '|' . $edition ] = true;
							continue;
						}

						++$versions;
					}

					if ( 0 === $versions ) {
						continue;
					}

					$pairs += $versions;
				} else {
					$pairs += max( 1, count( $editions ) );
				}//end if

				$objects[] = $ref;
			}//end foreach

			$after = $page['next'];

			if ( $pairs > self::MAX_ITEMS ) {
				break;
			}
		} while ( null !== $after );

		return $objects;
	}

	/**
	 * The pairs of a status or decision filter applied to each target
	 * edition: `{ status: "missing" }` into English and French is what is
	 * missing in English, into English, and what is missing in French,
	 * into French.
	 *
	 * @param Actor                $actor        Who asks.
	 * @param array<string,string> $filter       Content filters without an edition.
	 * @param array                $editions     Target editions.
	 * @phpstan-param list<string> $editions
	 * @param bool                 $content_only Whether to leave site parts out.
	 * @return array{pairs:list<Pair>,skipped_unsupported:int,unpublished:int}
	 */
	private function per_edition( Actor $actor, array $filter, array $editions, bool $content_only ): array {
		$unsupported = 0;
		$pairs       = array();
		$depths      = array();
		$left        = array();

		foreach ( $editions as $edition ) {
			foreach ( $this->sources( $actor, $filter + array( 'edition' => $edition ), array( $edition ), $unsupported, $content_only, $left ) as $object ) {
				if ( isset( $left[ $object->key() . '|' . $edition ] ) ) {
					continue;
				}

				$depths[ $object->key() ] ??= self::depth( $object );

				$pairs[ $object->key() . '|' . $edition ] = array(
					'kind'    => $object->kind,
					'id'      => $object->id,
					'edition' => $edition,
					'depth'   => $depths[ $object->key() ],
				);
			}

			if ( count( $pairs ) > self::MAX_ITEMS ) {
				break;
			}
		}

		return array(
			'pairs'               => self::limited( self::staged( array_values( $pairs ) ) ),
			'skipped_unsupported' => $unsupported,
			'unpublished'         => count( $this->unpublished ),
		);
	}

	/**
	 * The pairs of a strings selection: each text by ID for each edition,
	 * or the texts a filter lists in each edition (in the filter's own
	 * edition when it names one).
	 *
	 * @param Selection $selection Strings selection.
	 * @param array     $editions  Target editions.
	 * @phpstan-param list<string> $editions
	 * @return list<Pair>
	 */
	private function string_pairs( Selection $selection, array $editions ): array {
		$pairs = array();

		if ( ! $selection->by_filter ) {
			foreach ( $selection->ids as $id ) {
				foreach ( $editions as $edition ) {
					$pairs[] = self::string_pair( $id, $edition );
				}
			}

			return $pairs;
		}

		$catalogue = new Catalogue();
		$filter    = $selection->filter;
		$listed    = isset( $filter['edition'] ) ? array( $filter['edition'] ) : $editions;

		// An unknown edition has no translations, so "untranslated" there would be every text.
		if ( isset( $filter['edition'] ) && ! ( new EditionRegistry() )->has( $filter['edition'] ) ) {
			$refusal = ServiceError::invalid(
				'sitechorus_invalid_selection',
				/* translators: %s: Language ID the request named. */
				sprintf( __( 'The filter names the language "%s", which this site does not have.', 'sitechorus' ), $filter['edition'] ),
				array( 'edition' => $filter['edition'] )
			);
			throw $refusal;
		}

		foreach ( $listed as $edition ) {
			$ids     = $catalogue->ids( $edition, $filter['status'] ?? 'all', $filter['domain'] ?? '', $filter['search'] ?? '', Scanner::pack_ids( $edition ), self::MAX_ITEMS + 1, false, trim( $filter['context'] ?? '' ) );
			$targets = isset( $filter['edition'] ) ? $editions : array( $edition );

			foreach ( $ids as $id ) {
				foreach ( $targets as $target ) {
					$pairs[ $id . '|' . $target ] = self::string_pair( $id, $target );
				}
			}

			if ( count( $pairs ) > self::MAX_ITEMS ) {
				break;
			}
		}

		return array_values( $pairs );
	}

	/**
	 * One text and edition.
	 *
	 * @param int    $id      Catalogue ID.
	 * @param string $edition Edition ID.
	 * @return Pair
	 */
	private static function string_pair( int $id, string $edition ): array {
		return array(
			'kind'    => JobItem::KIND_STRING,
			'id'      => $id,
			'edition' => $edition,
			'depth'   => 0,
		);
	}

	/**
	 * The stage of a pair: a term's depth, or after every term for a post.
	 *
	 * @param array $pair Pair.
	 * @phpstan-param Pair $pair
	 * @return int
	 */
	public static function stage( array $pair ): int {
		return ObjectRef::TERM === $pair['kind'] ? $pair['depth'] : JobItem::STAGE_POSTS;
	}

	/**
	 * Pairs in stage order, keeping the order within a stage.
	 *
	 * @param array $pairs Pairs.
	 * @phpstan-param list<Pair> $pairs
	 * @return list<Pair>
	 */
	private static function staged( array $pairs ): array {
		// PHP's sort is stable, so pairs of one stage keep their order.
		usort( $pairs, static fn ( array $a, array $b ): int => self::stage( $a ) <=> self::stage( $b ) );

		return $pairs;
	}

	/**
	 * A term's depth in its taxonomy (0 at the top level); 0 for a post.
	 *
	 * @param ObjectRef $ref Object.
	 * @return int
	 */
	private static function depth( ObjectRef $ref ): int {
		if ( ObjectRef::TERM !== $ref->kind ) {
			return 0;
		}

		$term = get_term( $ref->id );

		return $term instanceof WP_Term ? count( get_ancestors( $ref->id, $term->taxonomy, 'taxonomy' ) ) : 0;
	}

	/**
	 * Refuse a selection with more items than one run takes.
	 *
	 * @param array $pairs Pairs.
	 * @phpstan-param list<Pair> $pairs
	 * @return list<Pair>
	 * @throws ServiceError `sitechorus_selection_too_large`.
	 */
	private static function limited( array $pairs ): array {
		if ( count( $pairs ) > self::MAX_ITEMS ) {
			$refusal = ServiceError::invalid(
				'sitechorus_selection_too_large',
				/* translators: %d: Most items per run. */
				sprintf( __( 'One run translates at most %d posts, terms and languages together. Narrow the selection, or start several runs.', 'sitechorus' ), self::MAX_ITEMS ),
				array( 'limit' => self::MAX_ITEMS )
			);
			throw $refusal;
		}

		return $pairs;
	}
}
