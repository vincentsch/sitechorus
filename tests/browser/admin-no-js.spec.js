/**
 * The Overview and Languages flows with JavaScript turned off (the
 * `chromium-no-js` project): every dialog is its `view=` page, the language
 * search is a filter form, reordering uses "Move up" and "Move down", and
 * every change is a form that posts and comes back with its notice. On the
 * block lab: Translations with its filter form and bulk form, the Translate
 * page (the estimate first, then the start and the redirect to the run),
 * the Job screen with Refresh, and Jobs. Side by side and What changed:
 * no keyboard help (it is the script's), saving a part (and a lost marker
 * refused under it, its sentence shown once), a decision kept, a
 * new translation of a part through the Translate page, marking as up to
 * date, and applying an update waiting under "Save updates as drafts".
 * Every test here is tagged `@no-js` in its title, which the project runs.
 */
const path = require( 'path' );
const { test, expect } = require( '@playwright/test' );
// Axe needs scripts in the page; the same markup is checked with axe in
// admin-first-run.spec.js.
const {
	imageItems,
	labWp,
	logIn,
	resetPlainLab,
	rowPost,
	runQueue,
	site,
} = require( './support' );

test.describe.configure( { timeout: 480_000 } );

/**
 * Clicks and waits for the address.
 *
 * @param {import('@playwright/test').Page}    page    Page.
 * @param {import('@playwright/test').Locator} target  What to click.
 * @param {RegExp}                             address Where the page goes.
 */
async function go( page, target, address ) {
	await Promise.all( [ page.waitForURL( address ), target.click() ] );
}

/**
 * Expects the footer of a dialog page to keep Cancel and its primary
 * button on one row, under the note, at 390 px and at the page's width.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function expectFooterButtonsTogether( page ) {
	const size = page.viewportSize();
	for ( const width of [ 390, size.width ] ) {
		await page.setViewportSize( { width, height: size.height } );
		const foot = page.locator( '.sc-dialog-page .sc-dialog-foot' );
		const cancel = await foot
			.getByRole( 'link', { name: 'Cancel' } )
			.boundingBox();
		const primary = await foot.locator( '.button-primary' ).boundingBox();
		expect( Math.round( primary.y ), `${ width } px` ).toBe(
			Math.round( cancel.y )
		);
		// A source that sends nothing anywhere has no note.
		const note = foot.locator( '.sc-grow' );
		if ( await note.count() ) {
			const box = await note.boundingBox();
			expect( cancel.y, `${ width } px` ).toBeGreaterThan(
				box.y + box.height - 1
			);
		}
	}
	await page.setViewportSize( size );
}

test( 'first run and the Languages screen without JavaScript @no-js', async ( {
	page,
} ) => {
	resetPlainLab();
	await logIn( page, 'plain' );

	await page.goto( site( 'plain' ).at( '/wp-admin/plugins.php' ) );
	await go(
		page,
		page.locator( '#activate-sitechorus' ),
		/plugins\.php\?(.*&)?activate=true/
	);
	await go(
		page,
		page
			.locator( '.sitechorus-welcome' )
			.getByRole( 'link', { name: 'Get started' } ),
		/page=sitechorus(&|$)/
	);
	await expect( page.locator( '.sc-sub' ) ).toHaveText(
		'0 of 4 steps done.'
	);

	// The add dialog is a page.
	const steps = page.locator( 'ol.sc-steps' );
	await go(
		page,
		steps.getByRole( 'link', { name: 'Add a language' } ),
		/view=add/
	);
	await expect(
		page.locator( '[data-sitechorus-dialog-body]' )
	).toBeVisible();
	await page.getByLabel( 'Search languages' ).fill( 'eng' );
	await go( page, page.getByRole( 'button', { name: 'Filter' } ), /q=eng/ );
	await expect(
		page.locator( 'input[name="language"][value="fr"]' )
	).toHaveCount( 0 );
	await page.locator( 'input[name="language"][value="en"]' ).check();
	// Without JavaScript the address choice is always open.
	await expect(
		page.getByRole( 'textbox', { name: 'Prefix' } )
	).toBeVisible();
	// The note takes its own line, and the buttons stay together under it.
	await expectFooterButtonsTogether( page );
	await go(
		page,
		page.getByRole( 'button', { name: 'Add the language' } ),
		/notice=added/
	);
	await expect( page.locator( '.notice-success' ) ).toContainText(
		'Added English. It stays hidden until you make it live.'
	);

	await go(
		page,
		steps.getByRole( 'button', { name: 'I will translate by hand' } ),
		/notice=by_hand/
	);
	// Translating by hand changes step 2; only a published page finishes it.
	await expect( page.locator( '.sc-sub' ) ).toHaveText(
		'1 of 4 steps done.'
	);
	await expect( steps ).toContainText(
		'You translate by hand. Copy a page into English from Translations or the editor, translate it and publish it.'
	);
	await expect(
		steps.getByRole( 'link', { name: 'Open Translations' } )
	).toHaveAttribute( 'href', /edition=en&status=missing/ );
	const published = labWp( 'plain', [
		'eval',
		'$post = get_posts( array( "post_type" => "page", "numberposts" => 1 ) )[0]; echo ( new SiteChorus\\Content\\PostCopier() )->copy( SiteChorus\\Security\\Actor::user( get_user_by( "login", "admin" )->ID ), $post->ID, "en", "publish" )["post_id"];',
	] ).trim();
	await page.reload();
	// One published page does not finish step 2 while others are missing,
	// but the switcher and Go live can be used from the first page.
	await expect( page.locator( '.sc-sub' ) ).toHaveText(
		'1 of 4 steps done.'
	);
	await go(
		page,
		steps.getByRole( 'button', { name: 'Add to the header' } ),
		/notice=placed_header/
	);
	await expect( page.locator( '.sc-sub' ) ).toHaveText(
		'2 of 4 steps done.'
	);

	const [ hidden ] = await Promise.all( [
		page.context().waitForEvent( 'page' ),
		steps.getByRole( 'link', { name: /Open \/en\// } ).click(),
	] );
	await hidden.waitForLoadState();
	await expect( hidden.locator( 'html' ) ).toHaveAttribute( 'lang', /^en/ );
	await hidden.close();

	// The go-live confirmation is a page.
	await go(
		page,
		steps.getByRole( 'link', { name: 'Go live' } ),
		/view=launch/
	);
	await expect( page.locator( 'h1' ) ).toHaveText( 'Make English live?' );
	await expect( page.locator( '.sc-dialog-body' ) ).toContainText(
		'English becomes visible at'
	);
	await go(
		page,
		page
			.locator( '[data-sitechorus-dialog-body]' )
			.getByRole( 'button', { name: 'Go live' } ),
		/notice=launched/
	);
	await expect( page.locator( '.notice-success' ) ).toContainText(
		'English is live. Visitors can see it now.'
	);
	await expect( steps ).toHaveCount( 0 );

	// Languages: reorder without dragging.
	await page.goto(
		site( 'plain' ).at( '/wp-admin/admin.php?page=sitechorus-languages' )
	);
	await expect(
		page.locator( '[data-sitechorus-handle]' ).first()
	).toBeHidden();
	await go(
		page,
		page.getByRole( 'link', { name: 'Edit English' } ),
		/view=edit/
	);
	await go(
		page,
		page.getByRole( 'button', { name: 'Move up English' } ),
		/notice=reordered/
	);
	await expect(
		page.locator( '.sc-card' ).filter( { hasText: 'Order' } )
	).toContainText( 'Number 1 of 2' );

	// Save the name.
	await page.getByLabel( 'Name in English itself' ).fill( 'English' );
	await go(
		page,
		page.getByRole( 'button', { name: 'Save' } ),
		/notice=saved/
	);
	await expect( page.locator( '.notice-success' ) ).toContainText(
		'Saved English.'
	);

	// Hide through its confirmation page.
	await go(
		page,
		page.getByRole( 'link', { name: 'Hide English' } ),
		/view=hide/
	);
	await expect( page.locator( 'h1' ) ).toHaveText( 'Hide English?' );
	await go(
		page,
		page.getByRole( 'button', { name: 'Hide English' } ),
		/notice=hidden/
	);

	// Remove: the preview, then the confirmation. The English page from
	// step 2 goes first: it shares its address with its German original.
	labWp( 'plain', [ 'post', 'delete', published, '--force' ] );
	await go(
		page,
		page.getByRole( 'link', { name: 'Edit English' } ),
		/view=edit/
	);
	await page
		.locator( 'summary', { hasText: 'Remove this language' } )
		.click();
	await expect( page.locator( '#sitechorus-language-remove' ) ).toContainText(
		'English has'
	);
	// Refused without the checkbox: the same page again, the box marked.
	await Promise.all( [
		page.waitForEvent( 'framenavigated' ),
		page.getByRole( 'button', { name: 'Remove English' } ).click(),
	] );
	await page.waitForLoadState();
	await expect(
		page.locator( '#sitechorus-confirm-remove-error' )
	).toContainText(
		'Tick the box to confirm that English disappears from the site.'
	);
	await page
		.getByLabel( 'I understand that English disappears from the site.' )
		.check();
	await go(
		page,
		page.getByRole( 'button', { name: 'Remove English' } ),
		/notice=removed_moved/
	);
	await expect( page.locator( '.notice-success' ) ).toContainText(
		'Removed English.'
	);
} );

test( 'Translations, the Translate page, Jobs and the Job screen without JavaScript @no-js', async ( {
	page,
} ) => {
	await logIn( page, 'block' );
	await page.goto(
		site( 'block' ).at(
			'/wp-admin/admin.php?page=sitechorus-translations&edition=nl'
		)
	);

	// The filter row is a GET form and the chips are links.
	await page.getByLabel( 'Content' ).selectOption( 'post:post' );
	await go(
		page,
		page.getByRole( 'button', { name: 'Filter' } ),
		/type=post%3Apost/
	);
	await go(
		page,
		page
			.locator( 'nav.sc-chips' )
			.getByRole( 'link', { name: /^Missing/ } ),
		/status=missing/
	);
	await expect(
		page.locator( 'nav.sc-chips a[aria-current="true"]' )
	).toContainText( 'Missing' );

	// The bulk bar is a form: two rows into the Translate page.
	const boxes = page.locator( 'input[name="rows[]"]' );
	await boxes.nth( 0 ).check();
	await boxes.nth( 1 ).check();
	// The posts bring the images they show along, as items of their own.
	const images = imageItems(
		'block',
		[ await rowPost( boxes.nth( 0 ) ), await rowPost( boxes.nth( 1 ) ) ],
		'nl'
	).total;
	const items = 2 + images;
	await page.locator( '#sitechorus-bulk' ).selectOption( 'translate' );
	await go(
		page,
		page.getByRole( 'button', { name: 'Apply' } ),
		/view=translate&objects=/
	);
	// The heading counts what was selected; the images come along in a sentence of their own.
	await expect( page.locator( '.sc-translate-what' ) ).toHaveText(
		'2 posts into Dutch.'
	);
	if ( images > 0 ) {
		await expect( page.locator( '.sc-translate-images' ) ).toHaveText(
			`Also the texts of ${ images } image${
				images === 1 ? '' : 's'
			} these posts use.`
		);
	}
	await expect(
		page.locator( 'input[name="source"][value="wordpress-ai"]' )
	).toBeChecked();
	await expect( page.locator( '.sc-translate-estimate' ) ).toContainText(
		'Runs with your key'
	);

	// Another source is estimated before anything runs.
	await page.locator( 'input[name="source"][value="manual"]' ).check();
	await page.getByRole( 'button', { name: 'Translate 2 posts' } ).click();
	await page.waitForLoadState();
	await expect( page.locator( '.sc-callout' ) ).toContainText(
		'The choice changed since the estimate on screen.'
	);
	// By hand copies the posts and takes no images.
	await expect(
		page.getByRole( 'button', { name: 'Copy 2 posts' } )
	).toBeVisible();
	await page.locator( 'input[name="source"][value="wordpress-ai"]' ).check();
	await page.getByRole( 'button', { name: 'Show the estimate' } ).click();
	await page.waitForLoadState();
	// On a phone "Show the estimate" takes the line above Cancel and the primary button.
	await expectFooterButtonsTogether( page );
	await go(
		page,
		page.getByRole( 'button', { name: 'Translate 2 posts' } ),
		/page=sitechorus-jobs&job=.*notice=started/
	);
	await expect( page.locator( '.notice-success' ) ).toContainText(
		'The run started.'
	);

	// The Job screen offers Refresh while the run works.
	runQueue( 'block' );
	await go(
		page,
		page.getByRole( 'link', { name: 'Refresh' } ),
		/page=sitechorus-jobs&job=/
	);
	await expect( page.locator( '.sc-head .sc-chip' ) ).toHaveText( 'Done' );
	await expect( page.locator( '.sc-intro' ) ).toContainText(
		`${ items } items translated.`
	);

	// Jobs lists it in the heading's words, with the images that came along beside them: its progress counts both.
	let along = '';
	if ( images > 0 ) {
		along = ` and ${ images } image${ images === 1 ? '' : 's' }`;
	}
	await go( page, page.locator( '.sc-back' ), /page=sitechorus-jobs$/ );
	const listed = page.locator( 'table.sc-table' );
	await expect( listed ).toContainText(
		`2 posts${ along } into Dutch with WordPress AI`
	);
	await expect( listed ).toContainText( `${ items } of ${ items } done.` );
} );

test( 'Side by side and What changed without JavaScript @no-js', async ( {
	page,
} ) => {
	const scenario = ( ...args ) =>
		labWp( 'block', [
			'eval-file',
			path.join(
				__dirname,
				'..',
				'..',
				'tools',
				'lab',
				'parts-scenario.php'
			),
			...args,
		] ).trim();
	const ids = JSON.parse( scenario( 'translated', 'de' ) );
	const post = String( ids.post );
	scenario(
		'hand',
		post,
		'de',
		'Wurzelbereich',
		'Meine Worte zu den Wurzeln.'
	);
	scenario( 'hand', post, 'de', 'Kübel', 'Meine Worte zu den Kübeln.' );
	scenario( 'change', post, '1' );
	scenario( 'change', post, '2' );
	const at = ( page_, more = '' ) =>
		site( 'block' ).at(
			`/wp-admin/admin.php?page=sitechorus-${ page_ }&kind=post&id=${ post }&edition=de${ more }`
		);

	await logIn( page, 'block' );

	// What changed: the cards, and a hand edit flagged.
	await page.goto( at( 'changes' ) );
	await expect( page.locator( '.sc-change' ) ).toHaveCount( 4 );
	await expect( page.locator( '.sc-change' ).first() ).toContainText(
		'In German now'
	);
	await expect( page.locator( '.wrap' ) ).toContainText(
		'You edited the German text of this part. An update asks you before changing it.'
	);

	// Side by side: "Edit" opens the form; saving comes back with the notice.
	await page.goto( at( 'compare' ) );
	// The keyboard shortcuts work only with the script, so the page has no help for them.
	expect( await page.content() ).not.toContain( 'Ctrl+Enter' );
	const heading = page.locator( '[data-sitechorus-part]', {
		hasText: 'How much water',
	} );
	await heading.locator( 'summary' ).click();
	await heading.locator( 'textarea' ).fill( 'Wie viel Wasser genau' );
	await go(
		page,
		heading.getByRole( 'button', { name: /^Save/ } ),
		/notice=saved/
	);
	await expect( page.locator( '.notice-success' ) ).toContainText(
		'Saved. This part is now yours; automatic updates will not overwrite it.'
	);

	// A lost marker renders the form again with the sentence under it.
	const mulch = page.locator( '[data-sitechorus-part]', {
		hasText: 'grass-clipping mulch',
	} );
	await mulch.locator( 'summary' ).click();
	await mulch.locator( 'textarea' ).fill( 'Mulch hält den Boden feucht.' );
	await mulch.getByRole( 'button', { name: /^Save/ } ).click();
	await page.waitForLoadState();
	await expect(
		page
			.locator( '[data-sitechorus-part]', {
				hasText: 'grass-clipping mulch',
			} )
			.locator( '.sc-error' )
	).toHaveText( 'Keep the markers <1> and </1>; they stand for the link.' );
	await expect(
		page
			.locator( '[data-sitechorus-part]', {
				hasText: 'grass-clipping mulch',
			} )
			.locator( '[data-sitechorus-markers-help]' )
	).toBeHidden();

	// "Keep mine" settles the first decision.
	await page.goto( at( 'compare' ) );
	await expect( page.locator( '.sc-part--decision' ) ).toHaveCount( 2 );
	await go(
		page,
		page
			.locator( '.sc-part--decision' )
			.first()
			.getByRole( 'button', { name: /^Keep mine/ } ),
		/notice=kept/
	);
	await expect( page.locator( '.notice-success' ) ).toContainText(
		'Kept your text.'
	);
	await expect( page.locator( 'nav.sc-chips' ) ).toContainText(
		'Needs a decision 1'
	);

	// "Translate this part" is the Translate page for one part.
	await go(
		page,
		page
			.locator( '.sc-part--decision' )
			.getByRole( 'link', { name: /^Translate this part/ } ),
		/view=translate.*take=/
	);
	await expect( page.locator( '.sc-translate-what' ) ).toHaveText(
		'One part of "Watering tomatoes properly" into German.'
	);
	await expect(
		page.locator( 'input[name="source"][value="manual"]' )
	).toHaveCount( 0 );
	await go(
		page,
		page.getByRole( 'button', { name: 'Translate this part' } ),
		/page=sitechorus-jobs&job=.*notice=started/
	);
	runQueue( 'block' );
	await page.goto( at( 'compare' ) );
	await expect( page.locator( 'nav.sc-chips' ) ).toContainText(
		'Needs a decision 0'
	);

	// Mark as up to date is a confirm page that posts.
	await go(
		page,
		page.locator( '.sc-head' ).getByRole( 'link', {
			name: 'Mark as up to date',
		} ),
		/view=mark/
	);
	await go(
		page,
		page.getByRole( 'button', { name: 'Mark as up to date' } ),
		/notice=marked/
	);
	await expect( page.locator( '.sc-head .sc-chip' ) ).toHaveText(
		'Up to date'
	);

	// An update waiting under "Save updates as drafts" is applied on What changed.
	scenario( 'change', post, '3' );
	scenario( 'waiting', post, 'de' );
	await page.goto( at( 'changes' ) );
	await expect( page.locator( '.sc-pending' ) ).toContainText( 'is waiting' );
	await go(
		page,
		page.getByRole( 'button', { name: 'Apply update' } ),
		/notice=applied/
	);
	await expect( page.locator( '.notice-success' ) ).toContainText(
		'Applied the update to German.'
	);

	// An update without a new text is a confirm page that posts.
	scenario( 'change', post, 'markup' );
	await page.goto( at( 'changes' ) );
	await go(
		page,
		page
			.locator( '.sc-head' )
			.getByRole( 'link', { name: 'Update 1 part' } ),
		/view=carry/
	);
	await go(
		page,
		page.getByRole( 'button', { name: 'Update', exact: true } ),
		/notice=carried/
	);
	await expect( page.locator( '.notice-success' ) ).toContainText(
		'Updated German. Nothing had to be translated.'
	);
} );
