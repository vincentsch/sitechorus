/**
 * The suggestion bar on the block lab (switched on by seed-browser.php),
 * with the browser's languages set through navigator.languages: when it
 * shows and what it links, that it takes no focus, its own language and
 * direction, "No thanks" for the next page loads, never for people who can
 * translate, and axe.
 */
const { test, expect } = require( '@playwright/test' );
const {
	expectAccessible,
	expectNoCookies,
	logIn,
	pathOf,
	preferLanguages,
	site,
} = require( './support' );

const BAR = '.sitechorus-suggest';
const DATA = '#sitechorus-suggest-data';

/**
 * Expects that nothing took focus: the bar never moves it.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function expectFocusOnBody( page ) {
	expect(
		await page
			.locator( 'body' )
			.evaluate( ( body ) => body.ownerDocument.activeElement === body ),
		'focus stays on the page'
	).toBe( true );
}

/**
 * Loads a page of the block lab with the browser preferring these languages.
 *
 * @param {import('@playwright/test').Page} page      Page.
 * @param {string[]}                        languages Browser languages, preferred first.
 * @param {string}                          address   Path on the lab.
 */
async function visit( page, languages, address ) {
	await preferLanguages( page, languages );
	await page.goto( site( 'block' ).at( address ) );
}

/**
 * Expects the page to have the bar's data but no bar. The script runs
 * before the load event, which page.goto() waits for, and adds the bar
 * right away when it shows one.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function expectNoBar( page ) {
	await expect( page.locator( DATA ) ).toBeAttached();
	await expect( page.locator( BAR ) ).toHaveCount( 0 );
}

/**
 * Expects the bar to suggest a language and link a page.
 *
 * @param {import('@playwright/test').Page} page     Page.
 * @param {string}                          language Suggested language.
 * @param {string}                          texts    Language of the bar's texts: the suggested one, or `en` when they fell back to English.
 * @param {string}                          dir      Direction of the texts.
 * @param {string}                          address  Path the bar links.
 */
async function expectBar( page, language, texts, dir, address ) {
	const bar = page.locator( BAR );
	await expect( bar ).toHaveCount( 1 );
	await expect( bar ).toHaveAttribute( 'role', 'region' );
	await expect( bar ).toHaveAttribute( 'aria-live', 'polite' );
	await expect( bar ).toHaveAttribute( 'lang', texts );
	await expect( bar ).toHaveAttribute( 'dir', dir );

	const go = bar.locator( 'a.sitechorus-suggest__go' );
	await expect( go ).toBeVisible();
	await expect( go ).toHaveAttribute( 'hreflang', language );
	expect( pathOf( await go.getAttribute( 'href' ) ) ).toBe( address );
	await expect(
		bar.locator( 'button.sitechorus-suggest__close' )
	).toBeVisible();
}

test.describe( 'Suggestion bar', () => {
	test( 'an English browser on a German page is offered the English version, without losing focus', async ( {
		page,
		context,
	} ) => {
		const { tomatoes } = site( 'block' ).seed;
		await visit( page, [ 'en' ], tomatoes.de );
		await expectBar( page, 'en', 'en', 'ltr', tomatoes.en );
		await expectFocusOnBody( page );
		await expectAccessible( page, BAR );
		await expectNoCookies( context );
	} );

	test( 'a German browser on a German page sees no bar', async ( {
		page,
		context,
	} ) => {
		await visit(
			page,
			[ 'de-DE', 'en' ],
			site( 'block' ).seed.tomatoes.de
		);
		await expectNoBar( page );
		await expectNoCookies( context );
	} );

	test( 'a German browser on an English page is offered the German version; "No thanks" keeps it away on the next page loads', async ( {
		page,
		context,
	} ) => {
		const { tomatoes, switcher } = site( 'block' ).seed;
		await visit( page, [ 'de-DE', 'en' ], tomatoes.en );
		// No German translation of the plugin is installed: English texts, marked English.
		await expectBar( page, 'de', 'en', 'ltr', tomatoes.de );
		await expectFocusOnBody( page );
		await expectAccessible( page, BAR );

		await page
			.locator( `${ BAR } button.sitechorus-suggest__close` )
			.click();
		await expect( page.locator( BAR ) ).toHaveCount( 0 );
		expect(
			await page.evaluate( () =>
				window.localStorage.getItem( 'sitechorus:suggest:de' )
			)
		).toMatch( /^\d+$/ );

		await page.reload();
		await expectNoBar( page );
		await page.goto( site( 'block' ).at( switcher.en ) );
		await expectNoBar( page );
		await expectNoCookies( context );
	} );

	test( 'an Arabic browser on a German page is offered the Arabic version, right to left', async ( {
		page,
		context,
	} ) => {
		const { switcher } = site( 'block' ).seed;
		await visit( page, [ 'ar' ], switcher.de );
		// The seed sets Arabic texts, as a site owner would.
		await expectBar( page, 'ar', 'ar', 'rtl', switcher.ar );
		await expectFocusOnBody( page );
		await expectAccessible( page, BAR );
		await expectNoCookies( context );
	} );

	test( 'someone who can translate never sees the bar', async ( {
		page,
	} ) => {
		const { tomatoes, switcher } = site( 'block' ).seed;
		await logIn( page, 'block', 'translator' );

		await preferLanguages( page, [ 'en' ] );
		for ( const address of [ tomatoes.de, switcher.de, switcher.ar ] ) {
			await page.goto( site( 'block' ).at( address ) );
			await expect( page.locator( '#wpadminbar' ) ).toBeAttached();
			await expect( page.locator( DATA ) ).toHaveCount( 0 );
			await expect( page.locator( BAR ) ).toHaveCount( 0 );
			await expect(
				page.locator( 'script[src*="suggestion"]' )
			).toHaveCount( 0 );
		}
	} );
} );
