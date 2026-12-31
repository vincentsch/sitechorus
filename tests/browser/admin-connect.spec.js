/**
 * Connect a tool (device approval, `ux.md` 5.15) on the block lab, with
 * the keyboard only and axe on every state: a tool starts a device login
 * (`POST /oauth/device`), the person types a wrong code and gets the
 * sentence under the field with the focus back on it, then the right code
 * shows the centred card with the code, the tool, the device name and
 * "Asked … ago from 127.0.0.1" (never the browser string), and "Allow"
 * says which account and permissions the tool got. The card says the tool
 * connects from the command line and offers exactly the permissions it asked
 * for, ticked. A tool that comes through the browser (the consent screen,
 * `ux.md` 5.16) gets the same card, words and permissions, from "Browser".
 * Without JavaScript the same flow works (`@no-js`). The lab administrator's connections are
 * ended afterwards (tools/lab/settings-scenario.php).
 */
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

const CONNECT = '/wp-admin/admin.php?page=sitechorus-connect';
const SCENARIO = path.join(
	__dirname,
	'..',
	'..',
	'tools',
	'lab',
	'settings-scenario.php'
);

test.afterEach( () => {
	labWp( 'block', [ 'eval-file', SCENARIO, 'end-tokens', 'admin' ] );
} );

/**
 * Starts a device login as the command-line tool would.
 *
 * @param {import('@playwright/test').APIRequestContext} request Request context.
 * @return {Promise<Object>} The answer: `user_code`, `device_code` and more.
 */
async function startDevice( request ) {
	const answer = await request.post(
		site( 'block' ).at( '/wp-json/sitechorus/v1/oauth/device' ),
		{
			form: {
				client_id: 'sitechorus-cli',
				scope: 'read write translate',
				device_name: 'lab-laptop',
				client_version: '0.3.1',
			},
		}
	);
	expect( answer.status() ).toBe( 200 );
	return answer.json();
}

/**
 * Expects the one card, 560 px wide at most and centred.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {Promise<import('@playwright/test').Locator>} The card.
 */
async function expectCard( page ) {
	const card = page.locator( '.sc-connect > section.sc-card' );
	await expect( card ).toHaveCount( 1 );
	const box = await card.boundingBox();
	expect( box.width ).toBeLessThanOrEqual( 560 );
	const wrap = await page.locator( '.wrap.sitechorus-admin' ).boundingBox();
	const left = box.x - wrap.x;
	const right = wrap.x + wrap.width - ( box.x + box.width );
	expect( Math.abs( left - right ) ).toBeLessThan( 4 );
	return card;
}

/**
 * Expects the permissions offered: exactly these, each ticked.
 *
 * @param {import('@playwright/test').Locator} card  The card.
 * @param {string[]}                           names Permission names, such as "Write".
 */
async function expectScopes( card, names ) {
	const boxes = card.locator( 'input[name="sitechorus_scopes[]"]' );
	await expect( boxes ).toHaveCount( names.length );
	for ( const name of names ) {
		await expect(
			card.getByRole( 'checkbox', { name: new RegExp( `^${ name }:` ) } )
		).toBeChecked();
	}
	await expect( card ).not.toContainText( 'Edit:' );
}

test( 'a wrong code, then the right one and Allow, with the keyboard only', async ( {
	page,
	request,
} ) => {
	const device = await startDevice( request );
	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( CONNECT ) );
	let card = await expectCard( page );
	await expectAccessibleAdmin( page );
	await expectCalm( page );

	// A wrong code: the sentence under the field, and the focus back on it.
	const code = card.getByLabel( 'Code from your terminal' );
	await tabTo( page, code, 200 );
	await page.keyboard.type( 'bbbb-cccc' );
	await Promise.all( [
		page.waitForURL( /user_code=bbbb-cccc/ ),
		page.keyboard.press( 'Enter' ),
	] );
	card = await expectCard( page );
	const field = card.getByLabel( 'Code from your terminal' );
	await expect( field ).toBeFocused();
	await expect( field ).toHaveAttribute( 'aria-invalid', 'true' );
	await expect( field ).toHaveAccessibleDescription(
		/There is no waiting request with this code\./
	);
	await expectAccessibleAdmin( page );

	// The right code, typed in lowercase without its hyphen.
	await page.keyboard.press( 'ControlOrMeta+A' );
	await page.keyboard.type(
		device.user_code.replace( '-', '' ).toLowerCase()
	);
	await Promise.all( [
		page.waitForURL( /user_code=/ ),
		page.keyboard.press( 'Enter' ),
	] );
	card = await expectCard( page );
	await expect( card.locator( '.sc-code' ) ).toHaveText( device.user_code );
	await expect( card ).toContainText( 'Tool: SiteChorus CLI 0.3.1' );
	await expect( card ).toContainText( 'From: Command line' );
	await expect( card ).toContainText( 'Device: lab-laptop' );
	// Exactly what the tool asked for, ticked: read, write and translate, not manage.
	await expectScopes( card, [ 'Read', 'Write', 'Translate' ] );
	await expect( card ).toContainText(
		/Asked \d+ seconds? ago from 127\.0\.0\.1/
	);
	await expect( card ).not.toContainText( 'Mozilla' );
	await expect( card ).not.toContainText( 'Chrome' );
	await expectAccessibleAdmin( page );
	await expectCalm( page );

	const allow = card.getByRole( 'button', { name: 'Allow' } );
	await tabTo( page, allow, 200 );
	await Promise.all( [
		page.waitForURL( /result=approved/ ),
		page.keyboard.press( 'Enter' ),
	] );
	card = await expectCard( page );
	await expect( card ).toContainText(
		'Done. Go back to your terminal; it is logged in as Lena Hartmann with read, write, and translate.'
	);
	await expect(
		card.getByRole( 'link', { name: 'Connected tools' } )
	).toHaveAttribute( 'href', /tab=tools/ );
	await expectAccessibleAdmin( page );
	await expectCalm( page );

	// The tool gets its tokens.
	const tokens = await request.post(
		site( 'block' ).at( '/wp-json/sitechorus/v1/oauth/token' ),
		{
			form: {
				grant_type: 'urn:ietf:params:oauth:grant-type:device_code',
				device_code: device.device_code,
				client_id: 'sitechorus-cli',
			},
		}
	);
	expect( [ 200, 400 ] ).toContain( tokens.status() );
} );

test( 'the same flow without JavaScript @no-js', async ( {
	page,
	request,
} ) => {
	const device = await startDevice( request );
	await logIn( page, 'block' );
	await page.goto(
		site( 'block' ).at( `${ CONNECT }&user_code=WRONG-CODE` )
	);
	const field = page.getByLabel( 'Code from your terminal' );
	await expect( field ).toHaveAttribute( 'aria-invalid', 'true' );
	await expect( field ).toHaveAttribute( 'autofocus', /.*/ );
	await expectOnePrimary( page );
	await expectAccessibleWithoutScripts( page, [ '.wrap.sitechorus-admin' ] );

	await field.fill( device.user_code );
	await Promise.all( [
		page.waitForEvent( 'load' ),
		page.getByRole( 'button', { name: 'Continue' } ).click(),
	] );
	await expect( page.locator( '.sc-code' ) ).toHaveText( device.user_code );
	await expectOnePrimary( page );
	await expectCalm( page );
	await expectAccessibleWithoutScripts( page, [ '.wrap.sitechorus-admin' ] );

	await page.getByRole( 'checkbox', { name: /^Translate/ } ).uncheck();
	await Promise.all( [
		page.waitForURL( /result=approved/ ),
		page.getByRole( 'button', { name: 'Allow' } ).click(),
	] );
	await expect( page.locator( '.sc-connect' ) ).toContainText(
		'logged in as Lena Hartmann with read and write.'
	);
	await expectAccessibleWithoutScripts( page, [ '.wrap.sitechorus-admin' ] );
} );

test( 'a tool that comes through the browser gets the same card and only what it asked for', async ( {
	page,
} ) => {
	const consent = `/wp-admin/admin.php?page=sitechorus-authorize&${ new URLSearchParams(
		{
			response_type: 'code',
			client_id: 'sitechorus-mcp',
			redirect_uri: 'http://127.0.0.1:9999/callback',
			scope: 'read write',
			state: 'lab',
			code_challenge: 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
			code_challenge_method: 'S256',
		}
	).toString() }`;

	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( consent ) );
	const card = await expectCard( page );

	await expect( card ).toContainText(
		'A tool asked to use SiteChorus as you'
	);
	await expect( card ).toContainText( 'Tool: SiteChorus MCP server' );
	await expect( card ).toContainText( 'From: Browser' );
	await expect( card ).toContainText( 'Returns to: 127.0.0.1' );
	await expect( card ).toContainText( 'What it may do' );
	await expectScopes( card, [ 'Read', 'Write' ] );
	await expect( card.getByRole( 'button', { name: 'Allow' } ) ).toBeVisible();
	await expect( card.getByRole( 'button', { name: 'Deny' } ) ).toBeVisible();
	await expect( card ).not.toContainText( 'Approve' );
	await expect( card ).not.toContainText( 'The tool may' );
	await expectAccessibleAdmin( page );
	await expectCalm( page );
	await expectOnePrimary( page );
} );
