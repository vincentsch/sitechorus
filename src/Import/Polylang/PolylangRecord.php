<?php
/**
 * What SiteChorus keeps about a site's Polylang past.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Import\Polylang;

/**
 * The option `sitechorus_polylang` (autoloaded once it holds Polylang's
 * language numbers, which the Polylang functions and switcher entries
 * read on front-end pages, so they cost no query; a few hundred bytes):
 *
 * - `import_id` and `finished_at`: the import that finished last (done,
 *   with or without problems);
 * - `latest_import`: the import started last, finished or not;
 * - `term_ids`: each edition's Polylang language term ID, by edition ID,
 *   for the Polylang functions SiteChorus answers;
 * - `dismissed`: whether a person chose "Not now" on the Overview card.
 *
 * Uninstall removes it with every other `sitechorus_` option.
 */
final class PolylangRecord {

	public const OPTION = 'sitechorus_polylang';

	/**
	 * Create the record.
	 *
	 * @param string            $import_id     Import that finished last, empty for none.
	 * @param string            $finished_at   When it finished (ISO 8601 UTC), empty for never.
	 * @param string            $latest_import Import started last, empty for none.
	 * @param array<string,int> $term_ids      Polylang language term IDs by edition ID.
	 * @param bool              $dismissed     Whether the Overview card was dismissed.
	 */
	public function __construct(
		public readonly string $import_id = '',
		public readonly string $finished_at = '',
		public readonly string $latest_import = '',
		public readonly array $term_ids = array(),
		public readonly bool $dismissed = false
	) {
	}

	/**
	 * The stored record, empty when there is none.
	 *
	 * @return self
	 */
	public static function stored(): self {
		$value = get_option( self::OPTION, array() );
		$value = is_array( $value ) ? $value : array();
		$ids   = array();

		foreach ( is_array( $value['term_ids'] ?? null ) ? $value['term_ids'] : array() as $edition => $term_id ) {
			if ( is_string( $edition ) && is_numeric( $term_id ) ) {
				$ids[ $edition ] = (int) $term_id;
			}
		}

		return new self(
			is_string( $value['import_id'] ?? null ) ? $value['import_id'] : '',
			is_string( $value['finished_at'] ?? null ) ? $value['finished_at'] : '',
			is_string( $value['latest_import'] ?? null ) ? $value['latest_import'] : '',
			$ids,
			isset( $value['dismissed'] ) && true === $value['dismissed']
		);
	}

	/**
	 * Whether an import finished.
	 *
	 * @return bool
	 */
	public function finished(): bool {
		return '' !== $this->import_id;
	}

	/**
	 * A copy with some fields changed, stored.
	 *
	 * @param array<string,mixed> $changes Field names to new values.
	 * @return self
	 */
	public function save( array $changes ): self {
		$data = array_merge( $this->to_array(), $changes );

		update_option( self::OPTION, $data, array() !== ( $data['term_ids'] ?? array() ) );

		return self::stored();
	}

	/**
	 * The record as stored.
	 *
	 * @return array{import_id:string,finished_at:string,latest_import:string,term_ids:array<string,int>,dismissed:bool}
	 */
	public function to_array(): array {
		return array(
			'import_id'     => $this->import_id,
			'finished_at'   => $this->finished_at,
			'latest_import' => $this->latest_import,
			'term_ids'      => $this->term_ids,
			'dismissed'     => $this->dismissed,
		);
	}
}
