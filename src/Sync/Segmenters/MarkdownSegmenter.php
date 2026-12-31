<?php
/**
 * Segments Markdown.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync\Segmenters;

use SiteChorus\Sync\Destination;
use SiteChorus\Sync\Placeholder;
use SiteChorus\Sync\Protection;
use SiteChorus\Sync\Segment;
use SiteChorus\Sync\SegmentedContent;
use SiteChorus\Sync\SegmentHash;
use SiteChorus\Sync\Unit;

/**
 * Segments Markdown as Githuber MD stores it: paragraphs, headings, list
 * items, table cells, blockquotes, link texts and image texts. Fenced and
 * indented code blocks and inline code are never translated; link targets
 * and image addresses are protected.
 *
 * Lines are read with offsets. Inside a blockquote or a list item, each line
 * starts after the container's prefix (`> ` or an indent), and a segment
 * that spans lines remembers that prefix, so new text gets it back after
 * every line break.
 *
 * Keys: top-level blocks are `md/<n>`; a paragraph's text `md/<n>/p`, a
 * heading's `md/<n>/h2`; list items `md/<n>/li/<i>` (with blocks inside an
 * item at `md/<n>/li/<i>/<k>`); table rows `md/<n>/tr/<r>` and cells
 * `md/<n>/tr/<r>/td/<c>` (`th` in the header row); blocks in a quote
 * `md/<n>/<k>`; image texts `<key>/img/<i>/@alt`.
 *
 * @phpstan-import-type InlineItem from MarkdownInline
 * @phpstan-type Line array{start:int,content:int,end:int}
 * @phpstan-type Span array{line:int,start:int,end:int}
 */
final class MarkdownSegmenter implements Segmenter {

	/**
	 * Key of the content root.
	 */
	public const ROOT = 'md';

	/**
	 * HTML elements that start an HTML block.
	 */
	private const HTML_BLOCK = '~^ {0,3}<(?:/?(?:address|article|aside|blockquote|details|dialog|dd|div|dl|dt|fieldset|figcaption|figure|footer|form|h[1-6]|header|hr|li|main|nav|ol|p|pre|section|summary|table|tbody|td|tfoot|th|thead|tr|ul|iframe|script|style|video|audio|canvas)(?:[\s/>]|$)|!--)~i';

	/** A line that defines the address of a reference link: an address, then at most a title. Githuber MD shows any other line as text. */
	private const DEFINITION = '/^ {0,3}\[[^\]^][^\]]*\]:[ \t]*\S+(?:[ \t]+["\'(].+["\')])?[ \t]*$/';

	/**
	 * Content being segmented.
	 *
	 * @var string
	 */
	private string $content = '';

	/**
	 * Link reference definitions: normalised label → destination.
	 *
	 * @var array<string,string>
	 */
	private array $definitions = array();

	/**
	 * Parts found so far.
	 *
	 * @var Parts
	 */
	private Parts $parts;

	/**
	 * Create the segmenter.
	 *
	 * @param HtmlSegmenter  $html   For HTML blocks.
	 * @param MarkdownInline $inline Inline syntax reader.
	 */
	public function __construct( private readonly HtmlSegmenter $html, private readonly MarkdownInline $inline ) {
	}

	/**
	 * Build a segmenter with the given protection rules.
	 *
	 * @param Protection $protection Rules for protected content.
	 * @return self
	 */
	public static function with( Protection $protection ): self {
		return new self( new HtmlSegmenter( $protection ), new MarkdownInline( $protection ) );
	}

	/**
	 * Segment Markdown.
	 *
	 * @param string $content Markdown.
	 * @return SegmentedContent
	 */
	public function segment( string $content ): SegmentedContent {
		$this->content     = $content;
		$this->parts       = new Parts();
		$this->definitions = array();
		$lines             = $this->lines();

		// Reference links resolve against definitions anywhere in the document, but for those that a block of code shows.
		$text = preg_replace( '/^([ \t>]*(`{3,}|~{3,}))[^`\n]*\n.*?^[ \t>]*\2/ms', '', $content ) ?? $content;
		preg_match_all( '/^[ \t>]*\[((?:[^\]\\\\^]|\\\\.)(?:[^\]\\\\]|\\\\.)*)\]:[ \t]*(\S+(?:[ \t]+["\'(].+["\')])?)[ \t\r]*$/m', $text, $definitions, PREG_SET_ORDER );

		foreach ( $definitions as $definition ) {
			$this->definitions[ MarkdownInline::label( $definition[1] ) ] ??= $definition[2];
		}

		$first = 0;

		foreach ( $lines as $line ) {
			if ( ! $this->is_blank( $line ) ) {
				$first = $line['content'];
				break;
			}
		}

		$this->parts->containers[ self::ROOT ] = $first;
		$this->blocks( $lines, self::ROOT, '', false, null );

		return $this->parts->content( $content, "\n\n", '/^[\s>]*$/' );
	}

	/**
	 * Read the blocks of a list of lines.
	 *
	 * @param array       $lines  Lines, each starting after the container's prefix.
	 * @param string      $path   Key of the container.
	 * @param string      $prefix What precedes each line's content in the stored text.
	 * @param bool        $quote  Whether the lines are inside a quote.
	 * @param string|null $item   Key of the list item the lines belong to, if any.
	 * @phpstan-param list<Line> $lines
	 */
	private function blocks( array $lines, string $path, string $prefix, bool $quote, ?string $item ): void {
		$count = count( $lines );
		$index = 0;
		$block = 0;

		while ( $index < $count ) {
			$line = $lines[ $index ];

			if ( $this->is_blank( $line ) ) {
				++$index;
				continue;
			}

			$text = $this->text( $line );
			$key  = $path . '/' . $block;

			if ( 1 === preg_match( '/^( {0,3})(`{3,}|~{3,})/', $text, $fence ) ) {
				$end     = $index + 1;
				$closing = '/^ {0,3}' . preg_quote( $fence[2][0], '/' ) . '{' . strlen( $fence[2] ) . ',}\s*$/';

				while ( $end < $count && 1 !== preg_match( $closing, $this->text( $lines[ $end ] ) ) ) {
					++$end;
				}

				$end = min( $end + 1, $count );
				$this->unit( $key, 'code', $path, $lines[ $index ], $lines[ $end - 1 ], $prefix );
			} elseif ( self::indent( $text ) >= 4 ) {
				$end = $index + 1;

				while ( $end < $count && ( $this->is_blank( $lines[ $end ] ) || self::indent( $this->text( $lines[ $end ] ) ) >= 4 ) ) {
					++$end;
				}

				while ( $end > $index + 1 && $this->is_blank( $lines[ $end - 1 ] ) ) {
					--$end;
				}

				$this->unit( $key, 'code', $path, $lines[ $index ], $lines[ $end - 1 ], $prefix );
			} elseif ( 1 === preg_match( '/^( {0,3})(#{1,6})(?:[ \t]+|$)/', $text, $heading ) ) {
				$end   = $index + 1;
				$start = $line['content'] + strlen( $heading[0] );
				$close = $line['end'];

				if ( 1 === preg_match( '/(?:[ \t]+#+)?[ \t]*$/', $text, $closing, PREG_OFFSET_CAPTURE ) ) {
					$close = $line['content'] + max( strlen( $heading[0] ), (int) $closing[0][1] );
				}

				$this->unit( $key, 'heading', $path, $line, $line, $prefix );
				$this->text_segment(
					array(
						array(
							'line'  => $line['start'],
							'start' => $start,
							'end'   => $close,
						),
					),
					$key . '/h' . strlen( $heading[2] ),
					Segment::KIND_HEADING,
					$key,
					Destination::Markdown,
					$prefix
				);
			} elseif ( self::is_rule( $text ) ) {
				$end = $index + 1;
				$this->unit( $key, 'other', $path, $line, $line, $prefix );
			} elseif ( $index + 1 < $count && str_contains( $text, '|' ) && self::is_table_delimiter( $this->text( $lines[ $index + 1 ] ) ) ) {
				$end = $index + 2;

				while ( $end < $count && ! $this->is_blank( $lines[ $end ] ) && str_contains( $this->text( $lines[ $end ] ), '|' ) ) {
					++$end;
				}

				$this->table( array_slice( $lines, $index, $end - $index ), $key, $path, $quote, $prefix );
			} elseif ( 1 === preg_match( '/^ {0,3}>/', $text ) ) {
				$end   = $index;
				$inner = array();

				while ( $end < $count && ! $this->is_blank( $lines[ $end ] ) ) {
					$current = $this->text( $lines[ $end ] );

					if ( 1 === preg_match( '/^ {0,3}> ?/', $current, $marker ) ) {
						$inner[] = array(
							'start'   => $lines[ $end ]['start'],
							'content' => $lines[ $end ]['content'] + strlen( $marker[0] ),
							'end'     => $lines[ $end ]['end'],
						);
					} elseif ( $end > $index && ! $this->starts_block( $current ) ) {
						$inner[] = $lines[ $end ];
					} else {
						break;
					}

					++$end;
				}

				$this->unit( $key, 'quote', $path, $line, $lines[ $end - 1 ], $prefix );
				$this->parts->containers[ $key ] = null;
				$this->blocks( $inner, $key, $prefix . '> ', true, null );
			} elseif ( null !== self::list_marker( $text ) ) {
				$end = $this->list_block( $lines, $index, $key, $path, $prefix, $quote );
			} elseif ( 1 === preg_match( self::HTML_BLOCK, $text ) ) {
				$end = $index + 1;

				while ( $end < $count && ! $this->is_blank( $lines[ $end ] ) ) {
					++$end;
				}

				$this->unit( $key, 'html', $path, $line, $lines[ $end - 1 ], $prefix );

				if ( '' === $prefix ) {
					$parts = $this->html->segment(
						$this->content,
						array( array( $line['content'], $lines[ $end - 1 ]['end'] ) ),
						new HtmlScope( $key, 'content', false, $key )
					);

					$parts->units = array_map( static fn ( Unit $unit ): Unit => $unit->in_html_block(), $parts->units );
					$this->parts->merge( $parts );
				}
			} elseif ( 1 === preg_match( self::DEFINITION, $text ) ) {
				// A link reference definition: an address, never text.
				$end = $index + 1;
				$this->unit( $key, 'other', $path, $line, $line, $prefix );
			} else {
				$end = $this->paragraph( $lines, $index, $key, $path, $prefix, $quote, null !== $item && 0 === $block ? $item : null );
			}//end if

			$index = $end;
			++$block;
		}//end while
	}

	/**
	 * A paragraph (or setext heading, or footnote) from a line on.
	 *
	 * @param array       $lines  Lines.
	 * @param int         $index  First line.
	 * @param string      $key    Block key.
	 * @param string      $path   Container key.
	 * @param string      $prefix Line prefix.
	 * @param bool        $quote  Whether it is inside a quote.
	 * @param string|null $item   List item key when the paragraph is the item's own text.
	 * @phpstan-param list<Line> $lines
	 * @return int The line after it.
	 */
	private function paragraph( array $lines, int $index, string $key, string $path, string $prefix, bool $quote, ?string $item ): int {
		$count   = count( $lines );
		$end     = $index + 1;
		$heading = 0;

		while ( $end < $count && ! $this->is_blank( $lines[ $end ] ) ) {
			$text = $this->text( $lines[ $end ] );

			if ( 1 === preg_match( '/^ {0,3}(=+|-+)[ \t]*$/', $text, $underline ) ) {
				$heading = '=' === $underline[1][0] ? 1 : 2;
				break;
			}

			if ( $this->starts_block( $text ) ) {
				break;
			}

			++$end;
		}

		$spans = array();

		for ( $i = $index; $i < $end; $i++ ) {
			$spans[] = array(
				'line'  => $lines[ $i ]['start'],
				'start' => $lines[ $i ]['content'],
				'end'   => $lines[ $i ]['end'],
			);
		}

		$first = $this->text( $lines[ $index ] );

		// A footnote definition: the label stays outside the text.
		$skip = 0;

		if ( 1 === preg_match( '/^ {0,3}\[\^[^\]]+\]:[ \t]*/', $first, $label ) ) {
			$skip = strlen( $label[0] );
		} elseif ( null !== $item && 1 === preg_match( '/^\[[ xX]\][ \t]+/', $first, $box ) ) {
			// A task list box stays outside the item's text.
			$skip = strlen( $box[0] );
		}

		$spans[0] = array(
			'line'  => $spans[0]['line'],
			'start' => $spans[0]['start'] + $skip,
			'end'   => $spans[0]['end'],
		);

		$last = $heading > 0 ? $end : $end - 1;

		if ( null !== $item ) {
			$this->text_segment( $spans, $item, $quote ? Segment::KIND_QUOTE : Segment::KIND_LIST_ITEM, $item, Destination::Markdown, $prefix );
			return $end;
		}

		$this->unit( $key, $heading > 0 ? 'heading' : 'paragraph', $path, $lines[ $index ], $lines[ $last ], $prefix );
		$this->text_segment(
			$spans,
			$heading > 0 ? $key . '/h' . $heading : $key . '/p',
			$heading > 0 ? Segment::KIND_HEADING : ( $quote ? Segment::KIND_QUOTE : Segment::KIND_PARAGRAPH ),
			$key,
			Destination::Markdown,
			$prefix
		);

		return $heading > 0 ? $end + 1 : $end;
	}

	/**
	 * A list from a line on: its items and the blocks inside them.
	 *
	 * @param array  $lines  Lines.
	 * @param int    $index  First line.
	 * @param string $key    Block key.
	 * @param string $path   Container key.
	 * @param string $prefix Line prefix.
	 * @param bool   $quote  Whether it is inside a quote.
	 * @phpstan-param list<Line> $lines
	 * @return int The line after the list.
	 */
	private function list_block( array $lines, int $index, string $key, string $path, string $prefix, bool $quote ): int {
		$count  = count( $lines );
		$kind   = self::list_marker( $this->text( $lines[ $index ] ) )['kind'] ?? '';
		$number = 0;
		$first  = null;
		$last   = null;

		while ( $index < $count ) {
			$marker = self::list_marker( $this->text( $lines[ $index ] ) );

			if ( null === $marker || $marker['kind'] !== $kind ) {
				break;
			}

			$line   = $lines[ $index ];
			$width  = $marker['width'];
			$inner  = array(
				array(
					'start'   => $line['start'],
					'content' => $line['content'] + $marker['bytes'],
					'end'     => $line['end'],
				),
			);
			$end    = $index + 1;
			$lazy   = ! $this->is_blank( $inner[0] );
			$bottom = $index;

			while ( $end < $count ) {
				$current = $this->text( $lines[ $end ] );

				if ( $this->is_blank( $lines[ $end ] ) ) {
					$next = $end + 1;

					while ( $next < $count && $this->is_blank( $lines[ $next ] ) ) {
						++$next;
					}

					if ( $next >= $count || self::indent( $this->text( $lines[ $next ] ) ) < $width ) {
						break;
					}

					for ( ; $end < $next; $end++ ) {
						$inner[] = $lines[ $end ];
					}

					$lazy = false;
					continue;
				}

				if ( self::indent( $current ) >= $width ) {
					$inner[] = array(
						'start'   => $lines[ $end ]['start'],
						'content' => $lines[ $end ]['content'] + self::bytes_for_columns( $current, $width ),
						'end'     => $lines[ $end ]['end'],
					);
				} elseif ( $lazy && null === self::list_marker( $current ) && ! $this->starts_block( $current ) ) {
					$inner[] = $lines[ $end ];
				} else {
					break;
				}

				$bottom = $end;
				$lazy   = true;
				++$end;
			}//end while

			$item_key = $key . '/li/' . $number;
			$start    = $line['content'] + self::indent_bytes( $this->text( $line ) );
			$item_end = $lines[ $bottom ]['end'];

			$this->parts->units[]                 = new Unit( $item_key, 'list_item', $key, $start, $item_end, array(), '', false, false, $prefix );
			$this->parts->containers[ $item_key ] = null;
			$this->blocks( $inner, $item_key, $prefix . str_repeat( ' ', $width ), $quote, $item_key );

			$first = $first ?? $start;
			$last  = $item_end;
			++$number;

			// Blank lines between items of the same list.
			$index = $end;

			while ( $index < $count && $this->is_blank( $lines[ $index ] ) ) {
				++$index;
			}

			$following = $index < $count ? self::list_marker( $this->text( $lines[ $index ] ) ) : null;

			if ( null === $following || $following['kind'] !== $kind ) {
				$index = $end;
				break;
			}
		}//end while

		$this->parts->units[]            = new Unit( $key, 'list', $path, (int) $first, (int) $last, array(), '', true, false, $prefix );
		$this->parts->containers[ $key ] = $first;

		return $index;
	}

	/**
	 * A table: a unit per row and a segment per cell. The header row has a
	 * kind of its own, since the line below it belongs to it.
	 *
	 * @param array  $lines Header, delimiter and body rows.
	 * @param string $key   Block key.
	 * @param string $path  Container key.
	 * @param bool   $quote Whether it is inside a quote.
	 * @param string $prefix Line prefix.
	 * @phpstan-param list<Line> $lines
	 */
	private function table( array $lines, string $key, string $path, bool $quote, string $prefix ): void {
		$this->unit( $key, 'table', $path, $lines[0], $lines[ count( $lines ) - 1 ], $prefix );
		$this->parts->containers[ $key ] = isset( $lines[2] ) ? $lines[2]['content'] + self::indent_bytes( $this->text( $lines[2] ) ) : null;

		$rows = array_merge( array( $lines[0] ), array_slice( $lines, 2 ) );

		foreach ( $rows as $number => $line ) {
			$row   = $key . '/tr/' . $number;
			$text  = $this->text( $line );
			$start = $line['content'] + self::indent_bytes( $text );

			$this->parts->units[] = new Unit( $row, 0 === $number ? Unit::KIND_TABLE_HEAD : 'table_row', $key, $start, $line['content'] + strlen( rtrim( $text ) ), array(), '', false, false, $prefix );

			foreach ( $this->cells( $line ) as $cell => $range ) {
				$this->text_segment(
					array(
						array(
							'line'  => $line['start'],
							'start' => $range[0],
							'end'   => $range[1],
						),
					),
					$row . '/' . ( 0 === $number ? 'th' : 'td' ) . '/' . $cell,
					$quote ? Segment::KIND_QUOTE : Segment::KIND_TABLE_CELL,
					$row,
					Destination::MarkdownTableCell,
					''
				);
			}
		}//end foreach
	}

	/**
	 * Byte ranges of a table row's cells.
	 *
	 * @param array $line Row.
	 * @phpstan-param Line $line
	 * @return list<array{0:int,1:int}>
	 */
	private function cells( array $line ): array {
		$text   = $this->text( $line );
		$cells  = array();
		$start  = 0;
		$length = strlen( $text );
		$ticks  = false;

		for ( $i = 0; $i < $length; $i++ ) {
			$char = $text[ $i ];

			if ( '\\' === $char ) {
				++$i;
			} elseif ( '`' === $char ) {
				$ticks = ! $ticks;
			} elseif ( '|' === $char && ! $ticks ) {
				$cells[] = array( $start, $i );
				$start   = $i + 1;
			}
		}

		$cells[] = array( $start, $length );

		// A leading and a trailing pipe enclose no cell.
		if ( '' === trim( substr( $text, $cells[0][0], $cells[0][1] - $cells[0][0] ) ) ) {
			array_shift( $cells );
		}

		if ( array() !== $cells && '' === trim( substr( $text, $cells[ count( $cells ) - 1 ][0], $cells[ count( $cells ) - 1 ][1] - $cells[ count( $cells ) - 1 ][0] ) ) ) {
			array_pop( $cells );
		}

		return array_map(
			static fn ( array $cell ): array => array( $line['content'] + $cell[0], $line['content'] + $cell[1] ),
			$cells
		);
	}

	/**
	 * Add a segment for inline text spread over line spans, with segments
	 * for the image texts inside it.
	 *
	 * @param array       $spans       Text per line.
	 * @param string      $key         Segment key.
	 * @param string      $kind        Segment kind.
	 * @param string      $unit        Unit key.
	 * @param Destination $destination Destination.
	 * @param string      $prefix      Line prefix of the container.
	 * @phpstan-param list<Span> $spans
	 */
	private function text_segment( array $spans, string $key, string $kind, string $unit, Destination $destination, string $prefix ): void {
		$virtual = '';
		$starts  = array();

		foreach ( $spans as $index => $span ) {
			if ( $index > 0 ) {
				$virtual .= "\n";
			}

			$starts[] = strlen( $virtual );
			$virtual .= substr( $this->content, $span['start'], max( 0, $span['end'] - $span['start'] ) );
		}

		$map = static function ( int $offset ) use ( $spans, $starts ): int {
			for ( $i = count( $starts ) - 1; $i >= 0; $i-- ) {
				if ( $offset >= $starts[ $i ] ) {
					return min( $spans[ $i ]['start'] + $offset - $starts[ $i ], max( $spans[ $i ]['start'], $spans[ $i ]['end'] ) );
				}
			}

			return $spans[0]['start'];
		};

		$items = $this->inline->items( $virtual, $this->definitions );

		// Spacing at either end stays outside the segment.
		while ( array() !== $items && 'text' === $items[0]['type'] && '' === ltrim( $items[0]['value'] ) ) {
			array_shift( $items );
		}

		$last = count( $items ) - 1;

		while ( $last >= 0 && 'text' === $items[ $last ]['type'] && '' === rtrim( $items[ $last ]['value'] ) ) {
			array_pop( $items );
			--$last;
		}

		if ( array() === $items ) {
			return;
		}

		if ( 'text' === $items[0]['type'] ) {
			$trimmed           = ltrim( substr( $virtual, $items[0]['start'], $items[0]['end'] - $items[0]['start'] ) );
			$items[0]['start'] = $items[0]['end'] - strlen( $trimmed );
			$items[0]['value'] = ltrim( $items[0]['value'] );
		}

		$last = count( $items ) - 1;

		if ( 'text' === $items[ $last ]['type'] ) {
			$trimmed                 = rtrim( substr( $virtual, $items[ $last ]['start'], $items[ $last ]['end'] - $items[ $last ]['start'] ) );
			$items[ $last ]['end']   = $items[ $last ]['start'] + strlen( $trimmed );
			$items[ $last ]['value'] = rtrim( $items[ $last ]['value'] );
		}

		$text         = '';
		$placeholders = array();
		$markup       = array();
		$open         = array();
		$words        = false;
		$images       = 0;

		foreach ( $items as $item ) {
			if ( 'text' === $item['type'] && ! HtmlSegmenter::has_markers( $item['value'] ) ) {
				$text .= $item['value'];
				$words = $words || HtmlSegmenter::has_words( $item['value'] );
				continue;
			}

			if ( 'open' === $item['type'] ) {
				$number                = count( $placeholders ) + count( $open ) + 1;
				$open[ $item['pair'] ] = array( $number, $item );
				$text                 .= '<' . $number . '>';
				continue;
			}

			if ( 'close' === $item['type'] && isset( $open[ $item['pair'] ] ) ) {
				list( $number, $opening ) = $open[ $item['pair'] ];
				unset( $open[ $item['pair'] ] );

				$placeholders[ $number ] = new Placeholder(
					$number,
					true,
					$map( $opening['start'] ),
					$map( $opening['end'] ),
					$map( $item['start'] ),
					$map( $item['end'] ),
					substr( $virtual, $opening['start'], $opening['end'] - $opening['start'] ) . "\x1F" . substr( $virtual, $item['start'], $item['end'] - $item['start'] ) . self::target( $item ),
					$item['replace']
				);
				$markup[ $number ]       = $placeholders[ $number ]->markup;
				$text                   .= '</' . $number . '>';
				continue;
			}

			$number = count( $placeholders ) + count( $open ) + 1;
			$hashed = substr( $virtual, $item['start'], $item['end'] - $item['start'] );

			if ( null !== $item['alt'] ) {
				$hashed = substr_replace( $hashed, '', $item['alt'][0] - $item['start'], $item['alt'][1] - $item['alt'][0] );
				$this->image_text( $virtual, $item['alt'], $map, $key . '/img/' . $images, $unit );
				++$images;
			}

			$hashed                 .= self::target( $item );
			$placeholders[ $number ] = new Placeholder( $number, false, $map( $item['start'] ), $map( $item['end'] ), -1, -1, $hashed );
			$markup[ $number ]       = $hashed;
			$text                   .= '<' . $number . '/>';
		}//end foreach

		if ( ! $words ) {
			return;
		}

		ksort( $placeholders );

		$this->parts->segments[] = new Segment(
			$key,
			$kind,
			'content',
			$text,
			SegmentHash::of( $text, $markup ),
			$map( $items[0]['start'] ),
			$map( $items[ count( $items ) - 1 ]['end'] ),
			$destination,
			$placeholders,
			$unit,
			null,
			count( $spans ) > 1 ? substr( $this->content, $spans[1]['line'], $spans[1]['start'] - $spans[1]['line'] ) : $prefix
		);
	}

	/**
	 * The destination a reference link resolves to, as hashed, or nothing.
	 *
	 * @param array $item Inline item.
	 * @phpstan-param InlineItem $item
	 * @return string
	 */
	private static function target( array $item ): string {
		return '' === $item['target'] ? '' : "\x1E" . $item['target'];
	}

	/**
	 * Add a segment for an image's alternative text.
	 *
	 * @param string             $virtual Joined text.
	 * @param array{0:int,1:int} $range   Range of the text inside `![…]`.
	 * @param callable(int):int  $map     Maps joined offsets to stored offsets.
	 * @param string             $key     Key of the image.
	 * @param string             $unit    Unit key.
	 */
	private function image_text( string $virtual, array $range, callable $map, string $key, string $unit ): void {
		$raw  = substr( $virtual, $range[0], $range[1] - $range[0] );
		$text = html_entity_decode( (string) preg_replace( '/\\\\([!-\/:-@\[-`{-~])/', '$1', $raw ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		if ( ! HtmlSegmenter::has_words( $text ) || HtmlSegmenter::has_markers( $text ) ) {
			return;
		}

		$this->parts->segments[] = new Segment(
			$key . '/@alt',
			Segment::KIND_IMAGE_TEXT,
			'content',
			$text,
			SegmentHash::of( $text ),
			$map( $range[0] ),
			$map( $range[1] ),
			Destination::MarkdownAlt,
			array(),
			$unit
		);
	}

	/**
	 * Add a block unit spanning lines.
	 *
	 * @param string $key       Unit key.
	 * @param string $kind      Unit kind.
	 * @param string $container Container key.
	 * @param array  $first     First line.
	 * @param array  $last      Last line.
	 * @param string $prefix    Line prefix.
	 * @phpstan-param Line $first
	 * @phpstan-param Line $last
	 */
	private function unit( string $key, string $kind, string $container, array $first, array $last, string $prefix ): void {
		$start = $first['content'] + self::indent_bytes( $this->text( $first ) );
		$end   = $last['content'] + strlen( rtrim( $this->text( $last ) ) );

		$this->parts->units[] = new Unit( $key, $kind, $container, $start, max( $start, $end ), array(), '', 'heading' !== $kind, false, $prefix );
	}

	/**
	 * Whether a line starts a block that interrupts a paragraph. In
	 * Githuber MD the definition of a link or a footnote does too.
	 *
	 * @param string $text Line content.
	 * @return bool
	 */
	private function starts_block( string $text ): bool {
		return 1 === preg_match( '/^ {0,3}(?:#{1,6}(?:[ \t]|$)|`{3,}|~{3,}|>|[-*+][ \t]+\S|1[.)][ \t]+\S)/', $text )
			|| self::is_rule( $text )
			|| 1 === preg_match( self::HTML_BLOCK, $text )
			|| 1 === preg_match( self::DEFINITION, $text )
			|| 1 === preg_match( '/^ {0,3}\[\^[^\]]+\]:/', $text );
	}

	/**
	 * A list marker at the start of a line: its kind, the column where the
	 * item's content starts, and the bytes up to there.
	 *
	 * @param string $text Line content.
	 * @return array{kind:string,width:int,bytes:int}|null
	 */
	private static function list_marker( string $text ): ?array {
		if ( 1 !== preg_match( '/^( {0,3})([-*+]|\d{1,9}[.)])([ \t]+|$)/', $text, $match ) || self::is_rule( $text ) ) {
			return null;
		}

		$spaces = strlen( $match[3] );
		$used   = 0 === $spaces || $spaces > 4 ? min( 1, $spaces ) : $spaces;
		$kind   = ctype_digit( $match[2][0] ) ? 'ordered' . substr( $match[2], -1 ) : 'bullet' . $match[2];

		return array(
			'kind'  => $kind,
			'width' => strlen( $match[1] ) + strlen( $match[2] ) + max( 1, $used ),
			'bytes' => strlen( $match[1] ) + strlen( $match[2] ) + $used,
		);
	}

	/**
	 * Whether a line is a thematic break.
	 *
	 * @param string $text Line content.
	 * @return bool
	 */
	private static function is_rule( string $text ): bool {
		return 1 === preg_match( '/^ {0,3}([-*_])(?:[ \t]*\1){2,}[ \t]*$/', $text );
	}

	/**
	 * Whether a line is a table's delimiter row.
	 *
	 * @param string $text Line content.
	 * @return bool
	 */
	private static function is_table_delimiter( string $text ): bool {
		return str_contains( $text, '-' ) && 1 === preg_match( '/^ {0,3}\|?[ \t]*:?-+:?[ \t]*(?:\|[ \t]*:?-+:?[ \t]*)*\|?[ \t]*$/', $text );
	}

	/**
	 * Columns of leading spacing, counting a tab as four.
	 *
	 * @param string $text Line content.
	 * @return int
	 */
	private static function indent( string $text ): int {
		$columns = 0;
		$length  = strlen( $text );

		for ( $i = 0; $i < $length; $i++ ) {
			if ( ' ' === $text[ $i ] ) {
				++$columns;
			} elseif ( "\t" === $text[ $i ] ) {
				$columns += 4 - ( $columns % 4 );
			} else {
				break;
			}
		}

		return $columns;
	}

	/**
	 * Bytes of leading spacing.
	 *
	 * @param string $text Line content.
	 * @return int
	 */
	private static function indent_bytes( string $text ): int {
		return strspn( $text, " \t" );
	}

	/**
	 * Bytes of leading spacing that make up some columns.
	 *
	 * @param string $text    Line content.
	 * @param int    $columns Columns.
	 * @return int
	 */
	private static function bytes_for_columns( string $text, int $columns ): int {
		$seen  = 0;
		$bytes = 0;

		while ( $seen < $columns && isset( $text[ $bytes ] ) && ( ' ' === $text[ $bytes ] || "\t" === $text[ $bytes ] ) ) {
			$seen += "\t" === $text[ $bytes ] ? 4 - ( $seen % 4 ) : 1;
			++$bytes;
		}

		return $bytes;
	}

	/**
	 * A line's content after its container prefix.
	 *
	 * @param array $line Line.
	 * @phpstan-param Line $line
	 * @return string
	 */
	private function text( array $line ): string {
		return substr( $this->content, $line['content'], max( 0, $line['end'] - $line['content'] ) );
	}

	/**
	 * Whether a line holds only spacing.
	 *
	 * @param array $line Line.
	 * @phpstan-param Line $line
	 * @return bool
	 */
	private function is_blank( array $line ): bool {
		return '' === trim( $this->text( $line ) );
	}

	/**
	 * The lines of the content with their offsets; line ends exclude the
	 * line break.
	 *
	 * @return list<Line>
	 */
	private function lines(): array {
		$lines  = array();
		$offset = 0;
		$length = strlen( $this->content );

		while ( $offset <= $length ) {
			$break = strpos( $this->content, "\n", $offset );
			$end   = false === $break ? $length : $break;
			$stop  = $end > $offset && "\r" === $this->content[ $end - 1 ] ? $end - 1 : $end;

			$lines[] = array(
				'start'   => $offset,
				'content' => $offset,
				'end'     => $stop,
			);

			if ( false === $break ) {
				break;
			}

			$offset = $break + 1;
		}

		return $lines;
	}
}
