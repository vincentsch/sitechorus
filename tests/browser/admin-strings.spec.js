/**
 * Strings on the bilingual block lab (Twenty Twenty-Five): scan the site,
 * translate the theme's "More posts" heading and the tagline into German,
 * and see both on German pages; "Designed with %s" shows the placeholder
 * check. Once with the keyboard only, with axe on every state (never
 * scanned, scanning, the list, a refused placeholder, saved), plus
 * "Translate checked with…" through the
 * Translate dialog with WordPress AI backed by the lab's fake AI client;
 * the list's default of the texts visitors see, "All texts" one click
 * away, equal columns and the check column's "Select all on this page";
 * and once with JavaScript off (tagged `@no-js`), where the page saves
 * with its one Save. The lab is put back as seeded afterwards
 * (tools/lab/strings-scenario.php reset, the seed's German tagline).
 */
const path = require( 'path' );
const { test, expect } = require( '@playwright/test' );
const {
	expectAccessibleAdmin,
	expectAccessibleWithoutScripts,
	holdRuns,
	labWp,
	logIn,
	runQueue,
	site,
	tabTo,
} = require( './support' );

test.describe.configure( { timeout: 480_000, mode: 'serial' } );

const STRINGS = '/wp-admin/admin.php?page=sitechorus-strings&edition=de';
const SCENARIO = path.join(
	__dirname,
	'..',
	'..',
	'tools',
	'lab',
	'strings-scenario.php'
);
const SEED_TAGLINE = 'Notizen aus einer erfundenen Küche und einem Garten';
const TAGLINE = 'Rezepte und Notizen aus dem Garten';

/**
 * A step of the strings scenario on the block lab.
 *
 * @param {...string} args Step and its arguments.
 * @return {string} Its output.
 */
function scenario( ...args ) {
	return labWp( 'block', [ 'eval-file', SCENARIO, ...args ] ).trim();
}

/**
 * Puts the lab back as seeded.
 */
function restore() {
	scenario( 'reset' );
	labWp( 'block', [
		'sitechorus',
		'site-texts',
		'set',
		'--edition=de',
		`blogdescription=${ SEED_TAGLINE }`,
	] );
}

/**
 * The row of a text in the list.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string}                          text The original.
 * @return {import('@playwright/test').Locator} The row.
 */
function row( page, text ) {
	return page
		.locator( 'tr[data-sitechorus-string-row]' )
		.filter( {
			has: page.locator( '.sc-string-text > .sc-strong', {
				hasText: new RegExp( `^${ text.replace( /[%$]/g, '\\$&' ) }$` ),
			} ),
		} )
		.first();
}

/**
 * Checks German pages show the theme's heading and the tagline in German.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function expectGermanPages( page ) {
	await page.goto( site( 'block' ).at( '/de/' ) );
	await expect( page ).toHaveTitle( new RegExp( TAGLINE ) );

	await page.goto( site( 'block' ).at( '/de/tomatoes/' ) );
	await expect(
		page.getByRole( 'heading', { name: 'Weitere Beiträge' } )
	).toBeVisible();

	// English keeps the theme's own words.
	await page.goto( site( 'block' ).at( '/tomatoes/' ) );
	await expect(
		page.getByRole( 'heading', { name: 'More posts' } )
	).toBeVisible();
}

// Background work waits until a test works it with WP-CLI, so the scan's
// progress can be checked before it ends.
test.beforeAll( () => holdRuns( 'block', true ) );
test.beforeEach( () => scenario( 'reset' ) );
test.afterAll( () => {
	holdRuns( 'block', false );
	restore();
} );

test( 'scan and translate a theme text and the tagline with the keyboard only', async ( {
	page,
} ) => {
	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( STRINGS ) );

	// Never scanned.
	await expect( page.locator( '.sc-empty h3' ) ).toHaveText(
		'No texts yet.'
	);
	await expect( page.locator( '.sc-empty p' ) ).toHaveText(
		'Scan your theme and plugins to collect the texts they show.'
	);
	await expectAccessibleAdmin( page );

	// Scan for texts: the header's primary action.
	const scan = page.locator( '.sc-head-action' );
	await tabTo( page, scan, 200 );
	await Promise.all( [
		page.waitForURL( /notice=scan_started/ ),
		page.keyboard.press( 'Enter' ),
	] );
	await expect(
		page.locator( '[data-sitechorus-strings-scan]' )
	).toContainText( 'Reading texts from Twenty Twenty-Five theme' );
	await expectAccessibleAdmin( page );

	// Action Scheduler works the scan; the page follows it and shows the list.
	runQueue( 'block' );
	await expect( page.locator( '#sitechorus-strings-title' ) ).toBeVisible();
	await expect(
		page.locator( '.sc-card-head .sc-muted', {
			hasText: /^Found \d+ texts/,
		} )
	).toBeVisible( { timeout: 30_000 } );
	await expectAccessibleAdmin( page );

	// Search for the footer text.
	const search = page.locator( '#sitechorus-search' );
	await tabTo( page, search, 200 );
	await page.keyboard.type( 'Designed with' );
	await Promise.all( [
		page.waitForURL( /search=Designed/ ),
		page.keyboard.press( 'Enter' ),
	] );
	const designed = row( page, 'Designed with %s' );
	await expect( designed.locator( 'code.sc-tag' ) ).toHaveText( '%s' );

	// A translation without the placeholder is refused with its sentence.
	const field = designed.locator( 'textarea' );
	await tabTo( page, field, 200 );
	await page.keyboard.type( 'Gestaltet mit WordPress' );
	await expect(
		designed.locator( '[data-sitechorus-string-save]' )
	).toBeVisible();
	await page.keyboard.press( 'Enter' );
	await expect( designed.locator( '.sc-error' ) ).toHaveText(
		'Keep %s; WordPress fills it in.'
	);
	await expect( field ).toHaveAttribute( 'aria-invalid', 'true' );
	await expectAccessibleAdmin( page );

	// Shift+Enter adds a line; Enter saves.
	await page.keyboard.press( 'ControlOrMeta+A' );
	await page.keyboard.type( 'Gestaltet' );
	await page.keyboard.press( 'Shift+Enter' );
	await expect( field ).toHaveValue( 'Gestaltet\n' );
	await page.keyboard.press( 'ControlOrMeta+A' );
	await page.keyboard.type( 'Gestaltet mit %s' );
	await page.keyboard.press( 'Enter' );
	await expect(
		designed.locator( '[data-sitechorus-string-result]' )
	).toHaveText( 'Saved.' );
	await expect( designed.locator( '.sc-error' ) ).toHaveCount( 0 );
	await expect( designed.locator( '.sc-chip' ) ).toHaveText( 'Translated' );
	await expect(
		designed.locator( '[data-sitechorus-string-save]' )
	).toBeHidden();
	await expectAccessibleAdmin( page );

	// The heading under German posts.
	await tabTo( page, search, 200 );
	await page.keyboard.press( 'ControlOrMeta+A' );
	await page.keyboard.type( 'More posts' );
	await Promise.all( [
		page.waitForURL( /search=More/ ),
		page.keyboard.press( 'Enter' ),
	] );
	const more = row( page, 'More posts' );
	await tabTo( page, more.locator( 'textarea' ), 200 );
	await page.keyboard.type( 'Weitere Beiträge' );
	await page.keyboard.press( 'Enter' );
	await expect(
		more.locator( '[data-sitechorus-string-result]' )
	).toHaveText( 'Saved.' );

	// The tagline in the "Your site" card, with the card's Save.
	const tagline = page.locator( '#sitechorus-site-text-de-blogdescription' );
	await tabTo( page, tagline, 200 );
	await page.keyboard.press( 'ControlOrMeta+A' );
	await page.keyboard.type( TAGLINE );
	await tabTo(
		page,
		page.locator( '.sc-site-texts' ).getByRole( 'button', { name: 'Save' } )
	);
	await Promise.all( [
		page.waitForURL( /notice=saved/ ),
		page.keyboard.press( 'Enter' ),
	] );
	await expect( page.locator( '.sitechorus-notice' ) ).toContainText(
		'Saved 1 text.'
	);
	await expectAccessibleAdmin( page );

	await expectGermanPages( page );
} );

test( 'translate checked texts with WordPress AI through the Translate dialog', async ( {
	page,
} ) => {
	scenario( 'scan' );
	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( `${ STRINGS }&search=Subscribe` ) );

	const subscribe = row( page, 'Subscribe' );
	await subscribe.locator( 'input[type="checkbox"]' ).check();
	await page
		.getByRole( 'button', { name: 'Translate checked with…' } )
		.click();

	const dialog = page.locator(
		'.components-modal__frame.sitechorus-translate'
	);
	await expect( dialog ).toContainText(
		'1 theme or plugin text into German.'
	);
	await expect( dialog.locator( 'input[value="manual"]' ) ).toHaveCount( 0 );
	await expect(
		dialog.locator( 'input[value="wordpress-ai"]' )
	).toBeChecked();
	await expect( dialog ).toContainText(
		'Translations show on your site when the run ends.'
	);
	await expectAccessibleAdmin( page );

	const start = dialog.getByRole( 'button', { name: 'Translate 1 item' } );
	await expect( start ).toBeEnabled( { timeout: 20_000 } );
	await start.click();
	runQueue( 'block' );
	await expect( dialog.locator( '.sc-translate-lines li' ) ).toHaveCount( 1, {
		timeout: 20_000,
	} );
	await dialog
		.locator( '.components-button.is-primary', { hasText: 'Close' } )
		.click();

	// The list reloads with the run's translation.
	await expect( row( page, 'Subscribe' ).locator( '.sc-chip' ) ).toHaveText(
		'Translated · by a run',
		{ timeout: 20_000 }
	);
	await expect( row( page, 'Subscribe' ).locator( 'textarea' ) ).toHaveValue(
		/^.+Subscribe$/
	);
} );

test( 'the list shows what visitors see, all texts one click away, and the page checks at once', async ( {
	page,
} ) => {
	scenario( 'scan' );
	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( STRINGS ) );

	const shown = page.getByRole( 'navigation', {
		name: 'Texts by where they show',
	} );
	await expect(
		shown.getByRole( 'link', { name: /^Shown to visitors/ } )
	).toHaveAttribute( 'aria-current', 'true' );
	await expect( row( page, 'Designed with %s' ) ).toBeVisible();
	// Twenty Twenty-Five's palette names show only in the editors.
	await expect( page.locator( 'table.sc-table' ) ).not.toContainText(
		'Color name'
	);
	await expect(
		row( page, 'Designed with %s' ).locator( '.sc-chip' )
	).toHaveClass( /sc-chip--idle/ );

	// The text and its translation share the width.
	const text = await row( page, 'Designed with %s' )
		.locator( 'td.sc-string-text' )
		.boundingBox();
	const field = await row( page, 'Designed with %s' )
		.locator( 'td.sc-string-translation' )
		.boundingBox();
	expect( Math.abs( text.width - field.width ) ).toBeLessThan( 8 );

	// The check column's header checks every text of the page.
	await page.getByLabel( 'Select all on this page' ).check();
	const boxes = page.locator( 'input[name="rows[]"]' );
	const count = await boxes.count();
	await expect( page.locator( '[data-sitechorus-bulk-count]' ) ).toHaveText(
		`${ count.toLocaleString( 'en-US' ) } checked`
	);
	await page.getByLabel( 'Select all on this page' ).uncheck();
	await expect( page.locator( '[data-sitechorus-bulk-count]' ) ).toHaveText(
		''
	);
	await expectAccessibleAdmin( page );

	await shown.getByRole( 'link', { name: /^All texts/ } ).click();
	await expect( page ).toHaveURL( /shown=all/ );
	// Which page of the list they are on depends on the theme's version.
	await page.goto( `${ page.url() }&search=Accent+1` );
	await expect( page.locator( 'table.sc-table' ) ).toContainText(
		'Color name'
	);
	await expect(
		page
			.getByRole( 'navigation', { name: 'Texts by where they show' } )
			.getByRole( 'link', { name: /^All texts/ } )
	).toHaveAttribute( 'aria-current', 'true' );
} );

test( 'scan results and language pack rows read well with axe', async ( {
	page,
} ) => {
	scenario( 'pack' );
	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( `${ STRINGS }&status=translated` ) );

	const subscribe = row( page, 'Subscribe' );
	await expect( subscribe.locator( '.sc-chip' ) ).toHaveText(
		'Translated · from the language pack'
	);
	await expect( subscribe.locator( 'textarea' ) ).toHaveValue( 'Abonnieren' );
	await expect(
		page.locator( '.sc-card-head .sc-muted', {
			hasText: /already translated by language packs\.$/,
		} )
	).toBeVisible();
	await expectAccessibleAdmin( page );
} );

test( 'translate a theme text and the tagline without JavaScript @no-js', async ( {
	page,
} ) => {
	scenario( 'scan' );
	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( `${ STRINGS }&search=More+posts` ) );

	await row( page, 'More posts' )
		.locator( 'textarea' )
		.fill( 'Weitere Beiträge' );
	await page
		.locator( '#sitechorus-site-text-de-blogdescription' )
		.fill( TAGLINE );
	await expectAccessibleWithoutScripts( page, [ '.wrap.sitechorus-admin' ] );

	await Promise.all( [
		page.waitForURL( /notice=saved/ ),
		page
			.locator( '.sc-strings-save' )
			.getByRole( 'button', { name: 'Save' } )
			.click(),
	] );
	await expect( page.locator( '.sitechorus-notice' ) ).toContainText(
		'Saved 2 texts.'
	);
	await expect( row( page, 'More posts' ).locator( 'textarea' ) ).toHaveValue(
		'Weitere Beiträge'
	);

	// "Translate checked with…" leads to the Translate dialog's page.
	await row( page, 'More posts' ).locator( 'input[type="checkbox"]' ).check();
	await Promise.all( [
		page.waitForURL( /view=translate&strings=/ ),
		page.getByRole( 'button', { name: 'Translate checked with…' } ).click(),
	] );
	await expect( page.locator( '.sc-translate-what' ) ).toContainText(
		'1 theme or plugin text into German.'
	);

	await expectGermanPages( page );
} );
