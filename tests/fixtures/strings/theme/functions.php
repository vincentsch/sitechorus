<?php
/**
 * Birkenhof theme fixture: gettext calls the scanner reads.
 *
 * @package Birkenhof
 */

// Literal texts.
esc_html_e( 'Read more', 'birkenhof' );
echo esc_html__( 'Opening hours', 'birkenhof' );
echo esc_attr__( 'Search the garden', 'birkenhof' );
echo esc_html_x( 'Read more', 'button', 'birkenhof' );
_ex( 'Spring', 'season', 'birkenhof' );
echo esc_attr_x( 'Menu', 'navigation', 'birkenhof' );
printf( _n( '%d comment', '%d comments', $count, 'birkenhof' ), $count );
printf( _nx( '%s plant', '%s plants', $count, 'bed contents', 'birkenhof' ), $count );
echo \__( "Fresh \"vegetables\"\tdaily", 'birkenhof' );
/* translators: %s: Name of the gardener. */
printf( __( 'Planted by %1$s on %2$s', 'birkenhof' ), $name, $date );
_e( 'It\'s harvest time', 'birkenhof' );

// Built at runtime, or WordPress's own: skipped.
echo __( $label, 'birkenhof' );
echo __( 'Tomato ' . $kind, 'birkenhof' );
echo __( 'Summer', BIRKENHOF_DOMAIN );
echo __( 'Posts' );
echo _x( 'Draft', $context, 'birkenhof' );
$gardener->__( 'Not a call', 'birkenhof' );
Garden::_e( 'Not a call either', 'birkenhof' );

function birkenhof__( $text ) {
	return $text;
}
