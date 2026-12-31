<?php
/**
 * Connecting, checking and disconnecting UnSpar.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources\UnSpar;

use SiteChorus\Jobs\Runner;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Security\Policy;
use SiteChorus\Sources\SourceFailure;
use SiteChorus\Support\ServiceError;

/**
 * The service behind `POST /sources/unspar/connect`, the callback screen,
 * `PATCH /sources/unspar { api_key }`, the source test and
 * `DELETE /sources/unspar/connection`, shared by the card, the API and
 * WP-CLI. Both ways to connect read `whoami` before they store the
 * connection, so a connected UnSpar always has a check.
 *
 * @phpstan-type Outcome array{outcome:string,message:string,return:array<string,mixed>|null,resume:bool,team:string,credits:int|null}
 */
final class UnSparService {

	public const OUTCOME_CONNECTED = 'connected';
	public const OUTCOME_CANCELLED = 'cancelled';
	public const OUTCOME_EXPIRED   = 'expired';
	public const OUTCOME_CONFLICT  = 'conflict';
	public const OUTCOME_FAILED    = 'failed';
	public const OUTCOME_NOTHING   = 'nothing';

	/**
	 * What disconnecting did, or for a dry run would do: end a one-click
	 * connection of this site in UnSpar (`oauth`), remove this site from
	 * UnSpar's connected sites for a team key (`key`), only forget a
	 * connection made for another address (`other_site`, a copy of the
	 * site), only forget a connection that already ended in UnSpar
	 * (`ended`) or that the site can no longer read (`unreadable`), forget
	 * it although UnSpar did not answer (`no_answer`, real calls only), or
	 * nothing, because nothing was connected (`nothing`).
	 */
	public const DISCONNECT_OAUTH      = 'oauth';
	public const DISCONNECT_KEY        = 'key';
	public const DISCONNECT_OTHER_SITE = 'other_site';
	public const DISCONNECT_ENDED      = 'ended';
	public const DISCONNECT_UNREADABLE = 'unreadable';
	public const DISCONNECT_NO_ANSWER  = 'no_answer';
	public const DISCONNECT_NOTHING    = 'nothing';

	/**
	 * Transient of the last balance read, which allows one UnSpar read every
	 * two seconds per site.
	 */
	public const BALANCE_TRANSIENT = 'sitechorus_unspar_balance';

	/**
	 * Seconds a balance read is reused.
	 */
	public const BALANCE_SECONDS = 2;

	/**
	 * Prefix of the per-user transient that says a Translate dialog waits
	 * for a purchase in another tab (it reads the balance while it waits),
	 * so the purchase tab's return screen can tell a purchase from a visit
	 * by hand. Uninstall removes it with every other `sitechorus_`
	 * transient.
	 */
	public const PURCHASE_WAIT_PREFIX = 'sitechorus_unspar_purchase_wait_';

	/**
	 * How long that lasts after the dialog's last read: its ten minutes of
	 * waiting, and a little more for the tab's way back.
	 */
	public const PURCHASE_WAIT_SECONDS = 11 * MINUTE_IN_SECONDS;

	/**
	 * UnSpar client.
	 *
	 * @var Client
	 */
	private Client $client;

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Site record.
	 *
	 * @var SiteRecord
	 */
	private SiteRecord $record;

	/**
	 * Pending approvals.
	 *
	 * @var PendingApprovals
	 */
	private PendingApprovals $pending;

	/**
	 * Create the service.
	 *
	 * @param Client|null           $client  UnSpar client.
	 * @param Policy|null           $policy  Permission policy.
	 * @param SiteRecord|null       $record  Site record.
	 * @param PendingApprovals|null $pending Pending approvals.
	 */
	public function __construct( ?Client $client = null, ?Policy $policy = null, ?SiteRecord $record = null, ?PendingApprovals $pending = null ) {
		$this->client  = $client ?? new Client();
		$this->policy  = $policy ?? new Policy();
		$this->record  = $record ?? new SiteRecord();
		$this->pending = $pending ?? new PendingApprovals();
	}

	/**
	 * The stored connection.
	 *
	 * @return Connection
	 */
	public function connection(): Connection {
		return $this->client->connection;
	}

	/**
	 * Where UnSpar is.
	 *
	 * @return Address
	 */
	public function address(): Address {
		return $this->client->address;
	}

	/**
	 * Whether the one-click connection needs HTTPS this site lacks: the
	 * admin is plain `http` and the plugin talks to the production UnSpar.
	 *
	 * @return bool
	 */
	public function https_missing(): bool {
		return ! OAuthFlow::accepts_redirect( $this->client->address );
	}

	/**
	 * Whether the one-click connection cannot work because the site and its
	 * admin are on different hosts. UnSpar binds an approval to the host of
	 * the redirect address (the admin, from WordPress's `siteurl`) and
	 * refuses to register any other site address, while the plugin
	 * registers the site address (`home`). The hosts are compared as UnSpar
	 * compares them (`Address::authority()`), so another scheme on the same
	 * host is no mismatch. Reads the site's own settings only; contacts
	 * nobody.
	 *
	 * @return array{site:string,admin:string}|null The two hosts when they differ, null otherwise.
	 */
	public function address_mismatch(): ?array {
		$site  = Address::authority( home_url() );
		$admin = Address::authority( OAuthFlow::redirect_uri() );

		if ( $site === $admin ) {
			return null;
		}

		return array(
			'site'  => $site,
			'admin' => $admin,
		);
	}

	/**
	 * What the card and the refusal say when the site and its admin are on
	 * different hosts: only a team API key works there. It never tells the
	 * person to change WordPress's addresses, which can take a site down.
	 *
	 * @param array{site:string,admin:string} $mismatch The two hosts.
	 * @return string
	 */
	public static function address_sentence( array $mismatch ): string {
		return sprintf(
			/* translators: 1: Host of the site address, such as "www.example.com", 2: Host of the WordPress admin, such as "admin.example.com". */
			__( 'The one-click connection needs the site and its admin on one address. This site is at %1$s, but its admin is at %2$s. Paste a team API key instead.', 'sitechorus' ),
			$mismatch['site'],
			$mismatch['admin']
		);
	}

	/**
	 * Start connecting by OAuth: read the metadata, register the site once,
	 * remember the approval under a new `state` and answer UnSpar's
	 * authorization address. Each call issues a new state. A site without
	 * HTTPS, or whose site and admin are on different hosts, is refused
	 * before any call to UnSpar.
	 *
	 * @param Actor $actor  Who connects.
	 * @param mixed $back  Where to come back to (`ReturnAddress`).
	 * @return array{authorization_url:string}
	 * @throws ServiceError When the site lacks HTTPS, its site and admin are on different hosts, UnSpar did not answer or refused.
	 */
	public function connect( Actor $actor, mixed $back ): array {
		$this->policy->require_manage_sources( $actor );

		$stored = ReturnAddress::check( $back );

		if ( $this->https_missing() ) {
			$refusal = ServiceError::refused( 'sitechorus_unspar_https_required', __( 'The one-click connection needs HTTPS. Paste a team API key instead.', 'sitechorus' ) );
			throw $refusal;
		}

		$mismatch = $this->address_mismatch();

		if ( null !== $mismatch ) {
			$refusal = ServiceError::refused( 'sitechorus_unspar_address_mismatch', self::address_sentence( $mismatch ), $mismatch );
			throw $refusal;
		}

		$flow = new OAuthFlow( $this->client );

		try {
			$client   = $flow->client_id();
			$state    = PendingApprovals::new_state();
			$verifier = PendingApprovals::new_verifier();
			$url      = $flow->authorization_url( $client['client_id'], $client['redirect_uri'], $state, $verifier, get_user_locale( $actor->user_id ) );
		} catch ( SourceFailure $failure ) {
			$failure = self::service_error( $failure );
			throw $failure;
		}

		$this->pending->store(
			$state,
			array(
				'verifier'     => $verifier,
				'user_id'      => $actor->user_id,
				'return'       => $stored,
				'client_id'    => $client['client_id'],
				'redirect_uri' => $client['redirect_uri'],
				'created_at'   => time(),
			)
		);

		return array( 'authorization_url' => $url );
	}

	/**
	 * Finish an approval that came back to the callback screen. Nothing is
	 * exchanged unless the `state` is this person's, unused and fresh and
	 * `iss` is UnSpar's issuer. On success the site is registered,
	 * `whoami` and the site record are read, and the connection is stored.
	 *
	 * @param Actor                $actor  Who came back.
	 * @param array<string,string> $params `code`, `state`, `iss`, `error`.
	 * @return Outcome
	 */
	public function finish( Actor $actor, array $params ): array {
		$code  = $params['code'] ?? '';
		$state = $params['state'] ?? '';
		$iss   = $params['iss'] ?? '';
		$error = $params['error'] ?? '';

		if ( '' === $code && '' === $error && '' === $state ) {
			return self::outcome( self::OUTCOME_NOTHING, '' );
		}

		$pending = $this->pending->take( $state, $actor->user_id );
		$expired = self::outcome( self::OUTCOME_EXPIRED, __( 'This approval has expired. Connect again from here.', 'sitechorus' ) );

		if ( null === $pending || ! $actor->can( Capabilities::MANAGE ) ) {
			return $expired;
		}

		$flow = new OAuthFlow( $this->client );

		try {
			$metadata = $flow->metadata();
		} catch ( SourceFailure $failure ) {
			return self::outcome( self::OUTCOME_FAILED, $failure->getMessage() );
		}

		// RFC 9207: the answer must come from the issuer the approval was started with.
		if ( ( '' !== $iss || $metadata['iss_supported'] ) && ! hash_equals( $metadata['issuer'], $iss ) ) {
			return $expired;
		}

		if ( '' !== $error ) {
			return 'access_denied' === $error
				? self::outcome( self::OUTCOME_CANCELLED, __( 'You cancelled in UnSpar. Nothing was connected.', 'sitechorus' ), $pending['return'] )
				: self::outcome( self::OUTCOME_FAILED, __( 'UnSpar did not connect the site. Connect again from here.', 'sitechorus' ) );
		}

		if ( '' === $code ) {
			return $expired;
		}

		try {
			$pair  = $flow->exchange( $code, $pending['verifier'], $pending['client_id'], $pending['redirect_uri'] );
			$facts = $this->register_and_read( $pair['access_token'], Connection::KIND_OAUTH );
		} catch ( SourceFailure $failure ) {
			return 'sitechorus_unspar_approval_other_site' === $failure->error_code
				? self::outcome( self::OUTCOME_CONFLICT, $failure->getMessage() )
				: self::outcome( self::OUTCOME_FAILED, $failure->getMessage() );
		}

		$box = $this->client->box();

		$this->client->connection->store(
			array(
				'kind'              => Connection::KIND_OAUTH,
				'access_token'      => $box->seal( $pair['access_token'] ),
				'refresh_token'     => $box->seal( $pair['refresh_token'] ),
				'access_expires_at' => time() + $pair['expires_in'],
				'api_key'           => '',
				'connected_site_id' => $facts['site_id'],
				'site_url'          => untrailingslashit( home_url() ),
				'user_id'           => $actor->user_id,
				'connected_at'      => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'approved_at'       => $facts['approved_at'],
				'expires_at'        => $facts['expires_at'],
				'record'            => $facts['record'],
			),
			$facts['facts']
		);

		ConnectionActivity::connected( $actor, Connection::KIND_OAUTH, $facts['facts']['team'] );

		$resume  = time() - $pending['created_at'] <= PendingApprovals::LIFETIME;
		$credits = $facts['facts']['credits'];

		return array(
			'outcome' => self::OUTCOME_CONNECTED,
			'message' => self::connected_sentence( $facts['facts']['team'], $credits ),
			'return'  => $pending['return'],
			'resume'  => $resume,
			'team'    => $facts['facts']['team'],
			'credits' => $credits,
		);
	}

	/**
	 * Connect with a team API key: read `whoami` with it, check that it may
	 * register sites, register the site and store the sealed key. A key
	 * replaces an OAuth connection (UnSpar ends that one too). A dry run
	 * contacts nobody.
	 *
	 * @param Actor  $actor   Who connects.
	 * @param string $key     Team API key.
	 * @param bool   $dry_run Only report.
	 * @throws ServiceError When the key is refused or UnSpar did not answer.
	 */
	public function connect_with_key( Actor $actor, string $key, bool $dry_run ): void {
		$this->policy->require_manage_sources( $actor );

		$key = trim( $key );

		if ( '' === $key || strlen( $key ) > 512 || 1 === preg_match( '/\s/', $key ) ) {
			$failure = self::service_error( self::key_invalid() );
			throw $failure;
		}

		if ( $dry_run ) {
			return;
		}

		try {
			$facts = $this->register_and_read( $key, Connection::KIND_KEY );
		} catch ( SourceFailure $failure ) {
			$failure = self::service_error( $failure );
			throw $failure;
		}

		$this->client->connection->store(
			array(
				'kind'              => Connection::KIND_KEY,
				'access_token'      => '',
				'refresh_token'     => '',
				'access_expires_at' => 0,
				'api_key'           => $this->client->box()->seal( $key ),
				'connected_site_id' => $facts['site_id'],
				'site_url'          => untrailingslashit( home_url() ),
				'user_id'           => $actor->user_id,
				'connected_at'      => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'approved_at'       => null,
				'expires_at'        => null,
				'record'            => $facts['record'],
			),
			$facts['facts']
		);

		ConnectionActivity::connected( $actor, Connection::KIND_KEY, $facts['facts']['team'] );
	}

	/**
	 * Disconnect. UnSpar is asked to end the site's connection first: with
	 * OAuth that ends its tokens, with a key it only removes the site, and
	 * the key itself stays valid (it may be used elsewhere). When UnSpar
	 * cannot be reached the connection is still forgotten here, and the
	 * answer says so. A copied site never calls
	 * UnSpar with the original's connection; it only forgets it, and so
	 * does a connection that already ended. The answer names what happens
	 * (`outcome`, one of `DISCONNECT_*`), for a dry run as it would be, and
	 * for a copy the address the connection belongs to (`site`).
	 *
	 * @param Actor $actor   Who disconnects.
	 * @param bool  $dry_run Only report.
	 * @return array{changed:bool,note:string|null,outcome:string,site:string|null}
	 */
	public function disconnect( Actor $actor, bool $dry_run ): array {
		$this->policy->require_manage_sources( $actor );

		$connection = $this->client->connection->connection();
		$ended      = $this->client->connection->ended();
		$known      = null !== $connection || null !== $ended || null !== $this->client->connection->facts();
		$here       = null !== $connection && Connection::belongs_here( $connection );
		$outcome    = self::disconnect_outcome( $connection['kind'] ?? null, $here, $ended );
		$answer     = array(
			'changed' => $known,
			'note'    => null,
			'outcome' => $known ? $outcome : self::DISCONNECT_NOTHING,
			'site'    => null !== $connection && ! $here ? UnSparSource::readable_site( $connection['site_url'] ) : null,
		);

		if ( $dry_run || ! $known ) {
			return $answer;
		}

		$note = null;

		if ( null !== $connection && $here ) {
			// Runs in progress stop first, while UnSpar can still be asked to cancel and to hand over what it finished.
			( new Runner() )->stop_source_runs( UnSparSource::ID );

			try {
				$this->client->api( 'DELETE', '/connected-sites/' . rawurlencode( $connection['connected_site_id'] ), null, wp_generate_uuid4() );
			} catch ( SourceFailure $failure ) {
				if ( 'sitechorus_source_unavailable' === $failure->error_code ) {
					// It had already ended, in UnSpar or because the site can no longer read it: UnSpar ended nothing now.
					$outcome = Connection::ENDED_SECRETS === ( $failure->details['why'] ?? null ) ? self::DISCONNECT_UNREADABLE : self::DISCONNECT_ENDED;
				} else {
					$outcome = self::DISCONNECT_NO_ANSWER;
					$note    = Connection::KIND_KEY === $connection['kind']
						? __( 'UnSpar did not answer, so the key is only forgotten here. Remove the site on UnSpar\'s Connected sites page.', 'sitechorus' )
						: __( 'UnSpar did not answer, so the connection is only removed here. It ends in UnSpar after 30 days without use, or remove it on UnSpar\'s Connected sites page.', 'sitechorus' );
				}
			}
		}

		$this->client->connection->forget();

		if ( null !== $connection ) {
			ConnectionActivity::disconnected( $actor, $connection['kind'], null !== $note );
		}

		return array(
			'changed' => true,
			'note'    => $note,
			'outcome' => $outcome,
			'site'    => $answer['site'],
		);
	}

	/**
	 * What disconnecting a stored connection does, before UnSpar is asked.
	 *
	 * @param string|null $kind  Kind of the stored connection (`oauth` or `key`), null when there is none.
	 * @param bool        $here  Whether it was made for this site's address.
	 * @param array|null  $ended How an earlier connection ended, null when it did not.
	 * @phpstan-param array{why:string,kind:string,at:string}|null $ended
	 * @return string One of `DISCONNECT_OAUTH`, `DISCONNECT_KEY`, `DISCONNECT_OTHER_SITE`, `DISCONNECT_ENDED` and `DISCONNECT_UNREADABLE`.
	 */
	private static function disconnect_outcome( ?string $kind, bool $here, ?array $ended ): string {
		if ( null === $kind ) {
			return null !== $ended && Connection::ENDED_SECRETS === $ended['why'] ? self::DISCONNECT_UNREADABLE : self::DISCONNECT_ENDED;
		}

		if ( ! $here ) {
			return self::DISCONNECT_OTHER_SITE;
		}

		return Connection::KIND_KEY === $kind ? self::DISCONNECT_KEY : self::DISCONNECT_OAUTH;
	}

	/**
	 * The real check: register the site again when its record changed (a
	 * language was added, renamed or removed), then read `whoami` and the
	 * site record and store the facts.
	 *
	 * @throws SourceFailure When there is no usable connection, it ended, or UnSpar did not answer.
	 */
	public function check(): void {
		$connection = $this->client->usable();
		$payload    = $this->record->payload();
		$record     = SiteRecord::fingerprint( $payload );
		$site_id    = $connection['connected_site_id'];

		if ( $record !== $connection['record'] ) {
			$registered = $this->client->api( 'POST', '/connected-sites', $payload, wp_generate_uuid4() );

			if ( 200 !== $registered['status'] && 201 !== $registered['status'] ) {
				$failure = Client::refused( $registered );
				throw $failure;
			}

			$site_id = self::site_id( $registered ) ?? $site_id;
			$this->client->connection->update(
				array(
					'record'            => $record,
					'connected_site_id' => $site_id,
				)
			);
		}

		$whoami = $this->client->api( 'GET', '/whoami' );

		if ( 200 !== $whoami['status'] ) {
			$failure = Client::refused( $whoami );
			throw $failure;
		}

		$site = $this->client->api( 'GET', '/connected-sites/' . rawurlencode( $site_id ) );

		if ( 404 === $site['status'] ) {
			// The site was disconnected in UnSpar.
			$failure = $this->client->end_connection( Connection::ENDED_REVOKED );
			throw $failure;
		}

		if ( 200 !== $site['status'] ) {
			$failure = Client::refused( $site );
			throw $failure;
		}

		$facts = self::facts( $whoami, $site );
		$block = self::connection_block( $whoami );

		$this->client->connection->store_facts( $facts );

		if ( null !== $block ) {
			$this->client->connection->update( $block );
		}
	}

	/**
	 * `GET /sources/unspar/balance`: the team's credits and free words,
	 * read from `whoami` (which has its own rate bucket at UnSpar) and
	 * stored as the account facts. At most one UnSpar read every two
	 * seconds per site; within that time the last answer is returned. Only
	 * the Translate dialog calls it, while it waits for a purchase in the
	 * other tab, and the purchase tab's return screen once.
	 *
	 * @param Actor $actor Who asks.
	 * @return array{credits:int|null,allowance_words:array{left:int,total:int}|null,allowance_state:string|null,checked_at:string}
	 * @throws ServiceError When UnSpar is not connected, did not answer or asked to slow down.
	 */
	public function balance( Actor $actor ): array {
		$this->policy->require_run_translations( $actor );

		$cached = get_transient( self::BALANCE_TRANSIENT );

		if ( is_array( $cached ) && is_string( $cached['checked_at'] ?? null ) ) {
			$words = is_array( $cached['allowance_words'] ?? null ) ? $cached['allowance_words'] : array();

			return array(
				'credits'         => is_int( $cached['credits'] ?? null ) ? $cached['credits'] : null,
				'allowance_words' => is_int( $words['left'] ?? null ) && is_int( $words['total'] ?? null ) ? array(
					'left'  => $words['left'],
					'total' => $words['total'],
				) : null,
				'allowance_state' => Connection::allowance_state( $cached['allowance_state'] ?? null ),
				'checked_at'      => $cached['checked_at'],
			);
		}

		try {
			$whoami = $this->client->api( 'GET', '/whoami' );

			if ( 200 !== $whoami['status'] ) {
				$failure = Client::refused( $whoami );
				throw $failure;
			}
		} catch ( SourceFailure $failure ) {
			$failure = self::service_error( $failure );
			throw $failure;
		}

		$team      = is_array( $whoami['data']['data']['team'] ?? null ) ? $whoami['data']['data']['team'] : array();
		$credits   = is_int( $team['credits']['balance'] ?? null ) ? $team['credits']['balance'] : null;
		$allowance = is_array( $team['translation_allowance'] ?? null ) ? $team['translation_allowance'] : null;
		$left      = is_int( $allowance['words_left'] ?? null ) ? $allowance['words_left'] : null;
		$total     = is_int( $allowance['words_total'] ?? null ) ? $allowance['words_total'] : null;
		$state     = null === $allowance ? null : Connection::allowance_state( $allowance['state'] ?? null );
		$now       = gmdate( 'Y-m-d\TH:i:s\Z' );
		$facts     = $this->client->connection->facts();

		if ( null !== $facts ) {
			$this->client->connection->store_facts(
				array(
					'credits'         => $credits,
					'allowance_left'  => $left,
					'allowance_total' => $total,
					'allowance_state' => $state,
					'checked_at'      => $now,
				) + $facts
			);
		}

		$answer = array(
			'credits'         => $credits,
			'allowance_words' => null === $left ? null : array(
				'left'  => $left,
				'total' => (int) $total,
			),
			'allowance_state' => $state,
			'checked_at'      => $now,
		);

		set_transient( self::BALANCE_TRANSIENT, $answer, self::BALANCE_SECONDS );

		return $answer;
	}

	/**
	 * Note that a person's Translate dialog waits for a purchase in another
	 * tab (it just read the balance for it).
	 *
	 * @param int $user_id Who waits.
	 */
	public static function note_purchase_wait( int $user_id ): void {
		if ( $user_id > 0 ) {
			set_transient( self::PURCHASE_WAIT_PREFIX . $user_id, time(), self::PURCHASE_WAIT_SECONDS );
		}
	}

	/**
	 * Whether a person's Translate dialog waited for a purchase in the
	 * last minutes.
	 *
	 * @param int $user_id Who returns from the purchase.
	 * @return bool
	 */
	public static function purchase_waits( int $user_id ): bool {
		return $user_id > 0 && false !== get_transient( self::PURCHASE_WAIT_PREFIX . $user_id );
	}

	/**
	 * The real check, with its failure returned instead of thrown.
	 *
	 * @return SourceFailure|null
	 */
	public function try_check(): ?SourceFailure {
		try {
			$this->check();
		} catch ( SourceFailure $failure ) {
			return $failure;
		}

		return null;
	}

	/**
	 * The source test: the real check, or the refusal when UnSpar did not
	 * answer. A connection that is not there or ended is reported by the
	 * readiness, not refused.
	 *
	 * @throws ServiceError When UnSpar did not answer, asked to slow down or refused.
	 */
	public function verify(): void {
		$failure = $this->try_check();

		if ( null !== $failure && 'sitechorus_source_unavailable' !== $failure->error_code ) {
			$failure = self::service_error( $failure );
			throw $failure;
		}
	}

	/**
	 * "Connected to UnSpar (Birkenhof). 25 credits." The team's name stands
	 * in parentheses, never next to the word "team", as UnSpar names
	 * personal teams "Lena's Team".
	 *
	 * @param string   $team    Team name.
	 * @param int|null $credits Credits, null when unknown or not to be named.
	 * @return string
	 */
	public static function connected_sentence( string $team, ?int $credits ): string {
		/* translators: %s: UnSpar team name. */
		$sentence = sprintf( __( 'Connected to UnSpar (%s).', 'sitechorus' ), $team );

		if ( null !== $credits ) {
			/* translators: %s: Number of credits. */
			$sentence .= ' ' . sprintf( _n( '%s credit.', '%s credits.', $credits, 'sitechorus' ), number_format_i18n( $credits ) );
		}

		return $sentence;
	}

	/**
	 * The service error of a source failure, keeping its code and sentence.
	 *
	 * @param SourceFailure $failure Failure.
	 * @return ServiceError
	 */
	public static function service_error( SourceFailure $failure ): ServiceError {
		$details = array( 'source' => UnSparSource::ID ) + $failure->details;

		return 'sitechorus_unspar_key_invalid' === $failure->error_code
			? ServiceError::invalid( $failure->error_code, $failure->getMessage(), $details )
			: ServiceError::refused( $failure->error_code, $failure->getMessage(), $details );
	}

	/**
	 * Register the site with a fresh credential and read `whoami` and the
	 * site record. Nothing is stored here.
	 *
	 * @param string $credential Access token or API key.
	 * @param string $kind       `oauth` or `key`.
	 * @return array{site_id:string,record:string,approved_at:string|null,expires_at:string|null,facts:array{team:string,credits:int|null,allowance_left:int|null,allowance_total:int|null,allowance_state:string|null,usage_words:int|null,usage_credits:int|null,checked_at:string}}
	 * @throws SourceFailure When UnSpar refused or did not answer.
	 */
	private function register_and_read( string $credential, string $kind ): array {
		$whoami = array(
			'status'  => 0,
			'data'    => array(),
			'headers' => array(),
		);

		if ( Connection::KIND_KEY === $kind ) {
			$whoami = $this->client->call_with( 'GET', '/whoami', $credential );

			if ( in_array( $whoami['status'], array( 401, 403 ), true ) || ( 200 === $whoami['status'] && ! self::may_register_sites( $whoami ) ) ) {
				$failure = self::key_invalid();
				throw $failure;
			}

			if ( 200 !== $whoami['status'] ) {
				$failure = Client::refused( $whoami );
				throw $failure;
			}
		}

		$payload    = $this->record->payload();
		$registered = $this->client->call_with( 'POST', '/connected-sites', $credential, $payload, wp_generate_uuid4() );

		if ( 409 === $registered['status'] && Connection::KIND_OAUTH === $kind ) {
			$failure = SourceFailure::not_charged( 'sitechorus_unspar_approval_other_site', __( 'This UnSpar approval belongs to another site. Connect again from here.', 'sitechorus' ) );
			throw $failure;
		}

		if ( Connection::KIND_KEY === $kind && in_array( $registered['status'], array( 401, 403 ), true ) ) {
			$failure = self::key_invalid();
			throw $failure;
		}

		$site_id = self::site_id( $registered );

		if ( ( 200 !== $registered['status'] && 201 !== $registered['status'] ) || null === $site_id ) {
			$failure = Client::refused( $registered );
			throw $failure;
		}

		if ( Connection::KIND_OAUTH === $kind ) {
			$whoami = $this->client->call_with( 'GET', '/whoami', $credential );

			if ( 200 !== $whoami['status'] ) {
				$failure = Client::refused( $whoami );
				throw $failure;
			}
		}

		$site = $this->client->call_with( 'GET', '/connected-sites/' . rawurlencode( $site_id ), $credential );

		if ( 200 !== $site['status'] ) {
			$failure = Client::refused( $site );
			throw $failure;
		}

		$block = Connection::KIND_OAUTH === $kind ? self::connection_block( $whoami ) : null;

		return array(
			'site_id'     => $site_id,
			'record'      => SiteRecord::fingerprint( $payload ),
			'approved_at' => $block['approved_at'] ?? null,
			'expires_at'  => $block['expires_at'] ?? null,
			'facts'       => self::facts( $whoami, $site ),
		);
	}

	/**
	 * Whether a key's `whoami` says it may register sites.
	 *
	 * @param array{status:int,data:array<string,mixed>,headers:array<string,string>} $whoami Answer.
	 * @return bool
	 */
	private static function may_register_sites( array $whoami ): bool {
		$capabilities = $whoami['data']['data']['capabilities'] ?? null;

		foreach ( is_array( $capabilities ) ? $capabilities : array() as $capability ) {
			if ( is_array( $capability ) && 'connected_sites' === ( $capability['id'] ?? null ) && true === ( $capability['write'] ?? null ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The connected site's ID in a registration answer.
	 *
	 * @param array{status:int,data:array<string,mixed>,headers:array<string,string>} $response Answer.
	 * @return string|null
	 */
	private static function site_id( array $response ): ?string {
		$id = $response['data']['data']['id'] ?? null;

		return is_string( $id ) && '' !== $id ? $id : null;
	}

	/**
	 * The account facts of `whoami` and the site record.
	 *
	 * @param array{status:int,data:array<string,mixed>,headers:array<string,string>} $whoami `whoami`.
	 * @param array{status:int,data:array<string,mixed>,headers:array<string,string>} $site   Site record.
	 * @return array{team:string,credits:int|null,allowance_left:int|null,allowance_total:int|null,allowance_state:string|null,usage_words:int|null,usage_credits:int|null,checked_at:string}
	 */
	private static function facts( array $whoami, array $site ): array {
		$team      = is_array( $whoami['data']['data']['team'] ?? null ) ? $whoami['data']['data']['team'] : array();
		$credits   = is_array( $team['credits'] ?? null ) ? $team['credits'] : array();
		$allowance = is_array( $team['translation_allowance'] ?? null ) ? $team['translation_allowance'] : null;
		$usage     = $site['data']['data']['usage_this_month'] ?? null;
		$int       = static fn ( mixed $value ): ?int => is_int( $value ) ? $value : null;

		return array(
			'team'            => is_string( $team['name'] ?? null ) ? sanitize_text_field( $team['name'] ) : '',
			'credits'         => $int( $credits['balance'] ?? null ),
			'allowance_left'  => null === $allowance ? null : $int( $allowance['words_left'] ?? null ),
			'allowance_total' => null === $allowance ? null : $int( $allowance['words_total'] ?? null ),
			'allowance_state' => null === $allowance ? null : Connection::allowance_state( $allowance['state'] ?? null ),
			'usage_words'     => is_array( $usage ) ? $int( $usage['words_translated'] ?? null ) : null,
			'usage_credits'   => is_array( $usage ) ? $int( $usage['credits_charged'] ?? null ) : null,
			'checked_at'      => gmdate( 'Y-m-d\TH:i:s\Z' ),
		);
	}

	/**
	 * `approved_at` and `expires_at` of `whoami`'s `connection` block, null
	 * for a key. The block names no UnSpar account, and none is kept.
	 *
	 * @param array{status:int,data:array<string,mixed>,headers:array<string,string>} $whoami `whoami`.
	 * @return array{approved_at:string|null,expires_at:string|null}|null
	 */
	private static function connection_block( array $whoami ): ?array {
		$block = $whoami['data']['data']['connection'] ?? null;

		if ( ! is_array( $block ) ) {
			return null;
		}

		return array(
			'approved_at' => is_string( $block['approved_at'] ?? null ) ? $block['approved_at'] : null,
			'expires_at'  => is_string( $block['expires_at'] ?? null ) ? $block['expires_at'] : null,
		);
	}

	/**
	 * The refusal of a key.
	 *
	 * @return SourceFailure
	 */
	private static function key_invalid(): SourceFailure {
		return SourceFailure::not_charged( 'sitechorus_unspar_key_invalid', __( 'UnSpar did not accept this key. Create a key with the "Translations (SiteChorus)" preset in UnSpar and paste it here.', 'sitechorus' ) );
	}

	/**
	 * An outcome without a connection.
	 *
	 * @param string                   $outcome Outcome.
	 * @param string                   $message Sentence.
	 * @param array<string,mixed>|null $back    Where to go back to.
	 * @return Outcome
	 */
	private static function outcome( string $outcome, string $message, ?array $back = null ): array {
		return array(
			'outcome' => $outcome,
			'message' => $message,
			'return'  => $back,
			'resume'  => false,
			'team'    => '',
			'credits' => null,
		);
	}
}
