/**
 * The SiteChorus admin script, loaded on SiteChorus screens only. Every
 * screen works without it; it makes them faster:
 *
 * - links marked `data-sitechorus-dialog` open their `view=` page's dialog
 *   body in a modal `<dialog>` (focus moves in and stays in, Escape and
 *   Cancel close it and return focus to the link, full screen under 600 px);
 *   so do GET forms marked the same way, with their fields in the address
 *   (the import preview's listing choice); forms inside post as they do on
 *   the page;
 * - disclosures marked `data-sitechorus-remember` stay open or closed per
 *   person (localStorage);
 * - tables marked `data-sitechorus-reorder` reorder by dragging their rows;
 * - elements marked `data-sitechorus-refresh` reload themselves every five
 *   seconds while the server still marks them so (work in progress), and
 *   take the server's `data-sitechorus-refreshed` part once the work ended;
 * - the Translations list shows its bulk bar once rows are checked (with
 *   Shift+click for ranges), opens the Translate dialog for "Translate…"
 *   and the dialogs of the other bulk actions in place, and every five
 *   seconds asks `GET /jobs?status=running` which rows runs work on, then
 *   `GET /content` with the IDs of those rows, and redraws their chips;
 * - the Job screen follows its run with `GET /jobs/{id}` every five seconds
 *   and reloads the parts that changed;
 * - the "Add a language" dialog filters its list while typing, shows the
 *   resulting address and checks a changed prefix with a dry run through
 *   WordPress's api-fetch (`wp.apiFetch`, a dependency of the script);
 * - the Strings screen saves one text at a time (`strings.js`);
 * - the Search engines screen follows a running check and shows its result
 *   in place (`seo-check.js`).
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { formatNumber } from '../number';
import { enhanceStrings } from './strings';
import { enhanceSettings } from './settings';
import { followSeoCheck } from './seo-check';

const REFRESH_MS = 5000;
const FOCUSABLE =
	'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

/**
 * The screen's live region.
 *
 * @return {HTMLElement|null} The region.
 */
function liveRegion() {
	return document.querySelector( '[data-sitechorus-live]' );
}

/**
 * Announces a sentence in the live region.
 *
 * @param {string} message Sentence.
 */
export function announce( message ) {
	const region = liveRegion();
	if ( region ) {
		region.textContent = '';
		window.setTimeout( () => {
			region.textContent = message;
		}, 50 );
	}
}

/**
 * Text folded for comparing searches: lowercase without accents.
 *
 * @param {string} text Text.
 * @return {string} Folded text.
 */
export function fold( text ) {
	return String( text )
		.normalize( 'NFD' )
		.replace( /[\u0300-\u036f]/g, '' )
		.toLowerCase();
}

/**
 * Whether a language is found by a search: the search, folded, must start
 * a word of the language's names or tag ("eng" finds English, not
 * Bengali; "pt-br" finds Portuguese (Brazil)).
 *
 * @param {string} text  The text the language is found by.
 * @param {string} query What the person typed.
 * @return {boolean} Whether it matches.
 */
export function matchesWordStart( text, query ) {
	const words = ( value ) =>
		fold( value )
			.replace( /[^\p{L}\p{N}]+/gu, ' ' )
			.trim();
	const wanted = words( query );

	return (
		'' === wanted || ( ' ' + words( text ) + ' ' ).includes( ' ' + wanted )
	);
}

/**
 * The checked rows of the language that two or more of them share.
 *
 * @param {HTMLInputElement[]} boxes Checkboxes with `data-edition`.
 * @return {HTMLInputElement[]} Those rows, empty when every language is unique.
 */
export function sameLanguageRows( boxes ) {
	const checked = boxes.filter( ( box ) => box.checked );
	for ( const box of checked ) {
		const edition = box.getAttribute( 'data-edition' );
		const same = checked.filter(
			( other ) => other.getAttribute( 'data-edition' ) === edition
		);
		if ( same.length > 1 ) {
			return same;
		}
	}
	return [];
}

/**
 * A list in a sentence, joined as WordPress joins it for the site's
 * language ("A and B", "A, B, and C").
 *
 * @param {string[]} items    Items.
 * @param {Object}   patterns `two` and `three`: the joined lists "{0} and {1}" and "{0}, {1}, and {2}".
 * @return {string} The list.
 */
export function joinList( items, patterns ) {
	if ( items.length < 2 ) {
		return items.join( '' );
	}
	if ( items.length === 2 ) {
		return patterns.two
			.replace( '{0}', items[ 0 ] )
			.replace( '{1}', items[ 1 ] );
	}
	const three = patterns.three;
	const between = three.slice(
		three.indexOf( '{0}' ) + 3,
		three.indexOf( '{1}' )
	);
	const last = three.slice(
		three.indexOf( '{1}' ) + 3,
		three.indexOf( '{2}' )
	);
	return (
		items.slice( 0, -1 ).join( between ) + last + items[ items.length - 1 ]
	);
}

/**
 * "Link as translations": as soon as two rows of one language are ticked,
 * says so with the sentence the server would answer ("\"Herb spiral\" and
 * \"Herb garden\" are both in English. Pick one row per language."), marks
 * the list and disables the button until one of them is unticked. A form
 * sent anyway is held, with the focus on the first of those rows.
 *
 * @param {Document|Element} root Where to look.
 */
export function enhanceOnePerLanguage( root ) {
	root.querySelectorAll( '[data-sitechorus-one-per-language]' ).forEach(
		( list ) => {
			const form = list.closest( 'form' );
			const error = list.querySelector( '.sc-error' );
			if (
				! form ||
				! error ||
				list.hasAttribute( 'data-sitechorus-ready' )
			) {
				return;
			}
			list.setAttribute( 'data-sitechorus-ready', '' );
			const texts = JSON.parse(
				list.getAttribute( 'data-sitechorus-one-per-language' )
			);
			const button = form.querySelector( 'button[type="submit"]' );
			const boxes = () =>
				Array.from( list.querySelectorAll( 'input[data-edition]' ) );
			const check = () => {
				const same = sameLanguageRows( boxes() );
				if ( button ) {
					button.disabled = same.length > 0;
				}
				if ( ! same.length ) {
					error.textContent = '';
					list.removeAttribute( 'aria-invalid' );
					list.removeAttribute( 'aria-describedby' );
					return same;
				}
				error.textContent = texts.sentence
					.replace(
						'%1$s',
						joinList(
							same.map(
								( box ) =>
									`"${ box.getAttribute( 'data-title' ) }"`
							),
							texts
						)
					)
					.replace(
						'%2$s',
						same[ 0 ].getAttribute( 'data-language' )
					);
				list.setAttribute( 'aria-invalid', 'true' );
				list.setAttribute( 'aria-describedby', error.id );
				return same;
			};
			form.addEventListener( 'submit', ( event ) => {
				const same = check();
				if ( same.length ) {
					event.preventDefault();
					same[ 0 ].focus();
				}
			} );
			list.addEventListener( 'change', check );
			// After a refusal the server's sentence stays; a clash still holds the button.
			if ( sameLanguageRows( boxes() ).length ) {
				check();
			}
		}
	);
}

/**
 * The language page with JavaScript: once a field differs from what was
 * loaded, the bar at the bottom of the screen says "Unsaved changes" with
 * its Save, and the header's Save gives way to it, so the page has one
 * primary button. Leaving the page then asks first, also through "Move
 * up" and "Move down", which reload it; saving does not. After a refused
 * save the page starts with its changes unsaved. Without JavaScript the
 * bar stays hidden.
 *
 * @param {Document|Element} root Where to look.
 */
export function enhanceUnsavedChanges( root ) {
	root.querySelectorAll( '[data-sitechorus-unsaved]' ).forEach( ( bar ) => {
		const doc = bar.ownerDocument;
		const form = doc.getElementById(
			bar.getAttribute( 'data-sitechorus-unsaved' )
		);
		if ( ! form || bar.hasAttribute( 'data-sitechorus-ready' ) ) {
			return;
		}
		bar.setAttribute( 'data-sitechorus-ready', '' );
		const page = bar.closest( '.sitechorus-admin' ) || doc.body;
		const header = Array.from(
			page.querySelectorAll( '.sc-head [form]' )
		).filter( ( button ) => button.getAttribute( 'form' ) === form.id );
		const state = () =>
			JSON.stringify( Array.from( new FormData( form ) ) );
		const loaded = state();
		const refused = bar.hasAttribute( 'data-sitechorus-unsaved-start' );
		let changed = refused;
		let saving = false;
		const show = () => {
			bar.hidden = ! changed;
			header.forEach( ( button ) => {
				button.hidden = changed;
			} );
		};
		const update = () => {
			changed = refused || state() !== loaded;
			show();
		};
		page.setAttribute( 'data-sitechorus-unsaved-watch', '' );
		form.addEventListener( 'input', update );
		form.addEventListener( 'change', update );
		form.addEventListener( 'submit', ( event ) => {
			if ( ! event.defaultPrevented ) {
				saving = true;
			}
		} );
		doc.defaultView.addEventListener( 'beforeunload', ( event ) => {
			if ( changed && ! saving ) {
				event.preventDefault();
				// Older browsers ask only when the event has a return value.
				event.returnValue = true;
			}
		} );
		show();
	} );
}

/**
 * The storage key of a disclosure for the current person.
 *
 * @param {HTMLElement} details The disclosure.
 * @return {string} Key.
 */
function rememberKey( details ) {
	const wrap = details.closest( '[data-sitechorus-user]' );
	const user = wrap ? wrap.getAttribute( 'data-sitechorus-user' ) : '0';
	return `sitechorus:${ user }:details:${ details.getAttribute(
		'data-sitechorus-remember'
	) }`;
}

/**
 * Restores and remembers disclosures.
 *
 * @param {Document|Element} root Where to look.
 */
export function rememberDisclosures( root ) {
	root.querySelectorAll( 'details[data-sitechorus-remember]' ).forEach(
		( details ) => {
			const key = rememberKey( details );
			let stored = null;
			try {
				stored = window.localStorage.getItem( key );
			} catch {
				return;
			}
			// A disclosure opened by the server (a field to fix inside) stays open.
			if (
				stored !== null &&
				! details.querySelector( '[aria-invalid="true"]' )
			) {
				details.open = stored === 'open';
			}
			details.addEventListener( 'toggle', () => {
				try {
					window.localStorage.setItem(
						key,
						details.open ? 'open' : 'closed'
					);
				} catch {
					// Storage is full or off; the disclosure still works.
				}
			} );
		}
	);
}

/**
 * Moves focus inside an open dialog in a loop.
 *
 * @param {HTMLDialogElement} dialog The dialog.
 * @param {KeyboardEvent}     event  The key press.
 */
function keepFocusInside( dialog, event ) {
	if ( event.key !== 'Tab' ) {
		return;
	}
	const active = dialog.ownerDocument.activeElement;
	const items = Array.from( dialog.querySelectorAll( FOCUSABLE ) ).filter(
		( item ) => item.offsetParent !== null || item === active
	);
	if ( ! items.length ) {
		return;
	}
	const first = items[ 0 ];
	const last = items[ items.length - 1 ];
	if ( event.shiftKey && active === first ) {
		event.preventDefault();
		last.focus();
	} else if ( ! event.shiftKey && active === last ) {
		event.preventDefault();
		first.focus();
	}
}

/**
 * Opens the dialog of a `view=` page in a modal.
 *
 * @param {HTMLElement} opener The link that opens it, which gets the focus back.
 * @param {string}      href   The page; the link's own address by default.
 */
async function openDialog( opener, href = opener.href ) {
	let body;
	try {
		const response = await window.fetch( href, {
			credentials: 'same-origin',
			headers: { Accept: 'text/html' },
		} );
		const page = new window.DOMParser().parseFromString(
			await response.text(),
			'text/html'
		);
		body = page.querySelector( '[data-sitechorus-dialog-body]' );
	} catch {
		body = null;
	}

	// Without a dialog body the page itself is the answer.
	if ( ! body ) {
		window.location.assign( href );
		return;
	}

	const dialog = document.createElement( 'dialog' );
	dialog.className = 'sitechorus-admin sitechorus-dialog';
	const wrap = opener.closest( '[data-sitechorus-user]' );
	if ( wrap ) {
		dialog.setAttribute(
			'data-sitechorus-user',
			wrap.getAttribute( 'data-sitechorus-user' )
		);
	}
	const content = document.importNode( body, true );
	content.classList.remove( 'sc-dialog-page', 'sc-card' );
	content.removeAttribute( 'role' );
	const title = content.querySelector( '.sc-dialog-head h2' );
	if ( title && title.id ) {
		dialog.setAttribute( 'aria-labelledby', title.id );
	}
	dialog.appendChild( content );
	document.body.appendChild( dialog );

	dialog.addEventListener( 'keydown', ( event ) =>
		keepFocusInside( dialog, event )
	);
	dialog.addEventListener( 'close', () => {
		dialog.remove();
		opener.focus();
	} );
	dialog.addEventListener( 'click', ( event ) => {
		const close = event.target.closest( '[data-sitechorus-dialog-close]' );
		if ( close ) {
			event.preventDefault();
			dialog.close();
		}
	} );

	enhance( dialog );
	dialog.showModal();

	const first =
		dialog.querySelector(
			'[autofocus], [data-sitechorus-language-search]'
		) ||
		Array.from( dialog.querySelectorAll( FOCUSABLE ) ).find(
			( item ) =>
				! item.hasAttribute( 'data-sitechorus-dialog-close' ) &&
				item.offsetParent !== null
		);
	if ( first ) {
		first.focus();
	}
}

/**
 * Reorders rows of a table by dragging and sends the new order with the
 * table's reorder form.
 *
 * @param {Document|Element} root Where to look.
 */
export function enableReorder( root ) {
	root.querySelectorAll( 'table[data-sitechorus-reorder]' ).forEach(
		( table ) => {
			const name = table.getAttribute( 'data-sitechorus-reorder' );
			const form = document.querySelector(
				`form[data-sitechorus-reorder-form="${ name }"]`
			);
			const body = table.tBodies[ 0 ];
			if ( ! form || ! body ) {
				return;
			}
			let dragged = null;

			Array.from( body.rows ).forEach( ( row ) => {
				const handle = row.querySelector( '[data-sitechorus-handle]' );
				if ( ! handle ) {
					return;
				}
				handle.hidden = false;
				row.draggable = true;

				row.addEventListener( 'dragstart', ( event ) => {
					dragged = row;
					row.classList.add( 'sc-dragging' );
					event.dataTransfer.effectAllowed = 'move';
					event.dataTransfer.setData(
						'text/plain',
						row.getAttribute( 'data-edition' )
					);
				} );
				row.addEventListener( 'dragend', () => {
					row.classList.remove( 'sc-dragging' );
					dragged = null;
				} );
				row.addEventListener( 'dragover', ( event ) => {
					if ( ! dragged || dragged === row ) {
						return;
					}
					event.preventDefault();
					const box = row.getBoundingClientRect();
					const after = event.clientY > box.top + box.height / 2;
					row.classList.toggle( 'sc-drop-after', after );
					row.classList.toggle( 'sc-drop-before', ! after );
				} );
				row.addEventListener( 'dragleave', () => {
					row.classList.remove( 'sc-drop-after', 'sc-drop-before' );
				} );
				row.addEventListener( 'drop', ( event ) => {
					event.preventDefault();
					if ( ! dragged || dragged === row ) {
						row.classList.remove(
							'sc-drop-after',
							'sc-drop-before'
						);
						return;
					}
					const after = row.classList.contains( 'sc-drop-after' );
					row.classList.remove( 'sc-drop-after', 'sc-drop-before' );
					body.insertBefore( dragged, after ? row.nextSibling : row );
					form.querySelectorAll( 'input[name="editions[]"]' ).forEach(
						( input ) => input.remove()
					);
					Array.from( body.rows ).forEach( ( current ) => {
						const input = document.createElement( 'input' );
						input.type = 'hidden';
						input.name = 'editions[]';
						input.value = current.getAttribute( 'data-edition' );
						form.appendChild( input );
					} );
					announce( __( 'Saving the new order.', 'sitechorus' ) );
					form.submit();
				} );
			} );
		}
	);
}

/**
 * Reloads marked parts of the page every five seconds while the server
 * still marks them, such as runs in progress.
 */
function refreshWorkInProgress() {
	window.setInterval( async () => {
		const parts = document.querySelectorAll( '[data-sitechorus-refresh]' );
		if ( ! parts.length || document.hidden ) {
			return;
		}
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
		parts.forEach( ( part ) => {
			const name = part.getAttribute( 'data-sitechorus-refresh' );
			const fresh = page.querySelector(
				`[data-sitechorus-refresh="${ name }"]`
			);
			// Work that ended marks its result with `data-sitechorus-refreshed`.
			const done = page.querySelector(
				`[data-sitechorus-refreshed="${ name }"]`
			);
			if ( fresh ) {
				part.replaceWith( document.importNode( fresh, true ) );
			} else if ( done ) {
				part.replaceWith( document.importNode( done, true ) );
			} else {
				part.removeAttribute( 'data-sitechorus-refresh' );
			}
		} );
	}, REFRESH_MS );
}

/**
 * The rows of the Translations list that are checked.
 *
 * @param {HTMLFormElement} form The bulk form.
 * @return {HTMLInputElement[]} Checked boxes.
 */
function checkedRows( form ) {
	return Array.from(
		form.querySelectorAll( 'input[name="rows[]"]:checked' )
	);
}

/**
 * What the checked rows of the Translations list are, in the estimate's
 * shape (`posts`, `terms`, `media`, `post_types`, `taxonomies`), so the
 * Translate dialog names their types ("2 posts") before its estimate
 * answers. Each row carries its post type or taxonomy.
 *
 * @param {HTMLFormElement} form The bulk form.
 * @param {string[]}        rows Checked rows (`post:12`).
 * @return {Object} Counts.
 */
export function rowCounts( form, rows ) {
	const counts = {
		posts: 0,
		terms: 0,
		media: 0,
		post_types: {},
		taxonomies: {},
	};
	const add = ( tally, type ) => {
		if ( type ) {
			tally[ type ] = ( tally[ type ] || 0 ) + 1;
		}
	};
	rows.forEach( ( row ) => {
		const kind = row.split( ':' )[ 0 ];
		const line = form.querySelector( `tr[data-sitechorus-row="${ row }"]` );
		const type = line ? line.getAttribute( 'data-sitechorus-type' ) : '';
		if ( kind === 'post' ) {
			counts.posts++;
			add( counts.post_types, type );
		} else if ( kind === 'term' ) {
			counts.terms++;
			add( counts.taxonomies, type );
		} else if ( kind === 'media' ) {
			counts.media++;
		}
	} );
	return counts;
}

/**
 * The list's filter as the bulk form carries it (its hidden fields), so a
 * dialog and its result come back to the same list.
 *
 * @param {HTMLFormElement} form The bulk form.
 * @return {Object<string,string>} Query arguments by name.
 */
export function filterArgs( form ) {
	const args = {};
	form.querySelectorAll( 'input[type="hidden"]' ).forEach( ( input ) => {
		if ( input.name && input.name !== 'page' ) {
			args[ input.name ] = input.value;
		}
	} );
	return args;
}

/**
 * The dialog page of a bulk action: its view and query arguments.
 *
 * @param {string}                action Bulk action (`mark`, `link`, `leave`, `unleave`, `market_out`, `market_in`).
 * @param {Object<string,string>} filter The list's filter.
 * @param {string[]}              rows   Checked rows (`post:12`), empty with `all`.
 * @param {boolean}               all    Whether everything the filter lists is meant.
 * @return {Object<string,string>} Query arguments.
 */
export function bulkDialogArgs( action, filter, rows, all ) {
	const args = { ...filter, page: 'sitechorus-translations' };
	args.view = action === 'unleave' ? 'leave' : action;
	if ( action === 'leave' || action === 'unleave' ) {
		args.left = action === 'leave' ? '1' : '0';
	}
	// "Leave out of …" and "Show in …" share the market dialog.
	if ( action === 'market_out' || action === 'market_in' ) {
		args.view = 'market';
		args.shown = action === 'market_in' ? '1' : '0';
	}
	if ( all ) {
		args.all = 'filter';
	} else {
		args.objects = rows.join( ',' );
	}
	return args;
}

/**
 * The Translations list's bulk actions: the bar appears once rows are
 * checked, Shift+click checks a range, the check column's header checks
 * the whole page and then offers "Select all 136 that match",
 * "Translate…" opens the Translate dialog with the checked rows ("Translate
 * again…" with "Translate again" ticked), and the other actions open their
 * dialogs.
 *
 * @param {Document|Element} root Where to look.
 */
export function enhanceBulk( root ) {
	const form = root.querySelector( 'form[data-sitechorus-bulk-form]' );
	if ( ! form ) {
		return;
	}
	const bar = form.querySelector( '[data-sitechorus-bulk-bar]' );
	const count = form.querySelector( '[data-sitechorus-bulk-count]' );
	const page = form.querySelector( '[data-sitechorus-select-page]' );
	const matching = form.querySelector( '[data-sitechorus-select-matching]' );
	const matchingBox = matching
		? matching.querySelector( 'input[name="all"]' )
		: null;
	const boxes = () =>
		Array.from( form.querySelectorAll( 'input[name="rows[]"]' ) );
	let last = null;

	const update = () => {
		const checked = checkedRows( form ).length;
		const every = checked > 0 && checked === boxes().length;
		if ( page ) {
			page.checked = every;
			page.indeterminate = checked > 0 && ! every;
		}
		if ( matching ) {
			matching.hidden = ! every;
			if ( ! every && matchingBox ) {
				matchingBox.checked = false;
			}
		}
		if ( bar ) {
			bar.hidden = checked === 0;
		}
		if ( count ) {
			count.textContent = checked
				? sprintf(
						/* translators: %s: Number of rows. */
						_n( '%s checked', '%s checked', checked, 'sitechorus' ),
						formatNumber( checked )
					)
				: '';
		}
	};

	if ( page ) {
		page.addEventListener( 'change', () => {
			boxes().forEach( ( box ) => {
				box.checked = page.checked;
			} );
			update();
		} );
	}

	form.addEventListener( 'click', ( event ) => {
		const box = event.target.closest( 'input[name="rows[]"]' );
		if ( ! box ) {
			return;
		}
		if ( event.shiftKey && last && last !== box ) {
			const list = boxes();
			const [ from, to ] = [
				list.indexOf( last ),
				list.indexOf( box ),
			].sort( ( a, b ) => a - b );
			list.slice( from, to + 1 ).forEach( ( item ) => {
				item.checked = box.checked;
			} );
		}
		last = box;
		update();
	} );
	form.addEventListener( 'change', update );

	form.addEventListener( 'submit', ( event ) => {
		const action = form.elements.bulk ? form.elements.bulk.value : '';
		const rows = checkedRows( form ).map( ( box ) => box.value );
		if ( ! action || ! rows.length ) {
			return;
		}
		const all = Boolean( matchingBox && matchingBox.checked );
		// Everything the filter lists: the server builds the selection (Translate opens with the list's filter).
		if (
			all &&
			( action === 'translate' ||
				action === 'again' ||
				action === 'link' )
		) {
			return;
		}
		const edition = form.elements.edition
			? form.elements.edition.value
			: '';
		// "Translate again…" opens the same dialog with "Translate again" ticked.
		if ( action === 'translate' || action === 'again' ) {
			const translate = window.sitechorus && window.sitechorus.translate;
			if ( ! translate ) {
				return;
			}
			event.preventDefault();
			const objects = rows.map( ( row ) => {
				const [ kind, id ] = row.split( ':' );
				return { kind, id: Number( id ) };
			} );
			const title =
				rows.length === 1
					? (
							form.querySelector(
								`tr[data-sitechorus-row="${ rows[ 0 ] }"] .sc-title-cell a`
							) || {}
						).textContent || ''
					: '';
			translate.open(
				{
					selection: { objects },
					counts: rowCounts( form, rows ),
					editions: edition ? [ edition ] : [],
					title,
					from: 'translations',
					...( action === 'again' ? { again: true } : {} ),
				},
				form.querySelector( 'button[type="submit"]' )
			);
			return;
		}
		if ( typeof window.HTMLDialogElement !== 'function' ) {
			return;
		}
		event.preventDefault();
		const url = new window.URL( form.action, window.location.href );
		Object.entries(
			bulkDialogArgs( action, filterArgs( form ), rows, all )
		).forEach( ( [ name, value ] ) => {
			url.searchParams.set( name, value );
		} );
		openDialog( form.querySelector( 'button[type="submit"]' ), url.href );
	} );

	update();
}

/**
 * A chip of the Translations list, drawn again from a row of
 * `GET /content` and whether a run works on it.
 *
 * @param {Object}  templates   Words, tones, names and addresses the server printed.
 * @param {Object}  row         Row from `GET /content`.
 * @param {string}  edition     Language of the cell.
 * @param {boolean} translating Whether a run works on it.
 * @return {HTMLElement} The chip.
 */
export function chipFor( templates, row, edition, translating ) {
	const entry = ( row.translations || {} )[ edition ] || {
		status: 'missing',
	};
	let chip = entry.conflicts > 0 ? 'decision' : entry.status || 'missing';
	if ( chip === 'left_untranslated' ) {
		// In a market language that does not show it (`reasonFor` says why).
		if ( entry.left_untranslated_by === 'market' ) {
			chip = 'not_in_market';
		}
		// Kept only in its own language, which the chip names.
		if ( entry.left_untranslated_by === 'market_only' ) {
			chip = 'market_only';
		}
	}
	if ( translating ) {
		chip = 'translating';
	}
	const fill = ( template ) =>
		template
			.replace( '{kind}', row.kind )
			.replace( '{id}', String( row.id ) )
			.replace( '{translation}', String( entry.id || '' ) )
			.replace( '{edition}', edition );
	const untranslated = [
		'missing',
		'left_untranslated',
		'not_in_market',
		'market_only',
	].includes( chip );
	let href = '';
	if ( chip === 'translating' ) {
		href = templates.urls.translating;
	} else if ( chip === 'market_page' ) {
		// Shown at the language's own address: the page or archive as visitors see it.
		href = entry.url || '';
	} else if ( untranslated ) {
		href = fill( templates.urls.translate );
	} else if ( row.kind === 'term' ) {
		href = entry.id ? fill( templates.urls.term ) : '';
	} else if ( chip === 'outdated' ) {
		href = fill( templates.urls.changes );
	} else if ( chip === 'draft' ) {
		href = entry.id ? fill( templates.urls.draft ) : '';
	} else {
		href = fill( templates.urls.compare );
	}
	const look = templates.chips[ chip ] || templates.chips.missing;
	const element = document.createElement( href ? 'a' : 'span' );
	element.className = `sc-chip sc-chip--${ look.tone }${
		chip === 'translating' ? ' sc-chip--busy' : ''
	}`;
	if ( href ) {
		element.href = href;
	}
	if ( chip === 'translating' ) {
		const spinner = document.createElement( 'span' );
		spinner.className = 'sc-spin';
		spinner.setAttribute( 'aria-hidden', 'true' );
		element.appendChild( spinner );
	}
	// An outdated chip counts the parts the translation needs when the list knows them, as the server draws it.
	const parts = chip === 'outdated' ? entry.changed_parts : null;
	element.appendChild(
		document.createTextNode(
			Number.isInteger( parts ) && parts > 0
				? sprintf(
						/* translators: %s: Number of parts. */
						_n(
							'Outdated · %s part',
							'Outdated · %s parts',
							parts,
							'sitechorus'
						),
						formatNumber( parts )
					)
				: look.label.replace(
						'{language}',
						( templates.names || {} )[ row.edition ] ||
							row.edition ||
							''
					)
		)
	);
	if ( untranslated ) {
		element.setAttribute(
			'data-sitechorus-translate',
			JSON.stringify( {
				selection: { objects: [ { kind: row.kind, id: row.id } ] },
				editions: [ edition ],
				title: row.title || '',
				from: 'translations',
			} )
		);
		element.setAttribute( 'aria-haspopup', 'dialog' );
	}
	const label = document.createElement( 'span' );
	label.className = 'screen-reader-text';
	label.textContent = ` ${ row.title || '' }`;
	element.appendChild( label );
	return element;
}

/**
 * "Adapted version", the muted text under the chip of one, or nothing for
 * any other version.
 *
 * @param {Object} templates Words the server printed (`adapted`).
 * @param {Object} row       Row from `GET /content`.
 * @param {string} edition   Language of the cell.
 * @return {HTMLElement[]} What goes after the chip.
 */
export function roleFor( templates, row, edition ) {
	const entry = ( row.translations || {} )[ edition ];
	if ( ! entry || entry.role !== 'adaptation' || ! templates.adapted ) {
		return [];
	}
	const element = document.createElement( 'span' );
	element.className = 'sc-role';
	element.textContent = templates.adapted;
	return [ element ];
}

/**
 * Why a market does not show a page or term, the muted text under its
 * chip, or nothing for any other cell.
 *
 * @param {Object} templates Words the server printed (`reasons`, `kinds`, `title`, `names`).
 * @param {Object} row       Row from `GET /content`.
 * @param {string} edition   Language of the cell.
 * @return {HTMLElement[]} What goes after the chip.
 */
export function reasonFor( templates, row, edition ) {
	const entry = ( row.translations || {} )[ edition ] || {};
	const taken = entry.taken_by;
	const unnamed = entry.market_reason === 'address' && ! taken;
	const sentence = ( templates.reasons || {} )[
		unnamed ? 'address_unnamed' : entry.market_reason
	];
	if ( ! sentence ) {
		return [];
	}
	const kinds = ( templates.kinds || {} )[ row.kind ] || {};
	let holder = '';
	if ( taken ) {
		holder = taken.title
			? templates.title.replace( '{title}', () => taken.title )
			: `${ taken.kind } ${ taken.id }`;
	}
	const element = document.createElement( 'span' );
	element.className = 'sc-reason';
	element.textContent = sentence
		.replace(
			'{language}',
			() => ( templates.names || {} )[ edition ] || edition
		)
		.replace( '{kind}', () => kinds[ row.type ] || row.type )
		.replace( '{title}', () => holder );
	return [ element ];
}

/**
 * The pairs (`<kind>:<id>|<edition>`) runs are working on, from the
 * running and queued runs and their items.
 *
 * @param {Function} apiFetch WordPress's api-fetch.
 * @return {Promise<Set<string>>} Pairs.
 */
export async function activePairs( apiFetch ) {
	const lists = await Promise.all(
		[ 'running', 'queued' ].map( ( status ) =>
			apiFetch( {
				path: `/sitechorus/v1/jobs?status=${ status }&limit=20`,
			} )
		)
	);
	const jobs = lists.flatMap( ( list ) => ( list && list.items ) || [] );
	const details = await Promise.all(
		jobs.map( ( job ) =>
			apiFetch( { path: `/sitechorus/v1/jobs/${ job.id }` } )
		)
	);
	const pairs = new Set();
	details.forEach( ( job ) =>
		( job.items || [] ).forEach( ( item ) => {
			if ( item.status === 'waiting' || item.status === 'running' ) {
				pairs.add(
					`${ item.object.kind }:${ item.object.id }|${ item.edition }`
				);
			}
		} )
	);
	return pairs;
}

/**
 * Keeps the Translations list's chips current while runs work on its
 * rows: every five seconds the runs' items, and for the rows they touch
 * (or touched on the last look) `GET /content` with those IDs; and every
 * visible row when the Translate dialog closes after it changed something
 * (the `sitechorus-translated` event).
 *
 * @param {Document|Element} root Where to look.
 */
export function followTranslations( root ) {
	const table = root.querySelector( 'table[data-sitechorus-translations]' );
	const apiFetch = window.wp && window.wp.apiFetch;
	if ( ! table || ! apiFetch ) {
		return;
	}
	let templates;
	try {
		templates = JSON.parse(
			table.getAttribute( 'data-sitechorus-translations' )
		);
	} catch {
		return;
	}
	let busy = new Set(
		Array.from( table.querySelectorAll( '.sc-chip--busy' ) ).map(
			( chip ) =>
				chip.closest( 'tr' ).getAttribute( 'data-sitechorus-row' )
		)
	);

	const refresh = async ( everyRow = false ) => {
		let pairs;
		try {
			pairs = await activePairs( apiFetch );
		} catch {
			return;
		}
		const rows = Array.from(
			table.querySelectorAll( 'tr[data-sitechorus-row]' )
		);
		const touched = new Set( busy );
		if ( everyRow ) {
			rows.forEach( ( row ) =>
				touched.add( row.getAttribute( 'data-sitechorus-row' ) )
			);
		}
		rows.forEach( ( row ) => {
			const key = row.getAttribute( 'data-sitechorus-row' );
			if (
				templates.editions.some( ( edition ) =>
					pairs.has( `${ key }|${ edition }` )
				)
			) {
				touched.add( key );
			}
		} );
		if ( ! touched.size ) {
			return;
		}
		const ids = Array.from( touched ).map(
			( key ) => key.split( ':' )[ 1 ]
		);
		let answer;
		try {
			answer = await apiFetch( {
				path: `/sitechorus/v1/content?include=${ Array.from(
					new Set( ids )
				).join( ',' ) }&limit=100`,
			} );
		} catch {
			return;
		}
		const next = new Set();
		( answer.items || [] ).forEach( ( item ) => {
			const key = `${ item.kind }:${ item.id }`;
			const row = table.querySelector(
				`tr[data-sitechorus-row="${ key }"]`
			);
			if ( ! row || ! touched.has( key ) ) {
				return;
			}
			templates.editions.forEach( ( edition ) => {
				const cell = row.querySelector(
					`[data-sitechorus-chip="${ edition }"]`
				);
				if ( ! cell || item.edition === edition ) {
					return;
				}
				const translating = pairs.has( `${ key }|${ edition }` );
				if ( translating ) {
					next.add( key );
				}
				cell.replaceChildren(
					chipFor( templates, item, edition, translating ),
					...roleFor( templates, item, edition ),
					...( translating
						? []
						: reasonFor( templates, item, edition ) )
				);
			} );
		} );
		busy = next;
	};

	window.setInterval( () => {
		if ( ! document.hidden ) {
			refresh();
		}
	}, REFRESH_MS );

	// The Translate dialog closed after copying or starting a run: redraw
	// every visible row now, so even copies and runs that finished between
	// two looks show their new state.
	document.addEventListener( 'sitechorus-translated', () => refresh( true ) );
}

/**
 * The Job screen follows its run: `GET /jobs/{id}` every five seconds, and
 * when the run moved on, paused or goes on, the page's header, intro and
 * items are reloaded.
 *
 * @param {Document|Element} root Where to look.
 */
export function followJob( root ) {
	const part = root.querySelector( '[data-sitechorus-job]' );
	const apiFetch = window.wp && window.wp.apiFetch;
	if (
		! part ||
		! apiFetch ||
		! [ 'queued', 'running' ].includes(
			part.getAttribute( 'data-sitechorus-job-status' )
		)
	) {
		return;
	}
	const id = part.getAttribute( 'data-sitechorus-job' );
	// What the page shows: a first answer that differs reloads at once.
	let shown = [ 'status', 'done', 'paused' ]
		.map( ( name ) => part.getAttribute( `data-sitechorus-job-${ name }` ) )
		.join( '|' );
	let seen = '';
	const timer = window.setInterval( async () => {
		if ( document.hidden ) {
			return;
		}
		let job;
		try {
			job = await apiFetch( { path: `/sitechorus/v1/jobs/${ id }` } );
		} catch {
			return;
		}
		const state = JSON.stringify( [
			job.status,
			job.progress,
			job.counts,
			job.cancel_requested,
			job.paused,
		] );
		if ( state === seen ) {
			return;
		}
		const first = seen === '';
		seen = state;
		const now = [
			job.status,
			job.progress.done,
			job.paused ? job.paused.next_try_at : '',
		].join( '|' );
		if ( first && shown === now ) {
			return;
		}
		shown = '';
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
		[ '.sc-head', '.sc-intro', '[data-sitechorus-job]' ].forEach(
			( selector ) => {
				const current = document.querySelector(
					`.sitechorus-admin ${ selector }`
				);
				const fresh = page.querySelector(
					`.sitechorus-admin ${ selector }`
				);
				if ( current && fresh ) {
					current.replaceWith( document.importNode( fresh, true ) );
				}
			}
		);
		enhance(
			document.querySelector( '[data-sitechorus-job]' ) || document
		);
		announce(
			[
				sprintf(
					/* translators: 1: Items done, 2: Items. */
					__( '%1$s of %2$s done.', 'sitechorus' ),
					formatNumber( job.progress.done ),
					formatNumber( job.progress.total )
				),
				job.paused ? job.paused.sentence : '',
			]
				.filter( Boolean )
				.join( ' ' )
		);
		if ( ! [ 'queued', 'running' ].includes( job.status ) ) {
			window.clearInterval( timer );
		}
	}, REFRESH_MS );
}

/**
 * The "Add a language" dialog: live search, the summary sentence, the
 * button label, the region select, the language files checkbox and the
 * prefix preview.
 *
 * @param {Document|Element} root Where to look.
 */
export function enhanceAddLanguage( root ) {
	const box = root.querySelector( '[data-sitechorus-add-language]' );
	if ( ! box ) {
		return;
	}
	const site = box.getAttribute( 'data-site' ) || '';
	const search = box.querySelector( '[data-sitechorus-language-search]' );
	const filterForm = box.querySelector( '[data-sitechorus-filter-form]' );
	const list = box.querySelector( '.sc-langlist' );
	const noMatch = box.querySelector( '[data-sitechorus-no-match]' );
	const summary = box.querySelector( '[data-sitechorus-summary]' );
	const button = box.querySelector( '[data-sitechorus-add-button]' );
	const address = box.querySelector( '[data-sitechorus-address]' );
	const prefix = box.querySelector( '[data-sitechorus-prefix]' );
	const preview = box.querySelector( '[data-sitechorus-prefix-preview]' );
	const domain = box.querySelector( 'input[name="domain"]' );
	const region = box.querySelector( '[data-sitechorus-region-select]' );
	const install = box.querySelector( '[data-sitechorus-install]' );
	const installLabel = box.querySelector( '[data-sitechorus-install-label]' );
	const groups = region
		? Array.from( region.querySelectorAll( 'optgroup' ) ).map( ( group ) =>
				group.cloneNode( true )
			)
		: [];
	const plain =
		region && region.options[ 0 ] ? region.options[ 0 ].textContent : '';
	let timer = null;

	if ( filterForm ) {
		filterForm.addEventListener( 'submit', ( event ) =>
			event.preventDefault()
		);
	}
	if ( address && ! address.querySelector( '[aria-invalid="true"]' ) ) {
		address.open = false;
	}

	const chosenRadio = () =>
		box.querySelector( 'input[name="language"]:checked' );

	/**
	 * The chosen language when the site has it already and no region is
	 * chosen: it can be added again only for a region.
	 *
	 * @return {HTMLInputElement|null} Its radio.
	 */
	const withoutRegion = () => {
		const radio = chosenRadio();
		return radio && 'added' in radio.dataset && ! ( region && region.value )
			? radio
			: null;
	};

	/**
	 * The chosen language, or its chosen region.
	 *
	 * @return {Object|null} `name`, `locale`, `prefix`, `files`.
	 */
	const chosen = () => {
		const radio = chosenRadio();
		if ( ! radio ) {
			return null;
		}
		const option =
			region && region.value
				? region.options[ region.selectedIndex ]
				: null;
		return {
			tag: option ? option.value : radio.value,
			name: option ? option.dataset.name : radio.dataset.name,
			locale: option ? option.dataset.locale : radio.dataset.locale,
			prefix: option ? option.value.toLowerCase() : radio.dataset.prefix,
			files: option ? 'missing' : radio.dataset.files,
		};
	};

	const mode = () => {
		const checked = box.querySelector(
			'input[name="address_mode"]:checked'
		);
		return checked ? checked.value : 'prefix';
	};

	const update = () => {
		const language = chosen();
		if ( ! language ) {
			if ( button ) {
				button.disabled = true;
			}
			return;
		}
		const added = withoutRegion();
		if ( added ) {
			const example = region
				? Array.from( region.options ).find(
						( option ) => option.value && ! option.disabled
					)
				: null;
			if ( summary ) {
				summary.textContent = sprintf(
					/* translators: 1: Language name, such as "German", 2: Region, such as "Austria". */
					__(
						'%1$s is already on your site. To add it for another country, choose a region, such as %2$s.',
						'sitechorus'
					),
					added.dataset.name,
					example ? example.textContent : ''
				);
			}
			if ( button ) {
				button.disabled = true;
				button.textContent = __( 'Add the language', 'sitechorus' );
			}
			if ( install ) {
				install.hidden = true;
			}
			return;
		}
		let where;
		if ( mode() === 'domain' && domain && domain.value ) {
			where = domain.value.trim();
		} else {
			where = `${ site }${
				( prefix && prefix.value.trim() ) || language.prefix
			}/`;
		}
		if ( summary ) {
			summary.textContent = sprintf(
				/* translators: 1: Language name, 2: Address, such as "example.com/en/". */
				__(
					'%1$s will be at %2$s, hidden until you go live.',
					'sitechorus'
				),
				language.name,
				where
			);
		}
		if ( button ) {
			button.disabled = false;
			button.textContent = sprintf(
				/* translators: %s: Language name. */
				__( 'Add %s', 'sitechorus' ),
				language.name
			);
		}
		if ( install ) {
			install.hidden = language.files === 'installed';
			if ( installLabel ) {
				installLabel.textContent = sprintf(
					/* translators: 1: Language name, 2: WordPress locale. */
					__(
						"Install WordPress's language files for %1$s (%2$s)",
						'sitechorus'
					),
					language.name,
					language.locale
				);
			}
		}
	};

	/**
	 * The region a search such as "Austria" meant: the only free one that
	 * matches, when the language itself does not.
	 *
	 * @param {HTMLInputElement|null} radio The chosen language.
	 * @return {string} Its tag; empty for none.
	 */
	const searchedRegion = ( radio ) => {
		const query = search ? fold( search.value.trim() ) : '';
		const label = radio ? radio.closest( 'label' ) : null;
		if (
			! query ||
			! label ||
			matchesWordStart( label.getAttribute( 'data-search' ) || '', query )
		) {
			return '';
		}
		const matches = Array.from( region.options ).filter(
			( option ) =>
				! option.disabled &&
				matchesWordStart(
					option.getAttribute( 'data-search' ) || '',
					query
				)
		);
		return matches.length === 1 ? matches[ 0 ].value : '';
	};

	const showRegions = () => {
		if ( ! region ) {
			return;
		}
		const radio = chosenRadio();
		const tag = radio ? radio.value : '';
		const kept = region.value;
		region
			.querySelectorAll( 'optgroup' )
			.forEach( ( group ) => group.remove() );
		const group = groups.find(
			( candidate ) => candidate.dataset.language === tag
		);
		const details = region.closest( 'details' );
		if ( region.options[ 0 ] ) {
			region.options[ 0 ].textContent =
				radio && 'added' in radio.dataset
					? __( 'Choose a region', 'sitechorus' )
					: plain;
		}
		if ( group ) {
			Array.from( group.children ).forEach( ( option ) =>
				region.appendChild( option.cloneNode( true ) )
			);
		}
		region.value =
			group && group.querySelector( `option[value="${ kept }"]` )
				? kept
				: searchedRegion( radio );
		if ( details ) {
			details.hidden = ! group;
			if ( region.value || withoutRegion() ) {
				details.open = true;
			}
		}
	};

	const checkPrefix = () => {
		const language = chosen();
		if ( ! preview || ! prefix || ! language || withoutRegion() ) {
			return;
		}
		const value = prefix.value.trim();
		if ( ! value ) {
			preview.textContent = '';
			prefix.removeAttribute( 'aria-invalid' );
			return;
		}
		// WordPress's api-fetch, with the REST nonce of the logged-in person.
		const apiFetch = window.wp && window.wp.apiFetch;
		if ( ! apiFetch ) {
			return;
		}
		apiFetch( {
			path: '/sitechorus/v1/editions?dry_run=true',
			method: 'POST',
			data: {
				id: language.tag.toLowerCase(),
				language: language.tag,
				locale: language.locale,
				name: language.name,
				address: { mode: 'prefix', prefix: value },
			},
		} )
			.then( () => {
				preview.textContent = '';
				prefix.removeAttribute( 'aria-invalid' );
			} )
			.catch( ( error ) => {
				const problems =
					( error &&
						error.data &&
						error.data.details &&
						error.data.details.errors ) ||
					[];
				const problem = problems.find(
					( item ) =>
						item.field && item.field.indexOf( 'address' ) === 0
				);
				preview.textContent = problem ? problem.message : '';
				if ( problem ) {
					prefix.setAttribute( 'aria-invalid', 'true' );
				} else {
					prefix.removeAttribute( 'aria-invalid' );
				}
			} );
	};

	if ( search && list ) {
		search.addEventListener( 'input', () => {
			const query = fold( search.value.trim() );
			let shown = 0;
			let group = null;
			let groupShown = 0;
			const close = () => {
				if ( group ) {
					group.hidden = groupShown === 0;
				}
			};
			Array.from( list.children ).forEach( ( child ) => {
				if ( child.classList.contains( 'sc-group' ) ) {
					close();
					group = child;
					groupShown = 0;
				} else if ( child.tagName === 'LABEL' ) {
					const match = [ 'data-search', 'data-search-regions' ].some(
						( name ) =>
							matchesWordStart(
								child.getAttribute( name ) || '',
								query
							)
					);
					child.hidden = ! match;
					if ( match ) {
						shown++;
						groupShown++;
					}
				}
			} );
			close();
			if ( noMatch ) {
				noMatch.hidden = shown > 0;
			}
		} );
	}

	box.addEventListener( 'change', ( event ) => {
		if ( event.target.name === 'language' ) {
			showRegions();
		}
		if ( [ 'language', 'region' ].includes( event.target.name ) ) {
			if ( prefix ) {
				prefix.placeholder = chosen() ? chosen().prefix : '';
			}
			checkPrefix();
		}
		update();
	} );
	if ( prefix ) {
		prefix.addEventListener( 'input', () => {
			update();
			window.clearTimeout( timer );
			timer = window.setTimeout( checkPrefix, 400 );
		} );
	}
	if ( domain ) {
		domain.addEventListener( 'input', update );
	}

	showRegions();
	update();
}

/**
 * Enhances a page or a dialog.
 *
 * @param {Document|Element} root Where to look.
 */
export function enhance( root ) {
	root.querySelectorAll( '[data-sitechorus-no-js]' ).forEach( ( element ) => {
		element.hidden = true;
	} );
	rememberDisclosures( root );
	enhanceOnePerLanguage( root );
	enhanceAddLanguage( root );
	enhanceBulk( root );
	enhanceStrings( root, announce );
	enhanceSettings( root, announce );
	// Last, so the fields it compares with are as the other parts left them.
	enhanceUnsavedChanges( root );
}

/**
 * Starts the script on a SiteChorus screen.
 */
export function start() {
	if ( typeof window.HTMLDialogElement === 'function' ) {
		document.addEventListener( 'click', ( event ) => {
			const opener = event.target.closest( 'a[data-sitechorus-dialog]' );
			if (
				! opener ||
				event.defaultPrevented ||
				event.button !== 0 ||
				event.metaKey ||
				event.ctrlKey ||
				event.shiftKey ||
				event.altKey
			) {
				return;
			}
			event.preventDefault();
			openDialog( opener );
		} );
		document.addEventListener( 'submit', ( event ) => {
			const form = event.target;
			if (
				! ( form instanceof window.HTMLFormElement ) ||
				! form.hasAttribute( 'data-sitechorus-dialog' ) ||
				event.defaultPrevented ||
				( form.getAttribute( 'method' ) || 'get' ).toLowerCase() !==
					'get'
			) {
				return;
			}
			event.preventDefault();
			const url = new window.URL( form.action, window.location.href );
			url.search = new window.URLSearchParams(
				new window.FormData( form )
			).toString();
			openDialog( event.submitter || form, url.toString() );
		} );
	}
	enhance( document );
	enableReorder( document );
	refreshWorkInProgress();
	followTranslations( document );
	followJob( document );
	followSeoCheck( document, announce, enhance );
}

if ( typeof document !== 'undefined' && ! window.sitechorusAdminStarted ) {
	window.sitechorusAdminStarted = true;
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}
