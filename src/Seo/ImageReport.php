<?php
/**
 * Which images on a language's pages miss their alt text or version.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo;

use SiteChorus\Admin\Labels;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Media\MediaReferences;
use SiteChorus\Media\MediaTexts;
use SiteChorus\Media\MediaVersions;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\WordCounts;
use WP_Post;

/**
 * `GET /seo/images` and `wp sitechorus seo images`: the images a language's
 * own published pages and posts show (translations and posts written in
 * that language), read from their stored image lists (`_sitechorus_images`,
 * the images whose own texts the pages show, so an alt text written in the
 * content counts as the post's), without rendering a page:
 *
 * - `alt`: `translated` when the image has an alt text in that language,
 *   `main_language` when only the main language's shows, `none` when it
 *   has none at all;
 * - `version`: the image version the language's pages show instead, or null;
 * - `version_missing`: the image has a version in another language but not
 *   in this one. SiteChorus cannot see words inside an image, so this is
 *   the gap it can name.
 *
 * The counts cover every image; `items` lists only the images with
 * something missing, in ID order, by the API's list rule. A post the
 * background count has not reached yet adds its images once it has:
 * `index` says how many posts still wait, and while some do, the sentence
 * says so first and never that the pages show no images.
 *
 * The SEO check asks for the gaps of some of them at a time (`ids()` and
 * `gaps()`).
 *
 * @phpstan-import-type IndexState from LinkReport
 * @phpstan-type ImageItem array{id:int,title:string,alt:string,version:int|null,version_missing:bool}
 * @phpstan-type ImagePage array{edition:string,images:int,alt_missing:int,version_missing:int,index:IndexState,sentence:string,items:list<ImageItem>,next:int|null}
 */
final class ImageReport {

	/**
	 * An alt text in the report's language.
	 */
	public const TRANSLATED = 'translated';

	/**
	 * Only the main language's alt text shows.
	 */
	public const MAIN_LANGUAGE = 'main_language';

	/**
	 * No alt text at all.
	 */
	public const NONE = 'none';

	/**
	 * Images whose texts, or pages whose images, are read together.
	 */
	private const CHUNK = 500;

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
	 * Create the service.
	 *
	 * @param Policy|null          $policy   Permission policy.
	 * @param EditionRegistry|null $registry Editions.
	 */
	public function __construct( ?Policy $policy = null, ?EditionRegistry $registry = null ) {
		$this->policy   = $policy ?? new Policy();
		$this->registry = $registry ?? new EditionRegistry();
	}

	/**
	 * One page of the report of a language.
	 *
	 * @param Actor  $actor      Actor.
	 * @param string $edition_id Edition ID.
	 * @param int    $limit      Items per page, 1 to 200.
	 * @param int    $after      The last image ID of the previous page, 0 for the first.
	 * @return array<string,mixed>
	 * @phpstan-return ImagePage
	 * @throws ServiceError When the actor may not read content, or the language does not exist for them.
	 */
	public function for_edition( Actor $actor, string $edition_id, int $limit = 50, int $after = 0 ): array {
		$edition = $this->readable( $actor, $edition_id );
		$index   = self::index_state();
		$found   = $this->states( $edition, $this->images( $edition, self::CHUNK ) );
		$states  = $found['states'];

		$alt_missing     = count( array_filter( $states, array( self::class, 'misses_alt' ) ) );
		$version_missing = count( array_filter( $states, array( self::class, 'misses_version' ) ) );
		$missing         = array_values( array_filter( $states, static fn ( array $state ): bool => ( self::misses_alt( $state ) || self::misses_version( $state ) ) && $state['id'] > $after ) );
		$items           = array_slice( $missing, 0, max( 1, min( 200, $limit ) ) );
		$last            = array() === $items ? null : $items[ count( $items ) - 1 ]['id'];

		return array(
			'edition'         => $edition->id,
			'images'          => count( $states ),
			'alt_missing'     => $alt_missing,
			'version_missing' => $version_missing,
			'index'           => $index,
			'sentence'        => self::sentence( $edition, count( $states ), $alt_missing, $version_missing, $found['sources'], $index ),
			'items'           => $items,
			'next'            => count( $missing ) > count( $items ) ? $last : null,
		);
	}

	/**
	 * The images a language's pages show, each once, in ID order: the images
	 * whose gaps `gaps()` then looks at, some at a time.
	 *
	 * @param Actor  $actor      Actor.
	 * @param string $edition_id Edition ID.
	 * @param int    $batch      Pages whose images are read together.
	 * @return list<int>
	 * @throws ServiceError When the actor may not read content, or the language does not exist for them.
	 */
	public function ids( Actor $actor, string $edition_id, int $batch ): array {
		return $this->images( $this->readable( $actor, $edition_id ), $batch );
	}

	/**
	 * The two gaps of some of a language's images apart: those without an
	 * alt text in it, and those with a version in another language only.
	 *
	 * @param Actor  $actor      Actor.
	 * @param string $edition_id Edition ID.
	 * @param int[]  $ids        Images, as `ids()` gives them.
	 * @phpstan-param list<int> $ids
	 * @return array{alt:list<int>,version:list<int>,sources:list<string>,index:IndexState} Image IDs; `sources` are the editions the missing versions are in.
	 * @throws ServiceError When the actor may not read content, or the language does not exist for them.
	 */
	public function gaps( Actor $actor, string $edition_id, array $ids ): array {
		$found = $this->states( $this->readable( $actor, $edition_id ), $ids );

		return array(
			'alt'     => array_column( array_filter( $found['states'], array( self::class, 'misses_alt' ) ), 'id' ),
			'version' => array_column( array_filter( $found['states'], array( self::class, 'misses_version' ) ), 'id' ),
			'sources' => $found['sources'],
			'index'   => self::index_state(),
		);
	}

	/**
	 * Whether every post's images are listed, and how many posts still wait.
	 *
	 * @return array{state:string,left:int}
	 */
	public static function index_state(): array {
		$left = WordCounts::is_building() ? ( new WordCounts() )->remaining() : 0;

		return array(
			'state' => $left > 0 ? LinkReport::BUILDING : LinkReport::DONE,
			'left'  => $left,
		);
	}

	/**
	 * The language the report is about, when the actor may read it.
	 *
	 * @param Actor  $actor      Actor.
	 * @param string $edition_id Edition ID.
	 * @return Edition
	 * @throws ServiceError When the actor may not read content, or the language does not exist for them.
	 */
	private function readable( Actor $actor, string $edition_id ): Edition {
		$this->policy->require_read_content( $actor );

		$document = $this->registry->document();
		$edition  = $document->find( $edition_id );

		if ( null === $edition || ( ! $edition->is_live() && ! $document->is_main( $edition_id ) && ! $this->policy->can_see_hidden_editions( $actor ) ) ) {
			$refusal = ServiceError::not_found(
				'sitechorus_edition_not_found',
				/* translators: %s: Language ID the request named. */
				sprintf( __( 'There is no language with the ID "%s".', 'sitechorus' ), $edition_id ),
				array( 'edition' => $edition_id )
			);
			throw $refusal;
		}

		return $edition;
	}

	/**
	 * Images of a language's pages with what they have there, in the order
	 * given, and the editions that have a version this one misses.
	 *
	 * @param Edition $edition The report's edition.
	 * @param int[]   $ids     Images.
	 * @phpstan-param list<int> $ids
	 * @return array{states:list<ImageItem>,sources:list<string>}
	 */
	private function states( Edition $edition, array $ids ): array {
		$is_main  = $this->registry->document()->is_main( $edition->id );
		$versions = MediaVersions::current();
		$states   = array();
		$sources  = array();

		foreach ( array_chunk( $ids, self::CHUNK ) as $chunk ) {
			_prime_post_caches( $chunk, false, true );

			foreach ( $chunk as $id ) {
				$post = get_post( $id );

				if ( ! $post instanceof WP_Post || 'attachment' !== $post->post_type ) {
					continue;
				}

				$version = $is_main ? null : $versions->version_of( $id, $edition->id );
				$others  = $is_main || null !== $version ? array() : array_keys( $versions->versions( $id ) );

				foreach ( $others as $other ) {
					$sources[ $other ] = true;
				}

				$states[] = array(
					'id'              => $id,
					'title'           => $post->post_title,
					'alt'             => self::alt( $id, $edition->id, $is_main ),
					'version'         => $version,
					'version_missing' => array() !== $others,
				);
			}//end foreach
		}//end foreach

		return array(
			'states'  => $states,
			'sources' => array_map( 'strval', array_keys( $sources ) ),
		);
	}

	/**
	 * Whether an image has no alt text in the report's language.
	 *
	 * @param array $state An image's state.
	 * @phpstan-param ImageItem $state
	 * @return bool
	 */
	private static function misses_alt( array $state ): bool {
		return self::TRANSLATED !== $state['alt'];
	}

	/**
	 * Whether an image has a version in another language only.
	 *
	 * @param array $state An image's state.
	 * @phpstan-param ImageItem $state
	 * @return bool
	 */
	private static function misses_version( array $state ): bool {
		return $state['version_missing'];
	}

	/**
	 * The images the language's own published pages and posts show, each
	 * once, in ID order. The pages' lists are read some at a time, and only
	 * the IDs are kept.
	 *
	 * @param Edition $edition The report's edition.
	 * @param int     $batch   Pages whose images are read together.
	 * @return list<int>
	 */
	private function images( Edition $edition, int $batch ): array {
		global $wpdb;

		$types = array_values( array_filter( ( new TranslatableTypes() )->post_types(), array( TranslatableTypes::class, 'counts_as_content' ) ) );

		if ( array() === $types || ! IndexTable::is_ready() ) {
			return array();
		}

		$in = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		// Posts of the main edition may have no index row.
		$is_main = $this->registry->document()->is_main( $edition->id ) ? 1 : 0;
		$images  = array();
		$after   = 0;

		do {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- A report asked for on purpose; $in holds one placeholder per post type.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT p.ID AS id, m.meta_value AS images
					FROM %i AS p
					LEFT JOIN %i AS ei ON ei.object_type = 'post' AND ei.object_id = p.ID
					INNER JOIN %i AS m ON m.post_id = p.ID AND m.meta_key = %s
					WHERE p.ID > %d AND p.post_status = 'publish' AND p.post_type IN ({$in})
					AND ( ei.edition = %s OR ( ei.edition IS NULL AND 1 = %d ) )
					ORDER BY p.ID LIMIT %d",
					...array_merge(
						array( $wpdb->posts, ( new IndexTable() )->name(), $wpdb->postmeta, MediaReferences::META, $after ),
						$types,
						array( $edition->id, $is_main, $batch )
					)
				),
				ARRAY_A
			);
			// phpcs:enable
			$rows = is_array( $rows ) ? $rows : array();
			$read = count( $rows );

			foreach ( $rows as $row ) {
				$after = (int) $row['id'];

				foreach ( MediaReferences::from_meta( maybe_unserialize( (string) $row['images'] ) ) ?? array() as $id ) {
					$images[ $id ] = true;
				}
			}
		} while ( $read === $batch );

		$images = array_keys( $images );
		sort( $images );

		return $images;
	}

	/**
	 * How an image's alt text stands in a language.
	 *
	 * @param int    $id      Attachment ID.
	 * @param string $edition Edition ID.
	 * @param bool   $is_main Whether it is the main edition, whose alt text is the image's own.
	 * @return string `translated`, `main_language` or `none`.
	 */
	private static function alt( int $id, string $edition, bool $is_main ): string {
		$own = get_post_meta( $id, '_wp_attachment_image_alt', true );
		$own = is_string( $own ) ? trim( $own ) : '';

		if ( $is_main ) {
			return '' === $own ? self::NONE : self::TRANSLATED;
		}

		if ( null !== MediaTexts::from_meta( get_post_meta( $id, MediaTexts::META, true ) )->text( $edition, MediaTexts::ALT ) ) {
			return self::TRANSLATED;
		}

		return '' === $own ? self::NONE : self::MAIN_LANGUAGE;
	}

	/**
	 * What is missing, in one or two sentences.
	 *
	 * @param Edition  $edition         The report's edition.
	 * @param int      $images          Images counted.
	 * @param int      $alt_missing     Images without an alt text in the edition.
	 * @param int      $version_missing Images with a version in another edition only.
	 * @param string[] $sources         The editions those versions are in.
	 * @phpstan-param list<string> $sources
	 * @param array    $index           Whether every post's images are listed.
	 * @phpstan-param IndexState $index
	 * @return string
	 */
	private static function sentence( Edition $edition, int $images, int $alt_missing, int $version_missing, array $sources, array $index ): string {
		$language  = Labels::language( $edition->id );
		$number    = static fn ( int $count ): string => number_format_i18n( $count );
		$sentences = array();

		if ( LinkReport::BUILDING === $index['state'] ) {
			$left = (int) $index['left'];
			/* translators: %s: Number of pages and posts. */
			$sentences[] = sprintf( _n( 'SiteChorus is still reading the images of %s page, so these counts are not complete yet.', 'SiteChorus is still reading the images of %s pages, so these counts are not complete yet.', $left, 'sitechorus' ), $number( $left ) );
		}

		if ( 0 === $images ) {
			// While images are still being listed, none found says nothing about the pages.
			return array() === $sentences
				/* translators: %s: Language name, such as "English". */
				? sprintf( __( '%s pages show no images from the media library.', 'sitechorus' ), $language )
				: $sentences[0];
		}

		$sentences[] = 0 === $alt_missing
			/* translators: 1: Number of images, 2: Language name, such as "English". */
			? sprintf( _n( '%1$s image on %2$s pages has its %2$s alt text.', 'All %1$s images on %2$s pages have their %2$s alt text.', $images, 'sitechorus' ), $number( $images ), $language )
			/* translators: 1: Number of images without an alt text, 2: Number of images, 3: Language name, such as "English". */
			: sprintf( _n( '%1$s of %2$s images on %3$s pages has no %3$s alt text.', '%1$s of %2$s images on %3$s pages have no %3$s alt text.', $alt_missing, 'sitechorus' ), $number( $alt_missing ), $number( $images ), $language );

		if ( $version_missing > 0 ) {
			$from        = 1 === count( $sources ) ? Labels::language( (string) $sources[0] ) : __( 'other languages', 'sitechorus' );
			$sentences[] = sprintf(
				/* translators: 1: Number of images, 2: Language name, such as "French", or "other languages", 3: Language name of the pages, such as "English". */
				_n( '%1$s image has a version in %2$s but not in %3$s.', '%1$s images have a version in %2$s but not in %3$s.', $version_missing, 'sitechorus' ),
				$number( $version_missing ),
				$from,
				$language
			);
		}

		return implode( ' ', $sentences );
	}
}
