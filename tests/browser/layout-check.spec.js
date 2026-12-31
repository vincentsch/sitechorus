/**
 * The layout check of the admin tests (expectNoLayoutOverflow() in
 * support.js) on small fixture pages, without a lab: it rejects two cards
 * that overlap and an element that runs past its card, and accepts a card
 * inside its column, what scrolls inside a card on purpose, visually
 * hidden text, layers over the page and pages without SiteChorus's markup.
 */
const { test, expect } = require( '@playwright/test' );
const { expectNoLayoutOverflow } = require( './support' );

const STYLE = `<style>
	body { margin: 0; font: 14px/1.4 sans-serif; }
	.sitechorus-admin { width: 1000px; }
	.sc-cols { display: grid; grid-template-columns: 600px 320px; gap: 20px; }
	.sc-card { border: 1px solid #ccc; padding: 10px; box-sizing: border-box; }
	.screen-reader-text { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
</style>`;

/**
 * Opens a fixture page with the given markup inside SiteChorus's wrap.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string}                          body Markup of the wrap.
 */
async function fixture( page, body ) {
	await page.setViewportSize( { width: 1200, height: 800 } );
	await page.setContent(
		`<!doctype html><html><head>${ STYLE }</head><body><div class="wrap sitechorus-admin">${ body }</div></body></html>`
	);
}

/**
 * The failure message the check gives on the current page, or '' when it
 * passes.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {Promise<string>} The message.
 */
async function failure( page ) {
	try {
		await expectNoLayoutOverflow( page, { name: 'fixture.png' } );
		return '';
	} catch ( error ) {
		return String( error.message );
	}
}

test( 'the layout check rejects two cards that overlap', async ( { page } ) => {
	await fixture(
		page,
		`<div class="sc-cols">
			<div class="sc-stack sc-col-main"><section class="sc-card" aria-label="Coverage" style="width: 700px">Wide</section></div>
			<div class="sc-stack sc-col-side"><section class="sc-card" aria-label="Your site">Side</section></div>
		</div>`
	);
	const message = await failure( page );
	expect( message ).toContain(
		'section.sc-card "Coverage" and div.sc-stack.sc-col-side'
	);
	expect( message ).toContain( 'overlap by' );
	expect( message ).toContain( 'runs 100 px past the edge of' );
	// The message says where: the page, the width and the file.
	expect( message ).toContain( 'at 1200 px (fixture.png)' );
} );

test( 'the layout check rejects a button cut off by its card', async ( {
	page,
} ) => {
	await fixture(
		page,
		`<section class="sc-card" aria-label="Coverage" style="width: 300px; overflow: hidden">
			<button type="button" style="width: 400px">Translate 423 missing</button>
		</section>`
	);
	expect( await failure( page ) ).toContain(
		'button "Translate 423 missing" runs 111 px past the edge of section.sc-card "Coverage"'
	);
} );

test( 'the layout check accepts a card inside its column', async ( {
	page,
} ) => {
	await fixture(
		page,
		`<div class="sc-cols">
			<div class="sc-stack sc-col-main"><section class="sc-card" aria-label="Coverage">Fits</section></div>
			<div class="sc-stack sc-col-side"><section class="sc-card" aria-label="Your site">Side</section></div>
		</div>`
	);
	expect( await failure( page ) ).toBe( '' );
} );

test( 'the layout check leaves out what scrolls, hidden text, closed disclosures and layers', async ( {
	page,
} ) => {
	await fixture(
		page,
		`<section class="sc-card" aria-label="Coverage" style="width: 300px">
			<div class="sc-table-wrap" style="overflow-x: auto"><table class="sc-table" style="width: 900px"><tr><td>Wide table</td></tr></table></div>
			<span class="screen-reader-text">A long sentence only screen readers hear, wider than the card</span>
			<div style="position: sticky; bottom: 0; width: 500px">Save bar</div>
			<details><summary>More filters</summary><div class="sc-filters" style="width: 900px">Closed</div></details>
		</section>
		<dialog open style="position: static; width: 900px"><section class="sc-card">In a dialog</section></dialog>`
	);
	expect( await failure( page ) ).toBe( '' );
} );

test( 'the layout check does nothing on a page without SiteChorus', async ( {
	page,
} ) => {
	await page.setContent(
		`<!doctype html><html><body><div class="sc-cols"><div class="sc-card" style="width: 2000px">Visitor page</div><div class="sc-card" style="margin-top: -20px">Over it</div></div></body></html>`
	);
	expect( await failure( page ) ).toBe( '' );
} );
