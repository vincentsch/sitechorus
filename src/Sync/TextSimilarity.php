<?php
/**
 * How similar two texts are.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

/**
 * Compares texts, ignoring placeholders, case and spacing: word by word
 * for longer texts, character by character for short ones.
 *
 * When a long post is written anew, every old paragraph is compared with
 * every new one. So each text is read once, two texts are compared once,
 * and the words they have in common in the same order are counted with one
 * bit per word (Hyyrö's bit-parallel longest common subsequence) instead
 * of a table.
 *
 * @phpstan-type Text array{id:int,plain:string,words:list<string>,places:array<string,array<int,int>>|null}
 */
final class TextSimilarity {

	/**
	 * Words counted in one integer. The rest of its bits hold the sum's carry.
	 */
	private const BITS = 8 * PHP_INT_SIZE - 4;

	/**
	 * Least words of both texts to compare them word by word.
	 */
	private const WORDS = 3;

	/**
	 * Texts read so far, by text.
	 *
	 * @var array<string,Text>
	 */
	private array $texts = array();

	/**
	 * Words two texts have in common, by the numbers of the texts.
	 *
	 * @var array<int,array<int,int>>
	 */
	private array $common = array();

	/**
	 * How similar two texts are, from 0 to 1.
	 *
	 * @param string $a Text.
	 * @param string $b Text.
	 * @return float
	 */
	public function of( string $a, string $b ): float {
		$a = $this->read( $a );
		$b = $this->read( $b );

		if ( $a['plain'] === $b['plain'] ) {
			return 1.0;
		}

		if ( '' === $a['plain'] || '' === $b['plain'] ) {
			return 0.0;
		}

		$words = count( $a['words'] ) + count( $b['words'] );

		if ( min( count( $a['words'] ), count( $b['words'] ) ) >= self::WORDS ) {
			return 2 * $this->common( $a, $b ) / $words;
		}

		similar_text( $a['plain'], $b['plain'], $percent );

		return $percent / 100;
	}

	/**
	 * Whether a text is two others joined, rather than one of them.
	 *
	 * @param string $whole  Text.
	 * @param string $first  First piece.
	 * @param string $second Second piece.
	 * @param float  $least  Least similarity with the two joined.
	 * @param float  $more   How much more similar than one piece alone it has to be.
	 * @return bool
	 */
	public function is_joined( string $whole, string $first, string $second, float $least, float $more ): bool {
		$text   = $this->read( $whole );
		$one    = $this->read( $first );
		$two    = $this->read( $second );
		$words  = count( $text['words'] );
		$pieces = count( $one['words'] ) + count( $two['words'] );
		$fewer  = min( $words, $pieces );
		$needed = $least * ( $words + $pieces ) / 2;

		// Together they cannot have more words in common with it than both alone.
		if ( $fewer >= self::WORDS && ( $fewer < $needed || $this->common( $text, $one ) + $this->common( $text, $two ) < $needed ) ) {
			return false;
		}

		$joined = $this->of( $whole, $first . ' ' . $second );

		return $joined >= $least && $joined - max( $this->of( $whole, $first ), $this->of( $whole, $second ) ) >= $more;
	}

	/**
	 * Read a text.
	 *
	 * @param string $text Text.
	 * @return Text
	 */
	private function read( string $text ): array {
		if ( ! isset( $this->texts[ $text ] ) ) {
			$plain = mb_strtolower( SegmentHash::normalise( (string) preg_replace( '#</?[1-9][0-9]{0,3}/?>#', ' ', $text ) ) );
			preg_match_all( '/[\p{L}\p{N}]+/u', $plain, $matches );

			$places = array();

			foreach ( $matches[0] as $index => $word ) {
				$block                     = intdiv( $index, self::BITS );
				$places[ $word ][ $block ] = ( $places[ $word ][ $block ] ?? 0 ) | ( 1 << ( $index % self::BITS ) );
			}

			$this->texts[ $text ] = array(
				'id'     => count( $this->texts ),
				'plain'  => $plain,
				'words'  => $matches[0],
				'places' => $places,
			);
		}

		return $this->texts[ $text ];
	}

	/**
	 * How many words two texts have in common in the same order (the length
	 * of their longest common subsequence).
	 *
	 * Each bit of a row stands for a word of `$b`. It is cleared where the
	 * subsequence gets longer, so the cleared bits are its length.
	 *
	 * @param array $a Text.
	 * @param array $b Text.
	 * @phpstan-param Text $a
	 * @phpstan-param Text $b
	 * @return int
	 */
	private function common( array $a, array $b ): int {
		if ( $a['id'] > $b['id'] ) {
			list( $a, $b ) = array( $b, $a );
		}

		if ( isset( $this->common[ $a['id'] ][ $b['id'] ] ) ) {
			return $this->common[ $a['id'] ][ $b['id'] ];
		}

		$full   = ( 1 << self::BITS ) - 1;
		$places = $b['places'];
		$blocks = intdiv( count( $b['words'] ) + self::BITS - 1, self::BITS );
		$row    = array_fill( 0, $blocks, $full );

		foreach ( $a['words'] as $word ) {
			if ( ! isset( $places[ $word ] ) ) {
				continue;
			}

			$carry = 0;

			for ( $block = 0; $block < $blocks; $block++ ) {
				$here          = $places[ $word ][ $block ] ?? 0;
				$bits          = $row[ $block ];
				$sum           = $bits + ( $bits & $here ) + $carry;
				$carry         = $sum >> self::BITS;
				$row[ $block ] = ( $sum & $full ) | ( $bits & ~$here );
			}
		}

		$length = 0;

		foreach ( $row as $bits ) {
			$length += substr_count( decbin( ~$bits & $full ), '1' );
		}

		$this->common[ $a['id'] ][ $b['id'] ] = $length;

		return $length;
	}
}
