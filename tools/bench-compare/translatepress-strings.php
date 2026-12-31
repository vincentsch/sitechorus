<?php
/**
 * Fill TranslatePress's German translations from the benchmark site's
 * content definition. Runs inside WordPress through `wp eval-file`, after
 * every German page was rendered once, so TranslatePress registered the
 * texts it found. Writes the German text of every registered text the
 * content defines through TranslatePress's own query class, as a reviewed
 * translation. A registered text the content does not define comes from
 * WordPress or the theme (a date, an archive month): it keeps its English
 * text as its reviewed translation, as it stays English in the other labs,
 * which have no German language files. So every German page is fully
 * translated, as on a finished site, and TranslatePress does not look up
 * untranslated texts while a page is measured. Prints a JSON summary: how
 * many texts TranslatePress registered, how many got their German text,
 * and the texts kept in English. With the argument `count`, it only prints
 * how many texts TranslatePress has registered.
 *
 * @package SiteChorus\Tools
 */

// The German texts of the site's content.
require_once __DIR__ . '/content.php';

if ( ! class_exists( 'TRP_Translate_Press' ) ) {
	WP_CLI::error( 'TranslatePress is not active.' );
}

$sitechorus_bench_query = TRP_Translate_Press::get_trp_instance()->get_component( 'query' );
$sitechorus_bench_table = $sitechorus_bench_query->get_table_name( 'de_DE', 'en_US' );

// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reads TranslatePress's own table on a lab site.
$sitechorus_bench_rows = $GLOBALS['wpdb']->get_results( 'SELECT id, original, translated, status FROM `' . esc_sql( $sitechorus_bench_table ) . '`', ARRAY_A );
$sitechorus_bench_rows = is_array( $sitechorus_bench_rows ) ? $sitechorus_bench_rows : array();

if ( isset( $args[0] ) && 'count' === $args[0] ) {
	WP_CLI::line( (string) wp_json_encode( array( 'registered' => count( $sitechorus_bench_rows ) ) ) );

	return;
}

/**
 * A text as a page shows it, for comparing: entities decoded, spaces
 * collapsed.
 *
 * @param string $text Text.
 * @return string
 */
function sitechorus_bench_normalized( string $text ): string {
	return trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
}

$sitechorus_bench_texts = array();

foreach ( SiteChorusBenchContent::texts() as $sitechorus_bench_english => $sitechorus_bench_german ) {
	$sitechorus_bench_texts[ sitechorus_bench_normalized( $sitechorus_bench_english ) ] = $sitechorus_bench_german;
}

/**
 * The German text of a registered text: the content's own, or for a
 * document title ("Post title – Site title") each part's.
 *
 * @param string               $original The registered text.
 * @param array<string,string> $texts    Normalized English text => German text.
 * @return string|null
 */
function sitechorus_bench_german( string $original, array $texts ): ?string {
	$text = sitechorus_bench_normalized( $original );

	if ( isset( $texts[ $text ] ) ) {
		return $texts[ $text ];
	}

	$parts = explode( ' – ', $text );

	if ( count( $parts ) > 1 ) {
		$german = array();

		foreach ( $parts as $part ) {
			if ( ! isset( $texts[ $part ] ) ) {
				return null;
			}

			$german[] = $texts[ $part ];
		}

		return implode( ' &#8211; ', $german );
	}

	return null;
}

$sitechorus_bench_updates = array();
$sitechorus_bench_kept    = array();
$sitechorus_bench_german  = 0;

foreach ( $sitechorus_bench_rows as $sitechorus_bench_row ) {
	$sitechorus_bench_original = (string) $sitechorus_bench_row['original'];
	$sitechorus_bench_text     = sitechorus_bench_german( $sitechorus_bench_original, $sitechorus_bench_texts );

	if ( null === $sitechorus_bench_text ) {
		if ( '' !== (string) $sitechorus_bench_row['translated'] ) {
			continue;
		}

		$sitechorus_bench_kept[] = $sitechorus_bench_original;
		$sitechorus_bench_text   = $sitechorus_bench_original;
	} else {
		++$sitechorus_bench_german;
	}

	$sitechorus_bench_updates[] = array(
		'id'         => (int) $sitechorus_bench_row['id'],
		'original'   => $sitechorus_bench_original,
		'translated' => $sitechorus_bench_text,
		'status'     => $sitechorus_bench_query->get_constant_human_reviewed(),
	);
}//end foreach

foreach ( array_chunk( $sitechorus_bench_updates, 200 ) as $sitechorus_bench_chunk ) {
	$sitechorus_bench_query->update_strings( $sitechorus_bench_chunk, 'de_DE', array( 'id', 'original', 'translated', 'status' ) );
}

sort( $sitechorus_bench_kept );

WP_CLI::line(
	(string) wp_json_encode(
		array(
			'registered' => count( $sitechorus_bench_rows ),
			'translated' => $sitechorus_bench_german,
			'kept'       => $sitechorus_bench_kept,
		),
		JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
	)
);
