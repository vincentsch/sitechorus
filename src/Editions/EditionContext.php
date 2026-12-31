<?php
/**
 * The edition new objects get.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Editions;

use SiteChorus\Routing\RequestEdition;

/**
 * Request-scoped edition context. Request detection stores what it found
 * for the request (`Routing\CurrentRequest` reads it back). New posts and
 * terms get the edition of the admin context, then of the request (when it
 * came in under an edition's prefix or domain, or named one in its URL),
 * then the main edition. The admin language selector sets the admin edition.
 * Services that create objects in a known edition, such as copying, set it
 * explicitly for the duration of the call.
 */
final class EditionContext {

	/**
	 * Edition chosen in the admin.
	 *
	 * @var string|null
	 */
	private static ?string $admin_edition = null;

	/**
	 * Edition of the current request.
	 *
	 * @var string|null
	 */
	private static ?string $request_edition = null;

	/**
	 * What request detection found.
	 *
	 * @var RequestEdition|null
	 */
	private static ?RequestEdition $request = null;

	/**
	 * Editions set by services for objects they are about to create, innermost
	 * last, by the number enter_creating() gave. No number is used twice, so
	 * whoever leaves late never ends what somebody else entered since.
	 *
	 * @var array<int,array{edition:string|null,subject:object|null}>
	 */
	private static array $explicit = array();

	/**
	 * The last number given.
	 *
	 * @var int
	 */
	private static int $last_entry = 0;

	/**
	 * Set the admin edition.
	 *
	 * @param string|null $edition Edition ID, null for none.
	 */
	public static function set_admin_edition( ?string $edition ): void {
		self::$admin_edition = $edition;
	}

	/**
	 * Set the request edition.
	 *
	 * @param string|null $edition Edition ID, null for none.
	 */
	public static function set_request_edition( ?string $edition ): void {
		self::$request_edition = $edition;
	}

	/**
	 * Store what request detection found. The request edition for new
	 * objects follows it unless detection fell back to the main edition.
	 *
	 * @param RequestEdition|null $request Detection result, null for none.
	 */
	public static function set_request( ?RequestEdition $request ): void {
		self::$request         = $request;
		self::$request_edition = null !== $request && RequestEdition::MAIN !== $request->source ? $request->edition : null;
	}

	/**
	 * What request detection found, or null before detection.
	 *
	 * @return RequestEdition|null
	 */
	public static function request(): ?RequestEdition {
		return self::$request;
	}

	/**
	 * The request edition, or null.
	 *
	 * @return string|null
	 */
	public static function request_edition(): ?string {
		return self::$request_edition;
	}

	/**
	 * Run a callback while new objects get a given edition.
	 *
	 * @template T
	 * @param string        $edition  Edition ID.
	 * @param callable(): T $callback Callback.
	 * @return T
	 */
	public static function creating_in( string $edition, callable $callback ): mixed {
		$entry = self::enter_creating( $edition );

		try {
			return $callback();
		} finally {
			self::leave_creating( $entry );
		}
	}

	/**
	 * Give new objects an edition from now on, until leave_creating(). For
	 * work that starts and ends in different hooks; creating_in() otherwise.
	 *
	 * @param string|null $edition What it gives them, null to leave that as it is.
	 * @param object|null $subject What it is for (creating_for()), when others need to know.
	 * @return int What leave_creating() needs.
	 */
	public static function enter_creating( ?string $edition, ?object $subject = null ): int {
		$around = end( self::$explicit );

		self::$explicit[ ++self::$last_entry ] = array(
			'edition' => $edition ?? ( false === $around ? null : $around['edition'] ),
			'subject' => $subject,
		);

		return self::$last_entry;
	}

	/**
	 * End what enter_creating() started, and everything entered after it that
	 * was not left. Does nothing when it has ended already.
	 *
	 * @param int $entry What enter_creating() returned.
	 */
	public static function leave_creating( int $entry ): void {
		if ( isset( self::$explicit[ $entry ] ) ) {
			self::$explicit = array_filter( self::$explicit, static fn ( int $other ): bool => $other < $entry, ARRAY_FILTER_USE_KEY );
		}
	}

	/**
	 * End only what enter_creating() started. For work WordPress may cut off,
	 * whose end can come so late that others have entered since.
	 *
	 * @param int $entry What enter_creating() returned.
	 */
	public static function drop_creating( int $entry ): void {
		unset( self::$explicit[ $entry ] );
	}

	/**
	 * What the innermost edition set by a service is for, or null.
	 *
	 * @return object|null
	 */
	public static function creating_for(): ?object {
		$innermost = end( self::$explicit );

		return false === $innermost ? null : $innermost['subject'];
	}

	/**
	 * The edition a new object gets.
	 *
	 * @param EditionRegistry $registry Registry.
	 * @return string
	 */
	public static function for_new_object( EditionRegistry $registry ): string {
		return self::named( $registry ) ?? $registry->main()->id;
	}

	/**
	 * The edition something names for new objects: a service, the admin or
	 * the request. Null when they only fall back to the main edition.
	 * Unknown editions are skipped.
	 *
	 * @param EditionRegistry $registry Registry.
	 * @return string|null
	 */
	public static function named( EditionRegistry $registry ): ?string {
		$innermost  = end( self::$explicit );
		$candidates = array( false === $innermost ? null : $innermost['edition'], self::$admin_edition, self::$request_edition );

		foreach ( $candidates as $candidate ) {
			if ( null !== $candidate && $registry->has( $candidate ) ) {
				return $candidate;
			}
		}

		return null;
	}
}
