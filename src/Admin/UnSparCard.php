<?php
/**
 * The UnSpar card of Translation sources.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Settings\SettingsStore;
use SiteChorus\Sources\SourceService;
use SiteChorus\Sources\UnSpar\Address;
use SiteChorus\Sources\UnSpar\Connection;
use SiteChorus\Sources\UnSpar\UnSparService;
use SiteChorus\Sources\UnSpar\UnSparSource;

/**
 * The UnSpar card (`ux.md` 7.6) in the frame of Translation sources, in
 * one of its states: not connected, connected, connection ended, a copy
 * of the site (`other_site`), HTTPS missing, site and admin on different
 * hosts (`UnSparService::address_mismatch()`), and connected with a key; a
 * "No credits" callout comes from the stored facts while the source stays
 * ready. Everything shown comes from stored facts: loading the card never
 * contacts UnSpar. Its buttons are parts of the tab's one form, so they
 * work without JavaScript: "Connect UnSpar" (`sitechorus_unspar=connect`)
 * sends the browser to UnSpar in the same tab, "Save key"
 * (`sitechorus_unspar=key`) connects with a key, and "Check again" is the
 * source test. Quality and Monthly cap save with the tab's Save.
 * "Disconnect" opens its confirmation (`view=disconnect-unspar`).
 *
 * @phpstan-import-type Stored from Connection
 */
final class UnSparCard {

	public const DISCONNECT_VIEW = 'disconnect-unspar';

	public const DISCONNECT_NONCE_ACTION = 'sitechorus_unspar_disconnect';
	public const DISCONNECT_NONCE_FIELD  = 'sitechorus_unspar_disconnect_nonce';

	/**
	 * Render the card.
	 *
	 * @param array<string,mixed> $source  UnSpar as `GET /sources` describes it.
	 * @param string              $problem Sentence of an action of this request that failed, empty for none.
	 */
	public static function render( array $source, string $problem ): void {
		$service    = new UnSparService();
		$address    = $service->address();
		$reason     = is_string( $source['reason'] ?? null ) ? $source['reason'] : '';
		$connection = is_array( $source['connection'] ?? null ) ? $source['connection'] : null;
		$connected  = true === ( $source['ready'] ?? null ) && null !== $connection;
		$key        = $connected && Connection::KIND_KEY === ( $connection['kind'] ?? '' );

		echo '<section class="sc-card sc-card--pad sc-stack sc-source sc-unspar" aria-labelledby="sitechorus-source-unspar-title" data-sitechorus-unspar="' . esc_attr( $connected ? ( $key ? 'key' : 'connected' ) : ( '' === $reason ? 'not_connected' : $reason ) ) . '">';
		echo '<div class="sc-row sc-row--between"><h2 id="sitechorus-source-unspar-title">UnSpar</h2>';

		if ( $connected ) {
			Ui::pill( 'connected', $key ? __( 'Connected with a key', 'sitechorus' ) : __( 'Connected', 'sitechorus' ) );
		} elseif ( UnSparSource::REASON_NOT_CONNECTED === $reason ) {
			Ui::pill( 'hidden', __( 'Not connected', 'sitechorus' ) );
		} else {
			Ui::pill( 'broken', __( 'Connection ended', 'sitechorus' ) );
		}

		echo '</div>';

		if ( '' !== $problem ) {
			echo '<div class="sc-callout sc-callout--bad" role="alert" data-sitechorus-unspar-problem><p>' . esc_html( $problem ) . '</p></div>';
		}

		if ( $connected ) {
			self::render_connected( $source, $service->connection()->connection(), $key, $address );
		} elseif ( UnSparSource::REASON_CONNECTION_ENDED === $reason || UnSparSource::REASON_OTHER_SITE === $reason ) {
			self::render_ended( $source, $connection, $service, $reason );
		} else {
			self::render_not_connected( $source, $service, '' !== $problem );
		}

		echo '<p class="sc-muted sc-small">' . esc_html__( 'UnSpar gets the texts you translate, the texts around them and the field each one comes from, with your glossary and translation notes. It also gets the address, ID and type of their page and, for an update, the current translation. The texts of a page\'s images go along when they are included. An estimate sends all of this too.', 'sitechorus' ) . ' ';
		Ui::link( $address->url( '/terms' ), __( 'Terms', 'sitechorus' ), 'link', __( 'of UnSpar', 'sitechorus' ), false, true );
		echo ' <span aria-hidden="true">·</span> ';
		Ui::link( $address->url( '/privacy' ), __( 'Privacy', 'sitechorus' ), 'link', __( 'at UnSpar', 'sitechorus' ), false, true );
		echo '</p>';
		echo '</section>';
	}

	/**
	 * "Disconnect UnSpar?", the confirmation (`ux.md` 7.6). With JavaScript
	 * it opens as a dialog over the tab; without it, it is the page.
	 *
	 * @param array<string,mixed> $source UnSpar as `GET /sources` describes it.
	 */
	public static function render_disconnect( array $source ): void {
		$close = SettingsScreen::url( array( 'tab' => SettingsSources::TAB ) );
		$key   = Connection::KIND_KEY === ( is_array( $source['connection'] ?? null ) ? ( $source['connection']['kind'] ?? '' ) : '' );

		Ui::dialog_start( __( 'Disconnect UnSpar?', 'sitechorus' ), 'sitechorus-unspar-disconnect-title', $close );
		echo '<div class="sc-dialog-body"><p>' . esc_html__( 'Translations already in your site stay. Runs in progress stop. You can connect again any time.', 'sitechorus' ) . '</p>';

		if ( $key ) {
			echo '<p class="sc-muted">' . esc_html__( 'Forgets the key here and removes this site from your UnSpar team. The key stays valid in UnSpar.', 'sitechorus' ) . '</p>';
		}

		echo '</div>';
		echo '<form method="post" action="' . esc_url( $close ) . '" class="sc-dialog-foot">';
		SettingsForm::nonce( self::DISCONNECT_NONCE_ACTION, self::DISCONNECT_NONCE_FIELD );
		echo '<a class="button" href="' . esc_url( $close ) . '" data-sitechorus-dialog-close>' . esc_html__( 'Keep it connected', 'sitechorus' ) . '</a>';
		echo '<button type="submit" class="button button-primary">' . esc_html__( 'Disconnect', 'sitechorus' ) . '</button>';
		echo '</form>';
		Ui::dialog_end();
	}

	/**
	 * Not connected, HTTPS missing, or site and admin on different hosts:
	 * the last two offer only the key field, since the one-click connection
	 * cannot work there. When automatic updates stayed on after a
	 * disconnect, the card says that they wait, with "Turn off".
	 *
	 * @param array<string,mixed> $source  UnSpar.
	 * @param UnSparService       $service UnSpar service.
	 * @param bool                $failed  Whether a connect of this request failed ("Try again").
	 */
	private static function render_not_connected( array $source, UnSparService $service, bool $failed ): void {
		echo '<p class="sc-muted">' . esc_html__( 'Paid service by UnSpar. Translates your site and keeps translations up to date, with your glossary and translation memory, and a review pass with Standard. Free to start, then 1 credit per 2,000 words with Economy.', 'sitechorus' ) . '</p>';

		if ( true === ( $source['auto_update']['on'] ?? false ) ) {
			echo '<div class="sc-callout sc-callout--warn" data-sitechorus-unspar-auto-update-waiting><p>' . esc_html__( 'Automatic updates are on, but UnSpar is not connected. They wait until you connect again.', 'sitechorus' ) . '</p><div class="sc-row">';
			echo '<button type="submit" class="button" name="sitechorus_auto_update_off" value="' . esc_attr( UnSparSource::ID ) . '" formnovalidate>' . esc_html__( 'Turn off', 'sitechorus' ) . '<span class="screen-reader-text"> ' . esc_html__( 'automatic updates with UnSpar', 'sitechorus' ) . '</span></button>';
			echo '</div></div>';
		}

		if ( $service->https_missing() ) {
			echo '<p data-sitechorus-unspar-https>' . esc_html__( 'The one-click connection needs HTTPS. Paste a team API key instead.', 'sitechorus' ) . '</p>';
			self::render_key_field( __( 'Save key', 'sitechorus' ) );
			return;
		}

		if ( self::render_address_mismatch( $service ) ) {
			return;
		}

		echo '<div class="sc-row">';
		self::connect_button( $failed ? __( 'Try again', 'sitechorus' ) : __( 'Connect UnSpar', 'sitechorus' ) );
		echo '</div>';
		self::render_key_disclosure( __( 'Use a team API key instead', 'sitechorus' ), __( 'Save key', 'sitechorus' ) );
	}

	/**
	 * The connection ended, or belongs to another site address. "Connect
	 * again" only where the one-click connection can work.
	 *
	 * @param array<string,mixed>      $source     UnSpar.
	 * @param array<string,mixed>|null $connection Its connection.
	 * @param UnSparService            $service    UnSpar service.
	 * @param string                   $reason     `connection_ended` or `other_site`.
	 */
	private static function render_ended( array $source, ?array $connection, UnSparService $service, string $reason ): void {
		$stored = $service->connection();

		if ( UnSparSource::REASON_OTHER_SITE === $reason ) {
			$sentence = UnSparSource::other_site_sentence( is_string( $connection['site_url'] ?? null ) ? $connection['site_url'] : '' );
		} else {
			$ended    = $stored->ended();
			$sentence = __( 'The UnSpar connection ended.', 'sitechorus' ) . ' ' . ( null === $ended ? '' : UnSparSource::ended_reason( $ended ) ) . ' ' . __( 'Translations already in your site stay.', 'sitechorus' );
		}

		echo '<div class="sc-callout sc-callout--bad" data-sitechorus-unspar-ended><p>' . esc_html( trim( (string) preg_replace( '/\s+/', ' ', $sentence ) ) ) . '</p>';

		if ( ! $service->https_missing() && null === $service->address_mismatch() ) {
			echo '<div class="sc-row">';
			self::connect_button( __( 'Connect again', 'sitechorus' ) );
			echo '</div>';
		}

		echo '</div>';

		$team = is_string( $source['team'] ?? null ) ? $source['team'] : '';

		if ( '' !== $team ) {
			/* translators: %s: UnSpar team name. */
			echo '<p class="sc-muted">' . esc_html( sprintf( __( 'Last connected to UnSpar (%s).', 'sitechorus' ), $team ) ) . '</p>';
		}

		// Automatic updates stay on while the connection is down, so they can be turned off here.
		if ( true === ( $source['auto_update']['on'] ?? false ) ) {
			SettingsSources::render_auto_update( $source );
		}

		if ( $service->https_missing() ) {
			echo '<p data-sitechorus-unspar-https>' . esc_html__( 'The one-click connection needs HTTPS. Paste a team API key instead.', 'sitechorus' ) . '</p>';
			self::render_key_field( __( 'Save key', 'sitechorus' ) );
			return;
		}

		if ( self::render_address_mismatch( $service ) ) {
			return;
		}

		self::render_key_disclosure( __( 'Use a team API key instead', 'sitechorus' ), __( 'Save key', 'sitechorus' ) );
	}

	/**
	 * Site and admin on different hosts: UnSpar refuses such a site after
	 * the approval, so the card names both hosts and offers the key field
	 * instead of a button that would fail. Never asks to change WordPress's
	 * addresses.
	 *
	 * @param UnSparService $service UnSpar service.
	 * @return bool Whether the hosts differ, so the state was shown.
	 */
	private static function render_address_mismatch( UnSparService $service ): bool {
		$mismatch = $service->address_mismatch();

		if ( null === $mismatch ) {
			return false;
		}

		echo '<p data-sitechorus-unspar-address>' . esc_html( UnSparService::address_sentence( $mismatch ) ) . '</p>';
		self::render_key_field( __( 'Save key', 'sitechorus' ) );

		return true;
	}

	/**
	 * Connected, by OAuth or with a key.
	 *
	 * @param array<string,mixed> $source  UnSpar.
	 * @param array|null          $stored  The stored connection.
	 * @phpstan-param Stored|null $stored
	 * @param bool                $key     Whether it is a key connection.
	 * @param Address             $address UnSpar's address.
	 */
	private static function render_connected( array $source, ?array $stored, bool $key, Address $address ): void {
		$team    = is_string( $source['team'] ?? null ) ? $source['team'] : '';
		$credits = is_int( $source['credits'] ?? null ) ? $source['credits'] : null;
		$free    = is_array( $source['allowance_words'] ?? null ) ? $source['allowance_words'] : null;
		$usage   = is_array( $source['usage_this_month'] ?? null ) ? $source['usage_this_month'] : null;

		echo '<p>' . esc_html( $key ? UnSparService::connected_sentence( $team, null ) : self::connected_by( $team, $stored ) ) . '</p>';

		echo '<div class="sc-stats sc-unspar-facts" role="group" aria-label="' . esc_attr__( 'UnSpar account', 'sitechorus' ) . '">';
		self::stat( null === $credits ? '–' : number_format_i18n( $credits ), _n( 'credit', 'credits', $credits ?? 0, 'sitechorus' ) );

		if ( null !== $free && is_int( $free['total'] ?? null ) && $free['total'] > 0 ) {
			$left = is_int( $free['left'] ?? null ) ? $free['left'] : 0;
			self::stat( number_format_i18n( $left ), _n( 'free word left', 'free words left', $left, 'sitechorus' ) );
		}

		if ( null !== $usage ) {
			$words = is_int( $usage['words'] ?? null ) ? $usage['words'] : 0;
			$spent = is_int( $usage['credits'] ?? null ) ? $usage['credits'] : 0;
			/* translators: %s: Credits, such as "7 credits". */
			self::stat( number_format_i18n( $words ), sprintf( __( 'words this month · %s', 'sitechorus' ), Labels::amount( $spent, 'credits' ) ) );
		}

		echo '</div>';

		echo '<div class="sc-row sc-unspar-checked"><span class="sc-muted">' . esc_html( self::checked( $source['checked_at'] ?? null ) ) . '</span>';
		echo '<button type="submit" class="button" name="sitechorus_test" value="' . esc_attr( UnSparSource::ID ) . '" formnovalidate>' . esc_html__( 'Check again', 'sitechorus' ) . '<span class="screen-reader-text"> UnSpar</span></button></div>';

		if ( Connection::ALLOWANCE_UNDER_REVIEW === ( $source['allowance_state'] ?? null ) ) {
			// Never "free to start" next to "no credits": UnSpar holds the free start for its check.
			echo '<div class="sc-callout sc-callout--info" data-sitechorus-unspar-free-start-review><p>' . esc_html( UnSparSource::free_start_review_sentence() ) . '</p><div class="sc-row">';
			Ui::link( $address->url( '/credits/purchase' ), __( 'Buy credits', 'sitechorus' ), 'secondary', '', false, true );
			echo '</div></div>';
		} elseif ( 0 === $credits && ( null === $free || 0 === ( $free['left'] ?? 0 ) ) ) {
			echo '<div class="sc-callout sc-callout--warn" data-sitechorus-unspar-no-credits><p>';
			/* translators: %s: UnSpar team name. */
			echo esc_html( sprintf( __( '%s has no UnSpar credits left. Buy more before your next run with UnSpar.', 'sitechorus' ), $team ) );
			echo '</p><div class="sc-row">';
			Ui::link( $address->url( '/credits/purchase' ), __( 'Buy credits', 'sitechorus' ), 'secondary', '', false, true );
			echo '</div></div>';
		}

		self::render_quality( $source );
		self::render_glossary();
		self::render_cap( $source );
		SettingsSources::render_auto_update( $source );

		if ( $key ) {
			self::render_key_disclosure( __( 'Replace key', 'sitechorus' ), __( 'Save key', 'sitechorus' ) );
		}

		echo '<div class="sc-row">';
		Ui::link( $address->url( '/dashboard' ), __( 'Open UnSpar', 'sitechorus' ), 'link', '', false, true );
		echo '<span class="sc-grow"></span>';
		echo '<a class="button-link button-link-delete" href="' . esc_url(
			SettingsScreen::url(
				array(
					'tab'  => SettingsSources::TAB,
					'view' => self::DISCONNECT_VIEW,
				)
			)
		) . '" data-sitechorus-dialog aria-haspopup="dialog">' . esc_html__( 'Disconnect', 'sitechorus' ) . '<span class="screen-reader-text"> UnSpar</span></a>';
		echo '</div>';

		if ( $key ) {
			echo '<p class="sc-muted sc-small">' . esc_html__( 'Disconnect forgets the key here and removes this site from your UnSpar team. The key stays valid in UnSpar.', 'sitechorus' ) . '</p>';
		}
	}

	/**
	 * "Glossary: 12 terms from Settings → General are shared with UnSpar."
	 * Runs send the site's glossary with every request; nothing is copied
	 * into UnSpar's own glossary of the site.
	 */
	private static function render_glossary(): void {
		$terms = count( ( new SettingsStore() )->get()->glossary );

		if ( $terms > 0 ) {
			/* translators: %s: Number of glossary terms. */
			echo '<p class="sc-muted" data-sitechorus-unspar-glossary>' . esc_html( sprintf( _n( 'Glossary: %s term from Settings → General is shared with UnSpar.', 'Glossary: %s terms from Settings → General are shared with UnSpar.', $terms, 'sitechorus' ), number_format_i18n( $terms ) ) ) . '</p>';
		}
	}

	/**
	 * "Connected to UnSpar (Birkenhof) by Lena Hartmann on 7 November.": the
	 * person and the day both come from this site's own record of the
	 * connection (`connected_at`, written when the site connected), the day
	 * in the site's timezone. UnSpar's approval time (`approved_at`, which
	 * `GET /sources` reports) can fall on another day. The team's name
	 * stands in parentheses, never next to the word "team".
	 *
	 * @param string     $team   Team name.
	 * @param array|null $stored The stored connection.
	 * @phpstan-param Stored|null $stored
	 * @return string
	 */
	public static function connected_by( string $team, ?array $stored ): string {
		$user = null !== $stored && $stored['user_id'] > 0 ? get_userdata( $stored['user_id'] ) : false;
		$when = null !== $stored && '' !== $stored['connected_at'] ? strtotime( $stored['connected_at'] ) : false;
		$by   = false === $user ? '' : $user->display_name;
		$date = false === $when ? '' : (string) wp_date( 'j F', $when );

		if ( '' === $by || '' === $date ) {
			return UnSparService::connected_sentence( $team, null );
		}

		/* translators: 1: UnSpar team name, 2: Person's name, 3: Date, such as "7 November". */
		return sprintf( __( 'Connected to UnSpar (%1$s) by %2$s on %3$s.', 'sitechorus' ), $team, $by, $date );
	}

	/**
	 * "Checked 5 minutes ago".
	 *
	 * @param mixed $checked_at ISO time of the last read.
	 * @return string
	 */
	private static function checked( mixed $checked_at ): string {
		$time = is_string( $checked_at ) ? strtotime( $checked_at ) : false;

		if ( false === $time ) {
			return __( 'Not checked yet', 'sitechorus' );
		}

		$seconds = max( 0, time() - $time );

		return $seconds < MINUTE_IN_SECONDS
			? __( 'Checked just now', 'sitechorus' )
			/* translators: %s: Time span, such as "5 minutes". */
			: sprintf( __( 'Checked %s ago', 'sitechorus' ), human_time_diff( $time, time() ) );
	}

	/**
	 * One fact: a number and what it counts.
	 *
	 * @param string $value Number.
	 * @param string $label What it counts.
	 */
	private static function stat( string $value, string $label ): void {
		echo '<div class="sc-stat"><b class="sc-num">' . esc_html( $value ) . '</b><span>' . esc_html( $label ) . '</span></div>';
	}

	/**
	 * "Quality": economy or standard.
	 *
	 * @param array<string,mixed> $source UnSpar.
	 */
	private static function render_quality( array $source ): void {
		$submitted = SettingsForm::submitted( SettingsSources::TAB );
		$quality   = is_string( $submitted['unspar_quality'] ?? null ) ? $submitted['unspar_quality'] : ( is_string( $source['quality'] ?? null ) ? $source['quality'] : UnSparSource::DEFAULT_QUALITY );

		echo '<div class="sc-field"><span class="sc-label" aria-hidden="true">' . esc_html__( 'Quality', 'sitechorus' ) . '</span>';
		SettingsForm::choices(
			'unspar_quality',
			__( 'Quality', 'sitechorus' ),
			array(
				array(
					'value' => 'economy',
					'title' => SourceService::quality_label( 'economy' ),
					'help'  => __( 'One pass. 1 credit per 2,000 words.', 'sitechorus' ),
				),
				array(
					'value' => 'standard',
					'title' => SourceService::quality_label( 'standard' ),
					'help'  => __( 'Adds a review pass. 1 credit per 1,000 words.', 'sitechorus' ),
				),
			),
			$quality,
			'',
			SettingsForm::error( SettingsSources::TAB, 'quality.unspar' )
		);
		echo '</div>';
	}

	/**
	 * "Monthly cap" in credits.
	 *
	 * @param array<string,mixed> $source UnSpar.
	 */
	private static function render_cap( array $source ): void {
		$submitted = SettingsForm::submitted( SettingsSources::TAB );
		$sent      = is_array( $submitted['monthly_cap'] ?? null ) ? $submitted['monthly_cap'] : array();
		$usage     = is_array( $source['usage'] ?? null ) ? $source['usage'] : array();
		$cap       = is_string( $sent[ UnSparSource::ID ] ?? null ) ? $sent[ UnSparSource::ID ] : ( is_int( $usage['cap'] ?? null ) ? (string) $usage['cap'] : '' );

		SettingsForm::input(
			'monthly_cap[' . UnSparSource::ID . ']',
			SettingsForm::id( 'source', UnSparSource::ID, 'cap' ),
			__( 'Monthly cap', 'sitechorus' ),
			$cap,
			array(
				'type'       => 'number',
				'help'       => __( 'In credits. Leave it empty for no cap.', 'sitechorus' ),
				'error'      => SettingsForm::error( SettingsSources::TAB, 'monthly_cap.' . UnSparSource::ID ),
				'attributes' => array(
					'min'       => '0',
					'step'      => '1',
					'inputmode' => 'numeric',
					'class'     => 'small-text',
				),
			)
		);
	}

	/**
	 * "Connect UnSpar": a button of the tab's form that sends the browser
	 * to UnSpar in the same tab. The tab's Save stays its one filled button.
	 *
	 * @param string $label Label.
	 */
	private static function connect_button( string $label ): void {
		echo '<button type="submit" class="button" name="sitechorus_unspar" value="connect" formnovalidate data-sitechorus-unspar-connect>' . esc_html( $label ) . '</button>';
	}

	/**
	 * The key field behind a disclosure.
	 *
	 * @param string $summary Disclosure.
	 * @param string $save    Button.
	 */
	private static function render_key_disclosure( string $summary, string $save ): void {
		$open = '' !== SettingsForm::error( SettingsSources::TAB, 'unspar.api_key' );

		echo '<details class="sc-more sc-unspar-key"' . ( $open ? ' open' : '' ) . '><summary>' . esc_html( $summary ) . '</summary><div class="sc-more-body sc-stack">';
		self::render_key_field( $save );
		echo '</div></details>';
	}

	/**
	 * The key field with "Save key". The key is write-only: the field is
	 * never filled in again.
	 *
	 * @param string $save Button.
	 */
	private static function render_key_field( string $save ): void {
		SettingsForm::input(
			'unspar_api_key',
			'sitechorus-unspar-api-key',
			__( 'Team API key', 'sitechorus' ),
			'',
			array(
				'type'       => 'password',
				'help'       => __( 'For sites without HTTPS, or when your team manages keys centrally. Create it with the "Translations (SiteChorus)" preset in UnSpar. Stored encrypted on your server and never shown again.', 'sitechorus' ),
				'error'      => SettingsForm::error( SettingsSources::TAB, 'unspar.api_key' ),
				// Saved by its own button, never by the tab's Save.
				'attributes' => array(
					'autocomplete'               => 'off',
					'spellcheck'                 => 'false',
					'data-sitechorus-own-button' => '1',
				),
			)
		);
		echo '<div class="sc-row"><button type="submit" class="button" name="sitechorus_unspar" value="key" formnovalidate>' . esc_html( $save ) . '</button></div>';
	}
}
