<?php
/**
 * What the theme asked Polylang's functions on this page, as data attributes.
 *
 * @package GardenNotesChild
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'pll_current_language' ) ) {
	return;
}

$garden_notes_object  = get_queried_object();
$garden_notes_answers = array(
	'current'          => pll_current_language(),
	'current-locale'   => pll_current_language( 'locale' ),
	'current-name'     => pll_current_language( 'name' ),
	'default'          => pll_default_language(),
	'languages'        => pll_languages_list( array( 'fields' => 'slug' ) ),
	'language-numbers' => pll_languages_list( array( 'fields' => 'term_id' ) ),
	'home'             => pll_home_url(),
	'strings'          => array_map( 'pll__', garden_notes_texts() ),
	'mixed'            => garden_notes_mixed_posts(),
	'english-categories' => garden_notes_english_categories(),
	'switcher'         => wp_list_pluck( pll_the_languages( array( 'raw' => 1 ) ), 'url' ),
);

if ( $garden_notes_object instanceof WP_Post ) {
	$garden_notes_other = 'en' === garden_notes_language() ? 'de' : 'en';

	$garden_notes_answers['translations']  = pll_get_post_translations( $garden_notes_object->ID );
	$garden_notes_answers['post-language'] = pll_get_post_language( $garden_notes_object->ID );
	$garden_notes_answers['other-version'] = pll_get_post( $garden_notes_object->ID, $garden_notes_other );
}

if ( $garden_notes_object instanceof WP_Term ) {
	$garden_notes_answers['term-translations'] = pll_get_term_translations( $garden_notes_object->term_id );
	$garden_notes_answers['term-family']       = garden_notes_term_family( $garden_notes_object->term_id );
	$garden_notes_answers['term-language']     = pll_get_term_language( $garden_notes_object->term_id );
}

echo '<div id="garden-notes-languages" hidden';

foreach ( $garden_notes_answers as $garden_notes_name => $garden_notes_value ) {
	echo ' data-' . esc_attr( $garden_notes_name ) . '="' . esc_attr( is_string( $garden_notes_value ) ? $garden_notes_value : (string) wp_json_encode( $garden_notes_value ) ) . '"';
}

echo '></div>';
