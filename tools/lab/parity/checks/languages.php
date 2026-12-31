<?php
/**
 * Each address is in the same language as before: `<html lang>` (now the
 * language tag, `en` and `de`, where Polylang printed `en-US` and `de-DE`),
 * `og:locale` and each feed's language (parity item 1). Every German
 * address answers in German, every other one in English.
 *
 * @package SiteChorus\Tools
 */

return array(
	'languages' => array(
		'items'  => array( '1' ),
		'reuse'  => 'http',
		'fields' => array( 'lang', 'og_locale', 'language' ),
		'run'    => static function ( SiteChorusParityComparison $comparison ): array {
			$problems = array();
			$checked  = 0;

			foreach ( $comparison->pages( 'after' ) as $path => $page ) {
				if ( 'html' !== ( $page['kind'] ?? '' ) || 200 !== $page['status'] ) {
					continue;
				}

				$expected = str_starts_with( (string) $path, SiteChorusParityComparison::GERMAN ) ? 'de' : 'en';
				++$checked;

				if ( SiteChorusParityComparison::language_tag( (string) $page['lang'] ) !== $expected ) {
					$problems[] = sprintf( 'after the move: %s answers in "%s", expected %s', $path, $page['lang'], $expected );
				}
			}

			return array(
				'evidence' => $checked . ' pages in the language of their address',
				'problems' => $problems,
			);
		},
	),
);
