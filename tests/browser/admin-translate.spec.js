/**
 * The life cycle of a run on the bilingual block lab, with WordPress AI
 * backed by the tests' fake AI client (tools/lab/fake-ai-client.php):
 * translating three posts from Translations in the Translate dialog,
 * sending a run to the background and following it under Jobs, and a
 * failed item retried from the Job screen, and a run where one part fails
 * (the dialog, the Jobs list and side by side say so). Each path once with the
 * keyboard only and once with clicks and axe on every state. The runs are
 * worked through with WP-CLI, as Action Scheduler would.
 */
const { test, expect } = require( '@playwright/test' );
const {
	expectAccessibleAdmin,
	holdRuns,
	imageItems,
	labWp,
	logIn,
	queueAiAnswers,
	rowPost,
	runQueue,
	screenshot,
	screenshotsWanted,
	shiftTabTo,
	site,
	tabTo,
} = require( './support' );

test.describe.configure( { timeout: 480_000 } );

// Runs wait until a test works them, so every state can be checked.
test.beforeAll( () => holdRuns( 'block', true ) );
test.afterAll( () => holdRuns( 'block', false ) );

// Posts still missing in French, the lab's hidden language.
const MISSING_IN_FRENCH =
	'/wp-admin/admin.php?page=sitechorus-translations&edition=fr&status=missing&type=post%3Apost';

/**
 * The Translate dialog.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {import('@playwright/test').Locator} The dialog.
 */
function dialog( page ) {
	return page.locator( '.components-modal__frame.sitechorus-translate' );
}

/**
 * The dialog's primary button once the estimate is on screen.
 *
 * @param {import('@playwright/test').Page} page  Page.
 * @param {RegExp}                          label Its label.
 * @return {Promise<import('@playwright/test').Locator>} The button.
 */
async function estimated( page, label ) {
	const button = dialog( page ).getByRole( 'button', { name: label } );
	await expect( button ).toBeEnabled( { timeout: 20_000 } );
	await expect(
		dialog( page ).locator( '[data-sitechorus-estimate]' )
	).toContainText( 'Runs with your key' );
	await expect(
		dialog( page ).locator( 'input[value="wordpress-ai"]' )
	).toBeChecked();
	return button;
}

/**
 * Waits until the dialog lists finished items.
 *
 * @param {import('@playwright/test').Page} page  Page.
 * @param {number}                          count Lines.
 */
async function finished( page, count ) {
	runQueue( 'block' );
	await expect(
		dialog( page ).locator( '.sc-translate-lines li' )
	).toHaveCount( count, { timeout: 20_000 } );
	await expect(
		dialog( page ).locator( '.sc-translate-lines li' ).first()
	).toContainText( /^Done: .+ · Open/ );
}

/**
 * The sentence of the images that come along with the selected posts.
 *
 * @param {number} images Images.
 * @return {string} Sentence.
 */
function imagesAlong( images ) {
	return `Also the texts of ${ images } image${
		images === 1 ? '' : 's'
	} these posts use.`;
}

/**
 * What a run translates while it works, with the images that come along:
 * "3 posts and 2 images".
 *
 * @param {string} posts  The posts, such as "3 posts".
 * @param {number} images Images.
 * @return {string} Phrase.
 */
function withImages( posts, images ) {
	return images > 0
		? `${ posts } and ${ images } image${ images === 1 ? '' : 's' }`
		: posts;
}

/**
 * The items of a run of the checked rows into French: the posts, and the
 * images they bring along.
 *
 * @param {import('@playwright/test').Locator} boxes The rows' checkboxes.
 * @param {number}                             count Rows checked from the top.
 * @return {Promise<{items: number, images: number}>} Counts.
 */
async function checkedItems( boxes, count ) {
	const ids = [];
	for ( let index = 0; index < count; index++ ) {
		ids.push( await rowPost( boxes.nth( index ) ) );
	}
	const images = imageItems( 'block', ids, 'fr' ).total;
	return { items: count + images, images };
}

/**
 * The first row's French chip ("Missing"), with the items a run of that
 * post into French has: the post, and the images it brings along.
 *
 * @param {import('@playwright/test').Page} page Page on the list of posts missing in French.
 * @return {Promise<{chip: import('@playwright/test').Locator, items: number, images: number, counted: string}>} The chip, the items, the images among them and "1 item" or "2 items".
 */
async function firstMissing( page ) {
	const row = page.locator( 'tr[data-sitechorus-row]' ).first();
	const images = imageItems(
		'block',
		[ await rowPost( row.locator( 'input[name="rows[]"]' ) ) ],
		'fr'
	).total;
	const items = 1 + images;

	return {
		chip: row.locator( 'a.sc-chip[href*="editions=fr"]' ),
		items,
		images,
		counted: `${ items } item${ items === 1 ? '' : 's' }`,
	};
}

test( 'translate three posts from Translations with the keyboard only', async ( {
	page,
} ) => {
	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( MISSING_IN_FRENCH ) );

	const boxes = page.locator( 'input[name="rows[]"]' );
	const bar = page.locator( '[data-sitechorus-bulk-bar]' );
	await expect( bar ).toBeHidden();
	for ( let index = 0; index < 3; index++ ) {
		await tabTo( page, boxes.nth( index ), 120 );
		await page.keyboard.press( 'Space' );
	}
	await expect( bar ).toBeVisible();
	await expect( bar ).toContainText( '3 checked' );
	// The posts bring the images they show along: items of the run, but the
	// heading and the button count the posts that were selected.
	const { items, images } = await checkedItems( boxes, 3 );

	// The bulk bar sits above the table.
	const select = page.locator( '#sitechorus-bulk' );
	await shiftTabTo( page, select, 200 );
	await page.keyboard.press( 'ArrowDown' );
	await expect( select ).toHaveValue( 'translate' );
	const apply = bar.getByRole( 'button', { name: 'Apply' } );
	await tabTo( page, apply, 5 );
	await page.keyboard.press( 'Enter' );

	await expect( dialog( page ) ).toBeVisible();
	const translate = await estimated( page, /^Translate 3 posts$/ );
	await expect( dialog( page ).locator( '.sc-translate-what' ) ).toHaveText(
		'3 posts into French.'
	);
	// The estimate counts the posts; the images they bring along have a sentence of their own.
	await expect(
		dialog( page ).locator( '[data-sitechorus-estimate]' )
	).toContainText( '3 posts, about' );
	if ( images > 0 ) {
		await expect(
			dialog( page ).locator( '.sc-translate-images' )
		).toHaveText( imagesAlong( images ) );
	}
	await expect( dialog( page ) ).toContainText(
		'Translations are published right away. French is hidden, so only you see them.'
	);
	await tabTo( page, translate, 30 );
	await page.keyboard.press( 'Enter' );
	await expect( dialog( page ) ).toContainText(
		new RegExp(
			`Translating ${ withImages(
				'3 posts',
				images
			) } into French\\. \\d+ of ${ items } done\\.`
		)
	);

	await finished( page, items );
	const close = dialog( page )
		.locator( '.sc-dialog-foot' )
		.getByRole( 'button', { name: 'Close' } );
	await tabTo( page, close, 30 );
	await page.keyboard.press( 'Enter' );
	// The list behind the dialog reloads with the run's result; the focus moves to the notice that reports it.
	const result = page.locator( '[data-sitechorus-run-result]' );
	await expect( result ).toBeFocused( { timeout: 20_000 } );
	await expect( result ).toContainText( `${ items } of ${ items } done.` );
	await expect( dialog( page ) ).toHaveCount( 0 );
} );

test( 'translate three posts from Translations with axe on every state', async ( {
	page,
} ) => {
	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( MISSING_IN_FRENCH ) );
	await expectAccessibleAdmin( page );

	const boxes = page.locator( 'input[name="rows[]"]' );
	await boxes.nth( 0 ).check();
	await boxes.nth( 2 ).click( { modifiers: [ 'Shift' ] } );
	await expect( boxes.nth( 1 ) ).toBeChecked();
	const { items, images } = await checkedItems( boxes, 3 );
	await page.locator( '#sitechorus-bulk' ).selectOption( 'translate' );
	await page
		.locator( '[data-sitechorus-bulk-bar]' )
		.getByRole( 'button', { name: 'Apply' } )
		.click();

	// The heading and the button count what was selected, whatever the source.
	const heading = dialog( page ).locator( '.sc-translate-what' );
	const translate = await estimated( page, /^Translate 3 posts$/ );
	await expect( heading ).toHaveText( '3 posts into French.' );
	if ( images > 0 ) {
		await expect(
			dialog( page ).locator( '.sc-translate-images' )
		).toHaveText( imagesAlong( images ) );
	}
	await expectAccessibleAdmin( page );

	// Another source re-estimates; By hand copies the posts and takes no images.
	await dialog( page ).locator( 'input[value="manual"]' ).check();
	await expect(
		dialog( page ).getByRole( 'button', { name: 'Copy 3 posts' } )
	).toBeEnabled();
	await expect( dialog( page ) ).toContainText( 'Nothing is sent anywhere.' );
	await expect( heading ).toHaveText( '3 posts into French.' );
	await expect( dialog( page ) ).not.toContainText( 'Also the texts of' );
	await dialog( page ).locator( 'input[value="wordpress-ai"]' ).check();
	await expect( translate ).toBeEnabled( { timeout: 20_000 } );
	await expect( heading ).toHaveText( '3 posts into French.' );

	// The list's counts before the run.
	const missing = page.locator( '.sc-chips a', { hasText: 'Missing' } );
	const before = Number(
		( await missing.locator( 'b' ).textContent() ).replace( /\D/g, '' )
	);

	await translate.click();
	await expect(
		dialog( page ).locator( '[data-sitechorus-progress]' )
	).toBeVisible();
	await expectAccessibleAdmin( page );
	await finished( page, items );
	await expectAccessibleAdmin( page );
	await page.evaluate( () => window.scrollTo( 0, 120 ) );
	await dialog( page )
		.locator( '.sc-dialog-foot' )
		.getByRole( 'button', { name: 'Close' } )
		.click();

	// The screen behind the closed dialog is current: same filter, new counts, the result in a notice.
	await expect( page.locator( '[data-sitechorus-run-result]' ) ).toBeFocused(
		{ timeout: 20_000 }
	);
	await expect( page ).toHaveURL( /status=missing&type=post%3Apost/ );
	await expect( missing.locator( 'b' ) ).toHaveText( String( before - 3 ) );
	await expectAccessibleAdmin( page );

	// The rows are translated now; Translations says so.
	await page.goto(
		site( 'block' ).at(
			'/wp-admin/admin.php?page=sitechorus-translations&edition=fr&status=up_to_date'
		)
	);
	await expect( page.locator( 'tr[data-sitechorus-row]' ) ).not.toHaveCount(
		0
	);
	await expectAccessibleAdmin( page );
} );

test( 'Translations keeps its filter after a bulk action, and select all offers everything that matches', async ( {
	page,
} ) => {
	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( MISSING_IN_FRENCH + '&search=e' ) );

	// The header's checkbox checks the page; "Select all … that match" appears when the filter lists more.
	const boxes = page.locator( 'input[name="rows[]"]' );
	await page.locator( '[data-sitechorus-select-page]' ).check();
	const rows = await boxes.count();
	for ( let index = 0; index < rows; index++ ) {
		await expect( boxes.nth( index ) ).toBeChecked();
	}

	// Leave the first row untranslated through the bulk action, then come back to the same list.
	await page.locator( '[data-sitechorus-select-page]' ).uncheck();
	await expect( boxes.nth( rows - 1 ) ).not.toBeChecked();
	await boxes.first().check();
	const title = await page
		.locator( 'tr[data-sitechorus-row]' )
		.first()
		.locator( '.sc-title-cell a.sc-strong' )
		.textContent();
	await page.locator( '#sitechorus-bulk' ).selectOption( 'leave' );
	await page
		.locator( '[data-sitechorus-bulk-bar]' )
		.getByRole( 'button', { name: 'Apply' } )
		.click();
	const confirm = page.locator( 'dialog.sitechorus-dialog[open]' );
	await expect( confirm ).toContainText(
		'Leave 1 item untranslated in French?'
	);
	await expectAccessibleAdmin( page );
	await confirm
		.getByRole( 'button', { name: 'Leave 1 untranslated' } )
		.click();

	await expect( page.locator( '.notice-success' ) ).toContainText(
		'Left 1 item untranslated in French.'
	);
	await expect( page ).toHaveURL( /status=missing/ );
	await expect( page ).toHaveURL( /type=post%3Apost/ );
	await expect( page ).toHaveURL( /search=e/ );
	await expect( page.getByLabel( 'Search titles' ) ).toHaveValue( 'e' );
	await expect(
		page.locator( '.sc-chips a[aria-current="true"]' )
	).toContainText( 'Missing' );
	await expect(
		page.locator( '.sc-title-cell', { hasText: title } )
	).toHaveCount( 0 );
	await expectAccessibleAdmin( page );

	// It shows under its own chip, and "Translate after all" brings it back.
	await page
		.locator( '.sc-chips a', { hasText: 'Left untranslated' } )
		.click();
	const row = page.locator( 'tr[data-sitechorus-row]', { hasText: title } );
	await expect( row ).toContainText( 'Left in English on purpose' );
	await row.getByRole( 'link', { name: /Translate after all/ } ).click();
	// In the dialog, or on its page when the click came before the script was ready.
	await page.getByRole( 'button', { name: 'Translate 1 after all' } ).click();
	await expect( page.locator( '.notice-success' ) ).toContainText(
		'1 item is missing in French again'
	);
} );

test( 'a run in the background, followed under Jobs, with the keyboard only', async ( {
	page,
} ) => {
	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( MISSING_IN_FRENCH ) );

	// The post brings the images it shows along: items of the run, which the
	// Job screen counts. The dialog's button counts the post, and the line of
	// a run that works names the images beside it.
	const { chip: missing, counted, images } = await firstMissing( page );
	await tabTo( page, missing, 200 );
	await page.keyboard.press( 'Enter' );
	const translate = await estimated( page, /^Translate 1 post$/ );
	await tabTo( page, translate, 30 );
	await page.keyboard.press( 'Enter' );

	const background = dialog( page ).getByRole( 'button', {
		name: 'Run in the background',
	} );
	await expect( background ).toBeEnabled( { timeout: 60_000 } );
	await tabTo( page, background, 30 );
	await page.keyboard.press( 'Enter' );
	await expect( dialog( page ) ).toHaveCount( 0 );
	const notice = page.locator( '.notice-info.sitechorus-notice' );
	await expect( notice ).toContainText(
		`Translating ${ withImages( '1 post', images ) }. Follow it under Jobs.`
	);

	await tabTo(
		page,
		notice.getByRole( 'link', { name: 'Follow it under Jobs' } ),
		// From the bulk bar through every row and the admin menu to the
		// notice; the list grows with the posts earlier specs add.
		500
	);
	await Promise.all( [
		page.waitForURL( /page=sitechorus-jobs&job=/ ),
		page.keyboard.press( 'Enter' ),
	] );
	await expect( page.locator( '.sc-head' ) ).toContainText(
		/Waiting to start|Running/
	);

	// The Job screen follows the run by itself.
	runQueue( 'block' );
	await expect( page.locator( '.sc-head .sc-chip' ) ).toHaveText( 'Done', {
		timeout: 20_000,
	} );
	await expect( page.locator( '.sc-intro' ) ).toContainText(
		new RegExp( `Done in .*\\. ${ counted } translated\\.` )
	);

	await page.goto(
		site( 'block' ).at( '/wp-admin/admin.php?page=sitechorus-jobs' )
	);
	// A run of one post is titled by the post.
	await expect( page.locator( 'table.sc-table' ) ).toContainText(
		/"[^"]+" into French with WordPress AI/
	);
} );

test( 'a run in the background, followed under Jobs, with axe', async ( {
	page,
} ) => {
	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( MISSING_IN_FRENCH ) );
	const { chip, items } = await firstMissing( page );
	await chip.click();
	const translate = await estimated( page, /^Translate 1 post$/ );
	await translate.click();
	await dialog( page )
		.getByRole( 'button', { name: 'Run in the background' } )
		.click();
	// Pressed while the run starts, the dialog closes once the start answers.
	await expect( dialog( page ) ).toHaveCount( 0 );
	await expectAccessibleAdmin( page );

	// The row says Translating while the run waits.
	await page.reload();
	await expect( page.locator( '.sc-chip--busy' ).first() ).toContainText(
		'Translating'
	);
	await expectAccessibleAdmin( page );

	await page.goto(
		site( 'block' ).at(
			'/wp-admin/admin.php?page=sitechorus-jobs&status=running'
		)
	);
	await expect( page.locator( 'table.sc-table' ) ).toContainText(
		`0 of ${ items }`
	);
	await expectAccessibleAdmin( page );
	await page.locator( 'table.sc-table a.sc-strong' ).first().click();
	await expectAccessibleAdmin( page );

	runQueue( 'block' );
	await expect( page.locator( '.sc-head .sc-chip' ) ).toHaveText( 'Done', {
		timeout: 20_000,
	} );
	await expectAccessibleAdmin( page );
} );

/**
 * Starts a run of one missing post that fails (the fake client answers
 * with an error) and opens its Job screen.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function failedRun( page ) {
	queueAiAnswers( 'block', [ 'http_error' ] );
	await page.goto( site( 'block' ).at( MISSING_IN_FRENCH ) );
	// A post that brings no image along: runs of posts fill their images'
	// empty texts as items of their own, and this run is about one item.
	const rows = page.locator( 'tr[data-sitechorus-row]' );
	const ids = [];
	for ( let index = 0; index < ( await rows.count() ); index++ ) {
		ids.push(
			await rowPost( rows.nth( index ).locator( 'input[name="rows[]"]' ) )
		);
	}
	const images = imageItems( 'block', ids, 'fr' ).each;
	const row = rows.nth( ids.findIndex( ( id ) => ! images[ id ] ) );
	await row.locator( 'a.sc-chip[href*="editions=fr"]' ).click();
	await ( await estimated( page, /^Translate 1 post$/ ) ).click();
	await dialog( page )
		.getByRole( 'button', { name: 'Run in the background' } )
		.click();
	await expect( dialog( page ) ).toHaveCount( 0 );
	runQueue( 'block' );
	await Promise.all( [
		page.waitForURL( /page=sitechorus-jobs&job=/ ),
		page.getByRole( 'link', { name: 'Follow it under Jobs' } ).click(),
	] );
	await expect( page.locator( '.sc-head .sc-chip' ) ).toHaveText( 'Failed' );
	await expect( page.locator( '#sitechorus-failed-title' ) ).toBeVisible();
}

test( 'fail one item and retry it with the keyboard only', async ( {
	page,
} ) => {
	await logIn( page, 'block' );
	await failedRun( page );

	await expect( page.locator( 'table.sc-table' ) ).toContainText( 'Failed' );
	await expect( page.locator( '.sc-card--bad' ) ).toContainText(
		'1 item failed.'
	);

	const retry = page.getByRole( 'link', { name: 'Retry 1 failed item' } );
	await tabTo( page, retry, 200 );
	await page.keyboard.press( 'Enter' );
	await expect( dialog( page ) ).toContainText(
		'1 failed item, in the languages it was translated into.'
	);
	const translate = await estimated( page, /^Translate 1 post$/ );
	await tabTo( page, translate, 30 );
	await page.keyboard.press( 'Enter' );
	await finished( page, 1 );
	await expect(
		dialog( page ).getByRole( 'link', { name: 'Open the run' } )
	).toBeVisible();
	await page.keyboard.press( 'Escape' );
	await expect( dialog( page ) ).toHaveCount( 0 );
	// The Job screen behind it is current: the result in a focused notice,
	// and the item no longer offers a retry because a later run translated it.
	await expect( page.locator( '[data-sitechorus-run-result]' ) ).toBeFocused(
		{ timeout: 20_000 }
	);
	await expect( page.locator( 'table.sc-table' ) ).toContainText(
		'A later run translated it.'
	);
	await expect( retry ).toHaveCount( 0 );

	// The old run stays as it was.
	await page.reload();
	await expect( page.locator( '.sc-head .sc-chip' ) ).toHaveText( 'Failed' );
} );

test( 'fail one item and retry it with axe', async ( { page } ) => {
	await logIn( page, 'block' );
	await failedRun( page );
	await expectAccessibleAdmin( page );

	await page.getByRole( 'link', { name: 'Retry 1 failed item' } ).click();
	await ( await estimated( page, /^Translate 1 post$/ ) ).click();
	await expectAccessibleAdmin( page );
	await finished( page, 1 );
	await expectAccessibleAdmin( page );
	await dialog( page ).getByRole( 'link', { name: 'Open the run' } ).click();
	await expect( page.locator( '.sc-head .sc-chip' ) ).toHaveText( 'Done' );
	await expectAccessibleAdmin( page );
} );

test( 'a part that fails says so in the dialog, the Jobs list and side by side', async ( {
	page,
} ) => {
	const post = ( title, content ) =>
		labWp( 'block', [
			'post',
			'create',
			`--post_title=${ title }`,
			`--post_content=${ content }`,
			'--post_status=publish',
			'--porcelain',
		] ).trim();
	const linked = post(
		'Mulching the beds',
		'<!-- wp:paragraph --><p>Read the <a href="https://garden.example/mulch">mulch guide</a> first.</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>Water the beds in the morning.</p><!-- /wp:paragraph -->'
	);
	const plain = post(
		'Sowing the beans',
		'<!-- wp:paragraph --><p>Sow the beans in May.</p><!-- /wp:paragraph -->'
	);

	try {
		// The fake client drops the link markers of the first call's parts.
		queueAiAnswers( 'block', [ 'drop_placeholders' ] );
		await logIn( page, 'block' );
		await page.goto( site( 'block' ).at( MISSING_IN_FRENCH ) );
		await page.evaluate(
			( ids ) =>
				window.sitechorus.translate.open( {
					selection: {
						objects: ids.map( ( id ) => ( {
							kind: 'post',
							id: Number( id ),
						} ) ),
					},
					editions: [ 'fr' ],
				} ),
			[ linked, plain ]
		);
		await ( await estimated( page, /^Translate 2 posts$/ ) ).click();
		runQueue( 'block' );
		await expect( dialog( page ) ).toContainText(
			'1 of 2 done, 1 failed.',
			{ timeout: 20_000 }
		);
		// The bar shows what worked and what failed in two tones, never all red.
		const bar = dialog( page ).getByRole( 'progressbar' );
		await expect( bar.locator( 'i' ).first() ).toHaveAttribute(
			'style',
			/width: 50%/
		);
		await expect( bar.locator( '.sc-progress-failed' ) ).toHaveAttribute(
			'style',
			/width: 50%/
		);
		const failed = dialog( page ).locator( '.sc-translate-failed' );
		await expect( failed ).toContainText(
			'Saved as a draft because 1 part could not be translated.'
		);
		await expect(
			failed.getByRole( 'button', { name: /^Retry/ } )
		).toBeVisible();
		await expectAccessibleAdmin( page );
		if ( screenshotsWanted() ) {
			await screenshot( page, 'translate-failed-part' );
		}
		await page.keyboard.press( 'Escape' );
		// Closing the dialog after a run reloads the screen behind it with
		// the result. Wait for that page, or on a busy machine the reload can
		// land after the next one.
		await expect(
			page.locator( '[data-sitechorus-run-result]' )
		).toContainText( '1 of 2 done, 1 failed.', { timeout: 20_000 } );

		// The Jobs list never reads "Done" for it: its chip says what failed, in the problem colour.
		await page.goto(
			site( 'block' ).at(
				'/wp-admin/admin.php?page=sitechorus-jobs&status=failed'
			)
		);
		const row = page
			.locator( 'table.sc-table tr', {
				hasText: '1 of 2 done, 1 failed.',
			} )
			.first();
		await expect( row ).toBeVisible();
		await expect( row.locator( '.sc-chip' ) ).toHaveText( '1 failed' );
		await expect( row.locator( '.sc-chip' ) ).toHaveClass( /sc-chip--bad/ );
		await expect( row.locator( '.sc-progress-failed' ) ).toBeVisible();
		await expectAccessibleAdmin( page );
		if ( screenshotsWanted() ) {
			await screenshot( page, 'jobs-failed-part' );
		}

		// So does the run's own page, with a plural for each of its numbers.
		await row.getByRole( 'link' ).first().click();
		await expect( page.locator( '.sc-head .sc-chip' ) ).toHaveText(
			'1 failed'
		);
		await expect( page.locator( '.sc-head .sc-chip' ) ).toHaveClass(
			/sc-chip--bad/
		);
		await expect( page.locator( '.sc-intro' ) ).toContainText(
			'1 item translated, 1 failed.'
		);
		await expectAccessibleAdmin( page );
		if ( screenshotsWanted() ) {
			await screenshot( page, 'job-failed-part' );
		}

		// Side by side names the part, and offers Retry there too.
		await page.goto(
			site( 'block' ).at(
				`/wp-admin/admin.php?page=sitechorus-compare&kind=post&id=${ linked }&edition=fr`
			)
		);
		await expect( page.locator( '.sitechorus-admin' ) ).toContainText(
			'This part could not be translated.'
		);
		await expect( page.locator( '.sitechorus-admin' ) ).toContainText(
			'The last run could not translate 1 part.'
		);
		await expect( page.locator( '.sitechorus-admin' ) ).not.toContainText(
			'changed the original on'
		);
		await expectAccessibleAdmin( page );
		if ( screenshotsWanted() ) {
			await screenshot( page, 'compare-failed-part' );
		}
	} finally {
		for ( const id of [ linked, plain ] ) {
			const translations = labWp( 'block', [
				'eval',
				`$m = ( new SiteChorus\\Sync\\Sync() )->member_for( ${ id }, "fr" ); echo $m ? $m->ref->id : "";`,
			] ).trim();
			labWp( 'block', [
				'post',
				'delete',
				id,
				...( translations ? [ translations ] : [] ),
				'--force',
			] );
		}
	}
} );

test( 'translations made from another translation are named with the way to update them, and updated from there', async ( {
	page,
} ) => {
	// Two English posts, their German versions, and French versions made from the German ones, which changed since; one post is not translated yet.
	const { chains, tea } = JSON.parse(
		labWp( 'block', [
			'eval',
			`$chains = array();
			foreach ( array( 'Rhubarb cake', 'Rhubarb crumble' ) as $title ) {
				$english = wp_insert_post( array( 'post_title' => $title, 'post_status' => 'publish', 'post_content' => '<!-- wp:paragraph --><p>Peel the stalks.</p><!-- /wp:paragraph -->' ) );
				$copier  = new SiteChorus\\Content\\PostCopier();
				$german  = $copier->copy( SiteChorus\\Security\\Actor::system(), $english, 'de', 'publish' )['post_id'];
				$french  = $copier->copy( SiteChorus\\Security\\Actor::system(), $german, 'fr', 'publish' )['post_id'];
				wp_update_post( array( 'ID' => $german, 'post_content' => '<!-- wp:paragraph --><p>Junge Stangen nicht schälen.</p><!-- /wp:paragraph -->' ) );
				$chains[] = array( 'english' => $english, 'german' => $german, 'french' => $french );
			}
			$tea = wp_insert_post( array( 'post_title' => 'Rhubarb tea', 'post_status' => 'publish', 'post_content' => '<!-- wp:paragraph --><p>Pour and wait.</p><!-- /wp:paragraph -->' ) );
			echo wp_json_encode( compact( 'chains', 'tea' ) );`,
		] )
	);
	const posts = [
		...chains.flatMap( ( chain ) => Object.values( chain ) ),
		tea,
	];
	const sentence =
		'2 French translations were made from German. Update them from their German pages.';

	try {
		await logIn( page, 'block' );
		await page.goto(
			site( 'block' ).at(
				'/wp-admin/admin.php?page=sitechorus-translations&edition=fr&status=outdated&search=Rhubarb'
			)
		);
		await expect( page.locator( 'tr[data-sitechorus-row]' ) ).toHaveCount(
			2
		);
		await page
			.locator( '.sc-head' )
			.getByRole( 'link', { name: 'Translate…' } )
			.click();

		// The dialog has nothing to start, and says why and where to go.
		const line = dialog( page ).locator( '[data-sitechorus-indirect]' );
		await expect( line ).toContainText( sentence, { timeout: 20_000 } );
		await expect( dialog( page ) ).not.toContainText(
			'Nothing to translate'
		);
		await expect(
			dialog( page ).getByRole( 'button', {
				name: 'Update',
				exact: true,
			} )
		).toBeDisabled();
		await expect(
			dialog( page ).locator( '[data-sitechorus-estimate]' )
		).toHaveCount( 0 );
		for ( const width of [ 390, 768, 1440 ] ) {
			await page.setViewportSize( { width, height: 900 } );
			await expectAccessibleAdmin( page );
			if ( screenshotsWanted() ) {
				await screenshot( page, `translate-indirect-${ width }` );
			}
		}

		// The link lists exactly these two.
		await line
			.getByRole( 'link', { name: 'Review these translations' } )
			.click();
		await expect( page.locator( '.sc-list-extras' ) ).toContainText(
			'This list shows only the pages you came to review.'
		);
		const rows = page.locator( 'tr[data-sitechorus-row]' );
		await expect( rows ).toHaveCount( 2 );
		await expectAccessibleAdmin( page );
		if ( screenshotsWanted() ) {
			await screenshot( page, 'translations-indirect' );
		}

		// Its chip opens What changed against the German page, which updates it.
		await rows
			.filter( { hasText: 'Rhubarb cake' } )
			.getByRole( 'link', { name: /^Outdated/ } )
			.click();
		await expect( page.locator( '.sitechorus-admin' ) ).toContainText(
			'Junge Stangen nicht schälen.'
		);
		await expectAccessibleAdmin( page );
		if ( screenshotsWanted() ) {
			await screenshot( page, 'changes-indirect' );
		}
		await page.getByRole( 'link', { name: /^Update 1 part/ } ).click();
		await dialog( page )
			.getByRole( 'button', { name: 'Update 1 post' } )
			.click( { timeout: 20_000 } );
		await finished( page, 1 );
		expect(
			labWp( 'block', [
				'post',
				'get',
				String( chains[ 0 ].french ),
				'--field=post_content',
			] )
		).toContain( 'DE Junge Stangen nicht schälen.' );

		// A run over the English posts translates the new one and names the one that is left, also on its own page.
		const { job } = JSON.parse(
			labWp( 'block', [
				'sitechorus',
				'translate',
				...chains.map( ( chain ) => String( chain.english ) ),
				String( tea ),
				'--edition=fr',
				'--source=wordpress-ai',
				'--yes',
				'--wait',
			] )
		);
		posts.push(
			job.items.find( ( item ) => item.object.id === tea ).translation
		);
		expect( job.estimate.indirect_left_out ).toMatchObject( {
			count: 1,
			items: [
				{
					translation: chains[ 1 ].french,
					source: chains[ 1 ].german,
				},
			],
		} );
		await page.goto(
			site( 'block' ).at(
				`/wp-admin/admin.php?page=sitechorus-jobs&job=${ job.id }`
			)
		);
		await expect(
			page.locator( '[data-sitechorus-indirect]' )
		).toContainText(
			'1 French translation was made from German. Update it from its German page. Review this translation'
		);
		await expectAccessibleAdmin( page );
		if ( screenshotsWanted() ) {
			await screenshot( page, 'job-indirect' );
		}
	} finally {
		labWp( 'block', [
			'post',
			'delete',
			...posts.map( String ),
			'--force',
		] );
	}
} );
