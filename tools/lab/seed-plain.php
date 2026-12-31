<?php
/**
 * Seed a plain single-language lab site with fictional content.
 * Runs inside WordPress through `wp eval-file`.
 *
 * @package SiteChorus\Tools
 */

$sitechorus_categories = array();
foreach ( array( 'Baking', 'Garden', 'Travel notes' ) as $sitechorus_name ) {
	$sitechorus_term                           = wp_insert_term( $sitechorus_name, 'category' );
	$sitechorus_categories[ $sitechorus_name ] = is_wp_error( $sitechorus_term ) ? 0 : (int) $sitechorus_term['term_id'];
}

$sitechorus_posts = array(
	array( 'Rye bread with a slow starter', 'Baking', array( 'bread', 'starter' ), "Feed the starter the evening before. In the morning it should smell sour and sweet at once.\n\nMix flour, water and salt, then let the dough rest for an hour before shaping." ),
	array( 'Plum cake for a rainy Sunday', 'Baking', array( 'cake', 'plums' ), "Halve the plums and set them close together on the dough.\n\nA little cinnamon sugar on top is all it needs." ),
	array( 'Planting garlic in October', 'Garden', array( 'garlic', 'autumn' ), "Separate the cloves and push them into loose soil, pointed end up.\n\nCover with straw and forget about them until spring." ),
	array( 'Three quiet days on the island of Ellenholm', 'Travel notes', array( 'islands', 'walking' ), "The ferry leaves twice a day, and nobody seems to mind.\n\nWe walked the north shore and counted forty-one sheep." ),
	array( 'A notebook for the allotment', 'Garden', array( 'planning' ), "One page per bed, one line per sowing.\n\nAfter two seasons the notebook knows more than we do." ),
);

$sitechorus_day = 0;
foreach ( $sitechorus_posts as $sitechorus_post ) {
	++$sitechorus_day;
	wp_insert_post(
		array(
			'post_title'    => $sitechorus_post[0],
			'post_content'  => '<!-- wp:paragraph --><p>' . implode( '</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>', explode( "\n\n", $sitechorus_post[3] ) ) . '</p><!-- /wp:paragraph -->',
			'post_status'   => 'publish',
			'post_category' => array( $sitechorus_categories[ $sitechorus_post[1] ] ),
			'tags_input'    => $sitechorus_post[2],
			'post_date'     => gmdate( 'Y-m-d H:i:s', strtotime( '2026-10-01 +' . $sitechorus_day . ' days' ) ),
		)
	);
}

$sitechorus_about   = wp_insert_post(
	array(
		'post_title'   => 'About the journal',
		'post_content' => '<!-- wp:paragraph --><p>A fictional journal about baking, gardening and slow travel, written for testing.</p><!-- /wp:paragraph -->',
		'post_status'  => 'publish',
		'post_type'    => 'page',
	)
);
$sitechorus_contact = wp_insert_post(
	array(
		'post_title'   => 'Contact',
		'post_content' => '<!-- wp:paragraph --><p>Write to hello@lab.invalid. Nobody will answer, because this site is made up.</p><!-- /wp:paragraph -->',
		'post_status'  => 'publish',
		'post_type'    => 'page',
	)
);

wp_delete_post( 1, true );
wp_delete_post( 2, true );

update_option( 'blogdescription', 'Notes from a fictional kitchen and garden' );

$sitechorus_menu = wp_create_nav_menu( 'Main menu' );
if ( ! is_wp_error( $sitechorus_menu ) ) {
	foreach ( array( $sitechorus_about, $sitechorus_contact ) as $sitechorus_page ) {
		wp_update_nav_menu_item(
			$sitechorus_menu,
			0,
			array(
				'menu-item-object-id' => $sitechorus_page,
				'menu-item-object'    => 'page',
				'menu-item-type'      => 'post_type',
				'menu-item-status'    => 'publish',
			)
		);
	}
}

WP_CLI::success( 'Seeded 5 posts, 2 pages, 3 categories and a menu.' );
