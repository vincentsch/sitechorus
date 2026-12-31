<?php
/**
 * Connected tools on the profile page and in Settings.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Auth\Connections;
use SiteChorus\Auth\Lifetimes;
use SiteChorus\Auth\RequestOrigin;
use SiteChorus\Auth\Scopes;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Support\ServiceError;

/**
 * "Your tools" and "Create a personal access token": each person's
 * connected tools and personal access tokens with "Disconnect", and a new
 * token. One renderer (`render_section()`) draws them on the profile page,
 * under "SiteChorus connected tools", and in Settings → Connected tools, so
 * the two never differ.
 *
 * The section's fields belong to two forms of their own (one to
 * disconnect, one to create a token, so pressing Enter in the name field
 * creates the token), printed by `render_forms()` outside any other form:
 * on the profile in the page footer, so they work without JavaScript and
 * never save the profile. A new token is shown once, in a read-only field
 * of the page that answers the request that created it, and is never
 * stored.
 */
final class ProfileConnections {

	public const FORM_ID       = 'sitechorus-disconnect-form';
	public const TOKEN_FORM_ID = 'sitechorus-token-form';
	private const NONCE_ACTION = 'sitechorus_connections';
	private const NONCE_FIELD  = 'sitechorus_connections_nonce';

	/**
	 * Fields of the token form that a refusal can name.
	 */
	private const TOKEN_FIELDS = array( 'name', 'scopes', 'expires_in_days' );

	/**
	 * Expiry choices of a new token, in days.
	 */
	private const TOKEN_DAYS = array( 30, Lifetimes::PERSONAL_DEFAULT_DAYS, Lifetimes::PERSONAL_MAX_DAYS );

	/**
	 * The token created in this request, shown once.
	 *
	 * @var string|null
	 */
	private static ?string $created_token = null;

	/**
	 * Name of the token created in this request.
	 *
	 * @var string
	 */
	private static string $created_name = '';

	/**
	 * Error from the last submission in this request.
	 *
	 * @var ServiceError|null
	 */
	private static ?ServiceError $error = null;

	/**
	 * The token form's values of a refused creation.
	 *
	 * @var array{name:string,days:int,scopes:list<string>}|null
	 */
	private static ?array $submitted = null;

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'load-profile.php', array( self::class, 'on_load' ), 10, 0 );
		add_action( 'show_user_profile', array( self::class, 'render' ), 20, 0 );
		add_action( 'admin_footer-profile.php', array( self::class, 'render_form_element' ), 10, 0 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_assets' ), 10, 1 );
	}

	/**
	 * Profile page load: handle a disconnect or a new token.
	 */
	public static function on_load(): void {
		$redirect = self::handle();

		if ( null !== $redirect ) {
			wp_safe_redirect( $redirect );
			exit;
		}
	}

	/**
	 * Handle the section's forms on the profile page.
	 *
	 * @return string|null Address to redirect to after a disconnect, null to render the page.
	 */
	public static function handle(): ?string {
		return self::handle_for( admin_url( 'profile.php' ), 'sitechorus_notice', '#sitechorus-connections' );
	}

	/**
	 * Handle the section's forms where they are shown. Checks the nonce and
	 * the login before reading any input; the connections service checks
	 * the permissions.
	 *
	 * @param string $page     Address of the page the section is on.
	 * @param string $argument Query argument of the result notice.
	 * @param string $fragment Fragment of the section on that page, such as `#sitechorus-connections`.
	 * @return string|null Address to redirect to after a disconnect, null to render the page.
	 */
	public static function handle_for( string $page, string $argument, string $fragment = '' ): ?string {
		self::$error         = null;
		self::$created_token = null;
		self::$submitted     = null;

		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) ) {
			return null;
		}

		check_admin_referer( self::NONCE_ACTION, self::NONCE_FIELD );

		if ( ! is_user_logged_in() ) {
			wp_die( esc_html__( 'Log in to manage your connected tools.', 'sitechorus' ), '', array( 'response' => 403 ) );
		}

		$service = new Connections();
		$actor   = Actor::current();

		try {
			if ( isset( $_POST['sitechorus_disconnect'] ) ) {
				$service->end( $actor, sanitize_text_field( wp_unslash( $_POST['sitechorus_disconnect'] ) ) );

				return add_query_arg( $argument, 'disconnected', $page ) . $fragment;
			}

			if ( isset( $_POST['sitechorus_create_token'] ) ) {
				$name   = isset( $_POST['sitechorus_token_name'] ) ? sanitize_text_field( wp_unslash( $_POST['sitechorus_token_name'] ) ) : '';
				$days   = isset( $_POST['sitechorus_token_days'] ) ? absint( wp_unslash( $_POST['sitechorus_token_days'] ) ) : 0;
				$scopes = isset( $_POST['sitechorus_scopes'] ) && is_array( $_POST['sitechorus_scopes'] ) ? array_values( array_map( 'sanitize_key', wp_unslash( $_POST['sitechorus_scopes'] ) ) ) : array();

				self::$submitted = array(
					'name'   => $name,
					'days'   => $days,
					'scopes' => $scopes,
				);

				$created = $service->create_personal( $actor, $name, $scopes, $days );

				self::$created_token = $created['token'];
				self::$created_name  = $created['connection']->name;
				self::$submitted     = null;
			}
		} catch ( ServiceError $error ) {
			self::$error = $error;
		}//end try

		return null;
	}

	/**
	 * The section on the profile page.
	 */
	public static function render(): void {
		echo '<div class="sitechorus-admin sitechorus-profile" id="sitechorus-connections">';
		echo '<h2>' . esc_html__( 'SiteChorus connected tools', 'sitechorus' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Tools you connected to SiteChorus, such as the SiteChorus command-line tool, and your personal access tokens. Disconnect anything you no longer use.', 'sitechorus' ) . '</p>';

		if ( 'disconnected' === Ui::query_arg( 'sitechorus_notice' ) ) {
			Ui::notice( 'success', __( 'Disconnected. The tool can no longer use your account.', 'sitechorus' ) );
		}

		Ui::live_region();
		echo '<div class="sc-stack">';
		self::render_section();
		echo '</div></div>';
	}

	/**
	 * "Your tools" and "Create a personal access token", the same on the
	 * profile and in Settings: the refusal of the last submission, the new
	 * token once, the person's connections, and the token form (or why it
	 * cannot be used over plain HTTP).
	 */
	public static function render_section(): void {
		$actor   = Actor::current();
		$service = new Connections();
		$page    = $service->page( $actor, false, 200 );
		$field   = self::field_error();

		if ( null !== self::$error && '' === $field ) {
			Ui::notice( 'error', self::$error->getMessage() );
		}

		if ( null !== self::$created_token ) {
			self::render_new_token( self::$created_token, self::$created_name );
		}

		Ui::card_start( __( 'Your tools', 'sitechorus' ), 'sitechorus-your-tools-title' );
		ConnectionsTable::render( array_map( array( $service, 'describe' ), $page['connections'] ), false, self::FORM_ID, 'sitechorus_disconnect', 'sitechorus login ' . home_url() );
		Ui::card_end();

		if ( ! ( new Policy() )->can_connect_tools( $actor ) ) {
			return;
		}

		Ui::padded_card_start( __( 'Create a personal access token', 'sitechorus' ), 'sitechorus-new-token-title' );

		if ( RequestOrigin::is_secure() ) {
			self::render_token_form( Scopes::grantable( $actor ), $field );
		} else {
			Ui::callout( 'warn', __( 'Personal access tokens can only be created over HTTPS. Open this page with the https address of the site.', 'sitechorus' ) );
		}

		Ui::card_end();
	}

	/**
	 * The new token, once: a green callout with the sentence that says so,
	 * the token in a read-only field and "Copy", which the admin script
	 * shows and which reads the field (the token is in the page once).
	 *
	 * @param string $token Token.
	 * @param string $name  Its name.
	 */
	private static function render_new_token( string $token, string $name ): void {
		echo '<div class="sc-callout sc-callout--ok sitechorus-new-token" role="status" data-sitechorus-new-token>';
		/* translators: %s: Name of the personal access token. */
		echo '<p><strong>' . esc_html( sprintf( __( 'Your personal access token "%s" is ready.', 'sitechorus' ), $name ) ) . '</strong> ' . esc_html__( 'Copy it now. SiteChorus cannot show it again.', 'sitechorus' ) . '</p>';
		echo '<div class="sc-row"><label class="screen-reader-text" for="sitechorus-new-token">' . esc_html__( 'Personal access token', 'sitechorus' ) . '</label>';
		echo '<input type="text" id="sitechorus-new-token" class="sitechorus-token code" readonly="readonly" spellcheck="false" autocomplete="off" value="' . esc_attr( $token ) . '" data-sitechorus-copy-source />';
		echo '<button type="button" class="button" data-sitechorus-copy="sitechorus-new-token" hidden>' . esc_html__( 'Copy', 'sitechorus' ) . '</button></div></div>';
	}

	/**
	 * The fields for a new personal access token, which belong to the
	 * token form.
	 *
	 * @param string[] $grantable Scopes the person may grant.
	 * @phpstan-param list<string> $grantable
	 * @param string   $field     The token field the last refusal names, empty for none.
	 */
	private static function render_token_form( array $grantable, string $field ): void {
		$error     = null === self::$error ? '' : self::$error->getMessage();
		$submitted = self::$submitted;
		$days      = null === $submitted || ! in_array( $submitted['days'], self::TOKEN_DAYS, true ) ? Lifetimes::PERSONAL_DEFAULT_DAYS : $submitted['days'];

		echo '<p class="sc-muted">' . esc_html__( 'For scripts and automated builds that cannot log in themselves. Anyone with the token can work as you, within the permissions you choose.', 'sitechorus' ) . '</p>';
		SettingsForm::input(
			'sitechorus_token_name',
			'sitechorus-token-name',
			__( 'Name', 'sitechorus' ),
			null === $submitted ? '' : $submitted['name'],
			array(
				'error'      => 'name' === $field ? $error : '',
				'attributes' => array(
					'maxlength'   => (string) Connections::NAME_MAX,
					'form'        => self::TOKEN_FORM_ID,
					'placeholder' => __( 'Deploy script', 'sitechorus' ),
				),
			)
		);

		echo '<div class="sc-field"><span class="sc-label">' . esc_html__( 'Permissions', 'sitechorus' ) . '</span>';
		ConnectionsTable::scope_choices( $grantable, $grantable, self::TOKEN_FORM_ID, null === $submitted ? null : $submitted['scopes'], 'scopes' === $field ? $error : '' );
		echo '</div>';

		$days_error = 'expires_in_days' === $field ? $error : '';

		echo '<div class="sc-field"><label class="sc-label" for="sitechorus-token-days">' . esc_html__( 'Expires after', 'sitechorus' ) . '</label>';
		echo '<select id="sitechorus-token-days" name="sitechorus_token_days" form="' . esc_attr( self::TOKEN_FORM_ID ) . '"';
		SettingsForm::described( 'sitechorus-token-days', '', $days_error );
		echo '>';

		foreach ( self::TOKEN_DAYS as $choice ) {
			$label = Lifetimes::PERSONAL_MAX_DAYS === $choice
				? __( '1 year', 'sitechorus' )
				/* translators: %d: Number of days. */
				: sprintf( _n( '%d day', '%d days', $choice, 'sitechorus' ), $choice );

			echo '<option value="' . esc_attr( (string) $choice ) . '"' . selected( $days, $choice, false ) . '>' . esc_html( $label ) . '</option>';
		}

		echo '</select>';
		Ui::field_messages( 'sitechorus-token-days', '', $days_error );
		echo '</div>';
		echo '<div class="sc-form-actions"><button type="submit" class="button" name="sitechorus_create_token" value="1" form="' . esc_attr( self::TOKEN_FORM_ID ) . '">' . esc_html__( 'Create token', 'sitechorus' ) . '</button></div>';
	}

	/**
	 * The token field the last refusal names, empty for none.
	 *
	 * @return string
	 */
	private static function field_error(): string {
		$field = null === self::$error ? null : ( self::$error->details['field'] ?? null );

		return is_string( $field ) && in_array( $field, self::TOKEN_FIELDS, true ) && null !== self::$submitted ? $field : '';
	}

	/**
	 * The section's own forms, outside any other form. Its fields use the
	 * `form` attribute to belong to them.
	 *
	 * @param string $action Address the forms post to.
	 */
	public static function render_forms( string $action ): void {
		foreach ( array( self::FORM_ID, self::TOKEN_FORM_ID ) as $id ) {
			echo '<form id="' . esc_attr( $id ) . '" method="post" action="' . esc_url( $action ) . '">';
			echo '<input type="hidden" name="' . esc_attr( self::NONCE_FIELD ) . '" value="' . esc_attr( wp_create_nonce( self::NONCE_ACTION ) ) . '" />';
			echo '</form>';
		}
	}

	/**
	 * The section's own forms on the profile page, in its footer, outside
	 * the profile form.
	 */
	public static function render_form_element(): void {
		self::render_forms( admin_url( 'profile.php' ) . '#sitechorus-connections' );
	}

	/**
	 * Load the stylesheet and the admin script (it copies a new token) on
	 * the profile page.
	 *
	 * @param mixed $hook_suffix Admin page.
	 */
	public static function enqueue_assets( mixed $hook_suffix ): void {
		if ( 'profile.php' === $hook_suffix ) {
			Ui::enqueue_stylesheet();
			Ui::enqueue_script();
		}
	}
}
