/**
 * The dropdown language switcher: Escape, arrow keys and outside clicks.
 */
import { enhance } from '../../assets/src/switcher';

const MARKUP = `
<a id="outside" href="#outside">Outside</a>
<details class="sitechorus-switcher sitechorus-switcher--dropdown">
	<summary aria-label="Language: Deutsch. Change language" lang="de" class="sitechorus-switcher__toggle">Deutsch</summary>
	<ul class="sitechorus-switcher__list">
		<li class="sitechorus-switcher__item lang-item lang-item-de current-lang"><span aria-current="true" lang="de" class="sitechorus-switcher__link">Deutsch</span></li>
		<li class="sitechorus-switcher__item lang-item lang-item-en"><a class="sitechorus-switcher__link" href="https://example.test/tomatoes/" hreflang="en" lang="en">English</a></li>
		<li class="sitechorus-switcher__item lang-item lang-item-fr sitechorus-switcher__item--home"><a class="sitechorus-switcher__link" href="https://example.test/fr/" hreflang="fr" lang="fr">Français<span class="screen-reader-text"> (page d'accueil)</span></a></li>
		<li class="sitechorus-switcher__item lang-item lang-item-it sitechorus-switcher__item--disabled"><span class="sitechorus-switcher__link" aria-disabled="true" lang="it">Italiano<span class="screen-reader-text"> (non disponibile in italiano)</span></span></li>
	</ul>
</details>`;

function press( element, key ) {
	const event = new window.KeyboardEvent( 'keydown', {
		key,
		bubbles: true,
		cancelable: true,
	} );
	element.dispatchEvent( event );
	return event;
}

describe( 'dropdown switcher', () => {
	let details, summary, english, french;

	beforeEach( () => {
		document.body.innerHTML = MARKUP;
		enhance( document );
		details = document.querySelector( 'details' );
		summary = details.querySelector( 'summary' );
		[ english, french ] = details.querySelectorAll( 'a[href]' );
	} );

	it( 'closes on Escape and moves focus to the summary', () => {
		details.open = true;
		french.focus();

		const event = press( french, 'Escape' );

		expect( details.open ).toBe( false );
		expect( document.activeElement ).toBe( summary );
		expect( event.defaultPrevented ).toBe( true );
	} );

	it( 'leaves Escape alone while closed', () => {
		summary.focus();
		expect( press( summary, 'Escape' ).defaultPrevented ).toBe( false );
	} );

	it( 'opens on ArrowDown from the summary and focuses the first link', () => {
		summary.focus();

		const event = press( summary, 'ArrowDown' );

		expect( details.open ).toBe( true );
		expect( document.activeElement ).toBe( english );
		expect( event.defaultPrevented ).toBe( true );
	} );

	it( 'moves between links with the arrow keys, wrapping around', () => {
		details.open = true;
		english.focus();

		press( english, 'ArrowDown' );
		expect( document.activeElement ).toBe( french );
		press( french, 'ArrowDown' );
		expect( document.activeElement ).toBe( english );
		press( english, 'ArrowUp' );
		expect( document.activeElement ).toBe( french );
		press( french, 'ArrowUp' );
		expect( document.activeElement ).toBe( english );
	} );

	it( 'goes to the first and last link with Home and End', () => {
		details.open = true;
		english.focus();

		press( english, 'End' );
		expect( document.activeElement ).toBe( french );
		press( french, 'Home' );
		expect( document.activeElement ).toBe( english );
	} );

	it( 'leaves other keys alone', () => {
		details.open = true;
		english.focus();
		expect( press( english, 'Enter' ).defaultPrevented ).toBe( false );
		expect( press( english, 'a' ).defaultPrevented ).toBe( false );
	} );

	it( 'closes on a click outside, not on a click inside', () => {
		details.open = true;

		english.addEventListener( 'click', ( event ) =>
			event.preventDefault()
		);
		english.click();
		expect( details.open ).toBe( true );

		document.getElementById( 'outside' ).click();
		expect( details.open ).toBe( false );
	} );

	it( 'closes when focus moves outside', () => {
		details.open = true;
		english.focus();

		document.getElementById( 'outside' ).focus();

		expect( details.open ).toBe( false );
	} );
} );

/**
 * Where the open list goes. jsdom has no layout, so the boxes are stubbed:
 * the switcher's box is fixed, and the list's box follows the placement the
 * script set (or the stylesheet's, `start` unless a row's rule puts it at
 * the end), as the browser would draw it.
 */
describe( 'dropdown placement', () => {
	let details, list;

	/**
	 * Stubs the screen's width and the boxes.
	 *
	 * @param {Object}           layout           The layout.
	 * @param {number}           layout.screen    Screen width, without a scrollbar.
	 * @param {number}           layout.scrollbar Width of a scrollbar on the left; the page shows x from there to there plus `screen`.
	 * @param {number[]}         layout.switcher  The switcher's left and right.
	 * @param {number}           layout.width     The list's width.
	 * @param {'start'|'end'}    layout.css       Where the stylesheet opens it.
	 * @param {function(): void} layout.read      Called on every box read.
	 */
	function stub( {
		screen,
		scrollbar = 0,
		switcher,
		width,
		css = 'start',
		read = () => {},
	} ) {
		const [ left, right ] = switcher;
		const rtl = 'rtl' === document.documentElement.dir;
		Object.defineProperty( document.documentElement, 'clientWidth', {
			configurable: true,
			get: () => screen,
		} );
		document.documentElement.getBoundingClientRect = () => {
			read();
			return {
				left: scrollbar,
				right: scrollbar + screen,
				top: 0,
				bottom: 800,
				width: screen,
			};
		};
		details.getBoundingClientRect = () => {
			read();
			return { left, right, top: 0, bottom: 24, width: right - left };
		};
		list.getBoundingClientRect = () => {
			read();
			const placement = details.getAttribute( 'data-sitechorus-open' );
			const shift =
				parseFloat(
					details.style.getPropertyValue( '--sitechorus-open-shift' )
				) || 0;
			let start;
			if ( 'shift' === placement ) {
				start = rtl ? right - shift : left + shift;
			} else if ( 'end' === ( placement || css ) ) {
				start = rtl ? left + width : right - width;
			} else {
				start = rtl ? right : left;
			}
			const box = rtl
				? { left: start - width, right: start }
				: { left: start, right: start + width };
			return { ...box, top: 24, bottom: 120, width };
		};
	}

	/**
	 * Opens or closes the dropdown and waits for its toggle event.
	 *
	 * @param {boolean} open Whether to open it.
	 */
	async function toggle( open ) {
		details.open = open;
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
	}

	/**
	 * Waits for the next animation frame.
	 */
	function nextFrame() {
		return new Promise( ( resolve ) =>
			window.requestAnimationFrame( () => resolve() )
		);
	}

	beforeEach( () => {
		document.documentElement.dir = 'ltr';
		document.body.innerHTML = MARKUP;
		enhance( document );
		details = document.querySelector( 'details' );
		list = details.querySelector( '.sitechorus-switcher__list' );
	} );

	afterEach( () => {
		document.documentElement.removeAttribute( 'dir' );
		delete document.documentElement.getBoundingClientRect;
	} );

	it( 'opens from the end edge when the list would reach past the screen', async () => {
		stub( { screen: 390, switcher: [ 300, 360 ], width: 160 } );

		await toggle( true );

		expect( details.getAttribute( 'data-sitechorus-open' ) ).toBe( 'end' );
	} );

	it( 'keeps the start placement when the list fits', async () => {
		stub( { screen: 390, switcher: [ 20, 80 ], width: 160 } );

		await toggle( true );

		expect( details.hasAttribute( 'data-sitechorus-open' ) ).toBe( false );
	} );

	it( 'opens from the start edge when a row opens it from the end and it would not fit', async () => {
		stub( { screen: 390, switcher: [ 20, 80 ], width: 160, css: 'end' } );

		await toggle( true );

		expect( details.getAttribute( 'data-sitechorus-open' ) ).toBe(
			'start'
		);
	} );

	it( 'forgets the placement when it closes and measures again when it opens', async () => {
		stub( { screen: 390, switcher: [ 300, 360 ], width: 160 } );
		await toggle( true );
		expect( details.getAttribute( 'data-sitechorus-open' ) ).toBe( 'end' );

		await toggle( false );
		expect( details.hasAttribute( 'data-sitechorus-open' ) ).toBe( false );

		// The header changed: the switcher now sits at the start of a line.
		stub( { screen: 390, switcher: [ 20, 80 ], width: 160 } );
		await toggle( true );
		expect( details.hasAttribute( 'data-sitechorus-open' ) ).toBe( false );
	} );

	it( 'opens towards the screen from right to left', async () => {
		document.documentElement.dir = 'rtl';
		// The switcher at the line's end, which is the screen's left edge.
		stub( { screen: 390, switcher: [ 30, 90 ], width: 160 } );

		await toggle( true );

		expect( details.getAttribute( 'data-sitechorus-open' ) ).toBe( 'end' );
		const box = list.getBoundingClientRect();
		expect( box.left ).toBeGreaterThanOrEqual( 0 );
		expect( box.right ).toBeLessThanOrEqual( 390 );
	} );

	it( 'keeps the start placement from right to left when the list fits', async () => {
		document.documentElement.dir = 'rtl';
		stub( { screen: 390, switcher: [ 300, 360 ], width: 160 } );

		await toggle( true );

		expect( details.hasAttribute( 'data-sitechorus-open' ) ).toBe( false );
	} );

	it( 'moves a list that fits at neither edge until it fits', async () => {
		stub( { screen: 390, switcher: [ 150, 230 ], width: 300 } );

		await toggle( true );

		expect( details.getAttribute( 'data-sitechorus-open' ) ).toBe(
			'shift'
		);
		const box = list.getBoundingClientRect();
		expect( box.left ).toBe( 90 );
		expect( box.right ).toBe( 390 );
	} );

	it( 'starts a list wider than the screen at the screen start edge', async () => {
		document.documentElement.dir = 'rtl';
		stub( { screen: 300, switcher: [ 100, 160 ], width: 340 } );

		await toggle( true );

		expect( details.getAttribute( 'data-sitechorus-open' ) ).toBe(
			'shift'
		);
		// From right to left the start edge is the right one.
		expect( list.getBoundingClientRect().right ).toBe( 300 );
	} );

	it( 'measures from a scrollbar on the left, where Firefox puts it for a right-to-left interface', async () => {
		document.documentElement.dir = 'rtl';
		// A 390 px window with a 16 px scrollbar on the left shows x 16 to
		// 390; the list opens from the switcher's right edge, x 220 to 380.
		stub( {
			screen: 374,
			scrollbar: 16,
			switcher: [ 320, 380 ],
			width: 160,
		} );

		await toggle( true );

		expect( details.hasAttribute( 'data-sitechorus-open' ) ).toBe( false );
	} );

	it( 'keeps a moved list clear of a scrollbar on the left', async () => {
		document.documentElement.dir = 'rtl';
		stub( {
			screen: 374,
			scrollbar: 16,
			switcher: [ 150, 230 ],
			width: 300,
		} );

		await toggle( true );

		expect( details.getAttribute( 'data-sitechorus-open' ) ).toBe(
			'shift'
		);
		const box = list.getBoundingClientRect();
		expect( box.left ).toBe( 16 );
		expect( box.right ).toBe( 316 );
	} );

	it( 'places the open list again when the window is resized', async () => {
		stub( { screen: 1280, switcher: [ 300, 360 ], width: 160 } );
		await toggle( true );
		expect( details.hasAttribute( 'data-sitechorus-open' ) ).toBe( false );

		// On a phone the switcher ends up at the end of the line.
		stub( { screen: 390, switcher: [ 300, 360 ], width: 160 } );
		window.dispatchEvent( new window.Event( 'resize' ) );
		await nextFrame();

		expect( details.getAttribute( 'data-sitechorus-open' ) ).toBe( 'end' );
	} );

	// The browser paints between opening a dropdown and its toggle event, so
	// a list placed only there is drawn where it does not fit and then jumps.
	// Enter on the summary reaches the page as the click the browser sends
	// for it.
	for ( const how of [ 'click', 'Enter', 'ArrowDown' ] ) {
		it( `places the list in the same step as it opens by ${ how }, before the next frame`, () => {
			stub( { screen: 390, switcher: [ 300, 360 ], width: 160 } );
			const summary = details.querySelector( 'summary' );

			if ( 'ArrowDown' === how ) {
				press( summary, 'ArrowDown' );
			} else {
				if ( 'Enter' === how ) {
					press( summary, 'Enter' );
				}
				summary.click();
			}

			expect( details.open ).toBe( true );
			expect( details.getAttribute( 'data-sitechorus-open' ) ).toBe(
				'end'
			);
		} );
	}

	it( 'closes on a click on the summary and forgets the placement in the same step', () => {
		stub( { screen: 390, switcher: [ 300, 360 ], width: 160 } );
		const summary = details.querySelector( 'summary' );
		summary.click();
		expect( details.getAttribute( 'data-sitechorus-open' ) ).toBe( 'end' );

		summary.click();

		expect( details.open ).toBe( false );
		expect( details.hasAttribute( 'data-sitechorus-open' ) ).toBe( false );
	} );

	it( 'leaves a click on the summary alone that another script prevented', () => {
		stub( { screen: 390, switcher: [ 300, 360 ], width: 160 } );
		const summary = details.querySelector( 'summary' );
		summary.addEventListener( 'click', ( event ) =>
			event.preventDefault()
		);

		summary.click();

		expect( details.open ).toBe( false );
		expect( details.hasAttribute( 'data-sitechorus-open' ) ).toBe( false );
	} );

	it( 'places a dropdown a visitor opened before the script ran, also when the window is resized', async () => {
		// Opened while nothing listened, so its toggle event is gone.
		const early = document.createElement( 'div' );
		early.innerHTML = MARKUP;
		details = early.querySelector( 'details' );
		list = details.querySelector( '.sitechorus-switcher__list' );
		details.open = true;
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
		document.body.replaceChildren( early );
		stub( { screen: 390, switcher: [ 300, 360 ], width: 160 } );

		enhance( early );

		expect( details.getAttribute( 'data-sitechorus-open' ) ).toBe( 'end' );

		// After the resize the list fits at neither edge.
		stub( { screen: 390, switcher: [ 150, 230 ], width: 300 } );
		window.dispatchEvent( new window.Event( 'resize' ) );
		await nextFrame();

		expect( details.getAttribute( 'data-sitechorus-open' ) ).toBe(
			'shift'
		);
	} );

	it( 'reads no layout while closed', async () => {
		const read = jest.fn();
		stub( { screen: 390, switcher: [ 300, 360 ], width: 160, read } );

		window.dispatchEvent( new window.Event( 'resize' ) );
		await nextFrame();
		await toggle( true );
		await toggle( false );
		read.mockClear();
		window.dispatchEvent( new window.Event( 'resize' ) );
		await nextFrame();

		expect( read ).not.toHaveBeenCalled();
	} );
} );
