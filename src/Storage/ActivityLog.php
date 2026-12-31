<?php
/**
 * The activity log.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Storage;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use wpdb;

/**
 * `sitechorus_activity`: what changed, in a plain sentence, and who did it.
 * Entries never contain secrets: details hold IDs and field values only.
 *
 * @phpstan-type Entry array{id:string,created_at:string,action:string,kind:string,object:?array{kind:string,id:int},edition:string,group:string,user_id:int,channel:string,client:string,connection:string,message:string,details:array<mixed>}
 * @phpstan-type Filters array{kind?:string,user?:int,connection?:string,edition?:string,object?:ObjectRef,after?:string,before?:string,leave_out?:list<string>}
 */
final class ActivityLog {

	public const SUFFIX = 'activity';

	/**
	 * Entries the deletion of old activity never deletes: who erased a
	 * person's personal data and who changed rights stay on record.
	 * `roles_changed` is about rights. `role_changed`, without the s, is
	 * another action (a post became an adapted version, a translation
	 * again or one kept only in its language, `Content\PostRoles`) and is
	 * deleted with the other old entries.
	 */
	public const KEPT = array( 'personal_data_erased', 'roles_changed' );

	/**
	 * The kinds of entries people filter by (the Activity screen's chips),
	 * each with the actions it groups. An action belongs to one kind.
	 */
	public const KINDS = array(
		'languages'      => array( 'edition_created', 'edition_updated', 'edition_launched', 'edition_hidden', 'edition_deleted', 'editions_reordered', 'index_rebuilt', 'switcher_placed', 'polylang_imported', 'auto_translate_stopped' ),
		'translations'   => array( 'copied', 'linked', 'unlinked', 'edition_assigned', 'extra_language_removed', 'marked_up_to_date', 'marked_all_up_to_date', 'left_untranslated', 'market_page_changed', 'role_changed', 'equivalents_set', 'parts_saved', 'update_applied', 'update_discarded', 'decision_settled', 'media_texts_updated', 'media_version_changed', 'menu_translated', 'menu_unlinked', 'menu_texts_updated', 'strings_scanned', 'strings_translated', 'site_texts_updated', 'polylang_call_refused' ),
		'runs'           => array( 'run_started', 'run_paused', 'run_finished', 'run_cancelled', 'run_dismissed', 'translate_again_offer_dismissed' ),
		'settings'       => array( 'settings_changed', 'roles_changed', 'source_changed', 'source_key_changed', 'source_connected', 'source_disconnected', 'source_connection_ended', 'auto_updates_stopped', 'wpml_config_read', 'personal_data_erased' ),
		'tools'          => array( 'tool_connected', 'tool_disconnected', 'personal_token_created', 'oauth_client_removed', 'refresh_token_reused', 'authorization_code_reused' ),
		'search_engines' => array( 'search_engines_notified', 'search_engines_refused' ),
	);

	/**
	 * Columns and keys in dbDelta format. `user_id` and `action` carry the
	 * erasure of a person's personal data, which reads and rewrites the
	 * entries of one person or with a few actions, so that it never reads
	 * every entry of a large log.
	 */
	public const DEFINITION = "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
activity_id char(26) NOT NULL,
created_at datetime NOT NULL,
action varchar(40) NOT NULL,
object_type varchar(10) NOT NULL DEFAULT '',
object_id bigint(20) unsigned NOT NULL DEFAULT 0,
edition varchar(32) NOT NULL DEFAULT '',
group_id varchar(26) NOT NULL DEFAULT '',
user_id bigint(20) unsigned NOT NULL DEFAULT 0,
channel varchar(20) NOT NULL DEFAULT '',
client varchar(100) NOT NULL DEFAULT '',
connection_id varchar(26) NOT NULL DEFAULT '',
message text NOT NULL,
details longtext NULL,
PRIMARY KEY  (id),
UNIQUE KEY activity_id (activity_id),
KEY created_at (created_at),
KEY object_key (object_type,object_id),
KEY user_id (user_id),
KEY action (action)";

	/**
	 * Database connection.
	 *
	 * @var wpdb
	 */
	private wpdb $db;

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Whether entries are left out: the importer writes through the services
	 * with a silent log and records one entry with its counts instead.
	 *
	 * @var bool
	 */
	private bool $silent;

	/**
	 * How many pieces of work in this request leave out the entries about
	 * translations they write, because they record one line of their own
	 * instead: a run item (the run logs one line per language when it ends,
	 * `Jobs\RunActivity`), "Mark all as up to date" (one line for all of
	 * its translations) or deleting a language (one line for all of its
	 * content).
	 *
	 * @var int
	 */
	private static int $quiet_work = 0;

	/**
	 * Do work that records one line of its own: entries about translations
	 * (`KINDS['translations']`) are left out meanwhile; every other entry,
	 * such as a source's connection that ended, is written as usual.
	 *
	 * @template T
	 * @param callable $work The work.
	 * @phpstan-param callable():T $work
	 * @return T
	 */
	public static function without_translation_lines( callable $work ): mixed {
		++self::$quiet_work;

		try {
			return $work();
		} finally {
			--self::$quiet_work;
		}
	}

	/**
	 * Work on one run item, without the entries about the translations it
	 * writes (`without_translation_lines()`).
	 *
	 * @template T
	 * @param callable $work The item's work.
	 * @phpstan-param callable():T $work
	 * @return T
	 */
	public static function for_run_item( callable $work ): mixed {
		return self::without_translation_lines( $work );
	}

	/**
	 * Do work whose entries about translations are written also inside a
	 * run item, because the run's own lines do not say it: a version in the
	 * trash that leaves its group for a new translation.
	 *
	 * @template T
	 * @param callable $work The work.
	 * @phpstan-param callable():T $work
	 * @return T
	 */
	public static function with_translation_lines( callable $work ): mixed {
		$quiet            = self::$quiet_work;
		self::$quiet_work = 0;

		try {
			return $work();
		} finally {
			self::$quiet_work = $quiet;
		}
	}

	/**
	 * Create the log.
	 *
	 * @param wpdb|null   $db     Database connection.
	 * @param Policy|null $policy Permission policy.
	 * @param bool        $silent Leave every entry out.
	 */
	public function __construct( ?wpdb $db = null, ?Policy $policy = null, bool $silent = false ) {
		global $wpdb;

		$this->db     = $db ?? $wpdb;
		$this->policy = $policy ?? new Policy();
		$this->silent = $silent;
	}

	/**
	 * A log that records nothing, for work that records one summary entry
	 * of its own.
	 *
	 * @return self
	 */
	public static function silent(): self {
		return new self( null, null, true );
	}

	/**
	 * Full table name.
	 *
	 * @return string
	 */
	public function name(): string {
		return $this->db->prefix . SchemaManager::TABLE_PREFIX . self::SUFFIX;
	}

	/**
	 * Record an entry.
	 *
	 * @param Actor               $actor   Who did it.
	 * @param string              $action  Stable action name, such as `edition_created`.
	 * @param string              $message Plain sentence.
	 * @param ObjectRef|null      $item  Object it is about.
	 * @param string              $edition Edition it is about.
	 * @param string              $group   Group it is about.
	 * @param array<string,mixed> $details IDs and values, never secrets.
	 * @return string The entry's ULID.
	 */
	public function record( Actor $actor, string $action, string $message, ?ObjectRef $item = null, string $edition = '', string $group = '', array $details = array() ): string {
		$id = Ulid::generate()->to_string();

		if ( $this->silent || ( self::$quiet_work > 0 && in_array( $action, self::KINDS['translations'], true ) ) ) {
			return $id;
		}

		$suppressed = $this->db->suppress_errors( true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Writes SiteChorus's own activity table.
		$this->db->insert(
			$this->name(),
			array(
				'activity_id'   => $id,
				'created_at'    => gmdate( 'Y-m-d H:i:s' ),
				'action'        => $action,
				'object_type'   => null === $item ? '' : $item->kind,
				'object_id'     => null === $item ? 0 : $item->id,
				'edition'       => $edition,
				'group_id'      => $group,
				'user_id'       => $actor->user_id,
				'channel'       => $actor->channel,
				'client'        => $actor->client,
				'connection_id' => $actor->connection,
				'message'       => $message,
				'details'       => array() === $details ? null : wp_json_encode( $details ),
			),
			array( '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s' )
		);

		$this->db->suppress_errors( $suppressed );

		return $id;
	}

	/**
	 * Newest entries first.
	 *
	 * @param Actor $actor Who reads.
	 * @param int   $limit Maximum number of entries, 1 to 200.
	 * @return list<Entry>
	 */
	public function recent( Actor $actor, int $limit = 50 ): array {
		return $this->page( $actor, $limit )['entries'];
	}

	/**
	 * The kind an action belongs to, `other` for actions no kind groups
	 * (entries of later releases read by an older one).
	 *
	 * @param string $action Stored action.
	 * @return string
	 */
	public static function kind_of( string $action ): string {
		foreach ( self::KINDS as $kind => $actions ) {
			if ( in_array( $action, $actions, true ) ) {
				return $kind;
			}
		}

		return 'other';
	}

	/**
	 * One page of entries, newest first, optionally filtered: `kind` (a key
	 * of KINDS), `user` (user ID), `connection` (connection ID), `edition`
	 * (also entries about several editions that include it), `object`,
	 * `after` (at or after this UTC time, `Y-m-d H:i:s`), `before`
	 * (before this UTC time) and `leave_out` (actions to leave out, such as
	 * the routine lines Recent activity does not show).
	 *
	 * @param Actor $actor   Who reads.
	 * @param int   $limit   Maximum number of entries, 1 to 200.
	 * @param int   $before  Position of the last entry of the previous page, 0 for the first page.
	 * @param array $filters Filters.
	 * @phpstan-param Filters $filters
	 * @return array{entries:list<Entry>,next:?int}
	 */
	public function page( Actor $actor, int $limit = 50, int $before = 0, array $filters = array() ): array {
		$this->policy->require_read_activity( $actor );

		$limit = max( 1, min( 200, $limit ) );
		$sql   = (string) $this->db->prepare( 'SELECT * FROM %i WHERE ( %d = 0 OR id < %d )', $this->name(), $before, $before )
			. $this->conditions( $filters )
			. (string) $this->db->prepare( ' ORDER BY id DESC LIMIT %d', $limit + 1 );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own activity table.
		$rows = $this->db->get_results( $sql, ARRAY_A );
		$rows = is_array( $rows ) ? array_values( $rows ) : array();
		$next = null;

		if ( count( $rows ) > $limit ) {
			array_pop( $rows );
			$next = (int) $rows[ $limit - 1 ]['id'];
		}

		return array(
			'entries' => array_map( array( self::class, 'entry' ), $rows ),
			'next'    => $next,
		);
	}

	/**
	 * The entries one person made, oldest first, for the export of their
	 * personal data. WordPress's privacy tools decide who may export.
	 *
	 * @param int $user_id User ID.
	 * @param int $limit   Most entries.
	 * @param int $offset  Entries of the person to skip.
	 * @return list<Entry>
	 */
	public function of_user( int $user_id, int $limit, int $offset = 0 ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own activity table.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i WHERE user_id = %d ORDER BY id ASC LIMIT %d OFFSET %d', $this->name(), $user_id, $limit, $offset ), ARRAY_A );

		return array_map( array( self::class, 'entry' ), is_array( $rows ) ? array_values( $rows ) : array() );
	}

	/**
	 * Entries with one of these actions, oldest first, whoever made them:
	 * the few kinds of entries whose sentence may name a person or their
	 * tools, for the erasure of that person's personal data.
	 *
	 * @param string[] $actions Actions.
	 * @phpstan-param list<string> $actions
	 * @param string   $details Only entries whose details contain this text; empty for all.
	 * @return list<array{row:int,action:string,user_id:int,edition:string,connection:string,message:string,details:array<mixed>}>
	 */
	public function with_actions( array $actions, string $details = '' ): array {
		$condition = '' === $details ? '' : $this->db->prepare( ' AND details LIKE %s', '%' . $this->db->esc_like( $details ) . '%' );

		return is_string( $condition ) ? $this->entries_with( $actions, $condition ) : array();
	}

	/**
	 * Entries with one of these actions that a person made, or whose
	 * details name them in a field, oldest first: what the erasure of that
	 * person's personal data reads, never the entries of the whole site.
	 *
	 * @param string[] $actions Actions.
	 * @phpstan-param list<string> $actions
	 * @param int      $user_id User ID.
	 * @param string   $field   Also entries whose details hold the user ID in this field; empty for none.
	 * @return list<array{row:int,action:string,user_id:int,edition:string,connection:string,message:string,details:array<mixed>}>
	 */
	public function with_actions_of( array $actions, int $user_id, string $field = '' ): array {
		// The details are JSON, so the ID ends where a comma or the closing brace follows.
		$named     = '"' . $field . '":' . $user_id;
		$condition = '' === $field
			? $this->db->prepare( ' AND user_id = %d', $user_id )
			: $this->db->prepare( ' AND ( user_id = %d OR details LIKE %s OR details LIKE %s )', $user_id, '%' . $this->db->esc_like( $named . ',' ) . '%', '%' . $this->db->esc_like( $named . '}' ) . '%' );

		return is_string( $condition ) ? $this->entries_with( $actions, $condition ) : array();
	}

	/**
	 * Whether any entry still names a person as the one who made it.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public function has_user( int $user_id ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own activity table.
		return null !== $this->db->get_var( $this->db->prepare( 'SELECT 1 FROM %i WHERE user_id = %d LIMIT 1', $this->name(), $user_id ) );
	}

	/**
	 * Entries with one of these actions and a prepared condition.
	 *
	 * @param string[] $actions   Actions.
	 * @phpstan-param list<string> $actions
	 * @param string   $condition Prepared SQL that follows the actions, starting with " AND"; empty for none.
	 * @return list<array{row:int,action:string,user_id:int,edition:string,connection:string,message:string,details:array<mixed>}>
	 */
	private function entries_with( array $actions, string $condition ): array {
		if ( array() === $actions ) {
			return array();
		}

		$placeholders = implode( ', ', array_fill( 0, count( $actions ), '%s' ) );
		$sql          = $this->db->prepare( "SELECT id, action, user_id, edition, connection_id, message, details FROM %i WHERE action IN ($placeholders)", array_merge( array( $this->name() ), $actions ) )
			. $condition
			. ' ORDER BY id ASC';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own activity table.
		$rows    = $this->db->get_results( (string) $sql, ARRAY_A );
		$entries = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$decoded   = is_string( $row['details'] ) ? json_decode( $row['details'], true ) : null;
			$entries[] = array(
				'row'        => (int) $row['id'],
				'action'     => (string) $row['action'],
				'user_id'    => (int) $row['user_id'],
				'edition'    => (string) $row['edition'],
				'connection' => (string) $row['connection_id'],
				'message'    => (string) $row['message'],
				'details'    => is_array( $decoded ) ? $decoded : array(),
			);
		}

		return $entries;
	}

	/**
	 * Replace the sentence and details of one entry, so it no longer names
	 * a person whose personal data is erased.
	 *
	 * @param int          $row     Position of the entry, as `with_actions()` and `with_actions_of()` give it.
	 * @param string       $message New sentence.
	 * @param array<mixed> $details New details.
	 */
	public function reword( int $row, string $message, array $details ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own activity table.
		$this->db->update(
			$this->name(),
			array(
				'message' => $message,
				'details' => array() === $details ? null : wp_json_encode( $details ),
			),
			array( 'id' => $row ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Remove one person from up to `$limit` of the entries they made: no
	 * user, tool or connection is left, the channel stays. Call it until it
	 * changes fewer than `$limit`.
	 *
	 * @param int $user_id User ID.
	 * @param int $limit   Most entries changed by this one statement.
	 * @return int Entries changed.
	 */
	public function forget_user( int $user_id, int $limit ): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own activity table in batches.
		$changed = $this->db->query( (string) $this->db->prepare( "UPDATE %i SET user_id = 0, client = '', connection_id = '' WHERE user_id = %d ORDER BY id LIMIT %d", $this->name(), $user_id, $limit ) );

		return is_int( $changed ) ? $changed : 0;
	}

	/**
	 * Delete up to `$limit` of the entries made before a time, oldest first,
	 * along the `created_at` key. The records of who erased personal data
	 * and who changed rights (`KEPT`) are never deleted. Call it until it
	 * deletes fewer than `$limit`.
	 *
	 * @param string $before UTC time, `Y-m-d H:i:s`: entries made before it go.
	 * @param int    $limit  Most entries deleted by this one statement.
	 * @return int Entries deleted.
	 */
	public function delete_older_than( string $before, int $limit ): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Daily cleanup of SiteChorus's own activity table in batches.
		$deleted = $this->db->query( (string) $this->db->prepare( 'DELETE FROM %i WHERE created_at < %s AND action NOT IN (%s, %s) ORDER BY created_at, id LIMIT %d', $this->name(), $before, self::KEPT[0], self::KEPT[1], $limit ) );

		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * An entry from a row.
	 *
	 * @param array<string,mixed> $row Row.
	 * @return Entry
	 */
	private static function entry( array $row ): array {
		$details = is_string( $row['details'] ) ? json_decode( $row['details'], true ) : null;

		return array(
			'id'         => (string) $row['activity_id'],
			'created_at' => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $row['created_at'] . ' UTC' ) ),
			'action'     => (string) $row['action'],
			'kind'       => self::kind_of( (string) $row['action'] ),
			'object'     => '' === $row['object_type'] ? null : array(
				'kind' => (string) $row['object_type'],
				'id'   => (int) $row['object_id'],
			),
			'edition'    => (string) $row['edition'],
			'group'      => (string) $row['group_id'],
			'user_id'    => (int) $row['user_id'],
			'channel'    => (string) $row['channel'],
			'client'     => (string) $row['client'],
			'connection' => (string) $row['connection_id'],
			'message'    => (string) $row['message'],
			'details'    => is_array( $details ) ? $details : array(),
		);
	}

	/**
	 * The people and tools that appear in the log, for the "By" filter:
	 * user IDs and connections with their client, newest first.
	 *
	 * @param Actor $actor Who reads.
	 * @param int   $limit Most of each.
	 * @return array{users:list<int>,connections:list<array{connection:string,client:string,user_id:int}>}
	 */
	public function actors( Actor $actor, int $limit = 100 ): array {
		$this->policy->require_read_activity( $actor );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own activity table.
		$users = $this->db->get_col( $this->db->prepare( 'SELECT user_id FROM %i WHERE user_id > 0 GROUP BY user_id ORDER BY MAX(id) DESC LIMIT %d', $this->name(), $limit ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own activity table.
		$tools = $this->db->get_results( $this->db->prepare( "SELECT connection_id, MAX(client) AS client, MAX(user_id) AS user_id FROM %i WHERE connection_id <> '' GROUP BY connection_id ORDER BY MAX(id) DESC LIMIT %d", $this->name(), $limit ), ARRAY_A );

		return array(
			'users'       => array_values( array_map( 'intval', is_array( $users ) ? $users : array() ) ),
			'connections' => array_values(
				array_map(
					static fn ( array $row ): array => array(
						'connection' => (string) $row['connection_id'],
						'client'     => (string) $row['client'],
						'user_id'    => (int) $row['user_id'],
					),
					is_array( $tools ) ? $tools : array()
				)
			),
		);
	}

	/**
	 * The prepared `AND …` conditions of the filters.
	 *
	 * @param array $filters Filters.
	 * @phpstan-param Filters $filters
	 * @return string
	 */
	private function conditions( array $filters ): string {
		$sql = '';

		if ( isset( $filters['kind'] ) ) {
			$actions = self::KINDS[ $filters['kind'] ] ?? array( '' );
			$sql    .= (string) $this->db->prepare( ' AND action IN (' . implode( ', ', array_fill( 0, count( $actions ), '%s' ) ) . ')', ...$actions );
		}

		if ( isset( $filters['user'] ) ) {
			$sql .= (string) $this->db->prepare( ' AND user_id = %d', $filters['user'] );
		}

		if ( isset( $filters['connection'] ) ) {
			$sql .= (string) $this->db->prepare( ' AND connection_id = %s', $filters['connection'] );
		}

		if ( isset( $filters['edition'] ) ) {
			// Runs over several languages store them separated by commas.
			$sql .= (string) $this->db->prepare( ' AND ( edition = %s OR FIND_IN_SET( %s, edition ) > 0 )', $filters['edition'], $filters['edition'] );
		}

		if ( isset( $filters['object'] ) ) {
			$sql .= (string) $this->db->prepare( ' AND object_type = %s AND object_id = %d', $filters['object']->kind, $filters['object']->id );
		}

		if ( isset( $filters['after'] ) ) {
			$sql .= (string) $this->db->prepare( ' AND created_at >= %s', $filters['after'] );
		}

		if ( isset( $filters['before'] ) ) {
			$sql .= (string) $this->db->prepare( ' AND created_at < %s', $filters['before'] );
		}

		if ( isset( $filters['leave_out'] ) && array() !== $filters['leave_out'] ) {
			$sql .= (string) $this->db->prepare( ' AND action NOT IN (' . implode( ', ', array_fill( 0, count( $filters['leave_out'] ), '%s' ) ) . ')', ...$filters['leave_out'] );
		}

		return $sql;
	}
}
