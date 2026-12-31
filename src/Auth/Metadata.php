<?php
/**
 * Authorization server metadata.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Auth;

use SiteChorus\Api\RestApi;
use SiteChorus\Api\Scope;

/**
 * The RFC 8414 metadata document and the addresses of the OAuth server.
 * The issuer is the site's address.
 */
final class Metadata {

	public const CONNECT_PAGE   = 'sitechorus-connect';
	public const AUTHORIZE_PAGE = 'sitechorus-authorize';
	public const WELL_KNOWN     = '.well-known/oauth-authorization-server';

	/**
	 * The metadata document.
	 *
	 * @return array<string,mixed>
	 */
	public static function document(): array {
		return array(
			'issuer'                                     => untrailingslashit( home_url() ),
			'authorization_endpoint'                     => self::authorization_endpoint(),
			'token_endpoint'                             => self::endpoint( 'token' ),
			'device_authorization_endpoint'              => self::endpoint( 'device' ),
			'registration_endpoint'                      => self::endpoint( 'register' ),
			'revocation_endpoint'                        => self::endpoint( 'revoke' ),
			'scopes_supported'                           => Scope::names(),
			'response_types_supported'                   => array( 'code' ),
			'grant_types_supported'                      => Clients::GRANT_TYPES,
			'token_endpoint_auth_methods_supported'      => array( 'none' ),
			'revocation_endpoint_auth_methods_supported' => array( 'none' ),
			'code_challenge_methods_supported'           => array( Pkce::METHOD ),
			'service_documentation'                      => rest_url( RestApi::NAMESPACE . '/openapi.json' ),
		);
	}

	/**
	 * Address of a protocol endpoint.
	 *
	 * @param string $name `metadata`, `register`, `device`, `token` or `revoke`.
	 * @return string
	 */
	public static function endpoint( string $name ): string {
		return rest_url( RestApi::NAMESPACE . '/oauth/' . $name );
	}

	/**
	 * The consent screen of the code flow.
	 *
	 * @return string
	 */
	public static function authorization_endpoint(): string {
		return admin_url( 'admin.php?page=' . self::AUTHORIZE_PAGE );
	}

	/**
	 * The approval screen of the device flow.
	 *
	 * @return string
	 */
	public static function verification_uri(): string {
		return admin_url( 'admin.php?page=' . self::CONNECT_PAGE );
	}

	/**
	 * The `site` block of the token response.
	 *
	 * @return array{url:string,name:string,api_root:string}
	 */
	public static function site(): array {
		return array(
			'url'      => home_url( '/' ),
			'name'     => get_bloginfo( 'name' ),
			'api_root' => rest_url( RestApi::NAMESPACE ),
		);
	}
}
