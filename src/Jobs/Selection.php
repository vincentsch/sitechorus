<?php
/**
 * What a run translates.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Jobs;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Strings\Catalogue;
use SiteChorus\Support\ServiceError;

/**
 * The selection of a run, checked: `{ ids: [...] }` (posts, each the
 * source for every edition), `{ objects: [ { kind, id } ] }` (posts and
 * terms; a post and a term may share an ID), `{ filter: {...} }` (the
 * filters of `GET /content`; only published originals unless
 * `include_unpublished` is true), `{ all: true }`, or
 * `{ job_items_failed_of: "<job>" }` (exactly the failed pairs of an
 * earlier run, without `editions`), `{ strings: { ids } | { filter } }`
 * (texts of the theme and plugins from the string catalogue), or
 * `{ media: { ids } | { filter } }` (the texts of images: by attachment ID,
 * or the images coverage counts that miss a text in a language). `objects`
 * also take images (`{ kind: "media", id }`).
 */
final class Selection {

	public const IDS       = 'ids';
	public const OBJECTS   = 'objects';
	public const FILTER    = 'filter';
	public const ALL       = 'all';
	public const FAILED_OF = 'job_items_failed_of';
	public const STRINGS   = 'strings';
	public const MEDIA     = 'media';

	/**
	 * Filters a media selection may use, and the statuses it takes.
	 */
	public const MEDIA_FILTERS  = array( 'edition', 'status' );
	public const MEDIA_STATUSES = array( 'missing' );

	/**
	 * Filters a strings selection may use: those of `GET /strings`.
	 */
	public const STRING_FILTERS = array( 'edition', 'status', 'domain', 'search', 'context' );

	/**
	 * Filters a selection may use: those of `GET /content`.
	 */
	public const FILTERS = array( 'kind', 'post_type', 'taxonomy', 'edition', 'status', 'conflicts', 'author', 'search', 'modified_after', 'source_edition' );

	/**
	 * The filter option that also takes originals that are not published:
	 * drafts, pending, private and scheduled posts. Left out by default.
	 */
	public const INCLUDE_UNPUBLISHED = 'include_unpublished';

	/**
	 * Create a selection.
	 *
	 * @param string               $kind      `ids`, `objects`, `filter`, `all`, `job_items_failed_of`, `strings` or `media`.
	 * @param array                $ids       Post IDs.
	 * @phpstan-param list<int> $ids
	 * @param array<string,string> $filter    Content filters.
	 * @param string               $failed_of Job whose failed pairs are selected.
	 * @param array                $objects   Posts and terms of an `objects` selection.
	 * @phpstan-param list<ObjectRef> $objects
	 * @param bool                 $by_filter Whether a strings or media selection is a filter (else IDs).
	 * @param bool                 $include_unpublished Whether a filter also takes originals that are not published.
	 */
	private function __construct(
		public readonly string $kind,
		public readonly array $ids = array(),
		public readonly array $filter = array(),
		public readonly string $failed_of = '',
		public readonly array $objects = array(),
		public readonly bool $by_filter = false,
		public readonly bool $include_unpublished = false
	) {
	}

	/**
	 * Texts of the string catalogue by ID.
	 *
	 * @param array $ids Catalogue IDs.
	 * @phpstan-param list<int> $ids
	 * @return self
	 */
	public static function strings( array $ids ): self {
		return new self( self::STRINGS, array_values( array_unique( $ids ) ) );
	}

	/**
	 * Texts of the string catalogue a filter lists.
	 *
	 * @param array<string,string> $filter `GET /strings` filters.
	 * @return self
	 */
	public static function strings_filter( array $filter ): self {
		return new self( self::STRINGS, array(), $filter, '', array(), true );
	}

	/**
	 * Whether the selection is of theme and plugin texts.
	 *
	 * @return bool
	 */
	public function is_strings(): bool {
		return self::STRINGS === $this->kind;
	}

	/**
	 * Images by attachment ID.
	 *
	 * @param array $ids Attachment IDs.
	 * @phpstan-param list<int> $ids
	 * @return self
	 */
	public static function media( array $ids ): self {
		return new self( self::MEDIA, array_values( array_unique( $ids ) ) );
	}

	/**
	 * The images coverage counts that miss a text: `{ edition?, status: "missing" }`.
	 *
	 * @param array<string,string> $filter Filter.
	 * @return self
	 */
	public static function media_filter( array $filter ): self {
		return new self( self::MEDIA, array(), $filter + array( 'status' => 'missing' ), '', array(), true );
	}

	/**
	 * Whether the selection is of images alone.
	 *
	 * @return bool
	 */
	public function is_media(): bool {
		return self::MEDIA === $this->kind;
	}

	/**
	 * Whether the selection names images: a media selection, or images
	 * among its objects.
	 *
	 * @return bool
	 */
	public function names_media(): bool {
		if ( $this->is_media() ) {
			return true;
		}

		foreach ( $this->objects as $object ) {
			if ( JobItem::KIND_MEDIA === $object->kind ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Posts by ID.
	 *
	 * @param array $ids Post IDs.
	 * @phpstan-param list<int> $ids
	 * @return self
	 */
	public static function ids( array $ids ): self {
		return new self( self::IDS, array_values( array_unique( $ids ) ) );
	}

	/**
	 * Posts and terms.
	 *
	 * @param array $objects Objects.
	 * @phpstan-param list<ObjectRef> $objects
	 * @return self
	 */
	public static function objects( array $objects ): self {
		$unique = array();

		foreach ( $objects as $object ) {
			$unique[ $object->key() ] = $object;
		}

		return new self( self::OBJECTS, array(), array(), '', array_values( $unique ) );
	}

	/**
	 * The objects an `ids` or `objects` selection names; empty for the others.
	 *
	 * @return list<ObjectRef>
	 */
	public function refs(): array {
		if ( self::IDS === $this->kind ) {
			return array_map( array( ObjectRef::class, 'post' ), $this->ids );
		}

		return $this->objects;
	}

	/**
	 * The failed pairs of a run.
	 *
	 * @param string $job_id Job ID.
	 * @return self
	 */
	public static function failed_of( string $job_id ): self {
		return new self( self::FAILED_OF, array(), array(), $job_id );
	}

	/**
	 * Check a selection and its editions as a request sends them.
	 *
	 * @param mixed $selection The `selection` object.
	 * @param mixed $editions  The `editions` list (not with `job_items_failed_of`).
	 * @return array{selection:self,editions:list<string>}
	 * @throws ServiceError `sitechorus_invalid_selection` or `sitechorus_invalid_parameter`.
	 */
	public static function parse( mixed $selection, mixed $editions ): array {
		if ( ! is_array( $selection ) || array_is_list( $selection ) || 1 !== count( $selection ) ) {
			$refusal = self::invalid( __( 'Send the selection as one of { "ids": [...] }, { "objects": [...] }, { "filter": {...} }, { "all": true }, { "job_items_failed_of": "<job ID>" }, { "strings": {...} } or { "media": {...} }.', 'sitechorus' ) );
			throw $refusal;
		}

		$kind  = (string) array_key_first( $selection );
		$value = $selection[ $kind ];

		if ( self::FAILED_OF === $kind ) {
			if ( null !== $editions ) {
				$refusal = ServiceError::invalid(
					'sitechorus_invalid_parameter',
					__( 'A retry of failed items keeps their languages, so it takes no "editions".', 'sitechorus' ),
					array( 'params' => array( 'editions' => __( 'Leave it out.', 'sitechorus' ) ) )
				);
				throw $refusal;
			}

			if ( ! is_string( $value ) || '' === $value ) {
				$refusal = self::invalid( __( 'Name the run whose failed items to retry with its ID.', 'sitechorus' ) );
				throw $refusal;
			}

			return array(
				'selection' => self::failed_of( $value ),
				'editions'  => array(),
			);
		}

		$editions = self::editions( $editions );

		if ( self::IDS === $kind ) {
			if ( ! is_array( $value ) || ! array_is_list( $value ) || array() === $value ) {
				$refusal = self::invalid( __( 'List the posts to translate by their IDs, for example { "ids": [41, 42] }.', 'sitechorus' ) );
				throw $refusal;
			}

			$ids = array();

			foreach ( $value as $id ) {
				if ( ! is_int( $id ) || $id < 1 ) {
					$refusal = self::invalid( __( 'Post IDs are positive whole numbers.', 'sitechorus' ) );
					throw $refusal;
				}

				$ids[] = $id;
			}

			return array(
				'selection' => self::ids( $ids ),
				'editions'  => $editions,
			);
		}//end if

		if ( self::OBJECTS === $kind ) {
			return array(
				'selection' => self::objects( self::parse_objects( $value ) ),
				'editions'  => $editions,
			);
		}

		if ( self::FILTER === $kind ) {
			if ( ! is_array( $value ) || ( array() !== $value && array_is_list( $value ) ) ) {
				$refusal = self::invalid( __( 'Send the filter as an object with the filters of the content list, for example { "edition": "de", "status": "missing" }.', 'sitechorus' ) );
				throw $refusal;
			}

			$filter      = array();
			$unpublished = false;

			foreach ( $value as $name => $text ) {
				if ( self::INCLUDE_UNPUBLISHED === $name ) {
					if ( ! is_bool( $text ) ) {
						$refusal = self::invalid( __( 'Send "include_unpublished" as true or false.', 'sitechorus' ) );
						throw $refusal;
					}

					$unpublished = $text;
					continue;
				}

				if ( ! in_array( $name, self::FILTERS, true ) || ! is_string( $text ) ) {
					$refusal = self::invalid(
						/* translators: %s: Filter name. */
						sprintf( __( 'The filter "%s" is not one of the content list\'s filters, or its value is not text.', 'sitechorus' ), (string) $name )
					);
					throw $refusal;
				}

				$filter[ $name ] = $text;
			}//end foreach

			return array(
				'selection' => new self( self::FILTER, array(), $filter, '', array(), false, $unpublished ),
				'editions'  => $editions,
			);
		}//end if

		if ( self::STRINGS === $kind ) {
			return array(
				'selection' => self::parse_strings( $value ),
				'editions'  => $editions,
			);
		}

		if ( self::MEDIA === $kind ) {
			return array(
				'selection' => self::parse_media( $value ),
				'editions'  => $editions,
			);
		}

		if ( self::ALL === $kind && true === $value ) {
			return array(
				'selection' => new self( self::ALL ),
				'editions'  => $editions,
			);
		}

		$refusal = self::invalid( __( 'Send the selection as one of { "ids": [...] }, { "objects": [...] }, { "filter": {...} }, { "all": true }, { "job_items_failed_of": "<job ID>" }, { "strings": {...} } or { "media": {...} }.', 'sitechorus' ) );
		throw $refusal;
	}

	/**
	 * The selection as stored and returned.
	 *
	 * @return array<string,mixed>
	 */
	public function to_array(): array {
		return match ( $this->kind ) {
			self::IDS => array( self::IDS => $this->ids ),
			self::OBJECTS => array( self::OBJECTS => array_map( static fn ( ObjectRef $ref ): array => $ref->to_array(), $this->objects ) ),
			self::FILTER => array( self::FILTER => (object) ( $this->filter + ( $this->include_unpublished ? array( self::INCLUDE_UNPUBLISHED => true ) : array() ) ) ),
			self::FAILED_OF => array( self::FAILED_OF => $this->failed_of ),
			self::STRINGS => array( self::STRINGS => $this->by_filter ? array( self::FILTER => (object) $this->filter ) : array( self::IDS => $this->ids ) ),
			self::MEDIA => array( self::MEDIA => $this->by_filter ? array( self::FILTER => (object) $this->filter ) : array( self::IDS => $this->ids ) ),
			default => array( self::ALL => true ),
		};
	}

	/**
	 * Check a strings selection: `{ ids: [...] }` or `{ filter: {...} }`.
	 *
	 * @param mixed $value The `strings` object.
	 * @return self
	 * @throws ServiceError `sitechorus_invalid_selection`.
	 */
	private static function parse_strings( mixed $value ): self {
		$hint = __( 'Send theme and plugin texts as { "strings": { "ids": [12, 13] } } or { "strings": { "filter": { "status": "untranslated" } } }.', 'sitechorus' );

		if ( ! is_array( $value ) || array_is_list( $value ) || 1 !== count( $value ) ) {
			$refusal = self::invalid( $hint );
			throw $refusal;
		}

		if ( isset( $value[ self::IDS ] ) ) {
			$ids = $value[ self::IDS ];

			if ( ! is_array( $ids ) || ! array_is_list( $ids ) || array() === $ids || array() !== array_filter( $ids, static fn ( mixed $id ): bool => ! is_int( $id ) || $id < 1 ) ) {
				$refusal = self::invalid( __( 'List the texts by their IDs, positive whole numbers, for example { "strings": { "ids": [12, 13] } }.', 'sitechorus' ) );
				throw $refusal;
			}

			return self::strings( $ids );
		}

		$filter = $value[ self::FILTER ] ?? null;

		if ( ! is_array( $filter ) || ( array() !== $filter && array_is_list( $filter ) ) ) {
			$refusal = self::invalid( $hint );
			throw $refusal;
		}

		foreach ( $filter as $name => $text ) {
			if ( ! in_array( $name, self::STRING_FILTERS, true ) || ! is_string( $text ) ) {
				$refusal = self::invalid(
					sprintf(
						/* translators: 1: Filter name. 2: The filters a run over texts takes, each in quotes, such as "edition", "status". */
						__( 'The filter "%1$s" is not one of the filters of the texts list (%2$s), or its value is not text.', 'sitechorus' ),
						(string) $name,
						implode( ', ', array_map( static fn ( string $known ): string => '"' . $known . '"', self::STRING_FILTERS ) )
					)
				);
				throw $refusal;
			}
		}

		// An unknown status would read as "all" and select every text.
		if ( isset( $filter['status'] ) && ! in_array( $filter['status'], Catalogue::STATUSES, true ) ) {
			$refusal = self::invalid(
				/* translators: %s: Status the request named. */
				sprintf( __( 'The status "%s" is not one of untranslated, translated or all.', 'sitechorus' ), $filter['status'] )
			);
			throw $refusal;
		}

		return self::strings_filter( $filter );
	}

	/**
	 * Check a media selection: `{ ids: [...] }` or `{ filter: { edition?,
	 * status: "missing" } }`.
	 *
	 * @param mixed $value The `media` object.
	 * @return self
	 * @throws ServiceError `sitechorus_invalid_selection`.
	 */
	private static function parse_media( mixed $value ): self {
		$hint = __( 'Send images as { "media": { "ids": [12, 13] } } or { "media": { "filter": { "edition": "de", "status": "missing" } } }.', 'sitechorus' );

		if ( ! is_array( $value ) || array_is_list( $value ) || 1 !== count( $value ) ) {
			$refusal = self::invalid( $hint );
			throw $refusal;
		}

		if ( isset( $value[ self::IDS ] ) ) {
			$ids = $value[ self::IDS ];

			if ( ! is_array( $ids ) || ! array_is_list( $ids ) || array() === $ids || array() !== array_filter( $ids, static fn ( mixed $id ): bool => ! is_int( $id ) || $id < 1 ) ) {
				$refusal = self::invalid( __( 'List the images by their attachment IDs, positive whole numbers, for example { "media": { "ids": [12, 13] } }.', 'sitechorus' ) );
				throw $refusal;
			}

			return self::media( $ids );
		}

		$filter = $value[ self::FILTER ] ?? null;

		if ( ! is_array( $filter ) || ( array() !== $filter && array_is_list( $filter ) ) ) {
			$refusal = self::invalid( $hint );
			throw $refusal;
		}

		foreach ( $filter as $name => $text ) {
			if ( ! in_array( $name, self::MEDIA_FILTERS, true ) || ! is_string( $text ) ) {
				/* translators: %s: Filter name. */
				$refusal = self::invalid( sprintf( __( 'The filter "%s" is not one of the filters of images ("edition", "status"), or its value is not text.', 'sitechorus' ), (string) $name ) );
				throw $refusal;
			}
		}

		if ( isset( $filter['status'] ) && ! in_array( $filter['status'], self::MEDIA_STATUSES, true ) ) {
			/* translators: %s: Status the request named. */
			$refusal = self::invalid( sprintf( __( 'The status "%s" is not one images take. Use "missing": the images that miss a text in the language.', 'sitechorus' ), $filter['status'] ) );
			throw $refusal;
		}

		return self::media_filter( $filter );
	}

	/**
	 * Check the objects of an `objects` selection.
	 *
	 * @param mixed $value The `objects` list.
	 * @return list<ObjectRef>
	 * @throws ServiceError `sitechorus_invalid_selection`.
	 */
	private static function parse_objects( mixed $value ): array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || array() === $value ) {
			$refusal = self::invalid( __( 'List the posts, terms and images to translate with their kind and ID, for example { "objects": [ { "kind": "term", "id": 7 }, { "kind": "post", "id": 41 } ] }.', 'sitechorus' ) );
			throw $refusal;
		}

		$objects = array();

		foreach ( $value as $entry ) {
			$kind = is_array( $entry ) ? ( $entry['kind'] ?? null ) : null;
			$id   = is_array( $entry ) ? ( $entry['id'] ?? null ) : null;

			if ( ! is_array( $entry ) || array() !== array_diff( array_keys( $entry ), array( 'kind', 'id' ) ) || ! in_array( $kind, array_merge( ObjectRef::KINDS, array( JobItem::KIND_MEDIA ) ), true ) || ! is_int( $id ) || $id < 1 ) {
				$refusal = self::invalid( __( 'Each object is { "kind": "post", "term" or "media", "id": a positive whole number }.', 'sitechorus' ) );
				throw $refusal;
			}

			$objects[] = new ObjectRef( (string) $kind, $id );
		}

		return $objects;
	}

	/**
	 * Check the target editions.
	 *
	 * @param mixed $editions Editions sent.
	 * @return list<string>
	 * @throws ServiceError `sitechorus_invalid_parameter`.
	 */
	private static function editions( mixed $editions ): array {
		if ( ! is_array( $editions ) || ! array_is_list( $editions ) || array() === $editions ) {
			$refusal = ServiceError::invalid(
				'sitechorus_invalid_parameter',
				__( 'Name the languages to translate into with "editions", for example ["de"].', 'sitechorus' ),
				array( 'params' => array( 'editions' => __( 'A list of one or more language IDs.', 'sitechorus' ) ) )
			);
			throw $refusal;
		}

		$list = array();

		foreach ( $editions as $edition ) {
			if ( ! is_string( $edition ) || '' === $edition ) {
				$refusal = ServiceError::invalid(
					'sitechorus_invalid_parameter',
					__( 'Each language in "editions" is a language ID.', 'sitechorus' ),
					array( 'params' => array( 'editions' => __( 'A list of one or more language IDs.', 'sitechorus' ) ) )
				);
				throw $refusal;
			}

			$list[] = $edition;
		}

		return array_values( array_unique( $list ) );
	}

	/**
	 * A refused selection.
	 *
	 * @param string $message Sentence.
	 * @return ServiceError
	 */
	private static function invalid( string $message ): ServiceError {
		return ServiceError::invalid( 'sitechorus_invalid_selection', $message );
	}
}
