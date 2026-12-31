/**
 * Coming from Polylang (`ux.md` 6.3 and 5.18) on the `browser-polylang` lab:
 * the small bilingual Polylang site with Polylang still active. Activating
 * SiteChorus next to it changes nothing visitors get until the import
 * starts (every German address keeps its status, `<html lang>` and title),
 * and after the import the German addresses answer from SiteChorus the
 * same way. The Overview while SiteChorus waits (the import only),
 * "Preview the import" and the report with the listing choice, "Import"
 * with its confirm dialog, the progress while the queue runs, the result,
 * and the card gone afterwards; axe on every state, screenshots at 390, 768
 * and 1440 px when SITECHORUS_BROWSER_SCREENSHOTS is set, and the same with
 * JavaScript off (`@no-js`): form posts, "Show the original" chosen, and the
 * progress page's Refresh. Each test starts from the seeded lab
 * (`resetPolylangLab()`).
 */
const { test, expect } = require( '@playwright/test' );
const {
	WIDTHS,
	expectAccessibleAdmin,
	expectAccessibleWithoutScripts,
	labWp,
	logIn,
	resetPolylangLab,
	runQueue,
	screenshot,
	screenshotsWanted,
	site,
} = require( './support' );

const SECTIONS = [
	'What you have',
	'What stays the same',
	'What will change',
	'What is not taken over',
	'How to go back',
];

/**
 * The Overview of the lab.
 *
 * @return {string} Its address.
 */
function overview() {
	return site( 'polylang' ).at( '/wp-admin/admin.php?page=sitechorus' );
}

/**
 * Every German page of the lab as Polylang links it: the German home, the
 * published German posts and pages, and the German terms.
 *
 * @return {string[]} Addresses.
 */
function germanAddresses() {
	return JSON.parse(
		labWp( 'polylang', [
			'eval',
			`$m = json_decode( (string) file_get_contents( WP_CONTENT_DIR . '/sitechorus-lab-seed.json' ), true );
			$urls = array( pll_home_url( 'de' ) );
			foreach ( $m['posts'] as $key => $id ) {
				if ( str_ends_with( $key, '_de' ) && 'publish' === get_post_status( (int) $id ) && 'attachment' !== get_post_type( (int) $id ) ) {
					$urls[] = get_permalink( (int) $id );
				}
			}
			foreach ( $m['terms'] as $key => $id ) {
				if ( str_ends_with( $key, '_de' ) ) {
					$urls[] = get_term_link( (int) $id );
				}
			}
			echo wp_json_encode( array_values( array_unique( $urls ) ) );`,
		] )
	);
}

/**
 * What a visitor gets at each address: the status, the redirect target,
 * `<html lang>` and the title. No cookies, no redirects followed.
 *
 * @param {import('@playwright/test').APIRequestContext} request   Requests.
 * @param {string[]}                                     addresses Addresses.
 * @return {Promise<Object<string,Object>>} By address.
 */
async function record( request, addresses ) {
	const answers = {};
	for ( const address of addresses ) {
		const response = await request.get( address, { maxRedirects: 0 } );
		const body = await response.text();
		const lang = body.match( /<html[^>]*\slang="([^"]*)"/i );
		const title = body.match( /<title[^>]*>([\s\S]*?)<\/title>/i );
		answers[ address ] = {
			status: response.status(),
			location: response.headers().location || null,
			lang: lang ? lang[ 1 ] : null,
			title: title ? title[ 1 ].trim() : null,
		};
	}
	return answers;
}

/**
 * The language of a recording, without regions: what a page tells
 * browsers as `de-DE` under Polylang it tells as `de` under SiteChorus.
 *
 * @param {Object<string,Object>} answers Recording.
 * @return {Object<string,Object>} The same with `lang` cut to its language.
 */
function withoutRegions( answers ) {
	return Object.fromEntries(
		Object.entries( answers ).map( ( [ address, answer ] ) => [
			address,
			{
				...answer,
				lang: answer.lang ? answer.lang.split( '-' )[ 0 ] : null,
			},
		] )
	);
}

/**
 * Screenshots of the current state at the three widths.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string}                          name Name of the state.
 */
async function screenshots( page, name ) {
	if ( ! screenshotsWanted() ) {
		return;
	}
	const viewport = page.viewportSize();
	for ( const width of WIDTHS ) {
		await page.setViewportSize( { width, height: 900 } );
		await screenshot( page, `polylang-${ name }-${ width }` );
	}
	if ( viewport ) {
		await page.setViewportSize( viewport );
	}
}

test.describe( 'Coming from Polylang', () => {
	test( 'the card, the preview, the import with its dialog, the progress and the result', async ( {
		page,
	} ) => {
		test.setTimeout( 180_000 );
		resetPolylangLab();
		await logIn( page, 'polylang' );

		await page.goto( overview() );
		// While SiteChorus waits for the import, the Overview is the import only.
		await expect( page.locator( '.wrap' ) ).toContainText(
			'SiteChorus found Polylang. Nothing changes for visitors until you import.'
		);
		const card = page.locator(
			'section[aria-labelledby="sitechorus-polylang-title"]'
		);
		await expect( card ).toContainText(
			'Polylang data found: 3 languages'
		);
		await expect( card ).toContainText(
			'Your site keeps working with Polylang until the import starts.'
		);
		await expect(
			card.getByRole( 'link', { name: 'Preview the import' } )
		).toHaveClass( /button-primary/ );
		await expect( page.locator( '.wrap' ) ).not.toContainText( 'Not now' );
		await expect( page.locator( '.wrap' ) ).not.toContainText(
			'Set up SiteChorus'
		);
		await expect( page.locator( '.wrap' ) ).not.toContainText(
			'Add a language'
		);
		await expectAccessibleAdmin( page );
		await screenshots( page, 'card' );

		await card.getByRole( 'link', { name: 'Preview the import' } ).click();
		await expect(
			page.getByRole( 'heading', {
				level: 1,
				name: 'Import from Polylang',
			} )
		).toBeVisible();
		for ( const section of SECTIONS ) {
			await expect(
				page.getByRole( 'heading', { level: 2, name: section } )
			).toBeVisible();
		}
		await expect( page.locator( '.wrap' ) ).toContainText(
			'German, live at /de/'
		);
		// The listing choice, "Leave it out" chosen for German.
		await expect(
			page.getByRole( 'heading', {
				level: 2,
				name: 'What each language lists',
			} )
		).toBeVisible();
		await expect(
			page.getByRole( 'radio', { name: /^Leave it out/ } ).first()
		).toBeChecked();
		await expect( page.locator( '.wrap' ) ).toContainText(
			'During it, some German pages may not show yet.'
		);
		await expectAccessibleAdmin( page );
		await screenshots( page, 'preview' );

		await page
			.locator( '.wrap.sitechorus-admin' )
			.getByRole( 'button', { name: 'Import', exact: true } )
			.click();
		const dialog = page.locator( 'dialog.sitechorus-dialog[open]' );
		await expect( dialog ).toBeVisible();
		await expect( dialog ).toContainText( 'Polylang will be switched off' );
		await expect( dialog ).toContainText( 'Nothing is deleted' );
		await expect( dialog ).toContainText(
			'German lists show only German pages.'
		);
		await expect( dialog ).toContainText(
			'During it, some German pages may not show yet.'
		);
		await expectAccessibleAdmin( page );
		await screenshots( page, 'confirm' );

		await dialog.getByRole( 'button', { name: 'Import' } ).click();
		await expect(
			page.getByRole( 'heading', {
				level: 1,
				name: 'Import from Polylang',
			} )
		).toBeVisible();
		if (
			await page
				.getByRole( 'heading', { name: 'The import is running' } )
				.count()
		) {
			await expect( page.locator( '.wrap' ) ).toContainText(
				'You can leave this page.'
			);
			await expectAccessibleAdmin( page );
			await screenshots( page, 'progress' );
		}

		runQueue( 'polylang' );
		// The page follows the import by itself and shows the result.
		await expect(
			page.getByRole( 'heading', { name: 'Imported from Polylang' } )
		).toBeVisible( { timeout: 30_000 } );
		await expect(
			page.getByText( 'Verification passed', { exact: false } )
		).toBeVisible();
		for ( const action of [
			'Open your site',
			'See your languages',
			'Check translations',
		] ) {
			await expect(
				page.getByRole( 'link', { name: new RegExp( action ) } )
			).toBeVisible();
		}
		await expectAccessibleAdmin( page );
		await screenshots( page, 'result' );

		await page.goto( overview() );
		await expect(
			page.locator(
				'section[aria-labelledby="sitechorus-polylang-title"]'
			)
		).toHaveCount( 0 );

		// The imported pairs are not checked yet: a column, one row for every language, and one action that marks them all.
		const coverage = page.locator(
			'section[aria-labelledby="sitechorus-coverage-title"]'
		);
		await expect(
			coverage.getByRole( 'columnheader', { name: 'Not checked yet' } )
		).toBeVisible();
		const row = page
			.locator(
				'section[aria-labelledby="sitechorus-attention-title"] li'
			)
			.filter( {
				hasText: /came from Polylang and (is|are) not checked yet\./,
			} );
		await expect( row ).toHaveCount( 1 );
		await expect( row.locator( '.sc-list-title' ) ).toHaveText(
			/^[\d,]+ translations? in German and French came from Polylang and (is|are) not checked yet\.$/
		);
		await expect(
			row.getByRole( 'link', { name: /Check them/ } )
		).toHaveAttribute( 'href', /status=unknown_baseline/ );
		await expectAccessibleAdmin( page );
		await screenshots( page, 'overview-after-import' );

		// One Not checked yet number: the row adds up Coverage's cells, and "Check them" opens the language with the most.
		const number = ( text ) => Number( text.replace( /[^\d]/g, '' ) );
		const sentence = await row.locator( '.sc-list-title' ).textContent();
		const total = number( sentence.match( /^\s*([\d,]+) / )[ 1 ] );
		const cell = ( edition, name ) =>
			coverage
				.locator(
					`a.sc-num[href*="edition=${ edition }&status=unknown_baseline"]`
				)
				.filter( {
					hasText: new RegExp( `Not checked yet, ${ name }$` ),
				} );
		const notCheckedCell = cell( 'de', 'German' );
		const german = number(
			( await notCheckedCell.textContent() ).match( /^\s*([\d,]+)/ )[ 1 ]
		);
		const french = number(
			( await cell( 'fr', 'French' ).textContent() ).match(
				/^\s*([\d,]+)/
			)[ 1 ]
		);
		expect( german + french ).toBe( total );
		await page.goto(
			await row
				.getByRole( 'link', { name: /Check them/ } )
				.getAttribute( 'href' )
		);
		await expect(
			page.locator( '.sc-chips a[aria-current="true"]' )
		).toHaveText(
			new RegExp( `^Not checked yet ${ Math.max( german, french ) }$` )
		);
		await page.goto( overview() );

		await row
			.getByRole( 'link', { name: /Mark all as up to date/ } )
			.click();
		const confirm = page.locator( 'dialog.sitechorus-dialog[open]' );
		await expect( confirm ).toContainText(
			'Use this when they are the translations your visitors see today.'
		);
		await expect( confirm ).toContainText(
			new RegExp( `German: ${ german } translations?` )
		);
		await expectAccessibleAdmin( page );
		await confirm
			.getByRole( 'button', {
				name: new RegExp( `^Mark ${ total } as up to date$` ),
			} )
			.click();
		await expect( page.locator( '.notice-success' ) ).toContainText(
			/Marked \d+ translations? as up to date\./
		);
		await expect(
			page
				.locator(
					'section[aria-labelledby="sitechorus-attention-title"]'
				)
				.filter( { hasText: /came from Polylang/ } )
		).toHaveCount( 0 );
		// Category and tag translations never count, so the column reaches 0 too.
		await expect( notCheckedCell ).toHaveCount( 0 );
	} );

	test( 'the import works without JavaScript @no-js', async ( { page } ) => {
		test.setTimeout( 180_000 );
		resetPolylangLab();
		await logIn( page, 'polylang' );

		await page.goto( overview() );
		await page.getByRole( 'link', { name: 'Preview the import' } ).click();
		for ( const section of SECTIONS ) {
			await expect(
				page.getByRole( 'heading', { level: 2, name: section } )
			).toBeVisible();
		}
		await expectAccessibleWithoutScripts( page, [
			'.wrap.sitechorus-admin',
		] );

		// Without the dialog, "Import" opens the confirm page with the choice.
		await page
			.getByRole( 'group', { name: 'What German lists show' } )
			.getByRole( 'radio', { name: /^Show the original/ } )
			.check();
		await page
			.locator( '.wrap.sitechorus-admin' )
			.getByRole( 'button', { name: 'Import', exact: true } )
			.click();
		await expect( page ).toHaveURL( /step=confirm/ );
		await expect( page ).toHaveURL( /content_policies%5Bde%5D=fallback/ );
		await expect( page.locator( '.wrap' ) ).toContainText(
			'Nothing is deleted'
		);
		await expect( page.locator( '.wrap' ) ).toContainText(
			'German lists show the English page where a German one is missing.'
		);
		await expectAccessibleWithoutScripts( page, [
			'.wrap.sitechorus-admin',
		] );

		await page.getByRole( 'button', { name: 'Import' } ).click();
		await expect( page ).toHaveURL( /view=import-polylang&import=/ );

		runQueue( 'polylang' );
		const refresh = page.getByRole( 'link', { name: 'Refresh' } );
		if ( await refresh.count() ) {
			await refresh.click();
		} else {
			await page.reload();
		}
		await expect(
			page.getByRole( 'heading', { name: 'Imported from Polylang' } )
		).toBeVisible();
		await expect(
			page.getByText( 'Verification passed', { exact: false } )
		).toBeVisible();
		await expectAccessibleWithoutScripts( page, [
			'.wrap.sitechorus-admin',
		] );
		expect(
			labWp( 'polylang', [
				'eval',
				"echo ( new SiteChorus\\Editions\\EditionRegistry() )->get( 'de' )->content_policy;",
			] ).trim()
		).toBe( 'fallback' );
	} );

	test( 'activating next to Polylang changes nothing for visitors until the import', async ( {
		page,
		playwright,
	} ) => {
		test.setTimeout( 240_000 );
		resetPolylangLab();
		labWp( 'polylang', [ 'plugin', 'deactivate', 'sitechorus' ] );

		const addresses = germanAddresses();
		expect( addresses.length ).toBeGreaterThan( 4 );
		// A visitor without cookies, who follows no redirects.
		const visitor = await playwright.request.newContext();
		const before = await record( visitor, addresses );
		for ( const answer of Object.values( before ) ) {
			expect( answer.status ).toBe( 200 );
			expect( answer.lang ).toBe( 'de-DE' );
		}

		labWp( 'polylang', [ 'plugin', 'activate', 'sitechorus' ] );
		expect( await record( visitor, addresses ) ).toEqual( before );

		// The Plugins screen and the Overview offer the import only.
		await logIn( page, 'polylang' );
		await page.goto(
			site( 'polylang' ).at( '/wp-admin/plugins.php?plugin_status=all' )
		);
		const notice = page.locator( '.sitechorus-welcome' );
		await expect( notice ).toContainText(
			'SiteChorus found Polylang. Nothing changes for visitors until you import.'
		);
		await expect(
			notice.getByRole( 'link', { name: 'Preview the import' } )
		).toHaveClass( /button-primary/ );
		await screenshots( page, 'plugins-notice' );
		await page.goto( overview() );
		await expect(
			page.getByRole( 'link', { name: 'Preview the import' } )
		).toBeVisible();
		await expect( page.locator( '.wrap' ) ).not.toContainText(
			'Set up SiteChorus'
		);
		expect( await record( visitor, addresses ) ).toEqual( before );

		// After the import the German addresses answer from SiteChorus as before.
		labWp( 'polylang', [ 'sitechorus', 'import', 'polylang', '--yes' ] );
		const after = await record( visitor, addresses );
		expect( withoutRegions( after ) ).toEqual( withoutRegions( before ) );
		for ( const answer of Object.values( after ) ) {
			expect( answer.lang ).toBe( 'de' );
		}
		await visitor.dispose();
	} );
} );
