/**
 * Layout and dialog details of the admin on the bilingual block lab, with
 * axe on every state of the default administrator:
 *
 * - Translations at 390 px: each row is a card without a column label on
 *   its title, the checkbox on the title's line, and the language chips
 *   side by side, so a card stays short; the table's pages stay. Its
 *   actions sit at the card's bottom as targets of at least 44 px.
 * - The filters at 1440 px: the fields of a row share one line and one
 *   height, and the chips keep their distance to what follows them.
 * - Language edit at 390 px: once a field changed, one Save, in the
 *   "Unsaved changes" bar at the bottom of the screen, also below the
 *   cards after the form, which keep their space.
 * - Language edit with unsaved changes: the bar has the page's only
 *   primary button, saving lets the page go without asking and clears
 *   the bar, and leaving the page or "Move up" asks first.
 * - Strings at 390 px: the page's Save bar sticks to the bottom of the
 *   screen while the list scrolls.
 * - The Translate dialog starts with the focus on the chosen source.
 * - "Link as translations" opens with one row per language ticked;
 *   ticking a second row of one language says so at once, with the
 *   sentence the server would answer, and disables the button until it
 *   is unticked.
 * - The live Overview at 768 px leads the stacked column with its
 *   Translate card.
 * - The live Overview with hidden French fits its two columns at 1120,
 *   1280 and 1440 px with the admin menu open: no card runs under the
 *   side column, Coverage scrolls inside its card where it does not fit
 *   (a focusable region named "Coverage") and fits without scrolling at
 *   1440 px, with its action button fully shown.
 * - As the Midnight administrator, the "Main language" pill is grey, links
 *   take the admin's link colour, a chosen option has a neutral fill and
 *   a Draft chip is blue (no axe there: WordPress's own Midnight buttons
 *   fall below 4.5:1).
 */
const path = require( 'path' );
const { test, expect } = require( '@playwright/test' );
const {
	expectAccessibleAdmin,
	expectNoLayoutOverflow,
	labWp,
	logIn,
	site,
} = require( './support' );

test.describe.configure( { timeout: 300_000 } );

const TRANSLATIONS = '/wp-admin/admin.php?page=sitechorus-translations';
const MISSING_IN_FRENCH = `${ TRANSLATIONS }&edition=fr&status=missing&type=post%3Apost`;
const STRINGS_SCENARIO = path.join(
	__dirname,
	'..',
	'..',
	'tools',
	'lab',
	'strings-scenario.php'
);

/**
 * Puts the block lab into the live Overview's state and back: French
 * live and both setup answers given, as the screenshots' `live` setup.
 *
 * @param {boolean} given Whether the answers are given.
 */
function setupAnswers( given ) {
	labWp( 'block', [
		'sitechorus',
		'editions',
		given ? 'launch' : 'hide',
		'fr',
	] );
	labWp( 'block', [
		'eval',
		`( new SiteChorus\\Settings\\SettingsService() )->update( SiteChorus\\Security\\Actor::user( get_user_by( "login", "admin" )->ID ), array( "setup" => array( "translate_by_hand" => ${ given }, "switcher_placed" => ${ given } ) ) );`,
	] );
}

test( 'Translations as cards at 390 px', async ( { page } ) => {
	await logIn( page, 'block' );
	await page.setViewportSize( { width: 390, height: 844 } );
	await page.goto( site( 'block' ).at( `${ TRANSLATIONS }&edition=de` ) );

	const rows = page.locator( 'table.sc-table tbody tr' );
	await expect( rows.first() ).toBeVisible();
	const title = rows.first().locator( 'td.sc-title-cell' );
	expect(
		await title.evaluate(
			( cell ) => window.getComputedStyle( cell, '::before' ).content
		)
	).toBe( 'none' );
	const check = await rows
		.first()
		.locator( 'td.sc-check input' )
		.boundingBox();
	const name = await title.locator( 'a' ).first().boundingBox();
	expect( check.y, "the checkbox sits on the title's line" ).toBeLessThan(
		name.y + name.height
	);
	expect( check.y + check.height ).toBeGreaterThan( name.y );
	// The language chips flow side by side: a card stays short, also with
	// its actions as 44 px targets at its bottom.
	for ( let index = 0; index < Math.min( 5, await rows.count() ); index++ ) {
		const box = await rows.nth( index ).boundingBox();
		expect( box.height, `card ${ index }` ).toBeLessThan( 320 );
	}
	await expectAccessibleAdmin( page );
} );

test( 'The filters keep one line and their distance at 1440 px', async ( {
	page,
} ) => {
	await logIn( page, 'block' );
	await page.setViewportSize( { width: 1440, height: 900 } );

	await page.goto( site( 'block' ).at( `${ TRANSLATIONS }&edition=de` ) );
	const content = await page
		.locator( '.sc-filters select' )
		.first()
		.boundingBox();
	const search = await page
		.locator( '.sc-filters input[type="search"]' )
		.first()
		.boundingBox();
	expect( Math.abs( search.y - content.y ) ).toBeLessThanOrEqual( 1 );
	expect( Math.abs( search.height - content.height ) ).toBeLessThanOrEqual(
		1
	);

	for ( const screen of [
		`${ TRANSLATIONS }&edition=de`,
		'/wp-admin/admin.php?page=sitechorus-activity',
	] ) {
		await page.goto( site( 'block' ).at( screen ) );
		const gap = await page
			.locator( '.sc-chips' )
			.first()
			.evaluate(
				( chips ) =>
					chips.nextElementSibling.getBoundingClientRect().top -
					chips.getBoundingClientRect().bottom
			);
		expect( gap, screen ).toBeGreaterThanOrEqual( 12 );
	}
} );

test( 'Translations cards end with their actions as 44 px targets at 390 px', async ( {
	page,
} ) => {
	await logIn( page, 'block' );
	await page.setViewportSize( { width: 390, height: 844 } );
	await page.goto( site( 'block' ).at( `${ TRANSLATIONS }&edition=de` ) );

	const row = page.locator( 'table.sc-table tbody tr' ).first();
	await expect( row ).toBeVisible();
	const actions = row.locator( '.sc-row-actions' );
	const targets = actions.locator( 'a, button' );
	expect( await targets.count() ).toBeGreaterThan( 0 );
	for ( let index = 0; index < ( await targets.count() ); index++ ) {
		const box = await targets.nth( index ).boundingBox();
		expect( box.height, `target ${ index }` ).toBeGreaterThanOrEqual( 44 );
	}
	// At the bottom of the card: below its language chips and its date.
	const bottom = await actions.boundingBox();
	for ( const cell of await row
		.locator( 'td.sc-lang-cell, td[data-label="Changed"]' )
		.all() ) {
		const box = await cell.boundingBox();
		if ( box ) {
			expect( bottom.y ).toBeGreaterThanOrEqual( box.y + box.height - 1 );
		}
	}
	await expectAccessibleAdmin( page );

	// On a wide screen they stay the quiet links under the title.
	await page.setViewportSize( { width: 1440, height: 900 } );
	const link = await targets.first().boundingBox();
	expect( link.height ).toBeLessThan( 30 );
} );

const LANGUAGE_EDIT =
	'/wp-admin/admin.php?page=sitechorus-languages&view=edit&edition=de';

/**
 * Changes the language's name as a person would, by typing a space after
 * it. Saving trims it, so a save keeps the lab's language as it was.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function changeName( page ) {
	await page.getByRole( 'textbox', { name: 'Name', exact: true } ).click();
	await page.keyboard.press( 'End' );
	await page.keyboard.type( ' ' );
}

test( 'Language edit keeps its one Save at the bottom of the screen at 390 px once a field changed', async ( {
	page,
} ) => {
	await logIn( page, 'block' );
	await page.setViewportSize( { width: 390, height: 844 } );
	await page.goto( site( 'block' ).at( LANGUAGE_EDIT ) );
	const bar = page.locator( '[data-sitechorus-unsaved]' );
	const header = page.locator( '.sc-head .sc-head-action' );
	const primaries = page.locator(
		'.sitechorus-admin .button-primary:visible'
	);
	// Nothing changed yet: the header's Save; the bar of the page without JavaScript gives way.
	await expect( header ).toBeVisible();
	await expect( bar ).toBeHidden();
	await expect( page.locator( '.sc-edit-save' ) ).toBeHidden();
	await expect( primaries ).toHaveCount( 1 );

	await changeName( page );
	await expect( bar ).toBeVisible();
	await expect( header ).toBeHidden();
	await expect( primaries ).toHaveCount( 1 );
	// Halfway down the page and among the cards after the form, the Save is still at the bottom of the screen.
	// Scrolled past the last card, into the commands for developers, it rests below that card.
	for ( const heading of [ 'When a translation is updated', 'Order' ] ) {
		await page
			.getByRole( 'heading', { name: heading, exact: true } )
			.scrollIntoViewIfNeeded();
		const box = await bar.boundingBox();
		const cardsEnd = await bar.evaluate(
			( element ) => element.parentElement.getBoundingClientRect().bottom
		);
		expect( box.y + box.height ).toBeLessThanOrEqual( 845 );
		if ( Math.abs( box.y + box.height - cardsEnd ) > 1 ) {
			expect( box.y + box.height ).toBeGreaterThan( 844 - 4 );
		}
		await expect(
			bar.getByRole( 'button', { name: 'Save', exact: true } )
		).toBeInViewport();
	}
	// The cards after the form keep the space between cards.
	const cards = page.locator( '.sc-edit-language > section.sc-card' );
	if ( ( await cards.count() ) > 1 ) {
		const first = await cards.nth( 0 ).boundingBox();
		const second = await cards.nth( 1 ).boundingBox();
		expect( second.y - ( first.y + first.height ) ).toBeGreaterThanOrEqual(
			12
		);
	}
	await expectAccessibleAdmin( page );

	// Wide, the change is still unsaved: the bar, not the header's Save.
	await page.setViewportSize( { width: 1440, height: 900 } );
	await expect( bar ).toBeVisible();
	await expect( header ).toBeHidden();
	await expect( primaries ).toHaveCount( 1 );

	// Typed back, nothing is unsaved and the page leaves without asking.
	await page.keyboard.press( 'Backspace' );
	await expect( bar ).toBeHidden();
	await expect( header ).toBeVisible();
} );

test( 'Language edit says when changes are unsaved, saves them from the bar and asks before they are left', async ( {
	page,
} ) => {
	await logIn( page, 'block' );
	const address = site( 'block' ).at( LANGUAGE_EDIT );
	await page.goto( address );
	const bar = page.locator( '[data-sitechorus-unsaved]' );
	const header = page.locator( '.sc-head .sc-head-action' );
	const primaries = page.locator(
		'.sitechorus-admin .button-primary:visible'
	);
	const asked = [];
	page.on( 'dialog', ( dialog ) => {
		asked.push( dialog.type() );
		dialog.dismiss().catch( () => {} );
	} );

	await expect( bar ).toBeHidden();
	await changeName( page );
	await expect( bar ).toBeVisible();
	await expect( bar ).toContainText( 'Unsaved changes' );
	await expect( header ).toBeHidden();
	await expect( primaries ).toHaveCount( 1 );
	await expectAccessibleAdmin( page );

	// Saving does not ask; the Languages list says it saved.
	await Promise.all( [
		page.waitForURL( /notice=saved/ ),
		bar.getByRole( 'button', { name: 'Save', exact: true } ).click(),
	] );
	await expect( page.locator( '.notice-success' ) ).toContainText(
		'Saved German.'
	);
	expect( asked ).toEqual( [] );

	// Back on the page, nothing is unsaved.
	await page.goto( address );
	await expect( bar ).toBeHidden();
	await expect( header ).toBeVisible();

	// Leaving with a change asks first; staying keeps the change.
	const saved = page.url();
	await changeName( page );
	await expect( bar ).toBeVisible();
	await page.locator( 'a.sc-back' ).click();
	await expect.poll( () => asked ).toEqual( [ 'beforeunload' ] );
	expect( page.url() ).toBe( saved );
	await expect( bar ).toBeVisible();

	// "Move up" reloads the page, so it asks first too.
	await page.getByRole( 'button', { name: 'Move up' } ).click();
	await expect
		.poll( () => asked )
		.toEqual( [ 'beforeunload', 'beforeunload' ] );
	expect( page.url() ).toBe( saved );
	await expect( bar ).toBeVisible();
	await expect(
		page.getByText( 'Number 2 of', { exact: false } )
	).toBeVisible();

	// Typed back, nothing is unsaved and the page leaves without asking.
	await page.getByRole( 'textbox', { name: 'Name', exact: true } ).click();
	await page.keyboard.press( 'End' );
	await page.keyboard.press( 'Backspace' );
	await expect( bar ).toBeHidden();
	await Promise.all( [
		page.waitForURL( /page=sitechorus-languages$/ ),
		page.locator( 'a.sc-back' ).click(),
	] );
	expect( asked ).toHaveLength( 2 );
} );

test( 'the live Overview leads the stacked column with the Translate card', async ( {
	page,
} ) => {
	setupAnswers( true );
	try {
		await logIn( page, 'block' );
		await page.setViewportSize( { width: 768, height: 1024 } );
		await page.goto(
			site( 'block' ).at( '/wp-admin/admin.php?page=sitechorus' )
		);
		const first = page.locator( '.sc-cols > .sc-stack' ).first();
		await expect( first.locator( 'h2' ).first() ).toHaveText( 'Translate' );
		const translate = await first.boundingBox();
		const coverage = await page
			.getByRole( 'region', { name: 'Coverage' } )
			.first()
			.boundingBox();
		expect( translate.y ).toBeLessThan( coverage.y );
		await expectAccessibleAdmin( page );

		// Under 782 px numbers start where the text starts: each line of a
		// language's card lines up with the language's name.
		const firstRow = page
			.locator( '.sc-coverage table.sc-table tbody tr' )
			.first();
		// Where a cell's content starts: inside its border and padding.
		const contentStart = ( cell ) =>
			cell.evaluate( ( element ) => {
				const style = window.getComputedStyle( element );
				return (
					element.getBoundingClientRect().left +
					parseFloat( style.borderLeftWidth ) +
					parseFloat( style.paddingLeft )
				);
			} );
		for ( const width of [ 768, 390 ] ) {
			await page.setViewportSize( { width, height: 844 } );
			const number = firstRow.locator( 'td.sc-num' ).first();
			expect(
				await number.evaluate(
					( cell ) => window.getComputedStyle( cell ).textAlign
				)
			).toBe( 'start' );
			const name = await contentStart( firstRow.locator( 'td' ).first() );
			for ( const cell of await firstRow.locator( 'td' ).all() ) {
				if ( ! ( await cell.isVisible() ) ) {
					continue;
				}
				expect(
					Math.abs( ( await contentStart( cell ) ) - name ),
					`Coverage lines at ${ width } px`
				).toBeLessThanOrEqual( 1 );
			}
		}

		// On a wide screen it heads the side column.
		await page.setViewportSize( { width: 1440, height: 900 } );
		const wide = await first.boundingBox();
		const main = await page.locator( '.sc-col-main' ).boundingBox();
		expect( wide.x ).toBeGreaterThan( main.x + main.width - 1 );
	} finally {
		setupAnswers( false );
	}
} );

test( 'the live Overview fits its two columns with the admin menu open', async ( {
	page,
} ) => {
	await logIn( page, 'block' );
	// 1120 px is the narrowest main column of the two-column layout (it
	// stacks below 1100 px), and the screen stops growing at about 1400 px.
	for ( const width of [ 1120, 1280, 1440 ] ) {
		await page.setViewportSize( { width, height: 900 } );
		await page.goto(
			site( 'block' ).at( '/wp-admin/admin.php?page=sitechorus' )
		);
		await expect( page.locator( 'body' ) ).not.toHaveClass( /\bfolded\b/ );
		await expect( page.locator( '#adminmenuwrap' ) ).toBeVisible();
		const coverage = page.locator( '#sitechorus-coverage-title' );
		await expect( coverage ).toBeVisible();
		// The hidden language's Not checked yet column is shown.
		await expect(
			page.locator( 'table.sc-table th', { hasText: 'Not checked' } )
		).toHaveCount( 1 );
		await expectNoLayoutOverflow( page );

		// Side by side: every card of the main column ends before the side column starts.
		const main = await page.locator( '.sc-col-main' ).boundingBox();
		const side = await page.locator( '.sc-col-lead' ).boundingBox();
		expect( main.x + main.width, `${ width } px` ).toBeLessThan( side.x );
		for ( const card of await page
			.locator( '.sc-col-main > .sc-card' )
			.all() ) {
			const box = await card.boundingBox();
			expect( box.x + box.width, `${ width } px` ).toBeLessThanOrEqual(
				main.x + main.width + 1
			);
		}

		// Coverage scrolls inside its card where it does not fit, as a
		// region keyboard users can focus; its action button scrolls with it.
		const region = page.locator( '.sc-table-wrap[role="region"]' );
		await expect( region ).toHaveAttribute( 'tabindex', '0' );
		await expect( region ).toHaveAccessibleName( 'Coverage' );
		const scrolls = await region.evaluate(
			( element ) => element.scrollWidth > element.clientWidth + 1
		);
		if ( width === 1440 ) {
			expect( scrolls, 'Coverage scrolls sideways at 1440 px' ).toBe(
				false
			);
			const button = region.locator( '.sc-actions a.button' ).first();
			await expect( button ).toBeVisible();
			const edge = await region.boundingBox();
			const box = await button.boundingBox();
			expect( box.x + box.width ).toBeLessThanOrEqual(
				edge.x + edge.width
			);
		}
		await expectAccessibleAdmin( page );
	}

	// Stacked on a phone, axe still passes.
	await page.setViewportSize( { width: 390, height: 844 } );
	await expectAccessibleAdmin( page );
} );

test( 'the Strings Save bar stays in reach at 390 px', async ( { page } ) => {
	labWp( 'block', [ 'eval-file', STRINGS_SCENARIO, 'scan' ] );
	try {
		await logIn( page, 'block' );
		await page.setViewportSize( { width: 390, height: 844 } );
		await page.goto(
			site( 'block' ).at(
				'/wp-admin/admin.php?page=sitechorus-strings&edition=de'
			)
		);
		const bar = page.locator( '.sc-strings-save' );
		await expect( bar ).toHaveCount( 1 );
		// Halfway down a long list, the bar is at the bottom of the screen.
		await page
			.locator( 'table.sc-table tbody tr' )
			.nth( 10 )
			.scrollIntoViewIfNeeded();
		const box = await bar.boundingBox();
		expect( box.y + box.height ).toBeLessThanOrEqual( 845 );
		expect( box.y + box.height ).toBeGreaterThan( 844 - 4 );
		await expect(
			bar.getByRole( 'button', { name: 'Save', exact: true } )
		).toBeInViewport();
		// "Where" names the theme, not its folder.
		await expect(
			page.locator( 'td[data-label="Where"]' ).first()
		).toContainText( '(theme)' );
		await expect( page.locator( 'td[data-label="Where"]' ) ).not.toHaveText(
			[ 'twentytwentyfive' ]
		);
		// The "Your site" fields sit inside the card's padding.
		const card = await page
			.getByRole( 'region', { name: 'Your site' } )
			.boundingBox();
		const field = await page
			.getByRole( 'region', { name: 'Your site' } )
			.locator( 'input[type="text"]' )
			.first()
			.boundingBox();
		expect( field.x - card.x ).toBeGreaterThanOrEqual( 12 );
		await expectAccessibleAdmin( page );
	} finally {
		labWp( 'block', [ 'eval-file', STRINGS_SCENARIO, 'reset' ] );
	}
} );

test( 'the Translate dialog starts on the chosen source', async ( {
	page,
} ) => {
	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( MISSING_IN_FRENCH ) );
	await page.locator( '.sc-head' ).getByText( 'Translate…' ).click();
	const dialog = page.locator(
		'.components-modal__frame.sitechorus-translate'
	);
	await expect( dialog.locator( 'input[value="wordpress-ai"]' ) ).toBeFocused(
		{ timeout: 20_000 }
	);
	await expectAccessibleAdmin( page );
} );

test( 'Link as translations ticks one row per language and holds the button while two of one language are ticked', async ( {
	page,
} ) => {
	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( MISSING_IN_FRENCH ) );
	const boxes = page.locator( 'input[name="rows[]"]' );
	await boxes.nth( 0 ).check();
	await boxes.nth( 1 ).check();
	await page.locator( '#sitechorus-bulk' ).selectOption( 'link' );
	await page
		.locator( '[data-sitechorus-bulk-bar]' )
		.getByRole( 'button', { name: 'Apply' } )
		.click();

	const dialog = page.locator( 'dialog.sitechorus-dialog' );
	await expect( dialog ).toBeVisible();
	const rows = dialog.locator( 'input[data-edition]' );
	await expect( rows ).toHaveCount( 2 );
	await expect( rows.nth( 0 ) ).toBeChecked();
	await expect( rows.nth( 1 ) ).not.toBeChecked();
	const titles = await rows.evaluateAll( ( inputs ) =>
		inputs.map( ( input ) => input.getAttribute( 'data-title' ) )
	);
	const address = page.url();
	const link = dialog.getByRole( 'button', { name: 'Link as translations' } );
	const error = dialog.locator( '#sitechorus-link-error' );
	const list = dialog.locator( 'fieldset' );
	await expect( link ).toBeEnabled();
	await expect( error ).toHaveText( '' );

	// Ticking the second English row says so at once and holds the button.
	await rows.nth( 1 ).focus();
	await page.keyboard.press( 'Space' );
	await expect( error ).toHaveText(
		`"${ titles[ 0 ] }" and "${ titles[ 1 ] }" are both in English. Pick one row per language.`
	);
	await expect( list ).toHaveAttribute( 'aria-invalid', 'true' );
	await expect( link ).toBeDisabled();
	await expectAccessibleAdmin( page );

	// Unticking it lets the button work again.
	await page.keyboard.press( 'Space' );
	await expect( error ).toHaveText( '' );
	await expect( list ).not.toHaveAttribute( 'aria-invalid', 'true' );
	await expect( link ).toBeEnabled();
	expect( page.url() ).toBe( address );
} );

test( 'colours keep their meaning in the Midnight scheme', async ( {
	page,
} ) => {
	await logIn( page, 'block', 'dark' );
	await expect( page.locator( 'body' ) ).toHaveClass(
		/admin-color-midnight/
	);
	await page.goto(
		site( 'block' ).at( '/wp-admin/admin.php?page=sitechorus-languages' )
	);
	const look = ( locator, property ) =>
		locator.evaluate(
			( element, name ) => window.getComputedStyle( element )[ name ],
			property
		);

	// "Main language" is grey, not the scheme's red.
	const main = page.locator( '.sc-pill--main' ).first();
	expect( await look( main, 'color' ) ).toBe( 'rgb(80, 87, 94)' );
	// Links take the admin's link colour.
	const docs = page.locator( '.sc-footer a' ).first();
	expect( await look( docs, 'color' ) ).toBe( 'rgb(0, 90, 135)' );

	// A chosen option: the scheme's border on a neutral fill.
	await page.goto(
		site( 'block' ).at(
			'/wp-admin/admin.php?page=sitechorus-languages&view=edit&edition=fr'
		)
	);
	const chosen = page
		.locator( '.sc-choice' )
		.filter( { has: page.locator( 'input:checked' ) } )
		.first();
	expect( await look( chosen, 'backgroundColor' ) ).toBe(
		'rgb(246, 247, 247)'
	);

	// In progress and drafts are blue, whatever the scheme.
	await page.goto(
		site( 'block' ).at(
			'/wp-admin/admin.php?page=sitechorus-translations&edition=de&status=draft'
		)
	);
	const draft = page.locator( '.sc-chip--info' ).first();
	await expect( draft ).toBeVisible();
	expect( await look( draft, 'color' ) ).toBe( 'rgb(19, 94, 150)' );
	// No axe here: WordPress's own Midnight buttons (white on #e14d43) are
	// below 4.5:1, which SiteChorus does not restyle.
} );

test( 'the Posts list keeps its language chips under the title at 390 px', async ( {
	page,
} ) => {
	await logIn( page, 'block' );
	await page.setViewportSize( { width: 390, height: 844 } );
	await page.goto( site( 'block' ).at( '/wp-admin/edit.php' ) );
	const row = page.locator( '#the-list tr' ).first();
	const chips = row.locator( 'td.column-sitechorus_languages' );
	await expect( chips ).toBeVisible();
	// The title cell is a td before WordPress 7.1 and a th since.
	const title = await row.locator( '.column-primary' ).boundingBox();
	const box = await chips.boundingBox();
	expect( box.y ).toBeGreaterThanOrEqual( title.y + title.height - 1 );
	expect( box.x + box.width ).toBeLessThanOrEqual( 390 );
	// On a translation's row the original has its own mark.
	await page.goto(
		site( 'block' ).at( '/wp-admin/edit.php?sitechorus_language=de' )
	);
	await expect( page.locator( '.sc-mini--original' ).first() ).toContainText(
		'◆'
	);
} );
