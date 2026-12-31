<?php
/**
 * Activity routes.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Support\ServiceError;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `/activity`: the activity log, newest first, with the filters of the
 * Activity screen.
 */
final class ActivityController {

	public const CURSOR = 'activity';

	/**
	 * Activity log.
	 *
	 * @var ActivityLog
	 */
	private ActivityLog $log;

	/**
	 * Create the controller.
	 *
	 * @param ActivityLog|null $log Activity log.
	 */
	public function __construct( ?ActivityLog $log = null ) {
		$this->log = $log ?? new ActivityLog();
	}

	/**
	 * `GET /activity`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 * @throws ServiceError When the cursor is not one of this list's, or a filter is not valid.
	 */
	public function list( WP_REST_Request $request, Caller $caller ): WP_REST_Response {
		$before = 0;
		$cursor = Payload::string( $request, 'cursor' );

		if ( '' !== $cursor ) {
			$position = Cursor::decode( $cursor, self::CURSOR, array( 'before' ) );

			if ( ! is_int( $position['before'] ) || $position['before'] < 1 ) {
				$refusal = Cursor::invalid();
				throw $refusal;
			}

			$before = $position['before'];
		}

		$filters = self::filters(
			array(
				'kind'       => Payload::string( $request, 'kind' ),
				'user'       => Payload::string( $request, 'user' ),
				'connection' => Payload::string( $request, 'connection' ),
				'edition'    => Payload::string( $request, 'edition' ),
				'object'     => Payload::string( $request, 'object' ),
				'after'      => Payload::string( $request, 'after' ),
				'before'     => Payload::string( $request, 'before' ),
			)
		);

		$page  = $this->log->page( $caller->actor(), Payload::limit( $request ), $before, $filters );
		$items = array_map(
			static fn ( array $entry ): array => array( 'details' => (object) $entry['details'] ) + $entry,
			$page['entries']
		);

		return Payload::page( $items, null === $page['next'] ? null : Cursor::encode( self::CURSOR, array( 'before' => $page['next'] ) ) );
	}

	/**
	 * The log's filters from their text values; empty values are no filter.
	 * Every problem is listed.
	 *
	 * @param array<string,string> $input `kind`, `user`, `connection`, `edition`, `object` (`post:41`), `after` and `before` (ISO 8601 dates or times; a time without a zone is UTC).
	 * @return array{kind?:string,user?:int,connection?:string,edition?:string,object?:ObjectRef,after?:string,before?:string}
	 * @throws ServiceError `sitechorus_invalid_parameter` naming each filter that is not valid.
	 */
	public static function filters( array $input ): array {
		$filters  = array();
		$problems = array();
		$problem  = static function ( string $field, string $message ) use ( &$problems ): void {
			$problems[] = array(
				'code'    => 'sitechorus_invalid_parameter',
				'field'   => $field,
				'message' => $message,
			);
		};

		$kind = $input['kind'] ?? '';

		if ( '' !== $kind ) {
			if ( isset( ActivityLog::KINDS[ $kind ] ) ) {
				$filters['kind'] = $kind;
			} else {
				/* translators: %s: Kinds, separated by commas. */
				$problem( 'kind', sprintf( __( 'Use one of these kinds: %s.', 'sitechorus' ), implode( ', ', array_keys( ActivityLog::KINDS ) ) ) );
			}
		}

		$user = $input['user'] ?? '';

		if ( '' !== $user ) {
			if ( 1 === preg_match( '/^[1-9][0-9]*$/', $user ) ) {
				$filters['user'] = (int) $user;
			} else {
				$problem( 'user', __( 'Use the ID of a user, a whole number.', 'sitechorus' ) );
			}
		}

		$connection = $input['connection'] ?? '';

		if ( '' !== $connection ) {
			if ( 1 === preg_match( '/^[0-9A-HJKMNP-TV-Z]{26}$/', $connection ) ) {
				$filters['connection'] = $connection;
			} else {
				$problem( 'connection', __( 'Use the ID of a connection, as GET /connections lists it.', 'sitechorus' ) );
			}
		}

		$edition = $input['edition'] ?? '';

		if ( '' !== $edition ) {
			if ( 1 === preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $edition ) ) {
				$filters['edition'] = $edition;
			} else {
				$problem( 'edition', __( 'Use the ID of a language, such as "de".', 'sitechorus' ) );
			}
		}

		$object = $input['object'] ?? '';

		if ( '' !== $object ) {
			if ( 1 === preg_match( '/^(post|term):([1-9][0-9]*)$/', $object, $found ) ) {
				$filters['object'] = new ObjectRef( $found[1], (int) $found[2] );
			} else {
				$problem( 'object', __( 'Name the object as its kind and ID, such as "post:41".', 'sitechorus' ) );
			}
		}

		foreach ( array( 'after', 'before' ) as $name ) {
			$value = $input[ $name ] ?? '';

			if ( '' === $value ) {
				continue;
			}

			$time = self::time( $value );

			if ( null === $time ) {
				$problem( $name, __( 'Use a date such as 2026-11-10, or a date and time such as 2026-11-10T14:30:00Z.', 'sitechorus' ) );
			} else {
				$filters[ $name ] = $time;
			}
		}

		if ( array() !== $problems ) {
			$refusal = ServiceError::validation( $problems );
			throw $refusal;
		}

		return $filters;
	}

	/**
	 * An ISO 8601 date or time as a UTC database time, null when it is not one.
	 *
	 * @param string $value Date (`2026-11-10`, midnight UTC) or time.
	 * @return string|null
	 */
	private static function time( string $value ): ?string {
		if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			$value .= 'T00:00:00Z';
		} elseif ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?(\.\d+)?(Z|[+-]\d{2}:?\d{2})?$/', $value ) ) {
			return null;
		}

		try {
			$time = new \DateTimeImmutable( $value, new \DateTimeZone( 'UTC' ) );
		} catch ( \Exception $error ) {
			return null;
		}

		return $time->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}
}
