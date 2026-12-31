/**
 * The Settings screen on the bilingual block lab: its six tabs, each with
 * its own intro and one form ending in one filled "Save".
 *
 * - With the keyboard only, with axe and the one-primary check on every
 *   tab: a German instruction and a glossary term from "Add a term" saved
 *   together, a refused address base marked at its field with the rest of
 *   the tab kept, then fixed and saved with the suggestion bar's position,
 *   a custom field copied to translations through "Add a field", WordPress
 *   AI's "Test" (the lab's fake AI client answers) keeping the typed
 *   monthly cap, then saved, a personal access token with "Copy" (the
 *   token in one read-only field and nowhere else, never shown again) and
 *   disconnected again, the export downloaded from its card and read, and
 *   how long activity and old change records are kept (chosen with the
 *   arrow keys) with the one switch that deletes the data with the plugin.
 * - One Save saves a field of every card of General and keeps every other
 *   tab's settings as they were, and Enter in a field saves the tab (never
 *   a source's Test or "Add a term"), with and without JavaScript.
 * - Language edit: the Save in the header, and only the address field of
 *   the chosen mode.
 * - "Running paid runs" is not offered while WordPress AI is not ready.
 * - "Translation notes": where German's readers live, measurements and facts
 *   that hold in one country, an empty place refused at its field, then
 *   chosen and saved with the keyboard only, the lines in their closed
 *   disclosure, axe and the layout at 390, 768 and 1440 px, and German's
 *   page with the same lines and the link back to its group.
 * - "Start of post addresses" under `/thema/%postname%/` (the test sets the
 *   structure itself and puts `/%postname%/` back): German's first row,
 *   saved with the keyboard, axe and the layout at 390, 768 and 1440 px, a
 *   German post under the new word with one 301 from the old address, and
 *   the row hidden under `/%postname%/` with the word kept by a Save.
 * - The lab's translator (who translates but does not manage) sees only
 *   Connected tools, and every other tab answers "not allowed".
 * - With JavaScript off (`@no-js`, the `chromium-no-js` project): each tab
 *   saved with its one Save, "Add a term" as a button that shows the tab
 *   again with an empty row, Language edit's address fields, the new
 *   token in its read-only field, and the export downloaded without losing
 *   what was chosen on the tab.
 *
 * Every setting is put back afterwards (tools/lab/settings-scenario.php).
 */
const fs = require( 'fs' );
const path = require( 'path' );
const { test, expect } = require( '@playwright/test' );
const {
	expectAccessibleAdmin,
	expectAccessibleWithoutScripts,
	expectCalm,
	expectOnePrimary,
	labWp,
	logIn,
	site,
	tabTo,
} = require( './support' );

test.describe.configure( { timeout: 300_000 } );

const SCENARIO = path.join(
	__dirname,
	'..',
	'..',
	'tools',
	'lab',
	'settings-scenario.php'
);
const SETTINGS = '/wp-admin/admin.php?page=sitechorus-settings';
const TOKEN_ONCE = 'Copy it now. SiteChorus cannot show it again.';

let before = '';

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
	before = Buffer.from( scenario( 'get' ) ).toString( 'base64' );
} );

test.afterEach( () => {
	scenario( 'restore', before );
	scenario( 'end-tokens', 'admin' );
	scenario( 'end-tokens', 'translator' );
} );

/**
 * A card of the screen, by its title.
 *
 * @param {import('@playwright/test').Page} page  Page.
 * @param {string}                          title Title.
 * @return {import('@playwright/test').Locator} The card.
 */
function card( page, title ) {
	return page.getByRole( 'region', { name: title, exact: true } );
}

/**
 * The Save button of the tab's form.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {import('@playwright/test').Locator} The button.
 */
function saveButton( page ) {
	return page
		.locator( 'form.sc-settings-form' )
		.getByRole( 'button', { name: 'Save', exact: true } );
}

/**
 * Presses Enter on the focused element and waits for the next page.
 *
 * @param {import('@playwright/test').Page} page    Page.
 * @param {RegExp|Function}                 address Where the page goes.
 */
async function enterAndWait( page, address ) {
	await Promise.all( [
		page.waitForURL( address ),
		page.keyboard.press( 'Enter' ),
	] );
}

/**
 * Presses Enter on a button that posts its form and answers with the
 * same address (a refusal, a test, a new token).
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function enterAndReload( page ) {
	await Promise.all( [
		page.waitForEvent( 'load' ),
		page.keyboard.press( 'Enter' ),
	] );
}

/**
 * Replaces the text of the focused field, with the keyboard.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string}                          text Text.
 */
async function typeOver( page, text ) {
	await page.keyboard.press( 'ControlOrMeta+A' );
	await page.keyboard.press( 'Delete' );
	await page.keyboard.type( text );
}

/**
 * Saves the tab with the keyboard and expects "Saved." on it.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function saveWithKeyboard( page ) {
	await tabTo( page, saveButton( page ), 300 );
	await enterAndWait( page, /notice=saved/ );
	await expect( page.locator( '.notice-success' ) ).toContainText( 'Saved.' );
}

/**
 * Saves the tab with a click and expects "Saved.".
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function saveWithClick( page ) {
	await Promise.all( [
		page.waitForURL( /notice=saved/ ),
		saveButton( page ).click(),
	] );
	await expect( page.locator( '.notice-success' ) ).toContainText( 'Saved.' );
}

/**
 * Opens a tab with the keyboard and checks it with axe.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string}                          name Tab.
 * @param {string}                          id   Its `tab=`.
 */
async function openTab( page, name, id ) {
	const tabs = page.getByRole( 'navigation', { name: 'Settings sections' } );
	await tabTo( page, tabs.getByRole( 'link', { name, exact: true } ), 300 );
	await enterAndWait( page, new RegExp( `tab=${ id }` ) );
	await expect(
		page
			.getByRole( 'navigation', { name: 'Settings sections' } )
			.locator( '[aria-current="page"]' )
	).toHaveText( name );
	await expectAccessibleAdmin( page );
	await expectCalm( page );
	if ( id === 'tools' ) {
		// Actions only: no form and no Save.
		await expect( page.locator( 'form.sc-settings-form' ) ).toHaveCount(
			0
		);
	} else {
		await expectOneFilledSave( page );
	}
}

/**
 * Expects the tab's one filled Save at the end of its form, after its
 * cards.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function expectOneFilledSave( page ) {
	await expect( page.locator( 'form.sc-settings-form' ) ).toHaveCount( 1 );
	await expect(
		page.locator( '.sitechorus-admin .button-primary:visible' )
	).toHaveCount( 1 );
	expect(
		await saveButton( page ).evaluate( ( button ) => {
			const order = Array.from(
				button.form.querySelectorAll(
					'.sc-card, [name="sitechorus_save"]'
				)
			);
			return (
				button.classList.contains( 'button-primary' ) &&
				order[ order.length - 1 ] === button
			);
		} )
	).toBe( true );
}

/**
 * Picks an option of a closed select with the arrow keys.
 *
 * @param {import('@playwright/test').Page}    page   Page.
 * @param {import('@playwright/test').Locator} select The select.
 * @param {string}                             value  The option's value.
 */
async function arrowTo( page, select, value ) {
	await tabTo( page, select, 300 );
	await page.keyboard.press( 'Home' );
	for ( let presses = 0; presses < 10; presses++ ) {
		if ( ( await select.inputValue() ) === value ) {
			return;
		}
		await page.keyboard.press( 'ArrowDown' );
	}
	throw new Error( `The select never reached ${ value }.` );
}

/**
 * Downloads the export from its card, checks how it is sent and reads the
 * file. The tab stays open behind it.
 *
 * @param {import('@playwright/test').Page} page  Page.
 * @param {Function}                        press Presses the button it gets.
 * @return {Promise<{text: string, data: Object}>} The file's text and what it holds.
 */
async function downloadExport( page, press ) {
	const address = page.url();
	const button = card( page, 'Export' ).getByRole( 'button', {
		name: 'Download the export',
		exact: true,
	} );
	const [ download, answer ] = await Promise.all( [
		page.waitForEvent( 'download' ),
		page.waitForResponse( /\/wp-admin\/admin-post\.php$/ ),
		press( button ),
	] );
	const { hostname } = new URL( address );
	const headers = answer.headers();
	expect( answer.status() ).toBe( 200 );
	expect( headers[ 'content-type' ] ).toBe(
		'application/json; charset=utf-8'
	);
	expect( headers[ 'x-content-type-options' ] ).toBe( 'nosniff' );
	expect( headers[ 'cache-control' ] ).toContain( 'no-cache' );
	expect( download.suggestedFilename() ).toMatch(
		new RegExp(
			`^sitechorus-export-${ hostname.replaceAll(
				'.',
				'\\.'
			) }-\\d{4}-\\d{2}-\\d{2}\\.json$`
		)
	);
	const text = fs.readFileSync( await download.path(), 'utf8' );
	const data = JSON.parse( text );
	expect( data.format ).toBe( 'sitechorus.export.v1' );
	expect( data.editions.map( ( edition ) => edition.id ) ).toEqual(
		expect.arrayContaining( [ 'en', 'de', 'fr' ] )
	);
	expect( data.groups.length ).toBeGreaterThan( 0 );
	expect( page.url() ).toBe( address );
	return { text, data };
}

/**
 * Expects the new token in exactly one read-only field and nowhere else
 * in the page, and returns it.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {Promise<string>} The token.
 */
async function expectTokenOnce( page ) {
	const callout = page.locator( '[data-sitechorus-new-token]' );
	await expect( callout ).toContainText( TOKEN_ONCE );
	await expect( callout ).toContainText(
		'Your personal access token "Lab laptop" is ready.'
	);
	const field = callout.getByLabel( 'Personal access token' );
	await expect( field ).toHaveAttribute( 'readonly', /.*/ );
	const token = await field.inputValue();
	expect( token.length ).toBeGreaterThan( 20 );
	const fields = await page
		.locator( 'input, textarea' )
		.evaluateAll(
			( elements, value ) =>
				elements.filter( ( element ) => element.value === value )
					.length,
			token
		);
	expect( fields, 'fields holding the token' ).toBe( 1 );
	expect( ( await page.content() ).split( token ).length - 1 ).toBe( 1 );
	return token;
}

test( 'every tab with the keyboard only, axe and one primary button', async ( {
	page,
	context,
} ) => {
	await context.grantPermissions( [ 'clipboard-read', 'clipboard-write' ] );
	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( SETTINGS ) );
	await expect( page.locator( 'h1' ) ).toHaveText( 'Settings' );
	await expect(
		page
			.getByRole( 'navigation', { name: 'Settings sections' } )
			.locator( '[aria-current="page"]' )
	).toHaveText( 'General' );
	await expect( page.locator( '.sc-intro' ) ).toHaveText(
		'Choose who translates, how translations should sound and which terms are always translated the same way.'
	);
	await expectAccessibleAdmin( page );
	await expectCalm( page );
	await expectOneFilledSave( page );

	// General: no blank glossary rows until "Add a term".
	const glossary = card( page, 'Glossary' );
	const rows = glossary.locator( 'tbody tr' );
	await expect( rows ).toHaveCount( 0 );
	await expect( glossary ).toContainText( 'No terms yet.' );

	// General: an instruction for German and a term, saved together.
	const how = card( page, 'Translation notes' );
	const instruction = 'Address readers informally, with du.';
	await tabTo(
		page,
		how
			.getByRole( 'group', { name: 'German' } )
			.getByLabel( 'Instructions' ),
		300
	);
	await typeOver( page, instruction );
	await tabTo(
		page,
		glossary.getByRole( 'button', { name: 'Add a term' } ),
		300
	);
	await page.keyboard.press( 'Enter' );
	await expect( rows ).toHaveCount( 1 );
	await expect( rows.last().getByLabel( 'Term' ) ).toBeFocused();
	await expect( glossary ).not.toContainText( 'No terms yet.' );
	await page.keyboard.type( 'raised bed' );
	await page.keyboard.press( 'Tab' );
	await expect( rows.last().getByLabel( 'German' ) ).toBeFocused();
	await page.keyboard.type( 'Hochbeet' );
	await saveWithKeyboard( page );
	await expect( card( page, 'Glossary' ) ).toContainText( '1 term' );
	await expect(
		card( page, 'Glossary' ).getByLabel( 'Term' ).first()
	).toHaveValue( 'raised bed' );
	await expect(
		card( page, 'Translation notes' )
			.getByRole( 'group', { name: 'German' } )
			.getByLabel( 'Instructions' )
	).toHaveValue( instruction );
	await expectAccessibleAdmin( page );
	await expectCalm( page );

	// Addresses: a base WordPress needs is refused at its field, and the
	// tab keeps what was typed in its other cards.
	await openTab( page, 'Addresses', 'addresses' );
	const suggestion = card( page, "Suggest the visitor's language" );
	await arrowTo( page, suggestion.getByLabel( 'Position' ), 'top' );
	const bases = card( page, 'Translated address parts' );
	await tabTo(
		page,
		bases
			.getByRole( 'group', { name: 'German' } )
			.getByLabel( 'Category base' ),
		300
	);
	await typeOver( page, 'wp-admin' );
	await tabTo( page, saveButton( page ), 300 );
	await enterAndReload( page );
	const base = card( page, 'Translated address parts' )
		.getByRole( 'group', { name: 'German' } )
		.getByLabel( 'Category base' );
	await expect( base ).toHaveAttribute( 'aria-invalid', 'true' );
	await expect( base ).toHaveValue( 'wp-admin' );
	await expect( base ).toHaveAccessibleDescription(
		/WordPress uses "wp-admin" in its own addresses\. Choose another base\./
	);
	await expect( page.locator( '.notice-success' ) ).toHaveCount( 0 );
	await expect( page.locator( '.notice-error' ) ).toContainText(
		'Nothing was saved. The marked fields below say why.'
	);
	await expect(
		card( page, "Suggest the visitor's language" ).getByLabel( 'Position' )
	).toHaveValue( 'top' );
	await expectAccessibleAdmin( page );

	// Fixed, the same Save saves the base and the position.
	await tabTo( page, base, 300 );
	await typeOver( page, 'themen' );
	await saveWithKeyboard( page );
	await expect(
		card( page, "Suggest the visitor's language" ).getByLabel( 'Position' )
	).toHaveValue( 'top' );
	await expect(
		card( page, 'Translated address parts' )
			.getByRole( 'group', { name: 'German' } )
			.getByLabel( 'Category base' )
	).toHaveValue( 'themen' );
	await expectAccessibleAdmin( page );
	await expectCalm( page );

	// Content: a custom field copied to translations, from "Add a field".
	await openTab( page, 'Content', 'content' );
	const fields = card( page, 'Custom fields' );
	const fieldRows = fields.locator( 'tbody tr' );
	const blank = await fieldRows.count();
	await tabTo(
		page,
		fields.getByRole( 'button', { name: 'Add a field' } ),
		300
	);
	await page.keyboard.press( 'Enter' );
	await expect( fieldRows ).toHaveCount( blank + 1 );
	const added = fieldRows.last();
	await expect( added.getByRole( 'textbox' ) ).toBeFocused();
	await page.keyboard.type( 'lab_care_notes' );
	await page.keyboard.press( 'Tab' );
	await expect(
		added.getByRole( 'radio', { name: 'Translate' } )
	).toBeFocused();
	await page.keyboard.press( 'ArrowDown' );
	await expect(
		added.getByRole( 'radio', { name: 'Copy to translations' } )
	).toBeChecked();
	await saveWithKeyboard( page );
	const saved = card( page, 'Custom fields' )
		.locator( 'tbody tr' )
		.filter( { hasText: 'lab_care_notes' } );
	await expect(
		saved.getByRole( 'radio', { name: 'Copy to translations' } )
	).toBeChecked();
	await expectAccessibleAdmin( page );
	await expectCalm( page );

	// Translation sources: the test keeps the typed cap; the Save saves it.
	await openTab( page, 'Translation sources', 'sources' );
	const ai = card( page, 'WordPress AI' );
	await tabTo( page, ai.getByLabel( 'Monthly cap' ), 300 );
	await typeOver( page, '5000' );
	await tabTo(
		page,
		ai.getByRole( 'button', { name: 'Test WordPress AI' } ),
		30
	);
	await enterAndReload( page );
	await expect( page.locator( '.notice-success' ) ).toBeVisible();
	await expect(
		card( page, 'WordPress AI' ).getByLabel( 'Monthly cap' )
	).toHaveValue( '5000' );
	await expectAccessibleAdmin( page );
	await expectCalm( page );
	await saveWithKeyboard( page );
	await expect(
		card( page, 'WordPress AI' ).getByLabel( 'Monthly cap' )
	).toHaveValue( '5000' );
	await expectAccessibleAdmin( page );
	await expectCalm( page );

	// Connected tools: actions only, no Save; a personal access token,
	// copied, shown only once.
	await openTab( page, 'Connected tools', 'tools' );
	await expect( card( page, 'Your tools' ) ).toContainText(
		'No tools are connected.'
	);
	const create = card( page, 'Create a personal access token' );
	await tabTo( page, create.getByLabel( 'Name' ), 300 );
	await page.keyboard.type( 'Lab laptop' );
	await tabTo(
		page,
		create.getByRole( 'button', { name: 'Create token' } ),
		30
	);
	await enterAndReload( page );
	const token = await expectTokenOnce( page );
	const field = page.locator( '#sitechorus-new-token' );
	await expect( field ).toBeFocused();
	await expectAccessibleAdmin( page );
	await expectCalm( page );
	await tabTo(
		page,
		page
			.locator( '[data-sitechorus-new-token]' )
			.getByRole( 'button', { name: 'Copy' } ),
		5
	);
	await page.keyboard.press( 'Enter' );
	await expect( page.locator( '[data-sitechorus-live]' ) ).toHaveText(
		'Copied.'
	);
	expect(
		await page.evaluate( () => window.navigator.clipboard.readText() )
	).toBe( token );

	// Never again: the next visit shows the token in the list, not itself.
	await page.goto( site( 'block' ).at( `${ SETTINGS }&tab=tools` ) );
	await expect( page.locator( '[data-sitechorus-new-token]' ) ).toHaveCount(
		0
	);
	expect( await page.content() ).not.toContain( token );
	const disconnect = card( page, 'Your tools' ).getByRole( 'button', {
		name: /^Disconnect Lab laptop/,
	} );
	await tabTo( page, disconnect, 300 );
	await enterAndWait( page, /notice=disconnected/ );
	await expect( page.locator( '.notice-success' ) ).toContainText(
		'Disconnected.'
	);
	await expect( card( page, 'Your tools' ) ).toContainText(
		'No tools are connected.'
	);

	// Data and privacy: how long records are kept and one switch, in plain
	// words, saved together with the tab's one Save.
	await openTab( page, 'Data and privacy', 'privacy' );
	await expect( card( page, 'What SiteChorus stores' ) ).toContainText(
		'kept only in a form that cannot be turned back'
	);
	await expect( page.locator( 'body' ) ).not.toContainText( 'fingerprint' );
	await expect( card( page, 'Export' ) ).toContainText(
		'Keys, passwords and the sign-ins of connected tools are never in this file.'
	);
	const exported = await downloadExport( page, async ( button ) => {
		await tabTo( page, button, 300 );
		await page.keyboard.press( 'Enter' );
	} );
	expect( exported.text ).toMatch( /^\{\n {4}"format": / );
	expect( exported.text ).not.toContain( token );
	expect( exported.data.settings.keep_activity ).toBe( '1_year' );
	const keepActivity = () =>
		card( page, 'Keep activity for' ).getByRole( 'combobox', {
			name: 'Keep activity for',
		} );
	const keepRecords = () =>
		card( page, 'Keep old change records for' ).getByRole( 'combobox', {
			name: 'Keep old change records for',
		} );
	await expect( keepActivity() ).toHaveValue( '1_year' );
	await expect( keepActivity() ).toHaveAccessibleDescription(
		'Older entries are deleted once a day. The records of who erased personal data and who changed rights are kept.'
	);
	await expect( keepRecords() ).toHaveValue( '1_year' );
	await expect( keepRecords() ).toHaveAccessibleDescription(
		/the current one is always kept\.$/
	);
	await tabTo( page, keepActivity(), 300 );
	await page.keyboard.press( 'ArrowDown' );
	await expect( keepActivity() ).toHaveValue( '2_years' );
	await page.keyboard.press( 'Tab' );
	await expect( keepRecords() ).toBeFocused();
	await page.keyboard.press( 'ArrowUp' );
	await expect( keepRecords() ).toHaveValue( '3_months' );
	const uninstall = card( page, 'When the plugin is deleted' );
	await expect( uninstall.getByRole( 'checkbox' ) ).toHaveCount( 1 );
	await tabTo(
		page,
		uninstall.getByRole( 'checkbox', {
			name: 'Delete all SiteChorus data when the plugin is deleted',
		} ),
		300
	);
	await page.keyboard.press( 'Space' );
	await saveWithKeyboard( page );
	await expect( keepActivity() ).toHaveValue( '2_years' );
	await expect( keepRecords() ).toHaveValue( '3_months' );
	await expect(
		card( page, 'When the plugin is deleted' ).getByRole( 'checkbox', {
			name: 'Delete all SiteChorus data when the plugin is deleted',
		} )
	).toBeChecked();
	const kept = JSON.parse( scenario( 'get' ) ).settings;
	expect( [ kept.keep_activity, kept.keep_old_change_records ] ).toEqual( [
		'2_years',
		'3_months',
	] );
	await expectAccessibleAdmin( page );
	await expectCalm( page );
} );

test( 'one Save saves every card of its tab and keeps the other tabs', async ( {
	page,
} ) => {
	await logIn( page, 'block' );
	const others = ( settings ) => {
		const copy = { ...settings };
		for ( const field of [ 'roles', 'translation_notes', 'glossary' ] ) {
			delete copy[ field ];
		}
		return copy;
	};
	const start = JSON.parse( scenario( 'get' ) ).settings;

	await page.goto( site( 'block' ).at( `${ SETTINGS }&tab=general` ) );
	await card( page, 'Who can translate' )
		.getByRole( 'checkbox', { name: 'Translate: Author' } )
		.check();
	await card( page, 'Translation notes' )
		.getByRole( 'group', { name: 'French' } )
		.getByLabel( 'Instructions' )
		.fill( 'Vouvoyez les lecteurs.' );
	await card( page, 'Glossary' )
		.getByRole( 'button', { name: 'Add a term' } )
		.click();
	await card( page, 'Glossary' )
		.locator( 'tbody tr' )
		.last()
		.getByLabel( 'Term' )
		.fill( 'compost' );
	await saveWithClick( page );

	const after = JSON.parse( scenario( 'get' ) ).settings;
	expect( after.roles.author.translate ).toBe( true );
	expect( after.translation_notes.fr.instructions ).toBe(
		'Vouvoyez les lecteurs.'
	);
	expect( after.glossary.map( ( entry ) => entry.term ) ).toContain(
		'compost'
	);
	expect( others( after ) ).toEqual( others( start ) );
} );

test( "Enter in a field saves the tab, never a card's Test", async ( {
	page,
} ) => {
	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( `${ SETTINGS }&tab=sources` ) );
	const cap = card( page, 'WordPress AI' ).getByLabel( 'Monthly cap' );
	await cap.fill( '4321' );
	await Promise.all( [
		page.waitForURL( /notice=saved/ ),
		cap.press( 'Enter' ),
	] );
	await expect( page.locator( '.notice-success' ) ).toHaveText( 'Saved.' );
	await expect(
		card( page, 'WordPress AI' ).getByLabel( 'Monthly cap' )
	).toHaveValue( '4321' );
	expect( JSON.parse( scenario( 'get' ) ).cap ).toBe( 4321 );
	await expectOneFilledSave( page );
} );

test( 'Language edit has its Save in the header and only the chosen address field', async ( {
	page,
} ) => {
	await logIn( page, 'block' );
	await page.goto(
		site( 'block' ).at(
			'/wp-admin/admin.php?page=sitechorus-languages&view=edit&edition=fr'
		)
	);
	const save = page
		.locator( '.sc-head' )
		.getByRole( 'button', { name: 'Save', exact: true } );
	await expect( save ).toHaveClass( /button-primary/ );
	// One visible primary: the bar at the bottom shows only under 783 px.
	await expect(
		page.locator( '.sitechorus-admin .button-primary:visible' )
	).toHaveCount( 1 );
	await expect(
		page.getByRole( 'textbox', { name: 'Prefix' } )
	).toBeVisible();
	await expect(
		page.getByRole( 'textbox', { name: 'Domain' } )
	).toBeHidden();

	await page.getByRole( 'radio', { name: /On its own domain/ } ).check();
	await expect(
		page.getByRole( 'textbox', { name: 'Domain' } )
	).toBeVisible();
	await expect(
		page.getByRole( 'textbox', { name: 'Prefix' } )
	).toBeHidden();
	await page.getByRole( 'radio', { name: /With a prefix/ } ).check();
	await expect(
		page.getByRole( 'textbox', { name: 'Domain' } )
	).toBeHidden();

	// Saving from the header keeps the language as it is.
	await page.getByRole( 'textbox', { name: 'Name', exact: true } ).focus();
	await Promise.all( [ page.waitForURL( /notice=saved/ ), save.click() ] );
	await expect( page.locator( '.notice-success' ) ).toContainText(
		'Saved French.'
	);
	await expectAccessibleAdmin( page );
} );

test( '"Running paid runs" is not offered while WordPress AI is not ready', async ( {
	page,
} ) => {
	labWp( 'block', [
		'option',
		'update',
		'sitechorus_lab_fake_ai_unavailable',
		'1',
	] );
	try {
		await logIn( page, 'block' );
		await page.goto( site( 'block' ).at( `${ SETTINGS }&tab=sources` ) );
		await expect( card( page, 'WordPress AI' ) ).toBeVisible();
		await expect( card( page, 'Running paid runs' ) ).toHaveCount( 0 );
		// DeepL without a key is not ready either, so it does not offer the card.
		await expect( card( page, 'DeepL' ) ).toContainText( 'Not set up' );
		await expect(
			card( page, 'DeepL' ).getByLabel( 'DeepL API key' )
		).toHaveAttribute( 'type', 'password' );
		await expectAccessibleAdmin( page );
		await expectCalm( page );
	} finally {
		labWp( 'block', [
			'option',
			'delete',
			'sitechorus_lab_fake_ai_unavailable',
		] );
	}
} );

test( 'the start of post addresses is its own first row, and kept while hidden', async ( {
	page,
} ) => {
	// The labs run /%postname%/, whose addresses start with no fixed words.
	labWp( 'block', [ 'rewrite', 'structure', '/thema/%postname%/' ] );
	try {
		await logIn( page, 'block' );
		await page.goto( site( 'block' ).at( `${ SETTINGS }&tab=addresses` ) );
		const german = card( page, 'Translated address parts' ).getByRole(
			'group',
			{ name: 'German' }
		);
		const front = german.getByLabel( 'Start of post addresses' );
		await expect( front ).toHaveAttribute( 'placeholder', 'thema' );
		await expect( front ).toHaveAccessibleDescription(
			'/thema/my-post/ becomes /de/topic/my-post/ for example. Archives whose addresses start with it follow. Old addresses redirect.'
		);

		// The language's first field, filled with the keyboard only.
		await expect(
			german.locator( 'input[type="text"]' ).first()
		).toHaveAttribute( 'name', 'bases[de][front]' );
		await tabTo( page, front, 300 );
		await page.keyboard.type( 'artikel' );
		await enterAndWait( page, /notice=saved/ );
		await expect( page.locator( '.notice-success' ) ).toHaveText(
			'Saved.'
		);
		await expect( front ).toHaveValue( 'artikel' );
		await expect( front ).toHaveAccessibleDescription(
			/^\/thema\/my-post\/ becomes \/de\/artikel\/my-post\/ for example\./
		);
		for ( const width of [ 390, 768, 1440 ] ) {
			await page.setViewportSize( { width, height: 900 } );
			await expectAccessibleAdmin( page );
		}

		// German posts live under the new word, and the old address answers once.
		const address = labWp( 'block', [
			'eval',
			'$p = get_posts( array( "post_type" => "post", "edition" => "de", "numberposts" => 1, "suppress_filters" => false ) ); echo get_permalink( $p[0] );',
		] ).trim();
		expect( address ).toMatch( /\/de\/artikel\/[^/]+\/$/ );
		const old = await page.request.get(
			address.replace( '/de/artikel/', '/de/thema/' ),
			{
				maxRedirects: 0,
			}
		);
		expect( old.status() ).toBe( 301 );
		expect( old.headers().location ).toBe( address );
		const current = await page.request.get( address, { maxRedirects: 0 } );
		expect( current.status() ).toBe( 200 );

		// Without fixed words the row is hidden, and saving keeps the word.
		labWp( 'block', [ 'rewrite', 'structure', '/%postname%/' ] );
		await page.goto( site( 'block' ).at( `${ SETTINGS }&tab=addresses` ) );
		await expect(
			german.getByLabel( 'Start of post addresses' )
		).toHaveCount( 0 );
		await saveWithClick( page );
		expect( JSON.parse( scenario( 'get' ) ).settings.bases.de.front ).toBe(
			'artikel'
		);
	} finally {
		labWp( 'block', [ 'rewrite', 'structure', '/%postname%/' ] );
	}
} );

test( 'where the readers live, measurements and facts of one country save with the keyboard and show as lines', async ( {
	page,
} ) => {
	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( `${ SETTINGS }&tab=general` ) );

	const german = page.locator( '#sitechorus-notes-de' );
	await expect( german ).toBeVisible();
	const everywhere = german.getByLabel( 'In many countries' );
	const place = german.getByLabel( 'Mainly in one country or region' );
	const where = german.getByLabel( 'Country or region', { exact: true } );
	await expect( everywhere ).toBeChecked();
	// The place's field shows only with "Mainly in one country or region".
	await expect( where ).toBeHidden();
	await expect(
		german.getByLabel(
			"Keep the original's values and add your readers' units in brackets"
		)
	).toBeChecked();
	await expect(
		german.getByLabel(
			'Say which country they apply to, with a short hint for readers elsewhere'
		)
	).toBeChecked();

	// The lines in their closed disclosure, in English.
	const lines = german.locator( 'details', {
		hasText: 'What SiteChorus asks the translator',
	} );
	await expect( lines ).not.toHaveAttribute( 'open', /.*/ );
	await expect( lines.locator( 'ul[lang="en"]' ) ).toBeHidden();

	// An empty place is refused at its field, the rest kept. Tab reaches a
	// radio group at its checked choice; the arrow keys choose within it.
	await tabTo( page, everywhere, 400 );
	await page.keyboard.press( 'ArrowDown' );
	await expect( place ).toBeChecked();
	await expect( where ).toBeVisible();
	await saveButton( page ).click();
	await page.waitForLoadState( 'domcontentloaded' );
	await expect( where ).toHaveAttribute( 'aria-invalid', 'true' );
	await expect( where ).toHaveAccessibleDescription(
		'Name the country or region where the readers live.'
	);
	await expect( place ).toBeChecked();

	// Chosen and saved with the keyboard only.
	await tabTo( page, where, 400 );
	await page.keyboard.type( 'Austria' );
	const readers = german.getByLabel(
		"Use your readers' units and keep the original's values in brackets"
	);
	await tabTo(
		page,
		german.getByLabel(
			"Keep the original's values and add your readers' units in brackets"
		),
		400
	);
	await page.keyboard.press( 'ArrowDown' );
	await expect( readers ).toBeChecked();
	await saveWithKeyboard( page );

	await expect( where ).toHaveValue( 'Austria' );
	await expect( readers ).toBeChecked();
	await lines.locator( 'summary' ).click();
	await expect( lines.locator( 'ul[lang="en"] li' ).first() ).toHaveText(
		'The readers live in this country or region: Austria.'
	);
	await expect( lines ).toContainText(
		'Translation sources get these lines in English with every part they translate into German.'
	);
	for ( const width of [ 390, 768, 1440 ] ) {
		await page.setViewportSize( { width, height: 900 } );
		await expectAccessibleAdmin( page );
	}
	await page.setViewportSize( { width: 1280, height: 900 } );

	// The language's page shows the same lines and leads back here.
	await page.goto(
		site( 'block' ).at(
			'/wp-admin/admin.php?page=sitechorus-languages&view=edit&edition=de'
		)
	);
	const how = card( page, 'Translation notes' );
	await expect( how ).toContainText(
		'What SiteChorus asks every translation source for German pages:'
	);
	await expect( how.locator( 'ul[lang="en"] li' ).first() ).toHaveText(
		'The readers live in this country or region: Austria.'
	);
	for ( const width of [ 390, 768, 1440 ] ) {
		await page.setViewportSize( { width, height: 900 } );
		await expectAccessibleAdmin( page );
	}
	await page.setViewportSize( { width: 1280, height: 900 } );
	await how
		.getByRole( 'link', {
			name: 'Change the translation notes for German',
		} )
		.click();
	await expect( page ).toHaveURL( /tab=general#sitechorus-notes-de$/ );
	await expect( page.locator( '#sitechorus-notes-de' ) ).toBeInViewport();
} );

test( 'a translator sees only Connected tools', async ( { page } ) => {
	await logIn( page, 'block', 'translator' );
	await page.goto( site( 'block' ).at( SETTINGS ) );
	await expect( page.locator( 'h1' ) ).toHaveText( 'Settings' );
	await expect( page.locator( '.sc-intro' ) ).toHaveText(
		'The tools you connected to SiteChorus, and your personal access tokens.'
	);
	await expect(
		page.getByRole( 'navigation', { name: 'Settings sections' } )
	).toHaveCount( 0 );
	await expect( card( page, 'Your tools' ) ).toBeVisible();
	await expect(
		card( page, 'Create a personal access token' )
	).toBeVisible();
	await expect( card( page, "Everyone's tools" ) ).toHaveCount( 0 );
	await expect( card( page, 'Registered tools' ) ).toHaveCount( 0 );
	await expectAccessibleAdmin( page );
	await expectCalm( page );

	// Their own token, with the keyboard.
	const create = card( page, 'Create a personal access token' );
	await tabTo( page, create.getByLabel( 'Name' ), 300 );
	await page.keyboard.type( 'Lab laptop' );
	await tabTo(
		page,
		create.getByRole( 'button', { name: 'Create token' } ),
		30
	);
	await enterAndReload( page );
	await expectTokenOnce( page );
	await expectAccessibleAdmin( page );

	for ( const tab of [
		'general',
		'addresses',
		'content',
		'sources',
		'privacy',
	] ) {
		const answer = await page.goto(
			site( 'block' ).at( `${ SETTINGS }&tab=${ tab }` )
		);
		expect( answer.status(), tab ).toBe( 403 );
		await expect( page.locator( 'body' ) ).toContainText(
			'You do not have permission to change the SiteChorus settings.'
		);
	}
} );

test( 'Enter in a field saves the tab without JavaScript @no-js', async ( {
	page,
} ) => {
	await logIn( page, 'block' );
	// Instructions is a text area that grows with its text: Enter adds a line there.
	await page.goto( site( 'block' ).at( `${ SETTINGS }&tab=general` ) );
	const instructions = card( page, 'Translation notes' )
		.getByRole( 'group', { name: 'French' } )
		.getByLabel( 'Instructions' );
	await expect( instructions ).toHaveJSProperty( 'tagName', 'TEXTAREA' );
	await expect( instructions ).toHaveAttribute( 'maxlength', '1000' );

	await page.goto( site( 'block' ).at( `${ SETTINGS }&tab=addresses` ) );
	const base = () =>
		card( page, 'Translated address parts' )
			.getByRole( 'group', { name: 'German' } )
			.getByLabel( 'Category base' );
	await base().fill( 'rubriken' );
	await Promise.all( [
		page.waitForURL( /notice=saved/ ),
		base().press( 'Enter' ),
	] );
	await expect( page.locator( '.notice-success' ) ).toHaveText( 'Saved.' );
	await expect( base() ).toHaveValue( 'rubriken' );
} );

test( 'each tab saved with its one Save without JavaScript @no-js', async ( {
	page,
} ) => {
	await logIn( page, 'block' );

	// General: "Add a term" shows the tab again with an empty row and what
	// was typed; one Save saves the instruction and the term.
	await page.goto( site( 'block' ).at( `${ SETTINGS }&tab=general` ) );
	await expect( card( page, 'Glossary' ).locator( 'tbody tr' ) ).toHaveCount(
		0
	);
	await card( page, 'Translation notes' )
		.getByRole( 'group', { name: 'French' } )
		.getByLabel( 'Instructions' )
		.fill( 'Vouvoyez les lecteurs.' );
	await Promise.all( [
		page.waitForEvent( 'load' ),
		card( page, 'Glossary' )
			.getByRole( 'button', { name: 'Add a term' } )
			.click(),
	] );
	await expect( page.locator( '.notice' ) ).toHaveCount( 0 );
	const row = card( page, 'Glossary' ).locator( 'tbody tr' );
	await expect( row ).toHaveCount( 1 );
	await expect( row.getByLabel( 'Term' ) ).toBeFocused();
	await expect(
		card( page, 'Translation notes' )
			.getByRole( 'group', { name: 'French' } )
			.getByLabel( 'Instructions' )
	).toHaveValue( 'Vouvoyez les lecteurs.' );
	await row.getByLabel( 'Term' ).fill( 'mulch' );
	await saveWithClick( page );
	await expect(
		card( page, 'Translation notes' )
			.getByRole( 'group', { name: 'French' } )
			.getByLabel( 'Instructions' )
	).toHaveValue( 'Vouvoyez les lecteurs.' );
	await expect(
		card( page, 'Glossary' ).getByLabel( 'Term' ).first()
	).toHaveValue( 'mulch' );
	await expectOnePrimary( page );
	await expectCalm( page );
	await expectAccessibleWithoutScripts( page, [ '.wrap.sitechorus-admin' ] );

	// Addresses: German for search engines.
	await page.goto( site( 'block' ).at( `${ SETTINGS }&tab=addresses` ) );
	await card( page, 'Default version for search engines' )
		.getByRole( 'radio', { name: 'German' } )
		.check();
	await saveWithClick( page );
	await expect(
		card( page, 'Default version for search engines' ).getByRole( 'radio', {
			name: 'German',
		} )
	).toBeChecked();
	await expectOnePrimary( page );
	await expectAccessibleWithoutScripts( page, [ '.wrap.sitechorus-admin' ] );

	// Content: a custom field in the empty row.
	await page.goto( site( 'block' ).at( `${ SETTINGS }&tab=content` ) );
	const fieldRow = card( page, 'Custom fields' ).locator( 'tbody tr' ).last();
	await fieldRow.getByRole( 'textbox' ).fill( 'lab_no_script_field' );
	await fieldRow
		.getByRole( 'radio', { name: 'Copy to translations' } )
		.check();
	await saveWithClick( page );
	await expect(
		card( page, 'Custom fields' )
			.locator( 'tbody tr' )
			.filter( { hasText: 'lab_no_script_field' } )
			.getByRole( 'radio', { name: 'Copy to translations' } )
	).toBeChecked();
	await expectOnePrimary( page );

	// Translation sources: paid runs without confirming, offered once
	// WordPress AI passed its check.
	labWp( 'block', [
		'eval',
		'( new SiteChorus\\Sources\\SourceChecks() )->store( "wordpress-ai", true );',
	] );
	await page.goto( site( 'block' ).at( `${ SETTINGS }&tab=sources` ) );
	await card( page, 'Running paid runs' ).getByRole( 'checkbox' ).check();
	await saveWithClick( page );
	await expect(
		card( page, 'Running paid runs' ).getByRole( 'checkbox' )
	).toBeChecked();
	await expectOnePrimary( page );
	await expectAccessibleWithoutScripts( page, [ '.wrap.sitechorus-admin' ] );

	// Connected tools: the token in its read-only field, no Copy button.
	await page.goto( site( 'block' ).at( `${ SETTINGS }&tab=tools` ) );
	const create = card( page, 'Create a personal access token' );
	await create.getByLabel( 'Name' ).fill( 'Lab laptop' );
	await Promise.all( [
		page.waitForEvent( 'load' ),
		create.getByRole( 'button', { name: 'Create token' } ).click(),
	] );
	await expectTokenOnce( page );
	await expect(
		page
			.locator( '[data-sitechorus-new-token]' )
			.getByRole( 'button', { name: 'Copy' } )
	).toBeHidden();
	await expectOnePrimary( page );
	await expectCalm( page );
	await expectAccessibleWithoutScripts( page, [ '.wrap.sitechorus-admin' ] );

	// Data and privacy: how long records are kept and the one switch.
	await page.goto( site( 'block' ).at( `${ SETTINGS }&tab=privacy` ) );
	await card( page, 'Keep activity for' )
		.getByRole( 'combobox', { name: 'Keep activity for' } )
		.selectOption( '90_days' );
	await card( page, 'Keep old change records for' )
		.getByRole( 'combobox', { name: 'Keep old change records for' } )
		.selectOption( 'forever' );
	await card( page, 'When the plugin is deleted' )
		.getByRole( 'checkbox', {
			name: 'Delete all SiteChorus data when the plugin is deleted',
		} )
		.check();
	// The export holds what is saved, and what was chosen stays for Save.
	const { data } = await downloadExport( page, ( button ) => button.click() );
	expect( data.settings.keep_activity ).toBe( '1_year' );
	await saveWithClick( page );
	await expect(
		card( page, 'Keep activity for' ).getByRole( 'combobox', {
			name: 'Keep activity for',
		} )
	).toHaveValue( '90_days' );
	await expect(
		card( page, 'Keep old change records for' ).getByRole( 'combobox', {
			name: 'Keep old change records for',
		} )
	).toHaveValue( 'forever' );
	await expect(
		card( page, 'When the plugin is deleted' ).getByRole( 'checkbox', {
			name: 'Delete all SiteChorus data when the plugin is deleted',
		} )
	).toBeChecked();
	await expectOnePrimary( page );
	await expectCalm( page );
	await expectAccessibleWithoutScripts( page, [ '.wrap.sitechorus-admin' ] );

	// Language edit: the chosen mode's field only, also without scripts.
	await page.goto(
		site( 'block' ).at(
			'/wp-admin/admin.php?page=sitechorus-languages&view=edit&edition=fr'
		)
	);
	await expect(
		page.getByRole( 'textbox', { name: 'Domain' } )
	).toBeHidden();
	await page.getByRole( 'radio', { name: /On its own domain/ } ).check();
	await expect(
		page.getByRole( 'textbox', { name: 'Domain' } )
	).toBeVisible();
	await expect(
		page.getByRole( 'textbox', { name: 'Prefix' } )
	).toBeHidden();
	await expectOnePrimary( page );
	await expectAccessibleWithoutScripts( page, [ '.wrap.sitechorus-admin' ] );
} );
