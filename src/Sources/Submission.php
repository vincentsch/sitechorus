<?php
/**
 * What a translation source answered.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources;

/**
 * A source's answer to a batch: the completed texts by part key, the parts
 * it answered unusably (each with a catalogue code, so they stay
 * outstanding and the run reports them), or a reference to poll later for
 * an asynchronous source.
 *
 * @phpstan-type Rejected array{key:string,code:string,message:string,details:array<string,mixed>}
 */
final class Submission {

	/**
	 * Create a submission.
	 *
	 * @param array<string,string> $texts     Completed texts by part key.
	 * @param array                $rejected  Parts answered unusably.
	 * @phpstan-param list<Rejected> $rejected
	 * @param string|null          $reference External reference of an asynchronous source.
	 */
	public function __construct(
		public readonly array $texts,
		public readonly array $rejected = array(),
		public readonly ?string $reference = null
	) {
	}

	/**
	 * A completed answer.
	 *
	 * @param array<string,string> $texts    Texts by part key.
	 * @param array                $rejected Parts answered unusably.
	 * @phpstan-param list<Rejected> $rejected
	 * @return self
	 */
	public static function completed( array $texts, array $rejected = array() ): self {
		return new self( $texts, $rejected );
	}

	/**
	 * An answer that comes later.
	 *
	 * @param string $reference External reference.
	 * @return self
	 */
	public static function later( string $reference ): self {
		return new self( array(), array(), $reference );
	}

	/**
	 * Whether the texts are here.
	 *
	 * @return bool
	 */
	public function is_complete(): bool {
		return null === $this->reference;
	}
}
