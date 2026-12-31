/**
 * Market details and market pages in the admin, on the plain lab (German,
 * the main language): a site without market details shows nothing about
 * markets but the closed "Add a region or market" on a language's page;
 * German (Austria)'s Market group is filled and saved with the keyboard only
 * (a country, the country's usual currency and two extra details, the
 * second added with "Add a detail"); "Show the original as a market page"
 * is chosen with the keyboard and its link leads to Settings → Content's
 * "Market pages" card, whose kinds of pages and archives save with the
 * keyboard; and
 * without JavaScript the Market group is a form that posts and comes back
 * with its notice or its refusal (its table always ends with an empty row,
 * a row is removed with its checkbox, and "Remove market details" clears
 * them). Axe and the layout check on every state (without JavaScript, axe
 * on a copy of the page that may run it, as the other tests without
 * JavaScript do). With German (Austria) live and German (Switzerland)
 * hidden, both showing German pages as market pages: Translations in German
 * (Austria) has the "Market page" chip and filter, names the rows left out
 * of it "Not in this market" with the reason, whose link leads to the
 * "Market pages" card or to the page that has the address, for categories
 * too, and leaves a page out and shows it again through the confirm page;
 * the block editor's panel reads "Market page" with "View" and "Leave out
 * of German (Austria)", its row turns and back with the keyboard, and it
 * names the reason with its link; the go-live dialog of German
 * (Switzerland) counts its market pages and the pages and posts that stay
 * at their German address. Once German has a hotline and German
 * (Switzerland) no currency of its own, the Overview's "Your site" card says
 * once that German (Switzerland) uses German's euro while Switzerland
 * usually uses the Swiss franc, and nothing of German (Austria), which
 * borrows as markets are meant to; "Edit German (Switzerland)" leads to its
 * Market group with the keyboard, which says what it borrows, under
 * Currency and under Extra details; a paragraph bound to `partner_tag` and
 * one bound to `hotline` show German's details in a German page and
 * Austria's partner tag, with German's hotline, in an Austrian page.
 * Settings → General, "Translation notes", fills in Austria, German
 * (Austria)'s market country, as where its readers live, and its lines,
 * opened with the keyboard, name the market's metric units. With
 * SITECHORUS_BROWSER_SCREENSHOTS, the Market group open and filled, the
 * "Market pages" card, Translations in German (Austria), the editor panel's
 * market rows and the go-live dialog of German (Switzerland) are shot at
 * 390, 768 and 1440 px for both administrators, each state checked with axe
 * first (`languages-edit-market-*`, `settings-content-market-pages-*`,
 * `translations-market-*` filtered by "Market page",
 * `translations-market-left-*` by "Left untranslated" with its reasons,
 * `translations-market-terms-*` its categories, `editor-panel-market-*`,
 * `editor-panel-market-reason-*` a page whose address another one has,
 * `languages-launch-market-*`, `overview-market-gaps-*` the "Your site"
 * card with the gaps, `editor-market-binding-*` the bound blocks of the
 * Austrian page, `settings-notes-market-*` German (Austria)'s group of "How
 * to translate" with its lines open).
 */
const { test, expect } = require( '@playwright/test' );
const AxeBuilder = require( '@axe-core/playwright' ).default;
const {
	WIDTHS,
	expectAccessible,
	expectAccessibleAdmin,
	expectAccessibleWithoutScripts,
	labWp,
	logIn,
	quietBlockEditor,
	resetPlainLab,
	screenshot,
	screenshotsWanted,
	site,
	tabTo,
} = require( './support' );
const {
	austria,
	enterAndWait,
	leftOutForAxe,
	marketSite,
	postId,
	setUp,
	sharedAddress,
	showEditorPanel,
} = require( './market-site' );

test.describe.configure( { timeout: 480_000 } );

const OVERVIEW = '/wp-admin/admin.php?page=sitechorus';
const LANGUAGES = '/wp-admin/admin.php?page=sitechorus-languages';
const WCAG = [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa' ];
const AUSTRIA = `${ LANGUAGES }&view=edit&edition=de-at`;
const CONTENT = '/wp-admin/admin.php?page=sitechorus-settings&tab=content';
const GENERAL = '/wp-admin/admin.php?page=sitechorus-settings&tab=general';
const TRANSLATIONS = '/wp-admin/admin.php?page=sitechorus-translations';

// The plain lab as seeded for the next spec.
test.afterAll( () => resetPlainLab() );

/**
 * A language as stored, through WP-CLI.
 *
 * @param {string} id Language ID.
 * @return {Object} The language.
 */
function stored( id ) {
	return JSON.parse(
		labWp( 'plain', [ 'sitechorus', 'editions', 'list' ] )
	).editions.find( ( edition ) => edition.id === id );
}

/**
 * The lines of the visible text of SiteChorus's screen that mention markets.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {Promise<string[]>} Lines.
 */
async function marketLines( page ) {
	return ( await page.locator( '.wrap.sitechorus-admin' ).innerText() )
		.split( '\n' )
		.map( ( line ) => line.trim() )
		.filter( ( line ) => /market/i.test( line ) );
}

/**
 * Chooses the kinds of pages and archives shown as market pages.
 *
 * @param {string[]} types      Post types.
 * @param {string[]} taxonomies Taxonomies.
 */
function choose( types, taxonomies ) {
	const list = ( names ) =>
		`array( ${ names.map( ( name ) => `"${ name }"` ).join( ', ' ) } )`;
	labWp( 'plain', [
		'eval',
		`( new SiteChorus\\Settings\\SettingsService() )->update( SiteChorus\\Security\\Actor::command_line(), array( "market_page_post_types" => ${ list(
			types
		) }, "market_page_taxonomies" => ${ list( taxonomies ) } ) );`,
	] );
}

/**
 * Gives a language market details through WP-CLI.
 *
 * @param {string} id       Language ID.
 * @param {string} country  Country.
 * @param {string} currency Currency.
 * @param {Object} data     Extra details.
 */
function giveMarket( id, country, currency, data ) {
	labWp( 'plain', [
		'sitechorus',
		'editions',
		'update',
		id,
		`--market=${ JSON.stringify( {
			country,
			currency,
			units: 'metric',
			data,
		} ) }`,
	] );
}

/**
 * Scrolls an element to the top of the viewport, below the admin bar.
 *
 * @param {import('@playwright/test').Locator} locator The element.
 */
async function toTop( locator ) {
	await locator.evaluate( ( element ) => {
		element.scrollIntoView( { block: 'start' } );
		element.ownerDocument.defaultView.scrollBy( 0, -64 );
	} );
}

test( 'a site without market details shows nothing of markets but the closed "Add a region or market"', async ( {
	page,
} ) => {
	setUp( [ 'en', '--language=en', '--locale=en_US', '--name=English' ] );
	await logIn( page, 'plain' );

	for ( const id of [ 'en', 'de' ] ) {
		await page.goto(
			site( 'plain' ).at( `${ LANGUAGES }&view=edit&edition=${ id }` )
		);
		const region = page.locator( '#sitechorus-language-region' );
		await expect( region.locator( 'summary' ) ).toHaveText(
			'Add a region or market'
		);
		await expect( region ).not.toHaveAttribute( 'open', /.*/ );
		await expect(
			page.locator( '#sitechorus-market-country' )
		).toBeHidden();
		await expect(
			page.locator( 'input[name="content_policy"][value="market_pages"]' )
		).toHaveCount( 0 );
		await expect(
			page.locator( 'button[name="market_remove"]' )
		).toHaveCount( 0 );
		expect( await marketLines( page ) ).toEqual( [
			'Add a region or market',
		] );
		await expectAccessibleAdmin( page );
	}
	// The main language never falls back.
	await expect( page.locator( '#sitechorus-fallback-edition' ) ).toHaveCount(
		0
	);

	await page.goto( site( 'plain' ).at( CONTENT ) );
	await expect(
		page.getByRole( 'region', { name: 'What gets translated' } )
	).toBeVisible();
	await expect(
		page.locator( '#sitechorus-market-pages-title' )
	).toHaveCount( 0 );
	expect( await marketLines( page ) ).toEqual( [] );
	await expectAccessibleAdmin( page );
} );

test( 'the Market group is filled and saved with the keyboard only, with axe', async ( {
	page,
} ) => {
	setUp( austria() );
	await logIn( page, 'plain' );
	await page.goto( site( 'plain' ).at( AUSTRIA ) );

	// Opens by itself: the language's tag has a region. Nothing is chosen.
	const region = page.locator( '#sitechorus-language-region' );
	await expect( region ).toHaveAttribute( 'open', '' );
	const country = page.locator( '#sitechorus-market-country' );
	await expect( country ).toHaveValue( '' );
	await expect( country ).toHaveAccessibleDescription(
		'Choosing a country adds market details.'
	);
	await expect( country.locator( 'option' ).nth( 1 ) ).toHaveText(
		/ \(the language's region\)$/
	);
	await expect( page.locator( '#sitechorus-market-currency' ) ).toHaveValue(
		'usual'
	);
	await expect(
		page.locator( 'input[name="content_policy"][value="market_pages"]' )
	).toHaveCount( 0 );
	await expectAccessibleAdmin( page );

	// The language's region, right after "None".
	await tabTo( page, country, 400 );
	await page.keyboard.press( 'ArrowDown' );
	await expect( country ).toHaveValue( 'AT' );

	// The empty row takes the first detail; "Add a detail" adds the second.
	const rows = page.locator(
		'#sitechorus-market-data-rows tr[data-sitechorus-market-detail]'
	);
	await expect( rows ).toHaveCount( 1 );
	await tabTo( page, page.getByLabel( 'Name of a new detail' ), 10 );
	await page.keyboard.type( 'partner_tag' );
	await page.keyboard.press( 'Tab' );
	await expect( page.getByLabel( 'Value of a new detail' ) ).toBeFocused();
	await page.keyboard.type( 'at-21' );
	const add = page.getByRole( 'button', { name: 'Add a detail' } );
	await tabTo( page, add, 5 );
	await page.keyboard.press( 'Enter' );
	await expect( rows ).toHaveCount( 2 );
	await expect( rows.nth( 1 ).locator( 'input' ).first() ).toBeFocused();
	await page.keyboard.type( 'hotline' );
	await page.keyboard.press( 'Tab' );
	await page.keyboard.type( '+43 1 234 56 78' );
	await expectAccessibleAdmin( page );

	// Enter in a field saves the page.
	await enterAndWait( page, /notice=saved/ );
	await expect( page.locator( '.notice-success' ) ).toContainText(
		'Saved German (Austria).'
	);
	const market = stored( 'de-at' ).market;
	expect( market ).toEqual( {
		country: 'AT',
		currency: 'EUR',
		units: 'metric',
		data: { partner_tag: 'at-21', hotline: '+43 1 234 56 78' },
	} );

	await page.goto( site( 'plain' ).at( AUSTRIA ) );
	await expect( region ).toHaveAttribute( 'open', '' );
	await expect( country ).toHaveValue( 'AT' );
	await expect( page.locator( '#sitechorus-market-currency' ) ).toHaveValue(
		'EUR'
	);
	await expect( page.getByLabel( 'Name of detail 1' ) ).toHaveValue(
		'partner_tag'
	);
	await expect( page.getByLabel( 'Value of detail 2' ) ).toHaveValue(
		'+43 1 234 56 78'
	);
	await expect( rows ).toHaveCount( 3 );
	await expect(
		page.getByRole( 'button', { name: 'Remove market details' } )
	).toBeVisible();
	await expect(
		page.locator( 'input[name="content_policy"][value="market_pages"]' )
	).toHaveCount( 1 );
	for ( const width of WIDTHS ) {
		await page.setViewportSize( { width, height: 900 } );
		await expectAccessibleAdmin( page );
	}
	await page.setViewportSize( { width: 1440, height: 900 } );

	if ( screenshotsWanted() ) {
		for ( const who of [ 'default', 'dark' ] ) {
			await page.context().clearCookies();
			await logIn( page, 'plain', who );
			for ( const width of WIDTHS ) {
				await page.setViewportSize( { width, height: 900 } );
				await page.goto( site( 'plain' ).at( AUSTRIA ) );
				await expectAccessibleAdmin( page, leftOutForAxe( who ) );
				await toTop( page.locator( '#sitechorus-region-title' ) );
				await screenshot(
					page,
					`languages-edit-market-${ who }-${ width }`
				);
			}
		}
		await page.setViewportSize( { width: 1440, height: 900 } );
	}
} );

test( 'market pages are chosen on the language’s page and their kinds in Settings → Content, with the keyboard only', async ( {
	page,
} ) => {
	setUp(
		austria(
			'--market={"country":"AT","currency":"EUR","units":"metric","data":{"partner_tag":"at-21"}}'
		)
	);
	await logIn( page, 'plain' );
	await page.goto( site( 'plain' ).at( CONTENT ) );

	const card = page.getByRole( 'region', {
		name: 'Market pages',
		exact: true,
	} );
	await expect( card ).toContainText(
		'A market language such as German (Austria) shows these kinds of pages at its own address with its own details, until it has its own version. Other pages and posts stay at their German address.'
	);
	const pages = card.getByLabel( 'Pages', { exact: true } );
	await expect( pages ).not.toBeChecked();
	await expect(
		card.getByLabel( 'Posts', { exact: true } )
	).not.toBeChecked();
	const archives = card.getByRole( 'group', { name: 'Archives of' } );
	await expect( archives ).toHaveAccessibleDescription(
		'An archive is shown in German (Austria) only while something in it is shown there.'
	);
	const categories = archives.getByLabel( 'Categories', { exact: true } );
	await expect( categories ).not.toBeChecked();
	await expect(
		archives.getByLabel( 'Tags', { exact: true } )
	).not.toBeChecked();
	await expect( card ).toContainText(
		'No language shows market pages yet. Choose "Show the original as a market page" on the page of German (Austria).'
	);
	await expectAccessibleAdmin( page );

	// To the language's page, where the choice is made.
	await tabTo(
		page,
		card.getByRole( 'link', { name: 'Open German (Austria)' } ),
		400
	);
	await enterAndWait( page, /view=edit&edition=de-at/ );
	const hide = page.locator( 'input[name="content_policy"][value="hide"]' );
	const marketPages = page.locator(
		'input[name="content_policy"][value="market_pages"]'
	);
	await expect( hide ).toBeChecked();
	await tabTo( page, hide, 400 );
	await page.keyboard.press( 'ArrowDown' );
	await page.keyboard.press( 'ArrowDown' );
	await expect( marketPages ).toBeChecked();
	const choice = page.locator( 'label', { has: marketPages } );
	await expect( choice ).toContainText(
		'German (Austria) shows the chosen kinds of German pages at its own address, with its own details, where it has no version of its own. Other pages and posts stay at their German address.'
	);
	await expectAccessibleAdmin( page );
	// The change brings up the "Unsaved changes" bar, the last part of the page, with the page's Save.
	await tabTo(
		page,
		page.locator( '[data-sitechorus-unsaved] button' ),
		400
	);
	await enterAndWait( page, /notice=saved/ );
	await expect( page.locator( '.notice-success' ) ).toContainText(
		'Saved German (Austria).'
	);
	expect( stored( 'de-at' ).content_policy ).toBe( 'market_pages' );

	// Its link leads to the card, which now lists the language.
	await page.goto( site( 'plain' ).at( AUSTRIA ) );
	await tabTo(
		page,
		page.getByRole( 'link', { name: 'Choose them in Settings → Content' } ),
		400
	);
	await enterAndWait( page, /tab=content/ );
	await expect( card ).toContainText( 'Languages that show market pages' );
	await expect( card.locator( 'li' ) ).toHaveText(
		/^German \(Austria\) at \S+\/at\/$/
	);

	await tabTo( page, pages, 400 );
	await page.keyboard.press( 'Space' );
	await expect( pages ).toBeChecked();
	await tabTo( page, categories, 20 );
	await page.keyboard.press( 'Space' );
	await expect( categories ).toBeChecked();
	await tabTo(
		page,
		page
			.locator( 'form.sc-settings-form' )
			.getByRole( 'button', { name: 'Save', exact: true } ),
		400
	);
	await enterAndWait( page, /notice=saved/ );
	await expect( page.locator( '.notice-success' ) ).toContainText( 'Saved.' );
	const settings = JSON.parse(
		labWp( 'plain', [ 'sitechorus', 'settings', 'get' ] )
	);
	expect( settings.market_page_post_types ).toEqual( [ 'page' ] );
	expect( settings.market_page_taxonomies ).toEqual( [ 'category' ] );
	await expect( pages ).toBeChecked();
	await expect( categories ).toBeChecked();
	for ( const width of WIDTHS ) {
		await page.setViewportSize( { width, height: 900 } );
		await expectAccessibleAdmin( page );
	}
	await page.setViewportSize( { width: 1440, height: 900 } );

	if ( screenshotsWanted() ) {
		for ( const who of [ 'default', 'dark' ] ) {
			await page.context().clearCookies();
			await logIn( page, 'plain', who );
			for ( const width of WIDTHS ) {
				await page.setViewportSize( { width, height: 900 } );
				await page.goto( site( 'plain' ).at( CONTENT ) );
				await expectAccessibleAdmin( page, leftOutForAxe( who ) );
				await toTop( page.locator( '#sitechorus-market-pages-title' ) );
				await screenshot(
					page,
					`settings-content-market-pages-${ who }-${ width }`
				);
			}
		}
		await page.setViewportSize( { width: 1440, height: 900 } );
	}
} );

test.describe( 'A language that shows market pages', () => {
	test( 'Translations in German (Austria) names market pages and pages left out, and leaves a page out and shows it again, with axe', async ( {
		page,
	} ) => {
		const ids = marketSite();
		await logIn( page, 'plain' );
		const list = site( 'plain' ).at( `${ TRANSLATIONS }&edition=de-at` );
		await page.goto( list );

		const chips = page.locator( 'nav.sc-chips' );
		await expect(
			chips.getByRole( 'link', { name: 'Market page 1', exact: true } )
		).toBeVisible();
		const about = page.locator(
			`tr[data-sitechorus-row="post:${ ids.about }"]`
		);
		// The rows show every language; the German (Austria) cell is the one checked here.
		const inAustria = ( row ) =>
			row.locator( '[data-sitechorus-chip="de-at"] .sc-chip' );
		const shown = inAustria( about );
		await expect( shown ).toHaveClass( /sc-chip--info/ );
		await expect( shown ).toContainText( 'Market page' );
		await expect( shown ).toHaveAttribute( 'href', /\/at\/[^/]+\/$/ );
		await expect(
			about.getByRole( 'link', {
				name: 'Leave out of German (Austria)',
			} )
		).toBeVisible();
		const contact = page.locator(
			`tr[data-sitechorus-row="post:${ ids.contact }"]`
		);
		await expect( inAustria( contact ) ).toHaveClass( /sc-chip--dashed/ );
		await expect( inAustria( contact ) ).toContainText(
			'Not in this market'
		);
		await expect(
			contact.getByRole( 'link', { name: 'Show in German (Austria)' } )
		).toBeVisible();
		// Posts are not shown as market pages: not in this market, and translated to get a version.
		const plum = page.locator( 'tr[data-sitechorus-row]', {
			hasText: 'Plum cake for a rainy Sunday',
		} );
		await expect( inAustria( plum ) ).toHaveClass( /sc-chip--dashed/ );
		await expect( inAustria( plum ) ).toContainText( 'Not in this market' );
		await expect(
			plum.getByRole( 'link', { name: /^Show in / } )
		).toHaveCount( 0 );
		// Why, under the chip.
		const reason = ( row ) =>
			row.locator( '[data-sitechorus-chip="de-at"] .sc-reason' );
		await expect( reason( about ) ).toHaveCount( 0 );
		await expect( reason( contact ) ).toHaveText(
			'Left out of German (Austria).'
		);
		await expect( reason( plum ) ).toHaveText(
			'Posts are not chosen for market pages.'
		);
		await expect(
			page.locator( 'select[name="bulk"] option[value="market_out"]' )
		).toHaveText( 'Leave out of German (Austria)' );
		for ( const width of WIDTHS ) {
			await page.setViewportSize( { width, height: 900 } );
			await expectAccessibleAdmin( page );
		}
		await page.setViewportSize( { width: 1440, height: 900 } );

		// The filter lists only market pages.
		await chips
			.getByRole( 'link', { name: 'Market page 1', exact: true } )
			.click();
		await expect( page ).toHaveURL( /status=market_page/ );
		await expect( page.locator( 'tr[data-sitechorus-row]' ) ).toHaveCount(
			1
		);
		await expect( about ).toBeVisible();

		// Leave it out through the confirm page, then show it again.
		await page.goto(
			site( 'plain' ).at(
				`${ TRANSLATIONS }&view=market&objects=post:${ ids.about }&shown=0&edition=de-at`
			)
		);
		await expect(
			page.getByRole( 'heading', {
				name: 'Leave 1 item out of German (Austria)?',
			} )
		).toBeVisible();
		await expect( page.locator( '.sc-dialog-body' ) ).toContainText(
			'German (Austria) stops showing them. Their addresses in German (Austria) lead to their German address.'
		);
		await expectAccessibleAdmin( page );
		await Promise.all( [
			page.waitForURL( /notice=market_left/ ),
			page.getByRole( 'button', { name: 'Leave 1 out' } ).click(),
		] );
		await expect( page.locator( '.notice-success' ) ).toContainText(
			'Left 1 item out of German (Austria). It stays at its German address.'
		);
		expect(
			JSON.parse(
				labWp( 'plain', [
					'sitechorus',
					'market-pages',
					'list',
					'--edition=de-at',
				] )
			).items.map( ( item ) => Number( item.id ) )
		).not.toContain( ids.about );

		await page.goto( list );
		await expect( inAustria( about ) ).toHaveClass( /sc-chip--dashed/ );
		await expect( inAustria( about ) ).toContainText(
			'Not in this market'
		);
		await page.goto(
			site( 'plain' ).at(
				`${ TRANSLATIONS }&view=market&objects=post:${ ids.about }&shown=1&edition=de-at`
			)
		);
		await expect( page.locator( '.sc-dialog-body' ) ).toContainText(
			'German (Austria) shows them at its own address as market pages, until it has a version of its own.'
		);
		await Promise.all( [
			page.waitForURL( /notice=market_shown/ ),
			page.getByRole( 'button', { name: 'Show 1' } ).click(),
		] );
		await expect( page.locator( '.notice-success' ) ).toContainText(
			'German (Austria) shows 1 item again.'
		);

		// A reason's link leads to what settles it: the card that chooses the kinds of pages, or the page that has the address.
		const shared = sharedAddress();
		await page.goto( `${ list }&status=left_untranslated` );
		const hours = page.locator(
			`tr[data-sitechorus-row="post:${ shared.german }"]`
		);
		await expect( inAustria( hours ) ).toContainText(
			'Not in this market'
		);
		await expect( reason( hours ) ).toHaveText(
			'"Opening hours in Vienna" has this address in German (Austria).'
		);
		await expectAccessibleAdmin( page );
		await tabTo(
			page,
			hours.getByRole( 'link', {
				name: /^Open "Opening hours in Vienna"/,
			} ),
			400
		);
		await enterAndWait(
			page,
			new RegExp( `post=${ shared.austrian }&action=edit` )
		);
		await page.goto( `${ list }&status=left_untranslated` );
		await tabTo(
			page,
			plum.getByRole( 'link', { name: /^Choose market pages/ } ),
			400
		);
		await enterAndWait(
			page,
			/tab=content#sitechorus-market-pages-title$/
		);
		await expect(
			page.locator( '#sitechorus-market-pages-title' )
		).toBeInViewport();

		// The same for categories: not chosen, then chosen with nothing in them, then shown with the posts in them.
		const categories = `${ list }&type=term:category`;
		const category = ( name ) =>
			page.locator( 'tr[data-sitechorus-row^="term:"]', {
				hasText: name,
			} );
		await page.goto( categories );
		await expect( reason( category( 'Garden' ) ) ).toHaveText(
			'Categories are not chosen for market pages.'
		);
		await expect(
			category( 'Garden' ).getByRole( 'link', {
				name: /^Choose market pages/,
			} )
		).toBeVisible();
		choose( [ 'page' ], [ 'category' ] );
		await page.goto( categories );
		await expect( inAustria( category( 'Garden' ) ) ).toContainText(
			'Not in this market'
		);
		await expect( reason( category( 'Garden' ) ) ).toHaveText(
			'Nothing in it is shown in German (Austria).'
		);
		await expectAccessibleAdmin( page );
		choose( [ 'page', 'post' ], [ 'category' ] );
		await page.goto( categories );
		await expect( inAustria( category( 'Garden' ) ) ).toHaveClass(
			/sc-chip--info/
		);
		await expect( inAustria( category( 'Garden' ) ) ).toContainText(
			'Market page'
		);
		await expect( inAustria( category( 'Garden' ) ) ).toHaveAttribute(
			'href',
			/\/at\/category\/garden\/$/
		);
		await expect( reason( category( 'Garden' ) ) ).toHaveCount( 0 );
		// No single archive is left out.
		await expect(
			category( 'Garden' ).getByRole( 'link', { name: /^Leave out of / } )
		).toHaveCount( 0 );
		await expectAccessibleAdmin( page );

		if ( screenshotsWanted() ) {
			// Every reason: left out, not chosen, an address another page has, and nothing in it.
			choose( [ 'page' ], [ 'category' ] );
			for ( const who of [ 'default', 'dark' ] ) {
				await page.context().clearCookies();
				await logIn( page, 'plain', who );
				for ( const width of WIDTHS ) {
					await page.setViewportSize( { width, height: 900 } );
					// Its market pages, the rows left out of it, and its categories.
					for ( const [ name, filter ] of [
						[ 'translations-market', 'status=market_page' ],
						[
							'translations-market-left',
							'status=left_untranslated',
						],
						[ 'translations-market-terms', 'type=term:category' ],
					] ) {
						await page.goto( `${ list }&${ filter }` );
						await expectAccessibleAdmin(
							page,
							leftOutForAxe( who )
						);
						await screenshot(
							page,
							`${ name }-${ who }-${ width }`
						);
					}
				}
			}
			await page.setViewportSize( { width: 1440, height: 900 } );
		}
	} );

	test( 'the editor panel reads Market page with View, and Leave out of and Show in turn the row with the keyboard, with axe', async ( {
		page,
	} ) => {
		const ids = marketSite();
		const shared = sharedAddress();
		quietBlockEditor( 'plain' );
		await logIn( page, 'plain' );
		const open = async ( id ) => {
			await page.goto(
				site( 'plain' ).at(
					`/wp-admin/post.php?post=${ id }&action=edit`
				)
			);
			await expect(
				page.locator( 'iframe[name="editor-canvas"]' )
			).toBeVisible( { timeout: 30_000 } );
			return showEditorPanel( page );
		};
		// The other administrator would find the page locked.
		const unlock = ( id ) =>
			labWp( 'plain', [
				'eval',
				`delete_post_meta( ${ Number( id ) }, '_edit_lock' );`,
			] );
		const panel = await open( ids.about );

		const austrian = panel.locator(
			'.sitechorus-editor-panel__row[data-edition="de-at"]'
		);
		const reason = austrian.locator( '.sitechorus-editor-panel__reason' );
		await expect( reason ).toHaveCount( 0 );
		await expect( austrian.locator( '.sc-chip--info' ) ).toHaveText(
			'Market page'
		);
		await expect(
			austrian.getByRole( 'link', { name: 'View in German (Austria)' } )
		).toHaveAttribute( 'href', /\/at\/[^/]+\/$/ );
		const leave = austrian.getByRole( 'button', {
			name: 'Leave out of German (Austria)',
		} );
		await expect( leave ).toBeVisible();
		// Hidden: still a market page, and who translates can check it there before it goes live.
		const swiss = panel.locator(
			'.sitechorus-editor-panel__row[data-edition="de-ch"]'
		);
		await expect( swiss.locator( '.sc-chip--info' ) ).toHaveText(
			'Market page'
		);
		const hidden = swiss.getByRole( 'link', {
			name: 'View in German (Switzerland)',
		} );
		await expect( hidden ).toHaveAttribute( 'href', /\/ch\/[^/]+\/$/ );
		const checked = await page.request.get(
			await hidden.getAttribute( 'href' )
		);
		expect( checked.status() ).toBe( 200 );
		await expectAccessible( page, '.sitechorus-editor-panel' );

		await leave.focus();
		await page.keyboard.press( 'Enter' );
		const again = austrian.getByRole( 'button', {
			name: 'Show in German (Austria)',
		} );
		await expect( again ).toBeFocused();
		await expect( austrian.locator( '.sc-chip--dashed' ) ).toHaveText(
			'Not in this market'
		);
		await expect( reason ).toHaveText( 'Left out of German (Austria).' );
		await expectAccessible( page, '.sitechorus-editor-panel' );
		await page.keyboard.press( 'Enter' );
		await expect(
			austrian.getByRole( 'link', { name: 'View in German (Austria)' } )
		).toBeFocused();
		await expect( austrian.locator( '.sc-chip--info' ) ).toHaveText(
			'Market page'
		);
		await expect( reason ).toHaveCount( 0 );

		// A kind of page that is not chosen can be translated, or chosen in the settings.
		await open( postId( 'post', 'Plum cake for a rainy Sunday' ) );
		await expect( austrian.locator( '.sc-chip--dashed' ) ).toHaveText(
			'Not in this market'
		);
		await expect( reason ).toHaveText(
			'Posts are not chosen for market pages.'
		);
		await expect(
			austrian.getByRole( 'button', { name: /^Translate/ } )
		).toBeVisible();
		await expectAccessible( page, '.sitechorus-editor-panel' );
		const choice = austrian.getByRole( 'link', {
			name: /^Choose market pages/,
		} );
		await choice.focus();
		await enterAndWait(
			page,
			/tab=content#sitechorus-market-pages-title$/
		);

		// A page whose address another one has there leads to that one.
		await open( shared.german );
		await expect( reason ).toHaveText(
			'"Opening hours in Vienna" has this address in German (Austria).'
		);
		await expectAccessible( page, '.sitechorus-editor-panel' );
		const holder = austrian.getByRole( 'link', {
			name: 'Open "Opening hours in Vienna"',
		} );
		await holder.focus();
		await enterAndWait(
			page,
			new RegExp( `post=${ shared.austrian }&action=edit` )
		);

		if ( screenshotsWanted() ) {
			for ( const who of [ 'default', 'dark' ] ) {
				await page.context().clearCookies();
				await logIn( page, 'plain', who );
				for ( const width of WIDTHS ) {
					await page.setViewportSize( { width, height: 900 } );
					for ( const [ name, id ] of [
						[ 'editor-panel-market', ids.about ],
						[ 'editor-panel-market-reason', shared.german ],
					] ) {
						unlock( id );
						await open( id );
						await expectAccessible(
							page,
							'.sitechorus-editor-panel',
							leftOutForAxe( who )
						);
						await screenshot(
							page,
							`${ name }-${ who }-${ width }`
						);
					}
				}
			}
			await page.setViewportSize( { width: 1440, height: 900 } );
		}
	} );

	test( 'the Overview names a market currency its country does not usually use once, and its link leads to the Market group, which says what the language borrows, with the keyboard, with axe', async ( {
		page,
	} ) => {
		marketSite();
		// German (Austria) takes German's euro and hotline along its chain, as markets are meant to; German (Switzerland), without a currency of its own, takes the euro too, which Switzerland does not usually use.
		giveMarket( 'de', 'DE', 'EUR', { hotline: '+49 30 1234' } );
		giveMarket( 'de-ch', 'CH', null, {} );
		await logIn( page, 'plain' );
		const overview = site( 'plain' ).at( OVERVIEW );
		await page.goto( overview );

		const card = page.locator(
			'section[aria-labelledby="sitechorus-site-title"]'
		);
		const gaps = card.locator( 'li', { hasText: 'usually uses' } );
		// The country and its usual currency are named in the language of the sentence: English in this lab, whose
		// administrator's language is German while SiteChorus has no German translation there.
		const gap = card.locator( 'li', {
			hasText:
				"German (Switzerland) uses German's currency, Euro, but Switzerland usually uses Swiss Franc.",
		} );
		await expect( gap ).toHaveCount( 1 );
		await expect( gaps ).toHaveCount( 1 );
		await expect(
			card.locator( 'li', { hasText: 'hotline' } )
		).toHaveCount( 0 );
		for ( const width of WIDTHS ) {
			await page.setViewportSize( { width, height: 900 } );
			await expectAccessibleAdmin( page );
		}
		await page.setViewportSize( { width: 1440, height: 900 } );
		// The Coverage table with its two market columns fits its card, without scrolling sideways.
		expect(
			await page
				.locator(
					'section[aria-labelledby="sitechorus-coverage-title"] .sc-table-wrap'
				)
				.evaluate( ( wrap ) => wrap.scrollWidth - wrap.clientWidth )
		).toBeLessThanOrEqual( 1 );

		await tabTo(
			page,
			gap.getByRole( 'link', {
				name: 'Edit German (Switzerland)',
			} ),
			200
		);
		await enterAndWait(
			page,
			/view=edit&edition=de-ch#sitechorus-market-title$/
		);
		await expect(
			page.locator( '#sitechorus-market-title' )
		).toBeInViewport();

		// The Market group says what it borrows, where each is edited.
		const group = page.locator( 'fieldset.sc-market' );
		await expect(
			group.getByText( "Uses German's currency, Euro.", { exact: true } )
		).toBeVisible();
		await expect( group.locator( '.sc-market-borrowed' ) ).toHaveText( [
			"Uses German's hotline.",
		] );
		await expectAccessibleAdmin( page );

		// Search engines names the same gap after a check, with the same way to the Market group.
		labWp( 'plain', [ 'sitechorus', 'seo', 'check', '--again' ] );
		const seo = site( 'plain' ).at( `${ OVERVIEW }&view=seo-check` );
		await page.goto( seo );
		const finding = page.locator( '.sitechorus-admin li', {
			has: page.locator( '.sc-list-title', {
				hasText:
					/^German \(Switzerland\) uses German's currency, Euro, but Switzerland usually uses Swiss Franc\.$/,
			} ),
		} );
		await expect( finding ).toHaveCount( 1 );
		await expect(
			finding.getByRole( 'link', { name: /Edit German \(Switzerland\)/ } )
		).toBeVisible();
		await expectAccessibleAdmin( page );

		if ( screenshotsWanted() ) {
			const edit = site( 'plain' ).at(
				`${ LANGUAGES }&view=edit&edition=de-ch`
			);
			for ( const who of [ 'default', 'dark' ] ) {
				await page.context().clearCookies();
				await logIn( page, 'plain', who );
				for ( const width of WIDTHS ) {
					await page.setViewportSize( { width, height: 900 } );
					await page.goto( overview );
					await toTop( card );
					await expectAccessibleAdmin( page, leftOutForAxe( who ) );
					await screenshot(
						page,
						`overview-market-gaps-${ who }-${ width }`
					);
					await page.goto( seo );
					await toTop( finding );
					await expectAccessibleAdmin( page, leftOutForAxe( who ) );
					await screenshot(
						page,
						`seo-check-market-gaps-${ who }-${ width }`
					);
					// The Market group with what German (Switzerland) borrows.
					await page.goto( edit );
					await toTop( page.locator( 'fieldset.sc-market' ) );
					await expectAccessibleAdmin( page, leftOutForAxe( who ) );
					await screenshot(
						page,
						`languages-edit-market-borrowed-${ who }-${ width }`
					);
				}
			}
			await page.setViewportSize( { width: 1440, height: 900 } );
		}

		// A currency of its own, the one Switzerland usually uses, settles it.
		giveMarket( 'de-ch', 'CH', 'CHF', {} );
		await page.goto( overview );
		await expect( gaps ).toHaveCount( 0 );
	} );

	test( 'blocks bound to market details show the details of the page’s language in the editor, by keyboard and with axe', async ( {
		page,
	} ) => {
		marketSite();
		giveMarket( 'de', 'DE', 'EUR', {
			partner_tag: 'mahlgrad-de-21',
			hotline: '+49 30 1234',
		} );
		giveMarket( 'de-at', 'AT', 'EUR', { partner_tag: 'mahlgrad-at-21' } );
		const bound = ( key ) =>
			`<!-- wp:paragraph {"className":"market-${ key }","metadata":{"bindings":{"content":{"source":"sitechorus/market","args":{"key":"${ key }"}}}}} --><p class="market-${ key }">Ask us</p><!-- /wp:paragraph -->`;
		// A paragraph without a binding: what WordPress's own markup of a paragraph in the canvas gives axe.
		const ORDINARY =
			'<!-- wp:paragraph {"className":"market-plain"} --><p class="market-plain">Ask us anything.</p><!-- /wp:paragraph -->';
		const pageWith = ( title ) =>
			Number(
				labWp( 'plain', [
					'post',
					'create',
					'--post_type=page',
					`--post_title=${ title }`,
					`--post_content=${ bound( 'partner_tag' ) }${ bound(
						'hotline'
					) }${ ORDINARY }`,
					'--post_status=publish',
					'--porcelain',
				] )
			);
		const german = pageWith( 'Partner programme' );
		const austrian = pageWith( 'Partner programme in Austria' );
		labWp( 'plain', [
			'sitechorus',
			'set-language',
			'post',
			String( austrian ),
			'--edition=de-at',
		] );
		quietBlockEditor( 'plain' );
		await logIn( page, 'plain' );
		const canvas = page.frameLocator( 'iframe[name="editor-canvas"]' );
		const open = async ( id ) => {
			await page.goto(
				site( 'plain' ).at(
					`/wp-admin/post.php?post=${ id }&action=edit`
				)
			);
			await expect(
				page.locator( 'iframe[name="editor-canvas"]' )
			).toBeVisible( { timeout: 30_000 } );
		};
		const violations = async ( selector ) =>
			(
				await new AxeBuilder( { page } )
					.include( [ 'iframe[name="editor-canvas"]', selector ] )
					.withTags( WCAG )
					.analyze()
			).violations
				.map( ( violation ) => violation.id )
				.sort();
		// The bindings add nothing axe finds to what WordPress gives every paragraph in the canvas.
		const axe = async () => {
			const ordinary = await violations( '.market-plain' );
			for ( const key of [ 'partner_tag', 'hotline' ] ) {
				expect(
					await violations( `.market-${ key }` ),
					`axe on the paragraph bound to ${ key }`
				).toEqual( ordinary );
			}
		};

		for ( const [ id, tag ] of [
			[ german, 'mahlgrad-de-21' ],
			[ austrian, 'mahlgrad-at-21' ],
		] ) {
			await open( id );
			const partner = canvas.locator( 'p.market-partner_tag' );
			await expect( partner ).toHaveText( tag, { timeout: 30_000 } );
			// German (Austria) has no hotline: its page shows German's, as its visitors get it.
			await expect( canvas.locator( 'p.market-hotline' ) ).toHaveText(
				'+49 30 1234'
			);
			// Reached with the keyboard, a bound block still shows the detail, not the page's own text.
			await partner.focus();
			await expect( partner ).toBeFocused();
			await expect( partner ).toHaveText( tag );
			await axe();
		}

		if ( screenshotsWanted() ) {
			for ( const who of [ 'default', 'dark' ] ) {
				await page.context().clearCookies();
				await logIn( page, 'plain', who );
				for ( const width of WIDTHS ) {
					await page.setViewportSize( { width, height: 900 } );
					labWp( 'plain', [
						'eval',
						`delete_post_meta( ${ austrian }, '_edit_lock' );`,
					] );
					await open( austrian );
					await expect(
						canvas.locator( 'p.market-partner_tag' )
					).toHaveText( 'mahlgrad-at-21', { timeout: 30_000 } );
					await screenshot(
						page,
						`editor-market-binding-${ who }-${ width }`
					);
				}
			}
			await page.setViewportSize( { width: 1440, height: 900 } );
		}
	} );

	test( 'Translation notes fill in the market’s country as where German (Austria)’s readers live and names its units, by keyboard and with axe', async ( {
		page,
	} ) => {
		marketSite();
		await logIn( page, 'plain' );
		const general = site( 'plain' ).at( GENERAL );
		await page.goto( general );

		const austrian = page.locator( '#sitechorus-notes-de-at' );
		await expect( austrian ).toBeVisible();
		// Nothing is saved for it: the place is its market's country.
		await expect(
			austrian.getByLabel( 'Mainly in one country or region' )
		).toBeChecked();
		await expect(
			austrian.getByLabel( 'Country or region', { exact: true } )
		).toHaveValue( 'Austria' );

		const lines = austrian.locator( 'details', {
			hasText: 'What SiteChorus asks the translator',
		} );
		await expect( lines ).not.toHaveAttribute( 'open', /.*/ );
		await tabTo( page, lines.locator( 'summary' ), 400 );
		await page.keyboard.press( 'Enter' );
		const line = lines.locator( 'ul[lang="en"] li' );
		await expect( line.nth( 0 ) ).toHaveText(
			'The readers live in this country or region: Austria.'
		);
		await expect( line.nth( 1 ) ).toHaveText(
			'The readers use metric units.'
		);
		for ( const width of WIDTHS ) {
			await page.setViewportSize( { width, height: 900 } );
			await expectAccessibleAdmin( page );
		}
		await page.setViewportSize( { width: 1440, height: 900 } );

		if ( screenshotsWanted() ) {
			for ( const who of [ 'default', 'dark' ] ) {
				await page.context().clearCookies();
				await logIn( page, 'plain', who );
				for ( const width of WIDTHS ) {
					await page.setViewportSize( { width, height: 900 } );
					await page.goto( general );
					// The disclosure may come back open, as it was left.
					if ( ( await lines.getAttribute( 'open' ) ) === null ) {
						await lines.locator( 'summary' ).click();
					}
					await expect( line.nth( 1 ) ).toBeVisible();
					await toTop( austrian );
					await expectAccessibleAdmin( page, leftOutForAxe( who ) );
					await screenshot(
						page,
						`settings-notes-market-${ who }-${ width }`
					);
				}
			}
			await page.setViewportSize( { width: 1440, height: 900 } );
		}
	} );

	test( 'the go-live dialog of a hidden market language counts its market pages, with axe', async ( {
		page,
	} ) => {
		marketSite();
		await logIn( page, 'plain' );
		const launch = site( 'plain' ).at(
			`${ LANGUAGES }&view=launch&edition=de-ch`
		);
		await page.goto( launch );

		await expect(
			page.getByRole( 'heading', {
				name: 'Make German (Switzerland) live?',
				exact: true,
			} )
		).toBeVisible();
		const facts = page.locator( '.sc-dialog-body .sc-facts' );
		await expect( facts ).toContainText(
			/Visitors will see 2 market pages in German \(Switzerland\) at \S+\/ch\/\./
		);
		// Only what has a German version stays at its German address, counted.
		await expect( facts ).toContainText(
			/\b\d[\d,]* pages and posts stay at their German address\./
		);
		await expect( facts ).not.toContainText( 'Other pages and posts' );
		for ( const width of WIDTHS ) {
			await page.setViewportSize( { width, height: 900 } );
			await expectAccessibleAdmin( page );
		}
		await page.setViewportSize( { width: 1440, height: 900 } );

		if ( screenshotsWanted() ) {
			for ( const who of [ 'default', 'dark' ] ) {
				await page.context().clearCookies();
				await logIn( page, 'plain', who );
				for ( const width of WIDTHS ) {
					await page.setViewportSize( { width, height: 900 } );
					await page.goto( launch );
					await expectAccessibleAdmin( page, leftOutForAxe( who ) );
					await screenshot(
						page,
						`languages-launch-market-${ who }-${ width }`
					);
				}
			}
			await page.setViewportSize( { width: 1440, height: 900 } );
		}
	} );
} );

test.describe( 'Without JavaScript', () => {
	test.use( { javaScriptEnabled: false } );

	test( 'the Market group is a form that posts and comes back with its notice or its refusal', async ( {
		page,
	} ) => {
		setUp( austria() );
		await logIn( page, 'plain' );
		await page.goto( site( 'plain' ).at( AUSTRIA ) );

		const rows = page.locator(
			'#sitechorus-market-data-rows tr[data-sitechorus-market-detail]'
		);
		// The header's Save, or once a field changed the one in the "Unsaved changes" bar.
		const save = page.getByRole( 'button', { name: 'Save', exact: true } );
		await expect(
			page.locator( '#sitechorus-language-region' )
		).toHaveAttribute( 'open', '' );
		// "Add a detail" is the script's; the table always ends with an empty row.
		await expect(
			page.locator( '[data-sitechorus-add-row]' )
		).toBeHidden();
		await expect( rows ).toHaveCount( 1 );
		await expectAccessibleWithoutScripts( page, [
			'.wrap.sitechorus-admin',
		] );

		await page.locator( '#sitechorus-market-country' ).selectOption( 'AT' );
		await page.getByLabel( 'Name of a new detail' ).fill( 'partner_tag' );
		await page.getByLabel( 'Value of a new detail' ).fill( 'at-21' );
		await Promise.all( [
			page.waitForURL( /notice=saved/ ),
			save.click(),
		] );
		await expect( page.locator( '.notice-success' ) ).toContainText(
			'Saved German (Austria).'
		);
		expect( stored( 'de-at' ).market.data ).toEqual( {
			partner_tag: 'at-21',
		} );

		// A second detail of the same name is refused at the table, as typed.
		await page.goto( site( 'plain' ).at( AUSTRIA ) );
		await expect( rows ).toHaveCount( 2 );
		await page.getByLabel( 'Name of a new detail' ).fill( 'partner_tag' );
		await page.getByLabel( 'Value of a new detail' ).fill( 'at-22' );
		await save.click();
		const error = page.locator( '#sitechorus-market-data-error' );
		await expect( error ).toHaveText(
			'Two details are named partner_tag. Give each its own name.'
		);
		await expect( page.getByLabel( 'Name of detail 2' ) ).toHaveAttribute(
			'aria-invalid',
			'true'
		);
		await expect( page.getByLabel( 'Value of detail 2' ) ).toHaveValue(
			'at-22'
		);
		await expectAccessibleWithoutScripts( page, [
			'.wrap.sitechorus-admin',
		] );
		await page.getByLabel( 'Name of detail 2' ).fill( 'hotline' );
		await Promise.all( [
			page.waitForURL( /notice=saved/ ),
			save.click(),
		] );
		expect( stored( 'de-at' ).market.data ).toEqual( {
			partner_tag: 'at-21',
			hotline: 'at-22',
		} );

		// A row goes with its checkbox; the market details with their button.
		await page.goto( site( 'plain' ).at( AUSTRIA ) );
		await page.getByLabel( 'Remove detail 1' ).check();
		await Promise.all( [
			page.waitForURL( /notice=saved/ ),
			save.click(),
		] );
		expect( stored( 'de-at' ).market.data ).toEqual( { hotline: 'at-22' } );

		await page.goto( site( 'plain' ).at( AUSTRIA ) );
		await Promise.all( [
			page.waitForURL( /notice=market_removed/ ),
			page
				.getByRole( 'button', { name: 'Remove market details' } )
				.click(),
		] );
		await expect( page.locator( '.notice-success' ) ).toContainText(
			'Removed the market details of German (Austria).'
		);
		expect( stored( 'de-at' ).market ).toBeNull();
	} );
} );
