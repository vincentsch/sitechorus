<?php
/**
 * The summary of a dry run.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Admin\Labels;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TrashedVersions;

/**
 * Plain sentences that say what a write would do, built from the report its
 * service returned for the dry run. Writes whose service already wrote a
 * `summary` keep it (linking, launching, hiding, decisions, settings and
 * every delete write theirs in both modes); the others get one here, by
 * their `action`.
 */
final class DryRunSummary {

	/**
	 * Sentences for a dry-run report.
	 *
	 * @param array<string,mixed> $report Report as the API returns it.
	 * @return list<string>
	 */
	public static function of( array $report ): array {
		$action = is_string( $report['action'] ?? null ) ? $report['action'] : '';

		if ( false === ( $report['changed'] ?? true ) ) {
			return array( __( 'Nothing would change.', 'sitechorus' ) );
		}

		$lines = match ( $action ) {
			'create' => self::create_edition( $report ),
			'update' => self::change_edition( $report ),
			'reorder' => array(
				/* translators: %s: Language names in the new order, separated by commas. */
				sprintf( __( 'Put the languages in this order: %s.', 'sitechorus' ), implode( ', ', array_map( array( Labels::class, 'language' ), self::strings( $report['editions'] ?? array() ) ) ) ),
			),
			'copy' => self::copy( $report ),
			'assign_edition' => array(
				/* translators: 1: Title in quotes, such as ""Contact"", 2: Language name, 3: Language name. */
				sprintf( __( 'Move %1$s from %2$s to %3$s.', 'sitechorus' ), self::named( $report['object'] ?? null ), Labels::language( self::text( $report['from'] ?? '' ) ), Labels::language( self::text( $report['to'] ?? '' ) ) ),
			),
			default => array(),
		};//end match

		return array() === $lines ? array( __( 'Nothing would change.', 'sitechorus' ) ) : $lines;
	}

	/**
	 * Adding a language.
	 *
	 * @param array<string,mixed> $report Report.
	 * @return list<string>
	 */
	private static function create_edition( array $report ): array {
		return array(
			/* translators: 1: Language name, 2: Language ID. */
			sprintf( __( 'Add %1$s (%2$s) as a hidden language.', 'sitechorus' ), self::text( $report['edition']['name'] ?? '' ), self::text( $report['edition']['id'] ?? '' ) ),
		);
	}

	/**
	 * Changing a language. Launching and hiding write their own summary
	 * (`EditionService::launch()`, `hide()`).
	 *
	 * @param array<string,mixed> $report Report.
	 * @return list<string>
	 */
	private static function change_edition( array $report ): array {
		$name  = self::text( $report['edition']['name'] ?? '' );
		$lines = array();

		$before = is_array( $report['before']['address'] ?? null ) ? $report['before']['address'] : array();
		$after  = is_array( $report['edition']['address'] ?? null ) ? $report['edition']['address'] : array();

		if ( array() !== $before && $before !== $after && in_array( $before['mode'] ?? '', array( 'prefix', 'domain' ), true ) ) {
			$lines[] = 'prefix' === $before['mode']
				/* translators: 1: Previous address, such as "/de/", 2: New address, such as "/deutsch/" or "example.de". */
				? sprintf( __( 'Old addresses under %1$s redirect to %2$s.', 'sitechorus' ), self::address( $before ), self::address( $after ) )
				/* translators: 1: Previous domain, 2: New address, such as "/deutsch/" or "example.de". */
				: sprintf( __( 'Old addresses on %1$s redirect to %2$s.', 'sitechorus' ), self::address( $before ), self::address( $after ) );
		}

		return array_merge(
			array(
				/* translators: 1: Language name, 2: Field names, separated by commas. */
				sprintf( __( 'Change %1$s: %2$s.', 'sitechorus' ), $name, implode( ', ', self::strings( $report['fields'] ?? array() ) ) ),
			),
			$lines
		);
	}

	/**
	 * Copying a post.
	 *
	 * @param array<string,mixed> $report Report.
	 * @return list<string>
	 */
	private static function copy( array $report ): array {
		$source = Labels::title( ObjectRef::post( (int) ( $report['source_id'] ?? 0 ) ) );
		$name   = Labels::language( self::text( $report['edition'] ?? '' ) );
		$lines  = array(
			'publish' === ( $report['status'] ?? '' )
				/* translators: 1: Title of the original in quotes, such as ""Contact"", 2: Language name. */
				? sprintf( __( 'Copy %1$s into %2$s and publish the copy.', 'sitechorus' ), $source, $name )
				/* translators: 1: Title of the original in quotes, such as ""Contact"", 2: Language name. */
				: sprintf( __( 'Copy %1$s into %2$s as a draft.', 'sitechorus' ), $source, $name ),
			/* translators: %s: Title of the original in quotes, such as ""Contact"". */
			sprintf( __( 'Link the copy to %s as its translation.', 'sitechorus' ), $source ),
		);

		$left_off = is_array( $report['terms']['left_off'] ?? null ) ? count( $report['terms']['left_off'] ) : 0;

		if ( $left_off > 0 ) {
			/* translators: %d: Number of terms. */
			$lines[] = sprintf( _n( '%d term has no version in that language yet. The post gets it as soon as it has one.', '%d terms have no version in that language yet. The post gets them as soon as they have one.', $left_off, 'sitechorus' ), $left_off );
		}

		if ( is_int( $report['unlinked_id'] ?? null ) ) {
			$lines[] = TrashedVersions::summary_sentence( self::text( $report['edition'] ?? '' ), ObjectRef::post( (int) ( $report['source_id'] ?? 0 ) ), false );
		}

		return $lines;
	}

	/**
	 * An edition address as people read it: `/de/`, `example.de`, or `/` for the root.
	 *
	 * @param array<mixed> $address Address data.
	 * @return string
	 */
	private static function address( array $address ): string {
		return match ( $address['mode'] ?? '' ) {
			'prefix' => '/' . self::text( $address['prefix'] ?? '' ) . '/',
			'domain' => self::text( $address['domain'] ?? '' ),
			default  => '/',
		};
	}

	/**
	 * A post or term of a report, `{ kind, id }`, named by its title.
	 *
	 * @param mixed $item Object as the report lists it.
	 * @return string
	 */
	private static function named( mixed $item ): string {
		$item = is_array( $item ) ? $item : array();
		$id   = (int) ( $item['id'] ?? 0 );

		return Labels::title( ObjectRef::TERM === ( $item['kind'] ?? '' ) ? ObjectRef::term( $id ) : ObjectRef::post( $id ) );
	}

	/**
	 * Strings of a list.
	 *
	 * @param mixed $values Values.
	 * @return list<string>
	 */
	private static function strings( mixed $values ): array {
		return array_values( array_map( 'strval', array_filter( is_array( $values ) ? $values : array(), 'is_scalar' ) ) );
	}

	/**
	 * A scalar as text.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function text( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}
}
