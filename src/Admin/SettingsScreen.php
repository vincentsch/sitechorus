<?php
/**
 * The Settings screen.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Sources\SourceService;
use SiteChorus\Sources\UnSpar\Connection;
use SiteChorus\Sources\UnSpar\UnSparService;

/**
 * SiteChorus → Settings (`ux.md` 5.14): six tabs, each a page of its own
 * (`tab=`) with its own one-sentence intro: General, Addresses, Content,
 * Translation sources, Connected tools, and Data and privacy. Each tab
 * with settings is one form with one filled "Save" at its end, and every
 * change goes through the services the API uses. A refused save shows
 * the tab again with what the person sent and each failing field marked.
 * Connected tools has actions only (tokens, disconnecting), each with its
 * own button.
 *
 * People who manage see every tab. People who only translate see the
 * Connected tools tab with their own tools; every other tab answers them
 * with WordPress's "not allowed" page. Server-rendered; works without
 * JavaScript, which only copies a new token and adds rows.
 */
final class SettingsScreen {

	public const PAGE = 'sitechorus-settings';

	/**
	 * The tabs in their order.
	 */
	public const TABS = array( 'general', 'addresses', 'content', 'sources', 'tools', 'privacy' );

	/**
	 * The tab everyone may open.
	 */
	public const TOOLS_TAB = 'tools';

	/**
	 * Screen load: handle a submitted form, then redirect.
	 */
	public static function on_load(): void {
		$redirect = self::handle();

		if ( null !== $redirect ) {
			wp_safe_redirect( $redirect );
			exit;
		}
	}

	/**
	 * Handle the tab whose form was submitted. Each tab's handler checks
	 * its nonce and the capability before reading its form, and calls the
	 * services the API calls.
	 *
	 * @return string|null Address to redirect to after a change, null to render the screen.
	 */
	public static function handle(): ?string {
		SettingsForm::reset();
		SettingsSources::reset();

		if ( ! current_user_can( Capabilities::MANAGE ) && self::TOOLS_TAB !== self::tab() ) {
			SettingsForm::refuse();
		}

		return SettingsTools::handle()
			?? SettingsGeneral::handle()
			?? SettingsAddresses::handle()
			?? SettingsContent::handle()
			?? SettingsSources::handle()
			?? SettingsPrivacy::handle();
	}

	/**
	 * Render the screen.
	 */
	public static function render(): void {
		$manage = current_user_can( Capabilities::MANAGE );

		if ( ! $manage && ! current_user_can( Capabilities::TRANSLATE ) ) {
			wp_die( esc_html__( 'You do not have permission to see the SiteChorus settings.', 'sitechorus' ), '', array( 'response' => 403 ) );
		}

		$tab = self::tab();

		if ( ! $manage && self::TOOLS_TAB !== $tab ) {
			SettingsForm::refuse();
		}

		// "Disconnect UnSpar?" is a page of its own without JavaScript, and the dialog's body with it.
		if ( 'sources' === $tab && UnSparCard::DISCONNECT_VIEW === Ui::query_arg( 'view' ) ) {
			SettingsSources::render_disconnect();
			return;
		}

		// The Sources tab's intro and cards read the same list, once.
		$sources = 'sources' === $tab ? ( new SourceService() )->list( Actor::current() ) : array();

		Ui::page_start(
			__( 'Settings', 'sitechorus' ),
			array(
				'intro' => self::intro( $tab, $manage, 'sources' === $tab && SettingsSources::shows_cap( $sources ) ),
			)
		);

		if ( $manage ) {
			self::render_tabs( $tab );
		}

		self::render_notices();

		echo '<div class="sc-stack sc-settings" data-sitechorus-settings="' . esc_attr( $tab ) . '">';

		switch ( $tab ) {
			case 'addresses':
				SettingsAddresses::render();
				break;
			case 'content':
				SettingsContent::render();
				break;
			case 'sources':
				SettingsSources::render( $sources );
				break;
			case 'tools':
				SettingsTools::render();
				break;
			case 'privacy':
				SettingsPrivacy::render();
				break;
			default:
				SettingsGeneral::render();
		}

		echo '</div>';

		Ui::page_end( self::commands( $tab ), self::routes( $tab ) );
	}

	/**
	 * The tab to show: the one in the address, else General for people who
	 * manage and Connected tools for everyone else. An unknown tab is the
	 * default one.
	 *
	 * @return string
	 */
	public static function tab(): string {
		$tab = Ui::query_arg( 'tab' );

		if ( in_array( $tab, self::TABS, true ) ) {
			return $tab;
		}

		return current_user_can( Capabilities::MANAGE ) ? 'general' : self::TOOLS_TAB;
	}

	/**
	 * The one sentence under the title, per tab. Translation sources speaks
	 * of what paid services may use each month only when a card on it
	 * shows a monthly cap.
	 *
	 * @param string $tab    Tab.
	 * @param bool   $manage Whether the person manages SiteChorus.
	 * @param bool   $caps   Whether a card of the tab shows a monthly cap.
	 * @return string
	 */
	public static function intro( string $tab, bool $manage, bool $caps = false ): string {
		return match ( $tab ) {
			'addresses' => __( 'Choose the words in each language\'s addresses and what search engines and visitors are offered.', 'sitechorus' ),
			'content'   => __( 'Choose which kinds of content get a version in each language, and what happens to custom fields.', 'sitechorus' ),
			'sources'   => $caps
				? __( 'Set up who and what translates, and how much paid services may use each month.', 'sitechorus' )
				: __( 'Set up who and what translates.', 'sitechorus' ),
			'tools'     => $manage
				? __( 'Tools that use SiteChorus as a person on this site, and personal access tokens.', 'sitechorus' )
				: __( 'The tools you connected to SiteChorus, and your personal access tokens.', 'sitechorus' ),
			'privacy'   => __( 'What SiteChorus keeps on this site, for how long, and what happens to it when the plugin is deleted.', 'sitechorus' ),
			default     => __( 'Choose who translates, how translations should sound and which terms are always translated the same way.', 'sitechorus' ),
		};
	}

	/**
	 * Name of a tab.
	 *
	 * @param string $tab Tab.
	 * @return string
	 */
	public static function tab_label( string $tab ): string {
		return match ( $tab ) {
			'addresses' => __( 'Addresses', 'sitechorus' ),
			'content'   => __( 'Content', 'sitechorus' ),
			'sources'   => __( 'Translation sources', 'sitechorus' ),
			'tools'     => __( 'Connected tools', 'sitechorus' ),
			'privacy'   => __( 'Data and privacy', 'sitechorus' ),
			default     => __( 'General', 'sitechorus' ),
		};
	}

	/**
	 * The tabs, after the intro: links, the current one marked.
	 *
	 * @param string $current Current tab.
	 */
	private static function render_tabs( string $current ): void {
		echo '<nav class="sc-tabs" aria-label="' . esc_attr__( 'Settings sections', 'sitechorus' ) . '">';

		foreach ( self::TABS as $tab ) {
			echo '<a href="' . esc_url( self::url( array( 'tab' => $tab ) ) ) . '"' . ( $tab === $current ? ' aria-current="page"' : '' ) . '>' . esc_html( self::tab_label( $tab ) ) . '</a>';
		}

		echo '</nav>';
	}

	/**
	 * Result notices after a redirect, the result of a source test, and
	 * the note that a save was refused.
	 */
	private static function render_notices(): void {
		Ui::result_notice(
			array(
				'saved'                    => array( 'success', __( 'Saved.', 'sitechorus' ) ),
				'disconnected'             => array( 'success', __( 'Disconnected. The tool can no longer use the account.', 'sitechorus' ) ),
				'removed'                  => array( 'success', __( 'The tool was removed and all its connections ended.', 'sitechorus' ) ),
				'unspar_disconnected'      => array( 'success', __( 'UnSpar is disconnected. Translations already in your site stay.', 'sitechorus' ) ),
				'unspar_cancelled'         => array( 'info', __( 'You cancelled in UnSpar. Nothing was connected.', 'sitechorus' ) ),
				'unspar_disconnected_here' => array( 'warning', __( 'UnSpar did not answer, so the connection is only removed here. It ends in UnSpar after 30 days without use, or remove it on UnSpar\'s Connected sites page.', 'sitechorus' ) ),
				'deepl_key_removed'        => array( 'success', __( 'SiteChorus forgot the DeepL key. Translations already in your site stay.', 'sitechorus' ) ),
			)
		);

		if ( 'deepl_key_saved' === Ui::query_arg( 'notice' ) && 'sources' === self::tab() ) {
			Ui::notice( 'success', DeepLCard::saved_sentence() );
		}

		if ( 'unspar_connected' === Ui::query_arg( 'notice' ) && 'sources' === self::tab() ) {
			$facts = ( new Connection() )->facts();

			if ( null !== $facts ) {
				Ui::notice( 'success', UnSparService::connected_sentence( $facts['team'], $facts['credits'] ) );
			}
		}

		$tested = SettingsSources::result();

		if ( null !== $tested ) {
			Ui::notice( $tested['ok'] ? 'success' : 'error', $tested['message'] );
		}

		if ( SettingsForm::failed() ) {
			Ui::notice( 'error', __( 'Nothing was saved. The marked fields below say why.', 'sitechorus' ) );
		}
	}

	/**
	 * The WP-CLI commands behind a tab, for the footer's command line. The
	 * other tabs name their API routes only.
	 *
	 * @param string $tab Tab.
	 * @return list<string>
	 */
	private static function commands( string $tab ): array {
		return match ( $tab ) {
			'sources' => array( 'wp sitechorus sources list', 'wp sitechorus sources test unspar' ),
			'privacy' => array( 'wp sitechorus export' ),
			default   => array(),
		};
	}

	/**
	 * The API routes behind a tab, for the footer's command line.
	 *
	 * @param string $tab Tab.
	 * @return list<string>
	 */
	private static function routes( string $tab ): array {
		$root = '/wp-json/sitechorus/v1';

		return match ( $tab ) {
			'sources' => array(
				'GET ' . $root . '/sources',
				'PATCH ' . $root . '/sources/<id>',
				'POST ' . $root . '/sources/<id>/test',
				'POST ' . $root . '/sources/unspar/connect',
				'DELETE ' . $root . '/sources/unspar/connection',
				'PATCH ' . $root . '/settings',
			),
			'tools'   => current_user_can( Capabilities::MANAGE )
				? array(
					'GET ' . $root . '/connections?user=all',
					'DELETE ' . $root . '/connections/<id>',
					'POST ' . $root . '/tokens',
					'GET ' . $root . '/oauth/clients',
					'DELETE ' . $root . '/oauth/clients/<id>',
				)
				: array(
					'GET ' . $root . '/connections',
					'DELETE ' . $root . '/connections/<id>',
				),
			'privacy' => array(
				'GET ' . $root . '/settings',
				'PATCH ' . $root . '/settings',
				'GET ' . $root . '/export',
			),
			default   => array(
				'GET ' . $root . '/settings',
				'PATCH ' . $root . '/settings',
			),
		};//end match
	}

	/**
	 * Address of the screen.
	 *
	 * @param array<string,string> $args Query arguments, such as `tab` and `notice`.
	 * @return string
	 */
	public static function url( array $args = array() ): string {
		return add_query_arg( array( 'page' => self::PAGE ) + $args, admin_url( 'admin.php' ) );
	}
}
