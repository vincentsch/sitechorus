<?php
/**
 * Settings → Translation sources.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Sources\AgentSource;
use SiteChorus\Sources\DeepL\Account;
use SiteChorus\Sources\DeepL\DeepLSource;
use SiteChorus\Sources\ManualSource;
use SiteChorus\Sources\SourceService;
use SiteChorus\Sources\UnSpar\UnSparService;
use SiteChorus\Sources\UnSpar\UnSparSource;
use SiteChorus\Sources\WordPressAiSource;
use SiteChorus\Storage\OAuthConnectionsTable;
use SiteChorus\Support\ServiceError;

/**
 * The Translation sources tab: one card per source in the registry's
 * order, every one in the same frame (its name, a readiness chip and
 * sentence, and the link that sets it up when it is not ready), with the
 * source's own fields from `render_fields()`. None is recommended. A paid
 * source has its "Monthly cap" (`PATCH /sources/{id}`) and "Test"
 * (`POST /sources/{id}/test`), the only action in Settings that contacts a
 * provider, and only on that click. A source that cannot run on this
 * site (WordPress AI before WordPress 7.0) shows only its reason until it
 * can. "Running paid runs" (`run_paid_jobs_without_confirmation`) is
 * shown once a paid source is ready, or while it is on so it can be
 * turned off.
 *
 * UnSpar has a card of its own (`UnSparCard`): connecting, a team key,
 * its quality, monthly cap and "Check again", and the disconnect
 * confirmation (`view=disconnect-unspar`). So has DeepL (`DeepLCard`): its
 * key with its own "Save key", "Replace key" and "Remove key", the plan's
 * use, Test, the monthly cap in characters, automatic updates and the
 * notes DeepL follows.
 *
 * Listing the sources never contacts a provider.
 */
final class SettingsSources {

	/**
	 * Readiness reasons of a source that cannot run on this site whatever
	 * is set in its card, such as WordPress AI before WordPress 7.0 or
	 * without its AI client. Such a card shows no cap, no automatic
	 * updates and no Test.
	 */
	private const CANNOT_RUN = WordPressAiSource::CANNOT_RUN;

	/**
	 * The tab's name.
	 */
	public const TAB = 'sources';

	/**
	 * The result of a source test in this request.
	 *
	 * @var array{ok:bool,message:string}|null
	 */
	private static ?array $result = null;

	/**
	 * What went wrong with an UnSpar action of this request (connecting, a
	 * key), shown on its card; empty for nothing.
	 *
	 * @var string
	 */
	private static string $unspar_problem = '';

	/**
	 * Forget the last test, as a new request would.
	 */
	public static function reset(): void {
		self::$result         = null;
		self::$unspar_problem = '';
	}

	/**
	 * The result of a source test in this request, null when none ran.
	 *
	 * @return array{ok:bool,message:string}|null
	 */
	public static function result(): ?array {
		return self::$result;
	}

	/**
	 * Handle the tab's form: the monthly cap of every paid source on it
	 * (`PATCH /sources/{id}`) and "Running paid runs" (`PATCH /settings`),
	 * or a source's "Test". A test keeps what the person typed and shows
	 * its result on the page it answers with, as it cannot be repeated by
	 * a redirect. The nonce and the capability are checked before the form
	 * is read.
	 *
	 * @return string|null Address to redirect to, null to render the screen.
	 */
	public static function handle(): ?string {
		if ( isset( $_POST[ UnSparCard::DISCONNECT_NONCE_FIELD ] ) ) {
			return self::handle_disconnect();
		}

		if ( ! isset( $_POST[ SettingsForm::nonce_field( self::TAB ) ] ) ) {
			return null;
		}

		check_admin_referer( SettingsForm::nonce_action( self::TAB ), SettingsForm::nonce_field( self::TAB ) );

		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			SettingsForm::refuse();
		}

		$posted    = isset( $_POST['monthly_cap'] ) && is_array( $_POST['monthly_cap'] ) ? map_deep( wp_unslash( $_POST['monthly_cap'] ), 'sanitize_text_field' ) : array();
		$caps      = array();
		$submitted = array( 'monthly_cap' => array() );

		foreach ( is_array( $posted ) ? $posted : array() as $id => $cap ) {
			$id = sanitize_key( (string) $id );

			$caps[ $id ]                     = is_string( $cap ) ? trim( $cap ) : '';
			$submitted['monthly_cap'][ $id ] = $caps[ $id ];
		}

		if ( isset( $_POST['run_paid_jobs_without_confirmation_shown'] ) ) {
			$submitted['run_paid_jobs_without_confirmation'] = isset( $_POST['run_paid_jobs_without_confirmation'] );
		}

		// Automatic updates of each source whose card showed the checkbox: on when it is ticked.
		$key   = static fn ( int|string $name ): string => sanitize_key( (string) $name );
		$shown = isset( $_POST['auto_update_shown'] ) && is_array( $_POST['auto_update_shown'] ) ? array_map( $key, array_keys( map_deep( wp_unslash( $_POST['auto_update_shown'] ), 'sanitize_text_field' ) ) ) : array();
		$ticks = isset( $_POST['auto_update'] ) && is_array( $_POST['auto_update'] ) ? array_map( $key, array_keys( map_deep( wp_unslash( $_POST['auto_update'] ), 'sanitize_text_field' ) ) ) : array();
		$autos = array();

		foreach ( $shown as $id ) {
			$autos[ $id ]                    = in_array( $id, $ticks, true );
			$submitted['auto_update'][ $id ] = $autos[ $id ];
		}

		// "Turn off" on a card that shows automatic updates without their checkbox (UnSpar not connected).
		$off = isset( $_POST['sitechorus_auto_update_off'] ) && is_string( $_POST['sitechorus_auto_update_off'] ) ? sanitize_key( wp_unslash( $_POST['sitechorus_auto_update_off'] ) ) : '';

		if ( '' !== $off ) {
			$autos[ $off ]                    = false;
			$submitted['auto_update'][ $off ] = false;
		}

		$quality = isset( $_POST['unspar_quality'] ) && is_string( $_POST['unspar_quality'] ) ? sanitize_key( wp_unslash( $_POST['unspar_quality'] ) ) : '';

		if ( '' !== $quality ) {
			$submitted['unspar_quality'] = $quality;
		}

		$deepl = isset( $_POST['sitechorus_deepl'] ) && is_string( $_POST['sitechorus_deepl'] ) ? sanitize_key( wp_unslash( $_POST['sitechorus_deepl'] ) ) : '';

		if ( 'key' === $deepl ) {
			// The key is never shown again, so it is not kept with what the person sent.
			$key = isset( $_POST['deepl_api_key'] ) && is_string( $_POST['deepl_api_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['deepl_api_key'] ) ) ) : '';

			return self::change_deepl_key( $key, $submitted );
		}

		if ( 'remove' === $deepl ) {
			return self::change_deepl_key( null, $submitted );
		}

		$unspar = isset( $_POST['sitechorus_unspar'] ) && is_string( $_POST['sitechorus_unspar'] ) ? sanitize_key( wp_unslash( $_POST['sitechorus_unspar'] ) ) : '';

		if ( 'connect' === $unspar ) {
			return self::connect_unspar( $submitted );
		}

		if ( 'key' === $unspar ) {
			// The key is never shown again, so it is not kept with what the person sent.
			$key = isset( $_POST['unspar_api_key'] ) && is_string( $_POST['unspar_api_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['unspar_api_key'] ) ) ) : '';

			return self::save_unspar_key( $key, $submitted );
		}

		$service = new SourceService();
		$test    = isset( $_POST['sitechorus_test'] ) && is_string( $_POST['sitechorus_test'] ) ? sanitize_key( wp_unslash( $_POST['sitechorus_test'] ) ) : '';

		if ( '' !== $test ) {
			SettingsForm::hold( self::TAB, $submitted );

			try {
				$tested       = $service->test( Actor::current(), $test, false );
				self::$result = array(
					'ok'      => true === $tested['ok'],
					'message' => is_string( $tested['message'] ?? null ) ? $tested['message'] : '',
				);
			} catch ( ServiceError $error ) {
				self::$result = array(
					'ok'      => false,
					'message' => $error->getMessage(),
				);
			}

			return null;
		}

		$problems = array();

		foreach ( $caps as $id => $cap ) {
			if ( '' !== $cap && 1 !== preg_match( '/^\d{1,12}$/', $cap ) ) {
				$problems[] = array(
					'code'    => 'sitechorus_invalid_setting',
					'field'   => 'monthly_cap.' . $id,
					'message' => __( 'Use a whole number, or leave the field empty for no cap.', 'sitechorus' ),
				);
			}
		}

		if ( '' !== $quality && ! in_array( $quality, UnSparSource::QUALITIES, true ) ) {
			$problems[] = array(
				'code'    => 'sitechorus_invalid_setting',
				'field'   => 'quality.' . UnSparSource::ID,
				'message' => __( 'Choose Economy or Standard.', 'sitechorus' ),
			);
		}

		if ( array() !== $problems ) {
			SettingsForm::fail( self::TAB, ServiceError::validation( $problems ), $submitted );

			return null;
		}

		if ( ! SettingsForm::complete( self::TAB, $submitted, isset( $_POST['settings_complete'] ) ) ) {
			return null;
		}

		$changes = array_key_exists( 'run_paid_jobs_without_confirmation', $submitted ) ? array( 'run_paid_jobs_without_confirmation' => $submitted['run_paid_jobs_without_confirmation'] ) : array();

		// Every change is tried as a dry run first, so a refusal saves nothing of the tab.
		foreach ( array( true, false ) as $dry_run ) {
			foreach ( self::source_changes( $caps, $quality, $autos ) as $id => $source_changes ) {
				try {
					$service->update( Actor::current(), $id, $source_changes, $dry_run );
				} catch ( ServiceError $error ) {
					SettingsForm::fail( self::TAB, self::at_cap( $error, $id ), $submitted );

					return null;
				}
			}

			if ( $dry_run && array() !== $changes ) {
				try {
					( new SettingsService() )->update( Actor::current(), $changes, true );
				} catch ( ServiceError $error ) {
					SettingsForm::fail( self::TAB, $error, $submitted );

					return null;
				}
			}
		}//end foreach

		return SettingsForm::save( self::TAB, $changes, $submitted );
	}

	/**
	 * The changes of each source on the tab: its monthly cap, UnSpar's
	 * quality when its card showed it, and automatic updates.
	 *
	 * @param array<string,string> $caps    Caps as typed, by source.
	 * @param string               $quality UnSpar's quality, empty when not shown.
	 * @param array<string,bool>   $autos   Automatic updates by source, for the cards that showed them.
	 * @return array<string,array<string,mixed>>
	 */
	private static function source_changes( array $caps, string $quality, array $autos = array() ): array {
		$changes = array();

		foreach ( $caps as $id => $cap ) {
			$changes[ $id ]['monthly_cap'] = '' === $cap ? null : (int) $cap;
		}

		foreach ( $autos as $id => $on ) {
			$changes[ $id ]['auto_update'] = $on;
		}

		if ( '' !== $quality ) {
			$changes[ UnSparSource::ID ]['quality'] = $quality;
		}

		return $changes;
	}

	/**
	 * "Connect UnSpar": start the approval and send the browser to UnSpar
	 * in the same tab. A refusal (no HTTPS, no answer) is said on the card.
	 *
	 * @param array<string,mixed> $submitted What the person sent.
	 * @return string|null UnSpar's authorization address, null to render the tab.
	 */
	private static function connect_unspar( array $submitted ): ?string {
		$service = new UnSparService();

		try {
			$url = $service->connect( Actor::current(), array( 'screen' => 'settings' ) )['authorization_url'];
		} catch ( ServiceError $error ) {
			SettingsForm::hold( self::TAB, $submitted );
			self::$unspar_problem = $error->getMessage();

			return null;
		}

		$host = (string) wp_parse_url( $url, PHP_URL_HOST );

		// UnSpar's own approval page, from its metadata; allowed for this redirect only.
		add_filter(
			'allowed_redirect_hosts',
			static fn ( mixed $hosts ): array => array_merge( is_array( $hosts ) ? $hosts : array(), array( $host ) ),
			10,
			1
		);

		return $url;
	}

	/**
	 * "Save key": connect with a team API key.
	 *
	 * @param string              $key       Key.
	 * @param array<string,mixed> $submitted What the person sent.
	 * @return string|null Address of the tab with its notice, null to render the refusal.
	 */
	private static function save_unspar_key( string $key, array $submitted ): ?string {
		try {
			( new SourceService() )->update( Actor::current(), UnSparSource::ID, array( 'api_key' => $key ), false );
		} catch ( ServiceError $error ) {
			SettingsForm::fail( self::TAB, new ServiceError( $error->error_code, $error->getMessage(), $error->kind, array( 'field' => 'unspar.api_key' ) + $error->details ), $submitted );

			return null;
		}

		return SettingsScreen::url(
			array(
				'tab'    => self::TAB,
				'notice' => 'unspar_connected',
			)
		);
	}

	/**
	 * DeepL's "Save key" (also "Replace key"), or "Remove key" with null:
	 * on its own, so a refused key changes nothing else on the tab.
	 *
	 * @param string|null         $key       Key, or null to remove it.
	 * @param array<string,mixed> $submitted What the person sent.
	 * @return string|null Address of the tab with its notice, null to render the refusal.
	 */
	private static function change_deepl_key( ?string $key, array $submitted ): ?string {
		try {
			( new SourceService() )->update( Actor::current(), DeepLSource::ID, array( 'api_key' => $key ), false );
		} catch ( ServiceError $error ) {
			SettingsForm::fail( self::TAB, new ServiceError( $error->error_code, $error->getMessage(), $error->kind, array( 'field' => 'deepl.api_key' ) + array_diff_key( $error->details, array( 'errors' => true ) ) ), $submitted );

			return null;
		}

		return SettingsScreen::url(
			array(
				'tab'    => self::TAB,
				'notice' => null === $key ? 'deepl_key_removed' : 'deepl_key_saved',
			)
		);
	}

	/**
	 * "Disconnect" in its confirmation. The nonce and the capability are
	 * checked first.
	 *
	 * @return string Address of the tab with its notice.
	 */
	private static function handle_disconnect(): string {
		check_admin_referer( UnSparCard::DISCONNECT_NONCE_ACTION, UnSparCard::DISCONNECT_NONCE_FIELD );

		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			SettingsForm::refuse();
		}

		$result = ( new SourceService() )->disconnect_unspar( Actor::current(), false );

		return SettingsScreen::url(
			array(
				'tab'    => self::TAB,
				'notice' => null === $result['note'] ? 'unspar_disconnected' : 'unspar_disconnected_here',
			)
		);
	}

	/**
	 * What went wrong with an UnSpar action of this request, empty for nothing.
	 *
	 * @return string
	 */
	public static function unspar_problem(): string {
		return self::$unspar_problem;
	}

	/**
	 * A source's refusal with its `monthly_cap` field named as the cap of
	 * that source on the tab, so the refusal marks the right field.
	 *
	 * @param ServiceError $error Refusal.
	 * @param string       $id    Source.
	 * @return ServiceError
	 */
	private static function at_cap( ServiceError $error, string $id ): ServiceError {
		$details = $error->details;

		foreach ( is_array( $details['errors'] ?? null ) ? $details['errors'] : array() as $index => $problem ) {
			if ( is_array( $problem ) && 'monthly_cap' === ( $problem['field'] ?? null ) ) {
				$details['errors'][ $index ]['field'] = 'monthly_cap.' . $id;
			}
		}

		foreach ( is_array( $details['errors'] ?? null ) ? $details['errors'] : array() as $index => $problem ) {
			if ( is_array( $problem ) && 'quality' === ( $problem['field'] ?? null ) ) {
				$details['errors'][ $index ]['field'] = 'quality.' . $id;
			}
		}

		foreach ( is_array( $details['errors'] ?? null ) ? $details['errors'] : array() as $index => $problem ) {
			if ( is_array( $problem ) && 'auto_update' === ( $problem['field'] ?? null ) ) {
				$details['errors'][ $index ]['field'] = 'auto_update.' . $id;
			}
		}

		if ( 'monthly_cap' === ( $details['field'] ?? null ) ) {
			$details['field'] = 'monthly_cap.' . $id;
		}

		// Only turning automatic updates on asks for the right to start runs.
		if ( 'sitechorus_forbidden' === $error->error_code && ! isset( $details['field'] ) ) {
			$details['field'] = 'auto_update.' . $id;
		}

		return new ServiceError( $error->error_code, $error->getMessage(), $error->kind, $details );
	}

	/**
	 * Whether a tool is connected to SiteChorus on this site: a connection
	 * or a personal access token that has not expired.
	 *
	 * @return bool
	 */
	private static function tool_connected(): bool {
		return ( new OAuthConnectionsTable() )->has_live( time() );
	}

	/**
	 * Whether a card of the tab shows a monthly cap, so its intro may speak
	 * of what paid services use each month: WordPress AI where it can run,
	 * DeepL with a key it accepted, UnSpar once connected.
	 *
	 * @param array<int,array<string,mixed>> $sources Sources as `GET /sources` describes them.
	 * @return bool
	 */
	public static function shows_cap( array $sources ): bool {
		foreach ( $sources as $source ) {
			$key   = is_array( $source['key'] ?? null ) ? $source['key'] : array();
			$shown = match ( $source['id'] ?? '' ) {
				UnSparSource::ID => true === ( $source['ready'] ?? null ) && is_array( $source['connection'] ?? null ),
				DeepLSource::ID => Account::KEY_OK === ( $key['state'] ?? null ),
				ManualSource::ID, AgentSource::ID => false,
				default => true === ( $source['paid'] ?? false ) && ! in_array( $source['reason'] ?? null, self::CANNOT_RUN, true ),
			};

			if ( $shown ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Render the tab.
	 *
	 * @param array<int,array<string,mixed>>|null $sources Sources as `GET /sources` describes them, when the page already read them for its intro.
	 */
	public static function render( ?array $sources = null ): void {
		$actor    = Actor::current();
		$sources  = $sources ?? ( new SourceService() )->list( $actor );
		$settings = ( new SettingsService() )->get( $actor );
		$paid     = false;

		SettingsForm::open( self::TAB );

		foreach ( $sources as $source ) {
			if ( UnSparSource::ID === ( $source['id'] ?? '' ) ) {
				UnSparCard::render( $source, self::$unspar_problem );
			} elseif ( DeepLSource::ID === ( $source['id'] ?? '' ) ) {
				DeepLCard::render( $source );
			} else {
				self::render_source( $source );
			}

			$paid = $paid || ( true === ( $source['paid'] ?? false ) && true === ( $source['ready'] ?? null ) );
		}

		if ( $paid || true === ( $settings['run_paid_jobs_without_confirmation'] ?? false ) ) {
			self::render_paid_runs( $settings );
		}

		// Cards that only say how a source stands bring no Save; a key has its own "Save key".
		SettingsForm::close( self::TAB, true );
	}

	/**
	 * "Disconnect UnSpar?" as a page: its title, the way back to the tab,
	 * and the confirmation.
	 */
	public static function render_disconnect(): void {
		$back = SettingsScreen::url( array( 'tab' => self::TAB ) );

		Ui::page_start(
			__( 'Disconnect UnSpar?', 'sitechorus' ),
			array(
				'back'       => $back,
				'back_label' => __( 'Translation sources', 'sitechorus' ),
			)
		);
		UnSparCard::render_disconnect( ( new SourceService() )->get( Actor::current(), UnSparSource::ID ) );
		Ui::page_end( array( 'wp sitechorus sources unspar disconnect' ), array( 'DELETE /wp-json/sitechorus/v1/sources/unspar/connection' ) );
	}

	/**
	 * A source's card: the same frame for every source, with its state in
	 * a pill at the end of the title row as on the DeepL and UnSpar cards,
	 * then its sentence and its own fields. The coding agent is ready as a
	 * source (an agent that reads the API is itself a connected tool), but
	 * the screen says "No tool connected" until one is.
	 *
	 * @param array<string,mixed> $source Source as `GET /sources` describes it.
	 */
	private static function render_source( array $source ): void {
		$id    = is_string( $source['id'] ?? null ) ? $source['id'] : '';
		$ready = $source['ready'] ?? null;
		$title = SettingsForm::id( 'source', $id, 'title' );
		$tools = AgentSource::ID !== $id || self::tool_connected();

		echo '<section class="sc-card sc-card--pad sc-stack sc-source" aria-labelledby="' . esc_attr( $title ) . '">';
		echo '<div class="sc-row sc-row--between"><h2 id="' . esc_attr( $title ) . '">' . esc_html( is_string( $source['label'] ?? null ) ? $source['label'] : $id ) . '</h2>';

		if ( ! $tools ) {
			Ui::pill( 'hidden', __( 'No tool connected', 'sitechorus' ) );
		} elseif ( true === $ready ) {
			Ui::pill( 'connected', __( 'Ready', 'sitechorus' ) );
		} elseif ( null === $ready ) {
			Ui::pill( 'unchecked', __( 'Not checked yet', 'sitechorus' ) );
		} else {
			Ui::pill( 'hidden', __( 'Not set up', 'sitechorus' ) );
		}

		echo '</div><p>' . esc_html( self::sentence( $source ) ) . '</p>';

		$link = true === $ready ? null : self::next_step( $source );

		if ( ! $tools ) {
			$link = array(
				'url'   => SettingsScreen::url( array( 'tab' => SettingsScreen::TOOLS_TAB ) ),
				'label' => __( 'Connect a tool', 'sitechorus' ),
			);
		}

		if ( null !== $link ) {
			echo '<p>';
			Ui::link( $link['url'], $link['label'], 'link' );
			echo '</p>';
		}

		self::render_fields( $source );
		Ui::card_end();
	}

	/**
	 * A source's own fields. By hand and the coding agent have none; a
	 * paid source has its monthly cap and Test. Sources added later add
	 * theirs here.
	 *
	 * @param array<string,mixed> $source Source as `GET /sources` describes it.
	 */
	private static function render_fields( array $source ): void {
		$id = is_string( $source['id'] ?? null ) ? $source['id'] : '';

		if ( in_array( $id, array( ManualSource::ID, AgentSource::ID ), true ) ) {
			return;
		}

		// A source that cannot run here shows only its reason and the way to it. Automatic updates
		// that are on stay, so they can be turned off.
		if ( in_array( $source['reason'] ?? null, self::CANNOT_RUN, true ) ) {
			if ( is_array( $source['auto_update'] ?? null ) && true === ( $source['auto_update']['on'] ?? false ) ) {
				self::render_auto_update( $source );
			}

			return;
		}

		echo '<div class="sc-stack">';

		if ( WordPressAiSource::ID === $id ) {
			echo '<p class="sc-muted">' . esc_html__( 'Uses the key WordPress holds. SiteChorus never sees it.', 'sitechorus' ) . '</p>';
		}

		if ( true === ( $source['paid'] ?? false ) ) {
			self::render_cap( $source );
		}

		self::render_auto_update( $source );

		echo '<div class="sc-form-actions">';
		echo '<button type="submit" class="button" name="sitechorus_test" value="' . esc_attr( $id ) . '" formnovalidate>' . esc_html__( 'Test', 'sitechorus' ) . '<span class="screen-reader-text"> ' . esc_html( (string) ( $source['label'] ?? $id ) ) . '</span></button>';
		echo '<span class="sc-muted sc-small">' . esc_html__( 'Test sends one short request to the provider.', 'sitechorus' ) . '</span>';
		echo '</div></div>';
	}

	/**
	 * "Monthly cap" of a paid source, in its unit, with this month's use
	 * (`PATCH /sources/{id} { monthly_cap }`). It saves with the tab's Save.
	 *
	 * @param array<string,mixed> $source Source as `GET /sources` describes it.
	 */
	public static function render_cap( array $source ): void {
		$id        = is_string( $source['id'] ?? null ) ? $source['id'] : '';
		$submitted = SettingsForm::submitted( self::TAB );
		$usage     = is_array( $source['usage'] ?? null ) ? $source['usage'] : array();
		$unit      = is_string( $source['unit'] ?? null ) ? $source['unit'] : '';
		$sent      = is_array( $submitted['monthly_cap'] ?? null ) ? $submitted['monthly_cap'] : array();
		$cap       = is_string( $sent[ $id ] ?? null ) ? $sent[ $id ] : ( is_int( $usage['cap'] ?? null ) ? (string) $usage['cap'] : '' );

		SettingsForm::input(
			'monthly_cap[' . $id . ']',
			SettingsForm::id( 'source', $id, 'cap' ),
			__( 'Monthly cap', 'sitechorus' ),
			$cap,
			array(
				'type'       => 'number',
				'help'       => self::cap_help( $unit, $usage ),
				'error'      => SettingsForm::error( self::TAB, 'monthly_cap.' . $id ),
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
	 * "Keep translations up to date automatically", on the card of a source
	 * that translates in runs (`PATCH /sources/{id} { auto_update }`), with
	 * who turned it on and when.
	 *
	 * @param array<string,mixed> $source Source as `GET /sources` describes it.
	 */
	public static function render_auto_update( array $source ): void {
		$id        = is_string( $source['id'] ?? null ) ? $source['id'] : '';
		$auto      = is_array( $source['auto_update'] ?? null ) && true === ( $source['auto_update']['on'] ?? false ) ? $source['auto_update'] : null;
		$submitted = SettingsForm::submitted( self::TAB );
		$sent      = is_array( $submitted['auto_update'] ?? null ) ? $submitted['auto_update'] : array();
		$on        = is_bool( $sent[ $id ] ?? null ) ? $sent[ $id ] : null !== $auto;

		echo '<div class="sc-stack" data-sitechorus-auto-update="' . esc_attr( $id ) . '">';
		echo '<input type="hidden" name="auto_update_shown[' . esc_attr( $id ) . ']" value="1" />';
		SettingsForm::checkbox(
			'auto_update[' . $id . ']',
			SettingsForm::id( 'source', $id, 'auto-update' ),
			__( 'Keep translations up to date automatically', 'sitechorus' ),
			$on,
			__( 'When an original changes, SiteChorus updates the translations this source made, a few minutes later. Parts edited by hand are kept. Each language decides under When a translation is updated whether updates are published, saved as drafts or only marked. Runs count against the monthly cap.', 'sitechorus' ),
			SettingsForm::error( self::TAB, 'auto_update.' . $id )
		);

		if ( null !== $auto ) {
			echo '<p class="sc-muted sc-small" data-sitechorus-auto-update-since>' . esc_html( self::turned_on_since( $auto ) ) . '</p>';
		}

		echo '</div>';
	}

	/**
	 * "Turned on by Lena Hartmann on 12 November.", in the site's time zone:
	 * who turned an automatic feature on and when, from its view (a
	 * source's `auto_update`, a language's `auto_translate_new`).
	 *
	 * @param array<string,mixed> $auto The feature as the API shows it, with `by.name` and `since`.
	 * @return string
	 */
	public static function turned_on_since( array $auto ): string {
		$name = is_array( $auto['by'] ?? null ) && is_string( $auto['by']['name'] ?? null ) ? $auto['by']['name'] : '';
		$when = is_string( $auto['since'] ?? null ) ? strtotime( $auto['since'] ) : false;
		$date = false === $when ? '' : (string) wp_date( 'j F', $when );

		if ( '' === $name ) {
			/* translators: %s: Date, such as "12 November". */
			return sprintf( __( 'Turned on on %s.', 'sitechorus' ), $date );
		}

		/* translators: 1: Person's name, 2: Date, such as "12 November". */
		return sprintf( __( 'Turned on by %1$s on %2$s.', 'sitechorus' ), $name, $date );
	}

	/**
	 * "Running paid runs".
	 *
	 * @param array<string,mixed> $settings Settings as `GET /settings` returns them.
	 */
	private static function render_paid_runs( array $settings ): void {
		$submitted = SettingsForm::submitted( self::TAB );
		$allowed   = is_bool( $submitted['run_paid_jobs_without_confirmation'] ?? null ) ? $submitted['run_paid_jobs_without_confirmation'] : true === ( $settings['run_paid_jobs_without_confirmation'] ?? false );

		Ui::padded_card_start( __( 'Running paid runs', 'sitechorus' ), 'sitechorus-settings-paid-runs-title' );
		echo '<input type="hidden" name="run_paid_jobs_without_confirmation_shown" value="1" />';
		SettingsForm::checkbox(
			'run_paid_jobs_without_confirmation',
			'sitechorus-run-paid-jobs-without-confirmation',
			__( 'Start paid runs without confirming the estimate', 'sitechorus' ),
			$allowed,
			__( 'For scripts and agents that run unattended. The estimate is still recorded with each run.', 'sitechorus' ),
			SettingsForm::error( self::TAB, 'run_paid_jobs_without_confirmation' )
		);
		Ui::card_end();
	}

	/**
	 * The sentence of a source's readiness.
	 *
	 * @param array<string,mixed> $source Source.
	 * @return string
	 */
	private static function sentence( array $source ): string {
		$id = (string) ( $source['id'] ?? '' );

		if ( ManualSource::ID === $id ) {
			return __( 'Always available. You translate in the editor or side by side.', 'sitechorus' );
		}

		if ( AgentSource::ID === $id ) {
			return __( 'A coding agent such as Claude Code or Codex translates through the SiteChorus command-line tool.', 'sitechorus' );
		}

		if ( true === ( $source['ready'] ?? null ) ) {
			return WordPressAiSource::ID === $id
				? __( 'Ready with the AI provider connected in WordPress.', 'sitechorus' )
				/* translators: %s: Source name. */
				: sprintf( __( '%s is ready.', 'sitechorus' ), (string) ( $source['label'] ?? $id ) );
		}

		return is_string( $source['next_step'] ?? null ) ? $source['next_step'] : '';
	}

	/**
	 * Where a source that is not ready is set up.
	 *
	 * @param array<string,mixed> $source Source.
	 * @return array{url:string,label:string}|null
	 */
	private static function next_step( array $source ): ?array {
		if ( WordPressAiSource::ID !== ( $source['id'] ?? '' ) || in_array( $source['reason'] ?? '', WordPressAiSource::CANNOT_RUN, true ) ) {
			return null;
		}

		$url = TranslateDialog::config()['urls']['aiSettings'] ?? '';

		return is_string( $url ) && '' !== $url ? array(
			'url'   => $url,
			'label' => __( 'Open WordPress AI settings', 'sitechorus' ),
		) : null;
	}

	/**
	 * Help of the monthly cap: its unit and this month's use.
	 *
	 * @param string              $unit  Unit, such as `words`.
	 * @param array<string,mixed> $usage This month's use.
	 * @return string
	 */
	private static function cap_help( string $unit, array $usage ): string {
		$unit_name = match ( $unit ) {
			'words'      => __( 'In words. Leave it empty for no cap.', 'sitechorus' ),
			'characters' => __( 'In characters. Leave it empty for no cap.', 'sitechorus' ),
			'credits'    => __( 'In credits. Leave it empty for no cap.', 'sitechorus' ),
			default      => __( 'Leave it empty for no cap.', 'sitechorus' ),
		};

		$spent = is_numeric( $usage['spent'] ?? null ) ? (float) $usage['spent'] : 0.0;

		/* translators: %s: Amount, such as "1,200 words". */
		return $unit_name . ' ' . sprintf( __( '%s used this month.', 'sitechorus' ), Labels::amount( $spent, $unit ) );
	}
}
