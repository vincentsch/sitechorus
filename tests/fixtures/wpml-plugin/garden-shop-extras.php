<?php
/**
 * Plugin Name: Garden Shop Extras
 * Description: A fictional plugin written for WPML (test fixture). It ships a wpml-config.xml.
 * Version: 1.0.0
 *
 * @package GardenShopExtras
 */

defined( 'ABSPATH' ) || exit;

add_action( 'init', 'garden_shop_extras_register' );

/**
 * The plugin's product type, its range taxonomy and its notice block. None
 * is public, so only the plugin's wpml-config.xml makes them translatable.
 */
function garden_shop_extras_register() {
	if ( ! post_type_exists( 'garden_product' ) ) {
		register_post_type(
			'garden_product',
			array(
				'label'        => 'Garden products',
				'public'       => false,
				'show_ui'      => true,
				'show_in_rest' => true,
				'supports'     => array( 'title', 'editor', 'custom-fields' ),
			)
		);
	}

	if ( ! taxonomy_exists( 'garden_range' ) ) {
		register_taxonomy(
			'garden_range',
			'garden_product',
			array(
				'label'   => 'Ranges',
				'public'  => false,
				'show_ui' => true,
			)
		);
	}

	if ( ! WP_Block_Type_Registry::get_instance()->is_registered( 'garden-shop/notice' ) ) {
		register_block_type(
			'garden-shop/notice',
			array(
				'attributes' => array(
					'heading'     => array( 'type' => 'string' ),
					'buttonLabel' => array( 'type' => 'string' ),
					'link'        => array( 'type' => 'string' ),
					'tone'        => array( 'type' => 'string' ),
				),
			)
		);
	}
}
