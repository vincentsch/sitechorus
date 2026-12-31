<?php
/**
 * Lab steps for SiteChorus in WordPress's own screens (the block editor's
 * Translations panel, the classic editor's box, the post lists, terms,
 * media and menus), for the browser tests and the screenshots. Runs inside
 * WordPress through `wp eval-file`, on a browser lab (the bilingual seed
 * plus tools/lab/seed-browser.php). Steps:
 *
 * - wp eval-file tools/lab/editor-scenario.php post <edition> <title>
 *       A published post in that language, linked to nothing. Prints its ID.
 * - wp eval-file tools/lab/editor-scenario.php classic <post>
 *       The post opens in the classic editor from now on (the lab
 *       mu-plugin tools/lab/classic-editor.php).
 * - wp eval-file tools/lab/editor-scenario.php ids
 *       The seed's objects the screenshots open: the Garden category, the
 *       tomato seedlings image and, on the classic lab, the primary menu.
 *       Prints `{ "term": …, "attachment": …, "menu": … }`.
 *
 * Fictional content only; no request leaves the lab.
 *
 * @package SiteChorus\Tools
 */

use SiteChorus\Editions\EditionContext;

// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- WP-CLI passes the step's arguments in $args.

$sitechorus_step = (string) ( $args[0] ?? '' );

switch ( $sitechorus_step ) {
	case 'post':
		$sitechorus_edition = (string) ( $args[1] ?? 'en' );
		$sitechorus_title   = (string) ( $args[2] ?? 'A post' );
		$sitechorus_post    = EditionContext::creating_in(
			$sitechorus_edition,
			static fn () => wp_insert_post(
				array(
					'post_title'   => $sitechorus_title,
					'post_status'  => 'publish',
					'post_author'  => 1,
					'post_content' => '<!-- wp:paragraph --><p>' . esc_html( $sitechorus_title ) . '.</p><!-- /wp:paragraph -->',
				),
				true
			)
		);

		if ( is_wp_error( $sitechorus_post ) ) {
			WP_CLI::error( $sitechorus_post->get_error_message() );
		}

		echo (int) $sitechorus_post;
		break;

	case 'classic':
		update_post_meta( (int) ( $args[1] ?? 0 ), '_sitechorus_lab_classic_editor', '1' );
		echo 'classic';
		break;

	case 'ids':
		$sitechorus_term  = get_term_by( 'slug', 'garden', 'category' );
		$sitechorus_image = get_posts(
			array(
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'name'        => 'tomato-seedlings',
				'numberposts' => 1,
				'fields'      => 'ids',
			)
		);
		$sitechorus_menus = get_nav_menu_locations();

		echo wp_json_encode(
			array(
				'term'               => $sitechorus_term instanceof WP_Term ? $sitechorus_term->term_id : 0,
				'attachment'         => (int) ( $sitechorus_image[0] ?? 0 ),
				// The image German pages show instead of it.
				'attachment_version' => (int) SiteChorus\Media\MediaVersions::stored()->version_of( (int) ( $sitechorus_image[0] ?? 0 ), 'de' ),
				'menu'               => (int) ( $sitechorus_menus['primary'] ?? 0 ),
			)
		);
		break;

	default:
		WP_CLI::error( 'Name a step: post, classic or ids.' );
}//end switch
