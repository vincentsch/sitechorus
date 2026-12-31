<?php
/**
 * Lab steps for the Activity screen and the end-to-end editing scenario,
 * for the browser tests and the screenshots. Runs inside WordPress through
 * `wp eval-file`, on a browser lab. Steps:
 *
 * - wp eval-file tools/lab/activity-scenario.php story
 *       Entries as a site's week reads: the first administrator adds and
 *       launches German, runs a translation, edits a part by hand and
 *       settles a decision, marks every German translation that is not
 *       checked yet as up to date in one line, changes settings and who
 *       can translate and connects a tool; WP-CLI marks a post as up to
 *       date; SiteChorus rebuilds the language index; the translator (when
 *       the lab has one) translates theme texts. Only entries are written;
 *       no translation changes. Prints `{ "first": …, "last": …, "admin": … }`
 *       (the entries' row IDs and the administrator's user ID).
 * - wp eval-file tools/lab/activity-scenario.php runs <count>
 *       That many entries of SiteChorus starting and finishing German runs,
 *       for paging. Prints the same JSON.
 * - wp eval-file tools/lab/activity-scenario.php secret
 *       One entry whose stored details hold a token and a key, which the
 *       screen must never show. Prints the same JSON.
 * - wp eval-file tools/lab/activity-scenario.php remove <first> <last>
 *       Removes the entries with row IDs from first to last, as the steps
 *       above printed them.
 * - wp eval-file tools/lab/activity-scenario.php post <title>
 *       The ID of the post with this title.
 * - wp eval-file tools/lab/activity-scenario.php translation <post> <edition>
 *       The ID of the post's translation into the language, 0 for none.
 *
 * Fictional content only; no request leaves the lab.
 *
 * @package SiteChorus\Tools
 */

use SiteChorus\Admin\Labels;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Sync\Sync;

// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- WP-CLI passes the step's arguments in $args.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lab steps on SiteChorus's own activity table.

global $wpdb;

$sitechorus_step  = (string) ( $args[0] ?? '' );
$sitechorus_log   = new ActivityLog();
$sitechorus_admin = get_users(
	array(
		'role'    => 'administrator',
		'number'  => 1,
		'orderby' => 'ID',
		'fields'  => 'ID',
	)
);
$sitechorus_admin = (int) ( $sitechorus_admin[0] ?? 1 );

/**
 * The highest row ID of the activity table.
 *
 * @param ActivityLog $log Activity log.
 * @return int
 */
function sitechorus_activity_last_row( ActivityLog $log ): int {
	global $wpdb;

	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM %i', $log->name() ) );
}

/**
 * Prints the rows written since `$before`.
 *
 * @param ActivityLog $log    Activity log.
 * @param int         $before Highest row ID before the step.
 * @param int         $admin  The administrator's user ID.
 */
function sitechorus_activity_written( ActivityLog $log, int $before, int $admin ): void {
	echo wp_json_encode(
		array(
			'first' => $before + 1,
			'last'  => sitechorus_activity_last_row( $log ),
			'admin' => $admin,
		)
	);
}

/**
 * The ID of a post's translation into a language, or null.
 *
 * @param ObjectRef $post    Post.
 * @param string    $edition Edition ID.
 * @return int|null
 */
function sitechorus_activity_translation( ObjectRef $post, string $edition ): ?int {
	try {
		return ( new Sync() )->member_for( $post->id, $edition )?->ref->id;
	} catch ( \SiteChorus\Support\ServiceError $error ) {
		unset( $error );
		return null;
	}
}

switch ( $sitechorus_step ) {
	case 'story':
		$sitechorus_before = sitechorus_activity_last_row( $sitechorus_log );
		$sitechorus_person = Actor::user( $sitechorus_admin );
		$sitechorus_posts  = get_posts(
			array(
				'post_type'        => 'post',
				'numberposts'      => 2,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'fields'           => 'ids',
				'suppress_filters' => true,
			)
		);
		$sitechorus_first  = ObjectRef::post( (int) ( $sitechorus_posts[0] ?? 1 ) );
		$sitechorus_second = ObjectRef::post( (int) ( $sitechorus_posts[1] ?? $sitechorus_posts[0] ?? 1 ) );
		$sitechorus_job    = array(
			'job'    => 'lab-run-german',
			'source' => 'wordpress-ai',
		);

		$sitechorus_log->record( $sitechorus_person, 'edition_created', 'Added the language German (de). It is hidden until you make it live.', null, 'de', '', array( 'edition' => array( 'id' => 'de' ) ) );
		$sitechorus_log->record( $sitechorus_person, 'run_started', 'Started a run: 3 posts and 2 categories into German with WordPress AI.', null, 'de', '', $sitechorus_job );
		$sitechorus_log->record( $sitechorus_person, 'run_finished', 'Finished a run: 3 posts and 2 categories into German with WordPress AI. 5 done, 0 failed, 0 left out.', null, 'de', '', $sitechorus_job );
		$sitechorus_log->record(
			$sitechorus_person,
			'parts_saved',
			'Edited 1 part of ' . Labels::object( $sitechorus_first ) . ' by hand.',
			$sitechorus_first,
			'de',
			'',
			array(
				'parts'          => 1,
				'edited_by_hand' => true,
			)
		);
		$sitechorus_log->record( $sitechorus_person, 'edition_launched', 'Made German live. Visitors can see it now.', null, 'de' );
		$sitechorus_log->record( Actor::command_line(), 'marked_up_to_date', 'Marked ' . Labels::object( $sitechorus_second ) . ' as up to date.', $sitechorus_second, 'fr' );
		$sitechorus_log->record( $sitechorus_person, 'decision_settled', 'Kept the text of one part of ' . Labels::object( $sitechorus_first ) . ' after its original changed.', $sitechorus_first, 'de', '', array( 'resolution' => 'keep' ) );
		$sitechorus_log->record(
			$sitechorus_person,
			'marked_all_up_to_date',
			'Marked 12 German translations as up to date. 1 could not be marked.',
			null,
			'de',
			'',
			array(
				'marked'     => 12,
				'skipped'    => 1,
				'failed'     => 0,
				'items'      => array(
					array(
						'source_id'      => $sitechorus_second->id,
						'translation_id' => sitechorus_activity_translation( $sitechorus_second, 'de' ),
						'result'         => 'skipped',
						'code'           => 'sitechorus_forbidden',
					),
					array(
						'source_id'      => $sitechorus_first->id,
						'translation_id' => sitechorus_activity_translation( $sitechorus_first, 'de' ),
						'result'         => 'marked',
						'code'           => null,
					),
				),
				'items_more' => 11,
			)
		);
		$sitechorus_log->record( Actor::system(), 'index_rebuilt', 'Rebuilt the language index with 57 entries.' );
		$sitechorus_log->record( $sitechorus_person, 'settings_changed', 'Changed the language suggestion.', null, '', '', array( 'fields' => array( 'suggestion' ) ) );
		$sitechorus_log->record( $sitechorus_person, 'roles_changed', 'Changed who can translate. Editors can now translate.', null, '', '', array( 'editor' => array( 'translate' => true ) ) );
		$sitechorus_log->record( $sitechorus_person, 'tool_connected', 'Connected the tool "sitechorus CLI".', null, '', '', array( 'client' => 'sitechorus-cli' ) );

		$sitechorus_translator = get_user_by( 'login', 'translator' );

		if ( $sitechorus_translator instanceof WP_User ) {
			$sitechorus_log->record( Actor::user( $sitechorus_translator->ID ), 'strings_translated', 'Translated 2 theme or plugin texts into German.', null, 'de' );
		}

		sitechorus_activity_written( $sitechorus_log, $sitechorus_before, $sitechorus_admin );
		break;

	case 'runs':
		$sitechorus_before = sitechorus_activity_last_row( $sitechorus_log );
		$sitechorus_count  = max( 1, (int) ( $args[1] ?? 60 ) );
		$sitechorus_posts  = get_posts(
			array(
				'post_type'        => 'post',
				'numberposts'      => 5,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'fields'           => 'ids',
				'suppress_filters' => true,
			)
		);
		$sitechorus_posts  = array() === $sitechorus_posts ? array( 0 ) : $sitechorus_posts;

		for ( $sitechorus_index = 0; $sitechorus_index < $sitechorus_count; $sitechorus_index++ ) {
			$sitechorus_details = array( 'job' => 'lab-run-' . intdiv( $sitechorus_index, 2 ) );

			$sitechorus_title = '"' . get_the_title( $sitechorus_posts[ $sitechorus_index % count( $sitechorus_posts ) ] ) . '" into German with WordPress AI';

			if ( 0 === $sitechorus_index % 2 ) {
				$sitechorus_log->record( Actor::user( $sitechorus_admin ), 'run_started', 'Started a run: ' . $sitechorus_title . '.', null, 'de', '', $sitechorus_details );
			} else {
				$sitechorus_log->record( Actor::user( $sitechorus_admin ), 'run_finished', 'Finished a run: ' . $sitechorus_title . '. 1 done, 0 failed, 0 left out.', null, 'de', '', $sitechorus_details );
			}
		}

		sitechorus_activity_written( $sitechorus_log, $sitechorus_before, $sitechorus_admin );
		break;

	case 'secret':
		$sitechorus_before = sitechorus_activity_last_row( $sitechorus_log );
		$sitechorus_log->record(
			Actor::user( $sitechorus_admin ),
			'personal_token_created',
			'Created a personal access token "Lab laptop".',
			null,
			'',
			'',
			array(
				'name'    => 'Lab laptop',
				'token'   => 'lab-token-never-shown',
				'api_key' => 'lab-key-never-shown',
			)
		);
		sitechorus_activity_written( $sitechorus_log, $sitechorus_before, $sitechorus_admin );
		break;

	case 'remove':
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id BETWEEN %d AND %d', $sitechorus_log->name(), (int) ( $args[1] ?? 0 ), (int) ( $args[2] ?? 0 ) ) );
		echo 'removed';
		break;

	case 'post':
		$sitechorus_found = get_posts(
			array(
				'post_type'        => 'any',
				'title'            => (string) ( $args[1] ?? '' ),
				'numberposts'      => 1,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'fields'           => 'ids',
				'suppress_filters' => true,
			)
		);
		echo (int) ( $sitechorus_found[0] ?? 0 );
		break;

	case 'translation':
		$sitechorus_member = ( new Sync() )->member_for( (int) ( $args[1] ?? 0 ), (string) ( $args[2] ?? '' ) );
		echo (int) $sitechorus_member?->ref->id;
		break;

	default:
		WP_CLI::error( 'Name a step: story, runs, secret, remove, post or translation.' );
}//end switch
