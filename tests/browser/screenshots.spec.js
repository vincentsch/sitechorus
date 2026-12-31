/**
 * Screenshots for review at 390, 768 and 1440 px, only when
 * SITECHORUS_BROWSER_SCREENSHOTS names a directory: the switcher page with
 * the dropdown open (German and Arabic), the classic menu item in the list
 * and the dropdown layout (submenu open), the suggestion bar (English and
 * Arabic suggested on German pages), and coming from Polylang: the Plugins
 * screen's notice right after activating SiteChorus next to Polylang, the
 * Overview while SiteChorus waits for the import, the import preview with
 * the listing choice, the import running and the import finished.
 */
const fs = require( 'fs' );
const path = require( 'path' );
const { test, expect } = require( '@playwright/test' );
const {
	WIDTHS,
	labWp,
	logIn,
	preferLanguages,
	resetPolylangLab,
	restoreMenuItems,
	runQueue,
	screenshot,
	screenshotsWanted,
	setMenuLayout,
	site,
} = require( './support' );

test.skip(
	! screenshotsWanted(),
	'Set SITECHORUS_BROWSER_SCREENSHOTS to a directory to take screenshots.'
);

/**
 * Opens Twenty Twenty-One's mobile menu when the width shows it.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function openMobileMenu( page ) {
	const button = page.locator( '#primary-mobile-menu' );
	if ( await button.isVisible() ) {
		await button.click();
		await expect( button ).toHaveAttribute( 'aria-expanded', 'true' );
	}
}

for ( const width of WIDTHS ) {
	test.describe( `Screenshots at ${ width } px`, () => {
		test.use( { viewport: { width, height: 900 } } );

		test( 'standalone switcher, dropdown open', async ( { page } ) => {
			const { seed, at } = site( 'block' );
			for ( const [ id, name ] of [
				[ 'de', 'standalone' ],
				[ 'ar', 'standalone-rtl' ],
			] ) {
				// A browser in the page's language: no suggestion bar on top.
				await preferLanguages( page, [ id ] );
				await page.goto( at( seed.switcher[ id ] ) );
				const dropdown = page.locator(
					'main details.sitechorus-switcher--dropdown'
				);
				await dropdown.locator( 'summary' ).click();
				await expect( dropdown ).toHaveAttribute( 'open', '' );
				await page
					.locator( 'main nav.sitechorus-switcher--list' )
					.scrollIntoViewIfNeeded();
				await screenshot( page, `${ name }-${ width }` );
			}
		} );

		test( 'classic menu item, list and dropdown', async ( { page } ) => {
			const { seed, at } = site( 'classic' );
			await preferLanguages( page, [ 'de' ] );
			await page.goto( at( seed.switcher.de ) );
			await openMobileMenu( page );
			await screenshot( page, `menu-list-${ width }` );

			const before = setMenuLayout( 'dropdown' );
			try {
				await page.reload();
				await openMobileMenu( page );
				const toggle = page.locator(
					'#site-navigation li.lang-item.menu-item-has-children > button.sub-menu-toggle'
				);
				// The mobile menu shows submenus open, without the toggle.
				// Twenty Twenty-One opens its submenus on hover, so a click
				// closes them again; the keyboard opens it as visitors would.
				if ( await toggle.isVisible() ) {
					await toggle.focus();
					await page.keyboard.press( 'Enter' );
					await expect( toggle ).toHaveAttribute(
						'aria-expanded',
						'true'
					);
				}
				await screenshot( page, `menu-dropdown-${ width }` );
			} finally {
				restoreMenuItems( before );
			}
		} );

		test( 'suggestion bar', async ( { page } ) => {
			const { seed, at } = site( 'block' );
			await page.emulateMedia( { reducedMotion: 'reduce' } );
			await preferLanguages( page, [ 'en' ] );
			await page.goto( at( seed.tomatoes.de ) );
			await expect(
				page.locator( '.sitechorus-suggest__go' )
			).toBeVisible();
			await screenshot( page, `suggestion-${ width }` );

			await preferLanguages( page, [ 'ar' ] );
			await page.goto( at( seed.switcher.de ) );
			await expect(
				page.locator( '.sitechorus-suggest__go' )
			).toBeVisible();
			await screenshot( page, `suggestion-rtl-${ width }` );
		} );
	} );
}

/**
 * A lab mu-plugin that keeps the Polylang lab's import waiting for
 * runQueue(): no WP-Cron and no queue runner in web requests.
 */
const HOLD_IMPORT = path.join(
	process.env.SITECHORUS_LAB_DIR ||
		path.join( __dirname, '..', '..', '.lab' ),
	'sites',
	process.env.SITECHORUS_BROWSER_POLYLANG_LAB || 'browser-polylang',
	'wordpress/wp-content/mu-plugins/sitechorus-lab-hold-import.php'
);

/**
 * The current state at every width, without loading the page again.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string}                          name Name of the state.
 */
async function atEveryWidth( page, name ) {
	for ( const width of WIDTHS ) {
		await page.setViewportSize( { width, height: 900 } );
		await screenshot( page, `${ name }-${ width }` );
	}
}

test( 'coming from Polylang: notice, waiting Overview, preview with the listing choice, running and finished', async ( {
	page,
} ) => {
	test.setTimeout( 240_000 );
	resetPolylangLab();
	// Activated next to an active Polylang, as a site owner does.
	labWp( 'polylang', [ 'plugin', 'deactivate', 'sitechorus' ] );
	labWp( 'polylang', [ 'plugin', 'activate', 'sitechorus' ] );
	// The import waits for runQueue() below: no WP-Cron, no queue runner in web requests.
	fs.mkdirSync( path.dirname( HOLD_IMPORT ), { recursive: true } );
	fs.writeFileSync(
		HOLD_IMPORT,
		"<?php\n// Lab only: the screenshot test runs the import's queue itself.\nif ( ! defined( 'DISABLE_WP_CRON' ) ) {\n\tdefine( 'DISABLE_WP_CRON', true );\n}\nadd_filter( 'action_scheduler_allow_async_request_runner', '__return_false' );\n"
	);
	await logIn( page, 'polylang' );
	const { at } = site( 'polylang' );

	await page.goto( at( '/wp-admin/plugins.php?plugin_status=all' ) );
	await expect( page.locator( '.sitechorus-welcome' ) ).toContainText(
		'SiteChorus found Polylang.'
	);
	await atEveryWidth( page, 'polylang-plugins-notice' );

	await page.goto( at( '/wp-admin/admin.php?page=sitechorus' ) );
	await expect( page.locator( '.wrap' ) ).toContainText(
		'Nothing changes for visitors until you import.'
	);
	await atEveryWidth( page, 'polylang-waiting-overview' );

	await page.goto(
		at( '/wp-admin/admin.php?page=sitechorus&view=import-polylang' )
	);
	await expect(
		page.getByRole( 'heading', { name: 'What each language lists' } )
	).toBeVisible();
	await atEveryWidth( page, 'polylang-preview-choice' );

	await page
		.locator( '.wrap.sitechorus-admin' )
		.getByRole( 'button', { name: 'Import', exact: true } )
		.click();
	await page
		.locator( 'dialog.sitechorus-dialog[open]' )
		.getByRole( 'button', { name: 'Import' } )
		.click();
	await expect(
		page.getByRole( 'heading', { name: 'The import is running' } )
	).toBeVisible();
	await atEveryWidth( page, 'polylang-running' );

	fs.rmSync( HOLD_IMPORT, { force: true } );
	runQueue( 'polylang' );
	await expect(
		page.getByRole( 'heading', { name: 'Imported from Polylang' } )
	).toBeVisible( { timeout: 30_000 } );
	await atEveryWidth( page, 'polylang-finished' );
} );

test.afterAll( () => {
	fs.rmSync( HOLD_IMPORT, { force: true } );
} );
