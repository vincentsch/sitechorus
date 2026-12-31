<?php
/**
 * SiteChorus's part of Tools → Export Personal Data.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Privacy;

use SiteChorus\Admin\Labels;
use SiteChorus\Admin\TranslationsFilter;
use SiteChorus\Auth\Client;
use SiteChorus\Auth\Clients;
use SiteChorus\Auth\Connection;
use SiteChorus\Auth\PendingCode;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editor\EditorForms;
use SiteChorus\Jobs\Job;
use SiteChorus\Jobs\JobItem;
use SiteChorus\Jobs\JobView;
use SiteChorus\Jobs\RunChoices;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Sources\DeepL\Account;
use SiteChorus\Sources\ManualSource;
use SiteChorus\Sources\UnSpar\Connection as UnSparConnection;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Storage\JobItemsTable;
use SiteChorus\Storage\JobsTable;
use SiteChorus\Storage\OAuthCodesTable;
use SiteChorus\Storage\OAuthConnectionsTable;
use SiteChorus\Storage\OAuthTime;
use WP_User;

/**
 * What SiteChorus keeps about one person, for WordPress's Tools → Export
 * Personal Data, in four groups:
 *
 * - "SiteChorus activity": each entry the person made, with its time, its
 *   sentence as the Activity screen shows it, its languages and what it
 *   came through;
 * - "SiteChorus connected tools": their tool logins and personal access
 *   tokens, and the logins they answered that are still stored; where a
 *   tool registered from only when nobody else uses it
 *   (`ToolRegistration`);
 * - "SiteChorus translation runs": the runs they started, also through an
 *   automatic rule they turned on, as they may read them (a page they may
 *   no longer read is not named), and the settings they turned on or set
 *   up (automatic updates, automatic translation of new pages and posts,
 *   the UnSpar connection and the DeepL key);
 * - "SiteChorus choices": every user meta key of SiteChorus, such as the
 *   source they chose last.
 *
 * The first page holds the tools, the settings and the choices, the next
 * ones the runs (`RUNS_PAGE` each), the last ones the activity
 * (`ACTIVITY_PAGE` each, in the order it was written). Never a token, a
 * hash or a secret.
 *
 * @phpstan-type Field array{name:string,value:string}
 * @phpstan-type Item array{group_id:string,group_label:string,group_description:string,item_id:string,data:list<Field>}
 */
final class PersonalDataExporter {

	/**
	 * The exporter's key.
	 */
	public const ID = 'sitechorus';

	/**
	 * Activity entries per page.
	 */
	public const ACTIVITY_PAGE = 500;

	/**
	 * Runs per page.
	 */
	public const RUNS_PAGE = 100;

	/**
	 * Connections read per query.
	 */
	private const CONNECTIONS_PAGE = 100;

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
	 * Logins people answered.
	 *
	 * @var OAuthCodesTable
	 */
	private OAuthCodesTable $codes;

	/**
	 * Tools.
	 *
	 * @var Clients
	 */
	private Clients $clients;

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $editions;

	/**
	 * Create the exporter.
	 *
	 * @param ActivityLog|null           $activity    Activity log.
	 * @param JobsTable|null             $jobs        Runs.
	 * @param JobItemsTable|null         $items       Run items.
	 * @param OAuthConnectionsTable|null $connections Tool logins and personal access tokens.
	 * @param OAuthCodesTable|null       $codes       Logins people answered.
	 * @param Clients|null               $clients     Tools.
	 * @param EditionRegistry|null       $editions    Editions.
	 */
	public function __construct( ?ActivityLog $activity = null, ?JobsTable $jobs = null, ?JobItemsTable $items = null, ?OAuthConnectionsTable $connections = null, ?OAuthCodesTable $codes = null, ?Clients $clients = null, ?EditionRegistry $editions = null ) {
		$this->activity    = $activity ?? new ActivityLog();
		$this->jobs        = $jobs ?? new JobsTable();
		$this->items       = $items ?? new JobItemsTable();
		$this->connections = $connections ?? new OAuthConnectionsTable();
		$this->codes       = $codes ?? new OAuthCodesTable();
		$this->clients     = $clients ?? new Clients();
		$this->editions    = $editions ?? new EditionRegistry();
	}

	/**
	 * Add the exporter to WordPress's list.
	 *
	 * @param mixed $exporters Exporters by key.
	 * @return array<mixed>
	 */
	public static function register( mixed $exporters ): array {
		$exporters             = is_array( $exporters ) ? $exporters : array();
		$exporters[ self::ID ] = array(
			'exporter_friendly_name' => __( 'SiteChorus', 'sitechorus' ),
			'callback'               => array( self::class, 'export' ),
		);

		return $exporters;
	}

	/**
	 * WordPress's exporter callback.
	 *
	 * @param string $email The email address of the request.
	 * @param int    $page  Page, from 1.
	 * @return array{data:list<Item>,done:bool}
	 */
	public static function export( string $email, int $page = 1 ): array {
		return ( new self() )->page( $email, $page );
	}

	/**
	 * One page of the export. An address without a user has nothing.
	 *
	 * @param string $email The email address of the request.
	 * @param int    $page  Page, from 1.
	 * @return array{data:list<Item>,done:bool}
	 */
	public function page( string $email, int $page ): array {
		$user = get_user_by( 'email', $email );

		if ( ! $user instanceof WP_User ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		$page = max( 1, $page );

		if ( 1 === $page ) {
			return array(
				'data' => array_merge( $this->tools( $user ), $this->standing( $user ), $this->choices( $user ) ),
				'done' => false,
			);
		}

		$run_pages = (int) ceil( $this->jobs->count_for_user( (int) $user->ID ) / self::RUNS_PAGE );

		if ( $page - 1 <= $run_pages ) {
			return array(
				'data' => $this->runs( $user, ( $page - 2 ) * self::RUNS_PAGE ),
				'done' => false,
			);
		}

		$offset  = ( $page - 2 - $run_pages ) * self::ACTIVITY_PAGE;
		$entries = $this->activity->of_user( (int) $user->ID, self::ACTIVITY_PAGE + 1, $offset );
		$done    = count( $entries ) <= self::ACTIVITY_PAGE;

		return array(
			'data' => array_map( array( $this, 'activity_item' ), array_slice( $entries, 0, self::ACTIVITY_PAGE ) ),
			'done' => $done,
		);
	}

	/**
	 * The person's tool logins and personal access tokens, and the logins
	 * they answered that are still stored.
	 *
	 * @param WP_User $user Person.
	 * @return list<Item>
	 */
	private function tools( WP_User $user ): array {
		$items  = array();
		$before = 0;

		do {
			$page = $this->connections->page( (int) $user->ID, self::CONNECTIONS_PAGE, $before );
			$full = count( $page ) === self::CONNECTIONS_PAGE;

			foreach ( $page as $connection ) {
				$items[] = $this->connection_item( $connection, (int) $user->ID );
				$before  = $connection->row_id;
			}
		} while ( $full );

		foreach ( $this->codes->for_user( (int) $user->ID ) as $code ) {
			$items[] = $this->login_item( $code, (int) $user->ID );
		}

		return $items;
	}

	/**
	 * A tool login or personal access token.
	 *
	 * @param Connection $connection Connection.
	 * @param int        $user_id    Person.
	 * @return Item
	 */
	private function connection_item( Connection $connection, int $user_id ): array {
		$client = $connection->is_personal() ? null : $this->clients->find( $connection->client_id );
		$data   = array(
			self::field( __( 'Name', 'sitechorus' ), $connection->name ),
			self::field( __( 'Kind', 'sitechorus' ), $connection->is_personal() ? __( 'Personal access token', 'sitechorus' ) : __( 'Connected tool', 'sitechorus' ) ),
		);

		if ( ! $connection->is_personal() ) {
			$data[] = self::field( __( 'Tool', 'sitechorus' ), null === $client ? __( 'A connected tool', 'sitechorus' ) : $client->name );
		}

		$data[] = self::field( __( 'Permissions', 'sitechorus' ), implode( ' ', array_map( static fn ( string $scope ): string => Labels::scope( $scope ) . '.', $connection->scopes ) ) );
		$data[] = self::field( __( 'Created', 'sitechorus' ), Labels::time( OAuthTime::iso( $connection->created_at ) ) );
		$data[] = self::field( __( 'Last used', 'sitechorus' ), Labels::time( OAuthTime::iso( $connection->last_used_at ) ) );
		$data[] = self::field( __( 'Expires', 'sitechorus' ), Labels::time( OAuthTime::iso( $connection->expires_at ) ) );

		if ( null !== $connection->last_used_at ) {
			$data[] = self::field( __( 'Last IP address', 'sitechorus' ), $connection->last_used_ip );
			$data[] = self::field( __( 'Last browser or tool', 'sitechorus' ), $connection->last_used_user_agent );
		}

		$data = array_merge( $data, $this->registration( $client, $user_id ) );

		return self::item( 'tools', 'sitechorus-connection-' . $connection->id, $data );
	}

	/**
	 * A login the person approved or declined.
	 *
	 * @param PendingCode $code    Login.
	 * @param int         $user_id Person.
	 * @return Item
	 */
	private function login_item( PendingCode $code, int $user_id ): array {
		$client = $this->clients->find( $code->client_id );
		$data   = array(
			self::field( __( 'Kind', 'sitechorus' ), __( 'Login of a tool', 'sitechorus' ) ),
			self::field( __( 'Tool', 'sitechorus' ), null === $client ? __( 'A connected tool', 'sitechorus' ) : $client->name ),
		);

		if ( '' !== $code->device_name ) {
			$data[] = self::field( __( 'Device', 'sitechorus' ), $code->device_name );
		}

		$data[] = self::field(
			__( 'Answer', 'sitechorus' ),
			match ( $code->status ) {
				'approved' => __( 'Approved', 'sitechorus' ),
				'used'     => __( 'Approved, and the tool logged in', 'sitechorus' ),
				'denied'   => __( 'Declined', 'sitechorus' ),
				default    => __( 'Not answered', 'sitechorus' ),
			}
		);
		$data[] = self::field( __( 'Asked', 'sitechorus' ), Labels::time( OAuthTime::iso( $code->created_at ) ) );
		$data[] = self::field( __( 'IP address that asked', 'sitechorus' ), $code->request_ip );
		$data[] = self::field( __( 'Browser or tool that asked', 'sitechorus' ), $code->request_user_agent );

		return self::item( 'tools', 'sitechorus-login-' . $code->row_id, array_merge( $data, $this->registration( $client, $user_id ) ) );
	}

	/**
	 * Where a tool that registered itself registered from, when only this
	 * person uses it; otherwise the details belong to the tool.
	 *
	 * @param Client|null $client  Tool.
	 * @param int         $user_id Person.
	 * @return list<Field>
	 */
	private function registration( ?Client $client, int $user_id ): array {
		if ( null === $client || $client->builtin || ( '' === $client->registered_ip && '' === $client->registered_user_agent ) || ! ToolRegistration::is_only_theirs( $client->id, $user_id, $this->connections, $this->codes ) ) {
			return array();
		}

		return array(
			self::field( __( 'Registered from IP address', 'sitechorus' ), $client->registered_ip ),
			self::field( __( 'Registered with browser or tool', 'sitechorus' ), $client->registered_user_agent ),
		);
	}

	/**
	 * The settings that name the person as the one who turned them on or set
	 * them up.
	 *
	 * @param WP_User $user Person.
	 * @return list<Item>
	 */
	private function standing( WP_User $user ): array {
		$id       = (int) $user->ID;
		$settings = ( new SettingsStore() )->get();
		$items    = array();

		foreach ( $settings->auto_update_sources() as $source ) {
			$rule = $settings->auto_update( $source );

			if ( null !== $rule && $id === $rule['by'] ) {
				/* translators: %s: Source name, such as "UnSpar". */
				$setting = sprintf( __( 'This person turned on automatic updates with %s', 'sitechorus' ), self::source( $source ) );
				$items[] = self::item(
					'runs',
					'sitechorus-auto-updates-' . $source,
					array(
						self::field( __( 'Setting', 'sitechorus' ), $setting ),
						self::field( __( 'Turned on', 'sitechorus' ), Labels::time( $rule['since'] ) ),
					)
				);
			}
		}

		foreach ( $this->editions->all() as $edition ) {
			$rule = $edition->auto_translate_new;

			if ( null !== $rule && $id === $rule['by'] ) {
				/* translators: 1: Language name, such as "English", 2: Source name, such as "UnSpar". */
				$setting = sprintf( __( 'This person turned on the automatic translation of new pages and posts into %1$s with %2$s', 'sitechorus' ), $edition->name, self::source( $rule['source'] ) );
				$items[] = self::item(
					'runs',
					'sitechorus-auto-translate-' . $edition->id,
					array(
						self::field( __( 'Setting', 'sitechorus' ), $setting ),
						self::field( __( 'Turned on', 'sitechorus' ), Labels::time( $rule['since'] ) ),
					)
				);
			}
		}

		$unspar = ( new UnSparConnection() )->connection();

		if ( null !== $unspar && $id === $unspar['user_id'] ) {
			$items[] = self::item(
				'runs',
				'sitechorus-unspar-connection',
				array(
					self::field( __( 'Setting', 'sitechorus' ), __( 'This person connected the site to UnSpar', 'sitechorus' ) ),
					self::field( __( 'Connected', 'sitechorus' ), Labels::time( '' === $unspar['connected_at'] ? null : $unspar['connected_at'] ) ),
				)
			);
		}

		$deepl = ( new Account() )->key_facts();

		if ( null !== $deepl && $id === $deepl['saved_by'] ) {
			$items[] = self::item(
				'runs',
				'sitechorus-deepl-key',
				array(
					self::field( __( 'Setting', 'sitechorus' ), __( 'This person saved the DeepL key', 'sitechorus' ) ),
					self::field( __( 'Saved', 'sitechorus' ), Labels::time( '' === $deepl['saved_at'] ? null : $deepl['saved_at'] ) ),
				)
			);
		}

		return $items;
	}

	/**
	 * SiteChorus's user meta of the person, each key with a plain label:
	 * what they chose last when starting a run, the language they last
	 * listed translations in, a result waiting to show in the editor, and
	 * any other key with its stored value.
	 *
	 * @param WP_User $user Person.
	 * @return list<Item>
	 */
	private function choices( WP_User $user ): array {
		$id    = (int) $user->ID;
		$items = array();

		foreach ( DataInventory::user_meta_keys( $id ) as $key ) {
			$value = get_user_meta( $id, $key, true );
			$data  = match ( $key ) {
				RunChoices::META_KEY             => $this->run_choices( $id ),
				TranslationsFilter::META_EDITION => array(
					self::field( __( 'What SiteChorus remembers', 'sitechorus' ), __( 'The language this person last listed translations in', 'sitechorus' ) ),
					self::field( __( 'Language', 'sitechorus' ), is_string( $value ) ? ( $this->editions->find( $value )->name ?? $value ) : '' ),
				),
				EditorForms::NOTICE_META         => array(
					self::field( __( 'What SiteChorus remembers', 'sitechorus' ), __( 'The result of a change, waiting to show in the editor', 'sitechorus' ) ),
					self::field( __( 'Message', 'sitechorus' ), is_array( $value ) && is_string( $value['message'] ?? null ) ? $value['message'] : '' ),
				),
				default                          => array(
					self::field( __( 'What SiteChorus remembers', 'sitechorus' ), $key ),
					self::field( __( 'Value', 'sitechorus' ), is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value ) ),
				),
			};

			$items[] = self::item( 'choices', 'sitechorus-meta-' . sanitize_key( $key ), $data );
		}//end foreach

		return $items;
	}

	/**
	 * What the person chose last when starting a run: the source, and per
	 * language whether new translations were published.
	 *
	 * @param int $id User ID.
	 * @return list<Field>
	 */
	private function run_choices( int $id ): array {
		$choices = RunChoices::of( $id );
		$data    = array(
			self::field( __( 'What SiteChorus remembers', 'sitechorus' ), __( 'What this person chose last when starting a translation run', 'sitechorus' ) ),
			self::field( __( 'Source', 'sitechorus' ), self::source( $choices['source'] ) ),
		);

		foreach ( $choices['status'] as $edition => $status ) {
			$data[] = self::field( $this->editions->find( $edition )->name ?? $edition, 'publish' === $status ? __( 'Publish new translations', 'sitechorus' ) : __( 'Save new translations as drafts', 'sitechorus' ) );
		}

		return $data;
	}

	/**
	 * One page of the runs the person started, also through an automatic rule
	 * they turned on.
	 *
	 * @param WP_User $user   Person.
	 * @param int     $offset Runs to skip.
	 * @return list<Item>
	 */
	private function runs( WP_User $user, int $offset ): array {
		$view   = new JobView( $this->editions, null, null, $this->items );
		$reader = Actor::user( (int) $user->ID );
		$items  = array();

		foreach ( $this->jobs->for_user( (int) $user->ID, self::RUNS_PAGE, $offset ) as $job ) {
			$counts    = $this->items->counts( $job->id );
			$run       = $view->job( $job, $counts, null, $reader );
			$result    = Labels::run_status( $job->status, (int) ( $counts[ JobItem::FAILED ] ?? 0 ) )[1];
			$languages = Labels::language_list( array_map( fn ( string $edition ): string => $this->editions->find( $edition )->name ?? $edition, $job->editions ) );

			if ( in_array( $job->status, Job::FINISHED, true ) ) {
				/* translators: 1: How the run ended, such as "Done", 2: Its items, such as "3 of 4 done, 1 failed.". */
				$result = sprintf( __( '%1$s. %2$s', 'sitechorus' ), $result, (string) $run['summary'] );
			}

			$items[] = self::item(
				'runs',
				'sitechorus-run-' . $job->id,
				array(
					self::field( __( 'Started', 'sitechorus' ), Labels::time( is_string( $run['started_at'] ) ? $run['started_at'] : ( is_string( $run['created_at'] ) ? $run['created_at'] : null ) ) ),
					self::field( __( 'Started by', 'sitechorus' ), Labels::run_starter( is_array( $run['by'] ) ? $run['by'] : array() ) ),
					self::field( __( 'Source', 'sitechorus' ), self::source( $job->source ) ),
					self::field( __( 'Languages', 'sitechorus' ), $languages ),
					self::field( __( 'What it translated', 'sitechorus' ), (string) $run['title'] ),
					self::field( __( 'Result', 'sitechorus' ), $result ),
					self::field( __( 'Cost', 'sitechorus' ), Labels::run_cost( $run ) ),
				)
			);
		}//end foreach

		return $items;
	}

	/**
	 * An activity entry as the Activity screen shows it.
	 *
	 * @param array<string,mixed> $entry Entry as `ActivityLog` lists it.
	 * @return Item
	 */
	private function activity_item( array $entry ): array {
		$names = array();

		foreach ( array_filter( explode( ',', (string) $entry['edition'] ) ) as $edition ) {
			$names[] = $this->editions->find( $edition )->name ?? $edition;
		}

		$data = array(
			self::field( __( 'Time', 'sitechorus' ), Labels::time( (string) $entry['created_at'] ) ),
			self::field( __( 'What happened', 'sitechorus' ), Labels::activity_sentence( $entry ) ),
		);

		if ( array() !== $names ) {
			$data[] = self::field( __( 'Languages', 'sitechorus' ), Labels::language_list( $names ) );
		}

		// A tool's line names the tool and the device it runs on.
		$data[] = self::field( __( 'Through', 'sitechorus' ), '' === $entry['client'] ? Labels::channel( (string) $entry['channel'] ) : Labels::activity_actor( $entry ) );

		return self::item( 'activity', 'sitechorus-activity-' . (string) $entry['id'], $data );
	}

	/**
	 * A source's name: "By hand" for translations people make themselves.
	 *
	 * @param string $source Source ID.
	 * @return string
	 */
	private static function source( string $source ): string {
		$label = Labels::source( $source );

		if ( '' !== $label ) {
			return $label;
		}

		return ManualSource::ID === $source || '' === $source ? __( 'By hand', 'sitechorus' ) : $source;
	}

	/**
	 * An item of one of the groups.
	 *
	 * @param string $group `activity`, `tools`, `runs` or `choices`.
	 * @param string $id    Item ID, unique in the export.
	 * @param array  $data  Fields.
	 * @phpstan-param list<Field> $data
	 * @return Item
	 */
	private static function item( string $group, string $id, array $data ): array {
		$groups = array(
			'activity' => array( __( 'SiteChorus activity', 'sitechorus' ), __( 'What this person did with SiteChorus, as its Activity screen shows it.', 'sitechorus' ) ),
			'tools'    => array( __( 'SiteChorus connected tools', 'sitechorus' ), __( 'The tools and personal access tokens this person connected, and the logins of tools they answered that are still stored.', 'sitechorus' ) ),
			'runs'     => array( __( 'SiteChorus translation runs', 'sitechorus' ), __( 'The translation runs this person started, by hand or through an automatic rule they turned on, and the settings they set up.', 'sitechorus' ) ),
			'choices'  => array( __( 'SiteChorus choices', 'sitechorus' ), __( 'What SiteChorus remembers for this person on its screens, such as the source they chose last.', 'sitechorus' ) ),
		);

		return array(
			'group_id'          => 'sitechorus-' . $group,
			'group_label'       => $groups[ $group ][0],
			'group_description' => $groups[ $group ][1],
			'item_id'           => $id,
			'data'              => $data,
		);
	}

	/**
	 * One field of an item.
	 *
	 * @param string $name  Name.
	 * @param string $value Value.
	 * @return Field
	 */
	private static function field( string $name, string $value ): array {
		return array(
			'name'  => $name,
			'value' => $value,
		);
	}
}
