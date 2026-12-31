<?php
/**
 * Settings → Data and privacy.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Settings\Settings;
use SiteChorus\Settings\SettingsService;

/**
 * The Data and privacy tab: "What SiteChorus stores", with the docs, and
 * "Export" (`ExportDownload`), a form of its own, then in the tab's form
 * with its Save: "Keep activity for" (`keep_activity`), "Keep old change
 * records for" (`keep_old_change_records`) and "When the plugin is deleted"
 * (`delete_data_on_uninstall`), one switch.
 */
final class SettingsPrivacy {

	public const TAB = 'privacy';

	/**
	 * Handle the tab's form: how long activity and old change records are
	 * kept, and "When the plugin is deleted". The nonce and the capability
	 * are checked before the form is read.
	 *
	 * @return string|null Address to redirect to, null to render the screen.
	 */
	public static function handle(): ?string {
		if ( ! isset( $_POST[ SettingsForm::nonce_field( self::TAB ) ] ) ) {
			return null;
		}

		check_admin_referer( SettingsForm::nonce_action( self::TAB ), SettingsForm::nonce_field( self::TAB ) );

		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			SettingsForm::refuse();
		}

		$submitted = array();

		foreach ( array( 'keep_activity', 'keep_old_change_records' ) as $field ) {
			if ( isset( $_POST[ $field ] ) ) {
				$submitted[ $field ] = sanitize_text_field( wp_unslash( $_POST[ $field ] ) );
			}
		}

		$submitted['delete_data_on_uninstall'] = isset( $_POST['delete_data_on_uninstall'] );

		if ( ! SettingsForm::complete( self::TAB, $submitted, isset( $_POST['settings_complete'] ) ) ) {
			return null;
		}

		return SettingsForm::save( self::TAB, $submitted, $submitted );
	}

	/**
	 * Render the tab.
	 */
	public static function render(): void {
		$settings = ( new SettingsService() )->get( Actor::current() );

		self::render_stored();
		ExportDownload::render_card();
		SettingsForm::open( self::TAB );
		self::render_keep_activity( $settings );
		self::render_keep_change_records( $settings );
		self::render_uninstall( $settings );
		SettingsForm::close( self::TAB );
	}

	/**
	 * "What SiteChorus stores": a short list and the docs.
	 */
	private static function render_stored(): void {
		Ui::padded_card_start( __( 'What SiteChorus stores', 'sitechorus' ), 'sitechorus-settings-stored-title' );
		echo '<ul class="sc-settings-list">';

		foreach ( array(
			__( 'Your languages and their settings', 'sitechorus' ),
			__( 'Which pages are translations of each other', 'sitechorus' ),
			__( 'Copies of originals and translations, to show what changed', 'sitechorus' ),
			__( 'Translation runs and their estimates', 'sitechorus' ),
			__( 'Activity: who changed what, and when', 'sitechorus' ),
			__( 'Connected tools and personal access tokens, kept only in a form that cannot be turned back, so nobody can read them from the site', 'sitechorus' ),
			__( 'When you add a DeepL key: the key, encrypted with your site\'s security keys, and how much of your DeepL plan is used. Deleting the plugin always forgets it.', 'sitechorus' ),
			__( 'When you connect UnSpar: the team, its credits and this month\'s use, who connected it, and the sign-in to UnSpar, encrypted with your site\'s security keys. Deleting the plugin always forgets it.', 'sitechorus' ),
		) as $item ) {
			echo '<li>' . esc_html( $item ) . '</li>';
		}

		echo '</ul><p>';
		Ui::link( Ui::DOCS_URL, __( 'Read more in the docs', 'sitechorus' ), 'link', '', false, true );
		echo '</p>';
		Ui::card_end();
	}

	/**
	 * "Keep activity for": how long Activity keeps an entry. The card's
	 * title names the select, so its label is for screen readers only.
	 *
	 * @param array<string,mixed> $settings Settings as `GET /settings` returns them.
	 */
	private static function render_keep_activity( array $settings ): void {
		Ui::padded_card_start( __( 'Keep activity for', 'sitechorus' ), 'sitechorus-settings-keep-activity-title' );
		SettingsForm::select(
			'keep_activity',
			'sitechorus-keep-activity',
			__( 'Keep activity for', 'sitechorus' ),
			array(
				'90_days' => __( '90 days', 'sitechorus' ),
				'1_year'  => __( '1 year', 'sitechorus' ),
				'2_years' => __( '2 years', 'sitechorus' ),
				'forever' => __( 'Forever', 'sitechorus' ),
			),
			self::chosen( $settings, 'keep_activity', Settings::KEEP_ACTIVITY_DEFAULT ),
			__( 'Older entries are deleted once a day. The records of who erased personal data and who changed rights are kept.', 'sitechorus' ),
			SettingsForm::error( self::TAB, 'keep_activity' ),
			true
		);
		Ui::card_end();
	}

	/**
	 * "Keep old change records for": how long the copy of an original that a
	 * newer copy replaced is kept.
	 *
	 * @param array<string,mixed> $settings Settings as `GET /settings` returns them.
	 */
	private static function render_keep_change_records( array $settings ): void {
		Ui::padded_card_start( __( 'Keep old change records for', 'sitechorus' ), 'sitechorus-settings-keep-change-records-title' );
		SettingsForm::select(
			'keep_old_change_records',
			'sitechorus-keep-old-change-records',
			__( 'Keep old change records for', 'sitechorus' ),
			array(
				'3_months' => __( '3 months', 'sitechorus' ),
				'1_year'   => __( '1 year', 'sitechorus' ),
				'forever'  => __( 'Forever', 'sitechorus' ),
			),
			self::chosen( $settings, 'keep_old_change_records', Settings::KEEP_OLD_CHANGE_RECORDS_DEFAULT ),
			__( 'SiteChorus keeps a copy of each translation\'s original as it was when the translation was last brought up to date, to show what changed since. This is about older copies; the current one is always kept.', 'sitechorus' ),
			SettingsForm::error( self::TAB, 'keep_old_change_records' ),
			true
		);
		Ui::card_end();
	}

	/**
	 * The value a select shows: what a refused form sent, else the stored
	 * setting.
	 *
	 * @param array<string,mixed> $settings Settings as `GET /settings` returns them.
	 * @param string              $field    Field.
	 * @param string              $fallback Default.
	 * @return string
	 */
	private static function chosen( array $settings, string $field, string $fallback ): string {
		$submitted = SettingsForm::submitted( self::TAB );

		if ( is_string( $submitted[ $field ] ?? null ) ) {
			return $submitted[ $field ];
		}

		return is_string( $settings[ $field ] ?? null ) ? $settings[ $field ] : $fallback;
	}

	/**
	 * "When the plugin is deleted": one switch, off by default, whose help
	 * says what it deletes and what stays.
	 *
	 * @param array<string,mixed> $settings Settings as `GET /settings` returns them.
	 */
	private static function render_uninstall( array $settings ): void {
		$submitted = SettingsForm::submitted( self::TAB );
		$delete    = is_bool( $submitted['delete_data_on_uninstall'] ?? null ) ? $submitted['delete_data_on_uninstall'] : true === ( $settings['delete_data_on_uninstall'] ?? false );

		Ui::padded_card_start( __( 'When the plugin is deleted', 'sitechorus' ), 'sitechorus-settings-uninstall-title' );
		SettingsForm::checkbox(
			'delete_data_on_uninstall',
			'sitechorus-delete-data-on-uninstall',
			__( 'Delete all SiteChorus data when the plugin is deleted', 'sitechorus' ),
			$delete,
			__( 'Translations stay as normal pages. Only SiteChorus\'s own tables, settings and links between versions are deleted. Deactivating the plugin deletes nothing.', 'sitechorus' ),
			SettingsForm::error( self::TAB, 'delete_data_on_uninstall' )
		);
		Ui::card_end();
	}
}
