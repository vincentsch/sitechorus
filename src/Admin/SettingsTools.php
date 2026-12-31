<?php
/**
 * Settings → Connected tools.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Auth\Connections;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Support\ServiceError;

/**
 * The Connected tools tab. Everyone who can open Settings sees "Your
 * tools" and "Create a personal access token", drawn by the profile's
 * renderer and handled by its handler. People who manage also see
 * "Everyone's tools" (every connection with its user, older ones behind a
 * cursor) and "Registered tools" (the clients, built-in ones labelled
 * "Built in"), with Disconnect and Remove. Changes go through the
 * connections service the API uses.
 */
final class SettingsTools {

	public const TAB = 'tools';

	private const NONCE_ACTION = 'sitechorus_settings_connections';
	private const NONCE_FIELD  = 'sitechorus_settings_nonce';
	private const PAGE_SIZE    = 100;

	/**
	 * Error from the last disconnect or removal of someone's tool.
	 *
	 * @var ServiceError|null
	 */
	private static ?ServiceError $error = null;

	/**
	 * Handle the person's own tools, then everyone's.
	 *
	 * @return string|null Address to redirect to, null when nothing of this tab was changed.
	 */
	public static function handle(): ?string {
		return ProfileConnections::handle_for( SettingsScreen::url( array( 'tab' => self::TAB ) ), 'notice' ) ?? self::handle_all();
	}

	/**
	 * Disconnect anyone's tool or remove a registered tool, for people who
	 * manage. Checks the nonce and the capability before reading any input.
	 *
	 * @return string|null
	 */
	public static function handle_all(): ?string {
		self::$error = null;

		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) ) {
			return null;
		}

		check_admin_referer( self::NONCE_ACTION, self::NONCE_FIELD );

		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to manage the tools connected to this site.', 'sitechorus' ), '', array( 'response' => 403 ) );
		}

		$service = new Connections();
		$actor   = Actor::current();

		try {
			if ( isset( $_POST['sitechorus_disconnect'] ) ) {
				$service->end( $actor, sanitize_text_field( wp_unslash( $_POST['sitechorus_disconnect'] ) ) );

				return self::url( 'disconnected' );
			}

			if ( isset( $_POST['sitechorus_remove_client'] ) ) {
				$service->remove_client( $actor, sanitize_text_field( wp_unslash( $_POST['sitechorus_remove_client'] ) ) );

				return self::url( 'removed' );
			}
		} catch ( ServiceError $error ) {
			self::$error = $error;
		}

		return null;
	}

	/**
	 * Render the tab.
	 */
	public static function render(): void {
		if ( null !== self::$error ) {
			Ui::notice( 'error', self::$error->getMessage() );
		}

		ProfileConnections::render_section();
		ProfileConnections::render_forms( SettingsScreen::url( array( 'tab' => self::TAB ) ) );

		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			return;
		}

		$service = new Connections();
		$actor   = Actor::current();
		$before  = absint( Ui::query_arg( 'before' ) );
		$page    = $service->page( $actor, true, self::PAGE_SIZE, $before );
		$clients = $service->clients( $actor, 200 );
		$args    = array( 'tab' => self::TAB ) + ( 0 === $before ? array() : array( 'before' => (string) $before ) );

		Ui::card_start( __( 'Everyone\'s tools', 'sitechorus' ), 'sitechorus-everyones-tools-title' );
		echo '<p class="sc-card-intro sc-muted">' . esc_html__( 'Tools and personal access tokens that work with SiteChorus on behalf of people on this site. Each can do only what its person allowed, and never more than that person\'s account.', 'sitechorus' ) . '</p>';
		echo '<form method="post" action="' . esc_url( SettingsScreen::url( $args ) ) . '">';
		SettingsForm::nonce( self::NONCE_ACTION, self::NONCE_FIELD );
		ConnectionsTable::render( array_map( array( $service, 'describe' ), $page['connections'] ), true, '', 'sitechorus_disconnect' );
		echo '</form>';

		if ( null !== $page['next'] ) {
			echo '<p class="sc-card-body">';
			Ui::link(
				SettingsScreen::url(
					array(
						'tab'    => self::TAB,
						'before' => (string) $page['next'],
					)
				),
				__( 'Show older connections', 'sitechorus' ),
				'link'
			);
			echo '</p>';
		}

		Ui::card_end();

		Ui::card_start( __( 'Registered tools', 'sitechorus' ), 'sitechorus-registered-tools-title' );
		echo '<p class="sc-card-intro sc-muted">' . esc_html__( 'The built-in SiteChorus tools, and tools that registered themselves with the site. A registered tool that never completes a login is removed after a day.', 'sitechorus' ) . '</p>';
		echo '<form method="post" action="' . esc_url( SettingsScreen::url( array( 'tab' => self::TAB ) ) ) . '">';
		SettingsForm::nonce( self::NONCE_ACTION, self::NONCE_FIELD );
		ConnectionsTable::clients( $clients['clients'], 'sitechorus_remove_client' );
		echo '</form>';
		Ui::card_end();
	}

	/**
	 * Address of the tab with a result notice.
	 *
	 * @param string $notice Notice.
	 * @return string
	 */
	private static function url( string $notice ): string {
		return SettingsScreen::url(
			array(
				'tab'    => self::TAB,
				'notice' => $notice,
			)
		);
	}
}
