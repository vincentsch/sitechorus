<?php
/**
 * DeepL's card under Settings → Translation sources.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Sources\DeepL\Account;
use SiteChorus\Sources\DeepL\DeepLSource;

/**
 * DeepL's card (`ux.md` 5.14), in the registry's order and with the same
 * weight as the others:
 *
 * - Without a key: the "DeepL API key" field with its own "Save key"
 *   button. Only DeepL can check a key, so it is saved on its own: with the
 *   tab's Save, a refused key would arrive after the other changes were
 *   saved. A refused key marks the field; the key is never written back
 *   into the page.
 * - With a key: "Saved key ending in 3f9a (DeepL API Free)", the plan's use
 *   as DeepL last counted it, "Test", the monthly cap in characters,
 *   automatic updates, which notes DeepL follows per language, "Replace
 *   key" and "Remove key", which asks once, in place.
 * - A key DeepL refused or SiteChorus can no longer read: one sentence and
 *   "Replace key".
 *
 * Rendering reads stored facts only; nothing here contacts DeepL.
 */
final class DeepLCard {

	/**
	 * DeepL's terms and privacy policy.
	 */
	public const TERMS_URL   = 'https://www.deepl.com/pro-license';
	public const PRIVACY_URL = 'https://www.deepl.com/privacy';

	/**
	 * The card.
	 *
	 * @param array<string,mixed> $source DeepL as `GET /sources` describes it.
	 */
	public static function render( array $source ): void {
		$key   = is_array( $source['key'] ?? null ) ? $source['key'] : array();
		$state = is_string( $key['state'] ?? null ) ? $key['state'] : Account::KEY_NONE;

		echo '<section class="sc-card sc-card--pad sc-stack sc-source sc-deepl" aria-labelledby="sitechorus-source-deepl-title" data-sitechorus-deepl="' . esc_attr( $state ) . '">';
		echo '<div class="sc-row sc-row--between"><h2 id="sitechorus-source-deepl-title">DeepL</h2>';

		if ( Account::KEY_OK === $state ) {
			Ui::pill( 'connected', __( 'Ready', 'sitechorus' ) );
		} elseif ( Account::KEY_NONE === $state ) {
			Ui::pill( 'hidden', __( 'Not set up', 'sitechorus' ) );
		} else {
			Ui::pill( 'broken', __( 'Key not working', 'sitechorus' ) );
		}

		echo '</div>';

		if ( Account::KEY_OK === $state ) {
			self::render_saved( $source, $key );
		} elseif ( Account::KEY_NONE === $state ) {
			self::render_no_key( $source );
		} else {
			self::render_broken( $source, $state );
		}

		echo '<p class="sc-muted sc-small">' . esc_html__( 'DeepL gets the texts you translate and the title of their page, with your glossary and translation notes. The texts of a page\'s images go along when they are included.', 'sitechorus' ) . ' ';
		Ui::link( self::TERMS_URL, __( 'Terms', 'sitechorus' ), 'link', __( 'of DeepL', 'sitechorus' ), false, true );
		echo ' <span aria-hidden="true">·</span> ';
		Ui::link( self::PRIVACY_URL, __( 'Privacy', 'sitechorus' ), 'link', __( 'at DeepL', 'sitechorus' ), false, true );
		echo '</p>';
		echo '</section>';
	}

	/**
	 * The sentence after a key was saved, from what its check stored:
	 * "DeepL accepted the key. 480,000 characters left on your DeepL plan."
	 *
	 * @return string
	 */
	public static function saved_sentence(): string {
		$usage = ( new Account() )->usage();

		if ( null === $usage ) {
			return __( 'DeepL accepted the key.', 'sitechorus' );
		}

		if ( ! Account::has_limit( $usage['limit'] ) ) {
			return __( 'DeepL accepted the key. Your DeepL plan has no character limit.', 'sitechorus' );
		}

		return sprintf(
			/* translators: %s: Number of characters, such as "480,000 characters". */
			__( 'DeepL accepted the key. %s left on your DeepL plan.', 'sitechorus' ),
			DeepLSource::characters( max( 0, $usage['limit'] - $usage['used'] ) )
		);
	}

	/**
	 * No key saved: what DeepL is, automatic updates that wait, and the key
	 * field.
	 *
	 * @param array<string,mixed> $source DeepL.
	 */
	private static function render_no_key( array $source ): void {
		echo '<p class="sc-muted">' . esc_html__( 'Translates with your own DeepL API key, Free or paid. DeepL counts the characters of each run against your DeepL plan.', 'sitechorus' ) . '</p>';

		if ( true === ( $source['auto_update']['on'] ?? false ) ) {
			echo '<div class="sc-callout sc-callout--warn" data-sitechorus-deepl-auto-update-waiting><p>' . esc_html__( 'Automatic updates are on, but no DeepL key is saved. They wait until you add one.', 'sitechorus' ) . '</p><div class="sc-row">';
			echo '<button type="submit" class="button" name="sitechorus_auto_update_off" value="' . esc_attr( DeepLSource::ID ) . '" formnovalidate>' . esc_html__( 'Turn off', 'sitechorus' ) . '<span class="screen-reader-text"> ' . esc_html__( 'automatic updates with DeepL', 'sitechorus' ) . '</span></button>';
			echo '</div></div>';
		}

		self::render_key_field( __( 'Save key', 'sitechorus' ) );
	}

	/**
	 * A key DeepL refused, or SiteChorus can no longer read: one sentence
	 * and "Replace key". Automatic updates that are on stay, so they can be
	 * turned off.
	 *
	 * @param array<string,mixed> $source DeepL.
	 * @param string              $state  `refused` or `unreadable`.
	 */
	private static function render_broken( array $source, string $state ): void {
		echo '<div class="sc-callout sc-callout--bad" data-sitechorus-deepl-key-problem><p>' . esc_html( Account::KEY_UNREADABLE === $state ? __( 'SiteChorus can no longer read the saved DeepL key.', 'sitechorus' ) : __( 'DeepL no longer accepts the saved key.', 'sitechorus' ) ) . '</p></div>';

		if ( true === ( $source['auto_update']['on'] ?? false ) ) {
			SettingsSources::render_auto_update( $source );
		}

		self::render_key_field( __( 'Replace key', 'sitechorus' ) );
	}

	/**
	 * A key DeepL accepted: the key, the plan's use, Test, the cap,
	 * automatic updates, the notes DeepL follows, "Replace key" and "Remove
	 * key".
	 *
	 * @param array<string,mixed> $source DeepL.
	 * @param array<string,mixed> $key    The saved key's facts.
	 */
	private static function render_saved( array $source, array $key ): void {
		$ends = is_string( $key['ends_with'] ?? null ) ? $key['ends_with'] : '';

		echo '<p data-sitechorus-deepl-key>' . esc_html(
			Account::PLAN_FREE === ( $key['plan'] ?? null )
				/* translators: %s: The last four characters of the key. */
				? sprintf( __( 'Saved key ending in %s (DeepL API Free)', 'sitechorus' ), $ends )
				/* translators: %s: The last four characters of the key. */
				: sprintf( __( 'Saved key ending in %s', 'sitechorus' ), $ends )
		) . '</p>';

		$use = self::use_line( is_array( $source['plan_usage'] ?? null ) ? $source['plan_usage'] : null );

		echo '<div class="sc-row sc-deepl-use"><span class="sc-muted" data-sitechorus-deepl-use>' . esc_html( $use ) . '</span>';
		echo '<button type="submit" class="button" name="sitechorus_test" value="' . esc_attr( DeepLSource::ID ) . '" formnovalidate>' . esc_html__( 'Test', 'sitechorus' ) . '<span class="screen-reader-text"> DeepL</span></button></div>';

		// Anyone who may translate can start runs on the plan an administrator pasted a key for, so a missing cap is worth a word.
		if ( ! is_int( $source['usage']['cap'] ?? null ) ) {
			$name = is_string( $source['label'] ?? null ) ? $source['label'] : 'DeepL';

			/* translators: %s: Source name, such as "UnSpar". */
			echo '<p data-sitechorus-deepl-cap>' . esc_html( sprintf( __( 'No monthly cap is set for %s.', 'sitechorus' ), $name ) ) . ' ';
			/* translators: %s: Source name, such as "UnSpar". */
			Ui::link( '#' . SettingsForm::id( 'source', DeepLSource::ID, 'cap' ), __( 'Set a cap', 'sitechorus' ), 'link', sprintf( _x( 'for %s', 'the monthly cap of a translation source', 'sitechorus' ), $name ) );
			echo '</p>';
		}

		SettingsSources::render_cap( $source );
		SettingsSources::render_auto_update( $source );
		self::render_notes( $source );

		$open = '' !== SettingsForm::error( SettingsSources::TAB, 'deepl.api_key' );

		echo '<details class="sc-more sc-deepl-replace"' . ( $open ? ' open' : '' ) . '><summary>' . esc_html__( 'Replace key', 'sitechorus' ) . '</summary><div class="sc-more-body sc-stack">';
		self::render_key_field( __( 'Save key', 'sitechorus' ) );
		echo '</div></details>';

		echo '<details class="sc-more sc-deepl-remove" data-sitechorus-deepl-remove><summary>' . esc_html__( 'Remove key', 'sitechorus' ) . '</summary><div class="sc-more-body sc-stack">';
		echo '<p>' . esc_html__( 'SiteChorus forgets the key. Glossaries it made in your DeepL account stay there. Translations already in the site stay.', 'sitechorus' ) . '</p>';
		echo '<div class="sc-row"><button type="submit" class="button sc-danger" name="sitechorus_deepl" value="remove" formnovalidate>' . esc_html__( 'Remove key', 'sitechorus' ) . '</button></div>';
		echo '</div></details>';
	}

	/**
	 * The plan's use as DeepL last counted it: "480,000 of 500,000
	 * characters left, checked 5 minutes ago."
	 *
	 * @param array<string,mixed>|null $usage `plan_usage` of the source.
	 * @return string
	 */
	public static function use_line( ?array $usage ): string {
		if ( null === $usage ) {
			return __( 'Not checked yet.', 'sitechorus' );
		}

		$checked = self::checked( $usage['checked_at'] ?? null );

		if ( ! is_int( $usage['limit'] ?? null ) ) {
			/* translators: %s: When it was checked, such as "5 minutes ago". */
			return sprintf( __( 'Your DeepL plan has no character limit, checked %s.', 'sitechorus' ), $checked );
		}

		$left = is_int( $usage['left'] ?? null ) ? $usage['left'] : 0;

		return sprintf(
			/* translators: 1: Characters left, such as "480,000", 2: The plan's limit, such as "500,000 characters", 3: When it was checked, such as "5 minutes ago". */
			__( '%1$s of %2$s left, checked %3$s.', 'sitechorus' ),
			number_format_i18n( $left ),
			DeepLSource::characters( $usage['limit'] ),
			$checked
		);
	}

	/**
	 * Which notes DeepL follows, one line per language.
	 *
	 * @param array<string,mixed> $source DeepL.
	 */
	private static function render_notes( array $source ): void {
		$notes = is_array( $source['notes'] ?? null ) ? $source['notes'] : ( is_object( $source['notes'] ?? null ) ? get_object_vars( $source['notes'] ) : array() );

		if ( array() === $notes ) {
			return;
		}

		echo '<div class="sc-stack" data-sitechorus-deepl-notes><span class="sc-label">' . esc_html__( 'Your notes', 'sitechorus' ) . '</span><ul class="sc-settings-list">';

		foreach ( $notes as $edition => $facts ) {
			if ( is_array( $facts ) && is_string( $facts['sentence'] ?? null ) && '' !== $facts['sentence'] ) {
				echo '<li data-sitechorus-deepl-note="' . esc_attr( (string) $edition ) . '">' . esc_html( $facts['sentence'] ) . '</li>';
			}
		}

		echo '</ul></div>';
	}

	/**
	 * "5 minutes ago", "just now".
	 *
	 * @param mixed $checked_at ISO time.
	 * @return string
	 */
	private static function checked( mixed $checked_at ): string {
		$time = is_string( $checked_at ) ? strtotime( $checked_at ) : false;

		if ( false === $time ) {
			return __( 'at an unknown time', 'sitechorus' );
		}

		$seconds = max( 0, time() - $time );

		return $seconds < MINUTE_IN_SECONDS
			? __( 'just now', 'sitechorus' )
			/* translators: %s: Time span, such as "5 minutes". */
			: sprintf( __( '%s ago', 'sitechorus' ), human_time_diff( $time, time() ) );
	}

	/**
	 * The key field with its own button. The key is write-only: the field
	 * is never filled in again.
	 *
	 * @param string $save Button.
	 */
	private static function render_key_field( string $save ): void {
		SettingsForm::input(
			'deepl_api_key',
			'sitechorus-deepl-api-key',
			__( 'DeepL API key', 'sitechorus' ),
			'',
			array(
				'type'       => 'password',
				'help'       => __( 'Find it in your DeepL account under API keys. Free and paid keys both work.', 'sitechorus' ),
				'error'      => SettingsForm::error( SettingsSources::TAB, 'deepl.api_key' ),
				// Saved by its own button, never by the tab's Save.
				'attributes' => array(
					'autocomplete'               => 'off',
					'spellcheck'                 => 'false',
					'data-sitechorus-own-button' => '1',
				),
			)
		);
		echo '<div class="sc-row"><button type="submit" class="button" name="sitechorus_deepl" value="key" formnovalidate>' . esc_html( $save ) . '</button></div>';
	}
}
