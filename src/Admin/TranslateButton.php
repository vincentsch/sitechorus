<?php
/**
 * The one "Translate" button of the admin.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

/**
 * Every "Translate" button (the setup checklist's step, the Overview's
 * Translate card and coverage table, the Translations screen's header,
 * chips and rows, the Job screen's retries) comes from here, so they all
 * open the same Translate dialog with the same estimate (`ux.md` 5.4).
 *
 * The button is a link to the dialog's page
 * (`sitechorus-translations&view=translate&…`), which works without
 * JavaScript. With JavaScript, `data-sitechorus-translate` carries the
 * selection and the languages, and the Translate dialog opens in place.
 */
final class TranslateButton {

	/**
	 * The button's markup, for `wp_kses()` where it is printed.
	 */
	public const ALLOWED_HTML = array(
		'a'    => array(
			'class'                     => true,
			'href'                      => true,
			'data-sitechorus-translate' => true,
			'aria-haspopup'             => true,
		),
		'span' => array( 'class' => true ),
	);

	/**
	 * The button that opens the Translate dialog with a request.
	 *
	 * @param string           $label   Label naming the result, such as "Translate".
	 * @param TranslateRequest $request What to translate, into which languages.
	 * @param string           $style   `primary`, `secondary` or `link`.
	 * @param string           $title   The one item's title, for the dialog's first sentence; empty for none.
	 * @param string           $subject Screen-reader text naming what the button is about; empty for none.
	 * @param string           $change  Address of the list behind the dialog's "Change" link; empty for none.
	 */
	public static function render( string $label, TranslateRequest $request, string $style = 'primary', string $title = '', string $subject = '', string $change = '' ): void {
		echo wp_kses( self::markup( $label, $request, $style, $title, $subject, $change ), self::ALLOWED_HTML );
	}

	/**
	 * The button's markup, escaped, for places that return HTML (row actions).
	 *
	 * @param string           $label   Label naming the result, such as "Translate".
	 * @param TranslateRequest $request What to translate, into which languages.
	 * @param string           $style   `primary`, `secondary` or `link`.
	 * @param string           $title   The one item's title, for the dialog's first sentence; empty for none.
	 * @param string           $subject Screen-reader text naming what the button is about; empty for none.
	 * @param string           $change  Address of the list behind the dialog's "Change" link; empty for none.
	 * @return string
	 */
	public static function markup( string $label, TranslateRequest $request, string $style = 'primary', string $title = '', string $subject = '', string $change = '' ): string {
		$class = match ( $style ) {
			'primary' => 'button button-primary',
			'link'    => '',
			default   => 'button',
		};

		$html = '<a' . ( '' === $class ? '' : ' class="' . esc_attr( $class ) . '"' ) . ' href="' . esc_url( $request->url() ) . '" data-sitechorus-translate="' . esc_attr( (string) wp_json_encode( $request->dialog_data( $title, $change ) ) ) . '" aria-haspopup="dialog">' . esc_html( $label );

		if ( '' !== $subject ) {
			$html .= '<span class="screen-reader-text"> ' . esc_html( $subject ) . '</span>';
		}

		return $html . '</a>';
	}
}
