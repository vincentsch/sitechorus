<?php
/**
 * Forms of the Settings screen.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Support\ServiceError;

/**
 * What every tab of SiteChorus → Settings shares: one `POST` form per tab
 * with its own nonce and one filled "Save" at its end, the refusal of the
 * last save with the values the person sent (so nothing they typed is
 * lost), and fields that mark themselves with `aria-invalid` and repeat
 * the refusal's sentence under them. A refusal no field of the tab shows
 * is said above the Save. Cards that are actions rather than settings
 * (a source's "Test", tokens, disconnecting) keep their own buttons.
 * Every helper escapes what it prints.
 *
 * @phpstan-type Problem array{field:string,message:string}
 */
final class SettingsForm {

	/**
	 * Tab whose values are shown again in this request: its save was
	 * refused, or it asked for one more empty row.
	 *
	 * @var string
	 */
	private static string $card = '';

	/**
	 * The refusal.
	 *
	 * @var ServiceError|null
	 */
	private static ?ServiceError $error = null;

	/**
	 * Values the person sent with the refused save.
	 *
	 * @var array<string,mixed>
	 */
	private static array $submitted = array();

	/**
	 * Fields of the refusal shown at a field so far, by their path.
	 *
	 * @var array<string,bool>
	 */
	private static array $shown = array();

	/**
	 * Whether a helper here printed a field the tab's Save saves since the
	 * form opened: `input()` unless the field has a button of its own,
	 * `textarea()`, `select()`, `checkbox()` and `choices()`.
	 *
	 * @var bool
	 */
	private static bool $saves = false;

	/**
	 * Forget the last refusal, as a new request would.
	 */
	public static function reset(): void {
		self::$card      = '';
		self::$error     = null;
		self::$submitted = array();
		self::$shown     = array();
	}

	/**
	 * Remember a refused save.
	 *
	 * @param string              $card      Card.
	 * @param ServiceError        $error     Refusal.
	 * @param array<string,mixed> $submitted Values the person sent.
	 */
	public static function fail( string $card, ServiceError $error, array $submitted ): void {
		self::$card      = $card;
		self::$error     = $error;
		self::$submitted = $submitted;
		self::$shown     = array();
	}

	/**
	 * Whether a save was refused in this request.
	 *
	 * @return bool
	 */
	public static function failed(): bool {
		return null !== self::$error;
	}

	/**
	 * Show a tab again with the values the person sent, without saving
	 * them: after "Add a term" without JavaScript, or a source's "Test".
	 *
	 * @param string              $card      Tab.
	 * @param array<string,mixed> $submitted Values the person sent.
	 */
	public static function hold( string $card, array $submitted ): void {
		self::$card      = $card;
		self::$error     = null;
		self::$submitted = $submitted;
		self::$shown     = array();
	}

	/**
	 * The values sent with a tab's refused or held form, null when the tab
	 * shows the stored settings.
	 *
	 * @param string $card Tab.
	 * @return array<string,mixed>|null
	 */
	public static function submitted( string $card ): ?array {
		return '' !== self::$card && self::$card === $card ? self::$submitted : null;
	}

	/**
	 * Whether the posted form arrived whole. Its last field is
	 * `settings_complete`; a form cut off by the server's limit of fields
	 * (`max_input_vars`) lacks it and is refused rather than saved short,
	 * because the glossary and the roles replace their whole lists. The
	 * tab's handler checks the nonce and reads the field.
	 *
	 * @param string              $card      Tab.
	 * @param array<string,mixed> $submitted Values the person sent.
	 * @param bool                $whole     Whether `settings_complete` arrived.
	 * @return bool
	 */
	public static function complete( string $card, array $submitted, bool $whole ): bool {
		if ( $whole ) {
			return true;
		}

		self::fail(
			$card,
			ServiceError::invalid( 'sitechorus_invalid_setting', __( 'The settings arrived incomplete, so nothing was saved. Ask your host to raise the PHP setting max_input_vars.', 'sitechorus' ) ),
			$submitted
		);

		return false;
	}

	/**
	 * Save settings through the same service as `PATCH /settings`: on
	 * success the address of the tab with "Saved.", else null with the
	 * refusal remembered.
	 *
	 * @param string              $tab       Tab.
	 * @param array<string,mixed> $changes   Changes.
	 * @param array<string,mixed> $submitted Values the person sent, shown again after a refusal.
	 * @return string|null
	 */
	public static function save( string $tab, array $changes, array $submitted ): ?string {
		try {
			if ( array() !== $changes ) {
				( new SettingsService() )->update( Actor::current(), $changes );
			}
		} catch ( ServiceError $error ) {
			self::fail( $tab, $error, $submitted );

			return null;
		}

		return SettingsScreen::url(
			array(
				'tab'    => $tab,
				'notice' => 'saved',
			)
		);
	}

	/**
	 * The refusal's problems: `details.errors[]`, else the one field the
	 * refusal names, else the refusal alone. The next step, when there is
	 * one, follows the first problem's sentence.
	 *
	 * @param string $card Card.
	 * @return list<Problem>
	 */
	public static function problems( string $card ): array {
		if ( self::$card !== $card || null === self::$error ) {
			return array();
		}

		$details  = self::$error->details;
		$problems = array();

		foreach ( is_array( $details['errors'] ?? null ) ? $details['errors'] : array() as $problem ) {
			if ( is_array( $problem ) ) {
				$problems[] = array(
					'field'   => is_string( $problem['field'] ?? null ) ? $problem['field'] : '',
					'message' => is_string( $problem['message'] ?? null ) ? $problem['message'] : self::$error->getMessage(),
				);
			}
		}

		if ( array() === $problems ) {
			$problems[] = array(
				'field'   => is_string( $details['field'] ?? null ) ? $details['field'] : '',
				'message' => self::$error->getMessage(),
			);
		}

		$next = is_array( $details['next_step'] ?? null ) && is_string( $details['next_step']['text'] ?? null ) ? $details['next_step']['text'] : '';

		if ( '' !== $next && ! str_contains( $problems[0]['message'], $next ) ) {
			$problems[0]['message'] .= ' ' . $next;
		}

		return $problems;
	}

	/**
	 * The refusal's sentence for one field of a card, empty for none. The
	 * field counts as shown.
	 *
	 * @param string $card Card.
	 * @param string $path Field as the refusal names it, such as `glossary[2].term`.
	 * @return string
	 */
	public static function error( string $card, string $path ): string {
		$messages = array();

		foreach ( self::problems( $card ) as $problem ) {
			if ( $problem['field'] === $path ) {
				$messages[] = $problem['message'];
			}
		}

		if ( array() !== $messages ) {
			self::$shown[ $path ] = true;
		}

		return implode( ' ', array_unique( $messages ) );
	}

	/**
	 * The sentences of a card's refusal that no field showed.
	 *
	 * @param string $card Card.
	 * @return list<string>
	 */
	public static function unshown( string $card ): array {
		$messages = array();

		foreach ( self::problems( $card ) as $problem ) {
			if ( '' === $problem['field'] || ! isset( self::$shown[ $problem['field'] ] ) ) {
				$messages[] = $problem['message'];
			}
		}

		return array_values( array_unique( $messages ) );
	}

	/**
	 * Nonce field name of a tab's form.
	 *
	 * @param string $card Tab.
	 * @return string
	 */
	public static function nonce_field( string $card ): string {
		return 'sitechorus_settings_' . $card . '_nonce';
	}

	/**
	 * Nonce action of a tab's form.
	 *
	 * @param string $card Tab.
	 * @return string
	 */
	public static function nonce_action( string $card ): string {
		return 'sitechorus_settings_' . $card;
	}

	/**
	 * Answer a person who may not change settings with WordPress's usual
	 * "not allowed" page.
	 */
	public static function refuse(): void {
		wp_die( esc_html__( 'You do not have permission to change the SiteChorus settings.', 'sitechorus' ), '', array( 'response' => 403 ) );
	}

	/**
	 * Open a tab's form, with its nonce. The tab's cards go inside it.
	 *
	 * Pressing Enter in a field submits the form with its first submit
	 * button, and a card's action ("Test", "Add a term" without
	 * JavaScript) comes before the Save at the end. So the form starts
	 * with a Save of its own, hidden from sight, screen readers and the
	 * Tab key: Enter saves, as the visible Save does.
	 *
	 * @param string $tab Tab.
	 */
	public static function open( string $tab ): void {
		echo '<form method="post" action="' . esc_url( SettingsScreen::url( array( 'tab' => $tab ) ) ) . '" class="sc-stack sc-settings-form">';
		self::nonce( self::nonce_action( $tab ), self::nonce_field( $tab ) );
		echo '<button type="submit" class="screen-reader-text" name="sitechorus_save" value="1" tabindex="-1" aria-hidden="true" data-sitechorus-default-save>' . esc_html__( 'Save', 'sitechorus' ) . '</button>';
		self::$saves = false;
	}

	/**
	 * A nonce field without an ID, so several forms of a page can carry
	 * the same one, and the referer.
	 *
	 * @param string $action Nonce action.
	 * @param string $field  Nonce field name.
	 */
	public static function nonce( string $action, string $field ): void {
		echo '<input type="hidden" name="' . esc_attr( $field ) . '" value="' . esc_attr( wp_create_nonce( $action ) ) . '" />';
		wp_referer_field();
	}

	/**
	 * Close a tab's form: what the refusal said that no field showed, the
	 * tab's one filled "Save", and the field that tells the handler the
	 * form arrived whole. A tab whose cards may only say how things stand
	 * (Translation sources) passes `$only_with_fields`: its Save shows only
	 * once a helper here printed a field it saves, so a key with its own
	 * "Save key" or a card without fields brings no Save of its own.
	 *
	 * @param string $tab              Tab.
	 * @param bool   $only_with_fields Whether the Save needs a field to save.
	 */
	public static function close( string $tab, bool $only_with_fields = false ): void {
		self::unshown_callout( $tab );
		echo '<input type="hidden" name="settings_complete" value="1" />';

		if ( ! $only_with_fields || self::$saves ) {
			echo '<div class="sc-form-actions sc-settings-save"><button type="submit" class="button button-primary" name="sitechorus_save" value="1">' . esc_html__( 'Save', 'sitechorus' ) . '</button></div>';
		}

		echo '</form>';
	}

	/**
	 * The button that adds an empty row to a table ("Add a term", "Add a
	 * field"). With JavaScript it adds the row from a template and moves
	 * focus into it. Without it, a button with `$submit` sends the tab's
	 * form to be shown again with one more empty row; one without is
	 * hidden, for a table that always ends with an empty row.
	 *
	 * @param string $label    Label.
	 * @param string $template ID of the row template.
	 * @param string $rows     ID of the table the rows go to.
	 * @param string $submit   Name of the submit button without JavaScript, empty for none.
	 */
	public static function add_row_button( string $label, string $template, string $rows, string $submit = '' ): void {
		echo '<div class="sc-actions-bar">';

		if ( '' === $submit ) {
			echo '<button type="button" class="button" data-sitechorus-add-row="' . esc_attr( $template ) . '" data-sitechorus-rows-target="' . esc_attr( $rows ) . '" hidden>' . esc_html( $label ) . '</button>';
		} else {
			echo '<button type="submit" class="button" name="' . esc_attr( $submit ) . '" value="1" data-sitechorus-add-row="' . esc_attr( $template ) . '" data-sitechorus-rows-target="' . esc_attr( $rows ) . '">' . esc_html( $label ) . '</button>';
		}

		echo '</div>';
	}

	/**
	 * The refusal's sentences no field showed, as a callout.
	 *
	 * @param string $card Card.
	 */
	public static function unshown_callout( string $card ): void {
		$messages = self::unshown( $card );

		if ( array() !== $messages ) {
			echo '<div class="sc-callout sc-callout--bad" role="alert" data-sitechorus-card-error>';

			foreach ( $messages as $message ) {
				echo '<p>' . esc_html( $message ) . '</p>';
			}

			echo '</div>';
		}
	}

	/**
	 * A text field with its label, help and error.
	 *
	 * @param string              $name    Field name.
	 * @param string              $id      Field ID.
	 * @param string              $label   Label.
	 * @param string              $value   Value.
	 * @param array<string,mixed> $options `help`, `error`, `type`, `hidden_label` (label for screen readers only), `attributes` (more attributes, such as `placeholder`), `class` (classes of the wrapper), `lang` and `dir` of the value.
	 */
	public static function input( string $name, string $id, string $label, string $value, array $options = array() ): void {
		$help  = is_string( $options['help'] ?? null ) ? $options['help'] : '';
		$error = is_string( $options['error'] ?? null ) ? $options['error'] : '';
		$type  = is_string( $options['type'] ?? null ) ? $options['type'] : 'text';
		$class = is_string( $options['class'] ?? null ) ? $options['class'] : 'sc-field';
		$own   = is_array( $options['attributes'] ?? null ) && isset( $options['attributes']['data-sitechorus-own-button'] );

		self::$saves = self::$saves || ( 'hidden' !== $type && ! $own );

		echo '<div class="' . esc_attr( $class ) . '"><label class="' . esc_attr( true === ( $options['hidden_label'] ?? false ) ? 'screen-reader-text' : 'sc-label' ) . '" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
		echo '<input type="' . esc_attr( $type ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"';
		self::described( $id, $help, $error );

		foreach ( is_array( $options['attributes'] ?? null ) ? $options['attributes'] : array() as $attribute => $attribute_value ) {
			echo ' ' . esc_attr( (string) $attribute ) . '="' . esc_attr( (string) $attribute_value ) . '"';
		}

		echo ' />';
		Ui::field_messages( $id, $help, $error );
		echo '</div>';
	}

	/**
	 * A text area with its label, help and error that grows with its
	 * text (`field-sizing`, and the settings script where the browser
	 * lacks it), for texts of a few lines such as a language's
	 * instructions.
	 *
	 * @param string              $name    Field name.
	 * @param string              $id      Field ID.
	 * @param string              $label   Label.
	 * @param string              $value   Value.
	 * @param array<string,mixed> $options `help`, `error` and `attributes`, such as `maxlength`.
	 */
	public static function textarea( string $name, string $id, string $label, string $value, array $options = array() ): void {
		$help  = is_string( $options['help'] ?? null ) ? $options['help'] : '';
		$error = is_string( $options['error'] ?? null ) ? $options['error'] : '';

		self::$saves = true;

		echo '<div class="sc-field"><label class="sc-label" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
		echo '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" rows="2" class="sc-grow-text" data-sitechorus-grow';
		self::described( $id, $help, $error );

		foreach ( is_array( $options['attributes'] ?? null ) ? $options['attributes'] : array() as $attribute => $attribute_value ) {
			echo ' ' . esc_attr( (string) $attribute ) . '="' . esc_attr( (string) $attribute_value ) . '"';
		}

		echo '>' . esc_textarea( $value ) . '</textarea>';
		Ui::field_messages( $id, $help, $error );
		echo '</div>';
	}

	/**
	 * A select with its label, help and error.
	 *
	 * @param string               $name         Field name.
	 * @param string               $id           Field ID.
	 * @param string               $label        Label.
	 * @param array<string,string> $choices      Value to label.
	 * @param string               $selected     Selected value.
	 * @param string               $help         Help.
	 * @param string               $error        The refusal's sentence.
	 * @param bool                 $hidden_label Whether the label is for screen readers only, for a card whose title already says it.
	 */
	public static function select( string $name, string $id, string $label, array $choices, string $selected, string $help = '', string $error = '', bool $hidden_label = false ): void {
		self::$saves = true;

		echo '<div class="sc-field"><label class="' . esc_attr( $hidden_label ? 'screen-reader-text' : 'sc-label' ) . '" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
		echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"';
		self::described( $id, $help, $error );
		echo '>';

		foreach ( $choices as $value => $choice ) {
			echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( $selected, (string) $value, false ) . '>' . esc_html( $choice ) . '</option>';
		}

		echo '</select>';
		Ui::field_messages( $id, $help, $error );
		echo '</div>';
	}

	/**
	 * A checkbox with its label, help and error.
	 *
	 * @param string $name    Field name.
	 * @param string $id      Field ID.
	 * @param string $label   Label.
	 * @param bool   $checked Whether it is checked.
	 * @param string $help    Help.
	 * @param string $error   The refusal's sentence.
	 */
	public static function checkbox( string $name, string $id, string $label, bool $checked, string $help = '', string $error = '' ): void {
		self::$saves = true;

		echo '<div class="sc-field sc-check"><label for="' . esc_attr( $id ) . '"><input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="1"' . checked( $checked, true, false );
		self::described( $id, $help, $error );
		echo ' /> ' . esc_html( $label ) . '</label>';
		Ui::field_messages( $id, $help, $error );
		echo '</div>';
	}

	/**
	 * Choice cards (radios as cards) whose radios carry the refusal.
	 *
	 * @param string                                              $name     Field name.
	 * @param string                                              $legend   Name of the group.
	 * @param list<array{value:string,title:string,help?:string}> $choices Choices.
	 * @param string                                              $selected Selected value.
	 * @param string                                              $help     Help under the group.
	 * @param string                                              $error    The refusal's sentence.
	 * @param string                                              $id       ID of the group, which its radios' IDs start with; by default made from the name.
	 */
	public static function choices( string $name, string $legend, array $choices, string $selected, string $help = '', string $error = '', string $id = '' ): void {
		$id = '' === $id ? 'sitechorus-' . str_replace( '_', '-', $name ) : $id;

		self::$saves = true;

		echo '<fieldset class="sc-choices"><legend class="screen-reader-text">' . esc_html( $legend ) . '</legend>';

		foreach ( $choices as $choice ) {
			$choice_id = $id . '-' . sanitize_html_class( $choice['value'] );

			echo '<label class="sc-choice" for="' . esc_attr( $choice_id ) . '"><input type="radio" id="' . esc_attr( $choice_id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $choice['value'] ) . '"' . checked( $selected, $choice['value'], false );
			self::described( $id, $help, $error );
			echo ' /><span><b>' . esc_html( $choice['title'] ) . '</b>';

			if ( '' !== ( $choice['help'] ?? '' ) ) {
				echo '<span class="sc-choice-help">' . esc_html( (string) $choice['help'] ) . '</span>';
			}

			echo '</span></label>';
		}

		echo '</fieldset>';
		Ui::field_messages( $id, $help, $error );
	}

	/**
	 * `aria-invalid` and `aria-describedby` of a field.
	 *
	 * @param string $id    Field ID.
	 * @param string $help  Help.
	 * @param string $error The refusal's sentence.
	 */
	public static function described( string $id, string $help, string $error ): void {
		$described = array_filter( array( '' === $error ? '' : $id . '-error', '' === $help ? '' : $id . '-help' ) );

		if ( '' !== $error ) {
			echo ' aria-invalid="true"';
		}

		if ( array() !== $described ) {
			echo ' aria-describedby="' . esc_attr( implode( ' ', $described ) ) . '"';
		}
	}

	/**
	 * A field's ID from its parts: `sitechorus-glossary-2-term`.
	 *
	 * @param string ...$parts Parts.
	 * @return string
	 */
	public static function id( string ...$parts ): string {
		return 'sitechorus-' . implode( '-', array_map( static fn ( string $part ): string => sanitize_html_class( str_replace( array( '_', '.' ), '-', $part ) ), $parts ) );
	}
}
