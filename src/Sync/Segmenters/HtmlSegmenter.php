<?php
/**
 * Segments HTML.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync\Segmenters;

use SiteChorus\Sync\Destination;
use SiteChorus\Sync\Placeholder;
use SiteChorus\Sync\Protection;
use SiteChorus\Sync\Segment;
use SiteChorus\Sync\SegmentHash;
use SiteChorus\Sync\Unit;

/**
 * Finds the segments and units of HTML from a token stream with byte
 * offsets. Text containers (`p`, `h1`–`h6`, `li`, `td`, `th`, `caption`,
 * `figcaption`, `blockquote`, `dt`, `dd`) contribute their own direct text;
 * text outside them becomes paragraphs the way `wpautop` would. Inline
 * elements inside a segment become paired placeholders; protected content
 * (shortcodes, URLs, email addresses, code, comments, scripts and styles)
 * becomes self-closing placeholders. Where top-level elements are units, so
 * is all that stands between them: an image, an embed or a shortcode on its
 * own, a ruler, and an element around others. `alt`, `title`, `placeholder` and
 * `aria-label` values are segments of their own.
 *
 * @phpstan-import-type Token from HtmlTokenizer
 * @phpstan-type Item array{type:string,start:int,end:int,name:string,attributes:list<array{name:string,start:int,end:int,quoted:bool}>,self_closing:bool,ref?:array{0:string,1:int}}
 * @phpstan-type Element array{name:string,ref:array{0:string,1:int},start:int,unit:bool,runs:int}
 */
final class HtmlSegmenter {

	/**
	 * Elements whose own text is a segment.
	 */
	public const TEXT_CONTAINERS = array( 'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'li', 'td', 'th', 'caption', 'figcaption', 'blockquote', 'dt', 'dd' );

	/**
	 * Inline elements that become paired placeholders inside a segment.
	 */
	public const INLINE = array( 'a', 'abbr', 'acronym', 'b', 'bdi', 'bdo', 'big', 'button', 'cite', 'data', 'del', 'dfn', 'em', 'font', 'i', 'ins', 'kbd', 'label', 'mark', 'q', 'rp', 'rt', 'ruby', 's', 'samp', 'small', 'span', 'strike', 'strong', 'sub', 'sup', 'time', 'tt', 'u', 'var' );

	/**
	 * Inline elements without content; self-closing placeholders.
	 */
	public const INLINE_VOID = array( 'br', 'img', 'wbr', 'input' );

	/**
	 * Elements whose content is never translated. All but `pre` sit inline.
	 */
	public const OPAQUE = array( 'code', 'script', 'style', 'svg', 'math', 'pre', 'textarea', 'iframe', 'object', 'video', 'audio', 'canvas', 'noscript', 'template', 'select' );

	/**
	 * Opaque elements whose own attributes are not translated either.
	 */
	private const OPAQUE_WITHOUT_ATTRIBUTES = array( 'code', 'script', 'style', 'svg', 'math', 'pre', 'template', 'textarea' );

	/**
	 * Void elements: no end tag.
	 */
	private const VOID = array( 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr' );

	/**
	 * Elements that are units, with their unit kind.
	 */
	private const UNITS = array(
		'p'          => 'paragraph',
		'h1'         => 'heading',
		'h2'         => 'heading',
		'h3'         => 'heading',
		'h4'         => 'heading',
		'h5'         => 'heading',
		'h6'         => 'heading',
		'li'         => 'list_item',
		'dt'         => 'list_item',
		'dd'         => 'list_item',
		'tr'         => 'table_row',
		'blockquote' => 'quote',
		'figure'     => 'figure',
		'table'      => 'table',
		'ul'         => 'list',
		'ol'         => 'list',
		'dl'         => 'list',
		'pre'        => 'code',
	);

	/**
	 * Attributes whose values are translated.
	 */
	public const ATTRIBUTES = array( 'alt', 'title', 'placeholder', 'aria-label' );

	/**
	 * Start tags that close the open element of the key implicitly.
	 */
	private const IMPLIED_END = array(
		'li'    => array( 'li' ),
		'dt'    => array( 'dt', 'dd' ),
		'dd'    => array( 'dt', 'dd' ),
		'td'    => array( 'td', 'th', 'tr', 'tbody', 'thead', 'tfoot' ),
		'th'    => array( 'td', 'th', 'tr', 'tbody', 'thead', 'tfoot' ),
		'tr'    => array( 'tr', 'tbody', 'thead', 'tfoot' ),
		'tbody' => array( 'tbody', 'thead', 'tfoot' ),
		'thead' => array( 'tbody', 'thead', 'tfoot' ),
		'tfoot' => array( 'tbody', 'thead', 'tfoot' ),
	);

	/**
	 * The text being segmented.
	 *
	 * @var string
	 */
	private string $html = '';

	/**
	 * Element names of the current scope.
	 *
	 * @var ElementNames
	 */
	private ElementNames $names;

	/**
	 * Options of the current call.
	 *
	 * @var HtmlScope
	 */
	private HtmlScope $options;

	/**
	 * Open block-level elements.
	 *
	 * @var list<Element>
	 */
	private array $stack = array();

	/**
	 * Inline items collected since the last block boundary.
	 *
	 * @var list<Item>
	 */
	private array $run = array();

	/**
	 * Segment drafts: their key is resolved once every element is counted.
	 *
	 * @var list<array{ref:array{0:string,1:int},suffix:string,segment:Segment,unit:array{0:string,1:int}|string}>
	 */
	private array $drafts = array();

	/**
	 * Drafts of attributes inside the current run, by index: they belong to
	 * the unit the run becomes.
	 *
	 * @var list<int>
	 */
	private array $loose = array();

	/**
	 * Unit drafts.
	 *
	 * @var list<array{ref:array{0:string,1:int},kind:string,name:string,container:array{0:string,1:int}|null,start:int,end:int}>
	 */
	private array $unit_drafts = array();

	/**
	 * Container drafts: element and position.
	 *
	 * @var list<array{ref:array{0:string,1:int},position:int}>
	 */
	private array $container_drafts = array();

	/**
	 * Create the segmenter.
	 *
	 * @param Protection $protection Rules for protected content.
	 */
	public function __construct( private readonly Protection $protection ) {
	}

	/**
	 * Segment ranges of a text. Ranges are the parts of the text that are
	 * HTML; what lies between two ranges (an inner block) separates them.
	 *
	 * @param string    $html    Text.
	 * @param array     $ranges  Byte ranges to segment.
	 * @param HtmlScope $options Scope and rules.
	 * @phpstan-param list<array{0:int,1:int}> $ranges
	 * @return Parts
	 */
	public function segment( string $html, array $ranges, HtmlScope $options ): Parts {
		$this->html             = $html;
		$this->options          = $options;
		$this->names            = new ElementNames( $options->scope );
		$this->stack            = array();
		$this->run              = array();
		$this->drafts           = array();
		$this->loose            = array();
		$this->unit_drafts      = array();
		$this->container_drafts = array();

		$tokens = array();

		foreach ( $ranges as $index => $range ) {
			if ( $index > 0 ) {
				$tokens[] = self::item( 'boundary', $range[0], $range[0] );
			}

			$tokens = array_merge( $tokens, $this->collapse_opaque( $this->protect( HtmlTokenizer::tokenize( $html, $range[0], $range[1] ), $range[0], $range[1] ) ) );
		}

		foreach ( $tokens as $token ) {
			$this->walk( $token );
		}

		$this->flush();

		$end = array() === $ranges ? 0 : $ranges[ count( $ranges ) - 1 ][1];

		while ( array() !== $this->stack ) {
			$this->close_top( $end );
		}

		return $this->parts( array() === $ranges ? 0 : $ranges[0][0] );
	}

	/**
	 * Handle one token.
	 *
	 * @param array $token Token.
	 * @phpstan-param Item $token
	 */
	private function walk( array $token ): void {
		$name = $token['name'];

		switch ( $token['type'] ) {
			case 'boundary':
				$this->flush();
				return;

			case 'start':
				$ref = $this->names->add( $name );

				if ( in_array( $name, self::INLINE, true ) || in_array( $name, self::INLINE_VOID, true ) ) {
					$token['ref'] = $ref;
					$this->attributes( $token, $ref, false, null );
					$this->run[] = $token;
					return;
				}

				$this->flush();
				$this->close_implied( $name, $token['start'] );

				$structure = null !== $this->options->structure && ( $this->options->structure )( $token );

				if ( $token['self_closing'] || in_array( $name, self::VOID, true ) ) {
					if ( $this->needs_unit() ) {
						$this->add_unit( $ref, 'other', $token['start'], $token['end'], $name );
					}

					$this->attributes( $token, $ref, $structure, $ref );
					return;
				}

				// A text container outside every unit is a unit of its own.
				$unit = ( isset( self::UNITS[ $name ] ) && ( $this->options->top_level_units || count( $this->stack ) > 0 ) )
					|| ( in_array( $name, self::TEXT_CONTAINERS, true ) && '' === $this->current_unit() );

				$this->stack[] = array(
					'name'  => $name,
					'ref'   => $ref,
					'start' => $token['start'],
					'unit'  => $unit,
					'runs'  => 0,
				);

				$this->container_drafts[] = array(
					'ref'      => $ref,
					'position' => $token['end'],
				);

				$this->attributes( $token, $ref, $structure, $ref );
				return;

			case 'end':
				if ( in_array( $name, self::INLINE, true ) ) {
					$this->run[] = $token;
					return;
				}

				$this->flush();

				foreach ( array_reverse( $this->stack ) as $element ) {
					if ( $element['name'] === $name ) {
						$top = $this->stack[ count( $this->stack ) - 1 ]['name'];

						while ( $top !== $name ) {
							$this->close_top( $token['start'] );
							$top = $this->stack[ count( $this->stack ) - 1 ]['name'];
						}

						$this->close_top( $token['end'], false );
						return;
					}
				}
				return;

			case 'opaque':
				$ref          = $this->names->add( $name );
				$token['ref'] = $ref;
				$this->attributes( $token, $ref, in_array( $name, self::OPAQUE_WITHOUT_ATTRIBUTES, true ), null );

				if ( 'pre' === $name ) {
					$this->flush();
					$this->close_implied( $name, $token['start'] );

					if ( $this->options->top_level_units || array() !== $this->stack ) {
						$this->add_unit( $ref, 'code', $token['start'], $token['end'] );
					}
					return;
				}

				$this->run[] = $token;
				return;

			default:
				$this->run[] = $token;
		}//end switch
	}

	/**
	 * Close open elements that the start tag closes implicitly.
	 *
	 * @param string $name     Start tag name.
	 * @param int    $position Where the start tag begins.
	 */
	private function close_implied( string $name, int $position ): void {
		while ( array() !== $this->stack ) {
			$top = $this->stack[ count( $this->stack ) - 1 ]['name'];

			if ( 'p' === $top || in_array( $name, self::IMPLIED_END[ $top ] ?? array(), true ) ) {
				$this->close_top( $position );
				continue;
			}

			return;
		}
	}

	/**
	 * Close the innermost open element.
	 *
	 * @param int  $end     Where it ends: after its end tag, or where the next tag begins.
	 * @param bool $implied Whether it ends without an end tag; trailing spacing is then left outside.
	 */
	private function close_top( int $end, bool $implied = true ): void {
		$element = array_pop( $this->stack );

		if ( null === $element || ( ! $element['unit'] && ! $this->options->top_level_units ) ) {
			return;
		}

		if ( $implied ) {
			while ( $end > $element['start'] && ctype_space( $this->html[ $end - 1 ] ) ) {
				--$end;
			}
		}

		$kind = self::UNITS[ $element['name'] ] ?? null;

		$this->add_unit( $element['ref'], $kind ?? ( $element['unit'] ? 'other' : Unit::KIND_WRAPPER ), $element['start'], $end, null === $kind ? $element['name'] : '' );
	}

	/**
	 * The innermost open element, which contains whatever starts now; null at the root.
	 *
	 * @return array{0:string,1:int}|null
	 */
	private function container_ref(): ?array {
		$top = end( $this->stack );

		return false === $top ? null : $top['ref'];
	}

	/**
	 * The unit whatever starts now belongs to: the innermost open unit
	 * element, else the scope's fallback unit, else an empty string.
	 *
	 * @return array{0:string,1:int}|string
	 */
	private function current_unit(): array|string {
		foreach ( array_reverse( $this->stack ) as $element ) {
			if ( $element['unit'] ) {
				return $element['ref'];
			}
		}

		return $this->options->fallback_unit;
	}

	/**
	 * Whether what starts now has no unit to belong to but should have one:
	 * it stands between the units at the top or in an element around them.
	 *
	 * @return bool
	 */
	private function needs_unit(): bool {
		$unit = $this->current_unit();

		return ! is_array( $unit ) && ( '' === $unit || $this->options->top_level_units );
	}

	/**
	 * Add a unit.
	 *
	 * @param array{0:string,1:int} $ref   Element reference.
	 * @param string                $kind  Unit kind.
	 * @param int                   $start Where it starts.
	 * @param int                   $end   Where it ends.
	 * @param string                $name  Its name when that is not its kind.
	 */
	private function add_unit( array $ref, string $kind, int $start, int $end, string $name = '' ): void {
		$this->unit_drafts[] = array(
			'ref'       => $ref,
			'kind'      => $kind,
			'name'      => $name,
			'container' => $this->container_ref(),
			'start'     => $start,
			'end'       => $end,
		);
	}

	/**
	 * Segments for the translatable attributes of a tag.
	 *
	 * @param array                      $token     Start tag or opaque element.
	 * @param array{0:string,1:int}      $ref       Element reference.
	 * @param bool                       $structure Whether its attributes are never translated.
	 * @param array{0:string,1:int}|null $own       The unit they belong to outside any other; null inside a run, which becomes one.
	 * @phpstan-param Item $token
	 */
	private function attributes( array $token, array $ref, bool $structure, ?array $own ): void {
		if ( $structure ) {
			return;
		}

		$unit  = $this->current_unit();
		$loose = $this->needs_unit();

		if ( $loose ) {
			$unit = $own ?? '';
		}

		foreach ( $token['attributes'] as $attribute ) {
			if ( ! in_array( $attribute['name'], self::ATTRIBUTES, true ) ) {
				continue;
			}

			$text = self::decode( substr( $this->html, $attribute['start'], $attribute['end'] - $attribute['start'] ) );

			if ( ! self::has_words( $text ) || self::has_markers( $text ) ) {
				continue;
			}

			if ( $loose && null === $own ) {
				$this->loose[] = count( $this->drafts );
			}

			$this->drafts[] = array(
				'ref'     => $ref,
				'suffix'  => '/@' . $attribute['name'],
				'unit'    => $unit,
				'segment' => new Segment(
					'',
					'alt' === $attribute['name'] || 'img' === $token['name'] ? Segment::KIND_IMAGE_TEXT : Segment::KIND_FIELD,
					$this->options->field,
					$text,
					SegmentHash::of( $text ),
					$attribute['start'],
					$attribute['end'],
					$attribute['quoted'] ? Destination::HtmlAttribute : Destination::HtmlUnquotedAttribute
				),
			);
		}//end foreach
	}

	/**
	 * Turn the collected inline items into segments.
	 */
	private function flush(): void {
		$run         = $this->run;
		$loose       = $this->loose;
		$this->run   = array();
		$this->loose = array();

		if ( array() === $run ) {
			return;
		}

		$owner = end( $this->stack );
		$bare  = false === $owner || ! in_array( $owner['name'], self::TEXT_CONTAINERS, true );
		$quote = false;

		foreach ( $this->stack as $element ) {
			$quote = $quote || 'blockquote' === $element['name'];
		}

		foreach ( $this->pieces( $run, $bare ) as $piece ) {
			$unit = $this->piece( $piece, $bare, $quote );

			if ( null === $unit ) {
				continue;
			}

			foreach ( $loose as $index ) {
				$start = $this->drafts[ $index ]['segment']->start;

				if ( $start >= $piece[0]['start'] && $start < $piece[ count( $piece ) - 1 ]['end'] ) {
					$this->drafts[ $index ]['unit'] = $unit;
				}
			}
		}
	}

	/**
	 * Cut a run into pieces: at blank lines when it is not inside a text
	 * container (as `wpautop` would), and at inline tags that do not pair up
	 * inside it.
	 *
	 * @param array $run  Items.
	 * @param bool  $bare Whether the run is outside text containers.
	 * @phpstan-param list<Item> $run
	 * @return list<list<Item>>
	 */
	private function pieces( array $run, bool $bare ): array {
		$items = array();

		foreach ( $run as $item ) {
			$raw = 'text' === $item['type'] ? substr( $this->html, $item['start'], $item['end'] - $item['start'] ) : '';

			if ( $bare && preg_match_all( '/\r?\n[ \t]*\r?\n\s*/', $raw, $breaks, PREG_OFFSET_CAPTURE ) > 0 ) {
				$offset = $item['start'];

				foreach ( $breaks[0] as $break ) {
					$items[] = self::item( 'text', $offset, $item['start'] + $break[1] );
					$items[] = self::item( 'break', $item['start'] + $break[1], $item['start'] + $break[1] + strlen( $break[0] ) );
					$offset  = $item['start'] + $break[1] + strlen( $break[0] );
				}

				$items[] = self::item( 'text', $offset, $item['end'] );
				continue;
			}

			$items[] = $item;
		}

		// Pair inline tags; unpaired ones split the run.
		$open     = array();
		$unpaired = array();

		foreach ( $items as $index => $item ) {
			$name = $this->pair_name( $item );

			if ( null === $name ) {
				continue;
			}

			if ( 'start' === $item['type'] || 'sc_open' === $item['type'] ) {
				$open[] = array( $name, $index );
				continue;
			}

			$found = null;

			for ( $i = count( $open ) - 1; $i >= 0; $i-- ) {
				if ( $open[ $i ][0] === $name ) {
					$found = $i;
					break;
				}
			}

			if ( null === $found ) {
				$unpaired[ $index ] = true;
				continue;
			}

			for ( $i = count( $open ) - 1; $i > $found; $i-- ) {
				$unpaired[ $open[ $i ][1] ] = true;
			}

			$open = array_slice( $open, 0, $found );
		}//end foreach

		foreach ( $open as $left ) {
			$unpaired[ $left[1] ] = true;
		}

		$pieces  = array();
		$current = array();

		foreach ( $items as $index => $item ) {
			if ( 'break' === $item['type'] || isset( $unpaired[ $index ] ) ) {
				$pieces[] = $current;
				$current  = array();
				continue;
			}

			$current[] = $item;
		}

		$pieces[] = $current;

		return array_values( array_filter( $pieces, static fn ( array $piece ): bool => array() !== $piece ) );
	}

	/**
	 * The name an item pairs by, or null for items that stand alone.
	 *
	 * @param array $item Item.
	 * @phpstan-param Item $item
	 * @return string|null
	 */
	private function pair_name( array $item ): ?string {
		if ( ( 'start' === $item['type'] && ! in_array( $item['name'], self::INLINE_VOID, true ) && ! $item['self_closing'] ) || 'end' === $item['type'] ) {
			return $item['name'];
		}

		if ( 'sc_open' === $item['type'] || 'sc_close' === $item['type'] ) {
			return '[' . $item['name'];
		}

		return null;
	}

	/**
	 * Make a segment from one piece of a run. Outside any unit, the piece is
	 * a unit too, also when it only shows something, such as an image.
	 *
	 * @param array $piece Items.
	 * @param bool  $bare  Whether the piece is outside text containers.
	 * @param bool  $quote Whether the piece is inside a quote.
	 * @phpstan-param list<Item> $piece
	 * @return array{0:string,1:int}|string|null The unit it belongs to; null when it is empty.
	 */
	private function piece( array $piece, bool $bare, bool $quote ): array|string|null {
		// Spacing at either end stays outside the segment.
		while ( array() !== $piece && 'text' === $piece[0]['type'] ) {
			$text  = substr( $this->html, $piece[0]['start'], $piece[0]['end'] - $piece[0]['start'] );
			$start = $piece[0]['start'] + strlen( $text ) - strlen( ltrim( $text ) );

			if ( $start < $piece[0]['end'] ) {
				$piece[0]['start'] = $start;
				break;
			}

			array_shift( $piece );
		}

		$last = count( $piece ) - 1;

		while ( $last >= 0 && 'text' === $piece[ $last ]['type'] ) {
			$text = substr( $this->html, $piece[ $last ]['start'], $piece[ $last ]['end'] - $piece[ $last ]['start'] );
			$end  = $piece[ $last ]['start'] + strlen( rtrim( $text ) );

			if ( $end > $piece[ $last ]['start'] ) {
				$piece[ $last ]['end'] = $end;
				break;
			}

			array_pop( $piece );
			--$last;
		}

		if ( array() === $piece ) {
			return null;
		}

		$text         = '';
		$placeholders = array();
		$markup       = array();
		$numbers      = array();
		$open         = array();
		$words        = false;

		foreach ( $piece as $index => $item ) {
			$type = $item['type'];

			if ( 'text' === $type ) {
				$raw     = substr( $this->html, $item['start'], $item['end'] - $item['start'] );
				$decoded = self::decode( $raw );

				if ( ! self::has_markers( $decoded ) ) {
					$text .= $decoded;
					$words = $words || self::has_words( $decoded );
					continue;
				}

				$type = 'single';
			}

			$name = $this->pair_name( $item );

			if ( null !== $name && ( 'start' === $type || 'sc_open' === $type ) ) {
				$number            = count( $numbers ) + 1;
				$numbers[ $index ] = $number;
				$open[]            = array( $name, $number, $item );
				$text             .= '<' . $number . '>';
				continue;
			}

			if ( null !== $name ) {
				for ( $i = count( $open ) - 1; $i >= 0; $i-- ) {
					if ( $open[ $i ][0] === $name ) {
						list( , $number, $opening ) = $open[ $i ];
						array_splice( $open, $i, 1 );

						$placeholders[ $number ] = new Placeholder( $number, true, $opening['start'], $opening['end'], $item['start'], $item['end'], $this->hash_markup( $opening ) . "\x1F" . $this->hash_markup( $item ) );
						$markup[ $number ]       = $placeholders[ $number ]->markup;
						$text                   .= '</' . $number . '>';
						break;
					}
				}
				continue;
			}

			$number                  = count( $numbers ) + 1;
			$numbers[ $index ]       = $number;
			$placeholders[ $number ] = new Placeholder( $number, false, $item['start'], $item['end'], -1, -1, $this->hash_markup( $item ) );
			$markup[ $number ]       = $placeholders[ $number ]->markup;
			$text                   .= '<' . $number . '/>';
		}//end foreach

		$start = $piece[0]['start'];
		$end   = $piece[ count( $piece ) - 1 ]['end'];

		if ( ! $words ) {
			if ( ! $bare || ! $this->needs_unit() ) {
				return $this->current_unit();
			}

			$images = array_values( array_filter( $piece, static fn ( array $item ): bool => 'img' === $item['name'] ) );
			$known  = array_values( array_filter( $piece, static fn ( array $item ): bool => isset( $item['ref'] ) && 'end' !== $item['type'] ) );
			$ref    = $images[0]['ref'] ?? $known[0]['ref'] ?? $this->names->add( 'other' );
			$this->add_unit( $ref, array() === $images ? 'other' : 'image', $start, $end, 'text' );

			return $ref;
		}

		ksort( $placeholders );

		if ( $bare ) {
			$ref  = $this->names->add( 'text' );
			$unit = $this->current_unit();

			if ( $this->needs_unit() ) {
				$unit = $ref;
				$this->add_unit( $ref, 'paragraph', $start, $end, 'text' );
			}

			$kind   = $quote ? Segment::KIND_QUOTE : Segment::KIND_PARAGRAPH;
			$suffix = '';
		} else {
			$owner  = $this->stack[ count( $this->stack ) - 1 ];
			$ref    = $owner['ref'];
			$runs   = $owner['runs'];
			$suffix = $runs > 0 ? '/+' . $runs : '';
			$kind   = self::kind( $owner['name'], $quote );
			$unit   = $this->current_unit();

			$this->stack[ count( $this->stack ) - 1 ]['runs'] = $runs + 1;
		}//end if

		$this->drafts[] = array(
			'ref'     => $ref,
			'suffix'  => $suffix,
			'unit'    => $unit,
			'segment' => new Segment( '', $kind, $this->options->field, $text, SegmentHash::of( $text, $markup ), $start, $end, Destination::HtmlText, $placeholders ),
		);

		return $unit;
	}

	/**
	 * The segment kind of a text container's text.
	 *
	 * @param string $name  Element name.
	 * @param bool   $quote Whether it is inside a quote.
	 * @return string
	 */
	private static function kind( string $name, bool $quote ): string {
		return match ( $name ) {
			'h1', 'h2', 'h3', 'h4', 'h5', 'h6' => Segment::KIND_HEADING,
			'li', 'dt', 'dd' => Segment::KIND_LIST_ITEM,
			'td', 'th' => Segment::KIND_TABLE_CELL,
			'caption', 'figcaption' => Segment::KIND_CAPTION,
			'blockquote' => Segment::KIND_QUOTE,
			default => $quote ? Segment::KIND_QUOTE : Segment::KIND_PARAGRAPH,
		};
	}

	/**
	 * An item's markup as hashed: translatable attribute values left out, so
	 * a changed image text changes only its own segment.
	 *
	 * @param array $item Item.
	 * @phpstan-param Item $item
	 * @return string
	 */
	private function hash_markup( array $item ): string {
		$markup = substr( $this->html, $item['start'], $item['end'] - $item['start'] );

		foreach ( array_reverse( $item['attributes'] ) as $attribute ) {
			if ( in_array( $attribute['name'], self::ATTRIBUTES, true ) ) {
				$markup = substr_replace( $markup, '', $attribute['start'] - $item['start'], $attribute['end'] - $attribute['start'] );
			}
		}

		return $markup;
	}

	/**
	 * Replace protected content in a token stream: shortcodes (whole, or
	 * their tags when translatable) and URLs and email addresses in text.
	 *
	 * @param array $tokens Tokens.
	 * @param int   $start  Range start.
	 * @param int   $end    Range end.
	 * @phpstan-param list<Token> $tokens
	 * @return list<Item>
	 */
	private function protect( array $tokens, int $start, int $end ): array {
		$special = array();

		foreach ( $this->protection->shortcodes( $this->html, $start, $end ) as $shortcode ) {
			$parts = $shortcode['translatable']
				? array(
					array( 'sc_open', $shortcode['start'], $shortcode['inner_start'], $shortcode['tag'] ),
					array( 'sc_close', $shortcode['inner_end'], $shortcode['end'], $shortcode['tag'] ),
				)
				: array( array( 'protected', $shortcode['start'], $shortcode['end'], $shortcode['tag'] ) );

			foreach ( $parts as $part ) {
				if ( ! self::in_text( $tokens, $part[1] ) || ! self::in_text( $tokens, $part[2] - 1 ) ) {
					continue 2;
				}
			}

			foreach ( $parts as $part ) {
				$special[] = $part;
			}
		}

		usort( $special, static fn ( array $a, array $b ): int => $a[1] <=> $b[1] );

		$output = array();
		$skip   = $start;
		$next   = 0;

		foreach ( $tokens as $token ) {
			if ( $token['end'] <= $skip ) {
				continue;
			}

			if ( 'text' !== $token['type'] ) {
				$output[] = $token;
				continue;
			}

			$cursor = max( $token['start'], $skip );

			while ( isset( $special[ $next ] ) && $special[ $next ][1] < $token['end'] ) {
				list( $type, $from, $to, $name ) = $special[ $next ];
				++$next;

				$output   = array_merge( $output, $this->text_with_addresses( $cursor, $from ) );
				$item     = self::item( $type, $from, $to );
				$output[] = array_merge( $item, array( 'name' => $name ) );
				$cursor   = $to;
				$skip     = $to;

				if ( $to > $token['end'] ) {
					break;
				}
			}

			if ( $cursor < $token['end'] ) {
				$output = array_merge( $output, $this->text_with_addresses( $cursor, $token['end'] ) );
			}
		}//end foreach

		return $output;
	}

	/**
	 * Text items for a range, with URLs and email addresses as protected items.
	 *
	 * @param int $start Start offset.
	 * @param int $end   End offset.
	 * @return list<Item>
	 */
	private function text_with_addresses( int $start, int $end ): array {
		$items     = array();
		$protected = Protection::addresses( $this->html, $start, $end );

		// Text that reads as a placeholder marker (`&lt;1&gt;`) is protected too.
		if ( preg_match_all( '~(?:<|&lt;|&#0*60;|&#x0*3c;)/?[1-9][0-9]{0,3}/?(?:>|&gt;|&#0*62;|&#x0*3e;)~i', substr( $this->html, $start, $end - $start ), $markers, PREG_OFFSET_CAPTURE ) > 0 ) {
			foreach ( $markers[0] as $marker ) {
				$protected[] = array( $start + $marker[1], $start + $marker[1] + strlen( $marker[0] ) );
			}

			usort( $protected, static fn ( array $a, array $b ): int => $a[0] <=> $b[0] );
		}

		foreach ( $protected as $address ) {
			if ( $address[0] < $start ) {
				continue;
			}

			if ( $address[0] > $start ) {
				$items[] = self::item( 'text', $start, $address[0] );
			}

			$items[] = self::item( 'protected', $address[0], $address[1] );
			$start   = $address[1];
		}

		if ( $end > $start ) {
			$items[] = self::item( 'text', $start, $end );
		}

		return $items;
	}

	/**
	 * Fold opaque elements (code, scripts, embeds) into one item each.
	 *
	 * @param array $tokens Items.
	 * @phpstan-param list<Item> $tokens
	 * @return list<Item>
	 */
	private function collapse_opaque( array $tokens ): array {
		$output = array();
		$count  = count( $tokens );

		for ( $i = 0; $i < $count; $i++ ) {
			$token = $tokens[ $i ];

			if ( 'start' !== $token['type'] || $token['self_closing'] || ! in_array( $token['name'], self::OPAQUE, true ) ) {
				$output[] = $token;
				continue;
			}

			$depth = 0;
			$close = null;

			for ( $j = $i + 1; $j < $count; $j++ ) {
				if ( $tokens[ $j ]['name'] !== $token['name'] ) {
					continue;
				}

				if ( 'start' === $tokens[ $j ]['type'] && ! $tokens[ $j ]['self_closing'] ) {
					++$depth;
				} elseif ( 'end' === $tokens[ $j ]['type'] && 0 === $depth-- ) {
					$close = $j;
					break;
				}
			}

			$token['type'] = 'opaque';

			if ( null !== $close ) {
				$token['end'] = $tokens[ $close ]['end'];
				$i            = $close;
			}

			$output[] = $token;
		}//end for

		return $output;
	}

	/**
	 * Resolve keys and build the parts.
	 *
	 * @param int $root Where the scope's own content starts.
	 * @return Parts
	 */
	private function parts( int $root ): Parts {
		$parts = new Parts();
		$scope = $this->options->scope;

		foreach ( $this->drafts as $draft ) {
			$unit              = is_array( $draft['unit'] ) ? $this->names->path( $draft['unit'] ) : $draft['unit'];
			$parts->segments[] = $draft['segment']->with_key( $this->names->path( $draft['ref'] ) . $draft['suffix'] )->in_unit( $unit );
		}

		foreach ( $this->unit_drafts as $draft ) {
			$parts->units[] = new Unit(
				$this->names->path( $draft['ref'] ),
				$draft['kind'],
				null === $draft['container'] ? $scope : $this->names->path( $draft['container'] ),
				$draft['start'],
				$draft['end'],
				array(),
				$draft['name'],
				'text' === $draft['name']
			);
		}

		foreach ( $this->container_drafts as $draft ) {
			$parts->containers[ $this->names->path( $draft['ref'] ) ] = $draft['position'];
		}

		if ( $this->options->top_level_units ) {
			$parts->containers[ $scope ] = $root;
		}

		return $parts;
	}

	/**
	 * Whether an offset lies inside a text token.
	 *
	 * @param array $tokens Tokens.
	 * @param int   $offset Offset.
	 * @phpstan-param list<Token> $tokens
	 * @return bool
	 */
	private static function in_text( array $tokens, int $offset ): bool {
		foreach ( $tokens as $token ) {
			if ( $offset >= $token['start'] && $offset < $token['end'] ) {
				return 'text' === $token['type'];
			}
		}

		return false;
	}

	/**
	 * An item.
	 *
	 * @param string $type  Type.
	 * @param int    $start Start offset.
	 * @param int    $end   End offset.
	 * @return Item
	 */
	private static function item( string $type, int $start, int $end ): array {
		return array(
			'type'         => $type,
			'start'        => $start,
			'end'          => $end,
			'name'         => '',
			'attributes'   => array(),
			'self_closing' => false,
		);
	}

	/**
	 * HTML text decoded to plain characters.
	 *
	 * @param string $raw HTML text.
	 * @return string
	 */
	public static function decode( string $raw ): string {
		return html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8' );
	}

	/**
	 * Whether a text has a letter or a digit, so it is worth translating.
	 *
	 * @param string $text Text.
	 * @return bool
	 */
	public static function has_words( string $text ): bool {
		return 1 === preg_match( '/[\p{L}\p{N}]/u', $text );
	}

	/**
	 * Whether a text contains something that reads as a placeholder marker.
	 *
	 * @param string $text Text.
	 * @return bool
	 */
	public static function has_markers( string $text ): bool {
		return 1 === preg_match( '#</?[1-9][0-9]{0,3}/?>#', $text );
	}
}
