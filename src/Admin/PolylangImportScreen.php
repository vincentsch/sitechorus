<?php
/**
 * The import from Polylang in wp-admin.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Import\Polylang\ImportPlan;
use SiteChorus\Import\Polylang\ImportPlanner;
use SiteChorus\Import\Polylang\ImportReport;
use SiteChorus\Import\Polylang\ImportRecords;
use SiteChorus\Import\Polylang\ImportService;
use SiteChorus\Import\Polylang\PolylangData;
use SiteChorus\Import\Polylang\PolylangDetector;
use SiteChorus\Import\Polylang\PolylangReader;
use SiteChorus\Import\Polylang\PolylangRecord;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Support\ServiceError;

/**
 * "Coming from Polylang" (`ux.md` 6.3 and 5.18): the Overview card that
 * offers the import, and the import page
 * (`admin.php?page=sitechorus&view=import-polylang`): the report in the
 * order What you have, What stays the same, What will change, What is not
 * taken over and How to go back; "Import" with its confirm dialog
 * (`step=confirm`); the progress while it runs, which can be left and
 * reopened; and the result with the next actions. Blocking reasons take
 * the place of the Import button. Server-rendered; works without
 * JavaScript (the forms post, and the progress page reloads itself).
 * Calls `ImportService`, the service of the API and WP-CLI.
 */
final class PolylangImportScreen {

	public const VIEW = 'import-polylang';

	/**
	 * ID of the preview's form with the listing choice.
	 */
	private const CHOICE_FORM = 'sitechorus-polylang-choice';

	private const NONCE_ACTION = 'sitechorus_polylang_import';
	private const NONCE_FIELD  = 'sitechorus_polylang_nonce';

	/**
	 * How often the progress page reloads itself without JavaScript, in seconds.
	 */
	private const RELOAD_SECONDS = 10;

	/**
	 * Error from the last form submission in this request.
	 *
	 * @var ServiceError|null
	 */
	private static ?ServiceError $error = null;

	/**
	 * The import page's address.
	 *
	 * @param array<string,string> $args More query arguments.
	 * @return string
	 */
	public static function url( array $args = array() ): string {
		return Screens::url( Screens::OVERVIEW, array( 'view' => self::VIEW ) + $args );
	}

	/**
	 * Handle "Import" and "Not now". Checks the nonce and the capability
	 * before reading any input.
	 *
	 * @return string|null Address to redirect to, null when nothing was posted here or the change was refused.
	 */
	public static function handle(): ?string {
		self::$error = null;

		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) ) {
			return null;
		}

		check_admin_referer( self::NONCE_ACTION, self::NONCE_FIELD );

		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to import from Polylang on this site.', 'sitechorus' ), '', array( 'response' => 403 ) );
		}

		$action = isset( $_POST['sitechorus_action'] ) ? sanitize_key( wp_unslash( $_POST['sitechorus_action'] ) ) : '';

		if ( 'polylang_not_now' === $action ) {
			PolylangRecord::stored()->save( array( 'dismissed' => true ) );

			return Screens::url( Screens::OVERVIEW, array( 'notice' => 'polylang_not_now' ) );
		}

		if ( 'polylang_import' !== $action ) {
			return null;
		}

		try {
			$import = ( new ImportService() )->start( Actor::current(), true, self::policies( isset( $_POST['content_policies'] ) && is_array( $_POST['content_policies'] ) ? map_deep( wp_unslash( $_POST['content_policies'] ), 'sanitize_key' ) : array() ) );

			return self::url( array( 'import' => (string) $import['id'] ) );
		} catch ( ServiceError $error ) {
			self::$error = $error;
		}

		return null;
	}

	/**
	 * The card above the setup checklist, for people who may manage
	 * SiteChorus, while importable Polylang data exists, no import has
	 * finished and nobody chose "Not now". Polylang is not active then:
	 * while it is, SiteChorus waits and the Overview shows only
	 * `render_waiting_card()`.
	 */
	public static function render_card(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) || ! PolylangDetector::offers_import() ) {
			return;
		}

		$data  = ( new PolylangReader() )->read();
		$pages = self::linked_pages( $data );

		Ui::padded_card_start( __( 'Coming from Polylang', 'sitechorus' ), 'sitechorus-polylang-title', 'sc-card--warm' );
		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: Number of languages, such as "2 languages", 2: Number of linked pages, such as "212 linked pages and posts". */
				__( 'Polylang data found: %1$s, %2$s. SiteChorus can take them over; nothing is deleted.', 'sitechorus' ),
				/* translators: %s: Number of languages. */
				sprintf( _n( '%s language', '%s languages', count( $data->languages ), 'sitechorus' ), number_format_i18n( count( $data->languages ) ) ),
				/* translators: %s: Number of pages and posts. */
				sprintf( _n( '%s linked page or post', '%s linked pages and posts', $pages, 'sitechorus' ), number_format_i18n( $pages ) )
			)
		) . '</p>';

		echo '<div class="sc-row">';
		Ui::link( self::url(), __( 'Preview the import', 'sitechorus' ) );
		Ui::button_form( Screens::url( Screens::OVERVIEW ), self::NONCE_ACTION, self::NONCE_FIELD, array( 'sitechorus_action' => 'polylang_not_now' ), __( 'Not now', 'sitechorus' ), 'link', __( 'importing from Polylang', 'sitechorus' ) );
		echo '</div>';
		Ui::card_end();
	}

	/**
	 * The Overview's only card while SiteChorus waits for the import from
	 * Polylang: what was found, that the site keeps working with Polylang,
	 * and "Preview the import" as the one primary action. No "Not now":
	 * there is nothing else to do first. People who translate without
	 * managing read that SiteChorus waits.
	 */
	public static function render_waiting_card(): void {
		Ui::padded_card_start( __( 'Coming from Polylang', 'sitechorus' ), 'sitechorus-polylang-title', 'sc-card--warm' );

		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			echo '<p>' . esc_html__( 'SiteChorus is waiting for the import from Polylang. Nothing changes for visitors until then.', 'sitechorus' ) . '</p>';
			Ui::card_end();
			return;
		}

		$data  = ( new PolylangReader() )->read();
		$pages = self::linked_pages( $data );
		$menus = self::menu_count( $data );

		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: Number of languages, such as "3 languages", 2: Number of linked translations, such as "212 linked pages and posts", 3: Number of menus, such as "2 menus". */
				__( 'Polylang data found: %1$s, %2$s and %3$s.', 'sitechorus' ),
				/* translators: %s: Number of languages. */
				sprintf( _n( '%s language', '%s languages', count( $data->languages ), 'sitechorus' ), number_format_i18n( count( $data->languages ) ) ),
				/* translators: %s: Number of pages and posts. */
				sprintf( _n( '%s linked page or post', '%s linked pages and posts', $pages, 'sitechorus' ), number_format_i18n( $pages ) ),
				/* translators: %s: Number of menus. */
				sprintf( _n( '%s menu', '%s menus', $menus, 'sitechorus' ), number_format_i18n( $menus ) )
			)
		) . '</p>';
		echo '<p class="sc-muted">' . esc_html__( 'Your site keeps working with Polylang until the import starts. Nothing of Polylang is deleted.', 'sitechorus' ) . '</p>';
		echo '<div class="sc-row">';
		Ui::link( self::url(), __( 'Preview the import', 'sitechorus' ), 'primary' );
		echo '</div>';
		Ui::card_end();
	}

	/**
	 * The quiet link under the Languages list, while Polylang data exists:
	 * the languages are what an import brings over first.
	 */
	public static function render_languages_link(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) || ! PolylangDetector::has_data() ) {
			return;
		}

		echo '<p class="sc-muted sc-polylang-link">' . esc_html__( 'This site has Polylang data.', 'sitechorus' ) . ' ';
		Ui::link( self::url(), __( 'Import from Polylang', 'sitechorus' ), 'link' );
		echo '</p>';
	}

	/**
	 * Render the import page.
	 */
	public static function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to import from Polylang on this site.', 'sitechorus' ), '', array( 'response' => 403 ) );
		}

		$service = new ImportService();
		$actor   = Actor::current();
		$asked   = Ui::query_arg( 'import' );
		$import  = null;

		try {
			$import = '' !== $asked ? $service->get( $actor, $asked ) : null;
		} catch ( ServiceError $error ) {
			$import = null;
		}

		$latest = $service->latest( $actor );

		if ( null === $import && null !== $latest && in_array( $latest['status'], ImportRecords::ACTIVE, true ) ) {
			$import = $latest;
		}

		if ( null !== $import ) {
			self::render_import( $import );
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only: the choice the preview and the confirm dialog show; the import itself is a form post with a nonce.
		$policies = self::policies( isset( $_GET['content_policies'] ) && is_array( $_GET['content_policies'] ) ? map_deep( wp_unslash( $_GET['content_policies'] ), 'sanitize_key' ) : array() );

		try {
			$report = $service->preview( $actor, $policies )['report'];
		} catch ( ServiceError $error ) {
			Ui::page_start(
				__( 'Import from Polylang', 'sitechorus' ),
				array(
					'back'       => Screens::url( Screens::OVERVIEW ),
					'back_label' => __( 'Overview', 'sitechorus' ),
				)
			);
			Ui::padded_card_start( __( 'Nothing to import', 'sitechorus' ), 'sitechorus-polylang-none-title' );
			echo '<p>' . esc_html( $error->getMessage() ) . '</p>';
			Ui::card_end();
			Ui::page_end();
			return;
		}//end try

		if ( 'confirm' === Ui::query_arg( 'step' ) && array() === $report['blocking'] ) {
			self::render_confirm( $report );
			return;
		}

		self::render_preview( $report, $latest );
	}

	/**
	 * The report with "Import", or the blocking reasons in its place.
	 *
	 * @param array<string,mixed>      $report Report.
	 * @param array<string,mixed>|null $latest The latest import.
	 */
	private static function render_preview( array $report, ?array $latest ): void {
		$blocked  = array() !== $report['blocking'];
		$nothing  = true === $report['nothing_to_import'];
		$runnable = ! $blocked && ! $nothing;

		Ui::page_start(
			__( 'Import from Polylang', 'sitechorus' ),
			array(
				'back'       => Screens::url( Screens::OVERVIEW ),
				'back_label' => __( 'Overview', 'sitechorus' ),
				'intro'      => __( 'What SiteChorus takes over from Polylang, before anything changes. Nothing of Polylang is deleted.', 'sitechorus' ),
				// "Import" sends the listing choice to the confirm dialog.
				'submit'     => $runnable ? array(
					'form'  => self::CHOICE_FORM,
					'label' => __( 'Import', 'sitechorus' ),
				) : null,
			)
		);

		if ( null !== self::$error ) {
			Ui::notice( 'error', self::$error->getMessage() );
		}

		if ( null !== $latest && in_array( $latest['status'], ImportRecords::FINISHED, true ) ) {
			Ui::callout(
				'subtle',
				/* translators: %s: Date and time. */
				sprintf( __( 'The last import finished %s.', 'sitechorus' ), Labels::time( is_string( $latest['finished_at'] ) ? $latest['finished_at'] : null ) ),
				self::url( array( 'import' => (string) $latest['id'] ) ),
				__( 'See the result', 'sitechorus' )
			);
		}

		echo '<div class="sc-stack">';

		if ( $blocked ) {
			Ui::padded_card_start( __( 'Before you can import', 'sitechorus' ), 'sitechorus-polylang-blocking-title' );

			foreach ( $report['blocking'] as $reason ) {
				Ui::callout( 'warn', (string) $reason['message'] . ' ' . (string) $reason['next_step']['text'] );
			}

			Ui::card_end();
		}

		self::render_have( $report );

		if ( $runnable ) {
			self::render_choice( $report );
		}

		self::render_list( __( 'What stays the same', 'sitechorus' ), 'sitechorus-polylang-same-title', $report['stays_the_same'] );
		self::render_list(
			__( 'What will change', 'sitechorus' ),
			'sitechorus-polylang-changes-title',
			$report['changes'],
			array_values( array_map( static fn ( array $item ): string => (string) $item['message'], $report['skipped'] ) ),
			__( 'Left as they are in SiteChorus', 'sitechorus' )
		);
		self::render_list( __( 'What is not taken over', 'sitechorus' ), 'sitechorus-polylang-not-title', $report['not_taken_over'] );

		Ui::padded_card_start( __( 'How to go back', 'sitechorus' ), 'sitechorus-polylang-back-title' );
		echo '<p>' . esc_html( (string) $report['going_back'] ) . '</p>';
		Ui::card_end();

		echo '</div>';

		Ui::page_end( array( 'wp sitechorus import polylang --dry-run --format=table', 'wp sitechorus import polylang --yes' ), array( 'POST /wp-json/sitechorus/v1/imports/polylang {"dry_run": true}' ) );
	}

	/**
	 * "What you have": the languages, the content per type and language,
	 * the menus and the texts.
	 *
	 * @param array<string,mixed> $report Report.
	 */
	private static function render_have( array $report ): void {
		$codes = array_column( $report['languages'], 'code' );

		Ui::card_start( __( 'What you have', 'sitechorus' ), 'sitechorus-polylang-have-title' );

		$columns = array(
			array( 'label' => __( 'Language', 'sitechorus' ) ),
			array( 'label' => __( 'In Polylang', 'sitechorus' ) ),
			array( 'label' => __( 'In SiteChorus', 'sitechorus' ) ),
		);
		Ui::table_start( $columns, __( 'Languages', 'sitechorus' ) );

		foreach ( $report['languages'] as $language ) {
			$edition = $language['edition'];

			echo '<tr>';
			Ui::cell_start( $columns[0]['label'] );
			echo '<b>' . esc_html( (string) $language['name'] ) . '</b> <span class="sc-muted"><code>' . esc_html( (string) $language['code'] ) . '</code></span>';

			if ( true === $language['main'] ) {
				echo ' ';
				Ui::main_pill();
			}

			echo '</td>';
			Ui::cell( $columns[1]['label'], (string) $language['address'] );
			Ui::cell_start( $columns[2]['label'] );
			if ( 'root' === ( $edition['address']['mode'] ?? '' ) ) {
				/* translators: %s: Language name. */
				$where = 'live' === $edition['state'] ? __( '%s, live at the site address', 'sitechorus' ) : __( '%s, hidden at the site address', 'sitechorus' );
			} else {
				/* translators: 1: Language name, 2: Address, such as "/de/". */
				$where = 'live' === $edition['state'] ? __( '%1$s, live at %2$s', 'sitechorus' ) : __( '%1$s, hidden at %2$s', 'sitechorus' );
			}

			echo esc_html( sprintf( $where, (string) $edition['name'], (string) $edition['address_text'] ) );
			echo 'create' === $language['action'] ? '' : ' <span class="sc-muted">' . esc_html__( '(already in SiteChorus)', 'sitechorus' ) . '</span>';
			echo '</td></tr>';
		}//end foreach

		Ui::table_end();

		$content_columns = array( array( 'label' => __( 'Content', 'sitechorus' ) ) );

		foreach ( $codes as $code ) {
			$content_columns[] = array( 'label' => (string) $code );
		}

		$content_columns[] = array( 'label' => __( 'Linked', 'sitechorus' ) );
		Ui::table_start( $content_columns, __( 'Content per language', 'sitechorus' ) );

		foreach ( $report['content']['types'] as $type ) {
			echo '<tr>';
			Ui::cell( $content_columns[0]['label'], (string) $type['label'] );

			foreach ( $codes as $index => $code ) {
				$counts = $type['languages'][ $code ] ?? array(
					'published' => 0,
					'drafts'    => 0,
				);
				$text   = number_format_i18n( (int) $counts['published'] );

				if ( (int) $counts['drafts'] > 0 ) {
					/* translators: 1: Number of published items, 2: Number of drafts. */
					$text = sprintf( _n( '%1$s · %2$s draft', '%1$s · %2$s drafts', (int) $counts['drafts'], 'sitechorus' ), $text, number_format_i18n( (int) $counts['drafts'] ) );
				}

				Ui::cell( $content_columns[ $index + 1 ]['label'], $text );
			}

			/* translators: %s: Number of sets of translations. */
			Ui::cell( __( 'Linked', 'sitechorus' ), sprintf( _n( '%s set', '%s sets', (int) $type['groups'], 'sitechorus' ), number_format_i18n( (int) $type['groups'] ) ) );
			echo '</tr>';
		}//end foreach

		Ui::table_end();

		$facts = array();

		if ( (int) $report['content']['totals']['without_language'] > 0 ) {
			/* translators: %s: Number of items. */
			$facts[] = sprintf( _n( '%s item has no language in Polylang.', '%s items have no language in Polylang.', (int) $report['content']['totals']['without_language'], 'sitechorus' ), number_format_i18n( (int) $report['content']['totals']['without_language'] ) );
		}

		foreach ( $report['menus'] as $menu ) {
			if ( '' !== $menu['problem'] ) {
				continue;
			}

			$facts[] = sprintf(
				/* translators: 1: Menu name, 2: Theme location name, 3: Number of other languages' menus, 4: Number of language switcher items. */
				__( 'Menu "%1$s" at "%2$s", with %3$s and %4$s.', 'sitechorus' ),
				(string) ( $menu['menu_name'] ?? '' ),
				(string) $menu['location_name'],
				/* translators: %s: Number of menus. */
				sprintf( _n( '%s menu in another language', '%s menus in other languages', count( $menu['versions'] ), 'sitechorus' ), number_format_i18n( count( $menu['versions'] ) ) ),
				/* translators: %s: Number of items. */
				sprintf( _n( '%s language switcher item', '%s language switcher items', (int) $menu['switcher_items'], 'sitechorus' ), number_format_i18n( (int) $menu['switcher_items'] ) )
			);
		}

		$facts[] = sprintf(
			/* translators: 1: Number of translated site titles and taglines, 2: Number of other texts. */
			__( 'Texts: %1$s and %2$s.', 'sitechorus' ),
			/* translators: %s: Number of texts. */
			sprintf( _n( '%s translated site title or tagline', '%s translated site titles and taglines', (int) $report['strings']['site_texts'], 'sitechorus' ), number_format_i18n( (int) $report['strings']['site_texts'] ) ),
			/* translators: %s: Number of texts. */
			sprintf( _n( '%s other translated text', '%s other translated texts', (int) $report['strings']['catalogue'], 'sitechorus' ), number_format_i18n( (int) $report['strings']['catalogue'] ) )
		);

		echo '<div class="sc-card-body">';
		self::facts( $facts );
		echo '</div>';

		Ui::card_end();
	}

	/**
	 * A card with a list of sentences, and an optional second list.
	 *
	 * @param string       $title      Heading.
	 * @param string       $id         Heading ID.
	 * @param array<mixed> $sentences  Sentences.
	 * @param string[]     $more       Second list; empty for none.
	 * @phpstan-param list<string> $more
	 * @param string       $more_title Its heading.
	 */
	private static function render_list( string $title, string $id, array $sentences, array $more = array(), string $more_title = '' ): void {
		if ( array() === $sentences && array() === $more ) {
			return;
		}

		Ui::padded_card_start( $title, $id );
		self::facts( array_values( array_map( 'strval', $sentences ) ) );

		if ( array() !== $more ) {
			echo '<h3>' . esc_html( $more_title ) . '</h3>';
			self::facts( $more );
		}

		Ui::card_end();
	}

	/**
	 * A list of sentences.
	 *
	 * @param string[] $sentences Sentences.
	 * @phpstan-param list<string> $sentences
	 */
	private static function facts( array $sentences ): void {
		echo '<ul class="sc-facts">';

		foreach ( $sentences as $sentence ) {
			echo '<li><span class="sc-muted" aria-hidden="true">&bull;</span><span>' . esc_html( $sentence ) . '</span></li>';
		}

		echo '</ul>';
	}

	/**
	 * The confirm dialog: the two facts that matter, and every change
	 * outside SiteChorus.
	 *
	 * @param array<string,mixed> $report Report.
	 */
	private static function render_confirm( array $report ): void {
		$title = __( 'Import from Polylang?', 'sitechorus' );
		$close = self::url();

		Ui::page_start(
			$title,
			array(
				'back'       => $close,
				'back_label' => __( 'Import from Polylang', 'sitechorus' ),
				'intro'      => __( 'Check the two things that matter before the import starts.', 'sitechorus' ),
			)
		);

		Ui::dialog_start( $title, 'sitechorus-polylang-confirm-title', $close );
		echo '<div class="sc-dialog-body">';
		self::facts(
			array_merge(
				array(
					true === $report['polylang_active']
						? __( 'Polylang will be switched off, so only SiteChorus changes your addresses and what pages list.', 'sitechorus' )
						: __( 'Polylang is switched off already and stays off.', 'sitechorus' ),
					__( 'Nothing is deleted: Polylang\'s languages, translations, menus and texts stay, so you can go back.', 'sitechorus' ),
				),
				array_values( array_diff( array_map( 'strval', $report['outside_changes'] ), array( __( 'Polylang is switched off on the Plugins screen.', 'sitechorus' ) ) ) ),
				self::choice_sentences( $report )
			)
		);
		echo '</div>';

		echo '<form method="post" action="' . esc_url( self::url() ) . '" class="sc-dialog-foot">';
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		echo '<input type="hidden" name="sitechorus_action" value="polylang_import" />';

		foreach ( self::report_policies( $report ) as $code => $policy ) {
			echo '<input type="hidden" name="content_policies[' . esc_attr( $code ) . ']" value="' . esc_attr( $policy ) . '" />';
		}

		echo '<a class="button" href="' . esc_url( $close ) . '" data-sitechorus-dialog-close>' . esc_html__( 'Cancel', 'sitechorus' ) . '</a>';
		echo '<button type="submit" class="button button-primary">' . esc_html__( 'Import', 'sitechorus' ) . '</button>';
		echo '</form>';
		Ui::dialog_end();

		Ui::page_end( array( 'wp sitechorus import polylang --yes' ), array( 'POST /wp-json/sitechorus/v1/imports/polylang {"dry_run": false}' ) );
	}

	/**
	 * An import: its progress while it works, its result when it ended.
	 *
	 * @param array<string,mixed> $import Import.
	 */
	private static function render_import( array $import ): void {
		$active = in_array( $import['status'], ImportRecords::ACTIVE, true );

		// The heading stays the same when the result takes the progress's place.
		Ui::page_start(
			__( 'Import from Polylang', 'sitechorus' ),
			array(
				'back'       => Screens::url( Screens::OVERVIEW ),
				'back_label' => __( 'Overview', 'sitechorus' ),
			)
		);

		// The part the admin script reloads while the import works, and replaces with the result when it ends.
		echo '<div class="sc-stack" ' . ( $active ? 'data-sitechorus-refresh="import"' : 'data-sitechorus-refreshed="import"' ) . '>';

		if ( $active ) {
			self::render_progress( $import );
		} else {
			self::render_result( $import );
		}

		echo '</div>';

		Ui::page_end( array( 'wp sitechorus import show ' . (string) $import['id'] . ' --format=table' ), array( 'GET /wp-json/sitechorus/v1/imports/' . (string) $import['id'] ) );
	}

	/**
	 * The progress of an import that works.
	 *
	 * @param array<string,mixed> $import Import.
	 */
	private static function render_progress( array $import ): void {
		$done  = (int) $import['progress']['done'];
		$total = (int) $import['progress']['total'];

		echo '<noscript><meta http-equiv="refresh" content="' . esc_attr( (string) self::RELOAD_SECONDS ) . '" /></noscript>';

		Ui::padded_card_start( __( 'The import is running', 'sitechorus' ), 'sitechorus-polylang-progress-title' );
		Ui::progress(
			$done,
			$total,
			__( 'Import progress', 'sitechorus' ),
			/* translators: 1: Items done, 2: Items in all. */
			sprintf( __( '%1$s of %2$s pages, posts, categories and tags done.', 'sitechorus' ), number_format_i18n( $done ), number_format_i18n( $total ) ),
			true
		);
		echo '<p class="sc-muted">' . esc_html__( 'You can leave this page. The import continues in the background, and this page shows where it is when you come back.', 'sitechorus' ) . '</p>';
		echo '<div class="sc-row" data-sitechorus-no-js>';
		Ui::link( self::url( array( 'import' => (string) $import['id'] ) ), __( 'Refresh', 'sitechorus' ) );
		echo '</div>';
		Ui::card_end();
	}

	/**
	 * The result of an import that ended.
	 *
	 * @param array<string,mixed> $import Import.
	 */
	private static function render_result( array $import ): void {
		$counts   = $import['counts'];
		$status   = (string) $import['status'];
		$problems = is_array( $import['verification']['problems'] ?? null ) ? $import['verification']['problems'] : array();
		$main     = ( new EditionRegistry() )->main();

		Ui::padded_card_start( ImportRecords::STATUS_FAILED === $status ? __( 'The import stopped', 'sitechorus' ) : __( 'Imported from Polylang', 'sitechorus' ), 'sitechorus-polylang-result-title' );

		if ( ImportRecords::STATUS_FAILED === $status ) {
			Ui::callout( 'bad', (string) ( $import['error']['message'] ?? '' ) . ' ' . (string) $import['next_step']['text'] );
		} else {
			self::facts(
				array(
					/* translators: %s: Number of languages. */
					sprintf( _n( '%s language added, the others kept.', '%s languages added, the others kept.', (int) $counts['editions_created'], 'sitechorus' ), number_format_i18n( (int) $counts['editions_created'] ) ),
					/* translators: %s: Number of sets of translations. */
					sprintf( _n( '%s set of translations linked.', '%s sets of translations linked.', (int) $counts['groups_linked'], 'sitechorus' ), number_format_i18n( (int) $counts['groups_linked'] ) ),
					/* translators: %s: Number of items. */
					sprintf( _n( '%s item placed in its language.', '%s items placed in their languages.', (int) $counts['objects_assigned'], 'sitechorus' ), number_format_i18n( (int) $counts['objects_assigned'] ) ),
					/* translators: %s: Number of menus. */
					sprintf( _n( '%s menu linked to its language.', '%s menus linked to their languages.', (int) $counts['menu_versions'], 'sitechorus' ), number_format_i18n( (int) $counts['menu_versions'] ) ),
					/* translators: %s: Number of texts. */
					sprintf( _n( '%s translated text taken over.', '%s translated texts taken over.', (int) $counts['site_texts'] + (int) $counts['strings_imported'], 'sitechorus' ), number_format_i18n( (int) $counts['site_texts'] + (int) $counts['strings_imported'] ) ),
				)
			);

			if ( ImportRecords::STATUS_DONE === $status ) {
				Ui::callout( 'ok', __( 'Verification passed: every language, translation, menu and text matches Polylang.', 'sitechorus' ) );
			} else {
				Ui::callout(
					'warn',
					/* translators: %s: Number of problems. */
					sprintf( _n( 'Verification found %s difference from Polylang. Each says what to do.', 'Verification found %s differences from Polylang. Each says what to do.', (int) $import['verification']['problem_count'], 'sitechorus' ), number_format_i18n( (int) $import['verification']['problem_count'] ) )
				);
				echo '<ul class="sc-facts">';

				foreach ( $problems as $problem ) {
					echo '<li><span class="sc-muted" aria-hidden="true">&bull;</span><span>' . esc_html( (string) $problem['message'] ) . ' <span class="sc-muted">' . esc_html( (string) $problem['next_step']['text'] ) . '</span></span></li>';
				}

				echo '</ul>';
			}
		}//end if

		echo '<div class="sc-row">';
		Ui::link( home_url( '/' ), __( 'Open your site', 'sitechorus' ), ImportRecords::STATUS_FAILED === $status ? 'secondary' : 'primary', '', false, true );
		Ui::link( Screens::url( Screens::LANGUAGES ), __( 'See your languages', 'sitechorus' ) );

		$other = null;

		foreach ( ( new EditionRegistry() )->all() as $edition ) {
			if ( $edition->id !== $main->id ) {
				$other = $edition;
				break;
			}
		}

		Ui::link(
			Screens::url(
				Screens::TRANSLATIONS,
				array( 'status' => 'unknown_baseline' ) + ( null === $other ? array() : array( 'edition' => $other->id ) )
			),
			__( 'Check translations', 'sitechorus' )
		);
		echo '</div>';
		Ui::card_end();
	}

	/**
	 * The listing choice: for each language other than the main one,
	 * "Leave it out" or "Show the original", each with what it means, in
	 * the form the page's "Import" sends to the confirm dialog.
	 *
	 * @param array<string,mixed> $report Report.
	 */
	private static function render_choice( array $report ): void {
		$main = null;

		foreach ( $report['languages'] as $language ) {
			if ( true === $language['main'] ) {
				$main = $language;
			}
		}

		if ( null === $main ) {
			return;
		}

		Ui::padded_card_start( __( 'What each language lists', 'sitechorus' ), 'sitechorus-polylang-choice-title' );
		echo '<p class="sc-help">' . esc_html__( 'Where a page is not translated, its language can leave it out or show the original. You can change this later on Languages.', 'sitechorus' ) . '</p>';
		echo '<form method="get" id="' . esc_attr( self::CHOICE_FORM ) . '" action="' . esc_url( admin_url( 'admin.php' ) ) . '" data-sitechorus-dialog>';
		echo '<input type="hidden" name="page" value="' . esc_attr( Screens::OVERVIEW ) . '" />';
		echo '<input type="hidden" name="view" value="' . esc_attr( self::VIEW ) . '" />';
		echo '<input type="hidden" name="step" value="confirm" />';

		$policies = self::report_policies( $report );

		foreach ( $report['languages'] as $language ) {
			if ( true === $language['main'] ) {
				continue;
			}

			$name   = (string) $language['edition']['name'];
			$code   = (string) $language['code'];
			$legend = sprintf(
				/* translators: %s: Language name, such as "German". */
				__( 'What %s lists show', 'sitechorus' ),
				$name
			);

			echo '<h3>' . esc_html( $legend ) . '</h3>';
			Ui::choice_cards(
				'content_policies[' . $code . ']',
				$legend,
				array(
					array(
						'value' => 'hide',
						'title' => __( 'Leave it out', 'sitechorus' ),
						'help'  => Labels::content_policy_text( 'hide', $name, (string) $main['edition']['name'] ),
					),
					array(
						'value' => 'fallback',
						'title' => __( 'Show the original', 'sitechorus' ),
						'help'  => Labels::content_policy_text( 'fallback', $name, (string) $main['edition']['name'] ),
					),
				),
				$policies[ $code ] ?? 'hide',
				true
			);
		}//end foreach

		echo '</form>';
		Ui::card_end();
	}

	/**
	 * Content policies posted or asked for, by language code; anything else is left out.
	 *
	 * @param mixed $value The request field.
	 * @return array<string,string>
	 */
	private static function policies( mixed $value ): array {
		$policies = array();

		foreach ( is_array( $value ) ? $value : array() as $code => $policy ) {
			if ( is_string( $code ) && is_string( $policy ) && in_array( $policy, ImportPlanner::CONTENT_POLICIES, true ) ) {
				$policies[ sanitize_key( $code ) ] = $policy;
			}
		}

		return $policies;
	}

	/**
	 * The content policy of each language other than the main one, as the report shows it.
	 *
	 * @param array<string,mixed> $report Report.
	 * @return array<string,string>
	 */
	private static function report_policies( array $report ): array {
		$policies = array();

		foreach ( $report['languages'] as $language ) {
			if ( true !== $language['main'] ) {
				$policies[ (string) $language['code'] ] = (string) $language['edition']['content_policy'];
			}
		}

		return $policies;
	}

	/**
	 * What each language lists under the chosen content policy, and how
	 * long the import takes with what visitors may notice meanwhile.
	 *
	 * @param array<string,mixed> $report Report.
	 * @return list<string>
	 */
	private static function choice_sentences( array $report ): array {
		$main      = '';
		$sentences = array();
		$live      = array();

		foreach ( $report['languages'] as $language ) {
			if ( true === $language['main'] ) {
				$main = (string) $language['edition']['name'];
			}
		}

		foreach ( $report['languages'] as $language ) {
			if ( true === $language['main'] ) {
				continue;
			}

			$sentences[] = Labels::content_policy_text( (string) $language['edition']['content_policy'], (string) $language['edition']['name'], $main );

			if ( 'live' === $language['edition']['state'] ) {
				$live[] = (string) $language['edition']['name'];
			}
		}

		if ( array() !== $live ) {
			$sentences[] = ImportReport::duration_sentence( ImportPlan::duration_for( ImportReport::object_count( $report ) ), $live );
		}

		return $sentences;
	}

	/**
	 * Menus Polylang placed at the active theme's locations, in every language.
	 *
	 * @param PolylangData $data Polylang's data.
	 * @return int
	 */
	private static function menu_count( PolylangData $data ): int {
		$menus = array();

		foreach ( $data->nav_menus()[ (string) get_option( 'stylesheet' ) ] ?? array() as $languages ) {
			foreach ( $languages as $menu ) {
				$menus[ $menu ] = true;
			}
		}

		return count( $menus );
	}

	/**
	 * Published posts in Polylang translation groups with other members.
	 *
	 * @param PolylangData $data Polylang's data.
	 * @return int
	 */
	private static function linked_pages( PolylangData $data ): int {
		$linked = array();

		foreach ( $data->post_groups as $group ) {
			$members = array_filter( $group['members'], static fn ( int $id ): bool => 'publish' === ( $data->posts[ $id ]['status'] ?? '' ) && 'attachment' !== ( $data->posts[ $id ]['type'] ?? '' ) );

			if ( count( $members ) > 1 ) {
				foreach ( $members as $id ) {
					$linked[ $id ] = true;
				}
			}
		}

		return count( $linked );
	}
}
