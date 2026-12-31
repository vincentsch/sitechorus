<?php
/**
 * The parts a source is asked to translate.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources;

use SiteChorus\Sync\Segment;
use SiteChorus\Sync\Words;

/**
 * A `sitechorus.segments.v1` document narrowed to the parts that need a
 * text, with the source's segments for checking what comes back. It
 * carries the batch context every source receives: the languages, the
 * object, the glossary and the translation notes. For an update, each
 * changed part carries the translation's current text of it
 * (`existing_translation`), so a source that can use it (UnSpar's segment
 * format has the field) keeps the person's wording where the original
 * changed little; other sources ignore it.
 */
final class TranslationBatch {

	/**
	 * Create a batch.
	 *
	 * @param array<string,mixed>   $document The exchange document with only the parts to translate.
	 * @param array<string,Segment> $segments The source's segments by key.
	 */
	private function __construct(
		public readonly array $document,
		private readonly array $segments
	) {
	}

	/**
	 * A batch of some parts of an exchange document.
	 *
	 * @param array<string,mixed> $document Full exchange document of the source post.
	 * @param array               $segments The source's segments to translate.
	 * @phpstan-param list<Segment> $segments
	 * @return self
	 */
	public static function of( array $document, array $segments ): self {
		$by_key = array();

		foreach ( $segments as $segment ) {
			$by_key[ $segment->key ] = $segment;
		}

		$items = array();
		foreach ( is_array( $document['segments'] ?? null ) ? $document['segments'] : array() as $item ) {
			if ( is_array( $item ) && isset( $by_key[ (string) ( $item['key'] ?? '' ) ] ) ) {
				$items[] = $item;
			}
		}

		$document['segments'] = $items;

		return new self( $document, $by_key );
	}

	/**
	 * The parts, in document order.
	 *
	 * @return list<Segment>
	 */
	public function segments(): array {
		$list = array();

		foreach ( $this->document['segments'] as $item ) {
			$list[] = $this->segments[ (string) $item['key'] ];
		}

		return $list;
	}

	/**
	 * A part by key.
	 *
	 * @param string $key Key.
	 * @return Segment|null
	 */
	public function segment( string $key ): ?Segment {
		return $this->segments[ $key ] ?? null;
	}

	/**
	 * The keys, in document order.
	 *
	 * @return list<string>
	 */
	public function keys(): array {
		return array_map( static fn ( Segment $segment ): string => $segment->key, $this->segments() );
	}

	/**
	 * Whether the batch has no parts.
	 *
	 * @return bool
	 */
	public function is_empty(): bool {
		return array() === $this->segments;
	}

	/**
	 * Words in the parts.
	 *
	 * @return int
	 */
	public function words(): int {
		$words = 0;

		foreach ( $this->segments as $segment ) {
			$words += Words::in( $segment->text );
		}

		return $words;
	}

	/**
	 * Characters of text in the parts.
	 *
	 * @return int
	 */
	public function characters(): int {
		$characters = 0;

		foreach ( $this->segments as $segment ) {
			$characters += mb_strlen( $segment->text );
		}

		return $characters;
	}

	/**
	 * The batch cut into chunks of at most so many parts and characters, in
	 * document order. A part longer than the character limit is a chunk of
	 * its own.
	 *
	 * @param int $max_parts      Most parts per chunk.
	 * @param int $max_characters Most characters per chunk.
	 * @return list<self>
	 */
	public function chunks( int $max_parts, int $max_characters ): array {
		$chunks     = array();
		$current    = array();
		$characters = 0;

		foreach ( $this->segments() as $segment ) {
			$length = mb_strlen( $segment->text );

			if ( array() !== $current && ( count( $current ) >= max( 1, $max_parts ) || $characters + $length > $max_characters ) ) {
				$chunks[]   = self::of( $this->document, $current );
				$current    = array();
				$characters = 0;
			}

			$current[]   = $segment;
			$characters += $length;
		}

		if ( array() !== $current ) {
			$chunks[] = self::of( $this->document, $current );
		}

		return $chunks;
	}

	/**
	 * The batch with another `batch_id`, such as the ID of the job item it
	 * belongs to.
	 *
	 * @param string $batch_id Batch ID.
	 * @return self
	 */
	public function with_id( string $batch_id ): self {
		$document             = $this->document;
		$document['batch_id'] = $batch_id;

		return new self( $document, $this->segments );
	}

	/**
	 * The batch with the translation's current text of some parts
	 * (`existing_translation`), by key. Parts without one keep null.
	 *
	 * @param array<string,string> $texts Current translations by part key.
	 * @return self
	 */
	public function with_existing_translations( array $texts ): self {
		if ( array() === $texts ) {
			return $this;
		}

		$document = $this->document;

		foreach ( $document['segments'] as $index => $item ) {
			$key = (string) ( $item['key'] ?? '' );

			if ( isset( $texts[ $key ] ) && '' !== trim( $texts[ $key ] ) ) {
				$document['segments'][ $index ]['existing_translation'] = $texts[ $key ];
			}
		}

		return new self( $document, $this->segments );
	}

	/**
	 * The batch's ID.
	 *
	 * @return string
	 */
	public function id(): string {
		return is_string( $this->document['batch_id'] ?? null ) ? $this->document['batch_id'] : '';
	}

	/**
	 * The batch without some parts.
	 *
	 * @param array $keys Keys to leave out.
	 * @phpstan-param list<string> $keys
	 * @return self
	 */
	public function without( array $keys ): self {
		$drop = array_flip( $keys );

		return self::of( $this->document, array_values( array_filter( $this->segments(), static fn ( Segment $segment ): bool => ! isset( $drop[ $segment->key ] ) ) ) );
	}

	/**
	 * A batch of some of this batch's parts.
	 *
	 * @param array $keys Keys.
	 * @phpstan-param list<string> $keys
	 * @return self
	 */
	public function only( array $keys ): self {
		$keep = array_flip( $keys );

		return self::of( $this->document, array_values( array_filter( $this->segments(), static fn ( Segment $segment ): bool => isset( $keep[ $segment->key ] ) ) ) );
	}
}
