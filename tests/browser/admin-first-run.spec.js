/**
 * The admin's first run on the plain lab (`ux.md` 6.1), from activating the
 * plugin to a live second language: the welcome notice, adding English from
 * the Overview with the add dialog, translating everything missing with
 * the Translate dialog and WordPress AI (the lab's fake AI client), adding the
 * switcher to the header, opening /en/ while it is hidden, and going live.
 * Once with the keyboard only, once with clicks and axe on every state.
 * A third walk copies every item by hand instead: the checklist names the
 * drafts and never calls them translated or done, and the go-live
 * confirmation warns in amber that visitors would find nothing.
 * Each run starts from a freshly reset lab.
 */
const { test, expect } = require( '@playwright/test' );
const {
	expectAccessible,
	expectAccessibleAdmin,
	logIn,
	resetPlainLab,
	holdRuns,
	runQueue,
	site,
	tabTo,
} = require( './support' );

test.describe.configure( { timeout: 480_000 } );

/**
 * The Overview's step list.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {import('@playwright/test').Locator} The steps.
 */
function steps( page ) {
	return page.locator( 'ol.sc-steps' );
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

test( 'first run with the keyboard only', async ( { page } ) => {
	resetPlainLab();
	await logIn( page, 'plain' );

	// Activate on the Plugins screen and follow the welcome notice.
	await page.goto( site( 'plain' ).at( '/wp-admin/plugins.php' ) );
	await tabTo( page, page.locator( '#activate-sitechorus' ), 200 );
	await enterAndWait( page, /plugins\.php\?(.*&)?activate=true/ );
	const welcome = page.locator( '.sitechorus-welcome' );
	await expect( welcome ).toContainText(
		'SiteChorus is ready. Add a language, translate your content and go live. Visitors see nothing until you say so.'
	);
	await tabTo(
		page,
		welcome.getByRole( 'link', { name: 'Get started' } ),
		200
	);
	await enterAndWait( page, /page=sitechorus(&|$)/ );

	await expect( page.locator( 'h1' ) ).toHaveText( 'SiteChorus' );
	await expect( page.locator( '.sc-sub' ) ).toHaveText(
		'0 of 4 steps done.'
	);
	await expect( page.locator( '.sc-facts' ) ).toContainText(
		'German is the main language.'
	);

	// The current step's button is within three Tab stops of the title.
	const add = steps( page ).getByRole( 'link', { name: 'Add a language' } );
	await page.locator( 'h1' ).evaluate( ( title ) => {
		title.tabIndex = -1;
		title.focus();
	} );
	await tabTo( page, add, 3 );
	await page.keyboard.press( 'Enter' );
	const dialog = page.locator( 'dialog.sitechorus-dialog[open]' );
	await expect( dialog ).toBeVisible();
	const search = dialog.getByLabel( 'Search languages' );
	await expect( search ).toBeFocused();

	// Escape closes the dialog and gives the focus back.
	await page.keyboard.press( 'Escape' );
	await expect( dialog ).toHaveCount( 0 );
	await expect( add ).toBeFocused();
	await page.keyboard.press( 'Enter' );
	await expect( search ).toBeFocused();

	await page.keyboard.type( 'eng' );
	const english = dialog.locator( 'input[name="language"][value="en"]' );
	await page.keyboard.press( 'Tab' );
	await expect( english ).toBeFocused();
	await page.keyboard.press( 'Space' );
	await expect( english ).toBeChecked();
	await expect( dialog.locator( '[data-sitechorus-summary]' ) ).toContainText(
		/English will be at .*\/en\/, hidden until you go live\./
	);
	const submit = dialog.getByRole( 'button', { name: 'Add English' } );
	await tabTo( page, submit, 20 );
	await enterAndWait( page, /notice=added/ );
	await expect( page.locator( '.notice-success' ) ).toContainText(
		'Added English. It stays hidden until you make it live.'
	);
	await expect( page.locator( '.sc-sub' ) ).toHaveText(
		'1 of 4 steps done.'
	);

	// Step 2: the Translate dialog with everything missing in English, and
	// WordPress AI (the lab's fake AI client) preselected. The background
	// counting is done first; the run then waits until the test works it.
	runQueue( 'plain' );
	holdRuns( 'plain', true );
	await tabTo(
		page,
		steps( page ).getByRole( 'link', { name: 'Translate' } )
	);
	await page.keyboard.press( 'Enter' );
	const translate = page.locator(
		'.components-modal__frame.sitechorus-translate'
	);
	await expect( translate ).toContainText( 'Everything missing in English' );
	const start = translate.getByRole( 'button', {
		name: /^Translate \d+ items?$/,
	} );
	await expect( start ).toBeEnabled( { timeout: 20_000 } );
	await expect(
		translate.locator( 'input[value="wordpress-ai"]' )
	).toBeChecked();
	await tabTo( page, start, 30 );
	await page.keyboard.press( 'Enter' );
	const background = translate.getByRole( 'button', {
		name: 'Run in the background',
	} );
	await expect( background ).toBeEnabled( { timeout: 60_000 } );
	await tabTo( page, background, 30 );
	await page.keyboard.press( 'Enter' );
	await expect(
		page.locator( '.notice-info.sitechorus-notice' )
	).toContainText( 'Follow it under Jobs' );
	// Terms run before posts, and a run waits a moment between its stages.
	await expect( async () => {
		runQueue( 'plain' );
		await page.reload();
		await expect( page.locator( '.sc-sub' ) ).toHaveText(
			'2 of 4 steps done.',
			{ timeout: 2_000 }
		);
	} ).toPass( { timeout: 120_000 } );

	// Step 3: the switcher goes into the header.
	await tabTo(
		page,
		steps( page ).getByRole( 'button', { name: 'Add to the header' } )
	);
	await enterAndWait( page, /notice=placed_header/ );
	await expect( page.locator( '.notice-success' ) ).toContainText(
		'Added the switcher to your header.'
	);
	await expect( page.locator( '.sc-sub' ) ).toHaveText(
		'3 of 4 steps done.'
	);

	// Step 4: open /en/ while it is hidden, then go live.
	const preview = steps( page ).getByRole( 'link', { name: /Open \/en\// } );
	await tabTo( page, preview );
	const [ hidden ] = await Promise.all( [
		page.context().waitForEvent( 'page' ),
		page.keyboard.press( 'Enter' ),
	] );
	await hidden.waitForLoadState();
	await expect( hidden.locator( 'html' ) ).toHaveAttribute( 'lang', /^en/ );
	await expect(
		hidden.locator( '.sitechorus-switcher' ).first()
	).toBeAttached();
	await hidden.close();

	const live = steps( page ).getByRole( 'link', { name: 'Go live' } );
	await tabTo( page, live );
	await page.keyboard.press( 'Enter' );
	await expect( dialog ).toContainText( 'Make English live?' );
	await expect( dialog ).toContainText( 'English becomes visible at' );
	await tabTo( page, dialog.getByRole( 'button', { name: 'Go live' } ), 20 );
	await enterAndWait( page, /notice=launched/ );
	await expect( page.locator( '.notice-success' ) ).toContainText(
		'English is live. Visitors can see it now.'
	);
	await expect( page.locator( '.sc-intro' ) ).toHaveText(
		'How far your site is translated, and what needs you.'
	);
	await expect( steps( page ) ).toHaveCount( 0 );
	// The header with the switcher is a site part, not one more item.
	await expect(
		page.locator( 'section[aria-labelledby="sitechorus-translate-title"]' )
	).toContainText( 'Everything has a version in every language.' );
} );

test( 'first run with axe on every state', async ( { page } ) => {
	resetPlainLab();
	await logIn( page, 'plain' );

	await page.goto( site( 'plain' ).at( '/wp-admin/plugins.php' ) );
	await Promise.all( [
		page.waitForURL( /plugins\.php\?(.*&)?activate=true/ ),
		page.locator( '#activate-sitechorus' ).click(),
	] );
	await expectAccessible( page, '.sitechorus-welcome' );
	await Promise.all( [
		page.waitForURL( /page=sitechorus(&|$)/ ),
		page
			.locator( '.sitechorus-welcome' )
			.getByRole( 'link', { name: 'Get started' } )
			.click(),
	] );
	await expectAccessibleAdmin( page );

	await steps( page ).getByRole( 'link', { name: 'Add a language' } ).click();
	const dialog = page.locator( 'dialog.sitechorus-dialog[open]' );
	await expect( dialog ).toBeVisible();
	await expectAccessibleAdmin( page );
	await dialog.getByLabel( 'Search languages' ).fill( 'Deutsch' );
	const first = dialog.locator( '.sc-langlist label:not([hidden])' ).first();
	await expect( first ).toContainText( 'Deutsch' );
	await expect( first ).toContainText( 'Already added' );
	// It can be added again only for a region, which a country finds too.
	const add = dialog.locator( '[data-sitechorus-add-button]' );
	const region = dialog.getByLabel( 'Which region?' );
	await first.getByRole( 'radio' ).check();
	await expect( region ).toBeVisible();
	await expect( add ).toBeDisabled();
	await expectAccessibleAdmin( page );
	await region.selectOption( 'de-CH' );
	await expect( add ).toHaveText( 'Add German (Switzerland)' );
	await region.selectOption( '' );
	await expect( add ).toBeDisabled();
	await dialog.getByLabel( 'Search languages' ).fill( 'Austria' );
	await expect(
		dialog.locator( '.sc-langlist label:not([hidden])' )
	).toHaveCount( 1 );
	await expect( first ).toContainText( 'Deutsch' );
	await dialog.getByLabel( 'Search languages' ).fill( 'eng' );
	await dialog.locator( 'input[name="language"][value="en"]' ).check();
	await dialog.locator( 'summary', { hasText: 'Change address' } ).click();
	await expectAccessibleAdmin( page );
	await Promise.all( [
		page.waitForURL( /notice=added/ ),
		dialog.getByRole( 'button', { name: 'Add English' } ).click(),
	] );
	await expectAccessibleAdmin( page );

	runQueue( 'plain' );
	holdRuns( 'plain', true );
	await steps( page ).getByRole( 'link', { name: 'Translate' } ).click();
	const translate = page.locator(
		'.components-modal__frame.sitechorus-translate'
	);
	const start = translate.getByRole( 'button', {
		name: /^Translate \d+ items?$/,
	} );
	await expect( start ).toBeEnabled( { timeout: 20_000 } );
	await expectAccessibleAdmin( page );
	await start.click();
	await expect(
		translate.locator( '[data-sitechorus-progress]' )
	).toBeVisible();
	await expectAccessibleAdmin( page );
	runQueue( 'plain' );
	await expect(
		translate.locator( '.sc-translate-lines li' ).first()
	).toContainText( /^Done: .+ · Open/, { timeout: 20_000 } );
	await expectAccessibleAdmin( page );
	await translate
		.locator( '.sc-dialog-foot' )
		.getByRole( 'button', { name: 'Close' } )
		.click();
	await page.reload();
	await expect( page.locator( '.sc-sub' ) ).toHaveText(
		'2 of 4 steps done.'
	);
	await expectAccessibleAdmin( page );

	await Promise.all( [
		page.waitForURL( /notice=placed_header/ ),
		steps( page )
			.getByRole( 'button', { name: 'Add to the header' } )
			.click(),
	] );
	await expectAccessibleAdmin( page );

	await steps( page ).getByRole( 'link', { name: 'Go live' } ).click();
	await expect( dialog ).toContainText( 'Make English live?' );
	await expectAccessibleAdmin( page );
	await Promise.all( [
		page.waitForURL( /notice=launched/ ),
		dialog.getByRole( 'button', { name: 'Go live' } ).click(),
	] );
	await expectAccessibleAdmin( page );

	// The Languages screen in its states.
	await page.goto(
		site( 'plain' ).at( '/wp-admin/admin.php?page=sitechorus-languages' )
	);
	await expectAccessibleAdmin( page );
	await page.getByRole( 'link', { name: 'Edit English' } ).click();
	await expect( page.locator( 'h1' ) ).toHaveText( 'English' );
	await page
		.locator( 'summary', { hasText: 'Remove this language' } )
		.click();
	await expectAccessibleAdmin( page );
	await page.goto(
		site( 'plain' ).at( '/wp-admin/admin.php?page=sitechorus-languages' )
	);
	await page.getByRole( 'link', { name: 'Hide English' } ).click();
	await expect( dialog ).toContainText( 'Hide English?' );
	await expectAccessibleAdmin( page );
} );

test( 'first run by hand never calls drafts translated', async ( { page } ) => {
	resetPlainLab();
	await logIn( page, 'plain' );

	await page.goto( site( 'plain' ).at( '/wp-admin/plugins.php' ) );
	await Promise.all( [
		page.waitForURL( /plugins\.php\?(.*&)?activate=true/ ),
		page.locator( '#activate-sitechorus' ).click(),
	] );
	// The background counting first, so the step names every item.
	runQueue( 'plain' );
	await page.goto(
		site( 'plain' ).at( '/wp-admin/admin.php?page=sitechorus' )
	);
	await steps( page ).getByRole( 'link', { name: 'Add a language' } ).click();
	const dialog = page.locator( 'dialog.sitechorus-dialog[open]' );
	await dialog.getByLabel( 'Search languages' ).fill( 'eng' );
	await dialog.locator( 'input[name="language"][value="en"]' ).check();
	await Promise.all( [
		page.waitForURL( /notice=added/ ),
		dialog.getByRole( 'button', { name: 'Add English' } ).click(),
	] );

	// The number of items as the step names it, not the seed's.
	const step = steps( page ).locator( 'li' ).nth( 1 );
	const offer = await step.locator( '.sc-step-text' ).innerText();
	const counted = /: ([\d.,\s]+) items?,/.exec( offer );
	expect( counted, offer ).not.toBeNull();
	const items = Number( counted[ 1 ].replace( /\D/g, '' ) );
	expect( items ).toBeGreaterThan( 1 );

	// Copy every item by hand: pages and posts become drafts that still
	// hold the original text.
	holdRuns( 'plain', true );
	await steps( page ).getByRole( 'link', { name: 'Translate' } ).click();
	const translate = page.locator(
		'.components-modal__frame.sitechorus-translate'
	);
	await expect( translate ).toContainText( 'Everything missing in English' );
	await translate.locator( 'input[value="manual"]' ).check();
	const copy = translate.getByRole( 'button', {
		name: `Copy ${ items } items`,
	} );
	await expect( copy ).toBeEnabled( { timeout: 20_000 } );
	await copy.click();
	await expect(
		translate.locator( '[data-sitechorus-progress]' )
	).toBeVisible();
	const close = translate
		.locator( '.sc-dialog-foot' )
		.getByRole( 'button', { name: 'Close' } );
	// Terms run before posts, and a run waits a moment between its stages.
	await expect( async () => {
		runQueue( 'plain' );
		await expect( close ).toBeVisible( { timeout: 2_000 } );
	} ).toPass( { timeout: 120_000 } );
	await close.click();

	// The checklist names the drafts and keeps step 2 open. Copied
	// categories and tags count as translated (a term is never a draft);
	// the pages and posts are drafts and never counted as translated.
	await expect( async () => {
		runQueue( 'plain' );
		await page.reload();
		await expect( step.locator( '.sc-step-text' ) ).toHaveText(
			/^(\d+ cop(y is|ies are) waiting for your translation\. None is published yet\.|\d+ of \d+ items (is|are) translated into English\. \d+ (is still a draft|are still drafts)\.)$/,
			{ timeout: 2_000 }
		);
	} ).toPass( { timeout: 120_000 } );
	await expect( page.locator( '.sc-sub' ) ).toHaveText(
		'1 of 4 steps done.'
	);
	await expect( step ).not.toContainText( '(done)' );
	// Only the copied categories and tags count as translated: every copied
	// page and post is counted as a draft, never as translated.
	const sentence = await step.locator( '.sc-step-text' ).innerText();
	const counts =
		/^(\d+) of (\d+) items? (?:is|are) translated into English\. (\d+) (?:is|are) still drafts?\.$/.exec(
			sentence
		);
	if ( counts ) {
		expect( Number( counts[ 1 ] ) + Number( counts[ 3 ] ), sentence ).toBe(
			Number( counts[ 2 ] )
		);
	}
	await expect(
		step.getByRole( 'link', { name: 'Open the drafts' } )
	).toHaveAttribute( 'href', /edition=en&status=draft/ );
	await expectAccessibleAdmin( page );

	// Go live: what visitors will see, and the amber warning; going live
	// stays possible.
	await page.goto(
		site( 'plain' ).at( '/wp-admin/admin.php?page=sitechorus-languages' )
	);
	await page.getByRole( 'link', { name: 'Go live with English' } ).click();
	await expect( dialog ).toContainText( 'Make English live?' );
	await expect( dialog ).toContainText(
		/Visitors will see 0 of \d+ pages and posts in English\. \d+ are still drafts\./
	);
	// Every category and tag was copied, so none lacks an English version.
	await expect( dialog ).not.toContainText( 'no English version yet' );
	await expect( dialog.locator( '.sc-callout--warn' ) ).toHaveText(
		'Visitors would find nothing in English: no page or post is published there yet. Publish at least one translation first, or go live anyway.'
	);
	await expect(
		dialog.getByRole( 'button', { name: 'Go live' } )
	).toBeEnabled();
	await expectAccessibleAdmin( page );
} );
