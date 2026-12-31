<?php
/**
 * Print what the admin browser tests need of a lab seeded with the
 * polylang seed (`tools/lab.sh create <name> --seed polylang`): the
 * administrator's account and the seed's manifest. Runs inside WordPress
 * through `wp eval-file` and changes nothing.
 *
 * @package SiteChorus\Tools
 */

$sitechorus_manifest = json_decode( (string) file_get_contents( WP_CONTENT_DIR . '/sitechorus-lab-seed.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Lab seed output.

echo wp_json_encode(
	array(
		'admins'   => array(
			'default' => array(
				'login'    => 'admin',
				'password' => 'password',
			),
		),
		'manifest' => is_array( $sitechorus_manifest ) ? $sitechorus_manifest : array(),
	),
	JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
);
