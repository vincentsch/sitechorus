<?php
/**
 * What the Translate dialog is asked to translate.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Jobs\JobItem;
use SiteChorus\Jobs\Selection;
use SiteChorus\Storage\JobsTable;

/**
 * The selection and the target languages of the Translate dialog, as the
 * screens link to it and as `POST /jobs/estimate` takes them:
 *
 * - `objects=post:41,term:7,media:12` (rows of a list, one item, images
 *   checked in the Media Library),
 * - `media=missing` (the images that miss a text in the languages, from the
 *   Overview's coverage card),
 * - `failed_of=<run>` (the failed items of a run, which keep their languages),
 * - `take=<part>` with one post and one language (a new translation of one
 *   part that needs a decision, run as `POST …/conflicts { resolution:
 *   "take" }`),
 * - otherwise the Translations filter (`edition`, `status`, `type`, `search`,
 *   `author`, `changed_after`, `source_edition`) as a `{ filter }`
 *   selection.
 *
 * The languages are `editions=en,fr`, or the filter's language. A filter
 * into several languages asks about each of them.
 *
 * `again=1` translates the selected versions again, and
 * `include_edited=1` includes the parts edited by hand; both only for
 * posts and pages (`objects` and filters), never for a retry, which keeps
 * the operation of the run it retries.
 */
final class TranslateRequest {

	/**
	 * The selection kind of a new translation of one decided part. The
	 * dialog runs it through `POST /content/post/{id}/conflicts`, not
	 * `POST /jobs`.
	 */
	public const TAKE = 'take';

	/**
	 * Create a request.
	 *
	 * @param array<string,mixed> $selection Selection as the API takes it.
	 * @param array               $editions  Target languages (a retry's are its run's, never sent).
	 * @phpstan-param list<string> $editions
	 * @param array               $args      Query arguments that name this request.
	 * @phpstan-param array<string,string> $args
	 * @param string              $from      Screen the dialog was opened from (`overview`, `translations`, `jobs`).
	 * @param string              $source    Source to preselect, such as a retried run's; empty for the person's last one.
	 * @param bool                $again     Whether the run translates the selected versions again.
	 * @param bool                $include_edited Whether it translates the parts edited by hand again too.
	 */
	public function __construct(
		public readonly array $selection,
		public readonly array $editions,
		public readonly array $args,
		public readonly string $from = '',
		public readonly string $source = '',
		public readonly bool $again = false,
		public readonly bool $include_edited = false
	) {
	}

	/**
	 * Whether the request may translate again: posts and pages, listed or
	 * by a filter, never a retry, a decided part, theme texts or images.
	 *
	 * @return bool
	 */
	public function can_translate_again(): bool {
		return in_array( $this->kind(), array( Selection::OBJECTS, Selection::FILTER ), true ) && ! $this->names_media();
	}

	/**
	 * The same request translating again or not, with its query arguments.
	 *
	 * @param bool $again          Whether to translate again.
	 * @param bool $include_edited Whether to include the parts edited by hand.
	 * @return self
	 */
	public function with_again( bool $again, bool $include_edited = false ): self {
		$again          = $again && $this->can_translate_again();
		$include_edited = $again && $include_edited;
		$args           = array_diff_key( $this->args, array_flip( array( 'again', 'include_edited' ) ) )
			+ ( $again ? array( 'again' => '1' ) : array() )
			+ ( $include_edited ? array( 'include_edited' => '1' ) : array() );

		return new self( $this->selection, $this->editions, $args, $this->from, $this->source, $again, $include_edited );
	}

	/**
	 * Some posts, terms and images, into some languages.
	 *
	 * @param array  $objects  Objects.
	 * @phpstan-param list<ObjectRef> $objects
	 * @param array  $editions Languages.
	 * @phpstan-param list<string> $editions
	 * @param string $from     Screen.
	 * @param string $back     The Translations list to return to, as a query string (`TranslationsFilter::back()`); empty for none.
	 * @return self
	 */
	public static function objects( array $objects, array $editions, string $from = '', string $back = '' ): self {
		$keys = array_map( static fn ( ObjectRef $ref ): string => $ref->kind . ':' . $ref->id, $objects );

		return new self(
			array( Selection::OBJECTS => array_map( static fn ( ObjectRef $ref ): array => $ref->to_array(), $objects ) ),
			$editions,
			self::with_from(
				array(
					'objects'  => implode( ',', $keys ),
					'editions' => implode( ',', $editions ),
				) + ( '' === $back ? array() : array( 'back' => $back ) ),
				$from
			),
			$from
		);
	}

	/**
	 * The images that miss a text in some languages, as coverage counts
	 * them (`GET /coverage`, `media`): `{ media: { filter: { edition,
	 * status: "missing" } } }` for one language, and the filter without a
	 * language, applied to each, for several.
	 *
	 * @param array  $editions Languages.
	 * @phpstan-param list<string> $editions
	 * @param string $from     Screen.
	 * @return self
	 */
	public static function missing_media( array $editions, string $from = '' ): self {
		$filter = array( 'status' => 'missing' ) + ( 1 === count( $editions ) ? array( 'edition' => $editions[0] ) : array() );

		return new self(
			array( Selection::MEDIA => array( Selection::FILTER => (object) $filter ) ),
			$editions,
			self::with_from(
				array(
					'media'    => 'missing',
					'editions' => implode( ',', $editions ),
				),
				$from
			),
			$from
		);
	}

	/**
	 * What a Translations filter lists, into its language.
	 *
	 * @param TranslationsFilter $filter Filter.
	 * @param string             $from   Screen.
	 * @return self
	 */
	public static function filter( TranslationsFilter $filter, string $from = '' ): self {
		$editions = null === $filter->edition ? array() : array( $filter->edition->id );

		if ( array() !== $filter->included ) {
			return self::included( $filter, $editions, $from );
		}

		return new self( array( Selection::FILTER => (object) $filter->api_filter() ), $editions, self::with_from( $filter->args(), $from ), $from );
	}

	/**
	 * Theme and plugin texts by ID, from the Strings screen.
	 *
	 * @param array  $ids      Catalogue IDs.
	 * @phpstan-param list<int> $ids
	 * @param array  $editions Target editions.
	 * @phpstan-param list<string> $editions
	 * @param string $from     Screen the request came from.
	 * @return self
	 */
	public static function strings( array $ids, array $editions, string $from = 'strings' ): self {
		return new self(
			array( Selection::STRINGS => array( Selection::IDS => array_values( $ids ) ) ),
			$editions,
			self::with_from(
				array(
					'strings'  => implode( ',', $ids ),
					'editions' => implode( ',', $editions ),
				),
				$from
			),
			$from
		);
	}

	/**
	 * The failed items of a run. They keep the run's languages, which the
	 * dialog names (the selection sends none), and the run's source is
	 * preselected.
	 *
	 * @param string $job_id Run ID.
	 * @param string $from   Screen.
	 * @return self
	 */
	public static function failed_of( string $job_id, string $from = 'jobs' ): self {
		$job    = ( new JobsTable() )->find( $job_id );
		$source = null === $job ? '' : $job->source;
		$args   = array( 'failed_of' => $job_id ) + ( '' === $source ? array() : array( 'source' => $source ) );

		// A retry preselects the run's own source.
		return new self( array( Selection::FAILED_OF => $job_id ), null === $job ? array() : $job->editions, self::with_from( $args, $from ), $from, $source );
	}

	/**
	 * A new translation of one part that needs a decision, with a source
	 * to preselect (the language's last one).
	 *
	 * @param int    $post_id The original.
	 * @param string $edition The translation's language.
	 * @param string $key     The decision's key.
	 * @param string $source  Source to preselect; empty for the person's last one.
	 * @param string $from    Screen.
	 * @return self
	 */
	public static function take( int $post_id, string $edition, string $key, string $source = '', string $from = '' ): self {
		$args = array(
			'objects'  => ObjectRef::POST . ':' . $post_id,
			'editions' => $edition,
			'take'     => $key,
		) + ( '' === $source ? array() : array( 'source' => $source ) );

		return new self(
			array(
				self::TAKE => array(
					'kind'    => ObjectRef::POST,
					'id'      => $post_id,
					'edition' => $edition,
					'key'     => $key,
				),
			),
			array( $edition ),
			self::with_from( $args, $from ),
			$from,
			$source
		);
	}

	/**
	 * The request named by query arguments or the fields of the dialog's page.
	 *
	 * @param array<string,mixed> $args     Arguments, unslashed.
	 * @param EditionRegistry     $registry Editions.
	 * @param int                 $user_id  Who asks, for the remembered language of a filter.
	 * @return self
	 */
	public static function from_args( array $args, EditionRegistry $registry, int $user_id = 0 ): self {
		$flag = static fn ( string $name ): bool => is_string( $args[ $name ] ?? null ) && '1' === $args[ $name ];

		return self::parsed( $args, $registry, $user_id )->with_again( $flag( 'again' ), $flag( 'include_edited' ) );
	}

	/**
	 * The request named by query arguments, before `again`.
	 *
	 * @param array<string,mixed> $args     Arguments, unslashed.
	 * @param EditionRegistry     $registry Editions.
	 * @param int                 $user_id  Who asks, for the remembered language of a filter.
	 * @return self
	 */
	private static function parsed( array $args, EditionRegistry $registry, int $user_id = 0 ): self {
		$string = static fn ( string $name ): string => is_string( $args[ $name ] ?? null ) ? sanitize_text_field( $args[ $name ] ) : '';
		$from   = sanitize_key( $string( 'from' ) );

		if ( '' !== $string( 'failed_of' ) ) {
			return self::failed_of( $string( 'failed_of' ), $from );
		}

		$editions = array_values( array_filter( array_map( 'trim', explode( ',', $string( 'editions' ) ) ), static fn ( string $id ): bool => $registry->has( $id ) ) );

		if ( '' !== $string( 'strings' ) ) {
			$ids = array_values( array_unique( array_map( 'intval', array_filter( explode( ',', $string( 'strings' ) ), static fn ( string $id ): bool => 1 === preg_match( '/^[1-9][0-9]*$/', trim( $id ) ) ) ) ) );

			if ( array() !== $ids ) {
				return self::strings( $ids, $editions, '' === $from ? 'strings' : $from );
			}
		}

		// The images that miss a text in the languages; without a language there is nothing to ask about.
		if ( 'missing' === $string( 'media' ) && array() !== $editions ) {
			return self::missing_media( $editions, $from );
		}

		if ( '' !== $string( 'take' ) && 1 === count( $editions ) && 1 === preg_match( '/^post:([1-9][0-9]*)$/', $string( 'objects' ), $match ) ) {
			// Keys hold slashes, so the raw text is kept, not a sanitized key.
			return self::take( (int) $match[1], $editions[0], $string( 'take' ), sanitize_key( $string( 'source' ) ), $from );
		}

		if ( '' !== $string( 'objects' ) ) {
			$objects = array();

			// Images (`media:12`) too: read as no selection, they would open a filter, which means "translate everything".
			foreach ( explode( ',', $string( 'objects' ) ) as $key ) {
				if ( 1 === preg_match( '/^(post|term|media):([1-9][0-9]*)$/', trim( $key ), $match ) ) {
					$objects[] = new ObjectRef( $match[1], (int) $match[2] );
				}
			}

			if ( array() !== $objects ) {
				// The list to return to is a query string, which TranslationsFilter::from_back() parses and sanitizes value by value.
				return self::objects( $objects, $editions, $from, is_string( $args['back'] ?? null ) ? $args['back'] : '' );
			}
		}

		if ( 1 === count( $editions ) ) {
			$args['edition'] = $editions[0];
		}

		$filter = TranslationsFilter::from_args( $args, $registry, $user_id );

		if ( count( $editions ) < 2 ) {
			return self::filter( $filter, $from );
		}

		return self::each_language( $filter, $editions, $from );
	}

	/**
	 * A Translations filter applied to each of several languages: "Everything
	 * missing in English and French" is what is missing in English, into
	 * English, and what is missing in French, into French.
	 *
	 * @param TranslationsFilter $filter   Filter; its language is left out.
	 * @param array              $editions Languages.
	 * @phpstan-param list<string> $editions
	 * @param string             $from     Screen.
	 * @return self
	 */
	public static function each_language( TranslationsFilter $filter, array $editions, string $from = '' ): self {
		if ( array() !== $filter->included ) {
			return self::included( $filter, $editions, $from );
		}

		$api  = array_diff_key( $filter->api_filter(), array( 'edition' => true ) );
		$args = array_diff_key( $filter->args(), array( 'edition' => true ) ) + array( 'editions' => implode( ',', $editions ) );

		return new self( array( Selection::FILTER => (object) $api ), $editions, self::with_from( $args, $from ), $from );
	}

	/**
	 * The originals a Translations list names: a selection of exactly these.
	 *
	 * @param TranslationsFilter $filter   Filter that names originals.
	 * @param array              $editions Languages.
	 * @phpstan-param list<string> $editions
	 * @param string             $from     Screen.
	 * @return self
	 */
	private static function included( TranslationsFilter $filter, array $editions, string $from ): self {
		return self::objects( array_map( array( ObjectRef::class, 'post' ), $filter->included ), $editions, $from, $filter->back() );
	}

	/**
	 * The decided part of a `take` request: post, language and key.
	 *
	 * @return array{id:int,edition:string,key:string}|null
	 */
	public function part(): ?array {
		$take = $this->selection[ self::TAKE ] ?? null;

		return is_array( $take ) ? array(
			'id'      => (int) $take['id'],
			'edition' => (string) $take['edition'],
			'key'     => (string) $take['key'],
		) : null;
	}

	/**
	 * The selection's kind: `objects`, `filter`, `job_items_failed_of`,
	 * `strings`, `media` or `take`.
	 *
	 * @return string
	 */
	public function kind(): string {
		return (string) array_key_first( $this->selection );
	}

	/**
	 * Whether the request translates images alone: a `media` selection, or
	 * objects that are all images. Such a run creates no page, so it has no
	 * publish choice.
	 *
	 * @return bool
	 */
	public function only_media(): bool {
		if ( Selection::MEDIA === $this->kind() ) {
			return true;
		}

		$refs = Selection::OBJECTS === $this->kind() ? $this->refs() : array();

		return array() !== $refs && array() === array_filter( $refs, static fn ( ObjectRef $ref ): bool => JobItem::KIND_MEDIA !== $ref->kind );
	}

	/**
	 * Whether the request names images: a `media` selection, or images among
	 * its objects. Only sources that translate image texts can run it.
	 *
	 * @return bool
	 */
	public function names_media(): bool {
		if ( Selection::MEDIA === $this->kind() ) {
			return true;
		}

		foreach ( Selection::OBJECTS === $this->kind() ? $this->refs() : array() as $ref ) {
			if ( JobItem::KIND_MEDIA === $ref->kind ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The objects of an `objects` selection.
	 *
	 * @return list<ObjectRef>
	 */
	public function refs(): array {
		$part = $this->part();

		if ( null !== $part ) {
			return array( ObjectRef::post( $part['id'] ) );
		}

		$refs = array();

		foreach ( is_array( $this->selection[ Selection::OBJECTS ] ?? null ) ? $this->selection[ Selection::OBJECTS ] : array() as $object ) {
			$refs[] = new ObjectRef( (string) $object['kind'], (int) $object['id'] );
		}

		return $refs;
	}

	/**
	 * The body of `POST /jobs/estimate` and `POST /jobs` for a source.
	 *
	 * @param string      $source Source ID.
	 * @param string|null $status Creation status, null for the default.
	 * @return array<string,mixed>
	 */
	public function body( string $source, ?string $status ): array {
		$body = array(
			'selection' => json_decode( (string) wp_json_encode( $this->selection ), true ),
			'source'    => $source,
		);

		if ( Selection::FAILED_OF !== $this->kind() ) {
			$body['editions'] = $this->editions;
		}

		if ( null !== $status ) {
			$body['status'] = $status;
		}

		if ( $this->again ) {
			$body['again']          = true;
			$body['include_edited'] = $this->include_edited;
		}

		return $body;
	}

	/**
	 * Address of the dialog's page for this request.
	 *
	 * @param array<string,string> $extra More arguments.
	 * @return string
	 */
	public function url( array $extra = array() ): string {
		return Screens::url( Screens::TRANSLATIONS, array( 'view' => 'translate' ) + $this->args + $extra );
	}

	/**
	 * What the dialog needs to open with this request (the opener's
	 * `data-sitechorus-translate`).
	 *
	 * @param string $title  The one item's title, for "\"Title\" into English."; empty for none.
	 * @param string $change Address of the list behind "Change", empty for none.
	 * @return array<string,mixed>
	 */
	public function dialog_data( string $title = '', string $change = '' ): array {
		return array_filter(
			array(
				'selection'      => $this->selection,
				'editions'       => $this->editions,
				'title'          => $title,
				'change'         => $change,
				'from'           => $this->from,
				'source'         => $this->source,
				// Opened to translate again: the dialog shows both checkboxes, "Translate again" ticked.
				'again'          => $this->again ? true : '',
				'include_edited' => $this->include_edited ? true : '',
			),
			static fn ( mixed $value ): bool => '' !== $value
		);
	}

	/**
	 * Arguments with the screen the dialog came from.
	 *
	 * @param array<string,string> $args Arguments.
	 * @param string               $from Screen.
	 * @return array<string,string>
	 */
	private static function with_from( array $args, string $from ): array {
		return '' === $from ? $args : $args + array( 'from' => $from );
	}
}
