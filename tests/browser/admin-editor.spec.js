/**
 * SiteChorus in WordPress's own screens on the bilingual block lab, with
 * WordPress AI backed by the tests' fake AI client: an English post is
 * translated into German from the block editor's Translations panel (the
 * Translate dialog opens inside the editor), the original is changed and
 * saved in the editor, the German row turns outdated with one part, and
 * What changed opens from the panel; the classic editor's Translations box
 * links an existing German post with JavaScript off (the `chromium-no-js`
 * project runs the tests tagged `@no-js`); and two posts go from the Posts
 * list's bulk action "Translate…" to the Translate dialog's page and are
 * translated with a run. Keyboard only, with axe on SiteChorus's markup in
 * every state.
 *
 * Lab steps come from tools/lab/editor-scenario.php; the lab mu-plugin
 * tools/lab/classic-editor.php opens the posts it marks in the classic
 * editor.
 */
const { test, expect: baseExpect } = require( '@playwright/test' );
const {
	editorScenario,
	expectAccessible,
	expectAccessibleAdmin,
	expectAccessibleWithoutScripts,
	expectOnlyOwnHosts,
	holdRuns,
	logIn,
	quietBlockEditor,
	runQueue,
	shiftTabTo,
	site,
	tabTo,
} = require( './support' );

// No page loads a file from a host other than the lab's and WordPress's own.
expectOnlyOwnHosts( test );

test.describe.configure( { timeout: 480_000 } );

// After a save the panel reads the post again; on the labs' one-request-at-a-time
// PHP server that read waits for the WP-Cron request the save spawned.
const expect = baseExpect.configure( { timeout: 30_000 } );

test.beforeAll( () => {
	holdRuns( 'block', true );
	quietBlockEditor( 'block' );
} );
test.afterAll( () => holdRuns( 'block', false ) );

/**
 * A step of the lab scenario on the block lab.
 *
 * @param {...string} args Step and its arguments.
 * @return {string} What it printed.
 */
function scenario( ...args ) {
	return editorScenario( 'block', ...args );
}

/**
 * The edit screen of a post.
 *
 * @param {string} post Post ID.
 * @return {string} Address.
 */
function editScreen( post ) {
	return site( 'block' ).at(
		`/wp-admin/post.php?post=${ post }&action=edit`
	);
}

/**
 * The Translations panel in the block editor's document sidebar.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {import('@playwright/test').Locator} The panel.
 */
function panel( page ) {
	return page.locator( '.components-panel__body.sitechorus-editor-panel' );
}

/**
 * One other language's row in the panel.
 *
 * @param {import('@playwright/test').Page} page    Page.
 * @param {string}                          edition Language ID.
 * @return {import('@playwright/test').Locator} The row.
 */
function panelRow( page, edition ) {
	return panel( page ).locator(
		`.sitechorus-editor-panel__row[data-edition="${ edition }"]`
	);
}

/**
 * The Translate dialog.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {import('@playwright/test').Locator} The dialog.
 */
function dialog( page ) {
	return page.locator( '.components-modal__frame.sitechorus-translate' );
}

test( 'translate from the block editor panel, change the original and open What changed, with the keyboard only', async ( {
	page,
} ) => {
	const post = scenario( 'post', 'en', 'Pruning the gooseberries' );
	await logIn( page, 'block' );
	await page.goto( editScreen( post ) );

	// The panel opens the first time; every other language is missing.
	await expect( panelRow( page, 'de' ) ).toBeVisible( { timeout: 60_000 } );
	await expect(
		panel( page ).locator( '.sitechorus-editor-panel__language' )
	).toContainText( 'English' );
	await expect( panelRow( page, 'de' ).locator( '.sc-chip' ) ).toHaveText(
		'Missing'
	);
	await expect( panelRow( page, 'fr' ) ).toContainText( 'Hidden' );
	await expect(
		panel( page ).getByRole( 'button', {
			name: 'Translate all missing…',
		} )
	).toBeVisible();
	await expect(
		panel( page ).getByRole( 'button', {
			name: 'Link to an existing page…',
		} )
	).toBeVisible();
	// The canvas is in the post's language.
	await expect(
		page.frameLocator( 'iframe[name="editor-canvas"]' ).locator( 'html' )
	).toHaveAttribute( 'lang', /^en/ );
	await expectAccessible( page, '.sitechorus-editor-panel' );

	// "Translate…" opens the Translate dialog inside the editor.
	const translate = panelRow( page, 'de' ).getByRole( 'button', {
		name: 'Translate… into German',
	} );
	await tabTo( page, translate, 250 );
	await page.keyboard.press( 'Enter' );
	await expect( dialog( page ) ).toBeVisible();
	await expect( dialog( page ) ).toContainText( 'into German' );
	const ai = dialog( page ).locator( 'input[value="wordpress-ai"]' );
	if ( ! ( await ai.isChecked() ) ) {
		await tabTo( page, ai, 30 );
		await page.keyboard.press( 'Space' );
	}
	const start = dialog( page ).getByRole( 'button', {
		name: /^Translate 1 (post|page)$/,
	} );
	await expect( start ).toBeEnabled( { timeout: 20_000 } );
	await expect(
		dialog( page ).locator( '[data-sitechorus-estimate]' )
	).toContainText( 'Runs with your key' );
	await expectAccessibleAdmin( page );
	await tabTo( page, start, 30 );
	await page.keyboard.press( 'Enter' );
	await expect(
		dialog( page ).locator( '[data-sitechorus-progress]' )
	).toBeVisible();
	await expectAccessibleAdmin( page );

	runQueue( 'block' );
	await expect(
		dialog( page ).locator( '.sc-translate-lines li' )
	).toHaveCount( 1 );
	await expect(
		dialog( page ).locator( '.sc-translate-lines li' ).first()
	).toContainText( /^Done: .+ · Open/ );
	await expectAccessibleAdmin( page );
	const close = dialog( page )
		.locator( '.sc-dialog-foot' )
		.getByRole( 'button', { name: 'Close' } );
	await tabTo( page, close, 30 );
	await page.keyboard.press( 'Enter' );
	await expect( dialog( page ) ).toHaveCount( 0 );

	// The panel reads the post again: German is up to date.
	await expect( panelRow( page, 'de' ).locator( '.sc-chip' ) ).toHaveText(
		'Up to date'
	);
	await expect(
		panelRow( page, 'de' ).getByRole( 'link', {
			name: 'Side by side for German',
		} )
	).toBeVisible();
	await expectAccessible( page, '.sitechorus-editor-panel' );

	// The original changes in the editor and is saved with the keyboard.
	const paragraph = page
		.frameLocator( 'iframe[name="editor-canvas"]' )
		.locator( '[data-type="core/paragraph"]' )
		.first();
	await paragraph.focus();
	await page.keyboard.press( 'End' );
	await page.keyboard.type( ' Cut them back in winter.' );
	await page.keyboard.press( 'ControlOrMeta+S' );
	await expect(
		page.locator( '.components-snackbar', { hasText: 'Post updated.' } )
	).toBeVisible();

	// Back to the sidebar's Post tab (the paragraph selected its Block tab).
	const blockTab = page.getByRole( 'tab', { name: 'Block' } );
	await tabTo( page, blockTab, 250 );
	await page.keyboard.press( 'Home' );
	await page.keyboard.press( 'Enter' );
	await expect( page.getByRole( 'tab', { name: 'Post' } ) ).toHaveAttribute(
		'aria-selected',
		'true'
	);

	// The panel reads the post again after the save: one part changed.
	await expect( panelRow( page, 'de' ).locator( '.sc-chip' ) ).toHaveText(
		'Outdated · 1 part'
	);
	await expect(
		panelRow( page, 'de' ).getByRole( 'button', {
			name: 'Update… the German version',
		} )
	).toBeVisible();
	await expectAccessible( page, '.sitechorus-editor-panel' );

	const changes = panelRow( page, 'de' ).getByRole( 'link', {
		name: 'What changed in German',
	} );
	await tabTo( page, changes, 250 );
	await Promise.all( [
		page.waitForURL( /page=sitechorus-changes/ ),
		page.keyboard.press( 'Enter' ),
	] );
	// Opened from the editor, it leads back there.
	await expect( page ).toHaveURL( /from=editor/ );
	await expect( page.locator( '.sc-back' ) ).toHaveText(
		/Back to the editor/
	);
	await expect( page.locator( '.sc-head .sc-chip' ) ).toHaveText(
		'Outdated · 1 part'
	);
	// The block editor saves without `_edit_last`; the revision names the person.
	await expect(
		page.locator( '.sc-intro[data-sitechorus-changes]' )
	).toContainText( /, Lena Hartmann changed the original in 1 place\./ );
	await expect( page.locator( '.sc-change' ).first() ).toContainText(
		'Cut them back in winter.'
	);
	await expectAccessibleAdmin( page );
} );

test( 'link an existing page from the classic editor box without JavaScript @no-js', async ( {
	page,
} ) => {
	const english = scenario( 'post', 'en', 'Sowing broad beans' );
	const german = scenario( 'post', 'de', 'Ackerbohnen säen' );
	scenario( 'classic', english );
	await logIn( page, 'block' );

	await page.goto( editScreen( english ) );
	const box = page.locator( '#sitechorus-translations' );
	await expect( box ).toBeVisible();
	// Below WordPress's Publish box, so its Update button comes first.
	const publish = await page.locator( '#submitdiv' ).boundingBox();
	const own = await box.boundingBox();
	expect( own.y ).toBeGreaterThan( publish.y + publish.height - 1 );
	expect(
		await page.evaluate( () => {
			const boxes = Array.from(
				document.querySelectorAll( '#side-sortables > .postbox' )
			).map( ( item ) => item.id );
			return (
				boxes.indexOf( 'submitdiv' ) <
				boxes.indexOf( 'sitechorus-translations' )
			);
		} )
	).toBe( true );
	await expect( box.locator( '.sc-box-lang' ) ).toContainText( 'English' );
	const germanRow = box.locator( '.sc-box-row', { hasText: 'German' } );
	await expect( germanRow ).toContainText( 'Missing' );
	await expectAccessibleWithoutScripts( page, [
		'#sitechorus-translations',
	] );

	// "Link to an existing page…" opens without scripts.
	const link = box.locator( 'details.sc-box-link' );
	await link.locator( 'summary' ).click();
	const choice = box.getByLabel( 'Version in another language' );
	await expect( choice ).toBeVisible();
	await expect( choice.locator( `option[value="${ german }"]` ) ).toHaveText(
		'Ackerbohnen säen'
	);
	await expectAccessibleWithoutScripts( page, [
		'#sitechorus-translations',
	] );

	await choice.selectOption( german );
	await link.getByRole( 'button', { name: 'Link' } ).click();
	await expect( page.locator( '.sitechorus-notice' ) ).toHaveText(
		'Linked. The two pages are now translations of each other.'
	);
	await expect( page ).toHaveURL(
		new RegExp( `post\\.php\\?post=${ english }&action=edit` )
	);
	await expect( germanRow ).not.toContainText( 'Missing' );
	await expect( germanRow ).toContainText( 'Not checked yet' );
	await expect( box.locator( 'details.sc-box-link' ) ).toHaveCount( 0 );
	await expect( box.locator( 'details.sc-box-unlink' ) ).toHaveCount( 1 );
	await expectAccessibleWithoutScripts( page, [
		'.sitechorus-notice',
		'#sitechorus-translations',
	] );
} );

test( 'translate two posts from the Posts list with the keyboard only', async ( {
	page,
} ) => {
	const first = scenario( 'post', 'en', 'Saving tomato seeds' );
	const second = scenario( 'post', 'en', 'Drying beans for winter' );
	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( '/wp-admin/edit.php' ) );

	// The Languages column: one mini chip per other language.
	const cell = ( id ) =>
		page.locator( `#post-${ id } td.column-sitechorus_languages` );
	await expect( cell( first ) ).toContainText( 'DE ·' );
	await expect( cell( first ) ).toContainText( 'German: Missing' );
	await expect(
		page.locator( '#sitechorus-language-filter option:checked' )
	).toHaveText( 'All languages' );
	await expectAccessible( page, 'td.column-sitechorus_languages' );
	await expectAccessible( page, '#sitechorus-language-filter' );

	// Newest first: the second post is above the first.
	for ( const id of [ second, first ] ) {
		await tabTo( page, page.locator( `#cb-select-${ id }` ), 250 );
		await page.keyboard.press( 'Space' );
		await expect( page.locator( `#cb-select-${ id }` ) ).toBeChecked();
	}

	// The bulk actions sit above the list.
	const bulk = page.locator( '#bulk-action-selector-top' );
	await shiftTabTo( page, bulk, 250 );
	for (
		let presses = 0;
		presses < 8 && ( await bulk.inputValue() ) !== 'sitechorus_translate';
		presses++
	) {
		await page.keyboard.press( 'ArrowDown' );
	}
	await expect( bulk ).toHaveValue( 'sitechorus_translate' );
	await expect( bulk.locator( 'option:checked' ) ).toHaveText( 'Translate…' );
	await tabTo( page, page.locator( '#doaction' ), 5 );
	await Promise.all( [
		page.waitForURL( /page=sitechorus-translations&view=translate/ ),
		page.keyboard.press( 'Enter' ),
	] );

	// The Translate dialog's page, with both posts.
	const url = new URL( page.url() );
	expect( url.searchParams.get( 'from' ) ).toBe( 'posts' );
	expect( url.searchParams.get( 'objects' ).split( ',' ).sort() ).toEqual(
		[ `post:${ first }`, `post:${ second }` ].sort()
	);
	const body = page.locator( '[data-sitechorus-dialog-body]' );
	await expect( page.locator( '.sc-translate-what' ) ).toContainText(
		/^2 posts into /
	);
	await expect(
		page.getByRole( 'link', { name: 'Back to the list' } ).first()
	).toBeVisible();
	await expectAccessibleAdmin( page );

	// WordPress AI translates them in a run.
	const ai = body.locator( 'input[name="source"][value="wordpress-ai"]' );
	if ( ! ( await ai.isChecked() ) ) {
		await tabTo( page, ai, 200 );
		await page.keyboard.press( 'Space' );
		const estimate = body.getByRole( 'button', {
			name: 'Show the estimate',
		} );
		await tabTo( page, estimate, 60 );
		await Promise.all( [
			page.waitForLoadState( 'load' ),
			page.keyboard.press( 'Enter' ),
		] );
	}
	const start = body.getByRole( 'button', {
		name: /^Translate 2 posts into \d+ languages$/,
	} );
	await expect( start ).toBeEnabled();
	await tabTo( page, start, 200 );
	await Promise.all( [
		page.waitForURL( /page=sitechorus-jobs&job=/ ),
		page.keyboard.press( 'Enter' ),
	] );
	await expectAccessibleAdmin( page );

	runQueue( 'block' );
	await expect( page.locator( '.sc-head .sc-chip' ) ).toHaveText( 'Done', {
		timeout: 20_000,
	} );
	await expectAccessibleAdmin( page );

	// Back on the list, both posts have their German version.
	await page.goto( site( 'block' ).at( '/wp-admin/edit.php' ) );
	await expect( cell( first ) ).toContainText( 'DE ✓' );
	await expect( cell( second ) ).toContainText( 'DE ✓' );
	await expectAccessible( page, 'td.column-sitechorus_languages' );
} );
