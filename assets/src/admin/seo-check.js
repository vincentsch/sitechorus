/**
 * The Search engines screen with JavaScript: while a check is queued or
 * running, `GET /seo/check` every three seconds, its progress in the
 * screen's sentence, and the result in place once it is there. Without
 * JavaScript "Refresh" loads the screen again.
 */
const API = '/sitechorus/v1';
const PART = '[data-sitechorus-seo-check]';
export const CHECK_POLL_MS = 3000;

/**
 * Whether a check with this status is still at work.
 *
 * @param {string|null} status The check's `status`.
 * @return {boolean} Whether it is queued or running.
 */
export function isWorking( status ) {
	return 'queued' === status || 'running' === status;
}

/**
 * The part of the screen the check fills, as the server shows it now.
 *
 * @return {Promise<HTMLElement|null>} The part, or null when the answer has none.
 */
async function freshPart() {
	const response = await window.fetch( window.location.href, {
		credentials: 'same-origin',
		headers: { Accept: 'text/html' },
	} );
	const page = new window.DOMParser().parseFromString(
		await response.text(),
		'text/html'
	);
	return page.querySelector( PART );
}

/**
 * What stands for a focused control of the old part in the new one: the
 * same link, looked for in its disclosure and its group first because
 * findings can share a link, then its disclosure, then the part's button.
 *
 * @param {HTMLElement} active The focused control of the old part.
 * @param {HTMLElement} next   The new part.
 * @return {HTMLElement|null} The control to focus.
 */
function sameControl( active, next ) {
	const box = active.closest( 'details[id]' );
	const list = active.closest( 'ul[aria-labelledby]' );
	const sameBox = box && next.querySelector( `details[id="${ box.id }"]` );
	const sameList =
		list &&
		next.querySelector(
			`ul[aria-labelledby="${ list.getAttribute( 'aria-labelledby' ) }"]`
		);
	const links = [ sameBox, sameList, next ]
		.filter( ( place ) => place && active.href )
		.flatMap( ( place ) =>
			Array.from( place.querySelectorAll( 'a[href]' ) )
		);
	return (
		links.find(
			( link ) =>
				link.href === active.href &&
				! link.closest( 'details:not([open])' )
		) ||
		( sameBox && sameBox.querySelector( 'summary' ) ) ||
		next.querySelector( 'button, a[href]' )
	);
}

/**
 * Puts the new part in place of the old one. What the reader opened stays
 * open, and focus inside the old part goes to the same place of the new
 * one, so a keyboard user does not start again at the top.
 *
 * @param {HTMLElement} part  The part on the screen.
 * @param {HTMLElement} fresh The part as the server shows it now.
 * @return {HTMLElement} The new part on the screen.
 */
export function replacePart( part, fresh ) {
	const next = document.importNode( fresh, true );
	const active = part.ownerDocument.activeElement;
	const inside = part.contains( active );
	next.querySelectorAll( 'details[id]' ).forEach( ( box ) => {
		const before = part.querySelector( `details[id="${ box.id }"]` );
		box.open = before ? before.open : box.open;
	} );
	part.replaceWith( next );
	if ( inside ) {
		sameControl( active, next )?.focus();
	}
	return next;
}

/**
 * Follows a check that is queued or running, then shows its result.
 *
 * @param {Document|Element} root     Where to look.
 * @param {Function}         announce Announces a sentence.
 * @param {Function}         enhance  Enhances a new part of the page.
 */
export function followSeoCheck( root, announce, enhance ) {
	const apiFetch = window.wp && window.wp.apiFetch;
	const part = root.querySelector( PART );
	if (
		! part ||
		! apiFetch ||
		! isWorking( part.getAttribute( 'data-sitechorus-seo-check' ) )
	) {
		return;
	}
	const sentence = part.querySelector( '[data-sitechorus-progress]' );
	const look = async () => {
		if ( document.hidden ) {
			wait();
			return;
		}
		try {
			const check = await apiFetch( { path: `${ API }/seo/check` } );
			if ( isWorking( check.status ) ) {
				if ( sentence ) {
					sentence.textContent = check.sentence;
				}
				wait();
				return;
			}
			const fresh = await freshPart();
			if ( ! fresh ) {
				window.location.reload();
				return;
			}
			enhance( replacePart( part, fresh ) );
			announce( check.sentence );
			// Someone may have started another one meanwhile.
			followSeoCheck( root, announce, enhance );
		} catch {
			// The server did not answer; the next look asks again.
			wait();
		}
	};
	const wait = () => window.setTimeout( look, CHECK_POLL_MS );
	wait();
}
