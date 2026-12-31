<?php
/**
 * Reading a gettext template (.pot).
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Strings;

/**
 * The texts of a `.pot` file a theme or plugin ships: each entry's
 * `msgctxt`, `msgid` and `msgid_plural`, with strings continued over
 * several lines and C escapes decoded. The header entry (empty `msgid`)
 * and obsolete entries (`#~`) are left out. The domain is the one the
 * header names (`X-Domain`), else the one given.
 */
final class PotFile {

	/**
	 * The texts of a template.
	 *
	 * @param string        $contents The file's contents.
	 * @param string        $domain   Text domain when the header names none.
	 * @param callable|null $shown    Whether visitors see an entry, from its context and its `#:` references without line numbers; null for all.
	 * @phpstan-param (callable(string,list<string>):bool)|null $shown
	 * @return list<FoundText>
	 */
	public static function read( string $contents, string $domain, ?callable $shown = null ): array {
		$entries = array();
		$entry   = array();
		$field   = '';

		$lines = preg_split( '/\r\n|\r|\n/', $contents );

		foreach ( false === $lines ? array() : $lines as $line ) {
			$line = trim( $line );

			if ( '' === $line ) {
				$entries[] = $entry;
				$entry     = array();
				$field     = '';
				continue;
			}

			if ( str_starts_with( $line, '#' ) ) {
				if ( str_starts_with( $line, '#~' ) ) {
					$entry['obsolete'] = '1';
				} elseif ( str_starts_with( $line, '#:' ) ) {
					// Where the text comes from: "patterns/footer.php:12 theme.json".
					$entry['references'] = trim( ( $entry['references'] ?? '' ) . ' ' . substr( $line, 2 ) );
				}
				continue;
			}

			if ( 1 === preg_match( '/^(msgctxt|msgid_plural|msgid|msgstr(?:\[[0-9]+\])?)\s+"(.*)"$/', $line, $match ) ) {
				// A new msgctxt or msgid after a complete entry starts the next one.
				if ( in_array( $match[1], array( 'msgctxt', 'msgid' ), true ) && isset( $entry['msgid'] ) && ( 'msgctxt' === $match[1] || isset( $entry['msgstr'] ) ) ) {
					$entries[] = $entry;
					$entry     = array();
				}

				$field           = str_starts_with( $match[1], 'msgstr' ) ? 'msgstr' : $match[1];
				$entry[ $field ] = ( 'msgstr' === $field ? ( $entry['msgstr'] ?? '' ) : '' ) . self::unescape( $match[2] );
				continue;
			}

			if ( '' !== $field && 1 === preg_match( '/^"(.*)"$/', $line, $match ) ) {
				$entry[ $field ] = ( $entry[ $field ] ?? '' ) . self::unescape( $match[1] );
			}
		}//end foreach

		$entries[] = $entry;
		$texts     = array();

		foreach ( $entries as $item ) {
			if ( ! isset( $item['msgid'] ) ) {
				continue;
			}

			if ( '' === $item['msgid'] ) {
				if ( 1 === preg_match( '/^X-Domain:\s*(\S+)\s*$/mi', $item['msgstr'] ?? '', $header ) ) {
					$domain = $header[1];
				}
				continue;
			}

			if ( isset( $item['obsolete'] ) ) {
				continue;
			}

			$references = array();
			$split      = preg_split( '/\s+/', $item['references'] ?? '', -1, PREG_SPLIT_NO_EMPTY );

			foreach ( false === $split ? array() : $split as $reference ) {
				$references[] = (string) preg_replace( '/:\d+$/', '', $reference );
			}

			$texts[] = array(
				'original'   => $item['msgid'],
				'context'    => $item['msgctxt'] ?? '',
				'plural'     => $item['msgid_plural'] ?? null,
				'references' => array_values( array_unique( $references ) ),
			);
		}//end foreach

		return array_map( static fn ( array $text ): FoundText => new FoundText( $domain, $text['original'], $text['context'], $text['plural'], null === $shown || $shown( $text['context'], $text['references'] ) ), $texts );
	}

	/**
	 * A quoted gettext string's text.
	 *
	 * @param string $quoted Between the quotes.
	 * @return string
	 */
	private static function unescape( string $quoted ): string {
		return stripcslashes( $quoted );
	}
}
