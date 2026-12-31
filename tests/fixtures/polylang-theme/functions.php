<?php
/**
 * Garden Notes Child: a fictional theme written for Polylang (test fixture).
 *
 * @package GardenNotesChild
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'wp_enqueue_scripts',
	static function () {
		wp_enqueue_style( 'twenty-twenty-one-style', get_template_directory_uri() . '/style.css', array(), '1.0.0' );
	}
);

add_action(
	'after_setup_theme',
	static function () {
		if ( function_exists( 'pll_register_string' ) ) {
			foreach ( garden_notes_texts() as $text ) {
				pll_register_string( 'garden-notes-' . sanitize_title( $text ), $text, 'Garden Notes' );
			}
		}
	},
	20
);

add_action(
	'wp_footer',
	static function () {
		get_template_part( 'template-parts/language-answers' );
	}
);

add_action(
	'wp_body_open',
	static function () {
		if ( function_exists( 'pll_the_languages' ) ) {
			echo '<ul class="garden-notes-switcher">';
			pll_the_languages( array( 'show_flags' => 1 ) );
			echo '</ul>';
		}
	}
);

/**
 * The theme's texts, translated with Polylang's strings.
 *
 * @return string[]
 */
function garden_notes_texts() {
	return array( 'Read more', 'Opening hours' );
}

/**
 * The current language's code, with the address as a fallback before
 * Polylang knows it (as themes written for Polylang often do).
 *
 * @return string
 */
function garden_notes_language() {
	$language = function_exists( 'pll_current_language' ) ? pll_current_language( 'slug' ) : '';

	return is_string( $language ) && '' !== $language ? $language : 'en';
}

/**
 * Every ID of a term's translation family.
 *
 * @param int $term_id Term ID.
 * @return int[]
 */
function garden_notes_term_family( $term_id ) {
	$ids = array_map( 'intval', array_values( pll_get_term_translations( $term_id ) ) );
	sort( $ids );

	return $ids;
}

/**
 * Posts of every language, one per translation group, the current
 * language's version preferred: the mixed listing themes build for
 * languages with few translations.
 *
 * @param int $limit Most posts.
 * @return int[]
 */
function garden_notes_mixed_posts( $limit = 10 ) {
	$all = get_posts(
		array(
			'post_type'        => 'post',
			'lang'             => '',
			'suppress_filters' => true,
			'numberposts'      => 100,
			'fields'           => 'ids',
			'orderby'          => 'ID',
			'order'            => 'ASC',
		)
	);

	$current = garden_notes_language();
	$best    = array();

	foreach ( $all as $post_id ) {
		$translations = pll_get_post_translations( $post_id );
		$key          = $translations ? min( $translations ) : $post_id;
		$preferred    = isset( $translations[ $current ] ) && 'publish' === get_post_status( $translations[ $current ] ) ? $translations[ $current ] : null;

		if ( null !== $preferred ) {
			$best[ $key ] = (int) $preferred;
		} elseif ( ! isset( $best[ $key ] ) ) {
			$best[ $key ] = (int) $post_id;
		}
	}

	return array_slice( array_values( array_unique( $best ) ), 0, $limit );
}

/**
 * The English categories, also on pages in another language.
 *
 * @return int[]
 */
function garden_notes_english_categories() {
	$terms = get_terms(
		array(
			'taxonomy'   => 'category',
			'lang'       => 'en',
			'hide_empty' => false,
			'fields'     => 'ids',
		)
	);

	return is_array( $terms ) ? array_map( 'intval', $terms ) : array();
}
