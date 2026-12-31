<?php
/**
 * Random pages for tests of the sync engine.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use SiteChorus\Sync\ContentFormat;

/**
 * Makes pages up at random and edits them, always the same way for the same
 * seed, and writes them in every format. A node is its type, its text or the
 * nodes in it, a number for an image or a code block, and how it looks.
 *
 * @phpstan-type Node array{0:string,1:string|list<array<mixed>>,2?:int,3?:int}
 */
final class RandomPages {

	private const WORDS = array( 'garden', 'beans', 'river', 'mountain', 'ticket', 'engine', 'window', 'letter', 'coffee', 'sugar', 'rocket', 'violin', 'market', 'bridge', 'winter', 'summer', 'paper', 'silver', 'candle', 'forest', 'planet', 'doctor', 'school', 'kitchen', 'camera', 'pocket', 'lemon', 'tiger', 'ocean', 'desert', 'ladder', 'basket', 'hammer', 'thunder', 'castle', 'meadow' );

	/**
	 * A number.
	 *
	 * @param int $from Smallest.
	 * @param int $to   Largest.
	 * @return int
	 */
	public static function number( int $from, int $to ): int {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand -- Repeatable with a seed.
		return mt_rand( $from, $to );
	}

	/**
	 * A sentence.
	 *
	 * @return string
	 */
	public static function sentence(): string {
		$words = array();

		for ( $count = self::number( 1, 9 ); $count > 0; $count-- ) {
			$words[] = self::WORDS[ self::number( 0, count( self::WORDS ) - 1 ) ];
		}

		return ucfirst( implode( ' ', $words ) ) . '.';
	}

	/**
	 * Nodes of a kind.
	 *
	 * @param string $kind  Kind: `li`, `tr`, `td` or `any`.
	 * @param int    $count How many.
	 * @param int    $cells Cells of a table row.
	 * @param int    $depth Units around them.
	 * @return list<Node>
	 */
	public static function nodes( string $kind, int $count, int $cells = 2, int $depth = 0 ): array {
		$nodes = array();

		for ( ; $count > 0; $count-- ) {
			$type = self::number( 0, 15 );

			if ( 'tr' === $kind ) {
				$nodes[] = array( 'tr', self::nodes( 'td', $cells ) );
			} elseif ( 'any' !== $kind || $depth > 1 || $type < 6 ) {
				$nodes[] = array( 'any' === $kind ? 'p' : $kind, self::sentence() );
			} elseif ( $type < 7 ) {
				$nodes[] = array( 'h', self::sentence() );
			} elseif ( $type < 9 ) {
				$nodes[] = array( 'list', self::nodes( 'li', self::number( 1, 4 ) ) );
			} elseif ( $type < 10 ) {
				$nodes[] = array( 'table', self::nodes( 'tr', self::number( 1, 3 ), self::number( 1, 3 ) ) );
			} elseif ( $type < 12 ) {
				$nodes[] = array( 'group', self::nodes( 'any', self::number( 1, 3 ), 2, $depth + 1 ) );
			} elseif ( $type < 13 ) {
				$nodes[] = array( 'rule', '' );
			} else {
				$nodes[] = array( $type < 15 ? 'image' : 'caption', 13 === $type ? '' : self::sentence(), self::number( 1, 9999 ) );
			}
		}

		return $nodes;
	}

	/**
	 * Edit nodes at random.
	 *
	 * @param array  $nodes Nodes.
	 * @param string $kind  Kind of the nodes.
	 * @param int    $depth Units around them.
	 * @phpstan-param list<Node> $nodes
	 * @return list<Node>
	 */
	public static function edited( array $nodes, string $kind = 'any', int $depth = 0 ): array {
		for ( $edits = self::number( 1, 3 ); $edits > 0; $edits-- ) {
			$count = count( $nodes );
			$type  = 'td' === $kind ? 9 : self::number( 0, 9 );
			$at    = self::number( 0, max( 0, $count - 1 ) );

			if ( $type < 2 ) {
				array_splice( $nodes, self::number( 0, $count ), 0, self::nodes( $kind, 1, count( (array) ( $nodes[0][1] ?? array( 1 ) ) ), $depth ) );
			} elseif ( $type < 4 && $count > 1 ) {
				array_splice( $nodes, $at, 1 );
			} elseif ( $type < 6 && $count > 1 ) {
				$moved = array_splice( $nodes, $at, 1 );
				array_splice( $nodes, self::number( 0, $count - 1 ), 0, $moved );
			} elseif ( is_array( $nodes[ $at ][1] ) ) {
				$nodes[ $at ][1] = self::edited(
					$nodes[ $at ][1],
					array(
						'list'  => 'li',
						'table' => 'tr',
						'tr'    => 'td',
						'group' => 'any',
					)[ $nodes[ $at ][0] ],
					$depth + 1
				);
			} elseif ( 'image' === $nodes[ $at ][0] && '' !== $nodes[ $at ][1] ) {
				$nodes[ $at ][1] = '';
			} elseif ( 'rule' !== $nodes[ $at ][0] ) {
				$nodes[ $at ][1] = 0 === self::number( 0, 1 ) ? self::sentence() : rtrim( $nodes[ $at ][1], '.' ) . ' again.';
			}
		}//end for

		return $nodes;
	}

	/**
	 * Put code blocks between nodes.
	 *
	 * @param array $nodes Nodes that hold any kind.
	 * @phpstan-param list<Node> $nodes
	 * @return list<Node>
	 */
	public static function with_code( array $nodes ): array {
		$output = array();

		foreach ( $nodes as $node ) {
			$node[1] = 'group' === $node[0] ? self::with_code( $node[1] ) : $node[1];

			if ( 0 === self::number( 0, 3 ) ) {
				$output[] = array( 'code', '', self::number( 1, 9 ) );
			}

			$output[] = $node;
		}

		return $output;
	}

	/**
	 * Change at random how nodes look and what has no text: looks, images,
	 * and code blocks, which also come and go. The texts stay as they are.
	 *
	 * @param array $nodes Nodes.
	 * @param bool  $any   Whether they can be of any kind.
	 * @phpstan-param list<Node> $nodes
	 * @return list<Node>
	 */
	public static function restyled( array $nodes, bool $any = true ): array {
		$output = array();

		foreach ( $nodes as $node ) {
			$what = self::number( 0, 9 );

			if ( 'code' === $node[0] && $what < 2 ) {
				continue;
			}

			if ( is_array( $node[1] ) ) {
				$node[1] = self::restyled( $node[1], 'group' === $node[0] );
			}

			if ( $what < 5 && isset( $node[2] ) ) {
				$node[2] = self::number( 1, 9999 );
			} elseif ( $what < 3 && ! in_array( $node[0], array( 'li', 'tr', 'td' ), true ) ) {
				$node[2] = $node[2] ?? 0;
				$node[3] = self::number( 0, 5 );
			}

			$output[] = $node;

			if ( $any && 9 === $what ) {
				$output[] = array( 'code', '', self::number( 1, 9 ) );
			}
		}

		return $output;
	}

	/**
	 * Put a group around some nodes, or take one away and keep what is in it.
	 *
	 * @param array $nodes Nodes that hold any kind.
	 * @phpstan-param non-empty-list<Node> $nodes
	 * @return list<Node>
	 */
	public static function regrouped( array $nodes ): array {
		$groups = array_keys( array_column( $nodes, 0 ), 'group', true );

		if ( array() !== $groups && 0 === self::number( 0, 1 ) ) {
			$group = $groups[ self::number( 0, count( $groups ) - 1 ) ];
			array_splice( $nodes, $group, 1, $nodes[ $group ][1] );

			return $nodes;
		}

		$from   = self::number( 0, count( $nodes ) - 1 );
		$inside = array_splice( $nodes, $from, self::number( 1, min( 3, count( $nodes ) - $from ) ) );
		array_splice( $nodes, $from, 0, array( array( 'group', $inside ) ) );

		return $nodes;
	}

	/**
	 * Whether two lists or quotes follow each other, which Markdown reads as one.
	 *
	 * @param array $nodes Nodes.
	 * @phpstan-param list<Node> $nodes
	 * @return bool
	 */
	public static function run_together( array $nodes ): bool {
		$previous = '';

		foreach ( $nodes as $node ) {
			if ( in_array( $node[0], array( 'list', 'group' ), true ) && $node[0] === $previous ) {
				return true;
			}

			if ( is_array( $node[1] ) && self::run_together( $node[1] ) ) {
				return true;
			}

			$previous = $node[0];
		}

		return false;
	}

	/**
	 * Nodes as content.
	 *
	 * @param array         $nodes  Nodes.
	 * @param ContentFormat $format Format.
	 * @phpstan-param list<Node> $nodes
	 * @return string
	 */
	public static function content( array $nodes, ContentFormat $format ): string {
		$parts = array();

		foreach ( $nodes as $node ) {
			$inner   = is_array( $node[1] ) ? self::content( $node[1], $format ) : $node[1];
			$look    = $node[3] ?? 0;
			$level   = 2 + $look % 3;
			$also    = 0 === $look ? '' : " s$look";
			$class   = 0 === $look ? '' : " class=\"s$look\"";
			$set     = 0 === $look ? '' : " {\"className\":\"s$look\"}";
			$parts[] = match ( $format ) {
				ContentFormat::Blocks => match ( $node[0] ) {
					'p'     => "<!-- wp:paragraph$set -->\n<p$class>$inner</p>\n<!-- /wp:paragraph -->",
					'h'     => '<!-- wp:heading' . ( 2 === $level ? '' : " {\"level\":$level}" ) . " -->\n<h$level class=\"wp-block-heading\">$inner</h$level>\n<!-- /wp:heading -->",
					'li'    => "<!-- wp:list-item -->\n<li>$inner</li>\n<!-- /wp:list-item -->",
					'list'  => "<!-- wp:list$set -->\n<ul class=\"wp-block-list$also\">$inner</ul>\n<!-- /wp:list -->",
					'table' => "<!-- wp:table$set -->\n<figure class=\"wp-block-table$also\"><table><tbody>$inner</tbody></table></figure>\n<!-- /wp:table -->",
					'group' => "<!-- wp:group$set -->\n<div class=\"wp-block-group$also\">$inner</div>\n<!-- /wp:group -->",
					'rule'  => "<!-- wp:separator$set -->\n<hr class=\"wp-block-separator$also\"/>\n<!-- /wp:separator -->",
					'image' => "<!-- wp:image -->\n<figure class=\"wp-block-image\"><img src=\"https://garden.example/{$node[2]}.jpg\" alt=\"$inner\"/></figure>\n<!-- /wp:image -->",
					'code'  => "<!-- wp:code -->\n<pre class=\"wp-block-code\"><code>run {$node[2]}\n  --now</code></pre>\n<!-- /wp:code -->",
					'caption' => "<!-- wp:image -->\n<figure class=\"wp-block-image\"><img src=\"https://garden.example/{$node[2]}.jpg\" alt=\"\"/><figcaption>$inner</figcaption></figure>\n<!-- /wp:image -->",
					default => "<{$node[0]}>$inner</{$node[0]}>",
				},
				ContentFormat::Markdown => match ( $node[0] ) {
					'h'     => str_repeat( '#', $level ) . " $inner",
					'code'  => "```\nrun {$node[2]}\n  --now\n```",
					'li'    => "- $inner",
					'td'    => "| $inner ",
					'tr'    => "$inner|",
					'table' => preg_replace( '/\n|$/', "\n" . str_repeat( '| --- ', substr_count( strtok( $inner, "\n" ), '|' ) - 1 ) . "|\n", $inner, 1 ),
					'group' => '> ' . str_replace( "\n", "\n> ", $inner ),
					'rule'  => '***',
					'image' => "![$inner](https://garden.example/{$node[2]}.jpg)",
					'caption' => "$inner ![](https://garden.example/{$node[2]}.jpg)",
					default => $inner,
				},
				default => match ( $node[0] ) {
					'h'     => "<h$level>$inner</h$level>",
					'list'  => "<ul$class>\n$inner\n</ul>",
					'code'  => "<pre><code>run {$node[2]}\n  --now</code></pre>",
					'group' => ContentFormat::Html === $format && 'p' === ( $node[1][0][0] ?? '' ) ? "<blockquote$class>\n$inner\n</blockquote>" : "<section$class>\n<div>\n$inner\n</div>\n</section>",
					'rule'  => "<hr$class>",
					'image' => "<p><img src=\"https://garden.example/{$node[2]}.jpg\" alt=\"$inner\"></p>",
					'caption' => "<p>[caption]<img src=\"https://garden.example/{$node[2]}.jpg\" alt=\"\"> {$inner}[/caption]</p>",
					default => "<{$node[0]}$class>$inner</{$node[0]}>",
				},
			};
		}//end foreach

		$kind = $nodes[0][0] ?? '';

		return trim( implode( 'td' === $kind ? '' : ( in_array( $format, array( ContentFormat::Html, ContentFormat::LiveCanvas ), true ) || in_array( $kind, array( 'li', 'tr' ), true ) ? "\n" : "\n\n" ), $parts ), "\n" );
	}
}
