<?php
/**
 * SiteChorus's part of Tools → Erase Personal Data.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Privacy;

use SiteChorus\Admin\Labels;
use SiteChorus\Auth\Connections;
use SiteChorus\Auth\TokenIssuer;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Import\Polylang\ImportRecords;
use SiteChorus\Jobs\AutoTranslations;
use SiteChorus\Jobs\AutoUpdateProblems;
use SiteChorus\Jobs\AutoUpdates;
use SiteChorus\Jobs\Job;
use SiteChorus\Jobs\Runner;
use SiteChorus\Jobs\TranslateAgainOffers;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Sources\DeepL\Account;
use SiteChorus\Sources\UnSpar\Connection as UnSparConnection;
use SiteChorus\Sources\UnSpar\ConnectionActivity;
use SiteChorus\Sources\UnSpar\UnSparSource;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Storage\BaselinesTable;
use SiteChorus\Storage\IdempotencyTable;
use SiteChorus\Storage\JobItemsTable;
use SiteChorus\Storage\JobsTable;
use SiteChorus\Storage\OAuthClientsTable;
use SiteChorus\Storage\OAuthCodesTable;
use SiteChorus\Storage\OAuthConnectionsTable;
use SiteChorus\Strings\Catalogue;
use SiteChorus\Strings\Scanner;
use WP_User;

/**
 * Erases what SiteChorus keeps about one person, for WordPress's Tools →
 * Erase Personal Data. Translations, pages and history stay; only the link
 * to the person goes. WordPress calls the eraser page by page while it
 * answers `done: false`:
 *
 * - page 1 does the small steps. Sentences that name the person or their
 *   tools are rewritten, also in entries others or SiteChorus made: why
 *   automatic updates or translations stopped (and the notice on "Needs
 *   attention" that still says it), the entries about their tool logins
 *   and personal access tokens, which then no longer say which login or
 *   tool they were about, and their UnSpar connections, which may name a
 *   team after them. Their tool logins and personal access tokens end, the
 *   logins they answered go, every tool they had a login or a stored
 *   login with forgets where it registered from (`ToolRegistration`), the
 *   stored answers of their requests and SiteChorus's user meta go, their
 *   estimates go, and who connected UnSpar, saved the DeepL key, caused an
 *   offer to translate again, started the last scan of theme and plugin
 *   texts or a finished Polylang import is forgotten;
 * - the next pages take their finished runs, `RUNS_PAGE` at a time (the
 *   notes that name them are built again, then the runs are kept without
 *   them; when the database does not answer, the runs stay the person's
 *   and the erasure says to erase again), and then their activity
 *   entries, `BATCH` at a time.
 *
 * Every page takes the next ones that still name the person, never an
 * offset, so a page WordPress asks for again, or a new erasure from page
 * 1, goes on where the last one stopped. The totals of the closing line
 * wait between pages in an option named after the user ID that WordPress
 * does not load on every request, numbers and the time of the last page
 * only, so an object cache that drops entries loses no page. The last page
 * deletes it, and so does deleting the user (`forget_totals()`); totals
 * older than `TOTALS_KEPT` belong to an erasure that stopped half-way,
 * count for nothing, and go with the daily cleanup (`forget_old_totals()`).
 *
 * Kept, with a message on the last page saying why: runs and imports that
 * still work, and the automatic rules that run for the person, which never
 * stop silently. Who made each translation (`created_by` of its records)
 * and who last changed each theme and plugin text (`updated_by`) stays by
 * user ID, as a record of the site's content, and the last page says so
 * when there is any. One Activity line, led by whoever erased, says what
 * changed and never names the person; a person who erases their own data
 * is shown as "A removed user".
 *
 * @phpstan-type Answer array{items_removed:bool,items_retained:bool,messages:list<string>,done:bool}
 * @phpstan-type Totals array{entries:int,runs:int,tools:int,personal:int,other:int}
 */
final class PersonalDataEraser {

	/**
	 * The eraser's key.
	 */
	public const ID = 'sitechorus';

	/**
	 * Most activity entries one page changes.
	 */
	public const BATCH = 5000;

	/**
	 * Most finished runs one page changes.
	 */
	public const RUNS_PAGE = 100;

	/**
	 * Entries about tool logins and personal access tokens: the person made
	 * them, or their details name the person whose connection ended.
	 */
	private const TOOL_ACTIONS = array( 'tool_connected', 'tool_disconnected', 'refresh_token_reused', 'authorization_code_reused', 'personal_token_created' );

	/**
	 * Entries that say why an automatic rule stopped, naming who turned it on.
	 */
	private const STOP_ACTIONS = array( 'auto_updates_stopped', 'auto_translate_stopped' );

	/**
	 * The option with an erasure's totals between pages, followed by the
	 * user ID (`DataInventory::ERASURE_OPTIONS`).
	 */
	private const TOTALS = DataInventory::ERASURE_OPTIONS[0];

	/**
	 * Seconds after its last page that an erasure's totals still count.
	 */
	public const TOTALS_KEPT = DAY_IN_SECONDS;

	/**
	 * Activity log.
	 *
	 * @var ActivityLog
	 */
	private ActivityLog $activity;

	/**
	 * Runs.
	 *
	 * @var JobsTable
	 */
	private JobsTable $jobs;

	/**
	 * Run items.
	 *
	 * @var JobItemsTable
	 */
	private JobItemsTable $items;

	/**
	 * Tool logins and personal access tokens.
	 *
	 * @var OAuthConnectionsTable
	 */
	private OAuthConnectionsTable $connections;

	/**
	 * Settings.
	 *
	 * @var SettingsStore
	 */
	private SettingsStore $settings;

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $editions;

	/**
	 * Create the eraser.
	 *
	 * @param ActivityLog|null           $activity    Activity log.
	 * @param JobsTable|null             $jobs        Runs.
	 * @param JobItemsTable|null         $items       Run items.
	 * @param OAuthConnectionsTable|null $connections Tool logins and personal access tokens.
	 * @param SettingsStore|null         $settings    Settings.
	 * @param EditionRegistry|null       $editions    Editions.
	 */
	public function __construct( ?ActivityLog $activity = null, ?JobsTable $jobs = null, ?JobItemsTable $items = null, ?OAuthConnectionsTable $connections = null, ?SettingsStore $settings = null, ?EditionRegistry $editions = null ) {
		$this->activity    = $activity ?? new ActivityLog();
		$this->jobs        = $jobs ?? new JobsTable();
		$this->items       = $items ?? new JobItemsTable();
		$this->connections = $connections ?? new OAuthConnectionsTable();
		$this->settings    = $settings ?? new SettingsStore();
		$this->editions    = $editions ?? new EditionRegistry();
	}

	/**
	 * Add the eraser to WordPress's list.
	 *
	 * @param mixed $erasers Erasers by key.
	 * @return array<mixed>
	 */
	public static function register( mixed $erasers ): array {
		$erasers             = is_array( $erasers ) ? $erasers : array();
		$erasers[ self::ID ] = array(
			'eraser_friendly_name' => __( 'SiteChorus', 'sitechorus' ),
			'callback'             => array( self::class, 'erase' ),
		);

		return $erasers;
	}

	/**
	 * WordPress's eraser callback.
	 *
	 * @param string $email The email address of the request.
	 * @param int    $page  Page, from 1.
	 * @return Answer
	 */
	public static function erase( string $email, int $page = 1 ): array {
		return ( new self() )->erase_page( $email, $page );
	}

	/**
	 * Delete the totals of an erasure that stopped half-way when its person
	 * is deleted (`deleted_user`) or leaves a site of a network
	 * (`remove_user_from_blog`, which WordPress says on that site, for each
	 * site, when it deletes a person from the network).
	 *
	 * @param mixed $user_id User ID.
	 */
	public static function forget_totals( mixed $user_id ): void {
		if ( is_numeric( $user_id ) && (int) $user_id > 0 ) {
			delete_option( self::TOTALS . (int) $user_id );
		}
	}

	/**
	 * Delete the totals of erasures whose last page is older than
	 * `TOTALS_KEPT`, or that carry no time: they belong to an erasure that
	 * stopped half-way and count for nothing (`totals()`). This also takes
	 * the totals on a site of a network that the person had left before
	 * WordPress deleted them, where WordPress says nothing on that site. The
	 * daily cleanup calls it (`Retention`).
	 *
	 * @param int $now The time to count from.
	 * @return int Totals deleted.
	 */
	public static function forget_old_totals( int $now ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The names of the few options of erasures in progress, which no WordPress function lists.
		$names   = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( self::TOTALS ) . '%' ) );
		$deleted = 0;

		foreach ( is_array( $names ) ? $names : array() as $name ) {
			$name = (string) $name;

			if ( ! ctype_digit( substr( $name, strlen( self::TOTALS ) ) ) ) {
				continue;
			}

			$stored = get_option( $name );
			$at     = is_array( $stored ) && is_int( $stored['at'] ?? null ) ? $stored['at'] : 0;

			if ( $at <= $now - self::TOTALS_KEPT && delete_option( $name ) ) {
				++$deleted;
			}
		}

		return $deleted;
	}

	/**
	 * One page of the erasure of what SiteChorus keeps about the user with
	 * an email address. An address without a user has nothing. The page
	 * after which nothing of the person is left says why something stays,
	 * writes the one Activity line and answers `done: true`.
	 *
	 * @param string $email The email address of the request.
	 * @param int    $page  Page, from 1.
	 * @return Answer
	 */
	public function erase_page( string $email, int $page ): array {
		$user = get_user_by( 'email', $email );

		if ( ! $user instanceof WP_User ) {
			return self::answer( false, array(), true );
		}

		$id      = (int) $user->ID;
		$totals  = $this->totals( $id );
		$changed = $page <= 1 ? $this->first_page( $user, $totals ) : $this->next_page( $id, $totals );
		$left    = array() !== $this->jobs->ids_for_user( $id, Job::FINISHED, 1 ) || $this->activity->has_user( $id );

		if ( $left && ( $page <= 1 || $changed ) ) {
			update_option( self::TOTALS . $id, $totals + array( 'at' => time() ), false );

			return self::answer( $changed, array(), false );
		}

		delete_option( self::TOTALS . $id );

		if ( array_sum( $totals ) > 0 ) {
			$this->record( $id, $totals );
		}

		$messages = $this->kept( $id );

		if ( $left ) {
			// A page that could change nothing ends the erasure instead of asking for the same page forever.
			$messages[] = __( 'SiteChorus could not finish erasing this person\'s data. Erase again later.', 'sitechorus' );
		}

		return self::answer( $changed, $messages, true );
	}

	/**
	 * The small steps, in this order: what was the person's is read before
	 * their logins end, sentences that name them are rewritten, then their
	 * logins end and the rest of what names them goes.
	 *
	 * @param WP_User $user   Person.
	 * @param array   $totals The erasure's totals so far.
	 * @phpstan-param Totals $totals
	 * @param-out Totals $totals
	 * @return bool Whether anything changed.
	 */
	private function first_page( WP_User $user, array &$totals ): bool {
		$id     = (int) $user->ID;
		$tools  = $this->used_tools( $id, $this->connections->ids_for_user( $id ) );
		$before = array_sum( $totals );

		$totals['entries'] += $this->reword_stops( $id ) + $this->reword_tool_entries( $id );
		$reworded           = $this->reword_source_connections( $id );

		$ended               = ( new Connections( $this->connections, null, new TokenIssuer( null, $this->connections, null, ActivityLog::silent() ) ) )->remove_user( $id );
		$totals['tools']    += $ended['tools'];
		$totals['personal'] += $ended['personal'];

		$totals['other'] += ( new OAuthClientsTable() )->forget_origin( $tools );
		$totals['other'] += ( new IdempotencyTable() )->delete_for_user( $id );
		$totals['other'] += $this->delete_user_meta( $id );
		$totals['other'] += $this->delete_estimates( $id );
		$totals['other'] += $this->forget_setups( $id );
		$totals['other'] += TranslateAgainOffers::forget_person( $id );
		$totals['other'] += Scanner::forget_starter( $id ) ? 1 : 0;
		$totals['other'] += $this->forget_imports( $id );

		return $reworded || array_sum( $totals ) > $before;
	}

	/**
	 * The next of the person's finished runs, their notes built again
	 * without them; once no run is left, the next batch of their activity
	 * entries.
	 *
	 * @param int   $id     User ID.
	 * @param array $totals The erasure's totals so far.
	 * @phpstan-param Totals $totals
	 * @param-out Totals $totals
	 * @return bool Whether anything changed.
	 */
	private function next_page( int $id, array &$totals ): bool {
		$runs = $this->jobs->ids_for_user( $id, Job::FINISHED, self::RUNS_PAGE );

		if ( array() !== $runs ) {
			// Once forgotten, a run is found by no erasure, so its notes come first.
			if ( ! $this->reword_run_notes( $runs ) ) {
				return false;
			}

			$changed         = $this->jobs->forget_user( $id, $runs );
			$totals['runs'] += $changed;

			return $changed > 0;
		}

		$changed            = $this->activity->forget_user( $id, self::BATCH );
		$totals['entries'] += $changed;

		return $changed > 0;
	}

	/**
	 * The totals of an erasure that has not finished yet, or nothing. Totals
	 * whose last page is older than `TOTALS_KEPT` belong to an erasure that
	 * stopped half-way, because its tab was closed or a page failed, and are
	 * not counted again by the next erasure of the person.
	 *
	 * @param int $id User ID.
	 * @return Totals
	 */
	private function totals( int $id ): array {
		$stored = get_option( self::TOTALS . $id );
		$stored = is_array( $stored ) && is_int( $stored['at'] ?? null ) && $stored['at'] > time() - self::TOTALS_KEPT ? $stored : null;
		$totals = array(
			'entries'  => 0,
			'runs'     => 0,
			'tools'    => 0,
			'personal' => 0,
			'other'    => 0,
		);

		foreach ( array_keys( $totals ) as $key ) {
			$totals[ $key ] = is_array( $stored ) ? max( 0, (int) ( $stored[ $key ] ?? 0 ) ) : 0;
		}

		return $totals;
	}

	/**
	 * Rewrite why automatic updates or a language's automatic translation
	 * stopped, where it names the person who turned them on, and the notice
	 * on "Needs attention" that still says it.
	 *
	 * @param int $id User ID.
	 * @return int Entries changed that others or SiteChorus made.
	 */
	private function reword_stops( int $id ): int {
		$problems = new AutoUpdateProblems();
		$changed  = 0;

		foreach ( $this->activity->with_actions( self::STOP_ACTIONS, '"user":' . $id ) as $entry ) {
			if ( (int) ( $entry['details']['user'] ?? 0 ) !== $id ) {
				continue;
			}

			$sentence = 'auto_updates_stopped' === $entry['action']
				? AutoUpdates::erased_stopped_sentence( self::source( (string) ( $entry['details']['source'] ?? '' ) ) )
				: AutoTranslations::erased_stopped_sentence( $this->editions->find( $entry['edition'] )->name ?? $entry['edition'] );
			$details  = $entry['details'];
			unset( $details['user'] );

			$this->activity->reword( $entry['row'], $sentence, $details );
			$problems->reword_stopped( $entry['message'], $sentence );
			$changed += $id === $entry['user_id'] ? 0 : 1;
		}

		return $changed;
	}

	/**
	 * Rewrite the entries about the person's tool logins and personal access
	 * tokens without their names, and without the login and the tool they
	 * were about (`connection`, `client`), which would lead back to the
	 * person. An entry is theirs when they made it (connecting a tool,
	 * creating a token, or anything a tool did with their login) or when its
	 * details name them as the one whose login ended. Only those entries are
	 * read, never the whole site's.
	 *
	 * Every such entry names its login when it is written, so an entry
	 * without one was rewritten before, by a first page WordPress asks for
	 * again, and stays as it is.
	 *
	 * @param int $id User ID.
	 * @return int Entries changed that others or SiteChorus made.
	 */
	private function reword_tool_entries( int $id ): int {
		$changed = 0;

		foreach ( $this->activity->with_actions_of( self::TOOL_ACTIONS, $id, 'user_id' ) as $entry ) {
			$details  = $entry['details'];
			$mine     = $entry['user_id'] === $id || (int) ( $details['user_id'] ?? 0 ) === $id;
			$personal = 'personal_token_created' === $entry['action'] || '' === (string) ( $details['client'] ?? '' );
			$sentence = Connections::erased_sentence( $entry['action'], $personal );

			if ( null === $sentence || ! $mine || ! array_key_exists( 'connection', $details ) ) {
				continue;
			}

			unset( $details['user_id'], $details['connection'], $details['client'] );

			$this->activity->reword( $entry['row'], $sentence, $details );
			$changed += $id === $entry['user_id'] ? 0 : 1;
		}

		return $changed;
	}

	/**
	 * Rewrite the person's entries about connecting UnSpar without the
	 * team's name, as UnSpar names a personal team after its person
	 * ("Lena's Team").
	 *
	 * @param int $id User ID.
	 * @return bool Whether an entry changed.
	 */
	private function reword_source_connections( int $id ): bool {
		$changed = false;

		foreach ( $this->activity->with_actions_of( array( 'source_connected' ), $id ) as $entry ) {
			if ( UnSparSource::ID !== ( $entry['details']['source'] ?? null ) ) {
				continue;
			}

			$sentence = ConnectionActivity::erased_sentence( (string) ( $entry['details']['kind'] ?? '' ) );

			if ( $sentence !== $entry['message'] ) {
				$this->activity->reword( $entry['row'], $sentence, $entry['details'] );
				$changed = true;
			}
		}

		return $changed;
	}

	/**
	 * In some of the person's finished runs, the notes of the items
	 * WordPress removed HTML from are built again with "the person this run
	 * is for" (`Runner::unnamed_note()`), never searched for a name: a
	 * short name may be part of other words, and the person may have been
	 * renamed since.
	 *
	 * @param string[] $job_ids Run IDs.
	 * @phpstan-param list<string> $job_ids
	 * @return bool Whether the database answered every read and write, so
	 *              the runs may be forgotten.
	 */
	private function reword_run_notes( array $job_ids ): bool {
		$items = $this->items->failed_notes_in( $job_ids, Runner::HTML_REMOVED );

		if ( null === $items ) {
			return false;
		}

		$written = true;

		foreach ( $items as $item ) {
			$error            = $item['error'];
			$note             = Runner::unnamed_note( $item['note'], $error['details'], $item['edition'] );
			$error['message'] = Runner::unnamed_note( $error['message'], $error['details'], $item['edition'] );

			if ( $note !== $item['note'] || $error !== $item['error'] ) {
				$written = $this->items->update(
					$item['id'],
					array(
						'note'  => $note,
						'error' => $error,
					)
				) && $written;
			}
		}

		return $written;
	}

	/**
	 * The tools the person has a login or a stored login with, read before
	 * their logins end, as afterwards nothing shows that they used a tool.
	 * Each of them forgets where it registered from (`ToolRegistration`),
	 * even when other people use it too: whoever registered it may be the
	 * person.
	 *
	 * @param int      $id          User ID.
	 * @param string[] $connections IDs of the person's connections.
	 * @phpstan-param list<string> $connections
	 * @return list<string> Client IDs.
	 */
	private function used_tools( int $id, array $connections ): array {
		$clients = array();

		foreach ( $connections as $connection_id ) {
			$connection = $this->connections->find( $connection_id );

			if ( null !== $connection && '' !== $connection->client_id ) {
				$clients[ $connection->client_id ] = true;
			}
		}

		foreach ( ( new OAuthCodesTable() )->for_user( $id ) as $code ) {
			$clients[ $code->client_id ] = true;
		}

		unset( $clients[''] );

		return array_map( 'strval', array_keys( $clients ) );
	}

	/**
	 * Delete SiteChorus's user meta of the person, every key with its
	 * prefix (`DataInventory::user_meta_keys()`).
	 *
	 * @param int $id User ID.
	 * @return int Keys deleted.
	 */
	private function delete_user_meta( int $id ): int {
		$deleted = 0;

		foreach ( DataInventory::user_meta_keys( $id ) as $key ) {
			$deleted += delete_user_meta( $id, $key ) ? 1 : 0;
		}

		return $deleted;
	}

	/**
	 * Delete the estimates the person made and did not confirm.
	 *
	 * @param int $id User ID.
	 * @return int Estimates deleted.
	 */
	private function delete_estimates( int $id ): int {
		$ids = $this->jobs->ids_for_user( $id, array( Job::ESTIMATED ) );

		foreach ( $ids as $job_id ) {
			$this->items->delete_for_job( $job_id );
			$this->jobs->delete( $job_id );
		}

		return count( $ids );
	}

	/**
	 * Forget who connected UnSpar and who saved the DeepL key.
	 *
	 * @param int $id User ID.
	 * @return int Settings changed.
	 */
	private function forget_setups( int $id ): int {
		$changed = 0;
		$unspar  = new UnSparConnection();
		$stored  = $unspar->connection( true );

		if ( null !== $stored && $id === $stored['user_id'] ) {
			$unspar->update( array( 'user_id' => 0 ) );
			++$changed;
		}

		return $changed + ( ( new Account() )->forget_saver( $id ) ? 1 : 0 );
	}

	/**
	 * Forget who started the person's finished Polylang imports; imports
	 * that still work keep them, as they act for that person.
	 *
	 * @param int $id User ID.
	 * @return int Imports changed.
	 */
	private function forget_imports( int $id ): int {
		$records   = new ImportRecords();
		$forgotten = 0;

		foreach ( $records->ids() as $import ) {
			$record = $records->find( $import );
			$by     = is_array( $record['started_by'] ?? null ) ? $record['started_by'] : array();

			if ( null === $record || (int) ( $by['user_id'] ?? 0 ) !== $id || in_array( $record['status'] ?? '', ImportRecords::ACTIVE, true ) ) {
				continue;
			}

			$record['started_by'] = array(
				'user_id'    => 0,
				'channel'    => is_string( $by['channel'] ?? null ) ? $by['channel'] : '',
				'client'     => '',
				'connection' => '',
			);
			$records->save( $record );
			++$forgotten;
		}

		return $forgotten;
	}

	/**
	 * How many of the person's Polylang imports still work.
	 *
	 * @param int $id User ID.
	 * @return int
	 */
	private static function running_imports( int $id ): int {
		$records = new ImportRecords();
		$running = 0;

		foreach ( $records->ids() as $import ) {
			$record = $records->find( $import );
			$by     = is_array( $record['started_by'] ?? null ) ? $record['started_by'] : array();

			if ( null !== $record && (int) ( $by['user_id'] ?? 0 ) === $id && in_array( $record['status'] ?? '', ImportRecords::ACTIVE, true ) ) {
				++$running;
			}
		}

		return $running;
	}

	/**
	 * Why something stays linked to the person: runs and imports that still
	 * work, a scan that still runs, and the automatic rules that run for
	 * them, each saying what to do before erasing again; last, that who made
	 * a translation or last changed a theme or plugin text stays on record,
	 * when the person did either.
	 *
	 * @param int $id User ID.
	 * @return list<string>
	 */
	private function kept( int $id ): array {
		$messages = array();
		$runs     = count( $this->jobs->ids_for_user( $id, Job::ACTIVE ) );
		$imports  = self::running_imports( $id );

		if ( $runs > 0 ) {
			$messages[] = sprintf(
				/* translators: %d: Number of runs. */
				_n( '%d translation run this person started is still working. Erase again when it has finished.', '%d translation runs this person started are still working. Erase again when they have finished.', $runs, 'sitechorus' ),
				$runs
			);
		}

		if ( $imports > 0 ) {
			$messages[] = __( 'A Polylang import this person started is still running. Erase again when it has finished.', 'sitechorus' );
		}

		$scan = Scanner::state();

		if ( $id === $scan['user'] && in_array( $scan['status'], array( Scanner::QUEUED, Scanner::RUNNING ), true ) ) {
			$messages[] = __( 'A scan of theme and plugin texts this person started is still running. Erase again when it has finished.', 'sitechorus' );
		}

		$settings = $this->settings->get();

		foreach ( $settings->auto_update_sources() as $source ) {
			if ( ( $settings->auto_update( $source )['by'] ?? null ) === $id ) {
				/* translators: %s: Source name, such as "UnSpar". */
				$messages[] = sprintf( __( 'This person turned on automatic updates with %s. Turn them off under SiteChorus → Settings → Translation sources, or turn them on again there yourself. Then erase again.', 'sitechorus' ), self::source( $source ) );
			}
		}

		foreach ( $this->editions->all() as $edition ) {
			if ( ( $edition->auto_translate_new['by'] ?? null ) === $id ) {
				/* translators: %s: Language name, such as "English". */
				$messages[] = sprintf( __( 'This person turned on the automatic translation of new pages and posts into %s. Turn it off on that language\'s page under SiteChorus → Languages, or turn it on again there yourself. Then erase again.', 'sitechorus' ), $edition->name );
			}
		}

		if ( ( new BaselinesTable() )->has_creator( $id ) || ( new Catalogue() )->has_editor( $id ) ) {
			$messages[] = __( 'SiteChorus keeps who made each translation and who last changed each theme and plugin text, by user ID, as a record of the site\'s content.', 'sitechorus' );
		}

		return $messages;
	}

	/**
	 * The one Activity line about the erasure, led by whoever erased and
	 * never naming the person: "erased the personal data SiteChorus kept
	 * about a user: 140 activity entries and 3 runs anonymised, 2 connected
	 * tools ended." A person who erased their own data is recorded like
	 * their anonymised entries, without a user ID: "A removed user erased
	 * the personal data SiteChorus kept about them: …".
	 *
	 * @param int   $id     User ID of the person.
	 * @param array $totals What changed.
	 * @phpstan-param Totals $totals
	 */
	private function record( int $id, array $totals ): void {
		$anonymised = array();
		$ended      = array();

		if ( $totals['entries'] > 0 ) {
			/* translators: %s: Number of activity entries. */
			$anonymised[] = sprintf( _n( '%s activity entry', '%s activity entries', $totals['entries'], 'sitechorus' ), number_format_i18n( $totals['entries'] ) );
		}

		if ( $totals['runs'] > 0 ) {
			/* translators: %s: Number of translation runs. */
			$anonymised[] = sprintf( _n( '%s run', '%s runs', $totals['runs'], 'sitechorus' ), number_format_i18n( $totals['runs'] ) );
		}

		if ( $totals['tools'] > 0 ) {
			/* translators: %s: Number of connected tools. */
			$ended[] = sprintf( _n( '%s connected tool', '%s connected tools', $totals['tools'], 'sitechorus' ), number_format_i18n( $totals['tools'] ) );
		}

		if ( $totals['personal'] > 0 ) {
			/* translators: %s: Number of personal access tokens. */
			$ended[] = sprintf( _n( '%s personal access token', '%s personal access tokens', $totals['personal'], 'sitechorus' ), number_format_i18n( $totals['personal'] ) );
		}

		$parts = array();

		if ( array() !== $anonymised ) {
			/* translators: %s: What was anonymised, such as "140 activity entries and 3 runs". */
			$parts[] = sprintf( __( '%s anonymised', 'sitechorus' ), wp_sprintf_l( '%l', $anonymised ) );
		}

		if ( array() !== $ended ) {
			/* translators: %s: What ended, such as "2 connected tools". */
			$parts[] = sprintf( __( '%s ended', 'sitechorus' ), wp_sprintf_l( '%l', $ended ) );
		}

		$own      = self::erases_own_data( $id );
		$what     = implode( ', ', $parts );
		$sentence = match ( true ) {
			$own && '' === $what => __( 'Erased the personal data SiteChorus kept about them.', 'sitechorus' ),
			/* translators: %s: What changed, such as "140 activity entries and 3 runs anonymised, 2 connected tools ended". */
			$own                 => sprintf( __( 'Erased the personal data SiteChorus kept about them: %s.', 'sitechorus' ), $what ),
			'' === $what         => __( 'Erased the personal data SiteChorus kept about a user.', 'sitechorus' ),
			/* translators: %s: What changed, such as "140 activity entries and 3 runs anonymised, 2 connected tools ended". */
			default              => sprintf( __( 'Erased the personal data SiteChorus kept about a user: %s.', 'sitechorus' ), $what ),
		};

		$this->activity->record(
			$own ? Actor::user( 0, Actor::CHANNEL_ADMIN ) : self::eraser(),
			'personal_data_erased',
			$sentence,
			null,
			'',
			'',
			array(
				'activity_entries'       => $totals['entries'],
				'runs'                   => $totals['runs'],
				'connected_tools'        => $totals['tools'],
				'personal_access_tokens' => $totals['personal'],
			)
		);
	}

	/**
	 * Whether the signed-in person erases their own data, outside WP-CLI.
	 *
	 * @param int $id User ID of the erased person.
	 * @return bool
	 */
	private static function erases_own_data( int $id ): bool {
		return get_current_user_id() === $id && ! ( defined( 'WP_CLI' ) && WP_CLI );
	}

	/**
	 * Who erased someone else's data: the person running WP-CLI, the
	 * signed-in person, or SiteChorus when nobody is signed in.
	 *
	 * @return Actor
	 */
	private static function eraser(): Actor {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return Actor::command_line();
		}

		return get_current_user_id() > 0 ? Actor::current() : Actor::system();
	}

	/**
	 * A source's name, or its ID when the source is gone.
	 *
	 * @param string $source Source ID.
	 * @return string
	 */
	private static function source( string $source ): string {
		$label = Labels::source( $source );

		return '' === $label ? $source : $label;
	}

	/**
	 * WordPress's answer for one page. WordPress joins the messages of every
	 * page, so only the last page has any.
	 *
	 * @param bool     $removed  Whether this page changed anything.
	 * @param string[] $messages Why something stays.
	 * @phpstan-param list<string> $messages
	 * @param bool     $done     Whether nothing of the person is left to change.
	 * @return Answer
	 */
	private static function answer( bool $removed, array $messages, bool $done ): array {
		return array(
			'items_removed'  => $removed,
			'items_retained' => array() !== $messages,
			'messages'       => $messages,
			'done'           => $done,
		);
	}
}
