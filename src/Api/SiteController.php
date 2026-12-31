<?php
/**
 * Discovery, who-am-I and the OpenAPI document.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Auth\BearerToken;
use SiteChorus\Auth\Clients;
use SiteChorus\Auth\Metadata;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Jobs\SelectionResolver;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Security\Capabilities;
use SiteChorus\Security\Policy;
use SiteChorus\Import\Polylang\PolylangDetector;
use SiteChorus\Seo\Integrations\SeoPlugins;
use SiteChorus\Sources\SourceService;
use SiteChorus\Storage\OAuthTime;
use SiteChorus\Sync\SegmentPages;
use WP_REST_Request;
use WP_REST_Response;
use WP_User;

/**
 * `GET /`, `GET /guide`, `GET /me` and `GET /openapi.json`.
 */
final class SiteController {

	public const API_VERSION = 1;

	/**
	 * The API documentation on the SiteChorus website.
	 */
	public const DOCS_URL = 'https://www.sitechorus.com/docs/api/';

	/**
	 * `GET /`: what a tool needs to know before it starts. Hidden editions are
	 * listed only for callers who may see them.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function discovery( WP_REST_Request $request, Caller $caller ): WP_REST_Response {
		$document    = ( new EditionRegistry() )->document();
		$urls        = EditionUrls::current();
		$show_hidden = self::sees_hidden_editions( $caller );
		$editions    = array();

		foreach ( $document->all() as $edition ) {
			if ( $edition->is_live() || $show_hidden ) {
				$editions[] = array(
					'id'          => $edition->id,
					'language'    => $edition->language,
					'locale'      => $edition->locale,
					'name'        => $edition->name,
					'native_name' => $edition->native_name,
					'direction'   => $edition->direction,
					'state'       => $edition->state,
					'main'        => $document->is_main( $edition->id ),
					'url'         => $urls->home( $edition ),
				);
			}
		}

		return Payload::respond(
			array(
				'name'           => get_bloginfo( 'name' ),
				'url'            => $urls->site_home(),
				'plugin_version' => SITECHORUS_VERSION,
				'api'            => array(
					'namespace' => RestApi::NAMESPACE,
					'version'   => self::API_VERSION,
					'root'      => rest_url( RestApi::NAMESPACE ),
					'openapi'   => rest_url( RestApi::NAMESPACE . '/openapi.json' ),
					'guide'     => rest_url( RestApi::NAMESPACE . '/guide' ),
					'docs'      => self::DOCS_URL,
				),
				'permalinks'     => $urls->is_pretty() ? 'pretty' : 'plain',
				'authentication' => array(
					'methods'              => Authentication::methods(),
					'authenticated'        => $caller->is_logged_in(),
					'oauth_metadata'       => Metadata::endpoint( 'metadata' ),
					'authorization_header' => BearerToken::authorization_arrived( $request ),
					'login_hint'           => 'sitechorus login ' . $urls->site_home(),
				),
				'main_edition'   => $document->main_edition,
				'features'       => array(
					'segments'           => true,
					'coverage'           => true,
					'jobs'               => true,
					// Market details, market pages and their routes.
					'markets'            => true,
					// One cached check whether Polylang's language taxonomy has terms.
					'polylang_data'      => PolylangDetector::importable(),
					// Decided when the plugin booted: Polylang active with data no import has taken over.
					'waiting_for_import' => PolylangDetector::waiting_for_import(),
					// Local facts and stored checks only: discovery never contacts a provider.
					'sources'            => ( new SourceService() )->features(),
					'seo'                => SeoPlugins::feature(),
				),
				'limits'         => array(
					'list_limit_max'   => 200,
					'segments_per_put' => SegmentPages::LIMIT_MAX,
					'job_items_max'    => SelectionResolver::MAX_ITEMS,
				),
				'editions'       => $editions,
			)
		);
	}

	/**
	 * `GET /guide`: the Markdown guide for agents and tools. Hidden editions
	 * and the editions' settings are in it only for callers who may see
	 * hidden editions, as in discovery.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function guide( WP_REST_Request $request, Caller $caller ): WP_REST_Response {
		unset( $request );

		return new WP_REST_Response(
			Guide::markdown( self::sees_hidden_editions( $caller ) ),
			200,
			array( 'Content-Type' => Guide::MEDIA_TYPE . '; charset=utf-8' )
		);
	}

	/**
	 * Whether the caller may see hidden editions: the `read` scope and a
	 * user who translates or manages.
	 *
	 * @param Caller $caller Caller.
	 * @return bool
	 */
	private static function sees_hidden_editions( Caller $caller ): bool {
		return $caller->has_scope( Scope::Read ) && ( new Policy() )->can_see_hidden_editions( $caller->actor() );
	}

	/**
	 * `GET /me`: the logged-in user and the SiteChorus capabilities they hold.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public function me( WP_REST_Request $request, Caller $caller ): WP_REST_Response {
		$user         = get_userdata( $caller->user_id );
		$capabilities = array();

		if ( $user instanceof WP_User ) {
			foreach ( array( Capabilities::MANAGE, Capabilities::TRANSLATE ) as $capability ) {
				if ( user_can( $user, $capability ) ) {
					$capabilities[] = $capability;
				}
			}
		}

		return Payload::respond(
			array(
				'user_id'        => $caller->user_id,
				'display_name'   => $user instanceof WP_User ? $user->display_name : '',
				'email'          => $user instanceof WP_User ? $user->user_email : '',
				'capabilities'   => $capabilities,
				'authentication' => array(
					'method'     => $caller->method,
					'scopes'     => $caller->scopes(),
					'expires_at' => OAuthTime::iso( $caller->expires_at ),
					'client'     => $this->client( $caller ),
					'connection' => '' === $caller->connection ? null : $caller->connection,
				),
			)
		);
	}

	/**
	 * The client behind a token login: `null` for other logins and for
	 * personal access tokens.
	 *
	 * @param Caller $caller Caller.
	 * @return array{id:string,name:string}|null
	 */
	private function client( Caller $caller ): ?array {
		$client = '' === $caller->client ? null : ( new Clients() )->find( $caller->client );

		return null === $client ? null : array(
			'id'   => $client->id,
			'name' => $client->name,
		);
	}

	/**
	 * `GET /openapi.json`: the OpenAPI 3.1 document of this site's API.
	 *
	 * @return WP_REST_Response
	 */
	public function openapi(): WP_REST_Response {
		return Payload::respond(
			OpenApi::document(
				array( array( 'url' => rest_url( RestApi::NAMESPACE ) ) ),
				SITECHORUS_VERSION,
				array(
					'authorization' => Metadata::authorization_endpoint(),
					'token'         => Metadata::endpoint( 'token' ),
				)
			)
		);
	}
}
