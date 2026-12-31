<?php
/**
 * Settings → General.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Settings\Settings;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Sources\TranslationNotes;

/**
 * The General tab: "Who can translate" (`roles`), "Translation notes"
 * (`translation_notes`: per language the form of address, where its readers
 * live, measurements, facts that hold in one country, the instructions and
 * the lines they make) and the "Glossary" (`glossary`), in one form with
 * one Save. The glossary is not paginated: `PATCH /settings` replaces the
 * whole glossary, so the form always shows and posts every term (at most
 * 500). Empty rows are dropped before the change. "Add a term" adds an
 * empty row; without JavaScript it shows the tab again with one, keeping
 * everything the person typed.
 */
final class SettingsGeneral {

	public const TAB = 'general';

	/**
	 * Handle the tab's form: save it, or show it again with one more empty
	 * glossary row. The nonce and the capability are checked before the
	 * form is read.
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

		$changes = array();

		// Who can translate: the whole table, each listed role with both rights.
		if ( isset( $_POST['roles_listed'] ) && is_array( $_POST['roles_listed'] ) ) {
			$listed = array_map( 'sanitize_text_field', wp_unslash( $_POST['roles_listed'] ) );
			$posted = isset( $_POST['roles'] ) && is_array( $_POST['roles'] ) ? map_deep( wp_unslash( $_POST['roles'] ), 'sanitize_text_field' ) : array();
			$roles  = array();

			foreach ( $listed as $role ) {
				$given          = is_array( $posted ) && is_array( $posted[ $role ] ?? null ) ? $posted[ $role ] : array();
				$roles[ $role ] = array(
					'translate' => isset( $given['translate'] ),
					'manage'    => isset( $given['manage'] ),
				);
			}

			$changes['roles'] = $roles;
		}

		// Translation notes: every language other than the main one, as one object.
		// "Where your readers live" posts its choice (`readers_where`) and the place; an empty place goes to the service, which refuses it at the field.
		if ( isset( $_POST['translation_notes'] ) && is_array( $_POST['translation_notes'] ) ) {
			$posted = map_deep( wp_unslash( $_POST['translation_notes'] ), 'sanitize_text_field' );
			$notes  = array();

			foreach ( is_array( $posted ) ? $posted : array() as $edition => $note ) {
				$note  = is_array( $note ) ? $note : array();
				$entry = array(
					'form_of_address' => is_string( $note['form_of_address'] ?? null ) ? $note['form_of_address'] : 'default',
					'instructions'    => is_string( $note['instructions'] ?? null ) ? trim( $note['instructions'] ) : '',
				);
				$where = $note['readers_where'] ?? null;

				if ( 'everywhere' === $where ) {
					$entry['readers'] = Settings::READERS_EVERYWHERE;
				} elseif ( 'place' === $where ) {
					$entry['readers'] = is_string( $note['readers'] ?? null ) ? trim( $note['readers'] ) : '';
				}

				foreach ( array( 'measurements', 'local_facts' ) as $choice ) {
					if ( is_string( $note[ $choice ] ?? null ) ) {
						$entry[ $choice ] = $note[ $choice ];
					}
				}

				$notes[ (string) $edition ] = $entry;
			}//end foreach

			// The main language has no group here (its notes are set through the API), and a change replaces the whole object, so its stored notes go along as they are.
			$main   = ( new EditionRegistry() )->main()->id;
			$stored = ( new SettingsStore() )->get()->translation_notes;

			if ( isset( $stored[ $main ] ) && ! isset( $notes[ $main ] ) ) {
				$notes[ $main ] = $stored[ $main ];
			}

			$changes['translation_notes'] = $notes;
		}//end if

		// The glossary: every row that is not empty, as the whole new glossary.
		$rows    = isset( $_POST['glossary'] ) && is_array( $_POST['glossary'] ) ? map_deep( wp_unslash( $_POST['glossary'] ), 'sanitize_text_field' ) : array();
		$entries = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$term         = is_string( $row['term'] ?? null ) ? trim( $row['term'] ) : '';
			$note         = is_string( $row['note'] ?? null ) ? trim( $row['note'] ) : '';
			$translations = array();

			foreach ( is_array( $row['translations'] ?? null ) ? $row['translations'] : array() as $edition => $text ) {
				$text = is_string( $text ) ? trim( $text ) : '';

				if ( '' !== $text ) {
					$translations[ (string) $edition ] = $text;
				}
			}

			if ( '' === $term && array() === $translations && '' === $note ) {
				continue;
			}

			$entries[] = array(
				'term'         => $term,
				'translations' => $translations,
				'note'         => $note,
			);
		}//end foreach

		$changes['glossary'] = $entries;

		if ( isset( $_POST['sitechorus_add_term'] ) ) {
			SettingsForm::hold( self::TAB, $changes + array( 'add_term' => true ) );

			return null;
		}

		if ( ! SettingsForm::complete( self::TAB, $changes, isset( $_POST['settings_complete'] ) ) ) {
			return null;
		}

		return SettingsForm::save( self::TAB, $changes, $changes );
	}

	/**
	 * Render the tab.
	 */
	public static function render(): void {
		$settings = ( new SettingsService() )->get( Actor::current() );
		$registry = new EditionRegistry();
		$others   = array_values( array_filter( $registry->all(), static fn ( Edition $edition ): bool => $edition->id !== $registry->main()->id ) );

		SettingsForm::open( self::TAB );
		self::render_roles( $settings );
		self::render_notes( $settings, $registry->main(), $others );
		self::render_glossary( $settings, $others );
		SettingsForm::close( self::TAB );
	}

	/**
	 * "Who can translate": a role per row with "Translate" and "Manage
	 * languages and settings".
	 *
	 * @param array<string,mixed> $settings Settings as `GET /settings` returns them.
	 */
	private static function render_roles( array $settings ): void {
		$submitted = SettingsForm::submitted( self::TAB );
		$rights    = is_array( $submitted['roles'] ?? null ) ? $submitted['roles'] : (array) ( $settings['roles'] ?? array() );
		$names     = wp_roles()->role_names;
		$columns   = array(
			'translate' => __( 'Translate', 'sitechorus' ),
			'manage'    => __( 'Manage languages and settings', 'sitechorus' ),
		);

		Ui::card_start( __( 'Who can translate', 'sitechorus' ), 'sitechorus-settings-roles-title' );
		echo '<p class="sc-card-intro sc-muted">' . esc_html__( 'People who translate can create and update translations and start runs. Managing adds languages, sources and settings. Editing a page still needs the usual rights for that page.', 'sitechorus' ) . '</p>';
		Ui::table_start(
			array(
				array( 'label' => __( 'Role', 'sitechorus' ) ),
				array( 'label' => $columns['translate'] ),
				array( 'label' => $columns['manage'] ),
			),
			__( 'Who can translate', 'sitechorus' )
		);

		foreach ( $rights as $role => $granted ) {
			$role    = (string) $role;
			$granted = is_array( $granted ) ? $granted : array();
			$name    = translate_user_role( (string) ( $names[ $role ] ?? $role ) );
			$problem = SettingsForm::error( self::TAB, 'roles.' . $role );

			echo '<tr>';
			Ui::cell_start( __( 'Role', 'sitechorus' ) );
			echo '<strong>' . esc_html( $name ) . '</strong><input type="hidden" name="roles_listed[]" value="' . esc_attr( $role ) . '" />';

			if ( '' !== $problem ) {
				echo '<p class="sc-error">' . esc_html( $problem ) . '</p>';
			}

			echo '</td>';

			foreach ( $columns as $right => $label ) {
				$id    = SettingsForm::id( 'roles', $role, $right );
				$error = SettingsForm::error( self::TAB, 'roles.' . $role . '.' . $right );

				Ui::cell_start( $label );
				echo '<label for="' . esc_attr( $id ) . '"><input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( 'roles[' . $role . '][' . $right . ']' ) . '" value="1"' . checked( true === ( $granted[ $right ] ?? false ), true, false );
				SettingsForm::described( $id, '', $error );
				/* translators: 1: What the right allows, such as "Translate", 2: Role name, such as "Editor". */
				echo ' /><span class="screen-reader-text">' . esc_html( sprintf( __( '%1$s: %2$s', 'sitechorus' ), $label, $name ) ) . '</span></label>';
				Ui::field_messages( $id, '', $error );
				echo '</td>';
			}

			echo '</tr>';
		}//end foreach

		Ui::table_end();
		Ui::card_end();
	}

	/**
	 * "Translation notes": per language other than the main one, the form of
	 * address, where the readers live, how to write measurements and facts
	 * that hold in one country, the instructions, and in a closed
	 * disclosure the saved lines every translation source gets. Each
	 * language's group has the ID `sitechorus-notes-<id>`, which the
	 * language's own page links to.
	 *
	 * @param array<string,mixed> $settings Settings as `GET /settings` returns them.
	 * @param Edition             $main     Main language.
	 * @param array               $others Other languages.
	 * @phpstan-param list<Edition> $others
	 */
	private static function render_notes( array $settings, Edition $main, array $others ): void {
		$submitted = SettingsForm::submitted( self::TAB );
		$saved     = (array) ( $settings['translation_notes'] ?? array() );
		$notes     = is_array( $submitted['translation_notes'] ?? null ) ? $submitted['translation_notes'] : $saved;

		Ui::padded_card_start( __( 'Translation notes', 'sitechorus' ), 'sitechorus-settings-notes-title' );

		if ( array() === $others ) {
			self::no_languages( __( 'Each language you add gets its form of address, its readers and instructions here.', 'sitechorus' ) );
			Ui::card_end();
			return;
		}

		echo '<div class="sc-stack">';

		foreach ( $others as $edition ) {
			$note = is_array( $notes[ $edition->id ] ?? null ) ? $notes[ $edition->id ] : array();
			$base = 'translation_notes.' . $edition->id;
			$name = 'translation_notes[' . $edition->id . ']';

			echo '<fieldset class="sc-settings-group" id="' . esc_attr( 'sitechorus-notes-' . $edition->id ) . '"><legend class="sc-label">' . esc_html( $edition->name ) . '</legend>';

			$problem = SettingsForm::error( self::TAB, $base );

			if ( '' !== $problem ) {
				echo '<p class="sc-error">' . esc_html( $problem ) . '</p>';
			}

			echo '<div class="sc-settings-pair">';
			SettingsForm::select(
				$name . '[form_of_address]',
				SettingsForm::id( 'notes', $edition->id, 'form' ),
				__( 'Form of address', 'sitechorus' ),
				array(
					'default'  => __( 'Default', 'sitechorus' ),
					'formal'   => __( 'Formal', 'sitechorus' ),
					'informal' => __( 'Informal', 'sitechorus' ),
				),
				is_string( $note['form_of_address'] ?? null ) ? $note['form_of_address'] : 'default',
				'',
				SettingsForm::error( self::TAB, $base . '.form_of_address' )
			);
			echo '</div>';

			self::render_readers( $edition, $note, $name, $base );

			echo '<div class="sc-field"><span class="sc-label" aria-hidden="true">' . esc_html__( 'Measurements', 'sitechorus' ) . '</span>';
			SettingsForm::choices(
				$name . '[measurements]',
				__( 'Measurements', 'sitechorus' ),
				array(
					array(
						'value' => 'original_first',
						'title' => __( 'Keep the original\'s values and add your readers\' units in brackets', 'sitechorus' ),
					),
					array(
						'value' => 'readers_first',
						'title' => __( 'Use your readers\' units and keep the original\'s values in brackets', 'sitechorus' ),
					),
					array(
						'value' => 'as_written',
						'title' => __( 'Keep them as the original writes them', 'sitechorus' ),
					),
				),
				in_array( $note['measurements'] ?? null, Settings::MEASUREMENTS, true ) ? (string) $note['measurements'] : Settings::MEASUREMENTS[0],
				__( 'Doses, lab values and nutrients are never converted unless your instructions ask for it.', 'sitechorus' ),
				SettingsForm::error( self::TAB, $base . '.measurements' ),
				SettingsForm::id( 'notes', $edition->id, 'measurements' )
			);
			echo '</div>';

			echo '<div class="sc-field"><span class="sc-label" aria-hidden="true">' . esc_html__( 'Facts that hold in one country', 'sitechorus' ) . '</span>';
			SettingsForm::choices(
				$name . '[local_facts]',
				__( 'Facts that hold in one country', 'sitechorus' ),
				array(
					array(
						'value' => 'explain',
						'title' => __( 'Say which country they apply to, with a short hint for readers elsewhere', 'sitechorus' ),
					),
					array(
						'value' => 'keep',
						'title' => __( 'Keep them as the original states them', 'sitechorus' ),
					),
				),
				in_array( $note['local_facts'] ?? null, Settings::LOCAL_FACTS, true ) ? (string) $note['local_facts'] : Settings::LOCAL_FACTS[0],
				__( 'Such as laws, health insurance, public offices, phone numbers and prices.', 'sitechorus' ),
				SettingsForm::error( self::TAB, $base . '.local_facts' ),
				SettingsForm::id( 'notes', $edition->id, 'local-facts' )
			);
			echo '</div>';

			// Up to 1,000 characters: a field that grows with the text, so a long note reads whole.
			SettingsForm::textarea(
				$name . '[instructions]',
				SettingsForm::id( 'notes', $edition->id, 'instructions' ),
				__( 'Instructions', 'sitechorus' ),
				is_string( $note['instructions'] ?? null ) ? $note['instructions'] : '',
				array(
					/* translators: %s: Main language name, such as "German". */
					'help'       => sprintf( __( 'Sent to every translation source that takes instructions, with each run, for example: Keep product names in %s.', 'sitechorus' ), $main->name ),
					'error'      => SettingsForm::error( self::TAB, $base . '.instructions' ),
					'attributes' => array( 'maxlength' => (string) Settings::INSTRUCTIONS_LIMIT ),
				)
			);

			// What the saved notes ask, also after a refused save, which saved nothing.
			$stored = is_array( $saved[ $edition->id ] ?? null ) ? $saved[ $edition->id ] : Settings::default_note();

			Ui::disclosure_start( 'notes-lines-' . $edition->id, __( 'What SiteChorus asks the translator', 'sitechorus' ) );
			self::render_lines( TranslationNotes::lines( $stored, $edition ) );
			/* translators: %s: Language name, such as "English". */
			echo '<p class="sc-help">' . esc_html( sprintf( __( 'Translation sources get these lines in English with every part they translate into %s.', 'sitechorus' ), $edition->name ) ) . '</p>';
			Ui::disclosure_end();
			echo '</fieldset>';
		}//end foreach

		echo '</div>';
		Ui::card_end();
	}

	/**
	 * "Where your readers live": in many countries, or mainly in one country
	 * or region, whose field is filled in with the language's default place
	 * (`TranslationNotes::default_readers()`): its market's country when it
	 * has market details of its own, else the region its tag names. Saved
	 * unchanged, that place is the default and is stored as absent.
	 *
	 * @param Edition             $edition Language.
	 * @param array<string,mixed> $note    Its note as saved or as the refused form posted it.
	 * @param string              $name    Field name of the note, `translation_notes[<id>]`.
	 * @param string              $base    Field path of the note, `translation_notes.<id>`.
	 */
	private static function render_readers( Edition $edition, array $note, string $name, string $base ): void {
		$default = TranslationNotes::default_readers( $edition );
		$readers = is_string( $note['readers'] ?? null ) ? $note['readers'] : $default;
		$where   = Settings::READERS_EVERYWHERE === $readers ? 'everywhere' : 'place';
		$place   = 'place' === $where ? $readers : ( Settings::READERS_EVERYWHERE === $default ? '' : $default );

		// The place's field shows only while "Mainly in one country or region" is chosen (admin.css, also without JavaScript).
		echo '<div class="sc-field sc-readers"><span class="sc-label" aria-hidden="true">' . esc_html__( 'Where your readers live', 'sitechorus' ) . '</span>';
		SettingsForm::choices(
			$name . '[readers_where]',
			__( 'Where your readers live', 'sitechorus' ),
			array(
				array(
					'value' => 'everywhere',
					'title' => __( 'In many countries', 'sitechorus' ),
				),
				array(
					'value' => 'place',
					'title' => __( 'Mainly in one country or region', 'sitechorus' ),
				),
			),
			$where,
			__( 'Translation sources write for the readers you name here.', 'sitechorus' ),
			'',
			SettingsForm::id( 'notes', $edition->id, 'readers-where' )
		);
		SettingsForm::input(
			$name . '[readers]',
			SettingsForm::id( 'notes', $edition->id, 'readers' ),
			__( 'Country or region', 'sitechorus' ),
			$place,
			array(
				'error'      => SettingsForm::error( self::TAB, $base . '.readers' ),
				'class'      => 'sc-field sc-readers-place',
				'attributes' => array( 'maxlength' => (string) Settings::READERS_PLACE_LIMIT ),
			)
		);
		echo '</div>';
	}

	/**
	 * The lines every translation source gets, as a list in English.
	 *
	 * @param array $lines Lines.
	 * @phpstan-param list<string> $lines
	 */
	public static function render_lines( array $lines ): void {
		echo '<ul class="sc-settings-list sc-translator-lines" lang="en">';

		foreach ( $lines as $line ) {
			echo '<li>' . esc_html( $line ) . '</li>';
		}

		echo '</ul>';
	}

	/**
	 * The glossary: every term in one table with a column per language and
	 * a note, the empty row "Add a term" asked for without JavaScript, and
	 * the template the button adds rows from with it. No blank rows
	 * otherwise.
	 *
	 * @param array<string,mixed> $settings Settings as `GET /settings` returns them.
	 * @param array               $others Languages other than the main one.
	 * @phpstan-param list<Edition> $others
	 */
	private static function render_glossary( array $settings, array $others ): void {
		$submitted = SettingsForm::submitted( self::TAB );
		$entries   = is_array( $submitted['glossary'] ?? null ) ? $submitted['glossary'] : ( is_array( $settings['glossary'] ?? null ) ? $settings['glossary'] : array() );
		$entries   = array_values( $entries );
		$count     = count( $entries );
		$columns   = array( array( 'label' => __( 'Term', 'sitechorus' ) ) );

		foreach ( $others as $edition ) {
			$columns[] = array( 'label' => $edition->name );
		}

		$columns[] = array( 'label' => __( 'Note', 'sitechorus' ) );

		Ui::card_start(
			__( 'Glossary', 'sitechorus' ),
			'sitechorus-settings-glossary-title',
			'',
			'',
			'',
			/* translators: %s: Number of terms. */
			sprintf( _n( '%s term', '%s terms', $count, 'sitechorus' ), number_format_i18n( $count ) )
		);
		echo '<p class="sc-card-intro sc-muted">' . esc_html__( 'Terms that must always be translated the same way. Sources that support a glossary get them.', 'sitechorus' ) . '</p>';

		$empty  = true === ( $submitted['add_term'] ?? false ) ? 1 : 0;
		$fields = ( $count + $empty ) * count( $columns ) + count( wp_roles()->role_names ) * 3 + count( $others ) * 6 + 10;
		$limit  = (int) ini_get( 'max_input_vars' );

		if ( $limit > 0 && $fields > $limit ) {
			echo '<div class="sc-card-body">';
			/* translators: %s: Number of form fields. */
			Ui::callout( 'warn', sprintf( __( 'This glossary has more fields than this server accepts in one form. Ask your host to raise the PHP setting max_input_vars to at least %s.', 'sitechorus' ), number_format_i18n( $fields ) ) );
			echo '</div>';
		}

		if ( 0 === $count + $empty ) {
			echo '<p class="sc-card-body sc-muted" data-sitechorus-rows-empty="sitechorus-glossary-rows">' . esc_html__( 'No terms yet.', 'sitechorus' ) . '</p>';
		}

		Ui::table_start(
			$columns,
			__( 'Glossary', 'sitechorus' ),
			true,
			array(
				'id'                       => 'sitechorus-glossary-rows',
				'data-sitechorus-next-row' => (string) ( $count + $empty ),
			) + ( 0 === $count + $empty ? array( 'hidden' => 'hidden' ) : array() )
		);

		foreach ( $entries as $index => $entry ) {
			self::glossary_row( (string) $index, is_array( $entry ) ? $entry : array(), $others );
		}

		if ( $empty > 0 ) {
			self::glossary_row( (string) $count, array(), $others, true );
		}

		Ui::table_end();

		echo '<template id="sitechorus-glossary-template">';
		self::glossary_row( 'ROWINDEX', array(), $others );
		echo '</template>';

		SettingsForm::add_row_button( __( 'Add a term', 'sitechorus' ), 'sitechorus-glossary-template', 'sitechorus-glossary-rows', 'sitechorus_add_term' );
		Ui::card_end();
	}

	/**
	 * One glossary row.
	 *
	 * @param string              $index  Row index, or `ROWINDEX` in the template.
	 * @param array<string,mixed> $entry  Entry.
	 * @param array               $others Languages other than the main one.
	 * @phpstan-param list<Edition> $others
	 * @param bool                $focus  Whether the term field takes the focus (the row "Add a term" added without JavaScript).
	 */
	private static function glossary_row( string $index, array $entry, array $others, bool $focus = false ): void {
		$path         = 'glossary[' . $index . ']';
		$translations = (array) ( $entry['translations'] ?? array() );

		echo '<tr data-sitechorus-settings-row>';
		self::glossary_cell( __( 'Term', 'sitechorus' ), $path . '[term]', SettingsForm::id( 'glossary', $index, 'term' ), is_string( $entry['term'] ?? null ) ? $entry['term'] : '', SettingsForm::error( self::TAB, $path . '.term' ), null, $focus );

		foreach ( $others as $edition ) {
			self::glossary_cell(
				$edition->name,
				$path . '[translations][' . $edition->id . ']',
				SettingsForm::id( 'glossary', $index, $edition->id ),
				is_string( $translations[ $edition->id ] ?? null ) ? $translations[ $edition->id ] : '',
				SettingsForm::error( self::TAB, $path . '.translations.' . $edition->id ),
				$edition
			);
		}

		self::glossary_cell( __( 'Note', 'sitechorus' ), $path . '[note]', SettingsForm::id( 'glossary', $index, 'note' ), is_string( $entry['note'] ?? null ) ? $entry['note'] : '', trim( SettingsForm::error( self::TAB, $path . '.note' ) . ' ' . SettingsForm::error( self::TAB, $path ) ) );
		echo '</tr>';
	}

	/**
	 * One cell of a glossary row.
	 *
	 * @param string       $label   Column label.
	 * @param string       $name    Field name.
	 * @param string       $id      Field ID.
	 * @param string       $value   Value.
	 * @param string       $error   The refusal's sentence.
	 * @param Edition|null $edition Language of the value, for `lang` and `dir`.
	 * @param bool         $focus   Whether the field takes the focus when the page opens.
	 */
	private static function glossary_cell( string $label, string $name, string $id, string $value, string $error, ?Edition $edition = null, bool $focus = false ): void {
		$attributes = array( 'maxlength' => '500' );

		if ( $focus ) {
			$attributes['autofocus'] = 'autofocus';
		}

		if ( null !== $edition ) {
			$attributes['lang'] = $edition->language;
			$attributes['dir']  = $edition->direction;
		}

		Ui::cell_start( $label );
		SettingsForm::input(
			$name,
			$id,
			$label,
			$value,
			array(
				'hidden_label' => true,
				'error'        => $error,
				'attributes'   => $attributes,
				'class'        => 'sc-field sc-cell-field',
			)
		);
		echo '</td>';
	}

	/**
	 * The empty state of a card that needs a second language.
	 *
	 * @param string $sentence What appears here once there is one.
	 */
	public static function no_languages( string $sentence ): void {
		Ui::empty_state(
			__( 'Add a language first.', 'sitechorus' ),
			$sentence,
			current_user_can( Capabilities::MANAGE ) ? Screens::url( Screens::LANGUAGES, array( 'view' => 'add' ) ) : '',
			__( 'Add a language', 'sitechorus' ),
			false,
			true
		);
	}
}
