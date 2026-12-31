<?php
/**
 * The SEO field scenario on an SEO plugin's lab. Runs inside WordPress
 * through `wp eval-file` with the plugin's ID as the argument, on a lab
 * created with `--seo` (the fake AI client backs WordPress AI):
 *
 * 1. a new English post with an SEO title (with the plugin's template
 *    variables) and description gets its German translation from a run;
 * 2. a person edits the German SEO title in the plugin's editor fields, then
 *    the English SEO description, both through the plugin's own save path;
 *    the German translation is outdated with exactly that one part;
 * 3. an update run translates only that part; the description changes
 *    again and an agent's parts (`wp sitechorus segments get` and `apply`)
 *    translate only that part. Each time the German content stays byte for
 *    byte the same and the German title edited by hand stays.
 *
 * Prints a JSON summary and fails with the problems found.
 *
 * @package SiteChorus\Tools
 */

use SiteChorus\Seo\Integrations\SeoPlugins;
use SiteChorus\Sync\SyncHooks;

$sitechorus_plugin = isset( $args[0] ) ? (string) $args[0] : '';
$sitechorus_seo    = SeoPlugins::active();
$sitechorus_issues = array();

if ( null === $sitechorus_seo || $sitechorus_seo->id() !== $sitechorus_plugin ) {
	WP_CLI::error( sprintf( 'The SEO plugin %s is not active, or SiteChorus cannot work with it.', $sitechorus_plugin ) );
}

wp_set_current_user( 1 );

/**
 * Run a SiteChorus command in this process and return its JSON answer.
 *
 * @param string $command Command after `wp`.
 * @return array<string,mixed>
 */
$sitechorus_cli = static function ( string $command ): array {
	$result = WP_CLI::runcommand(
		$command . ' --format=json',
		array(
			'return'     => 'all',
			'launch'     => false,
			'exit_error' => false,
		)
	);
	$stdout = (string) $result->stdout;
	$json   = json_decode( substr( $stdout, (int) strpos( $stdout, '{' ) ), true );

	if ( 0 !== $result->return_code || ! is_array( $json ) ) {
		WP_CLI::error( sprintf( '`wp %s` failed: %s %s', $command, $stdout, (string) $result->stderr ) );
	}

	return $json;
};

/**
 * Save SEO fields as a person does in the plugin's editor fields, through
 * the plugin's own save path.
 *
 * @param int                  $post_id Post.
 * @param array<string,string> $fields  `title` and `description`.
 */
$sitechorus_save_in_editor = static function ( int $post_id, array $fields ) use ( $sitechorus_plugin, $sitechorus_seo ): void {
	// phpcs:disable WordPress.Security.NonceVerification -- Simulates the post screen's request.
	switch ( $sitechorus_plugin ) {
		case 'tsf':
			// The post screen's save hook, which it adds on admin requests.
			add_action( 'save_post', array( \The_SEO_Framework\Data\Admin\Post::class, 'update_meta' ), 1 );
			$current = $sitechorus_seo->read_post( $post_id );
			$_POST   = array(
				'autodescription'     => wp_slash(
					array(
						'_genesis_title'       => $fields['title'] ?? ( $current['title'] ?? '' ),
						'_genesis_description' => $fields['description'] ?? ( $current['description'] ?? '' ),
					)
				),
				'tsf_post_nonce_name' => wp_create_nonce( 'tsf_post_nonce_action' ),
			);
			wp_update_post( array( 'ID' => $post_id ) );
			break;
		case 'yoast':
			static $metabox = null;
			$metabox      ??= new WPSEO_Metabox();
			$_POST          = array(
				'ID'                       => $post_id,
				'yoast_free_metabox_nonce' => wp_create_nonce( 'yoast_free_metabox' ),
			);
			foreach ( array(
				'title'       => 'yoast_wpseo_title',
				'description' => 'yoast_wpseo_metadesc',
			) as $name => $field ) {
				if ( isset( $fields[ $name ] ) ) {
					$_POST[ $field ] = wp_slash( $fields[ $name ] );
				}
			}
			wp_update_post( array( 'ID' => $post_id ) );
			break;
		case 'rank-math':
			// Its editor sends the fields in a request of their own, without saving the post.
			$meta = array();
			foreach ( $fields as $name => $text ) {
				$meta[ 'title' === $name ? 'rank_math_title' : 'rank_math_description' ] = $text;
			}
			$request = new WP_REST_Request( 'POST', '/rankmath/v1/updateMeta' );
			$request->set_body_params(
				array(
					'objectID'   => $post_id,
					'objectType' => 'post',
					'meta'       => $meta,
				)
			);
			rest_do_request( $request );
			break;
	}//end switch
	// phpcs:enable

	$_POST = array();
	// The end of the request runs the queued recompute.
	SyncHooks::follow_seo_edits();
};

$sitechorus_title = array(
	'tsf'       => 'Saving tomato seeds for next year',
	'yoast'     => '%%title%% for next year %%sep%% %%sitename%%',
	'rank-math' => '%title% for next year %sep% %sitename%',
)[ $sitechorus_plugin ];

// 1. A run creates the German translation.
$sitechorus_source = wp_insert_post(
	array(
		'post_title'   => 'Saving tomato seeds',
		'post_name'    => 'saving-tomato-seeds',
		'post_content' => "<!-- wp:paragraph -->\n<p>Ferment the seeds for three days.</p>\n<!-- /wp:paragraph -->",
		'post_status'  => 'publish',
		'post_date'    => '2026-10-27 09:00:00',
	)
);
$sitechorus_seo->write_post(
	$sitechorus_source,
	array(
		'title'       => $sitechorus_title,
		'description' => 'How to keep seeds from your best tomatoes.',
	)
);

$sitechorus_cli( "sitechorus translate {$sitechorus_source} --edition=de --source=wordpress-ai --publish --yes --wait" );

$sitechorus_report = $sitechorus_cli( "sitechorus sync {$sitechorus_source} --edition=de" );
$sitechorus_target = (int) $sitechorus_report['translation_id'];
$sitechorus_german = $sitechorus_seo->read_post( $sitechorus_target );

if ( ( $sitechorus_german['title'] ?? '' ) !== 'DE ' . $sitechorus_title ) {
	$sitechorus_issues[] = 'The run gave the German SEO title ' . wp_json_encode( $sitechorus_german['title'] ?? null ) . ' instead of the translation with its variables.';
}

if ( ( $sitechorus_german['description'] ?? '' ) !== 'DE How to keep seeds from your best tomatoes.' ) {
	$sitechorus_issues[] = 'The run did not translate the SEO description.';
}

$sitechorus_content = (string) get_post_field( 'post_content', $sitechorus_target );

// 2. A person edits the German title, then the English description, in the plugin's editor.
$sitechorus_save_in_editor( $sitechorus_target, array( 'title' => 'Tomatensamen fürs nächste Jahr' ) );
$sitechorus_save_in_editor( $sitechorus_source, array( 'description' => 'How to keep seeds from your sweetest tomatoes.' ) );

$sitechorus_report  = $sitechorus_cli( "sitechorus sync {$sitechorus_source} --edition=de" );
$sitechorus_changed = array_column( $sitechorus_report['change_set']['changed'], 'key' );

if ( 'outdated' !== $sitechorus_report['status'] || array( 'seo/description' ) !== $sitechorus_changed || array() !== $sitechorus_report['change_set']['added'] ) {
	$sitechorus_issues[] = 'After the edit in the editor the German translation is ' . $sitechorus_report['status'] . ' with the changed parts ' . wp_json_encode( $sitechorus_changed ) . '.';
}

/**
 * Check the German translation after an update.
 *
 * @param string $how         Which update.
 * @param string $description The expected German description.
 */
$sitechorus_check_update = static function ( string $how, string $description ) use ( &$sitechorus_issues, $sitechorus_seo, $sitechorus_target, $sitechorus_content, $sitechorus_cli, $sitechorus_source ): void {
	clean_post_cache( $sitechorus_target );
	$german = $sitechorus_seo->read_post( $sitechorus_target );

	if ( ( $german['description'] ?? '' ) !== $description ) {
		$sitechorus_issues[] = "{$how}: the German SEO description is " . wp_json_encode( $german['description'] ?? null ) . '.';
	}

	if ( ( $german['title'] ?? '' ) !== 'Tomatensamen fürs nächste Jahr' ) {
		$sitechorus_issues[] = "{$how}: the German SEO title edited by hand was replaced.";
	}

	if ( (string) get_post_field( 'post_content', $sitechorus_target ) !== $sitechorus_content ) {
		$sitechorus_issues[] = "{$how}: the German content changed.";
	}

	$status = $sitechorus_cli( "sitechorus sync {$sitechorus_source} --edition=de" )['status'];

	if ( 'up_to_date' !== $status ) {
		$sitechorus_issues[] = "{$how}: the German translation is {$status}.";
	}
};

// 3a. An update run.
$sitechorus_run   = $sitechorus_cli( "sitechorus sync {$sitechorus_source} --edition=de --update --source=wordpress-ai --yes --wait" );
$sitechorus_parts = (int) ( $sitechorus_run['job']['items'][0]['parts_updated'] ?? -1 );

if ( 1 !== $sitechorus_parts ) {
	$sitechorus_issues[] = "The update run updated {$sitechorus_parts} parts instead of one.";
}

$sitechorus_check_update( 'The update run', 'DE How to keep seeds from your sweetest tomatoes.' );

// 3b. An agent's parts.
$sitechorus_save_in_editor( $sitechorus_source, array( 'description' => 'How to keep seeds from your earliest tomatoes.' ) );

$sitechorus_batch = $sitechorus_cli( "sitechorus segments get {$sitechorus_source} --edition=de --only=changed" );
$sitechorus_keys  = array_column( $sitechorus_batch['segments'], 'key' );

if ( array( 'seo/description' ) !== $sitechorus_keys ) {
	$sitechorus_issues[] = 'The agent was asked for the parts ' . wp_json_encode( $sitechorus_keys ) . '.';
}

$sitechorus_file = wp_tempnam( 'sitechorus-parts' );
$sitechorus_sent = array();

foreach ( $sitechorus_batch['segments'] as $sitechorus_part ) {
	$sitechorus_sent[] = array(
		'key'  => $sitechorus_part['key'],
		'hash' => $sitechorus_part['hash'],
		'text' => 'Wie man Samen der frühesten Tomaten aufhebt.',
	);
}

file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A file for the command.
	$sitechorus_file,
	(string) wp_json_encode(
		array(
			'batch_id'           => $sitechorus_batch['batch_id'],
			'source_fingerprint' => $sitechorus_batch['source_fingerprint'],
			'segments'           => $sitechorus_sent,
		)
	)
);
$sitechorus_cli( "sitechorus segments apply {$sitechorus_source} --edition=de --file={$sitechorus_file}" );
wp_delete_file( $sitechorus_file );

$sitechorus_check_update( 'The agent\'s parts', 'Wie man Samen der frühesten Tomaten aufhebt.' );

WP_CLI::line(
	(string) wp_json_encode(
		array(
			'plugin'   => $sitechorus_plugin,
			'source'   => $sitechorus_source,
			'target'   => $sitechorus_target,
			'problems' => $sitechorus_issues,
		),
		JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
	)
);

if ( array() !== $sitechorus_issues ) {
	WP_CLI::error( 'The SEO field scenario found problems.' );
}
