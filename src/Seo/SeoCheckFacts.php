<?php
/**
 * What an SEO check has found so far.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo;

/**
 * The facts the steps of an SEO check (`SeoCheckSteps`) collect, from which
 * `SeoCheckFindings` writes the findings at the end. For every code and
 * what it is about (a language, '' for the whole site, or for
 * `index_building` the index):
 *
 * - `count`: how many pages, images or titles;
 * - `items`: the first 20 of them, as `post:12`, `term:7` or `media:57`;
 * - `languages`: the other languages the message names, such as the
 *   originals';
 * - `numbers`: further numbers the message needs;
 * - `text`: a sentence a report already wrote.
 *
 * Only IDs and numbers are kept between steps, so the stored check stays
 * small on every site.
 *
 * @phpstan-type Fact array{code:string,about:string,count:int,items:list<string>,languages:list<string>,numbers:array<string,int>,text:string}
 */
final class SeoCheckFacts {

	/**
	 * Objects a finding names at most.
	 */
	public const ITEMS = 20;

	/**
	 * Facts by code and what they are about.
	 *
	 * @var array<string,Fact>
	 */
	private array $facts = array();

	/**
	 * Facts as `to_array()` gave them, without entries that cannot be read.
	 *
	 * @param mixed $stored Stored facts.
	 * @return self
	 */
	public static function from_stored( mixed $stored ): self {
		$facts = new self();

		foreach ( is_array( $stored ) ? $stored : array() as $fact ) {
			if ( ! is_array( $fact ) || ! is_string( $fact['code'] ?? null ) || ! is_string( $fact['about'] ?? null ) ) {
				continue;
			}

			$facts->facts[ self::key( $fact['code'], $fact['about'] ) ] = array(
				'code'      => $fact['code'],
				'about'     => $fact['about'],
				'count'     => (int) ( $fact['count'] ?? 0 ),
				'items'     => self::strings( $fact['items'] ?? null ),
				'languages' => self::strings( $fact['languages'] ?? null ),
				'numbers'   => array_map( 'intval', array_filter( is_array( $fact['numbers'] ?? null ) ? $fact['numbers'] : array(), 'is_int' ) ),
				'text'      => is_string( $fact['text'] ?? null ) ? $fact['text'] : '',
			);
		}

		return $facts;
	}

	/**
	 * The facts as they are stored with the check.
	 *
	 * @return list<Fact>
	 */
	public function to_array(): array {
		return array_values( $this->facts );
	}

	/**
	 * Count one more object of a finding.
	 *
	 * @param string            $code      Code.
	 * @param string            $about     Language it is about.
	 * @param string            $item      The object, such as `post:12`.
	 * @param string[]          $languages Other languages the message names for it.
	 * @phpstan-param list<string> $languages
	 * @param array<string,int> $numbers   Numbers it adds to.
	 */
	public function add( string $code, string $about, string $item, array $languages = array(), array $numbers = array() ): void {
		$this->count( $code, $about, 1, array( $item ), $languages, $numbers );
	}

	/**
	 * Count several objects of a finding, of which the first ones are known.
	 *
	 * @param string            $code      Code.
	 * @param string            $about     Language it is about.
	 * @param int               $count     How many.
	 * @param string[]          $items     The first ones, such as `post:12`.
	 * @phpstan-param list<string> $items
	 * @param string[]          $languages Other languages the message names for them.
	 * @phpstan-param list<string> $languages
	 * @param array<string,int> $numbers   Numbers they add to.
	 */
	public function count( string $code, string $about, int $count, array $items, array $languages = array(), array $numbers = array() ): void {
		$fact = $this->facts[ self::key( $code, $about ) ] ?? self::none( $code, $about );

		$fact['count']    += $count;
		$fact['items']     = array_slice( array_merge( $fact['items'], $items ), 0, self::ITEMS );
		$fact['languages'] = array_values( array_unique( array_merge( $fact['languages'], $languages ) ) );

		foreach ( $numbers as $name => $number ) {
			$fact['numbers'][ $name ] = ( $fact['numbers'][ $name ] ?? 0 ) + $number;
		}

		$this->facts[ self::key( $code, $about ) ] = $fact;
	}

	/**
	 * Note a fact that is about no counted objects, in place of what was
	 * noted about it before.
	 *
	 * @param string            $code    Code.
	 * @param string            $about   What it is about.
	 * @param array<string,int> $numbers Numbers the message needs.
	 * @param string            $text    A sentence a report already wrote.
	 */
	public function note( string $code, string $about = '', array $numbers = array(), string $text = '' ): void {
		$this->facts[ self::key( $code, $about ) ] = array(
			'numbers' => $numbers,
			'text'    => $text,
		) + self::none( $code, $about );
	}

	/**
	 * Take a fact back that no longer holds.
	 *
	 * @param string $code  Code.
	 * @param string $about What it is about.
	 */
	public function drop( string $code, string $about ): void {
		unset( $this->facts[ self::key( $code, $about ) ] );
	}

	/**
	 * The empty fact.
	 *
	 * @param string $code  Code.
	 * @param string $about What it is about.
	 * @return Fact
	 */
	private static function none( string $code, string $about ): array {
		return array(
			'code'      => $code,
			'about'     => $about,
			'count'     => 0,
			'items'     => array(),
			'languages' => array(),
			'numbers'   => array(),
			'text'      => '',
		);
	}

	/**
	 * Where a fact is kept.
	 *
	 * @param string $code  Code.
	 * @param string $about What it is about.
	 * @return string
	 */
	private static function key( string $code, string $about ): string {
		return $code . '|' . $about;
	}

	/**
	 * A stored list of strings.
	 *
	 * @param mixed $values Stored value.
	 * @return list<string>
	 */
	private static function strings( mixed $values ): array {
		return array_values( array_filter( is_array( $values ) ? $values : array(), 'is_string' ) );
	}
}
