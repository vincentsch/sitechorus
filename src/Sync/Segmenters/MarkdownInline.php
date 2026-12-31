<?php
/**
 * Reads Markdown inline syntax.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync\Segmenters;

use SiteChorus\Sync\Protection;

/**
 * Splits Markdown inline text into text, paired markup (emphasis, links,
 * inline HTML elements) and protected items (inline code, autolinks, URLs,
 * email addresses, shortcodes, footnote references, images). Offsets are
 * positions in the text given, which is a paragraph's lines joined without
 * their container prefixes.
 *
 * @phpstan-type InlineItem array{type:string,start:int,end:int,value:string,pair:int,name:string,alt:array{0:int,1:int}|null,target:string,replace:string|null}
 * @phpstan-type Link array{label_end:int,end:int,target:string,replace:string|null}
 */
final class MarkdownInline {

	/**
	 * Characters a backslash escapes.
	 */
	private const ESCAPABLE = '!"#$%&\'()*+,-./:;<=>?@[\\]^_`{|}~';

	/**
	 * The text being read.
	 *
	 * @var string
	 */
	private string $text = '';

	/**
	 * URL and email ranges in the text, by start.
	 *
	 * @var array<int,int>
	 */
	private array $addresses = array();

	/**
	 * Shortcode ranges in the text, by start.
	 *
	 * @var array<int,array{start:int,end:int,tag:string,translatable:bool,inner_start:int,inner_end:int}>
	 */
	private array $shortcodes = array();

	/**
	 * Link reference definitions of the whole text: normalised label → destination.
	 *
	 * @var array<string,string>
	 */
	private array $definitions = array();

	/**
	 * Next pair number.
	 *
	 * @var int
	 */
	private int $pairs = 0;

	/**
	 * Create the reader.
	 *
	 * @param Protection $protection Rules for protected content.
	 */
	public function __construct( private readonly Protection $protection ) {
	}

	/**
	 * Items of a text.
	 *
	 * @param string               $text        Text.
	 * @param array<string,string> $definitions Link reference definitions of the document, by `label()`.
	 * @return list<InlineItem>
	 */
	public function items( string $text, array $definitions = array() ): array {
		$this->definitions = $definitions;
		$this->text        = $text;
		$this->pairs       = 0;
		$this->addresses   = array();
		$this->shortcodes  = array();

		foreach ( Protection::addresses( $text, 0, strlen( $text ) ) as $range ) {
			$this->addresses[ $range[0] ] = $range[1];
		}

		foreach ( $this->protection->shortcodes( $text, 0, strlen( $text ) ) as $shortcode ) {
			$this->shortcodes[ $shortcode['start'] ] = $shortcode;
		}

		return $this->pair_html( $this->parse( 0, strlen( $text ) ) );
	}

	/**
	 * Items between two offsets.
	 *
	 * @param int $from Start.
	 * @param int $to   End.
	 * @return list<InlineItem>
	 */
	private function parse( int $from, int $to ): array {
		$items = array();
		$text  = $this->text;
		$i     = $from;

		while ( $i < $to ) {
			$char = $text[ $i ];

			if ( isset( $this->addresses[ $i ] ) && $this->addresses[ $i ] <= $to ) {
				$items[] = self::item( 'single', $i, $this->addresses[ $i ] );
				$i       = $this->addresses[ $i ];
				continue;
			}

			if ( isset( $this->shortcodes[ $i ] ) && $this->shortcodes[ $i ]['end'] <= $to ) {
				$shortcode = $this->shortcodes[ $i ];

				if ( $shortcode['translatable'] ) {
					$pair    = ++$this->pairs;
					$items[] = self::item( 'open', $i, $shortcode['inner_start'], '', $pair );
					$items   = array_merge( $items, $this->parse( $shortcode['inner_start'], $shortcode['inner_end'] ) );
					$items[] = self::item( 'close', $shortcode['inner_end'], $shortcode['end'], '', $pair );
				} else {
					$items[] = self::item( 'single', $i, $shortcode['end'] );
				}

				$i = $shortcode['end'];
				continue;
			}

			if ( '\\' === $char && $i + 1 < $to && str_contains( self::ESCAPABLE, $text[ $i + 1 ] ) ) {
				$items[] = self::item( 'text', $i, $i + 2, $text[ $i + 1 ] );
				$i      += 2;
				continue;
			}

			if ( '`' === $char ) {
				$end = $this->code_span_end( $i, $to );

				if ( null !== $end ) {
					$items[] = self::item( 'single', $i, $end );
					$i       = $end;
					continue;
				}

				$run     = strspn( $text, '`', $i, $to - $i );
				$items[] = self::item( 'text', $i, $i + $run, str_repeat( '`', $run ) );
				$i      += $run;
				continue;
			}

			// An image, and with `%` one of Githuber MD's figures.
			if ( ( '!' === $char || '%' === $char ) && '[' === ( $text[ $i + 1 ] ?? '' ) ) {
				$link = $this->link( $i + 1, $to );

				if ( null !== $link ) {
					$item           = self::item( 'single', $i, $link['end'] );
					$item['target'] = $link['target'];

					// A reference named by the image text itself keeps that text.
					$item['alt'] = null === $link['replace'] ? array( $i + 2, $link['label_end'] ) : null;
					$items[]     = $item;
					$i           = $link['end'];
					continue;
				}
			}

			if ( '[' === $char ) {
				$close = '^' === ( $text[ $i + 1 ] ?? '' ) ? strpos( $text, ']', $i ) : false;

				// A footnote reference.
				if ( false !== $close && $close < $to ) {
					$items[] = self::item( 'single', $i, $close + 1 );
					$i       = $close + 1;
					continue;
				}

				$link = $this->link( $i, $to );

				if ( null !== $link ) {
					$pair             = ++$this->pairs;
					$items[]          = self::item( 'open', $i, $i + 1, '', $pair );
					$items            = array_merge( $items, $this->parse( $i + 1, $link['label_end'] ) );
					$close            = self::item( 'close', $link['label_end'], $link['end'], '', $pair );
					$close['target']  = $link['target'];
					$close['replace'] = $link['replace'];
					$items[]          = $close;
					$i                = $link['end'];
					continue;
				}
			}//end if

			if ( '<' === $char ) {
				$html = $this->inline_html( $i, $to );

				if ( null !== $html ) {
					$items[] = $html;
					$i       = $html['end'];
					continue;
				}
			}

			if ( '*' === $char || '_' === $char || '~' === $char ) {
				$emphasis = $this->emphasis( $i, $to );

				if ( null !== $emphasis ) {
					$pair    = ++$this->pairs;
					$items[] = self::item( 'open', $i, $i + $emphasis['length'], '', $pair );
					$items   = array_merge( $items, $this->parse( $i + $emphasis['length'], $emphasis['close'] ) );
					$items[] = self::item( 'close', $emphasis['close'], $emphasis['close'] + $emphasis['length'], '', $pair );
					$i       = $emphasis['close'] + $emphasis['length'];
					continue;
				}

				$run     = strspn( $text, $char, $i, $to - $i );
				$items[] = self::item( 'text', $i, $i + $run, str_repeat( $char, $run ) );
				$i      += $run;
				continue;
			}

			if ( '&' === $char && 1 === preg_match( '/\G&(?:#[0-9]{1,7}|#[xX][0-9a-fA-F]{1,6}|[A-Za-z][A-Za-z0-9]{1,31});/', $text, $match, 0, $i ) ) {
				$items[] = self::item( 'text', $i, $i + strlen( $match[0] ), html_entity_decode( $match[0], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
				$i      += strlen( $match[0] );
				continue;
			}

			// Plain text up to the next character that may start syntax.
			$length  = max( 1, strcspn( $text, '\\`!%[<*_~&', $i + 1, $to - $i - 1 ) + 1 );
			$length  = $this->stop_before_protected( $i, $length );
			$items[] = self::item( 'text', $i, $i + $length, substr( $text, $i, $length ) );
			$i      += $length;
		}//end while

		return self::merge_text( $items );
	}

	/**
	 * Shorten a plain text run so it ends where an address or shortcode starts.
	 *
	 * @param int $start  Start.
	 * @param int $length Proposed length.
	 * @return int
	 */
	private function stop_before_protected( int $start, int $length ): int {
		foreach ( array_merge( array_keys( $this->addresses ), array_keys( $this->shortcodes ) ) as $protected ) {
			if ( $protected > $start && $protected < $start + $length ) {
				$length = $protected - $start;
			}
		}

		return $length;
	}

	/**
	 * Where a code span starting at an offset ends, or null.
	 *
	 * @param int $start Offset of the first backtick.
	 * @param int $to    Limit.
	 * @return int|null
	 */
	private function code_span_end( int $start, int $to ): ?int {
		$run    = strspn( $this->text, '`', $start, $to - $start );
		$offset = $start + $run;

		while ( $offset < $to ) {
			$next = strpos( $this->text, str_repeat( '`', $run ), $offset );

			if ( false === $next || $next + $run > $to ) {
				return null;
			}

			$length = strspn( $this->text, '`', $next, $to - $next );

			if ( $length === $run ) {
				return $next + $run;
			}

			$offset = $next + $length;
		}

		return null;
	}

	/**
	 * A link or image label with its destination or reference. For a
	 * reference link, `target` is the destination its definition names (so a
	 * changed definition changes the hash), and when the label itself is the
	 * reference (`[guide][]` or `[guide]`), `replace` is the closing markup
	 * that keeps naming it once the label is translated (`][guide]`). As
	 * Githuber MD reads them, there may be space before the reference, and
	 * parentheses in a quoted title.
	 *
	 * @param int $start Offset of `[`.
	 * @param int $to    Limit.
	 * @return Link|null
	 */
	private function link( int $start, int $to ): ?array {
		$text   = $this->text;
		$depth  = 0;
		$offset = $start;
		$label  = null;

		while ( $offset < $to ) {
			$char = $text[ $offset ];

			if ( '\\' === $char ) {
				$offset += 2;
				continue;
			}

			if ( '`' === $char ) {
				$offset = $this->code_span_end( $offset, $to ) ?? $offset + 1;
				continue;
			}

			if ( '[' === $char ) {
				++$depth;
			} elseif ( ']' === $char && 0 === --$depth ) {
				$label = $offset;
				break;
			}

			++$offset;
		}//end while

		if ( null === $label ) {
			return null;
		}

		$raw   = substr( $text, $start + 1, $label - $start - 1 );
		$after = $text[ $label + 1 ] ?? '';

		if ( '(' !== $after && '[' !== $after ) {
			if ( 1 === preg_match( '/\G\s+\[(.*?)\]/', $text, $match, 0, $label + 1 ) && $label + 1 + strlen( $match[0] ) <= $to ) {
				$target = $this->definitions[ self::label( '' === $match[1] ? $raw : $match[1] ) ] ?? null;

				return null === $target ? null : array(
					'label_end' => $label,
					'end'       => $label + 1 + strlen( $match[0] ),
					'target'    => $target,
					'replace'   => '' === $match[1] ? '][' . $raw . ']' : null,
				);
			}

			// A shortcut reference: `[guide]` with a definition of "guide".
			$target = $this->definitions[ self::label( $raw ) ] ?? null;

			return null === $target ? null : array(
				'label_end' => $label,
				'end'       => $label + 1,
				'target'    => $target,
				'replace'   => '][' . $raw . ']',
			);
		}//end if

		if ( '(' === $after ) {
			if ( 1 === preg_match( '/\G\(\s*+(?:[^ ()]++|\([^ )]+\))++ +(?:"[^"]*+"|\'[^\']*+\')\s*+\)/', $text, $match, 0, $label + 1 ) && $label + 1 + strlen( $match[0] ) <= $to ) {
				return array(
					'label_end' => $label,
					'end'       => $label + 1 + strlen( $match[0] ),
					'target'    => '',
					'replace'   => null,
				);
			}

			$depth = 0;

			for ( $offset = $label + 1; $offset < $to; $offset++ ) {
				$char = $text[ $offset ];

				if ( '\\' === $char ) {
					++$offset;
				} elseif ( '(' === $char ) {
					++$depth;
				} elseif ( ')' === $char && 0 === --$depth ) {
					return array(
						'label_end' => $label,
						'end'       => $offset + 1,
						'target'    => '',
						'replace'   => null,
					);
				}
			}

			return null;
		}//end if

		$close = strpos( $text, ']', $label + 1 );

		if ( false === $close || $close >= $to ) {
			return null;
		}

		$reference = substr( $text, $label + 2, $close - $label - 2 );
		$collapsed = '' === trim( $reference );

		return array(
			'label_end' => $label,
			'end'       => $close + 1,
			'target'    => $this->definitions[ self::label( $collapsed ? $raw : $reference ) ] ?? '',
			'replace'   => $collapsed ? '][' . $raw . ']' : null,
		);
	}

	/**
	 * A link label as references match it: case-insensitive, spacing collapsed.
	 *
	 * @param string $label Label.
	 * @return string
	 */
	public static function label( string $label ): string {
		return mb_strtolower( trim( (string) preg_replace( '/\s+/u', ' ', $label ) ) );
	}

	/**
	 * Inline HTML at an offset: a tag, a comment, or an autolink.
	 *
	 * @param int $start Offset of `<`.
	 * @param int $to    Limit.
	 * @return InlineItem|null
	 */
	private function inline_html( int $start, int $to ): ?array {
		$rest = substr( $this->text, $start, $to - $start );

		if ( 1 === preg_match( '~^<(?:[A-Za-z][A-Za-z0-9+.-]{1,31}:[^\s<>]*|[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)+)>~', $rest, $match ) ) {
			return self::item( 'single', $start, $start + strlen( $match[0] ) );
		}

		if ( str_starts_with( $rest, '<!--' ) ) {
			$close = strpos( $rest, '-->' );

			return false === $close ? null : self::item( 'single', $start, $start + $close + 3 );
		}

		if ( 1 !== preg_match( '~^<(/?)([A-Za-z][A-Za-z0-9-]*)(?:\s+[^\s"\'>/=]+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+))?)*\s*(/?)>~', $rest, $match ) ) {
			return null;
		}

		$name = strtolower( $match[2] );
		$type = '' !== $match[1] ? 'html_close' : ( '' !== $match[3] || in_array( $name, HtmlSegmenter::INLINE_VOID, true ) ? 'single' : 'html_open' );

		// Code, scripts, embeds and other opaque elements are protected whole, as in HTML.
		if ( 'html_open' === $type && in_array( $name, HtmlSegmenter::OPAQUE, true ) && 1 === preg_match( '~</' . preg_quote( $name, '~' ) . '\s*>~i', $rest, $close, PREG_OFFSET_CAPTURE, strlen( $match[0] ) ) ) {
			return self::item( 'single', $start, $start + (int) $close[0][1] + strlen( $close[0][0] ) );
		}

		return self::item( $type, $start, $start + strlen( $match[0] ), '', 0, $name );
	}

	/**
	 * Emphasis, strong emphasis or strikethrough starting at an offset.
	 *
	 * @param int $start Offset of the delimiter.
	 * @param int $to    Limit.
	 * @return array{length:int,close:int}|null
	 */
	private function emphasis( int $start, int $to ): ?array {
		$text   = $this->text;
		$char   = $text[ $start ];
		$length = min( 3, strspn( $text, $char, $start, $to - $start ) );

		if ( '~' === $char && 2 !== $length ) {
			return null;
		}

		$before = $start > 0 ? $text[ $start - 1 ] : ' ';
		$after  = $text[ $start + $length ] ?? ' ';

		if ( ctype_space( $after ) || ( '_' === $char && ctype_alnum( $before ) ) ) {
			return null;
		}

		$offset = $start + $length;

		while ( $offset < $to ) {
			if ( '\\' === $text[ $offset ] ) {
				$offset += 2;
				continue;
			}

			if ( '`' === $text[ $offset ] ) {
				$offset = $this->code_span_end( $offset, $to ) ?? $offset + 1;
				continue;
			}

			if ( $text[ $offset ] === $char ) {
				$run      = strspn( $text, $char, $offset, $to - $offset );
				$previous = $text[ $offset - 1 ];
				$next     = $text[ $offset + $run ] ?? ' ';

				if ( $run === $length && $offset > $start + $length && ! ctype_space( $previous ) && ! ( '_' === $char && ctype_alnum( $next ) ) ) {
					return array(
						'length' => $length,
						'close'  => $offset,
					);
				}

				$offset += $run;
				continue;
			}

			++$offset;
		}//end while

		return null;
	}

	/**
	 * Pair inline HTML tags by name; tags without a partner stand alone.
	 *
	 * @param array $items Items.
	 * @phpstan-param list<InlineItem> $items
	 * @return list<InlineItem>
	 */
	private function pair_html( array $items ): array {
		$open = array();

		foreach ( $items as $index => $item ) {
			if ( 'html_open' === $item['type'] ) {
				$open[] = $index;
				continue;
			}

			if ( 'html_close' !== $item['type'] ) {
				continue;
			}

			for ( $i = count( $open ) - 1; $i >= 0; $i-- ) {
				if ( $items[ $open[ $i ] ]['name'] === $item['name'] ) {
					$pair                 = ++$this->pairs;
					$items[ $open[ $i ] ] = self::retype( $items[ $open[ $i ] ], 'open', $pair );
					$items[ $index ]      = self::retype( $item, 'close', $pair );
					$open                 = array_slice( $open, 0, $i );
					continue 2;
				}
			}
		}

		foreach ( $items as $index => $item ) {
			if ( 'html_open' === $item['type'] || 'html_close' === $item['type'] ) {
				$items[ $index ] = self::retype( $item, 'single', 0 );
			}
		}

		return $items;
	}

	/**
	 * Join neighbouring text items.
	 *
	 * @param array $items Items.
	 * @phpstan-param list<InlineItem> $items
	 * @return list<InlineItem>
	 */
	private static function merge_text( array $items ): array {
		$merged = array();

		foreach ( $items as $item ) {
			$last = count( $merged ) - 1;

			if ( 'text' === $item['type'] && $last >= 0 && 'text' === $merged[ $last ]['type'] && $merged[ $last ]['end'] === $item['start'] ) {
				$merged[ $last ] = self::item( 'text', $merged[ $last ]['start'], $item['end'], $merged[ $last ]['value'] . $item['value'] );
				continue;
			}

			$merged[] = $item;
		}

		return array_values( $merged );
	}

	/**
	 * An item with another type and pair number.
	 *
	 * @param array  $item Item.
	 * @param string $type New type.
	 * @param int    $pair Pair number.
	 * @phpstan-param InlineItem $item
	 * @return InlineItem
	 */
	private static function retype( array $item, string $type, int $pair ): array {
		$changed            = self::item( $type, $item['start'], $item['end'], $item['value'], $pair, $item['name'] );
		$changed['alt']     = $item['alt'];
		$changed['target']  = $item['target'];
		$changed['replace'] = $item['replace'];

		return $changed;
	}

	/**
	 * An item.
	 *
	 * @param string $type  `text`, `open`, `close`, `single`, `html_open` or `html_close`.
	 * @param int    $start Start.
	 * @param int    $end   End.
	 * @param string $value Text value.
	 * @param int    $pair  Pair number of an opening or closing item.
	 * @param string $name  HTML tag name.
	 * @return InlineItem
	 */
	private static function item( string $type, int $start, int $end, string $value = '', int $pair = 0, string $name = '' ): array {
		return array(
			'type'    => $type,
			'start'   => $start,
			'end'     => $end,
			'value'   => $value,
			'pair'    => $pair,
			'name'    => $name,
			'alt'     => null,
			'target'  => '',
			'replace' => null,
		);
	}
}
