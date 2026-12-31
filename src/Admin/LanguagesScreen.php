<?php
/**
 * The Languages screen.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Content\Coverage;
use SiteChorus\Content\EditionTerms;
use SiteChorus\Content\LaunchFacts;
use SiteChorus\Content\SiteStatus;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionAddress;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionService;
use SiteChorus\Editions\FallbackChain;
use SiteChorus\Jobs\AutoUpdates;
use SiteChorus\Jobs\TranslateAgainOffers;
use SiteChorus\Markets\Countries;
use SiteChorus\Markets\MarketGaps;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Sources\KeyedSource;
use SiteChorus\Sources\Registry;
use SiteChorus\Sources\TranslationNotes;
use SiteChorus\Sources\WordPressAiSource;
use SiteChorus\Support\ServiceError;
use SiteChorus\Switcher\Flags;
use SiteChorus\Switcher\Languages;

/**
 * SiteChorus → Languages (`ux.md` 5.2): the site's languages in display
 * order with their address, how much is translated and their state; the
 * "Add a language" dialog over the bundled languages table; the edit page
 * with its cards, the region and market details and "Remove this language"
 * with its preview; the go-live and hide confirmations; reordering; and installing
 * WordPress's language files. Dialogs are `view=` pages that the admin
 * script opens in a modal. Server-rendered and works without JavaScript.
 * Changes go through the same editions service as the API and WP-CLI.
 */
final class LanguagesScreen {

	private const NONCE_ACTION = 'sitechorus_languages';
	private const NONCE_FIELD  = 'sitechorus_languages_nonce';

	/**
	 * Fields the add and edit forms submit.
	 */
	private const FIELDS = array( 'language', 'region', 'name', 'native_name', 'tag', 'locale', 'direction', 'flag', 'address_mode', 'prefix', 'domain', 'content_policy', 'update_rule', 'auto_translate_new', 'remove_mode', 'from', 'search', 'market_country', 'market_currency', 'market_units', 'market_remove', 'fallback_edition' );

	/**
	 * What the Currency select posts for the country's usual currency.
	 */
	private const USUAL_CURRENCY = 'usual';

	/**
	 * Error from the last form submission in this request.
	 *
	 * @var ServiceError|null
	 */
	private static ?ServiceError $error = null;

	/**
	 * Submitted form values to show again after an error.
	 *
	 * @var array<string,string>
	 */
	private static array $submitted = array();

	/**
	 * Extra details rows submitted with the form, to show again after an
	 * error.
	 *
	 * @var list<array{key:string,value:string,remove:bool}>
	 */
	private static array $details = array();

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
	 * Handle a submitted form. Checks the nonce and the capability before
	 * reading any input, and calls the editions service.
	 *
	 * @return string|null Address to redirect to after a change, null to render the screen.
	 */
	public static function handle(): ?string {
		self::$error     = null;
		self::$submitted = array();
		self::$details   = array();

		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) ) {
			return null;
		}

		check_admin_referer( self::NONCE_ACTION, self::NONCE_FIELD );

		$action = isset( $_POST['sitechorus_action'] ) ? sanitize_key( wp_unslash( $_POST['sitechorus_action'] ) ) : '';

		// "Not now" on the offer to translate the language again, in its "Translation notes" card: for people who may translate.
		if ( 'dismiss_offer' === $action ) {
			if ( ! current_user_can( Capabilities::TRANSLATE ) ) {
				wp_die( esc_html__( 'You do not have permission to change Needs attention.', 'sitechorus' ), '', array( 'response' => 403 ) );
			}

			$edition = isset( $_POST['edition'] ) ? sanitize_key( wp_unslash( $_POST['edition'] ) ) : '';

			try {
				$answer = ( new TranslateAgainOffers() )->dismiss( Actor::current(), $edition, false );

				return self::url(
					array(
						'view'    => 'edit',
						'edition' => $edition,
						'notice'  => empty( $answer['changed'] ) ? 'nothing_to_dismiss' : 'offer_dismissed',
					)
				);
			} catch ( ServiceError $error ) {
				self::$error = $error;

				return null;
			}
		}//end if

		if ( 'install_files' === $action ) {
			if ( ! SiteStatus::can_install_languages() ) {
				wp_die( esc_html__( 'You do not have permission to install WordPress\'s language files.', 'sitechorus' ), '', array( 'response' => 403 ) );
			}
		} elseif ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to change the languages of this site.', 'sitechorus' ), '', array( 'response' => 403 ) );
		}

		$edition = isset( $_POST['edition'] ) ? sanitize_key( wp_unslash( $_POST['edition'] ) ) : '';
		$fields  = array();

		foreach ( self::FIELDS as $field ) {
			$fields[ $field ] = isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] ) ? sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) : '';
		}

		$order   = isset( $_POST['editions'] ) && is_array( $_POST['editions'] ) ? array_values( array_map( 'sanitize_key', wp_unslash( $_POST['editions'] ) ) ) : array();
		$install = isset( $_POST['install_files'] ) && '1' === $_POST['install_files'];
		$confirm = isset( $_POST['confirm_remove'] ) && '1' === $_POST['confirm_remove'];
		$details = isset( $_POST['market_data'] ) && is_array( $_POST['market_data'] ) ? self::detail_rows( wp_unslash( $_POST['market_data'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- detail_rows() cleans each name and value.

		try {
			return self::perform( $action, $edition, $fields, $order, $install, $confirm, $details );
		} catch ( ServiceError $error ) {
			self::$error     = $error;
			self::$details   = $details;
			self::$submitted = $fields + array(
				'edition' => $edition,
				'action'  => $action,
			);
		}

		return null;
	}

	/**
	 * Carry out a checked request.
	 *
	 * @param string               $action  Action.
	 * @param string               $id      Edition ID.
	 * @param array<string,string> $fields  Sanitized fields.
	 * @param array                $order   New order of edition IDs.
	 * @phpstan-param list<string> $order
	 * @param bool                 $install Whether to install the language files of a new language.
	 * @param bool                 $confirm Whether the removal was confirmed.
	 * @param array                $details Extra details rows of the market.
	 * @phpstan-param list<array{key:string,value:string,remove:bool}> $details
	 * @return string|null Address to redirect to.
	 * @throws ServiceError When the service refuses.
	 */
	private static function perform( string $action, string $id, array $fields, array $order, bool $install, bool $confirm, array $details = array() ): ?string {
		$service  = new EditionService();
		$actor    = Actor::current();
		$overview = 'overview' === $fields['from'];

		switch ( $action ) {
			case 'add':
				$input  = self::new_edition( $fields );
				$result = $service->create( $actor, $input );
				$added  = (string) $result['edition']['id'];
				$notice = 'added';

				if ( $install && 'missing' === SiteStatus::files_state( ( new EditionRegistry() )->get( $added ) ) && SiteStatus::can_install_languages() ) {
					$notice = self::install_files( (string) $input['locale'] ) ? 'added' : 'added_files_failed';
				}

				return Screens::url(
					$overview ? Screens::OVERVIEW : Screens::LANGUAGES,
					array(
						'notice'  => $notice,
						'edition' => $added,
					)
				);

			case 'save':
				$changes = self::changes( $fields, ( new EditionRegistry() )->get( $id ), $details );
				$service->update( $actor, $id, $changes );
				$notice = array_key_exists( 'market', $changes ) && null === $changes['market'] ? 'market_removed' : 'saved';

				return self::url(
					array(
						'notice'  => $notice,
						'edition' => $id,
					)
				);

			case 'launch':
				$service->launch( $actor, $id );
				return Screens::url(
					$overview ? Screens::OVERVIEW : Screens::LANGUAGES,
					array(
						'notice'  => 'launched',
						'edition' => $id,
					)
				);

			case 'hide':
				$service->hide( $actor, $id );
				return self::url(
					array(
						'notice'  => 'hidden',
						'edition' => $id,
					)
				);

			case 'reorder':
				$service->reorder( $actor, $order );
				return self::url( array( 'notice' => 'reordered' ) );

			case 'move_up':
			case 'move_down':
				$service->reorder( $actor, self::moved( $id, 'move_up' === $action ? -1 : 1 ) );
				return self::url(
					array(
						'view'    => 'edit',
						'edition' => $id,
						'notice'  => 'reordered',
					)
				);

			case 'remove':
				return self::remove( $service, $actor, $id, $fields['remove_mode'], $confirm );

			case 'install_files':
				return Screens::url( $overview ? Screens::OVERVIEW : Screens::LANGUAGES, self::install_missing_files( $id ) );
		}//end switch

		return null;
	}

	/**
	 * Remove a language, moving its content to the main language or
	 * deleting it, after the person confirmed.
	 *
	 * @param EditionService $service Editions service.
	 * @param Actor          $actor   Actor.
	 * @param string         $id      Edition ID.
	 * @param string         $mode    `move` or `delete`.
	 * @param bool           $confirm Whether the checkbox was ticked.
	 * @return string Address to redirect to.
	 * @throws ServiceError When the removal is refused.
	 */
	private static function remove( EditionService $service, Actor $actor, string $id, string $mode, bool $confirm ): string {
		$registry = new EditionRegistry();
		$edition  = $registry->get( $id );

		if ( ! $confirm ) {
			$refusal = ServiceError::invalid(
				'sitechorus_removal_not_confirmed',
				/* translators: %s: Language name. */
				sprintf( __( 'Tick the box to confirm that %s disappears from the site.', 'sitechorus' ), $edition->name ),
				array( 'field' => 'confirm_remove' )
			);
			throw $refusal;
		}

		$delete = 'delete' === $mode;
		$report = $service->delete( $actor, $id, $delete ? null : $registry->main()->id, $delete );

		return self::url(
			array(
				'notice'  => $delete ? 'removed_deleted' : 'removed_moved',
				'name'    => $edition->name,
				'moved'   => (string) count( (array) $report['moved'] ),
				'trashed' => (string) count( (array) $report['trashed'] ),
				'terms'   => (string) count( (array) $report['deleted_terms'] ),
			)
		);
	}

	/**
	 * Render the screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( Capabilities::TRANSLATE ) && ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to see the languages of this site.', 'sitechorus' ), '', array( 'response' => 403 ) );
		}

		$registry   = new EditionRegistry();
		$can_manage = current_user_can( Capabilities::MANAGE );
		$view       = Ui::query_arg( 'view' );
		$id         = Ui::query_arg( 'edition' );

		if ( null !== self::$error ) {
			$view = match ( self::$submitted['action'] ?? '' ) {
				'add'      => 'add',
				'launch'   => 'launch',
				'hide'     => 'hide',
				'reorder'  => '',
				default    => 'edit',
			};
			$id = self::$submitted['edition'] ?? '';
		}

		$edition = $registry->find( $id );

		if ( $can_manage && 'add' === $view ) {
			self::render_add( $registry );
			return;
		}

		if ( $can_manage && null !== $edition ) {
			switch ( $view ) {
				case 'edit':
					self::render_edit( $registry, $edition );
					return;
				case 'launch':
					self::render_launch( $edition );
					return;
				case 'hide':
					self::render_hide( $edition );
					return;
			}
		}

		self::render_list( $registry, $can_manage );
	}

	/**
	 * The list of languages.
	 *
	 * @param EditionRegistry $registry   Editions.
	 * @param bool            $can_manage Whether the user may change languages.
	 */
	private static function render_list( EditionRegistry $registry, bool $can_manage ): void {
		$editions = $registry->all();
		$main     = $registry->main();
		$alone    = 1 === count( $editions );
		$hidden   = array_values( array_filter( $editions, static fn ( Edition $edition ): bool => ! $edition->is_live() ) );
		$primary  = $can_manage && ! $alone && array() === $hidden;

		Ui::page_start(
			__( 'Languages', 'sitechorus' ),
			array(
				'action'        => $can_manage ? self::url( array( 'view' => 'add' ) ) : '',
				'action_label'  => __( 'Add a language', 'sitechorus' ),
				'action_dialog' => true,
				'action_class'  => $primary ? 'button-primary' : '',
				'intro'         => __( 'Each language has its own address. New languages stay hidden until you make them live.', 'sitechorus' ),
			)
		);

		self::render_result_notice( $registry );

		if ( null !== self::$error ) {
			Ui::notice( 'error', self::$error->getMessage() );
		}

		if ( ! $alone ) {
			self::render_plain_permalinks();
		}

		$actor    = Actor::current();
		$reader   = $actor->can( Capabilities::TRANSLATE ) ? $actor : Actor::system();
		$coverage = new Coverage( $registry );
		$counts   = array();

		foreach ( $coverage->rows( $reader ) as $row ) {
			$counts[ $row['edition'] ]['total']   = ( $counts[ $row['edition'] ]['total'] ?? 0 ) + $row['total'];
			$counts[ $row['edition'] ]['missing'] = ( $counts[ $row['edition'] ]['missing'] ?? 0 ) + $row['missing'];
			$counts[ $row['edition'] ]['draft']   = ( $counts[ $row['edition'] ]['draft'] ?? 0 ) + $row['draft'];
		}

		$originals = $coverage->originals( $reader )[ $main->id ] ?? array(
			'posts' => 0,
			'terms' => 0,
		);
		$urls      = EditionUrls::current();
		$columns   = array();

		if ( $can_manage ) {
			$columns[] = array(
				'label'  => __( 'Order', 'sitechorus' ),
				'hidden' => true,
			);
		}

		$columns[] = array( 'label' => __( 'Language', 'sitechorus' ) );
		$columns[] = array( 'label' => __( 'Address', 'sitechorus' ) );
		$columns[] = array( 'label' => __( 'Translated', 'sitechorus' ) );
		$columns[] = array( 'label' => __( 'State', 'sitechorus' ) );

		if ( $can_manage ) {
			$columns[] = array(
				'label'  => __( 'Actions', 'sitechorus' ),
				'hidden' => true,
			);
		}

		echo '<section class="sc-card" aria-label="' . esc_attr__( 'Languages', 'sitechorus' ) . '">';
		Ui::table_start( $columns, __( 'Languages', 'sitechorus' ), false, $can_manage && ! $alone ? array( 'data-sitechorus-reorder' => 'editions' ) : array() );

		$first_hidden = $hidden[0]->id ?? '';

		foreach ( $editions as $edition ) {
			$is_main = $edition->id === $main->id;
			$home    = $urls->home( $edition );

			echo '<tr data-edition="' . esc_attr( $edition->id ) . '">';

			if ( $can_manage ) {
				echo '<td class="sc-order">';

				if ( ! $alone ) {
					/* translators: %s: Language name. */
					echo '<span class="sc-handle" data-sitechorus-handle hidden aria-hidden="true" title="' . esc_attr( sprintf( __( 'Drag to reorder %s', 'sitechorus' ), $edition->name ) ) . '">&#8942;&#8942;</span>';
				}

				echo '</td>';
			}

			Ui::cell_start( __( 'Language', 'sitechorus' ) );
			echo '<strong>' . esc_html( $edition->name ) . '</strong>';
			Ui::native_name( $edition );

			if ( $is_main ) {
				echo ' ';
				Ui::main_pill();
			}

			echo '</td>';
			Ui::cell_start( __( 'Address', 'sitechorus' ) );
			Ui::link( $home, Labels::readable_address( $home ), 'link', '', false, true );
			echo '</td>';
			Ui::cell_start( __( 'Translated', 'sitechorus' ) );

			if ( $is_main ) {
				$items = $originals['posts'] + $originals['terms'];
				/* translators: %s: Number of items. */
				echo esc_html( sprintf( _n( '%s item', '%s items', $items, 'sitechorus' ), number_format_i18n( $items ) ) );
			} else {
				// Translated means published; drafts are named on their own.
				$total  = $counts[ $edition->id ]['total'] ?? 0;
				$drafts = $counts[ $edition->id ]['draft'] ?? 0;
				$done   = $total - ( $counts[ $edition->id ]['missing'] ?? 0 ) - $drafts;
				/* translators: 1: Items published in the language, 2: Items. */
				echo esc_html( sprintf( __( '%1$s of %2$s', 'sitechorus' ), number_format_i18n( $done ), number_format_i18n( $total ) ) );
				echo ' <span class="sc-bar" aria-hidden="true"><i style="width:' . esc_attr( (string) ( 0 === $total ? 0 : (int) round( 100 * $done / $total ) ) ) . '%"></i></span>';

				if ( $drafts > 0 ) {
					/* translators: %s: Number of items. */
					echo ' <span class="sc-muted sc-small">' . esc_html( sprintf( _n( '%s draft', '%s drafts', $drafts, 'sitechorus' ), number_format_i18n( $drafts ) ) ) . '</span>';
				}
			}

			echo '</td>';
			Ui::cell_start( __( 'State', 'sitechorus' ) );
			Ui::state_pill( $edition );
			echo '</td>';

			if ( $can_manage ) {
				Ui::cell_start( '', 'sc-actions' );
				Ui::link(
					self::url(
						array(
							'view'    => 'edit',
							'edition' => $edition->id,
						)
					),
					__( 'Edit', 'sitechorus' ),
					'secondary',
					$edition->name
				);

				if ( ! $edition->is_live() ) {
					echo ' ';
					Ui::link(
						self::url(
							array(
								'view'    => 'launch',
								'edition' => $edition->id,
							)
						),
						__( 'Go live', 'sitechorus' ),
						$edition->id === $first_hidden ? 'primary' : 'secondary',
						/* translators: %s: Language name. */
						sprintf( __( 'with %s', 'sitechorus' ), $edition->name ),
						true
					);
				} elseif ( ! $is_main ) {
					echo ' ';
					Ui::link(
						self::url(
							array(
								'view'    => 'hide',
								'edition' => $edition->id,
							)
						),
						__( 'Hide', 'sitechorus' ),
						'secondary',
						$edition->name,
						true
					);
				}//end if

				echo '</td>';
			}//end if

			echo '</tr>';
		}//end foreach

		Ui::table_end();

		if ( $alone ) {
			Ui::empty_state(
				__( 'Only one language so far', 'sitechorus' ),
				__( 'Add a second language to start translating.', 'sitechorus' ),
				$can_manage ? self::url( array( 'view' => 'add' ) ) : '',
				__( 'Add a language', 'sitechorus' ),
				true,
				true
			);
		}

		echo '</section>';

		// After the table, so the screen's primary action and the languages come first.
		if ( ! $alone ) {
			self::render_missing_files( $registry );
		}

		PolylangImportScreen::render_languages_link();

		if ( $can_manage && ! $alone ) {
			// Dragging a row fills this form with the new order and sends it.
			echo '<form method="post" action="' . esc_url( self::url() ) . '" data-sitechorus-reorder-form="editions" hidden>';
			wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
			echo '<input type="hidden" name="sitechorus_action" value="reorder" />';
			echo '</form>';
		}

		Ui::page_end(
			array( 'wp sitechorus editions list', 'wp sitechorus editions create <id> --language=<tag> --locale=<locale> --name=<name> --dry-run', 'wp sitechorus editions launch <id>' ),
			array( 'GET /wp-json/sitechorus/v1/editions', 'POST /wp-json/sitechorus/v1/editions', 'POST /wp-json/sitechorus/v1/editions/reorder' )
		);
	}

	/**
	 * "Add a language" (`ux.md` 5.2.1): one decision, which language. The
	 * address, the language files and the region are visible defaults.
	 *
	 * @param EditionRegistry $registry Editions.
	 */
	private static function render_add( EditionRegistry $registry ): void {
		$editions = $registry->all();
		$search   = null !== self::$error ? ( self::$submitted['search'] ?? '' ) : Ui::query_arg( 'q' );
		$from     = null !== self::$error ? ( self::$submitted['from'] ?? '' ) : Ui::query_arg( 'from' );
		$chosen   = null !== self::$error ? ( self::$submitted['language'] ?? '' ) : Ui::query_arg( 'language' );
		$region   = null !== self::$error ? ( self::$submitted['region'] ?? '' ) : '';
		$errors   = self::field_errors();
		$close    = 'overview' === $from ? Screens::url( Screens::OVERVIEW ) : self::url();
		$all      = LanguageChoices::languages();
		$rows     = LanguageChoices::search( $all, $search );
		$site     = Labels::readable_address( trailingslashit( EditionUrls::current()->site_home() ) );
		$install  = SiteStatus::can_install_languages();
		$present  = array_merge( array( 'en_US' ), get_available_languages() );

		Ui::page_start(
			__( 'Add a language', 'sitechorus' ),
			array(
				'back'       => $close,
				'back_label' => 'overview' === $from ? __( 'Overview', 'sitechorus' ) : __( 'Languages', 'sitechorus' ),
				'intro'      => __( 'Choose the language to add. It stays hidden from visitors until you make it live.', 'sitechorus' ),
			)
		);

		if ( null !== self::$error ) {
			Ui::notice( 'error', self::$error->getMessage() );
		}

		Ui::dialog_start( __( 'Add a language', 'sitechorus' ), 'sitechorus-add-title', $close );
		echo '<div class="sc-dialog-body" data-sitechorus-add-language data-site="' . esc_attr( $site ) . '">';

		// Searching without JavaScript: a filter form that reloads the list.
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="sc-field" role="search" data-sitechorus-filter-form>';
		echo '<input type="hidden" name="page" value="' . esc_attr( Screens::LANGUAGES ) . '" /><input type="hidden" name="view" value="add" />';

		if ( '' !== $from ) {
			echo '<input type="hidden" name="from" value="' . esc_attr( $from ) . '" />';
		}

		echo '<label class="sc-label" for="sitechorus-language-search">' . esc_html__( 'Search languages', 'sitechorus' ) . '</label>';
		echo '<div class="sc-row"><input type="search" id="sitechorus-language-search" name="q" value="' . esc_attr( $search ) . '" aria-controls="sitechorus-language-list" aria-describedby="sitechorus-language-search-help" data-sitechorus-language-search autocomplete="off" />';
		echo '<button type="submit" class="button" data-sitechorus-no-js>' . esc_html__( 'Filter', 'sitechorus' ) . '</button></div>';
		echo '<p class="sc-help" id="sitechorus-language-search-help">' . esc_html__( 'Type the name in English or in the language itself, its tag, or a country.', 'sitechorus' ) . '</p>';
		echo '</form>';

		echo '<form method="post" action="' . esc_url( self::url() ) . '" class="sc-stack" data-sitechorus-add-form>';
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		echo '<input type="hidden" name="sitechorus_action" value="add" /><input type="hidden" name="from" value="' . esc_attr( $from ) . '" /><input type="hidden" name="search" value="' . esc_attr( $search ) . '" />';

		$list_error = $errors['language'] ?? '';
		echo '<fieldset class="sc-langlist" id="sitechorus-language-list"' . ( '' === $list_error ? '' : ' aria-invalid="true" aria-describedby="sitechorus-language-error"' ) . '><legend class="screen-reader-text">' . esc_html__( 'Languages', 'sitechorus' ) . '</legend>';

		$common = array();

		foreach ( LanguageChoices::COMMON as $tag ) {
			if ( isset( $rows[ $tag ] ) ) {
				$common[ $tag ] = $rows[ $tag ];
			}
		}

		if ( array() !== $common ) {
			echo '<div class="sc-group" aria-hidden="true">' . esc_html__( 'Common', 'sitechorus' ) . '</div>';

			foreach ( $common as $row ) {
				self::render_language_choice( $row, $editions, $chosen, $present );
			}
		}

		$others = array_diff_key( $rows, $common );

		if ( array() !== $others ) {
			echo '<div class="sc-group" aria-hidden="true">' . esc_html__( 'All languages', 'sitechorus' ) . '</div>';

			foreach ( $others as $row ) {
				self::render_language_choice( $row, $editions, $chosen, $present );
			}
		}

		if ( array() === $rows ) {
			echo '<p class="sc-help" style="padding:12px">' . esc_html__( 'No language matches. Try the English name or the tag, such as "pt-BR".', 'sitechorus' ) . '</p>';
		}

		echo '<p class="sc-help" data-sitechorus-no-match hidden style="padding:12px">' . esc_html__( 'No language matches. Try the English name or the tag, such as "pt-BR".', 'sitechorus' ) . '</p>';
		echo '</fieldset>';
		Ui::field_messages( 'sitechorus-language', '', $list_error );

		$chosen_row = '' === $chosen ? null : LanguageChoices::chosen( $chosen, $region );
		$needed     = null === $chosen_row ? '' : LanguageChoices::region_needed( $chosen_row, $editions );

		if ( null === $chosen_row ) {
			$summary = __( 'Choose a language. Its address is below; you can change it before adding.', 'sitechorus' );
		} else {
			$summary = '' === $needed ? Labels::new_address_summary( $chosen_row['name'], $site . self::prefix_value( $chosen_row['tag'] ) . '/' ) : $needed;
		}

		echo '<div class="sc-summary" aria-live="polite" data-sitechorus-summary>' . esc_html( $summary ) . '</div>';

		// Without JavaScript the address choice is always open.
		echo '<details class="sc-more" data-sitechorus-address open><summary>' . esc_html__( 'Change address', 'sitechorus' ) . '</summary><div class="sc-more-body sc-stack">';
		self::render_address_choices(
			array(
				'address_mode' => self::$submitted['address_mode'] ?? EditionAddress::PREFIX,
				'prefix'       => self::$submitted['prefix'] ?? '',
				'domain'       => self::$submitted['domain'] ?? '',
			),
			false,
			$errors,
			__( 'Leave it empty to use the language tag, such as "en" or "en-gb".', 'sitechorus' )
		);
		echo '</div></details>';

		if ( $install ) {
			echo '<label class="sc-check-row" data-sitechorus-install><input type="checkbox" name="install_files" value="1" checked />';
			echo '<span><span data-sitechorus-install-label>' . esc_html__( 'Install WordPress\'s language files for the new language', 'sitechorus' ) . '</span>';
			echo '<span class="sc-help" style="display:block">' . esc_html__( 'So WordPress, your theme and plugins show their own texts in the new language. Only when they are not installed yet.', 'sitechorus' ) . '</span></span></label>';
		}

		$region_error = $errors['region'] ?? '';
		echo '<details class="sc-more" data-sitechorus-region' . ( '' === $region_error . $region . $needed ? '' : ' open' ) . '><summary>' . esc_html__( 'Add a region or market', 'sitechorus' ) . '</summary><div class="sc-more-body sc-field">';
		self::render_region_select( '', $region, $editions, $region_error );
		echo '<p class="sc-help">' . esc_html__( 'Only for sites that differ by country. You can add market details after adding the language.', 'sitechorus' ) . '</p>';
		echo '</div></details>';

		echo '<div class="sc-dialog-foot"><span class="sc-grow">' . esc_html__( 'Nothing changes for visitors until you go live.', 'sitechorus' ) . '</span>';
		echo '<a class="button" href="' . esc_url( $close ) . '" data-sitechorus-dialog-close>' . esc_html__( 'Cancel', 'sitechorus' ) . '</a>';
		$label = null === $chosen_row || '' !== $needed ? __( 'Add the language', 'sitechorus' ) : sprintf( /* translators: %s: Language name. */ __( 'Add %s', 'sitechorus' ), $chosen_row['name'] );
		echo '<button type="submit" class="button button-primary" data-sitechorus-add-button>' . esc_html( $label ) . '</button></div>';

		echo '</form></div>';
		Ui::dialog_end();

		Ui::page_end(
			array( 'wp sitechorus editions create <id> --language=<tag> --locale=<locale> --name=<name> --dry-run' ),
			array( 'POST /wp-json/sitechorus/v1/editions' )
		);
	}

	/**
	 * One language of the add dialog's list, as a radio. A language the site
	 * has can be chosen again while one of its regions is free; the form then
	 * asks for the region.
	 *
	 * @param array{tag:string,name:string,native_name:string,direction:string,locale:string,flag:string} $row      Table row.
	 * @param array                                                                                       $editions The site's editions.
	 * @phpstan-param list<Edition> $editions
	 * @param string                                                                                      $chosen   Tag chosen before.
	 * @param string[]                                                                                    $present  Locales whose WordPress language files are on the site.
	 */
	private static function render_language_choice( array $row, array $editions, string $chosen, array $present ): void {
		$added   = LanguageChoices::is_added( $row, $editions );
		$off     = $added && array() === LanguageChoices::free_regions( $row['tag'], $editions );
		$id      = 'sitechorus-language-' . sanitize_html_class( strtolower( $row['tag'] ) );
		$regions = array();

		foreach ( LanguageChoices::regions( $row['tag'] ) as $tag => $region ) {
			$regions[] = $tag;
		}

		echo '<label for="' . esc_attr( $id ) . '"' . ( $added ? ' class="sc-off"' : '' ) . ' data-search="' . esc_attr( LanguageChoices::search_text( $row ) ) . '" data-search-regions="' . esc_attr( LanguageChoices::region_text( $row ) ) . '">';
		echo '<input type="radio" id="' . esc_attr( $id ) . '" name="language" value="' . esc_attr( $row['tag'] ) . '"' . checked( $chosen, $row['tag'], false ) . disabled( $off, true, false ) . ( $added ? ' data-added' : '' );
		echo ' data-name="' . esc_attr( $row['name'] ) . '" data-locale="' . esc_attr( $row['locale'] ) . '" data-prefix="' . esc_attr( LanguageChoices::edition_id( $row['tag'] ) ) . '" data-files="' . esc_attr( in_array( $row['locale'], $present, true ) ? 'installed' : 'missing' ) . '" data-regions="' . esc_attr( implode( ' ', $regions ) ) . '" />';
		echo '<span><span lang="' . esc_attr( $row['tag'] ) . '" dir="' . esc_attr( $row['direction'] ) . '">' . esc_html( $row['native_name'] ) . '</span>';

		if ( $row['native_name'] !== $row['name'] ) {
			echo ' <span class="sc-muted">' . esc_html( $row['name'] ) . '</span>';
		}

		if ( $added ) {
			echo ' <span class="sc-muted">(' . esc_html( $off ? __( 'Already added', 'sitechorus' ) : __( 'Already added. Choose it to add a region.', 'sitechorus' ) ) . ')</span>';
		}

		echo '</span><span class="sc-tag">' . esc_html( $row['tag'] ) . '</span></label>';
	}

	/**
	 * The region select: the regional variants of a language from the
	 * languages table. Without a language (the add dialog without
	 * JavaScript) it lists every language's regions in groups.
	 *
	 * @param string $language Tag of the language; empty for every language.
	 * @param string $selected Tag of the selected region.
	 * @param array  $editions The site's editions, whose regions cannot be chosen again; only for every language.
	 * @phpstan-param list<Edition> $editions
	 * @param string $error    What is wrong with the choice; empty for nothing.
	 */
	private static function render_region_select( string $language, string $selected, array $editions = array(), string $error = '' ): void {
		echo '<label class="sc-label" for="sitechorus-region">' . esc_html__( 'Which region?', 'sitechorus' ) . '</label>';
		echo '<select id="sitechorus-region" name="region" data-sitechorus-region-select' . ( '' === $error ? '' : ' aria-invalid="true" aria-describedby="sitechorus-region-error"' ) . '>';

		if ( '' !== $language ) {
			$row = Languages::all()[ $language ] ?? null;
			/* translators: %s: Language name. */
			echo '<option value="">' . esc_html( sprintf( __( 'None (plain %s)', 'sitechorus' ), null === $row ? $language : $row['name'] ) ) . '</option>';

			foreach ( LanguageChoices::regions( $language ) as $tag => $region ) {
				echo '<option value="' . esc_attr( $tag ) . '"' . selected( $selected, $tag, false ) . ' data-name="' . esc_attr( $region['name'] ) . '" data-native-name="' . esc_attr( $region['native_name'] ) . '" data-locale="' . esc_attr( $region['locale'] ) . '">' . esc_html( LanguageChoices::region_name( $region ) ) . '</option>';
			}

			echo '</select>';
			return;
		}

		echo '<option value="">' . esc_html__( 'None (the plain language)', 'sitechorus' ) . '</option>';

		foreach ( LanguageChoices::languages() as $tag => $row ) {
			$regions = LanguageChoices::regions( $tag );

			if ( array() === $regions ) {
				continue;
			}

			echo '<optgroup label="' . esc_attr( $row['name'] ) . '" data-language="' . esc_attr( $tag ) . '">';

			foreach ( $regions as $region_tag => $region ) {
				$added = LanguageChoices::is_added( $region, $editions );
				/* translators: %s: Region, such as "Austria". */
				$name = $added ? sprintf( __( '%s (already added)', 'sitechorus' ), LanguageChoices::region_name( $region ) ) : LanguageChoices::region_name( $region );

				echo '<option value="' . esc_attr( $region_tag ) . '"' . selected( $selected, $region_tag, false ) . disabled( $added, true, false ) . ' data-name="' . esc_attr( $region['name'] ) . '" data-locale="' . esc_attr( $region['locale'] ) . '" data-prefix="' . esc_attr( LanguageChoices::edition_id( $region_tag ) ) . '" data-search="' . esc_attr( LanguageChoices::search_text( $region ) ) . '">' . esc_html( $name ) . '</option>';
			}

			echo '</optgroup>';
		}

		echo '</select>';
		Ui::field_messages( 'sitechorus-region', '', $error );
	}

	/**
	 * The address choice cards with their fields.
	 *
	 * @param array<string,string> $values  `address_mode`, `prefix` and `domain`.
	 * @param bool                 $is_main Whether this is the main language, which may use the site address.
	 * @param array<string,string> $errors  Errors by field.
	 * @param string               $help    Help under the prefix field.
	 */
	private static function render_address_choices( array $values, bool $is_main, array $errors, string $help ): void {
		$choices = array();

		if ( $is_main ) {
			$choices[] = array(
				'value' => EditionAddress::ROOT,
				'title' => Labels::address_mode( EditionAddress::ROOT ),
				'help'  => __( 'The site\'s own address, without a prefix.', 'sitechorus' ),
			);
		}

		$choices[] = array(
			'value' => EditionAddress::PREFIX,
			'title' => Labels::address_mode( EditionAddress::PREFIX ),
			/* translators: %s: An address prefix, such as "/de/". */
			'help'  => sprintf( __( 'Such as %s after the site address.', 'sitechorus' ), Labels::example_prefix() ),
		);
		$choices[] = array(
			'value' => EditionAddress::DOMAIN,
			'title' => Labels::address_mode( EditionAddress::DOMAIN ),
			'help'  => __( 'Point the domain at this WordPress first.', 'sitechorus' ),
		);

		echo '<div class="sc-address">';
		Ui::choice_cards( 'address_mode', __( 'Address', 'sitechorus' ), $choices, $values['address_mode'] );

		// Only the field of the chosen mode shows (a style rule, so also without JavaScript); the other one is ignored on save.
		echo '<div class="sc-field-row">';
		echo '<div class="sc-field" data-sitechorus-address-field="prefix"><label class="sc-label" for="sitechorus-prefix">' . esc_html__( 'Prefix', 'sitechorus' ) . '</label>';
		echo '<span class="sc-prefix"><code>/</code><input type="text" id="sitechorus-prefix" name="prefix" value="' . esc_attr( $values['prefix'] ) . '" data-sitechorus-prefix' . ( isset( $errors['prefix'] ) ? ' aria-invalid="true"' : '' ) . ' aria-describedby="sitechorus-prefix-help' . ( isset( $errors['prefix'] ) ? ' sitechorus-prefix-error' : '' ) . ' sitechorus-prefix-preview" /><code>/</code></span>';
		Ui::field_messages( 'sitechorus-prefix', $help, $errors['prefix'] ?? '' );
		echo '<p class="sc-error" id="sitechorus-prefix-preview" aria-live="polite" data-sitechorus-prefix-preview></p></div>';
		echo '<div data-sitechorus-address-field="domain">';
		Ui::field( 'domain', __( 'Domain', 'sitechorus' ), $values['domain'], '', $errors['domain'] ?? '', array( 'placeholder' => 'example.co.uk' ) );
		echo '</div></div>';
		echo '<p class="sc-help">' . esc_html__( 'Changing the address redirects old links for you.', 'sitechorus' ) . '</p></div>';
	}

	/**
	 * "Edit a language" (`ux.md` 5.2.2).
	 *
	 * @param EditionRegistry $registry Editions.
	 * @param Edition         $edition  Language.
	 */
	private static function render_edit( EditionRegistry $registry, Edition $edition ): void {
		$is_main = $edition->id === $registry->main()->id;
		$values  = self::form_values( $edition );
		$errors  = self::field_errors();
		$form_id = 'sitechorus-edit-form';

		Ui::page_start(
			$edition->name,
			array(
				'back'       => self::url(),
				'back_label' => __( 'Languages', 'sitechorus' ),
				'pill'       => $edition,
				'submit'     => array(
					'form'  => $form_id,
					'label' => __( 'Save', 'sitechorus' ),
				),
				/* translators: %s: Language name. */
				'intro'      => sprintf( __( 'How %s is named and where it lives.', 'sitechorus' ), $edition->name ),
			)
		);

		self::render_result_notice( $registry );

		if ( null !== self::$error ) {
			Ui::notice( 'error', self::$error->getMessage() );
		}

		// The form and the cards after it keep the same space between cards.
		echo '<div class="sc-stack sc-edit-language">';
		echo '<form method="post" action="' . esc_url( self::url() ) . '" id="' . esc_attr( $form_id ) . '" class="sc-stack">';
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		echo '<input type="hidden" name="sitechorus_action" value="save" /><input type="hidden" name="edition" value="' . esc_attr( $edition->id ) . '" />';

		Ui::padded_card_start( __( 'Name', 'sitechorus' ), 'sitechorus-name-title' );
		echo '<div class="sc-field-row">';
		Ui::field( 'name', __( 'Name', 'sitechorus' ), $values['name'], __( 'How the language is called in your admin.', 'sitechorus' ), $errors['name'] ?? '', array( 'required' => 'required' ) );
		/* translators: %s: Language name. */
		Ui::field(
			'native_name',
			/* translators: %s: Language name. */
			sprintf( __( 'Name in %s itself', 'sitechorus' ), $edition->name ),
			$values['native_name'],
			__( 'Shown to visitors.', 'sitechorus' ),
			$errors['native_name'] ?? '',
			array(
				'lang' => $edition->language,
				'dir'  => $edition->direction,
			)
		);
		Ui::select( 'flag', __( 'Flag', 'sitechorus' ), self::flag_options(), $values['flag'], __( 'Flags are optional. Many sites show names only.', 'sitechorus' ), $errors['flag'] ?? '' );
		echo '</div>';
		Ui::disclosure_start( 'language-technical', __( 'Technical details', 'sitechorus' ), isset( $errors['tag'] ) || isset( $errors['locale'] ) );
		echo '<div class="sc-field-row">';
		Ui::field( 'tag', __( 'Language tag', 'sitechorus' ), $values['tag'], __( 'Tells browsers and search engines the language, such as de or de-AT.', 'sitechorus' ), $errors['tag'] ?? '', array( 'required' => 'required' ) );
		Ui::field( 'locale', __( 'WordPress language files', 'sitechorus' ), $values['locale'], __( 'Which of WordPress\'s translation files to load, such as de_DE.', 'sitechorus' ), $errors['locale'] ?? '', array( 'required' => 'required' ) );
		Ui::select( 'direction', __( 'Writing direction', 'sitechorus' ), array_combine( Edition::DIRECTIONS, array_map( array( Labels::class, 'direction' ), Edition::DIRECTIONS ) ), $values['direction'] );
		echo '</div>';
		Ui::disclosure_end();
		Ui::card_end();

		Ui::padded_card_start( __( 'Address', 'sitechorus' ), 'sitechorus-address-title' );
		self::render_address_choices( $values, $is_main, $errors, __( 'Lowercase letters, digits and hyphens.', 'sitechorus' ) );
		Ui::card_end();

		if ( ! $is_main ) {
			self::render_policy_card( $registry, $edition, $values['content_policy'], $errors['content_policy'] ?? '' );
		}

		// The card chooses what an update does; automatic updates are switched on per source in Translation sources, which its first line says.
		Ui::padded_card_start( __( 'When a translation is updated', 'sitechorus' ), 'sitechorus-updates-title' );
		self::render_auto_update_line( $edition );
		echo '<p class="sc-help">' . esc_html__( 'What happens when an original changes and a translation source updates the translation, in a run you start or in an automatic update.', 'sitechorus' ) . '</p>';
		Ui::choice_cards(
			'update_rule',
			__( 'When a translation is updated', 'sitechorus' ),
			array(
				array(
					'value' => Edition::UPDATE_PUBLISH,
					'title' => Labels::update_rule( Edition::UPDATE_PUBLISH ),
					'help'  => Labels::update_rule_text( Edition::UPDATE_PUBLISH ),
				),
				array(
					'value' => Edition::UPDATE_DRAFT,
					'title' => Labels::update_rule( Edition::UPDATE_DRAFT ),
					'help'  => Labels::update_rule_text( Edition::UPDATE_DRAFT ),
				),
				array(
					'value' => Edition::UPDATE_FLAG_ONLY,
					'title' => Labels::update_rule( Edition::UPDATE_FLAG_ONLY ),
					'help'  => Labels::update_rule_text( Edition::UPDATE_FLAG_ONLY ),
				),
			),
			$values['update_rule'],
			true
		);
		Ui::card_end();

		if ( ! $is_main ) {
			self::render_new_posts_card( $registry, $edition, $values['auto_translate_new'], $errors['auto_translate_new'] ?? '' );
		}

		self::render_market_card( $registry, $edition, $values, $errors, $is_main );

		// The Save is in the header (`form` attribute), so pressing Enter in a field saves too.
		// Without JavaScript, under 783 px the header's Save gives way to this one, which stays at the bottom of the screen.
		echo '<div class="sc-sticky-bar sc-edit-save"><span class="sc-grow sc-muted sc-small">' . esc_html( sprintf( /* translators: %s: Language name. */ __( 'Saves your changes to %s.', 'sitechorus' ), $edition->name ) ) . '</span>';
		echo '<button type="submit" class="button button-primary">' . esc_html__( 'Save', 'sitechorus' ) . '</button></div>';
		echo '</form>';

		if ( ! $is_main ) {
			self::render_notes_card( $edition );
		}

		self::render_order_card( $registry, $edition );
		self::render_remove_card( $registry, $edition, $is_main, $errors );

		// With JavaScript, at every width, a changed field brings up this bar instead of the header's Save. As the
		// last part of the page it stays at the bottom of the screen below the cards after the form too. After a
		// refused save the fields hold changes that are not saved yet, so the bar shows from the start.
		$refused = null !== self::$error && 'save' === ( self::$submitted['action'] ?? '' );
		echo '<div class="sc-sticky-bar sc-unsaved-bar" data-sitechorus-unsaved="' . esc_attr( $form_id ) . '"' . ( $refused ? ' data-sitechorus-unsaved-start' : '' ) . ' hidden><span class="sc-grow"><strong>' . esc_html__( 'Unsaved changes', 'sitechorus' ) . '</strong></span>';
		echo '<button type="submit" form="' . esc_attr( $form_id ) . '" class="button button-primary">' . esc_html__( 'Save', 'sitechorus' ) . '</button></div>';
		echo '</div>';

		$commands = array( 'wp sitechorus editions update ' . $edition->id . ' --name=<name> --dry-run' );

		if ( ! $is_main ) {
			$commands[] = 'wp sitechorus editions update ' . $edition->id . ' --auto-translate-new=<source|off> --user=<user>';
		}

		$commands[] = 'wp sitechorus editions update ' . $edition->id . ' --market=<json>';

		Ui::page_end(
			array_merge( $commands, array( 'wp sitechorus editions delete ' . $edition->id . ' --reassign-to=' . $registry->main()->id ) ),
			array( 'PATCH /wp-json/sitechorus/v1/editions/' . $edition->id, 'PUT /wp-json/sitechorus/v1/editions/' . $edition->id . '/market', 'DELETE /wp-json/sitechorus/v1/editions/' . $edition->id . '?reassign_to=' . $registry->main()->id, 'POST /wp-json/sitechorus/v1/editions/reorder' )
		);
	}

	/**
	 * "When a page is not translated" (`ux.md` 5.2.2), for every language
	 * except the main one. Each help names the language that stands in:
	 * the first other language the language falls back to. "Show the
	 * original as a market page" is offered once the language has market
	 * details, with the link to the kinds of pages it shows (Settings →
	 * Content), or the sentence that it shows none yet because no language
	 * it falls back to shares its language. A refused choice is red under
	 * the card's title.
	 *
	 * @param EditionRegistry $registry Editions.
	 * @param Edition         $edition  Language, not the main one.
	 * @param string          $chosen   Policy to show as chosen.
	 * @param string          $error    The refusal's sentence.
	 */
	private static function render_policy_card( EditionRegistry $registry, Edition $edition, string $chosen, string $error ): void {
		$document = $registry->document();
		$stand_in = FallbackChain::stand_in( $edition, 'fallback', $document )->name ?? $registry->main()->name;

		Ui::padded_card_start( __( 'When a page is not translated', 'sitechorus' ), 'sitechorus-policy-title' );

		if ( '' !== $error ) {
			echo '<p class="sc-error" id="sitechorus-content-policy-error">' . esc_html( $error ) . '</p>';
		}

		$policies = array(
			array(
				'value' => 'hide',
				'title' => Labels::content_policy( 'hide' ),
				/* translators: %s: Language name. */
				'help'  => sprintf( __( 'Visitors on %1$s pages only see %1$s content.', 'sitechorus' ), $edition->name ),
			),
			array(
				'value' => 'fallback',
				'title' => Labels::content_policy( 'fallback' ),
				/* translators: %s: Name of the language that stands in, such as "English". */
				'help'  => sprintf( __( 'Lists and archives fill up with %s originals. Search engines are told not to index them.', 'sitechorus' ), $stand_in ),
			),
		);

		if ( null !== $edition->market ) {
			$market = array(
				'value' => 'market_pages',
				'title' => Labels::content_policy( 'market_pages' ),
				'help'  => Labels::policy_text( $edition, $document, 'market_pages' ),
			);

			if ( null !== FallbackChain::stand_in( $edition, 'market_pages', $document ) ) {
				$market['link'] = array(
					'url'   => NotInMarket::card(),
					'label' => __( 'Choose them in Settings → Content', 'sitechorus' ),
				);
			}

			$policies[] = $market;
		}

		Ui::choice_cards( 'content_policy', __( 'When a page is not translated', 'sitechorus' ), $policies, $chosen, true );
		Ui::card_end();
	}

	/**
	 * The region and market card (`ux.md` 5.2.2), on every language's page:
	 * the disclosure "Add a region or market", which names the card, with
	 * the region select where the languages table has regions for the
	 * language, the "Market" group, "Falls back to" (every language except
	 * the main one) and, while the
	 * language has market details, "Remove market details". The disclosure
	 * is not remembered per person: it opens by itself when the language has
	 * a region, market details or another fallback than the main language,
	 * or when a refused field is inside. A refused removal is red above the
	 * disclosure.
	 *
	 * @param EditionRegistry      $registry Editions.
	 * @param Edition              $edition  Language.
	 * @param array<string,string> $values   Form values.
	 * @param array<string,string> $errors   The refusal's sentences by form field.
	 * @param bool                 $is_main  Whether it is the main language.
	 */
	private static function render_market_card( EditionRegistry $registry, Edition $edition, array $values, array $errors, bool $is_main ): void {
		$base    = LanguageChoices::base( $values['tag'] );
		$inside  = array_intersect_key( $errors, array_flip( array( 'market', 'market_country', 'market_currency', 'market_units', 'market_data', 'fallback_edition' ) ) );
		$falls   = ! $is_main && $registry->main()->id !== $values['fallback_edition'];
		$open    = $base !== $values['tag'] || '' !== $values['market_country'] || $falls || array() !== $inside;
		$regions = LanguageChoices::regions( $base );

		// The disclosure names the card, so it has no title of its own.
		Ui::disclosure_card_start( 'sitechorus-region-title' );

		if ( isset( $errors['market'] ) ) {
			echo '<p class="sc-error" id="sitechorus-market-error">' . esc_html( $errors['market'] ) . '</p>';
		}

		// Not remembered per person, unlike other disclosures: a language with market details always shows them.
		echo '<details class="sc-more" id="sitechorus-language-region"' . ( $open ? ' open' : '' ) . '><summary id="sitechorus-region-title">' . esc_html__( 'Add a region or market', 'sitechorus' ) . '</summary><div class="sc-more-body sc-stack">';

		if ( array() !== $regions ) {
			echo '<div class="sc-field">';
			self::render_region_select( $base, $base !== $values['tag'] ? $values['tag'] : '' );
			echo '<p class="sc-help">' . esc_html__( 'Only for sites that differ by country. Choosing a region sets the language tag and WordPress\'s language files; the name stays as you wrote it.', 'sitechorus' ) . '</p></div>';
		}

		self::render_market_group( $edition, $values, $errors, MarketGaps::borrowed( $edition, $registry->document() ) );

		if ( ! $is_main ) {
			echo '<div class="sc-field-row">';
			Ui::select( 'fallback_edition', __( 'Falls back to', 'sitechorus' ), self::fallback_options( $registry, $edition ), $values['fallback_edition'], __( 'Market pages, missing market details and, under "Show the original", lists come from this language first, then from the main language.', 'sitechorus' ), $errors['fallback_edition'] ?? '' );
			echo '</div>';
		}

		if ( null !== $edition->market ) {
			echo '<div><button type="submit" class="button" name="market_remove" value="1">' . esc_html__( 'Remove market details', 'sitechorus' ) . '</button></div>';
		}

		echo '</div></details>';
		Ui::card_end();
	}

	/**
	 * The "Market" group: Country, Currency, Units and Extra details.
	 * Market details exist exactly when a country is chosen. The language's
	 * region is offered right after "None", not chosen, so a save of
	 * something else never adds market details. What the language borrows
	 * along its fallback chain is said under the field where it is edited:
	 * the currency under Currency while its own is "None", the details of
	 * each lending language under Extra details. A value of its own, even
	 * the same one, replaces the borrowed one.
	 *
	 * @param Edition              $edition  Language.
	 * @param array<string,string> $values   Form values.
	 * @param array<string,string> $errors   The refusal's sentences by form field.
	 * @param array                $borrowed What it borrows (`MarketGaps::borrowed()`).
	 * @phpstan-param array{currency:string,details:list<string>} $borrowed
	 */
	private static function render_market_group( Edition $edition, array $values, array $errors, array $borrowed ): void {
		$country = $values['market_country'];
		$region  = Countries::region_of( $values['tag'] );
		$region  = null !== $region && Countries::is_country( $region ) ? $region : null;
		$help    = '';

		if ( '' === $country ) {
			$help = __( 'Choosing a country adds market details.', 'sitechorus' );
		} elseif ( null !== $region && $region !== $country ) {
			/* translators: %s: Country name, such as "Austria". */
			$help = sprintf( __( 'This differs from the language\'s region, %s.', 'sitechorus' ), Countries::country_name( $region ) );
		}

		echo '<fieldset class="sc-settings-group sc-market" aria-describedby="sitechorus-market-help"><legend><h3 id="sitechorus-market-title">' . esc_html__( 'Market', 'sitechorus' ) . '</h3></legend>';
		echo '<p class="sc-help" id="sitechorus-market-help">' . esc_html__( 'Only for sites that sell into several countries. Themes and plugins read these details through SiteChorus.', 'sitechorus' ) . '</p>';
		echo '<div class="sc-field-row">';
		self::render_country_select( $country, $region, $help, $errors['market_country'] ?? '' );
		Ui::select( 'market_currency', __( 'Currency', 'sitechorus' ), self::currency_options( $values['market_currency'] ), $values['market_currency'], '' === $values['market_currency'] ? $borrowed['currency'] : '', $errors['market_currency'] ?? '' );
		Ui::select(
			'market_units',
			__( 'Units', 'sitechorus' ),
			array(
				'metric'   => __( 'Metric', 'sitechorus' ),
				'imperial' => __( 'Imperial', 'sitechorus' ),
			),
			$values['market_units'],
			'',
			$errors['market_units'] ?? ''
		);
		echo '</div>';
		self::render_details( $edition, $errors['market_data'] ?? '', $borrowed['details'] );
		echo '</fieldset>';
	}

	/**
	 * The Country select: "None", the language's region, then every country
	 * by its name in the admin's language. A stored country the table does
	 * not know stays chosen under its own name, so a save keeps it.
	 *
	 * @param string      $country Chosen country code, empty for none.
	 * @param string|null $region  The language's region, when the table has it.
	 * @param string      $help    Help under the select.
	 * @param string      $error   The refusal's sentence.
	 */
	private static function render_country_select( string $country, ?string $region, string $help, string $error ): void {
		$id      = 'sitechorus-market-country';
		$choices = Countries::choices();

		if ( '' !== $country && ! isset( $choices[ $country ] ) ) {
			$choices = array( $country => Countries::country_name( $country ) ) + $choices;
		}

		echo '<div class="sc-field"><label class="sc-label" for="' . esc_attr( $id ) . '">' . esc_html__( 'Country', 'sitechorus' ) . '</label>';
		echo '<select id="' . esc_attr( $id ) . '" name="market_country"';
		SettingsForm::described( $id, $help, $error );
		echo '><option value=""' . selected( $country, '', false ) . '>' . esc_html__( 'None', 'sitechorus' ) . '</option>';

		if ( null !== $region ) {
			/* translators: %s: Country name, such as "Austria". */
			echo '<option value="' . esc_attr( $region ) . '"' . selected( $country, $region, false ) . '>' . esc_html( sprintf( __( '%s (the language\'s region)', 'sitechorus' ), $choices[ $region ] ?? $region ) ) . '</option>';
		}

		foreach ( $choices as $code => $name ) {
			if ( $code !== $region ) {
				echo '<option value="' . esc_attr( $code ) . '"' . selected( $country, $code, false ) . '>' . esc_html( $name ) . '</option>';
			}
		}

		echo '</select>';
		Ui::field_messages( $id, $help, $error );
		echo '</div>';
	}

	/**
	 * The Currency select's options: the country's usual currency, none,
	 * then every currency by code and name. A stored currency the table
	 * does not know stays under its code, so a save keeps it.
	 *
	 * @param string $chosen Chosen value.
	 * @return array<string,string>
	 */
	private static function currency_options( string $chosen ): array {
		$options = array(
			self::USUAL_CURRENCY => __( 'The country\'s usual currency', 'sitechorus' ),
			''                   => __( 'None', 'sitechorus' ),
		);

		foreach ( array_keys( Countries::currencies() ) as $code ) {
			/* translators: 1: Currency code, such as "EUR", 2: Currency name, such as "Euro". */
			$options[ $code ] = sprintf( __( '%1$s · %2$s', 'sitechorus' ), $code, Countries::currency_name( $code ) );
		}

		if ( ! isset( $options[ $chosen ] ) ) {
			$options[ $chosen ] = $chosen;
		}

		return $options;
	}

	/**
	 * "Falls back to": every other language, the main one by default.
	 *
	 * @param EditionRegistry $registry Editions.
	 * @param Edition         $edition  Language.
	 * @return array<string,string>
	 */
	private static function fallback_options( EditionRegistry $registry, Edition $edition ): array {
		$main    = $registry->main()->id;
		$options = array();

		foreach ( $registry->all() as $other ) {
			if ( $other->id === $edition->id ) {
				continue;
			}

			if ( $other->id === $main ) {
				/* translators: %s: Name of the main language. */
				$options[ $other->id ] = sprintf( __( '%s (main language)', 'sitechorus' ), $other->name );
			} elseif ( $other->is_live() ) {
				$options[ $other->id ] = $other->name;
			} else {
				/* translators: %s: Language name. */
				$options[ $other->id ] = sprintf( __( '%s (hidden)', 'sitechorus' ), $other->name );
			}
		}

		return $options;
	}

	/**
	 * "Extra details": a row per detail with its name, its value as text
	 * and "Remove", then an empty row, so the table works without
	 * JavaScript; with it, "Add a detail" adds more rows. Under the help,
	 * one muted line per language it borrows details from.
	 *
	 * @param Edition  $edition  Language.
	 * @param string   $error    The refusal's sentence.
	 * @param string[] $borrowed What it borrows, a line per lending language.
	 * @phpstan-param list<string> $borrowed
	 */
	private static function render_details( Edition $edition, string $error, array $borrowed ): void {
		$rows = array();

		if ( null !== self::$error && 'save' === ( self::$submitted['action'] ?? '' ) ) {
			$rows = array_values( array_filter( self::$details, static fn ( array $row ): bool => '' !== $row['key'] || '' !== $row['value'] || $row['remove'] ) );
		} else {
			foreach ( $edition->market['data'] ?? array() as $key => $value ) {
				$rows[] = array(
					'key'    => (string) $key,
					'value'  => self::detail_text( $value ),
					'remove' => false,
				);
			}
		}

		$help = __( 'For affiliate tags, phone numbers or shop keys. Names use lowercase letters, digits and underscores, such as partner_tag.', 'sitechorus' );

		echo '<div class="sc-field sc-market-details"><p class="sc-label" id="sitechorus-market-data-title">' . esc_html__( 'Extra details', 'sitechorus' ) . '</p>';
		Ui::table_start(
			array(
				array( 'label' => __( 'Name', 'sitechorus' ) ),
				array( 'label' => __( 'Value', 'sitechorus' ) ),
				array( 'label' => __( 'Remove', 'sitechorus' ) ),
			),
			__( 'Extra details', 'sitechorus' ),
			false,
			array(
				'id'                       => 'sitechorus-market-data-rows',
				'data-sitechorus-next-row' => (string) ( count( $rows ) + 1 ),
			)
		);

		foreach ( $rows as $index => $row ) {
			self::detail_row( (string) $index, $row, $error );
		}

		self::detail_row( (string) count( $rows ), null, $error );
		Ui::table_end();

		echo '<template id="sitechorus-market-data-template">';
		self::detail_row( 'ROWINDEX', null, '' );
		echo '</template>';

		// Shown by the admin script; without it the table always ends with an empty row.
		echo '<div><button type="button" class="button" data-sitechorus-add-row="sitechorus-market-data-template" data-sitechorus-rows-target="sitechorus-market-data-rows" hidden>' . esc_html__( 'Add a detail', 'sitechorus' ) . '</button></div>';
		Ui::field_messages( 'sitechorus-market-data', $help, $error );

		foreach ( $borrowed as $line ) {
			echo '<p class="sc-help sc-market-borrowed">' . esc_html( $line ) . '</p>';
		}

		echo '</div>';
	}

	/**
	 * One row of "Extra details". A new row has no "Remove": emptying it
	 * drops it.
	 *
	 * @param string                                          $index Row index, or `ROWINDEX` in the template.
	 * @param array{key:string,value:string,remove:bool}|null $row   The row, null for a new one.
	 * @param string                                          $error The refusal's sentence about the details.
	 */
	private static function detail_row( string $index, ?array $row, string $error ): void {
		$number = is_numeric( $index ) ? number_format_i18n( (int) $index + 1 ) : '';
		$shared = array(
			'aria-describedby' => ( '' === $error ? '' : 'sitechorus-market-data-error ' ) . 'sitechorus-market-data-help',
			'autocomplete'     => 'off',
		);
		$fields = array(
			'key'   => array(
				/* translators: %s: Number of the row, such as "2". */
				'label'      => null === $row ? __( 'Name of a new detail', 'sitechorus' ) : sprintf( __( 'Name of detail %s', 'sitechorus' ), $number ),
				'column'     => __( 'Name', 'sitechorus' ),
				'attributes' => $shared + array(
					'class'      => 'code',
					'maxlength'  => '64',
					'spellcheck' => 'false',
				) + ( '' === $error || null === $row ? array() : array( 'aria-invalid' => 'true' ) ),
			),
			'value' => array(
				/* translators: %s: Number of the row, such as "2". */
				'label'      => null === $row ? __( 'Value of a new detail', 'sitechorus' ) : sprintf( __( 'Value of detail %s', 'sitechorus' ), $number ),
				'column'     => __( 'Value', 'sitechorus' ),
				'attributes' => $shared + array( 'maxlength' => '1000' ),
			),
		);

		echo '<tr data-sitechorus-market-detail>';

		foreach ( $fields as $part => $field ) {
			$id = SettingsForm::id( 'market-data', $index, $part );

			Ui::cell_start( $field['column'] );
			echo '<div class="sc-field sc-cell-field"><label class="screen-reader-text" for="' . esc_attr( $id ) . '">' . esc_html( $field['label'] ) . '</label>';
			echo '<input type="text" id="' . esc_attr( $id ) . '" name="' . esc_attr( 'market_data[' . $index . '][' . $part . ']' ) . '" value="' . esc_attr( null === $row ? '' : $row[ $part ] ) . '"';

			foreach ( $field['attributes'] as $attribute => $value ) {
				echo ' ' . esc_attr( $attribute ) . '="' . esc_attr( $value ) . '"';
			}

			echo ' /></div></td>';
		}

		Ui::cell_start( __( 'Remove', 'sitechorus' ) );

		if ( null !== $row ) {
			$id = SettingsForm::id( 'market-data', $index, 'remove' );

			/* translators: %s: Number of the row, such as "2". */
			echo '<label for="' . esc_attr( $id ) . '"><input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( 'market_data[' . $index . '][remove]' ) . '" value="1"' . checked( $row['remove'], true, false ) . ' /><span class="screen-reader-text"> ' . esc_html( sprintf( __( 'Remove detail %s', 'sitechorus' ), $number ) ) . '</span></label>';
		}

		echo '</td></tr>';
	}

	/**
	 * The first line of "When a translation is updated": whether automatic
	 * updates are on, and with which sources, with the way to Translation
	 * sources, where they are switched on per source: "Automatic updates:
	 * on with WordPress AI and DeepL. Change", or "Automatic updates are
	 * off. Turn them on". Under "Only mark as outdated" nothing is sent, so
	 * the line says that instead.
	 *
	 * Only a source that can run is named as working, by the readiness
	 * Settings → Translation sources shows (a source not checked yet can
	 * still run). A source that is on but cannot run is said as such in the
	 * same line: "Automatic updates: on with UnSpar. WordPress AI cannot run
	 * on this site." Its switch stays on in Settings only so that it can be
	 * turned off.
	 *
	 * @param Edition $edition The language.
	 */
	private static function render_auto_update_line( Edition $edition ): void {
		echo '<p data-sitechorus-auto-update-line>';

		if ( Edition::UPDATE_FLAG_ONLY === $edition->update_rule ) {
			/* translators: %s: Language name, such as "German". */
			echo esc_html( sprintf( __( 'Updates only mark %s translations as outdated, so nothing is sent to a translation source.', 'sitechorus' ), $edition->name ) ) . '</p>';
			return;
		}

		$on         = ( new SettingsStore() )->get()->auto_update_sources();
		$working    = array();
		$cannot_run = array();
		$not_ready  = array();

		// In the order the sources are shown everywhere, not the order they were turned on.
		foreach ( ( new Registry() )->all() as $id => $source ) {
			if ( ! in_array( (string) $id, $on, true ) || ! AutoUpdates::offered( $source ) ) {
				continue;
			}

			$readiness = $source->is_ready();

			if ( false !== $readiness->ready ) {
				$working[] = $source->label();
			} elseif ( in_array( $readiness->reason, WordPressAiSource::CANNOT_RUN, true ) ) {
				$cannot_run[] = $source->label();
			} else {
				$not_ready[] = $source->label();
			}
		}

		$sources = Screens::url( Screens::SETTINGS, array( 'tab' => SettingsSources::TAB ) );

		if ( array() === $working && array() === $cannot_run && array() === $not_ready ) {
			echo esc_html__( 'Automatic updates are off.', 'sitechorus' ) . ' ';
			Ui::link( $sources, __( 'Turn them on', 'sitechorus' ), 'link', __( 'in Translation sources', 'sitechorus' ) );
			echo '</p>';
			return;
		}

		$sentences = array(
			array() === $working
				? __( 'No translation is updated automatically.', 'sitechorus' )
				/* translators: %s: Translation sources, such as "WordPress AI and DeepL". */
				: sprintf( __( 'Automatic updates: on with %s.', 'sitechorus' ), wp_sprintf_l( '%l', $working ) ),
		);

		if ( array() !== $cannot_run ) {
			/* translators: %s: Translation sources whose automatic updates are on, such as "WordPress AI". */
			$sentences[] = sprintf( _n( '%s cannot run on this site.', '%s cannot run on this site.', count( $cannot_run ), 'sitechorus' ), wp_sprintf_l( '%l', $cannot_run ) );
		}

		if ( array() !== $not_ready ) {
			/* translators: %s: Translation sources whose automatic updates are on, such as "DeepL". */
			$sentences[] = sprintf( _n( '%s is not ready, so it updates nothing.', '%s are not ready, so they update nothing.', count( $not_ready ), 'sitechorus' ), wp_sprintf_l( '%l', $not_ready ) );
		}

		echo esc_html( implode( ' ', $sentences ) ) . ' ';
		Ui::link( $sources, __( 'Change', 'sitechorus' ), 'link', __( 'automatic updates', 'sitechorus' ) );
		echo '</p>';
	}

	/**
	 * "Translation notes" (`ux.md` 5.2.2), read-only: the lines every
	 * translation source gets for the language, with a link to where its
	 * notes are edited, Settings → General. Notes are edited in one place,
	 * so this page's form never saves settings.
	 *
	 * @param Edition $edition The language, not the main one.
	 */
	private static function render_notes_card( Edition $edition ): void {
		$note  = ( new SettingsStore() )->get()->translation_note( $edition->id );
		$offer = TranslateAgainOffers::of( $edition->id );

		Ui::padded_card_start( __( 'Translation notes', 'sitechorus' ), 'sitechorus-notes-title' );
		/* translators: %s: Language name, such as "English". */
		echo '<p class="sc-help">' . esc_html( sprintf( __( 'What SiteChorus asks every translation source for %s pages:', 'sitechorus' ), $edition->name ) ) . '</p>';
		SettingsGeneral::render_lines( TranslationNotes::lines( $note, $edition ) );

		if ( current_user_can( Capabilities::MANAGE ) ) {
			echo '<p>';
			/* translators: %s: Language name, such as "English". */
			Ui::link( Screens::url( Screens::SETTINGS, array( 'tab' => SettingsGeneral::TAB ) ) . '#sitechorus-notes-' . rawurlencode( $edition->id ), sprintf( __( 'Change the translation notes for %s', 'sitechorus' ), $edition->name ), 'link' );
			echo '</p>';
		}

		// The offer to translate the language again, as Needs attention shows it.
		$facts = null === $offer || ! current_user_can( Capabilities::TRANSLATE ) ? null : TranslateAgainOffers::facts( $edition->id );

		if ( null !== $offer && null !== $facts && $facts['pages'] > 0 ) {
			$sentence = TranslateAgainOffers::sentence( $edition, $offer, $facts );
			$action   = TranslateAgainOffers::action( $edition, $facts, $offer['sources'] );

			echo '<div class="sc-callout sc-callout--info sc-translate-again-offer"><p>' . esc_html( $sentence ) . '</p><div class="sc-row">';

			if ( 'POST /jobs' === $action['api'] ) {
				TranslateButton::render( $action['label'], TranslateAgainOffers::request( $edition, $offer['sources'], 'languages' ), 'secondary', '', $sentence );
			} else {
				Ui::link( $action['url'], $action['label'], 'secondary', $sentence );
			}

			echo ' ';
			Ui::button_form(
				self::url(),
				self::NONCE_ACTION,
				self::NONCE_FIELD,
				array(
					'sitechorus_action' => 'dismiss_offer',
					'edition'           => $edition->id,
				),
				__( 'Not now', 'sitechorus' ),
				'link',
				$sentence
			);
			echo '</div></div>';
		}//end if

		Ui::card_end();
	}

	/**
	 * "New pages and posts" (`ux.md` 5.2.2): the language's sentence and
	 * who turned it on, the choice between "Not automatically" and each
	 * source that translates in runs, what those runs do, and the way to
	 * keep their translations current. A source that is not ready cannot be
	 * chosen unless it is the current choice (WordPress AI before its first
	 * check can); people who may not start runs can only turn it off.
	 *
	 * @param EditionRegistry $registry Editions.
	 * @param Edition         $edition  The language, not the main one.
	 * @param string          $chosen   The choice on screen: `off` or a source ID.
	 * @param string          $error    The refusal's sentence for this card.
	 */
	private static function render_new_posts_card( EditionRegistry $registry, Edition $edition, string $chosen, string $error ): void {
		$document = $registry->document();
		$view     = EditionService::auto_translate_view( $document, $edition );
		$settings = ( new SettingsStore() )->get();
		$current  = $edition->auto_translate_new['source'] ?? '';
		$may_run  = current_user_can( Capabilities::TRANSLATE );
		$sources  = SettingsScreen::url( array( 'tab' => SettingsSources::TAB ) );
		$sentence = (string) $view['sentence'] . ( $view['on'] ? ' ' . SettingsSources::turned_on_since( $view ) : '' );

		Ui::padded_card_start( __( 'New pages and posts', 'sitechorus' ), 'sitechorus-new-posts-title' );
		echo '<p data-sitechorus-auto-translate-new>' . esc_html( $sentence ) . '</p>';

		if ( '' !== $error ) {
			echo '<p class="sc-error" id="sitechorus-auto-translate-new-error">' . esc_html( $error ) . '</p>';
		}

		$choices = array(
			array(
				'value' => 'off',
				'title' => __( 'Not automatically', 'sitechorus' ),
				/* translators: %s: Language name. */
				'help'  => sprintf( __( 'New pages and posts stay missing in %s until you translate them.', 'sitechorus' ), $edition->name ),
			),
		);

		foreach ( ( new Registry() )->all() as $source ) {
			if ( ! AutoUpdates::offered( $source ) ) {
				continue;
			}

			$id        = $source->id();
			$name      = AutoUpdates::source_name( $id );
			$readiness = $source->is_ready();
			$choice    = array(
				'value' => $id,
				/* translators: %s: Source name, such as "UnSpar". */
				'title' => sprintf( __( 'Automatically with %s', 'sitechorus' ), $name ),
			);

			if ( ! $may_run ) {
				$choice['disabled'] = true;
				$choice['help']     = __( 'Only people who may start translation runs can turn this on.', 'sitechorus' );
			} elseif ( false === $readiness->ready && $id !== $current ) {
				$choice['disabled'] = true;
				$choice['help']     = trim( ( $source instanceof KeyedSource ? $source->problem_sentence() : '' ) . ' ' . $readiness->next_step );
			} else {
				/* translators: %s: Source name, such as "UnSpar". */
				$choice['help'] = sprintf( __( 'These runs start without asking you to confirm the estimate, and count against %s\'s monthly cap.', 'sitechorus' ), $name );

				if ( null === $settings->monthly_cap( $id ) ) {
					/* translators: %s: Source name, such as "UnSpar". */
					$choice['help'] .= ' ' . sprintf( __( 'No monthly cap is set for %s.', 'sitechorus' ), $name );
					$choice['link']  = array(
						'url'     => $sources,
						'label'   => __( 'Set a cap', 'sitechorus' ),
						/* translators: %s: Source name, such as "UnSpar". */
						'subject' => sprintf( _x( 'for %s', 'the monthly cap of a translation source', 'sitechorus' ), $name ),
					);
				}
			}//end if

			$choices[] = $choice;
		}//end foreach

		Ui::choice_cards( 'auto_translate_new', __( 'Translate new pages and posts', 'sitechorus' ), $choices, $chosen, true );

		$help = sprintf(
			/* translators: 1: Main language name, such as "German", 2: Language name, such as "English". */
			__( 'When a page or post in %1$s is published, SiteChorus translates it into %2$s a few minutes later and publishes the translation like its original. A scheduled post is translated a few minutes after it goes live. Drafts, private posts and what you leave untranslated stay as they are, and existing translations are never changed. Pages and posts that are missing now are not included: translate them from the Overview.', 'sitechorus' ),
			$document->main()->name,
			$edition->name
		);

		if ( ! $edition->is_live() ) {
			/* translators: %s: Language name. */
			$help .= ' ' . sprintf( __( '%s is hidden, so only you see the translations.', 'sitechorus' ), $edition->name );
		}

		echo '<p class="sc-help">' . esc_html( $help ) . '</p>';

		if ( '' !== $current && null === $settings->auto_update( $current ) ) {
			/* translators: %s: Source name, such as "UnSpar". */
			echo '<p class="sc-help" data-sitechorus-auto-translate-updates>' . esc_html( sprintf( __( 'To keep these translations current when their originals change, turn on automatic updates for %s in Translation sources.', 'sitechorus' ), AutoUpdates::source_name( $current ) ) ) . ' ';
			Ui::link( $sources, __( 'Open Translation sources', 'sitechorus' ), 'link' );
			echo '</p>';
		}

		Ui::card_end();
	}

	/**
	 * "Move up" and "Move down", the way to reorder without dragging.
	 *
	 * @param EditionRegistry $registry Editions.
	 * @param Edition         $edition  Language.
	 */
	private static function render_order_card( EditionRegistry $registry, Edition $edition ): void {
		$ids      = array_map( static fn ( Edition $other ): string => $other->id, $registry->all() );
		$position = (int) array_search( $edition->id, $ids, true );

		if ( count( $ids ) < 2 ) {
			return;
		}

		Ui::padded_card_start( __( 'Order', 'sitechorus' ), 'sitechorus-order-title' );
		/* translators: 1: Position, 2: Number of languages. */
		echo '<p>' . esc_html( sprintf( __( 'Number %1$s of %2$s in lists and the language switcher.', 'sitechorus' ), number_format_i18n( $position + 1 ), number_format_i18n( count( $ids ) ) ) ) . '</p><div class="sc-row">';

		foreach ( array(
			'move_up'   => array( __( 'Move up', 'sitechorus' ), $position > 0 ),
			'move_down' => array( __( 'Move down', 'sitechorus' ), $position < count( $ids ) - 1 ),
		) as $action => $button ) {
			if ( $button[1] ) {
				Ui::button_form(
					self::url(),
					self::NONCE_ACTION,
					self::NONCE_FIELD,
					array(
						'sitechorus_action' => $action,
						'edition'           => $edition->id,
					),
					$button[0],
					'secondary',
					$edition->name
				);
			}
		}

		echo '</div>';
		Ui::card_end();
	}

	/**
	 * "Remove this language": the preview of what happens to its content
	 * and what goes with it, the move or delete choice and the confirmation.
	 * The main language and a language another one falls back to say why
	 * they cannot be removed.
	 *
	 * @param EditionRegistry      $registry Editions.
	 * @param Edition              $edition  Language.
	 * @param bool                 $is_main  Whether it is the main language.
	 * @param array<string,string> $errors   Errors by field.
	 */
	private static function render_remove_card( EditionRegistry $registry, Edition $edition, bool $is_main, array $errors ): void {
		$removing = 'remove' === ( self::$submitted['action'] ?? '' );

		// The disclosure names the card, so it has no title of its own.
		Ui::disclosure_card_start( 'sitechorus-remove-title' );
		Ui::disclosure_start( 'language-remove', __( 'Remove this language', 'sitechorus' ), $removing, 'sitechorus-remove-title' );

		if ( $is_main ) {
			echo '<p>' . esc_html__( 'The main language cannot be removed.', 'sitechorus' ) . '</p>';
			Ui::disclosure_end();
			Ui::card_end();
			return;
		}

		$dependents = array_values( array_filter( $registry->all(), static fn ( Edition $other ): bool => $other->fallback_edition === $edition->id ) );

		if ( array() !== $dependents ) {
			/* translators: 1: Names of the languages that fall back to this one. */
			echo '<p>' . esc_html( sprintf( _n( '%s falls back to this language. Change that first.', '%s fall back to this language. Change that first.', count( $dependents ), 'sitechorus' ), wp_sprintf_l( '%l', array_map( static fn ( Edition $other ): string => $other->name, $dependents ) ) ) ) . '</p>';
			Ui::disclosure_end();
			Ui::card_end();
			return;
		}

		$main   = $registry->main();
		$counts = ( new EditionTerms() )->counts_in( $edition->id );
		$has    = array() !== $counts['posts'] || array() !== $counts['terms'];
		$total  = (int) array_sum( $counts['posts'] ) + (int) array_sum( $counts['terms'] );

		// Counted, not loaded: the removal itself runs every check and lists what it refuses.
		echo '<p>' . esc_html( self::content_sentence( $edition, $counts ) ) . '</p>';

		// What goes with it, as the removal's dry run says it: from the settings and one count query.
		foreach ( EditionService::deleted_with_sentences( EditionService::deleted_with( $edition->id ), $main->name, false ) as $sentence ) {
			echo '<p>' . esc_html( $sentence ) . '</p>';
		}

		echo '<form method="post" action="' . esc_url( self::url() ) . '" class="sc-stack">';
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		echo '<input type="hidden" name="sitechorus_action" value="remove" /><input type="hidden" name="edition" value="' . esc_attr( $edition->id ) . '" />';

		if ( $has ) {
			Ui::choice_cards(
				'remove_mode',
				__( 'What happens to the content', 'sitechorus' ),
				array(
					array(
						'value' => 'move',
						/* translators: %s: Name of the main language. */
						'title' => sprintf( _n( 'Move it to %s', 'Move them to %s', $total, 'sitechorus' ), $main->name ),
						'help'  => _n( 'It stays on the site, unlinked, in the main language.', 'They stay on the site, unlinked, in the main language.', $total, 'sitechorus' ),
					),
					array(
						'value' => 'delete',
						'title' => _n( 'Delete it (posts go to the trash)', 'Delete them (posts go to the trash)', $total, 'sitechorus' ),
					),
				),
				self::$submitted['remove_mode'] ?? 'move',
				true
			);
		} else {
			echo '<input type="hidden" name="remove_mode" value="move" />';
		}//end if

		$error = $errors['confirm_remove'] ?? '';
		echo '<label class="sc-check-row"><input type="checkbox" name="confirm_remove" value="1" id="sitechorus-confirm-remove"' . ( '' === $error ? '' : ' aria-invalid="true" aria-describedby="sitechorus-confirm-remove-error"' ) . ' />';
		/* translators: %s: Language name. */
		echo '<span>' . esc_html( sprintf( __( 'I understand that %s disappears from the site.', 'sitechorus' ), $edition->name ) ) . '</span></label>';
		Ui::field_messages( 'sitechorus-confirm-remove', '', $error );
		/* translators: %s: Language name. */
		echo '<div class="sc-row"><button type="submit" class="button sc-danger">' . esc_html( sprintf( __( 'Remove %s', 'sitechorus' ), $edition->name ) ) . '</button></div>';
		echo '</form>';

		Ui::disclosure_end();
		Ui::card_end();
	}

	/**
	 * "Make English live?" (`ux.md` 5.2.4), with the facts of the dry run.
	 *
	 * @param Edition $edition Language.
	 */
	private static function render_launch( Edition $edition ): void {
		$from  = null !== self::$error ? ( self::$submitted['from'] ?? '' ) : Ui::query_arg( 'from' );
		$close = 'overview' === $from ? Screens::url( Screens::OVERVIEW ) : self::url();
		/* translators: %s: Language name. */
		$title = sprintf( __( 'Make %s live?', 'sitechorus' ), $edition->name );

		Ui::page_start(
			$title,
			array(
				'back'       => $close,
				'back_label' => 'overview' === $from ? __( 'Overview', 'sitechorus' ) : __( 'Languages', 'sitechorus' ),
				'intro'      => __( 'Check what changes for visitors and search engines.', 'sitechorus' ),
			)
		);

		if ( null !== self::$error ) {
			Ui::notice( 'error', self::$error->getMessage() );
		}

		Ui::dialog_start( $title, 'sitechorus-launch-title', $close );
		echo '<div class="sc-dialog-body">';

		if ( $edition->is_live() ) {
			/* translators: %s: Language name. */
			echo '<p>' . esc_html( sprintf( __( '%s is live already.', 'sitechorus' ), $edition->name ) ) . '</p></div>';
			Ui::dialog_end();
			Ui::page_end();
			return;
		}

		$report = ( new EditionService() )->launch( Actor::current(), $edition->id, true );
		$facts  = is_array( $report['facts'] ?? null ) ? $report['facts'] : ( new LaunchFacts() )->of( Actor::current(), $edition );

		// The warning that visitors would find nothing is amber, below the facts. The language that stands in is named as the facts name it.
		$main    = LaunchFacts::stand_in_name( $edition );
		$warning = LaunchFacts::nothing_visible( $edition, $main );

		// "Change" follows the sentence that says what the content policy does: about pages and posts when some are missing or drafts (always second then), else about categories and tags without a version.
		$change_at = null;
		$without   = LaunchFacts::terms_without_version( $edition, $facts['terms'] );
		if ( $facts['posts']['missing'] + $facts['posts']['draft'] > 0 ) {
			$change_at = 1;
		} elseif ( $without > 0 ) {
			$found     = array_search( LaunchFacts::terms_sentence( $edition, $without, $main ), $facts['sentences'], true );
			$change_at = is_int( $found ) ? $found : null;
		}

		echo '<ul class="sc-facts">';

		foreach ( $facts['sentences'] as $index => $sentence ) {
			if ( $warning === $sentence ) {
				continue;
			}

			echo '<li><span class="sc-muted" aria-hidden="true">&bull;</span><span>' . esc_html( $sentence );

			if ( $change_at === $index ) {
				echo ' ';
				Ui::link(
					self::url(
						array(
							'view'    => 'edit',
							'edition' => $edition->id,
						)
					),
					__( 'Change', 'sitechorus' ),
					'link',
					__( 'what happens when a page is not translated', 'sitechorus' )
				);
			}

			if ( count( $facts['sentences'] ) - 1 === $index && ! $facts['switcher_placed'] ) {
				echo ' ';
				Ui::link( Screens::url( Screens::OVERVIEW ), __( 'Add it first', 'sitechorus' ), 'link', __( 'the language switcher', 'sitechorus' ) );
			}

			echo '</span></li>';
		}//end foreach

		echo '</ul>';

		// Going live stays possible: the person may have a reason.
		if ( in_array( $warning, $facts['sentences'], true ) ) {
			Ui::callout( 'warn', $warning );
		}

		echo '</div>';

		echo '<form method="post" action="' . esc_url( self::url() ) . '" class="sc-dialog-foot">';
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		echo '<input type="hidden" name="sitechorus_action" value="launch" /><input type="hidden" name="edition" value="' . esc_attr( $edition->id ) . '" /><input type="hidden" name="from" value="' . esc_attr( $from ) . '" />';
		echo '<a class="button" href="' . esc_url( $close ) . '" data-sitechorus-dialog-close>' . esc_html__( 'Cancel', 'sitechorus' ) . '</a>';
		echo '<button type="submit" class="button button-primary">' . esc_html__( 'Go live', 'sitechorus' ) . '</button>';
		echo '</form>';
		Ui::dialog_end();

		Ui::page_end( array( 'wp sitechorus editions launch ' . $edition->id . ' --dry-run' ), array( 'POST /wp-json/sitechorus/v1/editions/' . $edition->id . '/launch?dry_run=true' ) );
	}

	/**
	 * "Hide English?" (`ux.md` 5.2.3).
	 *
	 * @param Edition $edition Language.
	 */
	private static function render_hide( Edition $edition ): void {
		/* translators: %s: Language name. */
		$title = sprintf( __( 'Hide %s?', 'sitechorus' ), $edition->name );

		Ui::page_start(
			$title,
			array(
				'back'       => self::url(),
				'back_label' => __( 'Languages', 'sitechorus' ),
				'intro'      => __( 'Hidden languages are only visible to people who work on translations.', 'sitechorus' ),
			)
		);

		if ( null !== self::$error ) {
			Ui::notice( 'error', self::$error->getMessage() );
		}

		Ui::dialog_start( $title, 'sitechorus-hide-title', self::url() );
		/* translators: %s: Language name. */
		echo '<div class="sc-dialog-body"><p>' . esc_html( sprintf( __( 'Visitors get a 404 on %s pages until you make it live again. Search engines drop them over time. Your translations stay.', 'sitechorus' ), $edition->name ) ) . '</p></div>';
		echo '<form method="post" action="' . esc_url( self::url() ) . '" class="sc-dialog-foot">';
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		echo '<input type="hidden" name="sitechorus_action" value="hide" /><input type="hidden" name="edition" value="' . esc_attr( $edition->id ) . '" />';
		echo '<a class="button" href="' . esc_url( self::url() ) . '" data-sitechorus-dialog-close>' . esc_html__( 'Cancel', 'sitechorus' ) . '</a>';
		/* translators: %s: Language name. */
		echo '<button type="submit" class="button button-primary">' . esc_html( sprintf( __( 'Hide %s', 'sitechorus' ), $edition->name ) ) . '</button>';
		echo '</form>';
		Ui::dialog_end();

		Ui::page_end( array( 'wp sitechorus editions hide ' . $edition->id . ' --dry-run' ), array( 'POST /wp-json/sitechorus/v1/editions/' . $edition->id . '/hide' ) );
	}

	/**
	 * The button that installs the missing WordPress language files of
	 * every language at once: "Install" for one language, "Install all"
	 * for several. Runs WordPress's own installer when the person may
	 * install languages; nothing is shown otherwise.
	 *
	 * @param array $missing Languages whose files are missing.
	 * @phpstan-param list<Edition> $missing
	 */
	public static function render_install_button( array $missing ): void {
		if ( array() === $missing || ! SiteStatus::can_install_languages() ) {
			return;
		}

		Ui::button_form(
			self::url(),
			self::NONCE_ACTION,
			self::NONCE_FIELD,
			array(
				'sitechorus_action' => 'install_files',
				'edition'           => 1 === count( $missing ) ? $missing[0]->id : '',
				'from'              => Screens::OVERVIEW === Ui::query_arg( 'page' ) ? 'overview' : '',
			),
			SiteStatus::install_label( $missing ),
			'secondary',
			1 === count( $missing )
				/* translators: %s: Language name. */
				? sprintf( __( 'the language files for %s', 'sitechorus' ), $missing[0]->name )
				: wp_sprintf_l( '%l', array_map( static fn ( Edition $edition ): string => $edition->name, $missing ) )
		);
	}

	/**
	 * Install the missing language files of one language, or of every
	 * language when none is named, and say how it went.
	 *
	 * @param string $id Edition ID, empty for every language whose files are missing.
	 * @return array<string,string> Query arguments of the result notice.
	 */
	private static function install_missing_files( string $id ): array {
		$registry = new EditionRegistry();
		$missing  = '' === $id ? SiteStatus::missing_files( $registry ) : array( $registry->get( $id ) );
		$failed   = array();

		foreach ( $missing as $edition ) {
			if ( ! self::install_files( $edition->locale ) ) {
				$failed[] = $edition->id;
			}
		}

		if ( array() !== $failed ) {
			return array(
				'notice'  => 'install_failed',
				'edition' => 1 === count( $failed ) ? $failed[0] : '',
				'failed'  => (string) count( $failed ),
			);
		}

		return array(
			'notice'  => 'installed',
			'edition' => 1 === count( $missing ) ? $missing[0]->id : '',
			'count'   => (string) count( $missing ),
		);
	}

	/**
	 * Install WordPress's language files for a locale with WordPress's own
	 * installer. Needs WordPress.org; returns false when that fails.
	 *
	 * @param string $locale WordPress locale.
	 * @return bool Whether the files are installed now.
	 */
	private static function install_files( string $locale ): bool {
		if ( 'en_US' === $locale || in_array( $locale, get_available_languages(), true ) ) {
			return true;
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/translation-install.php';

		return is_string( wp_download_language_pack( $locale ) ) && in_array( $locale, get_available_languages(), true );
	}

	/**
	 * The service input of a new language: everything from the chosen
	 * table row, the address from the form.
	 *
	 * @param array<string,string> $fields Sanitized fields.
	 * @return array<string,mixed>
	 * @throws ServiceError When no language from the list was chosen.
	 */
	private static function new_edition( array $fields ): array {
		$row = LanguageChoices::chosen( $fields['language'], $fields['region'] );

		if ( null === $row ) {
			$refusal = ServiceError::invalid( 'sitechorus_language_not_chosen', __( 'Choose a language from the list.', 'sitechorus' ), array( 'field' => 'language' ) );
			throw $refusal;
		}

		$needed = LanguageChoices::region_needed( $row, ( new EditionRegistry() )->all() );

		if ( '' !== $needed ) {
			$refusal = ServiceError::invalid( 'sitechorus_language_not_chosen', $needed, array( 'field' => 'region' ) );
			throw $refusal;
		}

		$id = LanguageChoices::edition_id( $row['tag'] );

		return array(
			'id'          => $id,
			'language'    => $row['tag'],
			'locale'      => $row['locale'],
			'name'        => $row['name'],
			'native_name' => $row['native_name'],
			'direction'   => $row['direction'],
			'address'     => self::address_input( $fields, $id ),
		);
	}

	/**
	 * The service changes of the edit form.
	 *
	 * @param array<string,string> $fields  Sanitized fields.
	 * @param Edition              $edition Language before the change.
	 * @param array                $details Extra details rows of the market.
	 * @phpstan-param list<array{key:string,value:string,remove:bool}> $details
	 * @return array<string,mixed>
	 * @throws ServiceError When the extra details are not valid.
	 */
	private static function changes( array $fields, Edition $edition, array $details = array() ): array {
		$changes = array(
			'name'        => $fields['name'],
			'native_name' => $fields['native_name'],
			'language'    => $fields['tag'],
			'locale'      => $fields['locale'],
			'flag'        => '' === $fields['flag'] ? null : $fields['flag'],
			'update_rule' => $fields['update_rule'],
			'address'     => self::address_input( $fields, '' ),
		);

		if ( in_array( $fields['direction'], Edition::DIRECTIONS, true ) ) {
			$changes['direction'] = $fields['direction'];
		}

		// Only a choice that was posted changes it: the main language's page has no card, and a disabled choice posts nothing.
		if ( '' !== $fields['auto_translate_new'] ) {
			$changes['auto_translate_new'] = 'off' === $fields['auto_translate_new'] ? null : $fields['auto_translate_new'];
		}

		// Only a changed policy is sent: the service checks the market rules when it is, and a language stored with an odd combination keeps saving its other fields.
		if ( '' !== $fields['content_policy'] && $fields['content_policy'] !== $edition->content_policy ) {
			$changes['content_policy'] = $fields['content_policy'];
		}

		// A region of the language sets its tag and language files.
		$region = '' === $fields['region'] ? null : ( Languages::all()[ $fields['region'] ] ?? null );

		if ( null !== $region && LanguageChoices::base( $region['tag'] ) === LanguageChoices::base( $fields['tag'] ) && $region['tag'] !== $edition->language ) {
			$changes['language'] = $region['tag'];
			$changes['locale']   = $region['locale'];
		}

		if ( EditionAddress::PREFIX === $changes['address']['mode'] && '' === $changes['address']['prefix'] ) {
			unset( $changes['address']['prefix'] );
		}

		return $changes + self::market_changes( $fields, $edition, $details );
	}

	/**
	 * What the region and market card changes. Market details exist
	 * exactly when a country is chosen: with none, the other market fields
	 * are ignored, and choosing none or "Remove market details" removes
	 * them (which the service refuses while the language shows market
	 * pages). "Falls back to" saves either way; the main language stands
	 * for no fallback. Only what changed is sent, so a language stored with
	 * an odd combination keeps saving its other fields.
	 *
	 * @param array<string,string> $fields  Sanitized fields.
	 * @param Edition              $edition Language before the change.
	 * @param array                $details Extra details rows of the market.
	 * @phpstan-param list<array{key:string,value:string,remove:bool}> $details
	 * @return array<string,mixed>
	 * @throws ServiceError When the extra details are not valid.
	 */
	private static function market_changes( array $fields, Edition $edition, array $details ): array {
		$changes = array();
		$country = strtoupper( $fields['market_country'] );
		$market  = null;

		if ( '1' !== $fields['market_remove'] && '' !== $country ) {
			$currency = strtoupper( $fields['market_currency'] );
			$market   = array(
				'country'  => $country,
				'currency' => strtoupper( self::USUAL_CURRENCY ) === $currency ? Countries::currency_of( $country ) : ( '' === $currency ? null : $currency ),
				'units'    => '' === $fields['market_units'] ? 'metric' : $fields['market_units'],
				'data'     => self::market_data( $details, $edition->market['data'] ?? array() ),
			);
		}

		if ( $market !== $edition->market ) {
			$changes['market'] = $market;
		}

		$main = ( new EditionRegistry() )->main()->id;

		if ( $edition->id !== $main && '' !== $fields['fallback_edition'] ) {
			$chosen  = $main === $fields['fallback_edition'] ? null : $fields['fallback_edition'];
			$current = $main === $edition->fallback_edition ? null : $edition->fallback_edition;

			if ( $chosen !== $current ) {
				$changes['fallback_edition'] = $chosen;
			}
		}

		return $changes;
	}

	/**
	 * The extra details of the posted rows. Typed details are text; a row
	 * left as it was keeps its stored value, so a number or true or false
	 * set through the API or WP-CLI keeps its type. Rows without a name and
	 * a value, and rows marked "Remove", are dropped.
	 *
	 * @param array               $details Posted rows.
	 * @phpstan-param list<array{key:string,value:string,remove:bool}> $details
	 * @param array<string,mixed> $stored  The stored details.
	 * @return array<string,mixed>
	 * @throws ServiceError When a name is not valid or two rows share one.
	 */
	private static function market_data( array $details, array $stored ): array {
		$data = array();

		foreach ( $details as $row ) {
			if ( $row['remove'] || ( '' === $row['key'] && '' === $row['value'] ) ) {
				continue;
			}

			$problem = '';

			if ( 1 !== preg_match( '/^[a-z0-9_]{1,64}$/', $row['key'] ) ) {
				$problem = __( 'Name each detail with lowercase letters, digits and underscores, such as partner_tag.', 'sitechorus' );
			} elseif ( array_key_exists( $row['key'], $data ) ) {
				/* translators: %s: Name of an extra detail, such as "partner_tag". */
				$problem = sprintf( __( 'Two details are named %s. Give each its own name.', 'sitechorus' ), $row['key'] );
			}

			if ( '' !== $problem ) {
				$refusal = ServiceError::validation(
					array(
						array(
							'code'    => 'sitechorus_invalid_market',
							'field'   => 'market.data',
							'message' => $problem,
						),
					)
				);
				throw $refusal;
			}

			// The field shows the stored value as text on one line.
			$unchanged = array_key_exists( $row['key'], $stored ) && self::detail_line( self::detail_text( $stored[ $row['key'] ] ) ) === $row['value'];

			$data[ $row['key'] ] = $unchanged ? $stored[ $row['key'] ] : $row['value'];
		}//end foreach

		return $data;
	}

	/**
	 * The rows of the extra details table as posted, each name and value
	 * cleaned.
	 *
	 * @param mixed $posted Unslashed `market_data`.
	 * @return list<array{key:string,value:string,remove:bool}>
	 */
	private static function detail_rows( mixed $posted ): array {
		$rows = array();

		foreach ( is_array( $posted ) ? $posted : array() as $row ) {
			if ( is_array( $row ) ) {
				$rows[] = array(
					'key'    => is_string( $row['key'] ?? null ) ? sanitize_text_field( $row['key'] ) : '',
					'value'  => is_string( $row['value'] ?? null ) ? self::detail_line( $row['value'] ) : '',
					'remove' => '1' === ( $row['remove'] ?? '' ),
				);
			}
		}

		return $rows;
	}

	/**
	 * The text of an extra detail as a text field sends it: one line,
	 * without spaces around it. Not `sanitize_text_field()`, which drops
	 * percent-encoded characters, as in a partner link, and everything
	 * after a "<". Details are data: a template escapes them where it
	 * prints them.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function detail_line( string $text ): string {
		return trim( str_replace( array( "\r", "\n" ), '', wp_check_invalid_utf8( $text ) ) );
	}

	/**
	 * An extra detail as its field shows it: text as it is, numbers as
	 * digits, true and false as words.
	 *
	 * @param mixed $value Stored value.
	 * @return string
	 */
	private static function detail_text( mixed $value ): string {
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}

		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * The address input of a form.
	 *
	 * @param array<string,string> $fields     Sanitized fields.
	 * @param string               $default_id Prefix when the field is empty; empty to keep the current one.
	 * @return array<string,string>
	 */
	private static function address_input( array $fields, string $default_id ): array {
		return match ( $fields['address_mode'] ) {
			EditionAddress::ROOT   => array( 'mode' => EditionAddress::ROOT ),
			EditionAddress::DOMAIN => array(
				'mode'   => EditionAddress::DOMAIN,
				'domain' => $fields['domain'],
			),
			default                => array(
				'mode'   => EditionAddress::PREFIX,
				'prefix' => '' === $fields['prefix'] ? $default_id : $fields['prefix'],
			),
		};
	}

	/**
	 * Edition IDs after moving one by a step.
	 *
	 * @param string $id   Edition ID.
	 * @param int    $step `-1` up, `1` down.
	 * @return list<string>
	 */
	private static function moved( string $id, int $step ): array {
		$ids      = array_map( static fn ( Edition $edition ): string => $edition->id, ( new EditionRegistry() )->all() );
		$position = array_search( $id, $ids, true );
		$target   = false === $position ? -1 : $position + $step;

		if ( false !== $position && $target >= 0 && $target < count( $ids ) ) {
			$ids[ $position ] = $ids[ $target ];
			$ids[ $target ]   = $id;
		}

		return array_values( $ids );
	}

	/**
	 * Values to show in the edit form: what was submitted after an error,
	 * else the language's own.
	 *
	 * @param Edition $edition Language being edited.
	 * @return array<string,string>
	 */
	private static function form_values( Edition $edition ): array {
		$values = array(
			'market_country'     => (string) ( $edition->market['country'] ?? '' ),
			// A language without market details offers the country's usual currency, so a chosen country brings its own.
			'market_currency'    => null === $edition->market ? self::USUAL_CURRENCY : (string) ( $edition->market['currency'] ?? '' ),
			'market_units'       => (string) ( $edition->market['units'] ?? 'metric' ),
			'fallback_edition'   => $edition->fallback_edition ?? ( new EditionRegistry() )->main()->id,
			'name'               => $edition->name,
			'native_name'        => $edition->native_name,
			'tag'                => $edition->language,
			'locale'             => $edition->locale,
			'direction'          => $edition->direction,
			'flag'               => (string) $edition->flag,
			'address_mode'       => $edition->address->mode,
			'prefix'             => (string) $edition->address->prefix,
			'domain'             => (string) $edition->address->domain,
			'content_policy'     => $edition->content_policy,
			'update_rule'        => $edition->update_rule,
			'auto_translate_new' => $edition->auto_translate_new['source'] ?? 'off',
		);

		if ( null !== self::$error && 'save' === ( self::$submitted['action'] ?? '' ) ) {
			foreach ( array_keys( $values ) as $field ) {
				if ( isset( self::$submitted[ $field ] ) && ( '' !== self::$submitted[ $field ] || in_array( $field, array( 'flag', 'prefix', 'domain', 'market_country', 'market_currency' ), true ) ) ) {
					$values[ $field ] = self::$submitted[ $field ];
				}
			}
		}

		return $values;
	}

	/**
	 * The last refusal's sentences by form field, so each failing field is
	 * marked and its sentence repeated under it.
	 *
	 * @return array<string,string>
	 */
	private static function field_errors(): array {
		if ( null === self::$error ) {
			return array();
		}

		$map      = array(
			'id'                 => 'language',
			'language'           => 'save' === ( self::$submitted['action'] ?? '' ) ? 'tag' : 'language',
			'region'             => 'region',
			'locale'             => 'locale',
			'name'               => 'name',
			'native_name'        => 'native_name',
			'address'            => 'prefix',
			'address.prefix'     => 'prefix',
			'address.domain'     => 'domain',
			'flag'               => 'flag',
			'auto_translate_new' => 'auto_translate_new',
			'confirm_remove'     => 'confirm_remove',
			'content_policy'     => 'content_policy',
			'market'             => 'market',
			'market.country'     => 'market_country',
			'market.currency'    => 'market_currency',
			'market.units'       => 'market_units',
			'market.data'        => 'market_data',
			'fallback_edition'   => 'fallback_edition',
		);
		$problems = is_array( self::$error->details['errors'] ?? null ) ? self::$error->details['errors'] : array();

		if ( array() === $problems && is_string( self::$error->details['field'] ?? null ) ) {
			$problems = array(
				array(
					'field'   => self::$error->details['field'],
					'message' => self::$error->getMessage(),
				),
			);
		}

		if ( array() === $problems && in_array( self::$error->error_code, array( 'sitechorus_edition_exists', 'sitechorus_duplicate_language' ), true ) ) {
			$problems = array(
				array(
					'field'   => 'language',
					'message' => self::$error->getMessage(),
				),
			);
		}

		$errors = array();

		foreach ( $problems as $problem ) {
			$field = is_array( $problem ) && is_string( $problem['field'] ?? null ) ? ( $map[ $problem['field'] ] ?? null ) : null;

			if ( null !== $field && ! isset( $errors[ $field ] ) ) {
				$errors[ $field ] = (string) ( $problem['message'] ?? '' );
			}
		}

		return $errors;
	}

	/**
	 * "French has 3 pages, 1 post and 2 categories."
	 *
	 * @param Edition                                                $edition Language.
	 * @param array{posts:array<string,int>,terms:array<string,int>} $counts  Objects per post type and taxonomy.
	 * @return string
	 */
	private static function content_sentence( Edition $edition, array $counts ): string {
		$parts = array();

		foreach ( array(
			'posts' => 'get_post_type_object',
			'terms' => 'get_taxonomy',
		) as $kind => $lookup ) {
			foreach ( $counts[ $kind ] as $name => $count ) {
				$type    = $lookup( $name );
				$label   = is_object( $type ) ? ( 1 === $count ? (string) $type->labels->singular_name : (string) $type->labels->name ) : $name;
				$parts[] = number_format_i18n( $count ) . ' ' . mb_strtolower( $label );
			}
		}

		if ( array() === $parts ) {
			/* translators: %s: Language name. */
			return sprintf( __( '%s has no pages, posts, categories or tags of its own.', 'sitechorus' ), $edition->name );
		}

		/* translators: 1: Language name, 2: Content, such as "3 pages, 1 post and 2 categories". */
		return sprintf( __( '%1$s has %2$s.', 'sitechorus' ), $edition->name, wp_sprintf_l( '%l', $parts ) );
	}

	/**
	 * The flags a language can show: none, or one of the bundled set.
	 *
	 * @return array<string,string> Code to label.
	 */
	private static function flag_options(): array {
		return array( '' => __( 'None', 'sitechorus' ) ) + Flags::names( get_user_locale() );
	}

	/**
	 * The default prefix of a tag, as the address shows it.
	 *
	 * @param string $tag Tag.
	 * @return string
	 */
	private static function prefix_value( string $tag ): string {
		$prefix = '' !== ( self::$submitted['prefix'] ?? '' ) ? self::$submitted['prefix'] : LanguageChoices::edition_id( $tag );

		return EditionAddress::DOMAIN === ( self::$submitted['address_mode'] ?? '' ) ? '' : $prefix;
	}

	/**
	 * Confirmation after a change.
	 *
	 * @param EditionRegistry $registry Editions.
	 */
	private static function render_result_notice( EditionRegistry $registry ): void {
		$edition = $registry->find( Ui::query_arg( 'edition' ) );
		$name    = null === $edition ? Ui::query_arg( 'name' ) : $edition->name;
		$main    = $registry->main()->name;
		$moved   = absint( Ui::query_arg( 'moved' ) );
		$trashed = absint( Ui::query_arg( 'trashed' ) );
		$terms   = absint( Ui::query_arg( 'terms' ) );
		$files   = null === $edition ? '' : sprintf( '%1$s (%2$s)', $edition->name, $edition->locale );
		$count   = absint( Ui::query_arg( 'count' ) );
		$failed  = absint( Ui::query_arg( 'failed' ) );

		Ui::result_notice(
			array(
				/* translators: %s: Language name. */
				'added'              => array( 'success', sprintf( __( 'Added %s. It stays hidden until you make it live.', 'sitechorus' ), $name ) ),
				'added_files_failed' => array( 'warning', self::added_files_failed_sentence( $name, $files ) ),
				/* translators: %s: Language name. */
				'saved'              => array( 'success', sprintf( __( 'Saved %s.', 'sitechorus' ), $name ) ),
				/* translators: %s: Language name. */
				'market_removed'     => array( 'success', sprintf( __( 'Removed the market details of %s.', 'sitechorus' ), $name ) ),
				/* translators: %s: Language name. */
				'launched'           => array( 'success', sprintf( __( '%s is live. Visitors can see it now.', 'sitechorus' ), $name ) ),
				/* translators: %s: Language name. */
				'hidden'             => array( 'success', sprintf( __( '%s is hidden. Only people who work on translations can see it.', 'sitechorus' ), $name ) ),
				'reordered'          => array( 'success', __( 'Saved the order of languages.', 'sitechorus' ) ),
				'offer_dismissed'    => array( 'success', __( 'Removed the offer from Needs attention. Its pages can still be translated again from Translations.', 'sitechorus' ) ),
				'nothing_to_dismiss' => array( 'success', __( 'Nothing to dismiss.', 'sitechorus' ) ),
				'installed'          => array( 'success', self::installed_sentence( $name, $count ) ),
				'install_failed'     => array( 'error', self::install_failed_sentence( $files, $failed ) ),
				'removed_moved'      => array(
					'success',
					0 === $moved
						/* translators: %s: Language name. */
						? sprintf( __( 'Removed %s.', 'sitechorus' ), $name )
						/* translators: 1: Language name, 2: Number of items, 3: Name of the main language. */
						: sprintf( _n( 'Removed %1$s. %2$s item moved to %3$s.', 'Removed %1$s. %2$s items moved to %3$s.', $moved, 'sitechorus' ), $name, number_format_i18n( $moved ), $main ),
				),
				'removed_deleted'    => array(
					'success',
					/* translators: 1: Language name, 2: Number of posts, 3: Number of terms. */
					sprintf( __( 'Removed %1$s. %2$s posts went to the trash and %3$s terms were deleted.', 'sitechorus' ), $name, number_format_i18n( $trashed ), number_format_i18n( $terms ) ),
				),
			)
		);
	}

	/**
	 * A language was added, but its language files could not be installed.
	 *
	 * @param string $name  Language name.
	 * @param string $files Language name and WordPress locale.
	 * @return string
	 */
	public static function added_files_failed_sentence( string $name, string $files ): string {
		/* translators: 1: Language name, 2: Language name and WordPress locale. */
		return sprintf( __( 'Added %1$s. It stays hidden until you make it live. WordPress\'s language files for %2$s could not be installed, so WordPress\'s own texts stay in English there. Install them again when WordPress.org answers.', 'sitechorus' ), $name, $files );
	}

	/**
	 * "Installed the French language files." or, after "Install all",
	 * "Installed the language files for 3 languages."
	 *
	 * @param string $name  Language name when one language was installed.
	 * @param int    $count Number of languages installed.
	 * @return string
	 */
	public static function installed_sentence( string $name, int $count ): string {
		if ( '' !== $name ) {
			/* translators: %s: Language name. */
			return sprintf( __( 'Installed the %s language files.', 'sitechorus' ), $name );
		}

		/* translators: %s: Number of languages. */
		return sprintf( _n( 'Installed the language files for %s language.', 'Installed the language files for %s languages.', max( 1, $count ), 'sitechorus' ), number_format_i18n( max( 1, $count ) ) );
	}

	/**
	 * Why language files are still missing after "Install" or "Install all".
	 *
	 * @param string $files  Language name and WordPress locale when one language failed.
	 * @param int    $failed Number of languages whose files could not be installed.
	 * @return string
	 */
	public static function install_failed_sentence( string $files, int $failed ): string {
		if ( '' !== $files ) {
			/* translators: %s: Language name and WordPress locale. */
			return sprintf( __( 'WordPress\'s language files for %s could not be installed. WordPress.org did not answer. Try again later.', 'sitechorus' ), $files );
		}

		/* translators: %s: Number of languages. */
		return sprintf( _n( 'The language files for %s language could not be installed. WordPress.org did not answer. Try again later.', 'The language files for %s languages could not be installed. WordPress.org did not answer. Try again later.', max( 1, $failed ), 'sitechorus' ), number_format_i18n( max( 1, $failed ) ) );
	}

	/**
	 * One notice for every language whose WordPress language files are
	 * missing, with "Install" or "Install all" when the person may install
	 * them. Rendered after the table and kept in place (`inline`), so the
	 * screen's own actions come first. Checks local files only, so no
	 * request leaves the site.
	 *
	 * @param EditionRegistry $registry Editions.
	 */
	private static function render_missing_files( EditionRegistry $registry ): void {
		$missing = SiteStatus::missing_files( $registry );

		if ( array() === $missing ) {
			return;
		}

		echo '<div class="notice notice-warning inline sitechorus-notice sitechorus-language-files"><p>' . esc_html( SiteStatus::missing_files_sentence( $missing ) ) . ' ';
		self::render_install_button( $missing );
		echo '</p></div>';
	}

	/**
	 * Tell people that readable language addresses such as /de/ need pretty
	 * permalinks. Until then, links name the language in an argument.
	 */
	private static function render_plain_permalinks(): void {
		if ( EditionUrls::is_pretty_structure( (string) get_option( 'permalink_structure' ) ) ) {
			return;
		}

		Ui::notice(
			'warning',
			__( 'Your site uses plain permalinks, so languages cannot have readable addresses such as /de/. Until you change that, links add the language at the end of the address. Choose any other permalink structure to give each language its own address.', 'sitechorus' ),
			current_user_can( 'manage_options' ) ? admin_url( 'options-permalink.php' ) : '',
			__( 'Open the permalink settings', 'sitechorus' )
		);
	}

	/**
	 * Address of this screen.
	 *
	 * @param array<string,string> $args Query arguments.
	 * @return string
	 */
	private static function url( array $args = array() ): string {
		return Screens::url( Screens::LANGUAGES, $args );
	}
}
