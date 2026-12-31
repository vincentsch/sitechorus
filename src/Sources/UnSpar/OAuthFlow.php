<?php
/**
 * The OAuth side of connecting UnSpar.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources\UnSpar;

use SiteChorus\Auth\Pkce;
use SiteChorus\Sources\SourceFailure;

/**
 * The client half of UnSpar's authorization server: its metadata (from
 * `/.well-known/oauth-authorization-server`, read once a day; no endpoint
 * path is ever hard-coded), registering this site once as a public client
 * (RFC 7591, scope `translations`), the authorization address with PKCE
 * S256, the code exchange and the refresh, each with the same `resource`.
 */
final class OAuthFlow {

	public const SCOPE = 'translations';

	/**
	 * The callback screen's slug.
	 */
	public const CALLBACK_PAGE = 'sitechorus-unspar-callback';

	/**
	 * The client.
	 *
	 * @var Client
	 */
	private Client $client;

	/**
	 * Create the flow.
	 *
	 * @param Client|null $client UnSpar client.
	 */
	public function __construct( ?Client $client = null ) {
		$this->client = $client ?? new Client();
	}

	/**
	 * This site's redirect address: the callback screen.
	 *
	 * @return string
	 */
	public static function redirect_uri(): string {
		return admin_url( 'admin.php?page=' . self::CALLBACK_PAGE );
	}

	/**
	 * Whether UnSpar accepts this site's redirect address: always `https`,
	 * plain `http` only against a non-production UnSpar.
	 *
	 * @param Address $address UnSpar's address.
	 * @return bool
	 */
	public static function accepts_redirect( Address $address ): bool {
		return 'https' === wp_parse_url( self::redirect_uri(), PHP_URL_SCHEME ) || ! $address->is_production();
	}

	/**
	 * UnSpar's metadata, stored for a day. Every endpoint must lie on
	 * UnSpar's own address.
	 *
	 * @return array{base:string,issuer:string,authorization_endpoint:string,token_endpoint:string,registration_endpoint:string,iss_supported:bool,read_at:int}
	 * @throws SourceFailure When UnSpar did not answer or answered without usable metadata.
	 */
	public function metadata(): array {
		$stored = $this->client->connection->metadata();

		if ( null !== $stored ) {
			return $stored;
		}

		$response = $this->client->send( 'GET', $this->client->address->url( '/.well-known/oauth-authorization-server' ) );
		$data     = $response['data'];
		$metadata = array();

		foreach ( array( 'issuer', 'authorization_endpoint', 'token_endpoint', 'registration_endpoint' ) as $field ) {
			$value = $data[ $field ] ?? null;

			if ( 200 !== $response['status'] || ! is_string( $value ) || ! $this->client->address->owns( $value ) ) {
				$failure = Client::unreachable();
				throw $failure;
			}

			$metadata[ $field ] = $value;
		}

		$read = array(
			'issuer'                 => $metadata['issuer'],
			'authorization_endpoint' => $metadata['authorization_endpoint'],
			'token_endpoint'         => $metadata['token_endpoint'],
			'registration_endpoint'  => $metadata['registration_endpoint'],
			'iss_supported'          => true === ( $data['authorization_response_iss_parameter_supported'] ?? false ),
		);
		$this->client->connection->store_metadata( $read );

		return array(
			'base'    => $this->client->address->base,
			'read_at' => time(),
		) + $read;
	}

	/**
	 * The registered client ID: the stored one when it was registered with
	 * this site's redirect address, else a new registration (also after the
	 * site moved).
	 *
	 * @return array{client_id:string,redirect_uri:string}
	 * @throws SourceFailure When the registration failed.
	 */
	public function client_id(): array {
		$redirect = self::redirect_uri();
		$stored   = $this->client->connection->client();

		if ( null !== $stored && $stored['redirect_uri'] === $redirect ) {
			return array(
				'client_id'    => $stored['client_id'],
				'redirect_uri' => $redirect,
			);
		}

		return $this->register( $redirect );
	}

	/**
	 * Register this site as a public OAuth client.
	 *
	 * @param string $redirect Redirect address.
	 * @return array{client_id:string,redirect_uri:string}
	 * @throws SourceFailure When UnSpar did not answer or refused.
	 */
	public function register( string $redirect ): array {
		$name     = trim( wp_strip_all_tags( (string) get_bloginfo( 'name' ) ) );
		$name     = '' === $name ? (string) wp_parse_url( home_url(), PHP_URL_HOST ) : $name;
		$response = $this->client->send(
			'POST',
			$this->metadata()['registration_endpoint'],
			array(
				'json' => array(
					'client_name'                => mb_substr( 'SiteChorus on ' . $name, 0, 120 ),
					'redirect_uris'              => array( $redirect ),
					'token_endpoint_auth_method' => 'none',
					'grant_types'                => array( 'authorization_code', 'refresh_token' ),
					'response_types'             => array( 'code' ),
					'scope'                      => self::SCOPE,
				),
			)
		);

		$client_id = $response['data']['client_id'] ?? null;

		if ( 201 !== $response['status'] && 200 !== $response['status'] ) {
			if ( 429 === $response['status'] || $response['status'] >= 500 ) {
				$failure = Client::unreachable();
				throw $failure;
			}

			$failure = Client::refused( $response );
			throw $failure;
		}

		if ( ! is_string( $client_id ) && ! is_int( $client_id ) ) {
			$failure = Client::unreachable();
			throw $failure;
		}

		$this->client->connection->store_client( (string) $client_id, $redirect );

		return array(
			'client_id'    => (string) $client_id,
			'redirect_uri' => $redirect,
		);
	}

	/**
	 * UnSpar's authorization address for a new approval.
	 *
	 * @param string $client_id    Client ID.
	 * @param string $redirect_uri Redirect address.
	 * @param string $state        State.
	 * @param string $verifier     PKCE verifier.
	 * @param string $locale       The person's WordPress locale, such as `de_DE`.
	 * @return string
	 */
	public function authorization_url( string $client_id, string $redirect_uri, string $state, string $verifier, string $locale ): string {
		$params   = array(
			'response_type'         => 'code',
			'client_id'             => $client_id,
			'redirect_uri'          => $redirect_uri,
			'scope'                 => self::SCOPE,
			'state'                 => $state,
			'code_challenge'        => Pkce::challenge( $verifier ),
			'code_challenge_method' => Pkce::METHOD,
			'resource'              => $this->client->address->resource(),
			'ui_locales'            => $locale,
		);
		$endpoint = $this->metadata()['authorization_endpoint'];

		return $endpoint . ( str_contains( $endpoint, '?' ) ? '&' : '?' ) . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Exchange an authorization code for tokens.
	 *
	 * @param string $code         Code.
	 * @param string $verifier     PKCE verifier.
	 * @param string $client_id    Client ID.
	 * @param string $redirect_uri Redirect address.
	 * @return array{access_token:string,refresh_token:string,expires_in:int}
	 * @throws SourceFailure When UnSpar did not answer or refused the code.
	 */
	public function exchange( string $code, string $verifier, string $client_id, string $redirect_uri ): array {
		$response = $this->token(
			array(
				'grant_type'    => 'authorization_code',
				'code'          => $code,
				'code_verifier' => $verifier,
				'redirect_uri'  => $redirect_uri,
				'client_id'     => $client_id,
				'resource'      => $this->client->address->resource(),
			)
		);

		$pair = self::pair( $response );

		if ( null !== $pair ) {
			return $pair;
		}

		if ( 'invalid_client' === Client::error_code( $response ) ) {
			// UnSpar no longer knows this client: register again on the next connect.
			$this->client->connection->forget_client();
		}

		$failure = Client::refused( $response );
		throw $failure;
	}

	/**
	 * Refresh the tokens.
	 *
	 * @param string $refresh_token Refresh token.
	 * @return array{access_token:string,refresh_token:string,expires_in:int}|null The new pair, null when UnSpar refused the refresh (the connection ended).
	 * @throws SourceFailure When UnSpar did not answer.
	 */
	public function refresh( string $refresh_token ): ?array {
		$client = $this->client->connection->client();

		if ( null === $client ) {
			return null;
		}

		$response = $this->token(
			array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $refresh_token,
				'client_id'     => $client['client_id'],
				'resource'      => $this->client->address->resource(),
			)
		);

		$pair = self::pair( $response );

		if ( null !== $pair ) {
			return $pair;
		}

		if ( 429 === $response['status'] || $response['status'] >= 500 ) {
			$failure = Client::unreachable();
			throw $failure;
		}

		return null;
	}

	/**
	 * Call the token endpoint with form fields.
	 *
	 * @param array<string,string> $fields Fields.
	 * @return array{status:int,data:array<string,mixed>,headers:array<string,string>}
	 * @throws SourceFailure When UnSpar did not answer.
	 */
	private function token( array $fields ): array {
		return $this->client->send( 'POST', $this->metadata()['token_endpoint'], array( 'form' => $fields ) );
	}

	/**
	 * The token pair of a successful answer, or null.
	 *
	 * @param array{status:int,data:array<string,mixed>,headers:array<string,string>} $response Answer.
	 * @return array{access_token:string,refresh_token:string,expires_in:int}|null
	 */
	private static function pair( array $response ): ?array {
		$data = $response['data'];

		if ( 200 !== $response['status'] || ! is_string( $data['access_token'] ?? null ) || ! is_string( $data['refresh_token'] ?? null ) || '' === $data['access_token'] ) {
			return null;
		}

		return array(
			'access_token'  => $data['access_token'],
			'refresh_token' => $data['refresh_token'],
			'expires_in'    => is_int( $data['expires_in'] ?? null ) && $data['expires_in'] > 0 ? $data['expires_in'] : 15 * MINUTE_IN_SECONDS,
		);
	}
}
