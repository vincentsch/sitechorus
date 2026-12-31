/**
 * Translating again on the bilingual block lab, with WordPress AI backed by
 * the tests' fake AI client: the Translations screen's row action
 * "Translate again" and its bulk action "Translate again…", the Translate
 * dialog's "Translate again" and "Also translate parts edited by hand
 * again" with By hand greyed, and the Overview's offer to translate German
 * again once its notes changed, with "Not now". With the keyboard only
 * where it matters, axe on every state and the layout at 390, 768 and
 * 1440 px. The lab's German posts are not checked yet, so two new posts
 * are translated into German first, and deleted with their versions at
 * the end; nothing else is started.
 */
const { test, expect } = require( '@playwright/test' );
const {
	expectAccessibleAdmin,
	labWp,
	logIn,
	site,
	tabTo,
} = require( './support' );

test.describe.configure( { timeout: 300_000 } );

const UP_TO_DATE =
	'/wp-admin/admin.php?page=sitechorus-translations&edition=de&status=up_to_date&type=post%3Apost';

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
 * Checks a state with axe and the layout at every width.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function everyWidth( page ) {
	for ( const width of [ 390, 768, 1440 ] ) {
		await page.setViewportSize( { width, height: 900 } );
		await expectAccessibleAdmin( page );
	}
	await page.setViewportSize( { width: 1280, height: 900 } );
}

// The two posts and their German versions, deleted at the end.
const made = [];

test.beforeAll( () => {
	// Two posts with German versions that are up to date, made with the lab's fake AI.
	const post = ( title, content ) =>
		labWp( 'block', [
			'post',
			'create',
			`--post_title=${ title }`,
			`--post_content=${ content }`,
			'--post_status=publish',
			'--porcelain',
		] ).trim();
	const originals = [
		post(
			'Planting garlic',
			'<!-- wp:paragraph --><p>Plant the cloves in October.</p><!-- /wp:paragraph -->'
		),
		post(
			'Harvesting kale',
			'<!-- wp:paragraph --><p>Pick the lower leaves first.</p><!-- /wp:paragraph -->'
		),
	];
	made.push( ...originals );
	const { job } = JSON.parse(
		labWp( 'block', [
			'sitechorus',
			'translate',
			...originals,
			'--edition=de',
			'--source=wordpress-ai',
			'--yes',
			'--wait',
		] )
	);
	for ( const item of job.items ) {
		if ( item.translation ) {
			made.push( String( item.translation ) );
		}
	}
	expect( made ).toHaveLength( 4 );
} );

test.afterEach( () => {
	labWp( 'block', [
		'eval',
		'\\SiteChorus\\Jobs\\TranslateAgainOffers::forget( "de" );',
	] );
} );

test.afterAll( () => {
	for ( const id of made ) {
		labWp( 'block', [ 'post', 'delete', id, '--force' ] );
	}
} );

test( 'a version is translated again from its row with the keyboard only', async ( {
	page,
} ) => {
	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( UP_TO_DATE ) );
	const row = page.locator( 'tr[data-sitechorus-row]' ).first();
	const again = row.getByRole( 'link', { name: /^Translate again/ } );
	await expect( again ).toHaveCount( 1 );

	await tabTo( page, again, 200 );
	await page.keyboard.press( 'Enter' );

	const box = dialog( page ).getByLabel( 'Translate again', { exact: true } );
	await expect( box ).toBeChecked( { timeout: 20_000 } );
	await expect(
		dialog( page ).getByLabel( 'Also translate parts edited by hand again' )
	).not.toBeChecked();
	await expect( dialog( page ) ).toContainText(
		"Translate the versions that already exist again, every part, with today's notes and glossary."
	);
	await expect(
		dialog( page ).locator( 'input[value="manual"]' )
	).toBeDisabled();
	await expect( dialog( page ) ).toContainText(
		/Translating again needs WordPress AI[^.]*\./
	);
	const start = dialog( page ).getByRole( 'button', {
		name: /^Translate \d+ (posts?|pages?|items?) again$/,
	} );
	await expect( start ).toBeEnabled( { timeout: 20_000 } );
	await expect( dialog( page ) ).toContainText(
		'The pages keep their addresses.'
	);
	await everyWidth( page );

	// Ticking the parts edited by hand estimates again; unticking "Translate again" hides it.
	await tabTo(
		page,
		dialog( page ).getByLabel(
			'Also translate parts edited by hand again'
		),
		40
	);
	await page.keyboard.press( 'Space' );
	await expect( start ).toBeEnabled( { timeout: 20_000 } );
	await tabTo( page, box, 40 );
	await page.keyboard.press( 'Space' );
	await expect(
		dialog( page ).getByLabel( 'Also translate parts edited by hand again' )
	).toHaveCount( 0 );
	await expect(
		dialog( page ).locator( 'input[value="manual"]' )
	).toBeEnabled();
	await page.keyboard.press( 'Escape' );
} );

test( 'the bulk action opens the dialog with the checked rows to translate again', async ( {
	page,
} ) => {
	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( UP_TO_DATE ) );
	await expectAccessibleAdmin( page );

	const boxes = page.locator( 'input[name="rows[]"]' );
	await boxes.nth( 0 ).check();
	await boxes.nth( 1 ).check();
	await page.locator( '#sitechorus-bulk' ).selectOption( 'again' );
	await page
		.locator( '[data-sitechorus-bulk-bar]' )
		.getByRole( 'button', { name: 'Apply' } )
		.click();

	await expect(
		dialog( page ).getByLabel( 'Translate again', { exact: true } )
	).toBeChecked( { timeout: 20_000 } );
	await expect(
		dialog( page ).getByRole( 'button', {
			name: 'Translate 2 posts again',
		} )
	).toBeEnabled( { timeout: 20_000 } );
	await everyWidth( page );
} );

test( 'the Overview offers to translate German again once its notes changed, and Not now removes it', async ( {
	page,
} ) => {
	labWp( 'block', [
		'eval',
		'\\SiteChorus\\Jobs\\TranslateAgainOffers::record( "de", 1, array( "notes" ) );',
	] );
	// "Up to about" when one of the German translations the offer counts has parts edited by hand, which a run keeps (earlier tests leave some), "About" otherwise. The offer's own facts say which. Reading them first with time to count every original stores the counts, so the Overview counts none itself: one it has no time to count says "About" too, which a busy machine would otherwise show.
	const facts = labWp( 'block', [
		'eval',
		'add_filter( "sitechorus_word_count_budget", fn (): float => 60.0 ); $facts = \\SiteChorus\\Jobs\\TranslateAgainOffers::facts( "de" ); echo $facts["estimated"] ? "estimated" : "counted", $facts["edited"] ? " edited" : "";',
	] ).trim();
	expect( facts ).toMatch( /^counted/ );
	const edited = facts.endsWith( ' edited' );
	await logIn( page, 'block' );
	await page.goto(
		site( 'block' ).at( '/wp-admin/admin.php?page=sitechorus' )
	);

	const row = page.locator( '.sc-attention-list li', {
		hasText: 'The translation notes for German changed on',
	} );
	await expect( row ).toContainText(
		new RegExp(
			`\\d+ (pages?|posts?|items?)( and \\d+ (pages?|posts?))? (was|were) translated before that\\. Translate (it|them) again\\? ${
				edited ? 'Up to about' : 'About'
			} [\\d,]+ words?[.,]`
		)
	);
	await expect( row ).toContainText( 'Translation notes' );
	await everyWidth( page );

	// "Translate again" opens the dialog with every German version and the checkbox ticked.
	await row.getByRole( 'link', { name: /^Translate again/ } ).click();
	await expect(
		dialog( page ).getByLabel( 'Translate again', { exact: true } )
	).toBeChecked( { timeout: 20_000 } );
	await expect(
		dialog( page ).getByRole( 'button', {
			name: /^Translate \d+ (posts?|pages?|items?) again$/,
		} )
	).toBeEnabled( { timeout: 20_000 } );
	await page.keyboard.press( 'Escape' );

	// "Not now", with the keyboard.
	const notNow = row.getByRole( 'button', { name: /^Not now/ } );
	await tabTo( page, notNow, 200 );
	await Promise.all( [
		page.waitForURL( /notice=offer_dismissed/ ),
		page.keyboard.press( 'Enter' ),
	] );
	await expect( page.locator( '.notice-success' ) ).toContainText(
		'Removed the offer from Needs attention.'
	);
	await expect(
		page.locator( '.sc-attention-list li', {
			hasText: 'The translation notes for German',
		} )
	).toHaveCount( 0 );
	await expectAccessibleAdmin( page );
} );
