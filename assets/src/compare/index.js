/**
 * The script of side by side and What changed (`ux.md` 5.5 to 5.7). Both
 * are server screens that work without it, every change a form post; with
 * it:
 *
 * - a translation cell's "Edit" turns the cell into its editor in place
 *   (clicking the text does too); `Ctrl+Enter` saves, Escape cancels, and
 *   the editor's help says so (the screen leaves that sentence out, as it
 *   is true only with the script);
 * - saving sends `PUT …/translations/{edition}/segments` with
 *   `edited_by_hand: true` (or, in a decision, `POST …/conflicts` with the
 *   person's text) through api-fetch, which adds the REST nonce, and
 *   announces "Saved. This part is now yours; …" in the live region; a
 *   saved part's editor closes at once, so it leaves the parts being
 *   edited; a refusal shows its sentence under the editor, in place of
 *   the help when that says the same;
 * - "Keep mine" and "Remove it" settle the decision through
 *   `POST …/conflicts` and announce the result;
 * - after a change the row, the header and the filter chips are read
 *   again from the screen itself, so the row turns calm and the counters
 *   drop; after the Translate dialog started a run, side by side reads
 *   every part again and What changed reloads;
 * - while more than one part is being edited, a sticky bar offers "Save
 *   all" and "Cancel all";
 * - `Alt+Down` and `Alt+Up` jump between the rows that need attention.
 */
import apiFetch from '@wordpress/api-fetch';
import { __, _n, sprintf } from '@wordpress/i18n';
import { formatNumber } from '../number';

const API = '/sitechorus/v1';

/**
 * Announces a sentence in the screen's live region.
 *
 * @param {string} message Sentence.
 */
export function announce( message ) {
	const region = document.querySelector( '[data-sitechorus-live]' );
	if ( region ) {
		region.textContent = '';
		window.setTimeout( () => {
			region.textContent = message;
		}, 50 );
	}
}

/**
 * The translation the screen shows: `id` (the original), `edition`,
 * `batch`, `name`.
 *
 * @param {Document|Element} root Where to look.
 * @return {Object|null} The translation, or null on another screen.
 */
export function screenData( root = document ) {
	const element = root.querySelector( '[data-sitechorus-compare]' );
	if ( ! element ) {
		return null;
	}
	try {
		return JSON.parse( element.getAttribute( 'data-sitechorus-compare' ) );
	} catch {
		return null;
	}
}

/**
 * A value for an attribute selector in double quotes.
 *
 * @param {string} value Value.
 * @return {string} Escaped value.
 */
function quoted( value ) {
	return String( value ).replace( /["\\]/g, '\\$&' );
}

/**
 * The value of a hidden field of a form.
 *
 * @param {HTMLFormElement} form Form.
 * @param {string}          name Field name.
 * @return {string} Value.
 */
function field( form, name ) {
	const input = form.querySelector( `input[name="${ name }"]` );
	return input ? input.value : '';
}

/**
 * The editors open on the screen.
 *
 * @param {Document|Element} root Where to look.
 * @return {HTMLElement[]} Open editors.
 */
export function openEditors( root = document ) {
	return Array.from(
		root.querySelectorAll( 'details[data-sitechorus-editor][open]' )
	);
}

/**
 * Shows or hides the bar for several parts being edited.
 *
 * @param {Document|Element} root Where to look.
 */
export function updateBar( root = document ) {
	const bar = root.querySelector( '[data-sitechorus-edit-bar]' );
	if ( ! bar ) {
		return;
	}
	const count = openEditors( root ).length;
	bar.hidden = count < 2;
	const label = bar.querySelector( '[data-sitechorus-edit-count]' );
	if ( label ) {
		label.textContent = sprintf(
			/* translators: %s: Number of parts. */
			_n(
				'%s part being edited',
				'%s parts being edited',
				count,
				'sitechorus'
			),
			formatNumber( count )
		);
	}
}

/**
 * Adds what is true only with the script: the keyboard help under each
 * editor ("Ctrl+Enter saves, Escape cancels.") and each editor's Cancel.
 * Rows read again from the screen get them too.
 *
 * @param {Document|Element} root Where to look.
 */
export function enhance( root = document ) {
	root.querySelectorAll( '[data-sitechorus-help]' ).forEach( ( help ) => {
		if ( help.querySelector( '[data-sitechorus-keys]' ) ) {
			return;
		}
		const keys = help.ownerDocument.createElement( 'span' );
		keys.setAttribute( 'data-sitechorus-keys', '' );
		keys.textContent = __(
			'Ctrl+Enter saves, Escape cancels.',
			'sitechorus'
		);
		if ( help.textContent.trim() ) {
			help.append( ' ' );
		}
		help.append( keys );
		help.hidden = false;
	} );
	root.querySelectorAll( '[data-sitechorus-cancel]' ).forEach( ( button ) => {
		button.hidden = false;
	} );
}

/**
 * Shows a sentence under an editor, or clears it. A sentence that is the
 * part's markers help hides that help meanwhile, so it is shown once.
 *
 * @param {HTMLElement} editor  The editor (`details`).
 * @param {string}      message Sentence; empty to clear.
 */
function showError( editor, message ) {
	const error = editor.querySelector( '[data-sitechorus-error]' );
	const textarea = editor.querySelector( 'textarea' );
	const markers = editor.querySelector( '[data-sitechorus-markers-help]' );
	if ( error ) {
		error.textContent = message;
		error.hidden = ! message;
	}
	if ( markers ) {
		markers.hidden =
			Boolean( message ) && message === markers.textContent.trim();
	}
	if ( textarea ) {
		if ( message ) {
			textarea.setAttribute( 'aria-invalid', 'true' );
		} else {
			textarea.removeAttribute( 'aria-invalid' );
		}
	}
}

/**
 * Opens an editor in place and puts the caret into it.
 *
 * @param {HTMLElement} editor The editor (`details`).
 */
export function openEditor( editor ) {
	const textarea = editor.querySelector( 'textarea' );
	if ( ! editor.open ) {
		editor.open = true;
	}
	if ( textarea ) {
		if ( ! textarea.hasAttribute( 'data-sitechorus-original' ) ) {
			textarea.setAttribute( 'data-sitechorus-original', textarea.value );
		}
		textarea.focus();
	}
	updateBar();
}

/**
 * Closes an editor without saving: its text goes back to what it was.
 *
 * @param {HTMLElement} editor The editor (`details`).
 * @param {boolean}     focus  Whether the focus goes back to its "Edit".
 */
export function cancelEditor( editor, focus = true ) {
	const textarea = editor.querySelector( 'textarea' );
	if ( textarea && textarea.hasAttribute( 'data-sitechorus-original' ) ) {
		textarea.value = textarea.getAttribute( 'data-sitechorus-original' );
	}
	showError( editor, '' );
	editor.open = false;
	updateBar();
	if ( focus ) {
		const summary = editor.querySelector( 'summary' );
		if ( summary ) {
			summary.focus();
		}
	}
}

/**
 * The code and sentence of a refusal. A refused batch of parts names the
 * part's own code. A translation that is more public than its original
 * takes no text at all, so its refusal also says what to do first, as the
 * screen says it without JavaScript.
 *
 * @param {Object} error The API's error.
 * @return {{code: string, message: string}} Code and sentence.
 */
export function refusal( error ) {
	const data = ( error && error.data ) || {};
	const details = data.details || {};
	const rejected = ( details.rejected || details.skipped || [] )[ 0 ];
	if ( error && error.code === 'sitechorus_segments_rejected' && rejected ) {
		return { code: rejected.code || '', message: rejected.message || '' };
	}
	const message =
		( error && error.message ) ||
		__(
			'SiteChorus did not answer. Try again in a minute. Nothing was changed.',
			'sitechorus'
		);
	const next =
		error &&
		error.code === 'sitechorus_original_not_public' &&
		data.next_step &&
		data.next_step.text;
	return {
		code: ( error && error.code ) || '',
		message: next ? `${ message } ${ next }` : message,
	};
}

/**
 * The sentence for a part that could not be saved, as the screen says it
 * without JavaScript.
 *
 * @param {string}      code    Refusal code.
 * @param {string}      message The refusal's own sentence.
 * @param {HTMLElement} row     The part's row (`data-sitechorus-markers`).
 * @return {string} Sentence.
 */
export function partSentence( code, message, row ) {
	switch ( code ) {
		case 'sitechorus_placeholder_mismatch':
			return (
				( row && row.getAttribute( 'data-sitechorus-markers' ) ) ||
				__(
					'This part has no markers such as <1>. Remove them.',
					'sitechorus'
				)
			);
		case 'sitechorus_target_changed':
			return __(
				'This part changed since you opened the page. Reload to see the current text.',
				'sitechorus'
			);
		case 'sitechorus_source_changed':
		case 'sitechorus_unknown_segment':
		case 'sitechorus_conflict_not_found':
			return __(
				'The original of this part changed since you opened the page. Reload to see the current text.',
				'sitechorus'
			);
		case 'sitechorus_text_too_long':
			return __(
				'This text is too long for this part. Shorten it.',
				'sitechorus'
			);
		default:
			return message;
	}
}

/**
 * The request that saves an editor's text.
 *
 * @param {HTMLFormElement} form Editor form.
 * @param {Object}          data The translation (`screenData()`).
 * @return {Object} The api-fetch request.
 */
export function saveRequest( form, data ) {
	const text = form
		.querySelector( 'textarea' )
		.value.replace( /\r\n/g, '\n' );
	const key = field( form, 'key' );
	if ( field( form, 'sitechorus_action' ) === 'text' ) {
		return {
			path: `${ API }/content/post/${ data.id }/conflicts`,
			method: 'POST',
			data: { edition: data.edition, key, resolution: 'text', text },
		};
	}
	const part = { key, hash: field( form, 'hash' ), text };
	const target = field( form, 'target_hash' );
	if ( target ) {
		part.target_hash = target;
	}
	return {
		path: `${ API }/content/post/${ data.id }/translations/${ encodeURIComponent(
			data.edition
		) }/segments`,
		method: 'PUT',
		data: {
			batch_id: data.batch,
			segments: [ part ],
			edited_by_hand: true,
		},
	};
}

/**
 * Reads the screen again and replaces the rows of some parts, the header,
 * the intro and the filter chips with their new versions. A part the new
 * screen no longer lists (another filter) disappears. Without keys, every
 * part is read again (`data-sitechorus-parts`), so rows an update added or
 * removed appear and disappear too.
 *
 * @param {string[]|null} keys Parts to replace; null for all of them.
 * @return {Promise<void>} When done.
 */
export async function refresh( keys ) {
	let page;
	try {
		const response = await window.fetch( window.location.href, {
			credentials: 'same-origin',
			headers: { Accept: 'text/html' },
		} );
		page = new window.DOMParser().parseFromString(
			await response.text(),
			'text/html'
		);
	} catch {
		return;
	}
	const swap = ( current, fresh ) => {
		if ( current && fresh ) {
			current.replaceWith( document.importNode( fresh, true ) );
		}
	};
	swap(
		document.querySelector( '.sitechorus-admin .sc-head' ),
		page.querySelector( '.sitechorus-admin .sc-head' )
	);
	document.querySelectorAll( '[data-sitechorus-swap]' ).forEach( ( part ) => {
		swap(
			part,
			page.querySelector(
				`[data-sitechorus-swap="${ part.getAttribute(
					'data-sitechorus-swap'
				) }"]`
			)
		);
	} );
	if ( keys === null ) {
		swap(
			document.querySelector( '[data-sitechorus-parts]' ),
			page.querySelector( '[data-sitechorus-parts]' )
		);
		enhance();
		updateBar();
		return;
	}
	keys.forEach( ( key ) => {
		const selector = `[data-sitechorus-part="${ quoted( key ) }"]`;
		const current = document.querySelector( selector );
		const fresh = page.querySelector( selector );
		if ( current && fresh ) {
			swap( current, fresh );
		} else if ( current ) {
			current.remove();
		}
	} );
	enhance();
	updateBar();
}

/**
 * Saves one editor through the API.
 *
 * @param {HTMLElement} editor The editor (`details`).
 * @return {Promise<boolean>} Whether it was saved.
 */
export async function save( editor ) {
	const form = editor.querySelector( 'form' );
	const row = editor.closest( '[data-sitechorus-part]' );
	const data = screenData();
	if ( ! form || ! row || ! data ) {
		return false;
	}
	const button = form.querySelector( 'button[type="submit"]' );
	if ( button ) {
		button.disabled = true;
	}
	try {
		await apiFetch( saveRequest( form, data ) );
	} catch ( error ) {
		const found = refusal( error );
		const message = partSentence( found.code, found.message, row );
		showError( editor, message );
		announce( message );
		if ( button ) {
			button.disabled = false;
		}
		return false;
	}
	// Saved: the editor closes now, before the row is read again, so the
	// part leaves the parts being edited even while that read waits.
	const textarea = form.querySelector( 'textarea' );
	if ( textarea ) {
		textarea.setAttribute( 'data-sitechorus-original', textarea.value );
	}
	if ( button ) {
		button.disabled = false;
	}
	showError( editor, '' );
	editor.open = false;
	updateBar();
	const key = row.getAttribute( 'data-sitechorus-part' );
	focusRow( key );
	announce(
		__(
			'Saved. This part is now yours; automatic updates will not overwrite it.',
			'sitechorus'
		)
	);
	await refresh( [ key ] );
	focusRow( key );
	return true;
}

/**
 * Settles a decision through the API: "Keep mine" or "Remove it".
 *
 * @param {HTMLFormElement} form The decision's form.
 * @return {Promise<boolean>} Whether it was settled.
 */
export async function resolve( form ) {
	const data = screenData();
	const row = form.closest( '[data-sitechorus-part]' );
	if ( ! data || ! row ) {
		return false;
	}
	const choice = form.getAttribute( 'data-sitechorus-resolve' );
	const key = field( form, 'key' );
	try {
		await apiFetch( {
			path: `${ API }/content/post/${ data.id }/conflicts`,
			method: 'POST',
			data: {
				edition: data.edition,
				key,
				// "Remove it" takes the original's removal; it needs no source.
				resolution: choice === 'remove' ? 'take' : 'keep',
			},
		} );
	} catch ( error ) {
		const found = refusal( error );
		announce( partSentence( found.code, found.message, row ) );
		return false;
	}
	announce(
		choice === 'remove'
			? __( 'Removed the part.', 'sitechorus' )
			: __( 'Kept your text.', 'sitechorus' )
	);
	await refresh( [ key ] );
	// The last decision of a filtered list: the list shows its empty state ("No part needs a decision.").
	if ( ! document.querySelector( '[data-sitechorus-part]' ) ) {
		await refresh( null );
		const empty = document.querySelector(
			'[data-sitechorus-parts] .sc-empty a'
		);
		if ( empty ) {
			empty.focus();
		}
		return true;
	}
	focusRow( key );
	return true;
}

/**
 * Moves the focus to a part's row, if it is still on the screen.
 *
 * @param {string} key Part key.
 */
function focusRow( key ) {
	const row = document.querySelector(
		`[data-sitechorus-part="${ quoted( key ) }"]`
	);
	if ( row ) {
		row.focus();
	}
}

/**
 * The row that needs attention after or before the focused one.
 *
 * @param {Element} from      Where the focus is.
 * @param {number}  direction 1 for the next row, -1 for the previous one.
 * @param {Element} root      Where to look.
 * @return {HTMLElement|null} The row.
 */
export function attentionRow( from, direction, root = document ) {
	const rows = Array.from(
		root.querySelectorAll( '[data-sitechorus-attention]' )
	);
	if ( rows.length === 0 ) {
		return null;
	}
	const all = Array.from( root.querySelectorAll( '[data-sitechorus-part]' ) );
	const current =
		from && from.closest && from.closest( '[data-sitechorus-part]' );
	const position = current ? all.indexOf( current ) : -1;
	if ( direction > 0 ) {
		return (
			rows.find( ( row ) => all.indexOf( row ) > position ) ||
			( position < 0 ? rows[ 0 ] : null )
		);
	}
	const before = rows.filter(
		( row ) => position < 0 || all.indexOf( row ) < position
	);
	return before.length ? before[ before.length - 1 ] : null;
}

/**
 * Starts the script on the screen.
 *
 * @param {Document|Element} root   The page.
 * @param {Function}         reload Loads the page again (What changed).
 */
export function start(
	root = document,
	reload = () => window.location.reload()
) {
	if ( root.querySelector( '[data-sitechorus-changes]' ) ) {
		// What changed is the change itself: after a run started or an
		// update was copied, the whole screen is read again.
		document.addEventListener( 'sitechorus-translated', () => {
			if ( root === document || root.isConnected ) {
				reload();
			}
		} );
		return;
	}
	if ( ! root.querySelector( '[data-sitechorus-compare]' ) ) {
		return;
	}

	enhance( root );

	root.addEventListener(
		'toggle',
		( event ) => {
			const editor = event.target;
			if (
				editor.matches &&
				editor.matches( 'details[data-sitechorus-editor]' )
			) {
				if ( editor.open ) {
					openEditor( editor );
				}
				updateBar( root );
			}
		},
		true
	);

	root.addEventListener( 'click', ( event ) => {
		const target = event.target;
		const cancel = target.closest( '[data-sitechorus-cancel]' );
		if ( cancel ) {
			cancelEditor( cancel.closest( 'details[data-sitechorus-editor]' ) );
			return;
		}
		if ( target.closest( '[data-sitechorus-save-all]' ) ) {
			// One after the other, so each answer is announced and shown.
			openEditors( root ).reduce(
				( done, editor ) => done.then( () => save( editor ) ),
				Promise.resolve()
			);
			return;
		}
		if ( target.closest( '[data-sitechorus-cancel-all]' ) ) {
			openEditors( root ).forEach( ( editor ) =>
				cancelEditor( editor, false )
			);
			updateBar( root );
			return;
		}
		// Clicking a translation's text opens its editor.
		const text = target.closest( '[data-sitechorus-text]' );
		if ( text && ! target.closest( 'a' ) ) {
			const cell = text.closest( '.sc-trans, .sc-decision' );
			const editor =
				cell && cell.querySelector( 'details[data-sitechorus-editor]' );
			if ( editor ) {
				openEditor( editor );
			}
		}
	} );

	root.addEventListener( 'submit', ( event ) => {
		const form = event.target;
		if ( form.matches( '[data-sitechorus-save]' ) ) {
			event.preventDefault();
			save( form.closest( 'details[data-sitechorus-editor]' ) );
		} else if ( form.matches( '[data-sitechorus-resolve]' ) ) {
			event.preventDefault();
			resolve( form );
		}
	} );

	root.addEventListener( 'keydown', ( event ) => {
		const target = event.target;
		const editor =
			target.closest &&
			target.closest( 'details[data-sitechorus-editor]' );

		if ( editor && target.matches( 'textarea' ) ) {
			if ( event.key === 'Enter' && ( event.ctrlKey || event.metaKey ) ) {
				event.preventDefault();
				save( editor );
				return;
			}
			if ( event.key === 'Escape' ) {
				event.preventDefault();
				cancelEditor( editor );
				updateBar( root );
				return;
			}
		}

		if (
			event.altKey &&
			! event.ctrlKey &&
			! event.metaKey &&
			( event.key === 'ArrowDown' || event.key === 'ArrowUp' )
		) {
			const row = attentionRow(
				target,
				event.key === 'ArrowDown' ? 1 : -1,
				root
			);
			if ( row ) {
				event.preventDefault();
				row.focus();
				if ( row.scrollIntoView ) {
					row.scrollIntoView( { block: 'center' } );
				}
			}
		}
	} );

	// A one-part run or an update from the Translate dialog changes rows.
	document.addEventListener( 'sitechorus-translated', () => {
		if (
			( root === document || root.isConnected ) &&
			openEditors( root ).length === 0
		) {
			refresh( null );
		}
	} );

	updateBar( root );
}

if ( typeof document !== 'undefined' && ! window.sitechorusCompareStarted ) {
	window.sitechorusCompareStarted = true;
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', () => start() );
	} else {
		start();
	}
}
