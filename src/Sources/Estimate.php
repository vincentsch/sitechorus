<?php
/**
 * What a translation would cost.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources;

/**
 * A source's estimate for a batch: the words and parts that would be sent,
 * the cost in the source's unit (null when the source reports no price,
 * like WordPress AI), the unit, whether it spends money, and the characters
 * of the texts that would be sent (what a source that counts characters,
 * such as DeepL, counts against its plan).
 */
final class Estimate {

	/**
	 * Create an estimate.
	 *
	 * @param int        $words    Words that would be sent.
	 * @param int        $segments Parts that would be sent.
	 * @param float|null $cost     Cost in the source's unit, null when unknown.
	 * @param string     $unit     Unit, such as `words`, `characters` or `credits`.
	 * @param bool       $paid     Whether it spends money.
	 * @param int        $characters Characters of the texts that would be sent.
	 */
	public function __construct(
		public readonly int $words,
		public readonly int $segments,
		public readonly ?float $cost,
		public readonly string $unit,
		public readonly bool $paid,
		public readonly int $characters = 0
	) {
	}

	/**
	 * The amount that counts against the monthly cap, the run's reservation
	 * and each chunk: the characters for a source that counts characters,
	 * else the cost when the source names one, else the words.
	 *
	 * @return int
	 */
	public function amount(): int {
		if ( 'characters' === $this->unit ) {
			return $this->characters;
		}

		return null === $this->cost ? $this->words : (int) ceil( $this->cost );
	}

	/**
	 * The estimate as data.
	 *
	 * @return array{words:int,segments:int,cost:float|null,unit:string,paid:bool,characters:int}
	 */
	public function to_array(): array {
		return array(
			'words'      => $this->words,
			'segments'   => $this->segments,
			'cost'       => $this->cost,
			'unit'       => $this->unit,
			'paid'       => $this->paid,
			'characters' => $this->characters,
		);
	}
}
