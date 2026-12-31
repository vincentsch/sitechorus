/**
 * The plain lab as a site with a market, for the browser tests about market
 * pages, adapted versions, pages kept in one language and equivalents:
 * German the main language, German (Austria) with market details, and the
 * steps those tests share.
 */
const { expect } = require( '@playwright/test' );
const { labWp, resetPlainLab } = require( './support' );

/**
 * The plain lab with SiteChorus active and its content counted, German the
 * main language, and one more language.
 *
 * @param {string[]} language `editions create` arguments of the other language.
 */
function setUp( language ) {
	resetPlainLab();
	labWp( 'plain', [ 'plugin', 'activate', 'sitechorus' ] );
	// WP-Cron may finish the same batch first. WordPress then skips the equal
	// write and keeps the old state cached, so the loop reads it fresh.
	labWp( 'plain', [
		'eval',
		'$b = new SiteChorus\\Content\\Backfill(); while ( array() !== $b->pending() ) { $b->run_batch(); wp_cache_delete( SiteChorus\\Content\\Backfill::STATE_OPTION, "options" ); }',
	] );
	labWp( 'plain', [ 'sitechorus', 'editions', 'create', ...language ] );
}

/**
 * German (Austria) at /at/, hidden, with more `editions create` options.
 *
 * @param {string[]} more More options, such as `--market=<json>`.
 * @return {string[]} Arguments.
 */
function austria( ...more ) {
	return [
		'de-at',
		'--language=de-AT',
		'--locale=de_AT',
		'--name=German (Austria)',
		'--prefix=at',
		...more,
	];
}

/**
 * The ID of a published post or page of the plain lab.
 *
 * @param {string} type  Post type.
 * @param {string} title Its title.
 * @return {number} ID.
 */
function postId( type, title ) {
	const found = JSON.parse(
		labWp( 'plain', [
			'post',
			'list',
			`--post_type=${ type }`,
			'--post_status=publish',
			'--fields=ID,post_title',
			'--format=json',
		] )
	).find( ( post ) => post.post_title === title );
	if ( ! found ) {
		throw new Error( `The plain lab has no ${ type } "${ title }".` );
	}
	return Number( found.ID );
}

/**
 * The plain lab with two languages that show German pages as market pages:
 * German (Austria) live at /at/ and German (Switzerland) hidden at /ch/.
 * Pages are shown as market pages; "Rye bread with a slow starter" has a
 * version of its own in German (Austria), and "Contact" is left out of it.
 *
 * @return {{about: number, contact: number, rye: number}} IDs.
 */
function marketSite() {
	const market = ( country, currency ) =>
		`--market=${ JSON.stringify( { country, currency, units: 'metric' } ) }`;
	const shows = [ '--fallback-edition=de', '--content-policy=market_pages' ];
	setUp( austria( market( 'AT', 'EUR' ), ...shows ) );
	labWp( 'plain', [ 'sitechorus', 'editions', 'launch', 'de-at' ] );
	labWp( 'plain', [
		'sitechorus',
		'editions',
		'create',
		'de-ch',
		'--language=de-CH',
		'--locale=de_CH',
		'--name=German (Switzerland)',
		'--prefix=ch',
		market( 'CH', 'CHF' ),
		...shows,
	] );
	labWp( 'plain', [
		'eval',
		'( new SiteChorus\\Settings\\SettingsService() )->update( SiteChorus\\Security\\Actor::command_line(), array( "market_page_post_types" => array( "page" ) ) );',
	] );
	const ids = {
		about: postId( 'page', 'About the journal' ),
		contact: postId( 'page', 'Contact' ),
		rye: postId( 'post', 'Rye bread with a slow starter' ),
	};
	const own = labWp( 'plain', [
		'post',
		'create',
		'--post_title=Roggenbrot mit langsamem Sauerteig',
		'--post_status=publish',
		'--porcelain',
	] ).trim();
	labWp( 'plain', [
		'sitechorus',
		'link',
		'post',
		String( ids.rye ),
		`${ own }:de-at`,
	] );
	labWp( 'plain', [
		'sitechorus',
		'market-pages',
		'leave-out',
		String( ids.contact ),
		'--edition=de-at',
	] );
	return ids;
}

/**
 * A German page whose address at /at/ a page written for German (Austria)
 * already has, so that language cannot show the German one.
 *
 * @return {{german: number, austrian: number}} IDs.
 */
function sharedAddress() {
	const page = ( title ) =>
		Number(
			labWp( 'plain', [
				'post',
				'create',
				'--post_type=page',
				`--post_title=${ title }`,
				// The editor opens its patterns over an empty page.
				'--post_content=<!-- wp:paragraph --><p>Every day from nine to five.</p><!-- /wp:paragraph -->',
				'--post_name=opening-hours',
				'--post_status=publish',
				'--porcelain',
			] )
		);
	const austrian = page( 'Opening hours in Vienna' );
	labWp( 'plain', [
		'sitechorus',
		'set-language',
		'post',
		String( austrian ),
		'--edition=de-at',
	] );
	return { german: page( 'Opening hours' ), austrian };
}

/**
 * What axe leaves out for an administrator: nothing in the default colour
 * scheme. In Midnight, WordPress's own buttons and button links (its red)
 * and the colour it gives a focused link (#0096dd, such as the first link
 * of a dialog that just opened) are below 4.5:1 on every admin screen; that
 * palette is WordPress's, so they are left out there and everything else
 * is checked.
 *
 * @param {string} who `default` or `dark`.
 * @return {string[]} Selectors.
 */
function leftOutForAxe( who ) {
	return who === 'dark' ? [ '.button', '.components-button', 'a:focus' ] : [];
}

/**
 * Presses Enter and waits for the address.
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
 * Shows the block editor's Translations panel: the settings sidebar open
 * on its Page tab (closed by default under 782 px), the panel expanded and
 * scrolled into view.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {Promise<import('@playwright/test').Locator>} The panel.
 */
async function showEditorPanel( page ) {
	const panel = page.locator(
		'.components-panel__body.sitechorus-editor-panel'
	);
	if ( ! ( await panel.isVisible() ) ) {
		await page
			.locator( '.editor-header' )
			.getByRole( 'button', { name: 'Settings', exact: true } )
			.click();
	}
	const tab = page.getByRole( 'tab', { name: /^(Page|Post)$/ } );
	if (
		( await tab.count() ) &&
		( await tab.getAttribute( 'aria-selected' ) ) !== 'true'
	) {
		await tab.click();
	}
	await expect( panel ).toBeVisible();
	const toggle = panel.locator( '.components-panel__body-toggle' );
	if ( ( await toggle.getAttribute( 'aria-expanded' ) ) !== 'true' ) {
		await toggle.click();
	}
	await expect(
		panel.locator( '.sitechorus-editor-panel__row' ).first()
	).toBeVisible( { timeout: 20_000 } );
	await panel.scrollIntoViewIfNeeded();
	return panel;
}

module.exports = {
	austria,
	enterAndWait,
	leftOutForAxe,
	marketSite,
	postId,
	setUp,
	sharedAddress,
	showEditorPanel,
};
