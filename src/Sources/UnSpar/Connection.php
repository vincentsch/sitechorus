<?php
/**
 * The stored UnSpar connection.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources\UnSpar;

/**
 * Everything SiteChorus keeps about UnSpar, in the option
 * `sitechorus_unspar` (never autoloaded):
 *
 * - `metadata`: UnSpar's issuer and endpoints from its authorization
 *   server metadata, with the base they came from and when they were read;
 * - `client`: the OAuth client this site registered, with the redirect
 *   address it was registered with;
 * - `connection`: `kind` (`oauth` or `key`), the sealed access token,
 *   refresh token and the access token's expiry, or the sealed API key;
 *   the `connected_site_id`; the site address the connection was made for;
 *   the WordPress user who connected it and when; `approved_at` and
 *   `expires_at` from `whoami`; and the fingerprint of the site record last
 *   registered;
 * - `facts`: the team's name, credits, free words and this month's usage
 *   from the last read, and when it was read;
 * - `ended`: why the connection ended (`expired`, `revoked`,
 *   `secrets_unreadable`), with its kind and when, so the card can say so;
 * - `rates`: the rate UnSpar last reported per quality (credits per so many
 *   words), which approximates prices where no request is allowed;
 * - `purchase`: the purchase address the last estimate with missing
 *   credits reported, the next step of a run that ran out of credits.
 *
 * Secrets are sealed with `Security\SecretBox` before they get here; this
 * class never opens them.
 *
 * @phpstan-type Metadata array{base:string,issuer:string,authorization_endpoint:string,token_endpoint:string,registration_endpoint:string,iss_supported:bool,read_at:int}
 * @phpstan-type ClientRecord array{base:string,client_id:string,redirect_uri:string}
 * @phpstan-type Stored array{kind:string,access_token:string,refresh_token:string,access_expires_at:int,api_key:string,connected_site_id:string,site_url:string,user_id:int,connected_at:string,approved_at:string|null,expires_at:string|null,record:string}
 * @phpstan-type Facts array{team:string,credits:int|null,allowance_left:int|null,allowance_total:int|null,allowance_state:string|null,usage_words:int|null,usage_credits:int|null,checked_at:string}
 * @phpstan-type Ended array{why:string,kind:string,at:string}
 */
final class Connection {

	public const OPTION = 'sitechorus_unspar';

	public const KIND_OAUTH = 'oauth';
	public const KIND_KEY   = 'key';

	public const ENDED_EXPIRED = 'expired';
	public const ENDED_REVOKED = 'revoked';
	public const ENDED_SECRETS = 'secrets_unreadable';

	/**
	 * The states of the free start UnSpar reports in `whoami`
	 * (`team.translation_allowance.state`): granted, held by its sign-up
	 * check, or none.
	 */
	public const ALLOWANCE_GRANTED      = 'granted';
	public const ALLOWANCE_UNDER_REVIEW = 'under_review';
	public const ALLOWANCE_NONE         = 'none';
	public const ALLOWANCE_STATES       = array( self::ALLOWANCE_GRANTED, self::ALLOWANCE_UNDER_REVIEW, self::ALLOWANCE_NONE );

	/**
	 * How long the metadata is used before it is read again.
	 */
	public const METADATA_LIFETIME = DAY_IN_SECONDS;

	/**
	 * Where UnSpar is.
	 *
	 * @var Address
	 */
	private Address $address;

	/**
	 * Create the store.
	 *
	 * @param Address|null $address UnSpar's address.
	 */
	public function __construct( ?Address $address = null ) {
		$this->address = $address ?? new Address();
	}

	/**
	 * The stored metadata of this UnSpar, while it is fresh.
	 *
	 * @return Metadata|null
	 */
	public function metadata(): ?array {
		$metadata = $this->raw()['metadata'] ?? null;

		if ( ! is_array( $metadata ) || ( $metadata['base'] ?? null ) !== $this->address->base || ! is_int( $metadata['read_at'] ?? null ) || time() - $metadata['read_at'] > self::METADATA_LIFETIME ) {
			return null;
		}

		foreach ( array( 'issuer', 'authorization_endpoint', 'token_endpoint', 'registration_endpoint' ) as $field ) {
			if ( ! is_string( $metadata[ $field ] ?? null ) || '' === $metadata[ $field ] ) {
				return null;
			}
		}

		return array(
			'base'                   => $this->address->base,
			'issuer'                 => (string) $metadata['issuer'],
			'authorization_endpoint' => (string) $metadata['authorization_endpoint'],
			'token_endpoint'         => (string) $metadata['token_endpoint'],
			'registration_endpoint'  => (string) $metadata['registration_endpoint'],
			'iss_supported'          => true === ( $metadata['iss_supported'] ?? false ),
			'read_at'                => $metadata['read_at'],
		);
	}

	/**
	 * Store the metadata just read.
	 *
	 * @param array{issuer:string,authorization_endpoint:string,token_endpoint:string,registration_endpoint:string,iss_supported:bool} $metadata Metadata.
	 */
	public function store_metadata( array $metadata ): void {
		$this->change(
			array(
				'metadata' => array(
					'base'    => $this->address->base,
					'read_at' => time(),
				) + $metadata,
			)
		);
	}

	/**
	 * The OAuth client registered with this UnSpar.
	 *
	 * @return ClientRecord|null
	 */
	public function client(): ?array {
		$client = $this->raw()['client'] ?? null;

		if ( ! is_array( $client ) || ( $client['base'] ?? null ) !== $this->address->base || ! is_string( $client['client_id'] ?? null ) || '' === $client['client_id'] || ! is_string( $client['redirect_uri'] ?? null ) ) {
			return null;
		}

		return array(
			'base'         => $this->address->base,
			'client_id'    => $client['client_id'],
			'redirect_uri' => $client['redirect_uri'],
		);
	}

	/**
	 * Store the registered client.
	 *
	 * @param string $client_id    Client ID.
	 * @param string $redirect_uri Redirect address it was registered with.
	 */
	public function store_client( string $client_id, string $redirect_uri ): void {
		$this->change(
			array(
				'client' => array(
					'base'         => $this->address->base,
					'client_id'    => $client_id,
					'redirect_uri' => $redirect_uri,
				),
			)
		);
	}

	/**
	 * Forget the registered client, so the next connect registers again.
	 */
	public function forget_client(): void {
		$this->change( array( 'client' => null ) );
	}

	/**
	 * The stored connection, null when there is none.
	 *
	 * @param bool $fresh Read it from the database, past every cache (after taking the refresh lock).
	 * @return Stored|null
	 */
	public function connection( bool $fresh = false ): ?array {
		$connection = $this->raw( $fresh )['connection'] ?? null;

		if ( ! is_array( $connection ) || ! in_array( $connection['kind'] ?? null, array( self::KIND_OAUTH, self::KIND_KEY ), true ) ) {
			return null;
		}

		$string = static fn ( string $name ): string => is_string( $connection[ $name ] ?? null ) ? $connection[ $name ] : '';

		return array(
			'kind'              => (string) $connection['kind'],
			'access_token'      => $string( 'access_token' ),
			'refresh_token'     => $string( 'refresh_token' ),
			'access_expires_at' => is_int( $connection['access_expires_at'] ?? null ) ? $connection['access_expires_at'] : 0,
			'api_key'           => $string( 'api_key' ),
			'connected_site_id' => $string( 'connected_site_id' ),
			'site_url'          => $string( 'site_url' ),
			'user_id'           => is_int( $connection['user_id'] ?? null ) ? $connection['user_id'] : 0,
			'connected_at'      => $string( 'connected_at' ),
			'approved_at'       => is_string( $connection['approved_at'] ?? null ) ? $connection['approved_at'] : null,
			'expires_at'        => is_string( $connection['expires_at'] ?? null ) ? $connection['expires_at'] : null,
			'record'            => $string( 'record' ),
		);
	}

	/**
	 * The last account facts, null before the first read.
	 *
	 * @return Facts|null
	 */
	public function facts(): ?array {
		$facts = $this->raw()['facts'] ?? null;

		if ( ! is_array( $facts ) || ! is_string( $facts['team'] ?? null ) ) {
			return null;
		}

		$int = static fn ( string $name ): ?int => is_int( $facts[ $name ] ?? null ) ? $facts[ $name ] : null;

		return array(
			'team'            => $facts['team'],
			'credits'         => $int( 'credits' ),
			'allowance_left'  => $int( 'allowance_left' ),
			'allowance_total' => $int( 'allowance_total' ),
			'allowance_state' => self::allowance_state( $facts['allowance_state'] ?? null ),
			'usage_words'     => $int( 'usage_words' ),
			'usage_credits'   => $int( 'usage_credits' ),
			'checked_at'      => is_string( $facts['checked_at'] ?? null ) ? $facts['checked_at'] : '',
		);
	}

	/**
	 * The state of the free start as UnSpar reports it in `whoami`
	 * (`team.translation_allowance.state`): `granted`, `under_review` (held
	 * by UnSpar's sign-up check, no words yet) or `none`; null for any
	 * other value and for an UnSpar that does not send it, which reads as
	 * before (the words alone).
	 *
	 * @param mixed $state State as sent.
	 * @return string|null
	 */
	public static function allowance_state( mixed $state ): ?string {
		return is_string( $state ) && in_array( $state, self::ALLOWANCE_STATES, true ) ? $state : null;
	}

	/**
	 * The rate UnSpar last reported for a quality, null before the first
	 * estimate.
	 *
	 * @param string $quality `economy` or `standard`.
	 * @return array{credits:int,per_words:int}|null
	 */
	public function rate( string $quality ): ?array {
		$rate = $this->raw()['rates'][ $quality ] ?? null;

		if ( ! is_array( $rate ) || ! is_int( $rate['credits'] ?? null ) || ! is_int( $rate['per_words'] ?? null ) || $rate['per_words'] < 1 ) {
			return null;
		}

		return array(
			'credits'   => $rate['credits'],
			'per_words' => $rate['per_words'],
		);
	}

	/**
	 * Remember the rate UnSpar reported for a quality.
	 *
	 * @param string                           $quality `economy` or `standard`.
	 * @param array{credits:int,per_words:int} $rate    Rate.
	 */
	public function store_rate( string $quality, array $rate ): void {
		$rates = $this->raw( true )['rates'] ?? array();
		$rates = is_array( $rates ) ? $rates : array();

		if ( ( $rates[ $quality ] ?? null ) === $rate ) {
			return;
		}

		$rates[ $quality ] = $rate;
		$this->change( array( 'rates' => $rates ) );
	}

	/**
	 * The purchase address UnSpar last reported, null when none is stored.
	 *
	 * @return string|null
	 */
	public function purchase_url(): ?string {
		$url = $this->raw()['purchase'] ?? null;

		return is_string( $url ) && '' !== $url ? $url : null;
	}

	/**
	 * Remember the purchase address of an estimate.
	 *
	 * @param string $url Address.
	 */
	public function store_purchase_url( string $url ): void {
		if ( $this->purchase_url() !== $url ) {
			$this->change( array( 'purchase' => $url ) );
		}
	}

	/**
	 * How the connection ended, null when it did not.
	 *
	 * @return Ended|null
	 */
	public function ended(): ?array {
		$ended = $this->raw()['ended'] ?? null;

		if ( ! is_array( $ended ) || ! in_array( $ended['why'] ?? null, array( self::ENDED_EXPIRED, self::ENDED_REVOKED, self::ENDED_SECRETS ), true ) ) {
			return null;
		}

		return array(
			'why'  => (string) $ended['why'],
			'kind' => self::KIND_KEY === ( $ended['kind'] ?? null ) ? self::KIND_KEY : self::KIND_OAUTH,
			'at'   => is_string( $ended['at'] ?? null ) ? $ended['at'] : '',
		);
	}

	/**
	 * Whether the stored connection was made for this site's address.
	 * Checked before any secret is opened.
	 *
	 * @param array $connection Connection.
	 * @phpstan-param Stored $connection
	 * @return bool
	 */
	public static function belongs_here( array $connection ): bool {
		return self::site_address( $connection['site_url'] ) === self::site_address( home_url() );
	}

	/**
	 * An address as compared: lowercase scheme and host, no trailing slash.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	public static function site_address( string $url ): string {
		$url   = untrailingslashit( trim( $url ) );
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) ) {
			return $url;
		}

		return strtolower( (string) $parts['scheme'] ) . '://' . strtolower( (string) $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . ( $parts['path'] ?? '' );
	}

	/**
	 * Store a new connection with its first facts. It replaces the one
	 * before and clears how an earlier one ended.
	 *
	 * @param array $connection Connection with sealed secrets.
	 * @phpstan-param Stored $connection
	 * @param array $facts      Facts read while connecting.
	 * @phpstan-param Facts $facts
	 */
	public function store( array $connection, array $facts ): void {
		$this->change(
			array(
				'connection' => $connection,
				'facts'      => $facts,
				'ended'      => null,
			)
		);
	}

	/**
	 * Change fields of the stored connection.
	 *
	 * @param array<string,mixed> $changes Fields.
	 */
	public function update( array $changes ): void {
		$connection = $this->connection( true );

		if ( null === $connection ) {
			return;
		}

		$this->change( array( 'connection' => array_merge( $connection, $changes ) ) );
	}

	/**
	 * Store the facts of a fresh read.
	 *
	 * @param array $facts Facts.
	 * @phpstan-param Facts $facts
	 */
	public function store_facts( array $facts ): void {
		$this->change( array( 'facts' => $facts ) );
	}

	/**
	 * End the connection: the secrets are forgotten, the facts stay for the
	 * card, and the reason is kept.
	 *
	 * @param string $why `expired`, `revoked` or `secrets_unreadable`.
	 * @return bool Whether a connection ended now (false when there was none).
	 */
	public function end( string $why ): bool {
		$connection = $this->connection( true );

		if ( null === $connection ) {
			return false;
		}

		$this->change(
			array(
				'connection' => null,
				'ended'      => array(
					'why'  => $why,
					'kind' => $connection['kind'],
					'at'   => gmdate( 'Y-m-d\TH:i:s\Z' ),
				),
			)
		);

		return true;
	}

	/**
	 * Forget the connection, its facts and how an earlier one ended. The
	 * metadata and the registered client stay for the next connect.
	 */
	public function forget(): void {
		$this->change(
			array(
				'connection' => null,
				'facts'      => null,
				'ended'      => null,
				'purchase'   => null,
			)
		);
	}

	/**
	 * The stored option without secrets, for data exports and the privacy
	 * overview: which fields exist, never their sealed values.
	 *
	 * @return array<string,mixed>
	 */
	public function export(): array {
		$connection = $this->connection();

		if ( null !== $connection ) {
			foreach ( array( 'access_token', 'refresh_token', 'api_key' ) as $secret ) {
				$connection[ $secret ] = '' === $connection[ $secret ] ? '' : '(sealed)';
			}
		}

		return array(
			'connection' => $connection,
			'facts'      => $this->facts(),
			'ended'      => $this->ended(),
		);
	}

	/**
	 * Delete the option of the current site (uninstall).
	 */
	public static function delete(): void {
		delete_option( self::OPTION );
	}

	/**
	 * The stored option.
	 *
	 * @param bool $fresh Read past the object cache.
	 * @return array<string,mixed>
	 */
	private function raw( bool $fresh = false ): array {
		if ( $fresh ) {
			wp_cache_delete( self::OPTION, 'options' );
		}

		$stored = get_option( self::OPTION, array() );

		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Change fields of the option, never autoloaded.
	 *
	 * @param array<string,mixed> $changes Fields.
	 */
	private function change( array $changes ): void {
		update_option( self::OPTION, array_merge( $this->raw( true ), $changes ), false );
	}
}
