/**
 * Settings and the profile page with JavaScript. Without it every tab
 * still works: a new personal access token sits in a read-only field the
 * person selects and copies, "Add a term" sends the form to be shown again
 * with one empty row, and the custom fields always end with an empty row.
 *
 * - "Copy" (`data-sitechorus-copy`, the ID of the token's field) puts the
 *   new token on the clipboard and announces "Copied."; the token is read
 *   from its field, so it is in the page once. The field is selected when
 *   the page opens.
 * - "Add a term" and "Add a field" (`data-sitechorus-add-row`, the ID of a
 *   row template, and `data-sitechorus-rows-target`, the ID of the table)
 *   add an empty row from the template with a fresh index in place of
 *   `ROWINDEX`, show the table when it was empty, and move focus into it.
 *   A button that submits without JavaScript stops submitting.
 */
import { __ } from '@wordpress/i18n';

/**
 * What a row template has in place of its index.
 */
export const ROW_INDEX = 'ROWINDEX';

/**
 * Attributes that carry a row's index.
 */
const INDEXED = [ 'id', 'name', 'for', 'aria-describedby', 'aria-labelledby' ];

/**
 * Copies the text of a field to the clipboard: through the Clipboard API
 * when the browser offers it, else by selecting the field and copying.
 *
 * @param {HTMLInputElement} field The field.
 * @return {Promise<boolean>} Whether it was copied.
 */
export async function copyField( field ) {
	const clipboard =
		typeof window.navigator !== 'undefined'
			? window.navigator.clipboard
			: null;

	if ( clipboard && typeof clipboard.writeText === 'function' ) {
		try {
			await clipboard.writeText( field.value );
			return true;
		} catch {
			// Fall back to selecting and copying.
		}
	}

	field.focus();
	field.select();

	try {
		return field.ownerDocument.execCommand( 'copy' );
	} catch {
		return false;
	}
}

/**
 * Adds an empty row from a template to a table, with the table's next
 * index in place of `ROWINDEX`.
 *
 * @param {HTMLElement} button The button that adds the row.
 * @return {HTMLTableRowElement|null} The new row, null without a template or table.
 */
export function addRow( button ) {
	const doc = button.ownerDocument;
	const template = doc.getElementById(
		button.getAttribute( 'data-sitechorus-add-row' )
	);
	const table = doc.getElementById(
		button.getAttribute( 'data-sitechorus-rows-target' )
	);

	if ( ! template || ! table || ! template.content ) {
		return null;
	}

	const body =
		table.tBodies && table.tBodies[ 0 ] ? table.tBodies[ 0 ] : table;
	const next = parseInt(
		table.getAttribute( 'data-sitechorus-next-row' ),
		10
	);
	const index = Number.isNaN( next ) ? body.rows.length : next;
	const fragment = template.content.cloneNode( true );

	fragment.querySelectorAll( '*' ).forEach( ( element ) => {
		INDEXED.forEach( ( attribute ) => {
			const value = element.getAttribute( attribute );
			if ( value && value.includes( ROW_INDEX ) ) {
				element.setAttribute(
					attribute,
					value.split( ROW_INDEX ).join( String( index ) )
				);
			}
		} );
	} );

	const row = fragment.querySelector( 'tr' );
	body.appendChild( fragment );
	table.setAttribute( 'data-sitechorus-next-row', String( index + 1 ) );
	table.hidden = false;
	doc.querySelectorAll(
		`[data-sitechorus-rows-empty="${ table.id }"]`
	).forEach( ( empty ) => empty.remove() );

	const field = row
		? row.querySelector( 'input:not([type="hidden"]), select, textarea' )
		: null;
	if ( field ) {
		field.focus();
	}

	return row;
}

/**
 * Makes a text area as tall as its text, for browsers without
 * `field-sizing: content`.
 *
 * @param {HTMLTextAreaElement} field The field.
 */
export function growField( field ) {
	field.style.height = 'auto';
	if ( field.scrollHeight > 0 ) {
		field.style.height = `${ field.scrollHeight + 2 }px`;
	}
}

/**
 * Enhances the copy buttons and the row buttons in a page or a dialog.
 *
 * @param {Document|Element} root     Where to look.
 * @param {Function}         announce Announces a sentence in the live region.
 */
export function enhanceSettings( root, announce ) {
	const sizes =
		typeof window.CSS !== 'undefined' &&
		typeof window.CSS.supports === 'function' &&
		window.CSS.supports( 'field-sizing', 'content' );
	if ( ! sizes ) {
		root.querySelectorAll( 'textarea[data-sitechorus-grow]' ).forEach(
			( field ) => {
				growField( field );
				field.addEventListener( 'input', () => growField( field ) );
			}
		);
	}

	root.querySelectorAll( '[data-sitechorus-add-row]' ).forEach(
		( button ) => {
			if ( button.hasAttribute( 'data-sitechorus-ready' ) ) {
				return;
			}
			button.setAttribute( 'data-sitechorus-ready', '' );
			button.hidden = false;
			button.type = 'button';
			button.addEventListener( 'click', ( event ) => {
				event.preventDefault();
				if ( addRow( button ) ) {
					announce( __( 'Added an empty row.', 'sitechorus' ) );
				}
			} );
		}
	);

	root.querySelectorAll( '[data-sitechorus-copy]' ).forEach( ( button ) => {
		const field = button.ownerDocument.getElementById(
			button.getAttribute( 'data-sitechorus-copy' )
		);

		if ( ! field || button.hasAttribute( 'data-sitechorus-ready' ) ) {
			return;
		}

		button.setAttribute( 'data-sitechorus-ready', '' );
		button.hidden = false;
		button.addEventListener( 'click', async () => {
			const copied = await copyField( field );
			announce(
				copied
					? __( 'Copied.', 'sitechorus' )
					: __(
							'Select the token and copy it with your keyboard.',
							'sitechorus'
						)
			);
		} );

		field.addEventListener( 'focus', () => field.select() );
		field.focus();
		field.select();
	} );
}
