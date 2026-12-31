<?php
/**
 * The device approval screen.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Api\Scope;
use SiteChorus\Auth\DeviceFlow;
use SiteChorus\Auth\Metadata;
use SiteChorus\Auth\PendingCode;
use SiteChorus\Auth\RequestOrigin;
use SiteChorus\Auth\Scopes;
use SiteChorus\Auth\UserCode;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Support\ServiceError;

/**
 * `wp-admin/admin.php?page=sitechorus-connect` (`ux.md` 5.15): a person
 * approves or denies a tool that started a device login, as one centred
 * card of 560 px. The card shows the code, the tool and its version, the
 * device name the tool sent (nothing when it sent none), and when and from
 * where it asked ("Asked 40 seconds ago from 203.0.113.7"); the person may
 * narrow the permissions. A wrong code is said under the code field, which
 * takes the focus again. After "Allow" the card names the account and the
 * permissions the tool got. Server-rendered; works without JavaScript.
 */
final class ConnectScreen {

	private const NONCE_ACTION = 'sitechorus_connect';
	private const NONCE_FIELD  = 'sitechorus_connect_nonce';

	/**
	 * Error from the last submission in this request.
	 *
	 * @var ServiceError|null
	 */
	private static ?ServiceError $error = null;

	/**
	 * Screen load: set the title and handle a decision.
	 */
	public static function on_load(): void {
		$GLOBALS['title'] = __( 'Connect a tool', 'sitechorus' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Hidden screens have no menu entry to take the title from.

		$redirect = self::handle();

		if ( null !== $redirect ) {
			wp_safe_redirect( $redirect );
			exit;
		}
	}

	/**
	 * Handle an approval or denial. Checks the nonce and the login before
	 * reading any input; the device flow checks the permission. An
	 * approval comes back with the permissions the tool got, so the card
	 * can name them.
	 *
	 * @return string|null Address to go to after a decision, null to render the screen.
	 */
	public static function handle(): ?string {
		self::$error = null;

		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) ) {
			return null;
		}

		check_admin_referer( self::NONCE_ACTION, self::NONCE_FIELD );

		if ( ! is_user_logged_in() ) {
			wp_die( esc_html__( 'Log in to connect a tool.', 'sitechorus' ), '', array( 'response' => 403 ) );
		}

		if ( ! RequestOrigin::is_secure() ) {
			self::$error = ServiceError::refused( 'sitechorus_https_required', __( 'Connect tools only over HTTPS. Open this page with the https address of the site.', 'sitechorus' ) );
			return null;
		}

		$user_code = isset( $_POST['user_code'] ) ? sanitize_text_field( wp_unslash( $_POST['user_code'] ) ) : '';
		$decision  = isset( $_POST['sitechorus_decision'] ) ? sanitize_key( wp_unslash( $_POST['sitechorus_decision'] ) ) : '';
		$scopes    = isset( $_POST['sitechorus_scopes'] ) && is_array( $_POST['sitechorus_scopes'] ) ? array_values( array_map( 'sanitize_key', wp_unslash( $_POST['sitechorus_scopes'] ) ) ) : array();
		$flow      = new DeviceFlow();
		$actor     = Actor::current();

		try {
			if ( 'approve' === $decision ) {
				$granted = $flow->approve( $actor, $user_code, $scopes );

				return add_query_arg(
					array(
						'result' => 'approved',
						'scopes' => implode( ',', $granted ),
					),
					Metadata::verification_uri()
				);
			}

			$flow->deny( $actor, $user_code );
			return add_query_arg( 'result', 'denied', Metadata::verification_uri() );
		} catch ( ServiceError $error ) {
			self::$error = $error;
		}

		return null;
	}

	/**
	 * Render the screen: the header, then the card for the state.
	 */
	public static function render(): void {
		Ui::page_start( __( 'Connect a tool', 'sitechorus' ) );
		echo '<div class="sc-center sc-connect">';
		self::render_card();
		echo '</div>';
		Ui::page_end( array(), array( 'POST /wp-json/sitechorus/v1/oauth/device', 'POST /wp-json/sitechorus/v1/oauth/token' ) );
	}

	/**
	 * The card of the current state: the result of a decision, a reason
	 * the person cannot connect a tool here, the code field, or the
	 * request to decide on.
	 */
	private static function render_card(): void {
		$result = Ui::query_arg( 'result' );

		if ( 'approved' === $result ) {
			self::card_start();
			echo '<div class="sc-callout sc-callout--ok" role="status"><p>' . esc_html( self::approved_sentence( wp_get_current_user()->display_name, Ui::query_arg( 'scopes' ) ) ) . '</p></div>';
			self::render_tools_link();
			self::card_end();
			return;
		}

		if ( 'denied' === $result ) {
			self::card_start();
			echo '<div class="sc-callout" role="status"><p>' . esc_html__( 'Denied. The tool was told no.', 'sitechorus' ) . '</p></div>';
			self::card_end();
			return;
		}

		if ( ! RequestOrigin::is_secure() ) {
			self::card_start();
			Ui::callout( 'bad', __( 'Connect tools only over HTTPS. Open this page with the https address of the site.', 'sitechorus' ) );
			self::card_end();
			return;
		}

		$actor = Actor::current();

		if ( ! ( new Policy() )->can_connect_tools( $actor ) ) {
			self::card_start();
			Ui::callout( 'warn', __( 'Your account cannot connect tools to SiteChorus. Ask an administrator for access.', 'sitechorus' ) );
			self::card_end();
			return;
		}

		// A refused decision posts to the address with the code, so the code is in the query either way.
		$typed = Ui::query_arg( 'user_code' );
		$flow  = new DeviceFlow();
		$code  = '' === $typed ? null : $flow->find_pending( $typed );
		$scope = null !== self::$error && 'sitechorus_invalid_scope' === self::$error->error_code ? self::$error->getMessage() : '';

		if ( null === $code ) {
			$error = '';

			if ( null !== self::$error ) {
				$error = self::$error->getMessage();
			} elseif ( '' !== $typed ) {
				$error = __( 'There is no waiting request with this code. Check the code your tool shows, or start the login again.', 'sitechorus' );
			}

			self::render_code_form( $typed, $error );
			return;
		}

		self::render_request( $flow, $code, UserCode::format( UserCode::normalize( $typed ) ), Scopes::grantable( $actor ), $scope );
	}

	/**
	 * Open the card.
	 *
	 * @param string $title Heading of the card; empty for none.
	 * @param string $sub   Sentence under the heading, or the card's first sentence; empty for none.
	 */
	private static function card_start( string $title = '', string $sub = '' ): void {
		ToolApproval::card_start( $title, $sub );
	}

	/**
	 * Close the card.
	 */
	private static function card_end(): void {
		ToolApproval::card_end();
	}

	/**
	 * The form to type the code a tool shows. A wrong or used code is said
	 * under the field, which takes the focus again.
	 *
	 * @param string $typed Code typed so far.
	 * @param string $error Why the code was not accepted; empty for none.
	 */
	private static function render_code_form( string $typed, string $error ): void {
		self::card_start( '', __( 'Type the code your tool shows to connect it to your account.', 'sitechorus' ) );
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="sc-stack">';
		echo '<input type="hidden" name="page" value="' . esc_attr( Metadata::CONNECT_PAGE ) . '" />';
		echo '<div class="sc-field sc-code-field"><label class="sc-label" for="sitechorus-user-code">' . esc_html__( 'Code from your terminal', 'sitechorus' ) . '</label>';
		echo '<input type="text" class="sitechorus-user-code" id="sitechorus-user-code" name="user_code" value="' . esc_attr( $typed ) . '" autocomplete="off" autocapitalize="characters" spellcheck="false" placeholder="ABCD-EFGH" required="required"';
		echo '' === $error ? '' : ' aria-invalid="true" aria-describedby="sitechorus-user-code-error" autofocus="autofocus"';
		echo ' />';

		if ( '' !== $error ) {
			echo '<p class="sc-error" id="sitechorus-user-code-error" role="alert">' . esc_html( $error ) . '</p>';
		}

		echo '</div><div class="sc-row"><button type="submit" class="button button-primary">' . esc_html__( 'Continue', 'sitechorus' ) . '</button></div>';
		echo '</form>';
		self::card_end();
	}

	/**
	 * The request with its facts and the decision buttons.
	 *
	 * @param DeviceFlow  $flow      Device flow.
	 * @param PendingCode $code      Request.
	 * @param string      $user_code Formatted user code.
	 * @param string[]    $grantable Scopes the person may grant.
	 * @phpstan-param list<string> $grantable
	 * @param string      $error     Why the last choice of permissions was refused; empty for none.
	 */
	private static function render_request( DeviceFlow $flow, PendingCode $code, string $user_code, array $grantable, string $error ): void {
		$client = $flow->client( $code );
		$name   = null === $client ? __( 'Unknown tool', 'sitechorus' ) : $client->name;

		ToolApproval::request_start( __( 'Check the code and what it may do, then allow or deny.', 'sitechorus' ) );

		echo '<div><span class="sc-label">' . esc_html__( 'Code from your terminal', 'sitechorus' ) . '</span><div class="sc-row">';
		echo '<span class="sc-code">' . esc_html( $user_code ) . '</span>';
		echo '<a href="' . esc_url( add_query_arg( 'page', Metadata::CONNECT_PAGE, admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Not this code?', 'sitechorus' ) . '</a></div></div>';

		$facts = array();

		if ( '' !== $code->device_name ) {
			/* translators: %s: Name of the device the tool runs on, such as "lena-macbook". */
			$facts[] = sprintf( esc_html__( 'Device: %s', 'sitechorus' ), '<b>' . esc_html( $code->device_name ) . '</b>' );
		}

		$facts[] = self::asked_sentence( $code->created_at, $code->request_ip, time() );

		ToolApproval::facts( $name . ( '' === $code->client_version ? '' : ' ' . $code->client_version ), ToolApproval::FROM_COMMAND_LINE, $facts );

		echo '<form method="post" action="' . esc_url( add_query_arg( 'user_code', rawurlencode( $user_code ), Metadata::verification_uri() ) ) . '" class="sc-stack">';
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		echo '<input type="hidden" name="user_code" value="' . esc_attr( $user_code ) . '" />';
		ToolApproval::scopes( $code->scopes, $grantable, $error );
		/* translators: %s: The command, "sitechorus login". */
		echo '<div class="sc-callout"><p>' . wp_kses( sprintf( __( 'Only continue if you just ran %s yourself.', 'sitechorus' ), '<code>sitechorus login</code>' ), array( 'code' => array() ) ) . '</p></div>';
		ToolApproval::buttons();
		echo '</form>';
		self::card_end();
	}

	/**
	 * When and from where a tool asked, relative to now: "Asked 40
	 * seconds ago from 203.0.113.7", with the time and the address in bold.
	 * Escaped; only `<b>` is markup.
	 *
	 * @param int    $asked When the tool asked, as a Unix time.
	 * @param string $ip    Address it asked from; empty when unknown.
	 * @param int    $now   Now, as a Unix time.
	 * @return string
	 */
	public static function asked_sentence( int $asked, string $ip, int $now ): string {
		$seconds = max( 0, $now - $asked );
		/* translators: %s: How long ago, such as "40 seconds" or "2 minutes". */
		$ago = sprintf( __( '%s ago', 'sitechorus' ), $seconds < MINUTE_IN_SECONDS ? sprintf( _n( '%s second', '%s seconds', $seconds, 'sitechorus' ), number_format_i18n( $seconds ) ) : human_time_diff( $asked, $now ) );

		if ( '' === $ip ) {
			/* translators: %s: How long ago, such as "40 seconds ago". */
			return sprintf( esc_html__( 'Asked %s', 'sitechorus' ), '<b>' . esc_html( $ago ) . '</b>' );
		}

		/* translators: 1: How long ago, such as "40 seconds ago", 2: Internet address, such as "203.0.113.7". */
		return sprintf( esc_html__( 'Asked %1$s from %2$s', 'sitechorus' ), '<b>' . esc_html( $ago ) . '</b>', '<b class="sc-mono">' . esc_html( $ip ) . '</b>' );
	}

	/**
	 * The result after "Allow": "Done. Go back to your terminal; it is
	 * logged in as Lena Hartmann with read, write and translate."
	 *
	 * @param string $person Display name of the account.
	 * @param string $scopes Permissions the tool got, comma separated, as the approval's redirect carries them.
	 * @return string
	 */
	public static function approved_sentence( string $person, string $scopes ): string {
		$granted = array_values( array_intersect( Scope::names(), explode( ',', $scopes ) ) );

		if ( array() === $granted ) {
			/* translators: %s: Display name of the account, such as "Lena Hartmann". */
			return sprintf( __( 'Done. Go back to your terminal; it is logged in as %s.', 'sitechorus' ), $person );
		}

		/* translators: 1: Display name of the account, such as "Lena Hartmann", 2: Permissions, such as "read, write and translate". */
		return sprintf( __( 'Done. Go back to your terminal; it is logged in as %1$s with %2$s.', 'sitechorus' ), $person, wp_sprintf_l( '%l', $granted ) );
	}

	/**
	 * Where to see and disconnect connected tools.
	 */
	private static function render_tools_link(): void {
		/* translators: %s: Link to the person's connected tools, "Connected tools". */
		echo '<p class="sc-muted">' . wp_kses( sprintf( __( 'You can see and disconnect this tool any time under %s.', 'sitechorus' ), '<a href="' . esc_url( SettingsScreen::url( array( 'tab' => SettingsScreen::TOOLS_TAB ) ) ) . '">' . esc_html__( 'Connected tools', 'sitechorus' ) . '</a>' ), array( 'a' => array( 'href' => array() ) ) ) . '</p>';
	}
}
