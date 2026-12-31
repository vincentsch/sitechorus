<?php
/**
 * Potting Shed Child: a fictional theme written for WPML (test fixture).
 *
 * @package PottingShedChild
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'after_setup_theme',
	static function () {
		foreach ( potting_shed_texts() as $name => $text ) {
			do_action( 'wpml_register_single_string', 'Potting Shed', $name, $text );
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

/**
 * The theme's texts, registered as WPML single strings.
 *
 * @return array<string,string>
 */
function potting_shed_texts() {
	return array(
		'opening-hours' => 'Opening hours',
		'visit-us'      => 'Visit us',
	);
}

/**
 * The page a page builder module links to, in the current language, the
 * way page builders ask WPML (the original when there is no translation).
 *
 * @return string
 */
function potting_shed_linked_page_url() {
	$page = (int) get_option( 'potting_shed_linked_page', 0 );

	if ( $page <= 0 ) {
		return '';
	}

	return (string) get_permalink( (int) apply_filters( 'wpml_object_id', $page, 'page', true ) );
}
