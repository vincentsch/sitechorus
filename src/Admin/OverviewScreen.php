<?php
/**
 * The Overview screen.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Content\Coverage;
use SiteChorus\Content\LaunchFacts;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\SiteStatus;
use SiteChorus\Content\TranslationState;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Import\Polylang\PolylangDetector;
use SiteChorus\Jobs\JobService;
use SiteChorus\Jobs\JobView;
use SiteChorus\Jobs\TranslateAgainOffers;
use SiteChorus\Markets\MarketGaps;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Seo\SeoCheck;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Sources\UnSpar\Connection;
use SiteChorus\Sources\UnSpar\UnSparSource;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Storage\SchemaManager;
use SiteChorus\Support\ServiceError;
use SiteChorus\Switcher\PlacementService;

/**
 * SiteChorus → Overview (`ux.md` 5.1): before the site is set up, the setup
 * checklist with the "Your site" facts; then what needs a person, the
 * coverage per language, recent activity, the stats, the runs working now,
 * the languages and the last SEO check. Everything comes from
 * `Content\SiteStatus`, the service behind `GET /status`, and the stored
 * check, and reads cached counts only.
 * Server-rendered; works without JavaScript.
 */
final class OverviewScreen {

	private const NONCE_ACTION = 'sitechorus_overview';
	private const NONCE_FIELD  = 'sitechorus_overview_nonce';

	/**
	 * Languages the side card lists before "All N languages".
	 */
	private const SIDE_LANGUAGES = 6;

	/**
	 * Error from the last form submission in this request.
	 *
	 * @var ServiceError|null
	 */
	private static ?ServiceError $error = null;

	/**
	 * Screen load: handle a submitted form, then redirect.
	 */
	public static function on_load(): void {
		$redirect = PolylangImportScreen::handle() ?? SeoCheckScreen::handle() ?? self::handle();

		if ( null !== $redirect ) {
			wp_safe_redirect( $redirect );
			exit;
		}
	}

	/**
	 * Handle the checklist's answers and the switcher placement. Checks the
	 * nonce and the capability before reading any input, and calls the same
	 * services as `PATCH /settings` and `POST /switcher/placements`.
	 *
	 * @return string|null Address to redirect to after a change, null to render the screen.
	 */
	public static function handle(): ?string {
		self::$error = null;

		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) ) {
			return null;
		}

		check_admin_referer( self::NONCE_ACTION, self::NONCE_FIELD );

		$action = isset( $_POST['sitechorus_action'] ) ? sanitize_key( wp_unslash( $_POST['sitechorus_action'] ) ) : '';

		// Dismissing a run's row or an offer to translate again needs the right to translate; every other answer sets SiteChorus up.
		$attention = in_array( $action, array( 'dismiss_run', 'dismiss_offer' ), true );

		if ( $attention ? ! current_user_can( Capabilities::TRANSLATE ) : ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html( $attention ? __( 'You do not have permission to change Needs attention.', 'sitechorus' ) : __( 'You do not have permission to set up SiteChorus.', 'sitechorus' ) ), '', array( 'response' => 403 ) );
		}

		$actor = Actor::current();

		try {
			switch ( $action ) {
				case 'dismiss_run':
					$job    = isset( $_POST['job'] ) ? sanitize_text_field( wp_unslash( $_POST['job'] ) ) : '';
					$answer = ( new JobService() )->dismiss( $actor, $job, false );

					// Someone else may have dismissed the row, or its items are in order now.
					return Screens::url( Screens::OVERVIEW, array( 'notice' => empty( $answer['changed'] ) ? 'nothing_to_dismiss' : 'dismissed' ) );

				case 'dismiss_offer':
					// "Not now" on an offer to translate a language again.
					$edition = isset( $_POST['edition'] ) ? sanitize_key( wp_unslash( $_POST['edition'] ) ) : '';
					$answer  = ( new TranslateAgainOffers() )->dismiss( $actor, $edition, false );

					return Screens::url( Screens::OVERVIEW, array( 'notice' => empty( $answer['changed'] ) ? 'nothing_to_dismiss' : 'offer_dismissed' ) );

				case 'translate_by_hand':
					( new SettingsService() )->update( $actor, array( 'setup' => array( 'translate_by_hand' => true ) ) );
					return Screens::url( Screens::OVERVIEW, array( 'notice' => 'by_hand' ) );

				case 'switcher_placed':
					( new SettingsService() )->update( $actor, array( 'setup' => array( 'switcher_placed' => true ) ) );
					return Screens::url( Screens::OVERVIEW, array( 'notice' => 'place_myself' ) );

				case 'place_switcher':
					$placement = isset( $_POST['placement'] ) ? sanitize_key( wp_unslash( $_POST['placement'] ) ) : '';
					( new PlacementService() )->place( $actor, $placement );
					return Screens::url( Screens::OVERVIEW, array( 'notice' => 'menu' === $placement ? 'placed_menu' : 'placed_header' ) );
			}//end switch
		} catch ( ServiceError $error ) {
			self::$error = $error;
		}//end try

		return null;
	}

	/**
	 * Render the screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( Capabilities::TRANSLATE ) && ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to see SiteChorus.', 'sitechorus' ), '', array( 'response' => 403 ) );
		}

		if ( ! self::data_readable() ) {
			Ui::page_start( __( 'SiteChorus', 'sitechorus' ), array( 'mark' => true ) );
			Ui::notice( 'error', __( 'SiteChorus could not read its data. Reload the page. If this keeps happening, deactivate and activate the plugin to repair its tables.', 'sitechorus' ) );
			Ui::page_end();
			return;
		}

		if ( PolylangImportScreen::VIEW === Ui::query_arg( 'view' ) ) {
			PolylangImportScreen::render();
			return;
		}

		if ( PolylangDetector::waiting_for_import() ) {
			self::render_waiting();
			return;
		}

		if ( SeoCheckScreen::VIEW === Ui::query_arg( 'view' ) ) {
			SeoCheckScreen::render();
			return;
		}

		$actor = Actor::current();

		// Counting reads content; someone who manages without translating sees the site's counts.
		$reader   = $actor->can( Capabilities::TRANSLATE ) ? $actor : Actor::system();
		$registry = new EditionRegistry();
		$coverage = new Coverage( $registry );
		$service  = new SiteStatus( $registry, $coverage );
		// Every row: the card folds the "not checked yet" rows into one before it keeps eight.
		$status     = $service->status( $reader, null );
		$can_manage = current_user_can( Capabilities::MANAGE );
		$setup      = $can_manage ? $status['setup'] : null;
		$first_run  = null !== $setup && ! $setup['done'];

		Ui::page_start(
			__( 'SiteChorus', 'sitechorus' ),
			array(
				'mark'  => true,
				'intro' => $first_run
					? __( 'Add a language, translate your content and go live. Visitors see nothing until you say so.', 'sitechorus' )
					: __( 'How far your site is translated, and what needs you.', 'sitechorus' ),
			)
		);

		self::render_notices( $registry );

		// The live Overview's primary action is the Translate card: first in the page, so it leads the stacked column on small screens and sits at the top of the side column on wide ones.
		echo '<div class="sc-cols' . ( $first_run ? '' : ' sc-cols--lead' ) . '">';

		if ( ! $first_run ) {
			echo '<div class="sc-stack sc-col-lead">';
			self::render_translate_card( $reader, $registry, $coverage );
			self::render_hidden_cards( $reader, $registry, $coverage );
			echo '</div>';
		}

		echo '<div class="sc-stack sc-col-main">';

		// Above the setup checklist: the offer to take the site over from Polylang.
		PolylangImportScreen::render_card();

		if ( null !== $setup && $first_run ) {
			// Scheduled tasks that do not run hold up the first runs too, so that one row stays above the checklist.
			self::render_attention( array_values( array_filter( $status['attention'], static fn ( array $row ): bool => 'scheduled_tasks_off' === $row['kind'] ) ), $registry );
			self::render_setup( $setup );
		} else {
			self::render_attention( self::folded( $status['attention'], $service, $reader ), $registry );
			self::render_coverage( $reader, $registry, $coverage, $status['site'] );
		}

		if ( $can_manage ) {
			self::render_activity( $actor );
		}

		echo '</div><div class="sc-stack sc-col-side">';

		if ( $first_run ) {
			self::render_site( $status['site'], $status['warnings'], $registry );
		} else {
			self::render_warnings( $status['warnings'], $registry );
			self::render_stats( $status['stats'] );
			self::render_running( $status['running_jobs'] );
		}

		if ( count( $registry->all() ) > 1 ) {
			self::render_languages( $registry );
		}

		SeoCheckScreen::render_card( $registry );

		echo '</div></div>';

		Ui::page_end(
			$first_run
				? array( 'wp sitechorus status', 'wp sitechorus editions create <id> --language=<tag> --locale=<locale> --name=<name>', 'wp sitechorus switcher place header', 'wp sitechorus editions launch <id>' )
				: array( 'wp sitechorus status', 'wp sitechorus coverage' ),
			array( 'GET /wp-json/sitechorus/v1/status', 'GET /wp-json/sitechorus/v1/coverage' )
		);
	}

	/**
	 * The Overview while SiteChorus waits for the import from Polylang: the
	 * import only, without the checklist, the coverage or "Add a language".
	 */
	private static function render_waiting(): void {
		Ui::page_start(
			__( 'SiteChorus', 'sitechorus' ),
			array(
				'mark'  => true,
				'intro' => __( 'SiteChorus found Polylang. Nothing changes for visitors until you import.', 'sitechorus' ),
			)
		);

		if ( null !== self::$error ) {
			Ui::notice( 'error', self::$error->getMessage() );
		}

		echo '<div class="sc-stack">';
		PolylangImportScreen::render_waiting_card();
		echo '</div>';

		Ui::page_end( array( 'wp sitechorus import polylang --dry-run --format=table', 'wp sitechorus import polylang --yes' ), array( 'POST /wp-json/sitechorus/v1/imports/polylang {"dry_run": true}' ) );
	}

	/**
	 * Result notices after a redirect, and the error of a refused change.
	 *
	 * @param EditionRegistry $registry Editions.
	 */
	private static function render_notices( EditionRegistry $registry ): void {
		$edition = $registry->find( Ui::query_arg( 'edition' ) );
		$name    = null === $edition ? '' : $edition->name;
		$files   = null === $edition ? '' : sprintf( '%1$s (%2$s)', $edition->name, $edition->locale );

		// Languages sends people back here after adding a language, going live and installing language files.
		Ui::result_notice(
			array(
				'by_hand'            => array( 'success', __( 'Noted. You translate page by page in the editor, whenever you like.', 'sitechorus' ) ),
				'place_myself'       => array( 'success', __( 'Noted. Add the switcher where you want it: as a block, a menu item or the shortcode [sitechorus_switcher].', 'sitechorus' ) ),
				'polylang_not_now'   => array( 'success', __( 'Noted. You can still import from Polylang later from the Languages screen.', 'sitechorus' ) ),
				'dismissed'          => array( 'success', __( 'Removed the run from Needs attention. Its failed items can still be retried on the Jobs screen.', 'sitechorus' ) ),
				'offer_dismissed'    => array( 'success', __( 'Removed the offer from Needs attention. Its pages can still be translated again from Translations.', 'sitechorus' ) ),
				'nothing_to_dismiss' => array( 'success', __( 'Nothing to dismiss.', 'sitechorus' ) ),
				'placed_header'      => array( 'success', __( 'Added the switcher to your header. Open the Site Editor to move or style it.', 'sitechorus' ) ),
				'placed_menu'        => array( 'success', __( 'Added the switcher to your main menu. Open Appearance → Menus to move it.', 'sitechorus' ) ),
				/* translators: %s: Language name. */
				'added'              => array( 'success', sprintf( __( 'Added %s. It stays hidden until you make it live.', 'sitechorus' ), $name ) ),
				'added_files_failed' => array( 'warning', LanguagesScreen::added_files_failed_sentence( $name, $files ) ),
				/* translators: %s: Language name. */
				'launched'           => array( 'success', sprintf( __( '%s is live. Visitors can see it now.', 'sitechorus' ), $name ) ),
				'installed'          => array( 'success', LanguagesScreen::installed_sentence( $name, absint( Ui::query_arg( 'count' ) ) ) ),
				'install_failed'     => array( 'error', LanguagesScreen::install_failed_sentence( $files, absint( Ui::query_arg( 'failed' ) ) ) ),
				/* translators: 1: Number of translations, 2: Language name. */
				'marked'             => array( 'success', sprintf( _n( 'Marked %1$s %2$s translation as up to date.', 'Marked %1$s %2$s translations as up to date.', absint( Ui::query_arg( 'count' ) ), 'sitechorus' ), number_format_i18n( absint( Ui::query_arg( 'count' ) ) ), $name ) ),
				/* translators: 1: Number of translations, 2: Language name, 3: Number of translations not marked. */
				'marked_some'        => array( 'warning', sprintf( _n( 'Marked %1$s %2$s translation as up to date. %3$s could not be marked; you may not have the rights for them, or they need a look in Translations.', 'Marked %1$s %2$s translations as up to date. %3$s could not be marked; you may not have the rights for them, or they need a look in Translations.', absint( Ui::query_arg( 'count' ) ), 'sitechorus' ), number_format_i18n( absint( Ui::query_arg( 'count' ) ) ), $name, number_format_i18n( absint( Ui::query_arg( 'skipped' ) ) ) ) ),
				/* translators: %s: Number of translations. */
				'marked_all'         => array( 'success', sprintf( _n( 'Marked %s translation as up to date.', 'Marked %s translations as up to date.', absint( Ui::query_arg( 'count' ) ), 'sitechorus' ), number_format_i18n( absint( Ui::query_arg( 'count' ) ) ) ) ),
				/* translators: 1: Number of translations, 2: Number of translations not marked. */
				'marked_all_some'    => array( 'warning', sprintf( _n( 'Marked %1$s translation as up to date. %2$s could not be marked; you may not have the rights for them, or they need a look in Translations.', 'Marked %1$s translations as up to date. %2$s could not be marked; you may not have the rights for them, or they need a look in Translations.', absint( Ui::query_arg( 'count' ) ), 'sitechorus' ), number_format_i18n( absint( Ui::query_arg( 'count' ) ) ), number_format_i18n( absint( Ui::query_arg( 'skipped' ) ) ) ) ),
			)
		);

		if ( null !== self::$error ) {
			Ui::notice( 'error', self::$error->getMessage() );
		}
	}

	/**
	 * The setup checklist card.
	 *
	 * @param array{done:bool,steps:list<array<string,mixed>>} $setup Checklist from the status.
	 */
	private static function render_setup( array $setup ): void {
		$steps = $setup['steps'];
		$done  = count( array_filter( $steps, static fn ( array $step ): bool => true === $step['done'] ) );
		$total = count( $steps );

		Ui::padded_card_start( __( 'Set up SiteChorus', 'sitechorus' ), 'sitechorus-setup-title' );
		/* translators: 1: Steps done, 2: Number of steps. */
		echo '<p class="sc-sub">' . esc_html( sprintf( __( '%1$s of %2$s steps done.', 'sitechorus' ), number_format_i18n( $done ), number_format_i18n( $total ) ) ) . '</p>';
		Ui::progress( $done, $total, __( 'Setup progress', 'sitechorus' ) );
		Ui::steps_start();

		foreach ( $steps as $index => $step ) {
			Ui::step_start( $index + 1, (string) $step['title'], (string) $step['text'], true === $step['done'], true === $step['current'] );
			self::render_step_actions( $step );
			Ui::step_end();
		}

		Ui::steps_end();
		Ui::card_end();
	}

	/**
	 * The actions of one checklist step. Only the current step has a
	 * primary button; done steps show a quiet link.
	 *
	 * @param array<string,mixed> $step Step from the status.
	 */
	private static function render_step_actions( array $step ): void {
		$action    = self::action( $step['action'] ?? null );
		$secondary = self::action( $step['secondary'] ?? null );
		$link      = self::action( $step['link'] ?? null );
		$title     = (string) $step['title'];

		if ( true === $step['done'] ) {
			if ( null !== $action ) {
				Ui::link( $action['url'], $action['label'], 'link', $title );
			}

			return;
		}

		// The current step holds the one filled button; a step that can be used before it (the switcher, Go live) is outlined.
		$current   = true === $step['current'];
		$available = $current || true === ( $step['available'] ?? false );
		$style     = $current ? 'primary' : 'secondary';

		if ( ! $available || ( null === $action && null === $link ) ) {
			return;
		}

		switch ( $step['id'] ) {
			case 'add_language':
				if ( null !== $action ) {
					Ui::link( add_query_arg( 'from', 'overview', $action['url'] ), $action['label'], 'primary', '', true );
				}
				break;

			case 'translate':
				// Drafts and "by hand" lead to the Translations list; otherwise the step translates.
				if ( null !== $action && 'POST /jobs' !== $action['api'] ) {
					Ui::link( $action['url'], $action['label'], 'primary' );
				} elseif ( null !== $action ) {
					// The step's address is Translations with what is missing in the new language.
					wp_parse_str( (string) wp_parse_url( $action['url'], PHP_URL_QUERY ), $parsed );
					$query = array();

					foreach ( array( 'edition', 'status' ) as $name ) {
						if ( is_string( $parsed[ $name ] ?? null ) ) {
							$query[ $name ] = $parsed[ $name ];
						}
					}

					TranslateButton::render( $action['label'], TranslateRequest::from_args( $query + array( 'from' => 'overview' ), new EditionRegistry() ), 'primary', '', '', Screens::url( Screens::TRANSLATIONS, $query ) );
				}

				if ( null !== $secondary ) {
					self::render_answer( 'translate_by_hand', $secondary['label'], 'link' );
				}
				break;

			case 'switcher':
				if ( null === $action ) {
					break;
				}

				if ( 'PATCH /settings' === $action['api'] ) {
					self::render_answer( 'switcher_placed', $action['label'], $style );
					echo '<ul class="sc-howto"><li>' . esc_html__( 'In the Site Editor, add the Language switcher block.', 'sitechorus' ) . '</li><li>' . esc_html__( 'In Appearance → Menus, add the Language switcher menu item.', 'sitechorus' ) . '</li><li>' . esc_html__( 'In any post or widget, add the shortcode [sitechorus_switcher].', 'sitechorus' ) . '</li></ul>';
					break;
				}

				Ui::button_form(
					Screens::url( Screens::OVERVIEW ),
					self::NONCE_ACTION,
					self::NONCE_FIELD,
					array(
						'sitechorus_action' => 'place_switcher',
						'placement'         => 'menu' === ( new PlacementService() )->suggested()['placement'] ? 'menu' : 'header',
					),
					$action['label'],
					$style
				);

				if ( null !== $secondary ) {
					self::render_answer( 'switcher_placed', $secondary['label'], 'link' );
				}
				break;

			case 'go_live':
				if ( null !== $action ) {
					Ui::link( add_query_arg( 'from', 'overview', $action['url'] ), $action['label'], $style, '', true );
				}

				if ( null !== $link ) {
					Ui::link( $link['url'], $link['label'], 'link', '', false, true );
				}
				break;
		}//end switch
	}

	/**
	 * An action of the status as plain strings, or null.
	 *
	 * @param mixed $action Action from the status.
	 * @return array{label:string,url:string,api:string}|null
	 */
	private static function action( mixed $action ): ?array {
		if ( ! is_array( $action ) ) {
			return null;
		}

		return array(
			'label' => (string) ( $action['label'] ?? '' ),
			'url'   => (string) ( $action['url'] ?? '' ),
			'api'   => (string) ( $action['api'] ?? '' ),
		);
	}

	/**
	 * A form that records one of the checklist's answers.
	 *
	 * @param string $answer `translate_by_hand` or `switcher_placed`.
	 * @param string $label  Button label.
	 * @param string $style  `primary` or `link`.
	 */
	private static function render_answer( string $answer, string $label, string $style ): void {
		Ui::button_form( Screens::url( Screens::OVERVIEW ), self::NONCE_ACTION, self::NONCE_FIELD, array( 'sitechorus_action' => $answer ), $label, $style );
	}

	/**
	 * Every row of Needs attention with the "not checked yet" rows of all
	 * languages folded into one (`SiteStatus::not_checked_summary()`), in
	 * the place of the first of them: last, as the status orders them.
	 *
	 * @param list<array<string,mixed>> $attention Every row from the status.
	 * @param SiteStatus                $service   The status service the screen reads.
	 * @param Actor                     $reader    Who reads.
	 * @return list<array<string,mixed>>
	 */
	private static function folded( array $attention, SiteStatus $service, Actor $reader ): array {
		$rows   = array();
		$folded = false;

		foreach ( $attention as $row ) {
			if ( 'not_checked' !== $row['kind'] ) {
				$rows[] = $row;
				continue;
			}

			if ( ! $folded ) {
				$folded  = true;
				$summary = $service->not_checked_summary( $reader );

				if ( null !== $summary ) {
					$rows[] = $summary;
				}
			}
		}

		return $rows;
	}

	/**
	 * The "Needs attention" card, only when something does: real problems
	 * first in the bad tone, paused runs in the info tone, the rest in the
	 * card's tone (`Labels::attention_tone()`), at most eight rows, and
	 * "See all in Translations" when rows were left out. The count beside
	 * the title counts every row the card has, before the cut.
	 *
	 * @param list<array<string,mixed>> $attention Rows from the status, folded.
	 * @param EditionRegistry           $registry  Editions.
	 */
	private static function render_attention( array $attention, EditionRegistry $registry ): void {
		// A hidden language ready to go live is its own card, so the same fact is not shown twice.
		$attention = array_values( array_filter( $attention, static fn ( array $row ): bool => 'ready_to_launch' !== $row['kind'] ) );

		if ( array() === $attention ) {
			return;
		}

		$count = count( $attention );
		$shown = array_slice( $attention, 0, SiteStatus::ATTENTION_LIMIT );

		/* translators: %s: Number of items. */
		Ui::card_start( __( 'Needs attention', 'sitechorus' ), 'sitechorus-attention-title', '', '', 'sc-card--warm', sprintf( _n( '%s item', '%s items', $count, 'sitechorus' ), number_format_i18n( $count ) ) );
		// Under 782 px each row's buttons go under its sentence (sc-attention-list).
		echo '<ul class="sc-list sc-attention-list">';

		foreach ( $shown as $row ) {
			$action = (array) $row['action'];
			$tone   = Labels::attention_tone( (string) $row['kind'] );
			$kind   = Labels::attention_kind( (string) $row['kind'] );

			echo '<li' . ( '' === $tone ? '' : ' class="sc-attention--' . esc_attr( $tone ) . '"' ) . '><div><div class="sc-list-title">' . esc_html( (string) $row['sentence'] ) . '</div><div class="sc-list-meta">' . ( '' === $tone ? esc_html( $kind ) : '<span class="sc-chip sc-chip--' . esc_attr( $tone ) . '">' . esc_html( $kind ) . '</span>' ) . '</div></div><div class="sc-attention-actions">';

			if ( 'language_files' === $row['kind'] ) {
				LanguagesScreen::render_install_button( SiteStatus::missing_files( $registry ) );
			} elseif ( 'POST /jobs/estimate' === ( $action['api'] ?? null ) || ( 'notes_changed' === $row['kind'] && 'POST /jobs' === ( $action['api'] ?? null ) ) ) {
				// The Translate dialog: "Update them" and "Translate them" with the pages an automatic run missed, "Translate again" with every version of the language and "Translate again" ticked.
				self::render_translate_button( (string) $action['label'], (string) $action['url'], (string) $row['sentence'], 'secondary', $registry );
			} else {
				// UnSpar's purchase page opens in a second tab, so nothing here is lost.
				$external = ! str_starts_with( (string) $action['url'], admin_url() );

				Ui::link( (string) $action['url'], (string) $action['label'], 'secondary', (string) $row['sentence'], 'ready_to_launch' === $row['kind'], $external );
			}

			$secondary = is_array( $row['secondary'] ?? null ) ? $row['secondary'] : null;

			if ( null !== $secondary && in_array( $row['kind'], array( 'run_failed_items', 'run_stopped' ), true ) ) {
				// A run's row: "Dismiss" removes it for everyone, with a form that posts to this screen.
				if ( 1 === preg_match( '#^POST /jobs/([0-9A-HJKMNP-TV-Z]{26})/dismiss$#', (string) $secondary['api'], $run ) ) {
					echo ' ';
					Ui::button_form(
						Screens::url( Screens::OVERVIEW ),
						self::NONCE_ACTION,
						self::NONCE_FIELD,
						array(
							'sitechorus_action' => 'dismiss_run',
							'job'               => $run[1],
						),
						(string) $secondary['label'],
						'link',
						(string) $row['sentence']
					);
				}
			} elseif ( null !== $secondary && 'notes_changed' === $row['kind'] ) {
				// "Not now" removes the offer for everyone, with a form that posts to this screen.
				echo ' ';
				Ui::button_form(
					Screens::url( Screens::OVERVIEW ),
					self::NONCE_ACTION,
					self::NONCE_FIELD,
					array(
						'sitechorus_action' => 'dismiss_offer',
						'edition'           => (string) $row['edition'],
					),
					(string) $secondary['label'],
					'link',
					(string) $row['sentence']
				);
			} elseif ( null !== $secondary && 'not_checked' === $row['kind'] ) {
				// "Mark all as up to date" asks once on its confirm page.
				echo ' ';
				Ui::link( add_query_arg( 'from', 'overview', (string) $secondary['url'] ), (string) $secondary['label'], 'link', (string) $row['sentence'], true );
			} elseif ( null !== $secondary ) {
				// "Update them": the Translate dialog with the pages the automatic update left outdated.
				echo ' ';
				self::render_translate_button( (string) $secondary['label'], (string) $secondary['url'], (string) $row['sentence'], 'link', $registry );
			}//end if

			echo '</div></li>';
		}//end foreach

		echo '</ul>';

		if ( $count > count( $shown ) ) {
			echo '<p class="sc-card-more"><a href="' . esc_url( Screens::url( Screens::TRANSLATIONS ) ) . '">' . esc_html__( 'See all in Translations', 'sitechorus' ) . '</a></p>';
		}

		Ui::card_end();
	}

	/**
	 * A row's button that opens the Translate dialog with the request its
	 * address names.
	 *
	 * @param string          $label    Label.
	 * @param string          $url      The dialog page's address.
	 * @param string          $subject  The row's sentence, for screen readers.
	 * @param string          $style    `secondary` or `link`.
	 * @param EditionRegistry $registry Editions.
	 */
	private static function render_translate_button( string $label, string $url, string $subject, string $style, EditionRegistry $registry ): void {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$args = array();

		foreach ( $query as $name => $value ) {
			if ( is_string( $value ) ) {
				$args[ (string) $name ] = $value;
			}
		}

		TranslateButton::render( $label, TranslateRequest::from_args( $args, $registry ), $style, '', $subject );
	}

	/**
	 * The Coverage card: one row per language besides the main one, the
	 * "By content type" disclosure and the main language's line.
	 *
	 * @param Actor               $actor    Who reads.
	 * @param EditionRegistry     $registry Editions.
	 * @param Coverage            $coverage Coverage counter.
	 * @param array<string,mixed> $site     Site facts from the status.
	 */
	private static function render_coverage( Actor $actor, EditionRegistry $registry, Coverage $coverage, array $site ): void {
		$main   = $registry->main();
		$rows   = self::summed( $coverage->rows( $actor ) );
		$others = array_values( array_filter( $registry->all(), static fn ( Edition $edition ): bool => $edition->id !== $main->id && isset( $rows[ $edition->id ] ) ) );
		$left   = array() !== array_filter( $rows, static fn ( array $row ): bool => $row['left_untranslated'] > 0 );
		$market = array() !== array_filter( $rows, static fn ( array $row ): bool => $row['market_pages'] > 0 );

		Ui::card_start( __( 'Coverage', 'sitechorus' ), 'sitechorus-coverage-title', Screens::url( Screens::TRANSLATIONS ), __( 'Open Translations', 'sitechorus' ), 'sc-coverage' );

		if ( true !== ( $site['counting']['done'] ?? true ) ) {
			echo '<div class="sc-card--pad">';
			Ui::callout(
				'info',
				/* translators: %s: Number of posts and terms assigned so far. */
				sprintf( __( 'Counting your content. This takes a moment on large sites. %s items are counted so far.', 'sitechorus' ), number_format_i18n( (int) ( $site['counting']['assigned'] ?? 0 ) ) ),
				Screens::url( Screens::OVERVIEW ),
				__( 'Refresh', 'sitechorus' )
			);
			echo '</div>';
		}

		if ( array() === $others ) {
			Ui::empty_state(
				__( 'No language to translate into yet', 'sitechorus' ),
				current_user_can( Capabilities::MANAGE )
					? __( 'Coverage shows here once your site has a second language.', 'sitechorus' )
					: __( 'Coverage shows here once your site has a second language. Ask an administrator to add one.', 'sitechorus' )
			);
			Ui::card_end();
			return;
		}

		$columns = array(
			array( 'label' => __( 'Language', 'sitechorus' ) ),
			array(
				'label' => __( 'Up to date', 'sitechorus' ),
				'class' => 'sc-num',
			),
			array(
				'label' => __( 'Outdated', 'sitechorus' ),
				'class' => 'sc-num',
			),
			array(
				'label' => __( 'Missing', 'sitechorus' ),
				'class' => 'sc-num',
			),
			array(
				'label' => __( 'Draft', 'sitechorus' ),
				'class' => 'sc-num',
			),
			array(
				'label' => __( 'Not checked yet', 'sitechorus' ),
				'class' => 'sc-num sc-num--long',
			),
		);

		// The status columns of a row add up to its total.
		$statuses = array(
			'up_to_date'       => __( 'Up to date', 'sitechorus' ),
			'outdated'         => __( 'Outdated', 'sitechorus' ),
			'missing'          => __( 'Missing', 'sitechorus' ),
			'draft'            => __( 'Draft', 'sitechorus' ),
			'unknown_baseline' => __( 'Not checked yet', 'sitechorus' ),
		);

		if ( $left ) {
			$columns[]                     = array(
				'label' => __( 'Left untranslated', 'sitechorus' ),
				'class' => 'sc-num sc-num--long',
			);
			$statuses['left_untranslated'] = __( 'Left untranslated', 'sitechorus' );
		}

		// Pages a language shows at its own address: neither translated nor missing, so the row still adds up.
		if ( $market ) {
			$columns[]                = array(
				'label' => __( 'Market pages', 'sitechorus' ),
				'class' => 'sc-num sc-num--long',
			);
			$statuses['market_pages'] = __( 'Market pages', 'sitechorus' );
		}

		$columns[] = array(
			'label' => __( 'Words to translate', 'sitechorus' ),
			'class' => 'sc-num sc-num--long',
		);
		$columns[] = array(
			'label'  => __( 'Action', 'sitechorus' ),
			'hidden' => true,
		);

		// Where the table does not fit its column, it scrolls inside the card as a region named by the card's heading.
		Ui::table_start( $columns, __( 'Coverage per language', 'sitechorus' ), count( $others ) > 6, array(), 'sitechorus-coverage-title' );

		foreach ( $others as $edition ) {
			$row = $rows[ $edition->id ];

			echo '<tr>';
			Ui::cell_start( __( 'Language', 'sitechorus' ) );
			echo '<strong>' . esc_html( $edition->name ) . '</strong>';
			Ui::native_name( $edition );
			echo ' ';
			Ui::state_pill( $edition );
			echo '</td>';

			foreach ( $statuses as $status => $label ) {
				Ui::cell_start( $label, 'sc-num' );

				if ( $row[ $status ] > 0 ) {
					echo '<a class="sc-num" href="' . esc_url(
						Screens::url(
							Screens::TRANSLATIONS,
							array(
								'edition' => $edition->id,
								'status'  => 'market_pages' === $status ? TranslationState::STATUS_MARKET_PAGE : $status,
							)
						)
					) . '">' . esc_html( number_format_i18n( $row[ $status ] ) ) . '<span class="screen-reader-text"> ' . esc_html( $label ) . ', ' . esc_html( $edition->name ) . '</span></a>';
				} else {
					echo '<span class="sc-muted">' . esc_html( number_format_i18n( 0 ) ) . '</span>';
				}

				echo '</td>';
			}//end foreach

			Ui::cell( __( 'Words to translate', 'sitechorus' ), number_format_i18n( $row['words_to_translate'] ), 'sc-num' );
			Ui::cell_start( '', 'sc-actions' );

			if ( 0 === $row['missing'] && 0 === $row['outdated'] && 0 === $row['draft'] ) {
				// Translations not checked yet are not known to be up to date, and a row whose pages are all left untranslated or shown as market pages has nothing up to date.
				echo '<span class="sc-muted">' . esc_html( 0 === $row['unknown_baseline'] && $row['up_to_date'] > 0 ? __( 'Up to date', 'sitechorus' ) : __( 'Nothing missing', 'sitechorus' ) ) . '</span>';
			} elseif ( 0 === $row['missing'] && $row['draft'] > 0 ) {
				// Drafts are not translated yet: visitors do not see them.
				Ui::link(
					Screens::url(
						Screens::TRANSLATIONS,
						array(
							'edition' => $edition->id,
							'status'  => 'draft',
						)
					),
					__( 'Open the drafts', 'sitechorus' ),
					'secondary',
					$edition->name
				);
			} elseif ( $row['missing'] > 0 ) {
				$missing = array(
					'edition' => $edition->id,
					'status'  => 'missing',
				);

				TranslateButton::render(
					/* translators: %s: Number of missing items. */
					sprintf( __( 'Translate %s missing', 'sitechorus' ), number_format_i18n( $row['missing'] ) ),
					TranslateRequest::from_args( $missing + array( 'from' => 'overview' ), $registry ),
					'secondary',
					'',
					$edition->name,
					Screens::url( Screens::TRANSLATIONS, $missing )
				);
			}//end if

			echo '</td></tr>';
		}//end foreach

		$main_counts = $coverage->originals( $actor )[ $main->id ] ?? array(
			'posts' => 0,
			'terms' => 0,
			'words' => 0,
		);

		echo '<tr>';
		Ui::cell_start( __( 'Language', 'sitechorus' ), 'sc-muted' );
		echo esc_html( $main->name ) . ' ';
		Ui::main_pill();
		echo '</td><td colspan="' . esc_attr( (string) ( count( $statuses ) + 1 ) ) . '" class="sc-num sc-muted" data-label="' . esc_attr__( 'Content', 'sitechorus' ) . '">';
		echo esc_html(
			sprintf(
				/* translators: 1: Number of items, 2: Number of words. */
				_n( '%1$s item, %2$s words', '%1$s items, %2$s words', $main_counts['posts'] + $main_counts['terms'], 'sitechorus' ),
				number_format_i18n( $main_counts['posts'] + $main_counts['terms'] ),
				number_format_i18n( $main_counts['words'] )
			)
		);
		echo '</td><td></td></tr>';

		Ui::table_end();

		self::render_markets( $actor, $registry, $coverage, $others );
		self::render_images( $actor, $coverage, $others );
		self::render_titles( $actor, $others );

		echo '<div class="sc-actions-bar">';
		Ui::disclosure_start( 'coverage-by-type', __( 'By content type', 'sitechorus' ) );
		self::render_by_type( $actor, $coverage, $others );
		Ui::disclosure_end();
		echo '</div>';

		Ui::card_end();
	}

	/**
	 * Under the coverage table, one line per language that shows market
	 * pages (`ux.md` 5.1): "German (Austria) shows 76 market pages and 3
	 * pages of its own. 430 pages and posts stay at their German address."
	 * From its coverage of pages and posts.
	 *
	 * @param Actor           $actor    Who reads.
	 * @param EditionRegistry $registry Editions.
	 * @param Coverage        $coverage Coverage counter.
	 * @param array           $editions Languages besides the main one.
	 * @phpstan-param list<Edition> $editions
	 */
	private static function render_markets( Actor $actor, EditionRegistry $registry, Coverage $coverage, array $editions ): void {
		$document = $registry->document();
		$markets  = array_values( array_filter( $editions, static fn ( Edition $edition ): bool => MarketPages::uses_market_pages( $edition, $document ) ) );

		if ( array() === $markets ) {
			return;
		}

		$posts     = self::post_counts( $coverage->rows( $actor ) );
		$originals = $coverage->originals( $actor );
		$facts     = new LaunchFacts( $registry, $coverage );
		$lines     = array();

		foreach ( $markets as $edition ) {
			$counts = array(
				'written'           => $originals[ $edition->id ]['posts'] ?? 0,
				'left_untranslated' => $coverage->left_in( $actor, $edition, LaunchFacts::stand_ins( $edition ) )['posts'],
			);

			$sentence = implode( ' ', array_filter( array( self::market_sentence( $edition, $counts + ( $posts[ $edition->id ] ?? array() ) ), $facts->market_terms_sentence( $actor, $edition ) ), static fn ( string $text ): bool => '' !== $text ) );

			if ( '' !== $sentence ) {
				$lines[] = array( $edition->id, $sentence );
			}
		}

		if ( array() === $lines ) {
			return;
		}

		echo '<div class="sc-card--pad sc-stack">';

		foreach ( $lines as list( $id, $sentence ) ) {
			echo '<p class="sc-muted" data-sitechorus-market-coverage="' . esc_attr( $id ) . '">' . esc_html( $sentence ) . '</p>';
		}

		echo '</div>';
	}

	/**
	 * What a language that shows market pages shows of the pages and posts:
	 * "German (Austria) shows 76 market pages and 3 pages of its own. 430
	 * pages and posts stay at their German address.", naming only what
	 * exists; empty when nothing does. Its own pages are its published
	 * versions and what is written in it, as the go-live dialog counts
	 * them, and what stays is what a language that stands in has
	 * (`Coverage::left_in()`), all of them named: "stay at their German
	 * (Austria) or German address" (`LaunchFacts::stand_in_name()`).
	 *
	 * @param Edition           $edition Language.
	 * @param array<string,int> $posts   Its counts of pages and posts (`post_counts()`), with those written in it as `written`.
	 * @return string
	 */
	public static function market_sentence( Edition $edition, array $posts ): string {
		$market = $posts['market_pages'] ?? 0;
		$own    = ( $posts['up_to_date'] ?? 0 ) + ( $posts['outdated'] ?? 0 ) + ( $posts['unknown_baseline'] ?? 0 ) + ( $posts['written'] ?? 0 );
		$stay   = $posts['left_untranslated'] ?? 0;
		/* translators: %s: Number of market pages. */
		$pages = sprintf( _n( '%s market page', '%s market pages', $market, 'sitechorus' ), number_format_i18n( $market ) );
		/* translators: %s: Number of pages and posts of the language's own. */
		$mine      = sprintf( _n( '%s page of its own', '%s pages of its own', $own, 'sitechorus' ), number_format_i18n( $own ) );
		$sentences = array();

		if ( $market > 0 && $own > 0 ) {
			/* translators: 1: Language name, such as "German (Austria)", 2: Number of market pages, such as "76 market pages", 3: Number of its own pages, such as "3 pages of its own". */
			$sentences[] = sprintf( __( '%1$s shows %2$s and %3$s.', 'sitechorus' ), $edition->name, $pages, $mine );
		} elseif ( $market > 0 || $own > 0 ) {
			/* translators: 1: Language name, such as "German (Austria)", 2: What it shows, such as "76 market pages". */
			$sentences[] = sprintf( __( '%1$s shows %2$s.', 'sitechorus' ), $edition->name, $market > 0 ? $pages : $mine );
		}

		if ( $stay > 0 ) {
			/* translators: 1: Number of pages and posts, 2: Name of the language that stands in, such as "German", or "German (Austria) or German". */
			$sentences[] = sprintf( _n( '%1$s page or post stays at its %2$s address.', '%1$s pages and posts stay at their %2$s address.', $stay, 'sitechorus' ), number_format_i18n( $stay ), LaunchFacts::stand_in_name( $edition ) );
		}

		return implode( ' ', $sentences );
	}

	/**
	 * Coverage of pages and posts summed per language: the counts the
	 * market sentences use.
	 *
	 * @param list<array<string,mixed>> $rows Coverage rows by edition and kind.
	 * @return array<string,array<string,int>>
	 */
	private static function post_counts( array $rows ): array {
		$posts = array();

		foreach ( $rows as $row ) {
			if ( ObjectRef::POST !== $row['kind'] ) {
				continue;
			}

			foreach ( array( 'market_pages', 'up_to_date', 'outdated', 'unknown_baseline', 'left_untranslated' ) as $count ) {
				$posts[ (string) $row['edition'] ][ $count ] = ( $posts[ (string) $row['edition'] ][ $count ] ?? 0 ) + (int) $row[ $count ];
			}
		}

		return $posts;
	}

	/**
	 * Under the coverage table, per language whose images miss texts: "12
	 * images need texts in English." with "Translate", which opens the
	 * Translate dialog with those images (`{ media: { filter: { edition,
	 * status: "missing" } } }`), or its page without JavaScript. Coverage
	 * counts the images, not their words (`Coverage::media()`).
	 *
	 * @param Actor    $actor    Who reads.
	 * @param Coverage $coverage Coverage counter.
	 * @param array    $editions Languages besides the main one.
	 * @phpstan-param list<Edition> $editions
	 */
	private static function render_images( Actor $actor, Coverage $coverage, array $editions ): void {
		$missing = array_column( $coverage->media( $actor ), 'missing', 'edition' );
		$lines   = array_values( array_filter( $editions, static fn ( Edition $edition ): bool => (int) ( $missing[ $edition->id ] ?? 0 ) > 0 ) );

		if ( array() === $lines ) {
			return;
		}

		echo '<ul class="sc-list sc-attention-list sc-coverage-images">';

		foreach ( $lines as $edition ) {
			$count = (int) $missing[ $edition->id ];

			/* translators: 1: Number of images, 2: Language name. */
			echo '<li><div class="sc-list-title">' . esc_html( sprintf( _n( '%1$s image needs texts in %2$s.', '%1$s images need texts in %2$s.', $count, 'sitechorus' ), number_format_i18n( $count ), $edition->name ) ) . '</div><div>';
			/* translators: %s: Language name. */
			TranslateButton::render( __( 'Translate', 'sitechorus' ), TranslateRequest::missing_media( array( $edition->id ), 'overview' ), 'secondary', '', sprintf( __( 'the texts of images in %s', 'sitechorus' ), $edition->name ) );
			echo '</div></li>';
		}

		echo '</ul>';
	}

	/**
	 * After the lines about images, per language besides the main one whose
	 * pages share titles, which search engines may take for duplicates: "2
	 * titles in English are used by more than one page." with "Show them",
	 * which opens Search engines, where the pages are listed, for people who
	 * may open it. The numbers are the last SEO check's
	 * (`SeoCheck::shared_titles()`): comparing the titles reads every
	 * published page, which no page load does.
	 *
	 * @param Actor $actor    Who reads.
	 * @param array $editions Languages besides the main one.
	 * @phpstan-param list<Edition> $editions
	 */
	private static function render_titles( Actor $actor, array $editions ): void {
		$titles = ( new SeoCheck() )->shared_titles( $actor );
		$lines  = array_values( array_filter( $editions, static fn ( Edition $edition ): bool => isset( $titles[ $edition->id ] ) ) );

		if ( array() === $lines ) {
			return;
		}

		// Search engines lists them, for people who may translate; someone who only manages reads the numbers.
		$can_open = current_user_can( Capabilities::TRANSLATE );

		echo '<ul class="sc-list sc-attention-list sc-coverage-titles">';

		foreach ( $lines as $edition ) {
			$count = $titles[ $edition->id ];

			/* translators: 1: Number of titles, 2: Language name. */
			echo '<li><div class="sc-list-title">' . esc_html( sprintf( _n( '%1$s title in %2$s is used by more than one page.', '%1$s titles in %2$s are used by more than one page.', $count, 'sitechorus' ), number_format_i18n( $count ), $edition->name ) ) . '</div>';

			if ( $can_open ) {
				echo '<div>';
				/* translators: %s: Language name. */
				Ui::link( SeoCheckScreen::url(), __( 'Show them', 'sitechorus' ), 'secondary', sprintf( __( 'the titles in %s', 'sitechorus' ), $edition->name ) );
				echo '</div>';
			}

			echo '</li>';
		}

		echo '</ul>';
	}

	/**
	 * Coverage per content type, one line per language.
	 *
	 * @param Actor    $actor    Who reads.
	 * @param Coverage $coverage Coverage counter.
	 * @param array    $editions Languages besides the main one.
	 * @phpstan-param list<Edition> $editions
	 */
	private static function render_by_type( Actor $actor, Coverage $coverage, array $editions ): void {
		$by_type = array();

		foreach ( $coverage->rows( $actor, Coverage::BY_TYPE ) as $row ) {
			if ( $row['total'] > 0 ) {
				$by_type[ $row['edition'] ][] = $row;
			}
		}

		echo '<ul class="sc-facts">';

		foreach ( $editions as $edition ) {
			$parts = array();

			foreach ( $by_type[ $edition->id ] ?? array() as $row ) {
				$part = sprintf(
					/* translators: 1: Content type, such as "Pages", 2: Items up to date, 3: Items of the type. */
					__( '%1$s %2$s of %3$s up to date', 'sitechorus' ),
					Labels::content_type( (string) $row['kind'], (string) $row['type'] ),
					number_format_i18n( $row['up_to_date'] ),
					number_format_i18n( $row['total'] )
				);

				if ( $row['draft'] > 0 ) {
					/* translators: 1: Coverage of a content type, such as "Pages 3 of 10 up to date", 2: Number of drafts. */
					$part = sprintf( _n( '%1$s, %2$s draft', '%1$s, %2$s drafts', $row['draft'], 'sitechorus' ), $part, number_format_i18n( $row['draft'] ) );
				}

				if ( $row['market_pages'] > 0 ) {
					/* translators: 1: Coverage of a content type, such as "Pages 3 of 10 up to date", 2: Number of market pages. */
					$part = sprintf( _n( '%1$s, %2$s market page', '%1$s, %2$s market pages', $row['market_pages'], 'sitechorus' ), $part, number_format_i18n( $row['market_pages'] ) );
				}

				$parts[] = $part;
			}//end foreach

			echo '<li><span aria-hidden="true"></span><span><strong>' . esc_html( $edition->name ) . '</strong>: ' . esc_html( array() === $parts ? __( 'Nothing to translate yet.', 'sitechorus' ) : implode( ' · ', $parts ) ) . '</span></li>';
		}//end foreach

		echo '</ul>';
	}

	/**
	 * The "Recent activity" card. Routine IndexNow batches stay on the
	 * Activity screen, so they never push other lines out; refusals show.
	 *
	 * @param Actor $actor Who reads.
	 */
	private static function render_activity( Actor $actor ): void {
		Ui::card_start( __( 'Recent activity', 'sitechorus' ), 'sitechorus-activity-title', Screens::url( Screens::ACTIVITY ), __( 'See all', 'sitechorus' ) );

		try {
			$entries = ( new ActivityLog() )->page( $actor, 8, 0, array( 'leave_out' => array( 'search_engines_notified' ) ) )['entries'];
		} catch ( ServiceError $error ) {
			$entries = array();
		}

		if ( array() === $entries ) {
			echo '<div class="sc-empty"><p>' . esc_html__( 'Changes to languages and translations show up here.', 'sitechorus' ) . '</p></div>';
			Ui::card_end();
			return;
		}

		echo '<ul class="sc-list">';

		foreach ( $entries as $entry ) {
			$time = (int) strtotime( $entry['created_at'] );

			echo '<li><div><div class="sc-list-title">' . esc_html( Labels::activity_sentence( $entry ) ) . '</div><div class="sc-list-meta">' . esc_html( Labels::activity_kind( $entry['kind'] ) ) . '</div></div>';
			/* translators: %s: Time span, such as "2 minutes". */
			echo '<time class="sc-time" datetime="' . esc_attr( $entry['created_at'] ) . '">' . esc_html( sprintf( __( '%s ago', 'sitechorus' ), human_time_diff( $time ) ) ) . '</time></li>';
		}

		echo '</ul>';
		Ui::card_end();
	}

	/**
	 * The "Your site" card of the first run.
	 *
	 * @param array<string,mixed>       $site     Site facts from the status.
	 * @param list<array<string,mixed>> $warnings Warnings from the status.
	 * @param EditionRegistry           $registry Editions.
	 */
	private static function render_site( array $site, array $warnings, EditionRegistry $registry ): void {
		$main  = (array) $site['main_edition'];
		$files = 'missing' !== $main['language_files'];

		Ui::padded_card_start( __( 'Your site', 'sitechorus' ), 'sitechorus-site-title' );
		echo '<ul class="sc-facts">';

		// Missing files, the main language's included, are the one warning below.
		/* translators: %s: Language name. */
		self::fact( true, sprintf( __( '%s is the main language.', 'sitechorus' ), (string) $main['name'] ) . ( $files ? ' ' . Labels::language_files( (string) $main['language_files'] ) : '' ) );
		self::fact( true, (string) $site['content']['sentence'] );

		if ( true === $site['addresses']['readable'] ) {
			self::fact( true, (string) $site['addresses']['sentence'] );
		}

		self::render_warning_items( $warnings, $registry );

		echo '</ul>';
		Ui::card_end();
	}

	/**
	 * The site's warnings on the live Overview, at the top of the side
	 * column: what the first run's "Your site" card shows, so a site that
	 * asks search engines not to index it learns why language links are
	 * off. Missing language files are a row of "Needs attention" there.
	 *
	 * @param list<array<string,mixed>> $warnings Warnings from the status.
	 * @param EditionRegistry           $registry Editions.
	 */
	private static function render_warnings( array $warnings, EditionRegistry $registry ): void {
		$warnings = array_values( array_filter( $warnings, static fn ( array $warning ): bool => 'language_files' !== $warning['kind'] ) );

		if ( array() === $warnings ) {
			return;
		}

		Ui::padded_card_start( __( 'Your site', 'sitechorus' ), 'sitechorus-site-title' );
		echo '<ul class="sc-facts">';
		self::render_warning_items( $warnings, $registry );
		echo '</ul>';
		Ui::card_end();
	}

	/**
	 * Warnings as list items, each with its action. The actions of market
	 * gaps lead to SiteChorus's own screens, so everyone who manages
	 * SiteChorus gets them; the others lead to WordPress's settings.
	 *
	 * @param list<array<string,mixed>> $warnings Warnings from the status.
	 * @param EditionRegistry           $registry Editions.
	 */
	private static function render_warning_items( array $warnings, EditionRegistry $registry ): void {
		foreach ( $warnings as $warning ) {
			$action = is_array( $warning['action'] ?? null ) ? $warning['action'] : null;
			$own    = in_array( $warning['kind'], MarketGaps::KINDS, true );

			echo '<li><span class="sc-warnmark" aria-hidden="true">!</span><span>' . esc_html( (string) $warning['sentence'] ) . ' ';

			if ( 'language_files' === $warning['kind'] ) {
				if ( null !== $action ) {
					LanguagesScreen::render_install_button( SiteStatus::missing_files( $registry ) );
				}
			} elseif ( null !== $action && current_user_can( $own ? Capabilities::MANAGE : 'manage_options' ) ) {
				Ui::link( (string) $action['url'], (string) $action['label'], 'link' );
			}

			echo '</span></li>';
		}
	}

	/**
	 * One line of the "Your site" card.
	 *
	 * @param bool   $fine     Whether the fact is fine (a check mark) or needs a look (an exclamation mark).
	 * @param string $sentence Sentence.
	 */
	private static function fact( bool $fine, string $sentence ): void {
		echo '<li><span class="' . esc_attr( $fine ? 'sc-yes' : 'sc-warnmark' ) . '" aria-hidden="true">' . ( $fine ? '&#10003;' : '!' ) . '</span><span>' . esc_html( $sentence ) . '</span></li>';
	}

	/**
	 * The side stats.
	 *
	 * @param array{words_this_month:int,runs_this_week:int,editions_live:int,editions_total:int} $stats Stats from the status.
	 */
	private static function render_stats( array $stats ): void {
		Ui::stats(
			__( 'This month', 'sitechorus' ),
			array(
				array(
					'value' => number_format_i18n( $stats['words_this_month'] ),
					'label' => __( 'Words translated this month', 'sitechorus' ),
					'url'   => Screens::url( Screens::JOBS ),
				),
				array(
					'value' => number_format_i18n( $stats['runs_this_week'] ),
					'label' => __( 'Runs this week', 'sitechorus' ),
					'url'   => Screens::url( Screens::JOBS ),
				),
				array(
					/* translators: 1: Live languages, 2: All languages. */
					'value' => sprintf( __( '%1$s of %2$s', 'sitechorus' ), number_format_i18n( $stats['editions_live'] ), number_format_i18n( $stats['editions_total'] ) ),
					'label' => __( 'Languages live', 'sitechorus' ),
					'url'   => Screens::url( Screens::LANGUAGES ),
				),
			)
		);
	}

	/**
	 * The "Running now" card, only during a run. It refreshes itself every
	 * five seconds while a run works.
	 *
	 * @param list<array<string,mixed>> $jobs Runs from the status.
	 */
	private static function render_running( array $jobs ): void {
		if ( array() === $jobs ) {
			return;
		}

		echo '<div data-sitechorus-refresh="running-now">';
		Ui::padded_card_start( __( 'Running now', 'sitechorus' ), 'sitechorus-running-title' );

		foreach ( $jobs as $job ) {
			$progress = JobView::work_progress( $job );
			$done     = $progress['done'];
			$sentence = is_array( $job['paused'] )
				/* translators: 1: What the run translates, such as "48 posts into French with UnSpar", 2: Items done, 3: Why it is paused and when it goes on, a sentence. */
				? sprintf( __( '%1$s. %2$s done. %3$s', 'sitechorus' ), (string) $job['title'], number_format_i18n( $done ), (string) $job['paused']['sentence'] )
				/* translators: 1: What the run translates, such as "48 posts into French with UnSpar", 2: Items done. */
				: sprintf( __( 'Translating %1$s. %2$s done.', 'sitechorus' ), (string) $job['title'], number_format_i18n( $done ) );

			Ui::progress( $done, $progress['total'], (string) $job['title'], $sentence, true );
			echo '<div class="sc-row">';
			Ui::link( Screens::url( Screens::JOBS, array( 'job' => (string) $job['id'] ) ), __( 'Open the run', 'sitechorus' ), 'secondary', (string) $job['title'] );
			echo '</div>';
		}

		Ui::card_end();
		echo '</div>';
	}

	/**
	 * The "Translate" card: what is missing in every language, with the
	 * button that opens the Translate dialog with everything missing in
	 * all of them.
	 *
	 * @param Actor           $actor    Who reads.
	 * @param EditionRegistry $registry Editions.
	 * @param Coverage        $coverage Coverage counter.
	 */
	private static function render_translate_card( Actor $actor, EditionRegistry $registry, Coverage $coverage ): void {
		$rows     = self::summed( $coverage->rows( $actor ) );
		$parts    = array();
		$words    = 0;
		$main_id  = $registry->main()->id;
		$editions = array();

		foreach ( $registry->all() as $edition ) {
			$missing = $rows[ $edition->id ]['missing'] ?? 0;

			if ( $edition->id !== $main_id && $missing > 0 ) {
				/* translators: 1: Number of items, 2: Language name. */
				$parts[]    = sprintf( __( '%1$s in %2$s', 'sitechorus' ), number_format_i18n( $missing ), $edition->name );
				$words     += $rows[ $edition->id ]['words_to_translate'] - $rows[ $edition->id ]['words_outdated'];
				$editions[] = $edition->id;
			}
		}

		Ui::padded_card_start( __( 'Translate', 'sitechorus' ), 'sitechorus-translate-title' );

		if ( array() === $parts ) {
			echo '<p>' . esc_html__( 'Everything has a version in every language.', 'sitechorus' ) . '</p>';
		} else {
			$rounded = Labels::rounded( $words );
			/* translators: 1: Missing items per language, such as "3 in German, 1 in French", 2: Number of words, rounded. */
			echo '<p>' . esc_html( sprintf( _n( 'Missing: %1$s. About %2$s word.', 'Missing: %1$s. About %2$s words.', $rounded, 'sitechorus' ), wp_sprintf_l( '%l', $parts ), number_format_i18n( $rounded ) ) . self::unspar_sentence( $words ) ) . '</p><div class="sc-row">';
			$request = TranslateRequest::from_args(
				array(
					'editions' => implode( ',', $editions ),
					'status'   => 'missing',
					'from'     => 'overview',
				),
				$registry
			);

			TranslateButton::render( __( 'Translate…', 'sitechorus' ), $request, 'primary', '', '', Screens::url( Screens::TRANSLATIONS, array( 'status' => 'missing' ) + ( 1 === count( $editions ) ? array( 'edition' => $editions[0] ) : array() ) ) );
			echo '</div>';
		}

		Ui::card_end();
	}

	/**
	 * The Translate card's words about UnSpar once it is connected, with a
	 * leading space: " With UnSpar, about 24 credits." The credits are an
	 * approximation from the rate of UnSpar's last estimate; before the
	 * first one the card says nothing about UnSpar. Loading the page never
	 * contacts UnSpar.
	 *
	 * @param int $words Words missing.
	 * @return string
	 */
	private static function unspar_sentence( int $words ): string {
		if ( ! UnSparSource::readiness( new Connection() )->ready ) {
			return '';
		}

		$credits = ( new UnSparSource() )->approximate_credits( $words );

		return null === $credits
			? ''
			/* translators: %s: Credits, such as "24 credits". */
			: ' ' . sprintf( __( 'With UnSpar, about %s.', 'sitechorus' ), Labels::amount( max( 1, $credits ), 'credits' ) );
	}

	/**
	 * One small card per hidden language, in display order: "French: 1 of
	 * 38 translated", from the language's coverage row, with outlined
	 * "Translate" while something is missing and "Go live" once a page or
	 * post is published in it. The Translate card stays the one filled
	 * button. Only for people who manage, who can launch a language.
	 *
	 * @param Actor           $actor    Who reads.
	 * @param EditionRegistry $registry Editions.
	 * @param Coverage        $coverage Coverage counter.
	 */
	private static function render_hidden_cards( Actor $actor, EditionRegistry $registry, Coverage $coverage ): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			return;
		}

		$main      = $registry->main();
		$rows      = self::summed( $coverage->rows( $actor ) );
		$published = array();

		foreach ( $coverage->rows( $actor ) as $row ) {
			if ( 'post' === $row['kind'] ) {
				$published[ $row['edition'] ] = ( $published[ $row['edition'] ] ?? 0 ) + $row['total'] - $row['missing'] - $row['draft'] - $row['left_untranslated'];
			}
		}

		foreach ( $registry->all() as $edition ) {
			if ( $edition->id === $main->id || $edition->is_live() || ! isset( $rows[ $edition->id ] ) ) {
				continue;
			}

			$row        = $rows[ $edition->id ];
			$market     = MarketPages::uses_market_pages( $edition, $registry->document() );
			$total      = $row['total'] - $row['left_untranslated'] - $row['market_pages'];
			$translated = $total - $row['missing'] - $row['draft'];
			$title_id   = 'sitechorus-hidden-' . $edition->id . '-title';
			$title      = 0 === $total && $row['market_pages'] > 0
				/* translators: 1: Language name, 2: Number of market pages. */
				? sprintf( _n( '%1$s: %2$s market page', '%1$s: %2$s market pages', $row['market_pages'], 'sitechorus' ), $edition->name, number_format_i18n( $row['market_pages'] ) )
				/* translators: 1: Language name, 2: Items translated, 3: Items to translate. */
				: sprintf( __( '%1$s: %2$s of %3$s translated', 'sitechorus' ), $edition->name, number_format_i18n( $translated ), number_format_i18n( $total ) );
			$facts = array( __( 'Hidden. Visitors and search engines do not see it yet.', 'sitechorus' ) );

			if ( $row['draft'] > 0 ) {
				/* translators: %s: Number of drafts. */
				$facts[] = sprintf( _n( '%s draft.', '%s drafts.', $row['draft'], 'sitechorus' ), number_format_i18n( $row['draft'] ) );
			}

			// Market pages are neither translated nor missing; the title names them when there is nothing to translate.
			if ( $row['market_pages'] > 0 && $total > 0 ) {
				/* translators: %s: Number of pages and posts. */
				$facts[] = sprintf( _n( '%s is shown as a market page.', '%s are shown as market pages.', $row['market_pages'], 'sitechorus' ), number_format_i18n( $row['market_pages'] ) );
			}

			// Only what the languages named have: a page kept in another one is not at their address.
			$stay = 0 === $row['left_untranslated'] ? 0 : array_sum( $coverage->left_in( $actor, $edition, $market ? LaunchFacts::stand_ins( $edition ) : $main ) );

			if ( $stay > 0 ) {
				$facts[] = $market
					/* translators: 1: Number of items, 2: Name of the language that stands in, such as "German", or "German (Austria) or German". */
					? sprintf( _n( '%1$s stays at its %2$s address.', '%1$s stay at their %2$s address.', $stay, 'sitechorus' ), number_format_i18n( $stay ), LaunchFacts::stand_in_name( $edition ) )
					/* translators: 1: Number of items, 2: Name of the main language. */
					: sprintf( _n( '%1$s stays in %2$s on purpose.', '%1$s stay in %2$s on purpose.', $stay, 'sitechorus' ), number_format_i18n( $stay ), $main->name );
			}

			echo '<div data-sitechorus-hidden-language="' . esc_attr( $edition->id ) . '">';
			Ui::padded_card_start( $title, $title_id );

			if ( $total > 0 || 0 === $row['market_pages'] ) {
				Ui::progress( $translated, $total, $title );
			}

			echo '<p class="sc-muted">' . esc_html( implode( ' ', $facts ) ) . '</p><div class="sc-row">';

			if ( $row['missing'] > 0 ) {
				$missing = array(
					'edition' => $edition->id,
					'status'  => 'missing',
				);

				TranslateButton::render( __( 'Translate', 'sitechorus' ), TranslateRequest::from_args( $missing + array( 'from' => 'overview' ), $registry ), 'secondary', '', $edition->name, Screens::url( Screens::TRANSLATIONS, $missing ) );
			}

			if ( ( $published[ $edition->id ] ?? 0 ) > 0 ) {
				Ui::link(
					Screens::url(
						Screens::LANGUAGES,
						array(
							'view'    => 'launch',
							'edition' => $edition->id,
							'from'    => 'overview',
						)
					),
					__( 'Go live', 'sitechorus' ),
					'secondary',
					$edition->name,
					true
				);
			}

			echo '</div>';
			Ui::card_end();
			echo '</div>';
		}//end foreach
	}

	/**
	 * The "Languages" card: each language with its address and state.
	 *
	 * @param EditionRegistry $registry Editions.
	 */
	private static function render_languages( EditionRegistry $registry ): void {
		$editions = $registry->all();
		$urls     = EditionUrls::current();

		Ui::card_start( __( 'Languages', 'sitechorus' ), 'sitechorus-languages-title', Screens::url( Screens::LANGUAGES ), __( 'Manage', 'sitechorus' ) );
		// A long address wraps before the state pill instead of running under it.
		echo '<ul class="sc-list sc-languages-list">';

		foreach ( array_slice( $editions, 0, self::SIDE_LANGUAGES ) as $edition ) {
			echo '<li><div><div class="sc-list-title">' . esc_html( $edition->name );
			Ui::native_name( $edition );
			echo '</div><div class="sc-list-meta sc-mono">' . esc_html( Labels::readable_address( $urls->home( $edition ) ) ) . '</div></div>';
			Ui::state_pill( $edition );
			echo '</li>';
		}

		if ( count( $editions ) > self::SIDE_LANGUAGES ) {
			/* translators: %s: Number of languages. */
			echo '<li><a href="' . esc_url( Screens::url( Screens::LANGUAGES ) ) . '">' . esc_html( sprintf( __( 'All %s languages', 'sitechorus' ), number_format_i18n( count( $editions ) ) ) ) . '</a></li>';
		}

		echo '</ul>';
		Ui::card_end();
	}

	/**
	 * Coverage rows summed per edition.
	 *
	 * @param list<array<string,mixed>> $rows Rows by edition.
	 * @return array<string,array{total:int,up_to_date:int,outdated:int,missing:int,draft:int,unknown_baseline:int,left_untranslated:int,market_pages:int,words_to_translate:int,words_outdated:int}>
	 */
	private static function summed( array $rows ): array {
		$summed = array();

		foreach ( $rows as $row ) {
			$id = (string) $row['edition'];

			$summed[ $id ] ??= array(
				'total'              => 0,
				'up_to_date'         => 0,
				'outdated'           => 0,
				'missing'            => 0,
				'draft'              => 0,
				'unknown_baseline'   => 0,
				'left_untranslated'  => 0,
				'market_pages'       => 0,
				'words_to_translate' => 0,
				'words_outdated'     => 0,
			);

			foreach ( array_keys( $summed[ $id ] ) as $count ) {
				$summed[ $id ][ $count ] += (int) $row[ $count ];
			}
		}

		return $summed;
	}

	/**
	 * Whether SiteChorus can read its tables: no failed upgrade, and the
	 * index table answers.
	 *
	 * @return bool
	 */
	private static function data_readable(): bool {
		global $wpdb;

		if ( null !== ( new SchemaManager() )->failure() ) {
			return false;
		}

		$table = ( new IndexTable() )->name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One check that SiteChorus's own table exists.
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}
}
