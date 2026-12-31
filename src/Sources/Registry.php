<?php
/**
 * The translation sources of the site.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources;

use SiteChorus\Sources\DeepL\DeepLSource;
use SiteChorus\Sources\UnSpar\UnSparSource;
use SiteChorus\Support\ServiceError;
use Throwable;

/**
 * The built-in sources (by hand, coding agent, WordPress AI, DeepL, UnSpar) and those
 * added through the filter `sitechorus_sources`, which receives the
 * sources keyed by ID and returns them. A source registered under an ID
 * that is taken replaces it. An entry that is not a `Source`, or whose ID
 * is invalid or does not match its key, is skipped and logged, never fatal.
 */
final class Registry {

	public const FILTER = 'sitechorus_sources';

	/**
	 * Sources by ID, once built.
	 *
	 * @var array<string,Source>|null
	 */
	private ?array $sources = null;

	/**
	 * Every source, by ID, in display order.
	 *
	 * @return array<string,Source>
	 */
	public function all(): array {
		if ( null !== $this->sources ) {
			return $this->sources;
		}

		$built_in = array(
			ManualSource::ID      => new ManualSource(),
			AgentSource::ID       => new AgentSource(),
			WordPressAiSource::ID => new WordPressAiSource(),
			DeepLSource::ID       => new DeepLSource(),
			UnSparSource::ID      => new UnSparSource(),
		);

		/**
		 * Filters the translation sources.
		 *
		 * @param array<string,Source> $sources Sources by ID.
		 */
		$filtered = apply_filters( 'sitechorus_sources', $built_in );
		$sources  = array();

		foreach ( is_array( $filtered ) ? $filtered : $built_in as $key => $source ) {
			$problem = self::problem( $key, $source );

			if ( null !== $problem ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- A broken extension must not break the site; the log names it for the site owner.
				error_log( sprintf( 'SiteChorus skipped a translation source registered through %1$s: %2$s', self::FILTER, $problem ) );
				continue;
			}

			$sources[ (string) $key ] = $source;
		}

		$this->sources = $sources;

		return $sources;
	}

	/**
	 * A source by ID, or null.
	 *
	 * @param string $id Source ID.
	 * @return Source|null
	 */
	public function find( string $id ): ?Source {
		return $this->all()[ $id ] ?? null;
	}

	/**
	 * A source by ID.
	 *
	 * @param string $id Source ID.
	 * @return Source
	 * @throws ServiceError `sitechorus_source_not_found`.
	 */
	public function get( string $id ): Source {
		$source = $this->find( $id );

		if ( null === $source ) {
			$refusal = ServiceError::not_found(
				'sitechorus_source_not_found',
				/* translators: %s: Source ID the request named. */
				sprintf( __( 'There is no translation source with the ID "%s".', 'sitechorus' ), $id ),
				array(
					'source'    => $id,
					'available' => array_keys( $this->all() ),
				)
			);
			throw $refusal;
		}

		return $source;
	}

	/**
	 * What is wrong with a registered entry, or null.
	 *
	 * @param mixed $key    Key in the list.
	 * @param mixed $source Entry.
	 * @return string|null
	 */
	private static function problem( mixed $key, mixed $source ): ?string {
		if ( ! $source instanceof Source ) {
			return sprintf( 'the entry "%s" does not implement %s.', is_scalar( $key ) ? (string) $key : '?', Source::class );
		}

		try {
			$id = $source->id();
			$source->capabilities();
		} catch ( Throwable $error ) {
			return sprintf( 'the source "%1$s" failed while describing itself (%2$s).', is_scalar( $key ) ? (string) $key : '?', get_class( $error ) );
		}

		if ( 1 !== preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $id ) || strlen( $id ) > 40 ) {
			return sprintf( 'the source ID "%s" is not lowercase letters, digits and hyphens of at most 40 characters.', $id );
		}

		if ( $id !== $key ) {
			return sprintf( 'the source "%1$s" is registered under the key "%2$s".', $id, is_scalar( $key ) ? (string) $key : '?' );
		}

		return null;
	}
}
