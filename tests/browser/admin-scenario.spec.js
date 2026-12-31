/**
 * The whole editing path from wp-admin, on a fresh site, with WordPress AI
 * backed by the tests' fake AI client, and then every step found again in
 * Activity:
 *
 * 1. a second language is set up from the Overview (English on the German
 *    plain lab, so the site becomes bilingual);
 * 2. a post is translated with WordPress AI from Translations;
 * 3. a paragraph of the translation is edited side by side;
 * 4. the original is changed in the block editor: the same paragraph and
 *    the one after it. The paragraph edited by hand now needs a decision,
 *    which the editor's Translations panel shows at once;
 * 5. What changed (from the post's row in Translations) shows both
 *    changes, the one edited by hand marked so;
 * 6. the translation is updated with WordPress AI from What changed: the
 *    other paragraph is translated, the one edited by hand kept for the
 *    decision;
 * 7. the decision is settled side by side with "Keep mine";
 * 8. Activity lists the language added, both runs started and finished,
 *    the new translation, the part edited by hand and the decision, found
 *    with the kind chips and the Language and By filters. Step 4 is
 *    WordPress's own post save and step 5 only reads, so neither has an
 *    entry.
 *
 * Every state the test passes through has at most one primary button, and
 * the calm ones have no red; where a decision is open, its chip is the only
 * red.
 *
 * It runs on `browser-plain`, the lab a person starts on: a one-language
 * German site with SiteChorus installed but not activated, reset at the
 * start. The lab has block-editor content (the plain seed's posts are
 * paragraph blocks) and the fake AI client like every browser lab, so no
 * other lab is needed. Keyboard only where the other admin specs use it,
 * with axe on the Activity states. Runs wait in web requests until the test
 * works them with WP-CLI, as Action Scheduler would.
 *
 * Lab steps come from tools/lab/activity-scenario.php.
 */
const path = require( 'path' );
const { test, expect: baseExpect } = require( '@playwright/test' );
const {
	expectAccessibleAdmin,
	expectCalm,
	holdRuns,
	labWp,
	logIn,
	quietBlockEditor,
	resetPlainLab,
	runQueue,
	site,
	tabTo,
} = require( './support' );

test.describe.configure( { timeout: 600_000 } );

// After a save the screen is read again; on the labs' one-request-at-a-time
// PHP server that read waits for the WP-Cron request the save spawned.
const expect = baseExpect.configure( { timeout: 30_000 } );

const SCENARIO = path.join(
	__dirname,
	'..',
	'..',
	'tools',
	'lab',
	'activity-scenario.php'
);
const TITLE = 'Planting garlic in October';
const FIRST =
	'Separate the cloves and push them into loose soil, pointed end up.';
const SECOND = 'Cover with straw and forget about them until spring.';
const MINE = 'Push each clove into loose soil, the pointed end up.';
const SAVED =
	'Saved. This part is now yours; automatic updates will not overwrite it.';

test.afterAll( () => holdRuns( 'plain', false ) );

/**
 * A step of the lab scenario on the plain lab.
 *
 * @param {...string} args Step and its arguments.
 * @return {string} What it printed.
 */
function scenario( ...args ) {
	return labWp( 'plain', [ 'eval-file', SCENARIO, ...args ] ).trim();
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

/**
 * The Translate dialog.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {import('@playwright/test').Locator} The dialog.
 */
function translateDialog( page ) {
	return page.locator( '.components-modal__frame.sitechorus-translate' );
}

/**
 * Starts the run in the open Translate dialog with WordPress AI, works it
 * through and closes the dialog, with the keyboard.
 *
 * @param {import('@playwright/test').Page} page  Page.
 * @param {RegExp}                          label The dialog's primary button.
 */
async function translateWithAi( page, label ) {
	const dialog = translateDialog( page );
	await expect( dialog ).toBeVisible();
	const ai = dialog.locator( 'input[value="wordpress-ai"]' );
	const start = dialog.getByRole( 'button', { name: label } );
	await expect( start ).toBeEnabled( { timeout: 20_000 } );
	if ( ! ( await ai.isChecked() ) ) {
		await tabTo( page, ai, 30 );
		await page.keyboard.press( 'Space' );
		await expect( start ).toBeEnabled( { timeout: 20_000 } );
	}
	await expect(
		dialog.locator( '[data-sitechorus-estimate]' )
	).toContainText( 'Runs with your key' );
	await expectAccessibleAdmin( page );
	await tabTo( page, start, 30 );
	await page.keyboard.press( 'Enter' );
	await expect(
		dialog.locator( '[data-sitechorus-progress]' )
	).toBeVisible();
	runQueue( 'plain' );
	await expect( dialog.locator( '.sc-translate-lines li' ) ).toHaveCount( 1, {
		timeout: 60_000,
	} );
	await expect(
		dialog.locator( '.sc-translate-lines li' ).first()
	).toContainText( /^Done: / );
	const close = dialog
		.locator( '.sc-dialog-foot' )
		.getByRole( 'button', { name: 'Close' } );
	await tabTo( page, close, 30 );
	await page.keyboard.press( 'Enter' );
	await expect( dialog ).toHaveCount( 0 );
}

/**
 * Expects the only red on the screen to be the decision's chip.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function expectRedIsTheDecision( page ) {
	const red = page
		.locator( '.sitechorus-admin .sc-chip--bad' )
		.filter( { visible: true } );
	await expect( red.first() ).toBeVisible();
	for ( const text of await red.allInnerTexts() ) {
		expect( text.trim() ).toBe( 'Needs a decision' );
	}
}

/**
 * Activity's entries.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {import('@playwright/test').Locator} The rows.
 */
function entries( page ) {
	return page.locator( 'li.sc-activity-entry' );
}

/**
 * Follows a kind chip of Activity with the keyboard.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string}                          name Chip.
 */
async function chooseKind( page, name ) {
	const chip = page
		.getByRole( 'navigation', { name: 'Filter by kind' } )
		.getByRole( 'link', { name, exact: true } );
	await tabTo( page, chip, 200 );
	await enterAndWait( page, /page=sitechorus-activity/ );
	await expect(
		page
			.getByRole( 'navigation', { name: 'Filter by kind' } )
			.getByRole( 'link', { name, exact: true } )
	).toHaveAttribute( 'aria-current', 'true' );
}

/**
 * Picks an option of a select with the arrow keys, as a keyboard user does
 * on a closed select.
 *
 * @param {import('@playwright/test').Page}    page   Page.
 * @param {import('@playwright/test').Locator} select The select.
 * @param {string}                             value  The option's value.
 */
async function arrowTo( page, select, value ) {
	await tabTo( page, select, 200 );
	await page.keyboard.press( 'Home' );
	for ( let presses = 0; presses < 30; presses++ ) {
		if ( ( await select.inputValue() ) === value ) {
			return;
		}
		await page.keyboard.press( 'ArrowDown' );
	}
	throw new Error( `The select never reached ${ value }.` );
}

test( 'set up a language, translate, edit, update, decide and find it all in Activity', async ( {
	page,
} ) => {
	resetPlainLab();
	await logIn( page, 'plain' );

	// 1. Activate, follow "Get started" and add English from the Overview.
	await page.goto( site( 'plain' ).at( '/wp-admin/plugins.php' ) );
	await tabTo( page, page.locator( '#activate-sitechorus' ), 200 );
	await enterAndWait( page, /plugins\.php\?(.*&)?activate=true/ );
	await tabTo(
		page,
		page
			.locator( '.sitechorus-welcome' )
			.getByRole( 'link', { name: 'Get started' } ),
		200
	);
	await enterAndWait( page, /page=sitechorus(&|$)/ );
	await expect( page.locator( '.sc-facts' ) ).toContainText(
		'German is the main language.'
	);
	await tabTo(
		page,
		page
			.locator( 'ol.sc-steps' )
			.getByRole( 'link', { name: 'Add a language' } ),
		200
	);
	await page.keyboard.press( 'Enter' );
	const dialog = page.locator( 'dialog.sitechorus-dialog[open]' );
	await expect( dialog.getByLabel( 'Search languages' ) ).toBeFocused();
	await page.keyboard.type( 'eng' );
	await page.keyboard.press( 'Tab' );
	await expect(
		dialog.locator( 'input[name="language"][value="en"]' )
	).toBeFocused();
	await page.keyboard.press( 'Space' );
	await tabTo(
		page,
		dialog.getByRole( 'button', { name: 'Add English' } ),
		20
	);
	await enterAndWait( page, /notice=added/ );
	await expect( page.locator( '.notice-success' ) ).toContainText(
		'Added English. It stays hidden until you make it live.'
	);
	await expectAccessibleAdmin( page );
	await expectCalm( page );

	// The background counting is done first; runs then wait for the test.
	runQueue( 'plain' );
	holdRuns( 'plain', true );
	quietBlockEditor( 'plain' );
	const post = scenario( 'post', TITLE );
	expect( Number( post ) ).toBeGreaterThan( 0 );

	// 2. Translate the post with WordPress AI from Translations.
	const translationsAddress = site( 'plain' ).at(
		`/wp-admin/admin.php?page=sitechorus-translations&edition=en&search=${ encodeURIComponent(
			TITLE
		) }`
	);
	await page.goto( translationsAddress );
	const row = page.locator( `tr[data-sitechorus-row="post:${ post }"]` );
	await expect( row ).toBeVisible();
	await tabTo(
		page,
		row.locator( 'a.sc-chip', { hasText: 'Missing' } ),
		200
	);
	await page.keyboard.press( 'Enter' );
	await expect( translateDialog( page ) ).toContainText( 'into English' );
	await translateWithAi( page, /^Translate 1 (post|page)$/ );
	const translation = scenario( 'translation', post, 'en' );
	expect( Number( translation ) ).toBeGreaterThan( 0 );

	// 3. Edit the first paragraph of the translation side by side.
	await page.reload();
	const upToDate = page
		.locator( `tr[data-sitechorus-row="post:${ post }"]` )
		.locator( 'a.sc-chip', { hasText: 'Up to date' } );
	await tabTo( page, upToDate, 200 );
	await enterAndWait( page, /page=sitechorus-compare/ );
	await expect( page.locator( '.sc-head .sc-chip' ) ).toHaveText(
		'Up to date'
	);
	const part = page.locator( '[data-sitechorus-part]', {
		hasText: FIRST,
	} );
	await expect( part ).toContainText( `DE ${ FIRST }` );
	await tabTo( page, part.locator( 'summary' ), 150 );
	await page.keyboard.press( 'Enter' );
	const text = part.locator( 'textarea' );
	await expect( text ).toBeFocused();
	await expect( text ).toHaveAccessibleName( 'English text of paragraph 1' );
	await page.keyboard.press( 'ControlOrMeta+A' );
	await page.keyboard.press( 'Delete' );
	await page.keyboard.type( MINE );
	await page.keyboard.press( 'Control+Enter' );
	await expect( page.locator( '[data-sitechorus-live]' ) ).toHaveText(
		SAVED
	);
	await expect( part ).toContainText( 'Paragraph · edited by hand' );
	await expectAccessibleAdmin( page );
	await expectCalm( page );

	// 4. Change the original in the block editor: both paragraphs.
	await page.goto(
		site( 'plain' ).at( `/wp-admin/post.php?post=${ post }&action=edit` )
	);
	const canvas = page.frameLocator( 'iframe[name="editor-canvas"]' );
	const paragraphs = canvas.locator( '[data-type="core/paragraph"]' );
	await expect( paragraphs.first() ).toContainText( FIRST, {
		timeout: 60_000,
	} );
	await paragraphs.nth( 0 ).focus();
	await page.keyboard.press( 'End' );
	await page.keyboard.type( ' Do it on a dry day.' );
	await paragraphs.nth( 1 ).focus();
	await page.keyboard.press( 'End' );
	await page.keyboard.type( ' Water them once in March.' );
	await page.keyboard.press( 'ControlOrMeta+S' );
	await expect(
		page.locator( '.components-snackbar', { hasText: 'Post updated.' } )
	).toBeVisible();

	// Back to the sidebar's Post tab (the paragraph selected its Block tab).
	// The paragraph edited by hand changed in the original, so English
	// needs a decision at once: the one red the editor shows.
	await tabTo( page, page.getByRole( 'tab', { name: 'Block' } ), 250 );
	await page.keyboard.press( 'Home' );
	await page.keyboard.press( 'Enter' );
	const panelRow = page.locator(
		'.components-panel__body.sitechorus-editor-panel .sitechorus-editor-panel__row[data-edition="en"]'
	);
	await expect( panelRow.locator( '.sc-chip' ) ).toHaveText(
		'Needs a decision'
	);
	await expect(
		page.locator( '.sitechorus-editor-panel .sc-chip--bad' )
	).toHaveText( [ 'Needs a decision' ] );

	// 5. What changed, from the post's row in Translations: both
	// paragraphs, the one edited by hand marked so.
	await page.goto( translationsAddress );
	const changesLink = page
		.locator( `tr[data-sitechorus-row="post:${ post }"]` )
		.getByRole( 'link', { name: /^What changed/ } );
	await tabTo( page, changesLink, 200 );
	await enterAndWait( page, /page=sitechorus-changes/ );
	const changes = page.locator( '.sc-change' );
	await expect( changes ).toHaveCount( 2 );
	await expect( changes.first() ).toContainText( 'Do it on a dry day.' );
	await expect( changes.first() ).toContainText( MINE );
	await expect( changes.first() ).toContainText(
		'You edited the English text of this part. An update asks you before changing it.'
	);
	await expect( changes.nth( 1 ) ).toContainText(
		'Water them once in March.'
	);
	await expect( changes.nth( 1 ) ).toContainText( `DE ${ SECOND }` );
	await expectAccessibleAdmin( page );

	// 6. Update the translation with WordPress AI.
	const update = page
		.locator( '.sc-head' )
		.getByRole( 'link', { name: 'Update 1 part' } );
	await tabTo( page, update, 150 );
	await page.keyboard.press( 'Enter' );
	await translateWithAi( page, /^(Update|Translate) 1 (post|page)$/ );
	await page.reload();
	await expect( page.locator( '.sc-head .sc-chip' ) ).toHaveText(
		'Needs a decision'
	);
	await expect( changes ).toHaveCount( 1 );
	await expectRedIsTheDecision( page );
	await expectAccessibleAdmin( page );

	// 7. Settle the decision side by side: "Keep mine".
	await tabTo(
		page,
		page
			.locator( '.sc-head' )
			.getByRole( 'link', { name: 'Open side by side' } ),
		150
	);
	await enterAndWait( page, /page=sitechorus-compare/ );
	await expect( page.locator( '.sc-part--decision' ) ).toHaveCount( 1 );
	await expectRedIsTheDecision( page );
	await expect(
		page.locator( '[data-sitechorus-part]', {
			hasText: `DE ${ SECOND } Water them once in March.`,
		} )
	).toHaveCount( 0 );
	await page.keyboard.press( 'Alt+ArrowDown' );
	const decision = page.locator( '.sc-part--decision' );
	await expect( decision ).toContainText( 'Your text' );
	await expect( decision ).toContainText( MINE );
	await tabTo(
		page,
		decision.getByRole( 'button', { name: /^Keep mine/ } ),
		10
	);
	await page.keyboard.press( 'Enter' );
	await expect( page.locator( '[data-sitechorus-live]' ) ).toHaveText(
		'Kept your text.'
	);
	await expect( page.locator( '.sc-head .sc-chip' ) ).toHaveText(
		'Up to date'
	);
	await expectAccessibleAdmin( page );
	await expectCalm( page );

	// 8. Find each step in Activity, opened from the SiteChorus menu. The
	// change in the block editor (4) is WordPress's own post save and What
	// changed (5) only reads, so neither has an entry of its own.
	await tabTo(
		page,
		page.locator( '#adminmenu a[href$="page=sitechorus-activity"]' ),
		200
	);
	await enterAndWait( page, /page=sitechorus-activity/ );
	await expect( page.locator( 'h1' ) ).toHaveText( 'Activity' );
	await expect( page.locator( '.wrap .button-primary' ) ).toHaveCount( 0 );
	await expect( entries( page ).first() ).toBeVisible();
	await expectAccessibleAdmin( page );
	await expectCalm( page );

	// Sentences name the person and the post by its title; the IDs are in
	// the details. The translation's title comes from the fake source.
	const added =
		/^Lena Hartmann added the language English \(en\)\. It is hidden until you make it live\./;
	const copied = new RegExp(
		`^Lena Hartmann copied the post "${ TITLE }" into English\\.`
	);
	const edited = /^Lena Hartmann edited 1 part of the post ".+" by hand\./;
	const kept =
		/^Lena Hartmann kept the text of one part of the post ".+" after its original changed\./;

	// Languages: the language added (1).
	await chooseKind( page, 'Languages' );
	await expect( entries( page ).filter( { hasText: added } ) ).toHaveCount(
		1
	);
	await expect(
		entries( page )
			.locator( '.sc-chip' )
			.filter( { hasNotText: 'Languages' } )
	).toHaveCount( 0 );

	// Runs: the translation (2) and the update (6), each started and finished.
	await chooseKind( page, 'Runs' );
	await expect(
		entries( page ).filter( { hasText: /^Lena Hartmann started a run: / } )
	).toHaveCount( 2 );
	// One line per run and language once it ends, by its source.
	await expect(
		entries( page ).filter( {
			hasText: /^WordPress AI translated .+ into [A-Z][a-z]+\./,
		} )
	).toHaveCount( 2 );
	await expectAccessibleAdmin( page );

	// Translations: the part edited by hand (3) and the decision (7). The
	// new translation (2) is the run's own line under Runs, not a copy.
	await chooseKind( page, 'Translations' );
	await expect( entries( page ).filter( { hasText: copied } ) ).toHaveCount(
		0
	);
	await expect( entries( page ).filter( { hasText: edited } ) ).toHaveCount(
		1
	);
	await expect( entries( page ).filter( { hasText: kept } ) ).toHaveCount(
		1
	);
	// The newest entry is the decision; its details name the post.
	const newest = entries( page ).first();
	await expect( newest ).toContainText( kept );
	await tabTo( page, newest.locator( 'summary' ), 200 );
	await page.keyboard.press( 'Enter' );
	await expect( newest.locator( 'details' ) ).toHaveAttribute( 'open', '' );
	await expect( newest.locator( 'details' ) ).toContainText(
		`post:${ translation }`
	);
	await expect( newest.locator( 'details' ) ).toContainText(
		'decision_settled'
	);
	await expectAccessibleAdmin( page );
	await expectCalm( page );

	// All, in English, by Lena Hartmann: every recorded step, newest first.
	await chooseKind( page, 'All' );
	await arrowTo( page, page.getByLabel( 'Language', { exact: true } ), 'en' );
	const by = page.getByLabel( 'By', { exact: true } );
	const admin = await by
		.locator( 'option', { hasText: /^Lena Hartmann$/ } )
		.getAttribute( 'value' );
	await arrowTo( page, by, admin );
	await tabTo( page, page.getByRole( 'button', { name: 'Filter' } ), 20 );
	await enterAndWait( page, /edition=en/ );
	await expect( page ).toHaveURL(
		new RegExp( `by=${ encodeURIComponent( admin ) }` )
	);
	const sentences = await entries( page )
		.locator( '.sc-list-title' )
		.allTextContents();
	// The translation (2) is its run's line, the oldest of the two runs'.
	const ran = /^WordPress AI translated .+ into English\./;
	const translated = sentences.reduce(
		( found, line, index ) => ( ran.test( line ) ? index : found ),
		-1
	);
	const order = [
		sentences.findIndex( ( line ) => kept.test( line ) ),
		sentences.findIndex( ( line ) => edited.test( line ) ),
		translated,
		sentences.findIndex( ( line ) => added.test( line ) ),
	];
	expect( order, sentences.join( '\n' ) ).not.toContain( -1 );
	expect( [ ...order ].sort( ( a, b ) => a - b ) ).toEqual( order );
	expect(
		sentences.filter( ( sentence ) => / a run: /.test( sentence ) )
	).toHaveLength( 2 );
	expect(
		sentences.filter( ( sentence ) => ran.test( sentence ) )
	).toHaveLength( 2 );
	// Everything Lena Hartmann did, the runs she started named by their source.
	for ( const sentence of sentences ) {
		expect( sentence ).toMatch(
			/^(Lena Hartmann |WordPress AI translated )/
		);
	}
	await expect(
		entries( page ).locator( '.sc-list-meta' ).filter( {
			hasNotText: 'English',
		} )
	).toHaveCount( 0 );
	await expectAccessibleAdmin( page );
	await expectCalm( page );
} );
