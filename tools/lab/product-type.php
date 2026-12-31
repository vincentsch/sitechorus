<?php
/**
 * Plugin Name: SiteChorus lab product type
 * Description: A fictional `product` post type for the bilingual lab seeds and the bench. Its single base (`product`) and archive base (`products`) differ on purpose.
 *
 * @package SiteChorus\Tools
 */

/**
 * Register the lab's product post type.
 */
function sitechorus_lab_register_product_type(): void {
	register_post_type(
		'product',
		array(
			'label'        => 'Products',
			'public'       => true,
			'has_archive'  => 'products',
			'rewrite'      => array( 'slug' => 'product' ),
			'show_in_rest' => true,
			'supports'     => array( 'title', 'editor', 'excerpt' ),
		)
	);
}

add_action( 'init', 'sitechorus_lab_register_product_type' );
