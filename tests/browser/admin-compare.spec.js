/**
 * Side by side and What changed on the bilingual block lab, with WordPress
 * AI backed by the tests' fake AI client: a post is translated with a run,
 * its original changes, What changed shows the change, two parts are
 * edited by hand in side by side (one refused first for a lost marker;
 * a part saved with Ctrl+Enter closes its editor and leaves the parts
 * being edited), the original changes those parts again and an update keeps them for a
 * decision, then one decision is settled with "Keep mine" and the other
 * with a new translation from a one-part run. The whole path runs with the
 * keyboard only and axe on every state. A second test checks both screens
 * with a right-to-left translation (the lab's live Arabic). The same
 * screens without JavaScript are in admin-no-js.spec.js.
 *
 * Lab steps come from tools/lab/parts-scenario.php.
 */
const path = require( 'path' );
const { test, expect: baseExpect } = require( '@playwright/test' );
const {
	expectAccessibleAdmin,
	holdRuns,
	labWp,
	logIn,
	runQueue,
	shiftTabTo,
	site,
	tabTo,
} = require( './support' );

test.describe.configure( { timeout: 480_000 } );

// After a save the screen is read again; on the labs' one-request-at-a-time
// PHP server that read waits for the WP-Cron request the save spawned.
const expect = baseExpect.configure( { timeout: 30_000 } );

test.beforeAll( () => holdRuns( 'block', true ) );
test.afterAll( () => holdRuns( 'block', false ) );

const SCENARIO = path.join(
	__dirname,
	'..',
	'..',
	'tools',
	'lab',
	'parts-scenario.php'
);
const SAVED =
	'Saved. This part is now yours; automatic updates will not overwrite it.';

/**
 * A step of the lab scenario.
 *
 * @param {...string} args Step and its arguments.
 * @return {string} What it printed.
 */
function scenario( ...args ) {
	return labWp( 'block', [ 'eval-file', SCENARIO, ...args ] ).trim();
}

/**
 * The address of a screen for a post's translation.
 *
 * @param {string} page    `compare` or `changes`.
 * @param {string} post    The original.
 * @param {string} edition Language.
 * @param {string} more    More query arguments.
 * @return {string} Address.
 */
function screen( page, post, edition, more = '' ) {
	return site( 'block' ).at(
		`/wp-admin/admin.php?page=sitechorus-${ page }&kind=post&id=${ post }&edition=${ edition }${ more }`
	);
}

/**
 * The row of the part whose text contains a phrase.
 *
 * @param {import('@playwright/test').Page} page   Page.
 * @param {string}                          phrase Phrase.
 * @return {import('@playwright/test').Locator} Row.
 */
function row( page, phrase ) {
	return page.locator( '[data-sitechorus-part]', { hasText: phrase } );
}

/**
 * The editors open in a page or a row.
 *
 * @param {import('@playwright/test').Page|import('@playwright/test').Locator} scope Page or row.
 * @return {import('@playwright/test').Locator} Open editors.
 */
function openEditors( scope ) {
	return scope.locator( 'details[data-sitechorus-editor][open]' );
}

/**
 * The part whose row has the focus now.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {Promise<string>} Its `data-sitechorus-part`.
 */
function focusedPart( page ) {
	return page
		.locator( 'body' )
		.evaluate( ( body ) =>
			body.ownerDocument.activeElement.getAttribute(
				'data-sitechorus-part'
			)
		);
}

/**
 * Replaces the text of the focused textarea, with the keyboard.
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
 * The Translate dialog.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {import('@playwright/test').Locator} The dialog.
 */
function dialog( page ) {
	return page.locator( '.components-modal__frame.sitechorus-translate' );
}

test( 'what changed, hand edits and both kinds of decision with the keyboard only', async ( {
	page,
} ) => {
	// 1. A post is translated with a run.
	const post = scenario( 'post' );
	labWp( 'block', [
		'sitechorus',
		'translate',
		post,
		'--edition=de',
		'--source=wordpress-ai',
		'--yes',
		'--wait',
	] );

	// 2. The original changes.
	scenario( 'change', post, '1' );
	await logIn( page, 'block' );

	// 3. What changed.
	await page.goto( screen( 'changes', post, 'de' ) );
	await expect( page.locator( '.sc-head .sc-chip' ) ).toHaveText(
		'Outdated · 2 parts'
	);
	await expect( page.locator( '.sc-change' ) ).toHaveCount( 2 );
	await expect( page.locator( '.sc-change' ).first() ).toContainText(
		/Paragraph · changed\s*Before.*Now.*In German now/s
	);
	await expect( page.locator( '.sc-change' ).nth( 1 ) ).toContainText(
		'Not there yet.'
	);
	await expect( page.locator( '.sc-actions-bar' ) ).toContainText(
		'1 part changed, 1 added, 0 removed, 0 moved.'
	);
	await expect( page.locator( '.sc-head .sc-head-action' ) ).toHaveText(
		'Update 2 parts'
	);
	await expectAccessibleAdmin( page );

	// "Edit by hand" opens side by side with the changed parts.
	await tabTo(
		page,
		page
			.locator( '.sc-head' )
			.getByRole( 'link', { name: 'Edit by hand' } ),
		150
	);
	await Promise.all( [
		page.waitForURL( /page=sitechorus-compare.*filter=changed/ ),
		page.keyboard.press( 'Enter' ),
	] );
	await expect( page.locator( '[data-sitechorus-part]' ) ).toHaveCount( 2 );
	await expect(
		page.locator( '.sc-part--changed del' ).first()
	).toContainText( 'early' );
	await expectAccessibleAdmin( page );

	await tabTo(
		page,
		page
			.locator( 'nav.sc-chips' )
			.getByRole( 'link', { name: /^All parts/ } ),
		150
	);
	await Promise.all( [
		page.waitForURL( ( url ) => ! url.search.includes( 'filter=' ) ),
		page.keyboard.press( 'Enter' ),
	] );

	// 4. A paragraph edited by hand, in place.
	const roots = row( page, 'Water the root area directly' );
	await tabTo( page, roots.locator( 'summary' ), 150 );
	await page.keyboard.press( 'Enter' );
	await expect( roots.locator( 'textarea' ) ).toBeFocused();
	await expect( roots.locator( 'textarea' ) ).toHaveAccessibleName(
		'German text of paragraph 3'
	);
	// The keyboard help comes with the script.
	await expect( roots.locator( '[data-sitechorus-keys]' ) ).toHaveText(
		'Ctrl+Enter saves, Escape cancels.'
	);
	await typeOver(
		page,
		'Gießen Sie nur an die Wurzeln, nie über die Blätter.'
	);
	await page.keyboard.press( 'Control+Enter' );
	await expect( page.locator( '[data-sitechorus-live]' ) ).toHaveText(
		SAVED
	);
	await expect( openEditors( page ) ).toHaveCount( 0 );
	await expect( page.locator( 'nav.sc-chips' ) ).toContainText(
		'Edited by hand 1'
	);
	await expect( roots ).toContainText( 'Paragraph · edited by hand' );

	// Two parts at once: the sticky bar, and a lost marker refused in place.
	const mulch = row( page, 'grass-clipping mulch' );
	const pots = row( page, 'Check pots every day.' );
	// The mulch paragraph sits above the one just saved.
	await shiftTabTo( page, mulch.locator( 'summary' ), 30 );
	await page.keyboard.press( 'Enter' );
	// Type only once the editor has the focus, or the first keys go elsewhere.
	await expect( mulch.locator( 'textarea' ) ).toBeFocused();
	await typeOver( page, 'Eine Schicht Mulch hält den Boden feucht.' );
	await tabTo( page, pots.locator( 'summary' ), 30 );
	await page.keyboard.press( 'Enter' );
	await expect( pots.locator( 'textarea' ) ).toBeFocused();
	await typeOver( page, 'Prüfen Sie die Kübel täglich.' );
	const bar = page.locator( '[data-sitechorus-edit-bar]' );
	await expect( bar ).toBeVisible();
	await expect( bar ).toContainText( '2 parts being edited' );
	await expectAccessibleAdmin( page );

	await tabTo( page, bar.getByRole( 'button', { name: 'Save all' } ), 30 );
	await page.keyboard.press( 'Enter' );
	await expect( mulch.locator( '[data-sitechorus-error]' ) ).toHaveText(
		'Keep the markers <1> and </1>; they stand for the link.'
	);
	await expect( mulch.locator( 'textarea' ) ).toHaveAttribute(
		'aria-invalid',
		'true'
	);
	// The sentence shows once: the help that says the same gives way.
	await expect(
		mulch.locator( '[data-sitechorus-markers-help]' )
	).toBeHidden();
	await expect( pots ).toContainText( 'List item · edited by hand' );

	// Another part is being edited while the refused one is saved with
	// Ctrl+Enter: the saved part's editor closes and leaves the count.
	const heading = row( page, 'How much water' );
	await heading
		.locator( 'details[data-sitechorus-editor] > summary' )
		.focus();
	await page.keyboard.press( 'Enter' );
	await expect( heading.locator( 'textarea' ) ).toBeFocused();
	await expect( bar ).toContainText( '2 parts being edited' );
	await mulch.locator( 'textarea' ).focus();
	await typeOver(
		page,
		'Eine Schicht <1>Mulch aus Rasenschnitt</1> hält den Boden feucht.'
	);
	await page.keyboard.press( 'Control+Enter' );
	await expect( bar ).toBeHidden();
	await expect( openEditors( page ) ).toHaveCount( 1 );
	await expect( openEditors( heading ) ).toHaveCount( 1 );
	await expect( page.locator( 'nav.sc-chips' ) ).toContainText(
		'Edited by hand 3'
	);
	await expect( openEditors( mulch ) ).toHaveCount( 0 );
	await heading.locator( 'textarea' ).focus();
	await page.keyboard.press( 'Escape' );
	await expect( openEditors( page ) ).toHaveCount( 0 );

	// 5. The original changes those parts again, and an update keeps them.
	scenario( 'change', post, '2' );
	labWp( 'block', [
		'sitechorus',
		'sync',
		post,
		'--edition=de',
		'--update',
		'--source=wordpress-ai',
		'--yes',
		'--wait',
	] );
	await page.reload();
	await expect( page.locator( '.sc-head .sc-chip' ) ).toHaveText(
		'Needs a decision'
	);
	await expect( page.locator( '.sc-intro' ) ).toContainText(
		'2 parts need your decision below.'
	);
	await expect( page.locator( '.sc-part--decision' ) ).toHaveCount( 2 );
	await expectAccessibleAdmin( page );

	// 6. Alt+Down reaches the first decision: "Keep mine".
	await page.keyboard.press( 'Alt+ArrowDown' );
	const first = await focusedPart( page );
	const decision = page.locator( `[data-sitechorus-part="${ first }"]` );
	await expect( decision ).toContainText( 'Needs a decision' );
	await expect( decision ).toContainText( 'Original now' );
	await expect( decision ).toContainText( 'Your text' );
	await tabTo(
		page,
		decision.getByRole( 'button', { name: /^Keep mine/ } ),
		10
	);
	await page.keyboard.press( 'Enter' );
	await expect( page.locator( '[data-sitechorus-live]' ) ).toHaveText(
		'Kept your text.'
	);
	await expect( page.locator( 'nav.sc-chips' ) ).toContainText(
		'Needs a decision 1'
	);
	await expect( page.locator( '.sc-part--decision' ) ).toHaveCount( 1 );

	// The second decision: a new translation of the part, with a one-part run.
	await page.keyboard.press( 'Alt+ArrowDown' );
	const second = page.locator(
		`[data-sitechorus-part="${ await focusedPart( page ) }"]`
	);
	await expect( second ).toHaveClass( /sc-part--decision/ );
	await tabTo(
		page,
		second.getByRole( 'link', { name: /^Translate this part/ } ),
		10
	);
	await page.keyboard.press( 'Enter' );
	await expect( dialog( page ) ).toContainText(
		'One part of "Watering tomatoes properly" into German.'
	);
	const take = dialog( page ).getByRole( 'button', {
		name: 'Translate this part',
	} );
	await expect( take ).toBeEnabled( { timeout: 20_000 } );
	await expect(
		dialog( page ).locator( 'input[value="wordpress-ai"]' )
	).toBeChecked();
	await expectAccessibleAdmin( page );
	await tabTo( page, take, 30 );
	await page.keyboard.press( 'Enter' );
	runQueue( 'block' );
	await expect(
		dialog( page ).locator( '.sc-translate-lines li' )
	).toHaveCount( 1, { timeout: 20_000 } );
	const close = dialog( page )
		.locator( '.sc-dialog-foot' )
		.getByRole( 'button', { name: 'Close' } );
	await tabTo( page, close, 30 );
	await page.keyboard.press( 'Enter' );

	await expect( page.locator( 'nav.sc-chips' ) ).toContainText(
		'Needs a decision 0'
	);
	await expect( page.locator( '.sc-head .sc-chip' ) ).toHaveText(
		'Up to date'
	);
	await expect( page.locator( '.sc-intro' ) ).toContainText(
		'German is up to date.'
	);
	await expectAccessibleAdmin( page );
} );

test( 'both screens with a right-to-left translation', async ( { page } ) => {
	const ids = JSON.parse( scenario( 'translated', 'ar' ) );
	scenario( 'change', String( ids.post ), '1' );
	await logIn( page, 'block' );

	await page.goto( screen( 'compare', ids.post, 'ar' ) );
	await expect( page.locator( 'h1' ) ).toHaveAttribute( 'dir', 'rtl' );
	await expect( page.locator( '.sc-trans' ).first() ).toHaveAttribute(
		'dir',
		'rtl'
	);
	await expect( page.locator( '.sc-trans' ).first() ).toHaveAttribute(
		'lang',
		'ar'
	);
	await expect( page.locator( '.sc-orig' ).first() ).toHaveAttribute(
		'dir',
		'ltr'
	);
	// The screen itself is not mirrored: the original stays on the left.
	const original = await page.locator( '.sc-orig' ).first().boundingBox();
	const translation = await page.locator( '.sc-trans' ).first().boundingBox();
	expect( original.x ).toBeLessThan( translation.x );
	// Markers read left to right inside the Arabic text: "</1>", never "<1/>".
	const markers = page.locator( '.sc-trans[dir="rtl"] .sc-ph' );
	await expect( markers.first() ).toHaveAttribute( 'dir', 'ltr' );
	const closing = markers.filter( { hasText: '</1>' } ).first();
	expect(
		await closing.evaluate( ( chip ) => {
			const style = window.getComputedStyle( chip );
			return [ style.direction, style.unicodeBidi ];
		} )
	).toEqual( [ 'ltr', 'isolate' ] );
	// Its "<" is drawn left of its "/": the characters keep their order.
	expect(
		await closing.evaluate( ( chip ) => {
			const text = chip.firstChild;
			const range = document.createRange();
			range.setStart( text, 0 );
			range.setEnd( text, 1 );
			const open = range.getBoundingClientRect().x;
			range.setStart( text, 1 );
			range.setEnd( text, 2 );
			return open < range.getBoundingClientRect().x;
		} )
	).toBe( true );
	await expectAccessibleAdmin( page );

	const roots = row( page, 'Water the root area directly' );
	await tabTo( page, roots.locator( 'summary' ), 150 );
	await page.keyboard.press( 'Enter' );
	await expect( roots.locator( 'textarea' ) ).toHaveAttribute( 'dir', 'rtl' );
	await expect( roots.locator( 'textarea' ) ).toBeFocused();
	await typeOver( page, 'اسقِ الجذور فقط.' );
	await page.keyboard.press( 'Control+Enter' );
	await expect( page.locator( '[data-sitechorus-live]' ) ).toHaveText(
		SAVED
	);

	await page.goto( screen( 'changes', ids.post, 'ar' ) );
	await expect(
		page.locator( '.sc-change-grid > div[lang="ar"][dir="rtl"]' ).first()
	).toContainText( 'In Arabic now' );
	await expect(
		page.locator( '.sc-change-grid > div[lang="en"][dir="ltr"]' ).first()
	).toContainText( 'Before' );
	await expectAccessibleAdmin( page );
} );

test( 'a waiting update can be read on What changed before it is applied', async ( {
	page,
} ) => {
	const ids = JSON.parse( scenario( 'translated', 'de' ) );
	scenario( 'change', String( ids.post ), '1' );
	expect( scenario( 'waiting', String( ids.post ), 'de' ) ).toBe( 'waiting' );
	await logIn( page, 'block' );

	await page.goto( screen( 'changes', ids.post, 'de' ) );
	await expect( page.locator( '#sitechorus-pending' ) ).toContainText(
		'is waiting. German still shows the old text.'
	);

	// Each part of the update gets its fourth block: the prepared text, its changes marked.
	const after = page.locator( '[data-sitechorus-pending-text]' );
	await expect( after.first() ).toBeVisible();
	await expect( after.first() ).toContainText( 'In German after the update' );
	// Added words carry "added:" for screen readers.
	await expect( after.first() ).toContainText(
		/Gießen Sie .*morgens, nicht abends\./
	);
	await expect( after.first().locator( 'ins' ).first() ).toBeVisible();
	await expect( after.first() ).toHaveAttribute( 'lang', 'de' );
	const card = page
		.locator( '.sc-change', {
			has: page.locator( '[data-sitechorus-pending-text]' ),
		} )
		.first();
	await expect( card ).toContainText( 'In German now' );
	await expect( card ).toContainText( 'Before' );
	await expectAccessibleAdmin( page );

	// Discarding it leaves the translation as it is and the block goes.
	await page.getByRole( 'button', { name: 'Discard' } ).click();
	await expect( page.locator( '#sitechorus-pending' ) ).toHaveCount( 0 );
	await expect(
		page.locator( '[data-sitechorus-pending-text]' )
	).toHaveCount( 0 );
} );

test( 'an update without a new text needs one confirm and no translation source', async ( {
	page,
} ) => {
	const ids = JSON.parse( scenario( 'translated', 'de' ) );
	scenario( 'change', String( ids.post ), 'markup' );
	await logIn( page, 'block' );

	await page.goto( screen( 'changes', ids.post, 'de' ) );
	await expect( page.locator( '.sc-intro' ) ).toContainText(
		'changed the original, but none of its texts.'
	);
	const update = page
		.locator( '.sc-head' )
		.getByRole( 'link', { name: 'Update 1 part' } );
	await tabTo( page, update, 150 );
	await page.keyboard.press( 'Enter' );

	const confirm = page.getByRole( 'dialog', { name: 'Update German?' } );
	await expect( confirm ).toBeVisible();
	await expect( confirm ).toContainText(
		'Nothing has to be translated for this update, so it costs nothing.'
	);
	await expect( confirm ).toContainText(
		'Carry over 2 changes outside the texts'
	);
	await expectAccessibleAdmin( page );

	await confirm.getByRole( 'button', { name: 'Update' } ).press( 'Enter' );
	await expect( page.locator( '.notice-success' ) ).toContainText(
		'Updated German. Nothing had to be translated.'
	);
	await expect( page.locator( '.sc-head .sc-chip' ) ).toHaveText(
		'Up to date'
	);
	const german = labWp( 'block', [
		'post',
		'get',
		String( ids.translation ),
		'--field=post_content',
	] );
	expect( german ).toContain(
		'<a href="https://garden.example/lawn-mulch">Mulch aus Rasenschnitt</a>'
	);
	expect( german ).toContain( '<hr class="wp-block-separator' );
} );
