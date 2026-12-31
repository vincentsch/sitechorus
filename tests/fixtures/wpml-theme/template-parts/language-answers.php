<?php
/**
 * What the theme asked WPML on this page, as data attributes.
 *
 * @package PottingShedChild
 */

defined( 'ABSPATH' ) || exit;

$potting_shed_current   = apply_filters( 'wpml_current_language', null );
$potting_shed_languages = apply_filters( 'wpml_active_languages', null, 'skip_missing=0&orderby=code' );
$potting_shed_object    = get_queried_object();
$potting_shed_urls      = array();
$potting_shed_missing   = array();
$potting_shed_ids       = array();
$potting_shed_details   = null;
$potting_shed_other     = null;

foreach ( is_array( $potting_shed_languages ) ? $potting_shed_languages : array() as $potting_shed_code => $potting_shed_language ) {
	$potting_shed_urls[ $potting_shed_code ] = $potting_shed_language['url'];

	if ( ! empty( $potting_shed_language['missing'] ) ) {
		$potting_shed_missing[] = $potting_shed_code;
	}
}

if ( $potting_shed_object instanceof WP_Post ) {
	foreach ( array_keys( $potting_shed_urls ) as $potting_shed_code ) {
		$potting_shed_ids[ $potting_shed_code ] = apply_filters( 'wpml_object_id', $potting_shed_object->ID, $potting_shed_object->post_type, false, $potting_shed_code );
	}

	$potting_shed_details = apply_filters(
		'wpml_element_language_details',
		null,
		array(
			'element_id'   => $potting_shed_object->ID,
			'element_type' => $potting_shed_object->post_type,
		)
	);
	$potting_shed_other   = function_exists( 'icl_object_id' ) ? icl_object_id( $potting_shed_object->ID, $potting_shed_object->post_type, true, 'en' === $potting_shed_current ? 'de' : 'en' ) : null;
}

$potting_shed_strings = array();

foreach ( potting_shed_texts() as $potting_shed_name => $potting_shed_text ) {
	$potting_shed_strings[] = apply_filters( 'wpml_translate_single_string', $potting_shed_text, 'Potting Shed', $potting_shed_name );
}
?>
<div id="potting-shed-languages" hidden
	data-current="<?php echo esc_attr( (string) $potting_shed_current ); ?>"
	data-default="<?php echo esc_attr( (string) apply_filters( 'wpml_default_language', null ) ); ?>"
	data-languages="<?php echo esc_attr( wp_json_encode( $potting_shed_urls ) ); ?>"
	data-missing="<?php echo esc_attr( wp_json_encode( $potting_shed_missing ) ); ?>"
	data-translations="<?php echo esc_attr( wp_json_encode( $potting_shed_ids ) ); ?>"
	data-details="<?php echo esc_attr( wp_json_encode( $potting_shed_details ) ); ?>"
	data-other-version="<?php echo esc_attr( wp_json_encode( $potting_shed_other ) ); ?>"
	data-linked-page="<?php echo esc_attr( potting_shed_linked_page_url() ); ?>"
	data-strings="<?php echo esc_attr( wp_json_encode( $potting_shed_strings ) ); ?>"
></div>
