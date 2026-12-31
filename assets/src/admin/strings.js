/**
 * The Strings screen with JavaScript: translation fields that grow, a
 * Save per text that appears once it changes, and each text saved through
 * `PUT /strings/{id}/translations/{edition}` when it changes: on `Enter`
 * (`Shift+Enter` adds a line) or when the focus leaves its fields,
 * "Translate checked with…" opening the Translate dialog in place, and a
 * running scan followed with `GET /strings/scan` until it ends. Without
 * JavaScript every field belongs to the page's one Save form.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { formatNumber } from '../number';

const API = '/sitechorus/v1';
export const SCAN_POLL_MS = 3000;

/**
 * Whether the values of a text's fields differ from what the page showed.
 *
 * @param {string[]} values Current values.
 * @param {string[]} was    Values the page showed.
 * @return {boolean} Whether they changed.
 */
export function changed( values, was ) {
	return (
		values.length !== was.length ||
		values.some( ( value, index ) => value !== was[ index ] )
	);
}

/**
 * The body of `PUT /strings/{id}/translations/{edition}`.
 *
 * @param {boolean}  plural Whether the text has plural forms.
 * @param {string[]} values One value, or one per plural form.
 * @return {Object} Body.
 */
export function requestBody( plural, values ) {
	return plural ? { plural: values } : { text: values[ 0 ] || '' };
}

/**
 * The chip's words and tone for whose translation the site shows.
 *
 * @param {string|null} by `person`, `run`, `import`, `language_pack` or null.
 * @return {{tone: string, text: string}} Chip.
 */
export function chipFor( by ) {
	switch ( by ) {
		case 'language_pack':
			return {
				tone: 'ok',
				text: __( 'Translated · from the language pack', 'sitechorus' ),
			};
		case 'run':
			return {
				tone: 'ok',
				text: __( 'Translated · by a run', 'sitechorus' ),
			};
		case 'import':
			return {
				tone: 'ok',
				text: __( 'Translated · imported', 'sitechorus' ),
			};
		case 'person':
			return { tone: 'ok', text: __( 'Translated', 'sitechorus' ) };
		default:
			// Grey like Missing on Translations; the dashed look is "Not checked yet".
			return { tone: 'idle', text: __( 'Untranslated', 'sitechorus' ) };
	}
}

/**
 * The list's address as it is, without the notice of the last change
 * (`notice`, `count`), so a reload does not repeat it.
 *
 * @param {string} href The page's address.
 * @return {string} The list's address.
 */
export function listAddress( href ) {
	const url = new window.URL( href );
	url.searchParams.delete( 'notice' );
	url.searchParams.delete( 'count' );
	return url.href;
}

/**
 * Shows the list again from the server, without the last notice.
 */
function showList() {
	window.location.assign( listAddress( window.location.href ) );
}

/**
 * Makes a field as tall as its text.
 *
 * @param {HTMLTextAreaElement} field Field.
 */
export function grow( field ) {
	field.style.height = 'auto';
	if ( field.scrollHeight > 0 ) {
		field.style.height = `${ field.scrollHeight + 2 }px`;
	}
}

/**
 * One text's fields: grow, show Save once changed, save on Enter and when
 * the focus leaves them changed.
 *
 * @param {HTMLElement} box      The text's fields (`data-sitechorus-string`).
 * @param {Object}      config   The table's configuration.
 * @param {Function}    apiFetch WordPress's api-fetch.
 * @param {Function}    announce Announces a sentence.
 */
function enhanceText( box, config, apiFetch, announce ) {
	const fields = Array.from( box.querySelectorAll( 'textarea' ) );
	const button = box.querySelector( '[data-sitechorus-string-save]' );
	if ( ! button || fields.some( ( field ) => field.readOnly ) ) {
		fields.forEach( grow );
		return;
	}
	const id = box.getAttribute( 'data-sitechorus-string' );
	const hidden = Array.from(
		box.querySelectorAll( 'input[type="hidden"][name^="strings_was"]' )
	);
	const result = box.querySelector( '[data-sitechorus-string-result]' );
	const row = box.closest( 'tr' );
	const plural = fields.length > 1 || /\]\[\d+\]$/.test( fields[ 0 ].name );
	const values = () => fields.map( ( field ) => field.value );
	const was = () => hidden.map( ( input ) => input.value );
	const update = () => {
		button.hidden = ! changed( values(), was() );
	};
	const error = ( message ) => {
		let line = box.querySelector( '.sc-error' );
		if ( ! message ) {
			if ( line ) {
				line.remove();
			}
			fields.forEach( ( field ) => {
				field.removeAttribute( 'aria-invalid' );
				field.removeAttribute( 'aria-describedby' );
			} );
			return;
		}
		if ( ! line ) {
			line = document.createElement( 'p' );
			line.className = 'sc-error';
			line.id = `sitechorus-string-${ id }-error`;
			box.appendChild( line );
		}
		line.textContent = message;
		fields.forEach( ( field ) => {
			field.setAttribute( 'aria-invalid', 'true' );
			field.setAttribute( 'aria-describedby', line.id );
		} );
	};
	let saving = false;
	const save = async () => {
		if ( saving || ! changed( values(), was() ) ) {
			return;
		}
		saving = true;
		button.disabled = true;
		let answer;
		try {
			answer = await apiFetch( {
				path: `${ API }/strings/${ id }/translations/${ config.edition }`,
				method: 'PUT',
				data: requestBody( plural, values() ),
			} );
		} catch ( failure ) {
			saving = false;
			button.disabled = false;
			const message =
				( failure && failure.message ) || config.failed || '';
			error( message );
			if ( result ) {
				result.textContent = '';
			}
			if ( row ) {
				row.classList.add( 'sc-attention' );
			}
			announce( message );
			return;
		}
		saving = false;
		button.disabled = false;
		error( '' );
		if ( row ) {
			row.classList.remove( 'sc-attention' );
		}
		hidden.forEach( ( input, index ) => {
			input.value = fields[ index ].value;
		} );
		update();
		const shown = answer && answer.string ? answer.string : {};
		const chip =
			row && row.querySelector( '[data-sitechorus-string-chip]' );
		if ( chip ) {
			const look = chipFor( shown.translated_by || null );
			chip.innerHTML = '';
			const span = document.createElement( 'span' );
			span.className = `sc-chip sc-chip--${ look.tone }`;
			span.textContent = look.text;
			chip.appendChild( span );
		}
		const message = shown.translation ? config.saved : config.removed;
		if ( result ) {
			result.textContent = message || '';
		}
		announce( message || '' );
	};

	fields.forEach( ( field ) => {
		grow( field );
		field.addEventListener( 'input', () => {
			grow( field );
			update();
		} );
		field.addEventListener( 'keydown', ( event ) => {
			if (
				event.key !== 'Enter' ||
				event.shiftKey ||
				event.isComposing ||
				event.altKey ||
				event.ctrlKey ||
				event.metaKey
			) {
				return;
			}
			event.preventDefault();
			save();
		} );
	} );
	button.addEventListener( 'click', save );
	// The row saves when it changed and the focus moves on to another row.
	box.addEventListener( 'focusout', ( event ) => {
		if ( ! event.relatedTarget || ! box.contains( event.relatedTarget ) ) {
			save();
		}
	} );
	update();
}

/**
 * "Translate checked with…": opens the Translate dialog with the checked
 * texts, and counts them. The check column's header checks every text of
 * the page, as on Translations.
 *
 * @param {HTMLFormElement} form    The bulk form.
 * @param {string}          edition The list's language.
 */
export function enhanceBulk( form, edition ) {
	const count = form.querySelector( '[data-sitechorus-bulk-count]' );
	const page = form.querySelector( '[data-sitechorus-select-page]' );
	const boxes = () =>
		Array.from( form.querySelectorAll( 'input[name="rows[]"]' ) );
	const checked = () => boxes().filter( ( box ) => box.checked );
	if ( page ) {
		page.addEventListener( 'change', () => {
			boxes().forEach( ( box ) => {
				box.checked = page.checked;
			} );
		} );
	}
	form.addEventListener( 'change', () => {
		const number = checked().length;
		if ( page ) {
			const every = number > 0 && number === boxes().length;
			page.checked = every;
			page.indeterminate = number > 0 && ! every;
		}
		if ( count ) {
			count.textContent = number
				? sprintf(
						/* translators: %s: Number of texts. */
						_n( '%s checked', '%s checked', number, 'sitechorus' ),
						formatNumber( number )
					)
				: '';
		}
	} );
	form.addEventListener( 'submit', ( event ) => {
		const translate = window.sitechorus && window.sitechorus.translate;
		const ids = checked().map( ( box ) => Number( box.value ) );
		if ( ! translate || ! ids.length ) {
			return;
		}
		event.preventDefault();
		translate.open(
			{
				selection: { strings: { ids } },
				editions: edition ? [ edition ] : [],
				from: 'strings',
			},
			event.submitter || form.querySelector( 'button[type="submit"]' )
		);
	} );
}

/**
 * Follows a running scan, then shows the texts it found.
 *
 * @param {HTMLElement} callout  The scan's callout.
 * @param {Function}    apiFetch WordPress's api-fetch.
 */
function followScan( callout, apiFetch ) {
	const sentence = callout.querySelector( 'p' );
	const timer = window.setInterval( async () => {
		if ( document.hidden ) {
			return;
		}
		let scan;
		try {
			scan = await apiFetch( { path: `${ API }/strings/scan` } );
		} catch {
			return;
		}
		if ( scan.status === 'done' || scan.status === 'never' ) {
			window.clearInterval( timer );
			showList();
			return;
		}
		if ( sentence && scan.sentence ) {
			sentence.lastChild.textContent = ` ${ scan.sentence }`;
		}
	}, SCAN_POLL_MS );
}

/**
 * Enhances the Strings screen.
 *
 * @param {Document|Element} root     Where to look.
 * @param {Function}         announce Announces a sentence.
 */
export function enhanceStrings( root, announce ) {
	const apiFetch = window.wp && window.wp.apiFetch;
	const table = root.querySelector( 'table[data-sitechorus-strings]' );
	const callout = root.querySelector( '[data-sitechorus-strings-scan]' );

	if ( callout && apiFetch ) {
		followScan( callout, apiFetch );
	}
	if ( ! table ) {
		return;
	}

	let config = {};
	try {
		config = JSON.parse(
			table.getAttribute( 'data-sitechorus-strings' ) || '{}'
		);
	} catch {
		config = {};
	}

	if ( apiFetch ) {
		table
			.querySelectorAll( '[data-sitechorus-string]' )
			.forEach( ( box ) =>
				enhanceText( box, config, apiFetch, announce )
			);
	} else {
		table.querySelectorAll( 'textarea' ).forEach( grow );
	}

	const bulk = root.querySelector( 'form[data-sitechorus-strings-bulk]' );
	if ( bulk ) {
		enhanceBulk( bulk, config.edition || '' );
	}

	// A run started here ends with the list showing its translations.
	document.addEventListener( 'sitechorus-translated', showList );
}
