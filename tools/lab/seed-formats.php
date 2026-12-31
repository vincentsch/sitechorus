<?php
/**
 * Add one post in each content format to a lab site: blocks, classic HTML,
 * Markdown (Githuber MD) and a LiveCanvas-style page. Runs inside WordPress
 * through `wp eval-file`, after the bilingual seed. The content comes from
 * the plugin-free fixtures in tests/fixtures/formats, which carry their
 * format markers directly.
 *
 * @package SiteChorus\Tools
 */

use SiteChorus\Security\Actor;
use SiteChorus\Sync\ContentFormat;
use SiteChorus\Sync\FormatWriter;
use SiteChorus\Sync\PostSegmenter;
use SiteChorus\Support\ServiceError;

$sitechorus_fixtures = dirname( __DIR__, 2 ) . '/tests/fixtures/formats/';

// The seed is trusted: markup is stored exactly as in the fixtures.
kses_remove_filters();

$sitechorus_seeded = array(
	wp_insert_post(
		array(
			'post_title'   => 'Watering tomatoes properly',
			'post_name'    => 'watering-tomatoes',
			'post_excerpt' => 'Morning water, dry leaves and a little patience.',
			'post_content' => (string) file_get_contents( $sitechorus_fixtures . 'blocks-post.html' ),
			'post_status'  => 'publish',
		)
	),
	wp_insert_post(
		array(
			'post_title'   => 'Sowing beans in May',
			'post_name'    => 'sowing-beans',
			'post_content' => (string) file_get_contents( $sitechorus_fixtures . 'blocks-spacing.html' ),
			'post_status'  => 'publish',
		)
	),
	wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_title'   => 'About our allotment',
			'post_name'    => 'about-our-allotment',
			'post_content' => (string) file_get_contents( $sitechorus_fixtures . 'classic-page.html' ),
			'post_status'  => 'publish',
		)
	),
);

$sitechorus_markdown = wp_insert_post(
	array(
		'post_title'  => 'Baking rye bread with a slow starter',
		'post_name'   => 'baking-rye-bread',
		'post_status' => 'publish',
	)
);
update_post_meta( $sitechorus_markdown, ContentFormat::MARKDOWN_META, '1' );
update_post_meta( $sitechorus_markdown, ContentFormat::MARKDOWN_EDITOR_META, 'yes' );
( new FormatWriter() )->save( Actor::system(), $sitechorus_markdown, ContentFormat::Markdown, array( 'post_content_filtered' => (string) file_get_contents( $sitechorus_fixtures . 'markdown-post.md' ) ) );
$sitechorus_seeded[] = $sitechorus_markdown;

$sitechorus_livecanvas = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_title'   => 'Gardens that grow with you',
		'post_name'    => 'gardens',
		'post_content' => (string) file_get_contents( $sitechorus_fixtures . 'livecanvas-page.html' ),
		'post_status'  => 'publish',
	)
);
update_post_meta( $sitechorus_livecanvas, ContentFormat::LIVECANVAS_META, '1' );
update_post_meta( $sitechorus_livecanvas, '_wp_page_template', 'page-templates/empty.php' );
$sitechorus_seeded[] = $sitechorus_livecanvas;

kses_init_filters();

foreach ( $sitechorus_seeded as $sitechorus_id ) {
	$sitechorus_post = get_post( $sitechorus_id );

	if ( ! $sitechorus_post instanceof WP_Post ) {
		WP_CLI::error( 'A format post could not be created.' );
	}

	try {
		$sitechorus_segments = ( new PostSegmenter() )->segment( $sitechorus_post );
		WP_CLI::log( sprintf( '%s %d "%s": %s, %d parts.', $sitechorus_post->post_type, $sitechorus_id, $sitechorus_post->post_title, $sitechorus_segments->format->value, count( $sitechorus_segments->segments() ) ) );
	} catch ( ServiceError $sitechorus_error ) {
		WP_CLI::log( sprintf( '%s %d "%s": %s', $sitechorus_post->post_type, $sitechorus_id, $sitechorus_post->post_title, $sitechorus_error->getMessage() ) );
	}
}
