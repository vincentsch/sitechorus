<?php
/**
 * WordPress's HTML filtering for one write, by the rights of the person it is for.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Security;

use SiteChorus\Sync\GithuberMarkdown;
use WP_HTML_Tag_Processor;

/**
 * Sets WordPress's HTML filters (kses) for the length of one write to what
 * the person the write is for gets in WordPress, whatever request runs it.
 *
 * WordPress decides whether to filter a save by the user logged in to the
 * request (`kses_init()` on `init` and `set_current_user`). A run that works
 * in the background has nobody logged in, or whoever happened to start the
 * queue, so its saves would be filtered by the wrong person. A write through
 * `write()` instead gets:
 *
 * - no filter when the actor is trusted (SiteChorus itself, WP-CLI without
 *   `--user`) or may post unfiltered HTML (`user_can()` about the actor, not
 *   the request's current user);
 * - WordPress's filters otherwise, also when the request's current user
 *   could post unfiltered HTML.
 *
 * The filters as they were before the write are restored afterwards, also
 * when the write throws. The logged-in user is never switched: that would
 * also change every hook and every revision author in the same request.
 *
 * WordPress's filters also write every `>` as `&gt;` and every `&` as
 * `&amp;`, and with a `<` that begins no tag, as in `< 5 °C`, the quotation
 * marks after it too. In HTML all of them read the same; in Markdown a quote
 * inside a quote or a list is none any more, and a link with `?a=1&b=2`
 * leads elsewhere. So in Markdown those signs are put back
 * (`keeping_signs()`), but for an `&` that could begin a character reference
 * and a `<` that could begin a tag: `javascript&colon;` is an address that
 * runs code, and writing the `&` as `&amp;` is all WordPress does against it.
 */
final class HtmlFiltering {

	/**
	 * The filters WordPress adds to saves for people who may not post
	 * unfiltered HTML (`kses_init_filters()` and
	 * `_wp_footnotes_kses_init_filters()`), with their priorities. The
	 * comment filters are left alone: no write of translated content saves
	 * a comment.
	 *
	 * @var list<array{0:string,1:string,2:int}>
	 */
	private const FILTERS = array(
		array( 'title_save_pre', 'wp_filter_kses', 10 ),
		array( 'content_save_pre', 'wp_filter_global_styles_post', 9 ),
		array( 'content_filtered_save_pre', 'wp_filter_global_styles_post', 9 ),
		array( 'content_save_pre', 'wp_filter_post_kses', 10 ),
		array( 'excerpt_save_pre', 'wp_filter_post_kses', 10 ),
		array( 'content_filtered_save_pre', 'wp_filter_post_kses', 10 ),
		array( 'sanitize_post_meta_footnotes', '_wp_filter_post_meta_footnotes', 10 ),
	);

	/** The filters Markdown goes through that has its own field. The HTML made of it is filtered as any other. */
	private const MARKDOWN = 'content_filtered_save_pre';

	/**
	 * How a character reference goes on after its `&`, such as `&colon;` and
	 * `&#58;`, which browsers also read without the `;`. The names they read
	 * without it, such as `&copy`, are none of a character that matters in an
	 * address.
	 */
	private const REFERENCE = '(?:#[0-9x]|[a-z0-9]+;)';

	/** Attributes that only tell the browser when to load something. */
	private const HINTS = array( 'loading', 'decoding', 'fetchpriority' );

	/** Attributes that say nothing when they are empty. */
	private const LISTS = array( 'style', 'srcset', 'sizes' );

	/** Comments and tags. What stands between them is text. */
	private const MARKUP = '~(<!--.*?-->|</?[a-z][^<>]*>)~is';

	/** What a comment is called in the list of what was removed. */
	private const COMMENT = '!-- … --';

	/** What text is called there, and anything without a name. */
	private const TEXT = '…';

	/** How many of the names of what was removed a sentence gives. */
	private const NAMED = 6;

	/**
	 * Run a write with the HTML filtering WordPress gives the actor.
	 *
	 * @template T
	 * @param Actor        $actor    Who the write is for.
	 * @param callable():T $write    The write.
	 * @param string       $markdown The filter that a Markdown text goes through (`ContentFormat::markdown_filter()`), empty without one.
	 * @return T What the write returned.
	 */
	public static function write( Actor $actor, callable $write, string $markdown = '' ): mixed {
		$before = self::state();

		self::set( self::filters( $actor ) );

		try {
			return self::keeping_signs( $markdown, $write );
		} finally {
			self::restore( $before );
		}
	}

	/**
	 * Run a write that keeps the signs of a Markdown text when WordPress
	 * filters it.
	 *
	 * @template T
	 * @param string       $markdown The filter the Markdown goes through, empty without one.
	 * @param callable():T $write    The write.
	 * @return T What the write returned.
	 */
	public static function keeping_signs( string $markdown, callable $write ): mixed {
		if ( '' === $markdown || false === has_filter( $markdown, 'wp_filter_post_kses' ) ) {
			return $write();
		}

		$text = null;
		$note = static function ( mixed $given ) use ( &$text ): mixed {
			$text = $given;

			return $given;
		};
		$keep = static function ( mixed $filtered ) use ( &$text ): mixed {
			return is_string( $text ) && is_string( $filtered ) ? wp_slash( self::with_signs_of( wp_unslash( $text ), wp_unslash( $filtered ) ) ) : $filtered;
		};

		// Around WordPress's filters.
		add_filter( $markdown, $note, 8 );
		add_filter( $markdown, $keep, 11 );

		try {
			return $write();
		} finally {
			remove_filter( $markdown, $note, 8 );
			remove_filter( $markdown, $keep, 11 );
		}
	}

	/**
	 * A filtered text with the signs of the text it was before. An `&` that
	 * could begin a character reference stays `&amp;`, and a `<` that could
	 * begin a tag `&lt;`. The tags stay as they were filtered, and so does
	 * every line that is another one, such as by an element that went.
	 *
	 * @param string $text     The text before.
	 * @param string $filtered The filtered text.
	 * @return string
	 */
	private static function with_signs_of( string $text, string $filtered ): string {
		// WordPress takes these from any text.
		$text  = (string) preg_replace( '~[\x00-\x08\x0B\x0C\x0E-\x1F]~', '', $text );
		$whole = self::put_back_between_tags( $text, $filtered );

		if ( null !== $whole ) {
			return $whole;
		}

		// A tag or a comment stays in one piece, however many lines it has.
		$lines  = static fn ( string $whole ): array => explode( "\n", preg_replace_callback( self::MARKUP, static fn ( array $tag ): string => str_replace( "\n", "\x02", $tag[0] ), $whole ) ?? $whole );
		$before = $lines( $text );
		$after  = $lines( $filtered );
		$fewer  = count( $before ) - count( $after );

		foreach ( $after as $index => $line ) {
			// The same line counted from the start, or from the end when lines went.
			$after[ $index ] = self::put_back_between_tags( (string) ( $before[ $index ] ?? '' ), $line )
				?? ( 0 === $fewer ? null : self::put_back_between_tags( (string) ( $before[ $index + $fewer ] ?? '' ), $line ) )
				?? $line;
		}

		return str_replace( "\x02", "\n", implode( "\n", $after ) );
	}

	/**
	 * A filtered text with the signs of the text it was before.
	 *
	 * @param string $text     The text before.
	 * @param string $filtered The filtered text.
	 * @return string|null Null when the text around the tags and comments is another one.
	 */
	private static function put_back_between_tags( string $text, string $filtered ): ?string {
		$before = preg_split( self::MARKUP, $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$after  = preg_split( self::MARKUP, $filtered, -1, PREG_SPLIT_DELIM_CAPTURE );

		// Also when a text is too long for the pattern.
		if ( ! is_array( $before ) || ! is_array( $after ) || count( $before ) !== count( $after ) ) {
			return null;
		}

		// Texts and tags by turns, and a text at the end.
		foreach ( $before as $index => $part ) {
			$put = self::put_back( (string) $part, (string) $after[ $index ] );

			if ( null === $put && 0 === $index % 2 ) {
				return null;
			}

			$after[ $index ] = $put ?? $after[ $index ];
		}

		return implode( '', $after );
	}

	/**
	 * A filtered part of a text with the signs of the part it was before.
	 *
	 * @param string $part     The part before.
	 * @param string $filtered The filtered part.
	 * @return string|null Null when more than how the signs are written is different.
	 */
	private static function put_back( string $part, string $filtered ): ?string {
		// WordPress also writes the number of a character with three digits, as in `&#064;`.
		$split  = static fn ( string $whole ): array => (array) preg_split( '~(&(?:[gl]t|amp|quot|#0*39);|[<>&"\'])~', $whole, -1, PREG_SPLIT_DELIM_CAPTURE );
		$signs  = static fn ( array $parts ): array => preg_replace( array( '~^&gt;$~', '~^&lt;$~', '~^&quot;$~', '~^&#0*39;$~', '~^&amp;$~', '~^#0+(?=[0-9])~', '~^#x0*(?=[0-9a-f])~i' ), array( '>', '<', '"', "'", '&', '#', '#x' ), $parts );
		$before = $split( $part );
		$after  = $split( $filtered );

		if ( $signs( $before ) !== $signs( $after ) ) {
			return null;
		}

		foreach ( $before as $index => $sign ) {
			$next = (string) ( $before[ $index + 1 ] ?? '' );
			$back = match ( $sign ) {
				'"', "'"      => true,
				// `<!-->` ends a comment at once, and what was hidden in it would show.
				'>'           => ! ( '<' === ( $before[ $index - 2 ] ?? '' ) && in_array( $before[ $index - 1 ] ?? '', array( '!--', '!---' ), true ) ),
				'&'           => 1 !== preg_match( '~^' . self::REFERENCE . '~i', $next ),
				'<'           => 1 !== preg_match( '~^[a-z/!?]~i', $next ),
				default       => false,
			};

			if ( $back ) {
				$after[ $index ] = $sign;
			}
		}

		return implode( '', $after );
	}

	/**
	 * Whether WordPress filters the HTML of the actor's saves: everyone but
	 * trusted callers and people who may post unfiltered HTML. On a network
	 * only super admins may, and `DISALLOW_UNFILTERED_HTML` takes the right
	 * from everyone (WordPress's `map_meta_cap()`).
	 *
	 * @param Actor $actor Actor.
	 * @return bool
	 */
	public static function filters( Actor $actor ): bool {
		return ! $actor->can( 'unfiltered_html' );
	}

	/**
	 * What WordPress would remove from a text if it saved it for a person,
	 * as it stands between `<` and `>`: an element (`iframe`), an attribute
	 * or a part of one (`img srcset`, `p style`), an address in angle
	 * brackets (`https://…`), a comment (`!-- … --`), or `…` for text, such
	 * as what it takes for a tag (`a < b`). Empty for people whose saves it
	 * does not filter. What a save would lose whoever it is for is not in the
	 * list, nor what it only writes in another way.
	 *
	 * @param Actor  $actor    Who the save would be for.
	 * @param string $text     Text.
	 * @param string $hook     The filters a save runs it through.
	 * @phpstan-param non-empty-string $hook
	 * @param bool   $markdown Whether the text is Markdown, which has filters of its own.
	 * @return list<string>
	 */
	public static function removed_from( Actor $actor, string $text, string $hook = 'content_save_pre', bool $markdown = false ): array {
		if ( false === strpbrk( $text, '<&' ) || ! self::filters( $actor ) ) {
			return array();
		}

		if ( $markdown ) {
			// Markdown shows an `&` that begins none, as in `?a=1&copy=2`, as itself.
			$text = (string) preg_replace( '~&(?!' . self::REFERENCE . ')~i', '&amp;', $text );
			$hook = self::MARKDOWN;
		}

		$saved = static fn ( Actor $whom ): string => wp_unslash( (string) self::write( $whom, static fn (): mixed => GithuberMarkdown::without( static fn (): mixed => apply_filters( $hook, wp_slash( $text ) ) ), $markdown ? $hook : '' ) );
		$texts = array( $saved( Actor::system() ), $saved( $actor ) );

		if ( $texts[0] === $texts[1] ) {
			return array();
		}

		list( list( $whole, $all ), list( $kept, $left ) ) = array_map( static fn ( string $saved ): array => self::markup( $saved, $markdown ), $texts );

		$gone  = array_keys( array_filter( $whole, static fn ( int $count, string $name ): bool => $count > ( $kept[ $name ] ?? 0 ), ARRAY_FILTER_USE_BOTH ) );
		$names = array();

		foreach ( $gone as $name ) {
			if ( '/' === $name[0] && in_array( substr( $name, 1 ), $gone, true ) ) {
				continue;
			}

			list( $tag )     = explode( ' ', $name, 2 );
			list( $shown )   = explode( "\0", $name, 2 );
			$names[ $shown ] = $tag === $name || ! in_array( $tag, $gone, true );
		}

		// Tags that were none before: WordPress takes `a < b and c > d` for one, and what is in it goes. Those of a comment are only shown now.
		$made = ! isset( $names[ self::COMMENT ] ) && array() !== array_filter( $kept, static fn ( int $count, string $name ): bool => ! str_contains( $name, ' ' ) && $count > ( $whole[ $name ] ?? 0 ), ARRAY_FILTER_USE_BOTH );

		// In Markdown `<!--` in a line of code begins no comment, but WordPress ends one there.
		$made = $made || ( $markdown && ( $kept[ self::COMMENT ] ?? 0 ) > ( $whole[ self::COMMENT ] ?? 0 ) );

		// The text of a page also changes with an element that goes, such as by what was in a script.
		$names[ self::TEXT ] = $made || ! empty( $names[ self::TEXT ] ) || ( array() === $gone && $all !== $left );

		return array_keys( array_filter( $names ) );
	}

	/**
	 * Whether two pieces of markup say the same, however each is written:
	 * the same elements with the same attributes, rules of a `style` and
	 * comments, and the same text.
	 *
	 * @param string $one   Markup.
	 * @param string $other Markup.
	 * @return bool
	 */
	public static function are_alike( string $one, string $other ): bool {
		return $one === $other || self::markup( $one ) == self::markup( $other ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- In whatever order the attributes are.
	}

	/**
	 * What `removed_from()` found, for a sentence.
	 *
	 * @param string[] $names What was or would be removed.
	 * @return string Such as "<iframe> and <img srcset>".
	 */
	public static function named( array $names ): string {
		$text  = __( 'text after a "<"', 'sitechorus' );
		$shown = array_map( static fn ( string $name ): string => self::TEXT === $name ? $text : '<' . $name . '>', array_slice( array_values( $names ), 0, self::NAMED ) );

		if ( count( $names ) > self::NAMED ) {
			$shown[] = '…';
		}

		return array() === $shown ? __( 'HTML', 'sitechorus' ) : wp_sprintf_l( '%l', $shown );
	}

	/**
	 * How many there are of everything in a text that WordPress could
	 * remove: elements, their attributes with their values, the rules of a
	 * `style`, and comments, also in the settings of blocks. And the text
	 * that visitors read.
	 *
	 * @param string $text    Text.
	 * @param bool   $closers Whether the ends of elements count too: in HTML one without an element is nothing, in Markdown it can stand in code.
	 * @return array{0:array<string,int>,1:string} How many, by name (the value or rule follows the name after a null byte), and the text.
	 */
	private static function markup( string $text, bool $closers = false ): array {
		$found = array();
		$read  = '';
		$parts = array( $text );

		foreach ( str_contains( $text, '<!-- wp:' ) ? parse_blocks( $text ) : array() as $block ) {
			$parts = array_merge( $parts, self::settings( $block ) );
		}

		foreach ( $parts as $part ) {
			$tags = new WP_HTML_Tag_Processor( $part );

			while ( $tags->next_token() ) {
				$is_text = in_array( $tags->get_token_type(), array( '#text', '#tag' ), true );
				$read   .= $is_text ? $tags->get_modifiable_text() : '';

				foreach ( $closers && $tags->is_tag_closer() ? array( '/' . strtolower( (string) $tags->get_tag() ) ) : self::names_of( $tags ) as $name ) {
					$found[ $name ] = ( $found[ $name ] ?? 0 ) + 1;
				}
			}
		}

		return array( $found, (string) preg_replace( array( '~[\x00-\x08\x0B\x0C\x0E-\x1F]+~', '~\s+~' ), array( '', ' ' ), $read ) );
	}

	/**
	 * The names `markup()` counts for one tag, comment or text.
	 *
	 * @param WP_HTML_Tag_Processor $tags The text, at the tag, comment or text.
	 * @return list<string>
	 */
	private static function names_of( WP_HTML_Tag_Processor $tags ): array {
		$type = $tags->get_token_type();

		if ( '#comment' === $type && WP_HTML_Tag_Processor::COMMENT_AS_HTML_COMMENT === $tags->get_comment_type() ) {
			return '' === trim( $tags->get_modifiable_text() ) ? array() : array( self::COMMENT );
		}

		if ( '#doctype' === $type ) {
			return array( '!doctype' );
		}

		if ( '#tag' !== $type ) {
			// What a browser takes for a comment, such as the code of a server. An empty one is nothing.
			return '#text' === $type || '' === trim( $tags->get_modifiable_text() ) ? array() : array( self::TEXT );
		}

		if ( $tags->is_tag_closer() ) {
			return array();
		}

		$tag   = mb_strimwidth( strtolower( (string) $tags->get_tag() ), 0, 60, '…' );
		$tag   = str_ends_with( $tag, ':' ) ? $tag . '//…' : $tag;
		$names = array( $tag );

		foreach ( $tags->get_attribute_names_with_prefix( '' ) ?? array() as $attribute ) {
			$name  = $tag . ' ' . $attribute;
			$value = $tags->get_attribute( $attribute );
			$value = is_string( $value ) ? strtolower( (string) preg_replace( '~[\x00-\x20]+~', '', $value ) ) : '';

			if ( in_array( $attribute, self::HINTS, true ) || ( '' === $value && in_array( $attribute, self::LISTS, true ) ) ) {
				continue;
			}

			$names[] = $name;

			foreach ( 'style' === $attribute ? array_filter( explode( ';', $value ), static fn ( string $rule ): bool => str_contains( $rule, ':' ) ) : array( $value ) as $part ) {
				$names[] = $name . "\0" . $part;
			}
		}

		return $names;
	}

	/**
	 * The texts with HTML in the settings of a block and the blocks in it,
	 * which WordPress filters like the content.
	 *
	 * @param array<array-key,mixed> $block Block, as parsed.
	 * @return list<string>
	 */
	private static function settings( array $block ): array {
		$texts    = array();
		$settings = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();

		array_walk_recursive(
			$settings,
			static function ( mixed $value ) use ( &$texts ): void {
				if ( is_string( $value ) && str_contains( $value, '<' ) ) {
					$texts[] = $value;
				}
			}
		);

		foreach ( is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array() as $inner ) {
			$texts = array_merge( $texts, is_array( $inner ) ? self::settings( $inner ) : array() );
		}

		return $texts;
	}

	/**
	 * The filters as they are now: the priority of each, or false when it
	 * is not added.
	 *
	 * @return list<int|false>
	 */
	public static function state(): array {
		$state = array();

		foreach ( self::FILTERS as $filter ) {
			$priority = has_filter( $filter[0], $filter[1] );
			$state[]  = is_int( $priority ) ? $priority : false;
		}

		return $state;
	}

	/**
	 * Add WordPress's filters, or take them away. Filters already as asked
	 * are not touched, so their order among other callbacks stays.
	 *
	 * @param bool $filtered Whether saves are filtered.
	 */
	private static function set( bool $filtered ): void {
		foreach ( self::FILTERS as $filter ) {
			$added = false !== has_filter( $filter[0], $filter[1] );

			if ( $filtered && ! $added ) {
				add_filter( $filter[0], $filter[1], $filter[2] );
			} elseif ( ! $filtered && $added ) {
				self::remove( $filter[0], $filter[1] );
			}
		}
	}

	/**
	 * Put the filters back as they were.
	 *
	 * @param list<int|false> $before The state before the write.
	 */
	private static function restore( array $before ): void {
		foreach ( self::FILTERS as $index => $filter ) {
			$was     = $before[ $index ] ?? false;
			$now     = has_filter( $filter[0], $filter[1] );
			$current = is_int( $now ) ? $now : false;

			if ( $current === $was ) {
				continue;
			}

			self::remove( $filter[0], $filter[1] );

			if ( false !== $was ) {
				add_filter( $filter[0], $filter[1], $was );
			}
		}
	}

	/**
	 * Remove a filter at whatever priority it was added.
	 *
	 * @param string $hook     Hook.
	 * @param string $callback Callback.
	 */
	private static function remove( string $hook, string $callback ): void {
		$priority = has_filter( $hook, $callback );

		while ( is_int( $priority ) ) {
			remove_filter( $hook, $callback, $priority );

			$next = has_filter( $hook, $callback );

			if ( $next === $priority ) {
				// The filter would not go; stop rather than loop.
				return;
			}

			$priority = $next;
		}
	}
}
