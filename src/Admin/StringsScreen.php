<?php
/**
 * The Strings screen.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Api\Cursor;
use SiteChorus\Api\StringsController;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Options\SiteTextsService;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Strings\Catalogue;
use SiteChorus\Strings\CatalogueString;
use SiteChorus\Strings\Scanner;
use SiteChorus\Strings\StringsService;
use SiteChorus\Support\ServiceError;

/**
 * SiteChorus → Strings (`ux.md` 5.11): the texts that are not content, per
 * language. The "Your site" card holds the site title, tagline and other
 * site texts of each language (`GET /site-texts`, `PUT /site-texts/{edition}`;
 * editable for people who manage, read-only for people who translate); the
 * list holds the texts of the theme, the plugins and the site
 * (`GET /strings`), filtered by language, source, status and words, 100
 * per page, each with its translation field.
 *
 * Server-rendered: the filter row is a `GET` form, the chips are links,
 * the translation fields and the card's fields belong to one `POST` form
 * (by the `form` attribute) with one "Save", and "Translate checked
 * with…" is a `GET` form that leads to the Translate dialog's page with
 * the checked texts. With JavaScript (`assets/src/admin/strings.js`) each
 * field grows, its own Save appears when it changes, Enter saves it through
 * `PUT /strings/{id}/translations/{edition}` and Shift+Enter adds a line,
 * the bulk action opens the Translate dialog in place, and a running scan
 * is followed until it ends.
 *
 * @phpstan-import-type ScanState from Scanner
 */
final class StringsScreen {

	public const NONCE_ACTION = 'sitechorus_strings';
	public const NONCE_FIELD  = 'sitechorus_strings_nonce';
	public const SCAN_NONCE   = 'sitechorus_strings_scan';

	/**
	 * ID of the save form.
	 */
	public const FORM = 'sitechorus-strings-save';

	/**
	 * Most texts one bulk action takes: a page.
	 */
	private const MAX_ROWS = StringsService::PAGE_SIZE;

	/**
	 * Refusals of the last save, by text ID.
	 *
	 * @var array<int,ServiceError>
	 */
	private static array $errors = array();

	/**
	 * Refusals of the last save of site texts, by edition.
	 *
	 * @var array<string,ServiceError>
	 */
	private static array $site_errors = array();

	/**
	 * Values of the last refused save, to show them again.
	 *
	 * @var array{strings:array<int,mixed>,site:array<string,array<string,string>>}
	 */
	private static array $submitted = array(
		'strings' => array(),
		'site'    => array(),
	);

	/**
	 * Screen load: start a scan, go to the Translate dialog's page with the
	 * checked texts, or save; then redirect.
	 */
	public static function on_load(): void {
		$redirect = self::scan() ?? self::bulk_redirect() ?? self::handle();

		if ( null !== $redirect ) {
			wp_safe_redirect( $redirect );
			exit;
		}
	}

	/**
	 * "Scan for texts": a link with a nonce, for people who manage.
	 *
	 * @return string|null Address to redirect to, null when not asked.
	 */
	public static function scan(): ?string {
		if ( 'scan' !== Ui::query_arg( 'action' ) ) {
			return null;
		}

		check_admin_referer( self::SCAN_NONCE );

		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to scan the theme and plugins of this site.', 'sitechorus' ), '', array( 'response' => 403 ) );
		}

		( new StringsService() )->scan( Actor::current() );

		return Screens::url( Screens::STRINGS, self::list_args() + array( 'notice' => 'scan_started' ) );
	}

	/**
	 * "Translate checked with…" is a `GET` form: it goes to the Translate
	 * dialog's page with the checked texts. Nothing changes here, so it
	 * needs no nonce.
	 *
	 * @return string|null Address of the dialog's page, null when not asked.
	 */
	public static function bulk_redirect(): ?string {
		if ( 'translate' !== Ui::query_arg( 'bulk' ) ) {
			return null;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only: which texts the next page shows.
		$rows    = isset( $_GET['rows'] ) && is_array( $_GET['rows'] ) ? array_map( 'absint', wp_unslash( $_GET['rows'] ) ) : array();
		$ids     = array_values( array_unique( array_filter( array_slice( $rows, 0, self::MAX_ROWS ) ) ) );
		$edition = Ui::query_arg( 'edition' );

		if ( array() === $ids ) {
			return Screens::url( Screens::STRINGS, self::list_args() + array( 'notice' => 'none_checked' ) );
		}

		return TranslateRequest::strings( $ids, '' === $edition ? array() : array( $edition ), 'strings' )->url();
	}

	/**
	 * The page's one Save: the site texts of each language (people who
	 * manage) and the translations of the texts on the page that changed.
	 * Checks the nonce and the capability before reading any input, and
	 * calls the services the API calls.
	 *
	 * @return string|null Address to redirect to, null to render the refusals.
	 */
	public static function handle(): ?string {
		self::$errors      = array();
		self::$site_errors = array();

		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) ) {
			return null;
		}

		check_admin_referer( self::NONCE_ACTION, self::NONCE_FIELD );

		if ( ! current_user_can( Capabilities::TRANSLATE ) && ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to translate on this site.', 'sitechorus' ), '', array( 'response' => 403 ) );
		}

		$actor   = Actor::current();
		$saved   = 0;
		$edition = isset( $_POST['edition'] ) ? sanitize_key( wp_unslash( $_POST['edition'] ) ) : '';

		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Translations keep their HTML; SiteTextsService and StringsService clean every value as the text it replaces is cleaned.
		$site     = isset( $_POST['site_texts'] ) && is_array( $_POST['site_texts'] ) ? wp_unslash( $_POST['site_texts'] ) : array();
		$site_was = isset( $_POST['site_texts_was'] ) && is_array( $_POST['site_texts_was'] ) ? wp_unslash( $_POST['site_texts_was'] ) : array();
		$texts    = isset( $_POST['strings'] ) && is_array( $_POST['strings'] ) ? wp_unslash( $_POST['strings'] ) : array();
		$was      = isset( $_POST['strings_was'] ) && is_array( $_POST['strings_was'] ) ? wp_unslash( $_POST['strings_was'] ) : array();
		// phpcs:enable

		if ( current_user_can( Capabilities::MANAGE ) ) {
			$service = new SiteTextsService();

			foreach ( $site as $language => $values ) {
				$changes = self::changed( is_array( $values ) ? $values : array(), is_array( $site_was[ $language ] ?? null ) ? $site_was[ $language ] : array() );

				if ( array() === $changes ) {
					continue;
				}

				self::$submitted['site'][ (string) $language ] = array_map( 'strval', array_filter( is_array( $values ) ? $values : array(), 'is_string' ) );

				try {
					$service->update( $actor, sanitize_key( (string) $language ), array( 'texts' => array_map( static fn ( mixed $text ): ?string => '' === trim( (string) $text ) ? null : (string) $text, $changes ) ) );
					$saved += count( $changes );
				} catch ( ServiceError $error ) {
					self::$site_errors[ (string) $language ] = $error;
				}
			}
		}//end if

		$changes = array();

		foreach ( $texts as $id => $value ) {
			$value = is_array( $value ) ? array_values( array_map( 'strval', $value ) ) : (string) $value;
			$old   = $was[ $id ] ?? null;
			$old   = is_array( $old ) ? array_values( array_map( 'strval', $old ) ) : (string) $old;

			if ( $value !== $old ) {
				$changes[ (int) $id ] = $value;
			}
		}

		if ( array() !== $changes && current_user_can( Capabilities::TRANSLATE ) ) {
			try {
				$result       = ( new StringsService() )->set_many( $actor, $edition, $changes );
				$saved       += $result['changed'];
				self::$errors = $result['errors'];
			} catch ( ServiceError $error ) {
				self::$errors = array_fill_keys( array_keys( $changes ), $error );
			}

			self::$submitted['strings'] = $changes;
		}

		if ( array() !== self::$errors || array() !== self::$site_errors ) {
			return null;
		}

		return Screens::url(
			Screens::STRINGS,
			self::list_args() + array(
				'notice' => 'saved',
				'count'  => (string) $saved,
			)
		);
	}

	/**
	 * Render the screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( Capabilities::TRANSLATE ) && ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to see the texts of this site.', 'sitechorus' ), '', array( 'response' => 403 ) );
		}

		$registry = new EditionRegistry();
		$manage   = current_user_can( Capabilities::MANAGE );

		if ( count( $registry->all() ) < 2 ) {
			self::render_without_language( $manage );
			return;
		}

		$actor   = Actor::current();
		$service = new StringsService( null, $registry );
		$scan    = Scanner::state();
		$filters = self::filters();

		try {
			$edition = $service->edition( $actor, $filters['edition'] );
		} catch ( ServiceError $error ) {
			$edition = $service->edition( $actor, '' );
		}

		Ui::page_start(
			__( 'Strings', 'sitechorus' ),
			array(
				'action'       => $manage ? self::scan_url() : '',
				'action_label' => __( 'Scan for texts', 'sitechorus' ),
				'intro'        => __( 'Texts from your theme and plugins, translated per language. Content lives under Translations.', 'sitechorus' ),
			)
		);

		self::render_notices( $edition );
		self::render_files( $service );
		self::render_save_form( $edition );
		self::render_site_texts( $actor, $registry, $manage );
		self::render_texts( $actor, $service, $registry, $edition, $filters, $scan, $manage );

		Ui::page_end(
			array(
				'wp sitechorus strings scan',
				'wp sitechorus strings list --edition=' . $edition->id . ' --status=untranslated',
				'wp sitechorus strings set <id> "<translation>" --edition=' . $edition->id,
				'wp sitechorus translate --kind=string --status=untranslated --edition=' . $edition->id . ' --source=wordpress-ai --dry-run',
			),
			array(
				'GET /wp-json/sitechorus/v1/strings?edition=' . $edition->id . '&status=untranslated',
				'PUT /wp-json/sitechorus/v1/strings/<id>/translations/' . $edition->id,
				'POST /wp-json/sitechorus/v1/strings/scan',
				'PUT /wp-json/sitechorus/v1/site-texts/' . $edition->id,
			)
		);
	}

	/**
	 * A site with one language: nothing to translate into yet.
	 *
	 * @param bool $manage Whether the person manages SiteChorus.
	 */
	private static function render_without_language( bool $manage ): void {
		Ui::page_start( __( 'Strings', 'sitechorus' ), array( 'intro' => __( 'Texts from your theme and plugins, translated per language. Content lives under Translations.', 'sitechorus' ) ) );
		echo '<section class="sc-card">';
		Ui::empty_state(
			__( 'Add a language first.', 'sitechorus' ),
			$manage
				? __( 'Strings lists the texts your theme and plugins show once your site has a second language to translate them into.', 'sitechorus' )
				: __( 'Strings lists the texts your theme and plugins show once your site has a second language. Ask an administrator to add one.', 'sitechorus' ),
			$manage ? Screens::url( Screens::LANGUAGES, array( 'view' => 'add' ) ) : '',
			__( 'Add a language', 'sitechorus' ),
			true,
			true
		);
		echo '</section>';
		Ui::page_end( array( 'wp sitechorus editions create <id> --language=<tag> --locale=<locale> --name=<name>' ), array( 'POST /wp-json/sitechorus/v1/editions' ) );
	}

	/**
	 * Result notices after a redirect, and refusals of the last save.
	 *
	 * @param Edition $edition The list's language.
	 */
	private static function render_notices( Edition $edition ): void {
		$count = (int) Ui::query_arg( 'count' );

		Ui::result_notice(
			array(
				'saved'        => array(
					'success',
					0 === $count
						? __( 'Nothing changed.', 'sitechorus' )
						/* translators: %s: Number of texts. */
						: sprintf( _n( 'Saved %s text.', 'Saved %s texts.', $count, 'sitechorus' ), number_format_i18n( $count ) ),
				),
				'scan_started' => array( 'info', __( 'Scanning your theme and plugins for texts. This takes a moment; the list fills in when it is done.', 'sitechorus' ) ),
				'none_checked' => array( 'info', __( 'Check the texts first, then choose what to do with them.', 'sitechorus' ) ),
			)
		);

		$refused = count( self::$errors ) + count( self::$site_errors );

		if ( $refused > 0 ) {
			/* translators: 1: Number of texts, 2: Language name. */
			Ui::notice( 'error', sprintf( _n( '%1$s text was not saved. The reason is under it; your other changes in %2$s were saved.', '%1$s texts were not saved. The reasons are under them; your other changes in %2$s were saved.', $refused, 'sitechorus' ), number_format_i18n( $refused ), $edition->name ) );
		}
	}

	/**
	 * The callout when the compiled files cannot be written.
	 *
	 * @param StringsService $service Strings service.
	 */
	private static function render_files( StringsService $service ): void {
		$files = $service->files();

		if ( $files['writable'] ) {
			return;
		}

		echo '<div class="sc-callout sc-callout--warn" data-sitechorus-files-blocked><p><strong>' . esc_html__( 'Translations cannot reach your site yet.', 'sitechorus' ) . '</strong> ' . esc_html( (string) $files['next_step'] ) . '</p></div>';
	}

	/**
	 * The page's one `POST` form, empty: the card's fields, the translation
	 * fields and both Save buttons belong to it through the `form`
	 * attribute, so the card saves in every state of the list, also before
	 * the first scan.
	 *
	 * @param Edition $edition The list's language.
	 */
	private static function render_save_form( Edition $edition ): void {
		if ( ! current_user_can( Capabilities::TRANSLATE ) && ! current_user_can( Capabilities::MANAGE ) ) {
			return;
		}

		echo '<form id="' . esc_attr( self::FORM ) . '" method="post" action="' . esc_url( Screens::url( Screens::STRINGS, array( 'edition' => $edition->id ) + self::list_args() ) ) . '">';
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		echo '<input type="hidden" name="edition" value="' . esc_attr( $edition->id ) . '" />';
		echo '</form>';
	}

	/**
	 * The "Your site" card: the site texts of each language other than the
	 * main one, the main ones as placeholders. Editable for people who
	 * manage, read-only for people who translate.
	 *
	 * @param Actor           $actor    Who looks.
	 * @param EditionRegistry $registry Editions.
	 * @param bool            $manage   Whether the person manages SiteChorus.
	 */
	private static function render_site_texts( Actor $actor, EditionRegistry $registry, bool $manage ): void {
		try {
			$texts = ( new SiteTextsService( $registry ) )->get( $actor );
		} catch ( ServiceError $error ) {
			return;
		}

		$main = $registry->main();

		Ui::card_start( __( 'Your site', 'sitechorus' ), 'sitechorus-site-texts-title', '', '', 'sc-site-texts', $manage ? '' : __( 'Ask an administrator to change these.', 'sitechorus' ) );
		/* translators: %s: Main language name, such as "English". */
		echo '<div class="sc-card-body sc-site-texts-body"><p class="sc-muted sc-small">' . esc_html( sprintf( __( 'Each language\'s own site title and tagline. Where a field is empty, the %s one shows.', 'sitechorus' ), $main->name ) ) . '</p>';

		foreach ( $registry->all() as $edition ) {
			if ( $edition->id === $main->id || ! array_key_exists( $edition->id, (array) ( $texts['texts'][0]['editions'] ?? array() ) ) ) {
				continue;
			}

			$error = self::$site_errors[ $edition->id ] ?? null;

			echo '<fieldset class="sc-site-texts-row"><legend class="sc-strong">' . esc_html( $edition->name ) . '</legend><div class="sc-site-texts-fields">';

			foreach ( $texts['texts'] as $text ) {
				$key   = (string) $text['key'];
				$own   = $text['editions'][ $edition->id ] ?? null;
				$main_ = is_string( $text['main'] ?? null ) ? $text['main'] : '';
				$value = self::$submitted['site'][ $edition->id ][ $key ] ?? ( is_string( $own ) ? $own : '' );
				$id    = 'sitechorus-site-text-' . $edition->id . '-' . sanitize_html_class( $key );

				echo '<div class="sc-field"><label class="sc-label" for="' . esc_attr( $id ) . '">';
				self::render_site_text_label( (string) $text['label'], $key, $main_ );
				echo '</label>';

				if ( $manage ) {
					echo '<input type="text" id="' . esc_attr( $id ) . '" name="' . esc_attr( 'site_texts[' . $edition->id . '][' . $key . ']' ) . '" value="' . esc_attr( $value ) . '" placeholder="' . esc_attr( $main_ ) . '" form="' . esc_attr( self::FORM ) . '" lang="' . esc_attr( $edition->language ) . '" dir="' . esc_attr( $edition->direction ) . '"' . ( null === $error ? '' : ' aria-invalid="true" aria-describedby="' . esc_attr( 'sitechorus-site-texts-' . $edition->id . '-error' ) . '"' ) . ' />';
					echo '<input type="hidden" name="' . esc_attr( 'site_texts_was[' . $edition->id . '][' . $key . ']' ) . '" value="' . esc_attr( is_string( $own ) ? $own : '' ) . '" form="' . esc_attr( self::FORM ) . '" />';
				} else {
					// Read-only: the field shows what visitors read.
					echo '<input type="text" id="' . esc_attr( $id ) . '" value="' . esc_attr( is_string( $own ) ? $own : '' ) . '" placeholder="' . esc_attr( $main_ ) . '" readonly lang="' . esc_attr( $edition->language ) . '" dir="' . esc_attr( $edition->direction ) . '" />';
				}

				echo '</div>';
			}//end foreach

			echo '</div>';

			if ( null !== $error ) {
				echo '<p class="sc-error" id="' . esc_attr( 'sitechorus-site-texts-' . $edition->id . '-error' ) . '">' . esc_html( $error->getMessage() ) . '</p>';
			}

			echo '</fieldset>';
		}//end foreach

		if ( $manage ) {
			echo '<div class="sc-row sc-site-texts-save"><button type="submit" class="button" form="' . esc_attr( self::FORM ) . '" name="save" value="site">' . esc_html__( 'Save', 'sitechorus' ) . '</button></div>';
		}

		echo '</div>';
		Ui::card_end();
	}

	/**
	 * A site text's label. A text registered without a readable label is
	 * named by its stored name, such as "lwptoc_general/labelHide"; it is
	 * labelled with its current text ("Hide") instead, its name in small
	 * print under it.
	 *
	 * @param string $label Label as registered.
	 * @param string $key   Stored name.
	 * @param string $main  Its text in the main language.
	 */
	private static function render_site_text_label( string $label, string $key, string $main ): void {
		$main = trim( wp_strip_all_tags( $main ) );

		if ( '' === $main || ! str_starts_with( $label, $key ) ) {
			echo esc_html( $label );
			return;
		}

		echo esc_html( wp_html_excerpt( $main, 60, '…' ) ) . '<span class="sc-field-key sc-small sc-muted">' . esc_html( $label ) . '</span>';
	}

	/**
	 * The texts: the scan's state, the filter row, the chips and the list.
	 *
	 * @param Actor                $actor    Who looks.
	 * @param StringsService       $service  Strings service.
	 * @param EditionRegistry      $registry Editions.
	 * @param Edition              $edition  The list's language.
	 * @param array<string,string> $filters  Filters.
	 * @param array                $scan     The scan's state.
	 * @phpstan-param ScanState $scan
	 * @param bool                 $manage   Whether the person manages SiteChorus.
	 */
	private static function render_texts( Actor $actor, StringsService $service, EditionRegistry $registry, Edition $edition, array $filters, array $scan, bool $manage ): void {
		$running = in_array( $scan['status'], array( Scanner::QUEUED, Scanner::RUNNING ), true );
		$view    = StringsService::scan_view( $scan );

		echo '<section class="sc-card" aria-labelledby="sitechorus-strings-title"><div class="sc-card-head"><h2 id="sitechorus-strings-title">' . esc_html__( 'Theme and plugin texts', 'sitechorus' ) . '</h2>';

		if ( Scanner::DONE === $scan['status'] && ! $running ) {
			echo '<span class="sc-muted sc-small">' . esc_html( (string) $view['sentence'] ) . '</span>';
		}

		echo '</div>';

		if ( $running ) {
			echo '<div class="sc-callout sc-callout--info" data-sitechorus-strings-scan="' . esc_attr( rest_url( 'sitechorus/v1/strings/scan' ) ) . '"><p><span class="sc-spin" aria-hidden="true"></span> ' . esc_html( (string) $view['sentence'] ) . '</p>';
			echo '<div class="sc-row" data-sitechorus-no-js><a class="button" href="' . esc_url( Screens::url( Screens::STRINGS, self::list_args() ) ) . '">' . esc_html__( 'Refresh', 'sitechorus' ) . '</a></div></div>';
		}

		$catalogue = new Catalogue();

		if ( 0 === $catalogue->count() ) {
			if ( ! $running ) {
				Ui::empty_state(
					__( 'No texts yet.', 'sitechorus' ),
					$manage
						? __( 'Scan your theme and plugins to collect the texts they show.', 'sitechorus' )
						: __( 'Scan your theme and plugins to collect the texts they show. Ask an administrator to start the scan.', 'sitechorus' ),
					$manage ? self::scan_url() : '',
					__( 'Scan for texts', 'sitechorus' )
				);
			}

			echo '</section>';
			return;
		}

		try {
			// The screen lists the texts visitors see unless asked for all; the API lists all unless asked.
			$page = $service->list( $actor, array( 'edition' => $edition->id ) + self::service_filters( $filters ), StringsService::PAGE_SIZE, self::after() );
		} catch ( ServiceError $error ) {
			Ui::callout( 'bad', $error->getMessage() );
			echo '</section>';
			return;
		}

		self::render_filters( $service, $actor, $registry, $edition, $filters );
		echo '<div class="sc-row sc-strings-chips">';
		self::render_shown_chips( $edition, $filters );
		self::render_chips( $edition, $filters, $page['counts'] );
		echo '</div>';

		if ( array() === $page['items'] ) {
			Ui::empty_state(
				__( 'No texts match.', 'sitechorus' ),
				'' === $filters['search'] ? __( 'Choose another status or source to see more texts.', 'sitechorus' ) : __( 'Try other words, or clear the search.', 'sitechorus' ),
				Screens::url(
					Screens::STRINGS,
					array(
						'edition' => $edition->id,
						'shown'   => 'all',
					)
				),
				__( 'Show all texts', 'sitechorus' )
			);
			echo '</section>';
			return;
		}

		$translate = current_user_can( Capabilities::TRANSLATE );

		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" data-sitechorus-strings-bulk>';
		echo '<input type="hidden" name="page" value="' . esc_attr( Screens::STRINGS ) . '" /><input type="hidden" name="edition" value="' . esc_attr( $edition->id ) . '" />';

		if ( $translate ) {
			echo '<div class="sc-actions-bar sc-bulk">';
			echo '<button type="submit" class="button" name="bulk" value="translate">' . esc_html__( 'Translate checked with…', 'sitechorus' ) . '</button>';
			echo '<span class="sc-muted sc-small" data-sitechorus-bulk-count aria-live="polite"></span></div>';
		}

		Ui::table_start(
			array(
				array(
					'label'      => __( 'Select all on this page', 'sitechorus' ),
					'class'      => 'sc-check',
					'hidden'     => true,
					'select_all' => 'sitechorus-strings-select-page',
				),
				array( 'label' => __( 'Text', 'sitechorus' ) ),
				/* translators: %s: Language name. */
				array( 'label' => sprintf( __( 'Translation into %s', 'sitechorus' ), $edition->name ) ),
				array( 'label' => __( 'Where', 'sitechorus' ) ),
			),
			__( 'Theme and plugin texts', 'sitechorus' ),
			false,
			array(
				'data-sitechorus-strings' => (string) wp_json_encode(
					array(
						'edition' => $edition->id,
						'saved'   => __( 'Saved.', 'sitechorus' ),
						'removed' => __( 'Removed. The language pack\'s text or the original shows.', 'sitechorus' ),
						'failed'  => __( 'Not saved. Try again.', 'sitechorus' ),
					)
				),
			)
		);

		foreach ( $page['items'] as $item ) {
			self::render_row( $item, $edition, $translate );
		}

		Ui::table_end();
		echo '</form>';

		self::render_pagination( $edition, $filters, $page['next'] );

		if ( $translate || $manage ) {
			// Under 782 px the bar sticks to the bottom of the screen while the list shows.
			echo '<div class="sc-actions-bar sc-strings-save">';
			echo '<span class="sc-grow sc-muted sc-small">' . esc_html__( 'Saves your site texts and the translations on this page that you changed.', 'sitechorus' ) . '</span>';
			echo '<button type="submit" class="button" form="' . esc_attr( self::FORM ) . '" name="save" value="page">' . esc_html__( 'Save', 'sitechorus' ) . '</button>';
			echo '</div>';
		}

		echo '</section>';
	}

	/**
	 * The filter row: language, source and words, as a `GET` form.
	 *
	 * @param StringsService       $service  Strings service.
	 * @param Actor                $actor    Who looks.
	 * @param EditionRegistry      $registry Editions.
	 * @param Edition              $edition  The list's language.
	 * @param array<string,string> $filters  Filters.
	 */
	private static function render_filters( StringsService $service, Actor $actor, EditionRegistry $registry, Edition $edition, array $filters ): void {
		$languages = array();
		$main      = $registry->main();

		foreach ( $registry->all() as $language ) {
			/* translators: %s: Language name. */
			$languages[ $language->id ] = $language->id === $main->id ? sprintf( __( '%s (main language)', 'sitechorus' ), $language->name ) : $language->name;
		}

		$from = array( '' => __( 'Everywhere', 'sitechorus' ) );

		foreach ( $service->sources( $actor ) as $source ) {
			$from[ $source['slug'] ] = self::where( $source, $source['slug'] );
		}

		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="sc-filters" role="search">';
		echo '<input type="hidden" name="page" value="' . esc_attr( Screens::STRINGS ) . '" />';

		if ( 'all' !== $filters['status'] ) {
			echo '<input type="hidden" name="status" value="' . esc_attr( $filters['status'] ) . '" />';
		}

		if ( '' !== $filters['shown'] ) {
			echo '<input type="hidden" name="shown" value="' . esc_attr( $filters['shown'] ) . '" />';
		}

		Ui::select( 'edition', __( 'In language', 'sitechorus' ), $languages, $edition->id );
		Ui::select( 'domain', __( 'From', 'sitechorus' ), $from, $filters['domain'] );
		Ui::field( 'search', __( 'Search texts', 'sitechorus' ), $filters['search'], '', '', array(), 'search' );
		echo '<div class="sc-field sc-filters-submit"><button type="submit" class="button">' . esc_html__( 'Filter', 'sitechorus' ) . '</button></div>';
		echo '</form>';
	}

	/**
	 * Which texts the list shows: those visitors see (the default) or all
	 * of them, also the ones only the editors show, each with its count
	 * for the same language, source and words.
	 *
	 * @param Edition              $edition The list's language.
	 * @param array<string,string> $filters Filters.
	 */
	private static function render_shown_chips( Edition $edition, array $filters ): void {
		$catalogue = new Catalogue();
		$packs     = Scanner::pack_ids( $edition->id );
		$rest      = array_diff_key( $filters, array_flip( array( 'shown', 'edition' ) ) );
		$chips     = array();

		if ( 'all' === $rest['status'] ) {
			unset( $rest['status'] );
		}

		foreach ( array(
			''    => __( 'Shown to visitors', 'sitechorus' ),
			'all' => __( 'All texts', 'sitechorus' ),
		) as $shown => $label ) {
			$chips[] = array(
				'label'   => $label,
				'count'   => $catalogue->counts( $edition->id, trim( $filters['domain'] ), trim( $filters['search'] ), $packs, '' === $shown )['all'],
				'url'     => Screens::url( Screens::STRINGS, array_filter( array( 'edition' => $edition->id ) + $rest + array( 'shown' => $shown ) ) ),
				'current' => $shown === $filters['shown'],
			);
		}

		Ui::chip_filters( __( 'Texts by where they show', 'sitechorus' ), $chips );
	}

	/**
	 * The chips with their counts.
	 *
	 * @param Edition                                        $edition The list's language.
	 * @param array<string,string>                           $filters Filters.
	 * @param array{untranslated:int,translated:int,all:int} $counts  Counts.
	 */
	private static function render_chips( Edition $edition, array $filters, array $counts ): void {
		$chips = array();

		foreach ( array(
			'untranslated' => __( 'Untranslated', 'sitechorus' ),
			'translated'   => __( 'Translated', 'sitechorus' ),
			'all'          => __( 'All', 'sitechorus' ),
		) as $status => $label ) {
			$chips[] = array(
				'label'   => $label,
				'count'   => $counts[ $status ],
				'url'     => Screens::url( Screens::STRINGS, array_filter( array( 'status' => 'all' === $status ? '' : $status ) + array( 'edition' => $edition->id ) + array_diff_key( $filters, array_flip( array( 'status', 'edition' ) ) ) ) ),
				'current' => $status === $filters['status'],
			);
		}

		Ui::chip_filters( __( 'Texts by status', 'sitechorus' ), $chips );
	}

	/**
	 * One text: the original with its context and placeholders, the
	 * translation field, and where it comes from.
	 *
	 * @param array<string,mixed> $item      Text from `GET /strings`.
	 * @param Edition             $edition   The list's language.
	 * @param bool                $translate Whether the person may translate.
	 */
	private static function render_row( array $item, Edition $edition, bool $translate ): void {
		$id           = (int) $item['id'];
		$plural       = is_string( $item['plural'] ?? null );
		$translation  = is_array( $item['translation'] ?? null ) ? $item['translation'] : null;
		$pack         = is_array( $item['language_pack'] ?? null ) ? $item['language_pack'] : null;
		$shown        = $translation ?? $pack;
		$forms        = (int) $item['forms'];
		$error        = self::$errors[ $id ] ?? null;
		$submitted    = self::$submitted['strings'][ $id ] ?? null;
		$source       = (array) $item['source'];
		$placeholders = is_array( $item['placeholders'] ?? null ) ? $item['placeholders'] : array();
		$lang         = in_array( $source['kind'] ?? '', array( CatalogueString::FROM_THEME, CatalogueString::FROM_PLUGIN ), true ) ? 'en' : ( new EditionRegistry() )->main()->language;
		$field        = 'sitechorus-string-' . $id;

		echo '<tr data-sitechorus-string-row="' . esc_attr( (string) $id ) . '"' . ( null === $error ? '' : ' class="sc-attention"' ) . '>';
		echo '<td class="sc-check"><input type="checkbox" name="rows[]" value="' . esc_attr( (string) $id ) . '" id="' . esc_attr( $field . '-check' ) . '" /><label class="screen-reader-text" for="' . esc_attr( $field . '-check' ) . '">' . esc_html( (string) $item['text'] ) . '</label></td>';

		Ui::cell_start( __( 'Text', 'sitechorus' ), 'sc-string-text' );
		echo '<span class="sc-strong" lang="' . esc_attr( $lang ) . '">' . esc_html( (string) $item['text'] ) . '</span>';

		if ( $plural ) {
			/* translators: %s: The plural original. */
			echo '<div class="sc-small" lang="' . esc_attr( $lang ) . '">' . esc_html( sprintf( __( 'Plural: %s', 'sitechorus' ), (string) $item['plural'] ) ) . '</div>';
		}

		if ( is_string( $item['context'] ?? null ) ) {
			echo '<div class="sc-muted sc-small">' . esc_html( $item['context'] ) . '</div>';
		}

		if ( array() !== $placeholders ) {
			echo '<div class="sc-tags" aria-label="' . esc_attr__( 'Placeholders WordPress fills in', 'sitechorus' ) . '">';

			foreach ( $placeholders as $placeholder ) {
				echo '<code class="sc-tag">' . esc_html( (string) $placeholder ) . '</code> ';
			}

			echo '</div>';
		}

		if ( false === $item['seen'] ) {
			echo '<div class="sc-muted sc-small">' . esc_html__( 'Not found in the last scan; its translations are kept.', 'sitechorus' ) . '</div>';
		}

		echo '</td>';

		Ui::cell_start( sprintf( /* translators: %s: Language name. */ __( 'Translation into %s', 'sitechorus' ), $edition->name ), 'sc-string-translation' );
		self::render_status_chip( $item );

		$values = $shown ? ( $plural ? (array) ( $shown['plural'] ?? array() ) : array( (string) ( $shown['text'] ?? '' ) ) ) : array();
		$was    = $values;
		$values = null === $submitted ? $values : ( is_array( $submitted ) ? $submitted : array( $submitted ) );
		$count  = $plural ? $forms : 1;
		$label  = sprintf(
			/* translators: 1: Original text, 2: Language name. */
			__( 'Translation of "%1$s" into %2$s', 'sitechorus' ),
			wp_html_excerpt( (string) $item['text'], 60, '…' ),
			$edition->name
		);

		echo '<div class="sc-string-forms" data-sitechorus-string="' . esc_attr( (string) $id ) . '">';

		for ( $form = 0; $form < $count; $form++ ) {
			$name  = $plural ? 'strings[' . $id . '][' . $form . ']' : 'strings[' . $id . ']';
			$input = $field . ( $plural ? '-' . $form : '' );

			if ( $plural ) {
				echo '<label class="sc-small sc-muted" for="' . esc_attr( $input ) . '">' . esc_html( self::form_label( $form, $count ) ) . '<span class="screen-reader-text"> ' . esc_html( $label ) . '</span></label>';
			} else {
				echo '<label class="screen-reader-text" for="' . esc_attr( $input ) . '">' . esc_html( $label ) . '</label>';
			}

			echo '<textarea id="' . esc_attr( $input ) . '" name="' . esc_attr( $name ) . '" rows="1" form="' . esc_attr( self::FORM ) . '" lang="' . esc_attr( $edition->language ) . '" dir="' . esc_attr( $edition->direction ) . '" placeholder="' . esc_attr( $plural && $form > 0 ? (string) $item['plural'] : (string) $item['text'] ) . '"' . ( $translate ? '' : ' readonly' ) . ( null === $error ? '' : ' aria-invalid="true" aria-describedby="' . esc_attr( $field . '-error' ) . '"' ) . '>' . esc_textarea( (string) ( $values[ $form ] ?? '' ) ) . '</textarea>';

			if ( $translate ) {
				echo '<input type="hidden" name="' . esc_attr( $plural ? 'strings_was[' . $id . '][' . $form . ']' : 'strings_was[' . $id . ']' ) . '" value="' . esc_attr( (string) ( $was[ $form ] ?? '' ) ) . '" form="' . esc_attr( self::FORM ) . '" />';
			}
		}//end for

		if ( $translate ) {
			echo '<div class="sc-row sc-string-actions"><button type="button" class="button button-small" data-sitechorus-string-save hidden>' . esc_html__( 'Save', 'sitechorus' ) . '<span class="screen-reader-text"> ' . esc_html( $label ) . '</span></button><span class="sc-small sc-muted" data-sitechorus-string-result></span></div>';
		}

		if ( null !== $error ) {
			echo '<p class="sc-error" id="' . esc_attr( $field . '-error' ) . '">' . esc_html( $error->getMessage() ) . '</p>';
		}

		echo '</div></td>';
		Ui::cell( __( 'Where', 'sitechorus' ), self::where( $source, (string) $item['domain'] ), 'sc-muted sc-small' );
		echo '</tr>';
	}

	/**
	 * Where a text comes from, by the name people know: "Twenty
	 * Twenty-Five (theme)", "Garden Shop (plugin)", "Texts you added".
	 *
	 * @param array<mixed> $source The text's source from `GET /strings`: `kind`, `slug` and `name`.
	 * @param string       $domain The text's domain, when the source has no name.
	 * @return string
	 */
	private static function where( array $source, string $domain ): string {
		$name = is_string( $source['name'] ?? null ) && '' !== $source['name'] ? $source['name'] : $domain;

		return match ( $source['kind'] ?? '' ) {
			/* translators: %s: Theme name. */
			CatalogueString::FROM_THEME => sprintf( __( '%s (theme)', 'sitechorus' ), $name ),
			/* translators: %s: Plugin name. */
			CatalogueString::FROM_PLUGIN => sprintf( __( '%s (plugin)', 'sitechorus' ), $name ),
			default => $name,
		};
	}

	/**
	 * The chip of a text's state in the language.
	 *
	 * @param array<string,mixed> $item Text.
	 */
	private static function render_status_chip( array $item ): void {
		$by = $item['translated_by'] ?? null;

		echo '<span data-sitechorus-string-chip>';

		match ( $by ) {
			'language_pack' => Ui::chip( 'ok', __( 'Translated · from the language pack', 'sitechorus' ) ),
			'run' => Ui::chip( 'ok', __( 'Translated · by a run', 'sitechorus' ) ),
			'import' => Ui::chip( 'ok', __( 'Translated · imported', 'sitechorus' ) ),
			'person' => Ui::chip( 'ok', __( 'Translated', 'sitechorus' ) ),
			// Grey like Missing on Translations; the dashed look is "Not checked yet".
			default => Ui::chip( 'idle', __( 'Untranslated', 'sitechorus' ) ),
		};

		echo '</span>';
	}

	/**
	 * The label of a plural form.
	 *
	 * @param int $form  Form number.
	 * @param int $count Forms of the language.
	 * @return string
	 */
	private static function form_label( int $form, int $count ): string {
		if ( 2 === $count ) {
			return 0 === $form ? __( 'One', 'sitechorus' ) : __( 'More than one', 'sitechorus' );
		}

		/* translators: %d: Number of the plural form. */
		return sprintf( __( 'Form %d', 'sitechorus' ), $form + 1 );
	}

	/**
	 * Links to the next page and back to the first.
	 *
	 * @param Edition              $edition The list's language.
	 * @param array<string,string> $filters Filters.
	 * @param int|null             $next    Last ID of this page when there is a next one.
	 */
	private static function render_pagination( Edition $edition, array $filters, ?int $next ): void {
		$cursor = Ui::query_arg( 'cursor' );

		if ( '' === $cursor && null === $next ) {
			return;
		}

		$args = array_filter( array( 'edition' => $edition->id ) + array_diff_key( $filters, array( 'edition' => true ) ) + array( 'status' => '' ) );

		if ( 'all' === ( $args['status'] ?? '' ) ) {
			unset( $args['status'] );
		}

		echo '<nav class="sc-actions-bar sc-pages" aria-label="' . esc_attr__( 'Pages', 'sitechorus' ) . '">';

		if ( '' !== $cursor ) {
			Ui::link( Screens::url( Screens::STRINGS, $args ), __( 'First page', 'sitechorus' ) );
		}

		if ( null !== $next ) {
			Ui::link(
				Screens::url( Screens::STRINGS, $args + array( 'cursor' => Cursor::encode( StringsController::CURSOR, array( 'id' => $next ) ) ) ),
				/* translators: %d: Texts per page. */
				sprintf( __( 'Next %d', 'sitechorus' ), StringsService::PAGE_SIZE )
			);
		}

		echo '</nav>';
	}

	/**
	 * The list's filters from the address.
	 *
	 * @return array{edition:string,status:string,domain:string,search:string,shown:string}
	 */
	private static function filters(): array {
		$status = Ui::query_arg( 'status' );

		return array(
			'edition' => sanitize_key( Ui::query_arg( 'edition' ) ),
			'status'  => in_array( $status, Catalogue::STATUSES, true ) ? $status : 'all',
			'domain'  => Ui::query_arg( 'domain' ),
			'search'  => Ui::query_arg( 'search' ),
			// Empty: the texts visitors see, the screen's default; "all": every text.
			'shown'   => 'all' === Ui::query_arg( 'shown' ) ? 'all' : '',
		);
	}

	/**
	 * The screen's filters as `StringsService::list()` takes them.
	 *
	 * @param array<string,string> $filters Filters.
	 * @return array<string,string>
	 */
	private static function service_filters( array $filters ): array {
		return array(
			'status' => $filters['status'],
			'domain' => $filters['domain'],
			'search' => $filters['search'],
			'shown'  => 'all' === $filters['shown'] ? 'all' : 'visitors',
		);
	}

	/**
	 * The address arguments of the list as it is, to come back to it.
	 *
	 * @return array<string,string>
	 */
	private static function list_args(): array {
		$filters = self::filters();

		if ( 'all' === $filters['status'] ) {
			$filters['status'] = '';
		}

		return array_filter( $filters + array( 'cursor' => Ui::query_arg( 'cursor' ) ) );
	}

	/**
	 * The last ID of the previous page, from the cursor.
	 *
	 * @return int
	 */
	private static function after(): int {
		$cursor = Ui::query_arg( 'cursor' );

		if ( '' === $cursor ) {
			return 0;
		}

		try {
			$position = Cursor::decode( $cursor, StringsController::CURSOR, array( 'id' ) );
		} catch ( ServiceError $error ) {
			return 0;
		}

		return is_int( $position['id'] ) ? $position['id'] : 0;
	}

	/**
	 * The address of "Scan for texts".
	 *
	 * @return string
	 */
	private static function scan_url(): string {
		return wp_nonce_url( Screens::url( Screens::STRINGS, self::list_args() + array( 'action' => 'scan' ) ), self::SCAN_NONCE );
	}

	/**
	 * Which site texts of a language changed against what the page showed.
	 *
	 * @param array<string,mixed> $values Submitted values.
	 * @param array<string,mixed> $was    Values the page showed.
	 * @return array<string,string>
	 */
	private static function changed( array $values, array $was ): array {
		$changes = array();

		foreach ( $values as $key => $value ) {
			if ( is_string( $value ) && (string) ( $was[ $key ] ?? '' ) !== $value ) {
				$changes[ (string) $key ] = $value;
			}
		}

		return $changes;
	}
}
