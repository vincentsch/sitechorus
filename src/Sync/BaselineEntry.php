<?php
/**
 * One source part in a baseline.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

/**
 * What a translation answers for one source part:
 *
 * - `hash` and `text`: the version of the source part last seen when the
 *   baseline was written, used to find the part again after edits;
 * - `accepted` and `accepted_text`: the version the translation answers,
 *   or null when the part was never delivered;
 * - `target` and `target_hash`: the translation's part as it was written,
 *   and `delivered`, its text (null when never delivered);
 * - `left_out`: the part was deliberately left out of the translation;
 * - `position`: where the translation's part sat among its parts, because
 *   a person may order the translation differently from the source.
 *
 * `id` identifies the entry across baselines, so locks stay attached to it
 * while keys change from one snapshot to the next.
 */
final class BaselineEntry {

	/**
	 * Create an entry.
	 *
	 * @param int         $id            Stable ID within the record.
	 * @param string      $key           Source key when the baseline was written.
	 * @param string      $field         `content`, or the field the part belongs to.
	 * @param string      $kind          Segment kind.
	 * @param string      $hash          Hash of the source part last seen.
	 * @param string      $text          Text of the source part last seen.
	 * @param string|null $accepted      Hash of the accepted source version, null when never delivered.
	 * @param string|null $accepted_text Text of the accepted source version.
	 * @param string|null $target        Key of the translation's part when written.
	 * @param string|null $target_hash   Hash of the translation's part as written.
	 * @param string|null $delivered     Text delivered for the part.
	 * @param bool        $left_out      Whether the part was deliberately left out.
	 * @param int|null    $position      Position of the translation's part among its parts when written, so entries can be read in the translation's order.
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $key,
		public readonly string $field,
		public readonly string $kind,
		public readonly string $hash,
		public readonly string $text,
		public readonly ?string $accepted,
		public readonly ?string $accepted_text,
		public readonly ?string $target,
		public readonly ?string $target_hash,
		public readonly ?string $delivered,
		public readonly bool $left_out = false,
		public readonly ?int $position = null
	) {
	}

	/**
	 * Whether a version of the part was ever delivered or acknowledged.
	 *
	 * @return bool
	 */
	public function is_delivered(): bool {
		return null !== $this->accepted;
	}

	/**
	 * The entry as the matcher sees the source part.
	 *
	 * @return MatchItem
	 */
	public function source_item(): MatchItem {
		return new MatchItem( $this->key, $this->hash, $this->text, $this->kind, $this->field );
	}

	/**
	 * The entry as the matcher sees the translation's part.
	 *
	 * @return MatchItem
	 */
	public function target_item(): MatchItem {
		return new MatchItem( (string) $this->target, (string) $this->target_hash, $this->delivered ?? $this->text, $this->kind, $this->field );
	}

	/**
	 * Stored form: short keys, empty values left out.
	 *
	 * @return array<string,mixed>
	 */
	public function to_array(): array {
		$data = array(
			'id'    => $this->id,
			'key'   => $this->key,
			'field' => $this->field,
			'kind'  => $this->kind,
			'hash'  => $this->hash,
			'text'  => $this->text,
		);

		if ( null !== $this->accepted ) {
			$data['accepted'] = $this->accepted;

			if ( $this->accepted !== $this->hash ) {
				$data['accepted_text'] = $this->accepted_text;
			}
		}

		foreach ( array( 'target', 'target_hash', 'delivered' ) as $name ) {
			if ( null !== $this->{$name} ) {
				$data[ $name ] = $this->{$name};
			}
		}

		if ( $this->left_out ) {
			$data['left_out'] = true;
		}

		if ( null !== $this->position ) {
			$data['position'] = $this->position;
		}

		return $data;
	}

	/**
	 * An entry from its stored form.
	 *
	 * @param array<string,mixed> $data Stored form.
	 * @return self
	 */
	public static function from_array( array $data ): self {
		$string   = static fn ( string $name ): ?string => isset( $data[ $name ] ) && is_scalar( $data[ $name ] ) ? (string) $data[ $name ] : null;
		$hash     = (string) $string( 'hash' );
		$text     = (string) $string( 'text' );
		$accepted = $string( 'accepted' );

		return new self(
			(int) ( $data['id'] ?? 0 ),
			(string) $string( 'key' ),
			$string( 'field' ) ?? 'content',
			(string) $string( 'kind' ),
			$hash,
			$text,
			$accepted,
			null === $accepted ? null : ( $accepted === $hash ? $text : $string( 'accepted_text' ) ),
			$string( 'target' ),
			$string( 'target_hash' ),
			$string( 'delivered' ),
			! empty( $data['left_out'] ),
			isset( $data['position'] ) && is_int( $data['position'] ) ? $data['position'] : null
		);
	}
}
