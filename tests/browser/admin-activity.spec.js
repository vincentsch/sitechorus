/**
 * The Activity screen on the bilingual block lab, with entries the lab step
 * writes (tools/lab/activity-scenario.php): a week of a site's changes by
 * the administrator, the translator, WP-CLI and SiteChorus, enough runs for
 * a second page, and one entry whose stored details hold a token and a key.
 *
 * - With the keyboard only: the kind chips, the Language select and the
 *   Filter button, "More filters" and an exact ID that matches nothing,
 *   "Show all", a "Details" disclosure and "Older".
 * - With clicks and axe on every state: the full list, an open "Details"
 *   and "More filters", a chip with a language, a person, the empty
 *   filtered state and a refused ID. Activity has no primary button, its
 *   entries have no red, and the details never show a token or a key.
 * - With JavaScript off (`@no-js`, the `chromium-no-js` project): chips are
 *   links that keep the other filters, the filter form is a GET form,
 *   "Details" and "More filters" open, dates filter, and "Older" and
 *   "Newest" page; axe on the page's HTML.
 *
 * The entries are removed again afterwards.
 */
const path = require( 'path' );
const { test, expect } = require( '@playwright/test' );
const {
	expectAccessibleAdmin,
	expectAccessibleWithoutScripts,
	expectCalm,
	labWp,
	logIn,
	site,
	tabTo,
} = require( './support' );

test.describe.configure( { timeout: 240_000 } );

const SCENARIO = path.join(
	__dirname,
	'..',
	'..',
	'tools',
	'lab',
	'activity-scenario.php'
);
const ACTIVITY = '/wp-admin/admin.php?page=sitechorus-activity';
const TRANSLATOR = 'translator translated 2 theme or plugin texts into German.';

// Row IDs of the entries the lab step wrote, for removing them afterwards.
const written = [];

/**
 * A step of the lab scenario on the block lab.
 *
 * @param {...string} args Step and its arguments.
 * @return {string} What it printed.
 */
function scenario( ...args ) {
	return labWp( 'block', [ 'eval-file', SCENARIO, ...args ] ).trim();
}

test.beforeAll( () => {
	// Older first: the story is what the first page starts with.
	for ( const step of [ [ 'runs', '50' ], [ 'secret' ], [ 'story' ] ] ) {
		written.push( JSON.parse( scenario( ...step ) ) );
	}
} );

test.afterAll( () => {
	for ( const range of written.splice( 0 ) ) {
		scenario( 'remove', String( range.first ), String( range.last ) );
	}
} );

/**
 * The entries on the page.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {import('@playwright/test').Locator} The rows.
 */
function entries( page ) {
	return page.locator( 'li.sc-activity-entry' );
}

/**
 * The kind chips.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {import('@playwright/test').Locator} The navigation.
 */
function chips( page ) {
	return page.getByRole( 'navigation', { name: 'Filter by kind' } );
}

/**
 * Expects the chip to be the current one.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string}                          name Chip.
 */
async function expectCurrentChip( page, name ) {
	await expect( chips( page ).locator( '[aria-current="true"]' ) ).toHaveText(
		name
	);
}

/**
 * Presses Enter on the focused element and waits for the address.
 *
 * @param {import('@playwright/test').Page} page    Page.
 * @param {RegExp}                          address Where the page goes.
 */
async function enterAndWait( page, address ) {
	await Promise.all( [
		page.waitForURL( address ),
		page.keyboard.press( 'Enter' ),
	] );
}

/**
 * Picks an option of a closed select with the arrow keys.
 *
 * @param {import('@playwright/test').Page}    page   Page.
 * @param {import('@playwright/test').Locator} select The select.
 * @param {string}                             value  The option's value.
 */
async function arrowTo( page, select, value ) {
	await tabTo( page, select, 200 );
	await page.keyboard.press( 'Home' );
	for ( let presses = 0; presses < 30; presses++ ) {
		if ( ( await select.inputValue() ) === value ) {
			return;
		}
		await page.keyboard.press( 'ArrowDown' );
	}
	throw new Error( `The select never reached ${ value }.` );
}

/**
 * Opens "More filters" unless it is open already (with JavaScript the
 * disclosure stays as the person left it).
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function openMoreFilters( page ) {
	const more = page.locator( 'details#sitechorus-activity-more-filters' );
	if ( ( await more.getAttribute( 'open' ) ) === null ) {
		await more.locator( 'summary' ).click();
	}
	await expect( more ).toHaveAttribute( 'open', '' );
}

/**
 * The principle checks every Activity state passes: no primary button
 * (Activity only reads) and no red.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function expectQuiet( page ) {
	await expect( page.locator( '.wrap .button-primary' ) ).toHaveCount( 0 );
	await expectCalm( page );
}

test( 'chips, filters, details and older entries with the keyboard only', async ( {
	page,
} ) => {
	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( ACTIVITY ) );
	await expect( page.locator( 'h1' ) ).toHaveText( 'Activity' );
	await expect( page.locator( '.sc-intro' ) ).toHaveText(
		'Everything SiteChorus changed or was told to change, newest first.'
	);
	await expectCurrentChip( page, 'All' );
	await expect( entries( page ) ).toHaveCount( 50 );
	await expect( entries( page ).first() ).toContainText( TRANSLATOR );

	// The Runs chip, then German from the Language select.
	await tabTo(
		page,
		chips( page ).getByRole( 'link', { name: 'Runs', exact: true } ),
		100
	);
	await enterAndWait( page, /kind=runs/ );
	await expectCurrentChip( page, 'Runs' );
	await expect(
		entries( page ).locator( '.sc-chip' ).filter( { hasNotText: 'Runs' } )
	).toHaveCount( 0 );
	await arrowTo( page, page.getByLabel( 'Language', { exact: true } ), 'de' );
	await tabTo( page, page.getByRole( 'button', { name: 'Filter' } ), 20 );
	await enterAndWait( page, /edition=de/ );
	await expect( page ).toHaveURL( /kind=runs/ );
	await expectCurrentChip( page, 'Runs' );
	await expect( entries( page ).first() ).toContainText(
		'Lena Hartmann finished a run: 3 posts and 2 categories into German with WordPress AI.'
	);
	await expect(
		entries( page )
			.locator( '.sc-list-meta' )
			.filter( { hasNotText: 'German' } )
	).toHaveCount( 0 );

	// "More filters" opens with the keyboard; an ID that matches nothing.
	const more = page.locator( 'details#sitechorus-activity-more-filters' );
	await expect( more ).not.toHaveAttribute( 'open', '' );
	await tabTo( page, more.locator( 'summary' ), 200 );
	await page.keyboard.press( 'Enter' );
	await expect( more ).toHaveAttribute( 'open', '' );
	await tabTo( page, page.getByLabel( 'ID', { exact: true } ), 20 );
	await page.keyboard.type( '999999' );
	await enterAndWait( page, /object_id=999999/ );
	await expect( entries( page ) ).toHaveCount( 0 );
	await expect( page.locator( '.sc-empty' ) ).toContainText(
		'Nothing matches these filters'
	);
	await expect( more ).toHaveAttribute( 'open', '' );
	await expect( page.getByLabel( 'ID', { exact: true } ) ).toHaveValue(
		'999999'
	);
	await tabTo(
		page,
		page.locator( '.sc-empty' ).getByRole( 'link', { name: 'Show all' } ),
		200
	);
	await enterAndWait( page, /page=sitechorus-activity$/ );
	await expectCurrentChip( page, 'All' );

	// "Details" opens with the keyboard and names the stored action.
	const first = entries( page ).first();
	const details = first.locator( 'details.sc-activity-details' );
	await expect( details ).not.toHaveAttribute( 'open', '' );
	await tabTo( page, details.locator( 'summary' ), 200 );
	await page.keyboard.press( 'Enter' );
	await expect( details ).toHaveAttribute( 'open', '' );
	await expect( details ).toContainText( 'Recorded as' );
	await expect( details ).toContainText( 'strings_translated' );
	await expect( first.locator( 'time' ) ).toHaveAttribute( 'title', /\d/ );

	// "Older" pages back; "Newest" comes back.
	const newest = await entries( page ).first().innerText();
	await tabTo(
		page,
		page
			.getByRole( 'navigation', { name: 'Pages' } )
			.getByRole( 'link', { name: 'Older' } ),
		300
	);
	await enterAndWait( page, /older=\d+/ );
	await expect( entries( page ).first() ).not.toHaveText( newest );
	await tabTo(
		page,
		page
			.getByRole( 'navigation', { name: 'Pages' } )
			.getByRole( 'link', { name: 'Newest' } ),
		300
	);
	await enterAndWait( page, /page=sitechorus-activity$/ );
	await expect( entries( page ).first() ).toContainText( TRANSLATOR );
} );

test( 'every state with axe, no primary button and no red', async ( {
	page,
} ) => {
	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( ACTIVITY ) );

	// Filled.
	await expect( entries( page ) ).toHaveCount( 50 );
	await expectAccessibleAdmin( page );
	await expectQuiet( page );
	await expect( entries( page ).locator( '.sc-chip--idle' ) ).toHaveCount(
		50
	);

	// Sentences start with who did it.
	for ( const sentence of [
		'Lena Hartmann added the language German (de). It is hidden until you make it live.',
		'Lena Hartmann changed who can translate. Editors can now translate.',
		'WP-CLI marked the post "',
		'SiteChorus rebuilt the language index with 57 entries.',
		TRANSLATOR,
	] ) {
		await expect(
			entries( page ).filter( { hasText: sentence } ).first()
		).toBeVisible();
	}

	// Details and More filters open; a stored token or key never shows.
	const token = entries( page ).filter( {
		hasText: 'created a personal access token',
	} );
	await token.locator( 'summary' ).click();
	await expect( token.locator( 'details' ) ).toContainText( 'Lab laptop' );
	await expect( token.locator( 'details' ) ).toContainText(
		'personal_token_created'
	);
	const html = await page.content();
	expect( html ).not.toContain( 'lab-token-never-shown' );
	expect( html ).not.toContain( 'lab-key-never-shown' );
	await openMoreFilters( page );
	await expect( page.getByLabel( 'From', { exact: true } ) ).toBeVisible();
	await expectAccessibleAdmin( page );

	// Filtered: a chip and a language.
	await Promise.all( [
		page.waitForURL( /kind=settings/ ),
		chips( page ).getByRole( 'link', { name: 'Settings' } ).click(),
	] );
	await expect(
		entries( page ).filter( {
			hasText: 'Lena Hartmann changed who can translate.',
		} )
	).toHaveCount( 1 );
	await Promise.all( [
		page.waitForURL( /kind=translations/ ),
		chips( page ).getByRole( 'link', { name: 'Translations' } ).click(),
	] );
	await page.getByLabel( 'Language', { exact: true } ).selectOption( 'de' );
	await Promise.all( [
		page.waitForURL( /edition=de/ ),
		page.getByRole( 'button', { name: 'Filter' } ).click(),
	] );
	await expectCurrentChip( page, 'Translations' );
	await expect(
		entries( page ).filter( {
			hasText: /^Lena Hartmann edited 1 part of the post ".+" by hand\./,
		} )
	).toHaveCount( 1 );
	await expect(
		entries( page ).locator( '.sc-chip' ).filter( {
			hasNotText: 'Translations',
		} )
	).toHaveCount( 0 );
	await expectAccessibleAdmin( page );
	await expectQuiet( page );

	// A person: the translator's one entry.
	await Promise.all( [
		page.waitForURL( ( url ) => ! url.search.includes( 'kind=' ) ),
		chips( page ).getByRole( 'link', { name: 'All' } ).click(),
	] );
	const by = page.getByLabel( 'By', { exact: true } );
	await by.selectOption( {
		value: await by
			.locator( 'option', { hasText: /^translator$/ } )
			.getAttribute( 'value' ),
	} );
	await Promise.all( [
		page.waitForURL( /by=user/ ),
		page.getByRole( 'button', { name: 'Filter' } ).click(),
	] );
	await expect( entries( page ) ).toHaveCount( 1 );
	await expect( entries( page ) ).toContainText( TRANSLATOR );
	await expectAccessibleAdmin( page );
	await expectQuiet( page );

	// Empty: dates with nothing in them.
	await page.goto( site( 'block' ).at( ACTIVITY ) );
	await openMoreFilters( page );
	await page.getByLabel( 'From', { exact: true } ).fill( '2001-01-01' );
	await page.getByLabel( 'To', { exact: true } ).fill( '2001-01-31' );
	await Promise.all( [
		page.waitForURL( /to=2001-01-31/ ),
		page.getByRole( 'button', { name: 'Filter' } ).click(),
	] );
	await expect( entries( page ) ).toHaveCount( 0 );
	await expect( page.locator( '.sc-empty' ) ).toContainText(
		'Nothing matches these filters'
	);
	await expect( page.locator( '.sc-empty' ) ).toContainText(
		'Change the filters, or show every entry.'
	);
	await expect(
		page.getByRole( 'navigation', { name: 'Pages' } )
	).toHaveCount( 0 );
	await expectAccessibleAdmin( page );
	await expectQuiet( page );

	// A refused ID is marked at its field.
	await page.goto( site( 'block' ).at( `${ ACTIVITY }&object_id=abc` ) );
	const id = page.getByLabel( 'ID', { exact: true } );
	await expect( id ).toBeVisible();
	await expect( id ).toHaveAttribute( 'aria-invalid', 'true' );
	await expect( id ).toHaveAccessibleDescription(
		/Use the number WordPress shows as the ID, such as 41\./
	);
	await expectAccessibleAdmin( page );
} );

test( 'chips, filters, details and pages without JavaScript @no-js', async ( {
	page,
} ) => {
	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( ACTIVITY ) );
	await expect( entries( page ) ).toHaveCount( 50 );
	await expectQuiet( page );

	// "Details" is a native disclosure.
	const first = entries( page ).first();
	await first.locator( 'summary' ).click();
	await expect( first.locator( 'details' ) ).toHaveAttribute( 'open', '' );
	await expect( first.locator( 'details' ) ).toContainText( 'Recorded as' );
	await expectAccessibleWithoutScripts( page, [ '.wrap.sitechorus-admin' ] );

	// The form is a GET form; the chips keep its filters.
	await page.getByLabel( 'Language', { exact: true } ).selectOption( 'de' );
	await Promise.all( [
		page.waitForURL( /edition=de/ ),
		page.getByRole( 'button', { name: 'Filter' } ).click(),
	] );
	await Promise.all( [
		page.waitForURL( /kind=runs/ ),
		chips( page ).getByRole( 'link', { name: 'Runs' } ).click(),
	] );
	await expect( page ).toHaveURL( /edition=de/ );
	await expectCurrentChip( page, 'Runs' );
	await expect( page.getByLabel( 'Language', { exact: true } ) ).toHaveValue(
		'de'
	);
	await expect(
		entries( page ).locator( '.sc-chip' ).filter( { hasNotText: 'Runs' } )
	).toHaveCount( 0 );
	await expectQuiet( page );
	await expectAccessibleWithoutScripts( page, [ '.wrap.sitechorus-admin' ] );

	// The chip filter stays when the form is sent again.
	await page.getByLabel( 'Language', { exact: true } ).selectOption( '' );
	await Promise.all( [
		page.waitForURL( ( url ) => ! url.search.includes( 'edition=de' ) ),
		page.getByRole( 'button', { name: 'Filter' } ).click(),
	] );
	await expectCurrentChip( page, 'Runs' );

	// "Older" and "Newest" are links.
	const pages = page.getByRole( 'navigation', { name: 'Pages' } );
	await Promise.all( [
		page.waitForURL( /older=\d+/ ),
		pages.getByRole( 'link', { name: 'Older' } ).click(),
	] );
	await expect( entries( page ).first() ).toBeVisible();
	await expect( page ).toHaveURL( /kind=runs/ );
	await Promise.all( [
		page.waitForURL( ( url ) => ! url.search.includes( 'older=' ) ),
		pages.getByRole( 'link', { name: 'Newest' } ).click(),
	] );

	// "More filters" opens; dates with nothing in them.
	await Promise.all( [
		page.waitForURL( ( url ) => ! url.search.includes( 'kind=' ) ),
		chips( page ).getByRole( 'link', { name: 'All' } ).click(),
	] );
	const more = page.locator( 'details#sitechorus-activity-more-filters' );
	await more.locator( 'summary' ).click();
	await expect( more ).toHaveAttribute( 'open', '' );
	await page.getByLabel( 'From', { exact: true } ).fill( '2001-01-01' );
	await page.getByLabel( 'To', { exact: true } ).fill( '2001-01-31' );
	await Promise.all( [
		page.waitForURL( /from=2001-01-01/ ),
		page.getByRole( 'button', { name: 'Filter' } ).click(),
	] );
	await expect( entries( page ) ).toHaveCount( 0 );
	await expect( page.locator( '.sc-empty' ) ).toContainText(
		'Nothing matches these filters'
	);
	// The server opens "More filters" while it holds a value.
	await expect( more ).toHaveAttribute( 'open', '' );
	await expectQuiet( page );
	await expectAccessibleWithoutScripts( page, [ '.wrap.sitechorus-admin' ] );
	await Promise.all( [
		page.waitForURL( /page=sitechorus-activity$/ ),
		page
			.locator( '.sc-empty' )
			.getByRole( 'link', { name: 'Show all' } )
			.click(),
	] );
	await expect( entries( page ) ).toHaveCount( 50 );
} );
