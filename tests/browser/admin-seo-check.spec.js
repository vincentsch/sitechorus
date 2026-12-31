/**
 * The Search engines screen and its card on the Overview, on the bilingual
 * block lab with a few problems planted on pages of its own
 * (tools/lab/seo-check-scenario.php; the lab has no SEO plugin):
 *
 * - With the keyboard only, from the Overview's card to a finding's pages:
 *   never checked, checking, and the result in place of the progress
 *   without loading the page again, announced once. With axe on every
 *   state, and nothing red in any of them.
 * - "Check again" keeps the earlier findings below the progress, finds a
 *   new problem, and no longer lists it once it is fixed.
 * - A site with nothing to report says "No problems found." (the plain
 *   lab with a second language just added).
 * - With JavaScript off (`@no-js`, the `chromium-no-js` project): "Check
 *   now", "Refresh" and "Check again".
 *
 * Action Scheduler's work waits until a test runs it with WP-CLI. The
 * planted pages are removed again afterwards.
 */
const path = require( 'path' );
const { test, expect } = require( '@playwright/test' );
const {
	expectAccessibleAdmin,
	expectAccessibleWithoutScripts,
	expectCalm,
	holdRuns,
	labWp,
	logIn,
	resetPlainLab,
	runQueue,
	site,
	tabTo,
} = require( './support' );

test.describe.configure( { timeout: 480_000, mode: 'serial' } );

const OVERVIEW = '/wp-admin/admin.php?page=sitechorus';
const CHECK = `${ OVERVIEW }&view=seo-check`;
const SCENARIO = path.join(
	__dirname,
	'..',
	'..',
	'tools',
	'lab',
	'seo-check-scenario.php'
);

/**
 * A step of the lab scenario on the block lab.
 *
 * @param {string} step `plant`, `remove`, `never` or `halfway`.
 * @return {Object} Its summary.
 */
function scenario( step ) {
	const output = labWp( 'block', [ 'eval-file', SCENARIO, 'none', step ] );
	return JSON.parse( output.slice( output.indexOf( '{' ) ) );
}

/**
 * Turns "Discourage search engines from indexing this site" on or off.
 *
 * @param {boolean} discouraged Whether search engines are asked to stay away.
 */
function discourage( discouraged ) {
	labWp( 'block', [
		'option',
		'update',
		'blog_public',
		discouraged ? '0' : '1',
	] );
}

/**
 * The Overview's card.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {import('@playwright/test').Locator} The card.
 */
function card( page ) {
	return page.locator(
		'section[aria-labelledby="sitechorus-seo-card-title"]'
	);
}

/**
 * The part of the screen the check fills.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {import('@playwright/test').Locator} The part.
 */
function part( page ) {
	return page.locator( '[data-sitechorus-seo-check]' );
}

/**
 * The findings of a group.
 *
 * @param {import('@playwright/test').Page} page  Page.
 * @param {string}                          title The group's heading.
 * @return {import('@playwright/test').Locator} The rows.
 */
function findings( page, title ) {
	return page
		.getByRole( 'list', { name: title, exact: true } )
		.locator( ':scope > li' );
}

test.beforeAll( () => {
	holdRuns( 'block', true );
	expect( scenario( 'plant' ).problems ).toEqual( [] );
} );
test.beforeEach( () => {
	scenario( 'never' );
} );
test.afterAll( () => {
	discourage( false );
	scenario( 'remove' );
	scenario( 'never' );
	holdRuns( 'block', false );
} );

test( 'check from the Overview’s card to a finding’s pages with the keyboard only', async ( {
	page,
} ) => {
	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( OVERVIEW ) );

	await expect( card( page ) ).toContainText( 'Not checked yet.' );
	await expectAccessibleAdmin( page );
	await tabTo(
		page,
		card( page ).getByRole( 'link', { name: 'Open the check' } ),
		300
	);
	await Promise.all( [
		page.waitForURL( /view=seo-check/ ),
		page.keyboard.press( 'Enter' ),
	] );

	// Never checked: one sentence and the screen's one primary button.
	await expect( part( page ) ).toContainText(
		'SiteChorus has not checked this site yet.'
	);
	await expect(
		part( page ).locator( '.button-primary', { hasText: 'Check now' } )
	).toBeVisible();
	await expectAccessibleAdmin( page );
	await expectCalm( page );

	// "Check now" is the first control after the way back.
	await tabTo( page, page.locator( '.sitechorus-admin a.sc-back' ), 200 );
	await page.keyboard.press( 'Tab' );
	await expect(
		part( page ).getByRole( 'button', { name: 'Check now' } )
	).toBeFocused();
	await Promise.all( [
		page.waitForLoadState( 'load' ),
		page.keyboard.press( 'Enter' ),
	] );

	// Checking: its progress, and no button while one check runs.
	const progress = part( page ).locator( '[data-sitechorus-progress]' );
	await expect( progress ).toHaveText( 'Checking your pages…' );
	await expect( part( page ).getByRole( 'button' ) ).toHaveCount( 0 );
	await expect(
		part( page ).getByRole( 'link', { name: 'Refresh' } )
	).toBeHidden();
	await expectAccessibleAdmin( page );
	await expectCalm( page );

	const overview = await page.context().newPage();
	await overview.goto( site( 'block' ).at( OVERVIEW ) );
	await expect( card( overview ) ).toContainText( 'Checking your pages…' );

	// The result takes the place of the progress on the page that is open, and is announced.
	await page.evaluate( () => {
		window.sitechorusSamePage = true;
	} );
	runQueue( 'block' );
	await expect( part( page ) ).toContainText( /Checked today at \d/, {
		timeout: 30_000,
	} );
	expect( await page.evaluate( () => window.sitechorusSamePage ) ).toBe(
		true
	);
	await expect( page.locator( '[data-sitechorus-live]' ) ).toHaveText(
		/^Checked today at .+: \d+ to look at\.$/
	);
	await expect(
		part( page ).getByRole( 'button', { name: 'Check again' } )
	).toBeVisible();
	await expect(
		page.getByRole( 'list', { name: 'Problems', exact: true } )
	).toHaveCount( 0 );

	// Every finding says what to do, and where its fact comes from.
	const titles = findings( page, 'Worth a look' ).filter( {
		hasText: /used by more than one published German page/,
	} );
	await expect( titles ).toHaveCount( 1 );
	await expect( titles.locator( '.sc-seo-step' ) ).toHaveText(
		'Give each page its own title.'
	);
	await expect( titles.locator( '.sc-list-meta' ) ).toContainText( 'German' );
	await expect( titles.locator( '.sc-list-meta' ) ).toContainText(
		'From the titles of your pages'
	);
	await expect( titles.locator( 'code' ).first() ).toHaveText(
		'wp sitechorus seo titles --edition=de'
	);
	await expect(
		findings( page, 'Good to know' ).filter( {
			hasText:
				'French is hidden, so search engines see none of its pages yet.',
		} )
	).toHaveCount( 1 );
	await expectAccessibleAdmin( page );
	await expectCalm( page );

	// The pages of a finding, behind its disclosure.
	const linked = findings( page, 'Worth a look' ).filter( {
		hasText: '1 published page links to',
	} );
	await expect(
		linked.getByRole( 'link', { name: 'Go live French' } )
	).toBeVisible();
	await tabTo( page, linked.locator( 'summary' ), 200 );
	await page.keyboard.press( 'Enter' );
	const linking = linked.getByRole( 'link', { name: 'Samenliste' } );
	await expect( linking ).toBeVisible();
	await expectAccessibleAdmin( page );
	await tabTo( page, linking, 5 );
	await Promise.all( [
		page.waitForURL( /post\.php\?post=\d+&action=edit/ ),
		page.keyboard.press( 'Enter' ),
	] );

	// The card carries the same sentence.
	await overview.reload();
	await expect( card( overview ) ).toContainText(
		/Checked today at .+: \d+ to look at\./
	);
	await expectAccessibleAdmin( overview );
	await overview.close();
} );

test( '“Check again” keeps the earlier findings until the new result is there', async ( {
	page,
} ) => {
	labWp( 'block', [ 'sitechorus', 'seo', 'check', '--again' ] );
	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( CHECK ) );
	await expect(
		page.getByRole( 'list', { name: 'Problems', exact: true } )
	).toHaveCount( 0 );

	discourage( true );
	try {
		const again = part( page ).getByRole( 'button', {
			name: 'Check again',
		} );
		await tabTo( page, again, 200 );
		await Promise.all( [
			page.waitForLoadState( 'load' ),
			page.keyboard.press( 'Enter' ),
		] );
		await expect(
			part( page ).locator( '[data-sitechorus-progress]' )
		).toHaveText( 'Checking your pages…' );
		await expect( part( page ) ).toContainText(
			/These findings are from the check before, today at /
		);
		await expect( findings( page, 'Worth a look' ).first() ).toBeVisible();

		// Its progress arrives on the page that is open.
		scenario( 'halfway' );
		await expect(
			part( page ).locator( '[data-sitechorus-progress]' )
		).toHaveText( /^Checking your pages… \d+ of \d+\.$/, {
			timeout: 30_000,
		} );
		await expectAccessibleAdmin( page );
		await expectCalm( page );

		// Someone reads an earlier finding meanwhile: the focus stays on its link.
		const live = findings( page, 'Good to know' )
			.filter( { hasText: 'French is hidden' } )
			.getByRole( 'link', { name: 'Go live French' } );
		await live.focus();
		runQueue( 'block' );
		await expect(
			findings( page, 'Problems' ).filter( {
				hasText:
					'Search engines are asked not to index this site, so language links are off.',
			} )
		).toHaveCount( 1, { timeout: 30_000 } );
		await expect( live ).toBeFocused();
		await expect( part( page ) ).not.toContainText(
			'These findings are from the check before'
		);
		await expect(
			findings( page, 'Problems' ).getByRole( 'link', {
				name: 'Open the reading settings',
			} )
		).toHaveAttribute( 'href', /options-reading\.php$/ );
		await expect( page.locator( '[data-sitechorus-live]' ) ).toHaveText(
			/^Checked today at .+: 1 problem, \d+ to look at\.$/
		);
		await expectAccessibleAdmin( page );
		await expectCalm( page );
	} finally {
		discourage( false );
	}

	// Fixed and checked again, the problem is gone. What someone opened meanwhile stays open, with the focus in it.
	await Promise.all( [
		page.waitForLoadState( 'load' ),
		part( page ).getByRole( 'button', { name: 'Check again' } ).click(),
	] );
	await expect(
		part( page ).locator( '[data-sitechorus-progress]' )
	).toBeVisible();
	const linked = findings( page, 'Worth a look' ).filter( {
		hasText: '1 published page links to',
	} );
	const linking = linked.getByRole( 'link', { name: 'Samenliste' } );
	await linked.locator( 'summary' ).click();
	await linking.focus();
	runQueue( 'block' );
	await expect( part( page ) ).toContainText( /Checked today at \d/, {
		timeout: 30_000,
	} );
	await expect(
		page.getByRole( 'list', { name: 'Problems', exact: true } )
	).toHaveCount( 0 );
	await expect( linking ).toBeFocused();
} );

test( 'a site with nothing to report says “No problems found.”', async ( {
	page,
} ) => {
	// The plain lab, German, with English just added and hidden.
	resetPlainLab();
	try {
		labWp( 'plain', [ 'plugin', 'activate', 'sitechorus' ] );
		labWp( 'plain', [
			'eval',
			'$b = new SiteChorus\\Content\\Backfill(); while ( array() !== $b->pending() ) { $b->run_batch(); } ( new SiteChorus\\Content\\LinkIndex() )->run_to_end(); do { ( new SiteChorus\\Sync\\WordCounts() )->run_batch(); } while ( ( new SiteChorus\\Sync\\WordCounts() )->remaining() > 0 );',
		] );

		// With one language there is nothing to check for, so no card.
		await logIn( page, 'plain' );
		await page.goto( site( 'plain' ).at( OVERVIEW ) );
		await expect( card( page ) ).toHaveCount( 0 );

		labWp( 'plain', [
			'sitechorus',
			'editions',
			'create',
			'en',
			'--language=en',
			'--locale=en_US',
			'--name=English',
		] );
		labWp( 'plain', [ 'sitechorus', 'seo', 'check', '--again' ] );

		await page.reload();
		await expect( card( page ) ).toContainText(
			/No problems found\. Checked today at \d/
		);
		await page.goto( site( 'plain' ).at( CHECK ) );
		await expect( part( page ) ).toContainText(
			/No problems found\. Checked today at \d/
		);
		await expect(
			part( page ).getByRole( 'button', { name: 'Check again' } )
		).toBeVisible();
		await expect( findings( page, 'Good to know' ) ).toHaveCount( 1 );
		await expect( findings( page, 'Good to know' ) ).toContainText(
			'English is hidden, so search engines see none of its pages yet.'
		);
		await expectAccessibleAdmin( page );
		await expectCalm( page );
	} finally {
		// The other tests start the plain lab where a person starts.
		resetPlainLab();
	}
} );

test( 'check, refresh and check again without JavaScript @no-js', async ( {
	page,
} ) => {
	const wrap = [ '.wrap.sitechorus-admin' ];
	const refresh = part( page ).getByRole( 'link', { name: 'Refresh' } );

	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( CHECK ) );
	await expectAccessibleWithoutScripts( page, wrap );

	await Promise.all( [
		page.waitForLoadState( 'load' ),
		part( page ).getByRole( 'button', { name: 'Check now' } ).click(),
	] );
	await expect( part( page ) ).toContainText( 'Checking your pages…' );
	await expect( refresh ).toBeVisible();
	await expectAccessibleWithoutScripts( page, wrap );

	runQueue( 'block' );
	await refresh.click();
	await expect( part( page ) ).toContainText( /Checked today at \d/ );
	const linked = findings( page, 'Worth a look' ).filter( {
		hasText: '1 published page links to',
	} );
	await linked.locator( 'summary' ).click();
	await expect(
		linked.getByRole( 'link', { name: 'Samenliste' } )
	).toBeVisible();
	await expectAccessibleWithoutScripts( page, wrap );

	await Promise.all( [
		page.waitForLoadState( 'load' ),
		part( page ).getByRole( 'button', { name: 'Check again' } ).click(),
	] );
	await expect( part( page ) ).toContainText( 'Checking your pages…' );
	await expect( part( page ) ).toContainText(
		/These findings are from the check before, today at /
	);
	await expect( findings( page, 'Worth a look' ).first() ).toBeVisible();
	await expectAccessibleWithoutScripts( page, wrap );

	runQueue( 'block' );
	await refresh.click();
	await expect( part( page ) ).toContainText( /Checked today at \d/ );
	await expect( part( page ) ).not.toContainText(
		'These findings are from the check before'
	);
} );
