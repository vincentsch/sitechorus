<?php
/**
 * The consent screen of the code flow.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Auth\AuthorizationCodes;
use SiteChorus\Auth\AuthorizationRedirect;
use SiteChorus\Auth\AuthorizationRequest;
use SiteChorus\Auth\Metadata;
use SiteChorus\Auth\RequestOrigin;
use SiteChorus\Auth\Scopes;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Support\ServiceError;

/**
 * `wp-admin/admin.php?page=sitechorus-authorize&response_type=code&...`:
 * an app with a browser asks to connect. The person sees the tool, the
 * permissions and where they return to, and approves or denies. Wrong
 * requests from a known tool go back to it with an `error`; requests with
 * an unknown tool or redirect address stop here. Server-rendered; works
 * without JavaScript.
 */
final class AuthorizeScreen {

	private const NONCE_ACTION = 'sitechorus_authorize';
	private const NONCE_FIELD  = 'sitechorus_authorize_nonce';

	/**
	 * Parameters of the request, from the address.
	 */
	private const PARAMS = array( 'response_type', 'client_id', 'redirect_uri', 'scope', 'state', 'code_challenge', 'code_challenge_method' );

	/**
	 * The checked request, or null.
	 *
	 * @var AuthorizationRequest|null
	 */
	private static ?AuthorizationRequest $request = null;

	/**
	 * Why the request cannot go on, or null.
	 *
	 * @var ServiceError|null
	 */
	private static ?ServiceError $error = null;

	/**
	 * Screen load: check the request, handle a decision, and redirect back
	 * to the tool when there is something to tell it.
	 */
	public static function on_load(): void {
		$GLOBALS['title'] = __( 'Connect a tool', 'sitechorus' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Hidden screens have no menu entry to take the title from.

		$redirect = self::handle();

		if ( null !== $redirect ) {
			self::redirect_to_tool( $redirect );
		}
	}

	/**
	 * Check the request from the address and handle a decision. Checks the
	 * nonce and the login before reading the decision.
	 *
	 * @return string|null Address of the tool to send the person to, null to render the screen.
	 */
	public static function handle(): ?string {
		self::$request = null;
		self::$error   = null;

		if ( ! RequestOrigin::is_secure() ) {
			self::$error = ServiceError::refused( 'sitechorus_https_required', __( 'Connect tools only over HTTPS. Open this page with the https address of the site.', 'sitechorus' ) );
			return null;
		}

		$codes = new AuthorizationCodes();

		try {
			self::$request = $codes->parse( self::params() );
		} catch ( AuthorizationRedirect $redirect ) {
			return $redirect->location;
		} catch ( ServiceError $error ) {
			self::$error = $error;
			return null;
		}

		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) ) {
			return null;
		}

		check_admin_referer( self::NONCE_ACTION, self::NONCE_FIELD );

		if ( ! is_user_logged_in() ) {
			wp_die( esc_html__( 'Log in to connect a tool.', 'sitechorus' ), '', array( 'response' => 403 ) );
		}

		$decision = isset( $_POST['sitechorus_decision'] ) ? sanitize_key( wp_unslash( $_POST['sitechorus_decision'] ) ) : '';
		$scopes   = isset( $_POST['sitechorus_scopes'] ) && is_array( $_POST['sitechorus_scopes'] ) ? array_values( array_map( 'sanitize_key', wp_unslash( $_POST['sitechorus_scopes'] ) ) ) : array();

		if ( 'approve' !== $decision ) {
			return $codes->deny( self::$request );
		}

		try {
			return $codes->approve( Actor::current(), self::$request, $scopes );
		} catch ( ServiceError $error ) {
			self::$error = $error;
		}

		return null;
	}

	/**
	 * Render the screen: the header, then the approval card, as on the
	 * device approval.
	 */
	public static function render(): void {
		Ui::page_start( __( 'Connect a tool', 'sitechorus' ) );
		echo '<div class="sc-center sc-connect">';
		self::render_card();
		echo '</div>';
		Ui::page_end();
	}

	/**
	 * The card of the current state: why the request cannot go on, a
	 * reason the person cannot connect a tool here, or the request to
	 * decide on.
	 */
	private static function render_card(): void {
		$request = self::$request;

		if ( null === $request ) {
			ToolApproval::card_start();
			Ui::callout( 'bad', null === self::$error ? __( 'This request is not complete. Start again from the tool.', 'sitechorus' ) : self::$error->getMessage() );
			ToolApproval::card_end();
			return;
		}

		$actor = Actor::current();

		if ( ! ( new Policy() )->can_connect_tools( $actor ) ) {
			ToolApproval::card_start();
			Ui::callout( 'warn', __( 'Your account cannot connect tools to SiteChorus. Ask an administrator for access.', 'sitechorus' ) );
			self::render_form( $request, array(), false, '' );
			ToolApproval::card_end();
			return;
		}

		$error = null !== self::$error && 'sitechorus_invalid_scope' === self::$error->error_code ? self::$error->getMessage() : '';

		if ( null !== self::$error && '' === $error ) {
			Ui::callout( 'bad', self::$error->getMessage() );
		}

		ToolApproval::request_start( __( 'Check what it may do, then allow or deny.', 'sitechorus' ) );
		self::render_form( $request, Scopes::grantable( $actor ), true, $error );
		ToolApproval::card_end();
	}

	/**
	 * The facts of the request, the permissions and the decision.
	 *
	 * @param AuthorizationRequest $request     Request.
	 * @param string[]             $grantable   Scopes the person may grant.
	 * @phpstan-param list<string> $grantable
	 * @param bool                 $can_approve Whether to offer approval.
	 * @param string               $error       Why the last choice of permissions was refused; empty for none.
	 */
	private static function render_form( AuthorizationRequest $request, array $grantable, bool $can_approve, string $error ): void {
		$host = (string) wp_parse_url( $request->redirect_uri, PHP_URL_HOST );

		ToolApproval::facts(
			$request->client->name,
			ToolApproval::FROM_BROWSER,
			array(
				/* translators: %s: Host name the person returns to, such as "translator-studio.example". */
				sprintf( esc_html__( 'Returns to: %s', 'sitechorus' ), '<b class="sc-mono">' . esc_html( $host ) . '</b>' ),
			)
		);

		echo '<form method="post" action="' . esc_url( self::own_url( $request ) ) . '" class="sc-stack">';
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );

		if ( $can_approve ) {
			ToolApproval::scopes( $request->scopes, $grantable, $error );
			/* translators: %s: Name of the tool. */
			echo '<div class="sc-callout"><p>' . esc_html( sprintf( __( 'Only continue if you just started this from %s yourself. After you decide, you go back to it.', 'sitechorus' ), $request->client->name ) ) . '</p></div>';
		}

		ToolApproval::buttons( $can_approve );
		echo '</form>';
	}

	/**
	 * This screen's address with the request's parameters, so a submitted
	 * decision is checked against the same request.
	 *
	 * @param AuthorizationRequest $request Request.
	 * @return string
	 */
	private static function own_url( AuthorizationRequest $request ): string {
		$params = array(
			'response_type'         => 'code',
			'client_id'             => $request->client->id,
			'redirect_uri'          => $request->redirect_uri,
			'scope'                 => Scopes::to_string( $request->scopes ),
			'code_challenge'        => $request->code_challenge,
			'code_challenge_method' => 'S256',
		);

		if ( '' !== $request->state ) {
			$params['state'] = $request->state;
		}

		return Metadata::authorization_endpoint() . '&' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * The request's parameters from the address. They are checked by the
	 * code flow; the decision itself is only read after the nonce check.
	 *
	 * @return array<string,string>
	 */
	private static function params(): array {
		$params = array();

		foreach ( self::PARAMS as $name ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only: the OAuth request is validated by AuthorizationCodes::parse() (client, exact redirect URI, PKCE challenge pattern, scopes); state is passed back unchanged as the RFC requires.
			$value = isset( $_GET[ $name ] ) && is_string( $_GET[ $name ] ) ? wp_unslash( $_GET[ $name ] ) : '';

			$params[ $name ] = (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $value );
		}

		return $params;
	}

	/**
	 * Send the person back to the tool. The redirect URI was checked against
	 * the client, so its host is allowed for this redirect only.
	 *
	 * @param string $location Redirect URI with the result.
	 */
	private static function redirect_to_tool( string $location ): void {
		$host  = (string) wp_parse_url( $location, PHP_URL_HOST );
		$allow = static fn ( mixed $hosts ): array => array_merge( is_array( $hosts ) ? $hosts : array(), array( $host, trim( $host, '[]' ) ) );

		add_filter( 'allowed_redirect_hosts', $allow, 10, 1 );
		wp_safe_redirect( $location, 302, 'SiteChorus' );
		exit;
	}
}
