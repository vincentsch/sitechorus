/**
 * The standalone switcher (the shortcode, which renders the same markup as
 * the block and the template function) in its three layouts on the
 * "Language switcher" page of the block lab, in German (left to right) and
 * Arabic (right to left): where its links lead, the current language, each
 * name's own language and direction, the hidden French left out, the
 * keyboard with and without JavaScript, and axe.
 */
const { test, expect } = require( '@playwright/test' );
const {
	expectAccessible,
	expectNoCookies,
	pathOf,
	site,
	tabTo,
} = require( './support' );

const EDITIONS = [
	{ id: 'de', label: 'German, left to right', dir: 'ltr', name: 'Deutsch' },
	{ id: 'ar', label: 'Arabic, right to left', dir: 'rtl', name: 'العربية' },
];
const DIRECTIONS = { en: 'ltr', de: 'ltr', nl: 'ltr', ar: 'rtl' };

// The page's own switchers; the block theme's header has one more.
const LIST = 'main nav.sitechorus-switcher--list';
const DROPDOWN = 'main details.sitechorus-switcher--dropdown';
const LINKS = 'main nav.sitechorus-switcher--links';

/**
 * Checks one layout's entries: links to the page's versions with hreflang
 * and lang, the current language marked and not a link, `dir` only where
 * the entry's direction differs from the page's, and no French.
 *
 * @param {import('@playwright/test').Locator} switcher    The switcher.
 * @param {Object}                             edition     The page's edition.
 * @param {boolean}                            showCurrent Whether the layout lists the current language.
 */
async function expectEntries( switcher, edition, showCurrent ) {
	const versions = site( 'block' ).seed.switcher;

	for ( const [ id, address ] of Object.entries( versions ) ) {
		const entry = switcher.locator( `li.lang-item-${ id }` );
		if ( id === edition.id ) {
			if ( ! showCurrent ) {
				await expect( entry ).toHaveCount( 0 );
				continue;
			}
			await expect( entry ).toHaveClass( /\bcurrent-lang\b/ );
			const current = entry.locator( '.sitechorus-switcher__link' );
			await expect( current ).toHaveAttribute( 'aria-current', 'true' );
			await expect( current ).toHaveAttribute( 'lang', id );
			await expect( current ).not.toHaveAttribute( 'href' );
			continue;
		}
		const link = entry.locator( 'a.sitechorus-switcher__link' );
		await expect( link ).toHaveAttribute( 'hreflang', id );
		await expect( link ).toHaveAttribute( 'lang', id );
		await expect( link ).not.toHaveAttribute( 'aria-current' );
		expect( pathOf( await link.getAttribute( 'href' ) ) ).toBe( address );
		if ( DIRECTIONS[ id ] === edition.dir ) {
			await expect( link ).not.toHaveAttribute( 'dir' );
		} else {
			await expect( link ).toHaveAttribute( 'dir', DIRECTIONS[ id ] );
		}
	}

	await expect( switcher.locator( '[aria-current]' ) ).toHaveCount(
		showCurrent ? 1 : 0
	);
	await expect( switcher.locator( '.lang-item-fr' ) ).toHaveCount( 0 );
	await expect( switcher.locator( '[hreflang="fr"]' ) ).toHaveCount( 0 );
}

for ( const edition of EDITIONS ) {
	test.describe( `Standalone switcher (${ edition.label })`, () => {
		test.beforeEach( async ( { page } ) => {
			await page.goto(
				site( 'block' ).at(
					site( 'block' ).seed.switcher[ edition.id ]
				)
			);
		} );

		test.afterEach( async ( { context } ) => {
			await expectNoCookies( context );
		} );

		test( 'the page carries its language and direction', async ( {
			page,
		} ) => {
			await expect( page.locator( 'html' ) ).toHaveAttribute(
				'lang',
				edition.id
			);
			await expect( page.locator( 'html' ) ).toHaveAttribute(
				'dir',
				edition.dir
			);
		} );

		test( "every layout links to the page's versions, marks the current language and leaves out the hidden French", async ( {
			page,
		} ) => {
			await expectEntries( page.locator( LIST ), edition, true );
			await expectEntries( page.locator( DROPDOWN ), edition, true );
			await expectEntries( page.locator( LINKS ), edition, false );

			const summary = page.locator( `${ DROPDOWN } > summary` );
			await expect( summary ).toHaveText( edition.name );
			await expect( summary ).toHaveAttribute( 'lang', edition.id );
			await expect( summary ).toHaveAttribute(
				'aria-label',
				new RegExp( edition.name )
			);

			// Flags sit next to the names and are never read out.
			const flags = page.locator( `${ LINKS } img` );
			expect( await flags.count() ).toBeGreaterThan( 0 );
			for ( const flag of await flags.all() ) {
				await expect( flag ).toHaveAttribute( 'alt', '' );
			}

			// Nothing on the page leads to the hidden language.
			await expect(
				page.locator( '.sitechorus-switcher .lang-item-fr' )
			).toHaveCount( 0 );
			await expect( page.locator( 'a[href*="/fr/"]' ) ).toHaveCount( 0 );
		} );

		test( "Tab reaches the list's links in order", async ( { page } ) => {
			const links = page.locator( `${ LIST } a[href]` );
			await tabTo( page, links.first() );
			for ( let index = 1; index < ( await links.count() ); index++ ) {
				await page.keyboard.press( 'Tab' );
				await expect( links.nth( index ) ).toBeFocused();
			}
		} );

		test( 'the dropdown opens with Enter, moves with the arrow keys, Home and End, and closes with Escape and an outside click', async ( {
			page,
		} ) => {
			const dropdown = page.locator( DROPDOWN );
			const summary = dropdown.locator( 'summary' );
			const links = dropdown.locator( 'a[href]' );
			const last = ( await links.count() ) - 1;
			expect( last ).toBeGreaterThan( 0 );

			await tabTo( page, summary );
			await expect( dropdown ).not.toHaveAttribute( 'open' );
			await page.keyboard.press( 'Enter' );
			await expect( dropdown ).toHaveAttribute( 'open', '' );

			await page.keyboard.press( 'ArrowDown' );
			await expect( links.first() ).toBeFocused();
			await page.keyboard.press( 'ArrowDown' );
			await expect( links.nth( 1 ) ).toBeFocused();
			await page.keyboard.press( 'ArrowUp' );
			await expect( links.first() ).toBeFocused();
			await page.keyboard.press( 'ArrowUp' );
			await expect( links.nth( last ) ).toBeFocused();
			await page.keyboard.press( 'Home' );
			await expect( links.first() ).toBeFocused();
			await page.keyboard.press( 'End' );
			await expect( links.nth( last ) ).toBeFocused();

			await page.keyboard.press( 'Escape' );
			await expect( dropdown ).not.toHaveAttribute( 'open' );
			await expect( summary ).toBeFocused();

			await page.keyboard.press( 'Enter' );
			await expect( dropdown ).toHaveAttribute( 'open', '' );
			await page.locator( 'main p' ).first().click();
			await expect( dropdown ).not.toHaveAttribute( 'open' );
		} );

		test( 'the dropdown lines up with the content column like the other layouts', async ( {
			page,
		} ) => {
			const list = await page.locator( LIST ).boundingBox();
			const dropdown = await page.locator( DROPDOWN ).boundingBox();
			if ( edition.dir === 'rtl' ) {
				expect( Math.round( dropdown.x + dropdown.width ) ).toBe(
					Math.round( list.x + list.width )
				);
			} else {
				expect( Math.round( dropdown.x ) ).toBe( Math.round( list.x ) );
			}
		} );

		test( 'axe finds no problem in the switchers, with the dropdown closed and open', async ( {
			page,
		} ) => {
			await expectAccessible( page, '.sitechorus-switcher' );
			await page.locator( `${ DROPDOWN } > summary` ).click();
			await expect( page.locator( DROPDOWN ) ).toHaveAttribute(
				'open',
				''
			);
			await expectAccessible( page, '.sitechorus-switcher' );
		} );
	} );

	test.describe( `Standalone dropdown without JavaScript (${ edition.label })`, () => {
		test.use( { javaScriptEnabled: false } );

		test( 'Enter and Space toggle it and Tab walks its items', async ( {
			page,
			context,
		} ) => {
			await page.goto(
				site( 'block' ).at(
					site( 'block' ).seed.switcher[ edition.id ]
				)
			);
			const dropdown = page.locator( DROPDOWN );
			const summary = dropdown.locator( 'summary' );
			const links = dropdown.locator( 'a[href]' );

			await tabTo( page, summary );
			await page.keyboard.press( 'Enter' );
			await expect( dropdown ).toHaveAttribute( 'open', '' );
			await page.keyboard.press( 'Enter' );
			await expect( dropdown ).not.toHaveAttribute( 'open' );
			await page.keyboard.press( 'Space' );
			await expect( dropdown ).toHaveAttribute( 'open', '' );
			// Only the script closes it on Escape: proof that it is not running.
			await page.keyboard.press( 'Escape' );
			await expect( dropdown ).toHaveAttribute( 'open', '' );

			for ( let index = 0; index < ( await links.count() ); index++ ) {
				await page.keyboard.press( 'Tab' );
				await expect( links.nth( index ) ).toBeFocused();
			}

			await expectNoCookies( context );
		} );
	} );
}
