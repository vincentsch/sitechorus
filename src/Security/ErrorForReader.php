<?php
/**
 * An error as the person who gets it may see it.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Security;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Support\ServiceError;

/**
 * Takes the posts a person may not see out of an error before they get it:
 * the errors of a run's items (`Jobs\JobView`), and every refusal the API,
 * the abilities, WP-CLI and the screens of one translation answer.
 *
 * One rule covers every error, also one nobody has written yet: a whole
 * number in its details, at any depth, is the ID of a post, unless its key
 * is one of `NUMBERS` or `TEXTS`. When that post is not public and the person may not
 * edit it, the error keeps its code and nothing else: a neutral sentence,
 * and `details.hidden`. So a new error that names a post needs nothing
 * here, and one that only counts something adds its key to `NUMBERS`.
 *
 * A refusal for missing rights says what the person may not do, so it keeps
 * its sentence, and its details keep the posts the person may see.
 *
 * Terms have no publication state, so their IDs hide nothing. "There is no
 * post with the ID 12" stays as it is too: it names what was asked for, and
 * another answer for a post that exists would say that it does.
 *
 * @phpstan-type Shown array{code:string,message:string,details:array<string,mixed>}
 */
final class ErrorForReader {

	/**
	 * Keys of numbers that are no posts: they count or measure something, or
	 * name a menu or a theme or plugin text.
	 */
	private const NUMBERS = array( 'cap', 'credits_missing', 'form', 'forms', 'length', 'limit', 'max_bytes', 'markup', 'max_length', 'menu', 'moved', 'needed', 'of', 'parts', 'posts', 'removed', 'reserved', 'retry_after', 'sent', 'share', 'spent', 'status', 'string', 'terms' );

	/**
	 * Keys of texts, which can be a number, such as "2026".
	 */
	private const TEXTS = array( 'name', 'slug', 'text', 'title' );

	/**
	 * A title or another quoted text in a message, in the quotation marks of
	 * the languages SiteChorus speaks.
	 */
	private const QUOTED = '/"[^"]*"|“[^”]*”|„[^“”]*[“”]|«[^»]*»/u';

	/**
	 * Codes whose messages name posts by ID without the details saying so:
	 * always, or in what a run stored, which can be the message alone.
	 */
	private const NAMED_IN_MESSAGE = array( 'sitechorus_format_unavailable', 'sitechorus_not_a_translation', 'sitechorus_save_failed', 'sitechorus_tracks_other_source' );

	/**
	 * Codes of refusals for missing rights.
	 */
	private const REFUSALS = array( 'sitechorus_forbidden', 'sitechorus_forbidden_objects' );

	/**
	 * A refusal as the person who asked may see it.
	 *
	 * @param ServiceError $error  Refusal.
	 * @param Actor        $reader Who asked.
	 * @return ServiceError The same one when it names nothing they may not see.
	 */
	public static function of( ServiceError $error, Actor $reader ): ServiceError {
		$shown = self::stored( $error->to_array(), $reader );

		if ( ! isset( $shown['details']['hidden'] ) ) {
			return $error;
		}

		if ( $shown['message'] !== $error->getMessage() ) {
			$shown['details']['next_step'] = array( 'text' => self::next_step() );
		}

		return new ServiceError( $error->error_code, $shown['message'], $error->kind, $shown['details'] );
	}

	/**
	 * An error a run stored, as a reader may see it.
	 *
	 * @param array<string,mixed> $error  `code`, `message` and, when they were stored, `details`.
	 * @param Actor               $reader Who reads.
	 * @return array<string,mixed> The same one when it names nothing they may not see, else `Shown`.
	 */
	public static function stored( array $error, Actor $reader ): array {
		$code    = (string) ( $error['code'] ?? '' );
		$message = (string) ( $error['message'] ?? '' );

		if ( 'sitechorus_object_not_found' === $code && isset( $error['details']['kind'] ) ) {
			return $error;
		}

		$hidden  = array();
		$details = self::shown( is_array( $error['details'] ?? null ) ? $error['details'] : array(), $reader, $hidden );
		// A title can have a number of its own.
		$named = preg_match_all( '/\d+/', (string) preg_replace( self::QUOTED, '', $message ), $found ) > 0 ? array_map( 'intval', $found[0] ) : array();

		if ( in_array( $code, self::NAMED_IN_MESSAGE, true ) && ! isset( $error['details']['term'] ) ) {
			$hidden = array_merge( $hidden, array_filter( $named, static fn ( int $id ): bool => self::is_hidden( $id, $reader ) ) );
		}

		if ( array() === $hidden ) {
			return $error;
		}

		if ( in_array( $code, self::REFUSALS, true ) && array() === array_intersect( $hidden, $named ) ) {
			return array(
				'code'    => $code,
				'message' => $message,
				'details' => array( 'hidden' => true ) + $details,
			);
		}

		return self::about_hidden( $code );
	}

	/**
	 * What is left of an error about a post the reader may not see.
	 *
	 * @param string $code Its code.
	 * @return Shown
	 */
	public static function about_hidden( string $code ): array {
		return array(
			'code'    => $code,
			'message' => __( 'This is about a page you may not see.', 'sitechorus' ),
			'details' => array( 'hidden' => true ),
		);
	}

	/**
	 * What such an error says to do next.
	 *
	 * @return string
	 */
	public static function next_step(): string {
		return __( 'Ask someone who may edit that page.', 'sitechorus' );
	}

	/**
	 * Details without what names a post the reader may not see. An entry
	 * that names one, itself or in one of its fields, is only `hidden`: its
	 * title or address would name it too. Entries of a list stand alone.
	 *
	 * @param array<mixed> $entry  Details, or an entry in them.
	 * @param Actor        $reader Who reads.
	 * @param int[]        $hidden Collects the IDs found.
	 * @return array<mixed>
	 */
	private static function shown( array $entry, Actor $reader, array &$hidden ): array {
		if ( isset( $entry['term'] ) || ObjectRef::TERM === ( $entry['kind'] ?? null ) ) {
			return $entry;
		}

		$names = false;

		foreach ( $entry as $key => $value ) {
			if ( 'new_estimate' === $key ) {
				// `JobView::estimate()` already made it for this reader.
				continue;
			}

			if ( is_array( $value ) ) {
				$entry[ $key ] = self::shown( $value, $reader, $hidden );
				$names         = $names || ( is_string( $key ) && array( 'hidden' => true ) === $entry[ $key ] );
			} elseif ( ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ) && ! in_array( $key, self::NUMBERS, true ) && ! in_array( $key, self::TEXTS, true ) && self::is_hidden( (int) $value, $reader ) ) {
				$hidden[] = (int) $value;
				$names    = true;
			}
		}

		return $names ? array( 'hidden' => true ) : $entry;
	}

	/**
	 * Whether a number is the ID of a post the reader may not see: one that
	 * is not public and that they may not edit. An image is as public as the
	 * post it is attached to. A post that is gone hides nothing.
	 *
	 * @param int   $id     Number.
	 * @param Actor $reader Who reads.
	 * @return bool
	 */
	private static function is_hidden( int $id, Actor $reader ): bool {
		$status = $id > 0 ? get_post_status( $id ) : false;

		return false !== $status && 'publish' !== $status && ! $reader->can( 'edit_post', $id );
	}
}
