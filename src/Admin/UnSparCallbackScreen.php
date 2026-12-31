<?php
/**
 * Where UnSpar sends the person back.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Security\Actor;
use SiteChorus\Storage\JobsTable;
use SiteChorus\Sources\UnSpar\Connection;
use SiteChorus\Sources\UnSpar\OAuthFlow;
use SiteChorus\Sources\UnSpar\PendingApprovals;
use SiteChorus\Sources\UnSpar\PendingResume;
use SiteChorus\Sources\UnSpar\ReturnAddress;
use SiteChorus\Sources\UnSpar\UnSparService;
use SiteChorus\Sources\UnSpar\UnSparSource;
use SiteChorus\Support\ServiceError;

/**
 * `admin.php?page=sitechorus-unspar-callback`, a hidden screen for people
 * who manage SiteChorus: UnSpar's redirect address. It reads `code`,
 * `state`, `iss` and `error` and in every case shows one calm sentence and
 * the way back (`ux.md` 7.2, 7.5 and 7.7):
 *
 * - approved: the site is registered, the account is read, and after one
 *   second (`meta refresh`, so it works without JavaScript) the person is
 *   back on the screen they came from, built from the stored values; when
 *   they came from the Translate dialog, the dialog is kept under the
 *   approval's `state` (`PendingResume`) and the screen reopens it from
 *   `resume=<state>` (the editor: `sitechorus_resume=<state>`); when that
 *   took too long, links to the Overview and Translations;
 * - cancelled in UnSpar: redirected at once to where they came from;
 *   from the Translate dialog the screen reopens it (the same
 *   `PendingResume`, marked as cancelled) and it says "You cancelled in
 *   UnSpar. Nothing was connected."; Translation sources shows that
 *   sentence as its notice;
 * - an unknown, used, old or another person's `state`, or another issuer:
 *   "This approval has expired." with "Connect UnSpar"; nothing is
 *   exchanged;
 * - UnSpar's "Back to {site}" link (no `code`, `error` or `state`):
 *   nothing happened, so the UnSpar card is shown;
 * - the purchase tab coming back (`purchase=1`): the balance is read once
 *   and the tab says the translation continues in the other tab. Opened
 *   by hand, with no dialog waiting for a purchase and no UnSpar run
 *   going, it says "Nothing is waiting here." with the way to Translation
 *   sources. This is never taken for an OAuth answer, whatever else the
 *   address holds.
 */
final class UnSparCallbackScreen {

	/**
	 * The outcome of this request.
	 *
	 * @var array{outcome:string,message:string,return:array<string,mixed>|null,resume:bool,team:string,credits:int|null}|null
	 */
	private static ?array $outcome = null;

	/**
	 * Where the person goes back to by itself, computed once per request.
	 *
	 * @var string|null
	 */
	private static ?string $back = null;

	/**
	 * The purchase tab's return: the team, its credits and whether anything
	 * waits for them; null otherwise.
	 *
	 * @var array{team:string,credits:int|null,waiting:bool}|null
	 */
	private static ?array $purchase = null;

	/**
	 * Screen load: finish the approval, or go to the card for a plain visit.
	 */
	public static function on_load(): void {
		$GLOBALS['title'] = __( 'Connect UnSpar', 'sitechorus' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Hidden screens have no menu entry to take the title from.

		$redirect = self::handle();

		if ( null !== $redirect ) {
			wp_safe_redirect( $redirect );
			exit;
		}

		$back = self::back_url();

		if ( null !== $back ) {
			add_action(
				'admin_head',
				static function () use ( $back ): void {
					echo '<meta http-equiv="refresh" content="1;url=' . esc_attr( $back ) . '" />' . "\n";
				}
			);
		}
	}

	/**
	 * Finish the approval from the address.
	 *
	 * @return string|null Address to redirect to (a plain visit), null to render the screen.
	 */
	public static function handle(): ?string {
		self::$outcome  = null;
		self::$back     = null;
		self::$purchase = null;

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only: the purchase tab's return only reads the balance.
		if ( isset( $_GET['purchase'] ) && '1' === $_GET['purchase'] ) {
			self::$purchase = self::balance();
			return null;
		}

		$params        = self::params();
		self::$outcome = ( new UnSparService() )->finish( Actor::current(), $params );

		if ( UnSparService::OUTCOME_CANCELLED === self::$outcome['outcome'] ) {
			return self::cancelled_url( self::$outcome, $params['state'] );
		}

		self::$back = self::resume_url( self::$outcome, $params['state'] );

		return UnSparService::OUTCOME_NOTHING === self::$outcome['outcome'] ? SettingsScreen::url( array( 'tab' => SettingsSources::TAB ) ) : null;
	}

	/**
	 * Where a cancel on UnSpar's consent page goes back to (`ux.md` 7.7):
	 * the screen the person came from, built from the stored values. A
	 * Translate dialog is kept under the approval's `state`, marked as
	 * cancelled, so the screen reopens it with the sentence; Translation
	 * sources gets it as its notice.
	 *
	 * @param array{outcome:string,message:string,return:array<string,mixed>|null,resume:bool,team:string,credits:int|null} $outcome Outcome.
	 * @param string                                                                                                        $state   The approval's state.
	 * @return string
	 */
	private static function cancelled_url( array $outcome, string $state ): string {
		$back   = $outcome['return'];
		$screen = is_array( $back ) && is_string( $back['screen'] ?? null ) ? $back['screen'] : 'settings';

		if ( null === $back || 'settings' === $screen ) {
			return ReturnAddress::url( $back ?? array( 'screen' => 'settings' ), array( 'notice' => 'unspar_cancelled' ) );
		}

		if ( ! ( new PendingResume() )->store( $state, get_current_user_id(), $back, true ) ) {
			return ReturnAddress::url( $back );
		}

		return ReturnAddress::url( $back, array( 'editor' === $screen ? 'sitechorus_resume' : 'resume' => $state ) );
	}

	/**
	 * The purchase tab's return, null before `handle()` or for an approval.
	 *
	 * @return array{team:string,credits:int|null,waiting:bool}|null
	 */
	public static function purchase(): ?array {
		return self::$purchase;
	}

	/**
	 * The team and its credits after a purchase: read from UnSpar once,
	 * else the stored facts; and whether anything waits for them (a
	 * Translate dialog of this person, or an UnSpar run).
	 *
	 * @return array{team:string,credits:int|null,waiting:bool}
	 */
	private static function balance(): array {
		$facts   = ( new Connection() )->facts();
		$team    = null === $facts ? '' : $facts['team'];
		$credits = null === $facts ? null : $facts['credits'];

		try {
			$credits = ( new UnSparService() )->balance( Actor::current() )['credits'] ?? $credits;
		} catch ( ServiceError ) {
			// The stored facts say what was known before the purchase.
			$credits = null === $facts ? null : $facts['credits'];
		}

		return array(
			'team'    => $team,
			'credits' => $credits,
			'waiting' => UnSparService::purchase_waits( get_current_user_id() ) || self::unspar_run_active(),
		);
	}

	/**
	 * Whether an UnSpar run is queued or running.
	 *
	 * @return bool
	 */
	private static function unspar_run_active(): bool {
		$jobs = new JobsTable();

		foreach ( $jobs->active_ids() as $job_id ) {
			if ( UnSparSource::ID === $jobs->find( $job_id )?->source ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Where an approval goes back to, keeping a Translate dialog to reopen.
	 *
	 * @param array{outcome:string,message:string,return:array<string,mixed>|null,resume:bool,team:string,credits:int|null} $outcome Outcome.
	 * @param string                                                                                                        $state   The approval's state.
	 * @return string|null
	 */
	private static function resume_url( array $outcome, string $state ): ?string {
		if ( UnSparService::OUTCOME_CONNECTED !== $outcome['outcome'] || ! $outcome['resume'] || null === $outcome['return'] ) {
			return null;
		}

		$back   = $outcome['return'];
		$screen = is_string( $back['screen'] ?? null ) ? $back['screen'] : '';

		if ( 'settings' === $screen ) {
			return ReturnAddress::url( $back, array( 'notice' => 'unspar_connected' ) );
		}

		if ( ! PendingApprovals::is_state( $state ) || ! ( new PendingResume() )->store( $state, get_current_user_id(), $back ) ) {
			return ReturnAddress::url( $back );
		}

		return ReturnAddress::url( $back, array( 'editor' === $screen ? 'sitechorus_resume' : 'resume' => $state ) );
	}

	/**
	 * The outcome of this request, null before `handle()`.
	 *
	 * @return array{outcome:string,message:string,return:array<string,mixed>|null,resume:bool,team:string,credits:int|null}|null
	 */
	public static function outcome(): ?array {
		return self::$outcome;
	}

	/**
	 * Where the person goes back to by itself after connecting, or null.
	 *
	 * @return string|null
	 */
	public static function back_url(): ?string {
		return self::$back;
	}

	/**
	 * Render the screen.
	 */
	public static function render(): void {
		$outcome = self::$outcome;

		if ( null !== self::$purchase ) {
			self::render_purchase( self::$purchase );
			return;
		}

		Ui::page_start( __( 'Connect UnSpar', 'sitechorus' ) );

		if ( null === $outcome ) {
			Ui::page_end();
			return;
		}

		echo '<div class="sc-card sc-card--pad sc-stack sc-unspar-callback" data-sitechorus-unspar-outcome="' . esc_attr( $outcome['outcome'] ) . '" role="status">';

		switch ( $outcome['outcome'] ) {
			case UnSparService::OUTCOME_CONNECTED:
				$back = self::back_url();

				if ( null !== $back ) {
					echo '<p>' . esc_html( $outcome['message'] . ' ' . __( 'Taking you back…', 'sitechorus' ) ) . '</p><p>';
					Ui::link( $back, __( 'Go back now', 'sitechorus' ), 'link' );
					echo '</p>';
					break;
				}

				echo '<p>' . esc_html( UnSparService::connected_sentence( $outcome['team'], null ) . ' ' . __( 'Start your translation again from where you were.', 'sitechorus' ) ) . '</p>';
				echo '<div class="sc-row">';
				Ui::link( Screens::url( Screens::OVERVIEW ), __( 'Overview', 'sitechorus' ) );
				Ui::link( Screens::url( Screens::TRANSLATIONS ), __( 'Translations', 'sitechorus' ) );
				echo '</div>';
				break;

			default:
				echo '<p>' . esc_html( $outcome['message'] ) . '</p>';
				self::render_connect();
		}//end switch

		echo '</div>';
		Ui::page_end();
	}

	/**
	 * The purchase tab back from UnSpar: the credits now on the team, and,
	 * while a dialog waits for them, that the translation goes on in the
	 * tab the person bought from. With no credits and nothing waiting the
	 * screen was opened by hand.
	 *
	 * @param array{team:string,credits:int|null,waiting:bool} $purchase Team, credits and whether anything waits.
	 */
	private static function render_purchase( array $purchase ): void {
		Ui::page_start( __( 'Buy credits', 'sitechorus' ) );

		$credits = null === $purchase['credits'] || $purchase['credits'] <= 0 ? 0 : $purchase['credits'];

		if ( 0 === $credits && ! $purchase['waiting'] ) {
			// Opened by hand: no credits arrived and no purchase is on its way back to a translation.
			echo '<div class="sc-card sc-card--pad sc-stack sc-unspar-callback" data-sitechorus-unspar-outcome="nothing" role="status">';
			echo '<p>' . esc_html__( 'Nothing is waiting here.', 'sitechorus' ) . '</p><div class="sc-row">';
			Ui::link( SettingsScreen::url( array( 'tab' => SettingsSources::TAB ) ), __( 'Settings → Translation sources', 'sitechorus' ) );
			echo '</div></div>';
			Ui::page_end();
			return;
		}

		// The credits on the team are shown whenever there are some (a purchase from
		// "Needs attention", the dialog's page without JavaScript or a slow purchase
		// has no dialog polling); the other tab is named only while a dialog waits.
		$continues = $purchase['waiting'] ? __( 'Your translation continues in the other tab.', 'sitechorus' ) : '';

		if ( 0 === $credits ) {
			$sentence = $continues;
		} elseif ( '' === $purchase['team'] ) {
			/* translators: %s: Number of credits. */
			$sentence = sprintf( _n( '%s credit is on your team.', '%s credits are on your team.', $credits, 'sitechorus' ), number_format_i18n( $credits ) );
		} else {
			// The team's name on its own: UnSpar names personal teams "Lena's Team".
			/* translators: 1: UnSpar team name, 2: Number of credits. */
			$sentence = sprintf( _n( '%1$s has %2$s UnSpar credit.', '%1$s has %2$s UnSpar credits.', $credits, 'sitechorus' ), $purchase['team'], number_format_i18n( $credits ) );
		}

		if ( 0 !== $credits && '' !== $continues ) {
			$sentence .= ' ' . $continues;
		}

		echo '<div class="sc-card sc-card--pad sc-stack sc-unspar-callback" data-sitechorus-unspar-outcome="purchase" role="status">';
		echo '<p>' . esc_html( $sentence ) . '</p><div class="sc-row">';
		Ui::link( Screens::url( Screens::JOBS ), __( 'Jobs', 'sitechorus' ) );
		Ui::link( Screens::url( Screens::TRANSLATIONS ), __( 'Translations', 'sitechorus' ) );
		echo '</div></div>';
		Ui::page_end();
	}

	/**
	 * "Connect UnSpar" again, from here: the card's own button, so the
	 * person comes back to the card.
	 */
	private static function render_connect(): void {
		echo '<form method="post" action="' . esc_url( SettingsScreen::url( array( 'tab' => SettingsSources::TAB ) ) ) . '" class="sc-row">';
		SettingsForm::nonce( SettingsForm::nonce_action( SettingsSources::TAB ), SettingsForm::nonce_field( SettingsSources::TAB ) );
		echo '<button type="submit" class="button button-primary" name="sitechorus_unspar" value="connect">' . esc_html__( 'Connect UnSpar', 'sitechorus' ) . '</button>';
		Ui::link( SettingsScreen::url( array( 'tab' => SettingsSources::TAB ) ), __( 'Translation sources', 'sitechorus' ), 'link' );
		echo '</form>';
	}

	/**
	 * The parameters UnSpar sent back. They are only compared with what was
	 * stored (the `state` with the person's pending approval, `iss` with the
	 * issuer) and the `code` is only sent to UnSpar's token endpoint.
	 *
	 * @return array<string,string>
	 */
	private static function params(): array {
		$params = array();

		foreach ( array( 'code', 'state', 'iss', 'error' ) as $name ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- An OAuth redirect: the state stored for this user is its proof, checked by UnSparService::finish().
			$value = isset( $_GET[ $name ] ) && is_string( $_GET[ $name ] ) ? sanitize_text_field( wp_unslash( $_GET[ $name ] ) ) : '';

			$params[ $name ] = substr( $value, 0, 2048 );
		}

		return $params;
	}

	/**
	 * The screen's slug.
	 *
	 * @return string
	 */
	public static function page(): string {
		return OAuthFlow::CALLBACK_PAGE;
	}
}
