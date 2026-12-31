<?php
/**
 * Shared rendering helpers for SiteChorus screens.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Editions\Edition;
use SiteChorus\Import\Polylang\PolylangDetector;
use SiteChorus\Runtime\ScheduledTasks;
use SiteChorus\Security\Capabilities;

/**
 * The component set every SiteChorus screen is built from (`ux.md` 3.2 and
 * 3.3): the page header, cards, stats, setup steps, pills and chips, choice
 * cards, chip filters, tables that turn into cards on phones, empty states,
 * callouts, disclosures, progress, result notices, the live region and the
 * footer. Each helper takes plain values and escapes what it prints, so no
 * screen echoes HTML a helper built.
 *
 * @phpstan-type Column array{label:string,class?:string,hidden?:bool,select_all?:string}
 * @phpstan-type Choice array{value:string,title:string,help?:string,disabled?:bool,link?:array{url:string,label:string,subject?:string}}
 * @phpstan-type Filter array{label:string,count?:int|null,url:string,current:bool}
 * @phpstan-type Stat array{value:string,label:string,url?:string}
 */
final class Ui {

	public const PAGE_LANGUAGES = Screens::LANGUAGES;

	/**
	 * Where people read about SiteChorus.
	 */
	public const DOCS_URL = 'https://www.sitechorus.com/docs/';

	/**
	 * Where people ask for help.
	 */
	public const SUPPORT_URL = 'https://www.sitechorus.com/support/';

	/**
	 * Handle of the admin script.
	 */
	public const SCRIPT = 'sitechorus-admin';

	/**
	 * Handle of the script of side by side and What changed.
	 */
	public const COMPARE_SCRIPT = 'sitechorus-compare';

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_assets' ), 10, 0 );
		add_filter( 'action_scheduler_check_pastdue_actions', array( self::class, 'check_pastdue_actions' ), 10, 1 );
	}

	/**
	 * Turn off Action Scheduler's past-due notice on SiteChorus screens
	 * while the Overview's row about WordPress's scheduled tasks applies:
	 * for people who manage SiteChorus, with scheduled tasks off and
	 * overdue, and not while SiteChorus waits for the import from Polylang
	 * (the row is not shown then). Everywhere else the notice stays, as it
	 * may be about another plugin's actions.
	 *
	 * @param mixed $check Whether Action Scheduler checks for past-due actions.
	 * @return mixed
	 */
	public static function check_pastdue_actions( mixed $check ): mixed {
		if ( ! self::is_sitechorus_screen() || ! current_user_can( Capabilities::MANAGE ) || PolylangDetector::waiting_for_import() || ! ( new ScheduledTasks() )->stalled() ) {
			return $check;
		}

		return false;
	}

	/**
	 * Load the stylesheet and the admin script on SiteChorus screens only.
	 */
	public static function enqueue_assets(): void {
		if ( self::is_sitechorus_screen() ) {
			self::enqueue_stylesheet();
			self::enqueue_script();
			TranslateDialog::enqueue();

			if ( in_array( self::query_arg( 'page' ), array( Screens::COMPARE, Screens::CHANGES ), true ) ) {
				self::enqueue_compare_script();
			}
		}
	}

	/**
	 * Load the script of side by side and What changed: saving parts and
	 * settling decisions in place through the API, the keyboard shortcuts,
	 * the bar for several parts being edited and the announcements. The
	 * screens work without it.
	 */
	public static function enqueue_compare_script(): void {
		$asset_file = SITECHORUS_DIR . '/assets/build/compare.asset.php';
		$asset      = is_readable( $asset_file ) ? require $asset_file : array();
		$asset      = is_array( $asset ) ? $asset : array();

		wp_enqueue_script(
			self::COMPARE_SCRIPT,
			plugins_url( 'assets/build/compare.js', SITECHORUS_FILE ),
			array_values( array_unique( array_merge( is_array( $asset['dependencies'] ?? null ) ? $asset['dependencies'] : array(), array( 'wp-api-fetch', 'wp-i18n' ) ) ) ),
			is_string( $asset['version'] ?? null ) ? $asset['version'] : SITECHORUS_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_set_script_translations( self::COMPARE_SCRIPT, 'sitechorus', SITECHORUS_DIR . '/languages' );
	}

	/**
	 * Load the admin stylesheet.
	 */
	public static function enqueue_stylesheet(): void {
		$path = 'assets/admin/admin.css';
		$file = SITECHORUS_DIR . '/' . $path;

		wp_enqueue_style( 'sitechorus-admin', plugins_url( $path, SITECHORUS_FILE ), array(), SITECHORUS_VERSION . ( is_readable( $file ) ? '.' . (string) filemtime( $file ) : '' ) );
	}

	/**
	 * Load the admin script: dialogs, remembered disclosures, reordering by
	 * drag and the refresh of lists with work in progress. Screens work
	 * without it.
	 */
	public static function enqueue_script(): void {
		$asset_file = SITECHORUS_DIR . '/assets/build/admin.asset.php';
		$asset      = is_readable( $asset_file ) ? require $asset_file : array();
		$asset      = is_array( $asset ) ? $asset : array();

		wp_enqueue_script(
			self::SCRIPT,
			plugins_url( 'assets/build/admin.js', SITECHORUS_FILE ),
			array_values( array_unique( array_merge( is_array( $asset['dependencies'] ?? null ) ? $asset['dependencies'] : array(), array( 'wp-api-fetch' ) ) ) ),
			is_string( $asset['version'] ?? null ) ? $asset['version'] : SITECHORUS_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_set_script_translations( self::SCRIPT, 'sitechorus', SITECHORUS_DIR . '/languages' );
	}

	/**
	 * Whether the current admin request shows a SiteChorus screen.
	 *
	 * @return bool
	 */
	public static function is_sitechorus_screen(): bool {
		$page = self::query_arg( 'page' );

		return Screens::OVERVIEW === $page || str_starts_with( $page, Screens::OVERVIEW . '-' );
	}

	/**
	 * A sanitized query argument for choosing what a screen shows, also the
	 * screen a form returns to. It needs no nonce, because nothing uses it
	 * for what a form changes: each handler reads those fields itself,
	 * after checking its nonce.
	 *
	 * @param string $name Argument name.
	 * @return string
	 */
	public static function query_arg( string $name ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only: an argument of the address that names what a screen shows or the screen a form returns to, as WordPress's list screens read theirs; every form that changes something checks its own nonce and reads what it changes itself.
		return isset( $_GET[ $name ] ) && is_string( $_GET[ $name ] ) ? sanitize_text_field( wp_unslash( $_GET[ $name ] ) ) : '';
	}

	/**
	 * Several query arguments, each read as `query_arg()` reads one. Only
	 * the named ones are read, and those the address leaves out are left
	 * out here too.
	 *
	 * @param array $names Argument names.
	 * @phpstan-param list<string> $names
	 * @return array<string,string>
	 */
	public static function query_args( array $names ): array {
		$args = array();

		foreach ( $names as $name ) {
			$value = self::query_arg( $name );

			if ( '' !== $value ) {
				$args[ $name ] = $value;
			}
		}

		return $args;
	}

	/**
	 * Open a screen: the optional back link, the title with an optional
	 * state pill, one primary action, `wp-header-end` so WordPress notices
	 * land below it, the sentence of purpose and the live region.
	 *
	 * @param string              $title   Heading.
	 * @param array<string,mixed> $options `back` and `back_label` (link above the title), `pill` (an Edition whose state to show), `chip` (a status chip as tone and text), `mark` (show the plugin mark), `action` and `action_label` (the primary action), `action_dialog` (the action opens a dialog), `action_attributes` (more attributes of the action, such as the Translate dialog's `data-sitechorus-translate`), `action_class` (`button-primary` by default), `actions` (other header actions before the primary one: each with `url`, `label`, optional `dialog`, `new_tab` and `attributes`), `submit` (the primary action as the submit button of a form on the page: `form`, its ID, and `label`), `title_language` (an Edition whose `lang` and `dir` the title takes), `intro` (sentence of purpose).
	 */
	public static function page_start( string $title, array $options = array() ): void {
		$back  = is_string( $options['back'] ?? null ) ? $options['back'] : '';
		$pill  = $options['pill'] ?? null;
		$url   = is_string( $options['action'] ?? null ) ? $options['action'] : '';
		$intro = is_string( $options['intro'] ?? null ) ? $options['intro'] : '';

		echo '<div class="wrap sitechorus-admin" data-sitechorus-user="' . esc_attr( (string) get_current_user_id() ) . '">';

		if ( '' !== $back ) {
			echo '<a class="sc-back" href="' . esc_url( $back ) . '"><span aria-hidden="true">&larr; </span>' . esc_html( is_string( $options['back_label'] ?? null ) ? $options['back_label'] : '' ) . '</a>';
		}

		echo '<div class="sc-head">';

		if ( true === ( $options['mark'] ?? false ) ) {
			echo '<span class="sc-mark" aria-hidden="true"><svg viewBox="0 0 32 32" fill="none" stroke-width="2.3" stroke-linecap="round" focusable="false"><path d="M6 10.5q2.5-3.4 5 0t5 0 5 0 5 0" stroke="#3cc8b0"/><path d="M6 16q2.5-3.4 5 0t5 0 5 0 5 0" stroke="#f2c94c"/><path d="M6 21.5q2.5-3.4 5 0t5 0 5 0 5 0" stroke="#e3eeea"/></svg></span>';
		}

		$language = $options['title_language'] ?? null;
		echo '<h1' . ( $language instanceof Edition ? ' lang="' . esc_attr( $language->language ) . '" dir="' . esc_attr( $language->direction ) . '"' : '' ) . '>' . esc_html( $title ) . '</h1>';

		if ( $pill instanceof Edition ) {
			self::state_pill( $pill );
		}

		if ( is_array( $options['chip'] ?? null ) ) {
			self::chip( (string) ( $options['chip'][0] ?? 'idle' ), (string) ( $options['chip'][1] ?? '' ) );
		}

		$actions = is_array( $options['actions'] ?? null ) ? $options['actions'] : array();

		if ( array() !== $actions ) {
			echo '<span class="sc-grow"></span>';
		}

		foreach ( $actions as $action ) {
			echo '<a class="button" href="' . esc_url( (string) ( $action['url'] ?? '' ) ) . '"' . ( true === ( $action['dialog'] ?? false ) ? ' data-sitechorus-dialog aria-haspopup="dialog"' : '' ) . ( true === ( $action['new_tab'] ?? false ) ? ' target="_blank" rel="noopener"' : '' );

			foreach ( is_array( $action['attributes'] ?? null ) ? $action['attributes'] : array() as $attribute => $value ) {
				echo ' ' . esc_attr( (string) $attribute ) . '="' . esc_attr( (string) $value ) . '"';
			}

			echo '>' . esc_html( (string) ( $action['label'] ?? '' ) );

			if ( true === ( $action['new_tab'] ?? false ) ) {
				echo '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'sitechorus' ) . '</span>';
			}

			echo '</a>';
		}

		if ( '' !== $url ) {
			$class = is_string( $options['action_class'] ?? null ) ? $options['action_class'] : 'button-primary';

			echo '<a class="' . esc_attr( trim( 'button ' . $class ) ) . ' sc-head-action" href="' . esc_url( $url ) . '"' . ( true === ( $options['action_dialog'] ?? false ) ? ' data-sitechorus-dialog aria-haspopup="dialog"' : '' );

			foreach ( is_array( $options['action_attributes'] ?? null ) ? $options['action_attributes'] : array() as $attribute => $value ) {
				echo ' ' . esc_attr( (string) $attribute ) . '="' . esc_attr( (string) $value ) . '"';
			}

			echo '>' . esc_html( is_string( $options['action_label'] ?? null ) ? $options['action_label'] : '' ) . '</a>';
		}

		if ( is_array( $options['submit'] ?? null ) ) {
			echo '<button type="submit" form="' . esc_attr( (string) ( $options['submit']['form'] ?? '' ) ) . '" class="button button-primary sc-head-action">' . esc_html( (string) ( $options['submit']['label'] ?? '' ) ) . '</button>';
		}

		echo '</div><hr class="wp-header-end" />';

		if ( '' !== $intro ) {
			echo '<p class="sc-intro">' . esc_html( $intro ) . '</p>';
		}

		self::live_region();
	}

	/**
	 * Close a screen with its footer: "SiteChorus <version> · Docs ·
	 * Command line", where the disclosure shows the command and the API
	 * route that do what the screen's primary action does.
	 *
	 * @param array $commands WP-CLI commands, one per line.
	 * @phpstan-param list<string> $commands
	 * @param array $routes   API routes, such as "POST /sitechorus/v1/editions".
	 * @phpstan-param list<string> $routes
	 */
	public static function page_end( array $commands = array(), array $routes = array() ): void {
		echo '<div class="sc-footer">';
		/* translators: %s: Plugin version. */
		echo '<span>' . esc_html( sprintf( __( 'SiteChorus %s', 'sitechorus' ), SITECHORUS_VERSION ) ) . '</span>';
		echo '<span aria-hidden="true">&middot;</span><a href="' . esc_url( self::DOCS_URL ) . '">' . esc_html__( 'Docs', 'sitechorus' ) . '</a>';

		if ( array() !== $commands || array() !== $routes ) {
			echo '<span aria-hidden="true">&middot;</span>';
			echo '<details class="sc-command-line" data-sitechorus-remember="command-line"><summary>' . esc_html__( 'Command line', 'sitechorus' ) . '</summary><pre>';

			if ( array() !== $commands ) {
				echo '<span># ' . esc_html__( 'The same from a terminal, with WP-CLI', 'sitechorus' ) . "</span>\n";

				foreach ( $commands as $command ) {
					echo esc_html( $command ) . "\n";
				}
			}

			if ( array() !== $routes ) {
				echo '<span># ' . esc_html__( 'The same through the API', 'sitechorus' ) . "</span>\n";

				foreach ( $routes as $route ) {
					echo esc_html( $route ) . "\n";
				}
			}

			echo '</pre></details>';
		}//end if

		echo '</div></div>';
	}

	/**
	 * The screen's live region, where results that change without a page
	 * load are announced with the same sentences notices use.
	 */
	public static function live_region(): void {
		echo '<div class="sc-live screen-reader-text" aria-live="polite" aria-atomic="true" data-sitechorus-live></div>';
	}

	/**
	 * A notice.
	 *
	 * @param string $type    `success`, `info`, `warning` or `error`.
	 * @param string $message Plain sentence.
	 * @param string $link    Optional link for the next step.
	 * @param string $label   Label of that link.
	 */
	public static function notice( string $type, string $message, string $link = '', string $label = '' ): void {
		echo '<div class="notice notice-' . esc_attr( $type ) . ' sitechorus-notice"><p>' . esc_html( $message );

		if ( '' !== $link ) {
			echo ' <a href="' . esc_url( $link ) . '">' . esc_html( $label ) . '</a>';
		}

		echo '</p></div>';
	}

	/**
	 * The result notice of a change after its redirect, chosen by `?notice=`
	 * from the screen's own list. Unknown values show nothing.
	 *
	 * @param array<string,array{0:string,1:string}> $notices Notice value to its type and sentence.
	 */
	public static function result_notice( array $notices ): void {
		$notice = self::query_arg( 'notice' );

		if ( isset( $notices[ $notice ] ) ) {
			self::notice( $notices[ $notice ][0], $notices[ $notice ][1] );
		}
	}

	/**
	 * Open a card.
	 *
	 * @param string $title      Heading (`h2`).
	 * @param string $id         ID of the heading, which labels the card.
	 * @param string $link       Address of the optional link right of the heading.
	 * @param string $link_label Label of that link.
	 * @param string $modifier   Extra classes, such as `sc-card--warm`.
	 * @param string $side_note  Muted text right of the heading, used when there is no link.
	 */
	public static function card_start( string $title, string $id, string $link = '', string $link_label = '', string $modifier = '', string $side_note = '' ): void {
		echo '<section class="sc-card ' . esc_attr( $modifier ) . '" aria-labelledby="' . esc_attr( $id ) . '">';
		echo '<div class="sc-card-head"><h2 id="' . esc_attr( $id ) . '">' . esc_html( $title ) . '</h2>';

		if ( '' !== $link ) {
			echo '<a href="' . esc_url( $link ) . '">' . esc_html( $link_label ) . '</a>';
		} elseif ( '' !== $side_note ) {
			echo '<span class="sc-muted sc-small">' . esc_html( $side_note ) . '</span>';
		}

		echo '</div>';
	}

	/**
	 * Open a card with padding and a heading of its own.
	 *
	 * @param string $title    Heading (`h2`).
	 * @param string $id       ID of the heading.
	 * @param string $modifier Extra classes.
	 */
	public static function padded_card_start( string $title, string $id, string $modifier = '' ): void {
		echo '<section class="sc-card sc-card--pad sc-stack ' . esc_attr( $modifier ) . '" aria-labelledby="' . esc_attr( $id ) . '"><h2 id="' . esc_attr( $id ) . '">' . esc_html( $title ) . '</h2>';
	}

	/**
	 * Open a padded card without a title of its own: the disclosure inside
	 * it says the same, and its summary (with the ID given) names the card.
	 *
	 * @param string $summary_id ID of the disclosure's summary.
	 */
	public static function disclosure_card_start( string $summary_id ): void {
		echo '<section class="sc-card sc-card--pad sc-stack" aria-labelledby="' . esc_attr( $summary_id ) . '">';
	}

	/**
	 * Close a card.
	 */
	public static function card_end(): void {
		echo '</section>';
	}

	/**
	 * The stats row: up to five big numbers, each a link when a list exists.
	 *
	 * @param string $label Accessible name of the row.
	 * @param array  $stats Stats.
	 * @phpstan-param list<Stat> $stats
	 */
	public static function stats( string $label, array $stats ): void {
		echo '<section class="sc-card sc-stats" aria-label="' . esc_attr( $label ) . '">';

		foreach ( array_slice( $stats, 0, 5 ) as $stat ) {
			$url = $stat['url'] ?? '';
			$tag = '' === $url ? 'div' : 'a';

			echo '<' . tag_escape( $tag ) . ' class="sc-stat"' . ( '' === $url ? '' : ' href="' . esc_url( $url ) . '"' ) . '><b class="sc-num">' . esc_html( $stat['value'] ) . '</b><span>' . esc_html( $stat['label'] ) . '</span></' . tag_escape( $tag ) . '>';
		}

		echo '</section>';
	}

	/**
	 * A progress bar with the sentence that says what it measures. Never a
	 * percentage alone. Work that failed is a share of its own in the
	 * problem colour, after the share that worked: a run with 1 of 2 items
	 * failed is half green (or accent) and half red, never all red.
	 *
	 * @param int    $done     Done, the failed ones included.
	 * @param int    $total    Total.
	 * @param string $label    Accessible name of the bar.
	 * @param string $sentence Sentence under the bar; empty for none.
	 * @param bool   $accent   Accent colour (work in progress) instead of green.
	 * @param int    $failed   How much of what is done failed.
	 */
	public static function progress( int $done, int $total, string $label, string $sentence = '', bool $accent = false, int $failed = 0 ): void {
		$total  = max( 0, $total );
		$done   = max( 0, min( $done, $total ) );
		$failed = max( 0, min( $failed, $done ) );
		$width  = 0 === $total ? 0 : (int) round( 100 * ( $done - $failed ) / $total );
		$tone   = $accent ? ' sc-progress--accent' : '';

		echo '<div class="sc-progress' . esc_attr( $tone ) . '" role="progressbar" aria-valuemin="0" aria-valuemax="' . esc_attr( (string) $total ) . '" aria-valuenow="' . esc_attr( (string) $done ) . '" aria-label="' . esc_attr( $label ) . '"><i style="width:' . esc_attr( (string) $width ) . '%"></i>';

		if ( $failed > 0 ) {
			echo '<i class="sc-progress-failed" style="width:' . esc_attr( (string) (int) round( 100 * $failed / $total ) ) . '%"></i>';
		}

		echo '</div>';

		if ( '' !== $sentence ) {
			echo '<p>' . esc_html( $sentence ) . '</p>';
		}
	}

	/**
	 * Open the setup steps list.
	 */
	public static function steps_start(): void {
		echo '<ol class="sc-steps">';
	}

	/**
	 * Open one setup step: its dot, title and text. Close it with step_end()
	 * after printing its actions.
	 *
	 * @param int    $number  Position, from 1.
	 * @param string $title   Title.
	 * @param string $text    Text.
	 * @param bool   $done    Whether the step is done.
	 * @param bool   $current Whether it is the current step.
	 */
	public static function step_start( int $number, string $title, string $text, bool $done, bool $current ): void {
		$dot = $done ? ' sc-step-dot--done' : ( $current ? ' sc-step-dot--now' : '' );

		echo '<li' . ( $current ? ' aria-current="step"' : '' ) . '><span class="sc-step-dot' . esc_attr( $dot ) . '" aria-hidden="true">' . ( $done ? '&#10003;' : esc_html( number_format_i18n( $number ) ) ) . '</span>';
		echo '<div><div class="sc-step-title">' . esc_html( $title );

		if ( $done ) {
			echo '<span class="screen-reader-text"> ' . esc_html__( '(done)', 'sitechorus' ) . '</span>';
		}

		echo '</div><div class="sc-step-text">' . esc_html( $text ) . '</div></div><div class="sc-step-actions">';
	}

	/**
	 * Close one setup step.
	 */
	public static function step_end(): void {
		echo '</div></li>';
	}

	/**
	 * Close the setup steps list.
	 */
	public static function steps_end(): void {
		echo '</ol>';
	}

	/**
	 * A link styled as a button or a quiet link.
	 *
	 * @param string $url     Address.
	 * @param string $label   Visible label.
	 * @param string $style   `primary`, `secondary` or `link`.
	 * @param string $subject Screen-reader text naming what the link is about; empty for none.
	 * @param bool   $dialog  Whether the link opens a dialog when scripts run.
	 * @param bool   $new_tab Whether the link opens in a new tab.
	 */
	public static function link( string $url, string $label, string $style = 'secondary', string $subject = '', bool $dialog = false, bool $new_tab = false ): void {
		$class = match ( $style ) {
			'primary' => 'button button-primary',
			'link'    => '',
			default   => 'button',
		};

		echo '<a' . ( '' === $class ? '' : ' class="' . esc_attr( $class ) . '"' ) . ' href="' . esc_url( $url ) . '"' . ( $dialog ? ' data-sitechorus-dialog aria-haspopup="dialog"' : '' ) . ( $new_tab ? ' target="_blank" rel="noopener"' : '' ) . '>' . esc_html( $label );

		if ( '' !== $subject ) {
			echo '<span class="screen-reader-text"> ' . esc_html( $subject ) . '</span>';
		}

		if ( $new_tab ) {
			echo '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'sitechorus' ) . '</span>';
		}

		echo '</a>';
	}

	/**
	 * A one-button form that posts to a screen.
	 *
	 * @param string               $url          Address the form posts to.
	 * @param string               $nonce_action Nonce action.
	 * @param string               $nonce_field  Nonce field name.
	 * @param array<string,string> $fields       Hidden fields.
	 * @param string               $label        Button label.
	 * @param string               $style        `primary`, `secondary` or `link`.
	 * @param string               $subject      Screen-reader text naming what the button is about.
	 */
	public static function button_form( string $url, string $nonce_action, string $nonce_field, array $fields, string $label, string $style = 'secondary', string $subject = '' ): void {
		echo '<form method="post" action="' . esc_url( $url ) . '" class="sc-inline-form">';
		wp_nonce_field( $nonce_action, $nonce_field, true, true );

		foreach ( $fields as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" />';
		}

		$class = match ( $style ) {
			'primary' => 'button button-primary',
			'link'    => 'button-link',
			default   => 'button',
		};

		echo '<button type="submit" class="' . esc_attr( $class ) . '">' . esc_html( $label );

		if ( '' !== $subject ) {
			echo '<span class="screen-reader-text"> ' . esc_html( $subject ) . '</span>';
		}

		echo '</button></form>';
	}

	/**
	 * A status chip (`ux.md` 2.5). Chips always carry their text.
	 *
	 * @param string $tone    `ok`, `warn`, `bad`, `idle`, `dashed` or `info`.
	 * @param string $text    Text.
	 * @param string $url     Optional link.
	 * @param string $subject Screen-reader text naming what the chip is about; empty for none.
	 * @param bool   $busy    Work in progress: a spinner before the text ("Translating").
	 */
	public static function chip( string $tone, string $text, string $url = '', string $subject = '', bool $busy = false ): void {
		$class = 'sc-chip sc-chip--' . $tone . ( $busy ? ' sc-chip--busy' : '' );
		$tag   = '' === $url ? 'span' : 'a';

		echo '<' . tag_escape( $tag ) . ' class="' . esc_attr( $class ) . '"' . ( '' === $url ? '' : ' href="' . esc_url( $url ) . '"' ) . '>';

		if ( $busy ) {
			echo '<span class="sc-spin" aria-hidden="true"></span>';
		}

		echo esc_html( $text );

		if ( '' !== $subject ) {
			echo '<span class="screen-reader-text"> ' . esc_html( $subject ) . '</span>';
		}

		echo '</' . tag_escape( $tag ) . '>';
	}

	/**
	 * A pill for a state: `live`, `hidden` or `main`.
	 *
	 * @param string $kind `live`, `hidden` or `main`.
	 * @param string $text Text.
	 */
	public static function pill( string $kind, string $text ): void {
		echo '<span class="sc-pill sc-pill--' . esc_attr( $kind ) . '">' . esc_html( $text ) . '</span>';
	}

	/**
	 * The Hidden or Live pill of a language.
	 *
	 * @param Edition $edition Language.
	 */
	public static function state_pill( Edition $edition ): void {
		self::pill( $edition->is_live() ? 'live' : 'hidden', Labels::state( $edition->state ) );
	}

	/**
	 * The "Main language" pill.
	 */
	public static function main_pill(): void {
		self::pill( 'main', __( 'Main language', 'sitechorus' ) );
	}

	/**
	 * A language's native name, muted, in its own language and direction.
	 *
	 * @param Edition $edition Language.
	 */
	public static function native_name( Edition $edition ): void {
		if ( $edition->native_name === $edition->name ) {
			return;
		}

		echo ' <span class="sc-native" lang="' . esc_attr( $edition->language ) . '" dir="' . esc_attr( $edition->direction ) . '">' . esc_html( $edition->native_name ) . '</span>';
	}

	/**
	 * Choice cards: radios rendered as cards with a title and a line of
	 * help, which may end with a link (such as "Set a cap").
	 *
	 * @param string $name     Field name.
	 * @param string $legend   Accessible name of the group.
	 * @param array  $choices  Choices.
	 * @phpstan-param list<Choice> $choices
	 * @param string $selected Selected value.
	 * @param bool   $stack    One per row instead of a grid.
	 */
	public static function choice_cards( string $name, string $legend, array $choices, string $selected, bool $stack = false ): void {
		echo '<fieldset class="sc-choices' . ( $stack ? ' sc-choices--stack' : '' ) . '"><legend class="screen-reader-text">' . esc_html( $legend ) . '</legend>';

		foreach ( $choices as $choice ) {
			$id       = 'sitechorus-' . str_replace( '_', '-', $name ) . '-' . sanitize_html_class( $choice['value'] );
			$disabled = true === ( $choice['disabled'] ?? false );

			echo '<label class="sc-choice' . ( $disabled ? ' sc-choice--off' : '' ) . '" for="' . esc_attr( $id ) . '"><input type="radio" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $choice['value'] ) . '"' . checked( $selected, $choice['value'], false ) . disabled( $disabled, true, false ) . ' />';
			echo '<span><b>' . esc_html( $choice['title'] ) . '</b>';

			if ( '' !== ( $choice['help'] ?? '' ) || isset( $choice['link'] ) ) {
				echo '<span class="sc-choice-help">' . esc_html( (string) ( $choice['help'] ?? '' ) );

				if ( isset( $choice['link'] ) ) {
					echo ' ';
					self::link( $choice['link']['url'], $choice['link']['label'], 'link', $choice['link']['subject'] ?? '' );
				}

				echo '</span>';
			}

			echo '</span></label>';
		}

		echo '</fieldset>';
	}

	/**
	 * Chip filters: links with counts in a `nav`, the active one marked.
	 * A filter without a count (null) shows its label only.
	 * They work without JavaScript and can be bookmarked.
	 *
	 * @param string $label   Accessible name, "Filter" by default.
	 * @param array  $filters Filters.
	 * @phpstan-param list<Filter> $filters
	 */
	public static function chip_filters( string $label, array $filters ): void {
		echo '<nav class="sc-chips" aria-label="' . esc_attr( '' === $label ? __( 'Filter', 'sitechorus' ) : $label ) . '">';

		foreach ( $filters as $filter ) {
			echo '<a href="' . esc_url( $filter['url'] ) . '"' . ( $filter['current'] ? ' aria-current="true"' : '' ) . '>' . esc_html( $filter['label'] );

			if ( null !== ( $filter['count'] ?? null ) ) {
				echo ' <b>' . esc_html( number_format_i18n( $filter['count'] ) ) . '</b>';
			}

			echo '</a>';
		}

		echo '</nav>';
	}

	/**
	 * Open a table: `.sc-table` with `scope="col"` headers. Under 782 px
	 * every row becomes a card; cells name their column with `data-label`
	 * (see cell_start()).
	 *
	 * @param array                $columns Columns.
	 * @phpstan-param list<Column> $columns
	 * @param string               $label   Accessible name of the table.
	 * @param bool                 $wide    Scroll sideways on wide screens instead of squeezing.
	 * @param array<string,string> $attributes Extra attributes of the table, such as `data-sitechorus-reorder`.
	 * @param string               $region_label_id ID of the heading that names the table's scrolling part; when given, that part is a region keyboard users can focus and scroll.
	 */
	public static function table_start( array $columns, string $label, bool $wide = false, array $attributes = array(), string $region_label_id = '' ): void {
		echo '<div class="sc-table-wrap' . ( $wide ? ' sc-table-wrap--wide' : '' ) . '"' . ( '' === $region_label_id ? '' : ' role="region" tabindex="0" aria-labelledby="' . esc_attr( $region_label_id ) . '"' ) . '><table class="sc-table" aria-label="' . esc_attr( $label ) . '"';

		foreach ( $attributes as $attribute => $value ) {
			echo ' ' . esc_attr( $attribute ) . '="' . esc_attr( $value ) . '"';
		}

		echo '><thead><tr>';

		foreach ( $columns as $column ) {
			echo '<th scope="col"' . ( '' === ( $column['class'] ?? '' ) ? '' : ' class="' . esc_attr( (string) $column['class'] ) . '"' ) . '>';

			// A check column's header checks every row of the page (with JavaScript, like WordPress's lists).
			if ( is_string( $column['select_all'] ?? null ) ) {
				echo '<input type="checkbox" id="' . esc_attr( $column['select_all'] ) . '" data-sitechorus-select-page /><label class="screen-reader-text" for="' . esc_attr( $column['select_all'] ) . '">' . esc_html( $column['label'] ) . '</label>';
			} else {
				echo true === ( $column['hidden'] ?? false ) ? '<span class="screen-reader-text">' . esc_html( $column['label'] ) . '</span>' : esc_html( $column['label'] );
			}

			echo '</th>';
		}

		echo '</tr></thead><tbody>';
	}

	/**
	 * Open a table cell that names its column on phones.
	 *
	 * @param string $label Column label.
	 * @param string $classes Extra classes.
	 */
	public static function cell_start( string $label, string $classes = '' ): void {
		echo '<td' . ( '' === $label ? '' : ' data-label="' . esc_attr( $label ) . '"' ) . ( '' === $classes ? '' : ' class="' . esc_attr( $classes ) . '"' ) . '>';
	}

	/**
	 * A table cell with plain text.
	 *
	 * @param string $label Column label.
	 * @param string $text  Text.
	 * @param string $classes Extra classes.
	 */
	public static function cell( string $label, string $text, string $classes = '' ): void {
		self::cell_start( $label, $classes );
		echo esc_html( $text ) . '</td>';
	}

	/**
	 * Close a table.
	 */
	public static function table_end(): void {
		echo '</tbody></table></div>';
	}

	/**
	 * An empty state: what will appear here and how to make it appear.
	 *
	 * @param string $title    Heading.
	 * @param string $sentence One sentence.
	 * @param string $url      Address of the one action; empty for none.
	 * @param string $label    Label of the action.
	 * @param bool   $primary  Whether the action is the screen's primary one.
	 * @param bool   $dialog   Whether the action opens a dialog.
	 */
	public static function empty_state( string $title, string $sentence, string $url = '', string $label = '', bool $primary = false, bool $dialog = false ): void {
		echo '<div class="sc-empty"><h3>' . esc_html( $title ) . '</h3><p>' . esc_html( $sentence ) . '</p>';

		if ( '' !== $url ) {
			self::link( $url, $label, $primary ? 'primary' : 'secondary', '', $dialog );
		}

		echo '</div>';
	}

	/**
	 * A callout: one or two sentences inside a card and at most one link.
	 *
	 * @param string $tone     `subtle`, `warn`, `bad`, `ok` or `info`.
	 * @param string $sentence Sentence.
	 * @param string $url      Link; empty for none.
	 * @param string $label    Label of the link.
	 */
	public static function callout( string $tone, string $sentence, string $url = '', string $label = '' ): void {
		echo '<div class="sc-callout' . ( 'subtle' === $tone ? '' : ' sc-callout--' . esc_attr( $tone ) ) . '"><p>' . esc_html( $sentence ) . '</p>';

		if ( '' !== $url ) {
			echo '<div class="sc-row">';
			self::link( $url, $label );
			echo '</div>';
		}

		echo '</div>';
	}

	/**
	 * Open a disclosure (`details.sc-more`), closed unless `open`. The
	 * admin script remembers per person whether it was left open.
	 *
	 * @param string $id         Stable ID for remembering it.
	 * @param string $summary    Summary text.
	 * @param bool   $open       Open by default.
	 * @param string $summary_id ID of the summary, when it names the card around it.
	 */
	public static function disclosure_start( string $id, string $summary, bool $open = false, string $summary_id = '' ): void {
		echo '<details class="sc-more" id="' . esc_attr( 'sitechorus-' . $id ) . '" data-sitechorus-remember="' . esc_attr( $id ) . '"' . ( $open ? ' open' : '' ) . '><summary' . ( '' === $summary_id ? '' : ' id="' . esc_attr( $summary_id ) . '"' ) . '>' . esc_html( $summary ) . '</summary><div class="sc-more-body">';
	}

	/**
	 * Close a disclosure.
	 */
	public static function disclosure_end(): void {
		echo '</div></details>';
	}

	/**
	 * Open a dialog. With JavaScript the admin script shows the body in a
	 * modal `<dialog>`; without it the same content is this page.
	 *
	 * @param string $title Title, the verb phrase ("Add a language").
	 * @param string $id    ID of the title.
	 * @param string $close Address of the screen the dialog belongs to.
	 */
	public static function dialog_start( string $title, string $id, string $close ): void {
		echo '<div class="sc-dialog sc-dialog-page sc-card" role="group" aria-labelledby="' . esc_attr( $id ) . '" data-sitechorus-dialog-body>';
		echo '<div class="sc-dialog-head"><h2 id="' . esc_attr( $id ) . '">' . esc_html( $title ) . '</h2>';
		// The close icon of WordPress's modals, as the Translate dialog shows it.
		echo '<a class="sc-dialog-close" href="' . esc_url( $close ) . '" data-sitechorus-dialog-close><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false"><path d="m13.06 12 6.47-6.47-1.06-1.06L12 10.94 5.53 4.47 4.47 5.53 10.94 12l-6.47 6.47 1.06 1.06L12 13.06l6.47 6.47 1.06-1.06L13.06 12Z"/></svg><span class="screen-reader-text">' . esc_html__( 'Close', 'sitechorus' ) . '</span></a></div>';
	}

	/**
	 * Close a dialog.
	 */
	public static function dialog_end(): void {
		echo '</div>';
	}

	/**
	 * A field with its label, help and, after a refused change, the error
	 * repeated under it with `aria-invalid`.
	 *
	 * @param string               $name       Field name.
	 * @param string               $label      Label.
	 * @param string               $value      Current value.
	 * @param string               $help       Help text; empty for none.
	 * @param string               $error      The refusal's sentence for this field; empty for none.
	 * @param array<string,string> $attributes Extra attributes.
	 * @param string               $type       Input type.
	 */
	public static function field( string $name, string $label, string $value, string $help = '', string $error = '', array $attributes = array(), string $type = 'text' ): void {
		$id        = 'sitechorus-' . str_replace( '_', '-', $name );
		$described = array();

		echo '<div class="sc-field"><label class="sc-label" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
		echo '<input type="' . esc_attr( $type ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"';

		if ( '' !== $help ) {
			$described[] = $id . '-help';
		}

		if ( '' !== $error ) {
			$described[] = $id . '-error';
			echo ' aria-invalid="true"';
		}

		if ( array() !== $described ) {
			echo ' aria-describedby="' . esc_attr( implode( ' ', $described ) ) . '"';
		}

		foreach ( $attributes as $attribute => $attribute_value ) {
			echo ' ' . esc_attr( $attribute ) . '="' . esc_attr( $attribute_value ) . '"';
		}

		echo ' />';
		self::field_messages( $id, $help, $error );
		echo '</div>';
	}

	/**
	 * A select with its label, help and error.
	 *
	 * @param string               $name     Field name.
	 * @param string               $label    Label.
	 * @param array<string,string> $options  Value to label.
	 * @param string               $selected Selected value.
	 * @param string               $help     Help text.
	 * @param string               $error    The refusal's sentence for this field.
	 */
	public static function select( string $name, string $label, array $options, string $selected, string $help = '', string $error = '' ): void {
		$id        = 'sitechorus-' . str_replace( '_', '-', $name );
		$described = array_filter( array( '' === $help ? '' : $id . '-help', '' === $error ? '' : $id . '-error' ) );

		echo '<div class="sc-field"><label class="sc-label" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
		echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . ( '' === $error ? '' : ' aria-invalid="true"' ) . ( array() === $described ? '' : ' aria-describedby="' . esc_attr( implode( ' ', $described ) ) . '"' ) . '>';

		foreach ( $options as $value => $option ) {
			echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( $selected, (string) $value, false ) . '>' . esc_html( $option ) . '</option>';
		}

		echo '</select>';
		self::field_messages( $id, $help, $error );
		echo '</div>';
	}

	/**
	 * Help and error lines under a field.
	 *
	 * @param string $id    Field ID.
	 * @param string $help  Help text.
	 * @param string $error Error sentence.
	 */
	public static function field_messages( string $id, string $help, string $error ): void {
		if ( '' !== $error ) {
			echo '<p class="sc-error" id="' . esc_attr( $id . '-error' ) . '">' . esc_html( $error ) . '</p>';
		}

		if ( '' !== $help ) {
			echo '<p class="sc-help" id="' . esc_attr( $id . '-help' ) . '">' . esc_html( $help ) . '</p>';
		}
	}

	/**
	 * A text field row in a form table, for the older screens.
	 *
	 * @param string               $name        Field name.
	 * @param string               $label       Label.
	 * @param string               $value       Current value.
	 * @param string               $description Help text, empty for none.
	 * @param array<string,string> $attributes Extra attributes.
	 */
	public static function text_row( string $name, string $label, string $value, string $description = '', array $attributes = array() ): void {
		$id = 'sitechorus-' . str_replace( '_', '-', $name );

		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
		echo '<input type="text" class="regular-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"';

		foreach ( $attributes as $attribute => $attribute_value ) {
			echo ' ' . esc_attr( $attribute ) . '="' . esc_attr( $attribute_value ) . '"';
		}

		echo ' />';

		if ( '' !== $description ) {
			echo '<p class="description">' . esc_html( $description ) . '</p>';
		}

		echo '</td></tr>';
	}
}
