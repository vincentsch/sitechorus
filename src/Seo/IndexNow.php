<?php
/**
 * Telling search engines about new and changed pages through IndexNow.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo;

use ActionScheduler_Store;
use SiteChorus\Content\ObjectEditions;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionsDocument;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Settings\Settings;
use SiteChorus\Settings\SettingsStore;
use WP_Post;

/**
 * Off by default (the setting `indexnow`). While it is on:
 *
 * - the key file `/<key>.txt` answers with the key on every host the site
 *   answers (`serve_key_file()`, with pretty permalinks);
 * - a page or post that is published, that loses its password, or whose
 *   title, content, excerpt or address changes while it is published, in a
 *   live language, joins the queue (`post_saved()`), unless another plugin
 *   already sends IndexNow (`IndexNowSenders`); one of a type that is not
 *   translated counts for the main language, where search engines list it
 *   (`SharedContent`);
 * - a language that goes live joins the queue as a launch
 *   (`editions_changed()`), also when another plugin sends;
 * - a live market language that starts showing pages of another language
 *   joins it with its market steps only (`IndexNowQueue::add_market_steps()`):
 *   when that language goes live, when its policy becomes `market_pages`
 *   or its fallback chain gains a language (`editions_changed()`), and when
 *   the market page settings gain a kind (`market_kinds_added()`);
 * - one Action Scheduler action, `sitechorus_indexnow_send`, sends the
 *   queue a few minutes later (`IndexNowRun`). One clock for the whole site
 *   keeps every host to one request every 10 minutes.
 *
 * Nothing is queued or sent while the site discourages search engines, or
 * while its addresses are not readable: IndexNow could not fetch the key
 * file then. Page views, admin screens and saves never contact IndexNow;
 * only the background action does.
 *
 * Whoever has the key can send addresses in the site's name, so `view()`
 * gives its address only to people who manage SiteChorus.
 *
 * @phpstan-import-type Last from IndexNowState
 * @phpstan-type View array{enabled:bool,key_url:string|null,other_sender:string|null,pending:array{pages:int,launches:list<string>},last:Last|null,sentence:string}
 */
final class IndexNow {

	/**
	 * The Action Scheduler action that sends.
	 */
	public const HOOK = 'sitechorus_indexnow_send';

	/**
	 * Where every request goes; it shares the addresses with every search
	 * engine that takes part.
	 */
	public const ENDPOINT = 'https://api.indexnow.org/indexnow';

	/**
	 * Seconds between a change and its send, so changes made together go
	 * out in one request.
	 */
	public const DELAY = 300;

	/**
	 * Seconds between two runs that send.
	 */
	public const INTERVAL = 600;

	/**
	 * Addresses one request carries at most.
	 */
	public const LIMIT = 10000;

	/**
	 * IndexNow's status for a key file it could not read.
	 */
	public const KEY_NOT_READ = 403;

	/**
	 * The fields of a published post whose change is sent.
	 */
	private const CHANGED_FIELDS = array( 'post_title', 'post_content', 'post_excerpt', 'post_name' );

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'parse_request', array( self::class, 'serve_key_file' ), 0, 1 );
		add_action( 'wp_after_insert_post', array( self::class, 'post_saved' ), 20, 4 );
		add_action( self::HOOK, array( self::class, 'run_scheduled' ), 10, 0 );
		add_action( ScheduledEvents::RUN_UPKEEP, array( self::class, 'upkeep' ), 20, 0 );
	}

	/**
	 * `parse_request`: answer the key file with the key as plain text, then
	 * stop.
	 *
	 * @param mixed $wp WordPress request.
	 */
	public static function serve_key_file( mixed $wp ): void {
		$key = self::key_file_request( $wp );

		if ( null === $key ) {
			return;
		}

		self::send_key_file( $key );
		exit;
	}

	/**
	 * The key a request asks for as its key file, or null: the path must be
	 * exactly `<key>.txt` and the setting on. The path is looked at first,
	 * so other requests read nothing more.
	 *
	 * @param mixed $wp WordPress request.
	 * @return string|null
	 */
	public static function key_file_request( mixed $wp ): ?string {
		if ( ! $wp instanceof \WP || 1 !== preg_match( '/^([0-9a-f]{32})\.txt$/', (string) $wp->request, $match ) ) {
			return null;
		}

		if ( ! ( new SettingsStore() )->get()->indexnow ) {
			return null;
		}

		return IndexNowState::get()['key'] === $match[1] ? $match[1] : null;
	}

	/**
	 * Print the key file: the key and nothing else, kept out of search
	 * results, without a cookie.
	 *
	 * @param string $key Key.
	 */
	public static function send_key_file( string $key ): void {
		status_header( 200 );

		if ( ! headers_sent() ) {
			header( 'Content-Type: text/plain; charset=utf-8' );
			header( 'X-Robots-Tag: noindex' );
		}

		echo esc_html( $key );
	}

	/**
	 * `wp_after_insert_post`: queue a page or post that was published or
	 * changed visibly while published, in a live language. Writes the queue
	 * only, and makes no outside request.
	 *
	 * @param mixed $post_id     Post ID.
	 * @param mixed $post        The post as saved.
	 * @param mixed $update      Whether an existing post was updated.
	 * @param mixed $post_before The post before the save, null for a new one.
	 */
	public static function post_saved( mixed $post_id, mixed $post, mixed $update = false, mixed $post_before = null ): void {
		if ( ! $post instanceof WP_Post || ! self::changed_visibly( $post, $post_before instanceof WP_Post ? $post_before : null ) ) {
			return;
		}

		if ( ! self::sends( ( new SettingsStore() )->get() ) || null !== IndexNowSenders::active() || ! self::sendable_type( $post->post_type ) ) {
			return;
		}

		$registry = new EditionRegistry();
		$edition  = SharedContent::is_post_type( $post->post_type ) ? $registry->document()->main()->id : ( new ObjectEditions( null, null, $registry ) )->of_post( $post );

		if ( null === $edition || true !== $registry->find( $edition )?->is_live() ) {
			return;
		}

		( new IndexNowQueue() )->add_post( (int) $post->ID );
		self::schedule();
	}

	/**
	 * Whether a save opened a post to everyone, by publishing it or by
	 * taking its password away, or changed what an open post shows: its
	 * title, content, excerpt or address. A post with a password counts as
	 * one that is not published.
	 *
	 * @param WP_Post      $post   The post as saved.
	 * @param WP_Post|null $before The post before the save.
	 * @return bool
	 */
	public static function changed_visibly( WP_Post $post, ?WP_Post $before ): bool {
		if ( ! self::is_open( $post ) ) {
			return false;
		}

		if ( null === $before || ! self::is_open( $before ) ) {
			return true;
		}

		foreach ( self::CHANGED_FIELDS as $field ) {
			if ( (string) $before->{$field} !== (string) $post->{$field} ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether everyone can read a post: published, without a password.
	 *
	 * @param WP_Post $post Post.
	 * @return bool
	 */
	private static function is_open( WP_Post $post ): bool {
		return 'publish' === $post->post_status && '' === $post->post_password;
	}

	/**
	 * Whether pages of a post type can be sent: public, and content rather
	 * than a site part (templates, template parts, synced patterns and
	 * navigation menus) or an attachment. A type that is not translated has
	 * one address for search engines, in the main language.
	 *
	 * @param string $post_type Post type.
	 * @return bool
	 */
	public static function sendable_type( string $post_type ): bool {
		return TranslatableTypes::counts_as_content( $post_type ) && is_post_type_viewable( $post_type ) && ( ( new TranslatableTypes() )->is_post_type( $post_type ) || SharedContent::is_post_type( $post_type ) );
	}

	/**
	 * Whether SiteChorus sends at all: the setting is on, the site does not
	 * discourage search engines, and IndexNow can fetch the key file.
	 *
	 * @param Settings $settings Settings.
	 * @return bool
	 */
	public static function sends( Settings $settings ): bool {
		return $settings->indexnow && ! Indexability::discouraged() && self::can_serve_key_file();
	}

	/**
	 * Whether the key file has an address: only with readable addresses
	 * does WordPress learn which file a request asks for.
	 *
	 * @return bool
	 */
	public static function can_serve_key_file(): bool {
		return EditionUrls::is_pretty_structure( (string) get_option( 'permalink_structure' ) );
	}

	/**
	 * The languages were saved: queue the launch of each language that went
	 * live, and the market steps of each live market language that shows
	 * pages of a language it did not show them from before, then schedule
	 * a send. Also when another plugin sends IndexNow, because no other
	 * plugin knows about launches and market pages.
	 *
	 * @param EditionsDocument $before Editions before the save.
	 * @param EditionsDocument $after  Editions as saved.
	 */
	public static function editions_changed( EditionsDocument $before, EditionsDocument $after ): void {
		$launches = array();
		$markets  = array();

		foreach ( $after->all() as $edition ) {
			$was = $before->find( $edition->id );

			if ( ! $edition->is_live() ) {
				continue;
			}

			if ( null === $was || ! $was->is_live() ) {
				// A launch sends the market steps too.
				$launches[] = $edition->id;
			} elseif ( MarketPages::uses_market_pages( $edition, $after ) && array() !== array_diff( MarketPages::stand_ins( $edition, $after, true ), self::stand_ins( $was, $before ) ) ) {
				$markets[] = $edition->id;
			}
		}

		if ( ( array() === $launches && array() === $markets ) || ! self::sends( ( new SettingsStore() )->get() ) ) {
			return;
		}

		$queue = new IndexNowQueue();

		foreach ( $launches as $edition ) {
			$queue->add_launch( $edition );
		}

		foreach ( $markets as $edition ) {
			$queue->add_market_steps( $edition );
		}

		self::schedule();
	}

	/**
	 * The market page settings gained a kind of pages or archives: queue
	 * the market steps of every live market language that shows pages of
	 * another language, and schedule a send.
	 */
	public static function market_kinds_added(): void {
		if ( ! self::sends( ( new SettingsStore() )->get() ) ) {
			return;
		}

		$document = ( new EditionRegistry() )->document();
		$markets  = array_filter( MarketPages::markets( $document ), static fn ( Edition $market ): bool => $market->is_live() && array() !== MarketPages::stand_ins( $market, $document, true ) );

		if ( array() === $markets ) {
			return;
		}

		$queue = new IndexNowQueue();

		foreach ( $markets as $market ) {
			$queue->add_market_steps( $market->id );
		}

		self::schedule();
	}

	/**
	 * The languages a language showed market pages from, in the public view:
	 * none when it showed no market pages.
	 *
	 * @param Edition          $edition  Language, as it was.
	 * @param EditionsDocument $document Editions, as they were.
	 * @return list<string>
	 */
	private static function stand_ins( Edition $edition, EditionsDocument $document ): array {
		return MarketPages::uses_market_pages( $edition, $document ) ? MarketPages::stand_ins( $edition, $document, true ) : array();
	}

	/**
	 * The setting was saved with another value: turning it on makes the key
	 * when there is none yet; turning it off empties the queue and drops
	 * the waiting send, and keeps the key.
	 *
	 * @param bool $on Whether it is on now.
	 */
	public static function setting_changed( bool $on ): void {
		if ( $on ) {
			IndexNowState::ensure_key();
			return;
		}

		( new IndexNowQueue() )->clear();

		if ( ScheduledEvents::action_scheduler_ready() ) {
			as_unschedule_all_actions( self::HOOK, array(), ScheduledEvents::ACTION_GROUP );
		}
	}

	/**
	 * Schedule a send when none waits: a few minutes from now, or when the
	 * clock allows the next request, whichever is later. Waits for Action
	 * Scheduler when it is not ready on this site yet (the hourly upkeep
	 * schedules it then).
	 */
	public static function schedule(): void {
		self::schedule_at( max( time() + self::DELAY, self::may_send_at( IndexNowState::get() ) ) );
	}

	/**
	 * Schedule a send at a time, unless one already waits. Only a waiting
	 * action counts: a run in progress schedules its follow-up itself.
	 *
	 * @param int $at Unix time.
	 */
	public static function schedule_at( int $at ): void {
		if ( ! ScheduledEvents::action_scheduler_ready() || self::send_waits() ) {
			return;
		}

		as_schedule_single_action( $at, self::HOOK, array(), ScheduledEvents::ACTION_GROUP );
	}

	/**
	 * Whether a send waits to run.
	 *
	 * @return bool
	 */
	public static function send_waits(): bool {
		$waiting = as_get_scheduled_actions(
			array(
				'hook'     => self::HOOK,
				'group'    => ScheduledEvents::ACTION_GROUP,
				'status'   => ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 1,
			),
			'ids'
		);

		return is_array( $waiting ) && array() !== $waiting;
	}

	/**
	 * The earliest time the clock allows the next request: 10 minutes
	 * after the last run that sent, and not before the wait IndexNow asked
	 * for. 0 when nothing holds it back.
	 *
	 * @param array $state State.
	 * @phpstan-param array{sent_at:string|null,wait_until:string|null} $state
	 * @return int
	 */
	public static function may_send_at( array $state ): int {
		$sent_at = IndexNowState::time( $state['sent_at'] );
		$wait    = IndexNowState::time( $state['wait_until'] );

		return max( null === $sent_at ? 0 : $sent_at + self::INTERVAL, $wait ?? 0 );
	}

	/**
	 * Action Scheduler callback.
	 */
	public static function run_scheduled(): void {
		( new IndexNowRun() )->run();
	}

	/**
	 * Hourly upkeep: a queue without a waiting send (the action was lost,
	 * Action Scheduler was not ready when the page was saved, or the site
	 * had no readable addresses when it ran) gets one.
	 */
	public static function upkeep(): void {
		if ( ! ( new SettingsStore() )->get()->indexnow || ! self::can_serve_key_file() || ! ( new IndexNowQueue() )->has_work() ) {
			return;
		}

		self::schedule();
	}

	/**
	 * The key file's address on a host, in the site's own scheme and under
	 * its home path.
	 *
	 * @param string      $key  Key.
	 * @param string|null $host Host, with its port when it has one; the site's own host when null.
	 * @return string
	 */
	public static function key_url( string $key, ?string $host = null ): string {
		$home   = untrailingslashit( (string) get_option( 'home' ) );
		$scheme = wp_parse_url( $home, PHP_URL_SCHEME );
		$path   = wp_parse_url( $home, PHP_URL_PATH );

		return ( is_string( $scheme ) ? $scheme : 'https' ) . '://' . ( $host ?? self::host_of( $home ) ) . ( is_string( $path ) ? untrailingslashit( $path ) : '' ) . '/' . $key . '.txt';
	}

	/**
	 * The host of an address, with its port when it has one: one request
	 * carries the addresses of one host.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	public static function host_of( string $url ): string {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		$port = wp_parse_url( $url, PHP_URL_PORT );

		return ( is_string( $host ) ? strtolower( $host ) : '' ) . ( is_int( $port ) ? ':' . $port : '' );
	}

	/**
	 * What `GET /settings` answers as `indexnow`. Only people who manage
	 * SiteChorus get the address of the key file: `key_url` is null for
	 * everyone else, and so is the address in the sentence about a send
	 * that IndexNow refused because it could not read the file. That
	 * sentence is written here, from the stored status and host, whatever
	 * sentence an earlier version stored.
	 *
	 * @param Settings $settings Settings.
	 * @param Actor    $reader   Who reads it.
	 * @return View
	 */
	public static function view( Settings $settings, Actor $reader ): array {
		// Both options in one query when they are not cached yet: `GET /settings` and most Settings tabs show this.
		wp_prime_option_caches( array( IndexNowState::OPTION, IndexNowQueue::OPTION ) );

		$state  = IndexNowState::shown();
		$queue  = IndexNowQueue::shown();
		$sender = IndexNowSenders::active();
		$last   = $state['last'];
		$key    = $reader->can( Capabilities::MANAGE ) ? $state['key'] : '';

		if ( null !== $last && self::KEY_NOT_READ === $last['status'] ) {
			$last['sentence'] = self::key_not_read_sentence( '' === $key ? null : self::key_url( $key, '' === $last['host'] ? null : $last['host'] ) );
		}

		return array(
			'enabled'      => $settings->indexnow,
			'key_url'      => $settings->indexnow && '' !== $key ? self::key_url( $key ) : null,
			'other_sender' => $sender,
			'pending'      => array(
				'pages'    => count( $queue['posts'] ),
				'launches' => array_map( 'strval', array_keys( $queue['launches'] ) ),
			),
			'last'         => $last,
			'sentence'     => self::sentence( $settings->indexnow, $sender ),
		);
	}

	/**
	 * What SiteChorus does now, in one sentence.
	 *
	 * @param bool        $on     Whether the setting is on.
	 * @param string|null $sender The other sender's name, or null.
	 * @return string
	 */
	public static function sentence( bool $on, ?string $sender ): string {
		if ( ! $on ) {
			return __( 'SiteChorus does not tell search engines about changes. They find new and changed pages on their next visit.', 'sitechorus' );
		}

		return self::limit_sentence( $sender ) ?? __( 'SiteChorus tells search engines about new and changed pages in your live languages a few minutes after they change.', 'sitechorus' );
	}

	/**
	 * Why SiteChorus sends nothing, or only languages that go live, while
	 * the setting is on; null when it sends everything.
	 *
	 * @param string|null $sender The other sender's name, or null.
	 * @return string|null
	 */
	public static function limit_sentence( ?string $sender ): ?string {
		return match ( true ) {
			Indexability::discouraged()  => self::discouraged_sentence(),
			! self::can_serve_key_file() => self::plain_addresses_sentence(),
			null !== $sender             => self::sender_sentence( $sender ),
			default                      => null,
		};
	}

	/**
	 * The sentence while the site asks search engines not to index it.
	 *
	 * @return string
	 */
	public static function discouraged_sentence(): string {
		return __( 'Your site asks search engines not to index it (Settings, Reading), so SiteChorus sends nothing.', 'sitechorus' );
	}

	/**
	 * The sentence while the site's addresses are not readable, so nothing
	 * answers at the key file's address.
	 *
	 * @return string
	 */
	public static function plain_addresses_sentence(): string {
		return __( 'Readable addresses are off, so search engines cannot fetch the IndexNow key and SiteChorus sends nothing until you turn them on.', 'sitechorus' );
	}

	/**
	 * The sentence about a send IndexNow refused because it could not read
	 * the key file.
	 *
	 * @param string|null $key_url The key file's address on the host of the send; null for a reader who may not have it.
	 * @return string
	 */
	public static function key_not_read_sentence( ?string $key_url ): string {
		if ( null === $key_url ) {
			return __( 'IndexNow could not read the key file. Someone who manages SiteChorus can open its address under Settings, Addresses.', 'sitechorus' );
		}

		/* translators: %s: Address of the key file, such as "https://www.example.com/5f1c0e2b9a4d4c7e8f3a6b1d2c9e0f47.txt". */
		return sprintf( __( 'IndexNow could not read the key file at %s. Open that address: it must show the key. A security plugin or a cache may block it. SiteChorus does not send these addresses again.', 'sitechorus' ), $key_url );
	}

	/**
	 * The sentence while another plugin sends IndexNow.
	 *
	 * @param string $sender The plugin's name, such as "Rank Math".
	 * @return string
	 */
	public static function sender_sentence( string $sender ): string {
		/* translators: %s: Name of another plugin that tells search engines about changes, such as "Rank Math". */
		return sprintf( __( '%1$s already tells search engines about new and changed pages, translations included. SiteChorus leaves that to %1$s and tells them only when a language goes live.', 'sitechorus' ), $sender );
	}
}
