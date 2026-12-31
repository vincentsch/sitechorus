<?php
/**
 * What a person last chose when starting a run.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Jobs;

/**
 * The source a person used last and, per language, whether their new
 * translations were published or saved as drafts. The Translate dialog
 * preselects both (`ux.md` 5.4). Stored in the user meta
 * `_sitechorus_run_choices` whenever that person starts a run or copies by
 * hand; nothing is stored for the trusted command line or SiteChorus itself.
 */
final class RunChoices {

	public const META_KEY = '_sitechorus_run_choices';

	/**
	 * The choices of a user.
	 *
	 * @param int $user_id User ID.
	 * @return array{source:string,status:array<string,string>}
	 */
	public static function of( int $user_id ): array {
		$stored = $user_id > 0 ? get_user_meta( $user_id, self::META_KEY, true ) : array();
		$stored = is_array( $stored ) ? $stored : array();
		$status = array();

		foreach ( is_array( $stored['status'] ?? null ) ? $stored['status'] : array() as $edition => $value ) {
			if ( is_string( $edition ) && in_array( $value, RunRequest::STATUSES, true ) ) {
				$status[ $edition ] = $value;
			}
		}

		return array(
			'source' => is_string( $stored['source'] ?? null ) ? $stored['source'] : '',
			'status' => $status,
		);
	}

	/**
	 * Remember a run's source and, for sources that translate, the creation
	 * status for each of its languages.
	 *
	 * @param int         $user_id  User ID; 0 stores nothing.
	 * @param string      $source   Source ID.
	 * @param array       $editions Languages of the run.
	 * @phpstan-param list<string> $editions
	 * @param string|null $status   `publish` or `draft`, null to leave the languages' choices as they are (copies by hand are always drafts).
	 */
	public static function remember( int $user_id, string $source, array $editions, ?string $status ): void {
		if ( $user_id < 1 || '' === $source ) {
			return;
		}

		$choices           = self::of( $user_id );
		$choices['source'] = $source;

		if ( null !== $status && in_array( $status, RunRequest::STATUSES, true ) ) {
			foreach ( $editions as $edition ) {
				$choices['status'][ $edition ] = $status;
			}
		}

		update_user_meta( $user_id, self::META_KEY, $choices );
	}
}
