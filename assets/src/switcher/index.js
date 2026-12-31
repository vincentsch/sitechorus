/**
 * Keyboard, pointer and placement behaviour of the dropdown language switcher.
 *
 * The dropdown is a <details> element, so it opens and closes without
 * JavaScript. This adds: Escape closes it and returns focus to the summary,
 * a click or focus outside closes it, and the arrow keys, Home and End move
 * between its links. When it opens, its list is placed so that it stays on
 * the screen: from the switcher's start edge, from its end edge, or moved
 * along so that it fits (or so that its first links can be reached when
 * nothing fits), again while it is open and the window is resized. A click
 * on the summary and the arrow keys open it and place its list in the same
 * step, before the browser paints it; the toggle event, which comes after
 * the paint, places a dropdown opened in any other way, and one opened
 * before this script ran is placed when the script starts. The
 * stylesheet's own placement stays for pages without JavaScript. The
 * listeners are delegated, so switchers added later work too. No texts:
 * everything visible comes from the page.
 */
import './style.css';

const DROPDOWN = 'details.sitechorus-switcher--dropdown';
const LIST = '.sitechorus-switcher__list';
const PLACEMENT = 'data-sitechorus-open';
const SHIFT = '--sitechorus-open-shift';
// The widest a classic scrollbar gets, in CSS pixels.
const SCROLLBAR = 25;
const enhanced = new WeakSet();
const opened = new Set();
let frame = 0;
let listening = false;

function linksOf( details ) {
	return Array.from( details.querySelectorAll( LIST + ' a[href]' ) );
}

function onKeydown( event ) {
	const { key, target } = event;
	const details = target.closest && target.closest( DROPDOWN );
	if ( ! details ) {
		return;
	}
	const summary = details.querySelector( 'summary' );
	const links = linksOf( details );
	const last = links.length - 1;
	const index = links.indexOf( target );
	const arrow = key === 'ArrowDown' || key === 'ArrowUp';
	const down = key === 'ArrowDown';
	let next = null;

	if ( key === 'Escape' && details.open ) {
		details.open = false;
		follow( details );
		next = summary;
	} else if ( arrow && target === summary ) {
		details.open = true;
		follow( details );
		next = links[ down ? 0 : last ];
	} else if ( arrow && index >= 0 ) {
		next = links[ ( index + ( down ? 1 : last ) ) % links.length ];
	} else if ( details.open && ( key === 'Home' || key === 'End' ) ) {
		next = links[ key === 'Home' ? 0 : last ];
	}

	if ( next ) {
		event.preventDefault();
		next.focus();
	}
}

function closeOthers( event ) {
	const root = event.currentTarget;
	root.querySelectorAll( DROPDOWN + '[open]' ).forEach( ( details ) => {
		if ( ! details.contains( event.target ) ) {
			details.open = false;
		}
	} );
}

/**
 * Whether the dropdown is laid out from right to left.
 *
 * @param {HTMLDetailsElement} details The dropdown.
 * @return {boolean} True for right to left.
 */
function isRtl( details ) {
	const direction = window.getComputedStyle( details ).direction;
	if ( direction ) {
		return direction === 'rtl';
	}
	const marked = details.closest( '[dir]' );
	return !! marked && marked.getAttribute( 'dir' ).toLowerCase() === 'rtl';
}

/**
 * Takes away the placement this script set, so the stylesheet's applies.
 *
 * @param {HTMLDetailsElement} details The dropdown.
 */
function clearPlacement( details ) {
	details.removeAttribute( PLACEMENT );
	details.style.removeProperty( SHIFT );
}

/**
 * Where the visible part of the window starts, in the coordinates boxes
 * are measured in: 0, or the width of a scrollbar on the left, where
 * Firefox puts it for a right-to-left interface. The root element's left
 * edge gives it, with the page's scroll position added back; an offset
 * wider than a scrollbar is no scrollbar and counts as 0.
 *
 * @return {number} Pixels.
 */
function visibleLeft() {
	const offset =
		document.documentElement.getBoundingClientRect().left +
		( window.scrollX || 0 );
	return offset > 0 && offset <= SCROLLBAR ? offset : 0;
}

/**
 * Places an open dropdown's list so that it stays on the screen. Distances
 * run along the line in the page's direction: 0 is the screen's start edge
 * (the left one from left to right, the right one from right to left) and
 * `screen` its end edge. A list that fits where the stylesheet put it stays
 * there. Otherwise it opens from whichever edge of the switcher keeps it on
 * the screen, start first; when neither does, it moves towards the start
 * until it fits, and a list wider than the screen starts at the screen's
 * start edge, so its first links can be reached.
 *
 * @param {HTMLDetailsElement} details The open dropdown.
 */
function place( details ) {
	const list = details.querySelector( LIST );
	clearPlacement( details );
	if ( ! list || ! details.open ) {
		return;
	}

	const screen = document.documentElement.clientWidth;
	const left = visibleLeft();
	const rtl = isRtl( details );
	const along = ( box ) =>
		rtl
			? {
					start: left + screen - box.right,
					end: left + screen - box.left,
				}
			: { start: box.left - left, end: box.right - left };
	const box = list.getBoundingClientRect();
	const width = box.right - box.left;
	const fits = ( start ) => start >= -0.5 && start + width <= screen + 0.5;

	if ( fits( along( box ).start ) ) {
		return;
	}
	const own = along( details.getBoundingClientRect() );
	if ( fits( own.start ) ) {
		details.setAttribute( PLACEMENT, 'start' );
	} else if ( fits( own.end - width ) ) {
		details.setAttribute( PLACEMENT, 'end' );
	} else {
		const start = Math.max( 0, screen - width );
		details.setAttribute( PLACEMENT, 'shift' );
		details.style.setProperty(
			SHIFT,
			`${ Math.round( start - own.start ) }px`
		);
	}
}

function placeOpened() {
	frame = 0;
	opened.forEach( ( details ) => {
		if ( details.isConnected && details.open ) {
			place( details );
		} else {
			opened.delete( details );
		}
	} );
}

function onResize() {
	if ( opened.size && ! frame ) {
		frame = window.requestAnimationFrame( placeOpened );
	}
}

/**
 * Follows a dropdown's state: an open one is placed and placed again on
 * resize, a closed one loses the placement.
 *
 * @param {HTMLDetailsElement} details The dropdown.
 */
function follow( details ) {
	if ( details.open ) {
		opened.add( details );
		place( details );
	} else {
		opened.delete( details );
		clearPlacement( details );
	}
}

function onToggle( event ) {
	const details = event.target;
	if ( details.matches && details.matches( DROPDOWN ) ) {
		follow( details );
	}
}

/**
 * Opens or closes a dropdown on a click on its summary, as the browser
 * would, and places its list in the same step, so the list is never
 * painted where it does not fit. The browser sends the click for Enter and
 * Space on the summary too. A click another script already prevented is
 * left alone, so the dropdown stays as that script wants it.
 *
 * @param {MouseEvent} event The click.
 */
function onSummaryClick( event ) {
	const summary =
		event.target.closest && event.target.closest( DROPDOWN + ' > summary' );
	if ( ! summary || event.defaultPrevented ) {
		return;
	}
	const details = summary.parentNode;
	event.preventDefault();
	details.open = ! details.open;
	follow( details );
}

/**
 * Adds the dropdown behaviour to every switcher inside root (once per root).
 *
 * @param {Document|Element} root Where the switchers are.
 */
export function enhance( root = document ) {
	if ( enhanced.has( root ) ) {
		return;
	}
	enhanced.add( root );
	if ( ! listening ) {
		listening = true;
		window.addEventListener( 'resize', onResize, { passive: true } );
	}
	root.addEventListener( 'keydown', onKeydown );
	root.addEventListener( 'click', onSummaryClick );
	root.addEventListener( 'click', closeOthers );
	root.addEventListener( 'focusin', closeOthers );
	// The toggle event does not bubble, so it is caught on its way down.
	root.addEventListener( 'toggle', onToggle, true );
	// A dropdown a visitor opened before this script ran sent its toggle
	// event before anything listened.
	root.querySelectorAll( DROPDOWN + '[open]' ).forEach( follow );
}

enhance();
