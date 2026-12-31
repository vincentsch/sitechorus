/**
 * Anonymous visitors get no cookie on any page the browser tests visit, on
 * both labs, with the suggestion bar shown, followed and dismissed. The
 * other tests check their own visits too; this one walks all the pages in
 * one browser context and also reads each page's Set-Cookie header.
 */
const { test, expect } = require( '@playwright/test' );
const { expectNoCookies, preferLanguages, site } = require( './support' );

test( 'anonymous visitors get no cookie on the tested pages of both labs', async ( {
	page,
	context,
} ) => {
	const setCookie = [];
	const visit = async ( response ) => {
		expect( response.status(), response.url() ).toBe( 200 );
		const header = await response.headerValue( 'set-cookie' );
		if ( header ) {
			setCookie.push( `${ response.url() }: ${ header }` );
		}
	};
	await preferLanguages( page, [ 'de-DE', 'en' ] );

	for ( const theme of [ 'block', 'classic' ] ) {
		const { seed, at } = site( theme );
		const addresses = [
			...Object.values( seed.switcher ),
			...Object.values( seed.tomatoes ),
			...Object.values( seed.home ),
		];
		for ( const address of addresses ) {
			await visit( await page.goto( at( address ) ) );
		}
	}

	// The bar on an English page: follow it, then dismiss it on another one.
	const block = site( 'block' );
	await visit( await page.goto( block.at( block.seed.tomatoes.en ) ) );
	const [ followed ] = await Promise.all( [
		page.waitForResponse( block.at( block.seed.tomatoes.de ) ),
		page.locator( '.sitechorus-suggest__go' ).click(),
	] );
	await visit( followed );
	await page.evaluate( () => window.localStorage.clear() );
	await visit( await page.goto( block.at( block.seed.switcher.en ) ) );
	await page.locator( '.sitechorus-suggest__close' ).click();
	await expect( page.locator( '.sitechorus-suggest' ) ).toHaveCount( 0 );

	expect( setCookie ).toEqual( [] );
	await expectNoCookies( context );
} );
