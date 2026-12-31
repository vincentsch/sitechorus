/**
 * The suggestion bar: which language it suggests and the bar it shows.
 */
import { choose, run } from '../../assets/src/suggestion';

const DAY = 864e5;
const NOW = Date.UTC( 2026, 10, 9 );

function language( tag, extra = {} ) {
	return {
		tag,
		dir: 'ltr',
		url: `https://example.test/${ tag.toLowerCase() }/`,
		label: `Suggestion ${ tag }`,
		message: `Page in ${ tag }.`,
		home_message: `Site in ${ tag }.`,
		go: `Switch to ${ tag }`,
		close: `No thanks ${ tag }`,
		...extra,
	};
}

function site( page, tags = [ 'de', 'en' ], extra = {} ) {
	return {
		page,
		position: 'bottom',
		home: false,
		languages: tags.map( ( tag ) => language( tag ) ),
		...extra,
	};
}

function storage( items = {} ) {
	return {
		items,
		getItem( key ) {
			return key in this.items ? this.items[ key ] : null;
		},
		setItem( key, value ) {
			this.items[ key ] = String( value );
		},
	};
}

const ALTERNATES = {
	de: 'https://example.test/de/tomaten/',
	en: 'https://example.test/tomatoes/',
};

describe( 'choose', () => {
	it( 'suggests English on a German page to an English browser', () => {
		const choice = choose(
			site( 'de' ),
			[ 'en' ],
			ALTERNATES,
			NOW,
			storage()
		);
		expect( choice ).toMatchObject( {
			tag: 'en',
			url: ALTERNATES.en,
			message: 'Page in en.',
		} );
	} );

	it( 'shows nothing on a German page to a browser preferring German', () => {
		expect(
			choose(
				site( 'de' ),
				[ 'de-DE', 'en' ],
				ALTERNATES,
				NOW,
				storage()
			)
		).toBeNull();
	} );

	it( 'suggests German on an English page to a browser preferring German', () => {
		const choice = choose(
			site( 'en' ),
			[ 'de-DE', 'en' ],
			ALTERNATES,
			NOW,
			storage()
		);
		expect( choice ).toMatchObject( { tag: 'de', url: ALTERNATES.de } );
	} );

	it( 'shows nothing when no browser language is a site language', () => {
		expect(
			choose( site( 'de' ), [ 'fr' ], ALTERNATES, NOW, storage() )
		).toBeNull();
	} );

	it( 'shows nothing without an alternate when home is off', () => {
		expect(
			choose(
				site( 'de' ),
				[ 'en' ],
				{ de: ALTERNATES.de },
				NOW,
				storage()
			)
		).toBeNull();
	} );

	it( 'suggests the home page without an alternate when home is on', () => {
		const choice = choose(
			site( 'de', [ 'de', 'en' ], { home: true } ),
			[ 'en' ],
			{ de: ALTERNATES.de },
			NOW,
			storage()
		);
		expect( choice ).toMatchObject( {
			tag: 'en',
			url: 'https://example.test/en/',
			message: 'Site in en.',
		} );
	} );

	it( 'shows nothing for 90 days after a dismissal', () => {
		const recent = storage( {
			'sitechorus:suggest:en': String( NOW - 89 * DAY ),
		} );
		expect(
			choose( site( 'de' ), [ 'en' ], ALTERNATES, NOW, recent )
		).toBeNull();
	} );

	it( 'shows the bar again when the dismissal is older than 90 days', () => {
		const old = storage( {
			'sitechorus:suggest:en': String( NOW - 91 * DAY ),
		} );
		expect(
			choose( site( 'de' ), [ 'en' ], ALTERNATES, NOW, old )
		).toMatchObject( { tag: 'en' } );
	} );

	it( 'prefers the exact tag over a base match', () => {
		const choice = choose(
			site( 'de', [ 'de', 'pt', 'pt-BR' ] ),
			[ 'pt-BR' ],
			{
				pt: 'https://example.test/pt/tomates/',
				'pt-br': 'https://example.test/pt-br/tomates/',
			},
			NOW,
			storage()
		);
		expect( choice ).toMatchObject( {
			tag: 'pt-BR',
			url: 'https://example.test/pt-br/tomates/',
		} );
	} );

	it( 'falls back to the first site language with the same base', () => {
		const choice = choose(
			site( 'de', [ 'de', 'pt', 'pt-BR' ] ),
			[ 'pt-PT' ],
			{ pt: 'https://example.test/pt/tomates/' },
			NOW,
			storage()
		);
		expect( choice ).toMatchObject( { tag: 'pt' } );
	} );

	it( 'never uses x-default as the target', () => {
		expect(
			choose(
				site( 'de' ),
				[ 'en' ],
				{ 'x-default': 'https://example.test/tomatoes/' },
				NOW,
				storage()
			)
		).toBeNull();
	} );

	it( 'shows the bar when storage is blocked', () => {
		const blocked = {
			getItem() {
				throw new Error( 'blocked' );
			},
		};
		expect(
			choose( site( 'de' ), [ 'en' ], ALTERNATES, NOW, blocked )
		).toMatchObject( { tag: 'en' } );
		expect(
			choose( site( 'de' ), [ 'en' ], ALTERNATES, NOW, null )
		).toMatchObject( { tag: 'en' } );
	} );

	it( 'shows nothing for missing data', () => {
		expect( choose( null, [ 'en' ], ALTERNATES, NOW, null ) ).toBeNull();
	} );
} );

describe( 'run', () => {
	const KEY = 'sitechorus:suggest:en';

	function page( data ) {
		document.head.innerHTML =
			'<link rel="alternate" hreflang="de" href="https://example.test/de/tomaten/">' +
			'<link rel="alternate" hreflang="en" href="https://example.test/tomatoes/">' +
			'<link rel="alternate" hreflang="x-default" href="https://example.test/tomatoes/">';
		document.body.innerHTML =
			'<main><a id="before" href="#">Before</a></main>' +
			'<script type="application/json" id="sitechorus-suggest-data"></script>';
		document.getElementById( 'sitechorus-suggest-data' ).textContent =
			typeof data === 'string' ? data : JSON.stringify( data );
	}

	const english = { languages: [ 'en-GB', 'en' ], language: 'en-GB' };

	beforeEach( () => {
		jest.useFakeTimers();
		window.localStorage.clear();
	} );

	afterEach( () => {
		jest.useRealTimers();
		document.head.innerHTML = '';
		document.body.innerHTML = '';
	} );

	it( 'appends the region at the end of body and fills it later', () => {
		page( site( 'de', [ 'de', 'en' ], { position: 'top' } ) );
		const before = document.getElementById( 'before' );
		before.focus();

		const bar = run( document, english );

		expect( document.body.lastElementChild ).toBe( bar );
		expect( bar.className ).toBe(
			'sitechorus-suggest sitechorus-suggest--top'
		);
		expect( bar.getAttribute( 'role' ) ).toBe( 'region' );
		expect( bar.getAttribute( 'aria-label' ) ).toBe( 'Suggestion en' );
		expect( bar.getAttribute( 'aria-live' ) ).toBe( 'polite' );
		expect( bar.getAttribute( 'lang' ) ).toBe( 'en' );
		expect( bar.getAttribute( 'dir' ) ).toBe( 'ltr' );
		expect( bar.childElementCount ).toBe( 0 );
		expect(
			document.getElementById( 'sitechorus-suggest-style' )
		).not.toBeNull();

		jest.runAllTimers();

		expect( bar.querySelector( 'p' ).textContent ).toBe( 'Page in en.' );
		const link = bar.querySelector( 'a.sitechorus-suggest__go' );
		expect( link.getAttribute( 'href' ) ).toBe(
			'https://example.test/tomatoes/'
		);
		expect( link.getAttribute( 'hreflang' ) ).toBe( 'en' );
		expect( link.textContent ).toBe( 'Switch to en' );
		const close = bar.querySelector( 'button.sitechorus-suggest__close' );
		expect( close.getAttribute( 'type' ) ).toBe( 'button' );
		expect( close.textContent ).toBe( 'No thanks en' );
		expect( document.activeElement ).toBe( before );
	} );

	it( 'uses the bottom edge and the language direction', () => {
		const data = site( 'de', [ 'de', 'ar' ] );
		data.languages[ 1 ].dir = 'rtl';
		page( data );
		document.head.innerHTML +=
			'<link rel="alternate" hreflang="ar" href="https://example.test/ar/tomatoes/">';

		const bar = run( document, { languages: [ 'ar-EG' ] } );

		expect( bar.className ).toBe(
			'sitechorus-suggest sitechorus-suggest--bottom'
		);
		expect( bar.getAttribute( 'dir' ) ).toBe( 'rtl' );
		expect( bar.getAttribute( 'lang' ) ).toBe( 'ar' );
	} );

	it( 'marks texts that fell back to English as English, left to right', () => {
		const data = site( 'de', [ 'de', 'ar' ] );
		data.languages[ 1 ].lang = 'en';
		data.languages[ 1 ].dir = 'ltr';
		page( data );
		document.head.innerHTML +=
			'<link rel="alternate" hreflang="ar" href="https://example.test/ar/tomatoes/">';

		const bar = run( document, { languages: [ 'ar' ] } );
		jest.runAllTimers();

		expect( bar.getAttribute( 'lang' ) ).toBe( 'en' );
		expect( bar.getAttribute( 'dir' ) ).toBe( 'ltr' );
		expect(
			bar
				.querySelector( '.sitechorus-suggest__go' )
				.getAttribute( 'hreflang' )
		).toBe( 'ar' );
	} );

	it( 'never fills texts as HTML', () => {
		const data = site( 'de' );
		data.languages[ 1 ].message = '<img src=x onerror=alert(1)>';
		page( data );

		const bar = run( document, english );
		jest.runAllTimers();

		expect( bar.querySelector( 'img' ) ).toBeNull();
		expect( bar.querySelector( 'p' ).textContent ).toBe(
			'<img src=x onerror=alert(1)>'
		);
	} );

	it( "reserves the bar's height at the end of the page, or its start for the top bar", () => {
		page( site( 'de' ) );
		jest.spyOn(
			window.HTMLElement.prototype,
			'offsetHeight',
			'get'
		).mockReturnValue( 68 );
		const bar = run( document, english );
		jest.runAllTimers();

		const space = bar.previousElementSibling;
		expect( space.getAttribute( 'aria-hidden' ) ).toBe( 'true' );
		expect( space.style.height ).toBe( '68px' );
		expect( space.childElementCount ).toBe( 0 );

		bar.querySelector( 'button' ).click();
		expect( space.isConnected ).toBe( false );

		window.localStorage.clear();
		page( site( 'de', [ 'de', 'en' ], { position: 'top' } ) );
		run( document, english );
		jest.runAllTimers();
		expect( document.body.firstElementChild.style.height ).toBe( '68px' );
		jest.restoreAllMocks();
	} );

	it( 'removes the bar and stores the key on No thanks', () => {
		page( site( 'de' ) );
		const bar = run( document, english );
		jest.runAllTimers();

		bar.querySelector( 'button' ).click();

		expect( bar.isConnected ).toBe( false );
		expect( Number( window.localStorage.getItem( KEY ) ) ).toBeGreaterThan(
			Date.now() - DAY
		);
	} );

	it( 'stores the key when the visitor switches', () => {
		page( site( 'de' ) );
		const bar = run( document, english );
		jest.runAllTimers();
		const link = bar.querySelector( 'a' );
		link.addEventListener( 'click', ( event ) => event.preventDefault() );

		link.click();

		expect( window.localStorage.getItem( KEY ) ).not.toBeNull();
		expect( bar.isConnected ).toBe( true );
	} );

	it( 'shows nothing after a dismissal', () => {
		window.localStorage.setItem( KEY, String( Date.now() ) );
		page( site( 'de' ) );

		expect( run( document, english ) ).toBeNull();
		expect( document.querySelector( '.sitechorus-suggest' ) ).toBeNull();
	} );

	it( 'still shows the bar when localStorage is blocked', () => {
		const descriptor = Object.getOwnPropertyDescriptor(
			window,
			'localStorage'
		);
		Object.defineProperty( window, 'localStorage', {
			configurable: true,
			get() {
				throw new Error( 'SecurityError' );
			},
		} );
		try {
			page( site( 'de' ) );
			const bar = run( document, english );
			jest.runAllTimers();
			expect( bar ).not.toBeNull();
			bar.querySelector( 'button' ).click();
			expect( bar.isConnected ).toBe( false );
		} finally {
			Object.defineProperty( window, 'localStorage', descriptor );
		}
	} );

	it( 'exits silently without data or with invalid data', () => {
		document.body.innerHTML = '';
		expect( run( document, english ) ).toBeNull();
		page( '{not json' );
		expect( run( document, english ) ).toBeNull();
		page( 'null' );
		expect( run( document, english ) ).toBeNull();
		expect( document.querySelector( '.sitechorus-suggest' ) ).toBeNull();
	} );

	it( 'falls back to navigator.language', () => {
		page( site( 'de' ) );
		expect(
			run( document, { languages: [], language: 'en-US' } )
		).not.toBeNull();
	} );
} );
