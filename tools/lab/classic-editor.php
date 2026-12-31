<?php
/**
 * Plugin Name: SiteChorus lab: the classic editor for chosen posts
 * Description: Opens the posts that carry the lab meta `_sitechorus_lab_classic_editor` in the classic editor, as the Classic Editor plugin would, so the browser tests and screenshots reach SiteChorus's "Translations" box. Every other post keeps the block editor. Installed on the browser labs only (tools/lab/editor-scenario.php `classic` marks a post).
 *
 * @package SiteChorus\Tools
 */

add_filter(
	'use_block_editor_for_post',
	static function ( $use_block_editor, $post ) {
		return $post instanceof WP_Post && get_post_meta( $post->ID, '_sitechorus_lab_classic_editor', true ) ? false : $use_block_editor;
	},
	10,
	2
);
